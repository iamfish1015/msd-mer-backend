<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「AI 自动回复」控制台（开关 / 熔断 / 投诉 / 状态）
// +----------------------------------------------------------------------
// | 接口（全部挂 /v6/api，权限沿用既有客服码，不新增权限码）：
// |   GET  kefu/ai/autoreply/state            平台总闸 + Kill Switch + 今日费用 + 24h 尝试统计（kefu.view）
// |   GET  kefu/ai/autoreply/merchants        单商户开关/熔断列表（kefu.view）
// |   POST kefu/ai/autoreply/switch           平台总闸 / Kill Switch（仅超管）/ 单商户开关（kefu.reply）
// |   POST kefu/ai/autoreply/complaint        运营标记「这条 AI 回复被投诉」（kefu.reply）
// |   POST kefu/ai/autoreply/reset-circuit    平台解除单商户熔断（kefu.reply）
// |
// | 红线：Kill Switch 与平台总闸只有超管能改；单商户关（含平台客服队列 mer_id=0）运营可改。
// | 控制器只做：收参 → Service/Repository → 统一信封 + 审计，不含业务 SQL。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\repositories\meishida\KefuAutoReplyRepository;
use app\common\services\v6\V6KefuAutoReplyService;
use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6RestSupport;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class KefuAutoReply extends BaseController
{
    /** @var V6KefuAutoReplyService */
    private $svc;
    /** @var KefuAutoReplyRepository */
    private $repo;

    public function __construct(App $app, V6KefuAutoReplyService $svc, KefuAutoReplyRepository $repo)
    {
        parent::__construct($app);
        $this->svc = $svc;
        $this->repo = $repo;
    }

    /** GET kefu/ai/autoreply/state */
    public function state()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        $data = $this->svc->state($merId);
        $data['platform_switch_key'] = 'msd_ai_kefu_autoreply_enabled';
        $data['kill_switch_key'] = 'msd_ai_kefu_kill_switch';
        $this->trace('v6/kefu/ai/autoreply/state', ['mer_id' => $merId]);
        return V6Support::ok($data);
    }

    /** GET kefu/ai/autoreply/merchants */
    public function merchants()
    {
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $keyword = trim((string)$this->request->param('keyword', ''));
        $res = $this->repo->merchantList($page, $pageSize, $keyword);
        $this->trace('v6/kefu/ai/autoreply/merchants', ['page' => $page, 'pageSize' => $pageSize]);
        return V6Support::ok(V6Support::pageEnvelope($res['list'], (int)$res['total'], $page, $pageSize));
    }

    /** POST kefu/ai/autoreply/switch */
    public function switch()
    {
        $scope = trim((string)$this->request->param('scope', 'platform'));
        $admin = $this->adminInfo();
        $isSuper = V6PlatformPermService::isSuper($admin);
        $requestId = (string)$this->request->param('request_id', '');
        $reason = mb_substr(trim((string)$this->request->param('reason', '')), 0, 200);
        $operator = (string)($admin['account'] ?? ('admin#' . (int)($admin['admin_id'] ?? 0)));

        if ($scope === 'platform' || $scope === 'kill') {
            if (!$isSuper) {
                return V6Support::permDenied('kefu.autoreply.switch', '平台总闸与 Kill Switch 只有超管能改');
            }
            if ($scope === 'platform') {
                $enabled = (int)$this->request->param('enabled', 1) === 1;
                $this->repo->setCfg('msd_ai_kefu_autoreply_enabled', $enabled ? '1' : '0');
                $this->audit('kefu.autoreply.platform_switch', ['enabled' => $enabled], $operator, $requestId);
                return V6Support::ok(['scope' => 'platform', 'enabled' => $enabled, 'state' => $this->repo->switchState(), 'effective_within_s' => 10]);
            }
            $kill = (int)$this->request->param('kill', 1) === 1;
            $this->repo->setCfg('msd_ai_kefu_kill_switch', $kill ? '1' : '0');
            $this->audit('kefu.autoreply.kill_switch', ['kill' => $kill], $operator, $requestId);
            return V6Support::ok(['scope' => 'kill', 'kill' => $kill, 'state' => $this->repo->switchState(), 'effective_within_s' => 10]);
        }

        if ($scope === 'merchant') {
            $merId = (int)$this->request->param('mer_id', -1);
            if ($merId < 0) {
                return V6Support::err(400, 'PARAM_INVALID', '请传 mer_id（0=平台客服队列）');
            }
            $enabled = (int)$this->request->param('enabled', 1) === 1;
            try {
                $state = $this->repo->setMerchantEnabled($merId, $enabled, $operator, $reason);
            } catch (\Throwable $e) {
                return V6Support::err(409, 'CIRCUIT_OPEN', $e->getMessage());
            }
            $this->audit('kefu.autoreply.merchant_switch', ['mer_id' => $merId, 'enabled' => $enabled, 'reason' => $reason], $operator, $requestId);
            return V6Support::ok(['scope' => 'merchant', 'merchant' => $state]);
        }

        return V6Support::err(400, 'PARAM_INVALID', 'scope 只支持 platform / kill / merchant');
    }

    /** POST kefu/ai/autoreply/complaint */
    public function complaint()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        $uid = $this->uidFromSession();
        if ($uid <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '请传 session_id（品牌编号:买家用户号）');
        }
        $aiReplyId = (int)$this->request->param('ai_reply_id', 0);
        $aiLogId = (int)$this->request->param('ai_log_id', 0);
        $reason = mb_substr(trim((string)$this->request->param('reason', '')), 0, 255);
        $admin = $this->adminInfo();
        $operator = (string)($admin['account'] ?? ('admin#' . (int)($admin['admin_id'] ?? 0)));
        $res = $this->svc->complaint($merId, $uid, $aiReplyId, $aiLogId, $reason, 'platform', $operator);
        $this->audit('kefu.autoreply.complaint', ['mer_id' => $merId, 'uid' => $uid, 'ai_log_id' => $aiLogId, 'reason' => $reason], $operator, (string)$this->request->param('request_id', ''));
        return V6Support::ok($res);
    }

    /** POST kefu/ai/autoreply/reset-circuit */
    public function resetCircuit()
    {
        $merId = (int)$this->request->param('mer_id', -1);
        if ($merId < 0) {
            return V6Support::err(400, 'PARAM_INVALID', '请传 mer_id');
        }
        $state = $this->svc->resetCircuit($merId);
        $this->audit('kefu.autoreply.reset_circuit', ['mer_id' => $merId], (string)($this->adminInfo()['account'] ?? ''), (string)$this->request->param('request_id', ''));
        return V6Support::ok(['mer_id' => $merId, 'merchant' => $state]);
    }

    // ------------------------------------------------------------------

    private function uidFromSession(): int
    {
        $uid = (int)$this->request->param('uid', 0);
        if ($uid > 0) return $uid;
        $sid = trim((string)$this->request->param('session_id', ''));
        if ($sid !== '' && strpos($sid, ':') !== false) {
            $parts = explode(':', $sid, 2);
            return (int)$parts[1];
        }
        return $sid !== '' ? (int)$sid : 0;
    }

    private function adminInfo(): array
    {
        try {
            $a = $this->request->adminInfo();
            return is_array($a) ? $a : (array)$a;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function audit(string $action, array $after, string $operator, string $requestId): void
    {
        try {
            $admin = $this->adminInfo();
            V6RestSupport::audit($action, V6RestSupport::auditCtx($admin, (int)($admin['admin_id'] ?? 0)), [
                'target' => ['type' => 'kefu_ai_autoreply', 'id' => (string)($after['mer_id'] ?? 0)],
                'after' => $after,
                'operator' => $operator,
                'request_id' => $requestId,
                'remark' => 'AI 自动回复开关/熔断操作',
            ]);
        } catch (\Throwable $e) {
        }
    }

    private function trace(string $api, array $ctx): void
    {
        try {
            Log::info('[v6kefu.autoreply] ' . $api, array_merge([
                'http' => 200,
                'admin_id' => (int)($this->adminInfo()['admin_id'] ?? 0),
                'at' => date('Y-m-d H:i:s'),
            ], $ctx));
        } catch (\Throwable $e) {
        }
    }
}
