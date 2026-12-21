<?php
// +----------------------------------------------------------------------
// | 每食达二开：弹窗/PC WS 实时提醒通道适配器（P0 · 1.0.267）
// | P0 占位：只记录干跑日志，不真实调用 SwooleTaskService；站内信已必达。
// | P1：在线管理员/商户实时弹窗（SwooleTaskService::admin/merchant('notice', ...)）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\notice;

class PopupChannelAdapter implements NoticeChannelAdapterInterface
{
    /** @var NoticeEventRepository */
    protected $events;

    public function __construct(?NoticeEventRepository $events = null)
    {
        $this->events = $events ?: new NoticeEventRepository();
    }

    public function channel(): string
    {
        return 'popup';
    }

    public function send(array $event, array $receiver, array $ctx, string $dedupeKey, string $bizId): array
    {
        $payload = [
            'receiver_type' => (string)($receiver['type'] ?? 'user'),
            'receiver_uid' => (int)($receiver['uid'] ?? 0),
            'event_key' => (string)($event['event_key'] ?? ''),
            'note' => 'P0 弹窗占位：未真实推送 SwooleTaskService（站内信已必达）',
        ];
        $payload['dry_run'] = true;
        return ['status' => 'dry_run', 'errcode' => 0, 'error' => '', 'payload' => $payload];
    }
}
