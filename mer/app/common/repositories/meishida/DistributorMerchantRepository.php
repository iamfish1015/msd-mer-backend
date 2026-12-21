<?php
// +----------------------------------------------------------------------
// | 每食达 P0-3：分销员↔商户绑定
// | 多对多；同一分销员+商户唯一有效；商户确认/拒绝；解绑留历史
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class DistributorMerchantRepository
{
    const TABLE = 'meishida_distributor_merchant';

    public function lst(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::TABLE)->alias('b')
            ->leftJoin('merchant m', 'm.mer_id = b.mer_id')
            ->leftJoin('user u', 'u.uid = b.distributor_uid')
            ->where('b.is_del', 0);
        if (!empty($where['distributor_uid'])) $q->where('b.distributor_uid', (int)$where['distributor_uid']);
        if (!empty($where['mer_id'])) $q->where('b.mer_id', (int)$where['mer_id']);
        if (isset($where['status']) && $where['status'] !== '') $q->where('b.status', (int)$where['status']);
        if (isset($where['merchant_confirm']) && $where['merchant_confirm'] !== '') $q->where('b.merchant_confirm', (int)$where['merchant_confirm']);
        $count = (int)(clone $q)->count();
        $list = $q->field('b.*,m.mer_name,u.nickname,u.phone')
            ->order('b.bind_id desc')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    public function active(int $distributorUid, int $merId): array
    {
        return Db::name(self::TABLE)->where('distributor_uid', $distributorUid)
            ->where('mer_id', $merId)->where('status', 1)->where('is_del', 0)
            ->order('bind_id desc')->find() ?: [];
    }

    public function save(array $data): array
    {
        $distributorUid = (int)($data['distributor_uid'] ?? 0);
        $merId = (int)($data['mer_id'] ?? 0);
        if ($distributorUid <= 0) throw new ValidateException('分销员 uid 必填');
        if ($merId <= 0) throw new ValidateException('商户 ID 必填');
        $this->assertDistributor($distributorUid);
        if (!Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->count()) {
            throw new ValidateException('商户不存在');
        }

        $existing = $this->active($distributorUid, $merId);
        $now = date('Y-m-d H:i:s');
        $source = (string)($data['source'] ?? 'manual');
        $remark = mb_substr((string)($data['remark'] ?? ''), 0, 255);
        if ($existing) {
            Db::name(self::TABLE)->where('bind_id', (int)$existing['bind_id'])->update([
                'source' => $source, 'remark' => $remark, 'update_time' => $now,
            ]);
            return ['bind_id' => (int)$existing['bind_id'], 'updated' => true];
        }

        $id = (int)Db::name(self::TABLE)->insertGetId([
            'distributor_uid' => $distributorUid,
            'mer_id' => $merId,
            'bound_by_uid' => max(0, (int)($data['bound_by_uid'] ?? 0)),
            'source' => $source,
            'merchant_confirm' => 0,
            'status' => 1,
            'effective_from' => !empty($data['effective_from']) ? (string)$data['effective_from'] : date('Y-m-d'),
            'effective_to' => null,
            'remark' => $remark,
            'create_time' => $now,
            'update_time' => $now,
            'is_del' => 0,
        ]);
        return ['bind_id' => $id, 'created' => true];
    }

    public function confirm(int $bindId, int $confirm): bool
    {
        if (!in_array($confirm, [1, 2], true)) throw new ValidateException('确认状态不合法');
        $row = Db::name(self::TABLE)->where('bind_id', $bindId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('绑定不存在');
        Db::name(self::TABLE)->where('bind_id', $bindId)->update([
            'merchant_confirm' => $confirm,
            'status' => $confirm === 1 ? 1 : 0,
            'effective_to' => $confirm === 1 ? null : date('Y-m-d'),
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return true;
    }

    public function remove(int $bindId): bool
    {
        Db::name(self::TABLE)->where('bind_id', $bindId)->update([
            'status' => 0, 'effective_to' => date('Y-m-d'), 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return true;
    }

    private function assertDistributor(int $uid): void
    {
        $exists = Db::name('meishida_role_binding')->where('uid', $uid)
            ->where('role_key', 'salesman')->where('status', 1)->where('is_del', 0)->count();
        if (!$exists) throw new ValidateException('该用户不是有效的分销员');
    }
}
