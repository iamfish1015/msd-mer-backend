<?php
// +----------------------------------------------------------------------
// | V5.15 · 待办指标注册表（唯一口径源，未部署）
// |
// | 每条指标同时给出：
// |   count_sql  —— summary 角标数
// |   list_sql   —— 点进去的列表 total（COUNT(DISTINCT 主键)）
// | 两者 WHERE 逐字一致，仅聚合方式不同；演练里分别执行并断言相等。
// |
// | 口径固定（详见 01-待办契约与口径.md）：
// |   · 时间范围：全部（all time），不做「今日/近 7 日」过滤
// |   · is_del：商品/订单/售后/入驻/异常全部排除 is_del=1；买家认证表无 is_del 列
// |   · 测试数据：入驻排除测试申请 id（默认 26/29，可配置）；订单/商户不额外排除
// |   · 售后：仅「待审核(1)」「退款失败(-1)」「待人工退款(0)」三类，已退款不计
// |   · 待发货：沿用后台列表 status=0 的桶（0/9/20）；批量发货只接受 status=0
// |   · 客服未读：按 mer_id+uid 聚合成会话，SUM(service_unread)>0 计 1 个会话
// |   · severity：critical=资损/超时风险；high=阻塞履约；medium=常规审核；low=提醒
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

class TodoMetricRegistry
{
    public const SCOPE_PLATFORM = 'platform';
    public const SCOPE_MERCHANT = 'merchant';

    /**
     * @return array<int,array<string,mixed>>
     */
    public function items(string $scope, TodoConfig $cfg, int $merId = 0): array
    {
        if ($scope === self::SCOPE_MERCHANT) {
            return $this->merchantItems($cfg, $merId);
        }
        return $this->platformItems($cfg);
    }

