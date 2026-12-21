<?php
// +----------------------------------------------------------------------
// | 每食达：M1 首单奖励发放（D-574，cron 幂等）
// | 用法：php think msd:promoter-reward [--limit=200]
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\PromoterRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaPromoterReward extends Command
{
    protected function configure()
    {
        $this->setName('msd:promoter-reward')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次扫描订单数', 200)
            ->setDescription('每食达推广首单奖励发放');
    }

    protected function execute(Input $input, Output $output)
    {
        $result = app()->make(PromoterRepository::class)
            ->firstOrderRewards((int)$input->getOption('limit'));
        $output->writeln('promoter-reward ' . json_encode($result, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
