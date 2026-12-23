<?php
// +----------------------------------------------------------------------
// | 每食达二开：商户店铺资料（B6/D-437）
// | 只维护旁路表字段（冷链能力/卖点）；核心店铺名称/地址/主营只读，
// | 避免触碰 eb_merchant 核心写许可。写操作要求商家管理员 role=1。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MerchantProfileRepository
{
    const LEVELS = [
        1 => '主体认证',
        2 => '食品资质',
        3 => '冷链认证',
        4 => '实地认证',
    ];

    // D-780：核心店铺字段修改需平台审核后生效
    const CHANGE_TABLE = 'meishida_merchant_profile_change';
    const CHANGE_LABELS = [
        'mer_name' => '店铺名称',
        'mer_keyword' => '主营',
        'mer_address' => '店铺地址',
        'service_phone' => '客服电话',
        'mer_info' => '店铺简介',
    ];

    public function detail(int $uid): array
    {
        $extRepo = app()->make(MerchantExtRepository::class);
        $staff = $extRepo->staffOf($uid, false);
        return $this->detailByMerchant((int)$staff['mer_id']);
    }

    /** 商家后台按 mer_id 读取（D-554 J12） */
    public function detailByMerchant(int $merId): array
    {
        $extRepo = app()->make(MerchantExtRepository::class);
        $merchant = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)
            ->field('mer_id,mer_name,mer_address,mer_city,mer_keyword,mer_info,mer_avatar,sales,care_count,service_phone,lat,long')
            ->find();
        if (!$merchant) throw new ValidateException('品牌不存在');

        $info = $extRepo->info($merId);
        $ext = Db::name(MerchantExtRepository::EXT)->where('mer_id', $merId)->find() ?: [];
        $verifiedAt = (int)($ext['cert_verified_at'] ?? 0);

        return [
            'mer_id' => $merId,
            'mer_name' => $merchant['mer_name'] ?? '',
            'mer_address' => $merchant['mer_address'] ?? '',
            'mer_city' => $merchant['mer_city'] ?? '',
            'mer_keyword' => $merchant['mer_keyword'] ?? '',
            'mer_info' => $merchant['mer_info'] ?? '',
            'mer_avatar' => $merchant['mer_avatar'] ?? '',
            'service_phone' => $merchant['service_phone'] ?? '',
            'sales' => (int)($merchant['sales'] ?? 0),
            'care_count' => (int)($merchant['care_count'] ?? 0),
            'cert_level' => $info['cert_level'],
            'cert_level_name' => self::LEVELS[$info['cert_level']] ?? '未认证',
            'subject_type' => $info['subject_type'],
            'site_verified' => $info['site_verified'],
            'vip_flag' => $info['vip_flag'],
            'cert_verified_at' => $verifiedAt > 0 ? date('Y-m-d H:i:s', $verifiedAt) : '',
            'cold_storage_capacity' => $info['cold_storage_capacity'],
            'cold_truck_num' => $info['cold_truck_num'],
            'selling_points' => $info['selling_points'],
            'preset' => $extRepo->preset(),
            'selling_point_limit' => $extRepo->limitOf($merId),
            'role' => 1,
            'lat' => (string)($merchant['lat'] ?? ''),
            'long' => (string)($merchant['long'] ?? ''),
            'pending_change' => $this->pendingChange($merId),
            'last_reject' => $this->lastReject($merId),
            'reject_unread' => $this->rejectUnread($merId),
        ];
    }

    public function save(int $uid, array $payload): array
    {
        $extRepo = app()->make(MerchantExtRepository::class);
        $staff = $extRepo->staffOf($uid, true);
        return $this->saveByMerchant((int)$staff['mer_id'], $payload, $uid);
    }

    /** 商家后台按 mer_id 保存（D-554 J12）；D-780 核心店铺字段改为提交审核 */
    public function saveByMerchant(int $merId, array $payload, int $operatorUid = 0): array
    {
        $extRepo = app()->make(MerchantExtRepository::class);
        $info = $extRepo->saveShopProfile($merId, $payload);

        // D-780：店名/主营/地址/客服电话/简介不再直接写库，统一走平台审核
        $base = [];
        if (array_key_exists('mer_name', $payload)) {
            $v = trim((string)$payload['mer_name']);
            if ($v === '') throw new ValidateException('店铺名称不能为空');
            $base['mer_name'] = mb_substr($v, 0, 32);
        }
        if (array_key_exists('mer_keyword', $payload)) {
            $base['mer_keyword'] = mb_substr(trim((string)$payload['mer_keyword']), 0, 64);
        }
        if (array_key_exists('mer_address', $payload)) {
            $base['mer_address'] = mb_substr(trim((string)$payload['mer_address']), 0, 64);
        }
        if (array_key_exists('service_phone', $payload)) {
            $v = trim((string)$payload['service_phone']);
            if ($v !== '' && !preg_match('/^1[3-9]\d{9}$/', $v)) {
                throw new ValidateException('客服电话需为 11 位手机号');
            }
            $base['service_phone'] = $v;
        }
        if (array_key_exists('mer_info', $payload)) {
            $base['mer_info'] = mb_substr(trim((string)$payload['mer_info']), 0, 256);
        }
        if ($base) {
            $this->submitChange($merId, $operatorUid, $base);
        }

        $merchant = Db::name('merchant')->where('mer_id', $merId)
            ->field('lat,long,mer_city,mer_name,mer_keyword,mer_address,service_phone,mer_info')->find() ?: [];
        return [
            'mer_id' => $merId,
            'mer_name' => (string)($merchant['mer_name'] ?? ''),
            'mer_keyword' => (string)($merchant['mer_keyword'] ?? ''),
            'mer_address' => (string)($merchant['mer_address'] ?? ''),
            'service_phone' => (string)($merchant['service_phone'] ?? ''),
            'mer_info' => (string)($merchant['mer_info'] ?? ''),
            'cold_storage_capacity' => $info['cold_storage_capacity'],
            'cold_truck_num' => $info['cold_truck_num'],
            'selling_points' => $info['selling_points'],
            'lat' => (string)($merchant['lat'] ?? ''),
            'long' => (string)($merchant['long'] ?? ''),
            'city' => (string)($merchant['mer_city'] ?? ''),
            'pending_change' => $this->pendingChange($merId),
            'last_reject' => $this->lastReject($merId),
            'reject_unread' => $this->rejectUnread($merId),
        ];
    }

    /** 提交店铺资料修改申请：只记录与当前生效值不同的字段 */
    public function submitChange(int $merId, int $uid, array $fields): array
    {
        $merchant = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)
            ->field('mer_name,mer_keyword,mer_address,service_phone,mer_info')->find();
        if (!$merchant) throw new ValidateException('品牌不存在');

        $changed = [];
        $snapshot = [];
        foreach (self::CHANGE_LABELS as $key => $label) {
            if (!array_key_exists($key, $fields)) continue;
            $new = (string)$fields[$key];
            $old = (string)($merchant[$key] ?? '');
            if ($new === $old) continue;
            $changed[$key] = $new;
            $snapshot[$key] = $old;
        }

        $now = date('Y-m-d H:i:s');
        $pending = Db::name(self::CHANGE_TABLE)->where('mer_id', $merId)->where('status', 0)
            ->order('change_id desc')->find();

        // 全部改回当前值：撤回待审申请
        if (!$changed) {
            if ($pending) {
                Db::name(self::CHANGE_TABLE)->where('change_id', (int)$pending['change_id'])
                    ->update(['status' => 3, 'fail_msg' => '商户撤回', 'update_time' => $now]);
            }
            return ['updated' => false, 'pending_change' => null];
        }

        $data = [
            'payload' => json_encode($changed, JSON_UNESCAPED_UNICODE),
            'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'uid' => $uid,
            'update_time' => $now,
        ];
        if ($pending) {
            $changeId = (int)$pending['change_id'];
            Db::name(self::CHANGE_TABLE)->where('change_id', $changeId)->update($data);
        } else {
            $changeId = (int)Db::name(self::CHANGE_TABLE)->insertGetId($data + [
                'mer_id' => $merId,
                'status' => 0,
                'fail_msg' => '',
                'auditor' => '',
                'create_time' => $now,
            ]);
        }
        return ['updated' => true, 'change_id' => $changeId, 'pending_change' => $this->pendingChange($merId)];
    }

    /** 当前待审申请（含差异化展示项） */
    public function pendingChange(int $merId): ?array
    {
        $row = Db::name(self::CHANGE_TABLE)->where('mer_id', $merId)->where('status', 0)
            ->order('change_id desc')->find();
        if (!$row) return null;
        $payload = $this->decode($row['payload'] ?? '');
        $snapshot = $this->decode($row['snapshot'] ?? '');
        $items = [];
        foreach (self::CHANGE_LABELS as $key => $label) {
            if (!array_key_exists($key, $payload)) continue;
            $items[] = [
                'key' => $key,
                'label' => $label,
                'old' => (string)($snapshot[$key] ?? ''),
                'new' => (string)$payload[$key],
            ];
        }
        return [
            'change_id' => (int)$row['change_id'],
            'uid' => (int)$row['uid'],
            'status' => 0,
            'create_time' => (string)($row['create_time'] ?? ''),
            'items' => $items,
            'payload' => $payload,
        ];
    }

    /** 最近一次仍有效的驳回（晚于最近一次通过；被新通过申请覆盖后不再展示） */
    public function lastReject(int $merId): ?array
    {
        $lastApproved = (int)(Db::name(self::CHANGE_TABLE)->where('mer_id', $merId)
            ->where('status', 1)->order('change_id desc')->value('change_id') ?: 0);
        $row = Db::name(self::CHANGE_TABLE)->where('mer_id', $merId)->where('status', 2)
            ->where('change_id', '>', $lastApproved)
            ->order('change_id desc')->find();
        if (!$row) return null;

        $payload = $this->decode($row['payload'] ?? '');
        $snapshot = $this->decode($row['snapshot'] ?? '');
        $items = [];
        foreach (self::CHANGE_LABELS as $key => $label) {
            if (!array_key_exists($key, $payload)) continue;
            $items[] = [
                'key' => $key,
                'label' => $label,
                'old' => (string)($snapshot[$key] ?? ''),
                'new' => (string)$payload[$key],
            ];
        }
        return [
            'change_id' => (int)$row['change_id'],
            'fail_msg' => (string)($row['fail_msg'] ?? ''),
            'audit_time' => (string)($row['audit_time'] ?? ''),
            'read_status' => (int)($row['read_status'] ?? 0),
            'items' => $items,
            'payload' => $payload,
        ];
    }

    /** 未读驳回数量（商户端红点；只看仍有效、晚于最近一次通过的驳回） */
    public function rejectUnread(int $merId): int
    {
        $lastApproved = (int)(Db::name(self::CHANGE_TABLE)->where('mer_id', $merId)
            ->where('status', 1)->order('change_id desc')->value('change_id') ?: 0);
        return (int)Db::name(self::CHANGE_TABLE)->where('mer_id', $merId)
            ->where('status', 2)->where('read_status', 0)->where('change_id', '>', $lastApproved)->count();
    }

    /** 商户查看驳回详情后标记已读 */
    public function markRejectRead(int $merId): void
    {
        Db::name(self::CHANGE_TABLE)->where('mer_id', $merId)->where('status', 2)
            ->where('read_status', 0)->update(['read_status' => 1, 'update_time' => date('Y-m-d H:i:s')]);
    }

    /** 按登录 uid 标记驳回已读 */
    public function markRejectReadByUid(int $uid): array
    {
        $extRepo = app()->make(MerchantExtRepository::class);
        $staff = $extRepo->staffOf($uid, false);
        $this->markRejectRead((int)$staff['mer_id']);
        return ['mer_id' => (int)$staff['mer_id']];
    }

    /** 平台审核台：待审店铺资料列表 */
    public function pendingList(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));

        $query = Db::name(self::CHANGE_TABLE)->alias('c')
            ->join('merchant m', 'm.mer_id = c.mer_id', 'left')
            ->join('user u', 'u.uid = c.uid', 'left')
            ->where('c.status', 0);
        if (!empty($params['mer_id'])) $query->where('c.mer_id', (int)$params['mer_id']);
        $count = (int)(clone $query)->count();
        $rows = $query->field('c.*,m.mer_name as current_name,u.nickname')
            ->order('c.change_id desc')->page($page, $limit)->select()->toArray();

        $list = [];
        foreach ($rows as $row) {
            $payload = $this->decode($row['payload'] ?? '');
            $snapshot = $this->decode($row['snapshot'] ?? '');
            $items = [];
            foreach (self::CHANGE_LABELS as $key => $label) {
                if (!array_key_exists($key, $payload)) continue;
                $items[] = [
                    'key' => $key,
                    'label' => $label,
                    'old' => (string)($snapshot[$key] ?? ''),
                    'new' => (string)$payload[$key],
                ];
            }
            $list[] = [
                'id' => (int)$row['change_id'],
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => (string)($row['current_name'] ?? ('商户#' . $row['mer_id'])),
                'uid' => (int)$row['uid'],
                'nickname' => (string)($row['nickname'] ?? ''),
                'create_time' => (string)($row['create_time'] ?? ''),
                'items' => $items,
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    /** 审核通过：写入 eb_merchant 并标记已通过 */
    public function approveChange(int $changeId, int $adminUid): array
    {
        $row = Db::name(self::CHANGE_TABLE)->where('change_id', $changeId)->find();
        if (!$row) throw new ValidateException('修改申请不存在');
        if ((int)$row['status'] !== 0) throw new ValidateException('该申请已处理');

        $payload = $this->decode($row['payload'] ?? '');
        $base = [];
        foreach (array_keys(self::CHANGE_LABELS) as $key) {
            if (!array_key_exists($key, $payload)) continue;
            $base[$key] = (string)$payload[$key];
        }
        if (isset($base['mer_name']) && trim($base['mer_name']) === '') {
            throw new ValidateException('店铺名称不能为空');
        }

        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($row, $base, $changeId, $adminUid, $now) {
            if ($base) {
                $base['update_time'] = $now;
                Db::name('merchant')->where('mer_id', (int)$row['mer_id'])->update($base);
            }
            Db::name(self::CHANGE_TABLE)->where('change_id', $changeId)->update([
                'status' => 1,
                'auditor' => 'uid:' . $adminUid,
                'audit_time' => $now,
                'update_time' => $now,
            ]);
        });

        return ['change_id' => $changeId, 'mer_id' => (int)$row['mer_id'], 'uid' => (int)$row['uid']];
    }

    /** 审核驳回：不改动 eb_merchant */
    public function rejectChange(int $changeId, string $reason, int $adminUid): array
    {
        $row = Db::name(self::CHANGE_TABLE)->where('change_id', $changeId)->find();
        if (!$row) throw new ValidateException('修改申请不存在');
        if ((int)$row['status'] !== 0) throw new ValidateException('该申请已处理');
        $reason = mb_substr(trim($reason), 0, 255);
        if ($reason === '') throw new ValidateException('驳回时必须填写原因');

        $now = date('Y-m-d H:i:s');
        Db::name(self::CHANGE_TABLE)->where('change_id', $changeId)->update([
            'status' => 2,
            'fail_msg' => $reason,
            'auditor' => 'uid:' . $adminUid,
            'audit_time' => $now,
            'update_time' => $now,
        ]);

        return ['change_id' => $changeId, 'mer_id' => (int)$row['mer_id'], 'uid' => (int)$row['uid'], 'reason' => $reason];
    }

    private function decode($value): array
    {
        if (!is_string($value) || $value === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }
}
