<?php
// +----------------------------------------------------------------------
// | 每食达二开：A1/A2 商户 SKU 佣金池 + 角色份额（D-624）
// | 路由：/mer/meishida/commission/*（商家 token，强制本店）
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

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

    /** 平台约束（只读）：商户只能查看上限，不能修改全局参数 */
    public function config()
    {
        $repo = app()->make(MeishidaCommissionConfigRepository::class);
        $keys = ['commission.max_rate', 'commission.max_fixed', 'commission.sales_min', 'commission.sales_max'];
        $items = [];
        foreach ($keys as $key) {
            $row = $repo->get($key);
            if (!$row) continue;
            $items[] = [
                'config_key' => $row['config_key'],
                'config_name' => $row['config_name'],
                'config_type' => $row['config_type'],
                'value' => $row['value'],
                'min_value' => $row['min_value'],
                'max_value' => $row['max_value'],
                'unit' => $row['unit'],
            ];
        }
        return app('json')->success($items);
    }

    public function poolLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['product_id', 'sku_unique', 'status', 'keyword']);
        $where['mer_id'] = (int)$this->request->merId();
        return app('json')->success($this->repository->poolList($where, (int)$page, (int)$limit));
    }

    public function poolDetail()
    {
        $poolId = (int)$this->request->param('pool_id', 0);
        return app('json')->success($this->repository->poolDetail($poolId, (int)$this->request->merId()));
    }

    public function poolSave()
    {
        $merId = (int)$this->request->merId();
        $data = $this->request->params([
            'pool_id', 'product_id', 'sku_unique', 'pool_type',
            'rate', 'fixed_amount', 'tier_json', 'tier', 'status', 'effective_from', 'effective_to'
        ]);
        $result = $this->repository->savePool($data, $merId, 0, false);
        $this->oplog('save', (int)$result['pool_id'], (string)($data['sku_unique'] ?? ''), $data);
        return app('json')->success($result, !empty($result['created']) ? '佣金池已创建' : '佣金池已更新');
    }

    public function poolToggle()
    {
        $merId = (int)$this->request->merId();
        $poolId = (int)$this->request->param('pool_id', 0);
        $status = (int)$this->request->param('status', 0);
        $this->repository->togglePool($poolId, $status, $merId);
        $this->oplog('toggle', $poolId, $status === 1 ? '启用' : '停用', ['status' => $status]);
        return app('json')->success('操作成功');
    }

    public function shareLst()
    {
        $merId = (int)$this->request->merId();
        $poolId = (int)$this->request->param('pool_id', 0);
        return app('json')->success($this->repository->shareList($poolId, $merId));
    }

    public function shareSave()
    {
        $merId = (int)$this->request->merId();
        $poolId = (int)$this->request->param('pool_id', 0);
        $shares = $this->request->param('shares', []);
        $result = $this->repository->saveShares($poolId, is_array($shares) ? $shares : [], $merId);
        $this->oplog('share', $poolId, '保存角色份额', $result);
        return app('json')->success($result, '角色份额已保存');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $merId = (int)$this->request->merId();
        app()->make(OperationLogRepository::class)->record(
            0,
            'mer' . $merId,
            'merchant_commission_pool',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
