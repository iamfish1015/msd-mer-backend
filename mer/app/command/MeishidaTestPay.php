<?php

namespace app\command;

use app\common\repositories\store\order\StoreGroupOrderRepository;
use app\common\repositories\store\order\StoreOrderRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Log;

/**
 * 内部模拟支付（仅测试账号/测试商品）
 * 用法：php think msd:test-pay --order=530
 *       php think msd:test-pay --sn=wxo1796654636995284291
 * 守卫：uid 在 msd_test_pay_uids（默认 18）或商品全部在 msd_pay_test_pids；
 *       仅未支付、未删除、msd_trade_stage in (0,3) 的订单；走系统 paySuccess。
 */
class MeishidaTestPay extends Command
{
    protected function configure()
    {
        $this->setName('msd:test-pay')
            ->addOption('order', null, Option::VALUE_REQUIRED, '组单 ID group_order_id')
            ->addOption('sn', null, Option::VALUE_REQUIRED, '组单号 group_order_sn')
            ->setDescription('内部模拟支付：仅测试账号/测试商品，走系统 paySuccess');
    }

    protected function execute(Input $input, Output $output)
    {
        $gid = (int)$input->getOption('order');
        $sn = trim((string)$input->getOption('sn'));
        if (!$gid && $sn === '') {
            $output->error('请传 --order=组单ID 或 --sn=组单号');
            return 1;
        }

        $q = Db::name('store_group_order');
        $gid ? $q->where('group_order_id', $gid) : $q->where('group_order_sn', $sn);
        $group = $q->find();
        if (!$group) {
            $output->error('组单不存在');
            return 1;
        }
        $gid = (int)$group['group_order_id'];
        if ((int)$group['paid'] === 1) {
            $output->error('组单已支付，不能重复模拟');
            return 1;
        }
        if ((int)$group['is_del'] === 1) {
            $output->error('组单已取消/删除');
            return 1;
        }

        $uid = (int)$group['uid'];
        $testUids = array_values(array_filter(array_map('intval', explode(',', (string)systemConfig('msd_test_pay_uids')))));
        if (!$testUids) $testUids = [18];
        $testPids = array_values(array_filter(array_map('intval', explode(',', (string)systemConfig('msd_pay_test_pids')))));

        $orderIds = Db::name('store_order')->where('group_order_id', $gid)->column('order_id');
        $pids = $orderIds
            ? array_values(array_unique(array_map('intval', Db::name('store_order_product')->whereIn('order_id', $orderIds)->column('product_id'))))
            : [];
        $isTestUser = in_array($uid, $testUids, true);
        $isTestOrder = $pids && $testPids && !array_diff($pids, $testPids);
        if (!$isTestUser && !$isTestOrder) {
            $output->error('仅测试账号（uid=' . implode(',', $testUids) . '）或测试商品可用');
            return 1;
        }

        $stages = array_map('intval', Db::name('store_order')->where('group_order_id', $gid)->column('msd_trade_stage'));
        foreach ($stages as $stage) {
            if (!in_array($stage, [0, 3], true)) {
                $output->error('当前阶段不可模拟支付（stage=' . $stage . '），请先完成卖家定价/买家确认');
                return 1;
            }
        }

        /** @var StoreGroupOrderRepository $groupRepo */
        $groupRepo = app()->make(StoreGroupOrderRepository::class);
        $groupOrder = $groupRepo->detail($uid, $gid, false);
        if (!$groupOrder) {
            $output->error('订单加载失败或状态已变化');
            return 1;
        }

        Log::info('MSD_TEST_PAY', [
            'group_order_id' => $gid,
            'uid' => $uid,
            'pay_price' => $group['pay_price'],
            'test_user' => $isTestUser,
            'test_order' => (bool)$isTestOrder,
            'pids' => $pids,
            'at' => date('Y-m-d H:i:s'),
        ]);

        /** @var StoreOrderRepository $orderRepo */
        $orderRepo = app()->make(StoreOrderRepository::class);
        try {
            $orderRepo->paySuccess($groupOrder);
        } catch (\Throwable $e) {
            $output->error('SIMULATED_PAY_FAIL ' . $e->getMessage());
            $output->writeln($e->getTraceAsString());
            Log::error('MSD_TEST_PAY_FAIL', ['group_order_id' => $gid, 'msg' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return 1;
        }

        $after = Db::name('store_group_order')->where('group_order_id', $gid)->field('paid,pay_time,pay_price')->find();
        $output->info('SIMULATED_PAY_OK group=' . $gid . ' ' . json_encode($after, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
