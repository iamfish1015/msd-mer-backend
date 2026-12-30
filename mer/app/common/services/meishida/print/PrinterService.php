<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打印任务编排（唯一入口）
// | OWNER: b2-print
// |
// | 固定任务流：
// |   业务触发 → 生成任务（task_id 幂等 + 数据快照）→ 按 driver 分发
// |   → 驱动回执 → 失败自动重试 2 次（指数退避）→ 仍失败 failed
// |   → 补打：同单据免费 3 次，第 4 次需要 print.reprint_override（留痕）
// |   → 全部落 print_task / print_log（谁、何时、哪台机、成功否、第几次）
// |
// | 三条硬规则（与 00-标准模板 §六 一致）：
// |   1) 打印必须有数据快照，打印时不再回查业务库
// |   2) 每次尝试留痕（含补打次数与主管放行）
// |   3) 打印机离线时任务排队不丢，上线后重投成功
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print;

use app\common\repositories\meishida\PrintDeviceRepository;
use app\common\repositories\meishida\PrintLogRepository;
use app\common\repositories\meishida\PrintTaskRepository;
use app\common\services\meishida\print\driver\AbstractPrintDriver;
use app\common\services\meishida\print\driver\BrowserDriver;
use app\common\services\meishida\print\driver\EscposLocalDriver;
use app\common\services\meishida\print\driver\FeieDriver;

class PrinterService
{
    /** @var PrintConfig */
    protected $config;

    /** @var PrintTemplateService */
    protected $templates;

    /** @var PrintDeviceRepository */
    protected $devices;

    /** @var PrintTaskRepository */
    protected $tasks;

    /** @var PrintLogRepository */
    protected $logs;

    /** @var AbstractPrintDriver[] */
    protected $drivers = [];

    public function __construct(
        ?PrintConfig $config = null,
        ?PrintTemplateService $templates = null,
        ?PrintDeviceRepository $devices = null,
        ?PrintTaskRepository $tasks = null,
        ?PrintLogRepository $logs = null
    ) {
        $this->config = $config ?: new PrintConfig();
        $this->templates = $templates ?: new PrintTemplateService($this->config);
        $this->devices = $devices ?: new PrintDeviceRepository();
        $this->tasks = $tasks ?: new PrintTaskRepository();
        $this->logs = $logs ?: new PrintLogRepository();
    }

    // ==================================================================
    // 驱动
    // ==================================================================

    public function driver(string $name): AbstractPrintDriver
    {
        $name = trim($name);
        if (isset($this->drivers[$name])) return $this->drivers[$name];
        switch ($name) {
            case 'browser':
                $driver = new BrowserDriver($this->config);
                break;
            case 'escpos_local':
                $driver = new EscposLocalDriver($this->config);
                break;
            case 'feie':
                $driver = new FeieDriver($this->config);
                break;
            default:
                throw new PrintException(PrintErrorCode::DEVICE_NO_DRIVER, '未实现的打印驱动：' . $name);
        }
        return $this->drivers[$name] = $driver;
    }

    /** @return string[] */
    public function drivers(): array
    {
        return ['browser', 'escpos_local', 'feie'];
    }

    // ==================================================================
    // 建任务（打印入口）
    // ==================================================================

