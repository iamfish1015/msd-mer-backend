<?php
// +----------------------------------------------------------------------
// | 每食达二开：买家客服入口（D-547 / 阶段 8 J5）
// | 路由：/api/meishida/kefu/*（UserTokenMiddleware）
// | 说明：HTTP 通道，平台客服不依赖 WebSocket；离线也落 IM 日志。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\KefuRepository;
use crmeb\basic\BaseController;
use think\App;

class KefuController extends BaseController
{
    protected $repository;

    public function __construct(App $app, KefuRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function entry()
    {
        return app('json')->success($this->repository->buyerEntry(
            (int)$this->request->param('mer_id', 0)
        ));
    }

    public function history()
    {
        return app('json')->success($this->repository->buyerHistory(
            (int)$this->request->param('mer_id', 0),
            (int)$this->request->uid(),
            (int)$this->request->param('limit', 30)
        ));
    }

    public function sessions()
    {
        return app('json')->success($this->repository->buyerSessions(
            (int)$this->request->uid(),
            (int)$this->request->param('limit', 50)
        ));
    }

    public function phrases()
    {
        return app('json')->success($this->repository->buyerPhrases(
            (int)$this->request->param('mer_id', 0)
        ));
    }

    public function send()
    {
        return app('json')->success($this->repository->buyerSend(
            (int)$this->request->param('mer_id', 0),
            (int)$this->request->uid(),
            (string)$this->request->param('content', '')
        ));
    }
}
