<?php
// +----------------------------------------------------------------------
// | 每食达 P1-1：商户业务员内部分润
// | 2026-12-12 商户销售员提成口径（设计 v2.0 §2.2/§2.4，已拍板）：
// |   ratio 语义 = 「按订单毛利的提成率%」（原「占商户所得%」废弃）；
// |   纯提成、无底薪无阶梯；提成从商户留存出，不进入平台角色分润池；
// |   保存校验：0 ≤ ratio ≤ min(平台单角色硬上限, 本店留存率 × 平台提成合计上限比例)，
// |             且 Σ(本店生效销售员 ratio) ≤ 留存率 × 平台上限比例；
// |   兼身份（2026-12-12 B 方案）：允许同一 uid 同时是商户销售员与平台角色，不再因平台身份
// |             拒绝设置提成率；单笔订单禁双拿由 IdentityConflictGuard 在收益入账前统一判定；
// |   身份判定：本店 role=2 员工 + status=1 的提成率配置（不新增 is_salesman 列）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MerchantStaffProfitRepository
{
    const TABLE = 'meishida_merchant_staff_profit';
    const STAFF = 'meishida_merchant_staff';

    public function lst(int $merId): array
    {
        $rows = Db::name(self::STAFF)->alias('s')
            ->leftJoin('user u', 'u.uid = s.uid')
            ->leftJoin(self::TABLE . ' p', 'p.staff_uid = s.uid AND p.mer_id = s.mer_id')
            ->where('s.mer_id', $merId)->where('s.is_del', 0)
            ->field('s.uid,s.role,s.group_type,u.nickname,u.phone,p.ratio,p.payout_mode,p.status,p.remark')
            ->order('s.role asc,s.id asc')->select()->toArray();
        $commission = app()->make(StaffCommissionRepository::class);
        $limit = $commission->rateLimit($merId);
        foreach ($rows as &$row) {
            $row['ratio'] = round((float)($row['ratio'] ?? 0), 2);
            $row['payout_mode'] = (int)($row['payout_mode'] ?? 1);
            $row['payout_mode_text'] = $row['payout_mode'] === 2 ? '平台代发' : '商户自付';
            $row['status'] = (int)($row['status'] ?? 1);
            $row['is_salesman'] = (int)$row['role'] === 2
                && $row['status'] === 1 && $row['ratio'] > 0;
            $row['dual_identity'] = $commission->platformRoleLabels((int)$row['uid']);
            $row['rate_base_text'] = '按订单毛利';
        }
        unset($row);
        return ['list' => $rows, 'limit' => $limit];
    }

    public function save(int $merId, int $staffUid, float $ratio, string $remark = '', int $payoutMode = 1): array
    {
        if ($staffUid <= 0) throw new ValidateException('请选择业务员');
        if (!in_array($payoutMode, [1, 2], true)) throw new ValidateException('发放方式不合法');
        $staff = Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $staffUid)
            ->where('is_del', 0)->find();
        if (!$staff) throw new ValidateException('该员工不属于当前品牌');
        if ((int)$staff['role'] !== 2) {
            throw new ValidateException('品牌管理员不参与销售员提成（仅 role=2 员工可设提成率）');
        }
        // 同一 uid 只能有一个拉新身份：已是其他商户管理员/员工时不得再成为本店销售员
        $other = Db::name(self::STAFF)->where('uid', $staffUid)->where('is_del', 0)
            ->where('mer_id', '<>', $merId)->find();
        if ($other) {
            throw new ValidateException('该用户已是其他品牌的员工/管理员，同一 uid 只能有一个品牌身份');
        }
        $ratio = round($ratio, 2);
        if ($ratio < 0 || $ratio > 100) throw new ValidateException('提成率必须在 0–100% 之间');

        // 兼身份允许（B 方案 2026-12-12）：不再因平台身份拒绝设置提成率；
        // 单笔订单禁双拿在提成生成/生效前由 IdentityConflictGuard 判定（提成默认优先）。
        $commission = app()->make(StaffCommissionRepository::class);
        $limit = $commission->rateLimit($merId);
        if ($ratio > $limit['max_rate'] + 0.0001) {
            throw new ValidateException('超出本品牌可设上限：本品牌留存 ' . $limit['retention_rate']
                . '%，提成合计上限 ' . $limit['cap_rate'] . '%（平台上限比例 '
                . round($limit['max_ratio_of_retention'] * 100, 2) . '%），单销售员最多 '
                . $limit['max_rate'] . '%');
        }
        $used = (float)Db::name(self::TABLE)->where('mer_id', $merId)->where('status', 1)
            ->where('staff_uid', '<>', $staffUid)->sum('ratio');
        $used = round($used, 2);
        if (round($used + $ratio, 2) > $limit['cap_rate'] + 0.0001) {
            throw new ValidateException('销售员提成合计上限 ' . $limit['cap_rate']
                . '%（本品牌留存 ' . $limit['retention_rate'] . '% × 平台上限比例 '
                . round($limit['max_ratio_of_retention'] * 100, 2) . '%），已分配 ' . $used
                . '%，本次最多 ' . max(0, round($limit['cap_rate'] - $used, 2)) . '%');
        }
        $now = date('Y-m-d H:i:s');
        $row = Db::name(self::TABLE)->where('mer_id', $merId)->where('staff_uid', $staffUid)->find();
        if ($row) {
            Db::name(self::TABLE)->where('id', (int)$row['id'])->update([
                'ratio' => $ratio, 'payout_mode' => $payoutMode, 'status' => 1,
                'remark' => mb_substr($remark, 0, 255), 'update_time' => $now,
            ]);
            return ['id' => (int)$row['id'], 'updated' => true,
                'ratio' => $ratio, 'cap_rate' => $limit['cap_rate'], 'remaining' => round($limit['cap_rate'] - $used - $ratio, 2)];
        }
        $id = (int)Db::name(self::TABLE)->insertGetId([
            'mer_id' => $merId, 'staff_uid' => $staffUid, 'ratio' => $ratio,
            'payout_mode' => $payoutMode, 'status' => 1, 'remark' => mb_substr($remark, 0, 255),
            'create_time' => $now, 'update_time' => $now,
        ]);
        return ['id' => $id, 'created' => true,
            'ratio' => $ratio, 'cap_rate' => $limit['cap_rate'], 'remaining' => round($limit['cap_rate'] - $used - $ratio, 2)];
    }

    public function remove(int $merId, int $staffUid): bool
    {
        Db::name(self::TABLE)->where('mer_id', $merId)->where('staff_uid', $staffUid)
            ->update(['status' => 0, 'update_time' => date('Y-m-d H:i:s')]);
        return true;
    }

    public function my(int $merId, int $uid): array
    {
        $row = Db::name(self::TABLE)->where('mer_id', $merId)->where('staff_uid', $uid)->find() ?: [];
        $commission = app()->make(StaffCommissionRepository::class);
        return [
            'ratio' => round((float)($row['ratio'] ?? 0), 2),
            'status' => (int)($row['status'] ?? 0),
            'rate_base' => 'order_profit',
            'rate_base_text' => '按订单毛利',
            'is_salesman' => $commission->isSalesman($merId, $uid),
            'limit' => $commission->rateLimit($merId),
        ];
    }

    /** 提成率上限（设置页提示用） */
    public function limits(int $merId): array
    {
        return app()->make(StaffCommissionRepository::class)->rateLimit($merId);
    }
}
