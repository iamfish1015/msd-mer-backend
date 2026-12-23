<?php
// +----------------------------------------------------------------------
// | 每食达二开：后台 AI 资料整理（压缩包导入）
// | 路由：/api/meishida/beta-apply/admin/import/{upload,lst,detail,reply,confirm}
// | 鉴权：X-Join-Admin-Token（与入驻后台一致）
// | 说明：AI 只预填，运营确认后才写入 eb_meishida_beta_apply。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\JoinAdminAuthService;
use app\common\services\meishida\JoinImportService;
use crmeb\basic\BaseController;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class JoinImportController extends BaseController
{
    private $admin = [];

    private function adminAuthed(): bool
    {
        $token = (string)$this->request->header('x-join-admin-token', '');
        if ($token === '') $token = (string)$this->request->param('admin_token', '');
        if ($token === '') return false;
        try {
            $this->admin = app()->make(JoinAdminAuthService::class)->resolve($token);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function adminLog(string $action, int $targetId = 0, $detail = null): void
    {
        app()->make(JoinAdminAuthService::class)->log(
            $this->admin,
            $action,
            'join_import',
            $targetId,
            $detail,
            (string)($this->request->ip() ?: '0.0.0.0')
        );
    }

    private function body(): array
    {
        $data = $this->request->post();
        if (!is_array($data)) $data = [];
        if (!$data) {
            $json = json_decode((string)$this->request->getContent(), true);
            if (is_array($json)) $data = $json;
        }
        if (isset($data['files']) && is_string($data['files'])) {
            $files = json_decode($data['files'], true);
            $data['files'] = is_array($files) ? $files : [];
        }
        return $data;
    }

    /** 上传时可选归属商户：bind_apply_id 优先，其次 bind_mer_name/phone */
    private function bindFromRequest(): array
    {
        $id = (int)$this->request->param('bind_apply_id', 0);
        $name = trim((string)$this->request->param('bind_mer_name', ''));
        $phone = trim((string)$this->request->param('bind_phone', ''));
        if ($id > 0) {
            $row = Db::name('meishida_beta_apply')->where('id', $id)->field('id,mer_name,phone,profile_json,status')->find();
            if (!$row) {
                throw new ValidateException('归属品牌不存在，请刷新后重新选择');
            }
            if ((int)$row['status'] === 2) {
                throw new ValidateException('该品牌已审核完成，不能并入新资料；请取消归属后新建草稿，或联系审核处理');
            }
            $profile = json_decode((string)($row['profile_json'] ?? '{}'), true) ?: [];
            $name = trim((string)($profile['license_name'] ?? ''));
            if ($name === '') $name = (string)$row['mer_name'];
            $phone = (string)$row['phone'];
        }
        return [
            'apply_id' => $id,
            'mer_name' => mb_substr($name, 0, 80),
            'phone' => mb_substr($phone, 0, 20),
        ];
    }

    /** 上传压缩包并整理 */
    public function upload()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');

        $adminId = (int)($this->admin['id'] ?? 0);
        $rateKey = 'msd_join_import_rate_' . $adminId;
        if ((int)Cache::get($rateKey, 0) >= 20) {
            return app('json')->fail('整理太频繁，请稍后再试');
        }

        $file = $this->request->file('file');
        if (!$file) return app('json')->fail('请选择压缩包');
        $file = is_array($file) ? $file[0] : $file;
        try {
            validate(['file|压缩包' => [
                'fileSize' => JoinImportService::MAX_ZIP_BYTES,
                'fileExt' => 'zip',
                'fileMime' => 'application/zip,application/x-zip-compressed,application/octet-stream',
            ]])->check(['file' => $file]);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        }

        try {
            $bind = $this->bindFromRequest();
            $service = app(JoinImportService::class);
            $task = $service->ingest((string)$file->getRealPath(), (string)$file->getOriginalName(), $this->admin, $bind);
            Cache::set($rateKey, (int)Cache::get($rateKey, 0) + 1, 3600);
            $this->adminLog('import_upload', (int)$task['id'], [
                'zip_name' => (string)$task['zip_name'],
                'file_count' => (int)$task['file_count'],
                'ocr_status' => (string)$task['ocr_status'],
            ]);
            return app('json')->success('整理完成', $task);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('join import failed: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return app('json')->fail('整理失败，请稍后重试或联系技术');
        }
    }

    /** 多文件 / 单图上传并整理 */
    public function uploadFiles()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');

        $adminId = (int)($this->admin['id'] ?? 0);
        $rateKey = 'msd_join_import_rate_' . $adminId;
        if ((int)Cache::get($rateKey, 0) >= 20) {
            return app('json')->fail('整理太频繁，请稍后再试');
        }

        $files = $this->request->file('files');
        if (!$files) $files = $this->request->file('file');
        if (!$files) return app('json')->fail('请选择文件');
        if (!is_array($files)) $files = [$files];
        $files = array_values(array_filter($files));
        if (!$files) return app('json')->fail('请选择文件');

        try {
            $bind = $this->bindFromRequest();
            $task = app(JoinImportService::class)->ingestFiles($files, $this->admin, $bind);
            Cache::set($rateKey, (int)Cache::get($rateKey, 0) + 1, 3600);
            $this->adminLog('import_upload_files', (int)$task['id'], [
                'zip_name' => (string)$task['zip_name'],
                'file_count' => (int)$task['file_count'],
                'ocr_status' => (string)$task['ocr_status'],
            ]);
            return app('json')->success('整理完成', $task);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('join import files failed: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return app('json')->fail('整理失败，请稍后重试或联系技术');
        }
    }

    /** 搜索已有申请（归属商户） */
    public function match()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $kw = trim((string)$this->request->param('keyword', ''));
        return app('json')->success(['list' => app(JoinImportService::class)->searchApplies($kw)]);
    }

    /** 任务列表 */
    public function lst()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(50, max(1, (int)$this->request->param('limit', 20)));
        $status = (string)$this->request->param('status', '');
        $keyword = trim((string)$this->request->param('keyword', ''));
        $bound = (string)$this->request->param('bound', '');
        $data = app(JoinImportService::class)->lst($page, $limit, $status, $keyword, $bound);
        return app('json')->success($data);
    }

    /** 任务详情 */
    public function detail()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        try {
            return app('json')->success(app(JoinImportService::class)->detail($id));
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 生成/重新生成微信回复 */
    public function reply()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $data = $this->body();
        $id = (int)($data['id'] ?? 0);
        try {
            $result = app(JoinImportService::class)->saveReply(
                $id,
                is_array($data['fields'] ?? null) ? $data['fields'] : [],
                $data['files'] ?? [],
                $this->admin
            );
            return app('json')->success($result);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('join import reply failed: ' . $e->getMessage());
            return app('json')->fail('生成回复失败，请稍后重试');
        }
    }

    /** 确认入库（新建草稿 / 更新已有） */
    public function confirm()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $data = $this->body();
        $id = (int)($data['id'] ?? 0);
        try {
            $result = app(JoinImportService::class)->confirm($id, $data, $this->admin);
            $msg = !empty($result['need_choose']) ? '检测到已有申请，请选择处理方式'
                : (!empty($result['need_conflict']) ? '检测到字段冲突，请选择保留或覆盖' : '已确认入库');
            return app('json')->success($msg, $result);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('join import confirm failed: ' . $e->getMessage());
            return app('json')->fail('入库失败，请稍后重试');
        }
    }
}
