<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台 AI 生图（商品管理配合）· 服务编排
// | 路由：route/admin/meishidaAiAdmin.php
// |   POST /sys/meishida/ai/admin/image          创建异步生图任务（1–3 张候选）
// |   GET  /sys/meishida/ai/admin/image-status?task_id=  查询/转存（首次完成时把 DashScope 临时 URL 转存本站）
// |
// | 复用：
// |   - 生图/查询：既有 MeishidaAiService::textToImage()/imageTask()（DashScope 通义万相异步；不新增供应商/密钥）；
// |   - 转存：同 PortalProductController::persistAiImage() 思路（下载到 public/uploads/product_ai/YYYYMM/ → 本站 URL）；
// |   - 限流/预算/配额：沿用网关键（msd_ai_gw_calls_*/rl_*/budget_* + msd_ai_daily_budget_cny/daily_cap）；
// |   - 审计：复用 eb_meishida_ai_task_log（task=admin.image，trace_id=aiimg_...；不新增表）；
// |   - 开关：总闸 msd_ai_gateway_enabled + msd_ai_admin_image_enabled（默认 0）；权限节点 meishida/ai-admin/image（12372）。
// |
// | 红线：
// |   - 只生成候选图；不写商品表/不写配置/不自动保存/不提交；人工采用后由前端回填表单、仍需人工保存；
// |   - 不虚构功效/认证/产地/品牌；不仿冒他人包装/商标；包装文字需人工核对（prompt 禁止生成可读文字/品牌/认证）；
// |   - AI 生成标识：响应固定 ai_generated=true + ai_label + disclaimer（前端候选卡需展示「AI 生成」标识）；
// |   - 参考图只接受本站/已上传素材（/uploads/...）；不接收外部链接/证件/手机号/财务隐私图；本批文生图不将参考图上传第三方；
// |   - 失败/超时/超预算/限流 → 明确降级（HTTP 200 + degraded=true + reason + 提示稍后重试/用已有图），不阻断业务；
// |   - 状态存 Redis（TTL 7200s，不新增表）；图片文件落 public/uploads/product_ai/YYYYMM/（本地媒体；可按保留期人工清理）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\services\meishida\Ai\AiAdminException;
use app\common\services\meishida\Ai\AiAdminImageAudit;
use app\common\services\meishida\Ai\AiPiiGuard;

class AiAdminImageService
{
    const GATEWAY_SWITCH = 'msd_ai_gateway_enabled';
    const SWITCH = 'msd_ai_admin_image_enabled';
    const ROLES_KEY = 'msd_ai_admin_roles';
    const COST_KEY = 'msd_ai_admin_image_cost';
    const BUDGET_KEY = 'msd_ai_daily_budget_cny';
    const CAP_KEY = 'msd_ai_daily_cap';
    const TASK = 'admin.image';
    const TASK_BIZ = 'admin_image';
    const USE_NODE = 'meishida/ai-admin/use';
    const IMAGE_NODE = 'meishida/ai-admin/image';

    const DEFAULT_ROLE_IDS = [21];
    const DEFAULT_COST_PER_IMAGE = 0.10;
    const DEFAULT_DAILY_BUDGET = 100.0;
    const DEFAULT_DAILY_CAP = 300;
    const QUOTA = ['per_user_min' => 3, 'per_user_day' => 20, 'per_task_day' => 60, 'global_day' => 100];

    const MAX_COUNT = 3;
    const DEFAULT_COUNT = 1;
    const STATE_PREFIX = 'msd_ai_admin_img_';
    const STATE_TTL = 7200;        // 2 小时；过期后 status 返回 404（审计/文件保留）
    const TASK_TIMEOUT = 900;      // 15 分钟未完成视为超时失败
    const POLL_AFTER_MS = 5000; // 实测 wan2.2-t2i-flash 生成约 3–7 分钟；建议前端 ≥5s 轮询（≤15 分钟上限）
    const MAX_TEXT = 600;

    const AI_LABEL = 'AI 生成图片，仅供参考，采用前请核对实物与合规';
    const DISCLAIMER = 'AI 生成图片，仅供参考，采用前请核对实物与合规；不自动保存/提交，采用后仍需人工核对并保存。';
    const COST_NOTE = '费用为估算值（可配单价 msd_ai_admin_image_cost，非账单；以阿里云百炼账单为准）';

    const SCENES = [
        'main_white' => '白底主图',
        'scene' => '场景图',
        'package' => '包装图',
        'detail' => '细节图',
        'detail_long' => '详情图',
    ];
    const SCENE_ALIASES = [
        'main_white' => 'main_white', 'main' => 'main_white', 'white' => 'main_white', 'main-white' => 'main_white', '白底主图' => 'main_white', '主图' => 'main_white',
        'scene' => 'scene', '场景' => 'scene', '场景图' => 'scene',
        'package' => 'package', 'packaging' => 'package', '包装' => 'package', '包装图' => 'package',
        'detail' => 'detail', 'closeup' => 'detail', '细节' => 'detail', '细节图' => 'detail',
        'detail_long' => 'detail_long', 'long' => 'detail_long', 'long_detail' => 'detail_long', '详情图' => 'detail_long', '长图' => 'detail_long',
    ];
    const SCENE_DEFAULT_SIZE = [
        'main_white' => '1024*1024',
        'scene' => '1280*720',
        'package' => '1024*1024',
        'detail' => '1024*1024',
        'detail_long' => '720*1280',
    ];
    const SIZES = [
        '1024*1024' => '1:1 方图',
        '768*1024' => '3:4 竖图',
        '720*1280' => '9:16 竖图（详情长图）',
        '1280*720' => '16:9 横图',
        '1024*768' => '4:3 横图',
    ];
    const STYLES = [
        'clean' => '干净简洁',
        'appetizing' => '诱人食欲（暖光）',
        'fresh' => '新鲜清爽（自然光）',
        'premium' => '高端质感',
        'realistic' => '写实摄影',
        'minimal' => '极简',
        'store' => '门店实景',
        'kitchen' => '后厨/烹饪',
        'coldchain' => '冷链/冷柜',
    ];
    const BACKGROUNDS = [
        'auto' => '按场景自动',
        'white' => '纯白/浅灰背景',
        'kitchen' => '后厨/烹饪台',
        'restaurant' => '餐饮门店/餐桌',
        'store' => '商超货架/门店',
        'coldchain' => '冷链仓储/冷柜',
        'table' => '木质/石材桌面',
        'none' => '不限定',
    ];
    const COMPLIANCE_NOTES = [
        '不虚构功效、认证、产地、品牌、销量、价格；画面不出现绝对化用语',
        '不仿冒他人包装、商标、图片；包装不生成可读文字/品牌/认证标志，预留空白标签区人工核对',
        'AI 生成标识：候选图需在界面标注「AI 生成」，采用前请核对实物与合规',
        '参考图仅接受本站已上传素材；本批为文生图，参考图不上传第三方，仅作人工对照',
    ];

