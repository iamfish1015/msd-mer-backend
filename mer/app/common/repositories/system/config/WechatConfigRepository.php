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


namespace app\common\repositories\system\config;

use think\facade\Route;
use Qinii\WechatPayment\Enum\PayMode;
use Qinii\WechatPayment\Enum\ApiVersion;
use Qinii\WechatCore\Enum\ApplicationType;
use Qinii\WechatCore\Config\ConfigProviderInterface;

class WechatConfigRepository implements ConfigProviderInterface
{

    public function get(string $name): array
    {
        $config = [
            'default' => [
                ApplicationType::OFFICIAL_ACCOUNT => [
                    'app_id' => systemConfig('wechat_appid'),
                    'appsecret' => systemConfig('wechat_appsecret'),
                    'token' => systemConfig('wechat_token'),
                    'aes_key' => systemConfig('wechat_encodingaeskey'),
                ],
                ApplicationType::MINI_PROGRAM => [
                    'app_id' => systemConfig('routine_appId'),
                    'appsecret' => systemConfig('routine_appsecret'),
                    'token' => systemConfig('wechat_token'),
                    'aes_key' => systemConfig('wechat_encodingaeskey'),
                ],
                ApplicationType::APP => [
                    'app_id' => systemConfig('wechat_app_appid'),
                    'appsecret' => systemConfig('wechat_app_appsecret'),
                ],
                PayMode::PAYMENT => [
                    'mch_id' => systemConfig('pay_weixin_mchid'),
                    'version'=> systemConfig('pay_wechat_type') ? ApiVersion::V3 : ApiVersion::V2,

                    'private_key' => $this->publicFilePath(systemConfig('pay_weixin_client_key')),
                    'certificate' => $this->publicFilePath(systemConfig('pay_weixin_client_cert')),

                    'v2_secret_key'=> systemConfig('pay_weixin_key'),
                    'secret_key' => systemConfig('pay_weixin_v3_key'),
                    'serial_no' => systemConfig('pay_wechat_serial_no_v3'),
                    'public_key_id' => systemConfig('pay_weixin_public_id'),
                    'public_key' => $this->publicFilePath(systemConfig('pay_weixin_public_key')),
                    'notify_url' => rtrim((string)systemConfig('site_url'), '/') . '/api/notice/pay/wechat',
                    'default_application' => ApplicationType::OFFICIAL_ACCOUNT,
                    'spbill_create_ip' => request()->ip(),
                ],
                PayMode::PARTNER => [
                    'mch_id' => systemConfig('wechat_service_merid'),
                    'version'=> ApiVersion::V3,
                    'private_key' => $this->publicFilePath(systemConfig('wechat_service_client_key')),
                    'certificate' => $this->publicFilePath(systemConfig('wechat_service_client_cert')),
                    'v2_secret_key' => systemConfig('wechat_service_key'),
                    'secret_key' => systemConfig('wechat_service_v3key'),
                    'service_name' => systemConfig('wechat_service_name'),
                    'public_key_id' => systemConfig('wechat_service_public_id'),
                    'public_key' => $this->publicFilePath(systemConfig('wechat_service_public_key')),
                    'serial_no' => systemConfig('wechat_service_serial_no'),
                    'notify_url' => rtrim((string)systemConfig('site_url'), '/') . '/api/notice/pay/partner',
                    'default_application' => ApplicationType::OFFICIAL_ACCOUNT,
                ],
            ],
            'routine' => [
                ApplicationType::MINI_PROGRAM => [
                    'app_id' => systemConfig('routine_appId'),
                    'appsecret' => systemConfig('routine_appsecret'),
                    'token' => systemConfig('wechat_token'),
                    'aes_key' => systemConfig('wechat_encodingaeskey'),
                ],
                ApplicationType::APP => [
                    'app_id' => systemConfig('wechat_app_appid'),
                    'appsecret' => systemConfig('wechat_app_appsecret'),
                ],
                PayMode::PAYMENT => [
                    'mch_id' => systemConfig('pay_routine_mchid'),
                    'version'=> systemConfig('pay_routine_type') ? ApiVersion::V3 : ApiVersion::V2,

                    'private_key' => $this->publicFilePath(systemConfig('pay_weixin_client_key')),
                    'certificate' => $this->publicFilePath(systemConfig('pay_weixin_client_cert')),

                    'v2_secret_key'=> systemConfig('pay_weixin_key'),
                    'secret_key' => systemConfig('pay_weixin_v3_key'),
                    'serial_no' => systemConfig('pay_wechat_serial_no_v3'),
                    'public_key_id' => systemConfig('pay_weixin_public_id'),
                    'public_key' => $this->publicFilePath(systemConfig('pay_weixin_public_key')),
                    'notify_url' => rtrim((string)systemConfig('site_url'), '/') . '/api/notice/pay/routine',
                    'default_application' => ApplicationType::MINI_PROGRAM,
                    'spbill_create_ip' => request()->ip(),
                ],

                PayMode::PARTNER => [
                    'mch_id' => systemConfig('wechat_service_merid'),
                    'version'=> ApiVersion::V3,
                    'private_key' => $this->publicFilePath(systemConfig('wechat_service_client_key')),
                    'certificate' => $this->publicFilePath(systemConfig('wechat_service_client_cert')),
                    'v2_secret_key' => systemConfig('wechat_service_key'),
                    'secret_key' => systemConfig('wechat_service_v3key'),
                    'service_name' => systemConfig('wechat_service_name'),
                    'serial_no' => systemConfig('wechat_service_serial_no'),
                    'public_key_id' => systemConfig('wechat_service_public_id'),
                    'public_key' => $this->publicFilePath(systemConfig('wechat_service_public_key')),
                    'notify_url' => rtrim((string)systemConfig('site_url'), '/') . '/api/notice/pay/partner',
                    'default_application' => ApplicationType::MINI_PROGRAM,
                    'spbill_create_ip' => request()->ip(),
                ],
            ]
        ];

        return $config[$name] ?? $config;
    }

    protected function publicFilePath($path): string
    {
        $path = trim((string)$path);
        return $path === '' ? '' : app()->getRootPath() . 'public' . $path;
    }
}
