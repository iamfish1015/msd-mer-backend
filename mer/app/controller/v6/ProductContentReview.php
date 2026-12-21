<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「AI 内容巡检」接口
// +----------------------------------------------------------------------
// | 路由（append 到 route/v6.php 登录组内，见 route/v6-content-review.fragment.php）：
// |   GET  /v6/api/product/content-review/list     巡检列表（分数低优先，按等级/状态/商户/关键词筛）
// |   GET  /v6/api/product/content-review/detail   单条建议详情（逐段 before/after + 采纳留痕）
// |   POST /v6/api/product/content-review/trigger  手动触发（单商品，或批量 ≤10）
// |   GET  /v6/api/product/content-review/state    运维只读：开关/预算/今日成本（不调模型）
// |
// | 权限码：product.content.view（路由 option['_perm']，中间件 fail-closed 拦截）
// | 铁律：只读 + 只调度；本控制器不写商品表、不改审核状态、不给通过/驳回结论。
// |       手动触发同样受 AI 开关/日预算/任务配额约束（关闭时只跑规则，不发通知）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\content\AiContentInspectService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class ProductContentReview extends BaseController
{
    /** @var AiContentInspectService */
    private $svc;

    public function __construct(App $app, AiContentInspectService $svc)
    {
        parent::__construct($app);
        $this->svc = $svc;
    }

    // ==================================================================
    // GET /v6/api/product/content-review/list
    // ==================================================================
    public function lst()
    {
        $params = [
            'page' => (int)$this->request->param('page', 1),
            'size' => (int)$this->request->param('size', 20),
            'grade' => (string)$this->request->param('grade', ''),
            'status' => (string)$this->request->param('status', ''),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'adopt_status' => (string)$this->request->param('adopt_status', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
            'max_score' => $this->request->param('max_score', ''),
            'sort' => (string)$this->request->param('sort', 'low_first'),
            'days' => (int)$this->request->param('days', 0),
        ];
        try {
            $data = $this->svc->platformList($params);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '巡检列表读取失败，请稍后重试');
        }
        $size = max(1, min(100, (int)$params['size']));
        return V6Support::ok([
            'total' => (int)$data['total'],
            'list' => $data['list'],
            'kpi' => $data['kpi'],
            'caliber' => $data['caliber'],
        ]);
    }

    // ==================================================================
    // GET /v6/api/product/content-review/detail?review_id=1001
    // ==================================================================
    public function detail()
    {
        $reviewId = (int)$this->request->param('review_id', 0);
        if ($reviewId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少建议记录标识', ['field' => 'review_id']);
        }
        try {
            $res = $this->svc->platformDetail($reviewId);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '巡检详情读取失败，请稍后重试');
        }
        if (!empty($res['not_found'])) {
            return V6Support::err(404, 'NOT_FOUND', '建议记录不存在或已过期', ['review_id' => $reviewId]);
        }
        return V6Support::ok($res['data'] ?? [], []);
    }

    // ==================================================================
    // POST /v6/api/product/content-review/trigger
    // body: {"product_id":852} 或 {"product_ids":[852,853,...]}（≤10）
    // ==================================================================
    public function trigger()
    {
        $payload = (array)$this->request->param();
        try {
            $res = $this->svc->trigger($payload);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '触发巡检失败，请稍后重试');
        }
        if (!empty($res['bad_param'])) {
            $field = (string)$res['bad_param'];
            if ($field === 'too_many') {
                return V6Support::err(400, 'PARAM_INVALID', '一次最多触发 10 个商品', ['max' => 10]);
            }
            return V6Support::err(400, 'PARAM_INVALID', '缺少商品标识', ['field' => 'product_id']);
        }
        return V6Support::ok([
            'queued' => (int)($res['queued'] ?? 0),
            'results' => $res['results'] ?? [],
            'cost_cny' => (float)($res['cost_cny'] ?? 0),
            'cost_estimate_cny' => (float)($res['cost_estimate_cny'] ?? 0),
        ], []);
    }

    // ==================================================================
    // GET /v6/api/product/content-review/state
    // ==================================================================
    public function state()
    {
        try {
            return V6Support::ok($this->svc->state(), []);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '巡检状态读取失败，请稍后重试');
        }
    }
}
