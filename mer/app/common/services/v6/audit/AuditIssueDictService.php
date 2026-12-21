<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核 AI 助手 · Issue 字典服务（BE-1 · 2026-12-20）
// +----------------------------------------------------------------------
// | 真源：表 eb_msd_audit_issue_dict（24 条，建表种子见 sql/01）
// | 兜底：config/msd_audit_issue.php（表缺失/读失败时用，保证检测不空转）
// |
// | 为什么是表（而不是只用配置文件）：
// |   ① 抽检不通过需要把某个 issue code **自动降级为「人工」**——运行时必须能写状态；
// |   ② 运营要求不发版就能停某条规则 / 调话术；
// |   ③ 24 行静态字典，读代价可忽略，无需缓存（改完即时生效）。
// |   配置文件只作为种子与断库兜底，不是第二真源（字段口径完全一致，evidence 有比对）。
// |
// | 对外方法：
// |   all()            全部启用字典（code => row）
// |   get($code)       单条
// |   version()        字典版本串（检测结果里带，便于回溯）
// |   degradeToManual($codes, $reason)  抽检不通过 → 自动降级为「人工」并留痕
// |   passableCodes()  当前允许「自动通过」的码集（level=A 且 auto_pass=1 且未降级）
// +----------------------------------------------------------------------

namespace app\common\services\v6\audit;

use think\facade\Db;
use think\facade\Log;

class AuditIssueDictService
{
    const TABLE = 'msd_audit_issue_dict';


    /**
     * 缓存策略（Swoole 常驻进程注意点）：
     *   · 实例级：同一请求内多次调用只查一次库；
     *   · 进程级共享：跨请求最多缓存 CACHE_TTL 秒（默认 30s），
     *     避免「运营改了字典/降级了某条，要等 worker 重启才生效」；
     *   · 本类自己写库（degradeToManual）后立即 reload()，同请求内立刻生效。
     */
    const CACHE_TTL = 30;

    /** @var array<string,array>|null 实例缓存 */
    private $rows = null;
    /** @var string */
    private $source = '';
    /** @var array{at:int,rows:array,source:string} 进程级共享缓存（带 TTL） */
    private static $shared = ['at' => 0, 'rows' => [], 'source' => ''];

