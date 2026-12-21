<?php
// +----------------------------------------------------------------------
// | 每食达 · 商品一键包装露出信息（P0 · 1.0.267）· 商户端控制器
// | 路由（route/api/meishidaAiProductPack.php，自动加载；不改共享 route/api/meishida.php）：
// |   GET  /api/meishida/ai/product-pack-config    开关/限额/预算（不调模型、不写日志）
// |   POST /api/meishida/ai/product-pack-plan      追问规划（≤5 问；默认纯规则秒回）
// |   POST /api/meishida/ai/product-pack-generate  露出信息包 8 块（规则+模型；可降级/换一换）
// | 鉴权：UserTokenMiddleware（X-Token）；商户由 uid → eb_meishida_merchant_staff 解析（仅商户账号可用）。
// | 开关关闭：plan/generate 返回 HTTP 403（body.status=403、data.error='switch_off'），不调模型、不写日志；config 返回 200 enabled=false。
// | 只返回候选/建议：不写商品/审核/业务表、不自动保存/提交；只写 eb_meishida_ai_product_pack_log。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\AiProductPackRules;
use app\common\services\meishida\AiProductPackService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class AiProductPackController extends BaseController
{
    /** @var AiProductPackService */
    protected $service;

    public function __construct(App $app, AiProductPackService $service)
    {
        parent::__construct($app);
        $this->service = $service;
    }

    /** GET /api/meishida/ai/product-pack-config（前端据此隐藏入口/展示限额；不调模型、不写日志） */
    public function config()
    {
        return app('json')->success('ok', $this->service->config((int)$this->request->uid()));
    }

    /** POST /api/meishida/ai/product-pack-plan */
    public function plan()
    {
        return $this->handle('plan');
    }

    /** POST /api/meishida/ai/product-pack-generate */
    public function generate()
    {
        return $this->handle('generate');
    }

    private function handle(string $task)
    {
        $uid = (int)$this->request->uid();
        $raw = $this->request->param();
        if (!is_array($raw)) $raw = [];
        // 开关优先：关闭时 403，早于参数校验/商户解析（不调模型、不写日志）
        if (!$this->service->enabled()) {
            return $this->deny('switch_off');
        }
        try {
            $res = $task === 'plan'
                ? $this->service->plan($uid, $raw)
                : $this->service->generate($uid, $raw);
        } catch (ValidateException $e) {
            $msg = $e->getMessage();
            $info = AiProductPackRules::errorForMessage($msg);
            return $this->fail((int)$info['http'], $msg, ['error' => (string)$info['error']]);
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_ai_pack] ' . $task . ' api error: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return $this->fail(500, AiProductPackRules::MSG_INTERNAL, ['error' => 'internal_error']);
        }
        if (isset($res['__deny'])) {
            return $this->deny((string)$res['__deny']);
        }
        return app('json')->success('ok', $res);
    }

    /** 错误信封：HTTP 状态码与 body.status 保持一致（W3 判 r.statusCode===403 || body.status===403 均可） */
    private function fail(int $http, string $message, array $data)
    {
        return app('json')->code($http)->make($http, $message, $data);
    }

    private function deny(string $reason)
    {
        if ($reason === 'switch_off') {
            return $this->fail(403, AiProductPackRules::MSG_SWITCH_OFF, [
                'error' => 'switch_off',
                'enabled' => false,
                'fallback_reason' => 'switch_off',
            ]);
        }
        return $this->fail(403, AiProductPackRules::MSG_NO_PERMISSION, [
            'error' => 'no_permission',
            'enabled' => false,
        ]);
    }
}
