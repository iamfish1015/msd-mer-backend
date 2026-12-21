<?php
// +----------------------------------------------------------------------
// | 每食达：秒杀活动与商品创建/清理命令（G2）
// | 用法（创建）：
// |   php think msd:seckill --product=1 --price=99 --stock=10 --once=1 --all=2
// |        [--start=YYYY-MM-DD] [--end=YYYY-MM-DD] [--name=尾货秒杀专场]
// | 用法（清理，硬删秒杀商品与活动，基础商品不动）：
// |   php think msd:seckill --name=尾货秒杀专场 --clean
// | 说明：
// |   1) 复用 CRMEB 原生秒杀体系（store_seckill_time / store_seckill_active /
// |      store_product product_type=1 + store_spu），零新表；
// |   2) 从基础商品复制主图/详情/SKU，SKU 秒杀价统一改为 --price，库存改为 --stock；
// |   3) 场次固定 0-24 点（尾货全天场），活动日期默认今天起 3 天；
// |   4) 同一活动名 + 同一基础商品重复执行时，先清旧秒杀商品再重建（幂等）。
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use app\common\repositories\store\product\ProductRepository;
use app\common\repositories\store\StoreSeckillActiveRepository;
use app\common\repositories\store\StoreSeckillProductRepository;

class MeishidaSeckill extends Command
{
    protected function configure()
    {
        $this->setName('msd:seckill')
            ->addOption('product', null, Option::VALUE_REQUIRED, '基础商品 ID', 0)
            ->addOption('price', null, Option::VALUE_REQUIRED, '秒杀价（元，作用于该商品全部 SKU）', '')
            ->addOption('stock', null, Option::VALUE_REQUIRED, '秒杀库存（每个 SKU 的限量）', 10)
            ->addOption('once', null, Option::VALUE_REQUIRED, '单次限购（0=不限）', 1)
            ->addOption('all', null, Option::VALUE_REQUIRED, '活动限购（0=不限）', 2)
            ->addOption('start', null, Option::VALUE_REQUIRED, '活动开始日期 YYYY-MM-DD，默认今天', '')
            ->addOption('end', null, Option::VALUE_REQUIRED, '活动结束日期 YYYY-MM-DD，默认 +3 天', '')
            ->addOption('name', null, Option::VALUE_REQUIRED, '活动名称（同名幂等）', '尾货秒杀专场')
            ->addOption('clean', null, Option::VALUE_NONE, '清理该活动的秒杀商品与活动')
            ->setDescription('每食达：秒杀活动与商品创建/清理（G2）');
    }

    protected function execute(Input $input, Output $output)
    {
        $name = trim((string)$input->getOption('name')) ?: '尾货秒杀专场';
        $activeId = (int)Db::name('store_seckill_active')->where('name', $name)->whereNull('delete_time')->value('seckill_active_id');

        if ($input->getOption('clean')) {
            if (!$activeId) {
                $output->writeln('clean: 活动不存在 name=' . $name);
                return 0;
            }
            $active = Db::name('store_seckill_active')->where('seckill_active_id', $activeId)->find();
            $ids = Db::name('store_product')
                ->where('active_id', $activeId)
                ->where('product_type', 1)
                ->column('product_id');
            $this->hardDeleteProducts($ids);
            Db::name('store_seckill_active')->where('seckill_active_id', $activeId)->delete();
            // 清理本命令自动创建的 0-24 点场次（仍被其它活动引用时保留）
            $slotIds = array_filter(array_map('intval', explode(',', (string)($active['seckill_time_ids'] ?? ''))));
            $slotCleaned = 0;
            foreach ($slotIds as $sid) {
                $used = Db::name('store_seckill_active')
                    ->whereRaw('FIND_IN_SET(?, seckill_time_ids)', [$sid])
                    ->whereNull('delete_time')
                    ->count();
                $title = Db::name('store_seckill_time')->where('seckill_time_id', $sid)->value('title');
                if (!$used && $title === '尾货专场（0-24点）') {
                    Db::name('store_seckill_time')->where('seckill_time_id', $sid)->delete();
                    $slotCleaned++;
                }
            }
            $output->writeln('clean: active=' . $activeId . ' products=' . count($ids) . ' slots=' . $slotCleaned);
            return 0;
        }

        $productId = (int)$input->getOption('product');
        $price = trim((string)$input->getOption('price'));
        if (!$productId || $price === '' || (float)$price <= 0) {
            $output->writeln('error: 需要 --product=<基础商品ID> --price=<秒杀价>');
            return 1;
        }
        $price = number_format((float)$price, 2, '.', '');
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

        $base = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$base) {
            $output->writeln('error: 基础商品不存在 product=' . $productId);
            return 1;
        }

