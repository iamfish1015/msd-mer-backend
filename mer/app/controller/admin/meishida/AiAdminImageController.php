<?php
// +----------------------------------------------------------------------
// | 每食达：平台后台「AI 生图」（商品管理配合）控制器
// | 路由：route/admin/meishidaAiAdmin.php
// |   POST /sys/meishida/ai/admin/image          创建异步生图任务（1–3 张候选；_form=meishida/ai-admin/use + 控制器校验 image 节点）
// |   GET  /sys/meishida/ai/admin/image-status?task_id=  查询/转存（首次完成时转存本站媒体）
// | 边界：
// |   - 只生成候选图；不写商品表/不写配置/不自动保存/不提交；人工采用后由 FE 回填表单，仍需人工保存；
// |   - 错误脱敏（不泄露 key/路径/上游原文）；失败/超限 → 由服务返回 200 degraded（提示稍后重试/用已有图）。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\Ai\AiAdminException;
use app\common\services\meishida\AiAdminImageService;
use crmeb\basic\BaseController;
use think\App;

class AiAdminImageController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 创建 AI 生图任务（异步；返回 task_id 供轮询） */
    public function create()
    {
        try {
            $raw = $this->input();
            $data = app()->make(AiAdminImageService::class)->create($raw, $this->adminCtx(), $this->can());
            return app('json')->success($data);
        } catch (AiAdminException $e) {
            return $this->fail($e);
        } catch (\InvalidArgumentException $e) {
            return app('json')->code(400)->fail($e->getMessage());
        } catch (\Throwable $e) {
            return app('json')->code(500)->fail('AI 生图处理异常，请稍后重试或使用已有图片');
        }
    }

    /** 查询生图任务状态 / 首次完成时转存本站 */
    public function status()
    {
        try {
            $taskId = (string)$this->request->param('task_id', '');
            $data = app()->make(AiAdminImageService::class)->status($taskId, $this->adminCtx(), $this->can());
            return app('json')->success($data);
        } catch (AiAdminException $e) {
            return $this->fail($e);
        } catch (\InvalidArgumentException $e) {
            return app('json')->code(400)->fail($e->getMessage());
        } catch (\Throwable $e) {
            return app('json')->code(500)->fail('AI 生图状态查询异常，请稍后重试');
        }
    }

    // ---------------------------------------------------------------- helpers

    private function fail(AiAdminException $e)
    {
        $extra = $e->getExtra();
        $extra['code'] = $e->getErrorCode();
        return app('json')->code($e->getHttpCode())->fail($e->getMessage(), $extra);
    }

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
        return ['admin_id' => $adminId, 'level' => $level, 'roles' => array_values(array_map('intval', $roles)), 'is_agent' => $isAgent];
    }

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
