<?php
// +----------------------------------------------------------------------
// | 每食达：合作期限到期合伙人自动停用（D-791）
// | 用法：php think msd:partner-expire [--limit=200] [--dry-run]
// | 定时：每小时（host crontab → docker exec crmeb-mer php think msd:partner-expire）
// | 口径：partner.end_time < 当前时间且 status=1 → status=0（不物理删除，便于续签）
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\repositories\meishida\RegionPartnerRepository;

class MeishidaPartnerExpire extends Command
{
    protected function configure()
    {
        $this->setName('msd:partner-expire')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次处理上限', 200)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只扫描不执行')
            ->setDescription('每食达：合作期限到期合伙人自动停用（D-791）');
    }

    protected function execute(Input $input, Output $output)
    {
        $limit = (int)$input->getOption('limit');
        $dry = (bool)$input->getOption('dry-run');
        $repo = app()->make(RegionPartnerRepository::class);

        if ($dry) {
            $now = date('Y-m-d H:i:s');
            $count = \think\facade\Db::name('meishida_region_partner')
                ->where('is_del', 0)->where('status', 1)
                ->whereNotNull('end_time')->where('end_time', '<', $now)
                ->count();
            $output->writeln('dry-run: would stop ' . $count . ' partner(s), now=' . $now);
            return 0;
        }

        $stopped = $repo->expirePartners($limit);
        $output->writeln('stopped=' . count($stopped) . ($stopped ? ' ids=' . implode(',', $stopped) : ''));
        return 0;
    }
}
