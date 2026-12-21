<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约通知服务（订阅消息模板配置读取 + 站内信/降级）
// | OWNER: b3-be-core（基础能力）| b3-be-flow-b（触发接线）
// | 原则：
// |   1) 站内消息必写（eb_meishida_notice，失败不影响主流程）；
// |   2) 订阅消息按 eb_meishida_notify_config 读取模板/字段/页面；
// |      缺模板 ID 时按 FALLBACK_TEMPLATES 兜底并记 fallback（日志表 eb_meishida_notify_log）；
// |      发送失败/无 openid/模板缺失一律吞异常、写日志、不阻断业务；
// |   3) P0 模板（施工单 §4.5）：
// |      商户新订单 order_new、买家物流状态 logistics_status、买家发货 order_delivery、
// |      已签收/异常走站内。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use app\common\repositories\meishida\NoticeRepository;
use app\common\repositories\meishida\NotifyConfigRepository;
use crmeb\services\wechat\MiniProgram;
use think\facade\Db;
use think\facade\Log;

class LogisticsNotifyService
{
    const KEY_ORDER_NEW = 'order_new';
    const KEY_LOGISTICS_STATUS = 'logistics_status';
    const KEY_ORDER_DELIVERY = 'order_delivery';
    const KEY_PICKUP_STATUS = 'pickup_status';

    /** 缺模板 ID 时的兜底模板（P0：order_new 暂用支付模板；logistics_status 暂用发货模板） */
    const FALLBACK_TEMPLATES = [
        self::KEY_ORDER_NEW => 'T5nR07NPZIxQIO2RTIizxaZu1yOwYl6h_pVfhEbhcko',
        self::KEY_LOGISTICS_STATUS => 'TqTA_tPrmSNl8giy98suPBU6zaeXEj-GetVP0GNYRc4',
        self::KEY_ORDER_DELIVERY => 'TqTA_tPrmSNl8giy98suPBU6zaeXEj-GetVP0GNYRc4',
    ];

    const DEFAULT_PAGES = [
        self::KEY_ORDER_NEW => '/pages/meishida-merchant/merchant-dashboard',
        self::KEY_LOGISTICS_STATUS => '/pages/meishida-order/order-detail',
        self::KEY_ORDER_DELIVERY => '/pages/meishida-order/order-detail',
    ];

    /** 订阅消息关键词长度上限（微信规则，超出会整条失败） */
    const LENGTH_LIMIT = [
        'thing' => 20,
        'phrase' => 5,
        'character_string' => 32,
        'amount' => 10,
        'name' => 10,
        'number' => 32,
        'date' => 20,
        'time' => 20,
    ];

    /** @var NotifyConfigRepository */
    protected $configRepo;

    /** @var NoticeRepository */
    protected $noticeRepo;

    /** 是否允许真实发送订阅消息（测试/演练可置 false 只走站内+日志） */
    protected $subscribeEnabled;

    public function __construct(?NotifyConfigRepository $configRepo = null, ?NoticeRepository $noticeRepo = null, ?bool $subscribeEnabled = null)
    {
        $this->configRepo = $configRepo ?: app()->make(NotifyConfigRepository::class);
        $this->noticeRepo = $noticeRepo ?: app()->make(NoticeRepository::class);
        $this->subscribeEnabled = $subscribeEnabled ?? true;
    }

    // ------------------------------------------------------------------
    // 配置读取（供测试/运维核验）
    // ------------------------------------------------------------------

    /**
     * 读取某 notify_key 的生效配置（含兜底标记）
     * @return array{key:string,template_id:string,page:string,fields_json:array,status:int,fallback:bool,remark:string}
     */
    public function notifyConfig(string $key): array
    {
        $row = null;
        try {
            $row = $this->configRepo->getByKey($key);
        } catch (\Throwable $e) {
            $row = null;
        }
        $templateId = $row ? trim((string)$row['template_id']) : '';
        $fallback = false;
        if ($templateId === '' && isset(self::FALLBACK_TEMPLATES[$key])) {
            $templateId = self::FALLBACK_TEMPLATES[$key];
            $fallback = true;
        }
        $page = $row ? trim((string)$row['page']) : '';
        if ($page === '') $page = self::DEFAULT_PAGES[$key] ?? '';
        return [
            'key' => $key,
            'template_id' => $templateId,
            'page' => $page,
            'fields_json' => $row ? (array)$row['fields_json'] : [],
            'status' => $row ? (int)$row['status'] : 1,
            'fallback' => $fallback,
            'remark' => $row ? (string)$row['remark'] : '配置不存在，使用内置兜底',
        ];
    }

