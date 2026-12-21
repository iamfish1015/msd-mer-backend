<?php
// +----------------------------------------------------------------------
// | 每食达二开：平台广告位管理（D-546 / J3）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\AdRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class Ad extends BaseController
{
    protected $repository;

    public function __construct(App $app, AdRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        return app('json')->success($this->repository->adminList(
            $this->request->params(['position', 'status'])
        ));
    }

    public function save()
    {
        $params = $this->request->params(['ad_id', 'position', 'title', 'image', 'link_type', 'link_value', 'start_time', 'end_time', 'sort', 'status']);
        $data = $this->repository->save($params);
        $this->oplog('save', (int)($data['ad_id'] ?? ($params['ad_id'] ?? 0)), (string)($params['title'] ?? ''), $params);
        return app('json')->success($data);
    }

    public function toggle()
    {
        $adId = (int)$this->request->param('ad_id', 0);
        $status = (int)$this->request->param('status', 0);
        $data = $this->repository->toggle($adId, $status);
        $this->oplog('toggle', $adId, $status === 1 ? '上架' : '下架', ['status' => $status]);
        return app('json')->success($data);
    }

    public function remove()
    {
        $adId = (int)$this->request->param('ad_id', 0);
        $data = $this->repository->delete($adId);
        $this->oplog('remove', $adId, '删除广告');
        return app('json')->success($data);
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'ad',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
