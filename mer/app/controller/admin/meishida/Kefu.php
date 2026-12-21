<?php
// +----------------------------------------------------------------------
// | 每食达二开：平台客服工作台（D-547 / 阶段 8 J5）
// | 路由：/sys/meishida/kefu/*
// | V5（2026-12-17，v5-be）：
// |   - overview 增平台/商户待回、超时、阈值；session/lst 增 queue/overdue/阈值；
// |   - 新增 merchant/lst（商户下拉，权限节点 12540，SQL 随交付）；
// |   - history：平台队列默认置已读；商户队列默认只读监控（readonly=1 等价；mark_read=1 才置已读）；
// |   - reply：平台队列不变；商户队列默认拒代回（配置 msd_kefu_platform_reply_merchant=1 可放开）。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\KefuRepository;
use crmeb\basic\BaseController;
use think\App;

class Kefu extends BaseController
{
    protected $repository;

    public function __construct(App $app, KefuRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 解析 query 超时阈值覆盖（空/非法=0 → 走配置/默认 120） */
    private function thresholdParam(): int
    {
        $v = $this->request->param('overdue_threshold_minutes', '');
        if ($v === '' || $v === null) return 0;
        return (int)$v;
    }

    /** 解析布尔 query（1/true/yes/on 视为真；缺省/空=假） */
    private function boolParam(string $name): bool
    {
        $v = $this->request->param($name, null);
        if ($v === null || $v === '') return false;
        return in_array(strtolower(trim((string)$v)), ['1', 'true', 'yes', 'on'], true);
    }

    public function overview()
    {
        return app('json')->success($this->repository->overview($this->thresholdParam()));
    }

    public function serviceLst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->services(
            $this->request->params(['keyword']), $page, $limit
        ));
    }

    public function serviceEnable()
    {
        return app('json')->success($this->repository->enableService(
            (int)$this->request->param('mer_id', 0)
        ));
    }

    public function serviceToggle()
    {
        return app('json')->success($this->repository->toggleService(
            (int)$this->request->param('service_id', 0),
            (string)$this->request->param('field', ''),
            (int)$this->request->param('value', 0)
        ));
    }

    public function sessionLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['mer_id', 'keyword', 'only_unread', 'queue', 'overdue']);
        return app('json')->success($this->repository->sessions($where, $page, $limit, $this->thresholdParam(), ['actor' => KefuRepository::ACTOR_PLATFORM]));
    }

    /** V5：商户下拉（有客服会话的商户 + 未读/超时会话数）；data 为数组 */
    public function merchantLst()
    {
        $where = $this->request->params(['keyword']);
        return app('json')->success($this->repository->merchantList($where, $this->thresholdParam()));
    }

    public function sessionHistory()
    {
        [$page, $limit] = $this->getPage();
        $opts = ['actor' => KefuRepository::ACTOR_PLATFORM];
        if ($this->boolParam('readonly')) $opts['readonly'] = true;
        $markRead = $this->request->param('mark_read', null);
        if ($markRead !== null && $markRead !== '') {
            $opts['mark_read'] = $this->boolParam('mark_read');
        }
        return app('json')->success($this->repository->history(
            (int)$this->request->param('mer_id', 0),
            (int)$this->request->param('uid', 0),
            $page,
            $limit,
            $opts
        ));
    }

    public function sessionReply()
    {
        return app('json')->success($this->repository->reply(
            (int)$this->request->param('mer_id', 0),
            (int)$this->request->param('uid', 0),
            (string)$this->request->param('content', ''),
            (int)$this->request->param('service_id', 0),
            KefuRepository::ACTOR_PLATFORM
        ));
    }

    public function phraseLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['mer_id', 'keyword', 'status']);
        $where['mer_id'] = 0;
        return app('json')->success($this->repository->phrases($where, $page, $limit));
    }

    public function phraseSave()
    {
        return app('json')->success($this->repository->phraseSave(
            $this->request->params(['service_reply_id', 'keyword', 'content', 'status'])
        ));
    }

    public function phraseRemove()
    {
        return app('json')->success($this->repository->phraseRemove(
            (int)$this->request->param('service_reply_id', 0)
        ));
    }

    public function workload()
    {
        return app('json')->success($this->repository->workload(
            (int)$this->request->param('days', 7)
        ));
    }
}
