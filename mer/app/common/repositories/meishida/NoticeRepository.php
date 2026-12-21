<?php
// +----------------------------------------------------------------------
// | 每食达二开：站内消息中心（D-585；P0 扩列 1.0.267）
// | 表：eb_meishida_notice；买家/商户消息列表/未读数/已读
// | 兼容：新列均有默认值；读路径统一加 receiver_type='user'（隔离平台站内信，防 uid 撞号）
// |       列表返回旧字段 + 新字段超集（category/jump_path/unread/status/time_text/...）
// | V5（2026-12-17，v5-be）：新增商户归属口径（PC 通知：店主 uid + 本店/平台通知）、
// |       买家 kefu 提醒已读同步、买家 summary 排除 type=kefu；现有 lst/unread/markRead 行为不变。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class NoticeRepository
{
    const TABLE = 'meishida_notice';

    /**
     * V5：买家个人通知类型（店主作为买家时的订单/售后/报价/客服提醒等）。
     * PC 商户通知与商户类未读口径排除这些类型，避免把店主个人买家通知混入商户通知；
     * 商户相关类型（product/audit/apply/cert/sample/profile/freight/system/claim/withdraw 等）保留。
     *
     * 1.0.285 修复（售后/退款通知商户端看不到）：
     *   本常量是「买家个人」的**类型黑名单**，不能单独当作商户可见性判据——
     *   after_sale / refund 这类事件是**买卖双方都要看**的，只能按「接收方」区分。
     *   现口径 = 类型黑名单 + 事件白名单（MERCHANT_VISIBLE_EVENT_KEYS）：
     *     · 事件字典 receivers 指向 merchant_admins 的事件 → 商户可见（不受 type 黑名单限制）；
     *     · receivers 指向 user（买家本人）的事件 → 仍按 type 黑名单屏蔽，绝不进商户列表。
     *   故 after_sale / refund 继续留在黑名单内：买家侧售后/退款通知（aftersale.approved / refund.done）
     *   不会因店主本人也是买家而漏进商户通知；商户侧事件由白名单精确放行。
     */
    const BUYER_PERSONAL_TYPES = [
        'order_pay', 'order_delivery', 'order_receive', 'after_sale', 'after_sale_result',
        'rfq_quote', 'rfq_pay', 'match', 'kefu', 'activity', 'points', 'coin', 'refund',
    ];

    /**
     * 1.0.285：商户可见事件白名单（= 事件字典 receivers 指向 merchant_admins 的售后/退款事件）。
     * 用途：把「type 命中 BUYER_PERSONAL_TYPES、但接收方是商户」的事件放行回商户端。
     * 约束：新增商户侧售后/退款事件时必须同步加入本白名单，否则商户端看不到。
     */
    const MERCHANT_VISIBLE_EVENT_KEYS = [
        'aftersale.applied',          // 收到新的售后申请（买家发起 → 商户）
        'aftersale.merchant_agreed',  // 平台审核同意售后（→ 商户）
        'aftersale.merchant_refused', // 平台审核拒绝售后（→ 商户）
        'refund.merchant_closed',     // 退款到账、订单已关闭（→ 商户）
        'refund.merchant_partial',    // 部分退款到账（→ 商户）
    ];

    /** 旧类型映射（保持兼容；新增类型 P0 事件使用） */
    const TYPE_TEXT = [
        'order_pay' => '订单',
        'order_delivery' => '物流',
        'order_receive' => '订单',
        'after_sale' => '售后',
        'audit' => '审核',
        'kefu' => '客服',
        'kefu_ai' => 'AI 自动回复',
        'system' => '系统',
        'match' => '撮合',
        'rfq_quote' => '报价',
        'rfq_pay' => '撮合收款',
        'product' => '商品',
        'apply' => '入驻',
        'cert' => '认证',
        'sample' => '拿样',
        'profile' => '资料',
        'freight' => '运费',
        'claim' => '商户认领',
        'withdraw' => '资金',
        'refund' => '退款',
        'order_new' => '新订单',
        'logistics' => '物流',
        'activity' => '活动',
    ];

    public function add(int $uid, string $type, string $title, string $content, string $link = '', int $merId = 0): int
    {
        if ($uid <= 0) return 0;
        return (int)Db::name(self::TABLE)->insertGetId([
            'uid' => $uid,
            'mer_id' => $merId,
            'type' => mb_substr($type, 0, 32),
            'title' => mb_substr($title, 0, 100),
            'content' => mb_substr($content, 0, 500),
            'link' => mb_substr($link, 0, 255),
            'is_read' => 0,
            'create_time' => date('Y-m-d H:i:s'),
        ]);
    }

    public function lst(int $uid, int $page = 1, int $limit = 20): array
    {
        $page = max(1, $page);
        $limit = min(50, max(1, $limit));
        $base = Db::name(self::TABLE)->where('uid', $uid)->where('receiver_type', 'user');
        $count = (int)(clone $base)->count();
        $unread = (int)(clone $base)->where('is_read', 0)->count();
        $rows = $base->order('notice_id DESC')->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->formatRow($r);
        }
        return ['list' => $list, 'count' => $count, 'unread' => $unread];
    }

    /** 未读数；可选排除若干 type（买家消息汇总排除 type=kefu，避免与客服未读重复） */
    public function unread(int $uid, array $excludeTypes = []): int
    {
        if ($uid <= 0) return 0;
        $q = Db::name(self::TABLE)->where('uid', $uid)->where('receiver_type', 'user')->where('is_read', 0);
        $excludeTypes = array_values(array_filter(array_map('strval', $excludeTypes), function ($t) {
            return $t !== '';
        }));
        if ($excludeTypes) $q->whereNotIn('type', $excludeTypes);
        return (int)$q->count();
    }

    /** 标记已读：noticeId>0 单条；0 全部。写 read_at（新列；旧代码不依赖） */
    public function markRead(int $uid, int $noticeId = 0): int
    {
        if ($uid <= 0) return 0;
        $q = Db::name(self::TABLE)->where('uid', $uid)->where('receiver_type', 'user')->where('is_read', 0);
        if ($noticeId > 0) $q->where('notice_id', $noticeId);
        $upd = ['is_read' => 1];
        try {
            $upd['read_at'] = date('Y-m-d H:i:s');
        } catch (\Throwable $e) {
        }
        try {
            return (int)$q->update($upd);
        } catch (\Throwable $e) {
            // 极端情况（旧库未扩列）：降级为仅改 is_read
            unset($upd['read_at']);
            return (int)$q->update($upd);
        }
    }

    /* ------------------------------------------------------------------
     * V5：商户端（PC 通知/汇总）与客服提醒已读同步
     * ------------------------------------------------------------------ */

    /** 商户通知收件账号：优先店主(role=1)；无店主时取全部在职员工；无则空 */
    public function merchantRecipientUids(int $merId): array
    {
        if ($merId <= 0) return [];
        try {
        $rows = Db::name('meishida_merchant_staff')->where('mer_id', $merId)->where('is_del', 0)
                ->field('uid,role')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        if (!$rows) return [];
        $owners = [];
        $all = [];
        foreach ($rows as $r) {
            $uid = (int)$r['uid'];
            if ($uid <= 0) continue;
            $all[$uid] = $uid;
            if ((int)$r['role'] === 1) $owners[$uid] = $uid;
        }
        return array_values($owners ?: $all);
    }

    /**
     * 1.0.285：商户可见性作用域（供 PC 列表/未读、小程序商户未读共用同一口径）。
     *   type 不在买家个人黑名单内 → 可见（保持原行为，兼容无 event_key 的历史行）；
     *   type 在黑名单内但 event_key 命中商户可见事件白名单 → 可见（按接收方区分，修复售后/退款误伤）。
     */
    private function merchantVisibilityScope($q)
    {
        $q->where(function ($qq) {
            $qq->whereNotIn('type', self::BUYER_PERSONAL_TYPES)
                ->whereOr('event_key', 'in', self::MERCHANT_VISIBLE_EVENT_KEYS);
        });
        return $q;
    }

    /**
     * 商户归属通知查询：收件账号（店主/员工）且（本店通知 OR 平台通知 mer_id=0）。
     * 保证商家只看本店/平台通知，不串店；现网一账号一店时与小程序 uid 口径一致。
     */
    private function merchantNoticeQuery(int $merId)
    {
        $uids = $this->merchantRecipientUids($merId);
        if (!$uids) return null;
        $q = Db::name(self::TABLE)->whereIn('uid', $uids)->where('receiver_type', 'user');
        $this->merchantVisibilityScope($q);
        return $q->where(function ($q2) use ($merId) {
            $q2->where('mer_id', $merId)->whereOr('mer_id', 0);
        });
    }

    /** PC 商户通知列表（同小程序 notice 超集结构 + id 别名 + pc_link 映射） */
    public function lstForMerchant(int $merId, int $page = 1, int $limit = 20): array
    {
        $page = max(1, $page);
        $limit = min(50, max(1, $limit));
        $base = $this->merchantNoticeQuery($merId);
        if (!$base) return ['list' => [], 'count' => 0, 'unread' => 0, 'page' => $page, 'limit' => $limit];
        $count = (int)(clone $base)->count();
        $unread = (int)(clone $base)->where('is_read', 0)->count();
        $rows = $base->order('notice_id DESC')->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->formatRow($r, true);
        }
        return ['list' => $list, 'count' => $count, 'unread' => $unread, 'page' => $page, 'limit' => $limit];
    }

    /** 商户归属通知未读数 */
    public function unreadForMerchant(int $merId): int
    {
        $base = $this->merchantNoticeQuery($merId);
        if (!$base) return 0;
        return (int)$base->where('is_read', 0)->count();
    }

    /** 小程序商户：按当前账号 uid 的商户类通知未读（排除买家个人通知；与 PC 商户口径一致） */
    public function unreadForMerchantUid(int $uid): int
    {
        if ($uid <= 0) return 0;
        $q = Db::name(self::TABLE)->where('uid', $uid)->where('receiver_type', 'user')->where('is_read', 0);
        $this->merchantVisibilityScope($q);
        return (int)$q->count();
    }

    /** 商户归属通知置已读（noticeId>0 单条；0 全部）；返回更新行数 */
    public function markReadForMerchant(int $merId, int $noticeId = 0): int
    {
        $base = $this->merchantNoticeQuery($merId);
        if (!$base) return 0;
        $q = $base->where('is_read', 0);
        if ($noticeId > 0) $q->where('notice_id', $noticeId);
        $upd = ['is_read' => 1];
        try {
            $upd['read_at'] = date('Y-m-d H:i:s');
        } catch (\Throwable $e) {
        }
        try {
            return (int)$q->update($upd);
        } catch (\Throwable $e) {
            unset($upd['read_at']);
            return (int)$q->update($upd);
        }
    }

    /** 买家已读客服回复：把该会话的 type=kefu 站内提醒同步置已读（防角标残留） */
    public function markKefuRead(int $uid, int $merId): int
    {
        if ($uid <= 0) return 0;
        $q = Db::name(self::TABLE)->where('uid', $uid)->where('receiver_type', 'user')
            ->where('type', 'kefu')->where('mer_id', $merId)->where('is_read', 0);
        try {
            return (int)$q->update(['is_read' => 1, 'read_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            return (int)$q->update(['is_read' => 1]);
        }
    }

    /** 通知行格式化（小程序/PC 超集字段）；$forPc=true 时追加 id 别名与 pc_link */
    private function formatRow(array $r, bool $forPc = false): array
    {
        $type = (string)$r['type'];
        $link = (string)$r['link'];
        $isRead = (int)$r['is_read'];
        $createTime = (string)$r['create_time'];
        $ts = $createTime !== '' ? strtotime($createTime) : 0;
        $row = [
            'notice_id' => (int)$r['notice_id'],
            'type' => $type,
            'type_text' => self::TYPE_TEXT[$type] ?? '消息',
            'category' => (string)($r['category'] ?? 'system'),
            'title' => (string)$r['title'],
            'content' => (string)$r['content'],
            'link' => $link,
            'jump_path' => $link,
            'event_key' => (string)($r['event_key'] ?? ''),
            'biz_type' => (string)($r['biz_type'] ?? ''),
            'biz_id' => (string)($r['biz_id'] ?? ''),
            'priority' => (int)($r['priority'] ?? 1),
            'is_read' => $isRead,
            'status' => $isRead,
            'read_at' => (string)($r['read_at'] ?? ''),
            'time' => $ts ? date('m-d H:i', $ts) : '',
            'time_text' => $ts ? date('Y-m-d H:i', $ts) : '',
        ];
        if ($forPc) {
            $row['id'] = $row['notice_id'];
            $row['pc_link'] = $this->pcLinkFor($link);
        }
        return $row;
    }

    /** 小程序路径 → PC 路由（仅已知项；未知返回空串，PC 可自行兜底/展开详情） */
    private function pcLinkFor(string $link): string
    {
        $link = trim($link);
        if ($link === '') return '';
        $path = (string)(parse_url($link, PHP_URL_PATH) ?: '');
        $query = [];
        $qs = parse_url($link, PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') parse_str($qs, $query);
        switch ($path) {
            case '/pages/meishida-merchant/merchant-products':
                return '/merchant/product/list';
            case '/pages/meishida-merchant/merchant-product-edit':
                $id = (int)($query['id'] ?? 0);
                // 2026-12-20：PC 已迁 V6 /shop 新端，有商品 id 时直达 V6 编辑页，避免跳到旧端 404
                if ($id > 0) return '/shop/product/publish?id=' . $id;
                return '/merchant/product/list';
            case '/pages/meishida-merchant/merchant-orders':
            case '/pages/meishida-order/order_detail':
            case '/pages/meishida-order/order-detail':
                return '/merchant/order/list';
            case '/pages/meishida-cate/kefu':
                return '/merchant/meishida/kefu';
            case '/pages/meishida-merchant/merchant-profit':
            case '/pages/meishida-merchant/merchant-profit-bill':
                return '/merchant/meishida/profit-bill';
            default:
                return '';
        }
    }
}
