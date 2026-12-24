<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 分类筛选 / 分类树「唯一实现」（2026-12-21）
// +----------------------------------------------------------------------
// | 背景（老板 2026-12-21 拍板「要更成熟的做法，一步到位」）：
// |   商品库用 cate_id（eb_store_category 平台分类树），审核台用 cate_code（msd_cate_def 采购分类码树），
// |   两套树各自只支持「单值精确匹配」，点父类只出本级、父类件数永远是 0。
// |
// | 本类一次解决三件事（所有列表/树接口共用，禁止各写一套）：
// |   1) 参数解析：cate_id / cate_ids / cate_code / cate_codes（多值、逗号分隔）+ with_children（默认 1 含子类）
// |   2) 后代展开：父级 id/code → 自身 + 全部后代的集合（1 次查树 + 内存邻接表，每次现查）
// |   3) 分类树 + 件数：一条聚合 SQL 出「本级件数」→ 内存汇总成「含子类件数」，
// |      父类 = 自己 + 所有后代（老板要求），无 N+1；同时给 uncategorized（不在树上的商品）。
// |
// | 口径约定：件数的 scope 与列表页签同源（all/on_sale/pending/draft/rejected/approved），
// |           其中 on_sale 走 V6ProductCaliber（审核通过+已上架+有库存），不在这里重写。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use think\facade\Db;

class V6CategoryFilter
{
    /** 平台分类树真源：eb_store_category（store_category_id / pid / cate_name / path / level） */
    public const TABLE_TREE = 'store_category';

    /** 采购分类码树真源：msd_cate_def（code / parent_code / name / tier；注意无 eb_ 前缀，用 Db::table） */
    public const TABLE_CODE = 'msd_cate_def';

    /** 单次读取分类节点上限（平台 86 行 / 商户 100 行规模；防脏数据把接口拖垮） */
    public const MAX_NODES = 2000;

    /** 一次筛选最多接受多少个分类（多选上限，防滥用） */
    public const MAX_FILTER_IDS = 200;

    /** 后代展开最大层数（现网 3 级；留余量防环） */
    private const MAX_DEPTH = 8;

    /**
     * 2026-12-23 B1：分类列表可排序的列（请求值 => 库列名）。
     * 只有出现在这张表里的列名才会进 ORDER BY；请求里的其它值由控制器 400。
     */
    public const TREE_SORT = [
        'sort' => 'sort',
        'cate_id' => 'store_category_id',
        'cateId' => 'store_category_id',
        'id' => 'store_category_id',
        'cate_name' => 'cate_name',
        'name' => 'cate_name',
        'is_show' => 'is_show',
        'status' => 'is_show',
        'level' => 'level',
        'create_time' => 'create_time',
        'createdAt' => 'create_time',
    ];

    // ==================================================================
    // 1) 参数解析 + 条件下推
    // ==================================================================