    /** 全部启用字典（code => row，字段已归一） */
    public function all(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }
        $now = time();
        if (self::$shared['at'] > 0 && ($now - (int)self::$shared['at']) < self::CACHE_TTL && self::$shared['rows']) {
            $this->rows = self::$shared['rows'];
            $this->source = (string)self::$shared['source'];
            return $this->rows;
        }
        $rows = [];
        $source = 'table';
        try {
            $list = Db::name(self::TABLE)->where('enabled', 1)->order('sort asc,code asc')->select()->toArray();
            if ($list) {
                foreach ($list as $r) {
                    $rows[(string)$r['code']] = $this->normalize($r);
                }
            }
        } catch (\Throwable $e) {
            $rows = [];
        }
        if (!$rows) {
            $source = 'config';
            $rows = $this->configRows();
            try {
                Log::warning('[audit.dict] 字典表不可用或为空，回退 config/msd_audit_issue.php');
            } catch (\Throwable $ignore) {
            }
        }
        $this->rows = $rows;
        $this->source = $source;
        self::$shared = ['at' => $now, 'rows' => $rows, 'source' => $source];
        return $rows;
    }

    /** 字典数据来源：table / config（运维排查用） */
    public function source(): string
    {
        $this->all();
        return $this->source;
    }

    /** 强制重读（字典被外部改动 / 本类写库后调用） */
    public function reload(): void
    {
        $this->rows = null;
        $this->source = '';
        self::$shared = ['at' => 0, 'rows' => [], 'source' => ''];
    }

    /** 单条；不存在返回 null */
    public function get(string $code): ?array
    {
        $all = $this->all();
        return $all[$code] ?? null;
    }

    /** 字典版本：条数 + 最大 update_time（决定性、可复现） */
    public function version(): string
    {
        $all = $this->all();
        $max = '';
        foreach ($all as $r) {
            $t = (string)($r['update_time'] ?? '');
            if ($t > $max) $max = $t;
        }
        return 'dict-' . count($all) . '-' . ($max !== '' ? preg_replace('/\D/', '', $max) : 'seed');
    }

    /** 允许自动通过的码集：level=A 且 auto_pass=1 且 enabled=1 且未降级 */
    public function passableCodes(): array
    {
        $out = [];
        foreach ($this->all() as $code => $r) {
            if ($r['level'] === 'A' && (int)$r['auto_pass'] === 1 && (int)$r['enabled'] === 1) {
                $out[$code] = true;
            }
        }
        return array_keys($out);
    }

    /** B 类可代填码集（fillable=1 且 level=B；价格/供货价/SC/证照恒 0） */
    public function fillableCodes(): array
    {
        $out = [];
        foreach ($this->all() as $code => $r) {
            if ((int)$r['fillable'] === 1 && $r['level'] === 'B') {
                $out[$code] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * 抽检不通过 → 把相关 issue code 自动降级为「人工」。
     * 口径：level 保持原级（问题性质没变），auto_pass=0 + owner='人工' + degrade_* 留痕；
     *      已降级的码再次降级不重复写（幂等）。
     *
     * @param string[] $codes
     * @param string   $reason
     * @param int      $operatorId
     * @return array{degraded:string[],skipped:string[],missing:string[]}
     */
    public function degradeToManual(array $codes, string $reason, int $operatorId = 0): array
    {
        $out = ['degraded' => [], 'skipped' => [], 'missing' => []];
        $now = AuditSupport::now();
        foreach (array_values(array_unique(array_filter(array_map('strval', $codes)))) as $code) {
            $row = null;
            try {
                $row = Db::name(self::TABLE)->where('code', $code)->find();
            } catch (\Throwable $e) {
                $row = null;
            }
            if (!$row) {
                $out['missing'][] = $code;
                continue;
            }
            if ((int)($row['auto_pass'] ?? 1) === 0 && (string)($row['owner'] ?? '') === '人工'
                && (string)($row['degrade_reason'] ?? '') !== '') {
                $out['skipped'][] = $code;
                continue;
            }
            try {
                Db::name(self::TABLE)->where('code', $code)->update([
                    'auto_pass' => 0,
                    'owner' => '人工',
                    'degrade_reason' => AuditSupport::cut($reason, 255),
                    'degrade_at' => $now,
                    'degrade_operator_id' => $operatorId,
                    'update_time' => $now,
                ]);
                $out['degraded'][] = $code;
            } catch (\Throwable $e) {
                $out['missing'][] = $code;
            }
        }
        if ($out['degraded']) {
            $this->reload(); // 字典被改，立即失效缓存
        }
        return $out;
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** 表行归一（类型收敛，禁止 0/空串冒充） */
    private function normalize(array $r): array
    {
        $level = strtoupper((string)($r['level'] ?? 'C'));
        if (!in_array($level, ['A', 'B', 'C', 'D'], true)) $level = 'C';
        return [
            'code' => (string)($r['code'] ?? ''),
            'name' => (string)($r['name'] ?? ''),
            'level' => $level,
            'owner' => (string)($r['owner'] ?? '人工'),
            'field' => (string)($r['field'] ?? ''),
            'fix_action' => (string)($r['fix_action'] ?? ''),
            'detect_rule' => (string)($r['detect_rule'] ?? ''),
            'tpl' => (string)($r['tpl'] ?? ''),
            'auto_pass' => (int)($r['auto_pass'] ?? 0) === 1 ? 1 : 0,
            'auto_fix' => (int)($r['auto_fix'] ?? 0) === 1 ? 1 : 0,
            'fillable' => (int)($r['fillable'] ?? 0) === 1 ? 1 : 0,
            'basis' => AuditSupport::basis((string)($r['basis'] ?? 'AI 判断')),
            'weight' => (int)($r['weight'] ?? 5),
            'enabled' => (int)($r['enabled'] ?? 1) === 1 ? 1 : 0,
            'degrade_reason' => (string)($r['degrade_reason'] ?? ''),
            'degrade_at' => (string)($r['degrade_at'] ?? ''),
            'update_time' => (string)($r['update_time'] ?? ''),
        ];
    }

    /** 配置文件兜底（与 sql/01 种子逐字段一致） */
    private function configRows(): array
    {
        $rows = [];
        try {
            $cfg = (array)config('msd_audit_issue');
            if (!$cfg) {
                // 配置未加载（如 CLI 早期）→ 直接 require
                $file = root_path() . 'config/msd_audit_issue.php';
                $cfg = is_file($file) ? (array)include $file : [];
            }
        } catch (\Throwable $e) {
            $cfg = [];
        }
        foreach ($cfg as $code => $r) {
            if (!is_array($r)) continue;
            $r['code'] = (string)($r['code'] ?? $code);
            $r['enabled'] = (int)($r['enabled'] ?? 1);
            $rows[$r['code']] = $this->normalize($r);
        }
        return $rows;
    }
}
