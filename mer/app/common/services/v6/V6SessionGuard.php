<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 会话空闲过期（滑动窗口）——不改 token 结构
// +----------------------------------------------------------------------
// | 背景：CoreAuthTokenService 的 Redis TTL=24h，且**没有空闲判断**；
// |       方案 §四要求「会话 2 小时无操作过期」。本服务只加「活跃度」这一层：
// |   - 登录成功 → mark(scope,id)：写 v6_idle:{scope}:{id}，TTL=空闲阈值
// |   - 每次带 token 请求 → touch()：键存在则续期（滑动）；键不存在则看 token 年龄：
// |       age > 阈值 → 401 SESSION_IDLE（长时间未操作）
// |       age ≤ 阈值 → 视为新会话（例如旧 /sys 登录签的 token 第一次进 V6），补写键并放行
// |   - 阈值可配：eb_system_config_value.config_key='msd_v6_session_idle_ttl'（mer_id=0），默认 7200s
// | token 本身一个字节没改（仍由 CoreAuthTokenService 签发/校验），旧端完全不受影响。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use think\facade\Cache;
use think\facade\Db;

class V6SessionGuard
{
    public const CONFIG_KEY = 'msd_v6_session_idle_ttl';
    public const DEFAULT_TTL = 7200;   // 2 小时
    public const MIN_TTL = 10;      // 允许压到 10s 便于 UAT/演练验证空闲过期；生产配置建议 ≥1800
    public const MAX_TTL = 86400;

    /** 空闲阈值（秒）：config > 环境 > 默认；非法值回落默认 */
    public function ttl(): int
    {
        $raw = null;
        try {
            $raw = Db::name('system_config_value')
                ->where('config_key', self::CONFIG_KEY)->where('mer_id', 0)->value('value');
        } catch (\Throwable $e) {
            $raw = null;
        }
        if ($raw === null || trim((string)$raw) === '') {
            $env = env('MSD_V6_SESSION_IDLE_TTL');
            if ($env !== null && $env !== '') {
                $raw = $env;
            }
        }
        $ttl = (int)$raw;
        if ($ttl <= 0) return self::DEFAULT_TTL;
        return max(self::MIN_TTL, min(self::MAX_TTL, $ttl));
    }

    private function key(string $scope, int $adminId): string
    {
        return 'v6_idle_' . ($scope === 'merchant' ? 'merchant' : 'platform') . '_' . $adminId;
    }

    /** 登录成功：建立活跃键 */
    public function mark(string $scope, int $adminId): void
    {
        try {
            Cache::set($this->key($scope, $adminId), time(), $this->ttl());
        } catch (\Throwable $e) {
            // 活跃键写失败不阻断登录（后续请求会按 token 年龄补写）
        }
    }

    /**
     * 每次带 token 请求调用
     * @param int $iat token 签发时间戳（来自 verify 返回值；0=未知）
     * @return string 'ok' | 'idle_expired'
     */
    public function touch(string $scope, int $adminId, int $iat = 0): string
    {
        $key = $this->key($scope, $adminId);
        $ttl = $this->ttl();
        try {
            $alive = Cache::get($key);
            if ($alive !== null && $alive !== false) {
                Cache::set($key, time(), $ttl);   // 滑动续期
                return 'ok';
            }
            // 键不存在：区分「新会话」与「空闲已过期」
            if ($iat > 0 && (time() - $iat) > $ttl) {
                return 'idle_expired';
            }
            Cache::set($key, time(), $ttl);
            return 'ok';
        } catch (\Throwable $e) {
            // 缓存不可用时 fail-open（避免 Redis 抖动导致全员掉线；鉴权本身仍由 token 校验负责）
            return 'ok';
        }
    }

    /** 清理活跃键（登出用） */
    public function clear(string $scope, int $adminId): void
    {
        try {
            Cache::delete($this->key($scope, $adminId));
        } catch (\Throwable $e) {
        }
    }
}
