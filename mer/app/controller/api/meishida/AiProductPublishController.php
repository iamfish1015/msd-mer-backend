<?php
// +----------------------------------------------------------------------
// | 每食达 · 发布商品 AI（W3，1.0.267；1.0.273 文案扩展）· 商户端控制器
// | 路由：/api/meishida/ai/product-copy | product-category | product-spec | product-compliance
// |       /api/meishida/ai/product-config（GET）
// | 1.0.273：product-copy 同路由按 task 分发（不新增路由）：
// |   task 省略/copy = 旧 3 标题/3 组卖点/1 简介（1.0.272 客户端兼容，响应结构不变）；
// |   task=fields（别名 generate5）= 5 框建议；task=optimize（别名 optimize_field）= 单框优化。
// | 鉴权：UserTokenMiddleware（X-Token）+ 服务层商户 staff 绑定校验；开关/灰度拒绝返回业务 403（envelope status）。
// | 红线：只返回候选/建议；不保存、不提交、不写商品表；图片/证件/联系方式不进模型。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\AiProductPublishService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class AiProductPublishController extends BaseController
{
    /** @var AiProductPublishService */
    protected $service;

    public function __construct(App $app, AiProductPublishService $service)
    {
        parent::__construct($app);
        $this->service = $service;
    }

    /** GET /api/meishida/ai/product-config（前端据此隐藏入口） */
    public function config()
    {
        return app('json')->success($this->service->config((int)$this->request->uid()));
    }

    /** POST /api/meishida/ai/product-copy（task：''/copy | fields | optimize；旧客户端不传 task = 旧行为） */
    public function copy()
    {
        $taskRaw = $this->request->param('task', '');
        $task = is_scalar($taskRaw) ? strtolower(trim((string)$taskRaw)) : '';
        $task = str_replace(['-', ' '], '_', $task);
        if (in_array($task, ['fields', 'generate5', 'generate_5', 'copy_fields', 'fields5'], true)) {
            return $this->handle('productCopyFields', 'fields');
        }
        if (in_array($task, ['optimize', 'optimize_field', 'optimize_fields', 'optimize_fields_v2'], true)) {
            return $this->handle('productCopyOptimize', 'optimize');
        }
        if ($task === '' || $task === 'copy' || $task === 'legacy') {
            return $this->handle('productCopy', 'copy');
        }
        $shown = is_scalar($taskRaw) ? mb_substr(trim((string)$taskRaw), 0, 24) : '';
        return app('json')->fail('不支持的任务类型' . ($shown !== '' ? '：' . $shown : '') . '（task 仅支持 copy / fields / optimize）');
    }

    /** POST /api/meishida/ai/product-category */
    public function category()
    {
        return $this->handle('productCategory', 'category');
    }

    /** POST /api/meishida/ai/product-spec */
    public function spec()
    {
        return $this->handle('productSpec', 'spec');
    }

    /** POST /api/meishida/ai/product-compliance */
    public function compliance()
    {
        return $this->handle('productCompliance', 'compliance');
    }

    private function handle(string $method, string $task)
    {
        $uid = (int)$this->request->uid();
        $raw = $this->request->param();
        if (!is_array($raw)) $raw = [];
        try {
            $res = $this->service->{$method}($uid, $raw);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_ai_prod] ' . $task . ' 异常：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return app('json')->fail('AI 服务暂不可用，请稍后重试或手动填写');
        }
        if (isset($res['__deny'])) {
            $reason = (string)$res['__deny'];
            $msg = '无权使用 AI 功能';
            if ($reason === 'switch_off') $msg = 'AI 功能暂未开启';
            elseif ($reason === 'not_in_rollout') $msg = 'AI 功能灰度中，暂未对你开放';
            elseif ($reason === 'not_merchant_staff') $msg = '仅商户账号可用';
            return app('json')->make(403, $msg, ['enabled' => false, 'reason' => $reason]);
        }
        return app('json')->success($res);
    }
}
