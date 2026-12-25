<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「营销/客服/系统」三域公共支撑（W4-be-rest · 2026-12-18）
// +----------------------------------------------------------------------
// | 为什么单独一层（不塞进 V6Support）：
// |   V6Support 已被 W1/W2/W3 多批共用，本波次只做追加能力，**一行不改**它，
// |   避免并行合并冲突；本类只承载本批 13 条接口需要的：脱敏 / 时间 / CSV / 审计落库。
// | 纪律：
// |   1) 缺数据一律 null（或省略字段）+ degraded[]，禁止 0 兜底（0 只能是真实统计值）
// |   2) 脱敏集中在本类：手机号 / 姓名 / IP / 密钥；调用方**不允许**自己拼截断逻辑
// |   3) 审计落 eb_msd_operation_log（与 V6WriteSupport::audit 同表同列），
// |      但走本批自有的字段白名单（只允许业务状态字段进 before/after，结构上无法带出密钥）
// |   4) 不打印凭据/令牌；本类不做任何 echo / var_dump
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use think\facade\Db;
use think\facade\Log;

class V6RestSupport
{
    public const TZ = 'Asia/Shanghai';

    /** 审计可落库的字段白名单（before/after 只允许这些键；其余直接丢弃） */
    public const AUDIT_FIELD_ALLOW = [
        'status', 'status_text', 'audit_remark', 'before_status', 'after_status',
        'action', 'reason', 'result', 'title', 'audience', 'type', 'count',
        'mer_id', 'uid', 'admin_id', 'role_ids', 'mer_ids', 'service_id', 'log_id',
        'supply_id', 'notice_count', 'receiver_platform', 'receiver_merchant',
        'target_uid', 'publish_id', 'unread', 'session_mer_id',
    ];

    // ==================================================================
    // 身份 / 超管闸
    // ==================================================================

    public static function isSuper(array $admin): bool
    {
        return V6PlatformPermService::isSuper($admin);
    }

    /**
     * 红线接口的超管闸（sys/admin.list、sys/role.list、sys/config.list）。
     * 命中返回 403 结构（供 Service 直出），未命中返回 null。
     * 说明：这三条即使被授予 sys.* 查看码也**只给超管**（老板口径：账号/角色/配置不对非超管开放）。
     */
    public static function superOnly(array $admin): ?array
    {
        if (self::isSuper($admin)) {
            return null;
        }
        return self::fail(403, 'SUPER_ONLY', '仅超级管理员可访问该功能', [
            'missing' => 'super_admin',
            'current_level' => (int)($admin['level'] ?? 1),
        ]);
    }

    // ==================================================================
    // 脱敏
    // ==================================================================

    /** 手机号：138****8000；空 → null（不伪造） */
    public static function maskPhone($phone): ?string
    {
        $p = trim((string)$phone);
        if ($p === '') return null;
        try {
            return V6Support::maskPhone($p);
        } catch (\Throwable $e) {
            return strlen($p) >= 7 ? substr($p, 0, 3) . '****' . substr($p, -4) : '***';
        }
    }

    /** 姓名：只留首字（张三 → 张*） */
    public static function maskName($name): ?string
    {
        $n = trim((string)$name);
        if ($n === '') return null;
        return mb_substr($n, 0, 1) . str_repeat('*', max(0, mb_strlen($n) - 1));
    }

    /** IP：保留前三段（172.18.0.1 → 172.18.0.*） */
    public static function maskIp($ip): ?string
    {
        $s = trim((string)$ip);
        if ($s === '') return null;
        if (strpos($s, '.') !== false) {
            $parts = explode('.', $s);
            if (count($parts) === 4) {
                return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.*';
            }
        }
        if (strpos($s, ':') !== false) {
            // IPv6：只留前两组
            $parts = explode(':', $s);
            return implode(':', array_slice($parts, 0, 2)) . ':****';
        }
        return '***';
    }

    /** 密钥/口令类：一律 *** */
    public static function maskSecret($v): string
    {
        $s = (string)$v;
        if ($s === '') return '';
        return '***';
    }

    /** 分段脱敏：保头 4 + 尾 4（mchid/appid 这类半敏感） */
    public static function maskPartial($v, int $head = 4, int $tail = 4): ?string
    {
        $s = trim((string)$v);
        if ($s === '') return null;
        $len = strlen($s);
        if ($len <= $head + $tail) return '***';
        return substr($s, 0, $head) . str_repeat('*', $len - $head - $tail) . substr($s, -$tail);
    }

