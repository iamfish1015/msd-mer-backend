<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · AI 内容巡检 · 编排服务
// +----------------------------------------------------------------------
// | 职责：读五段 → 跑规则 → 落 eb_meishida_ai_content_review（幂等）
// |      →（按需）调 AI 生成逐段改写 → 严格校验 → 写采纳态/成本
// |      →（按需）发通知 product.content_review（复用 NoticeDispatchService）
// |
// | 铁律（方案 01/04/06 文档）：
// |   1) 本服务绝不写商品业务表（不动 eb_store_product*）：采纳只写留痕，保存仍走商户既有链路；
// |   2) 绝不写审核状态、绝不给通过/驳回结论：content_score 只衡量内容完成度；
// |   3) AI 开关默认关；关/超预算/额度尽 → 只跑规则（rules_only），不发通知、不花钱；
// |   4) 模型失败不阻塞：写 failed + 24h 后重试，超过 3 次转 give_up，规则问题始终可看；
// |   5) 同一商品同一内容版本只允许 1 行（uk_product_version 幂等）；
// |   6) 通知每商品 24h 最多 1 条（dedupe_tpl 之外再做一道库内时间闸，双保险）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\content;

use app\common\services\meishida\NoticeDispatchService;
use app\common\services\meishida\notice\NoticeEventRepository;
use app\common\services\meishida\notice\NoticeTemplateRenderer;
use app\common\services\v6\ai\V6ContentReviewGateway;
use app\common\services\v6\ai\V6ContentReviewHandler;
use think\facade\Db;
use think\facade\Log;

class AiContentInspectService
{
    const TABLE = 'meishida_ai_content_review';
    const LOG_TABLE = 'meishida_ai_content_adopt_log';
    const NOTICE_TABLE = 'meishida_notice';

    /** 通知事件键（复用现有通知体系，不新增通道） */
    const EVENT = 'product.content_review';

    /** 通知去重窗口（同一商品 24h 内最多 1 条） */
    const NOTIFY_WINDOW_SECONDS = 86400;

    /** 失败重试：24h 后；最多 3 次转 give_up */
    const RETRY_MAX = 3;
    const RETRY_DELAY_SECONDS = 86400;

    /** 只保留最近 N 个内容版本（更早的标 expired） */
    const KEEP_VERSIONS = 3;

    /** 状态枚举 */
    const ST_PENDING_AI = 'pending_ai';
    const ST_RULES_ONLY = 'rules_only';
    const ST_DONE = 'done';
    const ST_FAILED = 'failed';
    const ST_GIVE_UP = 'give_up';
    const ST_EXPIRED = 'expired';

    /** 采纳态枚举 */
    const ADOPT_PENDING = 'pending';
    const ADOPT_ADOPTED = 'adopted';
    const ADOPT_PARTIAL = 'partial';
    const ADOPT_IGNORED = 'ignored';

    /** 资料锁定提示（待审=1 / 已上架=3 时不可改资料，只能复制） */
    const LOCK_TEXT = '商品在审核中或已上架，资料暂不能修改；可以先把建议复制出来';

    /** @var AiContentRuleService */
    private $rules;
    /** @var V6ContentReviewGateway|null */
    private $gw;

    public function __construct(?AiContentRuleService $rules = null, ?V6ContentReviewGateway $gw = null)
    {
        $this->rules = $rules ?: new AiContentRuleService();
        $this->gw = $gw;
    }

    /** 懒加载网关（只在真要调 AI 时构造，避免日常读接口产生依赖） */
    private function gateway(): V6ContentReviewGateway
    {
        if ($this->gw === null) {
            $this->gw = new V6ContentReviewGateway();
        }
        return $this->gw;
    }

    // ==================================================================
    // 对外主流程
    // ==================================================================

