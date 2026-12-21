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


namespace crmeb\jobs;


use app\common\repositories\user\UserRepository;
use app\common\repositories\wechat\WechatUserRepository;
use crmeb\interfaces\JobInterface;
use crmeb\services\QiniiOfficialAccountService;
use think\queue\Job;

class SendNewsJob implements JobInterface
{

    /**
     * 向指定用户的公众号 openid 发送客服图文消息
     * @param Job $job 当前队列任务
     * @param array $data 用户ID和图文数据
     * @return void
     */
    public function fire($job, $data)
    {
        $wechatUserRepository = app()->make(WechatUserRepository::class);
        $userRepository =  app()->make(UserRepository::class);
        [$id, $news] = $data;
        if(!$id || !$userInfo = $userRepository->get($id)){
            return  $job->delete();
        }
        if (!($openId = $wechatUserRepository->idByOpenId((int)$userInfo['wechat_user_id']))) {
            return  $job->delete();
        }
        try {
            $articles = isset($news[0]) && is_array($news[0]) ? $news : [$news];
            $service = app()->make(QiniiOfficialAccountService::class);
            $send = fn () => $service->raw()
                ->customerService()
                ->sendNews($openId, $articles);
            try {
                $send();
            } catch (\Throwable $e) {
                $message = $e->getMessage();
                $isTokenError = (int)$e->getCode() === 40001
                    || strpos($message, 'invalid credential') !== false
                    || strpos($message, 'access_token is invalid') !== false;
                if (!$isTokenError) {
                    throw $e;
                }
                $service->raw()->application()->getAccessToken()->refresh();
                $send();
            }
        } catch (\Exception $e) {
            $job->failed($e);
        }
        $job->delete();
    }

    /**
     * 处理队列任务最终失败回调
     * @param mixed $data 失败任务数据
     * @return void
     */
    public function failed($data)
    {
        // TODO: Implement failed() method.
    }
}
