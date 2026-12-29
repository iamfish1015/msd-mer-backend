<?php
// +----------------------------------------------------------------------
// | 每食达二开：对外取价服务（2026-12-23 老板拍板：取消多档位价 →「一个规格一个价」）
// |
// | 变更口径（取代 X-006 档位价体系；旧规则 D-034/D-038/D-048/D-070 中的档位部分全部作废）：
// |   - eb_product_tier_price / eb_meishida_price_tier 只读归档，不再参与任何取价、校验与下发；
// |   - 单价唯一取数：该 SKU 的售价 eb_store_product_attr_value.price；
// |     SKU 缺价 → 回落商品价 eb_store_product.price，并记一条 warning（便于对账排查）；
// |   - 列表取价：商品价 eb_store_product.price（= 各 SKU 售价最低值），不再查档位表；
// |   - 详情/列表/供货卡不再下发阶梯（ladder 恒为空数组、tier_next_* 恒为 0）；
// |   - 仍保留：
// |       D-034 未认证不下发成交价（可看起价、不可按价下单）；
// |       D-005 无可售价格 → 咨询报价（price=0 + price_visible=3）；
// |       D-006 成本价对任何客户端不下发；
// |       大客户专属价 meishida_customer_price（按买家分组，与档位无关）；
// |       负毛利转平台人工审核（assertBelowCostApproved）。
// +----------------------------------------------------------------------

namespace app\common\repositories\store\product;

