<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 平台侧权限码引擎（5 码，fail-closed）
// | 状态：**未部署**
// | 码表（见 03-权限码.md）：
// |   courier.view     看配送员
// |   courier.manage   建/改/停用/绑微信/排班/派单
// |   courier.approve  审批商户自建配送员（高敏，写审计）
// |   warehouse.view   看仓管
// |   warehouse.manage 建/改/停用/排班
// | 判定顺序（与 V5.6 V5PermService 同一套 7 步思路，简化为 4 步）：
// |   ① level=0 超管 → 全过（含 approve）
// |   ② 码不在 CATALOG → 拒（不异常放行）
// |   ③ eb_meishida_v5_admin 有个人快照 → 用快照
// |   ④ 否则用 role_key 默认集；表不存在时按 level>0 → ops（最小集，收紧不是缺陷）
// | 注意：本类只判「码」；菜单节点鉴权仍由 AdminAuthMiddleware 的 _form 负责（双闸）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use think\facade\Cache;
use think\facade\Db;

class OpsStaffPerm
{
    /** @var array<string,string> 码 => 中文名（403 文案只用中文名，绝不显示码值） */
    const CATALOG = [
        'courier.view'    => '查看配送员',
        'courier.manage'  => '管理配送员（新增/编辑/停用/绑微信/排班/派单）',
        'courier.approve' => '审批商户自建配送员',
        'warehouse.view'  => '查看仓管（仓配操作员）',
        'warehouse.manage' => '管理仓管（新增/编辑/停用/排班）',
    ];

    /** @var array<string,array> 角色默认码集（与 eb_meishida_v5_role.perms_json 对齐；缺表时用这里） */
    const ROLE_DEFAULTS = [
        'super'     => ['__ALL__'],
        'ops'       => ['courier.view', 'warehouse.view'],
        'ops_mgr'   => ['courier.view', 'courier.manage', 'courier.approve', 'warehouse.view', 'warehouse.manage'],
        'cs'        => [],
        'finance'   => [],
        'viewer'    => ['courier.view', 'warehouse.view'],
    ];

    /** 高敏码：即使有码，也要写操作日志（审批是不可逆动作） */
    const SENSITIVE = ['courier.approve'];

    public static function nameOf(string $code): string
    {
        return self::CATALOG[$code] ?? $code;
    }

    /** 码是否合法（路由守卫用；未登记码一律拒） */
    public static function exists(string $code): bool
    {
        return isset(self::CATALOG[$code]);
    }

    /**
     * 是否拥有某码
     * @param array $ctx 平台身份：admin_id / level / roles / role_key(可选)
     */
    public function can(array $ctx, string $code): bool
    {
        // ① 超管（level=0）全过
        if ((int)($ctx['level'] ?? 1) === 0) {
            return true;
        }
        // ② 非法码拒
        if (!self::exists($code)) {
            return false;
        }
        // ③ 个人快照优先
        $codes = $this->codesOf($ctx);
        if (in_array('__ALL__', $codes, true)) {
            return true;
        }
        return in_array($code, $codes, true);
    }

    /** 当前身份的码集（前端 me 接口也用这个出口，避免两处口径） */
    public function codesOf(array $ctx): array
    {
        $adminId = (int)($ctx['admin_id'] ?? 0);
        if ($adminId <= 0) {
            return [];
        }
        $cacheKey = 'msd_v59_ops_codes_' . $adminId;
        try {
            $hit = Cache::get($cacheKey);
            if (is_array($hit)) {
                return $hit;
            }
        } catch (\Throwable $e) {
            // 缓存不可用不影响判定
        }

        $codes = $this->loadCodes($adminId, $ctx);
        try {
            Cache::set($cacheKey, $codes, 60);
        } catch (\Throwable $e) {
            // ignore
        }
        return $codes;
    }

    /**
     * 取码：优先 eb_meishida_v5_admin.perms_json → 角色表 perms_json → ROLE_DEFAULTS
     * 任何一步异常都回落「最小集」，绝不异常放行。
     */
    private function loadCodes(int $adminId, array $ctx): array
    {
        $roleKey = (string)($ctx['role_key'] ?? '');

        // ① 个人快照
        try {
            $row = Db::name('meishida_v5_admin')->where('admin_id', $adminId)->find();
            if (is_array($row) && !empty($row['perms_json'])) {
                $json = json_decode((string)$row['perms_json'], true);
                if (is_array($json)) {
                    return array_values(array_filter($json, 'is_string'));
                }
            }
            if (is_array($row) && !empty($row['role_key'])) {
                $roleKey = (string)$row['role_key'];
            }
        } catch (\Throwable $e) {
            // 表不存在（V5.6 DDL 未部署）→ 走 ③
        }

        // ② 角色表
        if ($roleKey === '') {
            $roleKey = $this->guessRoleKey($ctx);
        }
        try {
            $perms = Db::name('meishida_v5_role')->where('role_key', $roleKey)->value('perms_json');
            if (is_string($perms) && $perms !== '') {
                $json = json_decode($perms, true);
                if (is_array($json)) {
                    return array_values(array_filter($json, 'is_string'));
                }
            }
        } catch (\Throwable $e) {
            // ignore
        }

        // ③ 常量默认集
        return self::ROLE_DEFAULTS[$roleKey] ?? [];
    }

    /** 旧 CRMEB roles 字段 → V5 role_key 的**保守**猜测（只用于缺表时的最小授权） */
    private function guessRoleKey(array $ctx): string
    {
        $roles = (string)($ctx['roles'] ?? '');
        $level = (int)($ctx['level'] ?? 1);
        if ($level === 0) {
            return 'super';
        }
        if ($roles !== '' && strpos(',' . $roles . ',', ',22,') !== false) {
            return 'ops_mgr';
        }
        if ($roles !== '' && strpos(',' . $roles . ',', ',21,') !== false) {
            return 'ops';
        }
        return 'ops';
    }
}
