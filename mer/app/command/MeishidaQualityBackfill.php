<?php
// +----------------------------------------------------------------------
// | 每食达 P0-3：存量商品质量分回填（0 分=未评分 → 自动计算并落库）
// | 用法：
// |   php think msd:quality-backfill --dry-run            # 只算不写，输出分布/样例（窗口前预演）
// |   php think msd:quality-backfill                      # 回填未评分（保留原 update_time，不打乱排序）
// |   php think msd:quality-backfill --force              # 全量重算（含已评分）
// |   php think msd:quality-backfill --mer=43 --limit=500
// | 说明：只更新 eb_meishida_product_ext.quality_score（不写其它业务表、不改审核/上架状态）；
// |       无 ext 记录的历史商品不回填（不自动补建 ext，避免改变「无审核记录」语义），统计里单列。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\services\meishida\QualityScoreService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaQualityBackfill extends Command
{
    protected function configure()
    {
        $this->setName('msd:quality-backfill')
            ->addOption('mer', null, Option::VALUE_REQUIRED, '仅指定商户；0=全部', 0)
            ->addOption('limit', null, Option::VALUE_REQUIRED, '最多扫描商品数（默认 500）', 500)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只计算不写库（预演）')
            ->addOption('force', null, Option::VALUE_NONE, '全量重算（含已评分）')
            ->setDescription('每食达 P0-3：存量商品质量分回填（默认只补未评分 0 分；0=未评分）');
    }

    protected function execute(Input $input, Output $output)
    {
        $mer = max(0, (int)$input->getOption('mer'));
        $limit = max(1, min(2000, (int)$input->getOption('limit')));
        $dryRun = (bool)$input->getOption('dry-run');
        $force = (bool)$input->getOption('force');

        /** @var QualityScoreService $svc */
        $svc = app()->make(QualityScoreService::class);
        $res = $svc->backfill($mer, $limit, $dryRun, $force);
        $res['mer'] = $mer;
        $res['limit'] = $limit;
        $res['time'] = date('Y-m-d H:i:s');
        $output->writeln(json_encode($res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return empty($res['failed']) ? 0 : 1;
    }
}
