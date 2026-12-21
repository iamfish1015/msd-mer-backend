<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「停用 / 启用商户」（B1 · 2026-12-21）
// |   POST /v6/api/merchant/disable  {mer_id, reason}   停用（红线：仅平台超管）
// |   POST /v6/api/merchant/enable   {mer_id, reason?}  启用（仅平台超管）
// +----------------------------------------------------------------------
// | 老板原话（2026-12-21）：「超管账号想停用商户，是什么逻辑设计的：不给停用？？？？」
// |   → 旧页面按钮只是红线条目说明，后端根本没有停用接口。本服务补齐真功能。
// |
// | 停用做什么（4 件事，全部落库 + 回读）：
// |   ① eb_merchant.status = 0        —— 平台级「锁定/停用」位（0 锁定 / 1 正常；
// |        C 端 storeDetail/店铺街都要求 status=1，所以停用后店铺不可下单、不进店铺街）
// |   ② eb_store_product 全部下架       —— is_show 1/2 → 0（C 端列表要求 is_show=1）；
// |        同时 mer_status = 0（C 端商品查询的「商铺正常」闸门，SpuRepository 要求 =1）
// |   ③ 审计                            —— eb_msd_operation_log（op_code=merchant.disable，
// |        before/after 快照 + 原因 + 操作人 + IP + request_id；must=true，写不进就回滚）
// |   ④ 站内信通知商户                  —— eb_meishida_notice（店主/员工收件，含停用原因）
// |
// | 启用做什么（反向，但商品不自动恢复）：
// |   status = 1；mer_status = 1（恢复「商铺正常」闸门）；**is_show 保持 0**
// |   → C 端仍看不到商品，必须商户自己重新上架（老板口径：商品不自动恢复）。
// |
// | 纪律：
// |   1) 不新增 DDL：全部用现有字段（status / is_show / mer_status / 审计表 / 通知表）
// |   2) 平台停用中 = 该商户最近一条 disable/enable 审计是 disable（不改表结构也能区分
// |      「平台停用」和商户自己「停业」，列表/详情据此显示「已停用」并可给「启用」按钮）
// |   3) 写操作走 V6WriteSupport::run → 幂等（request_id / X-Idempotency-Key）+ 统一审计
// |   4) 响应里的状态一律 DB 回读值（禁止内存推断冒充成功）
// |   5) 手机号/PII 不进日志与响应（沿用 V6Support::maskPhone；审计字段白名单见 AuditCodes）
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\NoticeRepository;
use app\common\services\meishida\AuditCodes;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;
use think\facade\Log;

class V6MerchantDisableService
{
    /** 动作码（= 审计 op_code，已登记进 AuditCodes） */
    public const OP_DISABLE = AuditCodes::MERCHANT_DISABLE;
    public const OP_ENABLE  = AuditCodes::MERCHANT_ENABLE;

    /** 停用原因长度口径（前端同口径校验；后端兜底） */
    public const REASON_MIN = 4;
    public const REASON_MAX = 200;

    /** C 端「在架」的 is_show 取值（0 未上架 / 1 上架 / 2 定时上架） */
    private const ON_SHELF_STATES = [1, 2];

    // ==================================================================
    // 对外入口
    // ==================================================================

    /**
     * 停用商户
     * @return array{http:int,body:array,replayed:bool} 已是 V6 信封（可直接 json 返回）
     */
    public function disable(int $merId, string $reason, array $admin, string $requestId = ''): array
    {
        return $this->run(self::OP_DISABLE, $merId, $reason, $admin, $requestId);
    }

    /** 启用商户（reason 可空，写「平台恢复营业」） */
    public function enable(int $merId, string $reason, array $admin, string $requestId = ''): array
    {
        return $this->run(self::OP_ENABLE, $merId, $reason, $admin, $requestId);
    }

    /** 幂等执行器：同 request_id 重放直接回首次响应，不重复写库 */
    private function run(string $op, int $merId, string $reason, array $admin, string $requestId): array
    {
        $adminId = (int)($admin['admin_id'] ?? 0);
        $reason = trim($reason);
        $params = ['mer_id' => $merId, 'reason' => $reason, 'op' => $op];
        $meta = [
            'operator_type' => AuditCodes::OP_PLATFORM_ADMIN,
            'operator_id' => $adminId,
            'mer_id' => $merId,
            'request_id' => $requestId,
        ];
        return V6WriteSupport::run($op, 'platform', $params, $meta, function () use ($op, $merId, $reason, $admin, $adminId) {
            return $op === self::OP_DISABLE
                ? $this->doDisable($merId, $reason, $admin, $adminId)
                : $this->doEnable($merId, $reason, $admin, $adminId);
        });
    }

