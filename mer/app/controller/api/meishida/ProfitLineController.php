<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：小程序 API（商户端 + 职人端）（/api/meishida/profit-line/*）
// | 路由：route/api/meishidaProfitLine.php；UserTokenMiddleware 挂载
// | 商户身份：eb_meishida_merchant_staff（role=1 管理员=主账号；其余员工只读）；职人端仅本人 uid
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\ProfitLineAuth;
use app\common\repositories\meishida\ProfitLineBillRepository;
use app\common\repositories\meishida\ProfitLineChangeRepository;
use app\common\repositories\meishida\ProfitLineException;
use app\common\repositories\meishida\ProfitLineRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class ProfitLineController extends BaseController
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

    private function uid(): int
    {
        return (int)$this->request->uid();
    }

    /** 小程序商户身份：merchant_staff.role=1 → 主账号；其余员工只读 */
    private function mer(): array
    {
        $uid = $this->uid();
        if ($uid <= 0) {
            throw ProfitLineException::fail('V4_FORBIDDEN', '请先登录', 403);
        }
        $merIdParam = (int)$this->request->param('mer_id', 0);
        try {
            // scope-batch（2026-12-20）：scoped 解析，多店账号不再串店
            $staff = app()->make(MerchantProductRepository::class)->scopedStaffRow($uid, $merIdParam, false);
        } catch (ProfitLineException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // 真歧义必须 400（不能误报 404，也不能静默挑一家店）
            if (strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', $e->getMessage(), 400);
            }
            throw ProfitLineException::fail('V4_NOT_FOUND', '未绑定商户', 404);
        }
        $merId = (int)($staff['mer_id'] ?? 0);
        if ($merId <= 0) {
            throw ProfitLineException::fail('V4_NOT_FOUND', '未绑定商户', 404);
        }
        $nick = '';
        try {
            $nick = (string)Db::name('user')->where('uid', $uid)->value('nickname');
        } catch (\Throwable $e) {
            $nick = '';
        }
        $owner = (int)($staff['role'] ?? 1) === 1;
        return ProfitLineAuth::normalizeMerchant([
            'mer_id' => $merId,
            // V5.1 P0：小程序员工 uid（判权用 MerchantPermService::can(uid, 码)）
            'uid' => $uid,
            'admin_id' => $uid,
            'account' => $nick !== '' ? $nick : ('uid' . $uid),
            'name' => $nick !== '' ? $nick : ('uid' . $uid),
            'level' => $owner ? 0 : 1,
            'source' => 'miniapp',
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

    // ================= 商户端（小程序） =================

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
            return $this->chg->merchantPending($mer, (int)$this->request->param('mark_read', 0) === 1);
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

    public function billLst()
    {
        return $this->respond('view', function (array $mer) {
            return $this->bill->billLst($this->filters(), $this->scope($mer), (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20));
        });
    }

    public function billSummary()
    {
        return $this->respond('view', function (array $mer) {
            return $this->bill->billSummary($this->filters(), $this->scope($mer));
        });
    }

    public function billDetail()
    {
        return $this->respond('view', function (array $mer) {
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

    // ================= 职人端（只读本人；不要求商户身份） =================

    public function distributorMerchants()
    {
        try {
            return app('json')->success($this->bill->distributorMerchants($this->uid()));
        } catch (ProfitLineException $e) {
            return app('json')->make($e->status, $e->getMessage(), array_merge(['error_code' => $e->errorCode], $e->data));
        }
    }

    public function distributorIncome()
    {
        try {
            return app('json')->success($this->bill->distributorIncome(
                $this->uid(), $this->filters(), (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20)
            ));
        } catch (ProfitLineException $e) {
            return app('json')->make($e->status, $e->getMessage(), array_merge(['error_code' => $e->errorCode], $e->data));
        }
    }

    public function distributorSummary()
    {
        try {
            return app('json')->success($this->bill->distributorSummary($this->uid(), $this->filters()));
        } catch (ProfitLineException $e) {
            return app('json')->make($e->status, $e->getMessage(), array_merge(['error_code' => $e->errorCode], $e->data));
        }
    }
}
