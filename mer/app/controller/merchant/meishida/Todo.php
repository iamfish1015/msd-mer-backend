<?php
// +----------------------------------------------------------------------
// | V5.15 · 商户待办中心（未部署，新增）
// | 路由：GET /mer/meishida/todo/summary
// | 租户隔离：mer_id 一律取 $this->request->merId()，不接受前端传入
// | 返回 data = [{key,title,count,path,severity,updated_at,...}]
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\v5todo\TodoSummaryService;
use crmeb\basic\BaseController;
use think\App;

class Todo extends BaseController
{
    protected TodoSummaryService $summaryService;

    public function __construct(App $app, TodoSummaryService $summaryService)
    {
        parent::__construct($app);
        $this->summaryService = $summaryService;
    }

    public function summary()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return app('json')->fail('登录已失效，请重新登录');
        }
        return app('json')->success($this->summaryService->summary('merchant', $merId));
    }
}
