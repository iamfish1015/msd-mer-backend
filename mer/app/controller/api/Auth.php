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


namespace app\controller\api;


use crmeb\services\wechat\OfficialAccount;
use app\common\repositories\store\order\StoreGroupOrderRepository;
use app\common\repositories\store\order\StoreOrderRepository;
use app\common\repositories\store\order\StoreRefundOrderRepository;
use app\common\repositories\system\notice\SystemNoticeConfigRepository;
use app\common\repositories\user\UserOrderRepository;
use app\common\repositories\user\UserRechargeRepository;
use app\common\repositories\user\UserBrokerageRepository;
use app\common\repositories\user\UserRepository;
use app\common\repositories\user\UserSignRepository;
use app\common\repositories\wechat\RoutineQrcodeRepository;
use app\common\repositories\wechat\WechatUserRepository;
use app\validate\api\ChangePasswordValidate;
use app\validate\api\UserAuthValidate;
use crmeb\basic\BaseController;
use crmeb\services\security\captcha\SliderCaptchaService;
use crmeb\services\wechat\MiniProgram;
use crmeb\services\SmsService;
use crmeb\services\WechatTemplateMessageService;
use Exception;
use Firebase\JWT\JWT;
use Gregwar\Captcha\CaptchaBuilder;
use Gregwar\Captcha\PhraseBuilder;
use Overtrue\Socialite\AccessToken;
use Symfony\Component\HttpFoundation\Request;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Log;
use think\facade\Queue;
use crmeb\jobs\SendSmsJob;

/**
 * Class Auth
 * @package app\controller\api
 * @author xaboy
 * @day 2020-05-06
 */
class Auth extends BaseController
{
    public function test()
    {
//        $data = [
//            'tempId' => '',
//            'id' => '',
//        ];
//        Queue::push(SendSmsJob::class,$data);
//        $status = app()->make(SystemNoticeConfigRepository::class)->getNoticeStatusByConstKey($data['tempId']);
//        if ($status['notice_sms'] == 1) {
//            SmsService::sendMessage($data);
//        }
//        if ($status['notice_wechat'] == 1) {
//            app()->make(WechatTemplateMessageService::class)->sendTemplate($data);
//        }
//        if ($status['notice_routine'] == 1) {
//            app()->make(WechatTemplateMessageService::class)->subscribeSendTemplate($data);
//        }
    }

    /**
     * @param UserRepository $repository
     * @return mixed
     * @throws DbException
     * @author xaboy
     * @day 2020/6/1
     */
    public function login(UserRepository $repository)
    {
        $account = $this->request->param('account/s');
        $auth_token = $this->request->param('auth_token/s');
        if (Cache::get('api_login_freeze_' . $account))
            return app('json')->fail('账号或密码错误次数太多，请稍后在尝试');
        if (!$account)
            return app('json')->fail('请输入账号');
        $user = $repository->accountByUser($this->request->param('account/s'));
//        if($auth_token && $user){
//            return app('json')->fail('用户已存在');
//        }
        if (!$user) $this->loginFailure($account);
        if (!password_verify($pwd = (string)$this->request->param('password/s'), $user['pwd'])) $this->loginFailure($account);
        $auth = $this->parseAuthToken($auth_token);
        if ($auth && !$user['wechat_user_id']) {
            $repository->syncBaseAuth($auth, $user);
        }
        $user = $repository->mainUser($user);
        $pid = $this->request->param('spread/d', 0);
        $repository->bindSpread($user, intval($pid));

        $tokenInfo = $repository->createToken($user);
        $repository->loginAfter($user);

        return app('json')->success($repository->returnToken($user, $tokenInfo));
    }

    /**
     * 登录尝试次数限制
     * @param $account
     * @param int $number
     * @param int $n
     * @author Qinii
     * @day 7/6/21
     */
    public function loginFailure($account, $number = 5, $n = 3)
    {
        $key = 'api_login_failuree_' . $account;
        $numb = Cache::get($key) ?? 0;
        $numb++;
        if ($numb >= $number) {
            $fail_key = 'api_login_freeze_' . $account;
            Cache::set($fail_key, 1, 15 * 60);
            throw new ValidateException('账号或密码错误次数太多，请稍后在尝试');

        } else {
            Cache::set($key, $numb, 5 * 60);

            $msg = '账号或密码错误';
            $_n = $number - $numb;
            if ($_n <= $n) {
                $msg .= ',还可尝试' . $_n . '次';
            }
            throw new ValidateException($msg);
        }
    }


