<?php
// +----------------------------------------------------------------------
// | 每食达 V5.16 · 全局搜索 · 出参格式化
// | 每条结果统一 5 字段：id / title / subtitle / type / path
// | 状态字典与跳转地址都集中在本类（唯一真源）；页面未落地时 path 指向占位页。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class SearchFormatter
{
    /** 订单状态（eb_store_order.status） */
    const ORDER_STATUS = [
        -1 => '已退款',
        0  => '待发货',
        1  => '待收货',
        2  => '待评价',
        3  => '已完成',
        9  => '拼团中',
        10 => '待付尾款',
        11 => '尾款超时未付',
    ];

    /** 商品平台审核状态（eb_store_product.status） */
    const PRODUCT_STATUS = [
        0  => '审核中',
        1  => '已通过',
        -1 => '未通过',
        -2 => '已下架',
    ];

    /** 商户状态（eb_merchant.status） */
    const MERCHANT_STATUS = [
        0 => '已锁定',
        1 => '正常',
    ];

    /** 批次状态（eb_msd_logistics_batch.status） */
    const BATCH_STATUS = [
        'draft'      => '待分拣',
        'sorting'    => '分拣中',
        'assembled'  => '已集包',
        'handed'     => '已交接',
        'delivering' => '配送中',
        'done'       => '已完成',
        'exception'  => '异常',
    ];

    /** 批次档位（eb_msd_logistics_batch.session） */
    const BATCH_SESSION = [
        'morning' => '08:00档',
        'noon'    => '13:00档',
    ];

    /** 入驻申请状态（eb_meishida_beta_apply.status） */
    const APPLY_STATUS = [
        0 => '待处理',
        1 => '处理中',
        2 => '已完成',
    ];

    /**
     * 跳转地址模板（%s 为目标 id / sn）。
     * 本期真实工程只落地了工作台与商品列表，其余页面用 /soon/<key> 占位；
     * 页面落地后只改这里，不动前端、不动接口结构。
     */
    const PATHS = [
        'platform' => [
            'orders'    => '/v5/soon/order-detail?order_id=%s',
            'products'  => '/v5/product/list?product_id=%s',
            'merchants' => '/v5/soon/mer-list?mer_id=%s',
            'buyers'    => '/v5/soon/buyer-list?uid=%s',
            'batches'   => '/v5/soon/dlv-track?batch_no=%s',
            'applies'   => '/v5/soon/mer-audit?apply_id=%s',
        ],
        'merchant' => [
            'orders'   => '/m5/soon/m-orders?order_id=%s',
            'products' => '/m5/soon/m-goods?product_id=%s',
        ],
    ];

    /** 统一出参：5 字段 + 拼接后统一兜底脱敏 */
    public static function item(string $type, $id, string $title, string $subtitle, string $side, string $pathKey = ''): array
    {
        $tpl = self::PATHS[$side][$type] ?? '';
        $key = $pathKey !== '' ? $pathKey : (string)$id;
        return [
            'id'       => is_numeric($id) ? (int)$id : (string)$id,
            'title'    => SearchMasker::scrub($title),
            'subtitle' => SearchMasker::scrub($subtitle),
            'type'     => $type,
            'path'     => $tpl === '' ? '' : sprintf($tpl, rawurlencode($key)),
        ];
    }

    /** 订单：订单 wxo... · ¥3.51 · 待发货 */
    public static function order(array $r, string $side): array
    {
        $status = self::label(self::ORDER_STATUS, (int)($r['status'] ?? 0), '未知状态');
        if ((int)($r['paid'] ?? 0) === 0 && (int)($r['status'] ?? 0) === 0) {
            $status = '未支付';
        }
        $title = sprintf(
            '订单 %s · ¥%s · %s',
            (string)($r['order_sn'] ?? ''),
            number_format((float)($r['pay_price'] ?? 0), 2, '.', ''),
            $status
        );
        $subtitle = sprintf('商户 #%d · 下单 %s', (int)($r['mer_id'] ?? 0), (string)($r['create_time'] ?? ''));
        return self::item('orders', $r['order_id'] ?? 0, $title, $subtitle, $side);
    }

    /** 商品：商品 九壹食品 核桃包600g · ¥12.50 · 已通过 */
    public static function product(array $r, string $side): array
    {
        $status = self::label(self::PRODUCT_STATUS, (int)($r['status'] ?? 0), '未知状态');
        $title = sprintf(
            '商品 %s · ¥%s · %s',
            (string)($r['store_name'] ?? ''),
            number_format((float)($r['price'] ?? 0), 2, '.', ''),
            $status
        );
        $barCode = trim((string)($r['bar_code'] ?? ''));
        $subtitle = sprintf(
            '商户 #%d · 条码 %s',
            (int)($r['mer_id'] ?? 0),
            $barCode === '' ? '—' : $barCode
        );
        return self::item('products', $r['product_id'] ?? 0, $title, $subtitle, $side);
    }

    /** 商户：商户 每食达冻品直供 · 正常 */
    public static function merchant(array $r): array
    {
        $status = self::label(self::MERCHANT_STATUS, (int)($r['status'] ?? 0), '未知状态');
        $title = sprintf('商户 %s · %s', (string)($r['mer_name'] ?? ''), $status);
        $phone = SearchMasker::maskPhone($r['mer_phone'] ?? '');
        $subtitle = sprintf(
            '商户ID %d · 手机 %s · 入驻 %s',
            (int)($r['mer_id'] ?? 0),
            $phone === '' ? '未留' : $phone,
            (string)($r['create_time'] ?? '')
        );
        return self::item('merchants', $r['mer_id'] ?? 0, $title, $subtitle, 'platform');
    }

    /** 买家：买家 凡 · 手机 180****2018 */
    public static function buyer(array $r): array
    {
        $uid = (int)($r['uid'] ?? 0);
        $nickname = trim((string)($r['nickname'] ?? ''));
        $phone = SearchMasker::maskPhone($r['phone'] ?? '');
        $name = $nickname === '' ? 'UID ' . $uid : SearchMasker::scrub($nickname);
        $title = sprintf('买家 %s · 手机 %s', $name, $phone === '' ? '未绑' : $phone);
        $subtitle = sprintf('UID %d · 注册 %s', $uid, (string)($r['create_time'] ?? ''));
        return self::item('buyers', $uid, $title, $subtitle, 'platform');
    }

    /** 批次：批次 PB20261218M01 · 已交接 · 2026-12-18 08:00档 */
    public static function batch(array $r): array
    {
        $status = self::label(self::BATCH_STATUS, (string)($r['status'] ?? ''), '未知状态');
        $session = self::label(self::BATCH_SESSION, (string)($r['session'] ?? ''), (string)($r['session'] ?? ''));
        $title = sprintf(
            '批次 %s · %s · %s %s',
            (string)($r['batch_no'] ?? ''),
            $status,
            (string)($r['delivery_date'] ?? ''),
            $session
        );
        $subtitle = sprintf(
            '网点 %s · %d 单',
            (string)($r['station_name'] ?? '—'),
            (int)($r['order_count'] ?? 0)
        );
        return self::item('batches', $r['batch_id'] ?? 0, $title, $subtitle, 'platform', (string)($r['batch_no'] ?? ''));
    }

    /** 入驻申请：入驻申请 #72 · 南宁市经开区海纳百鲜水产经营部 · 已完成 */
    public static function apply(array $r): array
    {
        $status = self::label(self::APPLY_STATUS, (int)($r['status'] ?? 0), '未知状态');
        $title = sprintf(
            '入驻申请 #%d · %s · %s',
            (int)($r['id'] ?? 0),
            (string)($r['mer_name'] ?? ''),
            $status
        );
        $contact = SearchMasker::maskName($r['contact_name'] ?? '');
        $phone = SearchMasker::maskPhone($r['phone'] ?? '');
        $subtitle = sprintf(
            '联系人 %s · 手机 %s · 阶段 %d/3',
            $contact === '' ? '—' : $contact,
            $phone === '' ? '—' : $phone,
            (int)($r['apply_stage'] ?? 1)
        );
        return self::item('applies', $r['id'] ?? 0, $title, $subtitle, 'platform');
    }

    /** 按类型分发 */
    public static function make(string $type, array $row, string $side): array
    {
        switch ($type) {
            case 'orders':
                return self::order($row, $side);
            case 'products':
                return self::product($row, $side);
            case 'merchants':
                return self::merchant($row);
            case 'buyers':
                return self::buyer($row);
            case 'batches':
                return self::batch($row);
            case 'applies':
                return self::apply($row);
        }
        return self::item($type, 0, '', '', $side);
    }

    private static function label(array $map, $key, string $fallback): string
    {
        return array_key_exists($key, $map) ? $map[$key] : $fallback;
    }
}
