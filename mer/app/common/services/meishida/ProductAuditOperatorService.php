<?php
// +----------------------------------------------------------------------
// | 每食达二开：商品审核人记录 + 审核结果通知（2026-12-21 老板拍板 · 默认口径）
// +----------------------------------------------------------------------
// | 老板原话：「比如通过了，是谁审核的，比如平台超管或运营，那么就要下发对应消息和发送人」
// | 默认口径（已定）：
// |   1) 审核结果通知只发「商户主账号 owner」（meishida_merchant_staff.role=1，is_del=0），不发普通员工；
// |   2) 渠道：站内信必发；微信订阅消息在商户授权过的情况下也发（事件字典 channels.subscribe=1，
// |      subscribe_key=merchant_audit，走现有 NoticeDispatchService / SubscribeChannelAdapter）；
// |   3) 历史 255 件已通过 = 「历史数据·无记录」，不补录（audit_admin_id/audit_admin_name 为 NULL）。
// | 三件事：
// |   A) 审核人落库：eb_meishida_product_ext.audit_admin_id / audit_admin_name（随 audit_status/audit_time 同事务写）；
// |   B) 审核结果通知：新事件 product.audit.approved / product.audit.rejected，
// |      正文含「审核人：姓名（角色）· 时间」；新事件未注册/停用/总开关关 → 回退旧事件
// |      product.approved / product.rejected（旧链 100% 不变），再回退调用方直写站内信；
// |   C) 接口返回：V6ProductService::formatRow 补 audit_admin_id / audit_admin_name（null=历史数据）。
// | 角色文案：eb_system_admin.level=0 → 「平台超管」；其余取 eb_system_role.role_name，取不到 → 「平台运营」。
// | 铁律：
// |   1) 本类任何异常都内部吞掉（通知绝不阻断审核主流程）；
// |   2) 不新增权限码、不改审核判定逻辑、不动上下架口径；
// |   3) 不落任何敏感信息（手机号/证件号/令牌）；姓名只取 real_name，空则退账号名。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;
use think\facade\Log;

class ProductAuditOperatorService
{
    /** 审核结果事件（本次新增；正文含审核人） */
    const EVENT_APPROVED = 'product.audit.approved';
    const EVENT_REJECTED = 'product.audit.rejected';

    /** 旧事件（保持兼容：新事件未接管时回退，旧链行为不变） */
    const LEGACY_APPROVED = 'product.approved';
    const LEGACY_REJECTED = 'product.rejected';

    /** 角色文案（取不到角色表时的兜底） */
    const ROLE_SUPER = '平台超管';
    const ROLE_OPS = '平台运营';

    /** 姓名为空时的兜底（不编造人名） */
    const NAME_UNKNOWN = '平台管理员';

    /** 系统动作（免审核自动通过/AI 绿道）——用于与「历史数据」区分 */
    const NAME_SYSTEM = '系统自动';

    /** 单请求内管理员快照缓存：admin_id => row|null（批量审核 10 条不重复查库） */
    private static $adminCache = [];

    // ==================================================================
    // A) 审核人快照
    // ==================================================================

    /**
     * 当前审核人快照。
     *
     * @param int        $adminId 平台管理员 admin_id（V6 token / 旧 AdminToken 均可得）
     * @param array|null $admin   已知的 eb_system_admin 行（V6PlatformAuthMiddleware 的 adminInfo() 就是整行；
     *                            不传则按 adminId 查库，查询失败也不抛异常）
     * @return array{admin_id:int,name:string,role_text:string,columns:array}
     */
    public static function snapshot(int $adminId, ?array $admin = null): array
    {
        $adminId = max(0, $adminId);
        if (!is_array($admin) || !isset($admin['admin_id'])) {
            $admin = self::loadAdmin($adminId);
        }
        $name = self::pickName($admin, $adminId);
        return [
            'admin_id' => $adminId,
            'name' => $name,
            'role_text' => self::roleText($admin),
            // 直接 merge 进 Db::name('meishida_product_ext')->update([...]) 的列
            'columns' => [
                'audit_admin_id' => $adminId,
                'audit_admin_name' => mb_substr($name, 0, 50),
            ],
        ];
    }

    /**
     * 系统自动动作的落库列（免审核自动通过等）：id=0 + 姓名=系统自动。
     * 与「历史数据」区分：历史行为 NULL，自动行为 0/系统自动。
     */
    public static function systemColumns(string $label = ''): array
    {
        $name = trim($label) !== '' ? trim($label) : self::NAME_SYSTEM;
        return [
            'audit_admin_id' => 0,
            'audit_admin_name' => mb_substr($name, 0, 50),
        ];
    }

    /** 读取管理员行（带单请求缓存；失败返回空数组，绝不影响审核） */
    private static function loadAdmin(int $adminId): array
    {
        if ($adminId <= 0) {
            return [];
        }
        if (array_key_exists($adminId, self::$adminCache)) {
            return self::$adminCache[$adminId] ?: [];
        }
        $row = [];
        try {
            $row = Db::name('system_admin')
                ->where('admin_id', $adminId)
                ->field('admin_id,account,real_name,level,roles,status,is_del')
                ->find() ?: [];
        } catch (\Throwable $e) {
            $row = [];
        }
        self::$adminCache[$adminId] = $row ?: null;
        return $row;
    }

