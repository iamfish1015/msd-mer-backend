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


namespace crmeb\services;

use app\common\model\user\User;
use crmeb\services\pay\PayServices;
use crmeb\services\pay\dto\PayOrderDto;

/**
 * @deprecated 支付统一使用 crmeb\services\pay\PayServices。
 *
 * 保留该类仅用于兼容外部扩展，内部不再维护独立的微信/支付宝实现。
 */
class PayService
{
    protected $type;
    protected $options;
    protected $affect;

    public function __construct(string $type, array $options, string $affect = 'order')
    {
        $this->type = $type;
        $this->affect = $affect;
        $this->options = $options;
    }

    public function pay(?User $user)
    {
        $method = 'pay' . ucfirst($this->type);
        if (method_exists($this, $method)) {
            return $this->{$method}($user);
        }
        return $this->delegate($user);
    }

    public function payWeixin(?User $user)
    {
        return $this->delegate($user);
    }

    public function payWeixinQr(?User $user)
    {
        $result = $this->delegate($user);
        $config = $result['config'] ?? $result;
        return [
            'config' => $config['code_url'] ?? $config,
            'time_expire' => time() + (15 * 60),
        ];
    }

    public function payRoutine(?User $user)
    {
        return $this->delegate($user);
    }

    public function payH5(?User $user)
    {
        return $this->delegate($user);
    }

    public function payWeixinApp(?User $user)
    {
        return $this->delegate($user);
    }

    public function payAlipay(?User $user)
    {
        return $this->delegate($user);
    }

    public function payAlipayQr(? User $user)
    {
        return $this->delegate($user);
    }

    public function payAlipayApp(?User $user)
    {
        return $this->delegate($user);
    }

    public function payAlipayBarCode(?User $user = null)
    {
        return $this->delegate(null);
    }

    public function payWeixinBarCode(?User $user = null)
    {
        $result = $this->delegate(null);
        return $result['config'] ?? $result;
    }

    protected function delegate(?User $user): array
    {
        $params = $this->options;
        $params['body'] = (string)($params['body'] ?? '订单支付');
        $params['attach'] = (string)($params['attach'] ?? $this->affect);
        $driver = str_starts_with($this->type, 'alipay') ? 'alipay' : 'weixin';
        $dto = PayOrderDto::fromArray(
            $driver,
            $this->type,
            $params,
            $user ? (int)($user['wechat_user_id'] ?? 0) : 0
        );
        return app()->make(PayServices::class)->pay($dto);
    }
}
