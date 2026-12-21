<?php
// +----------------------------------------------------------------------
// | 每食达 P3-1：邮政同城到团批次生成
// | 用法：php think msd:group-delivery [--date=YYYY-MM-DD]
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\GroupDeliveryRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaGroupDelivery extends Command
{
    protected function configure()
    {
        $this->setName('msd:group-delivery')
            ->addOption('date', null, Option::VALUE_REQUIRED, '提货日期 YYYY-MM-DD，默认今日', '')
            ->setDescription('每食达：生成邮政同城到团批次（7+max(0,N-3)×1）');
    }

    protected function execute(Input $input, Output $output)
    {
        $date = (string)$input->getOption('date');
        $result = app()->make(GroupDeliveryRepository::class)->generate($date);
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
