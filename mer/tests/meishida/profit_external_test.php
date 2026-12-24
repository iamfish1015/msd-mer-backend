<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润「对外合作线」· 纯规则单测（不连数据库，php CLI 直接跑）
// |
// | 文件：tests/meishida/profit_external_test.php
// | 跑法：php _repo/backend/tests/meishida/profit_external_test.php
// | 覆盖：
// |   ① 两条线判定优先级（老板三步：绑定→联盟 / 无绑定+推广→对外合作 / 都没有→散客）
// |   ② 六种降级路径（开关关 / 没签合作 / 待审核 / 已停用 / 已过期 / 比例超区间 / 串店）
// |   ③ 对外合作分账（平台X/商户Y/职人Z，整数分、floor、尾差归商户、严格闭合）
// |   ④ 比例区间校验（职人5–30 / 平台10–20 / 商户留存≥20）
// | 说明：被测类是纯函数（无 Db），所以这份单测可在任何机器上真跑，不是"写给人看"的。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

require_once __DIR__ . '/../../app/common/repositories/meishida/ProfitExternalRules.php';

$pass = 0;
$fail = 0;
$rows = [];

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $rows;
    if ($cond) {
        $pass++;
        $rows[] = ['PASS', $name, $detail];
        echo "PASS  {$name}" . ($detail !== '' ? "  — {$detail}" : '') . PHP_EOL;
    } else {
        $fail++;
        $rows[] = ['FAIL', $name, $detail];
        echo "FAIL  {$name}" . ($detail !== '' ? "  — {$detail}" : '') . PHP_EOL;
    }
}

function ctx(array $over = []): array
{
    $base = [
        'order_mer_id' => 40,
        'buyer_uid'    => 1000,
        'bind_state'   => 'none',
        'bind_mer_id'  => 0,
        'promoter_uid' => 0,
        'bind'         => null,
        'enabled'      => true,
        'now'          => '2026-12-21 22:45:00',
        'range'        => ProfitExternalRules::DEFAULT_RANGE,
    ];
    return array_merge($base, $over);
}

function bindRow(array $over = []): array
{
    return array_merge([
        'id'            => 77,
        'mer_id'        => 40,
        'staff_uid'     => 2001,
        'staff_type'    => 1,
        'bind_rate'     => 15.0,
        'platform_rate' => 15.0,
        'status'        => 1,
        'audit_status'  => 1,
        'start_at'      => null,
        'end_at'        => null,
    ], $over);
}

echo str_repeat('=', 78) . PHP_EOL;
echo "分润「对外合作线」纯规则单测 · " . ProfitExternalRules::class . PHP_EOL;
echo str_repeat('=', 78) . PHP_EOL;

// ---------------- ① 判定优先级 ----------------
echo PHP_EOL . '【① 两条线判定优先级（老板三步）】' . PHP_EOL;

$r = ProfitExternalRules::decide(ctx([
    'bind_state' => 'active', 'bind_mer_id' => 41, 'promoter_uid' => 2001, 'bind' => bindRow(),
]));
ok('优先级1：买家已绑定商户 → 品牌联盟线（即使有外部职人推广也不走对外合作）',
    $r['line_type'] === 1 && $r['line_scene'] === 'alliance' && $r['branch'] === 'alliance_bind',
    "line_type={$r['line_type']} scene={$r['line_scene']}");

$r = ProfitExternalRules::decide(ctx(['promoter_uid' => 2001, 'bind' => bindRow()]));
ok('优先级2：无绑定 + 有外部职人推广 + 合作生效 → 对外合作线',
    $r['line_type'] === 2 && $r['line_scene'] === 'external' && $r['external_bind_id'] === 77,
    "line_type={$r['line_type']} rates=" . json_encode($r['rates'], JSON_UNESCAPED_UNICODE));

ok('优先级2 比例：平台15/职人15/商户70',
    abs($r['rates']['platform'] - 15) < 0.001
    && abs($r['rates']['staff'] - 15) < 0.001
    && abs($r['rates']['merchant'] - 70) < 0.001,
    ProfitExternalRules::lineSummary($r['rates']));

$r = ProfitExternalRules::decide(ctx());
ok('优先级3：无绑定 + 无推广 → 散客单（品牌联盟线 natural）',
    $r['line_type'] === 1 && $r['line_scene'] === 'natural' && $r['branch'] === 'scatter',
    "line_type={$r['line_type']} scene={$r['line_scene']}");

