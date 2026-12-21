<?php
// +----------------------------------------------------------------------
// | 每食达二开：IM 自动消息服务（D-479 / 阶段 5 · E5）
// | 沿用 CRMEB IM 内核（eb_store_service / store_service_log / store_service_user）：
// |   msn_type=1 文本，4 商品卡，5 订单卡（内核已支持，前端 chat 页已渲染）。
// | 本服务负责：开通商家客服账号 + 订单事件自动消息（文本/订单卡）。
// | 红线：异常一律内吞，绝不阻断定价/发货/售后/报价主流程；不涉及价格计算。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\model\store\service\StoreServiceLog;
use app\common\repositories\store\service\StoreServiceLogRepository;
use app\common\repositories\store\service\StoreServiceUserRepository;
use crmeb\services\SwooleTaskService;
use think\facade\Db;
use think\facade\Log;

class ImMessageService
{
    const SERVICE = 'store_service';
    const LOG = 'store_service_log';
    const MSG_TEXT = 1;
    const MSG_PRODUCT = 4;
    const MSG_ORDER = 5;

    /** 开通/补建商家客服账号（幂等；uid 绑定商家管理员，支持 kefu 扫码登录） */
    public function ensureService(int $merId): array
    {
        $mer = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$mer) return ['mer_id' => $merId, 'created' => false, 'reason' => 'no_merchant'];

        $exists = Db::name(self::SERVICE)->where('mer_id', $merId)->where('is_del', 0)->find();
        if ($exists) {
            return ['mer_id' => $merId, 'created' => false, 'reason' => 'exists', 'service_id' => (int)$exists['service_id']];
        }

