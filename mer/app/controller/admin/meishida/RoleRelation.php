<?php
// +----------------------------------------------------------------------
// | 每食达 P0-1：角色上下级关系（平台后台）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\RoleRelationRepository;

class RoleRelation extends BaseController
{
    protected $repository;

    public function __construct(App $app, RoleRelationRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['parent_uid', 'parent_role', 'child_role', 'relation_type', 'status']);
        return app('json')->success($this->repository->lst($where, (int)$page, (int)$limit));
    }

    public function tree()
    {
        $parentUid = (int)$this->request->param('parent_uid', 0);
        $parentRole = (string)$this->request->param('parent_role', 'platform');
        return app('json')->success(['list' => $this->repository->tree($parentUid, $parentRole)]);
    }

    public function save()
    {
        $data = $this->request->params([
            'parent_uid', 'parent_role', 'child_uid', 'child_role', 'relation_type',
            'source', 'effective_from', 'effective_to', 'remark'
        ]);
        return app('json')->success($this->repository->save($data));
    }

    public function delete($id)
    {
        $this->repository->remove((int)$id);
        return app('json')->success('已停用');
    }
}
