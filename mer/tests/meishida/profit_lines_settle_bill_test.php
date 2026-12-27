<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线 · 结算单（SettleBill）+ 周批（ProfitBatch）两线快照消费测试（fix wave 1 W1-C）
// |
// | 文件：tests/meishida/profit_lines_settle_bill_test.php
// | 跑法：docker exec crmeb-mer sh -lc "php tests/meishida/profit_lines_settle_bill_test.php"
// | 覆盖：
// |   ① 自然单 40/50/10：商户结算单主体=成交商户 10%（快照分），line_type=3 自然单
// |   ② 联盟自店（bind=deal=40）基数 30.00：主体 bind 15.00 + deal 3.00 = 18.00（60%），不重算不丢成交商户 10%
// |   ③ 联盟跨店基数 0.99：快照整数分 bind 0.49 / deal 0.09（不是 round 的 0.50/0.10）
// |   ④ 周批包含联盟绑定商户 50% 腿（bind 0.49 进 40 的批 / deal 0.09 进 41 的批），周批商户金额与结算单主体合计一致
// |   ⑤ 自店周批单商户合并一条（18.00）；自然单 role_amount 仅个人角色段（15.00），不含平台/商户
// |   ⑥ 旧快照（profit_line=''）结算单/周批口径不变（金额同旧列 merchant_gross / merchant_amount），文案「历史快照」
// |   ⑦ 清理：测试行全部删除、历史 6 行未动、基线一致
// +----------------------------------------------------------------------

require __DIR__ . '/../../vendor/autoload.php';

$app = new \think\App();
$app->initialize();

use app\common\repositories\meishida\ProfitAssignRules;
use app\common\repositories\meishida\ProfitBatchRepository;
use app\common\repositories\meishida\ProfitLineOrderSettle;
use app\common\repositories\meishida\ProfitRefundReversalRepository;
use app\common\repositories\meishida\ProfitReportRepository;
use app\common\repositories\meishida\SettleBillRepository;
use think\facade\Db;

const TB_BUYER = 990901;
const TB_UID_A = 990911;
const TB_UID_B = 990912;
const TB_ORDERS = [991001, 991002, 991003, 991005, 991006, 991007, 991008, 991009, 991010];
const TB_REFUNDS = [991081, 991082, 991083, 991084];
const TB_PERIODS = ['2025-01', '2025-05', '2025-03', '2025-02', '2025-04'];
const TB_WEEKS = ['2025W02', '2025W03', '2025W04', '2025W19', '2025W10', '2025W06'];
const TB_MERS = [40, 41];

$GLOBALS['pass'] = 0;
$GLOBALS['fail'] = 0;
$GLOBALS['failures'] = [];

function check(string $name, callable $fn): void
{
    try {
        $fn();
        $GLOBALS['pass']++;
        echo "PASS  {$name}\n";
    } catch (\Throwable $e) {
        $GLOBALS['fail']++;
        $GLOBALS['failures'][] = $name . ': ' . $e->getMessage();
        echo "FAIL  {$name}: " . $e->getMessage() . "\n";
    }
}

function ok(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function same($expected, $actual, string $msg): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($msg . '，期望=' . var_export($expected, true) . '，实际=' . var_export($actual, true));
    }
}

function near($expected, $actual, string $msg, float $eps = 0.0001): void
{
    if (abs((float)$expected - (float)$actual) > $eps) {
        throw new RuntimeException($msg . '，期望=' . var_export($expected, true) . '，实际=' . var_export($actual, true));
    }
}

function centsOf($v): int
{
    return (int)round((float)$v * 100);
}

function mkOrder(int $orderId, int $merId): array
{
    return ['order_id' => $orderId, 'mer_id' => $merId, 'uid' => TB_BUYER, 'pay_price' => 130, 'pay_postage' => 0, 'cost' => 100];
}

function insAssign(int $merId, string $roleKey, float $ratio, int $uid, string $name): void
{
    Db::name('meishida_profit_assign')->insert([
        'mer_id' => $merId, 'role_key' => $roleKey, 'target_uid' => $uid, 'target_name' => $name,
        'phone_masked' => '', 'ratio' => $ratio, 'bind_mode' => 'search', 'status' => 2,
        'source' => 'platform', 'remark' => 'bill-test',
    ]);
}

function insBind(int $bindMerId): void
{
    Db::name('meishida_profit_shop_bind')->where('buyer_uid', TB_BUYER)->delete();
    Db::name('meishida_profit_shop_bind')->insert([
        'buyer_uid' => TB_BUYER, 'bind_mer_id' => $bindMerId, 'alliance_id' => 0, 'shop_code' => 'BTEST',
        'bind_at' => '2025-01-01 00:00:00', 'expired_at' => '2027-01-01 00:00:00',
        'status' => 1, 'cert_passed_at' => '2025-01-01 00:00:00',
    ]);
}

function resetBind(): void
{
    Db::name('meishida_profit_shop_bind')->where('buyer_uid', TB_BUYER)->delete();
}

function insRefundOrder(int $refundId, int $orderId, int $merId, float $price): void
{
    Db::name('store_refund_order')->insert([
        'refund_order_id' => $refundId,
        'refund_order_sn' => 'bill-test-' . $refundId,
        'order_id' => $orderId,
        'uid' => TB_BUYER,
        'mer_id' => $merId,
        'refund_type' => 1,
        'refund_message' => 'bill-test',
        'refund_price' => $price,
        'refund_postage' => 0,
        'status' => 3,
        'is_del' => 0,
    ]);
}

function cleanupAll(): void
{
    Db::name('meishida_profit_assign')->where('remark', 'bill-test')->delete();
    resetBind();
    try {
        Db::name('meishida_profit_reversal')->whereIn('order_id', TB_ORDERS)->delete();
    } catch (\Throwable $e) {
    }
    try {
        Db::name('store_refund_order')->whereIn('order_id', TB_ORDERS)->delete();
        Db::name('store_refund_order')->whereIn('refund_order_id', TB_REFUNDS)->delete();
    } catch (\Throwable $e) {
    }
    try {
        $bids = Db::name('meishida_settle_bill')->whereIn('period', TB_PERIODS)->whereIn('mer_id', TB_MERS)->column('bill_id');
        if ($bids) {
            Db::name('meishida_settle_bill_item')->whereIn('bill_id', $bids)->delete();
            Db::name('meishida_settle_bill')->whereIn('bill_id', $bids)->delete();
        }
    } catch (\Throwable $e) {
    }
    try {
        $pbs = Db::name('meishida_profit_batch')->whereIn('week_no', TB_WEEKS)->whereIn('mer_id', TB_MERS)->column('batch_id');
        if ($pbs) {
            Db::name('meishida_profit_batch_order')->whereIn('batch_id', $pbs)->delete();
            Db::name('meishida_profit_batch')->whereIn('batch_id', $pbs)->delete();
        }
    } catch (\Throwable $e) {
    }
    Db::name('meishida_order_profit')->whereIn('order_id', TB_ORDERS)->delete();
}

function baselineCounts(): array
{
    return [
        'assign_total' => (int)Db::name('meishida_profit_assign')->count(),
        'bind_total' => (int)Db::name('meishida_profit_shop_bind')->count(),
        'profit_total' => (int)Db::name('meishida_order_profit')->count(),
        'profit_blank' => (int)Db::name('meishida_order_profit')->where('profit_line', '')->count(),
        'settle_bill' => (int)Db::name('meishida_settle_bill')->count(),
        'settle_bill_item' => (int)Db::name('meishida_settle_bill_item')->count(),
        'profit_batch' => (int)Db::name('meishida_profit_batch')->count(),
        'batch_order' => (int)Db::name('meishida_profit_batch_order')->count(),
        'role_bind_total' => (int)Db::name('meishida_role_binding')->count(),
        'reversal_total' => (int)Db::name('meishida_profit_reversal')->count(),
        'refund_order_total' => (int)Db::name('store_refund_order')->whereIn('refund_order_id', TB_REFUNDS)->count(),
    ];
}

