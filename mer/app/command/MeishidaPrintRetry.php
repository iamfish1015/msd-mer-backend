<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打印任务到期重投命令
// | OWNER: b2-print
// | 用法：php think msd:print-retry [--limit=50] [--dry-run]
// | 作用：
// |   1) 捞出 next_retry_at 到期的 pending 任务（失败退避 / 离线排队恢复）
// |   2) 逐台刷新在线状态 → 在线则重投，离线继续排队（不消耗自动重试次数）
// | 定时（可选，与 06-不部署说明.md 一致）：
// |   * * * * * docker exec crmeb-mer php /var/www/think msd:print-retry --limit=50
// | 说明：需在 backend/config/console.php 的 commands 里登记一行
// |   'msd:print-retry' => 'app\command\MeishidaPrintRetry',
// +----------------------------------------------------------------------

namespace app\command;

use app\common\services\meishida\print\PrinterService;
use app\common\services\meishida\print\PrintTaskRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaPrintRetry extends Command
{
    protected function configure()
    {
        $this->setName('msd:print-retry')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次处理任务上限（默认 50）', 50)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只列出到期任务，不重投')
            ->setDescription('每食达：打印任务到期重投（失败退避 / 离线恢复补打）');
    }

    protected function execute(Input $input, Output $output)
    {
        $limit = max(1, (int)$input->getOption('limit'));
        $dry = (bool)$input->getOption('dry-run');

        /** @var PrintTaskRepository $tasks */
        $tasks = app()->make(PrintTaskRepository::class);

        if ($dry) {
            $rows = $tasks->dueForRetry($limit);
            $output->writeln('dry-run: due tasks=' . count($rows));
            foreach ($rows as $row) {
                $output->writeln(sprintf(
                    '  %s doc=%s/%s status=%s retry=%d next=%s device=%s',
                    (string)$row['task_no'],
                    (string)$row['doc_type'],
                    (string)$row['doc_no'],
                    (string)$row['status'],
                    (int)$row['retry_count'],
                    (string)($row['next_retry_at'] ?? '-'),
                    (string)$row['device_no']
                ));
            }
            return 0;
        }

        /** @var PrinterService $printer */
        $printer = app()->make(PrinterService::class);
        $stat = $printer->drainDue($limit, ['operator_type' => 'system', 'operator_name' => 'cron']);
        $output->writeln(sprintf(
            'msd:print-retry scanned=%d success=%d failed=%d pending=%d',
            (int)$stat['scanned'],
            (int)$stat['success'],
            (int)$stat['failed'],
            (int)$stat['pending']
        ));
        foreach ((array)$stat['items'] as $item) {
            $output->writeln('  ' . json_encode($item, JSON_UNESCAPED_UNICODE));
        }
        return 0;
    }
}
