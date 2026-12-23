<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「商户」BFF（C 域 w2-be-cert）
// |   GET /v6/api/merchant/list    商户列表（在营/停业/待开通 + 搜索 + 分页）
// |   GET /v6/api/merchant/detail  商户详情（基础资料/认证/店铺配置/员工/商品统计）
// +----------------------------------------------------------------------
// | 真源（只读，不改老链路）：
// |   eb_merchant            商户主表（mer_name/real_name/mer_phone/mer_phone_tail/
// |                          status=营业开关 / mer_state=是否开启 / is_del / create_time）
// |   eb_merchant_admin      商户后台账号（员工数口径之一）
// |   eb_meishida_merchant_staff 商户员工/权限行（员工数口径，is_del=0）
// |   eb_meishida_merchant_cert  认证审核（status 0待审/1通过/2驳回）
// |   eb_meishida_merchant_ext   认证等级/押金/场地核验等扩展
// |   eb_merchant_category / eb_merchant_type / eb_merchant_region  名称字典
// |   eb_store_product       商品（is_del=0 / status / is_show）
// | 纪律：
// |   1) 缺数据 null + degraded[]，禁止 0 兜底（0 只能是真实统计值）
// |   2) 手机号/联系人一律脱敏（日志与响应都不出现完整号）；列表只给尾号
// |   3) 统计口径写在 caliber()，返回体带 caliber 供前端与老板对口径
// |   4) 只读：本服务不写任何表
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\TestDataIsolationService;
use think\facade\Db;

class V6MerchantService
{
    /** 列表 tab：在营 / 停业 / 待开通 / 全部（口径见 caliber()，需老板最终确认） */
    public const TAB_OPEN = 'open';       // 在营：status=1 且 mer_state=1
    public const TAB_CLOSED = 'closed';   // 停业：status=0（营业开关关）
    public const TAB_PENDING = 'pending'; // 待开通：mer_state=0（店铺未开启）
    public const TAB_ALL = 'all';

    public const TABS = [self::TAB_OPEN, self::TAB_CLOSED, self::TAB_PENDING, self::TAB_ALL];

    /** 排序白名单 */
    private const SORT_WHITELIST = ['mer_id', 'create_time', 'mer_name', 'sort', 'status'];

    /** 认证状态文案（eb_meishida_merchant_cert.status） */
    public const CERT_STATUS_TEXT = [0 => '待审核', 1 => '已通过', 2 => '已驳回'];

    /** 商户状态文案 */
    public const STATE_TEXT = [
        self::TAB_OPEN => '在营',
        self::TAB_CLOSED => '停业',
        self::TAB_PENDING => '待开通',
    ];

    /** 口径声明（进响应体，前端原样展示；也是 05-风险与口径 的代码侧落地） */
    public function caliber(): array
    {
        return [
            'open' => '在营 = is_del=0 且 status=1（营业开启）且 mer_state=1（店铺开启）',
            'closed' => '停业 = is_del=0 且 status=0（营业开关关闭）',
            'pending' => '待开通 = is_del=0 且 mer_state=0（店铺未开启；含刚开通未配置）',
            'staff_count' => '员工数 = eb_meishida_merchant_staff 中 is_del=0 的行数；admin_count = eb_merchant_admin 中 is_del=0 的账号数',
            'product_count' => '商品数 = eb_store_product 中 is_del=0 的行数；on_shelf_count = 在售（2026-12-21 统一口径：审核通过 audit_status=3 + 已上架 is_show=1 + 上架状态 status=1 + 有库存 stock>0，见 V6ProductCaliber）',
            'register_time' => '注册时间 = eb_merchant.create_time',
            'phone' => '手机号仅返回脱敏串与后 4 位（mer_phone_tail 为空时取 mer_phone 后 4 位）；不返回完整号码',
            'test_data' => '默认排除 eb_merchant 测试商户（13/46）与 is_del=1 行',
            'platform_disabled' => '平台停用中 = 该商户最近一条启停审计是 merchant.disable（页面显示「已停用」并可「启用」）；读不到审计时为 null（显示「—」）',
        ];
    }

