<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端 BFF · 分润「对外合作线」管理（/v6/api/profit/external/*）
// |
// | 文件：app/controller/v6/ProfitExternal.php
// | 路由：route/v6ProfitExternal.php（由 think\Http::loadRoutes 自动 glob 载入，不改既有路由文件）
// | 权限码：查看 profit.view（与分润总览同码）；审核/改区间 profit.rule.edit（红线，仅超管可授）
// |
// | 接口：
// |   GET  /v6/api/profit/external/list        对外合作列表（含待审/生效/驳回汇总）
// |   POST /v6/api/profit/external/approve     审核（1=通过 2=驳回，驳回必填原因）
// |   GET  /v6/api/profit/external/config      全局区间配置（含两条线对照表）
// |   POST /v6/api/profit/external/config/save 保存全局区间配置
// |   GET  /v6/api/profit/external/judge       单笔订单判线（只读排障：这单为什么走这条线）
// |   POST /v6/api/profit/external/backfill    历史快照补 line_type（默认 dry_run=1）
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\repositories\meishida\ProfitExternalConfig;
use app\common\repositories\meishida\ProfitExternalRepository;
use app\common\repositories\meishida\ProfitExternalRules;
use app\common\services\meishida\ProfitSplitExternalService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class ProfitExternal extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/profit/external/list */
    public function lst()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $params = [
            'page'         => $page,
            'pageSize'     => $pageSize,
            'keyword'      => trim((string)$this->request->param('keyword', '')),
            'status'       => $this->request->param('status', ''),
            'audit_status' => $this->request->param('audit_status', ''),
            'staff_type'   => $this->request->param('staff_type', ''),
            'mer_id'       => (int)$this->request->param('mer_id', 0),
        ];
        /** @var ProfitExternalRepository $repo */
        $repo = app()->make(ProfitExternalRepository::class);
        $res = $repo->platformList($params);
        $data = [
            'list'     => $res['list'],
            'total'    => $res['total'],
            'page'     => $res['page'],
            'pageSize' => $res['pageSize'],
            'summary'  => $res['summary'],
            'config'   => ProfitExternalConfig::payload(),
            'columns'  => [
                ['key' => 'staff_name', 'title' => '外部职人/渠道'],
                ['key' => 'rate_text', 'title' => '分润比例'],
                ['key' => 'status_text', 'title' => '状态'],
                ['key' => 'period_text', 'title' => '有效期'],
            ],
        ];
        return V6Support::ok($data, (array)($res['degraded'] ?? []));
    }

    /** POST /v6/api/profit/external/approve */
    public function approve()
    {
        $id = (int)$this->request->param('id', 0);
        $auditStatus = (int)$this->request->param('audit_status', 1);
        $remark = trim((string)$this->request->param('remark', ''));
        if ($id <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少 id（要审核哪一条对外合作）');
        }
        $adminId = (int)$this->request->adminId();
        try {
            /** @var ProfitExternalRepository $repo */
            $repo = app()->make(ProfitExternalRepository::class);
            $row = $repo->approve($id, $auditStatus, $adminId, $remark);
        } catch (ValidateException $e) {
            return V6Support::err(400, 'AUDIT_REJECTED', $e->getMessage());
        }
        return V6Support::ok([
            'row'     => $row,
            'summary' => $repo->platformSummary(),
            'note'    => $auditStatus === ProfitExternalRepository::AUDIT_PASS
                ? '已通过：从下一单起走对外合作线，历史订单按原快照不追溯'
                : '已驳回：商户可改比例后重新提交',
        ]);
    }

    /** GET /v6/api/profit/external/config */
    public function config()
    {
        return V6Support::ok(ProfitExternalConfig::payload());
    }

    /** POST /v6/api/profit/external/config/save */
    public function configSave()
    {
        $p = $this->request->param();
        $data = [
            'staff_min' => $p['staff_min'] ?? null,
            'staff_max' => $p['staff_max'] ?? null,
            'plat_min'  => $p['plat_min'] ?? null,
            'plat_max'  => $p['plat_max'] ?? null,
        ];
        if (array_key_exists('enabled', $p)) {
            $data['enabled'] = (int)$p['enabled'];
        }
        try {
            $cfg = (new ProfitExternalConfig())->save($data);
        } catch (ValidateException $e) {
            return V6Support::err(400, 'PARAM_INVALID', $e->getMessage());
        }
        return V6Support::ok($cfg, [], ['note' => '区间改完只影响之后的新合作；已生效的合按原比例，不追溯']);
    }

    /** GET /v6/api/profit/external/judge?order_id= */
    public function judge()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少 order_id');
        }
        $promoter = $this->request->param('promoter_uid', null);
        /** @var ProfitSplitExternalService $svc */
        $svc = app()->make(ProfitSplitExternalService::class);
        $judge = $svc->judgeOrder($orderId, $promoter === null || $promoter === '' ? null : (int)$promoter);
        return V6Support::ok($judge, (array)($judge['degraded'] ?? []));
    }

    /** POST /v6/api/profit/external/backfill */
    public function backfill()
    {
        $dryRun = (int)$this->request->param('dry_run', 1) === 1;
        $limit = (int)$this->request->param('limit', 200);
        /** @var ProfitSplitExternalService $svc */
        $svc = app()->make(ProfitSplitExternalService::class);
        $res = $svc->backfill($limit, $dryRun);
        return V6Support::ok($res, empty($res['errors']) ? [] : ['backfill_partial']);
    }

    /** GET /v6/api/profit/external/lines —— 两条线对照表（前端「一看就知道哪条线」的真源） */
    public function lines()
    {
        return V6Support::ok([
            'lines' => ProfitExternalRules::twoLineTable(),
            'config' => ProfitExternalConfig::payload(),
        ]);
    }
}
