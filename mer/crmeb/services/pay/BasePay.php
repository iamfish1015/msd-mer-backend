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

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016~2023 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------
namespace crmeb\services\pay;

use crmeb\basic\BaseStorage;
use think\exception\ValidateException;
use think\facade\Cache;


/**
 * Class BasePay
 * @package crmeb\services\pay
 */
abstract class BasePay extends BaseStorage
{


    /**
     * @var string
     */
    protected $payType;

    protected function initialize($config){}

        /**
     * 设置支付类型
     * @param string $type
     * @return $this
     */
    public function setPayType(string $type)
    {
        $this->payType = $type;
        return $this;
    }

    /**
     * 将业务支付方式转换为微信支付配置端。
     *
     * 兼容历史退款调用传入的数字 pay_type，其中 2 表示小程序。
     */
    protected function resolvePaymentAccessEnd($channel): string
    {
        $channel = (string)$channel;
        if (in_array($channel, ['2', 'routine', 'mini'], true)) {
            return 'mini';
        }
        if (in_array($channel, ['weixinApp', 'app'], true)) {
            return 'app';
        }
        return 'web';
    }

    /**
     * 构造微信 H5 支付场景信息，兼容 API v2/v3 的字段别名。
     *
     * 服务商 v3 和合单 v3 不会像普通支付一样自动从配置补齐 H5 场景，
     * 因此在业务层统一补充站点地址、应用名称和客户端 IP。
     */
    protected function h5SceneInfo(array $order = []): array
    {
        $sceneInfo = (array)($order['scene_info'] ?? []);
        $h5Info = (array)($sceneInfo['h5_info'] ?? []);
        $siteUrl = rtrim((string)(systemConfig('site_url') ?: request()->domain()), '/');
        $siteName = (string)($order['body'] ?? '商城');

        $sceneInfo['payer_client_ip'] = (string)($order['payer_client_ip'] ?? request()->ip());
        $sceneInfo['h5_info'] = array_replace([
            'type' => (string)($order['h5_type'] ?? 'Wap'),
            'app_url' => $siteUrl,
            'app_name' => $siteName,
        ], $h5Info);

        return $sceneInfo;
    }

    /** 统一处理微信付款码成功和用户支付中的状态。 */
    protected function normalizeMicropayResult(array $config, string $orderSn, string $payType): array
    {
        $success = ($config['trade_state'] ?? '') === 'SUCCESS'
            || (($config['return_code'] ?? '') === 'SUCCESS'
                && ($config['result_code'] ?? '') === 'SUCCESS');
        if ($success) {
            $config['paid'] = 1;
            $config['transaction_id'] = $config['transaction_id'] ?? '';
            return $config;
        }

        $errorCode = strtoupper((string)($config['err_code'] ?? ($config['payInfo']['err_code'] ?? '')));
        if ($errorCode === 'USERPAYING') {
            Cache::store('redis')->handler()->hSet('bar_code_pay', $orderSn, $payType);
            throw new ValidateException($config['message'] ?? '用户支付中');
        }

        return $config;
    }

}
