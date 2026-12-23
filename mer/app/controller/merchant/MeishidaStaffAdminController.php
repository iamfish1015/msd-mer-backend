<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · P0-5 商户端「员工与权限」写接口控制器（2026-12-18）
// +----------------------------------------------------------------------
// | 路由（route/merchant/meishidaStaffAdmin.php，新增文件；不改既有路由行）：
// |   GET  /mer/meishida/staff/detail   编辑回填
// |   POST /mer/meishida/staff/save     新增 / 编辑（姓名 / 手机号 / 角色模板 / 权限码）
// |   POST /mer/meishida/staff/perms    只改权限码集合
// |   POST /mer/meishida/staff/toggle   启用 / 停用
// |   POST /mer/meishida/staff/remove   移除（软删）
// +----------------------------------------------------------------------
// | 控制器只做四件事：
// |   1) 取 token 上下文（mer_id / admin_id 只来自 token，绝不取请求参数里的 mer_id）；
// |   2) 收敛参数白名单（多余字段一律丢弃，is_owner 永不从请求读取）；
// |   3) 调 service（业务校验 + 事务 + 审计全部在 service 层）；
// |   4) 输出统一信封（V6Support 同构；写接口带幂等重放：replayed=true）。
// | 错误码：OWNER_ONLY(403) / PERM_NOT_ALLOWED(403) / CROSS_MERCHANT(403) /
// |        DUPLICATE_MOBILE(409) / SCHEMA_NOT_READY(503) / …
// +----------------------------------------------------------------------

namespace app\controller\merchant;

use app\common\services\v6\V6Idem;
use app\common\services\v6\V6MerchantContextService;
use app\common\services\v6\V6MerchantStaffService;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;