    /**
     * 解析分类筛选参数（平台商品库 / 审核台 / 商户端商品列表 共用）。
     *   cate_id（int，兼容旧调用）、cate_ids（1,2,3 或数组）
     *   cate_code（2–8 位数字，兼容旧调用）、cate_codes（1101,1102 或数组）
     *   with_children：默认 1=含全部后代；0=精确匹配（兼容老行为）
     * @return array{ids:array<int>,codes:array<string>,with_children:bool,error:?array}
     */
    public static function parseFilter(array $params): array
    {
        $out = ['ids' => [], 'codes' => [], 'with_children' => true, 'error' => null];

        // ---- ids：cate_id（单值）+ cate_ids（多值）----
        $ids = [];
        $singleId = $params['cate_id'] ?? null;
        if ($singleId !== null && $singleId !== '' && $singleId !== 0 && $singleId !== '0') {
            [$v, $err] = self::parseId($singleId, 'cate_id');
            if ($err !== null) {
                $out['error'] = $err;
                return $out;
            }
            $ids[] = $v;
        }
        [$list, $err] = self::parseIdList($params['cate_ids'] ?? null, 'cate_ids');
        if ($err !== null) {
            $out['error'] = $err;
            return $out;
        }
        $out['ids'] = array_values(array_unique(array_merge($ids, $list)));

        // ---- codes：cate_code（单值）+ cate_codes（多值）----
        $codes = [];
        $singleCode = trim((string)($params['cate_code'] ?? ''));
        if ($singleCode !== '') {
            [$v, $err] = self::parseCode($singleCode, 'cate_code');
            if ($err !== null) {
                $out['error'] = $err;
                return $out;
            }
            $codes[] = $v;
        }
        [$clist, $cerr] = self::parseCodeList($params['cate_codes'] ?? null, 'cate_codes');
        if ($cerr !== null) {
            $out['error'] = $cerr;
            return $out;
        }
        $out['codes'] = array_values(array_unique(array_merge($codes, $clist)));

        // ---- with_children（默认 1；显式 0 才关）----
        $wc = $params['with_children'] ?? null;
        if ($wc !== null && $wc !== '') {
            $s = strtolower(trim((string)$wc));
            if (in_array($s, ['1', 'true', 'yes', 'y', 'on'], true)) {
                $out['with_children'] = true;
            } elseif (in_array($s, ['0', 'false', 'no', 'n', 'off'], true)) {
                $out['with_children'] = false;
            } else {
                $out['error'] = [
                    'http' => 400,
                    'code' => 'PARAM_INVALID',
                    'message' => 'with_children 仅支持 1（含子类，默认）/ 0（精确匹配）',
                    'data' => ['field' => 'with_children', 'accepted' => ['1', '0']],
                ];
                return $out;
            }
        }
        return $out;
    }

    /**
     * 把分类条件放进查询（WHERE cate_id IN (...) / cate_code IN (...)，含子类已展开）。
     * @param mixed  $q
     * @param array  $filter parseFilter() 的返回
     * @param string $idColumn   商品表分类 id 列（默认 p.cate_id）
     * @param string $codeColumn 商品表分类码列（默认 p.cate_code）
     */
    public static function applyToQuery($q, array $filter, string $idColumn = 'p.cate_id', string $codeColumn = 'p.cate_code'): void
    {
        if (!empty($filter['ids'])) {
            $ids = !empty($filter['with_children']) ? self::expandIds($filter['ids']) : array_values(array_unique($filter['ids']));
            $q->whereIn($idColumn, $ids ?: [-1]);
        }
        if (!empty($filter['codes'])) {
            $codes = !empty($filter['with_children']) ? self::expandCodes($filter['codes']) : array_values(array_unique($filter['codes']));
            $q->whereIn($codeColumn, $codes ?: ['__none__']);
        }
    }

    /** @return array{0:int,1:?array} */
    private static function parseId($raw, string $field): array
    {
        $s = trim((string)$raw);
        if (!preg_match('/^\d{1,10}$/', $s) || (int)$s <= 0) {
            return [0, self::paramError($field, $field . ' 需为正整数分类 ID')];
        }
        return [(int)$s, null];
    }

    /** @return array{0:array<int>,1:?array} */
    private static function parseIdList($raw, string $field): array
    {
        $tokens = self::splitList($raw);
        if ($tokens === null) {
            return [[], self::paramError($field, $field . ' 需为逗号分隔的分类 ID（如 1,2,3）或数组')];
        }
        $out = [];
        foreach ($tokens as $t) {
            [$v, $err] = self::parseId($t, $field);
            if ($err !== null) {
                return [[], $err];
            }
            $out[] = $v;
        }
        $out = array_values(array_unique($out));
        if (count($out) > self::MAX_FILTER_IDS) {
            return [[], self::paramError($field, '分类最多选 ' . self::MAX_FILTER_IDS . ' 个')];
        }
        return [$out, null];
    }

