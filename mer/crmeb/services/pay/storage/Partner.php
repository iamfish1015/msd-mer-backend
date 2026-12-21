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
use Qinii\WechatPayment\Partner\PartnerDto;
use Qinii\WechatPayment\Partner\PartnerRefundDto;
use Qinii\WechatPayment\ProfitSharing\ProfitSharingDto;
use Qinii\WechatPayment\ProfitSharing\ReceiverDto;
use Qinii\WechatPayment\ProfitSharing\ReturnDto;
use think\exception\ValidateException;

class Partner extends BasePay implements PayInterface
{
    const DIVER_TYPE_WEIXIN = '1';
    //routine
    const DIVER_TYPE_ROUTINE = '0';

    public function pay($type, $order,$openid)
    {
        if ($type === 'weixinBarCode') {
            throw new ValidateException('服务商付款码支付当前仅支持 API v2，项目未启用服务商 v2 配置');
        }
        $payType = [
            'weixin' => PayType::OFFICIAL,
            'routine' => PayType::MINI_PROGRAM,
            'h5' => PayType::H5,
            'weixinQr' => PayType::NATIVE,
            'weixinApp' => PayType::APP,
            'weixinBarCode' => PayType::MICROPAY,
        ][$type] ?? null;

        if ($payType !== null) {
            $subMchid = (string)($order['sub_mchid'] ?? '');
            if ($subMchid === '') {
                throw new ValidateException('微信支付子商户号不能为空，无法发起服务商支付');
            }
            $dto = PartnerDto::fromArray([
                'pay_type' => $payType,
                'sub_mchid' => $subMchid,
                'out_trade_no' => (string)$order['order_sn'],
                'total_fee' => (int)bcmul((string)$order['pay_price'], '100', 0),
                'description' => (string)($order['body'] ?? ''),
                'attach' => (string)($order['attach'] ?? ''),
                'openid' => $openid,
                'auth_code' => (string)($order['authCode'] ?? ($order['auth_code'] ?? '')),
                'payer_client_ip' => (string)($order['payer_client_ip'] ?? request()->ip()),
                'extra' => (array)($order['extra'] ?? []),
                'profit_sharing' => (string)($order['profit_sharing'] ?? 'Y'),
                'scene_info' => $payType === PayType::H5
                    ? $this->h5SceneInfo($order)
                    : ($order['scene_info'] ?? null),
            ]);
            $account = $type === 'routine' ? 'routine' : 'default';
            $service = new QiniiPaymentService($account);
            $config = $service->raw()->partner()->create($dto);
            if ($type === 'weixinBarCode') {
                $config = $this->normalizeMicropayResult($config, (string)$order['order_sn'], $type);
            }
            return ['config' => $config];
        }
        throw new ValidateException('不存在的服务商支付方式');
    }

    public function handleNotify()
    {
        throw new ValidateException('服务商支付回调必须通过 Qinii 通知入口处理');
    }


    public function profitsharingStatus($options)
    {
        if ($options instanceof \app\common\model\store\order\StoreOrderProfitsharing) {
            $dto = ProfitSharingDto::fromArray([
                'transaction_id' => (string)$options->transaction_id,
                'out_order_no' => (string)$options->profitsharing_sn,
                'sub_mchid' => $this->resolveProfitsharingSubMchid($options),
            ]);
            $service = new QiniiPaymentService((int)$options->order->pay_type === 2 ? 'routine' : 'default');
            return $service->profitSharing()->partner()->query($dto);
        }
        throw new ValidateException('分账记录参数无效');
    }

    public function profitsharingAmounts($options): array
    {
        $dto = $this->profitsharingDto($options);
        return $this->profitsharingService($options)->profitSharing()->partner()->queryAmounts($dto);
    }

    public function profitsharingReturn($options): array
    {
        $dto = ReturnDto::fromArray((array)$options);
        return $this->profitsharingService($options)->profitSharing()->partner()->createReturn($dto);
    }

    public function profitsharingReturnStatus($options): array
    {
        $dto = ReturnDto::fromArray((array)$options);
        return $this->profitsharingService($options)->profitSharing()->partner()->queryReturn($dto);
    }

    protected function profitsharingDto($options): ProfitSharingDto
    {
        $transactionId = is_array($options)
            ? ($options['transaction_id'] ?? '')
            : ($options->transaction_id ?? '');
        $outOrderNo = is_array($options)
            ? ($options['out_order_no'] ?? ($options['profitsharing_sn'] ?? ''))
            : ($options->profitsharing_sn ?? '');
        return ProfitSharingDto::fromArray([
            'transaction_id' => (string)$transactionId,
            'out_order_no' => (string)$outOrderNo,
            'sub_mchid' => $this->resolveProfitsharingSubMchid($options),
        ]);
    }

