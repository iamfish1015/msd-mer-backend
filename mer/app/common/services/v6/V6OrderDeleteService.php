<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「订单删除」（软删除：is_system_del = 1）
// +----------------------------------------------------------------------
// | 路由：route/v6-order-delete.php
// |   POST /v6/api/order/delete        单个删除（_perm order.delete）
// |   POST /v6/api/order/delete/batch  批量删除（≤20，逐条结果；_perm order.delete）
// | 口径：
// |   1) 软删除：eb_store_order.is_system_del = 1，不物理 DELETE；
// |      删除后订单不再出现在平台/商户订单列表、详情与订单统计中（数据保留用于审计追溯）。
// |   2) 仅终态可删（与买家删单口径一致）：已完成（paid=1 且 status=3）、已退款（status=-1）、
// |      尾款超时未付（status=11）；待付款/待发货/待收货/售后中等进行中订单拒绝并说明原因。
// |   3) 有未完结售后工单（待审核 或 待退款/退款中）→ 拒绝。
// |   4) 幂等：V6WriteSupport::run；重复删除返回 409 ORDER_ALREADY_DELETED。
// |   5) 审计：每次删除写 eb_msd_operation_log（must=true，审计失败则回滚）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\AuditCodes;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;

class V6OrderDeleteService
{
    public const BATCH_MAX = 20;
    public const REASON_MAX = 200;

    /** 终态：已完成 / 已退款 / 尾款超时未付 */
    private const TERMINAL_STATUS = [-1, 11];

    /**
     * 单个删除。
     * @param array $params order_id / reason
     */
    public function delete(array $params, array $admin, int $adminId): array
    {
        $orderId = (int)($params['order_id'] ?? 0);
        if ($orderId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少订单 ID', ['field' => 'order_id']);
        }
        $reason = $this->cleanReason($params['reason'] ?? '');
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);

        $order = Db::name('store_order')->where('order_id', $orderId)->find();
        if (!$order) {
            throw new V6WriteException(404, 'ORDER_NOT_FOUND', '订单不存在', ['order_id' => $orderId]);
        }
        if ((int)($order['is_system_del'] ?? 0) === 1 || (int)($order['is_del'] ?? 0) === 1) {
            throw new V6WriteException(409, 'ORDER_ALREADY_DELETED', '该订单已删除或已取消，无需重复删除', ['order_id' => $orderId]);
        }
        $this->assertDeletable($order);

        $now = V6WriteSupport::now();
        $before = [];

        Db::transaction(function () use ($orderId, $reason, $adminId, $operator, $reqMeta, $now, &$before) {
            // 2026-12-27 评审修复：事务内加行锁重读并重新校验终态/售后，避免校验与更新之间订单状态变化（TOCTOU）
            $fresh = Db::name('store_order')->where('order_id', $orderId)->lock(true)->find();
            if (!$fresh) {
                throw new V6WriteException(404, 'ORDER_NOT_FOUND', '订单不存在', ['order_id' => $orderId]);
            }
            if ((int)($fresh['is_system_del'] ?? 0) === 1 || (int)($fresh['is_del'] ?? 0) === 1) {
                throw new V6WriteException(409, 'ORDER_ALREADY_DELETED', '该订单已删除或已取消，无需重复删除', ['order_id' => $orderId]);
            }
            $this->assertDeletable($fresh);
            $before = [
                'order_id' => $orderId,
                'order_sn' => (string)$fresh['order_sn'],
                'mer_id' => (int)$fresh['mer_id'],
                'uid' => (int)$fresh['uid'],
                'paid' => (int)$fresh['paid'],
                'status' => (int)$fresh['status'],
                'pay_price' => (string)$fresh['pay_price'],
                'is_system_del' => 0,
            ];
            $affected = Db::name('store_order')
                ->where('order_id', $orderId)
                ->where('is_system_del', 0)
                ->where('is_del', 0)
                ->update(['is_system_del' => 1]);
            if ($affected <= 0) {
                throw new V6WriteException(409, 'ORDER_ALREADY_DELETED', '该订单已删除或已取消，无需重复删除', ['order_id' => $orderId]);
            }

            $remark = '订单删除：' . $before['order_sn'] . '（' . $before['pay_price'] . ' 元，状态 ' . $before['status'] . '）';
            if ($reason !== '') {
                $remark .= '；原因：' . $reason;
            }
            V6WriteSupport::audit(
                AuditCodes::ORDER_DELETE,
                [
                    'target' => ['type' => 'order', 'id' => $orderId, 'sn' => $before['order_sn']],
                    'before' => $before,
                    'after' => ['is_system_del' => 1],
                    'merchant_id' => $before['mer_id'],
                    'remark' => V6WriteSupport::cut($remark, 200),
                ],
                array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                ['domain' => 'order', 'module' => 'order', 'action' => 'delete'],
                true
            );
        });

