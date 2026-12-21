<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 客户列表只读仓储（GET /m6/api/customer/list 的数据层）
// +----------------------------------------------------------------------
// | 口径（与 V6M6Caliber 头注释一一对应，老板 2026-12-18 已拍板）：
// |   应收 = 已发货(status IN (1,2,3)) 且 未结算(order_profit.status<>2/无快照) 的 pay_price 合计
// |   已收 = 已发货 且 已结算(order_profit.status=2) 的 pay_price 合计
// |   逾期 = 应收中 verify_time(订单完成，起算点) 距今 > 账期(默认 18 天) 的部分
// |   累计应付 = 该客户全部有效已支付订单 pay_price 合计（含未发货）
// |   金额一律「整数分」计算，出参同时给 *_cents 与两位小数字符串；禁止浮点/0 兜底。
// | 隔离：WHERE o.mer_id = :mer（mer 只由会话注入），本类不接受任何"另一个商户"参数。
// | 查询次数封顶（无 N+1）：① 聚合分页 ② 总数 ③ 汇总 ④ 客户资料 ⑤ 最近一单联系人/手机
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida\v6m6;

use app\common\services\meishida\v6m6\V6M6Caliber;
use think\facade\Db;

class MerchantCustomerListRepository
{
    /** sort 白名单：入参值 => 聚合列（只允许聚合别名，防注入） */
    private const SORTABLE = [
        'last_order_at' => 'last_order_at',
        'first_order_at' => 'first_order_at',
        'total_payable' => 'total_payable_cents',
        'receivable' => 'receivable_cents',
        'received' => 'received_cents',
        'overdue_amount' => 'overdue_cents',
        'overdue_days' => 'overdue_days',
        'order_count' => 'order_count',
        'customer_id' => 'customer_id',
    ];

    /** tab 白名单：客户页页签（不传=全部） */
    private const TAB_HAVING = [
        'receivable' => 'receivable_cents > 0',
        'overdue' => 'overdue_cents > 0',
    ];

