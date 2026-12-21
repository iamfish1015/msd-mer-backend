<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI「自动回复全开放」· 业务编排
// +----------------------------------------------------------------------
// | Linf 拍板（2026-12-22 01:2x）：「自动回复：开，全开放，不要跑灰度」「买家端要看到「AI 回的」」。
// |
// | 一条买家消息进来后的完整链路（任何一步失败 → 转人工，绝不发错）：
// |   ① 平台总闸 msd_ai_kefu_autoreply_enabled（默认 1）+ Kill Switch msd_ai_kefu_kill_switch（10 秒生效）
// |   ② 单商户开关 + 熔断状态（24h 投诉 >=2 → 自动降为只建议；投诉过的会话 24h 内不自动回）
// |   ③ 防重：买家这条消息之后已有人回过 → 不重复回；同会话 60 秒冷却；单商户每小时配额
// |   ④ 8 类白名单意图识别（V6KefuAutoReplyIntent，纯规则）：不命中 → 转人工（不花 token）
// |   ⑤ 选「安全话术」（知识库，且本身不含价格/时效承诺/敏感词）+ 调模型（V6KefuAutoReplyGateway）
// |   ⑥ 三道闸（价格 / 时效 / 敏感词）+ 质量闸（V6KefuAutoReplyGate）：任一不过 → 转人工
// |   ⑦ 通过 → 作为「AI 自动回复」发出（ImMessageService::aiReply），买家端接口带 sender_type=ai
// |   ⑧ 落流水（发了/拦了/转人工）+ 费用告警检查（日消费 >100 元 → 站内通知 + 企微机器人真推送）
// |
// | 红线：
// |   · 自动回复**只发 8 类简单问题**；价格/时效/承诺/敏感词一律不发；
// |   · 不编事实：模型只能改写知识库安全话术，资料不足 → 空 → 转人工；
// |   · 买家端永远看得到「AI 自动回复」标识（sender_type=ai + 站内消息标题）；
// |   · 任何异常都不阻断买家发消息/人工回复主流程（最深一层 try/catch 收口）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\KefuAutoReplyRepository;
use app\common\repositories\meishida\KefuKbRepository;
use app\common\services\meishida\ImMessageService;
use app\common\services\v6\ai\V6KefuAutoReplyGate;
use app\common\services\v6\ai\V6KefuAutoReplyGateway;
use app\common\services\v6\ai\V6KefuAutoReplyIntent;
use app\common\services\v6\ai\V6KefuAiPolicy;
use think\facade\Log;

class V6KefuAutoReplyService
{
    const AI_LABEL = 'AI 自动回复';

    /** 上下文最多带几条给模型（只用于理解语气） */
    const CONTEXT_LIMIT = 6;

    /** @var KefuAutoReplyRepository */
    private $repo;
    /** @var V6KefuAutoReplyGateway|null */
    private $gw;
    /** @var KefuKbRepository|null */
    private $kb;
    /** @var V6KefuAutoReplyAlertService|null */
    private $alert;

    public function __construct(
        ?KefuAutoReplyRepository $repo = null,
        ?V6KefuAutoReplyGateway $gw = null,
        ?KefuKbRepository $kb = null,
        ?V6KefuAutoReplyAlertService $alert = null
    ) {
        $this->repo = $repo ?: new KefuAutoReplyRepository();
        $this->gw = $gw;
        $this->kb = $kb;
        $this->alert = $alert;
    }

    private function gateway(): V6KefuAutoReplyGateway
    {
        if (!$this->gw) $this->gw = new V6KefuAutoReplyGateway();
        return $this->gw;
    }

    private function kbRepo(): KefuKbRepository
    {
        if (!$this->kb) $this->kb = new KefuKbRepository();
        return $this->kb;
    }

    private function alertSvc(): V6KefuAutoReplyAlertService
    {
        if (!$this->alert) $this->alert = new V6KefuAutoReplyAlertService($this->repo);
        return $this->alert;
    }

    /** 开关/商户状态/今日统计（平台后台与探针共用） */
    public function state(int $merId = 0): array
    {
        $sw = $this->repo->switchState();
        $m = $this->repo->merchantState(max(0, $merId));
        return [
            'platform' => $sw,
            'merchant' => $m,
            'today' => $this->repo->todayCost(),
            'attempts_24h' => $this->repo->attemptsStats(24),
            'intents' => $this->intentCatalog(),
            'ai_label' => self::AI_LABEL,
        ];
    }

