<?php
// +----------------------------------------------------------------------
// | 每食达二开：SKU×客户类型档位价 Dao（X-006）
// +----------------------------------------------------------------------

namespace app\common\dao\store\product;

use app\common\dao\BaseDao;
use app\common\model\store\product\ProductTierPrice;

class ProductTierPriceDao extends BaseDao
{
    /**
     * 2026-12-16 按件数档位价：内部沿用 restaurant 作为「通用档」存储键，
     * 对外不再区分二批/连锁/门店/食堂；历史四类数据迁移时以 restaurant 为基线。
     */
    const UNIVERSAL_TYPE = 'restaurant';

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return ProductTierPrice::class;
    }

    /**
     * 某商品的全部有效通用档位（含商品级 attr_unique='' 与 SKU 级）。
     * 2026-12-16 起忽略客户类型：所有已认证买家共用一套按件数阶梯。
     */
    public function tierRows(int $productId, string $customerType = ''): array
    {
        return $this->getModel()::getDB()
            ->where('product_id', $productId)
            ->where('customer_type', self::UNIVERSAL_TYPE)
            ->where('status', 1)
            ->order('min_qty', 'asc')
            ->select()
            ->toArray();
    }

    /**
     * 命中档位：先 SKU 级精确匹配，再回落商品级（attr_unique=''）
     */
    public function hitTier(int $productId, string $unique, int $cartNum, string $customerType = ''): ?array
    {
        $rows = $this->tierRows($productId, $customerType);
        foreach ([1, 0] as $scope) {
            foreach ($rows as $row) {
                if ($scope && $row['attr_unique'] !== $unique) continue;
                if (!$scope && $row['attr_unique'] !== '') continue;
                if ((int)$row['min_qty'] <= $cartNum) {
                    if (!isset($hit) || (int)$row['min_qty'] > (int)$hit['min_qty']) $hit = $row;
                }
            }
            if (isset($hit)) return $hit;
        }
        return null;
    }

    /**
     * D-660 游客起价：取通用档 min_qty=1 价格（单条 SQL，成本兜底在 Repository 层）
     * @param array $productIds
     * @return array ['product_id' => tier_price]
     */
    public function batchGuestMinPrice(array $productIds): array
    {
        if (!$productIds) return [];
        $rows = $this->getModel()::getDB()
            ->whereIn('product_id', $productIds)
            ->where('status', 1)
            ->where('customer_type', self::UNIVERSAL_TYPE)
            ->where('min_qty', 1)
            ->field('product_id, MIN(price) AS tier_price')
            ->group('product_id')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['product_id']] = (float)$row['tier_price'];
        }
        return $map;
    }

    /**
     * D-660 游客详情价：某商品通用档 min_qty=1 档位（按 SKU attr_unique 分组用）
     */
    public function guestTierRows(int $productId): array
    {
        return $this->getModel()::getDB()
            ->where('product_id', $productId)
            ->where('status', 1)
            ->where('customer_type', self::UNIVERSAL_TYPE)
            ->where('min_qty', 1)
            ->select()
            ->toArray();
    }

    /**
     * D-678 列表第二档阶梯：每个商品取最小的 min_qty>1 通用档
     * @return array ['product_id' => ['qty' => N, 'price' => P]]
     */
    public function batchNextTier(array $productIds, string $customerType = ''): array
    {
        if (!$productIds) return [];
        $query = $this->getModel()::getDB()
            ->whereIn('product_id', $productIds)
            ->where('status', 1)
            ->where('customer_type', self::UNIVERSAL_TYPE)
            ->where('min_qty', '>', 1);
        $rows = $query->field('product_id, min_qty, price')->select()->toArray();
        $best = [];
        foreach ($rows as $row) {
            $pid = (int)$row['product_id'];
            $q = (int)$row['min_qty'];
            $p = (float)$row['price'];
            if (!isset($best[$pid]) || $q < $best[$pid]['qty']
                || ($q === $best[$pid]['qty'] && $p < $best[$pid]['price'])) {
                $best[$pid] = ['qty' => $q, 'price' => $p];
            }
        }
        return $best;
    }

    /**
     * 当前生效的最高版本号
     */
    public function maxVersion(): int
    {
        $v = $this->getModel()::getDB()->max('price_version');
        return (int)($v ?: 1);
    }

    /**
     * D-401 列表档位价批量取价：每商品通用档 min_qty=1 价格（所有已认证买家同价）
     * 单条 SQL 防 N+1（列表展示与详情 detailTier 的 ladder[0] 同口径）
     * @param array $productIds
     * @param string $customerType 兼容旧调用，已忽略
     * @return array ['product_id' => tier_price]
     */
    public function batchMinPrice(array $productIds, string $customerType = ''): array
    {
        if (!$productIds) return [];
        $rows = $this->getModel()::getDB()
            ->whereIn('product_id', $productIds)
            ->where('customer_type', self::UNIVERSAL_TYPE)
            ->where('status', 1)
            ->where('min_qty', 1)
            ->field('product_id, MIN(price) AS tier_price')
            ->group('product_id')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['product_id']] = (float)$row['tier_price'];
        }
        return $map;
    }
}