    private function platformItems(TodoConfig $cfg): array
    {
        [$joinNotIn, $joinBind] = $cfg->notInClause('id', $cfg->joinExcludeIds);

        $items = [
            [
                'key' => 'product_pending',
                'title' => '商品待审',
                'severity' => 'medium',
                'path' => $cfg->adminBase . '/meishida/product-audit?status=1',
                'list_api' => '/sys/meishida/product/audit/lst?status=1',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND e.audit_status = 1',
                'list_sql' => 'SELECT COUNT(DISTINCT p.product_id) AS c FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND e.audit_status = 1',
                'updated_sql' => 'SELECT MAX(COALESCE(e.submit_time, e.audit_time, e.update_time, p.create_time)) AS t FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND e.audit_status = 1',
                'count_basis' => '全部待审（不限时间）；排除 is_del=1 商品；无 ext 行的历史商品不计',
            ],
            [
                'key' => 'product_rejected',
                'title' => '商品驳回待改',
                'severity' => 'low',
                'path' => $cfg->adminBase . '/meishida/product-audit?status=2',
                'list_api' => '/sys/meishida/product/audit/lst?status=2',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND e.audit_status = 2',
                'list_sql' => 'SELECT COUNT(DISTINCT p.product_id) AS c FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND e.audit_status = 2',
                'updated_sql' => 'SELECT MAX(COALESCE(e.audit_time, e.submit_time, e.update_time, p.create_time)) AS t FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND e.audit_status = 2',
                'count_basis' => '全部驳回待改（不限时间）；排除 is_del=1 商品',
            ],
            [
                'key' => 'join_pending',
                'title' => '入驻待审',
                'severity' => 'high',
                'path' => $cfg->adminBase . '/meishida/beta-apply?status=0',
                'list_api' => '/sys/meishida/beta-apply/lst?status=0',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_meishida_beta_apply WHERE is_del = 0 AND status = 0' . $joinNotIn,
                'list_sql' => 'SELECT COUNT(DISTINCT id) AS c FROM eb_meishida_beta_apply WHERE is_del = 0 AND status = 0' . $joinNotIn,
                'updated_sql' => 'SELECT MAX(COALESCE(submit_time, create_time)) AS t FROM eb_meishida_beta_apply WHERE is_del = 0 AND status = 0' . $joinNotIn,
                'bind_extra' => $joinBind,
                'count_basis' => 'status=0 待审核；排除 is_del=1；排除测试入驻申请（默认 26/29，可配置）；不含 status=3/4',
            ],
            [
                'key' => 'buyer_auth_pending',
                'title' => '买家认证待审',
                'severity' => 'medium',
                'path' => $cfg->adminBase . '/meishida/buyer-auth?status=0',
                'list_api' => '/sys/meishida/buyer-auth/lst?status=0',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_meishida_buyer_auth WHERE status = 0',
                'list_sql' => 'SELECT COUNT(DISTINCT id) AS c FROM eb_meishida_buyer_auth WHERE status = 0',
                'updated_sql' => 'SELECT MAX(COALESCE(update_time, create_time)) AS t FROM eb_meishida_buyer_auth WHERE status = 0',
                'count_basis' => 'status=0 待审核；该表无 is_del 列；不限时间',
            ],
            [
                'key' => 'after_sale_wait',
                'title' => '售后待审核',
                'severity' => 'high',
                'path' => $cfg->adminBase . '/meishida/after-sale?status=1',
                'list_api' => '/sys/meishida/after-sale/lst?status=1',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 1',
                'list_sql' => 'SELECT COUNT(DISTINCT id) AS c FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 1',
                'updated_sql' => 'SELECT FROM_UNIXTIME(MAX(create_time)) AS t FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 1',
                'count_basis' => 'status=1 待审核；排除 is_del=1；create_time 为 int 时间戳',
            ],
            [
                'key' => 'refund_retry',
                'title' => '退款失败待重试',
                'severity' => 'critical',
                'path' => $cfg->adminBase . '/meishida/after-sale?status=2&refund_status=-1',
                'list_api' => '/sys/meishida/after-sale/lst?status=2&refund_status=-1',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 2 AND refund_status = -1',
                'list_sql' => 'SELECT COUNT(DISTINCT id) AS c FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 2 AND refund_status = -1',
                'updated_sql' => 'SELECT FROM_UNIXTIME(MAX(create_time)) AS t FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 2 AND refund_status = -1',
                'count_basis' => '已同意但退款失败（status=2 AND refund_status=-1）；排除 is_del=1',
            ],
            [
                'key' => 'refund_manual',
                'title' => '待人工退款',
                'severity' => 'critical',
                'path' => $cfg->adminBase . '/meishida/after-sale?status=2&refund_status=0',
                'list_api' => '/sys/meishida/after-sale/lst?status=2&refund_status=0',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 2 AND refund_status = 0',
                'list_sql' => 'SELECT COUNT(DISTINCT id) AS c FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 2 AND refund_status = 0',
                'updated_sql' => 'SELECT FROM_UNIXTIME(MAX(create_time)) AS t FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 2 AND refund_status = 0',
                'count_basis' => '已同意但未发起/待人工退款（status=2 AND refund_status=0）；排除 is_del=1',
            ],
            [
                'key' => 'order_ship',
                'title' => '待发货订单',
                'severity' => 'high',
                'path' => $cfg->adminBase . '/order/list?status=0',
                'list_api' => '/sys/order/lst?status=0',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_store_order WHERE is_del = 0 AND paid = 1 AND status IN (0, 9, 20)',
                'list_sql' => 'SELECT COUNT(DISTINCT order_id) AS c FROM eb_store_order WHERE is_del = 0 AND paid = 1 AND status IN (0, 9, 20)',
                'updated_sql' => 'SELECT MAX(create_time) AS t FROM eb_store_order WHERE is_del = 0 AND paid = 1 AND status IN (0, 9, 20)',
                'count_basis' => '沿用后台列表 status=0 的桶（0/9/20）；paid=1；排除 is_del=1；批量发货只接受 status=0',
            ],
            [
                'key' => 'logistics_exception',
                'title' => '履约异常待处理',
                'severity' => 'critical',
                'path' => $cfg->adminBase . '/meishida/logistics?tab=exception&status=0',
                'list_api' => '/sys/meishida/logistics/exception/lst?status=0',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_msd_logistics_exception WHERE status = 0',
                'list_sql' => 'SELECT COUNT(DISTINCT exception_id) AS c FROM eb_msd_logistics_exception WHERE status = 0',
                'updated_sql' => 'SELECT MAX(COALESCE(reported_at, create_time)) AS t FROM eb_msd_logistics_exception WHERE status = 0',
                'count_basis' => 'status=0 待处置；不限时间',
            ],
            [
                'key' => 'kefu_unread',
                'title' => '客服未读会话',
                'severity' => 'medium',
                'path' => $cfg->adminBase . '/meishida/kefu?queue=platform&only_unread=1',
                'list_api' => '/sys/meishida/kefu/session/lst?queue=platform&only_unread=1',
                'count_sql' => 'SELECT COUNT(*) AS c FROM (SELECT mer_id, uid FROM eb_store_service_user WHERE mer_id = 0 GROUP BY mer_id, uid HAVING SUM(service_unread) > 0) t',
                'list_sql' => 'SELECT COUNT(*) AS c FROM (SELECT su.mer_id, su.uid FROM eb_store_service_user su WHERE su.mer_id = 0 GROUP BY su.mer_id, su.uid HAVING SUM(su.service_unread) > 0) t',
                'updated_sql' => 'SELECT MAX(last_time) AS t FROM eb_store_service_user WHERE mer_id = 0',
                'count_basis' => '平台队列（mer_id=0）按 mer_id+uid 聚合成会话；SUM(service_unread)>0 计 1；与 overview.platform_unread_sessions 同源',
            ],
        ];

        return $this->finalize($items, self::SCOPE_PLATFORM);
    }

