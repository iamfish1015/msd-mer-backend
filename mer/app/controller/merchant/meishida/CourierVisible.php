<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户端「我可见的配送员」控制器（薄壳）
// | 状态：**未部署**
// | 路由：GET /mer/meishida/courier/visible | detail（前缀 /mer/meishida/courier）
// | 红线（老板第 4 条）：商户只能看到**派给自己订单**的配送员；商户之间互不可见。
// |        过滤全部在服务端 SQL 里做（JOIN 订单归属），不靠前端隐藏；
// |        detail 用同一套归属条件，查不到就 404（不返回姓名/手机号，防 id 枚举）。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\logistics\LogisticsResponse;
use app\common\services\meishida\ops\MerchantCourierGuard;
use app\common\services\meishida\ops\MerchantCourierService;
use crmeb\basic\BaseController;
use think\App;

class CourierVisible extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /mer/meishida/courier/visible —— 本商户可见配送员（只含派给本商户订单的人） */
    public function visible()
    {
        try {
            $merId = (int)$this->request->merId();
            $ctx = $this->merchantCtx($merId);
            app()->make(MerchantCourierGuard::class)->assertCanView($ctx);
            return LogisticsResponse::ok(app()->make(MerchantCourierService::class)->visible(
                $ctx,
                $this->request->param()
            ));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'mer/courier/visible');
        }
    }

    /** GET /mer/meishida/courier/detail —— 单个可见配送员（归属不符 → 404） */
    public function detail()
    {
        try {
            $merId = (int)$this->request->merId();
            $ctx = $this->merchantCtx($merId);
            app()->make(MerchantCourierGuard::class)->assertCanView($ctx);
            return LogisticsResponse::ok(app()->make(MerchantCourierService::class)->visibleDetail(
                $ctx,
                (int)$this->request->param('staff_id', 0)
            ));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'mer/courier/detail');
        }
    }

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
