<?php
// +----------------------------------------------------------------------
// | 每食达 P1 · T10：分润 v2 对账命令（CLI + 可调度）
// | 用法：
// |   php think msd:profit-recon                          每日对账（默认昨天）
// |   php think msd:profit-recon --date=2026-12-13        指定单日
// |   php think msd:profit-recon --from=2026-12-01 --to=2026-12-13   区间/全量对账
// |   php think msd:profit-recon --all                   全量（1970-01-01 至今）
// |   php think msd:profit-recon --single=990940         单笔闭合校验（V-I1）
// |   php think msd:profit-recon --status                查看开关/表就绪/webhook/最近对账
// |   php think msd:profit-recon --alert=dry-run         打印企微告警 payload（不真发）
// |   php think msd:profit-recon --alert=always          无差异也发送（联通性测试）
// |   php think msd:profit-recon --alert=never           不发送告警
// |   php think msd:profit-recon --webhook=URL           覆盖企微 webhook 地址（不入库）
// |   php think msd:profit-recon --db-alert              差异同时写 profit_alert(recon_diff)（默认不写库）
// |   php think msd:profit-recon --db-alert              硬差异写 profit_alert(recon_diff)、告警项写 recon_warn（默认不写库）
// | 输出：JSON 摘要 + 报告文件（runtime/profit-recon/recon-*.json|csv，CSV 带 UTF-8 BOM）
// | 退出码：0 = 通过 / 开关关闭(disabled) / v2 未就绪(not_ready)
// |         2 = 存在硬差异（对账 FAIL）  3 = 告警发送失败（降级已写 runtime 日志）  1 = 执行错误
// | 开关：msd_profit_v2_enabled=0 时只做只读检查并输出 disabled（退出码 0），不报错。
// | T10-2（2026-12-15）：新增只读交叉核对（快照缺失/灰度越界/实付-结算-毛利池/越界钳制/重复冲正/入账一致性）；
// |   --db-alert 为站内告警兜底通道（未配 webhook 时若已落站内告警行，告警状态记为 stored，退出码不报 3）。
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\repositories\meishida\ProfitReconRepository;

class MeishidaProfitRecon extends Command
{
    const OUT_DISABLED = '分润 P1 引擎未启用（配置项 msd_profit_v2_enabled=0/无配置行），v2 未启用';

    protected function configure()
    {
        $this->setName('msd:profit-recon')
            ->addOption('date', null, Option::VALUE_REQUIRED, '单日对账 YYYY-MM-DD（默认昨天）', '')
            ->addOption('from', null, Option::VALUE_REQUIRED, '区间起 YYYY-MM-DD', '')
            ->addOption('to', null, Option::VALUE_REQUIRED, '区间止 YYYY-MM-DD（含当天）', '')
            ->addOption('all', null, Option::VALUE_NONE, '全量对账（1970-01-01 至今）')
            ->addOption('single', null, Option::VALUE_REQUIRED, '单笔对账：指定 order_id', 0)
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次最多对账订单数（防误跑全表）', 20000)
            ->addOption('out-dir', null, Option::VALUE_REQUIRED, '报告输出目录（默认 runtime/profit-recon）', '')
            ->addOption('alert', null, Option::VALUE_REQUIRED, '告警模式 auto（默认，有触发才发）/always/never/dry-run', 'auto')
            ->addOption('webhook', null, Option::VALUE_REQUIRED, '企业微信 webhook 地址覆盖（仅本次，不落库）', '')
            ->addOption('db-alert', null, Option::VALUE_NONE, '差异同时写 profit_alert(recon_diff)（默认不写库）')
            ->addOption('env', null, Option::VALUE_REQUIRED, '环境标签 pro/drill/test/auto（默认按库名判定）', 'auto')
            ->addOption('status', null, Option::VALUE_NONE, '输出开关/表就绪/webhook/最近对账状态')
            ->setDescription('每食达：分润 v2 对账（Σ明细=主行/Σ三段=G/角色净额=应发−冲正/整数分闭合 + 报告 + 告警）');
    }