    private function merchantItems(TodoConfig $cfg, int $merId): array
    {
        $items = [
            [
                'key' => 'order_ship',
                'title' => '待发货订单',
                'severity' => 'high',
                'path' => $cfg->merchantBase . '/order/list?status=0',
                'list_api' => '/mer/store/order/lst?status=0',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_store_order WHERE is_del = 0 AND paid = 1 AND status IN (0, 9, 20) AND mer_id = ?',
                'list_sql' => 'SELECT COUNT(DISTINCT order_id) AS c FROM eb_store_order WHERE is_del = 0 AND paid = 1 AND status IN (0, 9, 20) AND mer_id = ?',
                'updated_sql' => 'SELECT MAX(create_time) AS t FROM eb_store_order WHERE is_del = 0 AND paid = 1 AND status IN (0, 9, 20) AND mer_id = ?',
                'bind' => [$merId],
                'count_basis' => '本商户；沿用订单列表 status=0 的桶（0/9/20）；paid=1；排除 is_del=1',
            ],
            [
                'key' => 'after_sale_wait',
                'title' => '售后待处理',
                'severity' => 'high',
                'path' => $cfg->merchantBase . '/after-sale?status=1',
                'list_api' => '/mer/meishida/after-sale/lst?status=1',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 1 AND mer_id = ?',
                'list_sql' => 'SELECT COUNT(DISTINCT id) AS c FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 1 AND mer_id = ?',
                'updated_sql' => 'SELECT FROM_UNIXTIME(MAX(create_time)) AS t FROM eb_meishida_after_sale WHERE is_del = 0 AND status = 1 AND mer_id = ?',
                'bind' => [$merId],
                'count_basis' => '本商户 status=1 待审核；排除 is_del=1；create_time 为 int 时间戳',
            ],
            [
                'key' => 'product_pending',
                'title' => '商品待审',
                'severity' => 'medium',
                'path' => $cfg->merchantBase . '/product/list?audit_status=1',
                'list_api' => '/mer/meishida/product/manage/lst?audit_status=1',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND p.mer_id = ? AND e.audit_status = 1',
                'list_sql' => 'SELECT COUNT(DISTINCT p.product_id) AS c FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND p.mer_id = ? AND e.audit_status = 1',
                'updated_sql' => 'SELECT MAX(COALESCE(e.submit_time, e.update_time, p.create_time)) AS t FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND p.mer_id = ? AND e.audit_status = 1',
                'bind' => [$merId],
                'count_basis' => '本商户待审；排除 is_del=1 商品；无 ext 行不计',
            ],
            [
                'key' => 'product_rejected',
                'title' => '商品驳回待改',
                'severity' => 'medium',
                'path' => $cfg->merchantBase . '/product/list?audit_status=2',
                'list_api' => '/mer/meishida/product/manage/lst?audit_status=2',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND p.mer_id = ? AND e.audit_status = 2',
                'list_sql' => 'SELECT COUNT(DISTINCT p.product_id) AS c FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND p.mer_id = ? AND e.audit_status = 2',
                'updated_sql' => 'SELECT MAX(COALESCE(e.audit_time, e.update_time, p.create_time)) AS t FROM eb_store_product p INNER JOIN eb_meishida_product_ext e ON e.product_id = p.product_id WHERE p.is_del = 0 AND p.mer_id = ? AND e.audit_status = 2',
                'bind' => [$merId],
                'count_basis' => '本商户驳回待改；排除 is_del=1 商品',
            ],
            [
                'key' => 'logistics_exception',
                'title' => '履约异常待处理',
                'severity' => 'critical',
                'path' => $cfg->merchantBase . '/logistics?tab=exception&status=0',
                'list_api' => '/mer/meishida/logistics/exception/lst?status=0',
                'count_sql' => 'SELECT COUNT(*) AS c FROM eb_msd_logistics_exception e INNER JOIN eb_store_order o ON o.order_sn = e.order_sn WHERE e.status = 0 AND o.mer_id = ?',
                'list_sql' => 'SELECT COUNT(DISTINCT e.exception_id) AS c FROM eb_msd_logistics_exception e INNER JOIN eb_store_order o ON o.order_sn = e.order_sn WHERE e.status = 0 AND o.mer_id = ?',
                'updated_sql' => 'SELECT MAX(COALESCE(e.reported_at, e.create_time)) AS t FROM eb_msd_logistics_exception e INNER JOIN eb_store_order o ON o.order_sn = e.order_sn WHERE e.status = 0 AND o.mer_id = ?',
                'bind' => [$merId],
                'count_basis' => '本商户订单关联的异常；异常表无 mer_id，按 order_sn JOIN eb_store_order 取 mer_id',
            ],
            [
                'key' => 'kefu_unread',
                'title' => '客服未读会话',
                'severity' => 'medium',
                'path' => $cfg->merchantBase . '/kefu?only_unread=1',
                'list_api' => '/mer/meishida/kefu/session/lst?queue=merchant&mer_id=' . $merId . '&only_unread=1',
                'count_sql' => 'SELECT COUNT(*) AS c FROM (SELECT su.mer_id, su.uid FROM eb_store_service_user su INNER JOIN eb_merchant m ON m.mer_id = su.mer_id AND m.is_del = 0 WHERE su.mer_id = ? GROUP BY su.mer_id, su.uid HAVING SUM(su.service_unread) > 0) t',
                'list_sql' => 'SELECT COUNT(*) AS c FROM (SELECT su.mer_id, su.uid FROM eb_store_service_user su INNER JOIN eb_merchant m ON m.mer_id = su.mer_id AND m.is_del = 0 WHERE su.mer_id = ? GROUP BY su.mer_id, su.uid HAVING SUM(su.service_unread) > 0) t',
                'updated_sql' => 'SELECT MAX(su.last_time) AS t FROM eb_store_service_user su WHERE su.mer_id = ?',
                'bind' => [$merId],
                'count_basis' => '本商户有效商户会话（eb_merchant.is_del=0）；按 uid 聚合；SUM(service_unread)>0 计 1',
            ],
        ];

        return $this->finalize($items, self::SCOPE_MERCHANT);
    }

    /**
     * 补齐字段与绑定参数
     */
    private function finalize(array $items, string $scope): array
    {
        $now = date('Y-m-d H:i:s');
        $out = [];
        foreach ($items as $it) {
            $extra = (array)($it['bind_extra'] ?? []);
            $bind = array_merge((array)($it['bind'] ?? []), $extra);
            $out[] = [
                'key' => (string)$it['key'],
                'title' => (string)$it['title'],
                'scope' => $scope,
                'severity' => (string)$it['severity'],
                'path' => (string)$it['path'],
                'list_api' => (string)$it['list_api'],
                'count_sql' => (string)$it['count_sql'],
                'list_sql' => (string)$it['list_sql'],
                'updated_sql' => (string)($it['updated_sql'] ?? ''),
                'bind' => $bind,
                'count_basis' => (string)$it['count_basis'],
                'unit' => '条',
                'updated_at' => $now,
            ];
        }
        return $out;
    }
}
