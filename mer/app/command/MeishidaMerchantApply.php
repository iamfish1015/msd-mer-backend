<?php
// +----------------------------------------------------------------------
// | 每食达：商家入驻审核命令（D-426 B5）
// | 用法：
// |   php think msd:merchant-apply --id=1 --status=1
// |   php think msd:merchant-apply --id=1 --status=2 --fail="资质不清晰"
// |   php think msd:merchant-apply --seed-uid=3 --mer-name="测试商户" --phone=13900000001
// | 说明：通过时 createMerchant 使用随机密码，不发送原生弱密码短信
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MerchantApplyRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaMerchantApply extends Command
{
    protected function configure()
    {
        $this->setName('msd:merchant-apply')
            ->addOption('id', null, Option::VALUE_REQUIRED, '申请ID', 0)
            ->addOption('status', null, Option::VALUE_REQUIRED, '1通过 2驳回', 0)
            ->addOption('fail', null, Option::VALUE_REQUIRED, '驳回原因', '')
            ->addOption('seed-uid', null, Option::VALUE_REQUIRED, '测试用：为 uid 创建一条申请', 0)
            ->addOption('mer-name', null, Option::VALUE_REQUIRED, '测试用：商户名称', '')
            ->addOption('phone', null, Option::VALUE_REQUIRED, '测试用：手机号', '')
            ->setDescription('每食达：商家入驻审核（B5）');
    }

    protected function execute(Input $input, Output $output)
    {
        $repo = app()->make(MerchantApplyRepository::class);
        $seedUid = (int)$input->getOption('seed-uid');
        if ($seedUid > 0) {
            $stamp = time();
            $payload = [
                'phone' => (string)($input->getOption('phone') ?: '139' . substr((string)$stamp, -8)),
                'mer_name' => (string)($input->getOption('mer-name') ?: 'B5测试商户' . $stamp),
                'name' => 'B5测试联系人',
                'images' => ['https://test.mer.simadongpin.com/uploads/meishida/305.jpg'],
                'merchant_category_id' => 1,
                'mer_type_id' => 1,
                'subject_type' => 2,
                'apply_level' => 1,
                'license_no' => 'TEST' . $stamp,
                'address' => '南宁市青秀区测试地址',
                'docs' => ['license' => 'https://test.mer.simadongpin.com/uploads/meishida/305.jpg'],
                'remark' => 'B5 CLI 测试',
            ];
            $res = $repo->create($seedUid, $payload);
            $output->writeln('seeded=' . $res['mer_intention_id'] . ' uid=' . $seedUid);
            return 0;
        }

        $id = (int)$input->getOption('id');
        $status = (int)$input->getOption('status');
        if ($id <= 0 || !in_array($status, [1, 2], true)) {
            $output->writeln('usage: --id=申请ID --status=1|2 [--fail=原因]');
            return 1;
        }
        if ($status === 1) {
            $res = $repo->approve($id);
            $output->writeln('approved intention=' . $res['mer_intention_id'] . ' mer_id=' . $res['mer_id']);
        } else {
            $res = $repo->reject($id, (string)$input->getOption('fail'));
            $output->writeln('rejected intention=' . $res['mer_intention_id']);
        }
        return 0;
    }
}
