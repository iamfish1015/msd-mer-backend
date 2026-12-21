<?php
// +----------------------------------------------------------------------
// | 每食达二开：P1 入驻站点账号贯通 token 服务
// | 用途：join.simadongpin.com 注册/登录后签发 token，
// |       资料提交时用它把 eb_meishida_beta_apply 绑定到 eb_user.uid。
// | 说明：token 只存 Cache（Redis），不落库；7 天有效，使用中滑动续期。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;
use think\facade\Cache;

class JoinTokenService
{
    const PREFIX = 'msd_join_token_';
    const TTL = 604800; // 7 天
    const RENEW_WINDOW = 300; // 续期节流：5 分钟内不重复写

    /**
     * 签发入驻站点 token
     * $scope：join（入驻站）/ portal（商品录入站）；同一 token 两站通用，
     *         scope 只用于记录来源与日志，不参与鉴权拦截（见 2026-12-10 M1 双站互通决定）。
     */
    public function issue(int $uid, string $phone, string $via = 'sms', string $scope = 'join', array $extra = []): array
    {
        $token = bin2hex(random_bytes(24));
        $expire = time() + self::TTL;
        Cache::set(self::PREFIX . $token, array_merge([
            'uid' => $uid,
            'phone' => $phone,
            'via' => in_array($via, ['sms', 'pwd', 'miniapp'], true) ? $via : 'sms',
            'scope' => in_array($scope, ['join', 'portal'], true) ? $scope : 'join',
            'expire' => $expire,
        ], $extra), self::TTL);

        return ['token' => $token, 'expire' => $expire];
    }

    /**
     * 校验 token；有效则滑动续期；无效/过期抛出 ValidateException
     */
    public function resolve(string $token): array
    {
        $token = trim($token);
        if ($token === '' || !preg_match('/^[a-f0-9]{48}$/', $token)) {
            throw new ValidateException('请先完成手机号注册/登录');
        }

        $data = Cache::get(self::PREFIX . $token);
        // 平台管理员（超管）token 没有手机号，只校验 uid；入驻/门户用户仍带 phone
        if (!is_array($data) || empty($data['uid'])) {
            throw new ValidateException('登录已过期，请重新登录');
        }
        $now = time();
        if ((int)($data['expire'] ?? 0) < $now) {
            Cache::delete(self::PREFIX . $token);
            throw new ValidateException('登录已过期，请重新登录');
        }
        if (self::shouldRenew((int)($data['expire'] ?? 0), $now)) {
            $data['expire'] = $now + self::TTL;
            Cache::set(self::PREFIX . $token, $data, self::TTL);
        }

        return $data + ['token' => $token];
    }

    /**
     * 是否需要续期：距离上次续期超过 RENEW_WINDOW 才写缓存
     */
    public static function shouldRenew(int $expire, int $now): bool
    {
        return ($expire - $now) < (self::TTL - self::RENEW_WINDOW);
    }

    /**
     * 退出登录：删除 token
     */
    public function destroy(string $token): void
    {
        $token = trim($token);
        if ($token !== '') {
            Cache::delete(self::PREFIX . $token);
        }
    }
}
