<?php
// +----------------------------------------------------------------------
// | 每食达 V5 · 关键操作审计
// | AuditService：全站唯一审计写入入口（单例）
// |   - 统一字段：谁 / 何时 / 什么操作 / 哪个对象 / 改前→改后 / 来源端 / IP / 结果
// |   - 失败不阻断主流程：全流程 try/catch，异常只写日志
// |   - 异步可关：MSD_AUDIT_ASYNC=1 投队列；MSD_AUDIT_ENABLED=0 全关
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\AuditLogRepository;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;

class AuditService
{
    /** @var AuditService|null */
    protected static $instance = null;

    /** @var AuditLogRepository */
    protected $repo;

    /** @var array 本次请求内已解析的操作人上下文（避免重复取登录态） */
    protected $context = [];

    public function __construct(AuditLogRepository $repo)
    {
        $this->repo = $repo;
    }

    /**
     * 单例入口（业务代码统一用 AuditService::instance()->record(...)）
     */
    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self(app()->make(AuditLogRepository::class));
        }
        return self::$instance;
    }

    /**
     * 写一条成功审计（语义糖）
     *
     * @param string $opCode  AuditCodes 常量
     * @param array  $payload 见下方 record() 的 $payload
     * @param array  $opt     见下方 record() 的 $opt
     * @return bool 是否落库成功（业务不应据此改变流程）
     */
    public static function success(string $opCode, array $payload = [], array $opt = []): bool
    {
        $opt['result'] = AuditCodes::RESULT_OK;
        return self::instance()->record($opCode, $payload, $opt);
    }

    /**
     * 写一条失败审计（业务失败也必须留痕）
     *
     * @param string $opCode
     * @param array  $payload
     * @param string $errMsg 失败原因（脱敏截断）
     * @param array  $opt
     * @return bool
     */
    public static function fail(string $opCode, array $payload = [], string $errMsg = '', array $opt = []): bool
    {
        $opt['result'] = AuditCodes::RESULT_FAIL;
        $opt['err_msg'] = $errMsg;
        return self::instance()->record($opCode, $payload, $opt);
    }

    /**
     * 统一写入
     *
     * $payload 支持：
     *   target        => ['type'=>'product','id'=>531,'sn'=>'SP-100152']  对象（三要素）
     *   before        => array  改前快照（只取白名单字段）
     *   after         => array  改后快照
     *   merchant_id   => int    作用域商户（平台自身动作可省）
     *   remark        => string 人话摘要（≤255）
     *
     * $opt 支持：
     *   result        => 1|0    默认 1
     *   err_msg       => string 失败原因
     *   operator      => ['type'=>'merchant_admin','id'=>12,'name'=>'张建国','role'=>'店长','account'=>'zhangjg']
     *                    显式指定操作人（V5 门户 identity()/定时任务/命令行场景必须传）
     *   source        => platform|merchant|staff|api|cron|system 显式指定来源端
     *   ip / ua / request_id
     *   op_label_override => string 覆盖中文名（一般不用）
     *
     * @return bool
     */
    public function record(string $opCode, array $payload = [], array $opt = []): bool
    {
        // 1) 总开关：应急可整体关闭写入（查询/页面不受影响）
        if (!$this->enabled()) {
            return true;
        }
        try {
            $row = $this->buildRow($opCode, $payload, $opt);
            if ($row === null) {
                return false;
            }
            // 2) 异步可关：开了异步就投队列（队列不可用降级为同步，绝不静默丢行）
            if ($this->asyncEnabled()) {
                try {
                    Queue::push(AuditLogJob::class, ['row' => $row]);
                    return true;
                } catch (\Throwable $e) {
                    Log::warning('[audit] 队列投递失败，降级同步写：' . $e->getMessage());
                }
            }
            $id = $this->repo->insert($row);
            if ($id <= 0) {
                Log::error('[audit] 写入失败（不阻断业务）op_code=' . $opCode);
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            // 3) 失败不阻断主流程：审计异常绝不向业务抛
            try {
                Log::error('[audit] record 异常（不阻断业务）：' . json_encode([
                    'op_code' => $opCode,
                    'message' => $e->getMessage(),
                    'file'    => $e->getFile(),
                    'line'    => $e->getLine(),
                ], JSON_UNESCAPED_UNICODE));
            } catch (\Throwable $ignore) {
                // 连日志都写不了也不能影响业务
            }
            return false;
        }
    }

    /**
     * 组装最终审计行（脱敏在此完成，绝不把原文交给 Repository）
     * @return array|null null 表示操作码非法（记一条 legacy 兜底行，避免静默丢审计）
     */
    public function buildRow(string $opCode, array $payload, array $opt): ?array
    {
        $meta = AuditCodes::get($opCode);
        $now = date('Y-m-d H:i:s');

        $target = isset($payload['target']) && is_array($payload['target']) ? $payload['target'] : [];
        $beforeRaw = isset($payload['before']) && is_array($payload['before']) ? $payload['before'] : [];
        $afterRaw = isset($payload['after']) && is_array($payload['after']) ? $payload['after'] : [];

        $operator = $this->resolveOperator($opt);
        $source = (string)($opt['source'] ?? $this->context['source'] ?? $this->guessSource($operator));

        $fields = $meta ? (array)$meta['fields'] : [];
        $sensitive = $meta ? (array)$meta['sensitive'] : [];

        $before = AuditSanitizer::scrubFields($beforeRaw, $fields, $sensitive);
        $after = AuditSanitizer::scrubFields($afterRaw, $fields, $sensitive);
        $diff = $this->makeDiff($before, $after);

        $errMsg = (string)($opt['err_msg'] ?? '');
        $errMsg = $errMsg === '' ? '' : $this->sanitizeErr($errMsg);

        return [
            'op_code'       => $opCode,
            'domain'        => $meta ? (string)$meta['domain'] : 'legacy',
            'module'        => $meta ? (string)$meta['module'] : (string)($payload['module'] ?? 'misc'),
            'action'        => $meta ? (string)$meta['action'] : (string)($payload['action'] ?? 'unknown'),
            'source'        => $source,
            'operator_type' => (string)($operator['type'] ?? AuditCodes::OP_SYSTEM),
            'admin_id'      => (int)($operator['id'] ?? 0),
            'admin_account' => (string)($operator['account'] ?? ''),
            'operator_name' => (string)($operator['name'] ?? ''),
            'operator_role' => (string)($operator['role'] ?? ''),
            'merchant_id'   => (int)($payload['merchant_id'] ?? $operator['merchant_id'] ?? 0),
            'target_type'   => (string)($target['type'] ?? ($meta['target_type'] ?? 'unknown')),
            'target_id'     => (int)($target['id'] ?? 0),
            'target_sn'     => (string)($target['sn'] ?? ''),
            'before_json'   => $before ? AuditSanitizer::toJson($before) : '',
            'after_json'    => $after ? AuditSanitizer::toJson($after) : '',
            'diff_json'     => $diff ? AuditSanitizer::toJson($diff) : '',
            'result'        => (int)($opt['result'] ?? AuditCodes::RESULT_OK) === 0 ? 0 : 1,
            'err_msg'       => $errMsg,
            'remark'        => (string)($opt['op_label_override'] ?? ($payload['remark'] ?? $this->autoRemark($meta, $before, $after, $target))),
            'ip'            => (string)($opt['ip'] ?? $this->context['ip'] ?? ''),
            'ua'            => (string)($opt['ua'] ?? $this->context['ua'] ?? ''),
            'request_id'    => (string)($opt['request_id'] ?? $this->context['request_id'] ?? ''),
            'create_time'   => (string)($opt['create_time'] ?? $now),
        ];
    }

    // ------------------------------------------------------------------ 上下文

    /**
     * 解析操作人：显式传入优先；否则从后台登录态取；再退化为 system
     * @return array{type:string,id:int,account:string,name:string,role:string,merchant_id:int}
     */
    protected function resolveOperator(array $opt): array
    {
        if (!empty($opt['operator']) && is_array($opt['operator'])) {
            $o = $opt['operator'];
            return [
                'type'        => (string)($o['type'] ?? AuditCodes::OP_SYSTEM),
                'id'          => (int)($o['id'] ?? 0),
                'account'     => (string)($o['account'] ?? ''),
                'name'        => (string)($o['name'] ?? ''),
                'role'        => (string)($o['role'] ?? ''),
                'merchant_id' => (int)($o['merchant_id'] ?? 0),
            ];
        }
        if (!empty($this->context['operator'])) {
            return $this->context['operator'];
        }

        $operator = [
            'type' => AuditCodes::OP_SYSTEM, 'id' => 0, 'account' => '',
            'name' => '系统', 'role' => '', 'merchant_id' => 0,
        ];
        try {
            $request = app('request');
            $admin = null;
            if (method_exists($request, 'adminInfo')) {
                try {
                    $admin = $request->adminInfo();
                } catch (\Throwable $e) {
                    $admin = null;
                }
            }
            if (!empty($admin)) {
                $admin = is_array($admin) ? $admin : (array)$admin;
                // 商户后台登录：带 merchant_admin_id；平台后台登录：带 admin_id
                if (!empty($admin['merchant_admin_id'])) {
                    $operator['type'] = AuditCodes::OP_MERCHANT_ADMIN;
                    $operator['id'] = (int)$admin['merchant_admin_id'];
                } elseif (!empty($admin['admin_id'])) {
                    $operator['type'] = AuditCodes::OP_PLATFORM_ADMIN;
                    $operator['id'] = (int)$admin['admin_id'];
                }
                $operator['account'] = (string)($admin['account'] ?? '');
                $operator['name'] = (string)($admin['real_name'] ?? ($admin['account'] ?? ''));
                $operator['merchant_id'] = (int)($admin['mer_id'] ?? 0);
                if (!empty($admin['roles']) && is_array($admin['roles'])) {
                    $operator['role'] = implode(',', array_map('strval', $admin['roles']));
                } elseif (!empty($admin['role_name'])) {
                    $operator['role'] = (string)$admin['role_name'];
                }
            }
            $this->context['ip'] = (string)$request->ip();
            $this->context['ua'] = substr((string)$request->header('user-agent', ''), 0, 255);
            $this->context['request_id'] = $this->requestId($request);
        } catch (\Throwable $e) {
            // 无请求上下文（CLI/队列）保持 system
        }
        $this->context['operator'] = $operator;
        return $operator;
    }

    protected function requestId($request): string
    {
        try {
            $rid = (string)$request->header('x-request-id', '');
            if ($rid !== '') {
                return substr($rid, 0, 64);
            }
            return substr(md5(uniqid('', true)), 0, 16);
        } catch (\Throwable $e) {
            return substr(md5(uniqid('', true)), 0, 16);
        }
    }

    protected function guessSource(array $operator): string
    {
        switch ($operator['type'] ?? '') {
            case AuditCodes::OP_PLATFORM_ADMIN:
                return AuditCodes::SRC_PLATFORM;
            case AuditCodes::OP_MERCHANT_ADMIN:
                return AuditCodes::SRC_MERCHANT;
            case AuditCodes::OP_MERCHANT_STAFF:
                return AuditCodes::SRC_STAFF;
            case AuditCodes::OP_USER:
                return AuditCodes::SRC_API;
            default:
                return AuditCodes::SRC_SYSTEM;
        }
    }

    // ------------------------------------------------------------------ 差异/文案

    /**
     * 字段级差异 {"price":{"from":12.8,"to":11.9}}
     */
    protected function makeDiff(array $before, array $after): array
    {
        $diff = [];
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        foreach ($keys as $k) {
            $b = array_key_exists($k, $before) ? $before[$k] : null;
            $a = array_key_exists($k, $after) ? $after[$k] : null;
            if ($this->sameValue($b, $a)) {
                continue;
            }
            $diff[$k] = ['from' => $b, 'to' => $a];
        }
        return $diff;
    }

    protected function sameValue($a, $b): bool
    {
        if (is_array($a) || is_array($b)) {
            return json_encode($a) === json_encode($b);
        }
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float)$a - (float)$b) < 0.00001;
        }
        return (string)$a === (string)$b;
    }

    /**
     * 无 remark 时自动生成人话摘要（列表可读性）
     */
    protected function autoRemark(?array $meta, array $before, array $after, array $target): string
    {
        $label = $meta ? $meta['label'] : '操作';
        $obj = '';
        if (!empty($target['sn'])) {
            $obj = '（' . $target['sn'] . '）';
        } elseif (!empty($target['id'])) {
            $obj = '（ID:' . $target['id'] . '）';
        }
        $diff = $this->makeDiff($before, $after);
        $head = '';
        $i = 0;
        foreach ($diff as $field => $pair) {
            $head .= $field . ' ' . $this->shortVal($pair['from']) . ' → ' . $this->shortVal($pair['to']) . '；';
            if (++$i >= 2) {
                break;
            }
        }
        $head = rtrim($head, '；');
        return $label . $obj . ($head === '' ? '' : '：' . $head);
    }

    protected function shortVal($v): string
    {
        if (is_array($v)) {
            return '{...}';
        }
        $s = (string)$v;
        return strlen($s) > 24 ? substr($s, 0, 24) . '…' : $s;
    }

    /**
     * 失败原因脱敏：剥栈/绝对路径/凭据片段，截断 200
     * 真源在 AuditSanitizer::sanitizeError()（可被演练/单测直接复用），此处只做委托
     */
    protected function sanitizeErr(string $msg): string
    {
        return AuditSanitizer::sanitizeError($msg);
    }

    // ------------------------------------------------------------------ 开关

    protected function enabled(): bool
    {
        return (string)env('MSD_AUDIT_ENABLED', '1') !== '0';
    }

    protected function asyncEnabled(): bool
    {
        return (string)env('MSD_AUDIT_ASYNC', '0') === '1';
    }
}
