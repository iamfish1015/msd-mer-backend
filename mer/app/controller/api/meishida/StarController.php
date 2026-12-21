<?php
// +----------------------------------------------------------------------
// | 每食达：达人广场 C 端（刀1 认证与档案）
// | 路由前缀：/api/meishida/star
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaStarRepository;
use crmeb\basic\BaseController;
use think\App;

class StarController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaStarRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function uid(): int
    {
        return (int)$this->request->uid();
    }

    /** 提交/重提认证 */
    public function apply()
    {
        $data = $this->request->post();
        return app('json')->success($this->repository->apply($this->uid(), $data), '已提交，等待平台审核');
    }

    /** 我的达人状态 */
    public function my()
    {
        return app('json')->success($this->repository->my($this->uid()));
    }

    /** 达人公开档案 */
    public function detail()
    {
        $uid = (int)$this->request->param('uid', 0);
        if ($uid <= 0) return app('json')->fail('缺少达人 UID');
        return app('json')->success($this->repository->detail($uid));
    }

    /** 广场列表 */
    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $params = $this->request->params(['sort', 'region_code', 'category_id']);
        $params['page'] = $page;
        $params['limit'] = $limit;
        return app('json')->success($this->repository->lst($params));
    }

    /** 排行榜（visit 人气 / deal 成交） */
    public function rank()
    {
        $type = (string)$this->request->param('type', 'visit');
        $limit = (int)$this->request->param('limit', 20);
        return app('json')->success($this->repository->rank($type, $limit));
    }
}
