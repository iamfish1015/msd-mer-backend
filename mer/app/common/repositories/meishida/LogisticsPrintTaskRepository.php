<?php
// +----------------------------------------------------------------------
// | 每食达 B3：打单任务仓库
// | OWNER: b3-be-flow-a
// | 表：eb_msd_print_task（P0 代打：print_source=merchant|warehouse）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use think\facade\Cache;
use think\facade\Db;

class LogisticsPrintTaskRepository
{
    const TABLE = 'msd_print_task';

    /** 幂等去重窗口（秒）：同 key 10 分钟内返回首次任务 */
    const IDEM_WINDOW_SECONDS = 600;

    /** 新建打单任务 @return array{taskId:int,taskNo:string,...} */
    public function create(array $data): array
    {
        $now = date('Y-m-d H:i:s');
        $taskNo = trim((string)($data['task_no'] ?? ''));
        if ($taskNo === '') $taskNo = $this->nextTaskNo();
        $orderSns = $data['order_sns'] ?? ($data['order_sns_json'] ?? []);
        if (is_array($orderSns)) $orderSns = json_encode(array_values($orderSns), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $label = $data['label'] ?? ($data['label_json'] ?? null);
        if (is_array($label)) $label = json_encode($label, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $row = [
            'task_no' => mb_substr($taskNo, 0, 32),
            'mer_id' => (int)($data['mer_id'] ?? 0),
            'operator_uid' => (int)($data['operator_uid'] ?? 0),
            'operator_role' => mb_substr((string)($data['operator_role'] ?? 'merchant'), 0, 16),
            'template' => mb_substr((string)($data['template'] ?? 'label_60x40'), 0, 20),
            'session' => mb_substr((string)($data['session'] ?? ''), 0, 8),
            'cutoff_at' => $data['cutoff_at'] ?? null,
            'order_count' => max(0, (int)($data['order_count'] ?? 0)),
            'label_count' => max(0, (int)($data['label_count'] ?? 0)),
            'reprint' => !empty($data['reprint']) ? 1 : 0,
            'reprint_reason' => mb_substr((string)($data['reprint_reason'] ?? ''), 0, 64),
            'order_sns_json' => is_string($orderSns) ? $orderSns : '[]',
            'label_json' => is_string($label) ? $label : null,
            'printer_sn' => mb_substr((string)($data['printer_sn'] ?? ''), 0, 64),
            'client_ip' => mb_substr((string)($data['client_ip'] ?? ''), 0, 64),
            'app_version' => mb_substr((string)($data['app_version'] ?? ''), 0, 16),
            'idempotency_key' => mb_substr((string)($data['idempotency_key'] ?? ''), 0, 64),
            'status' => mb_substr((string)($data['status'] ?? 'done'), 0, 12),
            'error_msg' => mb_substr((string)($data['error_msg'] ?? ''), 0, 255),
            'print_source' => mb_substr((string)($data['print_source'] ?? 'merchant'), 0, 12),
            'create_time' => $now,
            'update_time' => $now,
        ];
        $lastErr = null;
        for ($i = 0; $i < 4; $i++) {
            try {
                $id = (int)Db::name(self::TABLE)->insertGetId($row);
                return ['taskId' => $id, 'taskNo' => $row['task_no'], 'status' => $row['status']];
            } catch (\Throwable $e) {
                $lastErr = $e;
                if ($this->isDuplicate($e) && strpos((string)$e->getMessage(), 'task_no') !== false && $i < 3) {
                    usleep(20000 * ($i + 1));
                    $row['task_no'] = $this->nextTaskNo();
                    continue;
                }
                throw $e;
            }
        }
        throw new LogisticsException(LogisticsErrorCode::SERVICE_UNAVAILABLE, '生成打单任务号失败，请重试');
    }

    /**
     * 按幂等键查（同 key 10 分钟内去重）
     * @param string $idempotencyKey X-Idempotency-Key / body.idempotencyKey
     * @param int $merId 商户 ID（0=不按商户过滤，平台代打跨商户时使用）
     * @return array|null
     */
    public function findByIdem(string $idempotencyKey, int $merId = 0): ?array
    {
        $key = trim($idempotencyKey);
        if ($key === '') return null;
        $q = Db::name(self::TABLE)->where('idempotency_key', mb_substr($key, 0, 64))
            ->where('create_time', '>=', date('Y-m-d H:i:s', time() - self::IDEM_WINDOW_SECONDS));
        if ($merId > 0) $q->where('mer_id', $merId);
        $row = $q->order('task_id desc')->find();
        return $row ?: null;
    }

    /** 按任务号查 @return array|null */
    public function byTaskNo(string $taskNo): ?array
    {
        $taskNo = trim($taskNo);
        if ($taskNo === '') return null;
        $row = Db::name(self::TABLE)->where('task_no', $taskNo)->find();
        return $row ?: null;
    }

    /** 按任务 ID 查 @return array|null */
    public function byId(int $taskId): ?array
    {
        if ($taskId <= 0) return null;
        $row = Db::name(self::TABLE)->where('task_id', $taskId)->find();
        return $row ?: null;
    }

    /**
     * 生成下一个任务号 PT+yyyyMMdd+4位（Redis 日序 + DB 当日最大值兜底，防冲突）
     * @return string
     */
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
            // Redis 不可用：退回 DB 最大序号 + 随机抖动（insert 冲突时 create() 会重试）
        }
        return $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
    }

    private function isDuplicate(\Throwable $e): bool
    {
        $msg = (string)$e->getMessage();
        if (strpos($msg, 'Duplicate entry') !== false || strpos($msg, '1062') !== false) return true;
        $code = (int)$e->getCode();
        return $code === 23000 || $code === 1062;
    }
}
