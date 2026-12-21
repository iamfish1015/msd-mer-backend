<?php
// +----------------------------------------------------------------------
// | 每食达：平台后台「编辑商户入驻资料」控制器（1.0.267 新需求）
// | 路由：route/admin/meishidaBetaApplyEdit.php（前缀 /sys/meishida/beta-apply）
// | 能力：update（保存编辑；P1c：status=2 同步商户主档/店铺展示）/ reOcr（重新识别执照）/
// |       editLog（编辑记录）/ editMeta（判权+预填；含 sync_merchant 能力说明）
// | 鉴权：AdminTokenMiddleware + AdminAuthMiddleware；_form=meishida/beta-apply/update（节点 12300）
// | 边界：写 eb_meishida_beta_apply + eb_meishida_join_edit_log（+ P1c：eb_merchant / eb_merchant_contact /
// |       eb_msd_operation_log）；不写审核日志/时间线/通知/AI 日志；不写登录账号/密码/权限/财务/归属。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\BetaApplyEditService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class BetaApplyEditController extends BaseController
{
    /** @var BetaApplyEditService */
    protected $service;

    public function __construct(App $app, BetaApplyEditService $service)
    {
        parent::__construct($app);
        $this->service = $service;
    }

    /**
     * 保存编辑：{id, reason, fields:{...}}（兼容扁平参数）。
     * 成功：{status:200,data:{id,updated,before,after,completeness?,license_ocr,warnings,warning?,log_id}}
     * 业务失败：HTTP 200 + {status:400,message:'中文文案'}（沿用 CRMEB 语义；权限拒绝同理）。
     */
    public function update()
    {
        $input = $this->request->post();
        if (!is_array($input) || !$input) $input = $this->request->param();
        try {
            $data = $this->service->update(
                (array)$input,
                (int)$this->request->adminId(),
                $this->adminAccount(),
                (string)($this->request->ip() ?: '0.0.0.0')
            );
        } catch (ValidateException $e) {
            // 业务校验失败：HTTP 200 + body {status:400,message}（沿用 CRMEB/perm P0 语义，前端以 body.status 判断）
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('beta apply edit update fail: ' . $e->getMessage());
            return app('json')->make(500, '保存失败，请稍后重试');
        }
        $message = !empty($data['no_change']) ? '资料没有变化' : '保存成功';
        if (empty($data['no_change'])) {
            // P1c：仅在确实同步了商户字段时提示"已同步"；仅改执照/信用代码（synced=true 且 synced_fields=[]）不误报
            $sync = is_array($data['sync_merchant'] ?? null) ? $data['sync_merchant'] : [];
            if (!empty($sync['applicable'])) {
                if (!empty($sync['synced'])) {
                    if (!empty($sync['synced_fields'])) $message = '保存成功，已同步商户主档/店铺展示';
                } elseif (!empty($sync['reason'])) {
                    $message = '保存成功（商户主档未同步：' . $sync['reason'] . '）';
                }
            }
        }
        return app('json')->success($message, $data);
    }

    /**
     * 重新识别营业执照：{id, force?}。
     * 只读（不写业务表、不写日志）；OCR 识别失败仍 200 + data.ok=false + data.error。
     */
    public function reOcr()
    {
        $input = [
            'id' => (int)$this->request->param('id', $this->request->param('apply_id', 0)),
            'force' => (int)$this->request->param('force', 0),
        ];
        try {
            $data = $this->service->reOcr($input);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('beta apply edit re-ocr fail: ' . $e->getMessage());
            return app('json')->make(500, '营业执照识别异常，请稍后重试或人工核对');
        }
        return app('json')->success('ok', $data);
    }

    /** 编辑记录：GET ?id=&limit= */
    public function editLog()
    {
        $id = (int)$this->request->param('id', 0);
        $limit = (int)$this->request->param('limit', 50);
        try {
            $data = $this->service->editLog($id, $limit);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('beta apply edit log fail: ' . $e->getMessage());
            return app('json')->make(500, '获取编辑记录失败，请稍后重试');
        }
        return app('json')->success('ok', $data);
    }

    /** 判权 + 可编辑状态 + 预填字段：GET ?id= */
    public function editMeta()
    {
        $id = (int)$this->request->param('id', 0);
        try {
            $data = $this->service->meta($id);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('beta apply edit meta fail: ' . $e->getMessage());
            return app('json')->make(500, '获取编辑信息失败，请稍后重试');
        }
        return app('json')->success('ok', $data);
    }

    private function adminAccount(): string
    {
        try {
            $admin = $this->request->adminInfo();
            $account = (string)($admin['account'] ?? '');
            if ($account !== '') return $account;
        } catch (\Throwable $e) {
        }
        return 'admin';
    }
}
