<?php
// +----------------------------------------------------------------------
// | 每食达二开：预存 A 线 · 充值套餐（A-T04 / A-P0-03 充值套餐）
// | 表：eb_meishida_recharge_package（DDL 草案：backend/backup/d-20261213-prepaid-a-p0-3to7-ddl.sql）
// | 职责：后台 CRUD/上下架（A-API-26~29）+ C 端套餐列表（A-API-02）+ 下单套餐快照/限购校验
// | 红线：下架不影响已下单；C 端不下发下架/未生效套餐；赠送比例上限（默认 30%）拦截。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class RechargePackageRepository
{
    const TABLE = 'meishida_recharge_package';

    private static $tableExists = null;
    private static $checkedAt = 0;

    public function tableExists(): bool
    {
        if (self::$tableExists === true) return true;
        if (self::$tableExists === false && (time() - self::$checkedAt) < 60) return false;
        self::$checkedAt = time();
        try {
            // 守卫修复（2026-12-13）：本环境 find() 对缺表不抛异常（返回 null）→ 用 SHOW TABLES 显式判表
            $table = (string)Db::name(self::TABLE)->getTable();
            self::$tableExists = !empty(Db::query('SHOW TABLES LIKE \'' . $table . '\''));
            if (!self::$tableExists) {
                Log::warning('[预存A线] 充值套餐表未建，C 端套餐列表返回空');
            }
        } catch (\Throwable $e) {
            self::$tableExists = false;
            Log::warning('[预存A线] 充值套餐表探测异常：' . $e->getMessage());
        }
        return self::$tableExists;
    }

    /**
     * C 端套餐列表（只下发生效中 + 上架）
     * @return array
     */
    public function publicList(): array
    {
        if (!$this->tableExists()) return [];
        $now = date('Y-m-d H:i:s');
        $rows = Db::name(self::TABLE)
            ->where('status', 1)
            ->where(function ($query) use ($now) {
                $query->whereNull('start_time')->whereOr('start_time', '<=', $now);
            })
            ->where(function ($query) use ($now) {
                $query->whereNull('end_time')->whereOr('end_time', '>=', $now);
            })
            ->order('sort DESC, package_id ASC')
            ->field('package_id,package_code,title,price,give_price,give_rate,tag,limit_per_user,limit_daily,start_time,end_time')
            ->select()->toArray();
        foreach ($rows as &$row) {
            $row['total_price'] = bcadd((string)$row['price'], (string)$row['give_price'], 2);
        }
        return $rows;
    }

    /**
     * 后台套餐列表（不分上下架/生效期）
     */
    public function adminList(array $where, int $page, int $limit): array
    {
        if (!$this->tableExists()) return ['count' => 0, 'list' => []];
        $query = Db::name(self::TABLE);
        if (isset($where['keyword']) && $where['keyword'] !== '') {
            $kw = (string)$where['keyword'];
            $query->where(function ($q) use ($kw) {
                $q->whereLike('package_code', '%' . $kw . '%')->whereOr('title', 'like', '%' . $kw . '%');
            });
        }
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $query->where('status', (int)$where['status']);
        }
        $count = (int)$query->count();
        $list = $query->order('sort DESC, package_id DESC')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['total_price'] = bcadd((string)$row['price'], (string)$row['give_price'], 2);
            $row['effective'] = $this->isEffective($row);
        }
        return compact('count', 'list');
    }

    /**
     * 后台新增/编辑（A-API-27 / A-API-28）
     * @param array $data
     * @param int $adminId
     * @param int $maxGiveRate 赠送比例上限（来自财务配置，默认 0.3）
     * @return array
     */
    public function save(array $data, int $adminId, string $maxGiveRate = '0.3000'): array
    {
        if (!$this->tableExists()) throw new ValidateException('充值套餐表未建，请先执行 DDL 草案');
        $packageId = (int)($data['package_id'] ?? 0);
        $isUpdate = $packageId > 0;

        $code = trim((string)($data['package_code'] ?? ''));
        $title = trim((string)($data['title'] ?? ''));
        $price = $this->money($data['price'] ?? '');
        $givePrice = $this->money($data['give_price'] ?? '0');
        $tag = mb_substr(trim((string)($data['tag'] ?? '')), 0, 16);
        $sort = (int)($data['sort'] ?? 0);
        $status = (int)($data['status'] ?? 1);
        $limitPerUser = (int)($data['limit_per_user'] ?? 0);
        $limitDaily = (int)($data['limit_daily'] ?? 0);
        $startTime = $this->timeOrNull($data['start_time'] ?? null);
        $endTime = $this->timeOrNull($data['end_time'] ?? null);

        $old = null;
        if ($isUpdate) {
            $old = Db::name(self::TABLE)->where('package_id', $packageId)->find();
            if (!$old) throw new ValidateException('套餐不存在');
            // 编码允许不改：为空时沿用原编码
            if ($code === '') $code = (string)$old['package_code'];
        }
        if (!preg_match('/^[A-Za-z0-9_]{2,32}$/', $code)) {
            throw new ValidateException('套餐编码只能为 2–32 位字母/数字/下划线');
        }
        if ($title === '' || mb_strlen($title) > 64) throw new ValidateException('套餐标题必填，且不超过 64 字');
        if (bccomp($price, '0.01', 2) === -1) throw new ValidateException('充值金额必须大于 0');
        if (bccomp($givePrice, '0.00', 2) === -1) throw new ValidateException('赠送金额不能为负数');
        // 赠送比例上限（默认 30%）：give / price ≤ maxGiveRate
        $giveRate = bcdiv($givePrice, $price, 4);
        if (bccomp($giveRate, $maxGiveRate, 4) === 1) {
            throw new ValidateException('赠送比例超出上限（当前上限 ' . bcmul($maxGiveRate, '100', 2) . '%）');
        }
        if ($limitPerUser < 0 || $limitDaily < 0) throw new ValidateException('限购次数不能为负数');
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态只能为 0/1');
        if ($startTime !== null && $endTime !== null && strtotime($endTime) <= strtotime($startTime)) {
            throw new ValidateException('生效结束时间必须晚于开始时间');
        }
        // 金额不得超过单笔充值上限（套餐金额即实付金额）
        $singleLimit = app()->make(MeishidaFinanceConfigRepository::class)->getMoney('recharge.single_limit');
        if (bccomp($price, $singleLimit, 2) === 1) {
            throw new ValidateException('套餐充值金额不得超过单笔充值上限 ' . $singleLimit . ' 元');
        }
        // 编码唯一（编辑时排除自身）
        $dup = Db::name(self::TABLE)->where('package_code', $code)->where('package_id', '<>', $packageId)->count();
        if ($dup > 0) throw new ValidateException('套餐编码已存在：' . $code);

        $now = date('Y-m-d H:i:s');
        $row = [
            'package_code' => $code,
            'title' => $title,
            'price' => $price,
            'give_price' => $givePrice,
            'give_rate' => $giveRate,
            'tag' => $tag,
            'limit_per_user' => $limitPerUser,
            'limit_daily' => $limitDaily,
            'sort' => $sort,
            'status' => $status,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'update_time' => $now,
        ];
        if ($isUpdate) {
            Db::name(self::TABLE)->where('package_id', $packageId)->update($row);
        } else {
            $row['create_time'] = $now;
            $packageId = (int)Db::name(self::TABLE)->insertGetId($row);
        }
        return [
            'package_id' => $packageId,
            'created' => !$isUpdate,
            'before' => $old ?: null,
            'after' => $row,
            'operator_id' => $adminId,
        ];
    }

    /** 上下架（A-API-29）；下架不影响已下单/已支付订单 */
    public function toggle(int $packageId, int $status, int $adminId): array
    {
        if (!$this->tableExists()) throw new ValidateException('充值套餐表未建，请先执行 DDL 草案');
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态只能为 0/1');
        $old = Db::name(self::TABLE)->where('package_id', $packageId)->find();
        if (!$old) throw new ValidateException('套餐不存在');
        Db::name(self::TABLE)->where('package_id', $packageId)
            ->update(['status' => $status, 'update_time' => date('Y-m-d H:i:s')]);
        return ['package_id' => $packageId, 'status' => $status, 'before_status' => (int)$old['status'], 'operator_id' => $adminId];
    }

    /** 单条有效套餐（下单用；下架/过期/未生效均不可下单） */
    public function getActive(int $packageId): array
    {
        if (!$this->tableExists()) throw new ValidateException('充值套餐未配置，请使用自定义金额充值');
        $row = Db::name(self::TABLE)->where('package_id', $packageId)->find();
        if (!$row) throw new ValidateException('充值套餐不存在');
        if ((int)$row['status'] !== 1) throw new ValidateException('该充值套餐已下架，请刷新后重试');
        if (!$this->isEffective($row)) throw new ValidateException('该充值套餐未在生效期内，请刷新后重试');
        return $row;
    }

    public function isEffective(array $row): bool
    {
        $now = time();
        if (!empty($row['start_time']) && strtotime((string)$row['start_time']) > $now) return false;
        if (!empty($row['end_time']) && strtotime((string)$row['end_time']) < $now) return false;
        return true;
    }

    /**
     * 套餐限购校验（limit_per_user / limit_daily，0=不限）
     * 统计口径：已支付订单（paid=1）；下单时校验，回调不重复校验。
     * @param int $uid
     * @param array $package
     * @return void
     */
    public function assertPurchaseLimit(int $uid, array $package): void
    {
        $packageId = (int)$package['package_id'];
        $limitPerUser = (int)($package['limit_per_user'] ?? 0);
        $limitDaily = (int)($package['limit_daily'] ?? 0);
        if ($limitPerUser <= 0 && $limitDaily <= 0) return;
        $baseQuery = function () use ($uid, $packageId) {
            return Db::name('user_recharge')->where('uid', $uid)->where('package_id', $packageId)->where('paid', 1);
        };
        if ($limitPerUser > 0) {
            $used = (int)$baseQuery()->count();
            if ($used >= $limitPerUser) {
                throw new ValidateException('该套餐每人限购 ' . $limitPerUser . ' 次，您已购买 ' . $used . ' 次');
            }
        }
        if ($limitDaily > 0) {
            $today = date('Y-m-d 00:00:00');
            $usedToday = (int)$baseQuery()->where('pay_time', '>=', $today)->count();
            if ($usedToday >= $limitDaily) {
                throw new ValidateException('该套餐每日限购 ' . $limitDaily . ' 次，今日已购满');
            }
        }
    }

    /** 下单套餐快照（存 eb_user_recharge.package_snapshot，便于事后对账/审计） */
    public function snapshot(array $package): string
    {
        return json_encode([
            'package_id' => (int)$package['package_id'],
            'package_code' => (string)$package['package_code'],
            'title' => (string)$package['title'],
            'price' => (string)$package['price'],
            'give_price' => (string)$package['give_price'],
            'give_rate' => (string)$package['give_rate'],
            'limit_per_user' => (int)$package['limit_per_user'],
            'limit_daily' => (int)$package['limit_daily'],
            'snapshot_time' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);
    }

    private function money($value): string
    {
        if ($value === '' || $value === null || !is_numeric($value)) throw new ValidateException('金额格式错误');
        return bcadd((string)$value, '0.00', 2);
    }

    private function timeOrNull($value): ?string
    {
        if ($value === '' || $value === null) return null;
        $ts = strtotime((string)$value);
        if ($ts === false) throw new ValidateException('时间格式错误：' . $value);
        return date('Y-m-d H:i:s', $ts);
    }
}
