<?php
// +----------------------------------------------------------------------
// | 每食达：挂单超时自动取消（默认 30 分钟）—— 支付监控批（agent-146）
// | 用法：php think msd:order-auto-cancel [--minutes=30] [--limit=200] [--dry-run]
// | 定时（部署时由运维安装，本批不安装）：
// |   */5 * * * * docker exec crmeb-mer sh -lc 'cd /var/www && php think msd:order-auto-cancel --minutes=30 >> runtime/msd_order_auto_cancel.log 2>&1'
// |
// | 候选（见 MeishidaOrderRepository::autoCancelQuery）：
// |   paid=0 且未删除、阶段 in (0,3)、排除预售/助力、排除 pay_type=7 线下待确认；
// |   超时判定：阶段 0 看 create_time；阶段 3 看 create_time 且 msd_stage_time（进入待支付时间）。
// |
// | 渠道判定（关键修正）：pay_type 不代表真实渠道，逐单调 B2bPayService::resolveOrderChannel(merIds)：
// |   - b2b     → B2b getorder 查单（9403201 无此单=B2b 时代自营单未支付 → 可取消）
// |   - offline → 撮合单无线上收款通道，不查微信，直接按超时取消
// |   - jsapi   → 自动查单（B2b 已配置先查 B2b；无此单再 V3 兜底，显式识别 ORDERNOTEXIST）
// |   - error   → fail-safe：不取消 + 落 autocancel_channel_error 告警
// |
// | 风控：已支付 → 不取消 + 按业务单号补单回放（pay_success_* 幂等）+ 复核落账；
// |       查询失败（网络/未知错误码）→ fail-safe 不取消 + autocancel_query_fail 告警下轮再试；
// |       取消后复核竞态 → autocancel_cancel_race 告警人工退款/补单。
// | 幂等：取消事务内以 paid=0 抢占组单行，重复执行只命中 already_cancelled。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaOrderRepository;
use app\common\repositories\meishida\MeishidaPayAlertRepository;
use app\common\services\pay\B2bPayService;
use app\common\services\pay\MeishidaPayRecoveryService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Log;

