<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 登录与验证码（免登录）
// |   GET  /v6/api/captcha  → {key,image_base64,expires_in}
// |   POST /v6/api/login    → {token,exp,new_device,admin}
// +----------------------------------------------------------------------

namespace app\controller\v6;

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

    /** 图形验证码（免登录） */
    public function captcha()
    {
        /** @var V6CaptchaService $svc */
        $svc = app()->make(V6CaptchaService::class);
        return V6Support::ok($svc->create('platform'));
    }

    /** 平台登录 */
    public function login()
    {
        /** @var V6LoginService $svc */
        $svc = app()->make(V6LoginService::class);
        $res = $svc->platformLogin($this->request);
        if ((int)$res['http'] === 200) {
            return V6Support::ok($res['data'], (array)($res['degraded'] ?? []));
        }
        return V6Support::err((int)$res['http'], (string)$res['code'], (string)$res['message'], $res['data'] ?? null);
    }

    /** 退出（清 token 缓存；与旧 /sys/logout 同效） */
    public function logout()
    {
        try {
            $token = (string)$this->request->header('x-token', '');
            if ($token !== '') {
                app()->make(\crmeb\services\security\CoreAuthTokenService::class)->clearToken($token);
            }
            $adminId = (int)($this->request->adminId() ?? 0);
            if ($adminId > 0) {
                app()->make(\app\common\services\v6\V6SessionGuard::class)->clear('platform', $adminId);
            }
        } catch (\Throwable $e) {
            // 退出失败不阻断
        }
        return V6Support::ok(['logout' => true]);
    }
}
