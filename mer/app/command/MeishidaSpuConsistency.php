<?php
// +----------------------------------------------------------------------
// | 每食达：主表 ↔ SPU 一致性巡检命令（只读）
// | 用法：
// |   php think msd:spu-consistency              人读报告（默认）
// |   php think msd:spu-consistency --json       机器读（日常巡检/告警采集）
// |   php think msd:spu-consistency --sample=20  差异样例条数（默认 10，1–100）
// |   php think msd:spu-consistency --strict     有漂移时退出码 1（可接门禁；默认恒 0）
// | 口径：eb_store_spu 中 product_type=0 AND activity_id=0 的「普通商品索引行」，
// |       与 eb_store_product（is_del=0）逐字段比对：售价/划线价/名称/主图/关键词/上下架 + 缺失/孤儿。
// | 红线：本命令只发 SELECT，不含任何 UPDATE/DELETE/INSERT/DDL。
// +----------------------------------------------------------------------
namespace app\command;

use app\common\service\meishida\SpuSyncService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaSpuConsistency extends Command
{
    protected function configure()
    {
        $this->setName('msd:spu-consistency')
            ->addOption('json', null, Option::VALUE_NONE, '以 JSON 输出（巡检/告警采集）')
            ->addOption('sample', null, Option::VALUE_OPTIONAL, '差异样例条数（1–100，默认 10）', 10)
            ->addOption('strict', null, Option::VALUE_NONE, '存在漂移时退出码 1（默认 0）')
            ->setDescription('只读巡检：商品主表 ↔ SPU 索引表一致性（价格/划线价/名称/图片/关键词/上下架/缺失/孤儿）');
    }

    protected function execute(Input $input, Output $output)
    {
        $svc = new SpuSyncService();
        $stat = $svc->driftCounts();
        $sample = (int)$input->getOption('sample');
        $samples = $svc->driftSamples($sample);

        if ($input->getOption('json')) {
            $output->writeln(json_encode([
                'checked_at' => date('Y-m-d H:i:s'),
                'stat' => $stat,
                'samples' => $samples,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $output->writeln('== 主表 product ↔ SPU 一致性巡检（只读）==');
            $output->writeln('  时间：' . date('Y-m-d H:i:s'));
            $output->writeln('  口径：product_type=0 AND activity_id=0，主表 is_del=0');
            $output->writeln('');
            $output->writeln(sprintf('  %-14s %6d', '售价 price', $stat['price']));
            $output->writeln(sprintf('  %-14s %6d', '划线价 ot_price', $stat['ot_price']));
            $output->writeln(sprintf('  %-14s %6d', '名称 store_name', $stat['store_name']));
            $output->writeln(sprintf('  %-14s %6d', '主图 image', $stat['image']));
            $output->writeln(sprintf('  %-14s %6d', '关键词 keyword', $stat['keyword']));
            $output->writeln(sprintf('  %-14s %6d', '上下架 status', $stat['status']));
            $output->writeln(sprintf('  %-14s %6d', '缺 SPU 行', $stat['missing_spu']));
            $output->writeln(sprintf('  %-14s %6d', '孤儿 SPU 行', $stat['orphan_spu']));
            $output->writeln('  --------------------------------------------------');
            $output->writeln(sprintf('  %-14s %6d', '合计漂移', $stat['total']));
            $output->writeln('');
            if ($samples) {
                $output->writeln('== 差异样例（最多 ' . $sample . ' 条）==');
                foreach ($samples as $r) {
                    $flags = [];
                    if ((string)$r['p_price'] !== (string)$r['s_price']) $flags[] = 'price ' . $r['p_price'] . '→spu ' . $r['s_price'];
                    if ((string)$r['p_ot'] !== (string)$r['s_ot']) $flags[] = 'ot_price ' . $r['p_ot'] . '→spu ' . $r['s_ot'];
                    if ((int)$r['s_status'] !== (int)$r['derived_status']) $flags[] = 'status spu=' . $r['s_status'] . ' 应=' . $r['derived_status'];
                    $output->writeln(sprintf('  pid=%-6d mer=%-4d is_show=%d status=%d  %s  %s',
                        (int)$r['product_id'], (int)$r['mer_id'], (int)$r['is_show'], (int)$r['status'],
                        mb_substr((string)$r['store_name'], 0, 24), implode(' | ', $flags)));
                }
            } else {
                $output->writeln('== 无差异样例 ==');
            }
            $output->writeln('');
            $output->writeln($stat['total'] === 0 ? 'RESULT=IN_SYNC' : 'RESULT=DRIFT');
        }

        if ($input->getOption('strict') && $stat['total'] > 0) return 1;
        return 0;
    }
}
