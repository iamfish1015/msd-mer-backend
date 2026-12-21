<?php
// +----------------------------------------------------------------------
// | 每食达二开：统一通知派发服务（P0 · 1.0.267）
// | 入口：
// |   NoticeDispatchService::fire($eventKey, $ctx, $biz): bool   ← 业务挂点用（返回是否已接管）
// |   (new NoticeDispatchService())->dispatch($eventKey, $biz, $ctx): array  ← 测试/审计用
// | 流程：
// |   开关(msd_notify_v2_enabled，默认 0) → 事件字典(eb_meishida_notify_event)
// |   → 收件人解析（买家/商户管理员/平台角色；去重+排除发起人）
// |   → 模板白名单渲染（转义+脱敏+链接校验）
// |   → 站内信必发（eb_meishida_notice，dedupe_key 唯一，冲突=重复）
// |   → 通道适配器（订阅默认干跑/短信默认关/后台待办与弹窗占位）
// |   → 限流（event+receiver 窗口）→ 日志（eb_meishida_notify_v2_log）
// | 铁律：
// |   1) 任何异常都在内部吞掉，绝不阻断业务主流程；
// |   2) 全局开关=0 时直接返回 handled=false，旧逻辑 100% 不变；
// |   3) 开关=1 且事件 enabled=1 时返回 handled=true，挂点跳过旧站内写（旧订阅链按各自实现保留）；
// |   4) 事件 enabled=0 / 查无事件时写日志；enabled=0 视为 kill switch（handled=true 不再走旧逻辑）；
// |      查无事件按配置缺失处理（handled=false 回退旧逻辑，避免配置遗漏导致通知全丢）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\services\meishida\notice\NoticeChannelAdapterInterface;
use app\common\services\meishida\notice\NoticeEventRepository;
use app\common\services\meishida\notice\NoticeReceiverResolver;
use app\common\services\meishida\notice\NoticeTemplateRenderer;
use app\common\services\meishida\notice\PlatformTodoChannelAdapter;
use app\common\services\meishida\notice\PopupChannelAdapter;
use app\common\services\meishida\notice\SmsChannelAdapter;
use app\common\services\meishida\notice\SubscribeChannelAdapter;
use think\facade\Db;
use think\facade\Log;

class NoticeDispatchService
{
    const NOTICE_TABLE = 'meishida_notice';
    const LOG_TABLE = 'meishida_notify_v2_log';
    const DEDUPE_MAX = 160;

    /** @var NoticeEventRepository */
    protected $events;
    /** @var NoticeTemplateRenderer */
    protected $renderer;
    /** @var NoticeReceiverResolver */
    protected $resolver;
    /** @var array<string,NoticeChannelAdapterInterface> */
    protected $adapters = [];

    public function __construct(
        ?NoticeEventRepository $events = null,
        ?NoticeTemplateRenderer $renderer = null,
        ?NoticeReceiverResolver $resolver = null,
        ?array $adapters = null
    ) {
        $this->events = $events ?: new NoticeEventRepository();
        $this->renderer = $renderer ?: new NoticeTemplateRenderer();
        $this->resolver = $resolver ?: new NoticeReceiverResolver();
        if ($adapters !== null) {
            $this->adapters = $adapters;
        } else {
            $this->adapters = [
                'subscribe' => new SubscribeChannelAdapter(null, $this->events),
                'sms' => new SmsChannelAdapter($this->events),
                'platform' => new PlatformTodoChannelAdapter($this->events),
                'popup' => new PopupChannelAdapter($this->events),
            ];
        }
    }

