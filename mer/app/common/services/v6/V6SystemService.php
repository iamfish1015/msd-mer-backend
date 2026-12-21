<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「系统」4 条接口（W4-be-rest · 2026-12-18）
// +----------------------------------------------------------------------
// | 路由（见 patch/route-append-rest.txt，**不改 route/v6.php**，由 lead 合并）：
// |   GET sys/operator/list  sys.log.view                     （操作日志 6 筛选 + 分页 + export=1→CSV）
// |   GET sys/admin/list     sys.admin.view  + 超管（level=0） （只读；永不返回 pwd/盐）
// |   GET sys/role/list      sys.admin.view  + 超管（level=0） （含 rules 数量与权限码数量）
// |   GET sys/config/list    sys.config.view + 超管（level=0） （只返回白名单 key；敏感值 ***）
// | 真源（生产已核）：
// |   操作日志 eb_msd_operation_log（V5.9 统一审计表，字段见 01-接口契约 §10）
// |   账号     eb_system_admin（pwd 列存在 → 本接口**永不 select**）
// |   角色     eb_system_role.rules（菜单 id 串）→ eb_system_menu.route → V6PlatformPermService 映射码
// |   配置     eb_system_config + eb_system_config_value（mer_id=0）
// | 红线：sys.admin.list / sys.role.list / sys.config.list 非超管 403（即使被授予 sys.*.view 码）。
// | 脱敏：手机号 / IP 中间段；密钥/口令/AESKey/证书 一律 ***；配置只回白名单 key。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\AuditCodes;
use think\facade\Db;

class V6SystemService
{
    /** 操作日志 6 个筛选条件（顺序即文档口径） */
    public const OPERATOR_FILTERS = ['date_from', 'date_to', 'domain', 'op_code', 'result', 'keyword'];

    /** 排序白名单 */
    public const OPERATOR_SORT = ['create_time', 'log_id', 'admin_id', 'result'];

    /** 导出上限（超出截断，文档写明） */
    public const EXPORT_MAX = 5000;

    public const RESULT_TEXT = [1 => '成功', 0 => '失败'];
    public const SOURCE_TEXT = [
        'platform' => '平台端', 'merchant' => '商户端', 'staff' => '员工端',
        'api' => '接口', 'cron' => '定时任务', 'system' => '系统',
    ];
    public const OPERATOR_TYPE_TEXT = [
        'platform_admin' => '平台管理员', 'merchant_admin' => '商户店主',
        'merchant_staff' => '商户员工', 'user' => '用户', 'system' => '系统',
    ];

