<?php
// +----------------------------------------------------------------------
// | 每食达：同城拼车（原生拼团）活动创建/清理命令（G3）
// | 用法（创建）：
// |   php think msd:group --product=1 --price=139 --people=3 --hours=24
// |        --stock=10 --once=1 --all=2 [--start=YYYY-MM-DD] [--end=YYYY-MM-DD]
// |        [--seed-group=1]
// | 用法（清理）：
// |   php think msd:group --product=1 --clean
// | 说明：
// |   1) 复用 CRMEB 原生拼团体系（store_product_group / _group_buying /
// |      _group_sku / _group_user），零新表；
// |   2) 从基础商品复制主图/详情/SKU，SKU 拼车价统一改为 --price，限量改为 --stock；
// |   3) 创建后直接置为已上架（status/product_status/action_status/is_show=1）并同步 SPU；
// |   4) 团记录原生在支付成功时创建；--seed-group 仅用于 test 站参团路径验收，
// |      不写 group_user，验收后按 --clean 清理；
// |   5) 同一基础商品重复创建时先清旧活动副本/购物车（有历史订单则中止），幂等。
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use app\common\repositories\store\product\ProductRepository;
use app\common\repositories\store\product\ProductGroupRepository;
use app\common\repositories\store\product\SpuRepository;

class MeishidaGroup extends Command
{
    protected function configure()
    {
        $this->setName('msd:group')
            ->addOption('product', null, Option::VALUE_REQUIRED, '基础商品 ID', 0)
            ->addOption('price', null, Option::VALUE_REQUIRED, '拼车价（元，作用于该商品全部 SKU）', '')
            ->addOption('people', null, Option::VALUE_REQUIRED, '成团人数（2-5）', 3)
            ->addOption('hours', null, Option::VALUE_REQUIRED, '成团时长（小时）', 24)
            ->addOption('stock', null, Option::VALUE_REQUIRED, '活动 SKU 限量', 10)
            ->addOption('once', null, Option::VALUE_REQUIRED, '单次限购（0=不限）', 1)
            ->addOption('all', null, Option::VALUE_REQUIRED, '活动限购（0=不限）', 2)
            ->addOption('start', null, Option::VALUE_REQUIRED, '活动开始日期 YYYY-MM-DD，默认今天', '')
            ->addOption('end', null, Option::VALUE_REQUIRED, '活动结束日期 YYYY-MM-DD，默认 +3 天', '')
            ->addOption('seed-group', null, Option::VALUE_OPTIONAL, '创建种子团并设置已参团人数（不传值默认 1，0=不建）', 0)
            ->addOption('clean', null, Option::VALUE_NONE, '清理该商品的拼车活动/副本/种子团/测试购物车与订单')
            ->setDescription('每食达：同城拼车（拼团）活动创建/清理（G3）');
    }

    protected function execute(Input $input, Output $output)
    {
        $productId = (int)$input->getOption('product');
        if (!$productId) {
            $output->writeln('error: 需要 --product=<基础商品ID>');
            return 1;
        }
        $base = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$base) {
            $output->writeln('error: 基础商品不存在 product=' . $productId);
            return 1;
        }
        if ((int)$base['product_type'] !== 0) {
            $output->writeln('error: 基础商品必须是普通商品（product_type=0），当前=' . $base['product_type']);
            return 1;
        }

        [$copyIds, $groupIds] = $this->findContext($productId);

        if ($input->getOption('clean')) {
            if (!$copyIds) {
                $output->writeln('clean: 无拼车活动 product=' . $productId);
                return 0;
            }
            $counts = $this->remove($copyIds, $groupIds, true);
            $stock = (int)Db::name('store_product_attr_value')->where('product_id', $productId)->sum('stock');
            $output->writeln('clean: product=' . $productId
                . ' groups=' . count($groupIds) . ' copies=' . count($copyIds)
                . ' ' . $this->formatCounts($counts)
                . ' base_price=' . $base['price'] . ' base_stock=' . $stock);
            return 0;
        }

        $price = trim((string)$input->getOption('price'));
        if ($price === '' || (float)$price <= 0) {
            $output->writeln('error: 需要 --price=<拼车价>');
            return 1;
        }
        $price = number_format((float)$price, 2, '.', '');
        $people = (int)$input->getOption('people');
        if ($people < 2 || $people > 5) {
            $output->writeln('error: 成团人数仅支持 2-5 人');
            return 1;
        }
        $hours = max(1, (int)$input->getOption('hours'));
        $stock = max(1, (int)$input->getOption('stock'));
        $once = max(0, (int)$input->getOption('once'));
        $all = max(0, (int)$input->getOption('all'));
        if ($all > 0 && $once > $all) {
            $output->writeln('error: 单次限购不能大于活动限购');
            return 1;
        }
        $startDay = trim((string)$input->getOption('start')) ?: date('Y-m-d');
        $endDay = trim((string)$input->getOption('end')) ?: date('Y-m-d', strtotime('+3 days'));
        if (strtotime($endDay) < strtotime($startDay)) {
            $output->writeln('error: 结束日期不能早于开始日期');
            return 1;
        }
        $seedOpt = $input->getOption('seed-group');
        $seed = ($seedOpt === null) ? 1 : max(0, (int)$seedOpt);
        if ($seed > $people) {
            $output->writeln('error: 种子团人数不能大于成团人数');
            return 1;
        }

