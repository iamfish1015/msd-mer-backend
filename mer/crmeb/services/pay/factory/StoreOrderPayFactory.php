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
namespace crmeb\services\pay\factory;

use app\common\model\store\order\StoreGroupOrder;
use app\common\model\user\User;
use crmeb\services\pay\dto\PayOrderDto;
use think\exception\ValidateException;

class StoreOrderPayFactory
{
    public static function make(
        string $type,
        ?User $user,
        StoreGroupOrder $groupOrder,
        ?string $returnUrl = '',
        bool $isApp = false,
        $combine = null,
        string $authCode = ''
    ): PayOrderDto {
        $returnUrl = $returnUrl ?: '';
        $driver = 'weixin';
        $groupOrderSn = (string)$groupOrder['group_order_sn'];
        $orderSn = $groupOrderSn;
        $payPrice = (string)$groupOrder['pay_price'];
        $subOrders = [];
        $subMchid = '';
        if (strpos($type, 'alipay') === 0) {
            $driver = 'alipay';
        } else {
            $config = systemConfig(['open_wx_combine', 'wechat_service_tool']);
            $serviceTool = (int)($config['wechat_service_tool'] ?? 0);
            $isPointsOrder = (int)($groupOrder['activity_type'] ?? 0) === 20;
            if (is_null($combine)) {
                $combine = (bool)($config['open_wx_combine'] ?? false)
                    && in_array($type, ['weixin', 'weixinApp', 'routine', 'h5', 'weixinQr'], true)
                    && !$isPointsOrder;
            }
            if ($type === 'weixinBarCode') {
                $combine = false;
            }
            // 积分商品不参与微信合单或服务商分账，覆盖显式传入的合单参数。
            if ($isPointsOrder) {
                $combine = false;
            }
            if ($combine) {
                $orderModels = $groupOrder->orderList;
                foreach ($orderModels as $order) {
                    if ((float)$order->pay_price <= 0) {
                        continue;
                    }
                    $orderSn = (string)$order->order_sn;
                    $payPrice = (string)$order->pay_price;
                    // 平台收付通使用商户 sub_mchid，服务商支付使用入驻申请生成的 applyment_id。
                    $subMchid = $serviceTool === 1
                        ? (string)$order->merchant->applyment_id
                        : (string)$order->merchant->sub_mchid;
                    if ($subMchid === '' || ($serviceTool === 1 && !(int)$order->merchant->applyment_switch)) {
                        throw new ValidateException($serviceTool === 1
                            ? '商户尚未完成微信支付进件，暂不能使用服务商支付'
                            : '商户未配置微信支付子商户号，暂不能使用平台收付通支付');
                    }
                    $subOrders[] = [
                        'mchid' => (string)systemConfig('wechat_service_merid'),
                        'sub_mchid' => $subMchid,
                        'pay_price' => $payPrice,
                        'order_sn' => $orderSn,
                        'attach' => 'order',
                        'settle_info' => ['profit_sharing' => true],
                    ];
                }
                // 微信合单至少需要两笔有效子单，过滤零金额子单后重新判断。
                $driver = count($subOrders) >= 2 ? 'combine' : 'partner';
                if ($driver === 'combine') {
                    $orderSn = $groupOrderSn;
                    $payPrice = '';
                } elseif ($subOrders !== []) {
                    $orderSn = (string)$subOrders[0]['order_sn'];
                    $payPrice = (string)$subOrders[0]['pay_price'];
                    $subMchid = (string)$subOrders[0]['sub_mchid'];
                }
            }
        }

        if (in_array($type, ['weixin', 'alipay'], true) && $isApp) {
            $type .= 'App';
        }

        $h5SceneInfo = null;
        if ($type === 'h5') {
            $siteUrl = rtrim((string)(systemConfig('site_url') ?: request()->domain()), '/');
            $h5SceneInfo = [
                'payer_client_ip' => request()->ip(),
                'h5_info' => [
                    'type' => 'Wap',
                    'app_url' => $siteUrl,
                    'app_name' => '商城',
                ],
            ];
        }

        $wechatUserId = (int)($user['wechat_user_id'] ?? 0);
        $dto = new PayOrderDto($driver, $type);
        $dto->orderSn = $orderSn;
        $dto->payPrice = $payPrice;
        $dto->body = '订单支付';
        $dto->attach = 'order';
        $dto->returnUrl = $returnUrl;
        $dto->authCode = $authCode;
        $dto->wechatUserId = $wechatUserId;
        $dto->subOrders = $subOrders;
        $dto->extra = [
            'sub_mchid' => $subMchid,
            'profit_sharing' => $driver === 'partner' ? 'Y' : '',
            'payer_client_ip' => request()->ip(),
            'scene_info' => $h5SceneInfo,
        ];

        return $dto;
    }

}
