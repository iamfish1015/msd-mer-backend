<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核 AI 助手 · 按商户×issue 聚合（BE-1 · 2026-12-20）
// +----------------------------------------------------------------------
// | 入口：aggregate($params)
// | 用途：给平台审核工作台列表用 —— 一行一个商户，带该商户待审商品数、
// |       issue 分布（code → 命中商品数）、可批量动作（reject / autofill / greenpass）。
// | 口径：
// |   · 默认只看待审（eb_meishida_product_ext.audit_status=1，is_del=0）；
// |     status=all 时看全部未删商品（含草稿/驳回/通过）；
// |   · 检测与单商品接口**同一套规则**（AuditIssueDetectService::detectMany），
// |     保证「列表数字 = 点进详情看到的条数」；因此单次最多算 MAX_BATCH 件，
// |     超出的部分用 truncated 明示（不静默截断）。
// |   · can_batch：reject=有商品命中问题即可批量驳回；autofill=存在 B 类可代填问题；
// |     greenpass=存在「只有 A 类问题」的商品（开关是否开启另由前端判断，返回 greenpass_switch_on）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\audit;

use think\facade\Db;

class AuditAggregateService
{
    const MAX_PRODUCTS = 200;

    /** @var AuditIssueDetectService */
    private $detect;
    /** @var AuditIssueDictService */
    private $dict;

    public function __construct(?AuditIssueDetectService $detect = null, ?AuditIssueDictService $dict = null)
    {
        $this->dict = $dict ?: new AuditIssueDictService();
        $this->detect = $detect ?: new AuditIssueDetectService($this->dict);
    }

    /**
     * @param array $params page/pageSize/status(pending|all)/mer_id/keyword/min_count/only_issue
     * @return array
     */
    public function aggregate(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $size = (int)($params['pageSize'] ?? 20);
        if ($size < 1) $size = 20;
        if ($size > 100) $size = 100;
        $status = (string)($params['status'] ?? 'pending');
        $merId = (int)($params['mer_id'] ?? 0);
        $keyword = trim((string)($params['keyword'] ?? ''));
        $onlyIssue = strtoupper(trim((string)($params['only_issue'] ?? '')));

        // ---- 1) 取候选商品（分页必须先算 issue，故按产品维度算完再按商户聚合） ----
        $q = Db::name('store_product')->alias('p')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0);
        if ($status === 'pending') {
            $q->where('e.audit_status', 1);
        }
        if ($merId > 0) $q->where('p.mer_id', $merId);
        if ($keyword !== '') $q->whereLike('p.store_name', '%' . $keyword . '%');
        $totalProducts = (int)(clone $q)->count();
        $rows = $q->field('p.product_id,p.mer_id,p.store_name')
            ->order('p.product_id desc')->limit(self::MAX_PRODUCTS)->select()->toArray();

        $ids = array_map(static function ($r) {
            return (int)$r['product_id'];
        }, $rows);
        $byProduct = [];
        if ($ids) {
            $res = $this->detect->detectMany($ids, ['ai' => false]);
            $byProduct = (array)($res['list'] ?? []);
        }

