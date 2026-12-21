<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 内容巡检定时命令
// +----------------------------------------------------------------------
// | 用法：
// |   php think msd:ai-content-inspect                     # 常态巡检（近 90 天，最多 50 件，只跑不达标）
// |   php think msd:ai-content-inspect --dry-run           # 预演：只算规则分与问题，不调 AI、不写表
// |   php think msd:ai-content-inspect --product=852       # 只跑单个商品（调试）
// |   php think msd:ai-content-inspect --limit=50 --mer=40
// |   php think msd:ai-content-inspect --backfill          # 一次性回填（忽略"同版本已处理"跳过规则）
// |   php think msd:ai-content-inspect --only=need|unscored|all
// |   php think msd:ai-content-inspect --from-days=90
// |   php think msd:ai-content-inspect --no-notify         # 只生成不通知（灰度期）
// |   php think msd:ai-content-inspect --ai=0              # 临时只跑规则（AI 总开关之外的第二道）
// |   php think msd:ai-content-inspect --json              # 输出 JSON 报告（运维/验收用）
// |
// | 约定（方案 04 文档 §八）：
// |   · 单次上限 50 件（--limit 可调到 500，但生产 crontab 固定 50）；
// |   · 单次执行硬上限 240s：超时正常退出（下轮 cron 继续，低分优先天然续跑）；
// |   · 同一商品同一内容版本只处理一次（uk_product_version 幂等，重复跑只更新不插重）；
// |   · 失败不阻塞：AI 失败写 failed，24h 后重试，超过 3 次转 give_up；
// |   · 不写任何商品表、不改审核状态。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\services\v6\content\AiContentInspectService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class MeishidaAiContentInspect extends Command
{
    /** 单次执行硬上限（秒） */
    const TIME_BUDGET = 240;

    protected function configure()
    {
        $this->setName('msd:ai-content-inspect')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '本次最多处理多少件（默认 50，最大 500）', 50)
            ->addOption('product', null, Option::VALUE_REQUIRED, '只跑指定商品 ID（调试用）', 0)
            ->addOption('mer', null, Option::VALUE_REQUIRED, '只跑指定商户；0=全部', 0)
            ->addOption('only', null, Option::VALUE_REQUIRED, 'need=只跑不达标 / unscored=只跑未评分 / all=全部', 'need')
            ->addOption('from-days', null, Option::VALUE_REQUIRED, '只扫近 N 天有更新的商品（默认 90）', 90)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只算规则分与问题，不调 AI、不写表（预演）')
            ->addOption('backfill', null, Option::VALUE_NONE, '一次性回填模式（按低分优先全量推进）')
            ->addOption('no-notify', null, Option::VALUE_NONE, '只生成建议，不发通知（灰度期用）')
            ->addOption('ai', null, Option::VALUE_REQUIRED, '1=允许调 AI（仍受开关/预算约束）/ 0=只跑规则', 1)
            ->addOption('json', null, Option::VALUE_NONE, '输出 JSON 报告')
            ->setDescription('每食达：AI 内容巡检（规则打分 + 逐段改写建议 + 通知；默认受开关约束）');
    }

    protected function execute(Input $input, Output $output)
    {
        $t0 = microtime(true);
        $limit = max(1, min(500, (int)$input->getOption('limit')));
        $productId = max(0, (int)$input->getOption('product'));
        $merId = max(0, (int)$input->getOption('mer'));
        $only = (string)$input->getOption('only');
        if (!in_array($only, ['need', 'unscored', 'all'], true)) {
            $only = 'need';
        }
        $fromDays = max(1, min(3650, (int)$input->getOption('from-days')));
        $dryRun = (bool)$input->getOption('dry-run');
        $backfill = (bool)$input->getOption('backfill');
        $notify = !$input->getOption('no-notify');
        $allowAi = (string)$input->getOption('ai') !== '0';
        $asJson = (bool)$input->getOption('json');

        /** @var AiContentInspectService $svc */
        $svc = app()->make(AiContentInspectService::class);

        $candidates = $svc->candidates([
            'limit' => $productId > 0 ? 1 : $limit,
            'product' => $productId,
            'mer' => $merId,
            'only' => $productId > 0 ? 'all' : $only,
            'from_days' => $fromDays,
        ]);

        $report = [
            'time' => date('Y-m-d H:i:s'),
            'dry_run' => $dryRun,
            'backfill' => $backfill,
            'of_parsed' => count($candidates),
            'scanned' => 0,
            'rules_ok' => 0,
            'ai_called' => 0,
            'ai_cached' => 0,
            'rules_only' => 0,
            'failed' => 0,
            'give_up' => 0,
            'skipped' => 0,
            'notified' => 0,
            'notify_skipped' => 0,
            'cost_cny' => 0.0,
            'timeout' => false,
            'elapsed_s' => 0.0,
            'details' => [],
        ];

        foreach ($candidates as $c) {
            if (!$dryRun && (microtime(true) - $t0) > self::TIME_BUDGET) {
                $report['timeout'] = true;
                break;
            }
            $pid = (int)$c['product_id'];
            $report['scanned']++;

            $res = $svc->inspect($pid, [
                'dry_run' => $dryRun,
                'allow_ai' => $allowAi,
                'notify' => $notify,
                'force' => $backfill,
                'backfill' => $backfill,
            ]);

            $status = (string)($res['status'] ?? '');
            if (!empty($res['skipped']) && $status === '') {
                $report['skipped']++;
            }
            if ($status === 'done') {
                if ((int)($res['score'] ?? 0) >= 75) {
                    $report['rules_ok']++;
                }
                if (!empty($res['ai_called'])) {
                    $report['ai_called']++;
                }
                if (!empty($res['cached'])) {
                    $report['ai_cached']++;
                }
            } elseif ($status === 'rules_only') {
                $report['rules_only']++;
            } elseif ($status === 'failed') {
                $report['failed']++;
            } elseif ($status === 'give_up') {
                $report['give_up']++;
            }
            if (($res['notify'] ?? '') === 'sent') {
                $report['notified']++;
            } elseif (in_array($res['notify'] ?? '', ['skipped'], true)) {
                $report['notify_skipped']++;
            }
            $report['cost_cny'] += (float)($res['cost_cny'] ?? 0.0);

            if ($asJson) {
                $report['details'][] = $res;
            }
        }

        $report['cost_cny'] = round($report['cost_cny'], 6);
        $report['elapsed_s'] = round(microtime(true) - $t0, 2);

        if ($asJson) {
            $output->writeln((string)json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $output->writeln(sprintf(
                '[%s] scanned=%d rules_ok=%d ai_called=%d ai_cached=%d rules_only=%d failed=%d give_up=%d skipped=%d notified=%d cost=¥%.4f elapsed=%.1fs%s',
                $report['time'],
                $report['scanned'],
                $report['rules_ok'],
                $report['ai_called'],
                $report['ai_cached'],
                $report['rules_only'],
                $report['failed'],
                $report['give_up'],
                $report['skipped'],
                $report['notified'],
                $report['cost_cny'],
                $report['elapsed_s'],
                $report['timeout'] ? ' TIMEOUT(下轮继续)' : ''
            ));
        }

        return 0;
    }
}