class MeishidaStaffAdminController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    // ==================================================================
    // GET /mer/meishida/staff/detail —— 编辑回填
    // ==================================================================
    public function detail()
    {
        try {
            $ctx = $this->ctx();
            $params = [
                'id' => (int)$this->request->param('id', 0),
                'uid' => (int)$this->request->param('uid', 0),
            ];
            /** @var V6MerchantStaffService $svc */
            $svc = app()->make(V6MerchantStaffService::class);
            $staff = $svc->detail($ctx, $params);
            return json(V6WriteSupport::okBody(['staff' => $staff]), 200);
        } catch (V6WriteException $e) {
            return $this->fail($e);
        }
    }

    // ==================================================================
    // POST /mer/meishida/staff/save —— 新增 / 编辑
    // ==================================================================
    public function save()
    {
        $params = [
            'id' => (int)$this->request->param('id', 0),
            'name' => trim((string)$this->request->param('name', '')),
            'mobile' => trim((string)$this->request->param('mobile', '')),
            'role_key' => trim((string)$this->request->param('role_key', '')),
            'perms' => $this->permsParam(),
            'is_del' => $this->hasParam('is_del') ? (int)$this->request->param('is_del', 0) : null,
        ];
        return $this->write(V6MerchantStaffService::ACT_SAVE, $params, function (array $ctx, array $p) {
            /** @var V6MerchantStaffService $svc */
            $svc = app()->make(V6MerchantStaffService::class);
            return $svc->save($ctx, $p);
        });
    }

    // ==================================================================
    // POST /mer/meishida/staff/perms —— 只改权限码集合
    // ==================================================================
    public function perms()
    {
        $params = [
            'id' => (int)$this->request->param('id', 0),
            'uid' => (int)$this->request->param('uid', 0),
            'role_key' => trim((string)$this->request->param('role_key', '')),
            'perms' => $this->permsParam(),
        ];
        return $this->write(V6MerchantStaffService::ACT_PERMS, $params, function (array $ctx, array $p) {
            /** @var V6MerchantStaffService $svc */
            $svc = app()->make(V6MerchantStaffService::class);
            return $svc->perms($ctx, $p);
        });
    }

    // ==================================================================
    // POST /mer/meishida/staff/toggle —— 启用 / 停用
    // ==================================================================
    public function toggle()
    {
        $params = [
            'id' => (int)$this->request->param('id', 0),
            'uid' => (int)$this->request->param('uid', 0),
            'status' => (int)$this->request->param('status', 0) === 1 ? 1 : 0,
        ];
        return $this->write(V6MerchantStaffService::ACT_TOGGLE, $params, function (array $ctx, array $p) {
            /** @var V6MerchantStaffService $svc */
            $svc = app()->make(V6MerchantStaffService::class);
            return $svc->toggle($ctx, $p);
        });
    }

    // ==================================================================
    // POST /mer/meishida/staff/remove —— 移除（软删）
    // ==================================================================
    public function remove()
    {
        $params = [
            'id' => (int)$this->request->param('id', 0),
            'uid' => (int)$this->request->param('uid', 0),
        ];
        return $this->write(V6MerchantStaffService::ACT_REMOVE, $params, function (array $ctx, array $p) {
            /** @var V6MerchantStaffService $svc */
            $svc = app()->make(V6MerchantStaffService::class);
            return $svc->remove($ctx, $p);
        });
    }

    // ==================================================================
    // 内部：身份 / 参数 / 信封
    // ==================================================================

    /** token 上下文（mer_id 只来自 token；service 会再校验 is_owner） */
    private function ctx(): array
    {
        $adminId = (int)$this->request->adminId();
        /** @var V6MerchantContextService $ctxSvc */
        $ctxSvc = app()->make(V6MerchantContextService::class);
        $ctx = $ctxSvc->resolve($adminId);
        if (empty($ctx['ok'])) {
            throw new V6WriteException(401, 'MERCHANT_CONTEXT_UNAVAILABLE', '登录状态已失效，请重新登录');
        }
        // mer_id 只认 token 上下文；与 token 声明不一致视为异常
        $tokenMerId = (int)$this->request->merId();
        if ($tokenMerId > 0 && (int)$ctx['mer_id'] !== $tokenMerId) {
            throw new V6WriteException(403, 'CROSS_MERCHANT', '无权操作其它品牌的员工', ['missing' => 'mer.scope']);
        }
        return $ctx;
    }

    /** perms 参数归一：支持 JSON 数组字符串 / 原生数组；未传返回 null */
    private function permsParam(): ?array
    {
        if (!$this->hasParam('perms')) return null;
        $raw = $this->request->param('perms', null);
        if (is_array($raw)) return array_values($raw);
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) return array_values($decoded);
            if (trim($raw) === '') return [];
            return array_values(array_filter(array_map('trim', explode(',', $raw)), static function ($v) {
                return $v !== '';
            }));
        }
        return [];
    }

    private function hasParam(string $key): bool
    {
        try {
            $all = $this->request->param();
            return is_array($all) && array_key_exists($key, $all);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 写接口统一入口：幂等（X-Idempotency-Key）+ 服务层业务 + 统一信封
     */
    private function write(string $action, array $params, callable $fn)
    {
        $merId = (int)$this->request->merId();
        $adminId = (int)$this->request->adminId();
        $meta = ['operator_type' => 'merchant_admin', 'operator_id' => $adminId, 'mer_id' => $merId];
        // 无客户端幂等键时注入一次性 nonce：不让一次历史失败把同参数重试永久钉死
        $fingerprintParams = V6Idem::withNonceIfKeyless($params);

        try {
            $res = V6WriteSupport::run($action, 'merchant', $fingerprintParams, $meta, function () use ($params, $fn) {
                $ctx = $this->ctx();
                return ['data' => $fn($ctx, $params)];
            });
        } catch (V6WriteException $e) {
            return $this->fail($e);
        }

        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) $body['replayed'] = true;
        return json($body, (int)($res['http'] ?? 200));
    }

    private function fail(V6WriteException $e)
    {
        $http = $e->getHttp();
        $body = V6WriteSupport::errBody($http, $e->getErrorCode(), $e->getMessage(), $e->getData());
        return json($body, $http);
    }
}
