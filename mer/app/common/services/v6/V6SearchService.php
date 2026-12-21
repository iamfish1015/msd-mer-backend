<?php
// +----------------------------------------------------------------------
// | 每食达 C2 · 平台端全局搜索 · 编排服务（BFF）
// +----------------------------------------------------------------------
// | 做什么：
// |   1) 复用 V5.16 的 SearchRecognizer（归一化/模式识别/LIKE 转义/limit 夹取）；
// |   2) 复用 SearchRepository 分支 SQL 与 SearchFormatter 的状态字典 / SearchMasker 脱敏；
// |   3) 按类型在**服务端**裁剪权限（V6PlatformPermService::can，fail-closed）：
// |        组级无权限 -> 该组不查、进 meta.denied[]（前端显示一行灰提示，不是静默消失）；
// |        字段级无权限 -> 条目 locked=true + lock_reason（前端置灰 + 锁）；
// |        一个类型都没权限 -> 403 PERM_DENIED(missing)，而不是返回 5 个空组；
// |   4) 280ms 预算：超预算置 truncated 提前返回（复用 V5.16 口径）；
// |   5) 单类型执行异常 -> 该组 [] + degraded[]，其余组照常；整体绝不 500。
// |
// | 与 SearchService（V5.16）的差别：那个是「两端通用、不判权」的编排；这里只服务平台端 BFF，
// | 必须按登录态裁剪，所以不改 SearchService，而是在它上面加一层（老接口 /sys、/mer 一行不动）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\v6\V6SearchRepository;
use app\common\services\meishida\SearchFormatter;
use app\common\services\meishida\SearchMasker;
use app\common\services\meishida\SearchRecognizer;
use think\facade\Cache;

class V6SearchService
{
    /** 鉴权/限流：单账号 30 次 / 10 秒（01 §5.4 口径；防抖已天然限速，这里只防脚本） */
    private const RATE_MAX = 30;
    private const RATE_WINDOW = 10;

    /** 买家认证状态（eb_meishida_buyer_auth.status） */
    private const BUYER_AUTH_STATUS = [0 => '待审核', 1 => '已通过', 2 => '已驳回'];