        return [
            'order_id' => $orderId,
            'order_sn' => $before['order_sn'],
            'mer_id' => $before['mer_id'],
            'is_system_del' => 1,
            'reason' => $reason,
            'deleted_at' => $now,
            'message' => '订单已删除',
        ];
    }

    /**
     * 批量删除（≤20，逐条结果；单条失败不影响其它条）。
     * @param array $params order_ids / ids / reason
     */
    public function deleteBatch(array $params, array $admin, int $adminId): array
    {
        $ids = $this->resolveIds($params);
        if (!$ids) {
            throw new V6WriteException(400, 'PARAM_INVALID', '请选择要删除的订单', ['field' => 'order_ids']);
        }
        if (count($ids) > self::BATCH_MAX) {
            throw new V6WriteException(400, 'PARAM_INVALID', '单次最多删除 ' . self::BATCH_MAX . ' 单', ['max' => self::BATCH_MAX, 'count' => count($ids)]);
        }
        $reason = $this->cleanReason($params['reason'] ?? '');
        $success = 0;
        $failed = 0;
        $results = [];
        foreach ($ids as $id) {
            try {
                $res = $this->delete(['order_id' => $id, 'reason' => $reason], $admin, $adminId);
                $success++;
                $results[] = ['order_id' => $id, 'ok' => true, 'code' => 'OK', 'message' => $res['message'], 'order_sn' => $res['order_sn']];
            } catch (V6WriteException $e) {
                $failed++;
                $results[] = ['order_id' => $id, 'ok' => false, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                // 2026-12-27 评审修复：非预期异常也按单条失败处理，不中止整批
                $failed++;
                $results[] = ['order_id' => $id, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
            }
        }
        return [
            'total' => count($ids),
            'success' => $success,
            'failed' => $failed,
            'results' => $results,
            'message' => '已删除 ' . $success . ' 单' . ($failed > 0 ? '，' . $failed . ' 单未删除' : ''),
        ];
    }

    /** 仅终态可删 + 无未完结售后 */
    private function assertDeletable(array $order): void
    {
        $orderId = (int)$order['order_id'];
        $paid = (int)($order['paid'] ?? 0);
        $status = (int)($order['status'] ?? 0);
        $terminal = ($paid === 1 && $status === 3) || in_array($status, self::TERMINAL_STATUS, true);
        if (!$terminal) {
            $label = $paid === 0 ? '待付款' : (V6OrderService::STATUS_TEXT[$status] ?? ('状态 ' . $status));
            throw new V6WriteException(
                409,
                'ORDER_NOT_DELETABLE',
                '该订单当前为「' . $label . '」，还在进行中，不能删除；只有已完成、已退款或已关闭的订单可以删除',
                ['order_id' => $orderId, 'paid' => $paid, 'status' => $status]
            );
        }
        try {
            $activeAfterSale = Db::name('meishida_after_sale')
                ->where('order_id', $orderId)
                ->where('is_del', 0)
                ->where(function ($q) {
                    $q->where('status', 1)->whereOr('refund_status', 'in', [0, 1]);
                })
                ->count();
        } catch (\Throwable $e) {
            // 删除是不可逆操作：售后状态查不到时 fail-closed，不冒险删
            throw new V6WriteException(500, 'CHECK_FAILED', '售后状态校验失败，请稍后重试');
        }
        if ($activeAfterSale > 0) {
            throw new V6WriteException(409, 'ORDER_HAS_AFTER_SALE', '该订单还有未完结的退款/售后工单，不能删除', ['order_id' => $orderId]);
        }
    }

    private function resolveIds(array $params): array
    {
        $raw = $params['order_ids'] ?? ($params['ids'] ?? []);
        if (!is_array($raw)) {
            $raw = array_filter(array_map('trim', explode(',', (string)$raw)), static function ($v) {
                return $v !== '';
            });
        }
        $out = [];
        foreach ($raw as $v) {
            $id = (int)$v;
            if ($id > 0) $out[$id] = true;
        }
        return array_keys($out);
    }

    private function cleanReason($raw): string
    {
        $s = trim((string)$raw);
        if ($s === '') return '';
        return V6WriteSupport::cut($s, self::REASON_MAX);
    }
}
