<?php
// +----------------------------------------------------------------------
// | 每食达 step4：角色分润收益入账（幂等）
// | 用法：php think msd:profit-income [--batch=ID] [--limit=500]
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\RoleIncomeRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaProfitIncome extends Command
{
    protected function configure()
    {
        $this->setName('msd:profit-income')
            ->addOption('batch', null, Option::VALUE_REQUIRED, '指定批次ID；0=全部已出批次', 0)
            ->addOption('limit', null, Option::VALUE_REQUIRED, '全部批次时单次最多处理快照数', 500)
            ->setDescription('每食达：角色分润收益入账（幂等）');
    }

    protected function execute(Input $input, Output $output)
    {
        $repo = app()->make(RoleIncomeRepository::class);
        $batchId = (int)$input->getOption('batch');
        $result = $batchId > 0
            ? $repo->creditBatch($batchId)
            : $repo->creditAll((int)$input->getOption('limit'));
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return 0;
    }
}
