<?php
// +----------------------------------------------------------------------
// | 每食达二开：平台审核台（D-439）
// | 入驻申请 / 商家认证：待审列表 + 通过/驳回
// | 鉴权：UserTokenMiddleware + config('meishida.reviewer_uids') 白名单
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MerchantReviewRepository
{
    const INTENTION = 'merchant_intention';
    const APPLY_EXT = 'meishida_merchant_apply_ext';
    const CERT = 'meishida_merchant_cert';
    const PLATFORM = 'meishida_platform_staff';
    const PROFILE_CHANGE = 'meishida_merchant_profile_change';
    const FREIGHT_CHANGE = 'meishida_merchant_freight_change';

    const CERT_LEVELS = [
        1 => '主体认证',
        2 => '食品资质',
        3 => '冷链认证',
        4 => '实地认证',
    ];

    public function isReviewer(int $uid): bool
    {
        return in_array($uid, (array)config('meishida.reviewer_uids', []), true);
    }

    public function assertReviewer(int $uid): void
    {
        if (!$this->isReviewer($uid)) throw new ValidateException('无审核权限');
    }

    public function summary(int $uid): array
    {
        $this->assertReviewer($uid);
        return [
            'apply_pending' => (int)Db::name(self::INTENTION)->where('status', 0)->where('is_del', 0)->count(),
            'cert_pending' => (int)Db::name(self::CERT)->where('status', 0)->count(),
            'platform_pending' => (int)Db::name(self::PLATFORM)->where('status', 0)->count(),
            'profile_pending' => (int)Db::name(self::PROFILE_CHANGE)->where('status', 0)->count(),
            'freight_pending' => (int)Db::name(self::FREIGHT_CHANGE)->where('status', 0)->count(),
        ] + (new PromoterReviewRepository())->summary(); // D-578 推广奖励待审/冻结/风控/黑名单
    }

    public function applyList(int $uid, array $params): array
    {
        $this->assertReviewer($uid);
        $status = (int)($params['status'] ?? 0);
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));

        $query = Db::name(self::INTENTION)->where('is_del', 0);
        if ($status >= 0) $query->where('status', $status);
        $count = (int)$query->count();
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
            $images = $row['images'] ? explode(',', (string)$row['images']) : [];
            $list[] = [
                'id' => $id,
                'mer_name' => $row['mer_name'] ?? '',
                'name' => $row['name'] ?? '',
                'phone' => $row['phone'] ?? '',
                'subject_type' => (int)($ext['subject_type'] ?? 2),
                'apply_level' => (int)($ext['apply_level'] ?? 1),
                'license_no' => (string)($ext['license_no'] ?? ''),
                'address' => (string)($ext['address'] ?? ''),
                'remark' => (string)($ext['remark'] ?? ''),
                'category_name' => $this->safeName($cateNames[(int)($row['merchant_category_id'] ?? 0)] ?? ''),
                'type_name' => $this->safeName($typeNames[(int)($row['mer_type_id'] ?? 0)] ?? ''),
                'images' => array_values(array_filter($images)),
                'status' => (int)$row['status'],
                'status_text' => $this->statusText((int)$row['status']),
                'fail_msg' => (string)($row['fail_msg'] ?? ''),
                'create_time' => (string)($row['create_time'] ?? ''),
                'reason' => '',
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    public function certList(int $uid, array $params): array
    {
        $this->assertReviewer($uid);
        $status = (int)($params['status'] ?? 0);
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));

        $query = Db::name(self::CERT);
        if ($status >= 0) $query->where('status', $status);
        $count = (int)$query->count();
        $rows = $query->order('cert_id DESC')->page($page, $limit)->select()->toArray();

        $merIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'mer_id')))));
        $merNames = $merIds ? Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id') : [];

        $list = [];
        foreach ($rows as $row) {
            $level = (int)$row['apply_level'];
            $materials = $this->decode($row['materials'] ?? '');
            $list[] = [
                'id' => (int)$row['cert_id'],
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => (string)($merNames[(int)$row['mer_id']] ?? ('商户#' . $row['mer_id'])),
                'apply_level' => $level,
                'level_name' => self::CERT_LEVELS[$level] ?? '',
                'subject_type' => (int)$row['subject_type'],
                'materials' => $this->materialItems($materials),
                'remark' => (string)($row['remark'] ?? ''),
                'status' => (int)$row['status'],
                'status_text' => $this->statusText((int)$row['status']),
                'fail_msg' => (string)($row['fail_msg'] ?? ''),
                'auditor' => (string)($row['auditor'] ?? ''),
                'create_time' => (string)($row['create_time'] ?? ''),
                'reason' => '',
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    public function applyAudit(int $uid, int $id, string $action, string $failMsg): array
    {
        $this->assertReviewer($uid);
        $repo = app()->make(MerchantApplyRepository::class);
        if ($action === 'approve') return $repo->approve($id);
        if ($action === 'reject') return $repo->reject($id, $failMsg);
        throw new ValidateException('审核动作错误');
    }

    public function certAudit(int $uid, int $id, string $action, string $failMsg): array
    {
        $this->assertReviewer($uid);
        $repo = app()->make(MerchantCertRepository::class);
        $auditor = 'review:' . $uid;
        if ($action === 'approve') return $repo->approve($id, $auditor);
        if ($action === 'reject') return $repo->reject($id, $failMsg, $auditor);
        throw new ValidateException('审核动作错误');
    }

    /** D-566 平台业务员待审列表（小程序审核台） */
    public function platformList(int $uid, array $params): array
    {
        $this->assertReviewer($uid);
        $status = (int)($params['status'] ?? 0);
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));

        $query = Db::name(self::PLATFORM)->alias('p')->join('user u', 'u.uid = p.uid', 'left');
        if ($status >= 0) $query->where('p.status', $status);
        $count = (int)$query->count();
        $rows = $query->field('p.*,u.nickname')->order('p.status asc,p.id desc')
            ->page($page, $limit)->select()->toArray();

        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id' => (int)$row['id'],
                'uid' => (int)$row['uid'],
                'nickname' => (string)($row['nickname'] ?? ''),
                'real_name' => (string)$row['real_name'],
                'phone' => $this->maskPhone((string)$row['phone']),
                'rate_pct' => round((float)$row['rate'] * 100, 2),
                'apply_remark' => (string)($row['apply_remark'] ?? ''),
                'status' => (int)$row['status'],
                'status_text' => $this->platformStatusText((int)$row['status']),
                'fail_msg' => (string)($row['fail_msg'] ?? ''),
                'create_time' => (string)$row['create_time'],
                'reason' => '',
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    /** D-566 平台业务员审核（rate 为百分比，如 3 = 3%） */
    public function platformAudit(int $uid, int $id, string $action, string $failMsg, float $ratePct): array
    {
        $this->assertReviewer($uid);
        $repo = app()->make(PlatformStaffRepository::class);
        if ($action === 'approve') return $repo->audit($id, 1, $uid, $ratePct > 0 ? $ratePct / 100 : 0);
        if ($action === 'reject') return $repo->audit($id, 2, $uid, 0, $failMsg);
        throw new ValidateException('审核动作错误');
    }

    /** D-780 店铺资料修改待审列表（店名/主营/地址/客服电话/简介） */
    public function profileList(int $uid, array $params): array
    {
        $this->assertReviewer($uid);
        return app()->make(MerchantProfileRepository::class)->pendingList($params);
    }

    /** D-780 店铺资料审核：通过后写入 eb_merchant；驳回不改动 */
    public function profileAudit(int $uid, int $id, string $action, string $failMsg): array
    {
        $this->assertReviewer($uid);
        if (!in_array($action, ['approve', 'reject'], true)) throw new ValidateException('审核动作错误');
        $failMsg = trim($failMsg);
        if ($action === 'reject' && $failMsg === '') throw new ValidateException('驳回时必须填写原因');

        $repo = app()->make(MerchantProfileRepository::class);
        $result = $action === 'approve'
            ? $repo->approveChange($id, $uid)
            : $repo->rejectChange($id, $failMsg, $uid);

        // 审核结果站内通知 + 消息中心（异常内吞，不影响审核结果）
        try {
            $merId = (int)$result['mer_id'];
            $merName = (string)Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
            $uids = Db::name('meishida_merchant_staff')->where('mer_id', $merId)->where('is_del', 0)
                ->where('role', 1)->column('uid');
            $uids[] = (int)$result['uid'];
            $notice = app()->make(MerchantNoticeRepository::class);
            foreach (array_unique(array_filter(array_map('intval', $uids))) as $toUid) {
                if ($toUid <= 0) continue;
                $notice->push(
                    $toUid,
                    $merId,
                    'profile',
                    $action === 'approve' ? '店铺资料已生效' : '店铺资料修改被驳回',
                    $action === 'approve'
                        ? '平台已通过你的店铺资料修改，买家端已更新。'
                        : ('店铺资料修改被驳回：' . ($failMsg !== '' ? $failMsg : '资料不符合要求'))
                );
            }
            app()->make(\app\common\services\meishida\NoticeCenterService::class)->auditResult(
                (int)$result['uid'],
                $merName !== '' ? $merName : '店铺资料',
                $action === 'approve' ? '已通过' : '已驳回',
                '店铺资料修改',
                $action === 'approve' ? '审核通过并已生效' : ($failMsg !== '' ? $failMsg : '资料不符合要求'),
                '/pages/meishida-merchant/merchant-profile',
                'merchant_audit'
            );
        } catch (\Throwable $e) {
            \think\facade\Log::warning('D780 profile audit notice fail: ' . $e->getMessage());
        }

        return $result;
    }

    /** D-787 卖家运费修改待审 */
    public function freightList(int $uid, array $params): array
    {
        $this->assertReviewer($uid);
        return app()->make(MerchantFreightRepository::class)->pendingList($params);
    }

    /** D-787 卖家运费审核 */
    public function freightAudit(int $uid, int $id, string $action, string $failMsg): array
    {
        $this->assertReviewer($uid);
        if (!in_array($action, ['approve', 'reject'], true)) throw new ValidateException('审核动作错误');
        $failMsg = trim($failMsg);
        if ($action === 'reject' && $failMsg === '') throw new ValidateException('驳回时必须填写原因');

        $repo = app()->make(MerchantFreightRepository::class);
        $result = $action === 'approve' ? $repo->approve($id, $uid) : $repo->reject($id, $failMsg, $uid);

        try {
            $merId = (int)$result['mer_id'];
            $merName = (string)Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
            $uids = Db::name('meishida_merchant_staff')->where('mer_id', $merId)->where('is_del', 0)
                ->where('role', 1)->column('uid');
            $uids[] = (int)$result['uid'];
            $notice = app()->make(MerchantNoticeRepository::class);
            foreach (array_unique(array_filter(array_map('intval', $uids))) as $toUid) {
                if ($toUid <= 0) continue;
                $notice->push(
                    $toUid,
                    $merId,
                    'freight',
                    $action === 'approve' ? '运费设置已生效' : '运费修改被驳回',
                    $action === 'approve' ? '平台已通过你的运费设置，新订单按新规则计算。' : ('运费修改被驳回：' . $failMsg)
                );
            }
            app()->make(\app\common\services\meishida\NoticeCenterService::class)->auditResult(
                (int)$result['uid'],
                $merName !== '' ? $merName : '运费设置',
                $action === 'approve' ? '已通过' : '已驳回',
                '运费设置',
                $action === 'approve' ? '审核通过并已生效' : $failMsg,
                '/pages/meishida-merchant/merchant-profile',
                'merchant_audit'
            );
        } catch (\Throwable $e) {
            \think\facade\Log::warning('D787 freight audit notice fail: ' . $e->getMessage());
        }

        return $result;
    }

    private function maskPhone(string $phone): string
    {
        if (strlen($phone) === 11) return substr($phone, 0, 3) . '****' . substr($phone, 7);
        return $phone;
    }

    private function platformStatusText(int $status): string
    {
        if ($status === 1) return '已通过';
        if ($status === 2) return '已驳回';
        if ($status === 3) return '已停用';
        return '待审核';
    }

    private function materialItems(array $materials): array
    {
        $labels = [
            'license' => '营业执照',
            'legal_id' => '法人/经营者身份证',
            'bank_account' => '对公账户/收款账户',
            'food_license' => '食品经营许可证',
            'sc_license' => 'SC 生产许可证',
            'food_scope' => '许可范围',
            'cold_storage' => '冷库证明',
            'cold_truck' => '冷链车证明',
            'site_photos' => '实地照片',
            'site_address' => '经营地址',
            'site_contact' => '现场联系人',
        ];
        $items = [];
        foreach ($materials as $key => $value) {
            if (!isset($labels[$key])) continue;
            $isImage = in_array($key, ['license', 'legal_id', 'food_license', 'sc_license', 'cold_storage', 'cold_truck', 'site_photos'], true);
            $images = $isImage ? (is_array($value) ? $value : [$value]) : [];
            $items[] = [
                'key' => $key,
                'label' => $labels[$key],
                'images' => array_values(array_filter($images)),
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

    /** test 库存在历史乱码分类/类型名；非法字符时回退空串（D-422 同规则） */
    private function safeName($value): string
    {
        $value = (string)$value;
        if (!preg_match('/^[\x{4e00}-\x{9fa5}A-Za-z0-9·（）()\-\s]+$/u', $value)) return '';
        return $value;
    }

    private function statusText(int $status): string
    {
        if ($status === 1) return '已通过';
        if ($status === 2) return '已驳回';
        return '待审核';
    }
}
