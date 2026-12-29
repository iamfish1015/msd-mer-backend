<?php
// +----------------------------------------------------------------------
// | 每食达 · 微信支付 B2b（门店助手）直连支付服务
// +----------------------------------------------------------------------
// | 官方契约（核实时间 2026-12-13，文档最后编辑 2026-10-21）：
// |  - 小程序端：wx.requestCommonPayment（基础库 2.19.2+），mode=retail_pay_goods，
// |    signData 为 JSON 字符串；paySig = hex(HMAC_SHA256(AppKey, 'requestCommonPayment&' + signData))；
// |    signature = hex(HMAC_SHA256(session_key, signData))。
// |  - B2b 直连（门店助手）**没有服务端下单接口**：订单由小程序端 requestCommonPayment 创建；
// |    服务端只有 getorder / closeb2border / refund / getrefund / getappkey / downloadbill 等，
// |    签名统一为 pay_sig = hex(HMAC_SHA256(AppKey, uri + '&' + post_body))（refund 用现网 AppKey）。
// |  - 支付/退款通知走【小程序消息推送】（开发-开发管理-消息推送配置：URL + Token + EncodingAESKey，
// |    建议安全模式 + JSON 格式）；成功应答 success 或空串。
// |  - 本链路不使用商户 APIv3 密钥/商户私钥，也不需要证书（那是普通 v3 商户 API 的签名材料）。
// |  - 官方文档：https://developers.weixin.qq.com/miniprogram/dev/platform-capabilities/industry/B2b_store_assistant.html
// |              https://developers.weixin.qq.com/miniprogram/dev/api/payment/wx.requestCommonPayment.html
// |              https://developers.weixin.qq.com/miniprogram/dev/framework/server-ability/message-push.html
// +----------------------------------------------------------------------
// | 安全约定：任何日志/异常都不输出 AppKey、appsecret、access_token、session_key 明文。
// +----------------------------------------------------------------------

namespace app\common\services\pay;

