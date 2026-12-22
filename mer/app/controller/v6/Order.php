<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GET /v6/api/order/list（平台订单列表，只读）
// +----------------------------------------------------------------------
// | 权限码：order.view（路由声明）
// | include_test=1：仅超管可用（其余账号传了也按 0 处理并在 meta 声明），
// | 与已上线分润账单 can_include_test 口径一致。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\meishida\ListFilter;
use app\common\services\v6\V6OrderService;
use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Order extends BaseController
{
    /**
     * 排序白名单：请求值（前端列 key）=> 服务端列名。
     * 2026-12-22 B1：由 list 改成 map —— 前端列 key 是 createdAt/payAmount 这类驼峰，
     *   直接拿去做 order by 会 SQL 报错；映射表两头都收，SQL 里只出现右边这列常量。
     */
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

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function lst()
    {
        $admin = (array)$this->request->adminInfo();
        $wantTest = (int)$this->request->param('include_test', 0) === 1;
        $includeTest = $wantTest && V6PlatformPermService::isSuper($admin);

        [$page, $pageSize] = V6Support::pageParams($this->request);

        // ===== 2026-12-22 B1：统一筛选/排序入参（契约 06-后端白名单说明.md §2）=====
        //   name/号码 like：order_sn_like（兼容老 keyword）
        //   状态多选：status[]=1,3（兼容老 status 单值）
        //   支付方式多选：pay_type[]=1,2
        //   金额区间：pay_amount_min / pay_amount_max
        //   下单日期区间：created_from / created_to（只给日期时自动补 00:00:00 / 23:59:59）
        $lf = new ListFilter((array)$this->request->param());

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
        $snLike = $lf->text('order_sn_like');

        if (($e = $lf->firstError()) !== null) {
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        // 老调用兼容：keyword / start_time / end_time 仍然生效（新参数优先）
        $keyword = $snLike !== null ? $snLike : trim((string)$this->request->param('keyword', ''));
        $startTime = $from !== null ? $from : trim((string)$this->request->param('start_time', ''));
        $endTime = $to !== null ? $to : trim((string)$this->request->param('end_time', ''));

        $params = [
            'page' => [$page, $pageSize],
            'sort' => [$sort['field'], $sort['dir']],
            'paid' => $this->request->param('paid', ''),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'keyword' => $keyword,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'delivery_type' => trim((string)$this->request->param('delivery_type', '')),
            // 单值 status：仅在没传 status[] 时生效（老语义：-2 待付款 / 0 待发货(paid=1) / 其余原样）
            'status' => $statusList ? '' : $this->request->param('status', ''),
            'status_list' => $statusList,
            'pay_type_list' => $payTypeList,
            'pay_amount_min' => $payMin,
            'pay_amount_max' => $payMax,
            'with_sum' => $this->request->param('with_sum', '1'),
        ];
        if ($params['paid'] === '') unset($params['paid']);
        if ($params['start_time'] === '') unset($params['start_time']);
        if ($params['end_time'] === '') unset($params['end_time']);
        if ($params['delivery_type'] === '') unset($params['delivery_type']);

        /** @var V6OrderService $svc */
        $svc = app()->make(V6OrderService::class);
        $res = $svc->platformList($params, $includeTest);
        $degraded = (array)$res['degraded'];
        if ($wantTest && !$includeTest) {
            $degraded[] = 'order.include_test';
        }
        // 前端「我发了但后端没接」的可观测出口（消灭静默失效）
        $data = $res['data'];
        if (is_array($data)) {
            $meta = $lf->meta();
            $data['filter_applied'] = $meta['filter_applied'];
            $data['filter_ignored'] = $meta['filter_ignored'];
        }
        return V6Support::ok($data, array_values(array_unique($degraded)));
    }
}
