<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 余额检查命令（cron 每 2 小时一次）
// +----------------------------------------------------------------------
// | 用法：
// |   php think msd:ai-balance-check                 # 正常检查（查 BSS → 落表 → 按需告警）
// |   php think msd:ai-balance-check --dry-run       # 只查不写库（演练/排障）
// |   php think msd:ai-balance-check --json          # 输出机器可读 JSON（cron/演练断言用）
// |   php think msd:ai-balance-check --mock-balance=49.04      # 演练注入余额（不联网、不花额度）
// |   php think msd:ai-balance-check --mock-balance=18.5 --force-alert   # 注入 + 强制告警（跳过去重）
// |   php think msd:ai-balance-check --mock-fail=timeout       # 演练失败路径（timeout|http500|badauth|badjson|success_false）
// |   php think msd:ai-balance-check --no-alert      # 只落表不告警
// | 退出码：0=完成（含「余额查不到已落 ok=0」）；2=落库失败；3=被开关 msd_ai_balance_check_on=0 关闭
// +----------------------------------------------------------------------

namespace app\command;

use app\common\services\meishida\Ai\AiBalanceService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaAiBalanceCheck extends Command
{
    protected function configure()
    {
        $this->setName('msd:ai-balance-check')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只查询不写库（演练/排障）')
            ->addOption('json', null, Option::VALUE_NONE, '输出 JSON（机器可读）')
            ->addOption('mock-balance', null, Option::VALUE_REQUIRED, '演练注入可用额度（不联网）', null)
            ->addOption('mock-cash', null, Option::VALUE_REQUIRED, '演练注入可用现金（缺省同 mock-balance）', null)
            ->addOption('mock-credit', null, Option::VALUE_REQUIRED, '演练注入信用额度（缺省 0）', null)
            ->addOption('mock-fail', null, Option::VALUE_REQUIRED, '演练失败路径：timeout|http500|badauth|badjson|success_false', null)
            ->addOption('force-alert', null, Option::VALUE_NONE, '跳过去重强制告警（演练用）')
            ->addOption('no-alert', null, Option::VALUE_NONE, '只落表不告警（演练用）')
            ->setDescription('每食达：阿里云余额检查 + 阈值告警 + 落表（msd_ai_balance_log）');
    }

    protected function execute(Input $input, Output $output)
    {
        /** @var AiBalanceService $svc */
        $svc = app()->make(AiBalanceService::class);

        if (!$svc->enabled()) {
            $output->writeln('[SKIP] msd_ai_balance_check_on=0：余额检查已关闭（未查询、未落表）');
            return 3;
        }

        $opts = [
            'dry_run' => (bool)$input->getOption('dry-run'),
            'force_alert' => (bool)$input->getOption('force-alert'),
            'no_alert' => (bool)$input->getOption('no-alert'),
            'mock' => null,
        ];
        $mockFail = $input->getOption('mock-fail');
        $mockBalance = $input->getOption('mock-balance');
        if ($mockFail !== null && $mockFail !== '') {
            $opts['mock'] = ['fail' => (string)$mockFail];
        } elseif ($mockBalance !== null && $mockBalance !== '') {
            $opts['mock'] = [
                'available' => (string)$mockBalance,
                'cash' => (string)($input->getOption('mock-cash') ?? $mockBalance),
                'credit' => (string)($input->getOption('mock-credit') ?? '0'),
                'currency' => 'CNY',
            ];
        }

        try {
            $res = $svc->check($opts);
        } catch (\Throwable $e) {
            $output->writeln('[ERROR] 检查异常：' . mb_substr($e->getMessage(), 0, 200));
            return 2;
        }

        if ($input->getOption('json')) {
            $output->writeln(json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $avail = $res['available'] === null ? '—' : number_format((float)$res['available'], 2, '.', '');
            $output->writeln(sprintf(
                '[%s] ok=%d level=%s available=%s %s source=%s cost_ms=%d row=%s alert=%s(%s)',
                $res['checked_at'],
                $res['ok'] ? 1 : 0,
                $res['level'],
                $avail,
                (string)$res['currency'],
                (string)$res['source'],
                (int)$res['elapsed_ms'],
                $res['row_id'] === null ? '-' : (string)$res['row_id'],
                $res['alert']['sent'] ? 'sent' : 'skip',
                (string)($res['alert']['reason'] ?? '')
            ));
            if (!$res['ok']) {
                $output->writeln('  error_code=' . $res['error_code'] . ' error=' . $res['error']);
            }
            if (!empty($res['alert']['notice_ids'])) {
                $output->writeln('  notice_ids=' . implode(',', $res['alert']['notice_ids']) . ' webhook=' . $res['alert']['webhook']);
            }
            if ($res['write_error'] !== '') {
                $output->writeln('  [WARN] ' . $res['write_error']);
            }
        }

        if ($res['write_error'] !== '') {
            return 2;
        }
        return 0;
    }
}
