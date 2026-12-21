<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约定时任务业务逻辑 T1–T4（B7）
// | OWNER: b3-be-flow-b
// | T1 打单超时：灰度同城已支付 wait_print；基准=pay_time（缺省 create_time）；
// |              >=15min 提醒商户，>=30min 升级运营；写站内 + notify_log（幂等：同 order+stage 当日一次）。
// | T2 收货截止：今日 delivery_date 且 status∈(draft,sorting) 的批次 + 已打单未收货(printed 未归批)订单；
// |              receive_deadline 到点后告警平台（notify_log）+ 商户站内；幂等（同 biz_id 当日一次）。
// | T3 发车：batch.status=handed 且 depart_at<=now → delivering；订单 handed→delivering（不覆盖 delivered/signed）；不写新节点。
// | T4 送达超时：deadline=delivery_date+18:00；handed/delivering 过点未送达、delivered 晚于 deadline；
// |              建 overdue 异常（settle_frozen=0 不冻结）+ notify_log 平台预警；不阻断送达/签收；同 order+type 未结案去重。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use app\common\repositories\meishida\LogisticsExceptionRepository;
use app\common\repositories\meishida\NotifyConfigRepository;
use think\facade\Db;
use think\facade\Log;

class LogisticsTaskService
{
    /** @var LogisticsConfigService */
    protected $config;

    public function __construct(?LogisticsConfigService $config = null)
    {
        $this->config = $config ?: app()->make(LogisticsConfigService::class);
    }

