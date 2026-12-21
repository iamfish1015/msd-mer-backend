<?php
// +----------------------------------------------------------------------
// | 每食达：A3 订单佣金快照（D-627，cron 幂等）
// | 用法：php think msd:commission-settle [--limit=200]
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaOrderCommissionRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaCommissionSettle extends Command
{
    protected function configure()
    {
        $this->setName('msd:commission-settle')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次扫描订单数', 200)
            ->setDescription('每食达订单佣金/区域费快照');
    }

    protected function execute(Input $input, Output $output)
    {
        $result = app()->make(MeishidaOrderCommissionRepository::class)
            ->settleOrders((int)$input->getOption('limit'));
        $output->writeln('commission-settle ' . json_encode($result, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
