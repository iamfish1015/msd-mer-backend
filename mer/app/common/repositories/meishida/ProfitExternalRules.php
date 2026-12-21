<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润「对外合作线」· 判定与分账规则（纯函数，不碰 DB）
// |
// | 文件：app/common/repositories/meishida/ProfitExternalRules.php
// | 版本：profit-external-20261221
// |
// | 老板口径（2026-12-21 22:4x）：
// |   两条线必须能分清 ——
// |     品牌联盟线：平台定规则、固定 40/50/10、联盟圈内商户、买家绑定商户（店铺码）
// |     对外合作线：商户自己谈、商户自设比例（平台允许区间）、外部职人/渠道（不在联盟内）、
// |                 商户与职人签合作（本表 = 合作关系绑定 + 分润设置）
// |
// | 判定优先级（老板原文，从上到下，命中即停）：
// |   1) 买家绑定了商户（店铺码）        → 品牌联盟线（line_type=1，沿用现有联盟/自店/散客逻辑）
// |   2) 买家没绑定 + 订单有外部职人推广 → 对外合作线（line_type=2）
// |   3) 都没有                          → 散客单（line_type=1，90/0/10）
// |
// | 对外合作线分账：平台 X% / 商户 (100-X-Y)% / 外部职人 Y%
// |   · 金额一律「分」整数运算，比例用「基点」（10000=100%）；
// |   · 平台/职人先 floor，尾差全归商户（恒等式 platform+merchant+staff === gross）；
// |   · 比例超出平台区间 → 直接拒绝（不静默夹取）。
// |
// | 本文件是**纯规则**：无 Db、无 app()、无全局状态；因此可用 php CLI 直接跑单测。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

class ProfitExternalRules
{
    /** 分润线：1=品牌联盟线（平台/联盟规则；含散客、自店、联盟跨店） */
    const LINE_BRAND = 1;
    /** 分润线：2=对外合作线（商户自设比例，外部职人/渠道） */
    const LINE_EXTERNAL = 2;

    const LINE_TEXT = [
        self::LINE_BRAND    => '品牌联盟线',
        self::LINE_EXTERNAL => '对外合作线',
    ];

    /** 场景（比 line_type 细一层，只用于展示/对账，不落库）：alliance 联盟绑定 / external 对外合作 / natural 散客 */
    const SCENE_ALLIANCE = 'alliance';
    const SCENE_EXTERNAL = 'external';
    const SCENE_NATURAL  = 'natural';

    const SCENE_TEXT = [
        self::SCENE_ALLIANCE => '品牌联盟 · 买家已绑定商户',
        self::SCENE_EXTERNAL => '对外合作 · 外部职人推广',
        self::SCENE_NATURAL  => '散客单 · 无绑定无推广',
    ];

    /** 命中分支（对账/排障用，不落库） */
    const BRANCH_ALLIANCE_BIND   = 'alliance_bind';    // 买家店铺码绑定生效 → 品牌联盟线
    const BRANCH_EXTERNAL_BIND   = 'external_bind';    // 无绑定 + 外部职人合作生效 → 对外合作线
    const BRANCH_SCATTER         = 'scatter';          // 都没有 → 散客单
    const BRANCH_EXT_DISABLED    = 'external_disabled';// 有推广但功能开关关 → 散客
    const BRANCH_EXT_NO_BIND     = 'external_no_bind'; // 有推广但没签合作 → 散客
    const BRANCH_EXT_AUDIT       = 'external_audit';   // 合作没审核通过 → 散客
    const BRANCH_EXT_INACTIVE    = 'external_inactive';// 合作已停用 → 散客
    const BRANCH_EXT_EXPIRED     = 'external_expired'; // 合作已过期 → 散客
    const BRANCH_EXT_BAD_RATE    = 'external_bad_rate';// 比例超区间 → 散客 + 硬降级

    /** 降级码（不静默） */
    const DEG_EXT_DISABLED   = 'ext_disabled';
    const DEG_EXT_NO_BIND    = 'ext_no_bind';
    const DEG_EXT_AUDIT      = 'ext_audit_pending';
    const DEG_EXT_INACTIVE   = 'ext_inactive';
    const DEG_EXT_EXPIRED    = 'ext_expired';
    const DEG_EXT_BAD_RATE   = 'ext_rate_out_of_range';
    const DEG_TABLE_MISSING  = 'ext_table_missing';

