<?php
// +----------------------------------------------------------------------
// | 每食达：两段式协商超时关单命令（D-405）
// | 用法：php think msd:order-timeout [--hours=48] [--limit=200] [--dry-run]
// | 定时：每 10 分钟（host crontab → docker exec crmeb-mer php think msd:order-timeout）
// | 口径（2026-12-13 对齐）：
// |   本命令只处理两段式协商阶段 1/2（待卖家定价 / 待买家确认），48h 未推进即关单，
// |   回滚库存+退回积分+系统状态日志；
// |   阶段 0/3（支付等待窗口）由 msd:order-auto-cancel --minutes=30 负责（未支付 30 分钟关单），
// |   两者阶段集合互斥（MeishidaOrderRepository::TIMEOUT_STAGES），不会重复关单。
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\repositories\meishida\MeishidaOrderRepository;

class MeishidaOrderTimeout extends Command
{
    protected function configure()
    {
        $this->setName('msd:order-timeout')
            ->addOption('hours', null, Option::VALUE_REQUIRED, '协商超时小时数（默认 48，测试可传 0）', 48)
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次处理上限', 200)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只扫描不执行')
            ->setDescription('每食达：两段式协商（待定价/待确认）超时关单（支付等待超时见 msd:order-auto-cancel）');
    }

    protected function execute(Input $input, Output $output)
    {
        $hours = (int)$input->getOption('hours');
        $limit = (int)$input->getOption('limit');
        $dry = (bool)$input->getOption('dry-run');
        $repo = app()->make(MeishidaOrderRepository::class);

        if ($dry) {
            $deadline = time() - max(0, $hours) * 3600;
            $count = \think\facade\Db::name('store_group_order')
                ->where('paid', 0)->where('is_del', 0)
                ->whereIn('msd_trade_stage', MeishidaOrderRepository::TIMEOUT_STAGES)
                ->where('msd_stage_time', '>', 0)->where('msd_stage_time', '<=', $deadline)
                ->count();
            $output->writeln('dry-run: stages=' . implode(',', MeishidaOrderRepository::TIMEOUT_STAGES)
                . ' would cancel ' . $count . ' group order(s), hours=' . $hours);
            return 0;
        }

        $res = $repo->cancelTimeoutOrders($hours, $limit);
        $output->writeln('scanned=' . $res['scanned'] . ' canceled=' . count($res['canceled'])
            . ' failed=' . count($res['failed']) . ' hours=' . $hours
            . ' stages=' . implode(',', MeishidaOrderRepository::TIMEOUT_STAGES));
        if ($res['canceled']) $output->writeln('canceled_ids=' . implode(',', $res['canceled']));
        foreach ($res['failed'] as $f) {
            $output->writeln('FAILED group=' . $f[0] . ' msg=' . $f[1]);
        }
        return 0;
    }
}
