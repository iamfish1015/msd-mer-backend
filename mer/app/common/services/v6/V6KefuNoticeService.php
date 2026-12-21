<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「客服与通知」4 条接口（W4-be-rest · 2026-12-18）
// +----------------------------------------------------------------------
// | 路由（见 patch/route-append-rest.txt，**不改 route/v6.php**，由 lead 合并）：
// |   GET  kefu/session/list    kefu.view|kefu.merchant.monitor
// |   GET  kefu/session/detail  kefu.view|kefu.merchant.monitor
// |   POST kefu/reply           kefu.reply（商户会话代回另需 kefu.merchant.monitor + 配置放开）
// |   GET  notice/list          notice.view
// |   POST notice/send          notice.edit
// | 真源（生产已核）：
// |   会话  eb_store_service_user（未读/最近消息/最后消息 id）+ eb_store_service（客服账号）
// |   消息  eb_store_service_log（send_type 0=买家 1=客服；msn_type 1文字2表情3图片4商品5订单6退款）
// |   通知  eb_meishida_notice（receiver_type=platform 时 uid=admin_id；user 时 uid=用户 uid）
// |   公告  eb_meishida_notice_publish（发布流水，老链 /sys/meishida/notice/create 同表）
// | 复用（只读，不改 v6write/ 与老链）：
// |   KefuRepository（列表/历史/已读规则）、NoticeRepository（商户收件人 + 站内消息写入）
// | 口径纪律：
// |   1) 回复只落 站内消息表（eb_store_service_log + eb_meishida_notice），**不真发微信/订阅消息**
// |      —— 与老链 ImMessageService 的差异点在 02-代码patch/README 与 05-风险与脱敏清单 写明
// |   2) 未读/最近消息排序沿用 KefuRepository 已验证口径，不另写一套 SQL
// |   3) 缺数据 → null + degraded，禁 0 兜底
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\KefuRepository;
use app\common\repositories\meishida\NoticeRepository;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;
use think\facade\Log;

class V6KefuNoticeService
{
    public const QUEUE_TEXT = ['platform' => '平台客服队列', 'merchant' => '商户客服队列', 'merchant_history' => '历史商户队列'];
    public const NOTICE_PRIORITY_TEXT = [0 => '低', 1 => '普通', 2 => '高'];
    public const NOTICE_CATEGORY_TEXT = [
        'audit' => '审核', 'order' => '订单', 'fund' => '资金', 'business' => '经营', 'system' => '系统',
    ];
    public const NOTICE_AUDIENCE_TEXT = ['all' => '全部', 'role' => '指定角色', 'merchant' => '指定商户'];
    public const NOTICE_TYPE_TEXT = ['system' => '系统公告', 'activity' => '活动通知'];
    public const MSN_TYPE_TEXT = [1 => '文字', 2 => '表情', 3 => '图片', 4 => '商品', 5 => '订单', 6 => '退款单', 100 => '撤回'];

    /** 平台代回商户会话的开关（与老链同一配置键，默认关闭） */
    private const CFG_PLATFORM_REPLY_MERCHANT = 'msd_kefu_platform_reply_merchant';

    // ==================================================================
    // ⑥ 客服会话列表
    // ==================================================================

    /** 超时阈值（分钟）：工作台卡 / 会话列表 / 顶栏三处必须同一口径（拍板 D3 附带的 B3） */
    public const OVERDUE_MINUTES = 120;

    /** GET kefu/session/list?queue=platform|merchant|merchant_history&mer_id=&only_unread=&keyword=&overdue=&need_reply=&state=&sort=wait&page=&pageSize= */
    public function sessionList(array $p, array $admin): array
    {
        $queue = (string)($p['queue'] ?? 'platform');
        if (!isset(self::QUEUE_TEXT[$queue])) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', 'queue 只能是 platform、merchant 或 merchant_history', [], 'queue');
        }
        if ($queue !== 'platform') {
            $perm = app()->make(V6PlatformPermService::class);
            if (!$perm->can($admin, 'kefu.merchant.monitor')) {
                return V6RestSupport::deny('kefu.merchant.monitor', '查看商户客服队列需要权限码：kefu.merchant.monitor');
            }
        }

        [$page, $pageSize] = V6RestSupport::pageParamsFromArray($p);
        $where = ['queue' => $queue];
        if (isset($p['mer_id']) && $p['mer_id'] !== '' && $p['mer_id'] !== null) {
            $where['mer_id'] = (int)$p['mer_id'];
        }
        if ((int)($p['only_unread'] ?? 0) === 1) {
            $where['only_unread'] = 1;
        }
        if ((int)($p['overdue'] ?? 0) === 1 && $queue !== 'platform') {
            $where['overdue'] = 1;
        }
        if (trim((string)($p['keyword'] ?? '')) !== '') {
            $where['keyword'] = trim((string)$p['keyword']);
        }

        /**
         * 2026-12-22 客服体系 P0（Linf「采纳，客服体系采纳执行」）：
         *   待回 need_reply = **最后一条消息是买家发的**（与「已读」解耦，拍板 D3），
         *   overdue        = 待回 且 等待 > OVERDUE_MINUTES。
         * 入参三选一（兼容旧链接，谁先给用谁）：
         *   need_reply=1                 新口径（工作台左栏「待回复」分段 / 工作台卡片）
         *   state=pending|overdue|all     语义参数（卡片深链 /kefu/workbench?state=pending）
         *   overdue=1                     旧参数（超时未回）
         * 注意：**不再**用 only_unread 冒充待回（淘-3：点开置读后就丢提醒）。
         */
        $state = strtolower(trim((string)($p['state'] ?? '')));
        $needReply = (int)($p['need_reply'] ?? 0) === 1;
        if ($state === 'pending') {
            $needReply = true;
            unset($where['overdue']);
        } elseif ($state === 'overdue') {
            $needReply = true;
            $where['overdue'] = 1;
        } elseif ($state === 'all') {
            $needReply = false;
            unset($where['overdue']);
        }
        $sortWait = strtolower(trim((string)($p['sort'] ?? ''))) === 'wait';

