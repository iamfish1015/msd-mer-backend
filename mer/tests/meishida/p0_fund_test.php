<?php
// +----------------------------------------------------------------------
// | 每食达：P0 资金类修复单测（A1 0元单保护 / B1 售后退款闭环 / C1 入口）
// | 批次：2026-12-13 资金类 P0
// +----------------------------------------------------------------------
// | 覆盖：
// |  A1-1  0 元单支付请求 → 生成「待确认」单，订单保持未支付（不再直接 paySuccess）
// |  A1-2  同一 0 元单重复提交 → 确认单幂等（同一条，不重复插入）
// |  A1-3  平台确认 → 走原 paySuccess：组单/子单 paid=1，确认单置已确认
// |  A1-4  已确认重复调用 → already_confirmed=true，不重复触发支付成功
// |  A1-5  非 0 元单调用 0 元确认仓库 → 被拒绝（保护不误伤正常单）
// |  A1-6  平台拒绝 → 确认单已拒绝 + 未支付订单被取消
// |  B1-1  售后申请 → 审核同意 → 调用退款服务（本地退款单落库 + 失败置 -1 + 告警）
// |  B1-2  同一售后单重复同意 → 拒绝（不二次退款）
// |  B1-3  同 request_id 重复发起退款 → 幂等命中（不新增退款单）
// |  B1-4  退款金额 > 订单实付 → 拒绝（不落退款单）
// |  B1-5  退款失败重试 → 新一轮退款单（新单号），attempts+1
// |  B1-6  微信退款通知回写 → 退款单 status=3 + 售后退款状态=已退款 + 订单全额退款 status=-1
// |  B1-7  退款通知重复回放 → 幂等（already=true，不重复冲销/改状态）
// |  B1-8  已退款后再重试 → 拒绝
// |  B1-9  非微信渠道同意 → 生成占位退款单（status=0 需人工退款），不误调微信
// |  B1-10 平台售后列表/统计：待审核/已同意/退款失败筛选口径正确
// |
// | 运行（测试容器 crmeb-mer-test + 测试库 simadongpin_mer_test）：
// |   docker cp tests/meishida/p0_fund_test.php crmeb-mer-test:/var/www/tests/meishida/
// |   docker exec crmeb-mer-test php /var/www/tests/meishida/p0_fund_test.php
// | 安全：库名不含 _test 且未带 --allow-prod 时拒绝执行；finally 清理全部测试行。
// +----------------------------------------------------------------------

require __DIR__ . '/../../vendor/autoload.php';

$app = new \think\App();
$app->initialize();

use app\common\repositories\meishida\AfterSaleRepository;
use app\common\repositories\meishida\MeishidaZeroPayRepository;
use app\common\repositories\store\order\StoreGroupOrderRepository;
use app\common\services\pay\B2bRefundService;
use think\facade\Db;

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
    if (!$cond) throw new RuntimeException($msg);
}

function same($expected, $actual, string $msg): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($msg . '，期望=' . var_export($expected, true) . '，实际=' . var_export($actual, true));
    }
}

function throws(callable $fn, string $needle, string $msg): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if (strpos($e->getMessage(), $needle) === false) {
            throw new RuntimeException($msg . '，异常信息不含「' . $needle . '」：' . $e->getMessage());
        }
        return;
    }
    throw new RuntimeException($msg . '，但未抛出异常');
}

// ---------------------------------------------------------------------
// 0. 环境安全闸门
// ---------------------------------------------------------------------
try {
    $row = Db::query('SELECT DATABASE() AS db');
    $dbName = (string)($row[0]['db'] ?? '');
} catch (\Throwable $e) {
    $dbName = '';
}
if (strpos($dbName, '_test') === false && !in_array('--allow-prod', $argv, true)) {
    fwrite(STDERR, "SAFETY: 当前库 {$dbName} 不是测试库（名称不含 _test），拒绝写入测试数据。\n");
    exit(2);
}
$PREFIX = (string)config('database.connections.mysql.prefix');
if ($PREFIX === '') $PREFIX = 'eb_';
echo "DB={$dbName} PREFIX={$PREFIX}\n";

$STAMP = date('YmdHis') . random_int(1000, 9999);
$PFX = 'TST' . $STAMP;
$GLOBALS['PFX'] = $PFX;
$SN_ZERO_GROUP = $PFX . 'ZG';
$SN_ZERO_ORDER = $PFX . 'ZO';
$SN_B1_GROUP = $PFX . 'RG';
$SN_B1_ORDER = $PFX . 'RO';
$SN_NW_GROUP = $PFX . 'NG';
$SN_NW_ORDER = $PFX . 'NO';

$cleanup = [
    'group_order_ids' => [], 'order_ids' => [], 'after_sale_ids' => [], 'zero_pay_ids' => [],
    'refund_order_ids' => [], 'alert_tables_created' => false, 'alert_existed' => false,
];
$GLOBALS['cleanup'] = &$cleanup;

