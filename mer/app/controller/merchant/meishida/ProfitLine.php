<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：商户 PC 控制器（/mer/meishida/profit-line/*；v4.1-coop-3 修正）
// | 路由：route/merchant/meishidaProfitLine.php（route/merchant.php 自动挂 /mer/ 组）；主账号可写，员工只读（服务端强制）
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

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

    private function mer(): array
    {
        $raw = $this->request->adminInfo();
        $a = is_array($raw) ? $raw : (is_object($raw) ? get_object_vars($raw) : []);
        $name = (string)($a['real_name'] ?? '');
        if ($name === '') {
            $name = (string)($a['account'] ?? '');
        }
        // V5.1 修复（2026-12-17）：商户登录的 adminInfo 不含 level/roles，导致主账号被误判为员工只读；
        // 此处按 adminId 从 eb_merchant_admin 兜底读取 level（0=主账号全权，>0=员工只读）。
        $lvl = array_key_exists('level', $a)
            ? (int)$a['level']
            : (int)(\think\facade\Db::name('merchant_admin')->where('merchant_admin_id', (int)$this->request->adminId())->value('level') ?? 1);
        return ProfitLineAuth::normalizeMerchant([
            'mer_id' => (int)$this->request->merId(),
            // V5.1 P0：PC 主账号无小程序 uid；员工在 PC 上走 level>0 fail-closed（P2 才开子账号）
            'uid' => 0,
            'admin_id' => (int)$this->request->adminId(),
            'account' => (string)($a['account'] ?? ''),
            'name' => $name,
            'level' => $lvl,
            'source' => 'pc',
        ]);
    }

    private function params(): array
    {
        $p = $this->request->param();
        return is_array($p) ? $p : [];
    }

    private function filters(): array
    {
        $p = $this->params();
        $out = [];
        foreach (['month', 'start_date', 'end_date', 'status', 'source', 'keyword', 'include_archived', 'page', 'limit'] as $k) {
            if (array_key_exists($k, $p) && $p[$k] !== '' && $p[$k] !== null) {
                $out[$k] = $p[$k];
            }
        }
        return $out;
    }

    private function scope(array $mer): array
    {
        return ['merchant_scope' => true, 'mer_id' => (int)$mer['mer_id'], 'can_include_test' => false];
    }

    private function respond(string $action, callable $fn)
    {
        try {
            $mer = $this->mer();
            ProfitLineAuth::assertMerchant($mer, $action);
            return app('json')->success($fn($mer));
        } catch (ProfitLineException $e) {
            return app('json')->make($e->status, $e->getMessage(), array_merge(['error_code' => $e->errorCode], $e->data));
        }
    }

    // ---- 我的分润 / 待确认 ----

    public function plan()
    {
        return $this->respond('view', function (array $mer) {
            // 2026-12-27 分润两线（fix wave 1 W1-H）：plan 读接口改写为两线固定口径（不再下发旧合作线/20-0-80）
            return $this->chg->merchantPlanTwoLine($mer);
        });
    }

    public function pending()
    {
        return $this->respond('view', function (array $mer) {
            $markRead = (int)$this->request->param('mark_read', 0) === 1;
            return $this->chg->merchantPending($mer, $markRead);
        });
    }

    public function pendingRead()
    {
        return $this->respond('edit', function (array $mer) {
            $id = (int)$this->request->param('change_id', 0);
            if ($id <= 0) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 change_id', 400, [], 'change_id');
            }
            return $this->chg->markRead($id, $mer);
        });
    }

    public function save()
    {
        return $this->respond('edit', function (array $mer) {
            return $this->chg->merchantSave($this->params(), $mer);
        });
    }

    public function confirm()
    {
        return $this->respond('confirm', function (array $mer) {
            return $this->chg->confirm($this->params(), $mer);
        });
    }

    public function receipt()
    {
        return $this->respond('view', function (array $mer) {
            return $this->chg->receipt($this->params(), $mer);
        });
    }

    public function changeLst()
    {
        return $this->respond('view', function (array $mer) {
            return $this->chg->merchantChangeList($mer, $this->filters(), (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20));
        });
    }

    // ---- 分润账单（本店；强制排除测试单） ----

    public function billLst()
    {
        // V5.1 P0：账单页需 profit.bill.view（与"我的分润"的 profit.view 分开）
        return $this->respond('bill_view', function (array $mer) {
            return $this->bill->billLst($this->filters(), $this->scope($mer), (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20));
        });
    }

    public function billSummary()
    {
        return $this->respond('bill_view', function (array $mer) {
            return $this->bill->billSummary($this->filters(), $this->scope($mer));
        });
    }

    public function billDetail()
    {
        return $this->respond('bill_view', function (array $mer) {
            $orderId = (int)$this->request->param('order_id', 0);
            if ($orderId <= 0) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 order_id', 400, [], 'order_id');
            }
            return $this->bill->billDetail($orderId, $this->scope($mer));
        });
    }

    public function billExport()
    {
        try {
            $mer = $this->mer();
            ProfitLineAuth::assertMerchant($mer, 'export');
            $res = $this->bill->billExportCsv($this->filters(), $this->scope($mer));
            return response($res['csv'], 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . $res['file_name'] . '"',
            ]);
        } catch (ProfitLineException $e) {
            return app('json')->make($e->status, $e->getMessage(), array_merge(['error_code' => $e->errorCode], $e->data));
        }
    }

    // ---- 申诉（P1） ----

    public function appeal()
    {
        return $this->respond('appeal', function (array $mer) {
            return $this->bill->appealCreate($this->params(), $mer);
        });
    }

    public function appealLst()
    {
        return $this->respond('view', function (array $mer) {
            return $this->bill->appealLst($this->filters(), $this->scope($mer), (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20));
        });
    }
}