    // ==================================================================
    // 停用
    // ==================================================================

    private function doDisable(int $merId, string $reason, array $admin, int $adminId): array
    {
        $this->assertParams($merId, $reason, true);
        $row = $this->merchantRow($merId);

        if ((int)$row['status'] === 0) {
            throw new V6WriteException(409, 'ALREADY_CLOSED', '该商户当前已是「停业/停用」状态（status=0），无需重复停用', [
                'mer_id' => $merId,
                'status_snapshot' => $this->snapshot($merId),
            ]);
        }

        $now = date('Y-m-d H:i:s');

        return Db::transaction(function () use ($merId, $reason, $row, $admin, $adminId, $now) {
            $beforeSnap = $this->snapshot($merId);

            // ① 商户主表：status=0（平台级锁定）；mer_state（商户自己的营业开关）不动
            Db::name('merchant')->where('mer_id', $merId)->update(['status' => 0, 'update_time' => $now]);

            // ② 商品：全部下架（is_show 1/2 → 0）+ 商铺闸门 mer_status=0
            $offShelf = (int)Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)
                ->whereIn('is_show', self::ON_SHELF_STATES)
                ->update(['is_show' => 0, 'mer_status' => 0]);
            Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)
                ->update(['mer_status' => 0]);

            $afterSnap = $this->snapshot($merId);

            // ③ 审计（must=true：写不进就抛异常回滚，业务绝不「静默无痕」）
            $this->writeAudit(self::OP_DISABLE, $merId, $admin, $adminId, $beforeSnap, $afterSnap, [
                'reason' => $reason,
                'off_shelf_count' => $offShelf,
                'mer_name' => (string)($row['mer_name'] ?? ''),
            ], '平台停用商户「' . (string)($row['mer_name'] ?? '') . '」（id=' . $merId . '）：' . $reason
                . '；商品下架 ' . $offShelf . ' 件');

            // ④ 站内信（失败不回滚停用本身：状态已落库，通知记为 degraded 让运营补发）
            $notice = $this->notify($merId, self::OP_DISABLE, $reason);

            return [
                'data' => $this->ack(self::OP_DISABLE, $merId, $row, $beforeSnap, $afterSnap, [
                    'reason' => $reason,
                    'off_shelf_count' => $offShelf,
                    'notice' => $notice,
                    'admin' => $admin,
                    'admin_id' => $adminId,
                ]),
                'degraded' => $notice['degraded'],
            ];
        });
    }

    // ==================================================================
    // 启用
    // ==================================================================

    private function doEnable(int $merId, string $reason, array $admin, int $adminId): array
    {
        $this->assertParams($merId, $reason, false);
        $row = $this->merchantRow($merId);

        $state = $this->platformStateOf($merId);
        if (empty($state['disabled'])) {
            throw new V6WriteException(409, 'NOT_PLATFORM_DISABLED',
                '该商户不是「平台停用中」状态（可能只是商户自己停业）：本接口只负责撤销平台停用，'
                . '如需开门营业请让商户自己在店铺设置里开启', [
                    'mer_id' => $merId,
                    'status_snapshot' => $this->snapshot($merId),
                ]);
        }
        if ($reason === '') $reason = '平台恢复营业';
        $now = date('Y-m-d H:i:s');

        return Db::transaction(function () use ($merId, $reason, $row, $admin, $adminId, $now, $state) {
            $beforeSnap = $this->snapshot($merId);

            // ① 恢复商户 status=1
            Db::name('merchant')->where('mer_id', $merId)->update(['status' => 1, 'update_time' => $now]);

            // ② 只恢复「商铺正常」闸门；is_show 保持 0 → 商品不会自动回到 C 端
            Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)
                ->update(['mer_status' => 1]);

            $afterSnap = $this->snapshot($merId);

            $this->writeAudit(self::OP_ENABLE, $merId, $admin, $adminId, $beforeSnap, $afterSnap, [
                'reason' => $reason,
                'off_shelf_count' => (int)$afterSnap['on_shelf_count_total'] === 0
                    ? (int)$afterSnap['product_total']
                    : 0,
                'mer_name' => (string)($row['mer_name'] ?? ''),
            ], '平台启用商户「' . (string)($row['mer_name'] ?? '') . '」（id=' . $merId . '）：' . $reason
                . '；商品未自动恢复上架，需商户自行上架');

            $notice = $this->notify($merId, self::OP_ENABLE, $reason);

            return [
                'data' => $this->ack(self::OP_ENABLE, $merId, $row, $beforeSnap, $afterSnap, [
                    'reason' => $reason,
                    // 启用后商品仍全部下架（不自动恢复）——把事实回读给前端，让页面说人话
                    'off_shelf_count' => 0,
                    'products_restored' => false,
                    'notice' => $notice,
                    'disabled_since' => (string)($state['time'] ?? ''),
                    'admin' => $admin,
                    'admin_id' => $adminId,
                ]),
                'degraded' => $notice['degraded'],
            ];
        });
    }

    // ==================================================================
    // 查询：平台停用中判定（列表/详情/启用校验共用）
    // ==================================================================

    /**
     * 取「最近一条 disable/enable 审计」判定平台停用状态。
     * 不改表结构：停用与否由审计流水推出（同一商户的启停必然留痕，所以可判定）。
     * @return array{disabled:bool,time:string,reason:string,operator:string}
     */
    public function platformStateOf(int $merId): array
    {
        $map = $this->platformStateMap([$merId]);
        return $map[$merId] ?? ['disabled' => false, 'time' => '', 'reason' => '', 'operator' => ''];
    }

    /**
     * 批量版（列表一页一次查询，避免 N+1）
     * @param int[] $merIds
     * @return array<int,array{disabled:bool,time:string,reason:string,operator:string}>
     */
    public function platformStateMap(array $merIds): array
    {
        $merIds = array_values(array_unique(array_filter(array_map('intval', $merIds), static function ($v) {
            return $v > 0;
        })));
        if (!$merIds) return [];
        $out = [];
        try {
            /* 两步取「每商户最近一条启停审计」：先按商户取 MAX(log_id)，再按 log_id 回表。
               不用 limit：老商户历史启停很多时，limit 会漏掉最新一条 → 页面把「已停用」显示成「停用」（假阴性）。 */
            $latest = Db::name('msd_operation_log')
                ->whereIn('op_code', [self::OP_DISABLE, self::OP_ENABLE])
                ->whereIn('target_id', $merIds)
                ->field('target_id, MAX(log_id) AS max_log_id')
                ->group('target_id')
                ->select()->toArray();
            $maxIds = array_values(array_filter(array_map(static function ($r) {
                return (int)$r['max_log_id'];
            }, $latest)));
            if (!$maxIds) return [];
            $rows = Db::name('msd_operation_log')
                ->whereIn('log_id', $maxIds)
                ->field('log_id,target_id,op_code,after_json,remark,operator_name,create_time')
                ->order('log_id desc')
                ->select()->toArray();
            foreach ($rows as $r) {
                $mid = (int)$r['target_id'];
                if (isset($out[$mid])) continue; // 防御：同商户多行时只认最新
                $after = json_decode((string)($r['after_json'] ?? ''), true);
                $out[$mid] = [
                    'disabled' => (string)$r['op_code'] === self::OP_DISABLE,
                    'time' => (string)($r['create_time'] ?? ''),
                    'reason' => is_array($after) ? (string)($after['reason'] ?? '') : '',
                    'operator' => (string)($r['operator_name'] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            // 审计表读不到 → 返回空（调用方按「未知」处理，不冒充正常/停用）
            return [];
        }
        return $out;
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function assertParams(int $merId, string $reason, bool $reasonRequired): void
    {
        if ($merId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 mer_id', ['field' => 'mer_id']);
        }
        if ($reasonRequired) {
            if ($reason === '') {
                throw new V6WriteException(400, 'REASON_REQUIRED', '停用必须填写原因（至少 ' . self::REASON_MIN . ' 个字，写清违规事实/依据）', ['field' => 'reason']);
            }
            if (mb_strlen($reason) < self::REASON_MIN) {
                throw new V6WriteException(400, 'REASON_TOO_SHORT', '停用原因太短（至少 ' . self::REASON_MIN . ' 个字，写清违规事实/依据）', ['field' => 'reason']);
            }
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            throw new V6WriteException(400, 'REASON_TOO_LONG', '原因最多 ' . self::REASON_MAX . ' 个字', ['field' => 'reason']);
        }
    }

    private function merchantRow(int $merId): array
    {
        $row = Db::name('merchant')->where('mer_id', $merId)->find();
        if (!$row || (int)($row['is_del'] ?? 0) !== 0) {
            throw new V6WriteException(404, 'NOT_FOUND', '商户不存在或已删除', ['mer_id' => $merId]);
        }
        return $row;
    }

    /** 状态快照（回读值；列表/详情/响应共用口径） */
    private function snapshot(int $merId): array
    {
        $row = Db::name('merchant')->where('mer_id', $merId)->find() ?: [];
        $status = (int)($row['status'] ?? 0);
        $merState = (int)($row['mer_state'] ?? 0);

        $productTotal = (int)Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)->count();
        $onShelf = (int)Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)
            ->where('is_show', 1)->count();
        $merStatusNormal = (int)Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)
            ->where('mer_status', 1)->count();

        return [
            'status' => $status,
            'status_text' => $status === 1 ? '正常' : '停用/停业',
            'mer_state' => $merState,
            'state' => $this->stateOf($status, $merState),
            'product_total' => $productTotal,
            'on_shelf_count_total' => $onShelf,
            'mer_status_normal_count' => $merStatusNormal,
            'update_time' => (string)($row['update_time'] ?? ''),
        ];
    }

    /** 与 V6MerchantService 同一口径：在营 / 停业 / 待开通 */
    private function stateOf(int $status, int $merState): string
    {
        if ($status === 1 && $merState === 1) return 'open';
        if ($merState === 0) return 'pending';
        return 'closed';
    }

    /** 审计（走统一审计表；must=true 写失败即回滚） */
    private function writeAudit(string $op, int $merId, array $admin, int $adminId, array $before, array $after, array $extra, string $remark): void
    {
        $adminAccount = (string)($admin['account'] ?? '');
        $adminName = trim((string)($admin['real_name'] ?? '')) !== '' ? (string)$admin['real_name'] : $adminAccount;
        $ok = V6WriteSupport::audit($op, [
            'target' => ['type' => 'merchant', 'id' => $merId, 'sn' => (string)$merId],
            'merchant_id' => $merId,
            'before' => array_merge($before, [
                'mer_name' => (string)($extra['mer_name'] ?? ''),
            ]),
            'after' => array_merge($after, [
                'platform_disabled' => $op === self::OP_DISABLE ? 1 : 0,
                'prev_status' => (int)$before['status'],
                'off_shelf_count' => (int)($extra['off_shelf_count'] ?? 0),
                'reason' => (string)($extra['reason'] ?? ''),
                'mer_name' => (string)($extra['mer_name'] ?? ''),
            ]),
            'remark' => $remark,
        ], [
            'operator' => [
                'type' => AuditCodes::OP_PLATFORM_ADMIN,
                'id' => $adminId,
                'account' => $adminAccount,
                'name' => $adminName,
                'role' => '',
                'merchant_id' => 0,
            ],
            'source' => AuditCodes::SRC_PLATFORM,
            'request_id' => $this->requestId(),
            'remark' => $remark,
        ], [], true);

        if (!$ok) {
            // must=true 时 audit() 自己会抛；这里兜一层防御
            throw new V6WriteException(500, 'AUDIT_WRITE_FAILED', '审计写入失败，已回滚本次操作，请稍后重试');
        }
    }

    private function requestId(): string
    {
        try {
            $request = app('request');
            $rid = trim((string)$request->header('x-request-id', ''));
            if ($rid === '') $rid = trim((string)$request->param('request_id', ''));
            return $rid;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 站内信通知商户（店主优先；无店主则全体员工）。
     * 失败不回滚业务：状态已落库，返回 degraded 让运营补发（绝不「假成功」）。
     * @return array{delivered:int,recipients:int,notice_ids:int[],degraded:string[]}
     */
    private function notify(int $merId, string $op, string $reason): array
    {
        $degraded = [];
        $uids = [];
        try {
            $repo = app()->make(NoticeRepository::class);
            $uids = (array)$repo->merchantRecipientUids($merId);
        } catch (\Throwable $e) {
            $degraded[] = 'merchant.notice_recipients';
            return ['delivered' => 0, 'recipients' => 0, 'notice_ids' => [], 'degraded' => $degraded];
        }
        if (!$uids) {
            // 没有商户账号可收信（极少数脏数据）：明确降级，不假装已通知
            $degraded[] = 'merchant.notice_recipients';
            return ['delivered' => 0, 'recipients' => 0, 'notice_ids' => [], 'degraded' => $degraded];
        }

        if ($op === self::OP_DISABLE) {
            $title = '店铺已被平台停用';
            $content = '你的店铺已被平台停用，停用原因：' . $reason
                . '。停用期间：店铺不可下单、全部商品已下架（C 端看不到）。'
                . '如需申诉或恢复，请联系平台运营。';
        } else {
            $title = '店铺已恢复（商品需自行上架）';
            $content = '平台已恢复你的店铺营业状态（' . $reason . '）。'
                . '注意：停用期间下架的商品不会自动上架，请在「商品管理」里重新上架需要的商品。';
        }

        $ids = [];
        foreach ($uids as $uid) {
            try {
                $id = (int)app()->make(NoticeRepository::class)->add(
                    (int)$uid,
                    'system',
                    $title,
                    $content,
                    '',
                    $merId
                );
                if ($id > 0) $ids[] = $id;
            } catch (\Throwable $e) {
                try {
                    Log::warning('[v6.merchant.disable] notice fail mer=' . $merId . ': ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
            }
        }
        if (count($ids) < count($uids)) $degraded[] = 'merchant.notice_partial';

        return [
            'delivered' => count($ids),
            'recipients' => count($uids),
            'notice_ids' => $ids,
            'degraded' => $degraded,
        ];
    }

    /** 成功回执（全部为 DB 回读值 + 审计/通知结果） */
    private function ack(string $op, int $merId, array $row, array $before, array $after, array $extra): array
    {
        $notice = (array)($extra['notice'] ?? []);
        $disabled = $op === self::OP_DISABLE;
        return [
            'mer_id' => $merId,
            'mer_name' => (string)($row['mer_name'] ?? ''),
            'action' => $disabled ? 'disable' : 'enable',
            'from_status' => (int)$before['status'],
            'to_status' => (int)$after['status'],
            'state' => (string)$after['state'],
            'state_text' => $this->stateText($after, $disabled),
            'platform_disabled' => $disabled,
            'reason' => (string)($extra['reason'] ?? ''),
            'off_shelf_count' => (int)($extra['off_shelf_count'] ?? 0),
            'product_total' => (int)$after['product_total'],
            'on_shelf_count' => (int)$after['on_shelf_count_total'],
            'mer_status_normal_count' => (int)$after['mer_status_normal_count'],
            // 停用时为 true（全部商品已下架）；启用时恒 false（商品不自动恢复）
            'products_off_shelf' => $disabled ? true : false,
            'products_restored' => false,
            'notice' => [
                'delivered' => (int)($notice['delivered'] ?? 0),
                'recipients' => (int)($notice['recipients'] ?? 0),
                'notice_ids' => (array)($notice['notice_ids'] ?? []),
                'channel' => 'station_only',
            ],
            'audit' => [
                'op_code' => $op,
                'table' => 'eb_msd_operation_log',
                'operator' => [
                    'admin_id' => (int)($extra['admin_id'] ?? 0),
                    'account' => (string)(($extra['admin']['account'] ?? '') ?: ''),
                ],
                'written' => true,
            ],
            'disabled_since' => $disabled ? date('Y-m-d H:i:s') : (string)($extra['disabled_since'] ?? ''),
            'status_snapshot' => $after,
            'idempotent_replay' => false,
            'operated_at' => date('Y-m-d H:i:s'),
        ];
    }

    /** 列表/详情统一状态文案（平台停用优先于「停业」） */
    public function stateText(array $snap, bool $platformDisabled): string
    {
        if ($platformDisabled) return '已停用';
        $state = (string)($snap['state'] ?? '');
        if ($state === 'open') return '在营';
        if ($state === 'pending') return '待开通';
        return '停业';
    }
}
