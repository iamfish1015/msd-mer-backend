<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员提成生成 + T+N 生效（cron 幂等）
// | 口径（设计 v2.0 §2.5）：确认收货 → 生成「待生效」提成 → 满 T+N 天 → 入独立钱包
// | 用法：
// |   php think msd:staff-commission-settle                  # 生成 + 生效（cron 推荐）
// |   php think msd:staff-commission-settle --no-activate    # 只生成，不生效
// |   php think msd:staff-commission-settle --no-generate    # 只生效
// |   php think msd:staff-commission-settle --order=123      # 算例复算（只算不写库）
// |   php think msd:staff-commission-settle --dry-run        # 只扫描/试算，不写库
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\StaffCommissionRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaStaffCommissionSettle extends Command
{
    protected function configure()
    {
        $this->setName('msd:staff-commission-settle')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次扫描订单上限（生成）/提成行上限（生效）', 200)
            ->addOption('mer', null, Option::VALUE_REQUIRED, '仅处理指定商户', 0)
            ->addOption('order', null, Option::VALUE_REQUIRED, '指定订单：默认只复算不写库；加 --apply 落库（幂等）', 0)
            ->addOption('apply', null, Option::VALUE_NONE, '配合 --order 使用：落库（幂等，人工补跑用）')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只扫描/试算，不写库')
            ->addOption('no-generate', null, Option::VALUE_NONE, '跳过「确认收货→生成提成」阶段')
            ->addOption('no-activate', null, Option::VALUE_NONE, '跳过「T+N 生效入钱包」阶段')
            ->setDescription('每食达：商户销售员提成生成 + T+N 生效');
    }

    protected function execute(Input $input, Output $output)
    {
        $repo = app()->make(StaffCommissionRepository::class);
        $orderId = (int)$input->getOption('order');
        if ($orderId > 0) {
            try {
                $preview = (bool)$input->getOption('apply')
                    ? $repo->generateForOrder($orderId)
                    : $repo->preview($orderId);
            } catch (\Throwable $e) {
                $output->writeln('复算失败：' . $e->getMessage());
                return 1;
            }
            $output->writeln(json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return 0;
        }

        $limit = (int)$input->getOption('limit');
        $merId = (int)$input->getOption('mer');
        $dryRun = (bool)$input->getOption('dry-run');
        $out = [];

        if (!$input->getOption('no-generate')) {
            $out['generate'] = $repo->generate([
                'limit' => $limit,
                'mer_id' => $merId,
                'dry_run' => $dryRun,
            ]);
        }
        if (!$dryRun && !$input->getOption('no-activate')) {
            $out['activate'] = $repo->activate(['mer_id' => $merId, 'limit' => max(500, $limit)]);
        }
        $out['config'] = $repo->config();
        $output->writeln(json_encode($out, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
