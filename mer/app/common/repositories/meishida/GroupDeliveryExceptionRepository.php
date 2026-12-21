<?php
// +----------------------------------------------------------------------
// | 每食达 P3-3：到团配送异常/丢件（客服逐单协商，平台不自动兜底）
// | 24h 响应 / 72h 结论；证据与责任留档；赔付/索赔台账
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class GroupDeliveryExceptionRepository
{
    const TABLE = 'meishida_group_delivery_exception';
    const BATCH = 'meishida_group_delivery_batch';
    const BATCH_ORDER = 'meishida_group_delivery_batch_order';

    const TYPES = ['lost' => '丢件', 'damage' => '破损', 'delay' => '延误', 'reject' => '拒收', 'other' => '其他'];
    const STATUS_TEXT = [0 => '待响应', 1 => '协商中', 2 => '已结论', 3 => '已赔付', 4 => '已关闭'];
    const RESPONSIBILITY = ['postal' => '邮政', 'leader' => '团长', 'merchant' => '商户', 'platform' => '平台', 'unknown' => '待定'];

    public function report(int $uid, array $data, string $role = 'leader'): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $batchId = (int)($data['batch_id'] ?? 0);
        $batch = Db::name(self::BATCH)->where('batch_id', $batchId)->find();
        if (!$batch) throw new ValidateException('批次不存在');
        if ($role === 'leader' && (int)$batch['leader_uid'] !== $uid) {
            throw new ValidateException('无权上报该批次');
        }
        $type = (string)($data['type'] ?? 'other');
        if (!isset(self::TYPES[$type])) $type = 'other';
        $description = mb_substr(trim((string)($data['description'] ?? '')), 0, 500);
        if ($description === '') throw new ValidateException('请填写异常说明');
        $images = $data['images'] ?? [];
        if (is_string($images)) $images = array_filter(explode(',', $images));
        $images = array_values(array_filter(array_map('trim', (array)$images)));
        $orderId = (int)($data['group_order_id'] ?? 0);
        $orderSn = '';
        if ($orderId > 0) {
            $order = Db::name(self::BATCH_ORDER)->where('batch_id', $batchId)
                ->where('group_order_id', $orderId)->find();
            if (!$order) throw new ValidateException('该订单不在当前批次');
            $orderSn = (string)$order['order_sn'];
        }
        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name(self::TABLE)->insertGetId([
            'batch_id' => $batchId, 'group_order_id' => $orderId, 'order_sn' => $orderSn,
            'type' => $type, 'description' => $description,
            'images' => json_encode($images, JSON_UNESCAPED_UNICODE),
            'reporter_uid' => $uid, 'reporter_role' => $role,
            'responsibility' => 'unknown', 'status' => 0,
            'response_due' => date('Y-m-d H:i:s', strtotime('+24 hours')),
            'conclusion_due' => date('Y-m-d H:i:s', strtotime('+72 hours')),
            'remark' => mb_substr(trim((string)($data['remark'] ?? '')), 0, 255),
            'create_time' => $now, 'update_time' => $now,
        ]);
        return ['exception_id' => $id, 'status' => 0, 'status_text' => '待响应',
            'response_due' => date('Y-m-d H:i:s', strtotime('+24 hours')),
            'conclusion_due' => date('Y-m-d H:i:s', strtotime('+72 hours'))];
    }

    /** 团长/上报人：我的异常 */
    public function lst(int $uid, int $page, int $limit): array
    {
        $query = Db::name(self::TABLE)->alias('e')
            ->join('meishida_group_delivery_batch b', 'b.batch_id = e.batch_id')
            ->where(function ($q) use ($uid) {
                $q->where('e.reporter_uid', $uid)->whereOr('b.leader_uid', $uid);
            });
        $count = (int)(clone $query)->count();
        $rows = $query->field('e.*,b.batch_no,b.point_name,b.pickup_date')
            ->order('e.exception_id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$row) $row = $this->format($row);
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    /** 平台客服：异常列表 */
    public function adminList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::TABLE)->alias('e')
            ->leftJoin('meishida_group_delivery_batch b', 'b.batch_id = e.batch_id')
            ->leftJoin('user u', 'u.uid = e.reporter_uid');
        if (isset($where['status']) && $where['status'] !== '') $query->where('e.status', (int)$where['status']);
        if (!empty($where['type'])) $query->where('e.type', (string)$where['type']);
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $query->where(function ($q) use ($kw) {
                $q->whereLike('e.order_sn', $kw)->whereOr('e.description', 'like', $kw)
                    ->whereOr('b.batch_no', 'like', $kw)->whereOr('b.point_name', 'like', $kw);
            });
        }
        if (!empty($where['overdue'])) {
            $now = date('Y-m-d H:i:s');
            $query->where('e.status', '<', 2)->where('e.conclusion_due', '<', $now);
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('e.*,b.batch_no,b.point_name,b.pickup_date,u.nickname')
            ->order('e.status asc,e.exception_id desc')->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->format($row);
            $item['nickname'] = (string)($row['nickname'] ?? '');
            $list[] = $item;
        }
        return ['count' => $count, 'list' => $list];
    }

    public function detail(int $exceptionId, int $uid = 0): array
    {
        $row = Db::name(self::TABLE)->alias('e')
            ->leftJoin('meishida_group_delivery_batch b', 'b.batch_id = e.batch_id')
            ->field('e.*,b.batch_no,b.point_name,b.pickup_date,b.leader_uid')
            ->where('e.exception_id', $exceptionId)->find();
        if (!$row) throw new ValidateException('异常记录不存在');
        if ($uid > 0 && (int)$row['reporter_uid'] !== $uid && (int)$row['leader_uid'] !== $uid) {
            throw new ValidateException('无权查看该异常');
        }
        return $this->format($row);
    }

    /** 客服响应：待响应→协商中 */
    public function respond(int $exceptionId, int $adminUid, string $remark = ''): array
    {
        $row = Db::name(self::TABLE)->where('exception_id', $exceptionId)->find();
        if (!$row) throw new ValidateException('异常记录不存在');
        if ((int)$row['status'] >= 2) throw new ValidateException('该异常已有结论');
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('exception_id', $exceptionId)->update([
            'status' => 1, 'assigned_uid' => $adminUid,
            'responded_at' => $now,
            'remark' => mb_substr($remark, 0, 255),
            'update_time' => $now,
        ]);
        return ['exception_id' => $exceptionId, 'status' => 1, 'status_text' => '协商中'];
    }

    /** 客服结论：责任划分 + 赔付/索赔金额（平台不自动兜底） */
    public function conclude(int $exceptionId, array $data, int $adminUid): array
    {
        $row = Db::name(self::TABLE)->where('exception_id', $exceptionId)->find();
        if (!$row) throw new ValidateException('异常记录不存在');
        if ((int)$row['status'] >= 2) throw new ValidateException('该异常已有结论');
        $status = (int)($data['status'] ?? 2);
        if (!in_array($status, [2, 3, 4], true)) throw new ValidateException('结论状态无效');
        $responsibility = (string)($data['responsibility'] ?? 'unknown');
        if (!isset(self::RESPONSIBILITY[$responsibility])) $responsibility = 'unknown';
        $result = mb_substr(trim((string)($data['result'] ?? '')), 0, 500);
        if ($result === '') throw new ValidateException('请填写处理结论');
        $compensation = round((float)($data['compensation_amount'] ?? 0), 2);
        $claim = round((float)($data['claim_amount'] ?? 0), 2);
        if ($compensation < 0 || $claim < 0) throw new ValidateException('金额不能为负');
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('exception_id', $exceptionId)->update([
            'status' => $status, 'responsibility' => $responsibility,
            'compensation_amount' => $compensation, 'claim_amount' => $claim,
            'result' => $result, 'assigned_uid' => $adminUid,
            'responded_at' => $row['responded_at'] ?: $now,
            'concluded_at' => $now, 'update_time' => $now,
        ]);
        return ['exception_id' => $exceptionId, 'status' => $status,
            'status_text' => self::STATUS_TEXT[$status], 'responsibility' => $responsibility,
            'compensation_amount' => $compensation, 'claim_amount' => $claim];
    }

    public function stats(): array
    {
        $now = date('Y-m-d H:i:s');
        return [
            'pending' => (int)Db::name(self::TABLE)->where('status', 0)->count(),
            'processing' => (int)Db::name(self::TABLE)->where('status', 1)->count(),
            'response_overdue' => (int)Db::name(self::TABLE)->where('status', 0)
                ->where('response_due', '<', $now)->count(),
            'conclusion_overdue' => (int)Db::name(self::TABLE)->where('status', '<', 2)
                ->where('conclusion_due', '<', $now)->count(),
        ];
    }

    private function format(array $row): array
    {
        $status = (int)($row['status'] ?? 0);
        $type = (string)($row['type'] ?? 'other');
        $resp = (string)($row['responsibility'] ?? 'unknown');
        $now = time();
        $responseDue = (string)($row['response_due'] ?? '');
        $conclusionDue = (string)($row['conclusion_due'] ?? '');
        $responseOverdue = $status === 0 && $responseDue !== '' && strtotime($responseDue) < $now;
        $conclusionOverdue = $status < 2 && $conclusionDue !== '' && strtotime($conclusionDue) < $now;
        return [
            'exception_id' => (int)$row['exception_id'],
            'batch_id' => (int)$row['batch_id'],
            'batch_no' => (string)($row['batch_no'] ?? ''),
            'point_name' => (string)($row['point_name'] ?? ''),
            'pickup_date' => (string)($row['pickup_date'] ?? ''),
            'group_order_id' => (int)$row['group_order_id'],
            'order_sn' => (string)$row['order_sn'],
            'type' => $type,
            'type_text' => self::TYPES[$type] ?? '其他',
            'description' => (string)$row['description'],
            'images' => json_decode((string)$row['images'], true) ?: [],
            'reporter_uid' => (int)$row['reporter_uid'],
            'reporter_role' => (string)$row['reporter_role'],
            'responsibility' => $resp,
            'responsibility_text' => self::RESPONSIBILITY[$resp] ?? '待定',
            'status' => $status,
            'status_text' => self::STATUS_TEXT[$status] ?? '未知',
            'response_due' => $responseDue,
            'conclusion_due' => $conclusionDue,
            'response_overdue' => $responseOverdue,
            'conclusion_overdue' => $conclusionOverdue,
            'responded_at' => (string)($row['responded_at'] ?? ''),
            'concluded_at' => (string)($row['concluded_at'] ?? ''),
            'compensation_amount' => round((float)($row['compensation_amount'] ?? 0), 2),
            'claim_amount' => round((float)($row['claim_amount'] ?? 0), 2),
            'result' => (string)($row['result'] ?? ''),
            'remark' => (string)($row['remark'] ?? ''),
            'create_time' => (string)($row['create_time'] ?? ''),
        ];
    }
}
