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

namespace app\common\middleware;

use app\common\repositories\openapi\OpenAuthRepository;
use app\common\repositories\system\merchant\MerchantRepository;
use app\Request;
use crmeb\exceptions\AuthException;
use crmeb\services\JwtTokenService;
use Firebase\JWT\ExpiredException;
use think\exception\ValidateException;
use think\facade\Cache;
use think\Response;
use Throwable;

class OpenApiAuthMiddleware extends BaseMiddleware
{

    /**
     * 签名有效期上限（秒）：防止签发长期有效凭证
     */
    const SIGN_MAX_TTL = 86400;

    public function before(Request $request)
    {
        $unique     = $request->param('unique');
        $expiration = $request->param('expiration');
        $access_key = $request->param('access_key');
        $signature  = $request->param('signature');
        if (!$unique || !$expiration || !$access_key || !$signature) throw new AuthException('验证失败,请完善参数');
        if (!is_string($unique) || !is_string($access_key) || !is_string($signature)) throw new AuthException('验证失败,请完善参数');
        if ((time() - $expiration) > 300) throw new AuthException('验证已过期');
        if ($expiration - time() > self::SIGN_MAX_TTL) throw new AuthException('验证过期时间不合法');

        $openAuthRepository = app()->make(OpenAuthRepository::class);
        $auth = $openAuthRepository->getSearch(['access_key' => $access_key])->find();
        $secret_key = $auth->secret_key;

        $credential = ['mer','openapi'];
        $policy = [
            'access_key' => $access_key,
            'conditions' => $access_key.'/'.implode('/', $credential),
            'expiration' =>  date('YmdHis',$expiration),
            'unique' => $unique
        ];
        ksort($policy);
        $policy = json_encode($policy);
        $jsonPolicy64 = base64_encode($policy);
        $_signature = bin2hex(hash_hmac('sha256', $jsonPolicy64, $secret_key, true));

        if (!hash_equals($_signature, (string)$signature))  throw new AuthException('验证失败');
        if ($auth->status != 1 || $auth->is_del) throw new AuthException('账号已被禁用');
        // 防重放：同一 unique 在其签名有效期内只允许使用一次
        $ttl = max(300, min((int)$expiration - time() + 300, self::SIGN_MAX_TTL));
        $this->checkReplay((string)$access_key, (string)$unique, $ttl);
        $request->macro('openAuthInfo', function () use($auth) {
            unset($auth['secret_key']);
            return $auth;
        });
        $request->macro('isAuth', function () {
            return true;
        });
        $request->macro('openMerId', function () use($auth) {
            return $auth->mer_id;
        });
        $request->macro('openRoule', function () use($auth) {
            return $auth->auth;
        });
        $auth->last_time = date('Y-m-d H:i:s', time());
        $auth->last_ip = request()->ip();
        $auth->save();
    }

    /**
     * 同一签名（access_key + unique）在有效期内只允许使用一次
     * @param string $accessKey
     * @param string $unique
     * @param int $ttl
     * @throws AuthException
     */
    private function checkReplay(string $accessKey, string $unique, int $ttl): void
    {
        $key = 'openapi_sign_' . md5($accessKey . '|' . $unique);
        $store = Cache::store();
        // 默认 redis 存储下用 SET NX 保证原子性；file 存储或 Predis 客户端退化为 has + set
        if ($store instanceof \think\cache\driver\Redis) {
            $handler = $store->handler();
            if ($handler instanceof \Redis) {
                if (!$handler->set($store->getCacheKey($key), 1, ['nx', 'ex' => $ttl])) {
                    throw new AuthException('请求重复，请勿重复提交');
                }
                return;
            }
        }
        if ($store->has($key)) throw new AuthException('请求重复，请勿重复提交');
        $store->set($key, 1, $ttl);
    }

    public function after(Response $response)
    {
        // TODO: Implement after() method.
    }
}
