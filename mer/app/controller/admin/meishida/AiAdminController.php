<?php
// +----------------------------------------------------------------------
// | 每食达：平台后台「运营 AI 助手」（首批 5 页）控制器
// | 路由：route/admin/meishidaAiAdmin.php（前缀 /sys/meishida/ai/admin）
// |   GET  status    仅登录校验（_auth=false；各角色可查，按角色/开关返回 can_use）
// |   POST assist    _form=meishida/ai-admin/use + 控制器按任务校验 meishida/ai-admin/{config|owner|form|notify}
// |   POST feedback  _form=meishida/ai-admin/use
// | 说明：本控制器只做入参读取/错误转 HTTP/安全文案；业务与契约在 AiAdminAssistService。
// |       不写任何业务表/配置/归属/商品/公告；不自动保存/提交/发送；错误不泄露 key/路径/堆栈。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\Ai\AiAdminException;
use app\common\services\meishida\AiAdminAssistService;
use crmeb\basic\BaseController;
use think\App;

class AiAdminController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 状态：返回总可用/任务开关/权限/预算/角色；不调模型、不消耗配额 */
    public function status()
    {
        try {
            $params = [
                'page' => (string)$this->request->param('page', ''),
                'task' => (string)$this->request->param('task', ''),
            ];
            $data = app()->make(AiAdminAssistService::class)->status($params, $this->adminCtx(), $this->can());
            return app('json')->success($data);
        } catch (AiAdminException $e) {
            return $this->fail($e);
        } catch (\Throwable $e) {
            return app('json')->code(500)->fail('AI 助手状态读取失败，请稍后重试');
        }
    }

    /** 只读解释/建议/草稿（不自动保存/提交/发送） */
    public function assist()
    {
        try {
            $raw = $this->input();
            $data = app()->make(AiAdminAssistService::class)->assist($raw, $this->adminCtx(), $this->can());
            return app('json')->success($data);
        } catch (AiAdminException $e) {
            return $this->fail($e);
        } catch (\InvalidArgumentException $e) {
            return app('json')->code(400)->fail($e->getMessage());
        } catch (\Throwable $e) {
            return app('json')->code(500)->fail('AI 助手处理异常，请稍后重试或人工处理');
        }
    }

    /** 采纳/反馈回填（仅写 AI 审计表；不写业务表） */
    public function feedback()
    {
        try {
            $raw = $this->input();
            $data = app()->make(AiAdminAssistService::class)->feedback($raw, $this->adminCtx(), $this->can());
            return app('json')->success($data);
        } catch (AiAdminException $e) {
            return $this->fail($e);
        } catch (\InvalidArgumentException $e) {
            return app('json')->code(400)->fail($e->getMessage());
        } catch (\Throwable $e) {
            return app('json')->code(500)->fail('反馈记录失败，请稍后重试');
        }
    }

    // ---------------------------------------------------------------- helpers

    /** HTTP 状态按异常码；body 沿用 CRMEB fail（status=400）+ message + data{code,enabled,reason,task}（脱敏） */
    private function fail(AiAdminException $e)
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
