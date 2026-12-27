<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「分润角色账号」接口（分润两线 · fix wave 1 · W1-G）
// ----------------------------------------------------------------------
// 路由：route/v6-profit-role-account.fragment.php（fragment，glob 升序先于 route/v6.php 载入）
// 权限码（复用现网 CATALOG）：
//   读：profit.view
//   写：profit.rule.edit（红线码：仅超管）
// 写接口统一走 V6WriteSupport::run（X-Idempotency-Key 幂等 + 统一信封）；
// 审计：profit.role_account.save / profit.role_account.remove。
// ----------------------------------------------------------------------
// GET  profit/role-account/role-types                   启用分润角色（排除 platform/merchant）
// GET  profit/role-account/list?role_key=&keyword=&page=&pageSize=
// GET  profit/role-account/candidates?keyword=&limit=   搜账号（手机号/昵称/uid，手机号打码）
// POST profit/role-account/save   {role_key, uid}       绑定（同角色同 uid 已生效 → 400）
// POST profit/role-account/remove {id}                  解绑（软删 status=0, is_del=1）
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\meishida\ProfitRoleAccountService;
use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class ProfitRoleAccount extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/profit/role-account/role-types */
    public function roleTypes()
    {
        return $this->read('v6/profit/role-account/role-types', function () {
            return $this->svc()->roleTypes();
        });
    }

    /** GET /v6/api/profit/role-account/list?role_key=&keyword=&page=&pageSize= */
    public function lst()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $roleKey = $this->request->param('role_key', '');
        $keyword = $this->request->param('keyword', '');
        $filters = [
            'role_key' => is_scalar($roleKey) ? trim((string)$roleKey) : '',
            'keyword' => is_scalar($keyword) ? trim((string)$keyword) : '',
        ];
        return $this->read('v6/profit/role-account/list', function () use ($filters, $page, $pageSize) {
            return $this->svc()->lst($filters, $page, $pageSize);
        });
    }

    /** GET /v6/api/profit/role-account/candidates?keyword=&limit= */
    public function candidates()
    {
        $keyword = $this->request->param('keyword', '');
        $keyword = is_scalar($keyword) ? trim((string)$keyword) : '';
        $limit = (int)$this->request->param('limit', 20);
        return $this->read('v6/profit/role-account/candidates', function () use ($keyword, $limit) {
            return $this->svc()->candidates($keyword, $limit);
        });
    }

    /** POST /v6/api/profit/role-account/save {role_key, uid} */
    public function save()
    {
        $roleKey = $this->request->param('role_key', '');
        $params = [
            'role_key' => is_scalar($roleKey) ? trim((string)$roleKey) : '',
            'uid' => (int)$this->request->param('uid', 0),
        ];
        return $this->write('v6/profit/role-account/save', 'profit/role-account/save', 'save', $params, function (array $ctx) use ($params) {
            return $this->svc()->save((string)$params['role_key'], (int)$params['uid'], $ctx['operator']);
        });
    }

    /** POST /v6/api/profit/role-account/remove {id} */
    public function remove()
    {
        $params = ['id' => (int)$this->request->param('id', 0)];
        return $this->write('v6/profit/role-account/remove', 'profit/role-account/remove', 'remove', $params, function (array $ctx) use ($params) {
            return $this->svc()->remove((int)$params['id'], $ctx['operator']);
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function svc(): ProfitRoleAccountService
    {
        return app()->make(ProfitRoleAccountService::class);
    }

    private function ctx(): array
    {
        $admin = [];
        $adminId = 0;
        try {
            $admin = (array)$this->request->adminInfo();
            $adminId = (int)$this->request->adminId();
        } catch (\Throwable $e) {
            $admin = [];
            $adminId = 0;
        }
        return [
            'scope' => 'platform',
            'operator_id' => $adminId,
            'admin' => $admin,
            'operator' => V6WriteSupport::platformOperator($admin, $adminId),
            'is_super' => V6PlatformPermService::isSuper($admin),
            'mer_id' => 0,
        ];
    }

    /** 读接口统一收敛：ValidateException → 400；其余 → 500（不外泄堆栈） */
    private function read(string $api, callable $fn)
    {
        try {
            $data = $fn();
        } catch (ValidateException $e) {
            return V6Support::err(400, 'PARAM_INVALID', $e->getMessage());
        } catch (\Throwable $e) {
            try {
                Log::error('[v6profit.roleaccount] ' . $api . ' uncaught: ' . $e->getMessage()
                    . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试');
        }
        $this->trace($api, 200, []);
        return V6Support::ok($data);
    }

    /** 写统一通道：幂等 + 统一信封；ValidateException → 400 PARAM_INVALID（消息即用户文案） */
    private function write(string $api, string $action, string $shortAction, array $params, callable $fn)
    {
        $ctx = $this->ctx();
        if ((int)$ctx['operator_id'] <= 0) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }
        $meta = [
            'operator_type' => 'platform_admin',
            'operator_id' => (int)$ctx['operator_id'],
            'mer_id' => 0,
        ];
        $res = V6WriteSupport::run($action, 'platform', $params, $meta, function () use ($fn, $ctx) {
            try {
                $r = $fn($ctx);
            } catch (ValidateException $e) {
                throw new V6WriteException(400, 'PARAM_INVALID', $e->getMessage());
            }
            return ['data' => $r];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        $rowId = (isset($body['data']) && is_array($body['data'])) ? (int)($body['data']['id'] ?? 0) : 0;
        $this->trace($api, (int)($res['http'] ?? 200), [
            'action' => $shortAction,
            'replayed' => !empty($res['replayed']),
            'id' => $rowId,
        ]);
        return json($body, (int)($res['http'] ?? 200));
    }

    private function trace(string $api, int $http, array $extra): void
    {
        try {
            $adminId = 0;
            try {
                $adminId = (int)$this->request->adminId();
            } catch (\Throwable $e) {
                $adminId = 0;
            }
            Log::info('[v6profit.roleaccount] ' . $api, array_merge([
                'http' => $http,
                'admin_id' => $adminId,
                'at' => date('Y-m-d H:i:s'),
            ], $extra));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