ok('散客单比例就是老板原文 90/0/10',
    abs($r['rates']['platform'] - 90) < 0.001
    && abs($r['rates']['staff'] - 0) < 0.001
    && abs($r['rates']['merchant'] - 10) < 0.001,
    ProfitExternalRules::lineSummary($r['rates']));

// ---------------- ② 降级路径 ----------------
echo PHP_EOL . '【② 七种降级路径（不静默，全部带 degraded 码 → 落散客单）】' . PHP_EOL;

$cases = [
    ['开关关闭', ctx(['promoter_uid' => 2001, 'bind' => bindRow(), 'enabled' => false]), 'ext_disabled'],
    ['有推广但没签合作', ctx(['promoter_uid' => 2001, 'bind' => null]), 'ext_no_bind'],
    ['合作待平台审核', ctx(['promoter_uid' => 2001, 'bind' => bindRow(['audit_status' => 0])]), 'ext_audit_pending'],
    ['合作已停用', ctx(['promoter_uid' => 2001, 'bind' => bindRow(['status' => 0])]), 'ext_inactive'],
    ['合作已过期', ctx(['promoter_uid' => 2001, 'bind' => bindRow(['end_at' => '2026-12-01 00:00:00'])]), 'ext_expired'],
    ['合作还没开始', ctx(['promoter_uid' => 2001, 'bind' => bindRow(['start_at' => '2027-01-01 00:00:00'])]), 'ext_expired'],
    ['比例超区间(职人40%)', ctx(['promoter_uid' => 2001, 'bind' => bindRow(['bind_rate' => 40])]), 'ext_rate_out_of_range'],
    ['串店(绑定不属于成交商户)', ctx(['promoter_uid' => 2001, 'bind' => bindRow(['mer_id' => 99])]), 'ext_no_bind'],
];
foreach ($cases as $c) {
    $r = ProfitExternalRules::decide($c[1]);
    ok("降级 · {$c[0]}",
        $r['line_type'] === 1 && in_array($c[2], $r['degraded'], true),
        "line_type={$r['line_type']} degraded=" . implode(',', $r['degraded']));
}

$r = ProfitExternalRules::decide(ctx(['promoter_uid' => 2001, 'bind' => bindRow(['bind_rate' => 40])]));
ok('比例超区间属硬降级（needs_recheck=1，要人工核对）',
    $r['needs_recheck'] === 1 && in_array('ext_rate_out_of_range', $r['hard_degraded'], true),
    'hard=' . implode(',', $r['hard_degraded']));

// ---------------- ③ 分账 ----------------
echo PHP_EOL . '【③ 对外合作线分账（整数分 + floor + 尾差归商户 + 严格闭合）】' . PHP_EOL;

$s = ProfitExternalRules::splitCents(10000, 15, 70, 15);
ok('100.00 元 · 15/70/15 → 平台15.00 商户70.00 职人15.00',
    $s['platform_cents'] === 1500 && $s['merchant_cents'] === 7000 && $s['staff_cents'] === 1500 && $s['closed'],
    "p={$s['platform_cents']} m={$s['merchant_cents']} s={$s['staff_cents']} closed=" . var_export($s['closed'], true));

$s = ProfitExternalRules::splitCents(9999, 15, 70, 15);
ok('99.99 元 · 15/70/15 → 1499/7001/1499 且闭合（尾差 1 分归商户）',
    $s['platform_cents'] === 1499 && $s['staff_cents'] === 1499
    && $s['merchant_cents'] === 7001 && $s['closed'],
    "p={$s['platform_cents']} m={$s['merchant_cents']} s={$s['staff_cents']}");

$s = ProfitExternalRules::splitCents(1, 20, 60, 20);
ok('1 分钱也不丢：all floor=0，1 分全归商户',
    $s['platform_cents'] === 0 && $s['staff_cents'] === 0 && $s['merchant_cents'] === 1 && $s['closed'],
    "p={$s['platform_cents']} m={$s['merchant_cents']} s={$s['staff_cents']}");

$s = ProfitExternalRules::splitCents(-500, 15, 70, 15);
ok('负毛利（-5.00）→ 平台/职人不分润，亏损全由商户承接且闭合',
    $s['platform_cents'] === 0 && $s['staff_cents'] === 0 && $s['merchant_cents'] === -500 && $s['closed'],
    "m={$s['merchant_cents']}");

$allClosed = true;
$detail = '';
foreach ([[10000, 30, 50, 20], [12345, 5, 85, 10], [777, 20, 60, 20], [999999, 17.5, 62.5, 20]] as $t) {
    $x = ProfitExternalRules::splitCents($t[0], $t[1], $t[2], $t[3]);
    if (!$x['closed'] || $x['total_cents'] !== $t[0]) {
        $allClosed = false;
        $detail .= json_encode($t) . ' 不闭合; ';
    }
}
ok('四组随机组合全部闭合（Σ=毛利）', $allClosed, $detail ?: '4/4 closed');

