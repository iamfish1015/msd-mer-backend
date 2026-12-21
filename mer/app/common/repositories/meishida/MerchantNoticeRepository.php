<?php
// +----------------------------------------------------------------------
// | 每食达二开：站内通知（D-452；P0 兼容保留 1.0.267）
// | 入驻/认证审核结果落库，C 端「我的-消息通知」读取
// | 表结构：eb_meishida_notice(notice_id,uid,mer_id,type,title,content,link,is_read,create_time + P0 新列)
// | 说明：P0 起 /api/meishida/notice/lst 统一由 NoticeController 提供（返回超集字段）；
// |       本仓库保留供旧调用/兼容，读路径统一加 receiver_type='user' 隔离平台消息。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class MerchantNoticeRepository
{
    const TABLE = 'meishida_notice';

    // 2026-12-13 P0-3：新增 product（商品审核通过/驳回结果通知）
    const TYPES = ['apply', 'cert', 'sample', 'profile', 'freight', 'product'];

    /** 写入通知：uid 为接收人；审核动作调用，失败仅记日志不影响主流程由调用方决定 */
    public function push(int $uid, int $merId, string $type, string $title, string $content, string $link = ''): void
    {
        if ($uid <= 0 || !in_array($type, self::TYPES, true)) return;
        Db::name(self::TABLE)->insert([
            'uid' => $uid,
            'mer_id' => $merId,
            'type' => $type,
            'title' => mb_substr(trim($title), 0, 100),
            'content' => mb_substr(trim($content), 0, 500),
            'link' => mb_substr(trim($link), 0, 255),
            'is_read' => 0,
            'create_time' => date('Y-m-d H:i:s'),
        ]);
    }

    public function summary(int $uid): array
    {
        return [
            'unread' => (int)Db::name(self::TABLE)->where('uid', $uid)->where('receiver_type', 'user')->where('is_read', 0)->count(),
        ];
    }

    public function lst(int $uid, array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));
        $query = Db::name(self::TABLE)->where('uid', $uid)->where('receiver_type', 'user');
        $count = (int)(clone $query)->count();
        $unread = (int)(clone $query)->where('is_read', 0)->count();
        $rows = (clone $query)->order('notice_id DESC')->page($page, $limit)->field(
            'notice_id,mer_id,type,title,content,link,is_read,create_time,category,event_key,biz_type,biz_id,priority,read_at'
        )->select()->toArray();
        foreach ($rows as &$row) {
            $row['notice_id'] = (int)$row['notice_id'];
            $row['mer_id'] = (int)$row['mer_id'];
            $row['is_read'] = (int)$row['is_read'];
            $row['status'] = $row['is_read'];
            $row['type_text'] = [
                'apply' => '入驻', 'cert' => '认证', 'sample' => '拿样',
                'profile' => '资料', 'freight' => '运费', 'product' => '商品',
                'audit' => '审核', 'order_pay' => '订单', 'order_delivery' => '物流',
                'after_sale' => '售后', 'rfq_quote' => '报价', 'withdraw' => '资金',
            ][$row['type']] ?? '通知';
            $row['time_text'] = $row['create_time'] ? date('Y-m-d H:i', strtotime((string)$row['create_time'])) : '';
            $row['jump_path'] = (string)($row['link'] ?? '');
        }
        unset($row);
        return ['count' => $count, 'unread' => $unread, 'list' => $rows];
    }

    public function read(int $uid, int $noticeId): array
    {
        $upd = ['is_read' => 1];
        $updated = Db::name(self::TABLE)->where('notice_id', $noticeId)->where('uid', $uid)->where('receiver_type', 'user')
            ->update($upd);
        return ['notice_id' => $noticeId, 'updated' => (int)$updated, 'unread' => $this->summary($uid)['unread']];
    }

    public function readAll(int $uid): array
    {
        $updated = Db::name(self::TABLE)->where('uid', $uid)->where('receiver_type', 'user')->where('is_read', 0)->update(['is_read' => 1]);
        return ['updated' => (int)$updated, 'unread' => 0];
    }
}
