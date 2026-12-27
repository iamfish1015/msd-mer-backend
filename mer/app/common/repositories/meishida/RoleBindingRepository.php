<?php
// +----------------------------------------------------------------------
// | 每食达 P1：服务商/团长/区域合伙人收益绑定
// | 解析优先级：商户级绑定 > 全平台绑定（mer_id=0）
// | 2026-12-12 角色8修复：角色白名单补 province/city（区域合伙人绑定，按 07 号模型落 role_binding）
// | 2026-12-12 交叉审核 #4 收口（P1）：团长（leader/leader_l1/leader_l2）全平台兜底
// |   禁止再按「id desc 最新一条」回落（多团长时会跨店错归属）。改为：
// |   ① 商户级绑定（mer_id=订单商户）严格命中；
// |   ② 全平台绑定按「团长辖区(leader_profile.region_name) 含订单商户城市」过滤，
// |      唯一命中才归属，多命中/零命中一律 uid=0（待归属，不丢账、不错发）；
// |   ③ 团购主链不走本解析：`GroupBuyRepository::createSettlement` 用 activity.leader_uid/level
// |      直接映射（复用 mapGroupLeader），订单与活动天然同商户，不存在跨店。
// |   服务商同口径：优先商户归属表 merchant_owner（权威归属），再绑定表，全平台绑定歧义→待归属。
// | 2026-12-14 分润 P1 T3（双读过渡）：
// |   开关 profit.channel_tree_read=1 时先读 channel_tree（新归因唯一来源），未命中回落本文件旧逻辑；
// |   开关缺省/为 0 时保持原逻辑，旧接口零影响。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\OwnershipMeta;
use think\exception\ValidateException;
use think\facade\Db;

class RoleBindingRepository
{
    const TABLE = 'meishida_role_binding';
    /** 解析器白名单（保持既有 resolveUid/resolveUidForOrder 语义不变） */
    const ROLES = [
        'service_provider' => '服务商',
        'leader' => '团长',
        'leader_l1' => '一级团长',
        'leader_l2' => '二级团长',
        'province' => '省合伙人',
        'city' => '城市合伙人',
    ];
    /** 后台绑定可写角色（P0：补 salesman 分销员；province/city 仅供区域合伙人/审核内部调用） */
    const BINDABLE_ROLES = [
        'service_provider' => '服务商',
        'leader' => '团长',
        'leader_l1' => '一级团长',
        'leader_l2' => '二级团长',
        'salesman' => '分销员',
        'province' => '省合伙人',
        'city' => '城市合伙人',
        // 2026-12-27 Task 5：分润两线新增收益角色（RoleApply 审核通过自动写 role_binding 需要）
        'factory' => '工厂',
        'dealer' => '经销商',
    ];

