<?php
// +----------------------------------------------------------------------
// | 每食达：入驻审核通知（站内已由调用方写入；此处负责短信/微信订阅消息）
// | 说明：所有通道失败都吞掉，不影响退回/审核主流程；结果回传给后台展示。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use crmeb\services\SmsService;
use think\facade\Db;
use think\facade\Log;

class JoinNotifyService
{
    /**
     * 退回补件通知
     * @return array{in_app:string,sms:string,wechat:string}
     */
    public function returnNotice(array $row, array $items, string $reason): array
    {
        $res = ['in_app' => 'ok', 'sms' => 'skip:disabled', 'wechat' => 'skip'];
        $phone = trim((string)($row['phone'] ?? ''));
        $uid = (int)($row['uid'] ?? 0);
        $itemsText = implode('、', $items) ?: '请按客服说明补充';
        // 短信通道 2026-12-10 起暂不启用（JOIN_NOTIFY_SMS=1 可恢复）
        $smsEnabled = (string)env('JOIN_NOTIFY_SMS', '0') === '1';

        if ($smsEnabled && $phone !== '') {
            try {
                SmsService::create()->send($phone, 'JOIN_RETURN', [
                    'items' => mb_substr($itemsText, 0, 60),
                    'reason' => mb_substr($reason, 0, 60),
                ]);
                $res['sms'] = 'ok';
            } catch (\Throwable $e) {
                $res['sms'] = 'fail:' . mb_substr($e->getMessage(), 0, 80);
                Log::error('join return sms failed: ' . $e->getMessage());
            }
        }

        if ($uid > 0) {
            try {
                // 复用已配置的「审核结果」订阅消息模板（merchant_audit）
                // v2 事件提示 join.returned：接管阶段（main=1 且 subscribe_send=1）旧链跳过，
                // 由 NoticeDispatchService 统一发（避免同一补件结果「旧链+新链」双发微信）。
                app()->make(SubscribeNotifyService::class)->dispatch('merchant_audit', $uid, (string)($row['id'] ?? ''), [
                    'audit' => [
                        'remark' => mb_substr($reason, 0, 20),
                        'result' => '需补件',
                        'object' => mb_substr((string)($row['mer_name'] ?? ''), 0, 10),
                        'time' => date('Y-m-d H:i'),
                        'content' => mb_substr($itemsText, 0, 20),
                    ],
                ], 'join.returned');
                $res['wechat'] = 'dispatched';
            } catch (\Throwable $e) {
                $res['wechat'] = 'fail:' . mb_substr($e->getMessage(), 0, 80);
                Log::error('join return wechat failed: ' . $e->getMessage());
            }
        } else {
            $res['wechat'] = 'skip:no_uid';
        }

        try {
            Db::name('meishida_join_admin_log')->insert([
                'admin_id' => 0,
                'username' => 'system',
                'action' => 'notify_return',
                'target_type' => 'join_apply',
                'target_id' => (int)($row['id'] ?? 0),
                'detail' => json_encode($res, JSON_UNESCAPED_UNICODE),
                'ip' => '',
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
        }

        return $res;
    }

    /** 认领审核结果：微信订阅消息（站内由调用方写入） */
    public function claimResultNotice(array $claim, string $result, string $note): array
    {
        $res = ['wechat' => 'skip'];
        $uid = (int)($claim['uid'] ?? 0);
        if ($uid <= 0) return ['wechat' => 'skip:no_uid'];
        try {
            // 注意：19 事件字典中没有「认领审核」事件（无 subscribe 对应），
            // 因此这里不传 v2 事件提示——传了会让接管策略跳过旧链且无新链兜底 = 通知静默丢失。
            app()->make(SubscribeNotifyService::class)->dispatch('merchant_audit', $uid, (string)($claim['claim_id'] ?? ''), [
                'audit' => [
                    'remark' => mb_substr($note, 0, 20),
                    'result' => mb_substr($result, 0, 10),
                    'object' => mb_substr((string)($claim['mer_name'] ?? ''), 0, 10),
                    'time' => date('Y-m-d H:i'),
                    'content' => mb_substr('商户认领审核结果：' . $result, 0, 20),
                ],
            ]);
            $res['wechat'] = 'dispatched';
        } catch (\Throwable $e) {
            $res['wechat'] = 'fail:' . mb_substr($e->getMessage(), 0, 80);
            Log::error('claim wechat failed: ' . $e->getMessage());
        }
        return $res;
    }

    /** 催办通知（超时未补件） */
    public function remindNotice(array $row, string $text): array
    {
        $res = ['sms' => 'skip:disabled', 'wechat' => 'skip'];
        $phone = trim((string)($row['phone'] ?? ''));
        $smsEnabled = (string)env('JOIN_NOTIFY_SMS', '0') === '1';
        if ($smsEnabled && $phone !== '') {
            try {
                SmsService::create()->send($phone, 'JOIN_REMIND', ['text' => mb_substr($text, 0, 60)]);
                $res['sms'] = 'ok';
            } catch (\Throwable $e) {
                $res['sms'] = 'fail:' . mb_substr($e->getMessage(), 0, 80);
            }
        }
        $uid = (int)($row['uid'] ?? 0);
        if ($uid > 0) {
            try {
                // 注意：催办（join_remind）不在 19 事件字典内，v2 无对应事件，
                // 故不传 v2 事件提示（否则接管阶段旧链被跳过且新链不发 = 丢通知）。
                app()->make(SubscribeNotifyService::class)->dispatch('merchant_audit', $uid, (string)($row['id'] ?? ''), [
                    'audit' => [
                        'remark' => '补件催办',
                        'result' => '待补件',
                        'object' => mb_substr((string)($row['mer_name'] ?? ''), 0, 10),
                        'time' => date('Y-m-d H:i'),
                        'content' => mb_substr($text, 0, 20),
                    ],
                ]);
                $res['wechat'] = 'dispatched';
            } catch (\Throwable $e) {
                $res['wechat'] = 'fail:' . mb_substr($e->getMessage(), 0, 80);
            }
        }
        return $res;
    }
}
