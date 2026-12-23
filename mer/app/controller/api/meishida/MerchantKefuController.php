<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家客服 HTTP 工作台（D-547 / 阶段 8 J5）
// | 路由：/api/meishida/merchant/kefu/*（买家 token + 商家员工绑定）
// | 说明：商家也可继续使用既有 /kefu 网页；本组接口供小程序/外部工作台。
// | V5（2026-12-17，v5-be）：
// |   - 权限：已绑定商户员工（主账号 role=1 + 员工 role=2）均可看列表/历史/常用语；
// |     **回复仅 role=1 店主**；role=2 只读员工回复 → “当前账号为只读员工，不能回复消息，请主账号处理”；
// |     role=2 打开 history/read **不修改商户侧未读**（readonly / no-op）；非员工仍抛 staff() 既有文案。
// |   - sessions 行带 buyer_name/overdue/wait_minutes/valid/can_reply；history 打开即已读（仅 role=1）；
// |   - 新增 read（role=1 置已读；role=2 no-op）；reply 成功后 service_unread=0。
// | V5.1 P0（2026-12-18，商户员工权限）：
// |   - 判定源由「role 二分」升级为「权限码」（role=1 店主天然全权，行为不变）：
// |       列表/历史/常用语=kefu.view；打开置已读=kefu.read；回复=kefu.reply（无码 HTTP 403）；
// |   - sessions.can_reply 由 kefu.reply 派生（不再恒 true / 不再恒 false）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\KefuRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use app\common\services\meishida\MerchantPermService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class MerchantKefuController extends BaseController
{
    protected $repository;

    public function __construct(App $app, KefuRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 员工绑定行。V5：允许已绑定商户员工（role=1 店主 / role=2 员工）；非员工拒绝；
     * 可选 mer_id 须为该商户员工（不传默认绑定商户）。
     */
    private function staff(): array
    {
        $uid = (int)$this->request->uid();
        $paramMerId = (int)$this->request->param('mer_id', 0);
        // scope-batch（2026-12-20）：scoped 解析（回话/回复都落解析出的店），不再猜第一行绑定
        $staff = app()->make(MerchantProductRepository::class)->scopedStaffRow($uid, $paramMerId > 0 ? $paramMerId : 0, false);
        if ((int)$staff['mer_id'] <= 0) throw new ValidateException('品牌未绑定');
        return $staff;
    }

    private function merId(): int
    {
        return (int)$this->staff()['mer_id'];
    }

    private function isOwner(array $staff): bool
    {
        return (int)$staff['role'] === 1 || (string)($staff['role_key'] ?? '') === 'owner';
    }

    /** V5.1 P0：按权限码判定（店主 canWithRow 恒 true；员工看 perms_json） */
    private function can(array $staff, string $code): bool
    {
        /** @var MerchantPermService $svc */
        $svc = app()->make(MerchantPermService::class);
        return $svc->canWithRow($staff, $code);
    }

    /** 无码 → HTTP 403（文案含「无此权限」关键词，兼容前端只读降级） */
    private function deny(string $code)
    {
        /** @var MerchantPermService $svc */
        $svc = app()->make(MerchantPermService::class);
        $payload = $svc->denyPayload($code);
        return app('json')->make(403, (string)$payload['msg'], $payload);
    }

    public function sessions()
    {
        [$page, $limit] = $this->getPage();
        $staff = $this->staff();
        if (!$this->can($staff, 'kefu.view')) return $this->deny('kefu.view');
        $where = $this->request->params(['keyword', 'only_unread']);
        $where['mer_id'] = (int)$staff['mer_id'];
        return app('json')->success($this->repository->sessions($where, $page, $limit, 0, [
            'actor' => KefuRepository::ACTOR_MERCHANT,
            'can_reply' => $this->can($staff, 'kefu.reply'),
        ]));
    }

    public function history()
    {
        [$page, $limit] = $this->getPage();
        $staff = $this->staff();
        if (!$this->can($staff, 'kefu.view')) return $this->deny('kefu.view');
        $opts = ['actor' => KefuRepository::ACTOR_MERCHANT];
        if (!$this->can($staff, 'kefu.read')) {
            // 无置已读权限：打开历史不清商户侧未读（避免“待回”被非回复人清掉）
            $opts['readonly'] = true;
        }
        return app('json')->success($this->decorate($this->repository->history(
            (int)$staff['mer_id'],
            (int)$this->request->param('uid', 0),
            $page,
            $limit,
            $opts
        )));
    }

    /** 2026-12-22：商户端也标出「AI 自动回复」消息（sender_type=ai + ai_label），与买家端口径一致 */
    private function decorate(array $res): array
    {
        try {
            if (!empty($res['list'])) {
                $res['list'] = app()->make(\app\common\repositories\meishida\KefuAutoReplyRepository::class)
                    ->decorateMessages((array)$res['list']);
            }
        } catch (\Throwable $e) {
        }
        return $res;
    }

    /** 显式置已读（kefu.read；无码 no-op，返回当前未读） */
    public function read()
    {
        $staff = $this->staff();
        if (!$this->can($staff, 'kefu.view')) return $this->deny('kefu.view');
        $merId = (int)$staff['mer_id'];
        $uid = (int)$this->request->param('uid', 0);
        if (!$this->can($staff, 'kefu.read')) {
            return app('json')->success([
                'mer_id' => $merId,
                'uid' => $uid,
                'unread' => $this->repository->sessionUnread($merId, $uid),
                'updated' => 0,
                'marked_read' => false,
                'readonly' => true,
            ]);
        }
        return app('json')->success($this->repository->markSessionRead($merId, $uid));
    }

    public function reply()
    {
        $staff = $this->staff();
        // V5.1 P0：回复由权限码 kefu.reply 决定（红线双闸之上）；无码 → 403
        if (!$this->can($staff, 'kefu.reply')) {
            return $this->deny('kefu.reply');
        }
        return app('json')->success($this->repository->reply(
            (int)$staff['mer_id'],
            (int)$this->request->param('uid', 0),
            (string)$this->request->param('content', ''),
            (int)$this->request->param('service_id', 0)
        ));
    }

    public function phrases()
    {
        $staff = $this->staff();
        if (!$this->can($staff, 'kefu.view')) return $this->deny('kefu.view');
        return app('json')->success($this->repository->merchantPhrases((int)$staff['mer_id']));
    }
}
