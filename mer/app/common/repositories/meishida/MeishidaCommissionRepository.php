<?php
// +----------------------------------------------------------------------
// | 每食达二开：A1 SKU 佣金池 + A2 角色份额（D-624）
// | 口径（D-620/D-623）：
// |   比例池 ≤10%、固定池 ≤¥2/件、平台硬顶 30%；
// |   角色份额之和 ≤100%，业务员占池 40%–60%（默认 50%）；
// |   商户只能配置本店商品；平台可跨商户并审批留痕。
// | 说明：旁路表，不改订单核心；订单佣金快照见 A3。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MeishidaCommissionRepository
{
    const POOL = 'meishida_commission_pool';
    const SHARE = 'meishida_commission_share';

    const TYPE_RATIO = 1;
    const TYPE_FIXED = 2;
    const TYPE_TIER = 3;

    const MAX_RATE = 0.10;          // 比例池上限 10%
    const HARD_MAX_RATE = 0.30;     // 平台硬顶 30%
    const MAX_FIXED = 2.00;         // 固定池上限 ¥2/件
    const MIN_SALES_SHARE = 0.40;   // 业务员占池下限
    const MAX_SALES_SHARE = 0.60;   // 业务员占池上限

    const ROLES = ['salesperson', 'platform_distributor', 'promoter'];

    /** 池列表（平台/商户共用，商户由调用方强制传 mer_id） */
    public function poolList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::POOL);
        if (!empty($where['mer_id'])) $query->where('mer_id', (int)$where['mer_id']);
        if (!empty($where['product_id'])) $query->where('product_id', (int)$where['product_id']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('status', (int)$where['status']);
        if (!empty($where['sku_unique'])) $query->where('sku_unique', (string)$where['sku_unique']);
        if (!empty($where['keyword'])) {
            $pids = Db::name('store_product')->whereLike('store_name', '%' . (string)$where['keyword'] . '%')
                ->column('product_id');
            if (!$pids) return ['count' => 0, 'list' => []];
            $query->whereIn('product_id', $pids);
        }
        $count = (int)$query->count();
        $list = $query->order('pool_id DESC')->page($page, $limit)->select()->toArray();
        if ($list) {
            $pids = array_column($list, 'product_id');
            $mids = array_column($list, 'mer_id');
            $productMap = Db::name('store_product')->whereIn('product_id', $pids)
                ->column('store_name', 'product_id');
            $merchantMap = Db::name('merchant')->whereIn('mer_id', $mids)
                ->column('mer_name', 'mer_id');
            foreach ($list as &$row) {
                $row['product_name'] = $productMap[$row['product_id']] ?? '';
                $row['mer_name'] = $merchantMap[$row['mer_id']] ?? '';
                $row['tier_json'] = $this->decodeTier($row['tier_json'] ?? '');
            }
            unset($row);
        }
        return ['count' => $count, 'list' => $list];
    }

    /** 池详情（含角色份额） */
    public function poolDetail(int $poolId, int $merId = 0): array
    {
        $pool = $this->findPool($poolId, $merId);
        $pool['tier_json'] = $this->decodeTier($pool['tier_json'] ?? '');
        $pool['shares'] = $this->shareList($poolId, $merId);
        return $pool;
    }

    /** 新增/更新佣金池 */
    public function savePool(array $data, int $merId, int $operatorId, bool $isPlatform): array
    {
        $poolId = (int)($data['pool_id'] ?? 0);
        $sku = trim((string)($data['sku_unique'] ?? ''));
        if (mb_strlen($sku) > 64) throw new ValidateException('SKU 标识过长');

        if ($poolId > 0) {
            $existing = $this->findPool($poolId, $merId);
            $targetMerId = (int)$existing['mer_id'];
            if ($isPlatform && !empty($data['mer_id']) && (int)$data['mer_id'] !== $targetMerId) {
                throw new ValidateException('不允许修改佣金池所属品牌');
            }
        } else {
            $targetMerId = $isPlatform ? (int)($data['mer_id'] ?? 0) : $merId;
        }
        if ($targetMerId <= 0) throw new ValidateException('品牌参数错误');
        if (!$isPlatform && $targetMerId !== $merId) throw new ValidateException('无权操作其他品牌');

        $productId = (int)($data['product_id'] ?? 0);
        if ($productId <= 0) throw new ValidateException('请选择商品');
        $product = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$product) throw new ValidateException('商品不存在');
        if ((int)$product['mer_id'] !== $targetMerId) throw new ValidateException('商品不属于该品牌');
        if ($sku !== '' && !Db::name('store_product_attr_value')->where('product_id', $productId)
                ->where('unique', $sku)->count()) {
            throw new ValidateException('SKU 不存在或不属于该商品');
        }

        $poolType = (int)($data['pool_type'] ?? self::TYPE_RATIO);
        if (!in_array($poolType, [self::TYPE_RATIO, self::TYPE_FIXED, self::TYPE_TIER], true)) {
            throw new ValidateException('佣金池类型无效');
        }
        $rate = (float)($data['rate'] ?? 0);
        $fixed = (float)($data['fixed_amount'] ?? 0);
        $tier = $this->decodeTier($data['tier_json'] ?? ($data['tier'] ?? ''));
        [$rate, $fixed, $tier] = $this->validatePoolValue($poolType, $rate, $fixed, $tier);

        $status = isset($data['status']) ? (int)$data['status'] : 1;
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态无效');
        $from = $this->normalizeTime($data['effective_from'] ?? null);
        $to = $this->normalizeTime($data['effective_to'] ?? null);
        if ($from && $to && strtotime($from) > strtotime($to)) {
            throw new ValidateException('生效结束时间不能早于开始时间');
        }

        $dup = Db::name(self::POOL)->where('mer_id', $targetMerId)->where('product_id', $productId)
            ->where('sku_unique', $sku)->find();
        if ($dup) {
            if ($poolId > 0 && (int)$dup['pool_id'] !== $poolId) {
                throw new ValidateException('该商品/SKU 已有佣金池');
            }
            if ($poolId <= 0) $poolId = (int)$dup['pool_id'];
        }

        $now = date('Y-m-d H:i:s');
        $save = [
            'mer_id' => $targetMerId,
            'product_id' => $productId,
            'sku_unique' => $sku,
            'pool_type' => $poolType,
            'rate' => $rate,
            'fixed_amount' => $fixed,
            'tier_json' => $poolType === self::TYPE_TIER ? json_encode($tier, JSON_UNESCAPED_UNICODE) : null,
            'status' => $status,
            'effective_from' => $from,
            'effective_to' => $to,
            'operator_id' => $operatorId,
            'update_time' => $now,
        ];

        if ($poolId > 0) {
            $this->findPool($poolId, $merId);
            Db::name(self::POOL)->where('pool_id', $poolId)->update($save);
            return ['pool_id' => $poolId, 'updated' => true];
        }
        $save['create_time'] = $now;
        $newId = (int)Db::name(self::POOL)->insertGetId($save);
        return ['pool_id' => $newId, 'created' => true];
    }

    /** 停用/启用 */
    public function togglePool(int $poolId, int $status, int $merId = 0): void
    {
        $this->findPool($poolId, $merId);
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态无效');
        Db::name(self::POOL)->where('pool_id', $poolId)->update([
            'status' => $status,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 角色份额列表 */
    public function shareList(int $poolId, int $merId = 0): array
    {
        $this->findPool($poolId, $merId);
        return Db::name(self::SHARE)->where('pool_id', $poolId)->order('share_id ASC')->select()->toArray();
    }

    /** 批量保存角色份额（替换该池全部份额） */
    public function saveShares(int $poolId, array $shares, int $merId = 0): array
    {
        $pool = $this->findPool($poolId, $merId);
        $normalized = $this->normalizeShares($shares);
        $this->validateShares($pool, $normalized);

        Db::transaction(function () use ($poolId, $normalized) {
            Db::name(self::SHARE)->where('pool_id', $poolId)->delete();
            $now = date('Y-m-d H:i:s');
            $rows = [];
            foreach ($normalized as $item) {
                $rows[] = [
                    'pool_id' => $poolId,
                    'role' => $item['role'],
                    'rate' => $item['rate'],
                    'amount' => $item['amount'],
                    'status' => 1,
                    'create_time' => $now,
                    'update_time' => $now,
                ];
            }
            if ($rows) Db::name(self::SHARE)->insertAll($rows);
        });
        return $this->shareList($poolId, $merId);
    }

    /**
     * 为订单/SKU 解析生效佣金池（A3 预置能力）
     * 优先 SKU 级，其次商品级；只返回启用且在生效期内的池。
     */
    public function resolve(int $merId, int $productId, string $skuUnique): ?array
    {
        if ($merId <= 0 || $productId <= 0) return null;
        $now = time();
        $pools = Db::name(self::POOL)->where('mer_id', $merId)->where('product_id', $productId)
            ->where('status', 1)->whereIn('sku_unique', [$skuUnique, ''])->select()->toArray();
        $pick = null;
        foreach ($pools as $pool) {
            if ($pool['effective_from'] && strtotime($pool['effective_from']) > $now) continue;
            if ($pool['effective_to'] && strtotime($pool['effective_to']) < $now) continue;
            if ($pool['sku_unique'] === $skuUnique) { $pick = $pool; break; }
            if ($pick === null) $pick = $pool;
        }
        if (!$pick) return null;
        $pick['tier_json'] = $this->decodeTier($pick['tier_json'] ?? '');
        $pick['shares'] = Db::name(self::SHARE)->where('pool_id', $pick['pool_id'])
            ->where('status', 1)->select()->toArray();
        return $pick;
    }

    private function findPool(int $poolId, int $merId = 0): array
    {
        if ($poolId <= 0) throw new ValidateException('佣金池不存在');
        $pool = Db::name(self::POOL)->where('pool_id', $poolId)->find();
        if (!$pool) throw new ValidateException('佣金池不存在');
        if ($merId > 0 && (int)$pool['mer_id'] !== $merId) throw new ValidateException('无权操作该佣金池');
        return $pool;
    }

    private function validatePoolValue(int $type, float $rate, float $fixed, $tier): array
    {
        if ($type === self::TYPE_RATIO) {
            if ($rate <= 0) throw new ValidateException('比例池费率必须大于 0');
            $maxRate = $this->cfgFloat('commission.max_rate', self::MAX_RATE);
            if ($rate > $maxRate + 0.00001) {
                throw new ValidateException('比例池不得超过 ' . rtrim(rtrim(number_format($maxRate * 100, 2, '.', ''), '0'), '.') . '%');
            }
            return [round($rate, 4), 0.0, []];
        }
        if ($type === self::TYPE_FIXED) {
            if ($fixed <= 0) throw new ValidateException('固定池金额必须大于 0');
            $maxFixed = $this->cfgFloat('commission.max_fixed', self::MAX_FIXED);
            if ($fixed > $maxFixed + 0.001) {
                throw new ValidateException('固定池不得超过 ¥' . number_format($maxFixed, 2, '.', '') . '/件');
            }
            return [0.0, round($fixed, 2), []];
        }
        if (!is_array($tier) || !$tier) throw new ValidateException('阶梯池必须配置至少一档');
        $lastMax = 0;
        $normalized = [];
        foreach ($tier as $item) {
            $min = (int)($item['min'] ?? 0);
            $max = (int)($item['max'] ?? 0);
            if ($min < 0 || $max <= $min) throw new ValidateException('阶梯数量区间无效');
            if ($min < $lastMax) throw new ValidateException('阶梯区间不能重叠');
            $lastMax = $max;
            $r = (float)($item['rate'] ?? 0);
            $f = (float)($item['fixed'] ?? 0);
            if ($r > 0 && $f > 0) throw new ValidateException('阶梯每档只能选比例或固定金额');
            if ($r <= 0 && $f <= 0) throw new ValidateException('阶梯必须配置比例或固定金额');
            $maxRate = $this->cfgFloat('commission.max_rate', self::MAX_RATE);
            $maxFixed = $this->cfgFloat('commission.max_fixed', self::MAX_FIXED);
            if ($r > $maxRate + 0.00001) {
                throw new ValidateException('阶梯比例不得超过 ' . rtrim(rtrim(number_format($maxRate * 100, 2, '.', ''), '0'), '.') . '%');
            }
            if ($f > $maxFixed + 0.001) {
                throw new ValidateException('阶梯固定金额不得超过 ¥' . number_format($maxFixed, 2, '.', '') . '/件');
            }
            $normalized[] = ['min' => $min, 'max' => $max, 'rate' => round($r, 4), 'fixed' => round($f, 2)];
        }
        return [0.0, 0.0, $normalized];
    }

    private function normalizeShares(array $shares): array
    {
        $rows = [];
        foreach ($shares as $item) {
            $role = trim((string)($item['role'] ?? ''));
            if ($role === '') continue;
            if (!in_array($role, self::ROLES, true)) throw new ValidateException('角色无效：' . $role);
            if (isset($rows[$role])) throw new ValidateException('角色份额重复：' . $role);
            $rate = (float)($item['rate'] ?? 0);
            $amount = (float)($item['amount'] ?? 0);
            if ($rate < 0 || $amount < 0) throw new ValidateException('份额不能为负数');
            if ($rate <= 0 && $amount <= 0) continue;
            $rows[$role] = ['role' => $role, 'rate' => round($rate, 4), 'amount' => round($amount, 2)];
        }
        if (!$rows) throw new ValidateException('请至少配置一个角色份额');
        return array_values($rows);
    }

    private function validateShares(array $pool, array $shares): void
    {
        $type = (int)$pool['pool_type'];
        $poolRate = (float)$pool['rate'];
        $poolFixed = (float)$pool['fixed_amount'];
        $salesperson = null;
        $sumRate = 0.0;
        $sumAmount = 0.0;
        foreach ($shares as $item) {
            if ($item['role'] === 'salesperson') $salesperson = $item;
            $sumRate += $item['rate'];
            $sumAmount += $item['amount'];
        }
        if ($type === self::TYPE_FIXED) {
            if ($sumAmount > $poolFixed + 0.001) throw new ValidateException('角色份额金额之和不得超过固定池');
            if ($salesperson && $salesperson['amount'] > 0) {
                $ratio = $salesperson['amount'] / $poolFixed;
                $min = $this->cfgFloat('commission.sales_min', self::MIN_SALES_SHARE);
                $max = $this->cfgFloat('commission.sales_max', self::MAX_SALES_SHARE);
                if ($ratio < $min - 0.001 || $ratio > $max + 0.001) {
                    throw new ValidateException('业务员份额须占池 ' . ($min * 100) . '%–' . ($max * 100) . '%');
                }
            }
            return;
        }
        $base = $type === self::TYPE_RATIO ? $poolRate : 1.0;
        if ($sumRate > $base + 0.0001) throw new ValidateException('角色份额之和不得超过 100%');
        if ($type === self::TYPE_RATIO) {
            foreach ($shares as $item) {
                if ($item['rate'] > $poolRate + 0.0001) throw new ValidateException('角色份额不得超过池费率');
            }
        }
        if ($salesperson && $salesperson['rate'] > 0) {
            $ratio = $salesperson['rate'] / $base;
            $min = $this->cfgFloat('commission.sales_min', self::MIN_SALES_SHARE);
            $max = $this->cfgFloat('commission.sales_max', self::MAX_SALES_SHARE);
            if ($ratio < $min - 0.001 || $ratio > $max + 0.001) {
                throw new ValidateException('业务员份额须占池 ' . ($min * 100) . '%–' . ($max * 100) . '%');
            }
        }
    }

    private function cfgFloat(string $key, float $default): float
    {
        try {
            return app()->make(MeishidaCommissionConfigRepository::class)->getFloat($key, $default);
        } catch (\Throwable $e) {
            return $default;
        }
    }

    private function decodeTier($value): array
    {
        if (is_array($value)) return $value;
        $value = trim((string)$value);
        if ($value === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function normalizeTime($value): ?string
    {
        $value = trim((string)$value);
        if ($value === '') return null;
        $ts = strtotime($value);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }
}
