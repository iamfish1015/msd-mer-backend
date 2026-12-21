<?php
// +----------------------------------------------------------------------
// | 每食达 · 入驻 AI 陪跑 + 补件助手（小程序用户端接口）
// | 路由：route/api/meishidaAiJoin.php（/api/meishida/ai/*，UserTokenMiddleware 登录）
// | 开关：msd_ai_join_guide_enabled（默认 0）；关 → join-guide/join-fix/join-material-check/join-feedback 一律 403，
// |       不调模型、不写日志；join-meta 始终 200（供前端隐藏入口）。
// | 边界：只读业务表（beta_apply / msd_cate_def），只写 eb_meishida_ai_join_log；不自动提交/发送。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\AiJoinService;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class AiJoinController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    private function svc(): AiJoinService
    {
        return app()->make(AiJoinService::class);
    }

    private function uid(): int
    {
        try {
            return (int)$this->request->uid();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function switchOff()
    {
        return app('json')->code(403)->fail('入驻 AI 助手未启用', [
            'enabled' => false,
            'degraded' => true,
            'fallback_reason' => 'switch_off',
        ]);
    }

    /** 入口元信息（登录用户；开关关也 200；不调模型、不写日志） */
    public function meta()
    {
        $uid = $this->uid();
        if ($uid <= 0) return app('json')->code(401)->fail('请先登录');
        try {
            return app('json')->success('ok', $this->svc()->meta());
        } catch (\Throwable $e) {
            Log::warning('ai join meta fail: ' . $e->getMessage());
            return app('json')->success('ok', [
                'enabled' => false,
                'degraded_available' => true,
                'disclaimer' => '',
                'prompt_versions' => [],
                'rule_version' => '',
                'template_version' => '',
                'daily_cap' => 0,
                'switch_key' => 'msd_ai_join_guide_enabled',
            ]);
        }
    }

    /**
     * 入驻陪跑/缺项/资质清单：POST /api/meishida/ai/join-guide
     * 入参：{step:1|2|3, input:{category_hint?, store_name?, service_times?, notes?}}
     * 开关关 → 403；参数错 → 400；开关开但无 key/超时/坏 JSON/限流 → 200 + degraded=true + 规则/模板。
     */
    public function guide()
    {
        $uid = $this->uid();
        if ($uid <= 0) return app('json')->code(401)->fail('请先登录');
        $step = (int)$this->request->param('step', 1);
        if (!in_array($step, [1, 2, 3], true)) {
            return app('json')->code(400)->fail('参数错误：step 仅支持 1/2/3', ['reason' => 'bad_step']);
        }
        $input = $this->request->param('input', []);
        if (is_string($input)) {
            $decoded = json_decode($input, true);
            $input = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($input)) $input = [];
        try {
            $svc = $this->svc();
            if (!$svc->enabled()) return $this->switchOff();
            $res = $svc->guide($uid, ['step' => $step, 'input' => $input]);
        } catch (\Throwable $e) {
            Log::error('ai join guide fail uid=' . $uid . ': ' . $e->getMessage());
            return app('json')->code(500)->fail('AI 助手处理异常，请稍后重试或直接手填', ['enabled' => true, 'degraded' => true, 'fallback_reason' => 'internal_error']);
        }
        if (!empty($res['_error'])) {
            return app('json')->code((int)($res['http'] ?? 400))->fail((string)($res['message'] ?? '请求失败'), $res['data'] ?? []);
        }
        return app('json')->success('ok', $res);
    }

    /**
     * 补件/驳回助手：POST /api/meishida/ai/join-fix（登录用户，读取本人最近一条申请）
     * 无申请 → 404；非 status 3/4 → 409；开关关 → 403；不自动提交、不写申请表。
     */
    public function fix()
    {
        $uid = $this->uid();
        if ($uid <= 0) return app('json')->code(401)->fail('请先登录');
        try {
            $svc = $this->svc();
            if (!$svc->enabled()) return $this->switchOff();
            $res = $svc->fix($uid);
        } catch (\Throwable $e) {
            Log::error('ai join fix fail uid=' . $uid . ': ' . $e->getMessage());
            return app('json')->code(500)->fail('AI 补件助手处理异常，请稍后重试或直接手填', ['enabled' => true, 'degraded' => true, 'fallback_reason' => 'internal_error']);
        }
        if (!empty($res['_error'])) {
            return app('json')->code((int)($res['http'] ?? 400))->fail((string)($res['message'] ?? '请求失败'), $res['data'] ?? []);
        }
        return app('json')->success('ok', $res);
    }

    /**
     * 可选：图片本地规则检查：POST /api/meishida/ai/join-material-check
     * 仅接收 images_meta（槽位/宽高/字节数/MIME）；绝不接收图片 URL/文件/base64；不调模型、不写业务表。
     */
    public function materialCheck()
    {
        $uid = $this->uid();
        if ($uid <= 0) return app('json')->code(401)->fail('请先登录');
        $meta = $this->request->param('images_meta', null);
        if (is_string($meta)) {
            $decoded = json_decode($meta, true);
            $meta = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($meta)) {
            return app('json')->code(400)->fail('参数错误：images_meta 需为数组（仅槽位/宽高/字节数）', ['reason' => 'bad_params']);
        }
        try {
            $svc = $this->svc();
            if (!$svc->enabled()) return $this->switchOff();
            $res = $svc->materialCheck($uid, ['images_meta' => $meta]);
        } catch (\Throwable $e) {
            Log::error('ai join material-check fail uid=' . $uid . ': ' . $e->getMessage());
            return app('json')->code(500)->fail('图片检查处理异常，请直接手填', ['enabled' => true, 'degraded' => true, 'fallback_reason' => 'internal_error']);
        }
        if (!empty($res['_error'])) {
            return app('json')->code((int)($res['http'] ?? 400))->fail((string)($res['message'] ?? '请求失败'), $res['data'] ?? []);
        }
        return app('json')->success('ok', $res);
    }

    /**
     * 采纳/复制回传：POST /api/meishida/ai/join-feedback
     * 入参：{log_id, event:'adopt'|'copy', kind?:'category'|'store_name'|'service_time'|'script'|'checklist', step?}
     * 只回填 AI 日志；不写业务表、不提交、不发送。
     */
    public function feedback()
    {
        $uid = $this->uid();
        if ($uid <= 0) return app('json')->code(401)->fail('请先登录');
        $params = [
            'log_id' => (string)$this->request->param('log_id', ''),
            'event' => (string)$this->request->param('event', ''),
            'kind' => (string)$this->request->param('kind', ''),
            'step' => (int)$this->request->param('step', 0),
        ];
        try {
            $svc = $this->svc();
            if (!$svc->enabled()) return $this->switchOff();
            $res = $svc->feedback($uid, $params);
        } catch (\Throwable $e) {
            Log::warning('ai join feedback fail uid=' . $uid . ': ' . $e->getMessage());
            return app('json')->success('ok', ['enabled' => true, 'updated' => false, 'reason' => 'exception']);
        }
        if (!empty($res['_error'])) {
            return app('json')->code((int)($res['http'] ?? 400))->fail((string)($res['message'] ?? '请求失败'), $res['data'] ?? []);
        }
        return app('json')->success('ok', $res);
    }
}
