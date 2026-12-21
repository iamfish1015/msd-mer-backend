<?php
// +----------------------------------------------------------------------
// | 每食达：B2b 退款后台入口（平台后台）
// +----------------------------------------------------------------------
// | 路由（route/admin/meishidaB2bRefund.php）：
// |   GET  /sys/meishida/order/b2b-refund/form/:id   退款表单（实付/已退/可退）
// |   POST /sys/meishida/order/b2b-refund            发起 B2b 退款（订单号+金额+原因）
// |   GET  /sys/meishida/order/b2b-refund/state/:id  退款进度（按订单查本地退款单）
// | 鉴权：AdminTokenMiddleware + AdminAuthMiddleware（_auth=true）
// |
// | 2026-12-13 P0-① 修复：可信退款流程（金额校验 / 幂等 / 本地先落单 /
// |   调 B2bPayService::refund / 失败告警）已下沉到 B2bRefundService::initiateRefund()，
// |   由「后台手工退款」与「售后审核同意退款」共用；本控制器只做入参映射与响应包装。
// |
// | 红线：不直接改 eb_store_order.paid；不绕过退款通知状态机改订单终态（终态只由通知驱动，
// |       保证「微信侧退钱」与「本地置已退款」同源）；金额单位：元（最多 2 位小数）。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\pay\B2bRefundService;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class B2bRefund extends BaseController
{
    /** @var B2bRefundService */
    protected $refundService;

    public function __construct(App $app, B2bRefundService $refundService)
    {
        parent::__construct($app);
        $this->refundService = $refundService;
    }

    /**
     * 退款表单数据（前端二次确认/默认金额用）
     * GET /sys/meishida/order/b2b-refund/form/:id
     */
    public function form($id)
    {
        $order = Db::name('store_order')->where('order_id', (int)$id)->find();
        if (!$order) {
            return app('json')->fail('订单不存在');
        }
        return app('json')->success($this->refundService->formData($order));
    }

    /**
     * 退款进度（按订单查本地退款单；小程序/后台复核用）
     * GET /sys/meishida/order/b2b-refund/state/:id
     */
    public function state($id)
    {
        $order = Db::name('store_order')->where('order_id', (int)$id)->find();
        if (!$order) {
            return app('json')->fail('订单不存在');
        }
        $rows = Db::name('store_refund_order')->where('order_id', (int)$id)->where('is_del', 0)
            ->field('refund_order_id,refund_order_sn,refund_price,status,status_time,create_time,refund_message,mark,admin_mark')
            ->order('refund_order_id desc')->select()->toArray();
        foreach ($rows as &$row) {
            $row['status'] = (int)$row['status'];
            $row['status_text'] = B2bRefundService::REFUND_STATUS_TEXT[$row['status']] ?? '未知状态';
        }
        unset($row);
        return app('json')->success(['order_id' => (int)$id, 'order_sn' => (string)$order['order_sn'], 'refunds' => $rows]);
    }

    /**
     * 发起 B2b 退款
     * POST /sys/meishida/order/b2b-refund
     * 参数：order_id 或 order_sn（二选一，order_id 优先）
     *      refund_amount  退款金额（元，最多 2 位小数，>0 且 ≤ 可退金额）
     *      reason         退款原因（必填，≤120 字）
     *      refund_reason  微信退款原因码 0-5（可选，默认 5=其他）
     *      request_id     幂等键（可选；同一次点击重试传同一个，<=64 位）
     */
    public function refund()
    {
        $result = $this->refundService->initiateRefund([
            'order_id' => (int)$this->request->param('order_id', 0),
            'order_sn' => trim((string)$this->request->param('order_sn', '')),
            'refund_amount' => trim((string)$this->request->param('refund_amount', '')),
            'reason' => trim((string)$this->request->param('reason', '')),
            'refund_reason' => (int)$this->request->param('refund_reason', 5),
            'request_id' => trim((string)$this->request->param('request_id', '')),
            'admin_id' => (int)$this->request->adminId(),
            'user_type' => 2,
            'source' => 'admin',
        ]);
        if (empty($result['ok'])) {
            return app('json')->fail($result['msg']);
        }
        return app('json')->success($result['msg'], $result['data']);
    }
}
