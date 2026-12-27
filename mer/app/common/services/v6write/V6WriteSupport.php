<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 写操作公共支撑（W1）
// +----------------------------------------------------------------------
// | 六个写接口共用：
// |   1) 幂等：eb_meishida_v6_write_log + 幂等键（客户端传键优先，否则服务端指纹）；
// |      同键重放 → 原样返回首次响应，不再执行任何写入；
// |      同键不同参 → 409 IDEMPOTENCY_MISMATCH；处理中 → 409 REQUEST_IN_PROGRESS。
// |   2) 统一审计：写 eb_msd_operation_log（V5.9 已上线统一审计表），
// |      must=true 时审计写失败 → 抛异常回滚业务事务（「必须写审计」口径）；
// |      失败审计 best-effort（不影响响应，但必然尝试落一行 result=0）。
// |   3) 统一信封：复用 V6Support::ok()/err() 的 body，保证重放响应与首次完全一致。
// | 铁律：本类不打印任何凭据/手机号/令牌；mer_id 只由调用方从 token 上下文传入。
// +----------------------------------------------------------------------

namespace app\common\services\v6write;

use app\common\repositories\meishida\AuditLogRepository;
use app\common\services\meishida\AuditCodes;
use app\common\services\meishida\AuditService;
use app\common\services\meishida\AuditSanitizer;
use app\common\services\v6\V6Support;
use think\facade\Db;
use think\facade\Log;

class V6WriteSupport
{
    /** 幂等账本表（Db::name 会补 eb_ 前缀） */
    const TABLE = 'meishida_v6_write_log';

    const ST_AUDIT = 'product.audit.decide';
    const ST_AUDIT_BATCH = 'product.audit.batch';
    const ST_SHELF = 'product.shelf';
    const ST_PRODUCT_SAVE = 'product.merchant.save';
    const ST_ORDER_SHIP = 'order.ship';
    const ST_FULFILL_ASSIGN = 'fulfill.dispatch.assign';

    /** 处理中超过该秒数视为僵尸请求，可被重放请求接管 */
    const STALE_SECONDS = 120;

    // ==================================================================
    // 信封
    // ==================================================================

    /** 成功信封（与 V6Support::ok 同构；供落库/重放） */
    public static function okBody($data, array $degraded = [], array $extra = []): array
    {
        return (array)V6Support::ok($data, $degraded, $extra)->getData();
    }

    /** 失败信封（与 V6Support::err 同构） */
    public static function errBody(int $http, string $code, string $message, $data = null): array
    {
        return (array)V6Support::err($http, $code, $message, $data)->getData();
    }

    // ==================================================================
    // 幂等执行器
    // ==================================================================

