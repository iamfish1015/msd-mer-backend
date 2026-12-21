<?php
// +----------------------------------------------------------------------
// | 每食达二开：G6 佣金月结（D-518）
// | php think msd:brokerage-settle --month=YYYY-MM [--dry-run]
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaBrokerageRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaBrokerageSettle extends Command
{
    protected function configure()
    {
        $this->setName('msd:brokerage-settle')
            ->addOption('month', null, Option::VALUE_REQUIRED, '结算月份 YYYY-MM，默认当月')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只计算不写库')
            ->setDescription('每食达 G6 佣金月结（一级 3%，确认收货且无售后）');
    }

    protected function execute(Input $input, Output $output)
    {
        $month = (string)($input->getOption('month') ?: date('Y-m'));
        $dryRun = (bool)$input->getOption('dry-run');
        $ret = app()->make(MeishidaBrokerageRepository::class)->settle($month, $dryRun);
        $brief = $ret;
        $brief['rows'] = array_slice($ret['rows'], 0, 50);
        $output->writeln(json_encode($brief, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
