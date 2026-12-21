<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「角色与权限」（2026-12-20）
// +----------------------------------------------------------------------
// | 路由（新建独立路由文件 route/m6-perm.php，不改 route/m6.php 既有行）：
// |   GET  /m6/api/merchant/role/list          staff.view       平台模板(可复制) + 本店自定义
// |   POST /m6/api/merchant/role/save          staff.perm.edit  新增/编辑自定义角色（红线→400）
// |   POST /m6/api/merchant/role/delete        staff.perm.edit  删除自定义角色（有员工占用→400）
// |   POST /m6/api/merchant/role/copy-template staff.perm.edit  复制平台模板 → 本店自定义
// |   GET  /m6/api/merchant/perm/catalog       staff.view       9 域权限树（含红线标记）
// |
// | 身份：V6MerchantAuthMiddleware → V6MerchantContextService（mer_id 只来自 token）；
// |      staff.perm.edit 是红线码 → 实际只有店主能过（非店主 403 PERM_DENIED）。
// | 写：幂等（X-Idempotency-Key）+ 统一审计（V6WriteSupport）+ 业务校验在 MerchantRoleService。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\meishida\MerchantRoleService;
use app\common\services\v6\V6Idem;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;

class Role extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /m6/api/merchant/role/list */
    public function lst()
    {
        $merId = $this->merId();
        if ($merId <= 0) return V6Support::unauthorized('未登录或登录已过期');
        try {
            /** @var MerchantRoleService $svc */
            $svc = app()->make(MerchantRoleService::class);
            return V6Support::ok($svc->listForMerchant($merId));
        } catch (V6WriteException $e) {
            return V6Support::err($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '角色列表读取失败，请稍后重试');
        }
    }

    /** POST /m6/api/merchant/role/save  {role_key?, name, intro?, perms:[], status?} */
    public function save()
    {
        $merId = $this->merId();
        if ($merId <= 0) return V6Support::unauthorized('未登录或登录已过期');
        $params = [
            'role_key' => strtolower(trim((string)$this->request->param('role_key', ''))),
            'name' => trim((string)$this->request->param('name', '')),
            'intro' => trim((string)$this->request->param('intro', '')),
            'perms' => $this->permsParam(),
            'status' => $this->hasParam('status') ? (int)$this->request->param('status', 1) : null,
        ];
        return $this->write('role.save', $params, function (array $p) use ($merId) {
            /** @var MerchantRoleService $svc */
            $svc = app()->make(MerchantRoleService::class);
            return $svc->save($merId, $p, $this->adminId(), 'merchant_admin');
        });
    }

    /** POST /m6/api/merchant/role/delete  {role_key} */
    public function delete()
    {
        $merId = $this->merId();
        if ($merId <= 0) return V6Support::unauthorized('未登录或登录已过期');
        $params = ['role_key' => strtolower(trim((string)$this->request->param('role_key', '')))];
        return $this->write('role.delete', $params, function (array $p) use ($merId) {
            /** @var MerchantRoleService $svc */
            $svc = app()->make(MerchantRoleService::class);
            return $svc->delete($merId, (string)($p['role_key'] ?? ''), $this->adminId(), 'merchant_admin');
        });
    }

    /** POST /m6/api/merchant/role/copy-template  {template_key, name?} */
    public function copyTemplate()
    {
        $merId = $this->merId();
        if ($merId <= 0) return V6Support::unauthorized('未登录或登录已过期');
        $params = [
            'template_key' => strtolower(trim((string)$this->request->param('template_key', ''))),
            'name' => trim((string)$this->request->param('name', '')),
        ];
        return $this->write('role.copy', $params, function (array $p) use ($merId) {
            /** @var MerchantRoleService $svc */
            $svc = app()->make(MerchantRoleService::class);
            return $svc->copyTemplate($merId, (string)($p['template_key'] ?? ''), (string)($p['name'] ?? ''), $this->adminId(), 'merchant_admin');
        });
    }

    /** GET /m6/api/merchant/perm/catalog（角色编辑弹窗的权限树数据源） */
    public function permCatalog()
    {
        $merId = $this->merId();
        if ($merId <= 0) return V6Support::unauthorized('未登录或登录已过期');
        try {
            /** @var MerchantRoleService $svc */
            $svc = app()->make(MerchantRoleService::class);
            return V6Support::ok($svc->catalog());
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '权限目录读取失败，请稍后重试');
        }
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function merId(): int
    {
        try {
            return (int)$this->request->merId();
        } catch (\Throwable $e) {
            return 0;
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

    /** 写接口统一入口：幂等 + 业务异常 → 统一信封 */
    private function write(string $action, array $params, callable $fn)
    {
        $merId = $this->merId();
        $adminId = $this->adminId();
        $meta = ['operator_type' => 'merchant_admin', 'operator_id' => $adminId, 'mer_id' => $merId];
        $fingerprintParams = V6Idem::withNonceIfKeyless($params);
        $res = V6WriteSupport::run($action, 'merchant', $fingerprintParams, $meta, function () use ($fn, $params) {
            return ['data' => $fn($params)];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) $body['replayed'] = true;
        return json($body, (int)($res['http'] ?? 200));
    }

    private function permsParam(): array
    {
        if (!$this->hasParam('perms')) return [];
        $raw = $this->request->param('perms', []);
        if (is_array($raw)) return array_values($raw);
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) return array_values($decoded);
            if (trim($raw) === '') return [];
            return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn($v) => $v !== ''));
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
}
