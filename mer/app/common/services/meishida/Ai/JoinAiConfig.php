<?php
// +----------------------------------------------------------------------
// | 每食达 · 入驻（join）AI 统一配置：通义千问 Qwen（DashScope 兼容模式接口）
// | 适用范围：join.simadongpin.com 的信息收集助手、提交前 AI 检查，
// |           以及小程序入驻 AI 陪跑 / 补件助手（AiJoinService）。
// | 读取顺序（优先级从高到低）：
// |   provider : JOIN_AI_PROVIDER → 默认 qwen
// |   base_url : JOIN_AI_BASE_URL → DASHSCOPE_BASE → DashScope 兼容模式默认地址
// |   api_key  : JOIN_AI_API_KEY  → DASHSCOPE_API_KEY
// |   model    : JOIN_AI_MODEL    → AI_TEXT_MODEL → qwen-plus
// | 说明：
// |   - 生产 .env 的 DASHSCOPE_* 块目前追加在 [REDIS] 段之后，ThinkPHP env() 会按
// |     REDIS_DASHSCOPE_* 扁平化读取，直接 env('DASHSCOPE_*') 为 null；因此提供与
// |     ProductAiReviewService::envValue() 一致的 .env 原始行回退（不改 .env 段位置，
// |     避免影响其它模块）。后续若把 Qwen 块移到顶层，回退逻辑仍兼容。
// |   - 密钥只从环境/.env 读取，不落日志、不返回前端；本类不包含任何硬编码密钥。
// |   - 其它非 join 模块（AI 填价、AI 审核助手、商品 AI、智能引导、价格分润、
// |     分润试算等）仍走各自原有配置，不受本类影响。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

class JoinAiConfig
{
    const DEFAULT_PROVIDER = 'qwen';
    const DEFAULT_BASE_URL = 'https://dashscope.aliyuncs.com/compatible-mode/v1';
    const DEFAULT_MODEL = 'qwen-plus';

    /** 模型供应商标识（仅用于响应/日志展示，不参与鉴权） */
    public static function provider(): string
    {
        $v = self::envValue('JOIN_AI_PROVIDER');
        return $v !== '' ? strtolower($v) : self::DEFAULT_PROVIDER;
    }

    /** 兼容模式 base（不含 /chat/completions；允许已含 /v1） */
    public static function baseUrl(): string
    {
        $v = self::envValue('JOIN_AI_BASE_URL');
        if ($v === '') $v = self::envValue('DASHSCOPE_BASE');
        return rtrim($v !== '' ? $v : self::DEFAULT_BASE_URL, '/');
    }

    /** 密钥：JOIN_AI_API_KEY 优先，其次复用 DASHSCOPE_API_KEY */
    public static function apiKey(): string
    {
        $v = self::envValue('JOIN_AI_API_KEY');
        if ($v === '') $v = self::envValue('DASHSCOPE_API_KEY');
        return $v;
    }

    /** 文本模型：JOIN_AI_MODEL 优先，其次 AI_TEXT_MODEL，默认 qwen-plus */
    public static function model(): string
    {
        $v = self::envValue('JOIN_AI_MODEL');
        if ($v === '') $v = self::envValue('AI_TEXT_MODEL');
        return $v !== '' ? $v : self::DEFAULT_MODEL;
    }

    /** 兼容模式 chat/completions 完整地址（兼容 base 已含 /v1 与未含 /v1） */
    public static function endpoint(): string
    {
        $base = self::baseUrl();
        $prefix = (strpos($base, '/v1') !== false) ? $base : $base . '/v1';
        return rtrim($prefix, '/') . '/chat/completions';
    }

    public static function configured(): bool
    {
        return trim(self::apiKey()) !== '';
    }

    /**
     * 复用 P0 AiAssistModelClient 时的统一配置（由调用方按任务覆盖 max_tokens/timeout/temperature）。
     * 字段与 AiAssistModelClient::$cfg 对齐，provider 明确为 qwen。
     */
    public static function modelClientConfig(array $overrides = []): array
    {
        return array_merge([
            'provider' => self::provider(),
            'base_url' => self::baseUrl(),
            'api_key' => self::apiKey(),
            'model' => self::model(),
            'connect_timeout' => 3,
            'timeout' => 20,
            'max_tokens' => 2800,
            'temperature' => 0.1,
        ], $overrides);
    }

    /**
     * env() → getenv() → .env 原始行回退。
     * 仅读取标量；不打印、不写日志。
     */
    private static function envValue(string $key): string
    {
        $v = env($key, null);
        if ($v !== null && $v !== '' && is_scalar($v)) return trim((string)$v);

        $v = getenv($key);
        if ($v !== false && $v !== '') return trim((string)$v);

        $file = self::envFile();
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                if (preg_match('/^\[.+\]$/', $line)) continue;
                [$k, $val] = explode('=', $line, 2);
                if (trim($k) === $key) return trim(trim($val), '"\'');
            }
        }
        return '';
    }

    private static function envFile(): string
    {
        if (function_exists('root_path')) {
            try {
                $p = root_path() . '.env';
                if (is_file($p)) return $p;
            } catch (\Throwable $e) {
            }
        }
        return '/var/www/.env';
    }
}
