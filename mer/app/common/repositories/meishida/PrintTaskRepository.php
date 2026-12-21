<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打印任务仓库
// | OWNER: b2-print
// | 表：eb_meishida_print_task（task_id 幂等 / 数据快照 / 状态机 / 重试 / 补打）
// | 说明：与批次1 的 eb_msd_print_task（客户端标签打印）不是同一张表，勿混用。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\print\PrintErrorCode;
use app\common\services\meishida\print\PrintException;
use think\facade\Cache;
use think\facade\Db;

class PrintTaskRepository
{
    const TABLE = 'meishida_print_task';

    /** 状态机 */
    const STATUS = [
        'pending' => '排队中',
        'printing' => '打印中',
        'success' => '打印成功',
        'failed' => '打印失败',
        'canceled' => '已取消',
    ];

    /** 新建任务（task_no 冲突自动换号重试；幂等键冲突抛 IDEMPOTENCY_CONFLICT 给上层） */
    public function create(array $data): array
    {
        $now = date('Y-m-d H:i:s');
        $idemKey = trim((string)($data['idempotency_key'] ?? ''));
        $row = [
            'task_no' => mb_substr((string)($data['task_no'] ?? ''), 0, 32),
            // 空幂等键必须存 NULL：uk_idem 是唯一索引，空字符串会互相冲突
            'idempotency_key' => $idemKey === '' ? null : mb_substr($idemKey, 0, 64),
            'doc_type' => mb_substr((string)($data['doc_type'] ?? 'pick'), 0, 16),
            'doc_no' => mb_substr((string)($data['doc_no'] ?? ''), 0, 64),
            'biz_type' => mb_substr((string)($data['biz_type'] ?? 'batch'), 0, 16),
            'biz_no' => mb_substr((string)($data['biz_no'] ?? ''), 0, 64),
            'paper' => mb_substr((string)($data['paper'] ?? 'a4'), 0, 16),
            'driver' => mb_substr((string)($data['driver'] ?? 'browser'), 0, 16),
            'device_id' => (int)($data['device_id'] ?? 0),
            'device_no' => mb_substr((string)($data['device_no'] ?? ''), 0, 32),
            'mer_id' => (int)($data['mer_id'] ?? 0),
            'warehouse_code' => mb_substr((string)($data['warehouse_code'] ?? ''), 0, 32),
            'payload_json' => $this->json($data['payload'] ?? ($data['payload_json'] ?? [])),
            'content_snapshot' => (string)($data['content_snapshot'] ?? ''),
            'content_format' => mb_substr((string)($data['content_format'] ?? ''), 0, 8),
            'status' => mb_substr((string)($data['status'] ?? 'pending'), 0, 12),
            'retry_count' => max(0, (int)($data['retry_count'] ?? 0)),
            'reprint_count' => max(0, (int)($data['reprint_count'] ?? 0)),
            'attempt_count' => max(0, (int)($data['attempt_count'] ?? 0)),
            'operator_type' => mb_substr((string)($data['operator_type'] ?? 'platform'), 0, 12),
            'operator_uid' => (int)($data['operator_uid'] ?? 0),
            'operator_name' => mb_substr((string)($data['operator_name'] ?? ''), 0, 64),
            'last_error' => mb_substr((string)($data['last_error'] ?? ''), 0, 255),
            'next_retry_at' => $data['next_retry_at'] ?? null,
            'remark' => mb_substr((string)($data['remark'] ?? ''), 0, 255),
            'create_time' => $now,
            'update_time' => $now,
        ];
        if ($row['task_no'] === '') $row['task_no'] = $this->nextTaskNo();
        for ($i = 0; $i < 4; $i++) {
            try {
                $id = (int)Db::name(self::TABLE)->insertGetId($row);
                return ['task_id' => $id, 'task_no' => $row['task_no'], 'status' => $row['status']];
            } catch (\Throwable $e) {
                $msg = (string)$e->getMessage();
                if (stripos($msg, 'Duplicate entry') === false) throw $e;
                if (stripos($msg, 'uk_idem') !== false || stripos($msg, 'idempotency') !== false) {
                    throw new PrintException(PrintErrorCode::IDEMPOTENCY_CONFLICT, '同幂等键的任务已存在');
                }
                if ($i >= 3) throw $e;
                usleep(20000 * ($i + 1));
                $row['task_no'] = $this->nextTaskNo();
            }
        }
        throw new PrintException(PrintErrorCode::SERVICE_UNAVAILABLE, '生成打印任务号失败，请重试');
    }

    public function byId(int $taskId): ?array
    {
        if ($taskId <= 0) return null;
        $row = Db::name(self::TABLE)->where('task_id', $taskId)->find();
        return $row ?: null;
    }

    public function byTaskNo(string $taskNo): ?array
    {
        $taskNo = trim($taskNo);
        if ($taskNo === '') return null;
        $row = Db::name(self::TABLE)->where('task_no', $taskNo)->find();
        return $row ?: null;
    }

