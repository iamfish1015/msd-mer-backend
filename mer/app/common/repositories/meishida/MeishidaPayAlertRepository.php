<?php
// +----------------------------------------------------------------------
// | 每食达：支付回调/支付异常告警仓库 + 支付监控看板数据
// +----------------------------------------------------------------------
// | 表（DDL 草案 backend/install/msd_pay_monitor_20261213.sql）：
// |   eb_meishida_pay_alert     聚合告警（按 alert_key 一单一行）
// |   eb_meishida_pay_alert_log 失败事件明细（微信重试按 fingerprint 去重）
// |
// | 写入：B2bNotice 回调失败分支、msd:order-auto-cancel 命令
// | 读取：平台后台 /sys/meishida/pay-monitor、后台顶栏红点（get_admin_todo）
// |
// | 兼容策略：DDL 未执行时 ready()=false，所有写入静默跳过、读取返回空，
// |          不抛异常、不影响既有支付链路与后台其它页面。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\facade\Log;

class MeishidaPayAlertRepository
{
    const ALERT_TABLE = 'meishida_pay_alert';
    const LOG_TABLE = 'meishida_pay_alert_log';

    /** 同一单号连续失败达到该次数 → 待人工补单 */
    const PENDING_THRESHOLD = 3;

    const STATUS_PENDING = 0;   // 待处理
    const STATUS_MANUAL = 1;    // 待人工补单
    const STATUS_RECOVERED = 2; // 已恢复（后续回调成功自动闭环）
    const STATUS_IGNORED = 3;   // 已忽略

    const STATUS_TEXT = [
        self::STATUS_PENDING => '待处理',
        self::STATUS_MANUAL => '待人工补单',
        self::STATUS_RECOVERED => '已恢复',
        self::STATUS_IGNORED => '已忽略',
    ];

    /** 告警类型文案（看板展示用；未知类型原样显示） */
    const TYPE_TEXT = [
        'notify_verify_fail' => '回调验签/解密失败',
        'notify_handle_fail' => '回调处理异常',
        'notify_apply_fail' => '回调成功但本地未落账',
        'autocancel_query_fail' => '超时取消前微信查单失败',
        'autocancel_replay_fail' => '微信已支付但补单失败',
        'autocancel_paid_cancelled' => '微信已支付但本地已取消',
        'autocancel_cancel_race' => '取消后检测到支付（并发竞态）',
        // B2b 退款通知链路（agent-150 接入时使用；未接入前不会产生）
        'notify_refund_fail' => '退款通知处理失败',
        'notify_refund_apply_fail' => '退款通知成功但本地未落账',
        // 微信 B2b 对账差异（msd:pay-recon / B2bBillService 写入；资金差异同时进待办）
        'recon_diff' => '对账差异（资金级）',
    ];

    /** 原因码文案（看板展示用） */
    const REASON_TEXT = [
        'msg_signature_fail' => 'msg_signature 校验失败',
        'signature_fail' => 'signature 校验失败',
        'aes_decrypt_fail' => 'AES 解密失败',
        'appid_tail_mismatch' => '明文尾部 appid 不一致',
        'json_invalid' => '推送体非合法 JSON/XML',
        'token_missing' => '消息推送 Token 未配置',
        'mchid_mismatch' => '商户号不匹配（防串号）',
        'appid_mismatch' => '小程序 AppID 不匹配',
        'order_sn_missing' => 'out_trade_no 为空',
        'attach_invalid' => 'attach 非法且无法推断',
        'handler_exception' => '监听到异常',
        'apply_fail' => '本地状态未置已支付',
        'order_missing' => '本地订单不存在',
        'paid_after_cancel' => '本地订单已取消但微信已支付',
        'b2b_query_error' => 'B2b getorder 查询失败',
        'v3_query_error' => 'V3 orderquery 查询失败',
        'replay_failed' => '补单回放后仍未置已支付',
        // B2b 退款通知链路（agent-150 接入时使用）
        'refund_amount_mismatch' => '退款金额与本地退款单不一致',
        'refund_notify_verify_fail' => '退款通知验签/解密失败',
        'refund_order_missing' => '本地退款单不存在',
        // 对账差异类型（reason 字段直接存 diff_type）
        'missing_local' => '微信有本地无（漏单）',
        'notify_lost' => '微信已支付但本地未入账（回调丢失）',
        'fake_paid' => '本地已支付但微信无（假支付）',
        'amount_mismatch' => '金额不一致',
        'time_skew' => '支付时间差异（非资金）',
        'unknown' => '未知原因',
    ];

