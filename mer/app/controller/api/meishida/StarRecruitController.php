<?php
// +----------------------------------------------------------------------
// | 每食达：达人广场 · 招募闭环（商户端 + 达人端）
// | 前缀：/api/meishida/star-recruit
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaStarRecruitRepository;
use crmeb\basic\BaseController;
use think\App;

class StarRecruitController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaStarRecruitRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function uid(): int
    {
        return (int)$this->request->uid();
    }

    // ===== 商户端 =====

    public function publish()
    {
        return app('json')->success($this->repository->publish($this->uid(), $this->request->post()), '已提交，等待平台审核');
    }

    public function merchantLst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->merchantList($this->uid(), (int)$page, (int)$limit));
    }

    public function close()
    {
        $id = (int)$this->request->param('id', 0);
        if ($id <= 0) return app('json')->fail('缺少招募ID');
        return app('json')->success($this->repository->close($this->uid(), $id), '已关闭');
    }

    public function applyLst()
    {
        $id = (int)$this->request->param('recruit_id', 0);
        if ($id <= 0) return app('json')->fail('缺少招募ID');
        return app('json')->success($this->repository->applyList($this->uid(), $id));
    }

    public function selectStar()
    {
        $rid = (int)$this->request->param('recruit_id', 0);
        $aid = (int)$this->request->param('apply_id', 0);
        if ($rid <= 0 || $aid <= 0) return app('json')->fail('缺少参数');
        return app('json')->success($this->repository->select($this->uid(), $rid, $aid), '已选中该达人');
    }

    public function dealCreate()
    {
        return app('json')->success($this->repository->createDeal($this->uid(), $this->request->post()), '已提交成交，等待平台确认');
    }

    public function dealLst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->merchantDeals($this->uid(), (int)$page, (int)$limit));
    }

    // ===== 达人端 =====

    public function hall()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->openList($this->uid(), (int)$page, (int)$limit));
    }

    public function detail()
    {
        $id = (int)$this->request->param('id', 0);
        if ($id <= 0) return app('json')->fail('缺少招募ID');
        return app('json')->success($this->repository->detail($this->uid(), $id));
    }

    public function apply()
    {
        $id = (int)$this->request->param('recruit_id', 0);
        $msg = (string)$this->request->param('message', '');
        if ($id <= 0) return app('json')->fail('缺少招募ID');
        return app('json')->success($this->repository->apply($this->uid(), $id, $msg), '已报名');
    }

    public function myBoard()
    {
        return app('json')->success($this->repository->myBoard($this->uid()));
    }
}
