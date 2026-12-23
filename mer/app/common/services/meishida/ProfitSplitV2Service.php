<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润 v2 · S2 引擎（三单型口径 + 联盟比例可配）· 只算不落账
// |
// | 文件：app/common/services/meishida/ProfitSplitV2Service.php
// | 版本：v2-s2-20261221（在 S1 基础上只改「联盟跨店单」比例来源，其余口径/算法一行未动）
// |
// | S2 变更（老板 2026-12-21 口径）：
// |   联盟跨店单比例不再吃三个独立配置，而是**以绑定比例为主口径**：
// |     绑定比例 = split.alliance_bind_rate（后台可改，建议 20–60，硬边界 0–80）
// |     平台比例 = 90 − 绑定比例（公式，不再单独相信 split.alliance_platform_rate）
// |     成交商户 = 10%（恒定）
// |   配置若与公式不一致 → rate_snapshot.rate_drift=1 显式留痕（不静默）
// |   历史单不受影响：比例写在 order_profit/快照里，改配置只影响之后算的单
// |
// | 口径（老板 2026-12-20 19:13 定稿三单型；2026-12-21 开工指令确认 S1 只做 dry_run）：
// |   散客单     平台 90%           成交商户 10%
// |   自店单     平台 10%           商户X（=成交商户本人）90%
// |   联盟跨店单 平台 40%  X（绑定方）50%  Y（成交方）10%
// |   分销员/业务员：平台不参与，本引擎不出现该分项
// |
// | 三条硬规则：
// |   1) 金额一律用「分」(int) 运算，禁止浮点累加；比例以「基点」(10000=100%) 整数参与；
// |   2) 平台/绑定方先 floor 取整，尾差归商户：
// |        散客 → 成交商户；自店 → 商户本人(绑定方)；跨店 → 成交商户；
// |      因此恒有 platform + bind + deal === gross（分毫不差）；
// |   3) dry_run=true 时**只读不写**（本类不出现任何 INSERT/UPDATE/DELETE）；
// |      S1 范围内 dry_run=false 直接抛错，落账由 S2/S4 接入（避免误写账单/资金）。
// |
// | 开关：split_v2_enabled（默认 0，与 profit.v4_enabled 互斥）
// |       生效闸 split_v2_effective_at（空=即时）
// | 红线：不修改任何既有表结构、不读写旧 V4 链路、不产生任何账单或资金动作。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;

class ProfitSplitV2Service
{
    /** 计算/快照版本标识（order_profit.calc_version，<=16 字符） */
    public const VERSION = 'split_v2';
    public const ENGINE = 'ProfitSplitV2Service';
    /** 尾差归属规则版本（口径变更必须升版本号；S2 因联盟比例公式化升到 v2.2） */
    public const RULE_VERSION = 'v2.2';

    /** ==== 联盟跨店单比例公式（S2 唯一口径） ==== */
    /** 平台 + 绑定 = 90（= 散客平台比例），成交商户恒 10 */
    public const ALLIANCE_BASE_PLATFORM = 90.0;
    /** 成交商户恒定比例 */
    public const ALLIANCE_DEAL_RATE = 10.0;
    /** 绑定比例硬边界（保证平台 ≥ 10%） */
    public const ALLIANCE_BIND_MIN = 0.0;
    public const ALLIANCE_BIND_MAX = 80.0;
    /** 公式标识（写进 rate_snapshot，回放时不用猜） */
    public const ALLIANCE_RATE_FORMULA = 'platform = 90 - bind; deal = 10; bind + platform + deal = 100';

    // ---------------- 三单型 ----------------
    public const TYPE_SCATTER  = 1; // 散客单：买家无有效店铺码绑定
    public const TYPE_SELF     = 2; // 自店单：绑定商户 = 成交商户
    public const TYPE_ALLIANCE = 3; // 联盟跨店单：绑定商户 X ≠ 成交商户 Y，且同圈

    public const TYPE_TEXT = [
        self::TYPE_SCATTER  => '散客单',
        self::TYPE_SELF     => '自店单',
        self::TYPE_ALLIANCE => '联盟跨店单',
    ];

    /**
     * 各单型尾差归属（老板口径）
     * 散客/跨店 → 成交商户；自店 → 绑定商户（与成交商户同一家）
     */
    public const TAIL_OWNER = [
        self::TYPE_SCATTER  => 'deal_merchant',
        self::TYPE_SELF     => 'bind_merchant',
        self::TYPE_ALLIANCE => 'deal_merchant',
    ];

