<?php
// +----------------------------------------------------------------------
// | 每食达 · 月度分润结算单自动生成（每月 1 日 00:05 跑上月）
// | 命令：php think msd:settle-bill-monthly [--month=YYYY-MM] [--dry-run]
// | 幂等：同 (period, mer_id, line_type) 只生成一次；重复跑返回 reused
// | 口径：见 app\common\repositories\meishida\SettleBillRepository 头注释
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\SettleBillRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaSettleBillMonthly extends Command
{
    protected function configure()
    {
        $this->setName('msd:settle-bill-monthly')
            ->addOption('month', null, Option::VALUE_OPTIONAL, '结算月份 YYYY-MM（缺省=上一个月）', '')
            ->addOption('dry-run', null, Option::VALUE_NONE, '预演：只算不写')
            ->setDescription('每食达：月度分润结算单生成（商户×月×线；每月1日跑上月）');
    }

    protected function execute(Input $input, Output $output)
    {
        $month = trim((string)$input->getOption('month'));
        $dryRun = (bool)$input->getOption('dry-run');
        /** @var SettleBillRepository $repo */
        $repo = app()->make(SettleBillRepository::class);
        $res = $repo->generate([
            'month' => $month,
            'dry_run' => $dryRun,
            'remark' => 'cron msd:settle-bill-monthly',
        ], [
            'admin' => ['account' => '系统（月结定时任务）'],
            'operator_id' => 0,
            'operator_type' => 'system',
        ]);
        if (empty($res['ok'])) {
            $output->error('[msd:settle-bill-monthly] FAIL ' . $res['code'] . ' ' . $res['msg']);
            return 1;
        }
        $d = (array)$res['data'];
        $output->writeln(sprintf(
            '[msd:settle-bill-monthly] month=%s dry_run=%s source_rows=%d created=%d reused=%d errors=%d',
            (string)$d['period'],
            $dryRun ? '1' : '0',
            (int)$d['source_rows'],
            (int)$d['created_count'],
            (int)$d['reused_count'],
            count((array)$d['errors'])
        ));
        foreach ((array)$d['created'] as $b) {
            $output->writeln(sprintf(
                '  + %s mer=%d(%s) line=%d orders=%d gross=%s reversal=%s net=%s',
                (string)$b['bill_no'],
                (int)$b['mer_id'],
                (string)$b['mer_name'],
                (int)$b['line_type'],
                (int)$b['order_count'],
                (string)$b['gross_amount'],
                (string)$b['reversal_amount'],
                (string)$b['net_amount']
            ));
        }
        return 0;
    }
}
