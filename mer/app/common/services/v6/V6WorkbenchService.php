<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 工作台 BFF（只读）
// +----------------------------------------------------------------------
// | 口径（写死在常量里，不靠口头）：
// |   1) 成交额 = SUM(eb_store_order.pay_price)（含运费不含税），成交单数 = paid=1 且 status<>-1
// |   2) 测试单三重排除（与已上线 todo/报表同源）：
// |        a. TestDataIsolationService::excludeTestOrders（配置 order_ids + order_profit.is_test）
// |        b. TestDataIsolationService::excludeTestMerchants（默认 13/46）
// |        c. pay_price <= 0.01（0.01/0.02 测试单）+ 备注类含「支付测试」
// |   3) 时区：DB 会话是 UTC，但 timestamp 列按「PHP Asia/Shanghai 字面值写入→读出同值」round-trip，
// |      因此比较/展示一律用字面值（与已上线订单列表/归班逻辑同源，勿用 NOW()/UNIX_TIMESTAMP 参与业务时间）
// |   4) 缺数据：null + degraded[]（不兜底 0）；单块 SQL 失败只降级该块
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\TestDataIsolationService;
use app\common\services\meishida\v5todo\TodoSummaryService;
use think\facade\Db;

class V6WorkbenchService
{
    /** 库存预警阈值（本店商品，stock <= 该值；改为配置请走常量版本，不写库） */
    public const STOCK_ALERT_THRESHOLD = 10;
    /** 工作台只展示前 N 项待办 */
    public const TODO_TOP = 4;

