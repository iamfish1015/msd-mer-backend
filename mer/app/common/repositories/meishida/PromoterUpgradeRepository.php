<?php
// +----------------------------------------------------------------------
// | 每食达 P0-4：推广员上级 / 升级分销员
// | 升级后自动把其拉新商户绑定为分销商户（复用 P0-3）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class PromoterUpgradeRepository
{
    const PROMOTER = 'meishida_promoter';
    const ROLE_BINDING = 'meishida_role_binding';
    const OWNER = 'meishida_merchant_owner';

    const PARENT_ROLES = ['province', 'city', 'service_provider', 'leader_l1'];

    public function lst(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::PROMOTER)->alias('p')
            ->leftJoin('user u', 'u.uid = p.uid')
            ->where('p.status', 1);
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $q->where(function ($x) use ($kw) {
                $x->whereLike('u.nickname', $kw)->whereOr('u.phone', 'like', $kw);
            });
        }
        if (!empty($where['parent_uid'])) $q->where('p.parent_uid', (int)$where['parent_uid']);
        if (isset($where['upgraded']) && $where['upgraded'] !== '') {
            if ((int)$where['upgraded'] === 1) $q->where('p.upgraded_distributor_uid', '>', 0);
            else $q->where('p.upgraded_distributor_uid', 0);
        }
        $count = (int)(clone $q)->count();
        $list = $q->field('p.*,u.nickname,u.phone')->order('p.promoter_id desc')
            ->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    public function setParent(int $uid, int $parentUid, string $parentRole): array
    {
        $promoter = $this->assertPromoter($uid);
        if ($parentUid <= 0) throw new ValidateException('上级 uid 必填');
        if (!in_array($parentRole, self::PARENT_ROLES, true)) throw new ValidateException('上级角色不合法');
        if ($parentUid === $uid) throw new ValidateException('不能绑定自己');

        return Db::transaction(function () use ($uid, $parentUid, $parentRole, $promoter) {
            Db::name(self::PROMOTER)->where('uid', $uid)->update([
                'parent_uid' => $parentUid, 'update_time' => date('Y-m-d H:i:s'),
            ]);
            // 旧关系停用，再写新关系（P0-1）
            Db::name('meishida_role_relation')->where('child_uid', $uid)
                ->where('child_role', 'promoter')->where('is_del', 0)->update([
                    'status' => 0, 'is_del' => 1, 'update_time' => date('Y-m-d H:i:s'),
                ]);
            $rel = app()->make(RoleRelationRepository::class)->save([
                'parent_uid' => $parentUid, 'parent_role' => $parentRole,
                'child_uid' => $uid, 'child_role' => 'promoter',
                'source' => 'admin',
            ]);
            return ['relation_id' => $rel['relation_id'], 'parent_uid' => $parentUid, 'parent_role' => $parentRole];
        });
    }

    public function upgrade(int $uid, int $operatorUid = 0): array
    {
        $promoter = $this->assertPromoter($uid);
        if ((int)$promoter['upgraded_distributor_uid'] > 0) {
            return ['already' => true, 'distributor_uid' => (int)$promoter['upgraded_distributor_uid'], 'bound' => 0, 'skipped'=>0];
        }

        return Db::transaction(function () use ($uid, $promoter, $operatorUid) {
            $now = date('Y-m-d H:i:s');
            $binding = Db::name(self::ROLE_BINDING)->where('uid', $uid)
                ->where('role_key', 'salesman')->where('is_del', 0)->find();
            if (!$binding) {
                $user = Db::name('user')->where('uid', $uid)->field('nickname')->find() ?: [];
                $name = trim((string)($user['nickname'] ?? '')) ?: ('推广员' . $uid);
                Db::name(self::ROLE_BINDING)->insert([
                    'role_key' => 'salesman', 'uid' => $uid, 'mer_id' => 0,
                    'name' => mb_substr($name, 0, 64), 'status' => 1, 'is_del' => 0,
                    'create_time' => $now, 'update_time' => $now,
                ]);
            } else {
                Db::name(self::ROLE_BINDING)->where('id', (int)$binding['id'])->update([
                    'status' => 1, 'is_del' => 0, 'update_time' => $now,
                ]);
            }

            Db::name(self::PROMOTER)->where('uid', $uid)->update([
                'upgraded_distributor_uid' => $uid, 'upgrade_time' => $now, 'update_time' => $now,
            ]);

            $owners = Db::name(self::OWNER)->where('acquired_by_promoter_uid', $uid)
                ->where('status', 1)->where('is_del', 0)->field('mer_id')->select()->toArray();
            $repo = app()->make(DistributorMerchantRepository::class);
            $bound = 0; $skipped = 0;
            foreach ($owners as $row) {
                $merId = (int)$row['mer_id'];
                if ($merId <= 0) continue;
                $existing = Db::name('meishida_distributor_merchant')->where('distributor_uid', $uid)
                    ->where('mer_id', $merId)->where('status', 1)->where('is_del', 0)->find();
                if ($existing) { $skipped++; continue; }
                $repo->save([
                    'distributor_uid' => $uid, 'mer_id' => $merId,
                    'bound_by_uid' => $operatorUid, 'source' => 'promoter_upgrade',
                    'remark' => '推广员升级自动绑定拉新商户',
                ]);
                $bound++;
            }
            return ['already' => false, 'distributor_uid' => $uid, 'bound' => $bound, 'skipped' => $skipped];
        });
    }

    private function assertPromoter(int $uid): array
    {
        if ($uid <= 0) throw new ValidateException('推广员 uid 必填');
        $row = Db::name(self::PROMOTER)->where('uid', $uid)->where('status', 1)->find();
        if (!$row) throw new ValidateException('推广员不存在或已停用');
        return $row;
    }
}
