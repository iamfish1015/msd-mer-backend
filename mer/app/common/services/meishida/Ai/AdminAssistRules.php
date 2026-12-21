<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台运营 AI 助手（首批 5 页）· 确定性上下文/规则/降级模板
// | 边界：
// |   - 只读：仅 SELECT（佣金配置/商户归属/角色绑定/用户昵称/订单统计/消息配置/公告统计）；
// |     不写任何业务表、不写归属/绑定/商品/配置/公告；
// |   - 只把「中文标签 + 当前值 + 业务摘要」交给模型；config_key/group_key/表名/uid/mer_id/
// |     手机号/昵称明文/模板ID 不进模型（facts 仅内部使用，promptBuilder 白名单渲染）；
// |   - 匹配/ID 查询/资质/冲突/影响统计全部确定性完成；AI 只解释、建议、写原因/文案草稿；
// |   - fallbackData() 为规则模板降级（不调模型、纯确定性、不抛异常）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

use app\common\repositories\meishida\MeishidaCommissionConfigRepository;
use think\facade\Db;

class AdminAssistRules
{
    const MAX_CONFIG_ITEMS = 24;
    const MAX_CANDIDATES = 6;
    const MAX_ERRORS = 20;
    const MAX_FORM_CONTENT_CHARS = 800;

    const OWNER_TYPES = [
        'province' => '省合伙人',
        'city' => '城市合伙人',
        'service_provider' => '服务商',
        'platform' => '平台直营',
    ];

    const ROLE_LABELS = [
        'service_provider' => '服务商',
        'leader' => '团长',
        'leader_l1' => '一级团长',
        'leader_l2' => '二级团长',
        'province' => '省合伙人',
        'city' => '城市合伙人',
        'salesman' => '分销员',
        'distributor' => '分销员',
    ];

    /** 角色绑定保存接口（RoleBindingRepository::ROLES）实际支持的角色 */
    const SAVE_ROLES = ['service_provider', 'leader', 'leader_l1', 'leader_l2', 'province', 'city'];

    const SOURCE_LABELS = [
        'admin' => '管理员操作',
        'transfer' => '归属转移',
        'promoter' => '推广员拉新',
        'service_provider' => '服务商拓展',
        'region_partner' => '区域合伙人拓展',
        'manual' => '人工录入',
        'apply' => '申请审核通过',
    ];

    const CUSTOMER_TYPES = [
        'wholesale' => '二批',
        'chain' => '餐饮连锁',
        'restaurant' => '餐饮门店',
        'canteen' => '政企校食堂',
    ];

    const FORM_FIELDS = [
        'store_name' => '商品名称',
        'store_info' => '卖点/简介',
        'keyword' => '关键词',
        'cate_code' => '商品分类',
        'content_text' => '详情描述',
        'images_main' => '主图',
        'delivery_way' => '配送方式',
        'compliance' => '合规信息',
        'tiers' => '四类客户档位价',
        'cost' => '红线价（供货价）',
        'min_price' => '最低批发价',
        'ot_price' => '市场价/划线价',
        'general' => '通用建议',
    ];

    /** 表单默认回填路径（FE 可用 context.apply_paths 覆盖） */
    const FORM_APPLY_PATHS = [
        'store_name' => 'store_name',
        'store_info' => 'store_info',
        'keyword' => 'keyword',
        'cate_code' => 'cate_code',
        'content_text' => 'content_text',
        'images_main' => 'images_main',
        'delivery_way' => 'delivery_way',
        'compliance' => 'compliance',
        'tiers' => 'tiers',
        'cost' => 'cost',
        'min_price' => 'min_price',
        'ot_price' => 'ot_price',
    ];

    const NOTICE_APPLY_PATHS = [
        'title' => 'title',
        'content' => 'content',
        'link' => 'link',
    ];

    const PRICE_POLICY_NOTE = '利润=结算价−成本−成本模块，剩余按规则分配；分润后所得以结算单为准。';

    // ================================================================ 公共小工具

    public static function str($v, int $max = 120): string
    {
        if (!is_scalar($v)) return '';
        $s = trim((string)preg_replace('/\s+/u', ' ', (string)$v));
        if (mb_strlen($s) > $max) $s = mb_substr($s, 0, $max);
        return $s;
    }

    /** 文本：去控制字符 + 正则脱敏 + 截断（用于进模型的自由文本） */
    public static function text($v, int $max = 200): string
    {
        $s = self::str($v, $max);
        if ($s === '') return '';
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
        return mb_substr(AiPiiGuard::redactText((string)$s), 0, $max);
    }

    public static function val($v, int $max = 120): string
    {
        if ($v === null) return '';
        if (is_bool($v)) return $v ? '1' : '0';
        if (is_scalar($v)) return self::text((string)$v, $max);
        if (is_array($v)) {
            $j = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return self::text($j === false ? '' : (string)$j, $max);
        }
        return '';
    }

    public static function num($v): float
    {
        if (is_int($v) || is_float($v)) return is_finite((float)$v) ? (float)$v : 0.0;
        if (is_string($v) && is_numeric(trim($v))) {
            $n = (float)trim($v);
            return is_finite($n) ? $n : 0.0;
        }
        return 0.0;
    }

    public static function intval($v): int
    {
        if (is_int($v)) return $v;
        if (is_float($v) || is_string($v)) return (int)$v;
        return 0;
    }

    /** 仅接受前端回显路径/不透明引用（字母数字 _ . [ ] - :），否则丢弃 */
    public static function path($v): string
    {
        if (!is_scalar($v)) return '';
        $s = trim((string)$v);
        if ($s === '' || strlen($s) > 80) return '';
        return preg_match('/^[A-Za-z0-9_.\-\[\]:]+$/', $s) ? $s : '';
    }

    /** 昵称/姓名脱敏：仅保留首字（不输出手机号/真实全名） */
    public static function maskName(string $name): string
    {
        $name = self::str($name, 16);
        if ($name === '') return '未命名用户';
        $first = mb_substr($name, 0, 1);
        return mb_strlen($name) <= 1 ? $first . '*' : $first . '**';
    }

    public static function statusLabel(string $status): string
    {
        if ($status === 'pass') return '通过';
        if ($status === 'warn') return '需确认';
        if ($status === 'fail') return '不通过';
        return '提示';
    }

    /** @param array<int,array> $rules */
    public static function rule(string $label, string $status, string $message): array
    {
        return [
            'label' => self::str($label, 30),
            'status' => $status,
            'status_label' => self::statusLabel($status),
            'message' => self::str($message, 160),
        ];
    }

    public static function maskMerchantName(string $name): string
    {
        $name = self::str($name, 32);
        if ($name === '') return '未命名商户';
        return mb_strlen($name) <= 2 ? mb_substr($name, 0, 1) . '**' : mb_substr($name, 0, 2) . '**';
    }

    // ================================================================ 入口：构建 facts

    /**
     * @throws \InvalidArgumentException 入参/业务对象非法（控制器转 400）
     * @throws \RuntimeException 只读查询失败（控制器转 500，脱敏文案）
     */
    public static function buildFacts(string $task, string $page, array $ctx): array
    {
        switch ($task) {
            case 'admin.config':
                return self::buildConfigFacts($ctx);
            case 'admin.owner':
                return self::buildOwnerFacts($page, $ctx);
            case 'admin.form':
                return self::buildFormFacts($ctx);
            case 'admin.notify':
                return self::buildNotifyFacts($page, $ctx);
        }
        throw new \InvalidArgumentException('不支持的 AI 任务');
    }

    // ================================================================ 1) 运营参数（admin.config）

    private static function normConfigItem($raw): ?array
    {
        if (!is_array($raw)) return null;
        $label = self::str($raw['label'] ?? $raw['key_zh'] ?? $raw['name'] ?? $raw['title'] ?? $raw['config_name'] ?? '', 60);
        if ($label === '') return null;
        $value = self::val($raw['value'] ?? $raw['uiValue'] ?? $raw['current'] ?? '', 120);
        $unit = self::str($raw['unit'] ?? '', 8);
        $type = strtolower(self::str($raw['type'] ?? $raw['config_type'] ?? '', 10));
        if (!in_array($type, ['switch', 'number', 'percent', 'text', 'json', 'enum'], true)) {
            // 容错推断：按当前值与单位推断类型（仅用于“可回填值”校验，不改变页面数据）
            if (is_numeric($value) && $unit === '%') $type = 'percent';
            elseif (is_numeric($value) && $unit === '' && (preg_match('/开关|是否|启用|开启/u', $label) && in_array($value, ['0', '1'], true))) $type = 'switch';
            elseif (is_numeric($value) && $unit === '') $type = 'number';
            else $type = 'text';
        }
        $range = '';
        if (isset($raw['range']) && is_scalar($raw['range'])) {
            $range = self::str($raw['range'], 40);
        } elseif (array_key_exists('min', $raw) || array_key_exists('max', $raw) || array_key_exists('min_value', $raw) || array_key_exists('max_value', $raw)) {
            $min = $raw['min'] ?? $raw['min_value'] ?? null;
            $max = $raw['max'] ?? $raw['max_value'] ?? null;
            $range = ($min !== null && $min !== '' ? (string)$min : '') . ' ~ ' . ($max !== null && $max !== '' ? (string)$max : '');
            $range = trim($range, ' ~');
            $range = self::str($range, 40);
        }
        $default = self::val($raw['default'] ?? $raw['default_value'] ?? '', 40);
        $group = self::str($raw['group'] ?? $raw['group_name'] ?? '', 30);
        $impact = self::text($raw['impact'] ?? $raw['impact_hint'] ?? $raw['impact_desc'] ?? '', 160);
        $danger = !empty($raw['danger']);
        $apply = self::path($raw['apply_path'] ?? $raw['apply_to'] ?? $raw['key'] ?? $raw['config_key'] ?? $raw['ref'] ?? '');
        $item = [
            'label' => $label,
            'value' => $value,
            'unit' => $unit,
            'type' => $type,
            'range' => $range,
            'default' => $default,
            'group' => $group,
            'impact' => $impact,
            'danger' => $danger,
            'apply_path' => $apply,
        ];
        return $item;
    }