    /**
     * @return mixed
     * @author xaboy
     * @day 2020/6/1
     */
    public function userInfo()
    {
        $user = $this->request->userInfo()->hidden(['label_id', 'group_id', 'pwd', 'addres', 'card_id', 'last_time', 'last_ip', 'create_time', 'mark', 'status', 'spread_uid', 'spread_time', 'real_name', 'birthday']);
        $user->append(['service', 'topService', 'total_collect_product', 'total_collect_store', 'total_coupon', 'total_visit_product', 'total_unread', 'total_recharge', 'lock_integral', 'total_integral', 'staffs','delivery']);
        $data = $user->toArray();
        $data['total_consume'] = $user['pay_price'];
        $promoter = get_extension_info($user);
        $promoter['isShow'] = false;
        if ($promoter['isPromoter']) {
            $promoter['isShow'] = true;
        } else {
            if (!in_array($promoter['promoter_type'],[1,2])) {
                $promoter['isShow'] = true;
            }
        }
        $data['promoter'] = $promoter;
        if (systemConfig('member_status'))
            $data['member_icon'] = $this->request->userInfo()->member->brokerage_icon ?? '';
        if ($data['is_svip'] == 3)
            $data['svip_endtime'] = date('Y-m-d H:i:s', strtotime("+100 year"));

        $day = date('Y-m-d', time());
        $key = 'sign_' . $user['uid'] . '_' . $day;
        $data['sign_status'] = false;
        if (Cache::get($key)) {
            $data['sign_status'] = true;
        } else {
            $nu = app()->make(UserSignRepository::class)->getSign($user->uid, $day);
            if ($nu) {
                $data['sign_status'] = true;
                Cache::set($key, true, new \DateTime($day . ' 23:59:59'));
            }
        }
        if ($data['member_level'] == 0){
            $data['member_level'] = app()->make(UserRepository::class)
                ->updateLevel($user['uid'], ['member_level' => 1], 1,false);
        }
        $data['staff_mer'] = !empty($data['staffs']) ? array_column($data['staffs'] instanceof \think\Collection ? $data['staffs']->toArray() : (array)$data['staffs'], 'mer_id') : [];
        return app('json')->success($data);
    }

    /**
     * @param UserRepository $repository
     * @return mixed
     * @author xaboy
     * @day 2020/6/1
     */
    public function logout(UserRepository $repository)
    {
        $repository->clearToken($this->request->token());
        return app('json')->success('退出登录');
    }

    /**
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     * @author xaboy
     * @day 2020-05-11
     */
    public function auth()
    {
        if (systemConfig('is_phone_login') === '1') {
            return app('json')->fail('请绑定手机号');
        }

        $oauth = OfficialAccount::instance()->application()->getOauth();
        try {
            $wechatInfo = $oauth->user()->getRaw();
        } catch (Exception $e) {
            return app('json')->fail('授权失败[001]', ['message' => $e->getMessage()]);
        }
        if (!isset($wechatInfo['nickname'])) {
            return app('json')->fail('授权失败[002]');
        }
        /** @var WechatUserRepository $make */
        $make = app()->make(WechatUserRepository::class);
        $user = $make->syncUser($wechatInfo['openid'], $wechatInfo);
        if (!$user)
            return app('json')->fail('授权失败[003]');
        /** @var UserRepository $make */
        $userRepository = app()->make(UserRepository::class);
        $user[1] = $userRepository->mainUser($user[1]);

        $pid = $this->request->param('spread/d', 0);
        $userRepository->bindSpread($user[1], intval($pid));

        $tokenInfo = $userRepository->createToken($user[1]);
        $userRepository->loginAfter($user[1]);

        return app('json')->success($userRepository->returnToken($user[1], $tokenInfo));
    }