    /**
     * 幂等执行一次写操作。
     *
     * @param string   $action   动作码（审计/幂等账本用）
     * @param string   $scope    platform|merchant
     * @param array    $params   本次请求的业务参数（参与指纹，不含 token）
     * @param array    $meta     ['operator_type','operator_id','mer_id','request_id']
     * @param callable $fn       真正执行业务的闭包；必须自己开事务；返回
     *                           ['data'=>mixed,'degraded'=>array,'extra'=>array]
     * @return array{http:int,body:array,replayed:bool}
     */
    public static function run(string $action, string $scope, array $params, array $meta, callable $fn): array
    {
        $hash = md5(self::canonical($params));
        $key = self::idemKey($action, $scope, $hash, $meta);
        try {
            $claim = self::claim($key, [
                'scope' => $scope,
                'action' => $action,
                'request_hash' => $hash,
                'operator_type' => (string)($meta['operator_type'] ?? ''),
                'operator_id' => (int)($meta['operator_id'] ?? 0),
                'mer_id' => (int)($meta['mer_id'] ?? 0),
            ]);
        } catch (V6WriteException $e) {
            return [
                'http' => $e->getHttp(),
                'body' => self::errBody($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData()),
                'replayed' => false,
            ];
        }

        if ($claim['mode'] === 'replay') {
            return ['http' => (int)$claim['http'], 'body' => (array)$claim['body'], 'replayed' => true];
        }
        if ($claim['mode'] === 'in_progress') {
            return [
                'http' => 409,
                'body' => self::errBody(409, 'REQUEST_IN_PROGRESS', '相同请求正在处理中，请稍后刷新查看结果', [
                    'idempotency_key' => $key,
                ]),
                'replayed' => true,
            ];
        }

        $id = (int)$claim['id'];
        $http = 200;
        $body = [];
        $errMsg = '';
        try {
            $res = $fn();
            $data = is_array($res) && array_key_exists('data', $res) ? $res['data'] : $res;
            $degraded = is_array($res) && isset($res['degraded']) ? (array)$res['degraded'] : [];
            $extra = is_array($res) && isset($res['extra']) ? (array)$res['extra'] : [];
            $body = self::okBody($data, $degraded, $extra);
        } catch (V6WriteException $e) {
            $http = $e->getHttp();
            $body = self::errBody($http, $e->getErrorCode(), $e->getMessage(), $e->getData());
            $errMsg = $e->getMessage();
        } catch (\Throwable $e) {
            // 业务未预期异常：不把堆栈/路径/凭据回给前端，也不落库
            try {
                Log::error('[v6write] ' . $action . ' uncaught: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            $http = 500;
            $body = self::errBody(500, 'INTERNAL_ERROR', '处理失败，请稍后重试或联系平台', ['action' => $action]);
            $errMsg = 'uncaught:' . $e->getMessage();
        }

        self::finish($id, $http < 400, $http, $body, $errMsg);
        return ['http' => $http, 'body' => $body, 'replayed' => false];
    }

    /** 幂等键：客户端显式键优先（X-Idempotency-Key / idempotency_key / request_id），否则服务端指纹 */
    public static function idemKey(string $action, string $scope, string $hash, array $meta): string
    {
        $key = '';
        try {
            $request = app('request');
            $key = trim((string)$request->header('x-idempotency-key', ''));
            if ($key === '') $key = trim((string)$request->param('idempotency_key', ''));
            if ($key === '') $key = trim((string)$request->param('request_id', ''));
        } catch (\Throwable $e) {
            $key = '';
        }
        if ($key !== '') {
            // W1-S3：客户端显式幂等键按路由 + 操作人（类型/ID）+ 商户隔离，同键不能重放他人的响应
            $actor = (string)($meta['operator_type'] ?? '') . ':' . (int)($meta['operator_id'] ?? 0) . ':' . (int)($meta['mer_id'] ?? 0);
            $full = $scope . ':' . $action . ':k:' . $actor . ':' . $key;
            if (strlen($full) > 128) {
                $full = $scope . ':' . $action . ':k:' . $actor . ':h:' . md5($key);
            }
            return substr($full, 0, 128);
        }
        return substr($scope . ':' . $action . ':a:' . md5(
            $scope . '|' . $action . '|' . (string)($meta['operator_type'] ?? '') . '|'
            . (int)($meta['operator_id'] ?? 0) . '|' . (int)($meta['mer_id'] ?? 0) . '|' . $hash
        ), 0, 128);
    }

    /**
     * 抢占幂等键。
     * @return array{mode:string,id?:int,http?:int,body?:array}
     */
    private static function claim(string $key, array $meta): array
    {
        $now = self::now();
        $row = array_merge($meta, [
            'idem_key' => $key,
            'status' => 0,
            'http_status' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        try {
            $id = (int)Db::name(self::TABLE)->insertGetId($row);
            return ['mode' => 'fresh', 'id' => $id];
        } catch (\Throwable $e) {
            // 唯一键冲突=同键重放；其它错误=幂等表不可用（部署顺序须先建表）
            $existing = null;
            try {
                $existing = Db::name(self::TABLE)->where('idem_key', $key)->find();
            } catch (\Throwable $e2) {
                $existing = null;
            }
            if (!$existing) {
                try {
                    Log::error('[v6write] idempotency table unavailable: ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
                throw new V6WriteException(503, 'IDEMPOTENCY_UNAVAILABLE', '写操作幂等组件未就绪，请联系平台运维');
            }
            if ((string)$existing['request_hash'] !== (string)$meta['request_hash']) {
                throw new V6WriteException(409, 'IDEMPOTENCY_MISMATCH', '同一幂等键被用于不同请求参数，请更换幂等键后重试', [
                    'idempotency_key' => $key,
                ]);
            }
            $status = (int)$existing['status'];
            if ($status === 1 || $status === 2) {
                $body = json_decode((string)($existing['response_json'] ?? ''), true);
                if (!is_array($body)) {
                    $body = self::errBody(500, 'IDEMPOTENCY_CACHE_BROKEN', '幂等结果缓存异常，请更换幂等键后重试');
                }
                return [
                    'mode' => 'replay',
                    'id' => (int)$existing['id'],
                    'http' => (int)$existing['http_status'],
                    'body' => $body,
                ];
            }
            // 处理中：未超时 → 拒绝并发；超时 → 接管重试
            $staleAt = strtotime((string)$existing['update_time']);
            if ($staleAt && (time() - $staleAt) > self::STALE_SECONDS) {
                Db::name(self::TABLE)->where('id', (int)$existing['id'])->update([
                    'update_time' => $now,
                    'err_msg' => 'stale_takeover',
                ]);
                return ['mode' => 'fresh', 'id' => (int)$existing['id']];
            }
            return ['mode' => 'in_progress', 'id' => (int)$existing['id']];
        }
    }

    private static function finish(int $id, bool $ok, int $http, array $body, string $errMsg): void
    {
        try {
            $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            Db::name(self::TABLE)->where('id', $id)->update([
                'status' => $ok ? 1 : 2,
                'http_status' => $http,
                'response_json' => $json === false ? '' : $json,
                'err_msg' => self::cut($errMsg, 500),
                'update_time' => self::now(),
            ]);
        } catch (\Throwable $e) {
            try {
                Log::error('[v6write] idempotency finish fail id=' . $id . ': ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }

    // ==================================================================
    // 审计
    // ==================================================================

    /**
     * 写一条统一审计（eb_msd_operation_log）。
     *
     * @param string $opCode      审计操作码（已登记的用 AuditCodes；新增码用 $metaOverride 指定域/模块/动作）
     * @param array  $payload     ['target'=>['type','id','sn'],'before'=>[],'after'=>[],'merchant_id'=>int,'remark'=>'']
     * @param array  $opt         ['operator'=>[], 'source'=>..., 'ip'=>..., 'ua'=>..., 'request_id'=>..., 'result'=>1|0, 'err_msg'=>'']
     * @param array  $metaOverride ['domain','module','action']（仅当操作码未登记时生效）
     * @param bool   $must         true=审计写失败必须抛异常（用于成功路径，事务内回滚）
     */
    public static function audit(string $opCode, array $payload, array $opt = [], array $metaOverride = [], bool $must = false): bool
    {
        $ok = false;
        try {
            $meta = AuditCodes::get($opCode);
            $row = AuditService::instance()->buildRow($opCode, $payload, $opt);
            if (is_array($row) && $meta === null && $metaOverride) {
                if (isset($metaOverride['domain'])) $row['domain'] = (string)$metaOverride['domain'];
                if (isset($metaOverride['module'])) $row['module'] = (string)$metaOverride['module'];
                if (isset($metaOverride['action'])) $row['action'] = (string)$metaOverride['action'];
            }
            if (is_array($row)) {
                /** @var AuditLogRepository $repo */
                $repo = app()->make(AuditLogRepository::class);
                $ok = $repo->insert($row) > 0;
            }
        } catch (\Throwable $e) {
            try {
                Log::error('[v6write] audit fail op=' . $opCode . ': ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            $ok = false;
        }
        if (!$ok && $must) {
            throw new V6WriteException(500, 'AUDIT_WRITE_FAILED', '操作审计写入失败，已回滚本次操作，请稍后重试');
        }
        return $ok;
    }

    /** 失败审计（best-effort：不抛异常、不影响响应） */
    public static function auditFail(string $opCode, array $payload, array $opt, array $metaOverride = []): void
    {
        $opt['result'] = AuditCodes::RESULT_FAIL;
        if (!isset($opt['err_msg']) || $opt['err_msg'] === '') {
            $opt['err_msg'] = 'operation failed';
        }
        self::audit($opCode, $payload, $opt, $metaOverride, false);
    }

    // ==================================================================
    // 操作人 / 请求上下文
    // ==================================================================

    /** 平台管理员操作人快照 */
    public static function platformOperator(array $admin, int $adminId): array
    {
        $account = (string)($admin['account'] ?? '');
        return [
            'type' => AuditCodes::OP_PLATFORM_ADMIN,
            'id' => $adminId,
            'account' => $account,
            'name' => (string)($admin['real_name'] ?? '') !== '' ? (string)$admin['real_name'] : $account,
            'role' => '',
            'merchant_id' => 0,
        ];
    }

    /** 商户操作人快照（mer_id 只来自 token 上下文） */
    public static function merchantOperator(array $ctx): array
    {
        $admin = (array)($ctx['admin'] ?? []);
        $account = (string)($admin['account'] ?? '');
        return [
            'type' => empty($ctx['is_owner']) ? AuditCodes::OP_MERCHANT_STAFF : AuditCodes::OP_MERCHANT_ADMIN,
            'id' => (int)($admin['merchant_admin_id'] ?? 0),
            'account' => $account,
            'name' => (string)($admin['real_name'] ?? '') !== '' ? (string)$admin['real_name'] : $account,
            'role' => (string)($ctx['role_name'] ?? ''),
            'merchant_id' => (int)($ctx['mer_id'] ?? 0),
        ];
    }

    /** IP / UA / 链路 ID（审计用；request_id 为空时生成一次性短 ID） */
    public static function requestMeta(): array
    {
        $out = ['ip' => '', 'ua' => '', 'request_id' => ''];
        try {
            $request = app('request');
            $out['ip'] = (string)$request->ip();
            $out['ua'] = substr((string)$request->header('user-agent', ''), 0, 255);
            $rid = trim((string)$request->header('x-request-id', ''));
            $out['request_id'] = $rid !== '' ? substr($rid, 0, 64) : substr(md5(uniqid('', true)), 0, 16);
        } catch (\Throwable $e) {
        }
        return $out;
    }

    // ==================================================================
    // 通用小工具
    // ==================================================================

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** 递归排序 + JSON（参数指纹用；键顺序不同不影响幂等） */
    public static function canonical($value): string
    {
        $normalized = self::normalize($value);
        $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? '{}' : $json;
    }

    private static function normalize($value)
    {
        if (is_array($value)) {
            $isList = array_keys($value) === range(0, count($value) - 1);
            if (!$isList) {
                ksort($value);
            }
            foreach ($value as $k => $v) {
                $value[$k] = self::normalize($v);
            }
            return $value;
        }
        if (is_object($value)) {
            return self::normalize((array)$value);
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_numeric($value)) {
            // 统一数字形态（"10" 与 10 视为同一请求）
            return 0 + $value;
        }
        return $value;
    }

    /** 字符串截断（多字节安全） */
    public static function cut(string $s, int $max): string
    {
        if ($max <= 0) return '';
        return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
    }

    /** 失败原因脱敏（降级到 AuditSanitizer；失败时再退化为自身截断） */
    public static function sanitizeError(string $msg): string
    {
        try {
            return AuditSanitizer::sanitizeError($msg);
        } catch (\Throwable $e) {
            return self::cut($msg, 200);
        }
    }
}