    /** @var callable|null */
    private $aiFactory;
    /** @var callable|null */
    private $configReader;
    /** @var object|null get/set/delete/incr */
    private $cache;
    /** @var callable|null */
    private $clock;
    /** @var callable|null */
    private $persist;
    /** @var object|null write/update */
    private $audit;

    public function __construct(
        ?callable $aiFactory = null,
        ?callable $configReader = null,
        $cache = null,
        ?callable $clock = null,
        ?callable $persist = null,
        $audit = null
    ) {
        $this->aiFactory = $aiFactory;
        $this->configReader = $configReader;
        $this->cache = $cache;
        $this->clock = $clock;
        $this->persist = $persist;
        $this->audit = $audit;
    }

    // ================================================================ 创建任务

    /**
     * @throws AiAdminException 400 入参非法；403 无权/角色/开关关闭；500 内部异常（脱敏）
     */
    public function create(array $raw, array $admin, ?callable $canUse = null): array
    {
        $role = $this->resolveRole($admin);
        if (empty($role['allowed'])) {
            throw new AiAdminException('当前账号不在后台 AI 助手灰度范围（仅超管与每食达运营）', 403, 'role_not_allowed', ['enabled' => false, 'reason' => 'role_not_allowed', 'task' => self::TASK]);
        }
        $this->assertPermission($role, $canUse);
        if ($this->cfg(self::GATEWAY_SWITCH) !== '1') {
            throw new AiAdminException('AI 助手总开关未启用，请联系平台管理员', 403, 'switch_off', ['enabled' => false, 'reason' => 'gateway_off', 'task' => self::TASK]);
        }
        if ($this->cfg(self::SWITCH) !== '1') {
            throw new AiAdminException('AI 生图未启用，请联系平台管理员', 403, 'switch_off', ['enabled' => false, 'reason' => 'task_off', 'task' => self::TASK]);
        }

        $req = $this->normalizeRequest($raw);
        $now = $this->now();
        $day = date('Ymd', $now);
        $adminId = (int)($admin['admin_id'] ?? 0);
        $principal = 'admin:' . $adminId;
        $costUnit = $this->costPerImage();
        $costEst = round($req['count'] * $costUnit, 6);

        // 限流/预算（复用网关键；不调模型/不调生图）
        $limit = $this->checkLimits($principal, $day);
        if ($limit !== '') {
            $msg = $this->limitMessage($limit);
            $trace = $this->newTraceId($now);
            $this->auditWrite([
                'trace_id' => $trace, 'task' => self::TASK, 'scene' => 'admin', 'subject_type' => 'admin',
                'subject_id' => (string)$adminId, 'role' => $this->auditRole($role), 'biz_type' => self::TASK_BIZ,
                'biz_id' => $req['product_id'], 'provider' => 'dashscope', 'model' => $this->modelName(),
                'prompt_version' => 'admin-image-prompt-v1', 'rule_version' => 'admin-image-rule-20261215', 'template_version' => 'admin-image-tpl-20261215',
                'status' => $this->limitStatus($limit), 'degraded' => 1, 'degrade_reason' => $limit, 'is_cached' => 0, 'model_called' => 0,
                'latency_ms' => 0, 'tokens_in' => 0, 'tokens_out' => 0, 'cost_cny' => 0.0, 'budget_day' => $day,
                'input_digest' => substr(hash('sha256', AiPiiGuard::canonicalJson($this->inputSummary($req))), 0, 32),
                'input_preview' => $this->previewText($req),
                'result_json' => ['task_id' => '', 'scene' => $req['scene'], 'size' => $req['size'], 'requested_count' => $req['count'], 'remote_count' => 0, 'error' => $limit],
                'external_ref' => '', 'adopted' => -1, 'adopt_action' => '', 'adopted_at' => null, 'feedback_score' => 0, 'feedback_note' => '', 'feedback_at' => null,
                'create_time' => date('Y-m-d H:i:s', $now),
            ]);
            return $this->failResponse($limit, $msg, $trace, $req, $costEst);
        }

        $prompt = $this->buildPrompt($req);
        $promptDigest = substr(hash('sha256', $prompt), 0, 32);
        $promptSummary = $this->promptSummary($req);
        $ai = $this->makeAi();
        $remote = [];
        $failed = 0;
        $t0 = microtime(true);
        for ($i = 0; $i < $req['count']; $i++) {
            $r = ['ok' => false];
            try {
                $r = $ai->textToImage($prompt, $req['size']);
            } catch (\Throwable $e) {
                $r = ['ok' => false, 'msg' => 'provider_exception'];
            }
            $tid = (string)($r['data']['output']['task_id'] ?? '');
            if (!empty($r['ok']) && $tid !== '') {
                $remote[] = $tid;
            } else {
                $failed++;
            }
        }
        $providerMs = (int)round((microtime(true) - $t0) * 1000);
        $trace = $this->newTraceId($now);

        if (!$remote) {
            // 全部失败：明确降级（提示稍后重试/用已有图）；不扣预算
            $this->auditWrite([
                'trace_id' => $trace, 'task' => self::TASK, 'scene' => 'admin', 'subject_type' => 'admin',
                'subject_id' => (string)$adminId, 'role' => $this->auditRole($role), 'biz_type' => self::TASK_BIZ,
                'biz_id' => $req['product_id'], 'provider' => 'dashscope', 'model' => $this->modelName(),
                'prompt_version' => 'admin-image-prompt-v1', 'rule_version' => 'admin-image-rule-20261215', 'template_version' => 'admin-image-tpl-20261215',
                'status' => 'degraded', 'degraded' => 1, 'degrade_reason' => 'provider_unavailable', 'is_cached' => 0, 'model_called' => 1,
                'latency_ms' => $providerMs, 'tokens_in' => 0, 'tokens_out' => 0, 'cost_cny' => 0.0, 'budget_day' => $day,
                'input_digest' => substr(hash('sha256', AiPiiGuard::canonicalJson($this->inputSummary($req))), 0, 32),
                'input_preview' => $this->previewText($req),
                'result_json' => ['task_id' => '', 'scene' => $req['scene'], 'size' => $req['size'], 'requested_count' => $req['count'], 'remote_count' => 0, 'failed_count' => $failed, 'error' => 'provider_unavailable', 'prompt_digest' => $promptDigest, 'prompt_summary' => $promptSummary, 'cost_est_cny' => 0, 'ai_generated' => true, 'ai_label' => self::AI_LABEL],
                'external_ref' => '', 'adopted' => -1, 'adopt_action' => '', 'adopted_at' => null, 'feedback_score' => 0, 'feedback_note' => '', 'feedback_at' => null,
                'create_time' => date('Y-m-d H:i:s', $now),
            ]);
            return $this->failResponse('provider_unavailable', 'AI 生图暂不可用，请稍后重试或使用已有图片', $trace, $req, 0.0);
        }

        // 预算/计数/限流预占（与网关同键；按实际成功创建的远端任务数计费估算）
        $costEst = round(count($remote) * $costUnit, 6);
        $this->reserve($principal, $day, $costEst);

        $state = [
            'task_id' => $trace,
            'admin_id' => $adminId,
            'scene' => $req['scene'],
            'size' => $req['size'],
            'count' => count($remote),
            'requested_count' => $req['count'],
            'remote_task_ids' => $remote,
            'status' => 'pending',
            'images' => [],
            'images_meta' => [],
            'failed_count' => $failed,
            'created_at' => $now,
            'cost_est_cny' => $costEst,
            'cost_unit' => $costUnit,
            'prompt_digest' => $promptDigest,
            'prompt_summary' => $promptSummary,
            'reference_image' => $req['reference_image'],
            'product_id' => $req['product_id'],
            'last_poll_at' => 0,
        ];
        $this->cacheSet(self::STATE_PREFIX . $trace, $state, self::STATE_TTL);

        $this->auditWrite([
            'trace_id' => $trace, 'task' => self::TASK, 'scene' => 'admin', 'subject_type' => 'admin',
            'subject_id' => (string)$adminId, 'role' => $this->auditRole($role), 'biz_type' => self::TASK_BIZ,
            'biz_id' => $req['product_id'], 'provider' => 'dashscope', 'model' => $this->modelName(),
            'prompt_version' => 'admin-image-prompt-v1', 'rule_version' => 'admin-image-rule-20261215', 'template_version' => 'admin-image-tpl-20261215',
            'status' => 'pending', 'degraded' => $failed > 0 ? 1 : 0, 'degrade_reason' => $failed > 0 ? 'partial_create_failed' : '', 'is_cached' => 0, 'model_called' => 1,
            'latency_ms' => $providerMs, 'tokens_in' => 0, 'tokens_out' => 0, 'cost_cny' => $costEst, 'budget_day' => $day,
            'input_digest' => substr(hash('sha256', AiPiiGuard::canonicalJson($this->inputSummary($req))), 0, 32),
            'input_preview' => $this->previewText($req),
            'result_json' => [
                'task_id' => $trace, 'scene' => $req['scene'], 'size' => $req['size'], 'requested_count' => $req['count'],
                'remote_count' => count($remote), 'failed_count' => $failed, 'remote_task_ids' => $remote,
                'prompt_digest' => $promptDigest, 'prompt_summary' => $promptSummary,
                'cost_est_cny' => $costEst, 'cost_note' => self::COST_NOTE, 'ai_generated' => true, 'ai_label' => self::AI_LABEL,
                'reference_image' => $req['reference_image'], 'reference_used' => false,
            ],
            'external_ref' => '', 'adopted' => -1, 'adopt_action' => '', 'adopted_at' => null, 'feedback_score' => 0, 'feedback_note' => '', 'feedback_at' => null,
            'create_time' => date('Y-m-d H:i:s', $now),
        ]);

        return [
            'task_id' => $trace,
            'trace_id' => $trace,
            'status' => 'pending',
            'image_url' => '',
            'image_urls' => [],
            'candidates' => [],
            'request_count' => $req['count'],
            'remote_count' => count($remote),
            'failed_count' => $failed,
            'cost_est_cny' => $costEst,
            'cost_note' => self::COST_NOTE,
            'ai_generated' => true,
            'ai_label' => self::AI_LABEL,
            'disclaimer' => self::DISCLAIMER,
            'compliance_notes' => self::COMPLIANCE_NOTES,
            'reference_image' => $req['reference_image'],
            'reference_used' => false,
            'reference_note' => $req['reference_image'] !== '' ? '本批为文生图：参考图仅作人工对照，未上传第三方；如需图生图/参考图重绘将在后续扩展支持' : '',
            'degraded' => $failed > 0,
            'degraded_reason' => $failed > 0 ? 'partial_create_failed' : null,
            'poll_after_ms' => self::POLL_AFTER_MS,
            'message' => '已提交 AI 生图任务，请轮询获取候选图（仅候选，不自动采用/保存）',
        ];
    }

