<?php
// +----------------------------------------------------------------------
// | V5.15 · 平台待办中心（V5 新契约）· 独立控制器（不覆盖已上线 Todo 控制器）
// | 路由：GET /sys/meishida/todo/v5/summary（新路径，旧 /summary 保持原契约不动）
// | 目的：让已上线 PC（读 {total,types[],degraded}）零影响，新契约灰度验证后由前端切换。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\v5todo\TodoSummaryService;
use crmeb\basic\BaseController;
use think\App;

class TodoV5 extends BaseController
{
    protected TodoSummaryService $summaryService;

    public function __construct(App $app, TodoSummaryService $summaryService)
    {
        parent::__construct($app);
        $this->summaryService = $summaryService;
    }

    /** 新契约：统一待办汇总（数组，每项带 key/title/count/path/severity/updated_at） */
    public function summary()
    {
        $items = $this->summaryService->summary('platform');
        return app('json')->success($items);
    }
}
