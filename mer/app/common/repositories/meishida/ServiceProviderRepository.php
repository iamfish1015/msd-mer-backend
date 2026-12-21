<?php
// +----------------------------------------------------------------------
// | 每食达 P1-3：服务商工作台
// | 我的商户 / 区域订单 / 推广员 / 分销员 / 绑定 / 收益
// | 2026-12-12 角色9 P1-2 收口：服务商「拓展/认领商户」申请 → 平台审核 → 写商户归属
// |   存储复用 eb_meishida_merchant_owner：owner_type=service_provider + status=0 + source=sp_apply
// |   作为「待审核申请」行（不新增表）；status=1 才是生效归属，`active()/isProvider()` 只认 status=1，
// |   因此待审行不会提前授予服务商权限。审核通过调用 MerchantOwnerRepository::save() 正式转正。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ServiceProviderRepository
{
    const OWNER = 'meishida_merchant_owner';
    const BINDING = 'meishida_role_binding';
    const RELATION = 'meishida_role_relation';
    const PROMOTER = 'meishida_promoter';
    const DM = 'meishida_distributor_merchant';
    const INCOME = 'meishida_role_income';
    const INCOME_LOG = 'meishida_role_income_log';

    /** 平台：服务商列表（绑定表 + 商户归属去重） */
    public function adminList(array $where, int $page, int $limit): array
    {
        $uids = Db::name(self::BINDING)->where('role_key', 'service_provider')
            ->where('status', 1)->where('is_del', 0)->column('uid');
        $ownerUids = Db::name(self::OWNER)->where('owner_type', 'service_provider')
            ->where('status', 1)->where('is_del', 0)->column('owner_uid');
        $uids = array_values(array_unique(array_filter(array_map('intval', array_merge($uids, $ownerUids)))));
        if (!$uids) return ['count' => 0, 'list' => []];

        $userQuery = Db::name('user')->whereIn('uid', $uids);
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $userQuery->where(function ($q) use ($kw) {
                $q->whereLike('nickname', $kw)->whereOr('phone', 'like', $kw);
            });
        }
        $users = $userQuery->field('uid,nickname,phone')->select()->toArray();
        $userMap = [];
        foreach ($users as $user) $userMap[(int)$user['uid']] = $user;
        $filtered = array_keys($userMap);
        if (!$filtered) return ['count' => 0, 'list' => []];

        $countRows = Db::name(self::OWNER)->where('owner_type', 'service_provider')->where('status', 1)
            ->where('is_del', 0)->whereIn('owner_uid', $filtered)
            ->field('owner_uid,count(*) as c')->group('owner_uid')->select()->toArray();
        $merCounts = [];
        foreach ($countRows as $countRow) $merCounts[(int)$countRow['owner_uid']] = (int)$countRow['c'];
        $incomes = Db::name(self::INCOME)->where('role_key', 'service_provider')
            ->whereIn('uid', $filtered)->column('income_amount', 'uid');

        $rows = [];
        foreach ($filtered as $uid) {
            $rows[] = [
                'uid' => $uid,
                'nickname' => (string)($userMap[$uid]['nickname'] ?? ''),
                'phone' => (string)($userMap[$uid]['phone'] ?? ''),
                'merchant_count' => (int)($merCounts[$uid] ?? 0),
                'income_total' => round((float)($incomes[$uid] ?? 0), 2),
            ];
        }
        usort($rows, function ($a, $b) { return $b['merchant_count'] <=> $a['merchant_count']; });
        $count = count($rows);
        $offset = max(0, ($page - 1) * $limit);
        return ['count' => $count, 'list' => array_slice($rows, $offset, $limit)];
    }

    /** 平台：服务商详情（概览/商户/团队/绑定） */
    public function adminDetail(int $uid): array
    {
        if ($uid <= 0) throw new ValidateException('服务商 uid 必填');
        return [
            'overview' => $this->overview($uid),
            'merchants' => $this->merchants($uid, 1, 50),
            'team' => $this->team($uid),
            'bindings' => $this->bindings($uid),
        ];
    }

    /** 是否服务商：绑定表或商户归属任一命中 */
    public function isProvider(int $uid): bool
    {
        if ($uid <= 0) return false;
        $bound = Db::name(self::BINDING)->where('uid', $uid)->where('role_key', 'service_provider')
            ->where('status', 1)->where('is_del', 0)->count();
        if ($bound) return true;
        return Db::name(self::OWNER)->where('owner_type', 'service_provider')->where('owner_uid', $uid)
            ->where('status', 1)->where('is_del', 0)->count() > 0;
    }

    private function ownedMerIds(int $uid): array
    {
        if ($uid <= 0) return [];
        return array_map('intval', Db::name(self::OWNER)->where('owner_type', 'service_provider')
            ->where('owner_uid', $uid)->where('status', 1)->where('is_del', 0)
            ->column('mer_id'));
    }

    /** 概览：商户数、30日订单/GMV、累计与本月分润 */
    public function overview(int $uid): array
    {
        $merIds = $this->ownedMerIds($uid);
        $start = date('Y-m-d H:i:s', strtotime('-30 days'));
        $orderCount = 0;
        $gmv = 0.0;
        $recent = [];
        if ($merIds) {
            $base = Db::name('store_order')->where('paid', 1)->where('is_del', 0)
                ->whereIn('mer_id', $merIds);
            $orderCount = (int)(clone $base)->where('create_time', '>=', $start)->count();
            $gmv = (float)(clone $base)->where('create_time', '>=', $start)->sum('pay_price');
            $recent = Db::name('store_order')->alias('o')
                ->leftJoin('merchant m', 'm.mer_id = o.mer_id')
                ->where('o.paid', 1)->where('o.is_del', 0)->whereIn('o.mer_id', $merIds)
                ->field('o.order_id,o.mer_id,o.pay_price,o.create_time,m.mer_name')
                ->order('o.order_id desc')->limit(5)->select()->toArray();
            foreach ($recent as &$item) $item['pay_price'] = round((float)$item['pay_price'], 2);
            unset($item);
        }
        $incomeTotal = (float)Db::name(self::INCOME)->where('uid', $uid)
            ->where('role_key', 'service_provider')->sum('income_amount');
        $monthStart = date('Y-m-01 00:00:00');
        $monthIncome = (float)Db::name(self::INCOME_LOG)->where('uid', $uid)
            ->where('role_key', 'service_provider')->where('status', 1)
            ->where('create_time', '>=', $monthStart)->sum('amount');
        return [
            'is_provider' => $this->isProvider($uid),
            'merchant_count' => count($merIds),
            'order_count_30d' => $orderCount,
            'gmv_30d' => round($gmv, 2),
            'income_total' => round($incomeTotal, 2),
            'income_month' => round($monthIncome, 2),
            'recent_orders' => $recent,
        ];
    }

    /** 我的商户：基础信息 + 近30日订单/成交 */
    public function merchants(int $uid, int $page, int $limit): array
    {
        $merIds = $this->ownedMerIds($uid);
        if (!$merIds) return ['count' => 0, 'list' => []];
        $start = date('Y-m-d H:i:s', strtotime('-30 days'));
        $count = count($merIds);
        $rows = Db::name('merchant')->whereIn('mer_id', $merIds)->where('is_del', 0)
            ->field('mer_id,mer_name,mer_city,mer_address,sales,create_time')
            ->order('mer_id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$row) {
            $merId = (int)$row['mer_id'];
            $row['order_count_30d'] = (int)Db::name('store_order')->where('mer_id', $merId)
                ->where('paid', 1)->where('is_del', 0)->where('create_time', '>=', $start)->count();
            $row['gmv_30d'] = round((float)Db::name('store_order')->where('mer_id', $merId)
                ->where('paid', 1)->where('is_del', 0)->where('create_time', '>=', $start)->sum('pay_price'), 2);
        }
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    /** 我的商户订单（已支付） */
    public function orders(int $uid, int $page, int $limit): array
    {
        $merIds = $this->ownedMerIds($uid);
        if (!$merIds) return ['count' => 0, 'list' => []];
        $query = Db::name('store_order')->alias('o')
            ->leftJoin('merchant m', 'm.mer_id = o.mer_id')
            ->where('o.paid', 1)->where('o.is_del', 0)->whereIn('o.mer_id', $merIds);
        $count = (int)(clone $query)->count();
        $rows = $query->field('o.order_id,o.mer_id,o.pay_price,o.create_time,m.mer_name')
            ->order('o.order_id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$item) $item['pay_price'] = round((float)$item['pay_price'], 2);
        unset($item);
        return ['count' => $count, 'list' => $rows];
    }

    /** 我的推广员/分销员 */
    public function team(int $uid): array
    {
        $merIds = $this->ownedMerIds($uid);
        $relations = Db::name(self::RELATION)->where('parent_uid', $uid)
            ->where('is_del', 0)->where('status', 1)->select()->toArray();
        $promoterUids = [];
        $distributorUids = [];
        foreach ($relations as $rel) {
            $role = (string)$rel['child_role'];
            if ($role === 'promoter') $promoterUids[] = (int)$rel['child_uid'];
            if (in_array($role, ['salesman', 'distributor'], true)) $distributorUids[] = (int)$rel['child_uid'];
        }
        $promoters = Db::name(self::PROMOTER)->alias('p')
            ->leftJoin('user u', 'u.uid = p.uid')->where('p.status', 1)
            ->where(function ($q) use ($uid) {
                $q->where('p.parent_uid', $uid);
            })
            ->field('p.uid,p.role,p.parent_uid,p.mer_id,p.upgraded_distributor_uid,u.nickname,u.phone')
            ->select()->toArray();
        $promoterMap = [];
        foreach ($promoters as $row) $promoterMap[(int)$row['uid']] = $row;
        foreach ($promoterUids as $promoterUid) {
            if (!isset($promoterMap[$promoterUid])) {
                $user = Db::name('user')->where('uid', $promoterUid)->field('nickname,phone')->find() ?: [];
                $promoterMap[$promoterUid] = ['uid' => $promoterUid, 'role' => 1, 'parent_uid' => $uid,
                    'mer_id' => 0, 'upgraded_distributor_uid' => 0,
                    'nickname' => $user['nickname'] ?? '', 'phone' => $user['phone'] ?? ''];
            }
        }
        $promoterList = [];
        foreach ($promoterMap as $row) {
            $promoterList[] = [
                'uid' => (int)$row['uid'],
                'nickname' => (string)($row['nickname'] ?? ''),
                'phone' => (string)($row['phone'] ?? ''),
                'parent_uid' => (int)$row['parent_uid'],
                'upgraded' => (int)$row['upgraded_distributor_uid'] > 0,
            ];
        }

        $dmRows = $merIds ? Db::name(self::DM)->where('status', 1)->where('is_del', 0)
            ->whereIn('mer_id', $merIds)->field('distributor_uid,mer_id')->select()->toArray() : [];
        $dmCount = [];
        foreach ($dmRows as $dm) {
            $dmUid = (int)$dm['distributor_uid'];
            if ($dmUid <= 0) continue;
            $distributorUids[] = $dmUid;
            $dmCount[$dmUid] = ($dmCount[$dmUid] ?? 0) + 1;
        }
        $distributorUids = array_values(array_unique(array_filter($distributorUids)));
        $users = $distributorUids
            ? Db::name('user')->whereIn('uid', $distributorUids)->field('uid,nickname,phone')->select()->toArray() : [];
        $userMap = [];
        foreach ($users as $user) $userMap[(int)$user['uid']] = $user;
        $distributorList = [];
        foreach ($distributorUids as $distributorUid) {
            $distributorList[] = [
                'uid' => $distributorUid,
                'nickname' => (string)($userMap[$distributorUid]['nickname'] ?? ''),
                'phone' => (string)($userMap[$distributorUid]['phone'] ?? ''),
                'merchant_count' => (int)($dmCount[$distributorUid] ?? 0),
            ];
        }
        return [
            'summary' => ['promoter' => count($promoterList), 'distributor' => count($distributorList)],
            'promoters' => $promoterList,
            'distributors' => $distributorList,
        ];
    }

    /** 商户↔分销员绑定列表 */
    public function bindings(int $uid): array
    {
        $merIds = $this->ownedMerIds($uid);
        if (!$merIds) return ['list' => []];
        $rows = Db::name(self::DM)->alias('d')
            ->leftJoin('merchant m', 'm.mer_id = d.mer_id')
            ->leftJoin('user u', 'u.uid = d.distributor_uid')
            ->whereIn('d.mer_id', $merIds)->where('d.is_del', 0)
            ->field('d.bind_id,d.distributor_uid,d.mer_id,d.status,d.merchant_confirm,d.source,d.remark,d.create_time,m.mer_name,u.nickname,u.phone')
            ->order('d.bind_id desc')->limit(100)->select()->toArray();
        return ['list' => $rows];
    }

    /** 服务商为其名下商户绑定分销员 */
    public function bind(int $uid, int $distributorUid, int $merId): array
    {
        $merIds = $this->ownedMerIds($uid);
        if (!in_array($merId, $merIds, true)) {
            throw new ValidateException('该商户不在你的服务范围内');
        }
        return app()->make(DistributorMerchantRepository::class)->save([
            'distributor_uid' => $distributorUid,
            'mer_id' => $merId,
            'bound_by_uid' => $uid,
            'source' => 'service_provider',
            'remark' => '服务商绑定',
        ]);
    }

    // ================== 角色9 P1-2：服务商拓展商户（申请→平台审核→归属） ==================

    const APPLY_SOURCE = 'sp_apply';

    /**
     * 服务商提交「拓展/认领商户」申请（待平台审核）
     * 支持按 mer_id 或 商户名称精确匹配；同一商户只能有一条待审申请。
     * @return array{apply_id:int,mer_id:int,mer_name:string,status:int,status_text:string}
     */
    public function merchantApplySave(int $uid, array $data): array
    {
        if (!$this->isProvider($uid)) throw new ValidateException('你还不是服务商，暂不能拓展商户');
        // 归属写入要求服务商角色绑定生效（MerchantOwnerRepository::save 会校验），缺绑定先拦，避免审核通过时才失败
        $bound = Db::name(self::BINDING)->where('uid', $uid)->where('role_key', 'service_provider')
            ->where('status', 1)->where('is_del', 0)->count();
        if (!$bound) throw new ValidateException('服务商资格未生效（缺少服务商角色绑定），请先在「角色入驻」审核通过');
        $merId = max(0, (int)($data['mer_id'] ?? 0));
        $merName = trim((string)($data['mer_name'] ?? ''));
        if ($merId <= 0 && $merName !== '') {
            $merId = (int)Db::name('merchant')->where('mer_name', $merName)->where('is_del', 0)->value('mer_id');
        }
        if ($merId <= 0) throw new ValidateException('请填写商户ID或准确的商户名称');
        $merchant = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)
            ->field('mer_id,mer_name,mer_city,mer_phone')->find();
        if (!$merchant) throw new ValidateException('商户不存在或已关闭');

        // 已是本人名下商户：直接返回（幂等，不重复申请）
        $owned = Db::name(self::OWNER)->where('mer_id', $merId)->where('owner_type', 'service_provider')
            ->where('owner_uid', $uid)->where('status', 1)->where('is_del', 0)->count();
        if ($owned) throw new ValidateException('该商户已归属你名下，无需重复申请');
        // 同商户已有待审申请（任何服务商）：不重复受理，避免审核台重复
        $pending = Db::name(self::OWNER)->where('mer_id', $merId)->where('owner_type', 'service_provider')
            ->where('source', self::APPLY_SOURCE)->where('status', 0)->where('is_del', 0)->find();
        if ($pending) {
            if ((int)$pending['owner_uid'] === $uid) throw new ValidateException('你已提交该商户的拓展申请，请等待平台审核');
            throw new ValidateException('该商户已有服务商拓展申请待审核');
        }
        $remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 200);
        $now = date('Y-m-d H:i:s');
        $applyId = (int)Db::name(self::OWNER)->insertGetId([
            'mer_id' => $merId,
            'owner_type' => 'service_provider',
            'owner_uid' => $uid,
            'acquired_by_promoter_uid' => 0,
            'source' => self::APPLY_SOURCE,
            'status' => 0,
            'effective_from' => null,
            'effective_to' => null,
            'remark' => mb_substr('服务商拓展申请' . ($remark !== '' ? '：' . $remark : ''), 0, 255),
            'create_time' => $now,
            'update_time' => $now,
            'is_del' => 0,
        ]);
        return ['apply_id' => $applyId, 'mer_id' => $merId,
            'mer_name' => (string)$merchant['mer_name'], 'status' => 0,
            'status_text' => '待平台审核'];
    }

    /** 服务商：我的拓展申请（含状态） */
    public function merchantApplies(int $uid, int $page = 1, int $limit = 20): array
    {
        if ($uid <= 0) return ['count' => 0, 'list' => []];
        $query = Db::name(self::OWNER)->alias('o')
            ->leftJoin('merchant m', 'm.mer_id = o.mer_id')
            ->where('o.owner_uid', $uid)->where('o.owner_type', 'service_provider');
        $count = (int)(clone $query)->count();
        $rows = $query->field('o.owner_id,o.mer_id,o.source,o.status,o.is_del,o.remark,o.create_time,o.update_time,m.mer_name,m.mer_city')
            ->order('o.owner_id desc')->page(max(1, $page), min(100, max(1, $limit)))->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $isApply = (string)$row['source'] === self::APPLY_SOURCE;
            $isDel = (int)$row['is_del'] === 1;
            $remark = (string)$row['remark'];
            if ($isApply && $isDel) {
                // 审核后申请行软删：remark 留「通过→owner#N」或「驳回：原因」
                $status = mb_strpos($remark, '驳回') !== false ? 3 : 2;
            } elseif ((int)$row['status'] === 1) {
                $status = 2;   // 已生效归属
            } else {
                $status = 0;   // 待平台审核
            }
            $list[] = [
                'apply_id' => (int)$row['owner_id'],
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => (string)($row['mer_name'] ?? ''),
                'mer_city' => (string)($row['mer_city'] ?? ''),
                'status' => $status,
                'status_text' => [0 => '待平台审核', 2 => '已通过（已归属）', 3 => '已驳回'][$status] ?? '未知',
                'remark' => $remark,
                'create_time' => (string)$row['create_time'],
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    /** 平台：服务商拓展申请列表（status=0 待审（默认） / 2 已通过 / 3 已驳回 / -1 全部） */
    public function merchantApplyAdminList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::OWNER)->alias('o')
            ->leftJoin('merchant m', 'm.mer_id = o.mer_id')
            ->leftJoin('user u', 'u.uid = o.owner_uid')
            ->where('o.owner_type', 'service_provider')->where('o.source', self::APPLY_SOURCE);
        $status = isset($where['status']) && $where['status'] !== '' ? (int)$where['status'] : 0;
        if ($status === 0) {
            $query->where('o.status', 0)->where('o.is_del', 0);
        } elseif ($status === 2) {
            // 已通过：审核时软删申请行并写 owner_id 到 remark，保留可追溯
            $query->where('o.is_del', 1)->whereLike('o.remark', '%通过→owner#%');
        } elseif ($status === 3) {
            $query->where('o.is_del', 1)->whereLike('o.remark', '%驳回%');
        }
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $query->where(function ($q) use ($kw) {
                $q->whereLike('m.mer_name', $kw)->whereOr('u.nickname', 'like', $kw)
                    ->whereOr('u.phone', 'like', $kw);
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('o.owner_id,o.mer_id,o.owner_uid,o.source,o.status,o.is_del,o.remark,o.create_time,'
            . 'm.mer_name,m.mer_city,u.nickname,u.phone')
            ->order('o.owner_id desc')->page(max(1, $page), min(100, max(1, $limit)))->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'apply_id' => (int)$row['owner_id'],
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => (string)($row['mer_name'] ?? ''),
                'mer_city' => (string)($row['mer_city'] ?? ''),
                'provider_uid' => (int)$row['owner_uid'],
                'provider_nickname' => (string)($row['nickname'] ?? ''),
                'provider_phone' => (string)($row['phone'] ?? ''),
                'is_apply' => (string)$row['source'] === self::APPLY_SOURCE,
                'status' => (int)$row['status'],
                'status_text' => (int)$row['is_del'] === 1
                    ? (mb_strpos((string)$row['remark'], '驳回') !== false ? '已驳回' : '已通过')
                    : '待审核',
                'remark' => (string)$row['remark'],
                'create_time' => (string)$row['create_time'],
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    /** 平台：审核服务商拓展申请（2 通过→写归属 / 3 驳回） */
    public function merchantApplyAudit(int $applyId, int $status, int $adminUid, string $remark = ''): array
    {
        if (!in_array($status, [2, 3], true)) throw new ValidateException('审核状态无效');
        $remark = mb_substr(trim($remark), 0, 255);
        if ($status === 3 && $remark === '') throw new ValidateException('请填写驳回原因');
        $row = Db::name(self::OWNER)->where('owner_id', $applyId)->where('owner_type', 'service_provider')
            ->where('source', self::APPLY_SOURCE)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('拓展申请不存在');
        if ((int)$row['status'] !== 0) throw new ValidateException('该申请已被处理');
        $now = date('Y-m-d H:i:s');
        if ($status === 3) {
            Db::name(self::OWNER)->where('owner_id', $applyId)->update([
                'is_del' => 1, 'status' => 0,
                'remark' => mb_substr((string)$row['remark'] . '｜驳回：' . $remark, 0, 255),
                'update_time' => $now,
            ]);
            return ['apply_id' => $applyId, 'status' => 3];
        }
        // 通过：正式写归属（同商户已有归属则走转移，必须带原因）
        $result = app()->make(MerchantOwnerRepository::class)->save([
            'mer_id' => (int)$row['mer_id'],
            'owner_type' => 'service_provider',
            'owner_uid' => (int)$row['owner_uid'],
            'source' => 'service_provider_extend',
            'transfer_reason' => $remark !== '' ? $remark : '服务商拓展申请通过',
            'remark' => '服务商拓展申请通过' . ($remark !== '' ? '：' . $remark : ''),
        ]);
        // 申请行软删（已转正为 status=1 归属行，保留 oplog 审计）
        Db::name(self::OWNER)->where('owner_id', $applyId)->update([
            'is_del' => 1,
            'remark' => mb_substr((string)$row['remark'] . '｜通过→owner#' . (int)($result['owner_id'] ?? 0), 0, 255),
            'update_time' => $now,
        ]);
        return ['apply_id' => $applyId, 'status' => 2, 'owner_id' => (int)($result['owner_id'] ?? 0),
            'transferred' => (bool)($result['transferred'] ?? false)];
    }
}
