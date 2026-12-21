<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约操作员仓库（仓/网点共享手机 + PIN）
// | OWNER: b3-be-core
// | 表：eb_msd_logistics_operator（pin_hash 用 password_hash；禁止明文）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class LogisticsOperatorRepository
{
    const TABLE = 'msd_logistics_operator';

    /** 按登录微信用户 uid 取操作员（默认只取启用；共用手机可挂多个） */
    public function byUid(int $uid, bool $enabledOnly = true): array
    {
        if ($uid <= 0) return [];
        $q = Db::name(self::TABLE)->where('uid', $uid);
        if ($enabledOnly) $q->where('status', 1);
        return $q->order('role asc, operator_id asc')->select()->toArray();
    }

    /** 按工牌/账号取（含停用，便于给出停用提示） */
    public function byNo(string $operatorNo): ?array
    {
        $operatorNo = trim($operatorNo);
        if ($operatorNo === '') return null;
        $row = Db::name(self::TABLE)->where('operator_no', $operatorNo)->find();
        return $row ?: null;
    }

    /** 校验操作 PIN（password_verify；空 hash 一律不通过） */
    public function verifyPin(array $operator, string $pin): bool
    {
        $hash = (string)($operator['pin_hash'] ?? '');
        if ($hash === '' || $pin === '') return false;
        return password_verify($pin, $hash);
    }

    public function hashPin(string $pin): string
    {
        return password_hash($pin, PASSWORD_DEFAULT);
    }

    /** 新建操作员（供 fixture/运营脚本用：传 pin 明文，落库只存 hash） */
    public function create(array $data): int
    {
        $pin = (string)($data['pin'] ?? '');
        unset($data['pin']);
        if ($pin !== '') $data['pin_hash'] = $this->hashPin($pin);
        $now = date('Y-m-d H:i:s');
        $data['create_time'] = $data['create_time'] ?? $now;
        $data['update_time'] = $data['update_time'] ?? $now;
        return (int)Db::name(self::TABLE)->insertGetId($data);
    }

    /** 记录最近使用时间（失败不影响主流程） */
    public function touch(int $operatorId): void
    {
        try {
            Db::name(self::TABLE)->where('operator_id', $operatorId)->update(['last_login_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
        }
    }
}
