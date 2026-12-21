<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家入驻申请接口（B5/D-426）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantApplyRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantApplyController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantApplyRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function create()
    {
        return app('json')->success($this->repository->create((int)$this->request->uid(), $this->payload()));
    }

    public function update($id)
    {
        return app('json')->success($this->repository->update((int)$this->request->uid(), (int)$id, $this->payload()));
    }

    public function mine()
    {
        return app('json')->success($this->repository->mine((int)$this->request->uid()));
    }

    public function detail($id)
    {
        return app('json')->success($this->repository->detail((int)$this->request->uid(), (int)$id));
    }

    private function payload(): array
    {
        return $this->request->params([
            'phone', 'mer_name', 'name', 'images', 'merchant_category_id', 'mer_type_id',
            'circle_id', 'business_id', 'platform_category', 'mer_product_type',
            'subject_type', 'apply_level', 'license_no', 'address', 'docs', 'remark',
        ]);
    }
}
