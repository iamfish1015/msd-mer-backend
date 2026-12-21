<?php
// +----------------------------------------------------------------------
// | 每食达：分润周结算批次
// | 用法：php think msd:profit-batch [--week=202649] [--mer=0] [--dry-run]
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\ProfitBatchRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaProfitBatch extends Command
{
    protected function configure()
    {
        $this->setName('msd:profit-batch')
            ->addOption('week', null, Option::VALUE_REQUIRED, 'ISO 周，如 202649；默认上一周', '')
            ->addOption('mer', null, Option::VALUE_REQUIRED, '仅处理指定商户', 0)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只汇总不写库')
            ->setDescription('每食达：分润周结算批次（按商户生成结算单）');
    }

    protected function execute(Input $input, Output $output)
    {
        $repo = app()->make(ProfitBatchRepository::class);
        $result = $repo->runWeekly(
            (string)$input->getOption('week'),
            (int)$input->getOption('mer'),
            0,
            (bool)$input->getOption('dry-run')
        );
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return 0;
    }
}
