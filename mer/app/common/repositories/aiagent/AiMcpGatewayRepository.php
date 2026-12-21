<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
namespace app\common\repositories\aiagent;

use app\common\dao\aiagent\AiAgentMcpAccountDao;
use app\common\dao\aiagent\AiAgentMcpCallLogDao;
use app\common\dao\aiagent\AiAgentMcpIdentityToolDao;
use app\common\dao\aiagent\AiMcpServerDao;
use think\facade\Cache;
use Throwable;

/** 对外只读 MCP 边界：独立密钥认证、身份与创建者当前权限交集、限流及审计。 */
class AiMcpGatewayRepository
{
    public function authenticate(string $key): array
    {
        if (!preg_match('/^mcp_[a-f0-9]{64}$/D', $key)) throw new \RuntimeException('MCP 接入密钥无效', 401);
        $row = app()->make(AiAgentMcpAccountDao::class)->findByKeyHash(hash('sha256', $key));
        if (!$row || (int)$row['status'] !== 1 || (int)($row['owner_admin_id'] ?? 0) <= 0) throw new \RuntimeException('MCP 账号已停用、密钥已失效或旧账号尚未轮换密钥', 401);
        $access = app()->make(AiMcpAccessRepository::class);
        if (!$access->gatewayState((int)$row['mer_id'])['enabled'] || !app()->make(AiAgentWorkbenchRepository::class)->isEnabled((int)$row['mer_id'], 'mcp')) throw new \RuntimeException('MCP 网关已关闭', 403);
        $identity = $access->identity((int)$row['identity_id'], (int)$row['mer_id']);
        if ((int)$identity['status'] !== 1) throw new \RuntimeException('MCP 身份已停用', 403);
        app()->make(AiBusinessToolRepository::class)->actor((int)$row['mer_id'], (int)$row['owner_admin_id']);
        return $row;
    }

    /** 每次发现/执行读取最新授权，不将浏览器登录身份传给外部调用方。 */
    public function tools(array $account): array
    {
        $merId = (int)$account['mer_id']; $adminId = (int)$account['owner_admin_id'];
        $allowed = app()->make(AiAgentMcpIdentityToolDao::class)->toolMap($merId, [(int)$account['identity_id']])[(int)$account['identity_id']] ?? [];
        $allowed = array_fill_keys($allowed, true); $tools = [];
        foreach (app()->make(AiBusinessToolRepository::class)->catalog($merId, $adminId, true) as $tool) {
            $name = 'builtin.' . $tool['name'];
            if (isset($allowed[$name])) $tools[$name] = $tool + ['source' => 'builtin'];
        }
        // 不转发未经审核的外部工具；远端只读策略、目标约束与创建者服务权限均由既有目录校验。
        if (array_filter(array_keys($allowed), static fn($name) => strpos($name, 'builtin.') !== 0)) {
            $servers = [];
            foreach (app()->make(AiMcpServerDao::class)->listMer($merId) as $server) $servers[(int)$server['id']] = (string)$server['server_key'];
            foreach (app()->make(AiMcpServerRepository::class)->interactiveTools($merId, $adminId) as $tool) {
                // 系统内置 MCP 仅面向 AI 对话，不对外部接入账号授权
                if (($tool['source'] ?? '') !== 'remote') continue;
                $name = ($servers[$tool['server_id']] ?? '') . '.' . $tool['remote_name'];
                if (isset($allowed[$name])) $tools[$name] = $tool;
            }
        }
        return $tools;
    }

