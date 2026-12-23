<?php
// +----------------------------------------------------------------------
// | 每食达 · 商户端「AI 自动回复」自助开关
// +----------------------------------------------------------------------
// | 路由（/mer/meishida/kefu/ai/*，MerchantToken/Auth/Perm/Log 中间件）：
// |   GET  state    当前商户自动回复状态（是否开 / 是否熔断 / 24h 投诉 / 平台总闸）
// |   POST toggle   商户自己关/开自动回复（kefu.reply；熔断中不允许自行重开）
// |
// | 口径：商户关 = 本店「只建议」（AI 仍可在工作台给话术，但不自动发）；平台总闸/Kill Switch 优先。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\KefuAutoReplyRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use app\common\services\meishida\MerchantPermService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class KefuAiAutoReply extends BaseController
{
    /** @var KefuAutoReplyRepository */
    private $repo;

    public function __construct(App $app, KefuAutoReplyRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    /** GET state */
    public function state()
    {
        $staff = $this->staff();
        if (!$this->can($staff, 'kefu.view')) return $this->deny('kefu.view');
        $merId = (int)$staff['mer_id'];
        $sw = $this->repo->switchState();
        $m = $this->repo->merchantState($merId);
        return app('json')->success([
            'mer_id' => $merId,
            'merchant' => $m,
            'platform' => [
                'autoreply_enabled' => $sw['autoreply_enabled'],
                'kill_switch' => $sw['kill_switch'],
                'effective' => $sw['effective'],
            ],
            'complaint_24h' => $this->repo->complaints24h($merId),
            'can_toggle' => $this->can($staff, 'kefu.reply'),
            'note' => '关闭后本品牌不再自动回复买家，买家消息仍会进入客服队列由人工回复；若已被熔断需平台解除。',
        ]);
    }

    /** POST toggle */
    public function toggle()
    {
        $staff = $this->staff();
        if (!$this->can($staff, 'kefu.reply')) return $this->deny('kefu.reply');
        $merId = (int)$staff['mer_id'];
        $enabled = (int)$this->request->param('enabled', 1) === 1;
        try {
            $state = $this->repo->setMerchantEnabled(
                $merId,
                $enabled,
                'merchant#' . (int)$this->request->uid(),
                mb_substr(trim((string)$this->request->param('reason', '')), 0, 200)
            );
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
        return app('json')->success(['mer_id' => $merId, 'merchant' => $state]);
    }

    // ------------------------------------------------------------------

    private function staff(): array
    {
        $uid = (int)$this->request->uid();
        $staff = app()->make(MerchantProductRepository::class)->scopedStaffRow($uid, 0, false);
        if ((int)$staff['mer_id'] <= 0) throw new ValidateException('品牌未绑定');
        return $staff;
    }

    private function can(array $staff, string $code): bool
    {
        return app()->make(MerchantPermService::class)->canWithRow($staff, $code);
    }

    private function deny(string $code)
    {
        $payload = app()->make(MerchantPermService::class)->denyPayload($code);
        return app('json')->make(403, (string)$payload['msg'], $payload);
    }
}
