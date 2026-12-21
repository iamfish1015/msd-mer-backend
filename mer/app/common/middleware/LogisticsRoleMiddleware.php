<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约角色中间件（按需）
// | OWNER: b3-be-core
// | 用法（可选）：Route::...->middleware(LogisticsRoleMiddleware::class, ['warehouse'])
// | 行为：校验 X-Operator-No + X-Operator-Pin，并通过 request macro 暴露 logisticsOperator；
// |       P0 主链路由 controller 显式调用 LogisticsAuthService::operator($roles)（按接口给更细错误码），
// |       本中间件保留给需要路由级统一拦截的新增接口。
// +----------------------------------------------------------------------

namespace app\common\middleware;

use app\common\services\meishida\logistics\LogisticsAuthService;
use app\Request;
use think\Response;

class LogisticsRoleMiddleware extends BaseMiddleware
{
    public function before(Request $request)
    {
        $roles = [];
        if (isset($this->args[0])) {
            $roles = is_array($this->args[0]) ? $this->args[0] : [$this->args[0]];
        }
        if (!$roles) return;
        /** @var LogisticsAuthService $auth */
        $auth = app()->make(LogisticsAuthService::class);
        $operator = $auth->operator($roles);
        $request->macro('logisticsOperator', function () use (&$operator) {
            return $operator;
        });
    }

    public function after(Response $response)
    {
        // no-op
    }
}
