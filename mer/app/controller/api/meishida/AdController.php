<?php
// +----------------------------------------------------------------------
// | 每食达二开：C 端广告位（D-546 / J3）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\AdRepository;
use crmeb\basic\BaseController;
use think\App;

class AdController extends BaseController
{
    protected $repository;

    public function __construct(App $app, AdRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        return app('json')->success($this->repository->publicList(
            (string)$this->request->param('position', 'home_banner')
        ));
    }

    /**
     * A2：app 端只读接口 GET /api/meishida/ad/list?position=xxx（无需登录）
     * 返回启用的、排期内、按 sort 倒序的广告：ad_id/title/image/link_type/link_value/sort
     */
    public function list()
    {
        $position = (string)$this->request->param('position', 'home_banner');
        return app('json')->success($this->repository->publicList($position));
    }

    public function event()
    {
        return app('json')->success($this->repository->track(
            (int)$this->request->param('ad_id', 0),
            (string)$this->request->param('type', '')
        ));
    }
}
