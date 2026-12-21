<?php
// +----------------------------------------------------------------------
// | 每食达：平台后台「AI 扩展助手（Wave 2）」控制器
// | 路由：route/admin/meishidaAiExt.php（前缀 /sys/meishida/ai/admin/ext）
// |   GET  status         仅登录校验（_auth=false；各角色可查，按角色/开关返回 can_use）
// |   POST review-assist  _form=meishida/ai-admin/ext/review
// |   POST profit-assist  _form=meishida/ai-admin/ext/profit
// |   POST import-assist  _form=meishida/ai-admin/ext/import
// |   POST diag-assist    _form=meishida/ai-admin/ext/diag
// |   POST help           _form=meishida/ai-admin/ext/help
// |   POST feedback       _form=meishida/ai-admin/ext/help（服务内再按 trace 任务节点校验）
// | 说明：本控制器只做入参读取/错误转 HTTP/安全文案；业务与契约在 AiExtAssistService。
// |       不写任何业务表/配置/归属/商品/公告/提现/售后/分润规则/导入任务；错误不泄露 key/路径/堆栈/PII。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\Ai\AiExtException;
use app\common\services\meishida\AiExtAssistService;
use crmeb\basic\BaseController;
use think\App;

class AiExtController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 状态：返回总可用/各任务开关/权限/预算/角色；不调模型、不消耗配额 */
    public function status()
    {
        try {
            $params = [
                'page' => (string)$this->request->param('page', ''),
                'task' => (string)$this->request->param('task', ''),
            ];
            $data = app()->make(AiExtAssistService::class)->status($params, $this->adminCtx(), $this->can());
            return app('json')->success($data);
        } catch (AiExtException $e) {
            return $this->fail($e);
        } catch (\Throwable $e) {
            return app('json')->code(500)->fail('AI 扩展助手状态读取失败，请稍后重试');
        }
    }

    /** 审核扩展（售后/提现/买家认证/推广员）：只读建议/依据/风险/话术/驳回模板 */
    public function reviewAssist()
    {
        return $this->dispatch('reviewAssist');
    }

    /** 分润规则/规则集：确定性校验 + 试算 + AI 解释（不写规则/不生成生效版本） */
    public function profitAssist()
    {
        return $this->dispatch('profitAssist');
    }

    /** 商品批量导入失败行纠错（不写商品/不执行导入） */
    public function importAssist()
    {
        return $this->dispatch('importAssist');
    }

    /** 支付/对账/分润异常只读诊断（不自动补单/退款/改账） */
    public function diagAssist()
    {
        return $this->dispatch('diagAssist');
    }

    /** 页面帮助/全局运营助手问答（不传 PII；静态降级） */
    public function help()
    {
        return $this->dispatch('help');
    }

    /** 采纳/反馈回填（仅写 AI 审计表；不写业务表） */
    public function feedback()
    {
        return $this->dispatch('feedback');
    }

    // ---------------------------------------------------------------- helpers

    private function dispatch(string $method)
    {
        $messages = [
            'reviewAssist' => 'AI 审核助手处理异常，请稍后重试或人工处理',
            'profitAssist' => 'AI 分润助手处理异常，请稍后重试或按规则人工处理',
            'importAssist' => 'AI 导入纠错处理异常，请稍后重试或人工修正',
            'diagAssist' => 'AI 诊断助手处理异常，请稍后重试或人工排查',
            'help' => 'AI 帮助助手处理异常，请稍后重试或查看页面说明',
            'feedback' => '反馈记录失败，请稍后重试',
        ];
        try {
            $raw = $this->input();
            $svc = app()->make(AiExtAssistService::class);
            $data = $svc->{$method}($raw, $this->adminCtx(), $this->can());
            return app('json')->success($data);
        } catch (AiExtException $e) {
            return $this->fail($e);
        } catch (\InvalidArgumentException $e) {
            return app('json')->code(400)->fail($e->getMessage());
        } catch (\Throwable $e) {
            return app('json')->code(500)->fail($messages[$method] ?? 'AI 扩展助手处理异常，请稍后重试');
        }
    }

    /** HTTP 状态按异常码；body 沿用 CRMEB fail（status=400）+ message + data{code,enabled,reason,task}（脱敏） */
    private function fail(AiExtException $e)
    {
        $extra = $e->getExtra();
        $extra['code'] = $e->getErrorCode();
        return app('json')->code($e->getHttpCode())->fail($e->getMessage(), $extra);
    }

    /** 读取 JSON/表单入参（白名单归一在服务层；此处只合并不做业务解释） */
    private function input(): array
    {
        $all = (array)$this->request->param();
        try {
            $raw = (string)$this->request->getInput();
            if ($raw !== '') {
                $json = json_decode($raw, true);
                if (is_array($json)) $all = array_merge($all, $json);
            }
        } catch (\Throwable $e) {
        }
        return $all;
    }

    /** 后台身份最小字段（不含账号明文/手机号/姓名） */
    private function adminCtx(): array
    {
        $adminId = 0;
        try {
            $adminId = (int)$this->request->adminId();
        } catch (\Throwable $e) {
        }
        $level = 1;
        $roles = [];
        $isAgent = 0;
        try {
            $info = $this->request->adminInfo();
            if (is_object($info)) {
                $level = (int)($info->level ?? 1);
                $roles = (array)($info->roles ?? []);
                $isAgent = (int)($info->is_agent ?? 0);
            } elseif (is_array($info)) {
                $level = (int)($info['level'] ?? 1);
                $roles = (array)($info['roles'] ?? []);
                $isAgent = (int)($info['is_agent'] ?? 0);
            }
        } catch (\Throwable $e) {
        }
        return [
            'admin_id' => $adminId,
            'level' => $level,
            'roles' => array_values(array_map('intval', $roles)),
            'is_agent' => $isAgent,
        ];
    }

    /** 节点鉴权委托（超管由 AdminAuthMiddleware/checkAuth 恒真；异常按无权限） */
    private function can(): callable
    {
        return function (string $node): bool {
            try {
                return (bool)$this->request->checkAuth($node, []);
            } catch (\Throwable $e) {
                return false;
            }
        };
    }
}
