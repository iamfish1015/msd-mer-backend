<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：结算/演练命令
// | 用法：
// |   php think msd:profit-line-settle --status                 开关/模式/快照状态
// |   php think msd:profit-line-settle --order=ID              只算不写库（输出快照明细）
// |   php think msd:profit-line-settle --order=ID --apply      计算并落库（幂等）
// |   php think msd:profit-line-settle --group=ID              组单：逐子单落库
// |   php think msd:profit-line-settle --detail=ID             查看订单快照详情
// |   php think msd:profit-line-settle --expire-now            惰性过期（待商户确认超时→已过期）
// | 开关：profit.v4_enabled=0 时 --order/--group 不写库（返回 disabled）；--status 只读可用
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\repositories\meishida\ProfitLineChangeRepository;
use app\common\repositories\meishida\ProfitLineOrderSettle;
use app\common\repositories\meishida\ProfitLineRepository;

class MeishidaProfitLineSettle extends Command
{
    protected function configure()
    {
        $this->setName('msd:profit-line-settle')
            ->addOption('status', null, Option::VALUE_NONE, '查看开关/模式/快照状态（只读）')
            ->addOption('order', null, Option::VALUE_REQUIRED, '订单ID（默认只算不写库；配合 --apply 落库）', 0)
            ->addOption('apply', null, Option::VALUE_NONE, '落库（幂等）')
            ->addOption('group', null, Option::VALUE_REQUIRED, '组单ID：逐子单落库', 0)
            ->addOption('detail', null, Option::VALUE_REQUIRED, '查看订单快照详情', 0)
            ->addOption('expire-now', null, Option::VALUE_NONE, '执行待确认过期清理（可定时）')
            ->setDescription('每食达 V4.1：合作线/自然单/旧规则订单分润结算与快照（幂等、不追溯）');
    }

    protected function execute(Input $input, Output $output)
    {
        $json = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;
        try {
            $settle = app()->make(ProfitLineOrderSettle::class);
            if ((bool)$input->getOption('status')) {
                $output->writeln(json_encode($settle->status(), $json));
                return 0;
            }
            if ((bool)$input->getOption('expire-now')) {
                $n = app()->make(ProfitLineChangeRepository::class)->expireStale();
                $output->writeln(json_encode(['expired' => $n], $json));
                return 0;
            }
            $detailOrder = (int)$input->getOption('detail');
            if ($detailOrder > 0) {
                $output->writeln(json_encode($settle->detail($detailOrder), $json));
                return 0;
            }
            $groupId = (int)$input->getOption('group');
            if ($groupId > 0) {
                $r = $settle->settleGroupOrder($groupId);
                $output->writeln(json_encode($r, $json));
                return empty($r['errors']) ? 0 : 1;
            }
            $orderId = (int)$input->getOption('order');
            if ($orderId <= 0) {
                $output->writeln('用法：--status | --order=ID [--apply] | --group=ID | --detail=ID | --expire-now');
                return 1;
            }
            $apply = (bool)$input->getOption('apply');
            if (!$apply) {
                // 只算不写库：按当前生效态计算（演练/对拍；不落库）
                $r = $settle->settleOrder($orderId, ['force' => true, 'dry_run' => true]);
                $output->writeln(json_encode($r, $json));
                return 0;
            }
            $r = $settle->settleOrder($orderId);
            $output->writeln(json_encode($r, $json));
            return 0;
        } catch (\Throwable $e) {
            $output->writeln(json_encode(['status' => 'error', 'message' => $e->getMessage()], $json));
            return 1;
        }
    }
}