    /**
     * @return mixed
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     * @author xaboy
     * @day 2020-05-11
     */
    public function mpAuth()
    {
        list($code, $post_cache_key) = $this->request->params([
            'code',
            'cache_key',
        ], true);

        if (systemConfig('is_phone_login') === '1') {
            return app('json')->fail('请绑定手机号');
        }

        $userInfoCong = Cache::get('eb_api_code_' . $code);
        if (!$code && !$userInfoCong)
            return app('json')->fail('授权失败,参数有误');
        if ($code && !$userInfoCong) {
            try {
                $userInfoCong = MiniProgram::getUserInfo($code);
                Cache::set('eb_api_code_' . $code, $userInfoCong, 86400);
            } catch (Exception $e) {
                return app('json')->fail('获取session_key失败，请检查您的配置！', ['line' => $e->getLine(), 'message' => $e->getMessage()]);
            }
        }

        $data = $this->request->params([
            ['spread_spid', 0],
            ['spread_code', ''],
            ['iv', ''],
            ['encryptedData', ''],
        ]);

        try {
            //解密获取用户信息
            $userInfo = MiniProgram::decryptData($userInfoCong['session_key'], $data['iv'], $data['encryptedData']);
        } catch (Exception $e) {
            if ($e->getCode() == '-41003') return app('json')->fail('获取会话密匙失败');
            throw $e;
        }
        if (!$userInfo) return app('json')->fail('openid获取失败');
        if (!isset($userInfo['openId'])) $userInfo['openId'] = $userInfoCong['openid'] ?? '';
        $userInfo['unionId'] = $userInfoCong['unionid'] ?? $userInfo['unionId'] ?? '';
        if (!$userInfo['openId']) return app('json')->fail('openid获取失败');

        /** @var WechatUserRepository $make */
        $make = app()->make(WechatUserRepository::class);
        $user = $make->syncRoutineUser($userInfo['openId'], $userInfo);
        if (!$user)
            return app('json')->fail('授权失败');
        /** @var UserRepository $make */
        $userRepository = app()->make(UserRepository::class);
        $user[1] = $userRepository->mainUser($user[1]);
        $code = intval($data['spread_code']['id'] ?? $data['spread_code']);
        //获取是否有扫码进小程序
        if ($code && ($info = app()->make(RoutineQrcodeRepository::class)->getRoutineQrcodeFindType($code))) {
            $data['spread_spid'] = $info['third_id'];
        }
        $userRepository->bindSpread($user[1], intval($data['spread_spid']));
        $tokenInfo = $userRepository->createToken($user[1]);
        $userRepository->loginAfter($user[1]);

        return app('json')->success($userRepository->returnToken($user[1], $tokenInfo));
    }

    public function getCaptcha()
    {
        // 4 位纯数字、清晰易读（品牌蓝 / 浅色底 / 无扭曲 / 极轻干扰）；缓存键与接口契约不变
        $phrase = (string) random_int(1000, 9999);
        $key = uniqid(microtime(true), true);
        Cache::set('api_captche' . $key, $phrase, 300);
        $captcha = $this->buildReadableCaptcha($phrase);
        return app('json')->success(compact('key', 'captcha'));
    }

    /**
     * 生成「一眼能看清」的验证码图片：4 位数字 + DejaVuSans-Bold + 浅色底。
     * 返回 data:image/png;base64,...（与旧版 data URI 契约一致）；字体/FreeType 缺失时退回 Gregwar 纯文字图。
     */
    protected function buildReadableCaptcha(string $phrase): string
    {
        $width = 160;
        $height = 48;
        $font = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
        if (!function_exists('imagettftext') || !is_file($font)) {
            $builder = new CaptchaBuilder($phrase);
            $builder->setIgnoreAllEffects(true);
            $builder->setMaxAngle(0);
            $builder->setMaxOffset(0);
            return $builder->inline();
        }

        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 244, 247, 252); // #F4F7FC
        imagefilledrectangle($image, 0, 0, $width, $height, $background);

        // 轻干扰：少量浅色圆点 + 一条细线，均画在文字下方，不影响辨认
        $dotColor = imagecolorallocate($image, 198, 211, 238);
        for ($i = 0; $i < 10; $i++) {
            imagefilledellipse($image, random_int(8, $width - 8), random_int(6, $height - 6), random_int(2, 4), random_int(2, 4), $dotColor);
        }
        $lineColor = imagecolorallocate($image, 213, 223, 246);
        imagesetthickness($image, 1);
        imageline($image, random_int(0, 24), random_int(8, $height - 8), $width - random_int(0, 24), random_int(8, $height - 8), $lineColor);

        // 品牌蓝 #014DC3；固定 32px 粗体无衬线，数字间距 2px
        $textColor = imagecolorallocate($image, 1, 77, 195);
        $fontSize = 32;
        $spacing = 2;
        $chars = str_split($phrase);
        $boxes = [];
        $textWidth = 0;
        foreach ($chars as $char) {
            $box = imagettfbbox($fontSize, 0, $font, $char);
            $boxes[] = $box;
            $textWidth += $box[2] - $box[0];
        }
        $textWidth += $spacing * (count($chars) - 1);

