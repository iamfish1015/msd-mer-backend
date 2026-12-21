<?php
// +----------------------------------------------------------------------
// | 每食达 step5：成本模块默认值落商户
// | 口径：配送费按单，首 3 件 7 元，每超 1 件 +1 元（公式在 CostTemplateRepository）
// | 用法：php think msd:cost-defaults [--delivery=7] [--mer=0] [--dry-run]
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

class MeishidaCostDefaults extends Command
{
    protected function configure()
    {
        $this->setName('msd:cost-defaults')
            ->addOption('delivery', null, Option::VALUE_REQUIRED, '配送费基础价（元/单）', 7)
            ->addOption('mer', null, Option::VALUE_REQUIRED, '仅指定商户；0=全部', 0)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只统计不写库')
            ->setDescription('每食达：成本模块默认值落商户（配送费按单）');
    }

    protected function execute(Input $input, Output $output)
    {
        $delivery = max(0, round((float)$input->getOption('delivery'), 2));
        $merId = (int)$input->getOption('mer');
        $dryRun = (bool)$input->getOption('dry-run');

        $query = Db::name('merchant')->where('is_del', 0);
        if ($merId > 0) $query->where('mer_id', $merId);
        $merIds = $query->column('mer_id');

        $created = 0;
        $skipped = 0;
        $now = date('Y-m-d H:i:s');
        foreach ($merIds as $mid) {
            $exists = Db::name('meishida_cost_module')->where('mer_id', (int)$mid)
                ->where('is_del', 0)->where('type', 'delivery')->find();
            if ($exists) {
                $skipped++;
                continue;
            }
            if (!$dryRun) {
                Db::name('meishida_cost_module')->insert([
                    'mer_id' => (int)$mid,
                    'product_id' => 0,
                    'sku_unique' => '',
                    'type' => 'delivery',
                    'name' => '配送费（默认）',
                    'amount' => $delivery,
                    'calc_unit' => 'order',
                    'status' => 1,
                    'is_del' => 0,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            }
            $created++;
        }

        $output->writeln(json_encode([
            'merchants' => count($merIds),
            'created' => $created,
            'skipped' => $skipped,
            'delivery_base' => $delivery,
            'dry_run' => $dryRun,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return 0;
    }
}
