<?php
// +----------------------------------------------------------------------
// | 每食达二开：预存 A 线 · 财务参数配置（A-API-47 P0 部分 / A-P0-07）
// | 表：eb_meishida_finance_config（DDL 草案：backend/backup/d-20261213-prepaid-a-p0-3to7-ddl.sql）
// | 口径（41-预存费用方案 §2.7.2，Q2 2026-12-12 已确认）：
// |   单笔充值 200,000 / 单日累计 500,000 / 单客户累计余额 500,000（含赠送）
// |   ≤10,000 免审 / ≥50,000 转人工审核；全部平台可配，调整只拦新增、不追缴存量。
// | 说明：充值/余额总闸（recharge_switch / balance_func_status / yue_pay_status）仍由原生
// |   eb_system_config_value 承载（后台「商城配置」页维护），本表只放 A 线专属限额/阈值。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class MeishidaFinanceConfigRepository
{
    const TABLE = 'meishida_finance_config';

    /** 缺表/缺配置时的兜底默认值（与 DDL 种子一致；DDL 已执行时以表内值为准） */
    const DEFAULTS = [
        'recharge.single_limit'      => '200000',
        'recharge.daily_limit'       => '500000',
        'recharge.total_limit'       => '500000',
        'recharge.free_audit_limit'  => '10000',
        'recharge.manual_audit_limit'=> '50000',
        'recharge.audit_hold'        => '0',
        'recharge.give_rate_max'     => '0.3000',
        'recharge.dedup_seconds'     => '60',
        'recharge.order_expire_minutes' => '15',
        'recharge.rate_limit_per_min' => '5',
        'refund.audit_threshold'     => '5000',
        'refund.daily_limit'         => '100000',
    ];

    private static $tableExists = null;
    private static $checkedAt = 0;

    /** @var array<string,string> */
    private $cache = [];

    /**
     * 配置表是否已建（两阶段上线：DDL 未执行时回退默认值并告警，不阻断页面）
     * 缺表时 60s 内不重复探测（Swoole 常驻内存；DDL 执行后自动恢复）
     */
    public function tableExists(): bool
    {
        if (self::$tableExists === true) return true;
        if (self::$tableExists === false && (time() - self::$checkedAt) < 60) return false;
        self::$checkedAt = time();
        try {
            // 守卫修复（2026-12-13）：本环境 find() 对缺表不抛异常（返回 null）→ 用 SHOW TABLES 显式判表
            $table = (string)Db::name(self::TABLE)->getTable();
            self::$tableExists = !empty(Db::query('SHOW TABLES LIKE \'' . $table . '\''));
            if (!self::$tableExists) {
                Log::warning('[预存A线] 财务配置表未建，使用默认限额');
            }
        } catch (\Throwable $e) {
            self::$tableExists = false;
            Log::warning('[预存A线] 财务配置表探测异常：' . $e->getMessage());
        }
        return self::$tableExists;
    }

    /** 取字符串值（带默认值兜底） */
    public function getValue(string $key, string $default = ''): string
    {
        if (array_key_exists($key, $this->cache)) return $this->cache[$key];
        $fallback = self::DEFAULTS[$key] ?? $default;
        if (!$this->tableExists()) {
            $this->cache[$key] = $fallback;
            return $this->cache[$key];
        }
        $row = Db::name(self::TABLE)->where('config_key', $key)->where('status', 1)->find();
        $this->cache[$key] = $row && trim((string)$row['value']) !== '' ? trim((string)$row['value']) : $fallback;
        return $this->cache[$key];
    }

    /** 取金额（2 位小数字符串，供 bccomp/bcadd 使用） */
    public function getMoney(string $key): string
    {
        $v = $this->getValue($key, '0');
        return is_numeric($v) ? bcadd($v, '0.00', 2) : '0.00';
    }

    public function getInt(string $key, int $default = 0): int
    {
        $v = $this->getValue($key, (string)$default);
        return is_numeric($v) ? (int)$v : $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $v = $this->getValue($key, $default ? '1' : '0');
        return (int)$v === 1;
    }

    /**
     * A 线限额/阈值快照（C 端余额页、套餐列表、充值下单共用同一口径）
     * @return array
     */
    public function limits(): array
    {
        $total = $this->getMoney('recharge.total_limit');
        return [
            'single_limit'      => $this->getMoney('recharge.single_limit'),
            'daily_limit'       => $this->getMoney('recharge.daily_limit'),
            'total_limit'       => $total,
            'free_audit_limit'  => $this->getMoney('recharge.free_audit_limit'),
            'manual_audit_limit'=> $this->getMoney('recharge.manual_audit_limit'),
            'audit_hold'        => $this->getBool('recharge.audit_hold'),
            'give_rate_max'     => $this->getValue('recharge.give_rate_max', '0.3000'),
            'dedup_seconds'     => max(0, $this->getInt('recharge.dedup_seconds', 60)),
            'order_expire_minutes' => max(1, $this->getInt('recharge.order_expire_minutes', 15)),
            'rate_limit_per_min'=> max(1, $this->getInt('recharge.rate_limit_per_min', 5)),
            'refund_audit_threshold' => $this->getMoney('refund.audit_threshold'),
            'refund_daily_limit' => $this->getMoney('refund.daily_limit'),
        ];
    }

    /** 后台配置页：分组展示（与佣金参数配置页同构） */
    public function grouped(): array
    {
        if (!$this->tableExists()) {
            // 两阶段上线兼容：返回内置默认值（只读展示，保存需先执行 DDL）
            return [[
                'group_key' => 'recharge',
                'group_name' => '预存/充值限额（配置表未建，当前为默认值）',
                'items' => array_map(function ($key, $val) {
                    return [
                        'config_key' => $key,
                        'config_name' => $key,
                        'config_type' => is_numeric($val) && strpos($key, 'rate') !== false ? 'percent' : 'number',
                        'value' => $val,
                        'default_value' => $val,
                        'min_value' => null,
                        'max_value' => null,
                        'unit' => '',
                        'group_key' => 'recharge',
                        'group_name' => '预存/充值限额（配置表未建，当前为默认值）',
                    ];
                }, array_keys(self::DEFAULTS), array_values(self::DEFAULTS)),
            ]];
        }
        $rows = Db::name(self::TABLE)->where('status', 1)
            ->order('group_key ASC, sort ASC, config_id ASC')->select()->toArray();
        $groups = [];
        foreach ($rows as $row) {
            $key = $row['group_key'];
            if (!isset($groups[$key])) {
                $groups[$key] = ['group_key' => $key, 'group_name' => $row['group_name'], 'items' => []];
            }
            unset($row['value_raw']);
            $groups[$key]['items'][] = $row;
        }
        return array_values($groups);
    }

    /**
     * 批量保存（后台配置页）；服务端逐项校验类型/上下限 + 跨字段约束
     * @param array $items [{config_key, value}, ...]
     * @param int $operatorId
     * @return array
     */
    public function saveBatch(array $items, int $operatorId): array
    {
        if (!$items) throw new ValidateException('没有需要保存的参数');
        if (!$this->tableExists()) throw new ValidateException('财务配置表未建，请先执行 DDL 草案');
        $rows = Db::name(self::TABLE)->where('status', 1)->select()->toArray();
        $map = array_column($rows, null, 'config_key');
        $updates = [];
        $current = [];
        foreach ($map as $key => $row) $current[$key] = (string)$row['value'];
        foreach ($items as $item) {
            $key = trim((string)($item['config_key'] ?? ''));
            if ($key === '' || !isset($map[$key])) throw new ValidateException('参数不存在：' . $key);
            $value = $this->validateValue($map[$key], $item['value'] ?? '');
            $updates[$key] = ['value' => $value, 'operator_id' => $operatorId, 'update_time' => date('Y-m-d H:i:s')];
            $current[$key] = $value;
        }
        if (!$updates) throw new ValidateException('没有有效参数');

        // 跨字段约束（与业务口径一致，避免配置出「免审阈值 > 人工审核阈值」这类自相矛盾）
        $single = isset($current['recharge.single_limit']) ? (float)$current['recharge.single_limit'] : 0;
        $daily  = isset($current['recharge.daily_limit']) ? (float)$current['recharge.daily_limit'] : 0;
        $total  = isset($current['recharge.total_limit']) ? (float)$current['recharge.total_limit'] : 0;
        $freeAudit   = isset($current['recharge.free_audit_limit']) ? (float)$current['recharge.free_audit_limit'] : 0;
        $manualAudit = isset($current['recharge.manual_audit_limit']) ? (float)$current['recharge.manual_audit_limit'] : 0;
        if (isset($current['recharge.single_limit'], $current['recharge.daily_limit']) && $single > $daily) {
            throw new ValidateException('单笔充值上限不能高于单日累计上限');
        }
        if (isset($current['recharge.single_limit'], $current['recharge.total_limit']) && $single > $total) {
            throw new ValidateException('单笔充值上限不能高于单客户累计余额上限');
        }
        if (isset($current['recharge.free_audit_limit'], $current['recharge.manual_audit_limit']) && $freeAudit > $manualAudit) {
            throw new ValidateException('免审阈值不能高于大额人工审核阈值');
        }
        if (isset($current['recharge.manual_audit_limit'], $current['recharge.single_limit']) && $manualAudit > $single) {
            throw new ValidateException('大额人工审核阈值不能高于单笔充值上限');
        }
        if (isset($current['refund.audit_threshold'], $current['refund.daily_limit'])
            && (float)$current['refund.audit_threshold'] > (float)$current['refund.daily_limit']) {
            throw new ValidateException('退款审核阈值不能高于个人单日退款上限');
        }

        Db::transaction(function () use ($updates) {
            foreach ($updates as $key => $data) {
                Db::name(self::TABLE)->where('config_key', $key)->update($data);
            }
        });
        $this->cache = [];
        return ['count' => count($updates), 'keys' => array_keys($updates)];
    }

    private function validateValue(array $row, $value): string
    {
        $type = (string)$row['config_type'];
        $name = (string)$row['config_name'];
        if ($type === 'switch') {
            $v = (int)$value;
            if (!in_array($v, [0, 1], true)) throw new ValidateException($name . '只能为 0/1');
            return (string)$v;
        }
        if ($type === 'number' || $type === 'percent') {
            if (!is_numeric($value)) throw new ValidateException($name . '必须是数字');
            $v = (float)$value;
            if ($row['min_value'] !== null && $v < (float)$row['min_value'] - 0.000001) {
                throw new ValidateException($name . '不能低于下限 ' . $row['min_value']);
            }
            if ($row['max_value'] !== null && $v > (float)$row['max_value'] + 0.000001) {
                throw new ValidateException($name . '不能高于上限 ' . $row['max_value']);
            }
            if ($type === 'percent') return number_format($v, 4, '.', '');
            // 金额/次数统一保留 2 位小数（金额），整数类配置由 min/max 约束保证语义
            return number_format($v, 2, '.', '');
        }
        $value = trim((string)$value);
        if (mb_strlen($value) > 2000) throw new ValidateException($name . '内容过长');
        return $value;
    }
}
