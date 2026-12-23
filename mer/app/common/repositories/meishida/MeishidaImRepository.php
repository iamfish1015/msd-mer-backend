<?php
// +----------------------------------------------------------------------
// | 每食达：达人 × 商户 私信（刀4）
// | 口径（D2）：私信只允许在「招募单」上下文里发起，且双方必须与该招募有关：
// |   - 达人：对该招募报过名
// |   - 商户：是该招募的发起方
// |   会话唯一键 = (a_uid, b_uid, biz_type, biz_id)，biz_type 固定 star_recruit
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MeishidaImRepository
{
    const SESSION = 'meishida_im_session';
    const MESSAGE = 'meishida_im_message';
    const RECRUIT = 'meishida_star_recruit';
    const APPLY = 'meishida_star_recruit_apply';
    const DEAL = 'meishida_star_deal';
    const STAFF = 'meishida_merchant_staff';

    /** 打开/创建会话（招募上下文） */
    public function open(int $uid, int $recruitId): array
    {
        $recruitId = $recruitId;
        $this->assertCanTalk($uid, $recruitId);
        $recruit = Db::name(self::RECRUIT)->where('id', $recruitId)->find();
        $merId = (int)$recruit['mer_id'];
        $merUid = $this->merchantOwnerUid($merId);
        if ($merUid <= 0) throw new ValidateException('品牌还没有管理员，暂不能私信');
        if ($merUid === $uid) throw new ValidateException('不能和自己私信');
        $a = min($uid, $merUid);
        $b = max($uid, $merUid);
        $row = Db::name(self::SESSION)->where('a_uid', $a)->where('b_uid', $b)
            ->where('biz_type', 'star_recruit')->where('biz_id', $recruitId)->find();
        if ($row) return $this->sessionOut($row, $uid, $recruit);
        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name(self::SESSION)->insertGetId([
            'a_uid' => $a, 'b_uid' => $b, 'biz_type' => 'star_recruit', 'biz_id' => $recruitId,
            'last_msg' => '', 'last_time' => $now, 'a_unread' => 0, 'b_unread' => 0,
            'status' => 1, 'create_time' => $now,
        ]);
        return $this->sessionOut(Db::name(self::SESSION)->where('id', $id)->find(), $uid, $recruit);
    }

    /** 我的会话列表 */
    public function sessions(int $uid, int $page = 1, int $limit = 30): array
    {
        $page = max(1, $page);
        $limit = min(50, max(1, $limit));
        $q = Db::name(self::SESSION)->where(function ($q2) use ($uid) {
            $q2->where('a_uid', $uid)->whereOr('b_uid', $uid);
        })->where('status', 1);
        $count = (int)$q->count();
        $rows = $q->order('last_time desc,id desc')->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $r) {
            $peer = (int)$r['a_uid'] === $uid ? (int)$r['b_uid'] : (int)$r['a_uid'];
            $unread = (int)$r['a_uid'] === $uid ? (int)$r['a_unread'] : (int)$r['b_unread'];
            $user = Db::name('user')->where('uid', $peer)->field('nickname,avatar')->find() ?: [];
            $recruit = Db::name(self::RECRUIT)->where('id', (int)$r['biz_id'])->field('title')->find() ?: [];
            $list[] = [
                'id' => (int)$r['id'],
                'peer_uid' => $peer,
                'peer_name' => (string)($user['nickname'] ?? '用户' . $peer),
                'peer_avatar' => (string)($user['avatar'] ?? ''),
                'biz_type' => $r['biz_type'],
                'biz_id' => (int)$r['biz_id'],
                'biz_title' => (string)($recruit['title'] ?? ''),
                'last_msg' => (string)$r['last_msg'],
                'last_time' => $r['last_time'],
                'unread' => $unread,
            ];
        }
        $totalUnread = (int)Db::name(self::SESSION)->where(function ($q2) use ($uid) {
            $q2->where('a_uid', $uid)->whereOr('b_uid', $uid);
        })->where('status', 1)->where(function ($q2) use ($uid) {
            $q2->where('a_uid', $uid)->where('a_unread', '>', 0)->whereOr('b_uid', $uid)->where('b_unread', '>', 0);
        })->count();
        return ['list' => $list, 'count' => $count, 'unread' => $totalUnread];
    }

    /** 会话内的消息列表（倒序分页，前端反转） */
    public function history(int $uid, int $sessionId, int $page = 1, int $limit = 30): array
    {
        $s = Db::name(self::SESSION)->where('id', $sessionId)->find();
        if (!$s) throw new ValidateException('会话不存在');
        if ((int)$s['a_uid'] !== $uid && (int)$s['b_uid'] !== $uid) throw new ValidateException('无权查看该会话');
        $page = max(1, $page);
        $limit = min(50, max(1, $limit));
        $count = (int)Db::name(self::MESSAGE)->where('session_id', $sessionId)->count();
        $rows = Db::name(self::MESSAGE)->where('session_id', $sessionId)
            ->order('id desc')->page($page, $limit)->select()->toArray();
        $list = array_reverse(array_map(function ($m) use ($uid) {
            return [
                'id' => (int)$m['id'],
                'from_uid' => (int)$m['from_uid'],
                'mine' => (int)$m['from_uid'] === $uid ? 1 : 0,
                'content_type' => (int)$m['content_type'],
                'content' => (string)$m['content'],
                'is_read' => (int)$m['is_read'],
                'create_time' => $m['create_time'],
            ];
        }, $rows));
        // 进入会话即已读
        $field = (int)$s['a_uid'] === $uid ? 'a_unread' : 'b_unread';
        Db::name(self::SESSION)->where('id', $sessionId)->update([$field => 0]);
        Db::name(self::MESSAGE)->where('session_id', $sessionId)->where('to_uid', $uid)->where('is_read', 0)
            ->update(['is_read' => 1]);
        return ['list' => $list, 'count' => $count, 'session' => $this->sessionOut($s, $uid, null)];
    }

    /** 发送消息 */
    public function send(int $uid, int $sessionId, string $content, int $contentType = 1): array
    {
        $content = trim($content);
        if ($content === '') throw new ValidateException('消息不能为空');
        if (mb_strlen($content) > 500) throw new ValidateException('消息太长，最多 500 字');
        $s = Db::name(self::SESSION)->where('id', $sessionId)->where('status', 1)->find();
        if (!$s) throw new ValidateException('会话不存在');
        if ((int)$s['a_uid'] !== $uid && (int)$s['b_uid'] !== $uid) throw new ValidateException('无权发送');
        $this->assertCanTalk($uid, (int)$s['biz_id']);
        $to = (int)$s['a_uid'] === $uid ? (int)$s['b_uid'] : (int)$s['a_uid'];
        $now = date('Y-m-d H:i:s');
        $mid = (int)Db::name(self::MESSAGE)->insertGetId([
            'session_id' => $sessionId, 'from_uid' => $uid, 'to_uid' => $to,
            'content_type' => $contentType, 'content' => mb_substr($content, 0, 1000),
            'is_read' => 0, 'create_time' => $now,
        ]);
        $unreadField = $to === (int)$s['a_uid'] ? 'a_unread' : 'b_unread';
        Db::name(self::SESSION)->where('id', $sessionId)->update([
            'last_msg' => mb_substr($content, 0, 100), 'last_time' => $now,
        ]);
        Db::name(self::SESSION)->where('id', $sessionId)->inc($unreadField)->update([]);
        return ['message_id' => $mid, 'session_id' => $sessionId, 'create_time' => $now];
    }

    /** 未读数（消息红点） */
    public function unread(int $uid): int
    {
        $a = (int)Db::name(self::SESSION)->where('a_uid', $uid)->where('status', 1)->sum('a_unread');
        $b = (int)Db::name(self::SESSION)->where('b_uid', $uid)->where('status', 1)->sum('b_unread');
        return $a + $b;
    }

    // ==================== 内部 ====================

    private function assertCanTalk(int $uid, int $recruitId): void
    {
        $recruit = Db::name(self::RECRUIT)->where('id', $recruitId)->find();
        if (!$recruit) throw new ValidateException('招募不存在');
        $isMerchant = Db::name(self::STAFF)->where('uid', $uid)->where('mer_id', (int)$recruit['mer_id'])
            ->where('role', 1)->where('is_del', 0)->count() > 0;
        if ($isMerchant) return;
        $isStar = Db::name(self::APPLY)->where('recruit_id', $recruitId)->where('star_uid', $uid)->count() > 0;
        if ($isStar) return;
        $isDeal = Db::name(self::DEAL)->where('recruit_id', $recruitId)->where('star_uid', $uid)->count() > 0;
        if ($isDeal) return;
        throw new ValidateException('该招募还没报名，不能私信；先报名或等品牌选中');
    }

    private function merchantOwnerUid(int $merId): int
    {
        $row = Db::name(self::STAFF)->where('mer_id', $merId)->where('role', 1)->where('is_del', 0)
            ->order('id asc')->field('uid')->find();
        return $row ? (int)$row['uid'] : 0;
    }

    private function sessionOut(array $s, int $uid, ?array $recruit): array
    {
        $peer = (int)$s['a_uid'] === $uid ? (int)$s['b_uid'] : (int)$s['a_uid'];
        $user = Db::name('user')->where('uid', $peer)->field('nickname,avatar')->find() ?: [];
        if ($recruit === null) {
            $recruit = Db::name(self::RECRUIT)->where('id', (int)$s['biz_id'])->field('title')->find() ?: [];
        }
        return [
            'id' => (int)$s['id'],
            'peer_uid' => $peer,
            'peer_name' => (string)($user['nickname'] ?? '用户' . $peer),
            'peer_avatar' => (string)($user['avatar'] ?? ''),
            'biz_type' => $s['biz_type'],
            'biz_id' => (int)$s['biz_id'],
            'biz_title' => (string)($recruit['title'] ?? ''),
        ];
    }
}
