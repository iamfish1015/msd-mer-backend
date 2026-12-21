<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 用量与余额监控 · 余额检查 / 告警 / 消耗聚合（只读业务，不写业务表）
// +----------------------------------------------------------------------
// | 职责：
// |   1) 调阿里云 BSS OpenAPI `QueryAccountBalance`（HMAC-SHA1 签名，GET）
// |   2) 落 `eb_meishida_ai_balance_log`（查不到也必须落 ok=0 + error_msg，禁止静默）
// |   3) 阈值告警：<50 WARN / <20 CRITICAL / <5 CRITICAL+建议暂停（只记录，不自动停）
// |      渠道：站内通知 eb_meishida_notice（receiver_type=platform, uid=超管 admin_id）
// |            + 可选企业微信群机器人（配置 msd_ai_alert_webhook，空则只发站内）
// |      去重：同一档位 24 小时内只告警一次（Cache 滚动 24h + notice.dedupe_key 唯一键双保险）
// |   4) 今日/近 7 日消耗聚合（按 5 个场景），并**如实声明覆盖率**
// +----------------------------------------------------------------------
// | 纪律（与 project 红线一致）：
// |   · 不打印、不落盘 AccessKey / Secret / 签名；raw_json 只存 BSS 响应体（RequestId+Data）
// |   · 凭据只从环境变量或受控文件读（默认 /root/.msd_aliyun_ak，600）
// |   · 配置单价/预算沿用既有键（msd_ai_price_* / msd_ai_daily_budget_cny），不另造一套
// |   · 时区：PHP 进程时区（Asia/Shanghai）字面值写库，与已上线订单/报表口径一致，不用 NOW()
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

use think\facade\Cache;
use think\facade\Db;

class AiBalanceService
{
    /* ============================== 常量 ============================== */

    const TABLE = 'meishida_ai_balance_log';
    const NOTICE_TABLE = 'meishida_notice';
    const EVENT_KEY = 'ai_balance_alert';

    /** 阈值默认值（元；可用配置覆盖）。严格「小于」才降档，等于不降档 */
    const DEFAULT_WARN = 50.0;
    const DEFAULT_CRITICAL = 20.0;
    const DEFAULT_STOP = 5.0;

    /** 配置键（eb_system_config_value, mer_id=0；config_key ≤ 32 字符） */
    const KEY_WARN = 'msd_ai_balance_warn_cny';
    const KEY_CRITICAL = 'msd_ai_balance_critical_cny';
    const KEY_STOP = 'msd_ai_balance_stop_cny';
    const KEY_WEBHOOK = 'msd_ai_alert_webhook';
    const KEY_CHECK_ON = 'msd_ai_balance_check_on';
    /** 既有键（只读，不 seed 不覆盖） */
    const KEY_BUDGET = 'msd_ai_daily_budget_cny';
    const KEY_PRICE_IN = 'msd_ai_price_in_per_m';
    const KEY_PRICE_OUT = 'msd_ai_price_out_per_m';
    const DEFAULT_BUDGET = 100.0;
    const DEFAULT_PRICE_IN = 2.0;
    const DEFAULT_PRICE_OUT = 8.0;

    /** BSS OpenAPI */
    const BSS_ENDPOINT = 'https://business.aliyuncs.com/';
    const BSS_VERSION = '2017-12-14';

    /** 告警去重 */
    const ALERT_CACHE_PREFIX = 'msd_ai_balance_alert_';
    const ALERT_DEDUPE_SECONDS = 86400; // 24h

    /** 数据新鲜度：cron 每 2h，超过 3h 视为过期（前端可提示「数据可能过期」） */
    const FRESH_SECONDS = 10800;

    /** 凭据来源（按顺序）：环境变量 → 受控文件。文件格式 k=v 每行一条，权限 600 */
    const CRED_ENV_ID = 'ALIYUN_ACCESS_KEY_ID';
    const CRED_ENV_SECRET = 'ALIYUN_ACCESS_KEY_SECRET';
    const CRED_FILE = '/root/.msd_aliyun_ak';

    /** 场景键 → 中文名（前端与文档共用一套口径） */
    const SCENE_NAMES = [
        'audit' => '审核建议',
        'price' => '填价',
        'copy'  => '文案',
        'kefu'  => '客服',
        'other' => '其它',
    ];