    /** 微信号：保头 2 + 尾 2 */
    public static function maskWechat($v): ?string
    {
        $s = trim((string)$v);
        if ($s === '') return null;
        $len = mb_strlen($s);
        if ($len <= 3) return '***';
        return mb_substr($s, 0, 2) . '***' . mb_substr($s, -1);
    }

    // ==================================================================
    // 值处理（null 保留，不兜底 0）
    // ==================================================================

    public static function intOrNull($v): ?int
    {
        if ($v === null || $v === '') return null;
        if (!is_numeric($v)) return null;
        return (int)$v;
    }

    public static function floatOrNull($v): ?float
    {
        if ($v === null || $v === '') return null;
        if (!is_numeric($v)) return null;
        return (float)$v;
    }

    /** 金额：两位小数字符串；null 保留 null */
    public static function moneyOrNull($v): ?string
    {
        if ($v === null || $v === '') return null;
        if (!is_numeric($v)) return null;
        return number_format((float)$v, 2, '.', '');
    }

    /** 时间归一：支持 int 时间戳 / 'Y-m-d H:i:s' / 空；返回 Asia/Shanghai 字符串或 null */
    public static function dt($v, string $format = 'Y-m-d H:i:s'): ?string
    {
        if ($v === null || $v === '' || $v === 0 || $v === '0') return null;
        if (is_int($v) || (is_string($v) && ctype_digit($v))) {
            $ts = (int)$v;
            return $ts > 0 ? date($format, $ts) : null;
        }
        $s = trim((string)$v);
        if ($s === '') return null;
        $ts = strtotime($s);
        return $ts ? date($format, $ts) : null;
    }

    /** 时间戳（秒）；空 / 非法 → null */
    public static function tsOrNull($v): ?int
    {
        if ($v === null || $v === '') return null;
        if (is_int($v) || (is_string($v) && ctype_digit($v))) {
            $ts = (int)$v;
            return $ts > 0 ? $ts : null;
        }
        $ts = strtotime((string)$v);
        return $ts ?: null;
    }

    /** 枚举文案：$map[$v] ?? 未知识别串（不用 0/空串冒充） */
    public static function enumText(array $map, $v, string $unknown = '未知'): string
    {
        if ($v === null || $v === '') return $unknown;
        $k = is_bool($v) ? (int)$v : (is_numeric($v) ? (int)$v : (string)$v);
        return (string)($map[$k] ?? $unknown);
    }

    /** 整数集合参数：'1,2,3' / [1,2] → [1,2,3]（去 0/负数，最多 500 个） */
    public static function idList($raw): array
    {
        $arr = is_array($raw) ? $raw : V6Support::toArray($raw);
        $out = [];
        foreach ($arr as $one) {
            $id = (int)$one;
            if ($id > 0) $out[$id] = $id;
        }
        return array_slice(array_values($out), 0, 500);
    }

    /** 字符串参数（trim + 长度截断） */
    public static function str($request, string $key, string $default = '', int $max = 0): string
    {
        $v = trim((string)$request->param($key, $default));
        if ($max > 0 && mb_strlen($v) > $max) $v = mb_substr($v, 0, $max);
        return $v;
    }

    // ==================================================================
    // 分页 / 排序（复用 V6Support 口径：默认 20，上限 100）
    // ==================================================================

    /** @return array{0:int,1:int} */
    public static function pageParams($request): array
    {
        return V6Support::pageParams($request);
    }

    /**
     * 数组入参版分页（Service 已拿到白名单参数数组时用；口径与 V6Support::pageParams 完全一致）。
     * @return array{0:int,1:int}
     */
    public static function pageParamsFromArray(array $p): array
    {
        $page = (int)($p['page'] ?? 1);
        $pageSize = (int)($p['pageSize'] ?? V6Support::PAGE_DEFAULT);
        if ($page < 1) $page = 1;
        if ($pageSize < 1) $pageSize = V6Support::PAGE_DEFAULT;
        if ($pageSize > V6Support::PAGE_MAX) $pageSize = V6Support::PAGE_MAX;
        return [$page, $pageSize];
    }

    /** @return array{0:string,1:string} */
    public static function orderBy($request, array $whitelist, string $default, string $defaultDir = 'desc'): array
    {
        return V6Support::sortField($request, $whitelist, $default, $defaultDir);
    }

