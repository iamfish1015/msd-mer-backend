<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 维护/灰度开关中间件（回滚开关）
// +----------------------------------------------------------------------
// | 挂在 v6/api、m6/api 的**公开组与受保护组最前面**：
// |   开关关闭（或表/行缺失）→ 503 {code:'V6_MAINTENANCE'}，前端显示「V6 维护中，请使用旧版」；
// |   旧 /admin、/mer.html、/sys、/mer 不受影响 → 回滚 = 把开关值改 0（1 分钟，不用删文件）。
// | 用法：route 里 ->middleware(V6MaintenanceMiddleware::class, 'platform')
// +----------------------------------------------------------------------

namespace app\common\middleware;

use app\common\services\v6\V6FlagService;
use app\common\services\v6\V6Support;
use think\Response;

class V6MaintenanceMiddleware
{
    public function handle(\think\Request $request, \Closure $next, ...$args): Response
    {
        $scope = (string)($args[0] ?? 'platform');
        $enabled = $scope === 'merchant' ? V6FlagService::merchantEnabled() : V6FlagService::adminEnabled();
        if (!$enabled) {
            return V6Support::err(503, 'V6_MAINTENANCE', 'V6 维护中，请使用旧版', [
                'scope' => $scope === 'merchant' ? 'merchant' : 'platform',
                'legacy_entry' => $scope === 'merchant' ? '/mer.html' : '/admin',
            ]);
        }
        return $next($request);
    }
}
