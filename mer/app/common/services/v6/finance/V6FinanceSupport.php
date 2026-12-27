<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · W3 分润结算与商户财务 · 口径与工具层（唯一口径声明处）
// +----------------------------------------------------------------------
// | 批次：W3-be-finance（2026-12-18）｜角色 R4
// |
// | 本类只做「口径 + 纯函数 + 只读查询脚手架」，不含业务分支；业务在
// |   V6ProfitService（E 域：平台分润与结算）
// |   V6MerchantFinanceService（K 域：商户财务/客户/提现/对账）
// | 两个 Service 里禁止再各写一份金额换算/日期解析/测试单排除。
// |
// | 铁律（本批次 lead 下达，逐条落在这里）：
// |   1) 金额：出参同时给 *_cents(int，整数分) 与两位小数字符串；SQL 侧
// |      CAST(ROUND(SUM(x)*100) AS SIGNED) 取整分，PHP 侧只做整数↔字符串，
// |      全程不做浮点运算（沿用 V6M6Caliber 的既有纪律）。
// |   2) 缺数据：null + degraded[]，禁止 0 兜底。**注意区分**：
// |      「表存在但确实 0 行」= 真实统计值 0 / "0.00"（可以返 0）；
// |      「表/列缺失、SQL 失败、依赖不可用」= null + degraded 码（绝不返 0）。
// |   3) 时区：Asia/Shanghai；DB 会话是 UTC，但业务时间列是「北京字面值
// |      写入→读出同值」round-trip，故一律用 PHP 字面值比较，不用 NOW()/
// |      UNIX_TIMESTAMP() 参与业务窗口。
// |   4) 测试单/测试商户：复用已上线 TestDataIsolationService（配置
// |      profit.test_order_ids / test.merchant_ids，默认 [547,990927] / [13,46]）。
// |   5) 术语（严格）：平台分润佣金 / 分润对象佣金 / 商户毛利；
// |      禁止「平台抽成 / 平台服务费 / 毛利池 / 留存」。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use app\common\services\meishida\TestDataIsolationService;
use think\facade\Db;

final class V6FinanceSupport
{
    /** 口径版本（出参 caliber.version，前端/验收/文档同一份） */
    public const CALIBER_VERSION = 'v6w3.20261218';

    public const TZ = 'Asia/Shanghai';

    public const PAGE_DEFAULT = 20;
    public const PAGE_MAX = 100;

    /** 分页单页硬上限（导出/对账明细用） */
    public const ROW_HARD_MAX = 500;

    // ==================================================================
    // 表名（不带 eb_ 前缀；Db::name() 自动加前缀）
    // ==================================================================
    public const T_ORDER = 'store_order';
    public const T_ORDER_PROFIT = 'meishida_order_profit';
    public const T_PLAN = 'meishida_profit_plan';
    public const T_RULE = 'meishida_profit_rule';
    public const T_RULE_ITEM = 'meishida_profit_rule_item';
    public const T_RULE_SET = 'meishida_profit_rule_set';
    public const T_RULE_V2 = 'meishida_profit_rule_v2';
    public const T_RULE_CHANGE = 'meishida_profit_rule_change';
    public const T_LINE = 'meishida_profit_line';
    public const T_LINE_CHANGE = 'meishida_profit_line_change';
    public const T_LINE_CONFIRM = 'meishida_profit_line_confirm';
    public const T_SNAPSHOT_ITEM = 'meishida_profit_snapshot_item';
    public const T_SETTLE_BATCH = 'meishida_settle_batch';
    public const T_WITHDRAW = 'meishida_withdraw';
    public const T_FINANCIAL = 'financial';
    public const T_MERCHANT = 'merchant';
    public const T_MERCHANT_ADMIN = 'merchant_admin';
    public const T_MERCHANT_MONEY = 'shopping_credits_merchant_money_record';
    public const T_RECON_BATCH = 'meishida_pay_recon_batch';
    public const T_RECON_DIFF = 'meishida_pay_recon_diff';
    public const T_COMMISSION_CONFIG = 'meishida_commission_config';
    public const T_SYSTEM_CONFIG_VALUE = 'system_config_value';
    public const T_OPERATE_LOG = 'operate_log';

