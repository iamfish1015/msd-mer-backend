<?php
// +----------------------------------------------------------------------
// | 每食达二开：G5 积分权益种子/清理（D-514）
// | php think msd:points --seed
// | php think msd:points --clean
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

class MeishidaPoints extends Command
{
    const GOODS = 'meishida_points_goods';
    const EXCHANGE = 'meishida_points_exchange';

    protected function configure()
    {
        $this->setName('msd:points')
            ->addOption('seed', null, Option::VALUE_NONE, '创建/更新两条积分权益')
            ->addOption('clean', null, Option::VALUE_NONE, '删除权益/兑换/兑换券并退回测试积分')
            ->setDescription('每食达 G5 积分权益种子/清理');
    }

    protected function execute(Input $input, Output $output)
    {
        if ($input->getOption('seed')) return $this->seed($output);
        if ($input->getOption('clean')) return $this->clean($output);
        $output->writeln('用法：--seed 或 --clean');
        return 0;
    }

    private function seed(Output $output): int
    {
        $now = date('Y-m-d H:i:s');
        $rows = [
            ['type' => 'shipping_coupon', 'name' => '5元运费补贴券', 'cost_points' => 100, 'stock' => 100, 'exchange_limit' => 1, 'validity_days' => 30, 'sort' => 20],
            ['type' => 'sample_priority', 'name' => '拿样额度 +1（30天）', 'cost_points' => 200, 'stock' => 100, 'exchange_limit' => 1, 'validity_days' => 30, 'sort' => 10],
        ];
        foreach ($rows as $row) {
            $exists = Db::name(self::GOODS)->where('type', $row['type'])->find();
            $data = $row + ['status' => 1, 'update_time' => $now];
            if ($exists) {
                Db::name(self::GOODS)->where('goods_id', (int)$exists['goods_id'])->update($data);
                $output->writeln('更新权益：' . $row['name'] . ' #' . $exists['goods_id']);
            } else {
                $data['create_time'] = $now;
                $id = Db::name(self::GOODS)->insertGetId($data);
                $output->writeln('创建权益：' . $row['name'] . ' #' . $id);
            }
        }
        return 0;
    }

    private function clean(Output $output): int
    {
        $exchanges = Db::name(self::EXCHANGE)->select()->toArray();
        $ids = array_map('intval', array_column($exchanges, 'exchange_id'));
        $uids = array_values(array_unique(array_map('intval', array_column($exchanges, 'uid'))));
        $couponIds = array_values(array_filter(array_map('intval', array_column($exchanges, 'coupon_id'))));

        Db::transaction(function () use ($exchanges, $ids, $uids, $couponIds) {
            $refund = [];
            foreach ($exchanges as $row) {
                if ((int)$row['status'] === 1) {
                    $refund[(int)$row['uid']] = ($refund[(int)$row['uid']] ?? 0) + (int)$row['points'];
                }
            }
            foreach ($refund as $uid => $points) {
                if ($points > 0) Db::name('user')->where('uid', $uid)->inc('integral', $points)->update();
            }
            if ($uids) {
                Db::name('user_bill')->whereIn('uid', $uids)
                    ->where('category', 'integral')->where('type', 'sys_dec')
                    ->whereLike('mark', '积分兑换：%')->delete();
            }
            if ($couponIds) {
                Db::name('store_coupon_user')->whereIn('coupon_id', $couponIds)->delete();
                Db::name('store_coupon_product')->whereIn('coupon_id', $couponIds)->delete();
                Db::name('store_coupon')->whereIn('coupon_id', $couponIds)->delete();
            }
            if ($ids) Db::name(self::EXCHANGE)->whereIn('exchange_id', $ids)->delete();
            Db::name(self::GOODS)->delete();
        });

        $output->writeln('已清理权益/兑换/券，退回积分用户数：' . count($uids));
        return 0;
    }
}