    /** 姓名口径：real_name 优先，空则账号名，再空则「平台管理员」（不编造） */
    private static function pickName(array $admin, int $adminId): string
    {
        $realName = trim((string)($admin['real_name'] ?? ''));
        if ($realName !== '') {
            return mb_substr($realName, 0, 50);
        }
        $account = trim((string)($admin['account'] ?? ''));
        if ($account !== '') {
            return mb_substr($account, 0, 50);
        }
        return $adminId > 0 ? ('管理员#' . $adminId) : self::NAME_UNKNOWN;
    }

    /**
     * 角色文案：level=0 → 平台超管；否则取 eb_system_role.role_name（首个非空），取不到 → 平台运营。
     * 只读、无副作用；表/列缺失时降级为「平台运营」。
     */
    public static function roleText(array $admin): string
    {
        if ((int)($admin['level'] ?? 1) === 0) {
            return self::ROLE_SUPER;
        }
        $roleIds = array_values(array_filter(array_map('intval', explode(',', (string)($admin['roles'] ?? '')))));
        if ($roleIds) {
            try {
                $names = Db::name('system_role')
                    ->whereIn('role_id', $roleIds)
                    ->where('status', 1)
                    ->order('role_id', 'asc')
                    ->column('role_name');
                foreach ((array)$names as $n) {
                    $n = trim((string)$n);
                    if ($n !== '') {
                        return mb_substr($n, 0, 20);
                    }
                }
            } catch (\Throwable $e) {
                // 角色表不可用 → 走兜底文案
            }
        }
        return self::ROLE_OPS;
    }

    // ==================================================================
    // B) 审核结果通知（含审核人）
    // ==================================================================

    /**
     * 发审核结果通知：新事件优先 → 旧事件回退。返回 true=已被 v2 接管（调用方跳过旧站内信直写）。
     *
     * @param array  $product  eb_store_product 行（需 product_id / mer_id / store_name）
     * @param string $decision approve|reject
     * @param string $reason   驳回原因（通过时传空）
     * @param string $auditTime 审核时间（与落库 audit_time 同一个值）
     * @param int    $adminId  审核人 admin_id
     * @param bool   $reaudit  是否「在售资料变更复审」（文案与首次上架不同，商品仍在售）
     * @param array|null $admin 已知管理员行（可选）
     */
    public static function notifyResult(
        array $product,
        string $decision,
        string $reason,
        string $auditTime,
        int $adminId,
        bool $reaudit = false,
        ?array $admin = null
    ): bool {
        $isApprove = $decision === 'approve';
        $op = self::snapshot($adminId, $admin);
        // 结果短语（模板变量 result）：区分首次上架 / 资料变更复审，避免复审也写「已上架」
        if ($isApprove) {
            $result = $reaudit ? '资料变更已通过审核，新信息已生效' : '已通过审核并上架';
        } else {
            $result = $reaudit ? '资料变更未通过审核（商品仍在售）' : '未通过审核';
        }
        $ctx = [
            'product_id' => (int)($product['product_id'] ?? 0),
            'mer_id' => (int)($product['mer_id'] ?? 0),
            'product_name' => (string)($product['store_name'] ?? ''),
            'reason' => $reason,
            'result' => $result,
            'audit_time' => $auditTime,
            'actor_admin_id' => $op['admin_id'],
            'audit_admin_name' => $op['name'],
            'audit_role_text' => $op['role_text'],
        ];
        return self::fire(
            $isApprove ? self::EVENT_APPROVED : self::EVENT_REJECTED,
            $isApprove ? self::LEGACY_APPROVED : self::LEGACY_REJECTED,
            $ctx
        );
    }

    /**
     * 站内信兜底正文片段：「审核人：姓名（角色）· 时间」，供 v2 未接管时的直写站内信使用。
     * 口径与事件模板正文完全一致，保证两条链路文案统一。
     */
    public static function operatorSuffix(int $adminId, string $auditTime, ?array $admin = null): string
    {
        $op = self::snapshot($adminId, $admin);
        return '审核人：' . $op['name'] . '（' . $op['role_text'] . '）· ' . $auditTime;
    }

    /** 新事件 → 旧事件（任一接管即返回 true）；异常内部吞掉 */
    private static function fire(string $newKey, string $legacyKey, array $ctx): bool
    {
        try {
            if (NoticeDispatchService::fire($newKey, $ctx)) {
                return true;
            }
        } catch (\Throwable $e) {
            try {
                Log::warning('[audit-operator] fire ' . $newKey . ' fail: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
        try {
            return NoticeDispatchService::fire($legacyKey, $ctx);
        } catch (\Throwable $e) {
            try {
                Log::warning('[audit-operator] fire ' . $legacyKey . ' fail: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return false;
        }
    }
}