    // ==================================================================
    // 状态字典（前后端/文档共用；改文案只改这里）
    // ==================================================================

    /** 分润快照状态：1 待结算 / 2 已结算 / 3 已冲正 */
    public const PROFIT_STATUS_TEXT = [1 => '待结算', 2 => '已结算', 3 => '已冲正'];

    /** 规则模式（W1-S2-2：新两线 lines 按 profit_line 展示 自然单/联盟内单；旧 new/legacy/空 统一「历史快照」） */
    public const RULE_MODE_TEXT = [
        'lines' => '两线',
        'new' => '历史快照',
        'legacy' => '历史快照',
        'v1' => '历史快照',
        '' => '历史快照',
    ];

    /** 归属线状态（line_status） */
    public const LINE_STATUS_TEXT = [
        'matched' => '历史快照',
        'natural' => '自然单',
        'alliance' => '联盟内单',
        'line_missing' => '历史快照·待核对',
        'distributor_not_bound' => '历史快照·待核对',
        'legacy_salesman' => '历史快照',
        'legacy_natural' => '历史快照',
        '' => '未标记',
    ];

    /** 按 rule_mode + profit_line 取展示文案（唯一入口） */
    public static function ruleModeText(string $ruleMode, string $profitLine = ''): string
    {
        if ($ruleMode === 'lines') {
            return $profitLine === 'alliance' ? '联盟内单' : '自然单';
        }
        return self::RULE_MODE_TEXT[$ruleMode] ?? '历史快照';
    }

    /** 商户提现单（eb_financial.status）：0 待审核 / 1 通过 / -1 未通过 */
    public const FINANCIAL_STATUS_TEXT = [
        0 => '待审核',
        1 => '已通过',
        -1 => '已驳回',
    ];

    /** 收款方式（eb_financial.financial_type） */
    public const FINANCIAL_TYPE_TEXT = [1 => '银行卡', 2 => '微信', 3 => '支付宝'];

    /** 规则变更单状态（eb_meishida_profit_line_change.status） */
    public const LINE_CHANGE_STATUS_TEXT = [
        0 => '待平台审核',
        1 => '待商户确认',
        2 => '已生效',
        3 => '待修改',
        4 => '已拒绝',
        5 => '已撤回',
        6 => '已过期',
        7 => '已归档',
    ];

    /** 规则变更动作（eb_meishida_profit_rule_change.action） */
    public const RULE_CHANGE_ACTION_TEXT = [
        'create' => '新建',
        'update' => '修改',
        'disable' => '停用',
        'publish' => '发布',
        'archive' => '归档',
        'rollback' => '回滚',
    ];

    // ==================================================================
    // 金额（整数分，禁浮点）
    // ==================================================================

