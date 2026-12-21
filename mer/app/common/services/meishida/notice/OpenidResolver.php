<?php
// +----------------------------------------------------------------------
// | 每食达二开：小程序 openid 统一解析（1.0.269 · 订阅消息真打通）
// | 唯一路径：eb_user.wechat_user_id → eb_wechat_user.routine_openid
// | 说明：
// |   1) 生产 44/44 已绑定微信的用户 routine_openid 均非空；skip_no_openid 的真实原因是
// |      账号未绑定微信（user_type=h5、wechat_user_id=0，多为 PC/H5 入驻站注册后在小程序用
// |      账号密码登录），不是取数路径写错；本类把原因结构化，便于运营/日志定位。
// |   2) 不做跨账号兜底（不按手机号/主账号猜 openid），避免把审核/订单信息发给他人。
// |   3) 只返回 openid 给发送方；diagnose() 与日志 payload 绝不含 openid/手机号明文。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\notice;

use think\facade\Db;

class OpenidResolver
{
    const REASON_OK = 'ok';
    const REASON_INVALID_UID = 'invalid_uid';
    const REASON_USER_NOT_FOUND = 'user_not_found';
    const REASON_NO_WECHAT_BINDING = 'no_wechat_binding';
    const REASON_NO_WECHAT_USER_ROW = 'no_wechat_user_row';
    const REASON_NO_ROUTINE_OPENID = 'no_routine_openid';
    const REASON_LOOKUP_ERROR = 'lookup_error';

    /**
     * 解析用户的小程序 openid。
     * @return array{ok:bool,openid:string,reason:string,user_type:string,has_binding:bool,wechat_user_id:int}
     */
    public function resolve(int $uid): array
    {
        $out = [
            'ok' => false,
            'openid' => '',
            'reason' => self::REASON_INVALID_UID,
            'user_type' => '',
            'has_binding' => false,
            'wechat_user_id' => 0,
        ];
        if ($uid <= 0) return $out;

        try {
            $user = Db::name('user')->where('uid', $uid)->field('uid,wechat_user_id,user_type')->find();
        } catch (\Throwable $e) {
            $out['reason'] = self::REASON_LOOKUP_ERROR;
            return $out;
        }
        if (!$user) {
            $out['reason'] = self::REASON_USER_NOT_FOUND;
            return $out;
        }
        $out['user_type'] = (string)($user['user_type'] ?? '');
        $wid = (int)($user['wechat_user_id'] ?? 0);
        $out['wechat_user_id'] = $wid;
        if ($wid <= 0) {
            $out['reason'] = self::REASON_NO_WECHAT_BINDING;
            return $out;
        }
        $out['has_binding'] = true;

        try {
            $wx = Db::name('wechat_user')->where('wechat_user_id', $wid)->field('wechat_user_id,routine_openid')->find();
        } catch (\Throwable $e) {
            $out['reason'] = self::REASON_LOOKUP_ERROR;
            return $out;
        }
        if (!$wx) {
            $out['reason'] = self::REASON_NO_WECHAT_USER_ROW;
            return $out;
        }
        $openid = trim((string)($wx['routine_openid'] ?? ''));
        if ($openid === '') {
            $out['reason'] = self::REASON_NO_ROUTINE_OPENID;
            return $out;
        }
        $out['ok'] = true;
        $out['openid'] = $openid;
        $out['reason'] = self::REASON_OK;
        return $out;
    }

    /** 仅取 openid；不可用返回空串 */
    public function openid(int $uid): string
    {
        $r = $this->resolve($uid);
        return $r['ok'] ? $r['openid'] : '';
    }

    /**
     * 诊断信息（可安全落日志/报告）：不含 openid、手机号。
     * @return array{ok:bool,reason:string,user_type:string,has_binding:bool}
     */
    public function diagnose(int $uid): array
    {
        $r = $this->resolve($uid);
        return [
            'ok' => $r['ok'],
            'reason' => $r['reason'],
            'user_type' => $r['user_type'],
            'has_binding' => $r['has_binding'],
        ];
    }

    /** 原因 → 可读中文（用于错误/备注，不含敏感信息） */
    public static function reasonText(string $reason): string
    {
        $map = [
            self::REASON_OK => '正常',
            self::REASON_INVALID_UID => 'uid 无效',
            self::REASON_USER_NOT_FOUND => '用户不存在',
            self::REASON_NO_WECHAT_BINDING => '账号未绑定微信（无 wechat_user_id）',
            self::REASON_NO_WECHAT_USER_ROW => '微信用户记录缺失',
            self::REASON_NO_ROUTINE_OPENID => '微信用户无小程序 openid',
            self::REASON_LOOKUP_ERROR => 'openid 查询异常',
        ];
        return $map[$reason] ?? '未知原因';
    }
}
