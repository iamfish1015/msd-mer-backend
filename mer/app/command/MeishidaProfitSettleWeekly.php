<?php
// +----------------------------------------------------------------------
// | 每食达：周结自动生成结算批次（cron 每周一 02:10 跑上周一~上周日）
// +----------------------------------------------------------------------
// | 批次：settle-weekly-pay（资金闭环 R4）｜2026-12-19
// |
// | 用法：
// |   php think msd:profit-settle-weekly                  # 默认上周一~上周日
// |   php think msd:profit-settle-weekly --dry-run        # 只预览待结算汇总，不写库
// |   php think msd:profit-settle-weekly --period-start=2026-12-07 --period-end=2026-12-13
// |   php think msd:profit-settle-weekly --remark="第50周周结"
// |   php think msd:profit-settle-weekly --json           # 机器可读（cron 日志用，默认就是 JSON）
// |
// | 幂等：同一周期已有批次 → 直接返回已有批次（reused=true），**不重复扣单**；
// |       空周期 → 返回 skipped（NO_PENDING_ORDERS），视为正常（cron 不告警），退出码 0；
// |       其它异常 → 退出码 1（cron 会记录日志，值班可 grep）。
// |
// | 审计：系统操作人（operator_type=system / source=cron），落 eb_msd_operation_log
// |       op_code=profit.settlement.generate（与手动触发的 generate 同一条服务方法）。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\services\v6\finance\V6SettlementService;
use app\common\services\v6write\V6WriteException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaProfitSettleWeekly extends Command
{
    protected function configure()
    {
        $this->setName('msd:profit-settle-weekly')
            ->addOption('period-start', null, Option::VALUE_REQUIRED, '账期起 YYYY-MM-DD（默认上周一）', '')
            ->addOption('period-end', null, Option::VALUE_REQUIRED, '账期止 YYYY-MM-DD（默认上周日）', '')
            ->addOption('remark', null, Option::VALUE_REQUIRED, '批次备注（会写进结算单 remark）', '')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只预览待结算汇总，不生成批次（不写库）')
            ->setDescription('每食达：周结自动生成结算批次（默认上周一~上周日，幂等）');
    }

    protected function execute(Input $input, Output $output)
    {
        $ps = trim((string)$input->getOption('period-start'));
        $pe = trim((string)$input->getOption('period-end'));
        $remark = trim((string)$input->getOption('remark'));
        $dryRun = (bool)$input->getOption('dry-run');

        // 默认账期：上周一 ~ 上周日
        if ($ps === '' && $pe === '') {
            [$ps, $pe] = $this->lastWeekRange();
        } elseif ($ps === '' || $pe === '') {
            $output->writeln(json_encode([
                'ok' => false,
                'code' => 'PARAM_INVALID',
                'message' => '--period-start 与 --period-end 必须成对传入',
            ], JSON_UNESCAPED_UNICODE));
            return 1;
        }

        $in = ['period_start' => $ps, 'period_end' => $pe, 'remark' => $remark];
        /** @var V6SettlementService $svc */
        $svc = app()->make(V6SettlementService::class);
        $ctx = [
            'scope' => 'platform',
            'operator_type' => 'system',
            'operator_id' => 0,
            'admin' => ['account' => 'system', 'real_name' => '系统（周结定时任务）'],
            'is_super' => false,
            'mer_id' => 0,
        ];

        try {
            if ($dryRun) {
                $res = $svc->preview($in);
                $output->writeln(json_encode([
                    'ok' => true,
                    'mode' => 'dry-run',
                    'period_start' => $ps,
                    'period_end' => $pe,
                    'preview' => $res['data'] ?? null,
                ], JSON_UNESCAPED_UNICODE));
                return 0;
            }
            $res = $svc->generate($in, $ctx);
            $data = $res['data'] ?? $res;
            $batch = $data['batch'] ?? null;
            $out = [
                'ok' => true,
                'mode' => 'generate',
                'period_start' => $ps,
                'period_end' => $pe,
                'generated' => !empty($data['generated']),
                'reused' => !empty($data['reused']),
                'batch_id' => $batch['batch_id'] ?? null,
                'batch_no' => $batch['batch_no'] ?? null,
                'status' => $batch['status'] ?? null,
                'status_text' => $batch['status_text'] ?? null,
                'order_count' => $batch['order_count'] ?? null,
                'mer_count' => $batch['mer_count'] ?? null,
                'total_amount_cents' => $batch['total_amount_cents'] ?? null,
                'total_amount' => $batch['total_amount'] ?? null,
                'totals' => $data['totals'] ?? null,
                'at' => date('Y-m-d H:i:s'),
            ];
            $output->writeln(json_encode($out, JSON_UNESCAPED_UNICODE));
            return 0;
        } catch (V6WriteException $e) {
            $code = $e->getErrorCode();
            // 空周期不是故障：cron 正常退出，日志留一条 skipped
            if ($code === 'NO_PENDING_ORDERS') {
                $output->writeln(json_encode([
                    'ok' => true,
                    'mode' => 'generate',
                    'skipped' => true,
                    'code' => $code,
                    'period_start' => $ps,
                    'period_end' => $pe,
                    'message' => $e->getMessage(),
                    'at' => date('Y-m-d H:i:s'),
                ], JSON_UNESCAPED_UNICODE));
                return 0;
            }
            $output->writeln(json_encode([
                'ok' => false,
                'mode' => 'generate',
                'code' => $code,
                'http' => $e->getHttp(),
                'message' => $e->getMessage(),
                'data' => $e->getData(),
                'period_start' => $ps,
                'period_end' => $pe,
                'at' => date('Y-m-d H:i:s'),
            ], JSON_UNESCAPED_UNICODE));
            return 1;
        } catch (\Throwable $e) {
            $output->writeln(json_encode([
                'ok' => false,
                'mode' => 'generate',
                'code' => 'INTERNAL_ERROR',
                'message' => $e->getMessage(),
                'period_start' => $ps,
                'period_end' => $pe,
                'at' => date('Y-m-d H:i:s'),
            ], JSON_UNESCAPED_UNICODE));
            return 1;
        }
    }

    /** 上周一 ~ 上周日（北京时区字面值） */
    private function lastWeekRange(): array
    {
        $dow = (int)date('N'); // 1=周一
        $thisMonday = strtotime('-' . ($dow - 1) . ' days');
        $start = date('Y-m-d', $thisMonday - 7 * 86400);
        $end = date('Y-m-d', $thisMonday - 86400);
        return [$start, $end];
    }
}
