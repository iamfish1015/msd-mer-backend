<?php
// +----------------------------------------------------------------------
// | 每食达 P0：商户归属 / 角色绑定 后台写入口（校验 + 冲突拦截 + 中文留痕）
// | 范围：
// |  - 商户归属保存/停用：接 OwnerQualificationService（省/市合作期与资格、服务商资格、用户启用、商户启用）；
// |    转移必须原因；平台直营 owner_uid 恒 0；写 msd_operation_log(module=merchant_owner)，before/after 留痕。
// |  - 角色绑定保存/删除：白名单补 salesman（分销员）；P0 后台入口仅服务商/团长/分销员且默认全平台；
// |    商户级 service_provider 明确拒绝并引导去「商户归属」；province/city 引导去「区域合伙人」；
// |    校验用户启用、商户存在、重复/冲突生效绑定；写 msd_operation_log(module=role_binding)。
// | 说明：不修改 RoleBindingRepository::save 的内部调用链（RoleApply 审核 / RegionPartner assign 等零影响）；
// |       不改表结构；错误 message 不出现表名/DDL/开关 key；审计不落手机号。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\OperationLogRepository;
use app\common\repositories\meishida\RoleBindingRepository;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class OwnershipAdminService
{
    // ==================================================================
    // 商户归属
    // ==================================================================

    /**
     * 保存商户归属（新增 / 更新备注 / 转移）。
     * @param array $data mer_id,owner_type,owner_uid,effective_from,remark,transfer_reason,acquired_by_promoter_uid
     * @param array $admin ['admin_id'=>int,'account'=>string]
     */
    public function saveMerchantOwner(array $data, array $admin): array
    {
        $merId = (int)($data['mer_id'] ?? 0);
        if ($merId <= 0) throw new ValidateException('请选择商户');
        $merchant = Db::name('merchant')->where('mer_id', $merId)
            ->field('mer_id,mer_name,mer_city,is_del,status,mer_state')->find();
        if (!$merchant || (int)$merchant['is_del'] !== 0) {
            throw new ValidateException('商户不存在或已删除，请重新选择');
        }
        $ownerType = trim((string)($data['owner_type'] ?? ''));
        if (!isset(OwnershipMeta::OWNER_TYPE_LABELS[$ownerType])) {
            throw new ValidateException('归属类型不合法');
        }
        $qual = app()->make(OwnerQualificationService::class);
        $ownerUid = (int)($data['owner_uid'] ?? 0);
        $ownerLabel = '平台直营';
        if ($ownerType === 'platform') {
            // 平台直营：不选归属人；即使前端误传 owner_uid 也强制归零
            $ownerUid = 0;
        } else {
            if ($ownerUid <= 0) throw new ValidateException('请选择归属人');
            $user = $qual->loadUser($ownerUid);
            if (!$user) throw new ValidateException('归属人不存在，请重新选择');
            if ((int)($user['status'] ?? 0) !== 1) throw new ValidateException('该用户已停用，不可作为归属人');
            $check = $qual->check($ownerType, $ownerUid, $merId, $user);
            if (empty($check['qualified'])) {
                $reason = trim((string)($check['qualified_reason'] ?? ''));
                throw new ValidateException($reason !== '' ? $reason : '该用户暂不具备归属资格，请重新选择');
            }
            $ownerLabel = OwnershipMeta::userLabel($ownerUid,
                (string)($user['real_name'] ?? ''), (string)($user['nickname'] ?? ''));
        }

        $promoterUid = max(0, (int)($data['acquired_by_promoter_uid'] ?? 0));
        if ($promoterUid > 0 && !Db::name('meishida_promoter')->where('uid', $promoterUid)->where('status', 1)->count()) {
            throw new ValidateException('推广员不存在或已停用');
        }

        $remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 255);
        $reason = mb_substr(trim((string)($data['transfer_reason'] ?? '')), 0, 255);
        $effectiveFrom = $this->normalizeDate($data['effective_from'] ?? '');
        if ($effectiveFrom === '') $effectiveFrom = date('Y-m-d');
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $adminId = (int)($admin['admin_id'] ?? 0);
        $account = (string)($admin['account'] ?? '');

        $result = Db::transaction(function () use ($merId, $ownerType, $ownerUid, $promoterUid, $remark, $reason, $effectiveFrom, $now, $today) {
            // 锁当前生效归属，避免并发生成两条生效记录（P0 无唯一约束，应用层串行）
            $current = Db::name('meishida_merchant_owner')->where('mer_id', $merId)
                ->where('status', 1)->where('is_del', 0)->order('owner_id desc')->lock(true)->find();
            if ($current) {
                if ((string)$current['owner_type'] === $ownerType && (int)$current['owner_uid'] === $ownerUid) {
                    Db::name('meishida_merchant_owner')->where('owner_id', (int)$current['owner_id'])->update([
                        'acquired_by_promoter_uid' => $promoterUid,
                        'remark' => $remark !== '' ? $remark : (string)$current['remark'],
                        'update_time' => $now,
                    ]);
                    return ['action' => 'update', 'owner_id' => (int)$current['owner_id'],
                        'updated' => true, 'transferred' => false, 'previous_owner_id' => 0, 'before' => $current];
                }
                if ($reason === '') throw new ValidateException('转移商户归属必须填写原因');
                $newRemark = $remark !== '' ? $remark : $reason;
                Db::name('meishida_merchant_owner')->where('owner_id', (int)$current['owner_id'])->update([
                    'status' => 0, 'effective_to' => $today, 'update_time' => $now,
                ]);
                $newId = (int)Db::name('meishida_merchant_owner')->insertGetId([
                    'mer_id' => $merId,
                    'owner_type' => $ownerType,
                    'owner_uid' => $ownerUid,
                    'acquired_by_promoter_uid' => $promoterUid,
                    'source' => 'transfer',
                    'status' => 1,
                    'effective_from' => $effectiveFrom,
                    'effective_to' => null,
                    'remark' => $newRemark,
                    'create_time' => $now,
                    'update_time' => $now,
                    'is_del' => 0,
                ]);
                return ['action' => 'transfer', 'owner_id' => $newId, 'updated' => false,
                    'transferred' => true, 'previous_owner_id' => (int)$current['owner_id'], 'before' => $current];
            }
            $newId = (int)Db::name('meishida_merchant_owner')->insertGetId([
                'mer_id' => $merId,
                'owner_type' => $ownerType,
                'owner_uid' => $ownerUid,
                'acquired_by_promoter_uid' => $promoterUid,
                'source' => 'admin',
                'status' => 1,
                'effective_from' => $effectiveFrom,
                'effective_to' => null,
                'remark' => $remark,
                'create_time' => $now,
                'update_time' => $now,
                'is_del' => 0,
            ]);
            return ['action' => 'save', 'owner_id' => $newId, 'updated' => false,
                'transferred' => false, 'previous_owner_id' => 0, 'before' => null];
        });

        $action = (string)$result['action'];
        $merLabel = (string)$merchant['mer_name'] . '（#' . $merId . '）';
        $beforeLabel = $result['before'] ? $this->ownerLabelFromRow($result['before']) : '无';
        $sourceText = $action === 'transfer' ? '归属转移' : '管理员写入';
        if ($action === 'update') {
            $remarkText = '更新商户归属备注：' . $merLabel . ' · ' . $ownerLabel;
        } elseif ($action === 'transfer') {
            $remarkText = '转移商户归属：' . $merLabel . ' ' . $beforeLabel . ' → ' . $ownerLabel . '；原因：' . $reason;
        } else {
            $remarkText = '新增商户归属：' . $merLabel . ' → ' . $ownerLabel;
        }
        $this->audit($adminId, $account, 'merchant_owner', $action, (int)$result['owner_id'], $remarkText, [
            'owner_id' => (int)$result['owner_id'],
            'mer_id' => $merId,
            'mer_name' => (string)$merchant['mer_name'],
            'owner_type' => $ownerType,
            'owner_type_name' => OwnershipMeta::ownerTypeName($ownerType),
            'owner_uid' => $ownerUid,
            'owner_name' => $ownerLabel,
            'source' => $action === 'transfer' ? 'transfer' : 'admin',
            'source_text' => $sourceText,
            'effective_from' => $effectiveFrom,
            'transfer_reason' => $reason,
            'remark' => $remark,
            'before' => $result['before'] ? $this->ownerSnapshot($result['before']) : null,
        ]);

        return [
            'owner_id' => (int)$result['owner_id'],
            'transferred' => (bool)$result['transferred'],
            'previous_owner_id' => (int)$result['previous_owner_id'],
            'updated' => (bool)$result['updated'],
            'effective_from' => $effectiveFrom,
        ];
    }

    /** 停用商户归属（软停用，保留历史；写审计） */
    public function removeMerchantOwner(int $id, array $admin, string $reason = ''): array
    {
        if ($id <= 0) throw new ValidateException('归属记录不存在');
        $row = Db::name('meishida_merchant_owner')->where('owner_id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('归属记录不存在或已删除');
        if ((int)$row['status'] !== 1) {
            return ['owner_id' => $id, 'mer_id' => (int)$row['mer_id'], 'removed' => false, 'already_stopped' => true];
        }
        $reason = mb_substr(trim($reason), 0, 255);
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        Db::transaction(function () use ($id, $now, $today) {
            Db::name('meishida_merchant_owner')->where('owner_id', $id)->where('status', 1)->update([
                'status' => 0, 'effective_to' => $today, 'update_time' => $now,
            ]);
        });
        $merchant = Db::name('merchant')->where('mer_id', (int)$row['mer_id'])->field('mer_name')->find();
        $merLabel = ((string)($merchant['mer_name'] ?? '')) . '（#' . (int)$row['mer_id'] . '）';
        $this->audit((int)($admin['admin_id'] ?? 0), (string)($admin['account'] ?? ''), 'merchant_owner', 'remove', $id,
            '停用商户归属：' . $merLabel . ' · ' . $this->ownerLabelFromRow($row) . ($reason !== '' ? '；原因：' . $reason : ''),
            [
                'owner_id' => $id,
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => (string)($merchant['mer_name'] ?? ''),
                'reason' => $reason,
                'before' => $this->ownerSnapshot($row),
            ]);
        return ['owner_id' => $id, 'mer_id' => (int)$row['mer_id'], 'removed' => true, 'already_stopped' => false];
    }

    // ==================================================================
    // 角色绑定
    // ==================================================================

    /**
     * 保存角色绑定（P0 后台入口：服务商/团长/分销员；默认全平台）。
     * @param array $data role_key,uid,phone,mer_id,name
     * @param array $admin ['admin_id'=>int,'account'=>string]
     */
    public function saveRoleBinding(array $data, array $admin): array
    {
        $roleKey = trim((string)($data['role_key'] ?? ''));
        if (!in_array($roleKey, OwnershipMeta::ADMIN_BINDABLE_ROLES, true)) {
            if (in_array($roleKey, ['province', 'city', 'district'], true)) {
                throw new ValidateException('省/市/区合伙人请在「区域合伙人」中维护，本页仅支持服务商、团长、分销员');
            }
            throw new ValidateException('角色不合法，仅支持服务商、团长、分销员');
        }
        $roleName = OwnershipMeta::roleName($roleKey);
        $merId = max(0, (int)($data['mer_id'] ?? 0));
        if ($merId > 0 && $roleKey === 'service_provider') {
            // 商户级服务商以「商户归属」为权威来源，避免与归属双写冲突
            throw new ValidateException('商户级服务商归属请到「商户归属」办理；本页仅支持全平台服务商绑定');
        }
        $merchant = null;
        if ($merId > 0) {
            $merchant = Db::name('merchant')->where('mer_id', $merId)
                ->field('mer_id,mer_name,is_del')->find();
            if (!$merchant || (int)$merchant['is_del'] !== 0) {
                throw new ValidateException('商户不存在或已删除，请重新选择');
            }
        }

        $uid = (int)($data['uid'] ?? 0);
        $phone = trim((string)($data['phone'] ?? ''));
        if ($uid <= 0 && $phone !== '') {
            $uid = (int)Db::name('user')->where('phone', $phone)->value('uid');
            if ($uid <= 0) throw new ValidateException('未找到该手机号对应的用户，请确认已注册');
        }
        if ($uid <= 0) throw new ValidateException('请选择收益人');
        $user = Db::name('user')->where('uid', $uid)
            ->field('uid,status,nickname,real_name,phone,account')->find();
        if (!$user) throw new ValidateException('收益人不存在，请重新选择');
        if ((int)($user['status'] ?? 0) !== 1) throw new ValidateException('该用户已停用，不可绑定为收益人');
        $userLabel = OwnershipMeta::userLabel($uid,
            (string)($user['real_name'] ?? ''), (string)($user['nickname'] ?? ''));

        // 角色资格：服务商/团长须已开通；分销员不限制（任何正常用户可被绑定）
        if ($roleKey === 'service_provider') {
            $check = app()->make(OwnerQualificationService::class)->check('service_provider', $uid, 0, $user);
            if (empty($check['qualified'])) {
                throw new ValidateException('该用户尚未开通服务商资格：请先在「角色入驻审核」通过，或在「服务商管理」补录后再绑定');
            }
        } elseif (in_array($roleKey, ['leader', 'leader_l1', 'leader_l2'], true)) {
            if (!$this->hasLeaderQualification($uid)) {
                throw new ValidateException('该用户尚未开通团长资格：请先在「角色入驻审核」通过后再绑定');
            }
        }

        $name = mb_substr(trim((string)($data['name'] ?? '')), 0, 64);
        if ($name === '') {
            $fallback = trim((string)($user['real_name'] ?? '')) !== ''
                ? trim((string)$user['real_name']) : trim((string)($user['nickname'] ?? ''));
            $name = mb_substr($fallback, 0, 64);
        }

        $family = OwnershipMeta::ROLE_FAMILIES[$roleKey] ?? [$roleKey];
        $merLabel = $merId > 0 ? ((string)$merchant['mer_name'] . '（#' . $merId . '）') : '全平台';

        try {
            $result = Db::transaction(function () use ($roleKey, $family, $uid, $merId, $name) {
                $conflict = $this->findBindingConflict($roleKey, $family, $merId, $uid);
                if ($conflict) {
                    $cRole = OwnershipMeta::roleName((string)$conflict['role_key']);
                    $cLabel = $this->bindingUserLabel((int)$conflict['uid']);
                    $scope = $merId > 0 ? ('该商户已绑定' . $cRole) : ('全平台已绑定' . $cRole);
                    throw new ValidateException($scope . '：' . $cLabel . '，请先删除原绑定后再操作');
                }
                $existing = Db::name('meishida_role_binding')->where('role_key', $roleKey)
                    ->where('mer_id', $merId)->where('uid', $uid)->find();
                $before = $existing ? $this->bindingSnapshot($existing) : null;
                $repo = app()->make(RoleBindingRepository::class);
                $res = $repo->save([
                    'role_key' => $roleKey,
                    'uid' => $uid,
                    'mer_id' => $merId,
                    'name' => $name,
                ]);
                return ['res' => $res, 'before' => $before];
            });
        } catch (ValidateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            try {
                Log::write('meishida role binding save fail: ' . get_class($e), 'warning');
            } catch (\Throwable $e2) {
            }
            throw new ValidateException('保存绑定失败，请刷新后重试；如仍失败请联系平台管理员');
        }

        $res = $result['res'];
        $id = (int)($res['id'] ?? 0);
        $updated = !empty($res['updated']);
        $this->audit((int)($admin['admin_id'] ?? 0), (string)($admin['account'] ?? ''), 'role_binding', 'save', $id,
            ($updated ? '更新角色绑定：' : '新增角色绑定：') . $roleName . ' · ' . $merLabel . ' · ' . $userLabel,
            [
                'id' => $id,
                'role_key' => $roleKey,
                'role_name' => $roleName,
                'uid' => $uid,
                'user_name' => $userLabel,
                'mer_id' => $merId,
                'mer_name' => $merLabel,
                'name' => $name,
                'bind_mode' => $merId > 0 ? 'merchant' : 'platform',
                'before' => $result['before'],
            ]);

        return [
            'id' => $id,
            'updated' => $updated,
            'created' => !empty($res['created']),
            'role_key' => $roleKey,
            'role_name' => $roleName,
            'mer_id' => $merId,
            'mer_name' => $merLabel,
            'uid' => $uid,
            'user_name' => $userLabel,
        ];
    }

    /** 删除（软删）角色绑定；写审计 */
    public function deleteRoleBinding(int $id, array $admin): array
    {
        if ($id <= 0) throw new ValidateException('绑定不存在');
        $row = Db::name('meishida_role_binding')->where('id', $id)->find();
        if (!$row) throw new ValidateException('绑定不存在');
        if ((int)$row['is_del'] === 1) {
            return ['id' => $id, 'deleted' => false, 'already_deleted' => true];
        }
        $now = date('Y-m-d H:i:s');
        Db::name('meishida_role_binding')->where('id', $id)->where('is_del', 0)->update([
            'is_del' => 1, 'update_time' => $now,
        ]);
        $roleName = OwnershipMeta::roleName((string)$row['role_key']);
        $merLabel = $this->merLabel((int)$row['mer_id']);
        $userLabel = $this->bindingUserLabel((int)$row['uid']);
        $this->audit((int)($admin['admin_id'] ?? 0), (string)($admin['account'] ?? ''), 'role_binding', 'delete', $id,
            '删除角色绑定：' . $roleName . ' · ' . $merLabel . ' · ' . $userLabel,
            [
                'id' => $id,
                'role_key' => (string)$row['role_key'],
                'role_name' => $roleName,
                'uid' => (int)$row['uid'],
                'user_name' => $userLabel,
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => $merLabel,
                'before' => $this->bindingSnapshot($row),
            ]);
        return ['id' => $id, 'deleted' => true, 'already_deleted' => false];
    }

    // ==================================================================
    // 内部工具
    // ==================================================================

    /**
     * 冲突检测（事务内，当前生效绑定）：
     *  - 商户级（mer_id>0）：同一商户同一角色族仅允许一个生效绑定（含团长/分销员；服务商商户级已在入口拒绝）；
     *  - 全平台（mer_id=0）：服务商、分销员仅允许一个生效绑定；团长允许多个（按辖区唯一命中，现有防跨店逻辑）。
     */
    private function findBindingConflict(string $roleKey, array $family, int $merId, int $uid): array
    {
        if ($merId > 0) {
            return Db::name('meishida_role_binding')->whereIn('role_key', $family)
                ->where('mer_id', $merId)->where('status', 1)->where('is_del', 0)
                ->where('uid', '<>', $uid)->order('id desc')->find() ?: [];
        }
        if (in_array($roleKey, ['service_provider', 'salesman', 'distributor'], true)) {
            return Db::name('meishida_role_binding')->whereIn('role_key', $family)
                ->where('mer_id', 0)->where('status', 1)->where('is_del', 0)
                ->where('uid', '<>', $uid)->order('id desc')->find() ?: [];
        }
        // 团长：全平台允许多个；同人重复由唯一键复活/更新
        return [];
    }

    private function hasLeaderQualification(int $uid): bool
    {
        if ($uid <= 0) return false;
        if (Db::name('meishida_leader_profile')->where('uid', $uid)->where('is_del', 0)->where('status', 1)->count()) {
            return true;
        }
        $rows = Db::name('meishida_role_binding')->where('uid', $uid)
            ->whereIn('role_key', ['leader', 'leader_l1', 'leader_l2'])
            ->where('is_del', 0)->where('status', 1)
            ->field('effective_from,effective_to')->select()->toArray();
        foreach ($rows as $r) {
            if ($this->inWindow($r['effective_from'] ?? null, $r['effective_to'] ?? null)) return true;
        }
        return false;
    }

    private function inWindow($from, $to): bool
    {
        $now = time();
        $from = trim((string)$from);
        $to = trim((string)$to);
        if ($from !== '' && strpos($from, '0000-00-00') !== 0) {
            $ts = strtotime($from);
            if ($ts !== false && $ts > $now) return false;
        }
        if ($to !== '' && strpos($to, '0000-00-00') !== 0) {
            $ts = strtotime($to);
            if ($ts !== false && $ts < $now) return false;
        }
        return true;
    }

    private function bindingUserLabel(int $uid): string
    {
        $u = Db::name('user')->where('uid', $uid)->field('uid,nickname,real_name')->find();
        return OwnershipMeta::userLabel($uid, (string)($u['real_name'] ?? ''), (string)($u['nickname'] ?? ''));
    }

    private function ownerLabelFromRow(array $row): string
    {
        $typeName = OwnershipMeta::ownerTypeName((string)$row['owner_type']);
        $uid = (int)$row['owner_uid'];
        if ($uid <= 0) return $typeName;
        return $typeName . ' · ' . $this->bindingUserLabel($uid);
    }

    private function ownerSnapshot(array $row): array
    {
        return [
            'owner_id' => (int)($row['owner_id'] ?? 0),
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'owner_type' => (string)($row['owner_type'] ?? ''),
            'owner_type_name' => OwnershipMeta::ownerTypeName((string)($row['owner_type'] ?? '')),
            'owner_uid' => (int)($row['owner_uid'] ?? 0),
            'acquired_by_promoter_uid' => (int)($row['acquired_by_promoter_uid'] ?? 0),
            'source' => (string)($row['source'] ?? ''),
            'source_text' => OwnershipMeta::ownerSourceText((string)($row['source'] ?? '')),
            'status' => (int)($row['status'] ?? 0),
            'effective_from' => $row['effective_from'] ?? null,
            'effective_to' => $row['effective_to'] ?? null,
            'remark' => (string)($row['remark'] ?? ''),
            'create_time' => $row['create_time'] ?? null,
            'update_time' => $row['update_time'] ?? null,
            'is_del' => (int)($row['is_del'] ?? 0),
        ];
    }

    private function bindingSnapshot(array $row): array
    {
        return [
            'id' => (int)($row['id'] ?? 0),
            'role_key' => (string)($row['role_key'] ?? ''),
            'role_name' => OwnershipMeta::roleName((string)($row['role_key'] ?? '')),
            'uid' => (int)($row['uid'] ?? 0),
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'name' => (string)($row['name'] ?? ''),
            'source' => (string)($row['source'] ?? ''),
            'source_text' => OwnershipMeta::bindingSourceText((string)($row['source'] ?? '')),
            'status' => (int)($row['status'] ?? 0),
            'is_del' => (int)($row['is_del'] ?? 0),
            'effective_from' => $row['effective_from'] ?? null,
            'effective_to' => $row['effective_to'] ?? null,
            'create_time' => $row['create_time'] ?? null,
            'update_time' => $row['update_time'] ?? null,
        ];
    }

    private function merLabel(int $merId): string
    {
        if ($merId <= 0) return '全平台';
        $name = (string)(Db::name('merchant')->where('mer_id', $merId)->value('mer_name') ?: '');
        return ($name !== '' ? $name : ('商户#' . $merId)) . '（#' . $merId . '）';
    }

    private function normalizeDate($raw): string
    {
        $v = trim((string)$raw);
        if ($v === '') return '';
        // 严格日期：仅接受完整 YYYY-MM-DD（锚定结尾）；拒绝尾串/时间/其它分隔符/非法日期，防止脏值入库
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
            throw new ValidateException('生效日期格式不正确，请使用 YYYY-MM-DD');
        }
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new ValidateException('生效日期格式不正确，请使用 YYYY-MM-DD');
        }
        return $m[1] . '-' . $m[2] . '-' . $m[3];
    }

    /** 写后台操作日志（失败不阻断；不含手机号，message 不出现表名/DDL） */
    private function audit(int $adminId, string $account, string $module, string $action, int $targetId, string $remark, array $after = []): void
    {
        try {
            app()->make(OperationLogRepository::class)->record($adminId, $account, $module, $action, $targetId, $remark, $after);
        } catch (\Throwable $e) {
            try {
                Log::write('meishida ownership audit fail: ' . get_class($e), 'warning');
            } catch (\Throwable $e2) {
            }
        }
    }
}