    // ================================================================ 查询/转存

    /**
     * @throws AiAdminException 400 非法 task_id；403 无权；404 不存在/过期
     */
    public function status(string $taskId, array $admin, ?callable $canUse = null): array
    {
        $taskId = trim($taskId);
        if (!preg_match('/^aiimg_\d{8}_[a-f0-9]{12}$/', $taskId)) {
            throw new AiAdminException('task_id 不合法', 400, 'bad_input', ['task' => self::TASK]);
        }
        $role = $this->resolveRole($admin);
        if (empty($role['allowed'])) {
            throw new AiAdminException('当前账号不在后台 AI 助手灰度范围（仅超管与每食达运营）', 403, 'role_not_allowed', ['enabled' => false, 'reason' => 'role_not_allowed', 'task' => self::TASK]);
        }
        $this->assertPermission($role, $canUse);
        $adminId = (int)($admin['admin_id'] ?? 0);

        $state = $this->cacheGet(self::STATE_PREFIX . $taskId);
        if (!is_array($state)) {
            throw new AiAdminException('生图任务不存在或已过期（状态保留 2 小时）；请重新生成', 404, 'not_found', ['task' => self::TASK]);
        }
        // 仅创建人或超管可查（防越权枚举 task_id）
        if ((int)($state['admin_id'] ?? 0) !== $adminId && empty($role['is_super'])) {
            throw new AiAdminException('无权查看该生图任务', 403, 'no_permission', ['enabled' => false, 'reason' => 'no_permission', 'task' => self::TASK]);
        }

        $now = $this->now();
        $newlyFinished = false;
        if (in_array((string)$state['status'], ['pending', 'running'], true)) {
            $remoteIds = (array)($state['remote_task_ids'] ?? []);
            $ai = $this->makeAi();
            $urls = [];
            $failed = (int)($state['failed_count'] ?? 0);
            $stillPending = 0;
            $running = 0;
            foreach ($remoteIds as $rid) {
                $rid = (string)$rid;
                if ($rid === '') continue;
                $r = ['ok' => false];
                try {
                    $r = $ai->imageTask($rid);
                } catch (\Throwable $e) {
                    $r = ['ok' => false];
                }
                if (empty($r['ok'])) {
                    $stillPending++;
                    continue;
                }
                $st = strtoupper((string)($r['status'] ?? 'UNKNOWN'));
                if ($st === 'SUCCEEDED') {
                    $u = (string)($r['image_url'] ?? '');
                    if ($u !== '') $urls[] = $u;
                    else $failed++;
                } elseif ($st === 'FAILED' || $st === 'CANCELED' || $st === 'CANCELLED') {
                    $failed++;
                } elseif ($st === 'RUNNING') {
                    $stillPending++;
                    $running++;
                } else {
                    $stillPending++;
                }
            }
            // 超时也视为终态失败（避免永远 pending）
            $expired = ($now - (int)($state['created_at'] ?? $now)) > self::TASK_TIMEOUT;
            if ($stillPending === 0 || $expired) {
                if ($expired && $stillPending > 0) $failed += $stillPending;
                $images = [];
                $meta = [];
                foreach ($urls as $u) {
                    $final = $this->persistUrl($u);
                    $persisted = (bool)preg_match('#^https?://mer\.simadongpin\.com/uploads/product_ai/#i', $final);
                    $images[] = $final;
                    $meta[] = ['url' => $final, 'persisted' => $persisted, 'ai_generated' => true, 'label' => self::AI_LABEL];
                }
                $finalStatus = $images ? 'succeeded' : 'failed';
                $degraded = (!$images || $failed > 0);
                $reason = !$images ? ($expired && $stillPending > 0 ? 'provider_timeout' : 'provider_failed') : ($failed > 0 ? 'partial_failed' : '');
                $elapsed = max(0, ($now - (int)($state['created_at'] ?? $now)) * 1000);
                $state['status'] = $finalStatus;
                $state['images'] = $images;
                $state['images_meta'] = $meta;
                $state['failed_count'] = $failed;
                $state['finished_at'] = $now;
                $state['elapsed_ms'] = $elapsed;
                $state['degraded'] = $degraded;
                $state['degraded_reason'] = $reason;
                $this->cacheSet(self::STATE_PREFIX . $taskId, $state, self::STATE_TTL);
                $newlyFinished = true;
                $this->auditUpdate($taskId, [
                    'status' => $images ? ($failed > 0 ? 'degraded' : 'ok') : 'error',
                    'degraded' => $degraded ? 1 : 0,
                    'degrade_reason' => $reason,
                    'latency_ms' => $elapsed,
                    'result_json' => [
                        'task_id' => $taskId, 'scene' => $state['scene'] ?? '', 'size' => $state['size'] ?? '',
                        'requested_count' => (int)($state['requested_count'] ?? 0), 'remote_count' => count($remoteIds),
                        'succeeded_count' => count($images), 'failed_count' => $failed,
                        'images' => $images, 'persisted' => array_values(array_map(function ($m) { return !empty($m['persisted']); }, $meta)),
                        'elapsed_ms' => $elapsed, 'cost_est_cny' => (float)($state['cost_est_cny'] ?? 0), 'cost_note' => self::COST_NOTE,
                        'prompt_digest' => (string)($state['prompt_digest'] ?? ''), 'prompt_summary' => (string)($state['prompt_summary'] ?? ''),
                        'ai_generated' => true, 'ai_label' => self::AI_LABEL, 'reference_used' => false,
                    ],
                ]);
            } else {
                $state['status'] = $running > 0 ? 'running' : 'pending';
                $state['last_poll_at'] = $now;
                $state['failed_count'] = $failed;
                $this->cacheSet(self::STATE_PREFIX . $taskId, $state, self::STATE_TTL);
            }
        }

        $images = array_values((array)($state['images'] ?? []));
        $meta = array_values((array)($state['images_meta'] ?? []));
        $candidates = [];
        foreach ($images as $idx => $u) {
            $candidates[] = [
                'url' => $u,
                'persisted' => !empty($meta[$idx]['persisted']),
                'ai_generated' => true,
                'label' => self::AI_LABEL,
            ];
        }
        $st = (string)$state['status'];
        $degraded = !empty($state['degraded']) || $st === 'failed';
        $reason = (string)($state['degraded_reason'] ?? '');
        $elapsed = isset($state['elapsed_ms']) ? (int)$state['elapsed_ms'] : max(0, ($now - (int)($state['created_at'] ?? $now)) * 1000);

        $out = [
            'task_id' => $taskId,
            'trace_id' => $taskId,
            'status' => $st,
            'image_url' => $images[0] ?? '',
            'image_urls' => $images,
            'candidates' => $candidates,
            'request_count' => (int)($state['requested_count'] ?? 0),
            'remote_count' => count((array)($state['remote_task_ids'] ?? [])),
            'succeeded_count' => count($images),
            'failed_count' => (int)($state['failed_count'] ?? 0),
            'cost_est_cny' => (float)($state['cost_est_cny'] ?? 0),
            'cost_note' => self::COST_NOTE,
            'ai_generated' => true,
            'ai_label' => self::AI_LABEL,
            'disclaimer' => self::DISCLAIMER,
            'compliance_notes' => self::COMPLIANCE_NOTES,
            'reference_image' => (string)($state['reference_image'] ?? ''),
            'reference_used' => false,
            'reference_note' => !empty($state['reference_image']) ? '本批为文生图：参考图仅作人工对照，未上传第三方' : '',
            'degraded' => $degraded,
            'degraded_reason' => $reason !== '' ? $reason : null,
            'elapsed_ms' => $elapsed,
            'newly_finished' => $newlyFinished,
        ];
        if (in_array($st, ['pending', 'running'], true)) {
            $out['poll_after_ms'] = self::POLL_AFTER_MS;
            $out['message'] = 'AI 正在生成候选图，请稍后轮询（仅候选，不自动采用/保存）';
        } elseif ($st === 'succeeded') {
            $out['message'] = $failedCount = (int)($state['failed_count'] ?? 0) > 0
                ? '已生成部分候选图（部分失败），请人工核对后采用；仅候选，不自动保存'
                : '已生成候选图，请人工核对后采用；仅候选，不自动保存';
        } else {
            $out['message'] = 'AI 生图未成功（超时或上游失败），请稍后重试或使用已有图片';
        }
        return $out;
    }

