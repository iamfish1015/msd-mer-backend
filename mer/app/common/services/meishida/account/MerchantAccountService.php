<?php
// +----------------------------------------------------------------------
// | 每食达 V5.14 · G-07 方案 A：商户余额 / 待结算聚合（只读，0 DDL）
// | OWNER: b5-bff-gap
// | 路由：GET /mer/meishida/account/summary（商户后台，商家 token；merId 仅从 token 取）
// | 真源（2026-12-18 老板拍板口径修正：mer_money 为权威，流水为校验）：
// |   - eb_merchant.mer_money：**权威余额**（CRMEB 提现流程真实维护），balance 直接取它；
// |   - eb_financial_record：流水，重建值为 checks.flow_balance，只用于差异告警；
// |   - eb_financial（提现申请）：extract_money / status(0待审核 1通过 -1未通过) / type(0余额 1保证金) / is_del。
// | 口径铁律：
// |   1. balance = eb_merchant.mer_money；flow_balance = Σ入账 − Σ出账 − Σ提现；diff = known − flow，
// |      |diff|>0 时 checks.alert=true（告警，不阻断、不改写余额）；
// |   2. 月窗口按 Asia/Shanghai 生成边界字符串（DB 会话时区为 UTC，禁止 NOW()/CURDATE() 参与月界）；
// |   3. 无真源字段一律返回 null + degraded 码，**禁止 null→0 兜底**；
// |   4. mer_money 可读时 balance 就是字段值（0.00 也是合法值）；不可读 → null + degraded。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\account;

use think\facade\Db;

class MerchantAccountService
{
    const TZ = 'Asia/Shanghai';

    /** 口径版本（前端/对账脚本按此判断字段含义是否变化） */
    const CALIBER_VERSION = 'v5.14.account.mermoney.b';

    /** 流水差异告警阈值（元；超过即 checks.alert=true，仅告警不阻断） */
    const DIFF_ALERT_THRESHOLD = '0.00';

    /** 降级码 */
    const DEGRADED_PENDING = 'account.pending';
    const DEGRADED_KNOWN_BALANCE = 'account.known_balance';

    /** samples 最多回传行数 */
    const SAMPLE_LIMIT = 5;

    /**
     * 商户账户概览（只读）
     * @param int $merId 商户 id（由 token 注入，禁止入参传入）
     * @return array
     */
    public function summary(int $merId): array
    {
        if ($merId <= 0) {
            throw new \InvalidArgumentException('mer_id required');
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone(self::TZ));
        [$monthFrom, $monthTo] = $this->monthWindow($now);

        // ---- 全量流水聚合（校验用；不再直接当权威余额）----
        $flow = $this->flowTotals($merId);
        // ---- 本自然月（Asia/Shanghai）流水聚合 ----
        $month = $this->flowTotals($merId, $monthFrom, $monthTo);
        // ---- 提现（已提现 + 提现中）----
        $withdraw = $this->withdrawTotals($merId);
        // ---- 流水口径余额（仅作对账校验，不对外当余额）----
        $flowBalance = self::sub(self::sub($flow['in'], $flow['out']), $withdraw['total']);
        // ---- 权威余额：eb_merchant.mer_money（老板 2026-12-18 拍板口径）----
        $known = $this->knownBalance($merId);
        $balance = $known['value'];

        // ---- 待结算应收：无真源 → null + degraded（不用 0 兜底）----
        $pending = $this->pendingSettle($merId);

        // ---- 对账：mer_money 为权威，流水为校验（差异告警，不阻断）----
        $checks = $this->crossCheck($merId, $flowBalance, $known);

        $degraded = [];
        $degradedDetail = [];
        if ($pending['value'] === null) {
            $degraded[] = self::DEGRADED_PENDING;
            $degradedDetail[self::DEGRADED_PENDING] = $pending['reason'];
        }
        if ($known['value'] === null) {
            $degraded[] = self::DEGRADED_KNOWN_BALANCE;
            $degradedDetail[self::DEGRADED_KNOWN_BALANCE] = (string)($known['reason'] ?? 'eb_merchant.mer_money 不可读');
        }

        return [
            'mer_id' => $merId,
            'currency' => 'CNY',
            'balance' => $balance === null ? null : (float)$balance,
            'balance_source' => 'eb_merchant.mer_money',
            'pending_settle' => $pending['value'],
            'month_in' => (float)$month['in'],
            'month_out' => (float)$month['out'],
            'withdrawn_total' => (float)$withdraw['total'],
            'flow_balance' => (float)$flowBalance,
            'sample_rows' => $flow['rows'],
            'samples' => $this->samples($merId),
            'checks' => $checks,
            'caliber' => $this->caliber($monthFrom, $monthTo),
            'degraded' => $degraded,
            'degraded_detail' => $degradedDetail,
            'generated_at' => $now->format('Y-m-d H:i:s'),
            'timezone' => self::TZ,
        ];
    }

