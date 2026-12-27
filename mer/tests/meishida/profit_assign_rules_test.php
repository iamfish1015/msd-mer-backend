<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线 · 「分润规则」纯规则单测（不连数据库，php CLI 直接跑）
// |
// | 文件：tests/meishida/profit_assign_rules_test.php
// | 跑法：docker exec crmeb-mer sh -lc "php tests/meishida/profit_assign_rules_test.php"
// | 覆盖：
// |   ⓪ 常量口径（平台40 / 中间池50 / 商户10 / 联盟绑定50 / 联盟成交10 / 上限50）
// |   ① 自然单无设置：商户 10%，其余归平台
// |   ② 自然单 [50%]：中间池 50% 全部分出，平台 40%
// |   ③ 自然单 [30%,20%]：多角色分摊，平台 40%
// |   ④ 自然单 [30%]：未分完部分归平台（平台 60%）
// |   ⑤ 联盟内单 (5,1)：绑定商户 50% / 成交商户 10% / 平台 40%
// |   ⑥ 联盟内单自店 (5,5)：两行同 mer_id，仍各出一行
// |   ⑦ 小基数尾差：非平台段 floor，平台段吃尾差，严格闭合
// |   ⑧ 不变量循环：base 0..1000 × 三组比例，总和 === base 且每段 >= 0
// | 说明：被测类 ProfitAssignRules 是纯函数（无 Db、无框架调用），
// |       所以这份单测可在任何机器上真跑，不是"写给人看"的。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

require_once __DIR__ . '/../../app/common/repositories/meishida/ProfitAssignRules.php';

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

/**
 * 组装一条分润设置行（与 ProfitAssignRules::natural 的 $settings 入参一致）
 */
function setting(string $roleKey, int $uid, $ratio, string $name = ''): array
{
    return ['role_key' => $roleKey, 'uid' => $uid, 'ratio' => $ratio, 'name' => $name];
}

function brief(array $r): string
{
    $parts = [];
    foreach ($r['items'] as $it) {
        $parts[] = sprintf(
            '%s:%s=%d',
            $it['role_key'] ?? '?',
            isset($it['uid']) ? ('u' . $it['uid']) : ('m' . ($it['mer_id'] ?? '?')),
            $it['cents']
        );
    }
    return 'items=[' . implode(',', $parts) . '] merchant=' . ($r['merchant_cents'] ?? '-')
        . ' platform=' . $r['platform_cents'] . ' total=' . $r['total_cents'];
}

function near_eq($a, $b): bool
{
    return abs((float)$a - (float)$b) < 0.0001;
}

echo str_repeat('=', 78) . PHP_EOL;
echo '分润两线 · 「分润规则」纯规则单测 · ' . ProfitAssignRules::class . PHP_EOL;
echo str_repeat('=', 78) . PHP_EOL;

// ---------------- ⓪ 常量口径 ----------------
echo PHP_EOL . '【⓪ 常量口径（老板 2026-12-27 拍板，不得改）】' . PHP_EOL;

ok('常量：PLATFORM_RATE=40.0 / MID_POOL_RATE=50.0 / MERCHANT_RATE=10.0',
    ProfitAssignRules::PLATFORM_RATE === 40.0
    && ProfitAssignRules::MID_POOL_RATE === 50.0
    && ProfitAssignRules::MERCHANT_RATE === 10.0,
    ProfitAssignRules::PLATFORM_RATE . ' / ' . ProfitAssignRules::MID_POOL_RATE . ' / ' . ProfitAssignRules::MERCHANT_RATE);

ok('常量：ALLIANCE_BIND_RATE=50.0 / ALLIANCE_DEAL_RATE=10.0 / MAX_ASSIGN_RATE=50.0',
    ProfitAssignRules::ALLIANCE_BIND_RATE === 50.0
    && ProfitAssignRules::ALLIANCE_DEAL_RATE === 10.0
    && ProfitAssignRules::MAX_ASSIGN_RATE === 50.0,
    ProfitAssignRules::ALLIANCE_BIND_RATE . ' / ' . ProfitAssignRules::ALLIANCE_DEAL_RATE . ' / ' . ProfitAssignRules::MAX_ASSIGN_RATE);

// ---------------- 自然单 3000 分（30 元） ----------------
echo PHP_EOL . '【①–④ 自然单 natural(3000, …)：平台 40 / 中间池 50 / 商户 10】' . PHP_EOL;

