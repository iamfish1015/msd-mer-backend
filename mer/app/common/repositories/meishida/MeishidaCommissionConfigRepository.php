<?php
// +----------------------------------------------------------------------
// | 每食达二开：A7-4 佣金/推广可调参数（D-625）
// | 所有参数必须后台可配；服务端校验上下限，禁止只写代码常量。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MeishidaCommissionConfigRepository
{
    const TABLE = 'meishida_commission_config';

    /** @var array<string,array> */
    private $cache = [];

    /** 分组列表（后台设置页使用） */
    public function grouped(): array
    {
        $rows = Db::name(self::TABLE)->where('status', 1)
            ->order('group_key ASC, sort ASC, config_id ASC')->select()->toArray();
        $groups = [];
        foreach ($rows as $row) {
            $key = $row['group_key'];
            if (!isset($groups[$key])) {
                $groups[$key] = ['group_key' => $key, 'group_name' => $row['group_name'], 'items' => []];
            }
            $row['options_json'] = $this->decodeJson($row['options_json'] ?? '');
            $groups[$key]['items'][] = $row;
        }
        return array_values($groups);
    }

    /** 取单个参数原始值 */
    public function get(string $key, $default = null)
    {
        if (array_key_exists($key, $this->cache)) return $this->cache[$key];
        $row = Db::name(self::TABLE)->where('config_key', $key)->where('status', 1)->find();
        if (!$row) return $default;
        $this->cache[$key] = $row;
        return $row;
    }

    public function getFloat(string $key, float $default = 0.0): float
    {
        $row = $this->get($key);
        return $row ? (float)$row['value'] : $default;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $row = $this->get($key);
        return $row ? (int)$row['value'] : $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $row = $this->get($key);
        return $row ? (int)$row['value'] === 1 : $default;
    }

    public function getJson(string $key, $default = null)
    {
        $row = $this->get($key);
        if (!$row) return $default;
        $decoded = json_decode((string)$row['value'], true);
        return is_array($decoded) ? $decoded : $default;
    }

    /** 批量保存（后台设置页） */
    public function saveBatch(array $items, int $operatorId): array
    {
        if (!$items) throw new ValidateException('没有需要保存的参数');
        $rows = Db::name(self::TABLE)->where('status', 1)->select()->toArray();
        $map = array_column($rows, null, 'config_key');
        $updates = [];
        foreach ($items as $item) {
            $key = trim((string)($item['config_key'] ?? ''));
            if ($key === '' || !isset($map[$key])) throw new ValidateException('参数不存在：' . $key);
            $row = $map[$key];
            $value = $this->validateValue($row, $item['value'] ?? '');
            $updates[$key] = ['value' => $value, 'operator_id' => $operatorId, 'update_time' => date('Y-m-d H:i:s')];
        }
        if (!$updates) throw new ValidateException('没有有效参数');
        // 跨字段约束：业务员占池下限不得高于上限
        $current = [];
        foreach ($map as $key => $row) $current[$key] = (float)$row['value'];
        foreach ($updates as $key => $data) $current[$key] = (float)$data['value'];
        if (isset($current['commission.sales_min'], $current['commission.sales_max'])
            && $current['commission.sales_min'] > $current['commission.sales_max']) {
            throw new ValidateException('业务员占池下限不能高于上限');
        }
        if (isset($current['withdraw.min_amount'], $current['withdraw.max_amount'])
            && $current['withdraw.max_amount'] > 0
            && $current['withdraw.min_amount'] > $current['withdraw.max_amount']) {
            throw new ValidateException('起提金额不能高于单笔最高提现金额');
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
        if ($type === 'switch') {
            $v = (int)$value;
            if (!in_array($v, [0, 1], true)) throw new ValidateException($row['config_name'] . '只能为 0/1');
            return (string)$v;
        }
        if ($type === 'number' || $type === 'percent') {
            if (!is_numeric($value)) throw new ValidateException($row['config_name'] . '必须是数字');
            $v = (float)$value;
            if ($row['min_value'] !== null && $v < (float)$row['min_value'] - 0.000001) {
                throw new ValidateException($row['config_name'] . '不能低于下限 ' . $row['min_value']);
            }
            if ($row['max_value'] !== null && $v > (float)$row['max_value'] + 0.000001) {
                throw new ValidateException($row['config_name'] . '不能高于上限 ' . $row['max_value']);
            }
            return number_format($v, 4, '.', '');
        }
        if ($type === 'json') {
            $decoded = is_array($value) ? $value : json_decode((string)$value, true);
            if (!is_array($decoded)) throw new ValidateException($row['config_name'] . '必须是合法 JSON');
            if ($row['config_key'] === 'promoter.milestones') {
                $decoded = $this->validateMilestones($decoded);
            }
            return json_encode($decoded, JSON_UNESCAPED_UNICODE);
        }
        $value = trim((string)$value);
        if (mb_strlen($value) > 2000) throw new ValidateException($row['config_name'] . '内容过长');
        return $value;
    }

    private function validateMilestones(array $milestones): array
    {
        $clean = [];
        foreach ($milestones as $threshold => $amount) {
            $t = (int)$threshold;
            $a = (float)$amount;
            if ($t <= 0) throw new ValidateException('访客里程碑人数必须大于 0');
            if ($a < 0 || $a > 10000) throw new ValidateException('访客里程碑奖励须在 0–10000');
            $clean[$t] = $a;
        }
        if (!$clean) throw new ValidateException('访客里程碑至少配置一档');
        ksort($clean);
        return $clean;
    }

    private function decodeJson($value): array
    {
        if (is_array($value)) return $value;
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }
}
