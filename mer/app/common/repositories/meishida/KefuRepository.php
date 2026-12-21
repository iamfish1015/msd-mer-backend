<?php
// +----------------------------------------------------------------------
// | 每食达二开：客服（D-547 / 阶段 8 J5）
// | 复用 CRMEB IM 内核：store_service / store_service_log /
// | store_service_user / store_service_reply；本刀不新增表。
// | 红线：只读统计，不改价格/库存/订单；离线留言仍落 IM 日志。
// | V5（2026-12-17，v5-be）：平台队列/商户队列拆分与超时监控；
// |   商户会话超时口径：unread>0 且 wait_minutes > 阈值（默认 120，可经 query/config 覆盖）；
// |   平台队列不参与超时；平台查看商户会话默认只读监控（不清商户未读）；不新增表。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\model\store\service\StoreServiceLog;
use app\common\repositories\store\service\StoreServiceUserRepository;
use app\common\services\meishida\ImMessageService;
use app\common\services\meishida\KefuNotifyService;
use app\common\services\meishida\RatingVisibilityService;
use crmeb\services\SwooleTaskService;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class KefuRepository
{
    const PLATFORM_MER = 0;
    const PLATFORM_ACCOUNT = 'msd_platform';
    const SERVICE = 'store_service';
    const LOG = 'store_service_log';
    const SESSION = 'store_service_user';
    const PHRASE = 'store_service_reply';
    const MERCHANT = 'merchant';
    const USER = 'user';

    /* V5：超时/角色/配置键（配置读取走 eb_system_config_value，缺省即默认值，无需先建行） */
    const ACTOR_PLATFORM = 'platform';
    const ACTOR_MERCHANT = 'merchant';
    const MERCHANT_HISTORY_QUEUE = 'merchant_history';
    const DEFAULT_OVERDUE_MINUTES = 120;
    const CONFIG_OVERDUE_MINUTES = 'msd_kefu_overdue_minutes';
    const CONFIG_PLATFORM_REPLY_MERCHANT = 'msd_kefu_platform_reply_merchant';

    /* ------------------------------------------------------------------
     * 平台配置台
     * ------------------------------------------------------------------ */

    /** 平台客服账号（幂等） */
    public function platformService(): array
    {
        $row = Db::name(self::SERVICE)->where('mer_id', self::PLATFORM_MER)
            ->where('account', self::PLATFORM_ACCOUNT)->where('is_del', 0)->find();
        if (!$row) {
            app()->make(ImMessageService::class)->ensurePlatformService();
            $row = Db::name(self::SERVICE)->where('mer_id', self::PLATFORM_MER)
                ->where('account', self::PLATFORM_ACCOUNT)->where('is_del', 0)->find();
        }
        return $row ?: [];
    }

    /**
     * 概览：会话、待回复、今日消息、今日回复、客服账号、商户。
     * V5：平台/商户待回拆分；商户待回仅统计 **有效 active 商户**（eb_merchant 存在且 is_del=0）；
     *     已删除/不存在商户的历史未读单列 merchant_history_unread_sessions（不参与超时/待回）。
     */
    public function overview(int $threshold = 0): array
    {
        $p = $this->prefix();
        $threshold = $this->resolveOverdueThreshold($threshold);
        $today = date('Y-m-d 00:00:00');
        $agg = Db::query("SELECT mer_id, uid, SUM(service_unread) unread, MAX(last_time) last_time FROM {$p}store_service_user GROUP BY mer_id, uid");
        $active = $this->activeMerchantMap();
        $now = time();
        $total = 0;
        $unread = 0;
        $platformUnread = 0;
        $merchantUnread = 0;
        $merchantHistoryUnread = 0;
        $merchantUnreadMsgs = 0;
        $merchantHistoryUnreadMsgs = 0;
        $overdue = 0;
        foreach ($agg as $row) {
            $total++;
            $u = (int)($row['unread'] ?? 0);
            if ($u <= 0) continue;
            $unread++;
            $mid = (int)$row['mer_id'];
            if ($mid === self::PLATFORM_MER) {
                $platformUnread++;
                continue;
            }
            if (isset($active[$mid])) {
                $merchantUnread++;
                $merchantUnreadMsgs += $u;
                if ($this->waitMinutes((string)($row['last_time'] ?? ''), $now) > $threshold) $overdue++;
            } else {
                // 已删除/不存在的商户：历史未读，仅展示，不计入商户待回/超时
                $merchantHistoryUnread++;
                $merchantHistoryUnreadMsgs += $u;
            }
        }
        $todayMessages = (int)Db::name(self::LOG)->where('create_time', '>=', $today)->count();
        $todayReplies = (int)Db::name(self::LOG)->where('create_time', '>=', $today)->where('send_type', 1)->count();
        $serviceTotal = (int)Db::name(self::SERVICE)->where('is_del', 0)->count();
        $serviceOnline = (int)Db::name(self::SERVICE)->where('is_del', 0)
            ->where('is_open', 1)->where('status', 1)->count();
        $merchantTotal = (int)Db::name(self::MERCHANT)->where('is_del', 0)->count();
        return [
            'total_sessions' => $total,
            'unread_sessions' => $unread,
            'today_messages' => $todayMessages,
            'today_replies' => $todayReplies,
            'service_total' => $serviceTotal,
            'service_online' => $serviceOnline,
            'merchant_total' => $merchantTotal,
            'platform_unread_sessions' => $platformUnread,
            'merchant_unread_sessions' => $merchantUnread,
            'merchant_history_unread_sessions' => $merchantHistoryUnread,
            'overdue_sessions' => $overdue,
            'overdue_threshold_minutes' => $threshold,
            'merchant_unread_messages' => $merchantUnreadMsgs,
            'merchant_history_unread_messages' => $merchantHistoryUnreadMsgs,
        ];
    }

    /** 客服账号列表：平台行置顶 + 商家行 */
    public function services(array $where, int $page, int $limit): array
    {
        $keyword = trim((string)($where['keyword'] ?? ''));
        $q = Db::name(self::MERCHANT)->where('is_del', 0)->field('mer_id,mer_name,mer_avatar');
        if ($keyword !== '') $q->whereLike('mer_name', "%{$keyword}%");
        $count = (clone $q)->count();
        $merchants = $q->order('mer_id ASC')->page($page, $limit)->select()->toArray();
        $merIds = array_column($merchants, 'mer_id');

        $services = [];
        $aggs = [];
        if ($merIds) {
            $rows = Db::name(self::SERVICE)->whereIn('mer_id', $merIds)->where('is_del', 0)
                ->order('status DESC, is_open DESC, service_id ASC')->select()->toArray();
            foreach ($rows as $row) {
                $mid = (int)$row['mer_id'];
                if (!isset($services[$mid])) $services[$mid] = $row;
            }
            $aggRows = Db::name(self::SESSION)->whereIn('mer_id', $merIds)
                ->field('mer_id,COUNT(DISTINCT uid) AS session_count,SUM(service_unread) AS unread,MAX(last_time) AS last_time')
                ->group('mer_id')->select()->toArray();
            foreach ($aggRows as $row) $aggs[(int)$row['mer_id']] = $row;
        }

        $list = [];
        foreach ($merchants as $m) {
            $mid = (int)$m['mer_id'];
            $s = $services[$mid] ?? [];
            $a = $aggs[$mid] ?? [];
            $list[] = [
                'mer_id' => $mid,
                'mer_name' => (string)$m['mer_name'],
                'mer_avatar' => (string)$m['mer_avatar'],
                'is_platform' => false,
                'service_id' => (int)($s['service_id'] ?? 0),
                'account' => (string)($s['account'] ?? ''),
                'uid' => (int)($s['uid'] ?? 0),
                'is_open' => (int)($s['is_open'] ?? 0),
                'status' => (int)($s['status'] ?? 0),
                'session_count' => (int)($a['session_count'] ?? 0),
                'unread' => (int)($a['unread'] ?? 0),
                'last_time' => (string)($a['last_time'] ?? ''),
            ];
        }

        if ($page == 1) {
            $platform = $this->platformService();
            $pa = Db::name(self::SESSION)->where('mer_id', self::PLATFORM_MER)
                ->field('COUNT(DISTINCT uid) AS session_count,SUM(service_unread) AS unread,MAX(last_time) AS last_time')
                ->find() ?: [];
            array_unshift($list, [
                'mer_id' => self::PLATFORM_MER,
                'mer_name' => '每食达平台客服',
                'mer_avatar' => $this->platformAvatar(),
                'is_platform' => true,
                'service_id' => (int)($platform['service_id'] ?? 0),
                'account' => (string)($platform['account'] ?? self::PLATFORM_ACCOUNT),
                'uid' => (int)($platform['uid'] ?? 0),
                'is_open' => (int)($platform['is_open'] ?? 0),
                'status' => (int)($platform['status'] ?? 0),
                'session_count' => (int)($pa['session_count'] ?? 0),
                'unread' => (int)($pa['unread'] ?? 0),
                'last_time' => (string)($pa['last_time'] ?? ''),
            ]);
            $count++;
        }

        return ['list' => $list, 'count' => $count];
    }

    /** 开通客服账号（0=平台） */
    public function enableService(int $merId): array
    {
        $svc = app()->make(ImMessageService::class);
        if ($merId === self::PLATFORM_MER) return $svc->ensurePlatformService();
        if ($merId < 0) throw new ValidateException('商户参数错误');
        return $svc->ensureService($merId);
    }

    /** 启停客服账号（is_open PC登录 / status 接待） */
    public function toggleService(int $serviceId, string $field, int $value): array
    {
        if (!in_array($field, ['is_open', 'status'], true)) throw new ValidateException('不支持的字段');
        $service = Db::name(self::SERVICE)->where('service_id', $serviceId)->where('is_del', 0)->find();
        if (!$service) throw new ValidateException('客服账号不存在');
        if ((int)$service['mer_id'] === self::PLATFORM_MER && $field === 'status' && $value === 0) {
            throw new ValidateException('平台客服不可停用接待');
        }
        Db::name(self::SERVICE)->where('service_id', $serviceId)->update([$field => $value ? 1 : 0]);
        return ['service_id' => $serviceId, 'field' => $field, 'value' => $value ? 1 : 0];
    }

    /**
     * 会话列表（按 mer_id + uid 聚合）。
     * V5：queue=platform|merchant、overdue=1（仅商户会话）、overdue_threshold_minutes；
     * 行新增 buyer_name/overdue/wait_minutes/queue；未读优先 + 最近时间倒序。
     */
    public function sessions(array $where, int $page, int $limit, int $threshold = 0, array $opts = []): array
    {
        $p = $this->prefix();
        $threshold = $this->resolveOverdueThreshold($threshold);
        $conds = ['1=1'];
        $bind = [];
        $having = [];
        $havingBind = [];
        $activeExpr = "EXISTS (SELECT 1 FROM {$p}merchant m WHERE m.mer_id = su.mer_id AND m.is_del = 0)";
        $queue = (string)($where['queue'] ?? '');
        $hasMerId = isset($where['mer_id']) && $where['mer_id'] !== '' && $where['mer_id'] !== null;
        if ($hasMerId) {
            $conds[] = 'su.mer_id = ?';
            $bind[] = (int)$where['mer_id'];
        } elseif ($queue === self::ACTOR_PLATFORM) {
            $conds[] = 'su.mer_id = 0';
        } elseif ($queue === self::ACTOR_MERCHANT) {
            // V5：平台商户队列默认仅 active 商户（已删/不存在商户走 queue=merchant_history）
            $conds[] = 'su.mer_id > 0';
            $conds[] = $activeExpr;
        } elseif ($queue === self::MERCHANT_HISTORY_QUEUE) {
            // V5：历史/失效商户队列（只读；不参与待回/超时）
            $conds[] = 'su.mer_id > 0';
            $conds[] = 'NOT ' . $activeExpr;
        }
        if (!empty($where['only_unread'])) $conds[] = 'su.service_unread > 0';
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $conds[] = '(u.nickname LIKE ? OR u.phone LIKE ?)';
            $bind[] = "%{$keyword}%";
            $bind[] = "%{$keyword}%";
        }
        // 超时筛选：仅商户会话；unread>0 且 last_time 早于阈值（与 wait_minutes > threshold 等价）
        if (!empty($where['overdue'])) {
            $conds[] = 'su.mer_id > 0';
            $conds[] = $activeExpr;
            $having[] = 'SUM(su.service_unread) > 0';
            $having[] = 'MAX(su.last_time) < ?';
            $havingBind[] = date('Y-m-d H:i:s', time() - $threshold * 60);
        }
        $whereSql = implode(' AND ', $conds);
        $havingSql = $having ? (' HAVING ' . implode(' AND ', $having)) : '';
        $allBind = array_merge($bind, $havingBind);
        $countSql = "SELECT COUNT(*) c FROM (SELECT su.mer_id, su.uid FROM {$p}store_service_user su "
            . "LEFT JOIN {$p}user u ON u.uid = su.uid WHERE {$whereSql} GROUP BY su.mer_id, su.uid{$havingSql}) t";
        $count = (int)(Db::query($countSql, $allBind)[0]['c'] ?? 0);

        $offset = max(0, ($page - 1) * $limit);
        $limit = max(1, min(100, $limit));
        $listSql = "SELECT su.mer_id, su.uid, SUM(su.service_unread) unread, SUM(su.user_unread) user_unread, "
            . "MAX(su.last_log_id) last_log_id, MAX(su.last_time) last_time, COUNT(*) service_count, "
            . "MAX(u.nickname) nickname, MAX(u.avatar) avatar "
            . "FROM {$p}store_service_user su LEFT JOIN {$p}user u ON u.uid = su.uid "
            . "WHERE {$whereSql} GROUP BY su.mer_id, su.uid{$havingSql} "
            . "ORDER BY (SUM(su.service_unread) > 0) DESC, MAX(su.last_time) DESC, su.uid ASC LIMIT {$offset},{$limit}";
        $rows = Db::query($listSql, $allBind);
        $list = $this->decorateSessions($rows, $threshold, $opts);
        return ['list' => $list, 'count' => $count];
    }

    /**
     * 会话历史（后台/商家）。
     * V5 已读规则：
     *  - 平台队列（mer_id=0，平台查看）：默认置已读；readonly=1 只看不置已读；mark_read=1 强制置已读。
     *  - 商户队列（mer_id>0，平台查看）：默认只读监控，不清商户未读；mark_read=1 才置已读。
     *  - 商户端（PC/小程序，actor=merchant）：打开即置已读（旧行为）。
     * 返回附加 unread（请求后剩余未读）/marked_read/readonly。
     */
    public function history(int $merId, int $uid, int $page, int $limit, array $opts = []): array
    {
        if (!$this->sessionExists($merId, $uid)) throw new ValidateException('会话不存在');
        $actor = (string)($opts['actor'] ?? self::ACTOR_MERCHANT);
        $readonly = !empty($opts['readonly']);
        if (array_key_exists('mark_read', $opts) && !$opts['mark_read']) $readonly = true;
        $forceMark = array_key_exists('mark_read', $opts) && !empty($opts['mark_read']);
        $isActive = ($merId === self::PLATFORM_MER) || isset($this->activeMerchantMap()[$merId]);
        // 历史/失效商户会话：只读查看；不允许平台通过 mark_read=1 改商户未读（仅 active 商户可置已读）
        if ($forceMark && $actor === self::ACTOR_PLATFORM && $merId > 0 && !$isActive) {
            throw new ValidateException('历史商户会话仅查看，不能标记已读');
        }
        if ($readonly) {
            $shouldMark = false;
        } elseif ($forceMark) {
            $shouldMark = true;
        } elseif ($actor === self::ACTOR_PLATFORM && $merId > 0) {
            $shouldMark = false;
        } else {
            $shouldMark = true;
        }
        if ($shouldMark) $this->markServiceRead($merId, $uid);
        $unreadAfter = $shouldMark
            ? 0
            : (int)Db::name(self::SESSION)->where('mer_id', $merId)->where('uid', $uid)->sum('service_unread');
        $limit = max(1, min(100, $limit));
        $query = Db::name(self::LOG)->where('mer_id', $merId)->where('uid', $uid);
        $count = (clone $query)->count();
        $rows = $query->order('service_log_id DESC')->page($page, $limit)->select()->toArray();
        $rows = array_reverse($rows);
        $serviceNames = $this->serviceNames(array_column($rows, 'service_id'));
        foreach ($rows as &$row) {
            $sid = (int)$row['service_id'];
            $row['service_name'] = $serviceNames[$sid] ?? ($merId === 0 ? '平台客服' : '商家客服');
            $row['send_time'] = strtotime((string)$row['create_time']);
        }
        unset($row);
        return [
            'list' => $rows,
            'count' => $count,
            'unread' => $unreadAfter,
            'marked_read' => $shouldMark,
            'readonly' => !$shouldMark,
        ];
    }

    /** 后台/商家回复（V5：平台默认不得代回商户会话，可由配置放开） */
    public function reply(int $merId, int $uid, string $content, int $serviceId = 0, string $actor = self::ACTOR_MERCHANT): array
    {
        if ($actor === self::ACTOR_PLATFORM && $merId > 0) {
            $isActive = isset($this->activeMerchantMap()[$merId]);
            if (!$isActive) throw new ValidateException('历史商户会话仅查看，不能回复');
            if (!$this->cfgFlag(self::CONFIG_PLATFORM_REPLY_MERCHANT)) {
                throw new ValidateException('该会话由商家回复，平台仅查看');
            }
        }
        if (!$this->sessionExists($merId, $uid)) throw new ValidateException('会话不存在');
        $content = trim(strip_tags($content));
        if ($content === '') throw new ValidateException('请输入回复内容');
        if (mb_strlen($content) > 180) throw new ValidateException('回复内容不超过 180 字');
        $res = app()->make(ImMessageService::class)->serviceReply($merId, $uid, $content, $serviceId);
        if (empty($res['sent'])) throw new ValidateException('回复失败，请稍后重试');
        $this->markServiceRead($merId, $uid);
        return $res;
    }

    /** 常用语列表 */
    public function phrases(array $where, int $page, int $limit): array
    {
        $merId = (int)($where['mer_id'] ?? self::PLATFORM_MER);
        $q = Db::name(self::PHRASE)->where('mer_id', $merId);
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') $q->whereLike('keyword', "%{$keyword}%");
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $q->where('status', (int)$where['status']);
        }
        $count = (clone $q)->count();
        $list = $q->order('service_reply_id DESC')->page($page, $limit)->select()->toArray();
        return ['list' => $list, 'count' => $count];
    }

    /** 保存常用语（仅平台 mer_id=0） */
    public function phraseSave(array $data): array
    {
        $id = (int)($data['service_reply_id'] ?? 0);
        $keyword = trim((string)($data['keyword'] ?? ''));
        $content = trim((string)($data['content'] ?? ''));
        $status = (int)($data['status'] ?? 1) ? 1 : 0;
        if ($keyword === '') throw new ValidateException('请输入关键字');
        if (mb_strlen($keyword) > 64) throw new ValidateException('关键字不超过 64 字');
        if ($content === '') throw new ValidateException('请输入回复内容');
        if (mb_strlen($content) > 512) throw new ValidateException('回复内容不超过 512 字');
        $dup = Db::name(self::PHRASE)->where('mer_id', self::PLATFORM_MER)->where('keyword', $keyword);
        if ($id > 0) $dup->where('service_reply_id', '<>', $id);
        if ($dup->count()) throw new ValidateException('关键字已存在');

        if ($id > 0) {
            $exists = Db::name(self::PHRASE)->where('service_reply_id', $id)
                ->where('mer_id', self::PLATFORM_MER)->find();
            if (!$exists) throw new ValidateException('常用语不存在');
            Db::name(self::PHRASE)->where('service_reply_id', $id)->update([
                'keyword' => $keyword, 'content' => $content, 'status' => $status,
            ]);
            return ['service_reply_id' => $id, 'updated' => true];
        }
        $newId = (int)Db::name(self::PHRASE)->insertGetId([
            'mer_id' => self::PLATFORM_MER,
            'type' => 1,
            'keyword' => $keyword,
            'content' => $content,
            'status' => $status,
        ]);
        return ['service_reply_id' => $newId, 'created' => true];
    }

    /** 删除常用语（仅平台） */
    public function phraseRemove(int $id): array
    {
        $exists = Db::name(self::PHRASE)->where('service_reply_id', $id)
            ->where('mer_id', self::PLATFORM_MER)->find();
        if (!$exists) throw new ValidateException('常用语不存在');
        Db::name(self::PHRASE)->where('service_reply_id', $id)->delete();
        return ['service_reply_id' => $id, 'deleted' => true];
    }

    /** 近 N 日客服工作量 */
    public function workload(int $days = 7): array
    {
        $days = max(1, min(30, $days));
        $since = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        $replies = Db::name(self::LOG)->where('send_type', 1)->where('create_time', '>=', $since)
            ->field('mer_id,COUNT(*) AS reply_count')->group('mer_id')->select()->toArray();
        $sessions = Db::name(self::SESSION)->field('mer_id,COUNT(DISTINCT uid) AS session_count,SUM(service_unread) AS unread,MAX(last_time) AS last_time')
            ->group('mer_id')->select()->toArray();
        $replyMap = [];
        foreach ($replies as $r) $replyMap[(int)$r['mer_id']] = (int)$r['reply_count'];
        $sessionMap = [];
        foreach ($sessions as $s) $sessionMap[(int)$s['mer_id']] = $s;
        $merIds = array_unique(array_merge(array_keys($replyMap), array_keys($sessionMap)));
        $names = [];
        $realIds = array_values(array_filter($merIds, fn($id) => $id > 0));
        if ($realIds) {
            $names = Db::name(self::MERCHANT)->whereIn('mer_id', $realIds)->column('mer_name', 'mer_id');
        }
        $list = [];
        foreach ($merIds as $mid) {
            $s = $sessionMap[$mid] ?? [];
            $list[] = [
                'mer_id' => (int)$mid,
                'mer_name' => $mid === 0 ? '每食达平台客服' : (string)($names[$mid] ?? ('商户#' . $mid)),
                'reply_count' => (int)($replyMap[$mid] ?? 0),
                'session_count' => (int)($s['session_count'] ?? 0),
                'unread' => (int)($s['unread'] ?? 0),
                'last_time' => (string)($s['last_time'] ?? ''),
            ];
        }
        usort($list, function ($a, $b) {
            if ($a['mer_id'] === 0) return -1;
            if ($b['mer_id'] === 0) return 1;
            if ($a['reply_count'] !== $b['reply_count']) return $b['reply_count'] <=> $a['reply_count'];
            return $b['session_count'] <=> $a['session_count'];
        });
        return ['days' => $days, 'since' => $since, 'list' => array_slice($list, 0, 20)];
    }

    /* ------------------------------------------------------------------
     * 买家 C 端（HTTP，不依赖 WebSocket）
     * ------------------------------------------------------------------ */

    /** 买家入口信息 */
    public function buyerEntry(int $merId): array
    {
        if ($merId < 0) throw new ValidateException('商户参数错误');
        if ($merId === self::PLATFORM_MER) {
            $service = $this->platformService();
            $config = systemConfig(['site_logo', 'site_name']);
            $online = !empty($service) && (int)$service['is_open'] === 1 && (int)$service['status'] === 1;
            $busy = !empty($service) && (int)$service['is_open'] === 1 && (int)$service['status'] !== 1;
            return [
                'mer_id' => 0,
                'name' => (string)($config['site_name'] ?? '每食达平台客服'),
                'avatar' => (string)($config['site_logo'] ?? ''),
                'service_id' => (int)($service['service_id'] ?? 0),
                'online' => $online,
                'status_key' => $online ? 'online' : ($busy ? 'busy' : 'offline'),
                'status_text' => $online ? '在线' : ($busy ? '忙碌' : '离线'),
                'notice' => '平台客服在线时间 08:30-18:00；非工作时间可留言',
            ];
        }
        $merchant = Db::name(self::MERCHANT)->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$merchant) throw new ValidateException('商户不存在');
        $service = $this->pickService($merId, false);
        $online = !empty($service) && (int)$service['is_open'] === 1 && (int)$service['status'] === 1;
        $busy = !empty($service) && (int)$service['is_open'] === 1 && (int)$service['status'] !== 1;
        return [
            'mer_id' => $merId,
            'name' => (string)$merchant['mer_name'],
            'avatar' => (string)$merchant['mer_avatar'],
            'service_id' => (int)($service['service_id'] ?? 0),
            'online' => $online,
            'status_key' => $online ? 'online' : ($busy ? 'busy' : 'offline'),
            'status_text' => $online ? '在线' : ($busy ? '忙碌' : '离线'),
            // D-736 会话页头部：店铺分（商品描述评分），无数值时回退 5.0；评分展示关闭时置空（2026-12-14）
            'score' => RatingVisibilityService::enabled() ? number_format((float)($merchant['product_score'] ?? 5), 1) : '',
            'notice' => $online
                ? '客服在线，直接留言即可'
                : '客服暂未在线，留言后会尽快回复',
        ];
    }

    /** 买家历史（只清买家未读） */
    public function buyerHistory(int $merId, int $uid, int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $rows = Db::name(self::LOG)->where('mer_id', $merId)->where('uid', $uid)
            ->order('service_log_id DESC')->limit($limit)->select()->toArray();
        $rows = array_reverse($rows);
        Db::name(self::LOG)->where('mer_id', $merId)->where('uid', $uid)
            ->where('send_type', 1)->update(['type' => 1]);
        Db::name(self::SESSION)->where('mer_id', $merId)->where('uid', $uid)
            ->update(['user_unread' => 0]);
        // V5：买家已读客服回复后，同步把该会话的「客服回复提醒」站内通知置已读（防角标残留）
        try {
            app()->make(NoticeRepository::class)->markKefuRead($uid, $merId);
        } catch (\Throwable $e) {
            Log::warning('V5 kefu notice sync fail: ' . $e->getMessage());
        }
        $serviceNames = $this->serviceNames(array_column($rows, 'service_id'));
        foreach ($rows as &$row) {
            $sid = (int)$row['service_id'];
            $row['service_name'] = $serviceNames[$sid] ?? ($merId === 0 ? '平台客服' : '商家客服');
            $row['send_time'] = strtotime((string)$row['create_time']);
        }
        unset($row);
        return ['list' => $rows, 'mer_id' => $merId];
    }

    /** 买家会话列表（消息中心：按 mer_id 聚合最近会话） */
    public function buyerSessions(int $uid, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $rows = Db::name(self::SESSION)->where('uid', $uid)
            ->field('mer_id, MAX(last_log_id) AS last_log_id, MAX(last_time) AS last_time, SUM(user_unread) AS user_unread')
            ->group('mer_id')->order('last_time DESC')->limit($limit)->select()->toArray();

        $merIds = [];
        foreach ($rows as $r) {
            $mid = (int)$r['mer_id'];
            if ($mid > 0) $merIds[] = $mid;
        }
        $merchants = [];
        if ($merIds) {
            $list = Db::name(self::MERCHANT)->whereIn('mer_id', array_values(array_unique($merIds)))
                ->field('mer_id,mer_name,mer_avatar')->select()->toArray();
            foreach ($list as $m) $merchants[(int)$m['mer_id']] = $m;
        }

        $logIds = array_values(array_filter(array_map('intval', array_column($rows, 'last_log_id'))));
        $logs = [];
        if ($logIds) {
            $list = Db::name(self::LOG)->whereIn('service_log_id', $logIds)->select()->toArray();
            foreach ($list as $l) $logs[(int)$l['service_log_id']] = $l;
        }

        $out = [];
        $platform = null;
        foreach ($rows as $r) {
            $mid = (int)$r['mer_id'];
            $m = $merchants[$mid] ?? [];
            $last = $logs[(int)$r['last_log_id']] ?? [];
            $item = [
                'mer_id' => $mid,
                'name' => $mid === 0 ? '每食达平台客服' : (string)($m['mer_name'] ?? ('商户#' . $mid)),
                'avatar' => $mid === 0 ? $this->platformAvatar() : (string)($m['mer_avatar'] ?? ''),
                'is_platform' => $mid === 0,
                'last_message' => $this->preview($last) ?: ($mid === 0 ? '在线为您服务' : ''),
                'last_time' => (string)($r['last_time'] ?? ''),
                'unread' => (int)($r['user_unread'] ?? 0),
                // 2026-12-22：消息中心最后一条用的消息 id（AI 自动回复标识回读用）
                'last_log_id' => (int)($r['last_log_id'] ?? 0),
            ];
            if ($mid === 0) $platform = $item; else $out[] = $item;
        }
        if (!$platform) {
            $platform = [
                'mer_id' => 0,
                'name' => '每食达平台客服',
                'avatar' => $this->platformAvatar(),
                'is_platform' => true,
                'last_message' => '在线为您服务',
                'last_time' => '',
                'unread' => 0,
            ];
        }
        array_unshift($out, $platform);
        return ['list' => $out];
    }

    /** 买家可用常用语（平台 + 当前商户） */
    public function buyerPhrases(int $merId): array
    {
        $merIds = [self::PLATFORM_MER];
        if ($merId > 0) $merIds[] = $merId;
        $list = Db::name(self::PHRASE)->whereIn('mer_id', $merIds)->where('status', 1)
            ->field('service_reply_id,mer_id,keyword,content')
            ->order('mer_id ASC, service_reply_id DESC')->limit(50)->select()->toArray();
        return ['list' => $list];
    }

    /** 买家发送（离线也落库） */
    public function buyerSend(int $merId, int $uid, string $content): array
    {
        if ($merId < 0) throw new ValidateException('商户参数错误');
        if ($merId > 0 && !Db::name(self::MERCHANT)->where('mer_id', $merId)->where('is_del', 0)->count()) {
            throw new ValidateException('商户不存在');
        }
        $content = trim(strip_tags($content));
        if ($content === '') throw new ValidateException('请输入留言内容');
        if (mb_strlen($content) > 180) throw new ValidateException('留言不超过 180 字');
        $cacheKey = 'msd_kefu_send_' . $uid . '_' . $merId;
        if (Cache::get($cacheKey)) throw new ValidateException('发送太频繁，请稍后再试');
        Cache::set($cacheKey, 1, 3);

        $service = $this->pickService($merId, true) ?: $this->pickService($merId, false);
        if (!$service) {
            $merId === self::PLATFORM_MER
                ? app()->make(ImMessageService::class)->ensurePlatformService()
                : app()->make(ImMessageService::class)->ensureService($merId);
            $service = $this->pickService($merId, false);
        }
        if (!$service) throw new ValidateException('该商户暂未开通客服，请稍后再试');

        $logId = 0;
        Db::transaction(function () use ($merId, $uid, $content, $service, &$logId) {
            $logId = (int)Db::name(self::LOG)->insertGetId([
                'mer_id' => $merId,
                'msn' => $content,
                'uid' => $uid,
                'service_id' => (int)$service['service_id'],
                'create_time' => date('Y-m-d H:i:s'),
                'type' => 0,
                'service_type' => 0,
                'remind' => 0,
                'send_type' => 0,
                'msn_type' => 1,
            ]);
            $log = StoreServiceLog::find($logId);
            if ($log) app()->make(StoreServiceUserRepository::class)->updateInfo($log, true);
        });

        $log = StoreServiceLog::find($logId);
        if ($log) {
            try {
                $log->setRelation('user', $log->getRelation('user', true));
                $data = $log->toArray();
                $data['send_time'] = strtotime((string)$log->create_time);
                $data['send_date'] = date('H:i', strtotime((string)$log->create_time));
                if ((int)$service['uid'] > 0) {
                    SwooleTaskService::chatToService(['uid' => (int)$service['uid'], 'data' => $data, 'except' => []]);
                }
            } catch (\Throwable $e) {
                Log::warning('D547 kefu push fail: ' . $e->getMessage());
            }
        }

        // V5：新买家消息 → 商户提醒（默认关闭的干跑开关；不发微信、不改未读/站内信；异常内吞不阻断发送）
        try {
            app()->make(KefuNotifyService::class)->merchantNewMessage($merId, $uid, $content, $logId);
        } catch (\Throwable $e) {
            Log::warning('V5 kefu merchant notify fail: ' . $e->getMessage());
        }

        // 2026-12-22「AI 自动回复全开放」：买家消息落库后异步触发 AI 自动回复判定。
        // 只投队列、不等结果：AI 生成/三道闸/发送全部在队列任务里做，买家发消息不卡顿；
        // 队列不可用/任务异常都内吞，绝不影响买家发送与人工回复主流程。
        try {
            \think\facade\Queue::push(\crmeb\jobs\KefuAutoReplyJob::class, [
                'mer_id' => $merId,
                'uid' => $uid,
                'buyer_log_id' => $logId,
                'content' => $content,
            ]);
        } catch (\Throwable $e) {
            Log::warning('kefu autoreply enqueue fail: ' . $e->getMessage());
        }

        return [
            'service_log_id' => $logId,
            'mer_id' => $merId,
            'uid' => $uid,
            'msn' => $content,
            'msn_type' => 1,
            'send_type' => 0,
            'sender_type' => 'buyer',
            'service_id' => (int)$service['service_id'],
            'create_time' => date('Y-m-d H:i:s'),
        ];
    }

    /** 商家可用常用语（平台 + 本店） */
    public function merchantPhrases(int $merId): array
    {
        $list = Db::name(self::PHRASE)->whereIn('mer_id', [0, $merId])->where('status', 1)
            ->order('mer_id ASC, service_reply_id DESC')->limit(50)->select()->toArray();
        return ['list' => $list];
    }

    /* ------------------------------------------------------------------
     * V5：平台/商户/买家未读汇总（消息中心跨端统一口径）
     * ------------------------------------------------------------------ */

    /** 当前生效的超时阈值（分钟）：query override > 配置 msd_kefu_overdue_minutes > 默认 120；1..10080（7 天） */
    public function resolveOverdueThreshold(int $override = 0): int
    {
        $v = $override > 0 ? $override : (int)systemConfig(self::CONFIG_OVERDUE_MINUTES);
        if ($v <= 0) $v = self::DEFAULT_OVERDUE_MINUTES;
        return max(1, min(10080, $v));
    }

    /**
     * 商户下拉（平台客服台）：有客服会话的商户 + 未读/超时会话数（V5）。
     * 排序：超时会话多→未读会话多→mer_id 升序；空商户不返回。
     */
    public function merchantList(array $where = [], int $threshold = 0): array
    {
        $p = $this->prefix();
        $threshold = $this->resolveOverdueThreshold($threshold);
        $rows = Db::query("SELECT mer_id, uid, SUM(service_unread) unread, MAX(last_time) last_time "
            . "FROM {$p}store_service_user WHERE mer_id > 0 GROUP BY mer_id, uid");
        $stats = [];
        $now = time();
        foreach ($rows as $row) {
            $mid = (int)$row['mer_id'];
            if ($mid <= 0) continue;
            if (!isset($stats[$mid])) {
                $stats[$mid] = [
                    'unread_sessions' => 0, 'overdue_sessions' => 0, 'unread' => 0,
                    'session_count' => 0, 'last_time' => '',
                ];
            }
            $u = (int)($row['unread'] ?? 0);
            $lt = (string)($row['last_time'] ?? '');
            $stats[$mid]['session_count']++;
            if ($lt > $stats[$mid]['last_time']) $stats[$mid]['last_time'] = $lt;
            if ($u > 0) {
                $stats[$mid]['unread_sessions']++;
                $stats[$mid]['unread'] += $u;
                if ($this->waitMinutes($lt, $now) > $threshold) $stats[$mid]['overdue_sessions']++;
            }
        }
        if (!$stats) return [];
        $names = Db::name(self::MERCHANT)->whereIn('mer_id', array_keys($stats))->where('is_del', 0)
            ->column('mer_name', 'mer_id');
        $keyword = trim((string)($where['keyword'] ?? ''));
        $list = [];
        foreach ($stats as $mid => $s) {
            $name = (string)($names[$mid] ?? '');
            if ($name === '') continue; // 商户不存在/已删除：下拉不展示
            if ($keyword !== '' && mb_stripos($name, $keyword) === false) continue;
            $list[] = [
                'mer_id' => $mid,
                'mer_name' => $name,
                'unread_sessions' => $s['unread_sessions'],
                'overdue_sessions' => $s['overdue_sessions'],
                'unread' => $s['unread'],
                'session_count' => $s['session_count'],
                'last_time' => $s['last_time'],
            ];
        }
        usort($list, function ($a, $b) {
            if ($a['overdue_sessions'] !== $b['overdue_sessions']) return $b['overdue_sessions'] <=> $a['overdue_sessions'];
            if ($a['unread_sessions'] !== $b['unread_sessions']) return $b['unread_sessions'] <=> $a['unread_sessions'];
            return $a['mer_id'] <=> $b['mer_id'];
        });
        return $list;
    }

    /** 商户客服未读/超时统计（平台/商户消息汇总用） */
    public function merchantKefuStats(int $merId, int $threshold = 0): array
    {
        $p = $this->prefix();
        $threshold = $this->resolveOverdueThreshold($threshold);
        if ($merId > 0 && !isset($this->activeMerchantMap()[$merId])) {
            return ['kefu_unread' => 0, 'kefu_unread_sessions' => 0, 'overdue_sessions' => 0];
        }
        $rows = Db::query("SELECT uid, SUM(service_unread) unread, MAX(last_time) last_time "
            . "FROM {$p}store_service_user WHERE mer_id = ? GROUP BY uid", [$merId]);
        $unread = 0;
        $sessions = 0;
        $overdue = 0;
        $now = time();
        foreach ($rows as $row) {
            $u = (int)($row['unread'] ?? 0);
            if ($u <= 0) continue;
            $sessions++;
            $unread += $u;
            if ($merId > 0 && $this->waitMinutes((string)($row['last_time'] ?? ''), $now) > $threshold) $overdue++;
        }
        return ['kefu_unread' => $unread, 'kefu_unread_sessions' => $sessions, 'overdue_sessions' => $overdue];
    }

    /**
     * 历史/失效商户未读（已删除或 eb_merchant 不存在的 mer_id）：仅聚合数、不含明细；
     * 不计入商户待回/超时/total；供平台 overview 与 PC/MP summary 标“历史未读”。
     */
    public function historyKefuStats(): array
    {
        $p = $this->prefix();
        $active = $this->activeMerchantMap();
        $rows = Db::query("SELECT mer_id, uid, SUM(service_unread) unread FROM {$p}store_service_user WHERE mer_id > 0 GROUP BY mer_id, uid");
        $sessions = 0;
        $messages = 0;
        foreach ($rows as $row) {
            $mid = (int)$row['mer_id'];
            $u = (int)($row['unread'] ?? 0);
            if ($u > 0 && !isset($active[$mid])) {
                $sessions++;
                $messages += $u;
            }
        }
        return ['history_unread_sessions' => $sessions, 'history_unread_messages' => $messages];
    }

    /** 买家客服未读统计（买家消息汇总用）：user_unread 合计与未读会话数 */
    public function buyerKefuStats(int $uid): array
    {
        $p = $this->prefix();
        $rows = Db::query("SELECT mer_id, SUM(user_unread) unread FROM {$p}store_service_user WHERE uid = ? GROUP BY mer_id", [$uid]);
        $unread = 0;
        $sessions = 0;
        foreach ($rows as $row) {
            $u = (int)($row['unread'] ?? 0);
            if ($u <= 0) continue;
            $sessions++;
            $unread += $u;
        }
        return ['kefu_unread' => $unread, 'kefu_unread_sessions' => $sessions];
    }

    /** 显式置客服侧已读（小程序 merchant/kefu/read 兜底；history 默认也会置已读） */
    public function markSessionRead(int $merId, int $uid): array
    {
        if (!$this->sessionExists($merId, $uid)) throw new ValidateException('会话不存在');
        $this->markServiceRead($merId, $uid);
        return ['mer_id' => $merId, 'uid' => $uid, 'unread' => 0, 'updated' => 1, 'marked_read' => true];
    }

    /** 当前会话客服侧未读数（只读员工 no-op 返回用） */
    public function sessionUnread(int $merId, int $uid): int
    {
        return (int)Db::name(self::SESSION)->where('mer_id', $merId)->where('uid', $uid)->sum('service_unread');
    }

    /* ------------------------------------------------------------------
     * 内部
     * ------------------------------------------------------------------ */

    private function pickService(int $merId, bool $validOnly = false, int $serviceId = 0): array
    {
        if ($serviceId > 0) {
            $row = Db::name(self::SERVICE)->where('service_id', $serviceId)
                ->where('mer_id', $merId)->where('is_del', 0)->find();
            if ($row) return $row;
        }
        $q = Db::name(self::SERVICE)->where('mer_id', $merId)->where('is_del', 0);
        if ($validOnly) $q->where('is_open', 1)->where('status', 1);
        $row = $q->order('status DESC, is_open DESC, sort DESC, service_id ASC')->find();
        return $row ?: [];
    }

    private function sessionExists(int $merId, int $uid): bool
    {
        return (bool)Db::name(self::SESSION)->where('mer_id', $merId)->where('uid', $uid)->count();
    }

    private function markServiceRead(int $merId, int $uid): void
    {
        Db::name(self::LOG)->where('mer_id', $merId)->where('uid', $uid)
            ->where('send_type', 0)->update(['service_type' => 1]);
        Db::name(self::SESSION)->where('mer_id', $merId)->where('uid', $uid)
            ->update(['service_unread' => 0]);
    }

    private function decorateSessions(array $rows, int $threshold = 0, array $opts = []): array
    {
        if (!$rows) return [];
        $threshold = $this->resolveOverdueThreshold($threshold);
        $now = time();
        $actor = (string)($opts['actor'] ?? self::ACTOR_MERCHANT);
        $merchantCanReply = array_key_exists('can_reply', $opts) ? (bool)$opts['can_reply'] : true;
        $merIds = array_unique(array_column($rows, 'mer_id'));
        $names = [];
        $active = [];
        $realIds = array_values(array_filter($merIds, fn($id) => (int)$id > 0));
        if ($realIds) {
            $mrows = Db::name(self::MERCHANT)->whereIn('mer_id', $realIds)->field('mer_id,mer_name,is_del')->select()->toArray();
            foreach ($mrows as $m) {
                $names[(int)$m['mer_id']] = (string)$m['mer_name'];
                if ((int)$m['is_del'] === 0) $active[(int)$m['mer_id']] = true;
            }
        }
        $logIds = array_filter(array_column($rows, 'last_log_id'));
        $logs = [];
        if ($logIds) {
            $logs = Db::name(self::LOG)->whereIn('service_log_id', $logIds)->select()->toArray();
            $logs = array_column($logs, null, 'service_log_id');
        }
        $list = [];
        foreach ($rows as $row) {
            $mid = (int)$row['mer_id'];
            $last = $logs[(int)$row['last_log_id']] ?? [];
            $unread = (int)($row['unread'] ?? 0);
            $lastTime = (string)($row['last_time'] ?? '');
            // valid：平台会话恒 valid；商户会话=eb_merchant 存在且 is_del=0；已删/不存在=失效历史
            $valid = ($mid === self::PLATFORM_MER) || isset($active[$mid]);
            $wait = ($unread > 0 && $valid) ? $this->waitMinutes($lastTime, $now) : 0;
            // 失效商户不参与超时/待回；平台队列恒不超时
            $overdue = ($mid > 0 && $valid && $unread > 0 && $wait > $threshold);
            if ($actor === self::ACTOR_PLATFORM) {
                $canReply = ($mid === self::PLATFORM_MER) || $this->cfgFlag(self::CONFIG_PLATFORM_REPLY_MERCHANT);
            } else {
                $canReply = $valid && $merchantCanReply;
            }
            $nickname = (string)($row['nickname'] ?? ('用户#' . $row['uid']));
            $list[] = [
                'mer_id' => $mid,
                'mer_name' => $mid === 0 ? '每食达平台客服' : (string)($names[$mid] ?? ('商户#' . $mid)),
                'uid' => (int)$row['uid'],
                'buyer_name' => $nickname,
                'nickname' => $nickname,
                'avatar' => (string)($row['avatar'] ?? ''),
                'unread' => $unread,
                'user_unread' => (int)($row['user_unread'] ?? 0),
                'last_time' => $lastTime,
                'last_message' => $this->preview($last),
                'overdue' => $overdue,
                'wait_minutes' => $wait,
                'queue' => $mid === 0 ? self::ACTOR_PLATFORM : self::ACTOR_MERCHANT,
                'valid' => $valid,
                'can_reply' => $canReply,
            ];
        }
        return $list;
    }

    /** 等待分钟数：距最后一条买家消息（last_time）的分钟数，向上取整；无/未来时间=0 */
    private function waitMinutes(string $lastTime, ?int $now = null): int
    {
        if ($lastTime === '') return 0;
        $ts = strtotime($lastTime);
        if (!$ts) return 0;
        $now = $now ?? time();
        $diff = $now - $ts;
        if ($diff <= 0) return 0;
        return (int)ceil($diff / 60);
    }

    /** 读取布尔配置（仅 "1" 视为开启；缺省关闭） */
    private function cfgFlag(string $key): bool
    {
        return (string)systemConfig($key) === '1';
    }

    /** 有效 active 商户 map（eb_merchant 存在且 is_del=0） */
    private function activeMerchantMap(): array
    {
        try {
            $ids = Db::name(self::MERCHANT)->where('is_del', 0)->column('mer_id');
        } catch (\Throwable $e) {
            return [];
        }
        $map = [];
        foreach ($ids as $id) $map[(int)$id] = true;
        return $map;
    }

    private function preview(array $log): string
    {
        if (!$log) return '';
        return match ((int)($log['msn_type'] ?? 1)) {
            2 => '[表情]',
            3 => '[图片]',
            4, 7, 8 => '[商品]',
            5, 6 => '[订单]',
            100 => '[撤回]',
            default => mb_substr((string)($log['msn'] ?? ''), 0, 40),
        };
    }

    private function serviceNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        return Db::name(self::SERVICE)->whereIn('service_id', $ids)->column('nickname', 'service_id');
    }

    private function platformAvatar(): string
    {
        $config = systemConfig(['site_logo']);
        return (string)($config['site_logo'] ?? '');
    }

    private function prefix(): string
    {
        $prefix = (string)config('database.connections.mysql.prefix');
        return $prefix;
    }
}
