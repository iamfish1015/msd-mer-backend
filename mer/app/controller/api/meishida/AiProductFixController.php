<?php
// +----------------------------------------------------------------------
// | 每食达 · 商品驳回修正助手（W4）· 小程序 API 控制器
// | 路由（route/api/meishidaAiFix.php，自动加载；不改共享 route/api/meishida.php）：
// |   GET  /api/meishida/ai/product-fix-config   入口开关（不调模型/不写日志）
// |   POST /api/meishida/ai/product-fix          单商品修正建议（规则优先 + 模型润色；可降级）
// |   POST /api/meishida/ai/product-fix-summary  同因聚类摘要（规则；不调模型/不写日志）
// |   POST /api/meishida/ai/product-fix-feedback 采纳/复制回填（只写 AI 日志）
// | 鉴权：UserTokenMiddleware（X-Token）；商户由 uid -> eb_meishida_merchant_staff 解析。
// | 开关关闭：product-fix / summary / feedback 返回 HTTP 403（不调模型、不写日志）；config 返回 200 enabled=false。
// | 只读商品表 + 只写 eb_meishida_ai_product_log；不自动改商品、不自动提交审核。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\AiProductFixPolicy;
use app\common\services\meishida\AiProductFixService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class AiProductFixController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 入口开关 + 文案（不调模型、不写日志；开关=0 时 enabled=false 供前端隐藏入口） */
    public function config()
    {
        $svc = app()->make(AiProductFixService::class);
        return app('json')->success('ok', $svc->config());
    }

    /** 单商品驳回修正建议 */
    public function productFix()
    {
        $productId = (int)$this->request->param('product_id', 0);
        if ($productId <= 0) {
            return app('json')->code(400)->fail(AiProductFixPolicy::MSG_NO_PRODUCT_ID, ['error' => 'bad_product_id']);
        }
        $svc = app()->make(AiProductFixService::class);
        if (!$svc->enabled()) return $this->switchOff();
        try {
            $data = $svc->fix((int)$this->request->uid(), $productId);
        } catch (ValidateException $e) {
            return $this->failByMessage($e->getMessage());
        } catch (\Throwable $e) {
            Log::warning('ai product fix api error #' . $productId . ': ' . $e->getMessage());
            return app('json')->code(500)->fail('AI 驳回修正助手处理异常，请稍后重试或直接点「修改并重提」手动修改', ['error' => 'internal_error']);
        }
        return app('json')->success('ok', $data);
    }

    /** 同因批量摘要（规则聚类；不调模型、不写日志） */
    public function summary()
    {
        $raw = $this->request->param('product_ids', []);
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                $raw = [];
            } else {
                $decoded = json_decode($raw, true);
                $raw = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $raw)), function ($v) {
                    return $v !== '';
                });
            }
        }
        if (!is_array($raw)) {
            return app('json')->code(400)->fail(AiProductFixPolicy::MSG_BAD_IDS, ['error' => 'bad_ids']);
        }
        $svc = app()->make(AiProductFixService::class);
        if (!$svc->enabled()) return $this->switchOff();
        try {
            $data = $svc->summary((int)$this->request->uid(), $raw);
        } catch (ValidateException $e) {
            return $this->failByMessage($e->getMessage());
        } catch (\Throwable $e) {
            Log::warning('ai product fix summary api error: ' . $e->getMessage());
            return app('json')->code(500)->fail('同因摘要处理异常，请稍后重试', ['error' => 'internal_error']);
        }
        return app('json')->success('ok', $data);
    }

    /** 采纳/复制回填（edit=点去修改=采纳；copy=复制修改要点；只写 AI 日志） */
    public function feedback()
    {
        $productId = (int)$this->request->param('product_id', 0);
        $logId = trim((string)$this->request->param('log_id', ''));
        $event = strtolower(trim((string)$this->request->param('event', '')));
        if ($productId <= 0 || $logId === '' || !in_array($event, ['edit', 'copy'], true)) {
            return app('json')->code(400)->fail(AiProductFixPolicy::MSG_BAD_FEEDBACK, ['error' => 'bad_feedback']);
        }
        $svc = app()->make(AiProductFixService::class);
        if (!$svc->enabled()) return $this->switchOff();
        try {
            $res = $svc->feedback((int)$this->request->uid(), $productId, $logId, $event);
        } catch (ValidateException $e) {
            return $this->failByMessage($e->getMessage());
        } catch (\Throwable $e) {
            Log::warning('ai product fix feedback api error #' . $productId . ': ' . $e->getMessage());
            return app('json')->code(500)->fail('反馈记录失败（不影响修改）', ['error' => 'internal_error']);
        }
        return app('json')->success('ok', $res);
    }

    private function switchOff()
    {
        return app('json')->code(403)->fail(AiProductFixPolicy::MSG_SWITCH_OFF, [
            'enabled' => false,
            'degraded' => true,
            'fallback_reason' => 'switch_off',
            'error' => 'switch_off',
        ]);
    }

    private function failByMessage(string $msg)
    {
        $info = AiProductFixPolicy::errorForMessage($msg);
        return app('json')->code((int)$info['http'])->fail($msg, ['error' => (string)$info['error']]);
    }
}
