<?php
// +----------------------------------------------------------------------
// | 每食达 P1-1：存量商品分类 v3 编码（eb_store_product.cate_code）一次性回填
// |
// | 用法（只写源码，本机未执行；由运维在部署窗口执行）：
// |   php think msd:cate-code-backfill                 # 只读预演（默认 dry-run，不写库）
// |   php think msd:cate-code-backfill --apply         # 真正写库
// |   php think msd:cate-code-backfill --limit=500 --apply
// |
// | 推断来源（按优先级；推断不出就跳过，不写空值；已有 cate_code 的行不动 → 幂等）：
// |   ① eb_meishida_product_attr_value 中 attr_key=cate_l2 的二级编码
// |      （商品批量导入 ProductImportService 已把分类 code 写入参数表，见其 upsertRow）
// |   ② msd_cate_migrate_map：旧分类ID（eb_store_product.cate_id）→ 新二级编码
// |   ③ 旧分类名 与 msd_cate_def 二级名称唯一同名
// | 前置：eb_store_product 已有 cate_code 列（backend/backup/d-20261212-product-cate-code.sql）
// |       msd_cate_def 已灌分类体系 v3（14 一级 + 46 二级 + 兜底）
// +----------------------------------------------------------------------
namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

class MeishidaCateCodeBackfill extends Command
{
    const CATE_TABLE = 'msd_cate_def';
    const MAP_TABLE = 'msd_cate_migrate_map';

