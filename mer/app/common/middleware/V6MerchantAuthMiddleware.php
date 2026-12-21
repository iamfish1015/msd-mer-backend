<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端鉴权中间件（/m6/api/*）
// +----------------------------------------------------------------------
// | 标准 TP 中间件 handle()（不用 BaseMiddleware：它忽略 before() 返回值，无法短路 401）。
// | token 校验复用 CoreAuthTokenService::verifyMerchantToken（guard=merchant），
// | token 自带 mer_id 必须与 eb_merchant_admin.mer_id 一致（防串店越权）。
// | 读接口同样校验身份：所有 /m6 查询强制 where mer_id = token 的 mer_id（不接受前端传 mer_id）。
// | 权限码：option['_perm']，码集来自 eb_meishida_merchant_staff.perms_json / 角色模板（fail-closed）。
// +----------------------------------------------------------------------

namespace app\common\middleware;

use app\common\services\v6\V6MerchantContextService;
use app\common\services\v6\V6SessionGuard;
use app\common\services\v6\V6Support;
use crmeb\services\security\CoreAuthTokenService;
use think\Response;

class V6MerchantAuthMiddleware
{
    public function handle(\think\Request $request, \Closure $next): Response
    {
        $token = trim((string)$request->header('x-token', ''));
        if ($token === '') {
            return V6Support::unauthorized('未登录');
        }

        try {
            $payload = app()->make(CoreAuthTokenService::class)->verifyMerchantToken($token);
        } catch (\Throwable $e) {
            return V6Support::unauthorized('登录已过期，请重新登录');
        }
        $data = is_object($payload) ? get_object_vars($payload) : (array)$payload;
        $guard = (string)($data['guard'] ?? '');
        $jti = $data['jti'] ?? [];
        $adminId = (int)(is_array($jti) ? ($jti[0] ?? 0) : 0);
        $tokenMerId = (int)($data['mer_id'] ?? 0);

        if ($guard !== 'merchant' || $adminId <= 0) {
            return V6Support::err(403, 'WRONG_SCOPE', '该账号不属于商户端，请使用商户账号登录', ['missing' => 'scope.merchant']);
        }

        /** @var V6MerchantContextService $ctxSvc */
        $ctxSvc = app()->make(V6MerchantContextService::class);
        $ctx = $ctxSvc->resolve($adminId);
        if (empty($ctx['ok'])) {
            $err = (string)($ctx['error'] ?? '');
            if ($err === 'merchant_admin_not_found' || $err === 'merchant_not_found') {
                return V6Support::unauthorized('账号不存在或商户已停用');
            }
            return V6Support::err(503, 'DEPENDENCY_UNAVAILABLE', '身份服务暂不可用');
        }
        // 防串店：token 的 mer_id 与 admin 行的 mer_id 必须一致
        if ($tokenMerId > 0 && (int)$ctx['mer_id'] !== $tokenMerId) {
            return V6Support::err(403, 'TENANT_MISMATCH', '登录店铺与账号不一致，请重新登录', ['missing' => 'mer.scope']);
        }
        $admin = $ctx['admin'];
        if ((int)$admin['status'] !== 1 || (int)$admin['is_del'] !== 0) {
            return V6Support::unauthorized('账号已停用，请联系店主');
        }
        $merchant = $ctx['merchant'];
        if ((int)$merchant['is_del'] !== 0) {
            return V6Support::unauthorized('店铺已关闭');
        }

        // 会话空闲过期（滑动窗口；不改 token 结构）
        /** @var V6SessionGuard $idle */
        $idle = app()->make(V6SessionGuard::class);
        if ($idle->touch('merchant', $adminId, (int)($data['iat'] ?? 0)) === 'idle_expired') {
            return V6Support::err(401, 'SESSION_IDLE', '长时间未操作，请重新登录', ['idle_ttl' => $idle->ttl()]);
        }

        $merId = (int)$ctx['mer_id'];
        $request->macro('adminInfo', function () use ($admin) {
            return $admin;
        });
        $request->macro('adminId', function () use ($adminId) {
            return $adminId;
        });
        $request->macro('merchant', function () use ($merchant) {
            return $merchant;
        });
        $request->macro('merchantId', function () use ($merId) {
            return $merId;
        });
        $request->macro('token', function () use ($token) {
            return $token;
        });
        $request->macro('isLogin', function () {
            return true;
        });
        $request->macro('v6Merchant', function () use ($ctx) {
            return $ctx;
        });
        $request->macro('v6Payload', function () use ($data) {
            return $data;
        });
        $request->macro('v6Scope', function () {
            return 'merchant';
        });

        $rule = $request->rule();
        $perm = '';
        if ($rule) {
            $opts = $rule->getOption();
            $perm = (string)($opts['_perm'] ?? '');
        }
        if ($perm !== '') {
            $can = false;
            foreach (explode('|', $perm) as $one) {
                if ($ctxSvc->can($ctx, trim($one))) {
                    $can = true;
                    break;
                }
            }
            if (!$can) {
                $codes = array_values(array_filter(array_map('trim', explode('|', $perm))));
                return V6Support::permDenied($codes[0] ?? $perm, '无权限访问（需要权限码：' . implode(' 或 ', $codes) . '）');
            }
        }

        return $next($request);
    }
}
