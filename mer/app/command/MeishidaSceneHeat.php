<?php
// +----------------------------------------------------------------------
// | 每食达：场景热度聚合命令（D-794）
// | 用法：php think msd:scene-heat [--date=YYYY-MM-DD] [--days=1] [--dry-run]
// | 默认聚合昨天；--days=N 从 date-N+1 回填到 date
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\repositories\meishida\SceneHeatRepository;

class MeishidaSceneHeat extends Command
{
    protected function configure()
    {
        $this->setName('msd:scene-heat')
            ->addOption('date', null, Option::VALUE_REQUIRED, '结束日期 YYYY-MM-DD，默认昨天', '')
            ->addOption('days', null, Option::VALUE_REQUIRED, '回填天数（含结束日）', 1)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只计算不写入')
            ->setDescription('每食达：行情场景热度日聚合（D-794）');
    }

    protected function execute(Input $input, Output $output)
    {
        $end = trim((string)$input->getOption('date'));
        if ($end === '') $end = date('Y-m-d', strtotime('-1 day'));
        $days = max(1, (int)$input->getOption('days'));
        $dry = (bool)$input->getOption('dry-run');
        $repo = app()->make(SceneHeatRepository::class);

        $start = date('Y-m-d', strtotime($end . ' -' . ($days - 1) . ' days'));
        $cursor = $start;
        $total = 0;
        while ($cursor <= $end) {
            $rows = $repo->aggregate($cursor, $dry);
            $sale = array_sum(array_column($rows, 'sale_heat'));
            $purchase = array_sum(array_column($rows, 'purchase_heat'));
            $trade = array_sum(array_column($rows, 'trade_heat'));
            $output->writeln('date=' . $cursor . ' scenes=' . count($rows) . ' sale=' . $sale
                . ' purchase=' . $purchase . ' trade=' . $trade . ($dry ? ' dry-run' : ''));
            $total += count($rows);
            $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
        }
        $output->writeln('done dates=' . $days . ' rows=' . $total);
        return 0;
    }
}
