<?php
// +----------------------------------------------------------------------
// | 每食达 W2-3 · 退款登记控制器（线下/人工退款的一手凭证）
// +----------------------------------------------------------------------
// |   POST /v6/api/refund/register          登记（refund_status 0/-1 → 1 退款中）
// |   POST /v6/api/refund/register/confirm  确认到账（1 → 2 已退款，回写退款单/订单）
// |   GET  /v6/api/refund/register/detail   登记凭证（财务对账/审核查看）
// |
// | 入参（register）：after_sale_id / channel / trade_no / real_amount /
// |                   refund_time / voucher_images(数组|JSON|逗号串) / remark
// | 入参（confirm）：after_sale_id 或 register_no / note
// | 幂等：X-Idempotency-Key 头 / idempotency_key / request_id 任一；缺省走服务端指纹
// | 权限：路由声明 order.refund.audit（与退款审核同码，财务对账不额外开码）
// | 说明：控制器只做取参收敛，规则/写保障/审计在 V6RefundRegisterService
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6RefundRegisterService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class RefundRegister extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /v6/api/refund/register */
    public function register()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'after_sale_id' => $this->resolveAfterSaleId(),
            'channel' => (string)$this->request->param('channel', ''),
            'trade_no' => (string)$this->request->param('trade_no', ''),
            'real_amount' => $this->request->param('real_amount', null),
            'refund_time' => (string)$this->request->param('refund_time', ''),
            'voucher_images' => $this->request->param('voucher_images', $this->request->param('voucher_image', '')),
            'remark' => (string)$this->request->param('remark', ''),
        ];
        /** @var V6RefundRegisterService $svc */
        $svc = app()->make(V6RefundRegisterService::class);
        return $this->envelope($svc->register($admin, $adminId, $params));
    }

    /** POST /v6/api/refund/register/confirm */
    public function confirm()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'after_sale_id' => $this->resolveAfterSaleId(),
            'register_no' => trim((string)$this->request->param('register_no', '')),
            'note' => (string)$this->request->param('note', $this->request->param('remark', '')),
        ];
        /** @var V6RefundRegisterService $svc */
        $svc = app()->make(V6RefundRegisterService::class);
        return $this->envelope($svc->confirm($admin, $adminId, $params));
    }

    /** GET /v6/api/refund/register/detail */
    public function detail()
    {
        $params = [
            'after_sale_id' => $this->resolveAfterSaleId(),
            'order_id' => (int)$this->request->param('order_id', 0),
            'state' => $this->request->param('state', ''),
            'page' => (int)$this->request->param('page', 1),
            'pageSize' => (int)$this->request->param('pageSize', 20),
        ];
        /** @var V6RefundRegisterService $svc */
        $svc = app()->make(V6RefundRegisterService::class);
        $res = $svc->detail($params);
        return V6Support::ok($res['data'], (array)$res['degraded']);
    }

    /** after_sale_id 兼容 after_sale_id / refund_id / id 三种入参名（与 refund/decide 同口径） */
    private function resolveAfterSaleId(): int
    {
        $id = (int)$this->request->param('after_sale_id', 0);
        if ($id <= 0) $id = (int)$this->request->param('refund_id', 0);
        if ($id <= 0) $id = (int)$this->request->param('id', 0);
        return $id;
    }

    /** 统一输出：body 已由 V6WriteSupport 落库；重放时补 replayed=true */
    private function envelope(array $res)
    {
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }
}
