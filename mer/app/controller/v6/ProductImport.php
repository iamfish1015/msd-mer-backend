<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 商品批量导入控制器
// |   POST /v6/api/product/import            _perm product.import
// |     body: { rows:[{store_name,cate_name,price,cost,stock,unit_name,bar_code,origin,shelf_life,storage_temp}],
// |             dry_run:1|0, mer_id?:int, text?:csv, idempotency_key? }
// |     或 multipart: file=CSV 文件 + mer_id + dry_run
// |   GET  /v6/api/product/import/template   _perm product.manage.view
// | 说明：控制器只做入参收敛（rows / CSV 文本 / 上传文件三选一）与信封；规则在 V6ProductImportService。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6ProductImportService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Db;

class ProductImport extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/product/import/template */
    public function template()
    {
        /** @var V6ProductImportService $svc */
        $svc = app()->make(V6ProductImportService::class);
        return V6Support::ok($svc->template(), []);
    }

    /** POST /v6/api/product/import */
    public function import()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();

        $dryRun = (int)$this->request->param('dry_run', 0) === 1 ? 1 : 0;
        $merId = (int)$this->request->param('mer_id', 0);

        $rows = $this->request->param('rows', null);
        if (is_string($rows) && trim($rows) !== '') {
            $decoded = json_decode($rows, true);
            $rows = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($rows)) {
            $rows = [];
        }

        $text = '';
        $file = $this->request->file('file');
        if ($file) {
            try {
                $size = (int)$file->getSize();
                if ($size <= 0) {
                    return V6Support::err(400, 'PARAM_INVALID', 'CSV 文件为空', ['field' => 'file']);
                }
                if ($size > V6ProductImportService::MAX_BYTES) {
                    return V6Support::err(400, 'IMPORT_TOO_LARGE', 'CSV 不超过 2MB', ['field' => 'file']);
                }
                $path = (string)$file->getRealPath();
                $raw = $path !== '' ? @file_get_contents($path) : false;
                $text = is_string($raw) ? $raw : '';
            } catch (ValidateException $e) {
                return V6Support::err(400, 'PARAM_INVALID', $e->getMessage(), ['field' => 'file']);
            }
        }
        if ($text === '') {
            $text = (string)$this->request->param('text', '');
            if ($text === '') {
                $text = (string)$this->request->param('csv', '');
            }
            if ($text === '') {
                $text = (string)$this->request->param('csv_text', '');
            }
        }

        $body = [
            'rows' => $rows,
            'text' => $text,
            'dry_run' => $dryRun,
            'mer_id' => $merId,
        ];

        /** @var V6ProductImportService $svc */
        $svc = app()->make(V6ProductImportService::class);
        $res = $svc->import($admin, $adminId, $body);

        $envelope = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $envelope['replayed'] = true;
        }
        return json($envelope, (int)($res['http'] ?? 200));
    }

    /**
     * GET /v6/api/product/import/list?mer_id=&page=&pageSize=
     * 平台端批量导入记录（真实读 eb_meishida_import_job；空表返回空列表 + 明确结构）。
     */
    public function list()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $merId = (int)$this->request->param('mer_id', 0);
        $degraded = [];
        $list = [];
        $total = 0;
        $statusText = [0 => '排队中', 1 => '处理中', 2 => '已完成'];
        try {
            $q = Db::name('meishida_import_job');
            if ($merId > 0) {
                $q->where('mer_id', $merId);
            }
            $total = (int)(clone $q)->count();
            $rows = $q->order('job_id', 'desc')->page($page, $pageSize)->select()->toArray();
            foreach ($rows as $r) {
                $st = (int)($r['status'] ?? 0);
                $report = null;
                if (!empty($r['report_json'])) {
                    $d = json_decode((string)$r['report_json'], true);
                    $report = is_array($d) ? $d : null;
                }
                $list[] = [
                    'id' => (int)$r['job_id'],
                    'job_id' => (int)$r['job_id'],
                    'mer_id' => (int)($r['mer_id'] ?? 0),
                    'file_name' => (string)($r['file_name'] ?? ''),
                    'total' => (int)($r['total'] ?? 0),
                    'ok' => (int)($r['ok'] ?? 0),
                    'failed' => (int)($r['failed'] ?? 0),
                    'status' => $st,
                    'status_text' => $statusText[$st] ?? ('状态' . $st),
                    'report' => $report,
                    'create_time' => $r['create_time'] ?? null,
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'product.import.list.unavailable';
        }
        return V6Support::ok([
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ], $degraded);
    }
}