    /** 元 → 整数分；null/''/非法 → null（不兜底 0） */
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
        $parts = explode('.', $s, 2);
        $yuan = (int)$parts[0];
        $frac = isset($parts[1]) ? str_pad(substr($parts[1], 0, 2), 2, '0') : '00';
        $cents = $yuan * 100 + (int)$frac;
        return $neg ? -$cents : $cents;
    }

    /** 整数分 → 两位小数字符串；null 保留 null */
    public static function centsToYuan($cents): ?string
    {
        if ($cents === null || $cents === '') {
            return null;
        }
        $c = (int)$cents;
        $neg = $c < 0;
        if ($neg) {
            $c = -$c;
        }
        $out = intdiv($c, 100) . '.' . str_pad((string)($c % 100), 2, '0', STR_PAD_LEFT);
        return $neg ? '-' . $out : $out;
    }

    /** 分 → 元（float，仅用于比例计算，不出参） */
    public static function centsToFloat($cents): float
    {
        return $cents === null ? 0.0 : ((int)$cents) / 100;
    }

    /** 比例（%）：分母 <=0 → null（不返 0，避免"0%佣金"误导） */
    public static function ratePct($numeratorCents, $denominatorCents): ?float
    {
        $d = (int)$denominatorCents;
        if ($d <= 0) {
            return null;
        }
        return round(((int)$numeratorCents) / $d * 100, 2);
    }

    /** 百分比数值（20.00 = 20%）用字符串保留两位，null 透传 */
    public static function pct($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        return number_format((float)$v, 2, '.', '');
    }

    /** SQL 金额列 → 整数分表达式（统一入口，禁止各写一份） */
    public static function centsExpr(string $col): string
    {
        return 'CAST(ROUND(COALESCE(SUM(' . $col . '),0)*100) AS SIGNED)';
    }

    /** SQL 已是整数分的列 → 整数分表达式（不再乘 100；避免二次放大） */
    public static function sumIntExpr(string $col): string
    {
        return 'CAST(ROUND(COALESCE(SUM(' . $col . '),0)) AS SIGNED)';
    }

    // ==================================================================
    // 时间 / 周期
    // ==================================================================

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    public static function today(): string
    {
        return date('Y-m-d');
    }

    /** 本月 [月初 00:00:00, 今天 23:59:59]（含今天，避免"本月"含未来日空窗） */
    public static function currentMonthRange(): array
    {
        return [date('Y-m-01') . ' 00:00:00', self::today() . ' 23:59:59'];
    }

    public static function isValidDate(string $v): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $v));
        return checkdate($m, $d, $y);
    }

    /**
     * 周期解析：period=YYYY-MM | YYYY-MM-DD~YYYY-MM-DD | 或 date_from/date_to
     * 未传 → 本月（[月初, 今天 23:59:59]）。
     * @return array{ok:bool,code?:string,msg?:string,field?:string,from?:string,to?:string,code_period?:string,label?:string}
     */
    public static function parsePeriod(array $params): array
    {
        $period = trim((string)($params['period'] ?? ''));
        $from = trim((string)($params['date_from'] ?? ''));
        $to = trim((string)($params['date_to'] ?? ''));

        if ($period !== '') {
            if (preg_match('/^\d{4}-\d{2}$/', $period)) {
                [$y, $m] = array_map('intval', explode('-', $period));
                if ($m < 1 || $m > 12) {
                    return self::periodError('period', 'period 月份非法（应为 YYYY-MM，月份 01–12）');
                }
                $first = sprintf('%04d-%02d-01', $y, $m);
                $lastDay = (int)date('t', strtotime($first));
                return [
                    'ok' => true,
                    'from' => $first . ' 00:00:00',
                    'to' => sprintf('%04d-%02d-%02d', $y, $m, $lastDay) . ' 23:59:59',
                    'code_period' => $period,
                    'label' => $first . '~' . sprintf('%04d-%02d-%02d', $y, $m, $lastDay),
                ];
            }
            if (strpos($period, '~') !== false) {
                [$a, $b] = array_map('trim', explode('~', $period, 2));
                if (!self::isValidDate($a) || !self::isValidDate($b)) {
                    return self::periodError('period', 'period 区间格式须为 YYYY-MM-DD~YYYY-MM-DD（真实日期）');
                }
                if (strcmp($a, $b) > 0) {
                    return self::periodError('period', 'period 起点不得晚于终点');
                }
                return [
                    'ok' => true,
                    'from' => $a . ' 00:00:00',
                    'to' => $b . ' 23:59:59',
                    'code_period' => $period,
                    'label' => $a . '~' . $b,
                ];
            }
            return self::periodError('period', 'period 仅支持 YYYY-MM 或 YYYY-MM-DD~YYYY-MM-DD');
        }

        if ($from !== '' || $to !== '') {
            foreach ([['date_from', $from], ['date_to', $to]] as [$f, $v]) {
                if ($v !== '' && !self::isValidDate($v)) {
                    return self::periodError($f, '日期格式须为 YYYY-MM-DD（且为真实存在的日期）');
                }
            }
            if ($from !== '' && $to !== '' && strcmp($from, $to) > 0) {
                return self::periodError('date_from', 'date_from 不得晚于 date_to');
            }
            $f = $from !== '' ? $from : '1970-01-01';
            $t = $to !== '' ? $to : self::today();
            return [
                'ok' => true,
                'from' => $f . ' 00:00:00',
                'to' => $t . ' 23:59:59',
                'code_period' => $f . '~' . $t,
                'label' => $f . '~' . $t,
            ];
        }

        [$f, $t] = self::currentMonthRange();
        return [
            'ok' => true,
            'from' => $f,
            'to' => $t,
            'code_period' => substr($f, 0, 7),
            'label' => substr($f, 0, 10) . '~' . substr($t, 0, 10),
        ];
    }

    private static function periodError(string $field, string $msg): array
    {
        return ['ok' => false, 'code' => 'PARAM_INVALID', 'msg' => $msg, 'field' => $field];
    }

    // ==================================================================
    // 分页 / 排序
    // ==================================================================

    /** @return array{0:int,1:int} [page, pageSize]（pageSize 上限 100） */
    public static function pageParams($request): array
    {
        $page = (int)$request->param('page', 1);
        $pageSize = (int)$request->param('pageSize', self::PAGE_DEFAULT);
        if ($page < 1) {
            $page = 1;
        }
        if ($page > 100000) {
            $page = 100000;
        }
        if ($pageSize < 1) {
            $pageSize = self::PAGE_DEFAULT;
        }
        if ($pageSize > self::PAGE_MAX) {
            $pageSize = self::PAGE_MAX;
        }
        return [$page, $pageSize];
    }

    /** 排序白名单（未命中回默认；ORDER BY 片段只由本方法拼，绝不直拼入参） */
    public static function orderBy($request, array $whitelist, string $defaultField, string $defaultDir = 'desc'): string
    {
        $field = (string)$request->param('sort', $defaultField);
        $dir = strtolower((string)$request->param('order', $defaultDir)) === 'asc' ? 'ASC' : 'DESC';
        if (!in_array($field, $whitelist, true)) {
            $field = $defaultField;
        }
        return $field . ' ' . $dir;
    }

    /**
     * 分页信封（与 V6Support::pageEnvelope 同构，本波次统一在 Service 里返回数组）。
     * total 允许 null：数据源不可用（表/列缺失）时必须返 null + degraded，
     * **禁止用 0 冒充"共 0 条"**（0 是真实统计值，语义不同）。
     */
    public static function pageEnvelope(array $list, $total, int $page, int $pageSize, array $extra = []): array
    {
        $isNum = is_int($total) || (is_numeric($total) && $total !== null);
        return array_merge([
            'list' => array_values($list),
            'total' => $isNum ? (int)$total : null,
            'page' => $page,
            'pageSize' => $pageSize,
            'total_pages' => ($isNum && $pageSize > 0) ? (int)ceil(((int)$total) / $pageSize) : null,
        ], $extra);
    }

    // ==================================================================
    // 测试单 / 测试商户（复用已上线隔离服务）
    // ==================================================================

    public static function testOrderIds(): array
    {
        try {
            return TestDataIsolationService::testOrderIds();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function testMerchantIds(): array
    {
        try {
            return TestDataIsolationService::testMerchantIds();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 给 order_profit 查询加排除条件（is_test=0 + 测试单 ID + 测试商户）。
     * @param string $alias 表别名（如 'p.'）；空表示不加别名
     * @return string SQL 片段（AND 开头可直接拼接），并同步给 $bind 追加命名绑定
     */
    public static function profitExcludeSql(string $alias, array &$bind, string $merAlias = ''): string
    {
        $a = $alias === '' ? '' : rtrim($alias, '.') . '.';
        $merCol = ($merAlias !== '' ? rtrim($merAlias, '.') . '.' : $a) . 'mer_id';
        $sql = ' AND ' . $a . 'is_test = 0';
        $ids = self::testOrderIds();
        if ($ids) {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            $sql .= ' AND ' . $a . 'order_id NOT IN (' . implode(',', $ids) . ')';
        }
        $merIds = self::testMerchantIds();
        if ($merIds) {
            $merIds = array_values(array_unique(array_map('intval', $merIds)));
            $sql .= ' AND ' . $merCol . ' NOT IN (' . implode(',', $merIds) . ')';
        }
        return $sql;
    }

    /** 给 store_order 查询加排除条件（测试单 ID + 测试商户） */
    public static function orderExcludeSql(string $alias, array &$bind): string
    {
        $a = $alias === '' ? '' : rtrim($alias, '.') . '.';
        $sql = '';
        $ids = self::testOrderIds();
        if ($ids) {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            $sql .= ' AND ' . $a . 'order_id NOT IN (' . implode(',', $ids) . ')';
        }
        $merIds = self::testMerchantIds();
        if ($merIds) {
            $merIds = array_values(array_unique(array_map('intval', $merIds)));
            $sql .= ' AND ' . $a . 'mer_id NOT IN (' . implode(',', $merIds) . ')';
        }
        return $sql;
    }

    /** 该商户是否属于测试商户（账单/资金类接口直接空态） */
    public static function isTestMerchant(int $merId): bool
    {
        return $merId > 0 && in_array($merId, self::testMerchantIds(), true);
    }

    // ==================================================================
    // 商户余额与提现策略（复用线上 /mer 与 /sys 的同一套语义）
    // ==================================================================

    /**
     * 提现策略（真源 eb_system_config_value，与老 /mer 提现页 systemConfig() 同源）：
     *   extract_minimum_line  = 余额保留线（押金语义，余额须大于它才可提）
     *   extract_minimum_num   = 单笔最低提现金额
     *   extract_maxmum_num    = 单笔最高提现金额（0=不限，沿用线上拼写）
     *   extract_switch        = 提现开关（0=关闭）
     * 缺行 → 0（线上同款默认）并在 degraded 声明「策略项缺失」。
     * @return array{ok:bool,min_line_cents:int,min_amount_cents:int,max_amount_cents:int,switch_on:bool,missing:array,degraded:array}
     */
    public static function withdrawPolicy(): array
    {
        $defaults = [
            'extract_minimum_line' => '0',
            'extract_minimum_num' => '0',
            'extract_maxmum_num' => '0',
            'extract_switch' => '1',
        ];
        $missing = [];
        $degraded = [];
        $values = $defaults;
        try {
            $rows = Db::name(self::T_SYSTEM_CONFIG_VALUE)
                ->whereIn('config_key', array_keys($defaults))
                ->field('config_key,value')
                ->select()->toArray();
            $found = [];
            foreach ((array)$rows as $r) {
                $k = (string)($r['config_key'] ?? '');
                if ($k === '') {
                    continue;
                }
                $found[$k] = true;
                $values[$k] = (string)($r['value'] ?? '');
            }
            foreach (array_keys($defaults) as $k) {
                if (!isset($found[$k])) {
                    $missing[] = $k;
                }
            }
            if ($missing) {
                // 缺失项本身就是"配置数据缺口"，需要让前端知道用了默认值
                $degraded[] = 'withdraw.policy_default';
            }
        } catch (\Throwable $e) {
            // 读不到配置表：策略不可信，直接降级（返回 ok=false，由调用方决定是否拦写）
            return [
                'ok' => false,
                'min_line_cents' => 0,
                'min_amount_cents' => 0,
                'max_amount_cents' => 0,
                'switch_on' => false,
                'missing' => array_keys($defaults),
                'degraded' => ['withdraw.policy_unavailable'],
            ];
        }
        $switch = trim((string)$values['extract_switch']);
        return [
            'ok' => true,
            'min_line_cents' => (int)(self::toCents($values['extract_minimum_line']) ?? 0),
            'min_amount_cents' => (int)(self::toCents($values['extract_minimum_num']) ?? 0),
            'max_amount_cents' => (int)(self::toCents($values['extract_maxmum_num']) ?? 0),
            'switch_on' => $switch === '1' || $switch === 'true',
            'missing' => $missing,
            'degraded' => $degraded,
        ];
    }

    /** 商户余额（整数分）；商户不存在 → null */
    public static function merchantBalanceCents(int $merId): ?int
    {
        if ($merId <= 0) {
            return null;
        }
        $v = Db::name(self::T_MERCHANT)->where('mer_id', $merId)->value('mer_money');
        return self::toCents($v);
    }

    /**
     * 商户结算账户（eb_merchant.financial_bank / financial_wechat / financial_alipay + financial_type）
     * 只出脱敏后的信息，绝不出完整卡号/账号。
     * @return array{configured:bool,type:?int,type_text:?string,masked:?string,holder_masked:?string}
     */
    public static function merchantAccount(int $merId, ?int $type = null): array
    {
        $out = ['configured' => false, 'type' => null, 'type_text' => null, 'masked' => null, 'holder_masked' => null];
        if ($merId <= 0) {
            return $out;
        }
        $row = Db::name(self::T_MERCHANT)
            ->where('mer_id', $merId)
            ->field('mer_id,financial_bank,financial_wechat,financial_alipay,financial_type')
            ->find();
        if (!$row) {
            return $out;
        }
        $t = $type !== null ? (int)$type : (int)($row['financial_type'] ?? 0);
        if (!isset(self::FINANCIAL_TYPE_TEXT[$t])) {
            $t = (int)($row['financial_type'] ?? 1);
        }
        $col = [
            1 => 'financial_bank',
            2 => 'financial_wechat',
            3 => 'financial_alipay',
        ][$t] ?? 'financial_bank';
        $raw = (string)($row[$col] ?? '');
        if (trim($raw) === '') {
            $out['type'] = $t;
            $out['type_text'] = self::FINANCIAL_TYPE_TEXT[$t] ?? null;
            return $out;
        }
        $acc = json_decode($raw, true);
        if (!is_array($acc)) {
            $out['type'] = $t;
            $out['type_text'] = self::FINANCIAL_TYPE_TEXT[$t] ?? null;
            $out['configured'] = true;
            $out['masked'] = self::maskAccount((string)$raw);
            return $out;
        }
        $out['type'] = $t;
        $out['type_text'] = self::FINANCIAL_TYPE_TEXT[$t] ?? null;
        $out['holder_masked'] = self::maskPersonName((string)($acc['name'] ?? ''));
        $val = '';
        if ($t === 1) {
            $val = (string)($acc['bank_code'] ?? '');
        } elseif ($t === 2) {
            $val = (string)($acc['wechat'] ?? '');
        } else {
            $val = (string)($acc['alipay'] ?? '');
        }
        $out['configured'] = trim($val) !== '';
        $out['masked'] = $val === '' ? null : self::maskAccount($val);
        return $out;
    }

    /** 账号脱敏：长度 >8 保留前后 4 位，否则只留末位；空 → null */
    public static function maskAccount(string $v): ?string
    {
        $s = trim($v);
        $len = mb_strlen($s);
        if ($len === 0) {
            return null;
        }
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        if ($len <= 8) {
            return mb_substr($s, 0, 1) . str_repeat('*', $len - 2) . mb_substr($s, -1);
        }
        return mb_substr($s, 0, 4) . str_repeat('*', max(2, $len - 8)) . mb_substr($s, -4);
    }

    /** 人名脱敏：只留首字 */
    public static function maskPersonName(string $v): ?string
    {
        $s = trim($v);
        if ($s === '') {
            return null;
        }
        return mb_substr($s, 0, 1) . str_repeat('*', max(0, mb_strlen($s) - 1));
    }

    // ==================================================================
    // 写接口审计（只写 operate_log，不新造审计表）
    // ==================================================================

    /**
     * 记一条操作审计（type: 1 平台 / 2 商户，与 eb_operate_log 语义一致）。
     * 失败只降级不阻断主流程（审计失败会返回 degraded 码）。
     * @return bool 是否写入成功
     */
    public static function audit(array $row): bool
    {
        $now = self::now();
        $data = [
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'title' => mb_substr((string)($row['title'] ?? ''), 0, 200),
            'relevance_id' => (int)($row['relevance_id'] ?? 0),
            'relevance_title' => mb_substr((string)($row['relevance_title'] ?? ''), 0, 200),
            'relevance_type' => mb_substr((string)($row['relevance_type'] ?? ''), 0, 100),
            'type' => (string)($row['type'] ?? '1'),
            'category' => mb_substr((string)($row['category'] ?? 'financial'), 0, 100),
            'action' => mb_substr((string)($row['action'] ?? ''), 0, 100),
            'operator_role_id' => (int)($row['operator_role_id'] ?? 0),
            'operator_role_nickname' => mb_substr((string)($row['operator_role_nickname'] ?? ''), 0, 100),
            'operator_uid' => mb_substr((string)($row['operator_uid'] ?? '0'), 0, 100),
            'operator_nickname' => mb_substr((string)($row['operator_nickname'] ?? ''), 0, 100),
            'mark' => mb_substr((string)($row['mark'] ?? ''), 0, 1900),
            'create_time' => $now,
        ];
        try {
            Db::name(self::T_OPERATE_LOG)->insert($data);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ==================================================================
    // 口径声明（出参 caliber 用；前后端与验收共用一份）
    // ==================================================================

    /** E 域（平台分润/结算）口径 */
    public static function profitCaliber(array $extra = []): array
    {
        return array_merge([
            'version' => self::CALIBER_VERSION,
            'timezone' => self::TZ,
            'amount_unit' => '出参 *_cents 为整数分；不带 _cents 的为两位小数字符串（仅展示）',
            'amount_rule' => '含运费不含税；金额一律两位小数；千分位由前端处理',
            'profit_source' => '以 eb_meishida_order_profit 分润快照为真源（两线 calc_version/rule_mode=lines，按 profit_line 区分自然单/联盟内单；旧快照为历史快照）',
            'period_field' => 'order_profit.create_time（快照生成时间，与既有 /mer/meishida/profit-line/bill/lst 同源）',
            'test_orders' => '排除：配置测试单(profit.test_order_ids) + 测试商户(test.merchant_ids=13/46) + is_test=1',
            'terms' => '平台分润佣金 / 角色分润 / 商户毛利（禁用"抽成/服务费/毛利池/留存"）',
            'missing' => 'null + degraded[]，禁止 0 兜底（表存在且确实 0 行时返真实 0）',
        ], $extra);
    }

    /** K 域（商户财务）口径 */
    public static function merchantCaliber(array $extra = []): array
    {
        return array_merge([
            'version' => self::CALIBER_VERSION,
            'timezone' => self::TZ,
            'amount_unit' => '出参 *_cents 为整数分；不带 _cents 的为两位小数字符串（仅展示）',
            'amount_rule' => '含运费不含税；金额一律两位小数',
            'balance_source' => 'eb_merchant.mer_money（商户余额；提现申请即扣减，与线上 /mer 提现页同一语义）',
            'ledger_source' => 'eb_shopping_credits_merchant_money_record（余额变动流水）+ eb_financial（提现单）；两者皆空时按分润快照派生并标 derived',
            'test_orders' => '排除：配置测试单 + 测试商户 + is_test=1',
            'terms' => '平台分润佣金 / 分润对象佣金 / 商户毛利（禁用"抽成/服务费/毛利池/留存"）',
            'missing' => 'null + degraded[]，禁止 0 兜底',
        ], $extra);
    }

    /** 安全取字符串（null 保持 null，不转 ''） */
    public static function strOrNull($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string)$v;
        return $s === '' ? null : $s;
    }

    /** 安全取整数（非法 → null） */
    public static function intOrNull($v): ?int
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return null;
        }
        return (int)$v;
    }

    /** 时间字面值（null 透传；统一 'Y-m-d H:i:s'） */
    public static function ts($v): ?string
    {
        if ($v === null || $v === '' || $v === '0000-00-00 00:00:00') {
            return null;
        }
        $t = strtotime((string)$v);
        return $t === false ? null : date('Y-m-d H:i:s', $t);
    }
}
