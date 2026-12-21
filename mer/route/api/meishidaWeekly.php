<?php
// +----------------------------------------------------------------------
// | 每食达二开：小程序行情周报 C 端路由（D-792 / L2-185 补齐）
// | 前缀：GET /api/meishida/market/weekly
// | 鉴权：全部登录态（UserTokenMiddleware）；未登录返回 请登录
// | 说明：
// |   线上控制器 app\controller\api\meishida\WeeklyController 与仓储
// |   MarketWeeklyRepository / SceneHeatRepository 均已于 D-792 上线
// |   （2026-12-08 落盘，md5 与源仓库一致），依赖表
// |   eb_meishida_weekly_issue / eb_meishida_scene_cate / eb_meishida_scene_heat
// |   线上均已建表且有数据；唯独 C 端路由从未注册，导致小程序
// |   /pages/meishida-cate/market-weekly 调用返回「接口不存在」。
// |   本文件仅补路由注册，不改任何业务逻辑；路由缓存清理+重启 Swoole 后生效。
// | 回滚：删除本文件 → php think clear → 重启 crmeb-mer
// +----------------------------------------------------------------------
use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::get('meishida/market/weekly', [app\controller\api\meishida\WeeklyController::class, 'weekly'])
    ->middleware(UserTokenMiddleware::class);