class MeishidaOrderAutoCancel extends Command
{
    protected function configure()
    {
        $this->setName('msd:order-auto-cancel')
            ->addOption('minutes', null, Option::VALUE_REQUIRED, '超时分钟数（默认 30）', 30)
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次处理上限（默认 200）', 200)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只列出候选/渠道/命中 SQL，不查微信、不取消')
            ->setDescription('每食达：挂单超时自动取消（渠道判定 + 取消前二次查微信，已支付则补单）');
    }

    protected function execute(Input $input, Output $output)
    {
        $minutes = max(1, (int)$input->getOption('minutes'));
        $limit = max(1, (int)$input->getOption('limit'));
        $dry = (bool)$input->getOption('dry-run');

        /** @var MeishidaOrderRepository $repo */
        $repo = app()->make(MeishidaOrderRepository::class);
        /** @var MeishidaPayAlertRepository $alertRepo */
        $alertRepo = app()->make(MeishidaPayAlertRepository::class);
        /** @var MeishidaPayRecoveryService $recovery */
        $recovery = app()->make(MeishidaPayRecoveryService::class);
        /** @var B2bPayService $b2b */
        $b2b = app()->make(B2bPayService::class);

        $cand = $repo->selectAutoCancelCandidates($minutes, $limit, $dry);
        $output->writeln('[msd:order-auto-cancel] minutes=' . $minutes . ' deadline=' . $cand['deadline']
            . ' stages=' . implode(',', $cand['stages'])
            . ' exclude_pay_types=' . implode(',', $cand['exclude_pay_types'])
            . ' exclude_activity=' . implode(',', $cand['exclude_activity_types'])
            . ' candidates=' . $cand['total']
            . ' scan_limit=' . $limit . ($dry ? ' DRY-RUN' : ''));

        if ($dry) {
            $output->writeln('SQL: ' . $cand['sql']);
            foreach ($cand['rows'] as $row) {
                $ch = $this->resolveChannel($b2b, (int)$row['group_order_id']);
                $output->writeln('CANDIDATE group_order_id=' . (int)$row['group_order_id']
                    . ' sn=' . $row['group_order_sn']
                    . ' stage=' . (int)($row['msd_trade_stage'] ?? 0)
                    . ' pay_type=' . (int)$row['pay_type']
                    . ' pay_price=' . $row['pay_price']
                    . ' channel=' . $ch['channel'] . ($ch['reason'] !== '' ? '(' . $ch['reason'] . ')' : '')
                    . ' create_time=' . $row['create_time']);
            }
            $output->writeln('dry-run: 未查询微信、未取消任何订单；命中=' . $cand['total'] . '（展示 ' . count($cand['rows']) . ' 条）');
            return 0;
        }

        $canceled = 0;
        $skippedPaid = 0;
        $skippedQueryError = 0;
        $skippedChannelError = 0;
        $failed = 0;
        $replayed = 0;

        foreach ($cand['rows'] as $row) {
            $gid = (int)$row['group_order_id'];
            $sn = (string)$row['group_order_sn'];
            $payType = (int)$row['pay_type'];
            try {
                // ① 渠道判定（pay_type 不代表真实渠道）
                $ch = $this->resolveChannel($b2b, $gid);
                $channel = $ch['channel'];
                if ($channel === 'error') {
                    $skippedChannelError++;
                    $alertRepo->recordFailure([
                        'alert_type' => 'autocancel_channel_error',
                        'reason' => 'resolve_error',
                        'out_trade_no' => $sn,
                        'biz_type' => 'order',
                        'errmsg' => mb_substr((string)($ch['msg'] ?? '渠道判定失败'), 0, 500),
                        'raw' => 'auto-cancel channel sn=' . $sn,
                        'escalate' => false,
                    ]);
                    $output->writeln('SKIP_CHANNEL_ERROR gid=' . $gid . ' sn=' . $sn . ' err=' . ($ch['msg'] ?? ''));
                    continue;
                }

                // ② 关键风控：取消前二次查微信（offline 渠道无线上收款，直接取消）
                if ($channel === 'offline') {
                    $this->cancelOne($repo, $recovery, $alertRepo, $output, $row, $minutes,
                        ['state' => 'offline', 'source' => 'none'], $channel);
                    $canceled++;
                    continue;
                }
                if ($channel === 'b2b') {
                    $state = $recovery->paidStateB2b($sn);
                } else {
                    // jsapi / 未知：B2b 已配置先查 B2b，无此单再 V3 兜底（含 ORDERNOTEXIST）
                    $state = $recovery->paidState($sn, $payType);
                }

                if ($state['state'] === 'paid') {
                    // 微信已支付但本地未落账 → 不取消 + 补单
                    $payInfo = [
                        'transaction_id' => (string)($state['data']['wxpay_transaction_id'] ?? $state['data']['transaction_id'] ?? ''),
                        'total_fee' => (int)($state['data']['amount']['order_amount'] ?? 0),
                    ];
                    $replay = $recovery->replay($sn, $payInfo);
                    $skippedPaid++;
                    if ($replay['ok']) {
                        $replayed++;
                        $output->writeln('SKIP_PAID_REPLAYED gid=' . $gid . ' sn=' . $sn . ' biz=' . $replay['biz']
                            . ' channel=' . $channel);
                    } else {
                        $alertRepo->recordFailure([
                            'alert_type' => 'autocancel_replay_fail',
                            'reason' => 'replay_failed',
                            'out_trade_no' => $sn,
                            'biz_type' => (string)($replay['biz'] ?? ''),
                            'errmsg' => '微信已支付但补单未生效：' . ($replay['reason'] ?? 'unknown'),
                            'raw' => 'auto-cancel replay sn=' . $sn,
                        ]);
                        $output->writeln('SKIP_PAID_REPLAY_FAIL gid=' . $gid . ' sn=' . $sn
                            . ' channel=' . $channel . ' reason=' . ($replay['reason'] ?? '') . ' msg=' . ($replay['msg'] ?? ''));
                    }
                    continue;
                }
                if ($state['state'] === 'error') {
                    // 查询失败一律不取消（fail-safe），下轮再试
                    $skippedQueryError++;
                    $alertRepo->recordFailure([
                        'alert_type' => 'autocancel_query_fail',
                        'reason' => ((string)($state['source'] ?? 'none')) . '_query_error',
                        'out_trade_no' => $sn,
                        'biz_type' => 'order',
                        'errmsg' => mb_substr((string)($state['errmsg'] ?? '微信查单失败'), 0, 500),
                        'raw' => 'auto-cancel query sn=' . $sn . ' source=' . ($state['source'] ?? '') . ' channel=' . $channel,
                        'escalate' => false,
                    ]);
                    $output->writeln('SKIP_QUERY_ERROR gid=' . $gid . ' sn=' . $sn
                        . ' channel=' . $channel . ' source=' . ($state['source'] ?? '') . ' err=' . ($state['errmsg'] ?? ''));
                    continue;
                }

                // ③ 未支付/已关闭/查无此单 → 先关微信侧订单（best-effort，仅 B2b 渠道），再事务化本地关单
                if ($channel === 'b2b' && $state['state'] === 'unpaid') {
                    try {
                        $b2b->closeOrder($sn);
                        Log::info('[msd:order-auto-cancel] b2b close order sn=' . $sn);
                    } catch (\Throwable $e) {
                        // 关单失败不阻断本地取消：getorder 已确认未支付，微信侧订单会自然过期
                        Log::warning('[msd:order-auto-cancel] b2b close fail sn=' . $sn . ' ' . $e->getMessage());
                    }
                }
                $this->cancelOne($repo, $recovery, $alertRepo, $output, $row, $minutes, $state, $channel);
                $canceled++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('[msd:order-auto-cancel] gid=' . $gid . ' sn=' . $sn . ' err=' . $e->getMessage());
                $output->writeln('FAILED gid=' . $gid . ' sn=' . $sn . ' msg=' . $e->getMessage());
            }
        }

        $summary = 'scanned=' . count($cand['rows'])
            . ' canceled=' . $canceled
            . ' skipped_paid=' . $skippedPaid
            . ' replayed=' . $replayed
            . ' skipped_query_error=' . $skippedQueryError
            . ' skipped_channel_error=' . $skippedChannelError
            . ' failed=' . $failed
            . ' minutes=' . $minutes;
        $output->writeln($summary);
        Log::info('[msd:order-auto-cancel] ' . $summary);
        return 0;
    }

    /**
     * 渠道判定：按订单涉及商户调 resolveOrderChannel（b2b / offline / jsapi）
     * @return array{channel:string,reason:string,msg:string,mer_ids:array}
     */
    private function resolveChannel(B2bPayService $b2b, int $groupId): array
    {
        try {
            $merIds = Db::name('store_order')->where('group_order_id', $groupId)
                ->where('is_del', 0)->column('mer_id');
            $info = $b2b->resolveOrderChannel($merIds);
            return [
                'channel' => (string)($info['channel'] ?? 'jsapi'),
                'reason' => (string)($info['reason'] ?? ''),
                'msg' => (string)($info['msg'] ?? ''),
                'mer_ids' => $merIds,
            ];
        } catch (\Throwable $e) {
            Log::warning('[msd:order-auto-cancel] channel resolve fail gid=' . $groupId . ' ' . $e->getMessage());
            return ['channel' => 'error', 'reason' => 'resolve_error', 'msg' => $e->getMessage(), 'mer_ids' => []];
        }
    }

    /**
     * 事务化取消 + 取消后复核（竞态告警）
     * @param array $state 查单结果（offline 渠道传 state=offline）
     */
    private function cancelOne(
        MeishidaOrderRepository $repo,
        MeishidaPayRecoveryService $recovery,
        MeishidaPayAlertRepository $alertRepo,
        Output $output,
        array $row,
        int $minutes,
        array $state,
        string $channel
    ): void {
        $gid = (int)$row['group_order_id'];
        $sn = (string)$row['group_order_sn'];
        $res = $repo->systemCancelUnpaidGroup($gid, '订单超时' . $minutes . '分钟未支付，系统自动关闭');
        if (!$res['canceled']) {
            $output->writeln('SKIP_STATE_CHANGED gid=' . $gid . ' sn=' . $sn . ' reason=' . $res['reason']);
            return;
        }
        $output->writeln('CANCELED gid=' . $gid . ' sn=' . $sn
            . ' channel=' . $channel . ' state=' . ($state['state'] ?? '') . '/' . ($state['source'] ?? ''));
        // 取消后复核：极小概率竞态（查询与支付并发）→ 告警人工处置
        $after = $recovery->verifyLocalPaid($sn);
        if (!empty($after['paid'])) {
            $alertRepo->recordFailure([
                'alert_type' => 'autocancel_cancel_race',
                'reason' => 'paid_after_cancel',
                'out_trade_no' => $sn,
                'biz_type' => 'order',
                'errmsg' => '取消成功后复核检测到已支付（查询与支付并发竞态），需人工退款或补单',
                'raw' => 'auto-cancel race sn=' . $sn . ' channel=' . $channel,
            ]);
            $output->writeln('WARN_RACE_PAID gid=' . $gid . ' sn=' . $sn);
        }
    }
}
