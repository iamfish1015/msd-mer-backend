<?php
// +----------------------------------------------------------------------
// | 每食达：VIP 线下保证金派生命令（D-473）
// | 用法：
// |   php think msd:vip-sync --all
// |   php think msd:vip-sync --id=5
// |   php think msd:vip-sync --id=5 --deposit-status=1 --deposit-amount=5000
// |   php think msd:vip-sync --id=5 --deposit-status=2 --deposit-amount=0 --remark="退还保证金"
// | 说明：门槛 cert_level>=2 且 已缴 且 金额>=5000；vip_source=2 手工行不覆盖。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MerchantVipRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaVipSync extends Command
{
    protected function configure()
    {
        $this->setName('msd:vip-sync')
            ->addOption('id', null, Option::VALUE_REQUIRED, '商家ID', 0)
            ->addOption('all', null, Option::VALUE_NONE, '全量派生（跳过手工行）')
            ->addOption('deposit-status', null, Option::VALUE_REQUIRED, '保证金状态 0未登记 1已缴 2已退（不传=只派生）', '')
            ->addOption('deposit-amount', null, Option::VALUE_REQUIRED, '保证金金额（元）', '')
            ->addOption('operator', null, Option::VALUE_REQUIRED, '操作人标识', 'cli')
            ->addOption('remark', null, Option::VALUE_REQUIRED, '备注', '')
            ->setDescription('每食达：VIP 线下保证金派生（D-473）');
    }

    protected function execute(Input $input, Output $output)
    {
        $repo = app()->make(MerchantVipRepository::class);
        $id = (int)$input->getOption('id');
        $operator = (string)($input->getOption('operator') ?: 'cli');
        $remark = (string)$input->getOption('remark');
        $depositStatus = $input->getOption('deposit-status');

        if ($input->getOption('all')) {
            $res = $repo->syncAll($operator);
            $output->writeln('sync total=' . $res['total'] . ' changed=' . $res['changed']);
            foreach ($res['items'] as $item) {
                $output->writeln('  mer_id=' . $item['mer_id'] . ' ' . $item['from'] . '->' . $item['to']);
            }
            return 0;
        }

        if ($id <= 0) {
            $output->writeln('usage: --all | --id=商家ID [--deposit-status=0|1|2 --deposit-amount=元] [--operator=cli] [--remark=备注]');
            return 1;
        }

        if ($depositStatus !== '' && $depositStatus !== null) {
            $amount = (float)($input->getOption('deposit-amount') !== '' ? $input->getOption('deposit-amount') : 0);
            $res = $repo->applyDeposit($id, (int)$depositStatus, $amount, $operator, $remark);
            $output->writeln('deposit mer_id=' . $id
                . ' status=' . $res['deposit']['deposit_status']
                . ' amount=' . $res['deposit']['deposit_amount']);
            $this->printDerive($output, $res['derive']);
            return 0;
        }

        $this->printDerive($output, $repo->derive($id, $operator, $remark));
        return 0;
    }

    private function printDerive(Output $output, array $res): void
    {
        if (!empty($res['changed'])) {
            $output->writeln('derive mer_id=' . $res['mer_id'] . ' vip ' . $res['from'] . '->' . $res['to']
                . ' source=' . $res['vip_source']);
        } else {
            $output->writeln('derive mer_id=' . $res['mer_id'] . ' changed=0 reason=' . ($res['reason'] ?? '-')
                . (isset($res['vip_flag']) ? ' vip_flag=' . $res['vip_flag'] : ''));
        }
    }
}
