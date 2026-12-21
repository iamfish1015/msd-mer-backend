<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「分润 · 对账单」接口
// ----------------------------------------------------------------------
// 路由：route/v6-profit-statement.fragment.php（独立 fragment，glob 升序先于 route/v6.php 载入）
// 归属：profit-statements（对账单）｜**只读**：不写库、不改状态、不建表
// 权限码（复用现网 CATALOG，不新造）：profit.bill.view（看分润账单/对账单）
// ----------------------------------------------------------------------
// GET profit/statement/alliance           联盟对账单（按联盟圈聚合）
// GET profit/statement/alliance/detail    联盟对账明细（按商户拆分）
// GET profit/statement/alliance/export    联盟对账单导出 CSV
// GET profit/statement/external           对外合作对账单（商户 × 外部职人）
// GET profit/statement/external/export    对外合作对账单导出 CSV
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\meishida\ProfitStatementService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class ProfitStatement extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/profit/statement/alliance?period=&alliance_id=&keyword=&page=&pageSize= */
    public function allianceStatement()
    {
        return $this->read('v6/profit/statement/alliance', function () {
            return $this->svc()->allianceStatement($this->query());
        });
    }

    /** GET /v6/api/profit/statement/alliance/detail?alliance_id=&period= */
    public function allianceDetail()
    {
        return $this->read('v6/profit/statement/alliance/detail', function () {
            return $this->svc()->allianceDetail((int)$this->request->param('alliance_id', 0), $this->query());
        });
    }

    /** GET /v6/api/profit/statement/external?period=&mer_id=&distributor_uid=&keyword=&page=&pageSize= */
    public function externalStatement()
    {
        return $this->read('v6/profit/statement/external', function () {
            return $this->svc()->externalStatement($this->query());
        });
    }

    /** GET /v6/api/profit/statement/alliance/export → text/csv（UTF-8 BOM） */
    public function allianceExport()
    {
        return $this->export('alliance');
    }

    /** GET /v6/api/profit/statement/external/export → text/csv（UTF-8 BOM） */
    public function externalExport()
    {
        return $this->export('external');
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** 筛选/分页入参（只取白名单键，其他一律忽略 → 不把前端任意参数带进 SQL） */
    private function query(): array
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        return [
            'period' => trim((string)$this->request->param('period', '')),
            'alliance_id' => trim((string)$this->request->param('alliance_id', '')),
            'mer_id' => trim((string)$this->request->param('mer_id', '')),
            'distributor_uid' => trim((string)$this->request->param('distributor_uid', '')),
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /** 只读统一出参（Service 返回 ['data'=>..,'degraded'=>..]） */
    private function read(string $api, callable $fn)
    {
        try {
            $res = $fn();
        } catch (\Throwable $e) {
            try {
                Log::error('[v6profit.statement] ' . $api . ' uncaught: ' . $e->getMessage()
                    . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试');
        }
        return V6Support::ok($res['data'] ?? null, (array)($res['degraded'] ?? []));
    }

    /** CSV 导出（真文件流；失败回 JSON 信封，不返回半截 CSV） */
    private function export(string $kind)
    {
        try {
            $res = $this->svc()->exportCsv($kind, $this->query());
            return response($res['csv'], 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . rawurlencode($res['file_name']) . '"',
                'X-Export-Rows' => (string)$res['rows'],
            ]);
        } catch (\Throwable $e) {
            try {
                Log::error('[v6profit.statement] export ' . $kind . ' failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'EXPORT_FAILED', '导出失败，请稍后重试或缩小筛选范围');
        }
    }

    private function svc(): ProfitStatementService
    {
        return app()->make(ProfitStatementService::class);
    }
}