    /**
     * 平台端搜索入口。
     *
     * @param array  $admin 登录态管理员（V6PlatformAuthMiddleware 注入）
     * @param mixed  $q     关键词
     * @param string $types 逗号分隔类型（可空 = 全部；非法项丢弃）
     * @param mixed  $limit 单类型条数（1~20，默认 5）
     * @return array{http:int,data:array|null,meta:array,degraded:array,missing:string,retry_after:int}
     */
    public function platform(array $admin, $q, $types = '', $limit = null): array
    {
        $started = self::nowMs();

        /** @var V6PlatformPermService $perm */
        $perm = app()->make(V6PlatformPermService::class);

        $q = SearchRecognizer::normalize($q);
        $limit = SearchRecognizer::clampLimit($limit);
        $mode = SearchRecognizer::mode($q);
        $requested = $this->parseTypes($types);
        $explicitTypes = trim((string)$types) !== '';
        $includeTest = V6PlatformPermService::isSuper($admin);

        /* ---------- 1. 组级权限裁剪（先算，再把无权的组从查询里去掉，连 SQL 都不发） ---------- */
        $allowed = [];
        $denied = [];
        foreach ($requested as $type) {
            $codes = V6SearchPermMap::groupCodes($type);
            if ($codes && !$this->canAny($perm, $admin, $codes)) {
                $denied[] = [
                    'type'    => $type,
                    'reason'  => V6SearchPermMap::denyReason($type),
                    'missing' => (string)$codes[0],
                ];
                continue;
            }
            $allowed[] = $type;
        }

        $empty = array_fill_keys(V6SearchPermMap::TYPES, []);
        $meta = [
            'q'         => $q,
            'side'      => 'platform',
            'mode'      => $mode,
            'types'     => $allowed,
            'limit'     => $limit,
            'mer_id'    => 0,
            'took_ms'   => 0.0,
            'truncated' => false,
            'error'     => '',
            'denied'    => $denied,
        ];

        /* 5 个类型全没有权限 -> 403（避免 5 个空组让用户以为系统坏了） */
        if (!$allowed) {
            $firstMissing = $denied[0]['missing'] ?? 'order.view';
            $meta['took_ms'] = self::round(self::nowMs() - $started);
            return [
                'http'        => 403,
                'data'        => null,
                'meta'        => $meta,
                'degraded'    => [],
                'missing'     => $firstMissing,
                'retry_after' => 0,
            ];
        }

        /* ---------- 2. 限流（429） ---------- */
        $retryAfter = $this->hitRateLimit($admin);
        if ($retryAfter > 0) {
            $meta['took_ms'] = self::round(self::nowMs() - $started);
            return [
                'http'        => 429,
                'data'        => null,
                'meta'        => $meta,
                'degraded'    => [],
                'missing'     => '',
                'retry_after' => $retryAfter,
            ];
        }

        /* ---------- 3. 太短不查库（契约 §5.2 meta.error=q_too_short） ---------- */
        if ($mode === 'too_short') {
            $meta['error'] = 'q_too_short';
            $meta['took_ms'] = self::round(self::nowMs() - $started);
            return $this->okResult($empty, $meta, []);
        }

        /* ---------- 4. 逐类型查询（预算保护 + 单组降级） ---------- */
        $repo = new V6SearchRepository();
        $groups = $empty;
        $degraded = [];
        $budget = self::budgetMs();

        foreach ($allowed as $type) {
            if (self::nowMs() - $started > $budget) {
                $meta['truncated'] = true;
                break;
            }
            /* 尾号：订单恒开（生成列可走索引）；买家/商户仅在显式 types 时开（01 §3 硬规则） */
            $tailOk = $type === 'orders'
                || (in_array($type, ['merchants', 'buyers'], true) && $mode === 'tail' && $explicitTypes);

            $filters = SearchRecognizer::filters($q, $mode, [
                'tail_ok' => $tailOk,
                'mer_id'  => 0,
                'limit'   => $limit,
                'midword' => false,
            ]);
            $filters['include_test'] = $includeTest;

            $repo->resetErrors();
            $rows = [];
            try {
                $rows = $repo->searchType($type, $filters);
            } catch (\Throwable $e) {
                $rows = [];
            }
            if ($repo->errors() > 0) {
                $degraded[] = 'search.' . $type . '_unavailable';
            }

            $locked = !$this->canDetail($perm, $admin, $type);
            $items = [];
            foreach ((array)$rows as $row) {
                if (!is_array($row)) continue;
                $items[] = $this->formatItem($type, $row, $locked);
            }
            $groups[$type] = $items;
        }

        $meta['took_ms'] = self::round(self::nowMs() - $started);
        return $this->okResult($groups, $meta, array_values(array_unique($degraded)));
    }

    // ==================================================================
    // 出参格式化（7 字段：id/title/subtitle/type/path/locked/lock_reason）
    // ==================================================================

    private function formatItem(string $type, array $row, bool $locked): array
    {
        switch ($type) {
            case 'orders':
                return $this->formatOrder($row, $locked);
            case 'merchants':
                return $this->formatMerchant($row, $locked);
            case 'buyers':
                return $this->formatBuyerAuth($row);
            case 'applies':
                return $this->formatApply($row, $locked);
            case 'products':
            default:
                return $this->formatProduct($row);
        }
    }

    private function pack(string $type, $id, string $title, string $subtitle, string $pathKey, bool $locked, string $lockReason): array
    {
        $key = $pathKey !== '' ? $pathKey : (string)$id;
        return [
            'id'          => is_numeric($id) ? (int)$id : (string)$id,
            'title'       => SearchMasker::scrub($title),
            'subtitle'    => SearchMasker::scrub($subtitle),
            'type'        => $type,
            'path'        => V6SearchPaths::of('platform', $type, $key),
            'locked'      => $locked,
            'lock_reason' => $locked ? $lockReason : '',
        ];
    }