    /**
     * 巡检一个商品（规则必跑；AI 按开关/等级/原文情况决定）。
     *
     * @param int   $productId
     * @param array $opts dry_run / allow_ai / notify / force / backfill
     * @return array 汇总（product_id/status/score/grade/issues/ai_called/cached/cost/notify/skipped）
     */
    public function inspect(int $productId, array $opts = []): array
    {
        $opt = array_merge([
            'dry_run' => false,
            'allow_ai' => true,
            'notify' => true,
            'force' => false,
            'backfill' => false,
        ], $opts);

        $p = $this->loadProduct($productId);
        if (!$p) {
            return ['product_id' => $productId, 'skipped' => 'not_found'];
        }
        if ((int)$p['is_del'] !== 0) {
            return ['product_id' => $productId, 'skipped' => 'deleted'];
        }
        if ((int)$p['type'] !== 0) {
            return ['product_id' => $productId, 'skipped' => 'not_physical'];
        }

        $version = $this->contentVersion($p);
        $segments = $this->segmentsOf($p);
        $rule = $this->rules->inspect($segments, (string)$p['store_name']);

        $base = [
            'product_id' => $productId,
            'mer_id' => (int)$p['mer_id'],
            'content_version' => $version,
            'score' => (int)$rule['score'],
            'grade' => (string)$rule['grade'],
            'issues' => $rule['issues'],
            'typos' => $rule['typos'],
            'ai_called' => false,
            'cached' => false,
            'cost_cny' => 0.0,
            'notify' => 'none',
        ];

        if (!empty($opt['dry_run'])) {
            $base['status'] = 'dry_run';
            return $base;
        }

        // ---- 幂等：同商品同版本已处理过 → 直接返回（不重复调 AI、不重复发通知）
        $existing = $this->findReview($productId, $version);
        if ($existing && !$opt['force'] && in_array((string)$existing['status'], [self::ST_DONE, self::ST_RULES_ONLY], true)) {
            $base['review_id'] = (int)$existing['review_id'];
            $base['status'] = (string)$existing['status'];
            $base['score'] = (int)$existing['content_score'];
            $base['grade'] = (string)$existing['grade'];
            $base['cached'] = true;
            $base['notify'] = (string)$existing['notify_status'];
            return $base;
        }

        // ---- 规则结果先落库（status=pending_ai），保证商户端总能先看到分数与问题
        $reviewId = $this->persistRules($p, $version, $rule, $existing);

        $anyText = false;
        foreach (AiContentRuleService::FIELDS as $k) {
            if (trim((string)($segments[$k] ?? '')) !== '') {
                $anyText = true;
                break;
            }
        }

        // ---- 内容已达标（B 级及以上）：不打扰、不烧 AI
        if ($rule['pass']) {
            $this->updateReview($reviewId, [
                'status' => self::ST_DONE,
                'gen_time' => date('Y-m-d H:i:s'),
                'degrade_reason' => '',
                'notify_status' => 'skipped',
            ]);
            $base['review_id'] = $reviewId;
            $base['status'] = self::ST_DONE;
            $base['notify'] = 'skipped';
            $base['skipped'] = 'content_ok';
            return $base;
        }

        // ---- 无原文可改写（五段全空）：只给规则骨架，不调 AI（AI 只能编，违反红线）
        if (!$anyText) {
            $this->updateReview($reviewId, [
                'status' => self::ST_RULES_ONLY,
                'gen_time' => null,
                'degrade_reason' => 'no_source_text',
                'notify_status' => 'skipped',
            ]);
            $base['review_id'] = $reviewId;
            $base['status'] = self::ST_RULES_ONLY;
            $base['notify'] = 'skipped';
            return $base;
        }

        // ---- AI 总开关
        $gw = $this->gateway();
        if (!$opt['allow_ai'] || !$gw->switchOn()) {
            $this->updateReview($reviewId, [
                'status' => self::ST_RULES_ONLY,
                'degrade_reason' => 'switch_off',
                'notify_status' => 'skipped',
            ]);
            $base['review_id'] = $reviewId;
            $base['status'] = self::ST_RULES_ONLY;
            $base['degrade'] = 'ai.disabled';
            $base['notify'] = 'skipped';
            return $base;
        }

        // ---- 任务级日预算（¥）：今日累计成本 ≥ 上限 → 本轮转 rules_only
        $budget = $this->taskDailyBudget();
        if ($budget > 0) {
            $spent = $this->todayCost();
            if ($spent >= $budget) {
                $this->updateReview($reviewId, [
                    'status' => self::ST_RULES_ONLY,
                    'degrade_reason' => 'budget_exceeded',
                    'notify_status' => 'skipped',
                ]);
                $base['review_id'] = $reviewId;
                $base['status'] = self::ST_RULES_ONLY;
                $base['degrade'] = 'ai.budget_exceeded';
                $base['notify'] = 'skipped';
                return $base;
            }
        }

        // ---- 组装出站入参（白名单 + 脱敏；不含价格/商户信息/图片）
        $input = [
            'product_id' => $productId,
            'version' => $version,
            'facts' => $this->buildFacts($p),
            'segments' => $segments,
            'issues' => array_map(static function ($it) {
                return ['code' => $it['code'], 'label' => $it['label'], 'detail' => $it['detail']];
            }, $rule['issues']),
            'limits' => AiContentRuleService::LIMITS,
        ];
        $ctx = [
            'subject_type' => 'merchant',
            'subject_id' => (string)(int)$p['mer_id'],
            'role' => 'system',
            'principal_key' => 'merchant:' . (int)$p['mer_id'],
            'biz_type' => 'product',
            'biz_id' => $productId,
        ];

        $t0 = microtime(true);
        $env = $gw->review($input, $ctx);
        $base['ai_called'] = !empty($env['meta']['model_called']);
        $base['latency_ms'] = (int)round((microtime(true) - $t0) * 1000);
        $meta = (array)($env['meta'] ?? []);
        $cost = (float)($meta['cost_cny'] ?? 0.0);
        $base['cost_cny'] = $cost;

        if (empty($env['ok'])) {
            $code = V6ContentReviewGateway::degradeCode($env);
            $limit = V6ContentReviewGateway::isLimitCode($code);
            $retry = (int)($existing['retry_count'] ?? 0);
            $status = $limit ? self::ST_RULES_ONLY : self::ST_FAILED;
            if (!$limit) {
                $retry++;
                if ($retry >= self::RETRY_MAX) {
                    $status = self::ST_GIVE_UP;
                }
            }
            // F4：超时等失败也要留耗时（elapsed_ms＝本次耗时），便于核对 35s 阈值是否合理
            $elapsedMs = (int)($meta['latency_ms'] ?? $base['latency_ms']);
            $this->updateReview($reviewId, array_merge($this->costColumns($meta, $cost, $this->findReviewById($reviewId) ?: []), [
                'status' => $status,
                'degrade_reason' => $code,
                'latency_ms' => $elapsedMs,
                'ai_meta_json' => $this->json([
                    'trace_id' => (string)($meta['trace_id'] ?? ''),
                    'gateway_status' => (string)($meta['status'] ?? ''),
                    'degrade_reason' => (string)($meta['degrade_reason'] ?? ''),
                    'elapsed_ms' => $elapsedMs,
                    'model_called' => !empty($meta['model_called']),
                ]),
                'retry_count' => $retry,
                'next_retry_time' => $status === self::ST_FAILED ? date('Y-m-d H:i:s', time() + self::RETRY_DELAY_SECONDS) : null,
                'notify_status' => 'skipped',
            ]));
            Log::warning('[ai-content-review] ai failed pid=' . $productId . ' degrade=' . $code
                . ' gateway_status=' . (string)($meta['status'] ?? '') . ' elapsed_ms=' . $elapsedMs);
            $base['review_id'] = $reviewId;
            $base['status'] = $status;
            $base['degrade'] = $code;
            $base['notify'] = 'skipped';
            return $base;
        }

        $data = (array)($env['data'] ?? []);
        $suggestions = (array)($data['suggestions'] ?? []);
        $changed = 0;
        $beforeFilled = 0;
        foreach (AiContentRuleService::FIELDS as $k) {
            $item = (array)($suggestions[$k] ?? []);
            if (trim((string)($item['before'] ?? '')) !== '') {
                $beforeFilled++;
            }
            if (!empty($item['changed']) && trim((string)($item['after'] ?? '')) !== '') {
                $changed++;
            }
        }
        $dropped = (array)($data['dropped'] ?? []);

        if ($changed === 0 && $beforeFilled > 0) {
            // 全部有原文的段都被红线拦下 → 视为生成失败（保留规则问题，24h 后重试）
            $retry = (int)($existing['retry_count'] ?? 0) + 1;
            $status = $retry >= self::RETRY_MAX ? self::ST_GIVE_UP : self::ST_FAILED;
            $this->updateReview($reviewId, array_merge($this->costColumns($meta, $cost, $this->findReviewById($reviewId) ?: []), [
                'status' => $status,
                'degrade_reason' => 'all_segments_rejected',
                'retry_count' => $retry,
                'next_retry_time' => $status === self::ST_FAILED ? date('Y-m-d H:i:s', time() + self::RETRY_DELAY_SECONDS) : null,
                'notify_status' => 'skipped',
            ]));
            $base['review_id'] = $reviewId;
            $base['status'] = $status;
            $base['degrade'] = 'all_segments_rejected';
            $base['notify'] = 'skipped';
            return $base;
        }

        // ---- 合并 issues：规则为权威，AI 只允许给出同一码更细的说明 / 更准的严重度
        $mergedIssues = $this->mergeIssues($rule['issues'], (array)($data['issues'] ?? []));

        $aiMeta = [
            'trace_id' => (string)($meta['trace_id'] ?? ''),
            'provider' => (string)($meta['provider'] ?? ''),
            'model' => (string)($meta['model'] ?? ''),
            'tokens_in' => (int)($meta['tokens_in'] ?? 0),
            'tokens_out' => (int)($meta['tokens_out'] ?? 0),
            'is_cached' => !empty($meta['cached']),
            'dropped' => $dropped,
            'elapsed_ms' => (int)($meta['latency_ms'] ?? $base['latency_ms']),
            'ai_issue_count' => count((array)($data['issues'] ?? [])),
        ];
        // 排版质量观测：改写后详情实际分了几段（用于验证"美化排版"是否生效，不参与分数）
        $aiMeta['content_after_paragraphs'] = AiContentRuleService::paragraphs(
            AiContentRuleService::toPlain((string)($suggestions['content']['after'] ?? ''))
        );

        $this->updateReview($reviewId, array_merge($this->costColumns($meta, $cost, $this->findReviewById($reviewId) ?: []), [
            'status' => self::ST_DONE,
            'content_score' => (int)$rule['score'],
            'grade' => (string)$rule['grade'],
            'ai_score' => isset($data['ai_score']) && $data['ai_score'] !== null ? (int)$data['ai_score'] : null,
            'score_reason' => (string)($data['score_reason'] ?? ''),
            'issues_json' => $this->json($mergedIssues),
            'typos_json' => $this->json((array)($data['typos'] ?? [])),
            'layout_notes_json' => $this->json((array)($data['layout_notes'] ?? [])),
            'suggestions_json' => $this->json([
                'segments' => $suggestions,
                'disclaimer' => V6ContentReviewHandler::DISCLAIMER,
            ]),
            'ai_meta_json' => $this->json($aiMeta),
            'gen_time' => date('Y-m-d H:i:s'),
            'degrade_reason' => '',
            'retry_count' => 0,
            'next_retry_time' => null,
            'prompt_version' => (string)($meta['prompt_version'] ?? V6ContentReviewGateway::PROMPT_VERSION),
            'rule_version' => AiContentRuleService::RULE_VERSION,
        ]));

        $base['review_id'] = $reviewId;
        $base['status'] = self::ST_DONE;
        $base['changed_segments'] = $changed;
        // 网关缓存命中（内容未变、24h 内复用）：标记 cached，便于命令/看板统计
        $base['cached'] = !empty($meta['cached']);

        // ---- 通知（每商品 24h ≤1；B 级及以上不发）
        if (!empty($opt['notify'])) {
            $base['notify'] = $this->notify($reviewId, $p, $mergedIssues, (int)$rule['score'], (string)$rule['grade'], $version);
        }

        return $base;
    }

