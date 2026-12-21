<?php
// +----------------------------------------------------------------------
// | 每食达 V5：三端「消息」未读汇总（客服会话 + 站内通知统一口径）
// | 口径（2026-12-17，v5-be）：
// |   kefu_unread          = 未读客服消息条数（商户=SUM(service_unread)，**仅 active 商户**；买家=SUM(user_unread)）
// |   kefu_unread_sessions = 有未读客服消息的会话数（仅 active 商户）
// |   notice_unread        = 站内通知未读数
// |   total                = kefu_unread + notice_unread（消息条数合计；**不含历史失效商户未读**）
// |   overdue_sessions     = 商户超时会话数（仅 active 商户；口径见 KefuRepository）
// |   history_unread_sessions / history_unread_messages = 已删除/不存在商户的历史未读（与平台 overview 同源，
// |     仅聚合数、不计入待回/total；供 FE 标“历史未读”；现网 48 会话/57 条）
// |   can_reply            = 当前身份能否回复（PC 主账号 true；MP 店主 role=1 true、只读员工 role=2 false）
// | 边界：PC 通知按「商户归属」（店主/员工 + 本店/平台通知，排除买家个人通知类型）；
// |       小程序商户通知按当前账号 uid 的商户类通知（排除买家个人通知；通知列表仍复用 /notice/lst 旧行为）；
// |       买家通知未读排除 type=kefu（避免与客服未读重复）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\KefuRepository;
use app\common\repositories\meishida\NoticeRepository;

class MessageSummaryService
{
    /** PC 商户端（按 mer_id 强制本店） */
    public function merchantPc(int $merId): array
    {
        $repo = app()->make(KefuRepository::class);
        $kefu = $repo->merchantKefuStats($merId);
        $his = $repo->historyKefuStats();
        $notice = app()->make(NoticeRepository::class)->unreadForMerchant($merId);
        return [
            'kefu_unread' => (int)$kefu['kefu_unread'],
            'kefu_unread_sessions' => (int)$kefu['kefu_unread_sessions'],
            'notice_unread' => $notice,
            'total' => (int)$kefu['kefu_unread'] + $notice,
            'overdue_sessions' => (int)$kefu['overdue_sessions'],
            'history_unread_sessions' => (int)$his['history_unread_sessions'],
            'history_unread_messages' => (int)$his['history_unread_messages'],
            'can_reply' => true,
        ];
    }

    /** 小程序商户端（员工绑定的 mer_id + 当前账号 uid 的通知未读） */
    public function merchantMp(int $uid, int $merId, bool $canReply = true): array
    {
        $repo = app()->make(KefuRepository::class);
        $kefu = $repo->merchantKefuStats($merId);
        $his = $repo->historyKefuStats();
        $notice = app()->make(NoticeRepository::class)->unreadForMerchantUid($uid);
        return [
            'kefu_unread' => (int)$kefu['kefu_unread'],
            'kefu_unread_sessions' => (int)$kefu['kefu_unread_sessions'],
            'notice_unread' => $notice,
            'total' => (int)$kefu['kefu_unread'] + $notice,
            'overdue_sessions' => (int)$kefu['overdue_sessions'],
            'history_unread_sessions' => (int)$his['history_unread_sessions'],
            'history_unread_messages' => (int)$his['history_unread_messages'],
            'can_reply' => $canReply,
        ];
    }

    /** 小程序买家端（只看自己 uid；通知未读不含 type=kefu） */
    public function buyer(int $uid): array
    {
        $kefu = app()->make(KefuRepository::class)->buyerKefuStats($uid);
        $notice = app()->make(NoticeRepository::class)->unread($uid, ['kefu']);
        return [
            'kefu_unread' => (int)$kefu['kefu_unread'],
            'kefu_unread_sessions' => (int)$kefu['kefu_unread_sessions'],
            'notice_unread' => $notice,
            'total' => (int)$kefu['kefu_unread'] + $notice,
        ];
    }
}
