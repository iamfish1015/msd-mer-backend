<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「系统」控制器（C 域，5 条）
// +----------------------------------------------------------------------
// | GET sys/operator/list  操作日志（6 筛选 + 分页；export=1 返回 CSV 文本）
// | GET sys/admin/list     平台账号列表（只读；永不返回 pwd/盐）    ← 仅超管
// | GET sys/role/list      角色列表（rules 数量 + 权限码数量）      ← 仅超管
// | GET sys/config/list    系统配置只读（只回白名单 key；敏感 ***） ← 仅超管
// | GET sys/serve/account  一号通账户与余额只读（serve_token 永不返回）  ← 仅超管
// | 红线：三条 sys 列表非超管 403（Service 内 superOnly 闸），即使被授予 sys.*.view 码。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6RestSupport;
use app\common\services\v6\V6Support;
use app\common\services\v6\V6SystemService;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class System extends BaseController
{
    /** @var V6SystemService */
    private $svc;

    public function __construct(App $app, V6SystemService $svc)
    {
        parent::__construct($app);
        $this->svc = $svc;
    }

    /**
     * GET /v6/api/sys/operator/list
     * export=1 → text/csv（同一套筛选与排序）；否则 JSON 列表。
     */
    public function operatorList()
    {
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $orderBy = V6RestSupport::orderBy($this->request, V6SystemService::OPERATOR_SORT, 'create_time', 'desc');
        $params = $this->params([
            'date_from', 'date_to', 'domain', 'op_code', 'result', 'keyword',
            'module', 'action', 'admin_id', 'merchant_id', 'target_id', 'target_type',
            'source', 'with_snapshot', 'export',
        ]);
        if ((int)($params['export'] ?? 0) === 1) {
            $res = $this->svc->operatorExport($params, $orderBy);
            if (empty($res['ok'])) {
                return $this->respond('v6/sys/operator/list', $res);
            }
            $csv = (string)($res['data']['csv'] ?? '');
            $this->trace('v6/sys/operator/list', 200, [
                'export' => 1,
                'rows' => (int)($res['data']['rows'] ?? 0),
                'total' => (int)($res['data']['total'] ?? 0),
                'truncated' => (bool)($res['data']['truncated'] ?? false),
            ]);
            return V6RestSupport::csvResponse($csv, 'operation_log_' . date('Ymd_His') . '.csv');
        }
        $res = $this->svc->operatorList($params, $page, $pageSize, $orderBy);
        return $this->respond('v6/sys/operator/list', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /v6/api/sys/admin/list */
    public function adminList()
    {
        $params = $this->params(['keyword', 'status', 'level', 'role_id']);
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $params['page'] = $page;
        $params['pageSize'] = $pageSize;
        $res = $this->svc->adminList($params, $this->adminInfo());
        return $this->respond('v6/sys/admin/list', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /v6/api/sys/role/list */
    public function roleList()
    {
        $params = $this->params(['keyword', 'is_agent', 'status']);
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $params['page'] = $page;
        $params['pageSize'] = $pageSize;
        $res = $this->svc->roleList($params, $this->adminInfo());
        return $this->respond('v6/sys/role/list', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /v6/api/sys/config/list */
    public function configList()
    {
        $params = $this->params(['group']);
        $res = $this->svc->configList($params, $this->adminInfo());
        return $this->respond('v6/sys/config/list', $res);
    }

    /**
     * GET /v6/api/sys/serve/account
     * 一号通账户/余额/短信余量（只读）。一号通调不通也回 200：
     * 用 data.remote.ok=false + code + message 说明原因，余额类字段为 null。
     */
    public function serveAccount()
    {
        $res = $this->svc->serveAccount($this->adminInfo());
        return $this->respond('v6/sys/serve/account', $res);
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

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

    private function adminInfo(): array
    {
        try {
            $a = $this->request->adminInfo();
            return is_array($a) ? $a : (array)$a;
        } catch (\Throwable $e) {
            return [];
        }
    }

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

    private function trace(string $api, int $http, array $ctx): void
    {
        try {
            Log::info('[v6w4.sys] ' . $api, array_merge([
                'http' => $http,
                'admin_id' => $this->adminId(),
                'at' => date('Y-m-d H:i:s'),
            ], $ctx));
        } catch (\Throwable $e) {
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
}
