<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 分润两线（联盟内单 / 自然单）：归属判定 + 快照 + 分润计算（幂等、不追溯）
// | 触发：支付成功监听 / 命令 msd:profit-line-settle；biz_key='o:订单ID' 唯一键幂等
// | 规则（老板 2026-12-27 拍板；Task 4 改造）：
// |   1) profit.v4_enabled=0 → 不处理（返回 disabled，不静默走旧算法）
// |   2) 基数 = 订单商品实付（pay_price − pay_postage）− 供货价快照（cost_amount）
// |      （不扣运费、不扣打包成本 cost_module_amount；opts.gross_profit 传入时以传入值为基数）
// |   3) 买家有有效店铺绑定（effectiveBindRow + effectiveBindMerId>0）→ 联盟内单：
// |      平台 40% / 绑定商户 50% / 成交商户 10%（自店：绑定=成交 → 50%+10%=60%，各出一行）
// |      绑定行存在但失效（待认证/已过期/已解绑）→ 记 degraded[]='bind_inactive' 后走自然单
// |   4) 否则自然单：平台 40% / 中间池 50%（按商户生效的「分润设置」分给对象；未设置/未分完归平台）/ 商户 10%
// |      auto 行按 resolveAttribution(order) 的 uid，并校验其拥有该 role_key 的有效绑定；
// |      落空 → 该行不分（比例归平台）并记 degraded[]='auto_unmatched'
// |   5) 金额：整数分；非平台段 floor、平台段 = 基数 − 其余段（吃尾差）；G<=0 → 0/0/G + pending negative_profit
// |   6) 旧分支（对外合作线 / 职人合作线 / 旧规则 legacy / 自然单 20-80）已退场，不再参与新单
// |   7) 快照写入后不可变；历史订单不因改规则/改设置/改绑定而重算
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitLineOrderSettle
{
    /** 两线引擎计算版本（calc_version / rule_mode 均写此值） */
    public const CALC_VERSION = 'lines';

    /** @var ProfitLineRepository */
    private $repo;

    public function __construct(?ProfitLineRepository $repo = null)
    {
        $this->repo = $repo ?: new ProfitLineRepository();
    }

    /** 两线快照所需列是否已部署（profit_line / bind_mer_id / split_type 等；缺列时跳过新列，不报错） */
    private function linesColumnsReady(): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        try {
            $fields = Db::name(ProfitLineRepository::ORDER_PROFIT)->getTableFields();
            $need = ['profit_line', 'bind_mer_id', 'attrib_mer_id', 'bind_rate', 'deal_rate',
                'split_type', 'degraded_reason', 'rate_snapshot_json', 'line_type', 'external_bind_id'];
            if (!is_array($fields)) {
                $ready = false;
            } elseif (array_is_list($fields)) {
                $ready = true;
                foreach ($need as $c) {
                    if (!in_array($c, $fields, true)) {
                        $ready = false;
                        break;
                    }
                }
            } else {
                $ready = true;
                foreach ($need as $c) {
                    if (!array_key_exists($c, $fields)) {
                        $ready = false;
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
            $ready = false;
        }
        return $ready;
    }

    private function now(): string
    {
        return ProfitLineRules::now();
    }

    public function testOrderIds(): array
    {
        return array_map('intval', (array)ProfitLineRules::cfg('test_order_ids', [547, 990927]));
    }

    /** 测试单判定：配置订单ID / opts.is_test / 订单标记 / 模拟支付标记 */
    public function isTestOrder(array $order, array $opts = []): bool
    {
        if (!empty($opts['is_test']) || !empty($order['is_test'])) {
            return true;
        }
        $oid = (int)($order['order_id'] ?? 0);
        if ($oid > 0 && in_array($oid, $this->testOrderIds(), true)) {
            return true;
        }
        foreach (['msd_mock', 'is_mock'] as $k) {
            if (!empty($order[$k])) {
                return true;
            }
        }
        return false;
    }

    /** 从 store_order 读取订单；产品名/件数从订单商品表补齐（表缺失时容错） */
    public function loadOrder(int $orderId): array
    {
        $row = Db::name('store_order')->where('order_id', $orderId)->find();
        if (!$row) {
            return [];
        }
        $row['order_id'] = (int)$row['order_id'];
        try {
            $items = Db::name('store_order_product')->where('order_id', $orderId)->select()->toArray();
            $pids = array_values(array_unique(array_map(function ($i) {
                return (int)$i['product_id'];
            }, $items)));
            $names = [];
            if ($pids) {
                $names = Db::name('store_product')->whereIn('product_id', $pids)->column('store_name', 'product_id');
            }
            $itemCount = 0;
            $namesList = [];
            foreach ($items as $it) {
                $itemCount += (int)($it['product_num'] ?? 1);
                $n = (string)($names[(int)$it['product_id']] ?? '');
                if ($n !== '' && !in_array($n, $namesList, true)) {
                    $namesList[] = $n;
                }
            }
            $row['item_count'] = $itemCount > 0 ? $itemCount : count($items);
            $row['product_name'] = $namesList ? ($namesList[0] . (count($namesList) > 1 ? ' 等' . count($namesList) . '种' : '')) : '';
        } catch (\Throwable $e) {
            $row['item_count'] = 1;
            $row['product_name'] = '';
        }
        return $row;
    }

    // ==================================================================
    // 归属
    // ==================================================================

    /**
     * 订单归因（两线口径：auto 设置行用；不回落 invite_bind/role_binding 兜底）
     * 显式 distributor_uid → msd_acq_role∈{1,2}（1 推广员 / 2 分销员）+ msd_acq_uid → 无
     */
    public function resolveAttribution(array $order): array
    {
        $explicit = (int)($order['distributor_uid'] ?? 0);
        if ($explicit > 0) {
            return ['uid' => $explicit, 'source' => 'order'];
        }
        $acqRole = (int)($order['msd_acq_role'] ?? 0);
        if ($acqRole === 1 || $acqRole === 2) {
            $uid = (int)($order['msd_acq_uid'] ?? 0);
            if ($uid > 0) {
                return ['uid' => $uid, 'source' => 'msd_acq'];
            }
        }
        return ['uid' => 0, 'source' => 'none'];
    }

    // ==================================================================
    // 两线判定（联盟内单 / 自然单）
    // ==================================================================

    /**
     * 判定本单走哪条线并给出整数分结果（不写库；纯读绑定/设置/角色绑定）。
     * gross <= 0 时不调用 ProfitAssignRules（避免负基数/零基数截断），由 settle() 走 negative_profit pending 分支。
     *
     * @return array{line:string,bind_mer_id:int,degraded:array,items:array,
     *               merchant_cents:int,merchant_rate:float,platform_cents:int,platform_rate:float}
     */
    private function resolveProfitLine(array $order, float $gross): array
    {
        $merId = (int)($order['mer_id'] ?? 0);
        $buyerUid = (int)($order['uid'] ?? 0);
        $out = [
            'line' => 'natural',
            'bind_mer_id' => 0,
            'degraded' => [],
            'items' => [],
            'merchant_cents' => 0,
            'merchant_rate' => ProfitAssignRules::MERCHANT_RATE,
            'platform_cents' => 0,
            'platform_rate' => 0.0,
        ];

        // ---- 1) 联盟内单：买家有有效店铺绑定（不校验联盟成员表、不校验成交商户）----
        /** @var ProfitShopBindRepository $bindRepo */
        $bindRepo = app()->make(ProfitShopBindRepository::class);
        $bindRow = null;
        $bindMerId = 0;
        if ($buyerUid > 0) {
            try {
                $bindRow = $bindRepo->effectiveBindRow($buyerUid);
                if ($bindRow) {
                    $bindMerId = (int)$bindRepo->effectiveBindMerId($buyerUid);
                }
            } catch (\Throwable $e) {
                $bindRow = null;
                $bindMerId = 0;
                // 读取异常不静默：标 degraded（按自然单继续，不打断结算）
                if (!in_array('bind_read_failed', $out['degraded'], true)) {
                    $out['degraded'][] = 'bind_read_failed';
                }
            }
            if ($bindRow && $bindMerId <= 0) {
                // 有效行却取不到绑定商户 → 按失效降级处理，不静默错判
                $out['degraded'][] = 'bind_inactive';
                $bindRow = null;
            } elseif (!$bindRow) {
                // 无有效绑定：若绑定表存在该买家的行（待认证 / 已过期 / 已解绑）→ 记 bind_inactive 后走自然单
                try {
                    $hasBindRow = (int)Db::name(ProfitShopBindRepository::BIND)
                        ->where('buyer_uid', $buyerUid)->count() > 0;
                    if ($hasBindRow) {
                        $out['degraded'][] = 'bind_inactive';
                    }
                } catch (\Throwable $e) {
                    // 绑定表异常：按未绑定（自然单）处理，但标 degraded（不静默）
                    if (!in_array('bind_read_failed', $out['degraded'], true)) {
                        $out['degraded'][] = 'bind_read_failed';
                    }
                }
            }
        }
        if ($bindRow && $bindMerId > 0) {
            $out['line'] = 'alliance';
            $out['bind_mer_id'] = $bindMerId;
            $out['platform_rate'] = ProfitAssignRules::PLATFORM_RATE;
            $out['merchant_rate'] = ProfitAssignRules::ALLIANCE_DEAL_RATE;
            if ($gross <= 0) {
                return $out;
            }
            $res = ProfitAssignRules::alliance(ProfitLineRules::toCents($gross), $bindMerId, $merId);
            $names = $this->merchantNames([$bindMerId, $merId]);
            $dealCents = 0;
            foreach ((array)$res['items'] as $it) {
                $itMerId = (int)($it['mer_id'] ?? 0);
                $cents = (int)($it['cents'] ?? 0);
                $out['items'][] = [
                    'role_key' => (string)($it['role_key'] ?? ''),
                    'uid' => 0,
                    'mer_id' => $itMerId,
                    'name' => (string)($names[$itMerId] ?? ''),
                    'ratio' => (float)($it['ratio'] ?? 0),
                    'cents' => $cents,
                    'bind_mode' => '',
                ];
                if ((string)($it['role_key'] ?? '') === 'deal_merchant') {
                    $dealCents = $cents;
                }
            }
            $out['merchant_cents'] = $dealCents;
            $out['platform_cents'] = (int)$res['platform_cents'];
            return $out;
        }

        // ---- 2) 自然单：平台 40 / 中间池 50（生效设置）/ 商户 10 ----
        $out['line'] = 'natural';
        $out['platform_rate'] = round(100.0 - ProfitAssignRules::MERCHANT_RATE, 2);
        $assignRepo = app()->make(ProfitAssignRepository::class);
        $assignRows = [];
        try {
            $assignRows = $assignRepo->effectiveForMerchant($merId);
        } catch (\Throwable $e) {
            $assignRows = [];
            // 读取异常不静默：标 degraded（按无设置自然单 90/10 继续）
            if (!in_array('assign_read_failed', $out['degraded'], true)) {
                $out['degraded'][] = 'assign_read_failed';
            }
        }
        if (!$assignRows) {
            if ($gross > 0) {
                $res = ProfitAssignRules::natural(ProfitLineRules::toCents($gross), []);
                $out['platform_cents'] = (int)$res['platform_cents'];
                $out['merchant_cents'] = (int)$res['merchant_cents'];
            }
            return $out;
        }

        $attr = $this->resolveAttribution($order);
        $attrUid = (int)$attr['uid'];
        $names = $this->assignTargetNames($assignRows);
        // W1-B：按 role_key + uid 聚合（同 role_key+uid 多行防御性合并：比例求和、只出一条明细、
        // 平台只 floor 一次、uid 保留），保证快照/入账/冲正键唯一。
        $grouped = [];
        foreach ($assignRows as $row) {
            $roleKey = trim((string)($row['role_key'] ?? ''));
            $mode = (string)($row['bind_mode'] ?? '');
            $uid = (int)($row['target_uid'] ?? 0);
            $ratio = (float)($row['ratio'] ?? 0);
            if ($roleKey === '' || $ratio <= 0) {
                continue;
            }
            if ($mode === ProfitAssignRepository::MODE_AUTO) {
                // auto：取订单归因 uid，并校验其拥有该 role_key 的有效绑定；落空归平台 + degraded
                $uid = $attrUid;
                $matched = false;
                if ($uid > 0) {
                    try {
                        $matched = (bool)$assignRepo->hasRoleBinding($uid, $roleKey);
                    } catch (\Throwable $e) {
                        $matched = false;
                        if (!in_array('role_binding_read_failed', $out['degraded'], true)) {
                            $out['degraded'][] = 'role_binding_read_failed';
                        }
                    }
                }
                if (!$matched) {
                    if (!in_array('auto_unmatched', $out['degraded'], true)) {
                        $out['degraded'][] = 'auto_unmatched';
                    }
                    continue;
                }
            } elseif ($uid <= 0) {
                // 搜号/扫码行缺对象（异常数据）→ 该行落空归平台，不静默
                if (!in_array('assign_target_missing', $out['degraded'], true)) {
                    $out['degraded'][] = 'assign_target_missing';
                }
                continue;
            }
            $name = trim((string)($names[(int)($row['id'] ?? 0)] ?? ''));
            if ($name === '') {
                $name = $this->userDisplayName($uid);
            }
            $gKey = $roleKey . '|' . $uid;
            if (!isset($grouped[$gKey])) {
                $grouped[$gKey] = [
                    'role_key' => $roleKey, 'uid' => $uid, 'name' => $name,
                    'ratio' => 0.0, 'mode' => $mode,
                ];
            } elseif ($grouped[$gKey]['name'] === '' && $name !== '') {
                $grouped[$gKey]['name'] = $name;
            }
            $grouped[$gKey]['ratio'] += $ratio;
        }

        // W1-A 纵深防御：按给定顺序把有效比例逐条封顶，Σ ≤ 50%（remaining cap）；
        // 即使 DB 中生效行合计超 50 也绝不产生负平台段，并标 degraded=cap_clamped。
        $settings = [];
        $modes = [];
        $remainCents = (int)round(ProfitAssignRules::MAX_ASSIGN_RATE * 100);
        $clamped = false;
        foreach ($grouped as $g) {
            $ratioCents = (int)round((float)$g['ratio'] * 100);
            if ($ratioCents > $remainCents) {
                $clamped = true;
                $ratioCents = max(0, $remainCents);
            }
            $remainCents -= $ratioCents;
            if ($ratioCents <= 0) {
                continue;
            }
            $settings[] = ['role_key' => $g['role_key'], 'uid' => (int)$g['uid'], 'name' => (string)$g['name'], 'ratio' => $ratioCents / 100];
            $modes[] = (string)$g['mode'];
        }
        if ($clamped && !in_array('cap_clamped', $out['degraded'], true)) {
            $out['degraded'][] = 'cap_clamped';
        }

        $sumRatio = 0.0;
        foreach ($settings as $st) {
            $sumRatio += (float)$st['ratio'];
        }
        $out['platform_rate'] = round(100.0 - ProfitAssignRules::MERCHANT_RATE - $sumRatio, 2);

        if ($gross > 0) {
            $res = ProfitAssignRules::natural(ProfitLineRules::toCents($gross), $settings);
            foreach ((array)$res['items'] as $i => $it) {
                $out['items'][] = [
                    'role_key' => (string)$it['role_key'],
                    'uid' => (int)$it['uid'],
                    'mer_id' => 0,
                    'name' => (string)($it['name'] ?? ''),
                    'ratio' => (float)$it['ratio'],
                    'cents' => (int)$it['cents'],
                    'bind_mode' => (string)($modes[$i] ?? ''),
                ];
            }
            $out['merchant_cents'] = (int)$res['merchant_cents'];
            $out['platform_cents'] = (int)$res['platform_cents'];
        }
        return $out;
    }

    /** 设置行目标名（target_name；无则回退 user.nickname） */
    private function assignTargetNames(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            $id = (int)($r['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        if (!$ids) {
            return [];
        }
        try {
            $names = Db::name(ProfitAssignRepository::T_ASSIGN)->whereIn('id', $ids)->column('target_name', 'id');
            return is_array($names) ? $names : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function userDisplayName(int $uid): string
    {
        if ($uid <= 0) {
            return '';
        }
        try {
            $name = trim((string)Db::name('user')->where('uid', $uid)->value('nickname'));
            if ($name !== '') {
                return $name;
            }
        } catch (\Throwable $e) {
            // 用户表不可用：回落默认名
        }
        return '用户' . $uid;
    }

    private function merchantNames(array $ids): array
    {
        $ids = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            return [];
        }
        try {
            $names = Db::name('merchant')->whereIn('mer_id', $ids)->column('mer_name', 'mer_id');
            return is_array($names) ? $names : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 每 100 元基数的各段金额（展示/对账用；按同一规则重放） */
    private function grossPer100(string $profitLine, array $items, int $bindMerId, int $merId, float $gross): array
    {
        if ($gross <= 0) {
            return ['platform_fee' => 0.0, 'merchant_gross' => 0.0, 'items' => []];
        }
        $out = [];
        if ($profitLine === 'alliance') {
            $res = ProfitAssignRules::alliance(10000, $bindMerId, $merId);
            $dealCents = 0;
            foreach ((array)$res['items'] as $it) {
                $cents = (int)($it['cents'] ?? 0);
                $row = [
                    'role_key' => (string)($it['role_key'] ?? ''),
                    'mer_id' => (int)($it['mer_id'] ?? 0),
                    'ratio' => (float)($it['ratio'] ?? 0),
                    'cents' => $cents,
                    'amount' => ProfitLineRules::fromCents($cents),
                ];
                if ($row['role_key'] === 'deal_merchant') {
                    $dealCents = $cents;
                }
                $out[] = $row;
            }
            return [
                'platform_fee' => ProfitLineRules::fromCents((int)$res['platform_cents']),
                'merchant_gross' => ProfitLineRules::fromCents($dealCents),
                'items' => $out,
            ];
        }
        $settings = [];
        foreach ($items as $it) {
            $settings[] = [
                'role_key' => (string)$it['role_key'],
                'uid' => (int)$it['uid'],
                'name' => (string)($it['name'] ?? ''),
                'ratio' => (float)$it['ratio'],
            ];
        }
        $res = ProfitAssignRules::natural(10000, $settings);
        foreach ((array)$res['items'] as $it) {
            $cents = (int)($it['cents'] ?? 0);
            $out[] = [
                'role_key' => (string)($it['role_key'] ?? ''),
                'uid' => (int)($it['uid'] ?? 0),
                'ratio' => (float)($it['ratio'] ?? 0),
                'cents' => $cents,
                'amount' => ProfitLineRules::fromCents($cents),
            ];
        }
        return [
            'platform_fee' => ProfitLineRules::fromCents((int)$res['platform_cents']),
            'merchant_gross' => ProfitLineRules::fromCents((int)$res['merchant_cents']),
            'items' => $out,
        ];
    }

    /**
     * rate_snapshot_json（varchar(512)）：{profit_line, platform_rate, mid_pool_rate, merchant_rate, items, degraded}
     * 行数极多超列宽时从尾部裁剪 items 并标 truncated_items（完整明细仍在 distribute_json）。
     */
    private function buildRateSnapshot(string $profitLine, float $platformRate, float $merchantRate, array $items, array $degraded): string
    {
        $itemsOut = [];
        foreach ($items as $it) {
            $itemsOut[] = [
                'role_key' => (string)$it['role_key'],
                'uid' => $profitLine === 'natural' ? (int)$it['uid'] : 0,
                'ratio' => round((float)$it['ratio'], 2),
                'bind_mode' => $profitLine === 'natural' ? (string)($it['bind_mode'] ?? '') : '',
            ];
        }
        $snap = [
            'profit_line' => $profitLine,
            'platform_rate' => round($platformRate, 2),
            'mid_pool_rate' => $profitLine === 'natural' ? ProfitAssignRules::MID_POOL_RATE : 0.0,
            'merchant_rate' => round($merchantRate, 2),
            'items' => $itemsOut,
            'degraded' => array_values($degraded),
        ];
        $json = json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        while (strlen((string)$json) > 8192 && count($snap['items']) > 0) {
            array_pop($snap['items']);
            $snap['truncated_items'] = true;
            $json = json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return (string)$json;
    }

    // ==================================================================
    // 结算
    // ==================================================================

    /**
     * 按订单ID结算并落快照（幂等）
     * @param array $opts gross_profit/cost_amount/cost_module_amount/is_test/order/force
     */
    public function settleOrder(int $orderId, array $opts = [], ?array $admin = null): array
    {
        if (!ProfitLineRules::cfg('v4_enabled', false) && empty($opts['force'])) {
            return [
                'status' => 'disabled',
                'order_id' => $orderId,
                'message' => '分润 V4.1 未启用（profit.v4_enabled=0），未执行任何计算/写入',
            ];
        }
        $order = $opts['order'] ?? $this->loadOrder($orderId);
        if (!$order) {
            throw ProfitLineException::fail('V4_NOT_FOUND', '订单不存在（order_id=' . $orderId . '）', 404);
        }
        $order['order_id'] = (int)($order['order_id'] ?? $orderId);
        return $this->settle($order, $opts);
    }

    /**
     * 按订单数组结算并落快照（幂等；biz_key='o:订单ID'）
     * @return array{created:bool,skipped:bool,order_id:int,snapshot?:array,existing?:array,source_text?:string,human?:string}
     */
    public function settle(array $order, array $opts = []): array
    {
        if (!ProfitLineRules::cfg('v4_enabled', false) && empty($opts['force'])) {
            return ['status' => 'disabled', 'created' => false, 'skipped' => true, 'message' => '分润 V4.1 未启用'];
        }
        $orderId = (int)($order['order_id'] ?? 0);
        if ($orderId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 order_id', 400, [], 'order_id');
        }
        $merId = (int)($order['mer_id'] ?? 0);
        if ($merId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '订单缺少 mer_id', 400, [], 'mer_id');
        }
        // 可选灰度白名单（profit.v4_merchant_whitelist；空/缺省=全部走 V4；非空时未命中→out_of_scope 由监听回落 V2/旧链路）
        $whitelist = (array)ProfitLineRules::cfg('merchant_whitelist', []);
        if ($whitelist && !in_array($merId, array_map('intval', $whitelist), true) && empty($opts['force'])) {
            return ['status' => 'out_of_scope', 'created' => false, 'skipped' => true, 'order_id' => $orderId, 'mer_id' => $merId];
        }

        // ---- P0（T2，2026-12-20）：比例版本快照 + 成本口径（运费/打包/退款）+ 尾差归平台 ----
        // 开关 profit.p0_rate_snapshot_enabled=1 且 plan.mode='new' 时由 P0 路径接管本单；
        // 返回 mode_not_p0（旧规则商户）→ 继续下方 V4.1 两线逻辑（开关关闭时本段不生效）。
        // 开关打开后 P0 抛错必须显性失败：绝不静默落回 V4.1 口径。
        try {
            /** @var ProfitP0OrderSettle $p0 */
            $p0 = app()->make(ProfitP0OrderSettle::class);
            if ($p0->enabled()) {
                $p0Result = $p0->settle($order, $opts);
                if ((string)($p0Result['status'] ?? '') !== 'mode_not_p0') {
                    return $p0Result;
                }
            }
        } catch (ProfitLineException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \think\facade\Log::warning('msd profit p0 settle fail: order=' . $orderId . ' err=' . $e->getMessage());
            throw $e;
        }
        $bizKey = 'o:' . $orderId;
        // 幂等：已有快照直接返回（不可变）
        $exist = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('biz_key', $bizKey)->find();
        if ($exist) {
            return [
                'created' => false,
                'skipped' => true,
                'order_id' => $orderId,
                'existing' => $this->normalizeSnapshot($exist),
                'source_text' => ProfitLineRules::sourceInfo($exist)['text'],
            ];
        }

        $now = $this->now();
        $isTest = $this->isTestOrder($order, $opts);

        // ---- 分润基数：订单商品实付（pay_price − pay_postage）− 供货价快照（cost_amount）----
        // 不扣运费、不扣打包成本（cost_module_amount 仅记录在快照）；opts.gross_profit 传入时以传入值为基数
        $settleAmount = round((float)($order['pay_price'] ?? 0) - (float)($order['pay_postage'] ?? 0), 2);
        $costModule = round((float)($opts['cost_module_amount'] ?? 0), 2);
        if (isset($opts['gross_profit']) && $opts['gross_profit'] !== null && $opts['gross_profit'] !== '') {
            $gross = round((float)$opts['gross_profit'], 2);
            $costAmount = isset($opts['cost_amount']) && $opts['cost_amount'] !== null && $opts['cost_amount'] !== ''
                ? round((float)$opts['cost_amount'], 2)
                : round($settleAmount - $gross, 2);
        } else {
            $costAmount = isset($opts['cost_amount']) && $opts['cost_amount'] !== null && $opts['cost_amount'] !== ''
                ? round((float)$opts['cost_amount'], 2)
                : round((float)($order['cost'] ?? 0), 2);
            $gross = round($settleAmount - $costAmount, 2);
        }

        // ---- 两线归属判定（联盟内单 / 自然单）----
        $resolved = $this->resolveProfitLine($order, $gross);
        $profitLine = (string)$resolved['line'] === 'alliance' ? 'alliance' : 'natural';
        $bindMerId = $profitLine === 'alliance' ? (int)$resolved['bind_mer_id'] : 0;
        $degraded = array_values(array_unique(array_map('strval', (array)$resolved['degraded'])));
        $items = (array)$resolved['items'];
        $platformCents = (int)$resolved['platform_cents'];
        $merchantCents = (int)$resolved['merchant_cents'];
        $platformRate = round((float)$resolved['platform_rate'], 2);
        $merchantRate = round((float)$resolved['merchant_rate'], 2);
        $attr = $this->resolveAttribution($order);

        // ---- 金额（整数分；G<=0 → 原有 negative_profit pending 分支：不分润）----
        $pending = 0;
        $pendingReason = '';
        if ($gross <= 0) {
            $pending = 1;
            $pendingReason = 'negative_profit';
            $platformCents = 0;
            $merchantCents = ProfitLineRules::toCents($gross);
            $items = [];
            // S3-4：负毛利快照 rate 与金额一致（平台 0% / 商户承担 100% 负额，不再沿用 90/10 或 40/10）
            $platformRate = 0.0;
            $merchantRate = 100.0;
        }
        $pFee = ProfitLineRules::fromCents($platformCents);
        $mGross = ProfitLineRules::fromCents($merchantCents);

        // ---- distribute_json（两线新结构）----
        $distItems = [];
        foreach ($items as $it) {
            $rowItem = ['role_key' => (string)$it['role_key']];
            if ($profitLine === 'natural') {
                $rowItem['uid'] = (int)$it['uid'];
            } else {
                $rowItem['mer_id'] = (int)$it['mer_id'];
            }
            $rowItem['name'] = (string)($it['name'] ?? '');
            $rowItem['ratio'] = round((float)$it['ratio'], 2);
            $rowItem['cents'] = (int)$it['cents'];
            $rowItem['amount'] = ProfitLineRules::fromCents((int)$it['cents']);
            if ($profitLine === 'natural') {
                $rowItem['bind_mode'] = (string)($it['bind_mode'] ?? '');
            }
            $distItems[] = $rowItem;
        }
        $distribute = [
            'calc_version' => self::CALC_VERSION,
            'profit_line' => $profitLine,
            'items' => $distItems,
            'platform' => ['rate' => $platformRate, 'cents' => $platformCents, 'amount' => $pFee],
            'merchant' => ['rate' => $merchantRate, 'cents' => $merchantCents, 'amount' => $mGross],
            'gross_per_100' => $this->grossPer100($profitLine, $items, $bindMerId, $merId, $gross),
            'degraded' => $degraded,
        ];
        $rateSnapshotJson = $this->buildRateSnapshot($profitLine, $platformRate, $merchantRate, $items, $degraded);

        // ---- 来源文案（列表/对账展示）----
        $lineText = $profitLine === 'alliance' ? '联盟内单' : '自然单';
        $sourceInfo = ['type' => $profitLine, 'text' => $lineText];
        $human = $lineText . '：基数 ' . ProfitLineRules::moneyText($gross) . '；平台分润佣金 ' . ProfitLineRules::rateText($platformRate)
            . '% = ' . ProfitLineRules::moneyText($pFee) . '；商户毛利 ' . ProfitLineRules::rateText($merchantRate)
            . '% = ' . ProfitLineRules::moneyText($mGross);
        if ($distItems) {
            $parts = [];
            foreach ($distItems as $di) {
                $who = $profitLine === 'alliance'
                    ? ('商户#' . (int)$di['mer_id'])
                    : ((string)$di['name'] !== '' ? (string)$di['name'] : ('用户' . (int)$di['uid']));
                $parts[] = $who . ' ' . ProfitLineRules::rateText($di['ratio']) . '% = ' . ProfitLineRules::moneyText($di['amount']);
            }
            $human .= '；' . implode('；', $parts);
        }
        if ($degraded) {
            $human .= '（降级：' . implode(',', $degraded) . '）';
        }

        $ruleSnapshot = [
            'calc_version' => self::CALC_VERSION,
            'profit_line' => $profitLine,
            'profit_v4_enabled' => true,
            'settle_amount' => $settleAmount,
            'bind_mer_id' => $bindMerId,
            'attribution' => ['uid' => (int)$attr['uid'], 'source' => (string)$attr['source']],
            'degraded' => $degraded,
            'items' => $distItems,
            'pending_verify' => ['flag' => $pending, 'reason' => $pendingReason],
            'gross' => [
                'settle_amount' => $settleAmount,
                'cost_amount' => $costAmount,
                'cost_module_amount' => $costModule,
                'gross_profit' => $gross,
            ],
            'is_test' => $isTest,
            'test_order_ids' => $this->testOrderIds(),
            'settled_at' => $now,
        ];
        $hash = md5(json_encode([
            'order_id' => $orderId, 'mer_id' => $merId, 'calc_version' => self::CALC_VERSION,
            'profit_line' => $profitLine, 'bind_mer_id' => $bindMerId,
            'p' => $platformRate, 'm' => $merchantRate,
            'pc' => $platformCents, 'mc' => $merchantCents,
            'items' => array_map(function ($it) {
                return [$it['role_key'], isset($it['uid']) ? (int)$it['uid'] : 0, isset($it['mer_id']) ? (int)$it['mer_id'] : 0, (int)$it['cents']];
            }, $distItems),
            'g' => $gross, 'pending' => $pending, 'reason' => $pendingReason,
            'degraded' => $degraded, 'is_test' => $isTest ? 1 : 0,
        ], JSON_UNESCAPED_UNICODE));

        $row = [
            'order_id' => $orderId,
            'group_order_id' => (int)($order['group_order_id'] ?? 0),
            'mer_id' => $merId,
            'buyer_uid' => (int)($order['uid'] ?? 0),
            'staff_uid' => 0,
            'settle_amount' => $settleAmount,
            'cost_amount' => $costAmount,
            'cost_module_amount' => $costModule,
            'profit_amount' => $gross,
            'distribute_json' => $this->repo->encodeJson($distribute),
            'rule_snapshot_json' => $this->repo->encodeJson($ruleSnapshot),
            'calc_version' => self::CALC_VERSION,
            'snapshot_hash' => $hash,
            'lines_json' => '',
            'merchant_amount' => $mGross,
            'rule_id' => 0,
            'rule_set_id' => 0,
            'rule_set_version' => 0,
            'status' => 1,
            'biz_key' => $bizKey,
            'rule_mode' => self::CALC_VERSION,
            'line_id' => 0,
            'line_status' => $profitLine,
            'distributor_uid' => 0,
            'distributor_name' => '',
            'platform_rate' => $platformRate,
            'distributor_rate' => 0.0,
            'merchant_rate' => $merchantRate,
            'platform_fee' => $pFee,
            'distributor_fee' => 0.0,
            'merchant_gross' => $mGross,
            'distributor_attr_source' => '',
            'pending_verify' => $pending,
            'pending_verify_reason' => $pendingReason,
            'pending_verify_handled' => 0,
            'pending_verify_handled_by' => 0,
            'pending_verify_handled_at' => null,
            'pending_verify_action' => '',
            'pending_verify_remark' => '',
            'is_test' => $isTest ? 1 : 0,
            'create_time' => $now,
            'update_time' => $now,
        ];
        if ($this->linesColumnsReady()) {
            $row['line_type'] = 1; // 旧列：新快照一律 1（线别以 profit_line 为准）
            $row['external_bind_id'] = null;
            $row['profit_line'] = $profitLine;
            $row['rate_snapshot_json'] = $rateSnapshotJson;
            $row['bind_mer_id'] = $bindMerId;
            $row['attrib_mer_id'] = $bindMerId;
            $row['bind_rate'] = $profitLine === 'alliance' ? ProfitAssignRules::ALLIANCE_BIND_RATE : 0.0;
            $row['deal_rate'] = $profitLine === 'alliance' ? ProfitAssignRules::ALLIANCE_DEAL_RATE : 0.0;
            // 单型：1 散客（自然单）/ 2 自店（联盟自店）/ 3 联盟跨店
            if ($profitLine === 'alliance') {
                $row['split_type'] = $bindMerId === $merId ? 2 : 3;
            } else {
                $row['split_type'] = 1;
            }
            $row['degraded_reason'] = $degraded ? implode(',', $degraded) : '';
        }

        // 只算不写库（演练/对拍/命令 --order 不带 --apply）
        if (!empty($opts['dry_run'])) {
            return [
                'created' => false,
                'skipped' => false,
                'dry_run' => true,
                'order_id' => $orderId,
                'snapshot' => $this->normalizeSnapshot(array_merge(['id' => 0], $row)),
                'source_text' => $sourceInfo['text'],
                'human' => $human,
                'is_test' => $isTest,
            ];
        }

        try {
            $id = (int)Db::name(ProfitLineRepository::ORDER_PROFIT)->insertGetId($row);
        } catch (\Throwable $e) {
            if (ProfitLineRules::isDuplicateKey($e)) {
                $existRow = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('biz_key', $bizKey)->find();
                if ($existRow) {
                    return [
                        'created' => false,
                        'skipped' => true,
                        'order_id' => $orderId,
                        'existing' => $this->normalizeSnapshot($existRow),
                        'source_text' => ProfitLineRules::sourceInfo($existRow)['text'],
                    ];
                }
            }
            throw $e;
        }
        $inserted = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('id', $id)->find();
        return [
            'created' => true,
            'skipped' => false,
            'order_id' => $orderId,
            'profit_id' => $id,
            'snapshot' => $this->normalizeSnapshot($inserted),
            'source_text' => $sourceInfo['text'],
            'human' => $human,
            'is_test' => $isTest,
        ];
    }

    /** 快照行归一化（供结算返回/账单/职人端复用） */
    public function normalizeSnapshot(array $row): array
    {
        $source = ProfitLineRules::sourceInfo($row);
        $profitLine = (string)($row['profit_line'] ?? '');
        $isLines = $profitLine === 'alliance' || $profitLine === 'natural';
        $lineTypeNum = (int)($row['line_type'] ?? ProfitExternalRules::LINE_BRAND);
        if ($isLines) {
            $lineTypeNum = 1;
            $lineTypeText = $profitLine === 'alliance' ? '联盟内单' : '自然单';
        } else {
            $lineTypeNum = $lineTypeNum === ProfitExternalRules::LINE_EXTERNAL ? ProfitExternalRules::LINE_EXTERNAL : ProfitExternalRules::LINE_BRAND;
            $lineTypeText = ProfitExternalRules::LINE_TEXT[$lineTypeNum] ?? '';
        }
        if ($isLines) {
            $lineStatusText = $profitLine === 'alliance' ? '联盟内单' : '自然单';
        } else {
            // 两线口径（fix wave 2 · E1）：profit_line='' 的旧快照统一标「历史快照」
            $lineStatusText = '历史快照';
        }
        $distribute = $this->repo->decodeJson($row['distribute_json'] ?? '');
        $rateSnapshot = $this->repo->decodeJson($row['rate_snapshot_json'] ?? '');
        $degraded = [];
        if (isset($distribute['degraded']) && is_array($distribute['degraded'])) {
            $degraded = array_values(array_map('strval', $distribute['degraded']));
        }
        return [
            'profit_id' => (int)($row['id'] ?? 0),
            'order_id' => (int)$row['order_id'],
            'group_order_id' => (int)($row['group_order_id'] ?? 0),
            'mer_id' => (int)$row['mer_id'],
            'buyer_uid' => (int)($row['buyer_uid'] ?? 0),
            'settle_amount' => ProfitLineRules::money($row['settle_amount'] ?? 0),
            'cost_amount' => ProfitLineRules::money($row['cost_amount'] ?? 0),
            'cost_module_amount' => ProfitLineRules::money($row['cost_module_amount'] ?? 0),
            'profit_amount' => ProfitLineRules::money($row['profit_amount'] ?? 0),
            'rule_mode' => (string)($row['rule_mode'] ?? ''),
            'line_id' => (int)($row['line_id'] ?? 0),
            'line_status' => (string)($row['line_status'] ?? ''),
            'line_status_text' => $lineStatusText,
            'profit_line' => $profitLine,
            'bind_mer_id' => (int)($row['bind_mer_id'] ?? 0),
            'distributor_uid' => (int)($row['distributor_uid'] ?? 0),
            'distributor_name' => (string)($row['distributor_name'] ?? ''),
            'platform_rate' => ProfitLineRules::rateNum($row['platform_rate'] ?? 0),
            'distributor_rate' => ProfitLineRules::rateNum($row['distributor_rate'] ?? 0),
            'merchant_rate' => ProfitLineRules::rateNum($row['merchant_rate'] ?? 0),
            'platform_fee' => ProfitLineRules::money($row['platform_fee'] ?? 0),
            'distributor_fee' => ProfitLineRules::money($row['distributor_fee'] ?? 0),
            'merchant_gross' => ProfitLineRules::money($row['merchant_gross'] ?? 0),
            'merchant_amount' => ProfitLineRules::money($row['merchant_amount'] ?? 0),
            'distributor_attr_source' => (string)($row['distributor_attr_source'] ?? ''),
            'pending_verify' => (int)($row['pending_verify'] ?? 0),
            'pending_verify_reason' => (string)($row['pending_verify_reason'] ?? ''),
            'pending_verify_reason_text' => ProfitLineRules::PENDING_REASON_TEXT[$row['pending_verify_reason'] ?? ''] ?? '',
            'pending_verify_handled' => (int)($row['pending_verify_handled'] ?? 0),
            'pending_verify_handled_by' => (int)($row['pending_verify_handled_by'] ?? 0),
            'pending_verify_handled_at' => $row['pending_verify_handled_at'] ?? null,
            'pending_verify_action' => (string)($row['pending_verify_action'] ?? ''),
            'pending_verify_remark' => (string)($row['pending_verify_remark'] ?? ''),
            'is_test' => (int)($row['is_test'] ?? 0),
            'line_type' => $lineTypeNum,
            'line_type_text' => $lineTypeText,
            'external_bind_id' => (int)($row['external_bind_id'] ?? 0),
            'degraded' => $degraded,
            'distribute' => is_array($distribute) ? $distribute : [],
            'rate_snapshot' => is_array($rateSnapshot) ? $rateSnapshot : [],
            'status' => (int)($row['status'] ?? 1),
            'calc_version' => (string)($row['calc_version'] ?? ''),
            'snapshot_hash' => (string)($row['snapshot_hash'] ?? ''),
            'line_source_type' => $source['type'],
            'line_source_text' => $source['text'],
            'create_time' => $row['create_time'] ?? null,
            'update_time' => $row['update_time'] ?? null,
        ];
    }

    /** 查看订单快照详情 */
    public function detail(int $orderId): array
    {
        $row = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('order_id', $orderId)->find();
        if (!$row) {
            throw ProfitLineException::fail('V4_NOT_FOUND', '暂无该订单分润快照', 404);
        }
        $snap = $this->normalizeSnapshot($row);
        $snap['distribute_json'] = $this->repo->decodeJson($row['distribute_json'] ?? '');
        $snap['rule_snapshot_json'] = $this->repo->decodeJson($row['rule_snapshot_json'] ?? '');
        return $snap;
    }

    /**
     * 组单支付成功：逐子单结算（对接 OrderProfitSettleListener；与 V2 settleGroupOrder 同形）
     * @return array{group_order_id:int,orders:array,errors:array}
     */
    public function settleGroupOrder(int $groupId): array
    {
        $ids = [];
        try {
            $ids = Db::name('store_order')->where('group_order_id', $groupId)->where('paid', 1)->column('order_id');
        } catch (\Throwable $e) {
            $ids = [];
        }
        $orders = [];
        $errors = [];
        $outOfScope = [];
        foreach ($ids as $oid) {
            $oid = (int)$oid;
            try {
                $r = $this->settleOrder($oid);
                if (($r['status'] ?? '') === 'out_of_scope') {
                    $outOfScope[] = $oid;
                } else {
                    $orders[$oid] = $r;
                }
            } catch (\Throwable $e) {
                $errors[] = ['order_id' => $oid, 'error' => $e->getMessage()];
            }
        }
        return ['group_order_id' => $groupId, 'orders' => $orders, 'errors' => $errors, 'out_of_scope_order_ids' => $outOfScope];
    }

    /** 状态摘要（命令 --status） */
    public function status(): array
    {
        $out = [
            'enabled' => (bool)ProfitLineRules::cfg('v4_enabled', false),
            'switch_key' => 'profit.v4_enabled',
            'calc_version' => self::CALC_VERSION,
            'test_order_ids' => $this->testOrderIds(),
            'plans' => ['legacy' => 0, 'new' => 0],
            'snapshots' => [
                'total' => 0, 'lines' => 0, 'alliance' => 0, 'natural' => 0,
                'v4' => 0, 'legacy' => 0, 'new' => 0, 'pending_verify' => 0, 'is_test' => 0,
            ],
        ];
        try {
            $out['plans']['new'] = Db::name(ProfitLineRepository::PLAN)->where('mode', 'new')->count();
            $out['plans']['legacy'] = Db::name('merchant')->where('is_del', 0)->count() - $out['plans']['new'];
            $out['snapshots']['total'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->count();
            if ($this->linesColumnsReady()) {
                $out['snapshots']['lines'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('calc_version', self::CALC_VERSION)->count();
                $out['snapshots']['alliance'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('profit_line', 'alliance')->count();
                $out['snapshots']['natural'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('profit_line', 'natural')->count();
            }
            $out['snapshots']['v4'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('calc_version', 'v4')->count();
            $out['snapshots']['legacy'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('rule_mode', 'legacy')->count();
            $out['snapshots']['new'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('rule_mode', 'new')->count();
            $out['snapshots']['pending_verify'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('pending_verify', 1)->where('pending_verify_handled', 0)->where('is_test', 0)->count();
            $out['snapshots']['is_test'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('is_test', 1)->count();
        } catch (\Throwable $e) {
            $out['error'] = $e->getMessage();
        }
        return $out;
    }
}
