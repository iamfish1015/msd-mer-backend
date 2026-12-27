<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线 · 结算引擎 + 退款回冲 + 展示读模型 集成测试
// |
// | 文件：tests/meishida/profit_assign_settle_test.php
// | 跑法：docker exec crmeb-mer sh -lc "php tests/meishida/profit_assign_settle_test.php"
// | 覆盖（brief Step 1 的 9 条 + 附带验证）：
// |   ① 无绑定无设置 → 自然单 平台27 / 商户3（90/10）
// |   ② 设置 50% → 平台12 / 对象15 / 商户3
// |   ③ 设置 30%+20% → 平台12 / 9+6 / 商户3
// |   ④ 设置 30% → 平台18 / 9 / 商户3（未分完归平台）
// |   ⑤ 联盟跨店（bind=40, deal=41）→ 平台12 / 40 得15 / 41 得3（忽略商户设置）
// |   ⑥ 自店（bind=40, mer=40）→ 40 得18（15+3）/ 平台12
// |   ⑦ 绑定失效（status=0 / expired_at=昨天）→ 自然单 + degraded 含 bind_inactive
// |   ⑧ auto 自动归因：distributor_uid / msd_acq 命中；无角色 → 归平台 + degraded 含 auto_unmatched
// |   ⑨ 真实落库后二次 settle → skipped=true，order_profit 行数不增
// |   ⑩ 基数 = pay_price − pay_postage − cost_amount（不扣 cost_module_amount）
// |   ⑪ 联盟快照真实落库（bind_mer_id 列）+ 退款按 distribute_json.items 等比例回冲（全额后 status=3）
// |   ⑫ 自然单多对象快照 + 退款按 items 逐行回冲（role_key+uid 定位；平台吃舍入差）
// |   ⑬ 展示读模型：新快照按 联盟内单/自然单 + items 展示；旧快照（profit_line=''）展示不变
// |   ⑭ 负毛利 → pending negative_profit，不分润
// |   ⑮ 清理：assign/bind/order_profit/snapshot_item/reversal/refund/role_income_log 全部回到基线
// |   ⑰ Task 5 入账：两线新快照 batch 确认入账 → role_income_log 出现 uid + role_key 行
// |      （同 role_key 两 uid / 同 uid 多角色均可入账；联盟单商户段不入个人账；重复执行幂等；
// |       退款冲正按 biz_scope + role_key + uid 各 uid 独立成行）
// | 安全：只使用 9909xx 测试单号 + 990901 测试买家 + remark='settle-test' 设置行；
// |       finally 清理全部测试行并回读基线。
// +----------------------------------------------------------------------

require __DIR__ . '/../../vendor/autoload.php';

$app = new \think\App();
$app->initialize();

use app\common\repositories\meishida\ProfitAssignRules;
use app\common\services\meishida\ProfitAssignService;
use app\common\repositories\meishida\ProfitBatchRepository;
use app\common\repositories\meishida\ProfitDetailRepository;
use app\common\repositories\meishida\ProfitLineOrderSettle;
use app\common\repositories\meishida\ProfitLineRules;
use app\common\repositories\meishida\ProfitRefundReversalRepository;
use app\common\repositories\meishida\RoleIncomeRepository;
use think\facade\Db;

const T_BUYER = 990901;
const T_UID_A = 990911;
const T_UID_B = 990912;
const T_UID_NOROLE = 990919;
const T_ROLE_UID = 18; // 生产已有 salesman 有效绑定（mer_id=40）
const T_ORDERS = [990961, 990962, 990963, 990964, 990965, 990966, 990967, 990968, 990969, 990970, 990971, 990972, 990973, 990974, 990975, 990976, 990977];
const T_REFUNDS = [990981, 990982, 990983, 990984, 990985];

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

function near(float $expected, float $actual, string $msg, float $eps = 0.0001): void
{
    if (abs($expected - $actual) > $eps) {
        throw new RuntimeException($msg . '，期望=' . $expected . '，实际=' . $actual);
    }
}

function centsOf($v): int
{
    return (int)round((float)$v * 100);
}

function mkOrder(int $orderId, int $merId = 40, array $extra = []): array
{
    return array_merge([
        'order_id' => $orderId,
        'mer_id' => $merId,
        'uid' => T_BUYER,
        'pay_price' => 130,
        'pay_postage' => 0,
        'cost' => 100,
    ], $extra);
}

function settleSvc(): ProfitLineOrderSettle
{
    return app()->make(ProfitLineOrderSettle::class);
}

/** dry_run 快照（默认基数 30 元 = 3000 分） */
function snapOf(array $order, array $extra = []): array
{
    $res = settleSvc()->settle($order, array_merge(['dry_run' => true, 'gross_profit' => 30], $extra));
    if (empty($res['dry_run'])) {
        throw new RuntimeException('期望 dry_run=true，实际=' . json_encode($res, JSON_UNESCAPED_UNICODE));
    }
    return $res['snapshot'];
}

function resetAssigns(): void
{
    Db::name('meishida_profit_assign')->where('remark', 'settle-test')->delete();
}

function resetBind(): void
{
    Db::name('meishida_profit_shop_bind')->where('buyer_uid', T_BUYER)->delete();
}

function resetOrders(array $orderIds): void
{
    Db::name('meishida_profit_reversal')->whereIn('order_id', $orderIds)->delete();
    Db::name('meishida_profit_snapshot_item')->whereIn('order_id', $orderIds)->delete();
    Db::name('meishida_role_income_log')->whereIn('order_id', $orderIds)->delete();
    Db::name('store_refund_order')->whereIn('order_id', $orderIds)->delete();
    Db::name('meishida_order_profit')->whereIn('order_id', $orderIds)->delete();
}

function insAssign(int $merId, string $roleKey, float $ratio, array $extra = []): int
{
    return (int)Db::name('meishida_profit_assign')->insertGetId(array_merge([
        'mer_id' => $merId,
        'role_key' => $roleKey,
        'target_uid' => T_UID_A,
        'target_name' => '张三',
        'phone_masked' => '138****0001',
        'ratio' => $ratio,
        'bind_mode' => 'search',
        'status' => 2,
        'source' => 'platform',
        'remark' => 'settle-test',
    ], $extra));
}

function insBind(int $bindMerId, int $status, ?string $expiredAt, ?string $certAt): void
{
    Db::name('meishida_profit_shop_bind')->where('buyer_uid', T_BUYER)->delete();
    Db::name('meishida_profit_shop_bind')->insert([
        'buyer_uid' => T_BUYER,
        'bind_mer_id' => $bindMerId,
        'alliance_id' => 0,
        'shop_code' => 'STEST',
        'bind_at' => '2026-12-01 00:00:00',
        'expired_at' => $expiredAt,
        'status' => $status,
        'cert_passed_at' => $certAt,
    ]);
}

function insRefund(int $refundId, int $orderId, int $merId, float $price): void
{
    Db::name('store_refund_order')->insert([
        'refund_order_id' => $refundId,
        'refund_order_sn' => 'settle-test-' . $refundId,
        'order_id' => $orderId,
        'uid' => T_BUYER,
        'mer_id' => $merId,
        'refund_type' => 1,
        'refund_message' => 'settle-test',
        'refund_price' => $price,
        'refund_postage' => 0,
        'status' => 3,
        'is_del' => 0,
    ]);
}

/** 全量清理本测试插入的行（不触碰任何历史数据） */
function cleanupAll(): void
{
    resetOrders(T_ORDERS);
    Db::name('store_refund_order')->whereIn('refund_order_id', T_REFUNDS)->delete();
    resetBind();
    resetAssigns();
    // Task 5：两线入账测试（⑰）写入的测试 uid 角色收益账户
    Db::name('meishida_role_income')->whereIn('uid', [T_UID_A, T_UID_B])->delete();
}

