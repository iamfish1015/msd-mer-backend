<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家工作台聚合（D-548 / 阶段 8 J6）
// | 口径：只读聚合本店商品/订单/售后/客服/资料；不改价格/库存/订单。
// | 权限：商家 token 由 MerchantTokenMiddleware 提供，mer_id 强制本店。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MerchantWorkbenchRepository
{
    const AFTER_SALE = 'meishida_after_sale';
    const EXT = 'meishida_merchant_ext';
    const POINT = 'meishida_selling_point';

    /** 工作台概览：KPI + 待办 + 快捷入口 + 资料提示 */
    public function overview(int $merId): array
    {
        if ($merId <= 0) throw new ValidateException('品牌参数错误');
        $merchant = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)
            ->field('mer_id,mer_name,mer_avatar,service_phone,mer_info,create_time')->find();
        if (!$merchant) throw new ValidateException('品牌不存在');

        $ext = Db::name(self::EXT)->where('mer_id', $merId)->find() ?: [];
        $certLevel = (int)($ext['cert_level'] ?? 0);
        $pointCount = (int)Db::name(self::POINT)->where('mer_id', $merId)
            ->where('product_id', 0)->where('is_show', 1)->count();

        $todayStart = date('Y-m-d 00:00:00');
        $todayEnd = date('Y-m-d 23:59:59');
        $todayOrders = (int)$this->paidOrders($merId)->whereBetween('pay_time', [$todayStart, $todayEnd])->count();
        $todayGmv = round((float)$this->paidOrders($merId)->whereBetween('pay_time', [$todayStart, $todayEnd])->sum('pay_price'), 2);
        $ordersTotal = (int)$this->paidOrders($merId)->count();
        $pendingDeliver = (int)$this->paidOrders($merId)->where('status', 0)->count();
        $afterSalePending = (int)Db::name(self::AFTER_SALE)->where('mer_id', $merId)
            ->where('status', 1)->where('is_del', 0)->count();
        $kefuUnread = (int)Db::name('store_service_user')->where('mer_id', $merId)->sum('service_unread');
        $productsTotal = (int)Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)->count();
        $productsOn = (int)Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)
            ->where('status', 1)->where('is_show', 1)->count();

        $tips = [];
        if ($certLevel < 1) $tips[] = '商家认证未完成';
        if (trim((string)($ext['cold_storage_capacity'] ?? '')) === '' && (int)($ext['cold_truck_num'] ?? 0) <= 0) {
            $tips[] = '冷链能力未填写';
        }
        if ($pointCount <= 0) $tips[] = '店铺卖点未设置';
        if (trim((string)($merchant['service_phone'] ?? '')) === '') $tips[] = '店铺电话未填写';

        $todos = [
            [
                'key' => 'deliver', 'label' => '待发货订单', 'count' => $pendingDeliver,
                'link' => '/merchant/order/list', 'hint' => '去订单管理发货',
            ],
            [
                'key' => 'after_sale', 'label' => '售后待审核', 'count' => $afterSalePending,
                'link' => '', 'hint' => '请在小程序「品牌工作台 → 售后审核」处理',
            ],
            [
                'key' => 'kefu', 'label' => '客服未读', 'count' => $kefuUnread,
                'link' => '/kefu', 'hint' => '进入客服会话',
            ],
            [
                'key' => 'profile', 'label' => '店铺资料待完善', 'count' => count($tips),
                'link' => '/merchant/systemForm/modifyStoreInfo', 'hint' => $tips ? implode('、', $tips) : '资料已完善',
            ],
        ];

        $links = [
            ['key' => 'product', 'label' => '商品管理', 'desc' => '上下架 / 库存 / 价格', 'link' => '/merchant/product/list', 'icon' => '品'],
            ['key' => 'order', 'label' => '订单管理', 'desc' => '发货 / 订单查询', 'link' => '/merchant/order/list', 'icon' => '单'],
            ['key' => 'refund', 'label' => '退款单', 'desc' => '原生退款处理', 'link' => '/merchant/order/refund', 'icon' => '退'],
            ['key' => 'statistic', 'label' => '经营统计', 'desc' => '订单 / 商品分析', 'link' => '/merchant/statistic/order', 'icon' => '统'],
            ['key' => 'coupon', 'label' => '优惠券', 'desc' => '发券 / 用量', 'link' => '/merchant/marketing/coupon/list', 'icon' => '券'],
            ['key' => 'seckill', 'label' => '秒杀', 'desc' => '本品牌秒杀活动', 'link' => '/merchant/marketing/seckill/store_seckill/list', 'icon' => '秒'],
            ['key' => 'customer', 'label' => '客户管理', 'desc' => '客户 / 标签', 'link' => '/merchant/user/list', 'icon' => '客'],
            ['key' => 'store', 'label' => '店铺设置', 'desc' => '资料 / 资质 / 冷链', 'link' => '/merchant/systemForm/modifyStoreInfo', 'icon' => '店'],
            ['key' => 'service', 'label' => '客服设置', 'desc' => '客服账号 / 常用语', 'link' => '/merchant/config/service', 'icon' => '服'],
            ['key' => 'chat', 'label' => '客服会话', 'desc' => '回复买家消息', 'link' => '/kefu', 'icon' => '聊'],
        ];

        return [
            'merchant' => [
                'mer_id' => $merId,
                'mer_name' => (string)$merchant['mer_name'],
                'mer_avatar' => (string)($merchant['mer_avatar'] ?? ''),
                'cert_level' => $certLevel,
                'cert_level_text' => ['未认证', '主体认证', '食品资质', '冷链认证', '实地认证'][$certLevel] ?? '未认证',
                'vip_flag' => (int)($ext['vip_flag'] ?? 0),
                'service_phone' => (string)($merchant['service_phone'] ?? ''),
            ],
            'cards' => [
                'today_orders' => $todayOrders,
                'today_gmv' => $todayGmv,
                'pending_deliver' => $pendingDeliver,
                'after_sale_pending' => $afterSalePending,
                'kefu_unread' => $kefuUnread,
                'products_on' => $productsOn,
                'products_total' => $productsTotal,
                'orders_total' => $ordersTotal,
            ],
            'todos' => $todos,
            'tips' => $tips,
            'links' => $links,
        ];
    }

    /** 近 N 日订单/GMV 趋势（按支付时间归期） */
    public function trend(int $merId, int $days = 7): array
    {
        if ($merId <= 0) throw new ValidateException('品牌参数错误');
        $days = max(1, min(30, $days));
        $start = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $rows = $this->paidOrders($merId)
            ->whereBetween('pay_time', [$start . ' 00:00:00', date('Y-m-d') . ' 23:59:59'])
            ->field('DATE(pay_time) d, COUNT(*) orders, SUM(pay_price) gmv')
            ->group('d')->select()->toArray();
        $map = array_column($rows, null, 'd');
        $list = [];
        for ($i = 0; $i < $days; $i++) {
            $ts = strtotime($start . ' +' . $i . ' days');
            $date = date('Y-m-d', $ts);
            $row = $map[$date] ?? [];
            $list[] = [
                'date' => $date,
                'label' => date('m-d', $ts),
                'orders' => (int)($row['orders'] ?? 0),
                'gmv' => round((float)($row['gmv'] ?? 0), 2),
            ];
        }
        return ['days' => $days, 'start' => $start, 'list' => $list];
    }

    private function paidOrders(int $merId)
    {
        return Db::name('store_order')->where('mer_id', $merId)->where('paid', 1)
            ->where('is_del', 0)->where('is_system_del', 0);
    }
}
