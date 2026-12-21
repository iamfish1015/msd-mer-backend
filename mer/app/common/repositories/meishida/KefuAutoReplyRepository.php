<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 自动回复 · 数据访问层
// +----------------------------------------------------------------------
// | 三张新表（见 patch/sql/01-autoreply-tables.sql）：
// |   eb_meishida_kefu_ai_reply     每次自动回复尝试流水（发了/被拦/转人工/失败）
// |   eb_meishida_kefu_ai_merchant  单商户开关与熔断状态（缺行 = 默认开，全开放口径）
// |   eb_meishida_kefu_ai_complaint 买家/运营投诉（24h>=2 自动熔断）
// |
// | 不改核心 IM 表：AI 消息仍在 eb_store_service_log，由 ai_log_id 关联并回读 sender_type。
// | 所有读方法都做了 try/catch：AI 链路任何异常都不能阻断买家发消息/人工回复主流程。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class KefuAutoReplyRepository
{
    const TABLE_REPLY = 'meishida_kefu_ai_reply';
    const TABLE_MERCHANT = 'meishida_kefu_ai_merchant';
    const TABLE_COMPLAINT = 'meishida_kefu_ai_complaint';
    const TABLE_SERVICE_LOG = 'store_service_log';
    const TABLE_NOTICE = 'meishida_notice';
    const TABLE_AI_LOG = 'meishida_ai_task_log';
    const TABLE_STAFF = 'meishida_merchant_staff';

    /** 统计 24h 投诉的窗口（秒） */
    const COMPLAINT_WINDOW = 86400;
    /** 熔断阈值：24h 投诉 >= 2 */
    const CIRCUIT_THRESHOLD = 2;

    /** 自动回复相关 AI 任务（日消费/告警统计口径） */
    const AI_TASKS = ['v6.kefu.autoreply', 'v6.kefu.suggest', 'v6.kefu.summary'];

    // ==================================================================
    // 配置（平台总闸 / Kill Switch）
    // ==================================================================

    /** 读配置：直查库、不吃缓存（Kill Switch 要 10 秒内生效，不能被配置缓存拖住） */
    public function cfg(string $key, string $default = ''): string
    {
        try {
            $v = Db::name('system_config_value')->where('mer_id', 0)->where('config_key', $key)->value('value');
            if ($v === null) return $default;
            return trim((string)$v);
        } catch (\Throwable $e) {
            return $default;
        }
    }

    public function setCfg(string $key, string $value): void
    {
        $exists = Db::name('system_config_value')->where('mer_id', 0)->where('config_key', $key)->find();
        if ($exists) {
            Db::name('system_config_value')->where('mer_id', 0)->where('config_key', $key)->update(['value' => (string)$value]);
            return;
        }
        try {
            Db::name('system_config_value')->insert([
                'config_key' => mb_substr($key, 0, 32),
                'value' => (string)$value,
                'mer_id' => 0,
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 并发下唯一键冲突：改为更新
            Db::name('system_config_value')->where('mer_id', 0)->where('config_key', $key)->update(['value' => (string)$value]);
        }
    }

    /** 平台级开关快照 */
    public function switchState(): array
    {
        $kill = $this->cfg('msd_ai_kefu_kill_switch', '0') === '1';
        $autoreply = $this->cfg('msd_ai_kefu_autoreply_enabled', '1') === '1';
        $gateway = $this->cfg('msd_ai_gateway_enabled', '1') === '1';
        $ai = $this->cfg('msd_ai_enabled', '1') === '1';
        return [
            'autoreply_enabled' => $autoreply,
            'kill_switch' => $kill,
            'gateway_enabled' => $gateway,
            'ai_enabled' => $ai,
            'effective' => $autoreply && !$kill && $gateway && $ai,
            'rate_limit_hour' => (int)($this->cfg('msd_ai_kefu_rate_limit_hour', '50') ?: 50),
            'daily_alert_cny' => (float)($this->cfg('msd_ai_kefu_daily_alert', '100') ?: 100),
            'token_alert' => (int)($this->cfg('msd_ai_kefu_token_alert', '5000') ?: 5000),
            'checked_at' => date('Y-m-d H:i:s'),
        ];
    }

    /** 飞书/企微群机器人 webhook（沿用既有 AI 告警键） */
    public function alertWebhook(): string
    {
        return $this->cfg('msd_ai_alert_webhook', '');
    }

    // ==================================================================
    // 单商户开关 / 熔断
    // ==================================================================

    /** 单商户状态（缺行 = 默认开 + auto；全开放口径，不要求提前建行） */
    public function merchantState(int $merId): array
    {
        $default = [
            'mer_id' => $merId,
            'autoreply_enabled' => 1,
            'mode' => 'auto',
            'circuit_open' => 0,
            'circuit_at' => null,
            'circuit_reason' => '',
            'complaint_24h' => 0,
            'updated_at' => null,
            'exists' => false,
        ];
        try {
            $row = Db::name(self::TABLE_MERCHANT)->where('mer_id', $merId)->find();
            if (!$row) return $default;
            return [
                'mer_id' => (int)$row['mer_id'],
                'autoreply_enabled' => (int)$row['autoreply_enabled'],
                'mode' => (string)$row['mode'],
                'circuit_open' => (int)$row['circuit_open'],
                'circuit_at' => $row['circuit_at'],
                'circuit_reason' => (string)$row['circuit_reason'],
                'complaint_24h' => (int)$row['complaint_24h'],
                'updated_at' => $row['updated_at'],
                'exists' => true,
            ];
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /** 写单商户状态（不存在则插） */
    public function saveMerchantState(int $merId, array $patch): array
    {
        $row = Db::name(self::TABLE_MERCHANT)->where('mer_id', $merId)->find();
        $data = [
            'autoreply_enabled' => isset($patch['autoreply_enabled']) ? ((int)$patch['autoreply_enabled'] ? 1 : 0) : 1,
            'mode' => (string)($patch['mode'] ?? 'auto'),
            'circuit_open' => isset($patch['circuit_open']) ? ((int)$patch['circuit_open'] ? 1 : 0) : 0,
            'circuit_at' => $patch['circuit_at'] ?? null,
            'circuit_reason' => mb_substr((string)($patch['circuit_reason'] ?? ''), 0, 200),
            'complaint_24h' => (int)($patch['complaint_24h'] ?? 0),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($row) {
            Db::name(self::TABLE_MERCHANT)->where('mer_id', $merId)->update($data);
        } else {
            $data['mer_id'] = $merId;
            Db::name(self::TABLE_MERCHANT)->insert($data);
        }
        return $this->merchantState($merId);
    }

    /**
     * 单商户关/开自动回复。
     * 熔断中的商户不允许自己重新打开（必须平台 reset），防止绕过熔断。
     */
    public function setMerchantEnabled(int $merId, bool $enabled, string $operator = '', string $reason = ''): array
    {
        $cur = $this->merchantState($merId);
        if ($enabled && (int)$cur['circuit_open'] === 1) {
            throw new \RuntimeException('该商户已熔断（24h 投诉 >= ' . self::CIRCUIT_THRESHOLD . '），需平台解除后才能重开');
        }
        return $this->saveMerchantState($merId, [
            'autoreply_enabled' => $enabled ? 1 : 0,
            'mode' => $enabled ? 'auto' : 'suggest_only',
            'circuit_open' => (int)$cur['circuit_open'],
            'circuit_at' => $cur['circuit_at'],
            'circuit_reason' => $enabled ? '' : mb_substr($reason !== '' ? $reason : ('手动关闭 by ' . $operator), 0, 200),
            'complaint_24h' => (int)$cur['complaint_24h'],
        ]);
    }

    /** 打开熔断：降为 suggest_only（只建议，不自动发） */
    public function openCircuit(int $merId, string $reason): array
    {
        $cur = $this->merchantState($merId);
        return $this->saveMerchantState($merId, [
            'autoreply_enabled' => 0,
            'mode' => 'suggest_only',
            'circuit_open' => 1,
            'circuit_at' => date('Y-m-d H:i:s'),
            'circuit_reason' => mb_substr($reason, 0, 200),
            'complaint_24h' => (int)$cur['complaint_24h'],
        ]);
    }

    /** 平台解除熔断（恢复自动回复） */
    public function resetCircuit(int $merId): array
    {
        return $this->saveMerchantState($merId, [
            'autoreply_enabled' => 1,
            'mode' => 'auto',
            'circuit_open' => 0,
            'circuit_at' => null,
            'circuit_reason' => '',
            'complaint_24h' => $this->complaints24h($merId),
        ]);
    }

    // ==================================================================
    // 尝试流水
    // ==================================================================

    /** 记录一次尝试（发/拦/转人工/失败），返回流水 id */
    public function record(array $d): int
    {
        try {
            return (int)Db::name(self::TABLE_REPLY)->insertGetId([
                'mer_id' => (int)($d['mer_id'] ?? 0),
                'uid' => (int)($d['uid'] ?? 0),
                'buyer_log_id' => (int)($d['buyer_log_id'] ?? 0),
                'ai_log_id' => (int)($d['ai_log_id'] ?? 0),
                'trace_id' => mb_substr((string)($d['trace_id'] ?? ''), 0, 40),
                'intent' => mb_substr((string)($d['intent'] ?? ''), 0, 24),
                'intent_text' => mb_substr((string)($d['intent_text'] ?? ''), 0, 32),
                'status' => mb_substr((string)($d['status'] ?? ''), 0, 16),
                'block_reason' => mb_substr((string)($d['block_reason'] ?? ''), 0, 32),
                'reply_text' => mb_substr((string)($d['reply_text'] ?? ''), 0, 500),
                'model' => mb_substr((string)($d['model'] ?? ''), 0, 48),
                'tokens_in' => (int)($d['tokens_in'] ?? 0),
                'tokens_out' => (int)($d['tokens_out'] ?? 0),
                'cost_cny' => round((float)($d['cost_cny'] ?? 0), 6),
                'gate_json' => isset($d['gate_json']) ? json_encode($d['gate_json'], JSON_UNESCAPED_UNICODE) : null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            $this->log('record fail: ' . $e->getMessage());
            return 0;
        }
    }

    /** 回填「已发出」的消息 id / trace */
    public function markSent(int $id, int $aiLogId, string $traceId = ''): void
    {
        if ($id <= 0) return;
        try {
            $upd = ['ai_log_id' => $aiLogId, 'status' => 'sent'];
            if ($traceId !== '') $upd['trace_id'] = mb_substr($traceId, 0, 40);
            Db::name(self::TABLE_REPLY)->where('id', $id)->update($upd);
        } catch (\Throwable $e) {
            $this->log('markSent fail: ' . $e->getMessage());
        }
    }

    /**
     * 给消息行补 sender_type / ai_label（买家端「AI 自动回复」标识的真源）。
     * 入参：service_log 行数组（至少含 service_log_id + send_type）
     * 出参：每行加 sender_type（buyer/service/ai）+ ai_label（AI 自动回复 / 空）
     */
    public function decorateMessages(array $rows): array
    {
        if (!$rows) return [];
        $ids = [];
        foreach ($rows as $r) {
            $id = (int)($r['service_log_id'] ?? 0);
            if ($id > 0) $ids[] = $id;
        }
        $aiMap = [];
        if ($ids) {
            try {
                $list = Db::name(self::TABLE_REPLY)->whereIn('ai_log_id', array_values(array_unique($ids)))
                    ->where('status', 'sent')
                    ->field('ai_log_id,intent,intent_text,id')
                    ->select()->toArray();
                foreach ($list as $one) {
                    $aiMap[(int)$one['ai_log_id']] = [
                        'ai_reply_id' => (int)$one['id'],
                        'intent' => (string)$one['intent'],
                        'intent_text' => (string)$one['intent_text'],
                    ];
                }
            } catch (\Throwable $e) {
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int)($r['service_log_id'] ?? 0);
            $sendType = (int)($r['send_type'] ?? 0);
            $isAi = isset($aiMap[$id]);
            $r['sender_type'] = $isAi ? 'ai' : ($sendType === 1 ? 'service' : 'buyer');
            $r['ai_label'] = $isAi ? 'AI 自动回复' : '';
            $r['ai_intent'] = $isAi ? $aiMap[$id]['intent'] : '';
            $r['ai_intent_text'] = $isAi ? $aiMap[$id]['intent_text'] : '';
            $r['ai_reply_id'] = $isAi ? $aiMap[$id]['ai_reply_id'] : 0;
            $out[] = $r;
        }
        return $out;
    }

    /** 某条消息是否 AI 发的（会话列表最后一条展示用） */
    public function aiMetaOfMessage(int $logId): array
    {
        if ($logId <= 0) return [];
        try {
            $row = Db::name(self::TABLE_REPLY)->where('ai_log_id', $logId)->where('status', 'sent')->find();
            if (!$row) return [];
            return [
                'sender_type' => 'ai',
                'ai_label' => 'AI 自动回复',
                'intent' => (string)$row['intent'],
                'intent_text' => (string)$row['intent_text'],
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }

    // ==================================================================
    // 投诉 / 熔断统计
    // ==================================================================

    public function addComplaint(int $merId, int $uid, int $aiReplyId, int $aiLogId, string $source, string $reason, string $operator = ''): int
    {
        $id = (int)Db::name(self::TABLE_COMPLAINT)->insertGetId([
            'mer_id' => $merId,
            'uid' => $uid,
            'ai_reply_id' => $aiReplyId,
            'ai_log_id' => $aiLogId,
            'source' => mb_substr($source, 0, 16),
            'reason' => mb_substr($reason, 0, 255),
            'operator' => mb_substr($operator, 0, 64),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    public function complaints24h(int $merId): int
    {
        try {
            $since = date('Y-m-d H:i:s', time() - self::COMPLAINT_WINDOW);
            return (int)Db::name(self::TABLE_COMPLAINT)->where('mer_id', $merId)->where('created_at', '>=', $since)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 该会话（商户+买家）24h 内是否有投诉：有 → 本会话不再自动回复（投诉即转人工） */
    public function sessionComplaint24h(int $merId, int $uid): int
    {
        try {
            $since = date('Y-m-d H:i:s', time() - self::COMPLAINT_WINDOW);
            return (int)Db::name(self::TABLE_COMPLAINT)->where('mer_id', $merId)->where('uid', $uid)->where('created_at', '>=', $since)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 投诉后判定是否熔断：24h 投诉 >= 2 → 该商户自动降为 suggest_only。
     * @return array{complaint_24h:int,circuit_open:bool,state:array}
     */
    public function openCircuitIfNeeded(int $merId, string $reason = ''): array
    {
        $n = $this->complaints24h($merId);
        try {
            Db::name(self::TABLE_MERCHANT)->where('mer_id', $merId)->update(['complaint_24h' => $n]);
        } catch (\Throwable $e) {
        }
        $cur = $this->merchantState($merId);
        if ($n >= self::CIRCUIT_THRESHOLD && (int)$cur['circuit_open'] !== 1) {
            $msg = $reason !== '' ? $reason : ('24 小时内投诉 ' . $n . ' 次，自动熔断为「只建议」');
            $state = $this->openCircuit($merId, $msg);
            return ['complaint_24h' => $n, 'circuit_open' => true, 'state' => $state];
        }
        return ['complaint_24h' => $n, 'circuit_open' => (int)$cur['circuit_open'] === 1, 'state' => $cur];
    }

    // ==================================================================
    // 会话上下文 / 频率
    // ==================================================================

    /** 最近 N 条文字消息（时间正序） */
    public function recentMessages(int $merId, int $uid, int $limit = 8): array
    {
        $limit = max(1, min(20, $limit));
        try {
            $rows = Db::name(self::TABLE_SERVICE_LOG)->where('mer_id', $merId)->where('uid', $uid)
                ->where('msn_type', 1)->order('service_log_id DESC')->limit($limit * 2)->select()->toArray();
            $rows = array_reverse($rows);
            $out = [];
            foreach ($rows as $r) {
                $text = trim((string)($r['msn'] ?? ''));
                if ($text === '') continue;
                $out[] = [
                    'service_log_id' => (int)$r['service_log_id'],
                    'send_type' => (int)$r['send_type'],
                    'role' => (int)$r['send_type'] === 1 ? 'service' : 'buyer',
                    'content' => mb_substr($text, 0, 120),
                    'create_time' => (string)$r['create_time'],
                ];
            }
            return array_slice($out, -$limit);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 会话最后一条文字消息 id（判定「买家消息后有没有人回过」） */
    public function latestMessageId(int $merId, int $uid): int
    {
        try {
            return (int)Db::name(self::TABLE_SERVICE_LOG)->where('mer_id', $merId)->where('uid', $uid)
                ->where('msn_type', 1)->max('service_log_id');
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 商户每小时自动回复配额（Cache 计数；Cache 不可用时不限） */
    public function hourCount(int $merId): int
    {
        try {
            return (int)Cache::get($this->hourKey($merId), 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function hourIncr(int $merId): void
    {
        try {
            $key = $this->hourKey($merId);
            $n = (int)Cache::get($key, 0) + 1;
            Cache::set($key, $n, 3600);
        } catch (\Throwable $e) {
        }
    }

    private function hourKey(int $merId): string
    {
        return 'msd_kefu_ar_hour_' . $merId . '_' . date('YmdH');
    }

    /** 同会话 60 秒冷却（防重复/防抖） */
    public function sessionCooling(int $merId, int $uid): bool
    {
        try {
            return (bool)Cache::get('msd_kefu_ar_cool_' . $merId . '_' . $uid, false);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function markSessionCooling(int $merId, int $uid, int $seconds = 60): void
    {
        try {
            Cache::set('msd_kefu_ar_cool_' . $merId . '_' . $uid, 1, max(5, $seconds));
        } catch (\Throwable $e) {
        }
    }

    // ==================================================================
    // 统计 / 通知
    // ==================================================================

    /** 今日 AI 客服消费（元）与 token（三任务合计） */
    public function todayCost(): array
    {
        $since = date('Y-m-d 00:00:00');
        try {
            $row = Db::name(self::TABLE_AI_LOG)->whereIn('task', self::AI_TASKS)->where('create_time', '>=', $since)
                ->field('SUM(cost_cny) AS cost, SUM(tokens_in+tokens_out) AS tokens, COUNT(*) AS calls')
                ->find();
            return [
                'cost_cny' => round((float)($row['cost'] ?? 0), 6),
                'tokens' => (int)($row['tokens'] ?? 0),
                'calls' => (int)($row['calls'] ?? 0),
                'since' => $since,
            ];
        } catch (\Throwable $e) {
            return ['cost_cny' => 0.0, 'tokens' => 0, 'calls' => 0, 'since' => $since];
        }
    }

    /** 最近 N 小时自动回复尝试统计 */
    public function attemptsStats(int $hours = 24): array
    {
        $since = date('Y-m-d H:i:s', time() - max(1, $hours) * 3600);
        $out = ['since' => $since, 'total' => 0, 'by_status' => [], 'by_intent' => [], 'sent' => 0, 'blocked' => 0];
        try {
            $rows = Db::name(self::TABLE_REPLY)->where('created_at', '>=', $since)
                ->field('status,intent,COUNT(*) AS c,SUM(cost_cny) AS cost')->group('status,intent')->select()->toArray();
            $byStatus = [];
            $byIntent = [];
            $total = 0;
            $sent = 0;
            $blocked = 0;
            foreach ($rows as $r) {
                $c = (int)$r['c'];
                $total += $c;
                $s = (string)$r['status'];
                $byStatus[$s] = ($byStatus[$s] ?? 0) + $c;
                $i = (string)$r['intent'];
                if ($i !== '') $byIntent[$i] = ($byIntent[$i] ?? 0) + $c;
                if ($s === 'sent') $sent += $c;
                if ($s === 'blocked') $blocked += $c;
            }
            $out['total'] = $total;
            $out['by_status'] = $byStatus;
            $out['by_intent'] = $byIntent;
            $out['sent'] = $sent;
            $out['blocked'] = $blocked;
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** 商户级开关列表（平台后台展示/调整） */
    public function merchantList(int $page, int $pageSize, string $keyword = ''): array
    {
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        try {
            $q = Db::name(self::TABLE_MERCHANT)->alias('m')->leftJoin('merchant mer', 'mer.mer_id=m.mer_id')
                ->field('m.*,mer.mer_name');
            if ($keyword !== '') {
                $q->where(function ($sub) use ($keyword) {
                    $sub->whereLike('mer.mer_name', '%' . $keyword . '%')->whereOr('m.mer_id', (int)$keyword);
                });
            }
            $total = (int)(clone $q)->count();
            $rows = $q->order('m.mer_id asc')->page($page, $pageSize)->select()->toArray();
            foreach ($rows as &$r) {
                $r['mer_name'] = (int)$r['mer_id'] === 0 ? '每食达平台客服' : (string)($r['mer_name'] ?? ('商户#' . $r['mer_id']));
                $r['complaint_24h'] = $this->complaints24h((int)$r['mer_id']);
            }
            unset($r);
            return ['list' => $rows, 'total' => $total];
        } catch (\Throwable $e) {
            return ['list' => [], 'total' => 0];
        }
    }

    /** 某会话最近一条已发出的 AI 回复（买家投诉时可不传 id，默认投诉最近一条） */
    public function latestSentReply(int $merId, int $uid): array
    {
        try {
            $row = Db::name(self::TABLE_REPLY)->where('mer_id', $merId)->where('uid', $uid)
                ->where('status', 'sent')->order('id desc')->find();
            return $row ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 商户名（自动回复提示词里用；平台队列=每食达平台客服） */
    public function merchantName(int $merId): string
    {
        if ($merId <= 0) return '每食达平台客服';
        try {
            $name = Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
            return $name === null ? ('商户#' . $merId) : (string)$name;
        } catch (\Throwable $e) {
            return '商户#' . $merId;
        }
    }

    /** 商户店主 uid（站内通知接收人） */
    public function merchantOwners(int $merId): array
    {
        try {
            $uids = Db::name(self::TABLE_STAFF)->where('mer_id', $merId)->where('is_del', 0)->where('role', 1)->column('uid');
            return array_values(array_unique(array_filter(array_map('intval', (array)$uids))));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 写站内通知（买家/商户/平台统一走 eb_meishida_notice） */
    public function notice(int $uid, int $merId, string $type, string $title, string $content, string $link = '', string $receiverType = 'user', string $eventKey = '', string $bizType = '', string $bizId = '', ?string $dedupeKey = null, int $priority = 1, ?array $extra = null): int
    {
        try {
            return (int)Db::name(self::TABLE_NOTICE)->insertGetId([
                'uid' => $uid,
                'mer_id' => $merId,
                'type' => mb_substr($type, 0, 32),
                'title' => mb_substr($title, 0, 100),
                'content' => mb_substr($content, 0, 500),
                'link' => mb_substr($link, 0, 255),
                'is_read' => 0,
                'create_time' => date('Y-m-d H:i:s'),
                'event_key' => mb_substr($eventKey, 0, 64),
                'receiver_type' => $receiverType,
                'category' => 'system',
                'biz_type' => mb_substr($bizType, 0, 32),
                'biz_id' => mb_substr($bizId, 0, 64),
                'dedupe_key' => $dedupeKey,
                'priority' => $priority,
                'extra_json' => $extra !== null ? json_encode($extra, JSON_UNESCAPED_UNICODE) : null,
            ]);
        } catch (\Throwable $e) {
            // 唯一键冲突（同一天已告警过）视为已发，不算失败
            $this->log('notice skip: ' . $e->getMessage());
            return 0;
        }
    }

    /** 平台超管 admin_id 列表 */
    public function platformAdminIds(): array
    {
        try {
            $ids = Db::name('system_admin')->where('level', 0)->where('status', 1)->where('is_del', 0)
                ->order('admin_id', 'asc')->limit(5)->column('admin_id');
            $ids = array_values(array_filter(array_map('intval', (array)$ids)));
            if ($ids) return $ids;
        } catch (\Throwable $e) {
        }
        return [1];
    }

    /** 企业微信群机器人推送（沿用既有 msd_ai_alert_webhook；失败不抛） */
    public function postWebhook(string $url, string $title, string $body): bool
    {
        if ($url === '' || !preg_match('#^https://#i', $url) || !function_exists('curl_init')) return false;
        $payload = json_encode([
            'msgtype' => 'markdown',
            'markdown' => ['content' => '**' . $title . "**\n" . $body],
        ], JSON_UNESCAPED_UNICODE);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $http !== 200) return false;
        $j = json_decode((string)$resp, true);
        return is_array($j) && (int)($j['errcode'] ?? -1) === 0;
    }

    private function log(string $msg): void
    {
        try {
            Log::warning('[kefu.autoreply] ' . $msg);
        } catch (\Throwable $e) {
        }
    }
}
