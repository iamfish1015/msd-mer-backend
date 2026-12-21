<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户 PC 后台登录（三分法）—— 与入驻共用同一个 uid
// +----------------------------------------------------------------------
// | 路由（都不需要 token，见 route/merchant/identity.php）：
// |   POST /mer/login/sms      手机号 + 短信验证码（推荐默认；验证码与入驻站同一套缓存键）
// |   POST /mer/login/pwd      手机号 + 密码（eb_user.pwd 优先；旧 merchant_admin.pwd 兼容 6 个月）
// |   POST /mer/login/qr/create  微信扫码：PC 取一次性 challenge
// |   POST /mer/login/qr/poll    微信扫码：PC 轮询结果（确认后直接拿到 token）
// |
// | 三条路径的终点完全一样：uid → eb_meishida_merchant_staff → (uid,mer_id) 的 merchant_admin 行 → PC token。
// | 所以「入驻用的手机号/微信」就是「PC 后台账号」，不需要第二次注册。
// |
// | 复用说明：短信验证码的发码接口沿用入驻站 /api/meishida/portal/send-code（同一套频率限制、
// | 同一个缓存键 msd_join_code_<phone>），所以本控制器只做"校验 + 身份解析 + 签发"。
// | 为此需要把 JoinAccountController::checkSmsCode / userByPhone 从 private 放宽到 protected
// | （纯可见性改动，见 patches/04-JoinAccountController.diff）。
// +----------------------------------------------------------------------

namespace app\controller\merchant\system\admin;

use app\common\services\meishida\MerchantIdentityService;
use app\controller\api\meishida\JoinAccountController;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use think\exception\ValidateException;

class MerchantLoginController extends JoinAccountController
{
    // 密码错误限制直接复用父类 JoinAccountController 的 public 常量：
    //   PWD_FAIL_MAX=5（同手机号 15 分钟）/ PWD_IP_FAIL_MAX=20（同 IP 15 分钟）
    // 注意：**不要**在这里用 private const 重定义同名常量——PHP 不允许子类缩小
    //       父类常量的可见性（会 Fatal error，演练已踩到）。

    /** @var MerchantIdentityService */
    protected $identity;

    public function __construct(\think\App $app, MerchantIdentityService $identity)
    {
        parent::__construct($app);
        $this->identity = $identity;
    }

    // =================================================================
    // 路径 1：手机号 + 短信验证码（推荐默认）
    // =================================================================
    public function smsLogin()
    {
        $phone = $this->phoneParam();
        $code  = trim((string)$this->request->param('sms_code', ''));
        if (!preg_match('/^\d{6}$/', $code)) {
            throw new ValidateException('请输入 6 位短信验证码');
        }
        // 与入驻站共用验证码（发码接口：/api/meishida/portal/send-code）
        $this->checkSmsCode($phone, $code);

        $uid = $this->identity->uidByPhone($phone);
        if ($uid <= 0) {
            return app('json')->fail(
                '这个手机号还不是商户：请用同一手机号提交入驻，审核通过后就能在电脑端登录',
                ['code' => 'NOT_MERCHANT']
            );
        }

        return $this->respondLogin($this->identity->loginByUid($uid, 0, 'sms'), $phone);
    }

