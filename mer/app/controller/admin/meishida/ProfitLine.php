<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：平台后台控制器（/sys/meishida/profit-line/*）
// | 路由：route/admin/meishidaProfitLine.php；权限节点 12510–12533（03c）
// | 口径：02-API契约.md §2；业务全部在 repository，控制器只做参数/权限/包络/导出流
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\ProfitLineAuth;
use app\common\repositories\meishida\ProfitLineBillRepository;
use app\common\repositories\meishida\ProfitLineChangeRepository;
use app\common\repositories\meishida\ProfitLineException;
use app\common\repositories\meishida\ProfitLineRepository;
use crmeb\basic\BaseController;
use think\App;

class ProfitLine extends BaseController
{
    /** @var ProfitLineRepository */
    private $repo;
    /** @var ProfitLineChangeRepository */
    private $chg;
    /** @var ProfitLineBillRepository */
    private $bill;

    public function __construct(App $app, ProfitLineRepository $repo, ProfitLineChangeRepository $chg, ProfitLineBillRepository $bill)
    {
        parent::__construct($app);
        $this->repo = $repo;
        $this->chg = $chg;
        $this->bill = $bill;
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function admin(): array
    {
        $raw = $this->request->adminInfo();
        $admin = ProfitLineAuth::normalizeAdmin($raw);
        if ($admin['admin_id'] <= 0) {
            $admin['admin_id'] = (int)$this->request->adminId();
        }
        if ($admin['account'] === '') {
            $admin['account'] = is_array($raw) ? (string)($raw['account'] ?? '') : (string)($raw->account ?? '');
        }
        return $admin;
    }

    private function params(): array
    {
        $p = $this->request->param();
        return is_array($p) ? $p : [];
    }

    private function filters(): array
    {
        $p = $this->params();
        $keys = ['keyword', 'mode', 'status', 'mer_id', 'change_type', 'batch_no', 'source', 'reason', 'handled',
            'include_archived', 'include_test', 'month', 'start_date', 'end_date', 'order_id', 'change_id', 'action',
            'appeal_id', 'seat', 'tab'];
        $out = [];
        foreach ($keys as $k) {
            if (array_key_exists($k, $p) && $p[$k] !== '' && $p[$k] !== null) {
                $out[$k] = $p[$k];
            }
        }
        return $out;
    }

    private function scope(array $admin): array
    {
        return ['merchant_scope' => false, 'can_include_test' => ProfitLineAuth::adminRole($admin) === ProfitLineAuth::ROLE_SUPER];
    }

    /** 统一包络：成功 {status:200,message,data}；业务异常 {status:errorCode.status,message,data:{error_code,...}} */
    private function respond(string $action, callable $fn)
    {
        try {
            $admin = $this->admin();
            ProfitLineAuth::assertAdmin($admin, $action);
            return app('json')->success($fn($admin));
        } catch (ProfitLineException $e) {
            return app('json')->make($e->status, $e->getMessage(), array_merge(['error_code' => $e->errorCode], $e->data));
        }
    }

    // ==================================================================
    // 首页 / 费率表 / 合作线详情 / 职人候选
    // ==================================================================

    public function overview()
    {
        return $this->respond('overview', function (array $admin) {
            return $this->repo->overview($admin);
        });
    }

    public function table()
    {
        return $this->respond('table', function () {
            $f = $this->filters();
            return $this->repo->table($f, (int)($f['page'] ?? $this->request->param('page', 1)), (int)($f['limit'] ?? $this->request->param('limit', 20)));
        });
    }

    public function plan()
    {
        return $this->respond('plan', function (array $admin) {
            $merId = (int)$this->request->param('mer_id', 0);
            if ($merId <= 0) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 mer_id', 400, [], 'mer_id');
            }
            return $this->repo->planDetail($merId, $admin);
        });
    }

    public function distributors()
    {
        return $this->respond('distributors', function () {
            $merId = (int)$this->request->param('mer_id', 0);
            if ($merId <= 0) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 mer_id', 400, [], 'mer_id');
            }
            return $this->repo->distributors($merId, (string)$this->request->param('keyword', ''));
        });
    }

    // ==================================================================
    // 预检 / 提交 / 审核 / 撤回 / 催办 / 回退
    // ==================================================================

    public function precheck()
    {
        return $this->respond('precheck', function (array $admin) {
            return $this->chg->precheck($this->params(), $admin);
        });
    }

    public function save()
    {
        return $this->respond('save', function (array $admin) {
            return $this->chg->submit($this->params(), $admin);
        });
    }

    public function audit()
    {
        return $this->respond('audit', function (array $admin) {
            return $this->chg->audit($this->params(), $admin);
        });
    }

    public function withdraw()
    {
        return $this->respond('withdraw', function (array $admin) {
            return $this->chg->withdraw($this->params(), $admin);
        });
    }

    public function remind()
    {
        return $this->respond('remind', function (array $admin) {
            return $this->chg->remind($this->params(), $admin);
        });
    }

    public function rollback()
    {
        return $this->respond('rollback', function (array $admin) {
            return $this->chg->rollback($this->params(), $admin);
        });
    }

    // ==================================================================
    // 变更记录 / 详情 / 重提带出 / 话术 / 操作记录 / 旧规则
    // ==================================================================

    public function changeLst()
    {
        return $this->respond('changeLst', function (array $admin) {
            $f = $this->filters();
            $page = (int)$this->request->param('page', 1);
            $limit = (int)$this->request->param('limit', 20);
            return $this->chg->changeList($f, $admin, $page, $limit);
        });
    }

    public function changeDetail()
    {
        return $this->respond('changeDetail', function (array $admin) {
            $id = (int)$this->request->param('change_id', 0);
            if ($id <= 0) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 change_id', 400, [], 'change_id');
            }
            return $this->chg->changeDetail($id, $admin);
        });
    }

    public function changePrefill()
    {
        return $this->respond('changePrefill', function (array $admin) {
            $id = (int)$this->request->param('parent_change_id', 0);
            if ($id <= 0) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 parent_change_id', 400, [], 'parent_change_id');
            }
            return $this->chg->changePrefill($id, $admin);
        });
    }

    public function changeScript()
    {
        return $this->respond('changeScript', function (array $admin) {
            $id = (int)$this->request->param('change_id', 0);
            if ($id <= 0) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 change_id', 400, [], 'change_id');
            }
            return $this->chg->changeScript($id, $admin);
        });
    }

    public function logs()
    {
        return $this->respond('logs', function (array $admin) {
            $f = $this->filters();
            return $this->chg->logs($f, $admin, (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20));
        });
    }

    public function legacy()
    {
        return $this->respond('legacy', function () {
            $f = $this->filters();
            return $this->repo->legacyList($f, (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20));
        });
    }

    // ==================================================================
    // 账单与对账 / 待核对 / 申诉
    // ==================================================================

    public function billLst()
    {
        return $this->respond('billLst', function (array $admin) {
            $f = $this->filters();
            return $this->bill->billLst($f, $this->scope($admin), (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20));
        });
    }

    public function billSummary()
    {
        return $this->respond('billSummary', function (array $admin) {
            return $this->bill->billSummary($this->filters(), $this->scope($admin));
        });
    }

    public function billDetail()
    {
        return $this->respond('billDetail', function (array $admin) {
            $orderId = (int)$this->request->param('order_id', 0);
            if ($orderId <= 0) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 order_id', 400, [], 'order_id');
            }
            return $this->bill->billDetail($orderId, $this->scope($admin));
        });
    }

    public function billExport()
    {
        try {
            $admin = $this->admin();
            ProfitLineAuth::assertAdmin($admin, 'billExport');
            $res = $this->bill->billExportCsv($this->filters(), $this->scope($admin));
            return response($res['csv'], 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . $res['file_name'] . '"',
            ]);
        } catch (ProfitLineException $e) {
            return app('json')->make($e->status, $e->getMessage(), array_merge(['error_code' => $e->errorCode], $e->data));
        }
    }

    public function pendingLst()
    {
        return $this->respond('pendingLst', function (array $admin) {
            $f = $this->filters();
            return $this->bill->pendingLst($f, $admin, (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20));
        });
    }

    public function pendingHandle()
    {
        return $this->respond('pendingHandle', function (array $admin) {
            return $this->bill->pendingHandle($this->params(), $admin);
        });
    }

    public function appealLst()
    {
        return $this->respond('appealLst', function (array $admin) {
            $f = $this->filters();
            return $this->bill->appealLst($f, $this->scope($admin), (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20));
        });
    }

    public function appealHandle()
    {
        return $this->respond('appealHandle', function (array $admin) {
            return $this->bill->appealHandle($this->params(), $admin);
        });
    }
}