    /** 硬降级：出现即须人工核对（不是正常业务态） */
    const HARD_CODES = [self::DEG_EXT_BAD_RATE];

    /** 平台允许区间默认值（eb_system_config_value 缺失时兜底；老板口径 职人5–30 / 平台抽10–20） */
    const DEFAULT_RANGE = [
        'staff_min' => 5.0,
        'staff_max' => 30.0,
        'plat_min'  => 10.0,
        'plat_max'  => 20.0,
    ];

    /** 商户留存红线：对外合作线商户至少留 20%（与既有「商户毛利 ≥20」口径一致） */
    const MERCHANT_MIN_RATE = 20.0;

    /** 散客单默认比例（老板原文 90/0/10） */
    const NATURAL_RATES = ['platform' => 90.0, 'merchant' => 10.0, 'staff' => 0.0];

    /** 品牌联盟线默认比例（老板原文 40/50/10：平台40 / 联盟绑定方50 / 成交商户10） */
    const ALLIANCE_RATES = ['platform' => 40.0, 'bind' => 50.0, 'deal' => 10.0];

    // ==================================================================
    // 一、区间校验
    // ==================================================================

    /**
     * 归一化平台区间配置（容错：非法值回落默认；min>max 时交换；硬上限 0–100）
     * @param array $raw ['staff_min'=>,'staff_max'=>,'plat_min'=>,'plat_max'=>]
     * @return array{staff_min:float,staff_max:float,plat_min:float,plat_max:float}
     */
    public static function normalizeRange(array $raw): array
    {
        $pick = static function ($v, $def) {
            if ($v === null || $v === '' || !is_numeric($v)) return $def;
            $f = (float)$v;
            if ($f < 0) $f = 0.0;
            if ($f > 100) $f = 100.0;
            return round($f, 2);
        };
        $r = [
            'staff_min' => $pick($raw['staff_min'] ?? null, self::DEFAULT_RANGE['staff_min']),
            'staff_max' => $pick($raw['staff_max'] ?? null, self::DEFAULT_RANGE['staff_max']),
            'plat_min'  => $pick($raw['plat_min'] ?? null, self::DEFAULT_RANGE['plat_min']),
            'plat_max'  => $pick($raw['plat_max'] ?? null, self::DEFAULT_RANGE['plat_max']),
        ];
        if ($r['staff_min'] > $r['staff_max']) [$r['staff_min'], $r['staff_max']] = [$r['staff_max'], $r['staff_min']];
        if ($r['plat_min'] > $r['plat_max']) [$r['plat_min'], $r['plat_max']] = [$r['plat_max'], $r['plat_min']];
        return $r;
    }

    /**
     * 校验一组比例（商户自设，平台区间内）
     * @return array{ok:bool,errors:string[],warnings:string[],merchant_rate:float}
     */
    public static function validateRates($bindRate, $platformRate, array $range): array
    {
        $errors = [];
        $warnings = [];
        $bind = is_numeric($bindRate) ? round((float)$bindRate, 2) : null;
        $plat = is_numeric($platformRate) ? round((float)$platformRate, 2) : null;
        $r = self::normalizeRange($range);

        if ($bind === null) {
            $errors[] = '职人分润比例必须是数字';
        } elseif ($bind < $r['staff_min'] || $bind > $r['staff_max']) {
            $errors[] = sprintf('职人分润比例须在 %s%%–%s%% 之间（当前 %s%%）',
                self::fmt($r['staff_min']), self::fmt($r['staff_max']), self::fmt($bind));
        }
        if ($plat === null) {
            $errors[] = '平台抽成比例必须是数字';
        } elseif ($plat < $r['plat_min'] || $plat > $r['plat_max']) {
            $errors[] = sprintf('平台抽成比例须在 %s%%–%s%% 之间（当前 %s%%）',
                self::fmt($r['plat_min']), self::fmt($r['plat_max']), self::fmt($plat));
        }

        $merchant = 0.0;
        if (empty($errors) && $bind !== null && $plat !== null) {
            $merchant = round(100 - $bind - $plat, 2);
            if ($merchant < self::MERCHANT_MIN_RATE) {
                $errors[] = sprintf('职人 %s%% + 平台 %s%% = %s%%，商户只剩 %s%%（不得低于 %s%%）',
                    self::fmt($bind), self::fmt($plat), self::fmt($bind + $plat),
                    self::fmt($merchant), self::fmt(self::MERCHANT_MIN_RATE));
            }
            if ($bind + $plat >= 100) {
                $errors[] = '职人 + 平台比例不得 ≥100%';
            }
            if ($merchant > 0 && $merchant >= self::MERCHANT_MIN_RATE) {
                $warnings[] = sprintf('商户留存 %s%%（=100−平台−职人），提交后对之后的新订单生效，历史订单按原快照不追溯',
                    self::fmt($merchant));
            }
        }

        return [
            'ok'             => empty($errors),
            'errors'         => array_values($errors),
            'warnings'       => array_values($warnings),
            'merchant_rate'  => round($merchant, 2),
            'range'          => $r,
        ];
    }

