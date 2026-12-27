<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线「分润设置」业务层（自然单中间 50% 的对象与比例）
// ----------------------------------------------------------------------
// 口径（老板 2026-12-27 拍板 / 设计稿 §5.2 / Task 3 brief）：
//   · 一条设置 = 商户 + 角色 + 对象 + 比例 + 选定方式 + 状态；同一商户「生效中 + 待审核」
//     合计 ≤ 50%（ProfitAssignRules::MAX_ASSIGN_RATE），超出拒绝。
//   · 商户提交（新建 / 改比例 / 停用）→ 待审核，不生效；平台通过后生效（只影响之后的新单）。
//   · 平台直建：search / auto 直接生效(2)；scan 仍走 待扫码(0) → 确认 → 生效(2)。
//   · 商户 scan：待扫码(0) → 扫码确认 → 待审核(1) → 平台审核通过 → 生效(2)。
//   · 生效行改比例：写 pending_ratio + pending_action='update'，旧 ratio 继续生效；
//     生效行停用：pending_action='stop'（审核通过才置 4）。
//   · 校验失败一律抛 ValidateException，消息即用户文案。
//   · 每次写操作调用 V6WriteSupport::audit('profit.assign.' . $action, ...)，
//     action ∈ create | update | stop | approve | reject | scan_bind。
// 纪律：
//   1) mer_id 由调用方（控制器）从登录态/平台入参校验后传入；本层不读请求里的 mer_id；
//   2) 写操作统一在事务内先锁商户行（lockMerchant）再算额度，防并发超 50%；
//   3) 不返回/不落库完整手机号（只存 phone_masked）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\ProfitAssignRepository;
use app\common\repositories\meishida\ProfitAssignRules;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteSupport;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class ProfitAssignService
{
    /** 用户文案（brief 锁定，不得改动） */
    public const MSG_ROLE = '请选择有效的分润角色';
    public const MSG_RATIO = '分润比例必须在 0–50% 之间';
    public const MSG_SUM = '分润比例合计不能超过 50%';
    public const MSG_DUP = '该对象已在本店分润设置中';
    public const MSG_ROLE_TAKEN = '该角色已设置给此对象，请修改已有设置';

    /** 其它业务文案 */
    public const MSG_NOT_FOUND = '设置不存在';
    public const MSG_MODE = '请选择有效的选定方式';
    public const MSG_TARGET_REQUIRED = '请选择分润对象';
    public const MSG_TARGET_NOT_FOUND = '所选账号不存在';
    public const MSG_TARGET_ROLE = '所选账号未拥有该角色，请重新选择';
    public const MSG_AUTO_NO_TARGET = '自动归因模式无需选择对象';
    public const MSG_SCAN_NO_TARGET = '扫码绑定模式无需选择对象';
    public const MSG_REJECT_REMARK = '驳回时必须填写原因';
    public const MSG_SCAN_INVALID = '绑定码无效或已使用';
    public const MSG_SCAN_USED = '绑定码已使用或已失效';
    public const MSG_SCAN_EXPIRED = '绑定码已过期，请联系商户重新生成';
    public const MSG_SCAN_ROLE = '当前账号未拥有该分润角色，无法绑定';
    public const MSG_MERCHANT_REQUIRED = '请选择商户';
    public const MSG_MERCHANT_NOT_FOUND = '商户不存在';

    /** 审计动作白名单（与 brief 一致） */
    public const AUDIT_ACTIONS = ['create', 'update', 'stop', 'approve', 'reject', 'scan_bind'];

    /** @var ProfitAssignRepository */
    private $repo;

    public function __construct(?ProfitAssignRepository $repo = null)
    {
        $this->repo = $repo ?: new ProfitAssignRepository();
    }

    // ==================================================================
    // 读：额度 / 角色 / 候选 / 列表
    // ==================================================================

    /** 商户已占用额度（%），排除 $excludeId 自身 */
    public function committed(int $merId, int $excludeId = 0): float
    {
        return $this->repo->committed($merId, $excludeId);
    }

    /** 启用角色列表（排除 platform / merchant） */
    public function roleList(): array
    {
        return $this->repo->roleTypes();
    }

    /** 候选对象搜索（只列拥有该角色有效绑定的账号；手机号打码） */
    public function searchCandidates(string $roleKey, string $keyword, int $limit = 20): array
    {
        $roleKey = trim($roleKey);
        $this->validateRole($roleKey);
        if ($limit <= 0) {
            $limit = 20;
        }
        $limit = min(50, $limit);
        return $this->repo->searchCandidates($roleKey, trim($keyword), $limit);
    }

    /** 商户端列表：{list, used_ratio, max_ratio:50} */
    public function listForMerchant(int $merId): array
    {
        $rows = $this->repo->merchantRows($merId);
        $roleNames = $this->roleNameMap();
        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->shapeRow($r, $roleNames);
        }
        return [
            'list' => $list,
            'used_ratio' => $this->repo->committed($merId, 0),
            'max_ratio' => (float)ProfitAssignRules::MAX_ASSIGN_RATE,
        ];
    }

    /** 平台端分页列表 + 待审核数 */
    public function listForPlatform(array $filters, int $page, int $size): array
    {
        $page = max(1, $page);
        $size = max(1, min(100, $size));
        $f = [
            'status' => $filters['status'] ?? '',
            'mer_id' => (int)($filters['mer_id'] ?? 0),
        ];
        $res = $this->repo->platformList($f, $page, $size);
        $roleNames = $this->roleNameMap();
        $list = [];
        foreach ($res['list'] as $r) {
            $item = $this->shapeRow($r, $roleNames);
            $merName = trim((string)($r['mer_name'] ?? ''));
            if ($merName === '') {
                $merName = trim((string)($r['mer_real_name'] ?? ''));
            }
            $item['mer_name'] = $merName;
            $list[] = $item;
        }
        return [
            'list' => $list,
            'total' => (int)$res['total'],
            'page' => $page,
            'pageSize' => $size,
            'pending_count' => $this->repo->pendingCount(),
            'summary' => $this->repo->statusCounts(),
            'max_ratio' => (float)ProfitAssignRules::MAX_ASSIGN_RATE,
        ];
    }

    // ==================================================================
    // 写：商户提交（新建 / 改比例 / 停用）
    // ==================================================================

    /**
     * 商户新建分润设置（search/auto → status=1 待审核；scan → status=0 待扫码）
     * @param int $merId 只来自商户登录态
     * @return array{id:int,status:int,scan_code?:string,scan_expired_at?:?string}
     */
    public function submitByMerchant(int $merId, int $operatorUid, array $input): array
    {
        return $this->createInternal($merId, $operatorUid, $input, ProfitAssignRepository::SOURCE_MERCHANT, false);
    }

    /**
     * 商户修改比例：待审核行直接改 ratio；生效行走 pending_ratio + pending_action='update'（旧 ratio 继续生效）
     * @return array{id:int,pending_action:string}
     */
    public function submitUpdate(int $merId, int $operatorUid, int $id, float $ratio): array
    {
        $ratio = $this->validateRatio($ratio);
        $this->findOwned($merId, $id);

        return Db::transaction(function () use ($merId, $operatorUid, $id, $ratio) {
            $this->repo->lockMerchant($merId);
            $row = $this->repo->find($id, true);
            if (!$row || (int)$row['mer_id'] !== $merId) {
                throw new ValidateException(self::MSG_NOT_FOUND);
            }
            $status = (int)$row['status'];
            $now = date('Y-m-d H:i:s');
            $before = $this->rowSnapshot($row);

            if ($status === ProfitAssignRepository::ST_PENDING_AUDIT) {
                $this->assertCap($merId, $ratio, $id);
                $patch = ['ratio' => $this->fmtRatio($ratio), 'updated_at' => $now];
                $this->repo->updateRow($id, $patch);
                $after = $this->rowSnapshot(array_merge($row, $patch));
                $this->writeAudit('update', $id, $merId, $before, $after, 'merchant', $operatorUid, '修改待审核分润设置比例');
                return ['id' => $id, 'pending_action' => 'update'];
            }

            if ($status === ProfitAssignRepository::ST_EFFECTIVE) {
                if ((string)$row['pending_action'] === ProfitAssignRepository::PENDING_STOP) {
                    throw new ValidateException('该设置正在停用审核中，暂不能修改比例');
                }
                $this->assertCap($merId, $ratio, $id);
                $patch = [
                    'pending_ratio' => $this->fmtRatio($ratio),
                    'pending_action' => ProfitAssignRepository::PENDING_UPDATE,
                    'updated_at' => $now,
                ];
                $this->repo->updateRow($id, $patch);
                $after = $this->rowSnapshot(array_merge($row, $patch));
                $this->writeAudit('update', $id, $merId, $before, $after, 'merchant', $operatorUid, '提交修改比例（待平台审核）');
                return ['id' => $id, 'pending_action' => 'update'];
            }

            throw new ValidateException('当前状态不可修改比例');
        });
    }

    /**
     * 商户停用：生效行 → pending_action='stop'（待审核）；待审核/待扫码行 → 直接 status=4（撤回）
     * @return array{id:int,pending_action:string}
     */
    public function submitStop(int $merId, int $operatorUid, int $id): array
    {
        $this->findOwned($merId, $id);

        return Db::transaction(function () use ($merId, $operatorUid, $id) {
            $this->repo->lockMerchant($merId);
            $row = $this->repo->find($id, true);
            if (!$row || (int)$row['mer_id'] !== $merId) {
                throw new ValidateException(self::MSG_NOT_FOUND);
            }
            $status = (int)$row['status'];
            $now = date('Y-m-d H:i:s');
            $before = $this->rowSnapshot($row);

            if ($status === ProfitAssignRepository::ST_EFFECTIVE) {
                if ((string)$row['pending_action'] === ProfitAssignRepository::PENDING_STOP) {
                    return ['id' => $id, 'pending_action' => 'stop'];
                }
                $patch = [
                    'pending_action' => ProfitAssignRepository::PENDING_STOP,
                    'pending_ratio' => null,
                    'updated_at' => $now,
                ];
                $this->repo->updateRow($id, $patch);
                $after = $this->rowSnapshot(array_merge($row, $patch));
                $this->writeAudit('stop', $id, $merId, $before, $after, 'merchant', $operatorUid, '提交停用分润设置（待平台审核）');
                return ['id' => $id, 'pending_action' => 'stop'];
            }

            if ($status === ProfitAssignRepository::ST_PENDING_AUDIT
                || $status === ProfitAssignRepository::ST_PENDING_SCAN) {
                $patch = [
                    'status' => ProfitAssignRepository::ST_STOPPED,
                    'pending_action' => '',
                    'pending_ratio' => null,
                    'updated_at' => $now,
                ];
                $this->repo->updateRow($id, $patch);
                $after = $this->rowSnapshot(array_merge($row, $patch));
                $this->writeAudit('stop', $id, $merId, $before, $after, 'merchant', $operatorUid, '撤回未生效的分润设置');
                return ['id' => $id, 'pending_action' => 'stop'];
            }

            throw new ValidateException('当前状态不可停用');
        });
    }

    // ==================================================================
    // 写：平台直建 / 审核 / 停用
    // ==================================================================

    /**
     * 平台新建分润设置（search/auto 直接 status=2 生效；scan → status=0 待扫码，确认后直接 2）
     * @param int $merId 平台入参（控制器已校验 >0）
     */
    public function createByPlatform(int $merId, int $operatorUid, array $input): array
    {
        if ($merId <= 0) {
            throw new ValidateException(self::MSG_MERCHANT_REQUIRED);
        }
        $mer = $this->repo->merchantInfo($merId);
        if (!$mer || (int)$mer['is_del'] !== 0) {
            throw new ValidateException(self::MSG_MERCHANT_NOT_FOUND);
        }
        return $this->createInternal($merId, $operatorUid, $input, ProfitAssignRepository::SOURCE_PLATFORM, true);
    }

    /**
     * 平台审核：
     *   · status=1（待审核新建）：approve → status=2（写 effective_at）；reject → status=3
     *   · status=2 且 pending_action=update：approve → ratio=pending_ratio、清 pending、effective_at=now；
     *     reject → 清 pending（旧 ratio 继续生效，status 仍 2）
     *   · status=2 且 pending_action=stop：approve → status=4；reject → 清 pending
     * 驳回必须填 remark。
     * @return array{id:int,status:int}
     */
    public function audit(int $id, bool $approve, int $auditorUid, string $remark): array
    {
        $remark = $this->cut($remark, 255);
        if (!$approve && $remark === '') {
            throw new ValidateException(self::MSG_REJECT_REMARK);
        }
        $pre = $id > 0 ? $this->repo->find($id) : null;
        if (!$pre) {
            throw new ValidateException(self::MSG_NOT_FOUND);
        }
        $merId = (int)$pre['mer_id'];

        return Db::transaction(function () use ($id, $approve, $auditorUid, $remark, $merId) {
            $this->repo->lockMerchant($merId);
            $row = $this->repo->find($id, true);
            if (!$row) {
                throw new ValidateException(self::MSG_NOT_FOUND);
            }
            $status = (int)$row['status'];
            $pa = (string)($row['pending_action'] ?? '');
            $now = date('Y-m-d H:i:s');
            $before = $this->rowSnapshot($row);
            $patch = [
                'audited_by' => $auditorUid,
                'audited_at' => $now,
                'audit_remark' => $remark,
                'updated_at' => $now,
            ];

            if ($status === ProfitAssignRepository::ST_PENDING_AUDIT) {
                if ($approve) {
                    // 通过前复核合计上限（避免提交后其它行变化导致超额）
                    $this->assertCap($merId, (float)$row['ratio'], $id);
                    $patch['status'] = ProfitAssignRepository::ST_EFFECTIVE;
                    $patch['effective_at'] = $now;
                } else {
                    $patch['status'] = ProfitAssignRepository::ST_REJECTED;
                }
                $patch['pending_action'] = '';
                $patch['pending_ratio'] = null;
                if (!$approve) {
                    // W1-S2-4：驳回留可读痕迹（商户端列表回 rejected_remark / rejected_at）
                    $patch['rejected_remark'] = $remark;
                    $patch['rejected_at'] = $now;
                } else {
                    $patch['rejected_remark'] = '';
                    $patch['rejected_at'] = null;
                }
            } elseif ($status === ProfitAssignRepository::ST_EFFECTIVE
                && ($pa === ProfitAssignRepository::PENDING_UPDATE || $pa === ProfitAssignRepository::PENDING_STOP)) {
                if ($approve) {
                    if ($pa === ProfitAssignRepository::PENDING_UPDATE) {
                        $newRatio = $row['pending_ratio'] !== null ? (float)$row['pending_ratio'] : (float)$row['ratio'];
                        // 通过前复核上限（committed 按当前生效 ratio 计入；排除自身）
                        $this->assertCap($merId, $newRatio, $id);
                        $patch['ratio'] = $this->fmtRatio($newRatio);
                        $patch['effective_at'] = $now;
                    } else {
                        $patch['status'] = ProfitAssignRepository::ST_STOPPED;
                    }
                    $patch['rejected_remark'] = '';
                    $patch['rejected_at'] = null;
                } else {
                    // 驳回：清 pending、旧 ratio 继续生效；留最近一次驳回痕迹
                    $patch['rejected_remark'] = $remark;
                    $patch['rejected_at'] = $now;
                }
                $patch['pending_action'] = '';
                $patch['pending_ratio'] = null;
            } else {
                throw new ValidateException('当前状态不可审核');
            }

            $this->repo->updateRow($id, $patch);
            $after = $this->rowSnapshot(array_merge($row, $patch));
            $this->writeAudit(
                $approve ? 'approve' : 'reject',
                $id,
                $merId,
                $before,
                $after,
                'platform',
                $auditorUid,
                $approve ? '平台审核通过' : ('平台驳回：' . $remark)
            );
            return ['id' => $id, 'status' => (int)$after['status']];
        });
    }

    /** 平台立即停用（status=4；清 pending；已停用幂等返回；已驳回不可停用） */
    public function stopByPlatform(int $id, int $operatorUid): array
    {
        $pre = $id > 0 ? $this->repo->find($id) : null;
        if (!$pre) {
            throw new ValidateException(self::MSG_NOT_FOUND);
        }
        $merId = (int)$pre['mer_id'];

        return Db::transaction(function () use ($id, $operatorUid, $merId) {
            $this->repo->lockMerchant($merId);
            $row = $this->repo->find($id, true);
            if (!$row) {
                throw new ValidateException(self::MSG_NOT_FOUND);
            }
            $status = (int)$row['status'];
            if ($status === ProfitAssignRepository::ST_STOPPED) {
                return ['id' => $id, 'status' => ProfitAssignRepository::ST_STOPPED];
            }
            if ($status === ProfitAssignRepository::ST_REJECTED) {
                throw new ValidateException('已驳回的设置不能停用');
            }
            $now = date('Y-m-d H:i:s');
            $before = $this->rowSnapshot($row);
            $patch = [
                'status' => ProfitAssignRepository::ST_STOPPED,
                'pending_action' => '',
                'pending_ratio' => null,
                'updated_at' => $now,
            ];
            $this->repo->updateRow($id, $patch);
            $after = $this->rowSnapshot(array_merge($row, $patch));
            $this->writeAudit('stop', $id, $merId, $before, $after, 'platform', $operatorUid, '平台停用分润设置');
            return ['id' => $id, 'status' => ProfitAssignRepository::ST_STOPPED];
        });
    }

    // ==================================================================
    // 写：扫码绑定（用户端）
    // ==================================================================

    /**
     * 扫码确认绑定：回填 target_uid / target_name / phone_masked；
     * 商户来源 → status=1（待审核）；平台来源 → status=2（直接生效，写 effective_at）。
     * @return array{id:int,status:int}
     */
    public function confirmScan(string $code, int $uid): array
    {
        $code = strtoupper(trim($code));
        if ($code === '' || $uid <= 0) {
            throw new ValidateException(self::MSG_SCAN_INVALID);
        }
        $pre = $this->repo->findByScanCode($code);
        if (!$pre) {
            throw new ValidateException(self::MSG_SCAN_INVALID);
        }
        if ((int)$pre['status'] !== ProfitAssignRepository::ST_PENDING_SCAN) {
            throw new ValidateException(self::MSG_SCAN_USED);
        }
        if (!empty($pre['scan_expired_at']) && strtotime((string)$pre['scan_expired_at']) < time()) {
            throw new ValidateException(self::MSG_SCAN_EXPIRED);
        }
        $roleKey = (string)$pre['role_key'];
        $this->validateRole($roleKey);
        if (!$this->repo->hasRoleBinding($uid, $roleKey)) {
            throw new ValidateException(self::MSG_SCAN_ROLE);
        }
        $user = $this->repo->userInfo($uid);
        if (!$user) {
            throw new ValidateException(self::MSG_TARGET_NOT_FOUND);
        }
        $merId = (int)$pre['mer_id'];
        $targetName = $user['nickname'] !== '' ? $user['nickname'] : ('用户' . $uid);
        $phoneMasked = V6Support::maskPhone($user['phone']);

        return Db::transaction(function () use ($code, $uid, $merId, $targetName, $phoneMasked) {
            $this->repo->lockMerchant($merId);
            $row = $this->repo->findByScanCode($code, true);
            if (!$row) {
                throw new ValidateException(self::MSG_SCAN_INVALID);
            }
            if ((int)$row['status'] !== ProfitAssignRepository::ST_PENDING_SCAN) {
                throw new ValidateException(self::MSG_SCAN_USED);
            }
            if (!empty($row['scan_expired_at']) && strtotime((string)$row['scan_expired_at']) < time()) {
                throw new ValidateException(self::MSG_SCAN_EXPIRED);
            }
            $id = (int)$row['id'];
            if ($this->repo->duplicateExists($merId, (string)$row['role_key'], $uid, $id)
                || $this->repo->roleConflictExists($merId, (string)$row['role_key'], $uid, ProfitAssignRepository::MODE_SCAN, $id)) {
                throw new ValidateException(self::MSG_DUP);
            }
            $this->assertCap($merId, (float)$row['ratio'], $id);

            $now = date('Y-m-d H:i:s');
            $isPlatform = ((string)$row['source'] === ProfitAssignRepository::SOURCE_PLATFORM);
            $newStatus = $isPlatform
                ? ProfitAssignRepository::ST_EFFECTIVE
                : ProfitAssignRepository::ST_PENDING_AUDIT;
            $before = $this->rowSnapshot($row);
            $patch = [
                'target_uid' => $uid,
                'target_name' => $targetName,
                'phone_masked' => $phoneMasked,
                'status' => $newStatus,
                'effective_at' => $isPlatform ? $now : null,
                'updated_at' => $now,
            ];
            $this->repo->updateRow($id, $patch);
            $after = $this->rowSnapshot(array_merge($row, $patch));
            $this->writeAudit('scan_bind', $id, $merId, $before, $after, 'api', $uid, '扫码确认绑定分润对象');
            return ['id' => $id, 'status' => $newStatus];
        });
    }

    /**
     * 扫码落地预览（登录用户）：商户名 / 角色 / 比例 / 是否可绑（当前账号是否拥有该角色有效绑定）
     */
    public function scanPreview(string $code, int $uid): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            throw new ValidateException(self::MSG_SCAN_INVALID);
        }
        $row = $this->repo->findByScanCode($code);
        if (!$row) {
            throw new ValidateException(self::MSG_SCAN_INVALID);
        }
        if ((int)$row['status'] !== ProfitAssignRepository::ST_PENDING_SCAN) {
            throw new ValidateException(self::MSG_SCAN_USED);
        }
        if (!empty($row['scan_expired_at']) && strtotime((string)$row['scan_expired_at']) < time()) {
            throw new ValidateException(self::MSG_SCAN_EXPIRED);
        }
        $mer = $this->repo->merchantInfo((int)$row['mer_id']);
        $role = $this->repo->roleType((string)$row['role_key']);
        $bindable = $role !== null && $uid > 0 && $this->repo->hasRoleBinding($uid, (string)$row['role_key']);
        return [
            'id' => (int)$row['id'],
            'mer_id' => (int)$row['mer_id'],
            'mer_name' => $mer ? (string)$mer['mer_name'] : '',
            'role_key' => (string)$row['role_key'],
            'role_name' => $role ? (string)$role['role_name'] : '',
            'ratio' => (float)$row['ratio'],
            'bind_mode' => ProfitAssignRepository::MODE_SCAN,
            'bindable' => $bindable,
            'status' => (int)$row['status'],
            'expires_at' => (string)($row['scan_expired_at'] ?? ''),
        ];
    }

    // ==================================================================
    // 内部：新建（商户 / 平台共用）
    // ==================================================================

    private function createInternal(int $merId, int $operatorUid, array $input, string $source, bool $isPlatform): array
    {
        if ($merId <= 0) {
            throw new ValidateException($isPlatform ? self::MSG_MERCHANT_REQUIRED : '未绑定商户');
        }
        $roleKey = trim((string)($input['role_key'] ?? ''));
        $bindMode = trim((string)($input['bind_mode'] ?? ''));
        $targetUid = (int)($input['target_uid'] ?? 0);
        $ratio = $this->validateRatio($input['ratio'] ?? null);
        $this->validateRole($roleKey);
        if (!in_array($bindMode, [
            ProfitAssignRepository::MODE_SEARCH,
            ProfitAssignRepository::MODE_SCAN,
            ProfitAssignRepository::MODE_AUTO,
        ], true)) {
            throw new ValidateException(self::MSG_MODE);
        }

        $targetName = '';
        $phoneMasked = '';
        if ($bindMode === ProfitAssignRepository::MODE_SEARCH) {
            if ($targetUid <= 0) {
                throw new ValidateException(self::MSG_TARGET_REQUIRED);
            }
            $user = $this->repo->userInfo($targetUid);
            if (!$user) {
                throw new ValidateException(self::MSG_TARGET_NOT_FOUND);
            }
            if (!$this->repo->hasRoleBinding($targetUid, $roleKey)) {
                throw new ValidateException(self::MSG_TARGET_ROLE);
            }
            $targetName = $user['nickname'] !== '' ? $user['nickname'] : ('用户' . $targetUid);
            $phoneMasked = V6Support::maskPhone($user['phone']);
        } elseif ($bindMode === ProfitAssignRepository::MODE_AUTO) {
            if ($targetUid !== 0) {
                throw new ValidateException(self::MSG_AUTO_NO_TARGET);
            }
        } elseif ($bindMode === ProfitAssignRepository::MODE_SCAN) {
            if ($targetUid !== 0) {
                throw new ValidateException(self::MSG_SCAN_NO_TARGET);
            }
        }

        $isScan = ($bindMode === ProfitAssignRepository::MODE_SCAN);
        $now = date('Y-m-d H:i:s');
        $remark = $this->cut((string)($input['remark'] ?? ''), 255);

        $res = Db::transaction(function () use (
            $merId,
            $operatorUid,
            $roleKey,
            $bindMode,
            $targetUid,
            $ratio,
            $source,
            $isPlatform,
            $isScan,
            $targetName,
            $phoneMasked,
            $remark,
            $now
        ) {
            $this->repo->lockMerchant($merId);

            if ($bindMode === ProfitAssignRepository::MODE_SEARCH
                && $this->repo->duplicateExists($merId, $roleKey, $targetUid, 0)) {
                throw new ValidateException(self::MSG_DUP);
            }
            // W1-B：同商户 + 同 role_key 冲突（同对象 / 任一方为 auto 自动归因）一律拒绝，
            // 避免同 role_key+uid 多行导致快照同键、入账被幂等吞掉与退款倒挂。
            $conflictUid = $bindMode === ProfitAssignRepository::MODE_SEARCH ? $targetUid : 0;
            if ($this->repo->roleConflictExists($merId, $roleKey, $conflictUid, $bindMode, 0)) {
                throw new ValidateException(self::MSG_ROLE_TAKEN);
            }
            $this->assertCap($merId, $ratio, 0);

            $scanCode = '';
            $scanExpiredAt = null;
            if ($isScan) {
                $scanCode = $this->newScanCode();
                $scanExpiredAt = date('Y-m-d H:i:s', time() + ProfitAssignRepository::SCAN_TTL_HOURS * 3600);
            }

            if ($isScan) {
                $status = ProfitAssignRepository::ST_PENDING_SCAN;
            } elseif ($isPlatform) {
                $status = ProfitAssignRepository::ST_EFFECTIVE;
            } else {
                $status = ProfitAssignRepository::ST_PENDING_AUDIT;
            }

            $row = [
                'mer_id' => $merId,
                'role_key' => $roleKey,
                'target_uid' => $bindMode === ProfitAssignRepository::MODE_SEARCH ? $targetUid : 0,
                'target_name' => $bindMode === ProfitAssignRepository::MODE_SEARCH ? $targetName : '',
                'phone_masked' => $bindMode === ProfitAssignRepository::MODE_SEARCH ? $phoneMasked : '',
                'ratio' => $this->fmtRatio($ratio),
                'pending_ratio' => null,
                'pending_action' => '',
                'bind_mode' => $bindMode,
                'status' => $status,
                'source' => $source,
                'applied_by' => $operatorUid,
                'audited_by' => 0,
                'audited_at' => null,
                'audit_remark' => '',
                'scan_code' => $scanCode,
                'scan_expired_at' => $scanExpiredAt,
                'effective_at' => $status === ProfitAssignRepository::ST_EFFECTIVE ? $now : null,
                'remark' => $remark,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $id = $this->repo->insert($row);
            $after = $this->rowSnapshot(array_merge($row, ['id' => $id]));
            $this->writeAudit(
                'create',
                $id,
                $merId,
                [],
                $after,
                $isPlatform ? 'platform' : 'merchant',
                $operatorUid,
                $isScan ? '新建扫码绑定分润设置' : '新建分润设置'
            );
            return ['id' => $id, 'status' => $status, 'scan_code' => $scanCode, 'scan_expired_at' => $scanExpiredAt];
        });

        $out = ['id' => (int)$res['id'], 'status' => (int)$res['status']];
        if ($isScan) {
            $out['scan_code'] = (string)$res['scan_code'];
            $out['scan_expired_at'] = $res['scan_expired_at'];
        }
        return $out;
    }

    // ==================================================================
    // 内部：校验 / 额度 / 工具
    // ==================================================================

    private function validateRole(string $roleKey): array
    {
        $role = $this->repo->roleType($roleKey);
        if (!$role) {
            throw new ValidateException(self::MSG_ROLE);
        }
        return $role;
    }

    /** 比例：> 0 且 ≤ 50（两位小数；超界/非数字抛 brief 锁定文案） */
    private function validateRatio($raw): float
    {
        if (is_string($raw)) {
            $raw = trim(str_replace('%', '', $raw));
        }
        if ($raw === null || $raw === '' || is_bool($raw) || !is_numeric($raw)) {
            throw new ValidateException(self::MSG_RATIO);
        }
        $v = (float)$raw;
        if (!is_finite($v) || $v <= 0 || $v > ProfitAssignRules::MAX_ASSIGN_RATE) {
            throw new ValidateException(self::MSG_RATIO);
        }
        $ratio = round($v, 2);
        if ($ratio <= 0 || $ratio > ProfitAssignRules::MAX_ASSIGN_RATE) {
            throw new ValidateException(self::MSG_RATIO);
        }
        return $ratio;
    }

    /** 合计上限：committed(排除自身) + 本次 ≤ 50.00（整数分比较） */
    private function assertCap(int $merId, float $newRatio, int $excludeId = 0): void
    {
        $usedCents = (int)round($this->repo->committed($merId, $excludeId) * 100);
        $newCents = (int)round($newRatio * 100);
        $maxCents = (int)round(ProfitAssignRules::MAX_ASSIGN_RATE * 100);
        if ($usedCents + $newCents > $maxCents) {
            throw new ValidateException(self::MSG_SUM);
        }
    }

    private function findOwned(int $merId, int $id): array
    {
        $row = ($id > 0 && $merId > 0) ? $this->repo->find($id) : null;
        if (!$row || (int)$row['mer_id'] !== $merId) {
            throw new ValidateException(self::MSG_NOT_FOUND);
        }
        return $row;
    }

    private function newScanCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $max = strlen($alphabet) - 1;
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, $max)];
            }
            if (!$this->repo->scanCodeExists($code)) {
                return $code;
            }
        }
        throw new \RuntimeException('scan_code_generate_failed');
    }

    private function fmtRatio(float $ratio): string
    {
        return number_format($ratio, 2, '.', '');
    }

    private function roleNameMap(): array
    {
        $map = [];
        foreach ($this->repo->roleTypes() as $r) {
            $map[$r['role_key']] = $r['role_name'];
        }
        return $map;
    }

    /** 出参行（商户端 / 平台端共用；平台端另加 mer_name） */
    private function shapeRow(array $r, array $roleNames): array
    {
        $status = (int)$r['status'];
        $statusMap = [0 => '待扫码', 1 => '待审核', 2 => '生效', 3 => '已驳回', 4 => '已停用'];
        $modeMap = ['search' => '搜号选人', 'scan' => '扫码绑定', 'auto' => '自动归因'];
        $roleKey = (string)$r['role_key'];
        $mode = (string)$r['bind_mode'];
        $showScan = ($status === ProfitAssignRepository::ST_PENDING_SCAN);
        return [
            'id' => (int)$r['id'],
            'mer_id' => (int)$r['mer_id'],
            'role_key' => $roleKey,
            'role_name' => $roleNames[$roleKey] ?? $roleKey,
            'target_uid' => (int)$r['target_uid'],
            'target_name' => (string)$r['target_name'],
            'phone_masked' => (string)$r['phone_masked'],
            'ratio' => (float)$r['ratio'],
            'pending_ratio' => $r['pending_ratio'] !== null ? (float)$r['pending_ratio'] : null,
            'pending_action' => (string)$r['pending_action'],
            'bind_mode' => $mode,
            'bind_mode_text' => $modeMap[$mode] ?? $mode,
            'status' => $status,
            'status_text' => $statusMap[$status] ?? '未知',
            'source' => (string)$r['source'],
            'audited_by' => (int)$r['audited_by'],
            'audited_at' => $r['audited_at'] !== null ? (string)$r['audited_at'] : null,
            'audit_remark' => (string)$r['audit_remark'],
            'rejected_remark' => (string)($r['rejected_remark'] ?? ($status === 3 ? (string)$r['audit_remark'] : '')),
            'rejected_at' => ($r['rejected_at'] ?? null) !== null
                ? (string)$r['rejected_at']
                : ($status === 3 && $r['audited_at'] !== null ? (string)$r['audited_at'] : null),
            'scan_code' => $showScan ? (string)$r['scan_code'] : '',
            'scan_expired_at' => $showScan && $r['scan_expired_at'] !== null ? (string)$r['scan_expired_at'] : null,
            'effective_at' => $r['effective_at'] !== null ? (string)$r['effective_at'] : null,
            'remark' => (string)$r['remark'],
            'created_at' => (string)$r['created_at'],
            'updated_at' => (string)$r['updated_at'],
        ];
    }

    /** 审计快照（白名单字段；比例转 float、id 转 int） */
    private function rowSnapshot(array $row): array
    {
        $keys = [
            'id', 'mer_id', 'role_key', 'target_uid', 'target_name', 'ratio', 'pending_ratio',
            'pending_action', 'bind_mode', 'status', 'source', 'audit_remark',
            'scan_code', 'scan_expired_at', 'effective_at',
        ];
        $out = [];
        foreach ($keys as $k) {
            if (!array_key_exists($k, $row)) {
                continue;
            }
            $v = $row[$k];
            if (($k === 'ratio' || $k === 'pending_ratio') && $v !== null) {
                $v = (float)$v;
            }
            if ($k === 'id' || $k === 'mer_id' || $k === 'target_uid' || $k === 'status') {
                $v = (int)$v;
            }
            if ($k === 'scan_code') {
                // S3-3（fix wave 2 · E1）：审计快照不落明文绑定码（保留前 2 位 + ***；空值保持空）
                $s = (string)($v ?? '');
                $v = $s === '' ? '' : (mb_substr($s, 0, 2) . '***');
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /**
     * 写审计：V6WriteSupport::audit('profit.assign.' . $action, [...], $opt, ['domain'=>'profit','module'=>'assign','action'=>$action])
     * best-effort（失败不影响业务，与既有分润审计同策略）。
     */
    private function writeAudit(
        string $action,
        int $id,
        int $merId,
        array $before,
        array $after,
        string $scope,
        int $operatorUid,
        string $text
    ): void {
        if (!in_array($action, self::AUDIT_ACTIONS, true)) {
            return;
        }
        try {
            $opt = [
                'source' => $scope === 'platform'
                    ? AuditCodes::SRC_PLATFORM
                    : ($scope === 'api' ? AuditCodes::SRC_API : AuditCodes::SRC_MERCHANT),
                'operator' => $this->operatorSnapshot($scope, $operatorUid, $merId),
                'result' => AuditCodes::RESULT_OK,
            ];
            try {
                $request = app('request');
                $opt['ip'] = (string)$request->ip();
                $opt['ua'] = substr((string)$request->header('user-agent', ''), 0, 255);
            } catch (\Throwable $e) {
                // 无请求上下文（CLI）
            }
            V6WriteSupport::audit(
                'profit.assign.' . $action,
                [
                    'target' => ['type' => 'profit_assign', 'id' => $id, 'sn' => 'PA' . $id],
                    'before' => $before,
                    'after' => $after,
                    'merchant_id' => $merId,
                    'module' => 'assign',
                    'action' => $action,
                    'remark' => $this->cut($text, 255),
                ],
                $opt,
                ['domain' => 'profit', 'module' => 'assign', 'action' => $action]
            );
        } catch (\Throwable $e) {
            try {
                Log::error('[profit.assign] audit fail op=' . $action . ': ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }

    private function operatorSnapshot(string $scope, int $operatorUid, int $merId): array
    {
        if ($scope === 'api') {
            return [
                'type' => AuditCodes::OP_USER,
                'id' => $operatorUid,
                'account' => '',
                'name' => '',
                'role' => '',
                'merchant_id' => 0,
            ];
        }
        $admin = [];
        try {
            $admin = (array)app('request')->adminInfo();
        } catch (\Throwable $e) {
            $admin = [];
        }
        $account = (string)($admin['account'] ?? '');
        $name = (string)($admin['real_name'] ?? '');
        if ($name === '') {
            $name = $account;
        }
        if ($scope === 'platform') {
            return [
                'type' => AuditCodes::OP_PLATFORM_ADMIN,
                'id' => $operatorUid,
                'account' => $account,
                'name' => $name,
                'role' => '',
                'merchant_id' => 0,
            ];
        }
        return [
            'type' => AuditCodes::OP_MERCHANT_ADMIN,
            'id' => $operatorUid,
            'account' => $account,
            'name' => $name,
            'role' => '',
            'merchant_id' => $merId,
        ];
    }

    private function cut(string $s, int $max): string
    {
        $s = trim($s);
        if ($max <= 0) {
            return '';
        }
        return mb_strlen($s, 'UTF-8') > $max ? mb_substr($s, 0, $max, 'UTF-8') : $s;
    }
}
