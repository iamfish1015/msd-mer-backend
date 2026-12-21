<?php
// +----------------------------------------------------------------------
// | 每食达：join 入驻审核通过后拉取（O-58）
// | 用法：
// |   php think msd:merchant-apply-pull --dry-run --limit=20
// |   php think msd:merchant-apply-pull --id=9
// +----------------------------------------------------------------------

namespace app\command;

use app\common\services\meishida\MerchantApplyPullService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaMerchantApplyPull extends Command
{
    protected function configure()
    {
        $this->setName('msd:merchant-apply-pull')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次最多处理条数', 50)
            ->addOption('id', null, Option::VALUE_REQUIRED, '只处理指定 beta 申请 ID', 0)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只预览，不写库')
            ->setDescription('每食达：拉取 join 已通过入驻申请到小程序后台（O-58）');
    }

    protected function execute(Input $input, Output $output)
    {
        $options = [
            'limit' => (int)$input->getOption('limit'),
            'id' => (int)$input->getOption('id'),
            'dry_run' => (bool)$input->getOption('dry-run'),
        ];
        $result = app()->make(MerchantApplyPullService::class)->pull($options);
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return 0;
    }
}

