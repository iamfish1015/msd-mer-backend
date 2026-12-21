<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------
namespace app\common\repositories\analytics;

use think\facade\Db;
use think\facade\Cache;
use crmeb\services\CacheService;
use app\common\dao\store\product\ProductDao;
use app\common\model\store\StoreCategory;
use app\common\model\store\order\StoreCart;
use app\common\model\user\UserRelation;
use app\common\model\user\UserVisit;
use app\common\dao\store\order\StoreOrderDao;
use app\common\repositories\BaseRepository;
use app\common\repositories\store\order\StoreOrderRepository;
use app\common\repositories\store\order\StoreRefundOrderRepository;

/**
 * 订单
 */
class productAnalyticsRepository extends BaseRepository
{
    /**
     * StoreOrderRepository constructor.
     * @param StoreOrderDao $dao
     */
    public function __construct(ProductDao $dao)
    {
        $this->dao = $dao;
    }


    public static $formatMap = [
        'week' => '%m-%d',    // 按日期
        'month' => '%d',   // 按日期
        'year' => '%m',       // 按年月
        'quarter' => '%m',    // 按年月
        'lately7' => '%m-%d', // 按日期
        'lately30' => '%m-%d' // 按日期
    ];

    const CACHA_TIME = 120;

    public function top($date, $merId = '')
    {
        $adminId = app('request')->adminId() ?: '';
        [$cacheky, $cacheTags] = CacheService::setWithTags(
            CacheService::ANALYTICS_PRODUCT_TOP,
            compact('merId','date', 'adminId')
        );
        return Cache::tag($cacheTags)->remember($cacheky, function () use ($date, $merId) {
            $merId = $merId ? : '';
            $storeOrderRepository = app()->make(StoreOrderRepository::class);
            $storeRefundOrderRepository = app()->make(StoreRefundOrderRepository::class);

            $visit = $this->productVisitQuery($date, $merId)->count();
            $mom_visit = $this->productVisitQuery($date, $merId, true)->count();

            $relation = $this->productRelationQuery($date, $merId)->count();
            $mom_relation = $this->productRelationQuery($date, $merId, true)->count();

            $cart_num = $this->productCartQuery($date, $merId)->sum('cart_num');
            $mom_cart_num = $this->productCartQuery($date, $merId, true)->sum('cart_num');

            $total_num = $storeOrderRepository->search(['date' => $date, 'mer_id' => $merId])->sum('total_num');
            $mom_total_num = $storeOrderRepository->search(['mom_date' => $date, 'mer_id' => $merId])->sum('total_num');

            $paid_num  = $storeOrderRepository->search(['date' => $date, 'mer_id' => $merId, 'paid' => 1])->sum('total_num');
            $mom_paid_num  = $storeOrderRepository->search(['mom_date' => $date, 'mer_id' => $merId, 'paid' => 1])->sum('total_num');

            $refund_num = $storeRefundOrderRepository->search(['date' => $date, 'mer_id' => $merId])->sum('refund_num');
            $mom_refund_num = $storeRefundOrderRepository->search(['mom_date' => $date, 'mer_id' => $merId])->sum('refund_num');
            $redata = [
                [
                    'title' => "浏览量",
                    'count' => $visit,
                    'mom'   => $mom_visit,
                    'statistic' => growthRate($visit,$mom_visit)
                ],
                [
                    'title' => "收藏量",
                    'count' => $relation,
                    'mom'   => $mom_relation,
                    'statistic' => growthRate($relation,$mom_relation)
                ],
                [
                    'title' => "加购数",
                    'count' => $cart_num,
                    'mom'   => $mom_cart_num,
                    'statistic' => growthRate($cart_num,$mom_cart_num)
                ],
                [
                    'title' => "下单数",
                    'count' => $total_num,
                    'mom'   => $mom_total_num,
                    'statistic' => growthRate($total_num,$mom_total_num)
                ],
                [
                    'title' => "支付数",
                    'count' => $paid_num,
                    'mom'   => $mom_paid_num,
                    'statistic' => growthRate($paid_num,$mom_paid_num)
                ],
                [
                    'title' => "退款数",
                    'count' => $refund_num,
                    'mom'   => $mom_refund_num,
                    'statistic' => growthRate($refund_num,$mom_refund_num)
                ],
            ];
            return $redata;
        }, self::CACHA_TIME);
    }

