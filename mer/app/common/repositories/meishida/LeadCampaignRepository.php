<?php
// +----------------------------------------------------------------------
// | 每食达 P1-4：卖家线索批量触达（批量群发 + 频控 + 退订 + 效果回流）
// | 依据：42-惠农对标二三批开发计划 §3.2 / 决策 D-817；验收 1–6：
// |   1) 单次最多 200 人；2) 同一客户 3 天内只收 1 条群发（可配）；
// |   3) 退订后不再接收；4) 急采标（在 RfqRepository）；5) 效果回流；
// |   6) 越权：mer_id 只从 token 员工绑定取，绝不从入参取。
// | 通道：复用 ImMessageService（IM 客服消息，store_service_log 内核），
// |       失败回落 NoticeRepository 站内信；订阅消息（NotifyConfig）一期不用
// |       （⚠️ 第 6 项：模板未启用，且群发触达不适合逐条订阅授权）。
// | 红线：不涉及资金/价格；只读客户行为与订单做人群与归因；
// |       DDL 未执行时（三张新表缺失）一律抛业务异常，不做任何写入。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\ImMessageService;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class LeadCampaignRepository
{
    const CAMPAIGN = 'meishida_lead_campaign';
    const SEND = 'meishida_lead_send';
    const OPTOUT = 'meishida_lead_optout';
    const VISIT = 'user_visit';
    const PRODUCT = 'store_product';
    const ORDER = 'store_order';
    const SERVICE_LOG = 'store_service_log';
    const STAFF = 'meishida_merchant_staff';

    /** 单次硬上限（决策/验收：≤200；后台只能调小不能调大） */
    const MAX_BATCH = 200;

    /** 人群分层（与 MerchantCustomerRepository 口径一致） */
    const TARGET_TYPES = ['all' => '全部客户', 'visitor' => '访客', 'intent' => '意向客户', 'old' => '老客户'];

    /** 内置模板（后台 lead.templates_json 可覆盖） */
    const DEFAULT_TEMPLATES = [
        ['key' => 'new_arrival', 'title' => '新货到仓', 'content' => '【新货到仓】{mer_name} 新到一批好货，欢迎来店看样/下单。'],
        ['key' => 'promo', 'title' => '限时优惠', 'content' => '【限时优惠】{mer_name} 本周有批采优惠，量大价更优，欢迎询价。'],
        ['key' => 'urgent_reply', 'title' => '急采响应', 'content' => '【急采响应】看到您的急采需求，{mer_name} 可稳定供货，请回消息详谈规格与到货时间。'],
        ['key' => 'followup', 'title' => '老客户回访', 'content' => '【回访】{mer_name} 想了解您近期的采购计划，可为您预留货源与档期。'],
    ];

    /** 跳过原因文案 */
    const SKIP_TEXT = [
        'freq' => '3 天内已触达（频控）',
        'optout' => '客户已退订',
        'not_customer' => '非本店客户',
        'switch_off' => '功能未开启',
    ];

    // ------------------------------------------------------------------
    // 配置读取（真源 eb_meishida_commission_config，缺省走代码默认值）
    // ------------------------------------------------------------------

    private function configValue(string $key)
    {
        $row = Db::name('meishida_commission_config')->where('config_key', $key)->where('status', 1)->find();
        return $row ? $row['value'] : null;
    }

    private function cfgInt(string $key, int $default): int
    {
        $value = $this->configValue($key);
        return ($value === null || !is_numeric($value)) ? $default : (int)$value;
    }

    private function cfgString(string $key, string $default): string
    {
        $value = $this->configValue($key);
        return ($value === null || trim((string)$value) === '') ? $default : trim((string)$value);
    }

    private function cfgJson(string $key, array $default): array
    {
        $value = $this->configValue($key);
        if ($value === null) return $default;
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : $default;
    }

    public function switchOn(): bool
    {
        return $this->cfgInt('lead.switch', 0) === 1;
    }

    public function freqDays(): int
    {
        return max(1, min(30, $this->cfgInt('lead.freq_days', 3)));
    }

    public function maxBatch(): int
    {
        return max(1, min(self::MAX_BATCH, $this->cfgInt('lead.max_batch', self::MAX_BATCH)));
    }

    public function dailyLimit(): int
    {
        return max(1, $this->cfgInt('lead.daily_limit', 200));
    }

    public function dealWindowDays(): int
    {
        return max(1, min(30, $this->cfgInt('lead.deal_window_days', 7)));
    }

    /** 群发模板（内置 + 后台覆盖） */
    public function templates(int $merId = 0): array
    {
        $list = $this->cfgJson('lead.templates_json', self::DEFAULT_TEMPLATES);
        $out = [];
        foreach ($list as $item) {
            if (!is_array($item)) continue;
            $key = trim((string)($item['key'] ?? ''));
            $content = trim((string)($item['content'] ?? ''));
            if ($key === '' || $content === '') continue;
            $out[] = [
                'key' => $key,
                'title' => trim((string)($item['title'] ?? '')) ?: '群发模板',
                'content' => $content,
            ];
        }
        return $out ?: self::DEFAULT_TEMPLATES;
    }

    /** 渲染模板变量（{mer_name} 等） */
    public function renderContent(int $merId, string $content): string
    {
        $merName = (string)Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
        $content = str_replace(['{mer_name}', '{店铺名}'], $merName !== '' ? $merName : '本店', $content);
        $hint = $this->cfgString('lead.optout_hint', '如需停止接收，可在消息中心退订');
        if ($hint !== '' && mb_strpos($content, '退订') === false) {
            $content .= '（' . $hint . '）';
        }
        return trim($content);
    }

    // ------------------------------------------------------------------
    // 人群与预览
    // ------------------------------------------------------------------

    /**
     * 当前登录用户绑定的商户（越权防线：商户 ID 只从这里来）
     *
     * scope-batch2（2026-12-20）：原实现 `order('role ASC, id ASC')->find()` 取第一条绑定，
     * 一账号多店时（uid18）线索群发（**写**：batch-send/预览/任务详情/取消）会按别家店执行，
     * 属「按 uid 猜店」。
     * 现统一委托 MerchantProductRepository::resolveMerchantScope()（fail-closed）：
     *   显式 mer_id > 唯一绑定 > 唯一店主店 > 否则 400 MERCHANT_AMBIGUOUS。
     * 契约保持：无绑定仍返回 0（调用方回「仅认证商家可批量触达」）；真歧义原样抛出 400。
     * 越权防线不变：商家 ID 仍只从 token → 绑定推导，**不接受入参 mer_id**。
     */
    public function merchantIdOf(int $uid): int
    {
        try {
            return app()->make(MerchantProductRepository::class)->resolveMerchantScope($uid);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            return 0;
        }
    }

    /** 预览：人数 + 内容 + 抽样客户（不落库、不发送） */
    public function preview(int $merId, array $uids, string $content, string $templateKey = ''): array
    {
        if ($merId <= 0) throw new ValidateException('仅认证商家可群发');
        $content = $this->renderContent($merId, trim(strip_tags($content)));
        if ($content === '') throw new ValidateException('请选择或填写群发内容');
        if (mb_strlen($content) > 180) throw new ValidateException('群发内容不超过 180 字（IM 单条上限）');

        $uids = $this->cleanUids($uids);
        if (!$uids) throw new ValidateException('请先选择客户');
        if (count($uids) > $this->maxBatch()) throw new ValidateException('单次最多选择 ' . $this->maxBatch() . ' 人');

        $customers = $this->customerMap($merId, $uids);
        $reachable = array_values(array_filter($uids, function ($uid) use ($customers) {
            return isset($customers[$uid]);
        }));
        $samples = [];
        if ($reachable) {
            $users = Db::name('user')->whereIn('uid', array_slice($reachable, 0, 3))
                ->field('uid,nickname,avatar')->select()->toArray();
            foreach ($users as $user) {
                $samples[] = [
                    'uid' => (int)$user['uid'],
                    'nickname' => (string)($user['nickname'] ?? ''),
                    'avatar' => (string)($user['avatar'] ?? ''),
                ];
            }
        }

        $optout = $this->optoutSet($merId, $reachable);
        $freq = $this->freqSet($reachable);

        return [
            'content' => $content,
            'template_key' => $templateKey,
            'selected_count' => count($uids),
            'reachable_count' => count($reachable),
            'not_customer_count' => count($uids) - count($reachable),
            'optout_count' => count(array_intersect(array_map('intval', array_keys($optout)), $reachable)),
            'freq_count' => count(array_intersect(array_map('intval', array_keys($freq)), $reachable)),
            'samples' => $samples,
            'freq_days' => $this->freqDays(),
        ];
    }

    // ------------------------------------------------------------------
    // 批量发送（同步执行，创建即发送；单次 ≤200，频控/退订/越权逐条校验）
    // ------------------------------------------------------------------

    public function batchSend(int $merId, int $operatorUid, array $data): array
    {
        if ($merId <= 0) throw new ValidateException('仅认证商家可群发');
        $this->ensureTables();
        if (!$this->switchOn()) throw new ValidateException('批量触达未开启（后台参数 lead.switch）');

        $uids = $this->cleanUids($data['uids'] ?? []);
        if (!$uids) throw new ValidateException('请先选择客户');
        if (count($uids) > $this->maxBatch()) throw new ValidateException('单次最多群发 ' . $this->maxBatch() . ' 人');

        $templateKey = trim((string)($data['template_key'] ?? ''));
        $rawContent = trim(strip_tags((string)($data['content'] ?? '')));
        if ($rawContent === '' && $templateKey !== '') {
            foreach ($this->templates($merId) as $template) {
                if ($template['key'] === $templateKey) {
                    $rawContent = $template['content'];
                    break;
                }
            }
        }
        $content = $this->renderContent($merId, $rawContent);
        if ($content === '') throw new ValidateException('请选择或填写群发内容');
        if (mb_strlen($content) > 180) throw new ValidateException('群发内容不超过 180 字（IM 单条上限）');

        // 每日上限（只统计成功发送）
        $todaySent = (int)Db::name(self::SEND)->where('mer_id', $merId)->where('status', 1)
            ->where('send_time', '>=', strtotime('today'))->count();
        if ($todaySent + count($uids) > $this->dailyLimit()) {
            throw new ValidateException('超出今日发送上限（' . $this->dailyLimit() . ' 条，已发 ' . $todaySent . ' 条）');
        }

        $targetType = trim((string)($data['target_type'] ?? 'all'));
        if (!isset(self::TARGET_TYPES[$targetType])) $targetType = 'all';
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '') {
            $title = $templateKey !== '' ? $this->templateTitle($templateKey) : '批量触达';
        }
        $title = mb_substr($title, 0, 80);

        $now = time();
        $campaignId = (int)Db::name(self::CAMPAIGN)->insertGetId([
            'mer_id' => $merId,
            'operator_uid' => $operatorUid,
            'title' => $title,
            'template_key' => mb_substr($templateKey, 0, 32),
            'content' => mb_substr($content, 0, 500),
            'target_type' => $targetType,
            'target_count' => count($uids),
            'channel' => 'im',
            'status' => 1,
            'send_time' => 0,
            'create_time' => $now,
            'update_time' => $now,
            'is_del' => 0,
        ]);

        $customers = $this->customerMap($merId, $uids);
        $optout = $this->optoutSet($merId, $uids);
        $freq = $this->freqSet($uids);
        $im = app()->make(ImMessageService::class);
        $notice = app()->make(NoticeRepository::class);

        $counter = ['send' => 0, 'success' => 0, 'skip' => 0, 'fail' => 0];
        $rows = [];
        foreach ($uids as $uid) {
            $counter['send']++;
            $skipReason = '';
            if (!isset($customers[$uid])) $skipReason = 'not_customer';
            elseif (isset($optout[$uid])) $skipReason = 'optout';
            elseif (isset($freq[$uid])) $skipReason = 'freq';

            if ($skipReason !== '') {
                $counter['skip']++;
                $rows[] = [
                    'campaign_id' => $campaignId, 'mer_id' => $merId, 'uid' => $uid,
                    'channel' => 'im', 'status' => 2, 'skip_reason' => $skipReason,
                    'fail_reason' => '', 'log_id' => 0, 'send_time' => $now,
                    'create_time' => $now,
                ];
                continue;
            }

            $result = ['sent' => false, 'log_id' => 0, 'channel' => 'im'];
            try {
                $imResult = $im->text($merId, $uid, $content);
                if (!empty($imResult['sent'])) {
                    $result = ['sent' => true, 'log_id' => (int)($imResult['log_id'] ?? 0), 'channel' => 'im'];
                }
            } catch (\Throwable $e) {
                Log::warning('P1-4 im send fail: ' . $e->getMessage());
            }
            if (!$result['sent']) {
                try {
                    $noticeId = $notice->add($uid, 'lead', $title, $content, '/pages/meishida/notice', $merId);
                    if ($noticeId > 0) $result = ['sent' => true, 'log_id' => $noticeId, 'channel' => 'notice'];
                } catch (\Throwable $e) {
                    Log::warning('P1-4 notice fallback fail: ' . $e->getMessage());
                }
            }

            if ($result['sent']) {
                $counter['success']++;
                $rows[] = [
                    'campaign_id' => $campaignId, 'mer_id' => $merId, 'uid' => $uid,
                    'channel' => $result['channel'], 'status' => 1, 'skip_reason' => '',
                    'fail_reason' => '', 'log_id' => $result['log_id'], 'send_time' => $now,
                    'create_time' => $now,
                ];
            } else {
                $counter['fail']++;
                $rows[] = [
                    'campaign_id' => $campaignId, 'mer_id' => $merId, 'uid' => $uid,
                    'channel' => 'im', 'status' => 3, 'skip_reason' => '',
                    'fail_reason' => 'IM/站内信均未送达', 'log_id' => 0, 'send_time' => $now,
                    'create_time' => $now,
                ];
            }
        }

        foreach ($rows as $row) {
            Db::name(self::SEND)->insert($row);
        }
        Db::name(self::CAMPAIGN)->where('campaign_id', $campaignId)->update([
            'send_count' => $counter['send'],
            'success_count' => $counter['success'],
            'skip_count' => $counter['skip'],
            'fail_count' => $counter['fail'],
            'status' => 2,
            'send_time' => $now,
            'update_time' => $now,
        ]);

        return [
            'campaign_id' => $campaignId,
            'title' => $title,
            'content' => $content,
            'target_count' => count($uids),
            'send_count' => $counter['send'],
            'success_count' => $counter['success'],
            'skip_count' => $counter['skip'],
            'fail_count' => $counter['fail'],
            'skipped' => array_values(array_filter(array_map(function ($row) use ($uids) {
                if ((int)$row['status'] !== 2) return null;
                $index = array_search((int)$row['uid'], $uids, true);
                return [
                    'uid' => (int)$row['uid'],
                    'position' => $index === false ? 0 : $index + 1,
                    'reason' => $row['skip_reason'],
                    'reason_text' => self::SKIP_TEXT[$row['skip_reason']] ?? '已跳过',
                ];
            }, $rows))) ?? [],
            'channel' => 'im',
            'send_time' => date('Y-m-d H:i:s', $now),
        ];
    }

    // ------------------------------------------------------------------
    // 活动列表 / 详情（效果回流）/ 取消
    // ------------------------------------------------------------------

    public function campaignList(int $merId, int $page, int $limit): array
    {
        $this->ensureTables();
        $page = max(1, $page);
        $limit = min(50, max(1, $limit));
        $q = Db::name(self::CAMPAIGN)->where('mer_id', $merId)->where('is_del', 0);
        $count = (int)(clone $q)->count();
        $rows = $q->order('campaign_id desc')->page($page, $limit)->select()->toArray();
        $list = array_map(function ($row) {
            return $this->campaignOut($row);
        }, $rows);
        return ['count' => $count, 'page' => $page, 'limit' => $limit, 'list' => $list];
    }

    public function campaignDetail(int $merId, int $campaignId): array
    {
        $this->ensureTables();
        $row = Db::name(self::CAMPAIGN)->where('campaign_id', $campaignId)
            ->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('触达任务不存在');

        $items = Db::name(self::SEND)->where('campaign_id', $campaignId)
            ->order('send_id asc')->limit(self::MAX_BATCH)->select()->toArray();
        $uids = array_map(function ($item) {
            return (int)$item['uid'];
        }, $items);
        $users = $uids ? Db::name('user')->whereIn('uid', $uids)->field('uid,nickname,avatar')->select()->toArray() : [];
        $userMap = [];
        foreach ($users as $user) $userMap[(int)$user['uid']] = $user;

        $sendTime = (int)$row['send_time'];
        if ($sendTime > 0) {
            $this->attribute($row, $items);
            $row = Db::name(self::CAMPAIGN)->where('campaign_id', $campaignId)->find();
            $items = Db::name(self::SEND)->where('campaign_id', $campaignId)
                ->order('send_id asc')->limit(self::MAX_BATCH)->select()->toArray();
        }

        $list = [];
        foreach ($items as $item) {
            $uid = (int)$item['uid'];
            $user = $userMap[$uid] ?? [];
            $status = (int)$item['status'];
            $list[] = [
                'send_id' => (int)$item['send_id'],
                'uid' => $uid,
                'nickname' => (string)($user['nickname'] ?? ('用户' . $uid)),
                'avatar' => (string)($user['avatar'] ?? ''),
                'status' => $status,
                'status_text' => $status === 1 ? '已发送' : ($status === 2 ? '已跳过' : '发送失败'),
                'skip_reason' => (string)$item['skip_reason'],
                'skip_reason_text' => self::SKIP_TEXT[(string)$item['skip_reason']] ?? '',
                'fail_reason' => (string)$item['fail_reason'],
                'channel' => (string)$item['channel'],
                'reply_flag' => (int)$item['reply_flag'],
                'deal_flag' => (int)$item['deal_flag'],
            ];
        }
        $out = $this->campaignOut($row ?: []);
        $out['list'] = $list;
        $out['skip_summary'] = $this->skipSummary($items);
        $out['freq_days'] = $this->freqDays();
        return $out;
    }

    public function cancel(int $merId, int $campaignId): array
    {
        $this->ensureTables();
        $row = Db::name(self::CAMPAIGN)->where('campaign_id', $campaignId)
            ->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('触达任务不存在');
        if ((int)$row['status'] === 2) throw new ValidateException('任务已完成，无法取消');
        if ((int)$row['status'] === 3) throw new ValidateException('任务已取消');
        Db::name(self::CAMPAIGN)->where('campaign_id', $campaignId)->update([
            'status' => 3, 'update_time' => time(),
        ]);
        return ['campaign_id' => $campaignId, 'status' => 3];
    }

    /** 效果回流（v1 口径：IM 买家回复 / 本店成交订单，窗口可配） */
    private function attribute(array $campaign, array $items): void
    {
        $campaignId = (int)$campaign['campaign_id'];
        $merId = (int)$campaign['mer_id'];
        $sendTime = (int)$campaign['send_time'];
        $successUids = [];
        foreach ($items as $item) {
            if ((int)$item['status'] === 1) $successUids[] = (int)$item['uid'];
        }
        if (!$successUids || $sendTime <= 0) return;

        $since = date('Y-m-d H:i:s', $sendTime);
        $replyUids = [];
        $dealUids = [];
        try {
            $replyUids = array_map('intval', Db::name(self::SERVICE_LOG)
                ->where('mer_id', $merId)->whereIn('uid', $successUids)
                ->where('send_type', 0)->where('create_time', '>=', $since)
                ->group('uid')->column('uid'));
        } catch (\Throwable $e) {
            Log::warning('P1-4 reply attr fail: ' . $e->getMessage());
        }
        try {
            $dealUids = array_map('intval', Db::name(self::ORDER)
                ->where('mer_id', $merId)->whereIn('uid', $successUids)
                ->where('paid', 1)->where('is_del', 0)
                ->where('pay_time', '>=', $since)
                ->group('uid')->column('uid'));
        } catch (\Throwable $e) {
            Log::warning('P1-4 deal attr fail: ' . $e->getMessage());
        }

        if ($replyUids) {
            Db::name(self::SEND)->where('campaign_id', $campaignId)->whereIn('uid', $replyUids)
                ->update(['reply_flag' => 1]);
        }
        if ($dealUids) {
            Db::name(self::SEND)->where('campaign_id', $campaignId)->whereIn('uid', $dealUids)
                ->update(['deal_flag' => 1]);
        }
        Db::name(self::CAMPAIGN)->where('campaign_id', $campaignId)->update([
            'reply_count' => count($replyUids),
            'deal_count' => count($dealUids),
            'update_time' => time(),
        ]);
    }

    private function campaignOut(array $row): array
    {
        $target = (int)($row['target_count'] ?? 0);
        $success = (int)($row['success_count'] ?? 0);
        $reply = (int)($row['reply_count'] ?? 0);
        $deal = (int)($row['deal_count'] ?? 0);
        $status = (int)($row['status'] ?? 0);
        return [
            'campaign_id' => (int)($row['campaign_id'] ?? 0),
            'title' => (string)($row['title'] ?? ''),
            'template_key' => (string)($row['template_key'] ?? ''),
            'content' => (string)($row['content'] ?? ''),
            'target_type' => (string)($row['target_type'] ?? 'all'),
            'target_type_text' => self::TARGET_TYPES[(string)($row['target_type'] ?? 'all')] ?? '全部客户',
            'target_count' => $target,
            'send_count' => (int)($row['send_count'] ?? 0),
            'success_count' => $success,
            'skip_count' => (int)($row['skip_count'] ?? 0),
            'fail_count' => (int)($row['fail_count'] ?? 0),
            'reply_count' => $reply,
            'deal_count' => $deal,
            'reply_rate' => $success > 0 ? round($reply * 100 / $success, 1) : 0.0,
            'deal_rate' => $success > 0 ? round($deal * 100 / $success, 1) : 0.0,
            'status' => $status,
            'status_text' => [0 => '草稿', 1 => '发送中', 2 => '已完成', 3 => '已取消'][$status] ?? '',
            'send_time' => (int)($row['send_time'] ?? 0) > 0 ? date('Y-m-d H:i', (int)$row['send_time']) : '',
            'create_time' => (int)($row['create_time'] ?? 0) > 0 ? date('Y-m-d H:i', (int)$row['create_time']) : '',
        ];
    }

    private function skipSummary(array $items): array
    {
        $summary = [];
        foreach ($items as $item) {
            if ((int)$item['status'] !== 2) continue;
            $reason = (string)$item['skip_reason'];
            if (!isset($summary[$reason])) {
                $summary[$reason] = ['reason' => $reason, 'text' => self::SKIP_TEXT[$reason] ?? '已跳过', 'count' => 0];
            }
            $summary[$reason]['count']++;
        }
        return array_values($summary);
    }

    // ------------------------------------------------------------------
    // 退订
    // ------------------------------------------------------------------

    /** 客户退订（buyer 主动；uid 只从 token 取） */
    public function optout(int $uid, int $merId, string $reason = '', string $source = 'page'): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $this->ensureTables();
        $merId = max(0, $merId);
        $reason = mb_substr(trim(strip_tags($reason)), 0, 120);
        $exists = Db::name(self::OPTOUT)->where('uid', $uid)->where('mer_id', $merId)->find();
        if ($exists) {
            Db::name(self::OPTOUT)->where('optout_id', (int)$exists['optout_id'])
                ->update(['reason' => $reason, 'source' => mb_substr($source, 0, 20)]);
        } else {
            Db::name(self::OPTOUT)->insert([
                'uid' => $uid, 'mer_id' => $merId, 'reason' => $reason,
                'source' => mb_substr($source, 0, 20), 'create_time' => time(),
            ]);
        }
        return ['uid' => $uid, 'mer_id' => $merId, 'opted_out' => true];
    }

    public function optoutStatus(int $uid, int $merId): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        if (!$this->tablesReady()) return ['uid' => $uid, 'mer_id' => $merId, 'opted_out' => false];
        $row = Db::name(self::OPTOUT)->where('uid', $uid)
            ->where(function ($q) use ($merId) {
                $q->where('mer_id', $merId)->whereOr('mer_id', 0);
            })->find();
        return ['uid' => $uid, 'mer_id' => $merId, 'opted_out' => (bool)$row];
    }

    /** 客户列表附加信息：退订标记 + 最近一次群发时间（DDL 未执行时静默降级为空） */
    public function customerExtras(int $merId, array $uids): array
    {
        $out = ['optout' => [], 'last_send' => []];
        if (!$uids || !$this->tablesReady()) return $out;
        try {
            $optRows = Db::name(self::OPTOUT)->whereIn('uid', $uids)
                ->where(function ($q) use ($merId) {
                    $q->where('mer_id', $merId)->whereOr('mer_id', 0);
                })->column('uid');
            foreach ($optRows as $uid) $out['optout'][(int)$uid] = true;
            $sendRows = Db::name(self::SEND)->whereIn('uid', $uids)->where('mer_id', $merId)
                ->where('status', 1)->group('uid')
                ->field('uid, MAX(send_time) AS last_time')->select()->toArray();
            foreach ($sendRows as $row) $out['last_send'][(int)$row['uid']] = (int)$row['last_time'];
        } catch (\Throwable $e) {
            Log::warning('P1-4 customer extras fail: ' . $e->getMessage());
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // 内部工具
    // ------------------------------------------------------------------

    private function cleanUids($raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
            if (!is_array($raw)) $raw = explode(',', (string)$raw);
        }
        if (!is_array($raw)) return [];
        $uids = [];
        foreach ($raw as $uid) {
            $uid = (int)$uid;
            if ($uid > 0) $uids[$uid] = $uid;
        }
        return array_values($uids);
    }

    /** 本店客户判定（浏览过本店商品 或 有本店订单），批量预取 */
    private function customerMap(int $merId, array $uids): array
    {
        if (!$uids) return [];
        $map = [];
        $sql = 'SELECT DISTINCT v.uid FROM `%s` v INNER JOIN `%s` p ON p.product_id = v.type_id'
            . ' WHERE v.type = ? AND p.mer_id = ? AND p.is_del = 0 AND v.uid IN (%s)';
        $visitTable = Db::name(self::VISIT)->getTable();
        $productTable = Db::name(self::PRODUCT)->getTable();
        $in = implode(',', array_map('intval', $uids));
        try {
            $rows = Db::query(sprintf($sql, $visitTable, $productTable, $in), ['product', $merId]);
            foreach ($rows as $row) $map[(int)$row['uid']] = true;
        } catch (\Throwable $e) {
            Log::warning('P1-4 customer visit query fail: ' . $e->getMessage());
        }
        $orderUids = Db::name(self::ORDER)->where('mer_id', $merId)->whereIn('uid', $uids)
            ->where('is_del', 0)->group('uid')->column('uid');
        foreach ($orderUids as $uid) $map[(int)$uid] = true;
        return $map;
    }

    /** 已退订集合（含全平台退订 mer_id=0） */
    private function optoutSet(int $merId, array $uids): array
    {
        if (!$uids) return [];
        $rows = Db::name(self::OPTOUT)->whereIn('uid', $uids)
            ->where(function ($q) use ($merId) {
                $q->where('mer_id', $merId)->whereOr('mer_id', 0);
            })->column('uid');
        $set = [];
        foreach ($rows as $uid) $set[(int)$uid] = true;
        return $set;
    }

    /** 频控集合：近 N 天已成功触达过的客户 */
    private function freqSet(array $uids): array
    {
        if (!$uids) return [];
        $cutoff = time() - $this->freqDays() * 86400;
        $rows = Db::name(self::SEND)->whereIn('uid', $uids)
            ->where('status', 1)->where('send_time', '>=', $cutoff)
            ->group('uid')->column('uid');
        $set = [];
        foreach ($rows as $uid) $set[(int)$uid] = true;
        return $set;
    }

    private function templateTitle(string $templateKey): string
    {
        foreach ($this->templates() as $template) {
            if ($template['key'] === $templateKey) return $template['title'];
        }
        return '批量触达';
    }

    /** 三张新表就绪校验（DDL 未执行时给出可执行提示，不做任何写入） */
    private function ensureTables(): void
    {
        if ($this->tablesReady()) return;
        throw new ValidateException(
            '批量触达功能未初始化：请先执行 DDL 草案 backup/d-20261213-huinong-p14-lead-campaign.sql'
        );
    }

    private function tablesReady(): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            Db::name(self::CAMPAIGN)->limit(1)->select();
            Db::name(self::SEND)->limit(1)->select();
            Db::name(self::OPTOUT)->limit(1)->select();
            $ready = true;
        } catch (\Throwable $e) {
            $ready = false;
        }
        return $ready;
    }
}
