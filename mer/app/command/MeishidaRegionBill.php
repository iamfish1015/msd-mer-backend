<?php
// +----------------------------------------------------------------------
// | 每食达：区域合伙人月度服务费账单自动生成（D-789）
// | 用法：php think msd:region-bill [--month=2026-11]
// | 定时：每天 02:20（host crontab → docker exec ... php think msd:region-bill）
// | 规则：只为上月生成待确认账单；已确认/已打款账单不覆盖
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\RegionPartnerRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

class MeishidaRegionBill extends Command
{
    protected function configure()
    {
        $this->setName('msd:region-bill')
            ->addOption('month', null, Option::VALUE_REQUIRED, '月份 YYYY-MM（默认上月）', '')
            ->setDescription('每食达：区域合伙人服务费账单自动生成（D-789）');
    }

    protected function execute(Input $input, Output $output)
    {
        $month = trim((string)$input->getOption('month'));
        if ($month === '') {
            $month = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
        }
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $output->writeln('month 格式应为 YYYY-MM');
            return 1;
        }

        $partners = Db::name('meishida_region_partner')->where('is_del', 0)->where('status', 1)->select()->toArray();
        $repo = app()->make(RegionPartnerRepository::class);
        $done = 0;
        $skip = 0;
        $failed = 0;

        foreach ($partners as $partner) {
            $partnerId = (int)$partner['partner_id'];
            $bill = Db::name('meishida_region_bill')->where('partner_id', $partnerId)->where('month', $month)->find();
            if ($bill && (int)$bill['status'] >= 1) {
                $skip++;
                continue;
            }
            try {
                $repo->generateBill($partnerId, $month, 0, true);
                $done++;
            } catch (\Throwable $e) {
                $failed++;
                $output->writeln('partner#' . $partnerId . ' 失败：' . $e->getMessage());
            }
        }

        $output->writeln(sprintf('region-bill %s: generated=%d skipped=%d failed=%d total=%d', $month, $done, $skip, $failed, count($partners)));
        return 0;
    }
}
