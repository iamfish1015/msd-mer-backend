<?php
// +----------------------------------------------------------------------
// | 每食达 P2-2：社区团购（团长开团 / 团员 / 提货点 / 未成团退款）
// | 2026-12-12 角色7修复：
// |   P1-1 T+6 结算到期把团长分润写入 role_income（可提现），退款冲正反向扣回；
// |   P1-2 团购订单支付入口（复用小程序微信支付，attach=groupbuy；受限时降级联系客服）；
// |   P1-4 提货价/团价下限（26 号口径）：提货价 ≥ max((成本+商户承担)×1.05, 最低售价×0.8)，团价 ≥ 提货价×1.03。
// | 2026-12-12 交叉审核 #3 收口（P1）：商户承担成本口径可配置化，
// |   不硬改 3.50 常量；默认 per_item=沿用同城配送「商户运费默认值」（=现值，行为不变），
// |   可切 per_order 按 26 号文档「¥7/单 ÷ 基准件数」折算（26 号样例：1 单 10 件 → ¥0.70/件）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\IdentityConflictGuard;
use crmeb\services\PayService;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class GroupBuyRepository
{
    const POINT = 'meishida_pickup_point';
    const ACTIVITY = 'meishida_group_activity';
    const ORDER = 'meishida_group_order';
    const SETTLEMENT = 'meishida_group_settlement';

    const STATUS_TEXT = [0 => '草稿', 1 => '进行中', 2 => '已成团', 3 => '未成团', 4 => '已取消', 5 => '已完成'];
    const ORDER_STATUS_TEXT = [0 => '待支付', 1 => '已支付', 2 => '已退款', 3 => '已取消', 4 => '已提货'];

    /** 团长身份校验（一级/二级且已备案） */
    public function assertLeader(int $uid): array
    {
        $profile = Db::name('meishida_leader_profile')->where('uid', $uid)->where('is_del', 0)->find();
        if (!$profile) throw new ValidateException('你还不是团长，暂不能开团');
        if ((int)$profile['status'] !== 1) throw new ValidateException('团长资格待平台备案，暂不能开团');
        return $profile;
    }

    /**
     * 提货价/团价下限（26 号《社区团购计费与分润测算样例》§1 口径）
     *   提货价下限 = max((商品成本 + 商户承担成本) × 1.05, 最低售价 × 0.80)
     *   团价下限   = 提货价 × 1.03
     * 成本/最低售价优先取 SKU 级（sku_unique），否则取商品级；成本缺失按 0。
     *
     * 商户承担成本（交叉审核 #3 口径可配置，2026-12-12）：
     *   - 默认（兼容现值）：按件，取同城配送规则「商户运费默认值」（默认 3.50/件）；
     *   - 可切 26 号文档口径：按单固定额（默认 ¥7/单）÷ 基准件数（默认 10 件）折算每件；
     *   - 也可用 group.floor_merchant_bear_per_item 直接覆盖按件口径（0=不覆盖，走配送规则）。
     * 配置项见 MeishidaCommissionConfigRepository（group_key=group），缺行时全部走代码默认值，
     * 因此未执行配置 SQL 的环境行为与改动前完全一致。
     * @return array 含各分项与最终下限，供前后端双校验（只回算价，不暴露成本明细给 C 端时由控制器裁剪）
     */
    public function priceFloor(int $productId, string $skuUnique = ''): array
    {
        $product = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)
            ->field('product_id,mer_id,store_name,price,cost,min_price')->find();
        if (!$product) throw new ValidateException('商品不存在或已下架');
        $cost = (float)($product['cost'] ?? 0);
        $minPrice = (float)($product['min_price'] ?? 0);
        $skuPrice = 0.0;
        if ($skuUnique !== '') {
            $sku = Db::name('store_product_attr_value')->where('product_id', $productId)
                ->where('unique', $skuUnique)->find();
            if (!$sku) throw new ValidateException('商品规格不存在');
            if ((float)($sku['cost'] ?? 0) > 0) $cost = (float)$sku['cost'];
            if ((float)($sku['min_price'] ?? 0) > 0) $minPrice = (float)$sku['min_price'];
            $skuPrice = (float)($sku['price'] ?? 0);
        }
        // 最低售价未设置时回落到售价（与 ProductPricingRepository 同口径）
        if ($minPrice <= 0) $minPrice = $skuPrice > 0 ? $skuPrice : (float)($product['price'] ?? 0);
        // 同城配送「商户运费默认值」：仅在未配置 group.floor_merchant_bear_per_item 时作为按件兜底（=改动前行为）
        $ruleFee = 0.0;
        try {
            $rule = app()->make(CityDeliveryRuleRepository::class)->get();
            $ruleFee = max(0, (float)($rule['merchant_freight_default_fee'] ?? 0));
        } catch (\Throwable $e) {
            // 配送规则缺失按 0 处理
        }
        $cfg = $this->merchantBearConfig();
        if (!$cfg['by_order'] && $cfg['per_item'] <= 0) {
            // 未显式配置按件承担额 → 沿用同城配送商户运费默认值（兼容现值，不硬编码 3.50）
            $cfg['per_item'] = $ruleFee;
            $cfg['per_item_source'] = $ruleFee > 0 ? 'delivery_rule' : 'none';
        } elseif ($cfg['by_order']) {
            $cfg['per_item_source'] = 'per_order_config';
        } else {
            $cfg['per_item_source'] = 'per_item_config';
        }
        $calc = self::computePriceFloor($cost, $minPrice, $cfg);
        return array_merge([
            'product_id' => $productId,
            'sku_unique' => $skuUnique,
            'merchant_name' => (string)($product['store_name'] ?? ''),
            'cost' => round($cost, 2),
            'min_price' => round($minPrice, 2),
            'merchant_cost' => round($calc['merchant_cost_per_item'], 2),
            'merchant_cost_source' => $cfg['per_item_source'],
            'bear_mode' => $calc['bear_mode'],
            'bear_config' => [
                'by_order' => $cfg['by_order'] ? 1 : 0,
                'per_item' => round((float)$cfg['per_item'], 4),
                'per_order' => round((float)$cfg['per_order'], 2),
                'ref_qty' => (int)$cfg['ref_qty'],
            ],
        ], $calc);
    }

    /**
     * 商户承担成本口径配置（缺行 → 代码默认值，保证未跑迁移的环境行为不变）
     * @return array{by_order:bool,per_item:float,per_order:float,ref_qty:int,cost_markup:float,min_price_discount:float,group_markup:float,per_item_source:string}
     */
    public function merchantBearConfig(): array
    {
        $cfg = [
            'by_order' => false,
            'per_item' => 0.0,     // 0 = 不覆盖，沿用同城配送「商户运费默认值」（兼容现值）
            'per_order' => 7.0,    // 26 号文档：商户承担配送费 ¥7/单
            'ref_qty' => 10,       // 26 号样例：1 单 10 件
            'cost_markup' => 1.05,
            'min_price_discount' => 0.80,
            'group_markup' => 1.03,
            'per_item_source' => 'delivery_rule',
        ];
        try {
            $repo = app()->make(MeishidaCommissionConfigRepository::class);
            $cfg['by_order'] = $repo->getInt('group.floor_merchant_bear_by_order', 0) === 1;
            $cfg['per_item'] = max(0, $repo->getFloat('group.floor_merchant_bear_per_item', 0.0));
            $cfg['per_order'] = max(0, $repo->getFloat('group.floor_merchant_bear_per_order', 7.0));
            $cfg['ref_qty'] = max(1, $repo->getInt('group.floor_bear_ref_qty', 10));
            $cfg['cost_markup'] = max(1.0, $repo->getFloat('group.floor_cost_markup', 1.05));
            $cfg['min_price_discount'] = min(1.0, max(0.0, $repo->getFloat('group.floor_min_price_discount', 0.80)));
            $cfg['group_markup'] = max(1.0, $repo->getFloat('group.floor_group_markup', 1.03));
        } catch (\Throwable $e) {
            // 配置表缺失/未迁移：全部用默认值（=改动前口径）
        }
        return $cfg;
    }

    /**
     * 纯计算：提货价/团价下限（无 DB 依赖，供单测与双校验复用）
     * @param array $cfg merchantBearConfig() 结果（per_item 必须是已解析的「按件」承担额）
     * @return array{bear_mode:string,merchant_cost_per_item:float,cost_floor:float,min_price_floor:float,pickup_floor:float,group_floor:float,cost_markup_rate:float,min_price_discount:float,group_markup_rate:float,formula_text:string}
     */
    public static function computePriceFloor(float $cost, float $minPrice, array $cfg): array
    {
        $costMarkup = (float)($cfg['cost_markup'] ?? 1.05);
        $minDiscount = (float)($cfg['min_price_discount'] ?? 0.80);
        $groupMarkup = (float)($cfg['group_markup'] ?? 1.03);
        if ($costMarkup < 1.0) $costMarkup = 1.0;
        if ($minDiscount < 0.0) $minDiscount = 0.0;
        if ($minDiscount > 1.0) $minDiscount = 1.0;
        if ($groupMarkup < 1.0) $groupMarkup = 1.0;

        $byOrder = !empty($cfg['by_order']);
        if ($byOrder) {
            $refQty = max(1, (int)($cfg['ref_qty'] ?? 10));
            $perItem = round(max(0.0, (float)($cfg['per_order'] ?? 7.0)) / $refQty, 4);
            $bearMode = 'per_order';
        } else {
            $perItem = round(max(0.0, (float)($cfg['per_item'] ?? 0.0)), 4);
            $bearMode = 'per_item';
        }

        $costFloor = round(($cost + $perItem) * $costMarkup, 2);
        $minPriceFloor = round($minPrice * $minDiscount, 2);
        $pickupFloor = max($costFloor, $minPriceFloor);
        $formulaText = $byOrder
            ? ('商户承担 ¥' . number_format((float)($cfg['per_order'] ?? 7.0), 2) . '/单 ÷ ' . max(1, (int)($cfg['ref_qty'] ?? 10))
                . ' 件 = ¥' . number_format($perItem, 2) . '/件（26 号口径）')
            : ('商户承担 ¥' . number_format($perItem, 2) . '/件（按件口径）');
        return [
            'bear_mode' => $bearMode,
            'merchant_cost_per_item' => $perItem,
            'cost_markup_rate' => $costMarkup,
            'min_price_discount' => $minDiscount,
            'group_markup_rate' => $groupMarkup,
            'cost_floor' => $costFloor,
            'min_price_floor' => $minPriceFloor,
            'pickup_floor' => round($pickupFloor, 2),
            'group_floor' => round($pickupFloor * $groupMarkup, 2),
            'formula_text' => '提货价 ≥ max((成本+' . $formulaText . ')×' . $costMarkup
                . ', 最低售价×' . $minDiscount . ')；团价 ≥ 提货价×' . $groupMarkup,
            'note' => '提货价 ≥ max((成本+品牌承担成本)×' . $costMarkup . ', 最低售价×' . $minDiscount
                . ')；团价 ≥ 提货价×' . $groupMarkup,
        ];
    }

    // ---------------- 提货点 ----------------

    public function pointLst(int $uid): array
    {
        $rows = Db::name(self::POINT)->where('leader_uid', $uid)->where('is_del', 0)
            ->order('point_id desc')->select()->toArray();
        return ['list' => $rows];
    }

    public function pointSave(int $uid, array $data): array
    {
        $this->assertLeader($uid);
        $pointId = (int)($data['point_id'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        $address = trim((string)($data['address'] ?? ''));
        if ($name === '') throw new ValidateException('请填写提货点名称');
        if ($address === '') throw new ValidateException('请填写提货点地址');
        $now = date('Y-m-d H:i:s');
        $payload = [
            'name' => mb_substr($name, 0, 64),
            'region_name' => mb_substr(trim((string)($data['region_name'] ?? '')), 0, 64),
            'community_name' => mb_substr(trim((string)($data['community_name'] ?? '')), 0, 64),
            'address' => mb_substr($address, 0, 255),
            'contact_name' => mb_substr(trim((string)($data['contact_name'] ?? '')), 0, 32),
            'phone' => mb_substr(trim((string)($data['phone'] ?? '')), 0, 20),
            'business_hours' => mb_substr(trim((string)($data['business_hours'] ?? '')), 0, 64),
            'latitude' => (float)($data['latitude'] ?? 0),
            'longitude' => (float)($data['longitude'] ?? 0),
            'status' => 1,
            'update_time' => $now,
        ];
        if ($pointId > 0) {
            $row = Db::name(self::POINT)->where('point_id', $pointId)->where('leader_uid', $uid)
                ->where('is_del', 0)->find();
            if (!$row) throw new ValidateException('提货点不存在');
            Db::name(self::POINT)->where('point_id', $pointId)->update($payload);
            return ['point_id' => $pointId, 'updated' => true];
        }
        $id = (int)Db::name(self::POINT)->insertGetId($payload + [
            'leader_uid' => $uid, 'create_time' => $now, 'is_del' => 0,
        ]);
        return ['point_id' => $id, 'created' => true];
    }

    public function pointRemove(int $uid, int $pointId): bool
    {
        Db::name(self::POINT)->where('point_id', $pointId)->where('leader_uid', $uid)
            ->update(['is_del' => 1, 'update_time' => date('Y-m-d H:i:s')]);
        return true;
    }

    // ---------------- 团活动 ----------------

    public function leaderOverview(int $uid): array
    {
        $this->assertLeader($uid);
        $rows = Db::name(self::ACTIVITY)->where('leader_uid', $uid)->where('is_del', 0)
            ->field('status,count(*) as c')->group('status')->select()->toArray();
        $statusCount = [];
        foreach ($rows as $row) $statusCount[(int)$row['status']] = (int)$row['c'];
        $orderQuery = Db::name(self::ORDER)->alias('o')
            ->join('meishida_group_activity a', 'a.activity_id = o.activity_id')
            ->where('a.leader_uid', $uid)->where('o.is_del', 0);
        $paidNum = (int)(clone $orderQuery)->whereIn('o.status', [1, 4])->count();
        $paidAmount = (float)(clone $orderQuery)->whereIn('o.status', [1, 4])->sum('o.amount');
        $settleBase = Db::name(self::SETTLEMENT)->where('leader_uid', $uid);
        $pendingAmount = (float)(clone $settleBase)->where('status', 0)->sum('gross_margin')
            + (float)(clone $settleBase)->where('status', 0)->sum('leader_share');
        $settledAmount = (float)(clone $settleBase)->where('status', 1)->sum('gross_margin')
            + (float)(clone $settleBase)->where('status', 1)->sum('leader_share');
        // P1-1：已入收益账户的团长分润（T+6 结算入账后可提现）
        $incomeTotal = (float)Db::name('meishida_role_income')->where('uid', $uid)
            ->whereIn('role_key', ['leader_l1', 'leader_l2'])->sum('income_amount');
        return [
            'activity_total' => array_sum($statusCount),
            'active_count' => (int)($statusCount[1] ?? 0),
            'success_count' => (int)(($statusCount[2] ?? 0) + ($statusCount[5] ?? 0)),
            'failed_count' => (int)($statusCount[3] ?? 0),
            'paid_order_count' => $paidNum,
            'paid_amount' => round($paidAmount, 2),
            'settle_pending' => round($pendingAmount, 2),
            'settle_done' => round($settledAmount, 2),
            'income_total' => round($incomeTotal, 2),
            'income_note' => 'T+6 结算到期后团长分润自动进入收益账户，可在收益工作台提现',
        ];
    }

    public function leaderActivities(int $uid, array $where, int $page, int $limit): array
    {
        $this->assertLeader($uid);
        $query = Db::name(self::ACTIVITY)->where('leader_uid', $uid)->where('is_del', 0);
        if (isset($where['status']) && $where['status'] !== '') $query->where('status', (int)$where['status']);
        $count = (int)(clone $query)->count();
        $rows = $query->order('activity_id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$row) $row = $this->formatActivity($row);
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    public function saveActivity(int $uid, array $data): array
    {
        $profile = $this->assertLeader($uid);
        $activityId = (int)($data['activity_id'] ?? 0);
        $productId = (int)($data['product_id'] ?? 0);
        if ($productId <= 0) throw new ValidateException('请选择商品');
        $product = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)
            ->field('product_id,mer_id,store_name,image,price,cost,min_price')->find();
        if (!$product) throw new ValidateException('商品不存在或已下架');
        $groupPrice = round((float)($data['group_price'] ?? 0), 2);
        if ($groupPrice <= 0) throw new ValidateException('请填写团购价');
        $pickupPrice = round((float)($data['pickup_price'] ?? 0), 2);
        if ($pickupPrice <= 0) throw new ValidateException('请填写提货价');
        if ($pickupPrice > $groupPrice) throw new ValidateException('提货价不能高于团购价');
        // P1-4 提货价/团价下限（26 号《社区团购计费与分润测算样例》§1）
        $floor = $this->priceFloor($productId, (string)($data['sku_unique'] ?? ''));
        if ($floor['pickup_floor'] > 0 && $pickupPrice < $floor['pickup_floor']) {
            throw new ValidateException(
                '提货价低于下限 ¥' . number_format($floor['pickup_floor'], 2)
                . '（' . $floor['formula_text']
                . '；成本加成底线 ¥' . number_format($floor['cost_floor'], 2)
                . '，最低售价折后底线 ¥' . number_format($floor['min_price_floor'], 2) . '，取高者）'
            );
        }
        if ($floor['group_floor'] > 0 && $groupPrice < $floor['group_floor']) {
            throw new ValidateException(
                '团购价低于下限 ¥' . number_format($floor['group_floor'], 2) . '（提货价×'
                . $floor['group_markup_rate'] . '）'
            );
        }
        $minMembers = max(1, (int)($data['min_members'] ?? 1));
        $maxMembers = max(0, (int)($data['max_members'] ?? 0));
        if ($maxMembers > 0 && $maxMembers < $minMembers) throw new ValidateException('成团上限不能小于成团人数');
        $endTime = trim((string)($data['end_time'] ?? ''));
        if ($endTime === '' || strtotime($endTime) === false) throw new ValidateException('请设置截团时间');
        if (strtotime($endTime) <= time()) throw new ValidateException('截团时间须晚于当前时间');
        $startTime = trim((string)($data['start_time'] ?? ''));
        if ($startTime === '' || strtotime($startTime) === false) $startTime = date('Y-m-d H:i:s');

        $point = null;
        $pointId = (int)($data['pickup_point_id'] ?? 0);
        if ($pointId > 0) {
            $point = Db::name(self::POINT)->where('point_id', $pointId)->where('leader_uid', $uid)
                ->where('is_del', 0)->find();
            if (!$point) throw new ValidateException('提货点不存在');
        }
        $pickupAddress = $point ? (string)$point['address'] : mb_substr(trim((string)($data['pickup_address'] ?? '')), 0, 255);
        if ($pickupAddress === '') throw new ValidateException('请选择提货点或填写提货地址');
        $pickupTime = trim((string)($data['pickup_time'] ?? ''));

        $now = date('Y-m-d H:i:s');
        $payload = [
            'leader_level' => (int)$profile['level'],
            'mer_id' => (int)$product['mer_id'],
            'product_id' => $productId,
            'sku_unique' => mb_substr(trim((string)($data['sku_unique'] ?? '')), 0, 64),
            'title' => mb_substr(trim((string)($data['title'] ?? '')) ?: (string)$product['store_name'], 0, 100),
            'image' => (string)$product['image'],
            'group_price' => $groupPrice,
            'pickup_price' => $pickupPrice,
            'origin_price' => round((float)($data['origin_price'] ?? $product['price']), 2),
            'min_members' => $minMembers,
            'max_members' => $maxMembers,
            'start_time' => date('Y-m-d H:i:s', strtotime($startTime)),
            'end_time' => date('Y-m-d H:i:s', strtotime($endTime)),
            'pickup_point_id' => $pointId,
            'pickup_address' => $pickupAddress,
            'pickup_time' => $pickupTime !== '' && strtotime($pickupTime) ? date('Y-m-d H:i:s', strtotime($pickupTime)) : null,
            'status' => 1,
            'remark' => mb_substr(trim((string)($data['remark'] ?? '')), 0, 255),
            'update_time' => $now,
        ];
        if ($activityId > 0) {
            $row = Db::name(self::ACTIVITY)->where('activity_id', $activityId)->where('leader_uid', $uid)
                ->where('is_del', 0)->find();
            if (!$row) throw new ValidateException('团活动不存在');
            if (!in_array((int)$row['status'], [0, 1, 4], true)) throw new ValidateException('该团已结束，不能修改');
            Db::name(self::ACTIVITY)->where('activity_id', $activityId)->update($payload);
            return ['activity_id' => $activityId, 'updated' => true];
        }
        $id = (int)Db::name(self::ACTIVITY)->insertGetId($payload + [
            'leader_uid' => $uid, 'create_time' => $now, 'is_del' => 0,
        ]);
        return ['activity_id' => $id, 'created' => true];
    }

    public function activityOrders(int $uid, int $activityId): array
    {
        $activity = Db::name(self::ACTIVITY)->where('activity_id', $activityId)->where('leader_uid', $uid)
            ->where('is_del', 0)->find();
        if (!$activity) throw new ValidateException('团活动不存在');
        $rows = Db::name(self::ORDER)->alias('o')->leftJoin('user u', 'u.uid = o.uid')
            ->where('o.activity_id', $activityId)->where('o.is_del', 0)
            ->field('o.*,u.nickname')->order('o.order_id desc')->limit(200)->select()->toArray();
        foreach ($rows as &$row) $row = $this->formatOrder($row);
        unset($row);
        return ['activity' => $this->formatActivity($activity), 'list' => $rows];
    }

    /** 截团：达到成团数→已成团；未达到→未成团并退款已支付订单 */
    public function closeActivity(int $uid, int $activityId): array
    {
        $activity = Db::name(self::ACTIVITY)->where('activity_id', $activityId)->where('leader_uid', $uid)
            ->where('is_del', 0)->find();
        if (!$activity) throw new ValidateException('团活动不存在');
        if (!in_array((int)$activity['status'], [1, 2], true)) throw new ValidateException('该团已结束');
        $now = date('Y-m-d H:i:s');
        return Db::transaction(function () use ($activity, $activityId, $now) {
            $paidOrders = Db::name(self::ORDER)->where('activity_id', $activityId)->where('is_del', 0)
                ->where('status', 1)->select()->toArray();
            $paidNum = 0;
            $paidAmount = 0.0;
            foreach ($paidOrders as $order) {
                $paidNum += (int)$order['num'];
                $paidAmount += (float)$order['amount'];
            }
            $minMembers = (int)$activity['min_members'];
            if ($paidNum >= $minMembers) {
                Db::name(self::ACTIVITY)->where('activity_id', $activityId)->update([
                    'status' => 2, 'paid_num' => $paidNum,
                    'total_amount' => round($paidAmount, 2), 'update_time' => $now,
                ]);
                return ['activity_id' => $activityId, 'status' => 2, 'status_text' => '已成团',
                    'paid_num' => $paidNum, 'refunded' => 0];
            }
            $refunded = 0;
            foreach ($paidOrders as $order) {
                Db::name(self::ORDER)->where('order_id', (int)$order['order_id'])->update([
                    'status' => 2, 'refund_status' => 2, 'refund_time' => $now, 'update_time' => $now,
                ]);
                $refunded++;
            }
            Db::name(self::ORDER)->where('activity_id', $activityId)->where('status', 0)->where('is_del', 0)
                ->update(['status' => 3, 'update_time' => $now]);
            Db::name(self::ACTIVITY)->where('activity_id', $activityId)->update([
                'status' => 3, 'paid_num' => $paidNum, 'total_amount' => round($paidAmount, 2),
                'update_time' => $now,
            ]);
            return ['activity_id' => $activityId, 'status' => 3, 'status_text' => '未成团',
                'paid_num' => $paidNum, 'refunded' => $refunded];
        });
    }

    /** 团长确认提货（已支付→已提货） */
    public function pickupOrder(int $uid, int $orderId): array
    {
        $order = Db::name(self::ORDER)->alias('o')
            ->join('meishida_group_activity a', 'a.activity_id = o.activity_id')
            ->where('o.order_id', $orderId)->where('a.leader_uid', $uid)
            ->field('o.order_id,o.status')->find();
        if (!$order) throw new ValidateException('团订单不存在');
        if ((int)$order['status'] !== 1) throw new ValidateException('仅已支付订单可确认提货');
        Db::name(self::ORDER)->where('order_id', $orderId)->update([
            'status' => 4, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        $settlement = $this->createSettlement($orderId);
        return ['order_id' => $orderId, 'status' => 4, 'settlement' => $settlement];
    }

    /** 确认提货后生成 T+6 结算单（差价 + 角色分润） */
    public function createSettlement(int $orderId): ?array
    {
        $order = Db::name(self::ORDER)->where('order_id', $orderId)->where('status', 4)->find();
        if (!$order) return null;
        $exists = Db::name(self::SETTLEMENT)->where('order_id', $orderId)->find();
        if ($exists) return $this->formatSettlement($exists);
        $activity = Db::name(self::ACTIVITY)->where('activity_id', (int)$order['activity_id'])->find();
        if (!$activity) return null;
        $product = Db::name('store_product')->where('product_id', (int)$activity['product_id'])
            ->field('cost')->find() ?: [];
        $num = max(1, (int)$order['num']);
        $groupAmount = round((float)$order['unit_price'] * $num, 2);
        $pickupPrice = (float)$activity['pickup_price'] > 0 ? (float)$activity['pickup_price'] : (float)$activity['group_price'];
        $pickupAmount = round($pickupPrice * $num, 2);
        $grossMargin = round(max(0, $groupAmount - $pickupAmount), 2);
        $costAmount = round(max(0, (float)($product['cost'] ?? 0)) * $num, 2);
        $profitAmount = round(max(0, $pickupAmount - $costAmount), 2);

        $rule = app()->make(ProfitRuleRepository::class)->resolve(
            (int)$activity['mer_id'], (int)$activity['product_id'], (string)($activity['sku_unique'] ?? '')
        );
        $shares = ['leader_l1' => 0.0, 'leader_l2' => 0.0, 'platform' => 0.0];
        foreach (($rule['items'] ?? []) as $item) {
            $role = (string)$item['role_key'];
            if (!isset($shares[$role])) continue;
            $value = (int)$item['rate_type'] === 1
                ? $profitAmount * ((float)$item['value'] / 100)
                : (float)$item['value'];
            $shares[$role] += $value;
        }
        $leaderUid = (int)$activity['leader_uid'];
        $leaderLevel = (int)$activity['leader_level'];
        // 团长等级 → l1/l2 映射：与订单分润共用同一纯函数（RoleBindingRepository::mapGroupLeader），
        // 避免两处各写一份口径；团购订单的团长来自活动本身，与订单商户天然一致（无跨店）。
        $parentUid = $leaderLevel === 2
            ? (int)Db::name('meishida_leader_profile')->where('uid', $leaderUid)->value('parent_uid') : 0;
        $l1Uid = RoleBindingRepository::mapGroupLeader('leader_l1', $leaderLevel, $leaderUid, $parentUid);
        $l2Uid = RoleBindingRepository::mapGroupLeader('leader_l2', $leaderLevel, $leaderUid, $parentUid);
        $l1Share = $l1Uid > 0 ? round($shares['leader_l1'], 2) : 0.0;
        $l2Share = $l2Uid > 0 ? round($shares['leader_l2'], 2) : 0.0;
        $leaderShare = $leaderLevel === 2 ? $l2Share : $l1Share;
        $platformShare = round($shares['platform'], 2);
        $merchantAmount = round($profitAmount - $l1Share - $l2Share - $platformShare, 2);
        if ($merchantAmount < 0) $merchantAmount = 0.0;

        $now = date('Y-m-d H:i:s');
        // L-5 结算周期：默认 T+6，平台特批 T+3
        $cycle = (int)Db::name('meishida_leader_profile')->where('uid', $leaderUid)->value('settle_cycle');
        if (!in_array($cycle, [3, 6], true)) $cycle = 6;
        $due = date('Y-m-d H:i:s', strtotime('+' . $cycle . ' days'));
        $settlementId = (int)Db::name(self::SETTLEMENT)->insertGetId([
            'order_id' => $orderId, 'activity_id' => (int)$activity['activity_id'],
            'leader_uid' => $leaderUid, 'leader_level' => $leaderLevel,
            'l1_uid' => $l1Uid, 'l2_uid' => $l2Uid,
            'mer_id' => (int)$activity['mer_id'], 'uid' => (int)$order['uid'],
            'group_amount' => $groupAmount, 'pickup_amount' => $pickupAmount,
            'gross_margin' => $grossMargin, 'cost_amount' => $costAmount,
            'profit_amount' => $profitAmount,
            'leader_share' => $leaderShare, 'l1_share' => $l1Share, 'l2_share' => $l2Share,
            'platform_share' => $platformShare, 'merchant_amount' => $merchantAmount,
            'status' => 0, 'settle_due' => $due,
            'remark' => 'T+' . $cycle . ' 结算：' . ($rule['rule_name'] ?? '默认规则'),
            'create_time' => $now, 'update_time' => $now,
        ]);
        $row = Db::name(self::SETTLEMENT)->where('settlement_id', $settlementId)->find();
        return $row ? $this->formatSettlement($row) : null;
    }

    /**
     * 到期结算：status 0 → 1，并把团长分润写入收益账户（role_income，可提现）
     * P1-1：状态 CAS 保证幂等；账户入账与结算单状态同一事务；单条失败不影响整批。
     */
    public function settleDue(int $limit = 200): array
    {
        $rows = Db::name(self::SETTLEMENT)->where('status', 0)
            ->where('settle_due', '<=', date('Y-m-d H:i:s'))
            ->order('settlement_id asc')->limit($limit)->select()->toArray();
        $now = date('Y-m-d H:i:s');
        $settled = 0;
        $incomeAmount = 0.0;
        foreach ($rows as $row) {
            try {
                $credited = Db::transaction(function () use ($row, $now) {
                    $affected = Db::name(self::SETTLEMENT)->where('settlement_id', (int)$row['settlement_id'])
                        ->where('status', 0)->update([
                            'status' => 1, 'settle_time' => $now, 'update_time' => $now,
                        ]);
                    if (!$affected) return 0.0; // 其他进程已结算
                    return $this->creditSettlementIncome($row, $now);
                });
                $settled++;
                $incomeAmount += $credited;
            } catch (\Throwable $e) {
                // 单条失败留痕，next 轮重试（状态未 CAS 成功则仍为待结算）
                Log::error('[msd:groupbuy-settle] settlement#' . (int)$row['settlement_id'] . ' ' . $e->getMessage());
            }
        }
        return ['scanned' => count($rows), 'settled' => $settled, 'income_amount' => round($incomeAmount, 2)];
    }

    /** 结算单收益入账：l1/l2 团长分润按 uid 写 role_income + role_income_log */
    private function creditSettlementIncome(array $settlement, string $now): float
    {
        $credits = [
            [
                'uid' => (int)$settlement['l1_uid'],
                'role_key' => 'leader_l1',
                'role_name' => '一级团长',
                'amount' => round((float)$settlement['l1_share'], 2),
            ],
            [
                'uid' => (int)$settlement['l2_uid'],
                'role_key' => 'leader_l2',
                'role_name' => '二级团长',
                'amount' => round((float)$settlement['l2_share'], 2),
            ],
        ];
        // B 方案（2026-12-12）：兼身份单笔禁双拿——团长分润入账前统一过身份冲突守卫
        $guard = app()->make(IdentityConflictGuard::class);
        $uidRoles = [];
        foreach ($credits as $credit) {
            if ((int)$credit['uid'] <= 0 || (float)$credit['amount'] <= 0) continue;
            $uidRoles[(int)$credit['uid']][] = (string)$credit['role_key'];
        }
        $total = 0.0;
        foreach ($credits as $credit) {
            if ($credit['uid'] <= 0 || $credit['amount'] <= 0) continue;
            $decision = $guard->judge(
                (int)$credit['uid'],
                (int)$settlement['order_id'],
                (int)$settlement['mer_id'],
                IdentityConflictGuard::T_PLATFORM . ':' . $credit['role_key'],
                [
                    'siblings' => array_values(array_unique($uidRoles[(int)$credit['uid']] ?? [])),
                    'amount' => $credit['amount'],
                    'source' => 'group_settle',
                ]
            );
            if (empty($decision['allow'])) {
                Log::warning('[msd:identity-conflict] 团长结算分润不发 settlement=' . (int)$settlement['settlement_id']
                    . ' uid=' . (int)$credit['uid'] . ' role=' . $credit['role_key']
                    . ' code=' . (string)($decision['code'] ?? ''));
                continue;
            }
            $this->creditRoleIncome(
                $credit['uid'],
                $credit['role_key'],
                $credit['role_name'],
                $credit['amount'],
                (int)$settlement['settlement_id'],
                (int)$settlement['order_id'],
                (int)$settlement['mer_id'],
                (int)$settlement['activity_id'],
                '团购结算单#' . (int)$settlement['settlement_id'] . '（T+6）',
                $now
            );
            $total += $credit['amount'];
        }
        return round($total, 2);
    }

    /**
     * 角色收益入账（账户为准，流水辅助）
     * 流水唯一键为 (biz_scope, role_key, source_type)：
     * 团购结算的业务单号写 group:{团购结算单ID}，不再拿「团订单 order_id」当幂等键
     * （团订单 id 与订单主链 id 数字空间重叠，旧键 uk_order_role 会跨域撞键丢流水）。
     */
    private function creditRoleIncome(int $uid, string $roleKey, string $roleName, float $amount,
        int $settlementId, int $orderId, int $merId, int $activityId, string $remark, string $now): void
    {
        $bizScope = 'group:' . $settlementId;
        $account = Db::name('meishida_role_income')->where('uid', $uid)->where('role_key', $roleKey)->find();
        if ($account) {
            Db::name('meishida_role_income')->where('id', (int)$account['id'])
                ->inc('income_amount', $amount)->update(['update_time' => $now]);
        } else {
            Db::name('meishida_role_income')->insert([
                'uid' => $uid,
                'role_key' => $roleKey,
                'role_name' => $roleName,
                'income_amount' => $amount,
                'status' => 1,
                'create_time' => $now,
                'update_time' => $now,
            ]);
        }
        try {
            Db::name('meishida_role_income_log')->insert([
                'uid' => $uid,
                'role_key' => $roleKey,
                'role_name' => $roleName,
                'amount' => $amount,
                'source_type' => 'group_settle',
                'source_id' => $settlementId,
                'biz_scope' => $bizScope,
                'order_id' => $orderId,
                'batch_id' => 0,
                'batch_no' => 'GB' . $activityId,
                'mer_id' => $merId,
                'status' => 1,
                'remark' => mb_substr($remark, 0, 255),
                'create_time' => $now,
                'update_time' => $now,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[msd:groupbuy-settle] income log skip settlement=' . $settlementId . ' ' . $e->getMessage());
        }
    }

    /** 退款冲正结算单：已结算的收益账户反向扣回（可转负，可提现按 0 兜底） */
    public function reverseSettlement(int $orderId, string $remark = ''): array
    {
        $now = date('Y-m-d H:i:s');
        return Db::transaction(function () use ($orderId, $remark, $now) {
            // 事务内加行锁再读：避免与 settleDue 并发时拿到过期的「未入账」快照
            $row = Db::name(self::SETTLEMENT)->where('order_id', $orderId)->lock(true)->find();
            if (!$row) return ['reversed' => false];
            $affected = Db::name(self::SETTLEMENT)->where('settlement_id', (int)$row['settlement_id'])
                ->whereIn('status', [0, 1])->update([
                    'status' => 2,
                    'remark' => mb_substr(trim($remark) ?: '退款冲正', 0, 255),
                    'update_time' => $now,
                ]);
            if (!$affected) return ['reversed' => false, 'reason' => '结算单已冲正或不存在'];
            $rollback = 0.0;
            // settle_time 非空 = 已入账；未入账（status=0 直接冲正）无需扣回
            if (!empty($row['settle_time'])) {
                $credits = [
                    ['uid' => (int)$row['l1_uid'], 'role_key' => 'leader_l1', 'amount' => round((float)$row['l1_share'], 2)],
                    ['uid' => (int)$row['l2_uid'], 'role_key' => 'leader_l2', 'amount' => round((float)$row['l2_share'], 2)],
                ];
                foreach ($credits as $credit) {
                    if ($credit['uid'] <= 0 || $credit['amount'] <= 0) continue;
                    Db::name('meishida_role_income')->where('uid', $credit['uid'])
                        ->where('role_key', $credit['role_key'])
                        ->dec('income_amount', $credit['amount'])->update(['update_time' => $now]);
                    // 流水置为已冲正（与 RoleIncomeRepository::reverseOrder 同口径 status=3）
                    // 按业务单号定位（group:{结算单ID}），不按 order_id，避免团订单 id 与主链订单 id 撞键误改
                    Db::name('meishida_role_income_log')->where('biz_scope', 'group:' . (int)$row['settlement_id'])
                        ->where('role_key', $credit['role_key'])->where('source_type', 'group_settle')
                        ->update(['status' => 3, 'update_time' => $now]);
                    $rollback += $credit['amount'];
                }
            }
            return ['reversed' => true, 'settlement_id' => (int)$row['settlement_id'],
                'income_reversed' => round($rollback, 2)];
        });
    }

    /** 团长结算单列表 */
    public function leaderSettlements(int $uid): array
    {
        $rows = Db::name(self::SETTLEMENT)->alias('s')
            ->leftJoin('meishida_group_activity a', 'a.activity_id = s.activity_id')
            ->where('s.leader_uid', $uid)->whereIn('s.status', [0, 1, 2])
            ->field('s.*,a.title')->order('s.settlement_id desc')->limit(100)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->formatSettlement($row);
            $item['title'] = (string)($row['title'] ?? '');
            $list[] = $item;
        }
        return ['list' => $list];
    }

    // ---------------- 买家侧 ----------------

    public function hall(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::ACTIVITY)->alias('a')
            ->leftJoin('user u', 'u.uid = a.leader_uid')
            ->leftJoin('meishida_leader_profile p', 'p.uid = a.leader_uid')
            ->where('a.is_del', 0)->where('a.status', 1)->where('a.end_time', '>', date('Y-m-d H:i:s'));
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $query->whereLike('a.title', $kw);
        }
        if (!empty($where['region'])) $query->where('p.region_name', (string)$where['region']);
        $count = (int)(clone $query)->count();
        $rows = $query->field('a.*,u.nickname,p.region_name,p.community_name')
            ->order('a.end_time asc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$row) $row = $this->formatActivity($row);
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    public function detail(int $activityId, int $uid = 0): array
    {
        $row = Db::name(self::ACTIVITY)->alias('a')
            ->leftJoin('user u', 'u.uid = a.leader_uid')
            ->leftJoin('meishida_leader_profile p', 'p.uid = a.leader_uid')
            ->where('a.activity_id', $activityId)->where('a.is_del', 0)
            ->field('a.*,u.nickname,p.region_name,p.community_name,p.pickup_address as leader_pickup')
            ->find();
        if (!$row) throw new ValidateException('团活动不存在');
        $activity = $this->formatActivity($row);
        $myOrder = null;
        if ($uid > 0) {
            $order = Db::name(self::ORDER)->where('activity_id', $activityId)->where('uid', $uid)
                ->where('is_del', 0)->order('order_id desc')->find();
            if ($order) $myOrder = $this->formatOrder($order);
        }
        return ['activity' => $activity, 'my_order' => $myOrder];
    }

    public function join(int $uid, array $data): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $activityId = (int)($data['activity_id'] ?? 0);
        $activity = Db::name(self::ACTIVITY)->where('activity_id', $activityId)->where('is_del', 0)->find();
        if (!$activity) throw new ValidateException('团活动不存在');
        if ((int)$activity['status'] !== 1) throw new ValidateException('该团已结束');
        if (strtotime((string)$activity['end_time']) <= time()) throw new ValidateException('该团已截团');
        $num = max(1, min(99, (int)($data['num'] ?? 1)));
        $max = (int)$activity['max_members'];
        if ($max > 0 && ((int)$activity['paid_num'] + $num) > $max) throw new ValidateException('超出成团上限');
        $exists = Db::name(self::ORDER)->where('activity_id', $activityId)->where('uid', $uid)
            ->whereIn('status', [0, 1])->where('is_del', 0)->find();
        if ($exists) throw new ValidateException('你已参团，请勿重复下单');
        $contact = mb_substr(trim((string)($data['contact_name'] ?? '')), 0, 32);
        $phone = mb_substr(trim((string)($data['phone'] ?? '')), 0, 20);
        if ($contact === '') throw new ValidateException('请填写联系人');
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) throw new ValidateException('请输入正确的手机号');
        $now = date('Y-m-d H:i:s');
        $amount = round((float)$activity['group_price'] * $num, 2);
        $rule = app()->make(CityDeliveryRuleRepository::class)->get();
        $freight = 0.0;
        if ((int)$rule['group_user_fee_enabled'] === 1 && $num < (int)$rule['free_count']) {
            $freight = round((float)$rule['user_fee'], 2);
        }
        $payAmount = round($amount + $freight, 2);
        $orderSn = 'GB' . date('YmdHis') . mt_rand(1000, 9999);
        $orderId = (int)Db::name(self::ORDER)->insertGetId([
            'order_sn' => $orderSn, 'activity_id' => $activityId,
            'leader_uid' => (int)$activity['leader_uid'], 'uid' => $uid,
            'num' => $num, 'unit_price' => (float)$activity['group_price'], 'amount' => $amount,
            'freight' => $freight, 'pay_amount' => $payAmount,
            'contact_name' => $contact, 'phone' => $phone,
            'pickup_point_id' => (int)$activity['pickup_point_id'],
            'pickup_address' => (string)$activity['pickup_address'],
            'status' => 0, 'refund_status' => 0,
            'create_time' => $now, 'update_time' => $now, 'is_del' => 0,
        ]);
        Db::name(self::ACTIVITY)->where('activity_id', $activityId)->update([
            'order_count' => Db::name(self::ORDER)->where('activity_id', $activityId)
                ->where('is_del', 0)->whereIn('status', [0, 1])->count(),
            'total_num' => (int)$activity['total_num'] + $num,
            'update_time' => $now,
        ]);
        return ['order_id' => $orderId, 'order_sn' => $orderSn, 'amount' => $amount,
            'freight' => $freight, 'pay_amount' => $payAmount,
            'status' => 0, 'status_text' => '待支付'];
    }

    /** 团长调整团订单运费（仅本团、待支付、限额内，留痕） */
    public function adjustOrderFreight(int $leaderUid, int $orderId, float $freight, string $reason): array
    {
        $order = Db::name(self::ORDER)->alias('o')
            ->join('meishida_group_activity a', 'a.activity_id = o.activity_id')
            ->where('o.order_id', $orderId)->where('o.is_del', 0)
            ->field('o.*,a.leader_uid')->find();
        if (!$order) throw new ValidateException('团订单不存在');
        if ((int)$order['leader_uid'] !== $leaderUid) throw new ValidateException('无权修改该团订单');
        if ((int)$order['status'] !== 0) throw new ValidateException('仅待支付订单可修改运费');
        $reason = trim($reason);
        if ($reason === '') throw new ValidateException('请填写修改原因');
        $rule = app()->make(CityDeliveryRuleRepository::class)->get();
        $max = max(0, (float)$rule['group_freight_adjust_max']);
        $freight = round(min($max, max(0, $freight)), 2);
        $payAmount = round((float)$order['amount'] + $freight, 2);
        $now = date('Y-m-d H:i:s');
        Db::name(self::ORDER)->where('order_id', $orderId)->update([
            'freight' => $freight,
            'pay_amount' => $payAmount,
            'freight_adjust_by' => $leaderUid,
            'freight_adjust_reason' => mb_substr($reason, 0, 100),
            'freight_adjust_time' => $now,
            'update_time' => $now,
        ]);
        $row = Db::name(self::ORDER)->where('order_id', $orderId)->find() ?: [];
        return $this->formatOrder($row);
    }

    // ---------------- 格式化 ----------------

    // ---------------- 支付（P1-2 2026-12-12）----------------

    /**
     * 团订单支付：复用平台小程序微信支付（PayService routine），回调 attach=groupbuy。
     * 支付通道未配置/受限/取参失败时降级为「联系客服」，不产生假支付。
     * @param mixed $user 当前登录用户模型（可空）
     */
    public function pay(int $uid, int $orderId, $user = null): array
    {
        $order = Db::name(self::ORDER)->where('order_id', $orderId)->where('uid', $uid)
            ->where('is_del', 0)->find();
        if (!$order) throw new ValidateException('团订单不存在');
        if ((int)$order['status'] !== 0) throw new ValidateException('该团订单无需支付（当前状态：' . (self::ORDER_STATUS_TEXT[(int)$order['status']] ?? '未知') . '）');
        $payAmount = round((float)($order['pay_amount'] ?? 0), 2);
        if ($payAmount <= 0) $payAmount = round((float)$order['amount'], 2);
        $sn = (string)$order['order_sn'];
        $degrade = [
            'payable' => false,
            'degrade' => 'contact',
            'order_id' => (int)$order['order_id'],
            'order_sn' => $sn,
            'pay_amount' => $payAmount,
            'message' => '在线支付暂未开通，请联系平台客服完成付款（提供订单号 ' . $sn . '）',
        ];
        // B2b 门店助手支付（方案 A：自营直供 → B2b 线上收款；撮合 → 线下；未切换 → 原 v3）
        // 说明：团购活动商品 mer_id 属于平台自营商户（pay_self_merchants）；若命中撮合单则不做线上代收。
        try {
            $b2b = app()->make(\app\common\services\pay\B2bPayService::class);
            if ($b2b->isEnabled()) {
                $merId = (int)Db::name(self::ACTIVITY)->where('activity_id', (int)$order['activity_id'])->value('mer_id');
                $channel = $b2b->resolveOrderChannel([$merId]);
                if ($channel['channel'] === 'offline') {
                    Log::info('[msd:group-buy pay] offline channel sn=' . $sn . ' mer_id=' . $merId);
                    $degrade['degrade'] = 'offline';
                    $degrade['channel'] = 'offline';
                    $degrade['pay_channel'] = 'offline';
                    $degrade['message'] = $channel['msg'];
                    return $degrade;
                }
                if ($channel['channel'] === 'b2b') {
                    if (!$user) return $degrade;
                    try {
                        $params = $b2b->prepay([
                            'order_sn' => $sn,
                            'order_id' => (int)$order['order_id'],
                            'pay_amount' => $payAmount,
                            'description' => '社区团购-' . $sn,
                            'attach' => 'groupbuy',
                            'uid' => $uid,
                            // 2026-12-29 支付前 wx.login code：后端用它换最新 session_key 算用户态签名（非字符串按空处理）
                            'wx_code' => is_string($wxCodeRaw = request()->param('wx_code', '')) ? trim($wxCodeRaw) : '',
                        ]);
                        return [
                            'payable' => true,
                            'pay_channel' => 'b2b',
                            'channel' => 'b2b',
                            'mode' => $params['mode'],
                            'signData' => $params['signData'],
                            'paySig' => $params['paySig'],
                            'signature' => $params['signature'],
                            'order_id' => (int)$order['order_id'],
                            'order_sn' => $sn,
                            'pay_amount' => $payAmount,
                            'attach' => 'groupbuy',
                            // 兼容旧前端只认 config 的取值方式（B2b 时 config 即 requestCommonPayment 参数）
                            'config' => $params,
                        ];
                    } catch (\Throwable $e) {
                        // 已决定走 B2b 但参数生成失败（如 session_key 失效）：明确降级，不回退 v3（v3 必被 banned）
                        Log::warning('[msd:group-buy b2b prepay fail] sn=' . $sn . ' ' . $e->getMessage());
                        $degrade['degrade'] = 'b2b_error';
                        $degrade['channel'] = 'b2b';
                        $degrade['pay_channel'] = 'b2b';
                        $degrade['message'] = '支付登录态获取失败，请返回重试；如仍失败请重新登录或联系客服（订单号 ' . $sn . '）';
                        return $degrade;
                    }
                }
                // 已启用 B2b（switch=1）但渠道判定非 b2b（插件未就绪/探测异常/商户缺失）：
                // 明确降级说明，绝不静默回退旧 v3（v3 在小程序 B2b 类目会被微信 banned）
                Log::warning('[msd:group-buy pay channel] b2b enabled but channel=' . ($channel['channel'] ?? '')
                    . ' reason=' . ($channel['reason'] ?? '') . ' sn=' . $sn);
                $degrade['degrade'] = 'b2b_error';
                $degrade['channel'] = 'b2b';
                $degrade['pay_channel'] = 'b2b';
                $degrade['message'] = '支付通道暂不可用，请稍后重试或联系客服（订单号 ' . $sn . '）';
                return $degrade;
            }
        } catch (\Throwable $e) {
            Log::warning('[msd:group-buy pay channel] sn=' . $sn . ' ' . $e->getMessage());
            // B2b 分支内异常：明确降级说明，不静默回退旧 v3
            $degrade['degrade'] = 'b2b_error';
            $degrade['channel'] = 'b2b';
            $degrade['pay_channel'] = 'b2b';
            $degrade['message'] = '支付通道暂不可用，请稍后重试或联系客服（订单号 ' . $sn . '）';
            return $degrade;
        }
        try {
            if (!systemConfig('pay_weixin_open')) return $degrade;
            if (!$user) return $degrade;
            $service = new PayService('routine', [
                'order_sn' => $sn,
                'pay_price' => $payAmount,
                'body' => mb_substr('社区团购-' . (string)($order['order_sn'] ?? ''), 0, 40),
                'attach' => 'groupbuy',
            ]);
            $result = $service->pay($user);
            $config = $result['config'] ?? null;
            if (!$config) {
                $degrade['message'] = '微信支付参数生成失败，请联系平台客服完成付款';
                return $degrade;
            }
            return [
                'payable' => true,
                'order_id' => (int)$order['order_id'],
                'order_sn' => $sn,
                'pay_amount' => $payAmount,
                'config' => $config,
                'attach' => 'groupbuy',
            ];
        } catch (\Throwable $e) {
            // 支付受限（未配置商户号/权限被禁/用户未绑定小程序等）统一降级，不阻断参团
            Log::warning('[msd:group-buy pay] sn=' . $sn . ' ' . $e->getMessage());
            return $degrade;
        }
    }

    /**
     * 微信支付回调（attach=groupbuy）：按 order_sn 幂等置已支付，并回写团活动已团件数/金额。
     * 财务动作只认微信回调（Payment::handleNotify 已验签），C 端不直接改支付状态。
     */
    public function markPaid(string $orderSn, array $notify = []): array
    {
        $orderSn = trim($orderSn);
        if ($orderSn === '') return ['found' => false];
        $order = Db::name(self::ORDER)->where('order_sn', $orderSn)->where('is_del', 0)->find();
        if (!$order) return ['found' => false];
        $now = date('Y-m-d H:i:s');
        return Db::transaction(function () use ($order, $notify, $now) {
            $affected = Db::name(self::ORDER)->where('order_id', (int)$order['order_id'])->where('status', 0)
                ->update([
                    'status' => 1,
                    'pay_time' => $now,
                    'pay_type' => 'wechat',
                    'transaction_id' => mb_substr((string)($notify['transaction_id'] ?? ''), 0, 64),
                    'update_time' => $now,
                ]);
            if (!$affected) return ['found' => true, 'paid' => false, 'duplicated' => true];
            $this->refreshActivityPaid((int)$order['activity_id'], $now);
            return ['found' => true, 'paid' => true, 'order_id' => (int)$order['order_id']];
        });
    }

    /** 回写团活动已支付件数/金额（参与成团判定与详情展示） */
    private function refreshActivityPaid(int $activityId, string $now): void
    {
        $query = Db::name(self::ORDER)->where('activity_id', $activityId)->where('is_del', 0)
            ->whereIn('status', [1, 4]);
        $paidNum = (int)(clone $query)->sum('num');
        $paidAmount = (float)(clone $query)->sum('amount');
        Db::name(self::ACTIVITY)->where('activity_id', $activityId)->update([
            'paid_num' => $paidNum,
            'total_amount' => round($paidAmount, 2),
            'update_time' => $now,
        ]);
    }

    public function formatActivity(array $row): array
    {
        $status = (int)($row['status'] ?? 0);
        $endTs = strtotime((string)($row['end_time'] ?? ''));
        $left = $endTs > 0 ? max(0, $endTs - time()) : 0;
        return [
            'activity_id' => (int)$row['activity_id'],
            'leader_uid' => (int)$row['leader_uid'],
            'leader_level' => (int)($row['leader_level'] ?? 1),
            'nickname' => (string)($row['nickname'] ?? ''),
            'region_name' => (string)($row['region_name'] ?? ''),
            'community_name' => (string)($row['community_name'] ?? ''),
            'product_id' => (int)$row['product_id'],
            'title' => (string)$row['title'],
            'image' => (string)$row['image'],
            'group_price' => round((float)$row['group_price'], 2),
            'pickup_price' => round((float)($row['pickup_price'] ?? 0), 2),
            'margin' => round(max(0, (float)$row['group_price'] - (float)($row['pickup_price'] ?? 0)), 2),
            'origin_price' => round((float)$row['origin_price'], 2),
            'min_members' => (int)$row['min_members'],
            'max_members' => (int)$row['max_members'],
            'start_time' => (string)$row['start_time'],
            'end_time' => (string)$row['end_time'],
            'left_seconds' => $left,
            'pickup_point_id' => (int)$row['pickup_point_id'],
            'pickup_address' => (string)$row['pickup_address'],
            'pickup_time' => (string)($row['pickup_time'] ?? ''),
            'status' => $status,
            'status_text' => self::STATUS_TEXT[$status] ?? '未知',
            'order_count' => (int)$row['order_count'],
            'paid_num' => (int)$row['paid_num'],
            'total_num' => (int)$row['total_num'],
            'total_amount' => round((float)$row['total_amount'], 2),
            'remark' => (string)$row['remark'],
            'create_time' => (string)$row['create_time'],
        ];
    }

    public function formatOrder(array $row): array
    {
        $status = (int)($row['status'] ?? 0);
        return [
            'order_id' => (int)$row['order_id'],
            'order_sn' => (string)$row['order_sn'],
            'activity_id' => (int)$row['activity_id'],
            'uid' => (int)$row['uid'],
            'nickname' => (string)($row['nickname'] ?? ''),
            'num' => (int)$row['num'],
            'unit_price' => round((float)$row['unit_price'], 2),
            'amount' => round((float)$row['amount'], 2),
            'freight' => round((float)($row['freight'] ?? 0), 2),
            'pay_amount' => round((float)($row['pay_amount'] ?? $row['amount']), 2),
            'freight_adjust_by' => (int)($row['freight_adjust_by'] ?? 0),
            'freight_adjust_reason' => (string)($row['freight_adjust_reason'] ?? ''),
            'freight_adjust_time' => (string)($row['freight_adjust_time'] ?? ''),
            'contact_name' => (string)$row['contact_name'],
            'phone' => (string)$row['phone'],
            'pickup_address' => (string)$row['pickup_address'],
            'status' => $status,
            'status_text' => self::ORDER_STATUS_TEXT[$status] ?? '未知',
            'refund_status' => (int)$row['refund_status'],
            'pay_time' => (string)($row['pay_time'] ?? ''),
            'pay_type' => (string)($row['pay_type'] ?? ''),
            'transaction_id' => (string)($row['transaction_id'] ?? ''),
            'refund_time' => (string)($row['refund_time'] ?? ''),
            'create_time' => (string)$row['create_time'],
        ];
    }

    public function formatSettlement(array $row): array
    {
        $status = (int)($row['status'] ?? 0);
        $statusText = [0 => '待结算（T+6）', 1 => '已结算', 2 => '已冲正'][$status] ?? '未知';
        return [
            'settlement_id' => (int)$row['settlement_id'],
            'order_id' => (int)$row['order_id'],
            'activity_id' => (int)$row['activity_id'],
            'leader_uid' => (int)$row['leader_uid'],
            'leader_level' => (int)$row['leader_level'],
            'l1_uid' => (int)$row['l1_uid'],
            'l2_uid' => (int)$row['l2_uid'],
            'group_amount' => round((float)$row['group_amount'], 2),
            'pickup_amount' => round((float)$row['pickup_amount'], 2),
            'gross_margin' => round((float)$row['gross_margin'], 2),
            'profit_amount' => round((float)$row['profit_amount'], 2),
            'leader_share' => round((float)$row['leader_share'], 2),
            'l1_share' => round((float)$row['l1_share'], 2),
            'l2_share' => round((float)$row['l2_share'], 2),
            'platform_share' => round((float)$row['platform_share'], 2),
            'merchant_amount' => round((float)$row['merchant_amount'], 2),
            'status' => $status,
            'status_text' => $statusText,
            'settle_due' => (string)($row['settle_due'] ?? ''),
            'settle_time' => (string)($row['settle_time'] ?? ''),
            'remark' => (string)($row['remark'] ?? ''),
            'create_time' => (string)($row['create_time'] ?? ''),
        ];
    }
}