    /** 内置默认比例（配置项缺失/读失败时兜底；配置存在则以配置为准） */
    public const DEFAULT_RATES = [
        self::TYPE_SCATTER  => ['platform' => 90.00, 'bind' => 0.00,  'deal' => 10.00],
        self::TYPE_SELF     => ['platform' => 10.00, 'bind' => 90.00, 'deal' => 0.00],
        self::TYPE_ALLIANCE => ['platform' => 40.00, 'bind' => 50.00, 'deal' => 10.00],
    ];

    /** 比例配置键（后台可调；散客只配平台、自店只配平台，另一侧 = 100 - 平台） */
    public const RATE_KEYS = [
        self::TYPE_SCATTER  => ['platform' => 'split.natural_platform_rate'],
        self::TYPE_SELF     => ['platform' => 'split.self_platform_rate'],
        self::TYPE_ALLIANCE => [
            'platform' => 'split.alliance_platform_rate',
            'bind'     => 'split.alliance_bind_rate',
            'deal'     => 'split.alliance_deal_rate',
        ],
    ];

    public const SWITCH_KEY       = 'split_v2_enabled';
    public const EFFECTIVE_KEY    = 'split_v2_effective_at';
    public const BIND_EXPIRE_KEY  = 'split.bind_expire_months';

    // ---------------- 判定分支 ----------------
    public const BRANCH_NO_BIND            = 'no_bind';
    public const BRANCH_BIND_INVALID       = 'bind_invalid';
    public const BRANCH_BIND_EXPIRED       = 'bind_expired';
    public const BRANCH_SELF_STORE         = 'self_store';
    public const BRANCH_ALLIANCE_CROSS     = 'alliance_cross';
    public const BRANCH_ALLIANCE_FALLBACK  = 'alliance_fallback';

    // ---------------- 降级码（不静默，全部显式返回） ----------------
    public const DEG_NO_BIND              = 'no_bind';                  // info：散客单，非异常
    public const DEG_BIND_INVALID         = 'bind_invalid';             // info：绑定已失效
    public const DEG_BIND_EXPIRED         = 'bind_expired';             // info：绑定已过期
    public const DEG_NOT_SAME_ALLIANCE    = 'not_same_alliance';        // hard：跨圈失败 → 散客
    public const DEG_ALLIANCE_MISSING     = 'alliance_missing';         // hard：联盟/成员缺失或停用
    public const DEG_COST_MISSING         = 'cost_missing';             // hard：供货价快照缺失
    public const DEG_DELIVERY_MISSING     = 'delivery_cost_missing';    // hard：运费成本缺失
    public const DEG_PACKING_MISSING      = 'packing_cost_missing';     // hard：打包成本缺失
    public const DEG_COST_UNCONFIRMED     = 'cost_unconfirmed';         // hard：成本明细未确认
    public const DEG_NON_POSITIVE_GROSS   = 'non_positive_gross';       // hard：G<=0，不分润
    public const DEG_INTERNAL_ORDER       = 'internal_order';           // info：商户自购，不分润

    public const HARD_CODES = [
        self::DEG_NOT_SAME_ALLIANCE, self::DEG_ALLIANCE_MISSING, self::DEG_COST_MISSING,
        self::DEG_DELIVERY_MISSING, self::DEG_PACKING_MISSING, self::DEG_COST_UNCONFIRMED,
        self::DEG_NON_POSITIVE_GROSS,
    ];

    /** @var array|null 配置缓存（同一进程内复用；测试/切配置后调用 resetConfig()） */
    private static $cfgCache = null;

    /** @var bool 联盟比例配置与公式是否漂移（config() 时计算；仅留痕，不影响计算） */
    private static $allianceRateDrift = false;

    // ==================================================================
    // 配置
    // ==================================================================

    public static function resetConfig(): void
    {
        self::$cfgCache = null;
        self::$allianceRateDrift = false;
    }