    public function lineChart($date = '', $merId = '')
    {
        $adminId = app('request')->adminId() ?: '';
        [$cacheky, $cacheTags] = CacheService::setWithTags(
            CacheService::ANALYTICS_PRODUCT_LINE_CHART,
            compact('merId','date', 'adminId')
        );
        return Cache::tag($cacheTags)->remember($cacheky, function () use ($date, $merId) {
            $merId = $merId ? : '';
            [$dates, $customFormat] = getStepLength($date);
            $redata =  [];
            foreach ($dates as $mo) {
                $redata[$mo] = [
                    'xaxis' => $mo,
                    'visit' => 0, //浏览量
                    'relation'=> 0, //收藏量
                    'total_num' => 0, //下单量
                    'paid_num' => 0, //支付量
                ];
            }
            $format = $customFormat ? $customFormat : self::$formatMap[$date] ?? '%m-%d';
            $this->getVisit($redata, $date, $format, $merId);
            $this->getRelation($redata, $date, $format, $merId);
            $this->getOrder($redata, $date, $format, $merId);
            return array_values($redata);
        }, self::CACHA_TIME);
    }

    protected function getOrder(&$redata, $date, $format, $merId = '')
    {
        $storeOrderRepository = app()->make(StoreOrderRepository::class);
        $field = Db::raw("from_unixtime(unix_timestamp(StoreOrder.create_time),'{$format}') as month,sum(total_num) as total_num");
        $query = $storeOrderRepository->search(['date' => $date, 'mer_id' => $merId])->field($field);

        $res = $query->group("month")->select()->toArray();
        foreach ($res as $re) {
            if(isset( $redata[$re['month']])) {
                $redata[$re['month']]['total_num'] = (int)$re['total_num'];
            }
        }

        $ress = $query->where('paid',1)->group("month")->select()->toArray();
        foreach ($ress as $rr) {
            if(isset( $redata[$re['month']])) {
                $redata[$rr['month']]['paid_num'] = (int)$rr['total_num'];
            }
        }
    }

    protected function getRelation(&$redata, $date, $format, $merId = '')
    {
        $field = Db::raw("from_unixtime(unix_timestamp(UserRelation.create_time),'{$format}') as month,count(*) as count");
        $res = $this->productRelationQuery($date, $merId)
            ->field($field)
            ->group("month")
            ->select()->toArray();
        foreach ($res as $re) {
            if(isset( $redata[$re['month']])) {
                $redata[$re['month']]['relation'] = $re['count'];
            }
        }
    }

    protected function getVisit(&$redata, $date, $format, $merId = '')
    {
        $field = Db::raw("from_unixtime(unix_timestamp(UserVisit.create_time),'{$format}') as month,count(*) as count");
        $res = $this->productVisitQuery($date, $merId)
            ->field($field)
            ->group("month")
            ->select()->toArray();
        foreach ($res as $re) {
            if(isset( $redata[$re['month']])) {
                $redata[$re['month']]['visit'] = $re['count'];
            }
        }
    }

    /**
     * 商品浏览统计查询，浏览记录通过商品 ID 关联商户。
     */
    protected function productVisitQuery($date, $merId = '', bool $mom = false)
    {
        $query = UserVisit::getDB()
            ->alias('UserVisit')
            ->join('StoreProduct Product', 'UserVisit.type_id = Product.product_id')
            ->where('UserVisit.type', 'product');
        if ($mom) {
            momTime($query, $date, 'UserVisit.create_time');
        } else {
            getModelTime($query, $date, 'UserVisit.create_time');
        }
        if ($merId) {
            $query->where('Product.mer_id', $merId);
        }
        if (app('request')->hasMacro('regionAuthority') && $region = app('request')->regionAuthority()) {
            $query->whereIn('Product.mer_id', $region);
        }
        return $query;
    }

    /**
     * 商品收藏统计查询，收藏关系中的 type_id 对应商品 SPU。
     */
    protected function productRelationQuery($date, $merId = '', bool $mom = false)
    {
        $query = UserRelation::getDB()
            ->alias('UserRelation')
            ->join('StoreSpu Spu', 'UserRelation.type_id = Spu.spu_id')
            ->where('UserRelation.type', 1);
        if ($mom) {
            momTime($query, $date, 'UserRelation.create_time');
        } else {
            getModelTime($query, $date, 'UserRelation.create_time');
        }
        if ($merId) {
            $query->where('Spu.mer_id', $merId);
        }
        if (app('request')->hasMacro('regionAuthority') && $region = app('request')->regionAuthority()) {
            $query->whereIn('Spu.mer_id', $region);
        }
        return $query;
    }

    /**
     * 商品加购统计查询，购物车表自身记录商户 ID。
     */
    protected function productCartQuery($date, $merId = '', bool $mom = false)
    {
        $query = StoreCart::getDB()
            ->alias('StoreCart')
            ->where('StoreCart.is_pay', 0)
            ->where('StoreCart.is_new', 0)
            ->where('StoreCart.is_fail', 0);
        if ($mom) {
            momTime($query, $date, 'StoreCart.create_time');
        } else {
            getModelTime($query, $date, 'StoreCart.create_time');
        }
        if ($merId) {
            $query->where('StoreCart.mer_id', $merId);
        }
        if (app('request')->hasMacro('regionAuthority') && $region = app('request')->regionAuthority()) {
            $query->whereIn('StoreCart.mer_id', $region);
        }
        return $query;
    }

