<?php
// +----------------------------------------------------------------------
// | 每食达 P0-E：商品分类管理（平台后台）
// | 路由：/sys/meishida/cate/{lst,save,status,sort,import}
// | 说明：薄控制器，只做参数/CSV 解析/操作日志；数据与规则在 CateDefRepository
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\CateDefRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class Cate extends BaseController
{
    /** CSV 导入限制：≤200 行 / 2MB（计划 §5） */
    const IMPORT_MAX_ROWS = 200;
    const IMPORT_MAX_BYTES = 2097152;

    /** CSV 必需表头（keywords/synonyms 允许竖线分段，入库还原逗号） */
    const IMPORT_HEADER = ['code', 'parent_code', 'name', 'tier', 'group_key', 'sort', 'status', 'is_nav', 'keywords', 'synonyms', 'ai_hint'];

    protected $repository;

    public function __construct(App $app, CateDefRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 后台全树（含停用/兜底）+ 分组 + 计数；实时查库不缓存 */
    public function lst()
    {
        $status = $this->request->param('status', '');
        $filter = ($status === '' || $status === null) ? null : (int)$status;
        return app('json')->success($this->repository->adminTree($filter));
    }

    /** 新增/编辑分类（code 为业务主键，编辑禁改 code/tier） */
    public function save()
    {
        $data = $this->request->params([
            'code', 'parent_code', 'name', 'icon', 'group_key', 'sort', 'status', 'is_nav',
            'keywords', 'synonyms', 'ai_hint',
        ]);
        // 空字符串的数值字段按「未提交」处理，避免误把 status/is_nav 置 0
        foreach (['sort', 'status', 'is_nav'] as $field) {
            if ($data[$field] === '' || $data[$field] === null) unset($data[$field]);
        }
        $result = $this->repository->save($data);
        $this->oplog(
            $result['created'] ? 'create' : 'update',
            0,
            ($result['created'] ? '新增' : '编辑') . '分类 ' . $result['code'],
            $data
        );
        return app('json')->success('保存成功', $result);
    }

    /** 启用/停用（停用一级 = 整组 C 端不返回，不批量改二级） */
    public function status()
    {
        $code = trim((string)$this->request->param('code', ''));
        $status = (int)$this->request->param('status', 1);
        $result = $this->repository->setStatus($code, $status);
        $this->oplog('status', 0, '分类 ' . $code . ' 置为' . ($status === 1 ? '启用' : '停用'), $result);
        return app('json')->success('操作成功');
    }

    /** 批量排序（items:[{code,sort}]，≤100 条，整体事务） */
    public function sort()
    {
        $items = $this->request->param('items', []);
        if (is_string($items)) $items = json_decode($items, true) ?: [];
        if (!is_array($items)) throw new ValidateException('排序参数不合法');
        $updated = $this->repository->batchSort($items);
        $this->oplog('sort', 0, '批量更新排序 ' . $updated . ' 条', ['items' => $items]);
        return app('json')->success('排序已保存', ['updated' => $updated]);
    }

    /** CSV 导入（UTF-8，首行表头；keywords 内用 | 分隔，入库还原逗号） */
    public function import()
    {
        $file = $this->request->file('file');
        if (!$file) throw new ValidateException('请上传 CSV 文件');
        if ((int)$file->getSize() > self::IMPORT_MAX_BYTES) throw new ValidateException('CSV 不超过 2MB');

        $path = (string)$file->getRealPath();
        $raw = $path !== '' ? @file_get_contents($path) : false;
        if ($raw === false || $raw === '') throw new ValidateException('CSV 读取失败');

        // 去 BOM；非 UTF-8 时按 GBK 兜底转码
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) $raw = substr($raw, 3);
        if (!mb_check_encoding($raw, 'UTF-8')) $raw = (string)mb_convert_encoding($raw, 'UTF-8', 'GBK');

        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $header = null;
        $rows = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') continue;
            $cells = str_getcsv($line);
            if ($header === null) {
                $header = array_map(function ($cell) {
                    return strtolower(trim((string)$cell));
                }, $cells);
                foreach (['code', 'name'] as $required) {
                    if (!in_array($required, $header, true)) {
                        throw new ValidateException('CSV 表头缺少 ' . $required . '（模板：' . implode(',', self::IMPORT_HEADER) . '）');
                    }
                }
                continue;
            }
            $row = [];
            foreach ($header as $i => $key) {
                if ($key === '') continue;
                $row[$key] = isset($cells[$i]) ? trim((string)$cells[$i]) : '';
            }
            unset($row['__line']);
            // 全空行跳过
            if (implode('', $row) === '') continue;
            if (count($rows) >= self::IMPORT_MAX_ROWS) throw new ValidateException('单次最多导入 ' . self::IMPORT_MAX_ROWS . ' 行');
            $row['__line'] = $index + 1;
            $rows[] = $row;
        }
        if ($header === null) throw new ValidateException('CSV 表头缺失');

        $result = $this->repository->importRows($rows);
        $this->oplog(
            'import',
            0,
            sprintf('导入 CSV：新增 %d / 更新 %d / 跳过 %d', $result['created'], $result['updated'], count($result['skipped'])),
            $result
        );
        return app('json')->success('导入完成', $result);
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'cate',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