    // ================================================================ 入参白名单/校验

    private function normalizeRequest(array $raw): array
    {
        $str = function ($v, int $max, string $label, bool $required = false) {
            if (!is_scalar($v)) $v = '';
            $s = trim((string)preg_replace('/\s+/u', ' ', (string)$v));
            if ($s === '') {
                if ($required) throw new AiAdminException($label . '不能为空', 400, 'bad_input');
                return '';
            }
            if (mb_strlen($s) > $max) throw new AiAdminException($label . '最多 ' . $max . ' 字', 400, 'bad_input');
            if (AiPiiGuard::scanPii($s)) {
                throw new AiAdminException('请勿输入手机号、证件号、链接、微信号等敏感信息（' . $label . '）', 400, 'bad_input');
            }
            return AiPiiGuard::redactText($s);
        };

        $productName = $str($raw['product_name'] ?? '', 60, '商品名称', true);
        $category = $str($raw['category_name'] ?? $raw['category'] ?? '', 40, '类目');
        $spec = $str($raw['spec'] ?? '', 40, '规格');
        $selling = $str($raw['selling_points'] ?? $raw['sell_point'] ?? '', 120, '卖点');
        $copy = $str($raw['copy_text'] ?? $raw['copy'] ?? '', 200, '卖点文案');

        $sceneRaw = strtolower(trim((string)($raw['scene'] ?? 'main_white')));
        $scene = self::SCENE_ALIASES[$sceneRaw] ?? '';
        if ($scene === '') $scene = self::SCENE_ALIASES[(string)($raw['scene'] ?? '')] ?? '';
        if ($scene === '') throw new AiAdminException('scene 不合法（支持：main_white/scene/package/detail/detail_long）', 400, 'bad_input');

        $styleRaw = strtolower(trim((string)($raw['style'] ?? 'clean')));
        $style = isset(self::STYLES[$styleRaw]) ? $styleRaw : '';
        if ($style === '') throw new AiAdminException('style 不合法（支持：' . implode('/', array_keys(self::STYLES)) . '）', 400, 'bad_input');

        $bgRaw = strtolower(trim((string)($raw['background'] ?? 'auto')));
        $background = isset(self::BACKGROUNDS[$bgRaw]) ? $bgRaw : '';
        if ($background === '') throw new AiAdminException('background 不合法（支持：' . implode('/', array_keys(self::BACKGROUNDS)) . '）', 400, 'bad_input');

        $size = trim((string)($raw['size'] ?? ''));
        if ($size === '') $size = self::SCENE_DEFAULT_SIZE[$scene] ?? '1024*1024';
        if (!isset(self::SIZES[$size])) {
            throw new AiAdminException('size 不合法（支持：' . implode('/', array_keys(self::SIZES)) . '）', 400, 'bad_input');
        }

        $countRaw = $raw['count'] ?? self::DEFAULT_COUNT;
        if (!is_numeric($countRaw)) throw new AiAdminException('count 需为 1–3 的整数', 400, 'bad_input');
        $count = (int)$countRaw;
        if ($count < 1 || $count > self::MAX_COUNT || (string)(int)$countRaw !== (string)$countRaw && (float)$countRaw != (float)$count) {
            throw new AiAdminException('count 需为 1–3 的整数', 400, 'bad_input');
        }

        $ref = trim((string)($raw['reference_image'] ?? ''));
        if ($ref !== '') {
            if (strpos($ref, '..') !== false || preg_match('/[\s\'"<>]/', $ref)) {
                throw new AiAdminException('参考图仅支持本站已上传素材（/uploads/...），不支持外部链接/敏感图', 400, 'bad_input');
            }
            if (preg_match('#^https://mer\.simadongpin\.com/uploads/[A-Za-z0-9_\-/\.]+$#', $ref)) {
                // ok
            } elseif (preg_match('#^/uploads/[A-Za-z0-9_\-/\.]+$#', $ref)) {
                $ref = 'https://mer.simadongpin.com' . $ref;
            } elseif (preg_match('#^uploads/[A-Za-z0-9_\-/\.]+$#', $ref)) {
                $ref = 'https://mer.simadongpin.com/' . $ref;
            } else {
                throw new AiAdminException('参考图仅支持本站已上传素材（/uploads/...），不支持外部链接/敏感图', 400, 'bad_input');
            }
        }

        $productId = max(0, (int)($raw['product_id'] ?? 0));

        return [
            'product_name' => $productName,
            'category_name' => $category,
            'spec' => $spec,
            'selling_points' => $selling,
            'copy_text' => $copy,
            'scene' => $scene,
            'style' => $style,
            'background' => $background,
            'size' => $size,
            'count' => $count,
            'reference_image' => $ref,
            'product_id' => $productId,
        ];
    }