    /** 8 类白名单目录（前端/文档展示） */
    public function intentCatalog(): array
    {
        $out = [];
        foreach (V6KefuAutoReplyIntent::INTENTS as $key => $def) {
            $out[] = ['key' => $key, 'label' => (string)$def['label'], 'category' => (string)$def['category']];
        }
        return $out;
    }

    // ==================================================================
    // 主链路：买家发消息后由队列任务调用
    // ==================================================================

    /**
     * 处理一条买家消息（发消息后异步调用；不抛异常）。
     *
     * @param array $p mer_id / uid / buyer_log_id / content / dry_run(bool)
     * @return array 统一结果（probe/日志/后台排查共用）
     */
    public function handleBuyerMessage(array $p): array
    {
        $merId = (int)($p['mer_id'] ?? 0);
        $uid = (int)($p['uid'] ?? 0);
        $buyerLogId = (int)($p['buyer_log_id'] ?? 0);
        $content = (string)($p['content'] ?? '');
        $dryRun = !empty($p['dry_run']);
        $base = [
            'mer_id' => $merId, 'uid' => $uid, 'buyer_log_id' => $buyerLogId,
            'sent' => false, 'status' => '', 'reason' => '', 'intent' => '', 'intent_text' => '',
            'reply' => '', 'gate' => null, 'ai_log_id' => 0, 'ai_reply_id' => 0,
            'trace_id' => '', 'cost_cny' => 0.0, 'tokens_in' => 0, 'tokens_out' => 0, 'dry_run' => $dryRun,
        ];
        try {
            if ($uid <= 0 || $buyerLogId <= 0 || trim($content) === '') {
                return array_merge($base, ['status' => 'skipped', 'reason' => 'invalid_args']);
            }

            // ---------- ① 平台总闸 + Kill Switch（直查库，10 秒内生效）
            $sw = $this->repo->switchState();
            if ($sw['kill_switch']) {
                return $this->finish($base, $this->repo, 'skipped', 'kill_switch', $merId, $uid, $buyerLogId);
            }
            if (!$sw['autoreply_enabled']) {
                return $this->finish($base, $this->repo, 'skipped', 'platform_off', $merId, $uid, $buyerLogId);
            }
            if (!$sw['gateway_enabled'] || !$sw['ai_enabled']) {
                return $this->finish($base, $this->repo, 'skipped', 'ai_off', $merId, $uid, $buyerLogId);
            }

            // ---------- ② 单商户开关 + 熔断
            $mState = $this->repo->merchantState($merId);
            if ((int)$mState['circuit_open'] === 1) {
                return $this->finish($base, $this->repo, 'handoff', 'circuit_open', $merId, $uid, $buyerLogId);
            }
            if ((int)$mState['autoreply_enabled'] !== 1 || (string)$mState['mode'] !== 'auto') {
                return $this->finish($base, $this->repo, 'handoff', 'merchant_off', $merId, $uid, $buyerLogId);
            }
            // 投诉即转人工：该会话 24h 内有投诉 → 不再自动回
            if ($this->repo->sessionComplaint24h($merId, $uid) > 0) {
                return $this->finish($base, $this->repo, 'handoff', 'session_complaint', $merId, $uid, $buyerLogId);
            }

            // ---------- ③ 防重 / 频控
            $latest = $this->repo->latestMessageId($merId, $uid);
            if ($latest > $buyerLogId) {
                return array_merge($base, ['status' => 'skipped', 'reason' => 'already_replied']);
            }
            if ($this->repo->sessionCooling($merId, $uid)) {
                return $this->finish($base, $this->repo, 'skipped', 'session_cooldown', $merId, $uid, $buyerLogId);
            }
            $hourLimit = max(1, (int)$sw['rate_limit_hour']);
            if ($this->repo->hourCount($merId) >= $hourLimit) {
                return $this->finish($base, $this->repo, 'skipped', 'merchant_hour_limit', $merId, $uid, $buyerLogId);
            }

            // ---------- ④ 8 类白名单意图
            $clean = V6KefuAiPolicy::plain(V6KefuAiPolicy::scrub($content));
            $intent = V6KefuAutoReplyIntent::classify($clean);
            $base['intent'] = (string)$intent['intent'];
            $base['intent_text'] = (string)$intent['label'];
            if (empty($intent['ok'])) {
                return $this->finish($base, $this->repo, 'handoff', 'not_whitelist:' . (string)$intent['reason'], $merId, $uid, $buyerLogId, '', $clean);
            }

            // ---------- ⑤ 安全话术（知识库）+ 模型
            $facts = $this->factsForIntent((string)$intent['intent'], $clean);
            if (!$facts) {
                return $this->finish($base, $this->repo, 'handoff', 'no_safe_fact', $merId, $uid, $buyerLogId, '', $clean);
            }
            $recent = [];
            foreach (array_slice($this->repo->recentMessages($merId, $uid, self::CONTEXT_LIMIT), 0, -1) as $m) {
                $recent[] = ((string)$m['role'] === 'service' ? '客服：' : '买家：') . V6KefuAiPolicy::cut((string)$m['content'], 80);
            }
            $input = [
                'intent' => (string)$intent['intent'],
                'buyer_message' => V6KefuAiPolicy::cut($clean, 120),
                'facts' => $facts,
                'merchant_name' => $this->repo->merchantName($merId),
                'recent' => $recent,
            ];
            $ctx = [
                'subject_type' => 'buyer',
                'subject_id' => (string)$uid,
                'role' => 'buyer',
                'principal_key' => 'buyer:' . $uid,
                'principal_account' => '',
                'biz_type' => 'kefu_autoreply',
                'biz_id' => $buyerLogId,
                'request_id' => 'kefu_ar_' . $buyerLogId,
            ];
            $env = $this->gateway()->generate($input, $ctx);
            $meta = (array)($env['meta'] ?? []);
            $base['trace_id'] = (string)($meta['trace_id'] ?? '');
            $base['tokens_in'] = (int)($meta['tokens_in'] ?? 0);
            $base['tokens_out'] = (int)($meta['tokens_out'] ?? 0);
            $base['cost_cny'] = round((float)($meta['cost_cny'] ?? 0), 6);
            if (empty($env['ok'])) {
                $code = V6KefuAutoReplyGateway::degradeCode($env);
                return $this->finish($base, $this->repo, 'failed', $code !== '' ? $code : 'ai_unavailable', $merId, $uid, $buyerLogId, '', $clean);
            }
            $data = (array)($env['data'] ?? []);
            $reply = trim((string)($data['reply'] ?? ''));
            $base['reply'] = $reply;

            // ---------- ⑥ 三道闸 + 质量闸
            $gate = V6KefuAutoReplyGate::check($reply, [
                'intent' => (string)$intent['intent'],
                'expected_intent' => (string)($data['intent'] ?? ''),
                'confidence' => (float)($data['confidence'] ?? 0),
                'basis' => (string)($data['basis'] ?? 'kb'),
            ]);
            $base['gate'] = $gate;
            if (empty($gate['pass'])) {
                $reason = 'gate:' . implode('+', (array)$gate['reasons']);
                return $this->finish($base, $this->repo, 'blocked', $reason, $merId, $uid, $buyerLogId, $reply, $clean, $gate);
            }

            // ---------- ⑦ 发送（dry_run 只演练不落消息）
            $aiLogId = 0;
            if (!$dryRun) {
                $send = app()->make(ImMessageService::class)->aiReply(
                    $merId,
                    $uid,
                    $reply,
                    (string)$intent['intent'],
                    (string)$intent['label'],
                    (string)$base['trace_id']
                );
                if (empty($send['sent'])) {
                    return $this->finish($base, $this->repo, 'failed', 'send_failed:' . (string)($send['reason'] ?? ''), $merId, $uid, $buyerLogId, $reply, $clean, $gate);
                }
                $aiLogId = (int)($send['log_id'] ?? 0);
                $base['ai_log_id'] = $aiLogId;
                $base['sent'] = true;
            }

            // ---------- ⑧ 落流水 + 冷却 + 告警
            $base['status'] = $dryRun ? 'dry_run' : 'sent';
            $base['reason'] = $dryRun ? 'dry_run' : 'sent';
            if (!$dryRun) {
                $aiReplyId = $this->repo->record(array_merge($this->recordBase($base, $merId, $uid, $buyerLogId, $clean, $gate), [
                    'ai_log_id' => $aiLogId,
                    'status' => 'sent',
                    'block_reason' => 'sent',
                ]));
                $base['ai_reply_id'] = $aiReplyId;
                $this->repo->markSessionCooling($merId, $uid, 60);
                $this->repo->hourIncr($merId);
                try {
                    $this->alertSvc()->checkDailyCost();
                } catch (\Throwable $e) {
                    $this->log('alert fail: ' . $e->getMessage());
                }
            }
            return $base;
        } catch (\Throwable $e) {
            $this->log('handle fail: ' . $e->getMessage());
            try {
                $this->repo->record($this->recordBase($base, $merId, $uid, $buyerLogId, '', ['label' => 'internal_error', 'reasons' => ['internal_error'], 'detail' => []]));
            } catch (\Throwable $ignore) {
            }
            return array_merge($base, ['status' => 'failed', 'reason' => 'internal_error']);
        }
    }

