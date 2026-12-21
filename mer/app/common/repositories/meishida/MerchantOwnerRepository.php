<?php
// +----------------------------------------------------------------------
// | 每食达 P0-2：商户归属 owner
// | 一个商户只有一个有效归属：省/市/服务商/平台；变更留历史与原因
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\OwnershipMeta;
use think\exception\ValidateException;
use think\facade\Db;

class MerchantOwnerRepository
{
    const TABLE = 'meishida_merchant_owner';

    const OWNER_TYPES = [
        'province' => '省合伙人',
        'city' => '城市合伙人',
        'service_provider' => '服务商',
        'platform' => '平台',
    ];

    public function lst(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::TABLE)->alias('o')
            ->leftJoin('merchant m', 'm.mer_id = o.mer_id')
            ->leftJoin('user u', 'u.uid = o.owner_uid')
            ->where('o.is_del', 0);
        if (!empty($where['mer_id'])) $q->where('o.mer_id', (int)$where['mer_id']);
        if (!empty($where['owner_type'])) $q->where('o.owner_type', (string)$where['owner_type']);
        if (!empty($where['owner_uid'])) $q->where('o.owner_uid', (int)$where['owner_uid']);
        if (isset($where['status']) && $where['status'] !== '') $q->where('o.status', (int)$where['status']);
        $count = (int)(clone $q)->count();
        $list = $q->field('o.*,m.mer_name,m.mer_city,u.nickname,u.real_name,u.phone')
            ->order('o.owner_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['owner_type_name'] = self::OWNER_TYPES[$row['owner_type']] ?? $row['owner_type'];
            $row['owner_name'] = (int)($row['owner_uid'] ?? 0) > 0
                ? OwnershipMeta::displayName(
                    (int)$row['owner_uid'],
                    (string)($row['real_name'] ?? ''),
                    (string)($row['nickname'] ?? '')
                )
                : '平台直营';
            // P0：列表不下发完整手机号；保留 phone 键（掩码值）兼容旧前端，新增 phone_masked 供新前端使用
            $phoneMasked = OwnershipMeta::maskPhone($row['phone'] ?? '');
            $row['phone_masked'] = $phoneMasked;
            $row['phone'] = $phoneMasked;
            $row['source_text'] = OwnershipMeta::ownerSourceText((string)($row['source'] ?? ''));
            $row['status_text'] = ((int)($row['status'] ?? 0) === 1) ? '启用' : '停用';
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    public function active(int $merId): array
    {
        return Db::name(self::TABLE)->where('mer_id', $merId)->where('status', 1)
            ->where('is_del', 0)->order('owner_id desc')->find() ?: [];
    }

    public function detail(int $merId): array
    {
        $history = Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0)
            ->order('owner_id desc')->select()->toArray();
        foreach ($history as &$row) {
            $row['owner_type_name'] = self::OWNER_TYPES[$row['owner_type']] ?? $row['owner_type'];
        }
        unset($row);
        $active = $this->active($merId);
        if ($active) $active['owner_type_name'] = self::OWNER_TYPES[$active['owner_type']] ?? $active['owner_type'];
        return ['active' => $active, 'history' => $history];
    }

    public function save(array $data): array
    {
        $merId = (int)($data['mer_id'] ?? 0);
        if ($merId <= 0) throw new ValidateException('商户 ID 必填');
        if (!Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->count()) {
            throw new ValidateException('商户不存在');
        }

        $ownerType = (string)($data['owner_type'] ?? '');
        if (!isset(self::OWNER_TYPES[$ownerType])) throw new ValidateException('归属类型不合法');
        $ownerUid = (int)($data['owner_uid'] ?? 0);
        if ($ownerType === 'platform') {
            $ownerUid = 0;
        } elseif ($ownerUid <= 0) {
            throw new ValidateException('归属人 uid 必填');
        } else {
            $this->assertOwnerRole($ownerType, $ownerUid);
        }

        $promoterUid = max(0, (int)($data['acquired_by_promoter_uid'] ?? 0));
        if ($promoterUid > 0 && !Db::name('meishida_promoter')->where('uid', $promoterUid)->where('status', 1)->count()) {
            throw new ValidateException('拉新推广员不存在或已停用');
        }

        $remark = mb_substr((string)($data['remark'] ?? ''), 0, 255);
        $source = (string)($data['source'] ?? 'admin');
        $current = $this->active($merId);
        $now = date('Y-m-d H:i:s');

        if ($current) {
            if ((string)$current['owner_type'] === $ownerType && (int)$current['owner_uid'] === $ownerUid) {
                Db::name(self::TABLE)->where('owner_id', (int)$current['owner_id'])->update([
                    'acquired_by_promoter_uid' => $promoterUid,
                    'remark' => $remark,
                    'update_time' => $now,
                ]);
                return ['owner_id' => (int)$current['owner_id'], 'updated' => true, 'transferred' => false];
            }
            $reason = trim((string)($data['transfer_reason'] ?? ''));
            if ($reason === '') throw new ValidateException('转移商户归属必须填写原因');
            $remark = $remark ?: $reason;
            Db::name(self::TABLE)->where('owner_id', (int)$current['owner_id'])->update([
                'status' => 0, 'effective_to' => date('Y-m-d'), 'update_time' => $now,
            ]);
            $source = 'transfer';
        }

        $id = (int)Db::name(self::TABLE)->insertGetId([
            'mer_id' => $merId,
            'owner_type' => $ownerType,
            'owner_uid' => $ownerUid,
            'acquired_by_promoter_uid' => $promoterUid,
            'source' => $source,
            'status' => 1,
            'effective_from' => !empty($data['effective_from']) ? (string)$data['effective_from'] : date('Y-m-d'),
            'effective_to' => null,
            'remark' => $remark,
            'create_time' => $now,
            'update_time' => $now,
            'is_del' => 0,
        ]);
        return [
            'owner_id' => $id,
            'transferred' => $current ? true : false,
            'previous_owner_id' => $current ? (int)$current['owner_id'] : 0,
        ];
    }

    public function remove(int $id): bool
    {
        Db::name(self::TABLE)->where('owner_id', $id)->update([
            'status' => 0, 'effective_to' => date('Y-m-d'), 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return true;
    }

    private function assertOwnerRole(string $ownerType, int $ownerUid): void
    {
        if ($ownerType === 'province' || $ownerType === 'city') {
            $exists = Db::name('meishida_region_partner')->where('uid', $ownerUid)
                ->where('level', $ownerType)->where('status', 1)->where('is_del', 0)->count();
            if (!$exists) throw new ValidateException('该用户不是有效的' . self::OWNER_TYPES[$ownerType]);
            return;
        }
        if ($ownerType === 'service_provider') {
            $exists = Db::name('meishida_role_binding')->where('uid', $ownerUid)
                ->where('role_key', 'service_provider')->where('status', 1)->where('is_del', 0)->count();
            if (!$exists) throw new ValidateException('该用户不是有效的服务商');
        }
    }
}