    public function lst(array $where): array
    {
        $page = max(1, (int)($where['page'] ?? 1));
        $limit = min(100, max(1, (int)($where['limit'] ?? 20)));
        $query = Db::name(self::TABLE)->alias('b')->leftJoin('user u', 'u.uid = b.uid')
            ->where('b.is_del', 0);
        if (!empty($where['role_key'])) $query->where('b.role_key', (string)$where['role_key']);
        if (!empty($where['mer_id'])) $query->where('b.mer_id', (int)$where['mer_id']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('b.status', (int)$where['status']);
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            if (preg_match('/^1\d{10}$/', $keyword)) {
                $query->where('u.phone', $keyword);
            } elseif (preg_match('/^\d{1,10}$/', $keyword)) {
                $query->where('b.uid', (int)$keyword);
            } else {
                $like = '%' . addcslashes($keyword, '\\%_') . '%';
                $query->where(function ($q) use ($like) {
                    $q->whereLike('u.nickname', $like)->whereOr('u.real_name', 'like', $like);
                });
            }
        }
        $count = (int)(clone $query)->count();
        $list = $query->field('b.*,u.nickname,u.real_name,u.phone')->order('b.id desc')
            ->page($page, $limit)->select()->toArray();
        $merIds = [];
        foreach ($list as $row) {
            if ((int)$row['mer_id'] > 0) $merIds[(int)$row['mer_id']] = true;
        }
        $merNames = empty($merIds) ? [] : Db::name('merchant')->whereIn('mer_id', array_keys($merIds))
            ->column('mer_name', 'mer_id');
        foreach ($list as &$row) {
            $row['role_name'] = OwnershipMeta::roleName((string)$row['role_key']);
            $row['mer_name'] = (int)$row['mer_id'] > 0
                ? (string)($merNames[(int)$row['mer_id']] ?? '') : '全平台';
            $row['owner_name'] = OwnershipMeta::displayName(
                (int)$row['uid'],
                (string)($row['real_name'] ?? ''),
                (string)($row['nickname'] ?? '')
            );
            // P0：列表不下发完整手机号；保留 phone 键（掩码值）兼容旧前端，新增 phone_masked 供新前端使用
            $phoneMasked = OwnershipMeta::maskPhone($row['phone'] ?? '');
            $row['phone_masked'] = $phoneMasked;
            $row['phone'] = $phoneMasked;
            $row['source_text'] = OwnershipMeta::bindingSourceText((string)($row['source'] ?? ''));
            $row['status_text'] = ((int)($row['status'] ?? 0) === 1) ? '启用' : '停用';
        }
        unset($row);
        return [
            'count' => $count,
            'list' => $list,
            'page' => $page,
            'limit' => $limit,
            'has_more' => ($page * $limit) < $count,
        ];
    }

