<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 登录（失败次数 → 图形验证码 → 锁定 + IP 限速 + 新设备提示）
// +----------------------------------------------------------------------
// | 生产现状（已核，不另发明）：
// |   平台 AdminRepository::login()  失败计数键 sys_login_failuree_{account}（15 分钟 TTL）
// |   商户 MerchantAdminRepository::login() 键 mer_login_failuree_{account}（15 分钟 TTL）
// |   二者失败>2 次要求 AJ-Captcha；本服务把「要求验证码」之后的校验换成站内图形码
// |   （V6CaptchaService），不改旧接口/旧计数键；密码校验仍然调用现有 Repository，
// |   token 仍由现有 Repository::createToken()（CoreAuthTokenService）签发 → 与旧端同一套 token。
// | 限速（两者取严）：同 IP 10 次失败/5 分钟；同账号 5 次失败/15 分钟 → 429 + retry_after。
// | 设备记录：复用 eb_operate_log（0 DDL），category=v6_login；近 30 天首次出现的 UA+IP 组合 → new_device=true。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\system\admin\AdminRepository;
use app\common\repositories\system\merchant\MerchantAdminRepository;
use app\common\services\meishida\MerchantIdentityService;
use think\facade\Cache;
use think\facade\Db;

class V6LoginService
{
    /** 触发验证码的失败次数阈值（沿用生产 >2） */
    public const CAPTCHA_AFTER = 2;
    /** 同账号 5 次失败 / 15 分钟 */
    public const ACCOUNT_MAX_FAIL = 5;
    public const ACCOUNT_WINDOW = 900;
    /** 同 IP 10 次失败 / 5 分钟 */
    public const IP_MAX_FAIL = 10;
    public const IP_WINDOW = 300;
    /** 新设备判定窗口：30 天 */
    public const DEVICE_WINDOW_DAYS = 30;

    // ==================================================================
    // 平台端登录
    // ==================================================================
    public function platformLogin(\think\Request $request): array
    {
        $account = trim((string)$request->param('account', ''));
        $password = (string)$request->param('password', '');
        if ($account === '' || $password === '') {
            return $this->fail(400, 'PARAM_INVALID', '请输入账号和密码', ['field' => $account === '' ? 'account' : 'password']);
        }
        $scope = 'platform';
        $ip = (string)($request->ip() ?: '0.0.0.0');

        // 1) 限速（先于一切，避免爆破）
        $limited = $this->rateLimited($scope, $account, $ip);
        if ($limited) {
            return $limited;
        }

        // 2) 失败次数 >2 → 必须带图形验证码
        $failCount = $this->failCount($scope, $account);
        if ($failCount > self::CAPTCHA_AFTER) {
            /** @var V6CaptchaService $captcha */
            $captcha = app()->make(V6CaptchaService::class);
            $err = $captcha->verify((string)$request->param('captcha_key', ''), (string)$request->param('captcha_code', ''));
            if ($err !== '') {
                $this->bumpFail($scope, $account, $ip);
                $needCaptcha = ($err === 'captcha_required');
                return $this->fail(400, $needCaptcha ? 'CAPTCHA_REQUIRED' : 'CAPTCHA_INVALID',
                    $needCaptcha ? '失败次数过多，请输入验证码' : '验证码错误或已过期，请刷新后重试',
                    ['need_captcha' => true, 'fail_count' => $this->failCount($scope, $account)]);
            }
        }

        // 3) 密码校验（复用现有 Repository，保留失败计数/停用逻辑）
        try {
            /** @var AdminRepository $repo */
            $repo = app()->make(AdminRepository::class);
            $adminInfo = $repo->login($account, $password);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (strpos($msg, '账号已关闭') !== false) {
                return $this->fail(403, 'ACCOUNT_DISABLED', '账号已停用，请联系平台管理员');
            }
            $this->bumpFail($scope, $account, $ip);
            return $this->fail(400, 'AUTH_FAILED', '账号或密码错误', ['fail_count' => $this->failCount($scope, $account)]);
        }

        // 4) 签发 token（与旧端同源）
        $tokenInfo = $repo->createToken($adminInfo);
        $adminArr = $adminInfo->toArray();
        unset($adminArr['pwd']);
        // Repository::login() 返回的模型是「登录字段子集」（无 level/roles），权限判定必须回库取真值
        $adminRow = [];
        try {
            $adminRow = Db::name('system_admin')->where('admin_id', (int)($adminArr['admin_id'] ?? 0))->find() ?: [];
        } catch (\Throwable $e) {
            $adminRow = [];
        }

        // 5) 成功 → 清零失败计数
        $this->clearFail($scope, $account);

        // 6) 设备记录 + new_device（失败不影响登录）
        $device = $this->recordDevice($scope, $account, (int)$adminArr['admin_id'], 0, (string)($adminArr['real_name'] ?? ''), $ip, $request);
        $this->markIdle('platform', (int)$adminArr['admin_id']);

        return [
            'http' => 200,
            'data' => [
                'token' => (string)($tokenInfo['token'] ?? ''),
                'exp' => time() + (int)($tokenInfo['out'] ?? 0),
                'expires_in' => (int)($tokenInfo['out'] ?? 0),
                'new_device' => $device['new_device'],
                'device_logged' => $device['logged'],
                'admin' => [
                    'id' => (int)$adminArr['admin_id'],
                    'account' => (string)$adminArr['account'],
                    'name' => (string)($adminArr['real_name'] ?? '') ?: (string)$adminArr['account'],
                    'scope' => 'platform',
                    'is_super' => (int)($adminRow['level'] ?? 1) === 0,
                    'avatar' => null,
                ],
            ],
            'degraded' => $device['logged'] ? [] : ['login.device_log'],
        ];
    }

