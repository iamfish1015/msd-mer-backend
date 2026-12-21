<?php
// +----------------------------------------------------------------------
// | 每食达二开：P3 入驻后台管理员认证与操作日志
// | 说明：独立于 CRMEB 平台后台，仅用于 join.simadongpin.com/admin/；
// |       token 存 Cache（8 小时），操作日志落库。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;

class JoinAdminAuthService
{
    const PREFIX = 'msd_join_admin_token_';
    const TTL = 28800;

    /**
     * 登录：校验账号密码，返回 admin + token
     */
    public function login(string $username, string $password, string $ip): array
    {
        $admin = Db::name('meishida_join_admin')->where('username', $username)->find();
        if (!$admin || (int)$admin['status'] !== 1) {
            // 平台超管账号（eb_system_admin，level=0）直接打通入驻后台
            $sys = Db::name('system_admin')->where('account', $username)->where('status', 1)->where('is_del', 0)->find();
            if ($sys && (int)$sys['level'] === 0 && password_verify($password, (string)$sys['pwd'])) {
                $token = bin2hex(random_bytes(24));
                $expire = time() + self::TTL;
                $payload = [
                    'id' => (int)$sys['admin_id'],
                    'username' => (string)$sys['account'],
                    'real_name' => (string)$sys['real_name'],
                    'expire' => $expire,
                    'platform' => true,
                ];
                Cache::set(self::PREFIX . $token, $payload, self::TTL);
                Db::name('system_admin')->where('admin_id', (int)$sys['admin_id'])->update([
                    'last_time' => date('Y-m-d H:i:s'),
                    'last_ip' => mb_substr($ip, 0, 15),
                    'login_count' => Db::raw('login_count+1'),
                ]);
                return ['admin' => $payload, 'token' => $token, 'expire' => $expire];
            }
            throw new ValidateException('账号或密码错误');
        }
        if (!password_verify($password, (string)$admin['password'])) {
            throw new ValidateException('账号或密码错误');
        }

        $token = bin2hex(random_bytes(24));
        $expire = time() + self::TTL;
        $payload = [
            'id' => (int)$admin['id'],
            'username' => (string)$admin['username'],
            'real_name' => (string)$admin['real_name'],
            'expire' => $expire,
        ];
        Cache::set(self::PREFIX . $token, $payload, self::TTL);
        Db::name('meishida_join_admin')->where('id', (int)$admin['id'])->update([
            'last_login_time' => date('Y-m-d H:i:s'),
            'last_login_ip' => mb_substr($ip, 0, 45),
        ]);

        return ['admin' => $payload, 'token' => $token, 'expire' => $expire];
    }

    /**
     * 校验 token；无效/过期抛异常
     */
    public function resolve(string $token): array
    {
        $token = trim($token);
        if ($token === '' || !preg_match('/^[a-f0-9]{48}$/', $token)) {
            throw new ValidateException('请先登录后台');
        }
        $data = Cache::get(self::PREFIX . $token);
        if (!is_array($data) || empty($data['id']) || empty($data['username'])) {
            throw new ValidateException('登录已过期，请重新登录');
        }
        if ((int)($data['expire'] ?? 0) < time()) {
            Cache::delete(self::PREFIX . $token);
            throw new ValidateException('登录已过期，请重新登录');
        }
        return $data + ['token' => $token];
    }

    /**
     * 退出：删除 token
     */
    public function logout(string $token): void
    {
        $token = trim($token);
        if ($token !== '') {
            Cache::delete(self::PREFIX . $token);
        }
    }

    /**
     * 写操作日志
     */
    public function log(array $admin, string $action, string $targetType = '', int $targetId = 0, $detail = null, string $ip = ''): void
    {
        try {
            Db::name('meishida_join_admin_log')->insert([
                'admin_id' => (int)($admin['id'] ?? 0),
                'username' => (string)($admin['username'] ?? ''),
                'action' => mb_substr($action, 0, 50),
                'target_type' => mb_substr($targetType, 0, 30),
                'target_id' => $targetId,
                'detail' => is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE),
                'ip' => mb_substr($ip, 0, 45),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 日志失败不影响主流程
        }
    }
}