    /**
     * 系统配置白名单（只返回这里列出的 key；模式：plain 原值 / secret *** / partial 分段 / file 只报存在）。
     * 说明：AI 的真实 API Key 不在 eb_system_config_value（在生产 AI 网关配置里），本接口不返回；
     *      若后续把 AI key 配到该表，把 key 加入本白名单即自动按 secret 打码。
     */
    public const CONFIG_WHITELIST = [
        ['group' => 'site', 'group_name' => '站点基础', 'items' => [
            ['site_url', '网站域名', 'plain'],
            ['site_name', '网站名称', 'plain'],
            ['site_open', '网站开启', 'plain'],
            ['site_logo', '商城 Logo', 'plain'],
        ]],
        ['group' => 'wechat', 'group_name' => '微信服务号', 'items' => [
            ['wechat_name', '公众号名称', 'plain'],
            ['wechat_id', '微信号', 'plain'],
            ['wechat_sourceid', '服务号原始 ID', 'plain'],
            ['wechat_appid', '服务号 AppID', 'partial'],
            ['wechat_appsecret', '服务号 AppSecret', 'secret'],
            ['wechat_token', '微信验证 TOKEN', 'secret'],
            ['wechat_encodingaeskey', '微信 EncodingAESKey', 'secret'],
            ['wechat_encode', '消息加解密方式', 'plain'],
        ]],
        ['group' => 'routine', 'group_name' => '小程序', 'items' => [
            ['routine_appId', 'appId', 'partial'],
            ['routine_name', '小程序名称', 'plain'],
            ['routine_logo', '小程序 Logo', 'plain'],
            ['routine_appsecret', '小程序 AppSecret', 'secret'],
        ]],
        ['group' => 'pay', 'group_name' => '支付', 'items' => [
            ['pay_weixin_open', '微信支付状态', 'plain'],
            ['pay_weixin_mchid', '微信支付 Mchid', 'partial'],
            ['pay_weixin_key', '微信支付 Key', 'secret'],
            ['pay_weixin_v3_key', '微信支付 v3 Key', 'secret'],
            ['pay_weixin_public_key', '微信支付公钥', 'secret'],
            ['pay_weixin_client_cert', '微信支付证书', 'file'],
            ['pay_weixin_client_key', '微信支付证书密钥', 'secret'],
            ['pay_routine_mchid', '小程序支付 Mchid', 'partial'],
            ['pay_routine_key', '小程序支付 Key', 'secret'],
        ]],
        ['group' => 'sms', 'group_name' => '短信', 'items' => [
            ['sms_account', '短信平台账号', 'partial'],
            ['sms_token', '短信平台密码', 'secret'],
            ['sms_time', '验证码时效(分钟)', 'plain'],
            ['sms_limit', '验证码请求频率', 'plain'],
            ['sms_use_type', '短信接口方式', 'plain'],
        ]],
        ['group' => 'business', 'group_name' => '交易与分润', 'items' => [
            ['auto_close_order_timer', '订单自动关闭(分钟)', 'plain'],
            ['refund_message', '退款理由', 'plain'],
            ['user_extract_min', '佣金最低提现金额', 'plain'],
            ['lock_brokerage_timer', '佣金冻结时间(天)', 'plain'],
            ['extension_status', '分销启用', 'plain'],
            ['extension_one_rate', '一级分销比例', 'plain'],
            ['extension_two_rate', '二级分销比例', 'plain'],
            ['recharge_switch', '余额充值开关', 'plain'],
            ['balance_func_status', '余额功能', 'plain'],
            ['yue_pay_status', '余额支付状态', 'plain'],
            ['store_user_min_recharge', '用户最低充值金额', 'plain'],
            ['max_bag_number', '礼包最大数量', 'plain'],
            ['promoter_explain', '分销说明', 'plain'],
        ]],
        ['group' => 'ai', 'group_name' => 'AI 能力（只读开关）', 'items' => [
            ['msd_ai_enabled', 'AI 总开关', 'plain'],
            ['msd_ai_gateway_enabled', 'AI 网关开关', 'plain'],
            ['msd_ai_review_assist_enabled', 'AI 审核辅助', 'plain'],
            ['msd_ai_cs_reply_enabled', 'AI 客服话术', 'plain'],
            ['msd_ai_daily_budget_cny', 'AI 日预算(元)', 'plain'],
            ['msd_ai_price_assist_model', 'AI 定价模型', 'plain'],
        ]],
    ];

    // ==================================================================
    // ⑩ 操作日志（列表 + CSV 导出同一接口）
    // ==================================================================

    /** GET sys/operator/list?date_from=&date_to=&domain=&op_code=&result=&keyword=&...&page=&pageSize=&export=1 */
    public function operatorList(array $p, int $page, int $pageSize, array $orderBy): array
    {
        try {
            $total = (int)$this->operatorQuery($p)->count();
            [$sort, $dir] = $orderBy;
            $rows = $this->operatorQuery($p)->order($sort . ' ' . $dir . ',log_id desc')
                ->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '操作日志暂不可用');
        }

