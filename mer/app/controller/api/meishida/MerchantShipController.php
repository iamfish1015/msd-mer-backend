<?php
// +----------------------------------------------------------------------
// | 每食达 V5.1 P0：商户小程序发货（普通快递）控制器
// | 新增文件，不改既有。路由见 route/api/meishidaShip.php（scan dir 自动加载）。
// | 鉴权：UserTokenMiddleware（买家 token + 商户员工绑定）→ 严格 role===1 才可发货。
// | 契约：
// |   GET  /api/meishida/merchant/order/ship/flags?order_ids=1,2
// |        → {role, can_write, flags:{"1":{can,reason}}}
// |   GET  /api/meishida/merchant/order/ship/prep?order_id=
// |        → {can_ship,can_write,role,reason,reason_text,express_hot[],order{...}}
// |        P0 安全（2026-12-17）：未认证商家/非店主 → HTTP 403；订单不存在/已删除/非本店
// |        → HTTP 404；两者 order 恒为 null（不回任何订单体，防越权读 PII 与订单枚举）。
// |        仅「本店 + role=1 + 订单归属本店」才 200 并回发货必需字段。
// |   GET  /api/meishida/merchant/order/express?keyword=
// |        → {list:[{code,name}], count}
// |   POST /api/meishida/merchant/order/ship
// |        body {order_id,express_code,delivery_no,remark,confirm_dup}
// |        → 成功 {order_id,order_sn,delivery_name,delivery_no,status:1,dup:[]}
// |        → 需二次确认 {need_confirm_dup:true,dup:[{order_id,order_sn,status_text}]}（仍是 status=200）
// | 通知：PC 侧 runDelivery() 的 notify 块为死代码（见 03 清单 P1-1），本控制器按
// |       系统配置 merchant_ship_notify（缺省=1）补发；BE 修好后应把该开关置 0 防双发。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantShipRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class MerchantShipController extends BaseController
{
    /** @var MerchantShipRepository */
    protected $repository;

    public function __construct(App $app, MerchantShipRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 列表页批量问「哪些单能发货」+ 权限（最多 20 单） */
    public function flags()
    {
        $raw = (string)$this->request->param('order_ids', '');
        $ids = [];
        foreach (preg_split('/[^0-9]+/', $raw) as $seg) {
            if ($seg !== '' && ctype_digit($seg)) $ids[] = (int)$seg;
        }
        return app('json')->success($this->repository->flags((int)$this->request->uid(), $ids));
    }

    /**
     * 发货页详情（订单 + 常用快递 + 可发货判定）
     * P0 IDOR 修复：越权/非本店一律 fail-closed —— 403/404 且不回订单体。
     */
    public function prep()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        $res = $this->repository->prep((int)$this->request->uid(), $orderId);
        $reason = (string)($res['reason'] ?? '');
        if ($reason === 'not_bound' || $reason === 'no_perm') {
            return app('json')->code(403)->fail((string)($res['reason_text'] ?? '无权限'), $res);
        }
        if ($reason === 'not_found') {
            // 不存在 / 已删除 / 非本店 同一响应，不区分（防订单枚举）
            return app('json')->code(404)->fail((string)($res['reason_text'] ?? '订单不存在或不属于本店'), $res);
        }
        return app('json')->success($res);
    }

    /** 快递公司搜索（服务端，≤30 条；不拉 1101 条全量） */
    public function express()
    {
        $kw = (string)$this->request->param('keyword', '');
        $list = $this->repository->searchExpress($kw, 30);
        return app('json')->success(['list' => $list, 'count' => count($list)]);
    }

    /** 发货 */
    public function ship()
    {
        $uid = (int)$this->request->uid();
        $orderId = (int)$this->request->param('order_id', 0);
        $in = [
            'express_code' => (string)$this->request->param('express_code', ''),
            'delivery_no' => (string)$this->request->param('delivery_no', ''),
            'remark' => (string)$this->request->param('remark', ''),
            'confirm_dup' => (int)$this->request->param('confirm_dup', 0),
        ];

        // 先取 merId（发货成功后通知需要；失败时为空则不通知）
        $staff = $this->repository->staffOrNull($uid);
        $merId = $staff ? (int)($staff['mer_id'] ?? 0) : 0;

        $res = $this->repository->ship($uid, $orderId, $in);
        if (!empty($res['need_confirm_dup'])) {
            return app('json')->success($res);
        }
        $this->notifyShipped(
            $orderId,
            $merId,
            (string)$res['order_sn'],
            (string)$res['delivery_name'],
            (string)$res['delivery_no']
        );
        return app('json')->success('发货成功', $res);
    }

    /** 开关：系统配置 merchant_ship_notify，缺省 1（开） */
    private function notifyEnabled(): bool
    {
        $v = null;
        try {
            $v = systemConfig('merchant_ship_notify');
        } catch (\Throwable $e) {
            $v = null;
        }
        if ($v === null || $v === '') return true;
        return (int)$v === 1;
    }

    /**
     * 补发发货通知（与 PC 侧死代码同口径；全部异常内吞，不影响发货结果）
     */
    private function notifyShipped(int $orderId, int $merId, string $orderSn, string $deliveryName, string $deliveryNo): void
    {
        if ($orderId <= 0 || $merId <= 0 || $deliveryNo === '') return;
        if (!$this->notifyEnabled()) return;
        // 幂等：同订单只补发一次（防客户端重试/并发导致站内信×2）+ 与 runDelivery 修复后的通知双发护栏
        $latch = 'msd_ship_notify_' . $orderId . '_' . md5($deliveryNo);
        try {
            if (\think\facade\Cache::get($latch)) return;
            \think\facade\Cache::set($latch, 1, 86400);
        } catch (\Throwable $e) {
            // 缓存不可用时不阻断（发货本身已幂等，重复调用概率极低）
        }
        try {
            $order = Db::name('store_order')
                ->where('order_id', $orderId)
                ->field('uid,user_address')
                ->find();
            if (!$order) return;
            $uid = (int)$order['uid'];
            if ($uid <= 0) return;
            $address = (string)($order['user_address'] ?? '');

            $productName = '';
            try {
                $ci = Db::name('store_order_product')->where('order_id', $orderId)->value('cart_info');
                if (is_string($ci)) $ci = json_decode($ci, true);
                if (is_array($ci)) $productName = (string)($ci['product']['store_name'] ?? '');
            } catch (\Throwable $e) {
                $productName = '';
            }

            // ① 新站内通知中心（order.shipped 场景；handled=true 时旧站内信跳过）
            $v2Shipped = false;
            try {
                $v2Shipped = \app\common\services\meishida\NoticeDispatchService::fire('order.shipped', [
                    'order_id' => $orderId,
                    'order_sn' => $orderSn,
                    'uid' => $uid,
                    'mer_id' => $merId,
                    'order_mer_id' => $merId,
                    'product_name' => $productName,
                    'address' => $address,
                    'delivery_name' => $deliveryName,
                    'delivery_no' => $deliveryNo,
                    'delivery_text' => $deliveryNo !== '' ? '，物流单号：' . $deliveryNo : '',
                    'delivery_time' => date('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable $e) {
                $v2Shipped = false;
            }

            // ② 微信订阅消息（发货）
            try {
                app()->make(\app\common\services\meishida\SubscribeNotifyService::class)->orderDelivered($uid, $orderId, [
                    'order' => [
                        'product_name' => $productName,
                        'order_sn' => $orderSn,
                        'delivery_time' => date('Y-m-d H:i'),
                        'address' => $address,
                        'delivery_name' => $deliveryName,
                        'delivery_id' => $deliveryNo,
                    ],
                ]);
            } catch (\Throwable $e) {
            }

            // ③ 聊天（IM）提示买家
            try {
                app()->make(\app\common\services\meishida\ImMessageService::class)->text(
                    $merId,
                    $uid,
                    '您的订单 ' . $orderSn . ' 已发货，请注意查收。'
                );
            } catch (\Throwable $e) {
            }

            // ④ 旧站内信（v2 未接管时才发，避免双份）
            if (!$v2Shipped) {
                try {
                    app()->make(\app\common\services\meishida\NoticeCenterService::class)->push(
                        $uid,
                        'order_delivery',
                        '订单已发货',
                        '您的订单 ' . $orderSn . ' 已发货，请注意查收。',
                        '/pages/meishida-order/order-detail?order_id=' . $orderId,
                        $merId
                    );
                } catch (\Throwable $e) {
                }
            }
        } catch (\Throwable $e) {
        }
    }
}
