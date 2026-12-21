<?php
// +----------------------------------------------------------------------
// | 每食达：人气榜周快照命令（D-456）
// | 用法：php think msd:rank-snapshot [--week=2026-W47]
// | 定时：每周一 00:10（host crontab → docker exec crmeb-mer-test php think msd:rank-snapshot）
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaRankRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaRankSnapshot extends Command
{
    protected function configure()
    {
        $this->setName('msd:rank-snapshot')
            ->addOption('week', null, Option::VALUE_REQUIRED, 'ISO 周，如 2026-W47（默认本周）', '')
            ->setDescription('每食达：生成人气榜周快照（D-456）');
    }

    protected function execute(Input $input, Output $output)
    {
        $week = trim((string)$input->getOption('week'));
        $res = app()->make(MeishidaRankRepository::class)->build($week ?: null);
        $output->writeln(sprintf(
            'rank-snapshot %s (%s): product=%d shop=%d',
            $res['period_key'], $res['period_label'], $res['product'], $res['shop']
        ));
        return 0;
    }
}
