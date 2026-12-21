<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约定时任务 T1–T4（P0）
// | OWNER: b3-be-flow-b
// | 用法：
// |   php think msd:logistics-task                 # 依次跑 T1–T4（供 crontab 每 5 分钟）
// |   php think msd:logistics-task --task=T1       # 只跑指定任务（T1/T2/T3/T4）
// |   php think msd:logistics-task --dry-run       # 只统计不写库
// | T1 打单超时 / T2 收货截止 / T3 发车 / T4 送达超时（详见施工单 §6.2；业务逻辑在 LogisticsTaskService）
// +----------------------------------------------------------------------

namespace app\command;

use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsTaskService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaLogisticsTask extends Command
{
    protected function configure()
    {
        $this->setName('msd:logistics-task')
            ->addOption('task', null, Option::VALUE_REQUIRED, '只跑指定任务：T1/T2/T3/T4（默认全部）', '')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只统计不写库')
            ->setDescription('每食达 B3：履约定时任务 T1 打单超时 / T2 收货截止 / T3 发车 / T4 送达超时');
    }

    protected function execute(Input $input, Output $output)
    {
        $task = strtoupper(trim((string)$input->getOption('task')));
        $dryRun = (bool)$input->getOption('dry-run');
        if ($task !== '' && !in_array($task, ['T1', 'T2', 'T3', 'T4'], true)) {
            $output->writeln(json_encode([
                'status' => 400,
                'err_code' => LogisticsErrorCode::BAD_REQUEST,
                'message' => '--task 仅支持 T1/T2/T3/T4（或留空跑全部）',
                'data' => null,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return 1;
        }
        try {
            /** @var LogisticsTaskService $svc */
            $svc = app()->make(LogisticsTaskService::class);
            $data = $svc->run($task, $dryRun);
            $output->writeln(json_encode([
                'status' => 200,
                'err_code' => LogisticsErrorCode::OK,
                'message' => 'success',
                'data' => $data,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return 0;
        } catch (\Throwable $e) {
            $output->writeln(json_encode([
                'status' => 503,
                'err_code' => LogisticsErrorCode::SERVICE_UNAVAILABLE,
                'message' => $e->getMessage(),
                'data' => null,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return 1;
        }
    }
}
