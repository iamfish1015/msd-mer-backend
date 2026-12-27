<?php
// +----------------------------------------------------------------------
// | 每食达 P1：退款冲正（未结算置冲正；已结算生成下批负项）
// | 用法：php think msd:profit-refund [--limit=100]
// | P1 T7 路由（2026-12-14）：
// |   - 开关 msd_profit_v2_enabled=1 时，先跑 v2 退款回冲（只处理已有 v2 快照的订单：按退款比例重算 +
// |     逐主体冲正行，见 ProfitRefundReversalRepository），再跑下方旧整单逻辑（旧逻辑已跳过 v2 快照单）；
// |   - 开关关闭（默认，生产无配置行）：输出与改造前逐字节一致（仅旧整单逻辑，不触碰 v2 任何表/字段）。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaProfitV2CalcRepository;
use app\common\repositories\meishida\ProfitCalcRepository;
use app\common\repositories\meishida\ProfitLineRules;
use app\common\repositories\meishida\ProfitRefundReversalRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaProfitRefund extends Command
{
    protected function configure()
    {
        $this->setName('msd:profit-refund')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次最多处理退款单数', 100)
            ->setDescription('每食达：退款冲正（已结算生成下批负项；v2 快照单按退款比例回冲）');
    }

    protected function execute(Input $input, Output $output)
    {
        $limit = (int)$input->getOption('limit');
        $out = [];

        // P1 T7：v2 退款回冲（开关=1 且冲正表已建才执行；关闭时零写入、零输出变化）
        $v2Enabled = false;
        try {
            $v2Enabled = app()->make(MeishidaProfitV2CalcRepository::class)->enabled();
        } catch (\Throwable $e) {
            $v2Enabled = false;
        }
        if ($v2Enabled) {
            try {
                $out['v2'] = app()->make(ProfitRefundReversalRepository::class)
                    ->scan($limit, ProfitRefundReversalRepository::SRC_CRON);
            } catch (\Throwable $e) {
                $out['v2_error'] = $e->getMessage();
            }
        } else {
            // 两线快照（calc_version='lines'）：profit.v4_enabled=1 时同样由退款回冲类按 distribute_json.items 逐行等比例回冲
            $linesEnabled = false;
            try {
                $linesEnabled = (bool)ProfitLineRules::cfg('v4_enabled', false);
            } catch (\Throwable $e) {
                $linesEnabled = false;
            }
            if ($linesEnabled) {
                try {
                    $out['lines'] = app()->make(ProfitRefundReversalRepository::class)
                        ->scan($limit, ProfitRefundReversalRepository::SRC_CRON);
                } catch (\Throwable $e) {
                    $out['lines_error'] = $e->getMessage();
                }
            }
        }

        // 旧整单逻辑：保持原行为（v2 快照单已在 ProfitCalcRepository::reverse 内跳过）
        $out = $out + app()->make(ProfitCalcRepository::class)->reverse($limit);
        $output->writeln(json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return 0;
    }
}