    public function catePieCahrt($merId = '', int $parentId = 0)
    {
        $adminId = app('request')->adminId() ?: '';
        [$cacheky, $cacheTags] = CacheService::setWithTags(
            CacheService::ANALYTICS_PRODUCT_CATEGORY_CHART,
            compact('merId', 'parentId', 'adminId')
        );

        return Cache::tag($cacheTags)->remember($cacheky, function () use ($merId, $parentId) {
            $merId = $merId ?: '';
            $parent = $parentId
                ? StoreCategory::getDB()
                    ->where('store_category_id', $parentId)
                    ->where('mer_id', 0)
                    ->where('type', 0)
                    ->find()
                : null;
            if ($parentId && !$parent) {
                return [];
            }

            $level = $parent ? ((int)$parent['level'] + 1) : 0;
            $field = Db::raw('Category.store_category_id as id,Category.cate_name as name,Category.pid as parent_id,Category.level as level,count(Product.product_id) as count');
            $query = $this->dao->getSearch([])
                ->alias('Product')
                ->join('StoreCategory Leaf', 'Product.cate_id = Leaf.store_category_id')
                ->join('StoreCategory Category', "((Leaf.store_category_id = Category.store_category_id) OR (Leaf.path LIKE CONCAT('%/', Category.store_category_id, '/%')))")
                ->where('Leaf.mer_id', 0)
                ->where('Leaf.type', 0)
                ->where('Category.mer_id', 0)
                ->where('Category.type', 0)
                ->where('Category.level', $level)
                ->when($parentId, function ($query) use ($parentId) {
                    $query->where('Category.pid', $parentId);
                })
                ->when($merId, function ($query) use ($merId) {
                    if (is_array($merId)) {
                        $query->whereIn('Product.mer_id', $merId);
                    } else {
                        $query->where('Product.mer_id', $merId);
                    }
                });
            // 分组权限
            if (app('request')->hasMacro('regionAuthority') && $region = app('request')->regionAuthority()) {
                $query->whereIn('Product.mer_id', $region);
            }
            $res = $query
                ->field($field)
                ->group('Category.store_category_id,Category.cate_name,Category.pid,Category.level')
                ->order('count DESC,Category.sort DESC')
                ->select()->toArray();

            $categoryIds = array_column($res, 'id');
            $childParentIds = $categoryIds
                ? StoreCategory::getDB()
                    ->whereIn('pid', $categoryIds)
                    ->where('mer_id', 0)
                    ->where('type', 0)
                    ->column('pid')
                : [];
            $childParentIds = array_fill_keys(array_map('intval', array_unique($childParentIds)), true);
            $redata = [];
            foreach($res as $re) {
                $id = (int)$re['id'];
                $redata[] = [
                    'id' => $id,
                    'name' => $re['name'],
                    'value' => (int)$re['count'],
                    'parent_id' => (int)$re['parent_id'],
                    'level' => (int)$re['level'],
                    'has_children' => isset($childParentIds[$id])
                ];
            }
            return $redata;
        }, self::CACHA_TIME);
    }


    public function typePieCahrt($merId = '')
    {
        $adminId = app('request')->adminId() ?: '';
        [$cacheky, $cacheTags] = CacheService::setWithTags(
            CacheService::ANALYTICS_PRODUCT_TYPE_CHART,
            compact('merId', 'adminId')
        );
        return Cache::tag($cacheTags)->remember($cacheky, function () use ($merId) {
            $merId = $merId ? : '';
            // 0实体商品，1虚拟商品，2网盘，3卡密，4预约商品，5次卡/年卡商品
            $names = ['实体商品', '虚拟商品', '网盘商品', '卡密商品', '预约商品', '次卡/年卡商品'];
            $where = $merId ? ['mer_id' => $merId] : [];
            $field = Db::raw("count(*) as count,type");
            $query = $this->dao->getSearch($where);
            // 分组权限
            if (app('request')->hasMacro('regionAuthority') && $region = app('request')->regionAuthority()) {
                $query->whereIn('mer_id', $region);
            }
            $res = $query
                ->where('product_type',0)
                ->field($field)
                ->group('type')
                ->order('type ASC')
                ->select()->toArray();
            $redata = [];
            foreach($res as $re) {
                $type = (int)$re['type'];
                $redata[] = [
                    'name' => $names[$type] ?? '其他商品',
                    'value' => $re['count']
                ];
            }
            return $redata;
        }, self::CACHA_TIME);
    }

}
