<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「分润与结算」接口（E 域）
// +----------------------------------------------------------------------
// | 角色：R4 profit-full-be｜2026-12-18｜方案 B 完整版（M1 变更单+审批 / M3 结算单）
// |
// | 只读（W3 已上线，本波复用/扩展）：
// |   GET  profit/overview     profit.view
// |   GET  profit/rule/list    profit.rule.view
// |   GET  profit/settle/list  profit.settle.view     ← 本波改为真数据（V6 结算批次 + 待结算池）
// |   GET  profit/bill/list    profit.bill.view
// |   GET  profit/todo/list    profit.view|profit.rule.view|profit.settle.view
// |   GET  profit/change/list  profit.rule.view|profit.snapshot.view  ← 本波合并 3 类变更记录
// |
// | 本波新增（路由见 patch/route-append-profit.txt，**不改 route/v6.php**，由 lead 合并）：
// |   GET  profit/change/detail   profit.rule.view|profit.snapshot.view|profit.view
// |   POST profit/change/create   profit.view                       （运营可发起，草稿）
// |   POST profit/change/submit   profit.view                       （草稿→待审）
// |   POST profit/change/decide   profit.rule.edit|profit.change.audit（超管或持码账号；阈值见服务层）
// |   POST profit/change/cancel   profit.view                       （本人或超管）
// |   POST profit/line/save       profit.rule.edit   ← 走变更单+直达生效
// |   POST profit/line/delete     profit.rule.edit   ←
// |   GET  profit/settle/detail   profit.settle.view
// |   POST profit/settle/generate profit.settle.view               （生成周批次；cron 后续接同一方法）
// |   POST profit/settle/confirm  profit.settle.view
// |   POST profit/settle/pay      profit.settle.audit ← 超管或持码账号
// |
// | 铁律：未登录 401 / 缺码 403+data.missing / 红线仅超管（V6PlatformPermService 已实现）；
// |       金额整数分；写接口 X-Idempotency-Key 幂等 + 事务 + 审计；控制器不含 SQL。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\repositories\meishida\ProfitAssignRules;
use app\common\repositories\meishida\ProfitTwoLinePlan;
use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6Support;
use app\common\services\v6\finance\V6FinanceSupport;
use app\common\services\v6\finance\V6ProfitChangeService;
use app\common\services\v6\finance\V6ProfitService;
use app\common\services\v6\finance\V6SettlementService;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class Profit extends BaseController
{
    /**
     * 分润账单排序白名单：请求值 => V6ProfitService::BILL_SORT 里的列名。
     * 只有右值会进 ORDER BY（服务侧还有一道 safeSortField 兜底）。
     */
    private const BILL_SORT_MAP = [
        'create_time' => 'create_time',
        'createdAt' => 'create_time',
        'settleTime' => 'create_time',
        'platform_fee' => 'platform_fee',
        'platformFee' => 'platform_fee',
        'distributor_fee' => 'distributor_fee',
        'merchant_gross' => 'merchant_gross',
        'merchantGross' => 'merchant_gross',
        'settle_amount' => 'settle_amount',
        'settleAmount' => 'settle_amount',
        'order_id' => 'order_id',
    ];

    /** @var V6ProfitService */
    private $svc;

    public function __construct(App $app, V6ProfitService $svc)
    {
        parent::__construct($app);
        $this->svc = $svc;
    }

    // ==================================================================
    // 只读（W3 原样）
    // ==================================================================

    /** GET /v6/api/profit/overview?period=YYYY-MM|区间&mer_id= */
    public function overview()
    {
        $params = $this->params(['period', 'date_from', 'date_to', 'mer_id']);
        $res = $this->svc->overview($params);
        return $this->respond('v6/profit/overview', $res, [
            'period' => $params['period'] ?? '',
            'mer_id' => $params['mer_id'] ?? '',
        ]);
    }

    /**
     * GET /v6/api/profit/rule/list?mer_id=&mode=&keyword=&page=&pageSize=
     * 2026-12-27 分润两线（fix wave 1 W1-H）：不再下发旧方案表（合作线 / 自然单 20-0-80 / 旧规则集）。
     * 固定返回两线两张方案卡（自然单 40/50/10；联盟内单 40/50/10，自店 60），形状沿用原列表信封。
     */
    public function ruleList()
    {
        [$page, $pageSize] = V6FinanceSupport::pageParams($this->request);
        $platform = (int)ProfitAssignRules::PLATFORM_RATE;
        $mid = (int)ProfitAssignRules::MID_POOL_RATE;
        $merchant = (int)ProfitAssignRules::MERCHANT_RATE;
        $bind = (int)ProfitAssignRules::ALLIANCE_BIND_RATE;
        $deal = (int)ProfitAssignRules::ALLIANCE_DEAL_RATE;
        $list = [
            [
                'rule_id' => 'natural',
                'rule_key' => 'natural',
                'rule_name' => '自然单',
                'mode' => ProfitTwoLinePlan::MODE,
                'mode_text' => ProfitTwoLinePlan::MODE_TEXT,
                'platform_rate' => $platform,
                'mid_rate' => $mid,
                'merchant_rate' => $merchant,
                'platform_max_rate' => $platform + $mid,
                'merchant_floor_rate' => $merchant,
                'rate' => ['platform' => $platform, 'mid' => $mid, 'merchant' => $merchant],
                'lines' => [],
                'line_count' => 0,
                'stopped_line_count' => 0,
                'legacy' => null,
                'pending_change' => null,
                'rate_text' => '平台 ' . $platform . '% / 中间 ' . $mid . '%（分给已生效分润对象；未设置或未分完归平台，平台最高 ' . ($platform + $mid) . '%）/ 商户 ' . $merchant . '%',
                'note' => '中间 ' . $mid . '% 按商户已生效的分润设置分配给对象',
            ],
            [
                'rule_id' => 'alliance',
                'rule_key' => 'alliance',
                'rule_name' => '联盟内单',
                'mode' => ProfitTwoLinePlan::MODE,
                'mode_text' => ProfitTwoLinePlan::MODE_TEXT,
                'platform_rate' => $platform,
                'bind_merchant_rate' => $bind,
                'deal_merchant_rate' => $deal,
                'self_store_rate' => $bind + $deal,
                'rate' => ['platform' => $platform, 'bind_merchant' => $bind, 'deal_merchant' => $deal, 'self_store' => $bind + $deal],
                'lines' => [],
                'line_count' => 0,
                'stopped_line_count' => 0,
                'legacy' => null,
                'pending_change' => null,
                'rate_text' => '平台 ' . $platform . '% / 绑定商户 ' . $bind . '% / 成交商户 ' . $deal . '%（自店 ' . ($bind + $deal) . '%）',
                'note' => '比例固定不可修改；联盟成员维护见联盟管理',
            ],
        ];
        $data = V6FinanceSupport::pageEnvelope($list, 2, 1, max(2, $pageSize), [
            'mode' => ProfitTwoLinePlan::MODE,
            'mode_text' => ProfitTwoLinePlan::MODE_TEXT,
            'natural' => ProfitTwoLinePlan::natural(0),
            'alliance' => ProfitTwoLinePlan::alliance(),
            'natural_baseline' => [
                'platform_rate' => $platform,
                'mid_rate' => $mid,
                'merchant_rate' => $merchant,
                'platform_max_rate' => $platform + $mid,
                'merchant_floor' => $merchant,
                'note' => '自然单固定两线口径；分润对象未设置时中间 ' . $mid . '% 归平台',
            ],
            'active_rule_set' => null,
            'rule_sets' => [],
            'summary' => ['total' => 2, 'natural' => 1, 'alliance' => 1, 'line_total' => 0, 'pending_total' => 0],
            'caliber' => ProfitTwoLinePlan::caliber(),
        ]);
        return $this->respond('v6/profit/rule/list', ['ok' => true, 'data' => $data, 'degraded' => []], [
            'page' => $page,
            'pageSize' => $pageSize,
        ]);
    }

    /** GET /v6/api/profit/settle/list?period=&status=&page=&pageSize=（真数据：V6 结算批次） */
    public function settleList()
    {
        [$page, $pageSize] = V6FinanceSupport::pageParams($this->request);
        $params = $this->params(['period', 'date_from', 'date_to', 'status']);
        /** @var V6SettlementService $svc */
        $svc = app()->make(V6SettlementService::class);
        $res = $svc->list($params, $page, $pageSize);
        return $this->respond('v6/profit/settle/list', $res, [
            'page' => $page,
            'pageSize' => $pageSize,
        ]);
    }

    /**
     * GET /v6/api/profit/bill/list?period=&status=&rule_mode=&mer_id=&keyword=&sort=&order=&page=&pageSize=
     * 2026-12-23 B1：+ order_sn_like / status[] / settle_amount_min|max / platform_fee_min|max /
     *   merchant_gross_min|max / created_from|to / sort+order（白名单）；响应带 filter_applied / filter_ignored。
     */
    public function billList()
    {
        [$page, $pageSize] = V6FinanceSupport::pageParams($this->request);

        $lf = new \app\common\services\meishida\ListFilter((array)$this->request->param());
        $sort = $lf->sort(self::BILL_SORT_MAP, 'create_time', 'desc');
        if ($sort['error'] !== null) {
            $e = $sort['error'];
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $snLike = $lf->text('order_sn_like');
        $statusList = $lf->ints('status');
        foreach ($statusList as $s) {
            if ($s < 1 || $s > 3) {
                return V6Support::err(400, 'PARAM_INVALID', 'status 仅支持 1（待结算）/ 2（已结算）/ 3（已冲正）', ['field' => 'status']);
            }
        }
        $ranges = [];
        foreach (['settle_amount', 'platform_fee', 'merchant_gross'] as $k) {
            $min = $lf->money($k . '_min');
            $max = $lf->money($k . '_max');
            $lf->rangeOk($k, $min, $max);
            $ranges[$k . '_min'] = $min;
            $ranges[$k . '_max'] = $max;
        }
        $from = $lf->dateFrom('created_from');
        $to = $lf->dateTo('created_to');
        $lf->dateRangeOk('created', $from, $to);
        if (($e = $lf->firstError()) !== null) {
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $params = $this->params(['period', 'date_from', 'date_to', 'status', 'rule_mode', 'mer_id', 'keyword']);
        // 多选优先：老单值 status 置 all，避免两个口径互斥后静默取一个
        if ($statusList) {
            $params['status'] = 'all';
        }
        $params['status_list'] = $statusList;
        $params['order_sn_like'] = $snLike;
        $params['created_from'] = $from;
        $params['created_to'] = $to;
        foreach ($ranges as $k => $v) {
            $params[$k] = $v;
        }

        // 服务侧 $orderBy 形如「列名 asc|desc」：safeSortField 取第一个 token 并比白名单，
        // safeSortDir 看是否含 ' asc'——所以这里只需拼「白名单列 + 归一后的方向」。
        $res = $this->svc->billList($params, $page, $pageSize, $sort['field'] . ' ' . $sort['dir']);

        $meta = $lf->meta();
        if (!empty($res['ok']) && is_array($res['data'] ?? null)) {
            $res['data']['filter_applied'] = $meta['filter_applied'];
            $res['data']['filter_ignored'] = $meta['filter_ignored'];
        }
        return $this->respond('v6/profit/bill/list', $res, [
            'page' => $page,
            'pageSize' => $pageSize,
            'sort' => $sort,
        ]);
    }

    /** GET /v6/api/profit/todo/list?bucket= */
    public function todoList()
    {
        $params = $this->params(['bucket']);
        $res = $this->svc->todoList($params);
        return $this->respond('v6/profit/todo/list', $res, [
            'bucket' => $params['bucket'] ?? '',
        ]);
    }

    /** GET /v6/api/profit/change/list?period=&mer_id=&status=&source=&sort=&order=&page=&pageSize= */
    public function changeList()
    {
        [$page, $pageSize] = V6FinanceSupport::pageParams($this->request);
        $orderBy = V6FinanceSupport::orderBy($this->request, V6ProfitChangeService::CHANGE_SORT, 'at', 'desc');
        $params = $this->params(['period', 'date_from', 'date_to', 'mer_id', 'status', 'source']);
        /** @var V6ProfitChangeService $svc */
        $svc = app()->make(V6ProfitChangeService::class);
        $res = $svc->changeList($params, $page, $pageSize, $orderBy);
        return $this->respond('v6/profit/change/list', $res, [
            'page' => $page,
            'pageSize' => $pageSize,
            'sort' => $orderBy,
        ]);
    }

    // ==================================================================
    // M1 变更单 + 审批（写）
    // ==================================================================

    /** GET /v6/api/profit/change/detail?change_id= */
    public function changeDetail()
    {
        $changeId = (int)$this->request->param('change_id', 0);
        if ($changeId <= 0) {
            return $this->respond('v6/profit/change/detail', [
                'ok' => false, 'http' => 400, 'code' => 'PARAM_INVALID', 'msg' => '缺少 change_id', 'field' => 'change_id',
            ]);
        }
        /** @var V6ProfitChangeService $svc */
        $svc = app()->make(V6ProfitChangeService::class);
        try {
            $res = $svc->detail($changeId);
            return $this->respond('v6/profit/change/detail', ['ok' => true, 'data' => $res], ['change_id' => $changeId]);
        } catch (\app\common\services\v6write\V6WriteException $e) {
            return $this->respond('v6/profit/change/detail', [
                'ok' => false, 'http' => $e->getHttp(), 'code' => $e->getErrorCode(), 'msg' => $e->getMessage(), 'data' => $e->getData(),
            ]);
        }
    }

    /** POST /v6/api/profit/change/create */
    public function changeCreate()
    {
        $params = $this->params([
            'mer_id', 'type', 'target_line_id', 'line_id', 'distributor_uid', 'distributor_name',
            'base_platform_rate', 'platform_rate', 'distributor_rate', 'reason',
        ]);
        return $this->write('profit/change/create', 'profit.change.create', $params, function (array $params, array $ctx) {
            /** @var V6ProfitChangeService $svc */
            $svc = app()->make(V6ProfitChangeService::class);
            return $svc->create($params, $ctx);
        });
    }

    /** POST /v6/api/profit/change/submit  （超管可带 auto_approve=1 直达生效） */
    public function changeSubmit()
    {
        $changeId = (int)$this->request->param('change_id', 0);
        $autoApprove = (int)$this->request->param('auto_approve', 0) === 1;
        $params = ['change_id' => $changeId, 'auto_approve' => $autoApprove ? 1 : 0];
        return $this->write('profit/change/submit', 'profit.change.submit', $params, function (array $params, array $ctx) {
            /** @var V6ProfitChangeService $svc */
            $svc = app()->make(V6ProfitChangeService::class);
            // auto_approve（直达生效）需「设/改分润比例与规则」权限码（超管天然有；fail-closed）
            $auto = !empty($params['auto_approve']) && app(V6PlatformPermService::class)->can((array)($ctx['admin'] ?? []), 'profit.rule.edit');
            return $svc->submit((int)$params['change_id'], $ctx, $auto);
        });
    }

    /** POST /v6/api/profit/change/decide  approve=1/0 + remark（驳回必填） */
    public function changeDecide()
    {
        $changeId = (int)$this->request->param('change_id', 0);
        $approve = (int)$this->request->param('approve', -1);
        $remark = trim((string)$this->request->param('remark', ''));
        $params = ['change_id' => $changeId, 'approve' => $approve, 'remark' => $remark];
        return $this->write('profit/change/decide', 'profit.change.decide', $params, function (array $params, array $ctx) {
            /** @var V6ProfitChangeService $svc */
            $svc = app()->make(V6ProfitChangeService::class);
            // 2026-12-31：超管、持 profit.rule.edit 的账号全量可审；仅持 profit.change.audit 的账号可审「调幅 ≤10 个百分点」的变更（阈值判定在服务层，fail-closed）
            $ctx['can_ops_audit'] = !empty($ctx['is_super'])
                ? true
                : (app(V6PlatformPermService::class)->can((array)($ctx['admin'] ?? []), 'profit.rule.edit')
                    || app(V6PlatformPermService::class)->can((array)($ctx['admin'] ?? []), 'profit.change.audit'));
            return $svc->decide((int)$params['change_id'], (int)$params['approve'], (string)$params['remark'], $ctx);
        });
    }

    /** POST /v6/api/profit/change/cancel */
    public function changeCancel()
    {
        $changeId = (int)$this->request->param('change_id', 0);
        $reason = trim((string)$this->request->param('reason', ''));
        $params = ['change_id' => $changeId, 'reason' => $reason];
        return $this->write('profit/change/cancel', 'profit.change.cancel', $params, function (array $params, array $ctx) {
            /** @var V6ProfitChangeService $svc */
            $svc = app()->make(V6ProfitChangeService::class);
            return $svc->cancel((int)$params['change_id'], (string)$params['reason'], $ctx);
        });
    }

    // ==================================================================
    // M2 合作线（走变更单；红线仅超管）
    // ==================================================================

    /** POST /v6/api/profit/line/save  （=创建+提交+超管直达通过） */
    public function lineSave()
    {
        $params = $this->params([
            'mer_id', 'line_id', 'distributor_uid', 'distributor_name',
            'platform_rate', 'distributor_rate', 'reason', 'review_remark',
        ]);
        return $this->write('profit/line/save', 'profit.line.save', $params, function (array $params, array $ctx) {
            /** @var V6ProfitChangeService $svc */
            $svc = app()->make(V6ProfitChangeService::class);
            return $svc->lineSaveDirect($params, $ctx);
        });
    }

    /** POST /v6/api/profit/line/delete  （=创建+提交+超管直达通过） */
    public function lineDelete()
    {
        $params = $this->params(['mer_id', 'line_id', 'reason', 'review_remark']);
        return $this->write('profit/line/delete', 'profit.line.delete', $params, function (array $params, array $ctx) {
            /** @var V6ProfitChangeService $svc */
            $svc = app()->make(V6ProfitChangeService::class);
            return $svc->lineDeleteDirect($params, $ctx);
        });
    }

    // ==================================================================
    // M3 结算单
    // ==================================================================

    /** GET /v6/api/profit/settle/detail?batch_id=&page=&pageSize= */
    public function settleDetail()
    {
        $batchId = (int)$this->request->param('batch_id', 0);
        [$page, $pageSize] = V6FinanceSupport::pageParams($this->request);
        if ($batchId <= 0) {
            return $this->respond('v6/profit/settle/detail', [
                'ok' => false, 'http' => 400, 'code' => 'PARAM_INVALID', 'msg' => '缺少 batch_id', 'field' => 'batch_id',
            ]);
        }
        /** @var V6SettlementService $svc */
        $svc = app()->make(V6SettlementService::class);
        try {
            // Service 已返回 ['ok'=>true,'data'=>...,'degraded'=>...]，直接交给统一信封（勿二次包装）
            $res = $svc->detail($batchId, $page, $pageSize);
            return $this->respond('v6/profit/settle/detail', $res, ['batch_id' => $batchId]);
        } catch (\app\common\services\v6write\V6WriteException $e) {
            return $this->respond('v6/profit/settle/detail', [
                'ok' => false, 'http' => $e->getHttp(), 'code' => $e->getErrorCode(), 'msg' => $e->getMessage(), 'data' => $e->getData(),
            ]);
        }
    }

    /** POST /v6/api/profit/settle/generate  period|period_start+period_end */
    public function settleGenerate()
    {
        $params = $this->params(['period', 'period_start', 'period_end', 'remark']);
        return $this->write('profit/settle/generate', 'profit.settlement.generate', $params, function (array $params, array $ctx) {
            /** @var V6SettlementService $svc */
            $svc = app()->make(V6SettlementService::class);
            return $svc->generate($params, $ctx);
        });
    }

    /** POST /v6/api/profit/settle/confirm */
    public function settleConfirm()
    {
        $batchId = (int)$this->request->param('batch_id', 0);
        $remark = trim((string)$this->request->param('remark', ''));
        $params = ['batch_id' => $batchId, 'remark' => $remark];
        return $this->write('profit/settle/confirm', 'profit.settlement.confirm', $params, function (array $params, array $ctx) {
            /** @var V6SettlementService $svc */
            $svc = app()->make(V6SettlementService::class);
            return $svc->confirm((int)$params['batch_id'], $ctx, (string)$params['remark']);
        });
    }

    /** GET /v6/api/profit/settle/preview?period=&period_start=&period_end=（待结算预览，只读；周结命令 --dry-run 同源） */
    public function settlePreview()
    {
        $params = $this->params(['period', 'period_start', 'period_end']);
        /** @var V6SettlementService $svc */
        $svc = app()->make(V6SettlementService::class);
        try {
            $res = $svc->preview($params);
        } catch (\app\common\services\v6write\V6WriteException $e) {
            $res = [
                'ok' => false,
                'http' => $e->getHttp(),
                'code' => $e->getErrorCode(),
                'msg' => $e->getMessage(),
                'data' => (array)$e->getData(),
            ];
        }
        return $this->respond('v6/profit/settle/preview', $res, ['period' => $params['period'] ?? '']);
    }

    /** POST /v6/api/profit/settle/pay  （红线：仅超管；**打款凭证必填**） */
    public function settlePay()
    {
        $batchId = (int)$this->request->param('batch_id', 0);
        $remark = trim((string)$this->request->param('remark', ''));
        $voucherNo = trim((string)$this->request->param('voucher_no', ''));
        $voucherUrl = trim((string)$this->request->param('voucher_url', ''));
        $payTime = trim((string)$this->request->param('pay_time', ''));
        if ($voucherNo === '') {
            return V6Support::err(400, 'VOUCHER_REQUIRED', '标记打款必须填写打款凭证号（银行流水号/回单号，4–64 位）；截图地址可选', ['field' => 'voucher_no']);
        }
        $params = [
            'batch_id' => $batchId,
            'remark' => $remark,
            'voucher_no' => $voucherNo,
            'voucher_url' => $voucherUrl,
            'pay_time' => $payTime,
        ];
        return $this->write('profit/settle/pay', 'profit.settlement.pay', $params, function (array $params, array $ctx) {
            /** @var V6SettlementService $svc */
            $svc = app()->make(V6SettlementService::class);
            return $svc->pay((int)$params['batch_id'], (string)$params['remark'], $ctx, [
                'voucher_no' => (string)$params['voucher_no'],
                'voucher_url' => (string)$params['voucher_url'],
                'pay_time' => (string)$params['pay_time'],
                'request_id' => (string)($params['request_id'] ?? ''),
            ]);
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** 只收集白名单参数（避免把整包 request 传进 Service） */
    private function params(array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = trim((string)$this->request->param($k, ''));
        }
        return $out;
    }

    /** 平台操作人上下文（mer_id 不由前端决定） */
    private function platformCtx(): array
    {
        $admin = [];
        $adminId = 0;
        try {
            $admin = (array)$this->request->adminInfo();
            $adminId = (int)$this->request->adminId();
        } catch (\Throwable $e) {
            $admin = [];
            $adminId = 0;
        }
        return [
            'scope' => 'platform',
            'operator_type' => 'platform_admin',
            'operator_id' => $adminId,
            'admin' => $admin,
            'is_super' => V6PlatformPermService::isSuper($admin),
            'mer_id' => 0,
        ];
    }

    /**
     * 写接口统一通道：幂等（X-Idempotency-Key）→ Service → 统一信封。
     * 返回 200 / 4xx / 409 / 5xx，重放响应与首次一致（带 replayed=true）。
     */
    private function write(string $api, string $action, array $params, callable $fn)
    {
        $ctx = $this->platformCtx();
        if ((int)$ctx['operator_id'] <= 0) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }
        $meta = [
            'operator_type' => 'platform_admin',
            'operator_id' => (int)$ctx['operator_id'],
            'mer_id' => (int)($params['mer_id'] ?? 0),
        ];
        $res = V6WriteSupport::run($action, 'platform', $params, $meta, function () use ($fn, $params, $ctx) {
            $r = $fn($params, $ctx);
            if ($r instanceof \app\common\services\v6write\V6WriteException) {
                throw $r;
            }
            return ['data' => $r];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        $this->trace($api, (int)($res['http'] ?? 200), [
            'action' => $action,
            'replayed' => !empty($res['replayed']),
        ]);
        return json($body, (int)($res['http'] ?? 200));
    }

    /**
     * 统一出参：Service 的 ['ok'=>true,...] → 200 信封；['ok'=>false,...] → 4xx 信封。
     * 失败一律带 code / message / data（参数错误带 field，便于前端内联提示）。
     */
    private function respond(string $api, array $res, array $ctx = [])
    {
        if (!empty($res['ok'])) {
            $this->trace($api, 200, array_merge($ctx, [
                'degraded' => $res['degraded'] ?? [],
            ]));
            return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
                'degraded_detail' => (array)($res['degraded_detail'] ?? []),
            ]);
        }
        $http = (int)($res['http'] ?? 400);
        $code = (string)($res['code'] ?? 'PARAM_INVALID');
        $msg = (string)($res['msg'] ?? '参数错误');
        $data = (array)($res['data'] ?? []);
        if (isset($res['field']) && $res['field'] !== '') {
            $data['field'] = (string)$res['field'];
        }
        $this->trace($api, $http, array_merge($ctx, ['code' => $code, 'field' => $data['field'] ?? '']));
        return V6Support::err($http, $code, $msg, $data ?: null);
    }

    /** 请求留痕（一行/请求，不含敏感值；失败不影响主流程） */
    private function trace(string $api, int $http, array $ctx): void
    {
        try {
            $adminId = 0;
            try {
                $adminId = (int)$this->request->adminId();
            } catch (\Throwable $e) {
                $adminId = 0;
            }
            Log::info('[v6profit.write] ' . $api, array_merge([
                'http' => $http,
                'admin_id' => $adminId,
                'at' => V6FinanceSupport::now(),
            ], $ctx));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