    protected function configure()
    {
        $this->setName('msd:cate-code-backfill')
            ->addOption('apply', null, Option::VALUE_NONE, '真正写库（不加此参数为只读预演）')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '最多处理多少条待回填商品，0=全部', 0)
            ->setDescription('存量商品回填 eb_store_product.cate_code（商品分类 v3 二级编码）');
    }

    protected function execute(Input $input, Output $output)
    {
        $apply = (bool)$input->getOption('apply');
        $limit = max(0, (int)$input->getOption('limit'));

        // 1) 前置检查：商品表必须有 cate_code 列
        $table = (string)Db::name('store_product')->getTable();
        try {
            $col = Db::query("SHOW COLUMNS FROM `{$table}` LIKE 'cate_code'");
        } catch (\Throwable $e) {
            $output->writeln('<error>读取表结构失败：' . $e->getMessage() . '</error>');
            return 1;
        }
        if (!$col) {
            $output->writeln('<error>表 ' . $table . ' 缺 cate_code 列，请先执行 backend/backup/d-20261212-product-cate-code.sql</error>');
            return 1;
        }

        // 2) 分类定义（msd_cate_def 无 eb_ 前缀，与 CateDefRepository/ProductImportService 一致用 Db::table）
        try {
            $defs = Db::table(self::CATE_TABLE)->field('code,parent_code,name,tier,status')->select()->toArray();
        } catch (\Throwable $e) {
            $output->writeln('<error>分类定义表（' . self::CATE_TABLE . '）不可用，请先部署分类体系 v3：' . $e->getMessage() . '</error>');
            return 1;
        }
        $l2ByCode = [];
        $l2Name = [];
        $nameToCodes = [];
        foreach ($defs as $row) {
            if ((int)$row['tier'] !== 2) continue;
            $code = (string)$row['code'];
            $name = (string)$row['name'];
            $l2ByCode[$code] = $row;
            $l2Name[$code] = $name;
            if ($name !== '') $nameToCodes[$name][] = $code;
        }
        if (!$l2ByCode) {
            $output->writeln('<error>' . self::CATE_TABLE . ' 无二级分类数据，终止</error>');
            return 1;
        }

        // 3) 旧分类ID → 新编码（迁移映射表，表不存在时容错）
        $oldToCode = [];
        try {
            $rows = Db::table(self::MAP_TABLE)->field('old_category_id,new_code')->select()->toArray();
            foreach ($rows as $row) {
                $oldToCode[(int)$row['old_category_id']] = (string)$row['new_code'];
            }
        } catch (\Throwable $e) {
            $output->writeln('<comment>迁移映射表（' . self::MAP_TABLE . '）不可用，跳过来源②</comment>');
        }

        // 4) 旧分类名（平台分类，mer_id=0），仅用于来源③同名唯一命中
        $oldName = [];
        try {
            $rows = Db::name('store_category')->where('mer_id', 0)
                ->field('store_category_id,cate_name')->select()->toArray();
            foreach ($rows as $row) {
                $oldName[(int)$row['store_category_id']] = (string)$row['cate_name'];
            }
        } catch (\Throwable $e) {
            $oldName = [];
        }

        // 5) 待回填商品：未删除且 cate_code 为空
        $q = Db::name('store_product')->where('is_del', 0)
            ->where(function ($x) {
                $x->whereNull('cate_code')->whereOr('cate_code', '');
            })
            ->field('product_id,cate_id,cate_code')
            ->order('product_id asc');
        if ($limit > 0) $q->limit($limit);
        $products = $q->select()->toArray();
        if (!$products) {
            $output->writeln('没有 cate_code 为空的商品，无需回填');
            return 0;
        }

        // 6) 来源①：参数表 cate_l2（批量导入已写入）
        $attrCode = [];
        foreach (array_chunk(array_column($products, 'product_id'), 500) as $chunk) {
            try {
                $rows = Db::name('meishida_product_attr_value')->alias('v')
                    ->leftJoin('meishida_attr_def d', 'd.attr_id = v.attr_id')
                    ->whereIn('v.product_id', $chunk)
                    ->where('d.attr_key', 'cate_l2')
                    ->field('v.product_id,v.value_text')
                    ->select()->toArray();
            } catch (\Throwable $e) {
                $rows = [];
            }
            foreach ($rows as $row) {
                $code = trim((string)$row['value_text']);
                if ($code !== '' && isset($l2ByCode[$code])) {
                    $attrCode[(int)$row['product_id']] = $code;
                }
            }
        }

        // 7) 逐商品推断（优先级 ① > ② > ③）
        $stat = ['attr' => 0, 'map' => 0, 'name' => 0, 'skip' => 0];
        $updates = [];
        $printed = 0;
        foreach ($products as $p) {
            $pid = (int)$p['product_id'];
            $cateId = (int)$p['cate_id'];
            $code = '';
            $source = '';
            if (isset($attrCode[$pid])) {
                $code = $attrCode[$pid];
                $source = 'attr';
            } elseif (isset($oldToCode[$cateId]) && isset($l2ByCode[$oldToCode[$cateId]])) {
                $code = $oldToCode[$cateId];
                $source = 'map';
            } elseif (($cateName = (string)($oldName[$cateId] ?? '')) !== ''
                && isset($nameToCodes[$cateName]) && count($nameToCodes[$cateName]) === 1) {
                $code = $nameToCodes[$cateName][0];
                $source = 'name';
            }
            if ($code === '') {
                $stat['skip']++;
                continue;
            }
            $stat[$source]++;
            $updates[$pid] = $code;
            if ($printed < 20) {
                $printed++;
                $output->writeln(sprintf(
                    '  product_id=%d cate_id=%d -> cate_code=%s（%s %s）',
                    $pid,
                    $cateId,
                    $code,
                    $source,
                    $l2Name[$code] ?? ''
                ));
            }
        }
        $output->writeln(sprintf(
            '待回填 %d 条：参数表=%d / 迁移映射=%d / 同名=%d；推断不出跳过=%d',
            count($products),
            $stat['attr'],
            $stat['map'],
            $stat['name'],
            $stat['skip']
        ));

        if (!$apply) {
            $output->writeln('<comment>只读预演完成，未写库；确认后加 --apply 执行</comment>');
            return 0;
        }

        // 8) 写库：只更新 cate_code 仍为空的行（并发/重跑均幂等）
        $done = 0;
        foreach ($updates as $pid => $code) {
            $n = Db::name('store_product')->where('product_id', $pid)
                ->where(function ($x) {
                    $x->whereNull('cate_code')->whereOr('cate_code', '');
                })
                ->update(['cate_code' => $code]);
            $done += (int)$n;
        }
        $output->writeln('已回填 ' . $done . ' 条（幂等：仅更新 cate_code 为空的行）');
        return 0;
    }
}
