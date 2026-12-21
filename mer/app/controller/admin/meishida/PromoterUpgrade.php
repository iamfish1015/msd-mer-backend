<?php
// +----------------------------------------------------------------------
// | 每食达 P0-4：推广员上级/升级分销员（平台后台）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\PromoterUpgradeRepository;

class PromoterUpgrade extends BaseController
{
    protected $repository;

    public function __construct(App $app, PromoterUpgradeRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword', 'parent_uid', 'upgraded']);
        return app('json')->success($this->repository->lst($where, (int)$page, (int)$limit));
    }

    public function parent()
    {
        $data = $this->request->params(['uid', 'parent_uid', 'parent_role']);
        return app('json')->success(
            $this->repository->setParent((int)($data['uid'] ?? 0), (int)($data['parent_uid'] ?? 0), (string)($data['parent_role'] ?? ''))
        );
    }

    public function upgrade()
    {
        $uid = (int)$this->request->param('uid', 0);
        $operatorUid = (int)($this->request->userInfo()['uid'] ?? 0);
        return app('json')->success($this->repository->upgrade($uid, $operatorUid));
    }
}
