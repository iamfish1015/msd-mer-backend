<?php
// +----------------------------------------------------------------------
// | 每食达二开：平台统一审核台（D-543 / J1）
// | 待办：入驻申请、商家认证、0 元拿样活动、平台业务员（D-566）；记录：采购商等级、VIP 变更
// | 鉴权：/sys 路由由 AdminTokenMiddleware + AdminAuthMiddleware 保护
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class AdminReviewRepository
{
    const APPLY = 'merchant_intention';
    const APPLY_EXT = 'meishida_merchant_apply_ext';
    const CERT = 'meishida_merchant_cert';
    const SAMPLE = 'meishida_sample_activity';
    const PLATFORM = 'meishida_platform_staff';
    const BIND = 'meishida_invite_bind';
    const BIND_LOG = 'meishida_bind_change_log';
    const STAFF = 'meishida_merchant_staff';

    const CERT_LEVELS = [
        1 => '主体认证',
        2 => '食品资质',
        3 => '冷链认证',
        4 => '实地认证',
    ];

    const MATERIAL_LABELS = [
        'license' => '营业执照',
        'legal_id' => '法人/经营者身份证',
        'bank_account' => '对公账户/收款账户',
        'food_license' => '食品经营许可证 / 仅销售预包装食品备案表',
        'food_filing' => '仅销售预包装食品备案表',
        'sc_license' => 'SC 生产许可证',
        'food_scope' => '许可范围',
        'cold_storage' => '冷库证明',
        'cold_truck' => '冷链车证明',
        'site_photos' => '实地照片',
        'site_address' => '经营地址',
        'site_contact' => '现场联系人',
    ];

    const IMAGE_KEYS = ['license', 'legal_id', 'food_license', 'food_filing', 'sc_license', 'cold_storage', 'cold_truck', 'site_photos'];

    public function summary(): array
    {
        // 入驻申请统一口径（2026-12-13 后台运营台修复批次）：
        // 新受理台 eb_meishida_beta_apply 为唯一待审来源（与 /admin/meishida/beta-apply 同数）；
        // 旧 eb_merchant_intention 仅保留历史数据，不再作为待审来源；DDL 未部署环境回退旧表。
        try {
            $apply = (int)Db::name('meishida_beta_apply')->where('is_del', 0)->where('status', 0)->count();
        } catch (\Throwable $e) {
            $apply = (int)Db::name(self::APPLY)->where('is_del', 0)->where('status', 0)->count();
        }
        $cert = (int)Db::name(self::CERT)->where('status', 0)->count();
        $sample = (int)Db::name(self::SAMPLE)->where('is_del', 0)->where('audit_status', 0)->count();
        $platform = (int)Db::name(self::PLATFORM)->where('status', 0)->count();
        return [
            'apply_pending' => $apply,
            'cert_pending' => $cert,
            'sample_pending' => $sample,
            'platform_pending' => $platform,
            'total_pending' => $apply + $cert + $sample + $platform,
        ];
    }

    public function lst(string $type, array $params): array
    {
        return match ($type) {
            'apply' => $this->applyList($params),
            'cert' => $this->certList($params),
            'sample' => $this->sampleList($params),
            'platform' => $this->platformList($params),
            default => throw new ValidateException('审核类型错误'),
        };
    }

    public function audit(string $type, int $id, string $action, string $reason, int $adminId, float $rate = 0): array
    {
        if ($id <= 0) throw new ValidateException('审核 ID 不能为空');
        if (!in_array($action, ['approve', 'reject'], true)) throw new ValidateException('审核动作错误');
        $reason = trim($reason);

        if ($type === 'apply') {
            $repo = app()->make(MerchantApplyRepository::class);
            if ($action === 'reject' && $reason === '') throw new ValidateException('驳回时必须填写原因');
            $result = $action === 'approve' ? $repo->approve($id) : $repo->reject($id, $reason);
            // D-586：入驻审核结果站内 + 订阅（异常内吞）
            try {
                $row = \think\facade\Db::name('merchant_intention')->where('id', $id)->find();
                if ($row && (int)$row['uid'] > 0) {
                    app()->make(\app\common\services\meishida\NoticeCenterService::class)->auditResult(
                        (int)$row['uid'],
                        (string)($row['mer_name'] ?: $row['name'] ?: '商户入驻'),
                        $action === 'approve' ? '已通过' : '已驳回',
                        '商户入驻申请',
                        $reason !== '' ? $reason : '资料审核完成'
                    );
                }
            } catch (\Throwable $e) {
                \think\facade\Log::warning('D586 audit notice fail: ' . $e->getMessage());
            }
            return ['type' => $type, 'id' => $id, 'action' => $action, 'result' => $result];
        }

        if ($type === 'cert') {
            $repo = app()->make(MerchantCertRepository::class);
            $auditor = 'sys:' . $adminId;
            if ($action === 'reject' && $reason === '') throw new ValidateException('驳回时必须填写原因');
            $result = $action === 'approve' ? $repo->approve($id, $auditor) : $repo->reject($id, $reason, $auditor);
            // D-589：商家资质审核结果站内 + 订阅（异常内吞）
            try {
                $row = \think\facade\Db::name('meishida_merchant_cert')->where('cert_id', $id)->find();
                if ($row && (int)$row['uid'] > 0) {
                    $merName = (string)\think\facade\Db::name('merchant')->where('mer_id', (int)$row['mer_id'])->value('mer_name');
                    $level = MerchantCertRepository::LEVELS[(int)$row['apply_level']] ?? '商家资质';
                    app()->make(\app\common\services\meishida\NoticeCenterService::class)->auditResult(
                        (int)$row['uid'],
                        $merName !== '' ? $merName : '商户',
                        $action === 'approve' ? '已通过' : '已驳回',
                        '商家资质 · ' . $level,
                        $reason !== '' ? $reason : '资料审核完成',
                        '/pages/meishida-merchant/merchant-cert'
                    );
                }
            } catch (\Throwable $e) {
                \think\facade\Log::warning('D589 cert audit notice fail: ' . $e->getMessage());
            }
            return ['type' => $type, 'id' => $id, 'action' => $action, 'result' => $result];
        }

        if ($type === 'sample') {
            if ($action === 'reject' && $reason === '') throw new ValidateException('驳回时必须填写原因');
            $repo = app()->make(MeishidaSampleRepository::class);
            $repo->audit($id, $action === 'approve' ? 1 : -1, $reason, $adminId);
            $this->notifySample($id, $action, $reason);
            return ['type' => $type, 'id' => $id, 'action' => $action, 'result' => ['sample_activity_id' => $id]];
        }

        if ($type === 'platform') {
            if ($action === 'reject' && $reason === '') throw new ValidateException('驳回时必须填写原因');
            $repo = app()->make(PlatformStaffRepository::class);
            $repo->audit($id, $action === 'approve' ? 1 : 2, $adminId, $rate, $reason);
            // D-589：平台业务员审核结果站内 + 订阅（异常内吞）
            try {
                $row = \think\facade\Db::name('meishida_platform_staff')->where('id', $id)->find();
                if ($row && (int)$row['uid'] > 0) {
                    app()->make(\app\common\services\meishida\NoticeCenterService::class)->auditResult(
                        (int)$row['uid'],
                        (string)($row['real_name'] ?: '平台业务员'),
                        $action === 'approve' ? '已通过' : '已驳回',
                        '平台业务员申请',
                        $reason !== '' ? $reason : '资料审核完成',
                        '/pages/meishida-distribution/platform-staff'
                    );
                }
            } catch (\Throwable $e) {
                \think\facade\Log::warning('D589 platform audit notice fail: ' . $e->getMessage());
            }
            return ['type' => $type, 'id' => $id, 'action' => $action, 'result' => ['id' => $id, 'rate' => $rate]];
        }

        throw new ValidateException('审核类型错误');
    }

    /** 批量通过：仅同类、最多 50 条；逐条返回成功/失败，不因单条失败回滚已通过项 */
    public function batchApprove(string $type, array $ids, int $adminId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!count($ids)) throw new ValidateException('请选择要审核的记录');
        if (count($ids) > 50) throw new ValidateException('单次最多批量审核 50 条');
        $success = [];
        $failed = [];
        foreach ($ids as $id) {
            try {
                $this->audit($type, $id, 'approve', '', $adminId);
                $success[] = $id;
            } catch (\Throwable $e) {
                $failed[] = ['id' => $id, 'message' => $e->getMessage()];
            }
        }
        return ['total' => count($ids), 'success' => $success, 'failed' => $failed];
    }

    public function records(string $type, array $params): array
    {
        if ($type === 'level') return $this->levelRecords($params);
        if ($type === 'vip') return $this->vipRecords($params);
        throw new ValidateException('记录类型错误');
    }

    private function applyList(array $params): array
    {
        [$page, $limit] = $this->page($params);
        $status = $params['status'] ?? '';
        $keyword = trim((string)($params['keyword'] ?? ''));

        $query = Db::name(self::APPLY)->where('is_del', 0);
        if ($status !== '') $query->where('status', (int)$status);
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('mer_name', "%{$keyword}%")->whereOr('phone', 'like', "%{$keyword}%")
                    ->whereOr('name', 'like', "%{$keyword}%");
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->order('mer_intention_id DESC')->page($page, $limit)->select()->toArray();

        $ids = array_column($rows, 'mer_intention_id');
        $exts = $ids ? Db::name(self::APPLY_EXT)->whereIn('mer_intention_id', $ids)->select()->toArray() : [];
        $extMap = [];
        foreach ($exts as $ext) $extMap[(int)$ext['mer_intention_id']] = $ext;

        $cateIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'merchant_category_id')))));
        $typeIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'mer_type_id')))));
        $cateNames = $cateIds ? Db::name('merchant_category')->whereIn('merchant_category_id', $cateIds)->column('category_name', 'merchant_category_id') : [];
        $typeNames = $typeIds ? Db::name('merchant_type')->whereIn('mer_type_id', $typeIds)->column('type_name', 'mer_type_id') : [];

        $list = [];
        foreach ($rows as $row) {
            $id = (int)$row['mer_intention_id'];
            $ext = $extMap[$id] ?? [];
            $images = array_values(array_filter(explode(',', (string)($row['images'] ?? ''))));
            $list[] = [
                'type' => 'apply',
                'type_text' => '入驻申请',
                'id' => $id,
                'title' => (string)($row['mer_name'] ?? ''),
                'subtitle' => trim($this->safeName($cateNames[(int)($row['merchant_category_id'] ?? 0)] ?? '') . ' · ' . $this->safeName($typeNames[(int)($row['mer_type_id'] ?? 0)] ?? ''), ' ·'),
                'mer_id' => (int)($row['mer_id'] ?? 0),
                'mer_name' => (string)($row['mer_name'] ?? ''),
                'applicant' => (string)($row['name'] ?? ''),
                'phone' => (string)($row['phone'] ?? ''),
                'status' => (int)$row['status'],
                'status_text' => $this->statusText((int)$row['status'], 'apply'),
                'fail_msg' => (string)($row['fail_msg'] ?? ''),
                'create_time' => (string)($row['create_time'] ?? ''),
                'extra' => [
                    'subject_type' => (int)($ext['subject_type'] ?? 2),
                    'apply_level' => (int)($ext['apply_level'] ?? 1),
                    'license_no' => (string)($ext['license_no'] ?? ''),
                    'address' => (string)($ext['address'] ?? ''),
                    'remark' => (string)($ext['remark'] ?? ''),
                    'images' => $images,
                ],
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    private function certList(array $params): array
    {
        [$page, $limit] = $this->page($params);
        $status = $params['status'] ?? '';
        $keyword = trim((string)($params['keyword'] ?? ''));

        $query = Db::name(self::CERT)->alias('c')
            ->join('merchant m', 'm.mer_id = c.mer_id', 'left');
        if ($status !== '') $query->where('c.status', (int)$status);
        if ($keyword !== '') $query->whereLike('m.mer_name', "%{$keyword}%");
        $count = (int)(clone $query)->count();
        $rows = $query->field('c.*,m.mer_name')->order('c.cert_id DESC')->page($page, $limit)->select()->toArray();

        $list = [];
        foreach ($rows as $row) {
            $level = (int)$row['apply_level'];
            $materials = $this->materialItems($this->decode($row['materials'] ?? ''));
            $list[] = [
                'type' => 'cert',
                'type_text' => '商家认证',
                'id' => (int)$row['cert_id'],
                'title' => (string)($row['mer_name'] ?? ('商户#' . $row['mer_id'])),
                'subtitle' => (self::CERT_LEVELS[$level] ?? '') . '（L' . $level . '）',
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => (string)($row['mer_name'] ?? ''),
                'applicant' => '',
                'phone' => '',
                'status' => (int)$row['status'],
                'status_text' => $this->statusText((int)$row['status'], 'cert'),
                'fail_msg' => (string)($row['fail_msg'] ?? ''),
                'create_time' => (string)($row['create_time'] ?? ''),
                'extra' => [
                    'apply_level' => $level,
                    'subject_type' => (int)$row['subject_type'],
                    'materials' => $materials,
                    'remark' => (string)($row['remark'] ?? ''),
                    'auditor' => (string)($row['auditor'] ?? ''),
                    'audit_time' => (string)($row['audit_time'] ?? ''),
                ],
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    private function sampleList(array $params): array
    {
        [$page, $limit] = $this->page($params);
        $status = $params['status'] ?? '';
        $keyword = trim((string)($params['keyword'] ?? ''));

        $query = Db::name(self::SAMPLE)->alias('a')
            ->join('store_product p', 'p.product_id = a.sample_product_id', 'left')
            ->join('merchant m', 'm.mer_id = a.mer_id', 'left')
            ->where('a.is_del', 0);
        if ($status !== '') $query->where('a.audit_status', (int)$status);
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('p.store_name', "%{$keyword}%")->whereOr('m.mer_name', 'like', "%{$keyword}%");
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('a.*,p.store_name,p.image,p.unit_name,p.price as base_price,m.mer_name')
            ->orderRaw('FIELD(a.audit_status,0,1,-1)')->order('a.sample_activity_id DESC')
            ->page($page, $limit)->select()->toArray();

        $list = [];
        foreach ($rows as $row) {
            $audit = (int)$row['audit_status'];
            $list[] = [
                'type' => 'sample',
                'type_text' => '拿样活动',
                'id' => (int)$row['sample_activity_id'],
                'title' => (string)($row['store_name'] ?? ''),
                'subtitle' => (string)($row['mer_name'] ?? ''),
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => (string)($row['mer_name'] ?? ''),
                'applicant' => '',
                'phone' => '',
                'status' => $audit,
                'status_text' => $this->statusText($audit, 'sample'),
                'fail_msg' => (string)($row['audit_remark'] ?? ''),
                'create_time' => (string)($row['create_time'] ?? ''),
                'extra' => [
                    'image' => (string)($row['image'] ?? ''),
                    'sample_price' => (float)$row['sample_price'],
                    'base_price' => (float)($row['base_price'] ?? 0),
                    'stock' => (int)$row['stock'],
                    'sold_count' => (int)$row['sold_count'],
                    'monthly_limit' => (int)$row['monthly_limit'],
                    'free_shipping' => (int)$row['free_shipping'],
                    'start_time' => (string)($row['start_time'] ?? ''),
                    'end_time' => (string)($row['end_time'] ?? ''),
                    'activity_status' => (int)$row['status'],
                    'audit_time' => (string)($row['audit_time'] ?? ''),
                ],
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    /** D-566 平台业务员申请列表 */
    private function platformList(array $params): array
    {
        [$page, $limit] = $this->page($params);
        $status = $params['status'] ?? '';
        $keyword = trim((string)($params['keyword'] ?? ''));

        $query = Db::name(self::PLATFORM)->alias('p')
            ->join('user u', 'u.uid = p.uid', 'left');
        if ($status !== '') $query->where('p.status', (int)$status);
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('p.real_name', "%{$keyword}%")->whereOr('p.phone', 'like', "%{$keyword}%")
                    ->whereOr('u.nickname', 'like', "%{$keyword}%");
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('p.*,u.nickname,u.avatar')
            ->order('p.status asc,p.id desc')->page($page, $limit)->select()->toArray();

        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'type' => 'platform',
                'type_text' => '平台业务员',
                'id' => (int)$row['id'],
                'title' => (string)$row['real_name'],
                'subtitle' => 'uid#' . $row['uid'] . ' · 佣金 ' . round((float)$row['rate'] * 100, 2) . '%',
                'mer_id' => 0,
                'mer_name' => '',
                'applicant' => (string)$row['real_name'],
                'phone' => (string)$row['phone'],
                'status' => (int)$row['status'],
                'status_text' => $this->platformStatusText((int)$row['status']),
                'fail_msg' => (string)$row['fail_msg'],
                'create_time' => (string)$row['create_time'],
                'extra' => [
                    'uid' => (int)$row['uid'],
                    'nickname' => (string)($row['nickname'] ?? ''),
                    'rate' => (float)$row['rate'],
                    'apply_remark' => (string)$row['apply_remark'],
                    'audit_time' => (string)($row['audit_time'] ?? ''),
                ],
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    /** D-566 归属管理：已绑定买家列表 */
    public function bindList(array $params): array
    {
        [$page, $limit] = $this->page($params);
        $keyword = trim((string)($params['keyword'] ?? ''));

        $query = Db::name(self::BIND)->alias('b')
            ->join('user u', 'u.uid = b.uid', 'left')
            ->join('user s', 's.uid = b.staff_uid', 'left')
            ->join('merchant m', 'm.mer_id = b.mer_id', 'left');
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('u.nickname', "%{$keyword}%")->whereOr('u.phone', 'like', "%{$keyword}%")
                    ->whereOr('s.nickname', 'like', "%{$keyword}%");
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('b.uid,b.code_id,b.staff_uid,b.mer_id,b.reward_status,b.bind_time,u.nickname as buyer_name,u.phone as buyer_phone,s.nickname as staff_name,m.mer_name')
            ->order('b.bind_time desc,b.uid desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$row) {
            $row['is_platform'] = (int)$row['mer_id'] === 0;
            $row['bind_time'] = (string)$row['bind_time'];
        }
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    /** D-566 归属管理：可改绑候选 */
    public function bindCandidates(int $merId): array
    {
        $staff = [];
        if ($merId > 0) {
            $staff = Db::name(self::STAFF)->alias('s')
                ->join('user u', 'u.uid = s.uid', 'left')
                ->where('s.mer_id', $merId)->where('s.is_del', 0)
                ->field('s.uid,s.role,u.nickname,u.phone')
                ->order('s.role asc,s.id asc')->select()->toArray();
            foreach ($staff as &$row) {
                $row['role_name'] = (int)$row['role'] === 1 ? '商户管理员' : '业务员';
            }
            unset($row);
        }
        $platform = Db::name(self::PLATFORM)->alias('p')
            ->join('user u', 'u.uid = p.uid', 'left')
            ->where('p.status', 1)->field('p.uid,p.real_name,u.nickname')
            ->order('p.id desc')->select()->toArray();
        return ['merchant_staff' => $staff, 'platform_staff' => $platform];
    }

    /** D-566 平台改绑归属（先绑先得的基础上的平台兜底，写流水） */
    public function bindChange(int $uid, int $newStaffUid, int $merId, int $adminId, string $reason): array
    {
        $reason = trim($reason);
        if ($uid <= 0 || $newStaffUid <= 0) throw new ValidateException('请选择买家与新归属人');
        if ($reason === '') throw new ValidateException('改绑必须填写原因');
        if ($uid === $newStaffUid) throw new ValidateException('买家不能绑定自己');
        $bind = Db::name(self::BIND)->where('uid', $uid)->find();
        if (!$bind) throw new ValidateException('该买家尚未绑定邀请人');
        $user = Db::name('user')->where('uid', $uid)->find();
        if (!$user) throw new ValidateException('买家不存在');
        if ((int)$user['spread_uid'] === $newStaffUid) throw new ValidateException('新的归属人与当前一致');

        $fromStaff = (int)$bind['staff_uid'];
        $fromMer = (int)$bind['mer_id'];
        if ($merId > 0) {
            $staff = Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $newStaffUid)->where('is_del', 0)->find();
            if (!$staff) throw new ValidateException('新的归属人不是该商户员工');
        } else {
            $ps = Db::name(self::PLATFORM)->where('uid', $newStaffUid)->where('status', 1)->find();
            if (!$ps) throw new ValidateException('新的归属人不是平台业务员');
            // 平台业务员接管：保留买家原归属商户，仅替换归属人（佣金按平台比例）
            $merId = $fromMer;
        }

        Db::transaction(function () use ($uid, $newStaffUid, $merId, $fromStaff, $fromMer, $adminId, $reason) {
            $now = date('Y-m-d H:i:s');
            Db::name(self::BIND)->where('uid', $uid)->update([
                'staff_uid' => $newStaffUid,
                'mer_id' => $merId,
                'update_time' => $now,
            ]);
            Db::name('user')->where('uid', $uid)->update(['spread_uid' => $newStaffUid]);
            Db::name(self::BIND_LOG)->insert([
                'uid' => $uid,
                'mer_id' => $merId,
                'from_staff_uid' => $fromStaff,
                'to_staff_uid' => $newStaffUid,
                'change_type' => 'rebind',
                'operator_type' => 'platform',
                'operator_uid' => $adminId,
                'reason' => mb_substr($reason, 0, 255),
                'create_time' => $now,
            ]);
        });

        return ['uid' => $uid, 'from_staff_uid' => $fromStaff, 'from_mer_id' => $fromMer, 'staff_uid' => $newStaffUid, 'mer_id' => $merId];
    }

    /** D-566 改绑流水 */
    public function bindLogs(array $params): array
    {
        [$page, $limit] = $this->page($params);
        $query = Db::name(self::BIND_LOG)->alias('l')
            ->join('user u', 'u.uid = l.uid', 'left')
            ->join('user f', 'f.uid = l.from_staff_uid', 'left')
            ->join('user t', 't.uid = l.to_staff_uid', 'left');
        $count = (int)(clone $query)->count();
        $rows = $query->field('l.*,u.nickname as buyer_name,f.nickname as from_name,t.nickname as to_name')
            ->order('l.log_id desc')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $rows];
    }

    private function levelRecords(array $params): array
    {
        [$page, $limit] = $this->page($params);
        $query = Db::name('meishida_buyer_level_audit')->alias('a')
            ->join('user u', 'u.uid = a.uid', 'left');
        $count = (int)(clone $query)->count();
        $rows = $query->field('a.*,u.nickname,u.account,u.phone')
            ->order('a.id DESC')->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id' => (int)$row['id'],
                'uid' => (int)$row['uid'],
                'user' => (string)($row['nickname'] ?: ($row['account'] ?: ('uid#' . $row['uid']))),
                'phone' => (string)($row['phone'] ?? ''),
                'from_level' => (int)$row['from_level'],
                'to_level' => (int)$row['to_level'],
                'score' => (int)$row['score'],
                'quarter' => (string)$row['quarter'],
                'reason' => (string)$row['reason'],
                'operator' => (string)$row['operator'],
                'create_time' => $row['create_time'] ? date('Y-m-d H:i:s', (int)$row['create_time']) : '',
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    private function vipRecords(array $params): array
    {
        [$page, $limit] = $this->page($params);
        $query = Db::name('meishida_vip_audit')->alias('a')
            ->join('merchant m', 'm.mer_id = a.mer_id', 'left');
        $count = (int)(clone $query)->count();
        $rows = $query->field('a.*,m.mer_name')
            ->order('a.id DESC')->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id' => (int)$row['id'],
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => (string)($row['mer_name'] ?? ('商户#' . $row['mer_id'])),
                'from_vip' => (int)$row['from_vip'],
                'to_vip' => (int)$row['to_vip'],
                'vip_source' => (int)$row['vip_source'],
                'deposit_status' => (int)$row['deposit_status'],
                'deposit_amount' => (float)$row['deposit_amount'],
                'operator' => (string)$row['operator'],
                'remark' => (string)$row['remark'],
                'create_time' => $row['create_time'] ? date('Y-m-d H:i:s', (int)$row['create_time']) : '',
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    private function notifySample(int $activityId, string $action, string $reason): void
    {
        $activity = Db::name(self::SAMPLE)->where('sample_activity_id', $activityId)->find();
        if (!$activity) return;
        $merId = (int)$activity['mer_id'];
        $product = Db::name('store_product')->where('product_id', (int)$activity['sample_product_id'])->find();
        $name = $product ? (string)$product['store_name'] : ('活动#' . $activityId);
        $uids = Db::name('meishida_merchant_staff')->where('mer_id', $merId)->where('is_del', 0)
            ->where('role', 1)->column('uid');
        if (!count($uids)) return;
        $notice = app()->make(MerchantNoticeRepository::class);
        $title = $action === 'approve' ? '拿样活动已通过' : '拿样活动被驳回';
        $content = $action === 'approve'
            ? '「' . $name . '」已通过审核并上架。'
            : ('「' . $name . '」被驳回：' . ($reason ?: '资料不符合要求'));
        foreach (array_unique(array_map('intval', $uids)) as $uid) {
            if ($uid > 0) {
                $notice->push($uid, $merId, 'sample', $title, $content);
                // D-590：样品审核同步消息中心 + 订阅（异常内吞）
                try {
                    app()->make(\app\common\services\meishida\NoticeCenterService::class)->auditResult(
                        $uid,
                        $name,
                        $action === 'approve' ? '已通过' : '已驳回',
                        '拿样活动',
                        $reason !== '' ? $reason : '资料审核完成',
                        '/pages/meishida-merchant/merchant-sample-activity',
                        'sample_audit'
                    );
                } catch (\Throwable $e) {
                    \think\facade\Log::warning('D590 sample audit notice fail: ' . $e->getMessage());
                }
            }
        }
    }

    private function materialItems(array $materials): array
    {
        $items = [];
        foreach ($materials as $key => $value) {
            if (!isset(self::MATERIAL_LABELS[$key])) continue;
            $isImage = in_array($key, self::IMAGE_KEYS, true);
            $items[] = [
                'key' => $key,
                'label' => self::MATERIAL_LABELS[$key],
                'images' => $isImage ? array_values(array_filter(is_array($value) ? $value : [$value])) : [],
                'text' => $isImage ? '' : (is_array($value) ? implode('、', $value) : (string)$value),
            ];
        }
        return $items;
    }

    private function decode($value): array
    {
        if (!is_string($value) || $value === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function page(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));
        return [$page, $limit];
    }

    private function statusText(int $status, string $type): string
    {
        if ($type === 'sample') {
            if ($status === 1) return '已通过';
            if ($status === -1) return '已驳回';
            return '待审核';
        }
        if ($status === 1) return '已通过';
        if ($status === 2) return '已驳回';
        return '待审核';
    }

    private function platformStatusText(int $status): string
    {
        return match ($status) {
            1 => '已通过',
            2 => '已驳回',
            3 => '已停用',
            default => '待审核',
        };
    }

    /** test 库存在历史乱码分类/类型名；非法字符时回退空串（D-422 同规则） */
    private function safeName($value): string
    {
        $value = (string)$value;
        if (!preg_match('/^[\x{4e00}-\x{9fa5}A-Za-z0-9·（）()\-\s]+$/u', $value)) return '';
        return $value;
    }
}