    /** 订单：单号 · 金额 · 状态 / 买家（脱敏）· 商户 · 下单时间 */
    private function formatOrder(array $r, bool $locked): array
    {
        $id = (int)($r['order_id'] ?? 0);
        $title = sprintf(
            '订单 %s · ¥%s · %s',
            (string)($r['order_sn'] ?? ''),
            number_format((float)($r['pay_price'] ?? 0), 2, '.', ''),
            $this->orderStatus($r)
        );
        $mer = (int)($r['mer_id'] ?? 0);
        $created = (string)($r['create_time'] ?? '');
        $reason = V6SearchPermMap::lockReason('orders');
        if ($locked) {
            $subtitle = sprintf('商户 #%d · 下单 %s · %s', $mer, $created, $reason);
        } else {
            $name = SearchMasker::maskName($r['real_name'] ?? '');
            $phone = SearchMasker::maskPhone($r['user_phone'] ?? '');
            $parts = [];
            if ($name !== '') $parts[] = '买家 ' . $name;
            if ($phone !== '') $parts[] = '手机 ' . $phone;
            $parts[] = '商户 #' . $mer;
            if ($created !== '') $parts[] = '下单 ' . $created;
            $subtitle = implode(' · ', $parts);
        }
        return $this->pack('orders', $id, $title, $subtitle, (string)$id, $locked, $reason);
    }

    /** 商品：名称 · 价格 · 状态 / 商户 · 条码（复用 V5.16 字典；平台暂无商品详情页，落列表带参） */
    private function formatProduct(array $r): array
    {
        $id = (int)($r['product_id'] ?? 0);
        $status = SearchFormatter::PRODUCT_STATUS[(int)($r['status'] ?? 0)] ?? '未知状态';
        $title = sprintf(
            '商品 %s · ¥%s · %s',
            (string)($r['store_name'] ?? ''),
            number_format((float)($r['price'] ?? 0), 2, '.', ''),
            $status
        );
        $barCode = trim((string)($r['bar_code'] ?? ''));
        $subtitle = sprintf('商户 #%d · 条码 %s', (int)($r['mer_id'] ?? 0), $barCode === '' ? '—' : $barCode);
        return $this->pack('products', $id, $title, $subtitle, (string)$id, false, '');
    }

    /** 商户：名称 · 状态 / 商户ID · 手机（脱敏）· 入驻时间；无详情权 -> 置灰 + 原因 */
    private function formatMerchant(array $r, bool $locked): array
    {
        $id = (int)($r['mer_id'] ?? 0);
        $status = SearchFormatter::MERCHANT_STATUS[(int)($r['status'] ?? 0)] ?? '未知状态';
        $title = sprintf('商户 %s · %s', (string)($r['mer_name'] ?? ''), $status);
        $reason = V6SearchPermMap::lockReason('merchants');
        if ($locked) {
            $subtitle = sprintf('商户ID %d · %s', $id, $reason);
        } else {
            $phone = SearchMasker::maskPhone($r['mer_phone'] ?? '');
            $subtitle = sprintf(
                '商户ID %d · 手机 %s · 入驻 %s',
                $id,
                $phone === '' ? '未留' : $phone,
                (string)($r['create_time'] ?? '')
            );
        }
        return $this->pack('merchants', $id, $title, $subtitle, (string)$id, $locked, $reason);
    }

    /** 买家认证：门店/企业名 · 状态 / UID · 联系人（脱敏）· 手机（脱敏） */
    private function formatBuyerAuth(array $r): array
    {
        $uid = (int)($r['uid'] ?? 0);
        $shop = trim((string)($r['shop_name'] ?? ''));
        $status = self::BUYER_AUTH_STATUS[(int)($r['status'] ?? 0)] ?? '未知状态';
        $title = sprintf('买家 %s · %s', $shop === '' ? ('UID ' . $uid) : $shop, $status);
        $name = SearchMasker::maskName($r['contact_name'] ?? '');
        $phone = SearchMasker::maskPhone($r['contact_phone'] ?? ($r['phone'] ?? ''));
        $subtitle = sprintf(
            'UID %d · 联系人 %s · 手机 %s',
            $uid,
            $name === '' ? '—' : $name,
            $phone === '' ? '—' : $phone
        );
        return $this->pack('buyers', $uid, $title, $subtitle, (string)$uid, false, '');
    }

