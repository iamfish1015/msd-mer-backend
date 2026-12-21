<?php
// +----------------------------------------------------------------------
// | 每食达二开：采购会员方案（方案 B · 运营可配可查）
// | 表：eb_meishida_member_plan
// | 口径：
// |   1) 方案支持 增删改 / 上下架 / 价格 / 时长 / 权益勾选；
// |   2) 0 元方案开通即生效；非 0 元方案后台可配，但当前未接支付，小程序端不展示（status 由运营控制）；
// |   3) 权益 benefits_json 结构化 [{code,name,desc,value,status}]，status=0 不下发。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MemberPlanRepository
{
    const TABLE = 'meishida_member_plan';

    /** 方案类型 */
    const TYPE_BUYER = 'buyer';
    const TYPE_MERCHANT = 'merchant';

    public function benefitCatalog(?string $group = null): array
    {
        return MeishidaMemberRepository::benefitCatalog($group);
    }

    /**
     * C 端方案列表（仅启用；items 已含结构化权益）
     */
    public function appPlans(string $type = self::TYPE_BUYER): array
    {
        $rows = Db::name(self::TABLE)->where('type', $type)->where('status', 1)
            ->order('sort desc,plan_id asc')->select()->toArray();
        $out = [];
        foreach ($rows as $row) $out[] = $this->formatPlan($row);
        return $out;
    }

    /** 取启用中的 0 元方案（当前仅支持 0 元开通） */
    public function freePlan(string $type = self::TYPE_BUYER): ?array
    {
        $rows = $this->appPlans($type);
        foreach ($rows as $plan) {
            if ((float)$plan['price'] <= 0) return $plan;
        }
        return null;
    }

    public function planById(int $planId): ?array
    {
        $row = Db::name(self::TABLE)->where('plan_id', $planId)->find();
        return $row ? $this->formatPlan($row) : null;
    }

    /** 后台列表（含停用、筛选、分页） */
    public function adminList(array $where, int $page = 0, int $limit = 0): array
    {
        $query = Db::name(self::TABLE);
        if (!empty($where['type'])) $query->where('type', (string)$where['type']);
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $query->where('status', (int)$where['status']);
        }
        if (!empty($where['keyword'])) {
            $keyword = addslashes((string)$where['keyword']);
            $query->whereLike('name|plan_code|remark', "%{$keyword}%");
        }
        $count = (clone $query)->count();
        if ($page > 0 && $limit > 0) $query->page($page, $limit);
        $rows = $query->order('type asc,sort desc,plan_id asc')->select()->toArray();
        $list = [];
        foreach ($rows as $row) $list[] = $this->formatPlan($row);
        return ['count' => $count, 'list' => $list];
    }

    public function save(array $data): array
    {
        $planId = (int)($data['plan_id'] ?? 0);
        $type = (string)($data['type'] ?? self::TYPE_BUYER);
        if (!in_array($type, [self::TYPE_BUYER, self::TYPE_MERCHANT], true)) {
            throw new ValidateException('方案类型只支持 buyer/merchant');
        }
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') throw new ValidateException('请填写方案名称');
        $price = round((float)($data['price'] ?? 0), 2);
        if ($price < 0) throw new ValidateException('价格不能为负');
        $duration = (int)($data['duration_days'] ?? 30);
        if ($duration < 1 || $duration > 3650) throw new ValidateException('时长需在 1–3650 天之间');
        $benefits = app()->make(MemberLevelRepository::class)->normalizeBenefits($data['benefits'] ?? []);
        $now = date('Y-m-d H:i:s');
        $row = [
            'type' => $type,
            'plan_code' => trim((string)($data['plan_code'] ?? '')),
            'name' => $name,
            'price' => number_format($price, 2, '.', ''),
            'duration_days' => $duration,
            'benefits_json' => json_encode($benefits, JSON_UNESCAPED_UNICODE),
            'rights_json' => json_encode($this->legacyRights($benefits), JSON_UNESCAPED_UNICODE),
            'status' => (int)($data['status'] ?? 1) === 0 ? 0 : 1,
            'sort' => (int)($data['sort'] ?? 0),
            'remark' => trim((string)($data['remark'] ?? '')),
            'update_time' => $now,
        ];
        if ($row['plan_code'] === '') {
            $row['plan_code'] = $type . '_' . ($planId > 0 ? (string)$planId : substr((string)time(), -6));
        }
        $dupe = Db::name(self::TABLE)->where('plan_code', $row['plan_code'])
            ->when($planId > 0, fn($q) => $q->where('plan_id', '<>', $planId))->find();
        if ($dupe) throw new ValidateException('方案编码已存在：' . $row['plan_code']);

        if ($planId > 0) {
            $exists = Db::name(self::TABLE)->where('plan_id', $planId)->find();
            if (!$exists) throw new ValidateException('方案不存在');
            Db::name(self::TABLE)->where('plan_id', $planId)->update($row);
            $row['plan_id'] = $planId;
            $row['create_time'] = $exists['create_time'] ?? $now;
            return $this->formatPlan($row);
        }
        $row['create_time'] = $now;
        $planId = (int)Db::name(self::TABLE)->insertGetId($row);
        $row['plan_id'] = $planId;
        return $this->formatPlan($row);
    }

    public function toggle(int $planId, int $status): array
    {
        $row = Db::name(self::TABLE)->where('plan_id', $planId)->find();
        if (!$row) throw new ValidateException('方案不存在');
        Db::name(self::TABLE)->where('plan_id', $planId)->update([
            'status' => $status === 1 ? 1 : 0,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['plan_id' => $planId, 'status' => $status === 1 ? 1 : 0];
    }

    public function delete(int $planId): array
    {
        $row = Db::name(self::TABLE)->where('plan_id', $planId)->find();
        if (!$row) throw new ValidateException('方案不存在');
        $orderCount = (int)Db::name('meishida_member_order')->where('plan_id', $planId)->count();
        if ($orderCount > 0) throw new ValidateException('该方案已有 ' . $orderCount . ' 笔会员订单，不能删除，请改用「下架」');
        Db::name(self::TABLE)->where('plan_id', $planId)->delete();
        return ['plan_id' => $planId, 'deleted' => 1];
    }

    /** 权益值（按 code 取，多个同 code 取第一条启用项） */
    public function benefitValue(array $benefits, string $code, float $default = 0): float
    {
        foreach ($benefits as $item) {
            if (($item['code'] ?? '') === $code && (int)($item['status'] ?? 1) === 1) {
                return (float)($item['value'] ?? $default);
            }
        }
        return $default;
    }

    /** 兼容旧字段 rights_json（拿样额度 / 月券 / 服务标识） */
    public function legacyRights(array $benefits): array
    {
        $rights = [];
        foreach ($benefits as $item) {
            if ((int)($item['status'] ?? 1) !== 1) continue;
            $code = (string)($item['code'] ?? '');
            $value = (float)($item['value'] ?? 0);
            if ($code === 'sample_quota') $rights['sample_quota'] = (int)$value;
            if ($code === 'monthly_coupon') $rights['monthly_coupon'] = $value;
            if ($code === 'member_badge') $rights['service_badge'] = 1;
            if ($code === 'sort_boost') $rights['sort_boost'] = 1;
            if ($code === 'list_badge') $rights['list_badge'] = 1;
            if ($code === 'dashboard') $rights['dashboard'] = 1;
        }
        return $rights;
    }

    private function formatPlan(array $row): array
    {
        $benefits = app()->make(MemberLevelRepository::class)->normalizeBenefits($row['benefits_json'] ?? '');
        // 老方案没有 benefits_json：按 rights_json 生成兜底权益
        if (!$benefits) {
            $rights = json_decode((string)($row['rights_json'] ?? ''), true);
            if (is_array($rights)) {
                $derived = [];
                if (isset($rights['sample_quota'])) $derived[] = ['code' => 'sample_quota', 'value' => (float)$rights['sample_quota'], 'status' => 1];
                if (isset($rights['monthly_coupon'])) $derived[] = ['code' => 'monthly_coupon', 'value' => (float)$rights['monthly_coupon'], 'status' => 1];
                if (!empty($rights['service_badge'])) $derived[] = ['code' => 'member_badge', 'value' => 1, 'status' => 1];
                if (!empty($rights['sort_boost'])) $derived[] = ['code' => 'sort_boost', 'value' => 1, 'status' => 1];
                if (!empty($rights['list_badge'])) $derived[] = ['code' => 'list_badge', 'value' => 1, 'status' => 0];
                if (!empty($rights['dashboard'])) $derived[] = ['code' => 'dashboard', 'value' => 1, 'status' => 1];
                $benefits = app()->make(MemberLevelRepository::class)->normalizeBenefits($derived);
            }
        }
        $price = number_format((float)($row['price'] ?? 0), 2, '.', '');
        return [
            'plan_id' => (int)($row['plan_id'] ?? 0),
            'plan_code' => (string)($row['plan_code'] ?? ''),
            'type' => (string)($row['type'] ?? self::TYPE_BUYER),
            'type_text' => ((string)($row['type'] ?? '') === self::TYPE_MERCHANT) ? '商家会员' : '采购会员',
            'name' => (string)($row['name'] ?? ''),
            'price' => $price,
            'price_text' => ((float)$price <= 0) ? '0 元开通' : ('¥' . $price),
            'duration_days' => (int)($row['duration_days'] ?? 30),
            'benefits' => $benefits,
            'rights' => json_decode((string)($row['rights_json'] ?? '{}'), true) ?: [],
            'status' => (int)($row['status'] ?? 1),
            'sort' => (int)($row['sort'] ?? 0),
            'remark' => (string)($row['remark'] ?? ''),
            'create_time' => $row['create_time'] ?? '',
            'update_time' => $row['update_time'] ?? '',
        ];
    }
}
