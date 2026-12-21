<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约写路径 Redis 短锁（多键串行化；Redis 不可用时降级无锁）
// | OWNER: b3-be-flow-a（print / receive / sort / batchCreate 并发串行化用）
// | 说明：
// |   * 仅用 Redis SET NX EX 做「尽量串行」，正确性最终由 DB 唯一键/状态机兜底；
// |   * 多键按字典序依次获取，避免交叉死锁；获取失败重试至超时后降级放行（不阻塞业务）；
// |   * key 仅含业务键（订单号/批次号/建批槽位），**不包含幂等键/角色**，确保不同 X-Idempotency-Key
// |     的并发请求也能串行（T1 F-02 根因修复）；
// |   * 锁值带随机 token，释放时比对 token（避免误删他人锁）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use think\facade\Cache;

class LogisticsLockService
{
    /** 锁 key 前缀（raw Redis key，不经缓存前缀，与 CRMEB LockService 同口径） */
    const PREFIX = 'msd_logi_lock_';

    /**
     * 获取一组锁（按字典序）；超时/Redis 异常时降级放行（返回已获取的部分锁）
     * @param array $keys 业务键列表（如 ['print:order:B3T...'] / ['rcv:order:B3T...'] / ['sort:batch:PB...']）
     * @return array{keys:array,token:string,degraded:bool}
     */
    public function acquire(array $keys, int $ttl = 20, int $waitMs = 8000): array
    {
        $lockKeys = [];
        foreach ($keys as $k) {
            $k = trim((string)$k);
            if ($k === '') continue;
            $lockKeys[self::PREFIX . sha1($k)] = true;
        }
        $lockKeys = array_keys($lockKeys);
        sort($lockKeys, SORT_STRING);
        $token = bin2hex(random_bytes(8));
        $acquired = [];
        $degraded = false;
        $deadline = microtime(true) + max(0, $waitMs) / 1000;
        foreach ($lockKeys as $lk) {
            while (true) {
                $ok = false;
                try {
                    $redis = Cache::store('redis')->handler();
                    $ok = (bool)$redis->set($lk, $token, ['NX', 'EX' => $ttl]);
                } catch (\Throwable $e) {
                    // Redis 不可用：放弃加锁，降级执行（由 DB 唯一键/重试/状态机兜底）
                    $degraded = true;
                    break 2;
                }
                if ($ok) {
                    $acquired[] = $lk;
                    break;
                }
                if (microtime(true) >= $deadline) {
                    // 等待超时：降级放行（不阻塞业务；并发冲突由下层 DB 兜底）
                    $degraded = true;
                    break 2;
                }
                usleep(70000);
            }
        }
        return ['keys' => $acquired, 'token' => $token, 'degraded' => $degraded];
    }

    /** 释放锁（比对 token，只删自己持有的锁） */
    public function release(?array $handle): void
    {
        $keys = is_array($handle) ? ($handle['keys'] ?? []) : [];
        if (!$keys) return;
        $token = (string)($handle['token'] ?? '');
        try {
            $redis = Cache::store('redis')->handler();
            foreach ($keys as $lk) {
                if ((string)$redis->get($lk) === $token) {
                    $redis->del($lk);
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * 单键加锁执行
     * @param string $key 业务键
     * @param callable $fn
     */
    public function withLock(string $key, callable $fn, int $ttl = 20, int $waitMs = 6000)
    {
        return $this->withLocks([$key], $fn, $ttl, $waitMs);
    }

    /**
     * 多键加锁执行（按字典序获取，全部获取后执行；超时则降级放行）
     * @param array $keys 业务键列表
     * @param callable $fn
     */
    public function withLocks(array $keys, callable $fn, int $ttl = 20, int $waitMs = 6000)
    {
        $handle = $this->acquire($keys, $ttl, $waitMs);
        try {
            return $fn();
        } finally {
            $this->release($handle);
        }
    }
}
