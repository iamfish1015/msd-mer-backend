<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润「对外合作线」· 合作绑定仓储（表：eb_meishida_profit_external_bind）
// |
// | 文件：app/common/repositories/meishida/ProfitExternalRepository.php
// | 版本：profit-external-20261221
// |
// | 一行 = 一个商户（甲方）✕ 一个「品牌联盟以外」的外部职人/渠道（乙方）。
// | 平台后台：列表 / 审核通过 / 驳回 / 全局区间配置
// | 商户端 PC：我的对外合作 / 发起合作 / 停用启用 / 搜外部职人
// | 小程序职人端：我的对外合作（只读本人）
// |
// | 红线：
// |   ① 比例一律走 ProfitExternalRules::validateRates（超区间拒绝，不夹取）；
// |   ② 「一次性只增」：一个商户同一职人只有一行（uk_mer_staff），重复提交 = 更新比例 + 重新送审；
// |   ③ 停用/驳回不物理删（历史订单要能回读 external_bind_id）；
// |   ④ 表未部署时不伪装成功：tableReady()=false → 接口返回空列表 + degraded=ext_table_missing。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ProfitExternalRepository
{
    const TABLE = 'meishida_profit_external_bind';

    const AUDIT_PENDING = 0;
    const AUDIT_PASS    = 1;
    const AUDIT_REJECT  = 2;

    const STAFF_TYPE_AGENT   = 1; // 职人
    const STAFF_TYPE_CHANNEL = 2; // 渠道

    /** @var bool|null 表是否已部署（null=未探测） */
    private static $tableReady = null;

    public static function resetSchemaCache(): void
    {
        self::$tableReady = null;
    }

    /**
     * 表是否已部署（DDL 没跑时不抛 500，返回 false 让上层降级）
     *
     * 2026-12-24 修复：原先用 Db::name(TABLE)->limit(1)->find() 探测，缺表时 find() 返回 NULL
     * 而不抛异常 → 被误判为「已部署」，后续 count()/select() 直接抛 42S02，接口变成 400「数据库操作失败」。
     * 改为与 ProfitStatementService::schema() 同口径：查 information_schema（只读），失败按未部署处理。
     */
    public function tableReady(): bool
    {
        if (self::$tableReady !== null) {
            return self::$tableReady;
        }
        try {
            $fullTable = Db::name(self::TABLE)->getTable();
            $rows = Db::query(
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$fullTable]
            );
            self::$tableReady = !empty($rows);
        } catch (\Throwable $e) {
            self::$tableReady = false;
        }
        return self::$tableReady;
    }

    // ==================================================================
    // 平台端
    // ==================================================================

    /**
     * 平台：对外合作列表
     * @param array $q keyword/status/audit_status/staff_type/mer_id/page/pageSize
     */
    public function platformList(array $q): array
    {
        $page     = max(1, (int)($q['page'] ?? 1));
        $pageSize = min(100, max(1, (int)($q['pageSize'] ?? 20)));
        $degraded = [];
        if (!$this->tableReady()) {
            return [
                'list'     => [],
                'total'    => 0,
                'page'     => $page,
                'pageSize' => $pageSize,
                'summary'  => ['total' => 0, 'pending' => 0, 'active' => 0, 'rejected' => 0, 'merchant_count' => 0, 'staff_count' => 0],
                'degraded' => [ProfitExternalRules::DEG_TABLE_MISSING],
            ];
        }

        $query = Db::name(self::TABLE);
        $keyword = trim((string)($q['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($w) use ($keyword) {
                $w->whereLike('staff_name', '%' . $keyword . '%');
                if (ctype_digit($keyword)) {
                    $w->whereOr('staff_uid', (int)$keyword)->whereOr('mer_id', (int)$keyword);
                }
            });
        }
        if (isset($q['status']) && $q['status'] !== '' && $q['status'] !== null) {
            $query->where('status', (int)$q['status']);
        }
        if (isset($q['audit_status']) && $q['audit_status'] !== '' && $q['audit_status'] !== null) {
            $query->where('audit_status', (int)$q['audit_status']);
        }
        if (isset($q['staff_type']) && $q['staff_type'] !== '' && $q['staff_type'] !== null) {
            $query->where('staff_type', (int)$q['staff_type']);
        }
        if (!empty($q['mer_id'])) {
            $query->where('mer_id', (int)$q['mer_id']);
        }

        $total = (int)(clone $query)->count();
        $rows = $query->order('id', 'desc')->page($page, $pageSize)->select()->toArray();

        return [
            'list'     => array_map([$this, 'decorate'], $rows),
            'total'    => $total,
            'page'     => $page,
            'pageSize' => $pageSize,
            'summary'  => $this->platformSummary(),
            'degraded' => $degraded,
        ];
    }

    public function platformSummary(): array
    {
        $zero = ['total' => 0, 'pending' => 0, 'active' => 0, 'rejected' => 0, 'merchant_count' => 0, 'staff_count' => 0];
        if (!$this->tableReady()) return $zero;
        try {
            // 注意：ThinkPHP 无 where 条件时 find() 对纯聚合列返回 null（实测），这里用 select() 取首行
            $rows = Db::name(self::TABLE)
                ->field('COUNT(*) AS total,
                    SUM(CASE WHEN audit_status=0 THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status=1 AND audit_status=1 THEN 1 ELSE 0 END) AS active,
                    SUM(CASE WHEN audit_status=2 THEN 1 ELSE 0 END) AS rejected,
                    COUNT(DISTINCT mer_id) AS merchant_count,
                    COUNT(DISTINCT staff_uid) AS staff_count')
                ->select()->toArray();
            $row = $rows[0] ?? [];
            return [
                'total'          => (int)($row['total'] ?? 0),
                'pending'        => (int)($row['pending'] ?? 0),
                'active'         => (int)($row['active'] ?? 0),
                'rejected'       => (int)($row['rejected'] ?? 0),
                'merchant_count' => (int)($row['merchant_count'] ?? 0),
                'staff_count'    => (int)($row['staff_count'] ?? 0),
            ];
        } catch (\Throwable $e) {
            return $zero;
        }
    }

    public function find(int $id): ?array
    {
        if ($id <= 0 || !$this->tableReady()) return null;
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        return $row ? $this->decorate($row) : null;
    }

    /**
     * 平台审核（通过 / 驳回）
     * @param int $auditStatus 1=通过 2=驳回
     */
    public function approve(int $id, int $auditStatus, int $adminId, string $remark = ''): array
    {
        if (!$this->tableReady()) {
            throw new ValidateException('「对外合作」数据表还没部署，暂时不能审核');
        }
        if (!in_array($auditStatus, [self::AUDIT_PASS, self::AUDIT_REJECT], true)) {
            throw new ValidateException('审核结论只能是 1（通过）或 2（驳回）');
        }
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if (!$row) {
            throw new ValidateException('这条对外合作不存在（可能已被删除）');
        }
        if ((int)$row['audit_status'] === $auditStatus) {
            throw new ValidateException($auditStatus === self::AUDIT_PASS ? '这条已经审核通过了' : '这条已经驳回过了');
        }
        $remark = trim($remark);
        if ($auditStatus === self::AUDIT_REJECT && $remark === '') {
            throw new ValidateException('驳回必须写原因（品牌要照着改）');
        }
        // 审核通过前再校验一次比例（区间可能在商户提交后被平台改小）
        if ($auditStatus === self::AUDIT_PASS) {
            $chk = ProfitExternalRules::validateRates($row['bind_rate'], $row['platform_rate'], ProfitExternalConfig::range());
            if (!$chk['ok']) {
                throw new ValidateException('比例已超出当前平台区间，不能通过：' . implode('；', $chk['errors']));
            }
        }

        Db::name(self::TABLE)->where('id', $id)->update([
            'audit_status'  => $auditStatus,
            'audit_by'      => $adminId,
            'audit_time'    => date('Y-m-d H:i:s'),
            'audit_remark'  => mb_substr($remark, 0, 255),
            // 通过即生效；驳回时保留原 status 不动（驳回后不参与分润，由 audit_status 拦）
            'status'        => $auditStatus === self::AUDIT_PASS ? 1 : (int)$row['status'],
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);

        return $this->find($id) ?: [];
    }

    // ==================================================================
    // 商户端
    // ==================================================================

    /** 商户：我的对外合作列表 */
    public function merchantList(int $merId, array $q): array
    {
        $page     = max(1, (int)($q['page'] ?? 1));
        $pageSize = min(100, max(1, (int)($q['pageSize'] ?? 20)));
        if (!$this->tableReady()) {
            return [
                'list' => [], 'total' => 0, 'page' => $page, 'pageSize' => $pageSize,
                'summary' => ['total' => 0, 'active' => 0, 'pending' => 0, 'rejected' => 0, 'staff_count' => 0],
                'config' => ProfitExternalConfig::payload(),
                'degraded' => [ProfitExternalRules::DEG_TABLE_MISSING],
            ];
        }

        $query = Db::name(self::TABLE)->where('mer_id', $merId);
        $keyword = trim((string)($q['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($w) use ($keyword) {
                $w->whereLike('staff_name', '%' . $keyword . '%');
                if (ctype_digit($keyword)) $w->whereOr('staff_uid', (int)$keyword);
            });
        }
        if (isset($q['status']) && $q['status'] !== '' && $q['status'] !== null) {
            $query->where('status', (int)$q['status']);
        }
        $total = (int)(clone $query)->count();
        $rows = $query->order('id', 'desc')->page($page, $pageSize)->select()->toArray();

        $sum = ['total' => $total, 'active' => 0, 'pending' => 0, 'rejected' => 0, 'staff_count' => 0];
        try {
            $row = Db::name(self::TABLE)->where('mer_id', $merId)
                ->field('COUNT(*) AS total,
                    SUM(CASE WHEN status=1 AND audit_status=1 THEN 1 ELSE 0 END) AS active,
                    SUM(CASE WHEN audit_status=0 THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN audit_status=2 THEN 1 ELSE 0 END) AS rejected,
                    COUNT(DISTINCT staff_uid) AS staff_count')->find();
            $sum = [
                'total'       => (int)($row['total'] ?? 0),
                'active'      => (int)($row['active'] ?? 0),
                'pending'     => (int)($row['pending'] ?? 0),
                'rejected'    => (int)($row['rejected'] ?? 0),
                'staff_count' => (int)($row['staff_count'] ?? 0),
            ];
        } catch (\Throwable $e) {
            // 汇总失败不影响列表
        }

        return [
            'list'     => array_map([$this, 'decorate'], $rows),
            'total'    => $total,
            'page'     => $page,
            'pageSize' => $pageSize,
            'summary'  => $sum,
            'config'   => ProfitExternalConfig::payload(),
            'degraded' => [],
        ];
    }

    /**
     * 商户：发起 / 修改对外合作（同一职人只一行）
     * @param array $data staff_uid, staff_type, bind_rate, platform_rate, start_at, end_at, agreement_url, remark
     */
    public function create(int $merId, int $operatorId, array $data): array
    {
        if ($merId <= 0) {
            throw new ValidateException('未绑定品牌，不能发起对外合作');
        }
        if (!$this->tableReady()) {
            throw new ValidateException('「对外合作」数据表还没部署，暂时不能发起');
        }
        $staffUid = (int)($data['staff_uid'] ?? 0);
        if ($staffUid <= 0) {
            throw new ValidateException('请选择要合作的外部职人');
        }
        if ($staffUid === $operatorId) {
            throw new ValidateException('不能和自己签合作（请选外部职人）');
        }
        $staffType = (int)($data['staff_type'] ?? self::STAFF_TYPE_AGENT);
        if (!in_array($staffType, [self::STAFF_TYPE_AGENT, self::STAFF_TYPE_CHANNEL], true)) {
            throw new ValidateException('合作对象类型只能选「职人」或「渠道」');
        }

        $chk = ProfitExternalRules::validateRates($data['bind_rate'] ?? null, $data['platform_rate'] ?? null, ProfitExternalConfig::range());
        if (!$chk['ok']) {
            throw new ValidateException(implode('；', $chk['errors']));
        }
        $bindRate = round((float)$data['bind_rate'], 2);
        $platRate = round((float)$data['platform_rate'], 2);

        $startAt = $this->normDate($data['start_at'] ?? '');
        $endAt   = $this->normDate($data['end_at'] ?? '');
        if ($startAt !== null && $endAt !== null && strtotime($endAt) <= strtotime($startAt)) {
            throw new ValidateException('合作结束时间必须晚于开始时间');
        }

        // 防串店：外部职人不能是「本商户自己的员工」（那是内部合作线，不是对外合作）
        try {
            $isOwnStaff = Db::name('meishida_merchant_staff')
                ->where('mer_id', $merId)->where('uid', $staffUid)->count();
            if ($isOwnStaff > 0) {
                throw new ValidateException('该职人已经是本品牌员工，请走「我的联盟 / 内部合作线」，不要签对外合作');
            }
        } catch (ValidateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // 员工表不可用时跳过该校验（不阻断主流程）
        }

        $staffName = $this->userName($staffUid);
        $exists = Db::name(self::TABLE)->where('mer_id', $merId)->where('staff_uid', $staffUid)->find();
        $now = date('Y-m-d H:i:s');
        if ($exists) {
            // 已有一行：更新比例 + 重新送审（保留原 id，历史订单 external_bind_id 仍然指向它）
            Db::name(self::TABLE)->where('id', (int)$exists['id'])->update([
                'staff_type'    => $staffType,
                'bind_rate'     => $bindRate,
                'platform_rate' => $platRate,
                'merchant_rate' => $chk['merchant_rate'],
                'staff_name'    => $staffName,
                'start_at'      => $startAt,
                'end_at'        => $endAt,
                'agreement_url' => mb_substr(trim((string)($data['agreement_url'] ?? '')), 0, 500),
                'remark'        => mb_substr(trim((string)($data['remark'] ?? '')), 0, 255),
                'audit_status'  => self::AUDIT_PENDING,
                'audit_by'      => 0,
                'audit_time'    => null,
                'audit_remark'  => '',
                'status'        => 0, // 改比例需重新审核通过后才生效
                'updated_at'    => $now,
            ]);
            return [
                'id'       => (int)$exists['id'],
                'updated'  => true,
                'row'      => $this->find((int)$exists['id']),
                'warnings' => $chk['warnings'],
            ];
        }

        $id = (int)Db::name(self::TABLE)->insertGetId([
            'mer_id'        => $merId,
            'staff_uid'     => $staffUid,
            'staff_type'    => $staffType,
            'bind_rate'     => $bindRate,
            'platform_rate' => $platRate,
            'merchant_rate' => $chk['merchant_rate'],
            'status'        => 0,
            'audit_status'  => self::AUDIT_PENDING,
            'audit_by'      => 0,
            'audit_time'    => null,
            'audit_remark'  => '',
            'agreement_url' => mb_substr(trim((string)($data['agreement_url'] ?? '')), 0, 500),
            'staff_name'    => $staffName,
            'start_at'      => $startAt,
            'end_at'        => $endAt,
            'remark'        => mb_substr(trim((string)($data['remark'] ?? '')), 0, 255),
            'created_by'    => $operatorId,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        return ['id' => $id, 'updated' => false, 'row' => $this->find($id), 'warnings' => $chk['warnings']];
    }

    /** 商户：停用 / 启用（启用要求已审核通过） */
    public function setStatus(int $merId, int $id, int $status): array
    {
        if (!$this->tableReady()) {
            throw new ValidateException('「对外合作」数据表还没部署，暂时不能操作');
        }
        $row = Db::name(self::TABLE)->where('id', $id)->where('mer_id', $merId)->find();
        if (!$row) {
            throw new ValidateException('这条对外合作不存在，或不属于本品牌');
        }
        $status = (int)$status === 1 ? 1 : 0;
        if ($status === 1 && (int)$row['audit_status'] !== self::AUDIT_PASS) {
            throw new ValidateException('平台还没审核通过，不能启用（先等平台审核）');
        }
        Db::name(self::TABLE)->where('id', $id)->update([
            'status'     => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return $this->find($id) ?: [];
    }

    /**
     * 商户：搜外部职人（候选）
     * 口径：有用户资料、且「不在本店已有绑定里」的 uid；已绑的会在结果里标 bound=1 供页面显示「已合作」
     */
    public function candidates(int $merId, string $keyword = '', int $limit = 20): array
    {
        $limit = min(50, max(1, $limit));
        $keyword = trim($keyword);
        $rows = [];
        $degraded = [];
        try {
            $q = Db::name('user')->field('uid,nickname,phone,avatar');
            if ($keyword !== '') {
                if (ctype_digit($keyword)) {
                    $q->where(function ($w) use ($keyword) {
                        $w->where('uid', (int)$keyword)->whereOr('phone', 'like', '%' . $keyword . '%')
                          ->whereOr('nickname', 'like', '%' . $keyword . '%');
                    });
                } else {
                    $q->whereLike('nickname', '%' . $keyword . '%');
                }
            }
            $rows = $q->where('status', 1)->order('uid', 'desc')->limit($limit)->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'user_table_unavailable';
        }

        $boundMap = [];
        if ($this->tableReady()) {
            try {
                $uids = array_map(static function ($r) { return (int)$r['uid']; }, $rows);
                if (!empty($uids)) {
                    $boundMap = Db::name(self::TABLE)->where('mer_id', $merId)->whereIn('staff_uid', $uids)
                        ->column('id,audit_status,status', 'staff_uid');
                }
            } catch (\Throwable $e) {
                // 忽略
            }
        }

        $list = [];
        foreach ($rows as $r) {
            $uid = (int)$r['uid'];
            $b = $boundMap[$uid] ?? null;
            $list[] = [
                'uid'          => $uid,
                'nickname'     => $this->maskName((string)($r['nickname'] ?? '')),
                'phone'        => $this->maskPhone((string)($r['phone'] ?? '')),
                'avatar'       => (string)($r['avatar'] ?? ''),
                'bound'        => $b ? 1 : 0,
                'bind_id'      => $b ? (int)($b['id'] ?? 0) : 0,
                'audit_status' => $b ? (int)($b['audit_status'] ?? 0) : 0,
                'status'       => $b ? (int)($b['status'] ?? 0) : 0,
            ];
        }
        return ['list' => $list, 'total' => count($list), 'degraded' => $degraded];
    }

    // ==================================================================
    // 职人端（小程序）
    // ==================================================================

    /** 职人：我的对外合作（只读本人 staff_uid） */
    public function staffList(int $staffUid): array
    {
        if ($staffUid <= 0) {
            return ['list' => [], 'total' => 0, 'summary' => ['total' => 0, 'active' => 0, 'pending' => 0], 'degraded' => []];
        }
        if (!$this->tableReady()) {
            return [
                'list' => [], 'total' => 0,
                'summary' => ['total' => 0, 'active' => 0, 'pending' => 0],
                'degraded' => [ProfitExternalRules::DEG_TABLE_MISSING],
            ];
        }
        $rows = Db::name(self::TABLE)->where('staff_uid', $staffUid)->order('id', 'desc')->limit(100)->select()->toArray();
        $list = [];
        $active = 0;
        $pending = 0;
        foreach ($rows as $r) {
            $d = $this->decorate($r);
            $merName = $this->merName((int)$r['mer_id']);
            $d['mer_name'] = $merName;
            $list[] = $d;
            if ($d['is_effective']) $active++;
            if ($d['audit_text'] === '待审核') $pending++;
        }
        return [
            'list'    => $list,
            'total'   => count($list),
            'summary' => ['total' => count($list), 'active' => $active, 'pending' => $pending],
            'degraded' => [],
        ];
    }

    // ==================================================================
    // 引擎用：查生效合作
    // ==================================================================

    /**
     * 引擎：取「某商户 ✕ 某外部职人」的绑定行（不判有效期，有效期由 Rules::decide 判）
     * 表不存在 / 查询异常 → null（引擎按散客单处理，不抛错）
     */
    public function findBind(int $merId, int $staffUid): ?array
    {
        if ($merId <= 0 || $staffUid <= 0) return null;
        if (!$this->tableReady()) return null;
        try {
            $row = Db::name(self::TABLE)->where('mer_id', $merId)->where('staff_uid', $staffUid)->find();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ==================================================================
    // 内部工具
    // ==================================================================

    /** 行 → 前端可直接用的结构（金额/比例/状态文案全部预置，避免各端各拼） */
    public function decorate($row): array
    {
        $row = (array)$row;
        $bindRate = round((float)($row['bind_rate'] ?? 0), 2);
        $platRate = round((float)($row['platform_rate'] ?? 0), 2);
        $merRate  = round((float)($row['merchant_rate'] ?? (100 - $bindRate - $platRate)), 2);
        $status   = (int)($row['status'] ?? 0);
        $audit    = (int)($row['audit_status'] ?? 0);
        $auditText = [0 => '待审核', 1 => '审核通过', 2 => '已驳回'][$audit] ?? '待审核';
        $effective = ($status === 1 && $audit === self::AUDIT_PASS);

        $statusText = !$effective ? ($audit === 2 ? '已驳回' : ($audit === 0 ? '待审核' : '已停用')) : '生效中';

        return [
            'id'             => (int)($row['id'] ?? 0),
            'mer_id'         => (int)($row['mer_id'] ?? 0),
            'staff_uid'      => (int)($row['staff_uid'] ?? 0),
            'staff_name'     => (string)($row['staff_name'] ?? ''),
            'staff_type'     => (int)($row['staff_type'] ?? 1),
            'staff_type_text' => ((int)($row['staff_type'] ?? 1) === 2) ? '渠道' : '职人',
            'bind_rate'      => $bindRate,
            'platform_rate'  => $platRate,
            'merchant_rate'  => $merRate,
            'rate_text'      => ProfitExternalRules::lineSummary([
                'platform' => $platRate, 'merchant' => $merRate, 'staff' => $bindRate,
            ]),
            'status'         => $status,
            'status_text'    => $statusText,
            'audit_status'   => $audit,
            'audit_text'     => $auditText,
            'audit_remark'   => (string)($row['audit_remark'] ?? ''),
            'agreement_url'  => (string)($row['agreement_url'] ?? ''),
            'start_at'       => (string)($row['start_at'] ?? ''),
            'end_at'         => (string)($row['end_at'] ?? ''),
            'period_text'    => $this->periodText($row),
            'remark'         => (string)($row['remark'] ?? ''),
            'is_effective'   => $effective ? 1 : 0,
            'line_type'      => ProfitExternalRules::LINE_EXTERNAL,
            'line_text'      => ProfitExternalRules::LINE_TEXT[ProfitExternalRules::LINE_EXTERNAL],
            'created_at'     => (string)($row['created_at'] ?? ''),
            'updated_at'     => (string)($row['updated_at'] ?? ''),
        ];
    }

    private function periodText(array $row): string
    {
        $s = trim((string)($row['start_at'] ?? ''));
        $e = trim((string)($row['end_at'] ?? ''));
        if ($s === '' && $e === '') return '长期有效';
        if ($s !== '' && $e === '') return mb_substr($s, 0, 10) . ' 起长期';
        if ($s === '' && $e !== '') return '至 ' . mb_substr($e, 0, 10);
        return mb_substr($s, 0, 10) . ' 至 ' . mb_substr($e, 0, 10);
    }

    private function normDate($v): ?string
    {
        $v = trim((string)$v);
        if ($v === '') return null;
        $ts = strtotime($v);
        if ($ts === false) {
            throw new ValidateException('日期格式不对：' . $v . '（示例 2026-12-31）');
        }
        return date('Y-m-d H:i:s', $ts);
    }

    private function userName(int $uid): string
    {
        try {
            $n = (string)Db::name('user')->where('uid', $uid)->value('nickname');
            return mb_substr($n !== '' ? $n : ('职人#' . $uid), 0, 64);
        } catch (\Throwable $e) {
            return '职人#' . $uid;
        }
    }

    private function merName(int $merId): string
    {
        try {
            $n = (string)Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
            return $n !== '' ? $n : ('商户#' . $merId);
        } catch (\Throwable $e) {
            return '商户#' . $merId;
        }
    }

    private function maskName(string $name): string
    {
        if ($name === '') return '';
        $len = mb_strlen($name);
        if ($len <= 1) return $name;
        if ($len === 2) return mb_substr($name, 0, 1) . '*';
        return mb_substr($name, 0, 1) . str_repeat('*', $len - 2) . mb_substr($name, -1);
    }

    private function maskPhone(string $phone): string
    {
        if (strlen($phone) !== 11) return $phone;
        return substr($phone, 0, 3) . '****' . substr($phone, -4);
    }
}
