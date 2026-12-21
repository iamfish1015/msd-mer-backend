<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家后台客服会话（D-553 / 阶段 8 J11）
// | 路由：/mer/meishida/kefu/*
// | 说明：复用 J5 KefuRepository；商家 token 强制本店。
// | V5（2026-12-17，v5-be）：
// |   - 新增 overview（同 /mer/meishida/message/summary）；
// |   - sessions 行增 buyer_name/overdue/wait_minutes；history 打开即已读并返回 unread/marked_read；
// |   - reply 成功后 service_unread 清零；全部仅本 mer_id（token）。
// | V5.1 P0（2026-12-18，商户员工权限）：
// |   - **修 P0 隐患**：can_reply 不再硬编码 true，由权限码 kefu.reply 决定（店主天然通过）；
// |   - sessions/history/phrases/overview 需 kefu.view（overview 也接受 msg.view）；
// |   - history 打开置已读需 kefu.read：无此码 → 只读打开（不清未读，marked_read=false）；
// |   - reply 需 kefu.reply：无此码 → HTTP 403 + 文案含「无此权限」（不再让只读员工回买家消息）。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\KefuRepository;
use app\common\services\meishida\MerchantPermService;
use app\common\services\meishida\MessageSummaryService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Db;

class Kefu extends BaseController
{
    protected $repository;

    public function __construct(App $app, KefuRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 本店 mer_id（强制 token 所属商户；0 视为异常） */
    private function merId(): int
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) throw new ValidateException('商户参数错误');
        return $merId;
    }

    /** PC 账号级别：0=主账号（店主） */
    private function level(): int
    {
        $raw = $this->request->adminInfo();
        $a = is_array($raw) ? $raw : (is_object($raw) ? get_object_vars($raw) : []);
        if (array_key_exists('level', $a)) return (int)$a['level'];
        return (int)(Db::name('merchant_admin')->where('merchant_admin_id', (int)$this->request->adminId())->value('level') ?? 1);
    }

    private function can(string $code): bool
    {
        /** @var MerchantPermService $svc */
        $svc = app()->make(MerchantPermService::class);
        return $svc->canPc(['level' => $this->level(), 'mer_id' => $this->merId()], $code);
    }

    /** 无权限 → HTTP 403 + 结构化错误（文案含「无此权限」关键词） */
    private function deny(string $code)
    {
        /** @var MerchantPermService $svc */
        $svc = app()->make(MerchantPermService::class);
        $payload = $svc->denyPayload($code);
        return app('json')->make(403, (string)$payload['msg'], $payload);
    }

    /** 本店消息汇总（与 /mer/meishida/message/summary 同结构；二选一，两者都可用） */
    public function overview()
    {
        if (!$this->can('kefu.view') && !$this->can('msg.view')) return $this->deny('msg.view');
        return app('json')->success(app()->make(MessageSummaryService::class)->merchantPc($this->merId()));
    }

    public function sessions()
    {
        if (!$this->can('kefu.view')) return $this->deny('kefu.view');
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword', 'only_unread']);
        $where['mer_id'] = $this->merId();
        // V5.1 P0：can_reply 由权限码 kefu.reply 决定（店主天然通过；只读员工 false）
        return app('json')->success($this->repository->sessions($where, $page, $limit, 0, [
            'actor' => KefuRepository::ACTOR_MERCHANT,
            'can_reply' => $this->can('kefu.reply'),
        ]));
    }

    public function history()
    {
        if (!$this->can('kefu.view')) return $this->deny('kefu.view');
        [$page, $limit] = $this->getPage();
        $opts = ['actor' => KefuRepository::ACTOR_MERCHANT];
        // V5.1 P0：打开即已读需 kefu.read；无此码 → 只读打开，不清商户侧未读
        if (!$this->can('kefu.read')) {
            $opts['readonly'] = true;
        }
        return app('json')->success($this->repository->history(
            $this->merId(),
            (int)$this->request->param('uid', 0),
            $page,
            $limit,
            $opts
        ));
    }

    public function reply()
    {
        if (!$this->can('kefu.reply')) return $this->deny('kefu.reply');
        return app('json')->success($this->repository->reply(
            $this->merId(),
            (int)$this->request->param('uid', 0),
            (string)$this->request->param('content', '')
        ));
    }

    public function phrases()
    {
        if (!$this->can('kefu.view')) return $this->deny('kefu.view');
        return app('json')->success($this->repository->merchantPhrases($this->merId()));
    }
}
