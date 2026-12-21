<?php
// +----------------------------------------------------------------------
// | 每食达 P2-3：团购 T+6 结算（到期结算单 status 0 → 1）
// | 用法：php think msd:groupbuy-settle [--limit=200]
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\GroupBuyRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaGroupBuySettle extends Command
{
    protected function configure()
    {
        $this->setName('msd:groupbuy-settle')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次处理上限', 200)
            ->setDescription('每食达：团购差价/分润 T+6 到期结算');
    }

    protected function execute(Input $input, Output $output)
    {
        $result = app()->make(GroupBuyRepository::class)->settleDue((int)$input->getOption('limit'));
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
