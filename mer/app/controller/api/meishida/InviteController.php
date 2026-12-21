<?php
// +----------------------------------------------------------------------
// | 每食达二开：G6 邀请码绑定 / 我的邀请 / 我的客户（D-517）
// | 路由：/api/meishida/invite/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaInviteRepository;
use crmeb\basic\BaseController;
use think\App;

class InviteController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaInviteRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 校验邀请码（不绑定） */
    public function check()
    {
        $code = trim((string)$this->request->param('code', ''));
        return app('json')->success($this->repository->checkCode($code));
    }

    /** 绑定邀请码 */
    public function bind()
    {
        $code = trim((string)$this->request->param('code', ''));
        return app('json')->success('绑定成功', $this->repository->bind((int)$this->request->uid(), $code));
    }

    /** 绑定平台业务员推广码（D-568：扫码落地页专用，只接受 platform 类型） */
    public function bindPlatform()
    {
        $code = trim((string)$this->request->param('code', ''));
        return app('json')->success('绑定成功', $this->repository->bindPlatform((int)$this->request->uid(), $code));
    }

    /** 我的邀请（码 / 邀请数 / 邀请人 / 奖励状态） */
    public function my()
    {
        return app('json')->success($this->repository->my((int)$this->request->uid()));
    }

    /** 我的客户（业务员） */
    public function team()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->team((int)$this->request->uid(), $page, $limit));
    }
}