    /** 入驻申请：#ID · 商户名 · 状态 / 联系人（脱敏）· 手机（脱敏）· 阶段 */
    private function formatApply(array $r, bool $locked): array
    {
        $id = (int)($r['id'] ?? 0);
        $status = SearchFormatter::APPLY_STATUS[(int)($r['status'] ?? 0)] ?? '未知状态';
        $title = sprintf('入驻申请 #%d · %s · %s', $id, (string)($r['mer_name'] ?? ''), $status);
        $reason = V6SearchPermMap::lockReason('applies');
        if ($locked) {
            $subtitle = sprintf('阶段 %d/3 · %s', (int)($r['apply_stage'] ?? 1), $reason);
        } else {
            $contact = SearchMasker::maskName($r['contact_name'] ?? '');
            $phone = SearchMasker::maskPhone($r['phone'] ?? '');
            $subtitle = sprintf(
                '联系人 %s · 手机 %s · 阶段 %d/3',
                $contact === '' ? '—' : $contact,
                $phone === '' ? '—' : $phone,
                (int)($r['apply_stage'] ?? 1)
            );
        }
        return $this->pack('applies', $id, $title, $subtitle, (string)$id, $locked, $reason);
    }

    private function orderStatus(array $r): string
    {
        $status = (int)($r['status'] ?? 0);
        $label = SearchFormatter::ORDER_STATUS[$status] ?? '未知状态';
        if ((int)($r['paid'] ?? 0) === 0 && $status === 0) {
            $label = '未支付';
        }
        return $label;
    }

    // ==================================================================
    // 权限 / 限流 / 工具
    // ==================================================================

    private function canAny(V6PlatformPermService $perm, array $admin, array $codes): bool
    {
        foreach ($codes as $code) {
            try {
                if ($perm->can($admin, (string)$code)) return true;
            } catch (\Throwable $e) {
                /* fail-closed：单码异常按无权 */
            }
        }
        return false;
    }

    /** 字段级：没有敏感字段码 -> 条目级置灰（空码表 = 不需要裁剪） */
    private function canDetail(V6PlatformPermService $perm, array $admin, string $type): bool
    {
        $codes = V6SearchPermMap::detailCodes($type);
        if (!$codes) return true;
        return $this->canAny($perm, $admin, $codes);
    }

    /** 限流：返回 0 = 未限流；>0 = retry_after 秒。缓存不可用时 fail-open（不影响搜索可用性） */
    private function hitRateLimit(array $admin): int
    {
        try {
            $uid = (int)($admin['admin_id'] ?? ($admin['id'] ?? 0));
            if ($uid <= 0) return 0;
            $key = 'msd:v6:search:rl:' . $uid;
            $cnt = (int)Cache::get($key, 0);
            if ($cnt >= self::RATE_MAX) return self::RATE_WINDOW;
            Cache::set($key, $cnt + 1, self::RATE_WINDOW);
            return 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** types 参数解析：白名单 + 去重 + 全非法回落全部（与 Recognizer 同口径，不含 batches） */
    private function parseTypes($raw): array
    {
        $allowed = V6SearchPermMap::TYPES;
        $raw = trim((string)$raw);
        if ($raw === '') return $allowed;
        $picked = [];
        foreach (explode(',', $raw) as $t) {
            $t = strtolower(trim($t));
            if ($t !== '' && in_array($t, $allowed, true) && !in_array($t, $picked, true)) {
                $picked[] = $t;
            }
        }
        return $picked === [] ? $allowed : $picked;
    }

    private function okResult(array $groups, array $meta, array $degraded): array
    {
        $data = ['meta' => $meta];
        foreach (V6SearchPermMap::TYPES as $type) {
            $data[$type] = $groups[$type] ?? [];
        }
        return [
            'http'        => 200,
            'data'        => $data,
            'meta'        => $meta,
            'degraded'    => $degraded,
            'missing'     => '',
            'retry_after' => 0,
        ];
    }

    private static function nowMs(): float
    {
        return function_exists('hrtime') ? hrtime(true) / 1e6 : microtime(true) * 1000;
    }

    private static function round(float $ms): float
    {
        return round($ms, 2);
    }

    private static function budgetMs(): float
    {
        $v = function_exists('env') ? env('MSD_SEARCH_BUDGET_MS', 280) : 280;
        $v = (float)$v;
        return $v > 0 ? $v : 280.0;
    }
}