// ① 无设置 → merchant 300, platform 2700, items 0 个
$r = ProfitAssignRules::natural(3000, []);
ok('① 无设置：items 0 个、total 3000', count($r['items']) === 0 && $r['total_cents'] === 3000, brief($r));
ok('① 无设置：merchant 300', $r['merchant_cents'] === 300, brief($r));
ok('① 无设置：platform 2700', $r['platform_cents'] === 2700, brief($r));

// ② [50%] → items[0].cents 1500, merchant 300, platform 1200
$r = ProfitAssignRules::natural(3000, [setting('factory', 11, 50.0, '工厂甲')]);
ok('② [50%]：items 1 个且 items[0].cents=1500', count($r['items']) === 1 && $r['items'][0]['cents'] === 1500, brief($r));
ok('② [50%]：item 字段完整（role_key/uid/name/ratio）',
    $r['items'][0]['role_key'] === 'factory'
    && $r['items'][0]['uid'] === 11
    && $r['items'][0]['name'] === '工厂甲'
    && $r['items'][0]['ratio'] === 50.0,
    json_encode($r['items'][0], JSON_UNESCAPED_UNICODE));
ok('② [50%]：merchant 300 / platform 1200 / total 3000',
    $r['merchant_cents'] === 300 && $r['platform_cents'] === 1200 && $r['total_cents'] === 3000,
    brief($r));

// ③ [30%,20%] → 900 + 600, merchant 300, platform 1200
$r = ProfitAssignRules::natural(3000, [setting('factory', 11, 30.0, '工厂甲'), setting('dealer', 12, 20.0, '经销商乙')]);
ok('③ [30%,20%]：items 2 个，900 + 600',
    count($r['items']) === 2
    && $r['items'][0]['cents'] === 900
    && $r['items'][1]['cents'] === 600
    && $r['items'][0]['role_key'] === 'factory' && $r['items'][0]['uid'] === 11
    && $r['items'][1]['role_key'] === 'dealer' && $r['items'][1]['uid'] === 12,
    brief($r));
ok('③ [30%,20%]：merchant 300 / platform 1200 / total 3000',
    $r['merchant_cents'] === 300 && $r['platform_cents'] === 1200 && $r['total_cents'] === 3000,
    brief($r));

// ③b 入参 ratio 允许字符串（float|string），返回归一为 float；name 可省略（默认 ''）
$r = ProfitAssignRules::natural(3000, [
    ['role_key' => 'factory', 'uid' => 11, 'ratio' => '30.00'],
    ['role_key' => 'dealer', 'uid' => 12, 'ratio' => '20'],
]);
ok('③b 字符串比例 "30.00"/"20" 按 30%/20% 计算，ratio 归一为 float，缺省 name 为 ""',
    count($r['items']) === 2
    && $r['items'][0]['cents'] === 900 && $r['items'][0]['ratio'] === 30.0 && $r['items'][0]['name'] === ''
    && $r['items'][1]['cents'] === 600 && $r['items'][1]['ratio'] === 20.0 && $r['items'][1]['name'] === ''
    && $r['merchant_cents'] === 300 && $r['platform_cents'] === 1200 && $r['total_cents'] === 3000,
    brief($r));

// ④ [30%] → 900, merchant 300, platform 1800
$r = ProfitAssignRules::natural(3000, [setting('factory', 11, 30.0, '工厂甲')]);
ok('④ [30%]：items[0].cents=900 / merchant 300 / platform 1800 / total 3000',
    count($r['items']) === 1 && $r['items'][0]['cents'] === 900
    && $r['merchant_cents'] === 300 && $r['platform_cents'] === 1800 && $r['total_cents'] === 3000,
    brief($r));

// ---------------- 联盟内单 ----------------
echo PHP_EOL . '【⑤–⑥ 联盟内单 alliance(3000, bindMerId, dealMerId)：平台 40 / 绑定商户 50 / 成交商户 10】' . PHP_EOL;

// ⑤ alliance(3000, 5, 1) → bind 1500(mer 5), deal 300(mer 1), platform 1200
$r = ProfitAssignRules::alliance(3000, 5, 1);
ok('⑤ alliance(3000,5,1)：items 2 行', count($r['items']) === 2, brief($r));
ok('⑤ bind_merchant：mer_id 5 / ratio 50.0 / cents 1500',
    ($r['items'][0]['role_key'] ?? null) === 'bind_merchant'
    && $r['items'][0]['mer_id'] === 5
    && $r['items'][0]['ratio'] === 50.0
    && $r['items'][0]['cents'] === 1500,
    json_encode($r['items'][0] ?? null));
