<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员提成退款冲正（cron 幂等）
// | 口径（设计 v2.0 §2.8）：
// |   未生效退款 → 按比例重算/作废，不产生负数；
// |   已生效退款 → 冲正 + 钱包扣回（允许转负=待扣回）；
// |   幂等键：staff_commission.refunded_ratio（累计退款比例进度）+ last_refund_id。
// | 用法：php think msd:staff-commission-reverse [--limit=200]
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\StaffCommissionRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaStaffCommissionReverse extends Command
{
    protected function configure()
    {
        $this->setName('msd:staff-commission-reverse')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次扫描退款单数', 200)
            ->setDescription('每食达：商户销售员提成退款冲正（幂等）');
    }

    protected function execute(Input $input, Output $output)
    {
        $result = app()->make(StaffCommissionRepository::class)
            ->applyRefunds(['limit' => (int)$input->getOption('limit')]);
        $output->writeln('staff-commission-reverse ' . json_encode($result, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
