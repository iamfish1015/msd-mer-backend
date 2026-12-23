<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台退款/售后工单只读列表（GET /v6/api/refund/list）
// +----------------------------------------------------------------------
// | 数据源：eb_meishida_after_sale（售后/理赔工单，真实退款状态在 refund_status）
// |   LEFT JOIN eb_store_order（订单号/实付/买家脱敏信息）
// |   LEFT JOIN eb_merchant（商户名）
// | 口径：
// |   1) create_time / audit_time 是 **int 秒**时间戳（已核 schema + 生产 TodoMetricRegistry
// |      用 FROM_UNIXTIME(create_time) 同源）→ 出参统一转 Asia/Shanghai 字面值字符串。
// |   2) status：1 待审核 / 2 已同意 / 3 已拒绝 / 4 已撤销（AfterSaleRepository 常量同源）。
// |   3) refund_status：-1 退款失败 / 0 待退款 / 1 退款中 / 2 已退款。
// |   4) type：1 货损理赔 / 2 少件理赔 / 3 其他理赔（AfterSaleRepository::apply 校验同源）。
// |   5) 缺数据：null + degraded（字段级/行级 degrade 码），禁止 0 兜底。
// |   6) 测试单/测试商户：复用 TestDataIsolationService，排除配置测试单与默认测试商户(13/46)。
// |   7) 【2026-12-18 GAP-2 追加】status 容错口径（详见交付 05-风险与口径.md）：
// |      合法码 all/1/2/3/4（+ pending/agreed/refused/cancelled）照旧过滤；
// |      旧码表 0（=待处理）兼容映射到 1（=待审核）并返回 degraded=refund.status.legacy_code；
// |      其它未知值**不再 400**，改为 200 + 空列表 + total=null + degraded=refund.status.unknown。
// |      选「软容错」不选 400 的理由：本接口是只读列表，前端页签点错不该把整页打成错误态；
// |      空列表 + degraded 既能被前端提示，也满足「缺数据 null + degraded、禁 0 兜底」。
// | 只读：本类只有 SELECT，不写库、不写审计表。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\AfterSaleRepository;
use app\common\services\meishida\TestDataIsolationService;
use think\facade\Db;

class V6RefundService
{
    public const TABLE = 'meishida_after_sale';

    /** 工单状态（AfterSaleRepository: ST_WAIT/AGREE/REFUSE/CANCEL） */
    public const STATUS_TEXT = [
        1 => '待审核',
        2 => '已同意',
        3 => '已拒绝',
        4 => '已撤销',
    ];

    /** 入参 status 别名 */
    private const STATUS_ALIAS = [
        'all' => 0, '1' => 1, '2' => 2, '3' => 3, '4' => 4,
        'pending' => 1, 'agree' => 2, 'agreed' => 2, 'refuse' => 3, 'refused' => 3, 'cancel' => 4, 'cancelled' => 4,
    ];

    /**
     * 旧码表兼容（2026-12-18 GAP-2）：
     *   「退款工单」页历史码表 0=待处理 → 与后端 1=待审核 语义等价，做兼容映射并声明 degraded。
     * 说明：旧码表 1/2/3 与后端 1/2/3 数值相同但语义不同（旧：已同意/已驳回/已退款；
     *   新：待审核/已同意/已拒绝），后端**无法**在同一个参数上区分两套码表，
     *   静默改语义会让「售后处理」页筛错数据，故不做猜测映射；前端需切到 1..4 码表（见 05 文档）。
     */
    private const LEGACY_STATUS_ALIAS = [
        '0' => 1,
    ];

    /** 退款执行状态 */
    public const REFUND_STATUS_TEXT = [
        -1 => '退款失败',
        0 => '待退款',
        1 => '退款中',
        2 => '已退款',
    ];

    /** 理赔类型 */
    public const TYPE_TEXT = [
        1 => '货损理赔',
        2 => '少件理赔',
        3 => '其他理赔',
    ];