    // ==================================================================
    // 列表
    // ==================================================================

    /**
     * @param array $params page/pageSize/keyword/tab/category_id/region_id/sort
     *   + 2026-12-23 B1：name_like(→keyword)、status_list[]、state_list[]、
     *     type_id/cate_ids[]、commission_rate_min|_max、register_from|_to、with_sum
     * @return array{data:array,degraded:array}
     */
    public function platformList(array $params): array
    {
        [$page, $pageSize] = $params['page'];
        $degraded = [];

        $q = Db::name('merchant')->where('is_del', 0);
        try {
            TestDataIsolationService::excludeTestMerchants($q, 'mer_id');
        } catch (\Throwable $e) {
            // 隔离服务不可用不阻断列表；口径已在 caliber 注明
        }

        $this->applyTab($q, (string)($params['tab'] ?? self::TAB_ALL));
        // 2026-12-23 B1：状态多选（派生态）。与 tab 并存时取交集（tab 单选已够用，多选才走这里）
        $this->applyStates($q, (array)($params['state_list'] ?? []));

        $keyword = trim((string)($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], $keyword) . '%';
            $q->where(function ($sub) use ($kw, $keyword) {
                $sub->whereLike('mer_name', $kw)
                    ->whereOr('real_name', 'like', $kw)
                    ->whereOr('mer_phone', 'like', $kw);
                if (ctype_digit($keyword)) {
                    $sub->whereOr('mer_id', (int)$keyword);
                }
            });
        }
        if (!empty($params['category_id'])) {
            $q->where('category_id', (int)$params['category_id']);
        }
        // 2026-12-23 B1：分类多选（商户所属分类是单列，用 IN 即可，不涉及父子树）
        $cateIds = array_values(array_filter(array_map('intval', (array)($params['cate_ids'] ?? []))));
        if ($cateIds) {
            $q->whereIn('category_id', $cateIds);
        }
        if (!empty($params['type_id'])) {
            $q->where('type_id', (int)$params['type_id']);
        }
        if (!empty($params['region_id'])) {
            $q->where('region_id', (int)$params['region_id']);
        }
        // 2026-12-23 B1：原始营业开关 status[]（0 关 / 1 开）——与派生态 state[] 是两条不同的轴
        $statusList = array_values(array_filter(array_map('intval', (array)($params['status_list'] ?? [])), static function ($v) {
            return $v === 0 || $v === 1;
        }));
        if ($statusList) {
            $q->whereIn('status', $statusList);
        }
        // 2026-12-23 B1：佣金率区间（eb_merchant.commission_rate，单位 %）
        if (isset($params['commission_rate_min']) && $params['commission_rate_min'] !== null) {
            $q->where('commission_rate', '>=', (float)$params['commission_rate_min']);
        }
        if (isset($params['commission_rate_max']) && $params['commission_rate_max'] !== null) {
            $q->where('commission_rate', '<=', (float)$params['commission_rate_max']);
        }
        // 2026-12-23 B1：注册时间区间（eb_merchant.create_time）
        if (!empty($params['register_from'])) {
            $q->where('create_time', '>=', (string)$params['register_from']);
        }
        if (!empty($params['register_to'])) {
            $q->where('create_time', '<=', (string)$params['register_to']);
        }

        $total = (int)(clone $q)->count();

        // 2026-12-23 B1：全量 summary（与列表同一组 where，不带 limit）
        $summary = null;
        if ((int)($params['with_sum'] ?? 1) !== 0) {
            try {
                $summary = $this->stateSummary($q, $total);
            } catch (\Throwable $e) {
                $summary = null;
                $degraded[] = 'merchant.summary';
            }
        }

