<?php
// +----------------------------------------------------------------------
// | 每食达二开：客户类型档位价取价服务（X-006 档位价 + D-048 快照）
// | 规则依据：
// |   D-038  档位价为唯一取价基准，命中即短路会员价/SVIP 价
// |   D-034  四类客户 wholesale/chain/restaurant/canteen；未认证不显示价格
// |   D-005  已认证无配价 → 咨询报价（price=0），禁止回落 CRMEB 原价
// |   D-070  档位价低于 cost 时按 cost 兜底（仅内部判断，不下发）
// |   D-006  cost 对任何客户端不下发（响应中统一剥离）
// +----------------------------------------------------------------------

namespace app\common\repositories\store\product;

use app\common\dao\store\product\ProductTierPriceDao;
use app\common\repositories\BaseRepository;
use think\exception\ValidateException;
use think\facade\Db;

class ProductTierPriceRepository extends BaseRepository
{
    //price_visible 附加口径：1=正常 2=未认证（完善资质后查看直供价） 3=已认证无配价（咨询报价）
    const VISIBLE_OK = 1;
    const VISIBLE_NO_CERT = 2;
    const VISIBLE_NO_PRICE = 3;

    public function __construct(ProductTierPriceDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * P0-A 档位名称：与 D-034 客户类型枚举一一对应（文案同小程序 buyer-cert 页/审核口径）
     * 不含「价」字——小程序四页统一按「我的价 · {tier_label}价」拼接，避免出现「餐饮门店价价」
     */
    const CUSTOMER_TYPE_LABELS = [
        'restaurant' => '餐饮门店',
        'chain' => '餐饮连锁',
        'canteen' => '食堂集采',
        'wholesale' => '二批渠道',
    ];

    /**
     * 2026-12-16 按件数档位价：不再按客户类型命名档位；统一返回空串。
     * 新小程序/后台展示「按件数价」；旧客户端仅显示「我的价」。
     */
    private function tierLabel(string $customerType): string
    {
        return '';
    }

    /**
     * P0-A base_price：跨客户类型 min_qty=1 档最低价（D-660 起价）+ D-070 成本兜底
     * @param array $rows guestTierRows() 结果（含商品级 attr_unique='' 与 SKU 级）
     * @param array $uniques 需要计算的 SKU unique；空=仅商品级
     * @param array $costMap unique => 内部成本（仅兜底用，不下发）
     * @return array ['map'=>[unique=>float], 'min'=>float]
     */
    private function guestBasePrices(array $rows, array $uniques, array $costMap = []): array
    {
        $productRows = [];
        $skuRows = [];
        foreach ($rows as $row) {
            $u = (string)($row['attr_unique'] ?? '');
            if ($u === '') $productRows[] = $row;
            else $skuRows[$u][] = $row;
        }
        $minOf = function (array $source) {
            $price = 0;
            foreach ($source as $row) {
                $p = (float)$row['price'];
                if ($price <= 0 || $p < $price) $price = $p;
            }
            return $price;
        };
        $map = [];
        $min = 0;
        if (!$uniques) {
            $price = $minOf($productRows);
            $cost = (float)($costMap[''] ?? 0);
            if ($price > 0 && $cost > 0 && $price < $cost) $price = $cost; // D-070
            return ['map' => [], 'min' => $price];
        }
        foreach ($uniques as $u) {
            $source = !empty($skuRows[$u]) ? $skuRows[$u] : $productRows;
            $price = $minOf($source);
            $cost = (float)($costMap[$u] ?? 0);
            if ($price > 0 && $cost > 0 && $price < $cost) $price = $cost; // D-070
            $map[$u] = $price;
            if ($price > 0 && ($min <= 0 || $price < $min)) $min = $price;
        }
        return ['map' => $map, 'min' => $min];
    }

    /**
     * 解析某 SKU 某客户类型的档位价（含 D-070 cost 兜底）
     * @param int $productId
     * @param string $unique SKU unique（商品级规则 attr_unique=''）
     * @param int $cartNum
     * @param string $customerType
     * @param float $cost 内部成本价（兜底用，不下发）
     * @return array|null hit=档位行, price=最终成交单价, price_visible
     */
    public function resolveTier(int $productId, string $unique, int $cartNum, string $customerType, $cost = 0): ?array
    {
        if ($customerType === '') return null;
        $row = $this->dao->hitTier($productId, $unique, $cartNum, $customerType);
        if (!$row) return ['hit' => null, 'price' => 0, 'price_visible' => self::VISIBLE_NO_PRICE];
        $rawPrice = (float)$row['price'];
        $price = $rawPrice;
        $cost = (float)$cost;
        if ($cost > 0 && $price < $cost) $price = $cost; // D-070 成本兜底
        $row['price_version'] = (int)$row['price_version'];
        return ['hit' => $row, 'price' => $price, 'raw_price' => $rawPrice, 'price_visible' => self::VISIBLE_OK];
    }

    /**
     * 多件优惠「原价」：同一取价口径下 qty=1 档位的成交单价（「券 vs 多件优惠 取最优」方案 B 用）
     * 口径对齐 applyToCart：SKU 级优先/商品级回落 → 大客户专属价覆盖 → D-070 成本兜底。
     * 与 applyToCart 的区别：固定按 1 件取档，即「不用多件优惠」时的单价。
     *
     * @param int $productId
     * @param string $unique SKU unique（商品级规则 attr_unique=''）
     * @param string $customerType 买家客户类型
     * @param float $cost 内部成本价（D-070 成本兜底用，不下发）
     * @param int $uid 买家 uid（大客户专属价用）
     * @return array{price:float,raw_price:float,tier_min_qty:int,price_version:int,source:string}
     *   source: tier=命中 qty=1 档位价；customer_group=大客户专属价；none=无档位/无专属价（调用方回落基础价）
     */
    public function basePrice(int $productId, string $unique, string $customerType, $cost = 0, int $uid = 0): array
    {
        $empty = ['price' => 0.0, 'raw_price' => 0.0, 'tier_min_qty' => 0, 'price_version' => 0, 'source' => 'none'];
        if ($customerType === '') return $empty;
        $row = $this->dao->hitTier($productId, $unique, 1, $customerType);
        $cost = (float)$cost;
        $rawTier = $row ? (float)$row['price'] : 0.0;
        $tierPrice = $rawTier;
        if ($row && $cost > 0 && $tierPrice < $cost) $tierPrice = $cost; // D-070 成本兜底
        $tierMinQty = $row ? (int)$row['min_qty'] : 0;
        $version = $row ? (int)$row['price_version'] : 0;

        // 大客户专属价：按买家分组取价，qty=1 基准同样覆盖（方案10 §2）
        $cp = $this->customerPriceRow($uid, $productId, $unique);
        if ($cp) {
            $base = $row ? $tierPrice : 0.0;
            if ($base <= 0) {
                $base = (float)Db::name('store_product')->where('product_id', $productId)->value('min_price');
            }
            $rawPrice = (int)$cp['price_type'] === 2
                ? round($base * (1 - (float)$cp['value'] / 100), 2)
                : (float)$cp['value'];
            $price = $this->applyCustomerPrice($cp, (float)$base, $cost);
            return [
                'price' => round($price, 2),
                'raw_price' => round($rawPrice, 2),
                'tier_min_qty' => $tierMinQty,
                'price_version' => $version,
                'source' => 'customer_group',
            ];
        }
        if (!$row) return $empty;
        return [
            'price' => round($tierPrice, 2),
            'raw_price' => round($rawTier, 2),
            'tier_min_qty' => $tierMinQty,
            'price_version' => $version,
            'source' => 'tier',
        ];
    }

    /** 买家所属分组 ID 列表 */
    private function groupIdsOf(int $uid): array
    {
        if ($uid <= 0) return [];
        return array_values(array_unique(array_map('intval',
            Db::name('meishida_buyer_group_member')->where('uid', $uid)->column('group_id'))));
    }

    /** 命中大客户专属价：SKU 级优先，其次商品级 */
    private function customerPriceRow(int $uid, int $productId, string $unique): ?array
    {
        $gids = $this->groupIdsOf($uid);
        if (!$gids) return null;
        $q = Db::name('meishida_customer_price')
            ->where('product_id', $productId)->where('status', 1)->whereIn('group_id', $gids);
        $row = null;
        if ($unique !== '') {
            $row = (clone $q)->where('sku_unique', $unique)->find();
        }
        if (!$row) $row = (clone $q)->where('sku_unique', '')->find();
        return $row ?: null;
    }

    /**
     * 负利润前置拦截（2026-12-05 拍板）：
     * 成交价低于成本且无平台审核通过记录 → 禁止下单
     */
    public function assertBelowCostApproved(array $item): void
    {
        if (isset($item['product']['product_type']) && (int)$item['product']['product_type'] !== 0) return;
        if (!empty($item['product']['is_price_negotiable'])) return;
        // 用配置原价判断（D-070 成本兜底后的展示价会掩盖“低于成本定价”）
        $price = (float)($item['productAttr']['price_raw'] ?? $item['productAttr']['price'] ?? 0);
        $cost = (float)($item['productAttr']['cost'] ?? ($item['cost_price'] ?? 0));
        $productId = (int)($item['product_id'] ?? 0);
        if ($cost <= 0 && $productId > 0) {
            $cost = (float)Db::name('store_product')->where('product_id', $productId)->value('cost');
        }
        if ($price <= 0 || $cost <= 0 || $price >= $cost) return;
        $sku = (string)($item['productAttr']['unique'] ?? '');
        $approved = Db::name('meishida_below_cost_log')
            ->where('product_id', $productId)
            ->whereIn('sku_unique', [$sku, ''])
            ->where('action', 2)
            ->where('sale_price', '>=', $price)
            ->order('log_id desc')->find();
        if (!$approved) {
            $name = mb_substr((string)($item['product']['store_name'] ?? '未知'), 0, 16);
            throw new ValidateException('商品【' . $name . '】价格低于成本，需平台审核通过后才能下单');
        }
    }

    /** 按专属价/折扣点数计算并做 D-070 成本兜底 */
    private function applyCustomerPrice(?array $row, float $base, float $cost): float
    {
        if (!$row) return $base;
        $value = (float)$row['value'];
        $price = (int)$row['price_type'] === 2 ? $base * (1 - $value / 100) : $value;
        $price = round($price, 2);
        if ($price < 0) $price = 0;
        if ($cost > 0 && $price < $cost) $price = $cost; // D-070
        return $price;
    }

    /**
     * 购物车行注入档位价（覆盖 productAttr.price），并写 tier_snapshot
     * 仅普通商品（product_type=0、非议价）适用；活动订单价由活动模块负责
     * @param array $item 购物车行（含 product_id / cart_num / product / productAttr）
     * @param mixed $user 用户模型/数组（含 customer_type）
     * @return bool 是否命中档位价
     */
    public function applyToCart(&$item, $user): bool
    {
        if (!isset($item['productAttr'])) return false;
        // productAttr 可能是数组（getMerchantCartList 转后）或 think 关系模型（checkCartList），
        // 二者均可 ArrayAccess 读写，仅拦截其他类型
        $pa = $item['productAttr'];
        if (!is_array($pa) && !($pa instanceof \ArrayAccess)) return false;
        if (isset($item['product']['product_type']) && (int)$item['product']['product_type'] !== 0) return false;
        if (!empty($item['product']['is_price_negotiable'])) return false;

        $customerType = (string)($user['customer_type'] ?? '');
        $unique = (string)($pa['unique'] ?? '');
        $cartNum = (int)($item['cart_num'] ?? 1);
        $cost = (float)($pa['cost'] ?? ($item['cost_price'] ?? 0));
        $productId = (int)$item['product_id'];
        $result = $this->resolveTier($productId, $unique, $cartNum, $customerType, $cost);

        if ($customerType === '') {
            // D-034 未认证：price 仍为 0（不可按价下单），另下发 base_price 供购物车/确认页展示起价
            $item['productAttr']['price'] = 0;
            $item['productAttr']['price_visible'] = self::VISIBLE_NO_CERT;
            $guestMap = $this->dao->batchGuestMinPrice([$productId]);
            $guestPrice = (float)($guestMap[$productId] ?? 0);
            if ($guestPrice > 0 && $cost > 0 && $guestPrice < $cost) $guestPrice = $cost; // D-070
            $item['productAttr']['base_price'] = $guestPrice;
            $item['productAttr']['is_mine'] = 0;
            $item['productAttr']['tier_label'] = '';
            return false;
        }

        // 大客户专属价：按买家分组取价，覆盖默认档位（方案10 §2）
        $cp = $this->customerPriceRow((int)($user['uid'] ?? 0), $productId, $unique);
        if ($cp) {
            $base = ($result && $result['hit'] !== null) ? (float)$result['price'] : 0;
            if ($base <= 0) $base = (float)Db::name('store_product')->where('product_id', $productId)->value('min_price');
            $rawPrice = $cp && (int)$cp['price_type'] === 2
                ? round((float)$base * (1 - (float)$cp['value'] / 100), 2)
                : (float)$cp['value'];
            $price = $this->applyCustomerPrice($cp, (float)$base, $cost);
            $item['productAttr']['price_raw'] = $rawPrice;
            $item['productAttr']['price'] = $price;
            $item['productAttr']['price_visible'] = self::VISIBLE_OK;
            // P0-A：大客户专属价同样属于「我的价」，档位名按客户类型下发
            $item['productAttr']['is_mine'] = 1;
            $item['productAttr']['tier_label'] = $this->tierLabel($customerType);
            $item['productAttr']['base_price'] = 0; // 已认证行按 price/is_mine 展示，base_price 仅在列表/详情下发
            $item['productAttr']['tier_snapshot'] = [
                'customer_type' => $customerType,
                'tier_type' => $result && $result['hit'] ? (int)$result['hit']['min_qty'] : 0,
                'price_version' => $result && $result['hit'] ? (int)$result['hit']['price_version'] : 0,
                'taken_at' => date('Y-m-d H:i:s'),
                'unit_price' => $price,
                'source' => 'customer_group',
                'group_id' => (int)$cp['group_id'],
                'price_type' => (int)$cp['price_type'],
                'value' => (float)$cp['value'],
            ];
            return true;
        }

        if ($result['hit'] === null) {
            // D-005 已认证无配价：咨询报价，禁止回落原价
            $item['productAttr']['price'] = 0;
            $item['productAttr']['price_visible'] = self::VISIBLE_NO_PRICE;
            $item['productAttr']['is_mine'] = 0;
            $item['productAttr']['tier_label'] = '';
            $item['productAttr']['base_price'] = 0;
            return false;
        }

        $item['productAttr']['price'] = $result['price'];
        if (isset($result['raw_price'])) $item['productAttr']['price_raw'] = (float)$result['raw_price'];
        $item['productAttr']['price_visible'] = self::VISIBLE_OK;
        // 2026-12-16 按件数档位价：所有已认证买家共用通用档（内部键 restaurant），不再按客户类型区分
        $item['productAttr']['is_mine'] = 1;
        $item['productAttr']['tier_label'] = $this->tierLabel($customerType);
        $item['productAttr']['base_price'] = 0;
        // D-048 取价快照要素（随 cart_info 落库）
        $item['productAttr']['tier_snapshot'] = [
            'customer_type' => 'all',
            'tier_type' => (int)$result['hit']['min_qty'],
            'price_version' => (int)$result['hit']['price_version'],
            'taken_at' => date('Y-m-d H:i:s'),
            'unit_price' => $result['price'],
        ];
        return true;
    }

    /**
     * D-048 一致性校验：下单前重查档位表与 check 时定格价格比对，封 600s 缓存窗口
     * @param array $merchantCartList check 缓存中的商户购物车列表
     * @param mixed $user
     */
    public function verifyPrices(array $merchantCartList, $user): void
    {
        foreach ($merchantCartList as $merchantCart) {
            foreach ($merchantCart['list'] ?? [] as $cart) {
                if (isset($cart['product']['product_type']) && (int)$cart['product']['product_type'] !== 0) continue;
                // D-509：拿样商品副本使用拿样价，不参与档位价一致性校验
                if (\think\facade\Db::name('meishida_sample_activity')
                    ->where('sample_product_id', (int)($cart['product_id'] ?? 0))
                    ->where('status', 1)->where('is_del', 0)->count() > 0) {
                    continue;
                }
                if (!empty($cart['product']['is_price_negotiable'])) continue;
                if (!isset($cart['productAttr']['price'])) continue;
                $cost = (float)($cart['cost_price'] ?? ($cart['productAttr']['cost'] ?? 0));
                $customerType = (string)($user['customer_type'] ?? '');
                $expect = $this->resolveTier(
                    (int)$cart['product_id'],
                    (string)($cart['productAttr']['unique'] ?? ''),
                    (int)($cart['cart_num'] ?? 1),
                    $customerType,
                    $cost
                );
                $current = (float)$cart['productAttr']['price'];
                $expectPrice = $expect ? (float)$expect['price'] : (float)($cart['productAttr']['price'] ?? 0);
                // 大客户专属价优先：与购物车取价口径保持一致
                $cp = $this->customerPriceRow(
                    (int)($user['uid'] ?? 0),
                    (int)$cart['product_id'],
                    (string)($cart['productAttr']['unique'] ?? '')
                );
                if ($cp) {
                    $base = ($expect && $expect['hit']) ? (float)$expect['price'] : 0;
                    if ($base <= 0) {
                        $base = (float)Db::name('store_product')->where('product_id', (int)$cart['product_id'])->value('min_price');
                    }
                    $expectPrice = $this->applyCustomerPrice($cp, (float)$base, $cost);
                }
                // 「券 vs 多件优惠 取最优」方案 B（券更优）：成交价 = qty=1 原价（非阶梯价），
                // 校验原价未变；与 check 定格价不一致仍按「重新确认订单」回退重新比价。
                $multiBuyWaived = !empty($cart['productAttr']['multi_buy_waived']);
                if ($multiBuyWaived) {
                    $baseInfo = $this->basePrice(
                        (int)$cart['product_id'],
                        (string)($cart['productAttr']['unique'] ?? ''),
                        $customerType,
                        $cost,
                        (int)($user['uid'] ?? 0)
                    );
                    $basePrice = (float)($baseInfo['price'] ?? 0);
                    $expectPrice = $basePrice > 0
                        ? $basePrice
                        : (float)($cart['productAttr']['base_unit_price'] ?? $current);
                }
                if (bccomp((string)$current, (string)$expectPrice, 2) !== 0) {
                    // P1-9：明示「原价 → 现价 → 差额 + 生效档位」，供确认页二次确认弹窗；
                    // 保留「价格已更新 / 重新确认订单」关键字，兼容旧前端按关键字回退重开确认页的逻辑。
                    $name = mb_substr((string)($cart['product']['store_name'] ?? '商品'), 0, 16);
                    $tierQty = (!$multiBuyWaived && $expect && !empty($expect['hit'])) ? (int)$expect['hit']['min_qty'] : 0;
                    $msg = '商品【' . $name . '】价格已更新：原价 ¥' . number_format($current, 2, '.', '')
                        . ' → 现价 ¥' . number_format($expectPrice, 2, '.', '');
                    if ($tierQty > 0) {
                        $msg .= '（生效档位 ≥' . $tierQty . ' 件 ¥' . number_format($expectPrice, 2, '.', '') . '/件）';
                    }
                    $msg .= '，差额 ¥' . number_format(abs($expectPrice - $current), 2, '.', '') . '，请重新确认订单';
                    throw new \think\exception\ValidateException($msg);
                }
            }
        }
    }

    /**
     * 详情页档位数据：登录价 + tier_ladder（商品级 attr_unique='' 规则）
     * @return array|null price=登录档成交价; ladder=[['min_qty'=>1,'price'=>..],...]
     */
    public function detailTier(int $productId, $userInfo, $cost = 0): ?array
    {
        $customerType = (string)($userInfo['customer_type'] ?? '');
        if ($customerType === '') {
            // D-660 游客：返回跨客户类型起价；阶梯不对游客下发（登录后展示）
            $guestMap = $this->dao->batchGuestMinPrice([$productId]);
            $guestPrice = (float)($guestMap[$productId] ?? 0);
            $cost = (float)$cost;
            if ($guestPrice > 0 && $cost > 0 && $guestPrice < $cost) $guestPrice = $cost; // D-070
            return [
                'price' => $guestPrice,
                'price_visible' => $guestPrice > 0 ? self::VISIBLE_OK : self::VISIBLE_NO_PRICE,
                'ladder' => [],
            ];
        }
        // 全部有效档位（商品级 + SKU 级），按档位聚合取同档最低价
        $rows = $this->dao->tierRows($productId, $customerType);
        if (!$rows) {
            return ['price' => 0, 'price_visible' => self::VISIBLE_NO_PRICE, 'ladder' => []];
        }
        $byQty = [];
        foreach ($rows as $row) {
            $q = (int)$row['min_qty'];
            $p = (float)$row['price'];
            if (!isset($byQty[$q]) || $p < $byQty[$q]) $byQty[$q] = $p;
        }
        ksort($byQty);
        $cost = (float)$cost;
        $ladder = [];
        foreach ($byQty as $q => $p) {
            if ($cost > 0 && $p < $cost) $p = $cost; // D-070
            $ladder[] = ['min_qty' => $q, 'price' => $p];
        }
        $price = (float)$ladder[0]['price'];
        // 大客户专属价（商品级）覆盖默认档位展示价
        $cp = $this->customerPriceRow((int)($userInfo['uid'] ?? 0), $productId, '');
        if ($cp) {
            $price = $this->applyCustomerPrice($cp, $price, $cost);
        }
        return ['price' => $price, 'price_visible' => self::VISIBLE_OK, 'ladder' => $ladder, 'customer_group' => $cp ? 1 : 0];
    }

    /**
     * D-412 多规格详情：按 SKU unique 批量取档位价（一次 SQL，按 attr_unique 分组）
     * 口径与 detailTier 一致：SKU 级优先，商品级回落；D-070 cost 兜底；D-005 无配价
     * @param int $productId
     * @param array $uniques SKU unique 列表
     * @param mixed $userInfo
     * @param array $costMap unique => 内部成本（仅兜底用，不下发）
     * @return array ['map'=>[unique=>['price'=>float,'price_visible'=>int,'ladder'=>array,
     *   'base_price'=>float,'is_mine'=>int,'tier_label'=>string]],'price'=>float,'price_visible'=>int,
     *   'base_price'=>float,'is_mine'=>int,'tier_label'=>string]
     *   P0-A：base_price=未认证/未定档跨客户类型起价；is_mine=1=已按本人 customer_type 定档；
     *         tier_label=档位名（如「餐饮门店」，前端拼「我的价 · X价」）
     */
    public function detailTierMap(int $productId, array $uniques, $userInfo, array $costMap = []): array
    {
        $customerType = (string)($userInfo['customer_type'] ?? '');
        $uniques = array_values(array_unique(array_filter(array_map('strval', $uniques), function ($u) {
            return $u !== '';
        })));
        $map = [];
        if ($customerType === '') {
            // D-660 游客：按 SKU 给跨客户类型起价，阶梯不对游客下发（登录后展示）
            if (!$uniques) {
                $guestMap = $this->dao->batchGuestMinPrice([$productId]);
                $guestPrice = (float)($guestMap[$productId] ?? 0);
                $cost = (float)($costMap[''] ?? 0);
                if ($guestPrice > 0 && $cost > 0 && $guestPrice < $cost) $guestPrice = $cost;
                return [
                    'map' => $map,
                    'price' => $guestPrice,
                    'price_visible' => $guestPrice > 0 ? self::VISIBLE_OK : self::VISIBLE_NO_PRICE,
                    // P0-A 未认证/未定档：看到的起价即 base_price，无本人档位价
                    'base_price' => $guestPrice,
                    'is_mine' => 0,
                    'tier_label' => '',
                ];
            }
            $base = $this->guestBasePrices($this->dao->guestTierRows($productId), $uniques, $costMap);
            $minPrice = 0;
            foreach ($uniques as $u) {
                $price = (float)($base['map'][$u] ?? 0);
                if ($price <= 0) {
                    $map[$u] = ['price' => 0, 'price_visible' => self::VISIBLE_NO_PRICE, 'ladder' => [],
                        'base_price' => 0, 'is_mine' => 0, 'tier_label' => ''];
                    continue;
                }
                $map[$u] = ['price' => $price, 'price_visible' => self::VISIBLE_OK, 'ladder' => [],
                    'base_price' => $price, 'is_mine' => 0, 'tier_label' => ''];
                if ($minPrice <= 0 || $price < $minPrice) $minPrice = $price;
            }
            return [
                'map' => $map,
                'price' => $minPrice,
                'price_visible' => $minPrice > 0 ? self::VISIBLE_OK : self::VISIBLE_NO_PRICE,
                'base_price' => (float)$base['min'],
                'is_mine' => 0,
                'tier_label' => '',
            ];
        }

        $rows = $this->dao->tierRows($productId, $customerType);
        // P0-A：已认证买家同时给出「未认证/未定档起价」作为 base_price 基线（批量一条 SQL）
        $base = $this->guestBasePrices($this->dao->guestTierRows($productId), $uniques, $costMap);
        $tierLabel = $this->tierLabel($customerType);
        $productRows = [];
        $skuRows = [];
        foreach ($rows as $row) {
            $u = (string)$row['attr_unique'];
            if ($u === '') $productRows[] = $row;
            else $skuRows[$u][] = $row;
        }

        // 大客户专属价（按买家分组，SKU 级优先）
        $cpRows = [];
        $gids = $this->groupIdsOf((int)($userInfo['uid'] ?? 0));
        if ($gids) {
            $cpList = Db::name('meishida_customer_price')
                ->where('product_id', $productId)->where('status', 1)->whereIn('group_id', $gids)
                ->select()->toArray();
            foreach ($cpList as $cpRow) $cpRows[(string)$cpRow['sku_unique']] = $cpRow;
        }

        $minPrice = 0;
        $anyPrice = false;
        foreach ($uniques as $u) {
            $source = !empty($skuRows[$u]) ? $skuRows[$u] : $productRows;
            $cp = $cpRows[$u] ?? ($cpRows[''] ?? null);
            $cost = (float)($costMap[$u] ?? 0);
            $basePrice = (float)($base['map'][$u] ?? 0);
            if (!$source) {
                if (!$cp) {
                    $map[$u] = ['price' => 0, 'price_visible' => self::VISIBLE_NO_PRICE, 'ladder' => [],
                        'base_price' => $basePrice, 'is_mine' => 0, 'tier_label' => ''];
                    continue;
                }
                $cpBase = (float)Db::name('store_product')->where('product_id', $productId)->value('min_price');
                $price = $this->applyCustomerPrice($cp, $cpBase, $cost);
                $map[$u] = ['price' => $price, 'price_visible' => self::VISIBLE_OK, 'ladder' => [],
                    'customer_group' => 1, 'base_price' => $basePrice, 'is_mine' => 1, 'tier_label' => $tierLabel];
                if (!$anyPrice || $price < $minPrice) {
                    $minPrice = $price;
                    $anyPrice = true;
                }
                continue;
            }
            $byQty = [];
            foreach ($source as $row) {
                $q = (int)$row['min_qty'];
                $p = (float)$row['price'];
                if (!isset($byQty[$q]) || $p < $byQty[$q]) $byQty[$q] = $p;
            }
            ksort($byQty);
            $ladder = [];
            $price = 0;
            foreach ($byQty as $q => $p) {
                if ($cost > 0 && $p < $cost) $p = $cost; // D-070 成本兜底
                $ladder[] = ['min_qty' => $q, 'price' => $p];
                if ($q === 1) $price = $p;
            }
            if ($price <= 0) {
                $map[$u] = ['price' => 0, 'price_visible' => self::VISIBLE_NO_PRICE, 'ladder' => $ladder,
                    'base_price' => $basePrice, 'is_mine' => 0, 'tier_label' => ''];
                continue;
            }
            if ($cp) {
                $price = $this->applyCustomerPrice($cp, $price, $cost);
            }
            $map[$u] = ['price' => $price, 'price_visible' => self::VISIBLE_OK, 'ladder' => $ladder,
                'customer_group' => $cp ? 1 : 0, 'base_price' => $basePrice, 'is_mine' => 1, 'tier_label' => $tierLabel];
            if (!$anyPrice || $price < $minPrice) {
                $minPrice = $price;
                $anyPrice = true;
            }
        }

        return [
            'map' => $map,
            'price' => $anyPrice ? $minPrice : 0,
            'price_visible' => $anyPrice ? self::VISIBLE_OK : self::VISIBLE_NO_PRICE,
            'base_price' => (float)$base['min'],
            'is_mine' => $anyPrice ? 1 : 0,
            'tier_label' => $anyPrice ? $tierLabel : '',
        ];
    }

    /**
     * P1-9 下单前实时价复核：按 SKU + 数量取当前生效价（口径与 applyToCart / detailTierMap 一致）
     * - 生效档位 = min_qty <= qty 的最高档（与 hitTier 一致）；
     * - 大客户专属价：SKU 级优先、商品级回落，覆盖档位价；
     * - D-070 cost 兜底（cost 仅内部入参，不下发，D-006）；
     * - D-660 游客/未认证只给跨客户类型起价，阶梯不下发；
     * - 返回 effective_range（当前档位区间）与 next（下一档：need_qty/price/save_unit）。
     * @param int $productId
     * @param string $unique SKU unique（空 = 商品级）
     * @param int $qty 当前购买数量
     * @param mixed $userInfo 买家（游客传 null）
     * @param float $cost 内部成本（兜底用，不下发）
     * @return array{price:float,price_visible:int,ladder:array,is_mine:int,tier_label:string,
     *   base_price:float,customer_group:int,effective_min_qty:int,effective_range:array,next:?array}
     */
    public function recheckTier(int $productId, string $unique, int $qty, $userInfo, $cost = 0): array
    {
        $qty = max(1, $qty);
        $customerType = (string)($userInfo['customer_type'] ?? '');
        $cost = (float)$cost;
        $empty = [
            'price' => 0.0,
            'price_visible' => self::VISIBLE_NO_PRICE,
            'ladder' => [],
            'is_mine' => 0,
            'tier_label' => '',
            'base_price' => 0.0,
            'customer_group' => 0,
            'effective_min_qty' => 0,
            'effective_range' => [],
            'next' => null,
        ];
        if ($customerType === '') {
            // D-660 游客/未认证：只给跨客户类型起价，阶梯不对游客下发
            $guestMap = $this->dao->batchGuestMinPrice([$productId]);
            $price = (float)($guestMap[$productId] ?? 0);
            if ($price > 0 && $cost > 0 && $price < $cost) $price = $cost; // D-070
            $empty['price'] = round($price, 2);
            $empty['price_visible'] = $price > 0 ? self::VISIBLE_OK : self::VISIBLE_NO_PRICE;
            $empty['base_price'] = round($price, 2);
            return $empty;
        }

        $rows = $this->dao->tierRows($productId, $customerType);
        $productRows = [];
        $skuRows = [];
        foreach ($rows as $row) {
            $u = (string)($row['attr_unique'] ?? '');
            if ($u === '') $productRows[] = $row;
            else $skuRows[$u][] = $row;
        }
        $source = !empty($skuRows[$unique]) ? $skuRows[$unique] : $productRows;
        $byQty = [];
        foreach ($source as $row) {
            $q = (int)$row['min_qty'];
            $p = (float)$row['price'];
            if (!isset($byQty[$q]) || $p < $byQty[$q]) $byQty[$q] = $p;
        }
        ksort($byQty);
        $ladder = [];
        foreach ($byQty as $q => $p) {
            if ($cost > 0 && $p < $cost) $p = $cost; // D-070
            $ladder[] = ['min_qty' => (int)$q, 'price' => round((float)$p, 2)];
        }

        $cp = $this->customerPriceRow((int)($userInfo['uid'] ?? 0), $productId, $unique);
        if (!$ladder) {
            if (!$cp) return $empty;
            $base = (float)Db::name('store_product')->where('product_id', $productId)->value('min_price');
            $price = $this->applyCustomerPrice($cp, $base, $cost);
            return [
                'price' => round($price, 2),
                'price_visible' => $price > 0 ? self::VISIBLE_OK : self::VISIBLE_NO_PRICE,
                'ladder' => [],
                'is_mine' => 1,
                'tier_label' => $this->tierLabel($customerType),
                'base_price' => 0.0,
                'customer_group' => 1,
                'effective_min_qty' => 0,
                'effective_range' => [],
                'next' => null,
            ];
        }

        // 生效档位：min_qty <= qty 的最高档；qty 低于最低起订档 → 无价（与 hitTier 一致）
        $idx = -1;
        foreach ($ladder as $i => $row) {
            if ($qty >= (int)$row['min_qty']) $idx = $i;
        }
        if ($idx < 0) return array_merge($empty, ['ladder' => $ladder]);

        $effective = $ladder[$idx];
        $base = (float)$effective['price'];
        $price = $cp ? $this->applyCustomerPrice($cp, $base, $cost) : $base;
        // 当前档位区间：[from, 下一档 min_qty − 1]；末档 to=0 表示「from 件起」
        $rangeEnd = isset($ladder[$idx + 1]) ? (int)$ladder[$idx + 1]['min_qty'] - 1 : 0;
        $next = null;
        if (isset($ladder[$idx + 1])) {
            $nrow = $ladder[$idx + 1];
            $nprice = $cp ? $this->applyCustomerPrice($cp, (float)$nrow['price'], $cost) : (float)$nrow['price'];
            $next = [
                'min_qty' => (int)$nrow['min_qty'],
                'price' => round($nprice, 2),
                'need_qty' => max(0, (int)$nrow['min_qty'] - $qty),
                'save_unit' => round($price - $nprice, 2),
            ];
        }
        return [
            'price' => round($price, 2),
            'price_visible' => self::VISIBLE_OK,
            'ladder' => $ladder,
            'is_mine' => 1,
            'tier_label' => $this->tierLabel($customerType),
            'base_price' => 0.0,
            'customer_group' => $cp ? 1 : 0,
            'effective_min_qty' => (int)$effective['min_qty'],
            'effective_range' => ['from' => (int)$effective['min_qty'], 'to' => $rangeEnd],
            'next' => $next,
        ];
    }

    /**
     * D-401 列表档位价切片：spu/lst、recommend、商户商品、搜索共用一处注入
     * 四态口径（与详情 D-384 detailTier 对齐）：
     *   游客/未认证 → price=跨客户类型起价, price_visible=1, ot_price=0（D-660/D-662）；无配价 → 0/3
     *   登录已认证   → 档位最低价（min_qty=1 档，D-070 cost 兜底）, price_visible=1
     *   已认证无配价 → price/ot_price=0, price_visible=3（D-005 咨询报价，禁止回落原价）
     * 非普通商品/议价商品维持 CRMEB 原生价（登录可见），不套档位价
     * cost 一律不下发（D-006）；已认证态批量一条 SQL 防 N+1
     * 兼容两种行结构：spu 行（嵌套 product 数组）与商品行（顶层 cost/product_type）
     */
    public function applyListPrices(array &$list, $userInfo): void
    {
        $isGuest = empty($userInfo);
        $customerType = $isGuest ? '' : (string)($userInfo['customer_type'] ?? '');
        $map = [];
        $baseMap = [];
        $ids = [];
        foreach ($list as $item) {
            $pid = (int)($item['product_id'] ?? 0);
            if ($pid > 0) $ids[$pid] = true;
        }
        // P0-A base_price：未认证/未定档的跨客户类型起价（一条批量 SQL；D-070 成本兜底在下方逐行做）
        if ($ids) $baseMap = $this->dao->batchGuestMinPrice(array_keys($ids));
        if ($isGuest || $customerType === '') {
            // D-660/D-662 游客与登录未认证：都展示跨客户类型 min_qty=1 起价（与 base_price 同一查询，不重复查）
            $map = $baseMap;
        } elseif ($customerType !== '') {
            if ($ids) $map = $this->dao->batchMinPrice(array_keys($ids), $customerType);
        }
        // D-678 第二档阶梯（min_qty>1），用于商品卡「≥N件 ¥x」
        $nextMap = [];
        if ($ids) {
            $nextMap = ($isGuest || $customerType === '')
                ? $this->dao->batchNextTier(array_keys($ids))
                : $this->dao->batchNextTier(array_keys($ids), $customerType);
        }
        // 大客户专属价（商品级）：批量一次查，覆盖列表展示价
        $cpMap = [];
        $uid = $isGuest ? 0 : (int)($userInfo['uid'] ?? 0);
        if ($uid > 0 && $ids) {
            $gids = $this->groupIdsOf($uid);
            if ($gids) {
                $cpList = Db::name('meishida_customer_price')
                    ->whereIn('product_id', array_keys($ids))->where('status', 1)
                    ->whereIn('group_id', $gids)->where('sku_unique', '')->select()->toArray();
                foreach ($cpList as $cpRow) $cpMap[(int)$cpRow['product_id']] = $cpRow;
            }
        }
        foreach ($list as &$item) {
            $pid = (int)($item['product_id'] ?? 0);
            $normal = (int)($item['product_type'] ?? 0) === 0
                && empty($item['product']['is_price_negotiable'])
                && empty($item['is_price_negotiable']);
            $cost = (float)($item['product']['cost'] ?? $item['cost'] ?? 0);
            if ($isGuest || $customerType === '') {
                // D-660 起价：有档位价即展示（D-070 成本兜底，不下发 cost）；无配价仍咨询报价
                if ($normal && isset($map[$pid])) {
                    $price = (float)$map[$pid];
                    if ($cost > 0 && $price < $cost) $price = $cost;
                    $ot = 0;
                    $visible = self::VISIBLE_OK;
                } elseif ($normal) {
                    $price = 0; $ot = 0; $visible = self::VISIBLE_NO_PRICE;
                } else {
                    $price = (float)($item['price'] ?? 0);
                    $ot = (float)($item['ot_price'] ?? 0);
                    $visible = self::VISIBLE_OK;
                }
            } elseif ($normal && (isset($map[$pid]) || isset($cpMap[$pid]))) {
                $price = isset($map[$pid]) ? (float)$map[$pid] : (float)Db::name('store_product')->where('product_id', $pid)->value('min_price');
                if ($cost > 0 && $price < $cost) $price = $cost; // D-070 成本兜底
                if (isset($cpMap[$pid])) {
                    $price = $this->applyCustomerPrice($cpMap[$pid], $price, $cost);
                }
                $ot = (float)($item['ot_price'] ?? 0);
                $visible = self::VISIBLE_OK;
            } elseif ($normal) {
                $price = 0; $ot = 0; $visible = self::VISIBLE_NO_PRICE;
            } else {
                $price = (float)($item['price'] ?? 0);
                $ot = (float)($item['ot_price'] ?? 0);
                $visible = self::VISIBLE_OK;
            }
            $item['price'] = $price;
            $item['ot_price'] = $ot;
            $item['price_visible'] = $visible;
            // D-678 第二档阶梯：仅普通商品、价格可见、且确比首档便宜时下发
            $nextQty = 0;
            $nextPrice = 0;
            if ($normal && $visible === self::VISIBLE_OK && isset($nextMap[$pid])) {
                $q = (int)$nextMap[$pid]['qty'];
                $p = (float)$nextMap[$pid]['price'];
                if ($cost > 0 && $p < $cost) $p = $cost; // D-070
                if ($q > 1 && $p > 0 && $price > 0 && $p < $price - 0.0001) {
                    $nextQty = $q;
                    $nextPrice = $p;
                }
            }
            $item['tier_next_qty'] = $nextQty;
            $item['tier_next_price'] = $nextPrice;
            // P0-A 我的价三字段：base_price=未认证/未定档起价；is_mine=已按本人档位定档；tier_label=档位名
            $basePrice = 0;
            if ($normal && isset($baseMap[$pid])) {
                $basePrice = (float)$baseMap[$pid];
                if ($cost > 0 && $basePrice < $cost) $basePrice = $cost; // D-070
            }
            $isMine = ($customerType !== '' && $normal && $visible === self::VISIBLE_OK && $price > 0) ? 1 : 0;
            $tierLabel = $isMine ? $this->tierLabel($customerType) : '';
            $item['base_price'] = $basePrice;
            $item['is_mine'] = $isMine;
            $item['tier_label'] = $tierLabel;
            if (!empty($item['product']) && is_array($item['product'])) {
                unset($item['product']['cost']);
                $item['product']['price'] = $price;
                $item['product']['ot_price'] = $ot;
                // 嵌套商品行同步（spu 行结构由列表卡片直接读顶层，兼容读 product 的旧卡片）
                $item['product']['base_price'] = $basePrice;
                $item['product']['is_mine'] = $isMine;
                $item['product']['tier_label'] = $tierLabel;
            }
            unset($item['cost']);
        }
        unset($item);
    }
}