    /**
     * 建打印任务并立刻尝试打印
     * @param array $in {
     *   doc_type: pick|handover|receipt,
     *   biz_type: batch|order, biz_no: 批次号/订单号,
     *   paper: a4|mm80|mm58,
     *   device_id?: int, device_no?: string,
     *   warehouse_code?: string, idempotency_key?: string, remark?: string
     * }
     * @param array $actor {operator_type, operator_uid, operator_name, mer_id, override_granted?, check_auth?:callable}
     * @return array 任务展示结构 + ['idempotent'=>bool,'queued'=>bool,'print'=>array]
     */
    public function createTask(array $in, array $actor = []): array
    {
        $docType = strtolower(trim((string)($in['doc_type'] ?? '')));
        $paper = strtolower(trim((string)($in['paper'] ?? '')));
        $bizType = strtolower(trim((string)($in['biz_type'] ?? 'batch')));
        $bizNo = trim((string)($in['biz_no'] ?? ''));
        if (!isset(PrintTemplateService::DOC_TYPES[$docType])) {
            throw new PrintException(PrintErrorCode::BAD_REQUEST, '单据类型 doc_type 必须是 pick/handover/receipt');
        }
        if ($bizNo === '') throw new PrintException(PrintErrorCode::BAD_REQUEST, '缺少单据号 biz_no');
        if (!in_array($bizType, ['batch', 'order'], true)) $bizType = 'batch';
        if ($docType === 'label') $bizType = 'order'; // 同城标签按单订单快照（订单号）
        if ($paper === '') $paper = 'a4';
        if (!in_array($paper, PrintTemplateService::DOC_PAPERS[$docType], true)) {
            throw new PrintException(
                PrintErrorCode::TEMPLATE_UNSUPPORTED,
                PrintTemplateService::DOC_TYPES[$docType] . ' 不支持纸型 ' . $paper
                    . '（支持：' . implode('/', PrintTemplateService::DOC_PAPERS[$docType]) . '）'
            );
        }
        $orientation = strtolower(trim((string)($in['orientation'] ?? 'portrait')));
        if (!in_array($orientation, ['portrait', 'landscape'], true)) $orientation = 'portrait';

        $actor = $this->normalizeActor($actor);
        $merId = (int)$actor['mer_id'];
        // 平台代打：平台侧可指定目标商户（任务归属=该商户，商户端即可在「我的打单任务」看到并补打）
        if ($merId === 0 && (string)$actor['operator_type'] === 'platform' && (int)($in['mer_id'] ?? 0) > 0) {
            $merId = (int)$in['mer_id'];
        }

        // ---- 幂等：同 key 直接返回原任务，不重复打 ----
        $idemKey = trim((string)($in['idempotency_key'] ?? ''));
        if ($idemKey !== '') {
            $exist = $this->tasks->byIdem($idemKey, $merId);
            if ($exist) {
                return array_merge($this->presentTask($exist), [
                    'idempotent' => true,
                    'queued' => (string)$exist['status'] === 'pending',
                    'print' => null,
                    'message' => '幂等命中：该幂等键已生成任务 ' . (string)$exist['task_no'] . '，未重复打印',
                ]);
            }
        }

        // ---- 选机 ----
        $device = $this->resolveDevice($in, $merId, $docType, $paper);
        $driver = $this->driver((string)$device['driver']);
        if (!in_array($paper, $driver->supportedPapers(), true)) {
            throw new PrintException(
                PrintErrorCode::DEVICE_PAPER_MISMATCH,
                '打印机的接入方式（' . (string)$device['driver'] . '）不支持纸型 ' . $paper
            );
        }
        if ((string)$device['paper'] !== $paper) {
            throw new PrintException(
                PrintErrorCode::DEVICE_PAPER_MISMATCH,
                '设备纸型是 ' . (string)$device['paper'] . '，不能打印 ' . $paper . ' 单据（易打半张/变形）'
            );
        }

        // ---- 数据快照（打印时只读它，不回查业务库）----
        $snapshot = $this->templates->snapshot($bizType, $bizNo, [
            'doc_type' => $docType,
            'paper' => $paper,
            'mer_id' => $merId,
        ]);
        $snapshot['orientation'] = $orientation;

        // ---- 落任务 ----
        $created = $this->tasks->create([
            'idempotency_key' => $idemKey,
            'doc_type' => $docType,
            'doc_no' => (string)$snapshot['doc_no'],
            'biz_type' => $bizType,
            'biz_no' => $bizNo,
            'paper' => $paper,
            'driver' => (string)$device['driver'],
            'device_id' => (int)$device['device_id'],
            'device_no' => (string)$device['device_no'],
            'mer_id' => $merId,
            'warehouse_code' => (string)($in['warehouse_code'] ?? ($device['warehouse_code'] ?? '')),
            'payload' => $snapshot,
            'status' => 'pending',
            'operator_type' => $actor['operator_type'],
            'operator_uid' => (int)$actor['operator_uid'],
            'operator_name' => (string)$actor['operator_name'],
            'remark' => (string)($in['remark'] ?? ''),
        ]);
        $task = $this->tasks->byId((int)$created['task_id']);

        // ---- 离线排队：任务保持 pending，不丢 ----
        if ((int)$device['online_status'] === 0) {
            $this->tasks->update((int)$task['task_id'], [
                'status' => 'pending',
                'last_error' => PrintErrorCode::DEVICE_OFFLINE . ' 打印机离线，任务已排队',
                'next_retry_at' => date('Y-m-d H:i:s', time() + $this->config->retryDelaySeconds(1)),
            ]);
            $task = $this->tasks->byId((int)$task['task_id']);
            return array_merge($this->presentTask($task), [
                'idempotent' => false,
                'queued' => true,
                'print' => null,
                'message' => '打印机离线：任务已排队（' . (string)$task['task_no'] . '），设备上线后重投即可补打',
            ]);
        }

        $result = $this->attempt($task, $device, $actor, 'print', false, 0, false, '');
        return array_merge($this->presentTask($result['task']), [
            'idempotent' => false,
            'queued' => (string)$result['task']['status'] === 'pending',
            'print' => $result['print'],
        ]);
    }

