<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核 AI 助手 · 接口层（BE-1 · 2026-12-20）
// +----------------------------------------------------------------------
// | 路由（见 route/v6.php 的「商品审核 AI 助手」整块，插在 Route::miss 之前）：
// |   GET  /v6/api/product/audit/issues/:id       体检结果（规则优先，AI 开关默认 0）
// |   POST /v6/api/product/audit/autofill         代填（body: product_id, codes[]）
// |   POST /v6/api/product/audit/autofill/revert  撤回（body: batch_id）
// |   POST /v6/api/product/audit/greenpass        绿道通过（product_id 或 product_ids[]）
// |   GET  /v6/api/product/audit/reject-template/:id  驳回话术（纯文字，不调生图）
// |   GET  /v6/api/product/audit/aggregate        按商户×issue 聚合
// |   —— 以下为抽检落地必需（运维页用，额度外但同权限）——
// |   GET  /v6/api/product/audit/sample/list      抽检任务列表
// |   POST /v6/api/product/audit/sample/reject    抽检不通过（回滚 + 字典降级）
// |   POST /v6/api/product/audit/sample/pass      抽检通过
// |   GET  /v6/api/product/audit/engine/state     开关/字典版本（只读，不写）
// | 鉴权：全部走 V6PlatformAuthMiddleware；读接口 product.audit.view，
// |       写接口 product.audit.decide（fail-closed，未登录 401、缺码 403）。
// | 铁律：控制器只做参数收敛 + 信封；业务判断全在 Service；
// |       禁填字段拦截在 Service（代码级），不依赖前端隐藏。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\audit\AuditAggregateService;
use app\common\services\v6\audit\AuditAutoFillService;
use app\common\services\v6\audit\AuditGreenPassService;
use app\common\services\v6\audit\AuditIssueDetectService;
use app\common\services\v6\audit\AuditIssueDictService;
use app\common\services\v6\audit\AuditRejectTemplateService;
use app\common\services\v6\audit\AuditSupport;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class ProductAuditEngine extends BaseController
{
    /** @var AuditIssueDetectService */
    private $detect;

    public function __construct(App $app, AuditIssueDetectService $detect)
    {
        parent::__construct($app);
        $this->detect = $detect;
    }

    // ==================================================================
    // GET /v6/api/product/audit/issues/:id
    // ==================================================================
    public function issues()
    {
        $productId = (int)$this->request->param('id', 0);
        if ($productId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少商品标识', ['field' => 'id']);
        }
        $opts = [
            'ai' => $this->paramBool('ai', null),
            'image_probe' => $this->paramBool('image_probe', null),
        ];
        try {
            $res = $this->detect->detect($productId, $opts);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '体检失败，请稍后重试');
        }
        if (empty($res['ok'])) {
            return V6Support::err((int)($res['http'] ?? 500), (string)($res['code'] ?? 'ERROR'), (string)($res['message'] ?? '体检失败'), (array)($res['data'] ?? []));
        }
        $degraded = (array)($res['meta']['degraded'] ?? []);
        return V6Support::ok([
            'product_id' => (int)$res['product_id'],
            'mer_id' => (int)($res['mer_id'] ?? 0),
            'score' => (int)$res['score'],
            'grade_text' => (string)$res['grade_text'],
            'issues' => $res['issues'],
            'counts' => $res['counts'],
            'meta' => $res['meta'],
            'reject_template_api' => '/v6/api/product/audit/reject-template/' . (int)$res['product_id'],
        ], $degraded);
    }

    // ==================================================================
    // POST /v6/api/product/audit/autofill   body: {product_id, codes:[]}
    // ==================================================================
    public function autofill()
    {
        $productId = (int)$this->request->param('product_id', 0);
        $codes = $this->request->param('codes', []);
        if (!is_array($codes)) {
            $codes = V6Support::toArray($codes);
        }
        $operatorId = $this->adminId();
        /** @var AuditAutoFillService $svc */
        $svc = app()->make(AuditAutoFillService::class);
        try {
            $res = $svc->fill($productId, (array)$codes, $operatorId);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '代填失败，请稍后重试');
        }
        if (empty($res['ok'])) {
            return V6Support::err((int)($res['http'] ?? 500), (string)($res['code'] ?? 'ERROR'), (string)($res['message'] ?? '代填失败'), (array)($res['data'] ?? []));
        }
        $data = $res;
        unset($data['ok']);
        return V6Support::ok($data, []);
    }

    // ==================================================================
    // POST /v6/api/product/audit/autofill/revert   body: {batch_id}
    // ==================================================================
    public function autofillRevert()
    {
        $batchId = trim((string)$this->request->param('batch_id', ''));
        /** @var AuditAutoFillService $svc */
        $svc = app()->make(AuditAutoFillService::class);
        try {
            $res = $svc->revert($batchId, $this->adminId());
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '撤回失败，请稍后重试');
        }
        if (empty($res['ok'])) {
            return V6Support::err((int)($res['http'] ?? 500), (string)($res['code'] ?? 'ERROR'), (string)($res['message'] ?? '撤回失败'), (array)($res['data'] ?? []));
        }
        $data = $res;
        unset($data['ok']);
        return V6Support::ok($data, []);
    }

    // ==================================================================
    // POST /v6/api/product/audit/greenpass   body: {product_id} 或 {product_ids:[]}
    // ==================================================================
    public function greenpass()
    {
        $ids = [];
        $one = (int)$this->request->param('product_id', 0);
        if ($one > 0) $ids[] = $one;
        $many = $this->request->param('product_ids', []);
        if (!is_array($many)) $many = V6Support::toArray($many);
        foreach ((array)$many as $id) {
            $id = (int)$id;
            if ($id > 0) $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少 product_id 或 product_ids', ['field' => 'product_id']);
        }
        $opts = [
            'force_sample' => (bool)$this->paramBool('force_sample', false),
            'dry_run' => (bool)$this->paramBool('dry_run', false),
        ];
        /** @var AuditGreenPassService $svc */
        $svc = app()->make(AuditGreenPassService::class);
        try {
            if (count($ids) === 1) {
                $res = $svc->tryPass($ids[0], $opts, $this->adminId());
            } else {
                $res = $svc->tryPassBatch($ids, $opts, $this->adminId());
            }
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '绿道通过失败，请稍后重试');
        }
        if (empty($res['ok'])) {
            return V6Support::err((int)($res['http'] ?? 500), (string)($res['code'] ?? 'ERROR'), (string)($res['message'] ?? '绿道通过失败'), (array)($res['data'] ?? []));
        }
        $data = $res;
        unset($data['ok']);
        return V6Support::ok($data, []);
    }

    // ==================================================================
    // GET /v6/api/product/audit/reject-template/:id
    // ==================================================================
    public function rejectTemplate()
    {
        $productId = (int)$this->request->param('id', 0);
        if ($productId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少商品标识', ['field' => 'id']);
        }
        /** @var AuditRejectTemplateService $svc */
        $svc = app()->make(AuditRejectTemplateService::class);
        try {
            $res = $svc->build($productId);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '话术生成失败，请稍后重试');
        }
        if (empty($res['ok'])) {
            return V6Support::err((int)($res['http'] ?? 500), (string)($res['code'] ?? 'ERROR'), (string)($res['message'] ?? '话术生成失败'), (array)($res['data'] ?? []));
        }
        $data = $res;
        unset($data['ok']);
        return V6Support::ok($data, []);
    }

    // ==================================================================
    // GET /v6/api/product/audit/aggregate
    // ==================================================================
    public function aggregate()
    {
        $params = [
            'page' => (int)$this->request->param('page', 1),
            'pageSize' => (int)$this->request->param('pageSize', 20),
            'status' => (string)$this->request->param('status', 'pending'),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'keyword' => (string)$this->request->param('keyword', ''),
            'min_count' => (int)$this->request->param('min_count', 0),
            'only_issue' => (string)$this->request->param('only_issue', ''),
        ];
        /** @var AuditAggregateService $svc */
        $svc = app()->make(AuditAggregateService::class);
        try {
            $res = $svc->aggregate($params);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '聚合统计失败，请稍后重试');
        }
        return V6Support::ok($res, []);
    }

    // ==================================================================
    // 抽检（运维页）
    // ==================================================================
    public function sampleList()
    {
        $params = [
            'page' => (int)$this->request->param('page', 1),
            'pageSize' => (int)$this->request->param('pageSize', 20),
            'sample_status' => $this->request->param('sample_status', ''),
            'is_sampled' => $this->request->param('is_sampled', ''),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'keyword' => (string)$this->request->param('keyword', ''),
        ];
        /** @var AuditGreenPassService $svc */
        $svc = app()->make(AuditGreenPassService::class);
        try {
            $res = $svc->listSamples($params);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '抽检列表读取失败');
        }
        return V6Support::ok($res, []);
    }

    public function sampleReject()
    {
        $sampleId = (int)$this->request->param('sample_id', 0);
        $reason = trim((string)$this->request->param('reason', ''));
        if ($sampleId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少 sample_id', ['field' => 'sample_id']);
        }
        /** @var AuditGreenPassService $svc */
        $svc = app()->make(AuditGreenPassService::class);
        try {
            $res = $svc->rejectSample($sampleId, $this->adminId(), $reason);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '抽检驳回失败，请稍后重试');
        }
        if (empty($res['ok'])) {
            return V6Support::err((int)($res['http'] ?? 500), (string)($res['code'] ?? 'ERROR'), (string)($res['message'] ?? '抽检驳回失败'), (array)($res['data'] ?? []));
        }
        $data = $res;
        unset($data['ok']);
        return V6Support::ok($data, []);
    }

    public function samplePass()
    {
        $sampleId = (int)$this->request->param('sample_id', 0);
        $remark = trim((string)$this->request->param('remark', ''));
        if ($sampleId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少 sample_id', ['field' => 'sample_id']);
        }
        /** @var AuditGreenPassService $svc */
        $svc = app()->make(AuditGreenPassService::class);
        try {
            $res = $svc->passSample($sampleId, $this->adminId(), $remark);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '抽检处理失败，请稍后重试');
        }
        if (empty($res['ok'])) {
            return V6Support::err((int)($res['http'] ?? 500), (string)($res['code'] ?? 'ERROR'), (string)($res['message'] ?? '抽检处理失败'), (array)($res['data'] ?? []));
        }
        $data = $res;
        unset($data['ok']);
        return V6Support::ok($data, []);
    }

    // ==================================================================
    // GET /v6/api/product/audit/engine/state（只读：开关/字典/版本）
    // ==================================================================
    public function engineState()
    {
        /** @var AuditIssueDictService $dict */
        $dict = app()->make(AuditIssueDictService::class);
        $all = $dict->all();
        $levels = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
        $fillable = [];
        $passable = [];
        foreach ($all as $code => $r) {
            if (isset($levels[$r['level']])) $levels[$r['level']]++;
            if ((int)$r['fillable'] === 1) $fillable[] = $code;
            if ((int)$r['auto_pass'] === 1) $passable[] = $code;
        }
        return V6Support::ok([
            'switches' => [
                AuditSupport::SW_AI => AuditSupport::config(AuditSupport::SW_AI, '0'),
                AuditSupport::SW_GREENPASS => AuditSupport::config(AuditSupport::SW_GREENPASS, '0'),
                AuditSupport::SW_CATE_AUTOFIX => AuditSupport::config(AuditSupport::SW_CATE_AUTOFIX, '0'),
                AuditSupport::SW_IMAGE_PROBE => AuditSupport::config(AuditSupport::SW_IMAGE_PROBE, '1'),
                AuditSupport::SW_NOTIFY => AuditSupport::config(AuditSupport::SW_NOTIFY, '1'),
                AuditSupport::SW_SAMPLE_RATE => AuditSupport::config(AuditSupport::SW_SAMPLE_RATE, '5'),
                AuditSupport::SW_SAMPLE_RATE_NEW => AuditSupport::config(AuditSupport::SW_SAMPLE_RATE_NEW, '20'),
                AuditSupport::SW_SAMPLE_DAYS => AuditSupport::config(AuditSupport::SW_SAMPLE_DAYS, '7'),
            ],
            'dict' => [
                'source' => $dict->source(),
                'version' => $dict->version(),
                'count' => count($all),
                'levels' => $levels,
                'fillable_codes' => $fillable,
                'passable_codes' => $passable,
                'forbidden_fields' => AuditAutoFillService::FORBIDDEN_FIELDS,
            ],
            'rule_version' => AuditIssueDetectService::RULE_VERSION,
        ], []);
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** 平台管理员 admin_id（中间件注入；兜底读 adminInfo） */
    private function adminId(): int
    {
        try {
            if ($this->request->hasMacro('adminId')) {
                $id = (int)$this->request->adminId();
                if ($id > 0) return $id;
            }
        } catch (\Throwable $e) {
        }
        try {
            if ($this->request->hasMacro('adminInfo')) {
                $admin = (array)$this->request->adminInfo();
                return (int)($admin['admin_id'] ?? 0);
            }
        } catch (\Throwable $e) {
        }
        return 0;
    }

    /** 布尔参数：null = 未传（交给 Service 按开关判断） */
    private function paramBool(string $name, ?bool $default = null): ?bool
    {
        $raw = $this->request->param($name, null);
        if ($raw === null || $raw === '') return $default;
        $s = strtolower(trim((string)$raw));
        if (in_array($s, ['1', 'true', 'yes', 'on'], true)) return true;
        if (in_array($s, ['0', 'false', 'no', 'off'], true)) return false;
        return $default;
    }
}