        $withSnapshot = (int)($p['with_snapshot'] ?? 0) === 1;
        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->formatOperatorRow($r, $withSnapshot);
        }

        $summary = ['total' => $total, 'success' => null, 'failed' => null, 'domains' => []];
        try {
            $base = $this->operatorQuery($p);
            $summary['success'] = (int)(clone $base)->where('result', 1)->count();
            $summary['failed'] = (int)(clone $base)->where('result', 0)->count();
            $doms = $this->operatorQuery($p)->field('domain,COUNT(*) c')->group('domain')->select()->toArray();
            foreach ($doms as $d) {
                $summary['domains'][(string)($d['domain'] ?? '')] = (int)$d['c'];
            }
        } catch (\Throwable $e) {
            // 摘要失败不影响列表
        }

        return V6RestSupport::ok(V6Support::pageEnvelope($list, $total, $page, $pageSize, [
            'summary' => $summary,
            'filters' => self::OPERATOR_FILTERS,
        ]));
    }

    /** CSV 导出（同一接口 export=1；上限 EXPORT_MAX 行） */
    public function operatorExport(array $p, array $orderBy): array
    {
        try {
            [$sort, $dir] = $orderBy;
            $rows = $this->operatorQuery($p)->order($sort . ' ' . $dir . ',log_id desc')
                ->limit(self::EXPORT_MAX)->select()->toArray();
            $total = (int)$this->operatorQuery($p)->count();
        } catch (\Throwable $e) {
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '操作日志导出暂不可用');
        }
        $headers = [
            'log_id' => '日志ID',
            'create_time' => '时间',
            'operator_name' => '操作人',
            'admin_account' => '账号',
            'operator_type_text' => '操作人类型',
            'domain' => '业务域',
            'module' => '模块',
            'op_code' => '操作码',
            'op_label' => '操作',
            'target_type' => '对象类型',
            'target_id' => '对象ID',
            'target_sn' => '对象编号',
            'merchant_id' => '商户ID',
            'result_text' => '结果',
            'err_msg' => '失败原因',
            'remark' => '摘要',
            'ip' => 'IP',
            'source_text' => '来源',
            'request_id' => '链路ID',
        ];
        $out = [];
        foreach ($rows as $r) {
            $f = $this->formatOperatorRow($r, false);
            $row = [];
            foreach (array_keys($headers) as $k) {
                $row[$k] = $f[$k] ?? '';
            }
            $out[] = $row;
        }
        $csv = V6RestSupport::csv($headers, $out);
        return V6RestSupport::ok([
            'csv' => $csv,
            'rows' => count($out),
            'total' => $total,
            'truncated' => $total > self::EXPORT_MAX,
        ]);
    }

    /** 操作日志查询构造器（列表/导出/统计共用，避免口径漂移） */
    private function operatorQuery(array $p)
    {
        $q = Db::name('msd_operation_log');
        $from = trim((string)($p['date_from'] ?? ''));
        if ($from !== '') $q->where('create_time', '>=', $from . ' 00:00:00');
        $to = trim((string)($p['date_to'] ?? ''));
        if ($to !== '') $q->where('create_time', '<=', $to . ' 23:59:59');
        $domain = trim((string)($p['domain'] ?? ''));
        if ($domain !== '') $q->where('domain', $domain);
        $opCode = trim((string)($p['op_code'] ?? ''));
        if ($opCode !== '') $q->where('op_code', $opCode);
        if (isset($p['result']) && $p['result'] !== '' && $p['result'] !== null) {
            $q->where('result', (int)$p['result']);
        }
        $kw = trim((string)($p['keyword'] ?? ''));
        if ($kw !== '') {
            $q->where(function ($sub) use ($kw) {
                $sub->where('admin_account', 'like', '%' . $kw . '%')
                    ->whereOr('operator_name', 'like', '%' . $kw . '%')
                    ->whereOr('remark', 'like', '%' . $kw . '%')
                    ->whereOr('target_sn', 'like', '%' . $kw . '%')
                    ->whereOr('request_id', 'like', '%' . $kw . '%');
            });
        }
        // 追加筛选（不在 6 条件内，但页面/排障常用）
        $module = trim((string)($p['module'] ?? ''));
        if ($module !== '') $q->where('module', $module);
        $action = trim((string)($p['action'] ?? ''));
        if ($action !== '') $q->where('action', $action);
        if (isset($p['admin_id']) && $p['admin_id'] !== '' && $p['admin_id'] !== null && (int)$p['admin_id'] > 0) {
            $q->where('admin_id', (int)$p['admin_id']);
        }
        if (isset($p['merchant_id']) && $p['merchant_id'] !== '' && $p['merchant_id'] !== null) {
            $q->where('merchant_id', (int)$p['merchant_id']);
        }
        if (isset($p['target_id']) && $p['target_id'] !== '' && $p['target_id'] !== null && (int)$p['target_id'] > 0) {
            $q->where('target_id', (int)$p['target_id']);
        }
        if (isset($p['target_type']) && trim((string)$p['target_type']) !== '') {
            $q->where('target_type', trim((string)$p['target_type']));
        }
        if (isset($p['source']) && trim((string)$p['source']) !== '') {
            $q->where('source', trim((string)$p['source']));
        }
        return $q;
    }

    /** 日志行归一（是否带 before/after/diff 快照） */
    private function formatOperatorRow(array $r, bool $withSnapshot): array
    {
        $opCode = (string)($r['op_code'] ?? '');
        $result = (int)($r['result'] ?? 0);
        $row = [
            'log_id' => (int)$r['log_id'],
            'create_time' => V6RestSupport::dt($r['create_time'] ?? null),
            'admin_id' => (int)($r['admin_id'] ?? 0),
            'admin_account' => (string)($r['admin_account'] ?? ''),
            'operator_name' => (string)($r['operator_name'] ?? ''),
            'operator_role' => (string)($r['operator_role'] ?? ''),
            'operator_type' => (string)($r['operator_type'] ?? ''),
            'operator_type_text' => V6RestSupport::enumText(self::OPERATOR_TYPE_TEXT, (string)($r['operator_type'] ?? '')),
            'domain' => (string)($r['domain'] ?? ''),
            'module' => (string)($r['module'] ?? ''),
            'action' => (string)($r['action'] ?? ''),
            'op_code' => $opCode,
            'op_label' => $this->opLabel($opCode),
            'target_type' => (string)($r['target_type'] ?? ''),
            'target_id' => (int)($r['target_id'] ?? 0),
            'target_sn' => (string)($r['target_sn'] ?? ''),
            'merchant_id' => (int)($r['merchant_id'] ?? 0),
            'result' => $result,
            'result_text' => self::RESULT_TEXT[$result] ?? '未知',
            'err_msg' => (string)($r['err_msg'] ?? ''),
            'remark' => (string)($r['remark'] ?? ''),
            // 平台操作日志只对超管/日志运营开放；IP 仍做中间段脱敏
            'ip' => V6RestSupport::maskIp($r['ip'] ?? ''),
            'source' => (string)($r['source'] ?? ''),
            'source_text' => V6RestSupport::enumText(self::SOURCE_TEXT, (string)($r['source'] ?? '')),
            'request_id' => (string)($r['request_id'] ?? ''),
        ];
        if ($withSnapshot) {
            $row['before_json'] = $this->jsonOrNull($r['before_json'] ?? null);
            $row['after_json'] = $this->jsonOrNull($r['after_json'] ?? null);
            $row['diff_json'] = $this->jsonOrNull($r['diff_json'] ?? null);
        }
        return $row;
    }

    /** 操作码中文名（AuditCodes 已登记的直接取；未登记返回空串，不伪造） */
    private function opLabel(string $opCode): string
    {
        static $cache = [];
        if ($opCode === '') return '';
        if (array_key_exists($opCode, $cache)) return $cache[$opCode];
        $label = '';
        try {
            if (AuditCodes::has($opCode)) {
                $meta = AuditCodes::get($opCode);
                $label = (string)($meta['label'] ?? '');
            }
        } catch (\Throwable $e) {
            $label = '';
        }
        $cache[$opCode] = $label;
        return $label;
    }

    /** JSON 字段：空 → null；非法 JSON → 原样字符串（不丢证据） */
    private function jsonOrNull($raw)
    {
        if ($raw === null || trim((string)$raw) === '') return null;
        $d = json_decode((string)$raw, true);
        return $d === null ? (string)$raw : $d;
    }

    // ==================================================================
    // ⑪ 平台账号列表（超管；只读；永不返回 pwd）
    // ==================================================================

    /** GET sys/admin/list?keyword=&status=&level=&role_id=&page=&pageSize= */
    public function adminList(array $p, array $admin): array
    {
        if ($deny = V6RestSupport::superOnly($admin)) {
            return $deny;
        }
        $build = static function () use ($p) {
            $q = Db::name('system_admin')->where('is_del', 0);
            if (isset($p['status']) && $p['status'] !== '' && $p['status'] !== null) {
                $q->where('status', (int)$p['status']);
            }
            if (isset($p['level']) && $p['level'] !== '' && $p['level'] !== null) {
                $q->where('level', (int)$p['level']);
            }
            $kw = trim((string)($p['keyword'] ?? ''));
            if ($kw !== '') {
                $q->where(function ($sub) use ($kw) {
                    $sub->where('account', 'like', '%' . $kw . '%')
                        ->whereOr('real_name', 'like', '%' . $kw . '%');
                });
            }
            return $q;
        };
        [$page, $pageSize] = V6RestSupport::pageParamsFromArray($p);

        try {
            // 显式字段白名单：pwd 列永不 select；平台账号数量级很小（生产 9 行），
            // 角色过滤在 PHP 侧做（roles 是逗号串，SQL LIKE 会误命中），因此先取全量再切片。
            $all = $build()->field('admin_id,account,real_name,phone,roles,level,status,is_del,'
                . 'last_ip,last_time,login_count,create_time,update_time,is_agent')
                ->order('admin_id asc')->select()->toArray();
        } catch (\Throwable $e) {
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '平台账号数据暂不可用');
        }

        // role_id 过滤（roles 是逗号串，PHP 侧筛，避免 SQL LIKE 误命中）
        $roleFilter = (int)($p['role_id'] ?? 0);
        if ($roleFilter > 0) {
            $all = array_values(array_filter($all, static function ($r) use ($roleFilter) {
                return in_array($roleFilter, array_map('intval', V6Support::toArray($r['roles'] ?? '')), true);
            }));
        }
        $total = count($all);
        $offset = max(0, ($page - 1) * $pageSize);
        $rows = array_slice($all, $offset, $pageSize);

        $roleNames = [];
        try {
            $roleNames = Db::name('system_role')->column('role_name', 'role_id');
        } catch (\Throwable $e) {
        }

        $list = [];
        foreach ($rows as $r) {
            $roleIds = array_map('intval', V6Support::toArray($r['roles'] ?? ''));
            $names = [];
            foreach ($roleIds as $rid) {
                if (isset($roleNames[$rid])) $names[] = (string)$roleNames[$rid];
            }
            $status = (int)$r['status'];
            $level = (int)$r['level'];
            $list[] = [
                'admin_id' => (int)$r['admin_id'],
                'account' => (string)$r['account'],
                'real_name' => (string)($r['real_name'] ?? ''),
                'phone' => V6RestSupport::maskPhone($r['phone'] ?? ''),
                'roles' => $roleIds,
                'role_names' => $names,
                'level' => $level,
                'is_super' => $level === 0,
                'status' => $status,
                'status_text' => $status === 1 ? '有效' : '停用',
                'is_del' => (int)($r['is_del'] ?? 0),
                'last_ip' => V6RestSupport::maskIp($r['last_ip'] ?? ''),
                'last_time' => V6RestSupport::dt($r['last_time'] ?? null),
                'login_count' => V6RestSupport::intOrNull($r['login_count'] ?? null),
                'is_agent' => (int)($r['is_agent'] ?? 0),
                'create_time' => V6RestSupport::dt($r['create_time'] ?? null),
                'update_time' => V6RestSupport::dt($r['update_time'] ?? null),
                // 明确声明：口令字段不下发
                'pwd_exported' => false,
            ];
        }

        $summary = ['total' => $total, 'active' => 0, 'disabled' => 0, 'super_count' => 0];
        foreach ($all as $r) {
            if ((int)$r['status'] === 1) $summary['active']++; else $summary['disabled']++;
            if ((int)$r['level'] === 0) $summary['super_count']++;
        }

        return V6RestSupport::ok(V6Support::pageEnvelope($list, $total, $page, $pageSize, [
            'summary' => $summary,
            'note' => '只读接口；口令/盐不下发（字段白名单已排除 pwd）',
        ]));
    }

    // ==================================================================
    // ⑫ 角色列表（超管）
    // ==================================================================

    /** GET sys/role/list?keyword=&is_agent=&status=&page=&pageSize= */
    public function roleList(array $p, array $admin): array
    {
        if ($deny = V6RestSupport::superOnly($admin)) {
            return $deny;
        }
        [$page, $pageSize] = V6RestSupport::pageParamsFromArray($p);
        $build = static function () use ($p) {
            $q = Db::name('system_role');
            if (isset($p['is_agent']) && $p['is_agent'] !== '' && $p['is_agent'] !== null) {
                $q->where('is_agent', (int)$p['is_agent']);
            }
            if (isset($p['status']) && $p['status'] !== '' && $p['status'] !== null) {
                $q->where('status', (int)$p['status']);
            }
            $kw = trim((string)($p['keyword'] ?? ''));
            if ($kw !== '') $q->where('role_name', 'like', '%' . $kw . '%');
            return $q;
        };
        try {
            $total = (int)$build()->count();
            $rows = $build()->order('role_id asc')->page($page, $pageSize)->select()->toArray();
            $adminCounts = Db::name('system_admin')->where('is_del', 0)
                ->field('roles')->select()->toArray();
        } catch (\Throwable $e) {
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '角色数据暂不可用');
        }

        // 每个角色被多少账号引用（roles 逗号串）
        $usage = [];
        foreach ($adminCounts as $a) {
            foreach (array_map('intval', V6Support::toArray($a['roles'] ?? '')) as $rid) {
                if ($rid <= 0) continue;
                $usage[$rid] = ($usage[$rid] ?? 0) + 1;
            }
        }

        $list = [];
        $allCodes = 0;
        foreach ($rows as $r) {
            $ruleIds = array_map('intval', V6Support::toArray($r['rules'] ?? ''));
            $ruleIds = array_values(array_unique(array_filter($ruleIds)));
            [$codes, $redLine] = $this->mapMenusToCodes($ruleIds);
            $allCodes += count($codes);
            $list[] = [
                'role_id' => (int)$r['role_id'],
                'role_name' => (string)$r['role_name'],
                'status' => (int)$r['status'],
                'status_text' => (int)$r['status'] === 1 ? '启用' : '停用',
                'mer_id' => (int)($r['mer_id'] ?? 0),
                'is_agent' => (int)($r['is_agent'] ?? 0),
                'agent_text' => [0 => '平台角色', 1 => '区域角色', 2 => '商户角色'][(int)($r['is_agent'] ?? 0)] ?? '未知',
                'circle_id' => (int)($r['circle_id'] ?? 0),
                'is_default' => (int)($r['is_default'] ?? 0),
                'rules_count' => count($ruleIds),
                'perm_codes' => $codes,
                'perm_codes_count' => count($codes),
                // 映射到但永不生效的红线码（透明展示，便于 CR 时发现配置误解）
                'red_line_codes' => $redLine,
                'admin_count' => (int)($usage[(int)$r['role_id']] ?? 0),
                'create_time' => V6RestSupport::dt($r['create_time'] ?? null),
                'update_time' => V6RestSupport::dt($r['update_time'] ?? null),
            ];
        }

        return V6RestSupport::ok(V6Support::pageEnvelope($list, $total, $page, $pageSize, [
            'summary' => ['role_count' => $total, 'perm_codes_total' => $allCodes],
            'red_line_note' => '权限码数量=可授予码（不含红线 7 码）；红线码单独列在 red_line_codes',
        ]));
    }

    /** @return array{0:array,1:array} [grantable codes, red-line codes] */
    private function mapMenusToCodes(array $menuIds): array
    {
        if (!$menuIds) return [[], []];
        $routes = [];
        try {
            foreach (array_chunk($menuIds, 500) as $chunk) {
                $rows = Db::name('system_menu')->whereIn('menu_id', $chunk)->field('route')->select()->toArray();
                foreach ($rows as $r) {
                    $rt = trim((string)($r['route'] ?? ''));
                    if ($rt !== '') $routes[$rt] = true;
                }
            }
        } catch (\Throwable $e) {
            return [[], []];
        }
        $codes = [];
        $red = [];
        foreach (array_keys($routes) as $route) {
            foreach (V6PlatformPermService::ROUTE_CODE_RULES as $pattern => $granted) {
                if (!preg_match($pattern, $route)) continue;
                foreach ($granted as $code) {
                    if (!isset(V6PlatformPermService::CATALOG[$code])) continue;
                    if (in_array($code, V6PlatformPermService::RED_LINE_CODES, true)) {
                        $red[$code] = true;
                    } else {
                        $codes[$code] = true;
                    }
                }
            }
        }
        $out = array_keys($codes);
        sort($out);
        $redOut = array_keys($red);
        sort($redOut);
        return [$out, $redOut];
    }

    // ==================================================================
    // ⑬ 系统配置（超管；只返回白名单 key；敏感值 ***）
    // ==================================================================

    /** GET sys/config/list?group=site|wechat|routine|pay|sms|business|ai */
    public function configList(array $p, array $admin): array
    {
        if ($deny = V6RestSupport::superOnly($admin)) {
            return $deny;
        }
        $onlyGroup = trim((string)($p['group'] ?? ''));
        $keys = [];
        foreach (self::CONFIG_WHITELIST as $g) {
            foreach ($g['items'] as $item) {
                $keys[] = $item[0];
            }
        }
        if (!$keys) {
            return V6RestSupport::ok(['groups' => [], 'whitelist_count' => 0]);
        }

        // 只查白名单 key 的值与元信息（不 select * ，避免把敏感行带进内存）
        $values = [];
        $meta = [];
        try {
            foreach (array_chunk($keys, 200) as $chunk) {
                $vs = Db::name('system_config_value')->where('mer_id', 0)->whereIn('config_key', $chunk)
                    ->field('config_key,value')->select()->toArray();
                foreach ($vs as $v) {
                    $values[(string)$v['config_key']] = (string)$v['value'];
                }
                $ms = Db::name('system_config')->whereIn('config_key', $chunk)
                    ->field('config_key,config_name,config_type,status,info')->select()->toArray();
                foreach ($ms as $m) {
                    $meta[(string)$m['config_key']] = $m;
                }
            }
        } catch (\Throwable $e) {
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '系统配置暂不可用');
        }

        $degraded = [];
        $missing = [];
        $maskedCount = 0;
        $groups = [];
        foreach (self::CONFIG_WHITELIST as $g) {
            if ($onlyGroup !== '' && $g['group'] !== $onlyGroup) continue;
            $items = [];
            foreach ($g['items'] as $item) {
                [$key, $name, $mode] = [$item[0], $item[1], $item[2] ?? 'plain'];
                $configured = array_key_exists($key, $values) && $values[$key] !== '';
                $m = $meta[$key] ?? [];
                // 键名命中敏感词一律升级为 secret（纵深防御，白名单写错也不会漏）
                if ($this->looksSensitive($key)) $mode = 'secret';
                $raw = $values[$key] ?? null;
                [$value, $masked] = $this->maskConfigValue($mode, $raw);
                if ($masked) $maskedCount++;
                if (!$configured) $missing[] = $key;
                $items[] = [
                    'config_key' => $key,
                    'config_name' => (string)($m['config_name'] ?? $name),
                    'config_type' => (string)($m['config_type'] ?? ''),
                    'value' => $value,
                    'masked' => $masked,
                    'configured' => $configured,
                    'info' => (string)($m['info'] ?? ''),
                ];
            }
            $groups[] = ['group' => $g['group'], 'group_name' => $g['group_name'], 'items' => $items];
        }

        // 平台配置总量（只报数量，不列非白名单 key，防止越界泄露）
        $platformTotal = null;
        try {
            $platformTotal = (int)Db::name('system_config')->where('user_type', 0)->count();
        } catch (\Throwable $e) {
            $degraded[] = 'config_total_unavailable';
        }
        if ($missing) {
            $degraded[] = 'config_keys_missing';
        }

        return V6RestSupport::ok([
            'groups' => $groups,
            'whitelist_count' => count($keys),
            'platform_config_total' => $platformTotal,
            'masked_count' => $maskedCount,
            'missing_keys' => array_values(array_unique($missing)),
            'note' => '只返回白名单 key；密钥/口令/AESKey/证书一律 ***；AI 真实 API Key 不在本表，故不返回',
            'generated_at' => date('Y-m-d H:i:s'),
        ], $degraded);
    }

    private function looksSensitive(string $key): bool
    {
        return (bool)preg_match('/(secret|token|aeskey|private|pwd|passwd|password|accesskey|secretkey|apikey|appkey)/i', $key);
    }

    /** @return array{0:mixed,1:bool} [值, 是否打码] */
    private function maskConfigValue(string $mode, $raw): array
    {
        $hasRaw = $raw !== null && $raw !== '';
        switch ($mode) {
            case 'secret':
                return [$hasRaw ? '***' : '', true];
            case 'file':
                // 文件类只报是否已上传，不返回路径（路径可能含 bucket/密钥参数）
                return [$hasRaw ? '***' : '', true];
            case 'partial':
                return [$hasRaw ? V6RestSupport::maskPartial($raw, 4, 4) : null, true];
            default:
                return [$hasRaw ? (string)$raw : null, false];
        }
    }
}
