<?php
// +----------------------------------------------------------------------
// | 每食达二开：G8 会员方案/月包/过期（D-527）
// | php think msd:member --seed
// | php think msd:member --coupon --sync
// | php think msd:member --clean
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaMemberRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaMember extends Command
{
    protected function configure()
    {
        $this->setName('msd:member')
            ->addOption('seed', null, Option::VALUE_NONE, '创建/更新买家与商家会员方案')
            ->addOption('coupon', null, Option::VALUE_NONE, '补发当月会员月包券')
            ->addOption('sync', null, Option::VALUE_NONE, '标记过期会员')
            ->addOption('clean', null, Option::VALUE_NONE, '清理测试会员/权益流水/月包券')
            ->setDescription('每食达 G8 会员方案/月包/过期');
    }

    protected function execute(Input $input, Output $output)
    {
        $repo = app()->make(MeishidaMemberRepository::class);
        $ret = [];
        if ($input->getOption('seed')) $ret['plans'] = $repo->seedPlans();
        if ($input->getOption('coupon')) $ret['coupon'] = $repo->issueMonthlyCoupons();
        if ($input->getOption('sync')) $ret['expire'] = $repo->syncExpire();
        if ($input->getOption('clean')) $ret['clean'] = $repo->clean();
        if (!$ret) {
            $output->writeln('用法：--seed / --coupon / --sync / --clean（可组合）');
            return 0;
        }
        $output->writeln(json_encode($ret, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
