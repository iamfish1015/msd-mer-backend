<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家认证接口（A2/D-428）
// | 全部路由挂 UserTokenMiddleware；mer_id 由 staff 绑定解析
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantCertRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantCertController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantCertRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function submit()
    {
        return app('json')->success($this->repository->submit((int)$this->request->uid(), $this->payload()));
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
        $materials = $this->request->param('materials', []);
        if (is_string($materials)) {
            $decoded = json_decode($materials, true);
            $materials = is_array($decoded) ? $decoded : [];
        }
        return [
            // scope-batch2：显式切店（可选；缺省 0 = 交给 resolveMerchantScope 的唯一店主店规则）
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'apply_level' => (int)$this->request->param('apply_level', 0),
            'subject_type' => (int)$this->request->param('subject_type', 0),
            'materials' => is_array($materials) ? $materials : [],
            'remark' => (string)$this->request->param('remark', ''),
        ];
    }
}
