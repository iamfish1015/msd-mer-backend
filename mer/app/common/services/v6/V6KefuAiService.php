<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 助手 · 业务服务（P0：话术推荐 + 智能摘要 + 话术库维护）
// +----------------------------------------------------------------------
// | 老板拍板（2026-12-22）：「后台客服模块，要给运营团队接入 AI 客服助手的功能，可以提供话术、
// | 配合，甚至自动化沟通的功能选项」→ P0 只做「话术推荐 + 智能摘要」，且**只给草稿不自动发送**。
// |
// | 两条能力：
// |   ① suggest：买家最近 20 条消息 → AI 给 3 条回复草稿（后台不发送，运营点一条填进输入框）
// |   ② summary：对话超过 5 条 → 一句话「买家想要什么」（显示在聊天窗顶部）
// |
// | 资料优先级（提示词里就按这个顺序）：
// |   1) 知识库 eb_meishida_kefu_kb（平台维护的标准问答，第一事实来源）
// |   2) 历史相似会话（同商户/平台下、人工客服的真实回复，仅参考措辞）
// |   3) 商品信息（消息里带「商品ID xxx」时查真实价格/库存/单位）
// |   4) 物流/售后政策（知识库里物流、售后类标准答案）
// |
// | 三条红线（本类 + V6KefuAiPolicy + 两个 Handler 三处合一）：
// |   · 价格/优惠承诺 → 该条标 need_manual_confirm(price)
// |   · 时效承诺     → 该条标 need_manual_confirm(delivery)
// |   · 敏感词       → 生成前过滤资料、生成后整条丢弃
// |
// | 省钱：网关 5 分钟缓存（同会话同上下文不重复调用）；对话 ≤5 条不出摘要；资料按需截断。
// | 降级：AI 不可用 / 未开启 / 超预算 → HTTP 200 + available=false + degraded[]，前端整块不显示。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\KefuKbRepository;
use app\common\repositories\meishida\KefuRepository;
use app\common\services\v6\ai\V6KefuAiGateway;
use app\common\services\v6\ai\V6KefuAiPolicy;
use think\facade\Db;
use think\facade\Log;

class V6KefuAiService
{
    /** 上下文最多取最近多少条消息（老板口径：最近 20 条） */
    const CONTEXT_LIMIT = 20;

    /** 少于等于该条数不出摘要（「长对话（>5 条）」） */
    const SUMMARY_MIN_MESSAGES = 6;

    /** 单条消息进提示词前截断 */
    const MESSAGE_CUT = 200;

    /** 摘要/话术统一 AI 标识 */
    const AI_LABEL = V6KefuAiPolicy::AI_LABEL;

    /** @var V6KefuAiGateway|null */
    private $gw;
    /** @var KefuKbRepository|null */
    private $kb;
    /** @var KefuRepository|null */
    private $kefu;

    public function __construct(?V6KefuAiGateway $gw = null, ?KefuKbRepository $kb = null, ?KefuRepository $kefu = null)
    {
        $this->gw = $gw;
        $this->kb = $kb;
        $this->kefu = $kefu;
    }

    private function gateway(): V6KefuAiGateway
    {
        if (!$this->gw) $this->gw = new V6KefuAiGateway();
        return $this->gw;
    }

    private function kbRepo(): KefuKbRepository
    {
        if (!$this->kb) $this->kb = new KefuKbRepository();
        return $this->kb;
    }

    private function kefuRepo(): KefuRepository
    {
        if (!$this->kefu) $this->kefu = new KefuRepository();
        return $this->kefu;
    }

    // ==================================================================
    // ① 话术推荐
    // ==================================================================

