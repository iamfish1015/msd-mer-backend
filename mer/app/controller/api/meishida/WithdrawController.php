<?php
// +----------------------------------------------------------------------
// | 每食达二开：M3 用户提现（D-628）
// | 路由：/api/meishida/withdraw/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaWithdrawRepository;
use crmeb\basic\BaseController;
use think\App;

class WithdrawController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaWithdrawRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function config()
    {
        return app('json')->success($this->repository->configForUser((int)$this->request->uid()));
    }

    public function apply()
    {
        return app('json')->success('提现申请已提交', $this->repository->apply(
            (int)$this->request->uid(),
            (float)$this->request->param('amount', 0),
            (string)$this->request->param('account_type', 'wechat'),
            (string)$this->request->param('account_info', ''),
            (string)$this->request->param('remark', ''),
            (string)$this->request->param('source', 'reward')
        ));
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->userList((int)$this->request->uid(), (int)$page, (int)$limit));
    }

    public function cancel()
    {
        $this->repository->cancel((int)$this->request->uid(), (int)$this->request->param('withdraw_id', 0));
        return app('json')->success('已取消');
    }
}