    public function save(array $data): array
    {
        $roleKey = (string)($data['role_key'] ?? '');
        if (!isset(self::BINDABLE_ROLES[$roleKey])) throw new ValidateException('角色仅支持服务商/团长/分销员/区域合伙人/工厂/经销商');
        $uid = (int)($data['uid'] ?? 0);
        $phone = trim((string)($data['phone'] ?? ''));
        if ($uid <= 0 && $phone !== '') {
            $uid = (int)Db::name('user')->where('phone', $phone)->value('uid');
        }
        if ($uid <= 0) throw new ValidateException('未找到该手机号对应的用户，请确认已注册');
        $merId = max(0, (int)($data['mer_id'] ?? 0));
        if ($merId > 0 && !Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->count()) {
            throw new ValidateException('品牌不存在');
        }
        $name = mb_substr(trim((string)($data['name'] ?? '')), 0, 64);
        $now = date('Y-m-d H:i:s');
        // 唯一键 (role_key,mer_id,uid) 不含 is_del：软删行仍占用唯一键，必须复活 update 而非 insert
        $row = Db::name(self::TABLE)->where('role_key', $roleKey)->where('mer_id', $merId)
            ->where('uid', $uid)->find();
        if ($row) {
            Db::name(self::TABLE)->where('id', (int)$row['id'])->update([
                'name' => $name, 'status' => 1, 'is_del' => 0, 'update_time' => $now,
            ]);
            return ['id' => (int)$row['id'], 'updated' => true];
        }
        $id = (int)Db::name(self::TABLE)->insertGetId([
            'role_key' => $roleKey,
            'uid' => $uid,
            'mer_id' => $merId,
            'name' => $name,
            'status' => 1,
            'is_del' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        return ['id' => $id, 'created' => true];
    }

    public function remove(int $id): bool
    {
        Db::name(self::TABLE)->where('id', $id)->update([
            'is_del' => 1, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return true;
    }

    /** 角色 -> 收益人 uid；商户级优先，回落全平台 */
    public function resolveUid(string $roleKey, int $merId): int
    {
        if (!isset(self::ROLES[$roleKey])) return 0;
        $row = Db::name(self::TABLE)->where('role_key', $roleKey)->where('mer_id', $merId)
            ->where('is_del', 0)->where('status', 1)->order('id desc')->find();
        if (!$row) {
            $row = Db::name(self::TABLE)->where('role_key', $roleKey)->where('mer_id', 0)
                ->where('is_del', 0)->where('status', 1)->order('id desc')->find();
        }
        return $row ? (int)$row['uid'] : 0;
    }

    /**
     * 订单分润收益人解析（团长/服务商：防跨店错归属）
     * 团长类角色：商户级绑定 → 全平台绑定按辖区唯一命中，歧义→0。
     * 服务商：商户归属表(merchant_owner) → 商户级绑定 → 全平台绑定唯一命中，歧义→0。
     * @param array $order 订单行（需 order_id/mer_id/uid）
     * @param string $merCity 订单商户城市（可空；用于辖区匹配）
     * @return array{uid:int,source:string,reason:string} source=merchant_binding|owner|platform_binding|none
     */
    public function resolveUidForOrder(string $roleKey, array $order, string $merCity = ''): array
    {
        $merId = (int)($order['mer_id'] ?? 0);
        if (!isset(self::ROLES[$roleKey])) return ['uid' => 0, 'source' => 'none', 'reason' => '角色不合法'];

        // P1 T3 双读：开关打开时渠道树优先；未命中则继续走下方旧链路（miss 回落旧数据源）
        try {
            $channelTree = app()->make(ChannelTreeRepository::class);
            if ($channelTree->enabled()) {
                $hit = $channelTree->resolveUidForOrder($roleKey, $order, $merCity);
                if ((int)($hit['uid'] ?? 0) > 0) return $hit;
            }
        } catch (\Throwable $e) {
            // 渠道树表缺失/异常：按开关关闭处理，不影响旧链路
        }

        // ① 商户级绑定：订单商户与该绑定商户一致即为强归属
        if ($merId > 0) {
            $row = Db::name(self::TABLE)->where('role_key', $roleKey)->where('mer_id', $merId)
                ->where('is_del', 0)->where('status', 1)->order('id desc')->find();
            if ($row) return ['uid' => (int)$row['uid'], 'source' => 'merchant_binding', 'reason' => '品牌级绑定'];
        }

        // ② 服务商：商户归属表是权威来源（merchant_owner），优先于全平台绑定
        if ($roleKey === 'service_provider' && $merId > 0) {
            $ownerUid = (int)Db::name('meishida_merchant_owner')
                ->where('mer_id', $merId)->where('owner_type', 'service_provider')
                ->where('status', 1)->where('is_del', 0)->order('owner_id desc')->value('owner_uid');
            if ($ownerUid > 0) return ['uid' => $ownerUid, 'source' => 'owner', 'reason' => '品牌归属服务商'];
        }

        // ③ 全平台绑定兜底：团长按辖区唯一命中；服务商仅在唯一绑定时回溯（多绑定=歧义待归属）
        $rows = Db::name(self::TABLE)->where('role_key', $roleKey)->where('mer_id', 0)
            ->where('is_del', 0)->where('status', 1)->field('id,uid')->order('id desc')->select()->toArray();
        if (!$rows) return ['uid' => 0, 'source' => 'none', 'reason' => '未绑定'];
        if (in_array($roleKey, self::LEADER_ROLES, true)) {
            // 补团长档案辖区，供防跨店过滤（一次查询批量取）
            $uids = array_values(array_unique(array_map('intval', array_column($rows, 'uid'))));
            $profiles = Db::name('meishida_leader_profile')->whereIn('uid', $uids)
                ->where('is_del', 0)->field('uid,region_name')->select()->toArray();
            $regionMap = array_column($profiles, 'region_name', 'uid');
            foreach ($rows as &$row) {
                $row['region_name'] = (string)($regionMap[(int)$row['uid']] ?? '');
            }
            unset($row);
            $picked = self::pickPlatformLeader($rows, $merCity);
            if ($picked['uid'] > 0) {
                return ['uid' => (int)$picked['uid'], 'source' => 'platform_binding', 'reason' => $picked['reason']];
            }
            return ['uid' => 0, 'source' => 'none', 'reason' => $picked['reason']];
        }
        // 服务商等：全平台绑定唯一才回溯，多条=归属歧义 → 待归属（人工在「商户归属」绑定后自动生效）
        $distinct = array_values(array_unique(array_map('intval', array_column($rows, 'uid'))));
        if (count($distinct) === 1) {
            return ['uid' => (int)$distinct[0], 'source' => 'platform_binding', 'reason' => '全平台唯一绑定'];
        }
        return ['uid' => 0, 'source' => 'none', 'reason' => '多个全平台服务商绑定（归属歧义），待人工归属'];
    }

    /**
     * 团购团长等级 → 角色 uid 映射（纯函数，回归用例直接调用）
     * 一级团长（level=1）：leader_l1/leader 均归其本人；leader_l2 无。
     * 二级团长（level=2）：leader_l2 归二级本人，leader_l1 归其父级一级团长。
     */
    public static function mapGroupLeader(string $roleKey, int $leaderLevel, int $leaderUid, int $parentUid): int
    {
        if ($leaderUid <= 0) return 0;
        // 通用「团长」= 开团团长本人（一级/二级都归本人）
        if ($roleKey === 'leader') return $leaderUid;
        if ($roleKey === 'leader_l2') {
            return $leaderLevel === 2 ? $leaderUid : 0;
        }
        if ($leaderLevel === 2) return $parentUid > 0 ? $parentUid : 0;
        return $leaderUid;
    }

    /**
     * 全平台绑定防跨店选取（纯函数，回归用例直接调用）
     * 规则：按团长档案辖区 region_name 是否含订单商户城市过滤；
     *       唯一命中 → 归属；多命中（歧义）→ 0；零命中 → 0；
     *       商户城市为空时：仅当全平台绑定唯一一条才归属，否则 0。
     * @param array $rows 平台级绑定行（含 uid；可选 region_name/region_names）
     * @param string $merCity 订单商户城市，如「南宁市」
     * @return array{uid:int,reason:string,matched:int}
     */
    public static function pickPlatformLeader(array $rows, string $merCity): array
    {
        $rows = array_values(array_filter($rows, function ($r) {
            return (int)($r['uid'] ?? 0) > 0;
        }));
        if (!$rows) return ['uid' => 0, 'reason' => '未绑定', 'matched' => 0];
        $city = trim($merCity);
        if ($city === '') {
            if (count($rows) === 1) return ['uid' => (int)$rows[0]['uid'], 'reason' => '全平台唯一绑定', 'matched' => 1];
            return ['uid' => 0, 'reason' => '订单品牌城市缺失且存在多个全平台团长绑定，待人工归属', 'matched' => 0];
        }
        $variants = [$city];
        $bare = preg_replace('/市$/u', '', $city);
        if ($bare !== '' && $bare !== $city) $variants[] = $bare;
        $matched = [];
        foreach ($rows as $row) {
            $scope = (string)($row['region_name'] ?? ($row['region_names'] ?? ''));
            if (self::regionMatchesCity($scope, $variants)) $matched[(int)$row['uid']] = true;
        }
        $uids = array_keys($matched);
        if (count($uids) === 1) return ['uid' => (int)$uids[0], 'reason' => '辖区唯一命中', 'matched' => 1];
        if (count($uids) === 0) return ['uid' => 0, 'reason' => '无团长辖区覆盖订单品牌城市，待人工归属', 'matched' => 0];
        return ['uid' => 0, 'reason' => '多个团长辖区覆盖同一品牌（归属歧义），待人工归属', 'matched' => count($uids)];
    }

    /** 辖区文本是否覆盖城市（纯函数） */
    public static function regionMatchesCity(string $region, array $cityVariants): bool
    {
        $region = trim($region);
        if ($region === '') return false;
        foreach ($cityVariants as $city) {
            $city = trim((string)$city);
            if ($city === '') continue;
            if (mb_strpos($region, $city) !== false) return true;
            $bare = preg_replace('/市$/u', '', $city);
            if ($bare !== '' && $bare !== $city && mb_strpos($region, $bare) !== false) return true;
        }
        return false;
    }

    /** 团长类角色 key */
    const LEADER_ROLES = ['leader', 'leader_l1', 'leader_l2'];

    /** P1 F2：全平台分销员兜底开关（缺行/非 1 = 关闭；默认 0） */
    const GLOBAL_SALESMAN_FALLBACK_KEY = 'msd_profit_global_salesman_fallback';

    /** 全平台分销员兜底开关（直读表，避免常驻进程缓存；缺行/异常按关闭处理） */
    public function globalSalesmanFallbackEnabled(): bool
    {
        try {
            $value = Db::name('meishida_commission_config')
                ->where('config_key', self::GLOBAL_SALESMAN_FALLBACK_KEY)
                ->where('status', 1)->value('value');
        } catch (\Throwable $e) {
            return false;
        }
        return $value !== null && (string)$value === '1';
    }

    /**
     * P1 F2：分销员绑定解析（商户级优先；全平台兜底受「开关 + 唯一性」双保护）
     * - 开关 msd_profit_global_salesman_fallback=0（默认/缺行）→ 不做全平台兜底，返回 unattributed；
     * - 开关=1 且全平台绑定 >1 条 → 视为歧义，返回 uid=0 待人工归属（不再按 id 最大任取一条）；
     * - 开关=1 且全平台绑定恰 1 条 → 兜底归该 uid。
     * @return array{uid:int,source:string,reason:string,ambiguous?:bool}
     */
    public function resolveSalesmanBinding(int $merId): array
    {
        $roleKeys = ['salesman', 'distributor'];
        if ($merId > 0) {
            $row = Db::name(self::TABLE)->whereIn('role_key', $roleKeys)
                ->where('mer_id', $merId)->where('is_del', 0)->where('status', 1)
                ->order('id desc')->find();
            if ($row) {
                return ['uid' => (int)$row['uid'], 'source' => 'merchant_binding', 'reason' => '品牌级分销员绑定'];
            }
        }
        if (!$this->globalSalesmanFallbackEnabled()) {
            return ['uid' => 0, 'source' => 'unattributed',
                'reason' => '无分销员归因（invite_bind/订单归因/品牌级绑定均未命中；全平台兜底开关 '
                    . self::GLOBAL_SALESMAN_FALLBACK_KEY . '=0 关闭）'];
        }
        $rows = Db::name(self::TABLE)->whereIn('role_key', $roleKeys)
            ->where('mer_id', 0)->where('is_del', 0)->where('status', 1)
            ->field('id,uid,create_time')->order('create_time asc, id asc')->select()->toArray();
        if (!$rows) {
            return ['uid' => 0, 'source' => 'unattributed', 'reason' => '无分销员归因（无可用全平台分销员绑定）'];
        }
        if (count($rows) > 1) {
            return ['uid' => 0, 'source' => 'ambiguous', 'ambiguous' => true,
                'reason' => '全平台分销员绑定存在 ' . count($rows) . ' 条（uid='
                    . implode('/', array_column($rows, 'uid')) . '），歧义待人工归属（唯一性保护，不自动取 id 最大）'];
        }
        return ['uid' => (int)$rows[0]['uid'], 'source' => 'global_binding', 'reason' => '全平台分销员唯一绑定兜底'];
    }

    /**
     * P0-B 分销员收益人解析（订单分润归属兜底）
     * 口径：生效的 role_binding(role_key in salesman/distributor) 即收益人；
     *       商户级绑定优先，回落全平台（mer_id=0，分销员申请的「全平台」通道）
     * @param int $merId 订单商户ID
     * @return int 0=未绑定（保持 uid=0 待归属，不丢账）
     */
    public function resolveSalesmanUid(int $merId): int
    {
        // P1 F2：统一走 resolveSalesmanBinding（开关+唯一性保护）
        $hit = $this->resolveSalesmanBinding($merId);
        return (int)($hit['uid'] ?? 0);
    }
}
