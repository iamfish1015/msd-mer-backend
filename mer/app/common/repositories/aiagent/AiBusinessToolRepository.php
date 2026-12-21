<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
namespace app\common\repositories\aiagent;

use app\common\model\system\merchant\Merchant;
use app\common\model\system\merchant\MerchantAdmin;
use app\common\repositories\system\auth\MenuRepository;
use app\common\repositories\system\auth\RoleRepository;

/** 固定业务工具目录与执行入口。对话、确认和任务共用；不提供 SQL 或任意接口执行。 */
class AiBusinessToolRepository
{
    /** 官方帮助文档站当前最新为 PHP 多商户 v4.2（mer4_2），新版本发布时只需更新此处。 */
    private const HELP_DOC = ['label' => 'CRMEB PHP多商户帮助文档（v4.2）', 'jpath' => 'mer4_2', 'obj_id' => 116, 'product_id' => 5];
    private const HELP_DOC_HOST = 'https://doc.crmeb.com';

    private const LABELS = ['query' => '查询关键词', 'id' => '记录编号', 'uid' => '客户编号', 'page' => '页码', 'limit' => '每页数量', 'date' => '时间范围', 'keyword' => '关键词', 'keywords' => '关键词', 'nickname' => '客户昵称', 'status' => '状态', 'type' => '类型', 'product_id' => '商品编号', 'coupon_id' => '优惠券编号', 'coupon_name' => '优惠券名称', 'order_sn' => '订单号', 'refund_order_sn' => '售后单号', 'sort' => '排序', 'remark' => '备注', 'mer_mark' => '售后备注', 'delivery_name' => '快递公司编码', 'delivery_id' => '运单号', 'level' => '会员等级'];

