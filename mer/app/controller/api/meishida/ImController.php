<?php
// +----------------------------------------------------------------------
// | 每食达：私信（达人 × 商户，招募上下文）
// | 前缀：/api/meishida/im
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaImRepository;
use crmeb\basic\BaseController;
use think\App;

class ImController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaImRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function uid(): int { return (int)$this->request->uid(); }

    public function open()
    {
        $rid = (int)$this->request->param('recruit_id', 0);
        if ($rid <= 0) return app('json')->fail('缺少招募ID');
        return app('json')->success($this->repository->open($this->uid(), $rid));
    }

    public function sessions()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->sessions($this->uid(), (int)$page, (int)$limit));
    }

    public function history()
    {
        $sid = (int)$this->request->param('session_id', 0);
        if ($sid <= 0) return app('json')->fail('缺少会话ID');
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->history($this->uid(), $sid, (int)$page, (int)$limit));
    }

    public function send()
    {
        $sid = (int)$this->request->param('session_id', 0);
        $content = (string)$this->request->param('content', '');
        if ($sid <= 0) return app('json')->fail('缺少会话ID');
        return app('json')->success($this->repository->send($this->uid(), $sid, $content), '已发送');
    }

    public function unread()
    {
        return app('json')->success(['unread' => $this->repository->unread($this->uid())]);
    }
}