    /** @var callable|null 注入时钟（演练用） */
    protected $clock;

    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock;
    }

    // ==================================================================
    // 配置
    // ==================================================================

    /** 安全读配置（缺省回默认；不抛异常，避免配置缺失让 cron 整体失败） */
    public function cfg(string $key): string
    {
        try {
            if (function_exists('systemConfigNoCache')) {
                $v = systemConfigNoCache($key);
                return is_scalar($v) ? trim((string)$v) : '';
            }
        } catch (\Throwable $e) {
        }
        try {
            $v = Db::name('system_config_value')->where('mer_id', 0)->where('config_key', $key)->value('value');
            return $v === null ? '' : trim((string)$v);
        } catch (\Throwable $e) {
            return '';
        }
    }

    public function floatCfg(string $key, float $default): float
    {
        $raw = $this->cfg($key);
        return is_numeric($raw) && (float)$raw >= 0 ? (float)$raw : $default;
    }

    /** @return array{warn:float,critical:float,stop:float} */
    public function thresholds(): array
    {
        $warn = $this->floatCfg(self::KEY_WARN, self::DEFAULT_WARN);
        $critical = $this->floatCfg(self::KEY_CRITICAL, self::DEFAULT_CRITICAL);
        $stop = $this->floatCfg(self::KEY_STOP, self::DEFAULT_STOP);
        // 次序自愈：warn > critical > stop > 0；不合法时回默认（配置写错不放大告警噪音）
        if (!($warn > $critical && $critical > $stop && $stop > 0)) {
            $warn = self::DEFAULT_WARN;
            $critical = self::DEFAULT_CRITICAL;
            $stop = self::DEFAULT_STOP;
        }
        return ['warn' => $warn, 'critical' => $critical, 'stop' => $stop];
    }

    public function enabled(): bool
    {
        return $this->cfg(self::KEY_CHECK_ON) !== '0';
    }

    public function priceIn(): float
    {
        return $this->floatCfg(self::KEY_PRICE_IN, self::DEFAULT_PRICE_IN);
    }

    public function priceOut(): float
    {
        return $this->floatCfg(self::KEY_PRICE_OUT, self::DEFAULT_PRICE_OUT);
    }

    public function dailyBudget(): float
    {
        return $this->floatCfg(self::KEY_BUDGET, self::DEFAULT_BUDGET);
    }

    public function now(): int
    {
        return $this->clock ? (int)call_user_func($this->clock) : time();
    }

    // ==================================================================
    // 档位
    // ==================================================================

    /**
     * 余额 → 档位。null（本次没拿到数）= unknown，由调用方决定按 error 处理。
     * 边界：amount < stop → critical_stop；< critical → critical；< warn → warn；否则 ok。
     */
    public function levelOf(?float $amount): string
    {
        if ($amount === null) return 'unknown';
        $t = $this->thresholds();
        if ($amount < $t['stop']) return 'critical_stop';
        if ($amount < $t['critical']) return 'critical';
        if ($amount < $t['warn']) return 'warn';
        return 'ok';
    }

    /** 对外统一档位（API 契约 level: ok|warn|critical|error；critical_stop 折叠进 critical） */
    public function apiLevel(string $detail): string
    {
        if ($detail === 'critical_stop' || $detail === 'critical') return 'critical';
        if ($detail === 'warn') return 'warn';
        if ($detail === 'error' || $detail === 'unknown') return 'error';
        return 'ok';
    }

    // ==================================================================
    // 1) 调 BSS QueryAccountBalance
    // ==================================================================

    /**
     * @param array|null $mock 演练注入：['available'=>49.04,'cash'=>49.04,'credit'=>0,'currency'=>'CNY']
     *                         或 ['fail'=>'timeout|http500|badauth|badjson|success_false']
     * @return array{ok:bool,http:int,available:?float,cash:?float,credit:?float,currency:string,error:string,error_code:string,raw:array,cost_ms:int,source:string}
     */
    public function fetchBalance(?array $mock = null): array
    {
        if ($mock !== null) {
            return $this->mockFetch($mock);
        }
        $t0 = microtime(true);
        $out = [
            'ok' => false, 'http' => 0, 'available' => null, 'cash' => null, 'credit' => null,
            'currency' => 'CNY', 'error' => '', 'error_code' => '', 'raw' => [], 'cost_ms' => 0, 'source' => 'bss',
        ];
        try {
            $cred = $this->credentials();
            $params = $this->signParams('QueryAccountBalance', $cred);
            $url = self::BSS_ENDPOINT . '?' . $this->canonicalQuery($params);
            $res = $this->httpGet($url, 10);
            $out['http'] = (int)$res['http'];
            $out['cost_ms'] = (int)round((microtime(true) - $t0) * 1000);

            if ($res['errno'] !== 0) {
                $out['error_code'] = 'curl_' . $res['errno'];
                $out['error'] = '网络请求失败：' . $this->scrub($res['error']);
                return $out;
            }
            $body = json_decode((string)$res['body'], true);
            if (!is_array($body)) {
                $out['error_code'] = 'bad_json';
                $out['error'] = 'BSS 返回非 JSON（HTTP ' . $res['http'] . '）';
                $out['raw'] = ['http' => (int)$res['http'], 'body_head' => $this->scrub(mb_substr((string)$res['body'], 0, 200))];
                return $out;
            }
            $reqId = (string)($body['RequestId'] ?? '');
            $code = (string)($body['Code'] ?? '');
            $success = array_key_exists('Success', $body) ? (bool)$body['Success'] : ($code === '200');
            if ($res['http'] !== 200 || !$success) {
                $out['error_code'] = $code !== '' ? $code : ('http_' . $res['http']);
                $out['error'] = 'BSS 查询失败：' . $this->scrub((string)($body['Message'] ?? 'unknown')) . '（Code=' . $code . '）';
                $out['raw'] = ['http' => (int)$res['http'], 'RequestId' => $reqId, 'Code' => $code, 'Message' => $this->scrub((string)($body['Message'] ?? ''))];
                return $out;
            }
            $d = $body['Data'] ?? null;
            if (!is_array($d) || !array_key_exists('AvailableAmount', $d)) {
                $out['error_code'] = 'missing_data';
                $out['error'] = 'BSS 响应缺 Data.AvailableAmount';
                $out['raw'] = ['http' => (int)$res['http'], 'RequestId' => $reqId, 'keys' => array_keys($d ?? [])];
                return $out;
            }
            $out['ok'] = true;
            $out['available'] = $this->toDecimal4($d['AvailableAmount'] ?? null);
            $out['cash'] = $this->toDecimal4($d['AvailableCashAmount'] ?? null);
            $out['credit'] = $this->toDecimal4($d['CreditAmount'] ?? null);
            $cur = trim((string)($d['Currency'] ?? ''));
            $out['currency'] = $cur !== '' ? $cur : 'CNY';
            $out['raw'] = ['RequestId' => $reqId, 'Data' => $this->scrubArray($d)];
            return $out;
        } catch (\Throwable $e) {
            $out['cost_ms'] = (int)round((microtime(true) - $t0) * 1000);
            $out['error_code'] = $out['error_code'] ?: 'exception';
            $out['error'] = '查询异常：' . $this->scrub($e->getMessage());
            return $out;
        }
    }

    /** 演练/测试注入（不联网） */
    protected function mockFetch(array $mock): array
    {
        $out = [
            'ok' => false, 'http' => 0, 'available' => null, 'cash' => null, 'credit' => null,
            'currency' => 'CNY', 'error' => '', 'error_code' => '', 'raw' => [], 'cost_ms' => 1, 'source' => 'mock',
        ];
        if (isset($mock['fail'])) {
            $map = [
                'timeout' => ['curl_28', '网络请求失败：Operation timed out after 10000 ms'],
                'http500' => ['http_500', 'BSS 查询失败：InternalError（Code=InternalError）'],
                'badauth' => ['InvalidAccessKeyId.NotFound', 'BSS 查询失败：Specified access key is not found.（Code=InvalidAccessKeyId.NotFound）'],
                'badjson' => ['bad_json', 'BSS 返回非 JSON（HTTP 200）'],
                'success_false' => ['200', 'BSS 查询失败：unknown（Code=200）'],
            ];
            $f = (string)$mock['fail'];
            [$code, $msg] = $map[$f] ?? ['mock_fail', '演练注入失败：' . $f];
            $out['error_code'] = $code;
            $out['error'] = $msg;
            $out['http'] = $f === 'timeout' ? 0 : 200;
            $out['raw'] = ['mock' => $f];
            return $out;
        }
        $out['ok'] = true;
        $out['http'] = 200;
        $out['available'] = $this->toDecimal4($mock['available'] ?? '49.04');
        $out['cash'] = $this->toDecimal4($mock['cash'] ?? $mock['available'] ?? '49.04');
        $out['credit'] = $this->toDecimal4($mock['credit'] ?? '0');
        $out['currency'] = (string)($mock['currency'] ?? 'CNY');
        $out['raw'] = [
            'RequestId' => 'MOCK-' . date('YmdHis', $this->now()),
            'Data' => [
                'AvailableAmount' => $out['available'],
                'AvailableCashAmount' => $out['cash'],
                'CreditAmount' => $out['credit'],
                'Currency' => $out['currency'],
            ],
        ];
        return $out;
    }

    /** 凭据（绝不打印/返回给外部；缺失时抛 Runtime） */
    public function credentials(): array
    {
        $id = (string)(getenv(self::CRED_ENV_ID) ?: '');
        $secret = (string)(getenv(self::CRED_ENV_SECRET) ?: '');
        if ($id !== '' && $secret !== '') {
            return ['id' => $id, 'secret' => $secret];
        }
        $file = self::CRED_FILE;
        if (!is_file($file)) {
            throw new \RuntimeException('凭据缺失：环境变量 ' . self::CRED_ENV_ID . ' 未设置，受控文件 ' . $file . ' 也不存在');
        }
        if (function_exists('posix_geteuid') && function_exists('fileperms')) {
            $perm = fileperms($file) & 0777;
            if ($perm !== 0600) {
                throw new \RuntimeException('凭据文件权限必须 600（当前 ' . decoct($perm) . '），拒绝读取');
            }
        }
        $txt = (string)@file_get_contents($file);
        $get = function (string $k) use ($txt): string {
            if (preg_match('/^\s*' . preg_quote($k, '/') . '\s*=\s*(.+)$/m', $txt, $m)) {
                return trim($m[1]);
            }
            return '';
        };
        $id = $get(self::CRED_ENV_ID) !== '' ? $get(self::CRED_ENV_ID) : $get('aliyun_access_key_id');
        $secret = $get(self::CRED_ENV_SECRET) !== '' ? $get(self::CRED_ENV_SECRET) : $get('aliyun_access_key_secret');
        if ($id === '' || $secret === '') {
            throw new \RuntimeException('凭据文件缺少 ' . self::CRED_ENV_ID . ' / ' . self::CRED_ENV_SECRET);
        }
        return ['id' => $id, 'secret' => $secret];
    }

    /**
     * 阿里云 RPC 签名（与 RPC 规范一致；等价于既有 node 脚本逻辑）
     * stringToSign = "GET&%2F&" . percentEncode(canonicalizedQueryString)
     * Signature   = base64(HMAC-SHA1(secret + "&", stringToSign))
     */
    protected function signParams(string $action, array $cred): array
    {
        $params = [
            'Format' => 'JSON',
            'Version' => self::BSS_VERSION,
            'AccessKeyId' => $cred['id'],
            'SignatureMethod' => 'HMAC-SHA1',
            'Timestamp' => gmdate('Y-m-d\TH:i:s\Z', $this->now()),
            'SignatureVersion' => '1.0',
            'SignatureNonce' => $this->uuid4(),
            'Action' => $action,
        ];
        ksort($params);
        $canonical = $this->canonicalQuery($params);
        $stringToSign = 'GET&%2F&' . $this->percentEncode($canonical);
        $signature = base64_encode(hash_hmac('sha1', $stringToSign, $cred['secret'] . '&', true));
        $params['Signature'] = $signature;
        ksort($params);
        return $params;
    }

    protected function canonicalQuery(array $params): string
    {
        ksort($params);
        $parts = [];
        foreach ($params as $k => $v) {
            $parts[] = $this->percentEncode((string)$k) . '=' . $this->percentEncode((string)$v);
        }
        return implode('&', $parts);
    }

    /** RFC3986 + 阿里云特例（+→%20, *→%2A, %7E→~） */
    protected function percentEncode(string $s): string
    {
        return str_replace(['+', '*', '%7E'], ['%20', '%2A', '~'], rawurlencode($s));
    }

    protected function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** @return array{errno:int,http:int,body:string,error:string} */
    protected function httpGet(string $url, int $timeoutSec): array
    {
        $out = ['errno' => 0, 'http' => 0, 'body' => '', 'error' => ''];
        if (!function_exists('curl_init')) {
            $out['errno'] = -1;
            $out['error'] = 'PHP 未启用 curl 扩展';
            return $out;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeoutSec,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'msd-ai-balance/1.0',
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $errno = (int)curl_errno($ch);
        $out['http'] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $out['error'] = (string)curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            $out['errno'] = $errno !== 0 ? $errno : -1;
            return $out;
        }
        $out['body'] = (string)$body;
        return $out;
    }

    /** 数值统一成 4 位小数字符串（DB decimal(12,4)）；非法值 → null */
    protected function toDecimal4($v): ?float
    {
        if ($v === null || $v === '') return null;
        if (!is_numeric($v)) return null;
        return round((float)$v, 4);
    }

    /** 脱敏：绝不外泄凭据/签名 */
    protected function scrub(string $s): string
    {
        $s = (string)preg_replace('/(AccessKeyId|AccessKeySecret|Signature|SecurityToken)\s*[=:]\s*[^\s&,"]+/i', '$1=***', $s);
        return mb_substr($s, 0, 240);
    }

    protected function scrubArray(array $a): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            if (in_array((string)$k, ['AccessKeyId', 'AccessKeySecret', 'Signature', 'SecurityToken'], true)) {
                $out[$k] = '***';
            } elseif (is_array($v)) {
                $out[$k] = $this->scrubArray($v);
            } elseif (is_string($v)) {
                $out[$k] = $this->scrub($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    // ==================================================================
    // 2) 落表
    // ==================================================================

    /** 写一条检查记录；返回插入 id（失败抛异常，由命令捕获并退出非 0） */
    public function record(array $fetch): int
    {
        $level = $fetch['ok'] ? $this->levelOf($fetch['available']) : 'error';
        $row = [
            'checked_at' => date('Y-m-d H:i:s', $this->now()),
            'available_amount' => $fetch['ok'] ? $fetch['available'] : null,
            'cash_amount' => $fetch['ok'] ? $fetch['cash'] : null,
            'credit_amount' => $fetch['ok'] ? $fetch['credit'] : null,
            'currency' => (string)($fetch['currency'] ?? 'CNY'),
            'source' => (string)($fetch['source'] ?? 'bss'),
            'ok' => $fetch['ok'] ? 1 : 0,
            'error_msg' => $fetch['ok'] ? '' : mb_substr((string)$fetch['error'], 0, 255),
            'level' => $level,
            'cost_ms' => max(0, (int)($fetch['cost_ms'] ?? 0)),
            'raw_json' => $this->jsonOrNull($fetch['raw'] ?? null),
        ];
        return (int)Db::name(self::TABLE)->insertGetId($row);
    }

    protected function jsonOrNull($v): ?string
    {
        if ($v === null || $v === []) return null;
        $s = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($s === false) return null;
        // json 列上限按 60KB 保守截断（BSS 响应远小于此）
        if (strlen($s) > 60000) {
            $s = json_encode(['truncated' => true, 'head' => mb_substr($s, 0, 2000)], JSON_UNESCAPED_UNICODE);
        }
        return $s;
    }

    public function latest(): ?array
    {
        try {
            $row = Db::name(self::TABLE)->order('id', 'desc')->find();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 最近 N 次检查（默认 20；前端下钻列表） */
    public function history(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        try {
            $rows = Db::name(self::TABLE)->order('id', 'desc')->limit($limit)->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id' => (int)$r['id'],
                'checked_at' => (string)$r['checked_at'],
                'available' => $r['available_amount'] === null ? null : (float)$r['available_amount'],
                'cash' => $r['cash_amount'] === null ? null : (float)$r['cash_amount'],
                'credit' => $r['credit_amount'] === null ? null : (float)$r['credit_amount'],
                'currency' => (string)($r['currency'] ?? 'CNY'),
                'source' => (string)($r['source'] ?? ''),
                'ok' => (int)$r['ok'] === 1,
                'error_msg' => (string)($r['error_msg'] ?? ''),
                'level' => (string)($r['level'] ?? ''),
                'level_api' => $this->apiLevel((string)($r['level'] ?? '')),
                'cost_ms' => (int)($r['cost_ms'] ?? 0),
            ];
        }
        return $out;
    }

    // ==================================================================
    // 3) 告警（站内 + 可选企微），同档位 24h 只发一次
    // ==================================================================

    /**
     * @param string $level 'warn'|'critical'|'critical_stop'|'error'
     * @return array{sent:bool,reason:string,notice_ids:int[],webhook:string}
     */
    public function alert(string $level, array $fetch, bool $force = false): array
    {
        $t = $this->thresholds();
        $avail = $fetch['available'];
        $availText = $avail === null ? '未知' : '¥' . number_format((float)$avail, 2, '.', '');
        $when = date('Y-m-d H:i', $this->now());

        if ($level === 'error') {
            $title = '【AI 余额检查失败】余额未知，请人工核对';
            $body = '阿里云余额查询失败：' . ($fetch['error'] ?? '未知原因')
                . '。检查时间 ' . $when . '。余额未知期间请人工登录阿里云费用中心确认，并检查 AccessKey 是否过期。';
            $priority = 2;
        } else {
            $map = [
                'warn' => ['WARN', '低于警戒线 ¥' . $this->fmt($t['warn'])],
                'critical' => ['CRITICAL', '低于危险线 ¥' . $this->fmt($t['critical'])],
                'critical_stop' => ['CRITICAL', '低于停机线 ¥' . $this->fmt($t['stop']) . '，建议暂停 AI 调用'],
            ];
            [$tag, $why] = $map[$level] ?? ['WARN', ''];
            $title = '【AI 余额' . $tag . '】可用额度 ' . $availText;
            $body = '阿里云账户可用额度 ' . $availText . '（现金 ¥' . $this->fmt($fetch['cash']) . ' / 信用 ¥' . $this->fmt($fetch['credit']) . '），'
                . $why . '。检查时间 ' . $when . '。';
            if ($level === 'critical_stop') {
                $body .= '建议：立即充值，或在后台把 msd_ai_gateway_enabled 置 0 暂停 AI 调用（本次仅告警，未自动停）。';
            } elseif ($level === 'critical') {
                $body .= '建议：尽快充值，并考虑下调日预算。';
            } else {
                $body .= '建议：安排充值；余额充足可忽略本条。';
            }
            $priority = $level === 'warn' ? 1 : 2;
        }
        $title = mb_substr($title, 0, 100);
        $body = mb_substr($body, 0, 490);

        // ---- 去重：同一档位 24h 一次（Cache 滚动 + DB 兜底 + dedupe_key 唯一键三保险）
        $levelKey = $level;
        $cacheKey = self::ALERT_CACHE_PREFIX . $levelKey;
        if (!$force && $this->alertedWithin24h($levelKey, $cacheKey)) {
            return ['sent' => false, 'reason' => 'dedupe_24h', 'notice_ids' => [], 'webhook' => 'skipped'];
        }

        $admins = $this->platformAdminIds();
        $noticeIds = [];
        $dup = false;
        $bizId = (string)($this->latest()['id'] ?? 0);
        foreach ($admins as $adminId) {
            try {
                $noticeIds[] = (int)Db::name(self::NOTICE_TABLE)->insertGetId([
                    'uid' => $adminId,
                    'mer_id' => 0,
                    'type' => 'system',
                    'title' => $title,
                    'content' => $body,
                    'link' => '/platform/sys/ai-balance',
                    'is_read' => 0,
                    'create_time' => date('Y-m-d H:i:s', $this->now()),
                    'event_key' => self::EVENT_KEY,
                    'receiver_type' => 'platform',
                    'category' => 'system',
                    'biz_type' => 'ai_balance',
                    'biz_id' => $bizId,
                    'dedupe_key' => 'ai_balance:' . $levelKey . ':' . date('Ymd', $this->now()) . ':' . $adminId,
                    'priority' => $priority,
                    'extra_json' => json_encode([
                        'level' => $level, 'available' => $avail, 'thresholds' => $t,
                        'checked_at' => date('Y-m-d H:i:s', $this->now()), 'source' => $fetch['source'] ?? 'bss',
                    ], JSON_UNESCAPED_UNICODE),
                ]);
            } catch (\Throwable $e) {
                // 唯一键冲突 = 同档位同一天已发过 → 视为去重成功，不是错误
                if ($this->isDuplicateError($e)) {
                    $dup = true;
                    continue;
                }
                return ['sent' => false, 'reason' => 'notice_insert_failed:' . mb_substr($e->getMessage(), 0, 80), 'notice_ids' => $noticeIds, 'webhook' => 'skipped'];
            }
        }

        if (!$noticeIds && $dup && !$force) {
            $this->markAlerted($cacheKey);
            return ['sent' => false, 'reason' => 'dedupe_24h', 'notice_ids' => [], 'webhook' => 'skipped'];
        }
        $this->markAlerted($cacheKey);

        // ---- 企微群机器人（可选；配置空 → 只发站内）
        $webhook = 'not_configured';
        $hook = $this->cfg(self::KEY_WEBHOOK);
        if ($hook !== '') {
            $webhook = $this->postWebhook($hook, $title, $body) ? 'sent' : 'failed';
        }

        return ['sent' => !empty($noticeIds), 'reason' => $noticeIds ? 'sent' : 'no_admin', 'notice_ids' => $noticeIds, 'webhook' => $webhook];
    }

    /** 24h 内是否已告警（Cache 优先；Cache 不可用则查 notice 表兜底） */
    protected function alertedWithin24h(string $levelKey, string $cacheKey): bool
    {
        try {
            if (Cache::get($cacheKey)) return true;
        } catch (\Throwable $e) {
        }
        try {
            $since = date('Y-m-d H:i:s', $this->now() - self::ALERT_DEDUPE_SECONDS);
            $n = (int)Db::name(self::NOTICE_TABLE)
                ->where('event_key', self::EVENT_KEY)
                ->where('receiver_type', 'platform')
                ->where('dedupe_key', 'like', 'ai_balance:' . $levelKey . ':%')
                ->where('create_time', '>=', $since)
                ->count();
            if ($n > 0) {
                $this->markAlerted($cacheKey);
                return true;
            }
        } catch (\Throwable $e) {
        }
        return false;
    }

    protected function markAlerted(string $cacheKey): void
    {
        try {
            Cache::set($cacheKey, 1, self::ALERT_DEDUPE_SECONDS);
        } catch (\Throwable $e) {
        }
    }

    protected function isDuplicateError(\Throwable $e): bool
    {
        $m = $e->getMessage();
        return stripos($m, 'Duplicate entry') !== false || stripos($m, '1062') !== false || stripos($m, 'Integrity constraint') !== false;
    }

    /** 超管 admin_id 列表（level=0 且启用未删；兜底 [1]） */
    public function platformAdminIds(): array
    {
        try {
            $ids = Db::name('system_admin')
                ->where('level', 0)->where('status', 1)->where('is_del', 0)
                ->order('admin_id', 'asc')->limit(5)->column('admin_id');
            $ids = array_values(array_filter(array_map('intval', (array)$ids), static function ($v) {
                return $v > 0;
            }));
            if ($ids) return $ids;
        } catch (\Throwable $e) {
        }
        return [1];
    }

    /** 企业微信群机器人 markdown（失败不抛，返回 false 由调用方记录） */
    protected function postWebhook(string $url, string $title, string $body): bool
    {
        if (!preg_match('#^https://#i', $url) || !function_exists('curl_init')) return false;
        $payload = json_encode([
            'msgtype' => 'markdown',
            'markdown' => ['content' => "**" . $title . "**\n" . $body],
        ], JSON_UNESCAPED_UNICODE);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $http !== 200) return false;
        $j = json_decode((string)$resp, true);
        return is_array($j) && (int)($j['errcode'] ?? -1) === 0;
    }

    // ==================================================================
    // 4) 主流程：检查 → 落表 → 告警 → 摘要
    // ==================================================================

    /**
     * @param array $opts dry_run:bool, mock:?array, force_alert:bool, no_alert:bool
     * @return array 摘要（命令输出 / 演练断言用）
     */
    public function check(array $opts = []): array
    {
        $t0 = microtime(true);
        $mock = $opts['mock'] ?? null;
        $fetch = $this->fetchBalance($mock);
        $level = $fetch['ok'] ? $this->levelOf($fetch['available']) : 'error';

        $rowId = null;
        $writeError = '';
        if (empty($opts['dry_run'])) {
            try {
                $rowId = $this->record($fetch);
            } catch (\Throwable $e) {
                $writeError = 'DB 写入失败：' . mb_substr($e->getMessage(), 0, 160);
            }
        }

        $alert = ['sent' => false, 'reason' => 'skipped', 'notice_ids' => [], 'webhook' => 'skipped'];
        $needAlert = in_array($level, ['warn', 'critical', 'critical_stop', 'error'], true);
        if (!empty($opts['no_alert']) || empty($needAlert)) {
            $alert['reason'] = empty($needAlert) ? 'level_ok' : 'alert_disabled_by_flag';
        } elseif ($writeError !== '') {
            // 落表失败仍然告警（否则真出事时静默）
            $alert = $this->alert($level, $fetch, !empty($opts['force_alert']));
        } else {
            $alert = $this->alert($level, $fetch, !empty($opts['force_alert']));
        }

        $t = $this->thresholds();
        return [
            'ok' => $fetch['ok'],
            'available' => $fetch['available'],
            'cash' => $fetch['cash'],
            'credit' => $fetch['credit'],
            'currency' => $fetch['currency'],
            'source' => $fetch['source'],
            'error' => $fetch['error'],
            'error_code' => $fetch['error_code'],
            'level' => $level,
            'level_api' => $this->apiLevel($level),
            'thresholds' => $t,
            'row_id' => $rowId,
            'write_error' => $writeError,
            'alert' => $alert,
            'checked_at' => date('Y-m-d H:i:s', $this->now()),
            'elapsed_ms' => (int)round((microtime(true) - $t0) * 1000) + (int)($fetch['cost_ms'] ?? 0),
            'dry_run' => !empty($opts['dry_run']),
        ];
    }

    // ==================================================================
    // 5) 对外摘要（GET /v6/api/ai/balance）
    // ==================================================================

    public function summary(): array
    {
        $t = $this->thresholds();
        $latest = $this->latest();
        $degraded = [];

        $available = null;
        $levelDetail = 'unknown';
        $checkedAt = null;
        $lastOk = false;
        $errorMsg = '';
        $source = '';
        if ($latest === null) {
            $degraded[] = 'ai_balance.no_check_yet';
            $levelDetail = 'error';
        } else {
            $checkedAt = (string)$latest['checked_at'];
            $lastOk = (int)$latest['ok'] === 1;
            $errorMsg = (string)($latest['error_msg'] ?? '');
            $source = (string)($latest['source'] ?? '');
            if ($lastOk) {
                $available = $latest['available_amount'] === null ? null : (float)$latest['available_amount'];
                $levelDetail = $this->levelOf($available);
            } else {
                $levelDetail = 'error';
            }
        }

        $fresh = false;
        if ($checkedAt) {
            $ts = strtotime($checkedAt);
            $fresh = $ts !== false && ($this->now() - $ts) <= self::FRESH_SECONDS;
            if (!$fresh) $degraded[] = 'ai_balance.stale';
        }

        $used = $this->usageTotalToday($degraded);
        $levelApi = $this->apiLevel($levelDetail);

        return [
            'available' => $available,
            'currency' => (string)($latest['currency'] ?? 'CNY'),
            'checked_at' => $checkedAt,
            'level' => $levelApi,
            'level_detail' => $levelDetail,
            'action' => $levelDetail === 'critical_stop' ? 'suspend_ai_suggested' : null,
            'thresholds' => [
                'warn' => $t['warn'],
                'critical' => $t['critical'],
                'stop' => $t['stop'],
            ],
            'daily_used_cny' => $used['cost_cny'],
            'daily_budget_cny' => $this->dailyBudget(),
            'last_check_ok' => $lastOk,
            'error_msg' => $errorMsg,
            'fresh' => $fresh,
            'fresh_window_seconds' => self::FRESH_SECONDS,
            'source' => $source,
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    protected function usageTotalToday(array &$degraded): array
    {
        try {
            $u = $this->usage('today');
            if (!empty($u['degraded'])) {
                $degraded = array_merge($degraded, $u['degraded']);
            }
            return ['cost_cny' => $u['total']['cost_cny']];
        } catch (\Throwable $e) {
            $degraded[] = 'ai_balance.daily_used';
            return ['cost_cny' => 0.0];
        }
    }

    // ==================================================================
    // 6) 消耗聚合（GET /v6/api/ai/usage?range=today|7d）
    // ==================================================================

    /**
     * 覆盖率声明（写进接口，前端与文档共用，避免「全覆盖」错觉）：
     *   能统计 = 6 张 AI 审计日志表中真实落库的行；
     *   不能统计 = 未落日志的旧调用（如有）、图片生成（wan2.2 按张计费，无 token）、
     *             以及阿里云侧直连调用（不经网关）。
     */
    public function usage(string $range = 'today'): array
    {
        $range = $range === '7d' ? '7d' : 'today';
        [$start, $end] = $this->rangeWindow($range);
        $degraded = [];
        $scenes = [];
        foreach (array_keys(self::SCENE_NAMES) as $k) {
            $scenes[$k] = ['key' => $k, 'name' => self::SCENE_NAMES[$k], 'calls' => 0, 'ok_calls' => 0,
                'tokens_in' => 0, 'tokens_out' => 0, 'cost_cny' => 0.0, 'bases' => []];
        }
        $coverage = [];
        $total = ['calls' => 0, 'ok_calls' => 0, 'tokens_in' => 0, 'tokens_out' => 0, 'cost_cny' => 0.0];

        foreach ($this->usageSources() as $src) {
            $table = $src['table'];
            $cov = ['table' => $table, 'label' => $src['label'], 'cost_basis' => $src['basis'], 'ok' => true, 'rows' => 0, 'error' => ''];
            try {
                $rows = $src['query']($start, $end);
                foreach ($rows as $r) {
                    $key = $this->sceneKey((string)($r['k1'] ?? ''), (string)($r['k2'] ?? ''), $table);
                    $calls = (int)($r['calls'] ?? 0);
                    $okCalls = (int)($r['ok_calls'] ?? 0);
                    $tin = (int)($r['tokens_in'] ?? 0);
                    $tout = (int)($r['tokens_out'] ?? 0);
                    $cost = isset($r['cost']) && $r['cost'] !== null ? (float)$r['cost'] : $src['estimate']($tin, $tout, $r);
                    $scenes[$key]['calls'] += $calls;
                    $scenes[$key]['ok_calls'] += $okCalls;
                    $scenes[$key]['tokens_in'] += $tin;
                    $scenes[$key]['tokens_out'] += $tout;
                    $scenes[$key]['cost_cny'] += $cost;
                    if (!in_array($src['basis'], $scenes[$key]['bases'], true)) {
                        $scenes[$key]['bases'][] = $src['basis'];
                    }
                    $cov['rows'] += $calls;
                    $total['calls'] += $calls;
                    $total['ok_calls'] += $okCalls;
                    $total['tokens_in'] += $tin;
                    $total['tokens_out'] += $tout;
                    $total['cost_cny'] += $cost;
                }
            } catch (\Throwable $e) {
                $cov['ok'] = false;
                $cov['error'] = mb_substr($e->getMessage(), 0, 120);
                $degraded[] = 'ai_usage.' . $table;
            }
            $coverage[] = $cov;
        }

        $list = [];
        foreach ($scenes as $k => $s) {
            $list[] = [
                'key' => $k,
                'name' => $s['name'],
                'calls' => $s['calls'],
                'ok_calls' => $s['ok_calls'],
                'tokens_in' => $s['tokens_in'],
                'tokens_out' => $s['tokens_out'],
                'cost_cny' => round($s['cost_cny'], 6),
                'cost_basis' => $s['bases'] ? (count($s['bases']) > 1 ? 'mixed' : $s['bases'][0]) : 'none',
            ];
        }
        usort($list, static function ($a, $b) {
            return $b['calls'] <=> $a['calls'];
        });

        return [
            'range' => $range,
            'start' => $start,
            'end' => $end,
            'total' => [
                'calls' => $total['calls'],
                'ok_calls' => $total['ok_calls'],
                'tokens_in' => $total['tokens_in'],
                'tokens_out' => $total['tokens_out'],
                'cost_cny' => round($total['cost_cny'], 6),
            ],
            'scenes' => $list,
            'price' => ['in_per_m' => $this->priceIn(), 'out_per_m' => $this->priceOut()],
            'coverage' => [
                'sources' => $coverage,
                'note' => '当前覆盖率：只统计 6 张 AI 审计日志表里真实落库的调用。'
                    . '不含：① 未落审计日志的旧调用；② 生图（wan2.2-t2i-flash 按张计费、无 token，无法用 token 折算）；'
                    . '③ 直接打 DashScope 未经网关的调用。cost_cny 为「按配置单价折算」的预算口径，不等同阿里云账单实价。',
                'billed_cost' => (bool)array_filter($coverage, static function ($c) {
                    return $c['cost_basis'] === 'billed' && $c['rows'] > 0;
                }),
            ],
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    /** 时间窗（字面值，Asia/Shanghai；与已上线报表同口径） */
    public function rangeWindow(string $range): array
    {
        $today = date('Y-m-d', $this->now());
        if ($range === '7d') {
            $start = date('Y-m-d', strtotime('-6 day', strtotime($today))) . ' 00:00:00';
        } else {
            $start = $today . ' 00:00:00';
        }
        return [$start, $today . ' 23:59:59'];
    }

    /**
     * 6 张日志表 → 统一行（k1/k2/calls/ok_calls/tokens/cost）
     * basis: billed=表内已有成本列；estimated=按配置单价由 token 折算；estimated_upper=只有总 token（按输出价上限折算）
     */
    protected function usageSources(): array
    {
        $pin = $this->priceIn();
        $pout = $this->priceOut();
        return [
            [
                'table' => 'meishida_ai_task_log', 'label' => 'AI 网关统一审计（W6）', 'basis' => 'billed',
                'query' => function ($s, $e) {
                    return Db::name('meishida_ai_task_log')
                        ->where('create_time', '>=', $s)->where('create_time', '<=', $e)
                        ->field('task AS k1, scene AS k2, COUNT(*) AS calls, SUM(CASE WHEN status=\'ok\' THEN 1 ELSE 0 END) AS ok_calls, SUM(tokens_in) AS tokens_in, SUM(tokens_out) AS tokens_out, SUM(cost_cny) AS cost')
                        ->group('task, scene')->select()->toArray();
                },
                'estimate' => function ($tin, $tout, $r) {
                    return 0.0;
                },
            ],
            [
                'table' => 'meishida_ai_assist_log', 'label' => 'AI 审核助手（P0）', 'basis' => 'estimated',
                'query' => function ($s, $e) {
                    return Db::name('meishida_ai_assist_log')
                        ->where('create_time', '>=', $s)->where('create_time', '<=', $e)
                        ->field('scene AS k1, verdict AS k2, COUNT(*) AS calls, SUM(CASE WHEN degraded=0 THEN 1 ELSE 0 END) AS ok_calls, SUM(tokens_in) AS tokens_in, SUM(tokens_out) AS tokens_out')
                        ->group('scene, verdict')->select()->toArray();
                },
                'estimate' => function ($tin, $tout, $r) use ($pin, $pout) {
                    return ($tin / 1000000.0) * $pin + ($tout / 1000000.0) * $pout;
                },
            ],
            [
                'table' => 'meishida_ai_join_log', 'label' => '入驻 AI 陪跑（P0）', 'basis' => 'estimated',
                'query' => function ($s, $e) {
                    return Db::name('meishida_ai_join_log')
                        ->where('create_time', '>=', $s)->where('create_time', '<=', $e)
                        ->field('task AS k1, status AS k2, COUNT(*) AS calls, SUM(CASE WHEN status=\'success\' THEN 1 ELSE 0 END) AS ok_calls, SUM(tokens_in) AS tokens_in, SUM(tokens_out) AS tokens_out')
                        ->group('task, status')->select()->toArray();
                },
                'estimate' => function ($tin, $tout, $r) use ($pin, $pout) {
                    return ($tin / 1000000.0) * $pin + ($tout / 1000000.0) * $pout;
                },
            ],
            [
                'table' => 'meishida_ai_prod_log', 'label' => '发布商品 AI（W3）', 'basis' => 'billed',
                'query' => function ($s, $e) {
                    return Db::name('meishida_ai_prod_log')
                        ->where('create_time', '>=', $s)->where('create_time', '<=', $e)
                        ->field('task AS k1, source AS k2, COUNT(*) AS calls, SUM(CASE WHEN degraded=0 THEN 1 ELSE 0 END) AS ok_calls, SUM(tokens_in) AS tokens_in, SUM(tokens_out) AS tokens_out, SUM(cost_est) AS cost')
                        ->group('task, source')->select()->toArray();
                },
                'estimate' => function ($tin, $tout, $r) use ($pin, $pout) {
                    return ($tin / 1000000.0) * $pin + ($tout / 1000000.0) * $pout;
                },
            ],
            [
                'table' => 'meishida_ai_product_log', 'label' => '商品驳回修正（P1）', 'basis' => 'estimated',
                'query' => function ($s, $e) {
                    return Db::name('meishida_ai_product_log')
                        ->where('create_time', '>=', $s)->where('create_time', '<=', $e)
                        ->field('task AS k1, status AS k2, COUNT(*) AS calls, SUM(CASE WHEN status=\'ok\' THEN 1 ELSE 0 END) AS ok_calls, SUM(tokens_in) AS tokens_in, SUM(tokens_out) AS tokens_out')
                        ->group('task, status')->select()->toArray();
                },
                'estimate' => function ($tin, $tout, $r) use ($pin, $pout) {
                    return ($tin / 1000000.0) * $pin + ($tout / 1000000.0) * $pout;
                },
            ],
            [
                'table' => 'meishida_ai_product_pack_log', 'label' => '商品一键包装（P0）', 'basis' => 'billed',
                'query' => function ($s, $e) {
                    return Db::name('meishida_ai_product_pack_log')
                        ->where('create_time', '>=', $s)->where('create_time', '<=', $e)
                        ->field('task AS k1, status AS k2, COUNT(*) AS calls, SUM(CASE WHEN status=\'ok\' THEN 1 ELSE 0 END) AS ok_calls, SUM(tokens) AS tokens_in, 0 AS tokens_out, SUM(cost_cny) AS cost')
                        ->group('task, status')->select()->toArray();
                },
                'estimate' => function ($tin, $tout, $r) use ($pin, $pout) {
                    return ($tin / 1000000.0) * $pin + ($tout / 1000000.0) * $pout;
                },
            ],
        ];
    }

    /** 任务/场景串 → 5 个业务场景键（顺序敏感：先具体后笼统） */
    public function sceneKey(string $k1, string $k2, string $table = ''): string
    {
        $t = strtolower(trim($k1 . ' ' . $k2));
        $rules = [
            'audit' => ['join.review', 'join.fix', 'join.guide', 'join.material_check', 'join_apply', 'product_audit', 'review', 'audit'],
            'price' => ['admin.form', 'price', 'pricing'],
            'copy' => ['product.copy', 'product.fix', 'copy', 'cate', 'spec', 'comp', 'extract', 'plan', 'generate'],
            'kefu' => ['guide.explain', 'cs.', 'cs_', 'kefu', 'admin.notify', 'cs_reply'],
        ];
        foreach ($rules as $key => $needles) {
            foreach ($needles as $n) {
                if ($n !== '' && strpos($t, $n) !== false) return $key;
            }
        }
        if ($t === '' || trim($t) === '') {
            // 空 key：按表兜底（assist_log.scene 一般有值；真空则归其它）
            return 'other';
        }
        return 'other';
    }

    // ==================================================================
    // 小工具
    // ==================================================================

    protected function fmt($v): string
    {
        return $v === null || $v === '' ? '—' : number_format((float)$v, 2, '.', '');
    }
}