    /** @return array<int,array> */
    private static function configGroupsSummary(): array
    {
        try {
            /** @var MeishidaCommissionConfigRepository $repo */
            $repo = app()->make(MeishidaCommissionConfigRepository::class);
            $grouped = $repo->grouped();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($grouped as $g) {
            $labels = [];
            foreach ((array)($g['items'] ?? []) as $it) {
                $name = self::str($it['config_name'] ?? '', 40);
                if ($name !== '') $labels[] = $name;
                if (count($labels) >= 3) break;
            }
            $out[] = [
                'label' => self::str($g['group_name'] ?? '', 30) ?: '未命名分组',
                'count' => count((array)($g['items'] ?? [])),
                'sample_labels' => $labels,
            ];
        }
        return $out;
    }

    private static function loadConfigGroupFromDb(string $needle): array
    {
        try {
            /** @var MeishidaCommissionConfigRepository $repo */
            $repo = app()->make(MeishidaCommissionConfigRepository::class);
            $grouped = $repo->grouped();
        } catch (\Throwable $e) {
            return [];
        }
        $matched = null;
        foreach ($grouped as $g) {
            $gName = (string)($g['group_name'] ?? '');
            $gKey = (string)($g['group_key'] ?? '');
            if ($needle !== '' && ($gName === $needle || $gKey === $needle)) {
                $matched = $g;
                break;
            }
        }
        if ($matched === null) return [];
        $items = [];
        foreach ((array)($matched['items'] ?? []) as $row) {
            $it = self::normConfigItem([
                'label' => $row['config_name'] ?? '',
                'value' => $row['value'] ?? '',
                'unit' => $row['unit'] ?? '',
                'type' => $row['config_type'] ?? '',
                'min' => $row['min_value'] ?? null,
                'max' => $row['max_value'] ?? null,
                'default' => $row['default_value'] ?? '',
                'group' => $matched['group_name'] ?? '',
                'apply_path' => '',
            ]);
            if ($it !== null) $items[] = $it;
            if (count($items) >= self::MAX_CONFIG_ITEMS) break;
        }
        return ['group_label' => (string)($matched['group_name'] ?? ''), 'items' => $items];
    }

    private static function normalizeBusiness($raw): array
    {
        $out = [];
        if (!is_array($raw)) return $out;
        $allow = ['daily_orders', 'avg_order_amount', 'active_merchants', 'active_users', 'active_period', 'notes'];
        foreach ($allow as $k) {
            if (!array_key_exists($k, $raw)) continue;
            $val = $raw[$k];
            if ($val === null || $val === '') continue;
            if (is_bool($val)) $val = $val ? '是' : '否';
            if (!is_scalar($val)) continue;
            $max = $k === 'notes' ? 200 : 40;
            $out[$k] = self::text((string)$val, $max);
        }
        return $out;
    }

    private static function buildConfigFacts(array $ctx): array
    {
        $items = [];
        $truncated = false;
        $rawItems = $ctx['items'] ?? null;
        if (is_array($rawItems)) {
            foreach ($rawItems as $raw) {
                $it = self::normConfigItem($raw);
                if ($it === null) continue;
                if (count($items) >= self::MAX_CONFIG_ITEMS) { $truncated = true; break; }
                $items[] = $it;
            }
        }

        $groupRaw = self::str($ctx['group'] ?? $ctx['group_key'] ?? $ctx['group_name'] ?? '', 40);
        $groups = [];
        $view = 'overview';
        $groupLabel = '';

        if ($items) {
            $view = 'items';
            if ($groupRaw !== '') {
                foreach (self::configGroupsSummary() as $g) {
                    if ($g['label'] === $groupRaw) { $groupLabel = $g['label']; break; }
                }
            }
            if ($groupLabel === '' && !empty($items[0]['group'])) $groupLabel = (string)$items[0]['group'];
            if ($groupLabel === '' && $groupRaw !== '') $groupLabel = self::str($groupRaw, 30);
        } elseif ($groupRaw !== '') {
            $loaded = self::loadConfigGroupFromDb($groupRaw);
            if (!empty($loaded['items'])) {
                $items = $loaded['items'];
                $groupLabel = (string)$loaded['group_label'];
                $view = 'group';
            }
        }
        if (!$items && $view === 'overview') {
            $groups = self::configGroupsSummary();
        }

        $business = self::normalizeBusiness($ctx['business'] ?? []);
        $pageSummary = self::text($ctx['page_summary'] ?? $ctx['summary'] ?? '', 300);

        return [
            'view' => $view,
            'group_label' => $groupLabel,
            'items' => $items,
            'groups' => $groups,
            'truncated' => $truncated,
            'business' => $business,
            'page_summary' => $pageSummary,
        ];
    }

    /** 参数项确定性风险（危险开关/越界/空值） */
    public static function configRisks(array $facts): array
    {
        $risks = [];
        foreach ((array)($facts['items'] ?? []) as $it) {
            $label = (string)($it['label'] ?? '');
            if ($label === '') continue;
            $type = (string)($it['type'] ?? '');
            $value = (string)($it['value'] ?? '');
            $danger = !empty($it['danger']) || preg_match('/总开关|总闸|全局|清空|删除|重置|关闭全部/u', $label);
            if ($danger) {
                $risks[] = [
                    'title' => '高风险参数：' . mb_substr($label, 0, 16),
                    'detail' => '该开关/参数影响面较大，修改前请确认影响并二次核对。',
                    'level' => 'high',
                ];
            }
            if ($value === '' && $type !== 'switch') {
                $risks[] = ['title' => '未填写：' . mb_substr($label, 0, 16), 'detail' => '当前值未填写，保存时可能被拒绝。', 'level' => 'medium'];
            }
            if (in_array($type, ['number', 'percent'], true) && $value !== '' && is_numeric($value)) {
                $nums = self::parseRange((string)($it['range'] ?? ''));
                if ($nums !== null) {
                    $v = (float)$value;
                    if (($nums[0] !== null && $v < $nums[0] - 0.000001) || ($nums[1] !== null && $v > $nums[1] + 0.000001)) {
                        $risks[] = [
                            'title' => '超出范围：' . mb_substr($label, 0, 16),
                            'detail' => '当前值 ' . $value . ' 不在允许范围（' . (string)$it['range'] . '）内，保存时可能被拒绝。',
                            'level' => 'high',
                        ];
                    }
                }
            }
        }
        return $risks;
    }

    /** 解析 "0 ~ 20" / "0-20" 形式的范围（仅用于建议值校验与越界提示） */
    public static function parseRange(string $range): ?array
    {
        $range = trim($range);
        if ($range === '') return null;
        if (preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*(?:~|～|至|-|到|—)\s*(-?\d+(?:\.\d+)?)\s*$/u', $range, $m)) {
            return [(float)$m[1], (float)$m[2]];
        }
        if (preg_match('/^\s*(?:>=|≥)\s*(-?\d+(?:\.\d+)?)\s*$/u', $range, $m)) return [(float)$m[1], null];
        if (preg_match('/^\s*(?:<=|≤)\s*(-?\d+(?:\.\d+)?)\s*$/u', $range, $m)) return [null, (float)$m[1]];
        return null;
    }

    /** 校验 AI 建议的可回填值（返回规范化字符串或 null=不采用） */
    public static function validateConfigSuggestedValue(array $item, $sv): ?string
    {
        if ($sv === null) return null;
        if (is_bool($sv)) $sv = $sv ? '1' : '0';
        if (!is_scalar($sv)) return null;
        $s = trim((string)$sv);
        if ($s === '' || mb_strlen($s) > 200) return null;
        $type = (string)($item['type'] ?? 'text');
        if ($type === 'switch') {
            $map = ['1' => '1', '0' => '0', '开' => '1', '关' => '0', '开启' => '1', '关闭' => '0', '启用' => '1', '停用' => '0', 'true' => '1', 'false' => '0'];
            return $map[$s] ?? null;
        }
        if (in_array($type, ['number', 'percent'], true)) {
            if (!is_numeric($s) || !is_finite((float)$s)) return null;
            $v = (float)$s;
            if ($v < 0 && strpos((string)($item['range'] ?? ''), '-') === false && $v < 0) {
                // 负值仅在范围显式允许时接受（下面按范围再校验）
            }
            $nums = self::parseRange((string)($item['range'] ?? ''));
            if ($nums !== null) {
                if ($nums[0] !== null && $v < $nums[0] - 0.000001) return null;
                if ($nums[1] !== null && $v > $nums[1] + 0.000001) return null;
            }
            if (abs($v - round($v)) < 0.000001) return (string)(int)round($v);
            return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        }
        if ($type === 'json' || $type === 'enum') return null;
        // text：禁止 PII/链接/换行，避免“采用”带回不合规内容
        if (preg_match('/[\r\n]/u', $s)) return null;
        if (AiPiiGuard::scanPii($s)) return null;
        if (preg_match('#https?://|www\.#i', $s)) return null;
        return AiPiiGuard::redactText($s);
    }

    // ================================================================ 2) 商户归属 / 角色绑定（admin.owner）

    private static function userRow(int $uid): array
    {
        if ($uid <= 0) return [];
        try {
            $row = Db::name('user')->where('uid', $uid)->field('uid,nickname,status')->find();
            return is_array($row) ? $row : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function merchantRow(int $merId): array
    {
        if ($merId <= 0) return [];
        try {
            $row = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)
                ->field('mer_id,mer_name,mer_city,status,mer_state')->find();
            return is_array($row) ? $row : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 归属人资质（与 MerchantOwnerRepository::save 的 assertOwnerRole 同口径） */
    private static function ownerQualification(string $ownerType, int $uid): array
    {
        if ($ownerType === 'platform') return [true, '平台直营无需归属人'];
        if ($uid <= 0) return [false, '未选择归属人'];
        try {
            if ($ownerType === 'province' || $ownerType === 'city') {
                $n = (int)Db::name('meishida_region_partner')->where('uid', $uid)
                    ->where('level', $ownerType)->where('status', 1)->where('is_del', 0)->count();
                return $n > 0
                    ? [true, '已开通' . self::OWNER_TYPES[$ownerType]]
                    : [false, '该用户未开通' . self::OWNER_TYPES[$ownerType] . '（需先在区域合伙人中生效）'];
            }
            if ($ownerType === 'service_provider') {
                $n = (int)Db::name('meishida_role_binding')->where('uid', $uid)
                    ->where('role_key', 'service_provider')->where('status', 1)->where('is_del', 0)->count();
                return $n > 0
                    ? [true, '已有生效的服务商角色绑定']
                    : [false, '该用户没有生效的服务商角色绑定（需先绑定服务商角色）'];
            }
        } catch (\Throwable $e) {
            return [false, '资质校验查询异常，请人工核对'];
        }
        return [false, '归属类型不合法'];
    }

    private static function ownerCandidates(string $type, array $candidateUids): array
    {
        if ($type === '' || $type === 'platform' || !isset(self::OWNER_TYPES[$type])) return [];
        $uids = [];
        $meta = [];
        if ($candidateUids) {
            foreach ($candidateUids as $u) {
                $u = self::intval($u);
                if ($u > 0 && !in_array($u, $uids, true)) { $uids[] = $u; $meta[$u] = []; }
                if (count($uids) >= self::MAX_CANDIDATES) break;
            }
        } else {
            try {
                if ($type === 'province' || $type === 'city') {
                    $rows = Db::name('meishida_region_partner')->where('level', $type)
                        ->where('status', 1)->where('is_del', 0)->field('uid,region_name')
                        ->order('partner_id desc')->limit(30)->select()->toArray();
                    foreach ($rows as $r) {
                        $u = (int)$r['uid'];
                        if ($u <= 0 || isset($meta[$u])) continue;
                        $meta[$u] = ['region' => self::str($r['region_name'] ?? '', 30)];
                        $uids[] = $u;
                        if (count($uids) >= self::MAX_CANDIDATES) break;
                    }
                } else {
                    $rows = Db::name('meishida_role_binding')->where('role_key', $type)
                        ->where('status', 1)->where('is_del', 0)->field('uid')
                        ->order('id desc')->limit(40)->select()->toArray();
                    foreach ($rows as $r) {
                        $u = (int)$r['uid'];
                        if ($u <= 0 || isset($meta[$u])) continue;
                        $meta[$u] = [];
                        $uids[] = $u;
                        if (count($uids) >= self::MAX_CANDIDATES) break;
                    }
                }
            } catch (\Throwable $e) {
                return [];
            }
        }
        $out = [];
        foreach ($uids as $i => $uid) {
            $user = self::userRow($uid);
            [$qualified, $reason] = self::ownerQualification($type, $uid);
            $owned = 0;
            try {
                $owned = (int)Db::name('meishida_merchant_owner')->where('owner_uid', $uid)
                    ->where('owner_type', $type)->where('status', 1)->where('is_del', 0)->count();
            } catch (\Throwable $e) {
            }
            $out[] = [
                'ref' => 'C' . ($i + 1),
                'name_masked' => self::maskName((string)($user['nickname'] ?? '')),
                'role_label' => self::OWNER_TYPES[$type],
                'qualified' => $qualified,
                'reasons' => [$reason],
                'owned_merchant_count' => $owned,
                'region' => (string)($meta[$uid]['region'] ?? ''),
            ];
        }
        return $out;
    }

    private static function orderImpact(int $merId): array
    {
        $out = ['orders_30d' => 0, 'gmv_30d' => 0.0, 'active_bindings' => 0, 'owner_history' => 0];
        if ($merId <= 0) return $out;
        try {
            $since = date('Y-m-d H:i:s', strtotime('-30 days'));
            $row = Db::name('store_order')->where('mer_id', $merId)->where('is_del', 0)
                ->where('paid', 1)->where('create_time', '>=', $since)
                ->field('COUNT(*) AS c, COALESCE(SUM(pay_price),0) AS s')->find();
            $out['orders_30d'] = (int)($row['c'] ?? 0);
            $out['gmv_30d'] = round((float)($row['s'] ?? 0), 2);
            $out['active_bindings'] = (int)Db::name('meishida_role_binding')->where('mer_id', $merId)
                ->where('status', 1)->where('is_del', 0)->count();
            $out['owner_history'] = (int)Db::name('meishida_merchant_owner')->where('mer_id', $merId)
                ->where('is_del', 0)->count();
        } catch (\Throwable $e) {
        }
        return $out;
    }

    private static function buildOwnerFacts(string $page, array $ctx): array
    {
        if ($page === 'role-binding') return self::buildRoleBindingFacts($ctx);
        return self::buildMerchantOwnerFacts($ctx);
    }

    private static function buildMerchantOwnerFacts(array $ctx): array
    {
        $merId = self::intval($ctx['mer_id'] ?? 0);
        if ($merId <= 0) throw new \InvalidArgumentException('请先选择商户（mer_id 必填，名称检索由 lookup 完成）');
        $merchant = self::merchantRow($merId);
        if (!$merchant) throw new \InvalidArgumentException('商户不存在或已删除');

        $ownerType = self::str($ctx['owner_type'] ?? '', 32);
        if ($ownerType !== '' && !isset(self::OWNER_TYPES[$ownerType])) throw new \InvalidArgumentException('归属类型不合法');
        $ownerUid = max(0, self::intval($ctx['owner_uid'] ?? 0));
        $transferReason = self::text($ctx['transfer_reason'] ?? '', 200);

        $currentRow = [];
        try {
            $currentRow = Db::name('meishida_merchant_owner')->where('mer_id', $merId)
                ->where('status', 1)->where('is_del', 0)->order('owner_id desc')->find() ?: [];
        } catch (\Throwable $e) {
            throw new \RuntimeException('归属数据读取异常，请稍后重试');
        }
        $currentUid = (int)($currentRow['owner_uid'] ?? 0);
        $currentType = (string)($currentRow['owner_type'] ?? '');
        $currentTypeLabel = $currentType !== '' ? (self::OWNER_TYPES[$currentType] ?? '未知类型') : '';
        $currentName = ($currentUid > 0) ? self::maskName((string)(self::userRow($currentUid)['nickname'] ?? '')) : ($currentType === 'platform' ? '平台直营' : '');

        $targetUser = $ownerUid > 0 ? self::userRow($ownerUid) : [];
        $targetName = $ownerUid > 0 ? self::maskName((string)($targetUser['nickname'] ?? '')) : ($ownerType === 'platform' ? '平台直营' : '');
        $targetSelected = $ownerType !== '' || $ownerUid > 0;
        $differs = false;
        if ($targetSelected) {
            $tType = $ownerType !== '' ? $ownerType : '';
            $tUid = $tType === 'platform' ? 0 : $ownerUid;
            if ($currentRow) {
                $differs = ($currentType !== $tType) || ((int)$currentUid !== (int)$tUid);
            } else {
                $differs = true;
            }
        }

        $rules = [];
        $rules[] = self::rule('商户有效', 'pass', '商户存在且未删除（' . self::maskMerchantName((string)$merchant['mer_name']) . '）');

        if ($currentRow) {
            if ($currentType === 'platform') {
                $rules[] = self::rule('当前归属', 'pass', '当前为平台直营（归属人固定为 0），无需归属人');
            } elseif ($currentUid <= 0) {
                $rules[] = self::rule('当前归属', 'fail', '当前归属为' . $currentTypeLabel . '但未记录归属人，建议尽快调整');
            } else {
                [$q, $qMsg] = self::ownerQualification($currentType, $currentUid);
                $rules[] = $q
                    ? self::rule('当前归属', 'pass', '当前归属为' . $currentTypeLabel . '（' . $currentName . '），' . $qMsg)
                    : self::rule('当前归属', 'fail', '当前归属为' . $currentTypeLabel . '（' . $currentName . '），但' . $qMsg);
            }
        } else {
            $rules[] = self::rule('当前归属', 'warn', '当前商户无有效归属（待归属）：订单可能进入待归属，不丢账但无法自动结算');
        }

        if ($targetSelected) {
            if ($ownerType === '') {
                $rules[] = self::rule('目标归属类型', 'fail', '已填归属人但未选择归属类型');
            } elseif ($ownerType === 'platform') {
                $rules[] = self::rule('平台直营', 'pass', '平台直营由平台自己运营，归属人固定为 0（无需选择归属人）');
            } else {
                if ($ownerUid <= 0) {
                    $rules[] = self::rule('归属人', 'fail', '请选择归属人（支持按姓名/手机号/UID 检索后带出）');
                } elseif (!$targetUser) {
                    $rules[] = self::rule('归属人', 'fail', '归属人账号不存在或已注销，请重新选择');
                } else {
                    [$q, $qMsg] = self::ownerQualification($ownerType, $ownerUid);
                    $rules[] = $q
                        ? self::rule('归属人资质', 'pass', '目标归属人 ' . $targetName . ' 资质满足：' . $qMsg)
                        : self::rule('归属人资质', 'fail', '目标归属人 ' . $targetName . ' 不满足资质：' . $qMsg);
                }
            }
            if ($differs) {
                $rules[] = $transferReason === ''
                    ? self::rule('转移原因', 'fail', '变更商户归属必须填写转移原因（写明业务背景/依据，便于审计与追溯）')
                    : self::rule('转移原因', 'pass', '已填写转移原因（' . mb_strlen($transferReason) . ' 字）');
            } elseif ($currentRow) {
                $rules[] = self::rule('归属变更', 'pass', '目标归属与当前一致，保存不会触发转移');
            }
        }

        $candidateType = $ownerType !== '' ? $ownerType : (($currentType !== '' && $currentType !== 'platform') ? $currentType : '');
        $candidateUids = is_array($ctx['candidate_uids'] ?? null) ? $ctx['candidate_uids'] : [];
        $candidates = $candidateType !== '' ? self::ownerCandidates($candidateType, $candidateUids) : [];

        $impact = self::orderImpact($merId);

        return [
            'scene' => 'merchant_owner',
            'merchant' => [
                'name' => (string)$merchant['mer_name'],
                'city' => self::str($merchant['mer_city'] ?? '', 20),
                'status_label' => ((int)$merchant['status'] === 1 && (int)$merchant['mer_state'] === 1) ? '营业中' : '非营业/待启用',
            ],
            'current' => [
                'exists' => !empty($currentRow),
                'owner_type_label' => $currentTypeLabel,
                'owner_name_masked' => $currentName,
                'effective_from' => self::str($currentRow['effective_from'] ?? '', 20),
                'source_label' => self::str(self::SOURCE_LABELS[(string)($currentRow['source'] ?? '')] ?? ($currentRow['source'] ?? ''), 20),
                'history_count' => (int)$impact['owner_history'],
            ],
            'target' => [
                'selected' => $targetSelected,
                'owner_type_label' => $ownerType !== '' ? self::OWNER_TYPES[$ownerType] : '',
                'owner_name_masked' => $targetName,
                'differs_from_current' => $differs,
            ],
            'rules' => $rules,
            'candidates' => $candidates,
            'impact' => [
                'orders_30d' => (int)$impact['orders_30d'],
                'gmv_30d' => (float)$impact['gmv_30d'],
                'active_bindings' => (int)$impact['active_bindings'],
                'owner_history' => (int)$impact['owner_history'],
            ],
            'transfer_reason' => $transferReason,
        ];
    }

    private static function buildRoleBindingFacts(array $ctx): array
    {
        $roleKey = self::str($ctx['role_key'] ?? '', 32);
        if ($roleKey === '' || !isset(self::ROLE_LABELS[$roleKey])) {
            throw new \InvalidArgumentException('角色不合法（支持：服务商/团长/一级团长/二级团长/省合伙人/城市合伙人/分销员）');
        }
        $roleLabel = self::ROLE_LABELS[$roleKey];
        $supported = in_array($roleKey, self::SAVE_ROLES, true);
        $merId = max(0, self::intval($ctx['mer_id'] ?? 0));
        $uid = max(0, self::intval($ctx['uid'] ?? 0));

        $merchant = [];
        if ($merId > 0) {
            $merchant = self::merchantRow($merId);
            if (!$merchant) throw new \InvalidArgumentException('商户不存在或已删除');
        }
        $merCity = (string)($merchant['mer_city'] ?? '');
        $user = $uid > 0 ? self::userRow($uid) : [];
        $targetName = $uid > 0 ? self::maskName((string)($user['nickname'] ?? '')) : '';

        $rules = [];
        $rules[] = self::rule('角色', 'pass', '角色：' . $roleLabel);
        $rules[] = $supported
            ? self::rule('保存支持', 'pass', '该角色可通过「保存绑定」新增/恢复')
            : self::rule('保存支持', 'fail', '当前「保存绑定」仅支持：服务商/团长/一级团长/二级团长/省合伙人/城市合伙人；' . $roleLabel . '绑定请走分销员入口，本页保存会被拒绝');
        $rules[] = $merId > 0
            ? self::rule('商户', 'pass', '商户存在（' . self::maskMerchantName((string)$merchant['mer_name']) . '，' . ($merCity !== '' ? $merCity : '城市未填') . '），保存为商户级绑定')
            : self::rule('商户', 'pass', '全平台绑定（不限商户，mer_id=0）：解析时作为兜底，多条同角色全平台绑定可能产生归属歧义');

        if ($uid <= 0) {
            $rules[] = self::rule('目标用户', 'fail', '请选择用户（支持按姓名/手机号/UID 检索后带出；AI 不猜 ID）');
        } elseif (!$user) {
            $rules[] = self::rule('目标用户', 'fail', '用户不存在，请重新检索选择');
        } else {
            $rules[] = self::rule('目标用户', 'pass', '目标用户：' . $targetName . '（账号存在）');
        }

        $targetActive = 0;
        if ($uid > 0) {
            try {
                $dup = Db::name('meishida_role_binding')->where('role_key', $roleKey)
                    ->where('mer_id', $merId)->where('uid', $uid)->find();
                if ($dup) {
                    if ((int)$dup['is_del'] === 1) {
                        $rules[] = self::rule('重复绑定', 'warn', '存在同键已删除绑定（id ' . (int)$dup['id'] . ' 已软删）：保存将恢复该行并置为生效，不会新增重复行');
                    } else {
                        $rules[] = self::rule('重复绑定', 'pass', '已存在相同生效绑定：保存将更新姓名/状态（不会新增重复行）');
                    }
                } else {
                    $rules[] = self::rule('重复绑定', 'pass', '未发现相同（角色+商户+用户）绑定');
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException('绑定数据读取异常，请稍后重试');
            }

            try {
                $others = Db::name('meishida_role_binding')->where('role_key', $roleKey)
                    ->where('mer_id', $merId)->where('status', 1)->where('is_del', 0)
                    ->where('uid', '<>', $uid)->field('uid')->select()->toArray();
                $otherUids = array_values(array_unique(array_map('intval', array_column($others, 'uid'))));
                if ($otherUids) {
                    $names = [];
                    foreach (array_slice($otherUids, 0, 3) as $ou) {
                        $names[] = self::maskName((string)(self::userRow($ou)['nickname'] ?? ''));
                    }
                    $rules[] = self::rule(
                        '绑定冲突',
                        'warn',
                        ($merId > 0 ? '同商户' : '全平台') . '已有 ' . count($otherUids) . ' 名其他' . $roleLabel . '收益人（' . implode('、', $names) . '）：保存后将出现多条生效绑定，'
                        . ($merId > 0 ? '同商户级按最新生效，可能造成归属歧义，建议先停用旧绑定' : '按辖区唯一命中/歧义待归属，请确认是否需要先停用旧绑定')
                    );
                }
            } catch (\Throwable $e) {
            }

            if ($merId === 0) {
                try {
                    $platCount = (int)Db::name('meishida_role_binding')->where('role_key', $roleKey)
                        ->where('mer_id', 0)->where('status', 1)->where('is_del', 0)->count();
                    $rules[] = $platCount > 0
                        ? self::rule('全平台绑定', 'warn', '全平台已有 ' . $platCount . ' 条生效的' . $roleLabel . '绑定：多绑定会按辖区唯一命中/歧义待归属处理（不会任取最新一条）')
                        : self::rule('全平台绑定', 'pass', '当前无全平台' . $roleLabel . '绑定');
                } catch (\Throwable $e) {
                }
            }
        }

        if ($roleKey === 'service_provider' && $merId > 0) {
            try {
                $ownerRow = Db::name('meishida_merchant_owner')->where('mer_id', $merId)
                    ->where('owner_type', 'service_provider')->where('status', 1)->where('is_del', 0)
                    ->order('owner_id desc')->find() ?: [];
                $ownerUid = (int)($ownerRow['owner_uid'] ?? 0);
                if ($ownerUid > 0) {
                    $ownerName = self::maskName((string)(self::userRow($ownerUid)['nickname'] ?? ''));
                    if ($uid > 0 && $ownerUid !== $uid) {
                        $rules[] = self::rule('归属表优先', 'warn', '该商户归属表已登记服务商（' . $ownerName . '）：服务商分润以归属表为准，本绑定表可能不生效；如需更换请先调整商户归属');
                    } elseif ($uid > 0 && $ownerUid === $uid) {
                        $rules[] = self::rule('归属表优先', 'pass', '与商户归属表登记的服务商一致');
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        if (in_array($roleKey, ['province', 'city'], true) && $uid > 0) {
            try {
                $n = (int)Db::name('meishida_region_partner')->where('uid', $uid)
                    ->where('level', $roleKey)->where('status', 1)->where('is_del', 0)->count();
                if ($n <= 0) {
                    $rules[] = self::rule('区域合伙人资质', 'warn', '该用户未开通对应' . $roleLabel . '：绑定后区域归属/分润可能不生效');
                } else {
                    $rules[] = self::rule('区域合伙人资质', 'pass', '已开通' . $roleLabel);
                }
            } catch (\Throwable $e) {
            }
        }

        if (in_array($roleKey, ['leader', 'leader_l1', 'leader_l2'], true) && $uid > 0 && $merId === 0) {
            try {
                $prof = Db::name('meishida_leader_profile')->where('uid', $uid)->where('is_del', 0)
                    ->field('region_name')->find() ?: [];
                $region = self::str($prof['region_name'] ?? '', 40);
                if ($region === '') {
                    $rules[] = self::rule('团长辖区', 'warn', '该团长未维护辖区：全平台绑定无法按商户城市唯一命中，可能进入待归属');
                } else {
                    $rules[] = self::rule('团长辖区', 'pass', '团长辖区：' . $region . '（全平台绑定按商户城市与辖区匹配）');
                }
            } catch (\Throwable $e) {
            }
        }

        if ($user) {
            try {
                $targetActive = (int)Db::name('meishida_role_binding')->where('uid', $uid)
                    ->where('status', 1)->where('is_del', 0)->count();
            } catch (\Throwable $e) {
            }
        }

        // 候选对比（确定性 lookup 结果；AI 只做对比解释）
        $candidateUids = is_array($ctx['candidate_uids'] ?? null) ? $ctx['candidate_uids'] : [];
        $candidates = [];
        try {
            $uids = [];
            $meta = [];
            if ($candidateUids) {
                foreach ($candidateUids as $u) {
                    $u = self::intval($u);
                    if ($u > 0 && !in_array($u, $uids, true)) $uids[] = $u;
                    if (count($uids) >= self::MAX_CANDIDATES) break;
                }
                foreach ($uids as $u) $meta[$u] = [];
            } elseif ($roleKey === 'province' || $roleKey === 'city') {
                $rows = Db::name('meishida_region_partner')->where('level', $roleKey)
                    ->where('status', 1)->where('is_del', 0)->field('uid,region_name')
                    ->order('partner_id desc')->limit(30)->select()->toArray();
                foreach ($rows as $r) {
                    $u = (int)$r['uid'];
                    if ($u <= 0 || isset($meta[$u])) continue;
                    $meta[$u] = ['region' => self::str($r['region_name'] ?? '', 30)];
                    $uids[] = $u;
                    if (count($uids) >= self::MAX_CANDIDATES) break;
                }
            } else {
                $rows = Db::name('meishida_role_binding')->where('role_key', $roleKey)
                    ->where('status', 1)->where('is_del', 0)->field('uid,mer_id')
                    ->order('id desc')->limit(40)->select()->toArray();
                $counts = [];
                foreach ($rows as $r) {
                    $u = (int)$r['uid'];
                    if ($u <= 0) continue;
                    $counts[$u] = ($counts[$u] ?? 0) + 1;
                }
                arsort($counts);
                foreach (array_keys($counts) as $u) {
                    $meta[$u] = ['bindings' => (int)$counts[$u]];
                    $uids[] = (int)$u;
                    if (count($uids) >= self::MAX_CANDIDATES) break;
                }
            }
            $candidates = self::roleBindingCandidates($roleKey, $supported, $uids, $meta, $merId);
        } catch (\Throwable $e) {
            $candidates = [];
        }

        $impact = self::orderImpact($merId);
        try {
            $sameMerchant = (int)Db::name('meishida_role_binding')->where('role_key', $roleKey)
                ->where('mer_id', $merId)->where('status', 1)->where('is_del', 0)->count();
            $platSame = (int)Db::name('meishida_role_binding')->where('role_key', $roleKey)
                ->where('mer_id', 0)->where('status', 1)->where('is_del', 0)->count();
        } catch (\Throwable $e) {
            $sameMerchant = 0;
            $platSame = 0;
        }
        $ownerLabel = '';
        if ($merId > 0) {
            try {
                $or = Db::name('meishida_merchant_owner')->where('mer_id', $merId)->where('status', 1)
                    ->where('is_del', 0)->order('owner_id desc')->find() ?: [];
                if ($or) $ownerLabel = self::OWNER_TYPES[(string)$or['owner_type']] ?? (string)$or['owner_type'];
            } catch (\Throwable $e) {
            }
        }

        return [
            'scene' => 'role_binding',
            'role' => [
                'label' => $roleLabel,
                'supported' => $supported,
                'save_role_labels' => array_values(array_map(function ($k) { return self::ROLE_LABELS[$k] ?? $k; }, self::SAVE_ROLES)),
            ],
            'merchant' => [
                'selected' => $merId > 0,
                'name' => $merId > 0 ? (string)$merchant['mer_name'] : '',
                'city' => $merCity,
                'is_platform' => $merId === 0,
            ],
            'target_user' => [
                'selected' => $uid > 0,
                'name_masked' => $targetName,
                'exists' => !empty($user),
            ],
            'rules' => $rules,
            'candidates' => $candidates,
            'impact' => [
                'orders_30d' => (int)$impact['orders_30d'],
                'gmv_30d' => (float)$impact['gmv_30d'],
                'same_role_on_merchant' => $sameMerchant,
                'platform_bindings' => $platSame,
                'target_active_bindings' => $targetActive,
                'merchant_owner_label' => $ownerLabel,
                'active_bindings' => (int)$impact['active_bindings'],
            ],
        ];
    }

    private static function roleBindingCandidates(string $roleKey, bool $supported, array $uids, array $meta, int $merId): array
    {
        $out = [];
        foreach ($uids as $i => $uid) {
            $user = self::userRow($uid);
            $reasons = [];
            $qualified = $supported;
            if (!$supported) {
                $reasons[] = '当前保存接口不支持该角色';
            }
            if ($roleKey === 'province' || $roleKey === 'city') {
                try {
                    $n = (int)Db::name('meishida_region_partner')->where('uid', $uid)->where('level', $roleKey)
                        ->where('status', 1)->where('is_del', 0)->count();
                    if ($n > 0) $reasons[] = '已开通' . self::ROLE_LABELS[$roleKey];
                    else { $qualified = false; $reasons[] = '未开通' . self::ROLE_LABELS[$roleKey]; }
                } catch (\Throwable $e) {
                }
            } else {
                $bc = (int)($meta[$uid]['bindings'] ?? 0);
                if ($bc > 0) $reasons[] = '已有 ' . $bc . ' 条生效的' . self::ROLE_LABELS[$roleKey] . '绑定';
                try {
                    $ob = (int)Db::name('meishida_role_binding')->where('uid', $uid)->where('role_key', $roleKey)
                        ->where('mer_id', $merId)->where('status', 1)->where('is_del', 0)->count();
                    if ($ob > 0) $reasons[] = '已绑定当前' . ($merId > 0 ? '商户' : '全平台');
                } catch (\Throwable $e) {
                }
            }
            $owned = 0;
            try {
                if ($roleKey === 'service_provider') {
                    $owned = (int)Db::name('meishida_merchant_owner')->where('owner_uid', $uid)
                        ->where('owner_type', 'service_provider')->where('status', 1)->where('is_del', 0)->count();
                }
            } catch (\Throwable $e) {
            }
            $out[] = [
                'ref' => 'C' . ($i + 1),
                'name_masked' => self::maskName((string)($user['nickname'] ?? '')),
                'qualified' => $qualified,
                'reasons' => array_values(array_unique($reasons)),
                'owned_merchant_count' => $owned,
                'region' => (string)($meta[$uid]['region'] ?? ''),
            ];
        }
        return $out;
    }

    // ================================================================ 3) 商品代录/编辑（admin.form）

    private static function normCateCandidates($raw): array
    {
        $out = [];
        if (!is_array($raw)) return $out;
        foreach ($raw as $r) {
            if (!is_array($r)) continue;
            $code = self::str($r['code'] ?? $r['value'] ?? $r['cate_code'] ?? '', 8);
            $label = self::str($r['label'] ?? $r['name'] ?? $r['cate_name'] ?? '', 40);
            if ($code === '' || !preg_match('/^\d{2,8}$/', $code)) continue;
            if ($label === '') continue;
            $out[] = ['code' => $code, 'label' => $label];
            if (count($out) >= 20) break;
        }
        return $out;
    }

    private static function normReference($raw): array
    {
        $out = ['available' => false, 'p25' => null, 'p50' => null, 'p75' => null, 'sample' => 0];
        if (!is_array($raw)) return $out;
        foreach (['p25', 'p50', 'p75'] as $k) {
            if (isset($raw[$k]) && is_numeric($raw[$k]) && (float)$raw[$k] > 0) $out[$k] = round((float)$raw[$k], 2);
        }
        $out['sample'] = max(0, self::intval($raw['sample'] ?? 0));
        $out['available'] = !empty($raw['available']) && $out['p50'] !== null;
        return $out;
    }

    /** 复用既有 PC 填价规则（AiPcPriceAssistRules::normalizeRequest/analyze/warnings）；不新造数字引擎 */
    private static function formPriceAnalysis(array $pc): ?array
    {
        if (!$pc) return null;
        $cost = max(0.0, self::num($pc['cost'] ?? 0));
        $target = $pc['target_margin'] ?? null;
        $hasTier = is_array($pc['tiers'] ?? null) && count($pc['tiers']) > 0;
        $minPrice = max(0.0, self::num($pc['min_price'] ?? 0));
        $otPrice = max(0.0, self::num($pc['ot_price'] ?? 0));
        if ($cost <= 0 && !$hasTier && $minPrice <= 0 && $otPrice <= 0) return null;

        $suggestions = [];
        if ($minPrice > 0) $suggestions[] = ['key' => 'min_price', 'label' => '最低批发价', 'price' => $minPrice];
        $tierOut = [];
        if ($hasTier) {
            foreach ($pc['tiers'] as $t) {
                if (!is_array($t)) continue;
                $ct = self::str($t['customer_type'] ?? $t['type'] ?? '', 20);
                $label = self::str($t['customer_label'] ?? $t['label'] ?? '', 20);
                if ($label === '') $label = self::CUSTOMER_TYPES[$ct] ?? '';
                $price = max(0.0, self::num($t['price'] ?? 0));
                if ($label === '' || $price <= 0) continue;
                $key = 'tier_' . ($ct !== '' ? $ct : count($tierOut));
                $suggestions[] = ['key' => $key, 'label' => $label, 'price' => $price];
                $tierOut[] = ['customer_label' => $label, 'price' => round($price, 2)];
            }
        }
        if ($otPrice > 0) $suggestions[] = ['key' => 'ot_price', 'label' => '市场价/划线价', 'price' => $otPrice];
        if (!$suggestions && $cost <= 0) return null;

        $raw = [
            'mode' => 'margin',
            'cost' => $cost,
            'target_margin' => $target !== null ? $target : 0.20,
            'tier2' => ['mode' => 1, 'value' => 0],
            'suggestions' => array_slice($suggestions, 0, 24),
        ];
        $reference = self::normReference($pc['reference'] ?? []);
        try {
            $cls = '\\app\\common\\services\\meishida\\AiPcPriceAssistRules';
            if (!class_exists($cls)) return null;
            $norm = $cls::normalizeRequest($raw);
            if (empty($norm['ok'])) return null;
            $facts = $norm['facts'];
            $analysis = $cls::analyze($facts);
            $warnings = $cls::warnings($facts, $reference, $analysis);
        } catch (\Throwable $e) {
            return null;
        }

        $suggOut = [];
        foreach ((array)($analysis['below_cost_items'] ?? []) as $b) {
            $suggOut[] = ['label' => (string)($b['label'] ?? ''), 'price' => (float)($b['price'] ?? 0), 'cost' => (float)($b['cost'] ?? 0)];
        }
        return [
            'cost' => round($cost, 2),
            'target_margin_pct' => (float)($analysis['target_margin_pct'] ?? 20),
            'min_margin_pct' => $analysis['min_margin_pct'] ?? null,
            'max_margin_pct' => $analysis['max_margin_pct'] ?? null,
            'below_cost' => !empty($analysis['below_cost']),
            'near_cost' => !empty($analysis['near_cost']),
            'thin_margin' => !empty($analysis['thin_margin']),
            'below_cost_items' => $suggOut,
            'below_cost_count' => count($suggOut),
            'suggestion_count' => (int)($analysis['suggestion_count'] ?? count($suggestions)),
            'tiers' => $tierOut,
            'reference' => $reference,
            'warnings' => array_values((array)$warnings),
            'policy' => self::PRICE_POLICY_NOTE,
            'margin_default_pct' => 20,
            'margin_slider_pct' => [10, 40],
            'near_cost_pct' => 5,
        ];
    }

    private static function buildFormFacts(array $ctx): array
    {
        $form = is_array($ctx['form'] ?? null) ? $ctx['form'] : $ctx;
        $isEdit = !empty($ctx['is_edit']);

        $cateCode = self::str($form['cate_code'] ?? '', 8);
        if ($cateCode !== '' && !preg_match('/^\d{2,8}$/', $cateCode)) $cateCode = '';
        $cateName = self::str($form['cate_name'] ?? '', 40);
        $candidates = self::normCateCandidates($ctx['cate_candidates'] ?? $form['cate_candidates'] ?? []);

        // 合规 10 项（与 P1b 表单同口径；1.0.273 5+2：必填 5 项=净含量/保质期/产地/生产商/贮存条件(storage←frozen.storage_temp)，
        // SC/执行标准/包装图为选填（required=false，包装图建议上传），进口单证按 is_import 条件必填）
        $srcComp = is_array($form['compliance'] ?? null) ? $form['compliance'] : [];
        $srcFrozenC = is_array($form['frozen_attrs'] ?? null) ? $form['frozen_attrs'] : [];
        $getC = function (string $k) use ($form, $srcComp, $srcFrozenC) {
            $aliases = $k === 'storage'
                ? ['storage', 'storage_temp']
                : ($k === 'exec_standard' ? ['exec_standard'] : ($k === 'shelf_life' ? ['shelf_life'] : [$k]));
            foreach ($aliases as $ak) {
                if (array_key_exists($ak, $srcComp)) return $srcComp[$ak];
            }
            foreach ($aliases as $ak) {
                if (array_key_exists($ak, $form)) return $form[$ak];
            }
            // 旧表单/旧数据：storage←frozen_attrs.storage_temp；exec_standard/shelf_life←frozen_attrs 同名
            $fmap = ['storage' => 'storage_temp', 'storage_temp' => 'storage_temp', 'exec_standard' => 'exec_standard', 'shelf_life' => 'shelf_life'];
            $fk = $fmap[$k] ?? $k;
            if (array_key_exists($fk, $srcFrozenC)) return $srcFrozenC[$fk];
            return null;
        };
        $compDefs = [
            'net_content' => ['净含量', true, 'text'],
            'shelf_life' => ['保质期', true, 'text'],
            'storage' => ['贮存条件', true, 'text'],
            'origin' => ['产地', true, 'text'],
            'is_import' => ['是否进口', false, 'bool'],
            'import_docs' => ['进口单证', false, 'bool'],
            'producer' => ['生产商', true, 'text'],
            'license_no' => ['生产许可证号（SC）', false, 'bool'],
            'exec_standard' => ['执行标准', false, 'text'],
            'packaging_image' => ['包装图', false, 'bool'],
        ];
        $compliance = [];
        $isImport = false;
        foreach ($compDefs as $k => $d) {
            [$label, $required, $mode] = $d;
            $v = $getC($k);
            if ($mode === 'bool') {
                if ($k === 'is_import') {
                    $filled = ($v === true || $v === 1 || $v === '1' || $v === '是');
                    $isImport = $filled;
                    $val = $filled ? '是' : '否';
                    $compliance[] = ['key' => $k, 'label' => $label, 'required' => $required, 'filled' => $filled, 'value' => $val];
                } else {
                    $filled = is_string($v) ? trim($v) !== '' : (!empty($v) && $v !== 0 && $v !== '0');
                    $compliance[] = ['key' => $k, 'label' => $label, 'required' => $required, 'filled' => $filled, 'value' => ''];
                }
            } else {
                $val = self::text($v, 64);
                $compliance[] = ['key' => $k, 'label' => $label, 'required' => $required, 'filled' => $val !== '', 'value' => $val];
            }
        }

        $frozenDefs = ['brand_name' => '品牌', 'variety' => '品种', 'box_spec' => '每件内装数/箱规', 'standard_no' => '标准号', 'glaze_rate' => '包冰率'];
        $srcFrozen = is_array($form['frozen_attrs'] ?? null) ? $form['frozen_attrs'] : [];
        $frozen = [];
        foreach ($frozenDefs as $k => $label) {
            $v = self::text($srcFrozen[$k] ?? $form[$k] ?? '', 40);
            if ($v !== '') $frozen[] = ['label' => $label, 'value' => $v];
        }

        $attrs = [];
        if (is_array($form['attrs_display'] ?? null)) {
            foreach ($form['attrs_display'] as $a) {
                if (!is_array($a)) continue;
                $l = self::str($a['label'] ?? '', 30);
                $v = self::text($a['value'] ?? '', 80);
                if ($l !== '' && $v !== '') $attrs[] = ['label' => $l, 'value' => $v];
                if (count($attrs) >= 15) break;
            }
        }

        $contentFull = self::text($form['content_text'] ?? '', 2000);
        $contentPrompt = mb_strlen($contentFull) > self::MAX_FORM_CONTENT_CHARS
            ? mb_substr($contentFull, 0, self::MAX_FORM_CONTENT_CHARS) . '…（已截断）'
            : $contentFull;

        $deliveryRaw = $form['delivery_way'] ?? [];
        $deliveryLabels = [];
        $mapDelivery = [1 => '到店自提', 2 => '快递', 3 => '同城配送'];
        if (is_array($deliveryRaw)) {
            foreach ($deliveryRaw as $d) {
                $d = self::intval($d);
                if (isset($mapDelivery[$d])) $deliveryLabels[] = $mapDelivery[$d];
            }
        } elseif (is_scalar($deliveryRaw)) {
            foreach (explode(',', (string)$deliveryRaw) as $d) {
                $d = self::intval($d);
                if (isset($mapDelivery[$d])) $deliveryLabels[] = $mapDelivery[$d];
            }
        }
        $deliveryLabels = array_values(array_unique($deliveryLabels));

        $countImages = function ($v): int {
            if (is_array($v)) return count($v);
            if (is_string($v) && trim($v) !== '') return count(array_filter(explode(',', $v), function ($x) { return trim($x) !== ''; }));
            return 0;
        };
        $imagesMain = $countImages($form['images_main'] ?? []);
        if ($imagesMain === 0 && isset($form['images_main_count'])) $imagesMain = self::intval($form['images_main_count']);

        $errors = [];
        $rawErrors = $ctx['errors'] ?? $form['errors'] ?? [];
        if (is_array($rawErrors)) {
            foreach ($rawErrors as $e) {
                if (count($errors) >= self::MAX_ERRORS) break;
                if (is_string($e)) {
                    $m = self::text($e, 120);
                    if ($m !== '') $errors[] = ['field' => 'general', 'label' => '', 'message' => $m];
                } elseif (is_array($e)) {
                    $m = self::text($e['message'] ?? $e['msg'] ?? '', 120);
                    if ($m === '') continue;
                    $f = self::str($e['field'] ?? '', 20);
                    if (!isset(self::FORM_FIELDS[$f])) $f = 'general';
                    $errors[] = ['field' => $f, 'label' => self::str($e['label'] ?? '', 30), 'message' => $m];
                }
            }
        }

        $price = self::formPriceAnalysis(is_array($ctx['price_context'] ?? null) ? $ctx['price_context'] : (is_array($ctx['price'] ?? null) ? $ctx['price'] : []));

        $applyPaths = self::FORM_APPLY_PATHS;
        if (is_array($ctx['apply_paths'] ?? null)) {
            foreach ($ctx['apply_paths'] as $k => $p) {
                if (!isset(self::FORM_APPLY_PATHS[$k])) continue;
                $safe = self::path($p);
                if ($safe !== '') $applyPaths[$k] = $safe;
            }
        }

        return [
            'view' => 'form',
            'is_edit' => $isEdit,
            'form' => [
                'store_name' => self::text($form['store_name'] ?? '', 60),
                'store_info' => self::text($form['store_info'] ?? '', 120),
                'keyword' => self::text($form['keyword'] ?? '', 60),
                'content_text' => $contentPrompt,
                'content_truncated' => mb_strlen($contentFull) > self::MAX_FORM_CONTENT_CHARS,
                'unit_name' => self::str($form['unit_name'] ?? '', 8),
                'spec_type_label' => self::intval($form['spec_type'] ?? 0) === 1 ? '多规格' : '单规格',
                'once_min_count' => max(0, self::intval($form['once_min_count'] ?? 0)),
                'is_price_negotiable_label' => !empty($form['is_price_negotiable']) ? '价格面议' : '明码标价',
                'delivery_way_labels' => $deliveryLabels,
                'images' => [
                    'main' => $imagesMain,
                    'detail' => $countImages($form['images_detail'] ?? []),
                    'shot' => $countImages($form['images_shot'] ?? []),
                ],
                'has_video' => trim((string)($form['video_link'] ?? '')) !== '',
                'cate' => ['code' => $cateCode, 'name' => $cateName, 'candidates' => $candidates],
                'compliance' => $compliance,
                'frozen' => $frozen,
                'attrs' => $attrs,
            ],
            'price' => $price,
            'errors' => $errors,
            'apply_paths' => $applyPaths,
        ];
    }

    // ================================================================ 4) 通知配置 / 公告（admin.notify）

    private static function noticeChannelLabel(int $v): string
    {
        if ($v === 1) return '开启';
        if ($v === 0) return '关闭';
        return '未配置';
    }

    private static function buildNotifyFacts(string $page, array $ctx): array
    {
        if ($page === 'notice') {
            $ann = is_array($ctx['announcement'] ?? null) ? $ctx['announcement'] : $ctx;
            $title = self::text($ann['title'] ?? '', 100);
            $content = self::text($ann['content'] ?? '', 500);
            $type = self::str($ann['type'] ?? 'system', 16);
            if (!in_array($type, ['system', 'activity'], true)) $type = 'system';
            $audience = self::str($ann['audience'] ?? 'all', 16);
            if (!in_array($audience, ['all', 'uid'], true)) $audience = 'all';
            $link = self::str($ann['link'] ?? '', 255);
            if ($link !== '') {
                if (preg_match('#^https?://|^//#i', $link) || strpos($link, '/') !== 0 || preg_match('/\s/u', $link)) {
                    throw new \InvalidArgumentException('公告跳转链接仅支持站内路径（以 / 开头，不允许外部链接）');
                }
            }
            $published = 0;
            try {
                $published = (int)Db::name('meishida_notice_publish')->count();
            } catch (\Throwable $e) {
            }
            return [
                'view' => 'notice',
                'announcement' => [
                    'title' => $title,
                    'content' => $content,
                    'type' => $type,
                    'type_label' => $type === 'activity' ? '活动通知' : '系统公告',
                    'audience' => $audience,
                    'audience_label' => $audience === 'uid' ? '指定用户' : '全部用户',
                    'link' => $link,
                ],
                'stats' => ['published_count' => $published],
            ];
        }

        // 原生「消息配置」：只读 eb_system_notice_config（不读/不传 key、模板 ID）
        $typeFilter = null;
        if (isset($ctx['type']) && $ctx['type'] !== '' && in_array((string)$ctx['type'], ['0', '1'], true)) {
            $typeFilter = (int)$ctx['type'];
        }
        $rows = [];
        $available = true;
        try {
            $q = Db::name('system_notice_config')->field('notice_config_id,notice_title,notice_info,notice_sys,notice_wechat,notice_routine,notice_sms,wechat_tempid,routine_tempid,sms_tempid,sms_ali_tempid,type');
            if ($typeFilter !== null) $q->where('type', $typeFilter);
            $raw = $q->order('type asc, notice_config_id asc')->limit(60)->select()->toArray();
        } catch (\Throwable $e) {
            $available = false;
            $raw = [];
            // 兜底：允许 FE 传当前页摘要（同样只保留中文标题/说明/渠道状态）
            if (is_array($ctx['notice_types'] ?? null)) {
                foreach ($ctx['notice_types'] as $r) {
                    if (!is_array($r)) continue;
                    $raw[] = [
                        'notice_title' => $r['title'] ?? $r['notice_title'] ?? '',
                        'notice_info' => $r['scene'] ?? $r['notice_info'] ?? '',
                        'notice_sys' => $r['sys'] ?? -1,
                        'notice_wechat' => $r['wechat'] ?? -1,
                        'notice_routine' => $r['routine'] ?? -1,
                        'notice_sms' => $r['sms'] ?? -1,
                        'wechat_tempid' => !empty($r['template_wechat']) ? '1' : '',
                        'routine_tempid' => !empty($r['template_routine']) ? '1' : '',
                        'sms_tempid' => !empty($r['template_sms']) ? '1' : '',
                        'sms_ali_tempid' => '',
                        'type' => (int)($r['type'] ?? 0),
                    ];
                    if (count($raw) >= 40) break;
                }
                $available = count($raw) > 0;
            }
        }

        $analysis = [
            'total' => 0, 'member' => 0, 'shop' => 0,
            'channels' => [
                'sys' => ['on' => 0, 'off' => 0, 'unset' => 0],
                'wechat' => ['on' => 0, 'off' => 0, 'unset' => 0],
                'routine' => ['on' => 0, 'off' => 0, 'unset' => 0],
                'sms' => ['on' => 0, 'off' => 0, 'unset' => 0],
            ],
            'template_missing' => ['wechat' => 0, 'routine' => 0, 'sms' => 0],
            'all_off' => 0, 'any_on' => 0,
            'issues' => [],
        ];
        $outRows = [];
        $missWechat = []; $missRoutine = []; $missSms = [];
        $allOffTitles = [];
        $smsOnTitles = [];
        foreach ($raw as $r) {
            $title = self::str($r['notice_title'] ?? '', 20);
            $scene = self::str($r['notice_info'] ?? '', 50);
            $type = (int)($r['type'] ?? 0);
            $ch = [
                'sys' => (int)($r['notice_sys'] ?? -1),
                'wechat' => (int)($r['notice_wechat'] ?? -1),
                'routine' => (int)($r['notice_routine'] ?? -1),
                'sms' => (int)($r['notice_sms'] ?? -1),
            ];
            $ready = [
                'wechat' => trim((string)($r['wechat_tempid'] ?? '')) !== '',
                'routine' => trim((string)($r['routine_tempid'] ?? '')) !== '',
                'sms' => trim((string)($r['sms_tempid'] ?? '')) !== '' || trim((string)($r['sms_ali_tempid'] ?? '')) !== '',
            ];
            $analysis['total']++;
            if ($type === 1) $analysis['shop']++; else $analysis['member']++;
            foreach (['sys', 'wechat', 'routine', 'sms'] as $c) {
                if ($ch[$c] === 1) $analysis['channels'][$c]['on']++;
                elseif ($ch[$c] === 0) $analysis['channels'][$c]['off']++;
                else $analysis['channels'][$c]['unset']++;
            }
            foreach (['wechat', 'routine', 'sms'] as $c) {
                if ($ch[$c] === 1 && !$ready[$c]) {
                    $analysis['template_missing'][$c]++;
                    if ($c === 'wechat') $missWechat[] = $title;
                    elseif ($c === 'routine') $missRoutine[] = $title;
                    else $missSms[] = $title;
                }
            }
            $onCount = (int)($ch['sys'] === 1) + (int)($ch['wechat'] === 1) + (int)($ch['routine'] === 1) + (int)($ch['sms'] === 1);
            if ($onCount === 0) {
                $analysis['all_off']++;
                if (count($allOffTitles) < 5) $allOffTitles[] = $title;
            } else {
                $analysis['any_on']++;
            }
            if ($ch['sms'] === 1 && count($smsOnTitles) < 5) $smsOnTitles[] = $title;
            if (count($outRows) < 30) {
                $outRows[] = [
                    'ref' => 'N' . (count($outRows) + 1),
                    'title' => $title,
                    'scene' => $scene,
                    'type_label' => $type === 1 ? '通知店铺' : '通知会员',
                    'channels' => [
                        '站内消息' => self::noticeChannelLabel($ch['sys']),
                        '公众号模板消息' => self::noticeChannelLabel($ch['wechat']),
                        '小程序订阅消息' => self::noticeChannelLabel($ch['routine']),
                        '短信' => self::noticeChannelLabel($ch['sms']),
                    ],
                    'wechat_template_ready' => $ch['wechat'] === 1 ? $ready['wechat'] : null,
                    'routine_template_ready' => $ch['routine'] === 1 ? $ready['routine'] : null,
                    'sms_template_ready' => $ch['sms'] === 1 ? $ready['sms'] : null,
                ];
            }
        }

        $issues = [];
        if ($analysis['total'] === 0) {
            $issues[] = ['title' => '未读取到通知配置', 'detail' => '消息配置表为空或读取失败，请刷新页面后重试。', 'level' => 'medium'];
        }
        if ($analysis['template_missing']['wechat'] > 0) {
            $issues[] = ['title' => '公众号模板未配置', 'detail' => $analysis['template_missing']['wechat'] . ' 项已开启公众号模板消息但未配置模板 ID（如：' . implode('、', array_slice($missWechat, 0, 3)) . '），可能发送失败。', 'level' => 'high'];
        }
        if ($analysis['template_missing']['routine'] > 0) {
            $issues[] = ['title' => '小程序订阅模板未配置', 'detail' => $analysis['template_missing']['routine'] . ' 项已开启小程序订阅消息但未配置模板 ID（如：' . implode('、', array_slice($missRoutine, 0, 3)) . '），可能发送失败。', 'level' => 'high'];
        }
        if ($analysis['template_missing']['sms'] > 0) {
            $issues[] = ['title' => '短信模板未配置', 'detail' => $analysis['template_missing']['sms'] . ' 项已开启短信但未配置模板 ID（如：' . implode('、', array_slice($missSms, 0, 3)) . '），可能发送失败。', 'level' => 'high'];
        }
        if ($analysis['channels']['sms']['on'] > 0) {
            $issues[] = ['title' => '短信按条计费', 'detail' => '当前有 ' . $analysis['channels']['sms']['on'] . ' 项开启短信（' . implode('、', array_slice($smsOnTitles, 0, 3)) . '），短信按条计费，请确认预算与必要性。', 'level' => 'medium'];
        }
        if ($analysis['all_off'] > 0) {
            $issues[] = ['title' => '部分通知未启用任何渠道', 'detail' => '有 ' . $analysis['all_off'] . ' 项通知所有渠道均为关闭/未配置（如：' . implode('、', $allOffTitles) . '），对应场景不会触达用户。', 'level' => 'low'];
        }
        $analysis['issues'] = $issues;

        return [
            'view' => 'notification',
            'available' => $available,
            'filter_type' => $typeFilter,
            'rows' => $outRows,
            'analysis' => $analysis,
        ];
    }

    // ================================================================ 确定性风险（compose 必带；不因模型遗漏而丢失）

    public static function deterministicRisks(string $task, array $facts): array
    {
        switch ($task) {
            case 'admin.config':
                return self::configRisks($facts);
            case 'admin.owner':
                $out = [];
                foreach ((array)($facts['rules'] ?? []) as $r) {
                    $st = (string)($r['status'] ?? '');
                    if ($st !== 'fail' && $st !== 'warn') continue;
                    $out[] = [
                        'title' => mb_substr((string)($r['label'] ?? '规则提示'), 0, 20),
                        'detail' => mb_substr((string)($r['message'] ?? ''), 0, 120),
                        'level' => $st === 'fail' ? 'high' : 'medium',
                    ];
                }
                return $out;
            case 'admin.form':
                return self::formRisks($facts);
            case 'admin.notify':
                return self::notifyRisks($facts, $facts['view'] ?? '');
        }
        return [];
    }

    private static function formRisks(array $facts): array
    {
        $out = [];
        $form = (array)($facts['form'] ?? []);
        $missing = [];
        if (($form['store_name'] ?? '') === '') $missing[] = '商品名称';
        if ((int)($form['images']['main'] ?? 0) < 1) $missing[] = '主图（至少 1 张）';
        if (($form['cate']['code'] ?? '') === '') $missing[] = '商品分类';
        foreach ((array)($form['compliance'] ?? []) as $c) {
            if (!empty($c['required']) && empty($c['filled'])) $missing[] = (string)$c['label'];
            if (($c['key'] ?? '') === 'is_import' && !empty($c['filled']) && ($c['value'] ?? '') === '是') {
                // 进口商品：进口单证条件必填
                foreach ((array)($form['compliance'] ?? []) as $c2) {
                    if (($c2['key'] ?? '') === 'import_docs' && empty($c2['filled'])) $missing[] = '进口单证（进口商品必填）';
                }
            }
        }
        if ($missing) {
            $out[] = ['title' => '缺项/合规未完成', 'detail' => '待补：' . implode('、', array_slice(array_values(array_unique($missing)), 0, 8)) . '。', 'level' => 'high'];
        }
        $price = is_array($facts['price'] ?? null) ? $facts['price'] : null;
        if ($price) {
            if (!empty($price['below_cost'])) {
                $names = [];
                foreach ((array)($price['below_cost_items'] ?? []) as $b) $names[] = (string)($b['label'] ?? '');
                $out[] = ['title' => '档位价低于成本', 'detail' => '有 ' . (int)($price['below_cost_count'] ?? 0) . ' 项低于成本（' . implode('、', array_slice($names, 0, 4)) . '）；低于成本需逐项确认原因，不会自动通过。', 'level' => 'high'];
            }
            if (!empty($price['near_cost'])) {
                $out[] = ['title' => '价格贴近成本', 'detail' => '部分档位毛利低于 ' . (int)($price['near_cost_pct'] ?? 5) . '%，建议复核成本与目标毛利。', 'level' => 'medium'];
            } elseif (!empty($price['thin_margin'])) {
                $out[] = ['title' => '毛利偏薄', 'detail' => '最低项毛利偏薄，建议复核成本与目标毛利后再提交。', 'level' => 'medium'];
            }
        }
        $errors = (array)($facts['errors'] ?? []);
        if ($errors) {
            $msgs = [];
            foreach (array_slice($errors, 0, 3) as $e) $msgs[] = (string)($e['message'] ?? '');
            $out[] = ['title' => '提交校验未通过', 'detail' => '共 ' . count($errors) . ' 项校验问题：' . implode('；', $msgs) . '。', 'level' => 'high'];
        }
        return $out;
    }

    private static function notifyRisks(array $facts, string $view): array
    {
        if ($view === 'notification') {
            return (array)($facts['analysis']['issues'] ?? []);
        }
        $out = [];
        $a = (array)($facts['announcement'] ?? []);
        $title = (string)($a['title'] ?? '');
        $content = (string)($a['content'] ?? '');
        if ($title === '') $out[] = ['title' => '公告标题未填', 'detail' => '发布前需填写标题（≤100 字）。', 'level' => 'medium'];
        if ($content === '') $out[] = ['title' => '公告正文未填', 'detail' => '发布前需填写正文（≤500 字），说明时间、范围与操作指引。', 'level' => 'medium'];
        if (mb_strlen($content) > 500) $out[] = ['title' => '正文超长', 'detail' => '公告正文最多 500 字，当前 ' . mb_strlen($content) . ' 字。', 'level' => 'high'];
        if (mb_strlen($title) > 100) $out[] = ['title' => '标题超长', 'detail' => '公告标题最多 100 字，当前 ' . mb_strlen($title) . ' 字。', 'level' => 'high'];
        if (($a['audience'] ?? 'all') === 'uid') {
            $out[] = ['title' => '指定用户发送需填 UID', 'detail' => '发送范围=指定用户时需填写目标 UID，发布前请核对对象；AI 不代填 UID。', 'level' => 'medium'];
        }
        return $out;
    }

    // ================================================================ 规则模板降级（degrade）

    /**
     * 规则模板降级：返回与模型输出同构的 data（summary/items/risks/draft），交给 Handler::compose 统一收口。
     * @throws \Throwable 不应抛出；调用方（Handler::degrade）另有兜底。
     */
    public static function fallbackData(string $task, array $facts, string $mode = 'suggest'): array
    {
        switch ($task) {
            case 'admin.config':
                return self::fallbackConfig($facts);
            case 'admin.owner':
                return self::fallbackOwner($facts, $mode);
            case 'admin.form':
                return self::fallbackForm($facts);
            case 'admin.notify':
                return self::fallbackNotify($facts, $mode);
        }
        return ['summary' => 'AI 暂不可用，已展示规则提示。', 'items' => [], 'risks' => [], 'draft' => null];
    }

    private static function configTypeLabel(string $type): string
    {
        $map = ['switch' => '开关', 'number' => '数值', 'percent' => '百分比', 'text' => '文本', 'json' => '结构化内容', 'enum' => '选项'];
        return $map[$type] ?? '参数';
    }

    private static function fallbackConfig(array $facts): array
    {
        $items = (array)($facts['items'] ?? []);
        $out = [];
        $risks = self::configRisks($facts);
        if ($items) {
            foreach (array_slice($items, 0, 10) as $it) {
                $label = (string)$it['label'];
                $type = (string)$it['type'];
                $value = (string)$it['value'];
                $unit = (string)$it['unit'];
                $range = (string)$it['range'];
                $default = (string)$it['default'];
                $detail = '当前值：' . ($value !== '' ? $value . $unit : '未填写') . '；类型：' . self::configTypeLabel($type);
                if ($default !== '') $detail .= '；默认：' . $default . $unit;
                if ($range !== '') $detail .= '；范围：' . $range;
                if (!empty($it['impact'])) $detail .= '；影响：' . (string)$it['impact'];
                $detail .= '。';
                $sugg = '';
                if ($type === 'switch') {
                    $sugg = $value === '1' ? '当前已开启；如不确定影响，建议保持开启并核对影响说明。' : '当前已关闭；如不确定影响，建议保持关闭，确认影响后再开启。';
                } elseif (in_array($type, ['number', 'percent'], true) && $value !== '' && is_numeric($value)) {
                    $nums = self::parseRange($range);
                    $outOfRange = false;
                    if ($nums !== null) {
                        $v = (float)$value;
                        if (($nums[0] !== null && $v < $nums[0] - 0.000001) || ($nums[1] !== null && $v > $nums[1] + 0.000001)) $outOfRange = true;
                    }
                    if ($outOfRange) $sugg = '当前值超出允许范围（' . $range . '），建议改回范围内或默认值' . ($default !== '' ? '（' . $default . '）' : '') . '。';
                    elseif ($default !== '' && $value !== $default) $sugg = '当前值与默认值（' . $default . '）不同，如无特殊需要可保持或恢复默认；调整前请确认影响。';
                    else $sugg = '建议保持当前值' . ($value !== '' ? '（' . $value . $unit . '）' : '') . '；如需调整请确认范围与影响。';
                } else {
                    $sugg = '请确认内容符合业务口径；不确定时保持当前值' . ($default !== '' ? '或使用默认值（' . $default . '）' : '') . '。';
                }
                $out[] = ['label' => $label, 'title' => $label, 'detail' => $detail, 'suggestion' => $sugg, 'confidence' => null];
                if (count($out) >= 10) break;
            }
            $summary = '规则提示：已分析 ' . count($items) . ' 项参数' . (count($risks) ? '，发现 ' . count($risks) . ' 项需注意' : '，未发现明显风险') . '（AI 暂不可用，以下为规则提示）。';
        } elseif (!empty($facts['groups'])) {
            foreach (array_slice((array)$facts['groups'], 0, 10) as $g) {
                $samples = implode('、', (array)($g['sample_labels'] ?? []));
                $out[] = [
                    'title' => (string)$g['label'],
                    'detail' => '该分组共 ' . (int)$g['count'] . ' 项' . ($samples !== '' ? '，例如：' . $samples : '') . '。',
                    'suggestion' => '展开该分组或选中具体参数后再让 AI 解释，可给出逐项说明与建议。',
                    'confidence' => null,
                ];
            }
            $summary = '规则提示：本页共 ' . count((array)$facts['groups']) . ' 个分组；请选择分组或参数项后查看逐项解释（AI 暂不可用，以下为规则提示）。';
        } else {
            $out[] = ['title' => '暂无可解释的参数', 'detail' => '未读取到当前参数项，请刷新页面或选中分组后重试。', 'suggestion' => '可稍后重试，或按页面提示人工核对。', 'confidence' => null];
            $summary = 'AI 暂不可用，未读取到参数项，请稍后重试或人工核对。';
        }
        return ['summary' => $summary, 'items' => $out, 'risks' => $risks, 'draft' => null];
    }

    private static function fallbackOwner(array $facts, string $mode): array
    {
        $rules = (array)($facts['rules'] ?? []);
        $items = [];
        foreach (array_slice($rules, 0, 8) as $r) {
            $st = (string)($r['status'] ?? 'pass');
            $sugg = null;
            if ($st === 'fail') $sugg = '请先修正该项后再保存；AI 不会自动修改归属/绑定。';
            elseif ($st === 'warn') $sugg = '请人工确认风险后再保存；必要时先处理关联绑定/归属。';
            $items[] = [
                'title' => (string)($r['label'] ?? '规则校验'),
                'detail' => (string)($r['message'] ?? ''),
                'suggestion' => $sugg,
                'confidence' => null,
            ];
        }
        $candidates = (array)($facts['candidates'] ?? []);
        foreach (array_slice($candidates, 0, 6) as $c) {
            $reasons = implode('；', (array)($c['reasons'] ?? []));
            $items[] = [
                'title' => '候选 ' . (string)($c['ref'] ?? '') . '：' . (string)($c['name_masked'] ?? ''),
                'detail' => (string)($c['role_label'] ?? '') . '，' . (!empty($c['qualified']) ? '资质满足' : '资质不满足')
                    . ($reasons !== '' ? '；' . $reasons : '')
                    . (!empty($c['region']) ? '；区域：' . (string)$c['region'] : '')
                    . '；已归属 ' . (int)($c['owned_merchant_count'] ?? 0) . ' 家商户。',
                'suggestion' => !empty($c['qualified']) ? '可对比其已归属商户数量与区域后人工选择；AI 不代选 ID。' : '资质不满足，不建议选择。',
                'confidence' => null,
            ];
        }
        $impact = (array)($facts['impact'] ?? []);
        if ($impact) {
            $detail = '近 30 天已支付订单 ' . (int)($impact['orders_30d'] ?? 0) . ' 单、金额约 ¥' . number_format((float)($impact['gmv_30d'] ?? 0), 2, '.', '') . '。';
            if (isset($impact['active_bindings'])) $detail .= ' 当前生效角色绑定 ' . (int)$impact['active_bindings'] . ' 条。';
            if (isset($impact['same_role_on_merchant'])) $detail .= ' 同角色同商户绑定 ' . (int)$impact['same_role_on_merchant'] . ' 条；全平台绑定 ' . (int)($impact['platform_bindings'] ?? 0) . ' 条。';
            if (!empty($impact['merchant_owner_label'])) $detail .= ' 商户当前归属：' . (string)$impact['merchant_owner_label'] . '。';
            $items[] = [
                'title' => '影响概览',
                'detail' => $detail,
                'suggestion' => '变更归属/绑定后，新订单按新规则解析；历史已结算以结算单为准（只读统计，不写入任何业务数据）。',
                'confidence' => null,
            ];
        }
        $risks = self::deterministicRisks('admin.owner', $facts);
        $draft = null;
        if ($mode === 'draft' && ($facts['scene'] ?? '') === 'merchant_owner') {
            $current = (array)($facts['current'] ?? []);
            $target = (array)($facts['target'] ?? []);
            $merchant = (array)($facts['merchant'] ?? []);
            if (!empty($target['selected']) && !empty($target['differs_from_current'])) {
                $given = trim((string)($facts['transfer_reason'] ?? ''));
                $reason = $given !== '' ? $given : ('因【请填写调整原因】，将商户「' . (string)($merchant['name'] ?? '') . '」的归属由「'
                    . (!empty($current['exists']) ? ((string)($current['owner_type_label'] ?? '') . ' ' . (string)($current['owner_name_masked'] ?? '')) : '无归属')
                    . '」调整为「' . (string)($target['owner_type_label'] ?? '') . ' ' . (string)($target['owner_name_masked'] ?? '') . '」。');
                $reason = mb_substr($reason, 0, 200);
                $draft = ['transfer_reason' => $reason];
            }
        }
        $fail = 0; $warn = 0; $pass = 0;
        foreach ($rules as $r) {
            if (($r['status'] ?? '') === 'fail') $fail++;
            elseif (($r['status'] ?? '') === 'warn') $warn++;
            else $pass++;
        }
        $sceneLabel = ($facts['scene'] ?? '') === 'role_binding' ? '角色绑定' : '商户归属';
        $summary = '规则提示（' . $sceneLabel . '）：通过 ' . $pass . ' 项、需确认 ' . $warn . ' 项、不通过 ' . $fail . ' 项'
            . ($fail > 0 ? '；存在不通过项，请先修正后再保存' : ($warn > 0 ? '；请确认风险后再保存' : '；未发现阻断项，保存前请人工核对'))
            . '（AI 暂不可用，以下为规则提示）。';
        return ['summary' => $summary, 'items' => $items, 'risks' => $risks, 'draft' => $draft];
    }

    private static function fallbackForm(array $facts): array
    {
        $form = (array)($facts['form'] ?? []);
        $items = [];
        $risks = self::formRisks($facts);

        $name = (string)($form['store_name'] ?? '');
        if ($name === '') {
            $items[] = [
                'title' => '商品名称',
                'detail' => '商品名称未填写（必填，≤60 字）。',
                'suggestion' => '建议用「品名+规格+产地/卖点」结构，如：巴沙鱼柳 700-900g/片 越南进口（示例，请按实际商品填写）。',
                'confidence' => null,
            ];
        }
        if ((string)($form['store_info'] ?? '') === '') {
            $items[] = ['title' => '卖点/简介', 'detail' => '卖点/简介未填写（≤120 字）。', 'suggestion' => '用 1 句话写清口感/出成率/适用场景/规格等真实卖点，不夸大、不编造。', 'confidence' => null];
        }
        if ((string)($form['keyword'] ?? '') === '') {
            $items[] = ['title' => '关键词', 'detail' => '关键词未填写（≤60 字）。', 'suggestion' => '补充 2–4 个与商品真实属性相关的搜索词（品名/规格/做法/场景），用空格或逗号分隔。', 'confidence' => null];
        }
        if ((string)($form['cate']['code'] ?? '') === '') {
            $items[] = ['title' => '商品分类', 'detail' => 'v3 二级分类未选择；分类会影响属性模板与审核。', 'suggestion' => '请从分类候选中人工选择最贴近的二级分类；不确定时先核对类目说明。', 'confidence' => null];
        }
        if ((int)($form['images']['main'] ?? 0) < 1) {
            $items[] = ['title' => '主图', 'detail' => '主图 0 张；草稿也需至少 1 张。', 'suggestion' => '上传清晰包装图/实物图（1–3 张），主图与商品名、规格需一致。', 'confidence' => null];
        }
        foreach ((array)($form['compliance'] ?? []) as $c) {
            if (!empty($c['required']) && empty($c['filled'])) {
                $items[] = [
                    'title' => (string)$c['label'],
                    'detail' => '合规项「' . (string)$c['label'] . '」未填写（提交审核必填）。',
            'suggestion' => '按包装标签/证照如实填写，例如净含量、保质期、产地、生产商、贮存条件；生产许可证号（SC）、执行标准与包装图为选填（包装图建议上传，审核可能要求补图）；不得编造。',
                    'confidence' => null,
                ];
            }
        }
        foreach (array_slice((array)($form['cate']['candidates'] ?? []), 0, 3) as $cc) {
            if ((string)($form['cate']['code'] ?? '') === '') {
                $items[] = ['title' => '分类候选：' . (string)$cc['label'], 'detail' => '若商品属于该分类，可在表单中选择对应分类。', 'suggestion' => 'AI 不代选分类；请核对后人工选择。', 'confidence' => null];
                break;
            }
        }
        $price = is_array($facts['price'] ?? null) ? $facts['price'] : null;
        if ($price) {
            $tierLines = [];
            foreach ((array)($price['tiers'] ?? []) as $t) $tierLines[] = (string)$t['customer_label'] . ' ¥' . number_format((float)$t['price'], 2, '.', '');
            $detail = '已填成本 ¥' . number_format((float)($price['cost'] ?? 0), 2, '.', '') . '，目标毛利 ' . (float)($price['target_margin_pct'] ?? 20) . '%';
            if ($tierLines) $detail .= '；档位价：' . implode('、', array_slice($tierLines, 0, 4));
            if (($price['min_margin_pct'] ?? null) !== null) $detail .= '；当前最低毛利约 ' . (float)$price['min_margin_pct'] . '%、最高约 ' . (float)($price['max_margin_pct'] ?? 0) . '%';
            $detail .= '。';
            $sugg = '目标毛利默认 20%（可调区间 ' . (int)($price['margin_slider_pct'][0] ?? 10) . '%–' . (int)($price['margin_slider_pct'][1] ?? 40) . '%）；低于 ' . (int)($price['near_cost_pct'] ?? 5) . '% 视为贴近成本，低于成本需逐项确认原因。请结合库存/竞品/平台规则人工确认，AI 不代改价。';
            $items[] = ['title' => '四类档位价与毛利', 'detail' => $detail, 'suggestion' => $sugg, 'confidence' => null];
            if (!empty($price['reference']['available'])) {
                $items[] = [
                    'title' => '同品类参考（非承诺）',
                    'detail' => '站内同品类参考中位 ¥' . number_format((float)$price['reference']['p50'], 2, '.', '') . '（样本 ' . (int)$price['reference']['sample'] . '，仅为挂价参考）。',
                    'suggestion' => '参考为平台同品类整件挂价，非成交承诺；请结合成本与目标毛利人工判断。',
                    'confidence' => null,
                ];
            }
        }
        foreach (array_slice((array)($facts['errors'] ?? []), 0, 5) as $e) {
            $items[] = [
                'title' => ($e['label'] ?? '') !== '' ? (string)$e['label'] : '校验问题',
                'detail' => (string)$e['message'],
                'suggestion' => '按提示修正对应字段后重新检查；不确定时对照字段说明或联系平台管理员。',
                'confidence' => null,
            ];
        }
        if (!$items) {
            $items[] = ['title' => '表单检查', 'detail' => '当前表单未发现明显缺项或风险（规则检查范围：必填/合规/图片/档位价毛利）。', 'suggestion' => '提交前请人工核对标题/卖点/规格/资质与图片一致性；AI 不自动提交。', 'confidence' => null];
        }
        $missingRisks = count(array_filter($risks, function ($r) { return ($r['title'] ?? '') === '缺项/合规未完成'; }));
        $summary = '规则提示（商品表单）：已检查 ' . count($items) . ' 项' . (count($risks) ? '，发现 ' . count($risks) . ' 项需注意' : '，未发现明显风险') . '（AI 暂不可用，以下为规则提示）。';
        return ['summary' => $summary, 'items' => array_slice($items, 0, 12), 'risks' => $risks, 'draft' => null];
    }

    private static function fallbackNotify(array $facts, string $mode): array
    {
        if (($facts['view'] ?? '') === 'notification') {
            $a = (array)($facts['analysis'] ?? []);
            $items = [];
            $ch = (array)($a['channels'] ?? []);
            if ($a) {
                $items[] = [
                    'title' => '渠道总览',
                    'detail' => '共 ' . (int)($a['total'] ?? 0) . ' 项通知配置（通知会员 ' . (int)($a['member'] ?? 0) . ' 项、通知店铺 ' . (int)($a['shop'] ?? 0) . ' 项）；'
                        . '站内消息开启 ' . (int)($ch['sys']['on'] ?? 0) . ' 项、公众号模板开启 ' . (int)($ch['wechat']['on'] ?? 0) . ' 项、小程序订阅开启 ' . (int)($ch['routine']['on'] ?? 0) . ' 项、短信开启 ' . (int)($ch['sms']['on'] ?? 0) . ' 项。',
                    'suggestion' => '公众号模板/小程序订阅/短信需先配置模板 ID 再开启；未配置模板的渠道建议保持关闭，避免发送失败。',
                    'confidence' => null,
                ];
                foreach (array_slice((array)($a['issues'] ?? []), 0, 8) as $iss) {
                    $items[] = [
                        'title' => (string)($iss['title'] ?? '问题'),
                        'detail' => (string)($iss['detail'] ?? ''),
                        'suggestion' => '请到消息配置中核对对应通知的渠道开关与模板 ID，确认后再保存；AI 不自动改配置。',
                        'confidence' => null,
                    ];
                }
            }
            if (!$items) {
                $items[] = ['title' => '通知配置', 'detail' => '未读取到通知配置，请刷新页面后重试。', 'suggestion' => '可人工核对渠道开关与模板 ID。', 'confidence' => null];
            }
            $risks = (array)($a['issues'] ?? []);
            $summary = '规则提示（通知配置）：共 ' . (int)($a['total'] ?? 0) . ' 项，发现 ' . count($risks) . ' 个待处理项（AI 暂不可用，以下为规则提示）。';
            return ['summary' => $summary, 'items' => $items, 'risks' => $risks, 'draft' => null];
        }

        // 公告页
        $a = (array)($facts['announcement'] ?? []);
        $items = [];
        $risks = self::notifyRisks($facts, 'notice');
        $title = (string)($a['title'] ?? '');
        $content = (string)($a['content'] ?? '');
        if ($title === '') $items[] = ['field' => 'title', 'title' => '公告标题', 'detail' => '标题未填写（≤100 字）。', 'suggestion' => '用「对象+事项」写清主题，如「元旦假期发货安排」；避免夸张与绝对化用语。', 'confidence' => null];
        if ($content === '') $items[] = ['field' => 'content', 'title' => '公告正文', 'detail' => '正文未填写（≤500 字）。', 'suggestion' => '建议包含：生效时间、影响范围、用户需要做什么、疑问入口（平台客服）；不要写手机号/微信号/外部链接。', 'confidence' => null];
        if (mb_strlen($content) > 500) $items[] = ['field' => 'content', 'title' => '正文超长', 'detail' => '当前 ' . mb_strlen($content) . ' 字，超过 500 字上限。', 'suggestion' => '删减为 3–5 句要点，或拆分为多条公告。', 'confidence' => null];
        if ($title !== '' && $content !== '') {
            $items[] = ['field' => 'general', 'title' => '发布前检查', 'detail' => '已填写标题（' . mb_strlen($title) . ' 字）与正文（' . mb_strlen($content) . ' 字），类型：' . (string)($a['type_label'] ?? '') . '，范围：' . (string)($a['audience_label'] ?? '') . '。', 'suggestion' => '发布前请人工核对时间/范围/链接；AI 只起草，不自动发送。', 'confidence' => null];
        }
        $draft = null;
        if ($mode === 'draft') {
            $topic = self::str($facts['question'] ?? '', 40);
            $dTitle = $title !== '' ? $title : ('【通知】' . ($topic !== '' ? $topic : '请填写标题'));
            $dContent = $content !== ''
                ? $content
                : ('各位用户：\n关于' . ($topic !== '' ? $topic : '近期安排') . '，请留意平台后续通知。\n（请补充具体时间、范围与操作指引；如有疑问请通过平台客服入口咨询。）\n每食达平台');
            $dTitle = mb_substr($dTitle, 0, 100);
            $dContent = mb_substr($dContent, 0, 500);
            $draft = ['title' => $dTitle, 'content' => $dContent, 'link' => (string)($a['link'] ?? '')];
        }
        $summary = '规则提示（公告草稿）：' . ($title === '' || $content === '' ? '标题或正文尚未填写完整，请补充后再发布' : '标题/正文已填写，请人工核对后发布') . '（AI 暂不可用，以下为规则提示）。';
        return ['summary' => $summary, 'items' => $items, 'risks' => $risks, 'draft' => $draft];
    }
}