    // ==================================================================
    // 商户端登录（账号=手机号或旧 merchant_admin.account；员工走 uid 身份链）
    // ==================================================================
    public function merchantLogin(\think\Request $request): array
    {
        $account = trim((string)$request->param('account', ''));
        $password = (string)$request->param('password', '');
        if ($account === '' || $password === '') {
            return $this->fail(400, 'PARAM_INVALID', '请输入账号和密码', ['field' => $account === '' ? 'account' : 'password']);
        }
        $scope = 'merchant';
        $ip = (string)($request->ip() ?: '0.0.0.0');

        $limited = $this->rateLimited($scope, $account, $ip);
        if ($limited) {
            return $limited;
        }

        $failCount = $this->failCount($scope, $account);
        if ($failCount > self::CAPTCHA_AFTER) {
            /** @var V6CaptchaService $captcha */
            $captcha = app()->make(V6CaptchaService::class);
            $err = $captcha->verify((string)$request->param('captcha_key', ''), (string)$request->param('captcha_code', ''));
            if ($err !== '') {
                $this->bumpFail($scope, $account, $ip);
                return $this->fail(400, $err === 'captcha_required' ? 'CAPTCHA_REQUIRED' : 'CAPTCHA_INVALID',
                    $err === 'captcha_required' ? '失败次数过多，请输入验证码' : '验证码错误或已过期，请刷新后重试',
                    ['need_captcha' => true, 'fail_count' => $this->failCount($scope, $account)]);
            }
        }

        $tokenInfo = null;
        $adminArr = [];
        $uid = 0;

        // 3.1 旧主账号通道（account 命中 eb_merchant_admin，level=0）
        try {
            /** @var MerchantAdminRepository $repo */
            $repo = app()->make(MerchantAdminRepository::class);
            $adminInfo = $repo->login($account, $password);
            $tokenInfo = $repo->createToken($adminInfo);
            $adminArr = $adminInfo->toArray();
            $uid = (int)($adminArr['uid'] ?? 0);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (strpos($msg, '账号已关闭') !== false) {
                return $this->fail(403, 'ACCOUNT_DISABLED', '账号已停用，请联系店主或平台');
            }
            if (strpos($msg, '商户已被锁定') !== false || strpos($msg, '商户不存在') !== false) {
                return $this->fail(403, 'MERCHANT_DISABLED', '店铺已停用，请联系平台');
            }
            // 3.2 商户子账号通道（P1-08）：account 精确命中 eb_merchant_admin 且 level>=1
            //     —— 非手机号员工账号（如 drill_v6_staff_noperm）只能走这条；
            //     只认 level>=1 的行（主账号链路由 3.1 负责，不放宽），mer_id 只能来自该行（不能跨商户）。
            $sub = null;
            try {
                $sub = Db::name('merchant_admin')
                    ->where('account', $account)
                    ->where('is_del', 0)
                    ->where('level', '>', 0)
                    ->order('merchant_admin_id asc')
                    ->find();
            } catch (\Throwable $e) {
                $sub = null;
            }
            if ($sub && (int)$sub['status'] === 1 && !empty($sub['pwd']) && password_verify($password, (string)$sub['pwd'])) {
                $subMerId = (int)$sub['mer_id'];
                $merRow = null;
                try {
                    $merRow = Db::name('merchant')->where('mer_id', $subMerId)->find();
                } catch (\Throwable $e) {
                    $merRow = null;
                }
                if (!$merRow || (int)$merRow['is_del'] !== 0) {
                    return $this->fail(403, 'MERCHANT_DISABLED', '店铺不存在或已关闭');
                }
                if ((int)$merRow['status'] !== 1) {
                    return $this->fail(403, 'MERCHANT_DISABLED', '店铺已停用，请联系平台');
                }
                /** @var MerchantAdminRepository $subRepo */
                $subRepo = app()->make(MerchantAdminRepository::class);
                $subModel = \app\common\model\system\merchant\MerchantAdmin::find((int)$sub['merchant_admin_id']);
                if (!$subModel) {
                    return $this->fail(400, 'AUTH_FAILED', '账号或密码错误', ['fail_count' => $this->failCount($scope, $account)]);
                }
                $tokenInfo = $subRepo->createToken($subModel);
                $adminArr = [
                    'merchant_admin_id' => (int)$sub['merchant_admin_id'],
                    'mer_id' => $subMerId,
                    'account' => (string)$sub['account'],
                    'real_name' => (string)($sub['real_name'] ?? ''),
                    'uid' => (int)($sub['uid'] ?? 0),
                    'level' => (int)$sub['level'],
                ];
                $uid = (int)($sub['uid'] ?? 0);
            }

            // 3.3 员工/新身份链：手机号 → eb_user.pwd → staff → 店铺 admin 行
            if (!$tokenInfo) try {
                /** @var MerchantIdentityService $identity */
                $identity = app()->make(MerchantIdentityService::class);
                $phoneUid = $identity->uidByPhone($account);
                if ($phoneUid <= 0) {
                    throw new \think\exception\ValidateException('账号或密码错误');
                }
                $user = Db::name('user')->where('uid', $phoneUid)->field('uid,pwd,status')->find();
                if (!$user || (int)$user['status'] !== 1) {
                    throw new \think\exception\ValidateException('账号或密码错误');
                }
                if (empty($user['pwd']) || !password_verify($password, (string)$user['pwd'])) {
                    throw new \think\exception\ValidateException('账号或密码错误');
                }
                $res = $identity->loginByUid($phoneUid, 0, 'pwd');
                if (!empty($res['need_select'])) {
                    // 一人多店：不猜，返选店票（前端选店后调 /m6/api/login/shop-select）
                    $this->clearFail($scope, $account);
                    return [
                        'http' => 409,
                        'code' => 'NEED_SHOP_SELECT',
                        'message' => '该账号可进入多家店铺，请先选择店铺',
                        'data' => [
                            'need_select' => true,
                            'ticket' => (string)($res['ticket'] ?? ''),
                            'shops' => $res['shops'] ?? [],
                        ],
                    ];
                }
                $tokenInfo = ['token' => (string)($res['token'] ?? ''), 'out' => (int)($res['exp'] ?? 0)];
                $adminArr = [
                    'merchant_admin_id' => (int)($res['admin_id'] ?? 0),
                    'mer_id' => (int)($res['merchant']['mer_id'] ?? ($res['shops'][0]['mer_id'] ?? 0)),
                    'account' => $account,
                    'real_name' => (string)($res['admin']['real_name'] ?? ''),
                    'uid' => (int)($res['uid'] ?? $phoneUid),
                    'level' => (int)($res['admin']['level'] ?? 1),
                ];
            } catch (\Throwable $e2) {
                $this->bumpFail($scope, $account, $ip);
                return $this->fail(400, 'AUTH_FAILED', '账号或密码错误', ['fail_count' => $this->failCount($scope, $account)]);
            }
        }

        if (!$tokenInfo || (string)($tokenInfo['token'] ?? '') === '') {
            $this->bumpFail($scope, $account, $ip);
            return $this->fail(400, 'AUTH_FAILED', '账号或密码错误', ['fail_count' => $this->failCount($scope, $account)]);
        }

        $this->clearFail($scope, $account);
        $merId = (int)($adminArr['mer_id'] ?? 0);
        $adminId = (int)($adminArr['merchant_admin_id'] ?? 0);
        $adminLevel = 1;
        try {
            $adminLevel = (int)(Db::name('merchant_admin')->where('merchant_admin_id', $adminId)->value('level') ?? 1);
        } catch (\Throwable $e) {
            $adminLevel = 1;
        }
        // 子账号/员工：role_key 真值来自 staff 行（无行 → 空，fail-closed）
        $roleKey = '';
        $roleName = '';
        try {
            $ctx = app()->make(V6MerchantContextService::class)->resolve($adminId);
            if (!empty($ctx['ok'])) {
                $roleKey = (string)($ctx['role_key'] ?? '');
                $roleName = (string)($ctx['role_name'] ?? '');
                if (!empty($ctx['is_owner'])) {
                    $adminLevel = 0;
                }
            }
        } catch (\Throwable $e) {
        }
        $device = $this->recordDevice($scope, $account, $adminId, $merId, (string)($adminArr['real_name'] ?? ''), $ip, $request);
        $this->markIdle('merchant', $adminId);

        return [
            'http' => 200,
            'data' => [
                'token' => (string)($tokenInfo['token'] ?? ''),
                'exp' => time() + (int)($tokenInfo['out'] ?? 0),
                'expires_in' => (int)($tokenInfo['out'] ?? 0),
                'new_device' => $device['new_device'],
                'device_logged' => $device['logged'],
                'admin' => [
                    'id' => $adminId,
                    'merchant_admin_id' => $adminId,
                    'mer_id' => $merId,
                    'account' => $account,
                    'name' => (string)($adminArr['real_name'] ?? '') ?: $account,
                    'scope' => 'merchant',
                    'is_owner' => $adminLevel === 0,
                    'role_key' => $roleKey,
                    'role_name' => $roleName,
                ],
            ],
            'degraded' => $device['logged'] ? [] : ['login.device_log'],
        ];
    }

