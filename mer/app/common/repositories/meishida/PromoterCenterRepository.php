<?php
// +----------------------------------------------------------------------
// | 每食达 P1-4：推广员中心 / 分销员工作台
// | 推广员拉新商户、升级分销员；分销员绑定商户、按利润分润
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class PromoterCenterRepository
{
    const PROMOTER = 'meishida_promoter';
    const OWNER = 'meishida_merchant_owner';
    const BINDING = 'meishida_role_binding';
    const DM = 'meishida_distributor_merchant';
    const INCOME = 'meishida_role_income';
    const INCOME_LOG = 'meishida_role_income_log';

    /** 推广员概览：资格/上级/拉新商户/升级状态/分销收益 */
    public function promoterOverview(int $uid): array
    {
        $promoter = Db::name(self::PROMOTER)->where('uid', $uid)->find() ?: [];
        $isPromoter = $promoter && (int)($promoter['status'] ?? 0) === 1;
        $acquired = $isPromoter ? Db::name(self::OWNER)->where('acquired_by_promoter_uid', $uid)
            ->where('status', 1)->where('is_del', 0)->count() : 0;
        $boundMerchants = $isPromoter ? Db::name(self::DM)->where('distributor_uid', $uid)
            ->where('status', 1)->where('is_del', 0)->count() : 0;
        $upgraded = (int)($promoter['upgraded_distributor_uid'] ?? 0) > 0;
        return [
            'is_promoter' => $isPromoter,
            // A3/P1-4：区分「未开通 / 已停用」，C 端据此展示暂停态而不是招商引导
            'is_disabled' => ($promoter && (int)($promoter['status'] ?? 1) !== 1) ? 1 : 0,
            'role' => (int)($promoter['role'] ?? 0),
            'level' => (int)($promoter['level'] ?? 0),
            'parent_uid' => (int)($promoter['parent_uid'] ?? 0),
            'upgraded' => $upgraded,
            'upgrade_time' => (string)($promoter['upgrade_time'] ?? ''),
            'acquired_merchant_count' => (int)$acquired,
            'bound_merchant_count' => (int)$boundMerchants,
            'income_total' => round((float)Db::name(self::INCOME)->where('uid', $uid)
                ->where('role_key', 'salesman')->sum('income_amount'), 2),
            'income_month' => round((float)Db::name(self::INCOME_LOG)->where('uid', $uid)
                ->where('role_key', 'salesman')->where('status', 1)
                ->where('create_time', '>=', date('Y-m-01 00:00:00'))->sum('amount'), 2),
        ];
    }

    /** 推广员拉新商户 */
    public function promoterMerchants(int $uid, int $page, int $limit): array
    {
        if ($uid <= 0) return ['count' => 0, 'list' => []];
        $query = Db::name(self::OWNER)->alias('o')
            ->leftJoin('merchant m', 'm.mer_id = o.mer_id')
            ->where('o.acquired_by_promoter_uid', $uid)->where('o.status', 1)->where('o.is_del', 0);
        $count = (int)(clone $query)->count();
        $rows = $query->field('o.mer_id,o.source,o.create_time,m.mer_name,m.mer_city,m.sales')
            ->order('o.owner_id desc')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $rows];
    }

    /** 推广员升级分销员（复用 P0-4，自动绑定拉新商户） */
    public function upgrade(int $uid): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        return app()->make(PromoterUpgradeRepository::class)->upgrade($uid, $uid);
    }

    /** 分销员概览：绑定商户/待确认/累计与本月分润/最近流水 */
    public function distributorOverview(int $uid): array
    {
        $isDistributor = $uid > 0 && Db::name(self::BINDING)->where('uid', $uid)
            ->where('role_key', 'salesman')->where('status', 1)->where('is_del', 0)->count() > 0;
        $base = Db::name(self::DM)->where('distributor_uid', $uid)->where('is_del', 0);
        $bound = (int)(clone $base)->where('status', 1)->count();
        $pending = (int)(clone $base)->where('status', 1)->where('merchant_confirm', 0)->count();
        $recent = Db::name(self::INCOME_LOG)->where('uid', $uid)->where('role_key', 'salesman')
            ->where('status', 1)->order('id desc')->limit(5)->select()->toArray();
        foreach ($recent as &$item) $item['amount'] = round((float)$item['amount'], 2);
        unset($item);
        return [
            'is_distributor' => $isDistributor,
            'bound_merchant_count' => $bound,
            'pending_confirm_count' => $pending,
            'income_total' => round((float)Db::name(self::INCOME)->where('uid', $uid)
                ->where('role_key', 'salesman')->sum('income_amount'), 2),
            'income_month' => round((float)Db::name(self::INCOME_LOG)->where('uid', $uid)
                ->where('role_key', 'salesman')->where('status', 1)
                ->where('create_time', '>=', date('Y-m-01 00:00:00'))->sum('amount'), 2),
            'recent_logs' => $recent,
        ];
    }

    /** 分销员绑定商户 */
    public function distributorMerchants(int $uid): array
    {
        if ($uid <= 0) return ['list' => []];
        $rows = Db::name(self::DM)->alias('d')
            ->leftJoin('merchant m', 'm.mer_id = d.mer_id')
            ->where('d.distributor_uid', $uid)->where('d.is_del', 0)
            ->field('d.bind_id,d.mer_id,d.status,d.merchant_confirm,d.source,d.create_time,m.mer_name,m.mer_city')
            ->order('d.bind_id desc')->limit(100)->select()->toArray();
        return ['list' => $rows];
    }
}