    /** 幂等键查（不带时间窗：task_id 幂等是硬要求，重复提交必须命中同一任务） */
    public function byIdem(string $key, int $merId = 0): ?array
    {
        $key = trim($key);
        if ($key === '') return null;
        $q = Db::name(self::TABLE)->where('idempotency_key', mb_substr($key, 0, 64));
        if ($merId > 0) $q->where('mer_id', $merId);
        $row = $q->order('task_id desc')->find();
        return $row ?: null;
    }

    /** 同单据已成功补打次数（跨任务累计，以日志为准） */
    public function reprintUsed(int $merId, string $docType, string $docNo): int
    {
        return (int)Db::name('meishida_print_log')
            ->where('mer_id', $merId)
            ->where('doc_type', $docType)
            ->where('doc_no', $docNo)
            ->where('action', 'reprint')
            ->where('status', 'success')
            ->count();
    }

    /** 任务列表（平台/商户共用；商户端由控制器强制 mer_id） */
    public function lst(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::TABLE);
        if (!empty($where['task_id'])) $q->where('task_id', (int)$where['task_id']);
        if (!empty($where['task_no'])) $q->where('task_no', (string)$where['task_no']);
        if (!empty($where['doc_no'])) $q->whereLike('doc_no', '%' . (string)$where['doc_no'] . '%');
        if (!empty($where['doc_type'])) $q->where('doc_type', (string)$where['doc_type']);
        if (!empty($where['mer_id'])) $q->where('mer_id', (int)$where['mer_id']);
        if (!empty($where['device_id'])) $q->where('device_id', (int)$where['device_id']);
        if (!empty($where['driver'])) $q->where('driver', (string)$where['driver']);
        if (!empty($where['status'])) $q->where('status', (string)$where['status']);
        if (!empty($where['operator_uid'])) $q->where('operator_uid', (int)$where['operator_uid']);
        if (!empty($where['date_start'])) $q->where('create_time', '>=', (string)$where['date_start'] . ' 00:00:00');
        if (!empty($where['date_end'])) $q->where('create_time', '<=', (string)$where['date_end'] . ' 23:59:59');
        $total = (clone $q)->count();
        $rows = $q->order('task_id desc')->page($page, $limit)->select()->toArray();
        return ['list' => array_map([$this, 'present'], $rows), 'total' => (int)$total];
    }

    public function update(int $taskId, array $data): void
    {
        $allow = [
            'status', 'retry_count', 'reprint_count', 'attempt_count', 'last_error',
            'next_retry_at', 'printed_at', 'driver', 'device_id', 'device_no',
            'content_snapshot', 'content_format', 'paper', 'operator_uid', 'operator_name', 'remark',
        ];
        $row = [];
        foreach ($allow as $k) {
            if (array_key_exists($k, $data)) $row[$k] = $data[$k];
        }
        if (!$row) return;
        $row['update_time'] = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('task_id', $taskId)->update($row);
    }

    /** 到期需重试的任务（供 retry 命令/轮询接口捞取） */
    public function dueForRetry(int $limit = 50): array
    {
        return Db::name(self::TABLE)
            ->where('status', 'pending')
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', date('Y-m-d H:i:s'))
            ->order('next_retry_at asc,task_id asc')
            ->limit($limit)->select()->toArray();
    }

    /** 任务号 PT+yyyyMMdd+4位（Redis 日序 + DB 兜底） */
    public function nextTaskNo(): string
    {
        $ymd = date('Ymd');
        $prefix = 'PT' . $ymd;
        $seq = 1;
        try {
            $last = Db::name(self::TABLE)->whereLike('task_no', $prefix . '%')
                ->order('task_no', 'desc')->value('task_no');
            if ($last) {
                $suffix = substr((string)$last, strlen($prefix));
                if (ctype_digit($suffix)) $seq = (int)$suffix + 1;
            }
        } catch (\Throwable $e) {
            $seq = 1;
        }
        try {
            $redisSeq = (int)Cache::store('redis')->inc('msd_print_task_no:' . $ymd, 1);
            if ($redisSeq > $seq) $seq = $redisSeq;
        } catch (\Throwable $e) {
            // Redis 不可用：用 DB 最大序号兜底
        }
        return $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
    }

    /** 对外展示：payload 解码；content_snapshot 太大，列表只回 has_content_snapshot */
    public function present(array $row): array
    {
        $row = (array)$row;
        $row['status_name'] = self::STATUS[(string)($row['status'] ?? '')] ?? (string)($row['status'] ?? '');
        $row['payload'] = $this->decodeJson((string)($row['payload_json'] ?? ''));
        unset($row['payload_json']);
        $row['has_content_snapshot'] = trim((string)($row['content_snapshot'] ?? '')) !== '';
        unset($row['content_snapshot']);
        return $row;
    }

    private function json($v): string
    {
        if (is_string($v)) return $v === '' ? '{}' : $v;
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    private function decodeJson(string $raw): array
    {
        if (trim($raw) === '') return [];
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }
}
