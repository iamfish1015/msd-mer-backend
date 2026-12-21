<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端鉴权中间件（/v6/api/*）
// +----------------------------------------------------------------------
// | 为什么不用 app\common\middleware\BaseMiddleware：
// |   它的 handle() 是 final 且**忽略 before() 的返回值**（只调用不回传），
// |   无法在鉴权失败时直接短路成 401/403。这里实现标准 TP 中间件 handle()，
// |   失败直接返回 Json 响应（短路），成功 $next($request) 继续。
// | token 校验完全复用 crmeb\services\security\CoreAuthTokenService::verifyAdminToken
// | （演练已验：guard 必须=platform；商户 token / 代理 token 一律拒绝）。
// | 权限码：路由 option['_perm'] 声明，缺码 → HTTP 403 {code:'PERM_DENIED',missing:'xxx'}
// +----------------------------------------------------------------------

namespace app\common\middleware;

use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6SessionGuard;
use app\common\services\v6\V6Support;
use crmeb\services\security\CoreAuthTokenService;
use think\facade\Db;
use think\Response;

class V6PlatformAuthMiddleware
{
    public function handle(\think\Request $request, \Closure $next): Response
    {
        $token = trim((string)$request->header('x-token', ''));
        if ($token === '') {
            return V6Support::unauthorized('未登录');
        }

        try {
            $payload = app()->make(CoreAuthTokenService::class)->verifyAdminToken($token);
        } catch (\Throwable $e) {
            return V6Support::unauthorized('登录已过期，请重新登录');
        }
        $data = is_object($payload) ? get_object_vars($payload) : (array)$payload;
        $guard = (string)($data['guard'] ?? '');
        $jti = $data['jti'] ?? [];
        $adminId = (int)(is_array($jti) ? ($jti[0] ?? 0) : 0);

        if ($guard !== 'platform' || $adminId <= 0) {
            // 商户 token / 代理 token 打平台端：按无权限处理（不是登录问题，避免前端反复跳登录）
            return V6Support::err(403, 'WRONG_SCOPE', '该账号不属于平台端，请使用平台账号登录', ['missing' => 'scope.platform']);
        }

        try {
            $admin = Db::name('system_admin')->where('admin_id', $adminId)->find();
        } catch (\Throwable $e) {
            return V6Support::err(503, 'DEPENDENCY_UNAVAILABLE', '身份服务暂不可用');
        }
        if (!$admin || (int)$admin['status'] !== 1 || (int)$admin['is_del'] !== 0) {
            return V6Support::unauthorized('账号已停用，请联系平台管理员');
        }

        // 会话空闲过期（滑动窗口；不改 token 结构）
        /** @var V6SessionGuard $idle */
        $idle = app()->make(V6SessionGuard::class);
        if ($idle->touch('platform', $adminId, (int)($data['iat'] ?? 0)) === 'idle_expired') {
            return V6Support::err(401, 'SESSION_IDLE', '长时间未操作，请重新登录', ['idle_ttl' => $idle->ttl()]);
        }

        // 与现有中间件对齐的 request 宏（controller 按这个取值）
        $request->macro('adminInfo', function () use ($admin) {
            return $admin;
        });
        $request->macro('adminId', function () use ($adminId) {
            return $adminId;
        });
        $request->macro('token', function () use ($token) {
            return $token;
        });
        $request->macro('isLogin', function () {
            return true;
        });
        $request->macro('v6Payload', function () use ($data) {
            return $data;
        });
        $request->macro('v6Scope', function () {
            return 'platform';
        });

        // 权限码闸（fail-closed）：路由 option['_perm']
        $rule = $request->rule();
        $perm = '';
        if ($rule) {
            $opts = $rule->getOption();
            $perm = (string)($opts['_perm'] ?? '');
        }
        if ($perm !== '') {
            /** @var V6PlatformPermService $permSvc */
            $permSvc = app()->make(V6PlatformPermService::class);
            $can = false;
            foreach (explode('|', $perm) as $one) {
                if ($permSvc->can($admin, trim($one))) {
                    $can = true;
                    break;
                }
            }
            if (!$can) {
                $codes = array_values(array_filter(array_map('trim', explode('|', $perm))));
                $need = $codes[0] ?? $perm;
                return V6Support::permDenied($need, '无权限访问（需要权限码：' . implode(' 或 ', $codes) . '）');
            }
        }

        return $next($request);
    }
}