    /**
     * 读取 v2 自己的配置（只读 eb_meishida_commission_config，不动旧 V4 的键）
     * @return array{enabled:bool,effective_at:string,rates:array,bind_expire_months:int,source:string}
     */
    public static function config(): array
    {
        if (self::$cfgCache !== null) {
            return self::$cfgCache;
        }
        $keys = [
            self::SWITCH_KEY, self::EFFECTIVE_KEY, self::BIND_EXPIRE_KEY,
            'split.natural_platform_rate', 'split.self_platform_rate',
            'split.alliance_platform_rate', 'split.alliance_bind_rate', 'split.alliance_deal_rate',
        ];
        $rows = [];
        $source = 'default';
        try {
            $rows = Db::name('meishida_commission_config')
                ->whereIn('config_key', $keys)
                ->column('value', 'config_key');
            if (!empty($rows)) {
                $source = 'config';
            }
        } catch (\Throwable $e) {
            $rows = [];
            $source = 'default(exception)';
        }

        $num = static function (string $k, float $def) use ($rows): float {
            if (!isset($rows[$k]) || trim((string)$rows[$k]) === '') {
                return $def;
            }
            return (float)$rows[$k];
        };

        $platformScatter = $num('split.natural_platform_rate',  self::DEFAULT_RATES[self::TYPE_SCATTER]['platform']);
        $platformSelf    = $num('split.self_platform_rate',     self::DEFAULT_RATES[self::TYPE_SELF]['platform']);

        // ---- 联盟跨店单：S2 公式口径（绑定比例为主，平台 = 90 − 绑定，成交恒 10） ----
        $alBindRaw = $num('split.alliance_bind_rate', self::DEFAULT_RATES[self::TYPE_ALLIANCE]['bind']);
        $alBind = round(max(self::ALLIANCE_BIND_MIN, min(self::ALLIANCE_BIND_MAX, $alBindRaw)), 2);
        $alPlan = self::allianceRatePlan($alBind);
        $alPlatform = $alPlan['platform'];
        $alDeal = $alPlan['deal'];
        // 配置里独立存的 platform/deal 仅用于漂移检测（不作为计算依据）
        $alStoredPlatform = $num('split.alliance_platform_rate', $alPlan['platform']);
        $alStoredDeal = $num('split.alliance_deal_rate', $alPlan['deal']);
        self::$allianceRateDrift = (abs(round($alStoredPlatform, 2) - $alPlan['platform']) > 0.0001
            || abs(round($alStoredDeal, 2) - $alPlan['deal']) > 0.0001);

        $rates = [
            // 散客：平台配置值，成交商户 = 100 - 平台
            self::TYPE_SCATTER => [
                'platform' => round($platformScatter, 2),
                'bind'     => 0.00,
                'deal'     => round(100 - $platformScatter, 2),
            ],
            // 自店：平台配置值，商户本人 = 100 - 平台
            self::TYPE_SELF => [
                'platform' => round($platformSelf, 2),
                'bind'     => round(100 - $platformSelf, 2),
                'deal'     => 0.00,
            ],
            // 跨店：绑定比例为主口径 → 平台 = 90 − 绑定；成交恒 10（S2 公式）
            self::TYPE_ALLIANCE => [
                'platform' => round($alPlatform, 2),
                'bind'     => round($alBind, 2),
                'deal'     => round($alDeal, 2),
            ],
        ];

        $expire = isset($rows[self::BIND_EXPIRE_KEY]) ? (int)$rows[self::BIND_EXPIRE_KEY] : 12;
        if ($expire <= 0) {
            $expire = 12;
        }

        self::$cfgCache = [
            'enabled'             => isset($rows[self::SWITCH_KEY]) && (string)$rows[self::SWITCH_KEY] === '1',
            'effective_at'        => isset($rows[self::EFFECTIVE_KEY]) ? trim((string)$rows[self::EFFECTIVE_KEY]) : '',
            'rates'               => $rates,
            'bind_expire_months'  => $expire,
            'source'              => $source,
            'alliance_formula'    => [
                'formula'            => self::ALLIANCE_RATE_FORMULA,
                'base_platform'      => self::ALLIANCE_BASE_PLATFORM,
                'deal_rate'          => self::ALLIANCE_DEAL_RATE,
                'bind_rate'          => round($alBind, 2),
                'platform_rate'      => round($alPlatform, 2),
                'stored_platform'    => round($alStoredPlatform, 2),
                'stored_deal'        => round($alStoredDeal, 2),
                'rate_drift'         => self::$allianceRateDrift ? 1 : 0,
            ],
        ];
        return self::$cfgCache;
    }

    /**
     * 联盟跨店单比例公式（S2 唯一实现）：绑定比例 → 三方比例
     *   平台 = 90 − 绑定；成交商户恒 10%；三项和恒 100%
     * 与 ProfitAllianceService::ratePlan() 同一口径（演练对 0–80 全量逐档断言相等）
     *
     * @return array{bind:float,platform:float,deal:float,sum:float,formula:string}
     */
    public static function allianceRatePlan(float $bindRate): array
    {
        $bind = round(max(self::ALLIANCE_BIND_MIN, min(self::ALLIANCE_BIND_MAX, $bindRate)), 2);
        $platform = round(self::ALLIANCE_BASE_PLATFORM - $bind, 2);
        $deal = self::ALLIANCE_DEAL_RATE;
        return [
            'bind' => $bind,
            'platform' => $platform,
            'deal' => $deal,
            'sum' => round($bind + $platform + $deal, 2),
            'formula' => self::ALLIANCE_RATE_FORMULA,
        ];
    }