        // 幂等重建前先清旧活动；有历史拼车订单则中止，避免动到交易数据
        if ($copyIds) {
            $orderCount = (int)Db::name('store_order_product')
                ->whereIn('product_id', $copyIds)
                ->where('product_type', 4)
                ->count();
            if ($orderCount > 0) {
                $output->writeln('error: 存在历史拼车订单 ' . $orderCount . ' 条，请先人工处理后再重建');
                return 1;
            }
            $counts = $this->remove($copyIds, $groupIds, false);
            $output->writeln('rebuild: 已清旧活动 ' . $this->formatCounts($counts));
        }

        $info = app()->make(ProductRepository::class)->getAdminOneProduct($productId, null);

        $attrValues = [];
        foreach (($info['attrValue'] ?? []) as $v) {
            $unique = (string)($v['unique'] ?? '');
            if ($unique === '') continue;
            $originalPrice = (string)($v['price'] ?? $base['price']);
            if (bccomp($price, $originalPrice, 2) === 1) {
                $output->writeln('error: 拼车价 ' . $price . ' 不能大于原价 ' . $originalPrice);
                return 1;
            }
            $attrValues[] = [
                'unique' => $unique,
                'price' => $originalPrice,
                'active_price' => $price,
                'stock' => $stock,
            ];
        }
        if (!$attrValues) {
            $output->writeln('error: 基础商品缺少 SKU');
            return 1;
        }

        // 多 SKU 商品复制需要显式规格组（getAdminOneProduct 的 attr 为关联对象，缺 detail）
        $attr = [];
        foreach (($info['attr'] ?? []) as $a) {
            $arr = is_array($a) ? $a : (method_exists($a, 'toArray') ? $a->toArray() : (array)$a);
            $name = (string)($arr['attr_name'] ?? $arr['value'] ?? '');
            $values = $arr['attr_values'] ?? $arr['detail'] ?? [];
            if (is_string($values)) {
                $json = json_decode($values, true);
                $values = is_array($json) ? $json : explode('-!-', $values);
            }
            if (!is_array($values)) $values = [];
            if ($name !== '') {
                $attr[] = ['value' => $name, 'detail' => array_values($values)];
            }
        }

        $slider = $info['slider_image'] ?? [];
        if (!is_array($slider)) {
            $json = json_decode((string)$slider, true);
            $slider = is_array($json) ? $json : explode(',', (string)$slider);
        }
        $slider = array_values(array_filter(array_map('strval', $slider)));

        $deliveryWay = $info['delivery_way'] ?? [2];
        if (!is_array($deliveryWay)) {
            $deliveryWay = array_values(array_filter(array_map('intval', explode(',', (string)$deliveryWay))));
        }
        if (!$deliveryWay) $deliveryWay = [2];

        $data = [
            'product_id' => $productId,
            'image' => (string)($info['image'] ?? $base['image']),
            'slider_image' => $slider,
            'store_name' => (string)($info['store_name'] ?? $base['store_name']),
            'store_info' => (string)($info['store_info'] ?? ''),
            'unit_name' => (string)($info['unit_name'] ?? '件'),
            'temp_id' => (int)($info['temp_id'] ?? 0),
            'sort' => (int)($info['sort'] ?? 0),
            'guarantee_template_id' => (int)($info['guarantee_template_id'] ?? 0),
            'delivery_way' => $deliveryWay,
            'delivery_free' => (int)($info['delivery_free'] ?? 1),
            'start_time' => $startDay . ' 00:00:00',
            'end_time' => $endDay . ' 23:59:59',
            'buying_count_num' => $people,
            'buying_num' => 0,
            'time' => $hours,
            'pay_count' => $all,
            'once_pay_count' => $once,
            'ficti_status' => 0,
            'ficti_num' => 0,
            'is_show' => 1,
            'status' => 1,
            'rank' => 0,
            'leader_extension' => 0,
            'leader_rate' => 0,
            'mer_labels' => [],
            'attr' => $attr,
            'attrValue' => $attrValues,
        ];

        app()->make(ProductGroupRepository::class)->create((int)$info['mer_id'], $data);

