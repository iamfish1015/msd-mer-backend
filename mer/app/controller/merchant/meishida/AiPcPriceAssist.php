<?php
// +----------------------------------------------------------------------
// | 每食达 · PC 商品价格设置 AI 填价助手（1.0.269）· PC 商户端控制器
// | 路由（route/merchant/meishidaAiPcPriceAssist.php，自动加载；不改共享 route/merchant/*）：
// |   GET  /mer/meishida/ai/pc-price-assist/config   开关/口径/限额/预算（不查参考、不调模型、不写日志）
// |   POST /mer/meishida/ai/pc-price-assist          站内同品类参考区间 + AI/模板说明
// | 鉴权：MerchantTokenMiddleware（X-Token=PC 商户登录 token；未登录=既有「请登录」HTTP 200/status 400）
// |       + MerchantAuthMiddleware（_auth=false：不校验菜单/权限节点；不改菜单/角色；merId 隔离）；
// |       商户身份/隔离在服务层按 merId 校验。
// | 错误口径：
// |   - 开关关闭：HTTP 200，data.enabled=false（不查参考/不调模型/不写日志）；
// |   - 非商户（merId<=0）：HTTP 403，data.enabled=false + reason=not_merchant；
// |   - 参数非法：HTTP 400，body.status=400；
// |   - AI/参考内部失败：不报错，仍 HTTP 200 + data.ai.source=template 规则文案（reference.available=false 可降级）。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\AiPcPriceAssistService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class AiPcPriceAssist extends BaseController
{
    /** @var AiPcPriceAssistService */
    protected $service;

    public function __construct(App $app, AiPcPriceAssistService $service)
    {
        parent::__construct($app);
        $this->service = $service;
    }

    /** GET /mer/meishida/ai/pc-price-assist/config */
    public function config()
    {
        $merId = (int)$this->request->merId();
        return app('json')->success($this->service->config($merId));
    }

    /** POST /mer/meishida/ai/pc-price-assist */
    public function assist()
    {
        $merId = (int)$this->request->merId();
        $adminId = (int)$this->request->merAdminId();
        $raw = $this->request->param();
        if (!is_array($raw)) $raw = [];
        try {
            $res = $this->service->assist($merId, $adminId, $raw);
        } catch (ValidateException $e) {
            return app('json')->code(400)->make(400, $e->getMessage(), [
                'enabled' => true,
                'error' => 'bad_request',
            ]);
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_ai_pc_price] assist 异常：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return app('json')->code(500)->make(500, 'AI 服务暂不可用，请稍后重试或手动填写', [
                'enabled' => true,
                'error' => 'internal_error',
            ]);
        }
        if (isset($res['__deny'])) {
            return app('json')->code(403)->make(403, '仅商户账号可用', [
                'enabled' => false,
                'reason' => (string)$res['__deny'],
            ]);
        }
        return app('json')->success($res);
    }
}
