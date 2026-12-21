<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员独立提成钱包（与平台角色 profit / 推广 reward 分离）
// | 口径（《商户销售员体系-现状与设计》v2.0 §2.6 / §3.2 ②）：
// |   1) 一销售员×一商户一个钱包（UNIQUE uid+mer_id）；T+N 生效时入 available_amount。
// |   2) 提现沿用现有「申请即占用（软冻结）」：不搬动资金行，
// |      可提现 = available_amount − 未结提现单(source=staff, status 0/1/2)金额。
// |   3) 已生效后发生退款：available_amount 允许转负（= 待扣回，后续提成抵扣）。
// |   4) frozen_amount 仅保留展示/对账含义，本期不单独维护（与现有 reward/profit 口径一致）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class StaffWalletRepository
{
    const TABLE = 'meishida_staff_wallet';
    const WITHDRAW = 'meishida_withdraw';

    const WALLET_TYPE = 'merchant_staff';
    const WITHDRAW_SOURCE = 'staff';

    /** 取钱包（不存在则创建）；$lock=true 时 SELECT ... FOR UPDATE（必须在事务内调用） */
    public function wallet(int $uid, int $merId, bool $lock = false, bool $create = true): array
    {
        if ($uid <= 0 || $merId <= 0) return [];
        $query = Db::name(self::TABLE)->where('uid', $uid)->where('mer_id', $merId);
        if ($lock) $query->lock(true);
        $row = $query->find();
        if ($row) return $row;
        if (!$create) return [];
        $now = date('Y-m-d H:i:s');
        try {
            Db::name(self::TABLE)->insert([
                'uid' => $uid, 'mer_id' => $merId,
                'available_amount' => 0.00, 'frozen_amount' => 0.00,
                'withdrawn_amount' => 0.00, 'total_income' => 0.00, 'total_reversed' => 0.00,
                'status' => 1, 'create_time' => $now, 'update_time' => $now,
            ]);
        } catch (\Throwable $e) {
            // 并发创建：唯一键冲突后回读
        }
        $query = Db::name(self::TABLE)->where('uid', $uid)->where('mer_id', $merId);
        if ($lock) $query->lock(true);
        return $query->find() ?: [];
    }

    /** 销售员当前钱包归属商户（0=无钱包；离职后仍可提取历史余额时使用） */
    public function merIdOf(int $uid): int
    {
        if ($uid <= 0) return 0;
        $value = Db::name(self::TABLE)->where('uid', $uid)->order('id asc')->value('mer_id');
        return (int)$value;
    }

    /**
     * 提成入账（T+N 生效调用；调用方负责事务与幂等状态位）
     * @return array{wallet_id:int,available_amount:float,total_income:float}
     */
    public function credit(int $uid, int $merId, float $amount): array
    {
        $amount = round($amount, 2);
        $now = date('Y-m-d H:i:s');
        $wallet = $this->wallet($uid, $merId, true, true);
        if (!$wallet) throw new \RuntimeException('销售员钱包创建失败');
        if ($amount > 0) {
            Db::name(self::TABLE)->where('id', (int)$wallet['id'])
                ->inc('available_amount', $amount)
                ->inc('total_income', $amount)
                ->update(['last_income_time' => $now, 'update_time' => $now]);
        }
        return [
            'wallet_id' => (int)$wallet['id'],
            'available_amount' => round((float)$wallet['available_amount'] + max(0, $amount), 2),
            'total_income' => round((float)$wallet['total_income'] + max(0, $amount), 2),
        ];
    }

    /**
     * 退款冲正扣回（允许转负：已提现部分形成待扣回）
     * @return array{wallet_id:int,available_amount:float,total_reversed:float}
     */
    public function debit(int $uid, int $merId, float $amount): array
    {
        $amount = round($amount, 2);
        $now = date('Y-m-d H:i:s');
        $wallet = $this->wallet($uid, $merId, true, true);
        if (!$wallet) throw new \RuntimeException('销售员钱包创建失败');
        if ($amount > 0) {
            Db::name(self::TABLE)->where('id', (int)$wallet['id'])
                ->dec('available_amount', $amount)
                ->inc('total_reversed', $amount)
                ->update(['update_time' => $now]);
        }
        return [
            'wallet_id' => (int)$wallet['id'],
            'available_amount' => round((float)$wallet['available_amount'] - max(0, $amount), 2),
            'total_reversed' => round((float)$wallet['total_reversed'] + max(0, $amount), 2),
        ];
    }

    /** 标记已提现（打款成功时调用；不搬资金行，仅统计口径） */
    public function markWithdrawn(int $uid, int $merId, float $amount): void
    {
        if ($uid <= 0 || $merId <= 0 || $amount <= 0) return;
        $wallet = $this->wallet($uid, $merId, false, false);
        if (!$wallet) return;
        Db::name(self::TABLE)->where('id', (int)$wallet['id'])
            ->inc('withdrawn_amount', round($amount, 2))
            ->update(['update_time' => date('Y-m-d H:i:s')]);
    }

    /**
     * 钱包汇总（跨商户求和：本体系一个 uid 只属于一个商户，兼容历史多行）
     * 可提现 = 可用余额 − 未结提现单（source=staff 或 wallet_type=merchant_staff，status 0/1/2）
     */
    public function balance(int $uid): array
    {
        $rows = Db::name(self::TABLE)->where('uid', $uid)->select()->toArray();
        $available = 0.0;
        $totalIncome = 0.0;
        $totalReversed = 0.0;
        $withdrawn = 0.0;
        $merIds = [];
        foreach ($rows as $row) {
            $available += (float)$row['available_amount'];
            $totalIncome += (float)$row['total_income'];
            $totalReversed += (float)$row['total_reversed'];
            $withdrawn += (float)$row['withdrawn_amount'];
            $merIds[] = (int)$row['mer_id'];
        }
        $used = (float)Db::name(self::WITHDRAW)->where('uid', $uid)
            ->where('source', self::WITHDRAW_SOURCE)
            ->whereIn('status', [0, 1, 2])->sum('amount');
        $available = round($available, 2);
        $used = round($used, 2);
        return [
            'available' => $available,
            'withdrawable' => round(max(0, $available - $used), 2),
            'used' => $used,
            'total_income' => round($totalIncome, 2),
            'total_reversed' => round($totalReversed, 2),
            'withdrawn' => round($withdrawn, 2),
            'mer_ids' => array_values(array_unique($merIds)),
            'wallet_count' => count($rows),
        ];
    }

    /** 销售员钱包概览（C 端看板用） */
    public function overview(int $uid): array
    {
        $balance = $this->balance($uid);
        $balance['pending_amount'] = round((float)Db::name('meishida_staff_commission')
            ->where('staff_uid', $uid)->where('status', 0)->where('audit_status', '<>', 1)->sum('amount'), 2);
        $balance['available_commission'] = round((float)Db::name('meishida_staff_commission')
            ->where('staff_uid', $uid)->where('status', 1)->sum('amount'), 2);
        $balance['withdrawn_commission'] = round((float)Db::name('meishida_staff_commission')
            ->where('staff_uid', $uid)->where('status', 2)->sum('amount'), 2);
        return $balance;
    }
}