    /**
     * POST kefu/ai/suggest
     * 入参：session_id=merId:uid（或 mer_id+uid）/ last_messages（可选，客户端兜底）/ force_refresh
     * 出参：available + suggestions[3] + 出处 + trace（缓存/耗时/token），失败也不抛异常。
     */
    public function suggest(array $p, array $admin): array
    {
        $ctx = $this->resolveSession($p, $admin);
        if (!$ctx['ok']) return $ctx;

        $degraded = [];
        $degradedDetail = [];

        // 1) 会话上下文（以服务端库为准；库空才用客户端 last_messages 兜底）
        $messages = $this->loadMessages($ctx['mer_id'], $ctx['uid'], (array)($p['last_messages'] ?? []), $ctx['last_log_id'], $degraded, $degradedDetail);
        if (!$messages) {
            return $this->okResponse([
                'available' => false,
                'ai_generated' => true,
                'ai_label' => self::AI_LABEL,
                'session_id' => $ctx['session_id'],
                'reason' => 'no_context',
                'note' => '这个会话还没有可读的文字消息，AI 不生成推荐',
                'suggestions' => [],
            ], ['kefu.ai.no_context'], ['kefu.ai.no_context' => '会话没有文字消息（图片/订单卡片不参与生成）']);
        }

        // 2) 资料：知识库 / 商品 / 历史回复 / 物流售后政策
        $allText = $this->joinText($messages, 1200);

        $kbHits = [];
        try {
            $kbHits = $this->kbRepo()->match($allText, 5);
        } catch (\Throwable $e) {
            $degraded[] = 'kefu.kb_unavailable';
            $degradedDetail['kefu.kb_unavailable'] = '话术库暂不可用，本次仅按会话上下文生成';
        }

        $kbUse = [];
        $policyUse = [];
        $kbFiltered = 0;
        foreach ($kbHits as $hit) {
            $row = (array)$hit['row'];
            // 生成前过滤：命中敏感词的知识库条目直接不喂给模型
            if (V6KefuAiPolicy::isSensitive((string)$row['question'] . ' ' . (string)$row['answer'])) {
                $kbFiltered++;
                continue;
            }
            $one = [
                'kb_id' => (int)$row['kb_id'],
                'category' => (string)$row['category'],
                'question' => V6KefuAiPolicy::cut((string)$row['question'], 120),
                'answer' => V6KefuAiPolicy::cut((string)$row['answer'], 400),
            ];
            if (in_array((string)$row['category'], ['物流', '售后', '退换售后', '发货时效', '配送范围'], true)) {
                $policyUse[] = $one;
            } else {
                $kbUse[] = $one;
            }
        }
        if ($kbFiltered > 0) {
            $degraded[] = 'kefu.kb_sensitive_filtered';
            $degradedDetail['kefu.kb_sensitive_filtered'] = '有 ' . $kbFiltered . ' 条知识库内容命中敏感词，已在生成前过滤';
        }
        $kbUse = array_slice($kbUse, 0, 4);
        $policyUse = array_slice($policyUse, 0, 2);

        $product = $this->productInfo($ctx['mer_id'], $allText);
        $historyReplies = $this->historyReplies($ctx['mer_id'], $allText, (int)($ctx['uid'] ?? 0));

        $input = [
            'session_id' => $ctx['session_id'],
            'mer_id' => (int)$ctx['mer_id'],
            'uid' => (int)$ctx['uid'],
            'last_log_id' => (int)$ctx['last_log_id'],
            'context_digest' => $this->digest($messages),
            'messages' => $messages,
            'kb' => $kbUse,
            'policy' => $policyUse,
            'product' => $product,
            'history_replies' => $historyReplies,
        ];

        // 3) 调模型（网关：开关/缓存/配额/预算/审计/降级一条龙）
        $env = $this->gateway()->suggest($input, $this->aiCtx($ctx, $admin, $p));
        if (empty($env['ok'])) {
            return $this->aiUnavailable($env, [
                'session_id' => $ctx['session_id'],
                'context_count' => count($messages),
                'suggestions' => [],
            ], $degraded, $degradedDetail);
        }

        $data = (array)($env['data'] ?? []);
        $suggestions = [];
        $idx = 0;
        foreach ((array)($data['suggestions'] ?? []) as $s) {
            if (!is_array($s)) continue;
            $text = (string)($s['text'] ?? '');
            if ($text === '') continue;
            $idx++;
            $suggestions[] = [
                'id' => 's' . $idx,
                'text' => $text,
                'basis' => (string)($s['basis'] ?? 'ai'),
                'basis_text' => (string)($s['basis_text'] ?? V6KefuAiPolicy::basisText((string)($s['basis'] ?? 'ai'))),
                'confidence' => (float)($s['confidence'] ?? 0),
                'need_manual_confirm' => !empty($s['need_manual_confirm']),
                'confirm_reasons' => array_values((array)($s['confirm_reasons'] ?? [])),
                'confirm_hint' => (string)($s['confirm_hint'] ?? ''),
                'hit_words' => array_values((array)($s['hit_words'] ?? [])),
            ];
        }
        if (!$suggestions) {
            return $this->okResponse([
                'available' => false,
                'ai_generated' => true,
                'ai_label' => self::AI_LABEL,
                'session_id' => $ctx['session_id'],
                'context_count' => count($messages),
                'reason' => 'empty_after_filter',
                'note' => '这次生成的话术全部命中敏感词，已拦截（不影响手动回复）',
                'suggestions' => [],
            ], array_merge($degraded, ['kefu.ai.sensitive_blocked']), $degradedDetail);
        }

        return $this->okResponse([
            'available' => true,
            'ai_generated' => true,
            'ai_label' => self::AI_LABEL,
            'session_id' => $ctx['session_id'],
            'mer_id' => (int)$ctx['mer_id'],
            'uid' => (int)$ctx['uid'],
            'context_count' => count($messages),
            'read_buyer' => (string)($data['read_buyer'] ?? ''),
            'suggestions' => $suggestions,
            'need_manual_confirm' => $this->anyConfirm($suggestions),
            'auto_send' => false,
            'send_note' => 'AI 只给草稿：点一条填进输入框，可改后由你确认发送（不会自动发出）',
            'sources' => [
                'kb' => array_map(function ($x) {
                    return ['kb_id' => (int)$x['kb_id'], 'question' => (string)$x['question']];
                }, $kbUse),
                'policy' => array_map(function ($x) {
                    return ['kb_id' => (int)$x['kb_id'], 'question' => (string)$x['question']];
                }, $policyUse),
                'product' => $product,
                'history_count' => count($historyReplies),
            ],
            'trace' => $this->traceOf($env),
        ], $degraded, $degradedDetail);
    }