        [$sort, $dir] = $params['sort'];
        $rows = $q->field('mer_id,mer_name,real_name,mer_phone,mer_phone_tail,mer_address,mer_city,'
                . 'status,mer_state,mer_start,is_audit,category_id,type_id,region_id,commission_rate,sort,create_time')
            ->order($sort, $dir)
            ->page(max(1, $page), max(1, $pageSize))
            ->select()->toArray();

        $merIds = array_map(static function ($r) {
            return (int)$r['mer_id'];
        }, $rows);

        $cats = $this->categoryNames(array_values(array_unique(array_map(static function ($r) {
            return (int)$r['category_id'];
        }, $rows))));
        $types = $this->typeNames(array_values(array_unique(array_map(static function ($r) {
            return (int)$r['type_id'];
        }, $rows))));
        $regions = $this->regionNames(array_values(array_unique(array_map(static function ($r) {
            return (int)$r['region_id'];
        }, $rows))));
        $staff = $this->staffCounts($merIds);
        $admins = $this->adminCounts($merIds);
        $products = $this->productCounts($merIds);
        /* 2026-12-21（B1）：平台停用中判定（最近一条 disable/enable 审计）——一页一次查询，不 N+1。
           读不到返回 null → 页面显示「—」+ degraded，不冒充「正常」。 */
        $platformDisabled = $this->platformDisabledMap($merIds);

        foreach (['merchant.category' => $cats, 'merchant.type' => $types, 'merchant.region' => $regions,
                     'merchant.staff_count' => $staff, 'merchant.admin_count' => $admins,
                     'merchant.product_count' => $products, 'merchant.platform_disabled' => $platformDisabled] as $code => $map) {
            if ($map === null) {
                $degraded[] = $code;
            }
        }

        $list = [];
        foreach ($rows as $r) {
            $mid = (int)$r['mer_id'];
            $state = $this->stateOf($r);
            $pd = $platformDisabled[$mid] ?? null;
            $list[] = [
                'mer_id' => $mid,
                'mer_name' => (string)($r['mer_name'] ?? ''),
                'contact_name' => (string)($r['real_name'] ?? ''),
                'phone_masked' => V6Support::maskPhone((string)($r['mer_phone'] ?? '')),
                'phone_tail' => $this->phoneTail($r),
                'phone_full_returned' => false,
                'state' => $state,
                /* 平台停用优先于「停业」：同样的 status=0，平台停用要能一眼看出来 */
                'state_text' => $pd === true ? '已停用' : (self::STATE_TEXT[$state] ?? ''),
                'platform_disabled' => $pd,
                'status' => (int)($r['status'] ?? 0),
                'mer_state' => (int)($r['mer_state'] ?? 0),
                'mer_start' => (int)($r['mer_start'] ?? 0),
                'is_audit' => (int)($r['is_audit'] ?? 0),
                'category_id' => (int)$r['category_id'],
                'category_name' => $cats[$mid] ?? null,
                'type_id' => (int)$r['type_id'],
                'type_name' => $types[$mid] ?? null,
                'region_id' => (int)$r['region_id'],
                'region_name' => $regions[$mid] ?? null,
                'staff_count' => isset($staff[$mid]) ? (int)$staff[$mid] : null,
                'admin_count' => isset($admins[$mid]) ? (int)$admins[$mid] : null,
                'product_count' => isset($products[$mid]['total']) ? (int)$products[$mid]['total'] : null,
                'on_shelf_count' => isset($products[$mid]['on_shelf']) ? (int)$products[$mid]['on_shelf'] : null,
                'commission_rate' => V6Support::floatOrNull($r['commission_rate'] ?? null),
                'register_time' => (string)($r['create_time'] ?? ''),
            ];
        }

        // tab 计数（前端 Tab 徽标；失败置 null + degraded，不做 0 兜底）
        $tabCounts = $this->tabCounts();
        if ($tabCounts === null) {
            $degraded[] = 'merchant.tab_counts';
        }

