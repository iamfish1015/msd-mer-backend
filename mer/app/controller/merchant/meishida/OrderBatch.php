<?php
// +----------------------------------------------------------------------
// | V5.15 · 商户批量发货（未部署，新增）
// | 路由：POST /mer/meishida/order/batch-ship
// | 入参：{ids:[], request_id, delivery_name, tracking_no?, tracking_map?{id:no}, source?}
// |   · 快递公司名：delivery_name（必填）
// |   · 单一单号：tracking_no；批量模板：tracking_map（id => 单号）
// |   · CSV 模板的解析在控制层完成（order_id/order_sn + 快递公司 + 单号），
// |     服务层只接收结构化 tracking_map
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\v5todo\BatchException;
use app\common\services\meishida\v5todo\BatchJobService;
use crmeb\basic\BaseController;
use think\App;

class OrderBatch extends BaseController
{
    protected BatchJobService $batch;

    public function __construct(App $app, BatchJobService $batch)
    {
        parent::__construct($app);
        $this->batch = $batch;
    }

    public function ship()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return app('json')->fail('登录已失效，请重新登录');
        }
        $merchant = $this->request->merchant();
        $ctx = [
            'scope' => 'merchant',
            'mer_id' => $merId,
            'operator_id' => (int)($merchant['merchant_admin_id'] ?? 0),
            'operator_name' => (string)($merchant['account'] ?? ''),
        ];
        $input = [
            'ids' => $this->request->param('ids', []),
            'request_id' => $this->request->param('request_id', ''),
            'source' => (string)$this->request->param('source', 'ids'),
        ];
        $payload = [
            'delivery_name' => (string)$this->request->param('delivery_name', ''),
            'tracking_no' => (string)$this->request->param('tracking_no', ''),
            'tracking_map' => (array)$this->request->param('tracking_map', []),
        ];
        try {
            return app('json')->success('已受理', $this->batch->submit('batch_ship', $input, $payload, $ctx));
        } catch (BatchException $e) {
            return app('json')->fail($e->getMessage(), $e->extra);
        }
    }

    public function jobLst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->batch->lst('merchant', (int)$this->request->merId(), (int)$page, (int)$limit));
    }

    public function jobDetail()
    {
        $jobId = (int)$this->request->param('job_id', 0);
        try {
            return app('json')->success($this->batch->get($jobId, 'merchant', (int)$this->request->merId()));
        } catch (BatchException $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    public function download()
    {
        $jobId = (int)$this->request->param('job_id', 0);
        try {
            $abs = $this->batch->csvAbsolutePath($jobId, 'merchant', (int)$this->request->merId());
        } catch (BatchException $e) {
            return app('json')->fail($e->getMessage());
        }
        return download($abs, $jobId . '.csv');
    }
}
