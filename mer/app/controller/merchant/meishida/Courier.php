<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户端「自建配送员申请」控制器（薄壳）
// | 状态：**未部署**
// | 路由：route/merchant/meishidaCourier.php（前缀 /mer/meishida/courier）
// | 红线：mer_id 只从商户 token 取（$this->request->merId()），**不接受任何入参 mer_id**；
// |       提交后 audit_status=pending —— 未审批通过不生效（不接单、不派单、不对外可见）。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\logistics\LogisticsResponse;
use app\common\services\meishida\ops\MerchantCourierGuard;
use app\common\services\meishida\ops\MerchantCourierService;
use crmeb\basic\BaseController;
use think\App;

class Courier extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /mer/meishida/courier/apply —— 提交自建配送员申请（落 pending） */
    public function apply()
    {
        try {
            $merId = (int)$this->request->merId();
            $ctx = $this->merchantCtx($merId);
            app()->make(MerchantCourierGuard::class)->assertCanApply($ctx);
            return LogisticsResponse::ok(app()->make(MerchantCourierService::class)->apply(
                $ctx,
                $this->request->param()
            ));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'mer/courier/apply');
        }
    }

    /** GET /mer/meishida/courier/my-apply —— 我的申请（含 pending/approved/rejected 与驳回原因） */
    public function myApply()
    {
        try {
            $merId = (int)$this->request->merId();
            $ctx = $this->merchantCtx($merId);
            app()->make(MerchantCourierGuard::class)->assertCanApply($ctx);
            return LogisticsResponse::ok(app()->make(MerchantCourierService::class)->myApply(
                $ctx,
                $this->request->param()
            ));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'mer/courier/my-apply');
        }
    }

    /** POST /mer/meishida/courier/cancel —— 撤销申请（仅 pending；approved 只能由平台停用） */
    public function cancel()
    {
        try {
            $merId = (int)$this->request->merId();
            $ctx = $this->merchantCtx($merId);
            app()->make(MerchantCourierGuard::class)->assertCanApply($ctx);
            return LogisticsResponse::ok(app()->make(MerchantCourierService::class)->cancel(
                $ctx,
                (int)$this->request->param('staff_id', 0),
                (string)$this->request->param('reason', '')
            ));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'mer/courier/cancel');
        }
    }

    /**
     * 商户身份上下文：mer_id 由 token 反查；level=0 视为店主；子账号必须命中权限码
     * （子账号权限来自生产已部署的 eb_meishida_merchant_staff.perms_json，取不到即拒 = fail-closed）
     */
    private function merchantCtx(int $merId): array
    {
        $raw = $this->request->adminInfo();
        $a = is_array($raw) ? $raw : (is_object($raw) ? get_object_vars($raw) : []);
        // V5.11 部署修正：adminInfo() 返回 Model 时 get_object_vars() 取不到 level 字段，
        // 会把店主（level=0）误判成子账号 → 商户侧全部 fail-closed 误拒。
        // 与生产已部署的 P0 StaffPerm::levelOf() 完全同一套兜底（读 eb_merchant_admin.level）。
        $level = array_key_exists('level', $a)
            ? (int)$a['level']
            : (int)(\think\facade\Db::name('merchant_admin')
                ->where('merchant_admin_id', (int)$this->request->adminId())
                ->value('level') ?? 1);
        return [
            'scope' => 'merchant',
            'mer_id' => $merId,
            'merchant_admin_id' => (int)$this->request->adminId(),
            'level' => $level,
            'account' => (string)($a['account'] ?? ''),
        ];
    }
}
