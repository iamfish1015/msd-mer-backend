<?php
// +----------------------------------------------------------------------
// | 每食达：商户后台店铺图集（D-583 P2-B）
// | 路由前缀：/mer/meishida/gallery
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\MerchantGalleryRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class Gallery extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantGalleryRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        return app('json')->success($this->repository->listByMer((int)$this->request->merId()));
    }

    public function save()
    {
        $data = $this->request->params(['gallery_id', 'image', 'title', 'type', 'sort', 'status']);
        $merId = (int)$this->request->merId();
        $result = $this->repository->saveByMer($merId, $data);
        $this->oplog($merId, 'save', (int)($result['gallery_id'] ?? 0), (string)($data['title'] ?? ''), $data);
        return app('json')->success($result);
    }

    public function remove()
    {
        $merId = (int)$this->request->merId();
        $id = (int)$this->request->param('gallery_id', 0);
        $result = $this->repository->removeByMer($merId, $id);
        $this->oplog($merId, 'remove', $id, '删除图集');
        return app('json')->success($result);
    }

    private function oplog(int $merId, string $action, int $targetId, string $remark = '', $after = null): void
    {
        app()->make(OperationLogRepository::class)->record(
            0,
            'mer' . $merId,
            'merchant_gallery',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