    // ================================================================ prompt（确定性模板；不虚构/不仿冒）

    public function buildPrompt(array $req): string
    {
        $sceneText = [
            'main_white' => '电商平台商品主图：纯白背景（#FFFFFF），商品主体居中、约占画面 70%，柔和均匀棚拍光，真实材质与色泽，高清晰度，干净无杂物；画面不出现任何文字、水印、logo、品牌、认证标志、二维码、价格标签、人物。',
            'scene' => '餐饮经营场景图：将商品置于真实、干净、整洁的餐饮使用场景中，自然光或暖光，突出商品本体与份量/规格感；画面不出现任何文字、水印、logo、品牌、认证标志、二维码、联系方式、人物正脸。',
            'package' => '预包装食品包装展示图（合规展示）：展示简洁合规的包装正面与商品本体，画面干净；包装上不生成任何品牌、商标、认证标志、功效、产地、价格、二维码或可读文字，预留干净空白标签区供人工后期添加；不仿冒任何现有品牌包装。',
            'detail' => '商品细节特写图：近距离展示切面/纹理/规格对比，突出真实质感与新鲜度，背景简洁虚化；画面不出现任何文字、水印、logo、认证标志、二维码。',
            'detail_long' => '竖版商品详情图模块：以真实商品为主体，构图适合竖屏浏览，层次清晰并有留白；画面不出现任何文字、水印、logo、品牌、认证标志、二维码、联系方式。',
        ][$req['scene']] ?? '';
        $styleText = self::STYLES[$req['style']] ?? '干净简洁';
        $bgText = self::BACKGROUNDS[$req['background']] ?? '按场景自动';
        $facts = [];
        $facts[] = '商品名称：' . $req['product_name'];
        if ($req['category_name'] !== '') $facts[] = '类目：' . $req['category_name'];
        if ($req['spec'] !== '') $facts[] = '规格：' . $req['spec'];
        if ($req['selling_points'] !== '') $facts[] = '卖点：' . $req['selling_points'];
        if ($req['copy_text'] !== '') $facts[] = '文案参考：' . $req['copy_text'];
        $facts[] = '画面风格：' . $styleText . '；背景：' . $bgText . '；尺寸比例：' . (self::SIZES[$req['size']] ?? $req['size']);
        $constraints = '硬性要求：只表现以上用户提供的商品名称/类目/规格/卖点信息，不得虚构或添加功效、疗效、认证、奖项、产地、品牌、商标、销量、排名、价格或绝对化用语（最、第一、100%、纯天然、零添加、治疗、根治等）；不得仿冒他人包装/商标/图片；不出现真实人物肖像、二维码、联系方式、外部链接；食品形态与色泽需真实可信；画面不出现可读文字与标签。';
        $avoid = '避免：任何文字、乱码、水印、logo、品牌、认证标志、二维码、手机号、价格牌、夸张特效、畸形结构、塑料感、重复堆叠、人物正脸。';
        return implode("\n", [$sceneText, implode('；', $facts) . '。', $constraints, $avoid]);
    }