$base = [];
$createdBills = [];   // mer|line => billView
$weekBatches = [];    // week|mer => summary

try {
    echo str_repeat('=', 78) . PHP_EOL;
    echo '每食达 · 分润两线 · 结算单/周批两线快照消费测试' . PHP_EOL;
    echo str_repeat('=', 78) . PHP_EOL;

    cleanupAll();
    $base = baselineCounts();
    echo 'INFO  baseline=' . json_encode($base, JSON_UNESCAPED_UNICODE) . PHP_EOL;

    // 冲突防护：测试单号/期间/周次上不能已有真实数据
    $clash = (int)Db::name('store_order')->whereIn('order_id', TB_ORDERS)->count()
        + (int)Db::name('meishida_order_profit')->whereIn('order_id', TB_ORDERS)->count()
        + (int)Db::name('store_refund_order')->whereIn('order_id', TB_ORDERS)->count()
        + (int)Db::name('meishida_profit_reversal')->whereIn('order_id', TB_ORDERS)->count()
        + (int)Db::name('meishida_settle_bill')->whereIn('period', TB_PERIODS)->count()
        + (int)Db::name('meishida_profit_batch')->whereIn('week_no', TB_WEEKS)->whereIn('mer_id', TB_MERS)->count();
    if ($clash > 0) {
        throw new RuntimeException('测试单号/期间/周次与现有数据冲突，拒绝执行（clash=' . $clash . '）');
    }
    if (!ProfitAssignRules::class || !\app\common\repositories\meishida\ProfitLineRules::cfg('v4_enabled', false)) {
        throw new RuntimeException('profit.v4_enabled=0，无法执行结算测试');
    }

    /** @var ProfitLineOrderSettle $settle */
    $settle = app()->make(ProfitLineOrderSettle::class);

    // ---------- 造数：自然单 / 联盟自店 / 联盟跨店 / 旧快照 ----------
    // ① 自然单：salesman 30(u A) + factory 20(u B)，基数 30.00 → 9.00 + 6.00 / 平台 12.00 / 商户 3.00
    resetBind();
    insAssign(40, 'salesman', 30, TB_UID_A, '张三');
    insAssign(40, 'factory', 20, TB_UID_B, '李四');
    $r1 = $settle->settle(mkOrder(991001, 40), ['gross_profit' => 30]);
    same(true, $r1['created'] ?? null, '自然单落库 created=true');
    Db::name('meishida_order_profit')->where('order_id', 991001)->update(['create_time' => '2025-01-08 10:00:00']);
    Db::name('meishida_profit_assign')->where('remark', 'bill-test')->delete();

    // ② 联盟自店：买家绑定 40，订单商户 40，基数 30.00 → bind 15.00 + deal 3.00 = 18.00 / 平台 12.00
    insBind(40);
    $r2 = $settle->settle(mkOrder(991002, 40), ['gross_profit' => 30]);
    same(true, $r2['created'] ?? null, '自店联盟单落库 created=true');
    Db::name('meishida_order_profit')->where('order_id', 991002)->update(['create_time' => '2025-01-15 10:00:00']);

    // ③ 联盟跨店：买家绑定 40，订单商户 41，基数 0.99 → bind 0.49 + deal 0.09 / 平台 0.41
    $r3 = $settle->settle(mkOrder(991003, 41), ['gross_profit' => 0.99]);
    same(true, $r3['created'] ?? null, '跨店联盟单落库 created=true');
    Db::name('meishida_order_profit')->where('order_id', 991003)->update(['create_time' => '2025-01-22 10:00:00']);
    resetBind();

    // ⑤ 旧快照（profit_line=''）：合成一条 v4 旧快照，口径走旧分支
    Db::name('meishida_order_profit')->insert([
        'order_id' => 991005, 'group_order_id' => 0, 'mer_id' => 40, 'buyer_uid' => TB_BUYER, 'staff_uid' => 0,
        'settle_amount' => 100.00, 'cost_amount' => 90.00, 'cost_module_amount' => 0.00,
        'profit_amount' => 10.00,
        'distribute_json' => json_encode([
            ['role_key' => 'platform', 'role_name' => '平台', 'amount' => 6.00, 'cents' => 600],
            ['role_key' => 'external_distributor', 'role_name' => '外部合作方', 'amount' => 1.00, 'cents' => 100],
            ['role_key' => 'merchant', 'role_name' => '商户', 'amount' => 3.00, 'cents' => 300],
        ], JSON_UNESCAPED_UNICODE),
        'calc_version' => 'v4', 'snapshot_hash' => md5('bill-test-legacy'), 'lines_json' => '',
        'merchant_amount' => 3.00, 'status' => 1, 'biz_key' => 'o:991005', 'rule_mode' => 'v4',
        'line_type' => 1, 'profit_line' => '', 'split_type' => 0, 'bind_mer_id' => 0, 'attrib_mer_id' => 0,
        'bind_rate' => 0.00, 'deal_rate' => 0.00,
        'platform_rate' => 60.00, 'distributor_rate' => 0.00, 'merchant_rate' => 30.00,
        'platform_fee' => 6.00, 'distributor_fee' => 0.00, 'merchant_gross' => 3.00,
        'pending_verify' => 0, 'is_test' => 0,
        'create_time' => '2025-05-07 10:00:00', 'update_time' => '2025-05-07 10:00:00',
    ]);

    // ---------- 结算单生成（2025-01）----------
    /** @var SettleBillRepository $billRepo */
    $billRepo = app()->make(SettleBillRepository::class);
    $gen = $billRepo->generate(['month' => '2025-01'], ['operator_id' => 1, 'admin' => ['account' => 'bill-test']]);
    same(true, $gen['ok'] ?? false, 'generate 2025-01 ok: ' . json_encode($gen['errors'] ?? [], JSON_UNESCAPED_UNICODE));
    same([], $gen['data']['errors'] ?? [], 'generate 无错误');
    foreach ((array)($gen['data']['created'] ?? []) as $b) {
        $createdBills[(int)$b['mer_id'] . '|' . (int)$b['line_type']] = $b;
    }
    same(3, count($createdBills), '2025-01 生成 3 张结算单（40 自然单 / 40 联盟内单 / 41 联盟内单）');

    check('① 自然单 40/50/10：结算单主体=成交商户 10%（3.00），line_type=3 文案=自然单', function () use ($createdBills) {
        ok(isset($createdBills['40|3']), '存在 40|3 自然单结算单');
        $b = $createdBills['40|3'];
        same('自然单', $b['line_type_text'], 'line_type_text=自然单');
        same(300, (int)$b['gross_amount_cents'], 'gross=3.00（merchant 10%）');
        same(1200, (int)$b['platform_amount_cents'], 'platform_amount=12.00');
        same(1, (int)$b['order_count'], 'order_count=1');
        same(0, (int)$b['bind_amount_cents'], '无绑定段');
        same(300, (int)$b['deal_amount_cents'], '成交商户段 3.00');
        // N-1：自然单单腿（deal）承载快照级字段
        same(3000, (int)$b['profit_amount_cents'], 'N-1 自然单 profit=30.00');
        same(13000, (int)$b['sell_amount_cents'], 'N-1 自然单 sell=130.00');
    });

    check('② 联盟自店基数 30.00：结算单含 bind 15.00 + deal 3.00 = 18.00（60%），line_type=4 联盟内单', function () use ($createdBills) {
        ok(isset($createdBills['40|4']), '存在 40|4 联盟内单结算单');
        $b = $createdBills['40|4'];
        same('联盟内单', $b['line_type_text'], 'line_type_text=联盟内单');
        // 自店 18.00 + 跨店 bind 0.49 = 18.49
        same(1849, (int)$b['gross_amount_cents'], '40 联盟内单 gross=18.49（自店 18.00 + 跨店 bind 0.49）');
        same(1549, (int)$b['bind_amount_cents'], 'bind 段=15.00+0.49=15.49');
        same(300, (int)$b['deal_amount_cents'], 'deal 段=3.00（自店成交商户 10%）');
        same(2, (int)$b['order_count'], 'order_count=2（自店 1 + 跨店 bind 1）');
        // 明细行：自店单两条（bind 1500 / deal 300）都被计入本店
        $items = Db::name('meishida_settle_bill_item')->where('bill_id', (int)$b['bill_id'])->order('item_id asc')->select()->toArray();
        $sum40 = 0;
        $selfRows = 0;
        foreach ($items as $it) {
            if ((int)$it['order_id'] === 991002) {
                $selfRows++;
                $sum40 += (int)$it['merchant_amount_cents'];
            }
        }
        same(2, $selfRows, '自店单产出 2 条主体明细（bind_merchant + deal_merchant）');
        same(1800, $sum40, '自店单本店份额合计 18.00');
        // N-1：快照级字段只挂成交腿（deal），bind 腿置 0 → 不重复计入
        same(1200, (int)$b['platform_amount_cents'], 'N-1 40|4 platform=12.00（bind 腿不重复计）');
        same(3000, (int)$b['profit_amount_cents'], 'N-1 40|4 profit=30.00（bind 腿不重复计）');
        same(13000, (int)$b['sell_amount_cents'], 'N-1 40|4 sell=130.00（bind 腿不重复计）');
        $bindItem = null;
        $dealItem = null;
        $crossBindItem = null;
        foreach ($items as $it) {
            if ((int)$it['order_id'] === 991002 && (string)$it['role'] === 'bind') $bindItem = $it;
            if ((int)$it['order_id'] === 991002 && (string)$it['role'] === 'deal') $dealItem = $it;
            if ((int)$it['order_id'] === 991003 && (string)$it['role'] === 'bind') $crossBindItem = $it;
        }
        ok(is_array($bindItem) && is_array($dealItem) && is_array($crossBindItem), '自店 bind/deal 与跨店 bind 明细均存在');
        same(0, (int)$bindItem['profit_amount_cents'], '自店 bind 明细 profit=0');
        same(0, (int)$bindItem['platform_amount_cents'], '自店 bind 明细 platform=0');
        same(0, (int)$bindItem['settle_amount_cents'], '自店 bind 明细 sell=0');
        same(3000, (int)$dealItem['profit_amount_cents'], '自店 deal 明细 profit=30.00');
        same(1200, (int)$dealItem['platform_amount_cents'], '自店 deal 明细 platform=12.00');
        same(13000, (int)$dealItem['settle_amount_cents'], '自店 deal 明细 sell=130.00');
        same(0, (int)$crossBindItem['profit_amount_cents'], '跨店 bind 明细 profit=0');
        same(0, (int)$crossBindItem['platform_amount_cents'], '跨店 bind 明细 platform=0');
        same(0, (int)$crossBindItem['settle_amount_cents'], '跨店 bind 明细 sell=0');
    });

    check('③ 联盟跨店基数 0.99：快照整数分 bind 0.49 / deal 0.09 精确（不 round 成 0.50/0.10）', function () use ($createdBills) {
        ok(isset($createdBills['41|4']), '存在 41|4 联盟内单结算单');
        $b = $createdBills['41|4'];
        same('联盟内单', $b['line_type_text'], 'line_type_text=联盟内单');
        same(9, (int)$b['gross_amount_cents'], '41 成交商户段=0.09（快照分）');
        same(9, (int)$b['deal_amount_cents'], 'deal=0.09');
        same(0, (int)$b['bind_amount_cents'], '41 无 bind 段');
        same(41, (int)$b['platform_amount_cents'], 'platform=0.41（快照分）');
        // N-1：跨店 deal 单腿承载快照级字段；两张联盟单合计不重复（跨店快照只计一次）
        same(99, (int)$b['profit_amount_cents'], 'N-1 41|4 profit=0.99');
        same(13000, (int)$b['sell_amount_cents'], 'N-1 41|4 sell=130.00');
        $b40 = $createdBills['40|4'];
        same(1241, (int)$b40['platform_amount_cents'] + (int)$b['platform_amount_cents'], 'N-1 40|4 + 41|4 platform 合计=12.41（跨店不重复）');
        same(3099, (int)$b40['profit_amount_cents'] + (int)$b['profit_amount_cents'], 'N-1 40|4 + 41|4 profit 合计=30.99（跨店不重复）');
        same(26000, (int)$b40['sell_amount_cents'] + (int)$b['sell_amount_cents'], 'N-1 40|4 + 41|4 sell 合计=260.00（跨店不重复）');
        // 40 的 bind 段来自同一张跨店快照：0.49
        $items40 = Db::name('meishida_settle_bill_item')->where('bill_id', (int)$createdBills['40|4']['bill_id'])
            ->where('order_id', 991003)->select()->toArray();
        same(1, count($items40), '40 联盟内单含跨店快照 bind 明细 1 条');
        same(49, (int)$items40[0]['merchant_amount_cents'], '40 bind 段=0.49（快照分）');
        same('bind', (string)$items40[0]['role'], 'role=bind');
    });

    check('④ 结算单内部对账 + 平台对账看板：2025-01 差异 0', function () use ($billRepo, $createdBills) {
        foreach ($createdBills as $k => $b) {
            $det = $billRepo->billDetail((int)$b['bill_id'], ['merchant_scope' => false]);
            same(true, $det['ok'] ?? false, 'billDetail ok ' . $k);
            same(true, $det['data']['recon']['ok'] ?? false, '单张对账 0 差异 ' . $k . ' ' . json_encode($det['data']['recon'] ?? [], JSON_UNESCAPED_UNICODE));
        }
        $rec = $billRepo->recon(['period' => '2025-01']);
        same(true, $rec['ok'] ?? false, 'recon ok');
        same(0, (int)($rec['data']['summary']['diff_row_count'] ?? -1), '对账差异行=0');
        same(true, $rec['data']['summary']['consistent'] ?? false, 'consistent=true');
    });

    // ---------- 结算单生成（2025-05 旧快照）----------
    $genL = $billRepo->generate(['month' => '2025-05'], ['operator_id' => 1]);
    same(true, $genL['ok'] ?? false, 'generate 2025-05 ok');
    $legacyBill = null;
    foreach ((array)($genL['data']['created'] ?? []) as $b) {
        if ((int)$b['mer_id'] === 40 && (int)$b['line_type'] === 1) {
            $legacyBill = $b;
        }
    }
    check('⑥ 旧快照（profit_line=\'\'）：结算单金额同旧口径（merchant_gross 3.00），文案=历史快照', function () use ($legacyBill) {
        ok(is_array($legacyBill), '生成 40|1 旧快照结算单');
        same('历史快照', $legacyBill['line_type_text'], '旧快照 line_type_text=历史快照');
        same(1, (int)$legacyBill['line_type'], 'line_type 仍为 1（旧口径）');
        same(300, (int)$legacyBill['gross_amount_cents'], 'gross=3.00（merchant_gross 旧列）');
        $items = Db::name('meishida_settle_bill_item')->where('bill_id', (int)$legacyBill['bill_id'])->select()->toArray();
        same(1, count($items), '旧快照 1 条主体明细');
        same('merchant', (string)$items[0]['role'], '旧快照 role=merchant');
        same(300, (int)$items[0]['merchant_amount_cents'], '旧快照明细 3.00');
    });

    // ---------- 2025-03 部分退款场景（N-1 / 部分退款进月结+周批）----------
    // 自然单 991006（mer 40，基数 30.00，无设置 → 平台 27 / 商户 3）+ 联盟跨店 991007（bind 40 / deal 41，基数 0.99）
    // 各退 50%（未达全额，快照 status 仍 1）→ 月结单/周批按「原份额 + 累计冲正」净额出账。
    resetBind();
    $r6 = $settle->settle(mkOrder(991006, 40), ['gross_profit' => 30]);
    same(true, $r6['created'] ?? null, '自然单 991006 落库');
    Db::name('meishida_order_profit')->where('order_id', 991006)->update(['create_time' => '2025-03-04 10:00:00']);
    insBind(40);
    $r7 = $settle->settle(mkOrder(991007, 41), ['gross_profit' => 0.99]);
    same(true, $r7['created'] ?? null, '联盟跨店 991007 落库');
    Db::name('meishida_order_profit')->where('order_id', 991007)->update(['create_time' => '2025-03-05 10:00:00']);
    resetBind();
    /** @var ProfitRefundReversalRepository $revRepo */
    $revRepo = app()->make(ProfitRefundReversalRepository::class);
    insRefundOrder(991081, 991006, 40, 65.00);
    insRefundOrder(991082, 991007, 41, 65.00);
    $rv1 = $revRepo->reverseRefund(991006, 991081, ProfitRefundReversalRepository::SRC_COMMAND);
    same('reversed', $rv1['status'] ?? '', '991006 部分退款 reversed');
    $rv2 = $revRepo->reverseRefund(991007, 991082, ProfitRefundReversalRepository::SRC_COMMAND);
    same('reversed', $rv2['status'] ?? '', '991007 部分退款 reversed');
    ok((int)Db::name('meishida_order_profit')->where('order_id', 991006)->value('status') !== 3, '991006 部分退款后快照 status≠3');
    ok((int)Db::name('meishida_order_profit')->where('order_id', 991007)->value('status') !== 3, '991007 部分退款后快照 status≠3');
    $gen3 = $billRepo->generate(['month' => '2025-03'], ['operator_id' => 1, 'admin' => ['account' => 'bill-test']]);
    same(true, $gen3['ok'] ?? false, 'generate 2025-03 ok: ' . json_encode($gen3['errors'] ?? [], JSON_UNESCAPED_UNICODE));
    same([], $gen3['data']['errors'] ?? [], 'generate 2025-03 无错误');
    $marchBills = [];
    foreach ((array)($gen3['data']['created'] ?? []) as $b) {
        $marchBills[(int)$b['mer_id'] . '|' . (int)$b['line_type']] = $b;
    }

    // ---------- 2025-02 全额退款场景（fix wave 3 · S2-N1）----------
    // 同月：991008 正常自然单（商户 10% = 3.00）+ 991009 同额自然单后全额退款 130.00 → 快照 status=3。
    // 月结单只按未冲正快照出账：net 应 = 3.00（不得把 991009 的原份额再从 991008 里扣一次）。
    resetBind();
    $r8 = $settle->settle(mkOrder(991008, 40), ['gross_profit' => 30]);
    same(true, $r8['created'] ?? null, '自然单 991008 落库');
    Db::name('meishida_order_profit')->where('order_id', 991008)->update(['create_time' => '2025-02-05 10:00:00']);
    $r9 = $settle->settle(mkOrder(991009, 40), ['gross_profit' => 30]);
    same(true, $r9['created'] ?? null, '自然单 991009 落库');
    Db::name('meishida_order_profit')->where('order_id', 991009)->update(['create_time' => '2025-02-06 10:00:00']);
    insRefundOrder(991083, 991009, 40, 130.00);
    $rv3 = $revRepo->reverseRefund(991009, 991083, ProfitRefundReversalRepository::SRC_COMMAND);
    same('reversed', $rv3['status'] ?? '', '991009 全额退款 reversed');
    same(3, (int)Db::name('meishida_order_profit')->where('order_id', 991009)->value('status'), '991009 全额退款后快照 status=3');
    $gen2 = $billRepo->generate(['month' => '2025-02'], ['operator_id' => 1, 'admin' => ['account' => 'bill-test']]);
    same(true, $gen2['ok'] ?? false, 'generate 2025-02 ok: ' . json_encode($gen2['errors'] ?? [], JSON_UNESCAPED_UNICODE));
    same([], $gen2['data']['errors'] ?? [], 'generate 2025-02 无错误');
    $febBills = [];
    foreach ((array)($gen2['data']['created'] ?? []) as $b) {
        $febBills[(int)$b['mer_id'] . '|' . (int)$b['line_type']] = $b;
    }

    // ---------- 2025-04 部分退款 + 个人角色（fix wave 3 · S3-N5 报表/对账单净额）----------
    // 自然单 991010：salesman 30%(9.00) + factory 20%(6.00) → 平台 12.00 / 角色 15.00 / 商户 3.00；
    // 退 50%（65.00）：角色 floor(4.50/3.00) / 商户 1.50 / 平台吃尾差 6.00（合计 15.00）。
    insAssign(40, 'salesman', 30, TB_UID_A, '张三');
    insAssign(40, 'factory', 20, TB_UID_B, '李四');
    $r10 = $settle->settle(mkOrder(991010, 40), ['gross_profit' => 30]);
    same(true, $r10['created'] ?? null, '自然单 991010 落库');
    Db::name('meishida_order_profit')->where('order_id', 991010)->update(['create_time' => '2025-04-08 10:00:00']);
    Db::name('meishida_profit_assign')->where('remark', 'bill-test')->delete();
    insRefundOrder(991084, 991010, 40, 65.00);
    $rv4 = $revRepo->reverseRefund(991010, 991084, ProfitRefundReversalRepository::SRC_COMMAND);
    same('reversed', $rv4['status'] ?? '', '991010 部分退款 reversed');

    // ---------- 周批 ----------
    /** @var ProfitBatchRepository $batchRepo */
    $batchRepo = app()->make(ProfitBatchRepository::class);
    foreach (TB_WEEKS as $wk) {
        $res = $batchRepo->runWeekly($wk, 0, 1, false);
        foreach ((array)($res['batches'] ?? []) as $b) {
            if (($b['status'] ?? '') === 'created') {
                $weekBatches[$wk . '|' . (int)$b['mer_id']] = $b;
            }
        }
    }

    check('⑤ 周批 W02 自然单：商户 40 得 3.00；role_amount 仅个人角色 15.00（不含平台/商户）', function () use ($weekBatches) {
        ok(isset($weekBatches['2025W02|40']), '2025W02 生成商户 40 周批');
        $b = $weekBatches['2025W02|40'];
        same('created', $b['status'], 'status=created');
        same(3.0, round((float)$b['merchant_amount'], 2), 'merchant_amount=3.00');
        same(12.0, round((float)$b['platform_amount'], 2), 'platform_amount=12.00');
        same(15.0, round((float)$b['role_amount'], 2), 'role_amount=15.00（role 段 9+6，不含 platform/merchant）');
        same(1, (int)$b['order_count'], 'order_count=1');
        // N-1：每批 platform + role + merchant === profit_amount；自然单 settle 全在成交腿
        same(30.0, round((float)$b['profit_amount'], 2), 'N-1 W02 profit_amount=30.00');
        same(130.0, round((float)$b['settle_amount'], 2), 'N-1 W02 settle_amount=130.00');
        near(30.0, round((float)$b['platform_amount'] + (float)$b['role_amount'] + (float)$b['merchant_amount'], 2), 'N-1 W02 段合计=profit_amount');
        $row = Db::name('meishida_order_profit')->where('order_id', 991001)->find();
        same(2, (int)$row['status'], '快照 status=2（已入批）');
        ok((int)$row['batch_id'] > 0, '快照 batch_id 回写');
    });

    check('⑤b 周批 W03 联盟自店：单商户 40 合并一条得 18.00（60%），平台 12.00，角色 0', function () use ($weekBatches) {
        ok(isset($weekBatches['2025W03|40']), '2025W03 生成商户 40 周批');
        $b = $weekBatches['2025W03|40'];
        same(18.0, round((float)$b['merchant_amount'], 2), 'merchant_amount=18.00');
        same(12.0, round((float)$b['platform_amount'], 2), 'platform_amount=12.00');
        same(0.0, round((float)$b['role_amount'], 2), 'role_amount=0');
        same(1, (int)$b['order_count'], 'order_count=1（自店两腿合并）');
        same(30.0, round((float)$b['profit_amount'], 2), 'N-1 W03 profit_amount=30.00');
        same(130.0, round((float)$b['settle_amount'], 2), 'N-1 W03 settle_amount=130.00');
        near(30.0, round((float)$b['platform_amount'] + (float)$b['role_amount'] + (float)$b['merchant_amount'], 2), 'N-1 W03 段合计=profit_amount');
        $bo = Db::name('meishida_profit_batch_order')->where('batch_id', (int)$b['batch_id'])->select()->toArray();
        same(1, count($bo), 'batch_order 1 行');
        same(18.0, round((float)$bo[0]['merchant_amount'], 2), 'batch_order merchant_amount=18.00');
        same(30.0, round((float)$bo[0]['profit_amount'], 2), 'N-1 W03 batch_order profit_amount=30.00');
        same(130.0, round((float)$bo[0]['settle_amount'], 2), 'N-1 W03 batch_order settle_amount=130.00');
        same('deal', (string)$bo[0]['share_role'], 'share_role=deal（自店合并腿）');
        $row = Db::name('meishida_order_profit')->where('order_id', 991002)->find();
        same(2, (int)$row['status'], '快照 status=2');
    });

    check('④b 周批 W04 联盟跨店：绑定商户 40 批含 50% 腿 0.49（share_role=bind）；成交商户 41 批 0.09（deal）', function () use ($weekBatches) {
        ok(isset($weekBatches['2025W04|40']), '2025W04 生成绑定商户 40 周批');
        ok(isset($weekBatches['2025W04|41']), '2025W04 生成成交商户 41 周批');
        $b40 = $weekBatches['2025W04|40'];
        $b41 = $weekBatches['2025W04|41'];
        same(0.49, round((float)$b40['merchant_amount'], 2), '绑定商户 40 周批=0.49（50% 腿）');
        same(0.0, round((float)$b40['platform_amount'], 2), '绑定商户批不重复计平台段');
        same(0.0, round((float)$b40['role_amount'], 2), '绑定商户批不重复计角色段');
        same(0.09, round((float)$b41['merchant_amount'], 2), '成交商户 41 周批=0.09（10% 腿）');
        same(0.41, round((float)$b41['platform_amount'], 2), '成交商户批平台段=0.41');
        // N-1：bind 腿不复制整单 profit/settle；每批段合计=profit_amount；两批 profit 合计=0.99（不重复）
        same(0.49, round((float)$b40['profit_amount'], 2), 'N-1 W04 绑定批 profit_amount=0.49（=merchant）');
        same(0.0, round((float)$b40['settle_amount'], 2), 'N-1 W04 绑定批 settle_amount=0');
        same(0.50, round((float)$b41['profit_amount'], 2), 'N-1 W04 成交批 profit_amount=0.50（=platform 0.41 + merchant 0.09）');
        same(130.0, round((float)$b41['settle_amount'], 2), 'N-1 W04 成交批 settle_amount=130.00');
        near(0.49, round((float)$b40['platform_amount'] + (float)$b40['role_amount'] + (float)$b40['merchant_amount'], 2), 'N-1 W04 绑定批段合计=profit_amount');
        near(0.50, round((float)$b41['platform_amount'] + (float)$b41['role_amount'] + (float)$b41['merchant_amount'], 2), 'N-1 W04 成交批段合计=profit_amount');
        near(0.99, round((float)$b40['profit_amount'] + (float)$b41['profit_amount'], 2), 'N-1 W04 两批 profit 合计=0.99（快照只计一次）');
        $bo40 = Db::name('meishida_profit_batch_order')->where('batch_id', (int)$b40['batch_id'])->select()->toArray();
        $bo41 = Db::name('meishida_profit_batch_order')->where('batch_id', (int)$b41['batch_id'])->select()->toArray();
        same(1, count($bo40), '40 批 batch_order 1 行');
        same(1, count($bo41), '41 批 batch_order 1 行');
        same('bind', (string)$bo40[0]['share_role'], '40 批 share_role=bind');
        same('deal', (string)$bo41[0]['share_role'], '41 批 share_role=deal');
        same(49, (int)round((float)$bo40[0]['merchant_amount'] * 100), '40 批明细 0.49');
        same(9, (int)round((float)$bo41[0]['merchant_amount'] * 100), '41 批明细 0.09');
        same(0.49, round((float)$bo40[0]['profit_amount'], 2), 'N-1 40 批明细 profit_amount=0.49');
        same(0.0, round((float)$bo40[0]['settle_amount'], 2), 'N-1 40 批明细 settle_amount=0');
        same(0.50, round((float)$bo41[0]['profit_amount'], 2), 'N-1 41 批明细 profit_amount=0.50');
        same(130.0, round((float)$bo41[0]['settle_amount'], 2), 'N-1 41 批明细 settle_amount=130.00');
        $row = Db::name('meishida_order_profit')->where('order_id', 991003)->find();
        same(2, (int)$row['status'], '快照 status=2（归属成交商户批）');
        same((int)$b41['batch_id'], (int)$row['batch_id'], '快照 batch_id=成交商户 41 的批');
    });

    check('⑥b 周批 W19 旧快照：商户 40 得 3.00（旧列 merchant_amount），role 1.00 / platform 6.00 口径不变', function () use ($weekBatches) {
        ok(isset($weekBatches['2025W19|40']), '2025W19 生成商户 40 周批');
        $b = $weekBatches['2025W19|40'];
        same(3.0, round((float)$b['merchant_amount'], 2), 'legacy merchant_amount=3.00');
        same(6.0, round((float)$b['platform_amount'], 2), 'legacy platform_amount=6.00');
        same(1.0, round((float)$b['role_amount'], 2), 'legacy role_amount=1.00');
        same(10.0, round((float)$b['profit_amount'], 2), 'legacy profit_amount=10.00（旧口径不变）');
        same(100.0, round((float)$b['settle_amount'], 2), 'legacy settle_amount=100.00（旧口径不变）');
    });

    check('④c 周批 ↔ 结算单主体口径一致：按商户汇总 merchant_amount = 结算单 gross 合计', function () use ($weekBatches, $createdBills) {
        $w40 = 3.00 + 18.00 + 0.49;
        $w41 = 0.09;
        $sum40 = 0.0;
        $sum41 = 0.0;
        foreach ($weekBatches as $k => $b) {
            [$wk, $mid] = explode('|', $k);
            if (!in_array($wk, ['2025W02', '2025W03', '2025W04'], true)) {
                continue;
            }
            if ((int)$mid === 40) $sum40 += (float)$b['merchant_amount'];
            if ((int)$mid === 41) $sum41 += (float)$b['merchant_amount'];
        }
        $bill40 = ((int)$createdBills['40|3']['gross_amount_cents'] + (int)$createdBills['40|4']['gross_amount_cents']) / 100;
        $bill41 = ((int)$createdBills['41|4']['gross_amount_cents']) / 100;
        same(round($w40, 2), round($sum40, 2), '商户 40 周批合计 18.49');
        same(round($w41, 2), round($sum41, 2), '商户 41 周批合计 0.09');
        same(round($bill40, 2), round($sum40, 2), '商户 40：周批合计 = 结算单 gross 合计（3.00+18.49=21.49）');
        same(round($bill41, 2), round($sum41, 2), '商户 41：周批合计 = 结算单 gross 合计（0.09）');
    });

    check('④d 周批幂等：重跑同周 skipped，不新增批/明细', function () use ($batchRepo) {
        $c0 = (int)Db::name('meishida_profit_batch')->count();
        $o0 = (int)Db::name('meishida_profit_batch_order')->count();
        $res = $batchRepo->runWeekly('2025W04', 0, 1, false);
        same(0, (int)($res['created'] ?? -1), '重跑 created=0');
        ok((int)($res['skipped'] ?? 0) >= 2, '重跑 skipped>=2');
        same($c0, (int)Db::name('meishida_profit_batch')->count(), '批次数不增');
        same($o0, (int)Db::name('meishida_profit_batch_order')->count(), '批明细数不增');
    });

    check('⑧ N-1 分润报表 summary：line_split.alliance 含绑定商户 50% 段（platform+role+merchant+bind=profit）', function () {
        /** @var ProfitReportRepository $reportRepo */
        $reportRepo = app()->make(ProfitReportRepository::class);
        $sum = $reportRepo->summary(['start_time' => '2025-01-01 00:00:00', 'end_time' => '2025-01-31 23:59:59']);
        $al = $sum['line_split']['alliance'] ?? [];
        near(30.99, (float)($al['profit'] ?? -1), 'alliance profit=30.99（自店 30.00 + 跨店 0.99）');
        near(12.41, (float)($al['platform'] ?? -1), 'alliance platform=12.41');
        near(0.0, (float)($al['role'] ?? -1), 'alliance role=0');
        near(3.09, (float)($al['merchant'] ?? -1), 'alliance merchant=3.09（成交商户 10%）');
        near(15.49, (float)($al['bind'] ?? -1), 'alliance bind=15.49（绑定商户 50%）');
        near(round((float)$al['profit'], 2), round((float)$al['platform'] + (float)$al['role'] + (float)$al['merchant'] + (float)$al['bind'], 2), 'alliance 四段合计=profit');
        near(15.49, (float)($sum['bind_amount'] ?? -1), '顶层 bind_amount=15.49');
        $na = $sum['line_split']['natural'] ?? [];
        near(30.0, (float)($na['profit'] ?? -1), 'natural profit=30.00');
        near(12.0, (float)($na['platform'] ?? -1), 'natural platform=12.00');
        near(15.0, (float)($na['role'] ?? -1), 'natural role=15.00');
        near(3.0, (float)($na['merchant'] ?? -1), 'natural merchant=3.00');
        near(0.0, (float)($na['bind'] ?? -1), 'natural bind=0');
        near(30.0, round((float)$na['platform'] + (float)$na['role'] + (float)$na['merchant'] + (float)$na['bind'], 2), 'natural 四段合计=profit');
        // 旧快照（2025-05，profit_line=''）落 legacy 桶且口径不变
        $leg = $reportRepo->summary(['start_time' => '2025-05-01 00:00:00', 'end_time' => '2025-05-31 23:59:59']);
        $lg = $leg['line_split']['legacy'] ?? [];
        near(1, (int)($lg['count'] ?? 0), 'legacy count=1');
        near(10.0, (float)($lg['profit'] ?? -1), 'legacy profit=10.00');
        near(6.0, (float)($lg['platform'] ?? -1), 'legacy platform=6.00');
        near(1.0, (float)($lg['role'] ?? -1), 'legacy role=1.00');
        near(3.0, (float)($lg['merchant'] ?? -1), 'legacy merchant=3.00');
        near(0.0, (float)($lg['bind'] ?? -1), 'legacy bind=0');
    });

    check('⑨ 部分退款（未达全额）进月结结算单与周批：商户应结=原份额−冲正，对账 0 差异', function () use ($billRepo, $marchBills, $weekBatches) {
        ok(isset($marchBills['40|3']), '2025-03 生成 40|3 自然单结算单');
        ok(isset($marchBills['40|4']), '2025-03 生成 40|4 联盟内单（bind）结算单');
        ok(isset($marchBills['41|4']), '2025-03 生成 41|4 联盟内单（deal）结算单');
        $nat = $marchBills['40|3'];
        // 自然单 991006：商户固定 10%=3.00（50% 退款 → 1.50）；platform/profit 按快照 + 冲正净额
        // （注：不假设商户 40 当时无并发测试设置，平台/角色段从快照与冲正行推算）
        $snap6 = Db::name('meishida_order_profit')->where('order_id', 991006)->find();
        $rev6 = Db::name('meishida_profit_reversal')->where('order_id', 991006)->find();
        $platDelta6 = 0;
        $chanDelta6 = 0;
        foreach ((array)json_decode((string)$rev6['items_json'], true) as $ri) {
            if (($ri['segment'] ?? '') === 'platform') $platDelta6 += (int)round((float)$ri['amount'] * 100);
            if (($ri['segment'] ?? '') === 'channel') $chanDelta6 += (int)round((float)$ri['amount'] * 100);
        }
        $expPlat6 = (int)round((float)$snap6['platform_fee'] * 100) + $platDelta6;
        same(150, (int)$nat['gross_amount_cents'], '部分退款 自然单 gross=1.50（3.00−1.50）');
        same(150, (int)$nat['net_amount_cents'], '部分退款 自然单 net=1.50');
        same($expPlat6, (int)$nat['platform_amount_cents'], '部分退款 自然单 platform=快照平台段+冲正平台段');
        same(1500, (int)$nat['profit_amount_cents'], '部分退款 自然单 profit=15.00（30.00−15.00）');
        same(13000, (int)$nat['sell_amount_cents'], '部分退款 自然单 sell=130.00（实付不变）');
        $b40 = $marchBills['40|4'];
        same(24, (int)$b40['gross_amount_cents'], '部分退款 联盟 bind 商户 40 应结=0.24（0.49−0.25）');
        same(0, (int)$b40['net_amount_cents'] - 24, '部分退款 联盟 bind 40 net=0.24');
        $b41 = $marchBills['41|4'];
        same(4, (int)$b41['gross_amount_cents'], '部分退款 联盟 deal 商户 41 应结=0.04（0.09−0.05）');
        same(22, (int)$b41['platform_amount_cents'], '部分退款 联盟 platform=0.22（0.41−0.19）');
        same(50, (int)$b41['profit_amount_cents'], '部分退款 联盟 profit=0.50（0.99−0.49）');
        foreach ($marchBills as $k => $b) {
            $det = $billRepo->billDetail((int)$b['bill_id'], ['merchant_scope' => false]);
            same(true, $det['ok'] ?? false, 'billDetail ok ' . $k);
            same(true, $det['data']['recon']['ok'] ?? false, '部分退款 单张对账 0 差异 ' . $k . ' ' . json_encode($det['data']['recon'] ?? [], JSON_UNESCAPED_UNICODE));
        }
        $rec = $billRepo->recon(['period' => '2025-03']);
        same(true, $rec['ok'] ?? false, '2025-03 recon ok');
        same(0, (int)($rec['data']['summary']['diff_row_count'] ?? -1), '2025-03 对账差异行=0');
        same(true, $rec['data']['summary']['consistent'] ?? false, '2025-03 consistent=true');
        // 周批 2025W10：自然单净额 + 联盟跨店净额
        ok(isset($weekBatches['2025W10|40']), '2025W10 生成商户 40 周批');
        ok(isset($weekBatches['2025W10|41']), '2025W10 生成商户 41 周批');
        $w40 = $weekBatches['2025W10|40'];
        $w41 = $weekBatches['2025W10|41'];
        // 商户 40：自然单净额 1.50 + 联盟 bind 0.24 = 1.74；平台/角色按快照+冲正净额；profit 15.24 闭合
        near(1.74, round((float)$w40['merchant_amount'], 2), '部分退款 周批 40 merchant=1.74（1.50+0.24）');
        near($expPlat6 / 100, round((float)$w40['platform_amount'], 2), '部分退款 周批 40 platform=自然单平台净额');
        near(15.24, round((float)$w40['profit_amount'], 2), '部分退款 周批 40 profit=15.24');
        near(15.24, round((float)$w40['platform_amount'] + (float)$w40['role_amount'] + (float)$w40['merchant_amount'], 2), '部分退款 周批 40 段合计=profit');
        // 商户 41：联盟 deal 0.04 + 平台 0.22 = profit 0.26
        near(0.04, round((float)$w41['merchant_amount'], 2), '部分退款 周批 41 merchant=0.04');
        near(0.22, round((float)$w41['platform_amount'], 2), '部分退款 周批 41 platform=0.22');
        near(0.26, round((float)$w41['profit_amount'], 2), '部分退款 周批 41 profit=0.26');
        near(15.50, round((float)$w40['profit_amount'] + (float)$w41['profit_amount'], 2), '部分退款 两批 profit 合计=15.50（自然单 15.00 + 联盟 0.50）');
    });

    check('⑩ 全额退款（status=3）不重复扣减：同月 A 正常单 + B 出账前全额冲正 → 结算单 net=3.00（非 0.00），对账 0 差异、周批同口径', function () use ($billRepo, $febBills, $weekBatches) {
        ok(isset($febBills['40|3']), '2025-02 生成 40|3 自然单结算单');
        $b = $febBills['40|3'];
        same(300, (int)$b['gross_amount_cents'], 'gross=3.00（仅 991008 商户份额）');
        same(300, (int)$b['net_amount_cents'], 'net=3.00（全额退款 991009 不得从同月其它单重复扣减）');
        same(0, (int)$b['reversal_count'], '全额退款不入冲正桶 reversal_count=0');
        same(0, (int)$b['reversal_amount_cents'], 'reversal_amount=0');
        same(1, (int)$b['order_count'], 'order_count=1（仅未冲正单）');
        $items = Db::name('meishida_settle_bill_item')->where('bill_id', (int)$b['bill_id'])->select()->toArray();
        same(1, count($items), '明细仅 991008 一行');
        same(991008, (int)$items[0]['order_id'], '明细订单=991008');
        same(300, (int)$items[0]['merchant_amount_cents'], '明细商户份额 3.00');
        $det = $billRepo->billDetail((int)$b['bill_id'], ['merchant_scope' => false]);
        same(true, $det['data']['recon']['ok'] ?? false, '单张对账 0 差异 ' . json_encode($det['data']['recon'] ?? [], JSON_UNESCAPED_UNICODE));
        $rec = $billRepo->recon(['period' => '2025-02']);
        same(true, $rec['ok'] ?? false, '2025-02 recon ok');
        same(0, (int)($rec['data']['summary']['diff_row_count'] ?? -1), '2025-02 对账差异行=0');
        same(300, (int)($rec['data']['summary']['bill_total_cents'] ?? -1), '2025-02 应结合计=3.00');
        same(300, (int)($rec['data']['summary']['live_total_cents'] ?? -1), '2025-02 实时重算合计=3.00');
        same(true, $rec['data']['summary']['consistent'] ?? false, '2025-02 consistent=true');
        ok(isset($weekBatches['2025W06|40']), '2025W06 生成商户 40 周批');
        $w = $weekBatches['2025W06|40'];
        near(3.0, round((float)$w['merchant_amount'], 2), '周批 W06 merchant=3.00（不含已全额退款单）');
        same(1, (int)$w['order_count'], '周批 W06 order_count=1');
    });

    check('⑪ 商户对账单「我拿多少」自店/跨店（S2-N2）：自店联盟单=绑定 50%+成交 10%=18.00；跨店绑定 0.49；跨店成交 0.09；不含平台段', function () {
        /** @var \app\common\services\meishida\ProfitStatementService $st */
        $st = app()->make(\app\common\services\meishida\ProfitStatementService::class);
        $m40 = $st->myStatement(40, ['period' => '2025-01']);
        $rows40 = [];
        foreach ((array)($m40['data']['brand']['list'] ?? []) as $r) {
            $rows40[(string)$r['profit_line']] = $r;
        }
        ok(isset($rows40['natural'], $rows40['alliance']), '商户 40 对账单含 自然单 / 联盟内单 行：' . json_encode(array_keys($rows40)));
        same(300, (int)$rows40['natural']['my_cents'], '40 自然单 我拿=3.00（成交商户 10%）');
        same('自然单', $rows40['natural']['line_label'], '自然单 label');
        same(1849, (int)$rows40['alliance']['my_cents'], '40 联盟内单 我拿=18.49（自店 15.00+3.00=18.00 + 跨店绑定 0.49）');
        same('联盟内单', $rows40['alliance']['line_label'], '联盟内单 label');
        same(2149, (int)$m40['data']['brand']['summary']['my_cents'], '40 我的对账单合计=21.49');
        same(300, (int)$m40['data']['line_split']['natural']['my_cents'], 'line_split natural=3.00');
        same(1849, (int)$m40['data']['line_split']['alliance']['my_cents'], 'line_split alliance=18.49');
        same(0, (int)$m40['data']['line_split']['legacy']['my_cents'], 'line_split legacy=0');
        $m41 = $st->myStatement(41, ['period' => '2025-01']);
        $rows41 = [];
        foreach ((array)($m41['data']['brand']['list'] ?? []) as $r) {
            $rows41[(string)$r['profit_line']] = $r;
        }
        ok(isset($rows41['alliance']), '商户 41 对账单含 联盟内单 行');
        same(9, (int)$rows41['alliance']['my_cents'], '41 跨店成交 我拿=0.09（成交商户 10%，不含平台 0.41）');
        same(9, (int)$m41['data']['brand']['summary']['my_cents'], '41 合计=0.09');
        same(0, (int)($m41['data']['line_split']['natural']['my_cents'] ?? -1), '41 无自然单');
        $csv40 = $st->exportCsv('mine', ['period' => '2025-01'], 40);
        ok(strpos($csv40['csv'], '18.49') !== false, '商户 40 导出含联盟内单净额 18.49');
        // 对拍 ProfitAssignRules::alliance()：0.99 → bind 49 / deal 9（向下取整，尾差归平台）
        $a = \app\common\repositories\meishida\ProfitAssignRules::alliance(99, 40, 41);
        same(49, (int)$a['items'][0]['cents'], '规则 bind=49 分');
        same(9, (int)$a['items'][1]['cents'], '规则 deal=9 分');
    });

    check('⑫ 部分退款进对账单/报表（S3-N5）：对账单/导出/分润报表与月结周批同口径按净额', function () {
        /** @var \app\common\services\meishida\ProfitStatementService $st */
        $st = app()->make(\app\common\services\meishida\ProfitStatementService::class);
        // 2025-03：991006 自然单（50% 退 → 商户 1.50 / 平台 13.50）；991007 联盟跨店（50% 退 → bind 0.24 / deal 0.04 / 平台 0.22）
        $m40 = $st->myStatement(40, ['period' => '2025-03']);
        $r40 = [];
        foreach ((array)($m40['data']['brand']['list'] ?? []) as $r) {
            $r40[(string)$r['profit_line']] = $r;
        }
        same(150, (int)($r40['natural']['my_cents'] ?? -1), '40 自然单 我拿=1.50（3.00−1.50）');
        same(24, (int)($r40['alliance']['my_cents'] ?? -1), '40 联盟绑定 我拿=0.24（0.49−0.25）');
        same(174, (int)$m40['data']['brand']['summary']['my_cents'], '40 对账单合计=1.74');
        $m41 = $st->myStatement(41, ['period' => '2025-03']);
        $r41 = [];
        foreach ((array)($m41['data']['brand']['list'] ?? []) as $r) {
            $r41[(string)$r['profit_line']] = $r;
        }
        same(4, (int)($r41['alliance']['my_cents'] ?? -1), '41 联盟成交 我拿=0.04（0.09−0.05）');
        $all = $st->allianceStatement(['period' => '2025-03']);
        $bk = [];
        foreach ((array)($all['data']['list'] ?? []) as $r) {
            $bk[(string)$r['line_key']] = $r;
        }
        ok(isset($bk['natural'], $bk['alliance']), '平台对账单含 自然单/联盟内单 两桶');
        same(1500, (int)$bk['natural']['gross_cents'], 'natural gross=15.00');
        same(1350, (int)$bk['natural']['platform_fee_cents'], 'natural platform=13.50（27.00−13.50）');
        same(0, (int)$bk['natural']['bind_fee_cents'], 'natural bind=0');
        same(150, (int)$bk['natural']['deal_fee_cents'], 'natural deal=1.50');
        same(50, (int)$bk['alliance']['gross_cents'], 'alliance gross=0.50');
        same(22, (int)$bk['alliance']['platform_fee_cents'], 'alliance platform=0.22');
        same(24, (int)$bk['alliance']['bind_fee_cents'], 'alliance bind=0.24');
        same(4, (int)$bk['alliance']['deal_fee_cents'], 'alliance deal=0.04');
        $det = $st->allianceDetail(2, ['period' => '2025-03']);
        same(1, count((array)($det['data']['list'] ?? [])), '2025-03 联盟内单明细 1 行（mer 41）');
        $d41 = $det['data']['list'][0] ?? [];
        same(41, (int)($d41['mer_id'] ?? 0), '明细商户 41');
        same(50, (int)($d41['gross_cents'] ?? -1), '明细 gross=0.50');
        same(22, (int)($d41['platform_fee_cents'] ?? -1), '明细 platform=0.22');
        same(24, (int)($d41['bind_fee_cents'] ?? -1), '明细 bind=0.24');
        same(4, (int)($d41['deal_fee_cents'] ?? -1), '明细 deal=0.04');
        $csv = $st->exportCsv('mine', ['period' => '2025-03'], 40);
        ok(strpos($csv['csv'], '1.50') !== false && strpos($csv['csv'], '0.24') !== false, '商户 40 导出含净额 1.50 / 0.24');
        /** @var \app\common\repositories\meishida\ProfitReportRepository $rep */
        $rep = app()->make(\app\common\repositories\meishida\ProfitReportRepository::class);
        $sum = $rep->summary(['start_time' => '2025-03-01 00:00:00', 'end_time' => '2025-03-31 23:59:59']);
        $na = $sum['line_split']['natural'] ?? [];
        $al = $sum['line_split']['alliance'] ?? [];
        near(15.0, (float)($na['profit'] ?? -1), '报表 natural profit=15.00');
        near(13.5, (float)($na['platform'] ?? -1), '报表 natural platform=13.50');
        near(1.5, (float)($na['merchant'] ?? -1), '报表 natural merchant=1.50');
        near(0.5, (float)($al['profit'] ?? -1), '报表 alliance profit=0.50');
        near(0.22, (float)($al['platform'] ?? -1), '报表 alliance platform=0.22');
        near(0.04, (float)($al['merchant'] ?? -1), '报表 alliance merchant=0.04');
        near(0.24, (float)($al['bind'] ?? -1), '报表 alliance bind=0.24');
        near(0.5, round((float)$al['platform'] + (float)$al['role'] + (float)$al['merchant'] + (float)$al['bind'], 2), '报表 alliance 四段合计=profit');
        $bm = $rep->byMerchant(['start_time' => '2025-03-01 00:00:00', 'end_time' => '2025-03-31 23:59:59']);
        $bmMap = [];
        foreach ($bm as $r) {
            $bmMap[(int)$r['mer_id']] = $r;
        }
        near(15.0, (float)($bmMap[40]['profit'] ?? -1), 'byMerchant 40 profit=15.00');
        near(1.5, (float)($bmMap[40]['merchant'] ?? -1), 'byMerchant 40 merchant=1.50');
        near(0.5, (float)($bmMap[41]['profit'] ?? -1), 'byMerchant 41 profit=0.50');
        near(0.04, (float)($bmMap[41]['merchant'] ?? -1), 'byMerchant 41 merchant=0.04');
        // 2025-04 含个人角色（salesman 30% + factory 20%）部分退款 50% → 报表 summary / byRole 净额
        $sum4 = $rep->summary(['start_time' => '2025-04-01 00:00:00', 'end_time' => '2025-04-30 23:59:59']);
        $na4 = $sum4['line_split']['natural'] ?? [];
        near(15.0, (float)($na4['profit'] ?? -1), '2025-04 natural profit=15.00');
        near(6.0, (float)($na4['platform'] ?? -1), '2025-04 natural platform=6.00');
        near(7.5, (float)($na4['role'] ?? -1), '2025-04 natural role=7.50（15.00−7.50）');
        near(1.5, (float)($na4['merchant'] ?? -1), '2025-04 natural merchant=1.50');
        $roles = $rep->byRole(['start_time' => '2025-04-01 00:00:00', 'end_time' => '2025-04-30 23:59:59']);
        $roleMap = [];
        foreach ($roles as $r) {
            $roleMap[(string)$r['role_key']] = $r;
        }
        near(4.5, (float)($roleMap['salesman']['amount'] ?? -1), 'byRole salesman=4.50（9.00−4.50）');
        near(3.0, (float)($roleMap['factory']['amount'] ?? -1), 'byRole factory=3.00（6.00−3.00）');
        $m40_4 = $st->myStatement(40, ['period' => '2025-04']);
        same(150, (int)($m40_4['data']['brand']['summary']['my_cents'] ?? -1), '2025-04 我拿=1.50（商户 10% 净额）');
    });
} catch (\Throwable $e) {
    $GLOBALS['fail']++;
    $GLOBALS['failures'][] = 'SETUP/ABORT: ' . $e->getMessage();
    echo 'FAIL  SETUP/ABORT: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
} finally {
    $cleanupError = '';
    try {
        cleanupAll();
    } catch (\Throwable $e) {
        $cleanupError = $e->getMessage();
    }
    check('⑦ 清理后回到基线（测试行全部删除、历史 6 行未动）', function () use ($base, $cleanupError) {
        if ($cleanupError !== '') {
            throw new RuntimeException('cleanup 异常: ' . $cleanupError);
        }
        $now = baselineCounts();
        foreach ($base as $k => $v) {
            same($v, $now[$k], '基线 ' . $k);
        }
        same(0, (int)Db::name('meishida_order_profit')->whereIn('order_id', TB_ORDERS)->count(), '测试单 order_profit=0');
        same(0, (int)Db::name('meishida_settle_bill')->whereIn('period', TB_PERIODS)->count(), '测试期间结算单=0');
        same(0, (int)Db::name('meishida_profit_batch')->whereIn('week_no', TB_WEEKS)->whereIn('mer_id', TB_MERS)->count(), '测试周批=0');
        echo 'INFO  after cleanup: ' . json_encode($now, JSON_UNESCAPED_UNICODE) . "\n";
    });
}

echo str_repeat('-', 78) . PHP_EOL;
echo "PASS {$GLOBALS['pass']} / FAIL {$GLOBALS['fail']}" . PHP_EOL;
if ($GLOBALS['fail'] > 0) {
    echo 'FAILURES:' . PHP_EOL;
    foreach ($GLOBALS['failures'] as $f) {
        echo ' - ' . $f . PHP_EOL;
    }
}
exit($GLOBALS['fail'] > 0 ? 1 : 0);
