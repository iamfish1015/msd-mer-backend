<?php
// +----------------------------------------------------------------------
// | V5.15 · 批量发货处理器（未部署）
// | 只做「逐条发货」的最小闭环（快递单号写入 + 状态 0→1 + 留痕）：
// |   · 订单必须存在、is_del=0、paid=1、属于当前商户（防越权）
// |   · 订单状态必须=0（待发货）；9/20 会明确失败，不静默跳过
// |   · 快递公司 + 单号来自批次公共参数或 CSV 行映射（tracking_map[id]）
// |   · 不在这里发通知：通知沿用现有 runDelivery 的通知链，由调用方在成功后
// |     触发（本期只保证状态与单据正确，通知 P2）。
// | 注意：本处理器不走 runDelivery（其内部含拆单/电子面单/订阅消息）；
// |       若需要完整能力，P2 可把本处理器替换为「调 runDelivery + 取回执」。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

class OrderShipHandler implements BatchHandlerInterface
{
    private DbExecutor $db;

    public function __construct(DbExecutor $db)
    {
        $this->db = $db;
    }

    public function type(): string
    {
        return 'batch_ship';
    }

    public function title(): string
    {
        return '批量发货';
    }

    public function cap(): int
    {
        return 200;
    }

    public function apply(int $id, array $payload, array $ctx): array
    {
        $deliveryName = trim((string)($payload['delivery_name'] ?? ''));
        $map = (array)($payload['tracking_map'] ?? []);
        $trackingNo = trim((string)($payload['tracking_no'] ?? ($map[$id] ?? '')));
        if ($deliveryName === '') {
            throw new BatchException('缺少快递公司（delivery_name）', 400, 'BATCH_DELIVERY_NAME');
        }

        $row = $this->db->one(
            'SELECT order_id, order_sn, mer_id, uid, paid, is_del, status, delivery_name, delivery_id '
            . 'FROM eb_store_order WHERE order_id = ? LIMIT 1',
            [$id]
        );
        if (!$row) {
            return ['ok' => false, 'reason' => '订单不存在', 'old_value' => ''];
        }
        $scope = (string)($ctx['scope'] ?? 'merchant');
        if ($scope === 'merchant' && (int)$row['mer_id'] !== (int)($ctx['mer_id'] ?? 0)) {
            return ['ok' => false, 'reason' => '无权操作该订单（不属于当前商户）', 'old_value' => ''];
        }
        $old = json_encode([
            'status' => (int)$row['status'],
            'delivery_name' => (string)($row['delivery_name'] ?? ''),
            'delivery_id' => (string)($row['delivery_id'] ?? ''),
        ], JSON_UNESCAPED_UNICODE);
        if ((int)$row['is_del'] === 1) {
            return ['ok' => false, 'reason' => '订单已删除', 'old_value' => $old];
        }
        if ((int)$row['paid'] !== 1) {
            return ['ok' => false, 'reason' => '订单未支付，不能发货', 'old_value' => $old];
        }
        $status = (int)$row['status'];
        if ($status !== 0) {
            $mapText = [1 => '待收货', 2 => '待评价', 3 => '已完成', 9 => '拼团中', 20 => '待接单', -1 => '已退款', 10 => '待付尾款', 11 => '尾款超时'];
            return ['ok' => false, 'reason' => '订单不是待发货状态（当前：' . ($mapText[$status] ?? ('状态' . $status)) . '）', 'old_value' => $old];
        }
        if ($trackingNo === '') {
            return ['ok' => false, 'reason' => '缺少快递单号', 'old_value' => $old];
        }

        $affected = $this->db->exec(
            'UPDATE eb_store_order SET status = 1, delivery_type = ?, delivery_name = ?, delivery_id = ?, logistics_updated_at = ? '
            . 'WHERE order_id = ? AND status = 0 AND paid = 1 AND is_del = 0',
            ['2', $deliveryName, $trackingNo, date('Y-m-d H:i:s'), $id]
        );
        if ($affected !== 1) {
            return ['ok' => false, 'reason' => '订单状态已变化（可能已发货），请刷新', 'old_value' => $old];
        }
        BatchAuditLog::record($this->db, $ctx, 'order_batch_ship', $id, (string)($row['order_sn'] ?? ''), [
            'delivery_name' => $deliveryName,
            'delivery_id' => $trackingNo,
            'status_before' => 0,
            'status_after' => 1,
            'job_id' => (int)($ctx['job_id'] ?? 0),
        ]);

        return ['ok' => true, 'reason' => '', 'old_value' => $old];
    }
}