    // ==================================================================
    // 候选集（定时命令）
    // ==================================================================

    /**
     * 取候选商品��存活 + 实体商品 + 近 N 天有更新 + 低分优先。
     *
     * @param array $opt limit/mer/product/from_days/only
     * @return array<int,array> 商品基础行
     */
    public function candidates(array $opt = []): array
    {
        $limit = max(1, min(500, (int)($opt['limit'] ?? 50)));
        $fromDays = max(1, min(3650, (int)($opt['from_days'] ?? 90)));
        $merId = (int)($opt['mer'] ?? 0);
        $productId = (int)($opt['product'] ?? 0);
        $only = (string)($opt['only'] ?? 'need');
        $from = date('Y-m-d H:i:s', time() - $fromDays * 86400);

        $q = Db::name('store_product')->alias('p')
            ->leftJoin(self::TABLE . ' r', 'r.review_id = (SELECT MAX(r2.review_id) FROM ' . $this->tableName(self::TABLE) . ' r2 WHERE r2.product_id = p.product_id)')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0)
            ->where('p.type', 0)
            // 现网 eb_store_product / eb_store_product_content 无 update_time 列；
            // 「近 N 天有更新」以 商品扩展表 update_time 与 商品创建时间 的较晚者为准。
            ->whereRaw("GREATEST(COALESCE(e.update_time, '1970-01-01 00:00:00'), p.create_time) >= ?", [$from]);

        if ($productId > 0) {
            $q->where('p.product_id', $productId);
        }
        if ($merId > 0) {
            $q->where('p.mer_id', $merId);
        }
        if ($only === 'need') {
            $q->where(function ($sub) {
                $sub->whereNull('r.review_id')->whereOr('r.content_score', '<', AiContentRuleService::PASS_SCORE);
            });
        } elseif ($only === 'unscored') {
            $q->whereNull('r.review_id');
        }

        // 低分优先；未评分排后（先扫已知问题，再补未知）
        $q->field('p.product_id,p.mer_id,p.store_name,p.create_time,e.update_time AS ext_update_time,r.review_id,r.content_version,r.content_score,r.status,r.notify_status')
            ->orderRaw('COALESCE(r.content_score, 120) ASC, p.product_id ASC')
            ->limit($limit);

