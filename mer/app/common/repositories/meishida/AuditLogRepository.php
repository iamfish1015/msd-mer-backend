<?php
// +----------------------------------------------------------------------
// | 每食达 V5 · 关键操作审计
// | AuditLogRepository：统一审计表的唯一读写口（写入 / 筛选查询 / 导出 / 下拉枚举）
// | 写在 eb_msd_operation_log（方案 A：扩展现有表，表名不变）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\AuditCodes;
use app\common\services\meishida\AuditSanitizer;
use think\facade\Db;

class AuditLogRepository
{
    /** 统一审计表（方案 A：扩展现有表，不新建表） */
    const TABLE = 'msd_operation_log';

    /** 历史兼容只读视图（4 张老表 UNION） */
    const LEGACY_VIEW = 'v_audit_union';

    /** 列表/导出可返回的列（避免 select * 带出无用大字段） */
    const LIST_FIELDS = 'log_id,create_time,op_code,domain,module,action,source,operator_type,'
        . 'admin_id,admin_account,operator_name,operator_role,merchant_id,target_type,target_id,'
        . 'target_sn,before_json,after_json,diff_json,result,err_msg,remark,ip,request_id';

    /**
     * 写入一行审计
     * 注意：调用方（AuditService）已做兜底 try/catch；本方法仍保证不抛业务异常
     *
     * @param array $row 结构化审计行（字段见 AuditService::buildRow）
     * @return int 新 log_id；失败返回 0
     */
    public function insert(array $row): int
    {
        try {
            $data = [
                'op_code'       => self::cut((string)($row['op_code'] ?? ''), 64),
                'domain'        => self::cut((string)($row['domain'] ?? ''), 32),
                'module'        => self::cut((string)($row['module'] ?? ''), 32),
                'action'        => self::cut((string)($row['action'] ?? ''), 32),
                'source'        => self::cut((string)($row['source'] ?? ''), 16),
                'operator_type' => self::cut((string)($row['operator_type'] ?? ''), 20),
                'admin_id'      => (int)($row['admin_id'] ?? 0),
                'admin_account' => self::cut((string)($row['admin_account'] ?? ''), 32),
                'operator_name' => self::cut((string)($row['operator_name'] ?? ''), 64),
                'operator_role' => self::cut((string)($row['operator_role'] ?? ''), 128),
                'merchant_id'   => (int)($row['merchant_id'] ?? 0),
                'target_type'   => self::cut((string)($row['target_type'] ?? ''), 32),
                'target_id'     => (int)($row['target_id'] ?? 0),
                'target_sn'     => self::cut((string)($row['target_sn'] ?? ''), 64),
                'before_json'   => self::jsonOrEmpty($row['before_json'] ?? null),
                'after_json'    => self::jsonOrEmpty($row['after_json'] ?? null),
                'diff_json'     => self::jsonOrEmpty($row['diff_json'] ?? null),
                'result'        => (int)($row['result'] ?? AuditCodes::RESULT_OK) === 0 ? 0 : 1,
                'err_msg'       => self::cut((string)($row['err_msg'] ?? ''), 200),
                'remark'        => self::cut((string)($row['remark'] ?? ''), 255),
                'ip'            => self::cut((string)($row['ip'] ?? ''), 64),
                'ua'            => self::cut((string)($row['ua'] ?? ''), 255),
                'request_id'    => self::cut((string)($row['request_id'] ?? ''), 64),
                'create_time'   => $row['create_time'] ?? date('Y-m-d H:i:s'),
            ];
            return (int)Db::name(self::TABLE)->insertGetId($data);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 平台端查询（筛选：操作人 / 时间 / 模块 / 操作码 / 对象ID / 结果 / 商户 / 关键词）
     *
     * @param array $filters
     * @return array{count:int,total_amount:float,list:array}
     */
    public function lst(array $filters): array
    {
        $page = max(1, (int)($filters['page'] ?? 1));
        $limit = min(100, max(1, (int)($filters['limit'] ?? 20)));

        $query = Db::name(self::TABLE);
        $this->applyFilters($query, $filters);

        $count = (int)$query->count();
        $list = $query->field(self::LIST_FIELDS)
            ->order('log_id DESC')
            ->page($page, $limit)
            ->select()->toArray();

        return [
            'count' => $count,
            'list'  => array_map([self::class, 'formatRow'], $list),
        ];
    }

    /**
     * 导出（CSV 用）：不分页，硬上限 10000 行，按时间倒序
     */
    public function exportRows(array $filters, int $limit = 10000): array
    {
        $limit = min(10000, max(1, $limit));
        $query = Db::name(self::TABLE);
        $this->applyFilters($query, $filters);
        $list = $query->field(self::LIST_FIELDS)
            ->order('log_id DESC')
            ->limit($limit)
            ->select()->toArray();
        return array_map([self::class, 'formatRow'], $list);
    }

    /**
     * 历史兼容查询（v_audit_union），字段与 lst() 对齐
     */
    public function legacyLst(array $filters): array
    {
        $page = max(1, (int)($filters['page'] ?? 1));
        $limit = min(100, max(1, (int)($filters['limit'] ?? 20)));
        $query = Db::name(self::LEGACY_VIEW);
        $this->applyFilters($query, $filters, true);
        $count = (int)$query->count();
        $list = $query->field('ref_id,tbl,create_time,op_code,domain,module,action,source,operator_type,'
                . 'operator_id,operator_name,operator_role,merchant_id,target_type,target_id,target_sn,'
                . 'before_json,after_json,diff_json,result,err_msg,remark,ip,legacy_flag')
            ->order('create_time DESC')
            ->page($page, $limit)
            ->select()->toArray();
        foreach ($list as &$row) {
            $row['log_id'] = (int)$row['ref_id'];
            $row['admin_id'] = (int)$row['operator_id'];
            $row = self::formatRow($row);
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    /**
     * 页面筛选项枚举（模块 / 操作码 / 来源端 / 结果）
     */
    public function options(): array
    {
        $modules = [];
        try {
            $modules = Db::name(self::TABLE)->distinct(true)->where('module', '<>', '')->column('module');
        } catch (\Throwable $e) {
            $modules = [];
        }
        $shadow = [];
        try {
            $rows = Db::name(self::TABLE)->group('op_code')->field('op_code,COUNT(*) AS c')
                ->order('c DESC')->limit(200)->select()->toArray();
            foreach ($rows as $r) {
                $code = (string)$r['op_code'];
                $shadow[$code] = ['label' => AuditCodes::label($code), 'count' => (int)$r['c']];
            }
        } catch (\Throwable $e) {
            $shadow = [];
        }
        return [
            'domains'  => AuditCodes::domains(),
            'modules'  => array_values(array_unique(array_merge($modules, ['product', 'order', 'refund', 'staff', 'role', 'profit', 'withdraw', 'merchant', 'join', 'settlement', 'coupon']))),
            'op_codes' => AuditCodes::labels(),
            'sources'  => [
                AuditCodes::SRC_PLATFORM => '平台端',
                AuditCodes::SRC_MERCHANT => '商户端',
                AuditCodes::SRC_STAFF    => '员工端',
                AuditCodes::SRC_API      => '接口',
                AuditCodes::SRC_CRON     => '定时任务',
                AuditCodes::SRC_SYSTEM   => '系统',
            ],
            'results'  => ['1' => '成功', '0' => '失败'],
            'shadow'   => $shadow,
        ];
    }

    /**
     * 页面「改前→改后」文案化：优先 diff_json，退化为 before/after 对比
     */
    public static function humanDiff(array $row): string
    {
        $diff = self::decode($row['diff_json'] ?? '');
        $texts = [];
        if (is_array($diff)) {
            foreach ($diff as $field => $pair) {
                if (!is_array($pair)) {
                    continue;
                }
                $from = array_key_exists('from', $pair) ? $pair['from'] : null;
                $to = array_key_exists('to', $pair) ? $pair['to'] : null;
                $texts[] = $field . ' ' . self::val($from) . ' → ' . self::val($to);
                if (count($texts) >= 3) {
                    break;
                }
            }
        }
        if (!$texts) {
            $before = self::decode($row['before_json'] ?? '');
            $after = self::decode($row['after_json'] ?? '');
            if (is_array($before) || is_array($after)) {
                $keys = array_unique(array_merge(array_keys((array)$before), array_keys((array)$after)));
                foreach ($keys as $k) {
                    $b = is_array($before) && array_key_exists($k, $before) ? $before[$k] : null;
                    $a = is_array($after) && array_key_exists($k, $after) ? $after[$k] : null;
                    if (self::val($b) === self::val($a)) {
                        continue;
                    }
                    $texts[] = $k . ' ' . self::val($b) . ' → ' . self::val($a);
                    if (count($texts) >= 3) {
                        break;
                    }
                }
            }
        }
        return $texts ? implode('；', $texts) : (string)($row['remark'] ?? '');
    }

    /**
     * 单行输出整形（列表接口与导出共用）
     */
    public static function formatRow(array $row): array
    {
        $row['log_id'] = (int)($row['log_id'] ?? 0);
        $row['admin_id'] = (int)($row['admin_id'] ?? 0);
        $row['merchant_id'] = (int)($row['merchant_id'] ?? 0);
        $row['target_id'] = (int)($row['target_id'] ?? 0);
        $row['result'] = (int)($row['result'] ?? 1);
        $row['op_label'] = AuditCodes::label((string)($row['op_code'] ?? ''));
        $row['source_label'] = AuditCodes::sourceLabel((string)($row['source'] ?? ''));
        $row['result_label'] = $row['result'] === 1 ? '成功' : '失败';
        $row['diff_text'] = self::humanDiff($row);
        return $row;
    }

    // ------------------------------------------------------------------ 内部

    /**
     * @param \think\db\Query $query
     * @param array $f
     * @param bool $legacy 视图模式下列名不同（operator_id）
     */
    protected function applyFilters($query, array $f, bool $legacy = false): void
    {
        $opIdCol = $legacy ? 'operator_id' : 'admin_id';

        $operator = trim((string)($f['operator'] ?? ''));
        if ($operator !== '') {
            $query->where(function ($q) use ($operator, $opIdCol) {
                $q->whereLike('operator_name', '%' . $operator . '%')
                    ->whereOr('admin_account', 'like', '%' . $operator . '%');
                if (ctype_digit($operator)) {
                    $q->whereOr($opIdCol, (int)$operator);
                }
            });
        }
        if (!empty($f['start_time'])) {
            $query->where('create_time', '>=', (string)$f['start_time']);
        }
        if (!empty($f['end_time'])) {
            $query->where('create_time', '<=', (string)$f['end_time']);
        }
        if (!empty($f['domain'])) {
            $query->where('domain', (string)$f['domain']);
        }
        if (!empty($f['module'])) {
            $query->where('module', (string)$f['module']);
        }
        if (!empty($f['source'])) {
            $query->where('source', (string)$f['source']);
        }
        if (!empty($f['op_code'])) {
            $code = (string)$f['op_code'];
            if (substr($code, -1) === '.') {
                $query->whereLike('op_code', $code . '%');
            } else {
                $query->where('op_code', $code);
            }
        }
        if (!empty($f['target_type'])) {
            $query->where('target_type', (string)$f['target_type']);
        }
        if (!empty($f['target_id'])) {
            $query->where('target_id', (int)$f['target_id']);
        }
        if (!empty($f['target_sn'])) {
            $query->whereLike('target_sn', '%' . (string)$f['target_sn'] . '%');
        }
        if (!empty($f['merchant_id'])) {
            $query->where('merchant_id', (int)$f['merchant_id']);
        }
        if (isset($f['result']) && $f['result'] !== '' && $f['result'] !== null) {
            $query->where('result', (int)$f['result'] === 0 ? 0 : 1);
        }
        $keyword = trim((string)($f['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('remark', '%' . $keyword . '%')
                    ->whereOr('target_sn', 'like', '%' . $keyword . '%')
                    ->whereOr('err_msg', 'like', '%' . $keyword . '%');
            });
        }
    }

    /** 统一审计表列宽兜底（与 DDL 对齐） */
    protected static function cut(string $s, int $max): string
    {
        if ($max <= 0) {
            return '';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($s, 0, $max, 'UTF-8');
        }
        return substr($s, 0, $max);
    }

    protected static function jsonOrEmpty($value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_string($value)) {
            return AuditSanitizer::clip($value);
        }
        return AuditSanitizer::toJson($value);
    }

    protected static function decode($value)
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $out = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $out : null;
    }

    protected static function val($v): string
    {
        if ($v === null) {
            return '空';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_array($v)) {
            $json = json_encode($v, JSON_UNESCAPED_UNICODE);
            return $json === false ? '[...]' : (strlen($json) > 60 ? substr($json, 0, 60) . '…' : $json);
        }
        $s = (string)$v;
        return $s === '' ? '空' : (strlen($s) > 60 ? substr($s, 0, 60) . '…' : $s);
    }
}
