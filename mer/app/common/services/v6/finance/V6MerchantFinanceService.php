<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · K 域「商户财务（资金流水 / 提现 / 对账）」服务（W3-be-finance）
// +----------------------------------------------------------------------
// | 覆盖 4 条接口（其中 bill/list、bill/summary、customer/list 已由 W1-be-read 交付，
// | 本波次**不重复实现**，见 01-接口契约.md §重叠说明）：
// |   ⑦ GET  /m6/api/finance/capital/list   资金流水（分页 + 类型筛选）
// |   ⑪ GET  /m6/api/withdraw/list          提现列表（含策略与可提余额）
// |       POST /m6/api/withdraw/apply       提现申请（幂等 + 审计 + 事务）
// |   ⑫ GET  /m6/api/finance/reconcile      对账（账面 vs 流水差异）
// +----------------------------------------------------------------------
// | 真源（与线上 /mer 提现页、/sys 财务页同一套，不新造表、不 DDL）：
// |   eb_merchant.mer_money                              商户余额（提现即扣减）
// |   eb_merchant.financial_bank/wechat/alipay/type       结算账户（只出脱敏值）
// |   eb_financial                                       商户提现单（status 0待审/1通过/-1驳回）
// |   eb_shopping_credits_merchant_money_record          余额变动流水（mer_id 维度）
// |   eb_meishida_order_profit                           分润快照（商户毛利：status 2 已结算 / 3 已冲正）
// |   eb_store_order                                     订单实付（对账"流水"侧）
// |   eb_meishida_pay_recon_batch/_diff                  支付对账差异（mer_id 维度）
// |   eb_system_config_value                             提现策略（extract_minimum_line/num/maxmum/switch）
// |   eb_operate_log                                     写接口审计（type=2 商户）
// | 铁律：mer_id 只取会话（中间件注入），前端传 mer_id 一律忽略；金额整数分；
// |       缺数据 null + degraded；写接口幂等 + 审计 + 事务，失败提示明确。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use app\common\repositories\system\merchant\MerchantRepository;
use think\facade\Db;

class V6MerchantFinanceService
{
    private const P = 'eb_';

    /** 资金流水类型筛选白名单 */
    public const CAPITAL_TYPES = ['all', 'in', 'out', 'withdraw', 'profit'];

    /** 提现单状态筛选（eb_financial.status） */
    public const WITHDRAW_STATUS_ALIAS = [
        'all' => null, '0' => 0, '1' => 1, '-1' => -1,
        'pending' => 0, 'passed' => 1, 'rejected' => -1,
    ];

    /** 幂等键长度限制 */
    public const REQUEST_ID_MIN = 8;
    public const REQUEST_ID_MAX = 64;

    /** 申请金额上限（分；1 亿元防御，防止畸形入参） */
    public const APPLY_AMOUNT_MAX_CENTS = 100000000;

