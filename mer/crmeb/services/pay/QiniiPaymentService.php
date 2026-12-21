<?php

declare(strict_types=1);

namespace crmeb\services\pay;

use Qinii\WechatCore\Config\ConfigProviderInterface;
use Qinii\WechatCore\Config\ConfigResolver;
use Qinii\WechatCore\Http\SwooleHttpClient;
use Qinii\WechatPayment\Payment as QiniiPayment;
use Qinii\WechatPayment\Payment\PaymentDto;
use Qinii\WechatPayment\Combine\CombineDto;
use Qinii\WechatPayment\Partner\PartnerDto;
use Qinii\WechatPayment\Merchant\Service as MerchantService;
use Qinii\WechatPayment\Shared\Contract\PaymentRequest;
use Swoole\Coroutine;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * 项目内微信支付门面。
 */
final class QiniiPaymentService
{
    private QiniiPayment $payment;

    public function __construct(string $account = 'default')
    {
        $provider = app()->make(ConfigProviderInterface::class);
        $this->payment = new QiniiPayment(
            new ConfigResolver($provider),
            $account,
        );

        if (class_exists(Coroutine::class) && Coroutine::getCid() > 0) {
            $this->setSwooleHttpClient();
        }
    }

    public function account(string $account): self
    {
        $service = clone $this;
        $service->payment = $this->payment->account($account);
        return $service;
    }

    public function setHttpClient(HttpClientInterface $client): self
    {
        $this->payment->setHttpClient($client);
        return $this;
    }

    public function setSwooleHttpClient(): self
    {
        return $this->setHttpClient(new SwooleHttpClient());
    }

    public function payment()
    {
        return $this->payment->payment();
    }

    public function create(PaymentDto $dto): array
    {
        return $this->payment()->create($dto);
    }

    public function pay(PaymentRequest $dto): array
    {
        if ($dto instanceof CombineDto) {
            return $this->payment->combine()->create($dto);
        }

        if ($dto instanceof PartnerDto) {
            return $this->payment->partner()->create($dto);
        }

        if ($dto instanceof PaymentDto) {
            return $this->payment()->create($dto);
        }

        throw new \InvalidArgumentException('不支持的 Qinii 支付 DTO');
    }

    public function raw(): QiniiPayment
    {
        return $this->payment;
    }

    /**
     * 获取分账服务入口。
     *
     * 保留在项目门面上，避免业务层直接依赖 Qinii 的底层 Payment 对象。
     */
    public function profitSharing()
    {
        return $this->payment->profitSharing();
    }

    /**
     * 获取子商户进件与结算账户服务。
     *
     * @return MerchantService 当前微信账号的商户进件服务
     */
    public function merchant(): MerchantService
    {
        return $this->payment->merchant();
    }
}
