<?php
// +----------------------------------------------------------------------
// | 每食达 · AiGateway（W6）· 生产/集成默认依赖装配
// | - config：systemConfigNoCache（直查 eb_system_config_value，无缓存即时生效）
// | - cache：think\facade\Cache（Redis/文件均可；键：msd_ai_gw_*）
// | - audit：AiTaskLogRepository（eb_meishida_ai_task_log）
// | - model_factory：复用 P0 `AiAssistModelClient`（AIOKK/DeepSeek；不新增 key/HTTP 栈）
// | - join_runner：默认 null → JoinReviewTask 直接调用 P0 `AiAssistService::assistJoin`
// | 单元测试不依赖本类：可直接传内存 deps 给 AiGateway；集成测试可用 defaultDeps([...overrides])。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

class AiGatewayRuntime
{
    /**
     * @param array $overrides 覆盖任意依赖（如 model_factory / join_runner / clock / cache / audit / config）
     * @return array
     */
    public static function defaultDeps(array $overrides = []): array
    {
        $deps = [
            'config' => function (string $key): string {
                try {
                    if (function_exists('systemConfigNoCache')) {
                        return (string)systemConfigNoCache($key);
                    }
                } catch (\Throwable $e) {
                }
                return '';
            },
            'cache' => new GatewayThinkCache(),
            'audit' => new AiTaskLogRepository(),
            'clock' => function (): int {
                return time();
            },
            'model_factory' => function (array $cfg) {
                $class = '\app\common\services\meishida\AiAssistModelClient';
                if (!class_exists($class)) {
                    throw new \RuntimeException('P0 AiAssistModelClient 未部署（网关原生任务复用该客户端）');
                }
                return new $class(array_merge($class::defaultConfig(), $cfg));
            },
            'join_runner' => null, // null → 适配器直接调 P0 AiAssistService::assistJoin
        ];
        foreach ($overrides as $k => $v) {
            $deps[$k] = $v;
        }
        return $deps;
    }
}

/**
 * think\facade\Cache 适配（仅运行于 ThinkPHP 环境；失败 fail-open 返回默认值，不阻断业务）。
 */
class GatewayThinkCache
{
    public function get(string $key, $default = null)
    {
        try {
            $v = \think\facade\Cache::get($key);
            return $v === null ? $default : $v;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    public function set(string $key, $value, int $ttl = 0): bool
    {
        try {
            return (bool)\think\facade\Cache::set($key, $value, $ttl);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function delete(string $key): bool
    {
        try {
            \think\facade\Cache::delete($key);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function incr(string $key, int $ttl): int
    {
        try {
            $v = (int)\think\facade\Cache::get($key, 0) + 1;
            \think\facade\Cache::set($key, $v, $ttl);
            return $v;
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
