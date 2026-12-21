<?php
// +----------------------------------------------------------------------
// | 每食达二开：卖家自定义运费（D-787）
// | 平台默认：1 件 3.5 元/件，满 2 件免；卖家修改需平台审核后生效
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MerchantFreightRepository
{
    const TABLE = 'meishida_merchant_freight';
    const CHANGE = 'meishida_merchant_freight_change';
    const DEFAULTS = ['free_min_qty' => 2, 'first_price' => 3.50];

    /** 平台默认运费（后台可配，缺失时回落常量） */
    public function defaults(): array
    {
        try {
            $rule = app()->make(CityDeliveryRuleRepository::class)->get();
            return [
                'free_min_qty' => max(2, (int)$rule['merchant_freight_free_count']),
                'first_price' => max(0, (float)$rule['merchant_freight_default_fee']),
            ];
        } catch (\Throwable $e) {
            return self::DEFAULTS;
        }
    }

    public function effective(int $merId): array
    {
        $row = Db::name(self::TABLE)->where('mer_id', $merId)->where('status', 1)->find();
        if (!$row) {
            $defaults = $this->defaults();
            return [
                'mer_id' => $merId,
                'free_min_qty' => $defaults['free_min_qty'],
                'first_price' => $defaults['first_price'],
                'is_default' => true,
                'update_time' => '',
            ];
        }
        return [
            'mer_id' => $merId,
            'free_min_qty' => (int)$row['free_min_qty'],
            'first_price' => (float)$row['first_price'],
            'is_default' => false,
            'update_time' => (string)($row['update_time'] ?? ''),
        ];
    }

    public function detailByUid(int $uid): array
    {
        $staff = app()->make(MerchantExtRepository::class)->staffOf($uid, false);
        $merId = (int)$staff['mer_id'];
        return [
            'effective' => $this->effective($merId),
            'pending' => $this->pending($merId),
            'last_reject' => $this->lastReject($merId),
        ];
    }

    public function saveByUid(int $uid, array $payload): array
    {
        $staff = app()->make(MerchantExtRepository::class)->staffOf($uid, true);
        $merId = (int)$staff['mer_id'];
        $effective = $this->effective($merId);

        $defaults = $this->defaults();
        $freeMin = (int)($payload['free_min_qty'] ?? $defaults['free_min_qty']);
        if ($freeMin < 2 || $freeMin > 99) throw new ValidateException('免邮件数须在 2–99 之间');
        $firstPrice = round((float)($payload['first_price'] ?? $defaults['first_price']), 2);
        if ($firstPrice < 0 || $firstPrice > 100) throw new ValidateException('每件运费须在 0–100 元之间');

        $changed = [];
        if ($freeMin !== (int)$effective['free_min_qty']) $changed['free_min_qty'] = $freeMin;
        if (abs($firstPrice - (float)$effective['first_price']) >= 0.001) $changed['first_price'] = $firstPrice;

        $now = date('Y-m-d H:i:s');
        $pending = Db::name(self::CHANGE)->where('mer_id', $merId)->where('status', 0)
            ->order('change_id desc')->find();

        if (!$changed) {
            if ($pending) {
                Db::name(self::CHANGE)->where('change_id', (int)$pending['change_id'])
                    ->update(['status' => 3, 'fail_msg' => '商户撤回', 'update_time' => $now]);
            }
            return ['updated' => false, 'pending' => null, 'effective' => $this->effective($merId)];
        }

        $snapshot = [
            'free_min_qty' => (int)$effective['free_min_qty'],
            'first_price' => (float)$effective['first_price'],
        ];
        $data = [
            'payload' => json_encode($changed, JSON_UNESCAPED_UNICODE),
            'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'uid' => $uid,
            'update_time' => $now,
        ];
        if ($pending) {
            Db::name(self::CHANGE)->where('change_id', (int)$pending['change_id'])->update($data);
        } else {
            Db::name(self::CHANGE)->insert($data + [
                'mer_id' => $merId,
                'status' => 0,
                'read_status' => 0,
                'fail_msg' => '',
                'auditor' => '',
                'create_time' => $now,
            ]);
        }
        return ['updated' => true, 'pending' => $this->pending($merId), 'effective' => $this->effective($merId)];
    }

    public function pending(int $merId): ?array
    {
        $row = Db::name(self::CHANGE)->where('mer_id', $merId)->where('status', 0)
            ->order('change_id desc')->find();
        if (!$row) return null;
        return $this->formatChange($row);
    }

    public function lastReject(int $merId): ?array
    {
        $lastApproved = (int)(Db::name(self::CHANGE)->where('mer_id', $merId)
            ->where('status', 1)->order('change_id desc')->value('change_id') ?: 0);
        $row = Db::name(self::CHANGE)->where('mer_id', $merId)->where('status', 2)
            ->where('change_id', '>', $lastApproved)->order('change_id desc')->find();
        return $row ? $this->formatChange($row) : null;
    }

    public function pendingList(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));
        $query = Db::name(self::CHANGE)->alias('c')
            ->join('merchant m', 'm.mer_id = c.mer_id', 'left')
            ->join('user u', 'u.uid = c.uid', 'left')
            ->where('c.status', 0);
        $count = (int)(clone $query)->count();
        $rows = $query->field('c.*,m.mer_name as current_name,u.nickname')
            ->order('c.change_id desc')->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->formatChange($row);
            $item['mer_name'] = (string)($row['current_name'] ?? ('商户#' . $row['mer_id']));
            $item['nickname'] = (string)($row['nickname'] ?? '');
            $list[] = $item;
        }
        return ['count' => $count, 'list' => $list];
    }

    public function approve(int $changeId, int $adminUid): array
    {
        $row = Db::name(self::CHANGE)->where('change_id', $changeId)->find();
        if (!$row) throw new ValidateException('运费申请不存在');
        if ((int)$row['status'] !== 0) throw new ValidateException('该申请已处理');
        $payload = $this->decode($row['payload'] ?? '');
        $snapshot = $this->decode($row['snapshot'] ?? '');
        $freeMin = (int)($payload['free_min_qty'] ?? $snapshot['free_min_qty'] ?? 0);
        $firstPrice = (float)($payload['first_price'] ?? $snapshot['first_price'] ?? -1);
        if ($freeMin < 2 || $freeMin > 99) throw new ValidateException('免邮件数无效');
        if ($firstPrice < 0 || $firstPrice > 100) throw new ValidateException('每件运费无效');

        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($row, $payload, $changeId, $adminUid, $now, $freeMin, $firstPrice) {
            $exists = Db::name(self::TABLE)->where('mer_id', (int)$row['mer_id'])->find();
            $data = [
                'free_min_qty' => $freeMin,
                'first_price' => $firstPrice,
                'status' => 1,
                'update_time' => $now,
            ];
            if ($exists) {
                Db::name(self::TABLE)->where('mer_id', (int)$row['mer_id'])->update($data);
            } else {
                Db::name(self::TABLE)->insert($data + ['mer_id' => (int)$row['mer_id']]);
            }
            Db::name(self::CHANGE)->where('change_id', $changeId)->update([
                'status' => 1,
                'auditor' => 'uid:' . $adminUid,
                'audit_time' => $now,
                'update_time' => $now,
            ]);
        });
        return ['change_id' => $changeId, 'mer_id' => (int)$row['mer_id'], 'uid' => (int)$row['uid']];
    }

    public function reject(int $changeId, string $reason, int $adminUid): array
    {
        $row = Db::name(self::CHANGE)->where('change_id', $changeId)->find();
        if (!$row) throw new ValidateException('运费申请不存在');
        if ((int)$row['status'] !== 0) throw new ValidateException('该申请已处理');
        $reason = mb_substr(trim($reason), 0, 255);
        if ($reason === '') throw new ValidateException('驳回时必须填写原因');
        $now = date('Y-m-d H:i:s');
        Db::name(self::CHANGE)->where('change_id', $changeId)->update([
            'status' => 2,
            'read_status' => 0,
            'fail_msg' => $reason,
            'auditor' => 'uid:' . $adminUid,
            'audit_time' => $now,
            'update_time' => $now,
        ]);
        return ['change_id' => $changeId, 'mer_id' => (int)$row['mer_id'], 'uid' => (int)$row['uid'], 'reason' => $reason];
    }

    /** 订单计算用：批量读取生效配置（无配置返回 null 由调用方用默认值） */
    public function plansOf(array $merIds): array
    {
        $merIds = array_values(array_unique(array_filter(array_map('intval', $merIds))));
        if (!count($merIds)) return [];
        $rows = Db::name(self::TABLE)->whereIn('mer_id', $merIds)->where('status', 1)->select()->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['mer_id']] = [
                'free_min_qty' => (int)$row['free_min_qty'],
                'first_price' => (float)$row['first_price'],
            ];
        }
        return $map;
    }

    private function formatChange(array $row): array
    {
        $payload = $this->decode($row['payload'] ?? '');
        $snapshot = $this->decode($row['snapshot'] ?? '');
        $labels = ['free_min_qty' => '免邮件数', 'first_price' => '每件运费'];
        $items = [];
        foreach ($labels as $key => $label) {
            if (!array_key_exists($key, $payload)) continue;
            $old = isset($snapshot[$key]) ? (string)$snapshot[$key] : '';
            $new = (string)$payload[$key];
            $items[] = ['key' => $key, 'label' => $label, 'old' => $old, 'new' => $new];
        }
        return [
            'change_id' => (int)$row['change_id'],
            'mer_id' => (int)$row['mer_id'],
            'uid' => (int)($row['uid'] ?? 0),
            'status' => (int)$row['status'],
            'fail_msg' => (string)($row['fail_msg'] ?? ''),
            'audit_time' => (string)($row['audit_time'] ?? ''),
            'create_time' => (string)($row['create_time'] ?? ''),
            'read_status' => (int)($row['read_status'] ?? 0),
            'items' => $items,
            'payload' => $payload,
        ];
    }

    private function decode($value): array
    {
        if (!is_string($value) || $value === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }
}
