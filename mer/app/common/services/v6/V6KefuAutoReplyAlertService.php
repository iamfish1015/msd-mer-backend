<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 自动回复 · 费用告警（真推送：站内通知 + 企微机器人）
// +----------------------------------------------------------------------
// | Linf 拍板（2026-12-22）：「日消费 >100 元 → 告警给 Linf（必须真推送，不能只写日志）」。
// |
// | 渠道（与既有 AiBalanceService 同一套告警通道，不另造一套）：
// |   ① 平台站内通知 eb_meishida_notice（receiver_type=platform，收件人=超管 admin_id）；
// |      平台后台消息中心可见 + 未读角标 → 这是持久化的「真推送」，不是日志；
// |   ② 企业微信群机器人（配置 msd_ai_alert_webhook，与 AI 余额告警共用；空则只发站内）。
// |
// | 去重：同一天同一档位只推一次（Cache 24h + notice.dedupe_key 唯一键 双保险），失败不阻断主流程。
// | 阈值：msd_ai_kefu_daily_alert=100（元）/ msd_ai_kefu_token_alert=5000（tokens，可选档）。
// | 统计口径：今天 00:00 起 3 个客服 AI 任务（autoreply/suggest/summary）的 cost/tokens 合计。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\KefuAutoReplyRepository;
use think\facade\Cache;
use think\facade\Log;

class V6KefuAutoReplyAlertService
{
    const EVENT_KEY = 'kefu_ai_cost_alert';
    const CACHE_PREFIX = 'msd_kefu_ar_alert_';

    /** @var KefuAutoReplyRepository */
    private $repo;

    public function __construct(?KefuAutoReplyRepository $repo = null)
    {
        $this->repo = $repo ?: new KefuAutoReplyRepository();
    }

    /**
     * 检查今日费用/用量；超过阈值 → 真推送（站内 + 可选企微）。
     *
     * @param bool       $force 忽略去重（演练/首次接入用）
     * @param array|null $fake  演练用假数据（cost_cny/tokens/calls），null=读真实库
     * @return array{
     *   triggered:bool, level:string, cost_cny:float, tokens:int, calls:int,
     *   threshold_cost:float, threshold_token:int, notice_ids:array<int,int>,
     *   webhook:string, dedupe:bool, reason:string
     * }
     */
    public function checkDailyCost(bool $force = false, ?array $fake = null): array
    {
        $sw = $this->repo->switchState();
        $today = $fake !== null ? $fake : $this->repo->todayCost();
        $cost = round((float)($today['cost_cny'] ?? 0), 6);
        $tokens = (int)($today['tokens'] ?? 0);
        $calls = (int)($today['calls'] ?? 0);
        $costLimit = (float)($sw['daily_alert_cny'] ?? 100);
        $tokenLimit = (int)($sw['token_alert'] ?? 5000);

        $level = '';
        $title = '';
        $body = '';
        $when = date('Y-m-d H:i');

        if ($costLimit > 0 && $cost > $costLimit) {
            $level = 'cost';
            $title = '【AI客服自动回复·费用告警】今日已花 ¥' . number_format($cost, 2, '.', '');
            $body = '截至 ' . $when . '，客服 AI 今日消费 ¥' . number_format($cost, 2, '.', '')
                . '（阈值 ¥' . number_format($costLimit, 2, '.', '') . '，调用 ' . $calls . ' 次，tokens ' . $tokens . '）。'
                . '涉及任务：自动回复 / 话术推荐 / 会话摘要。'
                . '建议：到「客服工作台」核对自动回复量，必要时下调 msd_ai_kefu_rate_limit_hour 或临时关闭自动回复。';
        }

        if ($level === '') {
            return [
                'triggered' => false, 'level' => '', 'cost_cny' => $cost, 'tokens' => $tokens, 'calls' => $calls,
                'threshold_cost' => $costLimit, 'threshold_token' => $tokenLimit,
                'notice_ids' => [], 'webhook' => 'skipped', 'dedupe' => false, 'reason' => 'below_threshold',
            ];
        }

        // ---- 去重：同一天同一档位只推一次
        $dedupeKey = self::CACHE_PREFIX . $level . '_' . date('Ymd');
        if (!$force) {
            try {
                if (Cache::get($dedupeKey)) {
                    return [
                        'triggered' => false, 'level' => $level, 'cost_cny' => $cost, 'tokens' => $tokens, 'calls' => $calls,
                        'threshold_cost' => $costLimit, 'threshold_token' => $tokenLimit,
                        'notice_ids' => [], 'webhook' => 'skipped', 'dedupe' => true, 'reason' => 'dedupe_24h',
                    ];
                }
            } catch (\Throwable $e) {
            }
        }

        // ---- ① 平台站内通知（超管）
        $noticeIds = [];
        $admins = $this->repo->platformAdminIds();
        foreach ($admins as $adminId) {
            $id = $this->repo->notice(
                (int)$adminId,
                0,
                'system',
                $title,
                $body,
                '/v5/kefu/workbench',
                'platform',
                self::EVENT_KEY,
                'kefu_ai',
                date('Ymd'),
                'kefu_ai_cost:' . $level . ':' . date('Ymd') . ':' . (int)$adminId,
                2,
                ['level' => $level, 'cost_cny' => $cost, 'tokens' => $tokens, 'calls' => $calls, 'checked_at' => $when]
            );
            if ($id > 0) $noticeIds[] = $id;
        }

        // ---- ② 企微群机器人（可选；配置空则只发站内）
        $webhook = 'not_configured';
        $hook = $this->repo->alertWebhook();
        if ($hook !== '') {
            $webhook = $this->repo->postWebhook($hook, $title, $body) ? 'sent' : 'failed';
        }

        try {
            Cache::set($dedupeKey, 1, 86400);
        } catch (\Throwable $e) {
        }

        if (!$noticeIds) {
            $this->log('cost alert notice insert failed: ' . $title);
        }

        return [
            'triggered' => !empty($noticeIds) || $webhook === 'sent',
            'level' => $level,
            'cost_cny' => $cost,
            'tokens' => $tokens,
            'calls' => $calls,
            'threshold_cost' => $costLimit,
            'threshold_token' => $tokenLimit,
            'notice_ids' => $noticeIds,
            'webhook' => $webhook,
            'dedupe' => false,
            'reason' => !empty($noticeIds) ? 'pushed_notice' : ($webhook === 'sent' ? 'pushed_webhook' : 'no_channel'),
        ];
    }

    private function log(string $msg): void
    {
        try {
            Log::error('[v6kefu.autoreply.alert] ' . $msg);
        } catch (\Throwable $e) {
        }
    }
}
