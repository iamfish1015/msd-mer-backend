<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「我的对账单」接口
// ----------------------------------------------------------------------
// 路由：route/m6-profit-statement.fragment.php（glob 升序先于 route/m6.php 载入）
// 归属：profit-statements（对账单）｜**只读**
// 权限码（复用商户端 CATALOG）：profit.bill.view（看分润账单/对账单；店主天然全权，员工须店主显式授权该码）
// 隔离：mer_id 只取会话（V6MerchantAuthMiddleware 注入 $this->request->merId()），
//       前端传的 mer_id 一律忽略 —— 商户 A 不能查商户 B 的对账单。
// -----------------------------------------------------------------------
// GET profit/statement          我的对账单（brand=品牌联盟 / external=对外合作；不传=两条线都给）
// GET profit/statement/export   我的对账单导出 CSV
// +----------------------------------------------------------------------

namespace app\controller\m6;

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

    /** GET /m6/api/profit/statement?period=&line=brand|external */
    public function mine()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return V6Support::err(403, 'MERCHANT_REQUIRED', '未绑定品牌');
        }
        try {
            $res = app()->make(ProfitStatementService::class)->myStatement($merId, $this->query());
        } catch (\Throwable $e) {
            try {
                Log::error('[m6profit.statement] mine uncaught: ' . $e->getMessage()
                    . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试');
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []));
    }

    /** GET /m6/api/profit/statement/export?period=&line= → text/csv（UTF-8 BOM） */
    public function export()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return V6Support::err(403, 'MERCHANT_REQUIRED', '未绑定品牌');
        }
        try {
            $res = app()->make(ProfitStatementService::class)->exportCsv('mine', $this->query(), $merId);
            return response($res['csv'], 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . rawurlencode($res['file_name']) . '"',
                'X-Export-Rows' => (string)$res['rows'],
            ]);
        } catch (\Throwable $e) {
            try {
                Log::error('[m6profit.statement] export failed: ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'EXPORT_FAILED', '导出失败，请稍后重试或缩小筛选范围');
        }
    }

    /** 筛选入参白名单（mer_id 不接收，只认会话） */
    private function query(): array
    {
        return [
            'period' => trim((string)$this->request->param('period', '')),
            'line' => trim((string)$this->request->param('line', '')),
            'page' => 1,
            'pageSize' => 100,
        ];
    }
}
