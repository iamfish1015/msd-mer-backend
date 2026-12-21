<?php
// +----------------------------------------------------------------------
// | 每食达：0 元拿样（G4 / D-509）
// | 口径：
// |   1) 拿样活动复用商品副本承载拿样价，不改基础商品价格/库存；
// |   2) 额度按采购商等级（L1=1/L2=2/L3=3/L4=4 次/月），同商品每月 1 次；
// |   3) 拿样订单走原生购物车/订单链（商品副本 product_type=0）；
// |   4) 样品费>0 时，支付成功后发同商品抵扣券（type=1 商品券，30 天）；
// |   5) 买家下单同商品时由原生券链抵扣，抵扣不碰基础价。
// |
// | 2026-12-15 阶段二（1.0.269）恢复买家拿样权益：
// |   6) 总开关 msd_buyer_sample_enabled 默认 0：关时 C 端 5 接口返回 enabled=false（不写库、不查活动）；
// |   7) 资格：完成采购认证且 L1+（L0/未认证不享）；月额度=等级规则 sample_quota + 积分/会员加成（仅 L1+）；
// |   8) 活动/商品必须可见：baseActivityQuery 过滤 audit_status=1 + 商品 is_show=1/status=1 + 商户正常；
// |   9) 活动级 quota_per_user>0 时生效；check() 事务 + 用户/活动行锁防并发超领；
// |  10) 资格/原因统一走 BuyerRightsRules::checkReason（纯规则，单测覆盖）；不承诺未实现权益。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\model\store\coupon\StoreCoupon;
use app\common\repositories\BaseRepository;
use app\common\repositories\store\coupon\StoreCouponRepository;
use app\common\repositories\store\product\ProductRepository;
use app\common\services\meishida\BuyerRightsRules;
use think\exception\ValidateException;
use think\facade\Db;

class MeishidaSampleRepository extends BaseRepository
{
    const ACTIVITY = 'meishida_sample_activity';
    const RECORD = 'meishida_sample_record';

    /** 等级拿样额度（次/月） */
    const LEVEL_QUOTA = [0 => 0, 1 => 1, 2 => 2, 3 => 3, 4 => 4];

    /** 拿样订单待关联有效期（秒） */
    const PENDING_TTL = 1800;

    /** 拿样抵扣窗口（天） */
    const DEDUCT_DAYS = 30;