    protected function execute(Input $input, Output $output)
    {
        /** @var ProfitReconRepository $repo */
        $repo = app()->make(ProfitReconRepository::class);
        $json = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;
        try {
            if ((bool)$input->getOption('status')) {
                return $this->showStatus($repo, $output, $json);
            }

            $scope = $this->resolveScope($input);
            if ($scope === null) {
                $output->writeln(json_encode([
                    'status' => 'error',
                    'message' => '日期参数非法：--date=YYYY-MM-DD 或 --from/--to（含当天）或 --single=ORDER_ID 或 --all',
                ], $json));
                return 1;
            }

            $report = $repo->runRecon($scope, [
                'limit' => (int)$input->getOption('limit'),
                'env' => (string)$input->getOption('env'),
            ]);

            // 报告文件（disabled/not_ready/error 不落报告，避免噪声文件）
            $report['report_files'] = ['json' => '', 'csv' => ''];
            if (!in_array($report['status'], ['disabled', 'not_ready', 'error'], true)) {
                try {
                    $report['report_files'] = $repo->writeReports($report, (string)$input->getOption('out-dir'));
                } catch (\Throwable $e) {
                    // 报告写失败不阻断校验结论（但记录到输出）
                    $report['report_error'] = $e->getMessage();
                }
            }

            // 可选站内告警行（默认关闭；硬差异=recon_diff，告警项=recon_warn；同日去重）
            $report['db_alert_rows'] = 0;
            if ((bool)$input->getOption('db-alert') && ((int)$report['diffs'] > 0 || (int)$report['warnings'] > 0)) {
                $report['db_alert_rows'] = $repo->writeDbAlerts($report);
            }

            // 企业微信告警
            $alertMode = strtolower((string)$input->getOption('alert'));
            if (!in_array($alertMode, ['auto', 'always', 'never', 'dry-run'], true)) $alertMode = 'auto';
            $alert = $repo->sendAlert($report, [
                'mode' => $alertMode,
                'webhook' => (string)$input->getOption('webhook'),
            ]);
            // 站内兜底：未配置 webhook（no_webhook）但本次已成功写入站内告警行 → 视为已投递，不算发送失败
            if (($alert['status'] ?? '') === 'failed' && ($alert['reason'] ?? '') === 'no_webhook'
                && (int)$report['db_alert_rows'] > 0) {
                $alert['status'] = 'stored';
                $alert['reason'] = 'no_webhook_fallback_to_profit_alert';
                $alert['fallback'] = 'profit_alert(' . ProfitReconRepository::DB_ALERT_HARD . '/' . ProfitReconRepository::DB_ALERT_WARN . ')';
            }
            $report['alert'] = $this->alertSummary($alert);

            $output->writeln(json_encode($report, $json));

            // 退出码：差异=2；告警发送失败=3；其余 0（disabled/not_ready/pass/warn）
            if (($alert['status'] ?? '') === 'failed') return 3;
            if ($report['status'] === 'fail') return 2;
            if (in_array($report['status'], ['disabled', 'not_ready', 'pass', 'warn'], true)) return 0;
            return 1;
        } catch (\Throwable $e) {
            $output->writeln(json_encode([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], $json));
            return 1;
        }
    }

    /** --status：开关/表就绪/告警配置/最近对账（只读） */
    private function showStatus(ProfitReconRepository $repo, Output $output, int $json)
    {
        $ready = $repo->tablesReady();
        $out = [
            'status' => 'ok',
            'switch_key' => ProfitReconRepository::SWITCH_KEY,
            'enabled' => $repo->enabled(),
            'env' => $repo->envName(),
            'tables_ready' => $ready['ready'],
            'missing' => $ready['missing'],
            'reversal_table_ready' => $ready['reversal'],
            'webhook_configured' => $repo->resolveWebhook('') !== '',
            'webhook_key' => ProfitReconRepository::WEBHOOK_KEY,
            'negative_threshold' => (string)$repo->configValue(ProfitReconRepository::NEGATIVE_THRESHOLD_KEY, '0.01'),
            'engine_whitelist' => (string)$repo->configValue(ProfitReconRepository::WHITELIST_KEY, '[]'),
            'engine_order_start' => (string)$repo->configValue(ProfitReconRepository::ORDER_START_KEY, '0'),
            'db_alert_enabled' => '仅 --db-alert 显式开启（硬差异=recon_diff，告警项=recon_warn；站内兜底）',
            'recent_recon_alerts' => count($repo->recentReconAlerts(10)),
            'last_recon' => $repo->readLastState(),
        ];
        if (!$out['enabled']) {
            $out['message'] = self::OUT_DISABLED . '（对账可只读查看状态；v2 未启用时不执行差异校验）';
        }
        $output->writeln(json_encode($out, $json));
        return 0;
    }

    /**
     * 解析对账范围
     * @return array|null null=参数非法
     */
    private function resolveScope(Input $input): ?array
    {
        $single = (int)$input->getOption('single');
        if ($single > 0) {
            return ['mode' => 'single', 'order_id' => $single];
        }
        $today = date('Y-m-d');
        if ((bool)$input->getOption('all')) {
            return ['mode' => 'range', 'from' => '1970-01-01', 'to' => $today];
        }
        $date = trim((string)$input->getOption('date'));
        if ($date !== '') {
            if (!$this->isDate($date)) return null;
            return ['mode' => 'date', 'from' => $date, 'to' => $date, 'date' => $date];
        }
        $from = trim((string)$input->getOption('from'));
        $to = trim((string)$input->getOption('to'));
        if ($from !== '' || $to !== '') {
            if ($from === '') $from = $to;
            if ($to === '') $to = $from;
            if (!$this->isDate($from) || !$this->isDate($to) || $from > $to) return null;
            return ['mode' => 'range', 'from' => $from, 'to' => $to];
        }
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        return ['mode' => 'date', 'from' => $yesterday, 'to' => $yesterday, 'date' => $yesterday];
    }

    private function isDate(string $d): bool
    {
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
    }

    /** 告警结果精简（dry-run 保留 payload 供验收；真实发送保留 HTTP 结果） */
    private function alertSummary(array $alert): array
    {
        $out = [
            'status' => (string)($alert['status'] ?? 'skipped'),
            'mode' => (string)($alert['mode'] ?? ''),
            'triggers' => (array)($alert['triggers'] ?? []),
            'webhook_masked' => (string)($alert['webhook_masked'] ?? ''),
            'http_code' => (int)($alert['http_code'] ?? 0),
            'response' => (string)($alert['response'] ?? ''),
            'log' => (string)($alert['log'] ?? ''),
            'reason' => (string)($alert['reason'] ?? ''),
            'fallback' => (string)($alert['fallback'] ?? ''),
        ];
        if (($alert['status'] ?? '') === 'dry_run') {
            $out['payload'] = $alert['payload'] ?? [];
            $out['markdown'] = $alert['markdown'] ?? '';
        }
        return $out;
    }
}
