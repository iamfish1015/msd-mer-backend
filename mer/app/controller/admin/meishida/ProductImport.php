<?php
// +----------------------------------------------------------------------
// | 每食达 H：商品批量导入（平台后台）
// | 路由：POST /sys/meishida/product-import/{validate,commit}
// | 说明：薄控制器，只做文件/参数解析、限流与操作日志；校验/写入规则在 ProductImportService
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\OperationLogRepository;
use app\common\services\meishida\ProductImportService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class ProductImport extends BaseController
{
    /** @var ProductImportService */
    protected $service;

    public function __construct(App $app, ProductImportService $service)
    {
        parent::__construct($app);
        $this->service = $service;
    }

    /**
     * 预校验：上传 CSV → 逐行 errors/warnings（绿/黄/红），不写任何业务数据
     * POST /sys/meishida/product-import/validate
     * 入参：file=CSV 文件（推荐）或 rows=JSON 数组
     */
    public function validateCsv()
    {
        $input = $this->readInput();
        $result = $this->service->validateRows($input['rows']);
        $result['ignored'] = $input['ignored'];
        $result['header'] = $input['header'];
        return app('json')->success('预校验完成', $result);
    }

    /**
     * 确认导入：逐行 upsert（事务分批 50 行），逐行返回 created/updated/fail，并写后台操作日志
     * POST /sys/meishida/product-import/commit
     * 入参：mer_id=归属商户，file=CSV 文件（推荐）或 rows=JSON 数组
     */
    public function commit()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        if ($merId <= 0) {
            throw new ValidateException('请选择归属品牌（mer_id）');
        }
        $input = $this->readInput();
        $result = $this->service->importRows($input['rows'], $merId);
        $result['ignored'] = $input['ignored'];

        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'product_import',
            'import',
            $merId,
            sprintf(
                '商品批量导入（商户 %d %s）：新增 %d / 更新 %d / 跳过 %d / 失败 %d，批次 %d×%d 行',
                $merId,
                (string)($result['mer_name'] ?? ''),
                (int)$result['created'],
                (int)$result['updated'],
                (int)$result['skipped'],
                (int)$result['failed'],
                (int)$result['batches'],
                (int)$result['batch_size']
            ),
            [
                'total' => (int)$result['total'],
                'created' => (int)$result['created'],
                'updated' => (int)$result['updated'],
                'skipped' => (int)$result['skipped'],
                'failed' => (int)$result['failed'],
            ]
        );
        return app('json')->success('导入完成', $result);
    }

    /**
     * 读取入参：优先 CSV 文件（file），兼容前端已解析好的 rows JSON
     * 返回 {rows[], ignored[], header[]}
     */
    private function readInput(): array
    {
        $file = $this->request->file('file');
        if ($file) {
            $size = (int)$file->getSize();
            if ($size <= 0) {
                throw new ValidateException('CSV 文件为空');
            }
            if ($size > ProductImportService::MAX_BYTES) {
                throw new ValidateException('CSV 不超过 2MB');
            }
            $path = (string)$file->getRealPath();
            $raw = $path !== '' ? @file_get_contents($path) : false;
            if ($raw === false || $raw === '') {
                throw new ValidateException('CSV 读取失败，请重新上传');
            }
            return $this->service->parseCsv($raw);
        }

        $rows = $this->request->param('rows', '');
        if (is_string($rows) && $rows !== '') {
            $decoded = json_decode($rows, true);
            if (!is_array($decoded)) {
                throw new ValidateException('rows 参数必须是 JSON 数组');
            }
            $rows = $decoded;
        }
        if (!is_array($rows) || !$rows) {
            throw new ValidateException('请上传 CSV 文件（file）或传入 rows');
        }
        $rows = array_values($rows);
        if (count($rows) > ProductImportService::MAX_ROWS) {
            throw new ValidateException('单次最多 ' . ProductImportService::MAX_ROWS . ' 行');
        }
        return ['rows' => $rows, 'ignored' => [], 'header' => []];
    }
}
