<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 打单中心（GET /v6/api/fulfill/print/list）
// +----------------------------------------------------------------------
// | 老板任务书第 5 项：面单 / 拣货单 / 交接单 / 回单列表（按批次）。
// | 数据源（两张表**不要混用**，已上线代码注释明确区分）：
// |   面单 label   → eb_msd_logistics_tag（B3 客户端标签/面单，tag_seq=0 主单）
// |   拣货/交接/回单 → eb_meishida_print_task（b2-print 平台打单任务台账，
// |                   doc_type=pick/handover/receipt，biz_type=batch/order）
// |   打印设备     → eb_meishida_print_device（0 行也要正常空态）
// | 口径：同批次/同日期筛选；回单缺件（无运单号或无回单图）单独统计 pending。
// | 只读：本类只有 SELECT（打印/补打写操作走旧 /sys/meishida/print/*，V6 不在本批开放）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\PrintTaskRepository;
use think\facade\Db;

class V6FulfillPrintCenterService
{
    const PRINT_DOC_TYPES = ['pick', 'handover', 'receipt'];
    const TABS = ['label' => '面单', 'pick' => '拣货单', 'handover' => '交接单', 'receipt' => '回单'];

    /**
     * @param array $params tab/batch_no/date/status/mer_id/page/pageSize
     * @return array{error:array}|array{data:array,degraded:array,degraded_detail:array}
     */
    public function printList(array $params): array
    {
        $degraded = [];
        $detail = [];
        $tab = trim((string)($params['tab'] ?? ''));
        if ($tab === '') {
            $tab = 'label';
        }
        if (!isset(self::TABS[$tab])) {
            return ['error' => ['field' => 'tab', 'msg' => 'tab 只支持：' . implode('/', array_keys(self::TABS))]];
        }
        $date = trim((string)($params['date'] ?? ''));
        if ($date !== '' && !V6FulfillHelper::isDate($date)) {
            return ['error' => ['field' => 'date', 'msg' => 'date 格式应为 YYYY-MM-DD']];
        }
        $batchNo = trim((string)($params['batch_no'] ?? ''));
        $status = trim((string)($params['status'] ?? ''));
        $merId = (int)($params['mer_id'] ?? 0);
        [$page, $pageSize] = V6Support::pageParams(app('request'));

        // 日期 → 批次号集合（面单表无 delivery_date）
        $dateBatchNos = null;
        if ($date !== '') {
            try {
                $dateBatchNos = array_values(array_filter(array_map('strval', (array)Db::name('msd_logistics_batch')
                    ->where('delivery_date', $date)->column('batch_no'))));
            } catch (\Throwable $e) {
                $dateBatchNos = [];
                V6FulfillHelper::degrade($degraded, $detail, 'fulfill.print.batch_unavailable', '批次按日期过滤失败：' . mb_substr($e->getMessage(), 0, 120));
            }
        }

        $data = [];
        if ($tab === 'label') {
            $data = $this->labels($batchNo, $dateBatchNos, $status, $merId, $page, $pageSize, $degraded, $detail);
        } else {
            $data = $this->printTasks($tab, $batchNo, $status, $merId, $date, $page, $pageSize, $degraded, $detail);
        }

        // ---- 各 Tab 真值计数 ----
        $counts = [];
        foreach (array_keys(self::TABS) as $key) {
            try {
                if ($key === 'label') {
                    $counts[$key] = $this->labelCount($batchNo, $dateBatchNos, $status, $merId);
                } else {
                    $counts[$key] = $this->taskCount($key, $batchNo, $status, $merId, $date);
                }
            } catch (\Throwable $e) {
                $counts[$key] = null;
                V6FulfillHelper::degrade($degraded, $detail, 'fulfill.print.count_failed', '「' . self::TABS[$key] . '」计数失败：' . mb_substr($e->getMessage(), 0, 120));
            }
        }

        // ---- 设备（0 行正常空态）----
        $devices = [];
        try {
            $drows = Db::name('meishida_print_device')->where('is_del', 0)->limit(100)->select()->toArray();
            foreach ($drows as $d) {
                $devices[] = [
                    'device_id' => (int)$d['device_id'],
                    'device_no' => (string)($d['device_no'] ?? ''),
                    'device_name' => V6FulfillHelper::str($d['device_name'] ?? null),
                    'mer_id' => (int)($d['mer_id'] ?? 0),
                    'warehouse_code' => V6FulfillHelper::str($d['warehouse_code'] ?? null),
                    'purpose' => (string)($d['purpose'] ?? ''),
                    'paper' => (string)($d['paper'] ?? ''),
                    'driver' => (string)($d['driver'] ?? ''),
                    'online_status' => (int)($d['online_status'] ?? 0),
                    'online_status_text' => [0 => '离线', 1 => '在线', 2 => '未检测'][(int)($d['online_status'] ?? 2)] ?? '未检测',
                    'last_online_at' => V6FulfillHelper::str($d['last_online_at'] ?? null),
                    'status' => (int)($d['status'] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.print.device_unavailable', '打印设备表读取失败：' . mb_substr($e->getMessage(), 0, 120));
        }
        if ($devices === []) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.print.device_empty', 'eb_meishida_print_device 无记录：打印设备为空（需运营先登记打印机）');
        }

        // ---- 回单缺件统计（面单侧真值）----
        $receiptPending = null;
        try {
            $q = Db::name('msd_logistics_tag')->where('tag_seq', 0)->where('status', '<>', 'void');
            if ($batchNo !== '') {
                $q->where('batch_no', $batchNo);
            } elseif (is_array($dateBatchNos)) {
                if (!$dateBatchNos) {
                    $q->whereRaw('1 = 0');
                } else {
                    $q->whereIn('batch_no', $dateBatchNos);
                }
            }
            $tags = $q->field('order_sn,batch_no,waybill_no,receipt_images,receipt_uploaded_at,receipt_verify_status')->limit(5000)->select()->toArray();
            $pending = 0;
            foreach ($tags as $t) {
                $imgs = json_decode((string)($t['receipt_images'] ?? ''), true);
                $hasImg = is_array($imgs) && count($imgs) > 0;
                $hasWaybill = trim((string)($t['waybill_no'] ?? '')) !== '';
                if (!$hasImg || !$hasWaybill) {
                    $pending++;
                }
            }
            $receiptPending = [
                'tag_total' => count($tags),
                'pending_count' => $pending,
                'basis' => 'waybill_no 为空 或 receipt_images 为空 → 计入待补回单',
            ];
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.print.receipt_unavailable', '回单缺件统计失败：' . mb_substr($e->getMessage(), 0, 120));
        }

        if ((int)($data['total'] ?? 0) === 0) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.print.' . $tab . '_empty', '「' . self::TABS[$tab] . '」当前无记录（真实 0；本域打印/批次链路尚未产生数据）');
        }

        $out = V6Support::pageEnvelope((array)($data['list'] ?? []), (int)($data['total'] ?? 0), $page, $pageSize, [
            'tab' => $tab,
            'tab_label' => self::TABS[$tab],
            'counts' => $counts,
            'devices' => $devices,
            'receipt_pending' => $receiptPending,
            'batch_no' => $batchNo !== '' ? $batchNo : null,
            'date' => $date !== '' ? $date : null,
            'server_time' => V6Support::nowString(),
            'timezone' => V6FulfillHelper::TZ,
            'caliber' => [
                'label_source' => 'eb_msd_logistics_tag（tag_seq=0 主单；状态 created/printed/scanned/void）',
                'pick_source' => 'eb_meishida_print_task doc_type=pick',
                'handover_source' => 'eb_meishida_print_task doc_type=handover（交接单打印台账）',
                'receipt_source' => 'eb_meishida_print_task doc_type=receipt',
                'device_source' => 'eb_meishida_print_device',
                'note' => '面单(标签) 与 拣货/交接/回单 是两张不同的表（eb_msd_* vs eb_meishida_*），已上线代码注释明确要求勿混用',
            ],
        ]);
        return ['data' => $out, 'degraded' => V6FulfillHelper::degradedList($degraded), 'degraded_detail' => $detail];
    }

    // ==================================================================
    // 面单（eb_msd_logistics_tag）
    // ==================================================================

    private function labelQuery(string $batchNo, $dateBatchNos, string $status, int $merId)
    {
        $q = Db::name('msd_logistics_tag')->where('tag_seq', 0);
        if ($batchNo !== '') {
            $q->where('batch_no', $batchNo);
        } elseif (is_array($dateBatchNos)) {
            if (!$dateBatchNos) {
                $q->whereRaw('1 = 0');
            } else {
                $q->whereIn('batch_no', $dateBatchNos);
            }
        }
        if ($status !== '') {
            $q->where('status', $status);
        }
        if ($merId > 0) {
            $q->where('mer_id', $merId);
        }
        return $q;
    }

    private function labelCount(string $batchNo, $dateBatchNos, string $status, int $merId): int
    {
        return (int)$this->labelQuery($batchNo, $dateBatchNos, $status, $merId)->count();
    }

    private function labels(string $batchNo, $dateBatchNos, string $status, int $merId, int $page, int $pageSize, array &$degraded, array &$detail): array
    {
        try {
            $total = $this->labelCount($batchNo, $dateBatchNos, $status, $merId);
            $rows = $this->labelQuery($batchNo, $dateBatchNos, $status, $merId)
                ->order('tag_id desc')->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.print.label_unavailable', '面单表读取失败：' . mb_substr($e->getMessage(), 0, 160));
            return ['list' => [], 'total' => 0];
        }
        $batchNos = [];
        $taskIds = [];
        foreach ($rows as $r) {
            $bn = (string)($r['batch_no'] ?? '');
            if ($bn !== '') {
                $batchNos[$bn] = true;
            }
            $tid = (int)($r['print_task_id'] ?? 0);
            if ($tid > 0) {
                $taskIds[$tid] = true;
            }
        }
        $batchMap = [];
        if ($batchNos) {
            try {
                $brows = Db::name('msd_logistics_batch')->whereIn('batch_no', array_keys($batchNos))
                    ->field('batch_no,delivery_date,session,station_code,station_name,courier,status')->select()->toArray();
                foreach ($brows as $b) {
                    $batchMap[(string)$b['batch_no']] = $b;
                }
            } catch (\Throwable $e) {
                // 批次只做展示补充，失败不阻断
            }
        }
        $taskMap = [];
        if ($taskIds) {
            try {
                $trows = Db::name('msd_print_task')->whereIn('task_id', array_keys($taskIds))
                    ->field('task_id,print_source,status,create_time,reprint')->select()->toArray();
                foreach ($trows as $t) {
                    $taskMap[(int)$t['task_id']] = $t;
                }
            } catch (\Throwable $e) {
                // msd_print_task 字段差异/不可读 → print_source 置 null
            }
        }
        $list = [];
        foreach ($rows as $r) {
            $bn = (string)($r['batch_no'] ?? '');
            $batch = $batchMap[$bn] ?? null;
            $tid = (int)($r['print_task_id'] ?? 0);
            $task = $taskMap[$tid] ?? null;
            $receiptImgs = json_decode((string)($r['receipt_images'] ?? ''), true);
            $list[] = [
                'doc_type' => 'label',
                'tag_id' => (int)$r['tag_id'],
                'tag_no' => (string)($r['tag_no'] ?? ''),
                'tag_seq' => (int)($r['tag_seq'] ?? 0),
                'code_kind' => (string)($r['code_kind'] ?? ''),
                'order_id' => (int)($r['order_id'] ?? 0),
                'order_sn' => (string)($r['order_sn'] ?? ''),
                'batch_no' => $bn !== '' ? $bn : null,
                'mer_id' => (int)($r['mer_id'] ?? 0),
                'product_name' => V6FulfillHelper::str($r['product_name'] ?? null),
                'spec' => V6FulfillHelper::str($r['spec'] ?? null),
                'qty' => V6FulfillHelper::intOrNull($r['qty'] ?? null),
                'weight_per_unit' => V6FulfillHelper::floatOrNull($r['weight_per_unit'] ?? null),
                'temp_zone' => (string)($r['temp_zone'] ?? ''),
                'status' => (string)($r['status'] ?? ''),
                'status_text' => ['created' => '已生成', 'printed' => '已打印', 'scanned' => '已扫描', 'void' => '已作废'][(string)($r['status'] ?? '')] ?? (string)($r['status'] ?? ''),
                'printed_at' => V6FulfillHelper::str($r['printed_at'] ?? null),
                'print_count' => (int)($r['print_count'] ?? 0),
                'print_task_id' => $tid > 0 ? $tid : null,
                'print_source' => $task ? V6FulfillHelper::str($task['print_source'] ?? null) : null,
                'waybill_no' => V6FulfillHelper::str($r['waybill_no'] ?? null),
                'waybill_filled_at' => V6FulfillHelper::str($r['waybill_filled_at'] ?? null),
                'receipt_uploaded_at' => V6FulfillHelper::str($r['receipt_uploaded_at'] ?? null),
                'receipt_images' => is_array($receiptImgs) ? $receiptImgs : [],
                'receipt_verify_status' => V6FulfillHelper::intOrNull($r['receipt_verify_status'] ?? null),
                'batch' => $batch ? [
                    'delivery_date' => V6FulfillHelper::str($batch['delivery_date'] ?? null),
                    'session' => V6FulfillHelper::str($batch['session'] ?? null),
                    'station_code' => V6FulfillHelper::str($batch['station_code'] ?? null),
                    'station_name' => V6FulfillHelper::str($batch['station_name'] ?? null),
                    'courier' => V6FulfillHelper::str($batch['courier'] ?? null),
                    'status' => (string)($batch['status'] ?? ''),
                    'status_text' => V6FulfillHelper::batchStatusText((string)($batch['status'] ?? '')),
                ] : null,
                'create_time' => V6FulfillHelper::str($r['create_time'] ?? null),
            ];
        }
        return ['list' => $list, 'total' => $total];
    }

    // ==================================================================
    // 拣货单 / 交接单 / 回单（eb_meishida_print_task）
    // ==================================================================

    private function taskWhere(string $docType, string $batchNo, string $status, int $merId, string $date): array
    {
        $where = ['doc_type' => $docType];
        if ($batchNo !== '') {
            $where['doc_no'] = $batchNo;
        }
        if ($status !== '') {
            $where['status'] = $status;
        }
        if ($merId > 0) {
            $where['mer_id'] = $merId;
        }
        if ($date !== '') {
            $where['date_start'] = $date;
            $where['date_end'] = $date;
        }
        return $where;
    }

    private function taskCount(string $docType, string $batchNo, string $status, int $merId, string $date): int
    {
        /** @var PrintTaskRepository $repo */
        $repo = app()->make(PrintTaskRepository::class);
        $res = $repo->lst($this->taskWhere($docType, $batchNo, $status, $merId, $date), 1, 1);
        return (int)($res['total'] ?? 0);
    }

    private function printTasks(string $docType, string $batchNo, string $status, int $merId, string $date, int $page, int $pageSize, array &$degraded, array &$detail): array
    {
        try {
            /** @var PrintTaskRepository $repo */
            $repo = app()->make(PrintTaskRepository::class);
            $res = $repo->lst($this->taskWhere($docType, $batchNo, $status, $merId, $date), $page, $pageSize);
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.print.task_unavailable', '打印任务表读取失败：' . mb_substr($e->getMessage(), 0, 160));
            return ['list' => [], 'total' => 0];
        }
        $list = [];
        foreach ((array)($res['list'] ?? []) as $r) {
            $list[] = [
                'doc_type' => (string)($r['doc_type'] ?? ''),
                'task_id' => (int)($r['task_id'] ?? 0),
                'task_no' => (string)($r['task_no'] ?? ''),
                'doc_no' => V6FulfillHelper::str($r['doc_no'] ?? null),
                'biz_type' => (string)($r['biz_type'] ?? ''),
                'biz_no' => V6FulfillHelper::str($r['biz_no'] ?? null),
                'batch_no' => V6FulfillHelper::str($r['biz_no'] ?? null),
                'mer_id' => (int)($r['mer_id'] ?? 0),
                'paper' => (string)($r['paper'] ?? ''),
                'driver' => (string)($r['driver'] ?? ''),
                'device_id' => (int)($r['device_id'] ?? 0),
                'device_no' => V6FulfillHelper::str($r['device_no'] ?? null),
                'warehouse_code' => V6FulfillHelper::str($r['warehouse_code'] ?? null),
                'status' => (string)($r['status'] ?? ''),
                'status_name' => (string)($r['status_name'] ?? ''),
                'retry_count' => (int)($r['retry_count'] ?? 0),
                'reprint_count' => (int)($r['reprint_count'] ?? 0),
                'attempt_count' => (int)($r['attempt_count'] ?? 0),
                'last_error' => V6FulfillHelper::str($r['last_error'] ?? null),
                'operator_type' => (string)($r['operator_type'] ?? ''),
                'operator_name' => V6FulfillHelper::str($r['operator_name'] ?? null),
                'printed_at' => V6FulfillHelper::str($r['printed_at'] ?? null),
                'create_time' => V6FulfillHelper::str($r['create_time'] ?? null),
                'update_time' => V6FulfillHelper::str($r['update_time'] ?? null),
                'has_content_snapshot' => !empty($r['has_content_snapshot']),
            ];
        }
        return ['list' => $list, 'total' => (int)($res['total'] ?? 0)];
    }
}
