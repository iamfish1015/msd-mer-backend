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
use app\common\services\meishida\MerchantPermService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Db;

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
        if (!$this->can('kefu.view')) return $this->deny('kefu.view');
        $merId = $this->merId();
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
            'can_toggle' => $this->can('kefu.reply'),
            'note' => '关闭后本品牌不再自动回复买家，买家消息仍会进入客服队列由人工回复；若已被熔断需平台解除。',
        ]);
    }

    /** POST toggle */
    public function toggle()
    {
        if (!$this->can('kefu.reply')) return $this->deny('kefu.reply');
        $merId = $this->merId();
        $enabled = (int)$this->request->param('enabled', 1) === 1;
        try {
            $state = $this->repo->setMerchantEnabled(
                $merId,
                $enabled,
                'merchant#' . (int)$this->request->merAdminId(),
                mb_substr(trim((string)$this->request->param('reason', '')), 0, 200)
            );
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
        return app('json')->success(['mer_id' => $merId, 'merchant' => $state]);
    }

    // ------------------------------------------------------------------

    /** 本店 mer_id（PC 商户 token；Request::merId() 取 MerchantTokenMiddleware 写入的 merchantId） */
    private function merId(): int
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) throw new ValidateException('品牌参数错误');
        return $merId;
    }

    /** PC 账号级别：0=主账号（店主）；与 Kefu.php::level() 同口径 */
    private function level(): int
    {
        $raw = $this->request->adminInfo();
        $a = is_array($raw) ? $raw : (is_object($raw) ? get_object_vars($raw) : []);
        if (array_key_exists('level', $a)) return (int)$a['level'];
        return (int)(Db::name('merchant_admin')->where('merchant_admin_id', (int)$this->request->adminId())->value('level') ?? 1);
    }

    /** 判权：与 Kefu.php 同口径（canPc；level>0 的 PC 子账号 fail-closed，返回 403） */
    private function can(string $code): bool
    {
        return app()->make(MerchantPermService::class)->canPc(['level' => $this->level(), 'mer_id' => $this->merId()], $code);
    }

    private function deny(string $code)
    {
        $payload = app()->make(MerchantPermService::class)->denyPayload($code);
        return app('json')->make(403, (string)$payload['msg'], $payload);
    }
}