    /** @return array{0:string,1:?array} */
    private static function parseCode($raw, string $field): array
    {
        $s = trim((string)$raw);
        if (!preg_match('/^\d{2,8}$/', $s)) {
            return ['', self::paramError($field, $field . ' 需为 2–8 位数字分类码（如 11 或 1101）')];
        }
        return [$s, null];
    }

    /** @return array{0:array<string>,1:?array} */
    private static function parseCodeList($raw, string $field): array
    {
        $tokens = self::splitList($raw);
        if ($tokens === null) {
            return [[], self::paramError($field, $field . ' 需为逗号分隔的分类码（如 11,12）或数组')];
        }
        $out = [];
        foreach ($tokens as $t) {
            [$v, $err] = self::parseCode($t, $field);
            if ($err !== null) {
                return [[], $err];
            }
            $out[] = $v;
        }
        $out = array_values(array_unique($out));
        if (count($out) > self::MAX_FILTER_IDS) {
            return [[], self::paramError($field, '分类码最多选 ' . self::MAX_FILTER_IDS . ' 个')];
        }
        return [$out, null];
    }

    /** 逗号分隔串 / 数组 → token 数组；null/空串 → []；非法类型 → null */
    private static function splitList($raw): ?array
    {
        if ($raw === null) {
            return [];
        }
        if (is_array($raw)) {
            $tokens = [];
            foreach ($raw as $one) {
                $tokens[] = trim((string)$one);
            }
        } else {
            $s = trim((string)$raw);
            if ($s === '') {
                return [];
            }
            $tokens = explode(',', $s);
        }
        $out = [];
        foreach ($tokens as $t) {
            $t = trim((string)$t);
            if ($t === '') {
                continue;
            }
            $out[] = $t;
        }
        return $out;
    }

    private static function paramError(string $field, string $message): array
    {
        return [
            'http' => 400,
            'code' => 'PARAM_INVALID',
            'message' => $message,
            'data' => ['field' => $field],
        ];
    }

    // ==================================================================
    // 2) 后代展开（父级 → 自身 + 全部后代）
    // ==================================================================

    /** cate_id 集合 → 含全部后代的 id 集合（1 次查树 + 内存展开；单请求缓存） */
    public static function expandIds(array $ids): array
    {
        $adj = self::idAdjacency();
        return self::walkDown($ids, $adj);
    }

    /** cate_code 集合 → 含全部后代的 code 集合 */
    public static function expandCodes(array $codes): array
    {
        $adj = self::codeAdjacency();
        return self::walkDown($codes, $adj);
    }

    /**
     * @return array<int,array<int>> pid => [child id]
     * 注意：**不做静态缓存**。生产是 Swoole 常驻进程，静态属性跨请求存活，分类增删后不会失效
     * → 会用旧树展开（新分类的子类筛不到）。这里每次现查（1 次，86 行）换正确性。
     */
    private static function idAdjacency(): array
    {
        $rows = Db::name(self::TABLE_TREE)->where('is_del', 0)
            ->field('store_category_id,pid')->select()->toArray();
        $adj = [];
        foreach ($rows as $r) {
            $adj[(int)$r['pid']][] = (int)$r['store_category_id'];
        }
        return $adj;
    }

    /** @return array<string,array<string>> parent_code => [code] */
    private static function codeAdjacency(): array
    {
        $rows = Db::table(self::TABLE_CODE)->field('code,parent_code')->select()->toArray();
        $adj = [];
        foreach ($rows as $r) {
            $adj[(string)$r['parent_code']][] = (string)$r['code'];
        }
        return $adj;
    }