    public static function enabled(): bool
    {
        return (bool)self::config()['enabled'];
    }

    /** 生效闸：生效时间为空=即时；非空=订单支付时刻 >= 该时刻才走 v2 */
    public static function inEffectiveWindow(string $orderPayTime): bool
    {
        $eff = (string)self::config()['effective_at'];
        if ($eff === '') {
            return true;
        }
        if ($orderPayTime === '') {
            return false;
        }
        return strtotime($orderPayTime) >= strtotime($eff);
    }

    /** 百分比 → 基点（90.00% → 9000） */
    public static function rateBp(float $rate): int
    {
        return (int)round($rate * 100);
    }

    // ==================================================================
    // 对外主入口
    // ==================================================================

    /**
     * 计算单笔订单的三单型分润（默认 dry_run：只算不写）
     *
     * @param int  $orderId 订单ID（eb_store_order.order_id）
     * @param bool $dryRun  true=只计算不落账（S1 唯一支持模式）；
     *                      false 会抛 S1_DRY_RUN_ONLY，落账留给 S2/S4
     * @return array{
     *   order_id:int, split_type:int, split_type_text:string, branch:string,
     *   gross:float, gross_cents:int,
     *   platform_amount:float, bind_mer_amount:float, deal_mer_amount:float,
     *   platform_cents:int, bind_mer_cents:int, deal_mer_cents:int,
     *   bind_mer_id:int, attrib_mer_id:int, deal_mer_id:int, alliance_id:int, buyer_uid:int,
     *   rate_snapshot:array, degraded:string[], degraded_reason:string,
     *   lines:array, cost:array, snapshot:array, dry_run:bool
     * }
     * @throws \RuntimeException 订单不存在 / dry_run=false / 分账不闭合
     */
    public static function calc(int $orderId, bool $dryRun = true): array
    {
        if ($orderId <= 0) {
            throw new \RuntimeException('S1_BAD_ORDER_ID: orderId 必须 > 0');
        }
        if (!$dryRun) {
            // S1 范围硬约束：本阶段不落账、不写快照、不动资金（老板指令）
            throw new \RuntimeException(
                'S1_DRY_RUN_ONLY: 分润 v2 S1 仅支持 dry_run=true（只算不落账）；'
                . '落账/账单/资金动作由 S2/S4 接入后另行开放'
            );
        }

        $cfg   = self::config();
        $now   = date('Y-m-d H:i:s');
        $order = self::loadOrder($orderId);
        if (empty($order)) {
            throw new \RuntimeException('S1_ORDER_NOT_FOUND: 订单不存在 order_id=' . $orderId);
        }

        $dealMerId = (int)($order['mer_id'] ?? 0);
        $buyerUid  = (int)($order['uid'] ?? 0);
        $payTime   = (string)($order['pay_time'] ?? '');

        // ---- ① 判定树：散客 / 自店 / 联盟跨店（含降级） ----
        $judge     = self::judge($buyerUid, $dealMerId, $now);
        $splitType = (int)$judge['split_type'];

        // ---- ② 毛利 G = 实付(pay_price - pay_postage) - 供货价 - 运费 - 打包 ----
        $settleCents   = (int)round(((float)($order['pay_price'] ?? 0) - (float)($order['pay_postage'] ?? 0)) * 100);
        $supplyCents   = (int)round(((float)($order['cost'] ?? 0)) * 100);
        $supplyMissing = ($supplyCents <= 0 && $settleCents > 0);
        $caliber       = self::costCaliber($orderId);
        $deliveryCents = $caliber['delivery'] === null ? 0 : (int)round($caliber['delivery'] * 100);
        $packingCents  = $caliber['packing'] === null ? 0 : (int)round($caliber['packing'] * 100);
        $grossCents    = $settleCents - $supplyCents - $deliveryCents - $packingCents;

        // ---- ③ 降级码（分支标记 + 成本/毛利硬降级，全部显式） ----
        $degraded = (array)$judge['degraded'];
        if ($supplyMissing) {
            $degraded[] = self::DEG_COST_MISSING;
        }
        foreach ((array)$caliber['degraded'] as $code) {
            $degraded[] = $code;
        }
        if ($grossCents <= 0) {
            $degraded[] = self::DEG_NON_POSITIVE_GROSS;
        }
        $degraded = array_values(array_unique(array_filter($degraded)));

        // ---- ④ 分账：整数分 + floor + 尾差归商户（严格闭合） ----
        $rates = $cfg['rates'][$splitType] ?? self::DEFAULT_RATES[$splitType];
        $parts = self::splitCents($grossCents, $splitType, $rates);
        if ($parts['platform_cents'] + $parts['bind_cents'] + $parts['deal_cents'] !== $grossCents) {
            throw new \RuntimeException('S1_CLOSURE_BROKEN: 分账不闭合 gross_cents=' . $grossCents);
        }

        $hardCodes = array_values(array_filter($degraded, [self::class, 'isHardCode']));

        // ---- ⑤ 组装返回（dry_run：不写任何表） ----
        $result = [
            'order_id'        => $orderId,
            'buyer_uid'       => $buyerUid,
            'deal_mer_id'     => $dealMerId,
            'split_type'      => $splitType,
            'split_type_text' => self::TYPE_TEXT[$splitType] ?? '未知单型',
            'branch'          => $judge['branch'],
            'bind_state'      => $judge['bind_state'],
            'bind_mer_id'     => (int)$judge['bind_mer_id'],
            'attrib_mer_id'   => (int)$judge['attrib_mer_id'],
            'alliance_id'     => (int)$judge['alliance_id'],
            'judge_reason'    => $judge['reason'],

            'settle_amount'   => self::yuan($settleCents),
            'gross_cents'     => $grossCents,
            'gross'           => self::yuan($grossCents),

            'platform_cents'   => $parts['platform_cents'],
            'bind_mer_cents'   => $parts['bind_cents'],
            'deal_mer_cents'   => $parts['deal_cents'],
            'platform_amount'  => self::yuan($parts['platform_cents']),
            'bind_mer_amount'  => self::yuan($parts['bind_cents']),
            'deal_mer_amount'  => self::yuan($parts['deal_cents']),
            'tail_cents'       => $parts['tail_cents'],
            'tail_owner'       => $parts['tail_owner'],

            'rate_snapshot'   => [
                'rule_version'  => self::RULE_VERSION,
                'calc_version'  => self::VERSION,
                'engine'        => self::ENGINE,
                'source'        => $cfg['source'],
                'split_type'    => $splitType,
                'platform_rate' => $rates['platform'],
                'bind_rate'     => $rates['bind'],
                'deal_rate'     => $rates['deal'],
                'tail_owner'    => self::TAIL_OWNER[$splitType],
                'computed_at'   => $now,
                // S2：联盟跨店单的公式口径留痕（散客/自店为 null，不参与）
                'alliance_formula' => $splitType === self::TYPE_ALLIANCE
                    ? (string)self::ALLIANCE_RATE_FORMULA
                    : null,
                'alliance_rate_drift' => $splitType === self::TYPE_ALLIANCE
                    ? (int)($cfg['alliance_formula']['rate_drift'] ?? 0)
                    : 0,
                'alliance_stored_platform_rate' => $splitType === self::TYPE_ALLIANCE
                    ? (float)($cfg['alliance_formula']['stored_platform'] ?? 0.0)
                    : 0.0,
            ],

            'cost' => [
                'supply_amount'    => self::yuan($supplyCents),
                'delivery_amount'  => $caliber['delivery'],
                'packing_amount'   => $caliber['packing'],
                'supply_missing'   => $supplyMissing,
                'complete'         => !$supplyMissing && empty($caliber['degraded']),
            ],

            'degraded'        => $degraded,
            'degraded_reason' => implode(',', $degraded),
            'hard_degraded'   => $hardCodes,
            'needs_recheck'   => empty($hardCodes) ? 0 : 1,

            'lines'    => [],
            'snapshot' => [
                'status'     => 'dry_run',
                'write'      => 'none',
                'version'    => self::VERSION,
                'hash'       => '',
            ],
            'dry_run'  => true,
        ];

        $result['lines'] = self::buildLines($result);
        $result['snapshot']['hash'] = self::snapshotHash($result);
        return $result;
    }

