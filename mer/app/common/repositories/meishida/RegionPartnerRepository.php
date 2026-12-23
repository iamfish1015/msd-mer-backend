<?php
// +----------------------------------------------------------------------
// | 每食达二开：区域合伙人（省/市）D-785
// | 平台指定/申请审核开通 → 合伙人小程序查看区域数据（商户/订单/GMV/预估服务费）
// | 2026-12-12 角色8修复：
// |   P1-1 补区域合伙人自助申请状态、assign 同步写 role_binding(province/city)；
// |   P1-2 区域费按「单笔封顶」计算并记录承担方（商户/平台），账单明细逐单可见；
// |   P1-3 区域商户拓展：帮录商户 + 初审提交；
// |   P1-5 工作台「预估分润」与账单同口径（GMV×区域费率×合伙人分成，逐单封顶）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class RegionPartnerRepository
{
    const TABLE = 'meishida_region_partner';
    const MERCHANT_APPLY = 'meishida_region_merchant_apply';

    const LEVELS = [
        'province' => '省合伙人',
        'city' => '城市合伙人',
    ];

    /** 我是否是合伙人（我的页入口） */
    public function mine(int $uid): array
    {
        $rows = Db::name(self::TABLE)->where('uid', $uid)->where('is_del', 0)
            ->where('status', 1)->order('partner_id desc')->select()->toArray();
        $list = array_map([$this, 'format'], $rows);
        // 区域合伙人自助申请（role_apply role_key=province/city）最近一条，供 C 端展示审核进度
        $apply = Db::name('meishida_role_apply')->where('uid', $uid)
            ->whereIn('role_key', ['province', 'city'])->order('id desc')->find() ?: null;
        return [
            'is_partner' => count($list) > 0,
            'list' => $list,
            'apply' => $apply ? [
                'id' => (int)$apply['id'],
                'role_key' => (string)$apply['role_key'],
                'level_text' => ((string)$apply['role_key'] === 'province') ? '省合伙人' : '城市合伙人',
                'region_name' => (string)$apply['region'],
                'city_names' => (string)($apply['coverage_area'] ?? ''),
                'status' => (int)$apply['status'],
                'status_text' => [0 => '审核中', 1 => '已通过', 2 => '已驳回'][(int)$apply['status']] ?? '未知',
                'fail_msg' => (string)($apply['fail_msg'] ?? ''),
                'create_time' => (string)($apply['create_time'] ?? ''),
            ] : null,
        ];
    }

    /** 区域工作台数据 */
    public function workbench(int $uid, int $partnerId = 0): array
    {
        $query = Db::name(self::TABLE)->where('uid', $uid)->where('is_del', 0);
        if ($partnerId > 0) $query->where('partner_id', $partnerId);
        $row = $query->order('partner_id desc')->find();
        if (!$row) throw new ValidateException('您还不是区域合伙人');
        if ((int)$row['status'] !== 1) throw new ValidateException('合伙人资格已停用');
        $this->assertNotExpired($row);

        $cities = $this->citiesOf($row);
        // 商户 mer_city 存在「北海」「北海市」两种历史写法，统一做后缀兼容
        $variants = [];
        foreach ($cities as $city) {
            $variants[] = $city;
            $variants[] = preg_replace('/市$/u', '', $city);
        }
        $variants = array_values(array_unique(array_filter($variants)));

        $merQuery = Db::name('merchant')->where('is_del', 0);
        if ($variants) $merQuery->whereIn('mer_city', $variants);
        // 没有可匹配城市时不返回全区商户（避免省合伙人未填城市时统计全平台）
        $merIds = $variants ? $merQuery->column('mer_id') : [];
        $merCount = count($merIds);

        $start = date('Y-m-d H:i:s', strtotime('-30 days'));
        $orderCount = 0;
        $gmv = 0.0;
        $recent = [];
        $estOrders = [];
        if ($merCount > 0) {
            $orderQuery = Db::name('store_order')->where('paid', 1)->where('is_del', 0)
                ->where('create_time', '>=', $start)->whereIn('mer_id', $merIds);
            $orderCount = (int)(clone $orderQuery)->count();
            $gmv = (float)(clone $orderQuery)->sum('pay_price');
            // 预估分润同账单口径：逐单 min(单笔GMV×区域费率, 单笔封顶)
            $estOrders = (clone $orderQuery)->field('mer_id,pay_price')->limit(20000)->select()->toArray();
            $recent = Db::name('store_order')->alias('o')
                ->join('merchant m', 'm.mer_id = o.mer_id', 'left')
                ->where('o.paid', 1)->where('o.is_del', 0)->whereIn('o.mer_id', $merIds)
                ->field('o.order_id,o.mer_id,o.pay_price,o.create_time,m.mer_name')
                ->order('o.order_id desc')->limit(10)->select()->toArray();
            foreach ($recent as &$item) {
                $item['pay_price'] = round((float)$item['pay_price'], 2);
                $item['create_time'] = (string)$item['create_time'];
            }
            unset($item);
        }

        $rate = (float)$row['rate'];
        $feeRule = $this->resolveFeeRule((string)$row['level'], (string)$row['region_name'], 0);
        $feeEst = $estOrders ? $this->estimateFee($row, $estOrders) : 0.0;
        return [
            'partner' => $this->format($row),
            'stats' => [
                'merchant_count' => $merCount,
                'order_count_30d' => $orderCount,
                'gmv_30d' => round($gmv, 2),
                'rate_pct' => round($rate * 100, 2),
                // P1-5 口径修正：预估分润 = 区域费(逐单封顶) × 合伙人分成比例，与月度账单一致
                'fee_rate_pct' => round((float)$feeRule['value'] * 100, 4),
                'fee_cap' => round((float)$feeRule['max_amount'], 2),
                'fee_bearer' => (string)$feeRule['bearer'],
                'fee_source' => (string)$feeRule['source'],
                'fee_est_30d' => $feeEst,
                'bonus_est_30d' => round($feeEst * $rate, 2),
                'bonus_formula' => '近30天已支付订单逐单区域费(单笔封顶¥' . number_format((float)$feeRule['max_amount'], 2) . ')×' . round($rate * 100, 2) . '%',
                'cities' => $cities,
            ],
            'recent_orders' => $recent,
        ];
    }

    /** 预估区域费：逐单 min(单笔GMV×费率, 单笔封顶)，与 generateBill 同口径 */
    private function estimateFee(array $partner, array $orders): float
    {
        $ruleCache = [];
        $fee = 0.0;
        foreach ($orders as $order) {
            $merId = (int)($order['mer_id'] ?? 0);
            if (!isset($ruleCache[$merId])) {
                $ruleCache[$merId] = $this->resolveFeeRule((string)$partner['level'], (string)$partner['region_name'], $merId);
            }
            $fee += $this->calcOrderFee((float)($order['pay_price'] ?? 0), $ruleCache[$merId]);
        }
        return round($fee, 2);
    }

    /**
     * 区域费规则解析（优先级由高到低）：
     *   ① eb_meishida_region_fee：商户专属(mer_id) > 区域通用(mer_id=0)，且校验生效期；
     *   ② eb_meishida_commission_config region.province_rate/city_rate + region.max_amount + region.platform_bearer；
     *   ③ 硬编码兜底：省 0.2% / 市 0.5% / 单笔封顶 50 / 平台承担。
     * @return array{fee_type:string,value:float,max_amount:float,bearer:string,source:string}
     */
    public function resolveFeeRule(string $level, string $regionName, int $merId = 0): array
    {
        $level = $level === 'province' ? 'province' : 'city';
        $rule = [
            'fee_type' => 'ratio',
            'value' => $level === 'province' ? 0.002 : 0.005,
            'max_amount' => 50.0,
            'bearer' => 'platform',
            'source' => 'fallback',
        ];
        try {
            $cfg = app()->make(MeishidaCommissionConfigRepository::class);
            $rateCfg = $cfg->getFloat($level === 'province' ? 'region.province_rate' : 'region.city_rate', 0);
            if ($rateCfg > 0 && $rateCfg <= 0.05) {
                $rule['value'] = $rateCfg;
                $rule['source'] = 'commission_config';
            }
            $capCfg = $cfg->getFloat('region.max_amount', 50);
            $rule['max_amount'] = $capCfg > 0 ? $capCfg : 0.0;
            $rule['bearer'] = $cfg->getInt('region.platform_bearer', 1) === 1 ? 'platform' : 'merchant';
        } catch (\Throwable $e) {
            // 配置表缺失按兜底口径
        }
        try {
            $now = date('Y-m-d H:i:s');
            $rows = Db::name('meishida_region_fee')->where('level', $level)->where('status', 1)
                ->where('region_name', $regionName)
                ->where(function ($q) use ($now) {
                    $q->whereNull('effective_from')->whereOr('effective_from', '<=', $now);
                })
                ->where(function ($q) use ($now) {
                    $q->whereNull('effective_to')->whereOr('effective_to', '>=', $now);
                })
                ->order('mer_id desc,fee_id desc')->select()->toArray();
            $matched = null;
            foreach ($rows as $row) {
                $rowMerId = (int)$row['mer_id'];
                if ($rowMerId > 0 && $rowMerId !== $merId) continue;
                $matched = $row;
                break;
            }
            if ($matched) {
                $type = (string)$matched['fee_type'];
                $rule['fee_type'] = in_array($type, ['ratio', 'fixed_piece', 'fixed_order'], true) ? $type : 'ratio';
                $rule['value'] = (float)$matched['value'];
                $rule['max_amount'] = max(0, (float)$matched['max_amount']);
                $rule['bearer'] = (string)$matched['bearer'] === 'merchant' ? 'merchant' : 'platform';
                $rule['source'] = 'region_fee';
            }
        } catch (\Throwable $e) {
            // 区域费表缺失/异常时保留配置或兜底口径
        }
        return $rule;
    }

    /** 单笔区域费：比例按单笔GMV；固定按笔；按单笔封顶截断（返回实收） */
    private function calcOrderFee(float $payPrice, array $rule): float
    {
        $detail = $this->calcOrderFeeDetail($payPrice, $rule);
        return $detail['fee'];
    }

    /** 单笔区域费明细：raw=封顶前金额，fee=实收，capped=是否触发单笔封顶 */
    private function calcOrderFeeDetail(float $payPrice, array $rule): array
    {
        if ($payPrice <= 0) return ['raw' => 0.0, 'fee' => 0.0, 'capped' => false];
        $raw = (string)$rule['fee_type'] === 'ratio'
            ? $payPrice * (float)$rule['value']
            : (float)$rule['value'];
        $raw = round(max(0, $raw), 2);
        $cap = (float)$rule['max_amount'];
        $fee = $cap > 0 ? round(min($raw, $cap), 2) : $raw;
        return ['raw' => $raw, 'fee' => $fee, 'capped' => $fee < $raw - 0.0001];
    }

    /**
     * 平台：辖区团队（服务商/团长/推广员/分销员）
     * 口径：区域商户（mer_city 命中）+ 角色关系子节点；跨口径按 uid 去重
     */
    public function team(int $partnerId): array
    {
        $row = Db::name(self::TABLE)->where('partner_id', $partnerId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('合伙人不存在');
        $partnerUid = (int)$row['uid'];
        $variants = $this->cityVariants($row);
        $merIds = $variants
            ? array_map('intval', Db::name('merchant')->where('is_del', 0)->whereIn('mer_city', $variants)->column('mer_id'))
            : [];

        $relations = Db::name('meishida_role_relation')->where('parent_uid', $partnerUid)
            ->where('is_del', 0)->where('status', 1)->select()->toArray();
        $relationUids = [];
        foreach ($relations as $rel) {
            $relationUids[(string)$rel['child_role']][] = (int)$rel['child_uid'];
        }

        // 服务商：关系子节点 + 区域商户的 owner
        $ownerRows = $merIds ? Db::name('meishida_merchant_owner')
            ->where('owner_type', 'service_provider')->where('status', 1)->where('is_del', 0)
            ->whereIn('mer_id', $merIds)->select()->toArray() : [];
        $spUids = $relationUids['service_provider'] ?? [];
        $spMerCount = [];
        foreach ($ownerRows as $owner) {
            $uid = (int)$owner['owner_uid'];
            if ($uid <= 0) continue;
            $spUids[] = $uid;
            $spMerCount[$uid] = ($spMerCount[$uid] ?? 0) + 1;
        }
        $serviceProviders = $this->teamUsers($spUids);
        foreach ($serviceProviders as &$item) {
            $item['merchant_count'] = (int)($spMerCount[(int)$item['uid']] ?? 0);
        }
        unset($item);

        // 团长：区域商户的 leader 绑定 + 关系子节点
        $leaderQuery = Db::name('meishida_role_binding')->alias('b')
            ->leftJoin('user u', 'u.uid = b.uid')
            ->leftJoin('merchant m', 'm.mer_id = b.mer_id')
            ->where('b.is_del', 0)->where('b.status', 1)
            ->whereIn('b.role_key', ['leader', 'leader_l1', 'leader_l2']);
        $leaderQuery->where(function ($q) use ($merIds) {
            $q->where('b.mer_id', 0);
            if ($merIds) $q->whereOr('b.mer_id', 'in', $merIds);
        });
        $leaderRows = $leaderQuery->field('b.uid,b.role_key,b.mer_id,b.name,u.nickname,u.phone,m.mer_name')
            ->select()->toArray();
        $leaderMap = [];
        foreach ($leaderRows as $leader) {
            $uid = (int)$leader['uid'];
            if ($uid <= 0) continue;
            // 同一 uid 多口径命中时，优先保留商户级绑定
            if (isset($leaderMap[$uid]) && (int)$leaderMap[$uid]['mer_id'] > 0) continue;
            $leaderMap[$uid] = $leader;
        }
        foreach (['leader', 'leader_l1', 'leader_l2'] as $roleKey) {
            foreach (($relationUids[$roleKey] ?? []) as $uid) {
                if (!isset($leaderMap[$uid])) {
                    $leaderMap[$uid] = ['uid' => $uid, 'role_key' => $roleKey, 'mer_id' => 0,
                        'name' => '', 'nickname' => '', 'phone' => '', 'mer_name' => ''];
                }
            }
        }
        $leaderNames = ['leader' => '团长', 'leader_l1' => '一级团长', 'leader_l2' => '二级团长'];
        $leaders = [];
        foreach ($leaderMap as $leader) {
            $leaders[] = [
                'uid' => (int)$leader['uid'],
                'nickname' => (string)($leader['nickname'] ?? ''),
                'phone' => (string)($leader['phone'] ?? ''),
                'role_key' => (string)$leader['role_key'],
                'role_name' => $leaderNames[(string)$leader['role_key']] ?? '团长',
                'mer_id' => (int)$leader['mer_id'],
                'mer_name' => (string)($leader['mer_name'] ?? '') ?: ((int)$leader['mer_id'] > 0 ? ('商户#' . (int)$leader['mer_id']) : '全平台'),
                'name' => (string)($leader['name'] ?? ''),
            ];
        }

        // 推广员：关系子节点 + promoter.parent_uid + 区域商户直属推广员
        $promoterUids = $relationUids['promoter'] ?? [];
        $promoterQuery = Db::name('meishida_promoter')->alias('p')
            ->leftJoin('user u', 'u.uid = p.uid')
            ->where('p.status', 1);
        $promoterQuery->where(function ($q) use ($partnerUid, $merIds) {
            $q->where('p.parent_uid', $partnerUid);
            if ($merIds) $q->whereOr('p.mer_id', 'in', $merIds);
        });
        $promoterRows = $promoterQuery->field('p.uid,p.role,p.level,p.parent_uid,p.mer_id,p.upgraded_distributor_uid,u.nickname,u.phone')
            ->select()->toArray();
        $promoterMap = [];
        foreach ($promoterRows as $promoter) $promoterMap[(int)$promoter['uid']] = $promoter;
        foreach ($promoterUids as $uid) {
            if (!isset($promoterMap[$uid])) {
                $promoterMap[$uid] = ['uid' => $uid, 'role' => 1, 'level' => 0, 'parent_uid' => $partnerUid,
                    'mer_id' => 0, 'upgraded_distributor_uid' => 0, 'nickname' => '', 'phone' => ''];
            }
        }
        $promoters = [];
        foreach ($promoterMap as $promoter) {
            $promoters[] = [
                'uid' => (int)$promoter['uid'],
                'nickname' => (string)($promoter['nickname'] ?? ''),
                'phone' => (string)($promoter['phone'] ?? ''),
                'parent_uid' => (int)$promoter['parent_uid'],
                'mer_id' => (int)$promoter['mer_id'],
                'level' => (int)$promoter['level'],
                'role' => (int)$promoter['role'],
                'upgraded' => (int)$promoter['upgraded_distributor_uid'] > 0,
            ];
        }

        // 分销员：salesman 绑定 + 区域商户的分销绑定
        $dmRows = $merIds ? Db::name('meishida_distributor_merchant')
            ->where('status', 1)->where('is_del', 0)->whereIn('mer_id', $merIds)
            ->field('distributor_uid,mer_id')->select()->toArray() : [];
        $dmMerCount = [];
        $dmUids = [];
        foreach ($dmRows as $dm) {
            $uid = (int)$dm['distributor_uid'];
            if ($uid <= 0) continue;
            $dmUids[] = $uid;
            $dmMerCount[$uid] = ($dmMerCount[$uid] ?? 0) + 1;
        }
        $salesmanUids = array_merge($relationUids['salesman'] ?? [], $relationUids['distributor'] ?? [], $dmUids);
        $distributors = $this->teamUsers($salesmanUids);
        foreach ($distributors as &$item) {
            $item['merchant_count'] = (int)($dmMerCount[(int)$item['uid']] ?? 0);
            $item['upgraded'] = Db::name('meishida_promoter')->where('uid', (int)$item['uid'])
                ->where('upgraded_distributor_uid', '>', 0)->count() > 0;
        }
        unset($item);

        return [
            'partner' => $this->format($row),
            'region' => [
                'cities' => $variants,
                'merchant_count' => count($merIds),
            ],
            'summary' => [
                'service_provider' => count($serviceProviders),
                'leader' => count($leaders),
                'promoter' => count($promoters),
                'distributor' => count($distributors),
            ],
            'service_providers' => $serviceProviders,
            'leaders' => $leaders,
            'promoters' => $promoters,
            'distributors' => $distributors,
        ];
    }

    /** 按 uid 批量取用户信息，保持去重顺序 */
    private function teamUsers(array $uids): array
    {
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
        if (!$uids) return [];
        $rows = Db::name('user')->whereIn('uid', $uids)->field('uid,nickname,phone')->select()->toArray();
        $map = [];
        foreach ($rows as $row) $map[(int)$row['uid']] = $row;
        $list = [];
        foreach ($uids as $uid) {
            $list[] = [
                'uid' => $uid,
                'nickname' => (string)($map[$uid]['nickname'] ?? ''),
                'phone' => (string)($map[$uid]['phone'] ?? ''),
            ];
        }
        return $list;
    }

    /** 合伙人本人：辖区团队（校验归属） */
    public function teamByUid(int $uid, int $partnerId): array
    {
        $row = $this->ownedRow($uid, $partnerId);
        return $this->team((int)$row['partner_id']);
    }

    /** 平台：合伙人列表 */
    public function lst(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));
        $query = Db::name(self::TABLE)->alias('p')->join('user u', 'u.uid = p.uid', 'left')
            ->where('p.is_del', 0);
        if (!empty($params['level'])) $query->where('p.level', (string)$params['level']);
        if (!empty($params['keyword'])) {
            $kw = (string)$params['keyword'];
            $query->where(function ($q) use ($kw) {
                $q->whereLike('p.region_name', '%' . $kw . '%')
                    ->whereOr('u.phone', 'like', '%' . $kw . '%')
                    ->whereOr('u.nickname', 'like', '%' . $kw . '%');
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('p.*,u.nickname,u.phone')->order('p.partner_id desc')
            ->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->format($row);
            $item['nickname'] = (string)($row['nickname'] ?? '');
            $item['phone'] = (string)($row['phone'] ?? '');
            $list[] = $item;
        }
        return ['count' => $count, 'list' => $list];
    }

    /** 平台：指定/更新合伙人（手机号或 uid） */
    public function assign(array $data, int $operatorUid): array
    {
        $uid = (int)($data['uid'] ?? 0);
        $phone = trim((string)($data['phone'] ?? ''));
        if ($uid <= 0 && $phone !== '') {
            $uid = (int)Db::name('user')->where('phone', $phone)->value('uid');
        }
        if ($uid <= 0) throw new ValidateException('未找到该手机号对应的用户，请确认用户已注册');

        $level = trim((string)($data['level'] ?? 'city'));
        if (!isset(self::LEVELS[$level])) throw new ValidateException('合伙人层级无效');
        $region = trim((string)($data['region_name'] ?? ''));
        if ($region === '') throw new ValidateException('请填写区域名称');
        $region = mb_substr($region, 0, 64);

        $ratePct = (float)($data['rate'] ?? 0);
        if ($ratePct < 0 || $ratePct > 30) throw new ValidateException('分成比例须在 0–30% 之间');
        $rate = round($ratePct / 100, 4);

        $cities = trim((string)($data['city_names'] ?? ''));
        if ($level === 'province' && $cities === '') {
            throw new ValidateException('省合伙人请填写下辖城市，逗号分隔');
        }
        if ($level === 'city') $cities = '';
        $cities = mb_substr($cities, 0, 512);

        // 合作期限（D-791）：默认自今日起一年，可自定义
        $now = date('Y-m-d H:i:s');
        $startTime = trim((string)($data['start_time'] ?? ''));
        if ($startTime === '') $startTime = $now;
        $startTs = strtotime($startTime);
        if ($startTs === false) throw new ValidateException('合作开始时间格式不正确');
        $endTime = trim((string)($data['end_time'] ?? ''));
        if ($endTime === '') $endTime = date('Y-m-d H:i:s', strtotime('+1 year', $startTs));
        $endTs = strtotime($endTime);
        if ($endTs === false) throw new ValidateException('合作结束时间格式不正确');
        if ($endTs <= $startTs) throw new ValidateException('合作结束时间须晚于开始时间');

        $exists = Db::name(self::TABLE)->where('level', $level)->where('region_name', $region)
            ->where('is_del', 0)->where('status', 1)->find();
        if ($exists && (int)$exists['uid'] !== $uid) {
            throw new ValidateException('该区域已有生效合伙人，请先停用');
        }

        $row = Db::name(self::TABLE)->where('uid', $uid)->where('level', $level)
            ->where('region_name', $region)->where('is_del', 0)->find();
        if ($row) {
            Db::name(self::TABLE)->where('partner_id', (int)$row['partner_id'])->update([
                'city_names' => $cities,
                'rate' => $rate,
                'start_time' => date('Y-m-d H:i:s', $startTs),
                'end_time' => date('Y-m-d H:i:s', $endTs),
                'status' => 1,
                'update_time' => $now,
            ]);
            $partnerId = (int)$row['partner_id'];
        } else {
            $partnerId = (int)Db::name(self::TABLE)->insertGetId([
                'uid' => $uid,
                'level' => $level,
                'region_name' => $region,
                'city_names' => $cities,
                'rate' => $rate,
                'start_time' => date('Y-m-d H:i:s', $startTs),
                'end_time' => date('Y-m-d H:i:s', $endTs),
                'status' => 1,
                'is_del' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);
        }
        // 07 号模型：区域合伙人必须落 role_binding(role_key=province/city, mer_id=0)，
        // 后台直配与申请审核开通同一条路径，避免只写 region_partner 造成归属双轨。
        app()->make(RoleBindingRepository::class)->save([
            'role_key' => $level,
            'uid' => $uid,
            'mer_id' => 0,
            'name' => $region,
        ]);
        return ['partner_id' => $partnerId, 'uid' => $uid, 'level' => $level, 'region_name' => $region,
            'start_time' => date('Y-m-d H:i:s', $startTs), 'end_time' => date('Y-m-d H:i:s', $endTs)];
    }

    /** 平台：停用合伙人 */
    public function remove(int $partnerId, int $operatorUid): array
    {
        $row = Db::name(self::TABLE)->where('partner_id', $partnerId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('合伙人不存在');
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('partner_id', $partnerId)->update([
            'status' => 0,
            'is_del' => 1,
            'update_time' => $now,
        ]);
        // 停用合伙人时同步停用 role_binding，避免归属双轨（07 号模型）
        Db::name('meishida_role_binding')->where('role_key', (string)$row['level'])
            ->where('uid', (int)$row['uid'])->where('mer_id', 0)
            ->update(['status' => 0, 'update_time' => $now]);
        return ['partner_id' => $partnerId];
    }

    /** 区域商户列表（合伙人工作台） */
    public function merchants(int $uid, int $partnerId, int $page, int $limit): array
    {
        $row = $this->ownedRow($uid, $partnerId);
        $variants = $this->cityVariants($row);
        $query = Db::name('merchant')->where('is_del', 0);
        if ($variants) $query->whereIn('mer_city', $variants);
        $count = (int)(clone $query)->count();
        $rows = $query->field('mer_id,mer_name,mer_city,mer_address,sales,care_count,create_time')
            ->order('mer_id desc')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $rows];
    }

    /** 区域已支付订单（合伙人工作台） */
    public function orders(int $uid, int $partnerId, int $page, int $limit, string $month = ''): array
    {
        $row = $this->ownedRow($uid, $partnerId);
        $variants = $this->cityVariants($row);
        if (!$variants) return ['count' => 0, 'list' => []];

        $merIds = Db::name('merchant')->where('is_del', 0)->whereIn('mer_city', $variants)->column('mer_id');
        if (!count($merIds)) return ['count' => 0, 'list' => []];

        $query = Db::name('store_order')->alias('o')
            ->join('merchant m', 'm.mer_id = o.mer_id', 'left')
            ->where('o.paid', 1)->where('o.is_del', 0)->whereIn('o.mer_id', $merIds);
        if ($month !== '') {
            [$start, $end] = $this->monthRange($month);
            $query->where('o.create_time', '>=', $start)->where('o.create_time', '<=', $end);
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('o.order_id,o.mer_id,o.pay_price,o.create_time,m.mer_name')
            ->order('o.order_id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$item) {
            $item['pay_price'] = round((float)$item['pay_price'], 2);
            $item['create_time'] = (string)$item['create_time'];
        }
        unset($item);
        return ['count' => $count, 'list' => $rows];
    }

    /**
     * 服务费对账单列表（含账单明细）
     * @param bool $withItems true=返回全部逐单明细（后台）；false=只回前 20 条预览（C 端）
     */
    public function bills(int $partnerId, bool $withItems = false): array
    {
        $rows = Db::name('meishida_region_bill')->where('partner_id', $partnerId)
            ->order('month desc,bill_id desc')->limit(24)->select()->toArray();
        foreach ($rows as &$row) {
            $items = [];
            if (!empty($row['detail_json'])) {
                $decoded = json_decode((string)$row['detail_json'], true);
                if (is_array($decoded)) $items = $decoded;
            }
            $row['items'] = $withItems ? $items : array_slice($items, 0, 20);
            $row['items_count'] = count($items);
            $row['items_truncated'] = !$withItems && count($items) > 20;
            unset($row['detail_json']);
            $row['fee_type'] = (string)($row['fee_type'] ?? 'ratio');
            $row['fee_cap'] = round((float)($row['fee_cap'] ?? 0), 2);
            $row['fee_amount_raw'] = round((float)($row['fee_amount_raw'] ?? 0), 2);
            $row['capped_count'] = (int)($row['capped_count'] ?? 0);
            $row['bearer'] = (string)($row['bearer'] ?? 'platform');
            $row['bearer_text'] = $row['bearer'] === 'merchant' ? '商户承担' : '平台承担';
            $row['fee_type_text'] = $row['fee_type'] === 'ratio' ? '按比例' : ($row['fee_type'] === 'fixed_piece' ? '按件固定' : '按单固定');
        }
        unset($row);
        return $rows;
    }

    public function billsByUid(int $uid, int $partnerId): array
    {
        $row = $this->ownedRow($uid, $partnerId);
        return $this->bills((int)$row['partner_id'], false);
    }

    /** 生成/重算月度对账单（平台或合伙人本人） */
    public function generateBill(int $partnerId, string $month, int $uid = 0, bool $admin = false): array
    {
        $row = Db::name(self::TABLE)->where('partner_id', $partnerId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('合伙人不存在');
        if (!$admin && (int)$row['uid'] !== $uid) throw new ValidateException('无权操作该合伙人');
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) throw new ValidateException('月份格式应为 YYYY-MM');

        [$start, $end] = $this->monthRange($month);
        $variants = $this->cityVariants($row);
        $merIds = $variants
            ? Db::name('merchant')->where('is_del', 0)->whereIn('mer_city', $variants)->column('mer_id')
            : [];

        // P1-2：逐单计算区域费（比例×单笔GMV，按单笔封顶截断），并记录承担方；明细入 detail_json
        $orders = [];
        if (count($merIds)) {
            $orders = Db::name('store_order')->where('paid', 1)->where('is_del', 0)
                ->whereIn('mer_id', $merIds)->where('create_time', '>=', $start)->where('create_time', '<=', $end)
                ->field('order_id,mer_id,pay_price,create_time')
                ->order('order_id asc')->limit(20000)->select()->toArray();
        }
        $orderCount = 0;
        $gmv = 0.0;
        $feeAmount = 0.0;
        $feeRawTotal = 0.0;
        $cappedCount = 0;
        $detail = [];
        $ruleCache = [];
        $firstRule = null;
        $bearer = 'platform';
        foreach ($orders as $order) {
            $merId = (int)$order['mer_id'];
            if (!isset($ruleCache[$merId])) {
                $ruleCache[$merId] = $this->resolveFeeRule((string)$row['level'], (string)$row['region_name'], $merId);
                if ($firstRule === null) $firstRule = $ruleCache[$merId];
            }
            $rule = $ruleCache[$merId];
            $payPrice = round((float)$order['pay_price'], 2);
            $item = $this->calcOrderFeeDetail($payPrice, $rule);
            $orderCount++;
            $gmv += $payPrice;
            $feeRawTotal += $item['raw'];
            $feeAmount += $item['fee'];
            if ($item['capped']) $cappedCount++;
            if ((string)$rule['bearer'] === 'merchant') $bearer = 'merchant';
            if (count($detail) < 2000) {
                $detail[] = [
                    'order_id' => (int)$order['order_id'],
                    'mer_id' => $merId,
                    'pay_price' => $payPrice,
                    'fee_type' => (string)$rule['fee_type'],
                    'fee_rate' => (float)$rule['value'],
                    'fee_raw' => $item['raw'],
                    'fee' => $item['fee'],
                    'capped' => $item['capped'],
                    'capped_amount' => round($item['raw'] - $item['fee'], 2),
                    'bearer' => (string)$rule['bearer'],
                ];
            }
        }
        $feeAmount = round($feeAmount, 2);
        $feeRawTotal = round($feeRawTotal, 2);
        $firstRule = $firstRule ?: $this->resolveFeeRule((string)$row['level'], (string)$row['region_name'], 0);
        $feeType = (string)$firstRule['fee_type'];
        $feeRate = $feeType === 'ratio' ? (float)$firstRule['value'] : 0.0;
        $feeCap = (float)$firstRule['max_amount'];
        $partnerRate = (float)$row['rate'];
        $partnerAmount = round($feeAmount * $partnerRate, 2);

        $now = date('Y-m-d H:i:s');
        $exists = Db::name('meishida_region_bill')->where('partner_id', $partnerId)->where('month', $month)->find();
        $data = [
            'uid' => (int)$row['uid'],
            'level' => (string)$row['level'],
            'region_name' => (string)$row['region_name'],
            'order_count' => $orderCount,
            'gmv' => round($gmv, 2),
            'fee_type' => $feeType,
            'fee_rate' => $feeRate,
            'fee_amount' => $feeAmount,
            'fee_amount_raw' => $feeRawTotal,
            'fee_cap' => round($feeCap, 2),
            'capped_count' => $cappedCount,
            'bearer' => $bearer,
            'detail_json' => json_encode($detail, JSON_UNESCAPED_UNICODE),
            'partner_rate' => $partnerRate,
            'partner_amount' => $partnerAmount,
            'update_time' => $now,
        ];
        if ($exists) {
            Db::name('meishida_region_bill')->where('bill_id', (int)$exists['bill_id'])->update($data);
            $billId = (int)$exists['bill_id'];
        } else {
            $billId = (int)Db::name('meishida_region_bill')->insertGetId($data + [
                'partner_id' => $partnerId,
                'month' => $month,
                'status' => 0,
                'create_time' => $now,
            ]);
        }
        return ['bill_id' => $billId, 'month' => $month, 'order_count' => $orderCount,
            'gmv' => round($gmv, 2), 'fee_amount' => $feeAmount, 'fee_amount_raw' => $feeRawTotal,
            'fee_cap' => round($feeCap, 2), 'capped_count' => $cappedCount, 'bearer' => $bearer,
            'partner_amount' => $partnerAmount];
    }

    /**
     * 批量生成某月全部生效合伙人的对账单（角色8 P1-4 收口）
     * 背景：`msd:region-bill` cron 自 2026-12-05 被注释停用，只能后台单条/命令手动生成，易漏月。
     * 口径与命令一致：只为生效合伙人生成；已确认/已打款（status>=1）跳过不覆盖；待确认（status=0）重算。
     * @param string $month YYYY-MM，空=上月
     * @return array{month:string,total:int,generated:int,skipped:int,failed:int,rows:array}
     */
    public function generateBillsForMonth(string $month = ''): array
    {
        if ($month === '') $month = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) throw new ValidateException('月份格式应为 YYYY-MM');
        $partners = Db::name(self::TABLE)->where('is_del', 0)->where('status', 1)
            ->field('partner_id,uid,level,region_name')->order('partner_id asc')->select()->toArray();
        $out = ['month' => $month, 'total' => count($partners),
            'generated' => 0, 'skipped' => 0, 'failed' => 0, 'rows' => []];
        foreach ($partners as $partner) {
            $partnerId = (int)$partner['partner_id'];
            $bill = Db::name('meishida_region_bill')->where('partner_id', $partnerId)
                ->where('month', $month)->field('bill_id,status')->find();
            if ($bill && (int)$bill['status'] >= 1) {
                $out['skipped']++;
                $out['rows'][] = ['partner_id' => $partnerId, 'result' => 'skipped',
                    'reason' => '账单已确认/已打款，不覆盖'];
                continue;
            }
            try {
                $res = $this->generateBill($partnerId, $month, 0, true);
                $out['generated']++;
                $out['rows'][] = ['partner_id' => $partnerId, 'result' => 'generated',
                    'bill_id' => (int)$res['bill_id'], 'fee_amount' => $res['fee_amount'],
                    'partner_amount' => $res['partner_amount']];
            } catch (\Throwable $e) {
                $out['failed']++;
                $out['rows'][] = ['partner_id' => $partnerId, 'result' => 'failed',
                    'reason' => mb_substr($e->getMessage(), 0, 120)];
            }
        }
        return $out;
    }

    /** 合伙人确认对账单 */
    public function confirmBill(int $uid, int $billId): array
    {
        $bill = Db::name('meishida_region_bill')->where('bill_id', $billId)->find();
        if (!$bill) throw new ValidateException('对账单不存在');
        $row = Db::name(self::TABLE)->where('partner_id', (int)$bill['partner_id'])->where('is_del', 0)->find();
        if (!$row || (int)$row['uid'] !== $uid) throw new ValidateException('无权操作该对账单');
        if ((int)$bill['status'] === 1) throw new ValidateException('对账单已确认');
        Db::name('meishida_region_bill')->where('bill_id', $billId)->update([
            'status' => 1,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['bill_id' => $billId];
    }

    /** 结算打款流水 */
    public function payouts(int $partnerId): array
    {
        return Db::name('meishida_region_payout')->where('partner_id', $partnerId)
            ->order('payout_id desc')->limit(50)->select()->toArray();
    }

    public function payoutsByUid(int $uid, int $partnerId): array
    {
        $row = $this->ownedRow($uid, $partnerId);
        return $this->payouts((int)$row['partner_id']);
    }

    /** 平台登记打款：写流水并把账单置为已打款 */
    public function payBill(int $billId, array $data, int $adminId): array
    {
        $bill = Db::name('meishida_region_bill')->where('bill_id', $billId)->find();
        if (!$bill) throw new ValidateException('对账单不存在');
        if ((int)$bill['status'] === 2) throw new ValidateException('该账单已打款');
        $channel = trim((string)($data['channel'] ?? 'manual'));
        if (!in_array($channel, ['wechat', 'bank', 'manual'], true)) throw new ValidateException('打款方式无效');
        $transactionNo = mb_substr(trim((string)($data['transaction_no'] ?? '')), 0, 64);
        if ($channel !== 'manual' && $transactionNo === '') {
            throw new ValidateException('请填写打款流水号');
        }
        $remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 255);
        $amount = (float)$bill['partner_amount'];
        if ($amount <= 0) throw new ValidateException('该账单合伙人分成为 0，无需打款');

        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($bill, $billId, $channel, $transactionNo, $remark, $amount, $adminId, $now) {
            Db::name('meishida_region_payout')->insert([
                'partner_id' => (int)$bill['partner_id'],
                'bill_id' => $billId,
                'uid' => (int)$bill['uid'],
                'amount' => $amount,
                'channel' => $channel,
                'transaction_no' => $transactionNo,
                'remark' => $remark,
                'operator_admin_id' => $adminId,
                'paid_at' => $now,
                'create_time' => $now,
            ]);
            Db::name('meishida_region_bill')->where('bill_id', $billId)->update([
                'status' => 2,
                'update_time' => $now,
            ]);
        });
        return ['bill_id' => $billId, 'amount' => $amount, 'channel' => $channel];
    }

    private function ownedRow(int $uid, int $partnerId): array
    {
        $query = Db::name(self::TABLE)->where('uid', $uid)->where('is_del', 0)->where('status', 1);
        if ($partnerId > 0) $query->where('partner_id', $partnerId);
        $row = $query->order('partner_id desc')->find();
        if (!$row) throw new ValidateException('您还不是区域合伙人');
        $this->assertNotExpired($row);
        return $row;
    }

    private function cityVariants(array $row): array
    {
        $cities = $this->citiesOf($row);
        $variants = [];
        foreach ($cities as $city) {
            $variants[] = $city;
            $variants[] = preg_replace('/市$/u', '', $city);
        }
        return array_values(array_unique(array_filter($variants)));
    }

    private function monthRange(string $month): array
    {
        $start = $month . '-01 00:00:00';
        $end = date('Y-m-t 23:59:59', strtotime($start));
        return [$start, $end];
    }

    private function citiesOf(array $row): array
    {
        if ((string)$row['level'] === 'city') {
            return [(string)$row['region_name']];
        }
        $raw = str_replace(['，', '、', ' '], ',', (string)$row['city_names']);
        return array_values(array_filter(array_unique(array_map('trim', explode(',', $raw)))));
    }

    private function format(array $row): array
    {
        $level = (string)($row['level'] ?? 'city');
        $start = (string)($row['start_time'] ?? '');
        $end   = (string)($row['end_time'] ?? '');
        $endTs = $end !== '' ? strtotime($end) : 0;
        $now   = time();
        $expired  = $endTs > 0 && $endTs < $now;
        $daysLeft = $endTs > 0 ? (int)ceil(($endTs - $now) / 86400) : null;
        return [
            'partner_id' => (int)$row['partner_id'],
            'uid' => (int)$row['uid'],
            'level' => $level,
            'level_text' => self::LEVELS[$level] ?? '合伙人',
            'region_name' => (string)$row['region_name'],
            'city_names' => (string)($row['city_names'] ?? ''),
            'rate_pct' => round((float)$row['rate'] * 100, 2),
            'status' => (int)$row['status'],
            'status_text' => (int)$row['status'] === 1 ? '启用' : '停用',
            'create_time' => (string)($row['create_time'] ?? ''),
            // 合作期限（D-791）
            'start_time' => $start,
            'end_time' => $end,
            'period_text' => ($start !== '' && $end !== '')
                ? (substr($start, 0, 10) . ' 至 ' . substr($end, 0, 10))
                : '长期',
            'days_left' => $daysLeft,
            'expired' => $expired,
            'expiring' => $daysLeft !== null && !$expired && $daysLeft <= 30,
        ];
    }

    /**
     * 合作期限校验：已到期则拒绝访问（D-791）
     * @throws ValidateException
     */
    private function assertNotExpired(array $row): void
    {
        $end = (string)($row['end_time'] ?? '');
        if ($end !== '' && strtotime($end) > 0 && strtotime($end) < time()) {
            throw new ValidateException('合伙人合作期限已到期，请联系平台续签');
        }
    }

    /**
     * 定时任务：把到期且仍启用的合伙人自动停用（D-791）
     * @return array 被停用的 partner_id 列表
     */
    public function expirePartners(int $limit = 200): array
    {
        $now = date('Y-m-d H:i:s');
        $rows = Db::name(self::TABLE)
            ->where('is_del', 0)->where('status', 1)
            ->whereNotNull('end_time')->where('end_time', '<', $now)
            ->limit($limit)->field('partner_id,uid,level,region_name')->select()->toArray();
        $stopped = [];
        foreach ($rows as $r) {
            Db::name(self::TABLE)->where('partner_id', (int)$r['partner_id'])
                ->update(['status' => 0, 'update_time' => $now]);
            // 到期停用同步停用 role_binding（07 号模型双写一致性）
            Db::name('meishida_role_binding')->where('role_key', (string)$r['level'])
                ->where('uid', (int)$r['uid'])->where('mer_id', 0)
                ->update(['status' => 0, 'update_time' => $now]);
            $stopped[] = (int)$r['partner_id'];
        }
        return $stopped;
    }

    // ===== 区域商户拓展：帮录商户 + 初审提交（2026-12-12 角色8 P1-1 补齐）=====

    /** 合伙人帮录商户：校验辖区 → 写初审记录（status=1 待平台审核） */
    public function merchantApplySave(int $uid, int $partnerId, array $data): array
    {
        $row = $this->ownedRow($uid, $partnerId);
        $merName = trim((string)($data['mer_name'] ?? ''));
        if ($merName === '') throw new ValidateException('请填写品牌名称');
        if (mb_strlen($merName) > 64) throw new ValidateException('品牌名称须在 64 字以内');
        $contact = trim((string)($data['contact_name'] ?? ''));
        if ($contact === '') throw new ValidateException('请填写联系人');
        $phone = trim((string)($data['phone'] ?? ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) throw new ValidateException('请输入正确的手机号');
        $city = trim((string)($data['mer_city'] ?? ''));
        $cities = $this->citiesOf($row);
        if ($city === '') $city = (string)($cities[0] ?? '');
        if (!$this->cityInScope($city, $cities)) {
            throw new ValidateException('城市须在辖区范围内（' . implode('、', $cities) . '）');
        }
        $address = mb_substr(trim((string)($data['address'] ?? '')), 0, 255);
        $categoryId = max(0, (int)($data['category_id'] ?? 0));
        $remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 255);

        // 去重：同手机号已有待审/已通过帮录，或已是平台商户，直接拒绝
        $dup = Db::name(self::MERCHANT_APPLY)->where('phone', $phone)->whereIn('status', [1, 2])->find();
        if ($dup) throw new ValidateException('该手机号已有帮录申请，请勿重复提交');
        if (Db::name('merchant')->where('mer_phone', $phone)->where('is_del', 0)->count()) {
            throw new ValidateException('该手机号已是平台品牌');
        }
        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name(self::MERCHANT_APPLY)->insertGetId([
            'partner_id' => (int)$row['partner_id'],
            'partner_uid' => $uid,
            'level' => (string)$row['level'],
            'region_name' => (string)$row['region_name'],
            'mer_name' => mb_substr($merName, 0, 64),
            'contact_name' => mb_substr($contact, 0, 32),
            'phone' => $phone,
            'mer_city' => mb_substr($city, 0, 32),
            'address' => $address,
            'category_id' => $categoryId,
            'remark' => $remark,
            'status' => 1,
            'audit_remark' => '',
            'first_review_uid' => $uid,
            'first_review_time' => $now,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        return ['id' => $id, 'status' => 1, 'status_text' => '初审已提交，待平台审核'];
    }

    /** 合伙人：我帮录的商户（含审核状态） */
    public function merchantApplies(int $uid, int $partnerId, int $page = 1, int $limit = 20): array
    {
        $row = $this->ownedRow($uid, $partnerId);
        $query = Db::name(self::MERCHANT_APPLY)
            ->where('partner_uid', $uid)->where('partner_id', (int)$row['partner_id']);
        $count = (int)(clone $query)->count();
        $rows = $query->order('id desc')->page(max(1, $page), min(100, max(1, $limit)))->select()->toArray();
        return ['count' => $count, 'list' => array_map([$this, 'formatMerchantApply'], $rows)];
    }

    /** 平台：帮录商户列表（区域合伙人初审提交后复核） */
    public function merchantApplyAdminList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::MERCHANT_APPLY)->alias('a')
            ->leftJoin('user u', 'u.uid = a.partner_uid');
        if (isset($where['status']) && $where['status'] !== '') $query->where('a.status', (int)$where['status']);
        if (!empty($where['level'])) $query->where('a.level', (string)$where['level']);
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $query->where(function ($q) use ($kw) {
                $q->whereLike('a.mer_name', $kw)
                    ->whereOr('a.phone', 'like', $kw)
                    ->whereOr('a.contact_name', 'like', $kw)
                    ->whereOr('u.nickname', 'like', $kw);
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('a.*,u.nickname')->order('a.status asc,a.id desc')
            ->page(max(1, $page), min(100, max(1, $limit)))->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->formatMerchantApply($row);
            $item['partner_nickname'] = (string)($row['nickname'] ?? '');
            $list[] = $item;
        }
        return ['count' => $count, 'list' => $list];
    }

    /** 平台：复核帮录商户（status=2 通过 / 3 驳回，驳回原因必填） */
    public function merchantApplyAudit(int $id, int $status, int $adminUid, string $remark = ''): array
    {
        if (!in_array($status, [2, 3], true)) throw new ValidateException('审核状态无效');
        $remark = mb_substr(trim($remark), 0, 255);
        if ($status === 3 && $remark === '') throw new ValidateException('请填写驳回原因');
        $row = Db::name(self::MERCHANT_APPLY)->where('id', $id)->find();
        if (!$row) throw new ValidateException('帮录申请不存在');
        if ((int)$row['status'] !== 1) throw new ValidateException('该帮录申请不在待平台审核状态');
        $now = date('Y-m-d H:i:s');
        $affected = Db::name(self::MERCHANT_APPLY)->where('id', $id)->where('status', 1)->update([
            'status' => $status,
            'audit_remark' => $status === 3 ? $remark : ($remark !== '' ? $remark : '资料齐全，可联系商户完成正式入驻'),
            'audit_uid' => $adminUid,
            'audit_time' => $now,
            'update_time' => $now,
        ]);
        if (!$affected) throw new ValidateException('该帮录申请已被其他管理员处理');
        return ['id' => $id, 'status' => $status];
    }

    private function formatMerchantApply(array $row): array
    {
        $status = (int)($row['status'] ?? 0);
        return [
            'id' => (int)$row['id'],
            'partner_id' => (int)($row['partner_id'] ?? 0),
            'level' => (string)($row['level'] ?? ''),
            'region_name' => (string)($row['region_name'] ?? ''),
            'mer_name' => (string)($row['mer_name'] ?? ''),
            'contact_name' => (string)($row['contact_name'] ?? ''),
            'phone' => (string)($row['phone'] ?? ''),
            'mer_city' => (string)($row['mer_city'] ?? ''),
            'address' => (string)($row['address'] ?? ''),
            'category_id' => (int)($row['category_id'] ?? 0),
            'remark' => (string)($row['remark'] ?? ''),
            'status' => $status,
            'status_text' => [0 => '草稿', 1 => '待平台审核', 2 => '平台已通过', 3 => '已驳回'][$status] ?? '未知',
            'audit_remark' => (string)($row['audit_remark'] ?? ''),
            'create_time' => (string)($row['create_time'] ?? ''),
            'audit_time' => (string)($row['audit_time'] ?? ''),
        ];
    }

    /** 城市是否在辖区（兼容「南宁」「南宁市」两种写法） */
    private function cityInScope(string $city, array $cities): bool
    {
        $city = trim($city);
        if ($city === '') return false;
        $bare = preg_replace('/市$/u', '', $city);
        foreach ($cities as $scope) {
            if ((string)$scope === $city) return true;
            if (preg_replace('/市$/u', '', (string)$scope) === $bare) return true;
        }
        return false;
    }

    // ===== 区域合伙人邀请下级（分销员 / 推广员）=====
    const INVITE = 'meishida_invite_code';
    const PROMOTER = 'meishida_promoter';
    const ROLE_BINDING = 'meishida_role_binding';

    /** 生成区域合伙人专属邀请码 + 小程序码 */
    public function createInvite(int $uid, int $partnerId, string $role): array
    {
        $role = trim($role);
        if (!in_array($role, ['salesman', 'promoter'], true)) {
            throw new ValidateException('只支持邀请分销员或推广员');
        }
        $partner = $this->ownedRow($uid, $partnerId);
        $code = $this->generateInviteCode();
        $now = date('Y-m-d H:i:s');
        Db::name(self::INVITE)->insert([
            'code' => $code,
            'staff_uid' => $uid,
            'mer_id' => 0,
            'max_uses' => 0,
            'used_count' => 0,
            'start_time' => $now,
            'end_time' => null,
            'status' => 1,
            'create_type' => 'region',
            'child_role' => $role,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        $label = $role === 'salesman' ? '分销员' : '推广员';
        $image = '';
        $qrError = '';
        try {
            $image = $this->inviteQr($code);
        } catch (\Throwable $e) {
            // 体验版未设置/未包含落地页时，码图会失败；邀请码仍可复制使用
            $qrError = $e->getMessage();
        }
        return [
            'code' => $code,
            'role' => $role,
            'role_name' => $label,
            'partner_id' => (int)$partner['partner_id'],
            'region_name' => (string)$partner['region_name'],
            'image' => $image,
            'qr_error' => $qrError,
            'tip' => '对方扫码或输入邀请码后即成为你的下级' . $label . '，可在「团队」查看',
        ];
    }

    /** 重新获取已创建邀请码的二维码：启用且未过期才允许下载 */
    public function inviteQrByCode(int $uid, int $partnerId, string $code): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') throw new ValidateException('缺少邀请码');
        $partner = $this->ownedRow($uid, $partnerId);
        $row = Db::name(self::INVITE)->where('code', $code)->where('create_type', 'region')->find();
        if (!$row) throw new ValidateException('邀请码不存在');
        if ((int)$row['staff_uid'] !== $uid) throw new ValidateException('只能下载自己的邀请码');
        if ((int)$row['status'] !== 1) throw new ValidateException('邀请码已停用，启用后可再次下载二维码');
        $now = time();
        if (!empty($row['start_time']) && strtotime((string)$row['start_time']) > $now) {
            throw new ValidateException('邀请码尚未生效');
        }
        if (!empty($row['end_time']) && strtotime((string)$row['end_time']) < $now) {
            throw new ValidateException('邀请码已过期');
        }
        $role = (string)($row['child_role'] ?? 'promoter');
        $label = $role === 'salesman' ? '分销员' : '推广员';
        return [
            'code' => $code,
            'role' => $role,
            'role_name' => $label,
            'region_name' => (string)$partner['region_name'],
            'image' => $this->inviteQr($code),
            'tip' => '让对方用微信扫一扫二维码；或复制邀请码，让对方在「我的 → 推广中心 → 邀请有礼」页面输入即可绑定。',
        ];
    }

    /** 扫码绑定：把当前用户挂到合伙人的下级关系 */
    public function bindInvite(int $uid, string $code): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') throw new ValidateException('邀请码不能为空');
        $row = Db::name(self::INVITE)->where('code', $code)->lock(true)->find();
        if (!$row || (string)($row['create_type'] ?? '') !== 'region') {
            throw new ValidateException('邀请码不存在或类型不正确');
        }
        $now = time();
        if ((int)$row['status'] !== 1) throw new ValidateException('邀请码已停用');
        if (!empty($row['start_time']) && strtotime((string)$row['start_time']) > $now) throw new ValidateException('邀请码尚未生效');
        if (!empty($row['end_time']) && strtotime((string)$row['end_time']) < $now) throw new ValidateException('邀请码已过期');
        if ((int)$row['max_uses'] > 0 && (int)$row['used_count'] >= (int)$row['max_uses']) {
            throw new ValidateException('邀请码使用次数已用完');
        }
        $partnerUid = (int)$row['staff_uid'];
        if ($partnerUid === $uid) throw new ValidateException('不能绑定自己的邀请码');
        $childRole = (string)($row['child_role'] ?? '');
        if (!in_array($childRole, ['salesman', 'promoter'], true)) throw new ValidateException('邀请角色不合法');
        $user = Db::name('user')->where('uid', $uid)->field('uid,nickname')->find();
        if (!$user) throw new ValidateException('用户不存在');
        $partner = Db::name(self::TABLE)->where('uid', $partnerUid)->where('is_del', 0)
            ->where('status', 1)->order('partner_id desc')->find();
        if (!$partner) throw new ValidateException('邀请人已失效');
        $this->assertNotExpired($partner);

        Db::transaction(function () use ($uid, $partnerUid, $childRole, $partner, $row, $code, $user) {
            $nowStr = date('Y-m-d H:i:s');
            if ($childRole === 'promoter') {
                $exists = Db::name(self::PROMOTER)->where('uid', $uid)->find();
                if ($exists) {
                    // A3 修复(P0)：已停用/被拉黑的推广员，不得被邀请绑定流程自动复活（只能后台人工启用）
                    if ((int)$exists['status'] !== 1) {
                        throw new ValidateException('推广资格已暂停，请联系平台客服');
                    }
                    Db::name(self::PROMOTER)->where('uid', $uid)->update([
                        'parent_uid' => $partnerUid, 'update_time' => $nowStr,
                    ]);
                } else {
                    Db::name(self::PROMOTER)->insert([
                        'uid' => $uid, 'role' => 1, 'level' => 0, 'parent_uid' => $partnerUid,
                        'upgraded_distributor_uid' => 0, 'mer_id' => 0, 'status' => 1,
                        'open_time' => $nowStr, 'create_time' => $nowStr, 'update_time' => $nowStr,
                    ]);
                }
            } else {
                $binding = Db::name(self::ROLE_BINDING)->where('uid', $uid)
                    ->where('role_key', 'salesman')->where('is_del', 0)->find();
                $name = trim((string)($user['nickname'] ?? '')) ?: ('分销员' . $uid);
                if ($binding) {
                    Db::name(self::ROLE_BINDING)->where('id', (int)$binding['id'])->update([
                        'status' => 1, 'update_time' => $nowStr,
                    ]);
                } else {
                    Db::name(self::ROLE_BINDING)->insert([
                        'role_key' => 'salesman', 'uid' => $uid, 'mer_id' => 0,
                        'name' => mb_substr($name, 0, 64), 'status' => 1, 'is_del' => 0,
                        'create_time' => $nowStr, 'update_time' => $nowStr,
                    ]);
                }
            }
            app()->make(RoleRelationRepository::class)->save([
                'parent_uid' => $partnerUid,
                'parent_role' => (string)$partner['level'],
                'child_uid' => $uid,
                'child_role' => $childRole,
                'relation_type' => 'manual',
                'source' => 'region_invite',
                'remark' => mb_substr('区域邀请码 ' . $code, 0, 255),
            ]);
            Db::name(self::INVITE)->where('code_id', (int)$row['code_id'])
                ->inc('used_count', 1)->update(['update_time' => $nowStr]);
        });

        return [
            'uid' => $uid,
            'role' => $childRole,
            'role_name' => $childRole === 'salesman' ? '分销员' : '推广员',
            'partner_uid' => $partnerUid,
            'partner_level' => (string)$partner['level'],
            'region_name' => (string)$partner['region_name'],
        ];
    }

    /** 合伙人：我创建的邀请码列表 */
    public function invites(int $uid, int $partnerId): array
    {
        $this->ownedRow($uid, $partnerId);
        $rows = Db::name(self::INVITE)->where('staff_uid', $uid)->where('create_type', 'region')
            ->order('code_id desc')->limit(50)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'code' => (string)$row['code'],
                'role' => (string)($row['child_role'] ?? ''),
                'role_name' => (string)($row['child_role'] ?? '') === 'promoter' ? '推广员' : '分销员',
                'used_count' => (int)$row['used_count'],
                'status' => (int)$row['status'],
                'create_time' => (string)($row['create_time'] ?? ''),
            ];
        }
        return ['list' => $list];
    }

    /** 合伙人：停用/启用邀请码 */
    public function toggleInvite(int $uid, int $partnerId, string $code, int $status): array
    {
        $this->ownedRow($uid, $partnerId);
        $code = strtoupper(trim($code));
        $row = Db::name(self::INVITE)->where('code', $code)->where('staff_uid', $uid)
            ->where('create_type', 'region')->find();
        if (!$row) throw new ValidateException('邀请码不存在');
        Db::name(self::INVITE)->where('code_id', (int)$row['code_id'])->update([
            'status' => $status ? 1 : 0,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['code' => $code, 'status' => $status ? 1 : 0];
    }

    private function generateInviteCode(): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        for ($i = 0; $i < 20; $i++) {
            $code = '';
            for ($j = 0; $j < 8; $j++) $code .= $chars[random_int(0, strlen($chars) - 1)];
            if (!Db::name(self::INVITE)->where('code', $code)->find()) return $code;
        }
        throw new ValidateException('邀请码生成失败，请重试');
    }

    /** 生成扫码落地小程序码 */
    private function inviteQr(string $code): string
    {
        $page = 'pages/meishida-distribution/invite';
        $dir = app()->getRootPath() . 'public/uploads/meishida/qrcode';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ValidateException('码图目录不可写');
        }
        // 已生成过的码直接复用文件，重新下载不再消耗微信接口额度
        $base = rtrim((string)request()->domain(), '/') . '/uploads/meishida/qrcode/';
        if (is_file($dir . '/region_' . $code . '.png') && filesize($dir . '/region_' . $code . '.png') > 0) {
            return $base . 'region_' . $code . '.png';
        }
        if (is_file($dir . '/region_' . $code . '.jpg') && filesize($dir . '/region_' . $code . '.jpg') > 0) {
            return $base . 'region_' . $code . '.jpg';
        }
        $envVersion = 'trial';
        try {
            $cfg = Db::name('system_config_value')->where('mer_id', 0)
                ->where('config_key', 'routine_qrcode_env_version')->value('value');
            if (is_string($cfg) && in_array($cfg, ['release', 'trial', 'develop'], true)) $envVersion = $cfg;
        } catch (\Throwable $e) {
        }
        // 直连微信接口（SDK 在部分环境下取图失败，店铺码已验证直连可用）
        $content = $this->appCodeUnlimitDirect($code, $page, 430, $envVersion);
        $isPng = is_string($content) && strpos($content, "\x89PNG") === 0;
        $isJpg = is_string($content) && strpos($content, "\xFF\xD8\xFF") === 0;
        if (!$isPng && !$isJpg) {
            $err = '';
            $errcode = 0;
            if (is_string($content)) {
                $json = json_decode($content, true);
                if (is_array($json)) {
                    $err = (string)($json['errmsg'] ?? '');
                    $errcode = (int)($json['errcode'] ?? 0);
                }
            }
            if ($errcode === 41030) {
                throw new ValidateException('小程序发布版本未包含邀请页，请先发布含本页面的版本');
            }
            throw new ValidateException('码图生成失败' . ($err !== '' ? '：' . $err . '（' . $errcode . '）' : '，请稍后重试'));
        }
        $file = 'region_' . $code . ($isJpg ? '.jpg' : '.png');
        if (@file_put_contents($dir . '/' . $file, $content) === false) {
            throw new ValidateException('码图保存失败');
        }
        return rtrim((string)request()->domain(), '/') . '/uploads/meishida/qrcode/' . $file;
    }

    /** 直连微信接口生成不限量小程序码（绕开 SDK 兼容问题） */
    private function appCodeUnlimitDirect(string $scene, string $page, int $width, string $envVersion): string
    {
        $token = $this->routineAccessToken();
        $url = 'https://api.weixin.qq.com/wxa/getwxacodeunlimit?access_token=' . urlencode($token);
        $payload = json_encode([
            'scene' => $scene,
            'page' => $page,
            'width' => $width,
            'check_path' => false,
            'env_version' => $envVersion,
        ], JSON_UNESCAPED_UNICODE);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 30,
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new ValidateException('邀请码图请求失败：' . $err);
        if (is_string($res) && (strpos($res, "\x89PNG") === 0 || strpos($res, "\xFF\xD8\xFF") === 0)) return $res;
        $json = json_decode((string)$res, true);
        $raw = is_string($res) ? substr(preg_replace('/\s+/', ' ', $res), 0, 160) : '';
        throw new ValidateException(
            '邀请码图生成失败：' . (is_array($json)
                ? (string)($json['errmsg'] ?? '未知错误') . '（' . (int)($json['errcode'] ?? 0) . '）'
                : '返回非图片[' . $raw . ']')
        );
    }

    private function routineAccessToken(): string
    {
        $cacheKey = 'msd_routine_access_token';
        $token = \think\facade\Cache::get($cacheKey);
        if (is_string($token) && $token !== '') return $token;
        $cfg = systemConfig(['routine_appId', 'routine_appsecret']);
        $appid = (string)($cfg['routine_appId'] ?? '');
        $secret = (string)($cfg['routine_appsecret'] ?? '');
        if ($appid === '' || $secret === '') throw new ValidateException('小程序 AppID/Secret 未配置');
        $url = 'https://api.weixin.qq.com/cgi-bin/token?grant_type=client_credential&appid=' . urlencode($appid) . '&secret=' . urlencode($secret);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new ValidateException('获取微信 token 失败：' . $err);
        $json = json_decode((string)$res, true);
        if (empty($json['access_token'])) {
            throw new ValidateException('获取微信 token 失败：' . (string)($json['errmsg'] ?? '未知错误') . '（' . (int)($json['errcode'] ?? 0) . '）');
        }
        \think\facade\Cache::set($cacheKey, $json['access_token'], 7000);
        return (string)$json['access_token'];
    }
}
