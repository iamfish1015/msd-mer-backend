<?php
// +----------------------------------------------------------------------
// | 每食达二开：v2 订阅消息接管旧订阅链的策略（1.0.269 · 订阅消息真打通）
// | 背景：旧链 SubscribeNotifyService 与 v2 SubscribeChannelAdapter 共用同一批模板配置；
// |       若同时真实发送会「旧+新」双发。本类决定旧链调用是否跳过。
// |
// | 接管阶段（active）：msd_notify_v2_enabled=1 且
// |   - msd_notify_v2_subscribe_send=1（v2 真发阶段；默认），或
// |   - msd_notify_v2_takeover_early=1（预留给 Step1 观察期提前掐旧链；默认 0）。
// | 主开关=0：旧链 100% 保持原样（不读其他开关、不跳过）。
// | 逐事件判断：事件字典存在且 channels.subscribe=1（enabled=0 也视为接管 → 落实 kill switch：
// |   v2 不发、旧链也不发）；事件不存在 → 不接管，回退旧链。
// |
// | 旧 key → v2 事件映射（仅 1:1 及同 key 全结果事件；merchant_audit 由调用点显式传事件提示，
// | 因为该模板同时被旧认领/催办/旧通用审核使用，不能整 key 掐掉）：
// |   order_pay         → order.paid
// |   order_delivery    → order.shipped
// |   after_sale_result → aftersale.approved / aftersale.rejected
// | B3 履约旧链 LogisticsNotifyService::orderDelivery 不经过本策略（B3 不 fire v2，保留旧链）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\notice;

class NotifyTakeoverPolicy
{
    /** 旧 notify_config key → v2 事件（旧链未显式传事件提示时的自动映射） */
    const KEY_EVENT_MAP = [
        'order_pay' => ['order.paid'],
        'order_delivery' => ['order.shipped'],
        'after_sale_result' => ['aftersale.approved', 'aftersale.rejected'],
    ];

    /** @var NoticeEventRepository */
    protected $events;

    public function __construct(?NoticeEventRepository $events = null)
    {
        $this->events = $events ?: new NoticeEventRepository();
    }

    public function mainEnabled(): bool
    {
        return $this->events->mainEnabled();
    }

    public function subscribeSend(): bool
    {
        return $this->events->flag(NoticeEventRepository::SWITCH_SUBSCRIBE_SEND, false);
    }

    /** 预留开关：Step1 观察期（subscribe_send=0）是否也提前掐旧链（默认 0=不掐，旧链继续真发） */
    public function takeoverEarly(): bool
    {
        return $this->events->flag(NoticeEventRepository::SWITCH_TAKEOVER_EARLY, false);
    }

    /** 当前是否处于接管阶段（主开关=1 且 真发 或 提前接管） */
    public function active(): bool
    {
        if (!$this->mainEnabled()) return false;
        return $this->subscribeSend() || $this->takeoverEarly();
    }

    /**
     * 该 v2 事件是否由 v2 接管旧订阅：
     * 事件存在 && channels.subscribe=1（enabled=0 仍接管，落实 kill switch；事件缺失=回退旧链）。
     */
    public function takesOverEvent(string $eventKey): bool
    {
        $eventKey = trim($eventKey);
        if ($eventKey === '' || !$this->active()) return false;
        $ev = $this->events->get($eventKey);
        if (!$ev) return false;
        return !empty($ev['channels_arr']['subscribe']);
    }

    /**
     * 旧链调用是否跳过。
     * @param string $oldKey    旧 notify_config key（merchant_audit/order_pay/order_delivery/after_sale_result...）
     * @param string $eventHint 调用点显式提示的 v2 事件（如 join.approved），用于共享模板精确判定
     * @return array{skip:bool,reason:string,events:array<int,string>,matched:string}
     */
    public function shouldSkipOld(string $oldKey, string $eventHint = ''): array
    {
        $oldKey = trim($oldKey);
        $eventHint = trim($eventHint);
        if (!$this->active()) {
            return ['skip' => false, 'reason' => 'takeover_inactive', 'events' => [], 'matched' => ''];
        }
        if ($eventHint !== '') {
            $ok = $this->takesOverEvent($eventHint);
            return [
                'skip' => $ok,
                'reason' => $ok ? 'event_takeover' : 'event_not_takeover',
                'events' => [$eventHint],
                'matched' => $ok ? $eventHint : '',
            ];
        }
        $mapped = self::KEY_EVENT_MAP[$oldKey] ?? [];
        if (!$mapped) {
            return ['skip' => false, 'reason' => 'key_not_mapped', 'events' => [], 'matched' => ''];
        }
        foreach ($mapped as $ek) {
            if ($this->takesOverEvent($ek)) {
                // 自动映射命中：任一映射事件被接管即跳过旧链（如 after_sale_result 两结果共用 key，
                // 若其中一个事件被停用，旧链也不回落，避免 kill switch 失效）
                return ['skip' => true, 'reason' => 'key_takeover', 'events' => $mapped, 'matched' => $ek];
            }
        }
        return ['skip' => false, 'reason' => 'event_not_takeover', 'events' => $mapped, 'matched' => ''];
    }

    /** 诊断快照（不含敏感信息，供测试/只读核对） */
    public function status(): array
    {
        return [
            'main' => $this->mainEnabled(),
            'subscribe_send' => $this->subscribeSend(),
            'takeover_early' => $this->takeoverEarly(),
            'active' => $this->active(),
        ];
    }
}
