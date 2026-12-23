<?php
// +----------------------------------------------------------------------
// | 每食达二开：商户分组（D-545 / J2）
// | 平台运营标签：一个商户可属于多个分组；只影响 C 端展示与排序，不参与价格
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MerchantGroupRepository
{
    const GROUP = 'meishida_merchant_group';
    const REL = 'meishida_merchant_group_rel';

    public function adminList(): array
    {
        $groups = Db::name(self::GROUP)->where('is_del', 0)
            ->order('sort DESC, group_id ASC')->select()->toArray();
        $ids = array_column($groups, 'group_id');
        $counts = $ids ? Db::name(self::REL)->whereIn('group_id', $ids)
            ->field('group_id, COUNT(*) cnt')->group('group_id')->select()->toArray() : [];
        $map = [];
        foreach ($counts as $c) $map[(int)$c['group_id']] = (int)$c['cnt'];
        foreach ($groups as &$g) {
            $g['group_id'] = (int)$g['group_id'];
            $g['sort'] = (int)$g['sort'];
            $g['status'] = (int)$g['status'];
            $g['member_count'] = $map[(int)$g['group_id']] ?? 0;
        }
        unset($g);
        return ['list' => $groups, 'count' => count($groups)];
    }

    public function save(array $data): array
    {
        $id = (int)($data['group_id'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        $sort = (int)($data['sort'] ?? 0);
        $status = (int)($data['status'] ?? 1);
        $remark = trim((string)($data['remark'] ?? ''));

        if ($name === '') throw new ValidateException('请填写分组名称');
        if (mb_strlen($name) > 16) throw new ValidateException('分组名称不超过 16 字');
        if (mb_strlen($remark) > 64) throw new ValidateException('备注不超过 64 字');
        if (!in_array($status, [0, 1], true)) $status = 1;

        $exists = Db::name(self::GROUP)->where('name', $name)->where('is_del', 0);
        if ($id > 0) $exists->where('group_id', '<>', $id);
        if ($exists->find()) throw new ValidateException('分组名称已存在');

        $now = date('Y-m-d H:i:s');
        if ($id > 0) {
            $row = Db::name(self::GROUP)->where('group_id', $id)->where('is_del', 0)->find();
            if (!$row) throw new ValidateException('分组不存在');
            Db::name(self::GROUP)->where('group_id', $id)->update([
                'name' => $name, 'sort' => $sort, 'status' => $status,
                'remark' => $remark, 'update_time' => $now,
            ]);
            return ['group_id' => $id, 'updated' => true];
        }

        $id = (int)Db::name(self::GROUP)->insertGetId([
            'name' => $name, 'sort' => $sort, 'status' => $status,
            'remark' => $remark, 'is_del' => 0, 'create_time' => $now, 'update_time' => $now,
        ]);
        return ['group_id' => $id, 'created' => true];
    }

    public function toggle(int $id, int $status): array
    {
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态错误');
        $row = Db::name(self::GROUP)->where('group_id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('分组不存在');
        Db::name(self::GROUP)->where('group_id', $id)->update(['status' => $status, 'update_time' => date('Y-m-d H:i:s')]);
        return ['group_id' => $id, 'status' => $status];
    }

    public function delete(int $id): array
    {
        $row = Db::name(self::GROUP)->where('group_id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('分组不存在');
        Db::transaction(function () use ($id) {
            Db::name(self::GROUP)->where('group_id', $id)->update([
                'is_del' => 1, 'update_time' => date('Y-m-d H:i:s'),
            ]);
            Db::name(self::REL)->where('group_id', $id)->delete();
        });
        return ['group_id' => $id, 'deleted' => true];
    }

    public function members(int $groupId): array
    {
        $group = $this->assertGroup($groupId);
        $rows = Db::name(self::REL)->alias('r')
            ->join('merchant m', 'm.mer_id = r.mer_id', 'left')
            ->where('r.group_id', $groupId)
            ->field('r.mer_id, r.sort, m.mer_name, m.mer_avatar, m.mer_state, m.status, m.is_del')
            ->order('r.sort DESC, r.id ASC')->select()->toArray();
        foreach ($rows as &$r) {
            $r['mer_id'] = (int)$r['mer_id'];
            $r['sort'] = (int)$r['sort'];
            $r['mer_name'] = (string)($r['mer_name'] ?? ('商户#' . $r['mer_id']));
            $r['open'] = ((int)($r['is_del'] ?? 1) === 0 && (int)($r['status'] ?? 0) === 1 && (int)($r['mer_state'] ?? 0) === 1);
            unset($r['is_del']);
        }
        unset($r);
        return ['group' => ['group_id' => (int)$group['group_id'], 'name' => (string)$group['name']], 'list' => $rows];
    }

    public function assign(int $groupId, array $merIds, int $sort = 0): array
    {
        $this->assertGroup($groupId);
        $merIds = array_values(array_unique(array_filter(array_map('intval', $merIds))));
        if (!count($merIds)) throw new ValidateException('请选择品牌');
        if (count($merIds) > 50) throw new ValidateException('单次最多添加 50 个品牌');

        $valid = Db::name('merchant')->whereIn('mer_id', $merIds)->where('is_del', 0)->column('mer_id');
        $valid = array_map('intval', $valid);
        if (!count($valid)) throw new ValidateException('品牌不存在');
        $existing = Db::name(self::REL)->where('group_id', $groupId)->whereIn('mer_id', $valid)->column('mer_id');
        $existing = array_map('intval', $existing);
        $add = array_values(array_diff($valid, $existing));
        if (count($add)) {
            $now = date('Y-m-d H:i:s');
            $rows = [];
            foreach ($add as $merId) $rows[] = [
                'group_id' => $groupId, 'mer_id' => $merId, 'sort' => $sort, 'create_time' => $now,
            ];
            Db::name(self::REL)->insertAll($rows);
        }
        return ['group_id' => $groupId, 'added' => count($add), 'skipped' => count($valid) - count($add), 'invalid' => count($merIds) - count($valid)];
    }

    public function remove(int $groupId, int $merId): array
    {
        $this->assertGroup($groupId);
        $deleted = Db::name(self::REL)->where('group_id', $groupId)->where('mer_id', $merId)->delete();
        return ['group_id' => $groupId, 'mer_id' => $merId, 'deleted' => (int)$deleted];
    }

    public function candidates(int $groupId, string $keyword = ''): array
    {
        $this->assertGroup($groupId);
        $in = Db::name(self::REL)->where('group_id', $groupId)->column('mer_id');
        $query = Db::name('merchant')->where('is_del', 0)
            ->when(count($in), function ($q) use ($in) { $q->whereNotIn('mer_id', array_map('intval', $in)); })
            ->when($keyword !== '', function ($q) use ($keyword) { $q->whereLike('mer_name', "%{$keyword}%"); })
            ->field('mer_id, mer_name, mer_state, status')
            ->order('mer_id ASC')->limit(50);
        $rows = $query->select()->toArray();
        foreach ($rows as &$r) {
            $r['mer_id'] = (int)$r['mer_id'];
            $r['open'] = ((int)$r['status'] === 1 && (int)$r['mer_state'] === 1);
        }
        unset($r);
        return ['list' => $rows];
    }

    public function publicGroups(): array
    {
        $groups = Db::name(self::GROUP)->where('is_del', 0)->where('status', 1)
            ->order('sort DESC, group_id ASC')->field('group_id, name, sort, remark')->select()->toArray();
        if (!count($groups)) return ['list' => []];
        $ids = array_column($groups, 'group_id');
        $counts = Db::name(self::REL)->alias('r')
            ->join('merchant m', 'm.mer_id = r.mer_id')
            ->whereIn('r.group_id', $ids)
            ->where('m.is_del', 0)->where('m.status', 1)->where('m.mer_state', 1)
            ->field('r.group_id, COUNT(*) cnt')->group('r.group_id')->select()->toArray();
        $map = [];
        foreach ($counts as $c) $map[(int)$c['group_id']] = (int)$c['cnt'];
        $list = [];
        foreach ($groups as $g) {
            $g['group_id'] = (int)$g['group_id'];
            $g['merchant_count'] = $map[(int)$g['group_id']] ?? 0;
            if ($g['merchant_count'] > 0) $list[] = $g;
        }
        return ['list' => $list];
    }

    public function publicMerchants(int $groupId): array
    {
        $group = Db::name(self::GROUP)->where('group_id', $groupId)->where('is_del', 0)->where('status', 1)->find();
        if (!$group) throw new ValidateException('分组不存在或已停用');
        $rows = Db::name(self::REL)->alias('r')
            ->join('merchant m', 'm.mer_id = r.mer_id')
            ->where('r.group_id', $groupId)
            ->where('m.is_del', 0)->where('m.status', 1)->where('m.mer_state', 1)
            ->field('r.mer_id, r.sort, m.mer_name, m.mer_avatar, m.mer_banner, m.sales, m.mer_keyword')
            ->order('r.sort DESC, r.id ASC')->select()->toArray();
        foreach ($rows as &$r) {
            $r['mer_id'] = (int)$r['mer_id'];
            $r['sort'] = (int)$r['sort'];
            $r['sales'] = (int)($r['sales'] ?? 0);
        }
        unset($r);
        return ['group' => ['group_id' => (int)$group['group_id'], 'name' => (string)$group['name']], 'list' => $rows];
    }

    private function assertGroup(int $groupId): array
    {
        if ($groupId <= 0) throw new ValidateException('分组 ID 不能为空');
        $row = Db::name(self::GROUP)->where('group_id', $groupId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('分组不存在');
        return $row;
    }
}