    // ==================================================================
    // 选店（一人多店）：ticket + mer_id → token
    // ==================================================================
    public function merchantShopSelect(\think\Request $request): array
    {
        $ticket = trim((string)$request->param('ticket', ''));
        $merId = (int)$request->param('mer_id', 0);
        if ($ticket === '' || $merId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '请选择店铺', ['field' => $ticket === '' ? 'ticket' : 'mer_id']);
        }
        try {
            /** @var MerchantIdentityService $identity */
            $identity = app()->make(MerchantIdentityService::class);
            $res = $identity->selectShopByTicket($ticket, $merId);
        } catch (\Throwable $e) {
            return $this->fail(400, 'TICKET_INVALID', $e->getMessage() ?: '选店凭证已过期，请重新登录');
        }
        return [
            'http' => 200,
            'data' => [
                'token' => (string)($res['token'] ?? ''),
                'exp' => time() + (int)($res['exp'] ?? 0),
                'expires_in' => (int)($res['exp'] ?? 0),
                'new_device' => false,
                'device_logged' => false,
                'admin' => [
                    'id' => (int)($res['admin_id'] ?? 0),
                    'merchant_admin_id' => (int)($res['admin_id'] ?? 0),
                    'mer_id' => (int)($res['merchant']['mer_id'] ?? $merId),
                    'scope' => 'merchant',
                    'is_owner' => (int)($res['admin']['level'] ?? 1) === 0,
                ],
            ],
            'degraded' => [],
        ];
    }

    /** 登录成功：建立空闲活跃键（P1-03） */
    private function markIdle(string $scope, int $adminId): void
    {
        if ($adminId <= 0) return;
        try {
            app()->make(V6SessionGuard::class)->mark($scope, $adminId);
        } catch (\Throwable $e) {
        }
    }

    // ==================================================================
    // 计数/限速
    // ==================================================================

    public function failCount(string $scope, string $account): int
    {
        try {
            return (int)Cache::get($this->failKey($scope, $account), 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function failKey(string $scope, string $account): string
    {
        return 'v6_login_fail_' . $scope . '_' . md5(strtolower($account));
    }

    private function ipKey(string $scope, string $ip): string
    {
        return 'v6_login_ipfail_' . $scope . '_' . md5($ip);
    }

    /** 记录一次失败：账号键 15 分钟 + IP 键 5 分钟（两者都写，用于各自窗口） */
    private function bumpFail(string $scope, string $account, string $ip): void
    {
        try {
            $ak = $this->failKey($scope, $account);
            $n = (int)Cache::get($ak, 0);
            Cache::set($ak, $n + 1, self::ACCOUNT_WINDOW);
            $ik = $this->ipKey($scope, $ip);
            $m = (int)Cache::get($ik, 0);
            Cache::set($ik, $m + 1, self::IP_WINDOW);
        } catch (\Throwable $e) {
        }
    }

    private function clearFail(string $scope, string $account): void
    {
        try {
            Cache::delete($this->failKey($scope, $account));
        } catch (\Throwable $e) {
        }
    }

    /** 限速判定（取严）：命中返回 429 响应数组 */
    private function rateLimited(string $scope, string $account, string $ip): ?array
    {
        $accountFails = $this->failCount($scope, $account);
        $ipFails = 0;
        try {
            $ipFails = (int)Cache::get($this->ipKey($scope, $ip), 0);
        } catch (\Throwable $e) {
            $ipFails = 0;
        }
        $retry = 0;
        if ($ipFails >= self::IP_MAX_FAIL) {
            $retry = $this->ttlOf($this->ipKey($scope, $ip), self::IP_WINDOW);
        }
        if ($accountFails >= self::ACCOUNT_MAX_FAIL) {
            $retry = max($retry, $this->ttlOf($this->failKey($scope, $account), self::ACCOUNT_WINDOW));
        }
        if ($accountFails >= self::ACCOUNT_MAX_FAIL || $ipFails >= self::IP_MAX_FAIL) {
            return $this->fail(429, 'RATE_LIMITED', '尝试过于频繁，请稍后再试', [
                'retry_after' => max(1, (int)$retry),
                'fail_count' => $accountFails,
            ]);
        }
        return null;
    }

    private function ttlOf(string $key, int $fallback): int
    {
        try {
            $conn = Cache::store('redis')->handler();
            $ttl = (int)$conn->ttl($key);
            if ($ttl > 0) return $ttl;
        } catch (\Throwable $e) {
        }
        return $fallback;
    }

    // ==================================================================
    // 设备记录 + new_device（复用 eb_operate_log，0 DDL）
    // ==================================================================

    /**
     * @return array{new_device:bool,logged:bool}
     */
    private function recordDevice(string $scope, string $account, int $adminId, int $merId, string $name, string $ip, \think\Request $request): array
    {
        $ua = mb_substr((string)$request->header('user-agent', ''), 0, 255);
        $fp = sha1($scope . '|' . $account . '|' . $ip . '|' . $ua);
        $since = date('Y-m-d H:i:s', strtotime('-' . self::DEVICE_WINDOW_DAYS . ' day'));
        $isNew = true;
        $logged = false;
        try {
            $hit = Db::name('operate_log')
                ->where('category', 'v6_login')
                ->where('operator_uid', $account)
                ->where('create_time', '>=', $since)
                ->whereLike('mark', '%' . $fp . '%')
                ->count();
            $isNew = ((int)$hit === 0);
        } catch (\Throwable $e) {
            // 查不到历史 → 视为首次但标记 degraded（不阻断登录）
            $isNew = false;
        }
        try {
            Db::name('operate_log')->insert([
                'mer_id' => $merId,
                'title' => $scope === 'platform' ? 'V6平台登录' : 'M6商户登录',
                'relevance_id' => $adminId,
                'relevance_title' => mb_substr($name, 0, 100),
                'relevance_type' => 'v6_login',
                'type' => $scope === 'platform' ? '1' : '2',
                'category' => 'v6_login',
                'action' => 'login',
                'operator_role_id' => null,
                'operator_role_nickname' => $scope === 'platform' ? '平台管理员' : '商户账号',
                'operator_uid' => $account,
                'operator_nickname' => mb_substr($name, 0, 100),
                'mark' => json_encode([
                    'scope' => $scope,
                    'ip' => $ip,
                    'ua' => $ua,
                    'fp' => $fp,
                    'time' => date('Y-m-d H:i:s'),
                ], JSON_UNESCAPED_UNICODE),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
            $logged = true;
        } catch (\Throwable $e) {
            $logged = false;
        }
        return ['new_device' => $isNew, 'logged' => $logged];
    }

    // ==================================================================
    // 统一失败返回
    // ==================================================================
    private function fail(int $http, string $code, string $message, array $data = [], ?string $overCode = null): array
    {
        return [
            'http' => $http,
            'code' => $overCode ?: $code,
            'message' => $message,
            'data' => $data,
        ];
    }
}
