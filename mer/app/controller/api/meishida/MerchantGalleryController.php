<?php
// +----------------------------------------------------------------------
// | 每食达二开：店铺图集（D-577）
// | 商家：mine/save/remove；买家：buyerList
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantGalleryRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantGalleryController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantGalleryRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function mine()
    {
        return app('json')->success($this->repository->mine((int)$this->request->uid()));
    }

    public function save()
    {
        $data = $this->request->params(['gallery_id', 'image', 'title', 'type']);
        return app('json')->success($this->repository->save((int)$this->request->uid(), $data));
    }

    public function remove()
    {
        return app('json')->success($this->repository->remove(
            (int)$this->request->uid(),
            (int)$this->request->param('gallery_id', 0)
        ));
    }

    public function buyerList()
    {
        return app('json')->success($this->repository->buyerList(
            (int)$this->request->param('mer_id', 0)
        ));
    }
}
