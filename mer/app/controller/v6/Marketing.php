<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「营销与推广」控制器（A 域，5 条）
// +----------------------------------------------------------------------
// | GET market/coupon/list        优惠券列表（状态/发放量/使用量）
// | GET market/promoter/list      推广员列表（待审/已通过/冻结）
// | GET market/distributor/list   分销员（职人）申请列表
// | POST market/distributor/audit 分销员申请审核（通过/驳回，幂等+审计）
// | GET market/supply/list        采购大厅供应审核列表
// | POST market/supply/audit      供应审核（通过/驳回，幂等+审计）
// | GET market/activity/list      拿样/限购活动列表
// | 控制器只做：参数收集 → Service → 统一信封；不含任何 SQL。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6MarketingService;
use app\common\services\v6\V6RestSupport;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class Marketing extends BaseController
{
    /** @var V6MarketingService */
    private $svc;

    public function __construct(App $app, V6MarketingService $svc)
    {
        parent::__construct($app);
        $this->svc = $svc;
    }

    /** GET /v6/api/market/coupon/list */
    public function couponList()
    {
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $orderBy = V6RestSupport::orderBy($this->request, ['create_time', 'coupon_id', 'status', 'total_count'], 'create_time', 'desc');
        $params = $this->params(['status', 'type', 'send_type', 'keyword']);
        $res = $this->svc->couponList($params, $page, $pageSize, $orderBy);
        return $this->respond('v6/market/coupon/list', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /v6/api/market/promoter/list */
    public function promoterList()
    {
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $orderBy = V6RestSupport::orderBy($this->request, ['create_time', 'promoter_id', 'audit_time', 'level'], 'create_time', 'desc');
        $params = $this->params(['audit_status', 'status', 'role', 'level', 'mer_id', 'keyword']);
        $res = $this->svc->promoterList($params, $page, $pageSize, $orderBy);
        return $this->respond('v6/market/promoter/list', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /v6/api/market/distributor/list */
    public function distributorList()
    {
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $orderBy = V6RestSupport::orderBy($this->request, ['create_time', 'id', 'audit_time'], 'create_time', 'desc');
        $params = $this->params(['status', 'apply_type', 'region_level', 'keyword']);
        $res = $this->svc->distributorList($params, $page, $pageSize, $orderBy);
        return $this->respond('v6/market/distributor/list', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    /** POST /v6/api/market/distributor/audit */
    public function distributorAudit()
    {
        $params = $this->params(['id', 'action', 'reason', 'request_id']);
        $admin = $this->adminInfo();
        $res = $this->svc->distributorAudit($params, $admin, $this->adminId());
        return $this->respondWrite('v6/market/distributor/audit', $res);
    }

    /** GET /v6/api/market/supply/list */
    public function supplyList()
    {
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $orderBy = V6RestSupport::orderBy($this->request, ['create_time', 'supply_id', 'base_price', 'supply_qty'], 'create_time', 'desc');
        $params = $this->params(['status', 'supplier_id', 'mer_id', 'category_id', 'sample_flag', 'keyword']);
        $res = $this->svc->supplyList($params, $page, $pageSize, $orderBy);
        return $this->respond('v6/market/supply/list', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    /** POST /v6/api/market/supply/audit */
    public function supplyAudit()
    {
        $params = $this->params(['supply_id', 'action', 'reason', 'request_id']);
        $admin = $this->adminInfo();
        $res = $this->svc->supplyAudit($params, $admin, $this->adminId());
        return $this->respondWrite('v6/market/supply/audit', $res);
    }

    /** GET /v6/api/market/activity/list */
    public function activityList()
    {
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $params = $this->params(['type', 'status', 'audit_status', 'mer_id', 'keyword']);
        $params['page'] = $page;
        $params['pageSize'] = $pageSize;
        $res = $this->svc->activityList($params, $page, $pageSize);
        return $this->respond('v6/market/activity/list', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    /** 只收集白名单参数（避免把整包 request 传进 Service） */
    private function params(array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $v = $this->request->param($k, null);
            if (is_string($v)) $v = trim($v);
            $out[$k] = $v;
        }
        return $out;
    }

    /** @return array 当前平台管理员（中间件注入的 adminInfo 宏） */
    private function adminInfo(): array
    {
        try {
            $a = $this->request->adminInfo();
            return is_array($a) ? $a : (array)$a;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function adminId(): int
    {
        try {
            return (int)$this->request->adminId();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 读接口统一出参 */
    private function respond(string $api, array $res, array $ctx = [])
    {
        if (!empty($res['ok'])) {
            $this->trace($api, 200, array_merge($ctx, ['degraded' => $res['degraded'] ?? []]));
            return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
                'degraded_detail' => (array)($res['degraded_detail'] ?? []),
            ]);
        }
        $http = (int)($res['http'] ?? 400);
        $code = (string)($res['code'] ?? 'PARAM_INVALID');
        $msg = (string)($res['msg'] ?? '参数错误');
        $data = (array)($res['data'] ?? []);
        if (isset($res['field']) && $res['field'] !== '') $data['field'] = (string)$res['field'];
        $this->trace($api, $http, array_merge($ctx, ['code' => $code, 'field' => $data['field'] ?? '']));
        return V6Support::err($http, $code, $msg, $data ?: null);
    }

    /** 写接口统一出参（幂等执行器已产出完整信封，这里原样回，保证重放与首次一致） */
    private function respondWrite(string $api, array $res)
    {
        // 参数校验/权限前置失败走统一错误信封（未进入幂等执行器时没有 write 标记）
        if (empty($res['write'])) {
            return $this->respond($api, $res);
        }
        $http = (int)($res['http'] ?? 500);
        $body = (array)($res['body'] ?? []);
        $this->trace($api, $http, ['replayed' => (bool)($res['replayed'] ?? false)]);
        return json($body, $http);
    }

    /** 留痕（不含敏感值；失败不影响主流程） */
    private function trace(string $api, int $http, array $ctx): void
    {
        try {
            Log::info('[v6w4.market] ' . $api, array_merge([
                'http' => $http,
                'admin_id' => $this->adminId(),
                'at' => date('Y-m-d H:i:s'),
            ], $ctx));
        } catch (\Throwable $e) {
        }
    }
}
