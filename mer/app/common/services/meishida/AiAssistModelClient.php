<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 审核助手：模型调用适配层（复用现有 AIOKK / DeepSeek 配置）
// | 边界：
// |   - 只复用现有 .env（AIOKK_*），不新增供应商/密钥；密钥只读环境变量，不落日志/不返回前端；
// |   - connect 3s / total 20s；仅网络错误/5xx/空响应重试 1 次；4xx/坏 JSON 不重试；
// |   - 返回统一结构（含 tokens/latency/fallback_reason），由 Service 做降级。
// | 支持注入 $cfg / $transport 以便 CLI 单测模拟无 key、超时、5xx、坏 JSON（生产不注入）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class AiAssistModelClient
{
    private $cfg;
    private $transport;

    public function __construct(?array $cfg = null, ?callable $transport = null)
    {
        $this->cfg = $cfg !== null ? $cfg : self::defaultConfig();
        $this->transport = $transport;
    }

    public static function defaultConfig(): array
    {
        return [
            'provider' => 'aiokk',
            'base_url' => rtrim((string)(env('AIOKK_BASE_URL', '') ?: 'https://api.deepseek.com'), '/'),
            'api_key' => (string)env('AIOKK_API_KEY', ''),
            'model' => (string)(env('AIOKK_MODEL', '') ?: 'deepseek-flash'),
            'connect_timeout' => 3,
            'timeout' => 20,
            // 2026-12-14 演练实测：deepseek-flash 在 1400 tokens 时 JSON 被截断（model_bad_json 降级），
            // 1800–2000 tokens 输出可完整闭合（完整约 1873 tokens / 7.1s）；取 2800 留余量，仍在 20s 超时内。
            'max_tokens' => 2800,
            'temperature' => 0.1,
        ];
    }

    public function configured(): bool
    {
        return trim((string)($this->cfg['api_key'] ?? '')) !== '';
    }

    public function provider(): string
    {
        return (string)($this->cfg['provider'] ?? 'aiokk');
    }

    public function model(): string
    {
        return (string)($this->cfg['model'] ?? 'deepseek-flash');
    }

    public function endpoint(): string
    {
        $base = rtrim((string)($this->cfg['base_url'] ?? 'https://api.deepseek.com'), '/');
        return (strpos($base, '/v1') !== false ? $base : $base . '/v1') . '/chat/completions';
    }

    /**
     * @return array{ok:bool,content:string,tokens_in:int,tokens_out:int,latency_ms:int,fallback_reason:string,http_code:int,attempts:int,error:string}
     */
    public function chat(array $messages): array
    {
        $t0 = microtime(true);
        $fail = function (string $reason, string $error = '', int $code = 0, int $attempts = 1, int $tin = 0, int $tout = 0) use ($t0): array {
            return [
                'ok' => false,
                'content' => '',
                'tokens_in' => $tin,
                'tokens_out' => $tout,
                'latency_ms' => (int)round((microtime(true) - $t0) * 1000),
                'fallback_reason' => $reason,
                'http_code' => $code,
                'attempts' => $attempts,
                'error' => mb_substr($error, 0, 240),
            ];
        };
        if (!$this->configured()) {
            return $fail('no_key', 'AIOKK_API_KEY 为空');
        }
        $payload = [
            'model' => $this->model(),
            'messages' => $messages,
            'temperature' => (float)($this->cfg['temperature'] ?? 0.1),
            'max_tokens' => (int)($this->cfg['max_tokens'] ?? 1400),
            'stream' => false,
        ];
        $attempts = 0;
        $lastError = '';
        while ($attempts < 2) {
            $attempts++;
            $res = $this->request($payload);
            $code = (int)($res['http_code'] ?? 0);
            $body = (string)($res['body'] ?? '');
            $err = (string)($res['error'] ?? '');
            if ($code === 0) {
                $isTimeout = (bool)preg_match('/timed?\s*out|timeout/i', $err);
                if ($isTimeout) {
                    return $fail('model_timeout', $err, 0, $attempts);
                }
                $lastError = $err !== '' ? $err : 'network error';
                if ($attempts < 2) {
                    usleep(300000);
                    continue;
                }
                return $fail('model_network_error', $lastError, 0, $attempts);
            }
            if ($code >= 500) {
                $lastError = 'HTTP ' . $code . ' ' . mb_substr($body, 0, 120);
                if ($attempts < 2) {
                    usleep(300000);
                    continue;
                }
                return $fail('model_http_5xx', $lastError, $code, $attempts);
            }
            if ($code === 401 || $code === 403) {
                return $fail('model_auth_error', 'HTTP ' . $code, $code, $attempts);
            }
            if ($code === 429) {
                return $fail('model_rate_limited', 'HTTP 429', $code, $attempts);
            }
            if ($code < 200 || $code >= 300) {
                return $fail('model_http_4xx', 'HTTP ' . $code, $code, $attempts);
            }
            $j = json_decode($body, true);
            if (!is_array($j)) {
                return $fail('model_bad_response', '响应非 JSON', $code, $attempts);
            }
            $content = (string)($j['choices'][0]['message']['content'] ?? '');
            $tin = (int)($j['usage']['prompt_tokens'] ?? 0);
            $tout = (int)($j['usage']['completion_tokens'] ?? 0);
            if (trim($content) === '') {
                $lastError = 'finish=' . (string)($j['choices'][0]['finish_reason'] ?? '');
                if ($attempts < 2) {
                    usleep(300000);
                    continue;
                }
                return $fail('model_empty', $lastError, $code, $attempts, $tin, $tout);
            }
            return [
                'ok' => true,
                'content' => $content,
                'tokens_in' => $tin,
                'tokens_out' => $tout,
                'latency_ms' => (int)round((microtime(true) - $t0) * 1000),
                'fallback_reason' => '',
                'http_code' => $code,
                'attempts' => $attempts,
                'error' => '',
            ];
        }
        return $fail('model_network_error', $lastError, 0, $attempts);
    }

    /** 单次 HTTP 请求（不重试） */
    private function request(array $payload): array
    {
        if ($this->transport !== null) {
            try {
                $res = ($this->transport)($payload, $this->cfg);
                if (is_array($res)) {
                    return [
                        'http_code' => (int)($res['http_code'] ?? 0),
                        'body' => (string)($res['body'] ?? ''),
                        'error' => (string)($res['error'] ?? ''),
                    ];
                }
                return ['http_code' => 0, 'body' => '', 'error' => 'transport invalid'];
            } catch (\Throwable $e) {
                $msg = $e->getMessage();
                return ['http_code' => 0, 'body' => '', 'error' => preg_match('/timeout|timed out/i', $msg) ? 'timeout' : $msg];
            }
        }
        return $this->curlRequest($payload);
    }

    private function curlRequest(array $payload): array
    {
        $cfg = $this->cfg;
        $url = $this->endpoint();
        $key = (string)($cfg['api_key'] ?? '');
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($json === false) return ['http_code' => 0, 'body' => '', 'error' => 'payload encode failed'];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
            CURLOPT_CONNECTTIMEOUT => (int)($cfg['connect_timeout'] ?? 3),
            CURLOPT_TIMEOUT => (int)($cfg['timeout'] ?? 20),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = (string)curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            return ['http_code' => 0, 'body' => '', 'error' => $err !== '' ? $err : 'curl failed'];
        }
        return ['http_code' => $code, 'body' => (string)$body, 'error' => $err];
    }
}