/** 全表列名（按前缀） */
function tableCols(string $table): array
{
    global $PREFIX;
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    $rows = Db::query('SHOW COLUMNS FROM `' . $PREFIX . $table . '`');
    $cols = array_map(function ($r) { return (string)$r['Field']; }, $rows);
    return $cache[$table] = $cols;
}

function quoteVal($v): string
{
    if ($v === null) return 'NULL';
    return "'" . addslashes((string)$v) . "'";
}

/**
 * 克隆一行（同表 copy-with-overrides），返回新主键
 */
function cloneRow(string $table, string $pk, array $where, array $overrides): int
{
    $cols = tableCols($table);
    $insertCols = array_values(array_diff($cols, [$pk]));
    $selects = [];
    foreach ($insertCols as $c) {
        if (array_key_exists($c, $overrides)) {
            $selects[] = quoteVal($overrides[$c]);
        } else {
            $selects[] = '`' . $c . '`';
        }
    }
    $w = [];
    foreach ($where as $k => $v) {
        $w[] = '`' . $k . '` = ' . quoteVal($v);
    }
    global $PREFIX;
    $sql = 'INSERT INTO `' . $PREFIX . $table . '` (`' . implode('`,`', $insertCols) . '`) SELECT '
        . implode(',', $selects) . ' FROM `' . $PREFIX . $table . '` WHERE ' . implode(' AND ', $w) . ' LIMIT 1';
    Db::execute($sql);
    $r = Db::query('SELECT LAST_INSERT_ID() AS id');
    return (int)($r[0]['id'] ?? 0);
}

