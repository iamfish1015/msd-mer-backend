<?php
// +----------------------------------------------------------------------
// | V5.15 · 商品审核批量处理器（未部署）
// | 规则对齐现有 /sys/meishida/product/audit/batch（逐条过同一闸门）：
// |   · 商品必须存在且 is_del=0
// |   · ext.audit_status 必须 =1（待审）；已通过/驳回/草稿 → 失败并给出原因
// |   · 通过：ext.audit_status=3 + audit_time，商品 status=1/is_show=1/mer_status=1/is_used=1
// |   · 每条独立执行；并发下用 audit_status=1 做 CAS，影响 0 行即失败
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

class ProductAuditHandler implements BatchHandlerInterface
{
    private DbExecutor $db;

    public function __construct(DbExecutor $db)
    {
        $this->db = $db;
    }

    public function type(): string
    {
        return 'product_audit';
    }

    public function title(): string
    {
        return '商品审核批量通过';
    }

    public function cap(): int
    {
        return 200;
    }

    public function apply(int $id, array $payload, array $ctx): array
    {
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
        if ($row['audit_status'] === null) {
            return ['ok' => false, 'reason' => '缺少商品扩展信息（未提交审核）', 'old_value' => ''];
        }
        $auditStatus = (int)$row['audit_status'];
        $old = json_encode([
            'audit_status' => $auditStatus,
            'status' => (int)$row['status'],
            'is_show' => (int)$row['is_show'],
        ], JSON_UNESCAPED_UNICODE);
        if ($auditStatus !== 1) {
            $map = [0 => '草稿', 2 => '已驳回', 3 => '已通过'];
            return ['ok' => false, 'reason' => '当前不是待审状态（' . ($map[$auditStatus] ?? ('状态' . $auditStatus)) . '）', 'old_value' => $old];
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transaction(function () use ($id, $now) {
            $affected = $this->db->exec(
                'UPDATE eb_meishida_product_ext SET audit_status = 3, audit_time = ?, reject_reason = ? '
                . 'WHERE product_id = ? AND audit_status = 1',
                [$now, '', $id]
            );
            if ($affected !== 1) {
                throw new BatchException('状态已被他人修改，请刷新后重试', 409, 'BATCH_CAS_MISS');
            }
            $this->db->exec(
                'UPDATE eb_store_product SET status = 1, is_show = 1, mer_status = 1, is_used = 1 WHERE product_id = ?',
                [$id]
            );
        });
        BatchAuditLog::record($this->db, $ctx, 'product_audit_approve', $id, (string)($row['store_name'] ?? ''), [
            'audit_status_before' => $auditStatus,
            'audit_status_after' => 3,
            'job_id' => (int)($ctx['job_id'] ?? 0),
        ]);

        return ['ok' => true, 'reason' => '', 'old_value' => $old];
    }
}