    // ==================================================================
    // ② 智能摘要
    // ==================================================================

    /**
     * POST kefu/ai/summary
     * 长对话（>5 条）才生成；短对话返回 available=false + skipped=true（前端不显示，不算错误）。
     */
    public function summary(array $p, array $admin): array
    {
        $ctx = $this->resolveSession($p, $admin);
        if (!$ctx['ok']) return $ctx;

        $degraded = [];
        $degradedDetail = [];
        $messages = $this->loadMessages($ctx['mer_id'], $ctx['uid'], (array)($p['last_messages'] ?? []), $ctx['last_log_id'], $degraded, $degradedDetail);
        $count = count($messages);
        if ($count === 0) {
            return $this->okResponse([
                'available' => false,
                'ai_generated' => true,
                'ai_label' => self::AI_LABEL,
                'session_id' => $ctx['session_id'],
                'message_count' => 0,
                'reason' => 'no_context',
                'note' => '还没有文字消息，不生成摘要',
            ], ['kefu.ai.no_context'], ['kefu.ai.no_context' => '会话没有文字消息']);
        }
        if ($count < self::SUMMARY_MIN_MESSAGES) {
            return $this->okResponse([
                'available' => false,
                'ai_generated' => true,
                'ai_label' => self::AI_LABEL,
                'session_id' => $ctx['session_id'],
                'message_count' => $count,
                'skipped' => true,
                'reason' => 'conversation_too_short',
                'min_messages' => self::SUMMARY_MIN_MESSAGES,
                'note' => '对话不超过 ' . (self::SUMMARY_MIN_MESSAGES - 1) . ' 条时不出摘要（省钱，也避免一句话就下结论）',
            ], [], []);
        }

        $input = [
            'session_id' => $ctx['session_id'],
            'mer_id' => (int)$ctx['mer_id'],
            'uid' => (int)$ctx['uid'],
            'last_log_id' => (int)$ctx['last_log_id'],
            'context_digest' => $this->digest($messages),
            'messages' => $messages,
            'order_hint' => $this->orderHint($ctx['mer_id'], (int)$ctx['uid']),
        ];

        $env = $this->gateway()->summary($input, $this->aiCtx($ctx, $admin, $p));
        if (empty($env['ok'])) {
            return $this->aiUnavailable($env, [
                'session_id' => $ctx['session_id'],
                'message_count' => $count,
                'summary' => null,
            ], $degraded, $degradedDetail);
        }

        $data = (array)($env['data'] ?? []);
        return $this->okResponse([
            'available' => true,
            'ai_generated' => true,
            'ai_label' => self::AI_LABEL,
            'session_id' => $ctx['session_id'],
            'message_count' => $count,
            'summary' => [
                'intent' => (string)($data['intent'] ?? ''),
                'display_text' => (string)($data['intent'] ?? ''),
                'key_points' => array_values((array)($data['key_points'] ?? [])),
                'buyer_emotion' => (string)($data['buyer_emotion'] ?? 'neutral'),
                'buyer_emotion_text' => (string)($data['buyer_emotion_text'] ?? ''),
                'urgency' => (string)($data['urgency'] ?? 'normal'),
                'urgency_text' => (string)($data['urgency_text'] ?? ''),
                'needs_manual_confirm' => !empty($data['needs_manual_confirm']),
                'confirm_hint' => (string)($data['confirm_hint'] ?? ''),
            ],
            'trace' => $this->traceOf($env),
        ], $degraded, $degradedDetail);
    }

