<?php
// +----------------------------------------------------------------------
// | 每食达二开：采购会员等级规则（方案 B · 运营可配可查）
// | 表：eb_meishida_member_level（无数据时回落到 DEFAULT_RULES）
// | 口径：
// |   1) 等级 L1/L2/L3 由运营在后台配置升级条件（认证 / 活跃分 / 订单数 / 消费额 / 注册天数）；
// |   2) 权益 benefits_json 只放「能兑现」项；status=0 的权益接口不下发、小程序不渲染；
// |   3) 等级只给服务权益，不参与任何价格；本仓库不读写价格/成本定价字段。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MemberLevelRepository
{
    const TABLE = 'meishida_member_level';
    const MAX_LEVEL = 3;

    /** 默认规则（表空/异常时兜底；与种子一致） */
    const DEFAULT_RULES = [
        1 => [
            'level' => 1, 'level_code' => 'L1', 'name' => '认证买家',
            'upgrade_condition_json' => '{"require_cert":1,"min_score":20,"min_orders":0,"min_purchase":0,"min_active_days":0}',
            'benefits_json' => '[{"code":"sample_quota","name":"每月 1 次拿样额度","desc":"等级 L1 每月可 0 元拿样 1 次","value":1,"status":1}]',
            'status' => 1, 'sort' => 30,
        ],
        2 => [
            'level' => 2, 'level_code' => 'L2', 'name' => '活跃买家',
            'upgrade_condition_json' => '{"require_cert":1,"min_score":40,"min_orders":0,"min_purchase":0,"min_active_days":0}',
            'benefits_json' => '[{"code":"sample_quota","name":"每月 2 次拿样额度","desc":"等级 L2 每月可 0 元拿样 2 次","value":2,"status":1}]',
            'status' => 1, 'sort' => 20,
        ],
        3 => [
            'level' => 3, 'level_code' => 'L3', 'name' => '核心买家',
            'upgrade_condition_json' => '{"require_cert":1,"min_score":60,"min_orders":0,"min_purchase":0,"min_active_days":0}',
            'benefits_json' => '[{"code":"sample_quota","name":"每月 3 次拿样额度","desc":"等级 L3 每月可 0 元拿样 3 次","value":3,"status":1}]',
            'status' => 1, 'sort' => 10,
        ],
    ];

    /** 等级名兜底（L0 未定级） */
    const LEVEL_NAMES = [0 => '新客', 1 => '认证买家', 2 => '活跃买家', 3 => '核心买家'];

    /** L0 兜底权益：仅基础浏览，不下发 */
    const LEVEL_RIGHTS = [0 => [], 1 => ['每月 1 次拿样额度'], 2 => ['每月 2 次拿样额度'], 3 => ['每月 3 次拿样额度']];

    /**
     * 规则列表（$onlyActive=true 只返回启用项，按 level 升序）
     */
    public function rules(bool $onlyActive = true): array
    {
        $rows = [];
        try {
            $query = Db::name(self::TABLE);
            if ($onlyActive) $query->where('status', 1);
            $rows = $query->order('level asc,id asc')->select()->toArray();
        } catch (\Throwable $e) {
            $rows = [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->formatRule($row);
        }
        if (!$out && $onlyActive) {
            foreach (self::DEFAULT_RULES as $rule) {
                $out[] = $this->formatRule($rule);
            }
        }
        return $out;
    }

    /** 全部规则（后台用，含停用） */
    public function allRules(): array
    {
        $rows = [];
        try {
            $rows = Db::name(self::TABLE)->order('level asc,id asc')->select()->toArray();
        } catch (\Throwable $e) {
            $rows = [];
        }
        $out = [];
        foreach ($rows as $row) $out[] = $this->formatRule($row);
        return $out;
    }

    /** 按等级取规则（启用项优先，表空回落默认） */
    public function ruleByLevel(int $level): ?array
    {
        foreach ($this->rules(true) as $rule) {
            if ((int)$rule['level'] === $level) return $rule;
        }
        return null;
    }

    public function nameOf(int $level): string
    {
        $rule = $this->ruleByLevel($level);
        if ($rule) return (string)$rule['name'];
        return self::LEVEL_NAMES[$level] ?? ('L' . $level);
    }

    /** 等级标识 L1/L2/L3 */
    public function codeOf(int $level): string
    {
        $rule = $this->ruleByLevel($level);
        if ($rule) return (string)$rule['level_code'];
        return 'L' . $level;
    }

    /**
     * 按指标匹配等级
     * $ctx = [score,cert,paid_orders,total_purchase,active_days]
     * 返回 ['level'=>int,'rule'=>?array,'missing'=>array]  missing 为下一等级未满足项（用于进度展示）
     */
    public function match(array $ctx): array
    {
        $rules = $this->rules(true);
        usort($rules, fn($a, $b) => $a['level'] <=> $b['level']);
        $matched = 0;
        $matchedRule = null;
        foreach ($rules as $rule) {
            if ($this->passes($rule['condition'], $ctx)) {
                $matched = (int)$rule['level'];
                $matchedRule = $rule;
            }
        }
        $next = null;
        foreach ($rules as $rule) {
            if ((int)$rule['level'] > $matched) { $next = $rule; break; }
        }
        return ['level' => $matched, 'rule' => $matchedRule, 'next' => $next];
    }

    /** 单条规则条件是否满足 */
    public function passes(array $cond, array $ctx): bool
    {
        if (!empty($cond['require_cert']) && empty($ctx['cert'])) return false;
        if ((int)($cond['min_score'] ?? 0) > (int)($ctx['score'] ?? 0)) return false;
        if ((int)($cond['min_orders'] ?? 0) > (int)($ctx['paid_orders'] ?? 0)) return false;
        if ((float)($cond['min_purchase'] ?? 0) > (float)($ctx['total_purchase'] ?? 0)) return false;
        if ((int)($cond['min_active_days'] ?? 0) > (int)($ctx['active_days'] ?? 0)) return false;
        return true;
    }

    /** 条件中文描述（后台列表 / 小程序规则页共用） */
    public function conditionText(array $cond): string
    {
        $parts = [];
        if (!empty($cond['require_cert'])) $parts[] = '完成采购商认证';
        if ((int)($cond['min_score'] ?? 0) > 0) $parts[] = '活跃分 ≥ ' . (int)$cond['min_score'];
        if ((int)($cond['min_orders'] ?? 0) > 0) $parts[] = '有效订单 ≥ ' . (int)$cond['min_orders'] . ' 单';
        if ((float)($cond['min_purchase'] ?? 0) > 0) $parts[] = '累计采购 ≥ ¥' . number_format((float)$cond['min_purchase'], 0);
        if ((int)($cond['min_active_days'] ?? 0) > 0) $parts[] = '注册满 ' . (int)$cond['min_active_days'] . ' 天';
        return $parts ? implode('、', $parts) : '无门槛';
    }

    /**
     * 保存规则（按 id 或 level 更新；level 不存在则创建）
     */
    public function saveRule(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $level = (int)($data['level'] ?? 0);
        if ($level < 1 || $level > self::MAX_LEVEL) throw new ValidateException('等级只支持 L1/L2/L3');
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') throw new ValidateException('请填写等级名称');
        $cond = $this->normalizeCondition($data['upgrade_condition'] ?? $data['upgrade_condition_json'] ?? []);
        $benefits = $this->normalizeBenefits($data['benefits'] ?? $data['benefits_json'] ?? []);
        $now = date('Y-m-d H:i:s');
        $row = [
            'level' => $level,
            'level_code' => 'L' . $level,
            'name' => $name,
            'upgrade_condition_json' => json_encode($cond, JSON_UNESCAPED_UNICODE),
            'benefits_json' => json_encode($benefits, JSON_UNESCAPED_UNICODE),
            'status' => (int)($data['status'] ?? 1) === 0 ? 0 : 1,
            'sort' => (int)($data['sort'] ?? (10 * (self::MAX_LEVEL - $level + 1))),
            'update_time' => $now,
        ];
        if ($id > 0) {
            $exists = Db::name(self::TABLE)->where('id', $id)->find();
            if (!$exists) throw new ValidateException('等级规则不存在');
            Db::name(self::TABLE)->where('id', $id)->update($row);
            return $this->formatRule(array_merge($exists, $row, ['id' => $id]));
        }
        $exists = Db::name(self::TABLE)->where('level', $level)->find();
        if ($exists) {
            Db::name(self::TABLE)->where('id', (int)$exists['id'])->update($row);
            return $this->formatRule(array_merge($exists, $row));
        }
        $row['create_time'] = $now;
        $newId = (int)Db::name(self::TABLE)->insertGetId($row);
        $row['id'] = $newId;
        return $this->formatRule($row);
    }

    public function toggle(int $id, int $status): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if (!$row) throw new ValidateException('等级规则不存在');
        Db::name(self::TABLE)->where('id', $id)->update(['status' => $status === 1 ? 1 : 0, 'update_time' => date('Y-m-d H:i:s')]);
        return ['id' => $id, 'status' => $status === 1 ? 1 : 0];
    }

    /**
     * 权益规范化：[{code,name,desc,value,status}]；支持出参为 JSON 字符串或已解码数组
     */
    public function normalizeBenefits($raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true) ?: [];
        }
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $item) {
            if (!is_array($item)) continue;
            $code = trim((string)($item['code'] ?? ''));
            if ($code === '') continue;
            $meta = MeishidaMemberRepository::benefitMeta($code);
            $value = is_numeric($item['value'] ?? null) ? (float)$item['value'] : (float)($meta['value'] ?? 0);
            $name = trim((string)($item['name'] ?? ''));
            // 后台勾选时提交的是目录通用名：按 code + value 自动组合成可读文案（如「每月 2 次拿样额度」）
            if ($name === '' || $name === (string)($meta['name'] ?? '')) {
                $name = $this->composeBenefitName($code, $value);
            }
            $out[] = [
                'code' => $code,
                'name' => $name,
                'desc' => trim((string)($item['desc'] ?? ($meta['desc'] ?? ''))),
                'value' => $value,
                'status' => (int)($item['status'] ?? 1) === 0 ? 0 : 1,
            ];
        }
        return $out;
    }

    /** 权益可读名称（后台只传 code+value 时自动组合；小程序直接展示该名称） */
    public function composeBenefitName(string $code, float $value): string
    {
        if ($code === 'sample_quota') {
            return $value > 0 ? ('每月 ' . (int)$value . ' 次拿样额度') : '拿样额度';
        }
        if ($code === 'monthly_coupon') {
            $amount = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
            return $value > 0 ? ('每月 ' . $amount . ' 元券') : '每月平台券';
        }
        $meta = MeishidaMemberRepository::benefitMeta($code);
        return (string)($meta['name'] ?? $code);
    }

    public function normalizeCondition($raw): array
    {        if (is_string($raw)) $raw = json_decode($raw, true) ?: [];
        if (!is_array($raw)) $raw = [];
        return [
            'require_cert' => !empty($raw['require_cert']) ? 1 : 0,
            'min_score' => max(0, (int)($raw['min_score'] ?? 0)),
            'min_orders' => max(0, (int)($raw['min_orders'] ?? 0)),
            'min_purchase' => max(0, round((float)($raw['min_purchase'] ?? 0), 2)),
            'min_active_days' => max(0, (int)($raw['min_active_days'] ?? 0)),
        ];
    }

    private function formatRule(array $row): array
    {
        $cond = json_decode((string)($row['upgrade_condition_json'] ?? ''), true);
        if (!is_array($cond)) {
            // 兜底：DEFAULT_RULES 里是 JSON 字符串，正常解析
            $cond = is_array($row['upgrade_condition_json'] ?? null) ? $row['upgrade_condition_json'] : [];
        }
        $cond = $this->normalizeCondition($cond);
        $benefits = $this->normalizeBenefits($row['benefits_json'] ?? '[]');
        $level = (int)($row['level'] ?? 1);
        return [
            'id' => (int)($row['id'] ?? 0),
            'level' => $level,
            'level_code' => (string)($row['level_code'] ?? ('L' . $level)),
            'name' => (string)($row['name'] ?? (self::LEVEL_NAMES[$level] ?? ('L' . $level))),
            'condition' => $cond,
            'condition_text' => $this->conditionText($cond),
            'benefits' => $benefits,
            'status' => (int)($row['status'] ?? 1),
            'sort' => (int)($row['sort'] ?? 0),
            'update_time' => $row['update_time'] ?? '',
        ];
    }
}
