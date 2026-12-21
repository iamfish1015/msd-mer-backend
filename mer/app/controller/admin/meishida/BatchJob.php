<?php
// +----------------------------------------------------------------------
// | V5.15 · 平台批量作业中心（未部署）
// | 路由：GET /sys/meishida/batch/job/lst、GET /sys/meishida/batch/job/detail、
// |       GET /sys/meishida/batch/job/download
// | 用途：前端「执行记录」抽屉/页面读取；下载失败行 CSV。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\v5todo\BatchException;
use app\common\services\meishida\v5todo\BatchJobService;
use crmeb\basic\BaseController;
use think\App;

class BatchJob extends BaseController
{
    protected BatchJobService $batch;

    public function __construct(App $app, BatchJobService $batch)
    {
        parent::__construct($app);
        $this->batch = $batch;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->batch->lst('platform', 0, (int)$page, (int)$limit));
    }

    public function detail()
    {
        $jobId = (int)$this->request->param('job_id', 0);
        try {
            return app('json')->success($this->batch->get($jobId, 'platform'));
        } catch (BatchException $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    public function download()
    {
        $jobId = (int)$this->request->param('job_id', 0);
        try {
            $abs = $this->batch->csvAbsolutePath($jobId, 'platform');
        } catch (BatchException $e) {
            return app('json')->fail($e->getMessage());
        }
        return download($abs, $jobId . '.csv');
    }
}
