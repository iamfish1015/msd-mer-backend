<?php
// +----------------------------------------------------------------------
// | 每食达二开：平台后台「商户入驻受理台」（B1）
// | 数据源：eb_meishida_beta_apply（与 join 侧同表，旧数据/旧后台完全兼容）
// | 能力：列表 / 详情（全字段+资质材料+审核历史）/ 通过并开通商户 / 驳回 /
// |       退回补件 / 统计（SLA 超时）/ 导出 / 审核日志
// | 通知：NoticeCenterService::auditResult（站内必修 + 订阅消息，失败不影响主流程）
// | 审计：eb_meishida_beta_apply_audit（新增表）+ eb_meishida_join_apply_log（旧时间线同写）
// | DDL：backend/install/msd_beta_apply_accept_20261213.sql
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\JoinQualificationService;
use app\common\services\meishida\MerchantUidBindService;
use app\common\services\meishida\NoticeCenterService;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class BetaApplyAdminRepository
{
    const TABLE = 'meishida_beta_apply';
    const AUDIT_TABLE = 'meishida_beta_apply_audit';
    const TIMELINE_TABLE = 'meishida_join_apply_log';
    const USER_TABLE = 'user';

    /** 状态口径：0 待审核 / 1 跟进中 / 2 已通过 / 3 需补件 / 4 已驳回 */
    const STATUS_MAP = [0 => '待审核', 1 => '跟进中', 2 => '已通过', 3 => '需补件', 4 => '已驳回'];

    /** 待审口径（计入 SLA） */
    const STATUS_PENDING = [0, 1];

    /** 默认 SLA：待审超 24 小时列表标红；请求参数 sla_hours 可覆盖 */
    const SLA_HOURS = 24;

    /** 入驻进度页（小程序），审核结果通知落地页 */
    const NOTICE_LINK = '/pages/meishida-merchant/apply-status';

    // ================================================================ 列表

    public function lst(array $where, int $page, int $limit, int $slaHours = self::SLA_HOURS): array
    {
        $slaHours = $this->normalizeSla($slaHours);
        $query = $this->buildQuery($where, $slaHours);
        $count = (int)(clone $query)->count();
        $rows = $query->order('status asc, id desc')
            ->page(max(1, $page), max(1, $limit))
            ->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->formatRow($row, $slaHours);
        }
        return [
            'count' => $count,
            'list' => $list,
            'status_map' => self::STATUS_MAP,
            'sla_hours' => $slaHours,
        ];
    }

    /** 导出（上限 3000 条，字段与列表一致，供前端拼 CSV） */
    public function export(array $where, int $slaHours = self::SLA_HOURS): array
    {
        $slaHours = $this->normalizeSla($slaHours);
        $rows = $this->buildQuery($where, $slaHours)
            ->order('status asc, id desc')
            ->limit(3000)
            ->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->formatRow($row, $slaHours);
            $item['contact_phone'] = (string)($row['contact_phone'] ?? '');
            $item['contact_wechat'] = (string)($row['contact_wechat'] ?? '');
            $item['return_reason'] = (string)($row['return_reason'] ?? '');
            $item['reject_reason'] = (string)($row['reject_reason'] ?? '');
            $item['submit_time'] = (string)($row['submit_time'] ?? '');
            $list[] = $item;
        }
        return ['list' => $list, 'count' => count($list), 'sla_hours' => $slaHours];
    }

    // ================================================================ 详情

    public function detail(int $id, int $slaHours = self::SLA_HOURS): array
    {
        $slaHours = $this->normalizeSla($slaHours);
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if (!$row) throw new ValidateException('入驻申请不存在');
        $data = $this->decodeRow($row);
        $data = array_merge($data, $this->formatRow($row, $slaHours));

        // 资质材料：类型中文名 + 图片列表（后台预览用，URL 已由提交端校验为自家域名）
        $labels = app()->make(JoinQualificationService::class)->labels();
        $qualItems = [];
        foreach ((array)($data['qualifications'] ?? []) as $key => $urls) {
            $urls = array_values(array_filter((array)$urls, function ($u) {
                return is_string($u) && $u !== '';
            }));
            if (!$urls) continue;
            $qualItems[] = [
                'type' => (string)$key,
                'label' => (string)($labels[$key] ?? $key),
                'urls' => $urls,
            ];
        }
        $data['qualification_items'] = $qualItems;

        // 场地
        $data['sites'] = [];
        try {
            $data['sites'] = Db::name('meishida_join_site')->where('apply_id', $id)->order('id asc')->select()->toArray();
        } catch (\Throwable $e) {
        }

        // 审核历史：新审计表 + 旧时间线（合并后按时间倒序）
        $data['timeline'] = $this->timeline($id);

        // 账号与商户绑定信息（帮助运营判断是否重复开通）
        $data['user'] = null;
        $uid = (int)($row['uid'] ?? 0);
        if ($uid > 0) {
            try {
                $data['user'] = Db::name(self::USER_TABLE)->where('uid', $uid)
                    ->field('uid,nickname,phone,status,customer_type')->find() ?: null;
            } catch (\Throwable $e) {
            }
        }
        $merId = (int)($row['mer_id'] ?? 0);
        $data['merchant'] = null;
        if ($merId > 0) {
            try {
                $data['merchant'] = Db::name('merchant')->where('mer_id', $merId)
                    ->field('mer_id,mer_name,mer_phone,status,is_del,create_time')->find() ?: null;
            } catch (\Throwable $e) {
            }
        }
        $existingMerId = 0;
        $phone = (string)($row['phone'] ?? '');
        if ($phone !== '') {
            try {
                $admin = Db::name('merchant_admin')->where('account', $phone)->field('merchant_admin_id,mer_id')->find();
                $existingMerId = $admin ? (int)$admin['mer_id'] : 0;
            } catch (\Throwable $e) {
            }
        }
        $data['existing_mer_id'] = $existingMerId;
        if ($existingMerId > 0 && $existingMerId !== $merId) {
            $data['existing_mer_name'] = (string)(Db::name('merchant')->where('mer_id', $existingMerId)->value('mer_name') ?? '');
        }
        return $data;
    }

    // ================================================================ 统计（SLA）

    public function stat(int $slaHours = self::SLA_HOURS): array
    {
        $slaHours = $this->normalizeSla($slaHours);
        $base = Db::name(self::TABLE)->where('is_del', 0);
        // P0-3：测试入驻申请不计入入驻统计/待办
        \app\common\services\meishida\TestDataIsolationService::excludeTestJoinApplies($base, 'id');
        $countByStatus = [];
        foreach (array_keys(self::STATUS_MAP) as $status) {
            $countByStatus[(string)$status] = (int)(clone $base)->where('status', $status)->count();
        }
        $total = (int)(clone $base)->count();
        $deadline = $this->slaDeadline($slaHours);
        $overdue = (int)(clone $base)
            ->whereIn('status', self::STATUS_PENDING)
            ->whereRaw('COALESCE(submit_time, create_time) < ?', [$deadline])
            ->count();
        $today = date('Y-m-d');
        $todayNew = (int)(clone $base)
            ->whereRaw('DATE(COALESCE(submit_time, create_time)) = ?', [$today])
            ->count();
        $todayApproved = (int)(clone $base)->where('status', 2)->whereRaw('DATE(review_time) = ?', [$today])->count();
        $todayRejected = (int)(clone $base)->where('status', 4)->whereRaw('DATE(review_time) = ?', [$today])->count();

        // 近 30 天已处理单的平均处理时长（小时）
        $handled = (clone $base)->whereIn('status', [2, 4])
            ->whereNotNull('review_time')
            ->whereRaw('review_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)')
            ->field('submit_time,create_time,review_time')
            ->order('id desc')->limit(500)->select()->toArray();
        $sum = 0;
        $n = 0;
        foreach ($handled as $row) {
            $start = (string)(($row['submit_time'] ?? '') ?: ($row['create_time'] ?? ''));
            $end = (string)($row['review_time'] ?? '');
            if ($start === '' || $end === '') continue;
            $hours = (strtotime($end) - strtotime($start)) / 3600;
            if ($hours < 0) continue;
            $sum += $hours;
            $n++;
        }
        return [
            'total' => $total,
            'pending' => $countByStatus['0'] ?? 0,
            'following' => $countByStatus['1'] ?? 0,
            'returned' => $countByStatus['3'] ?? 0,
            'approved' => $countByStatus['2'] ?? 0,
            'rejected' => $countByStatus['4'] ?? 0,
            'overdue' => $overdue,
            'today_new' => $todayNew,
            'today_approved' => $todayApproved,
            'today_rejected' => $todayRejected,
            'avg_handle_hours' => $n > 0 ? round($sum / $n, 1) : 0,
            'sla_hours' => $slaHours,
            'status_map' => self::STATUS_MAP,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    // ================================================================ 审核：通过并开通商户

    /**
     * 通过并开通商户（复用商家入驻审批链：merchant_intention → MerchantApplyRepository::approve
     * → eb_merchant / merchant_admin / meishida_merchant_staff(role=1)）
     * 幂等：同一申请已有 mer_id 时直接返回已开通结果，不重复建商户。
     */
    public function approve(int $adminId, string $adminAccount, int $id, array $input = []): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('入驻申请不存在');

        // 幂等：已开通商户 → 不重复创建，直接返回绑定信息
        if ((int)$row['mer_id'] > 0) {
            return [
                'id' => $id,
                'already' => true,
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => (string)Db::name('merchant')->where('mer_id', (int)$row['mer_id'])->value('mer_name'),
                'mer_account' => (string)$row['phone'],
                'mer_password' => '',
                'message' => '该申请已开通商户（#' . (int)$row['mer_id'] . '），未重复创建',
            ];
        }

        $fast = (int)($input['fast'] ?? 0) === 1;
        $status = (int)$row['status'];
        // 兼容历史数据：status=2 但 mer_id=0（旧版“完成”按钮只改状态未开通）允许补开通
        if ($status === 2) {
            Db::name(self::TABLE)->where('id', $id)->update(['status' => 1]);
            $row['status'] = 1;
            $status = 1;
        }
        if (!in_array($status, [0, 1], true)) {
            throw new ValidateException('当前状态不能通过（需补件/已驳回请让商户重新提交后再审）');
        }

        if ($fast) {
            $quals = json_decode((string)($row['qualifications_json'] ?? '{}'), true) ?: [];
            if (empty($quals['license'])) throw new ValidateException('快速通过至少需要上传营业执照照片');
            if (trim((string)$row['mer_name']) === '') throw new ValidateException('快速通过需要店铺/公司名称');
            if (trim((string)$row['phone']) === '') throw new ValidateException('快速通过需要账号手机号');
        }

        $uid = (int)$row['uid'];
        $phone = (string)$row['phone'];
        if ($uid <= 0) throw new ValidateException('该资料未绑定账号，请让商户先登录后重新提交');
        $user = Db::name(self::USER_TABLE)->where('uid', $uid)->field('uid,phone,status')->find();
        if (!$user || (string)$user['phone'] !== $phone) {
            throw new ValidateException('账号与资料手机号不一致，请让商户重新登录提交');
        }
        if ((int)$user['status'] !== 1) throw new ValidateException('该账号已停用');

        $merName = trim((string)($input['mer_name'] ?? ''));
        $merName = mb_substr($merName !== '' ? $merName : (string)$row['mer_name'], 0, 30);
        if ($merName === '') throw new ValidateException('商户名称不能为空');

        $now = date('Y-m-d H:i:s');

        // 同一手机号已有商户：人工审核通过时更新现有商户，而不是被“账号已存在”卡死
        $existingAdmin = Db::name('merchant_admin')->where('account', $phone)->field('merchant_admin_id,mer_id')->find();
        if ($existingAdmin) {
            $merId = (int)$existingAdmin['mer_id'];
            Db::name('merchant')->where('mer_id', $merId)->update(['mer_name' => $merName, 'mer_phone' => $phone]);
            Db::name(self::TABLE)->where('id', $id)->update([
                'status' => 2,
                'mer_id' => $merId,
                'review_time' => $now,
                'review_uid' => $adminId,
                'reject_reason' => '',
                'reject_time' => null,
                'reject_by' => '',
            ]);
            $this->syncMerchantContact($merId, $row);
            // +----------------------------------------------------------
            // | V5.9 商户身份打通（改造点 ②）：「同一手机号已有商户」分支。
            // | 这是老商户换人/换申请账号的场景：只做 PC 账号的 uid 认领，不新增店主行
            // | （避免一店两个店主）；若该 admin 行已绑了别人的 uid，服务层拒绝改绑并写
            // | 冲突清单，交人工处理（防身份被顶替）。
            // +----------------------------------------------------------
            try {
                app()->make(MerchantUidBindService::class)->ensureAdminRow(
                    $merId,
                    (int)$row['uid'],
                    0,
                    ['phone' => $phone]
                );
            } catch (\Throwable $e) {
                Log::warning('[v59.identity] bind on update_existing failed: ' . $e->getMessage());
            }
            $this->recordAudit($id, 'approve', $adminId, $adminAccount, $status, 2, '手机号已有商户，更新现有商户资料', [], [
                'mer_id' => $merId,
                'mode' => 'update_existing',
                'fast' => $fast,
            ]);
            $this->writeTimeline($id, (int)$row['uid'], 'approve', $adminAccount, ['mer_id' => $merId, 'mode' => 'update_existing', 'fast' => $fast]);
            $this->notifyResult($row, '已通过', '该手机号已有商户（#' . $merId . '），已更新现有商户资料，登录账号：' . $phone, true);
            return [
                'id' => $id,
                'already' => false,
                'existing' => true,
                'mer_id' => $merId,
                'mer_account' => $phone,
                'mer_password' => '',
                'mer_name' => $merName,
                'message' => ($fast ? '快速通过：' : '') . '该手机号已有商户 #' . $merId . '，已更新现有商户资料',
            ];
        }
        if (Db::name('meishida_merchant_staff')->where('uid', $uid)->where('is_del', 0)->count()) {
            throw new ValidateException('该账号已绑定其他商户');
        }

        $categoryId = max(1, (int)($input['merchant_category_id'] ?? 1));
        $typeId = max(0, (int)($input['mer_type_id'] ?? 1));
        $regionId = max(0, (int)($input['region_id'] ?? 0));

        $images = json_decode((string)($row['images'] ?? '[]'), true) ?: [];
        $imagesStr = mb_substr(implode(',', array_map('strval', $images)), 0, 2000);
        $profile = json_decode((string)($row['profile_json'] ?? '{}'), true) ?: [];
        $sites = Db::name('meishida_join_site')->where('apply_id', $id)->select()->toArray();
        $docs = json_encode([
            'join_apply_id' => $id,
            'join_phone' => $phone,
            'join_account_type' => (string)$row['account_type'],
            'join_profile' => $profile,
            'join_sites' => $sites,
        ], JSON_UNESCAPED_UNICODE);

        $intentionId = (int)($row['intention_id'] ?? 0);
        $intention = $intentionId > 0
            ? Db::name('merchant_intention')->where('mer_intention_id', $intentionId)->find()
            : null;

        // 上次已开通但资料状态未回写：直接回写，密码不再返回
        if ($intention && (int)$intention['status'] === 1) {
            $merId = (int)$intention['mer_id'];
            Db::name(self::TABLE)->where('id', $id)->update([
                'status' => 2,
                'mer_id' => $merId,
                'review_time' => $now,
                'review_uid' => $adminId,
                'reject_reason' => '',
            ]);
            $this->syncMerchantContact($merId, $row);
            $this->recordAudit($id, 'approve', $adminId, $adminAccount, $status, 2, '关联入驻申请已通过，回写商户绑定', [], [
                'mer_id' => $merId,
                'mode' => 'intention_backfill',
            ]);
            $this->writeTimeline($id, (int)$row['uid'], 'approve', $adminAccount, ['mer_id' => $merId]);
            $this->notifyResult($row, '已通过', '已开通商户（#' . $merId . '），登录账号：' . $phone, false);
            return [
                'id' => $id,
                'already' => false,
                'existing' => true,
                'mer_id' => $merId,
                'mer_account' => $phone,
                'mer_password' => '',
                'mer_name' => $merName,
                'message' => '商户已开通（初始密码仅在首次开通成功时返回一次，请在平台后台重置密码）',
            ];
        }

        $intentionRow = [
            'uid' => $uid,
            'phone' => $phone,
            'mer_name' => $merName,
            'name' => mb_substr((string)$row['contact_name'], 0, 30),
            'create_time' => $now,
            'status' => 0,
            'fail_msg' => '',
            'is_del' => 0,
            'mark' => '平台受理台 入驻资料 #' . $id,
            'mer_id' => 0,
            'images' => $imagesStr,
            'merchant_category_id' => $categoryId,
            'mer_type_id' => $typeId,
            'circle_id' => $regionId,
            'business_id' => 0,
            'platform_category' => json_encode([(string)$row['category']], JSON_UNESCAPED_UNICODE),
            'mer_product_type' => json_encode([(string)$row['mer_type']], JSON_UNESCAPED_UNICODE),
        ];

        try {
            $intentionId = Db::transaction(function () use ($intention, $intentionId, $intentionRow, $uid, $docs, $row) {
                if ($intention && (int)$intention['status'] === 0) {
                    Db::name('merchant_intention')->where('mer_intention_id', $intentionId)->update($intentionRow);
                } else {
                    $intentionId = (int)Db::name('merchant_intention')->insertGetId($intentionRow);
                }
                $ext = [
                    'uid' => $uid,
                    'subject_type' => 2,
                    'apply_level' => 1,
                    'license_no' => '',
                    'address' => mb_substr((string)$row['city'], 0, 255),
                    'docs' => $docs,
                    'remark' => '平台受理台自动转入 #' . (int)$row['id'],
                ];
                $exists = Db::name('meishida_merchant_apply_ext')->where('mer_intention_id', $intentionId)->find();
                if ($exists) {
                    Db::name('meishida_merchant_apply_ext')->where('mer_intention_id', $intentionId)->update($ext);
                } else {
                    $ext['mer_intention_id'] = $intentionId;
                    Db::name('meishida_merchant_apply_ext')->insert($ext);
                }
                return $intentionId;
            });

            Db::name(self::TABLE)->where('id', $id)->update(['intention_id' => $intentionId]);
            $result = app()->make(MerchantApplyRepository::class)->approve($intentionId);
            Db::name(self::TABLE)->where('id', $id)->update([
                'status' => 2,
                'mer_id' => (int)$result['mer_id'],
                'intention_id' => $intentionId,
                'review_time' => $now,
                'review_uid' => $adminId,
                'reject_reason' => '',
                'reject_time' => null,
                'reject_by' => '',
            ]);
            $merId = (int)$result['mer_id'];
            $this->syncMerchantContact($merId, $row);
            $this->recordAudit($id, 'approve', $adminId, $adminAccount, $status, 2, '审核通过并开通商户', [], [
                'mer_id' => $merId,
                'mer_name' => $merName,
                'mer_account' => (string)$result['mer_account'],
                'intention_id' => $intentionId,
                'fast' => $fast,
            ]);
            $this->writeTimeline($id, (int)$row['uid'], 'approve', $adminAccount, ['mer_id' => $merId, 'fast' => $fast]);
            $this->notifyResult($row, '已通过', '已开通商户（#' . $merId . '），可进入商户工作台完善店铺资料与商品；登录账号：' . (string)$result['mer_account'], false);

            return [
                'id' => $id,
                'already' => false,
                'existing' => false,
                'mer_id' => $merId,
                'mer_account' => (string)$result['mer_account'],
                'mer_password' => (string)$result['mer_password'],
                'mer_name' => $merName,
                'message' => $fast ? '快速通过：已先开通商户，其他资料可后补' : '审核通过并已开通商户',
            ];
        } catch (\Throwable $e) {
            if ($intentionId > 0) {
                Db::name(self::TABLE)->where('id', $id)->update(['intention_id' => $intentionId]);
            }
            $this->recordAudit($id, 'approve_fail', $adminId, $adminAccount, $status, $status, mb_substr($e->getMessage(), 0, 240));
            Log::warning('beta apply admin approve fail #' . $id . ': ' . $e->getMessage());
            throw new ValidateException('开通失败：' . $e->getMessage());
        }
    }

    // ================================================================ 审核：驳回

    /**
     * 驳回：原因必填 ≥4 字；驳回后商户可重新提交（新申请单）。
     * status=4（已驳回），与「退回补件 status=3」区分。
     */
    public function reject(int $adminId, string $adminAccount, int $id, string $reason): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('入驻申请不存在');
        if ((int)$row['mer_id'] > 0) throw new ValidateException('该申请已开通商户，不能驳回（如需停业请走商户下线流程）');
        $status = (int)$row['status'];
        if (!in_array($status, [0, 1, 3], true)) {
            throw new ValidateException('当前状态不能驳回');
        }
        $reason = mb_substr(trim($reason), 0, 500);
        if (mb_strlen($reason) < 4) throw new ValidateException('请填写驳回原因（至少 4 个字），商户端可见');

        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('id', $id)->update([
            'status' => 4,
            'reject_reason' => $reason,
            'reject_time' => $now,
            'reject_by' => mb_substr($adminAccount, 0, 64),
            'review_time' => $now,
            'review_uid' => $adminId,
        ]);
        $this->recordAudit($id, 'reject', $adminId, $adminAccount, $status, 4, $reason);
        $this->writeTimeline($id, (int)$row['uid'], 'reject', $adminAccount, ['reason' => $reason]);
        $this->notifyResult($row, '已驳回', $reason, false);
        return [
            'id' => $id,
            'status' => 4,
            'status_text' => self::STATUS_MAP[4],
            'reason' => $reason,
            'message' => '已驳回，商户端可见原因并可重新提交',
        ];
    }

    // ================================================================ 审核：退回补件

    /**
     * 退回补件：指定阶段 + 缺项清单 + 说明（≥4 字），status=3，商户可补件重提。
     */
    public function sendBack(int $adminId, string $adminAccount, int $id, int $stage, string $reason, array $items = []): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('入驻申请不存在');
        if ((int)$row['mer_id'] > 0) throw new ValidateException('已开通商户不能退回，请使用商户下线流程');
        $status = (int)$row['status'];
        if (!in_array($status, [0, 1], true)) throw new ValidateException('当前状态不能退回补件（如需重新开始请驳回）');
        if (!in_array($stage, [1, 2, 3], true)) throw new ValidateException('请选择退回阶段');

        $reason = mb_substr(trim($reason), 0, 500);
        if (mb_strlen($reason) < 4) throw new ValidateException('请填写退回说明（至少 4 个字），让商户知道改什么');

        $cleanItems = [];
        foreach ((array)$items as $item) {
            $item = trim((string)$item);
            if ($item === '') continue;
            $cleanItems[] = mb_substr($item, 0, 60);
        }
        $cleanItems = array_values(array_unique($cleanItems));

        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('id', $id)->update([
            'status' => 3,
            'return_reason' => $reason,
            'return_items_json' => json_encode($cleanItems, JSON_UNESCAPED_UNICODE),
            'return_stage' => $stage,
            'return_time' => $now,
            'return_by' => mb_substr($adminAccount, 0, 64),
            'review_time' => $now,
            'review_uid' => $adminId,
        ]);
        $this->recordAudit($id, 'return', $adminId, $adminAccount, $status, 3, $reason, $cleanItems, ['stage' => $stage]);
        $this->writeTimeline($id, (int)$row['uid'], 'return', $adminAccount, [
            'stage' => $stage,
            'items' => $cleanItems,
            'reason' => $reason,
        ]);
        $remark = implode('、', $cleanItems);
        $this->notifyResult($row, '需补件', ($remark !== '' ? '需补：' . $remark . '；' : '') . '说明：' . $reason, false);
        return [
            'id' => $id,
            'status' => 3,
            'status_text' => self::STATUS_MAP[3],
            'stage' => $stage,
            'items' => $cleanItems,
            'reason' => $reason,
            'message' => '已退回补件，等待商户补充后重新提交',
        ];
    }

    // ================================================================ 内部：查询 / 格式化

    private function buildQuery(array $where, int $slaHours)
    {
        $query = Db::name(self::TABLE)->where('is_del', 0);
        // P0-3：测试入驻申请（测试766 / 测电话测试）不进审核队列/导出
        \app\common\services\meishida\TestDataIsolationService::excludeTestJoinApplies($query, 'id');

        $status = $where['status'] ?? '';
        if ($status !== '' && $status !== null) {
            if (is_string($status) && strpos($status, ',') !== false) {
                $statusList = array_values(array_filter(array_map('intval', explode(',', $status)), function ($v) {
                    return $v >= 0 && $v <= 4;
                }));
                if ($statusList) $query->whereIn('status', $statusList);
            } elseif ((string)$status !== 'all') {
                $query->where('status', (int)$status);
            }
        }

        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('mer_name', '%' . $keyword . '%')
                    ->whereOr('contact_name', 'like', '%' . $keyword . '%')
                    ->whereOr('phone', 'like', '%' . $keyword . '%')
                    ->whereOr('contact_phone', 'like', '%' . $keyword . '%');
                if (ctype_digit($keyword)) {
                    $q->whereOr('id', (int)$keyword)
                        ->whereOr('uid', (int)$keyword)
                        ->whereOr('mer_id', (int)$keyword);
                }
            });
        }

        $grade = trim((string)($where['grade'] ?? ''));
        if ($grade !== '') $query->where('quality_grade', $grade);

        $stage = $where['stage'] ?? '';
        if ($stage !== '' && $stage !== null) $query->where('apply_stage', (int)$stage);

        $region = trim((string)($where['region'] ?? ''));
        if ($region !== '') $query->whereLike('city', '%' . $region . '%');

        $startTime = trim((string)($where['start_time'] ?? ''));
        if ($startTime !== '') {
            $query->whereRaw('COALESCE(submit_time, create_time) >= ?', [$startTime . ' 00:00:00']);
        }
        $endTime = trim((string)($where['end_time'] ?? ''));
        if ($endTime !== '') {
            $query->whereRaw('COALESCE(submit_time, create_time) <= ?', [$endTime . ' 23:59:59']);
        }

        if ((int)($where['overdue'] ?? 0) === 1) {
            $query->whereIn('status', self::STATUS_PENDING)
                ->whereRaw('COALESCE(submit_time, create_time) < ?', [$this->slaDeadline($slaHours)]);
        }
        return $query;
    }

    private function formatRow(array $row, int $slaHours): array
    {
        $status = (int)($row['status'] ?? 0);
        $submitTime = (string)(($row['submit_time'] ?? '') ?: ($row['create_time'] ?? ''));
        $waitHours = 0;
        if ($submitTime !== '') {
            $ts = strtotime($submitTime);
            if ($ts) $waitHours = max(0, (int)floor((time() - $ts) / 3600));
        }
        $overdue = in_array($status, self::STATUS_PENDING, true) && $waitHours >= $slaHours;
        $imgCount = count(json_decode((string)($row['images'] ?? '[]'), true) ?: []);
        $prodCount = count(json_decode((string)($row['products'] ?? '[]'), true) ?: []);
        return [
            'id' => (int)($row['id'] ?? 0),
            'apply_sn' => 'RZ' . str_pad((string)(int)($row['id'] ?? 0), 6, '0', STR_PAD_LEFT),
            'mer_name' => (string)($row['mer_name'] ?? ''),
            'contact_name' => (string)($row['contact_name'] ?? ''),
            'phone' => (string)($row['phone'] ?? ''),
            'uid' => (int)($row['uid'] ?? 0),
            'mer_type' => (string)($row['mer_type'] ?? ''),
            'category' => (string)($row['category'] ?? ''),
            'city' => (string)($row['city'] ?? ''),
            'brand' => (string)($row['brand'] ?? ''),
            'quality_grade' => (string)($row['quality_grade'] ?? ''),
            'quality_score' => (int)($row['quality_score'] ?? 0),
            'completeness' => (int)($row['completeness'] ?? 0),
            'ai_review_status' => (string)($row['ai_review_status'] ?? ''),
            'status' => $status,
            'status_text' => self::STATUS_MAP[$status] ?? '未知',
            'apply_stage' => (int)($row['apply_stage'] ?? 1),
            'return_stage' => (int)($row['return_stage'] ?? 0),
            'return_reason' => (string)($row['return_reason'] ?? ''),
            'reject_reason' => (string)($row['reject_reason'] ?? ''),
            'resubmit_count' => (int)($row['resubmit_count'] ?? 0),
            'site_count' => (int)($row['site_count'] ?? 0),
            'img_count' => $imgCount,
            'prod_count' => $prodCount,
            'submit_time' => $submitTime,
            'create_time' => (string)($row['create_time'] ?? ''),
            'review_time' => (string)($row['review_time'] ?? ''),
            'wait_hours' => $waitHours,
            'overdue' => $overdue,
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'sla_hours' => $slaHours,
        ];
    }

    private function decodeRow(array $row): array
    {
        $row['images'] = json_decode((string)($row['images'] ?? '[]'), true) ?: [];
        $row['products'] = json_decode((string)($row['products'] ?? '[]'), true) ?: [];
        $row['profile'] = json_decode((string)($row['profile_json'] ?? '{}'), true) ?: [];
        $row['qualifications'] = json_decode((string)($row['qualifications_json'] ?? '{}'), true) ?: [];
        $row['quality'] = json_decode((string)($row['quality_json'] ?? '{}'), true) ?: [];
        $row['return_items'] = json_decode((string)($row['return_items_json'] ?? '[]'), true) ?: [];
        unset($row['profile_json'], $row['qualifications_json'], $row['quality_json'], $row['return_items_json']);
        return $row;
    }

    /** 审核历史：新审计表 + 旧时间线（合并倒序） */
    private function timeline(int $applyId): array
    {
        $timeline = [];
        try {
            $rows = Db::name(self::AUDIT_TABLE)->where('apply_id', $applyId)
                ->order('log_id desc')->limit(100)->select()->toArray();
            foreach ($rows as $row) {
                $timeline[] = [
                    'source' => 'audit',
                    'action' => (string)$row['action'],
                    'actor' => (string)$row['admin_account'],
                    'reason' => (string)$row['reason'],
                    'items' => json_decode((string)($row['items_json'] ?? '[]'), true) ?: [],
                    'from_status' => (int)$row['from_status'],
                    'to_status' => (int)$row['to_status'],
                    'time' => (string)$row['create_time'],
                ];
            }
        } catch (\Throwable $e) {
            // 审计表未部署时降级：只展示旧时间线，不阻断详情
        }
        try {
            $rows = Db::name(self::TIMELINE_TABLE)->where('apply_id', $applyId)
                ->order('log_id desc')->limit(100)->select()->toArray();
            foreach ($rows as $row) {
                $detail = json_decode((string)($row['detail'] ?? '{}'), true) ?: [];
                $timeline[] = [
                    'source' => 'join_log',
                    'action' => (string)$row['action'],
                    'actor' => (string)$row['actor'],
                    'reason' => (string)($detail['reason'] ?? ''),
                    'items' => (array)($detail['items'] ?? []),
                    'from_status' => null,
                    'to_status' => null,
                    'time' => (string)$row['create_time'],
                ];
            }
        } catch (\Throwable $e) {
        }
        usort($timeline, function ($a, $b) {
            return strcmp((string)$b['time'], (string)$a['time']);
        });
        return $timeline;
    }

    // ================================================================ 内部：写审计 / 通知

    // ================================================================ 删除（软删，可恢复）

    /**
     * 软删除入驻申请：仅标记 is_del=1 + 删除人/时间/原因，记录保留可恢复；不改状态、不动商户/用户/商品。
     * 安全守卫：已通过且已开通商户的申请，若该商户没有其他有效已通过申请，则拒绝删除（避免孤立商户）。
     */
    public function delete(int $adminId, string $adminAccount, int $id, string $reason = ''): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('入驻申请不存在或已删除');
        $reason = mb_substr(trim($reason), 0, 100);
        if ($reason === '') $reason = '后台删除';
        $status = (int)$row['status'];
        $merId = (int)($row['mer_id'] ?? 0);
        if ($status === 2 && $merId > 0) {
            $others = (int)Db::name(self::TABLE)->where('mer_id', $merId)
                ->where('id', '<>', $id)->where('status', 2)->where('is_del', 0)->count();
            if ($others <= 0) {
                throw new ValidateException('该申请已开通商户且是该商户唯一有效申请，不能删除；如需停业请走商户下线流程');
            }
        }
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->update([
            'is_del' => 1,
            'del_uid' => $adminId,
            'del_time' => $now,
            'del_reason' => $reason,
        ]);
        try {
            $this->recordAudit($id, 'delete', $adminId, $adminAccount, $status, $status, $reason);
        } catch (\Throwable $e) {
        }
        try {
            $this->writeTimeline($id, (int)$row['uid'], 'delete', $adminAccount, ['reason' => $reason]);
        } catch (\Throwable $e) {
        }
        return [
            'id' => $id,
            'deleted' => 1,
            'message' => '已删除（记录保留可恢复；不影响已开通商户）',
            'mer_id' => $merId,
            'mer_name' => (string)($row['mer_name'] ?? ''),
        ];
    }

    private function recordAudit(int $applyId, string $action, int $adminId, string $adminAccount,
                                 int $fromStatus, int $toStatus, string $reason = '',
                                 array $items = [], array $detail = []): void
    {
        try {
            Db::name(self::AUDIT_TABLE)->insert([
                'apply_id' => $applyId,
                'action' => mb_substr($action, 0, 20),
                'admin_id' => $adminId,
                'admin_account' => mb_substr($adminAccount, 0, 32),
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'reason' => mb_substr($reason, 0, 500),
                'items_json' => json_encode(array_values($items), JSON_UNESCAPED_UNICODE),
                'detail_json' => json_encode($detail, JSON_UNESCAPED_UNICODE),
                'ip' => (string)(app('request')->ip() ?: '0.0.0.0'),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 审计表未部署时降级为文件日志，不阻断审核主流程
            Log::warning('beta apply audit write fail #' . $applyId . ': ' . $e->getMessage());
        }
    }

    /** 旧时间线同写：保证 join 后台/小程序进度页仍能看到平台侧动作 */
    private function writeTimeline(int $applyId, int $uid, string $action, string $actor, array $detail = []): void
    {
        try {
            Db::name(self::TIMELINE_TABLE)->insert([
                'apply_id' => $applyId,
                'uid' => $uid,
                'action' => mb_substr($action, 0, 32),
                'actor' => mb_substr($actor, 0, 64),
                'detail' => json_encode($detail, JSON_UNESCAPED_UNICODE),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
        }
    }

    /** 审核结果通知：站内 + 订阅；失败只记日志，不影响审核返回 */
    private function notifyResult(array $row, string $result, string $remark, bool $existing): void
    {
        $uid = (int)($row['uid'] ?? 0);
        if ($uid <= 0) return;
        // P0 通知 1.0.267：统一事件派发（join.approved / join.returned / join.rejected）
        // 开关=1 且事件启用时由 NoticeDispatchService 接管（站内信含 event_key/dedupe/link）；=0 时走下方旧逻辑不变。
        try {
            $fresh = Db::name(self::TABLE)->where('id', (int)($row['id'] ?? 0))->find() ?: $row;
            $eventKey = $result === '已通过' ? 'join.approved' : ($result === '已驳回' ? 'join.rejected' : 'join.returned');
            $items = [];
            if (!empty($fresh['return_items_json'])) {
                $decoded = json_decode((string)$fresh['return_items_json'], true);
                if (is_array($decoded)) $items = array_values(array_filter(array_map('strval', $decoded)));
            }
            $reason = $result === '已驳回'
                ? (string)($fresh['reject_reason'] ?? '')
                : (string)($fresh['return_reason'] ?? '');
            if ($reason === '') $reason = $remark;
            $stageName = [1 => '主体与店铺', 2 => '资质与场地', 3 => '商品录入与开通'][(int)($fresh['return_stage'] ?? 0)] ?? '';
            $ctx = [
                'apply_id' => (int)($fresh['id'] ?? 0),
                'uid' => $uid,
                'mer_name' => (string)($fresh['mer_name'] ?? ''),
                'mer_id' => (int)($fresh['mer_id'] ?? 0),
                'result' => $result,
                'reason' => $reason,
                'items' => implode('、', $items),
                'return_stage' => (int)($fresh['return_stage'] ?? 0),
                'stage_name' => $stageName,
                'return_time' => (string)($fresh['return_time'] ?? ''),
                'reject_time' => (string)($fresh['reject_time'] ?? ''),
                'audit_time' => date('Y-m-d H:i:s'),
                'login_hint' => '请使用申请手机号登录；初始密码请联系平台审核员获取。',
                'resubmit_count' => (int)($fresh['resubmit_count'] ?? 0),
            ];
            if (\app\common\services\meishida\NoticeDispatchService::fire($eventKey, $ctx)) {
                // 保留旧订阅消息链（真实微信订阅，失败不影响主流程）：v2 接管站内信后旧 auditResult 不再调用，
                // 但入驻审核结果订阅（merchant_audit，配置 page 已修正为 apply-status）作为既有能力保留。
                // 说明：P0 的 v2 订阅适配器默认干跑；若未来开启 msd_notify_v2_subscribe_send=1，请先将
                //       join.* 事件的 channels.subscribe 置 0（或删本段），避免同一订阅双发。
                try {
                    $subRemark = $result === '已通过'
                        ? ('已开通商户（#' . (int)($fresh['mer_id'] ?? 0) . '）')
                        : ($reason !== '' ? mb_substr($reason, 0, 20) : '资料审核完成');
                    app()->make(\app\common\services\meishida\SubscribeNotifyService::class)->dispatch(
                        'merchant_audit',
                        $uid,
                        (string)($fresh['id'] ?? 0),
                        ['audit' => [
                            'remark' => $subRemark,
                            'result' => $result,
                            'object' => mb_substr((string)($fresh['mer_name'] ?? ''), 0, 10) ?: '入驻申请',
                            'time' => date('Y-m-d H:i'),
                            'content' => '入驻申请审核',
                        ]],
                        // 1.0.269：显式事件提示 → v2 真发阶段旧链跳过（skip_v2_takeover），避免双发
                        (string)$eventKey
                    );
                } catch (\Throwable $e) {
                    Log::warning('notify v2 join legacy subscribe fail #' . (int)($row['id'] ?? 0) . ': ' . $e->getMessage());
                }
                return;
            }
        } catch (\Throwable $e) {
            Log::warning('notify v2 dispatch fail #' . (int)($row['id'] ?? 0) . ': ' . $e->getMessage());
        }
        try {
            $object = mb_substr((string)($row['mer_name'] ?? ''), 0, 30) ?: '入驻申请';
            app()->make(NoticeCenterService::class)->auditResult(
                $uid,
                $object,
                $result,
                '入驻申请审核',
                $remark,
                self::NOTICE_LINK,
                'merchant_audit'
            );
        } catch (\Throwable $e) {
            Log::warning('beta apply notice fail #' . (int)($row['id'] ?? 0) . ': ' . $e->getMessage());
        }
    }

    /** 审核开通后同步买家联系方式：只补空记录，不覆盖商户后续在商户后台的修改 */
    private function syncMerchantContact(int $merId, array $row): void
    {
        if ($merId <= 0) return;
        try {
            if (Db::name('merchant_contact')->where('mer_id', $merId)->count()) return;
            app()->make(MerchantContactRepository::class)->save($merId, [
                'contact_phone' => (string)(($row['contact_phone'] ?? '') ?: ($row['phone'] ?? '')),
                'contact_wechat' => (string)($row['contact_wechat'] ?? ''),
                'wechat_qr' => (string)($row['wechat_qr'] ?? ''),
                'service_time' => (string)($row['service_time'] ?? ''),
                'is_show' => (int)($row['contact_show'] ?? 0) === 1 ? 1 : 0,
            ]);
        } catch (\Throwable $e) {
            Log::warning('beta apply contact sync fail mer=' . $merId . ': ' . $e->getMessage());
        }
    }

    private function normalizeSla(int $slaHours): int
    {
        if ($slaHours <= 0) return self::SLA_HOURS;
        return min(720, max(1, $slaHours));
    }

    private function slaDeadline(int $slaHours): string
    {
        return date('Y-m-d H:i:s', time() - $this->normalizeSla($slaHours) * 3600);
    }
}