    // ==================================================================
    // 判定树
    // ==================================================================

    /**
     * 三单型判定（严格按方案判定树，从上往下）
     *   无有效绑定           → 散客单
     *   绑定商户 == 成交商户 → 自店单
     *   X、Y 同联盟圈        → 联盟跨店单
     *   其它（跨圈/不在圈）  → 散客单 + degraded=not_same_alliance
     *
     * @return array{branch:string,split_type:int,bind_state:string,bind_mer_id:int,
     *               attrib_mer_id:int,alliance_id:int,reason:string,degraded:string[]}
     */
    public static function judge(int $buyerUid, int $dealMerId, string $now): array
    {
        $bind  = self::bindInfo($buyerUid, $now);
        $state = (string)$bind['state'];
        $row   = $bind['row'];
        $bindMerId = $row ? (int)($row['bind_mer_id'] ?? 0) : 0;

        $base = [
            'bind_state'    => $state,
            'bind_mer_id'   => $bindMerId,
            'attrib_mer_id' => 0,
            'alliance_id'   => 0,
            'reason'        => '',
            'degraded'      => [],
        ];

        // 分支 1：无绑定 / 绑定失效 / 绑定过期 → 散客单
        if ($state === 'none') {
            return array_merge($base, [
                'branch'     => self::BRANCH_NO_BIND,
                'split_type' => self::TYPE_SCATTER,
                'reason'     => '买家无店铺码绑定',
                'degraded'   => [self::DEG_NO_BIND],
            ]);
        }
        if ($state === 'invalid') {
            return array_merge($base, [
                'branch'     => self::BRANCH_BIND_INVALID,
                'split_type' => self::TYPE_SCATTER,
                'reason'     => '绑定已失效(status=0)，视同无绑定',
                'degraded'   => [self::DEG_BIND_INVALID],
            ]);
        }
        if ($state === 'expired') {
            return array_merge($base, [
                'branch'     => self::BRANCH_BIND_EXPIRED,
                'split_type' => self::TYPE_SCATTER,
                'reason'     => '绑定已过期，视同无绑定（可重扫店铺码续绑）',
                'degraded'   => [self::DEG_BIND_EXPIRED],
            ]);
        }

        // 分支 2：绑定商户 == 成交商户 → 自店单
        if ($bindMerId > 0 && $dealMerId === $bindMerId) {
            return array_merge($base, [
                'branch'        => self::BRANCH_SELF_STORE,
                'split_type'    => self::TYPE_SELF,
                'attrib_mer_id' => $bindMerId,
                'reason'        => '成交品牌=绑定品牌',
            ]);
        }

        // 分支 3：X、Y 同一联盟圈 → 联盟跨店单
        $al = self::allianceCheck($bindMerId, $dealMerId);
        if (!empty($al['same'])) {
            return array_merge($base, [
                'branch'        => self::BRANCH_ALLIANCE_CROSS,
                'split_type'    => self::TYPE_ALLIANCE,
                'attrib_mer_id' => $bindMerId,
                'alliance_id'   => (int)$al['alliance_id'],
                'reason'        => '同联盟不同品牌 alliance_id=' . (int)$al['alliance_id'],
            ]);
        }

        // 分支 4：跨店校验失败 → 降级散客单（显式降级码，不静默）
        $code = ($al['reason'] === 'alliance_inactive')
            ? self::DEG_ALLIANCE_MISSING
            : self::DEG_NOT_SAME_ALLIANCE;
        return array_merge($base, [
            'branch'      => self::BRANCH_ALLIANCE_FALLBACK,
            'split_type'  => self::TYPE_SCATTER,
            'alliance_id' => (int)$al['alliance_id'],
            'reason'      => '跨店校验失败(' . $al['reason'] . ')，按散客单处理',
            'degraded'    => [$code],
        ]);
    }

