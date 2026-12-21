<?php
// +----------------------------------------------------------------------
// | 每食达二开：A3/A4/A5 佣金快照与区域服务费（D-627）
// | 路由：/sys/meishida/commission-engine/*、/sys/meishida/region-fee/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaOrderCommissionRepository;
use app\common\repositories\meishida\MeishidaRegionFeeRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class CommissionEngine extends BaseController
{
    protected $snapshot;
    protected $region;

    public function __construct(App $app, MeishidaOrderCommissionRepository $snapshot, MeishidaRegionFeeRepository $region)
    {
        parent::__construct($app);
        $this->snapshot = $snapshot;
        $this->region = $region;
    }

    public function snapshotLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['order_id', 'mer_id', 'type', 'status', 'start_time', 'end_time']);
        return app('json')->success($this->snapshot->list($where, (int)$page, (int)$limit));
    }

    public function regionLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['level', 'mer_id', 'status', 'keyword']);
        return app('json')->success($this->region->list($where, (int)$page, (int)$limit));
    }

    public function regionSave()
    {
        $data = $this->request->params([
            'fee_id', 'level', 'region_code', 'region_name', 'mer_id', 'plan',
            'fee_type', 'value', 'bearer', 'max_amount', 'status', 'effective_from', 'effective_to'
        ]);
        $result = $this->region->save($data, (int)$this->request->adminId());
        $this->oplog('save', (int)$result['fee_id'], (string)($data['region_name'] ?? ''), $data);
        return app('json')->success($result, !empty($result['created']) ? '区域规则已创建' : '区域规则已更新');
    }

    public function regionToggle()
    {
        $feeId = (int)$this->request->param('fee_id', 0);
        $status = (int)$this->request->param('status', 0);
        $this->region->toggle($feeId, $status);
        $this->oplog('toggle', $feeId, $status === 1 ? '启用' : '停用', ['status' => $status]);
        return app('json')->success('操作成功');
    }

    public function regionDelete()
    {
        $feeId = (int)$this->request->param('fee_id', 0);
        $this->region->delete($feeId);
        $this->oplog('delete', $feeId, '删除区域规则');
        return app('json')->success('删除成功');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'commission_region',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
