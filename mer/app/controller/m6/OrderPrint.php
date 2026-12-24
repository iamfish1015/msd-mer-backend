<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端面单打印（预览 / 打印 / 补打）
// |   GET  /m6/api/order/print?order_id=|order_sn=[&record=1][&reprint=0|1]
// |   POST /m6/api/order/print  {order_id|order_sn, reprint?, request_id?, paper?}
// | 返回本店订单的面单打印数据 JSON；POST（或 GET record=1）落
// | eb_meishida_print_task(doc_type=waybill) + eb_meishida_print_log 任务记录。
// | 权限：路由 order.view；mer_id 只取会话 token；跨店/不存在统一 404。
// | 说明：不接外部电子面单/打印机，仅返回浏览器打印所需数据（driver=browser）。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\M6OrderDetailService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class OrderPrint extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET：预览（默认不落任务；record=1 时落任务） */
    public function preview()
    {
        $record = (int)$this->request->param('record', 0) === 1;
        return $this->run($record);
    }

    /** POST：打印/补打，落任务与日志 */
    public function print()
    {
        return $this->run(true);
    }

    private function run(bool $record)
    {
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)$this->request->merId();
        $adminId = (int)$this->request->adminId();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $orderId = (int)$this->request->param('order_id', 0);
        $orderSn = trim((string)$this->request->param('order_sn', ''));
        if ($orderSn === '') {
            $orderSn = trim((string)$this->request->param('sn', ''));
        }
        $params = [
            'reprint' => (int)$this->request->param('reprint', 0) === 1 ? 1 : 0,
            'paper' => trim((string)$this->request->param('paper', 'waybill100x150')),
            'request_id' => trim((string)$this->request->param('request_id', '')),
            'idempotency_key' => trim((string)$this->request->param('idempotency_key', '')),
        ];
        if ($params['request_id'] === '' && $params['idempotency_key'] === '') {
            $hdr = trim((string)$this->request->header('x-idempotency-key', ''));
            if ($hdr !== '') {
                $params['request_id'] = $hdr;
            }
        }
        try {
            /** @var M6OrderDetailService $svc */
            $svc = app()->make(M6OrderDetailService::class);
            $res = $svc->printLabel(
                ['order_id' => $orderId, 'order_sn' => $orderSn],
                $merId,
                $adminId,
                $ctx,
                $params,
                $record
            );
        } catch (\Throwable $e) {
            try {
                \think\facade\Log::error('[m6.order.print] ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试');
        }
        if (empty($res['ok'])) {
            return V6Support::err((int)$res['http'], (string)$res['code'], (string)$res['msg'], $res['data']);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []));
    }
}
