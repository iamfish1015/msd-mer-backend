<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「商户与认证」接口（C 域 w2-be-cert）
// |   GET  /v6/api/merchant/list              商户列表
// |   GET  /v6/api/merchant/detail            商户详情
// |   GET  /v6/api/merchant/apply/list        入驻申请列表
// |   GET  /v6/api/merchant/apply/detail      入驻申请详情
// |   POST /v6/api/merchant/apply/decide      通过 / 驳回 / 退回补件
// |   GET  /v6/api/merchant/buyer-auth/list   买家认证审核列表
// |   POST /v6/api/merchant/buyer-auth/decide 买家认证通过 / 驳回
// |   POST /v6/api/merchant/disable           停用商户（红线：仅平台超管；原因必填）
// |   POST /v6/api/merchant/enable            启用商户（仅平台超管；商品不自动恢复）
// +----------------------------------------------------------------------
// | 鉴权：统一走 V6PlatformAuthMiddleware（未登录 401 / 无权限 403 带 missing），
// |       权限码由 route/v6.php 的 ->option(['_perm'=>...]) 声明，本控制器不重复判权。
// | 纪律：写操作只返回 DB 回读后的真实状态；错误码区分 400/404/409；不返回商户初始密码。
// | 路由：本文件不加载路由，路由行见 patch/route-append.txt（由 lead 合并，禁改生产 route/v6.php）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6BuyerAuthService;
use app\common\services\v6\V6MerchantDisableService;
use app\common\services\v6\V6MerchantApplyService;
use app\common\services\v6\V6MerchantService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class Merchant extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    // ==================================================================
    // 商户（列表 / 详情）
    // ==================================================================

    /** GET /v6/api/merchant/list */
    public function lst()
    {
        return $this->run(function () {
            [$page, $pageSize] = V6Support::pageParams($this->request);
            [$sort, $dir] = V6Support::sortField($this->request, ['mer_id', 'create_time', 'mer_name', 'sort', 'status'], 'mer_id', 'desc');
            $tab = strtolower(trim((string)$this->request->param('tab', 'all')));
            if (!in_array($tab, V6MerchantService::TABS, true)) {
                return V6Support::err(400, 'PARAM_INVALID', 'tab 非法：仅支持 open / closed / pending / all', ['field' => 'tab']);
            }
            /** @var V6MerchantService $svc */
            $svc = app()->make(V6MerchantService::class);
            $res = $svc->platformList([
                'page' => [$page, $pageSize],
                'sort' => [$sort, $dir],
                'tab' => $tab,
                'keyword' => trim((string)$this->request->param('keyword', '')),
                'category_id' => (int)$this->request->param('category_id', 0),
                'region_id' => (int)$this->request->param('region_id', 0),
            ]);
            return V6Support::ok($res['data'], (array)$res['degraded']);
        });
    }

    /** GET /v6/api/merchant/detail?mer_id= */
    public function detail()
    {
        return $this->run(function () {
            $merId = (int)$this->request->param('mer_id', 0);
            if ($merId <= 0) {
                return V6Support::err(400, 'PARAM_INVALID', '缺少 mer_id', ['field' => 'mer_id']);
            }
            $admin = $this->admin();
            /** @var V6MerchantService $svc */
            $svc = app()->make(V6MerchantService::class);
            $res = $svc->detail($merId, (int)($admin['level'] ?? 1) === 0);
            if (!empty($res['not_found'])) {
                return V6Support::err(404, 'NOT_FOUND', '商户不存在或已删除', ['mer_id' => $merId]);
            }
            return V6Support::ok($res['data'], (array)$res['degraded']);
        });
    }

    // ==================================================================
    // 入驻申请（列表 / 详情 / 决策）
    // ==================================================================

    /** GET /v6/api/merchant/apply/list */
    public function applyLst()
    {
        return $this->run(function () {
            [$page, $pageSize] = V6Support::pageParams($this->request);
            [$sort, $dir] = V6Support::sortField($this->request, ['id', 'submit_time', 'create_time', 'quality_score', 'status'], 'id', 'desc');
            /** @var V6MerchantApplyService $svc */
            $svc = app()->make(V6MerchantApplyService::class);
            $res = $svc->listApplies([
                'page' => [$page, $pageSize],
                'sort' => [$sort, $dir],
                'tab' => trim((string)$this->request->param('tab', 'all')),
                'status' => $this->request->param('status', ''),
                'keyword' => trim((string)$this->request->param('keyword', '')),
                'grade' => trim((string)$this->request->param('grade', '')),
                'region' => trim((string)$this->request->param('region', '')),
                'stage' => (int)$this->request->param('stage', 0),
                'start_time' => trim((string)$this->request->param('start_time', '')),
                'end_time' => trim((string)$this->request->param('end_time', '')),
                'overdue' => (int)$this->request->param('overdue', 0),
                'sla_hours' => (int)$this->request->param('sla_hours', 0),
            ]);
            return V6Support::ok($res['data'], (array)$res['degraded']);
        });
    }

    /** GET /v6/api/merchant/apply/detail?apply_id= */
    public function applyDetail()
    {
        return $this->run(function () {
            $applyId = $this->applyIdParam();
            if ($applyId <= 0) {
                return V6Support::err(400, 'PARAM_INVALID', '缺少 apply_id', ['field' => 'apply_id']);
            }
            /** @var V6MerchantApplyService $svc */
            $svc = app()->make(V6MerchantApplyService::class);
            $res = $svc->detail($applyId, $this->admin());
            if (!empty($res['not_found'])) {
                return V6Support::err(404, 'NOT_FOUND', '入驻申请不存在或已删除', ['apply_id' => $applyId]);
            }
            return V6Support::ok($res['data'], (array)$res['degraded']);
        });
    }

    /** POST /v6/api/merchant/apply/decide */
    public function applyDecide()
    {
        return $this->run(function () {
            $applyId = $this->applyIdParam();
            if ($applyId <= 0) {
                return V6Support::err(400, 'PARAM_INVALID', '缺少 apply_id', ['field' => 'apply_id']);
            }
            $input = [
                'reason' => (string)$this->request->param('reason', ''),
                'stage' => (int)$this->request->param('stage', 0),
                'items' => $this->request->param('items', []),
                'license_checked' => (int)$this->request->param('license_checked', 0),
                'fast' => (int)$this->request->param('fast', 0),
                'mer_name' => (string)$this->request->param('mer_name', ''),
                'merchant_category_id' => (int)$this->request->param('merchant_category_id', 1),
                'mer_type_id' => (int)$this->request->param('mer_type_id', 1),
                'region_id' => (int)$this->request->param('region_id', 0),
            ];
            $requestId = trim((string)$this->request->header('x-request-id', ''));
            if ($requestId === '') $requestId = trim((string)$this->request->param('request_id', ''));

            /** @var V6MerchantApplyService $svc */
            $svc = app()->make(V6MerchantApplyService::class);
            $res = $svc->decide($applyId, (string)$this->request->param('action', ''), $input, $this->admin(), $requestId);
            if (!$res['ok']) {
                return V6Support::err((int)$res['http'], (string)$res['code'], (string)$res['message'], (array)$res['data']);
            }
            return V6Support::ok($res['data'], (array)$res['degraded']);
        });
    }

    // ==================================================================
    // 买家认证（列表 / 决策）
    // ==================================================================

    /** GET /v6/api/merchant/buyer-auth/list */
    public function buyerAuthLst()
    {
        return $this->run(function () {
            [$page, $pageSize] = V6Support::pageParams($this->request);
            /** @var V6BuyerAuthService $svc */
            $svc = app()->make(V6BuyerAuthService::class);
            $res = $svc->listAuth([
                'page' => [$page, $pageSize],
                'status' => $this->request->param('status', ''),
                'customer_type' => trim((string)$this->request->param('customer_type', '')),
                'keyword' => trim((string)$this->request->param('keyword', '')),
            ]);
            return V6Support::ok($res['data'], (array)$res['degraded']);
        });
    }

    /** POST /v6/api/merchant/buyer-auth/decide */
    public function buyerAuthDecide()
    {
        return $this->run(function () {
            $id = (int)$this->request->param('id', 0);
            if ($id <= 0) {
                return V6Support::err(400, 'PARAM_INVALID', '缺少认证申请 id', ['field' => 'id']);
            }
            $input = [
                'reason' => (string)$this->request->param('reason', $this->request->param('fail_msg', '')),
                // W2-2：驳回原因枚举码（reason_code / fail_code 任一，缺省 other）
                'reason_code' => (string)$this->request->param('reason_code', $this->request->param('fail_code', '')),
                'customer_type' => (string)$this->request->param('customer_type', ''),
            ];
            $requestId = trim((string)$this->request->header('x-request-id', ''));
            if ($requestId === '') $requestId = trim((string)$this->request->param('request_id', ''));

            /** @var V6BuyerAuthService $svc */
            $svc = app()->make(V6BuyerAuthService::class);
            $res = $svc->decide($id, (string)$this->request->param('action', ''), $input, $this->admin(), $requestId);
            if (!$res['ok']) {
                return V6Support::err((int)$res['http'], (string)$res['code'], (string)$res['message'], (array)$res['data']);
            }
            return V6Support::ok($res['data'], (array)$res['degraded']);
        });
    }

    // ==================================================================
    // 停用 / 启用（B1 · 2026-12-21；红线 merchant.offline，仅超管）
    // ==================================================================

    /**
     * POST /v6/api/merchant/disable
     * body: { mer_id:int, reason:string(必填 ≥4 字), request_id?:string }
     *
     * 停用 = ① eb_merchant.status=0 ② 全部商品下架(is_show=0/mer_status=0)
     *        ③ 审计（eb_msd_operation_log）④ 站内信通知商户
     */
    public function disable()
    {
        return $this->run(function () {
            $merId = (int)$this->request->param('mer_id', 0);
            $reason = (string)$this->request->param('reason', '');
            /** @var V6MerchantDisableService $svc */
            $svc = app()->make(V6MerchantDisableService::class);
            $res = $svc->disable($merId, $reason, $this->admin(), $this->requestId());
            return json($res['body'], (int)$res['http']);
        });
    }

    /**
     * POST /v6/api/merchant/enable
     * body: { mer_id:int, reason?:string, request_id?:string }
     *
     * 启用只撤销「平台停用」：status=1、mer_status=1；**商品 is_show 保持 0（不自动恢复）**。
     */
    public function enable()
    {
        return $this->run(function () {
            $merId = (int)$this->request->param('mer_id', 0);
            $reason = (string)$this->request->param('reason', '');
            /** @var V6MerchantDisableService $svc */
            $svc = app()->make(V6MerchantDisableService::class);
            $res = $svc->enable($merId, $reason, $this->admin(), $this->requestId());
            return json($res['body'], (int)$res['http']);
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** 当前平台管理员（V6PlatformAuthMiddleware 注入） */
    private function admin(): array
    {
        try {
            $admin = $this->request->adminInfo();
            return is_array($admin) ? $admin : (array)$admin;
        } catch (\Throwable $e) {
            return ['admin_id' => 0, 'account' => '', 'level' => 1];
        }
    }

    /** apply_id 兼容 id 参数 */
    private function applyIdParam(): int
    {
        return (int)$this->request->param('apply_id', $this->request->param('id', 0));
    }

    /** 写操作幂等键：X-Request-Id 头优先，其次 body.request_id（与 V6WriteSupport 同口径） */
    private function requestId(): string
    {
        $rid = trim((string)$this->request->header('x-request-id', ''));
        if ($rid === '') $rid = trim((string)$this->request->param('request_id', ''));
        return $rid;
    }

    /** 统一异常收敛：ValidateException → 400；其余 → 500（不外泄堆栈） */
    private function run(\Closure $fn)
    {
        try {
            return $fn();
        } catch (ValidateException $e) {
            return V6Support::err(400, 'PARAM_INVALID', $e->getMessage());
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '服务异常，请稍后重试');
        }
    }
}
