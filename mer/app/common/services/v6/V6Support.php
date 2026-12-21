<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · BFF 公共支撑（V6 真实数据对接 · 2026-12-18）
// +----------------------------------------------------------------------
// | 统一：响应信封 / 分页 / 时区 / 脱敏 / 金额 / degraded 声明
// | 纪律：
// |   1) 缺数据一律 null + degraded[]，禁止 0 兜底（0 只能是真实统计值）
// |   2) 时区固定 Asia/Shanghai（DB 会话是 UTC，必须显式 +08:00，PB 之前踩过差 28800 秒）
// |   3) 手机号脱敏复用 LogisticsSupport::maskPhone（已上线口径，不另写一套）
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\logistics\LogisticsSupport;

class V6Support
{
    public const TZ = 'Asia/Shanghai';

    /** 分页默认/上限（契约：默认 20，最大 100） */
    public const PAGE_DEFAULT = 20;
    public const PAGE_MAX = 100;

    // ==================================================================
    // 响应信封
    // ==================================================================

    /** 成功：{status:200, code:'OK', message, data, server_time, timezone, degraded[]} */
    public static function ok($data = null, array $degraded = [], array $extra = []): \think\response\Json
    {
        $body = [
            'status' => 200,
            'code' => 'OK',
            'message' => 'success',
            'data' => $data,
            'server_time' => self::nowString(),
            'timezone' => self::TZ,
            'degraded' => array_values(array_unique($degraded)),
        ];
        foreach ($extra as $k => $v) {
            $body[$k] = $v;
        }
        return json($body, 200);
    }

    /**
     * 失败：{status:<http>, code, message, data, server_time, timezone}
     * HTTP 码与 status 同值（前端以 HTTP 码分支；body 里带 status 兼容旧拦截器）
     */
    public static function err(int $http, string $code, string $message, $data = null): \think\response\Json
    {
        $body = [
            'status' => $http,
            'code' => $code,
            'message' => $message,
            'data' => is_null($data) ? new \stdClass() : $data,
            'server_time' => self::nowString(),
            'timezone' => self::TZ,
        ];
        return json($body, $http);
    }

    /** 401 未登录/登录过期 */
    public static function unauthorized(string $message = '未登录或登录已过期'): \think\response\Json
    {
        return self::err(401, 'UNAUTHORIZED', $message);
    }

    /** 403 无权限（必带 missing 码） */
    public static function permDenied(string $missing, string $message = '无权限访问'): \think\response\Json
    {
        return self::err(403, 'PERM_DENIED', $message, ['missing' => $missing]);
    }

    // ==================================================================
    // 分页
    // ==================================================================

    /** @return array{0:int,1:int} [page, pageSize] */
    public static function pageParams($request): array
    {
        $page = (int)$request->param('page', 1);
        $pageSize = (int)$request->param('pageSize', self::PAGE_DEFAULT);
        if ($page < 1) $page = 1;
        if ($pageSize < 1) $pageSize = self::PAGE_DEFAULT;
        if ($pageSize > self::PAGE_MAX) $pageSize = self::PAGE_MAX;
        return [$page, $pageSize];
    }

    /** 统一列表信封：{list,total,page,pageSize} */
    public static function pageEnvelope(array $list, int $total, int $page, int $pageSize, array $extra = []): array
    {
        return array_merge([
            'list' => array_values($list),
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ], $extra);
    }

    /** 排序白名单校验：未命中回默认，绝不拼接未校验字段 */
    public static function sortField($request, array $whitelist, string $default, string $defaultDir = 'desc'): array
    {
        $field = (string)$request->param('sort', $default);
        $dir = strtolower((string)$request->param('order', $defaultDir)) === 'asc' ? 'asc' : 'desc';
        if (!in_array($field, $whitelist, true)) {
            $field = $default;
        }
        return [$field, $dir];
    }

    // ==================================================================
    // 时间（Asia/Shanghai）
    // ==================================================================

    public static function nowString(): string
    {
        return date('Y-m-d H:i:s');
    }

    public static function today(): string
    {
        return date('Y-m-d');
    }

    /** 今日窗口 [00:00:00, 23:59:59]（北京时区） */
    public static function todayRange(): array
    {
        $d = self::today();
        return [$d . ' 00:00:00', $d . ' 23:59:59'];
    }

    /** 近 N 日窗口（含今天）[start 00:00:00, 今天 23:59:59] */
    public static function lastDaysRange(int $days): array
    {
        $days = max(1, $days);
        $start = date('Y-m-d', strtotime('-' . ($days - 1) . ' day')) . ' 00:00:00';
        return [$start, self::today() . ' 23:59:59'];
    }

    /** 近 N 日的日期键数组（升序，含今天） */
    public static function lastDays(int $days): array
    {
        $out = [];
        for ($i = max(1, $days) - 1; $i >= 0; $i--) {
            $out[] = date('Y-m-d', strtotime('-' . $i . ' day'));
        }
        return $out;
    }

    // ==================================================================
    // 值处理
    // ==================================================================

    /** 金额：两位小数字符串；null 保留 null（不兜底 0） */
    public static function moneyOrNull($v): ?string
    {
        if ($v === null || $v === '') return null;
        return number_format((float)$v, 2, '.', '');
    }

    public static function floatOrNull($v): ?float
    {
        return LogisticsSupport::floatOrNull($v);
    }

    /** 手机号脱敏（复用线上口径） */
    public static function maskPhone($phone): string
    {
        try {
            return LogisticsSupport::maskPhone((string)$phone);
        } catch (\Throwable $e) {
            $p = (string)$phone;
            return strlen($p) >= 7 ? substr($p, 0, 3) . '****' . substr($p, -4) : '';
        }
    }

    /** 姓名脱敏：只留首字 */
    public static function maskName($name): string
    {
        $n = trim((string)$name);
        if ($n === '') return '';
        return mb_substr($n, 0, 1) . str_repeat('*', max(0, mb_strlen($n) - 1));
    }

    /** 字符串数组化：拆逗号/JSON；失败返回 [] */
    public static function toArray($raw): array
    {
        if (is_array($raw)) return array_values($raw);
        $s = trim((string)$raw);
        if ($s === '') return [];
        if ($s[0] === '[') {
            $d = json_decode($s, true);
            if (is_array($d)) return array_values($d);
        }
        return array_values(array_filter(array_map('trim', explode(',', $s)), static function ($x) {
            return $x !== '';
        }));
    }

    /** 图片字段拆数组：支持 JSON 数组 / 逗号串 / 单 URL；空返回 [] */
    public static function images($raw): array
    {
        $arr = self::toArray($raw);
        $out = [];
        foreach ($arr as $one) {
            $one = trim((string)$one);
            if ($one === '') continue;
            $out[] = $one;
        }
        return array_values(array_unique($out));
    }

    /** 数值阈值参数（带默认与上下限，防越界） */
    public static function intParam($request, string $name, int $default, int $min = 0, int $max = 1000000): int
    {
        $v = (int)$request->param($name, $default);
        if ($v < $min) $v = $min;
        if ($v > $max) $v = $max;
        return $v;
    }
}
