<?php
// CRMEB MCP 独立密钥网关。静态路由，不使用用户端登录态。
use think\facade\Route;
Route::rule('mer/mcp', [app\controller\api\aiagent\Mcp::class, 'handle'], 'GET|POST|DELETE')
    ->name('merchantMcpGateway')->option(['_lock' => false, '_alias' => '商户 MCP 只读网关']);
