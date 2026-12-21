<?php
// +----------------------------------------------------------------------
// | V5.15 · 服务注册（演练修正版 v2）
// | 注册位置：app/service.php（生产无 config/provider.php）
// | 修正点：ThinkPHP 8 的 bind 闭包不接受注入参数（原版 `function ($app)` 会抛
// |   InvalidArgumentException: method param miss:app），改为无参闭包 + app() 取值；
// |   DbExecutor 接口改用「字符串绑定」到 ThinkDbExecutor 实现。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

use think\Service;

class V5TodoServiceProvider extends Service
{
    public function register()
    {
        // 接口 → 实现（生产：ThinkPHP Db 封装）
        $this->app->bind(DbExecutor::class, ThinkDbExecutor::class);

        // 口径配置（默认值单例）
        $this->app->bind(TodoConfig::class, function () {
            return TodoConfig::defaults();
        });

        // 待办汇总
        $this->app->bind(TodoSummaryService::class, function () {
            return new TodoSummaryService(
                app()->make(DbExecutor::class),
                app()->make(TodoConfig::class)
            );
        });

        // 批量作业（CSV 落 <root>/runtime/batch）
        $this->app->bind(BatchJobService::class, function () {
            $db = app()->make(DbExecutor::class);
            $writer = new BatchCsvWriter(app()->getRootPath());
            return new BatchJobService($db, $writer, [
                new OrderShipHandler($db),
                new ProductAuditHandler($db),
                new ProductShelfHandler($db),
            ]);
        });
    }
}
