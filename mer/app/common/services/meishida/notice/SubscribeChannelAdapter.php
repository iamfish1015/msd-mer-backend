<?php
// +----------------------------------------------------------------------
// | 每食达二开：订阅消息通道适配器（P0 · 1.0.267；1.0.269 真打通增强）
// | 复用：eb_meishida_notify_config（template_id/page/fields_json/status）
// |       + MiniProgram::sendSubscribeTemlate；不新增发送器、不新增模板。
// | 1.0.269 增强：
// |   1) 真发：msd_notify_v2_subscribe_send=1 时真实调用微信订阅消息接口（可注入 sender 供测试 mock）；
// |      =0 时保持干跑（dry_run），只校验模板/字段/落地页/收件人 openid 并记录摘要。
// |   2) openid：统一走 OpenidResolver（eb_user.wechat_user_id → eb_wechat_user.routine_openid），
// |      缺失时 skip_no_openid 并记录结构化原因（不含 openid/手机号）；不做跨账号兜底。
// |   3) 字段安全：按微信关键词类型格式化/截断（time/date/amount/thing/phrase/character_string），
// |      发送前校验模板要求的槽位是否齐全（缺槽 skip_no_data，不发起注定 47003 的调用）。
// |   4) 失败语义：微信 errcode 原样落日志（errcode/error/rid/errcode_class），站内信始终先写成功；
// |      订阅失败不影响主流程，不重试（一次性授权场景重试无意义；同步失败只降级站内）。
// |   5) 去重与限流：
// |      - 同 dedupe_key+subscribe 已有终态（ok/fail_errcode/skip_*）→ skip_duplicate，不重复外发；
// |        transient(fail_exception) 最多尝试 2 次（attempts 累加）；dry_run 不阻塞后续真发。
// |      - 同一收件人 + 同一模板 key 在窗口内成功数达上限 → skip_throttled
// |        （msd_notify_v2_sub_throttle_sec 默认 60s / msd_notify_v2_sub_throttle_max 默认 3；0=关闭）。
// | 事件级落地页覆盖：event.subscribe_page（如商品审核→商品编辑页）；为空回退 notify_config.page。
// | 日志 payload 不含 openid/手机号明文（仅 openid_present/openid_reason/template_key/page/slots/rid）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\notice;

use app\common\repositories\meishida\NotifyConfigRepository;
use crmeb\services\wechat\MiniProgram;
use think\facade\Db;

class SubscribeChannelAdapter implements NoticeChannelAdapterInterface
{
    /** 订阅消息关键词长度上限（与 SubscribeNotifyService 保持一致；实际格式化见 SubscribeValueFormatter） */
    const LENGTH_LIMIT = SubscribeValueFormatter::LENGTH_LIMIT;

    /** 微信订阅消息错误码分类（写日志便于运营判断：用户未授权/模板/字段/网络） */
    const ERRCODE_CLASS = [
        0 => 'ok',
        43101 => 'user_refused_or_no_quota',
        40003 => 'invalid_openid',
        40037 => 'invalid_template_id',
        47003 => 'invalid_argument',
        41030 => 'invalid_page',
        45009 => 'wechat_rate_limit',
        -1 => 'network_or_unknown',
    ];

    /** 视为终态的日志状态：再次触发不重复外发 */
    const FINAL_STATUSES = ['ok', 'fail_errcode', 'skip_no_openid', 'skip_no_data', 'skip_no_template', 'skip_disabled', 'skip_not_supported'];

    /** 单 dedupe 允许的 transient 尝试次数（含首次） */
    const MAX_TRANSIENT_ATTEMPTS = 2;

    /** @var NotifyConfigRepository */
    protected $config;
    /** @var NoticeEventRepository */
    protected $events;
    /** @var OpenidResolver */
    protected $openids;
    /** @var callable|null 微信发送器（测试注入 mock；(openid, templateId, data, page) → array|Response） */
    protected $sender;