ok('⑤ deal_merchant：mer_id 1 / ratio 10.0 / cents 300',
    ($r['items'][1]['role_key'] ?? null) === 'deal_merchant'
    && $r['items'][1]['mer_id'] === 1
    && $r['items'][1]['ratio'] === 10.0
    && $r['items'][1]['cents'] === 300,
    json_encode($r['items'][1] ?? null));
ok('⑤ platform 1200 / total 3000（无 merchant_cents 键也可）',
    $r['platform_cents'] === 1200 && $r['total_cents'] === 3000,
    brief($r));

// ⑥ alliance(3000, 5, 5) → 两行都 mer 5（1500 + 300），platform 1200
$r = ProfitAssignRules::alliance(3000, 5, 5);
ok('⑥ 自店 alliance(3000,5,5)：仍出两行，bind 1500 + deal 300，mer_id 都是 5',
    count($r['items']) === 2
    && ($r['items'][0]['role_key'] ?? null) === 'bind_merchant'
    && ($r['items'][1]['role_key'] ?? null) === 'deal_merchant'
    && $r['items'][0]['mer_id'] === 5 && $r['items'][1]['mer_id'] === 5
    && $r['items'][0]['ratio'] === 50.0 && $r['items'][1]['ratio'] === 10.0
    && $r['items'][0]['cents'] === 1500 && $r['items'][1]['cents'] === 300,
    brief($r));
ok('⑥ 自店 alliance(3000,5,5)：platform 1200 / total 3000',
    $r['platform_cents'] === 1200 && $r['total_cents'] === 3000,
    brief($r));

// ---------------- ⑦ 小基数尾差 ----------------
echo PHP_EOL . '【⑦ 小基数尾差：非平台段 floor，平台段 = 基数 − 其余段之和】' . PHP_EOL;

// natural(1, [50%]) → item 0, merchant 0, platform 1
$r = ProfitAssignRules::natural(1, [setting('factory', 11, 50.0)]);
ok('⑦ natural(1,[50%])：item 0 / merchant 0 / platform 1 / total 1',
    count($r['items']) === 1 && $r['items'][0]['cents'] === 0
    && $r['merchant_cents'] === 0 && $r['platform_cents'] === 1 && $r['total_cents'] === 1,
    brief($r));

// natural(99, [50%]) → item 49, merchant 9, platform 41
$r = ProfitAssignRules::natural(99, [setting('factory', 11, 50.0)]);
ok('⑦ natural(99,[50%])：item 49 / merchant 9 / platform 41 / total 99',
    count($r['items']) === 1 && $r['items'][0]['cents'] === 49
    && $r['merchant_cents'] === 9 && $r['platform_cents'] === 41 && $r['total_cents'] === 99,
    brief($r));

// alliance(99, 5, 1) → bind 49, deal 9, platform 41
$r = ProfitAssignRules::alliance(99, 5, 1);
ok('⑦ alliance(99,5,1)：bind 49 / deal 9 / platform 41 / total 99',
    count($r['items']) === 2
    && $r['items'][0]['cents'] === 49 && $r['items'][1]['cents'] === 9
    && $r['platform_cents'] === 41 && $r['total_cents'] === 99,
    brief($r));

// ---------------- ⑧ 不变量循环 ----------------
echo PHP_EOL . '【⑧ 不变量循环：base 0..1000 × 三组比例】' . PHP_EOL;

$ratioSets = [
    '无设置'      => [],
    '[50%]'       => [setting('factory', 11, 50.0, '工厂甲')],
    '[30%,20%]'   => [setting('factory', 11, 30.0, '工厂甲'), setting('dealer', 12, 20.0, '经销商乙')],
];

$checked = 0;
$badSum = [];
$badNeg = [];
foreach ($ratioSets as $label => $settings) {
    for ($base = 0; $base <= 1000; $base++) {
        $r = ProfitAssignRules::natural($base, $settings);
        $checked++;
        $sum = $r['merchant_cents'] + $r['platform_cents'];
        $nonNeg = $r['merchant_cents'] >= 0 && $r['platform_cents'] >= 0;
        foreach ($r['items'] as $it) {
            $sum += $it['cents'];
            $nonNeg = $nonNeg && $it['cents'] >= 0;
        }
        if ($sum !== $base || $r['total_cents'] !== $base) {
            $badSum[] = "{$label} base={$base} sum={$sum} total={$r['total_cents']}";
        }
        if (!$nonNeg) {
            $badNeg[] = "{$label} base={$base} " . brief($r);
        }
    }
}
ok("⑧ natural 不变量：{$checked} 组（base 0..1000 × 3 组比例）platform+merchant+Σitems === base",
    $checked === 3003 && count($badSum) === 0,
    count($badSum) === 0 ? "checked {$checked}" : implode('；', array_slice($badSum, 0, 5)));
