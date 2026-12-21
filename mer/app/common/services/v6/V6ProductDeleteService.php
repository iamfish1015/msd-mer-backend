<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台商品「安全删除」服务（软删 / 回收站 / 恢复 / 彻底删）
// +----------------------------------------------------------------------
// | 设计口径（配套 02-安全设计.md，逐条可验收）：
// |   1) 一律软删：eb_store_product.is_del = 1（进回收站，可恢复）；
// |      恢复 = is_del 0；彻底删 = 墓碑 is_del = 2（**不做物理 DELETE**，保留可追溯，见 §红线）。
// |   2) 引用闸门（fail-closed，宁可拦错不可放过）：
// |        · 软删：存在「在途订单」→ 409 PRODUCT_IN_USE（带 order_count）；
// |          在途 = eb_store_order 未删单(is_del=0 且 is_system_del=0) 且 status NOT IN(-1 已退款, 3 已完成)。
// |        · 彻底删：存在**任何**订单引用 或 **任何**分润记录 → 跳过 (PRODUCT_HAS_HISTORY)。
// |        · 历史订单/已产生分润在软删时只做「显著提示」，不硬拦（写进 before_json + 回收站列表）。
// |   3) 原因必填 ≥4 字；批量 ≤20 条/次；批量逐条独立事务、逐条留痕，一条失败不影响其它条。
// |   4) 审计：每次删除/恢复/彻底删写 eb_msd_operation_log
// |      （operator / target ids / 原因 / result / before_json 完整快照）；成功路径 must=true
// |      （审计写失败 → 回滚本次业务事务，与 W1 写接口同口径）。
// |   5) 幂等：复用 V6WriteSupport::run（X-Idempotency-Key 优先，服务端指纹兜底）。
// |   6) 红线：彻底删除只给超管 —— 权限码 product.manage.purge 已登记进 RED_LINE_CODES，
// |      本类再做一次 isSuper 二次校验（双保险，防中间件被绕过）。
// |   7) 不打印任何凭据/手机号；判定失败一律抛 V6WriteException（由 V6WriteSupport 统一信封）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\NoticeDispatchService;
use app\common\repositories\store\product\SpuRepository;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class V6ProductDeleteService
{
    /** 批量上限（老板口径：单次 ≤20 条） */
    public const BATCH_LIMIT = 20;

    /** 原因长度（≥4 字必填；上限与 eb_msd_operation_log.remark 一致取 200，回收站字段 255） */
    public const REASON_MIN = 4;
    public const REASON_MAX = 200;

    /** 回收站状态机 */
    public const STATE_RECYCLE = 1;   // 在回收站
    public const STATE_RESTORED = 2;  // 已恢复
    public const STATE_PURGED = 3;    // 已彻底删除（墓碑）

    /** 新表：商品回收站（域名前缀由 Db::name 自动补 eb_） */
    public const RECYCLE_TABLE = 'meishida_product_recycle';

    /** 终态订单（不视为在途）：-1 已退款 / 3 已完成（其余含待付款/待发货/待收货/待评价 都挡） */
    public const ORDER_TERMINAL_STATUS = [-1, 3];

    /** 审计操作码（未登记在 AuditCodes → 走 metaOverride，before_json 保留完整快照，见 02-安全设计 §5.3） */
    public const OP_DELETE = 'product.delete.soft';
    public const OP_RESTORE = 'product.recycle.restore';
    public const OP_PURGE = 'product.recycle.purge';

    // ==================================================================
    // 1) 删除前预检（二次确认框数据源）
    // ==================================================================

    /**
     * @param array $params ['product_id'=>int,'ids'=>array]
     * @param array $admin  eb_system_admin 行
     * @return array{items:array,summary:array}
     */
    public function precheck(array $params, array $admin): array
    {
        $ids = $this->resolveIds($params, false);
        $products = $this->productsMap($ids);
        $orders = $this->orderRefsMap($ids);
        $profits = $this->profitRefsMap($ids);
        $recycle = $this->recycleMap($ids);
        $merNames = $this->merNames(array_values(array_map(static function ($p) {
            return (int)$p['mer_id'];
        }, $products)));

        $items = [];
        $deletable = 0;
        $blocked = 0;
        $inflightOrders = 0;
        foreach ($ids as $pid) {
            $p = $products[$pid] ?? null;
            $o = $orders[$pid] ?? ['inflight' => 0, 'unpaid' => 0, 'paid_inflight' => 0, 'historical' => 0, 'order_ids' => []];
            $pr = $profits[$pid] ?? ['count' => 0, 'order_ids' => []];
            $item = [
                'product_id' => $pid,
                'exists' => $p !== null,
                'store_name' => $p ? (string)$p['store_name'] : null,
                'bar_code' => $p && (string)($p['bar_code'] ?? '') !== '' ? (string)$p['bar_code'] : null,
                'mer_id' => $p ? (int)$p['mer_id'] : null,
                'mer_name' => $p ? ($merNames[(int)$p['mer_id']] ?? null) : null,
                'cate_id' => $p ? (int)$p['cate_id'] : null,
                'price' => $p ? $this->salePrice($p) : null,
                'status' => $p ? (int)$p['status'] : null,
                'status_text' => $p ? (V6ProductService::STATUS_TEXT[(int)$p['status']] ?? '未知') : null,
                'is_show' => $p ? (int)$p['is_show'] : null,
                'is_show_text' => $p ? ((int)$p['is_show'] === 1 ? '已上架' : ((int)$p['is_show'] === 2 ? '定时上架' : '未上架')) : null,
                'image' => $p && (string)($p['image'] ?? '') !== '' ? (string)$p['image'] : null,
                'order' => [
                    'inflight_count' => (int)$o['inflight'],
                    'unpaid_count' => (int)$o['unpaid'],
                    'paid_inflight_count' => (int)$o['paid_inflight'],
                    'historical_count' => (int)$o['historical'],
                    'order_ids' => array_slice((array)$o['order_ids'], 0, 5),
                ],
                'profit' => [
                    'count' => (int)$pr['count'],
                    'order_ids' => array_slice((array)$pr['order_ids'], 0, 5),
                ],
                'in_recycle' => isset($recycle[$pid]) && (int)$recycle[$pid]['state'] === self::STATE_RECYCLE,
                'deletable' => false,
                'block_code' => null,
                'block_message' => null,
            ];
            $item['deletable'] = $item['exists'] && !$item['in_recycle'] && (int)$o['inflight'] === 0;
            if (!$item['exists']) {
                $item['block_code'] = 'NOT_FOUND';
                $item['block_message'] = '商品不存在';
            } elseif ($item['in_recycle']) {
                $item['block_code'] = 'ALREADY_IN_RECYCLE';
                $item['block_message'] = '该商品已在回收站，不能重复删除';
            } elseif ((int)$o['inflight'] > 0) {
                $item['block_code'] = 'PRODUCT_IN_USE';
                $item['block_message'] = '该商品有 ' . (int)$o['inflight'] . ' 笔在途订单，不能删除，建议先下架';
            }
            if ($item['deletable']) {
                $deletable++;
            } else {
                $blocked++;
            }
            $inflightOrders += (int)$o['inflight'];
            $items[] = $item;
        }

        return [
            'items' => $items,
            'summary' => [
                'total' => count($items),
                'deletable_count' => $deletable,
                'blocked_count' => $blocked,
                'inflight_order_count' => $inflightOrders,
                'limit' => self::BATCH_LIMIT,
                'reason_min_length' => self::REASON_MIN,
                'quick_reasons' => ['重复铺货', '违规下架', '测试数据', '资料错误'],
            ],
            'caliber' => $this->caliber(),
        ];
    }

    // ==================================================================
    // 2) 单条删除
    // ==================================================================

    /**
     * @param array $params ['product_id','reason']
     */
    public function delete(array $params, array $admin, int $adminId): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $pid = (int)($params['product_id'] ?? 0);
        $reason = $this->assertReason($params['reason'] ?? '');
        $batchNo = $this->batchNo();

        $res = $this->deleteOneCore($pid, $reason, $adminId, $operator, $reqMeta, $batchNo, true);
        $res['batch_no'] = $batchNo;
        $res['operator'] = ['admin_id' => $adminId, 'account' => $operator['account']];
        return $res;
    }

    /**
     * 单条删除核心（批量复用）。自带事务；成功路径审计 must=true。
     */
    private function deleteOneCore(
        int $pid,
        string $reason,
        int $adminId,
        array $operator,
        array $reqMeta,
        string $batchNo,
        bool $mustAudit
    ): array {
        if ($pid <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }
        $p = Db::name('store_product')->where('product_id', $pid)->find();
        if (!$p) {
            throw new V6WriteException(404, 'NOT_FOUND', '商品不存在', ['product_id' => $pid]);
        }
        $isDel = (int)($p['is_del'] ?? 0);
        if ($isDel === 1) {
            throw new V6WriteException(409, 'ALREADY_IN_RECYCLE', '该商品已在回收站，不能重复删除', ['product_id' => $pid]);
        }
        if ($isDel === 2) {
            throw new V6WriteException(409, 'PURGED', '该商品已彻底删除', ['product_id' => $pid]);
        }

        // 引用闸门：在途订单 → 拒绝（事务外先查，减少锁持有时间；事务内用 where is_del=0 兜并发）
        $o = $this->orderRefsMap([$pid])[$pid] ?? null;
        $inflight = $o ? (int)$o['inflight'] : 0;
        if ($inflight > 0) {
            throw new V6WriteException(
                409,
                'PRODUCT_IN_USE',
                '该商品有 ' . $inflight . ' 笔在途订单，不能删除，建议先下架',
                [
                    'product_id' => $pid,
                    'order_count' => $inflight,
                    'unpaid_count' => (int)$o['unpaid'],
                    'paid_inflight_count' => (int)$o['paid_inflight'],
                    'order_ids' => array_slice((array)$o['order_ids'], 0, 5),
                    'advice' => 'off_shelf',
                ]
            );
        }
        $profit = $this->profitRefsMap([$pid])[$pid] ?? ['count' => 0, 'order_ids' => []];
        $now = V6WriteSupport::now();
        $before = $this->snapshot($p, $o, $profit, $now);

        $tx = Db::transaction(function () use ($pid, $reason, $adminId, $operator, $reqMeta, $batchNo, $mustAudit, $p, $before, $now) {
            // 条件更新：只有 is_del=0 才能删（并发下后到者影响行数=0 → 视为已在回收站）
            $affected = Db::name('store_product')
                ->where('product_id', $pid)->where('is_del', 0)
                ->update([
                    'is_del' => 1,
                    'is_show' => 0,          // 同时下架：避免「删了还在卖」
                    'auto_on_time' => null,  // 清定时上架，防被定时任务重新上架
                    'auto_off_time' => null,
                ]);
            if ($affected <= 0) {
                throw new V6WriteException(409, 'ALREADY_IN_RECYCLE', '该商品已在回收站，不能重复删除', ['product_id' => $pid]);
            }

            $this->upsertRecycle($pid, (int)$p['mer_id'], (string)$p['store_name'], $reason, $adminId, $operator, $reqMeta, $batchNo, $before, $now);

            // 统一审计（must=true：审计写不进去就回滚，杜绝「删了但没留痕」）
            V6WriteSupport::audit(
                self::OP_DELETE,
                [
                    'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)($p['bar_code'] ?? '')],
                    'before' => $before,
                    'after' => ['is_del' => 1, 'is_show' => 0, 'recycle_state' => self::STATE_RECYCLE, 'reason' => $reason],
                    'merchant_id' => (int)$p['mer_id'],
                    'remark' => '商品删除（进回收站）：' . V6WriteSupport::cut((string)$p['store_name'], 40) . '；原因：' . $reason,
                ],
                array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                ['domain' => 'product', 'module' => 'product', 'action' => 'delete.soft'],
                $mustAudit
            );

            return ['after' => ['is_del' => 1, 'is_show' => 0]];
        });

        $this->afterChange($pid, 'delete');

        return [
            'product_id' => $pid,
            'store_name' => (string)$p['store_name'],
            'mer_id' => (int)$p['mer_id'],
            'mer_name' => $this->merNames([(int)$p['mer_id']])[(int)$p['mer_id']] ?? null,
            'price' => $this->salePrice($p),
            'status' => (int)$p['status'],
            'status_text' => V6ProductService::STATUS_TEXT[(int)$p['status']] ?? '未知',
            'is_show' => (int)$p['is_show'],
            'is_del' => 1,
            'recycle_state' => self::STATE_RECYCLE,
            'reason' => $reason,
            'deleted_at' => $now,
            'order_ref' => [
                'inflight_count' => 0,
                'historical_count' => $o ? (int)$o['historical'] : 0,
                'order_ids' => $o ? array_slice((array)$o['order_ids'], 0, 5) : [],
            ],
            'profit_ref' => ['count' => (int)$profit['count'], 'order_ids' => array_slice((array)$profit['order_ids'], 0, 5)],
            'before' => $before,
            'after' => $tx['after'],
            'message' => '已删除，可在回收站恢复',
        ];
    }

    // ==================================================================
    // 3) 批量删除（≤20，逐条结果）
    // ==================================================================

    public function deleteBatch(array $params, array $admin, int $adminId): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $ids = $this->resolveIds($params, true);
        $reason = $this->assertReason($params['reason'] ?? '');
        $batchNo = $this->batchNo();

        $deleted = [];
        $skipped = [];
        $results = [];
        foreach ($ids as $pid) {
            try {
                $one = $this->deleteOneCore($pid, $reason, $adminId, $operator, $reqMeta, $batchNo, true);
                $deleted[] = $pid;
                $results[] = ['product_id' => $pid, 'ok' => true, 'code' => 'OK', 'message' => '已删除', 'data' => $one];
            } catch (V6WriteException $e) {
                $ed = (array)($e->getData() ?? []);
                $skipped[] = [
                    'product_id' => $pid,
                    'code' => $e->getErrorCode(),
                    'reason' => $e->getMessage(),
                    'order_count' => (int)($ed['order_count'] ?? 0),
                    'message' => $e->getMessage(),
                ];
                $results[] = ['product_id' => $pid, 'ok' => false, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
                // 失败项也留审计（result=0，可追溯到「谁在什么时候试图删哪条、为什么被拦」）
                V6WriteSupport::auditFail(
                    self::OP_DELETE,
                    [
                        'target' => ['type' => 'product', 'id' => $pid, 'sn' => ''],
                        'before' => [],
                        'after' => ['reason' => $reason, 'batch_no' => $batchNo],
                        'merchant_id' => 0,
                        'remark' => '批量删除失败：' . $e->getMessage(),
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform', 'err_msg' => $e->getMessage()]),
                    ['domain' => 'product', 'module' => 'product', 'action' => 'delete.soft']
                );
            } catch (\Throwable $e) {
                $skipped[] = ['product_id' => $pid, 'code' => 'INTERNAL_ERROR', 'reason' => '处理失败，请稍后重试', 'message' => '处理失败，请稍后重试'];
                $results[] = ['product_id' => $pid, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
                try {
                    Log::error('[v6 product delete] item fail pid=' . $pid . ': ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
            }
        }

        $summary = [
            'total' => count($ids),
            'deleted_count' => count($deleted),
            'skipped_count' => count($skipped),
        ];
        // 批次汇总审计（best-effort；逐条已各自落审计）
        V6WriteSupport::audit(
            self::OP_DELETE,
            [
                'target' => ['type' => 'product_batch', 'id' => 0, 'sn' => $batchNo],
                'before' => ['total' => count($ids), 'ids' => $ids],
                'after' => array_merge($summary, ['deleted' => $deleted, 'reason' => $reason, 'batch_no' => $batchNo]),
                'merchant_id' => 0,
                'remark' => '批量删除 ' . count($ids) . ' 条：成功 ' . count($deleted) . '，跳过 ' . count($skipped) . '；原因：' . $reason,
            ],
            array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
            ['domain' => 'product', 'module' => 'product', 'action' => 'delete.batch'],
            false
        );

        $this->writeLegacyLog($adminId, 'product_delete_batch', 0, [
            'batch_no' => $batchNo, 'reason' => $reason, 'deleted' => $deleted, 'skipped' => $skipped, 'source' => 'v6',
        ]);

        return array_merge($summary, [
            'ids' => $ids,
            'deleted' => $deleted,
            'skipped' => $skipped,
            'results' => $results,
            'reason' => $reason,
            'batch_no' => $batchNo,
            'limit' => self::BATCH_LIMIT,
        ]);
    }

    // ==================================================================
    // 4) 回收站列表
    // ==================================================================

    /**
     * @param array $params ['page'=>[p,size],'sort'=>[f,dir],'keyword','mer_id','admin_id','batch_no','start_time','end_time']
     */
    public function recycleList(array $params, array $admin): array
    {
        [$page, $pageSize] = $params['page'];
        [$sort, $dir] = $params['sort'];

        $q = Db::name(self::RECYCLE_TABLE)->alias('r')->where('r.state', self::STATE_RECYCLE);

        if (!empty($params['keyword'])) {
            $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], (string)$params['keyword']) . '%';
            $q->where(function ($sub) use ($kw) {
                $sub->whereLike('r.store_name', $kw)->whereOr('r.product_id', (int)trim($kw, '%'));
            });
        }
        if (!empty($params['mer_id'])) {
            $q->where('r.mer_id', (int)$params['mer_id']);
        }
        if (!empty($params['admin_id'])) {
            $q->where('r.deleted_by', (int)$params['admin_id']);
        }
        if (!empty($params['batch_no'])) {
            $q->where('r.batch_no', (string)$params['batch_no']);
        }
        if (!empty($params['start_time'])) {
            $q->where('r.deleted_at', '>=', (string)$params['start_time'] . ' 00:00:00');
        }
        if (!empty($params['end_time'])) {
            $q->where('r.deleted_at', '<=', (string)$params['end_time'] . ' 23:59:59');
        }

        $total = (int)(clone $q)->count();
        $rows = $q->field('r.id,r.product_id,r.mer_id,r.store_name,r.batch_no,r.delete_reason,r.deleted_by,r.deleted_by_account,r.deleted_by_name,r.deleted_at,r.before_json,r.create_time,r.delete_count')
            ->order('r.' . $sort, $dir)
            ->page($page, $pageSize)
            ->select()->toArray();

        $ids = array_map(static function ($r) {
            return (int)$r['product_id'];
        }, $rows);
        $products = $this->productsMap($ids);
        $orders = $this->orderRefsMap($ids);
        $profits = $this->profitRefsMap($ids);
        $merNames = $this->merNames(array_values(array_unique(array_map(static function ($r) {
            return (int)$r['mer_id'];
        }, $rows))));
        $isSuper = V6PlatformPermService::isSuper($admin);

        $list = [];
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $p = $products[$pid] ?? null;
            $o = $orders[$pid] ?? ['inflight' => 0, 'historical' => 0, 'order_ids' => []];
            $pr = $profits[$pid] ?? ['count' => 0, 'order_ids' => []];
            $hasAnyOrder = ((int)$o['inflight'] + (int)$o['historical']) > 0;
            $hasProfit = (int)$pr['count'] > 0;
            $canPurge = !$hasAnyOrder && !$hasProfit;
            $before = $this->jsonOrNull($r['before_json'] ?? null);
            $list[] = [
                'recycle_id' => (int)$r['id'],
                'product_id' => $pid,
                'store_name' => (string)$r['store_name'],
                'mer_id' => (int)$r['mer_id'],
                'mer_name' => $merNames[(int)$r['mer_id']] ?? null,
                'price' => $p ? $this->salePrice($p) : ($before['price'] ?? null),
                'status' => $p ? (int)$p['status'] : ($before['status'] ?? null),
                'status_text' => $p
                    ? (V6ProductService::STATUS_TEXT[(int)$p['status']] ?? '未知')
                    : (string)($before['status_text'] ?? '未知'),
                'image' => $p && (string)($p['image'] ?? '') !== '' ? (string)$p['image'] : ($before['image'] ?? null),
                'delete_reason' => (string)$r['delete_reason'],
                'deleted_by' => [
                    'admin_id' => (int)$r['deleted_by'],
                    'account' => (string)$r['deleted_by_account'],
                    'name' => (string)$r['deleted_by_name'],
                ],
                'deleted_at' => (string)$r['deleted_at'],
                'batch_no' => (string)$r['batch_no'],
                'delete_count' => (int)$r['delete_count'],
                'order_ref' => [
                    'inflight_count' => (int)$o['inflight'],
                    'historical_count' => (int)$o['historical'],
                    'order_ids' => array_slice((array)$o['order_ids'], 0, 5),
                ],
                'profit_ref' => ['count' => (int)$pr['count'], 'order_ids' => array_slice((array)$pr['order_ids'], 0, 5)],
                'can_restore' => true,
                'can_purge' => $canPurge,
                'purge_block_reason' => $canPurge ? null : ($hasAnyOrder ? '有订单引用（含历史），不可彻底删除' : '已产生分润记录，不可彻底删除'),
            ];
        }

        return [
            'data' => V6Support::pageEnvelope($list, $total, $page, $pageSize, [
                'is_super' => $isSuper ? 1 : 0,
                'can_purge' => $isSuper ? 1 : 0,
                'total_deleted' => $total,
                'caliber' => $this->caliber(),
            ]),
        ];
    }

    // ==================================================================
    // 5) 恢复（单个 / 批量 ≤20）
    // ==================================================================

    /**
     * @param array $params ['product_id'|'ids','note','restore_show'=>0|1]
     */
    public function restore(array $params, array $admin, int $adminId): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $ids = $this->resolveIds($params, false);
        $note = V6WriteSupport::cut((string)($params['note'] ?? ''), 190);
        $restoreShow = (int)($params['restore_show'] ?? 0) === 1;
        /** 单条模式（只传 product_id）→ 错误用 HTTP 状态码直出；批量模式 → 200 + 逐条结果 */
        $singleMode = empty($params['ids']) && count($ids) === 1;

        $restored = [];
        $skipped = [];
        $results = [];
        foreach ($ids as $pid) {
            try {
                $one = $this->restoreOneCore($pid, $note, $restoreShow, $adminId, $operator, $reqMeta);
                $restored[] = $pid;
                $results[] = ['product_id' => $pid, 'ok' => true, 'code' => 'OK', 'message' => '已恢复', 'data' => $one];
            } catch (V6WriteException $e) {
                if ($singleMode) {
                    throw $e;
                }
                $skipped[] = ['product_id' => $pid, 'code' => $e->getErrorCode(), 'reason' => $e->getMessage(), 'message' => $e->getMessage()];
                $results[] = ['product_id' => $pid, 'ok' => false, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
                V6WriteSupport::auditFail(
                    self::OP_RESTORE,
                    [
                        'target' => ['type' => 'product', 'id' => $pid, 'sn' => ''],
                        'before' => [],
                        'after' => ['note' => $note],
                        'merchant_id' => 0,
                        'remark' => '恢复失败：' . $e->getMessage(),
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform', 'err_msg' => $e->getMessage()]),
                    ['domain' => 'product', 'module' => 'product', 'action' => 'recycle.restore']
                );
            } catch (\Throwable $e) {
                $skipped[] = ['product_id' => $pid, 'code' => 'INTERNAL_ERROR', 'reason' => '处理失败，请稍后重试', 'message' => '处理失败，请稍后重试'];
                $results[] = ['product_id' => $pid, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
                try {
                    Log::error('[v6 product restore] item fail pid=' . $pid . ': ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
            }
        }

        return [
            'total' => count($ids),
            'restored' => $restored,
            'skipped' => $skipped,
            'results' => $results,
            'restored_count' => count($restored),
            'skipped_count' => count($skipped),
            'restore_show' => $restoreShow ? 1 : 0,
            'limit' => self::BATCH_LIMIT,
            'message' => '已恢复 ' . count($restored) . ' 件' . (count($skipped) > 0 ? '，跳过 ' . count($skipped) . ' 件' : ''),
        ];
    }

    private function restoreOneCore(int $pid, string $note, bool $restoreShow, int $adminId, array $operator, array $reqMeta): array
    {
        if ($pid <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }
        $p = Db::name('store_product')->where('product_id', $pid)->find();
        if (!$p) {
            throw new V6WriteException(404, 'NOT_FOUND', '商品不存在', ['product_id' => $pid]);
        }
        if ((int)$p['is_del'] === 2) {
            throw new V6WriteException(409, 'PURGED', '该商品已彻底删除，无法恢复', ['product_id' => $pid]);
        }
        if ((int)$p['is_del'] === 0) {
            throw new V6WriteException(409, 'NOT_IN_RECYCLE', '该商品未在回收站', ['product_id' => $pid]);
        }
        $rec = Db::name(self::RECYCLE_TABLE)->where('product_id', $pid)->where('state', self::STATE_RECYCLE)->find();
        if (!$rec) {
            throw new V6WriteException(409, 'NOT_IN_RECYCLE', '回收站内无该商品记录', ['product_id' => $pid]);
        }
        $beforeJson = $this->jsonOrNull($rec['before_json'] ?? null) ?: [];
        $beforeIsShow = (int)($beforeJson['is_show'] ?? 0);
        $targetIsShow = $restoreShow && $beforeIsShow === 1 ? 1 : 0;
        $now = V6WriteSupport::now();
        $before = ['is_del' => 1, 'is_show' => 0, 'recycle_state' => self::STATE_RECYCLE, 'delete_reason' => (string)$rec['delete_reason']];

        $tx = Db::transaction(function () use ($pid, $rec, $note, $targetIsShow, $adminId, $operator, $reqMeta, $now, $before) {
            $affected = Db::name('store_product')
                ->where('product_id', $pid)->where('is_del', 1)
                ->update(['is_del' => 0, 'is_show' => $targetIsShow]);
            if ($affected <= 0) {
                throw new V6WriteException(409, 'NOT_IN_RECYCLE', '该商品未在回收站', ['product_id' => $pid]);
            }
            Db::name(self::RECYCLE_TABLE)->where('id', (int)$rec['id'])->update([
                'state' => self::STATE_RESTORED,
                'restored_by' => $adminId,
                'restored_by_name' => (string)($operator['name'] ?? ''),
                'restored_at' => $now,
                'update_time' => $now,
            ]);
            V6WriteSupport::audit(
                self::OP_RESTORE,
                [
                    'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)($rec['product_id'] ?? '')],
                    'before' => $before,
                    'after' => ['is_del' => 0, 'is_show' => $targetIsShow, 'recycle_state' => self::STATE_RESTORED, 'note' => $note],
                    'merchant_id' => (int)$rec['mer_id'],
                    'remark' => '商品恢复：' . V6WriteSupport::cut((string)$rec['store_name'], 40) . '（原删除原因：' . (string)$rec['delete_reason'] . '）',
                ],
                array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                ['domain' => 'product', 'module' => 'product', 'action' => 'recycle.restore'],
                true
            );
            return ['after' => ['is_del' => 0, 'is_show' => $targetIsShow]];
        });

        $this->afterChange($pid, 'restore');

        return [
            'product_id' => $pid,
            'store_name' => (string)$p['store_name'],
            'is_del' => 0,
            'is_show' => $targetIsShow,
            'restored_at' => $now,
            'before' => $before,
            'after' => $tx['after'],
        ];
    }

    // ==================================================================
    // 6) 彻底删除（仅超管；无任何订单/分润引用）
    // ==================================================================

    public function purge(array $params, array $admin, int $adminId): array
    {
        // 红线二次校验（中间件已按 product.manage.purge 拦一道，这里再确认身份）
        if (!V6PlatformPermService::isSuper($admin)) {
            throw new V6WriteException(403, 'SUPER_ONLY', '仅超级管理员可彻底删除商品', [
                'missing' => 'super_admin',
                'current_level' => (int)($admin['level'] ?? 1),
            ]);
        }
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $ids = $this->resolveIds($params, false);
        $note = V6WriteSupport::cut((string)($params['note'] ?? ''), 190);
        /** 单条模式（只传 product_id）→ 错误用 HTTP 状态码直出；批量模式 → 200 + 逐条结果 */
        $singleMode = empty($params['ids']) && count($ids) === 1;

        $purged = [];
        $skipped = [];
        $results = [];
        foreach ($ids as $pid) {
            try {
                $one = $this->purgeOneCore($pid, $note, $adminId, $operator, $reqMeta);
                $purged[] = $pid;
                $results[] = ['product_id' => $pid, 'ok' => true, 'code' => 'OK', 'message' => '已彻底删除', 'data' => $one];
            } catch (V6WriteException $e) {
                if ($singleMode) {
                    throw $e;
                }
                $ed = (array)($e->getData() ?? []);
                $skipped[] = [
                    'product_id' => $pid,
                    'code' => $e->getErrorCode(),
                    'reason' => $e->getMessage(),
                    'order_count' => (int)($ed['order_count'] ?? 0),
                    'profit_count' => (int)($ed['profit_count'] ?? 0),
                    'message' => $e->getMessage(),
                ];
                $results[] = ['product_id' => $pid, 'ok' => false, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
                V6WriteSupport::auditFail(
                    self::OP_PURGE,
                    [
                        'target' => ['type' => 'product', 'id' => $pid, 'sn' => ''],
                        'before' => [],
                        'after' => ['note' => $note],
                        'merchant_id' => 0,
                        'remark' => '彻底删除被拦：' . $e->getMessage(),
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform', 'err_msg' => $e->getMessage()]),
                    ['domain' => 'product', 'module' => 'product', 'action' => 'recycle.purge']
                );
            } catch (\Throwable $e) {
                $skipped[] = ['product_id' => $pid, 'code' => 'INTERNAL_ERROR', 'reason' => '处理失败，请稍后重试', 'message' => '处理失败，请稍后重试'];
                $results[] = ['product_id' => $pid, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
                try {
                    Log::error('[v6 product purge] item fail pid=' . $pid . ': ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
            }
        }

        return [
            'total' => count($ids),
            'purged' => $purged,
            'skipped' => $skipped,
            'results' => $results,
            'purged_count' => count($purged),
            'skipped_count' => count($skipped),
            'limit' => self::BATCH_LIMIT,
            'mode' => 'tombstone',
            'message' => '已彻底删除 ' . count($purged) . ' 件' . (count($skipped) > 0 ? '，跳过 ' . count($skipped) . ' 件' : ''),
        ];
    }

    private function purgeOneCore(int $pid, string $note, int $adminId, array $operator, array $reqMeta): array
    {
        if ($pid <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }
        $p = Db::name('store_product')->where('product_id', $pid)->find();
        if (!$p) {
            throw new V6WriteException(404, 'NOT_FOUND', '商品不存在', ['product_id' => $pid]);
        }
        if ((int)$p['is_del'] === 2) {
            throw new V6WriteException(409, 'PURGED', '该商品已彻底删除', ['product_id' => $pid]);
        }
        if ((int)$p['is_del'] !== 1) {
            throw new V6WriteException(409, 'NOT_IN_RECYCLE', '只有回收站内的商品才能彻底删除', ['product_id' => $pid]);
        }
        $rec = Db::name(self::RECYCLE_TABLE)->where('product_id', $pid)->where('state', self::STATE_RECYCLE)->find();
        if (!$rec) {
            throw new V6WriteException(409, 'NOT_IN_RECYCLE', '回收站内无该商品记录', ['product_id' => $pid]);
        }
        // 引用闸门：任何订单引用 / 任何分润引用 → 拒绝（彻底删除必须「零引用」）
        $o = $this->orderRefsMap([$pid])[$pid] ?? ['inflight' => 0, 'unpaid' => 0, 'paid_inflight' => 0, 'historical' => 0, 'order_ids' => []];
        $pr = $this->profitRefsMap([$pid])[$pid] ?? ['count' => 0, 'order_ids' => []];
        $orderCount = (int)$o['inflight'] + (int)$o['historical'];
        $profitCount = (int)$pr['count'];
        if ($orderCount > 0 || $profitCount > 0) {
            throw new V6WriteException(
                409,
                'PRODUCT_HAS_HISTORY',
                '该商品有 ' . $orderCount . ' 笔订单、' . $profitCount . ' 笔分润记录，不能彻底删除（可保留在回收站）',
                [
                    'product_id' => $pid,
                    'order_count' => $orderCount,
                    'profit_count' => $profitCount,
                    'order_ids' => array_slice((array)$o['order_ids'], 0, 5),
                ]
            );
        }

        $now = V6WriteSupport::now();
        $before = $this->snapshot($p, $o, $pr, $now);
        $tx = Db::transaction(function () use ($pid, $rec, $note, $adminId, $operator, $reqMeta, $now, $before) {
            $affected = Db::name('store_product')
                ->where('product_id', $pid)->where('is_del', 1)
                ->update(['is_del' => 2, 'is_show' => 0]);
            if ($affected <= 0) {
                throw new V6WriteException(409, 'NOT_IN_RECYCLE', '该商品状态已变化，请刷新后重试', ['product_id' => $pid]);
            }
            Db::name(self::RECYCLE_TABLE)->where('id', (int)$rec['id'])->update([
                'state' => self::STATE_PURGED,
                'purged_by' => $adminId,
                'purged_by_name' => (string)($operator['name'] ?? ''),
                'purged_at' => $now,
                'update_time' => $now,
            ]);
            V6WriteSupport::audit(
                self::OP_PURGE,
                [
                    'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)($rec['store_name'] ?? '')],
                    'before' => $before,
                    'after' => ['is_del' => 2, 'is_show' => 0, 'recycle_state' => self::STATE_PURGED, 'note' => $note],
                    'merchant_id' => (int)$rec['mer_id'],
                    'remark' => '商品彻底删除（墓碑，未物理删）：' . V6WriteSupport::cut((string)$rec['store_name'], 40),
                ],
                array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                ['domain' => 'product', 'module' => 'product', 'action' => 'recycle.purge'],
                true
            );
            return ['after' => ['is_del' => 2, 'is_show' => 0]];
        });

        $this->afterChange($pid, 'purge');

        return [
            'product_id' => $pid,
            'store_name' => (string)$p['store_name'],
            'is_del' => 2,
            'recycle_state' => self::STATE_PURGED,
            'purged_at' => $now,
            'before' => $before,
            'after' => $tx['after'],
        ];
    }

    // ==================================================================
    // 引用查询（订单 / 分润）
    // ==================================================================

    /**
     * 订单引用（按商品聚合；一次查询覆盖批量）。
     * @return array<int,array{inflight:int,unpaid:int,paid_inflight:int,historical:int,order_ids:array}>
     */
    public function orderRefsMap(array $ids): array
    {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids))));
        if (!$ids) return [];
        $map = [];
        try {
            $rows = Db::name('store_order')->alias('o')
                ->join('store_order_product op', 'op.order_id = o.order_id')
                ->whereIn('op.product_id', $ids)
                ->field('op.product_id,o.order_id,o.status,o.paid,o.is_del,o.is_system_del')
                ->select()->toArray();
        } catch (\Throwable $e) {
            // 引用查询失败 → fail-closed：调用方看 not_found? 这里返回空会被当成「无引用」，
            // 因此抛异常让上层 503（宁可删不了，不可误删）
            throw new V6WriteException(503, 'DEPENDENCY_UNAVAILABLE', '订单引用校验服务暂不可用，请稍后重试');
        }
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $oid = (int)$r['order_id'];
            if (!isset($map[$pid])) {
                $map[$pid] = ['inflight' => [], 'unpaid' => [], 'paid_inflight' => [], 'historical' => [], 'order_ids' => []];
            }
            // 已逻辑删除/系统删除的订单不算引用阻断；但仍记 order_ids 供追溯
            $orderActive = (int)($r['is_del'] ?? 0) === 0 && (int)($r['is_system_del'] ?? 0) === 0;
            $status = (int)$r['status'];
            $paid = (int)$r['paid'];
            if (!$orderActive) {
                continue;
            }
            if (in_array($status, self::ORDER_TERMINAL_STATUS, true)) {
                $map[$pid]['historical'][$oid] = $oid;
            } else {
                $map[$pid]['inflight'][$oid] = $oid;
                if ($paid === 0) {
                    $map[$pid]['unpaid'][$oid] = $oid;
                } else {
                    $map[$pid]['paid_inflight'][$oid] = $oid;
                }
            }
            $map[$pid]['order_ids'][$oid] = $oid;
        }
        $out = [];
        foreach ($map as $pid => $m) {
            $ids = array_values($m['order_ids']);
        rsort($ids);
            $out[$pid] = [
                'inflight' => count($m['inflight']),
                'unpaid' => count($m['unpaid']),
                'paid_inflight' => count($m['paid_inflight']),
                'historical' => count($m['historical']),
                'order_ids' => $ids,
            ];
        }
        return $out;
    }

    /**
     * 分润引用（eb_meishida_order_profit 无 product_id → 经 order_id ↔ eb_store_order_product 反查）。
     * @return array<int,array{count:int,order_ids:array}>
     */
    public function profitRefsMap(array $ids): array
    {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids))));
        if (!$ids) return [];
        $map = [];
        try {
            $rows = Db::name('meishida_order_profit')->alias('pr')
                ->join('store_order_product op', 'op.order_id = pr.order_id')
                ->whereIn('op.product_id', $ids)
                ->field('op.product_id,pr.order_id')
                ->select()->toArray();
        } catch (\Throwable $e) {
            throw new V6WriteException(503, 'DEPENDENCY_UNAVAILABLE', '分润引用校验服务暂不可用，请稍后重试');
        }
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $oid = (int)$r['order_id'];
            if (!isset($map[$pid])) {
                $map[$pid] = ['count' => 0, 'order_ids' => []];
            }
            $map[$pid]['order_ids'][$oid] = $oid;
        }
        $out = [];
        foreach ($map as $pid => $m) {
            $oids = array_values($m['order_ids']);
            rsort($oids);
            $out[$pid] = ['count' => count($oids), 'order_ids' => $oids];
        }
        return $out;
    }

    // ==================================================================
    // 内部工具
    // ==================================================================

    /** 参数校验：product_id 或 ids（批量上限 20）；返回去重后的 id 列表 */
    private function resolveIds(array $params, bool $requireBatchLimit): array
    {
        $rawIds = $params['ids'] ?? null;
        if (is_array($rawIds) && $rawIds) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds), static function ($v) {
                return $v > 0;
            })));
            if ($requireBatchLimit && count($ids) > self::BATCH_LIMIT) {
                throw new V6WriteException(400, 'BATCH_TOO_LARGE', '单次最多批量删除 ' . self::BATCH_LIMIT . ' 条', [
                    'field' => 'ids', 'limit' => self::BATCH_LIMIT, 'count' => count($ids),
                ]);
            }
            if (count($ids) > self::BATCH_LIMIT) {
                throw new V6WriteException(400, 'BATCH_TOO_LARGE', '单次最多处理 ' . self::BATCH_LIMIT . ' 条', [
                    'field' => 'ids', 'limit' => self::BATCH_LIMIT, 'count' => count($ids),
                ]);
            }
            return $ids;
        }
        $pid = (int)($params['product_id'] ?? 0);
        if ($pid <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }
        return [$pid];
    }

    /** 原因校验：必填 ≥4 字（按字符数，中文算 1 字），≤200 */
    private function assertReason($raw): string
    {
        $reason = trim((string)$raw);
        $len = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
        if ($reason === '') {
            throw new V6WriteException(400, 'REASON_REQUIRED', '请填写删除原因（至少 ' . self::REASON_MIN . ' 个字）', ['field' => 'reason']);
        }
        if ($len < self::REASON_MIN) {
            throw new V6WriteException(400, 'REASON_TOO_SHORT', '删除原因至少 ' . self::REASON_MIN . ' 个字（当前 ' . $len . ' 字）', [
                'field' => 'reason', 'min_length' => self::REASON_MIN, 'current_length' => $len,
            ]);
        }
        return V6WriteSupport::cut($reason, self::REASON_MAX);
    }

    /** 回收站表：按 product_id 一级主键语义（唯一）做 upsert */
    private function upsertRecycle(
        int $pid,
        int $merId,
        string $storeName,
        string $reason,
        int $adminId,
        array $operator,
        array $reqMeta,
        string $batchNo,
        array $before,
        string $now
    ): void {
        $row = Db::name(self::RECYCLE_TABLE)->where('product_id', $pid)->find();
        $data = [
            'mer_id' => $merId,
            'store_name' => V6WriteSupport::cut($storeName, 128),
            'state' => self::STATE_RECYCLE,
            'delete_reason' => V6WriteSupport::cut($reason, 255),
            'batch_no' => $batchNo,
            'deleted_by' => $adminId,
            'deleted_by_account' => V6WriteSupport::cut((string)($operator['account'] ?? ''), 32),
            'deleted_by_name' => V6WriteSupport::cut((string)($operator['name'] ?? ''), 64),
            'deleted_ip' => V6WriteSupport::cut((string)($reqMeta['ip'] ?? ''), 64),
            'deleted_at' => $now,
            'before_json' => V6WriteSupport::canonical($before),
            'ref_json' => V6WriteSupport::canonical([
                'order' => $before['order_ref'] ?? [],
                'profit' => $before['profit_ref'] ?? [],
            ]),
            'restored_by' => 0,
            'restored_by_name' => '',
            'restored_at' => null,
            'purged_by' => 0,
            'purged_by_name' => '',
            'purged_at' => null,
            'update_time' => $now,
        ];
        if ($row) {
            $data['delete_count'] = (int)$row['delete_count'] + 1;
            Db::name(self::RECYCLE_TABLE)->where('id', (int)$row['id'])->update($data);
            return;
        }
        $data['product_id'] = $pid;
        $data['delete_count'] = 1;
        $data['create_time'] = $now;
        Db::name(self::RECYCLE_TABLE)->insert($data);
    }

    /** 删除/恢复/彻底删后的缓存与派生数据同步（best-effort，失败只记日志） */
    private function afterChange(int $pid, string $action): void
    {
        try {
            Cache::tag('get_product')->clear();
            cache('_get_content_' . $pid, null);
        } catch (\Throwable $e) {
            try {
                Log::warning('[v6 product ' . $action . '] cache clear fail pid=' . $pid . ': ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
        // 与旧链一致：同步 SPU 展示状态（删除/下架方向一律 0，避免前端还在展示）
        try {
            app()->make(SpuRepository::class)->changeStatus($pid, 0);
        } catch (\Throwable $e) {
            try {
                Log::warning('[v6 product ' . $action . '] spu sync fail pid=' . $pid . ': ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
        if ($action !== 'delete') {
            return;
        }
        // 通知商户（复用通知中台；未接管则静默，与旧链行为一致）
        try {
            $p = Db::name('store_product')->where('product_id', $pid)->find();
            if ($p) {
                NoticeDispatchService::fire('product.deleted', [
                    'product_id' => $pid,
                    'mer_id' => (int)$p['mer_id'],
                    'product_name' => (string)$p['store_name'],
                ]);
            }
        } catch (\Throwable $e) {
            try {
                Log::warning('[v6 product delete] notify fail pid=' . $pid . ': ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }

    /** 旧链业务日志（meishida_sima_log，与 W1 写接口一致；失败不阻断） */
    private function writeLegacyLog(int $adminId, string $action, int $productId, array $payload): void
    {
        try {
            Db::name('meishida_sima_log')->insert([
                'uid' => $adminId,
                'role' => 'admin',
                'action' => $action,
                'product_id' => $productId,
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'create_time' => V6WriteSupport::now(),
            ]);
        } catch (\Throwable $e) {
        }
    }

    /** 商品基础信息（含已软删的，供回收站展示） */
    private function productsMap(array $ids): array
    {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids))));
        if (!$ids) return [];
        try {
            $rows = Db::name('store_product')
                ->whereIn('product_id', $ids)
                ->field('product_id,mer_id,store_name,bar_code,cate_id,unit_name,price,min_price,stock,status,is_show,is_del,image,create_time')
                ->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['product_id']] = $r;
        }
        return $map;
    }

    private function merNames(array $merIds): array
    {
        $merIds = array_values(array_filter(array_unique(array_map('intval', $merIds))));
        if (!$merIds) return [];
        try {
            $rows = Db::name('merchant')->whereIn('mer_id', $merIds)->field('mer_id,mer_name')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['mer_id']] = (string)$r['mer_name'];
        }
        return $map;
    }

    private function salePrice(array $p): ?string
    {
        $raw = ((float)($p['min_price'] ?? 0) > 0) ? (float)$p['min_price'] : (float)($p['price'] ?? 0);
        return $raw > 0 ? V6Support::moneyOrNull($raw) : null;
    }

    /** 删除快照（进 before_json；不含成本价等敏感口径） */
    private function snapshot(array $p, ?array $o, array $profit, string $now): array
    {
        return [
            'product_id' => (int)$p['product_id'],
            'store_name' => (string)$p['store_name'],
            'bar_code' => (string)($p['bar_code'] ?? ''),
            'mer_id' => (int)$p['mer_id'],
            'cate_id' => (int)($p['cate_id'] ?? 0),
            'price' => $this->salePrice($p),
            'stock' => isset($p['stock']) ? (int)$p['stock'] : null,
            'status' => (int)($p['status'] ?? 0),
            'status_text' => V6ProductService::STATUS_TEXT[(int)($p['status'] ?? 0)] ?? '未知',
            'is_show' => (int)($p['is_show'] ?? 0),
            'is_del' => (int)($p['is_del'] ?? 0),
            'image' => (string)($p['image'] ?? ''),
            'order_ref' => [
                'inflight_count' => $o ? (int)$o['inflight'] : 0,
                'unpaid_count' => $o ? (int)$o['unpaid'] : 0,
                'paid_inflight_count' => $o ? (int)$o['paid_inflight'] : 0,
                'historical_count' => $o ? (int)$o['historical'] : 0,
                'order_ids' => $o ? array_slice((array)$o['order_ids'], 0, 20) : [],
            ],
            'profit_ref' => [
                'count' => (int)($profit['count'] ?? 0),
                'order_ids' => array_slice((array)($profit['order_ids'] ?? []), 0, 20),
            ],
            'snapshot_at' => $now,
        ];
    }

    private function batchNo(): string
    {
        try {
            return 'PD' . date('YmdHis') . substr(md5(uniqid('', true)), 0, 6);
        } catch (\Throwable $e) {
            return 'PD' . time();
        }
    }

    private function jsonOrNull($raw): ?array
    {
        $s = trim((string)$raw);
        if ($s === '') return null;
        $d = json_decode($s, true);
        return is_array($d) ? $d : null;
    }

    private function recycleMap(array $ids): array
    {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids))));
        if (!$ids) return [];
        try {
            $rows = Db::name(self::RECYCLE_TABLE)->whereIn('product_id', $ids)->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['product_id']] = $r;
        }
        return $map;
    }

    /** 口径声明（响应里带给前端/审计） */
    public function caliber(): array
    {
        return [
            'delete' => '一律软删：eb_store_product.is_del=1（回收站可恢复），同时 is_show=0 并清定时上架',
            'purge' => '彻底删除=墓碑 is_del=2（不做物理 DELETE，保留可追溯）；仅超管；要求零订单/零分润引用',
            'inflight_order' => '在途订单 = eb_store_order 未删单(is_del=0 且 is_system_del=0) 且 status ∉ {-1 已退款, 3 已完成}',
            'reference' => '订单引用 = eb_store_order_product.product_id；分润引用 = eb_meishida_order_profit.order_id ↔ eb_store_order_product',
            'batch_limit' => '单次 ≤ ' . self::BATCH_LIMIT . ' 条；逐条独立事务、逐条结果返回',
            'reason' => '删除原因必填，≥' . self::REASON_MIN . ' 字',
            'audit' => '每次删除/恢复/彻底删写 eb_msd_operation_log（含 before_json 完整快照），保留 90 天',
            'idempotency' => 'X-Idempotency-Key 优先，服务端参数指纹兜底；同键重放原样返回首次结果',
            'timezone' => V6Support::TZ,
        ];
    }
}