        $extra = [
            'tab' => (string)($params['tab'] ?? self::TAB_ALL),
            'tab_counts' => $tabCounts,
            'sort' => ['field' => $sort, 'order' => $dir],
            'caliber' => $this->caliber(),
        ];
        if ($summary !== null) {
            $extra['summary'] = $summary;
        }

        return [
            'data' => V6Support::pageEnvelope($list, $total, $page, $pageSize, $extra),
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    /**
     * 派生态多选（state[]=open,closed,pending → 与 caliber() 同一口径的 OR 组）。
     * 不认识的态由控制器挡在 400，这里只处理已知值。
     */
    private function applyStates($q, array $states): void
    {
        $states = array_values(array_intersect(array_map('strval', $states), self::TABS));
        $states = array_values(array_filter($states, static function ($s) {
            return $s !== self::TAB_ALL;
        }));
        if (!$states) {
            return;
        }
        $q->where(function ($sub) use ($states) {
            foreach ($states as $i => $s) {
                $fn = static function ($x) use ($s) {
                    if ($s === self::TAB_OPEN) {
                        $x->where('status', 1)->where('mer_state', 1);
                    } elseif ($s === self::TAB_CLOSED) {
                        $x->where('status', 0);
                    } else { // pending
                        $x->where('mer_state', 0);
                    }
                };
                if ($i === 0) {
                    $sub->where($fn);
                } else {
                    $sub->whereOr($fn);
                }
            }
        });
    }

    /**
     * 全量合计（同一组 where、不带 limit）：件数按派生态拆开，另给佣金率均值。
     * 取不到时抛异常由调用方置 degraded，不拿 0 冒充。
     */
    private function stateSummary($q, int $total): array
    {
        $avg = null;
        try {
            $v = (clone $q)->avg('commission_rate');
            $avg = $v === null ? null : round((float)$v, 2);
        } catch (\Throwable $e) {
            $avg = null;
        }
        return [
            'merchant_count' => $total,
            'open_count' => (int)(clone $q)->where('status', 1)->where('mer_state', 1)->count(),
            'closed_count' => (int)(clone $q)->where('status', 0)->count(),
            'pending_count' => (int)(clone $q)->where('mer_state', 0)->count(),
            'avg_commission_rate' => $avg,
            'scope' => 'full',
            'note' => '筛选后全量合计（不受分页影响）',
        ];
    }

    // ==================================================================
    // 详情
    // ==================================================================

    /**
     * @return array{not_found?:bool,data?:array,degraded:array}
     */
    public function detail(int $merId, bool $isSuper = false): array
    {
        $degraded = [];
        $row = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$row) {
            return ['not_found' => true, 'degraded' => []];
        }

        $state = $this->stateOf($row);
        /* 2026-12-21（B1）：平台停用状态（含停用时间/原因/操作人，来自最近一条启停审计） */
        $pdState = ['disabled' => null, 'time' => '', 'reason' => '', 'operator' => ''];
        try {
            $pdState = app()->make(V6MerchantDisableService::class)->platformStateOf($merId);
        } catch (\Throwable $e) {
            $degraded[] = 'merchant.platform_disabled';
        }
        $pd = array_key_exists('disabled', $pdState) ? (bool)$pdState['disabled'] : null;
        $data = [
            'basic' => [
                'mer_id' => (int)$row['mer_id'],
                'mer_name' => (string)($row['mer_name'] ?? ''),
                'real_name' => (string)($row['real_name'] ?? ''),
                'phone_masked' => V6Support::maskPhone((string)($row['mer_phone'] ?? '')),
                'phone_tail' => $this->phoneTail($row),
                'service_phone_masked' => V6Support::maskPhone((string)($row['service_phone'] ?? '')),
                'mer_address' => (string)($row['mer_address'] ?? ''),
                'mer_city' => (string)($row['mer_city'] ?? ''),
                'mer_keyword' => (string)($row['mer_keyword'] ?? ''),
                'mer_info' => (string)($row['mer_info'] ?? ''),
                'mer_avatar' => (string)($row['mer_avatar'] ?? '') ?: null,
                'status' => (int)$row['status'],
                'mer_state' => (int)$row['mer_state'],
                'mer_start' => (int)$row['mer_start'],
                'is_audit' => (int)$row['is_audit'],
                'state' => $state,
                'state_text' => $pd === true ? '已停用' : (self::STATE_TEXT[$state] ?? ''),
                'platform_disabled' => $pd,
                'platform_disabled_at' => (string)($pdState['time'] ?? ''),
                'platform_disabled_reason' => (string)($pdState['reason'] ?? ''),
                'platform_disabled_by' => (string)($pdState['operator'] ?? ''),
                'register_time' => (string)($row['create_time'] ?? ''),
                'update_time' => (string)($row['update_time'] ?? ''),
                'reg_admin_id' => (int)($row['reg_admin_id'] ?? 0),
                'category_id' => (int)$row['category_id'],
                'category_name' => null,
                'type_id' => (int)$row['type_id'],
                'type_name' => null,
                'region_id' => (int)$row['region_id'],
                'region_name' => null,
            ],
            'cert' => null,
            'shop_config' => [
                'commission_rate' => V6Support::floatOrNull($row['commission_rate'] ?? null),
                'commission_switch' => isset($row['commission_switch']) ? (int)$row['commission_switch'] : null,
                'delivery_way' => (string)($row['delivery_way'] ?? '') ?: null,
                'margin' => V6Support::moneyOrNull($row['margin'] ?? null),
                'ot_margin' => V6Support::moneyOrNull($row['ot_margin'] ?? null),
                'is_margin' => isset($row['is_margin']) ? (int)$row['is_margin'] : null,
                'offline_switch' => isset($row['offline_switch']) ? (int)$row['offline_switch'] : null,
                'platform_category' => V6Support::toArray($row['platform_category'] ?? ''),
                'mer_product_type' => (string)($row['mer_product_type'] ?? '') ?: null,
                'financial_type' => isset($row['financial_type']) ? (int)$row['financial_type'] : null,
            ],
            'staff' => null,
            'accounts' => null,
            'product_stats' => null,
            'caliber' => $this->caliber(),
        ];

        // 名称字典
        $cat = $this->categoryName((int)$row['category_id']);
        if ($cat === null) $degraded[] = 'merchant.category'; else $data['basic']['category_name'] = $cat;
        $type = $this->typeName((int)$row['type_id']);
        if ($type === null) $degraded[] = 'merchant.type'; else $data['basic']['type_name'] = $type;
        $region = $this->regionName((int)$row['region_id']);
        if ($region === null) $degraded[] = 'merchant.region'; else $data['basic']['region_name'] = $region;

        // 认证状态（最新一条 + 扩展等级）
        try {
            $cert = Db::name('meishida_merchant_cert')->where('mer_id', $merId)->order('cert_id desc')->find();
            $ext = Db::name('meishida_merchant_ext')->where('mer_id', $merId)->find();
            $data['cert'] = [
                'certified' => (bool)($cert && (int)$cert['status'] === 1),
                'status' => $cert ? (int)$cert['status'] : null,
                'status_text' => $cert ? (self::CERT_STATUS_TEXT[(int)$cert['status']] ?? '未知') : null,
                'apply_level' => $cert ? (int)$cert['apply_level'] : null,
                'subject_type' => $cert ? (int)$cert['subject_type'] : null,
                'fail_msg' => $cert ? (string)($cert['fail_msg'] ?? '') : null,
                'auditor' => $cert ? (string)($cert['auditor'] ?? '') : null,
                'audit_time' => $cert ? (string)($cert['audit_time'] ?? '') : null,
                'cert_level' => $ext ? (int)$ext['cert_level'] : null,
                'vip_flag' => $ext ? (int)$ext['vip_flag'] : null,
                'deposit_status' => $ext ? (int)$ext['deposit_status'] : null,
                'site_verified' => $ext ? (int)$ext['site_verified'] : null,
                'cold_storage_capacity' => $ext ? (string)($ext['cold_storage_capacity'] ?? '') : null,
                'cold_truck_num' => $ext ? (int)$ext['cold_truck_num'] : null,
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'merchant.cert';
        }

        // 员工（权限行 + 账号行）
        try {
            $staffRows = Db::name('meishida_merchant_staff')->alias('s')
                ->leftJoin('user u', 'u.uid = s.uid')
                ->where('s.mer_id', $merId)->where('s.is_del', 0)
                ->field('s.id,s.uid,s.role,s.role_key,s.is_owner,s.perm_version,s.perm_update_time,u.nickname,u.phone')
                ->order('s.is_owner desc,s.id asc')
                ->select()->toArray();
            $staffList = [];
            foreach ($staffRows as $s) {
                $staffList[] = [
                    'id' => (int)$s['id'],
                    'uid' => (int)$s['uid'],
                    'nickname' => (string)($s['nickname'] ?? ''),
                    'phone_masked' => V6Support::maskPhone((string)($s['phone'] ?? '')),
                    'role' => (int)$s['role'],
                    'role_text' => (int)$s['role'] === 1 ? '店主' : '员工',
                    'role_key' => (string)($s['role_key'] ?? ''),
                    'is_owner' => (int)$s['is_owner'] === 1,
                    'perm_version' => (int)($s['perm_version'] ?? 0),
                    'perm_update_time' => (string)($s['perm_update_time'] ?? ''),
                ];
            }
            $data['staff'] = ['count' => count($staffList), 'list' => $staffList];
        } catch (\Throwable $e) {
            $degraded[] = 'merchant.staff';
        }

        try {
            if ($isSuper) {
                $accRows = Db::name('merchant_admin')->where('mer_id', $merId)->where('is_del', 0)
                    ->field('merchant_admin_id,uid,account,real_name,phone,status,level,roles,last_time,login_count,create_time')
                    ->order('merchant_admin_id asc')->select()->toArray();
                $accList = [];
                foreach ($accRows as $a) {
                    $accList[] = [
                        'merchant_admin_id' => (int)$a['merchant_admin_id'],
                        'uid' => (int)($a['uid'] ?? 0),
                        'account' => (string)($a['account'] ?? ''),
                        'real_name' => (string)($a['real_name'] ?? ''),
                        'phone_masked' => V6Support::maskPhone((string)($a['phone'] ?? '')),
                        'status' => (int)($a['status'] ?? 0),
                        'level' => (int)($a['level'] ?? 0),
                        'last_time' => (string)($a['last_time'] ?? ''),
                        'login_count' => (int)($a['login_count'] ?? 0),
                        'create_time' => (string)($a['create_time'] ?? ''),
                    ];
                }
                $data['accounts'] = ['count' => count($accList), 'list' => $accList];
            } else {
                // 非超管：账号明细不下发（账号名+登录次数属敏感运营数据），只给数量
                $data['accounts'] = [
                    'count' => (int)Db::name('merchant_admin')->where('mer_id', $merId)->where('is_del', 0)->count(),
                    'list' => null,
                    'masked' => true,
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'merchant.accounts';
        }

        // 商品统计
        try {
            // 2026-12-21 口径统一：on_shelf（在售）走 V6ProductCaliber，不再是「is_show=1 且 status=1」半口径；
            //   ext 一律 LEFT JOIN（1:1 不放大行数），否则算不出 audit_status。
            $base = Db::name('store_product')->alias('p')
                ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
                ->where('p.mer_id', $merId)->where('p.is_del', 0);
            $total = (int)(clone $base)->count();
            $onShelfQ = clone $base;
            V6ProductCaliber::applyOnSale($onShelfQ);
            $onShelf = (int)$onShelfQ->count();
            $pendingAudit = (int)(clone $base)->where('p.status', 0)->count();
            $rejected = (int)(clone $base)->where('p.status', -1)->count();
            $offShelf = (int)(clone $base)->where('p.is_show', 0)->count();
            $sales = (clone $base)->sum('p.sales');
            $data['product_stats'] = [
                'total' => $total,
                'on_shelf' => $onShelf,
                'off_shelf' => $offShelf,
                'pending_audit' => $pendingAudit,
                'rejected' => $rejected,
                'total_sales' => is_null($sales) ? null : (int)$sales,
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'merchant.product_stats';
        }

        $data['degraded'] = array_values(array_unique($degraded));
        return ['data' => $data, 'degraded' => $data['degraded']];
    }

    // ==================================================================
    // 内部：查询/字典/计数
    // ==================================================================

    /** tab → where（口径与 caliber() 一致） */
    private function applyTab($q, string $tab): void
    {
        switch ($tab) {
            case self::TAB_OPEN:
                $q->where('status', 1)->where('mer_state', 1);
                break;
            case self::TAB_CLOSED:
                $q->where('status', 0);
                break;
            case self::TAB_PENDING:
                $q->where('mer_state', 0);
                break;
            case self::TAB_ALL:
            default:
                break;
        }
    }

    /** 行状态 → open/closed/pending */
    private function stateOf(array $row): string
    {
        $status = (int)($row['status'] ?? 0);
        $merState = (int)($row['mer_state'] ?? 0);
        if ($status === 1 && $merState === 1) return self::TAB_OPEN;
        if ($merState === 0) return self::TAB_PENDING;
        return self::TAB_CLOSED;
    }

    private function phoneTail(array $row): string
    {
        $tail = trim((string)($row['mer_phone_tail'] ?? ''));
        if ($tail !== '') return $tail;
        $phone = trim((string)($row['mer_phone'] ?? ''));
        return strlen($phone) >= 4 ? substr($phone, -4) : '';
    }

    /** tab 计数；失败返回 null（调用方置 degraded，不 0 兜底） */
    private function tabCounts(): ?array
    {
        try {
            $base = Db::name('merchant')->where('is_del', 0);
            try {
                TestDataIsolationService::excludeTestMerchants($base, 'mer_id');
            } catch (\Throwable $e) {
            }
            return [
                'open' => (int)(clone $base)->where('status', 1)->where('mer_state', 1)->count(),
                'closed' => (int)(clone $base)->where('status', 0)->count(),
                'pending' => (int)(clone $base)->where('mer_state', 0)->count(),
                'all' => (int)(clone $base)->count(),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array|null uid => nickname */
    private function categoryNames(array $ids): ?array
    {
        $ids = array_values(array_filter($ids));
        if (!$ids) return [];
        try {
            $rows = Db::name('merchant_category')->whereIn('merchant_category_id', $ids)
                ->field('merchant_category_id,category_name')->select()->toArray();
            $out = [];
            foreach ($rows as $r) $out[(int)$r['merchant_category_id']] = (string)$r['category_name'];
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function typeNames(array $ids): ?array
    {
        $ids = array_values(array_filter($ids));
        if (!$ids) return [];
        try {
            $rows = Db::name('merchant_type')->whereIn('mer_type_id', $ids)
                ->field('mer_type_id,type_name')->select()->toArray();
            $out = [];
            foreach ($rows as $r) $out[(int)$r['mer_type_id']] = (string)$r['type_name'];
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function regionNames(array $ids): ?array
    {
        $ids = array_values(array_filter($ids));
        if (!$ids) return [];
        try {
            $rows = Db::name('merchant_region')->whereIn('region_id', $ids)
                ->field('region_id,name')->select()->toArray();
            $out = [];
            foreach ($rows as $r) $out[(int)$r['region_id']] = (string)$r['name'];
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function categoryName(int $id): ?string
    {
        if ($id <= 0) return null;
        $map = $this->categoryNames([$id]);
        return $map === null ? null : ($map[$id] ?? null);
    }

    private function typeName(int $id): ?string
    {
        if ($id <= 0) return null;
        $map = $this->typeNames([$id]);
        return $map === null ? null : ($map[$id] ?? null);
    }

    private function regionName(int $id): ?string
    {
        if ($id <= 0) return null;
        $map = $this->regionNames([$id]);
        return $map === null ? null : ($map[$id] ?? null);
    }

    private function staffCounts(array $merIds): ?array
    {
        $merIds = array_values(array_filter($merIds));
        if (!$merIds) return [];
        try {
            $rows = Db::name('meishida_merchant_staff')->whereIn('mer_id', $merIds)->where('is_del', 0)
                ->group('mer_id')->field('mer_id,COUNT(*) AS c')->select()->toArray();
            // 无员工行的商户是真实 0（不是缺数据），先把本页商户全部置 0 再覆盖真实统计
            $out = array_fill_keys($merIds, 0);
            foreach ($rows as $r) $out[(int)$r['mer_id']] = (int)$r['c'];
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function adminCounts(array $merIds): ?array
    {
        $merIds = array_values(array_filter($merIds));
        if (!$merIds) return [];
        try {
            $rows = Db::name('merchant_admin')->whereIn('mer_id', $merIds)->where('is_del', 0)
                ->group('mer_id')->field('mer_id,COUNT(*) AS c')->select()->toArray();
            $out = array_fill_keys($merIds, 0);
            foreach ($rows as $r) $out[(int)$r['mer_id']] = (int)$r['c'];
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array|null mer_id => ['total'=>int,'on_shelf'=>int] */
    private function productCounts(array $merIds): ?array
    {
        $merIds = array_values(array_filter($merIds));
        if (!$merIds) return [];
        try {
            // 2026-12-21 口径统一：on_shelf = 在售（V6ProductCaliber::onSaleSql，含审核通过+有库存）
            $rows = Db::name('store_product')->alias('p')
                ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
                ->whereIn('p.mer_id', $merIds)->where('p.is_del', 0)
                ->group('p.mer_id')
                ->field('p.mer_id,COUNT(*) AS total,SUM(CASE WHEN ' . V6ProductCaliber::onSaleSql('p', 'e') . ' THEN 1 ELSE 0 END) AS on_shelf')
                ->select()->toArray();
            $out = [];
            foreach ($merIds as $mid) $out[(int)$mid] = ['total' => 0, 'on_shelf' => 0];
            foreach ($rows as $r) {
                $out[(int)$r['mer_id']] = ['total' => (int)$r['total'], 'on_shelf' => (int)$r['on_shelf']];
            }
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 2026-12-21（B1）：mer_id => 是否「平台停用中」
     * 口径 = 该商户最近一条 eb_msd_operation_log 启停审计（op_code merchant.disable / merchant.enable）。
     * 只在能确定时返回 true/false；审计表读不到 → null（调用方置 degraded，不冒充正常）。
     * @return array<int,bool>|null
     */
    private function platformDisabledMap(array $merIds): ?array
    {
        $merIds = array_values(array_filter(array_map('intval', $merIds)));
        if (!$merIds) return [];
        try {
            $states = app()->make(V6MerchantDisableService::class)->platformStateMap($merIds);
            if (!is_array($states)) return null;
            $out = [];
            foreach ($merIds as $mid) {
                /* 没有启停审计的商户 = 从未被平台停用（false，不是未知） */
                $out[(int)$mid] = !empty($states[(int)$mid]['disabled']);
            }
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