    // =================================================================
    // 路径 2：手机号 + 密码（兼容老习惯 + 旧 PC 账号过渡）
    // =================================================================
    public function pwdLogin()
    {
        $phone = $this->phoneParam();
        $pwd   = (string)$this->request->param('password', '');
        if ($pwd === '') {
            throw new ValidateException('请输入密码');
        }

        $ip = $this->ip();
        $failKey   = 'msd_m5_pwd_fail_' . $phone;
        $failIpKey = 'msd_m5_pwd_fail_ip_' . md5($ip);
        if ((int)Cache::get($failKey, 0) >= self::PWD_FAIL_MAX
            || (int)Cache::get($failIpKey, 0) >= self::PWD_IP_FAIL_MAX) {
            throw new ValidateException('密码错误次数过多，请 15 分钟后再试，或改用验证码登录');
        }

        // 2.1 首选 eb_user（入驻时设的密码；这才是"一次注册"的主路径）
        $user = Db::name('user')->where('phone', $phone)->field('uid,phone,pwd,status')->find();
        if ($user && (int)$user['status'] !== 1) {
            throw new ValidateException('该账号已停用，请联系平台');
        }

        $uid = 0;
        $via = 'pwd';
        if ($user && $user['pwd'] && password_verify($pwd, (string)$user['pwd'])) {
            $uid = (int)$user['uid'];
        } else {
            // 2.2 兼容层：旧 eb_merchant_admin 账号密码（保留 6 个月，到期前 30 天通知）
            $row = Db::name('merchant_admin')
                ->where('phone', $phone)->where('is_del', 0)->where('status', 1)
                ->field('merchant_admin_id,mer_id,pwd,uid')->find();
            if ($row && $row['pwd'] && password_verify($pwd, (string)$row['pwd'])) {
                $uid = (int)($row['uid'] ?? 0);
                if ($uid <= 0) {
                    // 旧行还没回填 uid（DDL/迁移未跑）→ 用手机号反查 C 端身份兜底
                    $uid = (int)Db::name('user')->where('phone', $phone)->value('uid');
                }
                $via = 'legacy_pwd';
            }
        }

        if ($uid <= 0) {
            Cache::set($failKey, (int)Cache::get($failKey, 0) + 1, 900);
            Cache::set($failIpKey, (int)Cache::get($failIpKey, 0) + 1, 900);
            throw new ValidateException('手机号或密码错误；没设过密码请用验证码登录');
        }
        Cache::delete($failKey);

        return $this->respondLogin($this->identity->loginByUid($uid, 0, $via), $phone);
    }

    // =================================================================
    // 路径 3：微信扫码（PC 出码 → 小程序确认 → PC 轮询拿 token）
    // =================================================================
    public function qrCreate()
    {
        $data = $this->identity->createQrChallenge();
        // 小程序码由另一条线生成（scene=v59qr:<key>），这里只回挑战与过期时间
        return app('json')->success('ok', $data);
    }

    public function qrPoll()
    {
        $key = trim((string)$this->request->param('key', ''));
        if ($key === '') {
            throw new ValidateException('缺少扫码参数');
        }
        $res = $this->identity->pollQr($key);
        if (($res['state'] ?? '') === 'confirmed') {
            return $this->respondLogin($res, '');
        }
        return app('json')->success('ok', [
            'state' => (string)($res['state'] ?? 'pending'),
            'ttl'   => (int)($res['ttl'] ?? 0),
        ]);
    }

    // =================================================================
    // 统一返回：单店直接给 token；多店给选店票 + 候选店
    // =================================================================
    private function respondLogin(array $res, string $phone)
    {
        $payload = [
            'need_select' => (bool)($res['need_select'] ?? false),
            'shops'       => $res['shops'] ?? [],
            'uid'         => (int)($res['uid'] ?? 0),
            'via'         => (string)($res['via'] ?? ''),
            'phone_mask'  => $phone !== '' ? $this->maskPhone($phone) : '',
        ];

        if (!empty($res['need_select'])) {
            $payload['ticket'] = (string)($res['ticket'] ?? '');
            $payload['expire'] = MerchantIdentityService::TICKET_TTL;
            return app('json')->success('该账号管理多家店铺，请选择要进入的店铺', $payload);
        }

        $payload['token']    = (string)($res['token'] ?? '');
        $payload['exp']      = (int)($res['exp'] ?? 0);
        $payload['admin']    = $res['admin'] ?? [];
        $payload['merchant'] = $res['merchant'] ?? [];

        if ($payload['token'] === '') {
            Log::error('[v59.identity] empty pc token', ['uid' => $payload['uid']]);
            return app('json')->fail('登录失败，请稍后重试');
        }
        return app('json')->success('登录成功', $payload);
    }
}