        $adminUid = (int)Db::name('meishida_merchant_staff')
            ->where('mer_id', $merId)->where('role', 1)->where('is_del', 0)
            ->order('id ASC')->value('uid');
        $account = 'msd_mer_' . $merId;
        if (Db::name(self::SERVICE)->where('account', $account)->count()) {
            $account .= '_' . substr(md5((string)time()), 0, 6);
        }
        $id = (int)Db::name(self::SERVICE)->insertGetId([
            'mer_id' => $merId,
            'uid' => $adminUid,
            'avatar' => (string)($mer['mer_avatar'] ?? ''),
            'nickname' => (string)($mer['mer_name'] ?? ''),
            'account' => $account,
            'pwd' => password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT),
            'is_open' => 1,
            'status' => 1,
            'notify' => 0,
            'phone' => (string)($mer['service_phone'] ?? ''),
            'customer' => 0,
            'is_verify' => 1,
            'is_goods' => 0,
            'sort' => 0,
            'is_del' => 0,
        ]);
        return ['mer_id' => $merId, 'created' => true, 'service_id' => $id, 'account' => $account, 'uid' => $adminUid];
    }

    /** 平台客服账号（mer_id=0，幂等；uid=0 不用于 /kefu 网页登录） */
    public function ensurePlatformService(): array
    {
        $exists = Db::name(self::SERVICE)->where('mer_id', 0)
            ->where('account', 'msd_platform')->where('is_del', 0)->find();
        if ($exists) {
            return ['mer_id' => 0, 'created' => false, 'reason' => 'exists', 'service_id' => (int)$exists['service_id']];
        }
        $id = (int)Db::name(self::SERVICE)->insertGetId([
            'mer_id' => 0,
            'uid' => 0,
            'avatar' => '',
            'nickname' => '每食达平台客服',
            'account' => 'msd_platform',
            'pwd' => '',
            'is_open' => 1,
            'status' => 1,
            'notify' => 0,
            'phone' => '',
            'customer' => 0,
            'is_verify' => 0,
            'is_goods' => 0,
            'sort' => 0,
            'is_del' => 0,
        ]);
        return ['mer_id' => 0, 'created' => true, 'service_id' => $id, 'account' => 'msd_platform'];
    }

    /**
     * 客服回复（HTTP）：后台/商家共用。
     * 说明：优先指定客服；其次在线客服；再次该商户任一客服；最后幂等开通。
     */
    public function serviceReply(int $merId, int $uid, string $text, int $serviceId = 0): array
    {
        if ($merId < 0 || $uid <= 0) return ['sent' => false, 'reason' => 'invalid_args'];
        $text = trim(strip_tags($text));
        if ($text === '') return ['sent' => false, 'reason' => 'empty'];
        if (mb_strlen($text) > 180) $text = mb_substr($text, 0, 180);

        $service = null;
        if ($serviceId > 0) {
            $service = Db::name(self::SERVICE)->where('service_id', $serviceId)
                ->where('mer_id', $merId)->where('is_del', 0)->find();
        }
        if (!$service) {
            $service = Db::name(self::SERVICE)->where('mer_id', $merId)
                ->where('is_open', 1)->where('status', 1)->where('is_del', 0)
                ->order('sort DESC, service_id ASC')->find();
        }
        if (!$service) {
            $service = Db::name(self::SERVICE)->where('mer_id', $merId)->where('is_del', 0)
                ->order('status DESC, is_open DESC, service_id ASC')->find();
        }
        if (!$service) {
            $merId === 0 ? $this->ensurePlatformService() : $this->ensureService($merId);
            $service = Db::name(self::SERVICE)->where('mer_id', $merId)->where('is_del', 0)
                ->order('status DESC, is_open DESC, service_id ASC')->find();
        }
        if (!$service) return ['sent' => false, 'reason' => 'no_service'];

        try {
            $now = time();
            $logId = (int)Db::name(self::LOG)->insertGetId([
                'mer_id' => $merId,
                'msn' => $text,
                'uid' => $uid,
                'service_id' => (int)$service['service_id'],
                'create_time' => date('Y-m-d H:i:s', $now),
                'type' => 0,
                'service_type' => 0,
                'remind' => 0,
                'send_type' => 1,
                'msn_type' => self::MSG_TEXT,
            ]);
            $log = StoreServiceLog::find($logId);
            if ($log) {
                app()->make(StoreServiceUserRepository::class)->updateInfo($log, false);
                $logRepo = app()->make(StoreServiceLogRepository::class);
                $logRepo->getSendData($log);
                $data = $log->toArray();
                $data['send_time'] = $now;
                $data['send_date'] = date('H:i', $now);
                $data['service'] = [
                    'service_id' => (int)$service['service_id'],
                    'avatar' => (string)$service['avatar'],
                    'nickname' => (string)$service['nickname'],
                ];
                try {
                    SwooleTaskService::chatToUser(['uid' => $uid, 'data' => $data, 'except' => []]);
                } catch (\Throwable $e) {
                    Log::warning('D547 im reply push fail: ' . $e->getMessage());
                }
            }
            // D-585：站内消息 + 订阅消息（失败不影响回复）
            try {
                app()->make(NoticeCenterService::class)->kefuReply(
                    $uid, $merId, (string)$service['nickname'], $text
                );
            } catch (\Throwable $e) {
                Log::warning('D585 kefu notice fail: ' . $e->getMessage());
            }
            return ['sent' => true, 'log_id' => $logId, 'service_id' => (int)$service['service_id'], 'msn' => $text];
        } catch (\Throwable $e) {
            Log::warning('D547 im reply fail: ' . $e->getMessage());
            return ['sent' => false, 'reason' => 'exception'];
        }
    }

    /**
     * AI 自动回复（2026-12-22「自动回复全开放」）。
     * 与 serviceReply 的差别（买家端能看出是 AI 回的）：
     *   ① 站内消息类型用 kefu_ai、标题固定「AI 自动回复」；
     *   ② WS 推送数据带 sender_type=ai / ai_label=AI 自动回复 / ai_intent；
     *   ③ 不触发「客服回复」订阅模板（AI 是即时答复，避免与人工回复模板重复打扰）。
     * 入参由 V6KefuAutoReplyService 传入（已经过三道闸）；本方法只负责落库 + 推送。
     */
    public function aiReply(int $merId, int $uid, string $text, string $intentKey = '', string $intentText = '', string $traceId = ''): array
    {
        if ($merId < 0 || $uid <= 0) return ['sent' => false, 'reason' => 'invalid_args'];
        $text = trim(strip_tags($text));
        if ($text === '') return ['sent' => false, 'reason' => 'empty'];
        if (mb_strlen($text) > 180) $text = mb_substr($text, 0, 180);

        $service = Db::name(self::SERVICE)->where('mer_id', $merId)
            ->where('is_open', 1)->where('status', 1)->where('is_del', 0)
            ->order('sort DESC, service_id ASC')->find();
        if (!$service) {
            $service = Db::name(self::SERVICE)->where('mer_id', $merId)->where('is_del', 0)
                ->order('status DESC, is_open DESC, service_id ASC')->find();
        }
        if (!$service) {
            $merId === 0 ? $this->ensurePlatformService() : $this->ensureService($merId);
            $service = Db::name(self::SERVICE)->where('mer_id', $merId)->where('is_del', 0)
                ->order('status DESC, is_open DESC, service_id ASC')->find();
        }
        if (!$service) return ['sent' => false, 'reason' => 'no_service'];

        try {
            $now = time();
            $logId = (int)Db::name(self::LOG)->insertGetId([
                'mer_id' => $merId,
                'msn' => $text,
                'uid' => $uid,
                'service_id' => (int)$service['service_id'],
                'create_time' => date('Y-m-d H:i:s', $now),
                'type' => 0,
                'service_type' => 0,
                'remind' => 0,
                'send_type' => 1,
                'msn_type' => self::MSG_TEXT,
            ]);
            $log = StoreServiceLog::find($logId);
            if ($log) {
                app()->make(StoreServiceUserRepository::class)->updateInfo($log, false);
                $logRepo = app()->make(StoreServiceLogRepository::class);
                $logRepo->getSendData($log);
                $data = $log->toArray();
                $data['send_time'] = $now;
                $data['send_date'] = date('H:i', $now);
                $data['sender_type'] = 'ai';
                $data['ai_label'] = 'AI 自动回复';
                $data['ai_intent'] = $intentKey;
                $data['ai_intent_text'] = $intentText;
                $data['ai_trace_id'] = $traceId;
                $data['service'] = [
                    'service_id' => (int)$service['service_id'],
                    'avatar' => (string)$service['avatar'],
                    'nickname' => (string)$service['nickname'],
                ];
                try {
                    SwooleTaskService::chatToUser(['uid' => $uid, 'data' => $data, 'except' => []]);
                } catch (\Throwable $e) {
                    Log::warning('kefu ai reply push fail: ' . $e->getMessage());
                }
            }
            // 站内消息：买家消息中心显示「AI 自动回复」（type=kefu_ai 由 NoticeRepository::TYPE_TEXT 映射）
            try {
                app()->make(NoticeCenterService::class)->push(
                    $uid,
                    'kefu_ai',
                    'AI 自动回复',
                    $text,
                    '/pages/meishida-cate/kefu?mer_id=' . $merId,
                    $merId
                );
            } catch (\Throwable $e) {
                Log::warning('kefu ai notice fail: ' . $e->getMessage());
            }
            return ['sent' => true, 'log_id' => $logId, 'service_id' => (int)$service['service_id'], 'msn' => $text];
        } catch (\Throwable $e) {
            Log::warning('kefu ai reply fail: ' . $e->getMessage());
            return ['sent' => false, 'reason' => 'exception'];
        }
    }

    /** 文本消息 */
    public function text(int $merId, int $uid, string $text): array

    {
        $text = trim(strip_tags($text));
        if ($text === '') return ['sent' => false, 'reason' => 'empty'];
        if (mb_strlen($text) > 180) $text = mb_substr($text, 0, 180);
        return $this->send($merId, $uid, self::MSG_TEXT, $text);
    }

    /** 订单卡消息（先发提示文本，再发订单卡；msn=order_id） */
    public function orderCard(int $merId, int $uid, int $orderId, string $tip = ''): array
    {
        $order = Db::name('store_order')->where('order_id', $orderId)
            ->where('uid', $uid)->where('mer_id', $merId)->field('order_id')->find();
        if (!$order) return ['sent' => false, 'reason' => 'invalid_order'];
        if ($tip !== '') $this->text($merId, $uid, $tip);
        return $this->send($merId, $uid, self::MSG_ORDER, (string)$orderId);
    }

    /** 落库 + 会话未读 + WebSocket 推送（全部异常内吞） */
    private function send(int $merId, int $uid, int $msnType, string $msn): array
    {
        if ($merId <= 0 || $uid <= 0) return ['sent' => false, 'reason' => 'invalid_args'];
        $service = Db::name(self::SERVICE)->where('mer_id', $merId)
            ->where('is_open', 1)->where('status', 1)->where('is_del', 0)
            ->order('sort DESC, service_id ASC')->find();
        if (!$service) return ['sent' => false, 'reason' => 'no_service'];

        try {
            $now = time();
            $logId = (int)Db::name(self::LOG)->insertGetId([
                'mer_id' => $merId,
                'msn' => $msn,
                'uid' => $uid,
                'service_id' => (int)$service['service_id'],
                'create_time' => date('Y-m-d H:i:s', $now),
                'type' => 0,
                'service_type' => 0,
                'remind' => 0,
                'send_type' => 1,
                'msn_type' => $msnType,
            ]);

            $logRepo = app()->make(StoreServiceLogRepository::class);
            $log = StoreServiceLog::find($logId);
            if ($log) {
                app()->make(StoreServiceUserRepository::class)->updateInfo($log, false);
                $logRepo->getSendData($log);
                $data = $log->toArray();
                $data['send_time'] = $now;
                $data['send_date'] = date('H:i', $now);
                $data['service'] = [
                    'service_id' => (int)$service['service_id'],
                    'avatar' => (string)$service['avatar'],
                    'nickname' => (string)$service['nickname'],
                ];
                try {
                    SwooleTaskService::chatToUser(['uid' => $uid, 'data' => $data, 'except' => []]);
                } catch (\Throwable $e) {
                    Log::warning('D479 im push fail: ' . $e->getMessage());
                }
            }
            return ['sent' => true, 'log_id' => $logId, 'msn_type' => $msnType, 'service_id' => (int)$service['service_id']];
        } catch (\Throwable $e) {
            Log::warning('D479 im send fail: ' . $e->getMessage());
            return ['sent' => false, 'reason' => 'exception'];
        }
    }
}
