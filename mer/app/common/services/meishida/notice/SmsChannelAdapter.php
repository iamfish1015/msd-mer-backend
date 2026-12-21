<?php
// +----------------------------------------------------------------------
// | 每食达二开：短信通道适配器（P0 · 1.0.267）
// | P0 仅占位：默认关闭（msd_notify_v2_sms_enabled=0）→ skip_disabled；
// | 即使开启也只做干跑（模板/签名未定，不真实外发、不产生费用、不落明文手机号）。
// | P1：接入 SmsService + 模板审核 + 静默时段 + 成本日志 + 总开关仅超管。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\notice;

use think\facade\Db;

class SmsChannelAdapter implements NoticeChannelAdapterInterface
{
    /** @var NoticeEventRepository */
    protected $events;

    public function __construct(?NoticeEventRepository $events = null)
    {
        $this->events = $events ?: new NoticeEventRepository();
    }

    public function channel(): string
    {
        return 'sms';
    }

    public function send(array $event, array $receiver, array $ctx, string $dedupeKey, string $bizId): array
    {
        $payload = [
            'sms_template_key' => (string)($event['sms_template_key'] ?? ''),
            'receiver_type' => (string)($receiver['type'] ?? 'user'),
            'note' => 'P0 短信占位：模板/签名未定，不真实外发',
        ];
        if (($receiver['type'] ?? 'user') !== 'user') {
            return ['status' => 'skip_not_supported', 'errcode' => 0, 'error' => '平台账号不支持短信', 'payload' => $payload];
        }
        if (!$this->events->flag(NoticeEventRepository::SWITCH_SMS_ENABLED, false)) {
            return ['status' => 'skip_disabled', 'errcode' => 0, 'error' => '短信总开关未开启（默认关）', 'payload' => $payload];
        }
        // 只判断手机号是否存在，不读取/不记录明文
        $uid = (int)$receiver['uid'];
        $present = false;
        try {
            if ($uid > 0) {
                $phone = (string)Db::name('user')->where('uid', $uid)->value('phone');
                $present = trim($phone) !== '';
            }
        } catch (\Throwable $e) {
            $present = false;
        }
        $payload['phone_present'] = $present;
        if (!$present) {
            return ['status' => 'skip_no_phone', 'errcode' => 0, 'error' => '用户无手机号', 'payload' => $payload];
        }
        // P0 不真实外发：即使总开关开启也只干跑
        $payload['dry_run'] = true;
        return ['status' => 'dry_run', 'errcode' => 0, 'error' => '', 'payload' => $payload];
    }
}