    private const SORTABLE = [
        'create_time' => 'a.create_time',
        'audit_time' => 'a.audit_time',
        'amount' => 'a.amount',
        'status' => 'a.status',
        'after_sale_id' => 'a.id',
    ];

    /**
     * @param array $params page/pageSize/status/refund_status/type/keyword/order_sn/mer_id/start_time/end_time/sort/order
     * @return array{list:array,total:?int,page:int,pageSize:int,summary:?array,caliber:array,degraded:array}
     */
    public function platformList(array $params): array
    {
        $t0 = microtime(true);
        $degraded = [];
        $degradedDetail = [];

        $page = max(1, (int)($params['page'] ?? 1));
        $pageSize = min(V6Support::PAGE_MAX, max(1, (int)($params['pageSize'] ?? V6Support::PAGE_DEFAULT)));
        $offset = ($page - 1) * $pageSize;
        $sort = (string)($params['sort'] ?? 'create_time');
        if (!isset(self::SORTABLE[$sort])) {
            $sort = 'create_time';
        }
        $sortCol = self::SORTABLE[$sort];
        $dir = strtolower((string)($params['order'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';

        // ---- 参数校验（status 软容错；refund_status/type/时间仍严格 400）----
        $statusRaw = strtolower(trim((string)($params['status'] ?? 'all')));
        if ($statusRaw === '') {
            $statusRaw = 'all';
        }
        if (array_key_exists($statusRaw, self::STATUS_ALIAS)) {
            $status = self::STATUS_ALIAS[$statusRaw];
        } elseif (array_key_exists($statusRaw, self::LEGACY_STATUS_ALIAS)) {
            $status = self::LEGACY_STATUS_ALIAS[$statusRaw];
            $degraded[] = 'refund.status.legacy_code';
            $degradedDetail['refund.status.legacy_code'] = 'status「' . $statusRaw . '」为旧码表，已按 1=待审核 处理';
        } else {
            // 未知 status：200 + 空列表 + degraded（不返回 400，不返回任何猜测结果）
            $degraded[] = 'refund.status.unknown';
            $degradedDetail['refund.status.unknown'] = '不支持的 status「' . mb_substr($statusRaw, 0, 32)
                . '」；已返回空列表（total=null），未按任何状态过滤';
            return [
                'list' => [], 'total' => null, 'page' => $page, 'pageSize' => $pageSize, 'summary' => null,
                'caliber' => $this->caliber($t0, $statusRaw, '', $sort, $dir, $degradedDetail),
                'degraded' => array_values(array_unique($degraded)),
            ];
        }

        $refundStatusRaw = trim((string)($params['refund_status'] ?? ''));
        $refundStatus = null;
        if ($refundStatusRaw !== '') {
            if (!preg_match('/^-?\d+$/', $refundStatusRaw) || !array_key_exists((int)$refundStatusRaw, self::REFUND_STATUS_TEXT)) {
                return ['error' => ['field' => 'refund_status', 'msg' => 'refund_status 仅支持 -1/0/1/2']];
            }
            $refundStatus = (int)$refundStatusRaw;
        }

        $typeRaw = trim((string)($params['type'] ?? ''));
        $type = null;
        if ($typeRaw !== '') {
            if (!preg_match('/^\d+$/', $typeRaw) || !array_key_exists((int)$typeRaw, self::TYPE_TEXT)) {
                return ['error' => ['field' => 'type', 'msg' => 'type 仅支持 1/2/3']];
            }
            $type = (int)$typeRaw;
        }

        foreach ([['start_time', (string)($params['start_time'] ?? '')], ['end_time', (string)($params['end_time'] ?? '')]] as [$f, $v]) {
            $v = trim($v);
            if ($v !== '' && strtotime($v) === false) {
                return ['error' => ['field' => $f, 'msg' => '时间格式须为 YYYY-MM-DD 或 YYYY-MM-DD HH:mm:ss']];
            }
        }

        // ---- 组装 where ----
        $where = ['a.is_del = 0'];
        $bind = [];
        $testIds = $this->testOrderIds();
        if ($testIds) {
            $where[] = 'a.order_id NOT IN (' . implode(',', $testIds) . ')';
        }
        $testMers = $this->testMerchantIds();
        if ($testMers) {
            $where[] = 'a.mer_id NOT IN (' . implode(',', $testMers) . ')';
        }
        if ($status > 0) {
            $where[] = 'a.status = ' . (int)$status;
        }
        if ($refundStatus !== null) {
            $where[] = 'a.refund_status = ' . (int)$refundStatus;
        }
        if ($type !== null) {
            $where[] = 'a.type = ' . (int)$type;
        }
        $merId = (int)($params['mer_id'] ?? 0);
        if ($merId > 0) {
            $where[] = 'a.mer_id = ' . $merId;
        }
        $startTime = trim((string)($params['start_time'] ?? ''));
        if ($startTime !== '') {
            $bind['st'] = (int)strtotime($startTime);
            $where[] = 'a.create_time >= :st';
        }
        $endTime = trim((string)($params['end_time'] ?? ''));
        if ($endTime !== '') {
            $bind['et'] = (int)strtotime($endTime) + (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endTime) ? 86399 : 0);
            $where[] = 'a.create_time <= :et';
        }
        $orderSn = trim((string)($params['order_sn'] ?? ''));
        $keyword = trim((string)($params['keyword'] ?? ''));
        if ($orderSn !== '') {
            $bind['osn'] = $orderSn;
            $where[] = 'o.order_sn = :osn';
        }
        if ($keyword !== '') {
            $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], $keyword) . '%';
            $bind['kw'] = $kw;
            $where[] = '(o.order_sn LIKE :kw OR a.refund_order_sn LIKE :kw OR m.mer_name LIKE :kw)';
        }

        // ===== 2026-12-23 B1 新增：状态多选 / 金额区间 =====
        //   状态多选与单值 status 互斥（控制器在多选时把 status 置 all），逐项原样进 IN ——
        //   本表 status 是扁平枚举 1..4，没有订单表那种 0/-2 的派生口径，所以可以安全 IN。
        $statusList = array_values(array_unique(array_filter(array_map('intval', (array)($params['status_list'] ?? [])), static function ($v) {
            return $v >= 1 && $v <= 4;
        })));
        if ($statusList) {
            $where[] = 'a.status IN (' . implode(',', $statusList) . ')';
        }
        // 金额区间：列 a.amount 是元（两位小数），与列表 amount 展示同口径
        if (isset($params['amount_min']) && $params['amount_min'] !== null) {
            $bind['amin'] = (float)$params['amount_min'];
            $where[] = 'a.amount >= :amin';
        }
        if (isset($params['amount_max']) && $params['amount_max'] !== null) {
            $bind['amax'] = (float)$params['amount_max'];
            $where[] = 'a.amount <= :amax';
        }

        $whereSql = implode(' AND ', $where);

        $from = "FROM `eb_" . self::TABLE . "` a
                 LEFT JOIN `eb_store_order` o ON o.order_id = a.order_id
                 LEFT JOIN `eb_merchant` m ON m.mer_id = a.mer_id
                 WHERE {$whereSql}";

        // ---- 列表（真分页：LIMIT/OFFSET 在 SQL 侧）----
        $rows = [];
        try {
            $rows = Db::query(
                "SELECT a.id AS after_sale_id, a.order_id, a.uid, a.mer_id, a.type, a.qty,
                        a.amount, a.approved_amount, a.reason, a.images, a.status, a.merchant_reply,
                        a.create_time, a.audit_time, a.refund_order_id, a.refund_order_sn,
                        a.refund_status, a.refund_fail_reason, a.refund_attempts, a.refund_time,
                        o.order_sn, o.pay_price, o.real_name, o.user_phone, o.status AS order_status, o.pay_time,
                        m.mer_name
                 {$from}
                 ORDER BY {$sortCol} {$dir}, a.id DESC
                 LIMIT {$pageSize} OFFSET {$offset}",
                $bind
            );
        } catch (\Throwable $e) {
            $degraded[] = 'refund.source.unavailable';
            $degradedDetail['refund.source.unavailable'] = '售后工单表不可读：' . mb_substr($e->getMessage(), 0, 120);
            return [
                'list' => [], 'total' => null, 'page' => $page, 'pageSize' => $pageSize, 'summary' => null,
                'caliber' => $this->caliber($t0, $statusRaw, $refundStatusRaw, $sort, $dir, $degradedDetail),
                'degraded' => array_values(array_unique($degraded)),
            ];
        }

        // ---- 总数（同 where/同 join；真值，不用 list 条数冒充）----
        $total = 0;
        try {
            $cnt = Db::query("SELECT COUNT(*) AS c {$from}", $bind);
            $total = (int)($cnt[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            $degraded[] = 'refund.total.unavailable';
            $degradedDetail['refund.total.unavailable'] = '总数统计失败，total 置 0 仅影响分页器';
        }

        // ---- 汇总（当前筛选全量）----
        $summary = null;
        try {
            $s = Db::query(
                "SELECT COUNT(*) AS order_count,
                        SUM(CASE WHEN a.status = 1 THEN 1 ELSE 0 END) AS pending_count,
                        SUM(CASE WHEN a.status = 2 THEN 1 ELSE 0 END) AS agreed_count,
                        SUM(CASE WHEN a.status = 3 THEN 1 ELSE 0 END) AS refused_count,
                        SUM(CASE WHEN a.status = 4 THEN 1 ELSE 0 END) AS cancelled_count,
                        SUM(CASE WHEN a.status = 2 AND a.refund_status = -1 THEN 1 ELSE 0 END) AS refund_failed_count,
                        SUM(CASE WHEN a.refund_status = 2 THEN 1 ELSE 0 END) AS refunded_count,
                        SUM(CAST(ROUND(a.amount * 100) AS SIGNED)) AS amount_cents,
                        SUM(CASE WHEN a.status = 2 THEN CAST(ROUND(COALESCE(NULLIF(a.approved_amount, 0), a.amount) * 100) AS SIGNED) ELSE 0 END) AS approved_cents
                 {$from}",
                $bind
            );
            $s = $s[0] ?? [];
            $summary = [
                'order_count' => (int)($s['order_count'] ?? 0),
                'pending_count' => (int)($s['pending_count'] ?? 0),
                'agreed_count' => (int)($s['agreed_count'] ?? 0),
                'refused_count' => (int)($s['refused_count'] ?? 0),
                'cancelled_count' => (int)($s['cancelled_count'] ?? 0),
                'refund_failed_count' => (int)($s['refund_failed_count'] ?? 0),
                'refunded_count' => (int)($s['refunded_count'] ?? 0),
                'amount_cents' => (int)($s['amount_cents'] ?? 0),
                'amount' => $this->centsToAmount((int)($s['amount_cents'] ?? 0)),
                'approved_cents' => (int)($s['approved_cents'] ?? 0),
                'approved_amount' => $this->centsToAmount((int)($s['approved_cents'] ?? 0)),
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'refund.summary.unavailable';
            $degradedDetail['refund.summary.unavailable'] = '汇总统计失败';
        }

        // ---- 行组装（脱敏 + 文案 + 行级 degrade）----
        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->toRow($r);
        }
        /* 2026-12-19（订单 990940）：行级补「自动退款 / 可登记 / 可确认」判定，
           让页面不用再靠 refund_status 猜 —— 微信自动退款的单不许出现「确认到账」按钮。 */
        $list = $this->decorateAutoRefund($list);

        return [
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'summary' => $summary,
            'caliber' => $this->caliber($t0, $statusRaw, $refundStatusRaw, $sort, $dir, $degradedDetail),
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    // ==================================================================
    // 行组装
    // ==================================================================

    /**
     * 行级补充判定（只读、按页批量查，不做 N+1）：
     *   · register_count     本工单的登记单数（state=1 待确认 / state=2 已确认）
     *   · can_register       已同意 + 待退款/失败 + 无自动退款 → 可登记
     *   · can_confirm_register  refund_status=1 且**真有待确认登记单** → 可确认到账
     *   · auto_refunded      系统（微信 B2b）自动原路退款：refund_status∈{1,2} 且没有登记单
     *   · auto_refund_state  done=已退款 / processing=退款中 / null
     *   · refund_channel     自动退款渠道（微信系支付=wechat，否则 other）
     *
     * 任何查询失败都不猜测、不改原行（宁可让前端回退到旧口径，也不造假状态）。
     */
    private function decorateAutoRefund(array $list): array
    {
        if (!$list) {
            return $list;
        }
        $ids = [];
        $orderIds = [];
        foreach ($list as $row) {
            $rs = (int)($row['refund_status'] ?? 0);
            if (in_array($rs, [AfterSaleRepository::REFUND_PROCESSING, AfterSaleRepository::REFUND_DONE], true)) {
                $ids[] = (int)($row['after_sale_id'] ?? 0);
                $orderIds[] = (int)($row['order_id'] ?? 0);
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));
        $orderIds = array_values(array_unique(array_filter($orderIds)));

        $registerState = [];
        if ($ids) {
            try {
                $regRows = Db::name(V6RefundRegisterService::TABLE)
                    ->whereIn('after_sale_id', $ids)
                    ->whereIn('state', [V6RefundRegisterService::STATE_REGISTERED, V6RefundRegisterService::STATE_CONFIRMED])
                    ->field('after_sale_id,state')
                    ->select()->toArray();
                foreach ($regRows as $r) {
                    $aid = (int)$r['after_sale_id'];
                    /* 同一工单同时有多条时，以「待确认」优先（它决定能不能点确认到账） */
                    $st = (int)$r['state'];
                    if (!isset($registerState[$aid]) || $st === V6RefundRegisterService::STATE_REGISTERED) {
                        $registerState[$aid] = $st;
                    }
                }
            } catch (\Throwable $e) {
                return $list;
            }
        }

        $payTypes = [];
        if ($orderIds) {
            try {
                $orderRows = Db::name('store_order')->whereIn('order_id', $orderIds)
                    ->field('order_id,pay_type')->select()->toArray();
                foreach ($orderRows as $r) {
                    $payTypes[(int)$r['order_id']] = (int)$r['pay_type'];
                }
            } catch (\Throwable $e) {
                $payTypes = [];
            }
        }

        foreach ($list as &$row) {
            $aid = (int)($row['after_sale_id'] ?? 0);
            $rs = (int)($row['refund_status'] ?? 0);
            $status = (int)($row['status'] ?? 0);
            $hasRegister = isset($registerState[$aid]);
            $registerPending = $hasRegister && (int)$registerState[$aid] === V6RefundRegisterService::STATE_REGISTERED;
            $auto = in_array($rs, [AfterSaleRepository::REFUND_PROCESSING, AfterSaleRepository::REFUND_DONE], true)
                && !$hasRegister;
            $wechat = in_array($payTypes[(int)($row['order_id'] ?? 0)] ?? 0, V6RefundRegisterService::WECHAT_PAY_TYPES, true);

            $row['register_count'] = $hasRegister ? 1 : 0;
            $row['can_register'] = ($status === AfterSaleRepository::ST_AGREE
                && in_array($rs, [AfterSaleRepository::REFUND_NONE, AfterSaleRepository::REFUND_FAIL], true)
                && !$auto) ? 1 : 0;
            $row['can_confirm_register'] = ($status === AfterSaleRepository::ST_AGREE
                && $rs === AfterSaleRepository::REFUND_PROCESSING
                && $registerPending) ? 1 : 0;
            $row['auto_refunded'] = $auto ? 1 : 0;
            $row['auto_refund_state'] = $auto
                ? ($rs === AfterSaleRepository::REFUND_DONE ? 'done' : 'processing')
                : null;
            $row['refund_channel'] = $wechat ? 'wechat' : ($auto ? 'other' : null);
            $row['refund_channel_text'] = $wechat ? '微信原路退回' : ($auto ? '原路退回' : null);
        }
        unset($row);
        return $list;
    }

    private function toRow(array $r): array
    {
        $rowDegraded = [];

        $status = (int)($r['status'] ?? 0);
        $statusText = self::STATUS_TEXT[$status] ?? null;
        if ($statusText === null) {
            $statusText = '未知状态';
            $rowDegraded[] = 'refund.status.unknown';
        }

        $refundStatus = (int)($r['refund_status'] ?? 0);
        $refundStatusText = self::REFUND_STATUS_TEXT[$refundStatus] ?? null;
        if ($refundStatusText === null) {
            $refundStatusText = '未知退款状态';
            $rowDegraded[] = 'refund.refund_status.unknown';
        }

        $type = (int)($r['type'] ?? 0);
        $typeText = self::TYPE_TEXT[$type] ?? null;
        if ($typeText === null) {
            $typeText = '其他理赔';
            $rowDegraded[] = 'refund.type.unknown';
        }

        $orderSn = trim((string)($r['order_sn'] ?? ''));
        if ($orderSn === '') {
            $rowDegraded[] = 'refund.order.missing';
            $orderSn = null;
        }

        $afterSaleId = (int)($r['after_sale_id'] ?? 0);
        $refundOrderSn = trim((string)($r['refund_order_sn'] ?? ''));
        $ticketSn = $refundOrderSn !== '' ? $refundOrderSn : ('AS' . str_pad((string)$afterSaleId, 8, '0', STR_PAD_LEFT));

        $amountCents = $this->toCents($r['amount'] ?? null);
        $approvedCents = $this->toCents($r['approved_amount'] ?? null);

        return [
            'after_sale_id' => $afterSaleId,
            'ticket_sn' => $ticketSn,
            'refund_order_id' => (int)($r['refund_order_id'] ?? 0),
            'refund_order_sn' => $refundOrderSn !== '' ? $refundOrderSn : null,
            'order_id' => (int)($r['order_id'] ?? 0),
            'order_sn' => $orderSn,
            'order_status' => isset($r['order_status']) ? (int)$r['order_status'] : null,
            'order_pay_price' => V6Support::moneyOrNull($r['pay_price'] ?? null),
            'order_pay_time' => $this->ts($r['pay_time'] ?? null),
            'mer_id' => (int)($r['mer_id'] ?? 0),
            'mer_name' => $this->str($r['mer_name'] ?? null),
            'uid' => (int)($r['uid'] ?? 0),
            'buyer_name' => V6Support::maskName((string)($r['real_name'] ?? '')),
            'buyer_phone' => V6Support::maskPhone((string)($r['user_phone'] ?? '')),
            'type' => $type,
            'type_text' => $typeText,
            'qty' => (int)($r['qty'] ?? 0),
            'amount_cents' => $amountCents,
            'amount' => $amountCents === null ? null : $this->centsToAmount($amountCents),
            'approved_amount_cents' => $approvedCents,
            'approved_amount' => $approvedCents === null ? null : $this->centsToAmount($approvedCents),
            'reason' => $this->str($r['reason'] ?? null),
            'merchant_reply' => $this->str($r['merchant_reply'] ?? null),
            'images' => V6Support::images($r['images'] ?? null),
            'status' => $status,
            'status_text' => $statusText,
            'refund_status' => $refundStatus,
            'refund_status_text' => $refundStatusText,
            'refund_fail_reason' => $this->str($r['refund_fail_reason'] ?? null),
            'refund_attempts' => (int)($r['refund_attempts'] ?? 0),
            'refund_time' => $this->ts($r['refund_time'] ?? null),
            'create_time' => $this->intTs($r['create_time'] ?? null),
            'audit_time' => $this->intTs($r['audit_time'] ?? null),
            'degraded' => array_values(array_unique($rowDegraded)),
        ];
    }

    /** 整数分 → 两位小数字符串（纯整数运算，不走浮点） */
    private function centsToAmount(int $cents): string
    {
        $neg = $cents < 0;
        $c = $neg ? -$cents : $cents;
        $out = intdiv($c, 100) . '.' . str_pad((string)($c % 100), 2, '0', STR_PAD_LEFT);
        return $neg ? '-' . $out : $out;
    }

    /** 元（decimal 字符串）→ 整数分（不走浮点） */
    private function toCents($v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = trim((string)$v);
        if (!preg_match('/^-?\d+(\.\d+)?$/', $s)) {
            return null;
        }
        $neg = $s[0] === '-';
        if ($neg) {
            $s = substr($s, 1);
        }
        $p = explode('.', $s, 2);
        $cents = ((int)$p[0]) * 100 + (int)str_pad(substr($p[1] ?? '', 0, 2), 2, '0');
        return $neg ? -$cents : $cents;
    }

    private function intTs($v): ?string
    {
        $ts = (int)$v;
        if ($ts <= 0) {
            return null;
        }
        return date('Y-m-d H:i:s', $ts);
    }

    private function ts($v): ?string
    {
        if ($v === null || $v === '' || $v === '0000-00-00 00:00:00') {
            return null;
        }
        return (string)$v;
    }

    private function str($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string)$v);
        return $s === '' ? null : $s;
    }

    private function testOrderIds(): array
    {
        try {
            return array_values(array_map('intval', TestDataIsolationService::testOrderIds()));
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function testMerchantIds(): array
    {
        try {
            return array_values(array_map('intval', TestDataIsolationService::testMerchantIds()));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 口径声明（前端/文档/验收同一份） */
    private function caliber(float $t0, string $status, string $refundStatus, string $sort, string $dir, array $detail): array
    {
        return [
            'version' => 'v6w1.20261218',
            'timezone' => V6Support::TZ,
            'source' => 'eb_meishida_after_sale（售后/理赔工单）+ eb_store_order + eb_merchant',
            'status_map' => self::STATUS_TEXT,
            // 2026-12-18 GAP-2：把「后端认哪些 status 值」显式回给前端，便于页签自检/纠偏
            'status_accepted' => array_values(array_unique(array_merge(array_keys(self::STATUS_ALIAS), array_keys(self::LEGACY_STATUS_ALIAS)))),
            'status_tolerance' => '未知 status → 200 + 空列表 + degraded(refund.status.unknown)；旧码 0 → 1 并标 degraded(refund.status.legacy_code)',
            'refund_status_map' => self::REFUND_STATUS_TEXT,
            'type_map' => self::TYPE_TEXT,
            'time_rule' => 'create_time/audit_time 为 int 秒时间戳，已转 Asia/Shanghai 字面值；refund_time 为 datetime 原值',
            'amount_rule' => 'amount/approved_amount 来自工单（元，两位小数）；*_cents 为整数分；含运费不含税口径与订单实付一致',
            'refund_rule' => '退款执行状态取 refund_status：-1 退款失败 / 0 待退款 / 1 退款中 / 2 已退款',
            'test_rule' => '排除配置测试单(profit.test_order_ids)与测试商户(test.merchant_ids)',
            'pii' => '买家姓名仅首字、手机号 3+4 脱敏（本接口不返回完整手机号）',
            'keyword_rule' => 'keyword 模糊匹配 订单号/退款单号/商户名；order_sn 为精确匹配',
            'sort' => $sort,
            'order' => strtolower($dir),
            'status_filter' => $status,
            'refund_status_filter' => $refundStatus !== '' ? $refundStatus : 'all',
            'degraded_detail' => $detail,
            'server_time' => V6Support::nowString(),
            'took_ms' => round((microtime(true) - $t0) * 1000, 2),
        ];
    }
}