    // ------------------------------------------------------------------
    // 基础通道
    // ------------------------------------------------------------------

    /**
     * 发送订阅消息（失败/缺配置不抛异常）
     * @param array $data 槽位 => 值（如 ['thing1'=>'...','amount2'=>'99.00']）
     * @return array{sent:bool,channel:string,result:string,template_id:string,fallback:bool}
     */
    public function dispatchSubscribe(string $key, int $uid, string $bizId, array $data, string $page = ''): array
    {
        $cfg = $this->notifyConfig($key);
        $out = [
            'sent' => false,
            'channel' => 'subscribe',
            'result' => 'skip',
            'template_id' => $cfg['template_id'],
            'fallback' => $cfg['fallback'],
        ];
        try {
            if ($cfg['status'] !== 1) {
                $out['result'] = 'skip_disabled';
                $this->log($key, $uid, $bizId, '', '', 'skip_disabled', '通知配置未启用');
                return $out;
            }
            if ($cfg['template_id'] === '') {
                $out['result'] = 'skip_no_template';
                $this->log($key, $uid, $bizId, '', '', 'skip_no_template', '未配置 template_id 且无兜底模板');
                return $out;
            }
            if (!$this->subscribeEnabled) {
                $out['result'] = 'skip_subscribe_off';
                $this->log($key, $uid, $bizId, '', '', 'skip_subscribe_off', '演练环境关闭真实订阅发送');
                return $out;
            }
            $openid = $this->openidOf($uid);
            if ($openid === '') {
                $out['result'] = 'skip_no_openid';
                $this->log($key, $uid, $bizId, '', '', 'skip_no_openid', '用户无小程序 openid');
                return $out;
            }
            $payload = $this->truncateData($data);
            if (!$payload) {
                $out['result'] = 'skip_no_data';
                $this->log($key, $uid, $bizId, $openid, '', 'skip_no_data', '无可用模板字段');
                return $out;
            }
            $page = $page !== '' ? $page : $cfg['page'];
            $page = str_replace('{biz_id}', $bizId, $page);
            $response = MiniProgram::sendSubscribeTemlate($openid, $cfg['template_id'], $payload, $page);
            $res = $response->toArray(false);
            $errcode = (int)($res['errcode'] ?? -1);
            $payloadJson = json_encode(['page' => $page, 'data' => $payload], JSON_UNESCAPED_UNICODE);
            if ($errcode === 0) {
                $out['sent'] = true;
                $out['result'] = 'ok';
                $this->log($key, $uid, $bizId, $openid, $payloadJson, 'ok', '发送成功' . ($cfg['fallback'] ? '（兜底模板）' : ''));
                return $out;
            }
            $out['result'] = 'fail_errcode';
            $this->log($key, $uid, $bizId, $openid, $payloadJson, 'fail_errcode',
                mb_substr('errcode=' . $errcode . ' ' . (string)($res['errmsg'] ?? ''), 0, 255));
            return $out;
        } catch (\Throwable $e) {
            $out['result'] = 'fail_exception';
            $this->log($key, $uid, $bizId, '', '', 'fail_exception', mb_substr($e->getMessage(), 0, 255));
            return $out;
        }
    }