    /**
     * 依次/按需执行 T1–T4
     * @param string $only 空=全部；T1/T2/T3/T4
     * @param bool $dryRun 只统计不写库
     * @return array{generatedAt:string,dryRun:bool,tasks:array}
     */
    public function run(string $only = '', bool $dryRun = false): array
    {
        $only = strtoupper(trim($only));
        $tasks = [];
        foreach (['T1', 'T2', 'T3', 'T4'] as $t) {
            if ($only !== '' && $only !== $t) continue;
            $method = 'run' . $t;
            try {
                $tasks[$t] = $this->{$method}($dryRun);
            } catch (\Throwable $e) {
                try {
                    Log::error('B3 logistics task ' . $t . ' failed: ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
                $tasks[$t] = ['task' => $t, 'error' => $e->getMessage(), 'candidates' => 0];
            }
        }
        return ['generatedAt' => LogisticsSupport::now(), 'dryRun' => $dryRun, 'tasks' => $tasks];
    }

    // ==================================================================
    // T1 打单超时
    // ==================================================================
    public function runT1(bool $dryRun = false): array
    {
        $now = time();
        $todayStart = strtotime(date('Y-m-d 00:00:00', $now));
        $grayMerIds = $this->config->gray()['merIds'];
        $q = Db::name('store_order')->where('paid', 1)->where('is_del', 0)
            ->where('city_delivery_type', 3)->where('logistics_status', 'wait_print');
        if ($grayMerIds) $q->whereIn('mer_id', $grayMerIds);
        $orders = $q->field('order_id,order_sn,uid,mer_id,pay_time,create_time,pay_price')->order('order_id asc')->select()->toArray();

        $items = [];
        $reminded = 0;
        $escalated = 0;
        $skipped = 0;
        foreach ($orders as $o) {
            $refStr = (string)(($o['pay_time'] ?? '') ?: ($o['create_time'] ?? ''));
            $ref = $refStr !== '' ? strtotime($refStr) : 0;
            if ($ref <= 0) continue;
            $minutes = (int)floor(($now - $ref) / 60);
            if ($minutes < 15) continue;
            $stage = $minutes >= 30 ? 'escalate_ops' : 'remind_merchant';
            $orderSn = (string)$o['order_sn'];
            $merId = (int)$o['mer_id'];
            $item = ['orderSn' => $orderSn, 'merId' => $merId, 'minutes' => $minutes, 'stage' => $stage, 'payTime' => (string)($o['pay_time'] ?? '')];
            if ($dryRun) {
                if ($stage === 'escalate_ops') $escalated++; else $reminded++;
                $items[] = $item;
                continue;
            }
            // 幂等：同 order + 同 stage 当日已写则跳过
            $exists = (int)Db::name('meishida_notify_log')->where('notify_key', 't1_print_timeout')
                ->where('biz_id', $orderSn)->where('result', $stage)
                ->where('create_time', '>=', $todayStart)->count();
            if ($exists > 0) {
                $skipped++;
                $items[] = $item + ['skipped' => true];
                continue;
            }
            $merchantUid = LogisticsSupport::merchantOwnerUid($merId);
            $merName = LogisticsSupport::merchantName($merId);
            $title = $stage === 'escalate_ops' ? '打单超时升级（30min+）' : '打单超时提醒（15min+）';
            $content = '订单 ' . $orderSn . ' 已支付 ' . $minutes . ' 分钟仍未打单，请尽快备货/打单，避免影响 08:00 档发车';
            if ($merchantUid > 0) {
                try {
                    app()->make(LogisticsNotifyService::class)->inApp(
                        $merchantUid,
                        'logistics_task',
                        $title,
                        $content,
                        '/pages/meishida-logistics/merchant-orders?orderSn=' . urlencode($orderSn),
                        $merId
                    );
                } catch (\Throwable $e) {
                }
            }
            try {
                app()->make(NotifyConfigRepository::class)->log([
                    'notify_key' => 't1_print_timeout',
                    'uid' => $merchantUid,
                    'biz_id' => $orderSn,
                    'result' => $stage,
                    'remark' => mb_substr('T1 打单超时 ' . $minutes . 'min（商户：' . $merName . '）；' . $content, 0, 255),
                ]);
            } catch (\Throwable $e) {
            }
            if ($stage === 'escalate_ops') $escalated++; else $reminded++;
            $items[] = $item + ['merchantUid' => $merchantUid];
        }
        return [
            'task' => 'T1',
            'checked' => count($orders),
            'candidates' => count($items),
            'reminded' => $reminded,
            'escalated' => $escalated,
            'skipped' => $skipped,
            'items' => $items,
        ];
    }

    // ==================================================================
    // T2 收货截止
    // ==================================================================
    public function runT2(bool $dryRun = false): array
    {
        $now = time();
        $today = date('Y-m-d', $now);
        $todayStart = strtotime($today . ' 00:00:00');
        $deadlineStr = $today . ' ' . $this->config->receiveDeadline('morning') . ':00';
        $deadline = strtotime($deadlineStr);
        if ($now < $deadline) {
            return [
                'task' => 'T2',
                'deadline' => $deadlineStr,
                'skipped' => 1,
                'reason' => 'before_receive_deadline',
                'candidates' => 0,
                'warned' => 0,
                'items' => [],
            ];
        }
        $grayMerIds = $this->config->gray()['merIds'];
        $items = [];
        $warned = 0;
        $skipped = 0;

        // 1) 今日未集货批次（draft/sorting）
        $batches = Db::name('msd_logistics_batch')->where('delivery_date', $today)
            ->whereIn('status', ['draft', 'sorting'])->order('batch_no asc')->select()->toArray();
        foreach ($batches as $b) {
            $bizId = (string)$b['batch_no'];
            $item = ['type' => 'batch', 'bizId' => $bizId, 'stationCode' => (string)$b['station_code'], 'status' => (string)$b['status'], 'orderCount' => (int)$b['order_count']];
            if ($dryRun) {
                $warned++;
                $items[] = $item;
                continue;
            }
            $exists = (int)Db::name('meishida_notify_log')->where('notify_key', 't2_receive_overdue')
                ->where('biz_id', $bizId)->where('create_time', '>=', $todayStart)->count();
            if ($exists > 0) {
                $skipped++;
                $items[] = $item + ['skipped' => true];
                continue;
            }
            try {
                app()->make(NotifyConfigRepository::class)->log([
                    'notify_key' => 't2_receive_overdue',
                    'uid' => 0,
                    'biz_id' => $bizId,
                    'result' => 'platform_warn',
                    'remark' => mb_substr('T2 收货截止 ' . $deadlineStr . '：批次 ' . $bizId . ' 仍为 ' . $b['status'] . '（未集货完成），请平台跟进', 0, 255),
                ]);
            } catch (\Throwable $e) {
            }
            $warned++;
            $items[] = $item;
        }

        // 2) 已打单未收货订单（缺货候选）
        $q = Db::name('store_order')->where('paid', 1)->where('is_del', 0)
            ->where('city_delivery_type', 3)->where('logistics_status', 'printed')
            ->where('logistics_batch_no', '');
        if ($grayMerIds) $q->whereIn('mer_id', $grayMerIds);
        $orders = $q->field('order_id,order_sn,uid,mer_id,pay_time,create_time')->order('order_id asc')->select()->toArray();
        foreach ($orders as $o) {
            $orderSn = (string)$o['order_sn'];
            $merId = (int)$o['mer_id'];
            $item = ['type' => 'order', 'bizId' => $orderSn, 'merId' => $merId];
            if ($dryRun) {
                $warned++;
                $items[] = $item;
                continue;
            }
            $exists = (int)Db::name('meishida_notify_log')->where('notify_key', 't2_receive_overdue')
                ->where('biz_id', $orderSn)->where('create_time', '>=', $todayStart)->count();
            if ($exists > 0) {
                $skipped++;
                $items[] = $item + ['skipped' => true];
                continue;
            }
            $merchantUid = LogisticsSupport::merchantOwnerUid($merId);
            if ($merchantUid > 0) {
                try {
                    app()->make(LogisticsNotifyService::class)->inApp(
                        $merchantUid,
                        'logistics_task',
                        '收货截止提醒',
                        '订单 ' . $orderSn . ' 已打单但尚未送仓收货（收货截止 ' . $deadlineStr . '），请尽快送仓，否则视为缺货候选',
                        '/pages/meishida-logistics/merchant-orders?orderSn=' . urlencode($orderSn),
                        $merId
                    );
                } catch (\Throwable $e) {
                }
            }
            try {
                app()->make(NotifyConfigRepository::class)->log([
                    'notify_key' => 't2_receive_overdue',
                    'uid' => $merchantUid,
                    'biz_id' => $orderSn,
                    'result' => 'platform_warn',
                    'remark' => mb_substr('T2 收货截止 ' . $deadlineStr . '：订单 ' . $orderSn . ' 已打单未收货（缺货候选）', 0, 255),
                ]);
            } catch (\Throwable $e) {
            }
            $warned++;
            $items[] = $item + ['merchantUid' => $merchantUid];
        }

        return [
            'task' => 'T2',
            'deadline' => $deadlineStr,
            'checked' => count($batches) + count($orders),
            'candidates' => count($items),
            'warned' => $warned,
            'skipped' => $skipped,
            'items' => $items,
        ];
    }

    // ==================================================================
    // T3 发车
    // ==================================================================
    public function runT3(bool $dryRun = false): array
    {
        $now = LogisticsSupport::now();
        $batches = Db::name('msd_logistics_batch')->where('status', 'handed')
            ->where('depart_at', '<=', $now)->order('batch_id asc')->select()->toArray();
        $moved = 0;
        $ordersMoved = 0;
        $items = [];
        foreach ($batches as $b) {
            $batchNo = (string)$b['batch_no'];
            $orderSns = Db::name('msd_logistics_tag')->where('batch_no', $batchNo)->where('tag_seq', 0)
                ->where('status', '<>', 'void')->column('order_sn');
            $orderSns = array_values(array_filter(array_map('strval', $orderSns)));
            if ($dryRun) {
                $would = 0;
                if ($orderSns) {
                    $would = (int)Db::name('store_order')->whereIn('order_sn', $orderSns)->where('logistics_status', 'handed')->count();
                }
                $moved++;
                $ordersMoved += $would;
                $items[] = ['batchNo' => $batchNo, 'departAt' => (string)$b['depart_at'], 'orders' => $would];
                continue;
            }
            // CAS handed → delivering
            $ok = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->where('status', 'handed')
                ->update(['status' => 'delivering', 'update_time' => $now]) > 0;
            if (!$ok) continue;
            $moved++;
            $cnt = 0;
            if ($orderSns) {
                // 订单 handed → delivering；不覆盖已 delivered/signed（先送达后 T3 的场景）
                $cnt = (int)Db::name('store_order')->whereIn('order_sn', $orderSns)
                    ->where('logistics_status', 'handed')
                    ->update(['logistics_status' => 'delivering', 'logistics_updated_at' => $now]);
            }
            $ordersMoved += $cnt;
            $items[] = ['batchNo' => $batchNo, 'departAt' => (string)$b['depart_at'], 'orders' => $cnt];
        }
        return [
            'task' => 'T3',
            'checked' => count($batches),
            'batchesMoved' => $moved,
            'ordersMoved' => $ordersMoved,
            'items' => $items,
        ];
    }

    // ==================================================================
    // T4 送达超时（overdue，不冻结）
    // ==================================================================
    public function runT4(bool $dryRun = false): array
    {
        $now = time();
        $nowStr = date('Y-m-d H:i:s', $now);
        $batches = Db::name('msd_logistics_batch')->whereIn('status', ['handed', 'delivering', 'delivered', 'done', 'exception'])
            ->order('batch_id asc')->select()->toArray();
        $items = [];
        $created = 0;
        $existing = 0;
        $skipped = 0;

        foreach ($batches as $b) {
            $deadline = LogisticsSupport::deadlineForBatch($b);
            if (strtotime($deadline) >= $now) continue; // 未到截止时刻
            $batchNo = (string)$b['batch_no'];
            $tags = Db::name('msd_logistics_tag')->where('batch_no', $batchNo)->where('tag_seq', 0)
                ->where('status', '<>', 'void')->field('order_sn,tag_no,order_id')->select()->toArray();
            if (!$tags) continue;
            $tagBySn = [];
            $orderSns = [];
            foreach ($tags as $t) {
                $sn = (string)$t['order_sn'];
                if ($sn === '') continue;
                $tagBySn[$sn] = $t;
                $orderSns[] = $sn;
            }
            $orderSns = array_values(array_unique($orderSns));
            if (!$orderSns) continue;
            $orders = Db::name('store_order')->whereIn('order_sn', $orderSns)->where('is_del', 0)
                ->field('order_id,order_sn,uid,mer_id,status,logistics_status,logistics_batch_no,logistics_no')
                ->select()->toArray();
            foreach ($orders as $o) {
                $sn = (string)$o['order_sn'];
                $ls = (string)$o['logistics_status'];
                if (!in_array($ls, ['handed', 'delivering', 'delivered'], true)) continue;
                $deliveredAt = '';
                if ($ls === 'delivered') {
                    $dn = Db::name('msd_logistics_node')->where('order_sn', $sn)->where('node', 'delivered')
                        ->where('op', 'advance')->find();
                    $deliveredAt = (string)($dn['scanned_at'] ?? '');
                    // 准时送达（<= deadline）→ 不判超时
                    if ($deliveredAt !== '' && !LogisticsSupport::isLate($deliveredAt, $deadline)) continue;
                }
                // 幂等：已有未结案 overdue
                $open = Db::name('msd_logistics_exception')->where('order_sn', $sn)->where('type', 'overdue')
                    ->whereIn('status', [0, 1, 2])->order('exception_id', 'desc')->find();
                if ($open) {
                    $existing++;
                    $items[] = ['orderSn' => $sn, 'batchNo' => $batchNo, 'status' => $ls, 'deadline' => $deadline, 'existingExceptionNo' => (string)$open['exception_no']];
                    continue;
                }
                $refTime = $ls === 'delivered' ? ($deliveredAt !== '' ? $deliveredAt : $nowStr) : $nowStr;
                $lateMinutes = 0;
                if (strtotime($refTime) > strtotime($deadline)) {
                    $lateMinutes = max(1, (int)ceil((strtotime($refTime) - strtotime($deadline)) / 60));
                }
                $item = ['orderSn' => $sn, 'batchNo' => $batchNo, 'status' => $ls, 'deadline' => $deadline, 'lateMinutes' => $lateMinutes];
                if ($dryRun) {
                    $created++;
                    $items[] = $item + ['dryRun' => true];
                    continue;
                }
                $tag = $tagBySn[$sn] ?? [];
                $desc = $ls === 'delivered'
                    ? '送达超时：承诺 ' . $deadline . '，实际 ' . ($deliveredAt !== '' ? $deliveredAt : $refTime) . '，超时 ' . $lateMinutes . ' 分钟'
                    : '送达超时：承诺 ' . $deadline . '，截至 ' . $nowStr . ' 仍未送达（当前 ' . $ls . '）';
                $evidence = [
                    'deadline' => $deadline,
                    'batchNo' => $batchNo,
                    'statusAtCheck' => $ls,
                    'deliveredAt' => $ls === 'delivered' ? ($deliveredAt !== '' ? $deliveredAt : null) : null,
                    'lateMinutes' => $lateMinutes,
                    'overdueMinutes' => max(0, (int)floor(($now - strtotime($deadline)) / 60)),
                ];
                try {
                    $r = app()->make(LogisticsExceptionRepository::class)->create([
                        'order_sn' => $sn,
                        'order_id' => (int)$o['order_id'],
                        'batch_no' => $batchNo,
                        'tag_no' => (string)($tag['tag_no'] ?? $sn),
                        'node' => $ls === 'delivered' ? 'delivered' : 'handed_over',
                        'type' => 'overdue',
                        'severity' => 1,
                        'description' => $desc,
                        'evidence' => $evidence,
                        'reporter_uid' => 0,
                        'reporter_no' => 'system',
                        'reporter_role' => 'system',
                        'responsible' => 'courier',
                        'settle_frozen' => 0,
                        'reported_at' => $nowStr,
                    ]);
                } catch (\Throwable $e) {
                    $skipped++;
                    $items[] = $item + ['error' => $e->getMessage()];
                    continue;
                }
                if (!empty($r['dup'])) {
                    $existing++;
                    $items[] = $item + ['existingExceptionNo' => (string)($r['exceptionNo'] ?? '')];
                    continue;
                }
                $created++;
                $excRow = $r['exception'] ?? null;
                if ($excRow) {
                    try {
                        app()->make(LogisticsStateService::class)->onException($sn, ['exception' => $excRow, 'role' => 'system', 'write_node' => true]);
                    } catch (\Throwable $e) {
                    }
                }
                try {
                    app()->make(NotifyConfigRepository::class)->log([
                        'notify_key' => 't4_overdue',
                        'uid' => 0,
                        'biz_id' => $sn,
                        'result' => 'platform_warn',
                        'remark' => mb_substr('T4 送达超时：订单 ' . $sn . '（' . $ls . '，承诺 ' . $deadline . '，超时 ' . $lateMinutes . ' 分钟）；异常单 ' . (string)($r['exceptionNo'] ?? ''), 0, 255),
                    ]);
                } catch (\Throwable $e) {
                }
                $items[] = $item + ['exceptionNo' => (string)($r['exceptionNo'] ?? '')];
            }
        }

        return [
            'task' => 'T4',
            'checkedBatches' => count($batches),
            'candidates' => count($items),
            'created' => $created,
            'existing' => $existing,
            'skipped' => $skipped,
            'items' => $items,
        ];
    }
}