        $copyId = (int)Db::name('store_product')
            ->where('old_product_id', $productId)
            ->where('product_type', 4)
            ->order('product_id desc')
            ->value('product_id');
        $groupId = $copyId ? (int)Db::name('store_product_group')->where('product_id', $copyId)->value('product_group_id') : 0;
        if (!$groupId) {
            $output->writeln('error: 拼车活动创建失败（未回查到 product_group_id）');
            return 1;
        }

        Db::name('store_product_group')->where('product_group_id', $groupId)->update([
            'status' => 1,
            'product_status' => 1,
            'action_status' => 1,
            'is_show' => 1,
            'is_del' => 0,
        ]);
        app()->make(SpuRepository::class)->changeStatus($groupId, 4);

        $groupBuyingId = 0;
        if ($seed > 0) {
            $groupBuyingId = (int)Db::name('store_product_group_buying')->insertGetId([
                'product_group_id' => $groupId,
                'status' => 0,
                'ficti_status' => 0,
                'ficti_num' => 0,
                'buying_count_num' => $people,
                'buying_num' => $people,
                'yet_buying_num' => $seed,
                'mer_id' => (int)$info['mer_id'],
                'end_time' => time() + $hours * 3600,
                'create_time' => date('Y-m-d H:i:s'),
                'is_hidde' => 0,
                'is_del' => 0,
            ]);
        }

        $output->writeln('ok: group=' . $groupId . ' product=' . $copyId
            . ' base=' . $productId . ' price=' . $price . ' people=' . $people
            . ' hours=' . $hours . ' stock=' . $stock . ' once=' . $once . ' all=' . $all
            . ' window=' . $startDay . '~' . $endDay
            . ($groupBuyingId ? ' seed_group=' . $groupBuyingId . '(' . $seed . '/' . $people . ')' : ''));
        return 0;
    }

    /**
     * 查该基础商品当前的拼团副本与活动 ID
     * @return array [copyIds, groupIds]
     */
    private function findContext(int $productId): array
    {
        $copyIds = Db::name('store_product')
            ->where('old_product_id', $productId)
            ->where('product_type', 4)
            ->column('product_id');
        $copyIds = array_values(array_filter(array_map('intval', $copyIds)));
        $groupIds = [];
        if ($copyIds) {
            $groupIds = Db::name('store_product_group')
                ->whereIn('product_id', $copyIds)
                ->column('product_group_id');
            $groupIds = array_values(array_filter(array_map('intval', $groupIds)));
        }
        return [$copyIds, $groupIds];
    }

    /**
     * 删除拼团活动及其从属数据
     * @param array $copyIds 拼团副本商品 ID
     * @param array $groupIds 拼团活动 ID
     * @param bool $withTrade 是否删除测试购物车/订单（--clean 才删）
     */
    private function remove(array $copyIds, array $groupIds, bool $withTrade): array
    {
        $counts = [];
        if ($groupIds) {
            $counts['group_user'] = Db::name('store_product_group_user')->whereIn('product_group_id', $groupIds)->delete();
            $counts['group_buying'] = Db::name('store_product_group_buying')->whereIn('product_group_id', $groupIds)->delete();
            $counts['group_sku'] = Db::name('store_product_group_sku')->whereIn('product_group_id', $groupIds)->delete();
            $counts['group'] = Db::name('store_product_group')->whereIn('product_group_id', $groupIds)->delete();
            $counts['spu'] = Db::name('store_spu')->whereIn('activity_id', $groupIds)->where('product_type', 4)->delete();
        }
        if ($copyIds) {
            $counts['spu_product'] = Db::name('store_spu')->whereIn('product_id', $copyIds)->where('product_type', 4)->delete();
            $counts['cart'] = Db::name('store_cart')->whereIn('product_id', $copyIds)->where('product_type', 4)->delete();
            if ($withTrade) {
                $orderIds = Db::name('store_order_product')
                    ->whereIn('product_id', $copyIds)
                    ->where('product_type', 4)
                    ->column('order_id');
                $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
                if ($orderIds) {
                    $counts['order_status'] = Db::name('store_order_status')->whereIn('order_id', $orderIds)->delete();
                    $counts['order_product'] = Db::name('store_order_product')->whereIn('order_id', $orderIds)->delete();
                    $counts['order'] = Db::name('store_order')->whereIn('order_id', $orderIds)->delete();
                }
            }
            foreach ([
                'store_product_attr',
                'store_product_attr_value',
                'store_product_attr_result',
                'store_product_content',
                'store_product_cate',
            ] as $table) {
                $counts[str_replace('store_', '', $table)] = Db::name($table)->whereIn('product_id', $copyIds)->delete();
            }
            $counts['product'] = Db::name('store_product')->whereIn('product_id', $copyIds)->delete();
        }
        return $counts;
    }

    private function formatCounts(array $counts): string
    {
        $parts = [];
        foreach ($counts as $k => $v) {
            if ($v) $parts[] = $k . '=' . $v;
        }
        return $parts ? implode(' ', $parts) : 'nothing';
    }
}