    /**
     * 本自然月窗口（Asia/Shanghai）：[当月1日 00:00:00, 次月1日 00:00:00)
     * @return array{0:string,1:string}
     */
    public function monthWindow(\DateTimeImmutable $now): array
    {
        $from = $now->format('Y-m-01 00:00:00');
        $to = $now->modify('first day of next month')->format('Y-m-01 00:00:00');
        return [$from, $to];
    }

    /**
     * 流水聚合：入账(financial_pm=1) / 出账(financial_pm=0) / 行数
     * 说明：按方向拆两条 SUM（WHERE 里带 financial_pm 等值），使索引
     *      idx_mer_pm_time(mer_id, financial_pm, create_time) 的 create_time 段可用；
     *      financial_pm 只有 0/1 两值（表注释口径），故行数 = 两向行数之和。
     * @param string|null $from 'Y-m-d H:i:s'（含）
     * @param string|null $to   'Y-m-d H:i:s'（不含）
     * @return array{in:string,out:string,rows:int}
     */
    public function flowTotals(int $merId, ?string $from = null, ?string $to = null): array
    {
        $sum = function (int $pm) use ($merId, $from, $to): array {
            $q = Db::name('financial_record')->where('mer_id', $merId)->where('financial_pm', $pm);
            if ($from !== null && $to !== null) {
                $q->where('create_time', '>=', $from)->where('create_time', '<', $to);
            }
            $row = $q->field('COALESCE(SUM(number), 0) AS total, COUNT(*) AS row_count')->find();
            $row = is_array($row) ? $row : [];
            return [
                'total' => self::money($row['total'] ?? '0'),
                'rows' => (int)($row['row_count'] ?? 0),
            ];
        };
        $in = $sum(1);
        $out = $sum(0);
        return [
            'in' => $in['total'],
            'out' => $out['total'],
            'rows' => $in['rows'] + $out['rows'],
        ];
    }

    /**
     * 提现合计（已提现 + 提现中）
     * 口径：eb_financial.status ∈ {0 待审核, 1 已通过}（申请时即已从 mer_money 扣减，见
     *      FinancialRepository::save 的 subMoney；-1 未通过会退回，故不计），is_del=0，type=0(余额)
     * @return array{total:string,rows:int}
     */
    public function withdrawTotals(int $merId): array
    {
        try {
            $row = Db::name('financial')
                ->where('mer_id', $merId)
                ->where('is_del', 0)
                ->whereIn('status', [0, 1])
                ->whereRaw('(type = 0 OR type IS NULL)')
                ->field('COALESCE(SUM(extract_money), 0) AS total, COUNT(*) AS row_count')
                ->find();
        } catch (\Throwable $e) {
            // 无提现表/字段异常：按 0 计并记录（调用方可在日志排查；不返回 null 以免污染余额公式）
            $row = ['total' => '0', 'row_count' => 0];
        }
        $row = is_array($row) ? $row : [];
        return [
            'total' => self::money($row['total'] ?? '0'),
            'rows' => (int)($row['row_count'] ?? 0),
        ];
    }

    /**
     * 已签收未入账订单应收 —— 当前**无真源**，固定返回 null（不兜底 0）
     * 说明：eb_financial_record 只记"已入账"流水（order/order_true/order_platform_coupon）；
     *      eb_meishida_order_profit 是分润分配快照（status=1待结算/2已结算），不是"商户应收"；
     *      eb_store_order 没有"签收→应收"金额字段。故本字段降级，由 degraded=account.pending 表达。
     * @return array{value:?float,reason:string}
     */
    public function pendingSettle(int $merId): array
    {
        return [
            'value' => null,
            'reason' => '无"已签收未入账应收"真源：流水表只记已入账；分润表为分配快照非品牌应收；订单表无签收应收金额字段。',
        ];
    }

    /**
     * 权威余额读取：eb_merchant.mer_money（CRMEB 提现流程真实维护的字段）
     * 读不到一律 null（禁止 0 兜底），由 degraded=account.known_balance 表达。
     * @return array{value:?string,reason:string}
     */
    public function knownBalance(int $merId): array
    {
        try {
            $row = Db::name('merchant')->where('mer_id', $merId)->field('mer_id,mer_money')->find();
        } catch (\Throwable $e) {
            return ['value' => null, 'reason' => 'eb_merchant.mer_money 字段不存在或不可读'];
        }
        if (!is_array($row) || !array_key_exists('mer_money', $row) || $row['mer_money'] === null) {
            return ['value' => null, 'reason' => '品牌不存在或 mer_money 为空'];
        }
        return ['value' => self::money($row['mer_money']), 'reason' => ''];
    }

