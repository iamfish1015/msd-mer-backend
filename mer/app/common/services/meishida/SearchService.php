<?php
// +----------------------------------------------------------------------
// | 每食达 V5.16 · 全局搜索 · 编排服务
// | 两端唯一入口：SearchService::search($side, $q, $types, $limit, $merId)
// | 返回：{orders,products,merchants,buyers,batches,applies,meta}
// | 约束：商户端 mer_id 强制来自登录态；平台端 mer_id=0（不限商户）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\SearchRepository;

class SearchService
{
    /** @var SearchRepository */
    protected $repo;

    public function __construct($repo = null)
    {
        $this->repo = $repo instanceof SearchRepository ? $repo : new SearchRepository();
    }

    /** 平台端快捷入口 */
    public function platform($q, $types = '', $limit = null): array
    {
        return $this->search('platform', $q, $types, $limit, 0);
    }

    /** 商户端快捷入口（merId 必须来自登录态） */
    public function merchant($q, $types = '', $limit = null, int $merId = 0): array
    {
        return $this->search('merchant', $q, $types, $limit, $merId);
    }

    /**
     * 统一搜索。
     *
     * @param string $side 'platform' | 'merchant'
     * @param string $q 搜索词
     * @param string $types 逗号分隔类型，空=该端全部
     * @param mixed $limit 单类型条数（默认 5，最大 20）
     * @param int $merId 商户端作用域；平台端固定 0
     */
    public function search(string $side, $q, $types = '', $limit = null, int $merId = 0): array
    {
        $started = self::nowMs();
        $side = $side === 'merchant' ? 'merchant' : 'platform';
        $q = SearchRecognizer::normalize($q);
        $limit = SearchRecognizer::clampLimit($limit);

        $allowed = SearchRecognizer::typesForSide($side);
        $picked = SearchRecognizer::parseTypes($types, $side);
        $explicitTypes = trim((string)$types) !== '';
        $mode = SearchRecognizer::mode($q);

        $groups = array_fill_keys($allowed, []);
        $meta = [
            'q'         => $q,
            'side'      => $side,
            'mode'      => $mode,
            'types'     => $picked,
            'limit'     => $limit,
            'mer_id'    => $side === 'merchant' ? $merId : 0,
            'took_ms'   => 0.0,
            'truncated' => false,
            'error'     => '',
        ];

        // 越权兜底：商户端拿不到 mer_id（中间件异常/未登录）时宁可返回空，也绝不按全平台查
        if ($side === 'merchant' && $merId <= 0) {
            $meta['error'] = 'mer_scope_missing';
            $meta['took_ms'] = self::round(self::nowMs() - $started);
            $groups['meta'] = $meta;
            return $groups;
        }

        if ($mode === 'too_short') {
            $meta['error'] = 'q_too_short';
            $meta['took_ms'] = self::round(self::nowMs() - $started);
            $groups['meta'] = $meta;
            return $groups;
        }

        $budget = self::budgetMs();
        $midword = self::envFlag('MSD_SEARCH_MIDWORD', false);

        foreach ($picked as $type) {
            // 时间预算保护：超预算直接停掉剩余类型，返回已拿到的部分
            if (self::nowMs() - $started > $budget) {
                $meta['truncated'] = true;
                break;
            }
            // 尾号只在「显式选择该类型」时开放（买家/商户）
            $tailOk = ($type === 'buyers' || $type === 'merchants')
                && $mode === 'tail'
                && $explicitTypes
                && in_array($type, $picked, true);

            $filters = SearchRecognizer::filters($q, $mode, [
                'tail_ok' => $tailOk,
                'mer_id'  => $side === 'merchant' ? $merId : 0,
                'limit'   => $limit,
                'midword' => $midword,
            ]);

            $rows = $this->repo->searchType($type, $filters);
            $items = [];
            foreach ($rows as $row) {
                $items[] = SearchFormatter::make($type, $row, $side);
            }
            $groups[$type] = $items;
        }

        $meta['took_ms'] = self::round(self::nowMs() - $started);
        $groups['meta'] = $meta;
        return $groups;
    }

    // ------------------------------------------------------------------
    // 环境与时间工具
    // ------------------------------------------------------------------

    protected static function nowMs(): float
    {
        return function_exists('hrtime') ? hrtime(true) / 1e6 : microtime(true) * 1000;
    }

    protected static function round(float $ms): float
    {
        return round($ms, 2);
    }

    protected static function budgetMs(): float
    {
        $v = function_exists('env') ? env('MSD_SEARCH_BUDGET_MS', 280) : 280;
        $v = (float)$v;
        return $v > 0 ? $v : 280.0;
    }

    protected static function envFlag(string $key, bool $default): bool
    {
        if (!function_exists('env')) {
            return $default;
        }
        $v = env($key, $default ? '1' : '0');
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower(trim((string)$v)), ['1', 'true', 'on', 'yes'], true);
    }
}
