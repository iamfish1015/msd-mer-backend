<?php
// +----------------------------------------------------------------------
// | 每食达二开：VIP 一期 · 线下保证金派生（D-473）
// | 口径（D-473）：cert_level>=2 且 deposit_status=1(已缴) 且
// |   deposit_amount>=5000 -> vip_flag=1，vip_source=1（自动派生）；
// |   不满足则自动派生行降为 vip_flag=0。
// | vip_source=2（运营手工覆盖，D-392/431 演示态）不受自动派生影响。
// | 红线（D-042）：vip_flag 只是客户等级身份展示，不参与任何价格；
// |   保证金真源在本旁路表，不写 eb_merchant.margin / is_margin。
// | 每次 vip_flag 变化写 eb_meishida_vip_audit（幂等：无变化不写）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MerchantVipRepository
{
    const EXT = 'meishida_merchant_ext';
    const AUDIT = 'meishida_vip_audit';

    /** 自动派生门槛（元），D-473 一期口径 */
    const DEPOSIT_THRESHOLD = 5000.00;
    /** 自动派生最低认证等级（L2 食品资质） */
    const CERT_MIN = 2;

    /** 保证金登记（线下）：status 0未登记 1已缴 2已退 */
    public function recordDeposit(int $merId, int $status, float $amount, string $operator = 'cli'): array
    {
        if ($merId <= 0) throw new ValidateException('商家ID错误');
        if (!in_array($status, [0, 1, 2], true)) throw new ValidateException('保证金状态只能是 0未登记 / 1已缴 / 2已退');
        if ($amount < 0) throw new ValidateException('保证金金额不能为负');
        $this->ensureExt($merId);
        Db::name(self::EXT)->where('mer_id', $merId)->update([
            'deposit_status' => $status,
            'deposit_amount' => round($amount, 2),
            'update_time' => time(),
        ]);
        return [
            'mer_id' => $merId,
            'deposit_status' => $status,
            'deposit_amount' => round($amount, 2),
            'operator' => $operator,
        ];
    }

    /** 单店派生：按保证金 + 认证等级重算 vip_flag；手工覆盖行跳过 */
    public function derive(int $merId, string $operator = 'cli', string $remark = ''): array
    {
        $ext = Db::name(self::EXT)->where('mer_id', $merId)->find();
        if (!$ext) return ['mer_id' => $merId, 'changed' => false, 'reason' => 'no_ext'];

        $source = (int)($ext['vip_source'] ?? 0);
        if ($source === 2) return ['mer_id' => $merId, 'changed' => false, 'reason' => 'manual'];

        $before = (int)($ext['vip_flag'] ?? 0);
        $certLevel = (int)($ext['cert_level'] ?? 0);
        $depositStatus = (int)($ext['deposit_status'] ?? 0);
        $depositAmount = (float)($ext['deposit_amount'] ?? 0);
        $hit = $certLevel >= self::CERT_MIN
            && $depositStatus === 1
            && $depositAmount >= self::DEPOSIT_THRESHOLD;
        $after = $hit ? 1 : 0;

        if ($before === $after) {
            return ['mer_id' => $merId, 'changed' => false, 'reason' => 'unchanged', 'vip_flag' => $before];
        }

        $data = ['vip_flag' => $after, 'vip_source' => $after === 1 ? 1 : 0, 'update_time' => time()];
        if ($after === 1) {
            // 首次生效才写 vip_since，重复升级保留原时间；一期永久有效
            $data['vip_since'] = (int)($ext['vip_since'] ?? 0) > 0 ? (int)$ext['vip_since'] : time();
            $data['vip_expire_at'] = 0;
        } else {
            $data['vip_since'] = 0;
            $data['vip_expire_at'] = 0;
        }
        Db::name(self::EXT)->where('mer_id', $merId)->update($data);

        Db::name(self::AUDIT)->insert([
            'mer_id' => $merId,
            'from_vip' => $before,
            'to_vip' => $after,
            'vip_source' => $data['vip_source'],
            'deposit_status' => $depositStatus,
            'deposit_amount' => $depositAmount,
            'operator' => mb_substr($operator !== '' ? $operator : 'cli', 0, 32),
            'remark' => mb_substr($remark, 0, 200),
            'create_time' => time(),
        ]);

        return ['mer_id' => $merId, 'changed' => true, 'from' => $before, 'to' => $after, 'vip_source' => $data['vip_source']];
    }

    /** 全量派生：仅处理非手工行（vip_source IN (0,1)） */
    public function syncAll(string $operator = 'cli'): array
    {
        $ids = Db::name(self::EXT)->whereIn('vip_source', [0, 1])->order('mer_id ASC')->column('mer_id');
        $changed = [];
        foreach ($ids as $merId) {
            $res = $this->derive((int)$merId, $operator, '全量同步');
            if (!empty($res['changed'])) $changed[] = $res;
        }
        return ['total' => count($ids), 'changed' => count($changed), 'items' => $changed];
    }

    /** 保证金 + 派生一步完成（命令 --deposit-status 时使用） */
    public function applyDeposit(int $merId, int $status, float $amount, string $operator = 'cli', string $remark = ''): array
    {
        $deposit = $this->recordDeposit($merId, $status, $amount, $operator);
        $derive = $this->derive($merId, $operator, $remark);
        return ['deposit' => $deposit, 'derive' => $derive];
    }

    /** ext 行缺失时补建默认行（与 D-392 种子口径一致，不伪造资金） */
    private function ensureExt(int $merId): void
    {
        if (Db::name(self::EXT)->where('mer_id', $merId)->count()) return;
        Db::name(self::EXT)->insert([
            'mer_id' => $merId,
            'subject_type' => 2,
            'cert_level' => 0,
            'cert_verified_at' => 0,
            'site_verified' => 0,
            'cold_storage_capacity' => '',
            'cold_truck_num' => 0,
            'vip_flag' => 0,
            'vip_since' => 0,
            'vip_source' => 0,
            'vip_expire_at' => 0,
            'deposit_status' => 0,
            'deposit_amount' => 0.00,
            'selling_point_limit' => 4,
            'remark' => '',
            'update_time' => time(),
        ]);
    }
}
