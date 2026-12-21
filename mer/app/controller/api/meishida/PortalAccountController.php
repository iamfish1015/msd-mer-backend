<?php
// +----------------------------------------------------------------------
// | 每食达二开：商户商品录入站（sp.simadongpin.com）账号接口
// | 路由：/api/meishida/portal/*
// | 说明：
// |   1) 完全复用 JoinAccountController 的短信验证码、风控、建号、密码兜底逻辑
// |      （继承而非复制，避免两处安全策略漂移）；
// |   2) 额外做两件事：签发时带 scope=portal；把 token 写成顶级域 cookie
// |      （Domain=.simadongpin.com），实现 join 站 / sp 站一次登录两站通用；
// |   3) 返回体附加商户上下文与权限位（can_product / can_cost ...）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\JoinTokenService;
use app\common\services\meishida\PortalContextService;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;

class PortalAccountController extends JoinAccountController
{
    const COOKIE_NAME = 'msd_portal_token';

    /**
     * 短信验证码注册/登录（复用父类逻辑 + 写 cookie + 附商户上下文）
     */
    public function register()
    {
        return $this->wrapAuth(parent::register());
    }

    /**
     * 密码登录（D-802 收紧 + 自包含实现）
     *
     * 1) 只允许已存在用户：未知手机号不再自动建号，避免「知道商户管理员手机号即可注册夺权」；
     * 2) 不调用 parent::password()：入驻站那条路径在生产对已存在用户会抛 DB 错误（is_del 列缺失，另行修复），
     *    这里直接校验 eb_user.pwd（bcrypt）并自签 token，链路更短、可控。
     */
    public function password()
    {
        $phone = trim((string)$this->request->param('phone', ''));
        $pwd   = (string)$this->request->param('pwd', '');

        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
            throw new ValidateException('请填写正确的手机号');
        }
        if ($pwd === '') {
            throw new ValidateException('请输入密码');
        }

        $user = Db::name('user')->where('phone', $phone)->field('uid,phone,pwd,status')->find();
        if ($user && (int)$user['status'] !== 1) {
            throw new ValidateException('该账号已停用，请联系平台');
        }

        // 兜底：商户后台管理员（eb_merchant_admin）也可用「手机号 + 密码」登录
        // 这类账号不一定有 eb_user 记录，之前只能进 CRMEB 商户后台，无法进商品中心。
        $merAdmin = null;
        if (!$user || !password_verify($pwd, (string)$user['pwd'])) {
            $merAdmin = Db::name('merchant_admin')
                ->where('phone', $phone)
                ->where('is_del', 0)
                ->where('status', 1)
                ->find();
        }

        $ip = (string)($this->request->ip() ?: '0.0.0.0');
        $failKey   = 'msd_portal_pwd_fail_' . $phone;
        $failIpKey = 'msd_portal_pwd_fail_ip_' . md5($ip);
        if ((int)Cache::get($failKey, 0) >= 5 || (int)Cache::get($failIpKey, 0) >= 20) {
            throw new ValidateException('密码错误次数过多，请 15 分钟后再试');
        }

        $viaType = 'user';
        $uid = 0;
        if ($user && password_verify($pwd, (string)$user['pwd'])) {
            $uid = (int)$user['uid'];
        } elseif ($merAdmin && password_verify($pwd, (string)$merAdmin['pwd'])) {
            $viaType = 'merchant_admin';
            $uid = (int)$merAdmin['merchant_admin_id'];
        } else {
            if (!$user && !$merAdmin) {
                throw new ValidateException('该手机号还没有账号，请用短信验证码登录');
            }
            Cache::set($failKey, (int)Cache::get($failKey, 0) + 1, 900);
            Cache::set($failIpKey, (int)Cache::get($failIpKey, 0) + 1, 900);
            throw new ValidateException('手机号或密码错误');
        }
        Cache::delete($failKey);

        $extra = $viaType === 'merchant_admin'
            ? ['type' => 'merchant_admin', 'merchant_admin_id' => $uid]
            : [];
        $issued = app()->make(JoinTokenService::class)->issue($uid, $phone, 'pwd', 'portal', $extra);
        $this->setPortalCookie($issued['token'], (int)$issued['expire']);