// ---------------- ④ 区间校验 ----------------
echo PHP_EOL . '【④ 比例区间校验（职人5–30 / 平台10–20 / 商户留存≥20）】' . PHP_EOL;

$v = ProfitExternalRules::validateRates(15, 15, ProfitExternalRules::DEFAULT_RANGE);
ok('15/15 合法，自动算出商户留存 70%',
    $v['ok'] && abs($v['merchant_rate'] - 70) < 0.001,
    "merchant_rate={$v['merchant_rate']} warnings=" . implode('|', $v['warnings']));

$v = ProfitExternalRules::validateRates(4, 15, ProfitExternalRules::DEFAULT_RANGE);
ok('职人 4%（低于下限 5%）→ 拒绝，且给的是人话原因',
    !$v['ok'] && strpos(implode('', $v['errors']), '5%') !== false,
    implode('；', $v['errors']));

$v = ProfitExternalRules::validateRates(31, 15, ProfitExternalRules::DEFAULT_RANGE);
ok('职人 31%（高于上限 30%）→ 拒绝', !$v['ok'], implode('；', $v['errors']));

$v = ProfitExternalRules::validateRates(15, 9, ProfitExternalRules::DEFAULT_RANGE);
ok('平台 9%（低于下限 10%）→ 拒绝', !$v['ok'], implode('；', $v['errors']));

$v = ProfitExternalRules::validateRates(15, 21, ProfitExternalRules::DEFAULT_RANGE);
ok('平台 21%（高于上限 20%）→ 拒绝', !$v['ok'], implode('；', $v['errors']));

$v = ProfitExternalRules::validateRates(30, 20, ProfitExternalRules::DEFAULT_RANGE);
ok('区间极限 30/20 允许（商户留存 50%）', $v['ok'] && abs($v['merchant_rate'] - 50) < 0.001,
    "merchant_rate={$v['merchant_rate']}");

$v = ProfitExternalRules::validateRates(30, 60, ['staff_min' => 5, 'staff_max' => 30, 'plat_min' => 10, 'plat_max' => 80]);
ok('商户留存跌破 20% → 拒绝（30+60=90，商户只剩 10%）',
    !$v['ok'] && strpos(implode('', $v['errors']), '20%') !== false,
    implode('；', $v['errors']));

$v = ProfitExternalRules::validateRates('abc', 15, ProfitExternalRules::DEFAULT_RANGE);
ok('非数字比例 → 拒绝', !$v['ok'], implode('；', $v['errors']));

$n = ProfitExternalRules::normalizeRange(['staff_min' => 30, 'staff_max' => 5, 'plat_min' => -3, 'plat_max' => 999]);
ok('区间归一化：上下限颠倒会交换、越界会夹到 0–100',
    $n['staff_min'] == 5 && $n['staff_max'] == 30 && $n['plat_min'] == 0 && $n['plat_max'] == 100,
    json_encode($n));

// ---------------- ⑤ 展示口径 ----------------
echo PHP_EOL . '【⑤ 两条线对照表（前端/后台文案真源）】' . PHP_EOL;

$t = ProfitExternalRules::twoLineTable();
ok('对照表正好两条线，图标/色系/规则来源都不相同',
    count($t) === 2
    && $t[0]['icon'] !== $t[1]['icon']
    && $t[0]['color'] !== $t[1]['color']
    && $t[0]['who_rules'] !== $t[1]['who_rules'],
    $t[0]['icon'] . $t[0]['title'] . ' / ' . $t[1]['icon'] . $t[1]['title']);
ok('品牌联盟线是蓝 + 🤝；对外合作线是橙 + 🔗',
    $t[0]['color'] === 'blue' && $t[0]['icon'] === '🤝'
    && $t[1]['color'] === 'orange' && $t[1]['icon'] === '🔗',
    "{$t[0]['color']}/{$t[0]['icon']} vs {$t[1]['color']}/{$t[1]['icon']}");

// ---------------- 汇总 ----------------
echo PHP_EOL . str_repeat('=', 78) . PHP_EOL;
echo "结果：PASS {$pass} / FAIL {$fail} / 共 " . ($pass + $fail) . " 条" . PHP_EOL;
echo str_repeat('=', 78) . PHP_EOL;
exit($fail === 0 ? 0 : 1);
