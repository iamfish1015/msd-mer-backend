<?php
// +----------------------------------------------------------------------
// | 每食达 P1-3：服务商工作台（小程序）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\ServiceProviderRepository;
use app\common\services\meishida\MeishidaRoleGuardService;
use crmeb\basic\BaseController;
use think\App;

class ServiceProviderController extends BaseController
{
    protected $repository;

    public function __construct(App $app, ServiceProviderRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function uid(): int
    {
        return (int)$this->request->uid();
    }

    private function deny(): ?array
    {
        return app()->make(MeishidaRoleGuardService::class)->deny($this->uid(), 'service_provider', '服务商');
    }

    public function overview()
    {
        if (($deny = $this->deny()) !== null) {
            return app('json')->fail('尚未开通服务商工作台', $deny);
        }
        return app('json')->success($this->repository->overview($this->uid()));
    }

    public function merchants()
    {
        if (($deny = $this->deny()) !== null) {
            return app('json')->fail('尚未开通服务商工作台', $deny);
        }
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->merchants($this->uid(), (int)$page, (int)$limit));
    }

    public function orders()
    {
        if (($deny = $this->deny()) !== null) {
            return app('json')->fail('尚未开通服务商工作台', $deny);
        }
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->orders($this->uid(), (int)$page, (int)$limit));
    }

    public function team()
    {
        if (($deny = $this->deny()) !== null) {
            return app('json')->fail('尚未开通服务商工作台', $deny);
        }
        return app('json')->success($this->repository->team($this->uid()));
    }

    public function bindings()
    {
        if (($deny = $this->deny()) !== null) {
            return app('json')->fail('尚未开通服务商工作台', $deny);
        }
        return app('json')->success($this->repository->bindings($this->uid()));
    }

    public function bind()
    {
        $distributorUid = (int)$this->request->param('distributor_uid', 0);
        $merId = (int)$this->request->param('mer_id', 0);
        return app('json')->success($this->repository->bind($this->uid(), $distributorUid, $merId));
    }

    /**
     * 角色9 P1-2：服务商拓展商户（提交申请 → 平台审核 → 写商户归属）
     * POST /api/meishida/service-provider/merchant-apply  { mer_id? | mer_name?, remark? }
     */
    public function merchantApplySave()
    {
        if (($deny = $this->deny()) !== null) {
            return app('json')->fail('尚未开通服务商工作台', $deny);
        }
        $data = $this->request->params(['mer_id', 'mer_name', 'remark']);
        return app('json')->success(
            $this->repository->merchantApplySave($this->uid(), $data),
            '已提交，待平台审核'
        );
    }

    /** 角色9 P1-2：我的拓展申请列表 GET /api/meishida/service-provider/merchant-applies */
    public function merchantApplies()
    {
        if (($deny = $this->deny()) !== null) {
            return app('json')->fail('尚未开通服务商工作台', $deny);
        }
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->merchantApplies($this->uid(), (int)$page, (int)$limit));
    }
}