    /**
     * 获取服务商分账查询所需的子商户号，兼容收付通单笔订单降级场景。
     * @param mixed $options 分账模型或已整理的参数数组
     * @return string 微信接口使用的子商户号
     */
    protected function resolveProfitsharingSubMchid($options): string
    {
        if (is_array($options)) {
            return (string)($options['sub_mchid'] ?? '');
        }

        $merchant = $options->merchant ?? null;
        if (!$merchant) {
            return '';
        }

        // 合单分账使用商户 sub_mchid；单笔订单若配置为服务商支付则使用 applyment_id。
        if ((int)($options->is_combine ?? 0) === 1) {
            return (string)($merchant->sub_mchid ?? '');
        }

        return (int)systemConfig('wechat_service_tool') === 1
            ? (string)($merchant->applyment_id ?? '')
            : (string)($merchant->sub_mchid ?? '');
    }

    protected function profitsharingService($options): QiniiPaymentService
    {
        $account = is_object($options)
            ? ((int)($options->order->pay_type ?? 0) === 2 ? 'routine' : 'default')
            : ((string)($options['account'] ?? 'default'));
        return new QiniiPaymentService($account);
    }

    public function profitsharing($order)
    {
        return $this->profitsharingOrder($order, false);
    }

    public function payOrderRefund(string $outTradeNo, array $options = [], $channel = '')
    {
        $account = $this->resolvePaymentAccessEnd($channel) === 'mini' ? 'routine' : 'default';
        if (!($options['ecommerce'] ?? false)) {
            $refund = PartnerRefundDto::fromArray([
                'sub_mchid' => (string)($options['sub_mchid'] ?? ''),
                'out_trade_no' => (string)($options['order_sn'] ?? $outTradeNo),
                'transaction_id' => (string)($options['transaction_id'] ?? ''),
                'out_refund_no' => (string)($options['refund_order_sn'] ?? ($options['refund_id'] ?? $outTradeNo)),
                'total_fee' => (int)bcmul((string)($options['pay_price'] ?? 0), '100', 0),
                'refund_fee' => (int)bcmul((string)($options['refund_price'] ?? 0), '100', 0),
                'reason' => (string)($options['desc'] ?? ($options['reason'] ?? '')),
                'notify_url' => (string)($options['notify_url'] ?? (
                    rtrim((string)systemConfig('site_url'), '/') . '/api/pay/refund/partner'
                )),
                'refund_account' => (string)($options['refund_account'] ?? ''),
            ]);
            $account = $this->resolvePaymentAccessEnd($channel) === 'mini' ? 'routine' : 'default';
            $service = new QiniiPaymentService($account);
            $config = $service->raw()->partner()->refund($refund);
            return compact('config');
        }

        $refund = PartnerRefundDto::fromArray([
            'sub_mchid' => (string)($options['sub_mchid'] ?? ''),
            'out_trade_no' => (string)($options['order_sn'] ?? $outTradeNo),
            'transaction_id' => (string)($options['transaction_id'] ?? ''),
            'out_refund_no' => (string)($options['refund_order_sn'] ?? ($options['refund_id'] ?? $outTradeNo)),
            'total_fee' => (int)bcmul((string)($options['pay_price'] ?? 0), '100', 0),
            'refund_fee' => (int)bcmul((string)($options['refund_price'] ?? 0), '100', 0),
            'reason' => (string)($options['desc'] ?? ($options['reason'] ?? '')),
            'notify_url' => (string)($options['notify_url'] ?? (
                rtrim((string)systemConfig('site_url'), '/') . '/api/pay/refund/partner'
            )),
            'refund_account' => (string)($options['refund_account'] ?? ''),
        ]);
        $service = new QiniiPaymentService($account);
        $config = $service->raw()->partner()->ecommerceRefund($refund);
        return compact('config');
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
        $client = $service->profitSharing()->partner();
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
                    ]),
                    $dto->sub_mchid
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
        $config = $service->profitSharing()->partner()->finish($dto);
        return $config;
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
        if (($options['ecommerce'] ?? false) === true) {
            return $service->raw()->partner()->queryEcommerceRefund($outRefundNo, $subMchid);
        }
        return $service->raw()->partner()->queryRefund($outRefundNo, $subMchid);
    }

    public function receiversAdd($subMchid)
    {
        $service = new QiniiPaymentService('default');
        return $service->profitSharing()->partner()->addReceiver(
            ReceiverDto::fromArray([
                'type' => 'MERCHANT_ID',
                'account' => (string)systemConfig('wechat_service_merid'),
                'name' => (string)systemConfig('wechat_service_name'),
                'relation_type' => 'SERVICE_PROVIDER',
            ]),
            (string)$subMchid
        );
    }

    public function getRate($subMchid): array
    {
        $service = new QiniiPaymentService('default');
        $config = $service->profitSharing()->partner()->queryMaxRatio((string)$subMchid);
        $maxRatio = $config['max_ratio'] ?? ($config['config']['max_ratio'] ?? 0);
        return ['config' => ['max_ratio' => (float)$maxRatio]];
    }



}
