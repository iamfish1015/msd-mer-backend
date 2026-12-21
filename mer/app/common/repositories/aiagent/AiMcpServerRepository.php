<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------


namespace app\common\repositories\aiagent;


use app\common\dao\aiagent\AiMcpServerDao;
use app\common\dao\aiagent\AiMcpToolPolicyDao;
use app\common\repositories\BaseRepository;
use think\facade\Db;
use Throwable;

/**
 * 商户 MCP 服务与工具策略
 *
 * Class AiMcpServerRepository
 * @package app\common\repositories\aiagent
 */
class AiMcpServerRepository extends BaseRepository
{

    public function __construct(AiMcpServerDao $dao, AiMcpToolPolicyDao $policyDao)
    {
        $this->dao = $dao;
        $this->policyDao = $policyDao;
    }

    /**
     * @var AiMcpToolPolicyDao
     */
    protected $policyDao;

    /**
     * 服务列表；系统内置 MCP 作为固定只读项排在最前。
     */
    public function list(int $merId): array
    {
        $builtin = [];
        foreach ($this->builtinServers() as $server) {
            $builtin[] = [
                'id' => $server['id'], 'mer_id' => $merId, 'server_type' => 'builtin',
                'name' => $server['name'], 'server_key' => $server['server_key'], 'url' => '', 'api_key' => '',
                'headers' => '{}', 'timeout' => $server['timeout'], 'description' => $server['description'],
                'status' => 1, 'tools_sync_time' => 0, 'create_time' => 0, 'update_time' => 0, 'is_del' => 0,
                'tools' => json_encode(array_map(static function (array $tool): array {
                    return ['name' => $tool['name'], 'title' => $tool['title'], 'action' => 'read', 'description' => $tool['description']];
                }, $server['tools']), JSON_UNESCAPED_UNICODE),
            ];
        }
        return array_merge($builtin, $this->dao->listMer($merId));
    }

