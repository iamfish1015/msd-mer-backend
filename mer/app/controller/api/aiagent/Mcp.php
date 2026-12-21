<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
namespace app\controller\api\aiagent;

use crmeb\basic\BaseController;
use app\common\repositories\aiagent\AiMcpGatewayRepository;
use think\Response;
use Throwable;

/** 无浏览器会话的 MCP HTTP JSON-RPC 端点；每个请求均使用独立接入密钥。 */
class Mcp extends BaseController
{
    public function handle(AiMcpGatewayRepository $gateway)
    {
        $id = null; $account = null; $acquired = false; $method = ''; $tool = ''; $status = 'failed'; $error = '';
        $requestId = bin2hex(random_bytes(16)); $started = microtime(true);
        try {
            $origin = (string)$this->request->header('origin', '');
            $allowed = [rtrim((string)systemConfig('site_url', ''), '/')];
            if (app()->isDebug()) $allowed = array_merge($allowed, ['http://localhost:9528', 'http://127.0.0.1:9528', 'http://localhost:8324', 'http://127.0.0.1:8324']);
            if ($origin !== '' && !in_array($origin, $allowed, true)) throw new \RuntimeException('不允许此来源访问 MCP', 403);
            $key = trim((string)$this->request->header('x-mcp-key', ''));
            if ($key === '' && preg_match('/^Bearer\s+(\S+)$/i', (string)$this->request->header('authorization', ''), $match)) $key = $match[1];
            $account = $gateway->authenticate($key);
            if (strtoupper($this->request->method()) !== 'POST') return Response::create('', 'html', 405)->header(['Allow' => 'POST', 'Cache-Control' => 'no-store']);
            if (stripos((string)$this->request->header('content-type', ''), 'application/json') !== 0) throw new \RuntimeException('请求须使用 application/json', 415);
            $body = (string)$this->request->getContent();
            if (strlen($body) > 65536) throw new \RuntimeException('请求内容过大', 413);
            $payload = json_decode($body, true);
            if (!is_array($payload) || ($payload['jsonrpc'] ?? '') !== '2.0' || !is_string($payload['method'] ?? null)) throw new \RuntimeException('无效的 JSON-RPC 请求，不支持批量请求', -32600);
            if (array_key_exists('id', $payload) && !is_string($payload['id']) && !is_int($payload['id']) && $payload['id'] !== null) throw new \RuntimeException('请求编号无效', -32600);
            $id = $payload['id'] ?? null; $method = $payload['method'];
            $params = $payload['params'] ?? [];
            if (!is_array($params) || ($params && array_keys($params) === range(0, count($params) - 1))) throw new \RuntimeException('params 必须是对象', -32602);
            $gateway->acquire($account, $requestId); $acquired = true;
            if (!array_key_exists('id', $payload)) {
                if (strpos($method, 'notifications/') !== 0) throw new \RuntimeException('请求缺少 id', -32600);
                $status = 'success';
                return Response::create('', 'html', 202)->header(['Cache-Control' => 'no-store']);
            }
            $tool = $method === 'tools/call' ? (string)($params['name'] ?? '') : '';
            if ($tool !== '' && !preg_match('/^[A-Za-z0-9_.-]{1,160}$/D', $tool)) throw new \RuntimeException('工具名称无效', -32602);
            $result = $gateway->dispatch($account, $method, $params);
            $status = !empty($result['isError']) ? 'failed' : 'success'; $error = $status === 'failed' ? 'TOOL_FAILED' : '';
            return Response::create(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result ?: new \stdClass()], 'json')->header(['Cache-Control' => 'no-store']);
        } catch (Throwable $e) {
            $code = (int)$e->getCode(); $http = in_array($code, [401, 403, 405, 413, 415, 429, 503], true) ? $code : 200;
            $rpcCode = in_array($code, [-32600, -32601, -32602], true) ? $code : -32000;
            $status = in_array($http, [401, 403, 429], true) ? 'denied' : 'failed'; $error = $http !== 200 ? 'HTTP_' . $http : 'RPC_' . abs($rpcCode);
            $message = preg_match('/SQLSTATE|Stack trace|SELECT\s|INSERT\s|UPDATE\s|DELETE\s/i', $e->getMessage()) ? 'MCP 服务暂时不可用' : mb_substr($e->getMessage(), 0, 200);
            return Response::create(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $rpcCode, 'message' => $message]], 'json', $http)->header(['Cache-Control' => 'no-store']);
        } finally {
            if ($account) {
                if ($acquired) { try { $gateway->release($account, $requestId); } catch (Throwable $e) { \think\facade\Log::error('MCP 并发租约释放失败'); } }
                try { $gateway->audit($account, $requestId, $method, $tool, $status, $error, (int)round((microtime(true) - $started) * 1000)); }
                catch (Throwable $e) { \think\facade\Log::error('MCP 调用审计保存失败'); }
            }
        }
    }
}
