<?php
// +----------------------------------------------------------------------
// | V5.15 · 批量作业服务（未部署）
// |
// | 三个批量接口共用本服务：
// |   POST /mer/meishida/order/batch-ship        type=batch_ship（商户）
// |   POST /sys/meishida/product/audit/batch      type=product_audit（平台）
// |   POST /sys/meishida/product/manage/batch     type=product_shelf（平台）
// |
// | 硬约束：
// |   · ids[] 必填，request_id 必填（幂等键）
// |   · 单批上限由 handler 决定（本期三类均 200），超限直接 400，不截断
// |   · 同一 request_id 重放：payload 完全相同 → 返回同一 job，不重复执行；
// |     payload 不同 → 409，避免一个幂等键被复用成两种操作
// |   · 同一 id 在同一 job 内只执行一次（入参去重 + 明细表唯一键双保险）
// |   · 单条失败不中断整批：逐条 try/catch，失败落明细 + CSV
// |   · job 状态：running → success | partial | failed
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

class BatchJobService
{
    private DbExecutor $db;
    private BatchCsvWriter $csv;
    /** @var array<string,BatchHandlerInterface> */
    private array $handlers = [];

    public function __construct(DbExecutor $db, BatchCsvWriter $csv, array $handlers = [])
    {
        $this->db = $db;
        $this->csv = $csv;
        foreach ($handlers as $h) {
            if ($h instanceof BatchHandlerInterface) {
                $this->handlers[$h->type()] = $h;
            }
        }
    }

    public function handler(string $type): BatchHandlerInterface
    {
        if (!isset($this->handlers[$type])) {
            throw new BatchException('不支持的批量类型：' . $type, 400, 'BATCH_TYPE');
        }
        return $this->handlers[$type];
    }

    /**
     * 提交一个批量作业（同步执行；≤200 条，毫秒级）
     *
     * @param array{scope:string,mer_id?:int,operator_id?:int,operator_name?:string} $ctx
     * @param array{ids:array,request_id:string} $input
     * @param array $payload 业务参数（快递公司、op 等）
     * @return array<string,mixed>
     */
    public function submit(string $type, array $input, array $payload, array $ctx): array
    {
        $handler = $this->handler($type);
        $scope = (string)($ctx['scope'] ?? 'platform');
        $merId = (int)($ctx['mer_id'] ?? 0);

        // 1) ids 归一 + 去重（同一 id 只执行一次）
        $rawIds = $input['ids'] ?? [];
        if (is_string($rawIds)) {
            $rawIds = explode(',', $rawIds);
        }
        $ids = [];
        foreach ((array)$rawIds as $v) {
            $n = (int)$v;
            if ($n > 0) {
                $ids[$n] = $n;
            }
        }
        $ids = array_values($ids);
        if (!$ids) {
            throw new BatchException('请先勾选要处理的数据（ids 不能为空）', 400, 'BATCH_EMPTY');
        }

        // 2) 单批上限：超限直接 400，不静默截断
        $cap = $handler->cap();
        if (count($ids) > $cap) {
            throw new BatchException(
                '单次最多处理 ' . $cap . ' 条，本次 ' . count($ids) . ' 条；请分批提交',
                400,
                'BATCH_LIMIT_EXCEEDED',
                ['cap' => $cap, 'actual' => count($ids)]
            );
        }

        // 3) request_id 必填（幂等）
        $requestId = trim((string)($input['request_id'] ?? ''));
        if ($requestId === '') {
            throw new BatchException('缺少 request_id（幂等必需）', 400, 'BATCH_REQUEST_ID');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $requestId)) {
            throw new BatchException('request_id 格式不合法（8-64 位字母数字_-）', 400, 'BATCH_REQUEST_ID');
        }

        // 4) 幂等：同 request_id 直接返回原 job；payload 不同则 409
        $payloadHash = $this->payloadHash($scope, $merId, $type, $ids, $payload);
        $existing = $this->findByRequestId($requestId);
        if ($existing) {
            if ((string)$existing['payload_hash'] !== $payloadHash) {
                throw new BatchException(
                    '该 request_id 已用于另一批操作，请更换 request_id',
                    409,
                    'BATCH_REQUEST_ID_CONFLICT',
                    ['job_id' => (int)$existing['job_id']]
                );
            }
            return $this->formatJob($existing, true);
        }

