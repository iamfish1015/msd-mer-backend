<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13 · 配送员打卡控制器（/mer/meishida/logistics/node）
// | 状态：**骨架，未部署**（部署窗口见 checkin/06-不部署说明.md）
// | 路由：route/merchant/meishidaLogisticsNode.php
// |   POST /mer/meishida/logistics/node/report    6 类节点上报（商户 / 配送员）
// |   GET  /mer/meishida/logistics/node/progress  单订单 6 步进度（小程序按钮状态）
// |
// | 身份：MerchantTokenMiddleware 注入 mer_id（**只从 token 取，禁止入参传 mer_id**）
// |   · 商户身份（店主/子账号）：operator_role=merchant
// |   · 配送员身份（staff_id>0）：读 eb_meishida_ops_staff，必须 approved + status=1 + staff_type=courier
// | 权限：子账号（level<>0）必须命中 perm code `logistics.node_report`；取不到一律拒（fail-closed）
// | 红线：不打印手机号/凭据；响应统一 LogisticsResponse（HTTP 恒 200，body.status 表业务状态）
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\logistics\LogisticsCheckinService;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\logistics\LogisticsResponse;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class LogisticsNode extends BaseController
{
    /** 子账号权限码（店主 level=0 全权） */
    const PERM_REPORT = 'logistics.node_report';
    const PERM_VIEW = 'logistics.node_view';

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /mer/meishida/logistics/node/report */
    public function report()
    {
        try {
            $identity = $this->identity(self::PERM_REPORT);
            $data = app()->make(LogisticsCheckinService::class)->report($identity, $this->request->param());
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'mer/logistics/node/report');
        }
    }

    /** GET /mer/meishida/logistics/node/progress?order_id= | order_sn= */
    public function progress()
    {
        try {
            $identity = $this->identity(self::PERM_VIEW);
            $data = app()->make(LogisticsCheckinService::class)->progress($identity, $this->request->param());
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'mer/logistics/node/progress');
        }
    }

    /** 6 类节点定义（小程序工作台可直接拉，避免前端硬编码话术） */
    public function steps()
    {
        try {
            $this->identity(self::PERM_VIEW);
            return LogisticsResponse::ok(['steps' => LogisticsCheckinService::steps()]);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'mer/logistics/node/steps');
        }
    }

    /**
     * 身份上下文：mer_id 只来自 MerchantToken；staff_id 由入参声明但必须过「可服务本商户」校验
     * @return array ['role','mer_id','merchant_admin_id','uid','staff'=>?array]
     */
    private function identity(string $permCode): array
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '商户身份无效，请重新登录');
        }
        $adminId = (int)$this->request->adminId();
        $level = $this->adminLevel($adminId);
        $this->assertPerm($merId, $adminId, $level, $permCode);

        $staffId = (int)$this->request->param('staff_id', 0);
        if ($staffId > 0) {
            $staff = Db::name('meishida_ops_staff')->where('staff_id', $staffId)->where('is_del', 0)->find();
            if (!is_array($staff)) {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '配送员档案不存在');
            }
            $this->assertStaffVisibleToMerchant($merId, $staff);
            return [
                'role' => 'courier',
                'mer_id' => $merId,
                'merchant_admin_id' => $adminId,
                'uid' => (int)($staff['uid'] ?? 0),
                'staff' => $staff,
            ];
        }
        return [
            'role' => 'merchant',
            'mer_id' => $merId,
            'merchant_admin_id' => $adminId,
            'uid' => $adminId,
            'staff' => null,
        ];
    }

    /** 商户账号 level（店主=0）；adminInfo 取不到时回落 eb_merchant_admin.level（同 V5.11 已部署兜底） */
    private function adminLevel(int $adminId): int
    {
        $raw = $this->request->adminInfo();
        $a = is_array($raw) ? $raw : (is_object($raw) ? get_object_vars($raw) : []);
        if (array_key_exists('level', $a)) return (int)$a['level'];
        try {
            $v = Db::name('merchant_admin')->where('merchant_admin_id', $adminId)->value('level');
            return $v === null ? 1 : (int)$v;
        } catch (\Throwable $e) {
            return 1;
        }
    }

    /** 权限码：店主放行；子账号读 eb_meishida_merchant_staff.perms_json（读不到=拒） */
    private function assertPerm(int $merId, int $adminId, int $level, string $code): void
    {
        if ($level === 0) return;
        $codes = [];
        try {
            $row = Db::name('meishida_merchant_staff')
                ->where('mer_id', $merId)->where('uid', $adminId)->where('is_del', 0)
                ->field('perms_json')->find();
            if (is_array($row) && is_string($row['perms_json'] ?? null)) {
                $decoded = json_decode((string)$row['perms_json'], true);
                if (is_array($decoded)) $codes = array_values(array_filter($decoded, 'is_string'));
            }
        } catch (\Throwable $e) {
            $codes = [];
        }
        if (!in_array('__ALL__', $codes, true) && !in_array($code, $codes, true)) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无此权限（子账号需店主在员工权限里授予：' . $code . '）');
        }
    }

    /**
     * 配送员能否被本商户使用：
     *   · 商户自建（merchant_self）→ staff.mer_id 必须 = 本商户
     *   · 平台自有/合作方（own/partner）→ 必须「派给过本商户订单」才能选，
     *     防止任意商户拿别人工号冒名打卡（具体的按单校验仍在 Service 里再判一次）
     */
    private function assertStaffVisibleToMerchant(int $merId, array $staff): void
    {
        if ((string)($staff['audit_status'] ?? '') !== 'approved' || (int)($staff['status'] ?? 0) !== 1) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '配送员未审批通过或已停用');
        }
        if ((string)($staff['staff_type'] ?? '') !== 'courier') {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '当前人员不是配送员');
        }
        $ownerType = (string)($staff['owner_type'] ?? 'own');
        if ($ownerType === 'merchant_self') {
            if ((int)($staff['mer_id'] ?? 0) !== $merId) {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '该配送员不属于本商户');
            }
            return;
        }
        $name = trim((string)($staff['staff_name'] ?? ''));
        $mobile = trim((string)($staff['mobile'] ?? ''));
        if ($name === '' && $mobile === '') {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '配送员档案不完整（缺姓名/手机号）');
        }
        try {
            $q = Db::name('msd_logistics_batch')->field('batch_no');
            if ($name !== '' && $mobile !== '') {
                $q->where(function ($qq) use ($name, $mobile) {
                    $qq->where('courier', $name)->whereOr('courier_phone', $mobile);
                });
            } elseif ($name !== '') {
                $q->where('courier', $name);
            } else {
                $q->where('courier_phone', $mobile);
            }
            $batchNos = $q->limit(200)->column('batch_no');
            if ($batchNos) {
                $hit = Db::name('store_order')->where('mer_id', $merId)
                    ->whereIn('logistics_batch_no', array_map('strval', $batchNos))
                    ->where('city_delivery_type', 3)->where('is_del', 0)->count();
                if ((int)$hit > 0) return;
            }
            // 兜底：已给本商户订单留下过节点留痕
            $snHit = Db::name('msd_logistics_node')->alias('n')
                ->join('store_order o', 'o.order_id = n.order_id')
                ->where('n.staff_id', (int)($staff['staff_id'] ?? 0))
                ->where('o.mer_id', $merId)->count();
            if ((int)$snHit > 0) return;
        } catch (\Throwable $e) {
            // 查询异常 → fail-closed
        }
        throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '该配送员未接过本商户的订单，不能选择');
    }
}
