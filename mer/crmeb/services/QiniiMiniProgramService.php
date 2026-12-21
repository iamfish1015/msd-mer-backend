<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace crmeb\services;

use Psr\SimpleCache\CacheInterface;
use Qinii\WechatCore\Config\ConfigProviderInterface;
use Qinii\WechatCore\Config\ConfigResolver;
use Qinii\WechatCore\Http\SwooleHttpClient;
use Qinii\WechatMiniProgram\MiniProgram;
use Swoole\Coroutine;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use think\facade\Cache;

/**
 * 项目内微信小程序扩展入口。
 */
final class QiniiMiniProgramService
{
    private const MANAGED_CACHE_KEY = 'mini_order_is_trade_managed';

    private MiniProgram $miniProgram;

    private string $account;

    /**
     * 创建小程序扩展入口，并注入项目缓存及当前协程可用的 HTTP 客户端
     * @param string $account 微信账号配置组，默认使用小程序 routine 配置
     * @return void
     */
    public function __construct(string $account = 'routine')
    {
        $this->account = $account;
        $provider = app()->make(ConfigProviderInterface::class);
        $this->miniProgram = new MiniProgram(
            new ConfigResolver($provider),
            $account,
        );
        $this->setCache(app()->cache);

        if (class_exists(Coroutine::class) && Coroutine::getCid() > 0) {
            $this->setSwooleHttpClient();
        }
    }

    /**
     * 切换微信账号配置组，返回独立实例避免污染当前服务
     * @param string $account 微信账号配置组名称
     * @return self 切换账号后的服务实例
     */
    public function account(string $account): self
    {
        $service = clone $this;
        $service->account = $account;
        $service->miniProgram = $this->miniProgram->account($account);
        return $service;
    }

    /**
     * 注入扩展包使用的 HTTP 客户端
     * @param HttpClientInterface $client HTTP 客户端
     * @return self 当前服务实例
     */
    public function setHttpClient(HttpClientInterface $client): self
    {
        $this->miniProgram->setHttpClient($client);
        return $this;
    }

    /**
     * 为 Swoole 协程环境注入 HTTP 客户端
     * @return self 当前服务实例
     */
    public function setSwooleHttpClient(): self
    {
        return $this->setHttpClient(new SwooleHttpClient());
    }

    /**
     * 注入项目共享缓存，用于复用微信 access_token
     * @param CacheInterface $cache PSR-16 缓存实例
     * @return self 当前服务实例
     */
    public function setCache(CacheInterface $cache): self
    {
        $this->miniProgram->setCache($cache);
        return $this;
    }

    /**
     * 获取 Qinii 小程序原始门面，用于调用扩展包能力
     * @return MiniProgram 小程序门面
     */
    public function raw(): MiniProgram
    {
        return $this->miniProgram;
    }

    /**
     * access_token 失效（40001）时刷新并重试一次。
     *
     * @template T
     * @param callable(MiniProgram):T $callback
     * @return T
     */
    public function withTokenRetry(callable $callback): mixed
    {
        try {
            $response = $callback($this->miniProgram);
            if (is_array($response) && (int)($response['errcode'] ?? 0) === 40001) {
                $this->miniProgram->application()->getAccessToken()->refresh();
                return $callback($this->miniProgram);
            }
            return $response;
        } catch (\Throwable $e) {
            if ((int)$e->getCode() !== 40001) {
                throw $e;
            }
            $this->miniProgram->application()->getAccessToken()->refresh();
            return $callback($this->miniProgram);
        }
    }

    /**
     * 处理小程序消息回调并转换为 ThinkPHP 响应。
     *
     * 小程序消息服务使用 EasyWeChat Server，但应用、配置和 HTTP 客户端
     * 均由 Qinii 门面创建，避免回调入口重新依赖旧的 MiniProgram 服务。
     *
     * @param callable|string|null $handler
     * @return \think\Response
     */
    public function serve(callable|string|null $handler = null): \think\Response
    {
        $request = request();
        $symfonyRequest = new SymfonyRequest(
            $request->get(),
            $request->post(),
            [],
            $request->cookie(),
            [],
            $request->server(),
            $request->getContent()
        );
        $symfonyRequest->headers = new HeaderBag($request->header());

        $application = $this->miniProgram->application();
        $application->setRequestFromSymfonyRequest($symfonyRequest);
        $server = $application->getServer();
        if ($handler !== null) {
            $server->with($handler);
        }

        $response = $server->serve();
        $contentType = $response->getHeaderLine('Content-Type') ?: 'text/plain; charset=utf-8';

        return response(
            (string)$response->getBody(),
            $response->getStatusCode(),
            ['Content-Type' => $contentType]
        );
    }

    /**
     * 执行小程序文本或媒体内容安全检查。
     *
     * 微信接口要求 openid 必填；项目原有行为在没有 openid 时跳过检查，
     * 这里继续保留该兼容行为。
     *
     * @return array|bool
     */
    public function msgSecCheck(
        string $content,
        int $scene,
        string $openId,
        int $mediaType = 0,
    ): array|bool {
        if (!in_array($scene, [1, 2, 3, 4], true)) {
            throw new \think\exception\ValidateException('使用场景类型错误');
        }

        if (trim($openId) === '') {
            return true;
        }

        return $this->withTokenRetry(function (MiniProgram $miniProgram) use ($content, $scene, $openId, $mediaType): array {
            $security = $miniProgram->contentSecurity();
            if ($mediaType > 0) {
                return $security->checkMedia($content, $mediaType, $scene, $openId);
            }

            return $security->checkText($content, $scene, $openId);
        });
    }