    public function __construct(
        ?NotifyConfigRepository $config = null,
        ?NoticeEventRepository $events = null,
        ?callable $sender = null,
        ?OpenidResolver $openids = null
    ) {
        $this->config = $config ?: app()->make(NotifyConfigRepository::class);
        $this->events = $events ?: new NoticeEventRepository();
        $this->sender = $sender;
        $this->openids = $openids ?: new OpenidResolver();
    }

    public function channel(): string
    {
        return 'subscribe';
    }

    public function send(array $event, array $receiver, array $ctx, string $dedupeKey, string $bizId): array
    {
        if (($receiver['type'] ?? 'user') !== 'user') {
            return $this->result('skip_not_supported', '平台账号不支持订阅消息');
        }
        $key = trim((string)($event['subscribe_key'] ?? ''));
        if ($key === '') {
            return $this->result('skip_no_template', '事件未配置订阅消息模板 key');
        }
        $cfg = $this->config->getByKey($key);
        if (!$cfg) {
            return $this->result('skip_no_template', '订阅模板配置不存在：' . $key);
        }
        if ((int)$cfg['status'] !== 1) {
            return $this->result('skip_disabled', '订阅模板未启用：' . $key);
        }
        if (trim((string)$cfg['template_id']) === '') {
            return $this->result('skip_no_template', '订阅模板 template_id 为空：' . $key);
        }

        $eventKey = (string)($event['event_key'] ?? '');
        $pageTpl = trim((string)($event['subscribe_page'] ?? ''));
        if ($pageTpl !== '') {
            $page = $this->renderPage($pageTpl, $ctx, $event, $bizId);
        } else {
            $page = str_replace('{biz_id}', $bizId, (string)$cfg['page']);
        }
        // 落地页口径归一（V5.1）：微信 subscribeMessage.send 的 page 官方示例为 `index?foo=bar`
        // （无前导斜杠）；生产已成功送达的 merchant_audit 用的也是无斜杠口径。历史配置/事件模板
        // 里存在带前导斜杠的写法（order_delivery/logistics_status/order_pay 等），统一去掉重斜杠，
        // 避免「点通知落地页打不开」。两者都归一，保证配置与事件覆盖走同一口径。
        $page = ltrim($page, '/');

        $subCtx = $this->buildSubscribeCtx($event, $ctx, $bizId);
        $fields = is_array($cfg['fields_json'] ?? null) ? $cfg['fields_json'] : [];
        $built = $this->buildData($fields, $subCtx);
        $data = $built['data'];
        $missing = $built['missing'];

        $uid = (int)($receiver['uid'] ?? 0);
        $diag = $this->openids->resolve($uid);
        $payload = [
            'template_key' => $key,
            'page' => $page,
            'slots' => array_keys($data),
            'missing_slots' => $missing,
            'openid_present' => $diag['ok'],
            'openid_reason' => $diag['reason'],
            'receiver_user_type' => $diag['user_type'],
            'event_key' => $eventKey,
        ];

        // 干跑（P0 兼容）：不真实外发；用于 Step1 观察期预检模板/字段/落地页/openid 覆盖率
        if (!$this->events->flag(NoticeEventRepository::SWITCH_SUBSCRIBE_SEND, false)) {
            $payload['dry_run'] = true;
            $payload['send_mode'] = 'dry_run';
            return $this->result('dry_run', '', $payload);
        }

        if (!$diag['ok']) {
            $payload['send_mode'] = 'real';
            return $this->result(
                'skip_no_openid',
                '用户无小程序 openid（' . OpenidResolver::reasonText($diag['reason']) . '）',
                $payload
            );
        }
        if ($missing) {
            $payload['send_mode'] = 'real';
            return $this->result('skip_no_data', '字段映射缺失槽位：' . implode(',', $missing), $payload);
        }

        // 1) 去重：已有终态记录 → 不重复外发；transient 失败最多尝试 2 次
        $prev = $this->prevSubscribeLog($dedupeKey);
        if ($prev) {
            $prevStatus = (string)($prev['status'] ?? '');
            $attempts = (int)($prev['attempts'] ?? 1);
            $final = in_array($prevStatus, self::FINAL_STATUSES, true);
            $transientExhausted = $prevStatus === 'fail_exception' && $attempts >= self::MAX_TRANSIENT_ATTEMPTS;
            if ($final || $transientExhausted) {
                $payload['send_mode'] = 'real';
                $payload['prev_status'] = $prevStatus;
                $payload['prev_attempts'] = $attempts;
                return $this->result('skip_duplicate', '已有订阅发送记录（' . $prevStatus . '），跳过重复发送', $payload);
            }
        }

        // 2) 频控：同一收件人 + 同一模板 key 窗口内成功数上限（防突发/多事件共用模板刷额度）
        $throttle = $this->throttleCheck($eventKey, $key, $uid);
        if ($throttle['blocked']) {
            $payload['send_mode'] = 'real';
            $payload['throttle'] = $throttle;
            return $this->result('skip_throttled', '订阅消息频控：' . $throttle['count'] . '/' . $throttle['max'] . '（' . $throttle['window'] . 's 窗口）', $payload);
        }

        // 3) 真实发送（同步一次；异常/失败只落日志，站内信已在派发层先写成功）
        $openid = $diag['openid'];
        $payload['send_mode'] = 'real';
        $payload['throttle'] = ['window' => $throttle['window'], 'max' => $throttle['max'], 'count' => $throttle['count']];
        $t0 = microtime(true);
        try {
            $sender = $this->sender ?: [MiniProgram::class, 'sendSubscribeTemlate'];
            $response = $sender($openid, (string)$cfg['template_id'], $data, $page);
            $res = $this->responseToArray($response);
            $errcode = (int)($res['errcode'] ?? -1);
            $errmsg = (string)($res['errmsg'] ?? '');
            $rid = $this->extractRid($res);
            $payload['errcode'] = $errcode;
            $payload['errcode_class'] = self::ERRCODE_CLASS[$errcode] ?? 'wechat_error';
            $payload['template_key'] = $key;
            $payload['data_slots'] = array_keys($data);
            if ($rid !== '') $payload['rid'] = $rid;
            $payload['elapsed_ms'] = (int)round((microtime(true) - $t0) * 1000);
            if ($errcode === 0) {
                // 订阅消息成功响应只返回 errcode/errmsg（无 msgid）；失败时 errmsg 含 rid
                return ['status' => 'ok', 'errcode' => 0, 'error' => '', 'payload' => $payload];
            }
            return [
                'status' => 'fail_errcode',
                'errcode' => $errcode,
                'error' => mb_substr('errcode=' . $errcode . ' ' . $errmsg, 0, 255),
                'payload' => $payload,
            ];
        } catch (\Throwable $e) {
            $payload['errcode'] = -1;
            $payload['errcode_class'] = 'network_or_unknown';
            $payload['elapsed_ms'] = (int)round((microtime(true) - $t0) * 1000);
            return [
                'status' => 'fail_exception',
                'errcode' => -1,
                'error' => mb_substr($e->getMessage(), 0, 255),
                'payload' => $payload,
            ];
        }
    }

