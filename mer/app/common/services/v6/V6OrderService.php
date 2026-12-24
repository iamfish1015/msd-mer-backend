<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 订单 BFF（列表 + 剩余发货时长）
// +----------------------------------------------------------------------
// | 口径：
// |   1) 金额含运费不含税（pay_price 含 pay_postage）；两位小数字符串
// |   2) 剩余时长复用已上线 LogisticsSupport::deliverySlotFrom/remainingFrom（与 /mer/meishida/logistics/orders 同源）
// |      → shift / cutoff_at / deadline_at / left_seconds / late_minutes，字段名与 V5.14 契约完全一致
// |   3) 测试单默认排除（三重规则，见 V6WorkbenchService）；include_test=1 仅超管可用
// |   4) PII：买家姓名脱敏（仅首字）、手机号 180****2018；
// |      [2026-12-19 B1] 配送员标识 delivery_id 库里是完整手机号，本列表与 /order/detail 统一脱敏
// |      （与 V6OrderDetailService::maskDeliveryId 同源，两处必须同步）。
// |   5) 缺数据 null + degraded[]
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\OrderSkuSnapshotService;
use app\common\services\meishida\logistics\LogisticsSupport;
use app\common\services\meishida\TestDataIsolationService;
use think\facade\Db;

class V6OrderService
{
    public const STATUS_TEXT = [
        -1 => '已退款',
        0 => '待发货',
        1 => '待收货',
        2 => '待评价',
        3 => '已完成',
        9 => '拼团中',
        10 => '待付尾款',
        11 => '尾款超时未付',
    ];

    public const DELIVERY_TYPE_TEXT = [
        '1' => '快递发货',
        '2' => '送货上门',
        '3' => '虚拟发货',
        '4' => '电子面单',
        '5' => '同城配送',
        '6' => '卡密自动发货',
    ];