        $degraded = [];
        try {
            /** @var KefuRepository $repo */
            $repo = app()->make(KefuRepository::class);
        } catch (\Throwable $e) {
            try {
                Log::error('[v6w4.kefu] sessions fail: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '客服会话数据暂不可用');
        }

        if ($needReply) {
            /**
             * 待回必须按「最后一条消息的发送方」筛，而仓库层只按 unread/last_time 筛 →
             * 先取整个队列（本业务量级 ≤ 数百条，翻页上限 5×100 足够），在服务端算好 need_reply 再分页。
             * 这样 `total` 与列表严格一致，不会出现「卡片 13 条、点进去 3 条」的口径错位。
             */
            try {
                $all = [];
                /* 待回/超时都按「最后一条消息的发送方」在 PHP 侧算，**不把 overdue 传给仓库层**：
                 * 仓库层的 overdue 是商户队列专用口径（还可能叠加 unread>0），传进去会把平台队列筛空。 */
                $repoWhere = $where;
                unset($repoWhere['overdue']);
                for ($i = 1; $i <= 5; $i++) {
                    $chunk = $repo->sessions($repoWhere, $i, 100, 0, ['actor' => KefuRepository::ACTOR_PLATFORM]);
                    $chunkList = (array)($chunk['list'] ?? []);
                    $all = array_merge($all, $chunkList);
                    if (count($chunkList) < 100 || count($all) >= 500) {
                        break;
                    }
                }
            } catch (\Throwable $e) {
                try {
                    Log::error('[v6w4.kefu] sessions(need_reply) fail: ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
                return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '客服会话数据暂不可用');
            }
            $this->decorateNeedReply($all, $queue);
            $filtered = [];
            foreach ($all as $r) {
                if (($r['need_reply'] ?? false) !== true) {
                    continue;
                }
                if (isset($where['overdue']) && ($r['overdue'] ?? false) !== true) {
                    continue;
                }
                $filtered[] = $r;
            }
            if ($sortWait || isset($where['overdue'])) {
                $this->sortByWait($filtered);
            }
            $count = count($filtered);
            $rows = array_slice($filtered, max(0, ($page - 1) * $pageSize), $pageSize);
        } else {
            try {
                $res = $repo->sessions($where, $page, $pageSize, 0, ['actor' => KefuRepository::ACTOR_PLATFORM]);
            } catch (\Throwable $e) {
                try {
                    Log::error('[v6w4.kefu] sessions fail: ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
                return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '客服会话数据暂不可用');
            }
            $rows = (array)($res['list'] ?? []);
            $count = (int)($res['count'] ?? 0);
            $this->decorateNeedReply($rows, $queue);
            if ($sortWait) {
                $this->sortByWait($rows);
            }
        }

        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'mer_id' => (int)($r['mer_id'] ?? 0),
                'mer_name' => (string)($r['mer_name'] ?? ''),
                'queue' => $queue,
                'queue_text' => self::QUEUE_TEXT[$queue] ?? '',
                'uid' => (int)($r['uid'] ?? 0),
                'buyer_name' => (string)($r['buyer_name'] ?? $r['nickname'] ?? ''),
                'avatar' => (string)($r['avatar'] ?? ''),
                'unread' => V6RestSupport::intOrNull($r['unread'] ?? null),
                'user_unread' => V6RestSupport::intOrNull($r['user_unread'] ?? null),
                'last_time' => V6RestSupport::dt($r['last_time'] ?? null),
                'last_message' => (string)($r['last_message'] ?? ''),
                'wait_minutes' => V6RestSupport::intOrNull($r['wait_minutes'] ?? null),
                'overdue' => (bool)($r['overdue'] ?? false),
                'valid' => (bool)($r['valid'] ?? true),
                'can_reply' => (bool)($r['can_reply'] ?? false),
                /* 2026-12-22 新增：最后一条消息的发送方 + 待回标记（与「已读」解耦） */
                'last_sender' => $r['last_sender'] ?? null,
                'need_reply' => ($r['need_reply'] ?? false) === true,
            ];
        }
        $summary = $this->sessionSummary($queue, $where, $degraded);

        return V6RestSupport::ok(V6Support::pageEnvelope($list, (int)$count, $page, $pageSize, [
            'queue' => $queue,
            'queue_text' => self::QUEUE_TEXT[$queue],
            'summary' => $summary,
        ]), $degraded);
    }

    /**
     * 队列级概览（**按队列分别返回**；不受 keyword / only_unread / 分段筛选影响）。
     * ------------------------------------------------------------------
     * 2026-12-22 客服 P0 修的两个问题：
     *   ① 旧实现在商户队列会抛异常（whereRaw 里引用了**没有表前缀**的 `store_service_user`），
     *      于是降级成 `kefu_summary_unavailable`，工作台 3 个 KPI 全是「—」（F4 真因）。
     *      现在统一用 `Db::query` + `prefix()` 显式表名，platform / merchant / merchant_history 三队列都能算。
     *   ② 旧实现只有 total/unread 两个维度，算不出「待回 / 超时 / 最久等待」。
     *      现在按拍板口径（待回 = 最后一条是买家，超时 = 待回且 > 120 分钟）补齐，前端不再自己求和。
     */
    private function sessionSummary(string $queue, array $where, array &$degraded): array
    {
        $out = [
            'total_sessions' => null,
            'unread_sessions' => null,
            'unread_total' => null,
            'need_reply_sessions' => null,
            'overdue_sessions' => null,
            'oldest_wait_minutes' => null,
            'overdue_threshold_minutes' => self::OVERDUE_MINUTES,
        ];
        try {
            $p = $this->prefix();
            $conds = $this->queueConds($queue, $where);
            $whereSql = implode(' AND ', $conds);
            $cutoff = date('Y-m-d H:i:s', time() - self::OVERDUE_MINUTES * 60);
            $sql = "SELECT COUNT(*) total,"
                . " IFNULL(SUM(CASE WHEN t.unread > 0 THEN 1 ELSE 0 END), 0) unread_sessions,"
                . " IFNULL(SUM(t.unread), 0) unread_total,"
                . " IFNULL(SUM(CASE WHEN l.send_type = 0 THEN 1 ELSE 0 END), 0) need_reply_sessions,"
                . " IFNULL(SUM(CASE WHEN l.send_type = 0 AND t.last_time < ? THEN 1 ELSE 0 END), 0) overdue_sessions,"
                . " MIN(CASE WHEN l.send_type = 0 THEN TIMESTAMPDIFF(MINUTE, t.last_time, NOW()) END) oldest_wait_minutes"
                . " FROM (SELECT su.mer_id, su.uid, SUM(su.service_unread) unread,"
                . " MAX(su.last_log_id) last_log_id, MAX(su.last_time) last_time"
                . " FROM {$p}store_service_user su WHERE {$whereSql} GROUP BY su.mer_id, su.uid) t"
                . " LEFT JOIN {$p}store_service_log l ON l.service_log_id = t.last_log_id";
            $rows = Db::query($sql, [$cutoff]);
            $r = (array)($rows[0] ?? []);
            $out['total_sessions'] = (int)($r['total'] ?? 0);
            $out['unread_sessions'] = (int)($r['unread_sessions'] ?? 0);
            $out['unread_total'] = (int)($r['unread_total'] ?? 0);
            /* 只读队列（商户已下线）不参与待回/超时统计（方案 §3.3 状态机） */
            if ($queue === 'merchant_history') {
                $out['need_reply_sessions'] = 0;
                $out['overdue_sessions'] = 0;
                $out['oldest_wait_minutes'] = null;
            } else {
                $out['need_reply_sessions'] = (int)($r['need_reply_sessions'] ?? 0);
                $out['overdue_sessions'] = (int)($r['overdue_sessions'] ?? 0);
                $out['oldest_wait_minutes'] = V6RestSupport::intOrNull($r['oldest_wait_minutes'] ?? null);
            }
        } catch (\Throwable $e) {
            $degraded[] = 'kefu_summary_unavailable';
        }
        return $out;
    }

    /** 队列条件（列表/概览共用同一套，禁止两处各写一份 → 口径必然漂移） */
    private function queueConds(string $queue, array $where): array
    {
        $p = $this->prefix();
        $conds = ['1=1'];
        if ($queue === 'platform') {
            $conds[] = 'su.mer_id = 0';
        } elseif ($queue === 'merchant') {
            $conds[] = 'su.mer_id > 0';
            $conds[] = "EXISTS (SELECT 1 FROM {$p}merchant m WHERE m.mer_id = su.mer_id AND m.is_del = 0)";
        } else {
            $conds[] = 'su.mer_id > 0';
            $conds[] = "NOT EXISTS (SELECT 1 FROM {$p}merchant m WHERE m.mer_id = su.mer_id AND m.is_del = 0)";
        }
        if (isset($where['mer_id']) && $where['mer_id'] !== '' && $where['mer_id'] !== null) {
            $conds[] = 'su.mer_id = ' . (int)$where['mer_id'];
        }
        return $conds;
    }

    /**
     * 给一页会话补 `last_sender` / `need_reply` / `wait_minutes` / `overdue`（一次批量查询，不 N+1）。
     * ------------------------------------------------------------------
     * `eb_store_service_log.send_type`：0=买家 1=客服（见 KefuRepository 注释）。
     * wait_minutes 以**最后一条消息的 create_time** 为准重算（不依赖仓库层怎么算的），
     * overdue 只在「非只读队列 + 待回 + 超过阈值」时为 true。
     */
    private function decorateNeedReply(array &$rows, string $queue): void
    {
        if (!$rows) {
            return;
        }
        $p = $this->prefix();
        $conds = [];
        foreach ($rows as $r) {
            $conds[] = '((mer_id = ' . (int)($r['mer_id'] ?? 0) . ') AND (uid = ' . (int)($r['uid'] ?? 0) . '))';
        }
        $map = [];
        try {
            $sql = "SELECT su.mer_id, su.uid, l.send_type last_send_type, l.create_time last_create_time"
                . " FROM (SELECT mer_id, uid, MAX(last_log_id) last_log_id FROM {$p}store_service_user"
                . " WHERE " . implode(' OR ', $conds) . " GROUP BY mer_id, uid) su"
                . " LEFT JOIN {$p}store_service_log l ON l.service_log_id = su.last_log_id";
            foreach ((array)Db::query($sql) as $r) {
                $map[(int)$r['mer_id'] . '-' . (int)$r['uid']] = [
                    'last_send_type' => $r['last_send_type'] === null ? null : (int)$r['last_send_type'],
                    'last_create_time' => $r['last_create_time'] ?? null,
                ];
            }
        } catch (\Throwable $e) {
            /* 查不到就按 unknown 下发（last_sender=null / need_reply=false），前端会显示「—」而不是瞎猜 */
        }
        $cutoffTs = time() - self::OVERDUE_MINUTES * 60;
        foreach ($rows as &$row) {
            $key = (int)($row['mer_id'] ?? 0) . '-' . (int)($row['uid'] ?? 0);
            $meta = $map[$key] ?? null;
            $sendType = $meta['last_send_type'] ?? null;
            $row['last_sender'] = $sendType === 0 ? 'buyer' : ($sendType === 1 ? 'staff' : null);
            $row['need_reply'] = $sendType === 0;
            $lastTs = null;
            $rawTime = $meta['last_create_time'] ?? ($row['last_time'] ?? null);
            if (is_string($rawTime) && $rawTime !== '') {
                $parsed = strtotime($rawTime);
                if ($parsed !== false) {
                    $lastTs = $parsed;
                }
            }
            if ($lastTs !== null) {
                $row['wait_minutes'] = max(0, (int)floor((time() - $lastTs) / 60));
            } elseif (!isset($row['wait_minutes'])) {
                $row['wait_minutes'] = null;
            }
            $row['overdue'] = $queue !== 'merchant_history'
                && $row['need_reply'] === true
                && $row['wait_minutes'] !== null
                && (int)$row['wait_minutes'] > self::OVERDUE_MINUTES;
        }
        unset($row);
    }

    /** 排序硬规则：超时 > 待回 > 其他，组内按等待时长降序（抖店口径：等最久的排第一） */
    private function sortByWait(array &$rows): void
    {
        usort($rows, function ($a, $b) {
            $rank = function ($r) {
                if (($r['overdue'] ?? false) === true) {
                    return 2;
                }
                return (($r['need_reply'] ?? false) === true) ? 1 : 0;
            };
            $d = $rank($b) - $rank($a);
            if ($d !== 0) {
                return $d;
            }
            return (int)($b['wait_minutes'] ?? 0) - (int)($a['wait_minutes'] ?? 0);
        });
    }

    // ==================================================================
    // ⑦ 单会话消息（分页）
    // ==================================================================

    /** GET kefu/session/detail?mer_id=0&uid=&page=&pageSize=&mark_read=0|1 */
    public function sessionDetail(array $p, array $admin): array
    {
        $merId = (int)($p['mer_id'] ?? 0);
        $uid = (int)($p['uid'] ?? 0);
        if ($uid <= 0) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', '请传入会话买家 uid', [], 'uid');
        }
        if ($merId < 0) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', 'mer_id 不合法（平台客服队列用 0）', [], 'mer_id');
        }
        if ($merId > 0) {
            $perm = app()->make(V6PlatformPermService::class);
            if (!$perm->can($admin, 'kefu.merchant.monitor')) {
                return V6RestSupport::deny('kefu.merchant.monitor', '查看商户会话需要权限码：kefu.merchant.monitor');
            }
        }
        [$page, $pageSize] = V6RestSupport::pageParamsFromArray($p);
        $markRead = (int)($p['mark_read'] ?? 0) === 1;