    /**
     * 影子回放：只判定+生成+过闸，**不发送、不落消息**。
     * 用于上线前 100 条真实会话验证「不可发率 / 承诺类错误」。
     */
    public function shadowEvaluate(array $p): array
    {
        $merId = (int)($p['mer_id'] ?? 0);
        $uid = (int)($p['uid'] ?? 0);
        $content = (string)($p['content'] ?? '');
        $out = [
            'mer_id' => $merId, 'uid' => $uid,
            'message' => V6KefuAiPolicy::cut(V6KefuAiPolicy::plain($content), 120),
            'intent' => '', 'intent_text' => '', 'whitelist' => false, 'classify_reason' => '',
            'generated' => false, 'reply' => '', 'sendable' => false, 'block_reason' => '',
            'gate' => null, 'basis' => '', 'confidence' => 0.0,
            'tokens_in' => 0, 'tokens_out' => 0, 'cost_cny' => 0.0, 'trace_id' => '', 'error' => '',
        ];
        try {
            $clean = V6KefuAiPolicy::plain(V6KefuAiPolicy::scrub($content));
            $intent = V6KefuAutoReplyIntent::classify($clean);
            $out['intent'] = (string)$intent['intent'];
            $out['intent_text'] = (string)$intent['label'];
            $out['whitelist'] = !empty($intent['ok']);
            $out['classify_reason'] = (string)$intent['reason'];
            if (empty($intent['ok'])) {
                $out['block_reason'] = 'not_whitelist:' . (string)$intent['reason'];
                return $out;
            }
            $facts = $this->factsForIntent((string)$intent['intent'], $clean);
            if (!$facts) {
                $out['block_reason'] = 'no_safe_fact';
                return $out;
            }
            $env = $this->gateway()->generate([
                'intent' => (string)$intent['intent'],
                'buyer_message' => V6KefuAiPolicy::cut($clean, 120),
                'facts' => $facts,
                'merchant_name' => $this->repo->merchantName($merId),
                'recent' => [],
            ], [
                'subject_type' => 'system', 'subject_id' => 'shadow', 'role' => 'system',
                // 影子回放是离线批量评估：每次给独立 principal，避免被「同人每分钟 10 次」限流误伤
                'principal_key' => 'shadow:' . substr(md5($content . '|' . mt_rand() . '|' . microtime(true)), 0, 16),
                'biz_type' => 'kefu_autoreply_shadow',
                'biz_id' => 0, 'request_id' => 'shadow_' . md5($content . mt_rand()),
            ]);
            $meta = (array)($env['meta'] ?? []);
            $out['trace_id'] = (string)($meta['trace_id'] ?? '');
            $out['tokens_in'] = (int)($meta['tokens_in'] ?? 0);
            $out['tokens_out'] = (int)($meta['tokens_out'] ?? 0);
            $out['cost_cny'] = round((float)($meta['cost_cny'] ?? 0), 6);
            if (empty($env['ok'])) {
                $out['block_reason'] = 'ai:' . V6KefuAutoReplyGateway::degradeCode($env);
                return $out;
            }
            $data = (array)($env['data'] ?? []);
            $out['generated'] = true;
            $out['reply'] = trim((string)($data['reply'] ?? ''));
            $out['basis'] = (string)($data['basis'] ?? '');
            $out['confidence'] = (float)($data['confidence'] ?? 0);
            $gate = V6KefuAutoReplyGate::check($out['reply'], [
                'intent' => (string)$intent['intent'],
                'expected_intent' => (string)($data['intent'] ?? ''),
                'confidence' => $out['confidence'],
                'basis' => $out['basis'],
            ]);
            $out['gate'] = $gate;
            $out['sendable'] = !empty($gate['pass']);
            if (!$out['sendable']) $out['block_reason'] = 'gate:' . implode('+', (array)$gate['reasons']);
            return $out;
        } catch (\Throwable $e) {
            $out['error'] = $e->getMessage();
            $out['block_reason'] = 'exception';
            return $out;
        }
    }

