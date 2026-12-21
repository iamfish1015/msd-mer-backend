<?php
// +----------------------------------------------------------------------
// | 每食达：A4 退款扣回（D-627，cron 幂等）
// | 用法：php think msd:commission-refund [--limit=200]
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaOrderCommissionRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaCommissionRefund extends Command
{
    protected function configure()
    {
        $this->setName('msd:commission-refund')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次扫描退款单数', 200)
            ->setDescription('每食达佣金退款扣回');
    }

    protected function execute(Input $input, Output $output)
    {
        $result = app()->make(MeishidaOrderCommissionRepository::class)
            ->applyRefunds((int)$input->getOption('limit'));
        $output->writeln('commission-refund ' . json_encode($result, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