        $degraded = [];
        try {
            /** @var KefuRepository $repo */
            $repo = app()->make(KefuRepository::class);
            $res = $repo->history($merId, $uid, $page, $pageSize, [
                'actor' => KefuRepository::ACTOR_PLATFORM,
                'mark_read' => $markRead, // 显式传 false → readonly，不擅自清未读
            ]);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (strpos($msg, '会话不存在') !== false) {
                return V6RestSupport::fail(404, 'SESSION_NOT_FOUND', '会话不存在（该买家与此客服无对话记录）', [
                    'mer_id' => $merId,
                    'uid' => $uid,
                ]);
            }
            try {
                Log::error('[v6w4.kefu] history fail: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '会话消息暂不可用');
        }

        $msgs = [];
        foreach ((array)($res['list'] ?? []) as $r) {
            $sendType = (int)($r['send_type'] ?? 0);
            $msnType = (int)($r['msn_type'] ?? 1);
            $msgs[] = [
                'service_log_id' => (int)($r['service_log_id'] ?? 0),
                'content' => (string)($r['msn'] ?? ''),
                'send_type' => $sendType,
                'send_type_text' => $sendType === 1 ? '客服' : '买家',
                'is_buyer' => $sendType === 0,
                'msn_type' => $msnType,
                'msn_type_text' => V6RestSupport::enumText(self::MSN_TYPE_TEXT, $msnType),
                'service_id' => (int)($r['service_id'] ?? 0),
                'service_name' => (string)($r['service_name'] ?? ''),
                'create_time' => V6RestSupport::dt($r['create_time'] ?? null),
                'send_time' => V6RestSupport::intOrNull($r['send_time'] ?? null),
            ];
        }

        // 会话头（买家/商户维度），缺失 → null + degraded（不造 0）
        $buyer = null;
        $merchant = null;
        try {
            $user = Db::name('user')->where('uid', $uid)->field('uid,nickname,avatar,phone')->find();
            if ($user) {
                $buyer = [
                    'uid' => (int)$user['uid'],
                    'nickname' => (string)($user['nickname'] ?? ''),
                    'avatar' => (string)($user['avatar'] ?? ''),
                    'phone' => V6RestSupport::maskPhone($user['phone'] ?? ''),
                ];
            } else {
                $degraded[] = 'buyer_not_found';
            }
        } catch (\Throwable $e) {
            $degraded[] = 'buyer_unavailable';
        }
        if ($merId > 0) {
            try {
                $m = Db::name('merchant')->where('mer_id', $merId)->field('mer_id,mer_name,is_del')->find();
                if ($m) {
                    $merchant = ['mer_id' => (int)$m['mer_id'], 'mer_name' => (string)$m['mer_name'], 'is_del' => (int)$m['is_del']];
                } else {
                    $degraded[] = 'merchant_not_found';
                }
            } catch (\Throwable $e) {
                $degraded[] = 'merchant_unavailable';
            }
        }

        return V6RestSupport::ok(V6Support::pageEnvelope($msgs, (int)($res['count'] ?? 0), $page, $pageSize, [
            'mer_id' => $merId,
            'uid' => $uid,
            'buyer' => $buyer,
            'merchant' => $merchant,
            'unread' => V6RestSupport::intOrNull($res['unread'] ?? null),
            'marked_read' => (bool)($res['marked_read'] ?? false),
            'readonly' => (bool)($res['readonly'] ?? true),
        ]), $degraded);
    }

    // ==================================================================
    // ⑧ 回复买家（幂等 + 审计；只落站内消息，不真发微信）
    // ==================================================================

    /** POST kefu/reply body: mer_id=0 uid=必填 content=必填(1~180) service_id=可选 request_id=可选 */
    public function reply(array $p, array $admin, int $adminId): array
    {
        $merId = (int)($p['mer_id'] ?? 0);
        $uid = (int)($p['uid'] ?? 0);
        $content = trim(strip_tags((string)($p['content'] ?? '')));
        $serviceId = (int)($p['service_id'] ?? 0);

        if ($uid <= 0) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', '请传入会话买家 uid', [], 'uid');
        }
        if ($content === '') {
            return V6RestSupport::fail(400, 'PARAM_INVALID', '回复内容不能为空', [], 'content');
        }
        if (mb_strlen($content) > 180) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', '回复内容不超过 180 字', [], 'content');
        }
        if ($merId < 0) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', 'mer_id 不合法（平台客服队列用 0）', [], 'mer_id');
        }

        // 商户会话代回：与老链同一红线（需监控码 + 配置放开 + 商户有效）
        if ($merId > 0) {
            $perm = app()->make(V6PlatformPermService::class);
            if (!$perm->can($admin, 'kefu.merchant.monitor')) {
                return V6RestSupport::deny('kefu.merchant.monitor', '代回商户会话需要权限码：kefu.merchant.monitor');
            }
            if (!$this->cfgFlag(self::CFG_PLATFORM_REPLY_MERCHANT)) {
                return V6RestSupport::fail(409, 'PLATFORM_REPLY_NOT_ALLOWED',
                    '该会话由商家回复，平台仅可查看（配置 ' . self::CFG_PLATFORM_REPLY_MERCHANT . ' 未放开）',
                    ['config_key' => self::CFG_PLATFORM_REPLY_MERCHANT, 'current' => '0']);
            }
            $active = false;
            try {
                $active = (int)Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->count() > 0;
            } catch (\Throwable $e) {
                $active = false;
            }
            if (!$active) {
                return V6RestSupport::fail(409, 'MERCHANT_INACTIVE', '该商户已下线，历史会话仅可查看');
            }
        }

        $params = ['mer_id' => $merId, 'uid' => $uid, 'content' => $content, 'service_id' => $serviceId];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => $merId];
        $ctx = V6RestSupport::auditCtx($admin, $adminId);

        $res = V6WriteSupport::run('kefu.reply', 'platform', $params, $meta, function () use ($merId, $uid, $content, $serviceId, $ctx) {
            return Db::transaction(function () use ($merId, $uid, $content, $serviceId, $ctx) {
                // 会话必须存在（不存在 → 404，不凭空建会话）
                $sessions = Db::name('store_service_user')->where('mer_id', $merId)->where('uid', $uid)
                    ->order('service_user_id desc')->select()->toArray();
                if (!$sessions) {
                    throw new V6WriteException(404, 'SESSION_NOT_FOUND', '会话不存在（该买家与此客服无对话记录）', [
                        'mer_id' => $merId, 'uid' => $uid,
                    ]);
                }
                $service = $this->pickService($merId, $serviceId);
                if (!$service) {
                    throw new V6WriteException(409, 'SERVICE_ACCOUNT_MISSING', '该客服队列没有可用的客服账号，请联系平台运维开通', [
                        'mer_id' => $merId,
                    ]);
                }
                $now = time();
                $logId = (int)Db::name('store_service_log')->insertGetId([
                    'mer_id' => $merId,
                    'msn' => $content,
                    'uid' => $uid,
                    'service_id' => (int)$service['service_id'],
                    'create_time' => date('Y-m-d H:i:s', $now),
                    'type' => 0,
                    'service_type' => 0,
                    'remind' => 0,
                    'send_type' => 1,
                    'msn_type' => 1,
                ]);
                // 会话未读/最近消息回写（与老链 updateInfo 同语义：客服已读清零、买家未读 +1）
                $sid = (int)$service['service_id'];
                Db::name('store_service_user')->where('mer_id', $merId)->where('uid', $uid)->update([
                    'last_log_id' => $logId,
                    'last_time' => date('Y-m-d H:i:s', $now),
                    'service_unread' => 0,
                ]);
                Db::name('store_service_user')->where('mer_id', $merId)->where('uid', $uid)
                    ->where('service_id', $sid)->update([
                        'user_unread' => Db::raw('user_unread + 1'),
                        'is_online' => 1,
                    ]);
                // 站内消息表（买家消息中心可见）；**不发微信/订阅消息**
                $noticeId = 0;
                try {
                    /** @var NoticeRepository $noticeRepo */
                    $noticeRepo = app()->make(NoticeRepository::class);
                    $noticeId = $noticeRepo->add(
                        $uid,
                        'kefu',
                        '客服回复',
                        mb_substr('【' . (string)$service['nickname'] . '】' . $content, 0, 500),
                        '',
                        $merId
                    );
                } catch (\Throwable $e) {
                    // 站内消息写失败不影响回复主流程（回复本身已落库）
                    try {
                        Log::warning('[v6w4.kefu] station notice fail: ' . $e->getMessage());
                    } catch (\Throwable $ignore) {
                    }
                }
                $ok = V6RestSupport::audit('kefu.reply', $ctx, [
                    'target' => ['type' => 'store_service_session', 'id' => $logId, 'sn' => $merId . ':' . $uid],
                    'after' => [
                        'session_mer_id' => $merId,
                        'uid' => $uid,
                        'service_id' => $sid,
                        'log_id' => $logId,
                        'notice_count' => $noticeId > 0 ? 1 : 0,
                        'unread' => 0,
                    ],
                    'remark' => '平台代客回复（' . (self::QUEUE_TEXT[$merId === 0 ? 'platform' : 'merchant'] ?? '') . '）：'
                        . mb_substr($content, 0, 60),
                    'result' => 1,
                ]);
                if (!$ok) {
                    throw new V6WriteException(500, 'AUDIT_WRITE_FAILED', '审计写入失败，已回滚本次回复，请稍后重试');
                }
                return ['data' => [
                    'log_id' => $logId,
                    'mer_id' => $merId,
                    'uid' => $uid,
                    'service_id' => $sid,
                    'service_name' => (string)$service['nickname'],
                    'content' => $content,
                    'send_time' => date('Y-m-d H:i:s', $now),
                    'notice_id' => $noticeId > 0 ? $noticeId : null,
                    // 明示投递范围：只落站内消息表，不触发微信/订阅消息
                    'delivered' => 'station_only',
                    'wechat_pushed' => false,
                ]];
            });
        });

        return ['write' => true, 'http' => (int)$res['http'], 'body' => (array)$res['body'], 'replayed' => (bool)$res['replayed']];
    }

    /** 选客服账号：指定 > 在线可用 > 任一未删；不自动建号 */
    private function pickService(int $merId, int $serviceId): ?array
    {
        try {
            if ($serviceId > 0) {
                $row = Db::name('store_service')->where('service_id', $serviceId)
                    ->where('mer_id', $merId)->where('is_del', 0)->find();
                if ($row) return $row;
            }
            $row = Db::name('store_service')->where('mer_id', $merId)
                ->where('is_open', 1)->where('status', 1)->where('is_del', 0)
                ->order('sort desc,service_id asc')->find();
            if ($row) return $row;
            return Db::name('store_service')->where('mer_id', $merId)->where('is_del', 0)
                ->order('status desc,is_open desc,service_id asc')->find() ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ==================================================================
    // ⑨ 站内通知：列表 + 发公告
    // ==================================================================

    /** GET notice/list?view=inbox|sent&category=&is_read=&priority=&keyword=&date_from=&date_to=&page=&pageSize= */
    public function noticeList(array $p, int $adminId): array
    {
        $view = (string)($p['view'] ?? 'inbox');
        if (!in_array($view, ['inbox', 'sent'], true)) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', 'view 只能是 inbox 或 sent', [], 'view');
        }
        [$page, $pageSize] = V6RestSupport::pageParamsFromArray($p);
        if ($view === 'sent') {
            return $this->noticeSentList($p, $page, $pageSize);
        }
        if ($adminId <= 0) {
            return V6RestSupport::fail(401, 'UNAUTHORIZED', '未登录');
        }

        $degraded = [];
        $build = static function () use ($p, $adminId) {
            $q = Db::name('meishida_notice')->where('receiver_type', 'platform')->where('uid', $adminId);
            $cat = trim((string)($p['category'] ?? ''));
            if ($cat !== '') $q->where('category', $cat);
            if (isset($p['is_read']) && $p['is_read'] !== '' && $p['is_read'] !== null) {
                $q->where('is_read', (int)$p['is_read']);
            }
            if (isset($p['priority']) && $p['priority'] !== '' && $p['priority'] !== null) {
                $q->where('priority', (int)$p['priority']);
            }
            $kw = trim((string)($p['keyword'] ?? ''));
            if ($kw !== '') {
                $q->where(function ($sub) use ($kw) {
                    $sub->where('title', 'like', '%' . $kw . '%')->whereOr('content', 'like', '%' . $kw . '%');
                });
            }
            $from = trim((string)($p['date_from'] ?? ''));
            if ($from !== '') $q->where('create_time', '>=', $from . ' 00:00:00');
            $to = trim((string)($p['date_to'] ?? ''));
            if ($to !== '') $q->where('create_time', '<=', $to . ' 23:59:59');
            return $q;
        };

        try {
            $total = (int)$build()->count();
            $rows = $build()->order('notice_id desc')->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '站内通知暂不可用');
        }

        $summary = ['total' => $total, 'unread' => null, 'by_category' => []];
        try {
            $summary['unread'] = (int)Db::name('meishida_notice')
                ->where('receiver_type', 'platform')->where('uid', $adminId)->where('is_read', 0)->count();
            $cats = Db::name('meishida_notice')->where('receiver_type', 'platform')->where('uid', $adminId)
                ->field('category,COUNT(*) c')->group('category')->select()->toArray();
            foreach ($cats as $c) {
                $summary['by_category'][(string)$c['category']] = (int)$c['c'];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'notice_summary_unavailable';
        }

        $list = [];
        foreach ($rows as $r) {
            $cat = (string)($r['category'] ?? '');
            $pri = (int)($r['priority'] ?? 1);
            $list[] = [
                'notice_id' => (int)$r['notice_id'],
                'event_key' => (string)($r['event_key'] ?? ''),
                'type' => (string)($r['type'] ?? ''),
                'category' => $cat,
                'category_text' => V6RestSupport::enumText(self::NOTICE_CATEGORY_TEXT, $cat),
                'title' => (string)$r['title'],
                'content' => (string)$r['content'],
                'link' => (string)($r['link'] ?? ''),
                'biz_type' => (string)($r['biz_type'] ?? ''),
                'biz_id' => (string)($r['biz_id'] ?? ''),
                'priority' => $pri,
                'priority_text' => V6RestSupport::enumText(self::NOTICE_PRIORITY_TEXT, $pri),
                'is_read' => (int)$r['is_read'],
                'read_at' => V6RestSupport::dt($r['read_at'] ?? null),
                'mer_id' => (int)($r['mer_id'] ?? 0),
                'create_time' => V6RestSupport::dt($r['create_time'] ?? null),
            ];
        }

        return V6RestSupport::ok(V6Support::pageEnvelope($list, $total, $page, $pageSize, [
            'view' => 'inbox',
            'summary' => $summary,
        ]), $degraded);
    }

    /** 已发公告流水（eb_meishida_notice_publish，与老链 /sys/meishida/notice 同表） */
    private function noticeSentList(array $p, int $page, int $pageSize): array
    {
        $degraded = [];
        $build = static function () use ($p) {
            $q = Db::name('meishida_notice_publish');
            $kw = trim((string)($p['keyword'] ?? ''));
            if ($kw !== '') $q->where('title', 'like', '%' . $kw . '%');
            $from = trim((string)($p['date_from'] ?? ''));
            if ($from !== '') $q->where('create_time', '>=', $from . ' 00:00:00');
            $to = trim((string)($p['date_to'] ?? ''));
            if ($to !== '') $q->where('create_time', '<=', $to . ' 23:59:59');
            return $q;
        };
        try {
            $total = (int)$build()->count();
            $rows = $build()->order('publish_id desc')->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '公告流水暂不可用');
        }
        $list = [];
        foreach ($rows as $r) {
            $aud = (string)($r['audience'] ?? 'all');
            $type = (string)($r['type'] ?? 'system');
            $list[] = [
                'publish_id' => (int)$r['publish_id'],
                'admin_id' => (int)($r['admin_id'] ?? 0),
                'title' => (string)$r['title'],
                'content' => (string)($r['content'] ?? ''),
                'type' => $type,
                'type_text' => V6RestSupport::enumText(self::NOTICE_TYPE_TEXT, $type),
                'audience' => $aud,
                'audience_text' => V6RestSupport::enumText(self::NOTICE_AUDIENCE_TEXT, $aud),
                'target_uid' => (int)($r['target_uid'] ?? 0),
                'user_count' => V6RestSupport::intOrNull($r['user_count'] ?? null),
                'link' => (string)($r['link'] ?? ''),
                'create_time' => V6RestSupport::dt($r['create_time'] ?? null),
            ];
        }
        return V6RestSupport::ok(V6Support::pageEnvelope($list, $total, $page, $pageSize, [
            'view' => 'sent',
        ]), $degraded);
    }

    /**
     * POST notice/send
     * body: title=必填(1~100) content=必填(1~500) type=system|activity link=可选
     *       audience=all|role|merchant  role_ids=（audience=role 必填）  mer_ids=（audience=merchant 必填）
     *       request_id=幂等键(可选)
     * 收件口径（本批明确定义，见 01-接口契约 §9）：
     *   all      → 全部有效平台运营账号（receiver_type=platform，uid=admin_id）
     *   role     → 指定平台角色（eb_system_role.role_id）下的平台账号（receiver_type=platform）
     *   merchant → 指定商户的店主账号（receiver_type=user，uid=店主 uid，mer_id=商户）
     * 只落站内消息表，**不发微信/订阅消息、不群发全部买家**（未决口径见 05-风险与脱敏清单）
     */
    public function noticeSend(array $p, array $admin, int $adminId): array
    {
        $title = trim(strip_tags((string)($p['title'] ?? '')));
        $content = trim(strip_tags((string)($p['content'] ?? '')));
        $type = (string)($p['type'] ?? 'system');
        $link = trim((string)($p['link'] ?? ''));
        $audience = (string)($p['audience'] ?? '');

        if ($title === '') {
            return V6RestSupport::fail(400, 'PARAM_INVALID', '请填写公告标题', [], 'title');
        }
        if (mb_strlen($title) > 100) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', '公告标题不超过 100 字', [], 'title');
        }
        if ($content === '') {
            return V6RestSupport::fail(400, 'PARAM_INVALID', '请填写公告内容', [], 'content');
        }
        if (mb_strlen($content) > 500) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', '公告内容不超过 500 字', [], 'content');
        }
        if (!isset(self::NOTICE_TYPE_TEXT[$type])) $type = 'system';
        if ($link !== '' && strpos($link, '/') !== 0) $link = '/' . $link;
        if (!isset(self::NOTICE_AUDIENCE_TEXT[$audience])) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', 'audience 只能是 all、role 或 merchant', [], 'audience');
        }
        $roleIds = V6RestSupport::idList($p['role_ids'] ?? []);
        $merIds = V6RestSupport::idList($p['mer_ids'] ?? []);
        if ($audience === 'role' && !$roleIds) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', 'audience=role 时必须传 role_ids', [], 'role_ids');
        }
        if ($audience === 'merchant' && !$merIds) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', 'audience=merchant 时必须传 mer_ids', [], 'mer_ids');
        }

        $params = [
            'title' => $title, 'content' => $content, 'type' => $type, 'link' => $link,
            'audience' => $audience, 'role_ids' => $roleIds, 'mer_ids' => $merIds,
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];
        $ctx = V6RestSupport::auditCtx($admin, $adminId);

        $res = V6WriteSupport::run('notice.send', 'platform', $params, $meta, function () use ($title, $content, $type, $link, $audience, $roleIds, $merIds, $ctx) {
            return Db::transaction(function () use ($title, $content, $type, $link, $audience, $roleIds, $merIds, $ctx) {
                // 1) 解析收件人
                $receivers = $this->resolveReceivers($audience, $roleIds, $merIds);
                if (empty($receivers['rows'])) {
                    throw new V6WriteException(409, 'NO_RECIPIENT', '按当前条件没有可投递的收件人（账号/角色/商户均未命中）', [
                        'audience' => $audience,
                        'skipped_mers' => $receivers['skipped_mers'],
                    ]);
                }
                // 2) 发布流水（先写，拿 publish_id 做去重键）
                $publishId = (int)Db::name('meishida_notice_publish')->insertGetId([
                    'admin_id' => (int)($ctx['admin_id'] ?? 0),
                    'title' => mb_substr($title, 0, 100),
                    'type' => $type,
                    'content' => mb_substr($content, 0, 500),
                    'link' => mb_substr($link, 0, 255),
                    'audience' => $audience,
                    'target_uid' => 0,
                    'user_count' => count($receivers['rows']),
                    'create_time' => date('Y-m-d H:i:s'),
                ]);
                // 3) 站内消息批量落库（不触发微信/订阅消息）
                $now = date('Y-m-d H:i:s');
                $inserted = 0;
                foreach (array_chunk($receivers['rows'], 500) as $chunk) {
                    $batch = [];
                    foreach ($chunk as $one) {
                        $batch[] = [
                            'uid' => (int)$one['uid'],
                            'mer_id' => (int)$one['mer_id'],
                            'type' => mb_substr($type, 0, 32),
                            'title' => mb_substr($title, 0, 100),
                            'content' => mb_substr($content, 0, 500),
                            'link' => mb_substr($link, 0, 255),
                            'is_read' => 0,
                            'create_time' => $now,
                            'event_key' => 'notice_publish',
                            'receiver_type' => (string)$one['receiver_type'],
                            'category' => 'system',
                            'biz_type' => 'notice_publish',
                            'biz_id' => (string)$publishId,
                            'dedupe_key' => 'notice_publish:' . $publishId . ':' . $one['receiver_type'] . ':' . (int)$one['uid'] . ':' . (int)$one['mer_id'],
                            'priority' => 1,
                        ];
                    }
                    Db::name('meishida_notice')->insertAll($batch);
                    $inserted += count($batch);
                }
                $ok = V6RestSupport::audit('notice.send', $ctx, [
                    'target' => ['type' => 'notice_publish', 'id' => $publishId, 'sn' => (string)$publishId],
                    'after' => [
                        'title' => $title,
                        'type' => $type,
                        'audience' => $audience,
                        'role_ids' => $roleIds,
                        'mer_ids' => $merIds,
                        'notice_count' => $inserted,
                        'receiver_platform' => $receivers['platform_count'],
                        'receiver_merchant' => $receivers['merchant_count'],
                    ],
                    'remark' => '平台发公告：' . mb_substr($title, 0, 40) . '（' . (self::NOTICE_AUDIENCE_TEXT[$audience] ?? '')
                        . '，' . $inserted . ' 人）',
                    'result' => 1,
                ]);
                if (!$ok) {
                    throw new V6WriteException(500, 'AUDIT_WRITE_FAILED', '审计写入失败，已回滚本次公告，请稍后重试');
                }
                return ['data' => [
                    'publish_id' => $publishId,
                    'title' => $title,
                    'type' => $type,
                    'audience' => $audience,
                    'audience_text' => self::NOTICE_AUDIENCE_TEXT[$audience] ?? '',
                    'count' => $inserted,
                    'receiver_platform' => $receivers['platform_count'],
                    'receiver_merchant' => $receivers['merchant_count'],
                    'skipped_mers' => $receivers['skipped_mers'],
                    'missing_role_ids' => $receivers['missing_role_ids'],
                    'delivered' => 'station_only',
                    'wechat_pushed' => false,
                    'created_at' => $now,
                ]];
            });
        });

        return ['write' => true, 'http' => (int)$res['http'], 'body' => (array)$res['body'], 'replayed' => (bool)$res['replayed']];
    }

    /**
     * 收件人解析。
     * @return array{rows:array,platform_count:int,merchant_count:int,skipped_mers:array,missing_role_ids:array}
     */
    private function resolveReceivers(string $audience, array $roleIds, array $merIds): array
    {
        $rows = [];
        $platformCount = 0;
        $merchantCount = 0;
        $skipped = [];
        $missingRoles = [];
        $seen = [];

        if ($audience === 'all' || $audience === 'role') {
            $q = Db::name('system_admin')->where('status', 1)->where('is_del', 0);
            $admins = $q->field('admin_id,account,roles,level')->select()->toArray();
            if ($audience === 'role') {
                $wanted = array_flip($roleIds);
                $exists = [];
                try {
                    $exists = array_map('intval', Db::name('system_role')->whereIn('role_id', $roleIds)->column('role_id'));
                } catch (\Throwable $e) {
                    $exists = [];
                }
                foreach ($roleIds as $rid) {
                    if (!in_array($rid, $exists, true)) $missingRoles[] = $rid;
                }
            }
            foreach ($admins as $a) {
                if ($audience === 'role') {
                    $roles = array_map('intval', V6Support::toArray($a['roles'] ?? ''));
                    $hit = false;
                    foreach ($roleIds as $rid) {
                        if (in_array($rid, $roles, true)) {
                            $hit = true;
                            break;
                        }
                    }
                    // 超管（level=0）不按角色筛（其 roles 可能为空），由 all 命中
                    if (!$hit) continue;
                }
                $id = (int)$a['admin_id'];
                if ($id <= 0 || isset($seen['p' . $id])) continue;
                $seen['p' . $id] = true;
                $rows[] = ['receiver_type' => 'platform', 'uid' => $id, 'mer_id' => 0];
                $platformCount++;
            }
        }

        if ($audience === 'merchant') {
            /** @var NoticeRepository $noticeRepo */
            $noticeRepo = app()->make(NoticeRepository::class);
            foreach ($merIds as $merId) {
                $uids = [];
                try {
                    $uids = $noticeRepo->merchantRecipientUids($merId);
                } catch (\Throwable $e) {
                    $uids = [];
                }
                if (!$uids) {
                    $skipped[] = $merId;
                    continue;
                }
                foreach ($uids as $uid) {
                    $uid = (int)$uid;
                    $key = 'm' . $merId . '_' . $uid;
                    if ($uid <= 0 || isset($seen[$key])) continue;
                    $seen[$key] = true;
                    $rows[] = ['receiver_type' => 'user', 'uid' => $uid, 'mer_id' => $merId];
                    $merchantCount++;
                }
            }
        }

        return [
            'rows' => $rows,
            'platform_count' => $platformCount,
            'merchant_count' => $merchantCount,
            'skipped_mers' => $skipped,
            'missing_role_ids' => $missingRoles,
        ];
    }

    // ==================================================================
    // 内部小工具
    // ==================================================================

    /** 三态/开关型配置：仅 "1" 视为开启（与老链 cfgFlag 一致） */
    private function cfgFlag(string $key): bool
    {
        try {
            $v = Db::name('system_config_value')->where('config_key', $key)->where('mer_id', 0)->value('value');
            return (string)$v === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function prefix(): string
    {
        $prefix = (string)config('database.connections.mysql.prefix');
        return $prefix !== '' ? $prefix : 'eb_';
    }
}