    /**
     * 获取不限制数量的小程序码，并在 access_token 失效时刷新重试。
     *
     * @param array<string, mixed> $options
     * @return string 二进制图片内容
     */
    public function appCodeUnlimit(string $scene, array $options = []): string
    {
        return $this->withTokenRetry(
            fn (MiniProgram $miniProgram): string => $miniProgram->qrCode()->unlimited($scene, $options)
        );
    }

    /**
     * 查询小程序是否开通交易管理，缓存按微信账号配置组隔离
     * @return bool 已开通返回 true，否则返回 false
     */
    public function isTradeManaged(): bool
    {
        $cacheKey = self::MANAGED_CACHE_KEY . ':' . $this->account;
        if (Cache::has($cacheKey)) {
            return (bool)Cache::get($cacheKey);
        }

        $result = $this->miniProgram->shipping()->isTradeManaged();
        $managed = !empty($result['is_trade_managed']);
        if ($managed) {
            Cache::set($cacheKey, 1);
        }

        return $managed;
    }

    /**
     * 按商户订单号上传发货信息，服务商场景优先使用子商户号
     * @param string $outTradeNo 商户订单号
     * @param int $logisticsType 物流模式
     * @param array $shippingList 微信发货物流信息列表
     * @param string $payerOpenId 支付者 openid
     * @param int $deliveryMode 发货模式，1 统一发货、2 分拆发货
     * @param bool $isAllDelivered 分拆发货时是否已全部发货
     * @param string $subMerchantId 子商户号，留空时使用小程序支付商户号
     * @return array 微信接口响应
     */
    public function uploadShippingByOutTradeNo(
        string $outTradeNo,
        int $logisticsType,
        array $shippingList,
        string $payerOpenId,
        int $deliveryMode = 1,
        bool $isAllDelivered = true,
        string $subMerchantId = '',
    ): array {
        if (!$this->isTradeManaged()) {
            throw new \RuntimeException('开通小程序订单管理服务后重试');
        }

        return $this->miniProgram->shipping()->uploadByOutTradeNo(
            $this->merchantId($subMerchantId),
            $outTradeNo,
            $logisticsType,
            $this->maskShippingContacts($shippingList),
            $payerOpenId,
            $deliveryMode,
            $isAllDelivered,
        );
    }

    /**
     * 按合单商户订单号上传各子订单的发货信息
     * @param string $outTradeNo 合单商户订单号
     * @param int $logisticsType 物流模式
     * @param array $subOrders 子订单列表，每项包含 out_trade_no 和 shipping_list
     * @param string $payerOpenId 支付者 openid
     * @param int $deliveryMode 发货模式，1 统一发货、2 分拆发货
     * @param bool $isAllDelivered 分拆发货时是否已全部发货
     * @return array 微信接口响应
     */
    public function uploadCombinedShippingByOutTradeNo(
        string $outTradeNo,
        int $logisticsType,
        array $subOrders,
        string $payerOpenId,
        int $deliveryMode = 2,
        bool $isAllDelivered = false,
    ): array {
        $merchantId = $this->merchantId();
        $payload = [
            'order_key' => [
                'order_number_type' => 1,
                'mchid' => $merchantId,
                'out_trade_no' => $outTradeNo,
            ],
            'sub_orders' => [],
            'upload_time' => date(DATE_RFC3339),
            'payer' => ['openid' => $payerOpenId],
        ];

        foreach ($subOrders as $order) {
            $payload['sub_orders'][] = [
                'order_key' => [
                    'order_number_type' => 1,
                    'mchid' => $merchantId,
                    'out_trade_no' => (string)($order['out_trade_no'] ?? ''),
                ],
                'logistics_type' => $logisticsType,
                'delivery_mode' => $deliveryMode,
                'is_all_delivered' => $isAllDelivered,
                'shipping_list' => $this->maskShippingContacts(
                    (array)($order['shipping_list'] ?? [])
                ),
            ];
        }

        return $this->miniProgram->shipping()->uploadCombined($payload);
    }

    /**
     * 通知微信指定订单已确认收货
     * @param string $merchantTradeNo 商户订单号
     * @param int $receivedTime 签收时间戳
     * @param string $subMerchantId 子商户号，留空时使用小程序支付商户号
     * @return array 微信接口响应
     */
    public function notifyConfirmReceive(
        string $merchantTradeNo,
        int $receivedTime,
        string $subMerchantId = '',
    ): array {
        return $this->miniProgram->shipping()->notifyConfirmReceive(
            $this->merchantId($subMerchantId),
            $merchantTradeNo,
            $receivedTime,
        );
    }

    /**
     * 解析交易管理接口使用的商户号
     * @param string $subMerchantId 子商户号
     * @return string 子商户号或小程序支付商户号
     */
    private function merchantId(string $subMerchantId = ''): string
    {
        $merchantId = trim($subMerchantId);
        if ($merchantId === '') {
            $merchantId = trim((string)systemConfig('pay_routine_mchid'));
        }

        return $merchantId;
    }

    /**
     * 按微信要求隐藏发货信息中的收发货手机号中间四位
     * @param array $shippingList 微信发货物流信息列表
     * @return array 脱敏后的物流信息列表
     */
    private function maskShippingContacts(array $shippingList): array
    {
        foreach ($shippingList as &$shipping) {
            if (!isset($shipping['contact']) || !is_array($shipping['contact'])) {
                continue;
            }

            foreach (['consignor_contact', 'receiver_contact'] as $key) {
                $contact = trim((string)($shipping['contact'][$key] ?? ''));
                if ($contact !== '') {
                    $shipping['contact'][$key] = substr_replace($contact, '****', 3, 4);
                }
            }
        }
        unset($shipping);

        return $shippingList;
    }
}
