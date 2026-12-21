<?php
// +----------------------------------------------------------------------
// | 每食达 P1 T7：分润 v2 退款回冲命令（只对已有 v2 快照的订单；旧单不追溯）
// | 用法：
// |   php think msd:profit-refund-v2 --limit=100                   扫描成功退款单（refund_type 1/2）批量回冲
// |   php think msd:profit-refund-v2 --order=ID --refund=ID        指定退款单回冲（幂等，重复执行只冲一次）
// |   php think msd:profit-refund-v2 --detail=ORDERID             查看订单快照净额 + 冲正记录
// |   php think msd:profit-refund-v2 --status                     查看开关/冲正表状态
// | 开关：msd_profit_v2_enabled=0（默认）或冲正表未建 → 返回「未启用」，不写任何数据。
// | 旧单（无 v2 快照）不进入本命令，仍由旧命令 msd:profit-refund 保持原行为。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaProfitV2CalcRepository;
use app\common\repositories\meishida\ProfitRefundReversalRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaProfitRefundV2 extends Command
{
    protected function configure()
    {
        $this->setName('msd:profit-refund-v2')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次扫描退款单上限', 100)
            ->addOption('order', null, Option::VALUE_REQUIRED, '指定订单 ID（配合 --refund）', 0)
            ->addOption('refund', null, Option::VALUE_REQUIRED, '指定退款单 ID（配合 --order）', 0)
            ->addOption('detail', null, Option::VALUE_REQUIRED, '查看指定订单的快照净额与冲正记录', 0)
            ->addOption('status', null, Option::VALUE_NONE, '输出开关/冲正表状态')
            ->setDescription('每食达：分润 v2 退款回冲（按退款比例重算毛利池 + 逐主体冲正行，幂等）');
    }

    protected function execute(Input $input, Output $output)
    {
        $json = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;
        /** @var ProfitRefundReversalRepository $repo */
        $repo = app()->make(ProfitRefundReversalRepository::class);

        if ((bool)$input->getOption('status')) {
            $output->writeln(json_encode([
                'enabled' => $repo->enabled(),
                'switch_key' => MeishidaProfitV2CalcRepository::SWITCH_KEY,
                'table' => ProfitRefundReversalRepository::TABLE,
                'table_ready' => $repo->tableReady(),
            ], $json));
            return 0;
        }
        if (!$repo->enabled()) {
            $output->writeln(json_encode([
                'status' => 'disabled',
                'message' => '分润 v2 退款回冲未启用（开关 ' . MeishidaProfitV2CalcRepository::SWITCH_KEY
                    . '=0 或冲正表 ' . ProfitRefundReversalRepository::TABLE . ' 未建），未执行任何写入',
            ], $json));
            return 1;
        }
        $detailOrder = (int)$input->getOption('detail');
        if ($detailOrder > 0) {
            try {
                $output->writeln(json_encode($repo->detail($detailOrder), $json));
                return 0;
            } catch (\Throwable $e) {
                $output->writeln(json_encode(['status' => 'error', 'message' => $e->getMessage()], $json));
                return 2;
            }
        }
        $orderId = (int)$input->getOption('order');
        $refundId = (int)$input->getOption('refund');
        if ($orderId > 0 || $refundId > 0) {
            if ($orderId <= 0 || $refundId <= 0) {
                $output->writeln(json_encode(['status' => 'usage',
                    'message' => '--order 与 --refund 必须同时提供'], $json));
                return 2;
            }
            try {
                $one = $repo->reverseRefund($orderId, $refundId, ProfitRefundReversalRepository::SRC_COMMAND);
            } catch (\Throwable $e) {
                $output->writeln(json_encode(['status' => 'error', 'order_id' => $orderId,
                    'refund_order_id' => $refundId, 'message' => $e->getMessage()], $json));
                return 2;
            }
            $output->writeln(json_encode($one, $json));
            return 0;
        }
        $result = $repo->scan((int)$input->getOption('limit'), ProfitRefundReversalRepository::SRC_CRON);
        $output->writeln(json_encode($result, $json));
        return (int)($result['failed'] ?? 0) > 0 ? 2 : 0;
    }
}