    /** 事件级落地页渲染；非法/为空时回退旧逻辑（notify_config.page） */
    protected function renderPage(string $pageTpl, array $ctx, array $event, string $bizId): string
    {
        $renderer = new NoticeTemplateRenderer();
        $vars = array_values(array_unique(array_merge($event['allowed_vars_arr'] ?? [], ['biz_id'])));
        $ctx = array_merge($ctx, ['biz_id' => $bizId]);
        $page = $renderer->renderLink($pageTpl, $ctx, $vars);
        return $page !== '' ? $page : str_replace('{biz_id}', $bizId, (string)($event['subscribe_page'] ?? ''));
    }

    /**
     * 订阅模板字段上下文：在事件 ctx 基础上补 audit/order/aftersale 分组（兼容旧 fields_json）。
     * 1.0.269：按模板真实槽位补全（order_paid→商品名称/收货地址；发货→快递单号兜底；售后→退款状态 phrase）。
     */
    protected function buildSubscribeCtx(array $event, array $ctx, string $bizId): array
    {
        $eventKey = (string)($event['event_key'] ?? '');
        $now = date('Y-m-d H:i:s');
        $short = function (string $s, int $len): string {
            return mb_substr(trim($s), 0, $len);
        };
        $reason = (string)($ctx['reason'] ?? '');
        $items = (string)($ctx['items'] ?? '');
        $object = (string)(($ctx['mer_name'] ?? '') ?: ($ctx['product_name'] ?? '') ?: '');
        $merId = (int)($ctx['mer_id'] ?? 0);

        // 审核结果模板（merchant_audit / audit_result：thing1 审核说明 / thing2 审核结果 / thing3 审核对象 / time4 审核时间 / thing5 审核内容）
        $auditRemark = $reason !== '' ? $reason : ($items !== '' ? $items : '');
        if ($auditRemark === '') {
            if ($eventKey === 'join.approved') {
                $auditRemark = $merId > 0 ? ('已开通商户（#' . $merId . '）') : '已开通商户';
            } elseif ($eventKey === 'product.approved') {
                $auditRemark = '已通过并上架';
            } elseif ($eventKey === 'product.rejected') {
                $auditRemark = '未通过审核';
            } elseif ($eventKey === 'product.offline') {
                $auditRemark = '平台下架';
            } elseif ($eventKey === 'join.returned') {
                $auditRemark = '请补充资料';
            } elseif ($eventKey === 'join.rejected') {
                $auditRemark = '未通过审核';
            } else {
                $auditRemark = (string)($ctx['result'] ?? '');
            }
        }
        $audit = [
            'remark' => $short($auditRemark !== '' ? $auditRemark : '审核完成', 20),
            'result' => $this->auditResultText($eventKey, $ctx),
            'object' => $short($object, 10) ?: '每食达',
            'time' => (string)(($ctx['audit_time'] ?? '') ?: $now),
            'content' => $this->auditContentText($eventKey),
        ];

        // 订单分组：order_paid / order_shipped（order_delivery 模板槽位）
        $enrich = [];
        if (strpos($eventKey, 'order.') === 0 || strpos($eventKey, 'aftersale.') === 0) {
            $enrich = $this->enrichOrder($bizId, $eventKey);
        }
        $productName = (string)($ctx['product_name'] ?? '');
        if ($productName === '') $productName = (string)($enrich['product_name'] ?? '');
        $address = (string)($ctx['address'] ?? '');
        if ($address === '') $address = (string)($enrich['address'] ?? '');
        $deliveryNo = (string)($ctx['delivery_no'] ?? '');
        $order = [
            'order_sn' => (string)($ctx['order_sn'] ?? ''),
            'pay_price' => (string)($ctx['amount'] ?? ''),
            'pay_time' => (string)(($ctx['pay_time'] ?? '') ?: $now),
            'remark' => '感谢您的订购，我们会尽快安排发货',
            'product_name' => $productName !== '' ? $productName : '商品',
            'address' => $address !== '' ? $address : '详见订单',
            'delivery_name' => (string)(($ctx['delivery_name'] ?? '') ?: '商家配送'),
            // character_string 槽位：不能为空、不能含中文；自配送无单号时兜底订单 ID（纯数字）
            'delivery_id' => $deliveryNo !== '' ? $deliveryNo : ($bizId !== '' ? $bizId : '0'),
        ];

        // 售后分组：refund_notice 模板（amount1 退款金额 / time2 退款时间 / phrase3 退款状态 / character_string4 订单号 / thing5 商品名称）
        $afResult = (string)($ctx['result'] ?? '');
        if ($eventKey === 'aftersale.approved') {
            $afText = strpos($afResult, '失败') !== false ? '处理中' : '已同意';
        } elseif ($eventKey === 'aftersale.rejected') {
            $afText = '已拒绝';
        } else {
            $afText = $afResult;
        }
        $aftersale = [
            'order_sn' => (string)($ctx['order_sn'] ?? ''),
            'result_text' => $afText,
            'approved_amount' => (string)(($ctx['amount'] ?? '') ?: '0.00'),
            'audit_time' => (string)(($ctx['audit_time'] ?? '') ?: $now),
            'product_name' => $productName !== '' ? $productName : '售后商品',
        ];

        return array_merge($ctx, [
            'biz_id' => $bizId,
            'audit' => $audit,
            'order' => $order,
            'aftersale' => $aftersale,
            'kefu' => [],
            'rfq' => [
                'title' => (string)($ctx['rfq_title'] ?? ''),
                'rfq_sn' => 'RFQ' . str_pad($bizId, 6, '0', STR_PAD_LEFT),
            ],
            'quote' => ['price' => (string)($ctx['quote_amount'] ?? '')],
            'match' => ['count' => 1],
        ]);
    }

