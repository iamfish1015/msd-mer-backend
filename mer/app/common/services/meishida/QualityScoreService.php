<?php
// +----------------------------------------------------------------------
// | 商品质量分（D4）：按「通用必填 + 主图 + 类目属性必填」计算 0–100
// | 规则集中在此，列表只读存储值，避免每次查询重算
// | P0-3（2026-12-16）：
// |  - 0 分=未评分（基础分 40，合法评分不可能为 0）；列表/均分不把 0 当「质量低」；
// |  - 自动算：商户保存/平台代录保存/提交/审核通过/导入后自动 recalc（不再依赖手动「重算」）；
// |  - 存量回填：backfill()（仅补未评分；--force 可全量重算；默认不改 update_time，避免打乱排序）；
// |  - update_time 显式写本地时间（避免 DB ON UPDATE CURRENT_TIMESTAMP 落 UTC）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;

class QualityScoreService
{
    /** 通用必填权重（合计 42） */
    const CORE_WEIGHTS = [
        'box_spec'     => 8,
        'net_content'  => 8,
        'bar_code'     => 6,
        'shelf_life'   => 6,
        'storage_temp' => 6,
        'origin'       => 6,
        'is_import'    => 2,
    ];

    /**
     * 计算并落库；返回 [score, missing[]]。
     * P0-3：默认把 ext.update_time 写成「本地时间」（与 ProductManageService::qualityRecalc 一致，
     * 避免 DB ON UPDATE CURRENT_TIMESTAMP 落成 UTC）；存量回填可传 $touchUpdateTime=false 保留原更新时间
     * （不改变列表「最近更新」排序/更新时间展示）。
     */
    public function recalc(int $productId, bool $touchUpdateTime = true): array
    {
        $p = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$p) {
            return [0, ['商品不存在']];
        }
        $ext = Db::name('meishida_product_ext')->where('product_id', $productId)->find() ?: [];

