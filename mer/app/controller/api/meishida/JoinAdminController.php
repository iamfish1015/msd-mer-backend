<?php
// +----------------------------------------------------------------------
// | 每食达二开：P3 入驻后台管理员登录/退出/日志
// | 路由：/api/meishida/beta-apply/admin/{login,logout,me,logs}
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\JoinAdminAuthService;
use crmeb\basic\BaseController;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;

class JoinAdminController extends BaseController
{
    /**
     * 管理员登录
     */
    public function login()
    {
        $username = trim((string)$this->request->param('username', ''));
        $password = (string)$this->request->param('password', '');
        if ($username === '' || $password === '') {
            throw new ValidateException('请输入账号和密码');
        }

        $ip = (string)($this->request->ip() ?: '0.0.0.0');
        $ipKey = 'msd_join_admin_login_ip_' . md5($ip);
        $userKey = 'msd_join_admin_login_user_' . md5($username);
        if ((int)Cache::get($ipKey, 0) >= 10 || (int)Cache::get($userKey, 0) >= 5) {
            throw new ValidateException('登录尝试过多，请 15 分钟后再试');
        }

        /** @var JoinAdminAuthService $service */
        $service = app()->make(JoinAdminAuthService::class);
        try {
            $result = $service->login($username, $password, $ip);
        } catch (\Throwable $e) {
            Cache::set($ipKey, (int)Cache::get($ipKey, 0) + 1, 900);
            Cache::set($userKey, (int)Cache::get($userKey, 0) + 1, 900);
            $service->log(['id' => 0, 'username' => $username], 'login_fail', 'admin', 0, '账号或密码错误', $ip);
            throw new ValidateException($e->getMessage());
        }

        $service->log($result['admin'], 'login', 'admin', (int)$result['admin']['id'], '登录成功', $ip);
        return app('json')->success('登录成功', [
            'token' => $result['token'],
            'expire' => $result['expire'],
            'username' => $result['admin']['username'],
            'real_name' => $result['admin']['real_name'],
        ]);
    }

    /**
     * 退出登录
     */
    public function logout()
    {
        $token = $this->adminToken();
        /** @var JoinAdminAuthService $service */
        $service = app()->make(JoinAdminAuthService::class);
        try {
            $admin = $service->resolve($token);
            $service->log($admin, 'logout', 'admin', (int)$admin['id'], '退出登录', $this->ip());
        } catch (\Throwable $e) {
            // token 已失效也按退出处理
        }
        $service->logout($token);
        return app('json')->success('已退出');
    }

    /**
     * 当前管理员
     */
    public function me()
    {
        $admin = $this->resolveAdmin();
        return app('json')->success([
            'id' => (int)$admin['id'],
            'username' => (string)$admin['username'],
            'real_name' => (string)$admin['real_name'],
            'expire' => (int)$admin['expire'],
        ]);
    }

    /**
     * 操作日志
     */
    public function logs()
    {
        $this->resolveAdmin();
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(100, max(1, (int)$this->request->param('limit', 30)));
        $query = Db::name('meishida_join_admin_log');
        $total = (int)$query->count();
        $list = Db::name('meishida_join_admin_log')
            ->order('id desc')
            ->page($page, $limit)
            ->select()->toArray();
        return app('json')->success([
            'total' => $total,
            'list' => $list,
        ]);
    }

    private function adminToken(): string
    {
        $token = (string)$this->request->header('x-join-admin-token', '');
        if ($token === '') $token = (string)$this->request->param('admin_token', '');
        if ($token === '') $token = (string)$this->request->post('admin_token', '');
        return trim($token);
    }

    private function ip(): string
    {
        return (string)($this->request->ip() ?: '0.0.0.0');
    }

    private function resolveAdmin(): array
    {
        return app()->make(JoinAdminAuthService::class)->resolve($this->adminToken());
    }
}
