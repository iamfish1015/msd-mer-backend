<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 分润与账单只读接口
// |   ① GET /m6/api/bill/list    分润账单明细（逐单 8 列）
// |   ② GET /m6/api/bill/summary 账单汇总（本期应收/已收/逾期 + 三项分佣）
// +----------------------------------------------------------------------
// | 权限码：profit.bill.view（**不是** profit.view —— profit.view 是「看分润比例/合作线」）
// | 隔离：mer_id 只取会话（app\Request::merId()），前端传 mer_id 一律忽略。
// | 术语（严格）：平台分润佣金 / 分销职人佣金 / 商户毛利；禁止「平台抽成/服务费/毛利池/留存」。
// | 口径：见 MerchantBillListRepository 头注释（列表）与 summary() 注释（汇总）。
// | 只读：不写业务表、不写审计表。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\repositories\meishida\v6m6\MerchantBillListRepository;
use app\common\services\meishida\v6m6\V6M6Caliber;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Bill extends BaseController
{
    /** @var MerchantBillListRepository */
    private $repo;

    public function __construct(App $app, MerchantBillListRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    /** GET /m6/api/bill/list?date_from=&date_to=&status=&page=&pageSize= */
    public function lst()
    {
        $merId = (int)$this->request->merId();
        $adminId = (int)$this->request->adminId();
        [$page, $pageSize] = V6Support::pageParams($this->request);

        $params = [
            'date_from' => trim((string)$this->request->param('date_from', '')),
            'date_to' => trim((string)$this->request->param('date_to', '')),
            'status' => trim((string)$this->request->param('status', 'all')),
            'page' => $page,
            'pageSize' => $pageSize,
        ];

        $res = $this->repo->paginate($merId, $params);

        // 参数非法：HTTP 400 + code=PARAM_INVALID + field（前端表单内联提示）
        if (isset($res['error'])) {
            $err = $res['error'];
            return V6Support::err(400, (string)($err['code'] ?? 'PARAM_INVALID'), (string)($err['msg'] ?? '参数错误'),
                ['field' => (string)($err['field'] ?? '')]);
        }

        $meta = (array)($res['meta'] ?? []);
        V6M6Caliber::trace('m6/bill/list', $merId, $adminId, [
            'date_from' => $params['date_from'],
            'date_to' => $params['date_to'],
            'status' => $params['status'],
            'rows' => count($res['list'] ?? []),
            'total' => (int)($res['total'] ?? 0),
            'degraded' => $meta['degraded'] ?? [],
        ]);

        return V6Support::ok([
            'list' => $res['list'],
            'total' => $res['total'],
            'page' => $res['page'],
            'pageSize' => $res['pageSize'],
            'summary' => $meta['summary'] ?? null,
            'caliber' => $this->caliberOf($meta),
            'mer_id' => $merId,
        ], (array)($meta['degraded'] ?? []), [
            'degraded_detail' => (array)($meta['degraded_detail'] ?? []),
        ]);
    }

    /** GET /m6/api/bill/summary?period=YYYY-MM | YYYY-MM-DD~YYYY-MM-DD */
    public function summary()
    {
        $merId = (int)$this->request->merId();
        $adminId = (int)$this->request->adminId();
        $params = [
            'period' => trim((string)$this->request->param('period', '')),
            'date_from' => trim((string)$this->request->param('date_from', '')),
            'date_to' => trim((string)$this->request->param('date_to', '')),
        ];

        $res = $this->repo->summary($merId, $params);
        if (isset($res['error'])) {
            $err = $res['error'];
            return V6Support::err(400, (string)($err['code'] ?? 'PARAM_INVALID'), (string)($err['msg'] ?? '参数错误'),
                ['field' => (string)($err['field'] ?? '')]);
        }

        V6M6Caliber::trace('m6/bill/summary', $merId, $adminId, [
            'period' => $params['period'],
            'degraded' => $res['degraded'] ?? [],
        ]);

        $caliber = $this->caliberOf((array)($res['caliber'] ?? []));
        return V6Support::ok(array_merge([
            'mer_id' => $merId,
            'caliber' => $caliber,
        ], (array)($res['data'] ?? [])), (array)($res['degraded'] ?? []), [
            'degraded_detail' => (array)($caliber['degraded_detail'] ?? []),
        ]);
    }

    /** c01 meta → V6 统一 caliber（version 归一 + degraded 字段上提到信封） */
    private function caliberOf(array $meta): array
    {
        $caliber = $meta;
        $caliber['version'] = (string)($meta['caliber'] ?? V6M6Caliber::CALIBER_VERSION);
        unset($caliber['caliber'], $caliber['degraded']);
        return $caliber;
    }
}
