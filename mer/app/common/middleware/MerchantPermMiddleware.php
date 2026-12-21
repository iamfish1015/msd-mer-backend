<?php
// +----------------------------------------------------------------------
// | 每食达 V5.1 · PC 商户端权限中间件（P0）
// | 注册：由 route/merchant/meishidaPerm.php 等路由文件在 MerchantAuthMiddleware 之后挂载
// | 用法：路由 ->option(['_perm' => 'kefu.reply'])；未标 _perm 的路由保持现状（不判）
// | 判定：level=0 主账号（店主）→ 全权放行；level>0 → P0 fail-closed（PC 子账号 P2 才开）
// | 开关：merchant_perm_enforce=0 时只观测不拦截（返回 403 前先看开关）
// +----------------------------------------------------------------------

namespace app\common\middleware;

use app\common\services\meishida\MerchantPermService;
use think\facade\Db;

class MerchantPermMiddleware extends BaseMiddleware
{
    public function before(\app\Request $request)
    {
        try {
            $rule = $request->rule();
            if (!$rule) return true;
            $options = $rule->getOption();
            $perm = (string)($options['_perm'] ?? '');
            if ($perm === '') return true;

            $raw = $request->adminInfo();
            $a = is_array($raw) ? $raw : (is_object($raw) ? get_object_vars($raw) : []);
            $level = array_key_exists('level', $a)
                ? (int)$a['level']
                : (int)(Db::name('merchant_admin')->where('merchant_admin_id', (int)$request->adminId())->value('level') ?? 1);

            /** @var MerchantPermService $svc */
            $svc = app()->make(MerchantPermService::class);

            // 一处多码：逗号分隔表示"任一即可"
            $codes = array_values(array_filter(array_map('trim', explode(',', $perm))));
            $ok = false;
            foreach ($codes as $code) {
                if ($svc->canPc(['level' => $level, 'mer_id' => (int)$request->merId()], $code)) {
                    $ok = true;
                    break;
                }
            }
            if ($ok) return true;
            // 观察期：只记录不拦截
            if (!$svc->enforce()) {
                $svc->tryLog((int)$request->merId(), 0, 'perm_shadow_deny', (int)$request->adminId(), $perm, 1);
                return true;
            }
            $payload = $svc->denyPayload($codes[0] ?? $perm);
            return app('json')->make(403, $payload['msg'], $payload);
        } catch (\Throwable $e) {
            // fail-closed：判权异常一律拒绝（但开关关闭时放行观察）
            try {
                /** @var MerchantPermService $svc */
                $svc = app()->make(MerchantPermService::class);
                if (!$svc->enforce()) return true;
            } catch (\Throwable $e2) {
            }
            return app('json')->make(403, '无此权限：权限校验异常，请联系店主重试。', [
                'status' => 403, 'code' => 'MERCHANT_PERM_DENIED', 'missing' => '',
            ]);
        }
    }

    public function after(\think\Response $response)
    {
    }
}