        // ---- 2) 按商户聚合 ----
        $merMap = [];
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $mid = (int)$r['mer_id'];
            $det = $byProduct[$pid] ?? null;
            if ($det === null) continue;
            if (!isset($merMap[$mid])) {
                $merMap[$mid] = [
                    'mer_id' => $mid,
                    'mer_name' => '',
                    'count' => 0,
                    'issues' => [],
                    'product_ids' => [],
                    'b_fillable_products' => 0,
                    'greenpass_products' => 0,
                    'reject_products' => 0,
                ];
            }
            $merMap[$mid]['count']++;
            $merMap[$mid]['product_ids'][] = $pid;
            $levelCount = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
            $hasB = false;
            foreach ((array)$det['issues'] as $issue) {
                $code = (string)$issue['code'];
                if ($onlyIssue !== '' && $code !== $onlyIssue) continue;
                $merMap[$mid]['issues'][$code] = ($merMap[$mid]['issues'][$code] ?? 0) + 1;
                if (isset($levelCount[(string)$issue['level']])) $levelCount[(string)$issue['level']]++;
                if ((int)($issue['fillable'] ?? 0) === 1) $hasB = true;
            }
            if ($hasB) $merMap[$mid]['b_fillable_products']++;
            if (!empty($det['issues'])) $merMap[$mid]['reject_products']++;
            // 「只有 A 类」= 有 issue 且无 B/C/D
            if (!empty($det['issues']) && $levelCount['B'] + $levelCount['C'] + $levelCount['D'] === 0) {
                $merMap[$mid]['greenpass_products']++;
            }
        }

        // ---- 3) 商户名（批量） ----
        $merIds = array_keys($merMap);
        if ($merIds) {
            try {
                $names = Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id');
                foreach ($merMap as $mid => $one) {
                    $merMap[$mid]['mer_name'] = (string)($names[$mid] ?? '');
                }
            } catch (\Throwable $e) {
            }
        }

        // ---- 4) 输出整形 + 过滤 + 排序 ----
        $minCount = (int)($params['min_count'] ?? 0);
        $list = [];
        foreach ($merMap as $mid => $one) {
            $issues = [];
            foreach ($one['issues'] as $code => $cnt) {
                $meta = $this->dict->get((string)$code);
                $issues[] = [
                    'code' => $code,
                    'name' => $meta ? (string)$meta['name'] : '',
                    'level' => $meta ? (string)$meta['level'] : '',
                    'count' => (int)$cnt,
                ];
            }
            usort($issues, static function ($a, $b) {
                if ($a['count'] !== $b['count']) return $b['count'] - $a['count'];
                return strcmp((string)$a['code'], (string)$b['code']);
            });
            if ($minCount > 0 && $one['count'] < $minCount) continue;
            if ($onlyIssue !== '' && !$issues) continue;
            $can = [];
            if ($one['reject_products'] > 0) $can[] = 'reject';
            if ($one['b_fillable_products'] > 0) $can[] = 'autofill';
            if ($one['greenpass_products'] > 0) $can[] = 'greenpass';
            $list[] = [
                'mer_id' => (int)$mid,
                'mer_name' => $one['mer_name'],
                'count' => (int)$one['count'],
                'issues' => $issues,
                'can_batch' => $can,
                'reject_count' => (int)$one['reject_products'],
                'autofill_count' => (int)$one['b_fillable_products'],
                'greenpass_count' => (int)$one['greenpass_products'],
                'product_ids' => array_slice($one['product_ids'], 0, 50),
            ];
        }
        usort($list, static function ($a, $b) {
            if ($a['count'] !== $b['count']) return $b['count'] - $a['count'];
            return $a['mer_id'] - $b['mer_id'];
        });
        $totalMerchants = count($list);
        $offset = ($page - 1) * $size;
        $paged = array_slice($list, $offset, $size);

        // ---- 5) 汇总 ----
        $summary = [
            'products' => $totalProducts,
            'products_scanned' => count($ids),
            'merchants' => $totalMerchants,
            'greenpass_eligible_products' => array_sum(array_map(static function ($m) {
                return (int)$m['greenpass_count'];
            }, $list)),
            'autofillable_products' => array_sum(array_map(static function ($m) {
                return (int)$m['autofill_count'];
            }, $list)),
        ];
        $dictHits = [];
        foreach ($list as $m) {
            foreach ($m['issues'] as $i) {
                $dictHits[$i['code']] = ($dictHits[$i['code']] ?? 0) + (int)$i['count'];
            }
        }
        arsort($dictHits);

        return [
            'list' => $paged,
            'total' => $totalMerchants,
            'page' => $page,
            'pageSize' => $size,
            'summary' => $summary,
            'issue_totals' => $dictHits,
            'truncated' => $totalProducts > count($ids),
            'greenpass_switch_on' => AuditSupport::switchOn(AuditSupport::SW_GREENPASS, '0'),
            'caliber' => [
                'scope' => $status === 'pending' ? 'eb_meishida_product_ext.audit_status=1 且 is_del=0' : '全部未删商品',
                'max_products_per_call' => self::MAX_PRODUCTS,
                'count' => 'count=该商户候选商品数；issues[].count=命中该 code 的商品数（同一商品多条不同码各计 1）',
            ],
        ];
    }
}