    private function promptSummary(array $req): string
    {
        $parts = ['场景=' . (self::SCENES[$req['scene']] ?? $req['scene']), '尺寸=' . $req['size'], '风格=' . (self::STYLES[$req['style']] ?? ''), '商品=' . $req['product_name']];
        if ($req['spec'] !== '') $parts[] = '规格=' . $req['spec'];
        if ($req['selling_points'] !== '') $parts[] = '卖点=' . $req['selling_points'];
        if ($req['category_name'] !== '') $parts[] = '类目=' . $req['category_name'];
        return mb_substr(implode('；', $parts), 0, 160);
    }

    private function inputSummary(array $req): array
    {
        return [
            'product_name' => $req['product_name'], 'category_name' => $req['category_name'], 'spec' => $req['spec'],
            'selling_points' => $req['selling_points'], 'copy_text' => $req['copy_text'], 'scene' => $req['scene'],
            'style' => $req['style'], 'background' => $req['background'], 'size' => $req['size'], 'count' => $req['count'],
            'reference_image' => $req['reference_image'], 'product_id' => $req['product_id'],
        ];
    }

    private function previewText(array $req): string
    {
        $s = 'admin.image scene=' . $req['scene'] . ' size=' . $req['size'] . ' count=' . $req['count']
            . ' product=' . mb_substr($req['product_name'], 0, 40)
            . ($req['spec'] !== '' ? ' spec=' . mb_substr($req['spec'], 0, 20) : '')
            . ($req['selling_points'] !== '' ? ' sell=' . mb_substr($req['selling_points'], 0, 30) : '')
            . ($req['reference_image'] !== '' ? ' ref=site' : '');
        return AiPiiGuard::safeText($s, 400);
    }

    // ================================================================ 权限/角色/配置

    private function resolveRole(array $admin): array
    {
        $level = (int)($admin['level'] ?? 1);
        $roles = array_values(array_unique(array_map('intval', (array)($admin['roles'] ?? []))));
        $isAgent = (int)($admin['is_agent'] ?? 0) === 1;
        $isSuper = ($level === 0) && !$isAgent;
        $allowedIds = $this->adminRoleIds();
        $allowed = $isSuper || (!$isAgent && count(array_intersect($roles, $allowedIds)) > 0);
        return ['allowed' => $allowed, 'is_super' => $isSuper, 'is_agent' => $isAgent, 'roles' => $roles];
    }

