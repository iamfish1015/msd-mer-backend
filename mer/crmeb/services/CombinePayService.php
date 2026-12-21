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
use app\common\repositories\wechat\WechatUserRepository;
use crmeb\services\pay\PayServices;
use crmeb\services\pay\dto\PayOrderDto;
use think\exception\ValidateException;

/**
 * @deprecated 合单支付统一通过 crmeb\services\pay\PayServices 调用。
 * 保留该类仅用于兼容历史扩展入口。
 */
class CombinePayService
{
    protected $type;
    protected $options;

    public function __construct(string $type, array $options)
    {
        $this->type = $type;
        /*
         [
          "order_sn" => "wxo1761896768762954381"
          "sub_orders" => array:1 [
            0 => array:3 [
              "pay_price" => "119.90"
              "order_sn" => "wxo1761896768762954381"
              "sub_mchid" => ""
            ]
          ]
          "attach" => "order"
          "body" => "订单支付"
        ]
         */
        $this->options = $options;
    }

    public function pay(User $user)
    {
        $method = 'payCombine' . ucfirst($this->type);
        if (!method_exists($this, $method)) {
            throw new ValidateException('不支持该支付方式');
        }
        return $this->{$method}($user);
    }

    public function payCombineWeixin(User $user)
    {
        $wechatUserRepository = app()->make(WechatUserRepository::class);
        $openId = $wechatUserRepository->idByOpenId($user['wechat_user_id']);
        if (!$openId) {
            throw new ValidateException('请关联微信公众号!');
        }
        return $this->payWithOpenid($openId, 'weixin');
    }

    public function payCombineWeixinQr(User $user)
    {
        return $this->payWithOpenid('', 'weixinQr');
    }

    public function payCombineRoutine(User $user)
    {
        $wechatUserRepository = app()->make(WechatUserRepository::class);
        $openId = $wechatUserRepository->idByRoutineId($user['wechat_user_id']);
        if (!$openId) {
            throw new ValidateException('请关联微信小程序!');
        }
        return $this->payWithOpenid($openId, 'routine');
    }

    public function payCombineH5(User $user)
    {
        return $this->payWithOpenid('', 'h5');
    }

    public function payCombineWeixinApp(User $user)
    {
        return $this->payWithOpenid('', 'weixinApp');
    }

    public function payWeixinBarCode()
    {
        throw new ValidateException('平台收付通合单不支持付款码支付');
    }

    protected function payWithOpenid(string $openid, string $type): array
    {
        $dto = new PayOrderDto('combine', $type);
        $dto->orderSn = (string)($this->options['order_sn'] ?? '');
        $dto->payPrice = isset($this->options['pay_price']) ? (string)$this->options['pay_price'] : '';
        $dto->body = (string)($this->options['body'] ?? '订单支付');
        $dto->attach = (string)($this->options['attach'] ?? 'order');
        $dto->openid = $openid;
        $dto->subOrders = (array)($this->options['sub_orders'] ?? []);
        return app()->make(PayServices::class)->pay($dto);
    }
}
