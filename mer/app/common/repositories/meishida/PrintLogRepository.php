<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打印尝试日志仓库
// | OWNER: b2-print
// | 表：eb_meishida_print_log（每次尝试一行：谁/何时/哪台机/成功否/第几次/是否主管放行）
// | 红线：request_json / response_json 绝不含凭据明文（驱动侧已脱敏）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class PrintLogRepository
{
    const TABLE = 'meishida_print_log';

    /** 动作 */
    const ACTIONS = [
        'print' => '首次打印',
        'retry' => '失败重投',
        'reprint' => '补打',
        'test' => '测试打印',
        'preview' => '模板预览',
    ];

    public function add(array $data): int
    {
        $row = [
            'task_id' => (int)($data['task_id'] ?? 0),
            'task_no' => mb_substr((string)($data['task_no'] ?? ''), 0, 32),
            'doc_type' => mb_substr((string)($data['doc_type'] ?? ''), 0, 16),
            'doc_no' => mb_substr((string)($data['doc_no'] ?? ''), 0, 64),
            'mer_id' => (int)($data['mer_id'] ?? 0),
            'attempt_no' => max(1, (int)($data['attempt_no'] ?? 1)),
            'action' => mb_substr((string)($data['action'] ?? 'print'), 0, 12),
            'driver' => mb_substr((string)($data['driver'] ?? ''), 0, 16),
            'device_id' => (int)($data['device_id'] ?? 0),
            'device_no' => mb_substr((string)($data['device_no'] ?? ''), 0, 32),
            'status' => mb_substr((string)($data['status'] ?? 'failed'), 0, 12),
            'is_reprint' => !empty($data['is_reprint']) ? 1 : 0,
            'reprint_seq' => max(0, (int)($data['reprint_seq'] ?? 0)),
            'is_override' => !empty($data['is_override']) ? 1 : 0,
            'override_by' => mb_substr((string)($data['override_by'] ?? ''), 0, 64),
            'override_reason' => mb_substr((string)($data['override_reason'] ?? ''), 0, 255),
            'request_json' => $this->json($data['request'] ?? []),
            'response_json' => $this->json($data['response'] ?? []),
            'error_code' => mb_substr((string)($data['error_code'] ?? ''), 0, 32),
            'error_msg' => mb_substr((string)($data['error_msg'] ?? ''), 0, 255),
            'duration_ms' => max(0, (int)($data['duration_ms'] ?? 0)),
            'operator_type' => mb_substr((string)($data['operator_type'] ?? ''), 0, 12),
            'operator_uid' => (int)($data['operator_uid'] ?? 0),
            'operator_name' => mb_substr((string)($data['operator_name'] ?? ''), 0, 64),
            'create_time' => date('Y-m-d H:i:s'),
        ];
        return (int)Db::name(self::TABLE)->insertGetId($row);
    }

    /** 某任务的每次尝试（attempt_no 正序） */
    public function forTask(int $taskId): array
    {
        if ($taskId <= 0) return [];
        $rows = Db::name(self::TABLE)->where('task_id', $taskId)
            ->order('attempt_no asc,log_id asc')->select()->toArray();
        return array_map([$this, 'present'], $rows);
    }

    /** 某单据的全部尝试（补打留痕查询） */
    public function forDoc(int $merId, string $docType, string $docNo): array
    {
        $rows = Db::name(self::TABLE)->where('mer_id', $merId)
            ->where('doc_type', $docType)->where('doc_no', $docNo)
            ->order('log_id asc')->select()->toArray();
        return array_map([$this, 'present'], $rows);
    }

    public function present(array $row): array
    {
        $row = (array)$row;
        $row['action_name'] = self::ACTIONS[(string)($row['action'] ?? '')] ?? (string)($row['action'] ?? '');
        $row['request'] = $this->decode((string)($row['request_json'] ?? ''));
        $row['response'] = $this->decode((string)($row['response_json'] ?? ''));
        unset($row['request_json'], $row['response_json']);
        return $row;
    }

    private function json($v): string
    {
        if (is_string($v)) return $v === '' ? '{}' : $v;
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    private function decode(string $raw): array
    {
        if (trim($raw) === '') return [];
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }
}