    private function adminRoleIds(): array
    {
        $raw = $this->cfg(self::ROLES_KEY);
        if ($raw === '') return self::DEFAULT_ROLE_IDS;
        if ($raw === '0') return [];
        $ids = [];
        foreach (preg_split('/[\s,，]+/u', $raw) ?: [] as $p) {
            if (is_numeric($p) && (int)$p > 0) $ids[] = (int)$p;
        }
        return array_values(array_unique($ids));
    }

    private function auditRole(array $role): string
    {
        if (!empty($role['is_super'])) return 'superadmin';
        if (!empty($role['is_agent'])) return 'agent';
        if (empty($role['roles'])) return 'admin';
        $roles = (array)$role['roles'];
        if (in_array(21, $roles, true)) return 'role21';
        return 'role' . implode('_', array_slice($roles, 0, 3));
    }

    private function assertPermission(array $role, ?callable $canUse): void
    {
        $isSuper = !empty($role['is_super']);
        $can = function (string $node) use ($isSuper, $canUse): bool {
            if ($isSuper) return true;
            if (!is_callable($canUse)) return false;
            try {
                return (bool)$canUse($node);
            } catch (\Throwable $e) {
                return false;
            }
        };
        if (!$can(self::USE_NODE) || !$can(self::IMAGE_NODE)) {
            throw new AiAdminException('当前账号没有 AI 生图权限', 403, 'no_permission', ['enabled' => false, 'reason' => 'no_permission', 'task' => self::TASK]);
        }
    }

