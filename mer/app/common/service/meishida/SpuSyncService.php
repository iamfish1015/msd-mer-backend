<?php
// +----------------------------------------------------------------------
// | 每食达：SPU 索引表同步服务
// | 背景：首页/供应大厅 feed、spu/lst、搜索、商户商品列表读 eb_store_spu（索引表），
// |       商品详情读 eb_store_product；两者不同步会造成"列表价旧、详情价新"
// |       "商品卡显示旧商户/已删商品"。
// | 2026-12-20 补丁（spu-price-sync）：
// |   1) 新增 syncFromProduct()/safeSync()：改价/改库存/改名称/上下架等**任意写入口**
// |      在同一事务内回刷 SPU，条件固定 product_id + product_type=0 + activity_id=0（+mer_id 防越权）；
// |   2) writeSpu() 只写主表有明确来源的镜像列（名称/划线价/关键词/售价/主图/运费模板/排序/状态），
// |      不再用 0 覆盖 mer_labels/sys_labels/star/is_curated（这些列主表无来源，由别的入口维护）；
// |   3) stat()/mismatchStat() 增加字段级漂移统计，供日常巡检命令 msd:spu-consistency 使用。
// +----------------------------------------------------------------------
namespace app\common\service\meishida;

use think\facade\Db;
use think\facade\Log;

class SpuSyncService
{
    /** 参与同步的商品类型（与 feed 口径一致：0=普通商品） */
    const SYNC_PRODUCT_TYPES = [0];

    /**
     * 主表有明确来源、需要镜像进 SPU 的列。
     * 说明：eb_store_spu 无 stock/slider_image 列（库存与轮播图不参与 SPU），本数组即全部镜像面。
     */
    const SPU_MIRROR_COLUMNS = ['store_name', 'ot_price', 'keyword', 'price', 'image', 'temp_id', 'sort'];

    /**
     * 同步单个商品到 SPU 索引表；商品不存在/已删除则删除对应 SPU
     */
    public function syncProduct(int $productId): bool
    {
        return $this->syncFromProduct($productId, 0);
    }

    /**
     * 写入口调用（推荐）：按主表当前值回刷 SPU。
     * 调用方应在**同一事务内**调用；失败不得回滚主表 → 用 safeSync()。
     *
     * @param int $productId 商品 ID
     * @param int $merId 归属商户；>0 时 UPDATE/DELETE 条件带 mer_id，越权写直接返回 false
     * @return bool 是否写入成功（商品已删/租户不符返回 false）
     */
    public function syncFromProduct(int $productId, int $merId = 0): bool
    {
        if ($productId <= 0) return false;
        $product = Db::name('store_product')->where('product_id', $productId)->find();
        if (!$product || (int)$product['is_del'] === 1) {
            $q = Db::name('store_spu')->where('product_id', $productId)
                ->where('product_type', 0)->where('activity_id', 0);
            if ($merId > 0) $q->where('mer_id', $merId);
            $q->delete();
            return false;
        }
        if ($merId > 0 && (int)$product['mer_id'] !== $merId) {
            Log::warning('spu sync skipped: tenant mismatch pid=' . $productId . ' want_mer=' . $merId . ' actual_mer=' . (int)$product['mer_id']);
            return false;
        }
        $this->writeSpu($product, $merId);
        return true;
    }