    // ==================================================================
    // 二、分润线判定（老板三步优先级）
    // ==================================================================

    /**
     * 判定一单走哪条线、什么场景、什么比例（纯函数）
     *
     * @param array $ctx {
     *   order_mer_id:int        成交商户 mer_id
     *   buyer_uid:int           买家 uid
     *   bind_state:string       买家店铺码绑定状态 active/invalid/expired/none（由调用方查表给出）
     *   bind_mer_id:int         买家绑定的商户 mer_id（0=无）
     *   promoter_uid:int        订单上的外部职人/渠道推广 uid（0=无）
     *   bind:?array             命中的对外合作绑定行（id/mer_id/staff_uid/bind_rate/platform_rate/status/audit_status/start_at/end_at）
     *   enabled:bool            对外合作线功能开关
     *   now:string              'Y-m-d H:i:s'
     *   range:array             平台区间
     * }
     * @return array{
     *   line_type:int,line_text:string,line_scene:string,scene_text:string,branch:string,reason:string,
     *   rates:array,external_bind_id:int,degraded:string[],hard_degraded:string[]
     * }
     */
    public static function decide(array $ctx): array
    {
        $dealMerId   = (int)($ctx['order_mer_id'] ?? 0);
        $bindState   = (string)($ctx['bind_state'] ?? 'none');
        $bindMerId   = (int)($ctx['bind_mer_id'] ?? 0);
        $promoterUid = (int)($ctx['promoter_uid'] ?? 0);
        $extBind     = isset($ctx['bind']) && is_array($ctx['bind']) ? $ctx['bind'] : null;
        $enabled     = !empty($ctx['enabled']);
        $now         = (string)($ctx['now'] ?? date('Y-m-d H:i:s'));
        $range       = self::normalizeRange((array)($ctx['range'] ?? []));

        // ---------- 优先级 1：买家绑定了商户（店铺码）→ 品牌联盟线（现有逻辑，本函数只标线，不改其分账） ----------
        if ($bindState === 'active' && $bindMerId > 0) {
            return self::result(self::LINE_BRAND, self::SCENE_ALLIANCE, self::BRANCH_ALLIANCE_BIND,
                sprintf('买家已绑定商户 #%d（店铺码），走品牌联盟线（现有联盟/自店规则）', $bindMerId),
                ['platform' => null, 'merchant' => null, 'staff' => null],
                0, []);
        }

        // ---------- 优先级 2：没绑定 + 订单有外部职人推广 → 对外合作线 ----------
        if ($promoterUid > 0) {
            // 2a 开关关
            if (!$enabled) {
                return self::scatter(self::BRANCH_EXT_DISABLED, [self::DEG_EXT_DISABLED],
                    sprintf('外部职人 uid=%d 推广，但「对外合作线」开关关闭，按散客单结算', $promoterUid));
            }
            // 2b 没签合作
            if ($extBind === null) {
                return self::scatter(self::BRANCH_EXT_NO_BIND, [self::DEG_EXT_NO_BIND],
                    sprintf('外部职人 uid=%d 在本店没有生效的合作绑定，按散客单结算', $promoterUid));
            }
            // 2c 合作主体对不上（防串店：绑定的商户必须是成交商户）
            if ((int)($extBind['mer_id'] ?? 0) !== $dealMerId) {
                return self::scatter(self::BRANCH_EXT_NO_BIND, [self::DEG_EXT_NO_BIND],
                    sprintf('合作绑定属于商户 #%d，与成交商户 #%d 不一致，按散客单结算',
                        (int)($extBind['mer_id'] ?? 0), $dealMerId));
            }
            // 2d 平台审核未过
            if ((int)($extBind['audit_status'] ?? 0) !== 1) {
                return self::scatter(self::BRANCH_EXT_AUDIT, [self::DEG_EXT_AUDIT],
                    '对外合作尚未通过平台审核，按散客单结算（审核通过后新单自动走对外合作线）');
            }
            // 2e 已停用
            if ((int)($extBind['status'] ?? 0) !== 1) {
                return self::scatter(self::BRANCH_EXT_INACTIVE, [self::DEG_EXT_INACTIVE],
                    '对外合作已停用，按散客单结算');
            }
            // 2f 有效期
            $startAt = trim((string)($extBind['start_at'] ?? ''));
            $endAt   = trim((string)($extBind['end_at'] ?? ''));
            if ($startAt !== '' && strtotime($startAt) > strtotime($now)) {
                return self::scatter(self::BRANCH_EXT_EXPIRED, [self::DEG_EXT_EXPIRED],
                    '对外合作还没到生效开始时间（start_at=' . $startAt . '），按散客单结算');
            }
            if ($endAt !== '' && strtotime($endAt) <= strtotime($now)) {
                return self::scatter(self::BRANCH_EXT_EXPIRED, [self::DEG_EXT_EXPIRED],
                    '对外合作已过有效期（end_at=' . $endAt . '），按散客单结算');
            }
            // 2g 比例复检（落库时已校验；改了区间/脏数据也要拦住）
            $chk = self::validateRates($extBind['bind_rate'] ?? null, $extBind['platform_rate'] ?? null, $range);
            if (!$chk['ok']) {
                return self::scatter(self::BRANCH_EXT_BAD_RATE, [self::DEG_EXT_BAD_RATE],
                    '对外合作比例超出平台区间：' . implode('；', $chk['errors']));
            }

            // 2h 命中对外合作线
            $staffRate    = round((float)$extBind['bind_rate'], 2);
            $platformRate = round((float)$extBind['platform_rate'], 2);
            $merchantRate = round(100 - $platformRate - $staffRate, 2);
            return self::result(self::LINE_EXTERNAL, self::SCENE_EXTERNAL, self::BRANCH_EXTERNAL_BIND,
                sprintf('无店铺码绑定 + 外部职人 uid=%d 推广 + 本店合作生效（绑定 #%d），走对外合作线',
                    $promoterUid, (int)($extBind['id'] ?? 0)),
                [
                    'platform' => $platformRate,
                    'merchant' => $merchantRate,
                    'staff'    => $staffRate,
                ],
                (int)($extBind['id'] ?? 0), []);
        }

        // ---------- 优先级 3：都没有 → 散客单 ----------
        return self::scatter(self::BRANCH_SCATTER, [],
            '买家无店铺码绑定、订单无外部职人推广，按散客单结算（' .
            self::fmt(self::NATURAL_RATES['platform']) . '/' . self::fmt(self::NATURAL_RATES['staff']) . '/' .
            self::fmt(self::NATURAL_RATES['merchant']) . '）');
    }

