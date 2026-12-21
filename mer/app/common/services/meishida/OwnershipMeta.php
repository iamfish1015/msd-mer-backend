<?php
// +----------------------------------------------------------------------
// | 每食达 P0：归属/角色绑定 统一中文映射与脱敏工具（只读常量 + 纯函数）
// | 口径：后台只展示业务中文；列表不下发完整手机号/账号/信用代码。
// | 说明：不改数据库、不依赖请求上下文，可被仓储/服务/控制器复用，便于单测。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class OwnershipMeta
{
    /** 角色中文名（覆盖 role_binding / region_partner / service_provider / merchant_staff / platform_staff） */
    const ROLE_LABELS = [
        'platform' => '平台',
        'merchant' => '商户',
        'province' => '省合伙人',
        'city' => '城市合伙人',
        'district' => '区合伙人',
        'service_provider' => '服务商',
        'leader' => '团长',
        'leader_l1' => '一级团长',
        'leader_l2' => '二级团长',
        'salesman' => '分销员',
        'distributor' => '分销员',
        'merchant_staff' => '商户员工',
        'platform_staff' => '平台业务员',
    ];

    /** 角色族（用于生效绑定查询/冲突检测：同族视为同类角色） */
    const ROLE_FAMILIES = [
        'service_provider' => ['service_provider'],
        'leader' => ['leader', 'leader_l1', 'leader_l2'],
        'leader_l1' => ['leader', 'leader_l1', 'leader_l2'],
        'leader_l2' => ['leader', 'leader_l1', 'leader_l2'],
        'salesman' => ['salesman', 'distributor'],
        'distributor' => ['salesman', 'distributor'],
        'province' => ['province'],
        'city' => ['city'],
    ];

    /** 角色绑定后台入口允许写入的角色（P0：服务商/团长/分销员；省/市合伙人走「区域合伙人」页） */
    const ADMIN_BINDABLE_ROLES = ['service_provider', 'leader', 'leader_l1', 'leader_l2', 'salesman'];

    /** 归属类型中文名 */
    const OWNER_TYPE_LABELS = [
        'province' => '省合伙人',
        'city' => '城市合伙人',
        'service_provider' => '服务商',
        'platform' => '平台直营',
    ];

    /** 商户归属来源中文名（写入口只由服务端产生） */
    const OWNER_SOURCE_LABELS = [
        'admin' => '管理员写入',
        'transfer' => '归属转移',
        'service_provider_extend' => '服务商拓展申请',
        'apply' => '申请通过',
        'import' => '批量导入',
        'migrate' => '历史迁移',
        'system' => '系统写入',
        'region_invite' => '区域邀请',
    ];

    /** 角色绑定来源中文名 */
    const BINDING_SOURCE_LABELS = [
        'manual' => '手动绑定',
        'admin' => '管理员写入',
        'migrate' => '历史迁移',
        'apply' => '入驻申请通过',
        'invite' => '邀请绑定',
        'transfer' => '归属转移',
        'leader_l1' => '团长申请通过',
        'region_invite' => '区域邀请',
        'import' => '批量导入',
        'system' => '系统写入',
    ];

    const OTHER_TEXT = '其他';

    public static function roleName(string $roleKey): string
    {
        $roleKey = trim($roleKey);
        return $roleKey !== '' ? (self::ROLE_LABELS[$roleKey] ?? $roleKey) : '';
    }

    public static function ownerTypeName(string $ownerType): string
    {
        return self::OWNER_TYPE_LABELS[$ownerType] ?? $ownerType;
    }

    public static function ownerSourceText(string $source): string
    {
        $source = trim($source);
        if ($source === '') return self::OTHER_TEXT;
        return self::OWNER_SOURCE_LABELS[$source] ?? self::OTHER_TEXT;
    }

    public static function bindingSourceText(string $source): string
    {
        $source = trim($source);
        if ($source === '') return self::OTHER_TEXT;
        return self::BINDING_SOURCE_LABELS[$source] ?? self::OTHER_TEXT;
    }

    /** 商户员工角色（merchant_staff.role：1=商户管理员/主账号，2=商户员工） */
    public static function staffRoleName(int $role): string
    {
        return $role === 1 ? '商户管理员' : '商户员工';
    }

    /** 用户展示名：真实姓名 > 昵称 > 脱敏账号 > 用户#uid（不返回完整账号） */
    public static function displayName(int $uid, string $realName = '', string $nickname = '', string $account = ''): string
    {
        $realName = trim($realName);
        if ($realName !== '') return $realName;
        $nickname = trim($nickname);
        if ($nickname !== '') return $nickname;
        $masked = self::maskAccount($account);
        if ($masked !== '') return $masked;
        return '用户#' . $uid;
    }

    /** 归属人/收益人展示："姓名（UID 123）"（不拼手机号，避免 PII 进入 message/日志） */
    public static function userLabel(int $uid, string $realName = '', string $nickname = ''): string
    {
        if ($uid <= 0) return '平台直营';
        $name = trim($realName) !== '' ? trim($realName) : trim($nickname);
        if ($name === '') $name = '用户#' . $uid;
        return $name . '（UID ' . $uid . '）';
    }

    /** 手机号脱敏：138****8000；非标准长度按中段掩码 */
    public static function maskPhone($value): string
    {
        $value = trim((string)$value);
        if ($value === '') return '';
        $digits = preg_replace('/\D+/', '', $value);
        if (strlen($digits) === 11) {
            return substr($digits, 0, 3) . '****' . substr($digits, -4);
        }
        if (strlen($digits) > 11) {
            $tail = substr($digits, -11);
            return substr($tail, 0, 3) . '****' . substr($tail, -4);
        }
        $len = mb_strlen($value);
        if ($len >= 7) return mb_substr($value, 0, 3) . '****' . mb_substr($value, -2);
        if ($len >= 2) return mb_substr($value, 0, 1) . '***';
        return '***';
    }

    /** 账号脱敏：11 位手机号→同手机号掩码；邮箱→首 2 + *** + 域名；其它→首 2 + *** + 末 1 */
    public static function maskAccount($value): string
    {
        $value = trim((string)$value);
        if ($value === '') return '';
        $digits = preg_replace('/\D+/', '', $value);
        if (strlen($digits) === 11 && strlen($value) === 11) {
            return substr($digits, 0, 3) . '****' . substr($digits, -4);
        }
        $at = mb_strpos($value, '@');
        if ($at !== false) {
            $head = mb_substr($value, 0, $at);
            $tail = mb_substr($value, $at);
            $head = mb_strlen($head) <= 2 ? mb_substr($head, 0, 1) . '***' : mb_substr($head, 0, 2) . '***';
            return $head . $tail;
        }
        $len = mb_strlen($value);
        if ($len <= 2) return '***';
        if ($len <= 5) return mb_substr($value, 0, 1) . '***';
        return mb_substr($value, 0, 2) . '***' . mb_substr($value, -1);
    }

    /** 统一社会信用代码脱敏：9145****XXXX（保留前 4 后 4） */
    public static function maskCreditCode($value): string
    {
        $value = strtoupper(trim((string)$value));
        if ($value === '') return '';
        $len = mb_strlen($value);
        if ($len >= 9) return mb_substr($value, 0, 4) . '****' . mb_substr($value, -4);
        if ($len >= 5) return mb_substr($value, 0, 2) . '****' . mb_substr($value, -2);
        return mb_substr($value, 0, 1) . '****';
    }
}