    // ==================================================================
    // ⑦ 资金流水
    // ==================================================================
    public function capitalList(int $merId, array $params, int $page, int $pageSize): array
    {
        $degraded = [];
        $detail = [];
        $offset = ($page - 1) * $pageSize;

        if ($merId <= 0) {
            return $this->paramError('mer_id', '会话缺少 mer_id，已拒绝查询');
        }
        if (V6FinanceSupport::isTestMerchant($merId)) {
            return $this->ok(V6FinanceSupport::pageEnvelope([], 0, $page, $pageSize, [
                'summary' => null,
                'caliber' => V6FinanceSupport::merchantCaliber(),
            ]), ['capital.test_merchant'], ['capital.test_merchant' => '该商户属于测试商户（test.merchant_ids），资金流水按口径不返回数据']);
        }

        $type = strtolower(trim((string)($params['type'] ?? 'all')));
        if ($type === '') {
            $type = 'all';
        }
        if (!in_array($type, self::CAPITAL_TYPES, true)) {
            return $this->paramError('type', 'type 仅支持 all / in / out / withdraw / profit');
        }
        $period = V6FinanceSupport::parsePeriod($params);
        if (!$period['ok']) {
            return $this->paramError((string)$period['field'], (string)$period['msg']);
        }
        $keyword = trim((string)($params['keyword'] ?? ''));
        if (mb_strlen($keyword) > 64) {
            return $this->paramError('keyword', 'keyword 过长（≤64 字符）');
        }

        // 1) 判定真源是否可用：余额变动流水表有本商户行 → 用真流水；否则按分润快照派生
        $ledgerCount = null;
        try {
            $r = Db::query('SELECT COUNT(*) AS c FROM ' . self::P . V6FinanceSupport::T_MERCHANT_MONEY . ' WHERE mer_id = :mer', ['mer' => $merId]);
            $ledgerCount = (int)($r[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            $degraded[] = 'capital.ledger_table_unavailable';
            $detail['capital.ledger_table_unavailable'] = '余额变动流水表（eb_shopping_credits_merchant_money_record）不可读，改用分润快照派生流水';
            $ledgerCount = 0;
        }
        $derived = ($ledgerCount === 0);
        if ($derived) {
            $degraded[] = 'capital.ledger_derived';
            $detail['capital.ledger_derived'] = '本商户暂无余额变动流水行：流水按分润快照（已结算/已冲正）与提现单派生，derived=true';
        }

        // 2) 组装 UNION（真源 / 派生 两套同结构 SQL）
        // 注意：UNION 内层只用 :mer；外层条件用 :kw。两部分绑定必须分开传，
        // 否则 PDO 会因"多余的绑定参数"直接报错（历史踩坑）。
        // 命名绑定不复用同名占位符：PDO 在「原生预处理」模式下同名占位符会报 Invalid parameter number，
        // 所以 UNION 两个分支各用一个绑定名（:mer / :mer_b）。
        $bindUnion = ['mer' => $merId, 'mer_b' => $merId];
        $bindOuter = [];
        $cond = ' WHERE 1=1';
        if ($keyword !== '') {
            $cond .= ' AND (u.title LIKE :kw OR u.ref_no LIKE :kw)';
            $bindOuter['kw'] = '%' . $keyword . '%';
        }
        if ($type === 'in') {
            $cond .= ' AND u.amount_cents > 0';
        } elseif ($type === 'out') {
            $cond .= ' AND u.amount_cents < 0';
        } elseif ($type === 'withdraw') {
            $cond .= " AND u.type = 'withdraw'";
        } elseif ($type === 'profit') {
            $cond .= " AND u.type IN ('profit','profit_settle','profit_reversal')";
        }

        $unionSql = $derived ? $this->derivedLedgerSql() : $this->realLedgerSql();
        $total = 0;
        $rows = [];
        try {
            $cnt = Db::query('SELECT COUNT(*) AS c FROM (' . $unionSql . ') u' . $cond, array_merge($bindUnion, $bindOuter));
            $total = (int)($cnt[0]['c'] ?? 0);
            $rows = Db::query('SELECT * FROM (' . $unionSql . ') u' . $cond
                . ' ORDER BY u.at DESC, u.id DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize, array_merge($bindUnion, $bindOuter));
        } catch (\Throwable $e) {
            $degraded[] = 'capital.list';
            $detail['capital.list'] = '资金流水联查失败';
        }

        $list = [];
        foreach ((array)$rows as $r) {
            $cents = (int)$r['amount_cents'];
            $list[] = [
                'id' => (string)$r['uid_key'],
                'source' => (string)$r['source'],
                'type' => (string)$r['type'],
                'type_text' => $this->capitalTypeText((string)$r['type']),
                'direction' => $cents >= 0 ? 'in' : 'out',
                'amount_cents' => $cents,
                'amount' => V6FinanceSupport::centsToYuan($cents),
                'balance_cents' => $r['balance_cents'] === null ? null : (int)$r['balance_cents'],
                'balance' => V6FinanceSupport::centsToYuan($r['balance_cents']),
                'title' => V6FinanceSupport::strOrNull($r['title']),
                'ref_no' => V6FinanceSupport::strOrNull($r['ref_no']),
                'ref_type' => V6FinanceSupport::strOrNull($r['ref_type']),
                'status' => V6FinanceSupport::intOrNull($r['status']),
                'status_text' => $this->capitalStatusText((string)$r['type'], V6FinanceSupport::intOrNull($r['status'])),
                'occurred_at' => V6FinanceSupport::ts($r['at']),
                'derived' => $derived,
            ];
        }

        // 3) 汇总（余额真源 eb_merchant.mer_money）
        $summary = null;
        try {
            $bal = V6FinanceSupport::merchantBalanceCents($merId);
            $s = Db::query('SELECT'
                . ' ' . V6FinanceSupport::sumIntExpr('CASE WHEN u.amount_cents > 0 THEN u.amount_cents ELSE 0 END') . ' AS in_cents,'
                . ' ' . V6FinanceSupport::sumIntExpr('CASE WHEN u.amount_cents < 0 THEN -u.amount_cents ELSE 0 END') . ' AS out_cents'
                . ' FROM (' . $unionSql . ') u WHERE u.at BETWEEN :from AND :to',
                ['from' => $period['from'], 'to' => $period['to'], 'mer' => $merId, 'mer_b' => $merId]);
            $sr = is_array($s) && isset($s[0]) ? $s[0] : null;
            $pending = Db::query('SELECT COUNT(*) AS c, ' . V6FinanceSupport::centsExpr('extract_money') . ' AS cents'
                . ' FROM ' . self::P . V6FinanceSupport::T_FINANCIAL . ' WHERE mer_id = :mer AND status = 0 AND is_del = 0 AND type = 0', ['mer' => $merId]);
            $pr = is_array($pending) && isset($pending[0]) ? $pending[0] : null;
            $summary = [
                'balance_cents' => $bal,
                'balance' => V6FinanceSupport::centsToYuan($bal),
                'period' => ['code' => $period['code_period'], 'label' => $period['label'], 'from' => $period['from'], 'to' => $period['to']],
                'period_in_cents' => $sr ? (int)$sr['in_cents'] : null,
                'period_in' => $sr ? V6FinanceSupport::centsToYuan((int)$sr['in_cents']) : null,
                'period_out_cents' => $sr ? (int)$sr['out_cents'] : null,
                'period_out' => $sr ? V6FinanceSupport::centsToYuan((int)$sr['out_cents']) : null,
                'pending_withdraw_count' => $pr ? (int)$pr['c'] : null,
                'pending_withdraw_cents' => $pr ? (int)$pr['cents'] : null,
                'pending_withdraw' => $pr ? V6FinanceSupport::centsToYuan((int)$pr['cents']) : null,
                'ledger_row_count' => $ledgerCount,
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'capital.summary';
            $detail['capital.summary'] = '资金流水汇总失败';
        }

        $data = V6FinanceSupport::pageEnvelope($list, $total, $page, $pageSize, [
            'summary' => $summary,
            'filters' => ['type' => $type, 'keyword' => $keyword === '' ? null : $keyword],
            'ledger_mode' => $derived ? 'derived' : 'ledger',
            'note' => $derived
                ? '本商户暂无余额变动流水：列表按分润快照/提现单派生（derived=true）。上量后应写 eb_shopping_credits_merchant_money_record。'
                : '资金流水来自余额变动流水表 + 提现单（与线上财务页同源）。',
            'caliber' => V6FinanceSupport::merchantCaliber(),
        ]);
        return $this->ok($data, $degraded, $detail);
    }

    /** 真流水：余额变动流水 + 提现单（金额出参统一为整数分） */
    private function realLedgerSql(): string
    {
        return 'SELECT CONCAT(\'m\', r.id) AS uid_key, \'money_record\' AS source,'
            . ' CASE WHEN r.amount >= 0 THEN \'in\' ELSE \'out\' END AS type,'
            . ' r.id AS id, r.amount AS amount_dec, CAST(ROUND(r.amount*100) AS SIGNED) AS amount_cents,'
            . ' CAST(ROUND(r.balance*100) AS SIGNED) AS balance_cents,'
            . ' r.title AS title, r.link_no AS ref_no, r.link_type AS ref_type,'
            . ' CAST(NULL AS SIGNED) AS status, r.create_time AS at'
            . ' FROM ' . self::P . V6FinanceSupport::T_MERCHANT_MONEY . ' r WHERE r.mer_id = :mer'
            . ' UNION ALL '
            . 'SELECT CONCAT(\'f\', f.financial_id) AS uid_key, \'withdraw\' AS source,'
            . ' \'withdraw\' AS type, f.financial_id AS id, -f.extract_money AS amount_dec,'
            . ' CAST(ROUND(-f.extract_money*100) AS SIGNED) AS amount_cents,'
            . ' CAST(ROUND(f.mer_money*100) AS SIGNED) AS balance_cents,'
            . ' CONCAT(\'提现申请（\', CASE f.financial_type WHEN 1 THEN \'银行卡\' WHEN 2 THEN \'微信\' WHEN 3 THEN \'支付宝\' ELSE \'未知\' END, \'）\') AS title,'
            . ' f.financial_sn AS ref_no, \'withdraw\' AS ref_type, f.status AS status, f.create_time AS at'
            . ' FROM ' . self::P . V6FinanceSupport::T_FINANCIAL . ' f WHERE f.mer_id = :mer_b AND f.is_del = 0 AND f.type = 0';
    }

    /** 派生流水：分润快照（已结算入账 / 已冲正回冲）+ 提现单 */
    private function derivedLedgerSql(): string
    {
        return 'SELECT CONCAT(\'p\', p.id) AS uid_key, \'profit\' AS source,'
            . ' CASE WHEN p.status = 3 THEN \'profit_reversal\' ELSE \'profit_settle\' END AS type,'
            . ' p.id AS id, p.merchant_gross AS amount_dec,'
            . ' CAST(ROUND((CASE WHEN p.status = 3 THEN -p.merchant_gross ELSE p.merchant_gross END)*100) AS SIGNED) AS amount_cents,'
            . ' CAST(NULL AS SIGNED) AS balance_cents,'
            . ' CONCAT(\'商户毛利（订单\', p.order_id, \'）\') AS title,'
            . ' p.biz_key AS ref_no, \'order_profit\' AS ref_type, p.status AS status, p.update_time AS at'
            . ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p'
            . ' WHERE p.mer_id = :mer AND p.is_test = 0 AND p.status IN (2,3)'
            . ' UNION ALL '
            . 'SELECT CONCAT(\'f\', f.financial_id) AS uid_key, \'withdraw\' AS source,'
            . ' \'withdraw\' AS type, f.financial_id AS id, -f.extract_money AS amount_dec,'
            . ' CAST(ROUND(-f.extract_money*100) AS SIGNED) AS amount_cents,'
            . ' CAST(ROUND(f.mer_money*100) AS SIGNED) AS balance_cents,'
            . ' CONCAT(\'提现申请（\', CASE f.financial_type WHEN 1 THEN \'银行卡\' WHEN 2 THEN \'微信\' WHEN 3 THEN \'支付宝\' ELSE \'未知\' END, \'）\') AS title,'
            . ' f.financial_sn AS ref_no, \'withdraw\' AS ref_type, f.status AS status, f.create_time AS at'
            . ' FROM ' . self::P . V6FinanceSupport::T_FINANCIAL . ' f WHERE f.mer_id = :mer_b AND f.is_del = 0 AND f.type = 0';
    }

    // ==================================================================
    // ⑪-a 提现列表
    // ==================================================================
    public function withdrawList(int $merId, array $params, int $page, int $pageSize): array
    {
        $degraded = [];
        $detail = [];
        $offset = ($page - 1) * $pageSize;

        if ($merId <= 0) {
            return $this->paramError('mer_id', '会话缺少 mer_id，已拒绝查询');
        }
        $statusRaw = strtolower(trim((string)($params['status'] ?? 'all')));
        if ($statusRaw === '') {
            $statusRaw = 'all';
        }
        if (!array_key_exists($statusRaw, self::WITHDRAW_STATUS_ALIAS)) {
            return $this->paramError('status', 'status 仅支持 all / 0 / 1 / -1（或 pending/passed/rejected）');
        }
        $status = self::WITHDRAW_STATUS_ALIAS[$statusRaw];

        $bind = ['mer' => $merId];
        $where = ' WHERE f.mer_id = :mer AND f.is_del = 0 AND f.type = 0';
        if ($status !== null) {
            $where .= ' AND f.status = :st';
            $bind['st'] = $status;
        }

        $total = 0;
        $rows = [];
        try {
            $t = Db::query('SELECT COUNT(*) AS c FROM ' . self::P . V6FinanceSupport::T_FINANCIAL . ' f' . $where, $bind);
            $total = (int)($t[0]['c'] ?? 0);
            $rows = Db::query('SELECT f.financial_id, f.financial_sn, f.extract_money, f.financial_type, f.financial_account,'
                . ' f.financial_status, f.status, f.refusal, f.admin_mark, f.mark, f.image, f.mer_money, f.mer_admin_id,'
                . ' f.create_time, f.status_time, f.update_time'
                . ' FROM ' . self::P . V6FinanceSupport::T_FINANCIAL . ' f' . $where
                . ' ORDER BY f.create_time DESC, f.financial_id DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize, $bind);
        } catch (\Throwable $e) {
            $degraded[] = 'withdraw.list_unavailable';
            $detail['withdraw.list_unavailable'] = '商户提现单表（eb_financial）不可用，列表为空态';
            $total = null; // 不可用 ≠ 0 条
            $rows = [];
        }

        $list = [];
        foreach ((array)$rows as $r) {
            $cents = V6FinanceSupport::toCents($r['extract_money']);
            $st = (int)$r['status'];
            $list[] = [
                'financial_id' => (int)$r['financial_id'],
                'financial_sn' => (string)$r['financial_sn'],
                'amount_cents' => $cents,
                'amount' => V6FinanceSupport::centsToYuan($cents),
                'status' => $st,
                'status_text' => V6FinanceSupport::FINANCIAL_STATUS_TEXT[$st] ?? ('状态' . $st),
                'financial_status' => (int)$r['financial_status'],
                'refusal' => V6FinanceSupport::strOrNull($r['refusal']),
                'admin_mark' => V6FinanceSupport::strOrNull($r['admin_mark']),
                'remark' => V6FinanceSupport::strOrNull($r['mark']),
                'has_voucher' => trim((string)($r['image'] ?? '')) !== '',
                'account_type' => V6FinanceSupport::intOrNull($r['financial_type']),
                'account_type_text' => V6FinanceSupport::FINANCIAL_TYPE_TEXT[(int)$r['financial_type']] ?? null,
                'account_masked' => $this->maskAccountJson((string)($r['financial_account'] ?? ''), (int)$r['financial_type']),
                'balance_after_cents' => V6FinanceSupport::toCents($r['mer_money']),
                'balance_after' => V6FinanceSupport::centsToYuan(V6FinanceSupport::toCents($r['mer_money'])),
                'mer_admin_id' => V6FinanceSupport::intOrNull($r['mer_admin_id']),
                'create_time' => V6FinanceSupport::ts($r['create_time']),
                'status_time' => V6FinanceSupport::ts($r['status_time']),
            ];
        }

        $summary = null;
        try {
            $balance = V6FinanceSupport::merchantBalanceCents($merId);
            $policy = V6FinanceSupport::withdrawPolicy();
            $degraded = array_merge($degraded, $policy['degraded']);
            foreach ($policy['degraded'] as $code) {
                $detail[$code] = '提现策略配置缺行，已按线上默认（0）处理';
            }
            $agg = Db::query('SELECT'
                . ' SUM(CASE WHEN f.status = 0 THEN 1 ELSE 0 END) AS pending_cnt,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN f.status = 0 THEN f.extract_money ELSE 0 END') . ' AS pending_cents,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN f.status = 1 THEN f.extract_money ELSE 0 END') . ' AS passed_cents,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN f.status = -1 THEN f.extract_money ELSE 0 END') . ' AS rejected_cents'
                . ' FROM ' . self::P . V6FinanceSupport::T_FINANCIAL . ' f WHERE f.mer_id = :mer AND f.is_del = 0 AND f.type = 0', ['mer' => $merId]);
            $a = is_array($agg) && isset($agg[0]) ? $agg[0] : null;
            $available = null;
            if ($balance !== null && $policy['ok']) {
                $available = $balance - (int)$policy['min_line_cents'];
                if ($available < 0) {
                    $available = 0;
                }
            }
            $account = V6FinanceSupport::merchantAccount($merId);
            $summary = [
                'balance_cents' => $balance,
                'balance' => V6FinanceSupport::centsToYuan($balance),
                'available_cents' => $available,
                'available' => V6FinanceSupport::centsToYuan($available),
                'pending_count' => $a ? (int)$a['pending_cnt'] : null,
                'pending_amount_cents' => $a ? (int)$a['pending_cents'] : null,
                'pending_amount' => $a ? V6FinanceSupport::centsToYuan((int)$a['pending_cents']) : null,
                'passed_amount_cents' => $a ? (int)$a['passed_cents'] : null,
                'passed_amount' => $a ? V6FinanceSupport::centsToYuan((int)$a['passed_cents']) : null,
                'rejected_amount_cents' => $a ? (int)$a['rejected_cents'] : null,
                'rejected_amount' => $a ? V6FinanceSupport::centsToYuan((int)$a['rejected_cents']) : null,
                'policy' => $this->policyView($policy),
                'account' => $account,
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'withdraw.summary_unavailable';
            $detail['withdraw.summary_unavailable'] = '提现汇总/策略读取失败';
        }

        $data = V6FinanceSupport::pageEnvelope($list, $total, $page, $pageSize, [
            'summary' => $summary,
            'filters' => ['status' => $statusRaw],
            'note' => '提现金额在申请时即从品牌余额扣减（与线上 /mer 提现页同一语义）；驳回时由平台审核链路退回余额。',
            'caliber' => V6FinanceSupport::merchantCaliber([
                'withdraw_source' => 'eb_financial（status 0 待审核 / 1 已通过 / -1 已驳回）',
            ]),
        ]);
        return $this->ok($data, $degraded, $detail);
    }

    // ==================================================================
    // ⑪-b 提现申请（写接口：幂等 + 审计 + 事务）
    // ==================================================================
    /**
     * @param int   $merId   会话商户（中间件注入，前端不可改）
     * @param int   $adminId 商户 PC 账号 id
     * @param array $ctx     会话上下文（admin 行，用于审计里的操作人）
     * @param array $input   前端入参：amount / financial_type / request_id / remark
     */
    public function withdrawApply(int $merId, int $adminId, array $ctx, array $input): array
    {
        $degraded = [];
        $detail = [];

        if ($merId <= 0) {
            return $this->paramError('mer_id', '会话缺少 mer_id，已拒绝申请');
        }
        if (V6FinanceSupport::isTestMerchant($merId)) {
            return $this->fail(403, 'TEST_MERCHANT', '测试品牌不允许发起提现', ['missing' => 'merchant.live']);
        }

        // ---- 1) 入参校验（先做零成本校验，再开事务） ----
        $amountRaw = $input['amount'] ?? '';
        if ($amountRaw === '' || $amountRaw === null) {
            return $this->paramError('amount', '请填写提现金额');
        }
        $cents = V6FinanceSupport::toCents($amountRaw);
        if ($cents === null) {
            return $this->paramError('amount', '提现金额格式非法（最多两位小数的元）');
        }
        if ($cents <= 0) {
            return $this->paramError('amount', '提现金额必须大于 0');
        }
        if ($cents > self::APPLY_AMOUNT_MAX_CENTS) {
            return $this->paramError('amount', '提现金额超出系统允许范围');
        }
        // 最多两位小数（拒绝 0.001 这类被静默截断的入参）
        if (preg_match('/\.(\d{3,})$/', trim((string)$amountRaw))) {
            return $this->paramError('amount', '提现金额最多两位小数');
        }

        $requestId = trim((string)($input['request_id'] ?? ''));
        if ($requestId === '') {
            return $this->paramError('request_id', '缺少 request_id（幂等键，8–64 位）');
        }
        if (strlen($requestId) < self::REQUEST_ID_MIN || strlen($requestId) > self::REQUEST_ID_MAX) {
            return $this->paramError('request_id', 'request_id 长度须 8–64 位');
        }
        if (!preg_match('/^[A-Za-z0-9_:.\-]+$/', $requestId)) {
            return $this->paramError('request_id', 'request_id 仅允许字母数字与 _ : . -');
        }
        $remark = trim((string)($input['remark'] ?? ''));
        if (mb_strlen($remark) > 100) {
            return $this->paramError('remark', '备注过长（≤100 字符）');
        }

        // ---- 2) 提现开关 / 策略 ----
        $policy = V6FinanceSupport::withdrawPolicy();
        if (!$policy['ok']) {
            return $this->fail(503, 'POLICY_UNAVAILABLE', '提现策略配置暂不可用，申请已拒绝（未产生任何资金变动）',
                ['degraded' => ['withdraw.policy_unavailable']]);
        }
        if (!$policy['switch_on']) {
            return $this->fail(503, 'WITHDRAW_DISABLED', '提现通道已关闭，请联系平台', ['switch' => 0]);
        }
        if ($cents < (int)$policy['min_amount_cents']) {
            return $this->paramError('amount', '低于最低提现金额 ' . V6FinanceSupport::centsToYuan($policy['min_amount_cents']) . ' 元',
                ['min_amount' => V6FinanceSupport::centsToYuan($policy['min_amount_cents'])]);
        }
        if ((int)$policy['max_amount_cents'] > 0 && $cents > (int)$policy['max_amount_cents']) {
            return $this->paramError('amount', '单笔提现不得超过 ' . V6FinanceSupport::centsToYuan($policy['max_amount_cents']) . ' 元',
                ['max_amount' => V6FinanceSupport::centsToYuan($policy['max_amount_cents'])]);
        }

        // ---- 3) 收款方式与账户 ----
        $typeRaw = $input['financial_type'] ?? '';
        $type = null;
        if ($typeRaw !== '' && $typeRaw !== null) {
            if (!preg_match('/^[123]$/', (string)$typeRaw)) {
                return $this->paramError('financial_type', '收款方式仅支持 1 银行卡 / 2 微信 / 3 支付宝');
            }
            $type = (int)$typeRaw;
        }
        $account = V6FinanceSupport::merchantAccount($merId, $type);
        if ($account['type'] === null) {
            return $this->paramError('financial_type', '品牌未设置默认收款方式');
        }
        $type = (int)$account['type'];
        if (!$account['configured']) {
            return $this->fail(409, 'ACCOUNT_NOT_CONFIGURED', '未配置' . ($account['type_text'] ?? '收款') . '账户，请先在店铺设置里填写结转账户',
                ['financial_type' => $type]);
        }

        // ---- 4) 幂等：同一 request_id 重复提交 → 原样返回首次结果 ----
        $sn = $this->idempotentSn($merId, $requestId);
        try {
            $exist = Db::name(V6FinanceSupport::T_FINANCIAL)
                ->where('financial_sn', $sn)->where('mer_id', $merId)->find();
        } catch (\Throwable $e) {
            return $this->fail(503, 'LEDGER_UNAVAILABLE', '提现单表不可用，申请已拒绝（未产生任何资金变动）');
        }
        if ($exist) {
            $existCents = V6FinanceSupport::toCents($exist['extract_money']);
            if ($existCents !== $cents || (int)$exist['financial_type'] !== $type) {
                return $this->fail(409, 'IDEMPOTENCY_CONFLICT', '该 request_id 已用于另一笔提现申请（金额或收款方式不一致），请换新的 request_id',
                    ['request_id' => $requestId, 'existing_financial_sn' => (string)$exist['financial_sn']]);
            }
            return $this->ok([
                'financial_id' => (int)$exist['financial_id'],
                'financial_sn' => (string)$exist['financial_sn'],
                'amount_cents' => $existCents,
                'amount' => V6FinanceSupport::centsToYuan($existCents),
                'status' => (int)$exist['status'],
                'status_text' => V6FinanceSupport::FINANCIAL_STATUS_TEXT[(int)$exist['status']] ?? null,
                'balance_after_cents' => V6FinanceSupport::toCents($exist['mer_money']),
                'balance_after' => V6FinanceSupport::centsToYuan(V6FinanceSupport::toCents($exist['mer_money'])),
                'account_type' => $type,
                'account_type_text' => V6FinanceSupport::FINANCIAL_TYPE_TEXT[$type] ?? null,
                'account_masked' => $account['masked'],
                'idempotent' => true,
                'policy' => $this->policyView($policy),
            ], ['withdraw.idempotent_replay'], ['withdraw.idempotent_replay' => '同 request_id 重复提交，返回首次申请结果（未重复扣款）']);
        }

        // ---- 5) 事务：锁商户行 → 复核余额 → 落提现单 → 扣余额 → 审计 ----
        /** @var MerchantRepository $merRepo */
        $merRepo = app()->make(MerchantRepository::class);
        $now = V6FinanceSupport::now();
        $result = null;
        $auditOk = true;
        try {
            $result = Db::transaction(function () use ($merId, $adminId, $ctx, $cents, $type, $account, $sn, $requestId, $remark, $policy, $merRepo, $now, &$auditOk) {
                // 行锁：防并发超额提现
                $mer = Db::name(V6FinanceSupport::T_MERCHANT)
                    ->where('mer_id', $merId)
                    ->field('mer_id,mer_name,mer_money,status,is_del')
                    ->lock(true)
                    ->find();
                if (!$mer) {
                    return $this->fail(404, 'MERCHANT_NOT_FOUND', '品牌不存在');
                }
                if ((int)$mer['is_del'] === 1 || (int)$mer['status'] !== 1) {
                    return $this->fail(403, 'MERCHANT_DISABLED', '店铺已停用，不能发起提现');
                }
                $balance = V6FinanceSupport::toCents($mer['mer_money']);
                if ($balance === null) {
                    return $this->fail(503, 'BALANCE_UNAVAILABLE', '品牌余额暂不可读，申请已拒绝');
                }
                $available = $balance - (int)$policy['min_line_cents'];
                if ($available < 0) {
                    $available = 0;
                }
                if ($cents > $available) {
                    return $this->fail(409, 'BALANCE_INSUFFICIENT', '可提现余额不足', [
                        'balance_cents' => $balance,
                        'balance' => V6FinanceSupport::centsToYuan($balance),
                        'available_cents' => $available,
                        'available' => V6FinanceSupport::centsToYuan($available),
                        'min_line_cents' => (int)$policy['min_line_cents'],
                        'min_line' => V6FinanceSupport::centsToYuan((int)$policy['min_line_cents']),
                        'requested_cents' => $cents,
                        'requested' => V6FinanceSupport::centsToYuan($cents),
                    ]);
                }
                // 事务内二次幂等（并发同 request_id 在行锁内串行，防"同键双写"）
                $dup = Db::name(V6FinanceSupport::T_FINANCIAL)
                    ->where('financial_sn', $sn)->where('mer_id', $merId)->find();
                if ($dup) {
                    $dupCents = V6FinanceSupport::toCents($dup['extract_money']);
                    return $this->ok([
                        'financial_id' => (int)$dup['financial_id'],
                        'financial_sn' => (string)$dup['financial_sn'],
                        'amount_cents' => $dupCents,
                        'amount' => V6FinanceSupport::centsToYuan($dupCents),
                        'status' => (int)$dup['status'],
                        'status_text' => V6FinanceSupport::FINANCIAL_STATUS_TEXT[(int)$dup['status']] ?? null,
                        'balance_after_cents' => V6FinanceSupport::toCents($dup['mer_money']),
                        'balance_after' => V6FinanceSupport::centsToYuan(V6FinanceSupport::toCents($dup['mer_money'])),
                        'account_type' => (int)$dup['financial_type'],
                        'account_type_text' => V6FinanceSupport::FINANCIAL_TYPE_TEXT[(int)$dup['financial_type']] ?? null,
                        'account_masked' => $this->maskAccountJson((string)($dup['financial_account'] ?? ''), (int)$dup['financial_type']),
                        'idempotent' => true,
                        'policy' => $this->policyView($policy),
                    ], ['withdraw.idempotent_replay'], [
                        'withdraw.idempotent_replay' => '同 request_id 并发重复提交：事务内命中已存在单号，返回首次结果（未重复扣款）',
                    ]);
                }
                $after = $balance - $cents;
                $accountJson = $this->accountJsonForStore($merId, $type);
                $financialId = Db::name(V6FinanceSupport::T_FINANCIAL)->insertGetId([
                    'status' => 0,
                    'mer_id' => $merId,
                    'mer_money' => V6FinanceSupport::centsToYuan($after),
                    'financial_sn' => $sn,
                    'extract_money' => V6FinanceSupport::centsToYuan($cents),
                    'financial_type' => $type,
                    'financial_account' => $accountJson,
                    'financial_status' => 0,
                    'mer_admin_id' => $adminId > 0 ? $adminId : 0,
                    'mark' => $remark,
                    'refusal' => '',
                    'type' => 0,
                    'is_del' => 0,
                    'create_time' => $now,
                    'status_time' => $now,
                    'update_time' => $now,
                ]);
                if (!$financialId) {
                    throw new \RuntimeException('INSERT_FINANCIAL_FAILED');
                }
                // 扣余额：走线上既有链路（MerchantRepository::subMoney → 写入守卫）
                $merRepo->subMoney($merId, V6FinanceSupport::centsToFloat($cents));
                // 复核扣减结果（守卫可能静默跳过，必须核对）
                $nowBal = V6FinanceSupport::toCents(Db::name(V6FinanceSupport::T_MERCHANT)->where('mer_id', $merId)->value('mer_money'));
                if ($nowBal === null || $nowBal !== $after) {
                    throw new \RuntimeException('BALANCE_WRITE_MISMATCH');
                }
                // 审计（失败不阻断，但会在出参 degraded 声明）
                $auditOk = V6FinanceSupport::audit([
                    'mer_id' => $merId,
                    'title' => '品牌提现申请 ' . V6FinanceSupport::centsToYuan($cents) . ' 元',
                    'relevance_id' => (int)$financialId,
                    'relevance_title' => (string)$sn,
                    'relevance_type' => 'financial',
                    'type' => '2',
                    'category' => 'financial',
                    'action' => 'withdraw_apply',
                    'operator_uid' => (string)$adminId,
                    'operator_nickname' => $this->operatorName($ctx),
                    'mark' => 'request_id=' . $requestId . ';amount=' . V6FinanceSupport::centsToYuan($cents)
                        . ';type=' . $type . ';balance_after=' . V6FinanceSupport::centsToYuan($after),
                ]);
                return [
                    'ok' => true,
                    'data' => [
                        'financial_id' => (int)$financialId,
                        'financial_sn' => $sn,
                        'amount_cents' => $cents,
                        'amount' => V6FinanceSupport::centsToYuan($cents),
                        'status' => 0,
                        'status_text' => V6FinanceSupport::FINANCIAL_STATUS_TEXT[0],
                        'balance_after_cents' => $after,
                        'balance_after' => V6FinanceSupport::centsToYuan($after),
                        'account_type' => $type,
                        'account_type_text' => V6FinanceSupport::FINANCIAL_TYPE_TEXT[$type] ?? null,
                        'account_masked' => $account['masked'],
                        'idempotent' => false,
                        'policy' => $this->policyView($policy),
                        'applied_at' => $now,
                    ],
                ];
            });
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $detail['withdraw.apply'] = '写库异常：' . $msg;
            return $this->fail(503, 'LEDGER_WRITE_FAILED',
                '提现申请写入失败，资金未变动（已回滚）。请稍后重试或联系平台。',
                ['degraded' => ['withdraw.apply.rollback']]);
        }

        if (!is_array($result)) {
            return $this->fail(503, 'WITHDRAW_APPLY_UNKNOWN', '提现申请未完成（未产生资金变动）');
        }
        if (empty($result['ok'])) {
            return $result; // 事务内返回的业务失败（409/403/404…）
        }
        if (!empty($result['degraded']) || !empty($result['degraded_detail'])) {
            $degraded = array_merge($degraded, (array)$result['degraded']);
            $detail = array_merge($detail, (array)$result['degraded_detail']);
        }
        if (!$auditOk) {
            $degraded[] = 'withdraw.audit_failed';
            $detail['withdraw.audit_failed'] = '提现申请已成功，但审计日志写入失败（已记录在响应 degraded 中，请平台补查）';
        }
        return $this->ok($result['data'], $degraded, $detail);
    }

    // ==================================================================
    // ⑫ 对账（账面 vs 流水差异）
    // ==================================================================
    public function reconcile(int $merId, array $params, int $page, int $pageSize): array
    {
        $degraded = [];
        $detail = [];
        $offset = ($page - 1) * $pageSize;

        if ($merId <= 0) {
            return $this->paramError('mer_id', '会话缺少 mer_id，已拒绝查询');
        }
        $period = V6FinanceSupport::parsePeriod($params);
        if (!$period['ok']) {
            return $this->paramError((string)$period['field'], (string)$period['msg']);
        }
        $diffType = strtolower(trim((string)($params['diff_type'] ?? 'all')));
        if ($diffType === '') {
            $diffType = 'all';
        }
        $allowed = ['all', 'missing_snapshot', 'amount_mismatch', 'refund_not_reversed', 'pay_recon'];
        if (!in_array($diffType, $allowed, true)) {
            return $this->paramError('diff_type', 'diff_type 仅支持 ' . implode(' / ', $allowed));
        }

        // ---- 账面侧：分润快照（商户毛利） ----
        $book = null;
        try {
            $b = ['mer' => $merId, 'from' => $period['from'], 'to' => $period['to']];
            $sql = 'SELECT'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN p.status <> 3 THEN p.merchant_gross ELSE 0 END') . ' AS gross_cents,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN p.status = 1 THEN p.merchant_gross ELSE 0 END') . ' AS pending_cents,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN p.status = 2 THEN p.merchant_gross ELSE 0 END') . ' AS settled_cents,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN p.status = 3 THEN p.merchant_gross ELSE 0 END') . ' AS reversed_cents,'
                . ' SUM(CASE WHEN p.status <> 3 THEN 1 ELSE 0 END) AS valid_cnt,'
                . ' SUM(CASE WHEN p.status = 3 THEN 1 ELSE 0 END) AS reversed_cnt'
                . ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p'
                . ' WHERE p.mer_id = :mer AND p.create_time BETWEEN :from AND :to AND p.is_test = 0';
            $r = Db::query($sql, $b);
            $rr = is_array($r) && isset($r[0]) ? $r[0] : null;
            if ($rr !== null) {
                $book = [
                    'source' => 'eb_meishida_order_profit（分润快照商户毛利；合计剔除已冲正 status=3，冲正单单列 reversed）',
                    'snapshot_count' => (int)$rr['valid_cnt'],
                    'reversed_count' => (int)$rr['reversed_cnt'],
                    'merchant_gross_cents' => (int)$rr['gross_cents'],
                    'merchant_gross' => V6FinanceSupport::centsToYuan((int)$rr['gross_cents']),
                    'pending_cents' => (int)$rr['pending_cents'],
                    'pending' => V6FinanceSupport::centsToYuan((int)$rr['pending_cents']),
                    'settled_cents' => (int)$rr['settled_cents'],
                    'settled' => V6FinanceSupport::centsToYuan((int)$rr['settled_cents']),
                    'reversed_cents' => (int)$rr['reversed_cents'],
                    'reversed' => V6FinanceSupport::centsToYuan((int)$rr['reversed_cents']),
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'reconcile.book_unavailable';
            $detail['reconcile.book_unavailable'] = '分润快照账面汇总失败';
        }

        // ---- 流水侧：已打款/已通过的提现（现金流出）----
        $cash = null;
        try {
            $r = Db::query('SELECT'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN f.status = 1 THEN f.extract_money ELSE 0 END') . ' AS paid_cents,'
                . ' ' . V6FinanceSupport::centsExpr('CASE WHEN f.status = 0 THEN f.extract_money ELSE 0 END') . ' AS pending_cents,'
                . ' COUNT(*) AS cnt'
                . ' FROM ' . self::P . V6FinanceSupport::T_FINANCIAL . ' f'
                . ' WHERE f.mer_id = :mer AND f.is_del = 0 AND f.type = 0 AND f.create_time BETWEEN :from AND :to',
                ['mer' => $merId, 'from' => $period['from'], 'to' => $period['to']]);
            $rr = is_array($r) && isset($r[0]) ? $r[0] : null;
            if ($rr !== null) {
                $cash = [
                    'source' => 'eb_financial（商户提现单：已通过=已流出，待审核=锁定中）',
                    'withdraw_count' => (int)$rr['cnt'],
                    'paid_out_cents' => (int)$rr['paid_cents'],
                    'paid_out' => V6FinanceSupport::centsToYuan((int)$rr['paid_cents']),
                    'pending_cents' => (int)$rr['pending_cents'],
                    'pending' => V6FinanceSupport::centsToYuan((int)$rr['pending_cents']),
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'reconcile.cash_unavailable';
            $detail['reconcile.cash_unavailable'] = '提现流水汇总失败';
        }

        // ---- 差异明细（四类，各自 try/catch，最后合并分页）----
        $items = [];
        $counts = ['missing_snapshot' => 0, 'amount_mismatch' => 0, 'refund_not_reversed' => 0, 'pay_recon' => 0];
        $handledCounts = ['missing_snapshot' => 0, 'amount_mismatch' => 0, 'refund_not_reversed' => 0, 'pay_recon' => 0];
        $excludedTestCounts = ['missing_snapshot' => 0, 'amount_mismatch' => 0, 'refund_not_reversed' => 0, 'pay_recon' => 0];
        $handledTimeSkew = 0;
        $testOrderIds = V6FinanceSupport::testOrderIds();

        // 1) 漏结：本期内已支付订单没有分润快照
        if ($diffType === 'all' || $diffType === 'missing_snapshot') {
            try {
                $b = ['mer' => $merId, 'from' => $period['from'], 'to' => $period['to']];
                $w = ' WHERE o.paid = 1 AND o.is_del = 0 AND o.status <> -1 AND o.mer_id = :mer'
                    . ' AND o.pay_time BETWEEN :from AND :to'
                    . ' AND p.id IS NULL';
                $w2 = V6FinanceSupport::orderExcludeSql('o.', $b);
                $base = ' FROM ' . self::P . V6FinanceSupport::T_ORDER . ' o'
                    . ' LEFT JOIN ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p ON p.order_id = o.order_id AND p.is_test = 0';
                $c = Db::query('SELECT COUNT(*) AS c' . $base . $w . $w2, $b);
                $counts['missing_snapshot'] = (int)($c[0]['c'] ?? 0);
                if ($diffType !== 'all') {
                    $rows = Db::query('SELECT o.order_id, o.order_sn, o.pay_price, o.pay_time, o.status AS order_status'
                        . $base . $w . $w2 . ' ORDER BY o.pay_time DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize, $b);
                    foreach ((array)$rows as $r) {
                        $items[] = [
                            'diff_type' => 'missing_snapshot',
                            'diff_type_text' => '已支付但无分润快照（漏结）',
                            'severity' => 'high',
                            'order_id' => (int)$r['order_id'],
                            'order_sn' => V6FinanceSupport::strOrNull($r['order_sn']),
                            'ref_no' => V6FinanceSupport::strOrNull($r['order_sn']),
                            'book_cents' => null,
                            'book' => null,
                            'actual_cents' => V6FinanceSupport::toCents($r['pay_price']),
                            'actual' => V6FinanceSupport::centsToYuan(V6FinanceSupport::toCents($r['pay_price'])),
                            'diff_cents' => null,
                            'diff' => null,
                            'happened_at' => V6FinanceSupport::ts($r['pay_time']),
                            'evidence' => '订单 paid=1 且 status≠-1，但 eb_meishida_order_profit 无对应快照（order_id=' . (int)$r['order_id'] . '）',
                        ];
                    }
                }
            } catch (\Throwable $e) {
                $degraded[] = 'reconcile.missing_snapshot';
                $detail['reconcile.missing_snapshot'] = '漏结核对失败';
                $counts['missing_snapshot'] = null;
            }
        }

        // 2) 金额不一致：快照结算价 vs 订单实付-运费
        if ($diffType === 'all' || $diffType === 'amount_mismatch') {
            try {
                $b = ['mer' => $merId, 'from' => $period['from'], 'to' => $period['to']];
                $w = ' WHERE p.mer_id = :mer AND p.create_time BETWEEN :from AND :to AND p.is_test = 0'
                    . ' AND o.order_id IS NOT NULL'
                    . ' AND ABS(p.settle_amount - (o.pay_price - o.pay_postage)) > 0.01';
                $w .= V6FinanceSupport::profitExcludeSql('p.', $b);
                $w2 = '';
                $base = ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p'
                    . ' LEFT JOIN ' . self::P . V6FinanceSupport::T_ORDER . ' o ON o.order_id = p.order_id';
                $c = Db::query('SELECT COUNT(*) AS c' . $base . $w, $b);
                $counts['amount_mismatch'] = (int)($c[0]['c'] ?? 0);
                if ($diffType !== 'all') {
                    $rows = Db::query('SELECT p.order_id, p.settle_amount, o.order_sn, o.pay_price, o.pay_postage, p.create_time'
                        . $base . $w . ' ORDER BY p.create_time DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize, $b);
                    foreach ((array)$rows as $r) {
                        $bookC = V6FinanceSupport::toCents($r['settle_amount']);
                        $actC = $this->subCents(V6FinanceSupport::toCents($r['pay_price']), V6FinanceSupport::toCents($r['pay_postage']));
                        $items[] = $this->diffItem('amount_mismatch', '快照结算价 ≠ 订单实付-运费', 'medium',
                            (int)$r['order_id'], $r['order_sn'], $bookC, $actC, V6FinanceSupport::ts($r['create_time']),
                            '快照 settle_amount=' . V6FinanceSupport::centsToYuan($bookC) . '，订单 pay_price-pay_postage=' . V6FinanceSupport::centsToYuan($actC));
                    }
                }
            } catch (\Throwable $e) {
                $degraded[] = 'reconcile.amount_mismatch';
                $detail['reconcile.amount_mismatch'] = '金额一致性核对失败';
                $counts['amount_mismatch'] = null;
            }
        }

        // 3) 退款未冲正：订单已退款（status=-1）但快照未标已冲正
        if ($diffType === 'all' || $diffType === 'refund_not_reversed') {
            try {
                $b = ['mer' => $merId, 'from' => $period['from'], 'to' => $period['to']];
                $w = ' WHERE p.mer_id = :mer AND p.create_time BETWEEN :from AND :to AND p.is_test = 0'
                    . ' AND o.status = -1 AND p.status <> 3';
                $w .= V6FinanceSupport::profitExcludeSql('p.', $b);
                $base = ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p'
                    . ' LEFT JOIN ' . self::P . V6FinanceSupport::T_ORDER . ' o ON o.order_id = p.order_id';
                $c = Db::query('SELECT COUNT(*) AS c' . $base . $w, $b);
                $counts['refund_not_reversed'] = (int)($c[0]['c'] ?? 0);
                if ($diffType !== 'all') {
                    $rows = Db::query('SELECT p.order_id, p.merchant_gross, p.status AS pstatus, o.order_sn, p.create_time'
                        . $base . $w . ' ORDER BY p.create_time DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize, $b);
                    foreach ((array)$rows as $r) {
                        $items[] = $this->diffItem('refund_not_reversed', '订单已退款但分润快照未冲正', 'high',
                            (int)$r['order_id'], $r['order_sn'], V6FinanceSupport::toCents($r['merchant_gross']), 0,
                            V6FinanceSupport::ts($r['create_time']),
                            '订单 status=-1（已退款），快照 status=' . (int)$r['pstatus'] . '（应为 3 已冲正），商户毛利未冲减');
                    }
                }
            } catch (\Throwable $e) {
                $degraded[] = 'reconcile.refund_not_reversed';
                $detail['reconcile.refund_not_reversed'] = '退款冲正核对失败';
                $counts['refund_not_reversed'] = null;
            }
        }

        // 4) 支付对账差异（平台支付对账落库，按 mer_id 维度取本店）
        //    口径：已处理(handled=true)单列不计入「待核对」；测试订单(profit.test_order_ids)的 fake_paid 等噪音单列 excluded，不进明细/待核对
        if ($diffType === 'all' || $diffType === 'pay_recon') {
            try {
                $b = ['mer' => $merId];
                $w = ' WHERE d.mer_id = :mer';
                $notTest = $testOrderIds
                    ? ' AND d.local_order_id NOT IN (' . implode(',', array_map('intval', $testOrderIds)) . ')'
                    : '';
                $c = Db::query('SELECT'
                    . ' SUM(CASE WHEN d.status = 0 THEN 1 ELSE 0 END) AS pending_cnt,'
                    . ' SUM(CASE WHEN d.status <> 0 THEN 1 ELSE 0 END) AS handled_cnt,'
                    . ' SUM(CASE WHEN d.status <> 0 AND d.diff_type = \'time_skew\' THEN 1 ELSE 0 END) AS handled_skew_cnt'
                    . ' FROM ' . self::P . V6FinanceSupport::T_RECON_DIFF . ' d' . $w . $notTest, $b);
                $counts['pay_recon'] = (int)($c[0]['pending_cnt'] ?? 0);
                $handledCounts['pay_recon'] = (int)($c[0]['handled_cnt'] ?? 0);
                $handledTimeSkew = (int)($c[0]['handled_skew_cnt'] ?? 0);
                if ($testOrderIds) {
                    $ex = Db::query('SELECT COUNT(*) AS c FROM ' . self::P . V6FinanceSupport::T_RECON_DIFF . ' d' . $w
                        . ' AND d.local_order_id IN (' . implode(',', array_map('intval', $testOrderIds)) . ')', $b);
                    $excludedTestCounts['pay_recon'] = (int)($ex[0]['c'] ?? 0);
                }
                if ($diffType !== 'all') {
                    $rows = Db::query('SELECT d.diff_id, d.bill_date, d.diff_type, d.fund_flag, d.out_trade_no, d.local_order_id,'
                        . ' d.local_amount, d.wx_amount, d.status, d.evidence'
                        . ' FROM ' . self::P . V6FinanceSupport::T_RECON_DIFF . ' d' . $w . $notTest
                        . ' ORDER BY d.bill_date DESC, d.diff_id DESC LIMIT ' . (int)$offset . ',' . (int)$pageSize, $b);
                    foreach ((array)$rows as $r) {
                        $lc = V6FinanceSupport::toCents($r['local_amount']);
                        $wc = V6FinanceSupport::toCents($r['wx_amount']);
                        $handled = (int)$r['status'] !== 0;
                        $items[] = [
                            'diff_type' => 'pay_recon',
                            'diff_type_text' => '支付对账差异（' . (string)$r['diff_type'] . '）',
                            'severity' => ((int)$r['fund_flag'] === 1) ? 'high' : 'low',
                            'order_id' => (int)$r['local_order_id'],
                            'order_sn' => V6FinanceSupport::strOrNull($r['out_trade_no']),
                            'ref_no' => V6FinanceSupport::strOrNull($r['out_trade_no']),
                            'book_cents' => $lc,
                            'book' => V6FinanceSupport::centsToYuan($lc),
                            'actual_cents' => $wc,
                            'actual' => V6FinanceSupport::centsToYuan($wc),
                            'diff_cents' => $this->subCents($lc, $wc),
                            'diff' => V6FinanceSupport::centsToYuan($this->subCents($lc, $wc)),
                            'happened_at' => V6FinanceSupport::strOrNull($r['bill_date']),
                            'evidence' => V6FinanceSupport::strOrNull($r['evidence']),
                            'handled' => $handled,
                            'handled_text' => $handled ? '已处理' : '待核对',
                        ];
                    }
                }
            } catch (\Throwable $e) {
                $degraded[] = 'reconcile.pay_recon';
                $detail['reconcile.pay_recon'] = '支付对账差异表不可读';
                $counts['pay_recon'] = null;
                $handledCounts['pay_recon'] = null;
            }
        }

        $handledTotal = 0;
        foreach ($handledCounts as $v) {
            $handledTotal += (int)$v;
        }
        $excludedTestTotal = 0;
        foreach ($excludedTestCounts as $v) {
            $excludedTestTotal += (int)$v;
        }

        // all 模式：四类明细在内存里合并后按时间倒序分页（数据量小，且跨 4 张表）
        if ($diffType === 'all') {
            try {
                $merged = $this->reconcileAllItems($merId, $period);
                $items = array_slice($merged, $offset, $pageSize);
                $total = count($merged);
            } catch (\Throwable $e) {
                $total = 0;
                $degraded[] = 'reconcile.merge';
                $detail['reconcile.merge'] = '差异明细合并失败';
            }
            $totalAvailable = !in_array(null, $counts, true);
            $diffTotal = 0;
            foreach ($counts as $v) {
                $diffTotal += (int)$v;
            }
        } else {
            // 列表含已处理行（handled=true），分页 total 与列表一致；diff_total 只算未处理待核对
            $total = (int)($counts[$diffType] ?? 0) + (int)($handledCounts[$diffType] ?? 0);
            $totalAvailable = $counts[$diffType] !== null;
            $diffTotal = (int)($counts[$diffType] ?? 0);
        }

        $handledNote = $handledTotal > 0
            ? ('另有 ' . $handledTotal . ' 条已处理' . ($handledTimeSkew > 0 && $handledTimeSkew === $handledTotal ? '时间偏差' : '差异') . '（不计入待核对）')
            : '';
        $data = V6FinanceSupport::pageEnvelope($items, $total, $page, $pageSize, [
            'period' => ['code' => $period['code_period'], 'label' => $period['label'], 'from' => $period['from'], 'to' => $period['to']],
            'book' => $book,
            'cash' => $cash,
            'diff_counts' => $counts,
            'handled_counts' => $handledCounts,
            'excluded_test_order_counts' => $excludedTestCounts,
            'diff_total' => $diffTotal,
            'pending_total' => $diffTotal,
            'handled_total' => $handledTotal,
            'handled_time_skew_count' => $handledTimeSkew,
            'excluded_test_order_count' => $excludedTestTotal,
            'handled_note' => $handledNote,
            'total_available' => $totalAvailable,
            'filters' => ['diff_type' => $diffType],
            'note' => '对账口径：账面=分润快照品牌毛利（合计剔除已冲正，冲正单单列 reversed）；流水=提现单与实际支付。差异四类：漏结 / 金额不一致 / 退款未冲正 / 支付对账差异。diff_total/「发现 N 项差异」只统计未处理待核对；handled=true 的已处理项（如 time_skew 时间偏差）单列 handled_total 与 handled_time_skew_count；测试订单（profit.test_order_ids）的差异单列 excluded_test_order_count，不计入待核对。',
            'caliber' => V6FinanceSupport::merchantCaliber([
                'reconcile_sources' => 'order_profit + store_order + financial + pay_recon_diff',
            ]),
        ]);
        return $this->ok($data, $degraded, $detail);
    }

    /** all 模式：四类差异各自取最多 200 行，内存合并（数据量小；避免 UNION 四张异构表） */
    private function reconcileAllItems(int $merId, array $period): array
    {
        $out = [];
        $b = ['mer' => $merId, 'from' => $period['from'], 'to' => $period['to']];
        $testOrderIds = V6FinanceSupport::testOrderIds();

        try {
            $wTest = V6FinanceSupport::orderExcludeSql('o.', $b);
            $rows = Db::query('SELECT o.order_id, o.order_sn, o.pay_price, o.pay_time'
                . ' FROM ' . self::P . V6FinanceSupport::T_ORDER . ' o'
                . ' LEFT JOIN ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p ON p.order_id = o.order_id AND p.is_test = 0'
                . ' WHERE o.paid = 1 AND o.is_del = 0 AND o.status <> -1 AND o.mer_id = :mer'
                . ' AND o.pay_time BETWEEN :from AND :to AND p.id IS NULL' . $wTest
                . ' ORDER BY o.pay_time DESC LIMIT 200', $b);
            foreach ((array)$rows as $r) {
                $c = V6FinanceSupport::toCents($r['pay_price']);
                $out[] = [
                    'diff_type' => 'missing_snapshot',
                    'diff_type_text' => '已支付但无分润快照（漏结）',
                    'severity' => 'high',
                    'order_id' => (int)$r['order_id'],
                    'order_sn' => V6FinanceSupport::strOrNull($r['order_sn']),
                    'ref_no' => V6FinanceSupport::strOrNull($r['order_sn']),
                    'book_cents' => null,
                    'book' => null,
                    'actual_cents' => $c,
                    'actual' => V6FinanceSupport::centsToYuan($c),
                    'diff_cents' => null,
                    'diff' => null,
                    'happened_at' => V6FinanceSupport::ts($r['pay_time']),
                    'evidence' => '订单 paid=1 且 status≠-1，但无分润快照（order_id=' . (int)$r['order_id'] . '）',
                ];
            }
        } catch (\Throwable $e) {
            // 单类失败由调用方 degraded 兜底
        }

        try {
            $wTest = V6FinanceSupport::profitExcludeSql('p.', $b);
            $rows = Db::query('SELECT p.order_id, p.settle_amount, o.order_sn, o.pay_price, o.pay_postage, p.create_time'
                . ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p'
                . ' LEFT JOIN ' . self::P . V6FinanceSupport::T_ORDER . ' o ON o.order_id = p.order_id'
                . ' WHERE p.mer_id = :mer AND p.create_time BETWEEN :from AND :to AND p.is_test = 0'
                . ' AND o.order_id IS NOT NULL AND ABS(p.settle_amount - (o.pay_price - o.pay_postage)) > 0.01' . $wTest
                . ' ORDER BY p.create_time DESC LIMIT 200', $b);
            foreach ((array)$rows as $r) {
                $bookC = V6FinanceSupport::toCents($r['settle_amount']);
                $actC = $this->subCents(V6FinanceSupport::toCents($r['pay_price']), V6FinanceSupport::toCents($r['pay_postage']));
                $out[] = $this->diffItem('amount_mismatch', '快照结算价 ≠ 订单实付-运费', 'medium',
                    (int)$r['order_id'], $r['order_sn'], $bookC, $actC, V6FinanceSupport::ts($r['create_time']),
                    '快照 settle_amount=' . V6FinanceSupport::centsToYuan($bookC) . '，订单 pay_price-pay_postage=' . V6FinanceSupport::centsToYuan($actC));
            }
        } catch (\Throwable $e) {
        }

        try {
            $wTest = V6FinanceSupport::profitExcludeSql('p.', $b);
            $rows = Db::query('SELECT p.order_id, p.merchant_gross, p.status AS pstatus, o.order_sn, p.create_time'
                . ' FROM ' . self::P . V6FinanceSupport::T_ORDER_PROFIT . ' p'
                . ' LEFT JOIN ' . self::P . V6FinanceSupport::T_ORDER . ' o ON o.order_id = p.order_id'
                . ' WHERE p.mer_id = :mer AND p.create_time BETWEEN :from AND :to AND p.is_test = 0'
                . ' AND o.status = -1 AND p.status <> 3' . $wTest
                . ' ORDER BY p.create_time DESC LIMIT 200', $b);
            foreach ((array)$rows as $r) {
                $out[] = $this->diffItem('refund_not_reversed', '订单已退款但分润快照未冲正', 'high',
                    (int)$r['order_id'], $r['order_sn'], V6FinanceSupport::toCents($r['merchant_gross']), 0,
                    V6FinanceSupport::ts($r['create_time']),
                    '订单 status=-1（已退款），快照 status=' . (int)$r['pstatus'] . '（应为 3 已冲正）');
            }
        } catch (\Throwable $e) {
        }

        try {
            $notTest = $testOrderIds
                ? ' AND d.local_order_id NOT IN (' . implode(',', array_map('intval', $testOrderIds)) . ')'
                : '';
            $rows = Db::query('SELECT d.diff_id, d.bill_date, d.diff_type, d.fund_flag, d.out_trade_no, d.local_order_id,'
                . ' d.local_amount, d.wx_amount, d.status, d.evidence'
                . ' FROM ' . self::P . V6FinanceSupport::T_RECON_DIFF . ' d WHERE d.mer_id = :mer' . $notTest
                . ' ORDER BY d.bill_date DESC, d.diff_id DESC LIMIT 200', ['mer' => $merId]);
            foreach ((array)$rows as $r) {
                $lc = V6FinanceSupport::toCents($r['local_amount']);
                $wc = V6FinanceSupport::toCents($r['wx_amount']);
                $handled = (int)$r['status'] !== 0;
                $out[] = [
                    'diff_type' => 'pay_recon',
                    'diff_type_text' => '支付对账差异（' . (string)$r['diff_type'] . '）',
                    'severity' => ((int)$r['fund_flag'] === 1) ? 'high' : 'low',
                    'order_id' => (int)$r['local_order_id'],
                    'order_sn' => V6FinanceSupport::strOrNull($r['out_trade_no']),
                    'ref_no' => V6FinanceSupport::strOrNull($r['out_trade_no']),
                    'book_cents' => $lc,
                    'book' => V6FinanceSupport::centsToYuan($lc),
                    'actual_cents' => $wc,
                    'actual' => V6FinanceSupport::centsToYuan($wc),
                    'diff_cents' => $this->subCents($lc, $wc),
                    'diff' => V6FinanceSupport::centsToYuan($this->subCents($lc, $wc)),
                    'happened_at' => V6FinanceSupport::strOrNull($r['bill_date']),
                    'evidence' => V6FinanceSupport::strOrNull($r['evidence']),
                    'handled' => $handled,
                    'handled_text' => $handled ? '已处理' : '待核对',
                ];
            }
        } catch (\Throwable $e) {
        }

        usort($out, static function ($a, $b) {
            return strcmp((string)($b['happened_at'] ?? ''), (string)($a['happened_at'] ?? ''));
        });
        return $out;
    }

    // ==================================================================
    // 内部工具
    // ==================================================================

    private function ok(array $data, array $degraded = [], array $detail = []): array
    {
        return [
            'ok' => true,
            'data' => $data,
            'degraded' => array_values(array_unique($degraded)),
            'degraded_detail' => $detail,
        ];
    }

    private function paramError(string $field, string $msg, array $extra = []): array
    {
        return array_merge([
            'ok' => false,
            'http' => 400,
            'code' => 'PARAM_INVALID',
            'msg' => $msg,
            'field' => $field,
        ], $extra);
    }

    private function fail(int $http, string $code, string $msg, array $data = []): array
    {
        return ['ok' => false, 'http' => $http, 'code' => $code, 'msg' => $msg, 'data' => $data];
    }

    /** 提现幂等单号：由 mer_id + request_id 决定（≤32 字符，重放可精确命中） */
    private function idempotentSn(int $merId, string $requestId): string
    {
        return 'W3F' . sprintf('%06d', $merId) . strtoupper(substr(md5($merId . '|' . $requestId), 0, 23));
    }

    /** 写入时把商户当前账户信息快照进提现单（与线上 financial_account 同构） */
    private function accountJsonForStore(int $merId, int $type): string
    {
        $col = [1 => 'financial_bank', 2 => 'financial_wechat', 3 => 'financial_alipay'][$type] ?? 'financial_bank';
        try {
            $raw = Db::name(V6FinanceSupport::T_MERCHANT)->where('mer_id', $merId)->value($col);
            $raw = trim((string)$raw);
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return json_encode($decoded, JSON_UNESCAPED_UNICODE);
                }
            }
        } catch (\Throwable $e) {
            // 读不到就落空对象，审核端会提示"未填写转账信息"
        }
        return '{}';
    }

    private function operatorName(array $ctx): string
    {
        $admin = (array)($ctx['admin'] ?? []);
        $name = trim((string)($admin['real_name'] ?? ''));
        if ($name === '') {
            $name = trim((string)($admin['account'] ?? ''));
        }
        if ($name === '') {
            return '';
        }
        // 账号可能是手机号：审计里不留明文
        if (preg_match('/^\d{11}$/', $name)) {
            return substr($name, 0, 3) . '****' . substr($name, -4);
        }
        return mb_substr($name, 0, 32);
    }

    /** 提现单里的账户信息脱敏展示 */
    private function maskAccountJson(string $json, int $type): ?string
    {
        $s = trim($json);
        if ($s === '') {
            return null;
        }
        $acc = json_decode($s, true);
        if (!is_array($acc)) {
            return V6FinanceSupport::maskAccount($s);
        }
        $v = '';
        if ($type === 1) {
            $v = (string)($acc['bank_code'] ?? '');
        } elseif ($type === 2) {
            $v = (string)($acc['wechat'] ?? '');
        } elseif ($type === 3) {
            $v = (string)($acc['alipay'] ?? '');
        }
        return $v === '' ? null : V6FinanceSupport::maskAccount($v);
    }

    private function policyView(array $policy): array
    {
        return [
            'ok' => (bool)$policy['ok'],
            'switch_on' => (bool)$policy['switch_on'],
            'min_line_cents' => (int)$policy['min_line_cents'],
            'min_line' => V6FinanceSupport::centsToYuan((int)$policy['min_line_cents']),
            'min_amount_cents' => (int)$policy['min_amount_cents'],
            'min_amount' => V6FinanceSupport::centsToYuan((int)$policy['min_amount_cents']),
            'max_amount_cents' => (int)$policy['max_amount_cents'],
            'max_amount' => V6FinanceSupport::centsToYuan((int)$policy['max_amount_cents']),
            'missing_keys' => (array)($policy['missing'] ?? []),
            'note' => '与线上 /mer 提现页同一套配置（eb_system_config_value）：min_line=余额保留线，min_amount=单笔下限，max_amount=单笔上限(0=不限)',
        ];
    }

    private function capitalTypeText(string $type): string
    {
        return [
            'in' => '余额增加',
            'out' => '余额扣减',
            'withdraw' => '提现',
            'profit' => '分润入账',
            'profit_settle' => '分润结算入账',
            'profit_reversal' => '分润冲正回冲',
        ][$type] ?? $type;
    }

    private function capitalStatusText(string $type, ?int $status): ?string
    {
        if ($type === 'withdraw' || $type === 'out' || $type === 'in') {
            if ($status === null) {
                return null;
            }
            if ($type === 'withdraw') {
                return V6FinanceSupport::FINANCIAL_STATUS_TEXT[$status] ?? ('状态' . $status);
            }
        }
        if ($status === null) {
            return null;
        }
        return V6FinanceSupport::PROFIT_STATUS_TEXT[$status] ?? ('状态' . $status);
    }

    private function subCents(?int $a, ?int $b): ?int
    {
        if ($a === null || $b === null) {
            return null;
        }
        return $a - $b;
    }

    private function diffItem(string $type, string $typeText, string $severity, int $orderId, $orderSn, ?int $bookCents, ?int $actualCents, ?string $at, string $evidence): array
    {
        return [
            'diff_type' => $type,
            'diff_type_text' => $typeText,
            'severity' => $severity,
            'order_id' => $orderId,
            'order_sn' => V6FinanceSupport::strOrNull($orderSn),
            'ref_no' => V6FinanceSupport::strOrNull($orderSn),
            'book_cents' => $bookCents,
            'book' => V6FinanceSupport::centsToYuan($bookCents),
            'actual_cents' => $actualCents,
            'actual' => V6FinanceSupport::centsToYuan($actualCents),
            'diff_cents' => $this->subCents($bookCents, $actualCents),
            'diff' => V6FinanceSupport::centsToYuan($this->subCents($bookCents, $actualCents)),
            'happened_at' => $at,
            'evidence' => $evidence,
        ];
    }
}