    /**
     * 订单/售后订阅补充信息（商品名称/收货地址）：仅当事件 ctx 未带时兜底查询，失败静默。
     * @return array{product_name?:string,address?:string}
     */
    protected function enrichOrder(string $bizId, string $eventKey): array
    {
        $orderId = (int)$bizId;
        if ($orderId <= 0) return [];
        $out = [];
        try {
            if ($eventKey === 'order.paid' || $eventKey === 'order.shipped') {
                $o = Db::name('store_order')->where('order_id', $orderId)->field('order_id,user_address')->find();
                if ($o && trim((string)($o['user_address'] ?? '')) !== '') {
                    $out['address'] = trim((string)$o['user_address']);
                }
            }
            if ($eventKey === 'order.paid' || $eventKey === 'aftersale.approved' || $eventKey === 'aftersale.rejected') {
                $p = Db::name('store_order_product')->where('order_id', $orderId)->field('cart_info')->find();
                if ($p && !empty($p['cart_info'])) {
                    $cart = json_decode((string)$p['cart_info'], true);
                    $name = is_array($cart) ? (string)($cart['product']['store_name'] ?? '') : '';
                    if ($name !== '') $out['product_name'] = $name;
                }
            }
        } catch (\Throwable $e) {
            return $out;
        }
        return $out;
    }

