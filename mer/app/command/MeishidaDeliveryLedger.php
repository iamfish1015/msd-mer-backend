<?php
// +----------------------------------------------------------------------
// | 每食达 5.3：配送台账生成
// | 用法：
// |   php think msd:delivery-ledger [--date=2026-12-05] [--dry-run]
// |   php think msd:delivery-ledger --statements --start=2026-12-01 --end=2026-12-07 [--dry-run]
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\DeliveryLedgerRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaDeliveryLedger extends Command
{
    protected function configure()
    {
        $this->setName('msd:delivery-ledger')
            ->addOption('date', null, Option::VALUE_REQUIRED, '批次取货日期，默认今天', '')
            ->addOption('statements', null, Option::VALUE_NONE, '生成自然周对账单')
            ->addOption('start', null, Option::VALUE_REQUIRED, '对账单开始日期', '')
            ->addOption('end', null, Option::VALUE_REQUIRED, '对账单结束日期', '')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只统计不写库')
            ->setDescription('每食达：同城配送批次/邮政对账单生成');
    }

    protected function execute(Input $input, Output $output)
    {
        $repo = app()->make(DeliveryLedgerRepository::class);
        $dryRun = (bool)$input->getOption('dry-run');
        if ($input->getOption('statements')) {
            $result = $repo->generateStatements(
                (string)$input->getOption('start'),
                (string)$input->getOption('end'),
                $dryRun
            );
        } else {
            $result = $repo->generate((string)$input->getOption('date'), $dryRun);
        }
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return 0;
    }
}
