<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13 · 履约效率聚合（看板 efficiency 段）
// | 状态：**骨架，未部署**（部署窗口见 checkin/06-不部署说明.md）
// |
// | 一条聚合 SQL 出：sample / avg_accept_seconds / avg_deliver_seconds / timeout_rate / by_session
// |   口径：
// |   ① sample = 参与计算的单数 = 同时有 accept 与 deliver 节点、且 pay_time 非空的订单数；
// |   ② avg_accept_seconds = AVG(accept.scanned_at − 订单 pay_time)，分母 = sample；
// |   ③ avg_deliver_seconds = AVG(deliver.scanned_at − accept.scanned_at)，分母 = sample；
// |   ④ timeout_rate = 超时单数 / 订单数（分母是订单数 **不是** sample）；
// |        超时判定：已送达且 deliver.scanned_at > 承诺送达时限；或未送达且当前已过时限；
// |   ⑤ 样本门槛：sample < 10 → 两个均值返回 null（前端显示「—（样本不足 N 单）」），timeout_rate 仍给；
// |   ⑥ by_session 按批次 session（morning/noon）分桶；未归批订单记 morning（单班）；
// |   ⑦ 时区：先 SET time_zone='+08:00' 再算差值（pay_time 是 TIMESTAMP，会按时区转换；
// |        scanned_at 是 DATETIME 不做转换 —— 不统一时区就会整整差 8 小时）。
// |
// | 安全：SQL 里只内联「已校验的日期/固定时刻/类常量/整数主键」，不接受任何用户自由文本拼接。
// | 索引（见 checkin/03-聚合实现说明.md）：
// |   eb_msd_logistics_node：idx_order_time(order_id, scanned_at) 已有；
// |   本批建议加 idx_ck_order_node_time(order_id, node, scanned_at) 覆盖本 SQL 的节点侧 JOIN。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use think\facade\Db;

class LogisticsEfficiencyService
{
    /** 样本门槛：低于该单数不出均值（任务书口径 10） */
    const MIN_SAMPLE = 10;

    /** 时区：全链路 Asia/Shanghai（中国无夏令时，固定 +08:00） */
    const TIME_ZONE = '+08:00';

    /** 口径里参与计算的两类节点（deliver 兼容 B3 旧编码 delivered，防止两条上报链路数据分裂） */
    const ACCEPT_NODE = 'accept';
    const DELIVER_NODES = ['deliver', 'delivered'];