    /** @var bool|null 告警表是否已部署（本次请求内缓存） */
    private $tableReady = null;

    // =====================================================================
    // 基础
    // =====================================================================

    /** 告警表是否就绪（DDL 未执行时优雅降级） */
    public function ready(): bool
    {
        if ($this->tableReady !== null) {
            return $this->tableReady;
        }
        try {
            Db::name(self::ALERT_TABLE)->limit(1)->count();
            $this->tableReady = true;
        } catch (\Throwable $e) {
            $this->tableReady = false;
        }
        return $this->tableReady;
    }

    /** 单号前缀推断业务类型（GB=社区团购，wxo=商城订单） */
    public function guessBiz(string $outTradeNo): string
    {
        if ($outTradeNo === '') return 'unknown';
        if (str_starts_with($outTradeNo, 'GB')) return 'groupbuy';
        if (str_starts_with($outTradeNo, 'wxo')) return 'order';
        return 'unknown';
    }

    // =====================================================================
    // 写入：失败告警
    // =====================================================================

    /**
     * 记录一次支付异常。
     *
     * @param array $ctx {
     *   alert_type  string 必填 告警类型（见 TYPE_TEXT）
     *   reason      string 原因码（见 REASON_TEXT）
     *   out_trade_no string 业务单号（可空；空则按类型+小时聚合）
     *   biz_type    string order/groupbuy/unknown（可空，自动推断）
     *   event       string Event
     *   pay_status  string pay_status
     *   errmsg      string 错误摘要（脱敏，截断 500）
     *   raw         string 原始报文/说明（仅取尾部 1000 字入库）
     *   request_ip  string 来源 IP
     *   escalate    bool   是否参与「连续失败≥3 → 待人工补单」升级（默认 true；无单号时强制 false）
     * }
     * @return array 记录结果（recorded/alert_id/fail_count/consec_fail/status 等）
     */
    public function recordFailure(array $ctx): array
    {
        $now = date('Y-m-d H:i:s');
        $type = substr(trim((string)($ctx['alert_type'] ?? '')), 0, 40);
        $reason = substr(trim((string)($ctx['reason'] ?? '')), 0, 64);
        $orderSn = substr(trim((string)($ctx['out_trade_no'] ?? '')), 0, 64);
        $biz = substr(trim((string)($ctx['biz_type'] ?? '')), 0, 16);
        if ($biz === '') $biz = $this->guessBiz($orderSn);
        $event = substr(trim((string)($ctx['event'] ?? '')), 0, 32);
        $payStatus = substr(trim((string)($ctx['pay_status'] ?? '')), 0, 32);
        $errmsg = mb_substr(trim((string)($ctx['errmsg'] ?? '')), 0, 500);
        $raw = (string)($ctx['raw'] ?? '');
        $ip = substr(trim((string)($ctx['request_ip'] ?? '')), 0, 64);
        $escalate = (bool)($ctx['escalate'] ?? true) && $orderSn !== '';
        $key = $orderSn !== '' ? $orderSn : ('noref:' . ($type !== '' ? $type : 'unknown') . ':' . date('YmdH'));

        $fingerprint = md5(implode('|', [
            $key, $type, $reason, $event, $payStatus, $raw !== '' ? md5($raw) : '',
        ]));

        $out = [
            'recorded' => false,
            'alert_key' => $key,
            'alert_id' => 0,
            'out_trade_no' => $orderSn,
            'biz_type' => $biz,
            'alert_type' => $type,
            'reason' => $reason,
            'fail_count' => 0,
            'consec_fail' => 0,
            'status' => self::STATUS_PENDING,
            'fingerprint' => $fingerprint,
        ];
        if ($type === '' || !$this->ready()) {
            return $out;
        }

        try {
            $alert = Db::name(self::ALERT_TABLE)->where('alert_key', $key)->find();
            if ($alert) {
                $status = (int)$alert['status'];
                $consec = (int)$alert['consec_fail'] + 1;
                $update = [
                    'fail_count' => Db::raw('fail_count+1'),
                    'consec_fail' => $consec,
                    'alert_type' => $type,
                    'reason' => $reason,
                    'errmsg' => $errmsg,
                    'biz_type' => $biz,
                    'last_event' => $event,
                    'last_pay_status' => $payStatus,
                    'last_fail_time' => $now,
                    'update_time' => $now,
                ];
                if ($status === self::STATUS_RECOVERED || $status === self::STATUS_IGNORED) {
                    // 已恢复/已忽略后再次失败：重新打开
                    $update['status'] = self::STATUS_PENDING;
                    $update['remark'] = '告警再次触发，已重新打开';
                } elseif ($escalate && $consec >= self::PENDING_THRESHOLD
                    && in_array($status, [self::STATUS_PENDING, self::STATUS_MANUAL], true)) {
                    $update['status'] = self::STATUS_MANUAL;
                    $update['remark'] = '同一单号连续失败≥' . self::PENDING_THRESHOLD . ' 次，待人工补单';
                }
                Db::name(self::ALERT_TABLE)->where('alert_id', (int)$alert['alert_id'])->update($update);
                $alert = Db::name(self::ALERT_TABLE)->where('alert_id', (int)$alert['alert_id'])->find();
                $out['alert_id'] = (int)$alert['alert_id'];
                $out['fail_count'] = (int)$alert['fail_count'];
                $out['consec_fail'] = (int)$alert['consec_fail'];
                $out['status'] = (int)$alert['status'];
            } else {
                $alertId = Db::name(self::ALERT_TABLE)->insertGetId([
                    'alert_key' => $key,
                    'out_trade_no' => $orderSn,
                    'biz_type' => $biz,
                    'alert_type' => $type,
                    'reason' => $reason,
                    'errmsg' => $errmsg,
                    'last_event' => $event,
                    'last_pay_status' => $payStatus,
                    'fail_count' => 1,
                    'consec_fail' => 1,
                    'status' => self::STATUS_PENDING,
                    'first_fail_time' => $now,
                    'last_fail_time' => $now,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                $out['alert_id'] = (int)$alertId;
                $out['fail_count'] = 1;
                $out['consec_fail'] = 1;
            }

            // 失败事件明细：同指纹（同一消息被微信重试）只累加 retry_count
            $log = Db::name(self::LOG_TABLE)->where('fingerprint', $fingerprint)->find();
            if ($log) {
                Db::name(self::LOG_TABLE)->where('log_id', (int)$log['log_id'])->update([
                    'retry_count' => Db::raw('retry_count+1'),
                    'errmsg' => $errmsg,
                    'update_time' => $now,
                ]);
            } else {
                Db::name(self::LOG_TABLE)->insert([
                    'alert_id' => $out['alert_id'],
                    'alert_key' => $key,
                    'out_trade_no' => $orderSn,
                    'alert_type' => $type,
                    'reason' => $reason,
                    'errmsg' => $errmsg,
                    'event' => $event,
                    'pay_status' => $payStatus,
                    'fingerprint' => $fingerprint,
                    'retry_count' => 0,
                    'raw_tail' => $raw !== '' ? mb_substr($raw, -1000) : '',
                    'request_ip' => $ip,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            }
            $out['recorded'] = true;
        } catch (\Throwable $e) {
            Log::error('[msd:pay-alert] record fail type=' . $type . ' reason=' . $reason . ' err=' . $e->getMessage());
            return $out;
        }

        // 结构化日志（脱敏：不输出 AppKey/session_key/完整报文）
        Log::error('[msd:pay-alert] ' . json_encode([
            'alert_id' => $out['alert_id'],
            'alert_key' => $key,
            'out_trade_no' => $orderSn,
            'biz_type' => $biz,
            'alert_type' => $type,
            'reason' => $reason,
            'event' => $event,
            'pay_status' => $payStatus,
            'fail_count' => $out['fail_count'],
            'consec_fail' => $out['consec_fail'],
            'status' => $out['status'],
            'errmsg' => $errmsg,
        ], JSON_UNESCAPED_UNICODE));
        return $out;
    }

    /**
     * 支付最终确认成功 → 自动闭环该单号告警（0/1 → 2）
     * @return bool 是否有告警被闭环
     */
    public function markRecovered(string $outTradeNo): bool
    {
        $outTradeNo = trim($outTradeNo);
        if ($outTradeNo === '' || !$this->ready()) {
            return false;
        }
        try {
            $now = date('Y-m-d H:i:s');
            $affected = Db::name(self::ALERT_TABLE)
                ->where('alert_key', $outTradeNo)
                ->whereIn('status', [self::STATUS_PENDING, self::STATUS_MANUAL])
                ->update([
                    'status' => self::STATUS_RECOVERED,
                    'consec_fail' => 0,
                    'last_success_time' => $now,
                    'remark' => '后续回调/补单成功，自动恢复',
                    'update_time' => $now,
                ]);
            if ($affected > 0) {
                Log::info('[msd:pay-alert] recovered alert_key=' . $outTradeNo);
            }
            return $affected > 0;
        } catch (\Throwable $e) {
            Log::error('[msd:pay-alert] markRecovered fail sn=' . $outTradeNo . ' err=' . $e->getMessage());
            return false;
        }
    }

    /** 后台处理：标记已恢复(2)/已忽略(3) */
    public function handle(int $alertId, int $status, int $adminId, string $remark = ''): array
    {
        if (!in_array($status, [self::STATUS_RECOVERED, self::STATUS_IGNORED], true)) {
            throw new \think\exception\ValidateException('处理状态不合法');
        }
        if (!$this->ready()) {
            throw new \think\exception\ValidateException('支付告警表未部署（先执行 DDL 草案）');
        }
        $alert = Db::name(self::ALERT_TABLE)->where('alert_id', $alertId)->find();
        if (!$alert) {
            throw new \think\exception\ValidateException('告警不存在');
        }
        $now = date('Y-m-d H:i:s');
        Db::name(self::ALERT_TABLE)->where('alert_id', $alertId)->update([
            'status' => $status,
            'handled_by' => $adminId,
            'handled_time' => $now,
            'remark' => mb_substr($remark, 0, 255),
            'update_time' => $now,
        ]);
        return Db::name(self::ALERT_TABLE)->where('alert_id', $alertId)->find();
    }

    // =====================================================================
    // 读取：后台看板
    // =====================================================================

    /** 后台红点：待处理 + 待人工补单数量 */
    public function countActionNeeded(): int
    {
        if (!$this->ready()) {
            return 0;
        }
        try {
            return (int)Db::name(self::ALERT_TABLE)
                ->whereIn('status', [self::STATUS_PENDING, self::STATUS_MANUAL])->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 看板总览：今日支付/回调统计 + 失败原因分类 + 对账差异（预留） */
    public function overview(): array
    {
        $today = date('Y-m-d 00:00:00');
        $stats = [
            'order_paid_count' => 0,
            'order_paid_amount' => '0.00',
            'groupbuy_paid_count' => 0,
            'groupbuy_paid_amount' => '0.00',
            'notify_fail_events' => 0,
            'notify_fail_attempts' => 0,
            'success_rate' => 100.0,
            'alert_pending' => 0,
            'alert_manual' => 0,
        ];

        // 今日微信系支付成功（商城组单）
        try {
            $row = Db::name('store_group_order')
                ->where('paid', 1)->where('is_del', 0)
                ->where('pay_time', '>=', $today)
                ->whereIn('pay_type', [1, 2, 3, 6, 8])
                ->field('COUNT(*) AS c, COALESCE(SUM(pay_price),0) AS amt')
                ->find();
            $stats['order_paid_count'] = (int)($row['c'] ?? 0);
            $stats['order_paid_amount'] = number_format((float)($row['amt'] ?? 0), 2, '.', '');
        } catch (\Throwable $e) {
            Log::warning('[msd:pay-monitor] store_group_order stats fail: ' . $e->getMessage());
        }
        // 今日微信系支付成功（社区团购团订单；表可能未部署）
        try {
            $row = Db::name('meishida_group_order')
                ->whereIn('status', [1, 4])->where('is_del', 0)
                ->where('pay_time', '>=', $today)
                ->field('COUNT(*) AS c, COALESCE(SUM(pay_amount),0) AS amt')
                ->find();
            $stats['groupbuy_paid_count'] = (int)($row['c'] ?? 0);
            $stats['groupbuy_paid_amount'] = number_format((float)($row['amt'] ?? 0), 2, '.', '');
        } catch (\Throwable $e) {
            // 社区团购未部署时忽略
        }

        $breakdown = [];
        if ($this->ready()) {
            try {
                $row = Db::name(self::LOG_TABLE)
                    ->where('create_time', '>=', $today)
                    ->whereLike('alert_type', 'notify%')
                    ->field('COUNT(*) AS c, COALESCE(SUM(retry_count),0) AS r')
                    ->find();
                $stats['notify_fail_events'] = (int)($row['c'] ?? 0);
                $stats['notify_fail_attempts'] = $stats['notify_fail_events'] + (int)($row['r'] ?? 0);
                $stats['alert_pending'] = (int)Db::name(self::ALERT_TABLE)->where('status', self::STATUS_PENDING)->count();
                $stats['alert_manual'] = (int)Db::name(self::ALERT_TABLE)->where('status', self::STATUS_MANUAL)->count();
                $breakdown = Db::name(self::LOG_TABLE)
                    ->where('create_time', '>=', $today)
                    ->whereLike('alert_type', 'notify%')
                    ->field('alert_type, reason, COUNT(*) AS events, COALESCE(SUM(retry_count),0) AS retries')
                    ->group('alert_type, reason')
                    ->order('events DESC')
                    ->select()->toArray();
                foreach ($breakdown as &$b) {
                    $b['alert_type'] = (string)$b['alert_type'];
                    $b['reason'] = (string)$b['reason'];
                    $b['events'] = (int)$b['events'];
                    $b['retries'] = (int)$b['retries'];
                    $b['alert_type_text'] = self::TYPE_TEXT[$b['alert_type']] ?? $b['alert_type'];
                    $b['reason_text'] = self::REASON_TEXT[$b['reason']] ?? ($b['reason'] !== '' ? $b['reason'] : '未知原因');
                }
                unset($b);
            } catch (\Throwable $e) {
                Log::warning('[msd:pay-monitor] alert stats fail: ' . $e->getMessage());
            }
        }

        $success = $stats['order_paid_count'] + $stats['groupbuy_paid_count'];
        $denom = $success + $stats['notify_fail_events'];
        $stats['success_rate'] = $denom > 0 ? round($success / $denom * 100, 1) : 100.0;

        return [
            'stats' => $stats,
            'fail_breakdown' => $breakdown,
            'recon' => $this->reconSummary(),
            'alert_ready' => $this->ready(),
            'server_time' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * 对账差异数（预留位）：优先读对账表 eb_meishida_pay_recon_diff，其次读对账 JSON 文件。
     * 契约（agent-142 对账脚本产出）：
     *   {"generated_at":"...","summary":{"diff_count":n,"diff_missing_local":n,"diff_fake_paid":n,"callback_24h":{"post":n,"ok":n,"fail":n}}}
     * JSON 路径：环境变量 MSD_PAY_RECON_JSON，或 runtime/msd_pay_recon/diff.json
     * @return array{available:bool,note:string,...}
     */
    public function reconSummary(): array
    {
        // ① 未来落表形态（表存在即用，字段：status 0未处理/1已处理/2挂起）
        try {
            $diff = (int)Db::name('meishida_pay_recon_diff')->where('status', 0)->count();
            return [
                'available' => true,
                'source' => 'table:eb_meishida_pay_recon_diff',
                'diff_count' => $diff,
                'note' => '来自对账差异表未处理行',
            ];
        } catch (\Throwable $e) {
            // 表未建，走 JSON
        }
        // ② 当前（只读脚本产出 JSON）
        $path = trim((string)env('MSD_PAY_RECON_JSON', ''));
        if ($path === '') {
            $path = app()->getRootPath() . 'runtime' . DIRECTORY_SEPARATOR . 'msd_pay_recon' . DIRECTORY_SEPARATOR . 'diff.json';
        }
        if (!is_file($path)) {
            return [
                'available' => false,
                'source' => 'none',
                'diff_count' => null,
                'note' => '未接入：等对账脚本产出（JSON 契约见报告 §A2）',
            ];
        }
        $json = json_decode((string)@file_get_contents($path), true);
        if (!is_array($json)) {
            return ['available' => false, 'source' => $path, 'diff_count' => null, 'note' => '对账 JSON 解析失败'];
        }
        $summary = is_array($json['summary'] ?? null) ? $json['summary'] : [];
        $diffs = is_array($json['diffs'] ?? null) ? $json['diffs'] : [];
        return [
            'available' => true,
            'source' => $path,
            'generated_at' => (string)($json['generated_at'] ?? ''),
            'diff_count' => (int)($summary['diff_count'] ?? count($diffs)),
            'diff_missing_local' => (int)($summary['diff_missing_local'] ?? 0),
            'diff_fake_paid' => (int)($summary['diff_fake_paid'] ?? 0),
            'diff_amount' => $summary['diff_amount'] ?? null,
            'callback_24h' => is_array($summary['callback_24h'] ?? null) ? $summary['callback_24h'] : null,
            'note' => '来自对账脚本 JSON（只读）',
        ];
    }

    /** 告警查询构造器（每次新建，避免 count/list 复用同一 Query 对象） */
    private function alertQuery(array $where)
    {
        $q = Db::name(self::ALERT_TABLE);
        $status = $where['status'] ?? '';
        if ($status !== '' && $status !== null) {
            $q->where('status', (int)$status);
        }
        $type = trim((string)($where['alert_type'] ?? ''));
        if ($type !== '') {
            $q->where('alert_type', $type);
        }
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $q->where(function ($qq) use ($keyword) {
                $qq->whereLike('out_trade_no', '%' . $keyword . '%')
                    ->whereOr('errmsg', 'like', '%' . $keyword . '%');
            });
        }
        $start = trim((string)($where['start_date'] ?? ''));
        if ($start !== '') {
            $q->where('last_fail_time', '>=', $start . ' 00:00:00');
        }
        $end = trim((string)($where['end_date'] ?? ''));
        if ($end !== '') {
            $q->where('last_fail_time', '<=', $end . ' 23:59:59');
        }
        return $q;
    }

    /** 告警列表（分页 + 状态汇总） */
    public function alertList(array $where, int $page, int $limit): array
    {
        $summary = [
            'pending' => 0,
            'manual' => 0,
            'recovered' => 0,
            'ignored' => 0,
            'total' => 0,
        ];
        if (!$this->ready()) {
            return ['count' => 0, 'list' => [], 'summary' => $summary, 'alert_ready' => false, 'note' => '支付告警表未部署（先执行 DDL 草案）'];
        }
        try {
            $count = (int)$this->alertQuery($where)->count();
            $rows = $this->alertQuery($where)
                ->field('alert_id,alert_key,out_trade_no,biz_type,alert_type,reason,errmsg,last_event,last_pay_status,fail_count,consec_fail,status,first_fail_time,last_fail_time,last_success_time,handled_by,handled_time,remark,create_time,update_time')
                ->order('status ASC')
                ->order('last_fail_time DESC')
                ->page(max(1, $page), max(1, $limit))
                ->select()->toArray();
            foreach ($rows as &$r) {
                $r['alert_id'] = (int)$r['alert_id'];
                $r['fail_count'] = (int)$r['fail_count'];
                $r['consec_fail'] = (int)$r['consec_fail'];
                $r['status'] = (int)$r['status'];
                $r['status_text'] = self::STATUS_TEXT[$r['status']] ?? '未知';
                $r['alert_type_text'] = self::TYPE_TEXT[$r['alert_type']] ?? $r['alert_type'];
                $r['reason_text'] = self::REASON_TEXT[$r['reason']] ?? ($r['reason'] !== '' ? $r['reason'] : '未知原因');
            }
            unset($r);
            $summary['pending'] = (int)Db::name(self::ALERT_TABLE)->where('status', self::STATUS_PENDING)->count();
            $summary['manual'] = (int)Db::name(self::ALERT_TABLE)->where('status', self::STATUS_MANUAL)->count();
            $summary['recovered'] = (int)Db::name(self::ALERT_TABLE)->where('status', self::STATUS_RECOVERED)->count();
            $summary['ignored'] = (int)Db::name(self::ALERT_TABLE)->where('status', self::STATUS_IGNORED)->count();
            $summary['total'] = $summary['pending'] + $summary['manual'] + $summary['recovered'] + $summary['ignored'];
            return ['count' => $count, 'list' => $rows, 'summary' => $summary, 'alert_ready' => true];
        } catch (\Throwable $e) {
            Log::error('[msd:pay-monitor] alertList fail: ' . $e->getMessage());
            return ['count' => 0, 'list' => [], 'summary' => $summary, 'alert_ready' => true, 'note' => '查询失败：' . $e->getMessage()];
        }
    }

    /** 告警详情（含失败明细，按消息去重后展示重试次数） */
    public function alertDetail(int $alertId): array
    {
        if (!$this->ready()) {
            throw new \think\exception\ValidateException('支付告警表未部署（先执行 DDL 草案）');
        }
        $alert = Db::name(self::ALERT_TABLE)->where('alert_id', $alertId)->find();
        if (!$alert) {
            throw new \think\exception\ValidateException('告警不存在');
        }
        $alert['alert_id'] = (int)$alert['alert_id'];
        $alert['fail_count'] = (int)$alert['fail_count'];
        $alert['consec_fail'] = (int)$alert['consec_fail'];
        $alert['status'] = (int)$alert['status'];
        $alert['status_text'] = self::STATUS_TEXT[$alert['status']] ?? '未知';
        $alert['alert_type_text'] = self::TYPE_TEXT[$alert['alert_type']] ?? (string)$alert['alert_type'];
        $alert['reason_text'] = self::REASON_TEXT[$alert['reason']] ?? ((string)$alert['reason'] !== '' ? $alert['reason'] : '未知原因');
        $logs = Db::name(self::LOG_TABLE)
            ->where('alert_id', $alertId)
            ->field('log_id,alert_type,reason,errmsg,event,pay_status,fingerprint,retry_count,raw_tail,request_ip,create_time,update_time')
            ->order('log_id DESC')
            ->limit(50)
            ->select()->toArray();
        foreach ($logs as &$l) {
            $l['retry_count'] = (int)$l['retry_count'];
            $l['reason_text'] = self::REASON_TEXT[(string)$l['reason']] ?? ((string)$l['reason'] !== '' ? $l['reason'] : '未知原因');
        }
        unset($l);
        return ['alert' => $alert, 'logs' => $logs];
    }

    /** 按单号找告警（补单回放成功后闭环用） */
    public function findByOrderSn(string $outTradeNo): ?array
    {
        if ($outTradeNo === '' || !$this->ready()) {
            return null;
        }
        try {
            $row = Db::name(self::ALERT_TABLE)->where('alert_key', $outTradeNo)->find();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