    // ==================================================================
    // 重投 / 补打
    // ==================================================================

    /**
     * 对已有任务再打一次
     * @param int   $taskId
     * @param array $actor
     * @param array $opt {mode:'retry|reprint', override:bool, override_reason:string, device_id?:int}
     * @return array
     */
    public function printTask(int $taskId, array $actor = [], array $opt = []): array
    {
        $task = $this->tasks->byId($taskId);
        if (!$task) throw new PrintException(PrintErrorCode::TASK_NOT_FOUND, '打印任务不存在');
        $actor = $this->normalizeActor($actor);
        $merId = (int)$actor['mer_id'];
        if ($merId > 0 && (int)$task['mer_id'] !== $merId) {
            throw new PrintException(PrintErrorCode::TASK_NOT_FOUND, '只能操作本品牌的打印任务');
        }

        $mode = strtolower(trim((string)($opt['mode'] ?? '')));
        if (!in_array($mode, ['retry', 'reprint'], true)) {
            $mode = (string)$task['status'] === 'success' ? 'reprint' : 'retry';
        }

        $device = $this->resolveDeviceForTask($task, $opt);
        if ((string)$device['paper'] !== (string)$task['paper']) {
            throw new PrintException(
                PrintErrorCode::DEVICE_PAPER_MISMATCH,
                '换机打印要求同纸型：任务纸型 ' . (string)$task['paper'] . '，目标机纸型 ' . (string)$device['paper']
            );
        }

        if ($mode === 'reprint') {
            return $this->reprint($task, $device, $actor, $opt);
        }

        // ---- 重投 ----
        if (!in_array((string)$task['status'], ['pending', 'failed'], true)) {
            throw new PrintException(
                PrintErrorCode::TASK_STATUS_CONFLICT,
                '任务当前状态是「' . (PrintTaskRepository::STATUS[(string)$task['status']] ?? (string)$task['status'])
                    . '」，如需再打一份请走补打'
            );
        }
        if ((int)$device['online_status'] === 0) {
            $this->tasks->update($taskId, [
                'status' => 'pending',
                'last_error' => PrintErrorCode::DEVICE_OFFLINE . ' 打印机离线，任务继续排队',
                'next_retry_at' => date('Y-m-d H:i:s', time() + $this->config->retryDelaySeconds(1)),
            ]);
            $task = $this->tasks->byId($taskId);
            return array_merge($this->presentTask($task), [
                'queued' => true,
                'print' => null,
                'message' => '打印机仍离线：任务继续排队，未消耗自动重试次数',
            ]);
        }
        $result = $this->attempt($task, $device, $actor, 'retry', false, 0, false, '');
        return array_merge($this->presentTask($result['task']), [
            'queued' => (string)$result['task']['status'] === 'pending',
            'print' => $result['print'],
        ]);
    }