ok('⑧ natural 不变量：每一段（platform / merchant / 每个 item）均 >= 0',
    count($badNeg) === 0,
    count($badNeg) === 0 ? "checked {$checked}" : implode('；', array_slice($badNeg, 0, 5)));

// ⑧b alliance 同样跑 base 0..1000（含自店同 mer_id 场景）
$checkedA = 0;
$badSumA = [];
$badNegA = [];
for ($base = 0; $base <= 1000; $base++) {
    foreach ([[5, 1, '异店'], [5, 5, '自店']] as [$bindMer, $dealMer, $tag]) {
        $r = ProfitAssignRules::alliance($base, $bindMer, $dealMer);
        $checkedA++;
        $sum = $r['platform_cents'];
        $nonNeg = $r['platform_cents'] >= 0;
        foreach ($r['items'] as $it) {
            $sum += $it['cents'];
            $nonNeg = $nonNeg && $it['cents'] >= 0;
        }
        if ($sum !== $base || $r['total_cents'] !== $base) {
            $badSumA[] = "{$tag} base={$base} sum={$sum} total={$r['total_cents']}";
        }
        if (!$nonNeg) {
            $badNegA[] = "{$tag} base={$base} " . brief($r);
        }
    }
}
ok("⑧b alliance 不变量：{$checkedA} 组（base 0..1000 × 异店/自店）platform+Σitems === base，且每段 >= 0",
    $checkedA === 2002 && count($badSumA) === 0 && count($badNegA) === 0,
    (count($badSumA) + count($badNegA)) === 0
        ? "checked {$checkedA}"
        : implode('；', array_slice(array_merge($badSumA, $badNegA), 0, 5)));

// ---------------- ⑨ 纵深防御（fix wave 1 W1-A）：Σratio > 50 时逐条封顶，平台段恒 ≥ 0 ----------------
echo PHP_EOL . '【⑨ 纵深防御：Σratio > 50 逐条封顶到 50，平台段非负】' . PHP_EOL;

// natural(3000, [50%, 50%]) → 第一条 50% 封顶 1500；第二条截断为 0 不出 item；商户 300；平台 1200（不为负）
$r = ProfitAssignRules::natural(3000, [setting('factory', 11, 50.0, '工厂甲'), setting('dealer', 12, 50.0, '经销商乙')]);
ok('⑨ natural(3000,[50%,50%])：逐条封顶 → items 1 条 1500 / 商户 300 / 平台 1200 / 平台 ≥ 0',
    count($r['items']) === 1 && $r['items'][0]['cents'] === 1500
    && $r['merchant_cents'] === 300 && $r['platform_cents'] === 1200 && $r['total_cents'] === 3000
    && $r['platform_cents'] >= 0,
    brief($r));

// natural(3000, [30%, 30%]) → 第一条 30%=900；第二条封顶到剩余 20% → 600；平台 1200
$r = ProfitAssignRules::natural(3000, [setting('factory', 11, 30.0, '工厂甲'), setting('dealer', 12, 30.0, '经销商乙')]);
ok('⑨ natural(3000,[30%,30%])：第二条封顶到剩余 20% → 900+600 / 商户 300 / 平台 1200',
    count($r['items']) === 2
    && $r['items'][0]['cents'] === 900 && near_eq($r['items'][0]['ratio'], 30.0)
    && $r['items'][1]['cents'] === 600 && near_eq($r['items'][1]['ratio'], 20.0)
    && $r['merchant_cents'] === 300 && $r['platform_cents'] === 1200 && $r['total_cents'] === 3000,
    brief($r));

// ---------------- 汇总 ----------------
echo PHP_EOL . str_repeat('=', 78) . PHP_EOL;
echo "结果：PASS {$pass} / FAIL {$fail} / 共 " . ($pass + $fail) . ' 条' . PHP_EOL;
echo str_repeat('=', 78) . PHP_EOL;
exit($fail === 0 ? 0 : 1);