    // ==================================================================
    // 平台端工作台
    // ==================================================================
    public function platform(): array
    {
        $degraded = [];
        $out = [
            'scope' => 'platform',
            'today' => ['date' => V6Support::today(), 'order_count' => null, 'gmv' => null],
            'pending' => ['product_audit' => null, 'kefu_unread' => null, 'kefu_platform_queue' => null],
            'todos' => [],
            'todos_total' => null,
            'trend7' => [],
            'caliber' => $this->caliber(),
        ];

        // 1) 今日成交
        try {
            [$start, $end] = V6Support::todayRange();
            $q = $this->orderScope();
            $row = $q->whereBetween('pay_time', [$start, $end])
                ->field('COUNT(*) AS c, SUM(pay_price) AS s')->find();
            $out['today']['order_count'] = (int)($row['c'] ?? 0);
            $out['today']['gmv'] = V6Support::moneyOrNull($row['s'] ?? null);
            if (($row['s'] ?? null) === null && (int)($row['c'] ?? 0) === 0) {
                // 真实 0 单：金额用 0.00（这是真实统计值，不是兜底）
                $out['today']['gmv'] = '0.00';
            }
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.today';
        }

        // 2) 待审商品（与 /v6/api/product/audit/list 同口径：eb_meishida_product_ext.audit_status=1）
        try {
            $out['pending']['product_audit'] = (int)Db::name('store_product')->alias('p')
                ->join('meishida_product_ext e', 'e.product_id = p.product_id')
                ->where('p.is_del', 0)->where('e.audit_status', 1)->count();
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.pending.product_audit';
        }

        // 3) 待回客服（会话数：按 mer_id+uid 聚合，SUM(service_unread)>0 计 1）
        try {
            $row = Db::query('SELECT COUNT(*) AS c FROM (SELECT mer_id, uid FROM eb_store_service_user GROUP BY mer_id, uid HAVING SUM(service_unread) > 0) t');
            $out['pending']['kefu_unread'] = (int)($row[0]['c'] ?? 0);
            $row2 = Db::query('SELECT COUNT(*) AS c FROM (SELECT mer_id, uid FROM eb_store_service_user WHERE mer_id = 0 GROUP BY mer_id, uid HAVING SUM(service_unread) > 0) t');
            $out['pending']['kefu_platform_queue'] = (int)($row2[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.pending.kefu';
        }

        // 4) 4 项待办（复用已上线 /sys/meishida/todo/v5/summary 的口径与实现）
        try {
            /** @var TodoSummaryService $todoSvc */
            $todoSvc = app()->make(TodoSummaryService::class);
            $items = $todoSvc->summary('platform', 0);
            $out['todos_total'] = count($items);
            $out['todos'] = $this->topTodos($items);
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.todos';
        }

        // 5) 近 7 日趋势
        try {
            $out['trend7'] = $this->trend(7, 0);
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.trend7';
        }

        $out['degraded'] = array_values(array_unique($degraded));
        return $out;
    }

    // ==================================================================
    // 商户端工作台（强制 mer_id）
    // ==================================================================
    public function merchant(int $merId): array
    {
        $degraded = [];
        $out = [
            'scope' => 'merchant',
            'mer_id' => $merId,
            'mer_name' => null,
            'today' => ['date' => V6Support::today(), 'order_count' => null, 'gmv' => null, 'gross_profit' => null, 'gross_profit_rate' => null],
            'pending' => [
                'order_ship' => null,
                'kefu_unread' => null,
                'after_sale' => null,
                'receivable_count' => null,
                'receivable_amount' => null,
                'stock_alert_count' => null,
            ],
            'todos' => [],
            'todos_total' => null,
            'trend7' => [],
            'caliber' => $this->caliber(),
        ];

        try {
            $out['mer_name'] = (string)(Db::name('merchant')->where('mer_id', $merId)->value('mer_name') ?? '');
        } catch (\Throwable $e) {
            $degraded[] = 'merchant.name';
        }

        // 1) 今日成交 + 粗毛利（订单级：pay_price - order.cost）
        try {
            [$start, $end] = V6Support::todayRange();
            $q = $this->orderScope($merId);
            $row = $q->whereBetween('pay_time', [$start, $end])
                ->field('COUNT(*) AS c, SUM(pay_price) AS s, SUM(cost) AS cost')->find();
            $count = (int)($row['c'] ?? 0);
            $gmv = $row['s'] ?? null;
            $cost = $row['cost'] ?? null;
            $out['today']['order_count'] = $count;
            $out['today']['gmv'] = V6Support::moneyOrNull($gmv) ?? ($count === 0 ? '0.00' : null);
            if ($count === 0) {
                $out['today']['gross_profit'] = '0.00';
                $out['today']['gross_profit_rate'] = null;
            } elseif ($gmv === null) {
                $degraded[] = 'workbench.today.gmv';
            } elseif ((float)$cost <= 0) {
                // 成本未录（真源缺失）→ 毛利 null，禁止用 0 成本算出 100% 毛利
                $degraded[] = 'workbench.today.gross_profit.cost_missing';
                $out['today']['gross_profit'] = null;
                $out['today']['gross_profit_rate'] = null;
            } else {
                $profit = (float)$gmv - (float)$cost;
                $out['today']['gross_profit'] = V6Support::moneyOrNull($profit);
                $rate = (float)$gmv > 0 ? round($profit / (float)$gmv * 100, 2) : null;
                $out['today']['gross_profit_rate'] = $rate;
            }
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.today';
        }

        // 2) 待发货订单（与已上线 todo 桶一致：paid=1 且 status in (0,9,20)）
        try {
            $q = $this->orderScope($merId);
            $out['pending']['order_ship'] = (int)$q->where('paid', 1)->whereIn('status', [0, 9, 20])->count();
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.pending.order_ship';
        }

        // 3) 待回客服（本商户会话，SUM(service_unread)>0 计 1）
        try {
            $row = Db::query('SELECT COUNT(*) AS c FROM (SELECT mer_id, uid FROM eb_store_service_user WHERE mer_id = ? GROUP BY mer_id, uid HAVING SUM(service_unread) > 0) t', [$merId]);
            $out['pending']['kefu_unread'] = (int)($row[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.pending.kefu';
        }

        // 4) 售后待处理
        try {
            $out['pending']['after_sale'] = (int)Db::name('meishida_after_sale')
                ->where('mer_id', $merId)->where('is_del', 0)->where('status', 1)->count();
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.pending.after_sale';
        }

        // 5) 待收款（未支付订单：paid=0 且未退款）
        try {
            $q = $this->orderScope($merId);
            $row = $q->where('paid', 0)->where('status', '<>', -1)
                ->field('COUNT(*) AS c, SUM(pay_price) AS s')->find();
            $out['pending']['receivable_count'] = (int)($row['c'] ?? 0);
            $out['pending']['receivable_amount'] = V6Support::moneyOrNull($row['s'] ?? null) ?? '0.00';
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.pending.receivable';
        }

        // 6) 库存预警（本商户在售商品 stock <= 阈值）
        try {
            $out['pending']['stock_alert_count'] = (int)Db::name('store_product')
                ->where('mer_id', $merId)->where('is_del', 0)->where('status', 1)
                ->where('is_show', 1)->where('stock', '<=', self::STOCK_ALERT_THRESHOLD)->count();
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.pending.stock_alert';
        }

        // 7) 4 项待办（复用已上线商户 todo 口径）
        try {
            /** @var TodoSummaryService $todoSvc */
            $todoSvc = app()->make(TodoSummaryService::class);
            $items = $todoSvc->summary('merchant', $merId);
            $out['todos_total'] = count($items);
            $out['todos'] = $this->topTodos($items);
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.todos';
        }

        // 8) 近 7 日趋势
        try {
            $out['trend7'] = $this->trend(7, $merId);
        } catch (\Throwable $e) {
            $degraded[] = 'workbench.trend7';
        }

        $out['degraded'] = array_values(array_unique($degraded));
        return $out;
    }

    // ==================================================================
    // 公共
    // ==================================================================

    /** 成交口径查询基座（paid=1 / 未退款 / 未删除 + 测试单三重排除） */
    private function orderScope(int $merId = 0)
    {
        $q = Db::name('store_order')->where('paid', 1)->where('is_del', 0)->where('status', '<>', -1);
        TestDataIsolationService::excludeTestOrders($q, 'order_id');
        TestDataIsolationService::excludeTestMerchants($q, 'mer_id');
        $q->where('pay_price', '>', 0.01);
        $q->where(function ($sub) {
            $sub->whereRaw("(mark IS NULL OR mark NOT LIKE ?)", ['%支付测试%']);
            $sub->whereRaw("(admin_mark IS NULL OR admin_mark NOT LIKE ?)", ['%支付测试%']);
            $sub->whereRaw("(remark IS NULL OR remark NOT LIKE ?)", ['%支付测试%']);
            $sub->whereRaw("(real_name IS NULL OR real_name NOT LIKE ?)", ['%支付测试%']);
        });
        if ($merId > 0) {
            $q->where('mer_id', $merId);
        }
        return $q;
    }

    /** 近 N 日趋势（升序补零：真实 0 单日补 0 是统计值，不是兜底） */
    private function trend(int $days, int $merId = 0): array
    {
        [$start, $end] = V6Support::lastDaysRange($days);
        $q = $this->orderScope($merId);
        $rows = $q->whereBetween('pay_time', [$start, $end])
            ->field('DATE(pay_time) AS d, COUNT(*) AS c, SUM(pay_price) AS s')
            ->group('d')->select()->toArray();
        $map = [];
        foreach ($rows as $r) {
            $map[(string)$r['d']] = ['order_count' => (int)$r['c'], 'gmv' => V6Support::moneyOrNull($r['s'] ?? null) ?? '0.00'];
        }
        $out = [];
        foreach (V6Support::lastDays($days) as $d) {
            $out[] = [
                'date' => $d,
                'order_count' => $map[$d]['order_count'] ?? 0,
                'gmv' => $map[$d]['gmv'] ?? '0.00',
            ];
        }
        return $out;
    }

    /** 待办排序：severity(critical>high>medium>low) → count desc，取前 N */
    private function topTodos(array $items): array
    {
        $weight = ['critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1];
        usort($items, static function ($a, $b) use ($weight) {
            $wa = $weight[(string)($a['severity'] ?? 'low')] ?? 0;
            $wb = $weight[(string)($b['severity'] ?? 'low')] ?? 0;
            if ($wa !== $wb) return $wb <=> $wa;
            return (int)($b['count'] ?? 0) <=> (int)($a['count'] ?? 0);
        });
        return array_slice($items, 0, self::TODO_TOP);
    }

    /** 口径声明（前端/文档/验收同一份） */
    private function caliber(): array
    {
        return [
            'money' => '含运费不含税；两位小数字符串',
            'timezone' => V6Support::TZ,
            'test_orders' => '排除：配置测试单 + 测试商户(13/46) + pay_price<=0.01 + 备注含「支付测试」',
            'today_window' => 'pay_time ∈ [今天 00:00:00, 23:59:59]（Asia/Shanghai 字面值）',
            'todos' => '复用已上线 todo/v5 口径，按 severity 取前 ' . self::TODO_TOP . ' 项',
            'stock_alert_threshold' => self::STOCK_ALERT_THRESHOLD,
            'missing' => 'null + degraded[]，禁止 0 兜底',
        ];
    }
}
