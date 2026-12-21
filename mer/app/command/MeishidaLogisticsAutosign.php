<?php
// +----------------------------------------------------------------------
// | 每食达 B3：T5 自动代签（P1，P0 不启用）
// | OWNER: b3-be-flow-b
// | 用法：php think msd:logistics-autosign [--dry-run]
// | 骨架：P0 固定输出 disabled；P1 再实现。
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaLogisticsAutosign extends Command
{
    protected function configure()
    {
        $this->setName('msd:logistics-autosign')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只统计不写库')
            ->setDescription('每食达 B3：T5 送达后自动代签（P1；P0 关闭）');
    }

    protected function execute(Input $input, Output $output)
    {
        // TODO(P1 / b3-be-flow-b): P1 实现；P0 始终不执行代签。
        $output->writeln(json_encode([
            'status' => 'disabled',
            'reason' => 'P1 功能（T5 自动代签），P0 不启用',
            'dry_run' => (bool)$input->getOption('dry-run'),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return 0;
    }
}