    // ==================================================================
    // 纯整数分账（分到分 + 尾差归商户 + 严格闭合）
    // ==================================================================

    /**
     * @param int   $grossCents 毛利（分，可为 0 或负）
     * @param int   $splitType  1/2/3
     * @param array $rates      百分比 ['platform'=>90.0,'bind'=>0.0,'deal'=>10.0]
     * @return array{platform_cents:int,bind_cents:int,deal_cents:int,tail_cents:int,tail_owner:string}
     */
    public static function splitCents(int $grossCents, int $splitType, array $rates): array
    {
        $owner = self::TAIL_OWNER[$splitType] ?? 'deal_merchant';

        // G <= 0：平台/绑定方不分润（0），损失/零毛利由商户侧承担，闭合仍成立
        if ($grossCents <= 0) {
            $bind = ($splitType === self::TYPE_SELF) ? $grossCents : 0;
            $deal = ($splitType === self::TYPE_SELF) ? 0 : $grossCents;
            return [
                'platform_cents' => 0,
                'bind_cents'     => $bind,
                'deal_cents'     => $deal,
                'tail_cents'     => $grossCents,
                'tail_owner'     => $owner,
            ];
        }

        $p = self::floorBp($grossCents, self::rateBp((float)($rates['platform'] ?? 0)));
        $b = self::floorBp($grossCents, self::rateBp((float)($rates['bind'] ?? 0)));
        $d = self::floorBp($grossCents, self::rateBp((float)($rates['deal'] ?? 0)));

        $tail = $grossCents - $p - $b - $d;
        if ($owner === 'bind_merchant') {
            $b += $tail;
        } else {
            $d += $tail;
        }

        return [
            'platform_cents' => $p,
            'bind_cents'     => $b,
            'deal_cents'     => $d,
            'tail_cents'     => $grossCents - $p - $b - $d, // 理论恒 0，供断言自证
            'tail_owner'     => $owner,
        ];
    }

