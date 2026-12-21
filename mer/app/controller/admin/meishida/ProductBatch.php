<?php
// +----------------------------------------------------------------------
// | V5.15 · 平台商品批量（审核 / 上下架）（未部署）
// | 路由（替换现有同名路由的控制器指向）：
// |   POST /sys/meishida/product/audit/batch   → auditBatch()
// |   POST /sys/meishida/product/manage/batch  → manageBatch()
// | 入参统一：{ids:[], request_id:"...", ...业务参数}
// | 出参：{job_id,status,target_count,success_count,failed_count,fail_csv_url,...}
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\v5todo\BatchException;
use app\common\services\meishida\v5todo\BatchJobService;
use crmeb\basic\BaseController;
use think\App;

class ProductBatch extends BaseController
{
    protected BatchJobService $batch;

    public function __construct(App $app, BatchJobService $batch)
    {
        parent::__construct($app);
        $this->batch = $batch;
    }

    public function auditBatch()
    {
        return $this->run('product_audit', [
            'ids' => $this->request->param('ids', []),
            'request_id' => $this->request->param('request_id', ''),
        ], []);
    }

    public function manageBatch()
    {
        return $this->run('product_shelf', [
            'ids' => $this->request->param('ids', []),
            'request_id' => $this->request->param('request_id', ''),
        ], [
            'op' => (string)$this->request->param('op', ''),
            'reason' => (string)$this->request->param('reason', ''),
        ]);
    }

    private function run(string $type, array $input, array $payload)
    {
        $admin = $this->request->adminInfo();
        $ctx = [
            'scope' => 'platform',
            'mer_id' => 0,
            'operator_id' => (int)($admin['admin_id'] ?? 0),
            'operator_name' => (string)($admin['account'] ?? ''),
        ];
        try {
            return app('json')->success('已受理', $this->batch->submit($type, $input, $payload, $ctx));
        } catch (BatchException $e) {
            return app('json')->fail($e->getMessage(), $e->extra);
        }
    }
}