    public static function pageEnvelope(array $list, int $total, int $page, int $pageSize, array $extra = []): array
    {
        return V6Support::pageEnvelope($list, $total, $page, $pageSize, $extra);
    }

    // ==================================================================
    // 返回结构（与 W3 Profit Service 同构：Controller 只做信封）
    // ==================================================================

    public static function ok($data, array $degraded = [], array $degradedDetail = []): array
    {
        return [
            'ok' => true,
            'data' => $data,
            'degraded' => array_values(array_unique($degraded)),
            'degraded_detail' => $degradedDetail,
        ];
    }

    public static function fail(int $http, string $code, string $msg, array $data = [], string $field = ''): array
    {
        $out = ['ok' => false, 'http' => $http, 'code' => $code, 'msg' => $msg, 'data' => $data];
        if ($field !== '') $out['field'] = $field;
        return $out;
    }

    public static function deny(string $missing, string $msg = ''): array
    {
        return self::fail(403, 'PERM_DENIED', $msg !== '' ? $msg : ('无权限访问（需要权限码：' . $missing . '）'), [
            'missing' => $missing,
        ]);
    }

    // ==================================================================
    // CSV（系统操作日志导出用）
    // ==================================================================

    /**
     * 生成 CSV 文本（带 UTF-8 BOM，Excel 直接打开不乱码）。
     * @param array $headers 列名（中文）
     * @param array $rows    行（按 headers 的键取值；数组元素会 JSON 化）
     */
    public static function csv(array $headers, array $rows): string
    {
        $fp = fopen('php://temp', 'r+');
        // Excel 识别 BOM
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, array_values($headers), ',', '"', '\\');
        foreach ($rows as $row) {
            $line = [];
            foreach (array_keys($headers) as $key) {
                $v = $row[$key] ?? '';
                if (is_array($v)) {
                    $v = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } elseif ($v === null) {
                    $v = '';
                }
                // 防 CSV 注入：以 = + - @ 开头的文本前加单引号
                $s = (string)$v;
                if ($s !== '' && in_array($s[0], ['=', '+', '-', '@'], true)) {
                    $s = "'" . $s;
                }
                $line[] = $s;
            }
            fputcsv($fp, $line, ',', '"', '\\');
        }
        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }

    /** CSV 下载响应（文件名 ASCII 安全，避免网关乱码） */
    public static function csvResponse(string $csv, string $filename): \think\Response
    {
        $resp = \think\Response::create($csv, 'html', 200);
        $resp->header([
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ]);
        return $resp;
    }

    // ==================================================================
    // 审计（写 eb_msd_operation_log；字段白名单 + 强制脱敏）
    // ==================================================================

    /**
     * 写一行统一审计（本批 4 个写接口用）。
     * 与 V6WriteSupport::audit 的差异：本批 op_code 未登记在 AuditCodes（业务码新增），
     * 走本类自有 white-list，保证 before/after 一定有内容且结构上无法带出密钥/手机号。
     *
     * @param string $opCode 形如 market.supply.audit.approve / kefu.reply / notice.send
     * @param array  $c      上下文：['admin'=>array,'admin_id'=>int,'merchant_id'=>int,'ip'=>string,'ua'=>string,'request_id'=>string,'source'=>string]
     * @param array  $p      载荷：['target'=>['type','id','sn'],'before'=>[],'after'=>[],'remark'=>'','result'=>1,'err_msg'=>'']
     * @return bool 成功 true；失败 false（不抛异常，调用方决定是否 must）
     */
    public static function audit(string $opCode, array $c, array $p): bool
    {
        try {
            [$domain, $module, $action] = self::auditMeta($opCode);
            $before = self::auditSnap((array)($p['before'] ?? []));
            $after = self::auditSnap((array)($p['after'] ?? []));
            $diff = [];
            foreach ($after as $k => $v) {
                if (array_key_exists($k, $before) && $before[$k] !== $v) {
                    $diff[$k] = ['from' => $before[$k], 'to' => $v];
                }
            }
            $admin = (array)($c['admin'] ?? []);
            $adminId = (int)($c['admin_id'] ?? 0);
            $account = (string)($admin['account'] ?? '');
            $name = trim((string)($admin['real_name'] ?? '')) !== '' ? (string)$admin['real_name'] : $account;
            $target = (array)($p['target'] ?? []);

            $row = [
                'op_code' => self::cut($opCode, 64),
                'domain' => self::cut($domain, 32),
                'module' => self::cut($module, 32),
                'action' => self::cut($action, 32),
                'source' => self::cut((string)($c['source'] ?? 'platform'), 16),
                'operator_type' => 'platform_admin',
                'admin_id' => $adminId,
                'admin_account' => self::cut($account, 32),
                'operator_name' => self::cut($name, 64),
                'operator_role' => self::cut('', 128),
                'merchant_id' => (int)($c['merchant_id'] ?? 0),
                'target_type' => self::cut((string)($target['type'] ?? ''), 32),
                'target_id' => (int)($target['id'] ?? 0),
                'target_sn' => self::cut((string)($target['sn'] ?? ''), 64),
                'before_json' => $before ? self::json($before) : '',
                'after_json' => $after ? self::json($after) : '',
                'diff_json' => $diff ? self::json($diff) : '',
                'result' => (int)($p['result'] ?? 1) === 0 ? 0 : 1,
                'err_msg' => self::cut((string)($p['err_msg'] ?? ''), 200),
                'remark' => self::cut((string)($p['remark'] ?? ''), 255),
                'ip' => self::cut((string)($c['ip'] ?? ''), 64),
                'ua' => self::cut((string)($c['ua'] ?? ''), 255),
                'request_id' => self::cut((string)($c['request_id'] ?? ''), 64),
                'create_time' => date('Y-m-d H:i:s'),
            ];
            return (int)Db::name('msd_operation_log')->insert($row) > 0;
        } catch (\Throwable $e) {
            try {
                Log::error('[v6w4.audit] op=' . $opCode . ' fail: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return false;
        }
    }

    /** 审计上下文（IP/UA/request_id，一次请求取一次） */
    public static function auditCtx(array $admin, int $adminId, int $merchantId = 0): array
    {
        $ip = '';
        $ua = '';
        $rid = '';
        try {
            $request = app('request');
            $ip = (string)$request->ip();
            $ua = substr((string)$request->header('user-agent', ''), 0, 255);
            $r = trim((string)$request->header('x-request-id', ''));
            $rid = $r !== '' ? substr($r, 0, 64) : substr(md5(uniqid('', true)), 0, 16);
        } catch (\Throwable $e) {
        }
        return [
            'admin' => $admin,
            'admin_id' => $adminId,
            'merchant_id' => $merchantId,
            'ip' => $ip,
            'ua' => $ua,
            'request_id' => $rid,
            'source' => 'platform',
        ];
    }

    /** op_code → [domain, module, action]（本批 5 个写动作） */
    private static function auditMeta(string $opCode): array
    {
        $map = [
            'market.supply.audit.approve' => ['market', 'market_supply', 'audit.approve'],
            'market.supply.audit.reject' => ['market', 'market_supply', 'audit.reject'],
            'market.distributor.audit.approve' => ['market', 'distributor_apply', 'audit.approve'],
            'market.distributor.audit.reject' => ['market', 'distributor_apply', 'audit.reject'],
            'kefu.reply' => ['kefu', 'store_service', 'reply'],
            'notice.send' => ['system', 'meishida_notice', 'send'],
        ];
        if (isset($map[$opCode])) return $map[$opCode];
        // 兜底：op_code 拆三段
        $parts = explode('.', $opCode);
        return [$parts[0] ?? 'system', $parts[1] ?? 'misc', implode('.', array_slice($parts, 2)) ?: 'unknown'];
    }

    /** before/after 快照：键白名单 + 值标量归一（数组转 JSON 字符串；敏感键直接剔除） */
    private static function auditSnap(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            $key = (string)$k;
            if (!in_array($key, self::AUDIT_FIELD_ALLOW, true)) {
                continue;
            }
            if (is_array($v)) {
                $out[$key] = array_values(array_map(static function ($x) {
                    return is_scalar($x) ? $x : null;
                }, $v));
            } elseif (is_bool($v)) {
                $out[$key] = $v ? 1 : 0;
            } elseif (is_scalar($v) || $v === null) {
                $out[$key] = $v;
            }
        }
        return $out;
    }

    public static function json($v): string
    {
        $s = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $s === false ? '' : $s;
    }

    public static function cut(string $s, int $max): string
    {
        if ($max <= 0) return '';
        return mb_substr($s, 0, $max);
    }

    /** 请求体业务载荷（幂等指纹用：只取白名单键，排除 token） */
    public static function idemPayload($request, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $v = $request->param($k, null);
            if (is_string($v)) $v = trim($v);
            $out[$k] = $v;
        }
        return $out;
    }
}
