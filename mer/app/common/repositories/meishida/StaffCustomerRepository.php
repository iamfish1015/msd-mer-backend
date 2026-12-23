<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员客户归属（首次归因 + 保护期，商户级隔离）
// | 口径（《商户销售员体系-现状与设计》v2.0 §2.7 / §3.2 ③④）：
// |   1) 归属载体 = eb_meishida_staff_customer，UNIQUE(mer_id, uid)：同一客户在同一商户
// |      只有一个归属销售员；跨商户互不影响（A 店归 A、B 店归 B）。
// |   2) 首次归因锁定 + N 天保护期（默认 7 天，配置 staff_commission.protect_days）；
// |      保护期内后到者不改绑，只提示；保护期后新触达可改绑，写 _log 流水。
// |   3) 改绑不回改历史订单提成（提成按订单生成时的归属快照）。
// |   4) 客户码复用 eb_meishida_invite_code（create_type='staff_customer'），
// |      只绑定商户内归属，不写平台 invite_bind / user.spread_uid —— 两套账隔离。
// | 权限：商户管理员可指派/改绑；销售员只能看自己的客户（手机号脱敏）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class StaffCustomerRepository
{
    const TABLE = 'meishida_staff_customer';
    const LOG = 'meishida_staff_customer_log';
    const STAFF = 'meishida_merchant_staff';
    const RATE = 'meishida_merchant_staff_profit';
    const CODE = 'meishida_invite_code';
    const CODE_TYPE = 'staff_customer';

    const STATUS_DISABLED = 0;
    const STATUS_ACTIVE = 1;
    const STATUS_EXPIRED = 2;
    const STATUS_LEFT = 3;

    const CODE_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** 平台参数（缺省回落定稿默认值） */
    public function params(): array
    {
        $cfg = app()->make(MeishidaCommissionConfigRepository::class);
        $protect = $cfg->getInt('staff_commission.protect_days', 7);
        if ($protect < 0) $protect = 7;
        return ['protect_days' => $protect];
    }

    // =================================================================
    // 客户码（销售员获客入口）
    // =================================================================

    /** 销售员生成自己的客户码（类型 staff_customer；不产生平台分销绑定） */
    public function createCode(int $merId, int $staffUid, array $data = []): array
    {
        if ($merId <= 0 || $staffUid <= 0) throw new ValidateException('参数不完整');
        $commission = app()->make(StaffCommissionRepository::class);
        if (!$commission->isSalesman($merId, $staffUid)) {
            throw new ValidateException('您还不是本品牌销售员，请先由品牌管理员设置提成率');
        }
        $maxUses = max(0, (int)($data['max_uses'] ?? 0));
        $startTime = trim((string)($data['start_time'] ?? ''));
        $endTime = trim((string)($data['end_time'] ?? ''));
        $code = $this->generateCode();
        $now = date('Y-m-d H:i:s');
        $codeId = (int)Db::name(self::CODE)->insertGetId([
            'code' => $code,
            'staff_uid' => $staffUid,
            'mer_id' => $merId,
            'max_uses' => $maxUses,
            'used_count' => 0,
            'start_time' => $startTime !== '' ? $startTime : null,
            'end_time' => $endTime !== '' ? $endTime : null,
            'status' => 1,
            'create_type' => self::CODE_TYPE,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        return ['code_id' => $codeId, 'code' => $code, 'create_type' => self::CODE_TYPE];
    }

    public function listCodes(int $merId, int $staffUid = 0): array
    {
        $query = Db::name(self::CODE)->where('mer_id', $merId)->where('create_type', self::CODE_TYPE);
        if ($staffUid > 0) $query->where('staff_uid', $staffUid);
        $list = $query->order('code_id desc')->select()->toArray();
        foreach ($list as &$row) {
            $row['usable'] = (int)$row['status'] === 1
                && ((int)$row['max_uses'] === 0 || (int)$row['used_count'] < (int)$row['max_uses']);
        }
        unset($row);
        return ['count' => count($list), 'list' => $list];
    }

    /** 停用客户码（仅本人或本店管理员） */
    public function toggleCode(int $merId, int $codeId, int $status, int $operatorUid = 0): bool
    {
        $row = Db::name(self::CODE)->where('mer_id', $merId)->where('code_id', $codeId)
            ->where('create_type', self::CODE_TYPE)->find();
        if (!$row) throw new ValidateException('客户码不存在');
        if ($operatorUid > 0 && (int)$row['staff_uid'] !== $operatorUid
            && !app()->make(StaffCommissionRepository::class)->isMerchantAdmin($merId, $operatorUid)) {
            throw new ValidateException('只能操作自己的客户码');
        }
        Db::name(self::CODE)->where('code_id', $codeId)->update([
            'status' => $status === 1 ? 1 : 0, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return true;
    }

    // =================================================================
    // 归属：扫码绑定 / 后台指派 / 查询
    // =================================================================

    /**
     * 客户扫码绑定归属（首次归因 + 保护期）
     * @return array{status:string,mer_id:int,staff_uid:int,protect_until:string,rebound:bool}
     */
    public function bindCustomer(int $uid, string $code): array
    {
        $code = strtoupper(trim($code));
        if ($uid <= 0) throw new ValidateException('请先登录');
        if ($code === '') throw new ValidateException('请填写客户码');
        $row = Db::name(self::CODE)->where('code', $code)->where('create_type', self::CODE_TYPE)->find();
        if (!$row) throw new ValidateException('客户码不存在');
        $this->assertCodeUsable($row);
        $merId = (int)$row['mer_id'];
        $staffUid = (int)$row['staff_uid'];
        if ($merId <= 0 || $staffUid <= 0) throw new ValidateException('客户码归属异常');
        if ($staffUid === $uid) throw new ValidateException('不能绑定自己的客户码');

        $commission = app()->make(StaffCommissionRepository::class);
        if (!$commission->isSalesman($merId, $staffUid)) {
            throw new ValidateException('该销售员已停用，请联系品牌管理员');
        }
        // 兼身份允许（2026-12-12 B 方案）：平台角色与商户销售员可并存，客户可正常归因；
        // 单笔订单禁双拿由 IdentityConflictGuard 在收益入账前判定。

        $params = $this->params();
        $now = date('Y-m-d H:i:s');
        $protectUntil = date('Y-m-d H:i:s', time() + $params['protect_days'] * 86400);

        return Db::transaction(function () use ($uid, $merId, $staffUid, $row, $protectUntil, $now) {
            $current = Db::name(self::TABLE)->where('mer_id', $merId)->where('uid', $uid)->lock(true)->find();
            if (!$current) {
                Db::name(self::TABLE)->insert([
                    'mer_id' => $merId,
                    'uid' => $uid,
                    'staff_uid' => $staffUid,
                    'source' => 'code',
                    'code_id' => (int)$row['code_id'],
                    'bound_at' => $now,
                    'protect_until' => $protectUntil,
                    'status' => self::STATUS_ACTIVE,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                $this->log($merId, $uid, 0, $staffUid, 'bind', 'system', 0, '客户码首次归因');
                $this->incCodeUsed((int)$row['code_id']);
                return ['status' => 'created', 'mer_id' => $merId, 'staff_uid' => $staffUid,
                    'protect_until' => $protectUntil, 'rebound' => false];
            }
            if ((int)$current['staff_uid'] === $staffUid) {
                return ['status' => 'unchanged', 'mer_id' => $merId, 'staff_uid' => $staffUid,
                    'protect_until' => (string)$current['protect_until'], 'rebound' => false];
            }
            $protect = $current['protect_until'] ? strtotime((string)$current['protect_until']) : 0;
            if ($protect > time()) {
                throw new ValidateException('该客户已在其他销售员保护期内（至 '
                    . date('Y-m-d', $protect) . '），暂不能改绑');
            }
            if ((int)$current['status'] === self::STATUS_LEFT) {
                throw new ValidateException('该客户待品牌管理员移交，暂不能自助改绑');
            }
            $from = (int)$current['staff_uid'];
            Db::name(self::TABLE)->where('id', (int)$current['id'])->update([
                'staff_uid' => $staffUid,
                'source' => 'code',
                'code_id' => (int)$row['code_id'],
                'bound_at' => $now,
                'protect_until' => $protectUntil,
                'status' => self::STATUS_ACTIVE,
                'update_time' => $now,
            ]);
            $this->log($merId, $uid, $from, $staffUid, 'rebind', 'system', 0, '保护期后客户码改绑');
            $this->incCodeUsed((int)$row['code_id']);
            return ['status' => 'rebound', 'mer_id' => $merId, 'staff_uid' => $staffUid,
                'protect_until' => $protectUntil, 'rebound' => true];
        });
    }

    /** 商户管理员指派/改绑客户（不受保护期限制，但必须写流水与原因） */
    public function assignCustomer(int $merId, int $customerUid, int $staffUid, int $operatorUid, string $reason = ''): array
    {
        if ($merId <= 0 || $customerUid <= 0 || $staffUid <= 0) throw new ValidateException('参数不完整');
        $commission = app()->make(StaffCommissionRepository::class);
        if (!$commission->isSalesman($merId, $staffUid)) throw new ValidateException('目标员工不是本品牌销售员（无有效提成率）');
        // 兼身份允许（2026-12-12 B 方案）：不再因平台身份禁止客户指派；单笔禁双拿在收益入账前判定。
        if ($staffUid === $customerUid) throw new ValidateException('不能把客户指派给本人');

        $params = $this->params();
        $now = date('Y-m-d H:i:s');
        $protectUntil = date('Y-m-d H:i:s', time() + $params['protect_days'] * 86400);
        return Db::transaction(function () use ($merId, $customerUid, $staffUid, $operatorUid, $reason, $now, $protectUntil) {
            $current = Db::name(self::TABLE)->where('mer_id', $merId)->where('uid', $customerUid)->lock(true)->find();
            if (!$current) {
                $id = (int)Db::name(self::TABLE)->insertGetId([
                    'mer_id' => $merId, 'uid' => $customerUid, 'staff_uid' => $staffUid,
                    'source' => 'manual', 'code_id' => 0,
                    'bound_at' => $now, 'protect_until' => $protectUntil,
                    'status' => self::STATUS_ACTIVE, 'create_time' => $now, 'update_time' => $now,
                ]);
                $this->log($merId, $customerUid, 0, $staffUid, 'bind', 'merchant', $operatorUid, $reason);
                return ['id' => $id, 'rebound' => false, 'protect_until' => $protectUntil];
            }
            $from = (int)$current['staff_uid'];
            Db::name(self::TABLE)->where('id', (int)$current['id'])->update([
                'staff_uid' => $staffUid, 'source' => 'manual',
                'bound_at' => $now, 'protect_until' => $protectUntil,
                'status' => self::STATUS_ACTIVE, 'update_time' => $now,
            ]);
            $this->log($merId, $customerUid, $from, $staffUid, 'rebind', 'merchant', $operatorUid, $reason);
            return ['id' => (int)$current['id'], 'rebound' => true, 'protect_until' => $protectUntil];
        });
    }

    /** 当前归属销售员 uid（0=无/已离职） */
    public function ownerOf(int $merId, int $buyerUid): int
    {
        if ($merId <= 0 || $buyerUid <= 0) return 0;
        $row = Db::name(self::TABLE)->where('mer_id', $merId)->where('uid', $buyerUid)->find();
        if (!$row) return 0;
        if ((int)$row['status'] === self::STATUS_LEFT) return 0;
        if (!in_array((int)$row['status'], [self::STATUS_ACTIVE, self::STATUS_EXPIRED], true)) return 0;
        $staffUid = (int)$row['staff_uid'];
        if ($staffUid <= 0) return 0;
        // 离职员工不再产生新提成（历史提成不受影响）
        $staff = Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $staffUid)->where('is_del', 0)->find();
        if (!$staff) return 0;
        return $staffUid;
    }

    /** 支付归因（写 order_profit.staff_uid 用）：优先归属人，不校验提成率（配置可后置） */
    public function attributeStaffUid(int $merId, int $buyerUid): int
    {
        $staffUid = $this->ownerOf($merId, $buyerUid);
        if ($staffUid > 0) return $staffUid;
        return 0;
    }

    /** 我的客户（销售员端；手机号脱敏、不返回平台归因字段） */
    public function myCustomers(int $merId, int $staffUid, int $page, int $limit, string $keyword = ''): array
    {
        $query = Db::name(self::TABLE)->alias('c')
            ->leftJoin('user u', 'u.uid = c.uid')
            ->where('c.mer_id', $merId)->where('c.staff_uid', $staffUid);
        if ($keyword !== '') {
            $kw = mb_substr(trim($keyword), 0, 32);
            $query->where(function ($q) use ($kw) {
                $q->whereLike('u.nickname', '%' . $kw . '%')->whereOr('u.uid', (int)$kw);
            });
        }
        $count = (int)(clone $query)->count();
        $list = $query->field('c.id,c.mer_id,c.uid,c.bound_at,c.protect_until,c.last_order_time,c.order_count,c.order_amount,c.status,u.nickname,u.phone')
            ->order('c.last_order_time desc,c.id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['phone'] = $this->maskPhone((string)($row['phone'] ?? ''));
            $row['order_amount'] = round((float)$row['order_amount'], 2);
            $row['protect_until'] = $row['protect_until'] ? (string)$row['protect_until'] : '';
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    /** 商户端客户归属列表（管理员看全店；可按销售员筛选） */
    public function merCustomers(int $merId, array $where, int $page, int $limit): array
    {
        $query = Db::name(self::TABLE)->alias('c')
            ->leftJoin('user u', 'u.uid = c.uid')
            ->where('c.mer_id', $merId);
        if (!empty($where['staff_uid'])) $query->where('c.staff_uid', (int)$where['staff_uid']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('c.status', (int)$where['status']);
        if (!empty($where['keyword'])) {
            $kw = mb_substr((string)$where['keyword'], 0, 32);
            $query->where(function ($q) use ($kw) {
                $q->whereLike('u.nickname', '%' . $kw . '%')->whereOr('u.phone', 'like', '%' . $kw . '%');
            });
        }
        $count = (int)(clone $query)->count();
        $list = $query->field('c.*,u.nickname,u.phone')->order('c.id desc')
            ->page($page, $limit)->select()->toArray();
        $staffUids = array_values(array_unique(array_filter(array_column($list, 'staff_uid'))));
        $staffNames = $staffUids ? Db::name('user')->whereIn('uid', $staffUids)->column('nickname', 'uid') : [];
        foreach ($list as &$row) {
            $row['staff_name'] = (string)($staffNames[$row['staff_uid']] ?? '');
            $row['phone'] = $this->maskPhone((string)($row['phone'] ?? ''));
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    /** 离职：客户置「待移交」，未生效提成停发；不删除归属（客户资产归商户） */
    public function releaseByStaff(int $merId, int $staffUid, int $operatorUid = 0): int
    {
        if ($merId <= 0 || $staffUid <= 0) return 0;
        $now = date('Y-m-d H:i:s');
        return Db::transaction(function () use ($merId, $staffUid, $operatorUid, $now) {
            $rows = Db::name(self::TABLE)->where('mer_id', $merId)->where('staff_uid', $staffUid)
                ->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_EXPIRED])
                ->field('id,uid,staff_uid')->select()->toArray();
            if (!$rows) return 0;
            Db::name(self::TABLE)->whereIn('id', array_column($rows, 'id'))->update([
                'status' => self::STATUS_LEFT, 'update_time' => $now,
            ]);
            foreach ($rows as $row) {
                $this->log($merId, (int)$row['uid'], $staffUid, 0, 'release', 'merchant', $operatorUid, '销售员离职，客户待移交');
            }
            return count($rows);
        });
    }

    /**
     * 订单成交回写客户统计（确认收货后由提成任务调用；幂等：按订单号只加一次由调用方保证）
     */
    public function recordOrder(int $merId, int $buyerUid, int $staffUid, float $amount): void
    {
        if ($merId <= 0 || $buyerUid <= 0 || $staffUid <= 0) return;
        $now = date('Y-m-d H:i:s');
        $row = Db::name(self::TABLE)->where('mer_id', $merId)->where('uid', $buyerUid)->find();
        if (!$row) return;
        if ((int)$row['staff_uid'] !== $staffUid) return; // 订单归属与当前归属不一致（已改绑）：只认订单快照
        Db::name(self::TABLE)->where('id', (int)$row['id'])->inc('order_count', 1)
            ->inc('order_amount', round($amount, 2))
            ->update(['last_order_time' => $now, 'update_time' => $now]);
    }

    // =================================================================
    // 内部
    // =================================================================

    private function assertCodeUsable(array $row): void
    {
        if ((int)$row['status'] !== 1) throw new ValidateException('客户码已停用');
        $now = time();
        if (!empty($row['start_time']) && strtotime((string)$row['start_time']) > $now) {
            throw new ValidateException('客户码尚未生效');
        }
        if (!empty($row['end_time']) && strtotime((string)$row['end_time']) < $now) {
            throw new ValidateException('客户码已过期');
        }
        $max = (int)($row['max_uses'] ?? 0);
        if ($max > 0 && (int)$row['used_count'] >= $max) throw new ValidateException('客户码已用完');
    }

    private function incCodeUsed(int $codeId): void
    {
        if ($codeId <= 0) return;
        Db::name(self::CODE)->where('code_id', $codeId)->inc('used_count', 1)->update([
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    private function log(int $merId, int $uid, int $fromStaffUid, int $toStaffUid, string $action,
                         string $operatorType, int $operatorUid, string $reason = ''): void
    {
        Db::name(self::LOG)->insert([
            'mer_id' => $merId,
            'uid' => $uid,
            'from_staff_uid' => $fromStaffUid,
            'to_staff_uid' => $toStaffUid,
            'action' => $action,
            'operator_type' => $operatorType,
            'operator_uid' => $operatorUid,
            'reason' => mb_substr($reason, 0, 255),
            'create_time' => date('Y-m-d H:i:s'),
        ]);
    }

    private function generateCode(): string
    {
        for ($i = 0; $i < 20; $i++) {
            $code = '';
            for ($j = 0; $j < 8; $j++) {
                $code .= self::CODE_CHARS[random_int(0, strlen(self::CODE_CHARS) - 1)];
            }
            if (!Db::name(self::CODE)->where('code', $code)->find()) return $code;
        }
        throw new ValidateException('客户码生成失败，请稍后重试');
    }

    private function maskPhone(string $phone): string
    {
        $phone = trim($phone);
        if (strlen($phone) < 7) return $phone === '' ? '' : '***';
        return substr($phone, 0, 3) . '****' . substr($phone, -4);
    }
}
