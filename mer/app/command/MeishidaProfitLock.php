<?php
// +----------------------------------------------------------------------
// | 每食达 P1 T6：锁毛利命令（支付预快照=预估 → 发货锁毛利=确定，成本口径定稿）
// | 用法：
// |   php think msd:profit-lock --order=ID            只算不写库（输出锁毛利前后对比）
// |   php think msd:profit-lock --order=ID --apply    重算并锁定（cost_locked=1 / cost_version+1）
// |   php think msd:profit-lock --scan=200 --apply    扫描「已发货(status>=1) 且未锁毛利」的 v2 快照单批量锁
// |   php think msd:profit-lock --status              查看开关/成本参数状态
// | 开关：msd_profit_v2_enabled=0（默认）时命令返回「未启用」，不写任何数据。
// | 规则：成本缺失（profit.cost_required=1 且供货成本/成本模块/订单级成本均为 0）→ 拒绝锁毛利 + cost_missing 告警；
// |       已发生退款冲正行 / 已锁毛利 → 跳过；成本由 OrderCostDetailRepository（商户录入/平台代录）提供。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaCommissionConfigRepository;
use app\common\repositories\meishida\MeishidaProfitV2CalcRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaProfitLock extends Command
{
    protected function configure()
    {
        $this->setName('msd:profit-lock')
            ->addOption('order', null, Option::VALUE_REQUIRED, '锁指定订单（默认只算不写库）', 0)
            ->addOption('apply', null, Option::VALUE_NONE, '配合 --order/--scan：落库锁毛利（幂等）')
            ->addOption('scan', null, Option::VALUE_REQUIRED, '扫描已发货且未锁毛利的 v2 快照单批量锁（单次上限）', 0)
            ->addOption('status', null, Option::VALUE_NONE, '输出开关/成本参数状态')
            ->setDescription('每食达：锁毛利（订单级成本接线 → 毛利池确定）');
    }

    protected function execute(Input $input, Output $output)
    {
        $json = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;
        $engine = app()->make(MeishidaProfitV2CalcRepository::class);

        if ((bool)$input->getOption('status')) {
            $cfg = app()->make(MeishidaCommissionConfigRepository::class);
            $output->writeln(json_encode([
                'enabled' => $engine->enabled(),
                'switch_key' => MeishidaProfitV2CalcRepository::SWITCH_KEY,
                'cost_required' => $cfg->getBool('profit.cost_required', true),
                'lock_on_delivery' => $cfg->getBool('profit.lock_on_delivery', true),
            ], $json));
            return 0;
        }
        if (!$engine->enabled()) {
            $output->writeln(json_encode([
                'status' => 'disabled',
                'message' => '分润 P1 引擎未启用（配置项 ' . MeishidaProfitV2CalcRepository::SWITCH_KEY . '=0），未执行任何计算/写入',
            ], $json));
            return 1;
        }
        $apply = (bool)$input->getOption('apply');
        $orderId = (int)$input->getOption('order');
        if ($orderId > 0) {
            try {
                $result = $this->lockOne($orderId, $apply, $engine);
            } catch (\Throwable $e) {
                $output->writeln(json_encode(['order_id' => $orderId, 'status' => 'error',
                    'message' => $e->getMessage()], $json));
                return 2;
            }
            $output->writeln(json_encode($result, $json));
            return in_array($result['status'], ['skipped', 'locked', 'dry_run', 'out_of_scope'], true) ? 0 : 2;
        }
        $scan = (int)$input->getOption('scan');
        if ($scan <= 0) {
            $output->writeln(json_encode(['status' => 'usage', 'message' => '请使用 --order=ID 或 --scan=N'], $json));
            return 2;
        }
        $orders = \think\facade\Db::name('store_order')->alias('o')
            ->join('meishida_order_profit p', 'p.biz_key = CONCAT(\'o:\', o.order_id)')
            ->where('o.status', '>=', 1)->where('o.paid', 1)->where('o.is_del', 0)
            ->where('p.calc_version', MeishidaProfitV2CalcRepository::CALC_VERSION)
            ->where('p.cost_locked', 0)
            ->field('o.order_id')->order('o.order_id asc')->limit($scan)->select()->toArray();
        $orders = array_map('intval', array_column($orders, 'order_id'));
        $out = ['scanned' => count($orders), 'locked' => 0, 'skipped' => 0, 'failed' => 0, 'samples' => [], 'errors' => []];
        foreach ($orders as $id) {
            try {
                $one = $this->lockOne((int)$id, $apply, $engine);
                if (($one['status'] ?? '') === 'locked') {
                    $out['locked']++;
                    if (count($out['samples']) < 5) $out['samples'][] = $one;
                } elseif (($one['status'] ?? '') === 'dry_run') {
                    $out['skipped']++;
                    if (count($out['samples']) < 5) $out['samples'][] = $one;
                } else {
                    $out['skipped']++;
                }
            } catch (\Throwable $e) {
                $out['failed']++;
                if (count($out['errors']) < 5) $out['errors'][] = $id . ': ' . $e->getMessage();
            }
        }
        $output->writeln(json_encode($out, $json));
        return ($out['failed'] ?? 0) > 0 ? 2 : 0;
    }

    private function lockOne(int $orderId, bool $apply, MeishidaProfitV2CalcRepository $engine): array
    {
        $order = \think\facade\Db::name('store_order')->where('order_id', $orderId)->find();
        if (!$order) return ['order_id' => $orderId, 'status' => 'skipped', 'reason' => 'order_not_found'];
        if (!$apply) {
            $calc = $engine->calculate($order);
            $snap = \think\facade\Db::name('meishida_order_profit')->where('biz_key', 'o:' . $orderId)->find();
            return [
                'order_id' => $orderId,
                'status' => 'dry_run',
                'order_status' => (int)$order['status'],
                'snapshot_profit' => $snap ? round((float)$snap['profit_amount'], 2) : null,
                'calc' => [
                    'settle_amount' => round((float)$calc['settle_amount'], 2),
                    'cost_amount' => round((float)$calc['cost_amount'], 2),
                    'cost_module_amount' => round((float)$calc['cost_module_amount'], 2),
                    'order_cost_amount' => round((float)$calc['order_cost_amount'], 2),
                    'profit_amount' => round((float)$calc['profit_amount'], 2),
                    'segment' => $calc['segment'],
                    'items' => $calc['items'],
                ],
            ];
        }
        return $engine->settleOrder($orderId, 'lock');
    }
}