        // 1) 场次：0-24 点尾货全天场（复用或创建）
        $slotId = (int)Db::name('store_seckill_time')
            ->where('start_time', 0)->where('end_time', 24)->value('seckill_time_id');
        if (!$slotId) {
            $slotId = (int)Db::name('store_seckill_time')->insertGetId([
                'title' => '尾货专场（0-24点）',
                'start_time' => 0,
                'end_time' => 24,
                'status' => 1,
                'create_time' => date('Y-m-d H:i:s'),
                'pic' => '',
            ]);
        }

        // 2) 活动：同名复用并刷新日期/限购，否则新建
        if (!$activeId) {
            $activeId = (int)Db::name('store_seckill_active')->insertGetId([
                'name' => $name,
                'seckill_time_ids' => (string)$slotId,
                'start_day' => $startDay . ' 00:00:00',
                'end_day' => $endDay . ' 23:59:59',
                'start_time' => 0,
                'end_time' => 24,
                'mer_id' => 0,
                'all_pay_count' => $all,
                'once_pay_count' => $once,
                'product_category_ids' => '',
                'merchant_count' => 0,
                'product_count' => 0,
                'active_status' => 1,
                'sign' => 1,
                'status' => 1,
                'create_time' => time(),
                'update_time' => time(),
            ]);
        } else {
            Db::name('store_seckill_active')->where('seckill_active_id', $activeId)->update([
                'seckill_time_ids' => (string)$slotId,
                'start_day' => $startDay . ' 00:00:00',
                'end_day' => $endDay . ' 23:59:59',
                'start_time' => 0,
                'end_time' => 24,
                'all_pay_count' => $all,
                'once_pay_count' => $once,
                'active_status' => 1,
                'status' => 1,
                'update_time' => time(),
            ]);
        }

        // 3) 清理该活动下同一基础商品的旧秒杀商品（幂等重建）
        $oldIds = Db::name('store_product')
            ->where('active_id', $activeId)
            ->where('product_type', 1)
            ->where('old_product_id', $productId)
            ->column('product_id');
        $this->hardDeleteProducts($oldIds);

        // 4) 组装秒杀商品数据（从基础商品复制，价格/库存覆盖）
        /** @var ProductRepository $productRepo */
        $productRepo = app()->make(ProductRepository::class);
        $info = $productRepo->getAdminOneProduct($productId, null);

        $attr = [];
        foreach (($info['attr'] ?? []) as $a) {
            $detail = $a['detail'] ?? [];
            if (is_string($detail)) $detail = json_decode($detail, true) ?: [];
            $attr[] = [
                'value' => (string)($a['value'] ?? ''),
                'detail' => is_array($detail) ? array_values($detail) : [],
            ];
        }

