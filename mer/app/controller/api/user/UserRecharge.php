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


namespace app\controller\api\user;


use crmeb\basic\BaseController;
use app\common\repositories\user\UserExtractRepository;
use app\common\repositories\system\groupData\GroupDataRepository;
use app\common\repositories\user\UserRechargeRepository;
use app\common\repositories\user\UserRepository;
use app\common\repositories\wechat\WechatUserRepository;
use app\common\services\pay\B2bPayService;
use think\App;
use think\facade\Log;

class UserRecharge extends BaseController
{
    protected $repository;

    public function __construct(App $app, UserRechargeRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 佣金转入余额
     * @param UserRepository $userRepository
     * @return \think\response\Json
     * @author wuhaotian
     * @email 442384644@qq.com
     * @date 2024/7/10
     */
    public function brokerage(UserExtractRepository $userExtractRepository)
    {
        // P0-2（2026-12-12）：佣金转余额与原生提现同源（都写 eb_user_extract、扣 user.brokerage_price），
        // 随 msd_withdraw_channel 一并收敛，避免绕过 eb_meishida_withdraw 审核台账的旁路。
        $userExtractRepository->assertNativeChannelOpen();
        $brokerage = (float)$this->request->param('brokerage');
        if ($brokerage <= 0)
            return app('json')->fail('请输入正确的充值金额!');
        $user = $this->request->userInfo();
        //if ($user->brokerage_price < $brokerage)
        //    return app('json')->fail('剩余可用佣金不足' . $brokerage);
        //$config = systemConfig(['recharge_switch', 'balance_func_status']);
        //if (!$config['recharge_switch'] || !$config['balance_func_status'])
        //    return app('json')->fail('余额充值功能已关闭');
        //$userRepository->switchBrokerage($user, $brokerage);
        $data = [
            'extract_type' => $userExtractRepository::EXTRACT_TYPE_YUE,
            'extract_price'=> $brokerage,
        ];
        $userExtractRepository->create($user,$data);
        return app('json')->success('转换成功');
    }

    /**
     * 用户充值
     * @param GroupDataRepository $groupDataRepository
     * @return \think\response\Json
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     * @author wuhaotian
     * @email 442384644@qq.com
     * @date 2024/7/10
     */
    public function recharge(GroupDataRepository $groupDataRepository)
    {
        [$type, $price, $rechargeId, $return_url] = $this->request->params(['type', 'price', 'recharge_id', 'return_url'], true);
        if (!in_array($type, ['weixin', 'routine', 'h5', 'alipay', 'alipayQr', 'weixinQr']))
            return app('json')->fail('请选择正确的支付方式!');
        // 2026-12-29：B2b 启用期间关闭小程序在线充值（旧 v3 JSAPI 会被微信 banned；B2b 充值入账/退款链路未打通）
        // 仅拦小程序来源的 weixin/routine；H5/APP/支付宝不受影响
        $isMpClient = ($type === 'routine')
            || $this->request->header('Form-type') === 'routine'
            || $this->request->header('X-Source') === '9ed24b559c4b4c3c'
            || stripos((string)$this->request->header('referer'), 'servicewechat.com') !== false
            || stripos((string)$this->request->header('user-agent'), 'miniProgram') !== false;
        if ($isMpClient && in_array($type, ['weixin', 'routine'], true)) {
            try {
                /** @var B2bPayService $b2bChk */
                $b2bChk = app()->make(B2bPayService::class);
                if ($b2bChk->isEnabled()) {
                    return app('json')->fail('余额充值暂未开放在线支付，请联系平台客服');
                }
            } catch (\Throwable $e) {
                Log::warning('[预存] 原生充值通道探测失败: ' . $e->getMessage());
                return app('json')->fail('余额充值暂不可用，请稍后重试或联系客服');
            }
        }
        if($price > 1000000){
            return app('json')->fail('充值金额超出最大限制');
        }
        $app = $this->request->isApp();
        $user = $this->request->userInfo();
        $wechatUserId = $user['wechat_user_id'];
        if (!$wechatUserId && in_array($type, [$this->repository::TYPE_ROUTINE, $this->repository::TYPE_WECHAT]) && !$app)
            return app('json')->fail('请关联微信' . ($type == 'weixin' ? '公众号' : '小程序') . '!');
        $config = systemConfig(['store_user_min_recharge', 'recharge_switch', 'balance_func_status']);
        if (!$config['recharge_switch'] || !$config['balance_func_status'])
            return app('json')->fail('余额充值功能已关闭');
        if ($rechargeId) {
            if (!intval($rechargeId))
                return app('json')->fail('请选择充值金额!');
            $rule = $groupDataRepository->merGet(intval($rechargeId), 0);
            if (!$rule || !isset($rule['price']) || !isset($rule['give']))
                return app('json')->fail('您选择的充值方式已下架!');
            $give = floatval($rule['give']);
            $price = floatval($rule['price']);
            if ($price <= 0)
                return app('json')->fail('请选择正确的充值金额!');
        } else {
            $price = floatval($price);
            if ($price <= 0)
                return app('json')->fail('请输入正确的充值金额!');
            if ($price < $config['store_user_min_recharge'])
                return app('json')->fail('最低充值' . floatval($config['store_user_min_recharge']));
            $give = 0;
        }
        $recharge = $this->repository->create($this->request->uid(), $price, $give, $type);
        return app('json')->success($this->repository->pay($type, $user, $recharge, $return_url, $app));
    }
}
