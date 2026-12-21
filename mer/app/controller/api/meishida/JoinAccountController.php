<?php
// +----------------------------------------------------------------------
// | 每食达二开：P1 入驻站点账号贯通（公开接口）
// | 路由：/api/meishida/join/*
// | 说明：
// |   1) 手机号 + 短信验证码注册/登录（一号通 VERIFICATION_CODE 模板）；
// |   2) 短信不可用时，支持手机号 + 密码注册/登录（密码兜底）；
// |   3) 成功后签发 join_token，供 beta-apply 提交时绑定 eb_user.uid；
// |   4) 手机号/IP 频率限制，避免短信轰炸（内部站点，不使用图形验证码）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\user\UserRepository;
use app\common\services\meishida\JoinTokenService;
use crmeb\basic\BaseController;
use crmeb\services\SmsService;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class JoinAccountController extends BaseController
{
    const CODE_TTL = 300;          // 验证码 5 分钟
    const CODE_MAX_TRY = 5;        // 单验证码最多尝试 5 次
    const SMS_COOLDOWN = 60;       // 同手机号 60 秒冷却
    const SMS_PHONE_DAY = 30;      // 同手机号每日最多 30 条
    const SMS_IP_DAY = 100;        // 同 IP 每日最多 100 条
    const PWD_FAIL_MAX = 5;        // 同手机号 15 分钟最多错 5 次
    const PWD_IP_FAIL_MAX = 20;    // 同 IP 15 分钟最多错 20 次

    /**
     * 发送短信验证码
     */
    public function sendCode()
    {
        $phone = $this->phoneParam();

        $ip = $this->ip();
        $day = date('Ymd');
        $cdKey = 'msd_join_sms_cd_' . $phone;
        $phoneKey = 'msd_join_sms_phone_' . $phone . '_' . $day;
        $ipKey = 'msd_join_sms_ip_' . md5($ip) . '_' . $day;

        if (Cache::get($cdKey)) {
            throw new ValidateException('发送太频繁，请 ' . self::SMS_COOLDOWN . ' 秒后再试');
        }
        if ((int)Cache::get($phoneKey, 0) >= self::SMS_PHONE_DAY) {
            throw new ValidateException('该手机号今日验证码次数已达上限，请明日再试或改用密码');
        }
        if ((int)Cache::get($ipKey, 0) >= self::SMS_IP_DAY) {
            throw new ValidateException('今日发送次数已达上限，请明日再试或改用密码');
        }

        $code = (string)random_int(100000, 999999);
        $minutes = (int)floor(self::CODE_TTL / 60);

        try {
            SmsService::create()->send($phone, 'VERIFICATION_CODE', [
                'code' => $code,
                'time' => $minutes,
            ]);
        } catch (\Throwable $e) {
            Cache::set($cdKey, 1, 10);
            Log::error('join sms send failed: ' . $e->getMessage(), ['phone' => $this->maskPhone($phone)]);
            return app('json')->fail('短信发送失败，请改用密码注册/登录');
        }

        Cache::set('msd_join_code_' . $phone, $code, self::CODE_TTL);
        Cache::delete('msd_join_code_try_' . $phone);
        Cache::set($cdKey, 1, self::SMS_COOLDOWN);
        Cache::set($phoneKey, (int)Cache::get($phoneKey, 0) + 1, 86400);
        Cache::set($ipKey, (int)Cache::get($ipKey, 0) + 1, 86400);

        return app('json')->success('验证码已发送', [
            'expire' => self::CODE_TTL,
            'cooldown' => self::SMS_COOLDOWN,
        ]);
    }

    /**
     * 短信验证码注册/登录
     */
    public function register()
    {
        $phone = $this->phoneParam();
        $code = trim((string)$this->request->param('sms_code', ''));
        $pwd = (string)$this->request->param('pwd', '');

        if (!preg_match('/^\d{6}$/', $code)) {
            throw new ValidateException('请输入 6 位短信验证码');
        }
        $this->checkSmsCode($phone, $code);
        if ($pwd !== '') {
            $this->assertPwdStrength($pwd);
        }

        /** @var UserRepository $repo */
        $repo = app()->make(UserRepository::class);
        $user = $this->userByPhone($phone, $repo);
        $isNew = false;

        if ($user) {
            $this->assertUserEnabled($user);
            if ($pwd !== '') {
                $user->pwd = $repo->encodePassword($pwd);
                $user->save();
            }
        } else {
            $user = $repo->registr($phone, $pwd !== '' ? $pwd : null, 'h5');
            $user = $repo->mainUser($user);
            $isNew = true;
        }

        return app('json')->success($isNew ? '注册成功' : '登录成功', $this->issueToken($user, $phone, $isNew, 'sms'));
    }

    /**
     * 密码注册/登录（短信不可用时的兜底）
     */
    public function password()
    {
        $phone = $this->phoneParam();
        $pwd = (string)$this->request->param('pwd', '');
        if ($pwd === '') {
            throw new ValidateException('请输入密码');
        }

        /** @var UserRepository $repo */
        $repo = app()->make(UserRepository::class);
        $user = $this->userByPhone($phone, $repo);
        $ip = $this->ip();
        $isNew = false;

        if (!$user) {
            $this->assertPwdStrength($pwd);
            $day = date('Ymd');
            $regKey = 'msd_join_pwd_reg_' . md5($ip) . '_' . $day;
            if ((int)Cache::get($regKey, 0) >= 3) {
                throw new ValidateException('今日注册次数已达上限，请明日再试');
            }
            $user = $repo->registr($phone, $pwd, 'h5');
            $user = $repo->mainUser($user);
            Cache::set($regKey, (int)Cache::get($regKey, 0) + 1, 86400);
            $isNew = true;
        } else {
            $this->assertUserEnabled($user);
            $failKey = 'msd_join_pwd_fail_' . $phone;
            $failIpKey = 'msd_join_pwd_fail_ip_' . md5($ip);
            if ((int)Cache::get($failKey, 0) >= self::PWD_FAIL_MAX
                || (int)Cache::get($failIpKey, 0) >= self::PWD_IP_FAIL_MAX) {
                throw new ValidateException('密码错误次数过多，请 15 分钟后再试');
            }
            if (!password_verify($pwd, (string)$user['pwd'])) {
                Cache::set($failKey, (int)Cache::get($failKey, 0) + 1, 900);
                Cache::set($failIpKey, (int)Cache::get($failIpKey, 0) + 1, 900);
                throw new ValidateException('手机号或密码错误');
            }
            Cache::delete($failKey);
        }

        return app('json')->success($isNew ? '注册成功' : '登录成功', $this->issueToken($user, $phone, $isNew, 'pwd'));
    }

    /**
     * 当前登录态（含商户权限回显）
     */
    public function me()
    {
        $auth = $this->resolveToken();
        $user = Db::name('user')->where('uid', (int)$auth['uid'])->field('uid,phone,status')->find();
        if (!$user) {
            throw new ValidateException('登录已过期，请重新登录');
        }
        $this->assertUserEnabled($user);

        $merchant = null;
        try {
            $staff = Db::name('meishida_merchant_staff')
                ->where('uid', (int)$auth['uid'])
                ->where('is_del', 0)
                ->order('role asc,id asc')
                ->find();
            if ($staff) {
                $merchant = [
                    'mer_id' => (int)$staff['mer_id'],
                    'role' => (int)$staff['role'],
                    'role_name' => (int)$staff['role'] === 1 ? '商户管理员' : '业务员',
                    'mer_name' => (string)Db::name('merchant')->where('mer_id', (int)$staff['mer_id'])->value('mer_name'),
                ];
            }
        } catch (\Throwable $e) {
            // 商户权限表异常不影响登录态
            $merchant = null;
        }

        return app('json')->success([
            'uid' => (int)$user['uid'],
            'phone' => (string)$user['phone'],
            'phone_mask' => $this->maskPhone((string)$user['phone']),
            'expire' => (int)$auth['expire'],
            'merchant' => $merchant,
        ]);
    }

    /**
     * 小程序内入驻：用小程序登录态换取 join_token（需先绑定手机号）
     */
    public function miniappToken()
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) {
            throw new ValidateException('请先登录');
        }
        $user = Db::name('user')->where('uid', $uid)->field('uid,phone,status')->find();
        if (!$user) {
            throw new ValidateException('账号不存在');
        }
        if ((int)$user['status'] !== 1) {
            throw new ValidateException('该账号已停用，请联系平台');
        }
        $phone = (string)$user['phone'];
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
            throw new ValidateException('请先在个人中心绑定手机号后再申请入驻');
        }
        $token = app()->make(JoinTokenService::class)->issue($uid, $phone, 'miniapp');
        return app('json')->success('ok', [
            'token' => $token['token'],
            'expire' => $token['expire'],
            'uid' => $uid,
            'phone' => $phone,
            'phone_mask' => $this->maskPhone($phone),
        ]);
    }

    /**
     * 退出登录
     */
    public function logout()
    {
        app()->make(JoinTokenService::class)->destroy($this->joinToken());
        return app('json')->success('已退出');
    }

    // ===== 内部工具 =====

    protected function phoneParam(): string
    {
        $phone = trim((string)$this->request->param('phone', ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
            throw new ValidateException('请输入正确的手机号');
        }
        return $phone;
    }

    protected function ip(): string
    {
        return (string)($this->request->ip() ?: '0.0.0.0');
    }

    protected function maskPhone(string $phone): string
    {
        return strlen($phone) === 11 ? substr($phone, 0, 3) . '****' . substr($phone, 7, 4) : $phone;
    }

    protected function joinToken(): string
    {
        $token = (string)$this->request->header('x-join-token', '');
        if ($token === '') {
            $token = (string)$this->request->param('join_token', '');
        }
        if ($token === '') {
            $token = (string)$this->request->post('join_token', '');
        }
        return trim($token);
    }

    protected function resolveToken(): array
    {
        return app()->make(JoinTokenService::class)->resolve($this->joinToken());
    }

    protected function issueToken($user, string $phone, bool $isNew, string $via): array
    {
        $token = app()->make(JoinTokenService::class)->issue((int)$user['uid'], $phone, $via);
        return [
            'token' => $token['token'],
            'expire' => $token['expire'],
            'uid' => (int)$user['uid'],
            'phone' => $phone,
            'phone_mask' => $this->maskPhone($phone),
            'is_new' => $isNew,
            'via' => $via,
        ];
    }

    // V5.9：放宽为 protected，供 merchant\system\admin\MerchantLoginController 复用（纯可见性改动）
    protected function userByPhone(string $phone, UserRepository $repo)
    {
        $user = $repo->accountByUser($phone);
        if (!$user) {
            $user = $repo->getWhere(['phone' => $phone]);
        }
        return $user;
    }

    private function assertUserEnabled($user): void
    {
        if ((int)($user['status'] ?? 0) !== 1) {
            throw new ValidateException('该账号已停用，请联系平台');
        }
    }

    private function assertPwdStrength(string $pwd): void
    {
        if (!preg_match('/^[A-Za-z0-9!@#$%^&*._-]{8,20}$/', $pwd)
            || !preg_match('/[A-Za-z]/', $pwd)
            || !preg_match('/\d/', $pwd)) {
            throw new ValidateException('密码需 8–20 位，且包含字母和数字');
        }
    }

    // V5.9：放宽为 protected，PC 登录与入驻站共用同一套验证码缓存（msd_join_code_<phone>）
    protected function checkSmsCode(string $phone, string $code): void
    {
        $key = 'msd_join_code_' . $phone;
        $tryKey = 'msd_join_code_try_' . $phone;
        $expect = Cache::get($key);

        if (!$expect) {
            throw new ValidateException('验证码已过期，请重新获取');
        }
        if ((int)Cache::get($tryKey, 0) >= self::CODE_MAX_TRY) {
            Cache::delete($key);
            Cache::delete($tryKey);
            throw new ValidateException('验证码错误次数过多，请重新获取');
        }
        if (!hash_equals((string)$expect, $code)) {
            Cache::set($tryKey, (int)Cache::get($tryKey, 0) + 1, self::CODE_TTL);
            throw new ValidateException('验证码不正确');
        }

        Cache::delete($key);
        Cache::delete($tryKey);
    }
}
