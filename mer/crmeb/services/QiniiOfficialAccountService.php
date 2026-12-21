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

use Psr\Http\Message\ServerRequestInterface;
use Psr\SimpleCache\CacheInterface;
use Qinii\WechatCore\Config\ConfigProviderInterface;
use Qinii\WechatCore\Config\ConfigResolver;
use Qinii\WechatCore\Http\SwooleHttpClient;
use Qinii\WechatOfficialAccount\OfficialAccount;
use Nyholm\Psr7\Factory\Psr17Factory;
use Swoole\Coroutine;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * 项目内微信公众号扩展入口。
 */
final class QiniiOfficialAccountService
{
    private OfficialAccount $officialAccount;

    /**
     * 创建公众号扩展入口，并注入项目缓存及当前协程可用的 HTTP 客户端
     * @param string $account 微信账号配置组，默认使用公众号 default 配置
     * @return void
     */
    public function __construct(string $account = 'default')
    {
        $provider = app()->make(ConfigProviderInterface::class);
        $this->officialAccount = new OfficialAccount(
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
        $service->officialAccount = $this->officialAccount->account($account);
        return $service;
    }

    /**
     * 注入扩展包使用的 HTTP 客户端
     * @param HttpClientInterface $client HTTP 客户端
     * @return self 当前服务实例
     */
    public function setHttpClient(HttpClientInterface $client): self
    {
        $this->officialAccount->setHttpClient($client);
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
        $this->officialAccount->setCache($cache);
        return $this;
    }

    /**
     * 注入当前请求，供后续公众号回调迁移使用
     * @param ServerRequestInterface $request PSR-7 请求对象
     * @return self 当前服务实例
     */
    public function setRequest(ServerRequestInterface $request): self
    {
        $this->officialAccount->setRequest($request);
        return $this;
    }

    /**
     * 获取 Qinii 公众号原始门面，用于调用扩展包能力
     * @return OfficialAccount 公众号门面
     */
    public function raw(): OfficialAccount
    {
        return $this->officialAccount;
    }

    /**
     * 处理公众号回调并转换为 ThinkPHP 响应。
     *
     * 回调请求仍由项目控制器接收，签名、解密和被动回复统一交给 Qinii
     * 公众号扩展处理，避免业务层依赖旧的 OfficialAccount 门面。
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

        $psr17Factory = new Psr17Factory();
        $psrRequest = (new PsrHttpFactory(
            $psr17Factory,
            $psr17Factory,
            $psr17Factory,
            $psr17Factory
        ))->createRequest($symfonyRequest);

        $server = $this->officialAccount->server();
        if ($handler !== null) {
            $server->with($handler);
        }

        $response = $server->serve($psrRequest);
        $contentType = $response->getHeaderLine('Content-Type') ?: 'text/plain; charset=utf-8';

        return response(
            (string)$response->getBody(),
            $response->getStatusCode(),
            ['Content-Type' => $contentType]
        );
    }
}