    private function cfg(string $key): string
    {
        try {
            if (is_callable($this->configReader)) {
                $v = ($this->configReader)($key);
            } elseif (function_exists('systemConfigNoCache')) {
                $v = systemConfigNoCache($key);
            } else {
                return '';
            }
            return is_scalar($v) ? trim((string)$v) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function costPerImage(): float
    {
        $raw = $this->cfg(self::COST_KEY);
        if ($raw === '' || !is_numeric($raw)) return self::DEFAULT_COST_PER_IMAGE;
        $v = (float)$raw;
        return $v > 0 ? min(10.0, $v) : self::DEFAULT_COST_PER_IMAGE;
    }

    private function budgetLimit(): float
    {
        $raw = $this->cfg(self::BUDGET_KEY);
        if ($raw === '' || !is_numeric($raw)) return self::DEFAULT_DAILY_BUDGET;
        $v = (float)$raw;
        return $v > 0 ? $v : 0.0;
    }

    private function dailyCap(): int
    {
        $raw = $this->cfg(self::CAP_KEY);
        if ($raw === '' || !is_numeric($raw)) return self::DEFAULT_DAILY_CAP;
        $v = (int)$raw;
        return $v > 0 ? $v : 0;
    }

    private function modelName(): string
    {
        try {
            $v = env('AI_IMAGE_MODEL', '');
            if (is_string($v) && trim($v) !== '') return mb_substr(trim($v), 0, 48);
        } catch (\Throwable $e) {
        }
        return 'wan2.2-t2i-flash';
    }

    private function now(): int
    {
        try {
            if (is_callable($this->clock)) return (int)($this->clock)();
        } catch (\Throwable $e) {
        }
        return time();
    }

    private function ttlDay(): int
    {
        $now = $this->now();
        return max(60, (int)strtotime('tomorrow', $now) - $now);
    }

    private function newTraceId(int $now): string
    {
        try {
            $rand = bin2hex(random_bytes(6));
        } catch (\Throwable $e) {
            $rand = substr(md5($now . microtime(true) . random_int(1, 999999)), 0, 12);
        }
        return 'aiimg_' . date('Ymd', $now) . '_' . $rand;
    }

    // ================================================================ 限流/预算（复用网关键）

    private function checkLimits(string $principal, string $day): string
    {
        $limit = $this->budgetLimit();
        $spent = (float)$this->cacheGet('msd_ai_gw_budget_' . $day, 0.0);
        if ($limit > 0 && $spent >= $limit) return 'budget_exceeded';
        $cap = $this->dailyCap();
        if ($cap > 0 && (int)$this->cacheGet('msd_ai_gw_calls_' . $day, 0) >= $cap) return 'global_cap_exceeded';
        $q = self::QUOTA;
        if ((int)$this->cacheGet('msd_ai_gw_rl_user_min_admin.image_' . $this->principalKey($principal), 0) >= $q['per_user_min']) return 'rate_limited';
        if ((int)$this->cacheGet('msd_ai_gw_rl_user_day_admin.image_' . $this->principalKey($principal) . '_' . $day, 0) >= $q['per_user_day']) return 'quota_exceeded';
        if ((int)$this->cacheGet('msd_ai_gw_rl_task_day_admin.image_' . $day, 0) >= $q['per_task_day']) return 'quota_exceeded';
        if ((int)$this->cacheGet('msd_ai_gw_rl_global_day_' . $day, 0) >= $q['global_day']) return 'global_cap_exceeded';
        return '';
    }

    private function reserve(string $principal, string $day, float $cost): void
    {
        $ttlDay = $this->ttlDay();
        $this->cacheIncr('msd_ai_gw_calls_' . $day, $ttlDay);
        $pk = $this->principalKey($principal);
        $this->cacheIncr('msd_ai_gw_rl_user_min_admin.image_' . $pk, 60);
        $this->cacheIncr('msd_ai_gw_rl_user_day_admin.image_' . $pk . '_' . $day, $ttlDay);
        $this->cacheIncr('msd_ai_gw_rl_task_day_admin.image_' . $day, $ttlDay);
        $this->cacheIncr('msd_ai_gw_rl_global_day_' . $day, $ttlDay);
        if ($cost > 0) {
            $key = 'msd_ai_gw_budget_' . $day;
            $spent = (float)$this->cacheGet($key, 0.0) + $cost;
            $this->cacheSet($key, round($spent, 6), $ttlDay);
        }
    }

    private function principalKey(string $raw): string
    {
        $s = preg_replace('/[^A-Za-z0-9_.:-]/', '_', $raw);
        return mb_substr((string)$s, 0, 64) ?: 'admin:0';
    }

    private function limitStatus(string $code): string
    {
        if ($code === 'budget_exceeded') return 'budget_exceeded';
        if (in_array($code, ['rate_limited', 'global_cap_exceeded'], true)) return 'rate_limited';
        if ($code === 'quota_exceeded') return 'quota_exceeded';
        return 'rate_limited';
    }

    private function limitMessage(string $code): string
    {
        switch ($code) {
            case 'budget_exceeded': return '今日 AI 预算已达上限，生图暂不可用；请明日再试或使用已有图片';
            case 'global_cap_exceeded': return '今日 AI 调用量已达上限，生图暂不可用；请明日再试或使用已有图片';
            case 'quota_exceeded': return '今日 AI 生图配额已用完；请明日再试或使用已有图片';
            case 'rate_limited': return '生图操作过于频繁，请稍后再试或使用已有图片';
            default: return 'AI 生图暂不可用，请稍后重试或使用已有图片';
        }
    }

    // ================================================================ 审计

    private function auditWriter()
    {
        if ($this->audit !== null) return $this->audit;
        $this->audit = new AiAdminImageAudit();
        return $this->audit;
    }

    private function auditWrite(array $row): void
    {
        try {
            $a = $this->auditWriter();
            if (is_object($a) && method_exists($a, 'write')) $a->write($row);
        } catch (\Throwable $e) {
        }
    }

    private function auditUpdate(string $traceId, array $fields): void
    {
        try {
            $a = $this->auditWriter();
            if (is_object($a) && method_exists($a, 'update')) $a->update($traceId, $fields);
        } catch (\Throwable $e) {
        }
    }

    // ================================================================ 状态缓存 / 转存 / provider

    private function cacheGet(string $key, $default = null)
    {
        try {
            $c = $this->getCache();
            if ($c && method_exists($c, 'get')) {
                $v = $c->get($key);
                return $v === null ? $default : $v;
            }
        } catch (\Throwable $e) {
        }
        return $default;
    }

    private function cacheSet(string $key, $value, int $ttl): bool
    {
        try {
            $c = $this->getCache();
            if ($c && method_exists($c, 'set')) return (bool)$c->set($key, $value, $ttl);
        } catch (\Throwable $e) {
        }
        return false;
    }

    private function cacheIncr(string $key, int $ttl): int
    {
        try {
            $c = $this->getCache();
            if (!$c) return 0;
            if (method_exists($c, 'incr')) return (int)$c->incr($key, $ttl);
            if (method_exists($c, 'get') && method_exists($c, 'set')) {
                $v = (int)$c->get($key) + 1;
                $c->set($key, $v, $ttl);
                return $v;
            }
        } catch (\Throwable $e) {
        }
        return 0;
    }

    private function getCache()
    {
        if ($this->cache === null) $this->cache = new AiAdminImageThinkCache();
        return $this->cache;
    }

    private function makeAi()
    {
        if (is_callable($this->aiFactory)) return ($this->aiFactory)();
        return app()->make(MeishidaAiService::class);
    }

    /** DashScope 临时 URL 转存本站（镜像 PortalProductController::persistAiImage）；失败回退原 URL */
    private function persistUrl(string $url): string
    {
        if ($url === '') return '';
        try {
            if (is_callable($this->persist)) return (string)($this->persist)($url);
        } catch (\Throwable $e) {
            // fallthrough to default
        }
        return $this->defaultPersist($url);
    }

    private function defaultPersist(string $url): string
    {
        try {
            if (strpos($url, 'https://mer.simadongpin.com/uploads/product_ai/') === 0) return $url;
            $bin = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 20]]));
            if ($bin === false || strlen($bin) < 1024) return $url;
            $rel = 'uploads/product_ai/' . date('Ym') . '/' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.png';
            $dir = root_path() . 'public/' . dirname($rel);
            if (!is_dir($dir)) @mkdir($dir, 0775, true);
            $abs = root_path() . 'public/' . $rel;
            if (@file_put_contents($abs, $bin) === false) return $url;
            return 'https://mer.simadongpin.com/' . $rel;
        } catch (\Throwable $e) {
            return $url;
        }
    }

    private function failResponse(string $reason, string $message, string $trace, array $req, float $costEst): array
    {
        return [
            'task_id' => '',
            'trace_id' => $trace,
            'status' => 'failed',
            'image_url' => '',
            'image_urls' => [],
            'candidates' => [],
            'request_count' => $req['count'] ?? 0,
            'remote_count' => 0,
            'failed_count' => $req['count'] ?? 0,
            'cost_est_cny' => $costEst,
            'cost_note' => self::COST_NOTE,
            'ai_generated' => true,
            'ai_label' => self::AI_LABEL,
            'disclaimer' => self::DISCLAIMER,
            'compliance_notes' => self::COMPLIANCE_NOTES,
            'reference_image' => $req['reference_image'] ?? '',
            'reference_used' => false,
            'reference_note' => '',
            'degraded' => true,
            'degraded_reason' => $reason,
            'message' => $message,
        ];
    }
}

/**
 * 生图状态/限流/预算缓存适配（think\facade\Cache；与网关 GatewayThinkCache 同语义，独立定义避免跨文件类加载问题）。
 * 运行于 ThinkPHP 环境；失败 fail-open 返回默认值，不阻断业务。
 */
class AiAdminImageThinkCache
{
    public function get(string $key, $default = null)
    {
        try {
            $v = \think\facade\Cache::get($key);
            return $v === null ? $default : $v;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    public function set(string $key, $value, int $ttl = 0): bool
    {
        try {
            return (bool)\think\facade\Cache::set($key, $value, $ttl);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function delete(string $key): bool
    {
        try {
            \think\facade\Cache::delete($key);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function incr(string $key, int $ttl): int
    {
        try {
            $v = (int)\think\facade\Cache::get($key, 0) + 1;
            \think\facade\Cache::set($key, $v, $ttl);
            return $v;
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
