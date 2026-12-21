<?php
// +----------------------------------------------------------------------
// | V5.15 · 商品上下架批量处理器（未部署）
// | 规则对齐现有 /sys/meishida/product/manage/batch：
// |   · 商品存在且 is_del=0
// |   · 必须已通过审核（ext.audit_status=3）才允许上下架
// |   · op=show/hide；已经是目标状态 → 计成功但标记 unchanged（不重复写）
// |   · 并发用 is_show=旧值 CAS
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

class ProductShelfHandler implements BatchHandlerInterface
{
    private DbExecutor $db;

    public function __construct(DbExecutor $db)
    {
        $this->db = $db;
    }

    public function type(): string
    {
        return 'product_shelf';
    }

    public function title(): string
    {
        return '商品批量上下架';
    }

    public function cap(): int
    {
        return 200;
    }

    public function apply(int $id, array $payload, array $ctx): array
    {
        $op = strtolower(trim((string)($payload['op'] ?? '')));
        if ($op === 'on') $op = 'show';
        if ($op === 'off') $op = 'hide';
        if (!in_array($op, ['show', 'hide'], true)) {
            throw new BatchException('上下架动作不合法（op=show|hide）', 400, 'BATCH_OP');
        }
        $target = $op === 'show' ? 1 : 0;

        $row = $this->db->one(
            'SELECT p.product_id, p.store_name, p.is_del, p.status, p.is_show, e.audit_status '
            . 'FROM eb_store_product p LEFT JOIN eb_meishida_product_ext e ON e.product_id = p.product_id '
            . 'WHERE p.product_id = ? LIMIT 1',
            [$id]
        );
        if (!$row) {
            return ['ok' => false, 'reason' => '商品不存在', 'old_value' => ''];
        }
        if ((int)$row['is_del'] === 1) {
            return ['ok' => false, 'reason' => '商品已删除', 'old_value' => json_encode(['is_del' => 1], JSON_UNESCAPED_UNICODE)];
        }
        $auditStatus = (int)($row['audit_status'] ?? 0);
        $old = json_encode(['is_show' => (int)$row['is_show'], 'audit_status' => $auditStatus], JSON_UNESCAPED_UNICODE);
        if ($auditStatus !== 3) {
            return ['ok' => false, 'reason' => '商品未通过审核，不能上下架（当前审核状态 ' . $auditStatus . '）', 'old_value' => $old];
        }
        if ((int)$row['is_show'] === $target) {
            return ['ok' => true, 'reason' => '', 'old_value' => $old, 'skipped' => true];
        }

        $affected = $this->db->exec(
            'UPDATE eb_store_product SET is_show = ? WHERE product_id = ? AND is_show = ?',
            [$target, $id, (int)$row['is_show']]
        );
        if ($affected !== 1) {
            return ['ok' => false, 'reason' => '状态已被他人修改，请刷新后重试', 'old_value' => $old];
        }
        BatchAuditLog::record($this->db, $ctx, $target === 1 ? 'product_shelf_show' : 'product_shelf_hide', $id, (string)($row['store_name'] ?? ''), [
            'is_show_before' => (int)$row['is_show'],
            'is_show_after' => $target,
            'job_id' => (int)($ctx['job_id'] ?? 0),
        ]);

        return ['ok' => true, 'reason' => '', 'old_value' => $old, 'skipped' => false];
    }
}