    /** 拿样权益总开关：仅 '1' 视为开；缺省/异常一律关（fail-safe） */
    public function enabled(): bool
    {
        try {
            return BuyerRightsRules::switchOn(systemConfigNoCache(BuyerRightsRules::SWITCH_KEY));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 是否为在架拿样活动商品副本（C 端加购/改数量校验用；口径同 cart 档位价旁路：status=1/is_del=0） */
    public function isSampleProduct(int $productId): bool
    {
        if ($productId <= 0) return false;
        try {
            return (int)Db::name(self::ACTIVITY)
                ->where('sample_product_id', $productId)
                ->where('status', 1)
                ->where('is_del', 0)
                ->count() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 该商品是否为某在架拿样活动的副本；是则返回活动行，否则 null */
    public function activityBySampleProduct(int $productId): ?array
    {
        if ($productId <= 0) return null;
        try {
            $row = Db::name(self::ACTIVITY)
                ->where('sample_product_id', $productId)
                ->where('status', 1)
                ->where('is_del', 0)
                ->find();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 拿样商品副本加购/改数量校验（防绕过额度/防多拿；C 端口径）：
     *   1) 开关关 → 暂未开放；
     *   2) 每次限拿 1 件（避免 2 件免同城运费/1 次额度多拿）；
     *   3) 必须本人已通过 check() 生成未过期待关联记录（否则直接拿副本加购可绕过资格/额度）。
     * 非拿样商品直接放行（ok=true）。返回 ['ok'=>bool,'code'=>string,'message'=>string]。
     */
    public function cartGuard(int $uid, int $productId, int $cartNum): array
    {
        $activity = $this->activityBySampleProduct($productId);
        if (!$activity) return ['ok' => true, 'code' => '', 'message' => ''];
        if (!$this->enabled()) return ['ok' => false, 'code' => 'switch_off', 'message' => '0 元拿样权益暂未开放'];
        if ($cartNum !== 1) return ['ok' => false, 'code' => 'qty', 'message' => '拿样商品每次限拿 1 件'];
        try {
            $pending = (int)Db::name(self::RECORD)
                ->where('uid', $uid)
                ->where('activity_id', (int)$activity['sample_activity_id'])
                ->where('status', 0)
                ->where('order_id', 0)
                ->where('expire_time', '>', time())
                ->count();
        } catch (\Throwable $e) {
            $pending = 0;
        }
        if ($pending <= 0) {
            return ['ok' => false, 'code' => 'no_pending', 'message' => '请先在拿样详情页点击「立即拿样」获取资格'];
        }
        return ['ok' => true, 'code' => '', 'message' => ''];
    }

    /**
     * 当前用户拿样额度（按等级 + 积分/会员加成 + 本月已拿）
     *
     * 开关 0 时返回 enabled=false + 全 0（不查等级/积分/会员/记录，不承诺任何额度）。
     * $levelInfo 可由调用方传入（如 BuyerLevelController 已算出 detail），避免重复计算。
     */
    public function quotaInfo(int $uid, ?array $levelInfo = null): array
    {
        $month = date('Y-m');
        if (!$this->enabled()) {
            return [
                'enabled' => false, 'eligible' => false,
                'level' => 0, 'level_name' => '',
                'level_quota' => 0, 'quota' => 0, 'bonus' => 0, 'member_bonus' => 0,
                'used' => 0, 'remaining' => 0, 'month' => $month,
            ];
        }

        $level = 0;
        $levelName = '新客';
        $certified = false;
        try {
            $info = $levelInfo ?: app()->make(BuyerLevelRepository::class)->detail($uid);
            $level = (int)($info['level'] ?? 0);
            $levelName = (string)($info['level_name'] ?? ('L' . $level));
            $certified = !empty($info['breakdown']['cert']);
        } catch (\Throwable $e) {
            // 用户不存在/等级异常按 L0 处理
        }

        $eligible = BuyerRightsRules::eligible($level, $certified);
        // 等级额度由后台「等级规则」权益配置驱动（规则存在→按配置含显式 0；规则表空→回落常量）
        $levelQuota = (int)(self::LEVEL_QUOTA[$level] ?? 0);
        try {
            $levelQuota = app()->make(BuyerLevelRepository::class)->sampleQuota($level);
        } catch (\Throwable $e) {
            // 保持兜底值
        }

        // 积分兑换拿样额度 +1（有效期内）；仅 L1+ 计入（L0/未认证不因积分获得拿样资格）
        $bonus = 0;
        if ($eligible) {
            try {
                // D-514：积分兑换的拿样额度 +1（有效期内）
                $bonus = (int)Db::name('meishida_points_exchange')
                    ->where('uid', $uid)
                    ->where('type', 'sample_priority')
                    ->where('status', 1)
                    ->where('right_expire_time', '>', date('Y-m-d H:i:s'))
                    ->count();
            } catch (\Throwable $e) {
                $bonus = 0;
            }
        }

        // D-527：采购会员拿样额度 +N；仅会员开关开启且 L1+ 计入（当前生产 msd_member_enabled=0 → 0）
        $memberBonus = 0;
        if ($eligible) {
            try {
                $memberOn = BuyerRightsRules::memberOn(systemConfigNoCache(BuyerRightsRules::MEMBER_SWITCH_KEY));
                if ($memberOn) {
                    $memberBonus = (int)app()->make(MeishidaMemberRepository::class)->buyerSampleBonus($uid);
                }
            } catch (\Throwable $e) {
                $memberBonus = 0;
            }
        }

        $eff = BuyerRightsRules::effectiveQuota($eligible, $levelQuota, $bonus, $memberBonus);
        $quota = (int)$eff['quota'];
        $monthStart = date('Y-m-01 00:00:00');
        $used = (int)Db::name(self::RECORD)
            ->where('uid', $uid)
            ->where('status', '>=', 0)
            ->where('create_time', '>=', $monthStart)
            ->count();
        return [
            'enabled' => true,
            'eligible' => $eligible,
            'level' => $level,
            'level_name' => $levelName,
            'level_quota' => (int)$eff['level_quota'],
            'quota' => $quota,
            'bonus' => (int)$eff['bonus'],
            'member_bonus' => (int)$eff['member_bonus'],
            'used' => $used,
            'remaining' => max(0, $quota - $used),
            'month' => $month,
        ];
    }

    /**
     * C 端拿样活动列表
     */
    public function apiList(array $where, int $page, int $limit): array
    {
        if (!$this->enabled()) return ['enabled' => false, 'count' => 0, 'list' => []];
        $query = $this->baseActivityQuery($where);
        $count = (clone $query)->count();
        $list = $query->page($page, $limit)
            ->order('a.sort desc,a.sample_activity_id desc')
            ->select()
            ->toArray();
        foreach ($list as &$item) {
            $item['stock_left'] = max(0, (int)$item['stock'] - (int)$item['sold_count']);
            $item['is_free'] = (float)$item['sample_price'] <= 0 ? 1 : 0;
        }
        unset($item);
        return ['enabled' => true, 'count' => $count, 'list' => $list];
    }

    /**
     * C 端拿样活动详情
     */
    public function apiDetail(int $id, int $uid): array
    {
        if (!$this->enabled()) return ['enabled' => false];
        $activity = $this->baseActivityQuery([])
            ->where('a.sample_activity_id', $id)
            ->find();
        if (!$activity) throw new ValidateException('拿样活动不存在或已结束');

        $quota = $this->quotaInfo($uid);
        $counters = $this->sampleCounters($uid, $activity);
        $reason = BuyerRightsRules::checkReason($this->reasonContext($quota, $activity, $counters));

        $skus = Db::name('store_product_attr_value')
            ->where('product_id', $activity['sample_product_id'])
            ->where('is_show', 1)
            ->field('unique,sku,price,stock,image')
            ->select()
            ->toArray();

        $activity['enabled'] = true;
        $activity['stock_left'] = $counters['stockLeft'];
        $activity['is_free'] = (float)$activity['sample_price'] <= 0 ? 1 : 0;
        $activity['quota'] = $quota;
        $activity['monthly_used'] = $counters['productUsed'];
        $activity['monthly_limit'] = (int)$activity['monthly_limit'];
        $activity['activity_used'] = $counters['activityUsed'];
        $activity['activity_quota'] = BuyerRightsRules::activityQuotaCap($activity);
        $activity['pending_count'] = $counters['pending'];
        $activity['reason_code'] = $reason['code'];
        $activity['reason'] = $reason['message'];
        $activity['can_sample'] = $reason['code'] === BuyerRightsRules::R_OK;
        $activity['rule_lines'] = BuyerRightsRules::ruleLines();
        $activity['skus'] = $skus;
        return $activity;
    }

    /**
     * 拿样资格校验 + 生成待关联记录
     * @return array 活动、拿样商品副本、SKU、额度
     */
    public function check(int $uid, int $activityId): array
    {
        if (!$this->enabled()) throw new ValidateException('0 元拿样权益暂未开放');

        // 防并发超领：事务内按固定顺序加行锁（用户 → 活动），再复核额度/库存/待关联
        return Db::transaction(function () use ($uid, $activityId) {
            $user = Db::name('user')->where('uid', $uid)->lock(true)->find();
            if (!$user) throw new ValidateException('用户不存在');
            $locked = Db::name(self::ACTIVITY)->where('sample_activity_id', $activityId)->lock(true)->find();
            if (!$locked) throw new ValidateException('拿样活动不存在或已结束');

            $activity = $this->baseActivityQuery([])
                ->where('a.sample_activity_id', $activityId)
                ->find();
            if (!$activity) throw new ValidateException('拿样活动不存在或已结束');

            $quota = $this->quotaInfo($uid);
            $counters = $this->sampleCounters($uid, $activity);
            $reason = BuyerRightsRules::checkReason($this->reasonContext($quota, $activity, $counters));
            if ($reason['code'] !== BuyerRightsRules::R_OK) throw new ValidateException($reason['message']);

            $skus = Db::name('store_product_attr_value')
                ->where('product_id', $activity['sample_product_id'])
                ->where('is_show', 1)
                ->field('unique,sku,price,stock,image')
                ->select()
                ->toArray();
            if (!$skus) throw new ValidateException('拿样商品规格缺失');

            $recordId = (int)Db::name(self::RECORD)->insertGetId([
                'uid' => $uid,
                'activity_id' => $activityId,
                'mer_id' => (int)$activity['mer_id'],
                'product_id' => (int)$activity['product_id'],
                'sku_unique' => (string)($skus[0]['unique'] ?? ''),
                'order_id' => 0,
                'sample_fee' => (string)$activity['sample_price'],
                'deduct_order_id' => 0,
                'deduct_price' => 0,
                'deduct_coupon_user_id' => 0,
                'status' => 0,
                'expire_time' => time() + self::PENDING_TTL,
                'create_time' => date('Y-m-d H:i:s'),
                'update_time' => date('Y-m-d H:i:s'),
            ]);

            return [
                'enabled' => true,
                'record_id' => $recordId,
                'activity' => $activity,
                'sample_product_id' => (int)$activity['sample_product_id'],
                'sample_price' => (string)$activity['sample_price'],
                'skus' => $skus,
                'quota' => $quota,
            ];
        });
    }

    /**
     * 我的拿样记录
     */
    public function mine(int $uid, int $page, int $limit): array
    {
        if (!$this->enabled()) return ['enabled' => false, 'count' => 0, 'list' => []];
        $query = Db::name(self::RECORD)->where('uid', $uid);
        $count = (clone $query)->count();
        $list = $query->order('sample_record_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$item) {
            $activity = Db::name(self::ACTIVITY)->where('sample_activity_id', $item['activity_id'])->find();
            $copyId = (int)($activity['sample_product_id'] ?? 0);
            $product = Db::name('store_product')->where('product_id', $copyId)->field('store_name,image,unit_name')->find();
            $item['sample_price'] = $activity['sample_price'] ?? '0.00';
            $item['monthly_limit'] = $activity['monthly_limit'] ?? 1;
            $item['store_name'] = $product['store_name'] ?? '';
            $item['image'] = $product['image'] ?? '';
            $item['unit_name'] = $product['unit_name'] ?? '件';
        }
        unset($item);
        return ['enabled' => true, 'count' => $count, 'list' => $list];
    }

    /**
     * 拿样计数（同商品本月已拿 / 同活动本月已拿 / 待关联占用 / 剩余库存）
     */
    private function sampleCounters(int $uid, array $activity): array
    {
        $monthStart = date('Y-m-01 00:00:00');
        $productUsed = (int)Db::name(self::RECORD)
            ->where('uid', $uid)
            ->where('product_id', (int)$activity['product_id'])
            ->where('status', '>=', 0)
            ->where('create_time', '>=', $monthStart)
            ->count();
        $activityUsed = (int)Db::name(self::RECORD)
            ->where('uid', $uid)
            ->where('activity_id', (int)$activity['sample_activity_id'])
            ->where('status', '>=', 0)
            ->where('create_time', '>=', $monthStart)
            ->count();
        $pending = (int)Db::name(self::RECORD)
            ->where('uid', $uid)
            ->where('activity_id', (int)$activity['sample_activity_id'])
            ->where('status', 0)
            ->where('order_id', 0)
            ->where('expire_time', '>', time())
            ->count();
        $stockLeft = max(0, (int)$activity['stock'] - (int)$activity['sold_count'] - $pending);
        return ['productUsed' => $productUsed, 'activityUsed' => $activityUsed, 'pending' => $pending, 'stockLeft' => $stockLeft];
    }

    /**
     * 组装 BuyerRightsRules::checkReason 的上下文（额度 + 活动 + 计数）
     */
    private function reasonContext(array $quota, array $activity, array $counters): array
    {
        return [
            'enabled' => !empty($quota['enabled']),
            'eligible' => !empty($quota['eligible']),
            'level' => (int)($quota['level'] ?? 0),
            'level_name' => (string)($quota['level_name'] ?? ''),
            'level_quota' => (int)($quota['level_quota'] ?? 0),
            'quota' => (int)($quota['quota'] ?? 0),
            'remaining' => (int)($quota['remaining'] ?? 0),
            'activity_quota' => BuyerRightsRules::activityQuotaCap($activity),
            'activity_used' => (int)($counters['activityUsed'] ?? 0),
            'monthly_limit' => (int)($activity['monthly_limit'] ?? 0),
            'product_used' => (int)($counters['productUsed'] ?? 0),
            'pending' => (int)($counters['pending'] ?? 0),
            'stock_left' => (int)($counters['stockLeft'] ?? 0),
        ];
    }

    /**
     * 商家/平台保存拿样活动（D-510 后台复用）
     * @return int 活动ID
     */
    public function saveActivity(int $merId, array $data, bool $autoApprove = false): int
    {
        $baseId = (int)($data['product_id'] ?? 0);
        $base = Db::name('store_product')->where('product_id', $baseId)->where('is_del', 0)->find();
        if (!$base) throw new ValidateException('基础商品不存在');
        if ((int)$base['product_type'] !== 0) throw new ValidateException('拿样只支持普通商品');
        if ((int)$base['mer_id'] !== $merId) throw new ValidateException('无权操作该商品');

        $price = (float)($data['sample_price'] ?? 0);
        if ($price < 0) throw new ValidateException('拿样价不能小于 0');
        $stock = max(1, (int)($data['stock'] ?? 1));
        $monthly = max(1, (int)($data['monthly_limit'] ?? 1));
        $quota = max(0, (int)($data['quota_per_user'] ?? 0));
        $freeShipping = (int)($data['free_shipping'] ?? 1) ? 1 : 0;
        $start = (string)($data['start_time'] ?? date('Y-m-d H:i:s'));
        $end = (string)($data['end_time'] ?? date('Y-m-d H:i:s', strtotime('+30 days')));
        if (strtotime($end) <= strtotime($start)) throw new ValidateException('结束时间必须晚于开始时间');

        $info = app()->make(ProductRepository::class)->getAdminOneProduct($baseId, null);
        $baseAttrValues = $info['attrValue'] ?? [];
        if (count($baseAttrValues) !== 1) {
            throw new ValidateException('拿样活动当前仅支持单 SKU 商品（多 SKU 列 P2）');
        }
        $baseSku = $baseAttrValues[0];
        $basePrice = (float)($baseSku['price'] ?? $base['price']);
        if ($price > $basePrice) throw new ValidateException('拿样价不能大于商品原价');

        $activityId = (int)($data['sample_activity_id'] ?? 0);
        $copyId = 0;
        if ($activityId) {
            $old = Db::name(self::ACTIVITY)->where('sample_activity_id', $activityId)->find();
            if (!$old || (int)$old['mer_id'] !== $merId) throw new ValidateException('拿样活动不存在');
            $copyId = (int)$old['sample_product_id'];
        }

        if ($copyId) {
            Db::name('store_product')->where('product_id', $copyId)->update([
                'store_name' => (string)$info['store_name'] . '（拿样）',
                'price' => number_format($price, 2, '.', ''),
                'ot_price' => number_format($basePrice, 2, '.', ''),
                'stock' => $stock,
                'delivery_free' => $freeShipping,
                'is_show' => 1,
                'status' => 1,
                'is_used' => 1,
            ]);
            Db::name('store_product_attr_value')->where('product_id', $copyId)->update([
                'price' => number_format($price, 2, '.', ''),
                'stock' => $stock,
            ]);
            Db::name('store_spu')->where('product_id', $copyId)->where('product_type', 0)->update(['status' => 0]);
        } else {
            $overlay = [
                'store_name' => (string)$info['store_name'] . '（拿样）',
                'image' => (string)($info['image'] ?? $base['image']),
                'slider_image' => $info['slider_image'] ?? $base['image'],
                'store_info' => (string)($info['store_info'] ?? ''),
                'unit_name' => (string)($info['unit_name'] ?? '件'),
                'price' => number_format($price, 2, '.', ''),
                'ot_price' => number_format($basePrice, 2, '.', ''),
                'stock' => $stock,
                'delivery_free' => $freeShipping,
                'delivery_way' => $info['delivery_way'] ?? [2],
                'is_show' => 1,
                'status' => 1,
                'product_type' => 0,
                'old_product_id' => $baseId,
                'sort' => 0,
                'temp_id' => (int)($info['temp_id'] ?? 0),
                'guarantee_template_id' => (int)($info['guarantee_template_id'] ?? 0),
                'attr' => $this->normalizedAttr($info),
                'attrValue' => $this->sampleAttrValues($info, $price, $stock),
            ];
            $copyId = (int)app()->make(ProductRepository::class)->productCopy($baseId, $overlay, 0);
            Db::name('store_spu')->where('product_id', $copyId)->where('product_type', 0)->update(['status' => 0]);
        }

        $row = [
            'mer_id' => $merId,
            'product_id' => $baseId,
            'sample_product_id' => $copyId,
            'sku_unique' => (string)($baseSku['unique'] ?? ''),
            'sample_price' => number_format($price, 2, '.', ''),
            'free_shipping' => $freeShipping,
            'quota_per_user' => $quota,
            'monthly_limit' => $monthly,
            'stock' => $stock,
            'start_time' => $start,
            'end_time' => $end,
            'status' => $autoApprove ? 1 : 0,
            'audit_status' => $autoApprove ? 1 : 0,
            'audit_remark' => '',
            'audit_time' => $autoApprove ? date('Y-m-d H:i:s') : null,
            'audit_admin_id' => 0,
            'sort' => (int)($data['sort'] ?? 0),
            'is_del' => 0,
            'update_time' => date('Y-m-d H:i:s'),
        ];
        if ($activityId) {
            Db::name(self::ACTIVITY)->where('sample_activity_id', $activityId)->update($row);
            return $activityId;
        }
        $row['sold_count'] = 0;
        $row['create_time'] = date('Y-m-d H:i:s');
        return (int)Db::name(self::ACTIVITY)->insertGetId($row);
    }

    /**
     * 商家活动列表（含待审/已审/上下架）
     */
    public function merchantList(int $merId, array $where, int $page, int $limit): array
    {
        $query = Db::name(self::ACTIVITY)->alias('a')
            ->join('store_product p', 'p.product_id = a.sample_product_id', 'left')
            ->where('a.mer_id', $merId)
            ->where('a.is_del', 0);
        if (isset($where['status']) && $where['status'] !== '') $query->where('a.status', (int)$where['status']);
        if (isset($where['audit_status']) && $where['audit_status'] !== '') $query->where('a.audit_status', (int)$where['audit_status']);
        $count = (clone $query)->count();
        $list = $query->field('a.*,p.store_name,p.image,p.price as base_price,p.stock as product_stock')
            ->order('a.sample_activity_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$item) $item['audit_status_text'] = $this->auditText((int)$item['audit_status'], (int)$item['status']);
        unset($item);
        return compact('count', 'list');
    }

    /**
     * 平台活动列表（全量/待审/按商家）
     */
    public function adminList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::ACTIVITY)->alias('a')
            ->join('store_product p', 'p.product_id = a.sample_product_id', 'left')
            ->join('merchant m', 'm.mer_id = a.mer_id', 'left')
            ->where('a.is_del', 0);
        if (isset($where['mer_id']) && $where['mer_id'] !== '') $query->where('a.mer_id', (int)$where['mer_id']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('a.status', (int)$where['status']);
        if (isset($where['audit_status']) && $where['audit_status'] !== '') $query->where('a.audit_status', (int)$where['audit_status']);
        $count = (clone $query)->count();
        $list = $query->field('a.*,p.store_name,p.image,p.price as base_price,p.stock as product_stock,m.mer_name')
            ->orderRaw('FIELD(a.audit_status,0,1,-1)')
            ->order('a.sample_activity_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$item) $item['audit_status_text'] = $this->auditText((int)$item['audit_status'], (int)$item['status']);
        unset($item);
        return compact('count', 'list');
    }

    /**
     * 活动详情（商家/平台共用；$merId>0 时校验归属）
     */
    public function activityDetail(int $id, int $merId = 0): array
    {
        $query = Db::name(self::ACTIVITY)->alias('a')
            ->join('store_product p', 'p.product_id = a.sample_product_id', 'left')
            ->join('merchant m', 'm.mer_id = a.mer_id', 'left')
            ->where('a.sample_activity_id', $id)
            ->where('a.is_del', 0);
        if ($merId > 0) $query->where('a.mer_id', $merId);
        $activity = $query->field('a.*,p.store_name,p.image,p.unit_name,p.price as base_price,p.ot_price as original_price,p.stock as product_stock,m.mer_name')->find();
        if (!$activity) throw new ValidateException('拿样活动不存在或无权查看');
        $activity['audit_status_text'] = $this->auditText((int)$activity['audit_status'], (int)$activity['status']);
        $activity['audit_logs'] = Db::name('meishida_sample_audit')->where('activity_id', $id)
            ->order('audit_id desc')->limit(20)->select()->toArray();
        $activity['record_count'] = (int)Db::name(self::RECORD)->where('activity_id', $id)->count();
        return $activity;
    }

    /**
     * 平台审核：status=1 通过并上架；status=-1 拒绝并下架
     */
    public function audit(int $id, int $status, string $remark, int $adminId): bool
    {
        if (!in_array($status, [1, -1], true)) throw new ValidateException('审核状态错误');
        $activity = Db::name(self::ACTIVITY)->where('sample_activity_id', $id)->where('is_del', 0)->find();
        if (!$activity) throw new ValidateException('拿样活动不存在');
        Db::name(self::ACTIVITY)->where('sample_activity_id', $id)->update([
            'audit_status' => $status,
            'status' => $status === 1 ? 1 : 0,
            'audit_remark' => $remark,
            'audit_time' => date('Y-m-d H:i:s'),
            'audit_admin_id' => $adminId,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        $this->auditLog($id, $status === 1 ? 'approve' : 'reject', $status, $remark, $adminId);
        return true;
    }

    /**
     * 上下架（仅审核通过可操作）
     */
    public function toggle(int $id, int $status, int $merId = 0, int $adminId = 0): bool
    {
        if (!in_array($status, [0, 1], true)) throw new ValidateException('上下架状态错误');
        $query = Db::name(self::ACTIVITY)->where('sample_activity_id', $id)->where('is_del', 0);
        if ($merId > 0) $query->where('mer_id', $merId);
        $activity = $query->find();
        if (!$activity) throw new ValidateException('拿样活动不存在或无权操作');
        if ((int)$activity['audit_status'] !== 1) throw new ValidateException('审核通过后才能上下架');
        Db::name(self::ACTIVITY)->where('sample_activity_id', $id)->update([
            'status' => $status,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        $this->auditLog($id, 'toggle', $status, $status ? '上架' : '下架', $adminId);
        return true;
    }

    /**
     * 拿样记录列表（商家按 mer_id，平台全量）
     */
    public function records(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::RECORD)->alias('r')
            ->join('meishida_sample_activity a', 'a.sample_activity_id = r.activity_id', 'left')
            ->join('store_product p', 'p.product_id = a.sample_product_id', 'left')
            ->join('store_order o', 'o.order_id = r.order_id', 'left');
        if (!empty($where['mer_id'])) $query->where('r.mer_id', (int)$where['mer_id']);
        if (!empty($where['activity_id'])) $query->where('r.activity_id', (int)$where['activity_id']);
        if (!empty($where['uid'])) $query->where('r.uid', (int)$where['uid']);
        if (isset($where['abuse_status']) && $where['abuse_status'] !== '') $query->where('r.abuse_status', (int)$where['abuse_status']);
        $count = (clone $query)->count();
        $list = $query->field('r.*,a.sample_price,a.audit_status,a.status as activity_status,p.store_name,p.image,o.order_sn,o.paid')
            ->order('r.sample_record_id desc')->page($page, $limit)->select()->toArray();
        return compact('count', 'list');
    }

    /**
     * 刷样异常：标记记录 + 采购商等级降级 + 审计
     */
    public function abuse(int $recordId, string $remark, int $adminId): array
    {
        $record = Db::name(self::RECORD)->where('sample_record_id', $recordId)->find();
        if (!$record) throw new ValidateException('拿样记录不存在');
        if ((int)$record['abuse_status'] === 1) throw new ValidateException('该记录已标记异常');
        Db::name(self::RECORD)->where('sample_record_id', $recordId)->update([
            'abuse_status' => 1,
            'abuse_remark' => $remark,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        $this->auditLog((int)$record['activity_id'], 'abuse', 1, $remark, $adminId);
        $downgrade = app()->make(BuyerLevelRepository::class)->downgrade((int)$record['uid'], '刷样异常：' . $remark, 'sample_abuse');
        return ['record_id' => $recordId, 'downgrade' => $downgrade];
    }

    private function auditLog(int $activityId, string $action, int $status, string $remark, int $adminId): void
    {
        Db::name('meishida_sample_audit')->insert([
            'activity_id' => $activityId,
            'action' => $action,
            'status' => $status,
            'remark' => $remark,
            'admin_id' => $adminId,
            'create_time' => date('Y-m-d H:i:s'),
        ]);
    }

    private function auditText(int $auditStatus, int $status): string
    {
        if ($auditStatus === 0) return '待审核';
        if ($auditStatus === -1) return '已拒绝';
        return $status === 1 ? '已通过（上架）' : '已通过（下架）';
    }

    /**
     * 同步拿样记录：关联订单、0 元单自动已支付、支付后补核销、发抵扣券、取消/过期释放
     * 1.0.269 修复：
     *   ① 先查订单再判过期：订单已创建但记录刚好过期时仍关联，不误释放；
     *   ② 已关联但未支付的记录（如 0 元拿样含同城运费需微信支付）：订单支付后补核销（status 0→1）并计已拿/发券，
     *      原逻辑只在首次关联时判断支付态，先关联未支付、后支付会永远停在待支付；
     *   ③ 取消/关闭仍释放额度（原逻辑保留）。
     */
    public function sync(): array
    {
        $counts = ['linked' => 0, 'paid' => 0, 'expired' => 0, 'coupon' => 0];
        $now = time();
        $records = Db::name(self::RECORD)
            ->where('status', 0)
            ->where('order_id', 0)
            ->where('expire_time', '>', 0)
            ->select()
            ->toArray();
        foreach ($records as $record) {
            $activity = Db::name(self::ACTIVITY)->where('sample_activity_id', $record['activity_id'])->find();
            if (!$activity || !$activity['sample_product_id']) {
                if ((int)$record['expire_time'] <= $now) {
                    Db::name(self::RECORD)->where('sample_record_id', $record['sample_record_id'])->update([
                        'status' => -1, 'update_time' => date('Y-m-d H:i:s'),
                    ]);
                    $counts['expired']++;
                }
                continue;
            }

            $order = Db::name('store_order_product')->alias('op')
                ->join('store_order o', 'o.order_id = op.order_id')
                ->where('op.product_id', $activity['sample_product_id'])
                ->where('op.product_type', 0)
                ->where('o.uid', $record['uid'])
                ->where('o.is_del', 0)
                ->where('o.create_time', '>=', $record['create_time'])
                ->order('o.order_id desc')
                ->field('o.order_id,o.paid,o.pay_price,o.create_time,o.order_type,o.verify_code')
                ->find();
            if (!$order) {
                // 未下单：过期才释放（先查订单再判过期，避免刚下单但记录到点被误释放）
                if ((int)$record['expire_time'] <= $now) {
                    Db::name(self::RECORD)->where('sample_record_id', $record['sample_record_id'])->update([
                        'status' => -1, 'update_time' => date('Y-m-d H:i:s'),
                    ]);
                    $counts['expired']++;
                }
                continue;
            }

            $paid = (int)$order['paid'] === 1;
            if (!$paid && (float)$order['pay_price'] <= 0) {
                // 0 元拿样单自动标记已支付
                $autoPay = [
                    'paid' => 1,
                    'pay_time' => date('Y-m-d H:i:s'),
                    'pay_type' => 0,
                ];
                // 每食达 1.0.269 v2：免费拿样·到店自提（order_type=1）0 元单由 sync 自动支付时补核销码，
                // 沿用既有自提核销链路（paySuccess 对 order_type=1 生成 verify_code；0 元单不走 paySuccess）。
                if ((int)($order['order_type'] ?? 0) === 1 && empty($order['verify_code'])) {
                    try {
                        $autoPay['verify_code'] = app()->make(\app\common\repositories\store\order\StoreOrderRepository::class)->verifyCode();
                    } catch (\Throwable $e) {
                        // 核销码生成失败不阻断自动核销（可后续补发），仅记日志
                        \think\facade\Log::error('[msd:sample] auto-pay verify_code fail order=' . ($order['order_id'] ?? 0) . ' err=' . $e->getMessage());
                    }
                }
                Db::name('store_order')->where('order_id', $order['order_id'])->update($autoPay);
                Db::name('store_order_status')->insert([
                    'order_id' => $order['order_id'],
                    'order_sn' => Db::name('store_order')->where('order_id', $order['order_id'])->value('order_sn'),
                    'type' => 1,
                    'change_message' => '0 元拿样自动支付',
                    'change_type' => 'pay',
                    'uid' => 0,
                    'nickname' => '系统',
                    'user_type' => 0,
                    'change_time' => date('Y-m-d H:i:s'),
                ]);
                $paid = true;
            }

            $update = [
                'order_id' => $order['order_id'],
                'status' => $paid ? 1 : 0,
                'expire_time' => $paid ? $now + self::DEDUCT_DAYS * 86400 : (int)$record['expire_time'],
                'update_time' => date('Y-m-d H:i:s'),
            ];
            Db::name(self::RECORD)->where('sample_record_id', $record['sample_record_id'])->update($update);
            $counts['linked']++;
            if ($paid) {
                $counts['paid']++;
                Db::name(self::ACTIVITY)->where('sample_activity_id', $record['activity_id'])->inc('sold_count')->update();
                if ((float)$record['sample_fee'] > 0 && (int)$record['deduct_coupon_user_id'] === 0) {
                    if ($this->issueDeductionCoupon($record, $activity)) $counts['coupon']++;
                }
            }
        }
        // 已关联但未支付：订单支付后补核销（status 0→1，计已拿/发抵扣券）；取消类由下方循环释放
        $linkedUnpaid = Db::name(self::RECORD)
            ->where('status', 0)
            ->where('order_id', '>', 0)
            ->select()
            ->toArray();
        foreach ($linkedUnpaid as $record) {
            $order = Db::name('store_order')->where('order_id', (int)$record['order_id'])
                ->field('order_id,paid,pay_price,is_del,status')->find();
            if (!$order || (int)$order['is_del'] === 1 || (int)$order['status'] === -1) continue;
            if ((int)$order['paid'] !== 1) continue;
            $activity = Db::name(self::ACTIVITY)->where('sample_activity_id', (int)$record['activity_id'])->find();
            if (!$activity) continue;
            Db::name(self::RECORD)->where('sample_record_id', (int)$record['sample_record_id'])->update([
                'status' => 1,
                'expire_time' => $now + self::DEDUCT_DAYS * 86400,
                'update_time' => date('Y-m-d H:i:s'),
            ]);
            $counts['paid']++;
            Db::name(self::ACTIVITY)->where('sample_activity_id', (int)$record['activity_id'])->inc('sold_count')->update();
            if ((float)$record['sample_fee'] > 0 && (int)$record['deduct_coupon_user_id'] === 0) {
                if ($this->issueDeductionCoupon($record, $activity)) $counts['coupon']++;
            }
        }
        // 已关联订单的取消/关闭：释放拿样额度（record=-1）
        $linked = Db::name(self::RECORD)
            ->where('order_id', '>', 0)
            ->whereIn('status', [0, 1])
            ->select()
            ->toArray();
        foreach ($linked as $record) {
            $order = Db::name('store_order')->where('order_id', $record['order_id'])->find();
            $cancelled = !$order || (int)$order['is_del'] === 1 || (int)$order['status'] === -1;
            if (!$cancelled) {
                $cancelled = Db::name('store_order_status')
                    ->where('order_id', $record['order_id'])
                    ->where('change_type', 'cancel')
                    ->count() > 0;
            }
            if ($cancelled) {
                Db::name(self::RECORD)->where('sample_record_id', $record['sample_record_id'])->update([
                    'status' => -1,
                    'update_time' => date('Y-m-d H:i:s'),
                ]);
                $counts['released'] = ($counts['released'] ?? 0) + 1;
            }
        }
        return $counts;
    }

    /**
     * 发同商品拿样抵扣券（商品券，商家承担）
     */
    private function issueDeductionCoupon(array $record, array $activity): bool
    {
        $fee = (float)$record['sample_fee'];
        if ($fee <= 0) return false;
        $now = time();
        $couponId = (int)Db::name('store_coupon')->insertGetId([
            'mer_id' => 0,
            'is_timeout' => 0,
            'start_time' => date('Y-m-d H:i:s', $now),
            'end_time' => date('Y-m-d H:i:s', $now + self::DEDUCT_DAYS * 86400),
            'is_limited' => 1,
            'total_count' => 1,
            'remain_count' => 1,
            'send_type' => 0,
            'full_reduction' => 0,
            'title' => '拿样抵扣-' . $record['sample_record_id'],
            'coupon_price' => number_format($fee, 2, '.', ''),
            'use_min_price' => 0,
            'coupon_type' => 0,
            'coupon_time' => self::DEDUCT_DAYS,
            'use_start_time' => null,
            'use_end_time' => null,
            'sort' => 1,
            'status' => 1,
            'type' => 10,
            'is_del' => 0,
            'create_time' => date('Y-m-d H:i:s', $now),
        ]);
        Db::name('store_coupon_product')->insert([
            'product_id' => (int)$activity['product_id'],
            'coupon_id' => $couponId,
        ]);
        $coupon = StoreCoupon::find($couponId);
        if (!$coupon) return false;
        app()->make(StoreCouponRepository::class)->sendCoupon($coupon, (int)$record['uid'], 'send');
        $userCouponId = (int)Db::name('store_coupon_user')
            ->where('coupon_id', $couponId)
            ->where('uid', (int)$record['uid'])
            ->order('coupon_user_id desc')
            ->value('coupon_user_id');
        if ($userCouponId) {
            Db::name(self::RECORD)->where('sample_record_id', $record['sample_record_id'])->update([
                'deduct_coupon_user_id' => $userCouponId,
                'update_time' => date('Y-m-d H:i:s'),
            ]);
        }
        return $userCouponId > 0;
    }

    /**
     * 拿样活动基础查询（上架 + 时间窗口 + 商品/商家）
     */
    private function baseActivityQuery(array $where)
    {
        $query = Db::name(self::ACTIVITY)->alias('a')
            ->join('store_product p', 'p.product_id = a.sample_product_id')
            ->join('merchant m', 'm.mer_id = a.mer_id')
            ->where('a.status', 1)
            ->where('a.audit_status', 1)
            ->where('a.is_del', 0)
            ->where('a.start_time', '<=', date('Y-m-d H:i:s'))
            ->where('a.end_time', '>', date('Y-m-d H:i:s'))
            // 阶段二恢复：只展示真正可下单的活动（副本商品可见/上架/未删 + 商户正常）
            // 历史孤儿活动（如商品已隐藏、活动 mer_id 与商品归属不一致）不再进 C 端列表
            ->where('p.is_show', 1)
            ->where('p.status', 1)
            ->where('p.is_del', 0)
            ->where('m.status', 1)
            ->where('m.is_del', 0)
            ->field('a.*,p.store_name,p.image,p.unit_name,p.price as base_price,p.ot_price as original_price,p.stock as product_stock,m.mer_name');
        if (!empty($where['mer_id'])) $query->where('a.mer_id', (int)$where['mer_id']);
        if (!empty($where['product_id'])) $query->where('a.product_id', (int)$where['product_id']);
        return $query;
    }

    /**
     * 规格组归一化（同 D-507，避免 getAdminOneProduct 的关联对象缺 detail）
     */
    private function normalizedAttr(array $info): array
    {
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
            if ($name !== '') $attr[] = ['value' => $name, 'detail' => array_values($values)];
        }
        return $attr;
    }

    /**
     * 拿样商品副本 SKU（价格=拿样价，库存=活动库存）
     */
    private function sampleAttrValues(array $info, float $price, int $stock): array
    {
        $rows = [];
        foreach (($info['attrValue'] ?? []) as $v) {
            $detail = $v['detail'] ?? [];
            if (is_string($detail)) $detail = json_decode($detail, true) ?: [];
            $detail = is_array($detail) ? array_values($detail) : [];
            $rows[] = [
                'detail' => $detail,
                'price' => number_format($price, 2, '.', ''),
                'ot_price' => (string)($v['price'] ?? $info['price'] ?? '0.00'),
                'cost' => 0,
                'stock' => $stock,
                'image' => (string)($v['image'] ?? $info['image'] ?? ''),
                'is_default_select' => 1,
                'is_show' => 1,
                'bar_code' => '',
                'volume' => 0,
                'weight' => 0,
            ];
        }
        return $rows;
    }
}
