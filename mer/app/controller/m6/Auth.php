<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 登录与验证码（免登录）
// |   GET  /m6/api/captcha      → {key,image_base64,expires_in}
// |   POST /m6/api/login        → {token,exp,new_device,admin}
// |   POST /m6/api/login/shop-select → 一人多店选店换 token
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\V6CaptchaService;
use app\common\services\v6\V6LoginService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Auth extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function captcha()
    {
        /** @var V6CaptchaService $svc */
        $svc = app()->make(V6CaptchaService::class);
        return V6Support::ok($svc->create('merchant'));
    }

    public function login()
    {
        /** @var V6LoginService $svc */
        $svc = app()->make(V6LoginService::class);
        $res = $svc->merchantLogin($this->request);
        if ((int)$res['http'] === 200) {
            return V6Support::ok($res['data'], (array)($res['degraded'] ?? []));
        }
        return V6Support::err((int)$res['http'], (string)$res['code'], (string)$res['message'], $res['data'] ?? null);
    }

    public function shopSelect()
    {
        /** @var V6LoginService $svc */
        $svc = app()->make(V6LoginService::class);
        $res = $svc->merchantShopSelect($this->request);
        if ((int)$res['http'] === 200) {
            return V6Support::ok($res['data'], (array)($res['degraded'] ?? []));
        }
        return V6Support::err((int)$res['http'], (string)$res['code'], (string)$res['message'], $res['data'] ?? null);
    }

    public function logout()
    {
        try {
            $token = (string)$this->request->header('x-token', '');
            if ($token !== '') {
                app()->make(\crmeb\services\security\CoreAuthTokenService::class)->clearToken($token);
            }
            $adminId = (int)($this->request->adminId() ?? 0);
            if ($adminId > 0) {
                app()->make(\app\common\services\v6\V6SessionGuard::class)->clear('merchant', $adminId);
            }
        } catch (\Throwable $e) {
        }
        return V6Support::ok(['logout' => true]);
    }
}