function baselineCounts(): array
{
    return [
        'assign_total' => (int)Db::name('meishida_profit_assign')->count(),
        'bind_total' => (int)Db::name('meishida_profit_shop_bind')->count(),
        'profit_total' => (int)Db::name('meishida_order_profit')->count(),
        'profit_blank' => (int)Db::name('meishida_order_profit')->where('profit_line', '')->count(),
        'snap_total' => (int)Db::name('meishida_profit_snapshot_item')->count(),
        'reversal_total' => (int)Db::name('meishida_profit_reversal')->count(),
        'role_bind_total' => (int)Db::name('meishida_role_binding')->count(),
        'role_income_total' => (int)Db::name('meishida_role_income')->count(),
        'income_log_total' => (int)Db::name('meishida_role_income_log')->count(),
    ];
}

$base = [];
$before = [];

try {
    echo str_repeat('=', 78) . PHP_EOL;
    echo '每食达 · 分润两线 · 结算引擎集成测试' . PHP_EOL;
    echo str_repeat('=', 78) . PHP_EOL;

    // 0. 环境与基线
    cleanupAll();
    $base = baselineCounts();
    $dbName = (string)(Db::query('SELECT DATABASE() AS db')[0]['db'] ?? '');
    $v4 = ProfitLineRules::cfg('v4_enabled', false) ? '1' : '0';
    echo "INFO  db={$dbName} v4_enabled={$v4}" . PHP_EOL;
    echo 'INFO  baseline=' . json_encode($base, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    $before = $base;

    // 测试单号 / 买家在 store_order、order_profit 中必须无冲突（防误删真实数据）
    $clash = (int)Db::name('store_order')->whereIn('order_id', T_ORDERS)->count()
        + (int)Db::name('meishida_order_profit')->whereIn('order_id', T_ORDERS)->count()
        + (int)Db::name('store_refund_order')->whereIn('order_id', T_ORDERS)->count();
    if ($clash > 0) {
        throw new RuntimeException('测试单号 990961-990973 与真实数据冲突，拒绝执行（clash=' . $clash . '）');
    }
    if (!ProfitLineRules::cfg('v4_enabled', false)) {
        throw new RuntimeException('profit.v4_enabled=0，无法执行结算测试');
    }

    // ① 无绑定无设置 → 自然单 90/10
    check('① 无绑定无设置 → 自然单：平台27 / 商户3', function () {
        resetAssigns();
        resetBind();
        $s = snapOf(mkOrder(990961));
        same('natural', $s['profit_line'], 'profit_line');
        same('lines', $s['rule_mode'], 'rule_mode');
        same('lines', $s['calc_version'], 'calc_version');
        same('natural', $s['line_status'], 'line_status');
        same(1, $s['line_type'], 'line_type');
        same(0, $s['distributor_uid'], 'distributor_uid');
        same(0, (int)$s['distributor_fee'], 'distributor_fee=0');
        same(2700, centsOf($s['platform_fee']), 'platform_fee');
        same(300, centsOf($s['merchant_gross']), 'merchant_gross');
        same(300, centsOf($s['merchant_amount']), 'merchant_amount');
        same(3000, centsOf($s['profit_amount']), 'profit_amount');
        near(90.0, (float)$s['platform_rate'], 'platform_rate');
        near(10.0, (float)$s['merchant_rate'], 'merchant_rate');
        same([], $s['distribute']['items'], 'distribute.items 空');
        same([], $s['distribute']['degraded'], 'degraded 空');
        same('natural', $s['distribute']['profit_line'], 'distribute.profit_line');
        same(2700, (int)$s['distribute']['platform']['cents'], 'distribute.platform.cents');
        same(300, (int)$s['distribute']['merchant']['cents'], 'distribute.merchant.cents');
    });

    // ② 设置 50%
    check('② 设置50% → 平台12 / 对象15 / 商户3', function () {
        resetAssigns();
        resetBind();
        insAssign(40, 'salesman', 50, ['target_uid' => T_UID_A, 'target_name' => '张三']);
        $s = snapOf(mkOrder(990962));
        same('natural', $s['profit_line'], 'profit_line');
        same(1200, centsOf($s['platform_fee']), 'platform_fee');
        same(300, centsOf($s['merchant_gross']), 'merchant_gross');
        near(40.0, (float)$s['platform_rate'], 'platform_rate');
        $items = $s['distribute']['items'];
        same(1, count($items), 'items 数量');
        same('salesman', $items[0]['role_key'], 'item.role_key');
        same(T_UID_A, (int)$items[0]['uid'], 'item.uid');
        same('张三', $items[0]['name'], 'item.name');
        near(50.0, (float)$items[0]['ratio'], 'item.ratio');
        same(1500, (int)$items[0]['cents'], 'item.cents');
        near(15.0, (float)$items[0]['amount'], 'item.amount');
        same('search', $items[0]['bind_mode'], 'item.bind_mode');
        // rate_snapshot_json 结构
        $rs = $s['rate_snapshot'];
        same('natural', $rs['profit_line'], 'rate_snapshot.profit_line');
        near(40.0, (float)$rs['platform_rate'], 'rate_snapshot.platform_rate');
        near(50.0, (float)$rs['mid_pool_rate'], 'rate_snapshot.mid_pool_rate');
        near(10.0, (float)$rs['merchant_rate'], 'rate_snapshot.merchant_rate');
        same('salesman', $rs['items'][0]['role_key'], 'rate_snapshot.items.role_key');
        same(T_UID_A, (int)$rs['items'][0]['uid'], 'rate_snapshot.items.uid');
        same('search', $rs['items'][0]['bind_mode'], 'rate_snapshot.items.bind_mode');
        same([], $rs['degraded'], 'rate_snapshot.degraded');
    });

    // ⑩ 基数不扣打包成本（cost_module_amount）
    check('⑩ 基数 = 实付 − 供货价（不扣 cost_module_amount）', function () {
        resetAssigns();
        resetBind();
        insAssign(40, 'salesman', 50, ['target_uid' => T_UID_A, 'target_name' => '张三']);
        $res = settleSvc()->settle(mkOrder(990965), ['dry_run' => true, 'cost_module_amount' => 5]);
        $s = $res['snapshot'];
        same(3000, centsOf($s['profit_amount']), 'profit_amount 仍为 30（130-100，不扣打包5）');
        same(1200, centsOf($s['platform_fee']), 'platform_fee 按 30 的基数');
        same(1500, (int)$s['distribute']['items'][0]['cents'], 'item 按 30 的基数');
        near(5.0, (float)$s['cost_module_amount'], 'cost_module_amount 照旧记录在快照');
        // 显式传 gross_profit 仍以传入值为基数
        $s2 = snapOf(mkOrder(990965), ['gross_profit' => 30, 'cost_module_amount' => 5]);
        same(3000, centsOf($s2['profit_amount']), 'gross_profit 传入值优先');
    });

    // ③ 30% + 20%
    check('③ 30%+20% → 平台12 / 9+6 / 商户3', function () {
        resetAssigns();
        resetBind();
        insAssign(40, 'salesman', 30, ['target_uid' => T_UID_A, 'target_name' => '张三', 'bind_mode' => 'search']);
        insAssign(40, 'factory', 20, ['target_uid' => T_UID_B, 'target_name' => '李四', 'bind_mode' => 'scan']);
        $s = snapOf(mkOrder(990963));
        same('natural', $s['profit_line'], 'profit_line');
        same(1200, centsOf($s['platform_fee']), 'platform_fee');
        same(300, centsOf($s['merchant_gross']), 'merchant_gross');
        near(40.0, (float)$s['platform_rate'], 'platform_rate');
        $items = $s['distribute']['items'];
        same(2, count($items), 'items 数量');
        same('salesman', $items[0]['role_key'], 'item0.role_key');
        same(900, (int)$items[0]['cents'], 'item0.cents');
        near(9.0, (float)$items[0]['amount'], 'item0.amount');
        same('search', $items[0]['bind_mode'], 'item0.bind_mode');
        same('factory', $items[1]['role_key'], 'item1.role_key');
        same(T_UID_B, (int)$items[1]['uid'], 'item1.uid');
        same(600, (int)$items[1]['cents'], 'item1.cents');
        near(6.0, (float)$items[1]['amount'], 'item1.amount');
        same('scan', $items[1]['bind_mode'], 'item1.bind_mode');
    });

    // ④ 30% 未分完
    check('④ 30% 未分完 → 平台18 / 9 / 商户3', function () {
        resetAssigns();
        resetBind();
        insAssign(40, 'salesman', 30, ['target_uid' => T_UID_A, 'target_name' => '张三']);
        $s = snapOf(mkOrder(990964));
        same('natural', $s['profit_line'], 'profit_line');
        same(1800, centsOf($s['platform_fee']), 'platform_fee');
        same(300, centsOf($s['merchant_gross']), 'merchant_gross');
        near(60.0, (float)$s['platform_rate'], 'platform_rate = 40 + 未分完20');
        same(900, (int)$s['distribute']['items'][0]['cents'], 'item.cents');
        near(9.0, (float)$s['distribute']['items'][0]['amount'], 'item.amount');
    });

    // ⑤ 联盟跨店
    check('⑤ 联盟跨店（bind=40 / deal=41）→ 平台12 / 40得15 / 41得3', function () {
        resetAssigns();
        resetBind();
        insAssign(41, 'salesman', 50, ['target_uid' => T_UID_A, 'target_name' => '张三']); // 干扰：联盟单不得读设置
        insBind(40, 1, date('Y-m-d H:i:s', strtotime('+12 months')), date('Y-m-d H:i:s'));
        $s = snapOf(mkOrder(990966, 41));
        same('alliance', $s['profit_line'], 'profit_line');
        same('alliance', $s['line_status'], 'line_status');
        same(40, $s['bind_mer_id'], 'bind_mer_id');
        same(1200, centsOf($s['platform_fee']), 'platform_fee');
        same(300, centsOf($s['merchant_gross']), 'merchant_gross = 成交商户段');
        same(300, centsOf($s['merchant_amount']), 'merchant_amount = 成交商户段');
        near(40.0, (float)$s['platform_rate'], 'platform_rate');
        near(10.0, (float)$s['merchant_rate'], 'merchant_rate');
        $items = $s['distribute']['items'];
        same(2, count($items), 'items 数量');
        same('bind_merchant', $items[0]['role_key'], 'item0.role_key');
        same(40, (int)$items[0]['mer_id'], 'item0.mer_id');
        same(1500, (int)$items[0]['cents'], 'item0.cents');
        near(15.0, (float)$items[0]['amount'], 'item0.amount');
        ok(!array_key_exists('uid', $items[0]), 'alliance item 无 uid');
        same('deal_merchant', $items[1]['role_key'], 'item1.role_key');
        same(41, (int)$items[1]['mer_id'], 'item1.mer_id');
        same(300, (int)$items[1]['cents'], 'item1.cents');
        near(3.0, (float)$items[1]['amount'], 'item1.amount');
        ok(!array_key_exists('uid', $items[1]), 'alliance item 无 uid');
        same([], $s['distribute']['degraded'], 'degraded 空');
    });

    // ⑥ 自店
    check('⑥ 自店（bind=40 / mer=40）→ 40得18 / 平台12', function () {
        resetAssigns();
        resetBind();
        insAssign(40, 'salesman', 50, ['target_uid' => T_UID_A, 'target_name' => '张三']); // 干扰：联盟单不得读设置
        insBind(40, 1, date('Y-m-d H:i:s', strtotime('+12 months')), date('Y-m-d H:i:s'));
        $s = snapOf(mkOrder(990967, 40));
        same('alliance', $s['profit_line'], 'profit_line');
        same(40, $s['bind_mer_id'], 'bind_mer_id');
        same(1200, centsOf($s['platform_fee']), 'platform_fee');
        $items = $s['distribute']['items'];
        same(2, count($items), 'items 数量');
        $sum40 = 0;
        foreach ($items as $it) {
            same(40, (int)$it['mer_id'], 'item.mer_id = 40');
            $sum40 += (int)$it['cents'];
        }
        same(1800, $sum40, '商户40合计 = 15 + 3 = 18');
        same(1500, (int)$items[0]['cents'], 'bind_merchant.cents');
        same(300, (int)$items[1]['cents'], 'deal_merchant.cents');
        same(300, centsOf($s['merchant_gross']), 'merchant_gross = 成交商户段');
        same([], $s['distribute']['degraded'], 'degraded 空');
    });

    // ⑦ 绑定失效 → 自然单 + degraded bind_inactive
    check('⑦ 绑定失效（status=0 / 已过期）→ 自然单 + degraded 含 bind_inactive', function () {
        resetAssigns();
        insAssign(40, 'salesman', 50, ['target_uid' => T_UID_A, 'target_name' => '张三']);
        // (a) status=0 未认证
        insBind(40, 0, null, null);
        $s = snapOf(mkOrder(990968, 40));
        same('natural', $s['profit_line'], 'status=0 → natural');
        ok(in_array('bind_inactive', $s['distribute']['degraded'], true), 'status=0 degraded 含 bind_inactive');
        ok(in_array('bind_inactive', $s['rate_snapshot']['degraded'], true), 'rate_snapshot degraded 含 bind_inactive');
        same(1200, centsOf($s['platform_fee']), 'status=0 platform_fee（按自然单设置 50%）');
        same(1500, (int)$s['distribute']['items'][0]['cents'], 'status=0 item 1500');
        // (b) status=1 但 expired_at=昨天
        insBind(40, 1, date('Y-m-d H:i:s', strtotime('-1 day')), date('Y-m-d H:i:s', strtotime('-13 months')));
        $s = snapOf(mkOrder(990968, 40));
        same('natural', $s['profit_line'], 'expired → natural');
        ok(in_array('bind_inactive', $s['distribute']['degraded'], true), 'expired degraded 含 bind_inactive');
        same(1200, centsOf($s['platform_fee']), 'expired platform_fee');
        same(300, centsOf($s['merchant_gross']), 'expired merchant_gross');
        // (c) S3-4：status=1 已认证但 expired_at=NULL（无有效期）→ 视为已过期，不再永久有效
        insBind(40, 1, null, date('Y-m-d H:i:s', strtotime('-1 month')));
        $s = snapOf(mkOrder(990968, 40));
        same('natural', $s['profit_line'], 'expired_at=NULL → natural（不视为永久有效）');
        ok(in_array('bind_inactive', $s['distribute']['degraded'], true), 'expired_at=NULL degraded 含 bind_inactive');
        same(1200, centsOf($s['platform_fee']), 'expired_at=NULL platform_fee');
        resetBind();
    });

    // ⑧ auto 自动归因
    check('⑧ auto：distributor_uid/msd_acq 命中 → 分给该人；无角色 → 归平台 + auto_unmatched', function () {
        resetAssigns();
        resetBind();
        insAssign(40, 'salesman', 50, ['target_uid' => 0, 'target_name' => '', 'bind_mode' => 'auto']);
        // 命中：订单 distributor_uid=18（有 salesman 有效绑定）
        $s = snapOf(mkOrder(990969, 40, ['distributor_uid' => T_ROLE_UID]));
        same('natural', $s['profit_line'], 'profit_line');
        same(1, count($s['distribute']['items']), 'items 数量');
        same('salesman', $s['distribute']['items'][0]['role_key'], 'item.role_key');
        same(T_ROLE_UID, (int)$s['distribute']['items'][0]['uid'], 'item.uid');
        same(1500, (int)$s['distribute']['items'][0]['cents'], 'item.cents');
        same('auto', $s['distribute']['items'][0]['bind_mode'], 'item.bind_mode');
        same(1200, centsOf($s['platform_fee']), 'platform_fee');
        same([], $s['distribute']['degraded'], '命中时 degraded 空');
        // 命中：msd_acq_role=1（推广员）+ msd_acq_uid=18
        $s = snapOf(mkOrder(990969, 40, ['msd_acq_role' => 1, 'msd_acq_uid' => T_ROLE_UID]));
        same(1, count($s['distribute']['items']), 'msd_acq_role=1 items 数量');
        same(T_ROLE_UID, (int)$s['distribute']['items'][0]['uid'], 'msd_acq_role=1 item.uid');
        same(1200, centsOf($s['platform_fee']), 'msd_acq_role=1 platform_fee');
        // 命中：msd_acq_role=2（分销员）
        $s = snapOf(mkOrder(990969, 40, ['msd_acq_role' => 2, 'msd_acq_uid' => T_ROLE_UID]));
        same(1, count($s['distribute']['items']), 'msd_acq_role=2 items 数量');
        // 落空：distributor_uid=990919 无 salesman 绑定
        $s = snapOf(mkOrder(990969, 40, ['distributor_uid' => T_UID_NOROLE]));
        same('natural', $s['profit_line'], '落空 profit_line');
        same([], $s['distribute']['items'], '落空 items 空');
        same(2700, centsOf($s['platform_fee']), '落空 platform_fee=27');
        same(300, centsOf($s['merchant_gross']), '落空 merchant_gross=3');
        ok(in_array('auto_unmatched', $s['distribute']['degraded'], true), '落空 degraded 含 auto_unmatched');
        ok(in_array('auto_unmatched', $s['rate_snapshot']['degraded'], true), '落空 rate_snapshot degraded 含 auto_unmatched');
        // 落空：订单无任何归因
        $s = snapOf(mkOrder(990969, 40));
        same([], $s['distribute']['items'], '无归因 items 空');
        same(2700, centsOf($s['platform_fee']), '无归因 platform_fee=27');
        ok(in_array('auto_unmatched', $s['distribute']['degraded'], true), '无归因 degraded 含 auto_unmatched');
    });

    // ⑨ 幂等：真实落库 + 二次 settle
    check('⑨ 真实落库后二次 settle → skipped=true，order_profit 行数不增', function () {
        resetAssigns();
        resetBind();
        resetOrders([990970]);
        insAssign(40, 'salesman', 50, ['target_uid' => 0, 'target_name' => '', 'bind_mode' => 'auto']);
        $order = mkOrder(990970, 40, ['distributor_uid' => T_ROLE_UID]);
        $count0 = (int)Db::name('meishida_order_profit')->count();
        $r1 = settleSvc()->settle($order);
        same(true, $r1['created'] ?? null, '首次 created=true');
        same(false, $r1['skipped'] ?? null, '首次 skipped=false');
        ok((int)($r1['profit_id'] ?? 0) > 0, '首次返回 profit_id');
        same(1, (int)Db::name('meishida_order_profit')->count() - $count0, '落库 1 行');
        $row = Db::name('meishida_order_profit')->where('biz_key', 'o:990970')->find();
        ok(!empty($row), 'order_profit 行存在');
        same('natural', (string)$row['profit_line'], '行.profit_line');
        same('lines', (string)$row['rule_mode'], '行.rule_mode');
        same('lines', (string)$row['calc_version'], '行.calc_version');
        same('natural', (string)$row['line_status'], '行.line_status');
        same(1, (int)$row['line_type'], '行.line_type');
        same(0, (int)$row['distributor_uid'], '行.distributor_uid=0');
        near(0.0, (float)$row['distributor_fee'], '行.distributor_fee=0');
        same(1200, centsOf($row['platform_fee']), '行.platform_fee');
        same(300, centsOf($row['merchant_gross']), '行.merchant_gross');
        same(300, centsOf($row['merchant_amount']), '行.merchant_amount');
        same(3000, centsOf($row['profit_amount']), '行.profit_amount');
        same(1500, (int)(json_decode((string)$row['distribute_json'], true)['items'][0]['cents'] ?? -1), '行.distribute_json items[0].cents');
        $rs = json_decode((string)$row['rate_snapshot_json'], true);
        ok(is_array($rs) && ($rs['profit_line'] ?? '') === 'natural', '行.rate_snapshot_json 可解码');
        // 二次调用
        $r2 = settleSvc()->settle($order);
        same(true, $r2['skipped'] ?? null, '二次 skipped=true');
        same(false, $r2['created'] ?? null, '二次 created=false');
        same($count0 + 1, (int)Db::name('meishida_order_profit')->count(), '二次调用后行数不增');
        same((int)$r1['profit_id'], (int)($r2['existing']['profit_id'] ?? 0), '二次返回同一快照');
        same(1, (int)Db::name('meishida_order_profit')->where('order_id', 990970)->count(), 'order_id=990970 仅 1 行');
    });

    // ⑪ 联盟单真实落库 + 退款按 items 等比例回冲（全流程）
    check('⑪ 联盟单落库 bind_mer_id 列 + 退款按 items 等比例回冲（部分→全额 status=3）', function () {
        resetAssigns();
        resetBind();
        resetOrders([990971]);
        insAssign(41, 'salesman', 50, ['target_uid' => T_UID_A, 'target_name' => '张三']); // 干扰
        insBind(40, 1, date('Y-m-d H:i:s', strtotime('+12 months')), date('Y-m-d H:i:s'));
        $r = settleSvc()->settle(mkOrder(990971, 41));
        same(true, $r['created'] ?? null, '联盟单 created=true');
        $row = Db::name('meishida_order_profit')->where('biz_key', 'o:990971')->find();
        same('alliance', (string)$row['profit_line'], '行.profit_line=alliance');
        same(40, (int)$row['bind_mer_id'], '行.bind_mer_id=40');
        same('lines', (string)$row['calc_version'], '行.calc_version');
        same(1200, centsOf($row['platform_fee']), '行.platform_fee');
        same(300, centsOf($row['merchant_gross']), '行.merchant_gross=成交商户段');
        same(0, (int)$row['distributor_uid'], '行.distributor_uid=0');

        /** @var ProfitRefundReversalRepository $rev */
        $rev = app()->make(ProfitRefundReversalRepository::class);
        same(true, $rev->enabled(), '退款回冲在 profit.v4_enabled=1 下可用');

        // 部分退款 65/130 = 50%
        insRefund(990981, 990971, 40, 65);
        $one = $rev->reverseRefund(990971, 990981, ProfitRefundReversalRepository::SRC_COMMAND);
        same('reversed', $one['status'] ?? '', '部分退款 status=reversed');
        near(0.5, (float)($one['refund_ratio'] ?? 0), 'refund_ratio=0.5');
        same(3, (int)($one['item_count'] ?? 0), '部分退款冲正 3 段');
        near(-15.0, (float)($one['total_reversal'] ?? 0), '部分退款合计 -15.00');
        near(15.0, (float)($one['after_profit'] ?? 0), '部分退款后净额 15.00');
        $revRow = Db::name('meishida_profit_reversal')->where('order_id', 990971)->where('refund_order_id', 990981)->find();
        ok(!empty($revRow), 'eb_meishida_profit_reversal 落 1 行');
        $revItems = json_decode((string)$revRow['items_json'], true);
        $byKey = [];
        foreach ((array)$revItems as $it) {
            $byKey[$it['role_key']] = $it;
        }
        ok(isset($byKey['platform']), '冲正含 platform 段');
        ok(isset($byKey['bind_merchant']), '冲正含 bind_merchant 段');
        ok(isset($byKey['deal_merchant']), '冲正含 deal_merchant 段');
        near(-6.0, (float)$byKey['platform']['amount'], 'platform 冲 -6.00');
        near(-7.5, (float)$byKey['bind_merchant']['amount'], 'bind_merchant 冲 -7.50');
        same(40, (int)$byKey['bind_merchant']['mer_id'], 'bind_merchant.mer_id=40');
        near(-1.5, (float)$byKey['deal_merchant']['amount'], 'deal_merchant 冲 -1.50');
        same(41, (int)$byKey['deal_merchant']['mer_id'], 'deal_merchant.mer_id=41');
        // 同退款重复调用 → 幂等 skipped
        $dup = $rev->reverseRefund(990971, 990981, ProfitRefundReversalRepository::SRC_COMMAND);
        same('skipped', $dup['status'] ?? '', '重复退款 skipped');
        same(1, (int)Db::name('meishida_profit_reversal')->where('order_id', 990971)->count(), '重复退款不新增记录');
        // 第二次退款（剩余 65）→ 累计全额：净额归零，原快照 status=3
        insRefund(990982, 990971, 40, 65);
        $two = $rev->reverseRefund(990971, 990982, ProfitRefundReversalRepository::SRC_COMMAND);
        same('reversed', $two['status'] ?? '', '全额退款 status=reversed');
        near(0.0, (float)($two['after_profit'] ?? -1), '全额退款 after_profit=0');
        same(2, (int)Db::name('meishida_profit_reversal')->where('order_id', 990971)->count(), '累计 2 条冲正记录');
        $sumCents = 0;
        foreach (Db::name('meishida_profit_reversal')->where('order_id', 990971)->select()->toArray() as $rr) {
            foreach ((array)json_decode((string)$rr['items_json'], true) as $it) {
                $sumCents += centsOf($it['amount']);
            }
        }
        same(-3000, $sumCents, '两次冲正合计 = -30.00（净额归零）');
        $after = Db::name('meishida_order_profit')->where('biz_key', 'o:990971')->find();
        same(3, (int)$after['status'], '全额退款后快照 status=3（已冲正）');
        same(1200, centsOf($after['platform_fee']), '原快照金额不可变（platform_fee 仍 12）');
        same(3000, centsOf($after['profit_amount']), '原快照金额不可变（profit_amount 仍 30）');
        same(0, (int)Db::name('meishida_profit_snapshot_item')->where('order_id', 990971)->count(), '两线快照不写 snapshot_item（明细在 reversal.items_json）');
    });

    // ⑫ 自然单多对象真实落库 + 退款逐行回冲（role_key + uid 定位）
    check('⑫ 自然单 30%+20% 落库 + 退款按 items 回冲（role_key+uid 定位，平台吃舍入差）', function () {
        resetAssigns();
        resetBind();
        resetOrders([990972]);
        insAssign(40, 'salesman', 30, ['target_uid' => T_UID_A, 'target_name' => '张三', 'bind_mode' => 'search']);
        insAssign(40, 'factory', 20, ['target_uid' => T_UID_B, 'target_name' => '李四', 'bind_mode' => 'scan']);
        $r = settleSvc()->settle(mkOrder(990972, 40));
        same(true, $r['created'] ?? null, 'created=true');
        /** @var ProfitRefundReversalRepository $rev */
        $rev = app()->make(ProfitRefundReversalRepository::class);
        insRefund(990983, 990972, 40, 65); // 50%
        $one = $rev->reverseRefund(990972, 990983, ProfitRefundReversalRepository::SRC_COMMAND);
        same('reversed', $one['status'] ?? '', 'status=reversed');
        same(4, (int)($one['item_count'] ?? 0), '冲正 4 段（platform + salesman + factory + merchant）');
        near(-15.0, (float)($one['total_reversal'] ?? 0), '合计 -15.00');
        $revRow = Db::name('meishida_profit_reversal')->where('order_id', 990972)->where('refund_order_id', 990983)->find();
        $byKey = [];
        foreach ((array)json_decode((string)$revRow['items_json'], true) as $it) {
            $byKey[$it['role_key'] . '|' . (isset($it['uid']) ? $it['uid'] : ($it['subject_id'] ?? ''))] = $it;
        }
        ok(isset($byKey['salesman|' . T_UID_A]), '冲正按 role_key+uid 定位 salesman');
        near(-4.5, (float)$byKey['salesman|' . T_UID_A]['amount'], 'salesman 冲 -4.50');
        near(-3.0, (float)$byKey['factory|' . T_UID_B]['amount'], 'factory 冲 -3.00');
        near(-1.5, (float)$byKey['merchant|40']['amount'], 'merchant 冲 -1.50');
        near(-6.0, (float)$byKey['platform|0']['amount'], 'platform 冲 -6.00');
    });

    // ⑬ 展示读模型
    check('⑬ 展示读模型：新快照按 联盟内单/自然单 + items；旧快照展示不变', function () {
        /** @var ProfitDetailRepository $detailRepo */
        $detailRepo = app()->make(ProfitDetailRepository::class);
        // 自然单（990972：平台12 / salesman 9 / factory 6 / merchant 3）
        $res = $detailRepo->detail(990972, ['kind' => ProfitDetailRepository::ROLE_PLATFORM]);
        same(true, $res['ok'] ?? false, '自然单 detail ok');
        $d = $res['data'];
        same('natural', $d['profit_line'] ?? null, '自然单 profit_line');
        same('自然单', $d['line_type_text'] ?? null, '自然单 line_type_text');
        near(30.0, (float)$d['profit_amount'], '自然单 profit_amount');
        near(12.0, (float)$d['platform']['amount'], '自然单 platform.amount');
        near(40.0, (float)$d['platform']['rate'], '自然单 platform.rate=40（30+20 已分完中间池）');
        near(3.0, (float)$d['merchant']['amount'], '自然单 merchant.amount');
        $map = [];
        foreach ((array)$d['items'] as $it) {
            $map[$it['key']] = $it;
        }
        ok(isset($map['platform']), '明细含 platform 行');
        ok(isset($map['salesman']), '明细含 salesman 行');
        ok(isset($map['factory']), '明细含 factory 行');
        ok(isset($map['merchant']), '明细含 merchant 行');
        near(9.0, (float)$map['salesman']['amount'], 'salesman 行 9.00');
        same(T_UID_A, (int)$map['salesman']['uid'], 'salesman 行 uid');
        near(6.0, (float)$map['factory']['amount'], 'factory 行 6.00');
        same(true, $d['recon']['ok'] ?? false, '自然单 recon.ok');

        // 联盟内单（990971：bind 40=15 / deal 41=3 / platform 12）
        $res = $detailRepo->detail(990971, ['kind' => ProfitDetailRepository::ROLE_PLATFORM]);
        same(true, $res['ok'] ?? false, '联盟单 detail ok');
        $d = $res['data'];
        same('alliance', $d['profit_line'] ?? null, '联盟单 profit_line');
        same('联盟内单', $d['line_type_text'] ?? null, '联盟单 line_type_text');
        near(15.0, (float)($d['bind']['amount'] ?? -1), '联盟单 bind.amount=15');
        same(40, (int)($d['bind']['mer_id'] ?? 0), '联盟单 bind.mer_id=40');
        near(3.0, (float)($d['deal']['amount'] ?? -1), '联盟单 deal.amount=3');
        same(41, (int)($d['deal']['mer_id'] ?? 0), '联盟单 deal.mer_id=41');
        same(true, $d['recon']['ok'] ?? false, '联盟单 recon.ok');
        $badge = $detailRepo->merchantBadge(990971, 40);
        same(true, $badge['exists'], '绑定商户角标 exists');
        near(15.0, (float)$badge['amount'], '绑定商户角标金额=15');

        // 旧快照 990938（profit_line=''）：展示逻辑不变
        $res = $detailRepo->detail(990938, ['kind' => ProfitDetailRepository::ROLE_PLATFORM, 'can_view_test' => true]);
        same(true, $res['ok'] ?? false, '旧快照 detail ok');
        $d = $res['data'];
        same('', (string)($d['profit_line'] ?? ''), '旧快照 profit_line 仍为空');
        same(1, (int)$d['line_type'], '旧快照 line_type=1');
        same('品牌联盟线', (string)$d['line_type_text'], '旧快照 line_type_text 不变');
        same(0, (int)$d['split_type'], '旧快照 split_type=0');
        same('历史快照（旧规则）', (string)$d['split_type_text'], '旧快照 split_type_text 不变');
    });

    // ⑭ 负毛利
    check('⑭ 负毛利 → pending negative_profit，不分润', function () {
        resetAssigns();
        resetBind();
        insAssign(40, 'salesman', 50, ['target_uid' => T_UID_A, 'target_name' => '张三']);
        $s = snapOf(mkOrder(990973, 40, ['pay_price' => 90, 'cost' => 100]), ['gross_profit' => -10]);
        same('natural', $s['profit_line'], 'profit_line=natural');
        same(1, (int)$s['pending_verify'], 'pending_verify=1');
        same('negative_profit', (string)$s['pending_verify_reason'], 'pending_verify_reason=negative_profit');
        same(0, centsOf($s['platform_fee']), 'platform_fee=0');
        same(-1000, centsOf($s['merchant_gross']), 'merchant_gross=-10');
        same(-1000, centsOf($s['profit_amount']), 'profit_amount=-10');
        same([], $s['distribute']['items'], '不分润（items 空）');
        // S3-4：负毛利快照 rate 与金额一致（平台 0% / 商户 100%，不再沿用 90/10 或 40/10）
        same(0.0, (float)$s['platform_rate'], '负毛利 platform_rate=0');
        same(100.0, (float)$s['merchant_rate'], '负毛利 merchant_rate=100');
        same(0.0, (float)$s['distribute']['platform']['rate'], '负毛利 distribute.platform.rate=0');
        same(100.0, (float)$s['distribute']['merchant']['rate'], '负毛利 distribute.merchant.rate=100');
    });
    // ⑯ 兼容读取：ProfitLineRules::distributeLegs（批次/报表汇总口径：旧行列表不变，两线新结构合计=基数）
    check('⑯ distributeLegs：旧行列表口径不变；两线新结构 平台+各段合计=基数', function () {
        // 旧结构（对外合作线/ v2 行列表）
        $old = [['role_key' => 'platform', 'role_name' => '平台', 'amount' => 1.2, 'cents' => 120],
            ['role_key' => 'external_distributor', 'role_name' => '外部职人', 'amount' => 1.5, 'cents' => 150]];
        $legs = ProfitLineRules::distributeLegs($old);
        same(2, count($legs), '旧行列表行数');
        near(2.7, array_sum(array_column($legs, 'amount')), '旧行列表合计');
        near(1.2, (float)$legs[0]['amount'], '旧行列表 platform 金额');
        // 旧 v4 汇总结构 → 空（与改造前 0/0 口径一致）
        $v4 = ['calc_version' => 'v4', 'platform' => ['rate' => 20, 'fee' => 0.04], 'merchant' => ['rate' => 80, 'gross' => 0.14]];
        same([], ProfitLineRules::distributeLegs($v4), '旧 v4 汇总结构无分配行');
        // 两线自然单
        $natural = [
            'calc_version' => 'lines', 'profit_line' => 'natural',
            'items' => [
                ['role_key' => 'salesman', 'uid' => T_UID_A, 'name' => '张三', 'ratio' => 30, 'cents' => 900, 'amount' => 9.0, 'bind_mode' => 'search'],
                ['role_key' => 'factory', 'uid' => T_UID_B, 'name' => '李四', 'ratio' => 20, 'cents' => 600, 'amount' => 6.0, 'bind_mode' => 'scan'],
            ],
            'platform' => ['rate' => 40, 'cents' => 1200, 'amount' => 12.0],
            'merchant' => ['rate' => 10, 'cents' => 300, 'amount' => 3.0],
        ];
        $legs = ProfitLineRules::distributeLegs($natural);
        same(4, count($legs), '自然单 4 段');
        near(30.0, array_sum(array_column($legs, 'amount')), '自然单合计=基数30');
        // 两线联盟单（deal_merchant 与 merchant 同段，不重复计）
        $alliance = [
            'calc_version' => 'lines', 'profit_line' => 'alliance',
            'items' => [
                ['role_key' => 'bind_merchant', 'mer_id' => 40, 'name' => '', 'ratio' => 50, 'cents' => 1500, 'amount' => 15.0],
                ['role_key' => 'deal_merchant', 'mer_id' => 41, 'name' => '', 'ratio' => 10, 'cents' => 300, 'amount' => 3.0],
            ],
            'platform' => ['rate' => 40, 'cents' => 1200, 'amount' => 12.0],
            'merchant' => ['rate' => 10, 'cents' => 300, 'amount' => 3.0],
        ];
        $legs = ProfitLineRules::distributeLegs($alliance);
        same(3, count($legs), '联盟单 3 段（不重复计 merchant）');
        near(30.0, array_sum(array_column($legs, 'amount')), '联盟单合计=基数30');
    });

    // ⑰ Task 5：两线新快照入账（RoleIncomeRepository::creditBatch）+ 退款冲正（role_key + uid 独立成行）
    check('⑰ 两线快照入账：同 role_key 两 uid / 同 uid 多角色按 uid+role_key 落账；重复执行幂等；退款冲正各 uid 独立成行；联盟单不入个人账', function () {
        resetAssigns();
        resetBind();
        resetOrders([990974, 990975]);
        Db::name('store_refund_order')->whereIn('refund_order_id', [990984])->delete();
        Db::name('meishida_role_income')->whereIn('uid', [T_UID_A, T_UID_B])->delete();
        // 自然单基数 30：salesman 20% → uid A(6.00)；salesman 20% → uid B(6.00)（同 role_key 指向两个 uid，
        // 旧唯一键 uk_biz_role(biz_scope,role_key,source_type) 会把第二条吞掉）；
        // factory 10% → uid A(3.00)（同 uid 多角色）。平台 12.00 / 商户 3.00。
        insAssign(40, 'salesman', 20, ['target_uid' => T_UID_A, 'target_name' => '张三']);
        insAssign(40, 'salesman', 20, ['target_uid' => T_UID_B, 'target_name' => '李四']);
        insAssign(40, 'factory', 10, ['target_uid' => T_UID_A, 'target_name' => '张三']);
        $r = settleSvc()->settle(mkOrder(990974, 40));
        same(true, $r['created'] ?? null, '自然单 created=true');
        $snap = Db::name('meishida_order_profit')->where('biz_key', 'o:990974')->find();
        ok(!empty($snap), '990974 快照落库');
        $dist = json_decode((string)$snap['distribute_json'], true);
        same('lines', (string)($dist['calc_version'] ?? ''), '快照 calc_version=lines');
        $items = $dist['items'] ?? [];
        same(3, count($items), '快照 items 3 行');
        $itemCents = [];
        foreach ($items as $it) {
            $itemCents[$it['role_key'] . '|' . (int)$it['uid']] = (int)$it['cents'];
        }
        same(600, $itemCents['salesman|' . T_UID_A] ?? -1, '快照 item salesman→uid A 600 分');
        same(600, $itemCents['salesman|' . T_UID_B] ?? -1, '快照 item salesman→uid B 600 分（同 role_key 两 uid）');
        same(300, $itemCents['factory|' . T_UID_A] ?? -1, '快照 item factory→uid A 300 分');
        // 模拟批次确认：batch_id + status=2
        Db::name('meishida_order_profit')->where('id', (int)$snap['id'])->update([
            'batch_id' => 990974, 'batch_no' => 'T990974', 'status' => 2,
        ]);
        // 干扰：联盟内单（items 为 bind_merchant / deal_merchant 商户段，无 uid，不是个人收益）
        insBind(40, 1, date('Y-m-d H:i:s', strtotime('+12 months')), date('Y-m-d H:i:s'));
        $ra = settleSvc()->settle(mkOrder(990975, 41));
        same(true, $ra['created'] ?? null, '联盟单 created=true');
        $snapA = Db::name('meishida_order_profit')->where('biz_key', 'o:990975')->find();
        $distA = json_decode((string)$snapA['distribute_json'], true);
        same('alliance', (string)($distA['profit_line'] ?? ''), '联盟单 profit_line=alliance');
        Db::name('meishida_order_profit')->where('id', (int)$snapA['id'])->update([
            'batch_id' => 990974, 'batch_no' => 'T990974', 'status' => 2,
        ]);
        resetBind();

        /** @var RoleIncomeRepository $incomeRepo */
        $incomeRepo = app()->make(RoleIncomeRepository::class);
        $res = $incomeRepo->creditBatch(990974);
        same(3, (int)($res['credited'] ?? -1), '入账 3 笔（salesman 20%→uid A、salesman 20%→uid B、factory 10%→uid A；联盟单商户段不计）');
        same(0, (int)($res['unassigned'] ?? -1), '不产生 uid=0 待归属行');

        $logs = Db::name('meishida_role_income_log')->where('order_id', 990974)->where('source_type', 'profit')
            ->order('id asc')->select()->toArray();
        same(3, count($logs), 'role_income_log 落 3 行');
        $byKey = [];
        $scopes = [];
        foreach ($logs as $lg) {
            $byKey[$lg['role_key'] . '|' . (int)$lg['uid']] = round((float)$lg['amount'], 2);
            $scopes[(string)$lg['biz_scope']] = true;
        }
        same(['order:990974'], array_keys($scopes), '3 条入账同一 biz_scope=order:990974');
        near(6.0, $byKey['salesman|' . T_UID_A] ?? -1, 'salesman + uid A 入账 6.00');
        near(6.0, $byKey['salesman|' . T_UID_B] ?? -1, 'salesman + uid B 入账 6.00（同 biz_scope 同 role_key 第二 uid 独立成行）');
        near(3.0, $byKey['factory|' . T_UID_A] ?? -1, 'factory + uid A 入账 3.00（同 uid 多角色）');
        same(0, (int)Db::name('meishida_role_income_log')->where('order_id', 990975)->count(), '联盟单不产生个人入账行');

        // 账户表按 uid + role_key 分别累计
        $accAS = Db::name('meishida_role_income')->where('uid', T_UID_A)->where('role_key', 'salesman')->find();
        $accBS = Db::name('meishida_role_income')->where('uid', T_UID_B)->where('role_key', 'salesman')->find();
        $accAF = Db::name('meishida_role_income')->where('uid', T_UID_A)->where('role_key', 'factory')->find();
        ok(!empty($accAS) && !empty($accBS) && !empty($accAF), '账户分别入账：A/salesman、B/salesman、A/factory');
        near(6.0, (float)$accAS['income_amount'], 'uid A salesman 账户 6.00');
        near(6.0, (float)$accBS['income_amount'], 'uid B salesman 账户 6.00');
        near(3.0, (float)$accAF['income_amount'], 'uid A factory 账户 3.00');

        // 幂等：重复 creditBatch 不再入账
        $res2 = $incomeRepo->creditBatch(990974);
        same(0, (int)($res2['credited'] ?? -1), '重复 creditBatch credited=0');
        same(3, (int)Db::name('meishida_role_income_log')->where('order_id', 990974)->where('source_type', 'profit')->count(), '重复执行入账行数不增');

        // 退款 50%（65/130）→ role_income_log 冲正按 biz_scope + role_key + uid 各 uid 独立成行
        /** @var ProfitRefundReversalRepository $rev */
        $rev = app()->make(ProfitRefundReversalRepository::class);
        insRefund(990984, 990974, 40, 65);
        $revRes = $rev->reverseRefund(990974, 990984, ProfitRefundReversalRepository::SRC_COMMAND);
        same('reversed', $revRes['status'] ?? '', '退款冲正 status=reversed');
        same(3, (int)($revRes['role_income_adjust']['logs'] ?? -1), '角色收益冲正 3 行（salesman→A / salesman→B / factory→A）');
        $revLogs = Db::name('meishida_role_income_log')->where('order_id', 990974)
            ->where('source_type', 'profit_reversal')->order('id asc')->select()->toArray();
        same(3, count($revLogs), 'role_income_log 落 3 条冲正行');
        $revByKey = [];
        foreach ($revLogs as $rl) {
            same('rv:990974:990984', (string)$rl['biz_scope'], '冲正行 biz_scope=rv:990974:990984');
            $revByKey[$rl['role_key'] . '|' . (int)$rl['uid']] = round((float)$rl['amount'], 2);
        }
        $salesmanRev = 0;
        foreach (array_keys($revByKey) as $k) {
            if (strpos((string)$k, 'salesman|') === 0) $salesmanRev++;
        }
        same(2, $salesmanRev, '同 role_key=salesman 冲正 2 条独立成行（uid A / uid B，未被旧 biz_scope+role_key 去重吞掉）');
        near(-3.0, $revByKey['salesman|' . T_UID_A] ?? 0, 'salesman + uid A 冲 -3.00');
        near(-3.0, $revByKey['salesman|' . T_UID_B] ?? 0, 'salesman + uid B 冲 -3.00');
        near(-1.5, $revByKey['factory|' . T_UID_A] ?? 0, 'factory + uid A 冲 -1.50');
        // 冲正后账户：6.00 − 3.00 = 3.00 / 6.00 − 3.00 = 3.00 / 3.00 − 1.50 = 1.50
        near(3.0, (float)Db::name('meishida_role_income')->where('uid', T_UID_A)->where('role_key', 'salesman')->value('income_amount'), 'uid A salesman 账户冲正后 3.00');
        near(3.0, (float)Db::name('meishida_role_income')->where('uid', T_UID_B)->where('role_key', 'salesman')->value('income_amount'), 'uid B salesman 账户冲正后 3.00');
        near(1.5, (float)Db::name('meishida_role_income')->where('uid', T_UID_A)->where('role_key', 'factory')->value('income_amount'), 'uid A factory 账户冲正后 1.50');
    });

    // ⑱ W1-A 结算兜底：DB 不一致 Σratio>50 → 逐条封顶到 50、标 cap_clamped、平台段绝不为负
    check('⑱ W1-A 结算兜底：生效行 50+50 直接落库 → 封顶 50、degraded 含 cap_clamped、platform ≥ 0', function () {
        resetAssigns();
        resetBind();
        insAssign(40, 'salesman', 50, ['target_uid' => T_UID_A, 'target_name' => '张三']);
        insAssign(40, 'factory', 50, ['target_uid' => T_UID_B, 'target_name' => '李四']);
        $s = snapOf(mkOrder(990976, 40));
        same('natural', $s['profit_line'], 'profit_line');
        same(1200, centsOf($s['platform_fee']), 'platform_fee=12.00（非负）');
        same(300, centsOf($s['merchant_gross']), 'merchant_gross=3.00');
        $items = $s['distribute']['items'];
        same(1, count($items), '超限后只保留第一条封顶对象（第二条截断）');
        same(T_UID_A, (int)$items[0]['uid'], '保留先出现对象 uid A');
        same(1500, (int)$items[0]['cents'], '第一条 50% = 15.00');
        ok(in_array('cap_clamped', $s['distribute']['degraded'], true), 'distribute.degraded 含 cap_clamped');
        ok(in_array('cap_clamped', $s['rate_snapshot']['degraded'], true), 'rate_snapshot.degraded 含 cap_clamped');
        ok(centsOf($s['platform_fee']) >= 0, 'platform_fee ≥ 0');
        $sum = centsOf($s['platform_fee']) + centsOf($s['merchant_gross']);
        foreach ($items as $it) {
            $sum += (int)$it['cents'];
        }
        same(3000, $sum, '恒等式：platform + merchant + Σitems = 基数 30.00');
        resetAssigns();
    });

    // ⑲ W1-B 同 role_key+同 uid 多行（历史/异常数据）→ 结算聚合成一条、入账唯一、退款冲正不发散
    check('⑲ W1-B 同 role_key+uid 两行（20+20）聚合为一条 40% + 同 uid 不同角色逐条入账；退款冲正后账户不为负', function () {
        resetAssigns();
        resetBind();
        resetOrders([990977]);
        Db::name('store_refund_order')->whereIn('refund_order_id', [990985])->delete();
        Db::name('meishida_role_income')->whereIn('uid', [T_UID_A, T_UID_B])->delete();
        // 直接落库两条 salesman→uid A（模拟历史遗留重复数据，绕过建单查重）
        insAssign(40, 'salesman', 20, ['target_uid' => T_UID_A, 'target_name' => '张三']);
        insAssign(40, 'salesman', 20, ['target_uid' => T_UID_A, 'target_name' => '张三']);
        // 同一 uid 不同角色（factory）→ 允许并逐条入账
        insAssign(40, 'factory', 10, ['target_uid' => T_UID_A, 'target_name' => '张三']);
        $r = settleSvc()->settle(mkOrder(990977, 40));
        same(true, $r['created'] ?? null, 'created=true');
        $snap = Db::name('meishida_order_profit')->where('biz_key', 'o:990977')->find();
        $dist = json_decode((string)$snap['distribute_json'], true);
        $items = $dist['items'] ?? [];
        same(2, count($items), '聚合后 items 2 条（salesman|A 1 条 + factory|A 1 条）');
        $byKey = [];
        foreach ($items as $it) {
            $k = $it['role_key'] . '|' . (int)$it['uid'];
            ok(!isset($byKey[$k]), '快照 items role_key+uid 唯一：' . $k);
            $byKey[$k] = $it;
        }
        near(40.0, (float)$byKey['salesman|' . T_UID_A]['ratio'], 'salesman|A 聚合比例 20+20=40');
        same(1200, (int)$byKey['salesman|' . T_UID_A]['cents'], 'salesman|A 聚合分 1200');
        near(10.0, (float)$byKey['factory|' . T_UID_A]['ratio'], 'factory|A 比例 10');
        same(300, (int)$byKey['factory|' . T_UID_A]['cents'], 'factory|A 分 300');
        same(1200, centsOf($snap['platform_fee']), 'platform_fee=12.00');
        same(300, centsOf($snap['merchant_gross']), 'merchant_gross=3.00');
        same('', (string)($snap['degraded_reason'] ?? ''), '合法数据无降级标记');
        // 入账：2 条唯一日志，Σ = 快照 items 合计 15.00
        Db::name('meishida_order_profit')->where('id', (int)$snap['id'])->update([
            'batch_id' => 990977, 'batch_no' => 'T990977', 'status' => 2,
        ]);
        /** @var RoleIncomeRepository $incomeRepo */
        $incomeRepo = app()->make(RoleIncomeRepository::class);
        $res = $incomeRepo->creditBatch(990977);
        same(2, (int)($res['credited'] ?? -1), '入账 2 笔（salesman|A 聚合 12.00 + factory|A 3.00）');
        near(15.0, (float)($res['amount'] ?? -1), '入账合计 15.00 = Σitems.cents');
        near(12.0, (float)Db::name('meishida_role_income')->where('uid', T_UID_A)->where('role_key', 'salesman')->value('income_amount'), 'uid A salesman 账户 12.00（只入一次，不被吞）');
        near(3.0, (float)Db::name('meishida_role_income')->where('uid', T_UID_A)->where('role_key', 'factory')->value('income_amount'), 'uid A factory 账户 3.00（同 uid 不同角色照发）');
        // 50% 退款 → 冲正与入账同口径（salesman|A -6.00 / factory|A -1.50），账户 6.00 / 1.50 不倒挂
        /** @var ProfitRefundReversalRepository $rev */
        $rev = app()->make(ProfitRefundReversalRepository::class);
        insRefund(990985, 990977, 40, 65);
        $revRes = $rev->reverseRefund(990977, 990985, ProfitRefundReversalRepository::SRC_COMMAND);
        same('reversed', $revRes['status'] ?? '', '退款冲正 status=reversed');
        same(2, (int)($revRes['role_income_adjust']['logs'] ?? -1), '角色收益冲正 2 行');
        near(6.0, (float)Db::name('meishida_role_income')->where('uid', T_UID_A)->where('role_key', 'salesman')->value('income_amount'), '退款 50% 后 uid A salesman 账户 6.00（不为负）');
        near(1.5, (float)Db::name('meishida_role_income')->where('uid', T_UID_A)->where('role_key', 'factory')->value('income_amount'), '退款 50% 后 uid A factory 账户 1.50');
        $revRow = Db::name('meishida_profit_reversal')->where('order_id', 990977)->where('refund_order_id', 990985)->find();
        $revItems = json_decode((string)$revRow['items_json'], true);
        $rByKey = [];
        foreach ((array)$revItems as $it) {
            $rByKey[$it['role_key'] . '|' . (int)($it['uid'] ?? 0)] = (float)$it['amount'];
        }
        near(-6.0, $rByKey['salesman|' . T_UID_A] ?? 0, '冲正 salesman|A -6.00');
        near(-1.5, $rByKey['factory|' . T_UID_A] ?? 0, '冲正 factory|A -1.50');
        resetAssigns();
        resetBind();
    });

    // ⑳ W1-B 建单查重：auto+auto 同角色拒绝；auto+search 同角色拒绝；不同角色 auto 允许
    check('⑳ W1-B 查重：auto+auto 同角色拒 / auto+search 同角色拒 / 不同角色 auto 允许', function () {
        resetAssigns();
        resetBind();
        /** @var ProfitAssignService $svc */
        $svc = app()->make(ProfitAssignService::class);
        $a = $svc->createByPlatform(40, 1, ['role_key' => 'salesman', 'bind_mode' => 'auto', 'ratio' => 20, 'remark' => 'settle-test']);
        ok((int)($a['id'] ?? 0) > 0 && (int)$a['status'] === 2, 'auto salesman 20 建成功并生效');
        $e1 = '';
        try {
            $svc->createByPlatform(40, 1, ['role_key' => 'salesman', 'bind_mode' => 'auto', 'ratio' => 10, 'remark' => 'settle-test']);
        } catch (\Throwable $e) {
            $e1 = $e->getMessage();
        }
        same(ProfitAssignService::MSG_ROLE_TAKEN, $e1, 'auto+auto 同角色拒绝文案');
        $e2 = '';
        try {
            $svc->submitByMerchant(40, 1, ['role_key' => 'salesman', 'bind_mode' => 'search', 'target_uid' => 18, 'ratio' => 10, 'remark' => 'settle-test']);
        } catch (\Throwable $e) {
            $e2 = $e->getMessage();
        }
        same(ProfitAssignService::MSG_ROLE_TAKEN, $e2, 'auto+search 同角色同对象拒绝文案');
        $b = $svc->createByPlatform(40, 1, ['role_key' => 'factory', 'bind_mode' => 'auto', 'ratio' => 10, 'remark' => 'settle-test']);
        ok((int)($b['id'] ?? 0) > 0, '不同角色 factory auto 10 允许（按角色分别设置）');
        resetAssigns();
    });
} catch (\Throwable $e) {
    $GLOBALS['fail']++;
    $GLOBALS['failures'][] = 'SETUP/ABORT: ' . $e->getMessage();
    echo 'FAIL  SETUP/ABORT: ' . $e->getMessage() . "\n";
} finally {
    // ⑮ 清理 + 基线回读
    $cleanupError = '';
    try {
        cleanupAll();
    } catch (\Throwable $e) {
        $cleanupError = $e->getMessage();
    }
    check('⑮ 清理后回到基线（测试行全部删除）', function () use ($base, $cleanupError) {
        if ($cleanupError !== '') {
            throw new RuntimeException('cleanup 异常: ' . $cleanupError);
        }
        $now = baselineCounts();
        foreach ($base as $k => $v) {
            same($v, $now[$k], '基线 ' . $k);
        }
        same(0, (int)Db::name('meishida_profit_assign')->where('remark', 'settle-test')->count(), 'settle-test 设置行=0');
        same(0, (int)Db::name('meishida_order_profit')->whereIn('order_id', T_ORDERS)->count(), '测试单 order_profit=0');
        same(0, (int)Db::name('meishida_profit_shop_bind')->where('buyer_uid', T_BUYER)->count(), '测试买家 bind=0');
        same(0, (int)Db::name('meishida_profit_reversal')->whereIn('order_id', T_ORDERS)->count(), '测试单 reversal=0');
        same(0, (int)Db::name('meishida_profit_snapshot_item')->whereIn('order_id', T_ORDERS)->count(), '测试单 snapshot_item=0');
        same(0, (int)Db::name('store_refund_order')->whereIn('refund_order_id', T_REFUNDS)->count(), '测试退款单=0');
        same(0, (int)Db::name('meishida_role_income_log')->whereIn('order_id', T_ORDERS)->count(), '测试单 role_income_log=0');
        // 额外回显：历史 profit_line='' 行数
        $blank = (int)Db::name('meishida_order_profit')->where('profit_line', '')->count();
        echo "INFO  after cleanup: profit_total={$now['profit_total']} profit_blank={$blank} assign={$now['assign_total']} bind={$now['bind_total']} snap_items={$now['snap_total']} reversals={$now['reversal_total']}\n";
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