    /**
     * @param int   $merId 会话商户
     * @param array $params keyword/page/pageSize/sort/order/tab
     * @return array{list:array,total:?int,page:int,pageSize:int,summary:?array,caliber:array,degraded:array}
     */
    public function paginate(int $merId, array $params): array
    {
        $degraded = [];
        $degradedDetail = [];
        $page = V6M6Caliber::page($params['page'] ?? null);
        $pageSize = V6M6Caliber::pageSize($params['pageSize'] ?? null);
        $offset = ($page - 1) * $pageSize;
        [$sortCol, $sortDir] = $this->parseSort($params['sort'] ?? '', $params['order'] ?? '');
        $tab = strtolower(trim((string)($params['tab'] ?? '')));
        if (!isset(self::TAB_HAVING[$tab])) {
            $tab = '';
        }

        $empty = [
            'list' => [], 'total' => 0, 'page' => $page, 'pageSize' => $pageSize,
            'summary' => $this->zeroSummary(),
            'caliber' => $this->caliber($tab, $sortCol, $sortDir, false),
            'degraded' => $degraded,
        ];

        if ($merId <= 0) {
            // fail-closed：绝不按全平台查
            $degraded[] = 'customer.scope_missing';
            return array_merge($empty, ['summary' => null, 'degraded' => $degraded]);
        }
        // 测试商户（默认 13/46 演示店）不出数据
        if (in_array($merId, V6M6Caliber::testMerchantIds(), true)) {
            $degraded[] = 'customer.test_merchant';
            return array_merge($empty, ['summary' => null, 'degraded' => $degraded]);
        }

        $keyword = trim((string)($params['keyword'] ?? ''));
        $kwUids = $this->keywordUids($keyword, $degraded, $degradedDetail);
        if ($kwUids !== null && !$kwUids) {
            // key 无命中：直接返回空列表（不查订单表）
            return array_merge($empty, [
                'summary' => $this->zeroSummary(),
                'caliber' => $this->caliber($tab, $sortCol, $sortDir, $keyword !== '', $degradedDetail),
                'degraded' => $degraded,
            ]);
        }

        $now = V6M6Caliber::now();
        $creditDays = V6M6Caliber::creditDays();
        $cutoff = V6M6Caliber::dueCutoff($creditDays);

        $where = $this->whereClause($merId, $kwUids);
        $having = $tab !== '' ? (' HAVING ' . self::TAB_HAVING[$tab]) : '';

        // ---- ① 聚合分页（真分页：LIMIT/OFFSET 在 SQL 侧） ----
        $rows = [];
        $settleOk = true;
        $sql = "SELECT " . $this->aggFields($cutoff, $now, $creditDays) . "
                FROM `eb_" . V6M6Caliber::ORDER_TABLE . "` o
                {$this->settleJoin()}
                WHERE {$where}
                GROUP BY o.uid{$having}
                ORDER BY {$sortCol} {$sortDir}, o.uid DESC
                LIMIT {$pageSize} OFFSET {$offset}";
        try {
            $rows = Db::query($sql);
        } catch (\Throwable $e) {
            // 结算凭证表不可读：退化为「只算订单侧」口径，应收/已收/逾期全部 null + degraded
            $settleOk = false;
            $degraded[] = 'customer.settle.unavailable';
            $degradedDetail['customer.settle.unavailable'] = '分润结算表不可读（' . mb_substr($e->getMessage(), 0, 120) . '），应收/已收/逾期置 null';
            try {
                $rows = Db::query($this->fallbackSql($where, $sortCol, $sortDir, $pageSize, $offset));
            } catch (\Throwable $e2) {
                $degraded[] = 'customer.query.failed';
                $degradedDetail['customer.query.failed'] = '客户聚合查询失败';
                return array_merge($empty, ['summary' => null, 'degraded' => $degraded]);
            }
        }

        // ---- ② 总数（同 where + 同 having，distinct uid） ----
        $total = 0;
        try {
            if ($having !== '') {
                // tab 过滤的 HAVING 依赖聚合别名 → 派生表里必须带上同样的聚合列（否则 HAVING 找不到列）
                $cnt = Db::query(
                    "SELECT COUNT(*) AS c FROM (SELECT " . $this->aggFields($cutoff, $now, $creditDays) . "
                     FROM `eb_" . V6M6Caliber::ORDER_TABLE . "` o
                     {$this->settleJoin()} WHERE {$where} GROUP BY o.uid{$having}) t"
                );
            } else {
                $cnt = Db::query(
                    "SELECT COUNT(DISTINCT o.uid) AS c FROM `eb_" . V6M6Caliber::ORDER_TABLE . "` o WHERE {$where}"
                );
            }
            $total = (int)($cnt[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            $degraded[] = 'customer.total.unavailable';
            $degradedDetail['customer.total.unavailable'] = '总数统计失败，total 置 0 仅影响分页器';
        }

        // ---- ③ 汇总（当前筛选全量，不是当前页） ----
        $summary = null;
        if ($settleOk) {
            try {
                $s = Db::query(
                    "SELECT COUNT(DISTINCT o.uid) AS customer_count, " . $this->summaryFields($cutoff, $now, $creditDays) . "
                     FROM `eb_" . V6M6Caliber::ORDER_TABLE . "` o
                     {$this->settleJoin()}
                     WHERE {$where}"
                );
                $s = $s[0] ?? [];
                $summary = [
                    'customer_count' => (int)($s['customer_count'] ?? 0),
                    'total_payable_cents' => (int)($s['total_payable_cents'] ?? 0),
                    'total_payable' => V6M6Caliber::centsToAmount((int)($s['total_payable_cents'] ?? 0)),
                    'shipped_cents' => (int)($s['shipped_cents'] ?? 0),
                    'shipped' => V6M6Caliber::centsToAmount((int)($s['shipped_cents'] ?? 0)),
                    'receivable_cents' => (int)($s['receivable_cents'] ?? 0),
                    'receivable' => V6M6Caliber::centsToAmount((int)($s['receivable_cents'] ?? 0)),
                    'received_cents' => (int)($s['received_cents'] ?? 0),
                    'received' => V6M6Caliber::centsToAmount((int)($s['received_cents'] ?? 0)),
                    'overdue_amount_cents' => (int)($s['overdue_cents'] ?? 0),
                    'overdue_amount' => V6M6Caliber::centsToAmount((int)($s['overdue_cents'] ?? 0)),
                    'overdue_count' => (int)($s['overdue_customer_count'] ?? 0),
                ];
            } catch (\Throwable $e) {
                $degraded[] = 'customer.summary.unavailable';
                $degradedDetail['customer.summary.unavailable'] = '汇总统计失败，summary 置 null';
            }
        }

        // ---- ④ 客户资料（昵称/手机） ----
        $uids = array_map(static fn ($r) => (int)$r['customer_id'], $rows);
        $users = $this->userMap($uids);
        // ---- ⑤ 最近一单：收货人（联系人）+ 收货手机（仅取尾号/脱敏用） ----
        $latest = $this->latestOrderMap($merId, $uids);

        $list = [];
        $phoneMissing = 0;
        $overdueBasisMissing = 0;
        foreach ($rows as $r) {
            $uid = (int)$r['customer_id'];
            $u = $users[$uid] ?? [];
            $lo = $latest[$uid] ?? [];
            $nickname = trim((string)($u['nickname'] ?? ''));
            $realName = trim((string)($lo['real_name'] ?? ''));
            $phone = trim((string)($u['phone'] ?? ''));
            if ($phone === '') {
                $phone = trim((string)($lo['user_phone'] ?? ''));
            }
            $phoneTail = V6M6Caliber::phoneTail($phone);
            if ($phoneTail === null) {
                $phoneMissing++;
            }
            $contact = V6M6Caliber::maskName($realName !== '' ? $realName : null);
            if ($contact === null && $phoneTail === null) {
                // 既无收货人也无手机：联系人/尾号都为空，正常展示「—」
            }
            if ((int)($r['overdue_basis_missing'] ?? 0) > 0) {
                $overdueBasisMissing += (int)$r['overdue_basis_missing'];
            }

            $item = [
                'mer_id' => $merId,
                'customer_id' => $uid,
                'name' => V6M6Caliber::maskName($nickname !== '' ? $nickname : ($realName !== '' ? $realName : null)),
                'contact' => $contact,
                'phone_tail' => $phoneTail,
                'phone_masked' => V6M6Caliber::maskPhone($phone !== '' ? $phone : null),
                'order_count' => (int)$r['order_count'],
                'first_order_at' => $this->ts($r['first_order_at'] ?? null),
                'last_order_at' => $this->ts($r['last_order_at'] ?? null),
            ];
            if ($settleOk) {
                $item['total_payable_cents'] = (int)($r['total_payable_cents'] ?? 0);
                $item['total_payable'] = V6M6Caliber::centsToAmount((int)($r['total_payable_cents'] ?? 0));
                $item['shipped_cents'] = (int)($r['shipped_cents'] ?? 0);
                $item['shipped'] = V6M6Caliber::centsToAmount((int)($r['shipped_cents'] ?? 0));
                $item['receivable_cents'] = (int)($r['receivable_cents'] ?? 0);
                $item['receivable'] = V6M6Caliber::centsToAmount((int)($r['receivable_cents'] ?? 0));
                // 已收 = 已结算/已打款（receivable + received = shipped，恒等式便于对账）
                $item['received_cents'] = (int)($r['received_cents'] ?? 0);
                $item['received'] = V6M6Caliber::centsToAmount((int)($r['received_cents'] ?? 0));
                $item['overdue_amount_cents'] = (int)($r['overdue_cents'] ?? 0);
                $item['overdue_amount'] = V6M6Caliber::centsToAmount((int)($r['overdue_cents'] ?? 0));
                $item['overdue_days'] = (int)($r['overdue_days'] ?? 0);
            } else {
                // 缺数据：null（不兜底 0）
                foreach (['total_payable', 'shipped', 'receivable', 'received', 'overdue_amount'] as $k) {
                    $item[$k . '_cents'] = null;
                    $item[$k] = null;
                }
                $item['overdue_days'] = null;
            }
            $list[] = $item;
        }

        if ($phoneMissing > 0) {
            $degraded[] = 'customer.phone.missing';
            $degradedDetail['customer.phone.missing'] = $phoneMissing . ' 位客户无手机号（user.phone 与该客户订单收货手机均为空），phone_tail/phone_masked 置 null';
        }
        if ($overdueBasisMissing > 0) {
            $degraded[] = 'customer.overdue_basis.missing';
            $degradedDetail['customer.overdue_basis.missing'] = $overdueBasisMissing . ' 笔已发货未结算订单缺 verify_time（未确认收货），按口径不计入逾期天数，见 caliber.overdue_basis';
        }

        // 结算覆盖度：已支付订单没有分润快照 → 一律按「未结算」计入应收（口径副作用，必须显式告知）
        try {
            $testIds = V6M6Caliber::testOrderIds();
            $cover = "SELECT COUNT(*) AS c FROM `eb_" . V6M6Caliber::ORDER_TABLE . "` o
                      LEFT JOIN `eb_" . V6M6Caliber::PROFIT_TABLE . "` p ON p.order_id = o.order_id
                      WHERE o.mer_id = {$merId} AND o.paid = 1 AND o.is_del = 0 AND o.is_system_del = 0
                        AND o.status IN (" . implode(',', V6M6Caliber::SHIPPED_STATUS) . ")";
            if ($testIds) {
                $cover .= ' AND o.order_id NOT IN (' . implode(',', array_map('intval', $testIds)) . ')';
            }
            $cover .= ' AND p.order_id IS NULL';
            $cov = Db::query($cover);
            $missing = (int)($cov[0]['c'] ?? 0);
            if ($missing > 0) {
                $degraded[] = 'customer.profit.missing';
                $degradedDetail['customer.profit.missing'] = $missing . ' 笔已发货订单没有分润快照（eb_meishida_order_profit），按「未结算」计入应收';
            }
        } catch (\Throwable $e) {
            // 覆盖度统计失败不影响主流程
        }

        $testExcluded = $this->countTestOrders($merId);

        return [
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'summary' => $summary,
            'caliber' => $this->caliber($tab, $sortCol, $sortDir, $keyword !== '', $degradedDetail, [
                'credit_days' => $creditDays,
                'due_cutoff' => $cutoff,
                'ledger_ok' => $settleOk,
                'test_orders_excluded' => $testExcluded,
                'keyword_candidates' => $kwUids === null ? null : count($kwUids),
            ]),
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    // ==================================================================
    // SQL 片段
    // ==================================================================

    /** 结算凭证子查询（order_profit.status=2；无快照=未结算） */
    private function settleJoin(): string
    {
        return "LEFT JOIN (
                    SELECT order_id FROM `eb_" . V6M6Caliber::PROFIT_TABLE . "`
                    WHERE status = " . (int)V6M6Caliber::PROFIT_STATUS_SETTLED . " AND order_id > 0
                    GROUP BY order_id
                ) st ON st.order_id = o.order_id";
    }

    /** 订单范围（已支付/未删除/非退款 + 测试单与测试商户排除 + 与已上线口径同源的测试单三重排除） */
    private function whereClause(int $merId, ?array $kwUids): string
    {
        $where = "o.mer_id = {$merId} AND o.paid = 1 AND o.is_del = 0 AND o.is_system_del = 0 AND o.status <> -1";
        $testIds = V6M6Caliber::testOrderIds();
        if ($testIds) {
            $where .= ' AND o.order_id NOT IN (' . implode(',', array_map('intval', $testIds)) . ')';
        }
        $testMers = V6M6Caliber::testMerchantIds();
        if ($testMers) {
            $where .= ' AND o.mer_id NOT IN (' . implode(',', array_map('intval', $testMers)) . ')';
        }
        // 与 V6WorkbenchService/V6OrderService 已上线口径同源：0.01/0.02 测试单 + 备注含「支付测试」
        $where .= ' AND o.pay_price > 0.01';
        $where .= " AND (o.mark IS NULL OR o.mark NOT LIKE '%支付测试%')";
        $where .= " AND (o.admin_mark IS NULL OR o.admin_mark NOT LIKE '%支付测试%')";
        $where .= " AND (o.remark IS NULL OR o.remark NOT LIKE '%支付测试%')";
        $where .= " AND (o.real_name IS NULL OR o.real_name NOT LIKE '%支付测试%')";
        if ($kwUids !== null) {
            $where .= ' AND o.uid IN (' . implode(',', array_map('intval', array_values($kwUids))) . ')';
        }
        return $where;
    }

    /** 聚合字段（客户维度） */
    private function aggFields(string $cutoff, string $now, int $creditDays): string
    {
        $shipped = 'o.status IN (' . implode(',', V6M6Caliber::SHIPPED_STATUS) . ')';
        $cents = 'CAST(ROUND(o.pay_price * 100) AS SIGNED)';
        return "o.uid AS customer_id,
                COUNT(*) AS order_count,
                MIN(COALESCE(o.pay_time, o.create_time)) AS first_order_at,
                MAX(COALESCE(o.pay_time, o.create_time)) AS last_order_at,
                SUM({$cents}) AS total_payable_cents,
                SUM(CASE WHEN {$shipped} THEN {$cents} ELSE 0 END) AS shipped_cents,
                SUM(CASE WHEN {$shipped} AND st.order_id IS NOT NULL THEN {$cents} ELSE 0 END) AS received_cents,
                SUM(CASE WHEN {$shipped} AND st.order_id IS NULL THEN {$cents} ELSE 0 END) AS receivable_cents,
                SUM(CASE WHEN {$shipped} AND st.order_id IS NULL AND o.verify_time IS NOT NULL AND o.verify_time < '{$cutoff}'
                         THEN {$cents} ELSE 0 END) AS overdue_cents,
                MAX(CASE WHEN {$shipped} AND st.order_id IS NULL AND o.verify_time IS NOT NULL AND o.verify_time < '{$cutoff}'
                         THEN GREATEST(0, CEIL(TIMESTAMPDIFF(HOUR, o.verify_time, '{$now}') / 24) - {$creditDays})
                         ELSE 0 END) AS overdue_days,
                SUM(CASE WHEN {$shipped} AND st.order_id IS NULL AND o.verify_time IS NULL THEN 1 ELSE 0 END) AS overdue_basis_missing";
    }

    /** 汇总字段（全量，无 GROUP BY） */
    private function summaryFields(string $cutoff, string $now, int $creditDays): string
    {
        $shipped = 'o.status IN (' . implode(',', V6M6Caliber::SHIPPED_STATUS) . ')';
        $cents = 'CAST(ROUND(o.pay_price * 100) AS SIGNED)';
        return "SUM({$cents}) AS total_payable_cents,
                SUM(CASE WHEN {$shipped} THEN {$cents} ELSE 0 END) AS shipped_cents,
                SUM(CASE WHEN {$shipped} AND st.order_id IS NOT NULL THEN {$cents} ELSE 0 END) AS received_cents,
                SUM(CASE WHEN {$shipped} AND st.order_id IS NULL THEN {$cents} ELSE 0 END) AS receivable_cents,
                SUM(CASE WHEN {$shipped} AND st.order_id IS NULL AND o.verify_time IS NOT NULL AND o.verify_time < '{$cutoff}'
                         THEN {$cents} ELSE 0 END) AS overdue_cents,
                COUNT(DISTINCT CASE WHEN {$shipped} AND st.order_id IS NULL AND o.verify_time IS NOT NULL AND o.verify_time < '{$cutoff}'
                         THEN o.uid END) AS overdue_customer_count";
    }

    /** 结算表不可读时的退化查询（金额类字段一律 NULL） */
    private function fallbackSql(string $where, string $sortCol, string $sortDir, int $limit, int $offset): string
    {
        $safeSort = in_array($sortCol, ['last_order_at', 'first_order_at', 'order_count', 'customer_id'], true) ? $sortCol : 'last_order_at';
        return "SELECT o.uid AS customer_id,
                       COUNT(*) AS order_count,
                       MIN(COALESCE(o.pay_time, o.create_time)) AS first_order_at,
                       MAX(COALESCE(o.pay_time, o.create_time)) AS last_order_at,
                       NULL AS total_payable_cents, NULL AS shipped_cents, NULL AS received_cents,
                       NULL AS receivable_cents, NULL AS overdue_cents, NULL AS overdue_days,
                       NULL AS overdue_basis_missing
                FROM `eb_" . V6M6Caliber::ORDER_TABLE . "` o
                WHERE {$where}
                GROUP BY o.uid
                ORDER BY {$safeSort} {$sortDir}, o.uid DESC
                LIMIT {$limit} OFFSET {$offset}";
    }

    // ==================================================================
    // 关联查询
    // ==================================================================

    /**
     * keyword → 候选 uid 列表。
     *   - 空 keyword → null（不限额过滤）
     *   - 纯数字 1..999999 → uid 精确；恰 4 位时同时匹配 phone_tail
     *   - 其他 → 昵称前缀 LIKE 'kw%'
     *   - 无命中 → []（上层直接返回空列表，不再查订单）
     */
    private function keywordUids(string $keyword, array &$degraded, array &$degradedDetail): ?array
    {
        if ($keyword === '') {
            return null;
        }
        try {
            $q = Db::name(V6M6Caliber::USER_TABLE)->field('uid');
            if (preg_match('/^\d{1,6}$/', $keyword)) {
                $v = (int)$keyword;
                if (strlen($keyword) === 4) {
                    $q->whereRaw('uid = :kwv OR phone_tail = :kwt', ['kwv' => $v, 'kwt' => $keyword]);
                } else {
                    $q->where('uid', $v);
                }
            } else {
                $q->whereLike('nickname', $keyword . '%');
            }
            return array_values(array_unique(array_map('intval', $q->limit(V6M6Caliber::KEYWORD_UID_CAP)->column('uid'))));
        } catch (\Throwable $e) {
            $degraded[] = 'customer.keyword.unavailable';
            $degradedDetail['customer.keyword.unavailable'] = 'keyword 解析失败，本次按无 keyword 查询';
            return null;
        }
    }

    /** @return array<int,array> uid => user row（只取昵称/脱敏所需字段） */
    private function userMap(array $uids): array
    {
        if (!$uids) {
            return [];
        }
        try {
            $rows = Db::name(V6M6Caliber::USER_TABLE)->whereIn('uid', $uids)
                ->field('uid,nickname,phone')->select()->toArray();
            $map = [];
            foreach ($rows as $r) {
                $map[(int)$r['uid']] = $r;
            }
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return array<int,array> uid => 最近一单的收货人/收货手机（只用于脱敏展示） */
    private function latestOrderMap(int $merId, array $uids): array
    {
        if (!$uids) {
            return [];
        }
        try {
            $in = implode(',', array_map('intval', $uids));
            $rows = Db::query(
                "SELECT uid, real_name, user_phone FROM `eb_" . V6M6Caliber::ORDER_TABLE . "`
                 WHERE mer_id = :mer AND uid IN ({$in}) AND is_del = 0
                 ORDER BY order_id DESC",
                ['mer' => $merId]
            );
            $map = [];
            foreach ($rows as $r) {
                $uid = (int)$r['uid'];
                if (!isset($map[$uid])) {
                    $map[$uid] = $r;
                }
            }
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 本店被排除的测试单数量（给前端/对账一个可核对的数字） */
    private function countTestOrders(int $merId): int
    {
        $testIds = V6M6Caliber::testOrderIds();
        if (!$testIds) {
            return 0;
        }
        try {
            $t = Db::query(
                "SELECT COUNT(*) AS c FROM `eb_" . V6M6Caliber::ORDER_TABLE . "`
                 WHERE mer_id = :mer AND order_id IN (" . implode(',', array_map('intval', $testIds)) . ')',
                ['mer' => $merId]
            );
            return (int)($t[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ==================================================================
    // 杂项
    // ==================================================================

    private function ts($v): ?string
    {
        if ($v === null || $v === '' || $v === '0000-00-00 00:00:00') {
            return null;
        }
        return (string)$v;
    }

    /**
     * sort/order 解析：支持 sort=receivable / receivable:desc / -receivable + order=asc|desc
     * 非法字段一律回落默认 last_order_at desc（白名单，防注入）。
     */
    private function parseSort(string $sort, string $order): array
    {
        $field = '';
        $dir = strtolower(trim($order)) === 'asc' ? 'ASC' : 'DESC';
        $sort = trim($sort);
        if ($sort !== '') {
            if ($sort[0] === '-') {
                $field = substr($sort, 1);
                $dir = 'DESC';
            } elseif (strpos($sort, ':') !== false) {
                [$field, $d] = array_pad(explode(':', $sort, 2), 2, '');
                $dir = strtolower(trim($d)) === 'asc' ? 'ASC' : 'DESC';
            } else {
                $field = $sort;
            }
        }
        $field = trim($field);
        if (!isset(self::SORTABLE[$field])) {
            return [self::SORTABLE['last_order_at'], 'DESC'];
        }
        return [self::SORTABLE[$field], $dir];
    }

    private function zeroSummary(): array
    {
        return [
            'customer_count' => 0,
            'total_payable_cents' => 0, 'total_payable' => '0.00',
            'shipped_cents' => 0, 'shipped' => '0.00',
            'receivable_cents' => 0, 'receivable' => '0.00',
            'received_cents' => 0, 'received' => '0.00',
            'overdue_amount_cents' => 0, 'overdue_amount' => '0.00',
            'overdue_count' => 0,
        ];
    }

    /** 口径声明（前端/文档/验收同一份；改口径只改这里 + V6M6Caliber 头注释） */
    private function caliber(string $tab, string $sort, string $dir, bool $keywordApplied, array $detail = [], array $extra = []): array
    {
        return array_merge([
            'version' => V6M6Caliber::CALIBER_VERSION,
            'timezone' => V6M6Caliber::TZ,
            'amount_unit' => '出参 *_cents 为整数分（建议前端用整数做计算），同名带 _cents 以外的字段为两位小数字符串（仅展示）',
            'amount_rule' => 'pay_price 实付金额（含运费、不含税）；两位小数；不做浮点运算',
            'receivable_rule' => '应收 = 已发货(status IN (1,2,3)) 且未结算(order_profit.status<>2 或无快照) 的 pay_price 合计',
            'received_rule' => '已收 = 已发货(status IN (1,2,3)) 且已结算/已打款(order_profit.status=2) 的 pay_price 合计',
            'overdue_rule' => '逾期 = 应收中「订单完成时间 verify_time 距今 > 账期（默认 18 天）」的部分',
            'overdue_basis' => '起算点=verify_time（确认收货/订单完成）。生产 eb_store_order 无发货时间字段、物流节点表无数据，故按「订单完成」对齐；未确认收货的订单不计入逾期天数',
            'total_payable_rule' => '累计应付 = 该客户全部有效已支付订单 pay_price 合计（含未发货）',
            'refund_rule' => '已退款订单(status=-1)排除；退款流程中订单按当前实付计，不冲减',
            'test_rule' => '测试单三重排除（与已上线工作台/订单列表口径同源）：配置测试单(profit.test_order_ids) + 测试商户(test.merchant_ids 默认13/46) + pay_price<=0.01 与备注含「支付测试」',
            'sort' => $sort,
            'order' => strtolower($dir),
            'tab' => $tab !== '' ? $tab : 'all',
            'keyword_applied' => $keywordApplied,
            'credit_days' => V6M6Caliber::creditDays(),
            'due_cutoff' => V6M6Caliber::dueCutoff(),
            'test_order_ids' => V6M6Caliber::testOrderIds(),
            'server_time' => V6M6Caliber::now(),
        ], $extra, $detail ? ['degraded_detail' => $detail] : []);
    }
}
