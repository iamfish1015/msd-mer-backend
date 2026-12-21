<?php
// +----------------------------------------------------------------------
// | 每食达：M1 奖励池解冻（替代已停用的旧周结）
// | 用法：php think msd:reward-unfreeze [--days=7] [--limit=500] [--dry-run]
// | 口径：待结算（status=0）且创建满 N 天 → 可用（status=1）
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

class MeishidaRewardUnfreeze extends Command
{
    protected function configure()
    {
        $this->setName('msd:reward-unfreeze')
            ->addOption('days', null, Option::VALUE_REQUIRED, '创建满 N 天后解冻', 7)
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次最多处理条数', 500)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只统计不写库')
            ->setDescription('每食达：推广奖励池解冻（待结算→可用）');
    }

    protected function execute(Input $input, Output $output)
    {
        $days = max(0, (int)$input->getOption('days'));
        $limit = max(1, min(5000, (int)$input->getOption('limit')));
        $dryRun = (bool)$input->getOption('dry-run');
        $until = date('Y-m-d H:i:s', time() - $days * 86400);

        $base = function () use ($until) {
            return Db::name('meishida_reward')->where('status', 0)->where('create_time', '<=', $until);
        };
        $count = (int)$base()->count();
        $sum = (float)$base()->sum('amount');

        $milestoneCount = (int)Db::name('meishida_visit_milestone')->where('status', 0)
            ->where('create_time', '<=', $until)->count();

        $result = [
            'days' => $days,
            'until' => $until,
            'dry_run' => $dryRun,
            'reward_pending' => $count,
            'reward_amount' => round($sum, 2),
            'milestone_pending' => $milestoneCount,
            'reward_unfrozen' => 0,
            'milestone_unfrozen' => 0,
        ];

        if (!$dryRun) {
            if ($count > 0) {
                $ids = $base()->order('reward_id asc')->limit($limit)->column('reward_id');
                if ($ids) {
                    $result['reward_unfrozen'] = (int)Db::name('meishida_reward')
                        ->whereIn('reward_id', $ids)->update([
                            'status' => 1, 'update_time' => date('Y-m-d H:i:s'),
                        ]);
                }
            }
            if ($milestoneCount > 0) {
                $result['milestone_unfrozen'] = (int)Db::name('meishida_visit_milestone')
                    ->where('status', 0)->where('create_time', '<=', $until)
                    ->limit($limit)->update([
                        'status' => 1,
                    ]);
            }
        }

        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return 0;
    }
}
