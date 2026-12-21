<?php
// +----------------------------------------------------------------------
// | 每食达 P0-1：角色上下级关系
// | 平台 → 区域（省/市）→ 服务商/团长 → 推广员/分销员
// | 规则：单父级、防自指、防环、层级≤4；不做上级抽成
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class RoleRelationRepository
{
    const TABLE = 'meishida_role_relation';

    const ROLE_LABELS = [
        'platform' => '平台',
        'province' => '省合伙人',
        'city' => '城市合伙人',
        'service_provider' => '服务商',
        'leader_l1' => '一级团长',
        'leader_l2' => '二级团长',
        'promoter' => '推广员',
        'salesman' => '分销员',
    ];

    /** 角色层：平台1，区域2，服务商/一级团3，二级团/推广员/分销员4 */
    const ROLE_LAYER = [
        'platform' => 1,
        'province' => 2,
        'city' => 2,
        'service_provider' => 3,
        'leader_l1' => 3,
        'leader_l2' => 4,
        'promoter' => 4,
        'salesman' => 4,
    ];

    const ALLOWED = [
        'platform' => ['province', 'city', 'service_provider', 'leader_l1'],
        'province' => ['city', 'service_provider', 'leader_l1', 'promoter', 'salesman'],
        'city' => ['service_provider', 'leader_l1', 'promoter', 'salesman'],
        'service_provider' => ['leader_l1', 'promoter', 'salesman'],
        'leader_l1' => ['leader_l2', 'promoter'],
        'leader_l2' => [],
        'promoter' => ['salesman'],
        'salesman' => [],
    ];

    const RELATION_TYPES = [
        'platform_channel', 'region_city', 'region_service_provider', 'region_leader',
        'service_leader', 'service_promoter', 'service_salesman', 'leader_team',
        'promoter_upgrade', 'manual',
    ];

    public function lst(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::TABLE)->alias('r')
            ->leftJoin('user u', 'u.uid = r.child_uid')
            ->where('r.is_del', 0);
        if (isset($where['parent_uid']) && $where['parent_uid'] !== '') $q->where('r.parent_uid', (int)$where['parent_uid']);
        if (!empty($where['parent_role'])) $q->where('r.parent_role', (string)$where['parent_role']);
        if (!empty($where['child_role'])) $q->where('r.child_role', (string)$where['child_role']);
        if (!empty($where['relation_type'])) $q->where('r.relation_type', (string)$where['relation_type']);
        if (isset($where['status']) && $where['status'] !== '') $q->where('r.status', (int)$where['status']);
        $count = (int)(clone $q)->count();
        $list = $q->field('r.*,u.nickname,u.phone')
            ->order('r.relation_id desc')
            ->page($page, $limit)
            ->select()->toArray();
        foreach ($list as &$row) {
            $row['parent_role_name'] = self::ROLE_LABELS[$row['parent_role']] ?? $row['parent_role'];
            $row['child_role_name'] = self::ROLE_LABELS[$row['child_role']] ?? $row['child_role'];
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    public function save(array $data): array
    {
        $parentUid = max(0, (int)($data['parent_uid'] ?? 0));
        $parentRole = (string)($data['parent_role'] ?? '');
        $childUid = (int)($data['child_uid'] ?? 0);
        $childRole = (string)($data['child_role'] ?? '');
        $relationType = (string)($data['relation_type'] ?? '');
        $source = (string)($data['source'] ?? 'admin');
        $remark = mb_substr((string)($data['remark'] ?? ''), 0, 255);

        $this->assertRole($parentRole, '父角色');
        $this->assertRole($childRole, '子角色');
        if ($childUid <= 0) throw new ValidateException('子用户 uid 必填');
        if ($parentRole === 'platform' && $parentUid !== 0) throw new ValidateException('平台父级 uid 必须为 0');
        if ($parentRole !== 'platform' && $parentUid <= 0) throw new ValidateException('父用户 uid 必填');
        if ($parentUid === $childUid) throw new ValidateException('不能绑定自己');

        $allowed = self::ALLOWED[$parentRole] ?? [];
        if (!in_array($childRole, $allowed, true)) {
            throw new ValidateException('不允许的角色关系：' . $parentRole . ' → ' . $childRole);
        }

        $parentLayer = self::ROLE_LAYER[$parentRole] ?? 0;
        $childLayer = self::ROLE_LAYER[$childRole] ?? 0;
        if ($childLayer > 4) throw new ValidateException('角色层级超过 4 层');
        if ($childLayer < $parentLayer) throw new ValidateException('子角色层级不能高于父角色');

        if ($parentRole === 'province' && $childRole === 'city') {
            $relationType = $relationType ?: 'region_city';
            if ($relationType !== 'region_city') throw new ValidateException('省→市关系类型必须为 region_city');
        } elseif ($parentRole === 'promoter' && $childRole === 'salesman') {
            $relationType = $relationType ?: 'promoter_upgrade';
            if ($relationType !== 'promoter_upgrade') throw new ValidateException('推广员升级分销员关系类型必须为 promoter_upgrade');
        } else {
            $relationType = $relationType ?: $this->defaultRelationType($parentRole, $childRole);
        }
        if (!in_array($relationType, self::RELATION_TYPES, true)) throw new ValidateException('关系类型不合法');

        $exists = Db::name(self::TABLE)->where('child_uid', $childUid)
            ->where('child_role', $childRole)->where('is_del', 0)->where('status', 1)->find();
        if ($exists) throw new ValidateException('该角色已有有效上级，请先停用原关系');

        if ($this->hasCycle($parentUid, $parentRole, $childUid)) {
            throw new ValidateException('绑定会形成环，已拒绝');
        }

        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name(self::TABLE)->insertGetId([
            'parent_uid' => $parentUid,
            'parent_role' => $parentRole,
            'child_uid' => $childUid,
            'child_role' => $childRole,
            'relation_type' => $relationType,
            'depth' => $childLayer,
            'status' => 1,
            'source' => $source,
            'effective_from' => !empty($data['effective_from']) ? (string)$data['effective_from'] : null,
            'effective_to' => !empty($data['effective_to']) ? (string)$data['effective_to'] : null,
            'remark' => $remark,
            'create_time' => $now,
            'update_time' => $now,
            'is_del' => 0,
        ]);
        return ['relation_id' => $id, 'depth' => $childLayer];
    }

    public function remove(int $id): bool
    {
        Db::name(self::TABLE)->where('relation_id', $id)->update([
            'status' => 0, 'is_del' => 1, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return true;
    }

    /** 关系树（默认平台根） */
    public function tree(int $parentUid = 0, string $parentRole = 'platform', int $maxDepth = 8): array
    {
        $rows = Db::name(self::TABLE)->where('parent_uid', $parentUid)
            ->where('parent_role', $parentRole)->where('is_del', 0)->where('status', 1)
            ->order('relation_id asc')->select()->toArray();
        $out = [];
        foreach ($rows as $row) {
            $node = [
                'relation_id' => (int)$row['relation_id'],
                'uid' => (int)$row['child_uid'],
                'role' => (string)$row['child_role'],
                'role_name' => self::ROLE_LABELS[$row['child_role']] ?? $row['child_role'],
                'relation_type' => (string)$row['relation_type'],
                'depth' => (int)$row['depth'],
                'children' => [],
            ];
            if ($node['depth'] < $maxDepth) {
                $node['children'] = $this->tree($node['uid'], $node['role'], $maxDepth);
            }
            $out[] = $node;
        }
        return $out;
    }

    private function assertRole(string $role, string $label): void
    {
        if (!isset(self::ROLE_LABELS[$role])) throw new ValidateException($label . '不合法');
    }

    private function defaultRelationType(string $parentRole, string $childRole): string
    {
        if ($parentRole === 'platform') return 'platform_channel';
        if (in_array($parentRole, ['province', 'city'], true)) {
            if ($childRole === 'service_provider') return 'region_service_provider';
            if ($childRole === 'leader_l1') return 'region_leader';
        }
        if ($parentRole === 'service_provider') {
            if ($childRole === 'leader_l1') return 'service_leader';
            if ($childRole === 'promoter') return 'service_promoter';
            if ($childRole === 'salesman') return 'service_salesman';
        }
        if ($parentRole === 'leader_l1' && $childRole === 'leader_l2') return 'leader_team';
        return 'manual';
    }

    private function hasCycle(int $parentUid, string $parentRole, int $childUid): bool
    {
        $uid = $parentUid;
        $role = $parentRole;
        $seen = [];
        for ($i = 0; $i < 10; $i++) {
            if ($uid === $childUid) return true;
            $key = $uid . '|' . $role;
            if (isset($seen[$key])) return true;
            $seen[$key] = true;
            $row = Db::name(self::TABLE)->where('child_uid', $uid)
                ->where('child_role', $role)->where('is_del', 0)->where('status', 1)->find();
            if (!$row) break;
            $uid = (int)$row['parent_uid'];
            $role = (string)$row['parent_role'];
        }
        return false;
    }
}
