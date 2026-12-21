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
namespace crmeb\services\pay\storage;

use crmeb\services\pay\BasePay;
use crmeb\services\pay\PayInterface;
use crmeb\services\pay\QiniiPaymentService;
use Qinii\WechatPayment\Enum\PayType;
use Qinii\WechatPayment\Payment\PaymentDto;
use Qinii\WechatPayment\Payment\PaymentRefundDto;
use think\exception\ValidateException;

class Weixin extends BasePay implements PayInterface
{

    public function pay($type, $order, $openid)
    {
        switch ($type){
            case 'h5':
                $config = $this->qiniiPay(PayType::H5, $order, $openid);
                break;
            case 'weixin':
                $config = $this->qiniiPay(PayType::OFFICIAL, $order, $openid);
                break;
            case 'weixinQr':
                $config = $this->qiniiPay(PayType::NATIVE, $order, $openid);
                break;
            case 'weixinApp':
                $config = $this->qiniiPay(PayType::APP, $order, $openid);
                break;
            case 'weixinBarCode':
                if ((bool)systemConfig('pay_wechat_type')) {
                    throw new ValidateException('微信付款码支付仅支持 API v2，请关闭普通微信支付 v3 后再使用');
                }
                $config = $this->qiniiPay(
                    PayType::MICROPAY,
                    $order,
                    '',
                    'default',
                    (string)($order['authCode'] ?? $order['auth_code'] ?? '')
                );
                $config = $this->normalizeMicropayResult($config, (string)$order['order_sn'], $type);
                break;
            case 'routine':
                $config = $this->qiniiPay(
                    PayType::MINI_PROGRAM,
                    $order,
                    $openid,
                    'routine',
                );
                break;
            default:
                throw new ValidateException('不存在的支付方式');
                break;
        }
        return compact('config');
    }

    protected function qiniiPay(
        string $payType,
        array $order,
        string $openid = '',
        string $account = 'default',
        string $authCode = '',
    ): array {
        $dto = PaymentDto::fromArray([
            'pay_type' => $payType,
            'out_trade_no' => (string)$order['order_sn'],
            'total_fee' => (int)bcmul((string)$order['pay_price'], '100', 0),
            'description' => (string)$order['body'],
            'attach' => (string)($order['attach'] ?? ''),
            'openid' => $openid,
            'auth_code' => $authCode,
            'product_id' => (string)($order['product_id'] ?? $order['order_sn']),
            'payer_client_ip' => (string)($order['payer_client_ip'] ?? request()->ip()),
            'extra' => (array)($order['extra'] ?? []),
            'scene_info' => $payType === PayType::H5
                ? $this->h5SceneInfo($order)
                : ($order['scene_info'] ?? null),
        ]);

        $service = new QiniiPaymentService($account);
        return $service->create($dto);
    }

    public function payOrderRefund(string $outTradeNo, array $options = [], $channel = '')
    {
        $refund = PaymentRefundDto::fromArray([
            'out_trade_no' => ($options['type'] ?? '') === 'transaction_id'
                ? ''
                : (string)($options['out_trade_no'] ?? $outTradeNo),
            'transaction_id' => ($options['type'] ?? '') === 'transaction_id'
                ? (string)($options['transaction_id'] ?? $outTradeNo)
                : (string)($options['transaction_id'] ?? ''),
            'out_refund_no' => (string)($options['refund_id'] ?? ($options['refund_no'] ?? $outTradeNo)),
            'total_fee' => (int)bcmul((string)($options['pay_price'] ?? 0), '100', 0),
            'refund_fee' => (int)bcmul((string)($options['refund_price'] ?? 0), '100', 0),
            'reason' => (string)($options['desc'] ?? ($options['reason'] ?? '')),
            'notify_url' => (string)($options['notify_url'] ?? (
                rtrim((string)systemConfig('site_url'), '/')
                . '/api/pay/refund/'
                . ($this->resolvePaymentAccessEnd($channel) === 'mini' ? 'routine' : 'wechat')
            )),
            'funds_account' => (string)($options['funds_account'] ?? ''),
            'goods_detail' => (array)($options['goods_detail'] ?? []),
        ]);
        $account = $this->resolvePaymentAccessEnd($channel) === 'mini' ? 'routine' : 'default';
        $service = new QiniiPaymentService($account);
        $config = $service->raw()->payment()->refund($refund);
        return compact('config');
    }

    public function refund(string $outTradeNo, array $options = [], $channel = '')
    {
        return $this->payOrderRefund($outTradeNo, $options, $channel);
    }

    public function queryRefund(string $outRefundNo, array $options = [], $channel = ''): array
    {
        $account = $this->resolvePaymentAccessEnd($channel) === 'mini' ? 'routine' : 'default';
        $service = new QiniiPaymentService($account);
        return $service->raw()->payment()->queryRefund($outRefundNo);
    }

    public function handleNotify()
    {

    }

}
