<?php
// +----------------------------------------------------------------------
// | 每食达：SPU 索引重建命令
// | 用法：php think msd:spu-sync         全量重建 + 清理孤儿
// |       php think msd:spu-sync 140 141 指定商品
// +----------------------------------------------------------------------
namespace app\command;

use app\common\service\meishida\SpuSyncService;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\Output;

class MeishidaSpuSync extends Command
{
    protected function configure()
    {
        $this->setName('msd:spu-sync')
            ->addArgument('ids', Argument::OPTIONAL, '商品ID，逗号分隔；不传则全量重建')
            ->setDescription('同步/重建 eb_store_spu 索引表（每食达）');
    }

    protected function execute(Input $input, Output $output)
    {
        $svc = new SpuSyncService();
        $ids = (string)$input->getArgument('ids');
        if ($ids !== '') {
            $list = array_filter(array_map('trim', explode(',', $ids)));
            $n = $svc->syncProducts($list);
            $output->writeln("已同步商品 " . $n . " 条");
            return 0;
        }
        $r = $svc->rebuild();
        $output->writeln(json_encode($r, JSON_UNESCAPED_UNICODE));
        $stat = $svc->stat();
        $output->writeln(json_encode($stat, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