    public function dispatch(array $account, string $method, array $params): array
    {
        if ($method === 'initialize') {
            $requested = (string)($params['protocolVersion'] ?? '');
            $version = in_array($requested, ['2024-11-05', '2025-03-26', '2025-06-18'], true) ? $requested : '2025-03-26';
            return ['protocolVersion' => $version, 'capabilities' => ['tools' => ['listChanged' => false]], 'serverInfo' => ['name' => 'CRMEB Merchant MCP', 'version' => '1.0.0'], 'instructions' => '仅可使用当前接入账号身份授权的只读工具，数据范围同时受账号创建者当前店铺与角色权限限制。不支持 SQL 或数据库写入。'];
        }
        if ($method === 'ping') return [];
        if (!in_array($method, ['tools/list', 'tools/call'], true)) throw new \RuntimeException('不支持的 MCP 方法', -32601);
        $tools = $this->tools($account);
        if ($method === 'tools/list') {
            $result = ['tools' => []];
            foreach ($tools as $name => $tool) {
                $schema = $tool['inputSchema'];
                if (empty($schema['properties'])) $schema['properties'] = new \stdClass();
                $result['tools'][] = ['name' => $name, 'title' => $tool['title'], 'description' => $tool['description'], 'inputSchema' => $schema, 'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false]];
            }
            return $result;
        }
        $name = (string)($params['name'] ?? '');
        if (!isset($tools[$name])) throw new \RuntimeException('工具未授权、已停用或不在当前账号权限内', -32602);
        $arguments = $params['arguments'] ?? [];
        if (!is_array($arguments) || ($arguments && array_keys($arguments) === range(0, count($arguments) - 1))) throw new \RuntimeException('工具参数必须是对象', -32602);
        $tool = $tools[$name];
        try {
            if ($tool['source'] === 'remote') {
                $result = app()->make(AiMcpServerRepository::class)->callInteractive($tool['name'], $arguments, (int)$account['mer_id'], (int)$account['owner_admin_id'], 60);
                return ['content' => [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]], 'isError' => empty($result['success'])];
            }
            $business = app()->make(AiBusinessToolRepository::class);
            $definition = $business->definition($tool['name']);
            if ($definition['action'] !== 'read') throw new \RuntimeException('MCP 接入只允许只读工具');
            if ($business->validate($definition, $arguments)) throw new \RuntimeException('缺少工具必填参数');
            [$admin] = $business->actor((int)$account['mer_id'], (int)$account['owner_admin_id']);
            $auth = app()->make(\crmeb\services\security\CoreAuthTokenService::class);
            $issued = $auth->createMerchantToken($admin); $token = (string)$issued['token'];
            try { $result = $business->execute($tool['name'], $arguments, ['mer_id' => (int)$account['mer_id'], 'admin_id' => (int)$account['owner_admin_id'], 'token' => $token]); }
            finally { $auth->clearToken($token); }
            return ['content' => [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]], 'isError' => false];
        } catch (Throwable $e) {
            $message = preg_match('/SQLSTATE|Stack trace|SELECT\s|INSERT\s|UPDATE\s|DELETE\s/i', $e->getMessage()) ? '工具调用失败，请查看服务日志' : mb_substr($e->getMessage(), 0, 200);
            return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
        }
    }

    /** 原子窗口限流和带租约的并发占位，进程异常退出不会永久占满。 */
    public function acquire(array $account, string $requestId): void
    {
        $base = 'mcp_gateway:' . (int)$account['id'] . ':';
        $script = <<<'LUA'
local count = redis.call('INCR', KEYS[1])
if count == 1 then redis.call('EXPIRE', KEYS[1], 65) end
if count > tonumber(ARGV[1]) then return 1 end
redis.call('ZREMRANGEBYSCORE', KEYS[2], '-inf', ARGV[3])
if redis.call('ZCARD', KEYS[2]) >= tonumber(ARGV[2]) then return 2 end
redis.call('ZADD', KEYS[2], tonumber(ARGV[3]) + 180, ARGV[4])
redis.call('EXPIRE', KEYS[2], 200)
return 0
LUA;
        $code = Cache::store('redis')->handler()->eval($script, [$base . 'rate:' . (int)floor(time() / 60), $base . 'active', (int)$account['rate_limit'], (int)$account['concurrency_limit'], time(), $requestId], 2);
        if ($code === false) throw new \RuntimeException('MCP 限流服务不可用', 503);
        if ((int)$code !== 0) throw new \RuntimeException((int)$code === 1 ? '请求频率超过账号限制，请稍后重试' : '同时执行的请求过多，请稍后重试', 429);
    }

    public function release(array $account, string $requestId): void
    {
        Cache::store('redis')->handler()->zRem('mcp_gateway:' . (int)$account['id'] . ':active', $requestId);
    }

    public function audit(array $account, string $requestId, string $method, string $tool, string $status, string $error, int $ms): void
    {
        app()->make(AiAgentMcpCallLogDao::class)->append(['mer_id' => (int)$account['mer_id'], 'request_id' => $requestId,
            'account_id' => (int)$account['id'], 'identity_id' => (int)$account['identity_id'], 'source' => 'account',
            'method' => in_array($method, ['initialize', 'ping', 'tools/list', 'tools/call', 'notifications/initialized'], true) ? $method : 'unknown',
            'tool_name' => mb_substr($tool, 0, 160), 'status' => $status, 'error_code' => $error,
            'duration_ms' => $ms, 'create_time' => time(), 'update_time' => time()]);
    }
}