/** 克隆订单 + 商品行（多行） */
function cloneOrderFixture(string $groupSn, string $orderSn, array $groupOverride, array $orderOverride): array
{
    global $PREFIX;
    global $cleanup;
    // 源：测试库已有「组单存在 + 有商品行」的已支付订单（复制全字段保证 paySuccess 关系完整）
    $src = Db::query('SELECT o.order_id, o.group_order_id FROM `' . $PREFIX . 'store_order` o
        JOIN `' . $PREFIX . 'store_group_order` g ON g.group_order_id = o.group_order_id
        WHERE o.paid = 1 AND EXISTS (SELECT 1 FROM `' . $PREFIX . 'store_order_product` p WHERE p.order_id = o.order_id)
        ORDER BY o.order_id DESC LIMIT 1');
    if (!$src) throw new RuntimeException('测试库缺少「组单+商品行」已支付订单夹具');
    $srcOrder = ['order_id' => (int)$src[0]['order_id'], 'group_order_id' => (int)$src[0]['group_order_id']];
    $srcGroupId = (int)$srcOrder['group_order_id'];
    $srcGroup = Db::name('store_group_order')->where('group_order_id', $srcGroupId)->find();
    if (!$srcGroup) throw new RuntimeException('测试库缺少组单夹具');
    // paySuccess 会读 orderProduct.product.type：把商品行指向一个真实存在的商品
    $validProduct = Db::name('store_product')->field('product_id')->order('product_id DESC')->find();
    if (!$validProduct) throw new RuntimeException('测试库缺少商品夹具');

    $now = date('Y-m-d H:i:s');
    $newGroupId = cloneRow('store_group_order', 'group_order_id', ['group_order_id' => $srcGroupId], array_merge([
        'group_order_sn' => $groupSn,
        'paid' => 0,
        'pay_price' => '0.00',
        'pay_time' => null,
        'is_del' => 0,
        'create_time' => $now,
        'update_time' => $now,
    ], $groupOverride));

    $srcOrders = Db::name('store_order')->where('order_id', $srcOrder['order_id'])
        ->order('order_id ASC')->select()->toArray();
    if (!$srcOrders) throw new RuntimeException('源组单缺少子单');
    $newOrderIds = [];
    $i = 0;
    foreach ($srcOrders as $src) {
        $i++;
        $newOrderId = cloneRow('store_order', 'order_id', ['order_id' => (int)$src['order_id']], array_merge([
            'order_sn' => $i === 1 ? $orderSn : $orderSn . 'S' . $i,
            'group_order_id' => $newGroupId,
            'paid' => 0,
            'pay_price' => '0.00',
            'status' => 0,
            'pay_time' => null,
            'verify_time' => null,
            'is_del' => 0,
            'transaction_id' => '',
            'create_time' => $now,
            'update_time' => $now,
        ], $orderOverride));
        $newOrderIds[] = $newOrderId;
        // 商品行克隆（paySuccess 依赖 orderProduct.product 关系）
        $srcProducts = Db::name('store_order_product')->where('order_id', (int)$src['order_id'])->select()->toArray();
        foreach ($srcProducts as $p) {
            $productOverrides = ['order_id' => $newOrderId];
            if (in_array('order_sn', tableCols('store_order_product'), true)) {
                $productOverrides['order_sn'] = $i === 1 ? $orderSn : $orderSn . 'S' . $i;
            }
            $productOverrides['product_id'] = (int)$validProduct['product_id'];
            $newPid = cloneRow('store_order_product', 'order_product_id', ['order_product_id' => (int)$p['order_product_id']], $productOverrides);
            $cleanup['order_product_ids'][] = $newPid;
        }
    }
    return ['group_id' => $newGroupId, 'order_ids' => $newOrderIds];
}

function cleanupTestData(): void
{
    global $cleanup, $PFX, $PREFIX, $dbName;
    try {
        foreach (['group_order_ids', 'order_ids'] as $k) {
            if ($cleanup[$k]) {
                $col = $k === 'group_order_ids' ? 'group_order_id' : 'order_id';
                $table = $k === 'group_order_ids' ? 'store_group_order' : 'store_order';
                Db::name($table)->whereIn($col, $cleanup[$k])->delete(true);
            }
        }
        if (!empty($cleanup['order_ids'])) {
            Db::name('store_order_product')->whereIn('order_id', $cleanup['order_ids'])->delete(true);
            Db::name('store_order_status')->whereIn('order_id', $cleanup['order_ids'])->delete(true);
            try {
                Db::name('meishida_order_profit')->whereIn('order_id', $cleanup['order_ids'])->delete(true);
            } catch (\Throwable $e) {}
        }
        if (!empty($cleanup['after_sale_ids'])) {
            Db::name('meishida_after_sale')->whereIn('id', $cleanup['after_sale_ids'])->delete(true);
        }
        if (!empty($cleanup['zero_pay_ids'])) {
            try { Db::name('meishida_zero_pay')->whereIn('id', $cleanup['zero_pay_ids'])->delete(true); } catch (\Throwable $e) {}
        }
        if (!empty($cleanup['refund_order_ids'])) {
            Db::name('store_refund_status')->whereIn('refund_order_id', $cleanup['refund_order_ids'])->delete(true);
            Db::name('store_refund_product')->whereIn('refund_order_id', $cleanup['refund_order_ids'])->delete(true);
            Db::name('store_refund_order')->whereIn('refund_order_id', $cleanup['refund_order_ids'])->delete(true);
        }
        // 告警：本脚本出的告警（out_trade_no 前缀 TST）
        if (!$cleanup['alert_tables_created'] && !$cleanup['alert_existed']) {
            // 未创建告警表则无需清理
        }
        try {
            Db::execute('DELETE FROM `' . $PREFIX . 'meishida_pay_alert` WHERE `out_trade_no` LIKE ?', [$PFX . '%']);
            Db::execute('DELETE FROM `' . $PREFIX . 'meishida_pay_alert_log` WHERE `out_trade_no` LIKE ?', [$PFX . '%']);
        } catch (\Throwable $e) {}
        if ($cleanup['alert_tables_created']) {
            try { Db::execute('DROP TABLE IF EXISTS `' . $PREFIX . 'meishida_pay_alert_log`'); } catch (\Throwable $e) {}
            try { Db::execute('DROP TABLE IF EXISTS `' . $PREFIX . 'meishida_pay_alert`'); } catch (\Throwable $e) {}
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, 'cleanup warn: ' . $e->getMessage() . "\n");
    }
}

/** 测试库可能未部署告警表：按生产 DDL 临时建表（脚本结束删除） */
function ensureAlertTables(): void
{
    global $cleanup, $PREFIX;
    try {
        Db::query('SELECT 1 FROM `' . $PREFIX . 'meishida_pay_alert` LIMIT 1');
        $cleanup['alert_existed'] = true;
        return;
    } catch (\Throwable $e) {
    }
    Db::execute("CREATE TABLE IF NOT EXISTS `" . $PREFIX . "meishida_pay_alert` (
      `alert_id` bigint unsigned NOT NULL AUTO_INCREMENT, `alert_key` varchar(96) NOT NULL DEFAULT '',
      `out_trade_no` varchar(64) NOT NULL DEFAULT '', `biz_type` varchar(16) NOT NULL DEFAULT '',
      `alert_type` varchar(40) NOT NULL DEFAULT '', `reason` varchar(64) NOT NULL DEFAULT '',
      `errmsg` varchar(500) NOT NULL DEFAULT '', `last_event` varchar(32) NOT NULL DEFAULT '',
      `last_pay_status` varchar(32) NOT NULL DEFAULT '', `fail_count` int unsigned NOT NULL DEFAULT 0,
      `consec_fail` int unsigned NOT NULL DEFAULT 0, `status` tinyint NOT NULL DEFAULT 0,
      `first_fail_time` datetime DEFAULT NULL, `last_fail_time` datetime DEFAULT NULL,
      `last_success_time` datetime DEFAULT NULL, `handled_by` int unsigned NOT NULL DEFAULT 0,
      `handled_time` datetime DEFAULT NULL, `remark` varchar(255) NOT NULL DEFAULT '',
      `create_time` datetime DEFAULT NULL, `update_time` datetime DEFAULT NULL,
      PRIMARY KEY (`alert_id`), UNIQUE KEY `uk_alert_key` (`alert_key`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    Db::execute("CREATE TABLE IF NOT EXISTS `" . $PREFIX . "meishida_pay_alert_log` (
      `log_id` bigint unsigned NOT NULL AUTO_INCREMENT, `alert_id` bigint unsigned NOT NULL DEFAULT 0,
      `alert_key` varchar(96) NOT NULL DEFAULT '', `out_trade_no` varchar(64) NOT NULL DEFAULT '',
      `alert_type` varchar(40) NOT NULL DEFAULT '', `reason` varchar(64) NOT NULL DEFAULT '',
      `errmsg` varchar(500) NOT NULL DEFAULT '', `event` varchar(32) NOT NULL DEFAULT '',
      `pay_status` varchar(32) NOT NULL DEFAULT '', `fingerprint` char(32) NOT NULL DEFAULT '',
      `retry_count` int unsigned NOT NULL DEFAULT 0, `raw_tail` varchar(1000) NOT NULL DEFAULT '',
      `request_ip` varchar(64) NOT NULL DEFAULT '', `create_time` datetime DEFAULT NULL,
      `update_time` datetime DEFAULT NULL, PRIMARY KEY (`log_id`), UNIQUE KEY `uk_fingerprint` (`fingerprint`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $cleanup['alert_tables_created'] = true;
}

// ---------------------------------------------------------------------
// 主流程
// ---------------------------------------------------------------------
try {
    // 1) 建表检查：本次 DDL 必须先执行（零元确认表 + 售后退款列）
    check('S0 本次 DDL 已执行（eb_meishida_zero_pay + after_sale.refund_status）', function () {
        $t = Db::query("SHOW TABLES LIKE 'eb_meishida_zero_pay'");
        ok(count($t) > 0, '缺少 eb_meishida_zero_pay 表，请先执行 msd_p0_fund_20261213.sql');
        $cols = tableCols('meishida_after_sale');
        foreach (['refund_order_id', 'refund_order_sn', 'refund_status', 'refund_fail_reason', 'refund_attempts', 'refund_time'] as $c) {
            ok(in_array($c, $cols, true), 'eb_meishida_after_sale 缺少列 ' . $c . '，请先执行 DDL');
        }
    });

    ensureAlertTables();
    /** @var MeishidaZeroPayRepository $zeroRepo */
    $zeroRepo = $app->make(MeishidaZeroPayRepository::class);
    /** @var AfterSaleRepository $afterSaleRepo */
    $afterSaleRepo = $app->make(AfterSaleRepository::class);
    /** @var B2bRefundService $refundService */
    $refundService = $app->make(B2bRefundService::class);
    /** @var StoreGroupOrderRepository $groupRepo */
    $groupRepo = $app->make(StoreGroupOrderRepository::class);

    // -----------------------------------------------------------------
    // A1 0 元单保护
    // -----------------------------------------------------------------
    $zeroFix = cloneOrderFixture($SN_ZERO_GROUP, $SN_ZERO_ORDER, [], []);
    $cleanup['group_order_ids'][] = $zeroFix['group_id'];
    $cleanup['order_ids'] = array_merge($cleanup['order_ids'], $zeroFix['order_ids']);
    $zeroOrderId = $zeroFix['order_ids'][0];

    $zeroId = 0;
    check('A1-1 0 元单支付请求 → 生成待确认单，订单保持未支付', function () use ($zeroFix, $zeroRepo, &$zeroId) {
        global $cleanup;
        $group = app()->make(StoreGroupOrderRepository::class)->getWhere(['group_order_id' => $zeroFix['group_id']]);
        ok($group !== null, '组单夹具不存在');
        $row = $zeroRepo->createPending($group);
        $zeroId = (int)$row['id'];
        $cleanup['zero_pay_ids'][] = $zeroId;
        same(MeishidaZeroPayRepository::ST_WAIT, (int)$row['status'], '确认单初始状态应为待确认');
        same(1, (int)$row['created'], '首次应新建确认单');
        $g = Db::name('store_group_order')->where('group_order_id', $zeroFix['group_id'])->find();
        same(0, (int)$g['paid'], '订单不应被置已支付');
        ok(empty($g['pay_time']), '订单不应有支付时间');
        $o = Db::name('store_order')->where('order_id', $zeroFix['order_ids'][0])->find();
        same(0, (int)$o['paid'], '子单不应被置已支付');
    });

    check('A1-2 同一 0 元单重复提交 → 确认单幂等（同一条）', function () use ($zeroFix, $zeroRepo, $zeroId) {
        $group = app()->make(StoreGroupOrderRepository::class)->getWhere(['group_order_id' => $zeroFix['group_id']]);
        $row = $zeroRepo->createPending($group);
        same($zeroId, (int)$row['id'], '应返回同一确认单');
        same(0, (int)$row['created'], '不应重复创建');
    });

    check('A1-5 非 0 元单调用 0 元确认仓库 → 被拒绝', function () use ($groupRepo, $zeroRepo) {
        global $cleanup, $SN_ZERO_GROUP, $SN_NW_ORDER;
        // 造一个未支付但实付 5.00 元的组单：0 元确认仓库必须拒绝（保护不误伤正常单）
        $fix = cloneOrderFixture($SN_ZERO_GROUP . 'P', $SN_NW_ORDER . 'P', [
            'pay_price' => '5.00',
        ], [
            'pay_price' => '5.00',
        ]);
        $cleanup['group_order_ids'][] = $fix['group_id'];
        $cleanup['order_ids'] = array_merge($cleanup['order_ids'], $fix['order_ids']);
        $model = $groupRepo->getWhere(['group_order_id' => $fix['group_id']]);
        throws(function () use ($zeroRepo, $model) {
            $zeroRepo->createPending($model);
        }, '实付不为 0', '非 0 元单不应进入 0 元确认流程');
    });

    check('A1-3 平台确认 → 走原 paySuccess：组单/子单 paid=1，确认单已确认', function () use ($zeroFix, $zeroRepo, $zeroId) {
        $detail = $zeroRepo->confirm($zeroId, 1, '单测确认');
        same(false, (bool)$detail['already_confirmed'], '首次确认不应为幂等命中');
        same(MeishidaZeroPayRepository::ST_CONFIRMED, (int)$detail['status'], '确认单应置已确认');
        $g = Db::name('store_group_order')->where('group_order_id', $zeroFix['group_id'])->find();
        same(1, (int)$g['paid'], '组单应置已支付');
        ok(!empty($g['pay_time']), '组单应有支付时间');
        $o = Db::name('store_order')->where('order_id', $zeroFix['order_ids'][0])->find();
        same(1, (int)$o['paid'], '子单应置已支付');
        same(0, (int)$o['status'], '子单状态应为待发货（0）');
        same((string)number_format((float)$g['pay_price'], 2, '.', ''), (string)$o['pay_price'], '实付一致');
    });

    check('A1-4 已确认重复调用 → already_confirmed=true，不重复触发', function () use ($zeroFix, $zeroRepo, $zeroId) {
        $detail = $zeroRepo->confirm($zeroId, 1, '重复确认');
        same(true, (bool)$detail['already_confirmed'], '应识别为幂等命中');
        $g = Db::name('store_group_order')->where('group_order_id', $zeroFix['group_id'])->find();
        same(1, (int)$g['paid'], '组单仍为已支付');
        $count = (int)Db::name('meishida_zero_pay')->where('group_order_id', $zeroFix['group_id'])->count();
        same(1, $count, '确认单仍只有 1 条');
    });

    check('A1-6 平台拒绝 → 确认单已拒绝 + 未支付订单被取消', function () use ($zeroRepo) {
        global $cleanup, $SN_ZERO_GROUP, $SN_ZERO_ORDER;
        $fix = cloneOrderFixture($SN_ZERO_GROUP . 'R', $SN_ZERO_ORDER . 'R', [], []);
        $cleanup['group_order_ids'][] = $fix['group_id'];
        $cleanup['order_ids'] = array_merge($cleanup['order_ids'], $fix['order_ids']);
        $group = app()->make(StoreGroupOrderRepository::class)->getWhere(['group_order_id' => $fix['group_id']]);
        $row = $zeroRepo->createPending($group);
        $cleanup['zero_pay_ids'][] = (int)$row['id'];
        $detail = $zeroRepo->refuse((int)$row['id'], 1, '单测拒绝：疑似刷单');
        same(MeishidaZeroPayRepository::ST_REFUSED, (int)$detail['status'], '确认单应置已拒绝');
        $g = Db::name('store_group_order')->where('group_order_id', $fix['group_id'])->find();
        same(1, (int)$g['is_del'], '未支付订单应被取消（is_del=1）');
        same(0, (int)$g['paid'], '订单不应被置已支付');
        throws(function () use ($zeroRepo, $group) {
            $zeroRepo->createPending($group);
        }, '已被平台拒绝', '已拒绝的 0 元单再次提交应被拒绝');
    });

    // -----------------------------------------------------------------
    // B1 售后退款闭环（微信渠道：测试库未配置 B2b 密钥 → 退款调用失败分支）
    // -----------------------------------------------------------------
    $b1Fix = cloneOrderFixture($SN_B1_GROUP, $SN_B1_ORDER, [
        'paid' => 1, 'pay_price' => '1.00', 'pay_time' => date('Y-m-d H:i:s'),
    ], [
        'paid' => 1, 'pay_price' => '1.00', 'pay_type' => 2, 'status' => 2,
        'pay_time' => date('Y-m-d H:i:s'), 'verify_time' => date('Y-m-d H:i:s'),
    ]);
    $cleanup['group_order_ids'][] = $b1Fix['group_id'];
    $cleanup['order_ids'] = array_merge($cleanup['order_ids'], $b1Fix['order_ids']);
    $b1OrderId = $b1Fix['order_ids'][0];

    $afterSaleId = 0;
    check('B1-0 买家售后申请（确认收货后 48h 内）', function () use ($afterSaleRepo, $b1OrderId, &$afterSaleId) {
        global $cleanup;
        $afterSaleId = $afterSaleRepo->apply(2, [
            'order_id' => $b1OrderId,
            'type' => 3,
            'amount' => '1.00',
            'reason' => '单测：商品质量问题',
        ]);
        $cleanup['after_sale_ids'][] = $afterSaleId;
        ok($afterSaleId > 0, '售后单应创建成功');
        $row = Db::name('meishida_after_sale')->where('id', $afterSaleId)->find();
        same(AfterSaleRepository::ST_WAIT, (int)$row['status'], '售后单应为待审核');
    });

    check('B1-1 审核同意 → 调用退款服务：本地退款单落库 + 失败置 -1 + 售后记失败原因', function () use ($afterSaleRepo, $afterSaleId) {
        global $cleanup;
        $detail = $afterSaleRepo->auditByPlatform(1, $afterSaleId, true, '', '单测同意退款');
        same(AfterSaleRepository::ST_AGREE, (int)$detail['status'], '售后单应为已同意');
        same(1, (int)$detail['refund_attempts'], '退款尝试次数应为 1');
        ok((int)$detail['refund_order_id'] > 0, '应关联本地退款单ID');
        ok((string)$detail['refund_order_sn'] !== '', '应关联退款单号');
        $refund = Db::name('store_refund_order')->where('refund_order_id', (int)$detail['refund_order_id'])->find();
        ok($refund !== null, '退款单应落库');
        $cleanup['refund_order_ids'][] = (int)$refund['refund_order_id'];
        same('-1', (string)$refund['status'], '测试库无 B2b 配置，微信退款调用应失败 → 退款单 -1');
        same('1.00', (string)$refund['refund_price'], '退款金额应为核定金额');
        same(AfterSaleRepository::REFUND_FAIL, (int)$detail['refund_status'], '售后退款状态应为失败');
        ok((string)$detail['refund_fail_reason'] !== '', '应记录失败原因（不静默）');
        $alert = Db::name('meishida_pay_alert')->where('alert_type', 'aftersale_refund_fail')->where('out_trade_no', 'like', $GLOBALS['PFX'] . '%')->count();
        ok((int)$alert > 0, '退款失败应写支付告警表');
    });

    check('B1-2 同一售后单重复同意 → 拒绝（不二次退款）', function () use ($afterSaleRepo, $afterSaleId, $cleanup) {
        $before = (int)Db::name('store_refund_order')->whereIn('refund_order_id', $cleanup['refund_order_ids'])->count();
        throws(function () use ($afterSaleRepo, $afterSaleId) {
            $afterSaleRepo->auditByPlatform(1, $afterSaleId, true, '', '重复同意');
        }, '已处理', '重复同意应被拒绝');
        $after = (int)Db::name('store_refund_order')->whereIn('refund_order_id', $cleanup['refund_order_ids'])->count();
        same($before, $after, '不应新增退款单');
    });

    check('B1-3 同 request_id 重复发起退款 → 幂等命中（不新增退款单）', function () use ($refundService, $b1OrderId) {
        global $cleanup;
        $params = [
            'order_id' => $b1OrderId,
            'refund_amount' => '1.00',
            'reason' => '单测幂等',
            'request_id' => 'p0test:dup:' . $GLOBALS['PFX'],
        ];
        $r1 = $refundService->initiateRefund($params);
        same(false, $r1['ok'], '测试库无密钥，首次应失败（但退款单已落库）');
        ok((int)($r1['data']['refund_order_id'] ?? 0) > 0, '首次应返回退款单ID');
        $sn = (string)$r1['data']['out_refund_no'];
        $row = Db::name('store_refund_order')->where('refund_order_sn', $sn)->find();
        $cleanup['refund_order_ids'][] = (int)$row['refund_order_id'];
        $before = (int)Db::name('store_refund_order')->where('order_id', $b1OrderId)->count();
        $r2 = $refundService->initiateRefund($params);
        same(false, $r2['ok'], '同一 request_id 重试应命中既有失败退款单');
        ok(strpos($r2['msg'], '幂等命中') !== false || strpos($r2['msg'], '已失败') !== false, '应提示幂等命中/已失败：' . $r2['msg']);
        $after = (int)Db::name('store_refund_order')->where('order_id', $b1OrderId)->count();
        same($before, $after, '同 request_id 不应新增退款单');
    });

    check('B1-4 退款金额 > 订单实付 → 拒绝且不落退款单', function () use ($refundService, $b1OrderId) {
        $before = (int)Db::name('store_refund_order')->where('order_id', $b1OrderId)->count();
        $r = $refundService->initiateRefund([
            'order_id' => $b1OrderId,
            'refund_amount' => '2.00',
            'reason' => '单测超额',
            'request_id' => 'p0test:over:' . $GLOBALS['PFX'],
        ]);
        same(false, $r['ok'], '超额退款应被拒绝');
        ok(strpos($r['msg'], '超过') !== false, '应提示超过可退金额：' . $r['msg']);
        $after = (int)Db::name('store_refund_order')->where('order_id', $b1OrderId)->count();
        same($before, $after, '超额退款不应落退款单');
    });

    check('B1-5 退款失败重试 → 新一轮退款单（新单号），attempts+1', function () use ($afterSaleRepo, $afterSaleId) {
        global $cleanup;
        $before = (int)Db::name('meishida_after_sale')->where('id', $afterSaleId)->value('refund_attempts');
        $detail = $afterSaleRepo->retryRefund($afterSaleId, 1);
        same(2, (int)$detail['refund_attempts'], '重试后尝试次数应为 2');
        same(true, (bool)$detail['refund_result']['ok'] === false, '测试库重试仍应失败');
        $sn = (string)$detail['refund_order_sn'];
        ok($sn !== '', '重试应生成新退款单号');
        $refund = Db::name('store_refund_order')->where('refund_order_sn', $sn)->find();
        ok($refund !== null, '新退款单应落库');
        $cleanup['refund_order_ids'][] = (int)$refund['refund_order_id'];
        same('-1', (string)$refund['status'], '重试后仍失败（测试库无密钥）');
        ok($before < (int)$detail['refund_attempts'], 'attempts 应递增');
    });

    check('B1-6 微信退款通知回写 → 退款单 status=3 + 售后退款状态=已退款 + 订单全额退款 status=-1', function () use ($afterSaleRepo, $refundService, $afterSaleId, $b1OrderId, $b1Fix) {
        global $SN_B1_GROUP, $PFX;
        $row = Db::name('meishida_after_sale')->where('id', $afterSaleId)->find();
        $sn = (string)$row['refund_order_sn'];
        $notify = [
            'out_refund_no' => $sn,
            'out_trade_no' => $SN_B1_GROUP,
            'refund_status' => 'REFUND_SUCC',
            'refund_amount' => 100,
            'order_amount' => 100,
            'refund_id' => 'TSTRID' . $PFX,
            'wxpay_refund_id' => 'TSTWRID' . $PFX,
            'refund_time' => date('Y-m-d H:i:s'),
            'description' => '单测退款通知',
        ];
        $summary = $refundService->handleRefundNotify($notify);
        same(true, (bool)$summary['handled'], '退款通知应处理成功');
        $refund = Db::name('store_refund_order')->where('refund_order_sn', $sn)->find();
        same('3', (string)$refund['status'], '退款单应为已退款');
        $as = Db::name('meishida_after_sale')->where('id', $afterSaleId)->find();
        same(AfterSaleRepository::REFUND_DONE, (int)$as['refund_status'], '售后退款状态应为已退款');
        $o = Db::name('store_order')->where('order_id', $b1OrderId)->find();
        same(-1, (int)$o['status'], '全额退款后子单应为已退款(-1)');
        same(1, (int)$o['paid'], '已支付事实不被改写（paid 仍=1）');
    });

    check('B1-7 退款通知重复回放 → 幂等（already=true，不重复冲销/改状态）', function () use ($afterSaleRepo, $refundService, $afterSaleId, $b1OrderId) {
        global $SN_B1_GROUP, $PFX;
        $row = Db::name('meishida_after_sale')->where('id', $afterSaleId)->find();
        $sn = (string)$row['refund_order_sn'];
        $notify = [
            'out_refund_no' => $sn,
            'out_trade_no' => $SN_B1_GROUP,
            'refund_status' => 'REFUND_SUCC',
            'refund_amount' => 100,
            'order_amount' => 100,
            'refund_id' => 'TSTRID' . $PFX,
            'wxpay_refund_id' => 'TSTWRID' . $PFX,
            'refund_time' => date('Y-m-d H:i:s'),
            'description' => '单测退款通知重放',
        ];
        $summary = $refundService->handleRefundNotify($notify);
        same(true, (bool)$summary['handled'], '重放应处理成功');
        same(true, (bool)$summary['already'], '重放应命中幂等');
        $as = Db::name('meishida_after_sale')->where('id', $afterSaleId)->find();
        same(AfterSaleRepository::REFUND_DONE, (int)$as['refund_status'], '售后退款状态仍应为已退款');
        $o = Db::name('store_order')->where('order_id', $b1OrderId)->find();
        same(-1, (int)$o['status'], '子单仍为已退款');
    });

    check('B1-8 已退款后再重试 → 拒绝', function () use ($afterSaleRepo, $afterSaleId) {
        throws(function () use ($afterSaleRepo, $afterSaleId) {
            $afterSaleRepo->retryRefund($afterSaleId, 1);
        }, '已退款', '已退款的售后单不应再次重试');
    });

    // 非微信渠道占位退款单
    $nwFix = cloneOrderFixture($SN_NW_GROUP, $SN_NW_ORDER, [
        'paid' => 1, 'pay_price' => '0.50', 'pay_time' => date('Y-m-d H:i:s'),
    ], [
        'paid' => 1, 'pay_price' => '0.50', 'pay_type' => 0, 'status' => 2,
        'pay_time' => date('Y-m-d H:i:s'), 'verify_time' => date('Y-m-d H:i:s'),
    ]);
    $cleanup['group_order_ids'][] = $nwFix['group_id'];
    $cleanup['order_ids'] = array_merge($cleanup['order_ids'], $nwFix['order_ids']);
    $nwOrderId = $nwFix['order_ids'][0];
    $nwAfterSaleId = 0;
    check('B1-9 非微信渠道同意 → 生成占位退款单（需人工退款），不误调微信', function () use ($afterSaleRepo, $nwOrderId, &$nwAfterSaleId) {
        global $cleanup;
        $nwAfterSaleId = $afterSaleRepo->apply(2, [
            'order_id' => $nwOrderId,
            'type' => 3,
            'amount' => '0.50',
            'reason' => '单测：非微信渠道',
        ]);
        $cleanup['after_sale_ids'][] = $nwAfterSaleId;
        $detail = $afterSaleRepo->auditByPlatform(1, $nwAfterSaleId, true, '', '单测同意非微信退款');
        same(AfterSaleRepository::ST_AGREE, (int)$detail['status'], '售后单应为已同意');
        same(AfterSaleRepository::REFUND_NONE, (int)$detail['refund_status'], '非微信渠道应为待人工退款(0)');
        $refund = Db::name('store_refund_order')->where('refund_order_id', (int)$detail['refund_order_id'])->find();
        ok($refund !== null, '应生成占位退款单');
        $cleanup['refund_order_ids'][] = (int)$refund['refund_order_id'];
        same('0', (string)$refund['status'], '占位退款单应为待处理(0)');
        ok(strpos((string)$refund['mark'], '占位') !== false || strpos((string)$refund['mark'], '人工') !== false, '占位单备注应说明需人工退款');
    });

    check('B1-10 平台售后列表/统计：待审核/已同意/退款失败筛选口径正确', function () use ($afterSaleRepo, $afterSaleId) {
        $list = $afterSaleRepo->platformList(['status' => AfterSaleRepository::ST_AGREE], 1, 50);
        ok((int)$list['count'] >= 1, '已同意列表应有数据');
        $sum = $afterSaleRepo->platformSummary(['status' => AfterSaleRepository::ST_AGREE]);
        ok((int)$sum['agree'] >= 1, '统计 agree 应 >=1');
        $list2 = $afterSaleRepo->platformList(['refund_status' => AfterSaleRepository::REFUND_DONE], 1, 50);
        ok((int)$list2['count'] >= 1, '已退款筛选应有数据');
        $detail = $afterSaleRepo->platformDetail($afterSaleId);
        ok((string)$detail['order_sn'] !== '', '详情应带订单号');
        ok(isset($detail['refund_order']) && $detail['refund_order'] !== null, '详情应带关联退款单进度');
    });

    check('C1 平台入口菜单：售后审核 / 退款单 / 0元确认 菜单节点已种入', function () {
        foreach ([
            ['/meishida/after-sale', 10601],
            ['/order/refund', 10601],
            ['/meishida/zero-pay', 10604],
        ] as $item) {
            $n = (int)Db::name('system_menu')->where('route', $item[0])->where('pid', $item[1])->where('is_show', 1)->count();
            ok($n > 0, '缺少可见菜单：' . $item[0] . '（pid=' . $item[1] . '）');
        }
        foreach (['meishidaAfterSaleLst', 'meishidaAfterSaleAudit', 'meishidaAfterSaleRetryRefund', 'meishidaZeroPayLst', 'meishidaZeroPayConfirm', 'meishidaZeroPayRefuse'] as $rule) {
            $n = (int)Db::name('system_menu')->where('route', $rule)->count();
            ok($n > 0, '缺少权限点：' . $rule);
        }
    });
} catch (\Throwable $e) {
    $GLOBALS['fail']++;
    $GLOBALS['failures'][] = 'UNCAUGHT: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
    echo 'FAIL  UNCAUGHT: ' . $e->getMessage() . "\n";
} finally {
    cleanupTestData();
}

echo "\n==== 汇总 ==== PASS={$GLOBALS['pass']} FAIL={$GLOBALS['fail']}\n";
if ($GLOBALS['fail'] > 0) {
    echo "失败明细：\n- " . implode("\n- ", $GLOBALS['failures']) . "\n";
    exit(1);
}
echo "RESULT=ALL_PASS\n";
exit(0);
