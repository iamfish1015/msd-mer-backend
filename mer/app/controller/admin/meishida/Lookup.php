<?php
// +----------------------------------------------------------------------
// | 每食达 P0：统一对象双向检索（lookup）控制器
// | 路由：GET /sys/meishida/lookup/{merchants,users,owners}
// | 路由文件：route/admin/meishidaLookup.php（AdminToken + AdminAuth；_form 节点 12364/12365/12366）
// | 权限：仅平台管理员（is_agent=0）；超管绕过；role21/role22 按 _form 节点授权（role22 默认不含 owners）。
// | 响应：成功 {status:200,message:"ok",data:{list,has_more,hint}}；校验失败 HTTP 200 + {status:400,message}；
// |       限流 HTTP 200 + {status:429,message:"查询过于频繁，请稍后再试"}（前端拦截器按业务 status 读 message）。
// | 日志：慢查询/限流只记长度与哈希前缀，不记完整 kw/手机号；错误不暴露表名/SQL/DDL/开关 key。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\EntityLookupService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class Lookup extends BaseController
{
    const NODE_MERCHANTS = 'meishida/lookup/merchants';
    const NODE_USERS = 'meishida/lookup/users';
    const NODE_OWNERS = 'meishida/lookup/owners';

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 当前管理员最小上下文：admin_id / account / is_agent（不取手机号等 PII） */
    private function adminContext(): array
    {
        $adminId = (int)$this->request->adminId();
        $account = '';
        $isAgent = 0;
        try {
            $info = $this->request->adminInfo();
            if (is_object($info)) {
                $account = (string)($info->account ?? '');
                $isAgent = (int)($info->is_agent ?? 0);
            } elseif (is_array($info)) {
                $account = (string)($info['account'] ?? '');
                $isAgent = (int)($info['is_agent'] ?? 0);
            }
        } catch (\Throwable $e) {
        }
        return ['admin_id' => $adminId, 'account' => $account, 'is_agent' => $isAgent];
    }

    /**
     * 访问守卫：平台管理员专属（代理管理员一律拒绝）+ 节点鉴权。
     * 说明：AdminAuthMiddleware 已按 _form 节点拦一次；此处再校验用于直调/配置漂移兜底。
     */
    private function guard(string $node): array
    {
        $ctx = $this->adminContext();
        if ($ctx['is_agent'] !== 0) {
            throw new ValidateException('该功能仅平台管理员可用');
        }
        try {
            $ok = (bool)$this->request->checkAuth($node, []);
        } catch (\Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            throw new ValidateException('没有权限访问');
        }
        return $ctx;
    }

    private function svc(): EntityLookupService
    {
        return app()->make(EntityLookupService::class);
    }

    private function rateLimited()
    {
        return json([
            'status' => 429,
            'message' => '查询过于频繁，请稍后再试',
            'data' => ['retry_after' => 60],
        ]);
    }

    /** GET /sys/meishida/lookup/merchants */
    public function merchants()
    {
        $ctx = $this->guard(self::NODE_MERCHANTS);
        $svc = $this->svc();
        if (!$svc->allowRequest($ctx['admin_id'])) return $this->rateLimited();
        $data = $svc->merchants((array)$this->request->param());
        return app('json')->make(200, 'ok', $data);
    }

    /** GET /sys/meishida/lookup/users */
    public function users()
    {
        $ctx = $this->guard(self::NODE_USERS);
        $svc = $this->svc();
        if (!$svc->allowRequest($ctx['admin_id'])) return $this->rateLimited();
        $data = $svc->users((array)$this->request->param());
        return app('json')->make(200, 'ok', $data);
    }

    /** GET /sys/meishida/lookup/owners */
    public function owners()
    {
        $ctx = $this->guard(self::NODE_OWNERS);
        $svc = $this->svc();
        if (!$svc->allowRequest($ctx['admin_id'])) return $this->rateLimited();
        $data = $svc->owners((array)$this->request->param());
        return app('json')->make(200, 'ok', $data);
    }
}
