<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GET /v6/api/refund/list（平台退款/售后工单列表，只读）
// +----------------------------------------------------------------------
// | 路由：主路径 /v6/api/refund/list；别名 /v6/api/order/refund/list
// |   （前端 wire-up 表第 6 行 fetchTickets 预留的是 /v6/api/order/refund/list，
// |    两条路由指向同一控制器方法，前端接哪条都能用；主路径以老板任务书为准。）
// | 权限码：order.refund.audit|order.view（任一即可；都没有 → 403 + missing=order.refund.audit）
// | 只读：不写业务表、不写审计表（GET）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\meishida\ListFilter;
use app\common\services\v6\V6RefundService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Refund extends BaseController
{
    /**
     * 排序白名单：请求值 => V6RefundService::SORTABLE 的 key（服务里再映射成带表前缀的列）。
     * 右值全部来自这里，请求里的 sort 只是一个查表 key。
     */
    private const SORT_MAP = [
        'create_time' => 'create_time',
        'createdAt' => 'create_time',
        'created_at' => 'create_time',
        'audit_time' => 'audit_time',
        'auditAt' => 'audit_time',
        'amount' => 'amount',
        'status' => 'status',
        'after_sale_id' => 'after_sale_id',
        'ticket_sn' => 'after_sale_id',
    ];

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function lst()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);

        // ===== 2026-12-23 B1：统一筛选/排序入参 =====
        $lf = new ListFilter((array)$this->request->param());

        $sort = $lf->sort(self::SORT_MAP, 'create_time', 'desc');
        if ($sort['error'] !== null) {
            $e = $sort['error'];
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $nameLike = $lf->text('name_like');
        $amountMin = $lf->money('amount_min');
        $amountMax = $lf->money('amount_max');
        $lf->rangeOk('amount', $amountMin, $amountMax);

        $from = $lf->dateFrom('created_from');
        $to = $lf->dateTo('created_to');
        $lf->dateRangeOk('created', $from, $to);

        $statusList = $lf->ints('status');
        foreach ($statusList as $s) {
            if ($s < 1 || $s > 4) {
                return V6Support::err(400, 'PARAM_INVALID', 'status 仅支持 1（待审核）/ 2（已同意）/ 3（已拒绝）/ 4（已撤销）', ['field' => 'status']);
            }
        }

        if (($e = $lf->firstError()) !== null) {
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $params = [
            'page' => $page,
            'pageSize' => $pageSize,
            'sort' => $sort['field'],
            'order' => $sort['dir'],
            'status' => $statusList ? 'all' : $this->request->param('status', 'all'),
            'status_list' => $statusList,
            'refund_status' => trim((string)$this->request->param('refund_status', '')),
            'type' => trim((string)$this->request->param('type', '')),
            'keyword' => $nameLike !== null ? $nameLike : trim((string)$this->request->param('keyword', '')),
            'order_sn' => trim((string)$this->request->param('order_sn', '')),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'amount_min' => $amountMin,
            'amount_max' => $amountMax,
            'start_time' => $from !== null ? $from : trim((string)$this->request->param('start_time', '')),
            'end_time' => $to !== null ? $to : trim((string)$this->request->param('end_time', '')),
        ];

        /** @var V6RefundService $svc */
        $svc = app()->make(V6RefundService::class);
        $res = $svc->platformList($params);

        if (isset($res['error'])) {
            $err = $res['error'];
            return V6Support::err(400, 'PARAM_INVALID', (string)($err['msg'] ?? '参数错误'), [
                'field' => (string)($err['field'] ?? ''),
            ]);
        }

        $meta = $lf->meta();
        return V6Support::ok([
            'list' => $res['list'],
            'total' => $res['total'],
            'page' => $res['page'],
            'pageSize' => $res['pageSize'],
            'summary' => $res['summary'],
            'caliber' => $res['caliber'],
            'filter_applied' => $meta['filter_applied'],
            'filter_ignored' => $meta['filter_ignored'],
        ], (array)($res['degraded'] ?? []));
    }
}