    // ==================================================================
    // 平台端订单列表
    // ==================================================================
    public function platformList(array $params, bool $includeTest): array
    {
        [$page, $pageSize] = $params['page'];
        $degraded = [];

        $q = $this->baseQuery($includeTest);
        $this->applyFilters($q, $params);

        $total = (clone $q)->count();

        // 2026-12-22 B1：全量合计（筛选后全量，不是当前页）。必须在 page/order 之前算（clone 会带上分页）。
        $summary = null;
        if ((int)($params['with_sum'] ?? 1) !== 0) {
            try {
                $summary = $this->buildSummary($q);
            } catch (\Throwable $e) {
                $summary = null;
                $degraded[] = 'order.summary';
            }
        }

        [$sort, $dir] = $params['sort'];
        $rows = $q->field($this->fields())->order('o.' . $sort, $dir)->page($page, $pageSize)->select()->toArray();

        $merNames = $this->merNames(array_values(array_unique(array_map(static function ($r) {
            return (int)$r['mer_id'];
        }, $rows))));

        $list = $this->formatRows($rows, $merNames, $degraded);

        $extra = [
            'caliber' => $this->caliber($includeTest),
            'include_test' => $includeTest ? 1 : 0,
        ];
        if ($summary !== null) {
            $extra['summary'] = $summary;
        }

        return [
            'data' => V6Support::pageEnvelope($list, (int)$total, $page, $pageSize, $extra),
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    /**
     * 全量合计（与列表同一组 where，不带 limit）。
     * 口径：金额两位小数字符串；件数/单数整数。
     * 不做 0 兜底之外的花活——COALESCE 只把「没有任何行」变成 0（这是真实统计值，不是缺数据）。
     */
    private function buildSummary($q): array
    {
        $rows = (clone $q)->field(
            'COUNT(*) AS order_count,'
            . ' COALESCE(SUM(o.total_num), 0) AS total_num,'
            . ' COALESCE(SUM(o.total_price), 0) AS total_price,'
            . ' COALESCE(SUM(o.pay_price), 0) AS pay_price,'
            . ' COALESCE(SUM(o.pay_postage), 0) AS pay_postage'
        )->select()->toArray();
        $row = (is_array($rows) && isset($rows[0])) ? $rows[0] : null;
        if (!is_array($row)) {
            throw new \RuntimeException('order summary failed');
        }
        return [
            'order_count' => (int)($row['order_count'] ?? 0),
            'total_num' => (int)($row['total_num'] ?? 0),
            'total_price' => V6Support::moneyOrNull($row['total_price'] ?? null),
            'pay_price' => V6Support::moneyOrNull($row['pay_price'] ?? null),
            'pay_postage' => V6Support::moneyOrNull($row['pay_postage'] ?? null),
            'scope' => 'full',
            'note' => '筛选后全量合计（不受分页影响）',
        ];
    }

    // ==================================================================
    // 商户端订单列表（强制 mer_id）
    // ==================================================================
    public function merchantList(int $merId, array $params): array
    {
        [$page, $pageSize] = $params['page'];
        $degraded = [];

        $q = $this->baseQuery(false);
        $q->where('o.mer_id', $merId);
        $this->applyFilters($q, $params, true);

        $total = (clone $q)->count();

        // 2026-12-22 B1：商户端同样给全量合计（同一组 where，不带分页）
        $summary = null;
        if ((int)($params['with_sum'] ?? 1) !== 0) {
            try {
                $summary = $this->buildSummary($q);
            } catch (\Throwable $e) {
                $summary = null;
                $degraded[] = 'order.summary';
            }
        }

        [$sort, $dir] = $params['sort'];
        $rows = $q->field($this->fields())->order('o.' . $sort, $dir)->page($page, $pageSize)->select()->toArray();

        $list = $this->formatRows($rows, [], $degraded);
        // 商户端原先只有订单级汇总：补行级 items（规格名/售卖单位/包装规格，快照优先，历史订单回退）
        $list = $this->attachItems($list, $degraded);

        $extra = [
            'caliber' => $this->caliber(false),
            'mer_id' => $merId,
        ];
        if ($summary !== null) {
            $extra['summary'] = $summary;
        }

        return [
            'data' => V6Support::pageEnvelope($list, (int)$total, $page, $pageSize, $extra),
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    // ==================================================================
    // 查询基座
    // ==================================================================
    private function baseQuery(bool $includeTest)
    {
        $q = Db::name('store_order')->alias('o')->where('o.is_del', 0)->where('o.is_system_del', 0);
        if (!$includeTest) {
            TestDataIsolationService::excludeTestOrders($q, 'o.order_id');
            TestDataIsolationService::excludeTestMerchants($q, 'o.mer_id');
            $q->where('o.pay_price', '>', 0.01);
            $q->where(function ($sub) {
            $sub->whereRaw("(o.mark IS NULL OR o.mark NOT LIKE ?)", ['%支付测试%']);
            $sub->whereRaw("(o.admin_mark IS NULL OR o.admin_mark NOT LIKE ?)", ['%支付测试%']);
            $sub->whereRaw("(o.remark IS NULL OR o.remark NOT LIKE ?)", ['%支付测试%']);
            $sub->whereRaw("(o.real_name IS NULL OR o.real_name NOT LIKE ?)", ['%支付测试%']);
        });
        }
        return $q;
    }

    private function applyFilters($q, array $params, bool $merchant = false): void
    {
        // 2026-12-22 B1：多选 status[]（/v6/api/order/list）。与单值 status 互斥，多选优先。
        //   -2 / 0 两个特殊口径必须逐项保留（见下面单值分支的注释），否则「待发货」会把未付款单混进来。
        $statusList = $params['status_list'] ?? [];
        if (is_array($statusList) && $statusList) {
            $plain = [];
            $hasUnpaid = false;
            $hasShipPending = false;
            foreach ($statusList as $s) {
                $s = (int)$s;
                if ($s === -2) {
                    $hasUnpaid = true;
                } elseif ($s === 0) {
                    $hasShipPending = true;
                } else {
                    $plain[] = $s;
                }
            }
            $q->where(function ($sub) use ($hasUnpaid, $hasShipPending, $plain) {
                $first = true;
                if ($hasUnpaid) {
                    $sub->whereOr(function ($x) {
                        $x->where('o.paid', 0)->where('o.status', '<>', -1);
                    });
                    $first = false;
                }
                if ($hasShipPending) {
                    $sub->whereOr(function ($x) {
                        $x->where('o.status', 0)->where('o.paid', 1);
                    });
                    $first = false;
                }
                if ($plain) {
                    $sub->whereOr(function ($x) use ($plain) {
                        $x->whereIn('o.status', $plain);
                    });
                    $first = false;
                }
                if ($first) {
                    // 全是非法组合时给个恒假条件，避免退化成「不筛 = 全部」
                    $sub->whereRaw('1 = 0');
                }
            });
        } else {
            $status = $params['status'] ?? '';
            if ($status !== '' && $status !== null) {
                if ((string)$status === '-2') {
                    // -2 = 待付款（paid=0 未退款）
                    $q->where('o.paid', 0)->where('o.status', '<>', -1);
                } elseif ((string)$status === '0') {
                    // 0 = 待发货 = 已付款且未发货（口径补丁 2026-12-19 · G-DATA 契约 5）
                    // CRMEB 的 eb_store_order.status 在「从未付款」时也是 0（下单即 status=0，付款不写 status），
                    // 只按 status=0 筛会把「待付款」混进「待发货」：生产实证订单 553（paid=0，¥660）被算成待发货。
                    $q->where('o.status', 0)->where('o.paid', 1);
                } else {
                    $q->where('o.status', (int)$status);
                }
            }
        }

        // 2026-12-22 B1：支付方式多选 pay_type[]=1,2
        $payTypeList = $params['pay_type_list'] ?? [];
        if (is_array($payTypeList) && $payTypeList) {
            $q->whereIn('o.pay_type', array_map('intval', $payTypeList));
        }

        // 2026-12-22 B1：实付金额区间 pay_amount_min / pay_amount_max（口径 = pay_price，含运费）
        if (isset($params['pay_amount_min']) && $params['pay_amount_min'] !== null) {
            $q->where('o.pay_price', '>=', (float)$params['pay_amount_min']);
        }
        if (isset($params['pay_amount_max']) && $params['pay_amount_max'] !== null) {
            $q->where('o.pay_price', '<=', (float)$params['pay_amount_max']);
        }

        if (isset($params['paid']) && $params['paid'] !== '' && $params['paid'] !== null) {
            $q->where('o.paid', (int)$params['paid']);
        }
        if (!empty($params['mer_id']) && !$merchant) {
            $q->where('o.mer_id', (int)$params['mer_id']);
        }
        if (!empty($params['keyword'])) {
            $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], (string)$params['keyword']) . '%';
            $q->where(function ($sub) use ($kw) {
                $sub->whereLike('o.order_sn', $kw)->whereOr('o.user_phone', 'like', $kw)->whereOr('o.real_name', 'like', $kw);
            });
        }
        if (!empty($params['start_time'])) {
            $q->where('o.create_time', '>=', (string)$params['start_time']);
        }
        if (!empty($params['end_time'])) {
            $q->where('o.create_time', '<=', (string)$params['end_time']);
        }
        if (!empty($params['delivery_type'])) {
            $q->where('o.delivery_type', (string)$params['delivery_type']);
        }
        // 2026-12-23 B1：配送方式多选（商户「配送单」页 = delivery_type[]=2,5 这类）
        //   列是 varchar(32)，所以按**字符串**比较——用 int 会让 MySQL 把整列隐式转成数字，索引失效
        $dtList = array_values(array_unique(array_filter(array_map('intval', (array)($params['delivery_type_list'] ?? [])))));
        if ($dtList) {
            $q->whereIn('o.delivery_type', array_map('strval', $dtList));
        }
    }

    private function fields(): string
    {
        return 'o.order_id,o.order_sn,o.mer_id,o.uid,o.real_name,o.user_phone,o.total_num,o.total_price,o.total_postage,o.pay_price,o.pay_postage,o.paid,o.pay_time,o.pay_type,o.create_time,o.status,o.delivery_type,o.delivery_name,o.delivery_id,o.mark,o.admin_mark,o.remark,o.logistics_status,o.logistics_no,o.logistics_batch_no,o.msd_trade_stage,o.msd_quoted,o.refund_switch,o.is_del';
    }

    /**
     * 商户订单列表行级明细：每单追加 items[]（一次批量查完本页订单的商品行，空行不下发假数据）。
     * unit / box_spec 与买家/平台同一口径：订单快照 → 当前 SKU → 商品级。
     */
    private function attachItems(array $list, array &$degraded): array
    {
        if (!$list) return $list;
        $orderIds = [];
        $pos = [];
        foreach ($list as $i => $row) {
            $oid = (int)($row['order_id'] ?? 0);
            if ($oid > 0) {
                $orderIds[$oid] = true;
                $pos[$oid] = $i;
            }
        }
        foreach ($list as $i => $row) {
            $list[$i]['items'] = [];
        }
        if (!$orderIds) return $list;
        try {
            $rows = Db::name('store_order_product')->whereIn('order_id', array_keys($orderIds))
                ->field('order_product_id,order_id,product_id,product_num,product_sku,cart_info')
                ->order('order_product_id', 'asc')->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'order.items';
            return $list;
        }
        if (!$rows) return $list;
        $resolved = OrderSkuSnapshotService::resolveRows($rows);
        foreach ($rows as $k => $r) {
            $oid = (int)($r['order_id'] ?? 0);
            if (!isset($pos[$oid])) continue;
            $ci = json_decode((string)($r['cart_info'] ?? ''), true);
            $ci = is_array($ci) ? $ci : [];
            $prod = isset($ci['product']) && is_array($ci['product']) ? $ci['product'] : [];
            $attr = isset($ci['productAttr']) && is_array($ci['productAttr']) ? $ci['productAttr'] : [];
            $name = trim((string)($prod['store_name'] ?? ''));
            $image = trim((string)($prod['image'] ?? ($attr['image'] ?? '')));
            $sku = trim((string)($attr['sku'] ?? ''));
            $list[$pos[$oid]]['items'][] = [
                'order_product_id' => (int)($r['order_product_id'] ?? 0),
                'product_id' => (int)($r['product_id'] ?? 0),
                'store_name' => $name !== '' ? $name : null,
                'image' => $image !== '' ? $image : null,
                'sku' => $sku !== '' ? $sku : null,
                'unit' => (string)($resolved[$k]['unit'] ?? ''),
                'box_spec' => (string)($resolved[$k]['box_spec'] ?? ''),
                'product_num' => (int)($r['product_num'] ?? 0),
            ];
        }
        return $list;
    }

    // ==================================================================
    // 行格式化（含剩余时长 / 脱敏）
    // ==================================================================
    private function formatRows(array $rows, array $merNames, array &$degraded): array
    {
        if (!$rows) return [];
        $rules = null;
        try {
            $rules = LogisticsSupport::slotRules();
        } catch (\Throwable $e) {
            $degraded[] = 'order.remaining';
        }
        $nowTs = time();
        $list = [];
        foreach ($rows as $r) {
            $item = $this->formatRow($r, $merNames);
            if ($rules !== null) {
                try {
                    $slot = LogisticsSupport::deliverySlotFrom($rules, (string)($r['create_time'] ?? ''), $nowTs);
                    $rem = LogisticsSupport::remainingFrom($rules, (string)$slot['delivery_date'], (string)$slot['shift'], $nowTs);
                    $item['shift'] = $rem['shift'];
                    $item['delivery_date'] = $rem['delivery_date'];
                    $item['cutoff_at'] = $rem['cutoff_at'];
                    $item['deadline_at'] = $rem['deadline_at'];
                    $item['left_seconds'] = $rem['left_seconds'];
                    $item['late_minutes'] = $rem['late_minutes'];
                    $item['left_text'] = $rem['left_seconds'] >= 0
                        ? '剩余 ' . $this->durationText($rem['left_seconds'])
                        : '已超时 ' . $this->durationText(-$rem['left_seconds']);
                } catch (\Throwable $e) {
                    $item['left_seconds'] = null;
                    $item['deadline_at'] = null;
                    $degraded[] = 'order.remaining';
                }
            } else {
                $item['left_seconds'] = null;
                $item['deadline_at'] = null;
            }
            $list[] = $item;
        }
        return $list;
    }

    private function formatRow(array $r, array $merNames): array
    {
        $status = (int)$r['status'];
        $paid = (int)$r['paid'];
        $statusText = self::STATUS_TEXT[$status] ?? '未知';
        if ($paid === 0 && $status !== -1) {
            $statusText = '待付款';
            $statusCode = -2;
        } else {
            $statusCode = $status;
        }
        return [
            'order_id' => (int)$r['order_id'],
            'order_sn' => (string)$r['order_sn'],
            'mer_id' => (int)$r['mer_id'],
            'mer_name' => $merNames[(int)$r['mer_id']] ?? null,
            'buyer_name' => V6Support::maskName($r['real_name'] ?? ''),
            'buyer_phone' => V6Support::maskPhone($r['user_phone'] ?? ''),
            'total_num' => (int)($r['total_num'] ?? 0),
            'total_price' => V6Support::moneyOrNull($r['total_price'] ?? null),
            'pay_postage' => V6Support::moneyOrNull($r['pay_postage'] ?? null),
            'pay_price' => V6Support::moneyOrNull($r['pay_price'] ?? null),
            'paid' => $paid,
            'pay_time' => $r['pay_time'] ?: null,
            'pay_type' => (int)($r['pay_type'] ?? 0),
            'create_time' => (string)($r['create_time'] ?? ''),
            'status' => $statusCode,
            'status_text' => $statusText,
            'delivery_type' => (string)($r['delivery_type'] ?? ''),
            'delivery_type_text' => self::DELIVERY_TYPE_TEXT[(string)($r['delivery_type'] ?? '')] ?? null,
            'delivery_name' => (string)($r['delivery_name'] ?? '') ?: null,
            'delivery_id' => self::maskDeliveryId($r['delivery_id'] ?? ''),
            'delivery_phone' => self::maskDeliveryId($r['delivery_id'] ?? ''),
            'delivery_id_masked' => isset($r['delivery_id']) && trim((string)$r['delivery_id']) !== '' ? 1 : null,
            'delivery_mask_rule' => '配送员手机号 138****1234（完整号不经接口下发）',
            'logistics_status' => (string)($r['logistics_status'] ?? '') ?: null,
            'logistics_status_text' => $this->logisticsText((string)($r['logistics_status'] ?? '')),
            'logistics_no' => (string)($r['logistics_no'] ?? '') ?: null,
            'logistics_batch_no' => (string)($r['logistics_batch_no'] ?? '') ?: null,
            'msd_trade_stage' => (int)($r['msd_trade_stage'] ?? 0),
            'msd_quoted' => (int)($r['msd_quoted'] ?? 0),
            'remark' => (string)($r['mark'] ?? '') ?: null,
        ];
    }

    private function logisticsText(string $status): ?string
    {
        if ($status === '') return null;
        $map = LogisticsSupport::LOGISTICS_STATUS_TEXT;
        return $map[$status] ?? $status;
    }

    /**
     * [2026-12-19 B1] 配送员标识脱敏（与 V6OrderDetailService::maskDeliveryId 同源，两处必须同步）：
     *   · 内嵌 11 位手机号 → 前 3 后 4；纯数字（≥7 位，非手机号）→ 只留末 4 位；
     *   · 其他字符串 → 首字 + **** + 末字（≤2 字全遮）；空值返回 null。
     */
    public static function maskDeliveryId($v): ?string
    {
        $s = trim((string)$v);
        if ($s === '') {
            return null;
        }
        if (preg_match('/1[3-9]\d{9}/', $s, $m)) {
            $p = $m[0];
            return str_replace($p, substr($p, 0, 3) . '****' . substr($p, -4), $s);
        }
        if (preg_match('/^\d{7,}$/', $s)) {
            return '****' . substr($s, -4);
        }
        $len = function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
        if ($len <= 2) {
            return str_repeat('*', max(4, $len));
        }
        $first = function_exists('mb_substr') ? mb_substr($s, 0, 1, 'UTF-8') : substr($s, 0, 1);
        $last = function_exists('mb_substr') ? mb_substr($s, -1, 1, 'UTF-8') : substr($s, -1);
        return $first . '****' . $last;
    }

    private function durationText(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds < 60) return $seconds . ' 秒';
        if ($seconds < 3600) return (int)floor($seconds / 60) . ' 分钟';
        $h = (int)floor($seconds / 3600);
        $m = (int)floor(($seconds % 3600) / 60);
        return $h . ' 小时 ' . $m . ' 分';
    }

    private function merNames(array $merIds): array
    {
        $merIds = array_values(array_filter(array_unique(array_map('intval', $merIds))));
        if (!$merIds) return [];
        try {
            $rows = Db::name('merchant')->whereIn('mer_id', $merIds)->field('mer_id,mer_name')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['mer_id']] = (string)$r['mer_name'];
        }
        return $map;
    }

    private function caliber(bool $includeTest): array
    {
        return [
            'money' => '含运费不含税（pay_price 含 pay_postage）；两位小数字符串',
            'remaining' => '复用 LogisticsSupport::deliverySlotFrom/remainingFrom（Asia/Shanghai，与已上线订单列表同源）',
            'status' => '-2=待付款(paid=0)；0=待发货(paid=1)；其余沿用 eb_store_order.status',
            'test_orders' => $includeTest ? '本次已按 include_test=1 显示测试单（仅超管）' : '排除：配置测试单 + 测试商户(13/46) + pay_price<=0.01 + 备注含「支付测试」',
            'pii' => '买家姓名仅首字、手机号 3+4 脱敏；配送员标识 delivery_id/delivery_phone 同口径脱敏（完整号不下发）',
            'timezone' => V6Support::TZ,
            'missing' => 'null + degraded[]，禁止 0 兜底',
        ];
    }
}