        // 5) 落 job（running）+ 抢 request_id 唯一键
        $jobNo = 'BJ' . date('YmdHis') . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $now = date('Y-m-d H:i:s');
        $targetCount = count($ids);
        try {
            $this->db->exec(
                'INSERT INTO eb_meishida_batch_job (job_no, request_id, payload_hash, scope, mer_id, job_type, status, '
                . 'target_count, success_count, failed_count, skipped_count, source, params_json, fail_csv, error_message, '
                . 'operator_id, operator_name, started_at, create_time, update_time) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $jobNo, $requestId, $payloadHash, $scope, $merId, $type, 'running',
                    $targetCount, (string)($input['source'] ?? 'ids'),
                    $this->safeJson($payload),
                    '', '',
                    (int)($ctx['operator_id'] ?? 0),
                    mb_substr((string)($ctx['operator_name'] ?? ''), 0, 64),
                    $now, $now, $now,
                ]
            );
            $jobId = $this->db->lastInsertId();
        } catch (\Throwable $e) {
            // 并发下唯一键冲突：回读同 request_id 的 job
            $again = $this->findByRequestId($requestId);
            if ($again) {
                if ((string)$again['payload_hash'] !== $payloadHash) {
                    throw new BatchException('该 request_id 已用于另一批操作，请更换 request_id', 409, 'BATCH_REQUEST_ID_CONFLICT');
                }
                return $this->formatJob($again, true);
            }
            throw $e;
        }
        if ($jobId <= 0) {
            throw new BatchException('作业创建失败（未取得 job_id）', 500, 'BATCH_JOB_CREATE');
        }

        // 6) 逐条执行
        $success = 0;
        $failed = 0;
        $skipped = 0;
        $failedRows = [];
        $jobCtx = [
            'scope' => $scope,
            'mer_id' => $merId,
            'operator_id' => (int)($ctx['operator_id'] ?? 0),
            'operator_name' => (string)($ctx['operator_name'] ?? ''),
            'job_id' => $jobId,
        ];
        foreach ($ids as $id) {
            try {
                $res = $handler->apply($id, $payload, $jobCtx);
                $ok = !empty($res['ok']);
                $reason = (string)($res['reason'] ?? '');
                $old = (string)($res['old_value'] ?? '');
                $isSkipped = !empty($res['skipped']) && $ok;
            } catch (\Throwable $e) {
                $ok = false;
                $reason = $e instanceof BatchException ? $e->getMessage() : ('执行异常：' . $e->getMessage());
                $old = '';
                $isSkipped = false;
            }
            $itemStatus = $ok ? 'success' : 'failed';
            try {
                $this->db->exec(
                    'INSERT INTO eb_meishida_batch_job_item (job_id, target_id, status, reason, old_value, create_time) '
                    . 'VALUES (?, ?, ?, ?, ?, ?)',
                    [$jobId, $id, $itemStatus, mb_substr($reason, 0, 255), mb_substr($old, 0, 500), date('Y-m-d H:i:s')]
                );
            } catch (\Throwable $e) {
                // 明细写失败不能反向污染业务；继续统计
            }
            if ($ok) {
                $success++;
                if ($isSkipped) $skipped++;
            } else {
                $failed++;
                $failedRows[] = ['id' => $id, 'reason' => $reason, 'old_value' => $old];
            }
        }

        // 7) 失败 CSV
        $failCsv = '';
        if ($failedRows) {
            try {
                $failCsv = $this->csv->write($jobId, $failedRows);
            } catch (\Throwable $e) {
                $failCsv = '';
            }
        }

        // 8) 收尾状态
        if ($failed === 0) {
            $status = 'success';
        } elseif ($success === 0) {
            $status = 'failed';
        } else {
            $status = 'partial';
        }
        $finished = date('Y-m-d H:i:s');
        $this->db->exec(
            'UPDATE eb_meishida_batch_job SET status = ?, success_count = ?, failed_count = ?, skipped_count = ?, '
            . 'fail_csv = ?, finished_at = ?, update_time = ? WHERE job_id = ?',
            [$status, $success, $failed, $skipped, $failCsv, $finished, $finished, $jobId]
        );

        $job = $this->findById($jobId);
        $out = $this->formatJob($job ?: [], false);
        $out['failed_rows'] = array_slice($failedRows, 0, 20);
        return $out;
    }

    /** job 详情（供列表/详情接口） */
    public function get(int $jobId, string $scope = '', int $merId = 0): array
    {
        $job = $this->findById($jobId);
        if (!$job) {
            throw new BatchException('作业不存在', 404, 'BATCH_JOB_NOT_FOUND');
        }
        if ($scope !== '' && (string)$job['scope'] !== $scope) {
            throw new BatchException('作业不存在', 404, 'BATCH_JOB_NOT_FOUND');
        }
        if ($scope === 'merchant' && (int)$job['mer_id'] !== $merId) {
            throw new BatchException('作业不存在', 404, 'BATCH_JOB_NOT_FOUND');
        }
        $out = $this->formatJob($job, false);
        $out['items'] = $this->db->all(
            'SELECT target_id, status, reason, old_value, create_time FROM eb_meishida_batch_job_item WHERE job_id = ? ORDER BY item_id ASC LIMIT 200',
            [$jobId]
        );
        return $out;
    }

    /** 作业列表 */
    public function lst(string $scope, int $merId, int $page, int $limit): array
    {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $where = 'scope = ?';
        $bind = [$scope];
        if ($scope === 'merchant') {
            $where .= ' AND mer_id = ?';
            $bind[] = $merId;
        }
        $row = $this->db->one('SELECT COUNT(*) AS c FROM eb_meishida_batch_job WHERE ' . $where, $bind);
        $total = (int)($row['c'] ?? 0);
        $offset = ($page - 1) * $limit;
        $rows = $this->db->all(
            'SELECT * FROM eb_meishida_batch_job WHERE ' . $where . ' ORDER BY job_id DESC LIMIT ' . $offset . ',' . $limit,
            $bind
        );
        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->formatJob($r, false);
        }
        return ['list' => $list, 'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    /** 失败 CSV 绝对路径（下载接口用；校验归属） */
    public function csvAbsolutePath(int $jobId, string $scope = '', int $merId = 0): string
    {
        $job = $this->get($jobId, $scope, $merId);
        if (empty($job['fail_csv'])) {
            throw new BatchException('该作业没有失败明细', 404, 'BATCH_CSV_NOT_FOUND');
        }
        return $this->csv->absolutePath((string)$job['fail_csv']);
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    private function findByRequestId(string $requestId): ?array
    {
        return $this->db->one('SELECT * FROM eb_meishida_batch_job WHERE request_id = ? LIMIT 1', [$requestId]);
    }

    private function findById(int $jobId): ?array
    {
        return $this->db->one('SELECT * FROM eb_meishida_batch_job WHERE job_id = ? LIMIT 1', [$jobId]);
    }

    private function payloadHash(string $scope, int $merId, string $type, array $ids, array $payload): string
    {
        sort($ids, SORT_NUMERIC);
        $canonical = json_encode([
            'scope' => $scope,
            'mer_id' => $merId,
            'type' => $type,
            'ids' => array_values($ids),
            'payload' => $this->canonicalize($payload),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return hash('sha256', (string)$canonical);
    }

    private function canonicalize($value)
    {
        if (is_array($value)) {
            ksort($value);
            foreach ($value as $k => $v) {
                $value[$k] = $this->canonicalize($v);
            }
        }
        return $value;
    }

    private function safeJson(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? '{}' : mb_substr($json, 0, 60000);
    }

    private function formatJob(array $job, bool $replayed): array
    {
        $jobId = (int)($job['job_id'] ?? 0);
        $scope = (string)($job['scope'] ?? 'platform');
        $csv = (string)($job['fail_csv'] ?? '');
        $prefix = $scope === 'merchant' ? '/mer' : '/sys';
        return [
            'job_id' => $jobId,
            'job_no' => (string)($job['job_no'] ?? ''),
            'job_type' => (string)($job['job_type'] ?? ''),
            'status' => (string)($job['status'] ?? ''),
            'scope' => $scope,
            'mer_id' => (int)($job['mer_id'] ?? 0),
            'target_count' => (int)($job['target_count'] ?? 0),
            'success_count' => (int)($job['success_count'] ?? 0),
            'failed_count' => (int)($job['failed_count'] ?? 0),
            'skipped_count' => (int)($job['skipped_count'] ?? 0),
            'fail_csv' => $csv,
            'fail_csv_url' => $csv !== '' ? ($prefix . '/meishida/batch/job/download?job_id=' . $jobId) : '',
            'started_at' => (string)($job['started_at'] ?? ''),
            'finished_at' => (string)($job['finished_at'] ?? ''),
            'operator_id' => (int)($job['operator_id'] ?? 0),
            'operator_name' => (string)($job['operator_name'] ?? ''),
            'replayed' => $replayed,
        ];
    }
}
