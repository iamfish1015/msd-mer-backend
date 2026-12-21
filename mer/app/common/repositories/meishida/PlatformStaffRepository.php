<?php
// +----------------------------------------------------------------------
// | 每食达二开：D-566 平台业务员（全平台分销，平台审批）
// | 口径：
// |   1) 申请 -> 平台审核（通过时单独设佣金比例，默认 0.03，上限 0.3）；
// |   2) 只有 status=1 的平台业务员可建推广码（meishida_invite_code.create_type=platform）；
// |   3) 平台码绑定买家走 invite_bind（mer_id=0），佣金按「订单商户 + 个人比例」结算。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class PlatformStaffRepository
{
    const TABLE = 'meishida_platform_staff';
    const CODE = 'meishida_invite_code';

    const STATUS_PENDING = 0;
    const STATUS_PASS = 1;
    const STATUS_REJECT = 2;
    const STATUS_DISABLED = 3;

    const RATE_MIN = 0.0001;
    const RATE_MAX = 0.3;
    const RATE_DEFAULT = 0.03;

    /** 提交/重新提交申请 */
    public function apply(int $uid, array $data): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $phone = trim((string)($data['phone'] ?? ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) throw new ValidateException('请输入正确的手机号');
        $realName = trim((string)($data['real_name'] ?? ''));
        if ($realName === '' || mb_strlen($realName) > 50) throw new ValidateException('请填写真实姓名');
        $remark = mb_substr(trim((string)($data['apply_remark'] ?? '')), 0, 255);

        $row = Db::name(self::TABLE)->where('uid', $uid)->find();
        $now = date('Y-m-d H:i:s');
        if ($row) {
            if ((int)$row['status'] === self::STATUS_PASS) throw new ValidateException('您已是平台业务员');
            if ((int)$row['status'] === self::STATUS_PENDING) throw new ValidateException('申请审核中，请耐心等待');
            Db::name(self::TABLE)->where('id', (int)$row['id'])->update([
                'phone' => $phone,
                'real_name' => $realName,
                'apply_remark' => $remark,
                'status' => self::STATUS_PENDING,
                'fail_msg' => '',
                'audit_uid' => 0,
                'audit_time' => null,
                'update_time' => $now,
            ]);
            $id = (int)$row['id'];
        } else {
            $id = (int)Db::name(self::TABLE)->insertGetId([
                'uid' => $uid,
                'phone' => $phone,
                'real_name' => $realName,
                'status' => self::STATUS_PENDING,
                'rate' => self::RATE_DEFAULT,
                'apply_remark' => $remark,
                'audit_uid' => 0,
                'audit_time' => null,
                'fail_msg' => '',
                'create_time' => $now,
                'update_time' => $now,
            ]);
        }
        return ['id' => $id, 'status' => self::STATUS_PENDING, 'status_text' => '审核中'];
    }

    /** 我的平台业务员状态 */
    public function my(int $uid): array
    {
        $row = Db::name(self::TABLE)->where('uid', $uid)->find();
        if (!$row) {
            return ['has_apply' => false, 'status' => -1, 'status_text' => '未申请', 'rate' => 0];
        }
        $map = [0 => '审核中', 1 => '已通过', 2 => '已驳回', 3 => '已停用'];
        return [
            'has_apply' => true,
            'id' => (int)$row['id'],
            'uid' => (int)$row['uid'],
            'phone' => $this->maskPhone((string)$row['phone']),
            'real_name' => (string)$row['real_name'],
            'status' => (int)$row['status'],
            'status_text' => $map[(int)$row['status']] ?? '未知',
            'rate' => (float)$row['rate'],
            'apply_remark' => (string)$row['apply_remark'],
            'fail_msg' => (string)$row['fail_msg'],
            'audit_time' => $row['audit_time'],
            'create_time' => $row['create_time'],
        ];
    }

    /** 审核（平台侧；通过时必须给比例） */
    public function audit(int $id, int $status, int $auditUid, float $rate = 0, string $failMsg = ''): void
    {
        if (!in_array($status, [self::STATUS_PASS, self::STATUS_REJECT, self::STATUS_DISABLED], true)) {
            throw new ValidateException('审核状态不正确');
        }
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if (!$row) throw new ValidateException('申请记录不存在');
        if ($status === self::STATUS_PASS) {
            if ($rate <= 0) $rate = self::RATE_DEFAULT;
            if ($rate < self::RATE_MIN || $rate > self::RATE_MAX) {
                throw new ValidateException('佣金比例需在 0–30% 之间');
            }
        }
        Db::name(self::TABLE)->where('id', $id)->update([
            'status' => $status,
            'rate' => $status === self::STATUS_PASS ? $rate : (float)$row['rate'],
            'fail_msg' => $status === self::STATUS_REJECT ? mb_substr($failMsg, 0, 255) : '',
            'audit_uid' => $auditUid,
            'audit_time' => date('Y-m-d H:i:s'),
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 直接改状态（停用/恢复） */
    public function setStatus(int $id, int $status): void
    {
        if (!in_array($status, [self::STATUS_PASS, self::STATUS_DISABLED], true)) {
            throw new ValidateException('状态不正确');
        }
        if (!Db::name(self::TABLE)->where('id', $id)->find()) throw new ValidateException('记录不存在');
        Db::name(self::TABLE)->where('id', $id)->update([
            'status' => $status,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 生效中的平台业务员 */
    public function activeByUid(int $uid): array
    {
        $row = Db::name(self::TABLE)->where('uid', $uid)->where('status', self::STATUS_PASS)->find();
        if (!$row) throw new ValidateException('平台业务员资格未通过或已停用');
        return $row;
    }

    /** 佣金比例（非平台业务员返回 0） */
    public function rateOf(int $uid): float
    {
        $rate = Db::name(self::TABLE)->where('uid', $uid)->where('status', self::STATUS_PASS)->value('rate');
        return $rate === null ? 0.0 : (float)$rate;
    }

    /** 平台审核台列表 */
    public function lst(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::TABLE)->alias('p')
            ->leftJoin('user u', 'u.uid = p.uid');
        if (isset($where['status']) && $where['status'] !== '') $query->where('p.status', (int)$where['status']);
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $query->where(function ($q) use ($kw) {
                $q->whereLike('p.real_name', $kw)->whereOr('p.phone', 'like', $kw)->whereOr('u.nickname', 'like', $kw);
            });
        }
        $count = (clone $query)->count();
        $list = $query->field('p.*,u.nickname,u.avatar')
            ->order('p.id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['phone'] = $this->maskPhone((string)$row['phone']);
        }
        unset($row);
        return compact('count', 'list');
    }

    /** 待审数量（审核台角标） */
    public function pendingCount(): int
    {
        return (int)Db::name(self::TABLE)->where('status', self::STATUS_PENDING)->count();
    }

    private function maskPhone(string $phone): string
    {
        if (strlen($phone) < 7) return $phone;
        return substr($phone, 0, 3) . '****' . substr($phone, -4);
    }
}