    // ==================================================================
    // ③ 话术库（P0：平台后台增删改查）
    // ==================================================================

    public function kbList(array $p): array
    {
        try {
            $page = max(1, (int)($p['page'] ?? 1));
            $pageSize = (int)($p['pageSize'] ?? 20);
            if ($pageSize < 1) $pageSize = 20;
            if ($pageSize > 100) $pageSize = 100;
            $res = $this->kbRepo()->list($p, $page, $pageSize);
            return V6RestSupport::ok(V6Support::pageEnvelope($res['list'], (int)$res['total'], $page, $pageSize, [
                'categories' => KefuKbRepository::CATEGORIES,
            ]));
        } catch (\Throwable $e) {
            $this->log('kb list fail: ' . $e->getMessage());
            return V6RestSupport::fail(503, 'KB_NOT_READY', '话术库还没初始化（表未建），请联系技术先执行初始化脚本', [], '');
        }
    }

    /** @return array{data:array,degraded:array} 由控制器包进 V6WriteSupport */
    public function kbSave(array $p, int $adminId): array
    {
        $kbId = $this->kbRepo()->save($p, $adminId);
        return [
            'data' => [
                'kb_id' => $kbId,
                'row' => $this->kbRepo()->find($kbId),
            ],
            'degraded' => [],
        ];
    }

    /** @return array{data:array,degraded:array} */
    public function kbRemove(array $p): array
    {
        $kbId = (int)($p['kb_id'] ?? 0);
        $row = $this->kbRepo()->find($kbId);
        if (!$row) {
            throw new \app\common\services\v6write\V6WriteException(404, 'KB_NOT_FOUND', '这条话术不存在或已经删除了');
        }
        $ok = $this->kbRepo()->remove($kbId);
        return ['data' => ['kb_id' => $kbId, 'removed' => $ok, 'question' => (string)($row['question'] ?? '')], 'degraded' => []];
    }

    /** 话术库现状（探针/运维只读） */
    public function kbState(): array
    {
        $repo = $this->kbRepo();
        $out = ['table' => KefuKbRepository::TABLE, 'exists' => $repo->tableExists(), 'total' => null, 'enabled' => null];
        if ($out['exists']) {
            $all = $repo->list([], 1, 1);
            $out['total'] = (int)$all['total'];
            $out['enabled'] = count($repo->enabled());
        }
        return $out;
    }

    // ==================================================================
    // 会话上下文
    // ==================================================================