    protected function auditResultText(string $eventKey, array $ctx): string
    {
        $map = [
            'join.approved' => '已通过',
            'join.returned' => '需补件',
            'join.rejected' => '已驳回',
            'product.approved' => '已通过',
            'product.rejected' => '已驳回',
            'product.offline' => '已下架',
        ];
        return $map[$eventKey] ?? (string)($ctx['result'] ?? '审核结果');
    }

    protected function auditContentText(string $eventKey): string
    {
        if ($eventKey === 'join.returned') return '入驻资料补件';
        if (strpos($eventKey, 'join.') === 0) return '入驻申请审核';
        if ($eventKey === 'product.offline') return '平台下架通知';
        if (strpos($eventKey, 'product.') === 0) return '商品审核';
        return '审核结果';
    }

    protected function result(string $status, string $error, array $payload = []): array
    {
        return ['status' => $status, 'errcode' => 0, 'error' => $error, 'payload' => $payload];
    }

    /** 统一响应解析：兼容 Guzzle Response 与数组（测试 mock） */
    protected function responseToArray($response): array
    {
        if (is_array($response)) return $response;
        if (is_object($response) && method_exists($response, 'toArray')) {
            $arr = $response->toArray(false);
            return is_array($arr) ? $arr : [];
        }
        return [];
    }