    /**
     * @param array $scope ['date'=>'YYYY-MM-DD','deadline_time'=>'18:00','order_ids'=>[int,...]]
     * @return array
     */
    public function efficiency(array $scope): array
    {
        $date = $this->normalizeDate((string)($scope['date'] ?? ''));
        $deadlineTime = $this->normalizeTime((string)($scope['deadline_time'] ?? ''));
        $orderIds = $this->normalizeIds((array)($scope['order_ids'] ?? []));

        $empty = $this->blank($date, $deadlineTime);
        if (!$orderIds) {
            return $empty;
        }

        $this->applyTimeZone();
        $rows = Db::query($this->aggregateSql($orderIds, $date, $deadlineTime, LogisticsSupport::now()));

        $overall = null;
        $buckets = [];
        foreach ($rows as $r) {
            $session = $r['session'] === null ? '__all__' : (string)$r['session'];
            if ($session === '__all__') {
                $overall = $r;
                continue;
            }
            $buckets[$session] = $r;
        }
        if ($overall === null) {
            return $empty;
        }
        $sample = (int)$overall['sample'];
        $total = (int)$overall['total'];
        $timeout = (int)$overall['timeout_orders'];
        $sufficient = $sample >= self::MIN_SAMPLE;

        $bySession = [];
        foreach (['morning', 'noon'] as $session) {
            $b = $buckets[$session] ?? null;
            $sSample = $b ? (int)$b['sample'] : 0;
            $sTotal = $b ? (int)$b['total'] : 0;
            $sTimeout = $b ? (int)$b['timeout_orders'] : 0;
            $bySession[] = [
                'session' => $session,
                'sessionText' => $session === 'noon' ? '午班' : '早班',
                'sample' => $sSample,
                'avg_accept_seconds' => ($b && $b['avg_accept_seconds'] !== null) ? (int)$b['avg_accept_seconds'] : null,
                'avg_deliver_seconds' => ($b && $b['avg_deliver_seconds'] !== null) ? (int)$b['avg_deliver_seconds'] : null,
                'timeout_rate' => $sTotal > 0 ? round($sTimeout / $sTotal, 4) : 0.0,
                'total' => $sTotal,
                'timeout_orders' => $sTimeout,
                // 分桶是否够样本：前端可据此显示「—（样本不足 N 单）」，聚合本身不吞掉分桶均值
                'sample_sufficient' => $sSample >= self::MIN_SAMPLE,
            ];
        }
        // 其他 session（未来单班扩展）也不丢
        foreach ($buckets as $session => $b) {
            if ($session === 'morning' || $session === 'noon') continue;
            $sTotal = (int)$b['total'];
            $bySession[] = [
                'session' => (string)$session,
                'sessionText' => (string)$session,
                'sample' => (int)$b['sample'],
                'avg_accept_seconds' => $b['avg_accept_seconds'] !== null ? (int)$b['avg_accept_seconds'] : null,
                'avg_deliver_seconds' => $b['avg_deliver_seconds'] !== null ? (int)$b['avg_deliver_seconds'] : null,
                'timeout_rate' => $sTotal > 0 ? round((int)$b['timeout_orders'] / $sTotal, 4) : 0.0,
                'total' => $sTotal,
                'timeout_orders' => (int)$b['timeout_orders'],
                'sample_sufficient' => (int)$b['sample'] >= self::MIN_SAMPLE,
            ];
        }

        return [
            // ---- 任务书要求的 5 个字段 ----
            'sample' => $sample,
            'avg_accept_seconds' => $sufficient && $overall['avg_accept_seconds'] !== null ? (int)$overall['avg_accept_seconds'] : null,
            'avg_deliver_seconds' => $sufficient && $overall['avg_deliver_seconds'] !== null ? (int)$overall['avg_deliver_seconds'] : null,
            'timeout_rate' => $total > 0 ? round($timeout / $total, 4) : 0.0,
            'by_session' => $bySession,
            // ---- 辅助字段（前端展示「样本不足 N 单」与口径说明用）----
            'min_sample' => self::MIN_SAMPLE,
            'sample_sufficient' => $sufficient,
            'sample_gap' => $sufficient ? 0 : max(0, self::MIN_SAMPLE - $sample),
            'total' => $total,
            'timeout_orders' => $timeout,
            'date' => $date,
            'deadline' => $date . ' ' . $deadlineTime . ':00',
            'time_zone' => self::TIME_ZONE,
            'server_time_zone' => $this->serverTimeZone(),
        ];
    }

    /** 零样本结构（无订单/无数据/聚合异常时也返回稳定结构，前端不用判空；看板降级也用它） */
    public function blank(string $date, string $deadlineTime): array
    {
        $bySession = [];
        foreach (['morning', 'noon'] as $session) {
            $bySession[] = [
                'session' => $session,
                'sessionText' => $session === 'noon' ? '午班' : '早班',
                'sample' => 0,
                'avg_accept_seconds' => null,
                'avg_deliver_seconds' => null,
                'timeout_rate' => 0.0,
                'total' => 0,
                'timeout_orders' => 0,
                'sample_sufficient' => false,
            ];
        }
        return [
            'sample' => 0,
            'avg_accept_seconds' => null,
            'avg_deliver_seconds' => null,
            'timeout_rate' => 0.0,
            'by_session' => $bySession,
            'min_sample' => self::MIN_SAMPLE,
            'sample_sufficient' => false,
            'sample_gap' => self::MIN_SAMPLE,
            'total' => 0,
            'timeout_orders' => 0,
            'date' => $date,
            'deadline' => $date . ' ' . $deadlineTime . ':00',
            'time_zone' => self::TIME_ZONE,
            'server_time_zone' => $this->serverTimeZone(),
        ];
    }

