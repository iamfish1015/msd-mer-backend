<?php
// +----------------------------------------------------------------------
// | 每食达：微信 B2b 交易账单每日自动对账命令
// | 用法：php think msd:pay-recon [--date=YYYY-MM-DD] [--source=auto|bill|fallback]
// |        [--dry-run] [--time-tolerance=300] [--sleep-ms=120] [--check-unpaid] [--strict-time] [--json]
// | 示例：php think msd:pay-recon --date=2026-12-13              # 对 12/13 账单（默认 auto：有账单走账单，无账单走 getorder 兜底）
// |       php think msd:pay-recon --date=2026-12-13 --dry-run    # 只算不落表（12/14 首次验证用）
// |       php think msd:pay-recon --date=2026-12-13 --source=fallback --check-unpaid
// | 幂等：同一账单日只保留一个批次，重复执行覆盖 batch 与 diff（先删旧差异再写）
// | 定时：本轮**不安装 cron**；上线时由运维按部署清单安装（T+1 10:10 跑前一天）
// | 退出码：0=成功（含兜底成功） 2=无账单（9403201） 1=失败（网络/解析/落库异常）
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaPayReconRepository;
use app\common\services\pay\B2bBillService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Log;

class MeishidaPayRecon extends Command
{
    protected function configure()
    {
        $this->setName('msd:pay-recon')
            ->addOption('date', null, Option::VALUE_REQUIRED, '账单日 YYYY-MM-DD 或 YYYYMMDD（默认昨天，CST）', '')
            ->addOption('source', null, Option::VALUE_REQUIRED, '数据源 auto=有账单走账单否则 getorder 兜底 / bill / fallback', 'auto')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只对账不落表、不写告警')
            ->addOption('time-tolerance', null, Option::VALUE_REQUIRED, '支付时间差容忍秒数', 300)
            ->addOption('sleep-ms', null, Option::VALUE_REQUIRED, 'getorder 逐笔查询间隔毫秒（防限频）', 120)
            ->addOption('check-unpaid', null, Option::VALUE_NONE, '兜底时复查窗口内未支付单（可发现回调丢失，量大慎用）')
            ->addOption('strict-time', null, Option::VALUE_NONE, '时间差异也标为待处理（默认标已说明）')
            ->addOption('json', null, Option::VALUE_NONE, '输出完整 JSON（机器可读）')
            ->setDescription('每食达：微信 B2b 交易账单每日自动对账（T+1）');
    }