    /**
     * 投诉（买家/运营）→ 落库 + 24h>=2 熔断 + 通知商户。
     * 投诉即转人工：本会话 24h 内不再自动回复（handleBuyerMessage 会判 sessionComplaint24h）。
     */
    public function complaint(int $merId, int $uid, int $aiReplyId, int $aiLogId, string $reason, string $source = 'buyer', string $operator = ''): array
    {
        $reason = trim($reason) !== '' ? trim($reason) : '买家投诉 AI 自动回复';
        if ($aiReplyId <= 0 && $aiLogId > 0) {
            try {
                $row = $this->repo->aiMetaOfMessage($aiLogId);
                if ($row) $aiReplyId = 0; // 说明是 AI 消息；流水 id 取不到时按 0 记录
            } catch (\Throwable $e) {
            }
        }
        $id = $this->repo->addComplaint($merId, $uid, $aiReplyId, $aiLogId, $source, $reason, $operator);
        $res = $this->repo->openCircuitIfNeeded($merId, '24 小时内投诉 >= ' . KefuAutoReplyRepository::CIRCUIT_THRESHOLD . ' 次，自动降为「只建议」');
        $this->repo->markSessionCooling($merId, $uid, 86400);

        // 通知商户（店主）：每条投诉都通知，熔断时额外说明
        $state = (array)($res['state'] ?? []);
        $title = (int)$state['circuit_open'] === 1 ? '【AI 自动回复已熔断】买家投诉' : '【AI 自动回复被投诉】已转人工';
        $content = '商户 ' . $this->repo->merchantName($merId) . '：买家（UID ' . $uid . '）投诉 AI 自动回复：' . mb_substr($reason, 0, 120)
            . '。本会话已转人工处理；24 小时内投诉 ' . (int)($res['complaint_24h'] ?? 0) . ' 次。'
            . ((int)$state['circuit_open'] === 1 ? '已自动降为「只建议」，平台核实后可解除。' : '');
        $notified = 0;
        foreach ($this->repo->merchantOwners($merId) as $ownerUid) {
            $nid = $this->repo->notice((int)$ownerUid, $merId, 'kefu', $title, $content, '/pages/meishida-merchant/messages', 'user', 'kefu_ai_complaint', 'kefu_ai', (string)$id);
            if ($nid > 0) $notified++;
        }
        // 平台运营也收一条（超管站内信）
        foreach ($this->repo->platformAdminIds() as $adminId) {
            $this->repo->notice((int)$adminId, 0, 'system', '【AI 自动回复投诉】' . $this->repo->merchantName($merId), $content, '/v5/kefu/workbench', 'platform', 'kefu_ai_complaint', 'kefu_ai', (string)$id, null, 2);
        }
        return [
            'complaint_id' => $id,
            'complaint_24h' => (int)($res['complaint_24h'] ?? 0),
            'circuit_open' => (bool)($res['circuit_open'] ?? false),
            'state' => $state,
            'merchant_notified' => $notified,
            'session_muted_seconds' => 86400,
        ];
    }