    /** floor(分 × 基点 / 10000)，纯整数 */
    public static function floorBp(int $cents, int $bp): int
    {
        if ($cents <= 0 || $bp <= 0) {
            return 0;
        }
        return intdiv($cents * $bp, 10000);
    }

    // ==================================================================
    // 数据读取（全部只读）
    // ==================================================================

    public static function loadOrder(int $orderId): array
    {
        $row = Db::name('store_order')->where('order_id', $orderId)->find();
        return $row ?: [];
    }

    /**
     * 买家绑定状态
     * @return array{state:string,row:?array} state=active/invalid/expired/none
     */
    public static function bindInfo(int $buyerUid, string $now): array
    {
        if ($buyerUid <= 0) {
            return ['state' => 'none', 'row' => null];
        }
        $row = Db::name('meishida_profit_shop_bind')->where('buyer_uid', $buyerUid)->find();
        if (!$row) {
            return ['state' => 'none', 'row' => null];
        }
        if ((int)($row['status'] ?? 0) !== 1) {
            return ['state' => 'invalid', 'row' => $row];
        }
        $expiredAt = $row['expired_at'] ?? null;
        if ($expiredAt !== null && $expiredAt !== '' && strtotime((string)$expiredAt) <= strtotime($now)) {
            return ['state' => 'expired', 'row' => $row];
        }
        return ['state' => 'active', 'row' => $row];
    }

    /**
     * 联盟校验：绑定商户 X 与成交商户 Y 是否在同一启用联盟圈
     * @return array{same:bool,alliance_id:int,reason:string}
     */
    public static function allianceCheck(int $bindMerId, int $dealMerId): array
    {
        if ($bindMerId <= 0 || $dealMerId <= 0) {
            return ['same' => false, 'alliance_id' => 0, 'reason' => 'missing_mer'];
        }
        $rows = Db::name('meishida_profit_alliance_mer')
            ->whereIn('mer_id', [$bindMerId, $dealMerId])
            ->where('status', 1)
            ->select()->toArray();
        $byMer = [];
        foreach ($rows as $r) {
            $byMer[(int)$r['mer_id']][] = (int)$r['alliance_id'];
        }
        if (empty($byMer[$bindMerId]) || empty($byMer[$dealMerId])) {
            return ['same' => false, 'alliance_id' => 0, 'reason' => 'no_membership'];
        }
        $shared = array_values(array_intersect($byMer[$bindMerId], $byMer[$dealMerId]));
        if (empty($shared)) {
            return ['same' => false, 'alliance_id' => 0, 'reason' => 'different_alliance'];
        }
        $allianceId = (int)$shared[0];
        $alliance = Db::name('meishida_profit_alliance')->where('alliance_id', $allianceId)->find();
        if (!$alliance || (int)($alliance['status'] ?? 0) !== 1) {
            return ['same' => false, 'alliance_id' => $allianceId, 'reason' => 'alliance_inactive'];
        }
        return ['same' => true, 'alliance_id' => $allianceId, 'reason' => 'ok'];
    }

    /**
     * 订单级成本明细口径（与 T2 ProfitCostCaliberRepository 同语义）
     *   item_type IN (delivery,packing) AND bearer=merchant AND audit_status=2 → 计入成本
     *   无确认行 → null + *_cost_missing（不兜 0）
     *   有行但未确认 → 不计入 + cost_unconfirmed
     * @return array{delivery:?float,packing:?float,degraded:string[],detail:array}
     */
    public static function costCaliber(int $orderId): array
    {
        $degraded = [];
        $detail = [
            'delivery' => ['confirmed' => null, 'rows' => 0],
            'packing'  => ['confirmed' => null, 'rows' => 0],
        ];
        $rows = [];
        try {
            $rows = Db::name('meishida_order_cost_detail')
                ->where('order_id', $orderId)
                ->whereIn('item_type', ['delivery', 'packing'])
                ->where('bearer', 'merchant')
                ->select()->toArray();
        } catch (\Throwable $e) {
            $rows = [];
        }
        $sum = ['delivery' => 0.0, 'packing' => 0.0];
        $has = ['delivery' => false, 'packing' => false];
        $hasPending = false;
        foreach ($rows as $r) {
            $type = (string)($r['item_type'] ?? '');
            if (!isset($detail[$type])) {
                continue;
            }
            $detail[$type]['rows']++;
            if ((int)($r['audit_status'] ?? 0) === 2) {
                $sum[$type] += (float)($r['amount'] ?? 0);
                $has[$type] = true;
            } else {
                $hasPending = true;
            }
        }
        foreach (['delivery', 'packing'] as $type) {
            if ($has[$type]) {
                $detail[$type]['confirmed'] = round($sum[$type], 2);
            } else {
                $degraded[] = $type === 'delivery' ? self::DEG_DELIVERY_MISSING : self::DEG_PACKING_MISSING;
            }
        }
        if ($hasPending) {
            $degraded[] = self::DEG_COST_UNCONFIRMED;
        }
        return [
            'delivery' => $detail['delivery']['confirmed'],
            'packing'  => $detail['packing']['confirmed'],
            'degraded' => array_values(array_unique($degraded)),
            'detail'   => $detail,
        ];
    }

