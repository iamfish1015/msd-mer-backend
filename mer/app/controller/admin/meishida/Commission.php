<?php
// +----------------------------------------------------------------------
// | 每食达二开：A1/A2 平台 SKU 佣金池 + 角色份额（D-624）
// | 路由：/sys/meishida/commission/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaCommissionConfigRepository;
use app\common\repositories\meishida\MeishidaCommissionRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class Commission extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaCommissionRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function config()
    {
        return app('json')->success(app()->make(MeishidaCommissionConfigRepository::class)->grouped());
    }

    public function configSave()
    {
        $items = $this->request->param('configs', []);
        $result = app()->make(MeishidaCommissionConfigRepository::class)
            ->saveBatch(is_array($items) ? $items : [], (int)$this->request->adminId());
        $this->oplog('config', 0, '保存佣金参数', $items, 'commission_config');
        return app('json')->success($result, '参数已保存');
    }

    public function poolLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['mer_id', 'product_id', 'sku_unique', 'status', 'keyword']);
        return app('json')->success($this->repository->poolList($where, (int)$page, (int)$limit));
    }

    public function poolDetail()
    {
        $poolId = (int)$this->request->param('pool_id', 0);
        return app('json')->success($this->repository->poolDetail($poolId));
    }

    public function poolSave()
    {
        $data = $this->request->params([
            'pool_id', 'mer_id', 'product_id', 'sku_unique', 'pool_type',
            'rate', 'fixed_amount', 'tier_json', 'tier', 'status', 'effective_from', 'effective_to'
        ]);
        $result = $this->repository->savePool($data, 0, (int)$this->request->adminId(), true);
        $this->oplog('save', (int)$result['pool_id'], (string)($data['sku_unique'] ?? ''), $data);
        return app('json')->success($result, !empty($result['created']) ? '佣金池已创建' : '佣金池已更新');
    }

    public function poolToggle()
    {
        $poolId = (int)$this->request->param('pool_id', 0);
        $status = (int)$this->request->param('status', 0);
        $this->repository->togglePool($poolId, $status);
        $this->oplog('toggle', $poolId, $status === 1 ? '启用' : '停用', ['status' => $status]);
        return app('json')->success('操作成功');
    }

    public function shareLst()
    {
        $poolId = (int)$this->request->param('pool_id', 0);
        return app('json')->success($this->repository->shareList($poolId));
    }

    public function shareSave()
    {
        $poolId = (int)$this->request->param('pool_id', 0);
        $shares = $this->request->param('shares', []);
        $result = $this->repository->saveShares($poolId, is_array($shares) ? $shares : []);
        $this->oplog('share', $poolId, '保存角色份额', $result);
        return app('json')->success($result, '角色份额已保存');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null, string $module = 'commission_pool'): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            $module,
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