        return $q->select()->toArray();
    }

    // ==================================================================
    // 商户端读取（M1）
    // ==================================================================

    /**
     * 取本商品最新建议（必要时现场跑一次纯规则，保证面板有分数与问题可看）。
     *
     * @return array{not_found?:bool,forbidden?:bool,data?:array}
     */
    public function latestForMerchant(int $productId, int $merId): array
    {
        $p = $this->loadProduct($productId);
        if (!$p || (int)$p['is_del'] !== 0) {
            return ['not_found' => true];
        }
        if ((int)$p['mer_id'] !== $merId) {
            return ['forbidden' => true];
        }
        $version = $this->contentVersion($p);
        $row = $this->findReview($productId, $version);

        if (!$row) {
            // 现场算规则并落一行 pending_ai（0 成本，毫秒级），前端立刻能显示分数与问题
            $segments = $this->segmentsOf($p);
            $rule = $this->rules->inspect($segments, (string)$p['store_name']);
            $reviewId = $this->persistRules($p, $version, $rule, null);
            $row = $this->findReviewById($reviewId);
        }

        return ['data' => $this->formatForMerchant($p, $row)];
    }

    /** 商户端「忽略」 */
    public function ignore(int $reviewId, int $merId, array $params = []): array
    {
        $row = $this->findReviewById($reviewId);
        if (!$row) {
            return ['not_found' => true];
        }
        if ((int)$row['mer_id'] !== $merId && (int)$row['mer_id'] !== 0) {
            return ['forbidden' => true];
        }
        $this->writeAdoptLog($row, [
            'segment' => '',
            'action' => 'ignore',
            'old_value' => '',
            'new_value' => '',
            'uid' => (int)($params['uid'] ?? 0),
            'operator_role' => (string)($params['operator_role'] ?? ''),
            'client' => (string)($params['client'] ?? ''),
        ]);
        $this->updateReview($reviewId, ['adopt_status' => self::ADOPT_IGNORED, 'adopt_time' => date('Y-m-d H:i:s')]);
        return [
            'logged' => true,
            'adopt_status' => self::ADOPT_IGNORED,
            'adopted_segments' => $this->adoptedSegments($reviewId),
        ];
    }

    /** 商户端「采纳 / 复制 / 全部采纳」（只写留痕，绝不写商品表） */
    public function adopt(int $reviewId, int $merId, array $params): array
    {
        $row = $this->findReviewById($reviewId);
        if (!$row) {
            return ['not_found' => true];
        }
        if ((int)$row['mer_id'] !== $merId && (int)$row['mer_id'] !== 0) {
            return ['forbidden' => true];
        }
        $action = (string)($params['action'] ?? 'adopt');
        if (!in_array($action, ['adopt', 'copy', 'adopt_all'], true)) {
            return ['bad_param' => 'action'];
        }
        $segment = (string)($params['segment'] ?? '');
        if ($action !== 'adopt_all' && !in_array($segment, AiContentRuleService::FIELDS, true)) {
            return ['bad_param' => 'segment'];
        }

        // F3：资料锁服务端兜底（待审=1 / 已上架=3）
        //   · 采纳 / 全部采纳会改资料 → 409 MATERIAL_LOCKED，且不写 adopt_log；
        //   · 复制（copy）只取文本、不改资料 → 放行（前端锁定态仍可复制）。
        if ($action !== 'copy') {
            $lockedProduct = $this->loadProduct((int)$row['product_id']);
            if ($lockedProduct && $this->isMaterialLocked($lockedProduct)) {
                return ['material_locked' => true, 'lock_text' => self::LOCK_TEXT];
            }
        }

        $sug = $this->suggestionsOf($row);
        $targets = $action === 'adopt_all' ? AiContentRuleService::FIELDS : [$segment];

        $written = [];
        $now = date('Y-m-d H:i:s');
        foreach ($targets as $k) {
            $item = (array)($sug[$k] ?? []);
            $before = (string)($item['before'] ?? '');
            $after = (string)($item['after'] ?? '');
            if ($action === 'adopt_all' && (!empty($item['changed']) === false || $after === '')) {
                continue; // 全部采纳只回填有 changed 的段
            }
            // old_value 优先用前端带来的「当前输入框值」（真原文），否则用建议里的 before
            $oldValue = (string)($params['current_value'] ?? '');
            if ($oldValue === '') {
                $oldValue = $before;
            }
            $this->writeAdoptLog($row, [
                'segment' => $k,
                'action' => $action === 'adopt_all' ? 'adopt_all' : $action,
                'old_value' => $oldValue,
                'new_value' => $action === 'copy' ? $after : $after,
                'uid' => (int)($params['uid'] ?? 0),
                'operator_role' => (string)($params['operator_role'] ?? ''),
                'client' => (string)($params['client'] ?? ''),
            ]);
            $written[] = $k;
        }

        if (!$written) {
            return ['bad_param' => 'nothing_to_adopt', 'message' => '没有可回填的段落'];
        }

        // 一键全采纳：除逐段留痕外，再写 1 行 segment='all' 的汇总留痕（口径定稿，见 04 文档 §M2）
        //   · 汇总行只记录「动作 + 操作人 + 时间」，old_value/new_value 留空（多段文本不拼接，避免留痕失真/膨胀）
        //   · adoptedSegments()/采纳率统计只看真实段（'all' 不在 FIELDS 内，天然被排除）
        if ($action === 'adopt_all') {
            $this->writeAdoptLog($row, [
                'segment' => 'all',
                'action' => 'adopt_all',
                'old_value' => '',
                'new_value' => '',
                'uid' => (int)($params['uid'] ?? 0),
                'operator_role' => (string)($params['operator_role'] ?? ''),
                'client' => (string)($params['client'] ?? ''),
            ]);
        }

        $adopted = $this->adoptedSegments($reviewId);
        $status = $this->computeAdoptStatus($action, $adopted, $row);
        $this->updateReview($reviewId, [
            'adopt_status' => $status,
            'adopt_time' => $row['adopt_time'] ?: $now,
        ]);

        return [
            'logged' => true,
            'adopt_status' => $status,
            'adopted_segments' => $adopted,
            'segments_written' => $written,
        ];
    }

    // ==================================================================
    // 平台端（列表 / 手动触发 / 运维态）
    // ==================================================================

    public function platformList(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $size = max(1, min(100, (int)($params['size'] ?? 20)));

        $q = Db::name(self::TABLE)->alias('r')
            ->leftJoin('store_product p', 'p.product_id = r.product_id')
            ->leftJoin('merchant m', 'm.mer_id = r.mer_id');

        $grade = strtoupper(trim((string)($params['grade'] ?? '')));
        if (in_array($grade, ['A', 'B', 'C', 'D'], true)) {
            $q->where('r.grade', $grade);
        }
        $status = trim((string)($params['status'] ?? ''));
        if ($status !== '') {
            $q->where('r.status', $status);
        }
        $merId = (int)($params['mer_id'] ?? 0);
        if ($merId > 0) {
            $q->where('r.mer_id', $merId);
        }
        $adopt = trim((string)($params['adopt_status'] ?? ''));
        if ($adopt !== '') {
            $q->where('r.adopt_status', $adopt);
        }
        $kw = trim((string)($params['keyword'] ?? ''));
        if ($kw !== '') {
            $q->whereLike('p.store_name', '%' . $kw . '%');
        }
        $maxScore = $params['max_score'] ?? null;
        if ($maxScore !== null && $maxScore !== '' && is_numeric($maxScore)) {
            $q->where('r.content_score', '<=', (int)$maxScore);
        }
        // 近 N 天（按巡检记录创建时间）：P1 前端筛选已支持，缺参数不生效
        $days = (int)($params['days'] ?? 0);
        if ($days > 0) {
            $q->where('r.create_time', '>=', date('Y-m-d H:i:s', time() - $days * 86400));
        }

        $total = (clone $q)->count();
        // 排序：默认 low_first（分数低优先，P1 既有行为）；newest / score_high 可选
        $sort = strtolower(trim((string)($params['sort'] ?? 'low_first')));
        $orderMap = [
            'low_first' => 'r.content_score ASC, r.update_time DESC',
            'score_low' => 'r.content_score ASC, r.update_time DESC',
            'newest' => 'r.update_time DESC, r.review_id DESC',
            'score_high' => 'r.content_score DESC, r.update_time DESC',
        ];
        $order = $orderMap[$sort] ?? $orderMap['low_first'];

        $rows = $q->field('r.*,p.store_name,p.image,m.mer_name')
            ->orderRaw($order)
            ->page($page, $size)
            ->select()->toArray();

        $list = [];
        foreach ($rows as $r) {
            $issues = $this->jsonDecode($r['issues_json']);
            $sug = $this->jsonDecode($r['suggestions_json']);
            $seg = (array)($sug['segments'] ?? []);
            $changedSegs = [];
            foreach (AiContentRuleService::FIELDS as $k) {
                if (!empty($seg[$k]['changed'])) {
                    $changedSegs[] = $k;
                }
            }
            $list[] = [
                'review_id' => (int)$r['review_id'],
                'product_id' => (int)$r['product_id'],
                'mer_id' => (int)$r['mer_id'],
                'product_name' => (string)($r['store_name'] ?? ''),
                'image' => (string)($r['image'] ?? ''),
                'mer_name' => trim((string)($r['mer_name'] ?? '')) !== '' ? (string)$r['mer_name'] : ('商户#' . (int)$r['mer_id']),
                'content_score' => (int)$r['content_score'],
                'grade' => (string)$r['grade'],
                'status' => (string)$r['status'],
                'notify_status' => (string)$r['notify_status'],
                'adopt_status' => (string)$r['adopt_status'],
                'issue_count' => count((array)$issues),
                'issue_titles' => array_values(array_map(static function ($it) {
                    return (string)($it['label'] ?? '');
                }, array_slice((array)$issues, 0, 6))),
                'suggestion_segments' => $changedSegs,
                'cost_cny' => (float)$r['cost_cny'],
                'gen_time' => (string)($r['gen_time'] ?? ''),
                'content_version' => (string)$r['content_version'],
                'degrade_reason' => (string)$r['degrade_reason'],
            ];
        }

        return [
            'total' => $total,
            'list' => $list,
            'kpi' => $this->kpi(),
            'caliber' => $this->caliber(),
        ];
    }

    /**
     * P2 平台端·单条建议详情（含逐段 before/after、问题、错字、排版建议、采纳留痕）。
     *
     * @param int $reviewId
     * @return array{not_found?:bool,data?:array}
     */
    public function platformDetail(int $reviewId): array
    {
        $row = $this->findReviewById($reviewId);
        if (!$row) {
            return ['not_found' => true];
        }
        $pid = (int)$row['product_id'];
        $product = Db::name('store_product')->where('product_id', $pid)->find() ?: [];
        $merName = '';
        try {
            $merName = (string)Db::name('merchant')->where('mer_id', (int)$row['mer_id'])->value('mer_name');
        } catch (\Throwable $e) {
            $merName = '';
        }

        $sugPack = $this->jsonDecode($row['suggestions_json']);
        $segments = (array)($sugPack['segments'] ?? []);
        $suggestions = null;
        if ($segments) {
            $suggestions = [];
            foreach (AiContentRuleService::FIELDS as $k) {
                $item = (array)($segments[$k] ?? []);
                $suggestions[$k] = [
                    'before' => (string)($item['before'] ?? ''),
                    'after' => (string)($item['after'] ?? ''),
                    'changed' => !empty($item['changed']),
                    'why' => array_values((array)($item['why'] ?? [])),
                ];
            }
        }

        return ['data' => [
            'review_id' => (int)$row['review_id'],
            'product_id' => $pid,
            'product_name' => (string)($product['store_name'] ?? ''),
            'image' => (string)($product['image'] ?? ''),
            'mer_id' => (int)$row['mer_id'],
            'mer_name' => $merName !== '' ? $merName : ('商户#' . (int)$row['mer_id']),
            'content_version' => (string)$row['content_version'],
            'rule_version' => (string)($row['rule_version'] ?? ''),
            'prompt_version' => (string)($row['prompt_version'] ?? ''),
            'content_score' => (int)$row['content_score'],
            'ai_score' => $row['ai_score'] === null ? null : (int)$row['ai_score'],
            'grade' => (string)$row['grade'],
            'score_reason' => (string)($row['score_reason'] ?? ''),
            'status' => (string)$row['status'],
            'notify_status' => (string)$row['notify_status'],
            'adopt_status' => (string)$row['adopt_status'],
            'degrade_reason' => (string)($row['degrade_reason'] ?? ''),
            'retry_count' => (int)($row['retry_count'] ?? 0),
            'issues' => $this->jsonDecode($row['issues_json']),
            'suggestions' => $suggestions,
            'typos' => $this->jsonDecode($row['typos_json']),
            'layout_notes' => $this->jsonDecode($row['layout_notes_json']),
            'ai_meta' => $this->jsonDecode($row['ai_meta_json']),
            'cost' => [
                'provider' => (string)($row['provider'] ?? ''),
                'model' => (string)($row['model'] ?? ''),
                'tokens_in' => (int)($row['tokens_in'] ?? 0),
                'tokens_out' => (int)($row['tokens_out'] ?? 0),
                'cost_cny' => (float)($row['cost_cny'] ?? 0),
                'latency_ms' => (int)($row['latency_ms'] ?? 0),
                'is_cached' => (int)($row['is_cached'] ?? 0) === 1,
                'trace_id' => (string)($row['trace_id'] ?? ''),
            ],
            'gen_time' => (string)($row['gen_time'] ?? ''),
            'notify_time' => (string)($row['notify_time'] ?? ''),
            'adopt_time' => (string)($row['adopt_time'] ?? ''),
            'create_time' => (string)($row['create_time'] ?? ''),
            'update_time' => (string)($row['update_time'] ?? ''),
            'adopt_logs' => $this->adoptLogsForDetail($reviewId),
            'disclaimer' => V6ContentReviewHandler::DISCLAIMER,
            'caliber' => $this->caliber(),
        ]];
    }

    /**
     * 采纳留痕（含操作人显示名，前端直接展示；不返回裸 uid 作为唯一信息）。
     * operator 解析：merchant_admin/merchant_staff → eb_merchant_admin(real_name ?: account)；
     *               platform_admin → eb_system_admin(real_name ?: account)；找不到回退「商户#uid」。
     */
    private function adoptLogsForDetail(int $reviewId): array
    {
        $rows = Db::name(self::LOG_TABLE)->where('review_id', $reviewId)->order('log_id', 'asc')->select()->toArray();
        if (!$rows) {
            return [];
        }
        $merchantUids = [];
        $platformUids = [];
        foreach ($rows as $r) {
            $role = (string)($r['operator_role'] ?? '');
            $uid = (int)($r['uid'] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            if (strpos($role, 'platform') !== false) {
                $platformUids[$uid] = true;
            } else {
                $merchantUids[$uid] = true;
            }
        }
        $merchantNames = $this->merchantOperatorNames(array_keys($merchantUids));
        $platformNames = $this->platformOperatorNames(array_keys($platformUids));

        $out = [];
        foreach ($rows as $r) {
            $uid = (int)($r['uid'] ?? 0);
            $role = (string)($r['operator_role'] ?? '');
            $isPlatform = strpos($role, 'platform') !== false;
            $operator = $isPlatform
                ? ($platformNames[$uid] ?? '')
                : ($merchantNames[$uid] ?? '');
            if ($operator === '') {
                $operator = $uid > 0 ? ('操作人#' . $uid) : '系统';
            }
            $out[] = [
                'log_id' => (int)$r['log_id'],
                'uid' => $uid,
                'operator' => $operator,
                'operator_role' => $role,
                'segment' => (string)$r['segment'],
                'action' => (string)$r['action'],
                'old_value' => (string)($r['old_value'] ?? ''),
                'new_value' => (string)($r['new_value'] ?? ''),
                'old_len' => (int)($r['old_len'] ?? 0),
                'new_len' => (int)($r['new_len'] ?? 0),
                'client' => (string)($r['client'] ?? ''),
                'create_time' => (string)($r['create_time'] ?? ''),
            ];
        }
        return $out;
    }

    /** @return array<int,string> merchant_admin_id => 显示名 */
    private function merchantOperatorNames(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $out = [];
        try {
            $rows = Db::name('merchant_admin')->whereIn('merchant_admin_id', $ids)
                ->field('merchant_admin_id,account,real_name')->select()->toArray();
            foreach ($rows as $r) {
                $name = trim((string)($r['real_name'] ?? ''));
                if ($name === '') {
                    $name = trim((string)($r['account'] ?? ''));
                }
                $out[(int)$r['merchant_admin_id']] = $name !== '' ? $name : ('商户员工#' . (int)$r['merchant_admin_id']);
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** @return array<int,string> admin_id => 显示名 */
    private function platformOperatorNames(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $out = [];
        try {
            $rows = Db::name('system_admin')->whereIn('admin_id', $ids)
                ->field('admin_id,account,real_name')->select()->toArray();
            foreach ($rows as $r) {
                $name = trim((string)($r['real_name'] ?? ''));
                if ($name === '') {
                    $name = trim((string)($r['account'] ?? ''));
                }
                $out[(int)$r['admin_id']] = $name !== '' ? $name : ('平台管理员#' . (int)$r['admin_id']);
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /**
     * 手动触发（单商品 / 批量 ≤10）。同步跑完返回。
     */
    public function trigger(array $payload): array
    {
        $ids = [];
        if (!empty($payload['product_ids']) && is_array($payload['product_ids'])) {
            $ids = array_map('intval', $payload['product_ids']);
        } elseif (!empty($payload['product_id'])) {
            $ids = [(int)$payload['product_id']];
        }
        $ids = array_values(array_unique(array_filter($ids, static function ($v) {
            return $v > 0;
        })));
        if (!$ids) {
            return ['bad_param' => 'product_id'];
        }
        // 批量上限 10（老板口径；2026-12-20 与前端硬限对齐，原 20 作废）
        if (count($ids) > 10) {
            return ['bad_param' => 'too_many', 'max' => 10];
        }

        $results = [];
        $cost = 0.0;
        foreach ($ids as $pid) {
            $r = $this->inspect($pid, ['force' => true, 'allow_ai' => true, 'notify' => true]);
            $cost += (float)($r['cost_cny'] ?? 0.0);
            $results[] = [
                'product_id' => $pid,
                'status' => (string)($r['status'] ?? ''),
                'score' => (int)($r['score'] ?? 0),
                'grade' => (string)($r['grade'] ?? ''),
                'ai_called' => !empty($r['ai_called']),
                'notify' => (string)($r['notify'] ?? 'none'),
                'skipped' => (string)($r['skipped'] ?? ''),
                'degrade' => (string)($r['degrade'] ?? ''),
                'cost_cny' => (float)($r['cost_cny'] ?? 0.0),
            ];
        }

        return [
            'queued' => count($results),
            'results' => $results,
            'cost_cny' => round($cost, 6),
            'cost_estimate_cny' => round(count($results) * 0.013, 6),
        ];
    }

    /** 运维只读：开关 / 预算 / 版本 / 今日成本（不调模型） */
    public function state(): array
    {
        $gwState = [];
        try {
            $gwState = $this->gateway()->state();
        } catch (\Throwable $e) {
            $gwState = ['error' => 'gateway_unavailable'];
        }
        return [
            'enabled' => $this->sysConfig('msd_ai_content_inspect_enabled', '0'),
            'notify_enabled' => $this->sysConfig('msd_ai_content_notify_enabled', '0'),
            'task_daily_budget_cny' => $this->taskDailyBudget(),
            'cost_today_cny' => $this->todayCost(),
            'ai_task' => $gwState,
            'rule_version' => AiContentRuleService::RULE_VERSION,
            'prompt_version' => V6ContentReviewGateway::PROMPT_VERSION,
            'typo_count' => count(AiContentRuleService::defaultTypos()),
            'stats_today' => $this->todayStats(),
        ];
    }

    // ==================================================================
    // 数据装配
    // ==================================================================

    /** 读商品 + ext + 详情 + SKU 数（一次查询，缺表/缺列不报错） */
    public function loadProduct(int $productId): ?array
    {
        $p = Db::name('store_product')->alias('p')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->leftJoin('store_product_content c', 'c.product_id = p.product_id AND c.type = 0')
            ->leftJoin('store_category ct', 'ct.store_category_id = p.cate_id')
            ->where('p.product_id', $productId)
            ->field('p.product_id,p.mer_id,p.store_name,p.store_info,p.type,p.is_del,p.is_show,p.status,p.cate_id,p.unit_name,p.price,p.image,p.create_time,'
                . 'e.product_advantage,e.fit_store,e.recommend_way,e.net_content,e.box_spec,e.origin,e.shelf_life,e.storage_temp,e.brand_name,e.producer,e.audit_status,e.quality_score,e.update_time AS ext_update_time,'
                . 'c.content,'
                . 'ct.cate_name')
            ->find();
        if (!$p) {
            return null;
        }
        $p['sku_count'] = (int)Db::name('store_product_attr_value')->where('product_id', $productId)->count();
        return $p;
    }

    /** 五段原文（详情/卖点/优势/适合门店/推荐做法），原样（含 HTML） */
    public function segmentsOf(array $p): array
    {
        return [
            'content' => (string)($p['content'] ?? ''),
            'store_info' => (string)($p['store_info'] ?? ''),
            'advantage' => (string)($p['product_advantage'] ?? ''),
            'fit_store' => (string)($p['fit_store'] ?? ''),
            'recommend' => (string)($p['recommend_way'] ?? ''),
        ];
    }

    /**
     * 内容版本因子：任一段/名称/类目/SKU 数/价格变化 → version 变 → 旧建议自动过期。
     * 同时作为缓存键（网关按入参哈希缓存 24h，内容不变不重复计费）。
     */
    public function contentVersion(array $p): string
    {
        $parts = [
            (int)$p['product_id'],
            (string)($p['store_name'] ?? ''),
            (string)($p['store_info'] ?? ''),
            (string)($p['content'] ?? ''),
            (string)($p['product_advantage'] ?? ''),
            (string)($p['fit_store'] ?? ''),
            (string)($p['recommend_way'] ?? ''),
            (int)($p['cate_id'] ?? 0),
            (int)($p['sku_count'] ?? 0),
            (string)($p['price'] ?? ''),
            (string)($p['create_time'] ?? ''),
            (string)($p['ext_update_time'] ?? ''),
        ];
        return md5(implode('|', $parts));
    }

    /**
     * AI 出站事实（硬白名单）：
     * 只传商品内容本身，不传商户名/联系人/手机号/地址/成本价/毛利/证件图。
     */
    public function buildFacts(array $p): array
    {
        $filled = [];
        foreach (AiContentRuleService::FIELDS as $k) {
            $v = [
                'content' => $p['content'] ?? '',
                'store_info' => $p['store_info'] ?? '',
                'advantage' => $p['product_advantage'] ?? '',
                'fit_store' => $p['fit_store'] ?? '',
                'recommend' => $p['recommend_way'] ?? '',
            ][$k] ?? '';
            if (trim((string)$v) !== '') {
                $filled[] = AiContentRuleService::LABELS[$k];
            }
        }
        $facts = [
            '商品名称' => (string)($p['store_name'] ?? ''),
            '类目' => (string)($p['cate_name'] ?? ''),
            '净含量' => (string)($p['net_content'] ?? ''),
            '箱规' => (string)($p['box_spec'] ?? ''),
            '产地' => (string)($p['origin'] ?? ''),
            '保质期' => (string)($p['shelf_life'] ?? ''),
            '贮存条件' => (string)($p['storage_temp'] ?? ''),
            '品牌' => (string)($p['brand_name'] ?? ''),
            '单位' => (string)($p['unit_name'] ?? ''),
            '已填段' => $filled,
        ];
        // 去掉空值，减少 token
        return array_filter($facts, static function ($v) {
            return !($v === '' || $v === []);
        });
    }

    // ==================================================================
    // 通知
    // ==================================================================

    /**
     * 发通知（每商品 24h 最多 1 条；B 级及以上不发）。
     * @return string sent / skipped / failed
     */
    public function notify(int $reviewId, array $p, array $issues, int $score, string $grade, string $version): string
    {
        $pid = (int)$p['product_id'];
        $skip = function (string $reason) use ($reviewId, $pid) {
            // 已发过的通知不因后续重跑被降级（sent 是终态，除人工重置）
            $cur = $this->findReviewById($reviewId);
            if ((string)($cur['notify_status'] ?? '') !== 'sent') {
                $this->updateReview($reviewId, ['notify_status' => 'skipped']);
            }
            Log::info('[ai-content-review] notify skipped pid=' . $pid . ' reason=' . $reason);
            return 'skipped';
        };

        if ($score >= AiContentRuleService::PASS_SCORE) {
            return $skip('content_ok');
        }
        if ($this->sysConfig('msd_ai_content_notify_enabled', '0') !== '1') {
            return $skip('notify_switch_off');
        }

        // 24h 频控（库内时间闸；dedupe_tpl 之外的第二道保险）
        // 口径（F2）：按「商品 + 内容版本」计 —— 同一版本 24h 内 ≤1 条；内容改版（version 变）可再次提醒。
        $since = date('Y-m-d H:i:s', time() - self::NOTIFY_WINDOW_SECONDS);
        $recent = (int)Db::name(self::NOTICE_TABLE)
            ->where('event_key', self::EVENT)
            ->where('biz_id', (string)$pid)
            ->where('create_time', '>=', $since)
            ->where('dedupe_key', 'like', '%:' . $version . ':user:%')
            ->count();
        if ($recent > 0) {
            return $skip('dedupe_24h');
        }

        $ctx = [
            'product_id' => $pid,
            'product_name' => (string)($p['store_name'] ?? ''),
            'mer_id' => (int)($p['mer_id'] ?? 0),
            'content_version' => $version,
            'score' => $score,
            'issue_summary' => AiContentRuleService::issueSummary($issues),
            'grade' => $grade,
        ];

        // 发送前守门（F1）：模板变量必须全部可渲染，且渲染后不得残留空括号/空摘要；
        // 有残缺 → 抛错、记 failed、不发送（宁可不发，也不让商户收到「（完成度  分）：。」这类坏通知）。
        try {
            $this->assertNoticeRenderable($ctx);
        } catch (\Throwable $e) {
            $this->updateReview($reviewId, ['notify_status' => 'failed']);
            Log::error('[ai-content-review] notify render invalid pid=' . $pid . ' ' . $e->getMessage());
            return 'failed';
        }

        try {
            $svc = new NoticeDispatchService();
            $res = $svc->dispatch(self::EVENT, ['type' => 'product', 'id' => $pid], $ctx);
        } catch (\Throwable $e) {
            $this->updateReview($reviewId, ['notify_status' => 'failed']);
            Log::error('[ai-content-review] notify exception pid=' . $pid . ' ' . $e->getMessage());
            return 'failed';
        }

        $sent = (int)($res['receivers'] ?? 0) > 0 && !empty($res['notices']);
        if ($sent) {
            $this->updateReview($reviewId, ['notify_status' => 'sent', 'notify_time' => date('Y-m-d H:i:s')]);
            return 'sent';
        }
        $this->updateReview($reviewId, ['notify_status' => 'skipped']);
        Log::info('[ai-content-review] notify not sent pid=' . $pid . ' handled=' . (int)!empty($res['handled'])
            . ' skipped=' . json_encode($res['skipped'] ?? [], JSON_UNESCAPED_UNICODE));
        return 'skipped';
    }

    /**
     * 通知模板渲染守门（F1）：发送前用同一套白名单预渲染标题/正文。
     * 任一变量取不到值（unknown）或被敏感词拦下（blocked），或渲染后残留空括号/空摘要 → 抛错不发送。
     * 只在「确实要发通知」时执行（开关关 / 24h 内已发 / B 级以上不会走到这里）。
     * @throws \RuntimeException
     */
    private function assertNoticeRenderable(array $ctx): void
    {
        $event = (new NoticeEventRepository())->get(self::EVENT);
        if (!$event) {
            throw new \RuntimeException('NOTICE_EVENT_NOT_FOUND:' . self::EVENT);
        }
        $allowed = (array)($event['allowed_vars_arr'] ?? []);
        $renderer = new NoticeTemplateRenderer();
        foreach (['title_tpl' => 100, 'body_tpl' => 500] as $field => $maxLen) {
            $tpl = (string)($event[$field] ?? '');
            if (trim($tpl) === '') {
                continue;
            }
            $r = $renderer->renderText($tpl, $ctx, $allowed, $maxLen);
            if (!empty($r['unknown'])) {
                throw new \RuntimeException('NOTICE_TEMPLATE_UNKNOWN_VAR:' . implode(',', $r['unknown']));
            }
            if (!empty($r['blocked'])) {
                throw new \RuntimeException('NOTICE_TEMPLATE_BLOCKED_VAR:' . implode(',', $r['blocked']));
            }
            $renderer->assertNoResidualEmpty((string)$r['text']);
        }
    }

    // ==================================================================
    // 落库（幂等）
    // ==================================================================

    /** 规则结果落库（不存在则插 pending_ai；存在则更新规则字段，保留 AI 产物与采纳态） */
    private function persistRules(array $p, string $version, array $rule, ?array $existing): int
    {
        $pid = (int)$p['product_id'];
        $now = date('Y-m-d H:i:s');
        $data = [
            'product_id' => $pid,
            'mer_id' => (int)$p['mer_id'],
            'content_version' => $version,
            'rule_version' => AiContentRuleService::RULE_VERSION,
            'prompt_version' => V6ContentReviewGateway::PROMPT_VERSION,
            'content_score' => (int)$rule['score'],
            'grade' => (string)$rule['grade'],
            'issues_json' => $this->json($rule['issues']),
            'typos_json' => $this->json($rule['typos']),
            'layout_notes_json' => $this->json([]),
            'seg_filled_json' => $this->json((array)($rule['metrics']['seg_filled'] ?? [])),
            'update_time' => $now,
        ];

        $row = $existing ?: $this->findReview($pid, $version);
        if ($row) {
            $data['status'] = (string)$row['status'];
            Db::name(self::TABLE)->where('review_id', (int)$row['review_id'])->update($data);
            return (int)$row['review_id'];
        }

        $data['status'] = self::ST_PENDING_AI;
        $data['adopt_status'] = self::ADOPT_PENDING;
        $data['notify_status'] = 'none';
        $data['create_time'] = $now;
        try {
            $reviewId = (int)Db::name(self::TABLE)->insertGetId($data);
        } catch (\Throwable $e) {
            // 并发/重复键：回读后更新（幂等）
            $row = $this->findReview($pid, $version);
            if (!$row) {
                throw $e;
            }
            Db::name(self::TABLE)->where('review_id', (int)$row['review_id'])->update($data);
            $reviewId = (int)$row['review_id'];
        }

        // 旧版本标 expired（保留版本链，便于对比"有没有进步"）
        Db::name(self::TABLE)->where('product_id', $pid)
            ->where('content_version', '<>', $version)
            ->whereIn('status', [self::ST_PENDING_AI, self::ST_RULES_ONLY, self::ST_DONE, self::ST_FAILED])
            ->update(['status' => self::ST_EXPIRED, 'update_time' => $now]);

        return $reviewId;
    }

    private function updateReview(int $reviewId, array $data): void
    {
        if ($reviewId <= 0) {
            return;
        }
        $data['update_time'] = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('review_id', $reviewId)->update($data);
    }

    private function findReview(int $productId, string $version): ?array
    {
        $row = Db::name(self::TABLE)->where('product_id', $productId)->where('content_version', $version)->find();
        return $row ?: null;
    }

    private function findReviewById(int $reviewId): ?array
    {
        $row = Db::name(self::TABLE)->where('review_id', $reviewId)->find();
        return $row ?: null;
    }

    private function writeAdoptLog(array $review, array $log): void
    {
        $old = (string)$log['old_value'];
        $new = (string)$log['new_value'];
        Db::name(self::LOG_TABLE)->insert([
            'review_id' => (int)$review['review_id'],
            'product_id' => (int)$review['product_id'],
            'mer_id' => (int)$review['mer_id'],
            'uid' => (int)$log['uid'],
            'operator_role' => (string)$log['operator_role'],
            'segment' => (string)$log['segment'],
            'action' => (string)$log['action'],
            'old_value' => $old,
            'new_value' => $new,
            'old_len' => (int)mb_strlen($old, 'UTF-8'),
            'new_len' => (int)mb_strlen($new, 'UTF-8'),
            'client' => (string)$log['client'],
            'create_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 已采纳/已复制的段（按留痕去重） */
    private function adoptedSegments(int $reviewId): array
    {
        $rows = Db::name(self::LOG_TABLE)->where('review_id', $reviewId)
            ->whereIn('action', ['adopt', 'adopt_all'])
            ->field('segment')->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $s = (string)($r['segment'] ?? '');
            if ($s !== '' && in_array($s, AiContentRuleService::FIELDS, true) && !in_array($s, $out, true)) {
                $out[] = $s;
            }
        }
        return $out;
    }

    private function computeAdoptStatus(string $action, array $adopted, array $row): string
    {
        if ($action === 'adopt_all') {
            return self::ADOPT_ADOPTED;
        }
        $current = (string)($row['adopt_status'] ?? self::ADOPT_PENDING);
        if (count($adopted) >= count(AiContentRuleService::FIELDS)) {
            return self::ADOPT_ADOPTED;
        }
        if (count($adopted) > 0) {
            return self::ADOPT_PARTIAL;
        }
        return $current === self::ADOPT_IGNORED ? self::ADOPT_IGNORED : self::ADOPT_PENDING;
    }

    // ==================================================================
    // 视图装配
    // ==================================================================

    private function formatForMerchant(array $p, array $row): array
    {
        $issues = $this->jsonDecode($row['issues_json']);
        $sugPack = $this->jsonDecode($row['suggestions_json']);
        $segments = (array)($sugPack['segments'] ?? []);
        $status = (string)$row['status'];

        $suggestions = null;
        $changed = 0;
        if ($segments) {
            foreach (AiContentRuleService::FIELDS as $k) {
                if (!empty($segments[$k]['changed'])) {
                    $changed++;
                }
            }
            $suggestions = [];
            foreach (AiContentRuleService::FIELDS as $k) {
                $item = (array)($segments[$k] ?? []);
                $suggestions[$k] = [
                    'before' => (string)($item['before'] ?? ''),
                    'after' => (string)($item['after'] ?? ''),
                    'changed' => !empty($item['changed']),
                    'why' => array_values((array)($item['why'] ?? [])),
                ];
            }
        }

        $degraded = [];
        if ($status === self::ST_RULES_ONLY) {
            $reason = (string)$row['degrade_reason'];
            $degraded[] = $reason === 'budget_exceeded' ? 'ai.budget_exceeded' : ($reason === 'switch_off' ? 'ai.disabled' : 'ai.unavailable');
        } elseif ($status === self::ST_FAILED || $status === self::ST_GIVE_UP) {
            $reason = (string)$row['degrade_reason'];
            $degraded[] = in_array($reason, ['ai.timeout', 'model_timeout'], true) ? 'ai.timeout' : 'ai.unavailable';
        }

        $adoptStatus = (string)$row['adopt_status'];

        return [
            'product_id' => (int)$row['product_id'],
            'review_id' => (int)$row['review_id'],
            'content_version' => (string)$row['content_version'],
            'content_score' => (int)$row['content_score'],
            'grade' => (string)$row['grade'],
            'grade_text' => AiContentRuleService::gradeText((string)$row['grade']),
            'status' => $status,
            'status_text' => $this->statusText($status),
            'score_reason' => (string)($row['score_reason'] ?? ''),
            'issues' => $issues,
            'suggestions' => $suggestions,
            'typos' => $this->jsonDecode($row['typos_json']),
            'layout_notes' => $this->jsonDecode($row['layout_notes_json']),
            'adopt_status' => $adoptStatus,
            'adopted_segments' => $this->adoptedSegments((int)$row['review_id']),
            'bulk_adopt_allowed' => $changed > 1,
            'changed_count' => $changed,
            'material_locked' => $this->isMaterialLocked($p),
            'lock_text' => $this->isMaterialLocked($p) ? self::LOCK_TEXT : '',
            'degraded' => $degraded,
            'degraded_text' => $degraded ? 'AI 改写建议当前未开启或暂不可用；下面的缺项与排版提示来自平台规则，可以直接参考。' : '',
            'disclaimer' => V6ContentReviewHandler::DISCLAIMER,
            // 前端「上次巡检时间」：gen_time 为定稿字段；last_gen_time 保留兼容旧版前端（下版可删）
            'gen_time' => (string)($row['gen_time'] ?? ''),
            'last_gen_time' => (string)($row['gen_time'] ?? ''),
            'notify_status' => (string)$row['notify_status'],
            'caliber' => $this->caliber(),
        ];
    }

    private function statusText(string $status): string
    {
        $map = [
            self::ST_PENDING_AI => '正在检查，稍后回来看',
            self::ST_RULES_ONLY => '已生成内容问题清单',
            self::ST_DONE => '已生成建议',
            self::ST_FAILED => '这次没生成出来，会自动再试',
            self::ST_GIVE_UP => '这次没生成出来，可先按问题清单自行优化',
            self::ST_EXPIRED => '内容已更新，正在重新检查',
        ];
        return $map[$status] ?? '待检查';
    }

    /** 资料是否被锁（待审=1 / 已上架=3）：锁定时采纳按钮禁用，只能复制 */
    private function isMaterialLocked(array $p): bool
    {
        $audit = (int)($p['audit_status'] ?? 0);
        return in_array($audit, [1, 3], true);
    }

    private function caliber(): array
    {
        return [
            'score' => '内容完成度＝五段齐全 40 ＋ 详情充实度 25 ＋ 详情排版 20 ＋ 卖点质量 8 ＋ 文案独立性 7（纯规则计算，可解释）',
            'ai' => '改写稿来自 AI 建议，仅供参考；采纳后仍需你手动保存',
            'no_decision' => '本功能不做合规判定，不代表商品能否过审',
        ];
    }

    /** 合并 issues：规则为权威；AI 可细化同码的 detail/severity，不得新增规则没发现的问题 */
    private function mergeIssues(array $ruleIssues, array $aiIssues): array
    {
        $aiMap = [];
        foreach ($aiIssues as $it) {
            if (is_array($it) && isset($it['code'])) {
                $aiMap[(string)$it['code']] = $it;
            }
        }
        $out = [];
        foreach ($ruleIssues as $it) {
            $code = (string)($it['code'] ?? '');
            $merged = $it;
            if (isset($aiMap[$code])) {
                $sev = strtolower((string)($aiMap[$code]['severity'] ?? ''));
                if (in_array($sev, ['high', 'medium', 'low'], true)) {
                    $merged['severity'] = $sev;
                }
                $detail = trim((string)($aiMap[$code]['detail'] ?? ''));
                if ($detail !== '') {
                    $merged['detail'] = V6ContentReviewHandler::cut($detail, 80);
                }
            }
            $out[] = $merged;
        }
        return $out;
    }

    // ==================================================================
    // 统计 / 配置
    // ==================================================================

    private function kpi(): array
    {
        $total = (int)Db::name('store_product')->where('is_del', 0)->where('type', 0)->count();
        $out = ['total' => $total, 'need_review' => 0, 'done' => 0, 'adopted' => 0, 'notified' => 0, 'adopt_rate' => 0.0, 'cost_today_cny' => $this->todayCost()];
        try {
            $out['need_review'] = (int)Db::name(self::TABLE)->where('content_score', '<', AiContentRuleService::PASS_SCORE)
                ->where('status', '<>', self::ST_EXPIRED)->count();
            $out['done'] = (int)Db::name(self::TABLE)->where('status', self::ST_DONE)->count();
            $out['adopted'] = (int)Db::name(self::TABLE)->whereIn('adopt_status', [self::ADOPT_ADOPTED, self::ADOPT_PARTIAL])->count();
            $out['notified'] = (int)Db::name(self::TABLE)->where('notify_status', 'sent')->count();
            $out['adopt_rate'] = $out['notified'] > 0 ? round($out['adopted'] / $out['notified'], 4) : 0.0;
        } catch (\Throwable $e) {
            // 列表页统计失败不影响主查询
        }
        return $out;
    }

    private function todayStats(): array
    {
        $today = date('Y-m-d 00:00:00');
        return [
            'rows_today' => (int)Db::name(self::TABLE)->where('create_time', '>=', $today)->count(),
            'ai_called_today' => (int)Db::name(self::TABLE)->where('gen_time', '>=', $today)->where('is_cached', 0)->where('tokens_in', '>', 0)->count(),
            'cached_today' => (int)Db::name(self::TABLE)->where('gen_time', '>=', $today)->where('is_cached', 1)->count(),
            'notified_today' => (int)Db::name(self::TABLE)->where('notify_time', '>=', $today)->count(),
        ];
    }

    public function todayCost(): float
    {
        $today = date('Y-m-d 00:00:00');
        return round((float)Db::name(self::TABLE)->where('gen_time', '>=', $today)->sum('cost_cny'), 6);
    }

    /** 本任务日预算（¥，0=不限额）：msd_ai_content_inspect_budget */
    public function taskDailyBudget(): float
    {
        $v = $this->sysConfig('msd_ai_content_inspect_budget', '5');
        return is_numeric($v) ? (float)$v : 5.0;
    }

    private function sysConfig(string $key, string $default = ''): string
    {
        try {
            $v = Db::name('system_config_value')->where('config_key', $key)->where('mer_id', 0)->value('value');
            return $v === null ? $default : (string)$v;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /**
     * 成本列：同版本多次调用（含缓存命中）时 tokens 取历史最大、成本累加，
     * 避免「重跑一次缓存命中」把已花的钱刷成 0（月度对账会失真）。
     */
    private function costColumns(array $meta, float $cost, array $prev = []): array
    {
        $prevCost = (float)($prev['cost_cny'] ?? 0.0);
        return [
            'provider' => (string)($meta['provider'] ?? ''),
            'model' => (string)($meta['model'] ?? ''),
            'tokens_in' => max((int)($prev['tokens_in'] ?? 0), (int)($meta['tokens_in'] ?? 0)),
            'tokens_out' => max((int)($prev['tokens_out'] ?? 0), (int)($meta['tokens_out'] ?? 0)),
            'cost_cny' => round($prevCost + max(0.0, $cost), 6),
            'latency_ms' => (int)($meta['latency_ms'] ?? 0),
            'is_cached' => !empty($meta['cached']) ? 1 : 0,
            'trace_id' => (string)($meta['trace_id'] ?? ''),
        ];
    }

    // ==================================================================
    // 小工具
    // ==================================================================

    private function suggestionsOf(array $row): array
    {
        $pack = $this->jsonDecode($row['suggestions_json']);
        return (array)($pack['segments'] ?? []);
    }

    private function json($value): string
    {
        return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function jsonDecode($raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $v = json_decode($raw, true);
        return is_array($v) ? $v : [];
    }

    private function tableName(string $name): string
    {
        $prefix = (string)config('database.connections.mysql.prefix');
        return $prefix . $name;
    }
}
