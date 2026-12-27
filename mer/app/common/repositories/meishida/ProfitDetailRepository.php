<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润明细（三端共用读模型）
// +----------------------------------------------------------------------
// | 数据源：eb_meishida_order_profit（**只读快照，绝不按当前规则重算**）
// | 三条线：
// |   线1 品牌联盟线 line_type=1：散客单 90/0/10 · 自店单 10/90/0 · 联盟跨店 40/50/10（比例按快照）
// |   线2 对外合作线 line_type=2：商户自选外部职人比例（比例按快照）
// | 口径纪律：
// |   1) 金额一律取快照（profit_amount / platform_fee / merchant_gross / distributor_fee
// |      以及 lines_json / distribute_json 里的主体行），**不做二次分配**；
// |   2) 章/分换算走整数分，避免浮点尾差；
// |   3) 快照缺失的列（老快照没有 split_type / bind_mer_id / line_type）→ 明确降级：
// |      split_type=0「历史快照（旧规则）」、line_type 缺列默认 1，并在 degraded 里声明，
// |      **不猜单型、不编比例**；
// |   4) 三端可见范围：
// |      平台=全量；商户=仅当本店是绑定方/成交方（否则 403，不泄漏他人金额）；
// |      小程序=职人看自己佣金全量、商户主账号看自己商户全量、**买家 403 不展示**
// |      （2026-12-22 拍板：买家是下单购买者，分润是平台/商户/职人结算信息，不下发）；
// |   5) 对账自证：platform+bind+deal（+legacy 职人行）之和 vs profit_amount，
// |      差异 > 0.005 元 → recon.ok=false + degraded[]，页面标红（不静默）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitDetailRepository
{
    public const T_PROFIT = 'meishida_order_profit';
    public const T_ORDER = 'store_order';
    public const T_MERCHANT = 'merchant';
    public const T_USER = 'user';
    public const T_MERCHANT_ADMIN = 'merchant_admin';

    /** 线别 */
    public const LINE_ALLIANCE = 1;
    public const LINE_EXTERNAL = 2;
    public const LINE_TYPE_TEXT = [
        self::LINE_ALLIANCE => '品牌联盟线',
        self::LINE_EXTERNAL => '对外合作线',
    ];

    /** 单型（split_type）：1 散客 / 2 自店 / 3 联盟跨店；0 = 历史快照（列缺失） */
    public const SPLIT_SCATTER = 1;
    public const SPLIT_SELF = 2;
    public const SPLIT_ALLIANCE = 3;
    public const SPLIT_TEXT = [
        0 => '历史快照（旧规则）',
        1 => '散客单',
        2 => '自店单',
        3 => '联盟跨店单',
    ];

    /** 降级原因（引擎写 degraded_reason，可能是逗号拼接） */
    public const DEGRADED_TEXT = [
        'bind_expired' => '店铺码绑定已过期，本单按散客单计算',
        'bind_invalid' => '店铺码绑定无效，本单按散客单计算',
        'no_bind' => '买家未绑定店铺码，本单按散客单计算',
        'not_same_alliance' => '绑定商户与成交商户不在同一联盟，本单按散客单计算',
        'alliance_disabled' => '联盟已停用/解散，本单按散客单计算',
        'gross_non_positive' => '订单可分利润 ≤ 0，本单不产生分润',
        'cost_missing' => '成本未确认，分润为预估',
        'tail_to_platform' => '尾差计入平台',
        // 两线快照（profit_line=alliance|natural）降级码
        'bind_inactive' => '店铺绑定已失效，本单按自然单计算',
        'auto_unmatched' => '自动归因未匹配到有效角色绑定，该段归平台',
        'assign_target_missing' => '分润设置缺少对象，该段归平台',
    ];

    /** 视图角色 */
    public const ROLE_PLATFORM = 'platform';
    public const ROLE_MERCHANT = 'merchant';
    public const ROLE_DISTRIBUTOR = 'distributor';
    public const ROLE_BUYER = 'buyer';

    /** @var array<string,bool> 列存在性缓存 */
    private static $colCache = [];

    // ==================================================================
    // 对外主入口
    // ==================================================================

    /**
     * 分润明细
     * @param int   $orderId 订单 ID（数字）
     * @param array $scope   ['kind' => platform|merchant|user, 'mer_id' => int, 'uid' => int, 'can_view_test' => bool]
     * @return array ok=true 时 data 见 buildData；失败为 ['ok'=>false,'http'=>..,'code'=>..,'msg'=>..,'data'=>[]]
     */
    public function detail(int $orderId, array $scope): array
    {
        if ($orderId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '请提供 order_id', ['field' => 'order_id']);
        }
        $kind = (string)($scope['kind'] ?? self::ROLE_PLATFORM);

        try {
            $p = Db::name(self::T_PROFIT)->where('order_id', $orderId)->find();
        } catch (\Throwable $e) {
            return $this->fail(503, 'DEPENDENCY_UNAVAILABLE', '分润快照表暂不可用，请稍后重试');
        }
        // 同构 404：不存在 / 越权 / 测试单且无权 → 一个口径，不泄漏存在性
        if (!$p) {
            return $this->fail(404, 'PROFIT_NOT_FOUND', '该订单没有分润明细');
        }

        $isTest = (int)($p['is_test'] ?? 0) === 1;
        if ($isTest && empty($scope['can_view_test'])) {
            return $this->fail(404, 'PROFIT_NOT_FOUND', '该订单没有分润明细');
        }

        // 商户范围：只允许「本店是绑定方/成交方」的单
        $merId = (int)($scope['mer_id'] ?? 0);
        if ($kind === self::ROLE_MERCHANT && $merId <= 0) {
            return $this->fail(403, 'UNAUTHORIZED', '缺少品牌身份');
        }

        $order = $this->orderInfo($orderId);
        $data = $this->buildData($p, $order);
        $data['is_test'] = $isTest;

        // ---- 可见性/掩码 ----
        $viewer = $this->resolveViewer($data, $p, $scope);
        if (isset($viewer['error'])) {
            return $this->fail((int)$viewer['error']['http'], (string)$viewer['error']['code'], (string)$viewer['error']['msg'], (array)($viewer['error']['data'] ?? []));
        }
        $data['viewer'] = $viewer['viewer'];
        if (empty($viewer['show_full'])) {
            $data = $this->maskSensitive($data);
        }

        $degraded = $data['degraded'];
        $detail = $data['degraded_detail'];
        unset($data['degraded'], $data['degraded_detail']);

        return ['ok' => true, 'data' => $data, 'degraded' => array_values(array_unique($degraded)), 'degraded_detail' => $detail];
    }

    /**
     * 商户侧是否存在可看的分润明细（订单列表角标用；无则返回 null）
     * @return array{exists:bool,line_type:int,amount:float|null}
     */
    public function merchantBadge(int $orderId, int $merId): array
    {
        if ($orderId <= 0 || $merId <= 0) {
            return ['exists' => false, 'line_type' => 0, 'amount' => null];
        }
        try {
            $p = Db::name(self::T_PROFIT)->where('order_id', $orderId)->find();
        } catch (\Throwable $e) {
            return ['exists' => false, 'line_type' => 0, 'amount' => null];
        }
        if (!$p || (int)($p['is_test'] ?? 0) === 1) {
            return ['exists' => false, 'line_type' => 0, 'amount' => null];
        }
        if (!$this->merchantRelated($p, $merId)) {
            return ['exists' => false, 'line_type' => 0, 'amount' => null];
        }
        $lineType = $this->lineTypeOf($p);
        $profitLine = (string)($p['profit_line'] ?? '');
        if ($profitLine === 'alliance' || $profitLine === 'natural') {
            // 两线快照：本店可得 = distribute_json.items 中 mer_id=本店 的各段合计（自店 = 绑定 50% + 成交 10%）
            $dist = json_decode((string)($p['distribute_json'] ?? ''), true);
            $dist = is_array($dist) ? $dist : [];
            $amt = null;
            $sum = 0;
            $hit = false;
            foreach ((array)($dist['items'] ?? []) as $it) {
                if (is_array($it) && (int)($it['mer_id'] ?? 0) === $merId) {
                    $sum += isset($it['cents']) ? (int)$it['cents'] : self::toCents($it['amount'] ?? 0);
                    $hit = true;
                }
            }
            if ($hit) {
                $amt = self::centsToFloat($sum);
            } elseif ($profitLine === 'natural' && (int)$p['mer_id'] === $merId) {
                $mc = isset($dist['merchant']['cents']) ? (int)$dist['merchant']['cents'] : self::toCents($p['merchant_gross'] ?? 0);
                $amt = self::centsToFloat($mc);
            } elseif ($profitLine === 'alliance') {
                $amt = 0.0;
            }
            return ['exists' => true, 'line_type' => $lineType, 'amount' => $amt, 'profit_line' => $profitLine];
        }
        $amt = null;
        if ($this->merchantRelated($p, $merId)) {
            // 本店可得：成交方 <-> 绑定方
            $d = $this->buildData($p, $this->orderInfo($orderId));
            if ((int)($d['deal']['mer_id'] ?? 0) === $merId && $d['deal']['amount'] !== null) {
                $amt = (float)$d['deal']['amount'];
            } elseif ((int)($d['bind']['mer_id'] ?? 0) === $merId && $d['bind']['amount'] !== null) {
                $amt = (float)$d['bind']['amount'];
            } else {
                $amt = $d['merchant']['amount'] !== null ? (float)$d['merchant']['amount'] : null;
            }
        }
        return ['exists' => true, 'line_type' => $lineType, 'amount' => $amt];
    }

    // ==================================================================
    // 组装
    // ==================================================================

    private function buildData(array $p, ?array $order): array
    {
        // 两线快照（profit_line=alliance|natural）：标题/线别按「联盟内单 / 自然单」展示，明细行读 distribute_json.items；
        // 旧快照（profit_line=''）保持下方原展示逻辑不变（line_type 1/2 仅用于旧快照）。
        $profitLine = (string)($p['profit_line'] ?? '');
        if ($profitLine === 'alliance' || $profitLine === 'natural') {
            return $this->buildLinesData($p, $order, $profitLine);
        }

        $degraded = [];
        $detail = [];

        $orderId = (int)$p['order_id'];
        $profitCents = self::toCents($p['profit_amount'] ?? 0);
        $platformCents = self::toCents($p['platform_fee'] ?? 0);
        $distCents = self::toCents($p['distributor_fee'] ?? 0);
        $merchantGrossCents = self::toCents($p['merchant_gross'] ?? 0);

        // ---- 线别（line_type：对外合作线由 profit-external-line 新增列；缺列默认 1）----
        $lineType = $this->lineTypeOf($p);
        if (!self::hasColumn(self::T_PROFIT, 'line_type')) {
            $degraded[] = 'profit.line_type.column_missing';
            $detail['profit.line_type.column_missing'] = '分润快照表暂无 line_type 列，按「品牌联盟线」展示（对外合作线上线后自动生效）';
        }

        // ---- 单型 ----
        $splitType = $this->splitTypeOf($p, $lineType);
        if ($lineType !== self::LINE_EXTERNAL && (!self::hasColumn(self::T_PROFIT, 'split_type') || $splitType === 0)) {
            $degraded[] = 'profit.split.legacy_snapshot';
            $detail['profit.split.legacy_snapshot'] = '该单是旧规则快照（没有单型标记），展示平台/成交商户两段，不含绑定方';
        }

        // ---- 主体行（优先 lines_json，其次 distribute_json）----
        $lines = $this->subjectLines($p);

        $bindRate = $this->numOrNull($p['bind_rate'] ?? null);
        $dealRate = $this->numOrNull($p['deal_rate'] ?? null);
        $bindMerId = (int)($p['bind_mer_id'] ?? 0);
        $attribMerId = (int)($p['attrib_mer_id'] ?? 0);

        // 平台
        $platformRate = $lines['platform']['rate'] ?? $this->numOrNull($p['platform_rate'] ?? null);
        $platformAmount = $lines['platform']['amount_cents'] ?? $platformCents;

        // 绑定方（线1 自店/联盟跨店；线2 外部绑定）
        $bind = null;
        if ($splitType === self::SPLIT_SELF || $splitType === self::SPLIT_ALLIANCE) {
            $bind = $this->merchantSubject(
                $bindMerId,
                $bindRate,
                $lines['bind_merchant']['amount_cents'] ?? null,
                $profitCents,
                $degraded,
                $detail
            );
        } elseif ($lineType === self::LINE_EXTERNAL && $bindMerId > 0) {
            $bind = $this->merchantSubject(
                $bindMerId,
                $bindRate,
                $lines['bind_merchant']['amount_cents'] ?? null,
                $profitCents,
                $degraded,
                $detail
            );
        }

        // 成交方（成交商户）：自店单按老板口径显示 ¥0；散客单=商户毛利；联盟跨店/对外线=成交段
        $dealMerId = $attribMerId > 0 ? $attribMerId : (int)$p['mer_id'];
        $dealRate = $dealRate !== null ? $dealRate : $this->numOrNull($p['merchant_rate'] ?? null);
        $deal = null;
        if ($splitType === self::SPLIT_SELF) {
            // 自店单：成交方就是本店（绑定方），成交分成为 0（老板口径：平台10/绑定90/成交0）
            $deal = [
                'mer_id' => $dealMerId > 0 ? $dealMerId : $bindMerId,
                'mer_name' => '',
                'rate' => 0.0,
                'amount' => 0.0,
                'amount_cents' => 0,
                'derived' => false,
            ];
        } elseif ($splitType === self::SPLIT_SCATTER) {
            $scatterCents = $lines['deal_merchant']['amount_cents'] ?? null;
            $deal = $this->merchantSubject(
                $dealMerId,
                $dealRate,
                $scatterCents !== null ? $scatterCents : $merchantGrossCents,
                $profitCents,
                $degraded,
                $detail
            );
        } elseif ($splitType === self::SPLIT_ALLIANCE || $lineType === self::LINE_EXTERNAL) {
            $deal = $this->merchantSubject(
                $dealMerId,
                $dealRate,
                $lines['deal_merchant']['amount_cents'] ?? null,
                $profitCents,
                $degraded,
                $detail
            );
        } else {
            // 历史快照：成交商户拿商户毛利
            $deal = $this->merchantSubject(
                $dealMerId,
                $dealRate,
                $merchantGrossCents !== 0 ? $merchantGrossCents : null,
                $profitCents,
                $degraded,
                $detail
            );
        }
        // 散客单 / 历史快照：成交商户拿的是商户毛利（merchant_gross）
        $merchant = [
            'mer_id' => (int)$p['mer_id'],
            'mer_name' => '',
            'rate' => $this->numOrNull($p['merchant_rate'] ?? null),
            'amount' => self::centsToFloat($merchantGrossCents),
            'source' => 'merchant_gross',
        ];

        // 旧口径：分销职人佣金（V4.1 合作线/自然单里可能是第三方职人）
        $distributor = null;
        $distUid = (int)($p['distributor_uid'] ?? 0);
        if ($distUid > 0 || $distCents !== 0) {
            $distributor = [
                'uid' => $distUid,
                'name' => (string)($p['distributor_name'] ?? ''),
                'rate' => $this->numOrNull($p['distributor_rate'] ?? null),
                'amount' => self::centsToFloat($distCents),
            ];
        }

        // 降级原因
        $degradedReason = trim((string)($p['degraded_reason'] ?? ''));
        $degradedText = $this->degradedTextOf($degradedReason);

        // 商户名补全
        $merIds = array_values(array_filter([
            (int)$p['mer_id'],
            $bindMerId,
            $attribMerId,
            $dealMerId,
        ]));
        $merNames = $this->merchantNames($merIds);
        if ($bind !== null) {
            $bind['mer_name'] = (string)($merNames[(int)$bind['mer_id']] ?? '');
        }
        if ($deal !== null) {
            $deal['mer_name'] = (string)($merNames[(int)$deal['mer_id']] ?? '');
        }
        $merchant['mer_name'] = (string)($merNames[(int)$merchant['mer_id']] ?? '');

        // ---- 对账自证：三段（+旧职人）相加 = 可分利润 ----
        $sum = $platformAmount + ($bind['amount_cents'] ?? 0) + ($deal['amount_cents'] ?? 0);
        if ($lineType === self::LINE_EXTERNAL) {
            // 对外合作线：平台 + 成交商户(merchant_gross) + 外部职人(distributor_fee) = 可分利润
            $sum += $distCents;
        }
        if ($splitType === 0 && $lineType !== self::LINE_EXTERNAL) {
            $sum = $platformAmount + $merchantGrossCents + $distCents;
        }
        $diffCents = $sum - $profitCents;
        $reconOk = abs($diffCents) <= 1;
        if (!$reconOk) {
            $degraded[] = 'profit.recon.diff';
            $detail['profit.recon.diff'] = '三段金额之和与可分利润相差 ' . self::centsToYuan($diffCents)
                . ' 元（快照内部不一致，请核对分润引擎与冲正记录）';
        }

        // ---- 明细行（页面直接渲染，不用前端二次算）----
        $items = [];
        if ($bind !== null) {
            $items[] = $this->itemRow(
                $splitType === self::SPLIT_ALLIANCE ? 'bind' : 'bind',
                $splitType === self::SPLIT_ALLIANCE ? '绑定方（商户 X）' : '绑定方（本店）',
                $bind['rate'],
                $bind['amount'],
                (int)$bind['mer_id'],
                $bind['mer_name'],
                'me'
            );
        }
        $items[] = $this->itemRow('platform', '平台', $platformRate, self::centsToFloat($platformAmount), 0, '', 'platform');
        if ($deal !== null) {
            $items[] = $this->itemRow(
                'deal',
                $splitType === 0 ? '商户（成交）' : '成交方（商户 Y）',
                $deal['rate'],
                $deal['amount'],
                (int)$deal['mer_id'],
                $deal['mer_name'],
                'me'
            );
        } else {
            $items[] = $this->itemRow('merchant', '商户（成交）', $merchant['rate'], $merchant['amount'], (int)$merchant['mer_id'], $merchant['mer_name'], 'me');
        }
        if ($distributor !== null) {
            $items[] = $this->itemRow('distributor', $lineType === self::LINE_EXTERNAL ? '外部职人佣金' : '分销职人佣金', $distributor['rate'], $distributor['amount'], 0, $distributor['name'], 'other');
        }

        $payPrice = $order !== null && isset($order['pay_price']) ? self::centsToFloatOrNull(self::toCentsOrNull($order['pay_price'])) : null;
        $postage = $order !== null && isset($order['pay_postage']) ? self::centsToFloatOrNull(self::toCentsOrNull($order['pay_postage'])) : null;

        return [
            'order_id' => $orderId,
            'order_sn' => (string)($order['order_sn'] ?? ''),
            'order_status' => $order !== null ? (int)($order['status'] ?? 0) : null,
            'buyer_uid' => (int)($p['buyer_uid'] ?? 0),
            'order_amount' => $payPrice,
            'postage' => $postage,
            'settle_amount' => self::centsToFloat(self::toCents($p['settle_amount'] ?? 0)),
            'line_type' => $lineType,
            'line_type_text' => self::LINE_TYPE_TEXT[$lineType] ?? '品牌联盟线',
            'split_type' => $splitType,
            'split_type_text' => $lineType === self::LINE_EXTERNAL ? '对外合作单' : (self::SPLIT_TEXT[$splitType] ?? '未知单型'),
            'profit_amount' => self::centsToFloat($profitCents),
            'platform' => ['rate' => $platformRate, 'amount' => self::centsToFloat($platformAmount)],
            'bind' => $bind === null ? null : [
                'mer_id' => (int)$bind['mer_id'],
                'mer_name' => (string)$bind['mer_name'],
                'rate' => $bind['rate'],
                'amount' => $bind['amount'],
            ],
            'deal' => $deal === null ? null : [
                'mer_id' => (int)$deal['mer_id'],
                'mer_name' => (string)$deal['mer_name'],
                'rate' => $deal['rate'],
                'amount' => $deal['amount'],
            ],
            'merchant' => [
                'mer_id' => (int)$merchant['mer_id'],
                'mer_name' => (string)$merchant['mer_name'],
                'rate' => $merchant['rate'],
                'amount' => $merchant['amount'],
            ],
            'distributor' => $distributor,
            'items' => $items,
            'degraded_reason' => $degradedReason,
            'degraded_reason_text' => $degradedText,
            'calculated_at' => self::ts($p['create_time'] ?? null),
            'available_at' => self::ts($p['available_at'] ?? null),
            'snapshot' => [
                'profit_id' => (int)($p['id'] ?? 0),
                'status' => (int)($p['status'] ?? 1),
                'status_text' => [1 => '待结算', 2 => '已结算', 3 => '已冲正'][(int)($p['status'] ?? 1)] ?? '待结算',
                'calc_version' => (string)($p['calc_version'] ?? ''),
                'rule_mode' => (string)($p['rule_mode'] ?? ''),
                'line_id' => (int)($p['line_id'] ?? 0),
                'line_status' => (string)($p['line_status'] ?? ''),
                'bind_rate' => $bindRate,
                'deal_rate' => $dealRate,
                'platform_rate' => $this->numOrNull($p['platform_rate'] ?? null),
                'distributor_rate' => $this->numOrNull($p['distributor_rate'] ?? null),
                'merchant_rate' => $this->numOrNull($p['merchant_rate'] ?? null),
                'platform_fee_cents' => $platformCents,
                'distributor_fee_cents' => $distCents,
                'merchant_gross_cents' => $merchantGrossCents,
                'profit_amount_cents' => $profitCents,
            ],
            'recon' => [
                'ok' => $reconOk,
                'diff' => self::centsToFloat($diffCents),
                'sum' => self::centsToFloat($sum),
                'expected' => self::centsToFloat($profitCents),
                'note' => $reconOk ? '三段金额之和 = 可分利润（快照自洽）' : '三段金额之和与可分利润不一致，已标红',
            ],
            'degraded' => array_values(array_unique($degraded)),
            'degraded_detail' => $detail,
        ];
    }

    /**
     * 两线快照读模型（profit_line=alliance|natural）：
     *   - 线别/标题：联盟内单 / 自然单（line_type 旧值不参与新快照判定）；
     *   - 明细行：distribute_json.items（自然单带 uid/role_key/bind_mode；联盟单为 bind_merchant / deal_merchant 两行 mer_id）；
     *   - 金额全部取快照（平台段 / 各对象段 / 商户段），recon 自证 平台 + 各段 = 可分利润。
     */
    private function buildLinesData(array $p, ?array $order, string $profitLine): array
    {
        $degraded = [];
        $detail = [];

        $orderId = (int)$p['order_id'];
        $profitCents = self::toCents($p['profit_amount'] ?? 0);
        $dist = json_decode((string)($p['distribute_json'] ?? ''), true);
        if (!is_array($dist)) {
            $dist = [];
        }
        $platCents = isset($dist['platform']['cents'])
            ? (int)$dist['platform']['cents'] : self::toCents($p['platform_fee'] ?? 0);
        $merchCents = isset($dist['merchant']['cents'])
            ? (int)$dist['merchant']['cents'] : self::toCents($p['merchant_gross'] ?? 0);
        $platRate = isset($dist['platform']['rate']) && is_numeric($dist['platform']['rate'])
            ? round((float)$dist['platform']['rate'], 2) : $this->numOrNull($p['platform_rate'] ?? null);
        $merchRate = isset($dist['merchant']['rate']) && is_numeric($dist['merchant']['rate'])
            ? round((float)$dist['merchant']['rate'], 2) : $this->numOrNull($p['merchant_rate'] ?? null);

        $merId = (int)$p['mer_id'];
        $bindMerId = (int)($p['bind_mer_id'] ?? 0);
        $selfStore = $profitLine === 'alliance' && $bindMerId > 0 && $bindMerId === $merId;
        $rawItems = (isset($dist['items']) && is_array($dist['items'])) ? $dist['items'] : [];

        // 降级码（distribute_json.degraded 优先；缺失回退列 degraded_reason）
        $codes = [];
        if (isset($dist['degraded']) && is_array($dist['degraded'])) {
            foreach ($dist['degraded'] as $c) {
                $c = trim((string)$c);
                if ($c !== '') $codes[] = $c;
            }
        }
        if (!$codes) {
            $rawReason = trim((string)($p['degraded_reason'] ?? ''));
            if ($rawReason !== '') {
                foreach (preg_split('/[,;|]+/', $rawReason) as $c) {
                    $c = trim($c);
                    if ($c !== '') $codes[] = $c;
                }
            }
        }
        $codes = array_values(array_unique($codes));
        foreach ($codes as $c) {
            $degraded[] = $c;
            $detail[$c] = self::DEGRADED_TEXT[$c] ?? $c;
        }
        $degradedText = $this->degradedTextOf(implode(',', $codes));

        // 商户名补全
        $merIds = [$merId, $bindMerId];
        foreach ($rawItems as $it) {
            if (is_array($it) && !empty($it['mer_id'])) {
                $merIds[] = (int)$it['mer_id'];
            }
        }
        $merNames = $this->merchantNames($merIds);

        $items = [];
        $items[] = $this->itemRow('platform', '平台', $platRate, self::centsToFloat($platCents), 0, '', 'platform');
        $sum = $platCents;
        $bind = null;
        $deal = null;

        foreach ($rawItems as $it) {
            if (!is_array($it)) continue;
            $roleKey = (string)($it['role_key'] ?? '');
            if ($roleKey === '') continue;
            $cents = isset($it['cents']) ? (int)$it['cents'] : self::toCents($it['amount'] ?? 0);
            $ratio = (isset($it['ratio']) && is_numeric($it['ratio'])) ? round((float)$it['ratio'], 2) : null;
            $amount = self::centsToFloat($cents);
            $sum += $cents;

            if ($profitLine === 'alliance' || array_key_exists('mer_id', $it)) {
                // 联盟内单（或任何带 mer_id 的对象行）：绑定商户 / 成交商户
                $itMerId = (int)($it['mer_id'] ?? 0);
                $itMerName = (string)($merNames[$itMerId] ?? '');
                $isDeal = $roleKey === 'deal_merchant';
                $row = $this->itemRow(
                    $isDeal ? 'deal' : 'bind',
                    $isDeal ? '成交方（商户 Y）' : ($selfStore ? '绑定方（本店）' : '绑定方（商户 X）'),
                    $ratio,
                    $amount,
                    $itMerId,
                    $itMerName,
                    'me'
                );
                $row['role_key'] = $roleKey;
                if ($isDeal) {
                    $deal = ['mer_id' => $itMerId, 'mer_name' => $itMerName, 'rate' => $ratio, 'amount' => $amount];
                } else {
                    $bind = ['mer_id' => $itMerId, 'mer_name' => $itMerName, 'rate' => $ratio, 'amount' => $amount];
                }
                $items[] = $row;
            } else {
                // 自然单对象段（role_key + uid + bind_mode）
                $uid = (int)($it['uid'] ?? 0);
                $name = (string)($it['name'] ?? '');
                $label = $name !== '' ? $name : ('用户' . $uid);
                $row = $this->itemRow($roleKey, $label, $ratio, $amount, 0, '', 'other');
                $row['role_key'] = $roleKey;
                $row['uid'] = $uid;
                $row['name'] = $name;
                $row['bind_mode'] = (string)($it['bind_mode'] ?? '');
                $items[] = $row;
            }
        }
        // 自然单成交商户段（10%）；联盟单仅在无对象行（如负毛利 pending 快照）时补商户行使对账闭合
        if ($profitLine === 'natural' || !$rawItems) {
            $sum += $merchCents;
            $items[] = $this->itemRow(
                'merchant',
                '商户（成交）',
                $merchRate,
                self::centsToFloat($merchCents),
                $merId,
                (string)($merNames[$merId] ?? ''),
                'me'
            );
        }

        $merchant = [
            'mer_id' => $merId,
            'mer_name' => (string)($merNames[$merId] ?? ''),
            'rate' => $merchRate,
            'amount' => self::centsToFloat($merchCents),
            'source' => 'merchant_gross',
        ];

        $diffCents = $sum - $profitCents;
        $reconOk = abs($diffCents) <= 1;
        if (!$reconOk) {
            $degraded[] = 'profit.recon.diff';
            $detail['profit.recon.diff'] = '各段金额之和与可分利润相差 ' . self::centsToYuan($diffCents)
                . ' 元（快照内部不一致，请核对分润引擎与冲正记录）';
        }

        $payPrice = $order !== null && isset($order['pay_price']) ? self::centsToFloatOrNull(self::toCentsOrNull($order['pay_price'])) : null;
        $postage = $order !== null && isset($order['pay_postage']) ? self::centsToFloatOrNull(self::toCentsOrNull($order['pay_postage'])) : null;

        $splitType = $profitLine === 'alliance'
            ? ($selfStore ? self::SPLIT_SELF : self::SPLIT_ALLIANCE)
            : self::SPLIT_SCATTER;
        $splitTypeText = $profitLine === 'alliance'
            ? ($selfStore ? '自店单' : '联盟跨店单')
            : '自然单';

        return [
            'order_id' => $orderId,
            'order_sn' => (string)($order['order_sn'] ?? ''),
            'order_status' => $order !== null ? (int)($order['status'] ?? 0) : null,
            'buyer_uid' => (int)($p['buyer_uid'] ?? 0),
            'order_amount' => $payPrice,
            'postage' => $postage,
            'settle_amount' => self::centsToFloat(self::toCents($p['settle_amount'] ?? 0)),
            'profit_line' => $profitLine,
            'line_type' => self::LINE_ALLIANCE, // 旧列仅兼容；新快照线别以 profit_line / line_type_text 为准
            'line_type_text' => $profitLine === 'alliance' ? '联盟内单' : '自然单',
            'split_type' => $splitType,
            'split_type_text' => $splitTypeText,
            'profit_amount' => self::centsToFloat($profitCents),
            'platform' => ['rate' => $platRate, 'amount' => self::centsToFloat($platCents)],
            'bind' => $bind,
            'deal' => $deal,
            'merchant' => [
                'mer_id' => (int)$merchant['mer_id'],
                'mer_name' => (string)$merchant['mer_name'],
                'rate' => $merchant['rate'],
                'amount' => $merchant['amount'],
            ],
            'distributor' => null,
            'items' => $items,
            'degraded_reason' => implode(',', $codes),
            'degraded_reason_text' => $degradedText,
            'calculated_at' => self::ts($p['create_time'] ?? null),
            'available_at' => self::ts($p['available_at'] ?? null),
            'snapshot' => [
                'profit_id' => (int)($p['id'] ?? 0),
                'status' => (int)($p['status'] ?? 1),
                'status_text' => [1 => '待结算', 2 => '已结算', 3 => '已冲正'][(int)($p['status'] ?? 1)] ?? '待结算',
                'calc_version' => (string)($p['calc_version'] ?? ''),
                'rule_mode' => (string)($p['rule_mode'] ?? ''),
                'line_id' => 0,
                'line_status' => (string)($p['line_status'] ?? ''),
                'profit_line' => $profitLine,
                'bind_mer_id' => $bindMerId,
                'bind_rate' => $this->numOrNull($p['bind_rate'] ?? null),
                'deal_rate' => $this->numOrNull($p['deal_rate'] ?? null),
                'platform_rate' => $this->numOrNull($p['platform_rate'] ?? null),
                'distributor_rate' => 0.0,
                'merchant_rate' => $this->numOrNull($p['merchant_rate'] ?? null),
                'platform_fee_cents' => $platCents,
                'distributor_fee_cents' => 0,
                'merchant_gross_cents' => $merchCents,
                'profit_amount_cents' => $profitCents,
            ],
            'recon' => [
                'ok' => $reconOk,
                'diff' => self::centsToFloat($diffCents),
                'sum' => self::centsToFloat($sum),
                'expected' => self::centsToFloat($profitCents),
                'note' => $reconOk ? '各段金额之和 = 可分利润（快照自洽）' : '各段金额之和与可分利润不一致，已标红',
            ],
            'degraded' => array_values(array_unique($degraded)),
            'degraded_detail' => $detail,
        ];
    }

    private function itemRow(string $key, string $label, ?float $rate, ?float $amount, int $merId, string $merName, string $side): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'rate' => $rate,
            'amount' => $amount,
            'mer_id' => $merId,
            'mer_name' => $merName,
            'side' => $side,
        ];
    }

    /**
     * 商户主体段（绑定方/成交方）
     * 金额优先级：lines_json 明确金额 → 比例×可分利润（并标记 derived）→ null + degraded
     */
    private function merchantSubject(int $merId, ?float $rate, ?int $lineCents, int $profitCents, array &$degraded, array &$detail): ?array
    {
        if ($merId <= 0 && $rate === null && $lineCents === null) {
            return null;
        }
        $amountCents = $lineCents;
        $derived = false;
        if ($amountCents === null && $rate !== null) {
            $amountCents = (int)round($profitCents * $rate / 100);
            $derived = true;
            $degraded[] = 'profit.amount.derived_from_rate';
            $detail['profit.amount.derived_from_rate'] = '快照没有该主体的金额行，按「快照比例 × 可分利润」还原（页面已标注「按比例还原」）';
        }
        return [
            'mer_id' => $merId,
            'mer_name' => '',
            'rate' => $rate,
            'amount' => $amountCents === null ? null : self::centsToFloat($amountCents),
            'amount_cents' => $amountCents,
            'derived' => $derived,
        ];
    }

    /** 主体行：lines_json（v2 引擎 buildLines）优先，distribute_json（旧口径）兜底 */
    private function subjectLines(array $p): array
    {
        $out = [];
        $raw = trim((string)($p['lines_json'] ?? ''));
        $list = [];
        if ($raw !== '') {
            $d = json_decode($raw, true);
            if (is_array($d)) {
                $list = isset($d['lines']) && is_array($d['lines']) ? $d['lines'] : $d;
            }
        }
        if (!$list) {
            $raw2 = trim((string)($p['distribute_json'] ?? ''));
            if ($raw2 !== '') {
                $d2 = json_decode($raw2, true);
                if (is_array($d2)) {
                    $list = isset($d2['lines']) && is_array($d2['lines']) ? $d2['lines'] : $d2;
                }
            }
        }
        foreach ((array)$list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = (string)($row['role_key'] ?? $row['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $cents = null;
            if (isset($row['cents']) && is_numeric($row['cents'])) {
                $cents = (int)round((float)$row['cents']);
            } elseif (isset($row['amount']) && is_numeric($row['amount'])) {
                $cents = (int)round((float)$row['amount'] * 100);
            }
            $rate = null;
            if (isset($row['rate']) && is_numeric($row['rate'])) {
                $rate = round((float)$row['rate'], 2);
            } elseif (isset($row['value']) && is_numeric($row['value'])) {
                $rate = round((float)$row['value'], 2);
            }
            $out[$key] = ['rate' => $rate, 'amount_cents' => $cents];
        }
        return $out;
    }

    // ==================================================================
    // 可见范围
    // ==================================================================

    /**
     * @return array{viewer:array,show_full:bool}|array{error:array}
     */
    private function resolveViewer(array $data, array $p, array $scope): array
    {
        $kind = (string)($scope['kind'] ?? self::ROLE_PLATFORM);
        if ($kind === self::ROLE_PLATFORM) {
            return ['viewer' => [
                'role' => self::ROLE_PLATFORM,
                'role_text' => '平台',
                'show_full' => true,
                'my_income' => [
                    'role' => 'platform',
                    'role_text' => '平台',
                    'rate' => $data['platform']['rate'] ?? null,
                    'amount' => $data['platform']['amount'] ?? null,
                    'text' => '本单平台分润佣金',
                ],
            ], 'show_full' => true];
        }

        if ($kind === self::ROLE_MERCHANT) {
            $merId = (int)($scope['mer_id'] ?? 0);
            if (!$this->merchantRelated($p, $merId)) {
                return ['error' => [
                    'http' => 403, 'code' => 'PROFIT_NOT_RELATED',
                    'msg' => '本单分润与您无关（本品牌既不是绑定方也不是成交方）',
                    'data' => ['missing' => 'profit.merchant.related'],
                ]];
            }
            $my = $this->myIncomeOfMerchant($data, $merId);
            return ['viewer' => [
                'role' => self::ROLE_MERCHANT,
                'role_text' => '商户',
                'mer_id' => $merId,
                'is_bind' => (int)($data['bind']['mer_id'] ?? 0) === $merId,
                'is_deal' => (int)($data['deal']['mer_id'] ?? 0) === $merId,
                'show_full' => true,
                'my_income' => $my,
            ], 'show_full' => true];
        }

        // ---- 小程序用户 ----
        $uid = (int)($scope['uid'] ?? 0);
        if ($uid <= 0) {
            return ['error' => ['http' => 403, 'code' => 'UNAUTHORIZED', 'msg' => '请先登录']];
        }
        $distUid = (int)($p['distributor_uid'] ?? 0);
        if ($distUid > 0 && $uid === $distUid) {
            $my = [
                'role' => self::ROLE_DISTRIBUTOR,
                'role_text' => '分销职人',
                'rate' => $data['distributor']['rate'] ?? null,
                'amount' => $data['distributor']['amount'] ?? null,
                'text' => '本单你可拿分销职人佣金',
            ];
            return ['viewer' => [
                'role' => self::ROLE_DISTRIBUTOR,
                'role_text' => '分销职人',
                'uid' => $uid,
                'show_full' => true,
                'my_income' => $my,
            ], 'show_full' => true];
        }
        // 商户主账号（绑定方或成交方）：看本店全量
        $myMerId = $this->merchantIdOfUid($uid);
        if ($myMerId > 0 && $this->merchantRelated($p, $myMerId)) {
            return ['viewer' => [
                'role' => self::ROLE_MERCHANT,
                'role_text' => '商户',
                'mer_id' => $myMerId,
                'is_bind' => (int)($data['bind']['mer_id'] ?? 0) === $myMerId,
                'is_deal' => (int)($data['deal']['mer_id'] ?? 0) === $myMerId,
                'show_full' => true,
                'my_income' => $this->myIncomeOfMerchant($data, $myMerId),
            ], 'show_full' => true];
        }
        // 买家：**不展示分润明细**（2026-12-22 拍板：「买家看分润干什么？买家指下单购买产品的用户」）
        //   买家只是下单购买者，分润是平台/商户/职人之间的结算信息，对买家无意义且属结算数据外泄。
        //   职人（uid = distributor_uid）与商户主账号在上面已各自命中，仍然可看；其余无关用户 → 403。
        if ($uid === (int)($p['buyer_uid'] ?? 0)) {
            return ['error' => [
                'http' => 403,
                'code' => 'PROFIT_BUYER_FORBIDDEN',
                'msg' => '买家不展示本单分润明细',
                'data' => ['missing' => 'profit.buyer.visible', 'hint' => '分润明细仅对平台、商户与分销职人开放'],
            ]];
        }
        return ['error' => ['http' => 403, 'code' => 'FORBIDDEN', 'msg' => '无权查看该订单分润明细']];
    }

    private function myIncomeOfMerchant(array $data, int $merId): array
    {
        $isBind = (int)($data['bind']['mer_id'] ?? 0) === $merId;
        $isDeal = (int)($data['deal']['mer_id'] ?? 0) === $merId;
        if ($isDeal && $isBind && ($data['profit_line'] ?? '') === 'alliance') {
            // 联盟自店：绑定 50% + 成交 10% = 60%（本店合计）
            return [
                'role' => 'deal',
                'role_text' => '成交方',
                'rate' => null,
                'amount' => round((float)($data['bind']['amount'] ?? 0) + (float)($data['deal']['amount'] ?? 0), 2),
                'text' => '本单本品牌为成交方（自店，含绑定方 50% + 成交方 10%）',
            ];
        }
        if ($isDeal && isset($data['deal']['amount'])) {
            return [
                'role' => 'deal',
                'role_text' => '成交方',
                'rate' => $data['deal']['rate'] ?? null,
                'amount' => $data['deal']['amount'],
                'text' => '本单本品牌是成交方',
            ];
        }
        if ($isBind && isset($data['bind']['amount'])) {
            return [
                'role' => 'bind',
                'role_text' => '绑定方',
                'rate' => $data['bind']['rate'] ?? null,
                'amount' => $data['bind']['amount'],
                'text' => '本单本品牌是绑定方',
            ];
        }
        return [
            'role' => 'merchant',
            'role_text' => '商户',
            'rate' => $data['merchant']['rate'] ?? null,
            'amount' => $data['merchant']['amount'] ?? null,
            'text' => '本单本品牌为成交品牌',
        ];
    }

    /** 买家视野：抹掉平台/其他商户/职人的金额与比例，只留订单类型 + 本人可得 */
    private function maskSensitive(array $data): array
    {
        $masked = [];
        foreach (['platform', 'bind', 'deal'] as $k) {
            if (isset($data[$k]) && is_array($data[$k])) {
                $data[$k]['rate'] = null;
                $data[$k]['amount'] = null;
                $data[$k]['masked'] = true;
            }
            $masked[] = $k;
        }
        if (isset($data['merchant']) && is_array($data['merchant'])) {
            $data['merchant']['rate'] = null;
            $data['merchant']['amount'] = null;
            $data['merchant']['masked'] = true;
            $masked[] = 'merchant';
        }
        if (isset($data['distributor']) && is_array($data['distributor'])) {
            $data['distributor']['rate'] = null;
            $data['distributor']['amount'] = null;
            $data['distributor']['masked'] = true;
            $masked[] = 'distributor';
        }
        $items = [];
        foreach ((array)$data['items'] as $it) {
            if (in_array((string)($it['key'] ?? ''), ['bind', 'deal', 'distributor'], true) && ($it['side'] ?? '') !== 'self') {
                // 保留行（说明分给了谁），金额抹掉
                $it['amount'] = null;
                $it['rate'] = null;
                $it['masked'] = true;
            } elseif (($it['key'] ?? '') === 'platform' || ($it['key'] ?? '') === 'merchant') {
                $it['amount'] = null;
                $it['rate'] = null;
                $it['masked'] = true;
            }
            $items[] = $it;
        }
        $data['items'] = $items;
        $data['masked_fields'] = $masked;
        $data['masked_reason'] = '分润金额属于平台与其他商户的结算信息，对买家不展示；仅展示订单类型与本人可得';
        $data['profit_amount'] = null;
        $data['recon'] = null;
        return $data;
    }

    private function merchantRelated(array $p, int $merId): bool
    {
        if ($merId <= 0) {
            return false;
        }
        if ((int)$p['mer_id'] === $merId) {
            return true;
        }
        if ((int)($p['bind_mer_id'] ?? 0) === $merId) {
            return true;
        }
        if ((int)($p['attrib_mer_id'] ?? 0) === $merId) {
            return true;
        }
        return false;
    }

    private function merchantIdOfUid(int $uid): int
    {
        if ($uid <= 0) {
            return 0;
        }
        try {
            $row = Db::name(self::T_MERCHANT_ADMIN)->where('uid', $uid)->where('is_del', 0)->find();
            if ($row) {
                return (int)$row['mer_id'];
            }
        } catch (\Throwable $e) {
            // 表结构差异：忽略
        }
        try {
            $merId = (int)Db::name('meishida_merchant_staff')->where('uid', $uid)->where('status', 1)->value('mer_id');
            if ($merId > 0) {
                return $merId;
            }
        } catch (\Throwable $e) {
            // 忽略
        }
        return 0;
    }

    // ==================================================================
    // 基础
    // ==================================================================

    private function orderInfo(int $orderId): ?array
    {
        try {
            $o = Db::name(self::T_ORDER)->where('order_id', $orderId)
                ->field('order_id,order_sn,pay_price,pay_postage,status,paid,create_time,pay_time,buyer_uid,mer_id')
                ->find();
            return $o ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function merchantNames(array $merIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $merIds))));
        if (!$ids) {
            return [];
        }
        try {
            return Db::name(self::T_MERCHANT)->whereIn('mer_id', $ids)->column('mer_name', 'mer_id');
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function lineTypeOf(array $p): int
    {
        $v = isset($p['line_type']) && $p['line_type'] !== null ? (int)$p['line_type'] : 0;
        if ($v === self::LINE_ALLIANCE || $v === self::LINE_EXTERNAL) {
            return $v;
        }
        // 兼容：外部合作线落地后可能写 line_type=2；老快照一律按品牌联盟线
        return self::LINE_ALLIANCE;
    }

    private function splitTypeOf(array $p, int $lineType): int
    {
        if (self::hasColumn(self::T_PROFIT, 'split_type')) {
            $v = isset($p['split_type']) ? (int)$p['split_type'] : 0;
            if (in_array($v, [self::SPLIT_SCATTER, self::SPLIT_SELF, self::SPLIT_ALLIANCE], true)) {
                return $v;
            }
        }
        return 0;
    }

    private function degradedTextOf(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            return '';
        }
        $out = [];
        foreach (preg_split('/[,;|]+/', $reason) as $one) {
            $one = trim($one);
            if ($one === '') {
                continue;
            }
            $out[] = self::DEGRADED_TEXT[$one] ?? $one;
        }
        return implode('；', array_values(array_unique($out)));
    }

    /** 表列是否已迁移（部署顺序容错；静态缓存避免重复查 information_schema） */
    public static function hasColumn(string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (array_key_exists($key, self::$colCache)) {
            return self::$colCache[$key];
        }
        $ok = false;
        try {
            $conn = Db::connect();
            $fields = $conn->getTableFields($conn->getConfig('prefix') . $table);
            if (is_array($fields)) {
                // getTableFields 返回 [字段名 => 类型] 或 [0 => 字段名]，两种都兼容
                $ok = array_key_exists($column, $fields) || in_array($column, $fields, true);
            }
        } catch (\Throwable $e) {
            $ok = false;
        }
        self::$colCache[$key] = $ok;
        return $ok;
    }

    private function numOrNull($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        return round((float)$v, 2);
    }

    public static function toCents($v): int
    {
        if ($v === null || $v === '') {
            return 0;
        }
        return (int)round((float)$v * 100);
    }

    private static function toCentsOrNull($v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        return (int)round((float)$v * 100);
    }

    public static function centsToFloat(?int $cents): float
    {
        return round(((int)$cents) / 100, 2);
    }

    private static function centsToFloatOrNull(?int $cents): ?float
    {
        return $cents === null ? null : round($cents / 100, 2);
    }

    public static function centsToYuan(?int $cents): string
    {
        return number_format(((int)$cents) / 100, 2, '.', '');
    }

    private static function ts($v): ?string
    {
        $s = trim((string)$v);
        return $s === '' ? null : $s;
    }

    private function fail(int $http, string $code, string $msg, array $data = []): array
    {
        return ['ok' => false, 'http' => $http, 'code' => $code, 'msg' => $msg, 'data' => $data];
    }
}