    /** 补打：同单据免费 3 次，第 4 次起需要主管权限码（留痕） */
    protected function reprint(array $task, array $device, array $actor, array $opt): array
    {
        $merId = (int)$task['mer_id'];
        $docType = (string)$task['doc_type'];
        $docNo = (string)$task['doc_no'];
        $used = $this->tasks->reprintUsed($merId, $docType, $docNo);
        $seq = $used + 1;
        $freeLimit = $this->config->reprintFreeLimit();

        $isOverride = false;
        $overrideBy = '';
        $overrideReason = mb_substr((string)($opt['override_reason'] ?? ''), 0, 255);
        if ($seq > $freeLimit) {
            $overrideBy = $this->assertOverrideAllowed($actor);
            $isOverride = true;
        }

        $result = $this->attempt(
            $task,
            $device,
            $actor,
            'reprint',
            true,
            $seq,
            $isOverride,
            $overrideReason,
            $overrideBy
        );
        $task = $result['task'];
        $this->tasks->update((int)$task['task_id'], ['reprint_count' => (int)$task['reprint_count'] + 1]);
        $task = $this->tasks->byId((int)$task['task_id']);
        return array_merge($this->presentTask($task), [
            'queued' => false,
            'print' => $result['print'],
            'reprint' => [
                'seq' => $seq,
                'free_limit' => $freeLimit,
                'override' => $isOverride,
                'override_by' => $overrideBy,
                'used_before' => $used,
            ],
        ]);
    }

    // ==================================================================
    // 预览（不落任务、不出纸）
    // ==================================================================

    /**
     * 模板预览：返回渲染后的 HTML/文本（前后端都不拼模板，统一走这里）
     * @param array $in {doc_type, biz_type, biz_no, paper, mer_id?, printed_by?, printer_name?}
     */
    public function preview(array $in): array
    {
        $docType = strtolower(trim((string)($in['doc_type'] ?? 'pick')));
        $paper = strtolower(trim((string)($in['paper'] ?? 'a4')));
        $bizType = strtolower(trim((string)($in['biz_type'] ?? 'batch')));
        $bizNo = trim((string)($in['biz_no'] ?? ''));
        if (!isset(PrintTemplateService::DOC_TYPES[$docType])) {
            throw new PrintException(PrintErrorCode::BAD_REQUEST, '单据类型 doc_type 必须是 pick/handover/receipt');
        }
        if ($bizNo === '') throw new PrintException(PrintErrorCode::BAD_REQUEST, '缺少单据号 biz_no');
        $orientation = strtolower(trim((string)($in['orientation'] ?? 'portrait')));
        if (!in_array($orientation, ['portrait', 'landscape'], true)) $orientation = 'portrait';
        $snapshot = $this->templates->snapshot($bizType, $bizNo, [
            'doc_type' => $docType,
            'paper' => $paper,
            'mer_id' => (int)($in['mer_id'] ?? 0),
        ]);
        $rendered = $this->templates->render($snapshot, $paper, [
            'printed_at' => date('Y-m-d H:i:s'),
            'printed_by' => (string)($in['printed_by'] ?? '（预览）'),
            'printer_name' => (string)($in['printer_name'] ?? '（预览）'),
            'task_no' => '（预览，不落任务）',
            'reprint' => 0,
            'orientation' => $orientation,
        ]);
        return [
            'doc_type' => $docType,
            'doc_type_name' => PrintTemplateService::DOC_TYPES[$docType],
            'paper' => $paper,
            'paper_name' => (PrintTemplateService::PAPER_NAMES[$paper] ?? $paper)
                . (PrintTemplateService::isLabelPaper($paper) && $paper !== 'label60x40' ? '（' . ($orientation === 'landscape' ? '横版' : '竖版') . '）' : ''),
            'orientation' => $orientation,
            'biz_type' => $bizType,
            'biz_no' => $bizNo,
            'format' => $rendered['format'],
            'rows' => $rendered['rows'],
            'content' => $rendered['content'],
            'snapshot' => $snapshot,
        ];
    }

    // ==================================================================
    // 到期重投（离线恢复/退避重试的落地点）
    // ==================================================================

