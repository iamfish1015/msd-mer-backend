<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户身份打通 —— uid 绑定服务（入驻审核后置 + 自愈 + 回填）
// +----------------------------------------------------------------------
// | 目标：让「入驻时用的那个 C 端身份（eb_user.uid）」成为商户 PC 后台账号的唯一身份。
// |
// | 数据契约（三表关系）：
// |   eb_user.uid                       唯一身份（手机号/密码/微信扫码最终都落到这个 uid）
// |     └ eb_meishida_merchant_staff    商户归属：uid + mer_id + role(1店主/2员工) + role_key + is_owner
// |          └ eb_merchant_admin         PC 会话主体（pwd 密码载体）+ uid（本包新增）= 同一身份的 PC 入口
// |
// | 本服务的三个入口：
// |   1) onMerchantApproved()  入驻审核通过后置：一次事务内 建/绑 staff(店主) + 绑 admin.uid
// |   2) ensureAdminRow()      登录自愈：有 staff 归属但缺 admin 行时补建（老员工首次登录 PC）
// |   3) bindAdminUid()        回填/绑定单行：迁移与自愈共用
// |
// | 红线：
// |   · 不创建第二个身份：只做「同一 uid 的 PC 入口」，绝不新建 eb_user。
// |   · 不改权限语义：role=1 / role=2 原样保留；本服务只补 role_key / is_owner 标识。
// |   · 列可缺省：role_key / is_owner / admin.uid 若 DDL 尚未执行，自动跳过写该列（与 P0 补丁并行安全）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class MerchantUidBindService
{
    /** 场景：入驻审核通过 */
    public const SCENE_APPLY = 'apply';
    /** 场景：登录自愈 */
    public const SCENE_SELF_HEAL = 'self_heal';
    /** 场景：历史迁移/回填 */
    public const SCENE_BACKFILL = 'backfill';

    /** 自动补建的 admin 行密码占位（password_verify 必失败 → 只能走验证码/扫码登录） */
    public const PWD_PLACEHOLDER = '*v59_use_sms_login*';

    /** @var array|null staff 实际存在的列（惰性探测，避免 DDL 未执行时写列报错） */
    private $staffCols = null;
    /** @var bool|null eb_merchant_admin 是否已有 uid 列 */
    private $adminHasUid = null;

    // =================================================================
    // 1) 入驻审核通过后置：一次性把「申请人 uid」变成「这家店的店主 + PC 账号」
    // =================================================================

    /**
     * 入驻审核通过后调用（必须在调用方已有事务内调用；本方法不再开事务）。
     *
     * @param int    $merId 审核通过后新建/复用的商户 ID
     * @param int    $uid   入驻申请人的 C 端身份（eb_meishida_beta_apply.uid / merchant_intention.uid）
     * @param string $phone 申请手机号（用于 admin.account 与 phone）
     * @param array  $opts  scene / mer_name / operator
     * @return array{mer_id:int,uid:int,staff_id:int,admin_id:int,staff_created:bool,admin_created:bool,account:string}
     */
    public function onMerchantApproved(int $merId, int $uid, string $phone = '', array $opts = []): array
    {
        if ($merId <= 0) {
            throw new ValidateException('开通商户失败：商户 ID 无效');
        }
        if ($uid <= 0) {
            throw new ValidateException('开通商户失败：入驻申请未绑定账号（uid=0），请让商户重新登录后提交');
        }
        $scene = (string)($opts['scene'] ?? self::SCENE_APPLY);

        // 1.1 商户归属：写/更新店主 staff 行（uid + mer_id 唯一，天然幂等）
        $staff = $this->ensureOwnerStaff($merId, $uid, $opts);

        // 1.2 PC 账号：同一 uid 在这家店必须有且只有一份 merchant_admin（uid 列做锚）
        $admin = $this->ensureAdminRow($merId, $uid, 0, array_merge($opts, ['phone' => $phone]));

        // 1.3 审计：不打印手机号，只记 uid/mer_id（合规红线）
        try {
            Log::info('[v59.identity] merchant approved bound', [
                'scene'     => $scene,
                'mer_id'    => $merId,
                'uid'       => $uid,
                'staff_id'  => $staff['id'] ?? 0,
                'admin_id'  => $admin['merchant_admin_id'] ?? 0,
                'operator'  => (string)($opts['operator'] ?? ''),
            ]);
        } catch (\Throwable $e) {
            // 审计失败不影响主流程
        }

        return [
            'mer_id'         => $merId,
            'uid'            => $uid,
            'staff_id'       => (int)($staff['id'] ?? 0),
            'admin_id'       => (int)($admin['merchant_admin_id'] ?? 0),
            'staff_created'  => (bool)($staff['_created'] ?? false),
            'admin_created'  => (bool)($admin['_created'] ?? false),
            'account'        => (string)($admin['account'] ?? ''),
        ];
    }

    // =================================================================
    // 2) staff：店主归属（role=1 保留兼容 + role_key=owner + is_owner=1）
    // =================================================================

    /**
     * 写/更新这家店的店主 staff 行（幂等；uk_mer_uid 保证一店一 uid 一行）。
     */
    public function ensureOwnerStaff(int $merId, int $uid, array $opts = []): array
    {
        if ($merId <= 0 || $uid <= 0) {
            throw new ValidateException('商户归属参数无效');
        }
        $exists = Db::name('meishida_merchant_staff')
            ->where('mer_id', $merId)->where('uid', $uid)->find();

        $data = ['role' => 1, 'is_del' => 0];
        if ($this->hasStaffColumn('role_key')) {
            $data['role_key'] = 'owner';
        }
        if ($this->hasStaffColumn('is_owner')) {
            $data['is_owner'] = 1;
        }

        if ($exists) {
            Db::name('meishida_merchant_staff')->where('id', (int)$exists['id'])->update($data);
            return array_merge($exists, $data, ['id' => (int)$exists['id'], '_created' => false]);
        }

        $row = array_merge([
            'mer_id'      => $merId,
            'uid'         => $uid,
            'create_time' => time(),
        ], $data);
        // 并发下可能撞 uk_mer_uid：撞了就当已存在处理（幂等）
        try {
            $id = (int)Db::name('meishida_merchant_staff')->insertGetId($row);
        } catch (\Throwable $e) {
            $again = Db::name('meishida_merchant_staff')
                ->where('mer_id', $merId)->where('uid', $uid)->find();
            if (!$again) {
                throw $e;
            }
            return array_merge($again, ['id' => (int)$again['id'], '_created' => false]);
        }

        return array_merge($row, ['id' => $id, '_created' => true]);
    }

    /**
     * 该商户的店主 uid（0=尚未确定）。优先 is_owner=1，其次 role=1 最早行。
     */
    public function ownerUidOfMerchant(int $merId): int
    {
        if ($this->hasStaffColumn('is_owner')) {
            $uid = (int)Db::name('meishida_merchant_staff')
                ->where('mer_id', $merId)->where('is_del', 0)->where('is_owner', 1)
                ->order('id')->value('uid');
            if ($uid > 0) {
                return $uid;
            }
        }
        return (int)Db::name('meishida_merchant_staff')
            ->where('mer_id', $merId)->where('is_del', 0)->where('role', 1)
            ->order('id')->value('uid');
    }

    // =================================================================
    // 3) eb_merchant_admin：PC 账号（uid 锚 + 密码载体保留）
    // =================================================================

    /**
     * 取/建这家店这个 uid 的 PC 账号行（幂等）。
     * level：0=店主（PC 全权，绕过菜单裁剪）/ 1=员工（按权限码裁剪）
     */
    public function ensureAdminRow(int $merId, int $uid, int $level = 0, array $opts = []): array
    {
        $phone = trim((string)($opts['phone'] ?? ''));
        if ($phone === '') {
            $phone = (string)(Db::name('user')->where('uid', $uid)->value('phone') ?? '');
        }

        $row = null;
        if ($this->hasAdminUidColumn()) {
            $row = Db::name('merchant_admin')
                ->where('mer_id', $merId)->where('uid', $uid)->where('is_del', 0)->find();
        }
        if (!$row) {
            // 兼容：历史行还没有 uid（DDL 刚执行/未回填）→ 按 account=手机号认领
            if ($phone !== '') {
                $row = Db::name('merchant_admin')
                    ->where('mer_id', $merId)->where('account', $phone)->where('is_del', 0)->find();
            }
        }

        if ($row) {
            return $this->bindAdminUid((int)$row['merchant_admin_id'], $merId, $uid, $level, $opts)
                + ['_created' => false];
        }

        // 没有 → 新建（owner 一定有；员工首次登 PC 时自愈补建）
        $account = $this->pickAccount($merId, $uid, $phone);
        $insert = [
            'mer_id'     => $merId,
            'account'    => $account,
            'pwd'        => self::PWD_PLACEHOLDER, // 只能验证码/扫码登录；可在 PC「设置密码」自行设置
            'real_name'  => mb_substr((string)($opts['real_name'] ?? '店主'), 0, 16),
            'phone'      => $phone !== '' ? $phone : null,
            'level'      => $level,
            'roles'      => '',
            'is_del'     => 0,
            'status'     => 1,
            'create_time'=> date('Y-m-d H:i:s'),
        ];
        if ($this->hasAdminUidColumn()) {
            $insert['uid'] = $uid;
        }
        try {
            $adminId = (int)Db::name('merchant_admin')->insertGetId($insert);
        } catch (\Throwable $e) {
            $again = $this->hasAdminUidColumn()
                ? Db::name('merchant_admin')->where('mer_id', $merId)->where('uid', $uid)->find()
                : Db::name('merchant_admin')->where('mer_id', $merId)->where('account', $account)->find();
            if (!$again) {
                throw $e;
            }
            return array_merge($again, ['_created' => false]);
        }

        return array_merge($insert, ['merchant_admin_id' => $adminId, '_created' => true]);
    }

    /**
     * 把 uid / level（/ phone）绑到指定的 admin 行上。幂等、只补不覆盖非空值。
     */
    public function bindAdminUid(int $adminId, int $merId, int $uid, int $level = 0, array $opts = []): array
    {
        $row = Db::name('merchant_admin')->where('merchant_admin_id', $adminId)->find();
        if (!$row) {
            throw new ValidateException('商户 PC 账号不存在');
        }
        if ((int)$row['mer_id'] !== $merId) {
            // 防串店：一行 admin 只能属于一个 mer
            throw new ValidateException('商户 PC 账号与商户不匹配');
        }

        $patch = [];
        $conflict = false;
        if ($this->hasAdminUidColumn()) {
            $oldUid = (int)($row['uid'] ?? 0);
            if ($oldUid > 0 && $oldUid !== $uid) {
                // 防"身份被顶替"：已有 uid 的 PC 账号绝不改绑到另一个人；只记冲突，交人工处理
                $conflict = true;
                try {
                    Log::warning('[v59.identity] admin uid conflict, keep existing', [
                        'merchant_admin_id' => $adminId, 'mer_id' => $merId,
                        'existing_uid' => $oldUid, 'incoming_uid' => $uid,
                    ]);
                    $this->recordConflict($adminId, $merId, 'uid_conflict', $oldUid . ',' . $uid);
                } catch (\Throwable $e) {
                }
            } elseif ($oldUid === 0 || $row['uid'] === null) {
                $patch['uid'] = $uid;
            }
        }
        if ($level === 0 && (int)$row['level'] !== 0) {
            $patch['level'] = 0;
        }
        if ($level !== 0 && !isset($row['level'])) {
            $patch['level'] = $level;
        }
        if ((int)$row['status'] !== 1) {
            // 不擅自解禁被平台停用的账号
            unset($patch['status']);
        }
        if ((int)$row['is_del'] !== 0) {
            throw new ValidateException('商户 PC 账号已删除，不能绑定身份');
        }
        if ($patch) {
            Db::name('merchant_admin')->where('merchant_admin_id', $adminId)->update($patch);
        }

        return array_merge($row, $patch, [
            'merchant_admin_id' => $adminId,
            'mer_id'            => $merId,
            'uid'               => $conflict ? (int)$row['uid'] : $uid,
            '_conflict'         => $conflict,
        ]);
    }

    // =================================================================
    // 4) 内部工具
    // =================================================================

    /**
     * 选 account：手机号唯一则用手机号；同一手机号已属别家店时，用「手机号_merId」避免旧登录链歧义。
     */
    private function pickAccount(int $merId, int $uid, string $phone): string
    {
        if ($phone !== '') {
            $dup = Db::name('merchant_admin')
                ->where('account', $phone)->where('is_del', 0)
                ->where('mer_id', '<>', $merId)->count();
            if (!$dup) {
                return $phone;
            }
            return mb_substr($phone . '_' . $merId, 0, 32);
        }
        return mb_substr('m' . $merId . '_' . $uid, 0, 32);
    }

    /**
     * 记录冲突（表不存在时静默跳过；只记 id/uid，不记手机号）
     */
    private function recordConflict(int $adminId, int $merId, string $reason, string $uids): void
    {
        try {
            $exists = Db::query(
                'SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',
                ['eb_v59_admin_uid_conflict']
            );
            if (empty($exists)) {
                return;
            }
            Db::name('v59_admin_uid_conflict')->insert([
                'merchant_admin_id' => $adminId,
                'mer_id'            => $merId,
                'reason'            => $reason,
                'candidate_cnt'     => count(explode(',', $uids)),
                'candidate_uids'    => $uids,
                'suggestion_uid'    => 0,
                'merchant_alive'    => (int)(Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->count() > 0),
                'create_time'       => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 记录失败不影响主流程
        }
    }

    /** staff 表实际列（DDL 未执行时 role_key/is_owner 不写） */
    private function hasStaffColumn(string $column): bool
    {
        if ($this->staffCols === null) {
            $this->staffCols = [];
            try {
                $rows = Db::query(
                    'SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=?',
                    ['eb_meishida_merchant_staff']
                );
                foreach ($rows as $r) {
                    $this->staffCols[strtolower((string)($r['column_name'] ?? $r['COLUMN_NAME'] ?? ''))] = true;
                }
            } catch (\Throwable $e) {
                $this->staffCols = [];
            }
        }
        return isset($this->staffCols[strtolower($column)]);
    }

    /** eb_merchant_admin 是否已加 uid 列 */
    private function hasAdminUidColumn(): bool
    {
        if ($this->adminHasUid === null) {
            $this->adminHasUid = false;
            try {
                $rows = Db::query(
                    'SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?',
                    ['eb_merchant_admin', 'uid']
                );
                $this->adminHasUid = !empty($rows);
            } catch (\Throwable $e) {
                $this->adminHasUid = false;
            }
        }
        return $this->adminHasUid;
    }
}
