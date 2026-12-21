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
use Qinii\WechatPayment\Combine\CombineDto;
use Qinii\WechatPayment\Partner\PartnerRefundDto;
use Qinii\WechatPayment\Enum\PayMode;
use Qinii\WechatPayment\Enum\PayType;
use Qinii\WechatPayment\ProfitSharing\ProfitSharingDto;
use Qinii\WechatPayment\ProfitSharing\ReceiverDto;
use think\exception\ValidateException;

class Combine extends BasePay implements PayInterface
{

    public function pay($type, $order, $openid)
    {
        if ($type === 'weixinBarCode') {
            throw new ValidateException('平台收付通合单不支持付款码支付');
        }

        $payType = [
            'weixin' => PayType::OFFICIAL,
            'routine' => PayType::MINI_PROGRAM,
            'h5' => PayType::H5,
            'weixinQr' => PayType::NATIVE,
            'weixinApp' => PayType::APP,
        ][$type] ?? null;
        if ($payType === null) {
            throw new ValidateException('不存在的支付方式');
        }

        $subOrders = (array)($order['sub_orders'] ?? []);
        // 收付通合单允许单个子订单；旧订单没有 sub_orders 时按当前订单补齐。
        if ($subOrders === []) {
            $subOrders = [$order];
        }
        $account = ($type === 'routine') ? 'routine' : 'default';
        $service = new QiniiPaymentService($account);

        $dto = CombineDto::fromArray([
            'pay_mode' => PayMode::PARTNER,
            'combine_out_trade_no' => (string)($order['order_sn'] ?? ''),
            'openid' => $openid,
            'pay_type' => $payType,
            'payer_client_ip' => (string)($order['payer_client_ip'] ?? request()->ip()),
            'scene_info' => $payType === PayType::H5
                ? array_replace($this->h5SceneInfo($order), ['device_id' => 'shop-system'])
                : ($order['scene_info'] ?? null),
            'sub_orders' => array_map(static function (array $subOrder) use ($order): array {
                $subMchid = (string)($subOrder['sub_mchid'] ?? '');
                if ($subMchid === '') {
                    throw new ValidateException('微信支付子商户号不能为空，无法发起合单支付');
                }
                return [
                    'mchid' => (string)($order['mchid'] ?? systemConfig('wechat_service_merid')),
                    'sub_mchid' => $subMchid,
                    'attach' => (string)($order['attach'] ?? ''),
                    'total_amount' => (int)bcmul((string)($subOrder['pay_price'] ?? 0), '100', 0),
                    'out_trade_no' => (string)($subOrder['order_sn'] ?? ''),
                    'description' => (string)($order['body'] ?? '订单支付'),
                    'settle_info' => array_replace(
                        (array)($subOrder['settle_info'] ?? []),
                        ['profit_sharing' => true],
                    ),
                ];
            }, $subOrders),
        ]);
        return ['config' => $service->raw()->combine()->create($dto)];
    }

    public function payOrderRefund(string $outTradeNo, array $options = [], $channel = '')
    {
        $refund = PartnerRefundDto::fromArray([
            'sub_mchid' => (string)($options['sub_mchid'] ?? ''),
            'out_trade_no' => (string)($options['order_sn'] ?? $outTradeNo),
            'transaction_id' => (string)($options['transaction_id'] ?? ''),
            'out_refund_no' => (string)($options['refund_order_sn'] ?? ($options['refund_id'] ?? $outTradeNo)),
            'total_fee' => (int)bcmul((string)($options['pay_price'] ?? 0), '100', 0),
            'refund_fee' => (int)bcmul((string)($options['refund_price'] ?? 0), '100', 0),
            'reason' => (string)($options['desc'] ?? ($options['reason'] ?? '')),
            'notify_url' => (string)($options['notify_url'] ?? (
                rtrim((string)systemConfig('site_url'), '/') . '/api/pay/refund/combine'
            )),
            'refund_account' => (string)($options['refund_account'] ?? ''),
        ]);
        $account = $this->resolvePaymentAccessEnd($channel) === 'mini' ? 'routine' : 'default';
        $service = new QiniiPaymentService($account);
        $config = $service->raw()->combine()->ecommerceRefund($refund);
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
        $subMchid = (string)($options['sub_mchid'] ?? '');
        return $service->raw()->combine()->queryEcommerceRefund($outRefundNo, $subMchid);
    }

    public function profitsharingOrder($order, $finish)
    {
        $dto = ProfitSharingDto::fromArray([
            'transaction_id' => (string)($order['transaction_id'] ?? ''),
            'out_order_no' => (string)($order['out_order_no'] ?? ($order['order_sn'] ?? '')),
            'sub_mchid' => (string)($order['sub_mchid'] ?? ''),
            'finish' => (bool)$finish,
            'receivers' => (array)($order['receivers'] ?? []),
        ]);
        $service = new QiniiPaymentService((string)($order['account'] ?? 'default'));
        $client = $service->profitSharing()->ecommerce();
        foreach ($dto->receivers as $receiver) {
            if ($receiver->type !== 'PERSONAL_OPENID') {
                continue;
            }
            try {
                $client->addReceiver(
                    ReceiverDto::fromArray([
                        'type' => $receiver->type,
                        'account' => $receiver->account,
                        'name' => $receiver->name,
                        'relation_type' => 'USER',
                    ])
                );
            } catch (\Throwable $e) {
                $message = $e->getMessage();
                if (!str_contains($message, '存在') && !str_contains(strtoupper($message), 'EXIST')) {
                    throw $e;
                }
            }
        }
        $config = $client->create($dto);
        return $config;
    }

    public function profitsharingFinishOrder($order)
    {
        $dto = ProfitSharingDto::fromArray([
            'transaction_id' => (string)($order['transaction_id'] ?? ''),
            'out_order_no' => (string)($order['out_order_no'] ?? ($order['order_sn'] ?? '')),
            'sub_mchid' => (string)($order['sub_mchid'] ?? ''),
            'description' => (string)($order['description'] ?? '订单分账完结'),
        ]);
        $service = new QiniiPaymentService((string)($order['account'] ?? 'default'));
        $config = $service->profitSharing()->ecommerce()->finish($dto);
        return $config;
    }

    public function profitsharingStatus($options): array
    {
        $dto = ProfitSharingDto::fromArray([
            'transaction_id' => (string)($options->transaction_id ?? ''),
            'out_order_no' => (string)($options->profitsharing_sn ?? ''),
            'sub_mchid' => (string)($options->merchant->sub_mchid ?? ''),
        ]);
        $service = new QiniiPaymentService((int)($options->order->pay_type ?? 0) === 2 ? 'routine' : 'default');
        return $service->profitSharing()->ecommerce()->query($dto);
    }

    public function profitsharingAmounts($options): array
    {
        $dto = ProfitSharingDto::fromArray([
            'transaction_id' => (string)($options->transaction_id ?? ''),
            'out_order_no' => (string)($options->profitsharing_sn ?? ''),
            'sub_mchid' => (string)($options->merchant->sub_mchid ?? ''),
        ]);
        $service = new QiniiPaymentService((int)($options->order->pay_type ?? 0) === 2 ? 'routine' : 'default');
        return $service->profitSharing()->ecommerce()->queryAmounts($dto);
    }

    public function handleNotify()
    {

    }

}