    /** 解析 session_id / mer_id+uid，并做权限与参数校验（与 session/detail 同口径） */
    private function resolveSession(array $p, array $admin = []): array
    {
        $merId = (int)($p['mer_id'] ?? 0);
        $uid = (int)($p['uid'] ?? 0);
        $sid = trim((string)($p['session_id'] ?? ''));
        if ($sid !== '' && strpos($sid, ':') !== false) {
            [$a, $b] = explode(':', $sid, 2);
            if ($merId <= 0 && (int)$a > 0) $merId = (int)$a;
            if ($uid <= 0) $uid = (int)$b;
        } elseif ($sid !== '' && $uid <= 0) {
            $uid = (int)$sid;
        }
        if ($uid <= 0 || $merId < 0) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', '请传入会话标识 session_id（商户编号:买家用户号）', [], 'session_id');
        }
        if ($merId > 0) {
            $perm = app()->make(V6PlatformPermService::class);
            if (!$perm->can($admin, 'kefu.merchant.monitor')) {
                return V6RestSupport::deny('kefu.merchant.monitor', '查看商户会话需要权限码：kefu.merchant.monitor');
            }
        }
        return [
            'ok' => true,
            'mer_id' => $merId,
            'uid' => $uid,
            'session_id' => $merId . ':' . $uid,
            'last_log_id' => 0,
        ];
    }

    /**
     * 读最近 20 条文字消息（服务端库为准；库为空才用客户端 last_messages 兜底）。
     * @return array<int,array{role:string,content:string,time:string}>
     */
    private function loadMessages(int $merId, int $uid, array $fallback, int &$lastLogId, array &$degraded, array &$degradedDetail): array
    {
        $lastLogId = 0;
        $out = [];
        try {
            $res = $this->kefuRepo()->history($merId, $uid, 1, self::CONTEXT_LIMIT, [
                'actor' => KefuRepository::ACTOR_PLATFORM,
                'mark_read' => false,
            ]);
            $rows = (array)($res['list'] ?? []);
            // 库返回按 log_id 倒序 → 反转为时间正序
            $rows = array_reverse($rows);
            foreach ($rows as $r) {
                $msnType = (int)($r['msn_type'] ?? 1);
                if ($msnType !== 1) continue; // 表情/图片/商品/订单卡片不参与理解
                $content = V6KefuAiPolicy::scrub((string)($r['msn'] ?? ''));
                $content = V6KefuAiPolicy::cut($content, self::MESSAGE_CUT);
                if ($content === '') continue;
                $sendType = (int)($r['send_type'] ?? 0);
                $out[] = [
                    'role' => $sendType === 1 ? 'service' : 'buyer',
                    'content' => $content,
                    'time' => V6RestSupport::dt($r['create_time'] ?? null),
                ];
                $logId = (int)($r['service_log_id'] ?? 0);
                if ($logId > 0) $lastLogId = max($lastLogId, $logId);
            }
        } catch (\Throwable $e) {
            $degraded[] = 'kefu.ai.history_unavailable';
            $degradedDetail['kefu.ai.history_unavailable'] = '会话消息读取失败，本次用页面带来的上下文';
            $this->log('history fail: ' . $e->getMessage());
        }
        if ($out) return array_slice($out, -self::CONTEXT_LIMIT);

        // 兜底：客户端 last_messages（白名单字段，最多 20 条）
        $fb = [];
        foreach (array_slice($fallback, -self::CONTEXT_LIMIT) as $m) {
            if (!is_array($m)) continue;
            $role = (string)($m['role'] ?? '');
            if ($role === '') $role = (int)($m['send_type'] ?? 0) === 1 ? 'service' : 'buyer';
            if (!in_array($role, ['buyer', 'service'], true)) continue;
            $content = V6KefuAiPolicy::cut(V6KefuAiPolicy::scrub((string)($m['content'] ?? '')), self::MESSAGE_CUT);
            if ($content === '') continue;
            $fb[] = ['role' => $role, 'content' => $content, 'time' => (string)($m['time'] ?? '')];
        }
        return $fb;
    }

    private function joinText(array $messages, int $max = 1200): string
    {
        $parts = [];
        foreach ($messages as $m) $parts[] = (string)($m['content'] ?? '');
        $s = implode(' ', $parts);
        return V6KefuAiPolicy::cut($s, $max);
    }

    /** 上下文摘要（进缓存键：消息一变就换键，不会拿旧话术糊弄） */
    private function digest(array $messages): string
    {
        $parts = [];
        foreach ($messages as $m) $parts[] = ($m['role'] ?? '') . ':' . ($m['content'] ?? '');
        return substr(md5(implode('|', $parts)), 0, 32);
    }

    // ==================================================================
    // 资料：商品 / 历史回复 / 订单线索
    // ==================================================================

    /** 商品信息（消息里带「商品ID 123」才查，查不到回 null；不猜商品） */
    private function productInfo(int $merId, string $text): ?array
    {
        if ($merId <= 0) return null;
        if (!preg_match('/商品\s*(?:ID|id|编号|号)\s*[:：]?\s*(\d{1,10})/u', $text, $m)
            && !preg_match('/product[_\s]*id\s*[:：]?\s*(\d{1,10})/iu', $text, $m)) {
            return null;
        }
        $pid = (int)($m[1] ?? 0);
        if ($pid <= 0) return null;
        try {
            $row = Db::name('store_product')->where('product_id', $pid)
                ->where('is_del', 0)->field('product_id,store_name,price,ot_price,stock,unit_name,mer_id')->find();
            if (!$row) return null;
            if ((int)$row['mer_id'] !== $merId) return null; // 只认本会话商户的商品
            return [
                'product_id' => (int)$row['product_id'],
                'name' => V6KefuAiPolicy::cut((string)$row['store_name'], 60),
                'price' => V6RestSupport::moneyOrNull($row['price'] ?? null),
                'ot_price' => V6RestSupport::moneyOrNull($row['ot_price'] ?? null),
                'stock' => V6RestSupport::intOrNull($row['stock'] ?? null),
                'unit' => (string)($row['unit_name'] ?? ''),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 历史相似会话里人工客服的真实回复（同商户口径；脱敏 + 敏感词过滤后最多 3 条）。
     * @return array<int,array{text:string,time:string}>
     */
    private function historyReplies(int $merId, string $text, int $excludeUid): array
    {
        $keywords = $this->matchKeywords($text, 4);
        if (!$keywords) return [];
        try {
            $q = Db::name('store_service_log')
                ->where('mer_id', $merId)
                ->where('send_type', 1)
                ->where('msn_type', 1);
            $q->where(function ($sub) use ($keywords) {
                foreach ($keywords as $kw) $sub->whereOr('msn', 'like', '%' . $kw . '%');
            });
            if ($excludeUid > 0) $q->where('uid', '<>', $excludeUid);
            $rows = $q->order('service_log_id desc')->limit(6)->select()->toArray();
            $out = [];
            foreach ($rows as $r) {
                $t = V6KefuAiPolicy::scrub((string)($r['msn'] ?? ''));
                $t = V6KefuAiPolicy::cut($t, 160);
                if ($t === '' || V6KefuAiPolicy::isSensitive($t)) continue;
                $out[] = ['text' => $t, 'time' => V6RestSupport::dt($r['create_time'] ?? null)];
                if (count($out) >= 3) break;
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 从文本里抽 2~4 字关键词（用于历史相似会话 LIKE；纯规则，不调模型） */
    private function matchKeywords(string $text, int $max): array
    {
        $stop = ['您好', '你好', '请问', '这个', '那个', '我们', '你们', '可以', '怎么', '什么', '多少', '一个', '一下', '谢谢', '老板', '亲'];
        $out = [];
        // 先按常见业务词命中
        foreach (['发货', '到货', '物流', '快递', '运费', '发票', '退换', '售后', '价格', '优惠', '库存', '规格', '起订', '资质', '批发价', '配送'] as $w) {
            if (mb_strpos($text, $w) !== false) $out[$w] = true;
        }
        // 再补 2 字词组（连续汉字切 2 字）
        if (preg_match_all('/[\x{4e00}-\x{9fa5}]{2,}/u', $text, $m)) {
            foreach ($m[0] as $seg) {
                $len = mb_strlen($seg);
                for ($i = 0; $i + 2 <= $len; $i++) {
                    $g = mb_substr($seg, $i, 2);
                    if (in_array($g, $stop, true)) continue;
                    $out[$g] = true;
                    if (count($out) >= $max * 3) break 2;
                }
            }
        }
        return array_slice(array_keys($out), 0, $max);
    }

    /** 买家最近订单线索（可选，给摘要补上下文；失败/无权限一律 null） */
    private function orderHint(int $merId, int $uid): ?array
    {
        if ($uid <= 0) return null;
        try {
            $q = Db::name('store_order')->where('uid', $uid)->where('is_del', 0);
            if ($merId > 0) $q->where('mer_id', $merId);
            $row = $q->field('order_id,order_sn,status,paid,total_num,create_time,delivery_type')->order('order_id desc')->find();
            if (!$row) return null;
            $statusMap = [0 => '待付款', 1 => '待发货', 2 => '待收货', 3 => '待评价', 4 => '已完成', -1 => '已退款', -2 => '已取消'];
            return [
                'status_text' => $statusMap[(int)($row['status'] ?? 0)] ?? '处理中',
                'item_count' => V6RestSupport::intOrNull($row['total_num'] ?? null),
                'create_time' => V6RestSupport::dt($row['create_time'] ?? null),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ==================================================================
    // 输出/降级收口
    // ==================================================================

    /** @return array{ok:true,data:array,degraded:array,degraded_detail:array} */
    private function okResponse(array $data, array $degraded = [], array $degradedDetail = []): array
    {
        return [
            'ok' => true,
            'data' => $data,
            'degraded' => array_values(array_unique($degraded)),
            'degraded_detail' => $degradedDetail,
        ];
    }

    /** AI 不可用：统一 HTTP 200 + available=false（前端不显示、不报错） */
    private function aiUnavailable(array $env, array $extra, array $degraded, array $degradedDetail): array
    {
        $code = V6KefuAiGateway::degradeCode($env);
        if ($code === '') $code = 'ai.unavailable';
        $text = [
            'ai.disabled' => 'AI 客服助手未开启（平台配置未打开），本次不显示推荐，不影响手动回复',
            'ai.budget_exceeded' => 'AI 今日预算已用完，本次不显示推荐（明日自动恢复）',
            'ai.rate_limited' => 'AI 调用太频繁，本次不显示推荐（稍等再试）',
            'ai.bad_input' => '这段会话暂时不满足生成条件，本次不显示 AI 内容',
            'ai.blocked' => 'AI 内容安全检查未通过，本次不显示 AI 内容',
            'ai.unavailable' => 'AI 助手暂不可用，本次不显示 AI 内容（不影响手动回复）',
        ];
        $degraded[] = $code;
        $degradedDetail[$code] = $text[$code] ?? $text['ai.unavailable'];
        $meta = (array)($env['meta'] ?? []);
        return $this->okResponse(array_merge([
            'available' => false,
            'ai_generated' => true,
            'ai_label' => self::AI_LABEL,
            'note' => $degradedDetail[$code],
            'trace' => [
                'trace_id' => (string)($meta['trace_id'] ?? ''),
                'status' => (string)($meta['status'] ?? ''),
                'degrade_reason' => (string)($meta['degrade_reason'] ?? ''),
                'cached' => !empty($meta['is_cached']),
                'model_called' => !empty($meta['model_called']),
            ],
        ], $extra), $degraded, $degradedDetail);
    }

    /** 前端不展示的 trace（成本/缓存证据也在这里，便于运营/技术核对） */
    private function traceOf(array $env): array
    {
        $m = (array)($env['meta'] ?? []);
        return [
            'trace_id' => (string)($m['trace_id'] ?? ''),
            'task' => (string)($m['task'] ?? ''),
            'provider' => (string)($m['provider'] ?? ''),
            'model' => (string)($m['model'] ?? ''),
            'prompt_version' => (string)($m['prompt_version'] ?? ''),
            'cached' => !empty($m['is_cached']),
            'model_called' => !empty($m['model_called']),
            'latency_ms' => (int)($m['latency_ms'] ?? 0),
            'tokens_in' => (int)($m['tokens_in'] ?? 0),
            'tokens_out' => (int)($m['tokens_out'] ?? 0),
            'cost_cny' => (float)($m['cost_cny'] ?? 0),
            'audit_id' => (int)($m['audit_id'] ?? 0),
            'generated_at' => (string)($m['generated_at'] ?? ''),
        ];
    }

    private function aiCtx(array $ctx, array $admin, array $p): array
    {
        return [
            'subject_type' => 'admin',
            'subject_id' => (string)($admin['admin_id'] ?? 0),
            'role' => 'platform_admin',
            'principal_key' => 'admin:' . (string)($admin['admin_id'] ?? 0),
            'principal_account' => (string)($admin['account'] ?? ''),
            'biz_type' => 'kefu_session',
            'biz_id' => 0,
            'request_id' => (string)($p['request_id'] ?? ''),
            'force_refresh' => !empty($p['force_refresh']),
        ];
    }

    /** 任一条话术需人工确认 → 整块提示（前端在卡片上方给一行总提示） */
    private function anyConfirm(array $suggestions): bool
    {
        foreach ($suggestions as $s) {
            if (!empty($s['need_manual_confirm'])) return true;
        }
        return false;
    }

    private function log(string $msg): void
    {
        try {
            Log::error('[v6kefu.ai] ' . $msg);
        } catch (\Throwable $e) {
        }
    }
}