    /**
     * 业务挂点入口：返回 true=新体系已接管（调用方应跳过旧站内写）；false=未接管（走旧逻辑）。
     * 绝不抛异常。
     */
    public static function fire(string $eventKey, array $ctx = [], array $biz = []): bool
    {
        try {
            $svc = new self();
            $res = $svc->dispatch($eventKey, $biz, $ctx);
            return !empty($res['handled']);
        } catch (\Throwable $e) {
            try {
                Log::error('[notify-v2] fire ' . $eventKey . ' exception: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return false;
        }
    }

    /**
     * 统一派发
     * @param string $eventKey 事件 key（如 join.approved）
     * @param array  $biz      ['type'=>'join_apply','id'=>12]（可省略，按事件字典推断）
     * @param array  $ctx      模板变量/业务上下文
     * @return array{handled:bool,enabled:bool,event_key:string,receivers:int,notices:array,skipped:array}
     */
    public function dispatch(string $eventKey, array $biz = [], array $ctx = []): array
    {
        $eventKey = trim($eventKey);
        $result = ['handled' => false, 'enabled' => false, 'event_key' => $eventKey, 'receivers' => 0, 'notices' => [], 'skipped' => [], 'degraded' => []];

        // 1) 全局开关：默认 0 → 完全走旧逻辑，不写任何表
        if (!$this->events->mainEnabled()) {
            return $result;
        }
        $result['enabled'] = true;

        // 2) 事件字典
        $event = $this->events->get($eventKey);
        if (!$event) {
            $this->logEventSkip($eventKey, 'skip_event_not_found', '事件字典不存在');
            return $result; // handled=false：配置缺失回退旧逻辑
        }
        if ((int)$event['enabled'] !== 1) {
            $this->logEventSkip($eventKey, 'skip_event_disabled', '事件已停用（enabled=0）');
            $result['handled'] = true;
            $result['skipped'][] = 'event_disabled';
            return $result;
        }

        $bizType = (string)($biz['type'] ?? ($event['biz_type'] ?? ''));
        $bizIdVar = (string)($event['biz_id_var'] ?? '');
        $bizId = (string)($biz['id'] ?? '');
        if ($bizId === '' && $bizIdVar !== '' && isset($ctx[$bizIdVar])) {
            $bizId = (string)$ctx[$bizIdVar];
        }
        if ($bizId === '') {
            foreach (['apply_id', 'product_id', 'order_id', 'aftersale_id', 'rfq_id', 'withdraw_id', 'biz_id'] as $k) {
                if (isset($ctx[$k]) && (string)$ctx[$k] !== '') {
                    $bizId = (string)$ctx[$k];
                    break;
                }
            }
        }
        $ctx['event_key'] = $eventKey;
        if (!isset($ctx['biz_id'])) $ctx['biz_id'] = $bizId;
        if (!isset($ctx['biz_type'])) $ctx['biz_type'] = $bizType;

        // 3) 收件人
        $receivers = $this->resolver->resolve($event, $ctx);
        $result['receivers'] = count($receivers);
        if (!$receivers) {
            $this->logEventSkip($eventKey, 'skip_no_receiver', '无可用收件人');
            $result['handled'] = true;
            $result['skipped'][] = 'no_receiver';
            return $result;
        }

        $allowedVars = $event['allowed_vars_arr'] ?? [];
        $now = date('Y-m-d H:i:s');
        $inappPayload = [];

        foreach ($receivers as $receiver) {
            $type = (string)$receiver['type'];
            $uid = (int)$receiver['uid'];
            $isPlatform = $type === 'platform';

            // 4) 渲染（平台收件人可用 platform_* 覆盖模板）
            $titleTpl = $isPlatform && trim((string)($event['platform_title_tpl'] ?? '')) !== ''
                ? (string)$event['platform_title_tpl'] : (string)$event['title_tpl'];
            $bodyTpl = $isPlatform && trim((string)($event['platform_body_tpl'] ?? '')) !== ''
                ? (string)$event['platform_body_tpl'] : (string)$event['body_tpl'];
            $linkTpl = $isPlatform && trim((string)($event['platform_link_page'] ?? '')) !== ''
                ? (string)$event['platform_link_page'] : (string)$event['link_page'];

            $titleR = $this->renderer->renderText($titleTpl, $ctx, $allowedVars, 100);
            $bodyR = $this->renderer->renderText($bodyTpl, $ctx, $allowedVars, 500);
            $title = $titleR['text'] !== '' ? $titleR['text'] : (string)($event['name'] ?: $eventKey);
            $body = $bodyR['text'] !== '' ? $bodyR['text'] : $title;
            $link = $this->renderer->renderLink($linkTpl, $ctx, $allowedVars);
            $rendered = ['title' => $title, 'body' => $body, 'link' => $link, 'unknown' => array_values(array_unique(array_merge($titleR['unknown'], $bodyR['unknown']))), 'blocked' => array_values(array_unique(array_merge($titleR['blocked'], $bodyR['blocked'])))];

            // 5) 幂等键（事件模板 + receiver 后缀）
            $dedupeTpl = trim((string)($event['dedupe_tpl'] ?? ''));
            if ($dedupeTpl === '') $dedupeTpl = '{event_key}:{biz_id}';
            $dedupeBase = $this->renderer->renderDedupe($dedupeTpl, $ctx, $allowedVars);
            $dedupe = $this->buildDedupeKey($dedupeBase !== '' ? $dedupeBase : $eventKey, $type, $uid);

            // 5.1) 精确重复（同 dedupe_key 已落站内）→ 不重发、不重复发通道
            try {
                $existingId = (int)Db::name(self::NOTICE_TABLE)->where('dedupe_key', $dedupe)->value('notice_id');
            } catch (\Throwable $e) {
                $existingId = 0;
            }
            if ($existingId > 0) {
                $this->logDuplicate($this->baseLogRow($event, $bizType, $bizId, $dedupe, $receiver, 'inapp', $existingId, $inappPayload));
                $result['skipped'][] = 'duplicate';
                continue;
            }

            // 5.2) 限流（event + receiver 在窗口内最多 max 条站内 ok）
            $throttle = $event['throttle_arr'] ?? [];
            $window = (int)($throttle['window'] ?? 0);
            $max = (int)($throttle['max'] ?? 0);
            if ($window > 0 && $max > 0) {
                $since = date('Y-m-d H:i:s', time() - $window);
                try {
                    $cnt = (int)Db::name(self::LOG_TABLE)
                        ->where('event_key', $eventKey)
                        ->where('receiver_type', $type)
                        ->where('receiver_uid', $uid)
                        ->where('channel', 'inapp')
                        ->where('status', 'ok')
                        ->where('create_time', '>=', $since)
                        ->count();
                } catch (\Throwable $e) {
                    $cnt = 0;
                }
                if ($cnt >= $max) {
                    $this->logThrottled($this->baseLogRow($event, $bizType, $bizId, $dedupe, $receiver, 'throttle', 0, $inappPayload));
                    $result['skipped'][] = 'throttled';
                    continue;
                }
            }

            // 6) 站内信必发（重试 1 次；唯一键冲突=重复）
            $noticeId = 0;
            $dup = false;
            $lastErr = '';
            $extraJson = $this->buildExtraJson($event, $ctx);
            $row = [
                'uid' => $uid,
                'mer_id' => (int)($receiver['mer_id'] ?? 0) ?: (int)($ctx['mer_id'] ?? 0) ?: (int)($ctx['order_mer_id'] ?? 0),
                'type' => mb_substr((string)(($event['notice_type'] ?? '') ?: 'system'), 0, 32),
                'title' => mb_substr($title, 0, 100),
                'content' => mb_substr($body, 0, 500),
                'link' => mb_substr($link, 0, 255),
                'is_read' => 0,
                'create_time' => $now,
                'event_key' => $eventKey,
                'receiver_type' => $type,
                'category' => mb_substr((string)(($event['category'] ?? '') ?: 'system'), 0, 16),
                'biz_type' => mb_substr($bizType, 0, 32),
                'biz_id' => mb_substr($bizId, 0, 64),
                'dedupe_key' => $dedupe,
                'priority' => (int)$event['priority'],
                'read_at' => null,
                'extra_json' => $extraJson,
            ];
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                try {
                    $noticeId = (int)Db::name(self::NOTICE_TABLE)->insertGetId($row);
                    break;
                } catch (\Throwable $e) {
                    if ($this->isDuplicateError($e)) {
                        $dup = true;
                        break;
                    }
                    $lastErr = $e->getMessage();
                    if ($attempt === 1) usleep(20000);
                }
            }
            if ($dup) {
                try {
                    $existingId = (int)Db::name(self::NOTICE_TABLE)->where('dedupe_key', $dedupe)->value('notice_id');
                } catch (\Throwable $e) {
                    $existingId = 0;
                }
                $this->logDuplicate($this->baseLogRow($event, $bizType, $bizId, $dedupe, $receiver, 'inapp', $existingId, $inappPayload));
                $result['skipped'][] = 'duplicate';
                continue;
            }
            if ($noticeId <= 0) {
                $this->logWrite($this->baseLogRow($event, $bizType, $bizId, $dedupe, $receiver, 'inapp', 0, $inappPayload + ['render_unknown' => $rendered['unknown'], 'render_blocked' => $rendered['blocked']])
                    + ['status' => 'fail_exception', 'error' => mb_substr($lastErr !== '' ? $lastErr : '站内信写入失败', 0, 255), 'elapsed_ms' => 0]);
                $result['skipped'][] = 'inapp_failed';
                continue;
            }
            $result['notices'][] = $noticeId;
            $inappLogPayload = ['link' => $link, 'title' => $title, 'priority' => (int)$event['priority'], 'event_version' => (int)$event['version'], 'render_unknown' => $rendered['unknown'], 'render_blocked' => $rendered['blocked']];
            $this->logWrite($this->baseLogRow($event, $bizType, $bizId, $dedupe, $receiver, 'inapp', $noticeId, $inappLogPayload)
                + ['status' => 'ok', 'elapsed_ms' => 0]);

            // 7) 通道适配器（订阅/短信/后台待办/弹窗；默认干跑/关闭占位）
            $channels = $event['channels_arr'] ?? [];
            foreach (['subscribe', 'sms', 'platform', 'popup'] as $ch) {
                if (empty($channels[$ch])) continue;
                if (($ch === 'subscribe' || $ch === 'sms') && $type !== 'user') continue;
                if ($ch === 'platform' && $type !== 'platform') continue;
                $adapter = $this->adapters[$ch] ?? null;
                if (!$adapter) continue;
                $t0 = microtime(true);
                try {
                    $r = $adapter->send($event, $receiver, $ctx, $dedupe, $bizId);
                } catch (\Throwable $e) {
                    $r = ['status' => 'fail_exception', 'errcode' => -1, 'error' => $e->getMessage(), 'payload' => []];
                }
                $elapsed = (int)round((microtime(true) - $t0) * 1000);
                $status = (string)($r['status'] ?? 'fail_exception');
                $payload = is_array($r['payload'] ?? null) ? $r['payload'] : [];
                // 降级标记：通道未成功（订阅/短信/待办/弹窗）时，标记「已降级到站内信」及原因。
                // 站内信在本方法第 6 步已必发成功（$noticeId>0），此处只补日志语义，不再改业务。
                if (!in_array($status, ['ok', 'dry_run'], true)) {
                    $payload['degrade'] = [
                        'channel' => $ch,
                        'status' => mb_substr($status, 0, 32),
                        'errcode' => (int)($r['errcode'] ?? 0),
                        'fallback' => 'inapp',
                        'notice_id' => $noticeId,
                        'delivered' => $noticeId > 0,
                        'reason' => $this->degradeReason($status, (string)($r['error'] ?? '')),
                    ];
                    $result['degraded'][] = $ch . ':' . $status;
                }
                $this->logWrite($this->baseLogRow($event, $bizType, $bizId, $dedupe, $receiver, $ch, $noticeId, $payload) + [
                    'status' => mb_substr($status, 0, 32),
                    'errcode' => (int)($r['errcode'] ?? 0),
                    'error' => mb_substr((string)($r['error'] ?? ''), 0, 255),
                    'elapsed_ms' => $elapsed,
                ]);
                if (!in_array($status, ['ok', 'dry_run'], true)) {
                    $result['skipped'][] = $ch . ':' . $status;
                }
            }
        }

        $result['handled'] = true;
        return $result;
    }

    /** 是否启用新派发（全局开关） */
    public function enabled(): bool
    {
        return $this->events->mainEnabled();
    }

    /** 幂等键：base + :receiver_type:uid；超长时截断+hash 保唯一 */
    protected function buildDedupeKey(string $base, string $type, int $uid): string
    {
        $base = trim($base);
        if ($base === '') $base = 'event';
        $suffix = ':' . $type . ':' . $uid;
        $full = $base . $suffix;
        if (mb_strlen($full) > self::DEDUPE_MAX) {
            $full = mb_substr($base, 0, self::DEDUPE_MAX - strlen($suffix) - 13) . ':' . substr(md5($base), 0, 12) . $suffix;
        }
        return $full;
    }

    protected function baseLogRow(array $event, string $bizType, string $bizId, string $dedupe, array $receiver, string $channel, int $noticeId, array $payload): array
    {
        return [
            'event_key' => (string)$event['event_key'],
            'biz_type' => mb_substr($bizType, 0, 32),
            'biz_id' => mb_substr($bizId, 0, 64),
            'dedupe_key' => $dedupe,
            'receiver_type' => (string)$receiver['type'],
            'receiver_uid' => (int)$receiver['uid'],
            'notice_id' => $noticeId,
            'channel' => $channel,
            'payload_json' => $this->jsonSafe($payload),
            'create_time' => date('Y-m-d H:i:s'),
        ];
    }

    /** 写/更新日志行（唯一键 dedupe_key+channel） */
    protected function logWrite(array $row): void
    {
        try {
            Db::name(self::LOG_TABLE)->insert($row);
        } catch (\Throwable $e) {
            try {
                $upd = [
                    'status' => (string)($row['status'] ?? ''),
                    'errcode' => (int)($row['errcode'] ?? 0),
                    'error' => (string)($row['error'] ?? ''),
                    'elapsed_ms' => (int)($row['elapsed_ms'] ?? 0),
                    'payload_json' => (string)($row['payload_json'] ?? ''),
                    'update_time' => date('Y-m-d H:i:s'),
                ];
                if ((int)($row['notice_id'] ?? 0) > 0) $upd['notice_id'] = (int)$row['notice_id'];
                Db::name(self::LOG_TABLE)
                    ->where('dedupe_key', (string)$row['dedupe_key'])
                    ->where('channel', (string)$row['channel'])
                    ->inc('attempts')->update($upd);
            } catch (\Throwable $ignore) {
                $this->safeLog('log write fail: ' . $ignore->getMessage());
            }
        }
    }

    /** 记录重复触发（唯一键已存在 → dup_count+1；保留原 status） */
    protected function logDuplicate(array $row): void
    {
        $row['status'] = 'skip_duplicate';
        $row['dup_count'] = 1;
        $row['error'] = '幂等键已存在，跳过重复派发';
        try {
            Db::name(self::LOG_TABLE)->insert($row);
        } catch (\Throwable $e) {
            try {
                Db::name(self::LOG_TABLE)
                    ->where('dedupe_key', (string)$row['dedupe_key'])
                    ->where('channel', (string)$row['channel'])
                    ->inc('dup_count')->update(['update_time' => date('Y-m-d H:i:s')]);
            } catch (\Throwable $ignore) {
                $this->safeLog('log duplicate fail: ' . $ignore->getMessage());
            }
        }
    }

    /** 限流跳过日志（channel=throttle，独立于 inapp 日志行） */
    protected function logThrottled(array $row): void
    {
        $row['status'] = 'skip_throttled';
        $row['error'] = '事件+收件人频控窗口内已达上限';
        $row['dup_count'] = 1;
        try {
            Db::name(self::LOG_TABLE)->insert($row);
        } catch (\Throwable $e) {
            try {
                Db::name(self::LOG_TABLE)
                    ->where('dedupe_key', (string)$row['dedupe_key'])
                    ->where('channel', 'throttle')
                    ->inc('dup_count')->update(['update_time' => date('Y-m-d H:i:s')]);
            } catch (\Throwable $ignore) {
                $this->safeLog('log throttle fail: ' . $ignore->getMessage());
            }
        }
    }

    /** 事件级跳过日志（channel=event） */
    protected function logEventSkip(string $eventKey, string $status, string $error): void
    {
        try {
            $dedupe = 'event:' . $eventKey;
            $base = [
                'event_key' => $eventKey,
                'biz_type' => '',
                'biz_id' => '',
                'dedupe_key' => $dedupe,
                'receiver_type' => 'system',
                'receiver_uid' => 0,
                'notice_id' => 0,
                'channel' => 'event',
                'status' => $status,
                'errcode' => 0,
                'error' => mb_substr($error, 0, 255),
                'elapsed_ms' => 0,
                'attempts' => 1,
                'dup_count' => 1,
                'payload_json' => '',
                'create_time' => date('Y-m-d H:i:s'),
            ];
            try {
                Db::name(self::LOG_TABLE)->insert($base);
            } catch (\Throwable $e) {
                Db::name(self::LOG_TABLE)->where('dedupe_key', $dedupe)->where('channel', 'event')
                    ->inc('dup_count')->update(['status' => $status, 'error' => mb_substr($error, 0, 255), 'update_time' => date('Y-m-d H:i:s')]);
            }
        } catch (\Throwable $e) {
            $this->safeLog('log event skip fail: ' . $e->getMessage());
        }
    }

    protected function isDuplicateError(\Throwable $e): bool
    {
        $msg = $e->getMessage();
        $code = (string)$e->getCode();
        return $code === '23000' || stripos($msg, 'Duplicate entry') !== false || stripos($msg, 'uk_notice_dedupe') !== false || stripos($msg, 'Integrity constraint') !== false;
    }

    /** 安全 JSON：脱敏手机号/证件号，限制长度 */
    protected function jsonSafe(array $payload): string
    {
        try {
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\Throwable $e) {
            return '';
        }
        $json = NoticeTemplateRenderer::maskSensitive((string)$json);
        return mb_substr($json, 0, 2000);
    }

    /** extra_json：仅存白名单变量最小上下文（脱敏、不含敏感字段） */
    protected function buildExtraJson(array $event, array $ctx): string
    {
        $extra = ['event_key' => (string)$event['event_key'], 'v' => (int)$event['version']];
        $keys = array_values(array_unique(array_merge($event['allowed_vars_arr'] ?? [], ['result', 'biz_id'])));
        foreach ($keys as $k) {
            if ($k === 'event_key' || $k === 'biz_type') continue;
            if (!array_key_exists($k, $ctx)) continue;
            $v = $ctx[$k];
            if (is_scalar($v)) {
                $s = NoticeTemplateRenderer::maskSensitive(strip_tags((string)$v));
                $extra[$k] = mb_substr($s, 0, 80);
            }
        }
        try {
            return mb_substr((string)json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 1000);
        } catch (\Throwable $e) {
            return '';
        }
    }

    protected function safeLog(string $msg): void
    {
        try {
            Log::error('[notify-v2] ' . $msg);
        } catch (\Throwable $ignore) {
        }
    }

    /**
     * 降级原因（写进 payload_json.degrade.reason，便于运营在发送记录里直接看懂为何没外发）。
     * 约定：任何非 ok/dry_run 的通道状态都意味着「已降级到站内信」，站内信必达。
     */
    protected function degradeReason(string $status, string $error = ''): string
    {
        $map = [
            'skip_no_openid' => '收件人无小程序 openid（账号未绑定微信），订阅消息不发送',
            'skip_no_template' => '订阅模板未配置或 template_id 为空',
            'skip_disabled' => '订阅模板未启用（notify_config.status=0）',
            'skip_no_data' => '模板字段映射缺失（槽位不全），不发起注定失败的调用',
            'skip_throttled' => '订阅频控窗口内已达上限',
            'skip_duplicate' => '同幂等键已有发送记录，跳过重复外发',
            'skip_not_supported' => '该收件人类型不支持此通道',
            'fail_errcode' => '微信接口返回非 0 errcode（详见 error 字段）',
            'fail_exception' => '调用外部通道异常（网络/签名等）',
        ];
        $text = $map[$status] ?? ('通道未成功（' . $status . '）');
        return mb_substr($text, 0, 160);
    }
}