use app\common\repositories\wechat\WechatUserRepository;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class B2bPayService
{
    /** 小程序端支付类型：B2b 支付固定值 */
    public const MODE = 'retail_pay_goods';

    /** 微信小程序服务端 API 根地址 */
    private const API_BASE = 'https://api.weixin.qq.com';

    /** access_token 缓存键（稳定版接口凭据，TTL 见 accessToken()） */
    private const TOKEN_CACHE_KEY = 'msd_b2b_access_token';

    /** @var array|null 请求内配置缓存 */
    private $config = null;

    // =====================================================================
    // 配置 / 开关
    // =====================================================================

    /**
     * B2b 支付配置。库配置键（eb_system_config_value，mer_id=0）：
     *  - pay_b2b_switch          0/1 总开关（默认 0，与 v3 JSAPI 互斥切换）
     *  - pay_b2b_mchid           B2b 商户号（1008144493）
     *  - pay_b2b_appkey          现网 AppKey（门店助手→支付管理→商户号详情→基本配置；也可用 getappkey 拉取）
     *  - pay_b2b_env             0=生产 1=沙箱（默认 0）
     *  - pay_b2b_appid           小程序 AppID，缺省回退现有 routine_appId
     *  - pay_b2b_notify_token    小程序消息推送 Token
     *  - pay_b2b_notify_aeskey   小程序消息推送 EncodingAESKey（43 位）
     * 说明：pay_b2b_apiv3_key / pay_b2b_serial / pay_b2b_public_id / pay_b2b_public_key
     *       仅按任务清单预留键位，本链路**不读取**（B2b 直连不用 v3 证书签名）。
     */
    public function config(): array
    {
        if ($this->config !== null) {
            return $this->config;
        }
        // 一次性批量读取（systemConfigNoCache 支持数组键，单条 SQL）
        $keys = [
            'pay_b2b_switch', 'pay_b2b_mchid', 'pay_b2b_appkey', 'pay_b2b_env', 'pay_b2b_appid',
            'routine_appId', 'routine_appsecret', 'pay_b2b_notify_token', 'pay_b2b_notify_aeskey',
        ];
        $vals = systemConfigNoCache($keys);
        $appid = trim((string)($vals['pay_b2b_appid'] ?? ''));
        if ($appid === '') {
            $appid = trim((string)($vals['routine_appId'] ?? ''));
        }
        $this->config = [
            'switch' => (string)($vals['pay_b2b_switch'] ?? ''),
            'mchid' => trim((string)($vals['pay_b2b_mchid'] ?? '')),
            'appkey' => trim((string)($vals['pay_b2b_appkey'] ?? '')),
            'env' => (int)(($vals['pay_b2b_env'] ?? '') === '' ? 0 : $vals['pay_b2b_env']),
            'appid' => $appid,
            'appsecret' => trim((string)($vals['routine_appsecret'] ?? '')),
            'notify_token' => (string)($vals['pay_b2b_notify_token'] ?? ''),
            'notify_aeskey' => (string)($vals['pay_b2b_notify_aeskey'] ?? ''),
        ];
        return $this->config;
    }

    /** 总开关=1 且关键要素齐全时才走 B2b 分支 */
    public function isEnabled(): bool
    {
        $c = $this->config();
        return $c['switch'] === '1'
            && $c['mchid'] !== ''
            && $c['appkey'] !== ''
            && $c['appid'] !== '';
    }

    /**
     * 支付渠道探针（小程序端 GET /api/meishida/pay/channel 使用）
     * 只有「总开关=1 + 关键配置齐全 + 门店助手插件已启用(pay_b2b_plugin_ready=1)」才下发 b2b，
     * 其它情况一律 jsapi（保证切换前零行为变化）。
     */
    public function channelInfo(): array
    {
        try {
            $enabled = $this->isEnabled();
            $pluginReady = (string)systemConfigNoCache('pay_b2b_plugin_ready') === '1';
            $channel = ($enabled && $pluginReady) ? 'b2b' : 'jsapi';
            $reason = 'b2b_enabled';
            $msg = '';
            if (!$enabled) {
                $reason = 'pay_b2b_switch_off';
                $msg = '';
            } elseif (!$pluginReady) {
                $reason = 'plugin_not_ready';
                $msg = '门店助手插件未启用，暂走普通支付';
            }
            return [
                'channel' => $channel,
                'mode' => self::MODE,
                'need_store_auth' => $channel === 'b2b',
                'plugin_ready' => $pluginReady,
                'reason' => $reason,
                'msg' => $msg,
            ];
        } catch (\Throwable $e) {
            // 探针接口绝不阻断支付：任何异常一律回退 jsapi
            Log::warning('[msd:b2b channel] ' . $e->getMessage());
            return [
                'channel' => 'jsapi',
                'mode' => self::MODE,
                'need_store_auth' => false,
                'plugin_ready' => false,
                'reason' => 'probe_error',
                'msg' => '',
            ];
        }
    }

    /**
     * 自营商户集合（库配置 pay_self_merchants，逗号分隔 mer_id，例如 "40" 或 "40,41"）
     * 未配置时返回空数组，按「全部自营」处理（只有显式配置后才启用撮合单线下支付判定）。
     */
    public function selfMerchantIds(): array
    {
        $raw = trim((string)systemConfigNoCache('pay_self_merchants'));
        if ($raw === '') {
            return [];
        }
        $ids = [];
        foreach (preg_split('/[,\s]+/', $raw) as $v) {
            $v = trim($v);
            if ($v !== '' && ctype_digit($v)) {
                $ids[] = (int)$v;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * 按订单涉及商户判定支付渠道（业务决策：自营直供走 B2b，撮合交易走线下，未切换走 jsapi）
     *
     * @param int[] $merIds 订单涉及的所有商户 mer_id（跨店组单必须全部自营才允许线上代收）
     * @return array{channel:string,reason:string,msg:string,need_store_auth:bool,mer_ids:int[]}
     */
    public function resolveOrderChannel(array $merIds): array
    {
        $merIds = array_values(array_unique(array_filter(array_map('intval', $merIds))));
        $info = $this->channelInfo();
        if ($info['channel'] !== 'b2b') {
            // 未切换/插件未就绪：保持旧行为（jsapi），不做线下分流
            return array_merge($info, ['mer_ids' => $merIds]);
        }
        if (empty($merIds)) {
            return [
                'channel' => 'jsapi',
                'reason' => 'unknown_merchant',
                'msg' => '',
                'need_store_auth' => false,
                'plugin_ready' => $info['plugin_ready'],
                'mer_ids' => [],
            ];
        }
        $self = $this->selfMerchantIds();
        // 未配置自营商户集合：按全部自营处理，避免误伤现有链路
        if (!empty($self)) {
            foreach ($merIds as $id) {
                if (!in_array($id, $self, true)) {
                    return [
                        'channel' => 'offline',
                        'reason' => 'matchmaking_order',
                        'msg' => '撮合交易订单不支持线上代收，请与卖家线下对公转账/月结',
                        'need_store_auth' => false,
                        'plugin_ready' => $info['plugin_ready'],
                        'mer_ids' => $merIds,
                    ];
                }
            }
        }
        return [
            'channel' => 'b2b',
            'reason' => 'self_order',
            'msg' => '',
            'need_store_auth' => true,
            'plugin_ready' => $info['plugin_ready'],
            'mer_ids' => $merIds,
        ];
    }

    /** 供外部读取当前 B2b 商户号（通知验商户号用） */
    public function mchid(): string
    {
        return (string)($this->config()['mchid'] ?? '');
    }

    /** 供外部读取小程序 AppID（通知验 appid 用） */
    public function appid(): string
    {
        return (string)($this->config()['appid'] ?? '');
    }

    // =====================================================================
    // 下单参数（小程序端 wx.requestCommonPayment 用）
    // =====================================================================

    /**
     * 生成小程序端发起 B2b 支付所需参数（服务端不创建订单，订单由小程序端接口创建）。
     *
     * @param array $order 业务订单信息：
     *   - order_sn    string  业务订单号（= out_trade_no，6~32 位 [0-9a-zA-Z_-*]）
     *   - pay_amount  float   应付金额（元）
     *   - description string  商品描述（≤127 字节）
     *   - attach      string  业务类型（order/groupbuy/...，通知原样回传，用于事件分发）
     *   - uid         int     付款用户 uid（取 session_key 计算用户态签名）
     *   - product_info array|null 可选，官方 ProductInfo 列表（默认不传，避免字段歧义触发 702001）
     * @return array 小程序端参数（含 pay_channel=b2b，供前端分流）
     * @throws ValidateException 配置缺失 / 登录态失效 / 参数不合法
     */
    public function prepay(array $order): array
    {
        $c = $this->config();
        if ($c['switch'] !== '1') {
            throw new ValidateException('B2b 支付未开启');
        }
        if ($c['mchid'] === '' || $c['appkey'] === '' || $c['appid'] === '') {
            throw new ValidateException('B2b 支付配置不完整');
        }

        $orderSn = (string)($order['order_sn'] ?? '');
        if (!preg_match('/^[0-9a-zA-Z_\-\*]{6,32}$/', $orderSn)) {
            throw new ValidateException('订单号不合法（B2b out_trade_no 需 6~32 位 [0-9a-zA-Z_-*]）');
        }
        $amountFen = (int)round(((float)($order['pay_amount'] ?? 0)) * 100);
        if ($amountFen < 1) {
            throw new ValidateException('支付金额不合法');
        }
        $attach = (string)($order['attach'] ?? '');
        if ($attach === '' || strlen($attach) > 128) {
            throw new ValidateException('attach 不合法');
        }
        $uid = (int)($order['uid'] ?? 0);
        if ($uid <= 0) {
            throw new ValidateException('缺少付款用户');
        }
        $description = trim((string)($order['description'] ?? '每食达订单'));
        $description = mb_strcut($description !== '' ? $description : '每食达订单', 0, 120, 'UTF-8');

        $signDataArr = [
            'mchid' => $c['mchid'],
            'out_trade_no' => $orderSn,
            'description' => $description,
            'amount' => ['order_amount' => $amountFen, 'currency' => 'CNY'],
            'attach' => $attach,
            'env' => $c['env'],
        ];
        if (!empty($order['product_info']) && is_array($order['product_info'])) {
            $signDataArr['product_info'] = $order['product_info'];
        }
        // 注意：signData 与 paySig/signature 必须逐字节一致；前端必须原样透传 signData 字符串，不可重新 JSON.stringify。
        $signData = json_encode($signDataArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($signData === false) {
            throw new ValidateException('支付参数序列化失败');
        }

        // 2026-12-29 用户态签名 702002：支付前小程序带 wx.login 新 code，优先用当次 code2session 的
        // session_key 计算 signature（账号密码登录/多端登录/长时间停留都可能让库里的 session_key 过期）；
        // code 缺失或换取失败时回落库里绑定的 session_key。
        $wxCodeRaw = $order['wx_code'] ?? '';
        $wxCode = is_string($wxCodeRaw) ? trim($wxCodeRaw) : '';
        $sessionKey = $wxCode !== '' ? $this->sessionKeyByWxCode($wxCode, $uid) : '';
        if ($sessionKey === '') {
            $sessionKey = $this->sessionKeyByUid($uid);
        }
        $paySig = hash_hmac('sha256', 'requestCommonPayment&' . $signData, $c['appkey']);
        $signature = hash_hmac('sha256', $signData, $sessionKey);

        return [
            'payable' => true,
            'pay_channel' => 'b2b',
            'mode' => self::MODE,
            'signData' => $signData,
            'paySig' => $paySig,
            'signature' => $signature,
            'mchid' => $c['mchid'],
            'env' => $c['env'],
            'order_sn' => $orderSn,
            'order_id' => (int)($order['order_id'] ?? 0),
            'pay_amount' => round($amountFen / 100, 2),
            'attach' => $attach,
        ];
    }

    // =====================================================================
    // 服务端 API：查询 / 关闭 / 退款 / 查退款
    // =====================================================================

    /**
     * 查询订单 /retail/B2b/getorder
     * @return array{ok:bool,errcode:int,errmsg:string,data:array}
     */
    public function queryOrder(string $outTradeNo): array
    {
        return $this->apiWithSig('/retail/B2b/getorder', [
            'mchid' => $this->mchid(),
            'out_trade_no' => $outTradeNo,
        ]);
    }

    /**
     * 关闭订单 /retail/B2b/closeb2border（仅待支付 ORDER_PRE_PAY 可关；重复支付重试前用）
     * @return array{ok:bool,errcode:int,errmsg:string,data:array}
     */
    public function closeOrder(string $outTradeNo): array
    {
        return $this->apiWithSig('/retail/B2b/closeb2border', [
            'mchid' => $this->mchid(),
            'out_trade_no' => $outTradeNo,
        ]);
    }

    /**
     * 退款 /retail/B2b/refund（160 天内；多次退款间隔 >1 分钟；最多 50 次部分退款）
     *
     * @param array $params:
     *   - out_trade_no  string  原商户订单号（与 order_id 二选一）
     *   - order_id      string  B2b 支付订单号（可选）
     *   - out_refund_no string  商户退款单号（6~32，唯一）
     *   - refund_amount int     退款金额（分）
     *   - refund_from   int     1 人工客服退款 / 2 用户自己退款 / 3 其他（默认 1）
     *   - refund_reason int     0 暂无描述 1 产品问题 2 售后问题 3 意愿问题 4 价格问题 5 其他（可选）
     *   - description   string  退款商品描述（可选，≤127）
     * @return array{ok:bool,errcode:int,errmsg:string,data:array}
     * @throws ValidateException
     */
    public function refund(array $params): array
    {
        $outTradeNo = (string)($params['out_trade_no'] ?? '');
        $orderId = (string)($params['order_id'] ?? '');
        if ($outTradeNo === '' && $orderId === '') {
            throw new ValidateException('退款缺少 out_trade_no / order_id');
        }
        $outRefundNo = (string)($params['out_refund_no'] ?? '');
        if (!preg_match('/^[0-9a-zA-Z_\-\*]{6,32}$/', $outRefundNo)) {
            throw new ValidateException('退款单号不合法');
        }
        $refundFen = (int)($params['refund_amount'] ?? 0);
        if ($refundFen < 1) {
            throw new ValidateException('退款金额不合法');
        }
        $body = [
            'mchid' => $this->mchid(),
            'out_refund_no' => $outRefundNo,
            'refund_amount' => $refundFen,
            'refund_from' => (int)($params['refund_from'] ?? 1),
        ];
        if ($outTradeNo !== '') {
            $body['out_trade_no'] = $outTradeNo;
        } else {
            $body['order_id'] = $orderId;
        }
        if (isset($params['refund_reason'])) {
            $body['refund_reason'] = (int)$params['refund_reason'];
        }
        if (!empty($params['description'])) {
            $body['description'] = mb_strcut((string)$params['description'], 0, 120, 'UTF-8');
        }
        return $this->apiWithSig('/retail/B2b/refund', $body);
    }

    /**
     * 查询退款 /retail/B2b/getrefund
     * @return array{ok:bool,errcode:int,errmsg:string,data:array}
     */
    public function queryRefund(string $outRefundNo): array
    {
        return $this->apiWithSig('/retail/B2b/getrefund', [
            'mchid' => $this->mchid(),
            'out_refund_no' => $outRefundNo,
        ]);
    }

    /**
     * 交易账单 /retail/B2b/downloadbill（T+1 生成；当日查询返回 9403201「账单不存在」）
     *
     * 返回 data 内为各类账单下载链接（success/all/fund/refund/profit_sharing/profit_refund），
     * 链接约 30 分钟有效；键名兼容 success 与 success_bill_url 两种形态，由调用方提取。
     * 只读查询，不创建/修改任何订单或资金数据。
     *
     * @param string $billDate 账单日期 YYYYMMDD（CST 自然日）
     * @return array{ok:bool,errcode:int,errmsg:string,data:array}
     * @throws ValidateException 日期格式非法
     */
    public function downloadBill(string $billDate): array
    {
        $billDate = trim($billDate);
        if (!preg_match('/^\d{8}$/', $billDate)) {
            throw new ValidateException('账单日期格式应为 YYYYMMDD');
        }
        return $this->apiWithSig('/retail/B2b/downloadbill', [
            'mchid' => $this->mchid(),
            'bill_date' => $billDate,
        ]);
    }

    /**
     * 获取商户号现网 AppKey /retail/B2b/getappkey（此接口只需 access_token，不需要 pay_sig）
     * 用途：初始化配置时一次性回填 pay_b2b_appkey；运行期不调用。
     */
    public function fetchAppKey(): array
    {
        $json = $this->apiWithoutSig('/retail/B2b/getappkey', ['mchid' => $this->mchid()]);
        return $this->normalize($json);
    }

    /**
     * 获取小程序下所有 B2b 商户信息 /retail/B2b/getmchinfo（排障/体检用）
     */
    public function fetchMchInfo(): array
    {
        return $this->normalize($this->apiWithoutSig('/retail/B2b/getmchinfo', null));
    }

    // =====================================================================
    // 消息推送（retail_pay_notify / retail_refund_notify）验签与解密
    // =====================================================================

    /**
     * 验证消息推送请求是否合法（安全模式验 msg_signature + 解密校验 appid；明文模式验 signature）
     *
     * @param string $rawBody 原始 POST body（JSON 或 XML）
     * @param array $query URL query（signature/timestamp/nonce/openid/encrypt_type/msg_signature/echostr）
     */
    public function verifyNotify(string $rawBody, array $query): bool
    {
        try {
            $this->decodeNotify($rawBody, $query);
            return true;
        } catch (\Throwable $e) {
            Log::warning('[msd:b2b notify verify] ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 校验 URL 配置回调的 GET 验证请求（返回 echostr 是否可回显）
     */
    public function verifyUrl(array $query): bool
    {
        $token = (string)($this->config()['notify_token'] ?? '');
        if ($token === '') {
            return false;
        }
        $signature = (string)($query['signature'] ?? '');
        $timestamp = (string)($query['timestamp'] ?? '');
        $nonce = (string)($query['nonce'] ?? '');
        if ($signature === '' || $timestamp === '' || $nonce === '') {
            return false;
        }
        return hash_equals($this->sha1Sorted([$token, $timestamp, $nonce]), $signature);
    }

    /**
     * 解密并解析消息推送 body
     *
     * @return array 事件数据（含 Event / pay_status / out_trade_no / attach / mchid / appid 等）
     * @throws ValidateException 验签失败 / 解密失败 / appid 不匹配 / 配置缺失
     */
    public function decodeNotify(string $rawBody, array $query): array
    {
        $c = $this->config();
        $token = (string)$c['notify_token'];
        if ($token === '') {
            throw new ValidateException('未配置小程序消息推送 Token');
        }
        $timestamp = (string)($query['timestamp'] ?? '');
        $nonce = (string)($query['nonce'] ?? '');
        $encryptType = strtolower((string)($query['encrypt_type'] ?? ''));

        if ($encryptType === 'aes' || isset($query['msg_signature'])) {
            $aesKey = (string)$c['notify_aeskey'];
            if (strlen($aesKey) !== 43) {
                throw new ValidateException('未配置正确的 EncodingAESKey');
            }
            $encrypt = $this->extractEncrypt($rawBody);
            if ($encrypt === '') {
                throw new ValidateException('消息推送体缺少 Encrypt');
            }
            $msgSignature = (string)($query['msg_signature'] ?? '');
            $expect = $this->sha1Sorted([$token, $timestamp, $nonce, $encrypt]);
            if ($msgSignature === '' || !hash_equals($expect, $msgSignature)) {
                throw new ValidateException('msg_signature 校验失败');
            }
            // 注意：明文结构 = random(16B) + msg_len(4B) + msg + appid。
            // 2026-12-13 P0 修复：此前 aesDecrypt() 只返回 msg（不含尾部 appid），
            // 却拿 msg 去 str_ends_with(appid) 比对，导致每条通知都误报「appid 不匹配」。
            $detail = $this->aesDecryptDetail($encrypt, $aesKey);
            $plain = $detail['msg'];
            $tailAppid = (string)$detail['appid'];
            $appid = $this->appid();
            // 官方要求校验明文尾部 appid；仅当尾部确实带 appid 且与配置不一致时才拒绝。
            // （B2b 支付通知实测尾部=wxe2421b0a7054400c；若未来某类推送无 appid 尾部则跳过并告警，不误杀）
            if ($tailAppid !== '' && $appid !== '' && !hash_equals($appid, $tailAppid)) {
                throw new ValidateException('消息推送 appid 不匹配: tail=' . $tailAppid);
            }
            if ($tailAppid === '') {
                Log::warning('[msd:b2b notify] 解密明文无 appid 尾部，已通过 msg_signature，跳过 appid 校验');
            }
            $json = json_decode($plain, true);
            if (!is_array($json)) {
                throw new ValidateException('消息推送明文不是合法 JSON');
            }
            return $this->finalizeNotify($json);
        }

        // 明文/兼容模式：验 signature = sha1(sort(token,timestamp,nonce))
        $signature = (string)($query['signature'] ?? '');
        $expect = $this->sha1Sorted([$token, $timestamp, $nonce]);
        if ($signature === '' || !hash_equals($expect, $signature)) {
            throw new ValidateException('signature 校验失败');
        }
        $json = json_decode($rawBody, true);
        if (!is_array($json)) {
            // 兼容 XML 数据格式
            $json = $this->xmlToArray($rawBody);
        }
        if (!is_array($json) || empty($json)) {
            throw new ValidateException('消息推送体不是合法 JSON/XML');
        }
        return $this->finalizeNotify($json);
    }

    /**
     * 通知二次校验入口（P0 安全：mchid / 金额一致性）
     * 注意：这里抛出的 ValidateException 会被 B2bNotice 捕获并作为 403 应答（拒绝入账，微信会重试）。
     */
    private function finalizeNotify(array $json): array
    {
        $event = (string)($json['Event'] ?? '');
        if ($event === 'retail_pay_notify') {
            $this->assertPayNotifyMatchesOrder($json);
        } elseif ($event === 'retail_refund_notify') {
            // 退款通知一期只落日志，但商户号必须先校验，防串号伪造
            $this->assertNotifyMchid($json, 'refund');
        }
        return $json;
    }

    /**
     * 校验通知里的商户号 == pay_b2b_mchid（防串号/伪造；无 mchid 字段的非支付事件跳过）
     */
    private function assertNotifyMchid(array $notify, string $scene): void
    {
        $notifyMchid = (string)($notify['mchid'] ?? '');
        if ($notifyMchid === '') {
            return;
        }
        $cfgMchid = $this->mchid();
        if ($cfgMchid === '') {
            throw new ValidateException('未配置 B2b 商户号，拒绝处理通知');
        }
        if (!hash_equals($cfgMchid, $notifyMchid)) {
            Log::warning('[msd:b2b notify] MCHID_MISMATCH scene=' . $scene
                . ' notify=' . $notifyMchid . ' cfg=' . $cfgMchid
                . ' sn=' . (string)($notify['out_trade_no'] ?? ''));
            throw new ValidateException('支付通知商户号不一致: notify=' . $notifyMchid);
        }
    }

    /**
     * P0 安全：支付成功通知金额一致性校验
     *  - amount.order_amount（分）必须存在且为正整数（B2b 支付成功必带 amount）
     *  - 必须与本地订单应付金额（元 × 100 四舍五入）一致，否则拒绝入账并告警
     *  - attach=order → eb_store_group_order.pay_price；attach=groupbuy → eb_meishida_group_order.pay_amount
     */
    private function assertPayNotifyMatchesOrder(array $notify): void
    {
        $this->assertNotifyMchid($notify, 'pay');

        // 只有支付成功通知才涉及入账金额；ORDER_CLOSE 等不校验金额
        if ((string)($notify['pay_status'] ?? '') !== 'ORDER_PAY_SUCC') {
            return;
        }
        $orderSn = (string)($notify['out_trade_no'] ?? '');
        if ($orderSn === '') {
            throw new ValidateException('支付成功通知缺少 out_trade_no');
        }
        $amount = $notify['amount'] ?? null;
        if (!is_array($amount) || !isset($amount['order_amount']) || !is_numeric($amount['order_amount'])) {
            Log::warning('[msd:b2b notify] AMOUNT_MISSING sn=' . $orderSn
                . ' notify=' . json_encode($notify, JSON_UNESCAPED_UNICODE));
            throw new ValidateException('支付成功通知缺少金额 amount.order_amount，拒绝入账: sn=' . $orderSn);
        }
        $notifyFen = (int)$amount['order_amount'];
        if ($notifyFen < 1) {
            Log::warning('[msd:b2b notify] AMOUNT_INVALID sn=' . $orderSn . ' notify_fen=' . $notifyFen);
            throw new ValidateException('支付成功通知金额非法，拒绝入账: sn=' . $orderSn);
        }

        $attach = (string)($notify['attach'] ?? '');
        $local = $this->localOrderAmountFen($attach, $orderSn);
        if (!$local['known']) {
            // 当前 B2b 仅接入 order/groupbuy；其它业务类型暂无法比对，告警放行（保持既有行为）
            Log::warning('[msd:b2b notify] 未知业务类型，跳过金额比对 sn=' . $orderSn . ' attach=' . $attach);
            $this->recordNotifyAlert('notify_handle_fail', 'attach_unknown', $orderSn, 'attach=' . $attach
                . ' notify_fen=' . $notifyFen . ' action=ack_success_for_reconcile', false);
            return;
        }
        if ($local['fen'] === null) {
            // B5 口径（lead 2026-12-13）：订单不存在属于"对账异常"而非"验签/金额攻击"：
            // 记 warning（含 out_trade_no/attach 供人工对账），**放行并应答 success**，
            // 避免微信 15 次重试风暴；本路径不派发可落库的支付事件（监听器按 order_sn 查不到订单，天然 no-op）。
            Log::warning('[msd:b2b notify] ORDER_NOT_FOUND sn=' . $orderSn . ' attach=' . $attach
                . ' notify_fen=' . $notifyFen . ' action=ack_success_for_reconcile');
            $this->recordNotifyAlert('notify_apply_fail', 'order_missing', $orderSn, 'attach=' . $attach
                . ' notify_fen=' . $notifyFen . ' action=ack_success_for_reconcile', false);
            return;
        }
        if ($local['fen'] !== $notifyFen) {
            Log::warning('[msd:b2b notify] AMOUNT_MISMATCH sn=' . $orderSn . ' biz=' . $local['biz']
                . ' local_fen=' . $local['fen'] . ' notify_fen=' . $notifyFen . ' attach=' . $attach);
            throw new ValidateException('支付通知金额与本地订单不一致: sn=' . $orderSn
                . ' local_fen=' . $local['fen'] . ' notify_fen=' . $notifyFen);
        }
        Log::info('[msd:b2b notify] amount check ok sn=' . $orderSn . ' fen=' . $notifyFen . ' biz=' . $local['biz']);
    }

    /**
     * 按业务类型定位本地订单应付金额（分）
     *
     * attach=order 覆盖两类本地订单（2026-12-13 任务C 扩展）：
     *   ① 拼团/组单：常规小程序支付 out_trade_no = eb_store_group_order.group_order_sn
     *   ② 普通商城单：无组单（或合单/历史单）时 out_trade_no = eb_store_order.order_sn
     * 顺序：先组单（主流链路）后普通单（兜底），两者都不存在 → fen=null（B5 口径放行 + 告警）。
     * attach=groupbuy → eb_meishida_group_order。
     *
     * @return array{known:bool, fen:?int, biz:string}
     * @throws ValidateException 数据库异常（fail-closed，避免校验被绕过）
     */
    private function localOrderAmountFen(string $attach, string $orderSn): array
    {
        $isGroupBuy = ($attach === 'groupbuy') || (strncmp($orderSn, 'GB', 2) === 0);
        $isStoreOrder = ($attach === 'order') || (strncmp($orderSn, 'wxo', 3) === 0);
        if (!$isGroupBuy && !$isStoreOrder) {
            return ['known' => false, 'fen' => null, 'biz' => 'attach:' . $attach];
        }
        try {
            if ($isGroupBuy) {
                $row = Db::name('meishida_group_order')
                    ->where('order_sn', $orderSn)
                    ->field('order_id,pay_amount,amount')
                    ->find();
                if (!$row) {
                    return ['known' => true, 'fen' => null, 'biz' => 'groupbuy'];
                }
                $yuan = (float)($row['pay_amount'] ?? 0);
                if ($yuan <= 0) {
                    $yuan = (float)($row['amount'] ?? 0);
                }
                return ['known' => true, 'fen' => (int)round($yuan * 100), 'biz' => 'groupbuy#' . (int)$row['order_id']];
            }
            // ① 组单（常规支付 out_trade_no=group_order_sn；单商户订单二者的 sn 相同）
            $row = Db::name('store_group_order')
                ->where('group_order_sn', $orderSn)
                ->field('group_order_id,pay_price')
                ->find();
            if ($row) {
                return ['known' => true, 'fen' => (int)round(((float)$row['pay_price']) * 100), 'biz' => 'order#' . (int)$row['group_order_id']];
            }
            // ② 普通商城单兜底（无 eb_store_group_order 的 order_sn 直付场景，任务C 覆盖）
            $order = Db::name('store_order')
                ->where('order_sn', $orderSn)
                ->field('order_id,pay_price,paid,is_del')
                ->find();
            if ($order) {
                Log::info('[msd:b2b notify] amount map by store_order sn=' . $orderSn
                    . ' order_id=' . (int)$order['order_id'] . ' paid=' . (int)$order['paid']);
                return ['known' => true, 'fen' => (int)round(((float)$order['pay_price']) * 100), 'biz' => 'store_order#' . (int)$order['order_id']];
            }
            return ['known' => true, 'fen' => null, 'biz' => 'order'];
        } catch (\Throwable $e) {
            Log::error('[msd:b2b notify] 订单金额查询失败 sn=' . $orderSn . ' err=' . $e->getMessage());
            throw new ValidateException('订单金额校验失败（数据查询异常），拒绝入账: sn=' . $orderSn);
        }
    }

    /**
     * 支付通知链路"不可重试但对账需可见"的告警落表（复用 agent-146 支付告警仓库）
     *
     * TODO(告警落表)：依赖 agent-146 的 DDL backend/install/msd_pay_monitor_20261213.sql；
     *   表未部署时 MeishidaPayAlertRepository::ready()=false，写入静默跳过，不影响入账。
     *   class_exists 守卫保证连仓库类未部署的旧环境也不会 fatal。
     */
    private function recordNotifyAlert(string $alertType, string $reason, string $orderSn, string $errmsg, bool $escalate): void
    {
        try {
            $cls = \app\common\repositories\meishida\MeishidaPayAlertRepository::class;
            if (!class_exists($cls)) {
                return;
            }
            /** @var \app\common\repositories\meishida\MeishidaPayAlertRepository $repo */
            $repo = app()->make($cls);
            $repo->recordFailure([
                'alert_type' => $alertType,
                'reason' => $reason,
                'out_trade_no' => $orderSn,
                'biz_type' => str_starts_with($orderSn, 'GB') ? 'groupbuy' : (str_starts_with($orderSn, 'wxo') ? 'order' : 'unknown'),
                'event' => 'retail_pay_notify',
                'errmsg' => mb_substr($errmsg, 0, 480, 'UTF-8'),
                'escalate' => $escalate,
            ]);
        } catch (\Throwable $e) {
            Log::error('[msd:b2b notify] alert record fail type=' . $alertType . ' reason=' . $reason
                . ' sn=' . $orderSn . ' err=' . $e->getMessage());
        }
    }

    // =====================================================================
    // 内部：微信 API 调用
    // =====================================================================

    /**
     * 服务端 API 调用（带 pay_sig）：pay_sig = hex(hmac_sha256(appkey, uri + '&' + post_body))
     */
    private function apiWithSig(string $uri, ?array $body): array
    {
        $appKey = (string)$this->config()['appkey'];
        if ($appKey === '') {
            throw new ValidateException('未配置 B2b AppKey');
        }
        $postBody = $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($postBody === false) {
            throw new ValidateException('请求体序列化失败');
        }
        $paySig = hash_hmac('sha256', $uri . '&' . $postBody, $appKey);
        $url = self::API_BASE . $uri
            . '?access_token=' . urlencode($this->accessToken())
            . '&pay_sig=' . urlencode($paySig);
        $json = $this->postJson($url, $postBody);
        return $this->normalize($json, $uri, $postBody);
    }

    /**
     * 服务端 API 调用（不带 pay_sig，仅 access_token）
     */
    private function apiWithoutSig(string $uri, ?array $body): array
    {
        $url = self::API_BASE . $uri . '?access_token=' . urlencode($this->accessToken());
        $postBody = $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($postBody === false) {
            throw new ValidateException('请求体序列化失败');
        }
        return $this->postJson($url, $postBody);
    }

    /** 统一返回结构；只在日志里记录非零 errcode，不向客户端透出敏感细节 */
    private function normalize(array $json, string $uri = '', string $postBody = ''): array
    {
        $errcode = (int)($json['errcode'] ?? 0);
        $errmsg = (string)($json['errmsg'] ?? '');
        if ($errcode !== 0 && $uri !== '') {
            // 记录请求要素便于排查（post_body 不含密钥）
            Log::warning('[msd:b2b api] ' . $uri . ' errcode=' . $errcode . ' errmsg=' . $errmsg . ' body=' . mb_substr($postBody, 0, 500));
        }
        return [
            'ok' => $errcode === 0,
            'errcode' => $errcode,
            'errmsg' => $errmsg,
            'data' => $json,
        ];
    }

    /** 获取 access_token（稳定版接口，不强制刷新；缓存 TTL 比 expires_in 少 5 分钟） */
    private function accessToken(): string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $c = $this->config();
        if ($c['appid'] === '' || $c['appsecret'] === '') {
            throw new ValidateException('缺少小程序 AppID/AppSecret，无法获取 access_token');
        }
        $json = $this->postJson(self::API_BASE . '/cgi-bin/stable_token', (string)json_encode([
            'grant_type' => 'client_credential',
            'appid' => $c['appid'],
            'secret' => $c['appsecret'],
            'force_refresh' => false,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $token = (string)($json['access_token'] ?? '');
        if ($token === '') {
            Log::error('[msd:b2b token] 获取失败 errcode=' . ($json['errcode'] ?? '?') . ' errmsg=' . ($json['errmsg'] ?? '?'));
            throw new ValidateException('获取微信接口凭据失败');
        }
        $expiresIn = (int)($json['expires_in'] ?? 7200);
        Cache::set(self::TOKEN_CACHE_KEY, $token, max(60, $expiresIn - 300));
        return $token;
    }

    /** POST JSON，返回解码后的数组；网络错误抛 ValidateException */
    private function postJson(string $url, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false || $errno !== 0) {
            Log::error('[msd:b2b http] curl errno=' . $errno . ' error=' . $error);
            throw new ValidateException('微信接口请求失败');
        }
        $json = json_decode((string)$raw, true);
        if (!is_array($json)) {
            Log::error('[msd:b2b http] 响应非 JSON: ' . mb_substr((string)$raw, 0, 300));
            throw new ValidateException('微信接口返回异常');
        }
        return $json;
    }

    // =====================================================================
    // 内部：用户 session_key / 消息推送加解密
    // =====================================================================

    /**
     * 2026-12-29：用小程序支付前 wx.login 的 code 换取最新 session_key（用户态签名 702002 修复）。
     * 当前微信 openid 与账号绑定的 routine_openid 一致时顺带回写库，便于其他链路复用；
     * 换取失败返回空串，由调用方回落 sessionKeyByUid()。
     */
    private function sessionKeyByWxCode(string $code, int $uid): string
    {
        // 换取与回写分开 try：回写失败绝不能丢弃已换到的新 session_key（微信侧旧 key 可能已作废）
        $sessionKey = '';
        $openid = '';
        try {
            $make = app()->make(WechatUserRepository::class);
            $info = $make->getUserInfoByCode($code);
            $sessionKey = (string)($info['session_key'] ?? '');
            $openid = (string)($info['openid'] ?? '');
        } catch (\Throwable $e) {
            Log::warning('[msd:b2b wx_code refresh fail] ' . $e->getMessage());
            return '';
        }
        if ($sessionKey === '') return '';
        if ($uid > 0 && $openid !== '') {
            try {
                $user = app()->make(\app\common\repositories\user\UserRepository::class)->get($uid);
                $wid = (int)($user['wechat_user_id'] ?? 0);
                if ($wid > 0) {
                    $row = Db::name('wechat_user')->where('wechat_user_id', $wid)->field('wechat_user_id,routine_openid')->find();
                    if ($row && (string)($row['routine_openid'] ?? '') === $openid) {
                        Db::name('wechat_user')->where('wechat_user_id', $wid)->update(['session_key' => $sessionKey]);
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('[msd:b2b session_key writeback fail] ' . $e->getMessage());
            }
        }
        return $sessionKey;
    }

    /**
     * 取当前用户小程序 session_key（用户态签名 signature 用；不得下发给前端）
     * 来源：eb_wechat_user.session_key（小程序登录同步写入）
     */
    private function sessionKeyByUid(int $uid): string
    {
        $user = app()->make(\app\common\repositories\user\UserRepository::class)->get($uid);
        if (!$user) {
            throw new ValidateException('用户不存在');
        }
        $wechatUserId = (int)($user['wechat_user_id'] ?? 0);
        if ($wechatUserId <= 0) {
            throw new ValidateException('未绑定微信小程序，无法发起支付');
        }
        $row = app()->make(WechatUserRepository::class)->getWhere(
            ['wechat_user_id' => $wechatUserId],
            'wechat_user_id,session_key'
        );
        $sessionKey = (string)($row['session_key'] ?? '');
        if ($sessionKey === '') {
            throw new ValidateException('登录态已失效，请重新进入小程序后重试');
        }
        return $sessionKey;
    }

    /** 取 body 中的 Encrypt（JSON 或 XML） */
    private function extractEncrypt(string $rawBody): string
    {
        $json = json_decode($rawBody, true);
        if (is_array($json) && isset($json['Encrypt'])) {
            return (string)$json['Encrypt'];
        }
        $xml = $this->xmlToArray($rawBody);
        return (string)($xml['Encrypt'] ?? '');
    }

    /**
     * 微信消息推送 AES-256-CBC 解密，返回完整结构
     * @return array{msg:string, appid:string}
     */
    private function aesDecryptDetail(string $encrypt, string $encodingAesKey): array
    {
        $key = base64_decode($encodingAesKey . '=', true);
        if ($key === false || strlen($key) !== 32) {
            throw new ValidateException('EncodingAESKey 非法');
        }
        $iv = substr($key, 0, 16);
        $cipher = base64_decode($encrypt, true);
        if ($cipher === false || $cipher === '') {
            throw new ValidateException('Encrypt 密文非法');
        }
        $plain = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        if ($plain === false) {
            throw new ValidateException('消息推送解密失败');
        }
        // PKCS#7 去填充（微信按 32 字节块填充）
        $pad = ord(substr($plain, -1));
        if ($pad >= 1 && $pad <= 32) {
            $plain = substr($plain, 0, strlen($plain) - $pad);
        }
        if (strlen($plain) < 20) {
            throw new ValidateException('消息推送明文长度异常');
        }
        // 结构：random(16B) + msg_len(4B 网络字节序) + msg + appid
        $content = substr($plain, 16);
        $lenArr = unpack('Nlen', substr($content, 0, 4));
        $msgLen = (int)($lenArr['len'] ?? 0);
        $msg = substr($content, 4, $msgLen);
        if ($msg === '' || $msg === false) {
            throw new ValidateException('消息推送明文解析失败');
        }
        return ['msg' => $msg, 'appid' => (string)substr($content, 4 + $msgLen)];
    }

    /** 微信消息推送 AES-256-CBC 解密，仅返回消息体（自测/兼容用） */
    private function aesDecrypt(string $encrypt, string $encodingAesKey): string
    {
        return $this->aesDecryptDetail($encrypt, $encodingAesKey)['msg'];
    }

    /** 微信签名：sha1(参数字典序拼接) */
    private function sha1Sorted(array $parts): string
    {
        sort($parts, SORT_STRING);
        return sha1(implode('', $parts));
    }

    /** XML → 数组（消息推送数据格式若配置为 XML） */
    private function xmlToArray(string $xml): array
    {
        if ($xml === '' || stripos($xml, '<xml') === false) {
            return [];
        }
        $prev = libxml_use_internal_errors(true);
        $obj = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($obj === false) {
            return [];
        }
        $json = json_encode($obj);
        $arr = json_decode((string)$json, true);
        return is_array($arr) ? $arr : [];
    }
}