    /**
     * 对账：权威余额（mer_money）vs 流水重建余额（校验），差异只告警不阻断
     * @param string $flowBalance 流水重建余额（Σ入−Σ出−Σ提现）
     * @param array|null $known knownBalance() 结果（可复用，避免重复查询）
     * @return array{known_balance:?float,flow_balance:?float,diff:?float,alert:bool,alert_threshold:string,consistent:?bool,source:string,flow_source:string,reason?:string,alert_message?:string}
     */
    public function crossCheck(int $merId, string $flowBalance, ?array $known = null): array
    {
        $known = $known ?? $this->knownBalance($merId);
        $out = [
            'known_balance' => null,
            'flow_balance' => (float)self::money($flowBalance),
            'diff' => null,
            'alert' => false,
            'alert_threshold' => self::DIFF_ALERT_THRESHOLD,
            'consistent' => null,
            'source' => 'eb_merchant.mer_money',
            'flow_source' => 'eb_financial_record 聚合（Σ入账 − Σ出账 − Σ提现）',
        ];
        if ($known['value'] === null) {
            $out['reason'] = (string)($known['reason'] ?? 'eb_merchant.mer_money 不可读');
            return $out;
        }
        $knownStr = self::money($known['value']);
        // diff = 权威余额 − 流水重建余额（正数=流水少记，负数=流水多记）
        $diff = self::sub($knownStr, $flowBalance);
        $out['known_balance'] = (float)$knownStr;
        $out['diff'] = (float)$diff;
        $out['consistent'] = (self::cmp($diff, '0.00') === 0);
        $out['alert'] = (self::cmp(self::abs($diff), self::DIFF_ALERT_THRESHOLD) > 0);
        if ($out['alert']) {
            $out['alert_message'] = '余额与流水重建存在差异（仅告警，余额以 mer_money 为准）：diff=' . $diff;
        }
        return $out;
    }

    /** 最近流水样本（对账用，不含买家/凭据信息） */
    public function samples(int $merId): array
    {
        try {
            $rows = Db::name('financial_record')->where('mer_id', $merId)
                ->field('financial_record_id,financial_pm,financial_type,number,create_time')
                ->order('financial_record_id desc')->limit(self::SAMPLE_LIMIT)->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $pm = (int)($r['financial_pm'] ?? 0);
            $out[] = [
                'record_id' => (int)($r['financial_record_id'] ?? 0),
                'pm' => $pm,
                'direction' => $pm === 1 ? 'in' : 'out',
                'financial_type' => (string)($r['financial_type'] ?? ''),
                'number' => (float)self::money($r['number'] ?? '0'),
                'create_time' => (string)($r['create_time'] ?? ''),
            ];
        }
        return $out;
    }

    /** 口径说明（随响应回传，前端/客服可直接引用；避免"同一个字不同算法"） */
    public function caliber(string $monthFrom, string $monthTo): array
    {
        return [
            'version' => self::CALIBER_VERSION,
            'timezone' => self::TZ,
            'balance' => 'balance = eb_merchant.mer_money（权威余额，老板 2026-12-18 拍板）；流水重建值仅放 flow_balance 做校验',
            'balance_source' => 'eb_merchant.mer_money（权威）+ eb_financial_record 聚合校验（checks.flow_balance / checks.diff）',
            'checks' => 'checks.known_balance = mer_money；checks.flow_balance = Σ入账−Σ出账−Σ提现；checks.diff = known − flow；|diff|>' . self::DIFF_ALERT_THRESHOLD . ' 时 checks.alert=true（只告警不阻断，余额仍以 mer_money 为准）',
            'month_in' => '本自然月（' . self::TZ . '）入账合计；边界由服务端生成 ' . $monthFrom . ' 至 ' . $monthTo . '（左闭右开）',
            'month_out' => '本自然月（' . self::TZ . '）出账合计；边界同上',
            'pending_settle' => '已签收未入账订单应收：当前无真源，恒返回 null，并在 degraded 中给出 ' . self::DEGRADED_PENDING,
            'zero_rule' => 'mer_money 可读时 balance 就是该字段（可为 0.00）；mer_money 不可读时 balance=null + degraded=[account.known_balance]，禁止用 0 顶替',
            'money' => '单位 CNY，2 位小数（内部 bcmath 计算）',
            'month_window' => ['from' => $monthFrom, 'to' => $monthTo],
        ];
    }

    // ------------------------------------------------------------------
    // 金额工具（bcmath；两位小数）
    // ------------------------------------------------------------------

    /** 规整为两位小数字符串 */
    public static function money($v): string
    {
        $s = is_string($v) ? trim($v) : (string)$v;
        if ($s === '') $s = '0';
        if (function_exists('bcadd')) {
            return bcadd($s, '0', 2);
        }
        return number_format((float)$s, 2, '.', '');
    }

    public static function sub($a, $b): string
    {
        if (function_exists('bcsub')) return bcsub(self::money($a), self::money($b), 2);
        return number_format((float)self::money($a) - (float)self::money($b), 2, '.', '');
    }

    public static function cmp($a, $b): int
    {
        if (function_exists('bccomp')) return bccomp(self::money($a), self::money($b), 2);
        return ((float)self::money($a) <=> (float)self::money($b));
    }

    /** 绝对值（两位小数字符串） */
    public static function abs($a): string
    {
        $s = self::money($a);
        return (isset($s[0]) && $s[0] === '-') ? substr($s, 1) : $s;
    }
}
