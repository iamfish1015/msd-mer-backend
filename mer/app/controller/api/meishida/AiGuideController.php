<?php
// +----------------------------------------------------------------------
// | 每食达 · 智能引导「问 AI」接口控制器（POST /api/meishida/ai/guide）
// | 路由文件：route/api/meishidaAiGuide.php（独立文件，不改共享路由）
// | 鉴权：UserTokenMiddleware(..., false) —— 登录用户按 uid、游客按 IP 哈希（审计只记 guest，不落 IP）；
// |       仅返回引导解释/动作/教程，不读业务数据；限流由 AiGuideService/AiGateway 执行（10/分、50/日）。
// | 成功：app('json')->success($data) → {status:200, data:{explain,actions,tutorial,degraded,cached,degraded_reason,trace_id}}
// | 非法入参：ValidateException → 400（guide-mini 自动静态降级）；敏感问题直接拒绝，不调模型、不写审计。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\AiGuideService;
use crmeb\basic\BaseController;

class AiGuideController extends BaseController
{
    public function ask()
    {
        // 白名单入参：只读取 page/step/question/role；其余字段一律忽略（不接收业务数据/状态/联系方式）
        $raw = [
            'page' => $this->request->param('page', ''),
            'step' => $this->request->param('step', 0),
            'question' => $this->request->param('question', ''),
            'role' => $this->request->param('role', ''),
        ];

        // 允许游客：登录用户按 uid 限流/审计；游客按 IP 哈希限流（hash 仅进 Redis，审计 subject=guest）
        $isLogin = $this->request->hasMacro('isLogin') && $this->request->isLogin();
        $uid = $isLogin ? (int)$this->request->uid() : 0;
        $ip = (string)$this->request->ip();
        if ($isLogin && $uid > 0) {
            $ctx = [
                'uid' => $uid,
                'subject_type' => 'user',
                'subject_id' => (string)$uid,
                'principal_key' => 'user:' . $uid,
            ];
        } else {
            $ctx = [
                'uid' => 0,
                'subject_type' => 'guest',
                'subject_id' => 'guest',
                'principal_key' => 'guest:' . substr(md5($ip !== '' ? $ip : '0.0.0.0'), 0, 16),
            ];
        }

        try {
            /** @var AiGuideService $service */
            $service = app()->make(AiGuideService::class);
            $data = $service->ask($raw, $ctx);
            return app('json')->success($data);
        } catch (\InvalidArgumentException $e) {
            // 非法 page/step / 超长 / PII 问题：显式 HTTP 400 + body.status=400（同时兼容按 HTTP 状态或 body.status 判断的前端）；
            // 不进入 gateway、不调模型、不写审计；guide-mini 收到后自动走静态剧本。
            return app('json')->code(400)->fail($e->getMessage());
        }
    }
}
