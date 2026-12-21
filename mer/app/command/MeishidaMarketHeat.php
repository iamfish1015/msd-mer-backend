<?php
// +----------------------------------------------------------------------
// | 每食达：行情热度聚合命令（D-489）
// | 用法：php think msd:market-heat [--date=YYYY-MM-DD] [--days=1] [--dry-run]
// | 默认聚合昨天；--days=N 从 date-N+1 回填到 date
// | 定时：每天 00:15（host crontab → docker exec crmeb-mer-test php think msd:market-heat）
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\repositories\meishida\MarketHeatRepository;

class MeishidaMarketHeat extends Command
{
    protected function configure()
    {
        $this->setName('msd:market-heat')
            ->addOption('date', null, Option::VALUE_REQUIRED, '结束日期 YYYY-MM-DD，默认昨天', '')
            ->addOption('days', null, Option::VALUE_REQUIRED, '回填天数（含结束日）', 1)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只计算不写入')
            ->setDescription('每食达：行情热度日聚合（D-489）');
    }

    protected function execute(Input $input, Output $output)
    {
        $end = trim((string)$input->getOption('date'));
        if ($end === '') $end = date('Y-m-d', strtotime('-1 day'));
        $days = max(1, (int)$input->getOption('days'));
        $dry = (bool)$input->getOption('dry-run');
        $repo = app()->make(MarketHeatRepository::class);

        $start = date('Y-m-d', strtotime($end . ' -' . ($days - 1) . ' days'));
        $cursor = $start;
        $total = 0;
        while ($cursor <= $end) {
            $rows = $repo->aggregate($cursor, $dry);
            $sale = array_sum(array_column($rows, 'sale_heat'));
            $purchase = array_sum(array_column($rows, 'purchase_heat'));
            $trade = array_sum(array_column($rows, 'trade_heat'));
            $output->writeln('date=' . $cursor . ' cates=' . count($rows) . ' sale=' . $sale
                . ' purchase=' . $purchase . ' trade=' . $trade . ($dry ? ' dry-run' : ''));
            $total += count($rows);
            $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
        }
        $output->writeln('done dates=' . $days . ' rows=' . $total);
        return 0;
    }
}
