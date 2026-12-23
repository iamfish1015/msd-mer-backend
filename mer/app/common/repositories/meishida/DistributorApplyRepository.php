<?php
// +----------------------------------------------------------------------
// | 每食达：分销员双通道申请（商户分销员 / 平台分销员）
// | 口径：
// |   1) 商户通道：选平台在营商户 → 商户管理员审核，通过后 role_binding.mer_id=商户ID；
// |   2) 平台通道：选归属层级（city/province/all）→ 平台后台审核，通过后 mer_id=0；
// |   3) 推广员与分销员是两种独立角色，本功能不从推广员升级；
// |   4) role_binding 统一 role_key='salesman'，已存在同 (role_key,mer_id,uid) 则激活。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class DistributorApplyRepository
{
    const TABLE = 'meishida_distributor_apply';
    const BINDING = 'meishida_role_binding';

    const APPLY_TYPE_TEXT = ['merchant' => '商户分销员', 'platform' => '平台分销员'];
    const REGION_LEVEL_TEXT = ['city' => '城市', 'province' => '省级', 'all' => '全平台'];
    const STATUS_TEXT = [0 => '审核中', 1 => '已通过', 2 => '已驳回'];

    /**
     * 提交申请
     */
    public function submit(int $uid, array $data): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $applyType = trim((string)($data['apply_type'] ?? ''));
        if (!isset(self::APPLY_TYPE_TEXT[$applyType])) throw new ValidateException('请选择申请通道');
        $realName = mb_substr(trim((string)($data['real_name'] ?? '')), 0, 50);
        if ($realName === '') throw new ValidateException('请填写真实姓名');
        $phone = trim((string)($data['phone'] ?? ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) throw new ValidateException('请输入正确的手机号');
        $wechat = mb_substr(trim((string)($data['wechat'] ?? '')), 0, 64);
        $message = mb_substr(trim((string)($data['message'] ?? '')), 0, 255);

        $merId = 0;
        $merName = '';
        $regionLevel = '';
        $regionName = '';
        $bindMerId = 0;

        if ($applyType === 'merchant') {
            $merId = (int)($data['mer_id'] ?? 0);
            if ($merId <= 0) throw new ValidateException('请选择品牌');
            $mer = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)
                ->field('mer_id,mer_name')->find();
            if (!$mer) throw new ValidateException('品牌不存在或已关闭');
            $merName = mb_substr((string)$mer['mer_name'], 0, 128);
            $bindMerId = $merId;
        } else {
            $regionLevel = trim((string)($data['region_level'] ?? ''));
            if (!isset(self::REGION_LEVEL_TEXT[$regionLevel])) throw new ValidateException('请选择归属层级');
            $regionName = mb_substr(trim((string)($data['region_name'] ?? '')), 0, 64);
            if ($regionLevel !== 'all' && $regionName === '') throw new ValidateException('请填写区域');
            $bindMerId = 0;
        }

        $query = Db::name(self::TABLE)->where('uid', $uid)->where('apply_type', $applyType);
        if ($applyType === 'merchant') {
            $query->where('mer_id', $merId);
        } else {
            $query->where('region_level', $regionLevel);
        }
        if ((clone $query)->where('status', 0)->count() > 0) {
            throw new ValidateException('申请审核中，请耐心等待');
        }
        $passed = (clone $query)->where('status', 1)->order('id desc')->find();
        if ($passed && $this->bindingActive($uid, $bindMerId)) {
            throw new ValidateException($applyType === 'merchant' ? '你已是该品牌的分销员' : '你已是该层级的分销员');
        }

        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name(self::TABLE)->insertGetId([
            'uid' => $uid,
            'apply_type' => $applyType,
            'mer_id' => $merId,
            'mer_name' => $merName,
            'region_level' => $regionLevel,
            'region_name' => $regionName,
            'real_name' => $realName,
            'phone' => $phone,
            'wechat' => $wechat,
            'message' => $message,
            'status' => 0,
            'fail_msg' => '',
            'audit_uid' => 0,
            'audit_time' => null,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        return ['id' => $id, 'status' => 0, 'status_text' => '审核中'];
    }

    /**
     * 我的申请
     */
    public function my(int $uid): array
    {
        $isDistributor = Db::name(self::BINDING)->where('role_key', 'salesman')->where('uid', $uid)
            ->where('status', 1)->where('is_del', 0)->count() > 0;
        $rows = Db::name(self::TABLE)->where('uid', $uid)->order('id desc')->limit(20)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id' => (int)$row['id'],
                'apply_type' => (string)$row['apply_type'],
                'apply_type_text' => self::APPLY_TYPE_TEXT[$row['apply_type']] ?? (string)$row['apply_type'],
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => (string)$row['mer_name'],
                'region_level' => (string)$row['region_level'],
                'region_level_text' => self::REGION_LEVEL_TEXT[$row['region_level']] ?? '',
                'region_name' => (string)$row['region_name'],
                'real_name' => (string)$row['real_name'],
                'phone' => (string)$row['phone'],
                'status' => (int)$row['status'],
                'status_text' => self::STATUS_TEXT[(int)$row['status']] ?? '未知',
                'fail_msg' => (string)$row['fail_msg'],
                'create_time' => (string)$row['create_time'],
            ];
        }
        return ['is_distributor' => $isDistributor, 'list' => $list];
    }

    /**
     * 平台在营商户（供选择）
     */
    public function merchants(string $keyword): array
    {
        $query = Db::name('merchant')->where('is_del', 0)->where('status', 1);
        $keyword = trim($keyword);
        if ($keyword !== '') $query->whereLike('mer_name', '%' . $keyword . '%');
        return $query->field('mer_id,mer_name,mer_city')->order('mer_id desc')->limit(50)->select()->toArray();
    }

    /**
     * 商户维度申请列表（$status=-1 表示全部）
     */
    public function merchantApplyList(int $merId, int $status): array
    {
        if ($merId <= 0) throw new ValidateException('未绑定品牌');
        $query = Db::name(self::TABLE)->where('mer_id', $merId)->where('apply_type', 'merchant');
        if ($status >= 0) $query->where('status', $status);
        $count = (int)(clone $query)->count();
        $rows = $query->field('id,uid,mer_id,mer_name,real_name,phone,wechat,message,status,fail_msg,audit_time,create_time')
            ->order('id desc')->select()->toArray();
        foreach ($rows as &$row) {
            $row['status_text'] = self::STATUS_TEXT[(int)$row['status']] ?? '未知';
        }
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    /**
     * 商户管理员审核（仅本商户的申请）
     */
    public function merchantAudit(int $auditUid, int $merId, int $id, int $status, string $failMsg): array
    {
        if ($merId <= 0) throw new ValidateException('未绑定品牌');
        if (!in_array($status, [1, 2], true)) throw new ValidateException('审核状态无效');
        $failMsg = mb_substr(trim($failMsg), 0, 255);
        if ($status === 2 && $failMsg === '') throw new ValidateException('请填写驳回原因');
        $row = Db::name(self::TABLE)->where('id', $id)->where('mer_id', $merId)
            ->where('apply_type', 'merchant')->find();
        if (!$row) throw new ValidateException('申请不存在');
        if ((int)$row['status'] !== 0) throw new ValidateException('该申请不在待审核状态');

        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($row, $id, $status, $failMsg, $auditUid, $now) {
            if ($status === 1) {
                $this->writeBinding((int)$row['uid'], (int)$row['mer_id'], (string)$row['mer_name']);
            }
            Db::name(self::TABLE)->where('id', $id)->update([
                'status' => $status,
                'fail_msg' => $status === 2 ? $failMsg : '',
                'audit_uid' => $auditUid,
                'audit_time' => $now,
                'update_time' => $now,
            ]);
        });
        return ['id' => $id, 'status' => $status];
    }

    /**
     * 平台后台列表
     */
    public function adminList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::TABLE)->alias('a')->leftJoin('user u', 'u.uid = a.uid');
        if (!empty($where['apply_type'])) $query->where('a.apply_type', (string)$where['apply_type']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('a.status', (int)$where['status']);
        $count = (int)(clone $query)->count();
        $list = $query->field('a.*,u.nickname')->order('a.status asc,a.id desc')
            ->page(max(1, $page), max(1, $limit))->select()->toArray();
        foreach ($list as &$row) {
            $row['apply_type_text'] = self::APPLY_TYPE_TEXT[$row['apply_type']] ?? (string)$row['apply_type'];
            $row['region_level_text'] = self::REGION_LEVEL_TEXT[$row['region_level']] ?? '';
            $row['status_text'] = self::STATUS_TEXT[(int)$row['status']] ?? '未知';
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    /**
     * 平台审核（商户通道申请可兜底审核）
     */
    public function adminAudit(int $auditUid, int $id, int $status, string $failMsg): array
    {
        if (!in_array($status, [1, 2], true)) throw new ValidateException('审核状态无效');
        $failMsg = mb_substr(trim($failMsg), 0, 255);
        if ($status === 2 && $failMsg === '') throw new ValidateException('请填写驳回原因');
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if (!$row) throw new ValidateException('申请不存在');
        if ((int)$row['status'] !== 0) throw new ValidateException('该申请不在待审核状态');

        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($row, $id, $status, $failMsg, $auditUid, $now) {
            if ($status === 1) {
                if ((string)$row['apply_type'] === 'merchant') {
                    $name = (string)$row['mer_name'];
                    $name = $name !== '' ? $name : (string)Db::name('merchant')
                        ->where('mer_id', (int)$row['mer_id'])->value('mer_name');
                    $this->writeBinding((int)$row['uid'], (int)$row['mer_id'], $name);
                } else {
                    $name = (string)$row['region_name'];
                    if ((string)$row['region_level'] === 'all' || $name === '') $name = '全平台';
                    $this->writeBinding((int)$row['uid'], 0, $name);
                }
            }
            Db::name(self::TABLE)->where('id', $id)->update([
                'status' => $status,
                'fail_msg' => $status === 2 ? $failMsg : '',
                'audit_uid' => $auditUid,
                'audit_time' => $now,
                'update_time' => $now,
            ]);
        });
        return ['id' => $id, 'status' => $status];
    }

    // ---------------------------------------------------------------- helpers

    private function bindingActive(int $uid, int $merId): bool
    {
        return Db::name(self::BINDING)->where('role_key', 'salesman')->where('uid', $uid)
            ->where('mer_id', $merId)->where('status', 1)->where('is_del', 0)->count() > 0;
    }

    /**
     * 写/激活分销员绑定：同 (role_key,mer_id,uid) 已存在则更新，否则新增
     */
    private function writeBinding(int $uid, int $merId, string $name): void
    {
        $name = mb_substr(trim($name), 0, 64);
        $now = date('Y-m-d H:i:s');
        $row = Db::name(self::BINDING)->where('role_key', 'salesman')->where('mer_id', $merId)
            ->where('uid', $uid)->find();
        if ($row) {
            Db::name(self::BINDING)->where('id', (int)$row['id'])->update([
                'name' => $name,
                'status' => 1,
                'is_del' => 0,
                'update_time' => $now,
            ]);
            return;
        }
        Db::name(self::BINDING)->insert([
            'role_key' => 'salesman',
            'uid' => $uid,
            'mer_id' => $merId,
            'name' => $name,
            'status' => 1,
            'is_del' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }
}
