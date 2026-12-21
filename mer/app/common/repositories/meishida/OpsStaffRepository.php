<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 人员台账/派单 唯一数据访问层
// | 状态：**未部署**
// | 表：eb_meishida_ops_staff（新）/ eb_msd_logistics_node / eb_msd_logistics_batch
// |     / eb_store_order（只读归属校验）/ eb_merchant（只读店铺校验）
// | 约定：
// |   1) 只有本类碰 Db；Service 不写 SQL（便于口径复核与注入防护）；
// |   2) 商户可见性 SQL 是红线，任何改动必须同步 04-演练证据/04-drill-tenant-test.sql 复跑；
// |   3) 所有列表默认过滤 is_del=0，排序 create_time DESC, staff_id DESC（稳定分页）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class OpsStaffRepository
{
    const STAFF = 'meishida_ops_staff';
    const NODE = 'msd_logistics_node';
    const BATCH = 'msd_logistics_batch';

    // =================================================================
    // 平台侧：列表 / 详情
    // =================================================================

    /** 平台列表（staff_type 必传；其余条件可选） */
    public function lst(string $staffType, array $f, int $page, int $limit): array
    {
        $q = Db::name(self::STAFF)->where('is_del', 0)->where('staff_type', $staffType);

        if (!empty($f['owner_type'])) {
            $q->where('owner_type', (string)$f['owner_type']);
        }
        if (!empty($f['audit_status'])) {
            $q->where('audit_status', (string)$f['audit_status']);
        }
        if (isset($f['status']) && $f['status'] !== '' && $f['status'] !== null) {
            $q->where('status', (int)$f['status']);
        }
        if (isset($f['on_duty']) && $f['on_duty'] !== '' && $f['on_duty'] !== null) {
            $q->where('on_duty', (int)$f['on_duty']);
        }
        if (!empty($f['warehouse_id'])) {
            $q->where('warehouse_id', (int)$f['warehouse_id']);
        }
        if (!empty($f['shift'])) {
            $q->where('shift', (string)$f['shift']);
        }
        if (!empty($f['mer_id'])) {
            $q->where('mer_id', (int)$f['mer_id']);
        }
        if (!empty($f['health'])) {
            // expired=已过期 / soon=30 天内到期
            $today = date('Y-m-d');
            if ($f['health'] === 'expired') {
                $q->where('health_cert_expire', '<', $today);
            } elseif ($f['health'] === 'soon') {
                $q->whereBetween('health_cert_expire', [$today, date('Y-m-d', strtotime('+30 days'))]);
            }
        }
        if (!empty($f['keyword'])) {
            $kw = (string)$f['keyword'];
            $q->where(function ($sub) use ($kw) {
                $sub->whereLike('staff_name', '%' . $kw . '%')
                    ->whereOr('staff_no', 'like', '%' . $kw . '%')
                    ->whereOr('mobile', 'like', '%' . $kw . '%');
            });
        }

        $total = (int)(clone $q)->count();
        $list = $q->order('create_time', 'desc')->order('staff_id', 'desc')
            ->page($page, $limit)->select()->toArray();

        return ['list' => $list, 'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    /** 按主键取（不过滤 is_del，调用方自己判；便于给出「已删除」的准确错误码） */
    public function find(int $staffId): ?array
    {
        $row = Db::name(self::STAFF)->where('staff_id', $staffId)->find();
        return is_array($row) ? $row : null;
    }

    public function findByNo(string $staffNo): ?array
    {
        $row = Db::name(self::STAFF)->where('staff_no', $staffNo)->find();
        return is_array($row) ? $row : null;
    }

    public function findByMobile(string $mobile): ?array
    {
        $row = Db::name(self::STAFF)->where('mobile', $mobile)->where('is_del', 0)->find();
        return is_array($row) ? $row : null;
    }

    public function findByUid(int $uid): ?array
    {
        $row = Db::name(self::STAFF)->where('uid', $uid)->where('is_del', 0)->find();
        return is_array($row) ? $row : null;
    }

    /** 同一商户待审批申请数（限流用） */
    public function countPendingByMerchant(int $merId): int
    {
        return (int)Db::name(self::STAFF)
            ->where('owner_type', 'merchant_self')
            ->where('mer_id', $merId)
            ->where('audit_status', 'pending')
            ->where('is_del', 0)
            ->count();
    }

    /** 待审批总数（平台角标；0 表示没有待办，不是「未就绪」） */
    public function countPendingAll(): int
    {
        return (int)Db::name(self::STAFF)->where('audit_status', 'pending')->where('is_del', 0)->count();
    }

    // =================================================================
    // 平台侧：写
    // =================================================================

    /** 工号生成：C/W + 6 位（基于当前最大 staff_id，冲突再 +1；最终唯一性由 uk_staff_no 兜底） */
    public function nextStaffNo(string $prefix = 'C'): string
    {
        $seq = (int)(Db::name(self::STAFF)->max('staff_id')) + 1;
        if ($seq < 1) {
            $seq = 1;
        }
        $no = $prefix . str_pad((string)$seq, 6, '0', STR_PAD_LEFT);
        for ($i = 0; $i < 20 && $this->findByNo($no); $i++) {
            $seq++;
            $no = $prefix . str_pad((string)$seq, 6, '0', STR_PAD_LEFT);
        }
        return $no;
    }

    public function insert(array $data): int
    {
        if (!isset($data['create_time'])) {
            $data['create_time'] = date('Y-m-d H:i:s');
        }
        $data['update_time'] = date('Y-m-d H:i:s');
        return (int)Db::name(self::STAFF)->insertGetId($data);
    }

    public function updateById(int $staffId, array $data): int
    {
        $data['update_time'] = date('Y-m-d H:i:s');
        return (int)Db::name(self::STAFF)->where('staff_id', $staffId)->update($data);
    }

    // =================================================================
    // 在岗 / 排班视图
    // =================================================================

    /** 在岗人员（含今日在途/送达；节点表未就绪时计数为 0 并打 degraded） */
    public function onDutyList(string $staffType, array $f): array
    {
        $q = Db::name(self::STAFF)->where('is_del', 0)->where('staff_type', $staffType);
        if (!empty($f['shift'])) {
            $q->where('shift', (string)$f['shift']);
        }
        if (isset($f['on_duty']) && $f['on_duty'] !== '' && $f['on_duty'] !== null) {
            $q->where('on_duty', (int)$f['on_duty']);
        } else {
            $q->where('status', 1);
        }
        $list = $q->order('on_duty', 'desc')->order('staff_id', 'asc')->limit(200)->select()->toArray();

        $today = date('Y-m-d 00:00:00');
        foreach ($list as &$row) {
            $row['in_transit_cnt'] = $this->nodeCount((int)$row['staff_id'], $today, ['handed_over', 'sorted', 'wh_received']);
            $row['delivered_today_cnt'] = $this->nodeCount((int)$row['staff_id'], $today, ['delivered', 'signed']);
        }
        unset($row);
        return $list;
    }

    /** 某人的节点计数（节点表未就绪 → 0） */
    public function nodeCount(int $staffId, string $since, array $nodes): int
    {
        try {
            $q = Db::name(self::NODE)->where('staff_id', $staffId)->where('scanned_at', '>=', $since);
            if ($nodes) {
                $q->whereIn('node', $nodes);
            }
            return (int)$q->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // =================================================================
    // 派单
    // =================================================================

    public function findBatch(string $batchNo): ?array
    {
        $row = Db::name(self::BATCH)->where('batch_no', $batchNo)->find();
        return is_array($row) ? $row : null;
    }

    /** 派单：把批次承运人指向配送员（只改承运相关列，不动状态机） */
    public function assignBatch(string $batchNo, array $staff): int
    {
        return (int)Db::name(self::BATCH)->where('batch_no', $batchNo)->update([
            'courier' => (string)($staff['staff_name'] ?? ''),
            'courier_phone' => (string)($staff['mobile'] ?? ''),
            'courier_company' => (string)($staff['courier_company'] ?? ''),
            'vehicle' => (string)($staff['vehicle_plate'] ?? ''),
        ]);
    }

    /**
     * 写派单节点留痕（幂等：order_sn + node 唯一键冲突则忽略）
     * 节点表未补 staff_id 时返回 false，调用方降级为「仅批次派单」。
     */
    public function appendNode(array $row): bool
    {
        try {
            Db::name(self::NODE)->insert($row);
            return true;
        } catch (\Throwable $e) {
            // 1062 唯一键冲突（同一订单同节点已存在）视为幂等成功
            $msg = (string)$e->getMessage();
            if (strpos($msg, '1062') !== false || stripos($msg, 'Duplicate') !== false) {
                return true;
            }
            return false;
        }
    }

    // =================================================================
    // 商户侧（红线：所有查询都带 mer_id 归属条件）
    // =================================================================

    /** 我的申请（只含 owner_type=merchant_self 且 mer_id=本人） */
    public function merchantApplyList(int $merId, array $f, int $page, int $limit): array
    {
        $q = Db::name(self::STAFF)
            ->where('owner_type', 'merchant_self')
            ->where('mer_id', $merId)
            ->where('is_del', 0);
        if (!empty($f['audit_status'])) {
            $q->where('audit_status', (string)$f['audit_status']);
        }
        $total = (int)(clone $q)->count();
        $list = $q->order('create_time', 'desc')->order('staff_id', 'desc')
            ->page($page, $limit)->select()->toArray();
        return ['list' => $list, 'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    /**
     * 商户可见配送员（红线查询）：只返回「派给本商户订单」的配送员
     * 过滤四道：o.mer_id=本商户 / staff_type=courier / status=1 / audit_status=approved
     */
    public function merchantVisibleList(int $merId, array $f, int $page, int $limit): array
    {
        $q = Db::name(self::STAFF)->alias('s')
            ->join(self::NODE . ' n', 'n.staff_id = s.staff_id')
            ->join('store_order o', 'o.order_sn = n.order_sn')
            ->where('o.mer_id', $merId)
            ->where('o.is_del', 0)
            ->where('s.staff_type', 'courier')
            ->where('s.status', 1)
            ->where('s.audit_status', 'approved')
            ->where('s.is_del', 0);

        if (!empty($f['keyword'])) {
            $kw = (string)$f['keyword'];
            $q->where(function ($sub) use ($kw) {
                $sub->whereLike('s.staff_name', '%' . $kw . '%')
                    ->whereOr('s.staff_no', 'like', '%' . $kw . '%');
            });
        }
        if (isset($f['on_duty']) && $f['on_duty'] !== '' && $f['on_duty'] !== null) {
            $q->where('s.on_duty', (int)$f['on_duty']);
        }

        $rows = $q->field('s.*, COUNT(DISTINCT o.order_sn) AS my_order_cnt, MAX(n.scanned_at) AS last_delivered_at')
            ->group('s.staff_id')
            ->order('last_delivered_at', 'desc')
            ->page($page, $limit)
            ->select()->toArray();

        // 分组后分页在 TP 里不稳（count 需单独跑），这里按同一条件再取一次总数
        $total = (int)Db::name(self::STAFF)->alias('s')
            ->join(self::NODE . ' n', 'n.staff_id = s.staff_id')
            ->join('store_order o', 'o.order_sn = n.order_sn')
            ->where('o.mer_id', $merId)
            ->where('o.is_del', 0)
            ->where('s.staff_type', 'courier')
            ->where('s.status', 1)
            ->where('s.audit_status', 'approved')
            ->where('s.is_del', 0)
            ->count('DISTINCT s.staff_id');

        return ['list' => $rows, 'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    /**
     * 商户可见配送员详情：同一套归属条件；查不到返回 null（接口转 404，不泄露存在性）
     */
    public function merchantVisibleDetail(int $merId, int $staffId): ?array
    {
        $row = Db::name(self::STAFF)->alias('s')
            ->join(self::NODE . ' n', 'n.staff_id = s.staff_id')
            ->join('store_order o', 'o.order_sn = n.order_sn')
            ->where('o.mer_id', $merId)
            ->where('o.is_del', 0)
            ->where('s.staff_id', $staffId)
            ->where('s.staff_type', 'courier')
            ->where('s.status', 1)
            ->where('s.audit_status', 'approved')
            ->where('s.is_del', 0)
            ->field('s.*, COUNT(DISTINCT o.order_sn) AS my_order_cnt, MAX(n.scanned_at) AS last_delivered_at')
            ->group('s.staff_id')
            ->find();
        return is_array($row) ? $row : null;
    }

    // =================================================================
    // 下拉选项（不新增配置表：仓/合作方从台账现有值归集，TODO 见 02 §三）
    // =================================================================

    public function distinctValues(string $column, string $staffType = ''): array
    {
        $q = Db::name(self::STAFF)->where('is_del', 0)->where($column, '<>', '');
        if ($staffType !== '') {
            $q->where('staff_type', $staffType);
        }
        $rows = $q->distinct(true)->field($column)->limit(200)->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $v = (string)($r[$column] ?? '');
            if ($v !== '') {
                $out[] = $v;
            }
        }
        return $out;
    }

    /** 商户店铺校验（只读 eb_merchant） */
    public function findMerchant(int $merId): ?array
    {
        $row = Db::name('merchant')->where('mer_id', $merId)->field('mer_id,mer_name,status,delivery_way')->find();
        return is_array($row) ? $row : null;
    }
}
