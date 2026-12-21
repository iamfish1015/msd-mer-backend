<?php
// +----------------------------------------------------------------------
// | 每食达：M3 周结批次（D-628，cron 幂等）
// | 用法：php think msd:settlement-weekly
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaSettlementRepository;
use think\console\Command;
use think\console\Input;
use think\console\Output;

class MeishidaSettlementWeekly extends Command
{
    protected function configure()
    {
        $this->setName('msd:settlement-weekly')
            ->setDescription('每食达周结：佣金入奖励池、待结算转可用');
    }

    protected function execute(Input $input, Output $output)
    {
        $result = app()->make(MeishidaSettlementRepository::class)->runWeekly(0);
        $output->writeln('settlement-weekly ' . json_encode($result, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
