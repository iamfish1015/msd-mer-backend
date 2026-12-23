<?php
// +----------------------------------------------------------------------
// | 每食达 · 列表筛选/排序统一入参解析（B1 · 2026-12-22）
// +----------------------------------------------------------------------
// | 文件：app/common/services/meishida/ListFilter.php
// | 契约来源：_inbox/B1/表格v3实施-20261222/06-后端白名单说明.md §2
// |
// | 防注入三条（本类存在的唯一理由）：
// |   1) 能被读到的请求键 = 下面方法里**字面量写死**的键名。请求里多出来的键
// |      一个都不读（不是「读了再过滤」，是「根本不 read」）；
// |   2) 列名 / SQL 表达式只来自服务端常量，**永不来自请求**；
// |   3) 值一律类型校验后再走参数化绑定；非法值返回 null 并记 error，由控制器 400，
// |      不静默回落（「点了没反应」比「报错」更糟）。
// |
// | 不碰 SQL：本类只产出「归一后的值」，where 拼装仍在各 Service 里做。
// | 这样 12 个接口共用一份解析口径，又不必把各自的 where 逻辑搬到一处。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class ListFilter
{
    /** 文本搜索最大长度（超出直接 400，不静默截断——截断会让用户以为搜了全词） */
    public const TEXT_MAX = 64;

    /** 金额上限（元）：超过视为非法，防把 a*b 之类溢出值带进 SQL */
    public const MONEY_MAX = 99999999.99;

    /** 数值区间上限（件数/数量类） */
    public const NUM_MAX = 100000000;

    /** 分页/排序等框架级参数：不算「被忽略的筛选字段」 */
    private const INFRA_KEYS = ['page', 'pageSize', 'sort', 'order', 'pagesize', 's', 'with_sum', 't', '_t'];

    /** @var array<string,mixed> */
    private array $src;

    /** @var array<int,array{field:string,message:string}> */
    private array $errors = [];

    /** @var array<string,mixed> 已识别并生效的条件（回显给前端做 meta） */
    private array $applied = [];

    /** @param array<string,mixed> $source 通常是 $request->param() */
    public function __construct(array $source)
    {
        $this->src = $source;
    }

    // ==================================================================
    // 取值：文本 / 金额 / 整数 / 多选 / 日期
    // ==================================================================

    /**
     * 文本模糊搜索（`<key>_like`）。
     * 空串 → null（= 不筛）；含控制字符或超长 → error + null。
     */
    public function text(string $key): ?string
    {
        $raw = $this->raw($key);
        if ($raw === null) {
            return null;
        }
        // 去掉 0x00-0x1F / 0x7F：控制字符对 LIKE 无意义，且是日志注入的常见载体
        $s = preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$raw);
        $s = trim((string)$s);
        if ($s === '') {
            return null;
        }
        $len = function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
        if ($len > self::TEXT_MAX) {
            $this->fail($key, $key . ' 最长 ' . self::TEXT_MAX . ' 个字符');
            return null;
        }
        $this->applied[$key] = $s;
        return $s;
    }

    /** 金额/单价（`<key>_min` / `<key>_max`）：>=0，最多两位小数 */
    public function money(string $key): ?float
    {
        $raw = $this->raw($key);
        if ($raw === null) {
            return null;
        }
        $s = trim((string)$raw);
        if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $s)) {
            $this->fail($key, $key . ' 需为 >=0 的金额（元，最多两位小数）');
            return null;
        }
        $v = round((float)$s, 2);
        if ($v > self::MONEY_MAX) {
            $this->fail($key, $key . ' 超出允许范围');
            return null;
        }
        $this->applied[$key] = $v;
        return $v;
    }

    /** 整数区间（`<key>_min` / `<key>_max`）：库存/件数/数量类 */
    public function num(string $key): ?int
    {
        $raw = $this->raw($key);
        if ($raw === null) {
            return null;
        }
        $s = trim((string)$raw);
        if (!preg_match('/^\d{1,12}$/', $s)) {
            $this->fail($key, $key . ' 需为 >=0 的整数');
            return null;
        }
        $v = (int)$s;
        if ($v > self::NUM_MAX) {
            $this->fail($key, $key . ' 超出允许范围');
            return null;
        }
        $this->applied[$key] = $v;
        return $v;
    }

    /**
     * 日期/时间下界（`<key>_from`）：只给 Y-m-d 时补 00:00:00。
     * 接受 Y-m-d / Y-m-d H:i / Y-m-d H:i:s（前端筛选控件目前只发 Y-m-d）。
     */
    public function dateFrom(string $key): ?string
    {
        return $this->date($key, false);
    }

    /** 日期/时间上界（`<key>_to`）：只给 Y-m-d 时补 23:59:59（含当天，与契约一致） */
    public function dateTo(string $key): ?string
    {
        return $this->date($key, true);
    }

    /**
     * 多选整数（`status[]=1,3` / `status=1,3` / `status[]=1&status[]=3` 三种写法都收）。
     * 非整数项整条 400（不静默丢弃某一项——否则「选了 3 个只筛到 2 个」查不出原因）。
     * @return int[]
     */
    public function ints(string $key): array
    {
        $parts = $this->splitMulti($key);
        if ($parts === null || $parts === []) {
            return [];
        }
        $out = [];
        foreach ($parts as $p) {
            if (!preg_match('/^-?\d{1,12}$/', $p)) {
                $this->fail($key, $key . ' 含非法值（需为整数，多选用逗号分隔）');
                return [];
            }
            $out[] = (int)$p;
        }
        $out = array_values(array_unique($out));
        $this->applied[$key] = $out;
        return $out;
    }

    /**
     * 多选字符串（`pay_type[]=1,2`）；每项最长 32、仅允许字母数字与 _- ，
     * 因为这类值最终会进 whereIn（仍是参数绑定，字符白名单只是再加一道）。
     * @return string[]
     */
    public function strs(string $key): array
    {
        $parts = $this->splitMulti($key);
        if ($parts === null || $parts === []) {
            return [];
        }
        $out = [];
        foreach ($parts as $p) {
            if ($p === '' || strlen($p) > 32 || !preg_match('/^[A-Za-z0-9_\-]+$/', $p)) {
                $this->fail($key, $key . ' 含非法值');
                return [];
            }
            $out[] = $p;
        }
        $out = array_values(array_unique($out));
        $this->applied[$key] = $out;
        return $out;
    }

    // ==================================================================
    // 排序（白名单，未命中回默认，与 V6Support::sortField 同口径但可报错）
    // ==================================================================

    /**
     * 排序白名单。
     *
     * 前端列的 key 与数据库列名通常不同（前端 `createdAt` / 库里 `create_time`），
     * 所以白名单允许是**映射表**（请求值 => 服务端列名）：
     *   · 传 list（['a','b']）→ 请求值即列名；
     *   · 传 map（['createdAt'=>'create_time']）→ 请求值经映射，命中不到就 400。
     * 无论哪种，最终进 SQL 的列名都来自这张常量表，请求里给什么都不会直接拼进 SQL。
     *
     * @param array<int|string,string> $map
     * @return array{field:string,dir:string,requested:string,error:?array}
     */
    public function sort(array $map, string $defaultField, string $defaultDir = 'desc'): array
    {
        $wl = self::isList($map) ? array_combine($map, $map) : $map;

        $rawField = $this->raw('sort');
        $rawOrder = $this->raw('order');
        $req = ($rawField === null || is_array($rawField)) ? '' : trim((string)$rawField);
        $d = ($rawOrder === null || is_array($rawOrder)) ? '' : strtolower(trim((string)$rawOrder));

        if ($req !== '' && !array_key_exists($req, $wl)) {
            $this->fail('sort', 'sort 不支持该字段');
            return ['field' => $defaultField, 'dir' => $defaultDir, 'requested' => $req, 'error' => $this->firstError()];
        }
        if ($d !== '' && !in_array($d, ['asc', 'desc'], true)) {
            $this->fail('order', 'order 仅支持 asc / desc');
            return ['field' => $defaultField, 'dir' => $defaultDir, 'requested' => $req, 'error' => $this->firstError()];
        }

        $col = $req === '' ? $defaultField : $wl[$req];
        $d = $d === '' ? $defaultDir : $d;

        $this->applied['sort'] = $req === '' ? $defaultField : $req;
        $this->applied['order'] = $d;
        return ['field' => $col, 'dir' => $d, 'requested' => $req, 'error' => null];
    }

    /** PHP 8.0 兼容的「是否顺序数组」判定（array_is_list 是 8.1+） */
    private static function isList(array $a): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($a);
        }
        $i = 0;
        foreach ($a as $k => $_) {
            if ($k !== $i++) {
                return false;
            }
        }
        return true;
    }

    // ==================================================================
    // 区间合法性（min 不得大于 max）
    // ==================================================================

    /** @return bool true=合法 */
    public function rangeOk(string $key, $min, $max): bool
    {
        if ($min === null || $max === null) {
            return true;
        }
        if ($min > $max) {
            $this->fail($key, $key . '_min 不能大于 ' . $key . '_max');
            return false;
        }
        return true;
    }

    /** 日期区间合法性 */
    public function dateRangeOk(string $key, ?string $from, ?string $to): bool
    {
        if ($from === null || $to === null) {
            return true;
        }
        if ($from > $to) {
            $this->fail($key, $key . '_from 不能晚于 ' . $key . '_to');
            return false;
        }
        return true;
    }

    // ==================================================================
    // 结果
    // ==================================================================

    /** @return array<int,array{field:string,message:string}> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** 第一个 error 转成各控制器统一的 400 结构 */
    public function firstError(): ?array
    {
        if (!$this->errors) {
            return null;
        }
        $e = $this->errors[0];
        return [
            'http' => 400,
            'code' => 'PARAM_INVALID',
            'message' => $e['message'],
            'data' => ['field' => $e['field'], 'errors' => $this->errors],
        ];
    }

    /** @return array<string,mixed> 已生效条件（回显） */
    public function applied(): array
    {
        return $this->applied;
    }

    /**
     * 登记「本接口用自己的解析器接住、但没走上面 reader」的条件（2026-12-23 B2）。
     *
     * 存在的理由：filter_applied / filter_ignored 必须诚实。审核列表的状态档（status=all）、
     * date_field、state、risk 由各自 Service 归一，不经过 text()/ints()/dateFrom()，
     * 若不在这里登记，请求里带了 `date_from`/`date_to` 这类键就会被 ignored() 误报成
     * 「后端没接」，前端于是弹「这几项筛选没生效」——实际生效了。误报和漏报一样坏。
     */
    public function markApplied(string $key, $value): void
    {
        $this->applied[$key] = $value;
    }

    /**
     * 请求里带了「看起来像筛选条件」、但本接口没有识别到的键。
     * 用途：随响应下发 filter_ignored[]，前端能立刻看出「我发了但后端没接」，
     * 这正是本轮要消灭的「静默失效」。
     * @return string[]
     */
    public function ignored(): array
    {
        $out = [];
        foreach (array_keys($this->src) as $k) {
            $k = (string)$k;
            if (in_array($k, self::INFRA_KEYS, true) || isset($this->applied[$k])) {
                continue;
            }
            // 2026-12-23 B1：补 _ids（多值分类 cate_ids / 多值状态 status_ids 这类），
            //   否则前端把 cate_ids 拼成 cate_idz 时既筛不到也不会出现在 filter_ignored 里。
            if (preg_match('/_like$|_min$|_max$|_from$|_to$|_ids$|\[\]$/', $k)) {
                $out[] = $k;
            }
        }
        sort($out);
        return $out;
    }

    /** 列表信封里的 meta（前端联调用；也可用于「条件已应用」的 chip 回显） */
    public function meta(): array
    {
        return [
            'filter_applied' => $this->applied,
            'filter_ignored' => $this->ignored(),
        ];
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** 读原始值：空串视为「未传」 */
    private function raw(string $key)
    {
        if (!array_key_exists($key, $this->src)) {
            return null;
        }
        $v = $this->src[$key];
        if (is_array($v)) {
            return $v;
        }
        $s = trim((string)$v);
        return $s === '' ? null : $s;
    }

    /** @return string[]|null */
    private function splitMulti(string $key): ?array
    {
        if (!array_key_exists($key, $this->src)) {
            return null;
        }
        $v = $this->src[$key];
        $pieces = [];
        if (is_array($v)) {
            foreach ($v as $one) {
                if (is_array($one)) {
                    continue;
                }
                foreach (explode(',', (string)$one) as $x) {
                    $pieces[] = trim($x);
                }
            }
        } else {
            foreach (explode(',', (string)$v) as $x) {
                $pieces[] = trim($x);
            }
        }
        return array_values(array_filter($pieces, static function ($x) {
            return $x !== '';
        }));
    }

    private function date(string $key, bool $isEnd): ?string
    {
        $raw = $this->raw($key);
        if ($raw === null || is_array($raw)) {
            return null;
        }
        $s = trim((string)$raw);
        if ($s === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            if (!checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4))) {
                $this->fail($key, $key . ' 不是合法日期（示例 2026-12-01）');
                return null;
            }
            $s .= $isEnd ? ' 23:59:59' : ' 00:00:00';
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $s)) {
            $this->fail($key, $key . ' 需为 YYYY-MM-DD 或 YYYY-MM-DD HH:MM:SS');
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $s)) {
            $s .= ':00';
        }
        $this->applied[$key] = $s;
        return $s;
    }

    private function fail(string $field, string $message): void
    {
        $this->errors[] = ['field' => $field, 'message' => $message];
    }
}