    /**
     * 唯一一条聚合 SQL（外查 = 按 session + ROLLUP 出总计；内查 = 每单取 accept/deliver 首达时间）
     * @param int[] $orderIds 已校验的正整数
     */
    public function aggregateSql(array $orderIds, string $date, string $deadlineTime, string $now): string
    {
        $ids = implode(',', $this->normalizeIds($orderIds));
        $deadline = "'" . $date . ' ' . $deadlineTime . ":00'";
        $nowLit = "'" . $now . "'";
        $accepted = "'" . self::ACCEPT_NODE . "'";
        $deliverIn = "('" . implode("','", self::DELIVER_NODES) . "')";
        // 节点侧只用一个 IN（accept/deliver/delivered）：比 `node=accept OR node IN (...)` 更好走
        // (order_id, node, scanned_at) 复合索引；语义完全一致（accept 仍单独取，deliver 兼容旧编码）
        $nodeIn = "('" . implode("','", array_merge([self::ACCEPT_NODE], self::DELIVER_NODES)) . "')";
        $acceptAt = "MIN(CASE WHEN n.node = {$accepted} THEN n.scanned_at END)";
        $deliverAt = "MIN(CASE WHEN n.node IN {$deliverIn} THEN n.scanned_at END)";
        return "SELECT
    t.session AS session,
    COUNT(*) AS total,
    SUM(CASE WHEN t.has_pair = 1 THEN 1 ELSE 0 END) AS sample,
    ROUND(AVG(CASE WHEN t.has_pair = 1 THEN t.accept_seconds END)) AS avg_accept_seconds,
    ROUND(AVG(CASE WHEN t.has_pair = 1 THEN t.deliver_seconds END)) AS avg_deliver_seconds,
    SUM(t.is_timeout) AS timeout_orders
  FROM (
    SELECT
      o.order_id AS order_id,
      COALESCE(NULLIF(b.session, ''), 'morning') AS session,
      CASE WHEN {$acceptAt} IS NOT NULL
            AND {$deliverAt} IS NOT NULL
            AND o.pay_time IS NOT NULL
           THEN 1 ELSE 0 END AS has_pair,
      TIMESTAMPDIFF(SECOND, o.pay_time, {$acceptAt}) AS accept_seconds,
      TIMESTAMPDIFF(SECOND, {$acceptAt}, {$deliverAt}) AS deliver_seconds,
      CASE WHEN {$deliverAt} IS NOT NULL
             THEN ({$deliverAt} > {$deadline})
           ELSE ({$nowLit} > {$deadline})
      END AS is_timeout
    FROM eb_store_order o
    LEFT JOIN eb_msd_logistics_batch b ON b.batch_no = o.logistics_batch_no
    LEFT JOIN eb_msd_logistics_node n
           ON n.order_id = o.order_id
          AND n.op = 'advance'
          AND n.node IN {$nodeIn}
    WHERE o.order_id IN ({$ids})
      AND o.city_delivery_type = 3
      AND o.is_del = 0
    GROUP BY o.order_id, b.session, o.pay_time
  ) t
  GROUP BY t.session WITH ROLLUP";
    }

    /** EXPLAIN 取证（交付物要求贴 EXPLAIN 结果） */
    public function explain(array $scope): array
    {
        $date = $this->normalizeDate((string)($scope['date'] ?? ''));
        $deadlineTime = $this->normalizeTime((string)($scope['deadline_time'] ?? ''));
        $orderIds = $this->normalizeIds((array)($scope['order_ids'] ?? []));
        if (!$orderIds) return [];
        $this->applyTimeZone();
        return Db::query('EXPLAIN ' . $this->aggregateSql($orderIds, $date, $deadlineTime, LogisticsSupport::now()));
    }

    /** 时区统一：连接级 SET（数值偏移不需要 mysql tz 表） */
    protected function applyTimeZone(): void
    {
        try {
            Db::execute("SET time_zone = '" . self::TIME_ZONE . "'");
        } catch (\Throwable $e) {
            // 只读库/权限不足时忽略；输出里的 server_time_zone 会暴露真实值
        }
    }

    /** 当前连接时区（证据留档：期望 +08:00） */
    public function serverTimeZone(): string
    {
        try {
            $row = Db::query('SELECT @@session.time_zone AS tz');
            return (string)($row[0]['tz'] ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    protected function normalizeIds(array $ids): array
    {
        return array_values(array_filter(array_map('intval', $ids), function ($v) {
            return $v > 0;
        }));
    }

    protected function normalizeDate(string $date): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            return date('Y-m-d');
        }
        return $date;
    }

    protected function normalizeTime(string $time): string
    {
        return preg_match('/^\d{2}:\d{2}$/', $time) ? $time : LogisticsSupport::deadlineTime();
    }
}
