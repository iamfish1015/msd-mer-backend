<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户身份打通 —— 统一身份解析与 PC 会话签发
// +----------------------------------------------------------------------
// | 一句话：手机号/密码/微信扫码 → 解析出同一个 eb_user.uid → 查商户归属 → 签发 PC 后台 token。
// |
// | 关键设计（为什么这样落地）：
// |   1) PC 侧 token 内核（CoreAuthTokenService）与 MerchantTokenMiddleware 是加密保护代码，
// |      只认 merchant_admin 行（adminInfo()/merId()）。所以「统一身份」不是绕开 admin 表，
// |      而是让每个 (uid,mer_id) 都有且只有 1 行 merchant_admin —— 身份锚是 uid，会话主体仍是 admin 行。
// |   2) 员工首次登 PC 若还没有 admin 行 → ensureAdminRow() 自愈补建（level=1，员工）。
// |   3) 一人多店：登录后不猜，签发「选店票」（5 分钟一次性），选店后再签正式 token；
// |      选店票里带候选 mer_id 白名单，前端传别的 mer_id 一律拒绝（防越权串店）。
// |   4) 微信扫码：PC 出一次性 challenge（60s），小程序确认时把 uid 绑到 challenge，
// |      PC 轮询取回 uid → 走与验证码完全相同的第 3 步。确认页必须显示店名（防钓鱼）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class MerchantIdentityService
{
    /** 选店票：msd_m5_sel_<ticket> */
    public const TICKET_PREFIX = 'msd_m5_sel_';
    public const TICKET_TTL = 300;
    /** 扫码 challenge：msd_m5_qr_<key> */
    public const QR_PREFIX = 'msd_m5_qr_';
    public const QR_TTL = 60;

    public const LEVEL_OWNER = 0;   // PC 后台 level=0：店主（全权）
    public const LEVEL_STAFF = 1;   // PC 后台 level=1：员工（按权限码裁剪）

    /** @var MerchantUidBindService */
    private $bind;

    public function __construct(MerchantUidBindService $bind)
    {
        $this->bind = $bind;
    }

    // =================================================================
    // 1) 解析：手机号 → uid；uid → 可进入的店铺
    // =================================================================

    /**
     * 手机号 → eb_user.uid（0=该手机号还没注册过 C 端账号 = 还没入驻）
     * 注意：不建号！商户身份不能靠"登录时自动注册"产生。
     */
    public function uidByPhone(string $phone): int
    {
        $phone = trim($phone);
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
            throw new ValidateException('请输入正确的手机号');
        }
        $uid = (int)Db::name('user')->where('phone', $phone)->order('uid')->value('uid');
        if ($uid > 0) {
            $status = (int)Db::name('user')->where('uid', $uid)->value('status');
            if ($status !== 1) {
                throw new ValidateException('该账号已停用，请联系平台');
            }
        }
        return $uid;
    }

    /**
     * 该 uid 能进哪些店（含员工身份）；无归属 → 空数组。
     * 会顺手自愈「有 staff 归属但缺 admin 行」的历史数据（员工首次登 PC）。
     *
     * @return array<int,array{mer_id:int,mer_name:string,level:int,role:string,role_key:string,is_owner:int,staff_id:int,account:string}>
     */
    public function shopsOfUid(int $uid): array
    {
        if ($uid <= 0) {
            return [];
        }
        $staffRows = Db::name('meishida_merchant_staff')
            ->where('uid', $uid)->where('is_del', 0)->order('id')->select()->toArray();
        if (!$staffRows) {
            return [];
        }

        $shops = [];
        foreach ($staffRows as $s) {
            $merId = (int)$s['mer_id'];
            $mer = Db::name('merchant')->where('mer_id', $merId)->find();
            if (!$mer || (int)$mer['is_del'] !== 0) {
                continue;
            }

            // 是否店主：is_owner=1 > role_key='owner' > role=1（三级回落，兼容 P0 未部署时的老数据）
            $isOwner = 0;
            if ((int)($s['is_owner'] ?? 0) === 1) {
                $isOwner = 1;
            } elseif (($s['role_key'] ?? '') === 'owner') {
                $isOwner = 1;
            } elseif ((int)$s['role'] === 1) {
                $isOwner = 1;
            }
            $level = $isOwner ? self::LEVEL_OWNER : self::LEVEL_STAFF;

            // 自愈：缺 admin 行就补（不写权限、只补会话主体）
            try {
                $admin = $this->bind->ensureAdminRow($merId, $uid, $level, [
                    'real_name' => (string)($mer['mer_name'] ?? '店主'),
                ]);
            } catch (\Throwable $e) {
                Log::warning('[v59.identity] ensureAdminRow failed', [
                    'mer_id' => $merId, 'uid' => $uid, 'msg' => $e->getMessage(),
                ]);
                $admin = ['merchant_admin_id' => 0, 'account' => ''];
            }
            if ((int)($admin['merchant_admin_id'] ?? 0) <= 0) {
                continue;
            }
            if ((int)($admin['status'] ?? 1) !== 1) {
                // 被平台停用的 PC 账号不出现候选里（避免"能选进不去"）
                continue;
            }

            $shops[] = [
                'mer_id'    => $merId,
                'mer_name'  => (string)($mer['mer_name'] ?? ''),
                'level'     => $level,
                'role'      => $isOwner ? 'owner' : 'staff',
                'role_key'  => (string)($s['role_key'] ?? ($isOwner ? 'owner' : '')),
                'is_owner'  => $isOwner,
                'staff_id'  => (int)$s['id'],
                'account'   => (string)($admin['account'] ?? ''),
            ];
        }
        return $shops;
    }

    // =================================================================
    // 2) 签发：单店直接签；多店先给「选店票」
    // =================================================================

    /**
     * 登录收口：解析出 uid 后统一走这里。
     *
     * @param int    $uid
     * @param int    $merId 0=未指定（单店自动进，多店返回选店票）
     * @param string $via   sms|pwd|qr|legacy_pwd
     * @return array{need_select:bool,shops:array,ticket?:string,token?:string,exp?:int,admin?:array,merchant?:array,uid:int,via:string}
     */
    public function loginByUid(int $uid, int $merId = 0, string $via = 'sms'): array
    {
        $shops = $this->shopsOfUid($uid);
        if (!$shops) {
            throw new ValidateException('这个手机号还不是商户：请先用同一手机号提交入驻申请，审核通过后即可用它在电脑端登录');
        }

        if ($merId <= 0) {
            if (count($shops) === 1) {
                $merId = (int)$shops[0]['mer_id'];
            } else {
                // 一人多店：不猜，给选店票
                $ticket = $this->issueShopTicket($uid, array_column($shops, 'mer_id'), $via);
                return [
                    'need_select' => true,
                    'shops'       => $shops,
                    'ticket'      => $ticket,
                    'uid'         => $uid,
                    'via'         => $via,
                ];
            }
        }

        // 指定/唯一店铺：必须在候选白名单里（防越权串店）
        $hit = null;
        foreach ($shops as $s) {
            if ((int)$s['mer_id'] === $merId) {
                $hit = $s;
                break;
            }
        }
        if (!$hit) {
            throw new ValidateException('该账号无权进入这家店铺');
        }

        return array_merge(['need_select' => false, 'shops' => $shops, 'uid' => $uid, 'via' => $via],
            $this->issueTokenFor($uid, $hit, $via));
    }

    /**
     * 为 (uid, 店) 签发 PC 后台 token（与旧 /mer/login 完全同一种 token，前端/中间件无感）
     */
    public function issueTokenFor(int $uid, array $shop, string $via = 'sms'): array
    {
        $merId = (int)$shop['mer_id'];
        $level = (int)$shop['level'];

        $admin = Db::name('merchant_admin')
            ->where('mer_id', $merId)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$admin) {
            $admin = $this->bind->ensureAdminRow($merId, $uid, $level, []);
        }
        $adminId = (int)($admin['merchant_admin_id'] ?? 0);
        if ($adminId <= 0) {
            throw new ValidateException('商户 PC 账号不存在，请联系平台');
        }
        if ((int)($admin['status'] ?? 1) !== 1) {
            throw new ValidateException('账号已关闭，请联系平台');
        }

        $merchant = Db::name('merchant')->where('mer_id', $merId)->find();
        if (!$merchant || (int)$merchant['is_del'] !== 0) {
            throw new ValidateException('商户不存在');
        }
        if ((int)$merchant['status'] !== 1) {
            throw new ValidateException('商户已被锁定');
        }

        // 与 MerchantAdminRepository::login() 的登录后置动作保持一致（last_time/login_count/last_ip）
        Db::name('merchant_admin')->where('merchant_admin_id', $adminId)->update([
            'last_time'   => date('Y-m-d H:i:s'),
            'last_ip'     => mb_substr((string)(app('request')->ip() ?: '0.0.0.0'), 0, 16),
            'login_count' => Db::raw('login_count+1'),
        ]);

        /** @var \app\common\model\system\merchant\MerchantAdmin $model */
        $model = \app\common\model\system\merchant\MerchantAdmin::getInstance()
            ->where('merchant_admin_id', $adminId)->find();
        if (!$model) {
            throw new ValidateException('商户 PC 账号加载失败');
        }

        $tokenInfo = app()->make(\app\common\repositories\system\merchant\MerchantAdminRepository::class)
            ->createToken($model);

        Log::info('[v59.identity] pc token issued', [
            'mer_id' => $merId, 'uid' => $uid, 'admin_id' => $adminId,
            'level' => $level, 'via' => $via,
        ]);

        return [
            'token'    => (string)($tokenInfo['token'] ?? ''),
            'exp'      => (int)($tokenInfo['out'] ?? 0),
            'admin_id' => $adminId,
            'uid'      => $uid,
            'via'      => $via,
            'admin'    => [
                'merchant_admin_id' => $adminId,
                'mer_id'            => $merId,
                'level'             => (int)($admin['level'] ?? $level),
                'real_name'         => (string)($admin['real_name'] ?? ''),
                'account'           => (string)($admin['account'] ?? ''),
            ],
            'merchant' => [
                'mer_id'   => $merId,
                'mer_name' => (string)($merchant['mer_name'] ?? ''),
            ],
        ];
    }

    // =================================================================
    // 3) 一人多店：选店票（5 分钟一次性，带候选白名单）
    // =================================================================

    public function issueShopTicket(int $uid, array $merIds, string $via = 'sms'): string
    {
        $ticket = bin2hex(random_bytes(16));
        Cache::set(self::TICKET_PREFIX . $ticket, [
            'uid'    => $uid,
            'mer_ids'=> array_values(array_map('intval', $merIds)),
            'via'    => $via,
            'expire' => time() + self::TICKET_TTL,
        ], self::TICKET_TTL);
        return $ticket;
    }

    /**
     * 用选店票换 token。票用一次即销毁；mer_id 必须在票的白名单内。
     */
    public function selectShopByTicket(string $ticket, int $merId): array
    {
        $ticket = trim($ticket);
        if (!preg_match('/^[a-f0-9]{32}$/', $ticket)) {
            throw new ValidateException('选店凭证无效，请重新登录');
        }
        $key = self::TICKET_PREFIX . $ticket;
        $data = Cache::get($key);
        if (!is_array($data) || empty($data['uid'])) {
            throw new ValidateException('选店凭证已过期，请重新登录');
        }
        if ((int)($data['expire'] ?? 0) < time()) {
            Cache::delete($key);
            throw new ValidateException('选店凭证已过期，请重新登录');
        }
        $allowed = array_map('intval', (array)($data['mer_ids'] ?? []));
        if (!in_array($merId, $allowed, true)) {
            // 越权：绝不按前端传的 mer_id 放行
            throw new ValidateException('该账号无权进入这家店铺');
        }

        $shops = $this->shopsOfUid((int)$data['uid']);
        $hit = null;
        foreach ($shops as $s) {
            if ((int)$s['mer_id'] === $merId) {
                $hit = $s;
                break;
            }
        }
        if (!$hit) {
            throw new ValidateException('该账号无权进入这家店铺');
        }

        Cache::delete($key); // 一次性
        return array_merge(['need_select' => false, 'shops' => $shops, 'uid' => (int)$data['uid'], 'via' => (string)($data['via'] ?? 'sms')],
            $this->issueTokenFor((int)$data['uid'], $hit, (string)($data['via'] ?? 'sms')));
    }

    // =================================================================
    // 4) 微信扫码登录（PC 出码；小程序确认；PC 轮询）
    // =================================================================

    /** PC：生成一次性 challenge（60 秒） */
    public function createQrChallenge(): array
    {
        $key = bin2hex(random_bytes(16));
        Cache::set(self::QR_PREFIX . $key, [
            'state'   => 'pending',
            'ip'      => (string)(app('request')->ip() ?: ''),
            'ua_hash' => substr(md5((string)app('request')->header('user-agent', '')), 0, 16),
            'expire'  => time() + self::QR_TTL,
        ], self::QR_TTL);

        return [
            'key'      => $key,
            'expire'   => time() + self::QR_TTL,
            'ttl'      => self::QR_TTL,
            // 小程序码内容：另一条线用这个参数生成小程序码（scene=v59qr:<key>）
            'scene'    => 'v59qr:' . $key,
        ];
    }

    /**
     * 小程序：确认登录（必须在 MPI 端已登录，uid 来自小程序身份，不信任前端传的 uid）
     * 确认页要展示店名（防"帮我扫个码"钓鱼）：先用 shopsOfUid 取候选返回给小程序渲染。
     */
    public function confirmQr(string $key, int $uid, int $merId = 0): array
    {
        $key = trim($key);
        if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
            throw new ValidateException('二维码无效');
        }
        $cacheKey = self::QR_PREFIX . $key;
        $data = Cache::get($cacheKey);
        if (!is_array($data)) {
            throw new ValidateException('二维码已过期，请在电脑上刷新后重新扫码');
        }
        if ((string)($data['state'] ?? '') !== 'pending') {
            throw new ValidateException('该二维码已被使用，请刷新');
        }
        if ((int)($data['expire'] ?? 0) < time()) {
            Cache::delete($cacheKey);
            throw new ValidateException('二维码已过期，请在电脑上刷新后重新扫码');
        }

        $shops = $this->shopsOfUid($uid);
        if (!$shops) {
            throw new ValidateException('该微信号还不是商户，请先用同一身份完成入驻');
        }
        if ($merId <= 0) {
            if (count($shops) > 1) {
                // 需要商户在小程序里选店后再确认（返回候选，前端弹选择）
                return ['need_select' => true, 'shops' => $shops, 'key' => $key];
            }
            $merId = (int)$shops[0]['mer_id'];
        }
        $hit = null;
        foreach ($shops as $s) {
            if ((int)$s['mer_id'] === $merId) {
                $hit = $s;
                break;
            }
        }
        if (!$hit) {
            throw new ValidateException('该账号无权进入这家店铺');
        }

        // 只存 uid + mer_id；正式 token 由 PC 轮询后签发（避免小程序侧拿到 PC token）
        Cache::set($cacheKey, array_merge($data, [
            'state'   => 'confirmed',
            'uid'     => $uid,
            'mer_id'  => $merId,
            'mer_name'=> (string)$hit['mer_name'],
            'confirm_at' => time(),
        ]), max(5, (int)($data['expire'] ?? time()) - time()));

        return ['need_select' => false, 'key' => $key, 'mer_id' => $merId, 'mer_name' => (string)$hit['mer_name']];
    }

    /** PC：轮询 challenge 状态 */
    public function pollQr(string $key): array
    {
        $key = trim($key);
        if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
            throw new ValidateException('二维码无效');
        }
        $cacheKey = self::QR_PREFIX . $key;
        $data = Cache::get($cacheKey);
        if (!is_array($data)) {
            return ['state' => 'expired'];
        }
        if ((int)($data['expire'] ?? 0) < time()) {
            Cache::delete($cacheKey);
            return ['state' => 'expired'];
        }
        if ((string)($data['state'] ?? '') !== 'confirmed') {
            return ['state' => 'pending', 'ttl' => (int)($data['expire'] ?? 0) - time()];
        }

        $uid = (int)($data['uid'] ?? 0);
        $merId = (int)($data['mer_id'] ?? 0);
        Cache::delete($cacheKey); // 一次性，先删再签，防重放
        if ($uid <= 0 || $merId <= 0) {
            return ['state' => 'expired'];
        }

        $shops = $this->shopsOfUid($uid);
        $hit = null;
        foreach ($shops as $s) {
            if ((int)$s['mer_id'] === $merId) {
                $hit = $s;
                break;
            }
        }
        if (!$hit) {
            throw new ValidateException('该账号无权进入这家店铺');
        }

        return array_merge(['state' => 'confirmed'], $this->issueTokenFor($uid, $hit, 'qr'));
    }
}
