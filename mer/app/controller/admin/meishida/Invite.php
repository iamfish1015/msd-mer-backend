<?php
// +----------------------------------------------------------------------
// | 每食达二开：G6 平台邀请码管理（D-517）
// | 路由：/sys/meishida/invite/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaInviteRepository;
use crmeb\basic\BaseController;
use think\App;

class Invite extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaInviteRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['mer_id', 'staff_uid', 'status', 'keyword']);
        return app('json')->success($this->repository->listCodes($where, $page, $limit));
    }

    public function save()
    {
        $data = $this->request->params(['code', 'staff_uid', 'mer_id', 'max_uses', 'start_time', 'end_time']);
        $ret = $this->repository->createCode((int)($data['staff_uid'] ?? 0), (int)($data['mer_id'] ?? 0), $data, 'admin');
        return app('json')->success($ret, '邀请码已创建');
    }

    public function toggle()
    {
        $codeId = (int)$this->request->param('code_id');
        $status = (int)$this->request->param('status');
        $this->repository->toggleCode($codeId, $status, 0);
        return app('json')->success('操作成功');
    }

    public function records()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['mer_id', 'staff_uid', 'reward_status']);
        return app('json')->success($this->repository->records($where, $page, $limit));
    }
}