    /** 读取当前仍有效的管理员和店铺，禁止使用模型传入的身份。 */
    public function actor(int $merId, int $adminId): array
    {
        $admin = MerchantAdmin::getDB()->where('merchant_admin_id', $adminId)->where('mer_id', $merId)->where('is_del', 0)->find();
        $merchant = Merchant::getDB()->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$admin || !$merchant || (int)$admin['status'] !== 1 || (int)$merchant['status'] !== 1) throw new \RuntimeException('当前账号或店铺已停用');
        return [$admin, $merchant];
    }

    /** 与后台角色及店铺类型权限交集一致；AI 对未分配路由采用拒绝策略。 */
    public function allowed(string $permission, array $vars, int $merId, int $adminId): bool
    {
        [$all, $menus] = $this->permissions($merId, $adminId);
        if ($all) return true;
        $menu = app()->make(MenuRepository::class);
        foreach ($menus as $row) {
            if ($row['route'] !== $permission) continue;
            $keys = $menu->tidyParams($row['params']);
            if (!$keys || $menu->checkParams($keys, $vars)) return true;
        }
        return false;
    }

    /** 每次重新读取权限；目录构建在单次请求内共用结果，不跨请求缓存身份。 */
    private function permissions(int $merId, int $adminId): array
    {
        [$admin, $merchant] = $this->actor($merId, $adminId);
        if (!$admin->level && !$merchant->type_id) return [true, []];
        $menu = app()->make(MenuRepository::class);
        if ($admin->level) {
            $rules = app()->make(RoleRepository::class)->idsByRules($merId, $admin->roles);
            $menus = !$rules ? [] : ($merchant->type_id ? $menu->typesByRoutes($merchant->type_id, $rules, 1, 0) : $menu->idsByRoutes($rules, 1, 0));
        } else $menus = $menu->merchantTypeByRoutes($merchant->type_id, 1, 0);
        return [false, $menus];
    }

    /** 当前账号可用的固定工具；执行时仍重新检查权限。 */
    public function catalog(int $merId, int $adminId, bool $readOnly = false): array
    {
        $result = [];
        [$all, $menus] = $this->permissions($merId, $adminId);
        $routes = array_column($menus, 'route');
        foreach (config('ai_business_tools', []) as $tool) {
            if ($readOnly && $tool['action'] !== 'read') continue;
            // 带参数授权在调用时精确校验；目录只作为发现入口，绝不作为授权凭据。
            // 无权限节点的公共工具（设置导航、帮助文档）对所有角色可见。
            $permissions = $tool['permissions'] ?? (isset($tool['permission']) ? [$tool['permission']] : []);
            if (!$all && $permissions && array_diff($permissions, $routes)) continue;
            $result[] = $this->metadata($tool);
        }
        return $result;
    }

    /** 工具说明、字段类型、枚举和必填项，用于模型与对话参数表单。 */
    public function metadata(array $tool): array
    {
        $properties = [];
        foreach ($tool['parameters'] as $key) {
            $integer = in_array($key, ['id', 'uid', 'page', 'limit', 'product_id', 'coupon_id', 'sort', 'level', 'type'], true) || ($key === 'status' && $tool['action'] === 'write');
            $field = ['type' => $integer ? 'integer' : 'string', 'description' => self::LABELS[$key] ?? $key];
            if ($integer) { $field['minimum'] = $key === 'sort' || $key === 'level' || $key === 'status' ? 0 : 1; $field['maximum'] = 2147483647; }
            else $field['maxLength'] = in_array($key, ['remark', 'mer_mark'], true) ? 500 : 100;
            if ($key === 'page') $field['maximum'] = 100;
            if ($key === 'limit') { $field['maximum'] = 30; $field['default'] = 10; }
            if ($key === 'status' && $tool['action'] === 'write') $field['enum'] = [0, 1];
            if ($key === 'type' && $tool['name'] === 'product_list') $field['enum'] = [1, 2, 3, 4, 6, 7, 20];
            if ($key === 'date') $field['description'] .= $tool['name'] === 'reservation_calendar' ? '，YYYY-MM，省略时查询本月' : '，today/yesterday/week/lately7/lately30/month/year 或 YYYY-MM-DD - YYYY-MM-DD';
            if ($key === 'status' && $tool['action'] === 'read') {
                if (in_array($tool['name'], ['order_list', 'order_statistics'], true)) { $field['enum'] = ['', '1', '2', '3', '4', '5', '6', '7']; $field['description'] .= '：空值全部、1待付款、2待发货/核销、3待收货、4待评价、5完成、6已退款、7已删除'; }
                elseif ($tool['name'] === 'refund_list') { $field['enum'] = ['', '0', '-1', '1', '2', '4', '3', '-2']; $field['description'] .= '：空值全部、0待审核、-1拒绝、1通过、2待收货、4维权中、3完成、-2取消'; }
                elseif (in_array($tool['name'], ['coupon_list', 'coupon_usage_list'], true)) $field['description'] .= '，使用后台优惠券筛选口径；不传表示全部';
            }
            $properties[$key] = $field;
        }
        $publicDoc = in_array($tool['name'], ['help_doc_search', 'help_doc_detail'], true);
        return ['name' => $tool['name'], 'title' => $tool['title'], 'group' => $tool['group'], 'action' => $tool['action'], 'description' => $tool['description'] . ($tool['action'] === 'write' ? '。在对话中调用本工具只生成待确认卡片，不立即修改业务数据。核对目标后调用本工具发起确认，不能用文字询问代替系统卡片；用户点击确认后才执行，权限由服务器校验。' : ($publicDoc ? '' : '。仅返回当前账号有权限的店铺数据。')), 'inputSchema' => ['type' => 'object', 'properties' => $properties ?: new \stdClass(), 'required' => $tool['required'], 'additionalProperties' => false]];
    }

    /** 按固定目录查找工具，拒绝未知工具名。 */
    public function definition(string $name): array
    {
        foreach (config('ai_business_tools', []) as $tool) if ($tool['name'] === $name) return $tool;
        throw new \RuntimeException('该业务工具未开放');
    }

    /** 验证工具参数。未知字段禁止透传，包含 SQL、表名、URL、身份等参数均拒绝。 */
    public function validate(array $tool, array $arguments): array
    {
        $schema = $this->metadata($tool)['inputSchema'];
        $fields = (array)$schema['properties'];
        foreach ($arguments as $key => $value) {
            if (!isset($fields[$key])) throw new \RuntimeException('不支持的参数：' . $key);
            $field = $fields[$key];
            if ($field['type'] === 'integer') {
                if (!is_int($value) || $value < $field['minimum'] || $value > $field['maximum']) throw new \RuntimeException('参数格式错误：' . $field['description']);
            } elseif (!is_string($value) || mb_strlen($value) > $field['maxLength']) throw new \RuntimeException('参数格式错误：' . $field['description']);
            if (isset($field['enum']) && !in_array($value, $field['enum'], true)) throw new \RuntimeException('参数选项错误：' . $field['description']);
        }
        $missing = [];
        foreach ($tool['required'] as $key) if (!array_key_exists($key, $arguments) || (is_string($arguments[$key]) && trim($arguments[$key]) === '')) $missing[$key] = $fields[$key];
        if (isset($arguments['date']) && $arguments['date'] !== '') {
            $date = $arguments['date'];
            if ($tool['name'] === 'reservation_calendar') {
                if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $date)) throw new \RuntimeException('预约日历请使用 YYYY-MM 格式的有效月份');
                return $missing;
            }
            if (!in_array($date, ['today', 'yesterday', 'week', 'lately7', 'lately30', 'month', 'year'], true)) {
                if (!preg_match('/^(\d{4}-\d{2}-\d{2})(?:\s*-\s*(\d{4}-\d{2}-\d{2}))?$/', $date, $m)) throw new \RuntimeException('请使用明确的日期或日期范围');
                $start = strtotime($m[1]); $end = strtotime($m[2] ?? $m[1]);
                if (!$start || !$end || date('Y-m-d', $start) !== $m[1] || date('Y-m-d', $end) !== ($m[2] ?? $m[1]) || $end < $start || $end - $start > 366 * 86400) throw new \RuntimeException('查询时间范围不能超过一年');
            }
        }
        return $missing;
    }

    /** 从服务端请求取得认证信息，仅留在执行内存中，不交给模型、不写入消息。 */
    public function context(int $merId, int $adminId): array
    {
        $this->actor($merId, $adminId);
        $token = (string)app('request')->header('x-token', '');
        if ($token === '' || preg_match('/[\r\n]/', $token)) throw new \RuntimeException('登录凭证无效，请重新登录');
        return ['mer_id' => $merId, 'admin_id' => $adminId, 'token' => $token];
    }

    /** 后台任务的相对日期始终锚定计划日，补跑旧报告不误查恢复当天。 */
    public function taskDate(string $value, int $scheduledAt): string
    {
        $base = (new \DateTimeImmutable('@' . $scheduledAt))->setTimezone(new \DateTimeZone('Asia/Shanghai'))->setTime(0, 0);
        $end = $base;
        if ($value === 'yesterday') $base = $end = $base->modify('-1 day');
        elseif ($value === 'week') $base = $base->modify('-' . ((int)$base->format('N') - 1) . ' days');
        elseif ($value === 'month') $base = $base->modify('first day of this month');
        elseif ($value === 'year') $base = $base->setDate((int)$base->format('Y'), 1, 1);
        elseif ($value === 'lately7') $base = $base->modify('-6 days');
        elseif ($value === 'lately30') $base = $base->modify('-29 days');
        elseif ($value !== 'today') return $value;
        return $base->format('Y-m-d') . ' - ' . $end->format('Y-m-d');
    }

    /** 固定接口调用；以当前用户 Token 进入原有鉴权、业务校验及操作日志链路。 */
    public function execute(string $name, array $arguments, array $context, bool $confirmed = false): array
    {
        $tool = $this->definition($name);
        $missing = $this->validate($tool, $arguments);
        if ($missing) return ['input_required' => $missing];
        if ($name === 'setting_page_search') return $this->searchSettingPages($arguments['query'], $context);
        if ($name === 'help_doc_search') return $this->searchHelpDocs($arguments);
        if ($name === 'help_doc_detail') return $this->readHelpDoc($arguments);
        $vars = array_merge($arguments, $tool['fixed']);
        if (!$this->allowed($tool['permission'], $vars, $context['mer_id'], $context['admin_id'])) throw new \RuntimeException('当前角色没有权限执行：' . $tool['title']);
        foreach ($tool['permissions'] ?? [] as $permission) if (!$this->allowed($permission, $vars, $context['mer_id'], $context['admin_id'])) throw new \RuntimeException('当前角色没有权限执行：' . $tool['title']);
        if ($tool['action'] === 'write' && !$confirmed) throw new \RuntimeException('该操作需要用户确认');
        if ($name === 'reservation_calendar' && !app()->make(\app\common\repositories\store\product\ProductRepository::class)->merExists($context['mer_id'], $arguments['id'])) throw new \RuntimeException('预约商品不存在或不属于当前店铺');
        if (!empty($context['scheduled_at']) && isset($vars['date']) && $name !== 'sales_daily_report' && $name !== 'reservation_calendar') $vars['date'] = $this->taskDate($vars['date'], (int)$context['scheduled_at']);
        // 原有接口用短横线分隔起止日期，日期本身必须转换为斜杠，避免拆错时间范围。
        if (!in_array($name, ['reservation_calendar', 'sales_daily_report'], true) && !empty($vars['date']) && preg_match('/^(\d{4}-\d{2}-\d{2})(?:\s*-\s*(\d{4}-\d{2}-\d{2}))?$/', $vars['date'], $dates)) {
            $vars['date'] = str_replace('-', '/', $dates[1]) . '-' . str_replace('-', '/', $dates[2] ?? $dates[1]);
        }
        if ($name === 'seckill_activity_list' && isset($vars['keyword'])) { $vars['name'] = $vars['keyword']; unset($vars['keyword']); }
        $path = $tool['path'];
        foreach ($vars as $key => $value) if (strpos($path, ':' . $key) !== false) { $path = str_replace(':' . $key, rawurlencode((string)$value), $path); unset($vars[$key]); }
        if (strpos($path, ':') !== false) throw new \RuntimeException('缺少业务对象编号');
        if ($tool['action'] === 'read') $vars += ['page' => 1, 'limit' => 10];
        // 始终请求本机后端，模型无权控制目的地址或路径。
        $url = 'http://127.0.0.1:' . (int)config('swoole.http.port', 8324) . '/' . trim(config('admin.api_merchant_prefix', 'mer'), '/') . '/' . $path;
        if ($tool['action'] === 'read' && $vars) $url .= '?' . http_build_query($vars);
        $ch = curl_init($url);
        $body = '';
        curl_setopt_array($ch, [CURLOPT_HTTPHEADER => ['X-Token: ' . $context['token'], 'X-Source: 9ed24b559c4b4c3c', 'Content-Type: application/json'], CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_WRITEFUNCTION => static function ($handle, $part) use (&$body) { if (strlen($body) + strlen($part) > 2097152) return 0; $body .= $part; return strlen($part); }]);
        if ($tool['action'] === 'write') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($vars, JSON_UNESCAPED_UNICODE)); }
        $ok = curl_exec($ch); $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        if ($ok === false || $status !== 200) throw new \RuntimeException('业务接口暂时不可用，请在后台核实后重试');
        $result = json_decode($body, true);
        if (!is_array($result) || (int)($result['status'] ?? 0) !== 200) {
            $error = (string)($result['message'] ?? $result['msg'] ?? '业务接口拒绝执行');
            if (preg_match('/SQLSTATE|SELECT\s|INSERT\s|UPDATE\s|DELETE\s|Stack trace/i', $error)) $error = '业务接口执行失败，请联系管理员检查服务日志';
            throw new \RuntimeException(mb_substr($error, 0, 300));
        }
        return ['success' => true, 'message' => (string)($result['message'] ?? $result['msg'] ?? '成功'), 'data' => $this->sanitize($result['data'] ?? []), 'scope' => '当前店铺', 'queried_at' => date('Y-m-d H:i:s')];
    }

    /** 搜索官方帮助文档；文档站接口非公开契约，失败时返回可读错误。 */
    private function searchHelpDocs(array $arguments): array
    {
        $query = trim((string)$arguments['query']);
        $data = $this->helpDocRequest('/api/search/' . self::HELP_DOC['obj_id'], [
            'page' => 1, 'limit' => max(1, min(30, (int)($arguments['limit'] ?? 10))), 'search' => $query,
            'name' => 'mer', 'jpath' => self::HELP_DOC['jpath'],
        ]);
        $items = [];
        foreach ((array)($data['list'] ?? []) as $row) {
            $catalogue = (array)($row['catalogue'] ?? []);
            $id = (int)($catalogue['id'] ?? ($row['cate_id'] ?? 0));
            if ($id < 1) continue;
            $path = array_filter(array_map(static fn($node) => self::plainText((string)($node['name'] ?? '')), (array)($catalogue['path_data'] ?? [])));
            $items[] = ['id' => $id, 'title' => self::plainText((string)($catalogue['name'] ?? '')), 'catalogue' => implode(' / ', $path),
                'summary' => mb_substr(self::plainText((string)($row['content'] ?? '')), 0, 200), 'url' => $this->helpDocUrl($id)];
            if (count($items) >= 20) break;
        }
        return ['success' => true, 'message' => $items ? '已找到 ' . count($items) . ' 篇帮助文档' : '帮助文档中未找到匹配内容，可更换关键词重试',
            'data' => ['total' => (int)($data['count'] ?? count($items)), 'items' => $items], 'source' => self::HELP_DOC['label'], 'queried_at' => date('Y-m-d H:i:s')];
    }

    /** 按文档编号读取正文；先搜索再读取，正文截断避免占满上下文。 */
    private function readHelpDoc(array $arguments): array
    {
        $id = (int)$arguments['id'];
        $data = $this->helpDocRequest('/api/details', ['productId' => self::HELP_DOC['product_id'], 'pid' => 0,
            'obj_id' => self::HELP_DOC['obj_id'], 'cate_id' => $id]);
        $title = self::plainText((string)($data['title'] ?? ''));
        $content = self::plainText((string)($data['content'] ?? ''));
        if ($title === '' && $content === '') throw new \RuntimeException('帮助文档不存在或无权访问');
        $truncated = mb_strlen($content) > 6000;
        if ($truncated) $content = mb_substr($content, 0, 6000) . '…';
        return ['success' => true, 'message' => '已读取帮助文档', 'data' => ['id' => $id, 'title' => $title, 'content' => $content,
            'truncated' => $truncated, 'url' => $this->helpDocUrl($id)], 'source' => self::HELP_DOC['label'], 'queried_at' => date('Y-m-d H:i:s')];
    }

    /** 帮助文档站固定 HTTPS 域名，禁止重定向并限制响应大小。 */
    private function helpDocRequest(string $path, array $query): array
    {
        $ch = curl_init(self::HELP_DOC_HOST . $path . '?' . http_build_query($query));
        $body = '';
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: crmeb-merchant-ai/1.0'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 2097152) return 0;
                $body .= $chunk; return strlen($chunk);
            }]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($ok === false || $status !== 200) throw new \RuntimeException('帮助文档服务暂时不可用，请稍后重试');
        $result = json_decode($body, true);
        if (!is_array($result) || (int)($result['status'] ?? 0) !== 200 || !is_array($result['data'] ?? null)) throw new \RuntimeException('帮助文档服务返回异常，请稍后重试');
        return $result['data'];
    }

    private function helpDocUrl(int $id): string
    {
        return self::HELP_DOC_HOST . '/mer/' . self::HELP_DOC['jpath'] . '/' . $id;
    }

    private static function plainText(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\r\n?/', "\n", $text);
        $text = preg_replace('/[ \t]+/', ' ', $text);
        return trim(preg_replace('/\n{3,}/', "\n\n", $text));
    }

    private function searchSettingPages(string $query, array $context): array
    {
        $pages = [
            'store_info' => [
                'title' => '店铺信息',
                'menu' => '设置 → 店铺信息',
                'path' => '/systemForm/modifyStoreInfo',
                'edit' => ['merchantUpdate'],
                'keywords' => ['店铺信息', '店铺资料'],
                'fields' => [
                    '店铺logo' => ['店铺头像', '店铺标志'],
                    '店铺背景图' => ['店铺封面'],
                    '店铺街背景图' => ['店铺街封面'],
                    '店铺资质' => ['营业执照', '资质证书'],
                    '配送方式' => ['配送模式'],
                    '营业时间' => ['营业时段', '开门时间', '关门时间'],
                    '店铺简介' => ['店铺介绍'],
                    '店铺关键字' => ['店铺关键词', '店铺搜索关键词'],
                    '店铺地址' => ['门店地址', '店铺定位', '经纬度'],
                ],
                'steps' => ['切换到「店铺信息」标签。', '修改对应资料，核对后点击「提交」。'],
            ],
            'store_name' => [
                'title' => '店铺基本信息',
                'menu' => '设置 → 店铺信息 → 基本信息',
                'path' => '/systemForm/modifyStoreInfo',
                'keywords' => ['店铺名称', '店名'],
                'fields' => [
                    '店铺名称' => ['店名'],
                    '店铺负责人手机号' => ['负责人电话', '负责人手机号'],
                    '店铺负责人姓名' => ['负责人姓名'],
                    '店铺分类' => [],
                    '店铺类型' => [],
                    '店铺类别' => [],
                    '店铺入驻时间' => ['入驻时间'],
                ],
                'steps' => ['打开「基本信息」查看。', '如需变更，请联系平台管理员。'],
            ],
            'store_features' => [
                'title' => '店铺功能信息',
                'menu' => '设置 → 店铺信息 → 功能信息',
                'path' => '/systemForm/modifyStoreInfo',
                'keywords' => ['功能信息'],
                'fields' => [
                    '店铺手续费' => ['手续费率'],
                    '添加商品' => ['商品审核', '上架审核'],
                    '开启直播间' => ['直播间审核'],
                    '添加直播商品' => ['直播商品审核'],
                    '平台首页推荐店铺' => ['店铺推荐'],
                    '线下支付' => ['线下付款'],
                ],
                'steps' => ['切换到「功能信息」查看当前状态。', '如需调整平台控制的权限，请联系平台管理员。'],
            ],
            'store_status' => [
                'title' => '店铺营业状态',
                'menu' => '设置 → 店铺信息 → 基本信息',
                'path' => '/systemForm/modifyStoreInfo',
                'edit' => ['merchantUpdate'],
                'keywords' => ['是否开启店铺', '开启店铺', '关闭店铺', '店铺状态', '店铺开关'],
                'steps' => ['在「基本信息」找到「是否开启店铺」开关。', '开关不可用且页面提示保证金时，按页面要求先处理保证金。'],
            ],
            'store_config' => [
                'title' => '店铺配置',
                'menu' => '设置 → 店铺配置',
                'path' => '/systemForm/Basics/mer_base',
                'params' => ['key' => 'mer_base'],
                'edit' => ['merchantConfigSave'],
                'keywords' => ['店铺配置', '基础配置', '基础设置', '店铺设置', '系统设置', '系统配置'],
                'fields' => [
                    '退货联系电话' => ['退货电话', '售后电话'],
                    '警戒库存' => ['库存预警', '低库存提醒'],
                    '商家退货/寄件默认地址' => ['退货地址', '寄件地址', '寄件默认地址', '默认寄件地址'],
                    '开启发票' => ['发票', '开票'],
                    '售后自动审核' => ['退款自动审核', '自动审核退款', '自动退款'],
                ],
                'steps' => ['打开「店铺配置」，核对要调整的配置项。', '修改配置并提交。'],
            ],
            'yihaotong_account' => [
                'title' => '自有一号通',
                'menu' => '设置 → 一号通 → 自有一号通',
                'path' => '/setting/sms/sms_account/index',
                'keywords' => ['一号通', '自有一号通', '一号通账户', '一号通账号'],
                'steps' => ['打开「自有一号通」，在嵌入页面按提示登录或管理自有账号。'],
            ],
            'yihaotong_platform' => [
                'title' => '平台一号通',
                'menu' => '设置 → 一号通 → 平台一号通',
                'path' => '/setting/sms/sms_config/index',
                'keywords' => ['一号通', '平台一号通', '一号通用量', '一号通使用记录', '一号通套餐'],
                'steps' => ['打开「平台一号通」查看服务及使用记录。'],
            ],
            'yihaotong_waybill' => [
                'title' => '电子面单配置',
                'menu' => '设置 → 一号通 → 配置管理 → 一号通',
                'path' => '/setting/sms/dumpConfig',
                'edit' => ['/setting/sms/dumpConfig'],
                'keywords' => ['一号通', '电子面单', '面单配置', '一号通配置管理'],
                'fields' => [
                    'APPID' => ['app id', '应用id'],
                    'AppSecret' => ['app secret', '一号通密钥'],
                ],
                'steps' => ['进入「一号通」标签。', '在页面填写自有账号的 APPID 和 AppSecret，核对后点击「提交」。密钥请直接填在表单中。'],
            ],
            'shipping_templates' => [
                'title' => '运费模板',
                'menu' => '系统配置 → 物流设置 → 运费模板',
                'path' => '/config/freight/shippingTemplates',
                'edit' => ['merchantStoreShippingTemplateDetail', 'merchantStoreShippingTemplateUpdate'],
                'keywords' => ['运费模板', '运费', '配送费', '包邮', '偏远地区', '物流'],
                'steps' => ['找到商品正在使用的运费模板，点击「编辑」。', '核对配送区域和计费规则后保存。'],
            ],
            'express_companies' => [
                'title' => '物流公司',
                'menu' => '系统配置 → 物流设置 → 物流公司',
                'path' => '/config/freight/express',
                'read' => 'merchantServeExportLst',
                'edit' => ['merchantExpressChangeMerStatus'],
                'keywords' => ['物流公司', '快递公司', '快递', '物流'],
                'steps' => ['搜索要使用的物流公司。', '按需切换「是否显示」。'],
            ],
            'pickup_settings' => [
                'title' => '提货点设置',
                'menu' => '同城配送 → 配送门店',
                'path' => '/delivery/delivery_point',
                'access' => '/delivery/store_manage',
                'read' => 'merchantStoreDeliveryLst',
                'edit' => ['merchantStoreDeliveryDetail', 'merchantStoreDeliveryUpdate'],
                'keywords' => ['提货点', '自提点', '到店自提', '自提', '核销地址', '配送门店'],
                'steps' => ['搜索对应提货点，点击「编辑」。', '核对门店地址、联系方式和营业时间，修改后提交。'],
            ],
        ];

        [$all, $menus] = $this->permissions($context['mer_id'], $context['admin_id']);
        $menuRepository = app()->make(MenuRepository::class);
        $canAccess = static function (string $route, array $params) use ($all, $menus, $menuRepository): bool {
            if ($all) return true;
            foreach ($menus as $menu) {
                if ($menu['route'] !== $route) continue;
                $required = $menuRepository->tidyParams($menu['params']);
                if (!array_diff_key($required, $params) && $menuRepository->checkParams($required, $params)) return true;
            }
            return false;
        };

        [$admin, $merchant] = $this->actor($context['mer_id'], $context['admin_id']);
        if ($admin->level) {
            $rules = app()->make(RoleRepository::class)->idsByRules($context['mer_id'], $admin->roles);
            if ($merchant->type_id) {
                $rules = array_intersect($rules, array_keys($menuRepository->merchantTypeByOptions($merchant->type_id, true)));
            }
            $visibleMenus = $menuRepository->ruleByMenuList(array_values($rules), 1, 0, true);
        } else {
            $visibleMenus = $merchant->type_id
                ? $menuRepository->typesByValidMenuList($merchant->type_id)
                : $menuRepository->getValidMenuList(1);
        }
        $visiblePaths = array_column($visibleMenus, 'path');

        $query = mb_strtolower(trim($query));
        $matches = [];
        foreach ($pages as $key => $page) {
            $score = 0;
            foreach ($page['keywords'] as $keyword) {
                if ($query === $keyword || mb_strpos($query, $keyword) !== false) {
                    $score = max($score, mb_strlen($keyword));
                }
            }
            $fieldScore = 0;
            $fields = [];
            foreach ($page['fields'] ?? [] as $field => $aliases) {
                foreach (array_merge([$field], $aliases) as $alias) {
                    $alias = mb_strtolower($alias);
                    if (mb_strpos($query, $alias) === false) continue;
                    $fields[$field] = $field;
                    $fieldScore = max($fieldScore, mb_strlen($alias));
                }
            }
            if (!$score && !$fieldScore) continue;
            $score = $fieldScore ? 100 + $fieldScore + $score : $score;
            if (!in_array($page['path'], $visiblePaths, true)) continue;
            $params = $page['params'] ?? [];
            if ($key !== 'yihaotong_account' && !$canAccess($page['access'] ?? $page['path'], $params)) continue;
            if (isset($page['read']) && !$canAccess($page['read'], $params)) continue;
            $editable = !empty($page['edit']);
            foreach ($page['edit'] ?? [] as $permission) {
                if (!$canAccess($permission, $params)) $editable = false;
            }
            $steps = $editable || !isset($page['edit'])
                ? $page['steps']
                : ['打开页面查看，联系有编辑权限的店铺管理员完成修改。'];
            $matchedFields = array_values($fields);
            if ($matchedFields) {
                array_splice($steps, 1, 0, ['定位到「' . implode('」「', $matchedFields) . '」。']);
            }
            $matches[$key] = [
                'score' => $score,
                'page_key' => $key,
                'title' => $page['title'],
                'menu' => $page['menu'],
                'editable' => $editable,
                'fields' => array_keys($page['fields'] ?? []),
                'matched_fields' => $matchedFields,
                'steps' => $steps,
                'path' => $page['path'],
            ];
        }
        uasort($matches, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
        $bestScore = reset($matches)['score'] ?? 0;
        $results = [];
        $site = $matches ? rtrim(trim((string)systemConfig('site_url')), '/') : '';
        $origin = parse_url($site);
        $validSite = filter_var($site, FILTER_VALIDATE_URL) && !empty($origin['host'])
            && in_array($origin['scheme'] ?? '', ['https', 'http'], true)
            && !isset($origin['query']) && !isset($origin['fragment'])
            && !isset($origin['user']) && !isset($origin['pass']);
        $prefix = trim(config('admin.merchant_prefix', 'merchant'), '/');
        foreach (array_slice($matches, 0, 3) as $match) {
            if ($match['score'] < $bestScore) break;
            $match['url'] = $validSite ? $site . ($prefix !== '' ? '/' . $prefix : '') . $match['path'] : null;
            unset($match['score'], $match['path']);
            $results[] = $match;
        }
        return [
            'success' => true,
            'message' => $results ? '已找到可访问的设置入口' : '未找到可访问的设置入口，请补充具体设置项或联系店铺管理员核对权限。',
            'data' => ['pages' => $results],
        ];
    }

    /** 裁剪敏感字段、嵌套数量及大文本，保留分页总数，避免模型读取密钥和卡密。 */
    public function sanitize($data, int $depth = 0)
    {
        if ($depth > 8) return '[内容层级已省略]';
        if (!is_array($data)) return is_string($data) ? mb_substr(strip_tags($data), 0, 1200) : $data;
        $priority = [];
        foreach (['id', 'product_id', 'order_id', 'refund_order_id', 'coupon_id', 'uid', 'count', 'list', 'store_name', 'order_sn', 'title', 'nickname', 'status', 'is_show', 'paid', 'level', 'remark', 'mer_mark', 'sort', 'stock', 'pay_price', 'delivery_id'] as $field) if (array_key_exists($field, $data)) $priority[$field] = $data[$field];
        $data = $priority + $data;
        $result = []; $count = 0;
        foreach ($data as $key => $value) {
            if (preg_match('/password|pwd|token|secret|api_key|cdkey|card_key|card_pwd|identity|id_card|idcard|certificate|bank_account|bank_card|financial_bank|financial_wechat|financial_alipay|sub_mchid/i', (string)$key)) continue;
            if (++$count > 40) { $result['_truncated'] = '内容已裁剪，请分页或查询详情'; break; }
            if (is_string($value) && preg_match('/phone|mobile|tel$/i', (string)$key)) $value = preg_replace('/(\d{3})\d{4}(\d{4})/', '$1****$2', $value);
            if (is_string($value) && preg_match('/address|user_address/i', (string)$key)) $value = '[地址已隐藏]';
            $result[$key] = $this->sanitize($value, $depth + 1);
        }
        return $result;
    }

    /** 写操作预览必须先读取归属当前店铺的对象。 */
    public function preview(array $tool, array $arguments, array $context): array
    {
        $key = isset($arguments['uid']) ? 'uid' : 'id';
        return $this->execute($tool['preview'], [$key => $arguments[$key]], $context);
    }
}
