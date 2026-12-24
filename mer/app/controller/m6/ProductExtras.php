<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端商品标签 / 批量导入记录（只读）
// |   GET /m6/api/product/tag/list?page=&pageSize=&keyword=
// |   GET /m6/api/product/import/list?page=&pageSize=
// |   GET /m6/api/product/import/template
// | 数据源：eb_store_product_label（全局 mer_id=0 + 本店）、eb_meishida_import_job（本店）
// | 隔离：mer_id 只取会话 token；返回真实空列表 + 明确结构，不 404/500。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\V6ProductImportService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class ProductExtras extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /m6/api/product/tag/list */
    public function tagList()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $keyword = trim((string)$this->request->param('keyword', ''));
        $degraded = [];
        $list = [];
        $total = 0;
        try {
            $q = Db::name('store_product_label')->where('is_del', 0)
                ->where(function ($w) use ($merId) {
                    $w->where('mer_id', 0)->whereOr('mer_id', $merId);
                });
            if ($keyword !== '') {
                $q->whereLike('label_name', '%' . $keyword . '%');
            }
            $total = (int)(clone $q)->count();
            $rows = $q->order('sort', 'asc')->order('product_label_id', 'asc')
                ->page($page, $pageSize)->select()->toArray();
            foreach ($rows as $r) {
                $mid = (int)($r['mer_id'] ?? 0);
                $list[] = [
                    'id' => (int)$r['product_label_id'],
                    'product_label_id' => (int)$r['product_label_id'],
                    'name' => (string)($r['label_name'] ?? ''),
                    'label_name' => (string)($r['label_name'] ?? ''),
                    'status' => (int)($r['status'] ?? 0),
                    'info' => (string)($r['info'] ?? ''),
                    'sort' => (int)($r['sort'] ?? 0),
                    'type' => (int)($r['type'] ?? 0),
                    'mer_id' => $mid,
                    'scope' => $mid === 0 ? 'global' : 'merchant',
                    'create_time' => $r['create_time'] ?? null,
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'product.tag.unavailable';
        }
        return V6Support::ok([
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'mer_id' => $merId,
            'schema' => ['id', 'name', 'status', 'info', 'sort', 'type', 'mer_id', 'scope', 'create_time'],
        ], $degraded);
    }

    /** GET /m6/api/product/import/list */
    public function importList()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $degraded = [];
        $list = [];
        $total = 0;
        $statusText = [0 => '排队中', 1 => '处理中', 2 => '已完成'];
        try {
            $q = Db::name('meishida_import_job')->where('mer_id', $merId);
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
            'mer_id' => $merId,
            'schema' => ['id', 'job_id', 'file_name', 'total', 'ok', 'failed', 'status', 'status_text', 'report', 'create_time'],
        ], $degraded);
    }

    /** GET /m6/api/product/import/template */
    public function importTemplate()
    {
        try {
            /** @var V6ProductImportService $svc */
            $svc = app()->make(V6ProductImportService::class);
            return V6Support::ok($svc->template(), []);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '模板生成失败，请稍后重试');
        }
    }
}