        $phraseBox = imagettfbbox($fontSize, 0, $font, $phrase);
        $top = min($phraseBox[5], $phraseBox[7]);
        $bottom = max($phraseBox[1], $phraseBox[3]);
        $baseline = (int) round(($height - ($bottom - $top)) / 2 - $top);
        $x = (int) round(($width - $textWidth) / 2);

        foreach ($chars as $i => $char) {
            // 逐字 ±1px 上下错落，自然但不影响辨认
            $jitter = ($i % 2 === 0) ? 1 : -1;
            imagettftext($image, $fontSize, 0, $x, $baseline + $jitter, $textColor, $font, $char);
            $x += ($boxes[$i][2] - $boxes[$i][0]) + $spacing;
        }

        ob_start();
        imagepng($image, null, 9);
        $png = ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,' . base64_encode($png);
    }

    protected function checkCaptcha($uni, string $code): bool
    {
        $cacheName = 'api_captche' . $uni;
        if (!Cache::has($cacheName)) return false;
        $key = Cache::get($cacheName);
        $res = strtolower($key) == strtolower($code);
        if ($res) Cache::delete($cacheName);
        return $res;
    }

    public function verify(UserAuthValidate $validate)
    {
        // D-578 去掉短信滑块验证：保留手机号校验与 sms_limit 频率限制
        $data = $this->request->params(['phone', ['type', 'login'], ['captchaType', 'blockPuzzle'], ['captchaVerification', ''], 'token']);
        $validate->sceneVerify()->check($data);
        $sms_limit_key = 'sms_limit_' . $data['phone'];
        $limit = Cache::get($sms_limit_key) ? Cache::get($sms_limit_key) : 0;
        $sms_limit = systemConfig('sms_limit');
        if ($sms_limit && $limit > $sms_limit) {
            return app('json')->fail('请求太频繁请稍后再试');
        }
        // 2026-12-12 滑块故障应急：前端已跳过滑块（滑块取图接口不可用），服务端补「每日 5 次/手机号」上限，
        // 避免永久关闭滑块后短信通道被刷。systemConfig('sms_day_limit') 未配置时回落 5；配 0 表示不限制。
        $sms_day_key = 'sms_day_limit_' . $data['phone'];
        $day_limit_config = systemConfig('sms_day_limit');
        $sms_day_limit = ($day_limit_config === null || $day_limit_config === '')
            ? 5
            : (int)$day_limit_config;
        $day_count = (int)Cache::get($sms_day_key, 0);
        if ($sms_day_limit > 0 && $day_count >= $sms_day_limit) {
            return app('json')->fail('今日验证码发送次数已达上限，请明日再试或改用密码登录/微信一键登录');
        }
        //if(!env('APP_DEBUG', false)){
        try {
            $sms_code = str_pad(random_int(1, 9999), 4, 0, STR_PAD_LEFT);
            $sms_time = systemConfig('sms_time') ? systemConfig('sms_time') : 30;
            SmsService::create()->send($data['phone'], 'VERIFICATION_CODE', ['code' => $sms_code, 'time' => $sms_time]);
        } catch (Exception $e) {
            return app('json')->fail($e->getMessage());
        }
        //}else{
        //    $sms_code =  1234;
        //    $sms_time = 5;
        //}
        $sms_key = app()->make(SmsService::class)->sendSmsKey($data['phone'], $data['type']);
        Cache::set($sms_key, $sms_code, $sms_time * 60);
        Cache::set($sms_limit_key, $limit + 1, 60);
        Cache::set($sms_day_key, $day_count + 1, 86400);
        //'短信发送成功'
        return app('json')->success('短信发送成功');
    }


    public function smsLogin(UserAuthValidate $validate, UserRepository $repository)
    {
        $data = $this->request->params(['phone', 'sms_code', 'spread', 'auth_token', ['user_type', 'h5']]);
        $validate->sceneSmslogin()->check($data);
        $sms_code = app()->make(SmsService::class)->checkSmsCode($data['phone'], $data['sms_code'], 'login');
        if (!$sms_code) return app('json')->fail('验证码不正确');
        $user = $repository->accountByUser($data['phone']);
        if (!$user) $user = $repository->getWhere(['phone' => $data['phone']]);
        $auth = $this->parseAuthToken($data['auth_token']);
        //有auth说明是绑定手机号
        if ($auth && $user && $user['wechat_user_id'] && $user['wechat_user_id'] !== $auth['id'])
            return app('json')->fail('该手机号已被绑定');
        if (!$user) $user = $repository->registr($data['phone'], null, $data['user_type']);
        if ($auth && !$user['wechat_user_id']) {
            $repository->syncBaseAuth($auth, $user);
        }
        $user = $repository->mainUser($user);
        $repository->bindSpread($user, intval($data['spread']));
        $tokenInfo = $repository->createToken($user);
        $repository->loginAfter($user);

        return app('json')->success($repository->returnToken($user, $tokenInfo));
    }

    public function changePassword(ChangePasswordValidate $validate, UserRepository $repository)
    {
        $data = $this->request->params(['phone', 'sms_code', 'pwd']);
        $validate->check($data);
        $user = $repository->accountByUser($data['phone']);
        if (!$user) return app('json')->fail('用户不存在');
        $sms_code = app()->make(SmsService::class)->checkSmsCode($data['phone'], $data['sms_code'], 'change_pwd');
        if (!$sms_code)
            return app('json')->fail('验证码不正确');
        $user->pwd = $repository->encodePassword($data['pwd']);
        $user->save();
        return app('json')->success('修改成功');
    }

    public function spread(UserRepository $userRepository)
    {
        $data = $this->request->params([
            ['spread_spid', 0],
            ['spread_code', null],
        ]);
        if (isset($data['spread_code']['id']) && ($info = app()->make(RoutineQrcodeRepository::class)->getRoutineQrcodeFindType($data['spread_code']['id']))) {
            $data['spread_spid'] = $info['third_id'];
        }
        $userRepository->bindSpread($this->request->userInfo(), intval($data['spread_spid']));
        return app('json')->success();
    }

    /**
     * 注册账号
     * @param UserAuthValidate $validate
     * @param UserRepository $repository
     * @return \think\response\Json
     * @author Qinii
     * @day 5/27/21
     */
    public function register(UserAuthValidate $validate, UserRepository $repository)
    {
        $data = $this->request->params(['phone', 'sms_code', 'spread', 'pwd', 'auth_token', ['user_type', 'h5']]);
        $validate->check($data);
        $sms_code = app()->make(SmsService::class)->checkSmsCode($data['phone'], $data['sms_code'], 'login');
        if (!$sms_code)
            return app('json')->fail('验证码不正确');
        $user = $repository->accountByUser($data['phone']);
        if ($user) return app('json')->fail('用户已存在');
        $auth = $this->parseAuthToken($data['auth_token']);
        $user = $repository->registr($data['phone'], $data['pwd'], $data['user_type']);
        if ($auth) {
            $repository->syncBaseAuth($auth, $user);
        }
        $user = $repository->mainUser($user);
        $repository->bindSpread($user, intval($data['spread']));

        $tokenInfo = $repository->createToken($user);
        $repository->loginAfter($user);

        return app('json')->success($repository->returnToken($user, $tokenInfo));
    }

    private function parseAuthToken($authToken)
    {
        $auth = Cache::get('u_try' . $authToken);
        $auth && Cache::delete('u_try' . $authToken);
        return $auth;
    }

    private function authInfo($auth, $createUser = false)
    {
        if (!in_array($auth['type'] ?? '', ['wechat', 'routine', 'apple', 'app_wechat']) || !isset($auth['auth']))
            throw new ValidateException('授权信息类型有误');
        $data = $auth['auth'];
        $code = $auth['auth']['code'] ?? '';
        $make = app()->make(WechatUserRepository::class);
        if ($auth['type'] == 'routine') {
            $userInfoConfig = $make->getUserInfoByCode($code);
            // MSD-20261214 登录修复（1.0.262 审核驳回：登录点击无响应）：
            // wx.getUserProfile 已回收/部分安卓机型不可用 → 允许仅用 wx.login 的 code 一键登录；
            // iv/encryptedData 为空时跳过解密（仅以 openid/session_key/unionid 建号）；有则仍解密补充昵称头像，失败降级不阻断。
            $msdIv = isset($data['iv']) ? (string)$data['iv'] : '';
            $msdEnc = isset($data['encryptedData']) ? (string)$data['encryptedData'] : '';
            $userInfo = [];
            if ($msdIv !== '' && $msdEnc !== '') {
                try {
                    $userInfo = $make->encryptorUserInfo($userInfoConfig, $msdIv, $msdEnc);
                } catch (\Throwable $e) {
                    $userInfo = [];
                }
            }
            $userInfo = array_merge($userInfoConfig, is_array($userInfo) ? $userInfo : []);
            $user = $make->syncRoutineUser($userInfoConfig['openid'] ?? '', $userInfo, $createUser);
            if (!$user)
                throw new ValidateException('授权失败[001]');
            return $user;
        } else if ($auth['type'] == 'wechat') {
            $wechatInfo = $make->wechantAuth($code);
            $user = $make->syncUser($wechatInfo['openid'], $wechatInfo, false, $createUser);
            if (!$user)
                throw new ValidateException('授权失败[001]');
            return $user;
        } else if ($auth['type'] === 'app_wechat') {
            $wechatInfo = $make->getOAuth($code, $data['openid']);
            $user = app()->make(WechatUserRepository::class)->syncAppUser($wechatInfo['unionid'], $wechatInfo, 'App', $createUser);
            if (!$user)
                throw new ValidateException('授权失败[001]');
            return $user;
        } else if ($auth['type'] === 'apple') {
            $identityToken = $data['userInfo']['identityToken'];
            $tks = explode('.', $identityToken);
            if (count($tks) != 3) {
                throw new ValidateException('Wrong number of segments');
            }
            list($headb64, $bodyb64, $cryptob64) = $tks;
            if (null === ($payload = JWT::jsonDecode(JWT::urlsafeB64Decode($bodyb64)))) {
                throw new ValidateException('Invalid header encoding');
            }
            if ($payload->sub != $data['openId']) {
                throw new ValidateException('授权失败[001]');
            }
            $user = app()->make(WechatUserRepository::class)->syncAppUser($data['openId'], [
                'nickName' => (string)$data['nickname'] ?: '用户' . strtoupper(substr(md5(time()), 0, 12))
            ], 'App', $createUser);
            if (!$user)
                throw new ValidateException('授权失败[002]');
            return $user;
        }
    }

    /**
     * @return \think\response\Json
     * @author Qinii
     * @day 2023/11/9
     */
    public function authLogin()
    {
        $auth = $this->request->param('auth/a');
        $users = $this->authInfo($auth, !systemConfig('is_phone_login'));
        if (!$users)
            return app('json')->fail('授权失败');
        $authInfo = $users[0];
        $userRepository = app()->make(UserRepository::class);
        $user = $users[1] ?? $userRepository->wechatUserIdBytUser($authInfo['wechat_user_id']);
        $code = (int)($auth['auth']['spread_code']['id'] ?? $auth['auth']['spread_code'] ?? '');
        //获取是否有扫码进小程序
        if ($code && ($info = app()->make(RoutineQrcodeRepository::class)->getRoutineQrcodeFindType($code))) {
            $auth['auth']['spread'] = $info['third_id'];
        }
        if (!$user) {
            $uni = uniqid(true, false) . random_int(1, 100000000);
            $key = 'U' . md5(time() . $uni);
            Cache::set('u_try' . $key, ['id' => $authInfo['wechat_user_id'], 'type' => $authInfo['user_type'], 'spread' => $auth['auth']['spread'] ?? 0], 3600);
            $wechat_phone_switch = systemConfig('wechat_phone_switch');
            return app('json')->status(201, compact('key','wechat_phone_switch'));
        }

        if ($auth['auth']['spread'] ?? 0) {
            $userRepository->bindSpread($user, (int)($auth['auth']['spread']));
        }
        $tokenInfo = $userRepository->createToken($user);
        $userRepository->loginAfter($user);

        return app('json')->status(200, $userRepository->returnToken($user, $tokenInfo));
    }

    /**
     * 查询小程序是否需要绑定手机好 以及绑定手机号的方式
     * @return \think\response\Json
     * @author Qinii
     * @day 2023/11/10'
     */
    public function mpLoginType()
    {
        $code = $this->request->param('code/s');
        if (!$code)  return app('json')->fail('请获取code参数');
        $spread = $this->request->param('spread/d',0);
        $data = app()->make(WechatUserRepository::class)->mpLoginType($code,$spread);
        return app('json')->success($data);
    }


    /**
     * App微信登陆
     * @param Request $request
     * @return mixed
     */
    public function appAuth()
    {
        $data = $this->request->params([
            ['userInfo', []],
            ['authResult', []],
        ]);

        if (systemConfig('is_phone_login') === '1') {
            return app('json')->fail('请绑定手机号');
        }

        $wechatUserRepository = app()->make(WechatUserRepository::class);

        if (!empty($data['authResult']['access_token']) && !empty($data['authResult']['openid'])) {
            try {
                $raw = $wechatUserRepository->getUserInfoBySnsAccessToken(
                    (string)$data['authResult']['access_token'],
                    (string)$data['authResult']['openid']
                );
            } catch (ValidateException $e) {
                return app('json')->fail($e->getMessage());
            } catch (\Throwable $e) {
                return app('json')->fail('微信授权校验失败');
            }
            $unionKey = (string)($raw['unionid'] ?? '');
            if ($unionKey === '') {
                return app('json')->fail('未返回 unionid，请将微信应用绑定开放平台后重试');
            }
            $userInfo = [
                'nickName' => $raw['nickname'] ?? '',
                'gender' => (int)($raw['sex'] ?? 0),
                'city' => $raw['city'] ?? '',
                'province' => $raw['province'] ?? '',
                'country' => $raw['country'] ?? '',
                'avatarUrl' => $raw['headimgurl'] ?? '',
                'openId' => $raw['openid'] ?? '',
            ];
            $user = $wechatUserRepository->syncAppUser($unionKey, $userInfo);
        } else {
            if (empty($data['userInfo']['unionId'])) {
                return app('json')->fail('授权失败');
            }
            $user = $wechatUserRepository->syncAppUser($data['userInfo']['unionId'], $data['userInfo']);
        }
        if (!$user)
            return app('json')->fail('授权失败');
        /** @var UserRepository $make */
        $userRepository = app()->make(UserRepository::class);
        $user[1] = $userRepository->mainUser($user[1]);
        $tokenInfo = $userRepository->createToken($user[1]);
        $userRepository->loginAfter($user[1]);

        return app('json')->success($userRepository->returnToken($user[1], $tokenInfo));
    }

    public function getMerCertificate($merId)
    {
        $merId = (int)$merId;
        $data = $this->request->params(['key', 'code']);
        if (!$this->checkCaptcha($data['key'], $data['code']))
            return app('json')->fail('验证码输入有误');
        // D-555 后 merchantConfig 直查 DB 返回原始字符串：兼容存量两种格式
        // （老商户 JSON 数组 / 入驻三阶段逗号分隔 URL 串），统一成 URL 数组供前端 urlList.forEach 使用
        $certificate = merchantConfig($merId, 'mer_certificate');
        if (is_string($certificate)) {
            $decoded = json_decode($certificate, true);
            $certificate = is_array($decoded) ? $decoded : preg_split('/[,\r\n]+/', $certificate);
        }
        $certificate = is_array($certificate) ? $certificate : [];
        $certificate = array_values(array_filter(array_map(function ($item) {
            return is_string($item) ? trim($item) : '';
        }, $certificate), function ($item) {
            return $item !== '';
        }));
        if (!count($certificate))
            return app('json')->fail('该商户未上传证书');
        return app('json')->success($certificate);
    }

    public function appleAuth()
    {
        $data = $this->request->params(['openId', 'nickname']);

        if (systemConfig('is_phone_login') === '1') {
            return app('json')->fail('请绑定手机号');
        }

        $user = app()->make(WechatUserRepository::class)->syncAppUser($data['openId'], [
            'nickName' => (string)$data['nickname'] ?: '用户' . strtoupper(substr(md5(time()), 0, 12))
        ], 'apple');
        if (!$user)
            return app('json')->fail('授权失败');
        /** @var UserRepository $make */
        $userRepository = app()->make(UserRepository::class);
        $user[1] = $userRepository->mainUser($user[1]);
        $tokenInfo = $userRepository->createToken($user[1]);
        $userRepository->loginAfter($user[1]);
        return app('json')->success($userRepository->returnToken($user[1], $tokenInfo));
    }

    /**
     * 注销账号
     */
    public function cancel()
    {
        $userRepository = app()->make(UserRepository::class);
        $user = $this->request->userInfo();
        $order = app()->make(StoreOrderRepository::class)->search(['uid' => $user['uid'], 'paid' => 1])->where('StoreOrder.status', 0)->count();
        $refund = app()->make(StoreRefundOrderRepository::class)->search(['uid' => $user['uid'], 'type' => 1])->count();
        $data = $this->request->params(['key']);
        $key = $data['key'];
        $flag = false;
        if ($user->now_money > 0 || $user->integral > 0 || $order > 0 || $refund > 0) {
            $flag = true;
            if (!$key) {
                $uni = uniqid(true, false) . random_int(1, 100000000);
                $key = 'L' . md5(time() . $uni);
                Cache::set('u_out' . $user['uid'], $key, 600);
                return app('json')->status(201, '该账号下有未完成业务，注销后不可恢复，您确定继续注销？', compact('key'));
            }
        }
        if ($flag && (!$key || (Cache::get('u_out' . $user['uid']) != $key))) {
            return app('json')->fail('操作超时');
        }
        $userRepository->cancel($user);
        $userRepository->clearToken($user);
        return app('json')->status(200, '注销成功');
    }

    /**
     *  通过小程序组件，获取小程序绑定手机号
     * @return \think\response\Json
     * @author Qinii
     * @day 2023/11/9
     */
    public function mpPhone()
    {
        $code = $this->request->param('code/s');
        $auth_token = $this->request->param('auth_token/s');
        $iv = $this->request->param('iv');
        $encryptedData = $this->request->param('encryptedData/s');
        $userInfoCong = Cache::get('eb_api_code_' . $code);
        if (!$code && !$userInfoCong)
            throw new ValidateException('授权失败,参数有误');
        if ($code && !$userInfoCong) {
            try {
                $userInfoCong = MiniProgram::getUserInfo($code);
                Cache::set('eb_api_code_' . $code, $userInfoCong, 86400);
            } catch (Exception $e) {
                throw new ValidateException('获取session_key失败，请检查您的配置！');
            }
        }
        $session_key = $userInfoCong['session_key'];

        $data = MiniProgram::decryptData($session_key, $iv, $encryptedData);
        $userRepository = app()->make(UserRepository::class);

        $phone = $data['purePhoneNumber'];
        $user = $userRepository->accountByUser($phone);
//        if($user && $auth_token){
//            return app('json')->fail('用户已存在');
//        }
        $auth = $this->parseAuthToken($auth_token);
        if ($user && $auth) {
            $userRepository->syncBaseAuth($auth, $user);
        } else if (!$user) {
            if (!$auth) {
                return app('json')->fail('操作超时');
            }
            $wechatUser = app()->make(WechatUserRepository::class)->get($auth['id']);
            $user = $userRepository->syncWechatUser($wechatUser, 'routine');
            $user->phone = $phone;
            $user->account = $phone;
            $user->save();
            if ($auth['spread']) {
                $userRepository->bindSpread($user,(int)$auth['spread']);
            }
        }
        $tokenInfo = $userRepository->createToken($user);
        $userRepository->loginAfter($user);
        return app('json')->success($userRepository->returnToken($user, $tokenInfo));
    }

    /**
     * @return mixed
     */
    public function ajcaptcha()
    {
        $captchaType = $this->request->param('captchaType/s', 'clickWord');
        if (!$captchaType) return app('json')->fail('请输入类型');
        return app('json')->success(aj_captcha_create($captchaType));
    }

    /**
     * 一次验证
     * @return mixed
     */
    public function ajcheck()
    {
        $token = $this->request->param('token/s', '');
        $pointJson = $this->request->param('pointJson/s', '');
        $captchaType = $this->request->param('captchaType/s', 'clickWord');
        try {
            aj_captcha_check_one($captchaType, $token, $pointJson);
            return app('json')->success();
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /**
     * 移动端创建滑块验证场景。
     */
    public function mobileAjcaptcha()
    {
        $captchaType = $this->request->param('captchaType/s', 'blockPuzzle');
        if ($captchaType !== 'blockPuzzle') {
            return app('json')->fail('不支持的验证方式');
        }

        try {
            $clientUid = trim((string)$this->request->param('clientUid/s', ''));
            return app('json')->success(
                app()->make(SliderCaptchaService::class)->createScene($clientUid)
            );
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage() ?: '验证码生成失败');
        }
    }

    /**
     * 移动端滑块一次验证。
     */
    public function mobileAjcheck()
    {
        $data = $this->request->params([
            ['token', ''],
            ['pointJson', ''],
            ['captchaType', 'blockPuzzle'],
            ['track', ''],
        ]);
        if ($data['captchaType'] !== 'blockPuzzle') {
            return app('json')->fail('不支持的验证方式');
        }

        try {
            app()->make(SliderCaptchaService::class)->check(
                (string)$data['token'],
                (string)$data['pointJson'],
                (string)$data['track']
            );
            return app('json')->success();
        } catch (\Throwable $e) {
            return app('json')->fail('验证码错误');
        }
    }

}
