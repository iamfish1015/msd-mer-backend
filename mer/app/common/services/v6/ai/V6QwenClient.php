<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · AI 审核建议 · 模型客户端（统一走阿里 qwen，OpenAI 兼容）
// +----------------------------------------------------------------------
// | 为什么新建：老 /admin AI 审核助手（ProductAiReviewService）自带一份 curl 实现；
// | 现有 AiGateway 原生任务复用的是 P0 `AiAssistModelClient`（AIOKK/DeepSeek 配置）。
// | 本类只补「V6 统一走 qwen」这一段，输出结构与 AiAssistModelClient::chat() 完全一致，
// | 因此可直接作为 AiGateway 的 model_factory 注入，不重复实现 key/HTTP/重试栈。
// |
// | 配置来源（生产 .env，只读；不打印、不落日志）：
// |   DASHSCOPE_API_KEY  必填；为空 → configured()=false → 网关走 ai.unavailable 降级（不伪造结果）
// |   DASHSCOPE_BASE     默认 https://dashscope.aliyuncs.com/compatible-mode/v1（已是 MaaS 兼容模式地址时原样使用）
// |   AI_TEXT_MODEL      默认 qwen-plus
// |
// | 超时：connect 3s / total 12s（任务书要求 12s）；仅网络错误与 5xx 重试 1 次；
// |       超时/4xx/坏 JSON 不重试（避免把 12s 拖成 24s 且不掩盖问题）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

class V6QwenClient
{
    const PROVIDER = 'qwen';
    const DEFAULT_BASE = 'https://dashscope.aliyuncs.com/compatible-mode/v1';
    const DEFAULT_MODEL = 'qwen-plus';

    /** @var array */
    private $cfg;

    public function __construct(?array $cfg = null)
    {
        $this->cfg = $cfg !== null ? array_merge(self::defaultConfig(), $cfg) : self::defaultConfig();
    }

    public static function defaultConfig(): array
    {
        return [
            'provider' => self::PROVIDER,
            'base_url' => self::env('DASHSCOPE_BASE', self::DEFAULT_BASE),
            'api_key' => self::env('DASHSCOPE_API_KEY', ''),
            'model' => self::env('AI_TEXT_MODEL', self::DEFAULT_MODEL) ?: self::DEFAULT_MODEL,
            'connect_timeout' => 3,
            'timeout' => 12,
            'max_tokens' => 1200,
            'temperature' => 0.1,
        ];
    }

    /**
     * 读环境变量：env() → getenv() → 项目根 .env（容器内 /var/www/.env）。
     * 只读取，不输出；调用方不得把返回值打印到日志/响应。
     */
    private static function env(string $key, string $default = ''): string
    {
        try {
            if (function_exists('env')) {
                $v = env($key, null);
                if ($v !== null && $v !== '') return (string)$v;
            }
        } catch (\Throwable $e) {
        }
        $v = getenv($key);
        if ($v !== false && $v !== '') return (string)$v;
        try {
            $root = function_exists('app') ? rtrim((string)app()->getRootPath(), '/\\') : '';
            $file = ($root !== '' ? $root : '/var/www') . '/.env';
            if (is_file($file)) {
                foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    $line = trim((string)$line);
                    if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                    $pos = strpos($line, '=');
                    if (trim(substr($line, 0, $pos)) !== $key) continue;
                    return trim(trim(substr($line, $pos + 1)), "\"'");
                }
            }
        } catch (\Throwable $e) {
        }
        return $default;
    }

    public function configured(): bool
    {
        return trim((string)($this->cfg['api_key'] ?? '')) !== '';
    }

    public function provider(): string
    {
        return (string)($this->cfg['provider'] ?? self::PROVIDER);
    }

    public function model(): string
    {
        return (string)($this->cfg['model'] ?? self::DEFAULT_MODEL);
    }

    public function endpoint(): string
    {
        $base = rtrim((string)($this->cfg['base_url'] ?? ''), '/');
        if ($base === '') $base = self::DEFAULT_BASE;
        if (strpos($base, '/v1') === false && strpos($base, '/compatible-mode') === false) {
            $base .= '/compatible-mode/v1';
        }
        return $base . '/chat/completions';
    }

    /**
     * 单次对话（含最多 1 次网络/5xx 重试）。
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
            return $fail('no_key', 'DASHSCOPE_API_KEY 为空');
        }

        $payload = [
            'model' => $this->model(),
            'messages' => $messages,
            'temperature' => (float)($this->cfg['temperature'] ?? 0.1),
            'max_tokens' => (int)($this->cfg['max_tokens'] ?? 1200),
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
                if ((bool)preg_match('/timed?\s*out|timeout/i', $err)) {
                    // 超时不重试：保 12s 上限
                    return $fail('model_timeout', $err, 0, $attempts);
                }
                $lastError = $err !== '' ? $err : 'network error';
                if ($attempts < 2) {
                    usleep(250000);
                    continue;
                }
                return $fail('model_network_error', $lastError, 0, $attempts);
            }
            if ($code >= 500) {
                $lastError = 'HTTP ' . $code . ' ' . mb_substr($body, 0, 120);
                if ($attempts < 2) {
                    usleep(250000);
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
                return $fail('model_empty', 'finish=' . (string)($j['choices'][0]['finish_reason'] ?? ''), $code, $attempts, $tin, $tout);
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

    /** 单次 HTTP（不重试） */
    private function request(array $payload): array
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
            CURLOPT_TIMEOUT => (int)($cfg['timeout'] ?? 12),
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
