<?php
// +----------------------------------------------------------------------
// | 每食达：品牌榜排行缓存刷新（2026-12-23）
// | 用法：
// |   php think msd:brand-rank                 # 算一遍并覆盖写 eb_meishida_brand_rank
// |   php think msd:brand-rank --dry-run       # 只算不写，打印排行（验收/排障用）
// |   php think msd:brand-rank --dry-run --top=26 --json
// | 定时：每小时一次（crontab 行见交付包 README，**本次未安装**）
// | 说明：只写 eb_meishida_brand_rank 一张缓存表；不碰商户/商品/订单任何业务表。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\services\meishida\BrandRankService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaBrandRank extends Command
{
    protected function configure()
    {
        $this->setName('msd:brand-rank')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只计算不写库（预演/验收）')
            ->addOption('top', null, Option::VALUE_REQUIRED, '打印前 N 名（默认 10）', 10)
            ->addOption('json', null, Option::VALUE_NONE, 'JSON 输出（排障/对账用）')
            ->setDescription('每食达：品牌榜排行缓存刷新（综合分 = 0.5×在售 + 0.3×30天销量 + 0.2×30天上新）');
    }

    protected function execute(Input $input, Output $output)
    {
        $dryRun = (bool)$input->getOption('dry-run');
        $top = max(1, min(100, (int)$input->getOption('top')));

        /** @var BrandRankService $svc */
        $svc = app()->make(BrandRankService::class);

        if ($dryRun) {
            $rows = $svc->compute();
            $salesMerchants = 0;
            foreach ($rows as $row) {
                if ((int)$row['qty_30d'] > 0) $salesMerchants++;
            }
            $res = [
                'rows' => count($rows),
                'computed_at' => date('Y-m-d H:i:s'),
                'sales_merchants' => $salesMerchants,
                'data_ready' => $salesMerchants >= BrandRankService::DATA_READY_MIN_MERCHANTS,
                'list' => $rows,
            ];
        } else {
            $res = $svc->refresh();
        }

        $list = array_slice($res['list'], 0, $top);
        unset($res['list']);

        if ($input->getOption('json')) {
            $res['list'] = $list;
            $output->writeln(json_encode($res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return 0;
        }

        $output->writeln(sprintf(
            '品牌榜%s：%d 家入榜 / 近 30 天有成交 %d 家 / data_ready=%s / %s',
            $dryRun ? '（dry-run，未写库）' : '（已写缓存表）',
            $res['rows'],
            $res['sales_merchants'],
            $res['data_ready'] ? 'true' : 'false',
            $res['computed_at']
        ));
        $output->writeln(sprintf(
            '%-4s %-7s %-5s %-8s %-8s %-8s %-8s %s',
            '名次', '商户', '在售', '30天单量', '30天件数', '30天上新', '综合分', '商品/销量/上新'
        ));
        foreach ($list as $row) {
            $output->writeln(sprintf(
                '%-4d %-7d %-5d %-8d %-8d %-8d %-8.2f %.2f/%.2f/%.2f',
                $row['rank_no'],
                $row['mer_id'],
                $row['products_on_sale'],
                $row['orders_30d'],
                $row['qty_30d'],
                $row['new_products_30d'],
                $row['score'],
                $row['score_products'],
                $row['score_sales'],
                $row['score_new']
            ));
        }

        return 0;
    }
}
