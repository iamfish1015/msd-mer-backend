<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016~2020 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------

namespace crmeb\services\wechat\config;

use crmeb\services\wechat\contract\ConfigHandlerInterface;
use crmeb\services\wechat\contract\ServeConfigInterface;
use crmeb\services\wechat\DefaultConfig;

/**
 * Http请求配置
 * Class HttpCommonConfig
 * @package crmeb\services\wechat\config
 */
class HttpCommonConfig implements ConfigHandlerInterface
{
    /**
     * @var bool[]
     */
    protected array $config = [
        'verify' => false,
        'timeout' => 5
    ];

    /**
     * @var string
     */
    protected string $serve;

    /**
     * @param string $serve
     * @return $this
     */
    public function setServe(string $serve): static
    {
        $this->serve = $serve;
        return $this;
    }

    /**
     * 获取服务端实例
     * @return ServeConfigInterface
     */
    public function getServe()
    {
        return app()->make($this->serve);
    }

    /**
     * 直接获取配置
     * @param string $key
     * @param null $default
     * @return mixed
     */
    public function getConfig(string $key, $default = null)
    {
        if ($value = DefaultConfig::value($key)) {
            return $value;
        }
        $configKey = DefaultConfig::key($key);
        // D-555：加密仓储读取返回空，导致微信 appid/secret/base_uri 全空、jscode2session 拼出
        // http://:/ 登录失败。这里优先直查系统配置表，任何异常都回退原仓储逻辑。
        if ($configKey) {
            try {
                $value = \think\facade\Db::name('system_config_value')
                    ->where('mer_id', 0)
                    ->where('config_key', $configKey)
                    ->value('value');
                if ($value !== null && $value !== '') {
                    return $value;
                }
            } catch (\Throwable $e) {
                // 回退到仓储
            }
        }
        return $this->getServe()->getConfig($configKey, $default);
    }

    /**
     * @return array
     */
    public function all(): array
    {
        return $this->config;
    }
}
