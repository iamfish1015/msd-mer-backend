<?php
// +----------------------------------------------------------------------
// | 每食达：mer 后台「商品管理」（P1a；join SP 商品管理迁 mer 后台，2026-12-15）
// | 路由前缀：/sys/meishida/product/manage/*；AdminToken + AdminAuth（_form 节点）
// | 菜单/节点（SQL：msd_product_manage_P1a_20261215.sql）：
// |   12330 商品管理（页面 /meishida/product-manage；pid/sort 待 IA 方案定稿后微调）
// |   12331 权限 · 商品管理列表       meishida/product/manage/lst
// |   12332 权限 · 商品管理详情       meishida/product/manage/detail
// |   12333 权限 · 商品上下架         meishida/product/manage/shelf
// |   12334 权限 · 商品批量上下架     meishida/product/manage/batch
// |   12335 权限 · 商品提交审核       meishida/product/manage/submit
// |   12336 权限 · 商品导出           meishida/product/manage/export
// |   12337 权限 · 商品质量分重算     meishida/product/manage/quality-recalc
// | P1b-2a（2026-12-15 增补）：
// |   12338 权限 · 商品代录新建   meishida/product/manage/create   POST create
// |   12339 权限 · 商品编辑       meishida/product/manage/update   POST update（full/restricted）
// |   12341 权限 · 商品图片上传   meishida/product/manage/upload   POST upload（multipart）
// |   12342 权限 · 商品表单配置   meishida/product/manage/schema   GET  schema
// | 1.0.273 追加：
// |   12378 权限 · 商品删除       meishida/product/manage/delete   POST delete（仅已通过且已下架；软删除）
// |   预留（P1b-2b 不插入）：12343 ai / 12344 batch-price / 12345-12346 import v2
// | 权限：超管自动；role21 默认授全部；role22 按节点（默认未授）。本控制器只做参数/响应编排，
// |       业务与闸门在 app\common\services\meishida\ProductManageService / ProductPublishGuardService。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\ProductManageService;
use app\common\services\meishida\ProductAgentException;
use app\common\services\meishida\ProductAgentService;
use app\common\services\meishida\ProductMediaService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class ProductManage extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    private function adminId(): int
    {
        return (int)$this->request->adminId();
    }

    /**
     * 当前管理员上下文（写接口用）：admin_id / account / level（level=0 为超管）。
     * 仅取后台身份最小字段；不返回/记录手机号等 PII。
     */
    private function adminContext(): array
    {
        $level = 1;
        $account = '';
        try {
            $info = $this->request->adminInfo();
            if (is_object($info)) {
                $level = (int)($info->level ?? 1);
                $account = (string)($info->account ?? '');
            } elseif (is_array($info)) {
                $level = (int)($info['level'] ?? 1);
                $account = (string)($info['account'] ?? '');
            }
        } catch (\Throwable $e) {
        }
        return ['admin_id' => $this->adminId(), 'account' => $account, 'level' => $level];
    }

    /** 单节点权限（超管 true；无权限/异常 false） */
    private function can(string $node): bool
    {
        try {
            return (bool)$this->request->checkAuth($node, []);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 列表/详情按钮 caps（字段名与前端对齐；缺省一律 false；P1b 的 edit/batch_price 恒 false） */
    private function caps(): array
    {
        $update = $this->can('meishida/product/manage/update');
        return [
            'detail' => $this->can('meishida/product/manage/detail'),
            'shelf' => $this->can('meishida/product/manage/shelf'),
            'batch' => $this->can('meishida/product/manage/batch'),
            'submit' => $this->can('meishida/product/manage/submit'),
            'export' => $this->can('meishida/product/manage/export'),
            'quality' => $this->can('meishida/product/manage/quality-recalc'),
            // 导入入口复用既有节点（12003 commit / 12004 validate）；role21 已授
            'import' => $this->can('meishida/product-import/commit'),
            // P1b-2a：edit 与 update 同权限（兼容 P1a 前端键）；create/update/upload/ai 见契约 §6.5
            'edit' => $update,
            'update' => $update,
            'create' => $this->can('meishida/product/manage/create'),
            'upload' => $this->can('meishida/product/manage/upload'),
            'ai' => false,
            'batch_price' => false,
            // 去审核/跳转 P0 审核页（12321/12324/12325/12323）
            'audit_lst' => $this->can('meishida/product/audit/lst'),
            'audit_decide' => $this->can('meishida/product/audit/decide'),
            'audit_batch' => $this->can('meishida/product/audit/batch'),
            'audit_ai' => $this->can('meishida/product/audit/ai-review'),
            // 1.0.273 追加：删除已通过且已下架商品（节点 12378；role21 授/role22 无）
            'delete' => $this->can('meishida/product/manage/delete'),
        ];
    }

    /** 详情抽屉 caps（契约 §5.4.2） */
    private function detailCaps(): array
    {
        $update = $this->can('meishida/product/manage/update');
        return [
            'detail' => $this->can('meishida/product/manage/detail'),
            'shelf' => $this->can('meishida/product/manage/shelf'),
            'submit' => $this->can('meishida/product/manage/submit'),
            'edit' => $update,
            'update' => $update,
            'create' => $this->can('meishida/product/manage/create'),
            'upload' => $this->can('meishida/product/manage/upload'),
            'ai' => false,
            'audit_lst' => $this->can('meishida/product/audit/lst'),
            'audit_decide' => $this->can('meishida/product/audit/decide'),
            'delete' => $this->can('meishida/product/manage/delete'),
        ];
    }

    private function svc(): ProductManageService
    {
        return app()->make(ProductManageService::class);
    }

    private function agent(): ProductAgentService
    {
        return app()->make(ProductAgentService::class);
    }

    /** 代录/编辑业务校验错误：HTTP 200 + {status:400,message,errors?}（errors 为顶层扁平映射） */
    private function agentError(ProductAgentException $e)
    {
        $body = ['status' => 400, 'message' => $e->getMessage()];
        $errors = $e->getErrors();
        if ($errors) {
            $body['errors'] = $errors;
        }
        return \json($body);
    }

    // ------------------------------------------------------------ 列表
    public function lst()
    {
        $data = $this->svc()->listData((array)$this->request->param(), $this->caps());
        return app('json')->success($data);
    }

    // ------------------------------------------------------------ 详情
    public function detail()
    {
        $pid = (int)$this->request->param('product_id', 0);
        $data = $this->svc()->detailData($pid, $this->detailCaps());
        return app('json')->success($data);
    }

    // ------------------------------------------------------------ 单条上/下架
    public function shelf()
    {
        $res = $this->svc()->shelf((array)$this->request->param(), $this->adminId());
        return app('json')->success($res['message'], $res['data']);
    }

    // ------------------------------------------------------------ 批量上/下架（≤100，show|hide）
    public function batch()
    {
        $res = $this->svc()->batch((array)$this->request->param(), $this->adminId());
        return app('json')->success($res['message'], $res['data']);
    }

    // ------------------------------------------------------------ 草稿提交审核（≤100）
    public function submit()
    {
        $res = $this->svc()->submit((array)$this->request->param(), $this->adminId());
        return app('json')->success($res['message'], $res['data']);
    }

    // ------------------------------------------------------------ 删除已通过且已下架商品（1.0.273 追加；节点 12378；软删除）
    public function delete()
    {
        // 路由 _form 已做节点鉴权；控制器再兜底（role22 无 12378 → 无权限；超管自动/role21 授）
        if (!$this->can('meishida/product/manage/delete')) {
            throw new ValidateException('没有权限访问');
        }
        $res = $this->svc()->delete((array)$this->request->param(), $this->adminId());
        return app('json')->success($res['message'], $res['data']);
    }

    // ------------------------------------------------------------ 表单 schema（P1b-2a，节点 12342）
    public function schema()
    {
        $data = $this->agent()->schemaData((array)$this->request->param(), $this->caps());
        return app('json')->success($data);
    }

    // ------------------------------------------------------------ 代录新建（P1b-2a，节点 12338）
    public function create()
    {
        try {
            $res = $this->agent()->create((array)$this->request->param(), $this->adminContext());
        } catch (ProductAgentException $e) {
            return $this->agentError($e);
        }
        return app('json')->success($res['message'], $res['data']);
    }

    // ------------------------------------------------------------ 平台编辑 full/restricted（P1b-2a，节点 12339）
    public function update()
    {
        try {
            $res = $this->agent()->update((array)$this->request->param(), $this->adminContext());
        } catch (ProductAgentException $e) {
            return $this->agentError($e);
        }
        return app('json')->success($res['message'], $res['data']);
    }

    // ------------------------------------------------------------ 图片上传（P1b-2a，节点 12341）
    public function upload()
    {
        $file = $this->request->file('file');
        if (is_array($file)) {
            $file = reset($file);
        }
        $merId = (int)$this->request->param('mer_id', 0);
        $kind = (string)$this->request->param('kind', 'main');
        $res = app()->make(ProductMediaService::class)->handle($file, $merId, $kind);
        return app('json')->success('上传成功', $res);
    }

    // ------------------------------------------------------------ 质量分重算（选中/全部≤500）
    public function qualityRecalc()
    {
        $res = $this->svc()->qualityRecalc((array)$this->request->param(), $this->adminId());
        return app('json')->success($res['message'], $res['data']);
    }

    // ------------------------------------------------------------ 导出 xlsx（按当前筛选，≤5000 行）
    public function export()
    {
        $svc = $this->svc();
        $adminId = $this->adminId();
        $params = (array)$this->request->param();

        try {
            $data = $svc->exportData($params);
            $bin = $svc->buildExportXlsx($data['rows']);
        } catch (ValidateException $e) {
            // 参数/业务校验错误按 JSON 业务错误返回（HTTP 200 + {status:400,message}）
            throw $e;
        } catch (\Throwable $e) {
            Log::error('meishida product manage export fail: ' . $e->getMessage());
            throw new ValidateException('导出失败，请稍后重试');
        }

        // 写导出日志（内部吞异常，不影响下载）
        $svc->logExport($adminId, $data['filters'], count($data['rows']), (int)$data['total'], (bool)$data['truncated']);

        $stamp = date('Ymd-His');
        $file = '每食达-平台商品-' . $stamp . '.xlsx';
        $ascii = 'meishida-product-' . $stamp . '.xlsx';

        $headers = [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($file),
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Export-Total' => (string)(int)$data['total'],
        ];
        if (!empty($data['truncated'])) {
            $headers['X-Export-Truncated'] = '1';
        }
        return response($bin, 200, $headers);
    }
}