    /** 仅站内消息（必达；失败吞掉） */
    public function inApp(int $uid, string $type, string $title, string $content, string $link = '', int $merId = 0): bool
    {
        if ($uid <= 0) return false;
        try {
            $this->noticeRepo->add($uid, $type, $title, $content, $link, $merId);
            return true;
        } catch (\Throwable $e) {
            try {
                Log::error('B3 notify inApp failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return false;
        }
    }

    // ------------------------------------------------------------------
    // P0 通知事件（施工单 §4.5）
    // ------------------------------------------------------------------

    /**
     * 支付成功（同城灰度）→ 商户：站内 + order_new 订阅（缺专用模板时用支付模板兜底）
     * @param int $merchantUid 商户接收人 uid（调用方解析；<=0 则只记日志不发送）
     */
    public function orderNew(int $merchantUid, int $merId, array $order): array
    {
        $orderSn = (string)($order['order_sn'] ?? '');
        $amount = number_format((float)($order['pay_price'] ?? 0), 2, '.', '');
        $out = ['event' => 'order_new', 'inApp' => false, 'subscribe' => null];
        if ($merchantUid > 0) {
            $out['inApp'] = $this->inApp(
                $merchantUid,
                'order_new',
                '新订单提醒',
                '订单 ' . $orderSn . ' 已支付 ¥' . $amount . '，请及时备货/打单',
                '/pages/meishida-logistics/merchant-orders?orderSn=' . urlencode($orderSn),
                $merId
            );
        }
        // V5.1 字段映射修正：order_new 复用「订单支付成功通知」模板 T5nR07NP…
        // 该模板关键词固定为 商品名称(thing1)/订单编号(character_string2)/订单金额(amount3)/
        // 支付时间(time4)/收货地址(thing5)，必须 5 槽齐全，否则微信返回 47003。
        // 原实现只传 thing1/amount2/thing3 且把订单号塞进 thing1（槽位类型错）→ 真发必失败。
        $goodsName = (string)($order['product_name'] ?? ($order['goods_name'] ?? ''));
        if ($goodsName === '') $goodsName = '同城配送商品';
        $address = (string)($order['receiver_address'] ?? ($order['address'] ?? ''));
        if ($address === '') $address = '详见订单';
        $payTime = (string)($order['pay_time'] ?? '');
        if ($payTime === '') $payTime = date('Y-m-d H:i:s');
        $out['subscribe'] = $this->dispatchSubscribe(self::KEY_ORDER_NEW, $merchantUid, $orderSn, [
            'thing1' => mb_substr($goodsName, 0, 20),
            'character_string2' => mb_substr($orderSn, 0, 32),
            'amount3' => $amount,
            'time4' => $payTime,
            'thing5' => mb_substr($address, 0, 20),
        ]);
        return $out;
    }

    /**
     * 买家物流状态（冷库收货/已分拣/已送达待签收）：站内 + logistics_status 订阅
     */
    public function logisticsStatus(int $buyerUid, int $orderId, string $statusText, array $order = []): array
    {
        $orderSn = (string)($order['order_sn'] ?? '');
        $qty = (int)($order['qty'] ?? 0);
        $link = '/pages/meishida-order/order-detail?order_id=' . $orderId;
        $out = ['event' => 'logistics_status', 'inApp' => false, 'subscribe' => null];
        $out['inApp'] = $this->inApp(
            $buyerUid,
            'order_delivery',
            '物流状态更新',
            '订单 ' . $orderSn . '：' . $statusText,
            $link,
            (int)($order['mer_id'] ?? 0)
        );
        // V5.1 字段映射修正：logistics_status 模板「购物（实体物流）服务动态」关键词为
        // 商品数量(number1，必须是数字) + 商品详情(thing2，状态文案)。
        // 原实现把订单号塞进 number1（非数字）→ 微信 47003；改为数量 + 状态文案。
        $out['subscribe'] = $this->dispatchSubscribe(self::KEY_LOGISTICS_STATUS, $buyerUid, (string)$orderId, [
            'number1' => (string)max(1, $qty),
            'thing2' => mb_substr($statusText !== '' ? $statusText : '物流状态更新', 0, 20),
        ], $link);
        return $out;
    }

    /**
     * 交邮政/已发货：买家站内 + order_delivery 订阅（复用旧发货模板）
     */
    public function orderDelivery(int $buyerUid, int $orderId, array $order = []): array
    {
        $orderSn = (string)($order['order_sn'] ?? '');
        $logisticsNo = (string)($order['logistics_no'] ?? '');
        $receiver = (string)($order['receiver_name'] ?? ($order['name'] ?? ''));
        $address = (string)($order['receiver_address'] ?? ($order['address'] ?? ''));
        $link = '/pages/meishida-order/order-detail?order_id=' . $orderId;
        $out = ['event' => 'order_delivery', 'inApp' => false, 'subscribe' => null];
        $out['inApp'] = $this->inApp(
            $buyerUid,
            'order_delivery',
            '订单已发货',
            '订单 ' . $orderSn . ' 已交邮政发出（' . ($logisticsNo !== '' ? '物流单号 ' . $logisticsNo : '同城配送') . '）',
            $link,
            (int)($order['mer_id'] ?? 0)
        );
        $out['subscribe'] = $this->dispatchSubscribe(self::KEY_ORDER_DELIVERY, $buyerUid, (string)$orderId, [
            'thing1' => '同城配送商品',
            'character_string2' => $orderSn,
            'thing3' => $address !== '' ? $address : '同城配送',
            'thing4' => $receiver !== '' ? $receiver : '收件人',
            'character_string5' => $logisticsNo !== '' ? $logisticsNo : (string)$orderId,
        ], $link);
        return $out;
    }

    /**
     * 已签收：买家 + 商户站内（含 48h 售后提示；不订阅）
     */
    public function signed(int $buyerUid, int $merchantUid, int $merId, array $order = []): array
    {
        $orderSn = (string)($order['order_sn'] ?? '');
        $orderId = (int)($order['order_id'] ?? 0);
        $out = ['event' => 'signed', 'inAppBuyer' => false, 'inAppMerchant' => false, 'subscribe' => null];
        $out['inAppBuyer'] = $this->inApp(
            $buyerUid,
            'order_delivery',
            '订单已签收',
            '订单 ' . $orderSn . ' 已签收，如有问题请在 48 小时内申请售后',
            '/pages/meishida-order/order-detail?order_id=' . $orderId,
            $merId
        );
        if ($merchantUid > 0) {
            $out['inAppMerchant'] = $this->inApp(
                $merchantUid,
                'order_new',
                '订单已签收',
                '订单 ' . $orderSn . ' 买家已签收',
                '/pages/meishida-logistics/merchant-orders?orderSn=' . urlencode($orderSn),
                $merId
            );
        }
        return $out;
    }

    /**
     * 异常/超时：平台/责任方站内（必达；不订阅）
     * @param int[] $recipientUids 平台运营/责任方接收人 uid 列表
     */
    public function exception(array $recipientUids, array $exception): array
    {
        $exceptionNo = (string)($exception['exception_no'] ?? '');
        $typeText = (string)($exception['type_text'] ?? ($exception['type'] ?? '异常'));
        $orderSn = (string)($exception['order_sn'] ?? '');
        $desc = (string)($exception['description'] ?? '');
        $link = '/pages/meishida-logistics/exception?exceptionNo=' . urlencode($exceptionNo);
        $sent = 0;
        $recipients = array_values(array_unique(array_filter(array_map('intval', $recipientUids), function ($v) {
            return $v > 0;
        })));
        foreach ($recipients as $uid) {
            if ($this->inApp($uid, 'logistics_exception', '物流异常提醒', '订单 ' . $orderSn . ' 发生' . $typeText . '异常：' . $desc, $link, 0)) {
                $sent++;
            }
        }
        return ['event' => 'exception', 'inAppCount' => $sent, 'recipients' => count($recipients)];
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    protected function log(string $key, int $uid, string $bizId, string $openid, string $payloadJson, string $result, string $remark): void
    {
        try {
            $this->configRepo->log([
                'notify_key' => $key,
                'uid' => $uid,
                'openid' => $openid,
                'biz_id' => $bizId,
                'payload_json' => $payloadJson,
                'result' => $result,
                'remark' => $remark,
            ]);
        } catch (\Throwable $e) {
            try {
                Log::error('B3 notify log failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }

    /** uid → 小程序 openid（不可用返回空串） */
    public function openidOf(int $uid): string
    {
        if ($uid <= 0) return '';
        try {
            $wechatUserId = (int)Db::name('user')->where('uid', $uid)->value('wechat_user_id');
            if ($wechatUserId <= 0) return '';
            return (string)Db::name('wechat_user')->where('wechat_user_id', $wechatUserId)->value('routine_openid');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** 按微信关键词类型截断 */
    public function truncateData(array $data): array
    {
        $out = [];
        foreach ($data as $slot => $value) {
            $slot = (string)$slot;
            $value = trim((string)$value);
            if ($value === '') continue;
            $type = preg_replace('/\d+$/', '', $slot);
            $limit = self::LENGTH_LIMIT[$type] ?? 32;
            $out[$slot] = mb_substr($value, 0, $limit);
        }
        return $out;
    }
}
