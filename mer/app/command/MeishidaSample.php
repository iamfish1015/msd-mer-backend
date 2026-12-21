<?php
// +----------------------------------------------------------------------
// | 每食达：0 元拿样活动创建/同步/清理命令（G4 / D-509）
// | 用法：
// |   php think msd:sample --product=1 --price=0 --stock=5 --monthly=1
// |        [--quota=0] [--free-shipping=1] [--start=YYYY-MM-DD] [--end=YYYY-MM-DD]
// |   php think msd:sample --sync
// |   php think msd:sample --product=1 --clean
// | 说明：活动使用商品副本承载拿样价，不改基础商品；--sync 关联拿样订单并按需发抵扣券。
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use app\common\repositories\meishida\MeishidaSampleRepository;

class MeishidaSample extends Command
{
    protected function configure()
    {
        $this->setName('msd:sample')
            ->addOption('product', null, Option::VALUE_REQUIRED, '基础商品 ID', 0)
            ->addOption('price', null, Option::VALUE_REQUIRED, '拿样价（0=0元）', 0)
            ->addOption('stock', null, Option::VALUE_REQUIRED, '拿样库存', 5)
            ->addOption('monthly', null, Option::VALUE_REQUIRED, '同商品每月限拿次数', 1)
            ->addOption('quota', null, Option::VALUE_REQUIRED, '活动级每用户每月额度上限（0=按等级）', 0)
            ->addOption('free-shipping', null, Option::VALUE_REQUIRED, '是否包邮 1/0', 1)
            ->addOption('start', null, Option::VALUE_REQUIRED, '开始日期 YYYY-MM-DD，默认今天', '')
            ->addOption('end', null, Option::VALUE_REQUIRED, '结束日期 YYYY-MM-DD，默认 +30 天', '')
            ->addOption('activity', null, Option::VALUE_REQUIRED, '更新已有活动 ID', 0)
            ->addOption('sync', null, Option::VALUE_NONE, '同步拿样订单并发放抵扣券')
            ->addOption('clean', null, Option::VALUE_NONE, '清理该商品的拿样活动/记录/商品副本')
            ->setDescription('每食达：0 元拿样活动创建/同步/清理（G4）');
    }

    protected function execute(Input $input, Output $output)
    {
        /** @var MeishidaSampleRepository $repo */
        $repo = app()->make(MeishidaSampleRepository::class);

        if ($input->getOption('sync')) {
            $counts = $repo->sync();
            $output->writeln('sync: ' . json_encode($counts, JSON_UNESCAPED_UNICODE));
            return 0;
        }

        $productId = (int)$input->getOption('product');
        if (!$productId) {
            $output->writeln('error: 需要 --product=<基础商品ID>');
            return 1;
        }

        if ($input->getOption('clean')) {
            $counts = $this->clean($productId);
            $output->writeln('clean: ' . json_encode($counts, JSON_UNESCAPED_UNICODE));
            return 0;
        }

        $base = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$base) {
            $output->writeln('error: 基础商品不存在 product=' . $productId);
            return 1;
        }
        $start = trim((string)$input->getOption('start')) ?: date('Y-m-d');
        $end = trim((string)$input->getOption('end')) ?: date('Y-m-d', strtotime('+30 days'));
        $data = [
            'sample_activity_id' => (int)$input->getOption('activity'),
            'product_id' => $productId,
            'sample_price' => (float)$input->getOption('price'),
            'stock' => (int)$input->getOption('stock'),
            'monthly_limit' => (int)$input->getOption('monthly'),
            'quota_per_user' => (int)$input->getOption('quota'),
            'free_shipping' => (int)$input->getOption('free-shipping'),
            'start_time' => $start . ' 00:00:00',
            'end_time' => $end . ' 23:59:59',
        ];
        $activityId = $repo->saveActivity((int)$base['mer_id'], $data, true);
        $activity = Db::name('meishida_sample_activity')->where('sample_activity_id', $activityId)->find();
        $output->writeln('ok: activity=' . $activityId
            . ' product=' . $productId
            . ' sample_product=' . ($activity['sample_product_id'] ?? 0)
            . ' price=' . $data['sample_price']
            . ' stock=' . $data['stock']
            . ' monthly=' . $data['monthly_limit']
            . ' window=' . $start . '~' . $end);
        return 0;
    }

    private function clean(int $productId): array
    {
        $counts = [];
        $activities = Db::name('meishida_sample_activity')->where('product_id', $productId)->select()->toArray();
        $activityIds = array_column($activities, 'sample_activity_id');
        $copyIds = array_values(array_filter(array_map('intval', array_column($activities, 'sample_product_id'))));
        if ($activityIds) {
            $records = Db::name('meishida_sample_record')->whereIn('activity_id', $activityIds)->select()->toArray();
            $couponUserIds = array_values(array_filter(array_map('intval', array_column($records, 'deduct_coupon_user_id'))));
            if ($couponUserIds) {
                $couponIds = array_values(array_unique(array_map('intval', Db::name('store_coupon_user')->whereIn('coupon_user_id', $couponUserIds)->column('coupon_id'))));
                $counts['coupon_user'] = Db::name('store_coupon_user')->whereIn('coupon_user_id', $couponUserIds)->delete();
                if ($couponIds) {
                    Db::name('store_coupon_issue_user')->whereIn('coupon_id', $couponIds)->delete();
                    Db::name('store_coupon_product')->whereIn('coupon_id', $couponIds)->delete();
                    $counts['coupon'] = Db::name('store_coupon')->whereIn('coupon_id', $couponIds)->delete();
                }
            }
            $counts['record'] = Db::name('meishida_sample_record')->whereIn('activity_id', $activityIds)->delete();
            $counts['activity'] = Db::name('meishida_sample_activity')->whereIn('sample_activity_id', $activityIds)->delete();
        }
        if ($copyIds) {
            Db::name('store_spu')->whereIn('product_id', $copyIds)->where('product_type', 0)->delete();
            foreach ([
                'store_product_attr',
                'store_product_attr_value',
                'store_product_attr_result',
                'store_product_content',
                'store_product_cate',
            ] as $table) {
                Db::name($table)->whereIn('product_id', $copyIds)->delete();
            }
            $counts['product'] = Db::name('store_product')->whereIn('product_id', $copyIds)->delete();
        }
        return $counts;
    }
}
