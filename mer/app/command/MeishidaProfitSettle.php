<?php
// +----------------------------------------------------------------------
// | 每食达：订单利润快照结算（阶段2 分润，候选C 已拍板）
// | 用法：php think msd:profit-settle [--limit=200] [--mer=0] [--dry-run] [--order=ID [--apply]]
// |   --order=ID        只算该单并输出明细（不写库）
// |   --order=ID --apply 落库该单（幂等；人工补跑/点火验证用）
// | 幂等：biz_key=o:订单ID；重复执行不重复入账
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\repositories\meishida\ProfitCalcRepository;
use think\facade\Db;

class MeishidaProfitSettle extends Command
{
    protected function configure()
    {
        $this->setName('msd:profit-settle')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次处理上限', 200)
            ->addOption('mer', null, Option::VALUE_REQUIRED, '仅处理指定商户', 0)
            ->addOption('order', null, Option::VALUE_REQUIRED, '仅计算指定订单（不写库，输出明细）', 0)
            ->addOption('apply', null, Option::VALUE_NONE, '配合 --order 使用：落库（默认只算不写库）')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只计算不写库')
            ->setDescription('每食达：订单利润快照结算（阶段2 分润）');
    }

    protected function execute(Input $input, Output $output)
    {
        $repo = app()->make(ProfitCalcRepository::class);
        $orderId = (int)$input->getOption('order');

        if ($orderId > 0) {
            if ((bool)$input->getOption('apply')) {
                try {
                    $one = $repo->settleOne($orderId);
                } catch (\Throwable $e) {
                    $output->writeln('落库失败：' . $e->getMessage());
                    return 1;
                }
                unset($one['calc']);
                $output->writeln(json_encode($one, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                return 0;
            }
            $order = Db::name('store_order')->where('order_id', $orderId)->find();
            if (!$order) { $output->writeln('订单不存在：' . $orderId); return 1; }
            $calc = $repo->calcOrder($order);
            $output->writeln(json_encode($calc, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return 0;
        }

        $result = $repo->settle(
            (int)$input->getOption('limit'),
            (int)$input->getOption('mer'),
            (bool)$input->getOption('dry-run')
        );
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
