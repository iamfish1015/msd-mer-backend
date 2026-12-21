<?php
// +----------------------------------------------------------------------
// | 每食达 P2-1：一级/二级团长
// | 申请默认一级 → 平台审核签约；一级设置二级并平台备案
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class LeaderRepository
{
    const PROFILE = 'meishida_leader_profile';
    const APPLY = 'meishida_role_apply';
    const BINDING = 'meishida_role_binding';
    const RELATION = 'meishida_role_relation';

    const TYPES = ['community' => '社区团长', 'sales' => '销售团长'];
    const STATUS = [0 => '待备案', 1 => '已备案', 2 => '已驳回'];

    /** 我的团长身份（档案 + 最近申请） */
    public function my(int $uid): array
    {
        $profile = Db::name(self::PROFILE)->where('uid', $uid)->where('is_del', 0)->find() ?: null;
        $apply = Db::name(self::APPLY)->where('uid', $uid)->where('role_key', 'leader')
            ->order('id desc')->find() ?: null;
        return [
            'has_profile' => (bool)$profile,
            'profile' => $profile ? $this->format($profile) : null,
            'apply' => $apply ? [
                'id' => (int)$apply['id'],
                'status' => (int)$apply['status'],
                'status_text' => [0 => '审核中', 1 => '已通过', 2 => '已驳回'][(int)$apply['status']] ?? '未知',
                'leader_type' => (string)($apply['leader_type'] ?? 'community'),
                'region' => (string)$apply['region'],
                'fail_msg' => (string)$apply['fail_msg'],
                'create_time' => (string)$apply['create_time'],
            ] : null,
        ];
    }

    /** 申请一级团长（默认一级，类型社区/销售） */
    public function apply(int $uid, array $data): array
    {
        $type = (string)($data['leader_type'] ?? 'community');
        if (!isset(self::TYPES[$type])) throw new ValidateException('团长类型仅支持社区/销售');
        $data['role_key'] = 'leader';
        $data['leader_type'] = $type;
        return app()->make(RoleApplyRepository::class)->submit($uid, $data);
    }

    /** 一级团长设置二级团长（平台备案） */
    public function setSub(int $parentUid, array $data): array
    {
        $parent = $this->assertLeader($parentUid, 1);
        $uid = (int)($data['uid'] ?? 0);
        $phone = trim((string)($data['phone'] ?? ''));
        if ($uid <= 0 && $phone !== '') {
            $uid = (int)Db::name('user')->where('phone', $phone)->value('uid');
        }
        if ($uid <= 0) throw new ValidateException('未找到该手机号对应的用户，请确认已注册');
        if ($uid === $parentUid) throw new ValidateException('不能设置自己为二级团长');

        $type = (string)($data['leader_type'] ?? $parent['leader_type']);
        if (!isset(self::TYPES[$type])) throw new ValidateException('团长类型仅支持社区/销售');
        $region = trim((string)($data['region_name'] ?? $parent['region_name']));
        if ($region === '') throw new ValidateException('请填写服务区域');
        if ((string)$parent['region_name'] !== '' && $region !== (string)$parent['region_name']) {
            throw new ValidateException('二级团长区域须与一级团长授权区域一致（' . $parent['region_name'] . '）');
        }
        $community = mb_substr(trim((string)($data['community_name'] ?? '')), 0, 64);
        $pickup = mb_substr(trim((string)($data['pickup_address'] ?? '')), 0, 255);
        if ($community === '') throw new ValidateException('请填写社区/群名称');
        if ($pickup === '') throw new ValidateException('请填写提货点地址');

        $childProfile = Db::name(self::PROFILE)->where('uid', $uid)->where('is_del', 0)->find();
        if ($childProfile && (int)$childProfile['level'] === 1) {
            throw new ValidateException('该用户已是一级团长，不能再设为二级');
        }
        if ($childProfile && (int)$childProfile['parent_uid'] > 0 && (int)$childProfile['parent_uid'] !== $parentUid) {
            throw new ValidateException('该用户已归属其他一级团长，请先解除');
        }

        $relRepo = app()->make(RoleRelationRepository::class);
        $bindingRepo = app()->make(RoleBindingRepository::class);
        $user = Db::name('user')->where('uid', $uid)->field('nickname')->find() ?: [];
        $name = trim((string)($user['nickname'] ?? '')) ?: ('团长' . $uid);
        $now = date('Y-m-d H:i:s');

        return Db::transaction(function () use ($uid, $parentUid, $type, $region, $community, $pickup, $phone, $name, $now, $relRepo, $bindingRepo) {
            Db::name(self::BINDING)->where('uid', $uid)->where('role_key', 'leader_l2')->where('mer_id', 0)
                ->update(['status' => 1, 'is_del' => 0, 'update_time' => $now]);
            $bindingRepo->save([
                'role_key' => 'leader_l2', 'uid' => $uid, 'mer_id' => 0, 'name' => $name,
            ]);
            Db::name(self::RELATION)->where('child_uid', $uid)->where('child_role', 'leader_l2')
                ->where('is_del', 0)->update(['status' => 0, 'is_del' => 1, 'update_time' => $now]);
            $relRepo->save([
                'parent_uid' => $parentUid, 'parent_role' => 'leader_l1',
                'child_uid' => $uid, 'child_role' => 'leader_l2',
                'source' => 'leader_l1',
            ]);

            $row = Db::name(self::PROFILE)->where('uid', $uid)->where('is_del', 0)->find();
            $payload = [
                'level' => 2, 'leader_type' => $type, 'parent_uid' => $parentUid,
                'region_name' => mb_substr($region, 0, 64), 'community_name' => $community,
                'pickup_address' => $pickup, 'phone' => $phone, 'status' => 0,
                'source' => 'leader_l1', 'update_time' => $now,
            ];
            if ($row) {
                Db::name(self::PROFILE)->where('profile_id', (int)$row['profile_id'])->update($payload);
                $profileId = (int)$row['profile_id'];
            } else {
                $profileId = (int)Db::name(self::PROFILE)->insertGetId($payload + [
                    'uid' => $uid, 'create_time' => $now, 'is_del' => 0,
                ]);
            }
            return ['profile_id' => $profileId, 'uid' => $uid, 'parent_uid' => $parentUid, 'status' => 0];
        });
    }

    /** 我的团队（一级团长视角：二级团长列表） */
    public function team(int $uid): array
    {
        $profile = Db::name(self::PROFILE)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$profile) throw new ValidateException('你还不是团长');
        $rows = Db::name(self::PROFILE)->alias('p')->leftJoin('user u', 'u.uid = p.uid')
            ->where('p.parent_uid', $uid)->where('p.level', 2)->where('p.is_del', 0)
            ->field('p.*,u.nickname,u.phone as user_phone')->order('p.profile_id desc')->select()->toArray();
        $list = array_map([$this, 'format'], $rows);
        foreach ($list as &$item) {
            $item['nickname'] = (string)($item['nickname'] ?? '');
            $item['user_phone'] = (string)($item['user_phone'] ?? '');
        }
        unset($item);
        return ['profile' => $this->format($profile), 'count' => count($list), 'list' => $list];
    }

    /** 平台：团长档案列表 */
    public function platformList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::PROFILE)->alias('p')->leftJoin('user u', 'u.uid = p.uid')
            ->where('p.is_del', 0);
        if (!empty($where['level'])) $query->where('p.level', (int)$where['level']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('p.status', (int)$where['status']);
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $query->where(function ($q) use ($kw) {
                $q->whereLike('u.nickname', $kw)->whereOr('u.phone', 'like', $kw)
                    ->whereOr('p.region_name', 'like', $kw);
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('p.*,u.nickname,u.phone as user_phone')->order('p.status asc,p.profile_id desc')
            ->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->format($row);
            $item['nickname'] = (string)($row['nickname'] ?? '');
            $item['user_phone'] = (string)($row['user_phone'] ?? '');
            $list[] = $item;
        }
        return ['count' => $count, 'list' => $list];
    }

    /** 平台：二级团长备案审核 */
    public function auditSub(int $profileId, int $status, string $failMsg, int $adminUid): array
    {
        if (!in_array($status, [1, 2], true)) throw new ValidateException('备案状态无效');
        $row = Db::name(self::PROFILE)->where('profile_id', $profileId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('团长档案不存在');
        if ((int)$row['level'] !== 2) throw new ValidateException('仅二级团长需要备案审核');
        $now = date('Y-m-d H:i:s');
        Db::name(self::PROFILE)->where('profile_id', $profileId)->update([
            'status' => $status,
            'remark' => $status === 2 ? mb_substr($failMsg, 0, 255) : '',
            'update_time' => $now,
        ]);
        Db::name(self::BINDING)->where('uid', (int)$row['uid'])->where('role_key', 'leader_l2')
            ->where('mer_id', 0)->update(['status' => $status === 1 ? 1 : 0, 'update_time' => $now]);
        return ['profile_id' => $profileId, 'status' => $status];
    }

    /** 平台：团长详情（含二级团队） */
    public function platformDetail(int $uid): array
    {
        $profile = Db::name(self::PROFILE)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$profile) throw new ValidateException('团长档案不存在');
        $children = Db::name(self::PROFILE)->alias('p')->leftJoin('user u', 'u.uid = p.uid')
            ->where('p.parent_uid', $uid)->where('p.is_del', 0)
            ->field('p.*,u.nickname,u.phone as user_phone')->select()->toArray();
        return [
            'profile' => $this->format($profile),
            'children' => array_map([$this, 'format'], $children),
        ];
    }

    /** L-5 平台设置结算周期（默认 T+6；T+3 需特批并留说明） */
    public function setSettleCycle(int $uid, int $cycle, string $remark, int $adminUid): array
    {
        if (!in_array($cycle, [3, 6], true)) throw new ValidateException('结算周期只支持 3 天（特批）或 6 天');
        $profile = Db::name(self::PROFILE)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$profile) throw new ValidateException('团长档案不存在');
        if ($cycle === 3 && trim($remark) === '') throw new ValidateException('T+3 特批需填写说明');
        Db::name(self::PROFILE)->where('profile_id', (int)$profile['profile_id'])->update([
            'settle_cycle' => $cycle,
            'settle_remark' => $cycle === 3 ? mb_substr($remark, 0, 255) : '',
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['uid' => $uid, 'settle_cycle' => $cycle, 'remark' => $cycle === 3 ? $remark : '', 'operator' => $adminUid];
    }

    private function assertLeader(int $uid, int $level): array
    {
        $profile = Db::name(self::PROFILE)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$profile) throw new ValidateException('你还没有团长身份');
        if ((int)$profile['level'] !== $level) throw new ValidateException('仅一级团长可设置二级团长');
        if ((int)$profile['status'] !== 1) throw new ValidateException('团长资格待平台备案，暂不可设置二级');
        return $profile;
    }

    public function format(array $row): array
    {
        $level = (int)($row['level'] ?? 1);
        $type = (string)($row['leader_type'] ?? 'community');
        $status = (int)($row['status'] ?? 0);
        return [
            'profile_id' => (int)($row['profile_id'] ?? 0),
            'uid' => (int)($row['uid'] ?? 0),
            'level' => $level,
            'level_text' => $level === 2 ? '二级团长' : '一级团长',
            'leader_type' => $type,
            'type_text' => self::TYPES[$type] ?? '团长',
            'parent_uid' => (int)($row['parent_uid'] ?? 0),
            'region_name' => (string)($row['region_name'] ?? ''),
            'community_name' => (string)($row['community_name'] ?? ''),
            'pickup_address' => (string)($row['pickup_address'] ?? ''),
            'phone' => (string)($row['phone'] ?? ''),
            'nickname' => (string)($row['nickname'] ?? ''),
            'user_phone' => (string)($row['user_phone'] ?? ''),
            'status' => $status,
            'status_text' => self::STATUS[$status] ?? '未知',
            'settle_cycle' => (int)($row['settle_cycle'] ?? 6) ?: 6,
            'settle_remark' => (string)($row['settle_remark'] ?? ''),
            'source' => (string)($row['source'] ?? ''),
            'remark' => (string)($row['remark'] ?? ''),
            'create_time' => (string)($row['create_time'] ?? ''),
        ];
    }
}