use app\common\dao\store\product\ProductTierPriceDao;
use app\common\repositories\BaseRepository;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class ProductTierPriceRepository extends BaseRepository
{
    //price_visible 附加口径：1=正常 2=未认证（完善资质后查看直供价） 3=无可售价格（咨询报价）
    const VISIBLE_OK = 1;
    const VISIBLE_NO_CERT = 2;
    const VISIBLE_NO_PRICE = 3;

    /** 请求内单价缓存：productId|unique => float（同一请求内同 SKU 只查一次） */
    private array $skuPriceCache = [];

    public function __construct(ProductTierPriceDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * 2026-12-23 档位价下线后档位名恒为空串。
     * 保留方法名是为了让小程序「我的价 · {tier_label}价」的拼接逻辑无感（拼出来就是「我的价」）。
     */
    private function tierLabel(string $customerType): string
    {
        return '';
    }

    // ==================================================================
    // 取价：唯一口径
    // ==================================================================

    /**
     * 该 SKU 的对外单价（唯一取价口径）。
     * SKU 未配售价时回落商品价，并记 warning（档位价停用后的兜底口径）。
     */
    public function skuUnitPrice(int $productId, string $unique): float
    {
        $cacheKey = $productId . '|' . $unique;
        if (array_key_exists($cacheKey, $this->skuPriceCache)) {
            return $this->skuPriceCache[$cacheKey];
        }
        $price = 0.0;
        if ($productId > 0) {
            $query = Db::name('store_product_attr_value')->where('product_id', $productId);
            if ($unique !== '') {
                $query->where('unique', $unique);
            }
            $price = (float)($query->order('value_id', 'asc')->value('price') ?? 0);
        }
        if ($price <= 0) {
            $price = $this->productUnitPrice($productId);
            if ($productId > 0) {
                Log::warning('[tier_price_retired] SKU 未配售价，单价回落商品价：product_id=' . $productId
                    . ' unique=' . $unique . ' fallback_price=' . number_format($price, 2, '.', ''));
            }
        }
        return $this->skuPriceCache[$cacheKey] = round($price, 2);
    }

    /** 商品级对外单价（列表/兜底用）：eb_store_product.price = 各 SKU 售价最低值 */
    public function productUnitPrice(int $productId): float
    {
        if ($productId <= 0) return 0.0;
        return round((float)(Db::name('store_product')->where('product_id', $productId)->value('price') ?? 0), 2);
    }

    /** 买家所属分组 ID 列表 */
    private function groupIdsOf(int $uid): array
    {
        if ($uid <= 0) return [];
        return array_values(array_unique(array_map('intval',
            Db::name('meishida_buyer_group_member')->where('uid', $uid)->column('group_id'))));
    }

    /** 命中大客户专属价：SKU 级优先，其次商品级（与档位价无关，2026-12-23 保留） */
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

    /** 按专属价/折扣点数换算（成本兜底随档位价下线，不再用 cost 抬高价格） */
    private function applyCustomerPrice(?array $row, float $base): float
    {
        if (!$row) return $base;
        $value = (float)$row['value'];
        $price = (int)$row['price_type'] === 2 ? $base * (1 - $value / 100) : $value;
        $price = round($price, 2);
        return $price < 0 ? 0.0 : $price;
    }

    /**
     * 统一「我的价」解析（购物车/详情/列表/复核共用同一条口径）。
     *
     * @param int    $productId
     * @param string $unique   SKU unique（'' 视为单规格/商品级）
     * @param mixed  $userInfo 买家（游客/未登录传 null）
     * @param bool   $orderable true=下单口径（未认证不可按价下单，price=0）；false=展示口径
     * @return array{price:float,sku_price:float,price_visible:int,is_mine:int,tier_label:string,customer_group:int}
     */
    public function resolveUnitPrice(int $productId, string $unique, $userInfo, bool $orderable = false): array
    {
        $skuPrice = $this->skuUnitPrice($productId, $unique);
        $customerType = (string)($userInfo['customer_type'] ?? '');
        $result = [
            'price' => 0.0,
            'sku_price' => $skuPrice,
            'price_visible' => self::VISIBLE_NO_PRICE,
            'is_mine' => 0,
            'tier_label' => '',
            'customer_group' => 0,
        ];
        // D-034 未认证：可看起价，不可按价下单
        if ($customerType === '') {
            $result['price'] = $orderable ? 0.0 : $skuPrice;
            $result['price_visible'] = $orderable
                ? self::VISIBLE_NO_CERT
                : ($skuPrice > 0 ? self::VISIBLE_OK : self::VISIBLE_NO_PRICE);
            return $result;
        }
        // 大客户专属价：按买家分组取价
        $cp = $this->customerPriceRow((int)($userInfo['uid'] ?? 0), $productId, $unique);
        $price = $cp ? $this->applyCustomerPrice($cp, $skuPrice) : $skuPrice;
        $result['price'] = $price;
        $result['price_visible'] = $price > 0 ? self::VISIBLE_OK : self::VISIBLE_NO_PRICE;
        $result['is_mine'] = $price > 0 ? 1 : 0;
        $result['tier_label'] = $this->tierLabel($customerType);
        $result['customer_group'] = $cp ? 1 : 0;
        return $result;
    }

    // ==================================================================
    // 下单链路
    // ==================================================================

    /**
     * 负利润前置拦截（2026-12-05 拍板，2026-12-23 保留）：
     * 成交价低于成本且无平台审核通过记录 → 禁止下单。
     */
    public function assertBelowCostApproved(array $item): void
    {
        if (isset($item['product']['product_type']) && (int)$item['product']['product_type'] !== 0) return;
        if (!empty($item['product']['is_price_negotiable'])) return;
        // 用配置原价判断（成本兜底后的展示价会掩盖「低于成本定价」）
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

    /**
     * 购物车行注入单价（覆盖 productAttr.price）。
     * 2026-12-23：不再按 min_qty 匹配档位，直接取该 SKU 售价（缺价回落商品价 + warning）。
     * 仅普通商品（product_type=0、非议价）适用；活动订单价由活动模块负责。
     *
     * @param array $item 购物车行（含 product_id / cart_num / product / productAttr）
     * @param mixed $user 用户模型/数组（含 customer_type）
     * @return bool 是否写入了可成交单价
     */
    public function applySkuPrice(&$item, $user): bool
    {
        if (!isset($item['productAttr'])) return false;
        // productAttr 可能是数组（getMerchantCartList 转后）或 think 关系模型（checkCartList），
        // 二者均可 ArrayAccess 读写，仅拦截其他类型
        $pa = $item['productAttr'];
        if (!is_array($pa) && !($pa instanceof \ArrayAccess)) return false;
        if (isset($item['product']['product_type']) && (int)$item['product']['product_type'] !== 0) return false;
        if (!empty($item['product']['is_price_negotiable'])) return false;

        $productId = (int)($item['product_id'] ?? 0);
        $unique = (string)($pa['unique'] ?? '');
        $unit = $this->resolveUnitPrice($productId, $unique, $user, true);

        $item['productAttr']['price_visible'] = $unit['price_visible'];
        $item['productAttr']['price_raw'] = $unit['sku_price'];
        $item['productAttr']['is_mine'] = $unit['is_mine'];
        $item['productAttr']['tier_label'] = $unit['tier_label'];
        $item['productAttr']['customer_group'] = $unit['customer_group'];
        $item['productAttr']['base_price'] = $unit['price'] > 0 ? 0.0 : $unit['sku_price'];
        $item['productAttr']['price'] = $unit['price'];
        return $unit['price'] > 0;
    }

    /**
     * 2026-12-23 下单前价格一致性校验（取代 D-048 档位价重查）：
     * 按当前 SKU 售价重算，与 check 定格价不一致 → 「价格已更新，请重新确认订单」。
     */
    public function verifySkuPrices(array $merchantCartList, $user): void
    {
        foreach ($merchantCartList as $merchantCart) {
            foreach ($merchantCart['list'] ?? [] as $cart) {
                if (isset($cart['product']['product_type']) && (int)$cart['product']['product_type'] !== 0) continue;
                // D-509：拿样商品副本使用拿样价，不参与价格一致性校验
                if (\think\facade\Db::name('meishida_sample_activity')
                    ->where('sample_product_id', (int)($cart['product_id'] ?? 0))
                    ->where('status', 1)->where('is_del', 0)->count() > 0) {
                    continue;
                }
                if (!empty($cart['product']['is_price_negotiable'])) continue;
                if (!isset($cart['productAttr']['price'])) continue;

                $current = (float)$cart['productAttr']['price'];
                // 「券 vs 多件优惠 取最优」方案 B（券更优）：成交价已切回 qty=1 基准价，按基准价校验
                $multiBuyWaived = !empty($cart['productAttr']['multi_buy_waived']);
                if ($multiBuyWaived) {
                    $basePrice = (float)($cart['productAttr']['base_unit_price'] ?? 0);
                    $expectPrice = $basePrice > 0 ? $basePrice : $current;
                } else {
                    $unit = $this->resolveUnitPrice(
                        (int)($cart['product_id'] ?? 0),
                        (string)($cart['productAttr']['unique'] ?? ''),
                        $user,
                        true
                    );
                    $expectPrice = $unit['price'];
                }
                if (bccomp((string)$current, (string)$expectPrice, 2) !== 0) {
                    // 保留「价格已更新 / 重新确认订单」关键字，兼容旧前端按关键字回退重开确认页的逻辑
                    $name = mb_substr((string)($cart['product']['store_name'] ?? '商品'), 0, 16);
                    $msg = '商品【' . $name . '】价格已更新：原价 ¥' . number_format($current, 2, '.', '')
                        . ' → 现价 ¥' . number_format($expectPrice, 2, '.', '')
                        . '，差额 ¥' . number_format(abs($expectPrice - $current), 2, '.', '') . '，请重新确认订单';
                    throw new \think\exception\ValidateException($msg);
                }
            }
        }
    }

    /**
     * 「券 vs 多件优惠 取最优」方案 B 用的 qty=1 基准单价。
     * 2026-12-23：取消档位后基准价 = SKU 售价（含大客户专属价），不再有「多件更便宜」的第二档。
     *
     * @return array{price:float,raw_price:float,tier_min_qty:int,price_version:int,source:string}
     *   source: sku=SKU 售价；customer_group=大客户专属价；none=无价
     */
    public function basePrice(int $productId, string $unique, string $customerType, int $uid = 0): array
    {
        $empty = ['price' => 0.0, 'raw_price' => 0.0, 'tier_min_qty' => 0, 'price_version' => 0, 'source' => 'none'];
        if ($productId <= 0 || $customerType === '') return $empty;
        $unit = $this->resolveUnitPrice($productId, $unique, ['customer_type' => $customerType, 'uid' => $uid], true);
        if ($unit['price'] <= 0) return $empty;
        return [
            'price' => round($unit['price'], 2),
            'raw_price' => round($unit['sku_price'], 2),
            'tier_min_qty' => 0,
            'price_version' => 0,
            'source' => $unit['customer_group'] ? 'customer_group' : 'sku',
        ];
    }

    // ==================================================================
    // 读取侧：详情 / 列表 / 实时复核（阶梯一律空）
    // ==================================================================

    /**
     * D-412 多规格详情：按 SKU unique 批量取单价。
     * 2026-12-23：不再下发阶梯（ladder 恒为空数组），对齐「一个规格一个价」。
     *
     * @param int    $productId
     * @param array  $uniques SKU unique 列表
     * @param mixed  $userInfo
     * @return array ['map'=>[unique=>['price','price_visible','ladder','base_price','is_mine','tier_label',
     *   'customer_group']],'price','price_visible','base_price','is_mine','tier_label']
     */
    public function detailTierMap(int $productId, array $uniques, $userInfo): array
    {
        $uniques = array_values(array_unique(array_filter(array_map('strval', $uniques), function ($u) {
            return $u !== '';
        })));
        $map = [];
        $minPrice = 0;
        $anyPrice = false;
        $isGuest = empty($userInfo);

        if (!$uniques) {
            $unit = $this->resolveUnitPrice($productId, '', $userInfo, false);
            $price = (float)$unit['price'];
            return [
                'map' => $map,
                'price' => $price,
                'price_visible' => $unit['price_visible'],
                'base_price' => $price,
                'is_mine' => (int)$unit['is_mine'],
                'tier_label' => (string)$unit['tier_label'],
            ];
        }

        foreach ($uniques as $u) {
            $unit = $this->resolveUnitPrice($productId, $u, $userInfo, false);
            $price = (float)$unit['price'];
            $map[$u] = [
                'price' => $price,
                'price_visible' => $unit['price_visible'],
                'ladder' => [],
                'base_price' => $price,
                'is_mine' => (int)$unit['is_mine'],
                'tier_label' => (string)$unit['tier_label'],
                'customer_group' => (int)$unit['customer_group'],
            ];
            if ($price > 0 && (!$anyPrice || $price < $minPrice)) {
                $minPrice = $price;
                $anyPrice = true;
            }
        }

        return [
            'map' => $map,
            'price' => $anyPrice ? $minPrice : 0,
            'price_visible' => $anyPrice ? self::VISIBLE_OK : self::VISIBLE_NO_PRICE,
            'base_price' => (float)$minPrice,
            'is_mine' => (!$isGuest && $anyPrice) ? 1 : 0,
            'tier_label' => (!$isGuest && $anyPrice) ? $this->tierLabel((string)($userInfo['customer_type'] ?? '')) : '',
        ];
    }

    /**
     * P1-9 下单前实时价复核：按 SKU 取当前生效单价。
     * 2026-12-23：档位下线 → ladder 恒空、effective_min_qty=0、next=null（前端不展示「再买 N 件更便宜」）。
     *
     * @return array{price:float,price_visible:int,ladder:array,is_mine:int,tier_label:string,
     *   base_price:float,customer_group:int,effective_min_qty:int,effective_range:array,next:?array}
     */
    public function recheckTier(int $productId, string $unique, int $qty, $userInfo): array
    {
        $unit = $this->resolveUnitPrice($productId, $unique, $userInfo, false);
        return [
            'price' => round((float)$unit['price'], 2),
            'price_visible' => (int)$unit['price_visible'],
            'ladder' => [],
            'is_mine' => (int)$unit['is_mine'],
            'tier_label' => (string)$unit['tier_label'],
            'base_price' => round((float)$unit['sku_price'], 2),
            'customer_group' => (int)$unit['customer_group'],
            'effective_min_qty' => 0,
            'effective_range' => [],
            'next' => null,
        ];
    }

    /**
     * D-401 列表取价：spu/lst、recommend、商户商品、搜索共用一处注入。
     * 2026-12-23：价格 = 商品价（各 SKU 售价最低值）；tier_next_qty/tier_next_price 恒为 0；
     * 非普通商品/议价商品维持 CRMEB 原生价；cost 一律不下发（D-006）。
     * 2026-12-29：多规格商品补 SKU 级价格区间 price_min/price_max（同价退化为单值）；
     *   登录用户另下发划线价区间 ot_price_min/ot_price_max（游客不下发，D-660）。
     * 兼容两种行结构：spu 行（嵌套 product 数组）与商品行（顶层 cost/product_type）。
     */
    public function applyListPrices(array &$list, $userInfo): void
    {
        $isGuest = empty($userInfo);
        $customerType = $isGuest ? '' : (string)($userInfo['customer_type'] ?? '');

        // 普通商品判定：顶层优先、嵌套 product 兜底（spu 行可能只在嵌套里带 product_type）
        $isNormalItem = function (array $it): bool {
            $ptype = $it['product_type'] ?? ($it['product']['product_type'] ?? 0);
            return (int)$ptype === 0
                && empty($it['product']['is_price_negotiable'])
                && empty($it['is_price_negotiable']);
        };

        // 大客户专属价（商品级 + SKU 级）：与详情/下单 resolveUnitPrice 同口径——
        // 仅已认证（customer_type 非空）生效；同商品/同 SKU 多分组命中取 cp_id 最小的一条（先到先得）
        $cpMap = [];
        $cpSkuMap = [];
        $uid = $isGuest ? 0 : (int)($userInfo['uid'] ?? 0);
        $hasCustomer = $uid > 0 && $customerType !== '';
        $ids = [];
        $normalIds = [];
        foreach ($list as $item) {
            $pid = (int)($item['product_id'] ?? 0);
            if ($pid <= 0) continue;
            $ids[$pid] = true;
            if ($isNormalItem($item)) $normalIds[$pid] = true;
        }
        if ($hasCustomer && $ids) {
            $gids = $this->groupIdsOf($uid);
            if ($gids) {
                // 商品级 + SKU 级专属价一次取回；先到先得不覆盖，与 customerPriceRow() 的 find() 一致
                $cpList = Db::name('meishida_customer_price')
                    ->whereIn('product_id', array_keys($ids))->where('status', 1)
                    ->whereIn('group_id', $gids)->order('cp_id', 'asc')->select()->toArray();
                foreach ($cpList as $cpRow) {
                    $cpPid = (int)$cpRow['product_id'];
                    $cpSku = (string)($cpRow['sku_unique'] ?? '');
                    if ($cpSku === '') {
                        if (!isset($cpMap[$cpPid])) $cpMap[$cpPid] = $cpRow;
                    }
                    if (!isset($cpSkuMap[$cpPid][$cpSku])) $cpSkuMap[$cpPid][$cpSku] = $cpRow;
                }
            }
        }

        // 多规格区间：一次批量取回本页商品的可售 SKU 售价/划线价（隐藏 SKU 不进区间），避免 N+1
        $skuRowsMap = [];
        if ($normalIds) {
            $skuRows = Db::name('store_product_attr_value')
                ->whereIn('product_id', array_keys($normalIds))
                ->where('is_show', 1)
                ->field('product_id,`unique`,price,ot_price,is_default_select')
                ->order('value_id', 'asc')
                ->select()->toArray();
            foreach ($skuRows as $skuRow) {
                $skuRowsMap[(int)$skuRow['product_id']][] = $skuRow;
            }
        }

        foreach ($list as &$item) {
            $pid = (int)($item['product_id'] ?? 0);
            $normal = $isNormalItem($item);
            $price = (float)($item['price'] ?? 0);
            if ($price <= 0 && !empty($item['product']) && is_array($item['product'])) {
                $price = (float)($item['product']['price'] ?? 0);
            }
            if ($price <= 0 && $pid > 0) {
                $price = $this->productUnitPrice($pid);
            }
            $skuRows = $normal ? ($skuRowsMap[$pid] ?? []) : [];
            if ($normal) {
                // 我的价：已认证且命中专属价时，以「默认 SKU」的专属价（SKU 级优先、否则商品级）覆盖
                // price/base_price，与详情/下单 resolveUnitPrice 同口径；无默认 SKU 行时回退商品级专属价
                if ($hasCustomer) {
                    $priced = false;
                    foreach ($skuRows as $sr) {
                        if ((int)($sr['is_default_select'] ?? 0) === 1 && (float)($sr['price'] ?? 0) > 0) {
                            $srUnique = (string)($sr['unique'] ?? '');
                            $cpRow = $cpSkuMap[$pid][$srUnique] ?? ($cpSkuMap[$pid][''] ?? null);
                            if ($cpRow) {
                                $price = $this->applyCustomerPrice($cpRow, (float)$sr['price']);
                                $priced = true;
                            }
                            break;
                        }
                    }
                    if (!$priced) {
                        $fallbackCp = $cpMap[$pid] ?? ($cpSkuMap[$pid][''] ?? null);
                        if ($fallbackCp) $price = $this->applyCustomerPrice($fallbackCp, $price);
                    }
                }
                $ot = 0;
                $visible = $price > 0 ? self::VISIBLE_OK : self::VISIBLE_NO_PRICE;
            } else {
                // D-660：游客不下发划线价
                $ot = $isGuest ? 0 : (float)($item['ot_price'] ?? 0);
                $visible = self::VISIBLE_OK;
            }
            $item['price'] = $price;
            $item['ot_price'] = $ot;
            $item['price_visible'] = $visible;
            // 档位价已下线：第二档/后续档位字段恒为 0（前端拿到 0 即按规格售价展示）
            $item['tier_next_qty'] = 0;
            $item['tier_next_price'] = 0;
            // P0-A 我的价三字段：base_price 与成交价同源；is_mine=已按本人身份取价
            $item['base_price'] = $normal ? $price : 0;
            $isMine = ($customerType !== '' && $normal && $visible === self::VISIBLE_OK && $price > 0) ? 1 : 0;
            $tierLabel = $isMine ? $this->tierLabel($customerType) : '';
            $item['is_mine'] = $isMine;
            $item['tier_label'] = $tierLabel;

            // 2026-12-29 多规格价格区间：SKU 售价最低~最高（同价退化为单值）；划线价仅登录可见
            $priceMin = $normal ? 0.0 : $price;
            $priceMax = $normal ? 0.0 : $price;
            $otPriceMin = 0.0;
            $otPriceMax = 0.0;
            if ($normal && !empty($skuRows)) {
                foreach ($skuRows as $skuRow) {
                    $baseSkuPrice = (float)($skuRow['price'] ?? 0);
                    if ($baseSkuPrice <= 0) continue;
                    $skuFinal = $baseSkuPrice;
                    if ($hasCustomer && isset($cpSkuMap[$pid])) {
                        $skuUnique = (string)($skuRow['unique'] ?? '');
                        $cpRow = $cpSkuMap[$pid][$skuUnique] ?? ($cpSkuMap[$pid][''] ?? null);
                        if ($cpRow) $skuFinal = $this->applyCustomerPrice($cpRow, $baseSkuPrice);
                    }
                    if ($skuFinal <= 0) continue;
                    if ($priceMin <= 0 || $skuFinal < $priceMin) $priceMin = $skuFinal;
                    if ($skuFinal > $priceMax) $priceMax = $skuFinal;
                    if (!$isGuest) {
                        $otRaw = (float)($skuRow['ot_price'] ?? 0);
                        if ($otRaw > $skuFinal + 0.0001) {
                            if ($otPriceMin <= 0 || $otRaw < $otPriceMin) $otPriceMin = $otRaw;
                            if ($otRaw > $otPriceMax) $otPriceMax = $otRaw;
                        }
                    }
                }
            }
            if ($normal && $priceMin <= 0) {
                // 无 SKU 行/无有效 SKU 价：沿用商品价
                $priceMin = $price;
                $priceMax = $price;
            }
            $item['price_min'] = round((float)$priceMin, 2);
            $item['price_max'] = round((float)$priceMax, 2);
            $item['ot_price_min'] = round((float)$otPriceMin, 2);
            $item['ot_price_max'] = round((float)$otPriceMax, 2);

            if (!empty($item['product']) && is_array($item['product'])) {
                unset($item['product']['cost']);
                $item['product']['price'] = $price;
                $item['product']['ot_price'] = $ot;
                // 嵌套商品行同步（spu 行结构由列表卡片直接读顶层，兼容读 product 的旧卡片）
                $item['product']['base_price'] = $item['base_price'];
                $item['product']['is_mine'] = $isMine;
                $item['product']['tier_label'] = $tierLabel;
                $item['product']['price_min'] = $item['price_min'];
                $item['product']['price_max'] = $item['price_max'];
                $item['product']['ot_price_min'] = $item['ot_price_min'];
                $item['product']['ot_price_max'] = $item['ot_price_max'];
            }
            unset($item['cost']);
        }
        unset($item);
    }
}
