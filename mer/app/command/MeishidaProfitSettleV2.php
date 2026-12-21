<?php
// +----------------------------------------------------------------------
// | 每食达 P1：分润 v2 引擎命令（T4/T5）
// | 用法：
// |   php think msd:profit-settle-v2 --order=ID            只算不写库（输出快照明细 JSON）
// |   php think msd:profit-settle-v2 --order=ID --apply    计算并落库（幂等，同一单只落一份）
// |   php think msd:profit-settle-v2 --order=ID --apply --stage=lock  锁毛利阶段落库（cost_locked=1）
// |   php think msd:profit-settle-v2 --group=ID           组单支付成功：逐子单落库
// |   php think msd:profit-settle-v2 --replay=ID          用快照规则副本回放并与快照比对
// |   php think msd:profit-settle-v2 --detail=ID          查看订单快照详情（主行+明细+闭合）
// |   php think msd:profit-settle-v2 --status             查看开关/规则集/配置状态
// | 开关：msd_profit_v2_enabled=0（默认）时命令返回「未启用」，不写任何数据。
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\repositories\meishida\MeishidaProfitV2CalcRepository;
use app\common\repositories\meishida\ProfitSnapshotRepository;

class MeishidaProfitSettleV2 extends Command
{
    protected function configure()
    {
        $this->setName('msd:profit-settle-v2')
            ->addOption('order', null, Option::VALUE_REQUIRED, '仅处理指定订单（默认只算不写库）', 0)
            ->addOption('group', null, Option::VALUE_REQUIRED, '组单 ID：逐子单落库', 0)
            ->addOption('apply', null, Option::VALUE_NONE, '配合 --order 使用：计算并落库（幂等）')
            ->addOption('stage', null, Option::VALUE_REQUIRED, '落库阶段：pay=支付预快照（默认）/lock=锁毛利', 'pay')
            ->addOption('replay', null, Option::VALUE_REQUIRED, '回放指定订单的快照（不读当前规则表）', 0)
            ->addOption('detail', null, Option::VALUE_REQUIRED, '查看指定订单的快照详情', 0)
            ->addOption('status', null, Option::VALUE_NONE, '输出开关/配置/规则集状态')
            ->setDescription('每食达：分润 v2 引擎（三段分配/双身份取高/余额回商户/快照幂等）');
    }

    protected function execute(Input $input, Output $output)
    {
        $engine = app()->make(MeishidaProfitV2CalcRepository::class);
        $snapshot = app()->make(ProfitSnapshotRepository::class);
        $json = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;

        try {
            // 只读状态：开关关闭也可查
            if ((bool)$input->getOption('status')) {
                $out = [
                    'enabled' => $engine->enabled(),
                    'switch_key' => MeishidaProfitV2CalcRepository::SWITCH_KEY,
                    'calc_version' => MeishidaProfitV2CalcRepository::CALC_VERSION,
                    'segment_config' => $engine->segmentConfig(),
                ];
                try {
                    $out['rule_sets'] = \think\facade\Db::name('meishida_profit_rule_set')
                        ->field('set_id,set_name,scope_type,scope_id,version,status,effective_from,effective_to')
                        ->order('set_id asc')->select()->toArray();
                } catch (\Throwable $e) {
                    $out['rule_sets'] = [];
                }
                $output->writeln(json_encode($out, $json));
                return 0;
            }

            $replayOrder = (int)$input->getOption('replay');
            if ($replayOrder > 0) {
                $result = $snapshot->replay($replayOrder);
                $output->writeln(json_encode($result, $json));
                return $result['match'] ? 0 : 2;
            }

            $detailOrder = (int)$input->getOption('detail');
            if ($detailOrder > 0) {
                $output->writeln(json_encode($snapshot->detail($detailOrder), $json));
                return 0;
            }

            if (!$engine->enabled()) {
                $output->writeln(json_encode([
                    'status' => 'disabled',
                    'message' => '分润 P1 引擎未启用（配置项 ' . MeishidaProfitV2CalcRepository::SWITCH_KEY . '=0），未执行任何计算/写入',
                ], $json));
                return 1;
            }

            $groupId = (int)$input->getOption('group');
            if ($groupId > 0) {
                $result = $engine->settleGroupOrder($groupId, (string)$input->getOption('stage'));
                unset($result['calc']);
                $output->writeln(json_encode($result, $json));
                return empty($result['errors']) ? 0 : 1;
            }

            $orderId = (int)$input->getOption('order');
            if ($orderId <= 0) {
                $output->writeln('用法：--order=ID [--apply] | --group=ID | --replay=ID | --detail=ID | --status');
                return 1;
            }

            $apply = (bool)$input->getOption('apply');
            $stage = (string)$input->getOption('stage');
            $one = $engine->settleOrder($orderId, $stage, !$apply);
            if (!$apply) {
                // 只算不写库：输出完整计算明细（算例/验收用）
                $output->writeln(json_encode([
                    'order_id' => $one['order_id'],
                    'status' => $one['status'],
                    'calc' => $one['calc'],
                ], $json));
                return 0;
            }
            unset($one['calc']);
            $output->writeln(json_encode($one, $json));
            return 0;
        } catch (\Throwable $e) {
            $output->writeln(json_encode([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], $json));
            return 1;
        }
    }
}
