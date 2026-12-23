<?php
// +----------------------------------------------------------------------
// | 每食达 P0-6：订单成本/费用明细（P1 T6 成本接线增强）
// | 口径：
// |   1) 旧能力（P0-6）保持不变：replaceOrder 整单覆盖（delete+insert）、lst、summary；
// |   2) P1 T6 新增（仅当分润 v2 引擎开关打开且 order_cost_detail 已完成 T1 扩列时生效）：
// |      - 商户「发货前录入」：replaceOrder 走 saveByMerchant → 录入即锁定（locked_at），
// |        订单状态 ≥1（已发货/已完成/已退款）或毛利已锁定（order_profit.cost_locked=1）→ 拒绝并给出明确错误；
// |      - 平台代录（商户未录成本）：proxyRecord 写入记录 source=platform_proxy + 操作人/时间/audit_status=2；
// |      - 平台调账：adjustByPlatform 只追加行（source=platform_adjust），写 operation_log 审计，
// |        毛利已锁定后拒绝（P2 支持退锁重算）；
// |      - 锁定：markLocked 写 locked_at/audit_status=2（锁毛利由 ProfitSnapshotRepository::lockCost 触达）；
// |   3) 开关关闭 / 生产未扩列（无 audit_status 等列）→ 完全保持旧行为（逐字节回归）。
// | 成本口径（与 T4 毛利池公式对齐）：
// |   G = 结算金额(实付-运费) − 供货价(SKU 成本) − 成本模块(配送/物流/打包/其他) − 订单级自定义项(本表合计)
// |   本表建议只录「成本模块未覆盖」的订单级成本（打包加项/装卸费/短驳费/其他）；录 product/delivery 类型会
// |   在 summary 里返回 duplicate_risk 提示（可能与 SKU 成本/成本模块重复计费）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class OrderCostDetailRepository
{
    const TABLE = 'meishida_order_cost_detail';
    const PROFIT_TABLE = 'meishida_order_profit';
    const BEARERS = ['merchant', 'platform', 'role'];
    const TYPES = ['product', 'delivery', 'packing', 'payment', 'other'];
    const TYPE_NAMES = ['product' => '供货成本', 'delivery' => '配送费', 'packing' => '打包费',
        'payment' => '支付手续费', 'other' => '其他'];

    // P1 T6 状态机（与设计 §3.7 / 施工单 B.10 一致）
    const AUDIT_DRAFT = 0;       // 草稿
    const AUDIT_SUBMITTED = 1;   // 已提交（商户录入）
    const AUDIT_CONFIRMED = 2;   // 平台已确认（代录/调账/锁毛利）
    const AUDIT_REJECTED = 3;    // 驳回
    const SRC_MERCHANT = 'merchant';
    const SRC_PLATFORM_PROXY = 'platform_proxy';
    const SRC_PLATFORM_ADJUST = 'platform_adjust';

    /** 是否存在 T1 扩列后的 4 个新列（生产 T1 未执行 → false，走旧行为） */
    private static $columns = null;
    public function hasLockColumns(): bool
    {
        if (self::$columns === null) {
            try {
                // 用别名取列名（information_schema 返回键名大小写在不同 PDO 配置下不一致）；
                // 注意 information_schema.TABLE_NAME 需要真实表名（含 eb_ 前缀），不能用 Db::name() 的短名
                $table = Db::name(self::TABLE)->getTable();
                $cols = Db::query('SELECT COLUMN_NAME AS col FROM information_schema.COLUMNS '
                    . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
                self::$columns = array_map('strval', array_column($cols, 'col'));
            } catch (\Throwable $e) {
                self::$columns = [];
            }
        }
        foreach (['audit_status', 'operator_id', 'voucher', 'locked_at'] as $need) {
            if (!in_array($need, self::$columns, true)) return false;
        }
        return true;
    }

    /** T6 新行为是否生效：v2 引擎开关=1 且表已扩列 */
    public function enhanced(): bool
    {
        if (!$this->hasLockColumns()) return false;
        try {
            // 不缓存开关：Swoole 常驻进程内后台改开关后立即生效（与引擎 enabled() 口径一致）
            return app()->make(MeishidaProfitV2CalcRepository::class)->enabled();
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ==================================================================
    // 旧能力（P0-6，签名与行为保持不变）
    // ==================================================================

    /**
     * 整单覆盖保存（P0-6 旧入口；v2 开启时转 saveByMerchant 的新语义）
     * - 开关关闭 / 未扩列：与改造前完全一致（delete + insert，不校验锁定）
     */
    public function replaceOrder(int $orderId, int $merId, array $items): array
    {
        if ($this->enhanced()) {
            return $this->saveByMerchant($orderId, $merId, $items, []);
        }
        return $this->legacyReplace($orderId, $merId, $items);
    }

    public function lst(int $orderId): array
    {
        return Db::name(self::TABLE)->where('order_id', $orderId)
            ->order('detail_id asc')->select()->toArray();
    }

    /**
     * 费用汇总（旧返回结构保持：merchant/platform/role/total；v2 开启时追加成本口径字段）
     */
    public function summary(int $orderId): array
    {
        $rows = Db::name(self::TABLE)->where('order_id', $orderId)
            ->field('bearer,SUM(amount) AS amount')->group('bearer')->select()->toArray();
        $out = ['merchant' => 0.0, 'platform' => 0.0, 'role' => 0.0, 'total' => 0.0];
        foreach ($rows as $r) {
            $bearer = (string)$r['bearer'];
            $amt = round((float)$r['amount'], 2);
            if (isset($out[$bearer])) $out[$bearer] = $amt;
            $out['total'] = round($out['total'] + $amt, 2);
        }
        if ($this->enhanced()) {
            $byType = [];
            $warnings = [];
            foreach (Db::name(self::TABLE)->where('order_id', $orderId)
                         ->field('item_type,SUM(amount) AS amount')->group('item_type')->select()->toArray() as $r) {
                $t = (string)$r['item_type'];
                $byType[$t] = round((float)$r['amount'], 2);
                if (in_array($t, ['product', 'delivery', 'packing'], true)) {
                    $warnings[] = [
                        'type' => 'cost_duplicate_risk',
                        'item_type' => $t,
                        'message' => '订单级成本含「' . (self::TYPE_NAMES[$t] ?? $t) . '」类型，'
                            . '可能与 SKU 供货成本/成本模块重复计费；如为新增费用请改用 other 类型',
                    ];
                }
            }
            $out['by_type'] = $byType;
            $out['items_total'] = $out['total'];
            $out['warnings'] = $warnings;
            $out['state'] = $this->lockState($orderId);
        }
        return $out;
    }

    // ==================================================================
    // P1 T6：商户录入（录入后锁定）
    // ==================================================================

    /**
     * 商户发货前录入自定义成本项（录入后锁定；发货后/毛利锁定后不可改）
     * @return array{order_id:int,count:int,locked:bool,locked_at:string,source:string}
     */
    public function saveByMerchant(int $orderId, int $merId, array $items, array $operator = []): array
    {
        $this->assertEnhanced();
        $order = $this->assertEditable($orderId, self::SRC_MERCHANT);
        $clean = $this->validateItems($items, $order, self::SRC_MERCHANT, $operator);
        if (!$clean) throw new ValidateException('至少一条成本明细');
        $now = date('Y-m-d H:i:s');
        $detailId = 0;
        $count = 0;
        Db::transaction(function () use ($orderId, $merId, $clean, $now, &$count, &$detailId) {
            Db::name(self::TABLE)->where('order_id', $orderId)->delete();
            $rows = [];
            foreach ($clean as $it) {
                $rows[] = $it + [
                    'order_id' => $orderId, 'mer_id' => $merId > 0 ? $merId : (int)($order['mer_id'] ?? 0),
                    'audit_status' => self::AUDIT_SUBMITTED,
                    'locked_at' => $now,
                    'create_time' => $now, 'update_time' => $now,
                ];
            }
            Db::name(self::TABLE)->insertAll($rows);
            $count = count($rows);
            $detailId = (int)Db::name(self::TABLE)->where('order_id', $orderId)->max('detail_id');
        });
        return [
            'order_id' => $orderId,
            'count' => $count,
            'locked' => true,
            'locked_at' => $now,
            'source' => self::SRC_MERCHANT,
            'last_detail_id' => $detailId,
            'summary' => $this->summary($orderId),
        ];
    }

    // ==================================================================
    // P1 T6：平台代录 / 调账 / 锁定
    // ==================================================================

    /**
     * 平台代录（商户未录成本时）：仅当该单尚无成本明细；记录操作人/时间/来源，锁定
     */
    public function proxyRecord(int $orderId, array $items, array $operator = [], int $merId = 0): array
    {
        $this->assertEnhanced();
        // 平台代录允许在「已发货但商户一直未录成本」时兜底补录（不阻断履约，成本缺失由锁毛利告警兜底）
        $order = $this->assertEditable($orderId, self::SRC_PLATFORM_PROXY, true, true);
        if (Db::name(self::TABLE)->where('order_id', $orderId)->count() > 0) {
            throw new ValidateException('该订单已有成本明细，平台代录仅用于品牌未录成本的订单；调整请走平台调账接口');
        }
        $clean = $this->validateItems($items, $order, self::SRC_PLATFORM_PROXY, $operator);
        if (!$clean) throw new ValidateException('至少一条成本明细');
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($clean as $it) {
            $rows[] = $it + [
                'order_id' => $orderId,
                'mer_id' => $merId > 0 ? $merId : (int)($order['mer_id'] ?? 0),
                'audit_status' => self::AUDIT_CONFIRMED,
                'locked_at' => $now,
                'create_time' => $now, 'update_time' => $now,
            ];
        }
        Db::transaction(function () use ($orderId, $rows) {
            Db::name(self::TABLE)->where('order_id', $orderId)->delete();
            Db::name(self::TABLE)->insertAll($rows);
        });
        $this->logOperation($operator, 'order_cost_proxy', $orderId,
            '平台代录订单成本合计 ' . $this->sumItems($clean) . ' 元', $rows);
        return [
            'order_id' => $orderId,
            'count' => count($rows),
            'locked' => true,
            'locked_at' => $now,
            'source' => self::SRC_PLATFORM_PROXY,
            'operator_id' => (int)($operator['operator_id'] ?? 0),
            'summary' => $this->summary($orderId),
        ];
    }

    /**
     * 平台调账：只追加行（不改/不删已有行），写审计；毛利已锁定后拒绝
     */
    public function adjustByPlatform(int $orderId, array $items, array $operator = [], string $reason = '', int $merId = 0): array
    {
        $this->assertEnhanced();
        $order = $this->assertEditable($orderId, self::SRC_PLATFORM_ADJUST, true);
        $clean = $this->validateItems($items, $order, self::SRC_PLATFORM_ADJUST, $operator);
        if (!$clean) throw new ValidateException('至少一条成本明细');
        if ($reason === '') throw new ValidateException('平台调账必须填写 reason（审计要求）');
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($clean as $it) {
            $rows[] = $it + [
                'order_id' => $orderId,
                'mer_id' => $merId > 0 ? $merId : (int)($order['mer_id'] ?? 0),
                'audit_status' => self::AUDIT_CONFIRMED,
                'locked_at' => $now,
                'create_time' => $now, 'update_time' => $now,
            ];
        }
        $inserted = [];
        Db::transaction(function () use ($rows, &$inserted) {
            foreach ($rows as $row) {
                $inserted[] = (int)Db::name(self::TABLE)->insertGetId($row);
            }
        });
        $this->logOperation($operator, 'order_cost_adjust', $orderId,
            '平台调账（' . $reason . '）追加 ' . $this->sumItems($clean) . ' 元：' . implode('、', array_column($clean, 'item_name')),
            $rows);
        return [
            'order_id' => $orderId,
            'count' => count($inserted),
            'detail_ids' => $inserted,
            'source' => self::SRC_PLATFORM_ADJUST,
            'reason' => $reason,
            'summary' => $this->summary($orderId),
        ];
    }

    /** 批量置为已锁定/平台已确认（锁毛利时调用） */
    public function markLocked(int $orderId): int
    {
        if (!$this->hasLockColumns()) return 0;
        $now = date('Y-m-d H:i:s');
        return (int)Db::name(self::TABLE)->where('order_id', $orderId)
            ->where('locked_at', null)
            ->update(['audit_status' => self::AUDIT_CONFIRMED, 'locked_at' => $now, 'update_time' => $now]);
    }

    /** 锁定状态（订单状态 / 明细锁定 / 毛利锁定） */
    public function lockState(int $orderId): array
    {
        $order = Db::name('store_order')->where('order_id', $orderId)
            ->field('order_id,paid,status,is_del')->find() ?: [];
        $snap = Db::name(self::PROFIT_TABLE)->where('biz_key', 'o:' . $orderId)
            ->field('id,calc_version,cost_locked,locked_at,cost_version,profit_amount')->find() ?: [];
        $rows = $this->hasLockColumns()
            ? Db::name(self::TABLE)->where('order_id', $orderId)
                ->field('COUNT(*) AS rows_count,SUM(IF(locked_at IS NOT NULL,1,0)) AS locked_rows,MAX(locked_at) AS locked_at')
                ->find()
            : ['rows_count' => Db::name(self::TABLE)->where('order_id', $orderId)->count(), 'locked_rows' => 0, 'locked_at' => null];
        $status = (int)($order['status'] ?? 0);
        return [
            'order_id' => $orderId,
            'order_status' => $status,
            'paid' => (int)($order['paid'] ?? 0),
            'shipped' => $status >= 1,
            'rows_count' => (int)($rows['rows_count'] ?? 0),
            'locked_rows' => (int)($rows['locked_rows'] ?? 0),
            'rows_locked_at' => $rows['locked_at'] ?? null,
            'snapshot_id' => (int)($snap['id'] ?? 0),
            'snapshot_calc_version' => (string)($snap['calc_version'] ?? ''),
            'cost_locked' => (int)($snap['cost_locked'] ?? 0),
            'snapshot_locked_at' => $snap['locked_at'] ?? null,
            'cost_version' => (int)($snap['cost_version'] ?? 0),
            'profit_amount' => isset($snap['profit_amount']) ? round((float)$snap['profit_amount'], 2) : null,
            'editable' => $this->editable($status, $snap, (int)($rows['locked_rows'] ?? 0), self::SRC_MERCHANT),
        ];
    }

    /** 供毛利池口径核对：按类型汇总 + 合计（元） */
    public function costCaliber(int $orderId): array
    {
        $byType = ['product' => 0.0, 'delivery' => 0.0, 'packing' => 0.0, 'payment' => 0.0, 'other' => 0.0];
        foreach (Db::name(self::TABLE)->where('order_id', $orderId)
                     ->field('item_type,SUM(amount) AS amount')->group('item_type')->select()->toArray() as $r) {
            $t = (string)$r['item_type'];
            $byType[$t] = round((float)$r['amount'], 2);
        }
        return [
            'order_id' => $orderId,
            'by_type' => $byType,
            'order_cost_total' => round(array_sum($byType), 2),
            'formula' => 'G = 结算金额(实付-运费) - 供货价(SKU成本) - 成本模块(配送/物流/打包/其他) - 订单级成本合计(本表)',
        ];
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function legacyReplace(int $orderId, int $merId, array $items): array
    {
        if ($orderId <= 0) throw new ValidateException('订单 ID 必填');
        if ($merId <= 0) throw new ValidateException('品牌 ID 必填');
        $clean = [];
        $now = date('Y-m-d H:i:s');
        foreach ($items as $it) {
            $type = (string)($it['item_type'] ?? 'other');
            if (!in_array($type, self::TYPES, true)) throw new ValidateException('费用类型不合法：' . $type);
            $bearer = (string)($it['bearer'] ?? 'merchant');
            if (!in_array($bearer, self::BEARERS, true)) throw new ValidateException('承担方不合法');
            $amount = round((float)($it['amount'] ?? 0), 2);
            if ($amount < 0) throw new ValidateException('费用金额不能为负');
            $roleKey = (string)($it['role_key'] ?? '');
            if ($bearer === 'role' && $roleKey === '') throw new ValidateException('角色承担必须指定 role_key');
            $clean[] = [
                'order_id' => $orderId, 'mer_id' => $merId,
                'item_type' => $type, 'item_name' => mb_substr((string)($it['item_name'] ?? ''), 0, 64),
                'amount' => $amount, 'bearer' => $bearer, 'role_key' => $roleKey,
                'source' => mb_substr((string)($it['source'] ?? ''), 0, 32),
                'calc_unit' => mb_substr((string)($it['calc_unit'] ?? ''), 0, 16),
                'create_time' => $now, 'update_time' => $now,
            ];
        }
        if (!$clean) throw new ValidateException('至少一条费用明细');

        return Db::transaction(function () use ($orderId, $clean) {
            Db::name(self::TABLE)->where('order_id', $orderId)->delete();
            Db::name(self::TABLE)->insertAll($clean);
            return ['order_id' => $orderId, 'count' => count($clean)];
        });
    }

    /** 校验明细并补齐新列字段（不落库） */
    private function validateItems(array $items, array $order, string $source, array $operator): array
    {
        $clean = [];
        $now = date('Y-m-d H:i:s');
        foreach ($items as $it) {
            $type = (string)($it['item_type'] ?? 'other');
            if (!in_array($type, self::TYPES, true)) throw new ValidateException('费用类型不合法：' . $type
                . '（允许：' . implode('/', self::TYPES) . '）');
            $bearer = (string)($it['bearer'] ?? 'merchant');
            if (!in_array($bearer, self::BEARERS, true)) throw new ValidateException('承担方不合法（允许：merchant/platform/role）');
            $amount = round((float)($it['amount'] ?? 0), 2);
            if ($amount < 0) throw new ValidateException('费用金额不能为负');
            $roleKey = (string)($it['role_key'] ?? '');
            if ($bearer === 'role' && $roleKey === '') throw new ValidateException('角色承担必须指定 role_key');
            $itemName = trim((string)($it['item_name'] ?? ''));
            if ($itemName === '') $itemName = self::TYPE_NAMES[$type] ?? $type;
            $clean[] = [
                'item_type' => $type,
                'item_name' => mb_substr($itemName, 0, 64),
                'amount' => $amount,
                'bearer' => $bearer,
                'role_key' => mb_substr($roleKey, 0, 32),
                'source' => mb_substr($source, 0, 32),
                'calc_unit' => mb_substr((string)($it['calc_unit'] ?? 'order'), 0, 16),
                'operator_id' => (int)($operator['operator_id'] ?? 0),
                'voucher' => mb_substr((string)($it['voucher'] ?? ($operator['voucher'] ?? '')), 0, 255),
            ];
        }
        return $clean;
    }

    /** 可编辑性校验；$platform=true 时放宽「已录入即锁」限制（仅平台代录/调账） */
    private function assertEditable(int $orderId, string $source, bool $platform = false, bool $allowShipped = false): array
    {
        if ($orderId <= 0) throw new ValidateException('订单 ID 必填');
        $order = Db::name('store_order')->where('order_id', $orderId)->find();
        if (!$order) throw new ValidateException('订单不存在：' . $orderId);
        if ((int)$order['paid'] !== 1) throw new ValidateException('订单未支付，禁止录入成本：' . $orderId);
        if ((int)$order['is_del'] !== 0) throw new ValidateException('订单已删除，禁止录入成本：' . $orderId);
        $status = (int)$order['status'];
        if ($status >= 1 && !$allowShipped) {
            throw new ValidateException('订单已发货/已完成（order_status=' . $status . '），成本已锁定，不可修改；'
                . '如需补录/调账请走平台代录（proxy）或平台调账（adjust）接口');
        }
        $snap = Db::name(self::PROFIT_TABLE)->where('biz_key', 'o:' . $orderId)
            ->field('id,cost_locked,locked_at,cost_version')->find() ?: [];
        if ((int)($snap['cost_locked'] ?? 0) === 1) {
            throw new ValidateException('毛利已锁定（order_profit.cost_locked=1，locked_at=' . ($snap['locked_at'] ?? '-')
                . '），成本不可修改；如需调账请走平台调账（P2 支持解锁重算）');
        }
        if ($this->hasLockColumns()) {
            $locked = Db::name(self::TABLE)->where('order_id', $orderId)->whereNotNull('locked_at')
                ->field('MAX(locked_at) AS locked_at')->value('locked_at');
            if ($locked && !$platform) {
                throw new ValidateException('成本已于 ' . $locked . ' 录入并锁定，品牌不可修改；'
                    . '如需修正请走平台代录/调账接口（需平台权限）');
            }
        }
        return $order;
    }

    private function editable(int $status, array $snap, int $lockedRows, string $source): bool
    {
        if ($status >= 1) return false;
        if ((int)($snap['cost_locked'] ?? 0) === 1) return false;
        if ($lockedRows > 0 && $source === self::SRC_MERCHANT) return false;
        return true;
    }

    private function assertEnhanced(): void
    {
        if (!$this->enhanced()) {
            throw new ValidateException('分润 v2 成本接线未启用（msd_profit_v2_enabled=0 或 order_cost_detail 未扩列），拒绝执行');
        }
    }

    private function sumItems(array $items): string
    {
        $sum = 0.0;
        foreach ($items as $it) $sum += (float)($it['amount'] ?? 0);
        return number_format($sum, 2, '.', '');
    }

    private function logOperation(array $operator, string $action, int $targetId, string $remark, array $after = []): void
    {
        try {
            app()->make(OperationLogRepository::class)->record(
                (int)($operator['operator_id'] ?? 0),
                (string)($operator['operator_account'] ?? $operator['operator_name'] ?? 'platform'),
                'meishida_order_cost',
                $action,
                $targetId,
                $remark,
                $after
            );
        } catch (\Throwable $e) {
            // 审计失败不阻断业务（与 OperationLogRepository 口径一致）
        }
    }
}
