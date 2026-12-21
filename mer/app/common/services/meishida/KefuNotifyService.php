<?php
// +----------------------------------------------------------------------
// | 每食达 V5：客服提醒服务（新买家消息 → 商户；默认关闭 + 干跑）
// | 边界（2026-12-17，v5-be）：
// |   1) V5 只做站内未读（store_service_user.service_unread）+ 小程序轮询/提示音/角标；
// |      不调用微信订阅消息，不宣称已推送；
// |   2) 现有 kefu_reply 模板面向买家（page=买家会话页、字段 kefu.*），商户侧未申请/未授权该模板，
// |      不能安全复用；商户新消息订阅列 V5.1（需新模板+商户端授权 requestSubscribeMessage）；
// |   3) 开关默认 0：merchantNewMessage() 直接返回，不写库、不外发；
// |      开关=1 时默认干跑（dryrun=1）：仅写 notify_log 干跑记录（脱敏，不含消息正文/手机号/openid）；
// |      即使 dryrun=0，V5 也记录 skip_no_template、不发微信，待 V5.1 接入模板后再发；
// |   4) 任何异常内吞，绝不阻断买家发送主流程。
// | 配置键（eb_system_config_value，缺省即默认值；无需提前建行）：
// |   msd_kefu_merchant_push=0（默认关）；msd_kefu_merchant_push_dryrun=1（默认干跑）
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\NotifyConfigRepository;
use think\facade\Db;
use think\facade\Log;

class KefuNotifyService
{
    const CFG_PUSH = 'msd_kefu_merchant_push';
    const CFG_DRYRUN = 'msd_kefu_merchant_push_dryrun';
    const LOG_KEY = 'kefu_merchant_new';

    /**
     * 新买家消息 → 商户提醒（V5：默认关闭的干跑/开关）。
     * 返回 ['pushed'=>bool,'mode'=>disabled|dry_run|template_not_ready|skip|error,...]；不抛异常。
     */
    public function merchantNewMessage(int $merId, int $buyerUid, string $text, int $logId): array
    {
        try {
            if ($merId <= 0 || $logId <= 0) {
                return ['pushed' => false, 'mode' => 'skip', 'reason' => 'invalid_args'];
            }
            if ((string)systemConfig(self::CFG_PUSH) !== '1') {
                // 默认：关闭。零外发、零写入；买家消息本身已落库并累加商户未读。
                return ['pushed' => false, 'mode' => 'disabled', 'reason' => 'switch_off'];
            }
            $dryRun = (string)systemConfig(self::CFG_DRYRUN) !== '0';
            $uids = $this->merchantOwners($merId);
            // 脱敏：只记录事件元数据（长度/收件人数/模板状态），不写正文、手机号、openid、买家昵称
            $payload = json_encode([
                'event' => 'kefu.merchant_new_message',
                'mer_id' => $merId,
                'biz_id' => $logId,
                'msg_len' => mb_strlen($text),
                'recipient_count' => count($uids),
                'template' => 'V5.1 待申请：商户新买家消息订阅模板（V5 不发微信）',
                'dry_run' => $dryRun ? 1 : 0,
            ], JSON_UNESCAPED_UNICODE);
            $repo = app()->make(NotifyConfigRepository::class);
            if ($dryRun) {
                $repo->log([
                    'notify_key' => self::LOG_KEY,
                    'uid' => 0,
                    'biz_id' => (string)$logId,
                    'payload_json' => (string)$payload,
                    'result' => 'dry_run',
                    'remark' => 'V5 干跑：仅站内未读+声音/角标；不调用微信；商户模板/授权列 V5.1',
                ]);
                return ['pushed' => false, 'mode' => 'dry_run', 'recipient_count' => count($uids)];
            }
            // 开关=1 且 dryrun=0：V5 仍不外发（商户模板未申请/未授权）
            $repo->log([
                'notify_key' => self::LOG_KEY,
                'uid' => 0,
                'biz_id' => (string)$logId,
                'payload_json' => (string)$payload,
                'result' => 'skip_no_template',
                'remark' => 'V5 无商户侧订阅模板（kefu_reply 面向买家，不可复用）；V5.1 接入后开启',
            ]);
            return ['pushed' => false, 'mode' => 'template_not_ready', 'recipient_count' => count($uids)];
        } catch (\Throwable $e) {
            try {
                Log::warning('V5 kefu notify merchantNewMessage fail: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return ['pushed' => false, 'mode' => 'error'];
        }
    }

    /** 商户店主 uid（role=1 在职）；取不到返回空数组 */
    private function merchantOwners(int $merId): array
    {
        try {
            $uids = Db::name('meishida_merchant_staff')->where('mer_id', $merId)
                ->where('is_del', 0)->where('role', 1)->column('uid');
            return array_values(array_unique(array_filter(array_map('intval', $uids))));
        } catch (\Throwable $e) {
            return [];
        }
    }
}
