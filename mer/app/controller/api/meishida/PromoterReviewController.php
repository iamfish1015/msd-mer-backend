<?php
// +----------------------------------------------------------------------
// | 每食达二开：M1-6 推广奖励人工审核队列接口（D-578）
// | 路由前缀 meishida/review/promoter；白名单校验在仓库层
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\PromoterReviewRepository;
use crmeb\basic\BaseController;
use think\App;

class PromoterReviewController extends BaseController
{
    protected $repository;

    public function __construct(App $app, PromoterReviewRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function rewardList()
    {
        return app('json')->success($this->repository->rewards(
            (int)$this->request->uid(),
            $this->request->params(['status', 'page', 'limit', 'keyword'])
        ));
    }

    public function rewardAudit()
    {
        return app('json')->success($this->repository->audit(
            (int)$this->request->uid(),
            (int)$this->request->param('id', 0),
            (string)$this->request->param('action', ''),
            (string)$this->request->param('reason', '')
        ));
    }

    public function blacklist()
    {
        return app('json')->success($this->repository->blacklist(
            (int)$this->request->uid(),
            $this->request->params(['status', 'page', 'limit'])
        ));
    }

    public function blacklistAdd()
    {
        return app('json')->success($this->repository->blacklistAdd(
            (int)$this->request->uid(),
            (int)$this->request->param('target_type', 1),
            (string)$this->request->param('target_value', ''),
            (string)$this->request->param('reason', '')
        ));
    }

    public function blacklistToggle()
    {
        return app('json')->success($this->repository->blacklistToggle(
            (int)$this->request->uid(),
            (int)$this->request->param('id', 0),
            (int)$this->request->param('status', 1)
        ));
    }
}