    protected function execute(Input $input, Output $output)
    {
        $svc = app()->make(B2bBillService::class);
        $date = trim((string)$input->getOption('date'));
        if ($date === '') {
            $date = date('Y-m-d', strtotime('-1 day'));
        }
        try {
            $date = $svc->normalizeDate($date);
        } catch (\Throwable $e) {
            $output->writeln('<error>参数错误：' . $e->getMessage() . '</error>');
            return 1;
        }

        $opts = [
            'source' => (string)$input->getOption('source'),
            'dry_run' => (bool)$input->getOption('dry-run'),
            'time_tolerance' => (int)$input->getOption('time-tolerance'),
            'sleep_ms' => (int)$input->getOption('sleep-ms'),
            'check_unpaid' => (bool)$input->getOption('check-unpaid'),
            'strict_time' => (bool)$input->getOption('strict-time'),
        ];

        try {
            $res = $svc->reconcile($date, $opts);
        } catch (\Throwable $e) {
            Log::error('[msd:pay-recon] command exception date=' . $date . ' err=' . $e->getMessage());
            $output->writeln('<error>对账异常：' . $e->getMessage() . '</error>');
            return 1;
        }

        if ((bool)$input->getOption('json')) {
            $output->writeln((string)json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->printHuman($output, $res);
        }

        $state = (string)($res['state'] ?? 'error');
        if ($state === 'error') {
            return 1;
        }
        if ($state === 'no_bill') {
            return 2;
        }
        return 0;
    }

    /** 人类可读摘要（cron 日志友好；差异最多打印 50 条，完整数据用 --json） */
    private function printHuman(Output $output, array $res): void
    {
        $s = (array)($res['summary'] ?? []);
        $output->writeln(sprintf(
            'pay-recon date=%s source=%s state=%s dry_run=%d',
            $res['bill_date'] ?? '', $res['source'] ?? '', $res['state'] ?? '',
            !empty($res['dry_run']) ? 1 : 0
        ));
        $output->writeln(sprintf(
            'wx_count=%d wx_amount=%s local_paid_count=%d local_amount=%s matched=%d diff_count=%d fund_diff_count=%d',
            (int)($s['wx_tx_count'] ?? 0), (string)($s['wx_amount'] ?? '0.00'),
            (int)($s['local_paid_count'] ?? 0), (string)($s['local_amount'] ?? '0.00'),
            (int)($s['matched_count'] ?? 0), (int)($s['diff_count'] ?? 0), (int)($s['fund_diff_count'] ?? 0)
        ));
        $typeKeys = [
            B2bBillService::DIFF_MISSING_LOCAL => '漏单',
            B2bBillService::DIFF_NOTIFY_LOST => '回调丢失',
            B2bBillService::DIFF_FAKE_PAID => '假支付',
            B2bBillService::DIFF_AMOUNT_MISMATCH => '金额不一致',
            B2bBillService::DIFF_TIME_SKEW => '时间差异',
        ];
        $parts = [];
        foreach ($typeKeys as $k => $text) {
            $parts[] = $text . '=' . (int)($s[$k] ?? 0);
        }
        $output->writeln('diffs ' . implode(' ', $parts));
        $output->writeln('saved=' . (!empty($res['saved']) ? 1 : 0)
            . ' batch_id=' . (int)($res['batch_id'] ?? 0)
            . (!empty($res['save_note']) ? ' note=' . $res['save_note'] : ''));

        $diffs = (array)($res['diffs'] ?? []);
        $show = array_slice($diffs, 0, 50);
        foreach ($show as $d) {
            $output->writeln(sprintf(
                'DIFF type=%s status=%s out_trade_no=%s local_amount=%s wx_amount=%s local_tx=%s wx_tx=%s evidence=%s',
                $d['diff_type'] ?? '', $d['status'] ?? '',
                $d['out_trade_no'] ?? '', $d['local_amount'] ?? '', $d['wx_amount'] ?? '',
                $d['local_transaction_id'] ?? '', $d['wx_transaction_id'] ?? '',
                $d['evidence'] ?? ''
            ));
        }
        if (count($diffs) > count($show)) {
            $output->writeln('... 其余 ' . (count($diffs) - count($show)) . ' 条用 --json 查看');
        }
        foreach ((array)($res['warnings'] ?? []) as $w) {
            $output->writeln('WARN ' . $w);
        }
        foreach ((array)($res['query_errors'] ?? []) as $qe) {
            $output->writeln('QUERY_ERR ' . json_encode($qe, JSON_UNESCAPED_UNICODE));
        }
        $alerts = (array)($res['alerts'] ?? []);
        if (!empty($alerts)) {
            $output->writeln('alerts recorded=' . (int)($alerts['recorded'] ?? 0)
                . ' table_ready=' . (!empty($alerts['table_ready']) ? 1 : 0));
        }
        $output->writeln('started_at=' . ($res['started_at'] ?? '') . ' finished_at=' . ($res['finished_at'] ?? ''));
        // 账单不可用时明确提示下一步
        if (($res['state'] ?? '') === 'no_bill') {
            $output->writeln('HINT 账单尚未生成（T+1 约 10:00 后）。可加 --source=fallback 先做 getorder 逐笔兜底；'
                . '12/14 10:00 后必须重跑 --date=2026-12-13 做账单级闭环。');
        }
        if (($res['state'] ?? '') === 'partial') {
            $output->writeln('HINT 本次为兜底对账，无法枚举「微信有、本地无」漏单；账单生成后需再跑一次 bill 模式。');
        }
    }
}