    /** 散客结果（=品牌联盟线 + natural 场景 + 90/0/10） */
    public static function scatter(string $branch, array $degraded, string $reason): array
    {
        return self::result(self::LINE_BRAND, self::SCENE_NATURAL, $branch, $reason, self::NATURAL_RATES, 0, $degraded);
    }

    private static function result(int $lineType, string $scene, string $branch, string $reason, array $rates, int $extBindId, array $degraded): array
    {
        $degraded = array_values(array_unique(array_filter(array_map('strval', $degraded))));
        $hard = array_values(array_intersect($degraded, self::HARD_CODES));
        return [
            'line_type'        => $lineType,
            'line_text'        => self::LINE_TEXT[$lineType] ?? '未知',
            'line_scene'       => $scene,
            'scene_text'       => self::SCENE_TEXT[$scene] ?? '',
            'branch'           => $branch,
            'reason'           => $reason,
            'rates'            => $rates,
            'external_bind_id' => $extBindId,
            'degraded'         => $degraded,
            'hard_degraded'    => $hard,
            'needs_recheck'    => empty($hard) ? 0 : 1,
        ];
    }

    // ==================================================================
    // 三、分账（分整数 + floor + 尾差归商户 + 严格闭合）
    // ==================================================================

    /**
     * 对外合作线分账：平台 X% / 商户 (100-X-Y)% / 外部职人 Y%
     *
     * @param int   $grossCents 可分利润（分，可 ≤0）
     * @param float $platformRate 平台 X%
     * @param float $merchantRate 商户 %
     * @param float $staffRate    外部职人 Y%
     * @return array{platform_cents:int,merchant_cents:int,staff_cents:int,total_cents:int,closed:bool,rates:array}
     */
    public static function splitCents(int $grossCents, float $platformRate, float $merchantRate, float $staffRate): array
    {
        $rates = [
            'platform' => round($platformRate, 2),
            'merchant' => round($merchantRate, 2),
            'staff'    => round($staffRate, 2),
        ];

        // 毛利 ≤0：平台/职人不分润（0），亏损全部由商户侧承接（闭合仍成立）
        if ($grossCents <= 0) {
            return [
                'platform_cents' => 0,
                'merchant_cents' => $grossCents,
                'staff_cents'    => 0,
                'total_cents'    => $grossCents,
                'closed'         => true,
                'rates'          => $rates,
                'tail_cents'     => $grossCents,
                'tail_owner'     => 'merchant',
            ];
        }

        $p = self::floorBp($grossCents, self::rateBp($rates['platform']));
        $s = self::floorBp($grossCents, self::rateBp($rates['staff']));
        $m = $grossCents - $p - $s; // 尾差全归商户

        return [
            'platform_cents' => $p,
            'merchant_cents' => $m,
            'staff_cents'    => $s,
            'total_cents'    => $p + $m + $s,
            'closed'         => ($p + $m + $s) === $grossCents,
            'rates'          => $rates,
            'tail_cents'     => $grossCents - self::floorBp($grossCents, self::rateBp($rates['platform']))
                                 - self::floorBp($grossCents, self::rateBp($rates['staff']))
                                 - self::floorBp($grossCents, self::rateBp($rates['merchant'])),
            'tail_owner'     => 'merchant',
            'merchant_rate_floor_note' => $rates['merchant'],
        ];
    }

