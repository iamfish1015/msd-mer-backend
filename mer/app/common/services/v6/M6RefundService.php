<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端售后/退款工单（只读）
// |   GET /m6/api/refund/list    本店退款/售后单列表 + 各状态计数
// |   GET /m6/api/refund/detail  本店退款/售后单详情（订单/商品/凭证/处理记录）
// +----------------------------------------------------------------------
// | 真源：eb_meishida_after_sale（售后/理赔工单，唯一退款真实表；
// |       退款执行单在 eb_store_refund_order，通过 refund_order_id 关联展示，不单独成行）
// |   LEFT JOIN eb_store_order（订单号/实付/买家脱敏）
// | 越权红线：mer_id **只来自 token 上下文**（V6MerchantAuthMiddleware 注入），
// |   本类所有 SQL 强制 `a.mer_id = :mer`；不接受前端传 mer_id 改范围。
// |   跨店访问（工单 mer_id ≠ token mer_id）由控制器判 403；不存在判 404（同构）。
// | 码表（与 /v6/api/refund/list 同源，AfterSaleRepository 常量）：
// |   status      1 待商家审核 / 2 已同意 / 3 已拒绝 / 4 已撤销
// |   refund_status -1 退款失败 / 0 待退款(含待人工) / 1 退款中 / 2 已退款
// |   type        1 货损理赔 / 2 少件理赔 / 3 其他理赔
// | 口径纪律：缺数据 null + degraded，禁 0 兜底；buyer 姓名/手机号脱敏；金额两位小数字符串。
// | 只读：本类只有 SELECT，不写库、不写审计。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\AfterSaleRepository;
use app\common\services\meishida\TestDataIsolationService;
use think\exception\ValidateException;
use think\facade\Db;

class M6RefundService
{
    /** 工单表（Db::query 里需手写 eb_ 前缀） */
    public const TABLE = V6RefundService::TABLE;

    /** 工单状态文案（与平台端同一常量，不复制） */
    public const STATUS_TEXT = V6RefundService::STATUS_TEXT;

    /** 退款执行状态文案（同源） */
    public const REFUND_STATUS_TEXT = V6RefundService::REFUND_STATUS_TEXT;

    /** 理赔类型文案（同源） */
    public const TYPE_TEXT = V6RefundService::TYPE_TEXT;

    /** status 入参别名（与平台端 acceptance 一致） */
    private const STATUS_ALIAS = [
        'all' => 0,
        '1' => 1, '2' => 2, '3' => 3, '4' => 4,
        'pending' => 1, 'wait' => 1,
        'agree' => 2, 'agreed' => 2,
        'refuse' => 3, 'refused' => 3, 'reject' => 3, 'rejected' => 3,
        'cancel' => 4, 'cancelled' => 4, 'canceled' => 4,
    ];

    /** 旧码表兼容：0（旧「待处理」）→ 1（待商家审核），并声明 degraded */
    private const LEGACY_STATUS_ALIAS = ['0' => 1];

    /** 合计/汇总口径版本（前端、文档、验收同一份） */
    public const CALIBER_VERSION = 'm6refund.20261219';

    private const SORTABLE = [
        'create_time' => 'a.create_time',
        'audit_time' => 'a.audit_time',
        'amount' => 'a.amount',
        'status' => 'a.status',
        'after_sale_id' => 'a.id',
    ];

    // ==================================================================
    // 列表
    // ==================================================================

