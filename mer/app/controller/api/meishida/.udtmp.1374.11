<?php
// +----------------------------------------------------------------------
// | 每食达 · 小程序商户端「角色与权限」（2026-12-20）
// +----------------------------------------------------------------------
// | 路由（route/api/meishidaPerm.php）：
// |   GET  /api/meishida/merchant/role/lst            角色列表（平台模板 + 本店自定义）
// |   POST /api/meishida/merchant/role/save           新增/编辑自定义角色（红线 → 400）
// |   POST /api/meishida/merchant/role/delete         删除自定义角色（占用 → 400）
// |   POST /api/meishida/merchant/role/copy-template  复制平台模板
// |   GET  /api/meishida/merchant/perm/catalog        权限树（9 域 + 红线标记）
// |
// | 身份：UserTokenMiddleware（小程序买家 token）→ MerchantProductRepository::scopedStaffRow()
// |      （内部 resolveMerchantScope：显式 mer_id > 唯一绑定 > 唯一店主店 > 400 歧义），
// |      mer_id 一律由员工绑定反查，不接受前端传参越权。
// | 判权：读 staff.view；写 staff.perm.edit（红线码 → 只有店主 role=1 能过）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\services\meishida\MerchantPermService;
use app\common\services\meishida\MerchantRoleService;
use app\common\services\v6write\V6WriteException;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class MerchantRoleController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET 角色列表：平台模板（可复制）+ 本店自定义（可编辑/删除） */
    public function lst()
    {
        $staff = $this->staffRow('staff.view');
        return $this->ok($this->svc()->listForMerchant((int)$staff['mer_id']));
    }

    /** GET 权限目录（权限树数据源） */
    public function catalog()
    {
        $this->staffRow('staff.view');
        return $this->ok($this->svc()->catalog());
    }

    /** POST 保存自定义角色 {role_key?, name, intro?, perms:[], status?} */
    public function save()
    {
        $staff = $this->staffRow('staff.perm.edit');
        $perms = $this->request->param('perms', []);
        return $this->run(function () use ($staff, $perms) {
            return $this->svc()->save((int)$staff['mer_id'], [
                'role_key' => (string)$this->request->param('role_key', ''),
                'name' => (string)$this->request->param('name', ''),
                'intro' => (string)$this->request->param('intro', ''),
                'perms' => $this->normalizeList($perms),
                'status' => $this->hparam('status') ? (int)$this->request->param('status', 1) : null,
            ], (int)$this->request->uid(), 'merchant_staff');
        });
    }

    /** POST 删除自定义角色 {role_key} */
    public function delete()
    {
        $staff = $this->staffRow('staff.perm.edit');
        return $this->run(function () use ($staff) {
            return $this->svc()->delete((int)$staff['mer_id'], (string)$this->request->param('role_key', ''),
                (int)$this->request->uid(), 'merchant_staff');
        });
    }

    /** POST 复制平台模板 {template_key, name?} */
    public function copyTemplate()
    {
        $staff = $this->staffRow('staff.perm.edit');
        return $this->run(function () use ($staff) {
            return $this->svc()->copyTemplate((int)$staff['mer_id'],
                (string)$this->request->param('template_key', ''),
                (string)$this->request->param('name', ''),
                (int)$this->request->uid(), 'merchant_staff');
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function svc(): MerchantRoleService
    {
        return app()->make(MerchantRoleService::class);
    }

    /** 业务执行：V6WriteException → {status:http, code, message, data}（HTTP 200，CRMEB 小程序信封） */
    private function run(callable $fn)
    {
        try {
            $data = $fn();
            return $this->ok($data, '已保存');
        } catch (V6WriteException $e) {
            return json([
                'status' => $e->getHttp(),
                'code' => $e->getErrorCode(),
                'message' => $e->getMessage(),
                'msg' => $e->getMessage(),
                'data' => $e->getData(),
            ], 200);
        } catch (ValidateException $e) {
            return json(['status' => 400, 'code' => 'PARAM_INVALID', 'message' => $e->getMessage(), 'msg' => $e->getMessage()], 200);
        } catch (\Throwable $e) {
            return json(['status' => 500, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试', 'msg' => '处理失败，请稍后重试'], 200);
        }
    }

    private function ok($data, string $msg = 'ok')
    {
        return json(['status' => 200, 'message' => $msg, 'msg' => $msg, 'data' => $data], 200);
    }

    /** 当前商户员工行 + 权限码校验（mer_id 由绑定反查；多店歧义/无绑定 fail-closed） */
    private function staffRow(string $needCode): array
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) throw new ValidateException('请登录后重试');
        $row = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow($uid, (int)$this->request->param('mer_id', 0), false);
        /** @var MerchantPermService $svc */
        $svc = app()->make(MerchantPermService::class);
        if (!$svc->canWithRow($row, $needCode)) {
            $payload = $svc->denyPayload($needCode);
            throw new ValidateException((string)$payload['msg']);
        }
        return $row;
    }

    private function normalizeList($raw): array
    {
        if (is_array($raw)) return array_values($raw);
        if (is_string($raw)) {
            $d = json_decode($raw, true);
            if (is_array($d)) return array_values($d);
            if (trim($raw) === '') return [];
            return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn($v) => $v !== ''));
        }
        return [];
    }

    private function hparam(string $key): bool
    {
        try {
            $all = $this->request->param();
            return is_array($all) && array_key_exists($key, $all);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
