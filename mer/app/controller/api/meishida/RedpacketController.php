<?php
// +----------------------------------------------------------------------
// | 每食达二开：天天抽红包 R1（D-744）
// | 路由：/api/meishida/redpacket/{info,draw}
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaRedpacketRepository;
use crmeb\basic\BaseController;
use think\App;

class RedpacketController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaRedpacketRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function info()
    {
        return app('json')->success($this->repository->info((int)$this->request->uid()));
    }

    public function draw()
    {
        return app('json')->success($this->repository->draw((int)$this->request->uid()));
    }
}
