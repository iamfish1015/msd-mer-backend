<?php
// +----------------------------------------------------------------------
// | 每食达 API · 职人/业务员「我的分润账单」（P0，只读本人）
// +----------------------------------------------------------------------
// | 路由：route/api/meishidaProfitP0.php（route/api.php 自动 include；UserTokenMiddleware）
// |   前缀 /api/meishida/profit-p0
// |     GET my-bill/list    本人账单列表（distributor + staff 两个身份合并，含 identity/rate 信息）
// |     GET my-bill/detail  本人账单明细（逐单 rate_display，跨主体 404）
// |     GET my-bill/income  本期应收汇总
// | 主体由 token 决定：不接受前端传 subject_id（03 §3 铁律）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\ProfitLineException;
use app\common\services\v6\finance\V6ProfitP0SubjectService;
use crmeb\basic\BaseController;
use think\App;

class ProfitP0Bill extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /api/meishida/profit-p0/my-bill/list */
    public function myBillList()
    {
        return $this->run(function () {
            return app()->make(V6ProfitP0SubjectService::class)->myBills(
                $this->uid(),
                [
                    'period' => trim((string)$this->request->param('period', '')),
                ],
                max(1, (int)$this->request->param('page', 1)),
                max(1, min(100, (int)$this->request->param('pageSize', 20)))
            );
        });
    }

    /** GET /api/meishida/profit-p0/my-bill/detail */
    public function myBillDetail()
    {
        return $this->run(function () {
            return app()->make(V6ProfitP0SubjectService::class)->myBillDetail(
                $this->uid(),
                (int)$this->request->param('bill_id', 0)
            );
        });
    }

    /** GET /api/meishida/profit-p0/my-bill/income */
    public function myBillIncome()
    {
        return $this->run(function () {
            return app()->make(V6ProfitP0SubjectService::class)->myIncome(
                $this->uid(),
                ['period' => trim((string)$this->request->param('period', ''))]
            );
        });
    }

    // ==================================================================

    private function uid(): int
    {
        try {
            return (int)$this->request->uid();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 统一：成功走 crmeb api 信封（与老 /api/meishida 一致），失败带 error_code + status */
    private function run(callable $fn)
    {
        try {
            $res = $fn();
        } catch (ProfitLineException $e) {
            return app('json')->make($e->status, $e->getMessage(), array_merge(
                ['error_code' => $e->errorCode, 'field' => $e->field],
                (array)$e->data
            ));
        } catch (\Throwable $e) {
            return app('json')->make(500, '处理失败，请稍后重试', ['error_code' => 'INTERNAL_ERROR']);
        }
        $data = (array)($res['data'] ?? []);
        if (!empty($res['degraded'])) {
            $data['degraded'] = array_values((array)$res['degraded']);
        }
        return app('json')->success($data);
    }
}