    /**
     * 安全回刷：异常只记日志、绝不冒泡（与 M1 ProductMaterialPendingService::apply 同口径），
     * 保证「改价成功但 SPU 同步失败」不会把商户的保存动作整个打回滚。
     */
    public function safeSync(int $productId, int $merId = 0): bool
    {
        try {
            return $this->syncFromProduct($productId, $merId);
        } catch (\Throwable $e) {
            Log::error('spu sync fail pid=' . $productId . ' mer=' . $merId . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 批量同步
     * @return int 同步条数
     */
    public function syncProducts(array $productIds): int
    {
        $n = 0;
        foreach (array_unique(array_map('intval', $productIds)) as $id) {
            if ($id > 0 && $this->syncFromProduct($id, 0)) $n++;
        }
        return $n;
    }

    /**
     * 全量重建：同步所有在售商品 + 清理孤儿 SPU
     * @return array{synced:int,deleted:int,spu_total:int}
     */
    public function rebuild(): array
    {
        $products = Db::name('store_product')
            ->where('is_del', 0)
            ->field('product_id')
            ->select()->toArray();
        $synced = 0;
        foreach ($products as $p) {
            $row = Db::name('store_product')->where('product_id', (int)$p['product_id'])->find();
            if ($row) { $this->writeSpu($row); $synced++; }
        }
        $deleted = $this->deleteOrphans();
        return [
            'synced' => $synced,
            'deleted' => $deleted,
            'spu_total' => (int)Db::name('store_spu')->count(),
        ];
    }

    /**
     * 清理孤儿/已删商品对应的 SPU
     */
    public function deleteOrphans(): int
    {
        $orphanIds = Db::name('store_spu')
            ->alias('s')
            ->leftJoin('store_product p', 's.product_id = p.product_id')
            ->where(function ($q) {
                $q->whereNull('p.product_id')->whereOr('p.is_del', 1);
            })
            ->column('s.spu_id');
        if (!$orphanIds) return 0;
        Db::name('store_spu')->whereIn('spu_id', $orphanIds)->delete();
        return count($orphanIds);
    }

    /**
     * 统计：用于后台展示"索引是否漂移"（含字段级漂移计数）
     */
    public function stat(): array
    {
        $spuTotal = (int)Db::name('store_spu')->count();
        $productTotal = (int)Db::name('store_product')->where('is_del', 0)->count();
        $mismatch = (int)Db::name('store_spu')->alias('s')
            ->join('store_product p', 's.product_id = p.product_id')
            ->where('s.mer_id', '<>', Db::raw('p.mer_id'))
            ->count();
        $orphan = (int)Db::name('store_spu')->alias('s')
            ->leftJoin('store_product p', 's.product_id = p.product_id')
            ->whereNull('p.product_id')
            ->count();
        $drift = $this->driftCounts();
        return [
            'spu_total' => $spuTotal,
            'product_total' => $productTotal,
            'mer_mismatch' => $mismatch,
            'orphan' => $orphan,
            'price_mismatch' => $drift['price'],
            'ot_price_mismatch' => $drift['ot_price'],
            'name_mismatch' => $drift['store_name'],
            'image_mismatch' => $drift['image'],
            'keyword_mismatch' => $drift['keyword'],
            'status_mismatch' => $drift['status'],
            'in_sync' => ($mismatch === 0 && $orphan === 0 && $spuTotal === $productTotal && $drift['total'] === 0),
        ];
    }

    /**
     * 只读巡检：主表 ↔ SPU 字段级漂移计数（口径：product_type=0 AND activity_id=0 的普通商品 SPU 行）
     * @return array{price:int,ot_price:int,store_name:int,image:int,keyword:int,status:int,missing_spu:int,orphan_spu:int,total:int}
     */
    public function driftCounts(): array
    {
        // 用查询构造器（自动处理表前缀 / 字段转义），不拼 raw SQL：巡检命令在任何部署环境都能跑
        $q = function () {
            return Db::name('store_spu')->alias('s')
                ->join('store_product p', 'p.product_id = s.product_id')
                ->where('p.is_del', 0)
                ->where('s.product_type', 0)
                ->where('s.activity_id', 0);
        };
        $one = function (string $cond) use ($q): int {
            return (int)$q()->whereRaw($cond)->count();
        };
        $statusExpr = "(CASE WHEN p.status = 1 AND p.mer_status = 1 AND p.is_show = 1 AND p.is_used = 1 THEN 1 ELSE 0 END)";
        $price = $one('p.price <> s.price');
        $ot = $one('p.ot_price <> s.ot_price');
        $name = $one('p.store_name <> s.store_name');
        $image = $one('p.image <> s.image');
        $keyword = $one('p.keyword <> s.keyword');
        $status = $one('s.status <> ' . $statusExpr);
        $missing = (int)Db::name('store_product')->alias('p')
            ->leftJoin('store_spu s', 's.product_id = p.product_id AND s.product_type = 0 AND s.activity_id = 0')
            ->where('p.is_del', 0)->whereNull('s.spu_id')->count();
        $orphan = (int)Db::name('store_spu')->alias('s')
            ->leftJoin('store_product p', 'p.product_id = s.product_id')
            ->where('s.product_type', 0)->where('s.activity_id', 0)
            ->whereNull('p.product_id')->count();
        return [
            'price' => $price,
            'ot_price' => $ot,
            'store_name' => $name,
            'image' => $image,
            'keyword' => $keyword,
            'status' => $status,
            'missing_spu' => $missing,
            'orphan_spu' => $orphan,
            'total' => $price + $ot + $name + $image + $keyword + $status + $missing + $orphan,
        ];
    }

    /**
     * 只读巡检：漂移样例（按字段优先级取，供命令输出/工单定位）
     * @return array<int,array<string,mixed>>
     */
    public function driftSamples(int $limit = 10): array
    {
        $limit = max(1, min(100, $limit));
        $rows = Db::name('store_spu')->alias('s')
            ->join('store_product p', 'p.product_id = s.product_id')
            ->where('p.is_del', 0)
            ->where('s.product_type', 0)
            ->where('s.activity_id', 0)
            ->whereRaw('(p.price <> s.price OR p.ot_price <> s.ot_price OR p.store_name <> s.store_name'
                . ' OR p.image <> s.image OR p.keyword <> s.keyword'
                . ' OR s.status <> (CASE WHEN p.status = 1 AND p.mer_status = 1 AND p.is_show = 1 AND p.is_used = 1 THEN 1 ELSE 0 END))')
            ->field('p.product_id,p.mer_id,p.store_name,p.is_show,p.status,p.mer_status,p.is_used,p.image AS p_image,p.keyword AS p_keyword,'
                . 'p.price AS p_price,s.price AS s_price,p.ot_price AS p_ot,s.ot_price AS s_ot,'
                . 's.image AS s_image,s.keyword AS s_keyword,s.status AS s_status')
            ->order('p.product_id DESC')
            ->limit($limit)
            ->select()->toArray();
        foreach ($rows as &$r) {
            $r['derived_status'] = ((int)($r['status'] ?? 0) === 1
                && (int)($r['mer_status'] ?? 0) === 1
                && (int)($r['is_show'] ?? 0) === 1
                && (int)($r['is_used'] ?? 0) === 1) ? 1 : 0;
        }
        unset($r);
        return $rows;
    }

    /**
     * 写一行 SPU（存在则更新，不存在则插入）
     * @param int $merId >0 时更新条件带 mer_id（写入口用，防跨租户误写）
     */
    protected function writeSpu(array $product, int $merId = 0): void
    {
        $data = [
            'mer_id' => (int)$product['mer_id'],
            'product_id' => (int)$product['product_id'],
            'product_type' => 0,
            'activity_id' => 0,
            'status' => $this->statusOf($product),
            'store_name' => (string)$product['store_name'],
            'ot_price' => $product['ot_price'] ?? 0,
            'keyword' => (string)($product['keyword'] ?? ''),
            'price' => $product['price'] ?? 0,
            'image' => (string)($product['image'] ?? ''),
            'is_del' => (int)$product['is_del'],
            'temp_id' => (int)($product['temp_id'] ?? 0),
            'sort' => (int)($product['sort'] ?? 0),
        ];
        $where = [
            'product_id' => (int)$product['product_id'],
            'product_type' => 0,
            'activity_id' => 0,
        ];
        if ($merId > 0) $where['mer_id'] = $merId;
        $exists = Db::name('store_spu')->where($where)->find();
        if ($exists) {
            Db::name('store_spu')->where('spu_id', (int)$exists['spu_id'])->update($data);
        } else {
            $data['mer_labels'] = '';
            $data['sys_labels'] = '';
            $data['star'] = 1;
            $data['is_curated'] = 0;
            $data['create_time'] = date('Y-m-d H:i:s');
            Db::name('store_spu')->insert($data);
        }
    }

    /**
     * SPU 上架状态派生（与 CRMEB SpuRepository::changeStatus 同口径）
     */
    protected function statusOf(array $product): int
    {
        return ((int)($product['status'] ?? 0) === 1
            && (int)($product['mer_status'] ?? 0) === 1
            && (int)($product['is_del'] ?? 0) === 0
            && (int)($product['is_show'] ?? 0) === 1
            && (int)($product['is_used'] ?? 0) === 1) ? 1 : 0;
    }
}
