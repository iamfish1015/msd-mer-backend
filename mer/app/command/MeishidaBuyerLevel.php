<?php
// +----------------------------------------------------------------------
// | 每食达：采购商等级快照命令（D-475）
// | 用法：
// |   php think msd:buyer-level --uid=2
// |   php think msd:buyer-level --all
// |   php think msd:buyer-level --all --review     # 季度评审（满足降级条件 -1 级）
// | 说明：等级只给服务权益，不参与价格；分数口径见 BuyerLevelRepository 头注。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\BuyerLevelRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaBuyerLevel extends Command
{
    protected function configure()
    {
        $this->setName('msd:buyer-level')
            ->addOption('uid', null, Option::VALUE_REQUIRED, '买家 uid', 0)
            ->addOption('all', null, Option::VALUE_NONE, '全量刷新')
            ->addOption('review', null, Option::VALUE_NONE, '季度评审（取消率>15% 或纠纷≥2 降 1 级）')
            ->addOption('operator', null, Option::VALUE_REQUIRED, '操作人标识', 'cli')
            ->setDescription('每食达：采购商等级快照（D-475）');
    }

    protected function execute(Input $input, Output $output)
    {
        $repo = app()->make(BuyerLevelRepository::class);
        $operator = (string)($input->getOption('operator') ?: 'cli');
        $review = (bool)$input->getOption('review');

        if ($input->getOption('all')) {
            $res = $repo->syncAll($operator, $review);
            $output->writeln('sync total=' . $res['total'] . ' changed=' . $res['changed']
                . ' review=' . ($review ? 1 : 0));
            foreach ($res['items'] as $item) {
                $output->writeln('  uid=' . $item['uid'] . ' ' . $item['from_level'] . '->' . $item['level']
                    . ' score=' . $item['score'] . ' reason=' . $item['reason']);
            }
            return 0;
        }

        $uid = (int)$input->getOption('uid');
        if ($uid <= 0) {
            $output->writeln('usage: --uid=买家UID | --all [--review] [--operator=cli]');
            return 1;
        }

        $res = $repo->refresh($uid, $operator, $review);
        $output->writeln('buyer uid=' . $res['uid']
            . ' score=' . $res['score']
            . ' level=' . $res['level'] . '(' . $res['level_name'] . ')'
            . ' ' . $res['from_level'] . '->' . $res['level']
            . ' changed=' . ($res['changed'] ? 1 : 0)
            . ' review=' . ($res['review'] ? 1 : 0));
        $b = $res['breakdown'];
        $output->writeln('  breakdown cert=' . $b['cert'] . ' pref=' . $b['pref'] . ' purchase=' . $b['purchase']
            . ' fulfill=' . $b['fulfill'] . ' repurchase=' . $b['repurchase']);
        $output->writeln('  purchase=' . $res['total_purchase'] . ' paid_orders=' . $res['paid_orders']
            . ' cancel_rate=' . $res['cancel_rate'] . '% reason=' . $res['reason']);
        return 0;
    }
}