    /** 百分比 → 基点（20.00% → 2000） */
    public static function rateBp(float $rate): int
    {
        return (int)round($rate * 100);
    }

    /** floor(分 × 基点 / 10000)，纯整数，不经浮点 */
    public static function floorBp(int $cents, int $bp): int
    {
        if ($cents <= 0 || $bp <= 0) return 0;
        return intdiv($cents * $bp, 10000);
    }

    // ==================================================================
    // 四、展示助手
    // ==================================================================

    /** 100 → "100"，10.5 → "10.5"，10 → "10"（不写 10.00，厂内文案习惯） */
    public static function fmt($n): string
    {
        if (!is_numeric($n)) return '0';
        $s = rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
        return $s === '' ? '0' : $s;
    }

    /** 对外合作线一句话口径（页面/后台多处复用，避免各处自己拼） */
    public static function lineSummary(array $rates): string
    {
        return sprintf('平台 %s%% / 商户 %s%% / 外部职人 %s%%',
            self::fmt($rates['platform'] ?? 0),
            self::fmt($rates['merchant'] ?? 0),
            self::fmt($rates['staff'] ?? 0));
    }

    /** 两条线的对照文案（前端/后台展示用，一份真源） */
    public static function twoLineTable(): array
    {
        return [
            [
                'line_type'  => self::LINE_BRAND,
                'title'      => '品牌联盟线',
                'icon'       => '🤝',
                'color'      => 'blue',
                'who_rules'  => '平台定规则',
                'rates'      => '固定 40 / 50 / 10（平台 / 联盟绑定商户 / 成交商户）',
                'partner'    => '联盟圈内的商户',
                'how_bind'   => '买家扫店铺码绑定商户',
            ],
            [
                'line_type'  => self::LINE_EXTERNAL,
                'title'      => '对外合作线',
                'icon'       => '🔗',
                'color'      => 'orange',
                'who_rules'  => '商户自己谈',
                'rates'      => '商户自设（平台允许区间内）：平台 X% / 商户 Y% / 外部职人 Z%',
                'partner'    => '品牌联盟以外的外部职人 / 渠道',
                'how_bind'   => '商户与职人签合作（建绑定 + 设比例）',
            ],
        ];
    }
}