    /**
     * 本店售后/退款单列表。
     *
     * @param int   $merId  token 上下文 mer_id（必填，>0）
     * @param array $params page/pageSize/status/keyword/type/refund_status/start_time/end_time/sort/order
     * @return array{data:?array,error:?array,degraded:array}
     */
    public function list(int $merId, array $params): array
    {
        $t0 = microtime(true);
        $degraded = [];
        $degradedDetail = [];

        if ($merId <= 0) {
            return ['data' => null, 'error' => ['http' => 403, 'code' => 'TENANT_MISMATCH', 'message' => '缺少商户上下文', 'data' => ['missing' => 'mer.scope']], 'degraded' => []];
        }

        $page = max(1, (int)($params['page'] ?? 1));
        $pageSize = min(V6Support::PAGE_MAX, max(1, (int)($params['pageSize'] ?? V6Support::PAGE_DEFAULT)));
        $offset = ($page - 1) * $pageSize;
        $sort = (string)($params['sort'] ?? 'create_time');
        if (!isset(self::SORTABLE[$sort])) {
            $sort = 'create_time';
        }
        $sortCol = self::SORTABLE[$sort];
        $dir = strtolower((string)($params['order'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';

        // ---- status（软容错，口径与平台端一致：未知 → 200 + 空列表 + degraded）----
        $statusRaw = strtolower(trim((string)($params['status'] ?? 'all')));
        if ($statusRaw === '') {
            $statusRaw = 'all';
        }
        if (array_key_exists($statusRaw, self::STATUS_ALIAS)) {
            $status = self::STATUS_ALIAS[$statusRaw];
        } elseif (array_key_exists($statusRaw, self::LEGACY_STATUS_ALIAS)) {
            $status = self::LEGACY_STATUS_ALIAS[$statusRaw];
            $degraded[] = 'refund.status.legacy_code';
            $degradedDetail['refund.status.legacy_code'] = 'status「' . $statusRaw . '」为旧码表，已按 1=待商家审核 处理';
        } else {
            $degraded[] = 'refund.status.unknown';
            $degradedDetail['refund.status.unknown'] = '不支持的 status「' . mb_substr($statusRaw, 0, 32)
                . '」；已返回空列表（total=null），未按任何状态过滤';
            return [
                'data' => V6Support::pageEnvelope([], 0, $page, $pageSize, [
                    'total' => null,
                    'summary' => null,
                    'caliber' => $this->caliber($t0, $merId, $statusRaw, '', '', $sort, $dir, $degradedDetail),
                ]),
                'error' => null,
                'degraded' => array_values(array_unique($degraded)),
            ];
        }

        // ---- refund_status / type（严格 400）----
        $refundStatusRaw = trim((string)($params['refund_status'] ?? ''));
        $refundStatus = null;
        if ($refundStatusRaw !== '') {
            if (!preg_match('/^-?\d+$/', $refundStatusRaw) || !array_key_exists((int)$refundStatusRaw, self::REFUND_STATUS_TEXT)) {
                return ['data' => null, 'error' => ['http' => 400, 'code' => 'PARAM_INVALID', 'message' => 'refund_status 仅支持 -1/0/1/2', 'data' => ['field' => 'refund_status']], 'degraded' => []];
            }
            $refundStatus = (int)$refundStatusRaw;
        }

        $typeRaw = trim((string)($params['type'] ?? ''));
        $type = null;
        if ($typeRaw !== '') {
            if (!preg_match('/^\d+$/', $typeRaw) || !array_key_exists((int)$typeRaw, self::TYPE_TEXT)) {
                return ['data' => null, 'error' => ['http' => 400, 'code' => 'PARAM_INVALID', 'message' => 'type 仅支持 1/2/3', 'data' => ['field' => 'type']], 'degraded' => []];
            }
            $type = (int)$typeRaw;
        }

        foreach ([['start_time', (string)($params['start_time'] ?? '')], ['end_time', (string)($params['end_time'] ?? '')]] as [$f, $v]) {
            $v = trim($v);
            if ($v !== '' && strtotime($v) === false) {
                return ['data' => null, 'error' => ['http' => 400, 'code' => 'PARAM_INVALID', 'message' => '时间格式须为 YYYY-MM-DD 或 YYYY-MM-DD HH:mm:ss', 'data' => ['field' => $f]], 'degraded' => []];
            }
        }

        // ---- 组装 where（mer_id 强制来自 token）----
        $whereBase = ['a.is_del = 0', 'a.mer_id = :mer'];
        $bind = ['mer' => $merId];
        $testIds = $this->testOrderIds();
        if ($testIds) {
            $whereBase[] = 'a.order_id NOT IN (' . implode(',', $testIds) . ')';
        }
        if ($type !== null) {
            $whereBase[] = 'a.type = ' . (int)$type;
        }
        if ($refundStatus !== null) {
            $whereBase[] = 'a.refund_status = ' . (int)$refundStatus;
        }
        $startTime = trim((string)($params['start_time'] ?? ''));
        if ($startTime !== '') {
            $bind['st'] = (int)strtotime($startTime);
            $whereBase[] = 'a.create_time >= :st';
        }
        $endTime = trim((string)($params['end_time'] ?? ''));
        if ($endTime !== '') {
            $bind['et'] = (int)strtotime($endTime) + (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endTime) ? 86399 : 0);
            $whereBase[] = 'a.create_time <= :et';
        }
        $keyword = trim((string)($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], $keyword) . '%';
            // 注意：同一命名占位符不能在原生 prepare 里复用两次 → 用 kw1/kw2 两个绑定
            $bind['kw1'] = $kw;
            $bind['kw2'] = $kw;
            $parts = ['o.order_sn LIKE :kw1', 'a.refund_order_sn LIKE :kw2'];
            if (preg_match('/^\d+$/', $keyword)) {
                $bind['kid'] = (int)$keyword;
                $parts[] = 'a.id = :kid';
            }
            $whereBase[] = '(' . implode(' OR ', $parts) . ')';
        }

        $whereSql = implode(' AND ', $whereBase);
        $whereFiltered = $whereBase;
        if ($status > 0) {
            $whereFiltered[] = 'a.status = ' . (int)$status;
        }
        $whereFilteredSql = implode(' AND ', $whereFiltered);

        $fromBase = "FROM `eb_" . self::TABLE . "` a
                 LEFT JOIN `eb_store_order` o ON o.order_id = a.order_id";

        // ---- 列表（真分页）----
        $rows = [];
        try {
            $rows = Db::query(
                "SELECT a.id AS after_sale_id, a.order_id, a.order_product_id, a.uid, a.mer_id, a.type, a.qty,
                        a.amount, a.approved_amount, a.reason, a.images, a.status, a.merchant_reply,
                        a.create_time, a.audit_time, a.refund_order_id, a.refund_order_sn,
                        a.refund_status, a.refund_fail_reason, a.refund_attempts, a.refund_time,
                        o.order_sn, o.pay_price, o.total_num AS order_total_num, o.real_name, o.user_phone,
                        o.status AS order_status, o.pay_time
                 {$fromBase}
                 WHERE {$whereFilteredSql}
                 ORDER BY {$sortCol} {$dir}, a.id DESC
                 LIMIT {$pageSize} OFFSET {$offset}",
                $bind
            );
        } catch (\Throwable $e) {
            $degraded[] = 'refund.source.unavailable';
            $degradedDetail['refund.source.unavailable'] = '售后工单表不可读：' . mb_substr($e->getMessage(), 0, 120);
            return [
                'data' => V6Support::pageEnvelope([], 0, $page, $pageSize, [
                    'total' => null,
                    'summary' => null,
                    'caliber' => $this->caliber($t0, $merId, $statusRaw, $refundStatusRaw, $keyword, $sort, $dir, $degradedDetail),
                ]),
                'error' => null,
                'degraded' => array_values(array_unique($degraded)),
            ];
        }

        // ---- 总数（与 list 完全同 where/同 join）----
        $total = 0;
        try {
            $cnt = Db::query("SELECT COUNT(*) AS c {$fromBase} WHERE {$whereFilteredSql}", $bind);
            $total = (int)($cnt[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            $degraded[] = 'refund.total.unavailable';
            $degradedDetail['refund.total.unavailable'] = '总数统计失败，total 置 0 仅影响分页器';
        }

        // ---- 汇总：**不含 status 过滤**（页签计数要看到各状态真实数量），其余筛选条件保持一致 ----
        $summary = null;
        try {
            $s = Db::query(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN a.status = 1 THEN 1 ELSE 0 END) AS pending_count,
                        SUM(CASE WHEN a.status = 2 THEN 1 ELSE 0 END) AS agreed_count,
                        SUM(CASE WHEN a.status = 3 THEN 1 ELSE 0 END) AS refused_count,
                        SUM(CASE WHEN a.status = 4 THEN 1 ELSE 0 END) AS cancelled_count,
                        SUM(CASE WHEN a.status = 2 AND a.refund_status = -1 THEN 1 ELSE 0 END) AS refund_failed_count,
                        SUM(CASE WHEN a.refund_status = 1 THEN 1 ELSE 0 END) AS refund_processing_count,
                        SUM(CASE WHEN a.refund_status = 2 THEN 1 ELSE 0 END) AS refunded_count,
                        SUM(CAST(ROUND(a.amount * 100) AS SIGNED)) AS amount_cents,
                        SUM(CASE WHEN a.status = 2 THEN CAST(ROUND(COALESCE(NULLIF(a.approved_amount, 0), a.amount) * 100) AS SIGNED) ELSE 0 END) AS approved_cents
                 {$fromBase}
                 WHERE {$whereSql}",
                $bind
            );
            $s = $s[0] ?? [];
            $summary = [
                'total' => (int)($s['total'] ?? 0),
                'pending_count' => (int)($s['pending_count'] ?? 0),
                'agreed_count' => (int)($s['agreed_count'] ?? 0),
                'refused_count' => (int)($s['refused_count'] ?? 0),
                'cancelled_count' => (int)($s['cancelled_count'] ?? 0),
                'refund_failed_count' => (int)($s['refund_failed_count'] ?? 0),
                'refund_processing_count' => (int)($s['refund_processing_count'] ?? 0),
                'refunded_count' => (int)($s['refunded_count'] ?? 0),
                'amount_cents' => (int)($s['amount_cents'] ?? 0),
                'amount' => self::centsToAmount((int)($s['amount_cents'] ?? 0)),
                'approved_cents' => (int)($s['approved_cents'] ?? 0),
                'approved_amount' => self::centsToAmount((int)($s['approved_cents'] ?? 0)),
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'refund.summary.unavailable';
            $degradedDetail['refund.summary.unavailable'] = '汇总统计失败';
        }

        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->toRow($r);
        }

        return [
            'data' => V6Support::pageEnvelope($list, $total, $page, $pageSize, [
                'summary' => $summary,
                'caliber' => $this->caliber($t0, $merId, $statusRaw, $refundStatusRaw, $keyword, $sort, $dir, $degradedDetail),
            ]),
            'error' => null,
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    // ==================================================================
    // 详情
    // ==================================================================

    /**
     * 本店售后/退款单详情。
     *
     * @param int  $merId       token 上下文 mer_id
     * @param int  $afterSaleId 工单 id
     * @param bool $canAudit    是否持有 after_sale.audit（决定 can_decide）
     * @return array{found:bool,reason:?string,data:?array,degraded:array}
     *         reason: not_found（不存在）| cross_tenant（跨店）| invalid（缺参/非法）
     */
    public function detail(int $merId, int $afterSaleId, bool $canAudit): array
    {
        if ($merId <= 0 || $afterSaleId <= 0) {
            return ['found' => false, 'reason' => 'invalid', 'data' => null, 'degraded' => []];
        }

        // 先做归属判定（不用 platformDetail 前先判，避免把「别人的单」的字段带出来）
        $own = null;
        try {
            $own = Db::name(self::TABLE)->where('id', $afterSaleId)->where('is_del', 0)->field('id,mer_id,status')->find();
        } catch (\Throwable $e) {
            return ['found' => false, 'reason' => 'not_found', 'data' => null, 'degraded' => ['refund.detail.source.unavailable']];
        }
        if (!$own) {
            return ['found' => false, 'reason' => 'not_found', 'data' => null, 'degraded' => []];
        }
        if ((int)$own['mer_id'] !== $merId) {
            return ['found' => false, 'reason' => 'cross_tenant', 'data' => null, 'degraded' => []];
        }

        /** @var AfterSaleRepository $repo */
        $repo = app()->make(AfterSaleRepository::class);
        try {
            $row = $repo->platformDetail($afterSaleId);
        } catch (ValidateException $e) {
            return ['found' => false, 'reason' => 'not_found', 'data' => null, 'degraded' => []];
        } catch (\Throwable $e) {
            return ['found' => false, 'reason' => 'not_found', 'data' => null, 'degraded' => ['refund.detail.source.unavailable']];
        }
        if (!is_array($row) || !$row) {
            return ['found' => false, 'reason' => 'not_found', 'data' => null, 'degraded' => []];
        }
        // 二次校验（防 TOCTOU：读明细期间被改 mer_id 的极端情况）
        if ((int)($row['mer_id'] ?? 0) !== $merId) {
            return ['found' => false, 'reason' => 'cross_tenant', 'data' => null, 'degraded' => []];
        }

        $degraded = [];
        $status = (int)($row['status'] ?? 0);
        $statusText = self::STATUS_TEXT[$status] ?? null;
        if ($statusText === null) {
            $degraded[] = 'refund.status.unknown';
        }
        $refundStatus = (int)($row['refund_status'] ?? 0);
        $refundStatusText = self::REFUND_STATUS_TEXT[$refundStatus] ?? null;
        if ($refundStatusText === null) {
            $degraded[] = 'refund.refund_status.unknown';
        }
        $type = (int)($row['type'] ?? 0);
        $typeText = self::TYPE_TEXT[$type] ?? null;
        if ($typeText === null) {
            $degraded[] = 'refund.type.unknown';
        }

        $refundOrderSn = trim((string)($row['refund_order_sn'] ?? ''));
        $ticketSn = $refundOrderSn !== '' ? $refundOrderSn : ('AS' . str_pad((string)$afterSaleId, 8, '0', STR_PAD_LEFT));
        $images = V6Support::images($row['images'] ?? null);

        $order = $this->orderBlock($row, $degraded);
        $items = $this->itemsBlock($row, $degraded);
        $refundOrder = null;
        if (!empty($row['refund_order']) && is_array($row['refund_order'])) {
            $ro = $row['refund_order'];
            $refundOrder = [
                'refund_order_id' => (int)($ro['refund_order_id'] ?? 0),
                'refund_order_sn' => (string)($ro['refund_order_sn'] ?? '') ?: null,
                'refund_price' => V6Support::moneyOrNull($ro['refund_price'] ?? null),
                'status' => (int)($ro['status'] ?? 0),
                'status_text' => (string)($ro['status_text'] ?? '') ?: null,
                'fail_message' => V6Pii::text($ro['fail_message'] ?? '', 200),
                'create_time' => (string)($ro['create_time'] ?? '') ?: null,
                'status_time' => (string)($ro['status_time'] ?? '') ?: null,
            ];
        } else {
            $degraded[] = 'refund.refund_order.missing';
        }

        $records = $this->records($row, $statusText, $refundStatusText, $refundOrder);

        $data = [
            'after_sale_id' => $afterSaleId,
            'refund_id' => $afterSaleId,
            'ticket_sn' => $ticketSn,
            'refund_order_id' => (int)($row['refund_order_id'] ?? 0),
            'refund_order_sn' => $refundOrderSn !== '' ? $refundOrderSn : null,
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'buyer_name' => V6Pii::name($row['buyer_name'] ?? ''),
            'buyer_phone' => V6Pii::phone($row['buyer_phone'] ?? ''),
            'type' => $type,
            'type_text' => $typeText,
            'qty' => (int)($row['qty'] ?? 0),
            'amount' => V6Support::moneyOrNull($row['amount'] ?? null),
            'approved_amount' => V6Support::moneyOrNull($row['approved_amount'] ?? null),
            'reason' => trim((string)($row['reason'] ?? '')) ?: null,
            'merchant_reply' => V6Pii::text($row['merchant_reply'] ?? '', 200),
            'images' => $images,
            'image_count' => count($images),
            'status' => $status,
            'status_text' => $statusText,
            'refund_status' => $refundStatus,
            'refund_status_text' => $refundStatusText,
            'refund_fail_reason' => V6Pii::text($row['refund_fail_reason'] ?? '', 200),
            'refund_attempts' => (int)($row['refund_attempts'] ?? 0),
            'refund_time' => (string)($row['refund_time_text'] ?? '') ?: null,
            'create_time' => (string)($row['create_time_text'] ?? '') ?: null,
            'audit_time' => (string)($row['audit_time_text'] ?? '') ?: null,
            'can_decide' => ($status === AfterSaleRepository::ST_WAIT) && $canAudit,
            'can_retry' => (bool)($row['can_retry'] ?? false) && $canAudit,
            'order' => $order,
            'items' => $items,
            'refund_order' => $refundOrder,
            'records' => $records,
            'pii_masked' => 1,
            'degraded' => array_values(array_unique($degraded)),
        ];

        return ['found' => true, 'reason' => null, 'data' => $data, 'degraded' => array_values(array_unique($degraded))];
    }

    // ==================================================================
    // 行/区块组装
    // ==================================================================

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
        }
        $amountCents = self::toCents($r['amount'] ?? null);
        $approvedCents = self::toCents($r['approved_amount'] ?? null);
        $afterSaleId = (int)($r['after_sale_id'] ?? 0);
        $refundOrderSn = trim((string)($r['refund_order_sn'] ?? ''));

        return [
            'after_sale_id' => $afterSaleId,
            'ticket_sn' => $refundOrderSn !== '' ? $refundOrderSn : ('AS' . str_pad((string)$afterSaleId, 8, '0', STR_PAD_LEFT)),
            'refund_order_id' => (int)($r['refund_order_id'] ?? 0),
            'refund_order_sn' => $refundOrderSn !== '' ? $refundOrderSn : null,
            'order_id' => (int)($r['order_id'] ?? 0),
            'order_sn' => $orderSn !== '' ? $orderSn : null,
            'order_status' => isset($r['order_status']) ? (int)$r['order_status'] : null,
            'order_status_text' => isset($r['order_status']) ? (V6OrderService::STATUS_TEXT[(int)$r['order_status']] ?? null) : null,
            'order_total_num' => isset($r['order_total_num']) ? (int)$r['order_total_num'] : null,
            'order_pay_price' => V6Support::moneyOrNull($r['pay_price'] ?? null),
            'order_pay_time' => self::ts($r['pay_time'] ?? null),
            'order_product_id' => (int)($r['order_product_id'] ?? 0),
            'mer_id' => (int)($r['mer_id'] ?? 0),
            'uid' => (int)($r['uid'] ?? 0),
            'buyer_name' => V6Pii::name($r['real_name'] ?? ''),
            'buyer_phone' => V6Pii::phone($r['user_phone'] ?? ''),
            'type' => $type,
            'type_text' => $typeText,
            'qty' => (int)($r['qty'] ?? 0),
            'amount_cents' => $amountCents,
            'amount' => $amountCents === null ? null : self::centsToAmount($amountCents),
            'approved_amount_cents' => $approvedCents,
            'approved_amount' => $approvedCents === null ? null : self::centsToAmount($approvedCents),
            'reason' => self::str($r['reason'] ?? null),
            'merchant_reply' => V6Pii::text($r['merchant_reply'] ?? '', 200),
            'images' => V6Support::images($r['images'] ?? null),
            'image_count' => count(V6Support::images($r['images'] ?? null)),
            'status' => $status,
            'status_text' => $statusText,
            'refund_status' => $refundStatus,
            'refund_status_text' => $refundStatusText,
            'refund_fail_reason' => V6Pii::text($r['refund_fail_reason'] ?? '', 200),
            'refund_attempts' => (int)($r['refund_attempts'] ?? 0),
            'refund_time' => self::ts($r['refund_time'] ?? null),
            'create_time' => self::intTs($r['create_time'] ?? null),
            'audit_time' => self::intTs($r['audit_time'] ?? null),
            'can_decide' => $status === AfterSaleRepository::ST_WAIT,
            'degraded' => array_values(array_unique($rowDegraded)),
        ];
    }

    private function orderBlock(array $row, array &$degraded): array
    {
        $orderSn = trim((string)($row['order_sn'] ?? ''));
        if ($orderSn === '') {
            $degraded[] = 'refund.order.missing';
        }
        $orderStatus = isset($row['order_status']) ? (int)$row['order_status'] : null;
        return [
            'order_id' => (int)($row['order_id'] ?? 0),
            'order_sn' => $orderSn !== '' ? $orderSn : null,
            'order_status' => $orderStatus,
            'order_status_text' => $orderStatus !== null ? (V6OrderService::STATUS_TEXT[$orderStatus] ?? null) : null,
            'order_pay_price' => V6Support::moneyOrNull($row['order_pay_price'] ?? null),
            'order_pay_type' => (int)($row['order_pay_type'] ?? 0),
            'order_num' => (int)($row['order_num'] ?? 0),
        ];
    }

    /** 商品块：订单明细（退款/售后单本身不带商品行，按订单 + order_product_id 取真实商品） */
    private function itemsBlock(array $row, array &$degraded): array
    {
        $orderId = (int)($row['order_id'] ?? 0);
        if ($orderId <= 0) {
            $degraded[] = 'refund.items.unavailable';
            return ['list' => [], 'total' => 0, 'amount' => null, 'degraded' => ['refund.items.unavailable']];
        }
        $orderProductId = (int)($row['order_product_id'] ?? 0);
        try {
            $q = Db::name('store_order_product')->where('order_id', $orderId);
            if ($orderProductId > 0) {
                $q->where('order_product_id', $orderProductId);
            }
            // 注意：eb_store_order_product 没有 store_name/image 列（商品快照在 cart_info JSON 的 product 节点）
            $rows = $q->field('order_product_id,product_id,product_sku,product_price,total_price,product_num,is_refund,refund_num,cart_info')->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'refund.items.unavailable';
            return ['list' => [], 'total' => 0, 'amount' => null, 'degraded' => ['refund.items.unavailable']];
        }
        $list = [];
        $amountCents = 0;
        foreach ($rows as $it) {
            $snapshot = [];
            $rawCart = (string)($it['cart_info'] ?? '');
            if ($rawCart !== '') {
                $decoded = json_decode($rawCart, true);
                if (is_array($decoded) && isset($decoded['product']) && is_array($decoded['product'])) {
                    $snapshot = $decoded['product'];
                }
            }
            $priceCents = self::toCents($it['product_price'] ?? null) ?? 0;
            $num = (int)($it['product_num'] ?? 0);
            $totalCents = self::toCents($it['total_price'] ?? null);
            if ($totalCents === null) {
                $totalCents = $priceCents * max(0, $num);
            }
            $amountCents += $totalCents;
            $list[] = [
                'order_product_id' => (int)($it['order_product_id'] ?? 0),
                'product_id' => (int)($it['product_id'] ?? 0),
                'store_name' => (string)($snapshot['store_name'] ?? ''),
                'image' => (string)($snapshot['image'] ?? '') ?: null,
                'sku' => (string)($it['product_sku'] ?? '') ?: null,
                'unit_name' => (string)($snapshot['unit_name'] ?? '') ?: null,
                'price' => self::centsToAmount($priceCents),
                'num' => $num,
                'total_price' => self::centsToAmount($totalCents),
                'is_refund' => (int)($it['is_refund'] ?? 0),
                'refund_num' => (int)($it['refund_num'] ?? 0),
            ];
        }
        return [
            'list' => $list,
            'total' => count($list),
            'amount' => self::centsToAmount($amountCents),
            'degraded' => [],
        ];
    }

    /**
     * 处理记录（真实节点，不编造）：申请 → 商家审核 → 退款执行
     */
    private function records(array $row, ?string $statusText, ?string $refundStatusText, ?array $refundOrder): array
    {
        $records = [];
        $createText = (string)($row['create_time_text'] ?? '');
        if ($createText !== '') {
            $records[] = [
                'node' => 'apply',
                'node_text' => '买家提交申请',
                'at' => $createText,
                'text' => '买家提交售后申请（当前：' . ($statusText ?? '状态未知') . '）',
            ];
        }
        $auditText = (string)($row['audit_time_text'] ?? '');
        if ($auditText !== '') {
            $reply = trim((string)($row['merchant_reply'] ?? ''));
            $records[] = [
                'node' => 'audit',
                'node_text' => '商家审核',
                'at' => $auditText,
                'text' => '审核结论：' . ($statusText ?? '状态未知')
                    . ($reply !== '' ? '；备注：' . V6Pii::text($reply, 100) : ''),
            ];
        }
        $refundText = (string)($row['refund_time_text'] ?? '');
        if ($refundText !== '' || $refundOrder !== null) {
            $text = '退款执行：' . ($refundStatusText ?? '状态未知');
            if ($refundOrder !== null) {
                if (!empty($refundOrder['refund_order_sn'])) {
                    $text .= '；退款单 ' . $refundOrder['refund_order_sn'];
                }
                if (!empty($refundOrder['status_text'])) {
                    $text .= '（' . $refundOrder['status_text'] . '）';
                }
                if (!empty($refundOrder['fail_message'])) {
                    $text .= '；失败原因：' . $refundOrder['fail_message'];
                }
            }
            $records[] = [
                'node' => 'refund',
                'node_text' => '退款执行',
                'at' => $refundText !== '' ? $refundText : (string)($refundOrder['status_time'] ?? null),
                'text' => $text,
            ];
        }
        return $records;
    }

    // ==================================================================
    // 口径声明 / 工具
    // ==================================================================

    public function caliber(float $t0, int $merId, string $status, string $refundStatus, string $keyword, string $sort, string $dir, array $detail): array
    {
        return [
            'version' => self::CALIBER_VERSION,
            'timezone' => V6Support::TZ,
            'scope' => 'merchant',
            'mer_id' => $merId,
            'source' => 'eb_' . self::TABLE . '（售后/理赔工单）+ eb_store_order + eb_store_order_product / eb_store_refund_order',
            'status_map' => self::STATUS_TEXT,
            'status_accepted' => array_values(array_unique(array_merge(array_keys(self::STATUS_ALIAS), array_keys(self::LEGACY_STATUS_ALIAS)))),
            'status_tolerance' => '未知 status → 200 + 空列表 + degraded(refund.status.unknown)；旧码 0 → 1 并标 degraded(refund.status.legacy_code)',
            'refund_status_map' => self::REFUND_STATUS_TEXT,
            'type_map' => self::TYPE_TEXT,
            'time_rule' => 'create_time/audit_time 为 int 秒时间戳（Asia/Shanghai 字面值转出）；refund_time 为 datetime 原值',
            'amount_rule' => 'amount/approved_amount 为工单金额（两位小数字符串，*_cents 为整数分）；含运费不含税口径与订单实付一致',
            'refund_rule' => '退款执行状态取 refund_status：-1 退款失败 / 0 待退款（含非微信渠道待人工）/ 1 退款中 / 2 已退款；已同意单才可能有退款执行状态',
            'scope_rule' => 'mer_id 强制来自 token；本接口只可能返回本店工单，跨店按 403 / 不存在 404',
            'summary_rule' => 'summary 不含 status 过滤（页签计数），其余筛选条件与列表一致',
            'keyword_rule' => 'keyword 模糊匹配 订单号 / 退款单号；纯数字时额外精确匹配工单 id',
            'pii' => '买家姓名仅首字、手机号 3+4 脱敏；凭证图 URL 原样',
            'test_rule' => '排除配置测试单(profit.test_order_ids)，与平台退款列表同源',
            'sort' => $sort,
            'order' => strtolower($dir),
            'status_filter' => $status,
            'refund_status_filter' => $refundStatus !== '' ? $refundStatus : 'all',
            'keyword_used' => $keyword !== '' ? 1 : 0,
            'degraded_detail' => $detail,
            'server_time' => V6Support::nowString(),
            'took_ms' => round((microtime(true) - $t0) * 1000, 2),
        ];
    }

    /** 整数分 → 两位小数字符串（纯整数运算） */
    public static function centsToAmount(int $cents): string
    {
        $neg = $cents < 0;
        $c = $neg ? -$cents : $cents;
        $out = intdiv($c, 100) . '.' . str_pad((string)($c % 100), 2, '0', STR_PAD_LEFT);
        return $neg ? '-' . $out : $out;
    }

    /** 元（decimal 字符串）→ 整数分（不走浮点） */
    public static function toCents($v): ?int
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

    private static function intTs($v): ?string
    {
        $ts = (int)$v;
        return $ts > 0 ? date('Y-m-d H:i:s', $ts) : null;
    }

    private static function ts($v): ?string
    {
        if ($v === null || $v === '' || $v === '0000-00-00 00:00:00') {
            return null;
        }
        return (string)$v;
    }

    private static function str($v): ?string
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
}
