<?php
// +----------------------------------------------------------------------
// | 每食达：商家认证审核命令（A2/D-428）
// | 用法：
// |   php think msd:merchant-cert --id=1 --status=1
// |   php think msd:merchant-cert --id=1 --status=2 --fail="许可证不清晰"
// | 说明：通过时只升不降，同步 merchant_ext（cert_level/cert_verified_at/
// |       site_verified/subject_type）；vip_flag 不自动改。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MerchantCertRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaMerchantCert extends Command
{
    protected function configure()
    {
        $this->setName('msd:merchant-cert')
            ->addOption('id', null, Option::VALUE_REQUIRED, '认证申请ID', 0)
            ->addOption('status', null, Option::VALUE_REQUIRED, '1通过 2驳回', 0)
            ->addOption('fail', null, Option::VALUE_REQUIRED, '驳回原因', '')
            ->addOption('auditor', null, Option::VALUE_REQUIRED, '审核人标识', 'cli')
            ->setDescription('每食达：商家认证审核（A2）');
    }

    protected function execute(Input $input, Output $output)
    {
        $id = (int)$input->getOption('id');
        $status = (int)$input->getOption('status');
        $auditor = (string)($input->getOption('auditor') ?: 'cli');
        if ($id <= 0 || !in_array($status, [1, 2], true)) {
            $output->writeln('usage: --id=认证申请ID --status=1|2 [--fail=原因] [--auditor=cli]');
            return 1;
        }
        $repo = app()->make(MerchantCertRepository::class);
        if ($status === 1) {
            $res = $repo->approve($id, $auditor);
            $output->writeln('approved cert=' . $res['cert_id'] . ' mer_id=' . $res['mer_id']
                . ' cert_level=' . $res['cert_level'] . ' site_verified=' . $res['site_verified']);
        } else {
            $res = $repo->reject($id, (string)$input->getOption('fail'), $auditor);
            $output->writeln('rejected cert=' . $res['cert_id'] . ' mer_id=' . $res['mer_id']);
        }
        return 0;
    }
}