    // ==================================================================
    // 基础设施
    // ==================================================================

    public static function buildLines(array $result): array
    {
        $lines = [[
            'role_key'     => 'platform',
            'role_name'    => '平台',
            'subject_type' => 'platform',
            'subject_id'   => '0',
            'rate'         => $result['rate_snapshot']['platform_rate'],
            'amount'       => $result['platform_amount'],
            'cents'        => $result['platform_cents'],
        ]];
        $splitType = (int)$result['split_type'];
        if ($splitType === self::TYPE_SELF) {
            $lines[] = [
                'role_key'     => 'bind_merchant',
                'role_name'    => '商户（本店）',
                'subject_type' => 'merchant',
                'subject_id'   => (string)$result['bind_mer_id'],
                'rate'         => $result['rate_snapshot']['bind_rate'],
                'amount'       => $result['bind_mer_amount'],
                'cents'        => $result['bind_mer_cents'],
            ];
        } elseif ($splitType === self::TYPE_ALLIANCE) {
            $lines[] = [
                'role_key'     => 'bind_merchant',
                'role_name'    => '商户（绑定方X）',
                'subject_type' => 'merchant',
                'subject_id'   => (string)$result['bind_mer_id'],
                'rate'         => $result['rate_snapshot']['bind_rate'],
                'amount'       => $result['bind_mer_amount'],
                'cents'        => $result['bind_mer_cents'],
            ];
            $lines[] = [
                'role_key'     => 'deal_merchant',
                'role_name'    => '商户（成交方Y）',
                'subject_type' => 'merchant',
                'subject_id'   => (string)$result['deal_mer_id'],
                'rate'         => $result['rate_snapshot']['deal_rate'],
                'amount'       => $result['deal_mer_amount'],
                'cents'        => $result['deal_mer_cents'],
            ];
        } else {
            $lines[] = [
                'role_key'     => 'deal_merchant',
                'role_name'    => '商户（成交）',
                'subject_type' => 'merchant',
                'subject_id'   => (string)$result['deal_mer_id'],
                'rate'         => $result['rate_snapshot']['deal_rate'],
                'amount'       => $result['deal_mer_amount'],
                'cents'        => $result['deal_mer_cents'],
            ];
        }
        return $lines;
    }

    /** 幂等自证用快照指纹：同单同输入必须同 hash */
    public static function snapshotHash(array $result): string
    {
        return md5(json_encode([
            'rule_version'    => self::RULE_VERSION,
            'calc_version'    => self::VERSION,
            'order_id'        => $result['order_id'],
            'split_type'      => $result['split_type'],
            'branch'          => $result['branch'],
            'bind_mer_id'     => $result['bind_mer_id'],
            'deal_mer_id'     => $result['deal_mer_id'],
            'alliance_id'     => $result['alliance_id'],
            'gross_cents'     => $result['gross_cents'],
            'platform_cents'  => $result['platform_cents'],
            'bind_cents'      => $result['bind_mer_cents'],
            'deal_cents'      => $result['deal_mer_cents'],
            'platform_rate'   => $result['rate_snapshot']['platform_rate'],
            'bind_rate'       => $result['rate_snapshot']['bind_rate'],
            'deal_rate'       => $result['rate_snapshot']['deal_rate'],
            'tail_owner'      => $result['tail_owner'],
            'degraded'        => $result['degraded'],
        ], JSON_UNESCAPED_UNICODE));
    }

    public static function isHardCode(string $code): bool
    {
        return in_array($code, self::HARD_CODES, true);
    }

    public static function yuan(int $cents): float
    {
        return round($cents / 100, 2);
    }
}