    /** 系统内置 MCP 定义；配置不完整的项直接跳过。 */
    private function builtinServers(): array
    {
        $servers = [];
        foreach (config('ai_builtin_mcp', []) as $key => $server) {
            if (!is_array($server) || empty($server['url']) || empty($server['tools'])) continue;
            $serverKey = (string)($server['server_key'] ?? $key);
            if (!preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $serverKey)) continue;
            $tools = [];
            foreach ((array)$server['tools'] as $tool) {
                if (!is_array($tool) || empty($tool['name']) || empty($tool['alias'])) continue;
                if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/', (string)$tool['alias'])) continue;
                $tools[] = [
                    'name' => (string)$tool['name'], 'alias' => (string)$tool['alias'],
                    'title' => (string)($tool['title'] ?? $tool['name']), 'description' => (string)($tool['description'] ?? ''),
                    'inputSchema' => is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : ['type' => 'object', 'properties' => new \stdClass()],
                ];
            }
            if (!$tools) continue;
            $servers[$serverKey] = [
                'id' => 'builtin:' . $serverKey, 'server_key' => $serverKey,
                'name' => (string)($server['name'] ?? $serverKey), 'url' => (string)$server['url'],
                'headers' => json_encode(is_array($server['headers'] ?? null) ? $server['headers'] : [], JSON_UNESCAPED_UNICODE),
                'api_key' => (string)($server['api_key'] ?? ''), 'timeout' => max(3, min(120, (int)($server['timeout'] ?? 20))),
                'description' => (string)($server['description'] ?? ''), 'tools' => $tools,
            ];
        }
        return $servers;
    }

    /** 按标识取内置服务，供工具调用使用。 */
    private function builtinServer(string $serverKey): array
    {
        $servers = $this->builtinServers();
        if (!isset($servers[$serverKey])) throw new \RuntimeException('系统内置 MCP 服务不存在');
        return $servers[$serverKey];
    }

    /**
     * 保存 MCP 服务（id 为 0 时新建）。
     * @return int 服务 ID
     * @throws Throwable
     */
    public function save(int $merId, int $id, array $data): int
    {
        $row = ['name' => (string)$data['name'], 'server_key' => (string)$data['server_key'], 'url' => (string)$data['url'],
            'api_key' => (string)($data['api_key'] ?? ''), 'headers' => (string)$data['headers'], 'timeout' => (int)$data['timeout'],
            'description' => (string)($data['description'] ?? ''), 'status' => (int)$data['status'], 'update_time' => time()];
        if ($id) {
            if (!$this->dao->findMer($id, $merId)) throw new \RuntimeException('MCP 服务不存在或无权访问');
            $this->dao->updateData($id, $merId, $row);
            return $id;
        }
        $row += ['mer_id' => $merId, 'server_type' => 'remote', 'is_del' => 0, 'create_time' => time()];
        return $this->dao->insertData($row);
    }

    /**
     * 按 mcpServers 配置 JSON 保存服务：一个配置对应一个服务，
     * 标识创建后不可修改，api_key 传 __KEEP__ 时保留原值。
     * @return int 服务 ID
     * @throws Throwable
     */
    public function saveFromConfig(int $merId, int $id, string $configJson): int
    {
        $config = json_decode($configJson, true);
        $servers = is_array($config) ? ($config['mcpServers'] ?? null) : null;
        if (!is_array($servers) || count($servers) !== 1) throw new \RuntimeException('配置需包含一个 mcpServers 服务');
        $key = (string)array_key_first($servers);
        $item = $servers[$key];
        if (!preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $key) || !is_array($item)) throw new \RuntimeException('MCP 服务标识或配置无效');
        $url = trim((string)($item['url'] ?? ''));
        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null || parse_url($url, PHP_URL_FRAGMENT) !== null) throw new \RuntimeException('MCP 服务地址无效');
        $old = $id ? $this->server($id, $merId) : null;
        if ($old && $key !== $old['server_key']) throw new \RuntimeException('MCP 服务标识创建后不能修改');
        $apiKey = trim((string)($item['api_key'] ?? ''));
        if ($old && ($apiKey === '' || $apiKey === '__KEEP__')) $apiKey = (string)$old['api_key'];
        $now = time();
        $row = [
            'mer_id' => $merId, 'server_type' => 'remote', 'name' => trim((string)($item['name'] ?? $key)),
            'server_key' => $key, 'url' => $url, 'api_key' => $apiKey,
            'headers' => json_encode(is_array($item['headers'] ?? null) ? $item['headers'] : [], JSON_UNESCAPED_UNICODE),
            'timeout' => max(3, min(120, (int)($item['timeout'] ?? 15))), 'description' => mb_substr(trim((string)($item['description'] ?? '')), 0, 500),
            'status' => empty($item['disabled']) ? 1 : 0, 'update_time' => $now,
        ];
        if ($old) {
            $this->dao->updateData($id, $merId, $row);
            return $id;
        }
        $row['create_time'] = $now;
        $row['is_del'] = 0;
        return $this->dao->insertData($row);
    }

    /**
     * 删除服务（软删除）。
     */
    public function delete(int $id, int $merId): void
    {
        if (!$this->dao->findMer($id, $merId)) throw new \RuntimeException('MCP 服务不存在或无权访问');
        $this->dao->updateData($id, $merId, ['is_del' => 1, 'status' => 0, 'update_time' => time()]);
    }

    /**
     * 启停服务。
     */
    public function status(int $id, int $merId, int $status): void
    {
        if (!$this->dao->findMer($id, $merId)) throw new \RuntimeException('MCP 服务不存在或无权访问');
        $this->dao->updateData($id, $merId, ['status' => $status === 1 ? 1 : 0, 'update_time' => time()]);
    }

    /**
     * 连通性测试：返回是否成功与工具数量。
     */
    public function test(int $id, int $merId): array
    {
        try {
            $tools = $this->fetchTools($this->server($id, $merId), $merId);
            return ['ok' => true, 'message' => '连接成功', 'count' => count($tools)];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * 同步服务工具清单，并为新工具补默认策略。
     * @return array
     * @throws Throwable
     */
    public function sync(int $id, int $merId): array
    {
        $started = microtime(true);
        $server = $this->server($id, $merId);
        try {
            $fetchStarted = microtime(true);
            $tools = $this->fetchTools($server, $merId);
            $fetchMs = (int)round((microtime(true) - $fetchStarted) * 1000);
            // 同名工具只保存一份，避免远端重复项导致唯一键冲突。
            $toolMap = [];
            foreach ($tools as $tool) $toolMap[(string)$tool['name']] = $tool;
            $tools = array_values($toolMap);
            $persistStarted = microtime(true);
            $changes = Db::transaction(function () use ($id, $merId, $tools) {
                $now = time();
                // 先更新服务行以串行化同一服务的同步，再锁定并一次读取当前策略。
                $this->dao->updateData($id, $merId, ['tools' => json_encode($tools, JSON_UNESCAPED_UNICODE), 'tools_sync_time' => $now, 'update_time' => $now]);
                $policies = [];
                foreach ($this->policyDao->listByServer($merId, $id, true) as $policy) $policies[$policy['tool_name']] = $policy;
                $new = []; $changed = [];
                foreach ($tools as $tool) {
                    $policy = $policies[(string)$tool['name']] ?? null;
                    $hash = hash('sha256', json_encode($tool['inputSchema']));
                    if (!$policy) {
                        $new[] = ['mer_id' => $merId, 'server_id' => $id, 'tool_name' => (string)$tool['name'], 'schema_hash' => $hash, 'policy_status' => 'pending_review', 'risk_level' => 'unclassified', 'create_time' => $now, 'update_time' => $now];
                    } elseif (!hash_equals((string)$policy['schema_hash'], $hash)) {
                        $changed[(int)$policy['id']] = $hash;
                    }
                }
                $this->policyDao->insertBatch($new);
                $this->policyDao->resetSchemas($merId, $id, $changed, $now);
                return ['added' => count($new), 'changed' => count($changed), 'unchanged' => count($tools) - count($new) - count($changed)];
            });
            $timings = ['fetch_ms' => $fetchMs, 'persist_ms' => (int)round((microtime(true) - $persistStarted) * 1000), 'total_ms' => (int)round((microtime(true) - $started) * 1000)];
            \think\facade\Log::info('MCP tools sync: ' . json_encode(['mer_id' => $merId, 'server_id' => $id, 'count' => count($tools), 'changes' => $changes, 'timings' => $timings]));
            return ['count' => count($tools), 'tools' => $tools, 'changes' => $changes, 'timings' => $timings];
        } catch (Throwable $e) {
            throw new \RuntimeException('同步 MCP 工具失败：' . $e->getMessage());
        }
    }

    /**
     * 服务的逐工具策略。
     */
    public function toolPolicies(int $id, int $merId): array
    {
        $this->server($id, $merId);
        return $this->policyDao->listByServer($merId, $id);
    }

    /**
     * 保存逐工具策略。
     */
    public function saveToolPolicies(int $id, int $merId, array $policies): void
    {
        $this->server($id, $merId);
        Db::transaction(function () use ($id, $merId, $policies) {
            foreach ($policies as $policy) {
                if (!is_array($policy) || empty($policy['tool_name'])) continue;
                $this->policyDao->updateReviewed($merId, $id, (string)$policy['tool_name'], (string)($policy['expected_schema_hash'] ?? ''), (int)($policy['expected_policy_version'] ?? 0), [
                    'policy_status' => in_array(($policy['policy_status'] ?? ''), ['active', 'disabled', 'pending_review'], true) ? $policy['policy_status'] : 'pending_review',
                    'risk_level' => in_array(($policy['risk_level'] ?? ''), ['unclassified', 'read', 'execute', 'delivery'], true) ? $policy['risk_level'] : 'unclassified',
                    'allow_interactive' => !empty($policy['allow_interactive']) ? 1 : 0, 'allow_unattended' => !empty($policy['allow_unattended']) ? 1 : 0,
                    'target_constraints' => json_encode($policy['target_constraints'] ?? new \stdClass(), JSON_UNESCAPED_UNICODE), 'update_time' => time(),
                ]);
            }
        });
    }

    /**
     * 按商户查找服务；不存在时抛出。
     */
    public function server(int $id, int $merId): array
    {
        $row = $this->dao->findMer($id, $merId);
        if (!$row) throw new \RuntimeException('MCP 服务不存在或无权访问');
        return $row;
    }

    /**
     * 通过 MCP JSON-RPC 拉取远端工具清单（内网地址禁止访问）。
     */
    public function fetchTools(array $server, int $merId): array
    {
        $result = $this->request($server, $merId, 'tools/list');
        return array_values(array_filter(array_map(static function ($tool) {
            if (!is_array($tool) || empty($tool['name'])) return null;
            $title = (string)($tool['title'] ?? ($tool['annotations']['title'] ?? ($tool['_meta']['title'] ?? '')));
            return ['name' => (string)$tool['name'], 'title' => $title, 'description' => (string)($tool['description'] ?? ''), 'inputSchema' => is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : ['type' => 'object', 'properties' => new \stdClass()], 'outputSchema' => is_array($tool['outputSchema'] ?? null) ? $tool['outputSchema'] : ['type' => 'object', 'properties' => new \stdClass()]];
        }, (array)($result['tools'] ?? []))));
    }

    /** 对话可用的远程只读工具；不参与无人值守任务或外部账号网关。 */
    public function interactiveTools(int $merId, int $adminId): array
    {
        $business = app()->make(AiBusinessToolRepository::class);
        [$admin, $merchant] = $business->actor($merId, $adminId);
        $menus = app()->make(\app\common\repositories\system\auth\MenuRepository::class);
        $hasInterfaceRule = $menus->routeExists('merchantAiMcpServerRead', 1);
        $legacyPageAllowed = !$hasInterfaceRule && $this->hasServicePageAccess($merId, $admin, $merchant, $menus);
        $catalog = [];
        // 系统内置 MCP 固定只读，随版本提供，不读取商户数据库中的策略。
        foreach ($this->builtinServers() as $serverKey => $server) {
            foreach ($server['tools'] as $tool) {
                $catalog[] = ['name' => $tool['alias'], 'title' => $server['name'] . ' · ' . $tool['title'],
                    'group' => 'helpdocs', 'group_title' => '帮助文档', 'action' => 'read', 'source' => 'builtin_mcp',
                    'builtin_server' => $serverKey, 'remote_name' => $tool['name'],
                    'description' => '【系统内置 ' . $server['name'] . '】' . $tool['description'] . '。只读查询官方帮助文档，回答需注明文档来源和版本。',
                    'inputSchema' => $tool['inputSchema']];
            }
        }
        foreach ($this->dao->listMer($merId) as $server) {
            if ((int)$server['status'] !== 1 || ($server['server_type'] ?? 'remote') !== 'remote') continue;
            $id = (int)$server['id'];
            if ($hasInterfaceRule ? !$business->allowed('merchantAiMcpServerRead', ['id' => $id], $merId, $adminId) : !$legacyPageAllowed) continue;
            $policies = [];
            foreach ($this->policyDao->listByServer($merId, $id) as $policy) $policies[$policy['tool_name']] = $policy;
            foreach (json_decode((string)($server['tools'] ?? '[]'), true) ?: [] as $tool) {
                $name = (string)($tool['name'] ?? '');
                $policy = $policies[$name] ?? [];
                if (($policy['policy_status'] ?? '') !== 'active' || ($policy['risk_level'] ?? '') !== 'read' || empty($policy['allow_interactive'])) continue;
                // 未接入目标约束解释器，存在额外限制时拒绝开放，不能忽略后放行。
                if (!empty(json_decode((string)($policy['target_constraints'] ?? '{}'), true))) continue;
                $schema = $tool['inputSchema'] ?? [];
                if (($schema['type'] ?? '') !== 'object' || !hash_equals((string)($policy['schema_hash'] ?? ''), hash('sha256', json_encode($schema)))) continue;
                $alias = 'mcp_' . $id . '_' . substr(hash('sha256', $name), 0, 16);
                $module = substr(preg_replace('/[^A-Za-z0-9_-]/', '_', explode('_', $name)[0]), 0, 24);
                if (empty($schema['properties'])) $schema['properties'] = new \stdClass();
                $catalog[] = ['name' => $alias, 'title' => $server['name'] . ' · ' . ($tool['title'] ?: $name),
                    'group' => 'mcp_' . $id . '_' . $module, 'group_title' => $server['name'] . ' · ' . $module, 'action' => 'read', 'source' => 'remote',
                    'server_id' => $id, 'remote_name' => $name, 'description' => '【外部服务 ' . $server['name'] . '】' . ($tool['description'] ?? '') . '。只读查询，数据范围由该服务的接入凭证及其业务权限决定。',
                    'inputSchema' => $schema];
            }
        }
        return $catalog;
    }

    /** 兼容旧版仅分配页面菜单的授权数据；已有接口权限节点时不使用此回退。 */
    private function hasServicePageAccess(int $merId, $admin, $merchant, $menus): bool
    {
        if (!$admin->level && !$merchant->type_id) return true;
        $typeIds = $merchant->type_id ? array_keys($menus->merchantTypeByOptions($merchant->type_id, true)) : [];
        $ids = $admin->level ? app()->make(\app\common\repositories\system\auth\RoleRepository::class)->idsByRules($merId, $admin->roles) : $typeIds;
        if ($admin->level && $merchant->type_id) $ids = array_intersect($ids, $typeIds);
        $nodes = $menus->getValidMenuList(1, 0);
        $parents = array_column($nodes, 'pid');
        foreach ($nodes as $node) {
            // MCP中心与服务页面可能共用路由，只认实际获授权的叶子页面，不能以目录权限代替。
            if ($node['path'] === '/aiagent/mcp' && in_array($node['id'], $ids) && !in_array($node['id'], $parents)) return true;
        }
        return false;
    }

    /** 调用前重读角色和策略；模型只能选择目录内工具，不能指定 URL、凭证或服务身份。 */
    public function callInteractive(string $name, array $arguments, int $merId, int $adminId, int $timeout = 30): array
    {
        $selected = null;
        foreach ($this->interactiveTools($merId, $adminId) as $tool) if ($tool['name'] === $name) { $selected = $tool; break; }
        if (!$selected) throw new \RuntimeException('外部工具已停用、未审核或当前角色无权使用');
        if (strlen(json_encode($arguments, JSON_UNESCAPED_UNICODE)) > 32768) throw new \RuntimeException('工具参数过大，请缩小查询范围');
        $this->validateRemoteArguments($selected['inputSchema'], $arguments);
        if (($selected['source'] ?? '') === 'builtin_mcp') {
            $server = $this->builtinServer((string)$selected['builtin_server']);
            $result = $this->request($server, $merId, 'tools/call', ['name' => $selected['remote_name'], 'arguments' => (object)$arguments], $timeout);
            return ['success' => empty($result['isError']), 'source' => $selected['group_title'], 'data' => $result];
        }
        $result = $this->request($this->server($selected['server_id'], $merId), $merId, 'tools/call', ['name' => $selected['remote_name'], 'arguments' => (object)$arguments], $timeout);
        return ['success' => empty($result['isError']), 'source' => $selected['group_title'], 'data' => $result];
    }

    /** 对同步的参数结构进行服务端校验，不允许通过额外字段扩展工具能力。 */
    private function validateRemoteArguments(array $schema, $value, int $depth = 0): void
    {
        if ($depth > 16) throw new \RuntimeException('工具参数嵌套过深');
        $type = $schema['type'] ?? null;
        $types = is_array($type) ? $type : [$type];
        $matches = ['object' => is_array($value) && (!$value || array_keys($value) !== range(0, count($value) - 1)),
            'array' => is_array($value) && (!$value || array_keys($value) === range(0, count($value) - 1)),
            'string' => is_string($value), 'integer' => is_int($value), 'number' => is_int($value) || is_float($value), 'boolean' => is_bool($value), 'null' => $value === null];
        if ($type !== null && !array_filter($types, static function ($t) use ($matches) { return $matches[$t] ?? false; })) throw new \RuntimeException('工具参数类型不符合要求');
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) throw new \RuntimeException('工具参数不在允许的选项中');
        if (in_array('object', $types, true) && is_array($value)) {
            foreach ($schema['required'] ?? [] as $key) if (!array_key_exists($key, $value)) throw new \RuntimeException('缺少工具参数：' . $key);
            $properties = (array)($schema['properties'] ?? []);
            foreach ($value as $key => $item) {
                if (!isset($properties[$key])) throw new \RuntimeException('工具不接受参数：' . $key);
                $this->validateRemoteArguments($properties[$key], $item, $depth + 1);
            }
        }
        if (in_array('array', $types, true) && is_array($value)) {
            if (count($value) > min(1000, (int)($schema['maxItems'] ?? 1000)) || count($value) < (int)($schema['minItems'] ?? 0)) throw new \RuntimeException('工具参数数组长度不符合要求');
            foreach ($value as $item) $this->validateRemoteArguments($schema['items'] ?? [], $item, $depth + 1);
        }
        if (is_string($value) && (mb_strlen($value) > min(10000, (int)($schema['maxLength'] ?? 10000)) || mb_strlen($value) < (int)($schema['minLength'] ?? 0))) throw new \RuntimeException('工具参数文字长度不符合要求');
        if ((is_int($value) || is_float($value)) && ((isset($schema['minimum']) && $value < $schema['minimum']) || (isset($schema['maximum']) && $value > $schema['maximum']))) throw new \RuntimeException('工具参数数值超出范围');
    }

    /** 列表与调用共用 Streamable HTTP 会话，固定 DNS、验证 TLS、禁止重定向并限制响应大小。 */
    private function request(array $server, int $merId, string $method, array $params = [], int $timeout = 120): array
    {
        $url = trim((string)$server['url']);
        $network = app()->make(AiAgentSettingsRepository::class)->resolveOutbound($merId, $url, 'mcp');
        $headers = ['Content-Type: application/json', 'Accept: application/json, text/event-stream'];
        foreach (json_decode((string)$server['headers'], true) ?: [] as $key => $value) {
            if (preg_match('/^[A-Za-z0-9-]+$/', (string)$key) && !preg_match('/[\x00-\x1f\x7f]/', (string)$value)) $headers[] = $key . ': ' . $value;
        }
        if (!empty($server['api_key'])) {
            if (preg_match('/[\x00-\x1f\x7f]/', (string)$server['api_key'])) throw new \RuntimeException('MCP API Key 格式无效');
            $headers[] = 'X-Mcp-Key: ' . $server['api_key'];
        }
        $sessionId = ''; $version = '2024-11-05'; $rpcId = 0;
        $deadline = microtime(true) + max(1, min(120, $timeout, (int)$server['timeout']));
        $rpc = function (string $action, array $arguments) use ($url, $headers, $network, $deadline, &$sessionId, &$version, &$rpcId) {
            $remaining = (int)ceil($deadline - microtime(true));
            if ($remaining < 1) throw new \RuntimeException('MCP 请求超时，请缩小查询范围');
            $requestHeaders = $headers;
            if ($sessionId !== '') $requestHeaders[] = 'MCP-Session-Id: ' . $sessionId;
            $requestHeaders[] = 'MCP-Protocol-Version: ' . $version;
            $id = ++$rpcId;
            $body = json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $action, 'params' => $arguments ?: new \stdClass()], JSON_UNESCAPED_SLASHES);
            $response = ''; $oversized = false;
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $requestHeaders,
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => min(5, $remaining), CURLOPT_TIMEOUT => $remaining,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_RESOLVE => $network['resolve'], CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$oversized): int {
                    if (strlen($response) + strlen($chunk) > 2097152) { $oversized = true; return 0; }
                    $response .= $chunk; return strlen($chunk);
                }, CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$sessionId): int {
                    if (stripos($line, 'MCP-Session-Id:') === 0) {
                        $candidate = trim(substr($line, strlen('MCP-Session-Id:')));
                        if (preg_match('/^[\x21-\x7e]{1,256}$/', $candidate)) $sessionId = $candidate;
                    }
                    return strlen($line);
                }]);
            $ok = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $timedOut = curl_errno($ch) === CURLE_OPERATION_TIMEDOUT; curl_close($ch);
            if ($oversized) throw new \RuntimeException('MCP 响应过大，请分页或缩小查询范围');
            if ($ok === false || $status < 200 || $status >= 300) throw new \RuntimeException($timedOut ? 'MCP 请求超时' : 'MCP 请求失败（HTTP ' . $status . '）');
            $decoded = json_decode($response, true);
            if (!is_array($decoded)) {
                foreach (preg_split('/\r?\n\r?\n/', $response) as $event) {
                    $lines = [];
                    foreach (preg_split('/\r?\n/', $event) as $line) if (strpos($line, 'data:') === 0) $lines[] = ltrim(substr($line, 5));
                    $candidate = json_decode(implode("\n", $lines), true);
                    if (is_array($candidate) && ($candidate['id'] ?? null) === $id) { $decoded = $candidate; break; }
                }
            }
            if (!is_array($decoded) || ($decoded['id'] ?? null) !== $id || isset($decoded['error']) || !is_array($decoded['result'] ?? null)) throw new \RuntimeException('MCP 返回错误或无效响应，请检查服务端权限与配置');
            return $decoded['result'];
        };
        $init = $rpc('initialize', ['protocolVersion' => $version, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'crmeb-merchant', 'version' => '1.0']]);
        if (in_array($init['protocolVersion'] ?? '', ['2024-11-05', '2025-03-26', '2025-06-18'], true)) $version = $init['protocolVersion'];
        // 保持对陀螺匠等不接受 initialized 通知的网关兼容。
        return $rpc($method, $params);
    }

    /**
     * 商户启用的 MCP 服务与工具策略（任务选项等聚合使用）。
     */
    public function enabledServersWithPolicies(int $merId): array
    {
        return ['servers' => $this->dao->listEnabled($merId), 'policies' => $this->policyDao->listMer($merId)];
    }

    /**
     * 任务可选的工具目录：启用服务的远端工具合并策略信息。
     */
    public function taskTools(int $merId): array
    {
        $servers = $this->dao->listEnabled($merId);
        $policyMap = [];
        foreach ($this->policyDao->listMer($merId) as $policy) $policyMap[(int)$policy['server_id'] . ':' . $policy['tool_name']] = $policy;
        $tools = [];
        foreach ($servers as $server) {
            $items = json_decode((string)($server['tools'] ?? '[]'), true) ?: [];
            foreach ($items as $item) {
                $name = (string)($item['name'] ?? $item['tool_name'] ?? '');
                if ($name === '') continue;
                $policy = $policyMap[(int)$server['id'] . ':' . $name] ?? [];
                $tools[] = ['tool_name' => $name, 'title' => (string)($item['title'] ?? $item['name'] ?? $name), 'name' => (string)($item['title'] ?? $item['name'] ?? $name), 'description' => (string)($item['description'] ?? ''), 'server_id' => (int)$server['id'], 'server_name' => $server['name'], 'policy_version' => (int)($policy['policy_version'] ?? 1), 'risk_level' => (string)($policy['risk_level'] ?? 'unclassified'), 'allow_unattended' => (int)($policy['allow_unattended'] ?? 0), 'policy_status' => (string)($policy['policy_status'] ?? 'pending_review')];
            }
        }
        return $tools;
    }
}