    /** 从响应提取 rid（失败时 errmsg 形如 "errcode: xxx rid: yyy"；成功一般无 rid） */
    protected function extractRid(array $res): string
    {
        $rid = trim((string)($res['rid'] ?? ''));
        if ($rid !== '') return $rid;
        $msg = (string)($res['errmsg'] ?? '');
        if (preg_match('/rid[:：]\s*([A-Za-z0-9\-]+)/', $msg, $m)) return $m[1];
        return '';
    }

    /** 查同 dedupe_key+subscribe 的既有日志（无则 null） */
    protected function prevSubscribeLog(string $dedupeKey): ?array
    {
        if ($dedupeKey === '') return null;
        try {
            $row = Db::name('meishida_notify_v2_log')
                ->where('dedupe_key', $dedupeKey)
                ->where('channel', 'subscribe')
                ->find();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 订阅频控：同收件人 + 同模板 key（等价于共享 subscribe_key 的事件集合）窗口内成功数上限。
     * @return array{blocked:bool,count:int,max:int,window:int}
     */
    protected function throttleCheck(string $eventKey, string $key, int $uid): array
    {
        $window = (int)$this->events->config(NoticeEventRepository::SWITCH_SUB_THROTTLE_WINDOW, '60');
        $max = (int)$this->events->config(NoticeEventRepository::SWITCH_SUB_THROTTLE_MAX, '3');
        $out = ['blocked' => false, 'count' => 0, 'max' => $max, 'window' => $window];
        if ($window <= 0 || $max <= 0 || $uid <= 0) return $out;
        try {
            $eventKeys = Db::name('meishida_notify_event')->where('subscribe_key', $key)->column('event_key');
            $eventKeys = array_values(array_unique(array_filter(array_map('strval', (array)$eventKeys))));
            if (!$eventKeys && $eventKey !== '') $eventKeys = [$eventKey];
            if (!$eventKeys) return $out;
            $since = date('Y-m-d H:i:s', time() - $window);
            $count = (int)Db::name('meishida_notify_v2_log')
                ->whereIn('event_key', $eventKeys)
                ->where('channel', 'subscribe')
                ->where('status', 'ok')
                ->where('receiver_type', 'user')
                ->where('receiver_uid', $uid)
                ->where('create_time', '>=', $since)
                ->count();
            $out['count'] = $count;
            $out['blocked'] = $count >= $max;
        } catch (\Throwable $e) {
            return $out;
        }
        return $out;
    }

    /**
     * 字段映射填充：fields_json 形如 {"thing1":"audit.remark"}；缺值列入 missing。
     * @return array{data:array<string,string>,missing:array<int,string>}
     */
    protected function buildData(array $fields, array $ctx): array
    {
        $data = [];
        $missing = [];
        foreach ($fields as $slot => $path) {
            $slot = (string)$slot;
            $value = $this->pick($ctx, (string)$path);
            if ($value === null || $value === '') {
                $missing[] = $slot;
                continue;
            }
            $value = NoticeTemplateRenderer::maskSensitive(strip_tags((string)$value));
            $formatted = SubscribeValueFormatter::normalize($slot, $value);
            if ($formatted === '') {
                $missing[] = $slot;
                continue;
            }
            $data[$slot] = $formatted;
        }
        return ['data' => $data, 'missing' => $missing];
    }

    protected function pick(array $ctx, string $path)
    {
        $cur = $ctx;
        foreach (explode('.', $path) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) return null;
            $cur = $cur[$seg];
        }
        return is_scalar($cur) ? $cur : null;
    }

    protected function truncate(string $slot, string $value): string
    {
        return SubscribeValueFormatter::normalize($slot, $value);
    }

    /** uid → 小程序 openid（不可用返回空串；不落日志；兼容旧调用） */
    public function openidOf(int $uid): string
    {
        return $this->openids->openid($uid);
    }
}