    /** 手动解除熔断（平台运营核实后） */
    public function resetCircuit(int $merId): array
    {
        return $this->repo->resetCircuit($merId);
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** 组装流水行 */
    private function recordBase(array $base, int $merId, int $uid, int $buyerLogId, string $clean, ?array $gate): array
    {
        return [
            'mer_id' => $merId,
            'uid' => $uid,
            'buyer_log_id' => $buyerLogId,
            'ai_log_id' => (int)($base['ai_log_id'] ?? 0),
            'trace_id' => (string)($base['trace_id'] ?? ''),
            'intent' => (string)($base['intent'] ?? ''),
            'intent_text' => (string)($base['intent_text'] ?? ''),
            'reply_text' => (string)($base['reply'] ?? ''),
            'model' => '',
            'tokens_in' => (int)($base['tokens_in'] ?? 0),
            'tokens_out' => (int)($base['tokens_out'] ?? 0),
            'cost_cny' => (float)($base['cost_cny'] ?? 0),
            'gate_json' => $gate,
        ];
    }

    /** 收口：落流水（不发送的路径）+ 返回统一结构 */
    private function finish(array $base, KefuAutoReplyRepository $repo, string $status, string $reason, int $merId, int $uid, int $buyerLogId, string $reply = '', string $clean = '', ?array $gate = null): array
    {
        $base['status'] = $status;
        $base['reason'] = $reason;
        if ($reply !== '') $base['reply'] = $reply;
        if ($gate !== null) $base['gate'] = $gate;
        try {
            $base['ai_reply_id'] = $repo->record(array_merge($this->recordBase($base, $merId, $uid, $buyerLogId, $clean, $gate), [
                'status' => $status,
                'block_reason' => mb_substr($reason, 0, 32),
                'reply_text' => $reply !== '' ? $reply : (string)($base['reply'] ?? ''),
            ]));
        } catch (\Throwable $e) {
        }
        return $base;
    }

    /**
     * 为某个意图挑「安全话术」：
     *   · 只取 is_enabled=1 的知识库；
     *   · 与该意图分类一致，或命中该意图关键词；
     *   · **过不了价格/时效/敏感词的知识库条目直接不用**（否则模型一照抄就会被闸门拦）；
     *   · 最多 2 条，按相关度排序。
     */
    private function factsForIntent(string $intent, string $buyerText): array
    {
        $category = V6KefuAutoReplyIntent::categoryOf($intent);
        $kwDefs = (array)(V6KefuAutoReplyIntent::INTENTS[$intent]['keywords'] ?? []);
        $t = V6KefuAutoReplyIntent::norm($buyerText);
        $facts = [];
        try {
            $rows = $this->kbRepo()->enabled();
        } catch (\Throwable $e) {
            return [];
        }
        $scored = [];
        foreach ($rows as $row) {
            $q = (string)($row['question'] ?? '');
            $a = (string)($row['answer'] ?? '');
            if ($q === '' || $a === '') continue;
            if (!V6KefuAutoReplyGate::factUsable($q, $a)) continue;
            $score = 0.0;
            if ((string)($row['category'] ?? '') === $category) $score += 2.0;
            // 自动回复专用安全话术（patch/sql/02 种的 101-108）优先：命中时只用这一套，避免旧口径串味
            $kbId = (int)($row['kb_id'] ?? 0);
            $safeSeed = $kbId >= 101 && $kbId <= 108;
            if ($safeSeed) $score += 5.0;
            $kwText = (string)($row['keywords'] ?? '') . ' ' . $q;
            foreach ($kwDefs as $kw => $w) {
                $needle = V6KefuAutoReplyIntent::norm((string)$kw);
                if ($needle === '') continue;
                if (mb_strpos($t, $needle) !== false && mb_strpos(V6KefuAutoReplyIntent::norm($kwText), $needle) !== false) {
                    $score += 1.5;
                }
            }
            if ($score <= 0) continue;
            $scored[] = [
                'score' => $score,
                'safe_seed' => $safeSeed,
                'row' => [
                    'kb_id' => $kbId,
                    'category' => (string)($row['category'] ?? ''),
                    'question' => V6KefuAiPolicy::cut($q, 120),
                    'answer' => V6KefuAiPolicy::cut($a, 400),
                ],
            ];
        }
        usort($scored, function ($x, $y) {
            return $x['score'] === $y['score'] ? 0 : ($x['score'] < $y['score'] ? 1 : -1);
        });
        $picked = array_slice($scored, 0, 2);
        // 有专用安全话术时只喂专用话术（口径统一、不混旧答案）
        $hasSafe = false;
        foreach ($picked as $one) {
            if (!empty($one['safe_seed'])) {
                $hasSafe = true;
                break;
            }
        }
        if ($hasSafe) {
            $picked = array_values(array_filter($picked, function ($one) {
                return !empty($one['safe_seed']);
            }));
        }
        foreach ($picked as $one) $facts[] = $one['row'];
        return $facts;
    }

    private function log(string $msg): void
    {
        try {
            Log::error('[v6kefu.autoreply] ' . $msg);
        } catch (\Throwable $e) {
        }
    }
}
