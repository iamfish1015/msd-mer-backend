<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约三入口身份/角色鉴权
// | OWNER: b3-be-core
// | 入口：
// |   - /api：UserTokenMiddleware 注入 uid；商户身份走 MerchantProductRepository::staff；
// |           仓/网点写接口必须带 X-Operator-No + X-Operator-Pin（角色以操作员表为准）
// |   - /mer：MerchantTokenMiddleware 注入 merId；本服务只提供 assertRole/操作人辅助
// |   - /sys：AdminTokenMiddleware + AdminAuthMiddleware；本服务提供 adminIdentity() 留痕
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use app\common\repositories\meishida\LogisticsOperatorRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use think\facade\Db;

class LogisticsAuthService
{
    /** @var LogisticsOperatorRepository */
    protected $operators;

    /** @var MerchantProductRepository */
    protected $staffRepo;

    public function __construct(?LogisticsOperatorRepository $operators = null, ?MerchantProductRepository $staffRepo = null)
    {
        $this->operators = $operators ?: app()->make(LogisticsOperatorRepository::class);
        $this->staffRepo = $staffRepo ?: app()->make(MerchantProductRepository::class);
    }

    /** 当前 /api 登录用户 uid（未登录由 UserTokenMiddleware 拦截返回 400 请登录） */
    public function tokenUid(): int
    {
        return (int)app('request')->uid();
    }

    /**
     * 校验并返回履约操作员（/api 仓/网点/平台仓写接口统一入口）
     * 规则（按顺序）：
     *   1) 缺 X-Operator-No/X-Operator-Pin → OPERATOR_REQUIRED(403)
     *   2) operator_no 不存在 → ROLE_DENIED(403)
     *   3) status != 1 → OPERATOR_DISABLED(403)
     *   4) operator.uid 必须等于当前 token uid（防借用他人操作员）→ ROLE_DENIED(403)
     *   5) PIN 错误 → OPERATOR_PIN_INVALID(403)
     *   6) 角色不在 $roles 白名单 → ROLE_DENIED(403)
     * @param array $roles 允许角色（空数组=不限）；如 ['warehouse'] / ['warehouse','platform']
     * @return array operator 行（含 operator_id/operator_no/uid/role/name/org/station_code/route_line）
     */
    public function operator(array $roles = [], bool $touch = false): array
    {
        $request = app('request');
        $uid = $this->tokenUid();
        $no = trim((string)$request->header('x-operator-no', ''));
        $pin = (string)$request->header('x-operator-pin', '');
        if ($no === '') {
            throw new LogisticsException(LogisticsErrorCode::OPERATOR_REQUIRED, '缺少操作员身份：请先选择操作员并输入 PIN');
        }
        $op = $this->operators->byNo($no);
        if (!$op) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '操作员不存在');
        }
        if ((int)$op['status'] !== 1) {
            throw new LogisticsException(LogisticsErrorCode::OPERATOR_DISABLED, '操作员已停用，请联系管理员');
        }
        if ((int)$op['uid'] !== $uid) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '当前登录账号与操作员不匹配');
        }
        if ($pin === '' || !$this->operators->verifyPin($op, $pin)) {
            throw new LogisticsException(LogisticsErrorCode::OPERATOR_PIN_INVALID, '操作员 PIN 错误');
        }
        if ($roles) {
            $this->assertRole((string)$op['role'], $roles, '当前操作员角色（' . $op['role'] . '）无此操作权限');
        }
        if ($touch) {
            $this->operators->touch((int)$op['operator_id']);
        }
        return $op;
    }

    /** 与 operator() 相同但无操作员身份时返回 null（用于按登录身份可选的场景） */
    public function operatorOrNull(array $roles = []): ?array
    {
        $request = app('request');
        if (trim((string)$request->header('x-operator-no', '')) === '') return null;
        return $this->operator($roles);
    }

    /** 角色断言 */
    public function assertRole(string $role, array $allowed, string $message = ''): void
    {
        if (!$allowed) return;
        if (!in_array($role, $allowed, true)) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, $message !== '' ? $message : ('当前身份（' . $role . '）无此操作权限'));
        }
    }

    /**
     * /api 商户身份解析：返回员工行（含 mer_id）；mer_id 入参仅用于校验，不可越权
     * @param string $need order_view / order_write / true
     */
    public function merchantStaff(int $uid, int $merIdParam = 0, $need = 'order_view'): array
    {
        if ($uid <= 0) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '请先登录');
        }
        try {
            // scope-batch（2026-12-20）：scoped 解析，多店账号不再串店
            $staff = $this->staffRepo->scopedStaffRow($uid, $merIdParam, $need);
        } catch (LogisticsException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // 真歧义 → 400 BAD_REQUEST（保留 MERCHANT_AMBIGUOUS 文案），其余仍按 403 拒绝
            if (strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, $e->getMessage());
            }
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, $e->getMessage() ?: '您不是该品牌的员工');
        }
        if (!$staff || empty($staff['mer_id'])) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '您不是该品牌的员工');
        }
        return $staff;
    }

    /** /api 商户身份解析：返回 mer_id */
    public function merchantMerId(int $uid, int $merIdParam = 0, $need = 'order_view'): int
    {
        return (int)$this->merchantStaff($uid, $merIdParam, $need)['mer_id'];
    }

    /**
     * 买家订单归属校验：按 orderSn 或 orderId 取订单；不存在 → ORDER_NOT_FOUND；非本人 → SIGN_NOT_OWNER
     * @return array 订单行
     */
    public function buyerOwner(int $uid, string $orderSn = '', int $orderId = 0, array $fields = ['*']): array
    {
        $q = Db::name('store_order');
        if ($orderSn !== '') {
            $q->where('order_sn', $orderSn);
        } elseif ($orderId > 0) {
            $q->where('order_id', $orderId);
        } else {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 orderSn 或 orderId');
        }
        $order = $q->field($fields)->find();
        if (!$order) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在');
        }
        if ((int)$order['uid'] !== $uid) {
            throw new LogisticsException(LogisticsErrorCode::SIGN_NOT_OWNER, '只能操作本人订单');
        }
        return $order;
    }

    /** 按 orderSn 取订单（不校验归属；商户/平台侧自行按 mer_id 过滤） */
    public function orderBySn(string $orderSn): array
    {
        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 orderSn');
        }
        $order = Db::name('store_order')->where('order_sn', $orderSn)->find();
        if (!$order) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在');
        }
        return $order;
    }

    /** /sys 管理员身份（留痕用）：['admin_id'=>int,'account'=>string] */
    public function adminIdentity(): array
    {
        $request = app('request');
        $adminId = 0;
        $account = '';
        try {
            if ($request->hasMacro('adminId')) $adminId = (int)$request->adminId();
            if ($request->hasMacro('adminInfo')) {
                $info = $request->adminInfo();
                if (is_array($info)) {
                    $adminId = $adminId ?: (int)($info['admin_id'] ?? 0);
                    $account = (string)($info['account'] ?? '');
                } else {
                    $adminId = $adminId ?: (int)($info->admin_id ?? 0);
                    $account = (string)($info->account ?? '');
                }
            }
        } catch (\Throwable $e) {
        }
        return ['admin_id' => $adminId, 'account' => $account];
    }

    /** /mer 商户身份（MerchantTokenMiddleware 注入） */
    public function merchantId(): int
    {
        return (int)app('request')->merId();
    }
}