    /** 邻接表向下展开：返回「自身 + 后代」（BFS，带去重与层数上限防环） */
    private static function walkDown(array $seeds, array $adj): array
    {
        $seen = [];
        $frontier = [];
        foreach ($seeds as $one) {
            $key = is_int($one) ? (int)$one : (string)$one;
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $frontier[] = $key;
            }
        }
        for ($depth = 0; $depth < self::MAX_DEPTH && $frontier; $depth++) {
            $next = [];
            foreach ($frontier as $parent) {
                foreach ($adj[$parent] ?? [] as $child) {
                    if (!isset($seen[$child])) {
                        $seen[$child] = true;
                        $next[] = $child;
                    }
                }
            }
            $frontier = $next;
        }
        return array_keys($seen);
    }

    // ==================================================================
    // 3) 分类树 + 件数（一条聚合 SQL 出全树，父类 = 自身 + 全部后代）
    // ==================================================================

    /**
     * scope 归一（分类树 scope 与列表页签同源）。
     * @return array{0:string,1:?array} [scope, error]
     */
    public static function normalizeScope($raw, string $default = 'all'): array
    {
        $s = strtolower(trim((string)($raw ?? '')));
        if ($s === '') {
            $s = $default;
        }
        $s = V6ProductCaliber::normalizeScopeValue($s);
        if (!in_array($s, V6ProductCaliber::SCOPES, true)) {
            return ['', [
                'http' => 400,
                'code' => 'PARAM_INVALID',
                'message' => 'scope 仅支持 ' . implode(' / ', V6ProductCaliber::SCOPES),
                'data' => ['field' => 'scope', 'accepted' => V6ProductCaliber::SCOPES],
            ]];
        }
        return [$s, null];
    }

    /**
     * 平台分类树（eb_store_category，cate_id 真源）+ 件数。
     * @param array $opt mer_id(分类归属,默认0平台) / count_mer_id(件数按商户过滤,0=全部商户) /
     *                   scope(all|on_sale|pending|draft|rejected|approved) / with_count(bool) /
     *                   keyword / is_show / pid
     * @return array{list:array,tree:array,total:?int,uncategorized:?int,scope:string,with_count:bool,source:string,as_of:string}
     */
    public static function platformTree(array $opt): array
    {
        $merId = (int)($opt['mer_id'] ?? 0);
        $countMerId = (int)($opt['count_mer_id'] ?? 0);
        $withCount = (bool)($opt['with_count'] ?? true);
        [$scope, $scopeErr] = self::normalizeScope($opt['scope'] ?? 'all');
        if ($scopeErr !== null) {
            throw new \InvalidArgumentException($scopeErr['message']);
        }

        $q = Db::name(self::TABLE_TREE)->where('mer_id', $merId)->where('is_del', 0);
        $keyword = trim((string)($opt['keyword'] ?? ''));
        if ($keyword !== '') {
            $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], $keyword) . '%';
            $q->whereLike('cate_name', $kw);
        }
        if (isset($opt['is_show']) && $opt['is_show'] !== '' && $opt['is_show'] !== null) {
            $q->where('is_show', (int)$opt['is_show']);
        }
        // 2026-12-23 B1：上下架多选（status[]=0,1 → is_show IN）
        $isShowIn = array_values(array_unique(array_filter(array_map('intval', (array)($opt['is_show_in'] ?? [])), static function ($v) {
            return $v === 0 || $v === 1;
        })));
        if ($isShowIn) {
            $q->whereIn('is_show', $isShowIn);
        }
        if (isset($opt['pid']) && $opt['pid'] !== '' && $opt['pid'] !== null) {
            $q->where('pid', (int)$opt['pid']);
        }
        // 2026-12-23 B1：指定分类节点（cate_id / cate_ids）——只出这些节点本身，不展开子树
        $cateIn = array_values(array_unique(array_filter(array_map('intval', (array)($opt['cate_ids'] ?? [])), static function ($v) {
            return $v > 0;
        })));
        if ($cateIn) {
            $q->whereIn('store_category_id', $cateIn);
        }
        // 2026-12-23 B1：显式排序（白名单列）。默认仍是「层级 → 排序号 → id」，因为树要按层级读；
        //   自定义排序只影响同层内的兄弟顺序（nest() 按 pid 归组，与顺序无关，不会把节点挂错层）。
        $sortField = (string)($opt['sort_field'] ?? '');
        $sortDir = strtolower((string)($opt['sort_dir'] ?? 'asc')) === 'asc' ? 'asc' : 'desc';
        $sortCol = self::TREE_SORT[$sortField] ?? '';
        $q->field('store_category_id,pid,cate_name,path,sort,is_show,level,mer_id,create_time');
        if ($sortCol === '') {
            $q->order('level', 'asc')->order('sort', 'asc')->order('store_category_id', 'asc');
        } else {
            $q->order($sortCol, $sortDir)->order('store_category_id', 'asc');
        }
        $rows = $q->limit(self::MAX_NODES)->select()->toArray();

        $selfCounts = [];
        $subtreeCounts = [];
        $total = null;
        $uncategorized = null;
        // 关键词/上下架/父级 是「过滤这棵树」的条件：过滤后 total/uncategorized 不再代表全量，
        // 宁可给 null（前端显示「—」）也不给一个会被误读成总量的数字。
        $treeFiltered = ($keyword !== ''
            || (isset($opt['is_show']) && $opt['is_show'] !== '' && $opt['is_show'] !== null)
            || $isShowIn !== []
            || $cateIn !== []
            || (isset($opt['pid']) && $opt['pid'] !== '' && $opt['pid'] !== null));
        if ($withCount && $rows) {
            $agg = self::platformAggregate($countMerId);
            [$selfCounts, $totals] = self::mapAggregate($agg);
            $nodeIds = [];
            foreach ($rows as $r) {
                $nodeIds[(string)(int)$r['store_category_id']] = true;
            }
            $subtreeCounts = self::subtreeSums($rows, 'store_category_id', 'pid', $selfCounts);
            if (!$treeFiltered) {
                $total = isset($totals[V6ProductCaliber::SCOPE_AGG[$scope]]) ? (int)$totals[V6ProductCaliber::SCOPE_AGG[$scope]] : 0;
                // 待归类：不在本树节点上的商品（cate_id=0 / 树被删 / 越权商户分类等）
                $aggKey = V6ProductCaliber::SCOPE_AGG[$scope];
                $unc = 0;
                foreach ($agg as $r) {
                    if (!isset($nodeIds[(string)(int)$r['k']])) {
                        $unc += (int)($r[$aggKey] ?? 0);
                    }
                }
                $uncategorized = $unc;
            }
        }

        $list = [];
        foreach ($rows as $r) {
            $cid = (int)$r['store_category_id'];
            $key = (string)$cid;
            $self = $selfCounts[$key] ?? [];
            $sub = $subtreeCounts[$key] ?? [];
            $aggKey = V6ProductCaliber::SCOPE_AGG[$scope];
            $selfCount = $withCount ? (int)($self[$aggKey] ?? 0) : null;
            $subCount = $withCount ? (int)($sub[$aggKey] ?? 0) : null;
            $list[] = [
                'cate_id' => $cid,
                'id' => $cid,
                'pid' => (int)$r['pid'],
                'cate_name' => (string)$r['cate_name'],
                'name' => (string)$r['cate_name'],
                'path' => (string)$r['path'],
                'level' => (int)$r['level'],
                'sort' => (int)$r['sort'],
                'is_show' => (int)$r['is_show'],
                'mer_id' => (int)$r['mer_id'],
                'create_time' => (string)($r['create_time'] ?? '') ?: null,
                // 2026-12-21 老板口径：product_count = 含子类件数（父类 = 自己 + 全部后代）
                'product_count' => $subCount,
                'self_count' => $selfCount,
                'subtree_count' => $subCount,
                'all_self_count' => $withCount ? (int)($self['c_all'] ?? 0) : null,
                'all_subtree_count' => $withCount ? (int)($sub['c_all'] ?? 0) : null,
            ];
        }

        return [
            'list' => $list,
            'tree' => self::nest($list, 'cate_id', 'pid'),
            'total' => $total,
            'uncategorized' => $uncategorized,
            'scope' => $scope,
            'with_count' => $withCount,
            'source' => 'eb_store_category（平台分类树 mer_id=' . $merId . '）',
            'as_of' => V6Support::nowString(),
        ];
    }

    /**
     * 采购分类码树（msd_cate_def，cate_code 真源）+ 件数（审核台用；必须有 ext 行才进审核口径）。
     * @param array $opt scope / with_count / apply(callable(Query):void 额外商品过滤，如商户/关键词/日期)
     * @return array{list:array,tree:array,total:?int,uncategorized:?int,scope:string,with_count:bool,source:string,as_of:string}
     */
    public static function codeTree(array $opt): array
    {
        $withCount = (bool)($opt['with_count'] ?? true);
        [$scope, $scopeErr] = self::normalizeScope($opt['scope'] ?? 'all');
        if ($scopeErr !== null) {
            throw new \InvalidArgumentException($scopeErr['message']);
        }

        $rows = Db::table(self::TABLE_CODE)
            ->field('code,parent_code,name,icon,tier,group_key,sort,status,is_nav')
            ->order('tier', 'asc')->order('sort', 'asc')->order('code', 'asc')
            ->limit(self::MAX_NODES)
            ->select()->toArray();

        $selfCounts = [];
        $subtreeCounts = [];
        $total = null;
        $uncategorized = null;
        if ($withCount && $rows) {
            $q = Db::name('store_product')->alias('p')
                ->join('meishida_product_ext e', 'e.product_id = p.product_id')
                ->where('p.is_del', 0);
            if (isset($opt['apply']) && is_callable($opt['apply'])) {
                ($opt['apply'])($q);
            }
            $agg = $q->field('p.cate_code AS k, ' . V6ProductCaliber::aggFields('p', 'e'))
                ->group('p.cate_code')->select()->toArray();
            [$selfCounts, $totals] = self::mapAggregate($agg);
            $nodeCodes = [];
            foreach ($rows as $r) {
                $nodeCodes[(string)$r['code']] = true;
            }
            $subtreeCounts = self::subtreeSums($rows, 'code', 'parent_code', $selfCounts);
            $aggKey = V6ProductCaliber::SCOPE_AGG[$scope];
            $total = isset($totals[$aggKey]) ? (int)$totals[$aggKey] : 0;
            $unc = 0;
            foreach ($agg as $r) {
                if (!isset($nodeCodes[(string)$r['k']])) {
                    $unc += (int)($r[$aggKey] ?? 0);
                }
            }
            $uncategorized = $unc;
        }

        $list = [];
        foreach ($rows as $r) {
            $code = (string)$r['code'];
            $self = $selfCounts[$code] ?? [];
            $sub = $subtreeCounts[$code] ?? [];
            $aggKey = V6ProductCaliber::SCOPE_AGG[$scope];
            $selfCount = $withCount ? (int)($self[$aggKey] ?? 0) : null;
            $subCount = $withCount ? (int)($sub[$aggKey] ?? 0) : null;
            $list[] = [
                'code' => $code,
                'id' => $code,
                'parent_code' => (string)$r['parent_code'],
                'pid' => (string)$r['parent_code'],
                'name' => (string)$r['name'],
                'cate_name' => (string)$r['name'],
                'tier' => (int)$r['tier'],
                'level' => (int)$r['tier'],
                'group_key' => (string)$r['group_key'],
                'sort' => (int)$r['sort'],
                'status' => (int)$r['status'],
                'is_nav' => (int)$r['is_nav'],
                'icon' => (string)($r['icon'] ?? '') ?: null,
                'product_count' => $subCount,
                'self_count' => $selfCount,
                'subtree_count' => $subCount,
                'all_self_count' => $withCount ? (int)($self['c_all'] ?? 0) : null,
                'all_subtree_count' => $withCount ? (int)($sub['c_all'] ?? 0) : null,
            ];
        }

        return [
            'list' => $list,
            'tree' => self::nest($list, 'code', 'parent_code'),
            'total' => $total,
            'uncategorized' => $uncategorized,
            'scope' => $scope,
            'with_count' => $withCount,
            'source' => 'msd_cate_def（采购分类码树）',
            'as_of' => V6Support::nowString(),
        ];
    }

    /**
     * 平台商品列表 · 分类筛选 v3 树（msd_cate_def，2026-12-24 新增）
     * ------------------------------------------------------------------
     * 与审核台 codeTree() 的差异（两处，别混用）：
     *   ① 只取 tier=1/2（15 个一级，含兜底 99 其他/待归类 + 各自二级），不下发三级；
     *   ② 件数口径 = eb_store_product 未删（is_del=0）全量，**不 INNER JOIN ext**
     *      （现网有 1 件未删商品没有 ext 行，审核台内连接口径会漏成 606）；
     *      不按审核 scope 裁剪。product_count = 自身 + 全部后代，self_count = 仅本级。
     *
     * @param array $opt 预留（当前无参数）
     * @return array{list:array,tree:array,tier1_count:int,tier2_count:int,total_products:int,counted_products:int,uncoded_products:int,source:string,as_of:string}
     */
    public static function platformCodeTree(array $opt = []): array
    {
        $rows = Db::table(self::TABLE_CODE)
            ->field('code,parent_code,name,icon,tier,group_key,sort,status,is_nav')
            ->whereIn('tier', [1, 2])
            ->order('tier', 'asc')->order('sort', 'asc')->order('code', 'asc')
            ->limit(self::MAX_NODES)
            ->select()->toArray();

        $agg = Db::name('store_product')
            ->where('is_del', 0)
            ->field('cate_code AS k, COUNT(*) AS c')
            ->group('cate_code')
            ->select()->toArray();
        $selfCounts = [];
        $totalProducts = 0;
        foreach ($agg as $a) {
            $n = (int)$a['c'];
            $selfCounts[(string)$a['k']] = $n;
            $totalProducts += $n;
        }
        $nodeCodes = [];
        $selfMap = [];
        foreach ($rows as $r) {
            $nodeCodes[(string)$r['code']] = true;
        }
        foreach ($selfCounts as $k => $n) {
            if (isset($nodeCodes[$k])) {
                $selfMap[$k] = ['c_all' => $n];
            }
        }
        $subtree = self::subtreeSums($rows, 'code', 'parent_code', $selfMap);

        $list = [];
        $tier1 = [];
        $byParent = [];
        $counted = 0;
        foreach ($rows as $r) {
            $code = (string)$r['code'];
            $selfCount = (int)($selfCounts[$code] ?? 0);
            $counted += $selfCount;
            $node = [
                'code' => $code,
                'name' => (string)$r['name'],
                'parent_code' => (string)$r['parent_code'],
                'tier' => (int)$r['tier'],
                'sort' => (int)$r['sort'],
                'status' => (int)$r['status'],
                'is_nav' => (int)$r['is_nav'],
                'group_key' => (string)$r['group_key'],
                'self_count' => $selfCount,
                'product_count' => (int)($subtree[$code]['c_all'] ?? $selfCount),
            ];
            $list[] = $node;
            if ($node['tier'] === 1) {
                $tier1[] = $node;
            } else {
                $byParent[$node['parent_code']][] = $node;
            }
        }
        $tree = [];
        foreach ($tier1 as $n) {
            $n['children'] = $byParent[$n['code']] ?? [];
            $tree[] = $n;
        }
        return [
            'list' => $list,
            'tree' => $tree,
            'tier1_count' => count($tier1),
            'tier2_count' => count($rows) - count($tier1),
            'total_products' => $totalProducts,
            'counted_products' => $counted,
            'uncoded_products' => $totalProducts - $counted,
            'source' => 'msd_cate_def（v3 分类码树 tier1+tier2）+ eb_store_product.cate_code（is_del=0）',
            'as_of' => V6Support::nowString(),
        ];
    }

    // ==================================================================
    // 内部：聚合 / 汇总 / 建树
    // ==================================================================

    /** 一次 GROUP BY cate_id 出「本级」全部 scope 件数（平台分类树） */
    private static function platformAggregate(int $countMerId): array
    {
        $q = Db::name('store_product')->alias('p')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0);
        if ($countMerId > 0) {
            $q->where('p.mer_id', $countMerId);
        }
        return $q->field('p.cate_id AS k, ' . V6ProductCaliber::aggFields('p', 'e'))
            ->group('p.cate_id')->select()->toArray();
    }

    /**
     * 聚合行 → [key => [aggKey=>int]], [aggKey=>total]
     * @return array{0:array,1:array}
     */
    private static function mapAggregate(array $agg): array
    {
        $self = [];
        $totals = [];
        foreach (V6ProductCaliber::SCOPE_AGG as $aggKey) {
            $totals[$aggKey] = 0;
        }
        foreach ($agg as $r) {
            $k = (string)$r['k'];
            $self[$k] = [];
            foreach (V6ProductCaliber::SCOPE_AGG as $aggKey) {
                $v = (int)($r[$aggKey] ?? 0);
                $self[$k][$aggKey] = $v;
                $totals[$aggKey] += $v;
            }
        }
        return [$self, $totals];
    }

    /**
     * 「本级 → 含子类」汇总：父类 = 自己 + 全部后代（内存递归，节点数 ≤ 2000）。
     * @param array  $rows    分类节点行
     * @param string $idKey   节点 id 字段（id 树=store_category_id，码树=code）
     * @param string $pidKey  父级字段（id 树=pid，码树=parent_code）
     * @param array  $selfMap key => [aggKey=>int]
     * @return array key => [aggKey=>int]
     */
    private static function subtreeSums(array $rows, string $idKey, string $pidKey, array $selfMap): array
    {
        $children = [];
        $ids = [];
        foreach ($rows as $r) {
            $id = (string)$r[$idKey];
            $pid = (string)$r[$pidKey];
            $ids[$id] = true;
            $children[$pid][] = $id;
        }
        $memo = [];
        $walk = function (string $id) use (&$walk, &$memo, $children, $selfMap) {
            if (isset($memo[$id])) {
                return $memo[$id];
            }
            $sum = [];
            $self = $selfMap[$id] ?? [];
            foreach (V6ProductCaliber::SCOPE_AGG as $aggKey) {
                $sum[$aggKey] = (int)($self[$aggKey] ?? 0);
            }
            foreach ($children[$id] ?? [] as $child) {
                $cs = $walk($child);
                foreach ($sum as $aggKey => $v) {
                    $sum[$aggKey] = $v + (int)($cs[$aggKey] ?? 0);
                }
            }
            $memo[$id] = $sum;
            return $sum;
        };
        $out = [];
        foreach (array_keys($ids) as $id) {
            $out[(string)$id] = $walk((string)$id);
        }
        return $out;
    }

    /** 平铺 → 树（父不在结果集时提到顶层，不丢节点；与旧 V6CategoryService::buildTree 行为一致） */
    private static function nest(array $flat, string $idKey, string $pidKey): array
    {
        $byParent = [];
        foreach ($flat as $one) {
            $one['children'] = [];
            $byParent[(string)$one[$pidKey]][] = $one;
        }
        $ids = [];
        foreach ($flat as $one) {
            $ids[(string)$one[$idKey]] = true;
        }
        $build = function (string $pid) use (&$build, $byParent, $idKey) {
            $out = [];
            foreach ($byParent[$pid] ?? [] as $node) {
                $node['children'] = $build((string)$node[$idKey]);
                $out[] = $node;
            }
            return $out;
        };
        $roots = [];
        foreach ($byParent as $pid => $nodes) {
            $pid = (string)$pid;
            if ($pid !== '' && $pid !== '0' && isset($ids[$pid])) {
                continue; // 有父节点的走递归，不重复挂到顶层
            }
            foreach ($nodes as $node) {
                $node['children'] = $build((string)$node[$idKey]);
                $roots[] = $node;
            }
        }
        return $roots;
    }
}
