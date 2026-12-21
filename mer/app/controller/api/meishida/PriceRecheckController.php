<?php
// +----------------------------------------------------------------------
// | 每食达二开：P1-9 下单前实时价复核（惠农三批一波，2026-12-13）
// | 路由：GET /api/meishida/price/recheck（允许游客；登录后按本人客户类型档位价）
// | 口径：
// |   - 与「我的价」同源：ProductTierPriceRepository::recheckTier（档位价/大客户专属价，D-034/D-005/D-070）
// |   - D-006：cost 只做内部兜底，入参出参都不出现
// |   - D-660：游客/未认证只返回跨客户类型起价，阶梯不下发
// |   - 开关 price_recheck.switch（默认关）：关闭时 enabled=0 且不判 price_changed，前端不弹窗不传参
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaCommissionConfigRepository;
use app\common\repositories\store\product\ProductTierPriceRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class PriceRecheckController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /**
     * 实时价复核
     * 入参：product_id（必填）、unique（SKU，空=商品级）、qty（默认 1）、expected_price（可选，前端当时展示的单价）
     * 出参：当前生效单价 / 档位区间文案 / 阶梯（登录态）/ 再买 N 件更便宜 / price_changed 与差价
     */
    public function recheck()
    {
        $productId = (int)$this->request->param('product_id/d', 0);
        if ($productId <= 0) return app('json')->fail('缺少商品ID');
        $unique = trim((string)$this->request->param('unique/s', ''));
        $qty = max(1, (int)$this->request->param('qty/d', 1));
        $expectedRaw = $this->request->param('expected_price');

        // 开关（后台「每食达 → 佣金/推广参数 → 下单前价格复核」可配，默认关）
        $enabled = false;
        $threshold = 0.01;
        try {
            $cfg = app()->make(MeishidaCommissionConfigRepository::class);
            $enabled = $cfg->getBool('price_recheck.switch', false);
            $threshold = max(0, $cfg->getFloat('price_recheck.diff_threshold', 0.01));
        } catch (\Throwable $e) {
            $enabled = false;
        }

        $product = Db::name('store_product')->where('product_id', $productId)
            ->field('product_id,mer_id,store_name,product_type,is_price_negotiable,price,cost,is_used,status')
            ->find();
        if (!$product) return app('json')->fail('商品不存在或已下架');

        $logged = ($this->request->hasMacro('isLogin') && $this->request->isLogin());
        $userInfo = $logged ? $this->request->userInfo() : null;
        $tierApplicable = (int)$product['product_type'] === 0 && empty($product['is_price_negotiable']);

        if (!$tierApplicable) {
            // 活动商品/议价商品不套档位价（与 applyToCart 一致），按原生价返回、不判价变
            $price = round((float)$product['price'], 2);
            return app('json')->success([
                'enabled' => $enabled ? 1 : 0,
                'product_id' => $productId,
                'unique' => $unique,
                'qty' => $qty,
                'tier_applicable' => 0,
                'price' => $this->money($price),
                'price_visible' => $price > 0 ? ProductTierPriceRepository::VISIBLE_OK : ProductTierPriceRepository::VISIBLE_NO_PRICE,
                'is_mine' => 0,
                'tier_label' => '',
                'base_price' => $this->money(0),
                'customer_group' => 0,
                'effective_min_qty' => 0,
                'tier_range_text' => '',
                'ladder' => [],
                'next_tier' => null,
                'price_changed' => 0,
                'expected_price' => '',
                'diff_unit' => $this->money(0),
                'diff_amount' => $this->money(0),
                'diff_threshold' => $this->money($threshold),
                'server_time' => date('Y-m-d H:i:s'),
            ]);
        }

        $hit = app()->make(ProductTierPriceRepository::class)
            ->recheckTier($productId, $unique, $qty, $userInfo, (float)$product['cost']);
        $price = (float)$hit['price'];
        $rangeText = $this->rangeText($hit['effective_range'], $price);
        // 阶梯区间文案（每档：from-to 件；末档 from 件起）
        $ladder = [];
        $rows = array_values($hit['ladder']);
        foreach ($rows as $i => $row) {
            $to = isset($rows[$i + 1]) ? (int)$rows[$i + 1]['min_qty'] - 1 : 0;
            $ladder[] = [
                'min_qty' => (int)$row['min_qty'],
                'price' => $this->money($row['price']),
                'range_text' => $to > 0 ? ((int)$row['min_qty'] . '-' . $to . '件') : ((int)$row['min_qty'] . '件起'),
            ];
        }
        $nextTier = null;
        if (!empty($hit['next'])) {
            $next = $hit['next'];
            $nextTier = [
                'min_qty' => (int)$next['min_qty'],
                'price' => $this->money($next['price']),
                'need_qty' => (int)$next['need_qty'],
                'save_unit' => $this->money($next['save_unit']),
                'text' => ((int)$next['need_qty'] > 0 && (float)$next['save_unit'] > 0)
                    ? ('再买 ' . (int)$next['need_qty'] . ' 件 ¥' . $this->money($next['price']) . '/件')
                    : '',
            ];
        }

        // 价格变动判定（仅开关开且前端给了 expected_price 时）
        $priceChanged = 0;
        $expectedPrice = '';
        $diffUnit = 0.0;
        $diffAmount = 0.0;
        if ($enabled && $expectedRaw !== null && $expectedRaw !== '' && is_numeric($expectedRaw) && $price > 0) {
            $expected = round((float)$expectedRaw, 2);
            $expectedPrice = $this->money($expected);
            $diffUnit = round($price - $expected, 2);
            if (abs($diffUnit) > $threshold + 0.000001) {
                $priceChanged = 1;
                $diffAmount = round($diffUnit * $qty, 2);
            } else {
                $diffUnit = 0.0;
            }
        }

        return app('json')->success([
            'enabled' => $enabled ? 1 : 0,
            'product_id' => $productId,
            'mer_id' => (int)$product['mer_id'],
            'unique' => $unique,
            'qty' => $qty,
            'tier_applicable' => 1,
            'price' => $this->money($price),
            'price_visible' => (int)$hit['price_visible'],
            'is_mine' => (int)$hit['is_mine'],
            'tier_label' => (string)$hit['tier_label'],
            'base_price' => $this->money($hit['base_price']),
            'customer_group' => (int)$hit['customer_group'],
            'effective_min_qty' => (int)$hit['effective_min_qty'],
            'tier_range_text' => $rangeText,
            'ladder' => $ladder,
            'next_tier' => $nextTier,
            'price_changed' => $priceChanged,
            'expected_price' => $expectedPrice,
            'diff_unit' => $this->money($diffUnit),
            'diff_amount' => $this->money($diffAmount),
            'diff_threshold' => $this->money($threshold),
            'server_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 当前生效档位区间文案：1-5件 ¥89.00/件 / 6件起 ¥85.00/件 */
    private function rangeText(array $range, float $price): string
    {
        if (empty($range) || $price <= 0) return '';
        $from = (int)($range['from'] ?? 0);
        $to = (int)($range['to'] ?? 0);
        if ($from <= 0) return '';
        $qtyText = $to > 0 ? ($from . '-' . $to . '件') : ($from . '件起');
        return $qtyText . ' ¥' . $this->money($price) . '/件';
    }

    /** 金额统一两位小数字符串（不下发浮点误差） */
    private function money($value): string
    {
        return number_format(round((float)$value, 2), 2, '.', '');
    }
}
