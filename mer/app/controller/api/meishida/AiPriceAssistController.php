<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 填价助手（1.0.268）· 商户端控制器
// | 路由（route/api/meishidaAiPriceAssist.php，自动加载；不改共享 route/api/meishida.php）：
// |   GET  /api/meishida/ai/price-assist/config      开关/限额/预算/口径（不查参考、不调模型、不写日志）
// |        （别名 GET /api/meishida/ai/price-assist-config）
// |   POST /api/meishida/ai/price-assist             站内同品类参考区间 + AI/模板说明
// | 鉴权：UserTokenMiddleware（X-Token；未登录=既有「请登录」status 400/HTTP 200）；商户 staff 校验在服务层。
// | 边界：只返回参考区间与说明；不重算/不改建议价、不写商品/档位/审核/业务表；只写 AI 日志表（摘要）。
// | 错误口径：
// |   - 开关关闭：HTTP 200，body.status=200，data.enabled=false（不查参考/不调模型/不写日志）；
// |   - 已登录非商户 staff：HTTP 403，body.status=403，data.enabled=false + reason=not_merchant_staff；
// |   - 参数非法：HTTP 400，body.status=400；
// |   - AI/参考内部失败：不报错，仍 HTTP 200 + data.ai.source=template 规则文案（reference.available=false 可降级）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\AiPriceAssistService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class AiPriceAssistController extends BaseController
{
    /** @var AiPriceAssistService */
    protected $service;

    public function __construct(App $app, AiPriceAssistService $service)
    {
        parent::__construct($app);
        $this->service = $service;
    }

    /** GET /api/meishida/ai/price-assist/config（前端据此显示入口/限额；不查参考、不调模型、不写日志） */
    public function config()
    {
        return app('json')->success($this->service->config((int)$this->request->uid()));
    }

    /** POST /api/meishida/ai/price-assist */
    public function assist()
    {
        $uid = (int)$this->request->uid();
        $raw = $this->request->param();
        if (!is_array($raw)) $raw = [];
        try {
            $res = $this->service->assist($uid, $raw);
        } catch (ValidateException $e) {
            return app('json')->code(400)->make(400, $e->getMessage(), [
                'enabled' => true,
                'error' => 'bad_request',
            ]);
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_ai_price] assist 异常：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return app('json')->code(500)->make(500, 'AI 服务暂不可用，请稍后重试或手动填写', [
                'enabled' => true,
                'error' => 'internal_error',
            ]);
        }
        if (isset($res['__deny'])) {
            $reason = (string)$res['__deny'];
            if ($reason === 'not_merchant_staff') {
                return app('json')->code(403)->make(403, '仅商户账号可用', [
                    'enabled' => false,
                    'reason' => 'not_merchant_staff',
                ]);
            }
            return app('json')->code(403)->make(403, '无权使用 AI 功能', [
                'enabled' => false,
                'reason' => $reason,
            ]);
        }
        return app('json')->success($res);
    }
}
