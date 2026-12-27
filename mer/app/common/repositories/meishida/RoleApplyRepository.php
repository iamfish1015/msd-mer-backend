<?php
// +----------------------------------------------------------------------
// | 每食达 P1：服务商/团长/区域合伙人入驻申请
// | 流程：小程序提交 → 平台审核 → 通过自动写 role_binding（全平台，mer_id=0）
// | 2026-12-12 角色7/8修复：
// |   P0-1 审核包事务 + 团长档案复活（软删档案仍占用 uk_uid，必须 update 而非 insert）；
// |   P1 区域合伙人（province/city）复用本表申请，通过后写 region_partner + role_binding。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class RoleApplyRepository
{
    const TABLE = 'meishida_role_apply';
    const ROLES = [
        'service_provider' => '服务商',
        'leader' => '团长',
        'province' => '省合伙人',
        'city' => '城市合伙人',
        // 2026-12-27 Task 5（分润两线）：工厂 / 经销商 为可申请角色（与 eb_meishida_profit_role_type 对齐）
        'factory' => '工厂',
        'dealer' => '经销商',
    ];
    /** 区域合伙人角色（与 eb_meishida_region_partner.level / role_binding.role_key 对齐） */
    const REGION_ROLES = ['province', 'city'];

    public function my(int $uid): array
    {
        $roles = [];
        foreach (self::ROLES as $key => $name) {
            $row = Db::name(self::TABLE)->where('uid', $uid)->where('role_key', $key)
                ->order('id desc')->find();
            $roles[] = [
                'role_key' => $key,
                'role_name' => $name,
                'leader_type' => $row ? (string)($row['leader_type'] ?? 'community') : 'community',
                'has_apply' => (bool)$row,                'status' => $row ? (int)$row['status'] : -1,
                'status_text' => $row ? $this->statusText((int)$row['status']) : '未申请',
                'real_name' => $row ? (string)$row['real_name'] : '',
                'phone' => $row ? (string)$row['phone'] : '',
                'wechat' => $row ? (string)$row['wechat'] : '',
                'region' => $row ? (string)$row['region'] : '',
                'company' => $row ? (string)$row['company'] : '',
                'remark' => $row ? (string)$row['remark'] : '',
                'years' => $row ? (float)$row['years'] : 0,
                'monthly_gmv' => $row ? (float)$row['monthly_gmv'] : 0,
                'team_size' => $row ? (int)$row['team_size'] : 0,
                'advantages' => $row ? (string)$row['advantages'] : '',
                'expectation' => $row ? (string)$row['expectation'] : '',
                'brand_count' => $row ? (int)$row['brand_count'] : 0,
                'warehouse_area' => $row ? (string)$row['warehouse_area'] : '',
                'channel_types' => $row && $row['channel_types'] !== '' ? explode(',', (string)$row['channel_types']) : [],
                'group_count' => $row ? (int)$row['group_count'] : 0,
                'member_count' => $row ? (int)$row['member_count'] : 0,
                'community_count' => $row ? (int)$row['community_count'] : 0,
                'operating_months' => $row ? (int)$row['operating_months'] : 0,
                'coverage_area' => $row ? (string)$row['coverage_area'] : '',
                'fail_msg' => $row ? (string)$row['fail_msg'] : '',
                'create_time' => $row ? (string)$row['create_time'] : '',
            ];
        }
        return ['list' => $roles];
    }

    public function submit(int $uid, array $data): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $roleKey = (string)($data['role_key'] ?? '');
        if (!isset(self::ROLES[$roleKey])) throw new ValidateException('请选择申请角色（服务商/团长/区域合伙人/工厂/经销商）');
        $leaderType = (string)($data['leader_type'] ?? 'community');
        if (!in_array($leaderType, ['community', 'sales'], true)) $leaderType = 'community';
        $phone = trim((string)($data['phone'] ?? ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) throw new ValidateException('请输入正确的手机号');
        $realName = trim((string)($data['real_name'] ?? ''));
        if ($realName === '') throw new ValidateException('请填写真实姓名');
        $region = trim((string)($data['region'] ?? ''));
        if ($region === '') throw new ValidateException('请填写服务区域');
        $company = mb_substr(trim((string)($data['company'] ?? '')), 0, 128);
        $remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 255);
        $wechat = mb_substr(trim((string)($data['wechat'] ?? '')), 0, 64);
        $years = max(0, min(60, round((float)($data['years'] ?? 0), 1)));
        $monthlyGmv = max(0, min(1000000, round((float)($data['monthly_gmv'] ?? 0), 2)));
        $teamSize = max(0, min(100000, (int)($data['team_size'] ?? 0)));
        $advantages = mb_substr(trim((string)($data['advantages'] ?? '')), 0, 500);
        $expectation = mb_substr(trim((string)($data['expectation'] ?? '')), 0, 500);
        $brandCount = max(0, min(10000, (int)($data['brand_count'] ?? 0)));
        $warehouseArea = mb_substr(trim((string)($data['warehouse_area'] ?? '')), 0, 60);
        $channelTypes = $data['channel_types'] ?? [];
        $channelTypes = is_array($channelTypes) ? $channelTypes : explode(',', (string)$channelTypes);
        $allowedChannels = ['餐饮', '商超', '社区团购', '电商', '批发市场', '其他'];
        $channelTypes = array_values(array_intersect($allowedChannels, array_map('trim', $channelTypes)));
        $groupCount = max(0, min(100000, (int)($data['group_count'] ?? 0)));
        $memberCount = max(0, min(10000000, (int)($data['member_count'] ?? 0)));
        $communityCount = max(0, min(100000, (int)($data['community_count'] ?? 0)));
        $operatingMonths = max(0, min(600, (int)($data['operating_months'] ?? 0)));
        $coverageArea = mb_substr(trim((string)($data['coverage_area'] ?? '')), 0, 255);

        if ($roleKey === 'service_provider' && !$channelTypes) {
            throw new ValidateException('请选择渠道类型');
        }
        if ($roleKey === 'leader') {
            if ($groupCount <= 0) throw new ValidateException('请填写旗下群数');
            if ($memberCount <= 0) throw new ValidateException('请填写群总人数');
            if ($operatingMonths <= 0) throw new ValidateException('请填写做团时长');
            if ($coverageArea === '') throw new ValidateException('请填写覆盖区域');
            if ($communityCount <= 0) throw new ValidateException('请填写覆盖小区数');
        }
        $isRegionRole = in_array($roleKey, self::REGION_ROLES, true);
        if ($isRegionRole) {
            // 区域合伙人：region=省/市名称；省合伙人用 coverage_area 存下辖城市（逗号分隔）
            if ($roleKey === 'province' && $coverageArea === '') {
                throw new ValidateException('省合伙人请填写下辖城市（逗号分隔）');
            }
        } else {
            if ($monthlyGmv <= 0) throw new ValidateException('请填写过往月产值');
            if ($advantages === '') throw new ValidateException('请填写优势与关键数据');
        }

        $last = Db::name(self::TABLE)->where('uid', $uid)->where('role_key', $roleKey)
            ->order('id desc')->find();
        if ($last && in_array((int)$last['status'], [0, 1], true)) {
            $blocked = true;
            // 已通过但角色被停用/软删（团长档案、区域合伙人、服务商绑定不再生效）时允许重新申请
            if ((int)$last['status'] === 1) {
                $blocked = $this->hasActiveRole($uid, $roleKey);
            }
            if ($blocked) {
                throw new ValidateException((int)$last['status'] === 0 ? '申请审核中，请耐心等待' : '您已通过该角色审核');
            }
        }

        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name(self::TABLE)->insertGetId([
            'uid' => $uid,
            'role_key' => $roleKey,
            'leader_type' => $roleKey === 'leader' ? $leaderType : 'community',
            'real_name' => mb_substr($realName, 0, 50),
            'phone' => $phone,
            'wechat' => $wechat,
            'region' => mb_substr($region, 0, 64),
            'company' => $company,
            'remark' => $remark,
            'years' => $years,
            'monthly_gmv' => $monthlyGmv,
            'team_size' => $teamSize,
            'advantages' => $advantages,
            'expectation' => $expectation,
            'brand_count' => $brandCount,
            'warehouse_area' => $warehouseArea,
            'channel_types' => implode(',', $channelTypes),
            'group_count' => $groupCount,
            'member_count' => $memberCount,
            'community_count' => $communityCount,
            'operating_months' => $operatingMonths,
            'coverage_area' => $coverageArea,
            'status' => 0,
            'fail_msg' => '',
            'audit_uid' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        return ['id' => $id, 'status' => 0, 'status_text' => '审核中'];
    }

    /** 角色当前是否生效（决定「已通过申请」是否允许重新提交） */
    private function hasActiveRole(int $uid, string $roleKey): bool
    {
        if ($roleKey === 'leader') {
            return Db::name('meishida_leader_profile')->where('uid', $uid)
                ->where('is_del', 0)->where('status', 1)->count() > 0;
        }
        if (in_array($roleKey, self::REGION_ROLES, true)) {
            return Db::name('meishida_region_partner')->where('uid', $uid)->where('level', $roleKey)
                ->where('is_del', 0)->where('status', 1)->count() > 0;
        }
        return Db::name('meishida_role_binding')->where('uid', $uid)->where('role_key', $roleKey)
            ->where('is_del', 0)->where('status', 1)->count() > 0;
    }

    public function lst(array $where): array
    {
        $query = Db::name(self::TABLE)->alias('a')->leftJoin('user u', 'u.uid = a.uid');
        if (!empty($where['role_key'])) $query->where('a.role_key', (string)$where['role_key']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('a.status', (int)$where['status']);
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $query->where(function ($q) use ($kw) {
                $q->whereLike('a.real_name', $kw)->whereOr('a.phone', 'like', $kw)
                    ->whereOr('u.nickname', 'like', $kw);
            });
        }
        $count = (int)(clone $query)->count();
        $list = $query->field('a.*,u.nickname')->order('a.status asc,a.id desc')
            ->page(max(1, (int)($where['page'] ?? 1)), min(100, max(1, (int)($where['limit'] ?? 20))))
            ->select()->toArray();
        foreach ($list as &$row) {
            $row['role_name'] = self::ROLES[$row['role_key']] ?? $row['role_key'];
            $row['status_text'] = $this->statusText((int)$row['status']);
            $row['phone'] = $this->maskPhone((string)$row['phone']);
            $row['channel_types'] = $row['channel_types'] !== '' ? explode(',', (string)$row['channel_types']) : [];
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    /**
     * 审核：通过自动写服务商/团长/区域合伙人收益绑定（全平台）
     * P0-1：整段包事务；状态用 CAS 防并发重复审核；团长档案按 uid（含软删）复活；
     *       区域合伙人通过后写 region_partner + role_binding(role_key=province/city)。
     */
    public function audit(int $id, int $status, int $adminUid, string $failMsg = ''): array
    {
        if (!in_array($status, [1, 2], true)) throw new ValidateException('审核状态无效');
        $now = date('Y-m-d H:i:s');
        return Db::transaction(function () use ($id, $status, $adminUid, $failMsg, $now) {
            $row = Db::name(self::TABLE)->where('id', $id)->lock(true)->find();
            if (!$row) throw new ValidateException('申请不存在');
            if ((int)$row['status'] !== 0) throw new ValidateException('该申请不在待审核状态');
            $affected = Db::name(self::TABLE)->where('id', $id)->where('status', 0)->update([
                'status' => $status,
                'fail_msg' => $status === 2 ? mb_substr($failMsg, 0, 255) : '',
                'audit_uid' => $adminUid,
                'audit_time' => $now,
                'update_time' => $now,
            ]);
            if (!$affected) throw new ValidateException('该申请已被其他管理员处理');
            if ($status !== 1) return ['id' => $id, 'status' => $status];

            $roleKey = (string)$row['role_key'];
            if (in_array($roleKey, self::REGION_ROLES, true)) {
                $this->grantRegionPartner($row);
            } else {
                $isLeader = $roleKey === 'leader';
                app()->make(RoleBindingRepository::class)->save([
                    'role_key' => $isLeader ? 'leader_l1' : $roleKey,
                    'uid' => (int)$row['uid'],
                    'mer_id' => 0,
                    'name' => (string)$row['real_name'],
                ]);
                if ($isLeader) $this->upsertLeaderProfile($row, $now);
            }
            return ['id' => $id, 'status' => $status];
        });
    }

    /**
     * P0-1：团长档案落库（按 uid 查询，包含软删档案）
     * 唯一键 uk_uid 只允许一行：软删档案仍在占位，必须复活 update；直接 insert 必报 1062。
     */
    private function upsertLeaderProfile(array $row, string $now): void
    {
        $uid = (int)$row['uid'];
        $payload = [
            'level' => 1,
            'leader_type' => (string)($row['leader_type'] ?? 'community'),
            'parent_uid' => 0,
            'region_name' => (string)$row['region'],
            'community_name' => (string)$row['coverage_area'],
            'pickup_address' => (string)$row['coverage_area'],
            'phone' => (string)$row['phone'],
            'status' => 1,
            'source' => 'apply',
            'is_del' => 0,
            'update_time' => $now,
        ];
        $profile = Db::name('meishida_leader_profile')->where('uid', $uid)->lock(true)->find();
        if ($profile) {
            Db::name('meishida_leader_profile')->where('profile_id', (int)$profile['profile_id'])->update($payload);
            return;
        }
        Db::name('meishida_leader_profile')->insert($payload + ['uid' => $uid, 'create_time' => $now]);
    }

    /** 区域合伙人审核通过：写 region_partner（assign 内部同时补 role_binding province/city） */
    private function grantRegionPartner(array $row): void
    {
        $level = (string)$row['role_key'];
        $region = trim((string)$row['region']);
        if ($region === '') throw new ValidateException('申请缺少区域名称，无法开通');
        $cities = trim((string)($row['coverage_area'] ?? ''));
        if ($level === 'province' && $cities === '') {
            throw new ValidateException('省合伙人缺少下辖城市，无法开通');
        }
        // 合伙人分成比例默认 10%（commission_config.region.partner_rate 可配）
        $ratePct = 10.0;
        try {
            $v = app()->make(MeishidaCommissionConfigRepository::class)->getFloat('region.partner_rate', 10);
            if ($v > 0 && $v <= 30) $ratePct = $v;
        } catch (\Throwable $e) {
            // 配置缺失按 10% 默认，后台可再调
        }
        app()->make(RegionPartnerRepository::class)->assign([
            'uid' => (int)$row['uid'],
            'level' => $level,
            'region_name' => $region,
            'city_names' => $level === 'province' ? $cities : '',
            'rate' => $ratePct,
        ], 0);
    }

    private function statusText(int $status): string
    {
        return [0 => '审核中', 1 => '已通过', 2 => '已驳回'][$status] ?? '未知';
    }

    private function maskPhone(string $phone): string
    {
        if (strlen($phone) < 7) return $phone;
        return substr($phone, 0, 3) . '****' . substr($phone, -4);
    }
}