    /**
     * 捞出到期任务并重投
     * @return array{scanned:int,success:int,failed:int,pending:int,items:array}
     */
    public function drainDue(int $limit = 50, array $actor = []): array
    {
        $actor = $this->normalizeActor(array_merge(['operator_type' => 'system', 'operator_name' => 'cron'], $actor));
        $rows = $this->tasks->dueForRetry($limit);
        $stat = ['scanned' => count($rows), 'success' => 0, 'failed' => 0, 'pending' => 0, 'items' => []];
        foreach ($rows as $task) {
            try {
                $device = $this->devices->byId((int)$task['device_id']);
                if (!$device || (int)$device['status'] !== 1) {
                    $this->tasks->update((int)$task['task_id'], [
                        'last_error' => PrintErrorCode::DEVICE_DISABLED . ' 设备已停用/删除，任务挂起',
                        'next_retry_at' => null,
                    ]);
                    $stat['pending']++;
                    $stat['items'][] = ['task_no' => (string)$task['task_no'], 'status' => 'pending', 'reason' => 'device_unusable'];
                    continue;
                }
                $online = $this->refreshOnline((int)$device['device_id']);
                if ((int)$online['online_status'] === 0) {
                    $this->tasks->update((int)$task['task_id'], [
                        'last_error' => PrintErrorCode::DEVICE_OFFLINE . ' 打印机离线，任务继续排队',
                        'next_retry_at' => date('Y-m-d H:i:s', time() + $this->config->retryDelaySeconds(1)),
                    ]);
                    $stat['pending']++;
                    $stat['items'][] = ['task_no' => (string)$task['task_no'], 'status' => 'pending', 'reason' => 'device_offline'];
                    continue;
                }
                $device = $this->devices->byId((int)$device['device_id']);
                $res = $this->attempt($task, $device, $actor, 'retry', false, 0, false, '');
                $st = (string)$res['task']['status'];
                if ($st === 'success') $stat['success']++;
                elseif ($st === 'failed') $stat['failed']++;
                else $stat['pending']++;
                $stat['items'][] = ['task_no' => (string)$task['task_no'], 'status' => $st];
            } catch (\Throwable $e) {
                $stat['failed']++;
                $stat['items'][] = ['task_no' => (string)$task['task_no'], 'status' => 'error', 'reason' => $e->getMessage()];
            }
        }
        return $stat;
    }

    // ==================================================================
    // 在线状态
    // ==================================================================

