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

use app\common\model\store\order\PresellOrder;
use app\common\model\user\User;
use crmeb\services\pay\dto\PayOrderDto;
use crmeb\services\pay\PayAttach;
use think\exception\ValidateException;

class PresellOrderPayFactory
{
    public static function make(string $type, User $user, PresellOrder $order, ?string $returnUrl = '', bool $isApp = false): PayOrderDto
    {
        $returnUrl = $returnUrl ?: '';

        if (in_array($type, ['weixin', 'alipay'], true) && $isApp) {
            $type .= 'App';
        }

        $isWechat = in_array($type, ['weixin', 'weixinApp', 'routine', 'h5', 'weixinQr'], true);
        $usePartner = $isWechat && (bool)systemConfig('open_wx_combine');
        $driver = $usePartner ? 'partner' : self::driver($type);
        $serviceTool = (int)systemConfig('wechat_service_tool');
        $subMchid = $serviceTool === 1
            ? (string)$order->merchant->applyment_id
            : (string)$order->merchant->sub_mchid;
        if ($usePartner && ($subMchid === ''
            || ($serviceTool === 1 && !(int)($order->merchant->applyment_switch ?? 0)))) {
            throw new ValidateException($serviceTool === 1
                ? '商户尚未完成微信支付进件，暂不能使用服务商支付'
                : '商户未配置微信支付子商户号，暂不能使用服务商支付');
        }

        $dto = new PayOrderDto($driver, $type);
        $dto->orderSn = (string)$order['presell_order_sn'];
        $dto->payPrice = (string)$order['pay_price'];
        $dto->body = '尾款支付';
        $dto->attach = PayAttach::PRESELL;
        $dto->returnUrl = str_starts_with($type, 'alipay') ? $returnUrl : '';
        $dto->wechatUserId = (int)$user['wechat_user_id'];
        $dto->orderId = (string)$order['presell_order_id'];
        $dto->isApp = $isApp;

        if ($usePartner) {
            // 预售尾款只有一笔子订单，不能调用微信合单接口（合单要求至少两笔子订单）。
            $dto->extra = [
                'sub_mchid' => $subMchid,
                'profit_sharing' => 'Y',
                'payer_client_ip' => request()->ip(),
            ];
        }

        return $dto;
    }

    protected static function driver(string $type): string
    {
        return strpos($type, 'alipay') === 0 ? 'alipay' : 'weixin';
    }
}