        $attrValues = [];
        $seen = [];
        foreach (($info['attrValue'] ?? []) as $v) {
            $detail = $v['detail'] ?? [];
            if (is_string($detail)) $detail = json_decode($detail, true) ?: [];
            $detail = is_array($detail) ? array_values($detail) : [];
            $key = implode(',', $detail);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $attrValues[] = [
                'detail' => $detail,
                'price' => $price,
                'ot_price' => (string)($v['ot_price'] ?? $v['price'] ?? $base['price']),
                'cost' => 0,
                'stock' => $stock,
                'image' => (string)($v['image'] ?? $info['image']),
                'is_default_select' => (int)($v['is_default_select'] ?? 0),
                'is_show' => 1,
                'bar_code' => '',
                'volume' => (float)($v['volume'] ?? 0),
                'weight' => (float)($v['weight'] ?? 0),
            ];
        }
        if (!$attrValues) {
            $output->writeln('error: 基础商品缺少 SKU');
            return 1;
        }

        $data = [
            'store_name' => $info['store_name'],
            'image' => $info['image'],
            'slider_image' => is_array($info['slider_image'] ?? null) ? $info['slider_image'] : explode(',', (string)($info['slider_image'] ?? '')),
            'store_info' => (string)($info['store_info'] ?? ''),
            'keyword' => (string)($info['keyword'] ?? ''),
            'brand_id' => (int)($info['brand_id'] ?? 0),
            'cate_id' => (int)($info['cate_id'] ?? 0),
            'unit_name' => (string)($info['unit_name'] ?? '件'),
            'spec_type' => (int)($info['spec_type'] ?? 0),
            'attr' => $attr,
            'attrValue' => $attrValues,
            'content' => $info['content'] ?? '',
            'mer_id' => (int)$info['mer_id'],
            'mer_status' => 1,
            'mer_cate_id' => [],
            'mer_labels' => [],
            'is_show' => 1,
            'status' => 1,
            'is_gift_bag' => 0,
            'delivery_free' => (int)($info['delivery_free'] ?? 1),
            'delivery_way' => is_array($info['delivery_way'] ?? null) ? $info['delivery_way'] : [2],
            'temp_id' => (int)($info['temp_id'] ?? 0),
            'extension_type' => (int)($info['extension_type'] ?? 0),
            'video_link' => (string)($info['video_link'] ?? ''),
            'guarantee_template_id' => (int)($info['guarantee_template_id'] ?? 0),
            'rate' => 5.0,
            'sort' => 0,
            'rank' => 0,
            'give_coupon_ids' => [],
            'svip_price_type' => 0,
            'member_price_setting' => 0,
            'refund_switch' => (int)($info['refund_switch'] ?? 0),
            'product_type' => 1,
            'old_product_id' => $productId,
        ];

        // 5) 创建秒杀商品（原生 createSeckillProduct：product_type=1 + 免审上架）
        /** @var StoreSeckillProductRepository $seckillProductRepo */
        $seckillProductRepo = app()->make(StoreSeckillProductRepository::class);
        $seckillProductRepo->createSeckillProduct($activeId, [$data], 1);
        app()->make(StoreSeckillActiveRepository::class)->updateActiveChart($activeId);

        $newId = (int)Db::name('store_product')
            ->where('active_id', $activeId)
            ->where('product_type', 1)
            ->where('old_product_id', $productId)
            ->order('product_id desc')
            ->value('product_id');

        $output->writeln('ok: active=' . $activeId . ' slot=' . $slotId . ' product=' . $newId
            . ' base=' . $productId . ' price=' . $price . ' stock=' . $stock
            . ' once=' . $once . ' all=' . $all . ' window=' . $startDay . '~' . $endDay);
        return 0;
    }

    /**
     * 硬删除秒杀商品及其从属数据（仅用于秒杀副本，不触碰基础商品）
     */
    private function hardDeleteProducts(array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return;
        foreach ([
            'store_product_attr',
            'store_product_attr_value',
            'store_product_attr_result',
            'store_product_content',
            'store_product_cate',
            'store_spu',
        ] as $table) {
            Db::name($table)->whereIn('product_id', $ids)->delete();
        }
        Db::name('store_product')->whereIn('product_id', $ids)->delete();
    }
}
