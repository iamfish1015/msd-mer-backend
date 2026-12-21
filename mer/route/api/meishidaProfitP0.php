<?php
// +----------------------------------------------------------------------
// | 每食达 API · 分润 P0 路由 fragment（T3：职人/业务员只读本人账单）
// +----------------------------------------------------------------------
// | route/api.php 会 scandir('route/api') 全量 include（不区分文件名后缀），
// | 本文件注册在 'api/' 分组内，路径前缀 = /api/meishida/profit-p0。
// | 鉴权：UserTokenMiddleware（用户 token），主体由 token 决定。
// | 载入顺序：scandir 升序 ⇒ 'meishidaProfitP0.php' 位于 'meishidaProfitLine.php' 之前/之后均不影响
// |   （新增独立前缀，无既有规则冲突）。
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/profit-p0', function () {
    Route::get('my-bill/list', [app\controller\api\meishida\ProfitP0Bill::class, 'myBillList']);
    Route::get('my-bill/detail', [app\controller\api\meishida\ProfitP0Bill::class, 'myBillDetail']);
    Route::get('my-bill/income', [app\controller\api\meishida\ProfitP0Bill::class, 'myIncome']);
})->middleware(UserTokenMiddleware::class);
