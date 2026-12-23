<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · GET /m6/api/order/list（本店订单，含剩余发货时长）
// +----------------------------------------------------------------------
// | 2026-12-23 B1：接统一筛选/排序入参（与 /v6/api/order/list 同一份 ListFilter 口径）
// |   order_sn_like / status[] / pay_type[] / pay_amount_min|max / created_from|to /
// |   delivery_type[] / sort+order；响应带 filter_applied / filter_ignored。
// |   status 的 0 / -2 两个派生口径原样保留（见 V6OrderService::applyFilters），未简化成 IN。
// | 待发货页（商户待发货 / 商户配送单）复用本接口：
// |   商户待发货 = status[]=0；商户配送单 = delivery_type[]=2（同城配送）等。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\meishida\ListFilter;
use app\common\services\v6\V6OrderService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Order extends BaseController
{
    /** 排序白名单：请求值 => 服务里带表前缀的列名（右值只来自这里） */
    private const SORT_MAP = [
        'create_time' => 'create_time',
        'createdAt' => 'create_time',
        'created_at' => 'create_time',
        'pay_time' => 'pay_time',
        'payTime' => 'pay_time',
        'pay_price' => 'pay_price',
        'payAmount' => 'pay_price',
        'pay_amount' => 'pay_price',
        'order_id' => 'order_id',
        'status' => 'status',
        'total_num' => 'total_num',
    ];

    /**
     * 商户端页签码 → 后端status。
     * 前端（merchant/OrderList.vue、DeliveryPending.vue）发的是**页签词**（pending_ship 等），
     * 老代码 `(int)'pending_ship'` = 0 → 退化为「status=0」，把未付款单混进待发货（生产实证订单 553）。
     * 这里显式映射到「派生口径」：unpaid / pending_ship 走 applyFilters 里的两个特殊分支。
     */
    private const STATUS_WORD = [
        'unpaid' => -2,
        'pending_ship' => 0,
        'shipped' => 1,
        'done' => 3,
        'refund' => -1,
        'all' => '',
    ];

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function lst()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        [$page, $pageSize] = V6Support::pageParams($this->request);

        $src = (array)$this->request->param();
        $statusRaw = $src['status'] ?? '';
        if (!is_array($statusRaw)) {
            $statusRaw = trim((string)$statusRaw);
        }
        if (is_string($statusRaw) && $statusRaw !== '' && !preg_match('/^-?\d+(,-?\d+)*$/', $statusRaw)) {
            $words = array_map(static function ($w) {
                return strtolower(trim($w));
            }, explode(',', $statusRaw));
            $codes = [];
            foreach ($words as $w) {
                if (!array_key_exists($w, self::STATUS_WORD)) {
                    return V6Support::err(400, 'PARAM_INVALID', 'status 不支持「' . $w . '」：可用 unpaid / pending_ship / shipped / done / refund / all，或后端码 -2/0/1/3/-1（多选用逗号分隔）', ['field' => 'status']);
                }
                $c = self::STATUS_WORD[$w];
                if ($c !== '') {
                    $codes[] = (string)$c;
                }
            }
            $src['status'] = implode(',', $codes);
        }

        $lf = new ListFilter($src);

        $sort = $lf->sort(self::SORT_MAP, 'create_time', 'desc');
        if ($sort['error'] !== null) {
            $e = $sort['error'];
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $payMin = $lf->money('pay_amount_min');
        $payMax = $lf->money('pay_amount_max');
        $lf->rangeOk('pay_amount', $payMin, $payMax);

        $from = $lf->dateFrom('created_from');
        $to = $lf->dateTo('created_to');
        $lf->dateRangeOk('created', $from, $to);

        $statusList = $lf->ints('status');
        $payTypeList = $lf->ints('pay_type');
        $deliveryTypeList = $lf->ints('delivery_type');
        $snLike = $lf->text('order_sn_like');

        if (($e = $lf->firstError()) !== null) {
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $params = [
            'page' => [$page, $pageSize],
            'sort' => [$sort['field'], $sort['dir']],
            // 单值 status 只在没传 status[] 时生效（老语义：-2 待付款 / 0 待发货(paid=1) / 其余原样）
            'status' => $statusList ? '' : $this->request->param('status', ''),
            'status_list' => $statusList,
            'pay_type_list' => $payTypeList,
            'delivery_type_list' => $deliveryTypeList,
            'paid' => $this->request->param('paid', ''),
            'keyword' => $snLike !== null ? $snLike : trim((string)$this->request->param('keyword', '')),
            'start_time' => $from !== null ? $from : trim((string)$this->request->param('start_time', '')),
            'end_time' => $to !== null ? $to : trim((string)$this->request->param('end_time', '')),
            'pay_amount_min' => $payMin,
            'pay_amount_max' => $payMax,
            'with_sum' => $this->request->param('with_sum', '1'),
        ];
        if (($dt = trim((string)$this->request->param('delivery_type', ''))) !== '' && !$deliveryTypeList) {
            $params['delivery_type'] = $dt;
        }
        if ($params['status'] === '') unset($params['status']);
        if ($params['paid'] === '') unset($params['paid']);
        if ($params['start_time'] === '') unset($params['start_time']);
        if ($params['end_time'] === '') unset($params['end_time']);

        /** @var V6OrderService $svc */
        $svc = app()->make(V6OrderService::class);
        $res = $svc->merchantList($merId, $params);

        $data = $res['data'];
        if (is_array($data)) {
            $meta = $lf->meta();
            $data['filter_applied'] = $meta['filter_applied'];
            $data['filter_ignored'] = $meta['filter_ignored'];
        }
        return V6Support::ok($data, (array)$res['degraded']);
    }
}
