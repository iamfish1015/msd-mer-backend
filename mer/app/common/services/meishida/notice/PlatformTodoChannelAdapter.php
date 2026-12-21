<?php
// +----------------------------------------------------------------------
// | 每食达二开：后台待办/平台消息通道适配器（P0-b · 20261217 落库可查）
// | 平台收件人的「待办」载体就是 eb_meishida_notice（receiver_type='platform', uid=admin_id），
// |   由派发器在第 6 步必发写入；本适配器在开关=1 时确认落库并回传 notice_id/未读数，
// |   状态置 ok（后台可见：/sys/meishida/notice/todoLst|todoCount|todoRead）。
// | 开关=0 时保持 P0 行为（dry_run 占位，不改变任何数据）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\notice;

use think\facade\Db;

class PlatformTodoChannelAdapter implements NoticeChannelAdapterInterface
{
    /** @var NoticeEventRepository */
    protected $events;

    public function __construct(?NoticeEventRepository $events = null)
    {
        $this->events = $events ?: new NoticeEventRepository();
    }

    public function channel(): string
    {
        return 'platform';
    }

    public function send(array $event, array $receiver, array $ctx, string $dedupeKey, string $bizId): array
    {
        $adminId = (int)($receiver['uid'] ?? 0);
        $payload = [
            'admin_id' => $adminId,
            'admin_account' => (string)($receiver['account'] ?? ''),
            'event_key' => (string)($event['event_key'] ?? ''),
            'todo_source' => 'meishida_notice:platform',
        ];
        if (($receiver['type'] ?? '') !== 'platform') {
            return ['status' => 'skip_not_supported', 'errcode' => 0, 'error' => '仅平台收件人触发后台待办', 'payload' => $payload];
        }

        // 待办载体查询：平台站内信行（派发器已写入）；只取聚合信息，不落敏感字段
        $noticeId = 0;
        $unread = 0;
        try {
            if ($dedupeKey !== '') {
                $noticeId = (int)Db::name('meishida_notice')
                    ->where('dedupe_key', $dedupeKey)
                    ->where('receiver_type', 'platform')
                    ->value('notice_id');
            }
            if ($adminId > 0) {
                $unread = (int)Db::name('meishida_notice')
                    ->where('receiver_type', 'platform')
                    ->where('uid', $adminId)
                    ->where('is_read', 0)
                    ->count();
            }
        } catch (\Throwable $e) {
            // 查询失败不阻断派发（站内信已落库，前台仍可读）
        }
        $payload['notice_id'] = $noticeId;
        $payload['admin_unread'] = $unread;

        if (!$this->events->flag(NoticeEventRepository::SWITCH_PLATFORM_TODO, false)) {
            $payload['dry_run'] = true;
            $payload['note'] = 'msd_notify_v2_platform_todo_send=0：待办已随站内信落库，通道开关未开';
            return ['status' => 'dry_run', 'errcode' => 0, 'error' => '', 'payload' => $payload];
        }
        if ($noticeId <= 0) {
            return ['status' => 'fail_exception', 'errcode' => -1, 'error' => '平台待办未落库（notice 行缺失）', 'payload' => $payload];
        }
        $payload['dry_run'] = false;
        return ['status' => 'ok', 'errcode' => 0, 'error' => '', 'payload' => $payload];
    }
}
