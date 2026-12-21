<?php

namespace app\command;

use app\common\model\store\order\StoreOrder;
use app\common\repositories\store\order\StoreOrderRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Log;

/**
 * 内部模拟发货（仅测试账号/测试商品）
 * 用法：php think msd:test-ship --order=531
 * 守卫：uid 在 msd_test_pay_uids（默认 18）或商品全部在 msd_pay_test_pids；
 *       仅已支付、待发货（status=0）、未删除订单；走系统 delivery()。
 */
class MeishidaTestShip extends Command
{
    protected function configure()
    {
        $this->setName('msd:test-ship')
            ->addOption('order', null, Option::VALUE_REQUIRED, '子单 order_id')
            ->setDescription('内部模拟发货：仅测试账号/测试商品，走系统 delivery()');
    }

    protected function execute(Input $input, Output $output)
    {
        $orderId = (int)$input->getOption('order');
        if (!$orderId) {
            $output->error('请传 --order=子单ID');
            return 1;
        }
        $order = StoreOrder::find($orderId);
        if (!$order) {
            $output->error('订单不存在');
            return 1;
        }
        if ((int)$order['paid'] !== 1 || (int)$order['status'] !== 0 || (int)$order['is_del'] === 1) {
            $output->error('仅已支付、待发货、未删除订单可模拟发货');
            return 1;
        }

        $uid = (int)$order['uid'];
        $testUids = array_values(array_filter(array_map('intval', explode(',', (string)systemConfig('msd_test_pay_uids')))));
        if (!$testUids) $testUids = [18];
        $testPids = array_values(array_filter(array_map('intval', explode(',', (string)systemConfig('msd_pay_test_pids')))));
        $pids = array_values(array_unique(array_map('intval', Db::name('store_order_product')->where('order_id', $orderId)->column('product_id'))));
        $isTestUser = in_array($uid, $testUids, true);
        $isTestOrder = $pids && $testPids && !array_diff($pids, $testPids);
        if (!$isTestUser && !$isTestOrder) {
            $output->error('仅测试账号（uid=' . implode(',', $testUids) . '）或测试商品可用');
            return 1;
        }

        $data = [
            'delivery_type' => 2,
            'delivery_name' => '测试配送员',
            'delivery_id' => '19900000018',
            'remark' => '内部测试发货',
        ];

        Log::info('MSD_TEST_SHIP', [
            'order_id' => $orderId,
            'uid' => $uid,
            'test_user' => $isTestUser,
            'test_order' => (bool)$isTestOrder,
            'pids' => $pids,
            'at' => date('Y-m-d H:i:s'),
        ]);

        /** @var StoreOrderRepository $repo */
        $repo = app()->make(StoreOrderRepository::class);
        try {
            $repo->delivery($order, (int)$order['mer_id'], $data, 0);
        } catch (\Throwable $e) {
            $after = StoreOrder::find($orderId);
            if ($after && (int)$after['status'] === 1) {
                $output->warning('SIMULATED_SHIP_PARTIAL ' . $e->getMessage() . '（状态已变为待收货）');
                return 0;
            }
            $output->error('SIMULATED_SHIP_FAIL ' . $e->getMessage());
            Log::error('MSD_TEST_SHIP_FAIL', ['order_id' => $orderId, 'msg' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return 1;
        }

        $after = StoreOrder::find($orderId);
        $output->info('SIMULATED_SHIP_OK order=' . $orderId . ' ' . json_encode([
            'status' => $after['status'],
            'delivery_type' => $after['delivery_type'],
            'delivery_name' => $after['delivery_name'],
            'delivery_id' => $after['delivery_id'],
        ], JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