        return $this->save($productId, (int)$p['cate_id'], $p, $ext, $touchUpdateTime);
    }

    /**
     * 纯计算（不写库；口径与 recalc 完全一致）：返回 [score, missing[]]。
     */
    public function compute(int $productId, int $cateId, array $p, array $ext): array
    {
        $score = 40; // 基础分：有名称/类目/价格/库存等主表字段
        $missing = [];

        foreach (self::CORE_WEIGHTS as $k => $w) {
            $v = ($k === 'bar_code') ? ($p['bar_code'] ?? '') : ($ext[$k] ?? '');
            if ($v === '' || $v === null) {
                $missing[] = $k;
            } else {
                $score += $w;
            }
        }

        // 主图 8 分
        if (!empty($p['image'])) { $score += 8; } else { $missing[] = 'image'; }

        // 类目属性必填（最多 10 分，按比例）
        $tpl = app()->make(AttrTemplateService::class)->forCate($cateId);
        $required = array_values(array_filter($tpl['list'] ?? [], function ($a) { return !empty($a['required']); }));
        if ($required) {
            $saved = Db::name('meishida_product_attr_value')->alias('v')
                ->leftJoin('meishida_attr_def d', 'd.attr_id = v.attr_id')
                ->where('v.product_id', $productId)
                ->column('v.value_text', 'd.attr_key');
            $ok = 0;
            foreach ($required as $a) {
                $v = $saved[$a['key']] ?? '';
                if ($v === '' || $v === null) { $missing[] = 'attr:' . $a['key']; } else { $ok++; }
            }
            $score += (int)round(10 * $ok / max(1, count($required)));
        } else {
            $score += 10; // 无模板类目不扣分
        }

        $score = max(0, min(100, $score));
        return [$score, $missing];
    }

    /**
     * 批量重算（按商户/全量，最多 500）。
     * @return array{count:int,avg:float,skipped:int}
     */
    public function recalcBatch(int $merId = 0, int $limit = 500, bool $touchUpdateTime = true): array
    {
        $q = Db::name('store_product')->where('is_del', 0);
        if ($merId > 0) { $q->where('mer_id', $merId); }
        $rows = $q->field('product_id')->limit($limit)->select()->toArray();
        $n = 0; $sum = 0; $skipped = 0;
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $hasExt = Db::name('meishida_product_ext')->where('product_id', $pid)->value('product_id');
            if (!$hasExt) {
                // 无扩展记录的历史商品：不自动补建 ext（避免改变「无审核记录」语义），由回填/人工处理
                $skipped++;
                continue;
            }
            [$score] = $this->recalc($pid, $touchUpdateTime);
            $sum += $score; $n++;
        }
        return ['count' => $n, 'avg' => $n > 0 ? round($sum / $n, 1) : 0, 'skipped' => $skipped];
    }

    /**
     * 存量质量分回填（P0-3；命令行 msd:quality-backfill 调用）。
     * 默认只补未评分（quality_score<=0）且保留原 update_time；$force=true 全量重算；$dryRun=true 只算不写。
     * @return array<string, mixed>
     */
    public function backfill(int $merId = 0, int $limit = 500, bool $dryRun = false, bool $force = false): array
    {
        $q = Db::name('store_product')->alias('p')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0)
            ->field('p.product_id,p.cate_id,p.bar_code,p.image,e.product_id AS ext_pid,e.quality_score,e.update_time AS ext_update_time')
            ->order('p.product_id', 'asc');
        if ($merId > 0) {
            $q->where('p.mer_id', $merId);
        }
        $rows = $q->limit($limit)->select()->toArray();

        $out = [
            'scanned' => 0,
            'candidates' => 0,
            'touched' => 0,
            'skipped_scored' => 0,
            'skipped_no_ext' => 0,
            'skipped_unchanged' => 0,
            'failed' => [],
            'dry_run' => $dryRun ? 1 : 0,
            'force' => $force ? 1 : 0,
            'dist' => ['below60' => 0, 'mid' => 0, 'high' => 0],
            'avg' => null,
            'samples' => [],
        ];
        $sum = 0; $scored = 0;

        foreach ($rows as $r) {
            $out['scanned']++;
            $pid = (int)$r['product_id'];
            if ($r['ext_pid'] === null) {
                $out['skipped_no_ext']++;
                continue;
            }
            $old = (int)($r['quality_score'] ?? 0);
            if (!$force && $old > 0) {
                $out['skipped_scored']++;
                continue;
            }
            $out['candidates']++;
            try {
                $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
                if (!$p) {
                    $out['failed'][] = ['id' => $pid, 'message' => '商品不存在'];
                    continue;
                }
                $ext = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
                [$score, $missing] = $this->compute($pid, (int)$p['cate_id'], $p, $ext);
                if (!$dryRun) {
                    if ($old !== $score || $force) {
                        $this->save($pid, (int)$p['cate_id'], $p, $ext, false);
                        $out['touched']++;
                    } else {
                        $out['skipped_unchanged']++;
                    }
                } else {
                    $out['touched']++; // dry-run：按「将写入」计数
                }
                $scored++;
                $sum += $score;
                if ($score < 60) {
                    $out['dist']['below60']++;
                } elseif ($score < 80) {
                    $out['dist']['mid']++;
                } else {
                    $out['dist']['high']++;
                }
                if (count($out['samples']) < 20) {
                    $out['samples'][] = ['id' => $pid, 'old' => $old, 'new' => $score, 'missing' => $missing];
                }
            } catch (\Throwable $e) {
                $out['failed'][] = ['id' => $pid, 'message' => mb_substr($e->getMessage(), 0, 160)];
            }
        }
        $out['avg'] = $scored > 0 ? round($sum / $scored, 1) : null;
        return $out;
    }

    private function save(int $productId, int $cateId, array $p, array $ext, bool $touchUpdateTime = true): array
    {
        [$score, $missing] = $this->compute($productId, $cateId, $p, $ext);
        $upd = ['quality_score' => $score];
        $now = date('Y-m-d H:i:s');
        if ($touchUpdateTime) {
            // 显式写本地时间；不写会被 DB 的 ON UPDATE CURRENT_TIMESTAMP 落成 UTC
            $upd['update_time'] = $now;
        } elseif ($ext !== []) {
            // 回填：保留原 update_time，避免未评分商品被改成「刚刚更新」、打乱列表排序
            if (array_key_exists('update_time', $ext)) {
                $upd['update_time'] = $ext['update_time'];
            }
        }
        Db::name('meishida_product_ext')->where('product_id', $productId)->update($upd);
        return [$score, $missing];
    }
}