        $ctx = app()->make(PortalContextService::class)->context(
            app()->make(JoinTokenService::class)->resolve($issued['token'])
        );

        return app('json')->success('登录成功', array_merge([
            'token'  => $issued['token'],
            'expire' => $issued['expire'],
            'uid'    => $uid,
            'phone'  => $phone,
            'is_new' => false,
            'via'    => 'pwd',
        ], $ctx));
    }

    /**
     * 当前身份：商户 + 角色 + 权限位
     */
    public function me()
    {
        $auth = $this->resolvePortalToken();

        // 平台超管 / 商户后台管理员：token 里带 type，不一定有 eb_user 记录，直接走上下文
        if (in_array(($auth['type'] ?? ''), ['admin', 'merchant_admin'], true)) {
            $me = app()->make(PortalContextService::class)->context($auth);
            $me['expire'] = (int)($auth['expire'] ?? 0);
            return app('json')->success($me);
        }

        $user = Db::name('user')->where('uid', (int)$auth['uid'])->field('uid,phone,status')->find();
        if (!$user) {
            throw new ValidateException('登录已过期，请重新登录');
        }
        if ((int)$user['status'] !== 1) {
            throw new ValidateException('该账号已停用，请联系平台');
        }

        /** @var PortalContextService $ctx */
        $ctx = app()->make(PortalContextService::class);
        $data = $ctx->context($auth);
        $data['expire'] = (int)($auth['expire'] ?? 0);

        return app('json')->success($data);
    }

    /**
     * 小程序登录态换 portal 凭证（复用父类签发逻辑，仅补 cookie 与 scope）
     */
    public function miniappToken()
    {
        $res = parent::miniappToken();
        $data = $this->responseData($res);
        $token = (string)($data['data']['token'] ?? '');
        if ($token !== '') {
            $this->setPortalCookie($token, (int)($data['data']['expire'] ?? 0));
            $ctx = app()->make(PortalContextService::class)->context(
                app()->make(JoinTokenService::class)->resolve($token)
            );
            $data['data'] = $data['data'] + $ctx;
            return app('json')->success('ok', $data['data']);
        }
        return $res;
    }

    /**
     * 退出：销毁 token + 清 cookie
     */
    public function logout()
    {
        app()->make(JoinTokenService::class)->destroy($this->portalToken());
        cookie(self::COOKIE_NAME, '', [
            'expire'   => -1,
            'domain'   => '.simadongpin.com',
            'path'     => '/',
            'secure'   => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        return app('json')->success('已退出');
    }

    /**
     * 平台管理员登录（账号 + 密码）
     * 用平台后台（eb_system_admin）的超管账号登录 sp 站，不新建任何账号；
     * 仅 level=0 的超管可登录，普通运营/验收账号拒绝。
     */
    /**
     * SSO：用顶级域 cookie 换新 token（join 站复用登录态，避免二次登录）
     */
    public function ssoToken()
    {
        $token = $this->portalToken();
        if ($token === '') {
            return app('json')->fail('未登录');
        }
        try {
            $auth = app()->make(\app\common\services\meishida\JoinTokenService::class)->resolve($token);
        } catch (\Throwable $e) {
            return app('json')->fail('登录已过期');
        }
        $extra = [];
        $type  = (string)($auth['type'] ?? '');
        if ($type !== '') {
            $extra['type'] = $type;
            if (!empty($auth['admin_id']))           { $extra['admin_id'] = (int)$auth['admin_id']; }
            if (!empty($auth['merchant_admin_id']))  { $extra['merchant_admin_id'] = (int)$auth['merchant_admin_id']; }
        }
        $issued = app()->make(\app\common\services\meishida\JoinTokenService::class)
            ->issue((int)($auth['uid'] ?? 0), (string)($auth['phone'] ?? ''), 'sso', 'portal', $extra);
        return app('json')->success([
            'token'  => is_array($issued) ? ($issued['token'] ?? '') : (string)$issued,
            'phone'  => (string)($auth['phone'] ?? ''),
            'expire' => is_array($issued) ? ($issued['expire'] ?? 0) : 0,
        ]);
    }

    public function adminLogin()
    {
        $account = trim((string)$this->request->param('account', ''));
        $pwd     = (string)$this->request->param('pwd', '');
        if ($account === '' || $pwd === '') {
            throw new ValidateException('请输入账号和密码');
        }

        $ip = (string)($this->request->ip() ?: '0.0.0.0');
        $failKey  = 'msd_portal_admin_fail_' . md5($account);
        $failIp   = 'msd_portal_admin_fail_ip_' . md5($ip);
        if ((int)Cache::get($failKey, 0) >= 5 || (int)Cache::get($failIp, 0) >= 20) {
            throw new ValidateException('密码错误次数过多，请 15 分钟后再试');
        }

        // 支持「管理员账号」或「手机号」两种登录名
        if (preg_match('/^1[3-9]\d{9}$/', $account)) {
            $admin = Db::name('system_admin')
                ->where('phone', $account)
                ->where('is_del', 0)
                ->where('status', 1)
                ->find();
        } else {
            $admin = Db::name('system_admin')
                ->where('account', $account)
                ->where('is_del', 0)
                ->where('status', 1)
                ->find();
        }

        if (!$admin || !password_verify($pwd, (string)$admin['pwd'])) {
            Cache::set($failKey, (int)Cache::get($failKey, 0) + 1, 900);
            Cache::set($failIp, (int)Cache::get($failIp, 0) + 1, 900);
            throw new ValidateException('账号或密码错误');
        }
        if ((int)$admin['level'] !== 0) {
            throw new ValidateException('该账号不是平台超管，无法登录商品中心');
        }
        Cache::delete($failKey);

        $token = app()->make(JoinTokenService::class)->issue(
            (int)$admin['admin_id'],
            '',
            'pwd',
            'portal',
            ['platform' => 1, 'type' => 'admin', 'admin_id' => (int)$admin['admin_id'], 'account' => (string)$admin['account']]
        );
        $this->setPortalCookie($token['token'], (int)$token['expire']);

        $ctx = app()->make(PortalContextService::class)->context(
            app()->make(JoinTokenService::class)->resolve($token['token'])
        );

        return app('json')->success('登录成功', array_merge([
            'token'  => $token['token'],
            'expire' => $token['expire'],
        ], $ctx));
    }

    // ===== 内部工具 =====

    /**
     * 统一取 token：优先请求头（兼容 X-Join-Token / X-Portal-Token），再取 cookie
     */
    protected function portalToken(): string
    {
        $token = (string)$this->request->header('x-portal-token', '');
        if ($token === '') {
            $token = (string)$this->request->header('x-join-token', '');
        }
        if ($token === '') {
            $token = (string)$this->request->cookie(self::COOKIE_NAME, '');
        }
        if ($token === '') {
            $token = (string)$this->request->param('portal_token', '');
        }
        return trim($token);
    }

    protected function resolvePortalToken(): array
    {
        return app()->make(JoinTokenService::class)->resolve($this->portalToken());
    }

    /**
     * 把父类返回的登录结果补上 cookie 与商户上下文
     */
    private function wrapAuth($res)
    {
        $data = $this->responseData($res);
        $token = (string)($data['data']['token'] ?? '');
        if ($token === '' || (int)($data['status'] ?? 0) !== 200) {
            return $res;
        }

        $expire = (int)($data['data']['expire'] ?? 0);
        $this->setPortalCookie($token, $expire);

        $authData = app()->make(JoinTokenService::class)->resolve($token);
        $ctx = app()->make(PortalContextService::class)->context($authData);
        $data['data'] = $data['data'] + $ctx;

        return app('json')->success((string)($data['msg'] ?? 'ok'), $data['data']);
    }

    private function setPortalCookie(string $token, int $expire): void
    {
        $ttl = $expire > time() ? ($expire - time()) : JoinTokenService::TTL;
        cookie(self::COOKIE_NAME, $token, [
            'expire'   => $ttl,
            'domain'   => '.simadongpin.com',
            'path'     => '/',
            'secure'   => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * 取响应体数据（think\response\Json）
     */
    private function responseData($res): array
    {
        if (is_object($res) && method_exists($res, 'getData')) {
            $d = $res->getData();
            return is_array($d) ? $d : [];
        }
        return [];
    }
}