    /** 刷新单台设备在线状态（云平台探活 / TCP 探测），返回脱敏后的设备行 */
    public function refreshOnline(int $deviceId): array
    {
        $device = $this->devices->byId($deviceId);
        if (!$device) throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '打印机不存在');
        $result = $this->driver((string)$device['driver'])->onlineStatus($device);
        $this->devices->setOnline($deviceId, (int)$result['status'], (string)$result['detail']);
        $device['online_status'] = (int)$result['status'];
        $device['online_detail'] = (string)$result['detail'];
        return $this->devices->maskRow($device);
    }

    // ==================================================================
    // 单次尝试（内部）
    // ==================================================================

    /**
     * 执行一次打印尝试并落日志 / 推进状态
     * @return array{task:array,print:array}
     */
    protected function attempt(
        array $task,
        array $device,
        array $actor,
        string $action,
        bool $isReprint,
        int $reprintSeq,
        bool $isOverride,
        string $overrideReason,
        string $overrideBy = ''
    ): array {
        $taskId = (int)$task['task_id'];
        $driver = $this->driver((string)$device['driver']);
        $payload = json_decode((string)$task['payload_json'], true);
        if (!is_array($payload) || !$payload) {
            throw new PrintException(PrintErrorCode::SERVICE_UNAVAILABLE, '任务缺少数据快照，无法打印（请重新建任务）');
        }
        // 快照即真相：即使业务数据后来改了，打的仍是建任务那一刻的内容
        $payload['doc_type'] = (string)$task['doc_type'];
        $payload['paper'] = (string)$task['paper'];
        $orientation = strtolower(trim((string)($payload['orientation'] ?? 'portrait')));
        if (!in_array($orientation, ['portrait', 'landscape'], true)) $orientation = 'portrait';

        $meta = [
            'printed_at' => date('Y-m-d H:i:s'),
            'printed_by' => (string)($actor['operator_name'] !== '' ? $actor['operator_name'] : ('uid:' . $actor['operator_uid'])),
            'printer_name' => (string)($device['device_name'] !== '' ? $device['device_name'] : $device['device_no']),
            'task_no' => (string)$task['task_no'],
            'reprint' => $isReprint ? 1 : 0,
            'reprint_label' => $isReprint ? ('第 ' . $reprintSeq . ' 次补打') : '',
            'orientation' => $orientation,
        ];
        if ((string)$task['doc_type'] === 'label'
            && PrintTemplateService::isLabelPaper((string)$task['paper'])
            && (string)$device['driver'] === 'feie') {
            // 飞鹅标签机：Open_printLabelMsg 专用排版（SIZE/TEXT/QR 点阵坐标）
            $rendered = [
                'format' => 'text',
                'content' => $this->templates->renderFeieLabel($payload, (string)$task['paper'], $meta, $orientation),
                'rows' => 1,
            ];
        } else {
            $rendered = $this->templates->render($payload, (string)$task['paper'], $meta);
        }
        $job = [
            'doc_no' => (string)$task['doc_no'],
            'paper' => (string)$task['paper'],
            'orientation' => $orientation,
            'format' => (string)$rendered['format'],
            'content' => (string)$rendered['content'],
            'task_no' => (string)$task['task_no'],
            'reprint' => $isReprint ? 1 : 0,
            'times' => max(1, (int)($device['copies'] ?? 1)),
        ];

        $attemptNo = (int)$task['attempt_count'] + 1;
        $this->tasks->update($taskId, ['status' => 'printing', 'attempt_count' => $attemptNo]);

        $started = microtime(true);
        $ok = false;
        $errorCode = '';
        $errorMsg = '';
        $request = [];
        $response = [];
        try {
            $res = $driver->print($device, $job);
            $ok = (bool)($res['ok'] ?? false);
            $errorCode = (string)($res['error_code'] ?? '');
            $errorMsg = (string)($res['error_msg'] ?? '');
            $request = (array)($res['request'] ?? []);
            $response = (array)($res['response'] ?? []);
        } catch (PrintException $e) {
            $errorCode = $e->getErrCode();
            $errorMsg = $e->getMessage();
        } catch (\Throwable $e) {
            $errorCode = PrintErrorCode::PRINT_FAILED;
            $errorMsg = $e->getMessage();
        }
        $durationMs = (int)round((microtime(true) - $started) * 1000);

        // ---- 留痕（每次尝试一行）----
        $this->logs->add([
            'task_id' => $taskId,
            'task_no' => (string)$task['task_no'],
            'doc_type' => (string)$task['doc_type'],
            'doc_no' => (string)$task['doc_no'],
            'mer_id' => (int)$task['mer_id'],
            'attempt_no' => $attemptNo,
            'action' => $action,
            'driver' => (string)$device['driver'],
            'device_id' => (int)$device['device_id'],
            'device_no' => (string)$device['device_no'],
            'status' => $ok ? 'success' : 'failed',
            'is_reprint' => $isReprint ? 1 : 0,
            'reprint_seq' => $reprintSeq,
            'is_override' => $isOverride ? 1 : 0,
            'override_by' => $overrideBy !== '' ? $overrideBy : ($isOverride ? (string)$meta['printed_by'] : ''),
            'override_reason' => $overrideReason,
            'request' => $request,
            'response' => $this->slimResponse($response),
            'error_code' => $errorCode,
            'error_msg' => $errorMsg,
            'duration_ms' => $durationMs,
            'operator_type' => (string)$actor['operator_type'],
            'operator_uid' => (int)$actor['operator_uid'],
            'operator_name' => (string)$meta['printed_by'],
        ]);

        // ---- 状态推进 ----
        $retryCount = (int)$task['retry_count'];
        $maxRetry = $this->config->maxRetry();
        $update = [
            'driver' => (string)$device['driver'],
            'device_id' => (int)$device['device_id'],
            'device_no' => (string)$device['device_no'],
            'content_format' => (string)$rendered['format'],
        ];
        if ($ok) {
            $update['status'] = 'success';
            $update['printed_at'] = date('Y-m-d H:i:s');
            $update['last_error'] = '';
            $update['next_retry_at'] = null;
            $update['content_snapshot'] = (string)$rendered['content'];
        } else {
            $offline = $errorCode === PrintErrorCode::DEVICE_OFFLINE;
            if ($offline) {
                // 离线不算打印失败：排队不丢，恢复后重投
                $update['status'] = 'pending';
                $update['last_error'] = mb_substr(PrintErrorCode::DEVICE_OFFLINE . ' ' . $errorMsg, 0, 255);
                $update['next_retry_at'] = date('Y-m-d H:i:s', time() + $this->config->retryDelaySeconds(1));
            } elseif ($retryCount < $maxRetry) {
                $retryCount++;
                $update['status'] = 'pending';
                $update['retry_count'] = $retryCount;
                $update['last_error'] = mb_substr($errorCode . ' ' . $errorMsg, 0, 255);
                $update['next_retry_at'] = date('Y-m-d H:i:s', time() + $this->config->retryDelaySeconds($retryCount));
            } else {
                $update['status'] = 'failed';
                $update['retry_count'] = $retryCount;
                $update['last_error'] = mb_substr($errorCode . ' ' . $errorMsg, 0, 255);
                $update['next_retry_at'] = null;
            }
        }
        $this->tasks->update($taskId, $update);

        return [
            'task' => $this->tasks->byId($taskId),
            'print' => [
                'ok' => $ok,
                'error_code' => $errorCode,
                'error_msg' => $errorMsg,
                'attempt_no' => $attemptNo,
                'duration_ms' => $durationMs,
                'format' => (string)$rendered['format'],
                // 浏览器打印：把 HTML 打印件直接回给前端落纸
                'content' => (string)$device['driver'] === 'browser' ? (string)$rendered['content'] : null,
                'request' => $request,
            ],
        ];
    }

    /** 回执瘦身：浏览器驱动带回整页 HTML，日志里不重复存 */
    protected function slimResponse(array $response): array
    {
        if (isset($response['content']) && is_string($response['content']) && strlen($response['content']) > 512) {
            $response['content_bytes'] = strlen($response['content']);
            unset($response['content']);
        }
        return $response;
    }

    // ==================================================================
    // 内部工具
    // ==================================================================

    protected function normalizeActor(array $actor): array
    {
        $type = (string)($actor['operator_type'] ?? 'platform');
        if (!in_array($type, ['platform', 'merchant', 'system'], true)) $type = 'platform';
        return [
            'operator_type' => $type,
            'operator_uid' => (int)($actor['operator_uid'] ?? 0),
            'operator_name' => mb_substr((string)($actor['operator_name'] ?? ''), 0, 64),
            'mer_id' => (int)($actor['mer_id'] ?? 0),
            'override_granted' => !empty($actor['override_granted']),
            'check_auth' => $actor['check_auth'] ?? null,
        ];
    }

    /** 建任务选机 */
    protected function resolveDevice(array $in, int $merId, string $docType, string $paper): array
    {
        if (!empty($in['device_id'])) {
            $device = $this->devices->byId((int)$in['device_id']);
            if (!$device) throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '打印机不存在：' . (int)$in['device_id']);
            if ($merId > 0 && (int)$device['mer_id'] !== $merId) {
                throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '不能使用其他品牌/平台的打印机');
            }
            $this->assertDeviceUsable($device);
            return $device;
        }
        if (!empty($in['device_no'])) {
            $device = $this->devices->byNo($merId, (string)$in['device_no']);
            if (!$device) throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '打印机不存在：' . (string)$in['device_no']);
            $this->assertDeviceUsable($device);
            return $device;
        }
        // 按用途 + 纸型自动挑机（在线优先；multi = 多用设备可承接多类单据）
        $list = $this->devices->usableFor($merId, $docType, $paper);
        // 同城标签：品牌自己没有标签机时，允许落到平台仓云打印机（mer_id=0，如飞鹅 P-01 58mm）
        if (!$list && $docType === 'label' && $merId > 0) {
            $list = $this->devices->usableFor(0, $docType, $paper);
        }
        if (!$list) {
            throw new PrintException(
                PrintErrorCode::DEVICE_NOT_FOUND,
                '没有可用打印机：品牌 ' . $merId . ' 用途=' . $docType . ' 纸型=' . $paper
                    . '（请先在打印机管理里添加并启用）'
            );
        }
        return $list[0];
    }

    /** 已有任务重投时选机（支持换机） */
    protected function resolveDeviceForTask(array $task, array $opt): array
    {
        $deviceId = (int)($opt['device_id'] ?? 0);
        if ($deviceId > 0) {
            $device = $this->devices->byId($deviceId);
            if (!$device) throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '打印机不存在：' . $deviceId);
        } else {
            $device = $this->devices->byId((int)$task['device_id']);
            if (!$device) {
                $device = $this->devices->byNo((int)$task['mer_id'], (string)$task['device_no']);
            }
            if (!$device) {
                throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '任务原打印机已删除，请指定 device_id 换机打印');
            }
        }
        $this->assertDeviceUsable($device);
        return $device;
    }

    protected function assertDeviceUsable(array $device): void
    {
        if ((int)$device['status'] !== 1) {
            throw new PrintException(PrintErrorCode::DEVICE_DISABLED, '打印机已停用：' . (string)$device['device_no']);
        }
    }

    /**
     * 第 4 次补打放行判定
     * - 平台端：路由中间件已按 route 权限点判过 → 调用方传 override_granted=true / check_auth 回调
     * - 商户端：走 MerchantPermService::can(uid,'print.reprint_override')（唯一判权入口，fail-closed）
     * @return string 放行人标识
     */
    protected function assertOverrideAllowed(array $actor): string
    {
        $perm = $this->config->reprintOverridePerm();
        $who = (string)($actor['operator_name'] !== '' ? $actor['operator_name'] : ('uid:' . $actor['operator_uid']));

        if (!empty($actor['override_granted'])) {
            return $who;
        }
        if ((string)$actor['operator_type'] === 'merchant' && (int)$actor['operator_uid'] > 0) {
            try {
                $svc = app()->make(\app\common\services\meishida\MerchantPermService::class);
                if ($svc->can((int)$actor['operator_uid'], $perm, (int)$actor['mer_id'])) {
                    return $who;
                }
            } catch (\Throwable $e) {
                // fail-closed：判权异常一律拒绝
            }
        }
        if ((string)$actor['operator_type'] === 'platform' && is_callable($actor['check_auth'])) {
            try {
                if ((bool)call_user_func($actor['check_auth'], $this->config->reprintOverrideRoute(), [])) {
                    return $who;
                }
            } catch (\Throwable $e) {
                // fail-closed
            }
        }
        throw new PrintException(
            PrintErrorCode::OVERRIDE_DENIED,
            '同一单据已补打 ' . $this->config->reprintFreeLimit() . ' 次，第 '
                . ($this->config->reprintFreeLimit() + 1) . ' 次需要主管权限码 ' . $perm
        );
    }

    /** 任务展示结构（对外，补打额度一并给出） */
    public function presentTask(array $task): array
    {
        $row = $this->tasks->present($task);
        $row['content'] = (string)($task['content_snapshot'] ?? '');
        $ori = strtolower(trim((string)($row['payload']['orientation'] ?? 'portrait')));
        $row['orientation'] = $ori === 'landscape' ? 'landscape' : 'portrait';
        $row['reprint_used'] = $this->tasks->reprintUsed(
            (int)$task['mer_id'],
            (string)$task['doc_type'],
            (string)$task['doc_no']
        );
        $row['reprint_free_limit'] = $this->config->reprintFreeLimit();
        $row['reprint_need_override'] = $row['reprint_used'] >= $this->config->reprintFreeLimit();
        return $row;
    }

    /** 任务详情（含每次尝试日志 + 同单据补打留痕） */
    public function taskDetail(int $taskId, int $merId = 0): array
    {
        $task = $this->tasks->byId($taskId);
        if (!$task) throw new PrintException(PrintErrorCode::TASK_NOT_FOUND, '打印任务不存在');
        if ($merId > 0 && (int)$task['mer_id'] !== $merId) {
            throw new PrintException(PrintErrorCode::TASK_NOT_FOUND, '只能查看本品牌的打印任务');
        }
        $out = $this->presentTask($task);
        $out['logs'] = $this->logs->forTask($taskId);
        $out['doc_logs'] = $this->logs->forDoc((int)$task['mer_id'], (string)$task['doc_type'], (string)$task['doc_no']);
        return $out;
    }
}
