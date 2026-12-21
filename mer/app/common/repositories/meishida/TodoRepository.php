<?php
// +----------------------------------------------------------------------
// | 每食达 · 平台待办 Lite（1.0.269）
// | 只读聚合 5 类待办：入驻审核 / 商品审核 / 售后待处理 / 提现待审核 / 求购待处理
// |
// | 口径（2026-12-15 生产只读核对；计数实时取自业务表，不依赖消息表、不落库）：
// |   1) join       eb_meishida_beta_apply   is_del=0 AND status IN (0,3,4)
// |                  待审核=0 / 待补件=3 / 待复审(已驳回待重提)=4；status=1(跟进中)、2(已通过) 不计
// |   2) product    eb_meishida_product_ext JOIN eb_store_product(is_del=0)
// |                  audit_status=1 待审 / audit_status=2 驳回待改；草稿 0、无商品行 不计
// |   3) after_sale eb_meishida_after_sale    is_del=0 AND (status=1 OR (status=2 AND COALESCE(refund_status,0) IN (-1,0)))
// |                  待审核=1 / 退款失败待重试=-1 / 待人工退款=0；已退款/退款中/已拒绝/已撤销 不计
// |   4) withdraw   eb_meishida_withdraw      status=0（待审核；status=1 待打款不纳入本期）
// |   5) rfq        eb_meishida_rfq           is_del=0 AND status IN (1,2,3)
// |                  待审核=1 / 新求购=2且无报价 / 待撮合=2且已有报价 / 待选报价=3；status=4(已选商)及之后 不计
// |
// | 只读：本类仅 SELECT；不新增业务表/索引/视图（当前待办量级 44 条，无需索引）。
// | 红点口径 = 待处理数量（非未读；已读/忽略后置）。
// | 列表排序 = 等待最久优先（等待起点升序）；「全部」= 5 类归并后同一排序、分页。
// | 单类异常降级：计数失败该类型 count=null 并标 error/degraded，其余类型照常返回。
// | 单类列表（all 归并）每类最多取 500 条（ALL_LIST_CAP_PER_TYPE）；超出时由该类分 tab 查看。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class TodoRepository
{
    const TYPE_JOIN = 'join';
    const TYPE_PRODUCT = 'product';
    const TYPE_AFTER_SALE = 'after_sale';
    const TYPE_WITHDRAW = 'withdraw';
    const TYPE_RFQ = 'rfq';
    const TYPE_ALL = 'all';

    /** 固定展示顺序 */
    const TYPES = [
        self::TYPE_JOIN,
        self::TYPE_PRODUCT,
        self::TYPE_AFTER_SALE,
        self::TYPE_WITHDRAW,
        self::TYPE_RFQ,
    ];

    const TYPE_LABELS = [
        self::TYPE_JOIN => '入驻审核',
        self::TYPE_PRODUCT => '商品审核',
        self::TYPE_AFTER_SALE => '售后待处理',
        self::TYPE_WITHDRAW => '提现待审核',
        self::TYPE_RFQ => '求购待处理',
    ];

    const TYPE_HINTS = [
        self::TYPE_JOIN => '待审核 / 待补件 / 待复审（已驳回待重提）；待审超 24h 标红（SLA）',
        self::TYPE_PRODUCT => '待审 / 驳回待改；在「每食达→审核与风控→商品审核」处理',
        self::TYPE_AFTER_SALE => '待审核 / 退款失败待重试 / 待人工退款',
        self::TYPE_WITHDRAW => '待审核（status=0）；待打款不纳入本期',
        self::TYPE_RFQ => '待审核 / 新求购 / 待撮合 / 待选报价',
    ];

    const TYPE_ALIASES = [
        '' => self::TYPE_ALL,
        'all' => self::TYPE_ALL,
        'join' => self::TYPE_JOIN,
        'apply' => self::TYPE_JOIN,
        'beta_apply' => self::TYPE_JOIN,
        'beta-apply' => self::TYPE_JOIN,
        'product' => self::TYPE_PRODUCT,
        'products' => self::TYPE_PRODUCT,
        'after_sale' => self::TYPE_AFTER_SALE,
        'after-sale' => self::TYPE_AFTER_SALE,
        'aftersale' => self::TYPE_AFTER_SALE,
        'withdraw' => self::TYPE_WITHDRAW,
        'rfq' => self::TYPE_RFQ,
        'market' => self::TYPE_RFQ,
    ];

    /** 现有处理页（商品审核已迁到 mer 后台「每食达→审核与风控→商品审核」） */
    const PAGE = [
        self::TYPE_JOIN => '/admin/meishida/beta-apply',
        self::TYPE_PRODUCT => '/admin/meishida/product-audit',
        'product_rejected' => '/admin/meishida/product-audit?status=2',
        self::TYPE_AFTER_SALE => '/admin/meishida/after-sale',
        self::TYPE_WITHDRAW => '/admin/meishida/settlement?tab=withdraw&status=0',
        self::TYPE_RFQ => '/admin/meishida/market-manage?tab=rfq',
    ];

    /** 默认每页 10（与 BaseController::getPage() 默认一致；前端页面显式传 limit=10） */
    const DEFAULT_LIMIT = 10;
    const MAX_LIMIT = 100;
    const ALL_LIST_CAP_PER_TYPE = 500;

    const JOIN_STATUS_TEXT = [0 => '待审核', 3 => '待补件', 4 => '待复审'];
    const AFTER_SALE_TYPE_TEXT = [1 => '货损', 2 => '少件', 3 => '其他'];
    const RFQ_STATUS_TEXT = [1 => '待审核', 2 => '待撮合', 3 => '待选报价'];
    const WITHDRAW_SOURCE_TEXT = ['profit' => '分润收益', 'reward' => '推广奖励'];

    // ======================================================================
    // 对外：类型归一
    // ======================================================================

    /**
     * 归一待办类型；非法返回 null（由控制器返回 400）。
     */
    public function normalizeType(string $type): ?string
    {
        $key = strtolower(trim($type));
        if ($key === '') $key = self::TYPE_ALL;
        return self::TYPE_ALIASES[$key] ?? null;
    }

    // ======================================================================
    // 对外：汇总
    // ======================================================================

    /**
     * 5 类待办汇总（计数实时取自业务表；含 breakdown / 跳转 / 当前管理员可达性）。
     *
     * @param array $access [type => ['can_access' => bool, 'access_note' => string]]（控制器按当前管理员实时判权）
     * @return array{total:int,types:array,degraded:bool,degraded_types:array,generated_at:string}
     */
    public function summary(array $access = []): array
    {
        $counts = $this->rawCounts(self::TYPES);
        $total = 0;
        $degraded = [];
        $types = [];
        foreach (self::TYPES as $t) {
            $c = $counts[$t];
            $err = !empty($c['error']);
            if ($err) {
                $degraded[] = $t;
            } else {
                $total += (int)$c['count'];
            }
            $a = $access[$t] ?? [];
            $types[] = [
                'type' => $t,
                'label' => self::TYPE_LABELS[$t],
                'count' => $err ? null : (int)$c['count'],
                'error' => $err,
                'breakdown' => $this->breakdownOut($t, (array)($c['breakdown'] ?? [])),
                'url' => $this->typeUrl($t),
                'action_text' => $this->typeActionText($t),
                'external' => false,
                'can_access' => !empty($a['can_access']),
                'access_note' => (string)($a['access_note'] ?? ''),
                'hint' => self::TYPE_HINTS[$t] ?? '',
            ];
        }
        return [
            'total' => $total,
            'types' => $types,
            'degraded' => count($degraded) > 0,
            'degraded_types' => $degraded,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    // ======================================================================
    // 对外：列表
    // ======================================================================

    /**
     * 待办列表（type=单类或 all；等待最久优先；分页）。
     *
     * @param string $type 已归一或原始类型（内部再归一）
     * @param int    $page 从 1 开始
     * @param int    $limit 1..MAX_LIMIT
     * @param array  $access 同 summary()
     * @return array
     */
    public function lst(string $type, int $page, int $limit, array $access = []): array
    {
        $norm = $this->normalizeType($type);
        if ($norm === null) $norm = self::TYPE_ALL;
        $page = max(1, (int)$page);
        $limit = max(1, min(self::MAX_LIMIT, (int)$limit ?: self::DEFAULT_LIMIT));
        $gen = date('Y-m-d H:i:s');

        // 单类
        if ($norm !== self::TYPE_ALL) {
            $counts = $this->rawCounts([$norm]);
            $c = $counts[$norm];
            $a = $access[$norm] ?? [];
            $list = [];
            $err = !empty($c['error']);
            if (!$err) {
                try {
                    $list = $this->fetchType($norm, $limit, ($page - 1) * $limit);
                } catch (\Throwable $e) {
                    $this->logError($norm, $e);
                    $err = true;
                    $list = [];
                }
            }
            return [
                'type' => $norm,
                'label' => self::TYPE_LABELS[$norm],
                'total' => $err ? 0 : (int)$c['count'],
                'page' => $page,
                'limit' => $limit,
                'list' => $list,
                'error' => $err,
                'degraded' => $err,
                'degraded_types' => $err ? [$norm] : [],
                'can_access' => !empty($a['can_access']),
                'access_note' => (string)($a['access_note'] ?? ''),
                'external' => false,
                'generated_at' => $gen,
            ];
        }

        // 全部：各类取前 page*limit（上限 ALL_LIST_CAP_PER_TYPE）→ 归并排序 → 切片
        $counts = $this->rawCounts(self::TYPES);
        $take = min(self::ALL_LIST_CAP_PER_TYPE, $page * $limit);
        $merged = [];
        $degraded = [];
        foreach (self::TYPES as $t) {
            if (!empty($counts[$t]['error'])) {
                $degraded[] = $t;
                continue;
            }
            try {
                $merged = array_merge($merged, $this->fetchType($t, $take, 0));
            } catch (\Throwable $e) {
                $this->logError($t, $e);
                $degraded[] = $t;
            }
        }
        $degraded = array_values(array_unique($degraded));
        $total = 0;
        foreach (self::TYPES as $t) {
            if (!in_array($t, $degraded, true) && empty($counts[$t]['error'])) {
                $total += (int)$counts[$t]['count'];
            }
        }
        usort($merged, function ($a, $b) {
            $ta = $this->toTs($a['wait_since'] ?? null);
            $tb = $this->toTs($b['wait_since'] ?? null);
            $ta = $ta > 0 ? $ta : PHP_INT_MAX;
            $tb = $tb > 0 ? $tb : PHP_INT_MAX;
            if ($ta !== $tb) return $ta <=> $tb;
            $oa = array_search($a['type'] ?? '', self::TYPES, true);
            $ob = array_search($b['type'] ?? '', self::TYPES, true);
            $oa = $oa === false ? 99 : $oa;
            $ob = $ob === false ? 99 : $ob;
            if ($oa !== $ob) return $oa <=> $ob;
            return ((int)($a['id'] ?? 0)) <=> ((int)($b['id'] ?? 0));
        });
        $list = array_slice($merged, ($page - 1) * $limit, $limit);
        return [
            'type' => self::TYPE_ALL,
            'label' => '全部待办',
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'list' => array_values($list),
            'error' => false,
            'degraded' => count($degraded) > 0,
            'degraded_types' => $degraded,
            'capped_per_type' => self::ALL_LIST_CAP_PER_TYPE,
            'generated_at' => $gen,
        ];
    }

    // ======================================================================
    // 计数（各类型；失败降级为 error=true 而非整体 500）
    // ======================================================================

    /**
     * @param array $types
     * @return array [type => ['count'=>int|null,'breakdown'=>array,'error'=>bool]]
     */
    private function rawCounts(array $types): array
    {
        $out = [];
        foreach ($types as $t) {
            try {
                switch ($t) {
                    case self::TYPE_JOIN:
                        $out[$t] = $this->countJoin();
                        break;
                    case self::TYPE_PRODUCT:
                        $out[$t] = $this->countProduct();
                        break;
                    case self::TYPE_AFTER_SALE:
                        $out[$t] = $this->countAfterSale();
                        break;
                    case self::TYPE_WITHDRAW:
                        $out[$t] = $this->countWithdraw();
                        break;
                    case self::TYPE_RFQ:
                        $out[$t] = $this->countRfq();
                        break;
                    default:
                        $out[$t] = ['count' => 0, 'breakdown' => [], 'error' => false];
                }
            } catch (\Throwable $e) {
                $this->logError($t, $e);
                $out[$t] = ['count' => null, 'breakdown' => [], 'error' => true];
            }
        }
        return $out;
    }

    /** 入驻：eb_meishida_beta_apply status IN (0,3,4) */
    private function countJoin(): array
    {
        $rows = Db::name('meishida_beta_apply')
            ->where('is_del', 0)
            ->whereIn('status', [0, 3, 4])
            ->field('status,COUNT(*) AS c')
            ->group('status')
            ->select()->toArray();
        $map = [0 => 0, 3 => 0, 4 => 0];
        foreach ($rows as $r) {
            $s = (int)$r['status'];
            if (isset($map[$s])) $map[$s] = (int)$r['c'];
        }
        $base = self::PAGE[self::TYPE_JOIN];
        return [
            'count' => $map[0] + $map[3] + $map[4],
            'breakdown' => [
                ['key' => 'pending', 'label' => '待审核', 'count' => $map[0], 'url' => $base . '?status=0'],
                ['key' => 'returned', 'label' => '待补件', 'count' => $map[3], 'url' => $base . '?status=3'],
                ['key' => 'rejected', 'label' => '待复审', 'count' => $map[4], 'url' => $base . '?status=4'],
            ],
            'error' => false,
        ];
    }

    /** 商品：eb_meishida_product_ext JOIN eb_store_product(is_del=0)，audit_status IN (1,2) */
    private function countProduct(): array
    {
        $rows = Db::name('meishida_product_ext')->alias('e')
            ->join('store_product p', 'p.product_id = e.product_id')
            ->where('p.is_del', 0)
            ->whereIn('e.audit_status', [1, 2])
            ->field('e.audit_status,COUNT(*) AS c')
            ->group('e.audit_status')
            ->select()->toArray();
        $map = [1 => 0, 2 => 0];
        foreach ($rows as $r) {
            $s = (int)$r['audit_status'];
            if (isset($map[$s])) $map[$s] = (int)$r['c'];
        }
        return [
            'count' => $map[1] + $map[2],
            'breakdown' => [
                ['key' => 'pending', 'label' => '待审', 'count' => $map[1], 'url' => self::PAGE[self::TYPE_PRODUCT]],
                ['key' => 'rejected', 'label' => '驳回待改', 'count' => $map[2], 'url' => self::PAGE['product_rejected']],
            ],
            'error' => false,
        ];
    }

    /** 售后：待审核(status=1) + 已同意但退款失败(-1)/待人工退款(0) */
    private function countAfterSale(): array
    {
        $rows = Db::name('meishida_after_sale')
            ->where('is_del', 0)
            ->whereRaw('(status = 1 OR (status = 2 AND COALESCE(refund_status, 0) IN (-1, 0)))')
            ->field('status,refund_status,COUNT(*) AS c')
            ->group('status,refund_status')
            ->select()->toArray();
        $wait = 0;
        $fail = 0;
        $none = 0;
        foreach ($rows as $r) {
            $st = (int)$r['status'];
            $rs = $r['refund_status'] === null ? 0 : (int)$r['refund_status'];
            $c = (int)$r['c'];
            if ($st === 1) $wait += $c;
            elseif ($st === 2 && $rs === -1) $fail += $c;
            elseif ($st === 2) $none += $c;
        }
        $base = self::PAGE[self::TYPE_AFTER_SALE];
        return [
            'count' => $wait + $fail + $none,
            'breakdown' => [
                ['key' => 'wait', 'label' => '待审核', 'count' => $wait, 'url' => $base . '?status=1'],
                ['key' => 'refund_fail', 'label' => '退款失败待重试', 'count' => $fail, 'url' => $base . '?only_fail=1'],
                ['key' => 'refund_none', 'label' => '待人工退款', 'count' => $none, 'url' => $base . '?status=2&refund_status=0'],
            ],
            'error' => false,
        ];
    }

    /** 提现：eb_meishida_withdraw status=0（待审核） */
    private function countWithdraw(): array
    {
        $count = (int)Db::name('meishida_withdraw')->where('status', 0)->count();
        return [
            'count' => $count,
            'breakdown' => [
                ['key' => 'pending', 'label' => '待审核', 'count' => $count, 'url' => self::PAGE[self::TYPE_WITHDRAW]],
            ],
            'error' => false,
        ];
    }

    /** 求购：eb_meishida_rfq status IN (1,2,3) */
    private function countRfq(): array
    {
        $rows = Db::name('meishida_rfq')
            ->where('is_del', 0)
            ->whereIn('status', [1, 2, 3])
            ->field('status,quote_count,COUNT(*) AS c')
            ->group('status,quote_count')
            ->select()->toArray();
        $pending = 0;
        $new = 0;
        $matching = 0;
        $choosing = 0;
        foreach ($rows as $r) {
            $st = (int)$r['status'];
            $qc = (int)($r['quote_count'] ?? 0);
            $c = (int)$r['c'];
            if ($st === 1) $pending += $c;
            elseif ($st === 2) {
                if ($qc > 0) $matching += $c;
                else $new += $c;
            } elseif ($st === 3) $choosing += $c;
        }
        $base = self::PAGE[self::TYPE_RFQ];
        return [
            'count' => $pending + $new + $matching + $choosing,
            'breakdown' => [
                ['key' => 'pending', 'label' => '待审核', 'count' => $pending, 'url' => $base . '&status=1'],
                ['key' => 'new', 'label' => '新求购', 'count' => $new, 'url' => $base . '&status=2'],
                ['key' => 'matching', 'label' => '待撮合', 'count' => $matching, 'url' => $base . '&status=2'],
                ['key' => 'choosing', 'label' => '待选报价', 'count' => $choosing, 'url' => $base . '&status=3'],
            ],
            'error' => false,
        ];
    }

    // ======================================================================
    // 列表取数（各类型；均按等待起点升序）
    // ======================================================================

    private function fetchType(string $type, int $limit, int $offset): array
    {
        switch ($type) {
            case self::TYPE_JOIN:
                return $this->joinItems($limit, $offset);
            case self::TYPE_PRODUCT:
                return $this->productItems($limit, $offset);
            case self::TYPE_AFTER_SALE:
                return $this->afterSaleItems($limit, $offset);
            case self::TYPE_WITHDRAW:
                return $this->withdrawItems($limit, $offset);
            case self::TYPE_RFQ:
                return $this->rfqItems($limit, $offset);
        }
        return [];
    }

    /** 入驻待办列表（status 0/3/4；等待最久优先） */
    private function joinItems(int $limit, int $offset): array
    {
        $rows = Db::name('meishida_beta_apply')
            ->where('is_del', 0)
            ->whereIn('status', [0, 3, 4])
            ->field('id,mer_name,contact_name,city,category,status,quality_grade,return_reason,reject_reason,submit_time,create_time,resubmit_count')
            ->orderRaw('COALESCE(submit_time, create_time) ASC, id ASC')
            ->limit($offset, $limit)
            ->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $st = (int)$r['status'];
            $applyId = (int)$r['id'];
            $name = trim((string)($r['mer_name'] ?? ''));
            $since = $this->since($r['submit_time'] ?: $r['create_time'], $st === 0 ? 24 : null);
            $sub = ['申请 #' . $applyId];
            if (!empty($r['city'])) $sub[] = (string)$r['city'];
            if (!empty($r['contact_name'])) $sub[] = '联系人 ' . (string)$r['contact_name'];
            if (!empty($r['quality_grade'])) $sub[] = '资质 ' . (string)$r['quality_grade'] . ' 级';
            if ($st === 4 && (int)($r['resubmit_count'] ?? 0) > 0) $sub[] = '已重提 ' . (int)$r['resubmit_count'] . ' 次';
            $reason = $st === 3 ? (string)($r['return_reason'] ?? '') : ($st === 4 ? (string)($r['reject_reason'] ?? '') : '');
            $out[] = array_merge($since, [
                'type' => self::TYPE_JOIN,
                'type_label' => self::TYPE_LABELS[self::TYPE_JOIN],
                'id' => $applyId,
                'title' => $name !== '' ? $name : ('入驻申请 #' . $applyId),
                'subtitle' => implode(' · ', $sub),
                'status' => $st,
                'status_text' => self::JOIN_STATUS_TEXT[$st] ?? '待处理',
                'amount' => null,
                'url' => self::PAGE[self::TYPE_JOIN] . '?status=' . $st,
                'action_text' => $st === 0 ? '去审核' : ($st === 3 ? '去跟进' : '去复审'),
                'external' => false,
                'extra' => [
                    'apply_id' => $applyId,
                    'mer_name' => $name,
                    'contact_name' => (string)($r['contact_name'] ?? ''),
                    'city' => (string)($r['city'] ?? ''),
                    'category' => (string)($r['category'] ?? ''),
                    'quality_grade' => (string)($r['quality_grade'] ?? ''),
                    'reason' => $reason,
                    'reason_label' => $st === 3 ? '补件说明' : ($st === 4 ? '驳回原因' : ''),
                    'resubmit_count' => (int)($r['resubmit_count'] ?? 0),
                ],
            ]);
        }
        return $out;
    }

    /** 商品待办列表（audit_status 1/2；等待最久优先） */
    private function productItems(int $limit, int $offset): array
    {
        $rows = Db::name('meishida_product_ext')->alias('e')
            ->join('store_product p', 'p.product_id = e.product_id')
            ->leftJoin('merchant m', 'm.mer_id = p.mer_id')
            ->where('p.is_del', 0)
            ->whereIn('e.audit_status', [1, 2])
            ->field('p.product_id,p.store_name,p.price,p.stock,p.mer_id,m.mer_name,e.audit_status,e.reject_reason,e.submit_time,e.audit_time,e.update_time')
            ->orderRaw('COALESCE(e.submit_time, e.update_time) ASC, p.product_id ASC')
            ->limit($offset, $limit)
            ->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $st = (int)$r['audit_status'];
            $pid = (int)$r['product_id'];
            $name = trim((string)($r['store_name'] ?? ''));
            $merName = trim((string)($r['mer_name'] ?? ''));
            $price = number_format((float)($r['price'] ?? 0), 2, '.', '');
            $waiting = $st === 1;
            $since = $this->since($r['submit_time'] ?: ($r['update_time'] ?: $r['audit_time']));
            $out[] = array_merge($since, [
                'type' => self::TYPE_PRODUCT,
                'type_label' => self::TYPE_LABELS[self::TYPE_PRODUCT],
                'id' => $pid,
                'title' => $name !== '' ? $name : ('商品 #' . $pid),
                'subtitle' => '商品 #' . $pid . ($merName !== '' ? ' · 商户 ' . $merName : '') . ' · 售价 ¥' . $price . ' · 库存 ' . (int)($r['stock'] ?? 0),
                'status' => $st,
                'status_text' => $waiting ? '待审' : '驳回待改',
                'amount' => $price,
                'url' => $waiting ? self::PAGE[self::TYPE_PRODUCT] : self::PAGE['product_rejected'],
                'action_text' => $waiting ? '去审核' : '查看处理',
                'external' => false,
                'extra' => [
                    'product_id' => $pid,
                    'mer_id' => (int)($r['mer_id'] ?? 0),
                    'mer_name' => $merName,
                    'price' => $price,
                    'stock' => (int)($r['stock'] ?? 0),
                    'reason' => (string)($r['reject_reason'] ?? ''),
                    'reason_label' => $waiting ? '' : '驳回原因',
                ],
            ]);
        }
        return $out;
    }

    /** 售后待办列表（待审核 + 退款失败待重试 + 待人工退款；等待最久优先） */
    private function afterSaleItems(int $limit, int $offset): array
    {
        $rows = Db::name('meishida_after_sale')->alias('a')
            ->leftJoin('store_order o', 'o.order_id = a.order_id')
            ->leftJoin('merchant m', 'm.mer_id = a.mer_id')
            ->where('a.is_del', 0)
            ->whereRaw('(a.status = 1 OR (a.status = 2 AND COALESCE(a.refund_status, 0) IN (-1, 0)))')
            ->field('a.id,a.order_id,o.order_sn,a.mer_id,m.mer_name,a.type,a.qty,a.amount,a.status,a.refund_status,a.refund_fail_reason,a.create_time,a.audit_time')
            ->orderRaw('COALESCE(a.create_time, a.audit_time) ASC, a.id ASC')
            ->limit($offset, $limit)
            ->select()->toArray();
        $base = self::PAGE[self::TYPE_AFTER_SALE];
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $st = (int)$r['status'];
            $rs = $r['refund_status'] === null ? 0 : (int)$r['refund_status'];
            $orderSn = (string)($r['order_sn'] ?? '');
            $merName = trim((string)($r['mer_name'] ?? ''));
            $typeText = self::AFTER_SALE_TYPE_TEXT[(int)($r['type'] ?? 0)] ?? '其他';
            $amount = number_format((float)($r['amount'] ?? 0), 2, '.', '');
            $since = $this->since($r['create_time'] ?: $r['audit_time']);
            if ($st === 1) {
                $statusText = '待审核';
                $url = $base . '?status=1';
                $action = '去审核';
                $reason = '';
                $reasonLabel = '';
            } elseif ($rs === -1) {
                $statusText = '退款失败待重试';
                $url = $base . '?only_fail=1';
                $action = '去重试';
                $reason = (string)($r['refund_fail_reason'] ?? '');
                $reasonLabel = '失败原因';
            } else {
                $statusText = '待人工退款';
                $url = $base . '?status=2&refund_status=0';
                $action = '去处理';
                $reason = (string)($r['refund_fail_reason'] ?? '');
                $reasonLabel = '';
            }
            $sub = ['售后单 #' . $id];
            if ($orderSn !== '') $sub[] = '订单 ' . $orderSn;
            if ($merName !== '') $sub[] = '商户 ' . $merName;
            $sub[] = $typeText . ' × ' . (int)($r['qty'] ?? 0);
            $sub[] = '申请 ¥' . $amount;
            $out[] = array_merge($since, [
                'type' => self::TYPE_AFTER_SALE,
                'type_label' => self::TYPE_LABELS[self::TYPE_AFTER_SALE],
                'id' => $id,
                'title' => '售后单 #' . $id . ($orderSn !== '' ? ' · 订单 ' . $orderSn : ''),
                'subtitle' => implode(' · ', $sub),
                'status' => $st,
                'status_text' => $statusText,
                'amount' => $amount,
                'url' => $url,
                'action_text' => $action,
                'external' => false,
                'extra' => [
                    'after_sale_id' => $id,
                    'order_id' => (int)($r['order_id'] ?? 0),
                    'order_sn' => $orderSn,
                    'mer_id' => (int)($r['mer_id'] ?? 0),
                    'mer_name' => $merName,
                    'type_text' => $typeText,
                    'qty' => (int)($r['qty'] ?? 0),
                    'amount' => $amount,
                    'refund_status' => $st === 2 ? $rs : null,
                    'reason' => $reason,
                    'reason_label' => $reasonLabel,
                ],
            ]);
        }
        return $out;
    }

    /** 提现待办列表（status=0；等待最久优先；不返回手机号） */
    private function withdrawItems(int $limit, int $offset): array
    {
        $rows = Db::name('meishida_withdraw')->alias('a')
            ->leftJoin('user u', 'u.uid = a.uid')
            ->where('a.status', 0)
            ->field('a.withdraw_id,a.withdraw_sn,a.uid,u.nickname,a.amount,a.fee,a.net_amount,a.source,a.account_type,a.create_time')
            ->orderRaw('a.create_time ASC, a.withdraw_id ASC')
            ->limit($offset, $limit)
            ->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['withdraw_id'];
            $sn = (string)($r['withdraw_sn'] ?? '');
            $source = (string)($r['source'] ?? '');
            $sourceText = self::WITHDRAW_SOURCE_TEXT[$source] ?? ($source !== '' ? $source : '—');
            $amount = number_format((float)($r['amount'] ?? 0), 2, '.', '');
            $net = number_format((float)($r['net_amount'] ?? 0), 2, '.', '');
            $nickname = trim((string)($r['nickname'] ?? ''));
            $since = $this->since($r['create_time']);
            $sub = ['UID ' . (int)($r['uid'] ?? 0)];
            if ($nickname !== '') $sub[] = $nickname;
            $sub[] = '来源 ' . $sourceText;
            $sub[] = '申请 ¥' . $amount;
            $sub[] = '到账 ¥' . $net;
            $out[] = array_merge($since, [
                'type' => self::TYPE_WITHDRAW,
                'type_label' => self::TYPE_LABELS[self::TYPE_WITHDRAW],
                'id' => $id,
                'title' => '提现单 ' . ($sn !== '' ? $sn : ('#' . $id)),
                'subtitle' => implode(' · ', $sub),
                'status' => 0,
                'status_text' => '待审核',
                'amount' => $amount,
                'url' => self::PAGE[self::TYPE_WITHDRAW],
                'action_text' => '去审核',
                'external' => false,
                'extra' => [
                    'withdraw_id' => $id,
                    'withdraw_sn' => $sn,
                    'uid' => (int)($r['uid'] ?? 0),
                    'nickname' => $nickname,
                    'amount' => $amount,
                    'fee' => number_format((float)($r['fee'] ?? 0), 2, '.', ''),
                    'net_amount' => $net,
                    'source' => $source,
                    'source_text' => $sourceText,
                    'account_type' => (string)($r['account_type'] ?? ''),
                ],
            ]);
        }
        return $out;
    }

    /** 求购待办列表（status 1/2/3；等待最久优先；不返回 user_id） */
    private function rfqItems(int $limit, int $offset): array
    {
        $rows = Db::name('meishida_rfq')
            ->where('is_del', 0)
            ->whereIn('status', [1, 2, 3])
            ->field('rfq_id,title,market_path,spec_desc,qty,unit,quote_count,status,deadline,create_time,expect_price_min,expect_price_max')
            ->orderRaw('create_time ASC, rfq_id ASC')
            ->limit($offset, $limit)
            ->select()->toArray();
        $base = self::PAGE[self::TYPE_RFQ];
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['rfq_id'];
            $st = (int)$r['status'];
            $qc = (int)($r['quote_count'] ?? 0);
            $title = trim((string)($r['title'] ?? ''));
            $path = trim((string)($r['market_path'] ?? ''));
            $deadline = (string)($r['deadline'] ?? '');
            $since = $this->since($r['create_time']);
            $deadlineTs = $deadline !== '' ? strtotime($deadline . ' 23:59:59') : 0;
            $since['overdue'] = $deadlineTs > 0 && $deadlineTs < time();
            if ($st === 1) {
                $statusText = '待审核';
                $action = '去审核';
                $key = 'pending';
            } elseif ($st === 2 && $qc > 0) {
                $statusText = '待撮合';
                $action = '去撮合';
                $key = 'matching';
            } elseif ($st === 2) {
                $statusText = '新求购';
                $action = '去跟进';
                $key = 'new';
            } else {
                $statusText = '待选报价';
                $action = '去跟进';
                $key = 'choosing';
            }
            $sub = [];
            if ($path !== '') $sub[] = $path;
            $sub[] = '数量 ' . (int)($r['qty'] ?? 0) . (string)($r['unit'] ?? '');
            $sub[] = '已报价 ' . $qc . ' 条';
            if ($deadline !== '') $sub[] = '截止 ' . $deadline;
            $out[] = array_merge($since, [
                'type' => self::TYPE_RFQ,
                'type_label' => self::TYPE_LABELS[self::TYPE_RFQ],
                'id' => $id,
                'title' => $title !== '' ? $title : ('求购 #' . $id),
                'subtitle' => implode(' · ', $sub),
                'status' => $st,
                'status_text' => $statusText,
                'amount' => null,
                'url' => $base . '&status=' . $st,
                'action_text' => $action,
                'external' => false,
                'extra' => [
                    'rfq_id' => $id,
                    'title' => $title,
                    'market_path' => $path,
                    'qty' => (int)($r['qty'] ?? 0),
                    'unit' => (string)($r['unit'] ?? ''),
                    'quote_count' => $qc,
                    'status' => $st,
                    'bucket' => $key,
                    'deadline' => $deadline,
                    'expect_price_min' => (string)($r['expect_price_min'] ?? ''),
                    'expect_price_max' => (string)($r['expect_price_max'] ?? ''),
                ],
            ]);
        }
        return $out;
    }

    // ======================================================================
    // 工具
    // ======================================================================

    /** 等待时长（支持 datetime 字符串 / Unix 秒时间戳；返回统一结构） */
    private function since($time, ?float $overdueHours = null): array
    {
        $ts = $this->toTs($time);
        if ($ts <= 0) {
            return ['wait_since' => null, 'wait_hours' => null, 'wait_text' => '', 'overdue' => false];
        }
        $sec = max(0, time() - $ts);
        $hours = $sec / 3600;
        if ($sec < 60) {
            $text = '刚刚';
        } elseif ($sec < 3600) {
            $text = '已等待 ' . max(1, (int)floor($sec / 60)) . ' 分钟';
        } elseif ($sec < 86400) {
            $text = '已等待 ' . number_format(round($hours, 1), 1, '.', '') . ' 小时';
        } else {
            $text = '已等待 ' . (int)floor($hours / 24) . ' 天 ' . (int)floor(fmod($hours, 24)) . ' 小时';
        }
        return [
            'wait_since' => date('Y-m-d H:i:s', $ts),
            'wait_hours' => round($hours, 1),
            'wait_text' => $text,
            'overdue' => $overdueHours !== null && $hours >= $overdueHours,
        ];
    }

    /** 统一转 Unix 秒：datetime 字符串或 > 1e9 的数字时间戳；无效返回 0 */
    private function toTs($time): int
    {
        if ($time === null || $time === '' || $time === 0 || $time === '0') return 0;
        if (is_numeric($time)) {
            $n = (int)$time;
            return $n > 1000000000 ? $n : 0;
        }
        $ts = strtotime((string)$time);
        return $ts ? (int)$ts : 0;
    }

    private function breakdownOut(string $type, array $breakdown): array
    {
        $out = [];
        foreach ($breakdown as $b) {
            $out[] = [
                'key' => (string)($b['key'] ?? ''),
                'label' => (string)($b['label'] ?? ''),
                'count' => (int)($b['count'] ?? 0),
                'url' => (string)($b['url'] ?? ''),
            ];
        }
        return $out;
    }

    private function typeUrl(string $type): string
    {
        if ($type === self::TYPE_RFQ) return self::PAGE[self::TYPE_RFQ];
        return self::PAGE[$type] ?? '';
    }

    private function typeActionText(string $type): string
    {
        switch ($type) {
            case self::TYPE_JOIN:
                return '去审核';
            case self::TYPE_PRODUCT:
                return '去审核';
            case self::TYPE_AFTER_SALE:
                return '去处理';
            case self::TYPE_WITHDRAW:
                return '去审核';
            case self::TYPE_RFQ:
                return '去处理';
        }
        return '去处理';
    }

    private function logError(string $type, \Throwable $e): void
    {
        try {
            \think\facade\Log::error('[todo-lite] ' . $type . ' query failed: ' . $e->getMessage());
        } catch (\Throwable $ignore) {
        }
    }
}
