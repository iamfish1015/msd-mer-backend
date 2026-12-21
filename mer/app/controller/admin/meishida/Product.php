<?php
// +----------------------------------------------------------------------
// | 每食达：mer 后台「商品审核」（P0；由 join SP 商品审核台迁移，2026-12-15）
// | 路由前缀：/sys/meishida/product/audit/*；AdminToken + AdminAuth（_form 节点）
// | 数据真源：eb_store_product + eb_meishida_product_ext.audit_status
// |   0草稿 1待审 2驳回 3已通过；通过=is_show=1/status=1 + SPU 同步 + 通知
// | 权限：菜单 12320 商品审核；节点 12321 列表 / 12322 详情 / 12323 AI 初审 /
// |       12324 通过驳回 / 12325 批量通过 / 12326 审核开关（role21 默认授予；role22 可勾选）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MerchantNoticeRepository;
use app\common\repositories\store\product\SpuRepository;
use app\common\services\meishida\NoticeDispatchService;
use app\common\services\meishida\ProductAiReviewService;
use app\common\services\meishida\ProductAuditPrecheckService;
use app\common\services\meishida\ProductAuditGuardService;
use app\common\services\meishida\ProductAuditOperatorService;
use app\common\services\meishida\ProductAuditRuleService;
use app\common\services\meishida\ProductPublishGuardService;
use app\common\services\meishida\ProductAuditConfig;
use app\common\services\meishida\ProductMaterialPendingService;
use app\common\services\meishida\QualityScoreService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class Product extends BaseController
{
    const AUDIT_DRAFT = 0;
    const AUDIT_PENDING = 1;
    const AUDIT_REJECTED = 2;
    const AUDIT_APPROVED = 3;

    const STATUS_TEXT = [
        self::AUDIT_DRAFT => '草稿',
        self::AUDIT_PENDING => '待审核',
        self::AUDIT_REJECTED => '已驳回',
        self::AUDIT_APPROVED => '已通过',
    ];

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    private function adminId(): int
    {
        return (int)$this->request->adminId();
    }

    private function can(string $node): bool
    {
        try {
            return (bool)$this->request->checkAuth($node, []);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 当前管理员可用操作（超管全 true；role21 默认全有；role22 按勾选节点） */
    private function caps(): array
    {
        return [
            'detail' => $this->can('meishida/product/audit/detail'),
            'decide' => $this->can('meishida/product/audit/decide'),
            'batch' => $this->can('meishida/product/audit/batch'),
            'ai' => $this->can('meishida/product/audit/ai-review'),
            'switch' => $this->can('meishida/product/audit/switch'),
        ];
    }

    // ------------------------------------------------------------ 列表
    public function auditLst()
    {
        $status = (string)$this->request->param('status', '1');
        if (!in_array($status, ['', '0', '1', '2', '3'], true)) {
            $status = '1';
        }
        $keyword = trim((string)$this->request->param('keyword', ''));
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(100, max(1, (int)$this->request->param('limit', 20)));

        $base = Db::name('store_product')->alias('p')
            ->leftJoin('merchant m', 'm.mer_id = p.mer_id')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0);

        if ($keyword !== '') {
            $kwId = ctype_digit($keyword) ? (int)$keyword : 0;
            $base->where(function ($q) use ($keyword, $kwId) {
                $q->whereLike('p.store_name', '%' . $keyword . '%')
                    ->whereOr('m.mer_name', 'like', '%' . $keyword . '%');
                if ($kwId > 0) {
                    $q->whereOr('p.product_id', $kwId);
                }
            });
        }

        $countRows = (clone $base)->field('e.audit_status AS st, COUNT(*) AS c')
            ->group('e.audit_status')->select()->toArray();
        $map = [0 => 0, 1 => 0, 2 => 0, 3 => 0];
        foreach ($countRows as $r) {
            // 无 ext 行的历史/测试商品按草稿口径计入，保证 all = 各状态之和
            $s = isset($r['st']) ? (int)$r['st'] : self::AUDIT_DRAFT;
            if (isset($map[$s])) {
                $map[$s] += (int)$r['c'];
            }
        }
        $counts = [
            'draft' => $map[0],
            'pending' => $map[1],
            'rejected' => $map[2],
            'approved' => $map[3],
            'all' => (int)(clone $base)->count(),
        ];

        $q = clone $base;
        if ($status === '0') {
            $q->where(function ($qq) {
                $qq->where('e.audit_status', self::AUDIT_DRAFT)->whereOr('e.audit_status', null);
            });
        } elseif ($status !== '') {
            $q->where('e.audit_status', (int)$status);
        }
        $total = (int)(clone $q)->count();
        if ($status === '1') {
            $q->order('e.submit_time', 'asc')->order('p.product_id', 'asc');
        } else {
            $q->orderRaw('COALESCE(e.audit_time, e.submit_time, e.update_time, p.create_time) DESC')
                ->order('p.product_id', 'desc');
        }
        // P0-3：待审队列「可过/不可过/需确认」预检（与审核通过闸门同源；只读）。
        // 汇总按当前筛选（keyword）下全部待审计算（不只看当前页）；行字段复用同一结果。
        $precheckMap = [];
        $summary = null;
        if ($status === '1') {
            $checkRows = (clone $q)->field('p.product_id,p.price,p.cost,p.image,p.is_price_negotiable,e.audit_status')
                ->select()->toArray();
            $checks = [];
            foreach ($checkRows as $cr) {
                $pid = (int)$cr['product_id'];
                $ck = ProductAuditPrecheckService::check($pid, [
                    'price' => (float)($cr['price'] ?? 0),
                    'cost' => (float)($cr['cost'] ?? 0),
                    'image' => (string)($cr['image'] ?? ''),
                    'is_price_negotiable' => (int)($cr['is_price_negotiable'] ?? 0),
                ], ['audit_status' => (int)($cr['audit_status'] ?? -1)]);
                $precheckMap[$pid] = $ck;
                $checks[] = $ck;
            }
            $summary = ProductAuditPrecheckService::summarize($checks);
        }
        $rows = $q->leftJoin('store_category c', 'c.store_category_id = p.cate_id')
              ->field('p.product_id,p.store_name,p.image,p.price,p.cost,p.stock,p.mer_id,p.is_price_negotiable,m.mer_name,e.audit_status,e.submit_time,e.audit_time,e.reject_reason,e.quality_score,e.price_risk,e.audit_admin_id,e.audit_admin_name,c.cate_name')
            ->page($page, $limit)->select()->toArray();

          $list = [];
          foreach ($rows as $r) {
              $st = (int)($r['audit_status'] ?? self::AUDIT_DRAFT);
              $pidRow = (int)$r['product_id'];
              if ($st === self::AUDIT_PENDING) {
                  if (!isset($precheckMap[$pidRow])) {
                      $precheckMap[$pidRow] = ProductAuditPrecheckService::check($pidRow, [
                          'price' => (float)($r['price'] ?? 0),
                          'cost' => (float)($r['cost'] ?? 0),
                          'image' => (string)($r['image'] ?? ''),
                          'is_price_negotiable' => (int)($r['is_price_negotiable'] ?? 0),
                      ], ['audit_status' => $st]);
                  }
                  $ck = $precheckMap[$pidRow];
                  $stateMeta = ProductAuditPrecheckService::stateText($ck);
              } else {
                  $ck = [
                      'blockers' => [], 'blocked' => false, 'negative' => false, 'below_cost_approved' => true,
                      'confirm' => false, 'approvable' => false, 'batch_approvable' => false,
                      'approve_state' => '', 'missing_cost' => [],
                  ];
                  $stateMeta = ['state' => '', 'state_text' => '', 'blocker_text' => ''];
              }
              $list[] = [
                'product_id' => $pidRow,
                'store_name' => (string)($r['store_name'] ?? ''),
                'image' => (string)($r['image'] ?? ''),
                'mer_id' => (int)($r['mer_id'] ?? 0),
                'mer_name' => (string)($r['mer_name'] ?? ''),
                'price' => number_format((float)($r['price'] ?? 0), 2, '.', ''),
                'stock' => (int)($r['stock'] ?? 0),
                'cate_name' => (string)($r['cate_name'] ?? ''),
                'submit_time' => (string)($r['submit_time'] ?? ''),
                'audit_time' => (string)($r['audit_time'] ?? ''),
                'audit_status' => $st,
                'audit_status_text' => self::STATUS_TEXT[$st] ?? '未知',
                'reject_reason' => (string)($r['reject_reason'] ?? ''),
                // 2026-12-21：审核人（历史数据为 null，前端显示「历史数据」）
                'audit_admin_id' => (int)($r['audit_admin_id'] ?? 0) > 0 ? (int)$r['audit_admin_id'] : null,
                'audit_admin_name' => trim((string)($r['audit_admin_name'] ?? '')) !== '' ? (string)$r['audit_admin_name'] : null,
                'quality_score' => (float)($r['quality_score'] ?? 0),
                  'price_risk' => (int)($r['price_risk'] ?? 0),
                  'negative_profit' => !empty($ck['negative']),
                  'below_cost_approved' => !empty($ck['below_cost_approved']),
                  // P0-3：队列行「可过/不可过/需确认」+ 阻断项（与审核通过闸门同源）
                  'blockers' => $ck['blockers'],
                  'blocked' => !empty($ck['blocked']),
                  'confirm' => !empty($ck['confirm']),
                  'approvable' => !empty($ck['approvable']),
                  'batch_approvable' => !empty($ck['batch_approvable']),
                  'approve_state' => (string)$stateMeta['state'],
                  'approve_state_text' => (string)$stateMeta['state_text'],
                  'blocker_text' => (string)$stateMeta['blocker_text'],
              ];
        }

        return app('json')->success([
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'counts' => $counts,
            // P0-3：待审队列汇总（只有 status=1 时有值）：可过/不可过/需确认/可批量
            'summary' => $summary,
            'audit_enabled' => ProductAuditConfig::required(),
            'caps' => $this->caps(),
        ]);
    }

    // ------------------------------------------------------------ 详情
    public function auditDetail()
    {
        $pid = (int)$this->request->param('product_id', 0);
        if ($pid <= 0) {
            throw new ValidateException('商品ID不能为空');
        }
        $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
        if (!$p) {
            throw new ValidateException('商品不存在');
        }
        $ext = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
        $merName = (string)Db::name('merchant')->where('mer_id', (int)$p['mer_id'])->value('mer_name');
        $cateName = (string)Db::name('store_category')->where('store_category_id', (int)$p['cate_id'])->value('cate_name');

        // 1.0.273：商户端保存的 slider_image 既可能是 JSON 数组（新端/旧端），也可能是逗号串
        // （商户端历史/10 图保存；生产 165 即逗号串）；统一按 JSON 数组或逗号串解析，首图优先、去重、保序。
        $images = $this->parseAuditImages($p['image'] ?? '', $p['slider_image'] ?? '');

        $specs = Db::name('store_product_attr')->where('product_id', $pid)
            ->field('attr_name,attr_values')->select()->toArray();
        $skus = Db::name('store_product_attr_value')->where('product_id', $pid)
            ->field('sku,unique,price,cost,stock,image,is_show')->order('value_id', 'asc')->select()->toArray();
        $tiers = Db::name('product_tier_price')->where('product_id', $pid)->where('status', 1)
            ->where('customer_type', 'restaurant')
            ->field('attr_unique,customer_type,min_qty,price')
            ->order('attr_unique', 'asc')->order('min_qty', 'asc')
            ->select()->toArray();
        $neg = ProductPublishGuardService::negativeProfitIssues($pid, $p);

        $content = (string)Db::name('store_product_content')->where('product_id', $pid)->value('content');
        $contentText = trim((string)preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($content, ENT_QUOTES, 'UTF-8'))));

        $extKeys = [
            'box_spec', 'net_content', 'shelf_life', 'storage_temp', 'origin', 'is_import',
            'producer', 'license_no', 'packaging_image', 'import_docs', 'exec_standard',
            'variety', 'brand_name', 'standard_no', 'glaze_rate',
        ];
        $extOut = [];
        foreach ($extKeys as $k) {
            $extOut[$k] = (string)($ext[$k] ?? '');
        }
        $st = (int)($ext['audit_status'] ?? self::AUDIT_DRAFT);
        $belowApproved = $neg['negative'] ? ProductPublishGuardService::hasBelowCostApproval($pid, $neg) : true;
        // P0-2：规则体检（唯一真源）——旧审核页/新商品中心待审页/AI 弹窗共用同一口径与同一组件
        // 成本只以「无可见规格 / 缺成本 / 负毛利」状态进入规则与 AI 事实，不把具体成本/红线价外发模型。
        // 规则阻断与 ProductAuditPrecheckService / auditLst 同源（以审核预检 blockers 为准）。
        $ruleCheck = ProductAuditRuleService::evaluate(ProductAuditRuleService::buildFacts($pid, array_merge($p, ['cate_name' => $cateName]), $ext, [
            'images' => $images,
            'skus' => $skus,
            'tiers' => $tiers,
            'negative_profit' => $neg,
            'below_cost_approved' => $belowApproved,
            'content_text' => $contentText,
        ]));

        // M1 双轨（2026-12-19）：在售商品改资料时，审核详情返回「旧值 vs 待审新值」并排差异。
        // 前端只需在详情页加一组「本次变更（待审）」列表即可盲审变可审；无待审时 has_pending=0。
        $pendingBlock = [
            'has_pending' => 0, 'pending_count' => 0, 'pending_fields' => [],
            'pending_time' => '', 'diff' => [], 'kept_online' => (int)($p['is_show'] ?? 0) === 1 ? 1 : 0,
            'has_cost_pending' => 0, 'cost_impact' => [],
        ];
        try {
            $pendingSummary = ProductMaterialPendingService::summaryForReview($pid);
            $pendingBlock = [
                'has_pending'    => (int)$pendingSummary['has_pending'],
                'pending_count'  => (int)$pendingSummary['pending_count'],
                'pending_fields' => $pendingSummary['pending_fields'],
                'pending_time'   => $pendingSummary['pending_time'],
                'diff'           => ProductMaterialPendingService::diffForReview($pid),
                'kept_online'    => (int)($p['is_show'] ?? 0) === 1 ? 1 : 0,
                // 2026-12-20 P0 供货价审核：旧台同样返回「供货价 旧→新 + 分润基数影响」，口径与新台同源
                'has_cost_pending' => (int)($pendingSummary['has_cost_pending'] ?? 0),
                'cost_impact'      => $pendingSummary['cost_impact'] ?? [],
            ];
        } catch (\Throwable $e) {
            Log::warning('admin product auditDetail pending diff fail pid=' . $pid . ': ' . $e->getMessage());
        }

        return app('json')->success([
            'pending' => $pendingBlock,
            'product' => [
                'product_id' => (int)$p['product_id'],
                'store_name' => (string)($p['store_name'] ?? ''),
                'mer_id' => (int)($p['mer_id'] ?? 0),
                'mer_name' => $merName,
                'image' => (string)($p['image'] ?? ''),
                'images' => $images,
                'price' => number_format((float)($p['price'] ?? 0), 2, '.', ''),
                // 商品级供货价（仅审核端展示/兜底核对；AI 入参不传具体成本金额；不伪造 SKU 成本）
                'cost' => number_format((float)($p['cost'] ?? 0), 2, '.', ''),
                'ot_price' => number_format((float)($p['ot_price'] ?? 0), 2, '.', ''),
                'stock' => (int)($p['stock'] ?? 0),
                'unit_name' => (string)($p['unit_name'] ?? ''),
                'bar_code' => (string)($p['bar_code'] ?? ''),
                'cate_name' => $cateName,
                'create_time' => (string)($p['create_time'] ?? ''),
                'is_show' => (int)($p['is_show'] ?? 0),
                'status' => (int)($p['status'] ?? 0),
            ],
            'audit' => [
                'audit_status' => $st,
                'status_text' => self::STATUS_TEXT[$st] ?? '未知',
                'submit_time' => (string)($ext['submit_time'] ?? ''),
                'audit_time' => (string)($ext['audit_time'] ?? ''),
                'reject_reason' => (string)($ext['reject_reason'] ?? ''),
                'quality_score' => (float)($ext['quality_score'] ?? 0),
                'price_risk' => (int)($ext['price_risk'] ?? 0),
                'auditor' => (string)($ext['auditor'] ?? ''),
            ],
            'ext' => $extOut,
            'specs' => $specs,
            'skus' => $skus,
            'tiers' => $tiers,
            'negative_profit' => $neg,
            'below_cost_approved' => $belowApproved,
            // 商品级成本是否已填（布尔，不含金额）：无可见规格时页面显示“商品供货价已填/待补录”，避免误判缺成本
            'product_cost_filled' => ((float)($p['cost'] ?? 0) > 0),
            'rule_check' => $ruleCheck,
            'content_text' => mb_substr($contentText, 0, 3000),
        ]);
    }

    // ------------------------------------------------------------ AI 初审（只建议，不替代人工）
    public function auditAiReview()
    {
        $pid = (int)$this->request->param('product_id', 0);
        $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
        if (!$p) {
            throw new ValidateException('商品不存在');
        }
        $e = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
        $cate = '';
        if (!empty($p['cate_id'])) {
            $cate = (string)(Db::name('store_category')->where('store_category_id', (int)$p['cate_id'])->value('cate_name') ?? '');
        }
        // 1.0.273：与审核详情同口径解析图片（JSON 数组/逗号串/混合），避免 10 图场景 image_count 偏小
        $auditImages = $this->parseAuditImages($p['image'] ?? '', $p['slider_image'] ?? '');
        $data = array_merge($p, $e, [
            'cate_name' => $cate,
            'image_count' => count($auditImages),
        ]);
        // P0-2：规则体检先于 AI；AI 以规则结论为真源，只补充风险提示/修改建议与话术。
        $ruleCheck = [];
        try {
            $ruleCheck = ProductAuditRuleService::check($pid, $data, $e, ['images' => $auditImages]);
        } catch (\Throwable $ex) {
            $ruleCheck = [];
        }
        try {
            $res = app()->make(ProductAiReviewService::class)->review($data, $ruleCheck);
        } catch (\Throwable $ex) {
            $res = [
                'risks' => [], 'suggestions' => [], 'model' => '', 'source' => 'error',
                'rule_check' => $ruleCheck, 'raw' => mb_substr($ex->getMessage(), 0, 200),
            ];
        }
        try {
            Db::name('meishida_sima_log')->insert([
                'uid' => $this->adminId(), 'role' => 'admin', 'action' => 'product_ai_review',
                'product_id' => $pid, 'payload' => json_encode($res, JSON_UNESCAPED_UNICODE),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e2) {
        }
        return app('json')->success($res);
    }

    /**
     * 解析审核详情/AI 初审用图片列表（1.0.273）。
     * 口径对齐 ProductManageService::parseImageList：主图 image 优先，slider_image 支持
     * JSON 数组、逗号串以及混合格式（如 ["a","b"],c 或 a,["b","c"]）；去重并保留顺序。
     * 空值 / null / 非法 JSON 安全降级，不抛异常。
     * @return string[]
     */
    private function parseAuditImages($image, $slider): array
    {
        $out = [];
        $push = function ($u) use (&$out) {
            if (!is_string($u)) return;
            $u = trim($u);
            if ($u !== '' && !in_array($u, $out, true)) {
                $out[] = $u;
            }
        };
        $push($image);

        if (is_array($slider)) {
            foreach ($slider as $u) {
                $push($u);
            }
            return $out;
        }
        $slider = is_scalar($slider) ? trim((string)$slider) : '';
        if ($slider === '' || strtolower($slider) === 'null') {
            return $out;
        }

        $items = null;
        if ($slider[0] === '[') {
            $decoded = json_decode($slider, true);
            if (is_array($decoded)) {
                $items = $decoded;
            }
        }
        if ($items === null) {
            // 混合/非标准 JSON：按顺序扫描 JSON 数组段与逗号串（保序；非法片段按逗号串兜底）
            $items = [];
            $cleanTok = function ($b) {
                $b = trim((string)$b);
                return trim($b, "[]\"'");
            };
            $len = strlen($slider);
            $buf = '';
            $i = 0;
            while ($i < $len) {
                $ch = $slider[$i];
                if ($ch === '[') {
                    $end = strpos($slider, ']', $i);
                    if ($end !== false) {
                        $seg = substr($slider, $i, $end - $i + 1);
                        $dec = json_decode($seg, true);
                        if (is_array($dec)) {
                            $b = $cleanTok($buf);
                            if ($b !== '') {
                                $items[] = $b;
                                $buf = '';
                            }
                            foreach ($dec as $u) {
                                $items[] = $u;
                            }
                            $i = $end + 1;
                            continue;
                        }
                    }
                }
                if ($ch === ',') {
                    $b = $cleanTok($buf);
                    if ($b !== '') {
                        $items[] = $b;
                        $buf = '';
                    }
                    $i++;
                    continue;
                }
                $buf .= $ch;
                $i++;
            }
            $b = $cleanTok($buf);
            if ($b !== '') {
                $items[] = $b;
            }
        }
        foreach ($items as $u) {
            if (is_string($u)) {
                $push($u);
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ 通过 / 驳回
    public function auditDecide()
    {
        $pid = (int)$this->request->param('product_id', 0);
        $decision = (string)$this->request->param('decision', '');
        $reason = trim((string)$this->request->param('reason', ''));
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new ValidateException('参数错误');
        }
        if ($decision === 'reject' && $reason === '') {
            throw new ValidateException('驳回必须填写原因');
        }
        $confirmBelowCost = (int)$this->request->param('confirm_below_cost', 0) === 1;
        $res = $this->applyDecision($pid, $decision, $reason, $this->adminId(), $confirmBelowCost);
        $reaudit = !empty($res['reaudit_pending']);
        if ($decision === 'approve') {
            $msg = $reaudit ? '资料变更已通过，新信息已生效（商品保持原上下架状态）' : '已通过并上架';
        } else {
            $msg = $reaudit ? '已驳回，商品仍在售并保持原资料' : '已驳回';
        }
        return app('json')->success($msg);
    }

    // ------------------------------------------------------------ 批量通过（最多 50；逐条返回结果）
    public function auditBatch()
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)$this->request->param('ids', [])))));
        if (!count($ids)) {
            throw new ValidateException('请选择要审核的商品');
        }
        if (count($ids) > 50) {
            throw new ValidateException('单次最多批量审核 50 条');
        }
        $adminId = $this->adminId();
        // P0-3：批量前预检（dry_run=1）：只读返回「可提交/阻断/需逐件确认」清单，不写库。
        // 前端提交前先预检，避免「全选 8 件提交 6 件必失败」；正式提交仍逐条过闸门。
        if ((int)$this->request->param('dry_run', 0) === 1) {
            $ok = [];
            $blocked = [];
            $confirm = [];
            $checks = [];
            foreach ($ids as $id) {
                $p = Db::name('store_product')->where('product_id', (int)$id)->where('is_del', 0)->find();
                if (!$p) {
                    $blocked[] = ['id' => (int)$id, 'message' => '商品不存在', 'blockers' => [['key' => 'notfound', 'label' => '商品不存在', 'message' => '商品不存在', 'detail' => '']]];
                    continue;
                }
                $ext = Db::name('meishida_product_ext')->where('product_id', (int)$id)->find() ?: [];
                $ck = ProductAuditPrecheckService::check((int)$id, $p, $ext);
                $checks[] = $ck;
                if ($ck['approve_state'] === 'approvable') {
                    $ok[] = (int)$id;
                } elseif ($ck['approve_state'] === 'confirm') {
                    $confirm[] = [
                        'id' => (int)$id,
                        'message' => '负毛利：需逐件打开详情确认「已知晓负毛利」后通过并留痕，不参与批量通过',
                        'blockers' => [],
                    ];
                } else {
                    $labels = [];
                    foreach ($ck['blockers'] as $b) {
                        $lb = (string)($b['label'] ?? '');
                        if ($lb !== '' && !in_array($lb, $labels, true)) {
                            $labels[] = $lb;
                        }
                    }
                    $texts = [];
                    foreach ($ck['blockers'] as $b) {
                        $m = (string)($b['message'] ?? '');
                        if ($m !== '' && !in_array($m, $texts, true)) {
                            $texts[] = $m;
                        }
                    }
                    $blocked[] = [
                        'id' => (int)$id,
                        'message' => ($labels ? implode('、', $labels) . '：' : '') . implode('；', $texts),
                        'blockers' => $ck['blockers'],
                    ];
                }
            }
            return app('json')->success([
                'dry_run' => 1,
                'total' => count($ids),
                'ok' => $ok,
                'blocked' => $blocked,
                'confirm' => $confirm,
                'summary' => ProductAuditPrecheckService::summarize($checks),
            ]);
        }
        $success = [];
        $failed = [];
        foreach ($ids as $id) {
            try {
                $this->applyDecision((int)$id, 'approve', '', $adminId, false);
                $success[] = (int)$id;
            } catch (\Throwable $e) {
                $failed[] = ['id' => (int)$id, 'message' => $e->getMessage()];
            }
        }
        try {
            Db::name('meishida_sima_log')->insert([
                'uid' => $adminId, 'role' => 'admin', 'action' => 'product_review_batch',
                'product_id' => 0,
                'payload' => json_encode(['success' => $success, 'failed' => $failed], JSON_UNESCAPED_UNICODE),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
        }
        return app('json')->success(['total' => count($ids), 'success' => $success, 'failed' => $failed]);
    }

    // ------------------------------------------------------------ 审核开关（超管 + 运营；节点 meishida/product/audit/switch）
    public function auditSwitch()
    {
        if (!$this->can('meishida/product/audit/switch')) {
            throw new ValidateException('没有权限访问');
        }
        $enabled = (int)$this->request->param('enabled', 0) === 1;
        ProductAuditConfig::set($enabled);
        try {
            Db::name('meishida_sima_log')->insert([
                'uid' => $this->adminId(), 'role' => 'admin', 'action' => 'product_audit_switch',
                'product_id' => 0, 'payload' => json_encode(['enabled' => $enabled], JSON_UNESCAPED_UNICODE),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
        }
        return app('json')->success(
            ['enabled' => $enabled, 'audit_required' => $enabled],
            $enabled ? '已开启：商户提交商品需平台审核' : '已关闭：商户提交商品免审核自动上架'
        );
    }

    // ------------------------------------------------------------ 核心审核动作（与 SP 审核台同口径）
    private function applyDecision(int $pid, string $decision, string $reason, int $adminId, bool $confirmBelowCost = false): array
    {
        $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
        if (!$p) {
            throw new ValidateException('商品不存在');
        }
        $ext = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
        $now = date('Y-m-d H:i:s');
        // 2026-12-21：审核人快照（平台超管/运营），随 audit_status/audit_time 同事务落库
        $auditOp = ProductAuditOperatorService::snapshot($adminId);
        // M1 双轨：待审区非空 = 「在售商品资料变更的复审」，通过/驳回都不动上下架
        $isReaudit = !empty(ProductMaterialPendingService::load($pid));
        if ($decision === 'approve') {
            // P0 热修：通过前必须待审 + 售价 + 主图 + SKU + 档位价覆盖（防骨架商品误上架）
            ProductAuditGuardService::assertApprovable($pid, $p, $ext, $confirmBelowCost, $adminId);
            Db::transaction(function () use ($pid, $isReaudit, $now, $auditOp) {
                if ($isReaudit) {
                    // 复审通过：待审新值一次性生效；上下架保持原样（在售仍 1、已下架仍 0）
                    ProductMaterialPendingService::apply($pid);
                } else {
                    Db::name('store_product')->where('product_id', $pid)->update([
                        'is_show' => 1, 'status' => 1, 'mer_status' => 1, 'is_used' => 1,
                    ]);
                }
                Db::name('meishida_product_ext')->where('product_id', $pid)->update(array_merge([
                    'audit_status' => self::AUDIT_APPROVED, 'audit_time' => $now, 'reject_reason' => '',
                ], $auditOp['columns']));
            });
            // P0-3：审核通过后自动重算质量分（不再等手动「重算」；0 分=未评分）
            try {
                app()->make(QualityScoreService::class)->recalc($pid);
            } catch (\Throwable $e) {
                Log::warning('product approve quality recalc fail pid=' . $pid . ': ' . $e->getMessage());
            }
            try {
                app()->make(SpuRepository::class)->changeStatus($pid, 0);
            } catch (\Throwable $e) {
                Log::error('admin product approve spu sync failed pid=' . $pid . ' ' . $e->getMessage());
            }
            try {
                Cache::tag('get_product')->clear();
                cache('_get_content_' . $pid, null);
            } catch (\Throwable $e) {
            }
        } else {
            ProductAuditGuardService::assertRejectable($ext);
            if ($reason === '') {
                throw new ValidateException('驳回必须填写原因');
            }
            Db::transaction(function () use ($pid, $isReaudit, $now, $reason, $auditOp) {
                if ($isReaudit) {
                    // 复审驳回：丢弃待审新值，商品仍在售（is_show/status 不动），只记驳回原因
                    ProductMaterialPendingService::discard($pid);
                } else {
                    Db::name('store_product')->where('product_id', $pid)->update(['is_show' => 0]);
                }
                Db::name('meishida_product_ext')->where('product_id', $pid)->update(array_merge([
                    'audit_status' => self::AUDIT_REJECTED, 'audit_time' => $now, 'reject_reason' => $reason,
                ], $auditOp['columns']));
            });
            try {
                app()->make(SpuRepository::class)->changeStatus($pid, 0);
            } catch (\Throwable $e) {
                Log::error('admin product reject spu sync failed pid=' . $pid . ' ' . $e->getMessage());
            }
        }

        Db::name('meishida_sima_log')->insert([
            'uid' => $adminId, 'role' => 'admin', 'action' => 'product_review_' . ($decision === 'approve' ? 'approve' : 'reject'),
            'product_id' => $pid,
            'payload' => json_encode(['reason' => $reason, 'source' => 'mer_admin', 'confirm_below_cost' => $confirmBelowCost], JSON_UNESCAPED_UNICODE),
            'create_time' => $now,
        ]);

        // 通知：2026-12-21 新事件 product.audit.*（正文含审核人姓名/角色）→ 旧事件 → 站内信兜底
        $v2Handled = ProductAuditOperatorService::notifyResult($p, $decision, $reason, $now, $adminId, $isReaudit);
        if (!$v2Handled) {
            try {
                $uids = Db::name('meishida_merchant_staff')
                    ->where('mer_id', (int)$p['mer_id'])->where('is_del', 0)->where('role', 1)->column('uid');
                if ($uids) {
                    $notice = app()->make(MerchantNoticeRepository::class);
                    $name = (string)$p['store_name'];
                    // 兜底站内信与事件模板正文同口径：末尾补「审核人：姓名（角色）· 时间」
                    $opSuffix = ProductAuditOperatorService::operatorSuffix($adminId, $now);
                    if ($decision === 'approve') {
                        $title = '商品审核通过';
                        $content = '《' . $name . '》已通过平台审核并上架，可正常展示与交易。' . $opSuffix;
                    } else {
                        $title = '商品审核被驳回';
                        $content = '《' . $name . '》未通过审核：' . $reason . '。请在小程序「我的-商品管理」修改后重新提交审核。' . $opSuffix;
                    }
                    $link = '/pages/meishida-merchant/merchant-product-edit?id=' . $pid;
                    foreach ($uids as $uid) {
                        $notice->push((int)$uid, (int)$p['mer_id'], 'product', $title, $content, $link);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('admin product review notice failed pid=' . $pid . ' ' . $e->getMessage());
            }
        }
        return [
            'product_id' => $pid,
            'decision' => $decision,
            'audit_time' => $now,
            'reaudit_pending' => $isReaudit ? 1 : 0,
            // 2026-12-21：审核人回传（列表/详情/提示可直接用；历史数据为 null）
            'audit_admin_id' => (int)$auditOp['admin_id'],
            'audit_admin_name' => (string)$auditOp['name'],
            'audit_role_text' => (string)$auditOp['role_text'],
        ];
    }
}
