<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台商品写操作（W1）：审核通过/驳回、批量审核、上下架
// +----------------------------------------------------------------------
// | 口径：与旧 /sys/meishida/product/audit/*、/sys/meishida/product/manage/shelf
// |      完全同源（复用 ProductAuditGuardService / ProductPublishGuardService /
// |      ProductManageService::shelf / SpuRepository / QualityScoreService / 通知链），
// |      不另造审核规则，避免新旧端判定不一致。
// | 铁律：
// |   1) 只有 pending（audit_status=1）可通过/驳回；
// |   2) 驳回必须填原因；批量单次 ≤10 条；
// |   3) 每条写操作写统一审计 eb_msd_operation_log（operator/before/after/result）；
// |      成功路径审计与业务同事务：审计失败 → 回滚（must=true）；
// |   4) 批量逐条独立事务，一条失败不影响其它条，失败项也留审计（result=0）；
// |   5) 幂等由 V6WriteSupport::run 统一处理（同请求重放不产生第二次副作用）。
// |   6) M1 双轨（2026-12-19）：在售商品改资料不落主表，只落 ext.pending_payload；
// |      通过 → apply 新值（上下架保持原样）；驳回 → discard 新值，商品仍在售（audit_status=2）。
// |      无 pending（首次上架）→ 沿用原「通过即上架 / 驳回即下架」口径。
// +----------------------------------------------------------------------

namespace app\common\services\v6write;

use app\common\repositories\meishida\MerchantNoticeRepository;
use app\common\repositories\store\product\SpuRepository;
use app\common\services\meishida\NoticeDispatchService;
use app\common\services\meishida\ProductAuditGuardService;
use app\common\services\meishida\ProductAuditOperatorService;
use app\common\services\meishida\ProductManageService;
use app\common\services\meishida\ProductMaterialPendingService;
use app\common\services\meishida\QualityScoreService;
use app\common\services\v6\V6ProductPrecheckService;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use think\exception\ValidateException;

class V6ProductWriteService
{
    const AUDIT_DRAFT = 0;
    const AUDIT_PENDING = 1;
    const AUDIT_REJECTED = 2;
    const AUDIT_APPROVED = 3;

    const AUDIT_STATUS_TEXT = [
        self::AUDIT_DRAFT => '草稿',
        self::AUDIT_PENDING => '待审核',
        self::AUDIT_REJECTED => '已驳回',
        self::AUDIT_APPROVED => '已通过',
    ];

    /** 批量上限（老板口径：单次 ≤10 条；旧端 50，V6 收窄） */
    /** 批量审核单次上限（2026-12-27：前端可按 10/20/30 自选分批；服务端封顶 50） */
    const BATCH_LIMIT = 50;

    // ==================================================================
    // 单条审核
    // ==================================================================

    /**
     * @param array $params ['product_id','decision'=>'approve'|'reject','reason','confirm_below_cost']
     * @param array $admin  eb_system_admin 行
     * @param int   $adminId
     * @return array
     */
    public function decide(array $params, array $admin, int $adminId): array
    {
        $time = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $pid = (int)($params['product_id'] ?? 0);
        $decision = (string)($params['decision'] ?? '');
        $reason = trim((string)($params['reason'] ?? ''));
        $confirm = (int)($params['confirm_below_cost'] ?? 0) === 1;

        if ($pid <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'decision 只能是 approve 或 reject', ['field' => 'decision']);
        }
        if ($decision === 'reject' && $reason === '') {
            throw new V6WriteException(400, 'PARAM_INVALID', '驳回必须填写原因', ['field' => 'reason']);
        }
        if (V6WriteSupport::cut($reason, 255) !== $reason) {
            $reason = V6WriteSupport::cut($reason, 255);
        }

        $res = $this->decideOne($pid, $decision, $reason, $adminId, $confirm, $operator, $time, true);
        // 2026-12-21：操作人回传补姓名/角色文案（前端可直接提示「已由 张三（平台运营）审核通过」）
        $opSnap = ProductAuditOperatorService::snapshot($adminId);
        $res['operator'] = [
            'admin_id' => $adminId,
            'account' => $operator['account'],
            'name' => $opSnap['name'],
            'role_text' => $opSnap['role_text'],
        ];
        return $res;
    }

    /**
     * 核心审核动作（与旧 admin/meishida/Product::applyDecision 同口径）。
     * @param bool $mustAudit 成功路径是否要求审计必写（单条=true；批量=true，失败则回滚该条）
     */
    private function decideOne(
        int $pid,
        string $decision,
        string $reason,
        int $adminId,
        bool $confirmBelowCost,
        array $operator,
        array $reqMeta,
        bool $mustAudit
    ): array {
        $now = V6WriteSupport::now();
        // 2026-12-21：审核人快照（平台超管/运营）。随 audit_status/audit_time 同事务落库，
        //   批量审核 10 条共用同一快照（ProductAuditOperatorService 内部有单请求缓存）。
        $auditOp = ProductAuditOperatorService::snapshot($adminId);
        $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
        if (!$p) {
            throw new V6WriteException(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $pid]);
        }
        $ext = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
        $before = [
            'audit_status' => (int)($ext['audit_status'] ?? -1),
            'is_show' => (int)($p['is_show'] ?? 0),
            'status' => (int)($p['status'] ?? 0),
            'reject_reason' => (string)($ext['reject_reason'] ?? ''),
        ];

        // 前置闸门（fail-closed；文案与旧端一致）
        if ($decision === 'approve') {
            try {
                ProductAuditGuardService::assertApprovable($pid, $p, $ext, $confirmBelowCost, $adminId);
            } catch (ValidateException $e) {
                throw new V6WriteException(409, 'AUDIT_BLOCKED', $e->getMessage(), [
                    'product_id' => $pid,
                    'decision' => 'approve',
                ]);
            }
        } else {
            try {
                ProductAuditGuardService::assertRejectable($ext);
            } catch (ValidateException $e) {
                throw new V6WriteException(409, 'AUDIT_BLOCKED', $e->getMessage(), [
                    'product_id' => $pid,
                    'decision' => 'reject',
                ]);
            }
        }

        $tx = Db::transaction(function () use ($pid, $decision, $reason, $adminId, $confirmBelowCost, $now, $operator, $reqMeta, $p, $ext, $before, $mustAudit, $auditOp) {
            // M1 双轨：待审区非空 = 「在售商品资料变更的复审」，与「首次上架审核」分流
            $reauditPending = ProductMaterialPendingService::load($pid);
            $isReaudit = !empty($reauditPending);
            $appliedPending = [];
            if ($decision === 'approve') {
                if ($isReaudit) {
                    // 复审通过：待审新值一次性生效；**不动上下架**（在售仍 1、已下架仍 0）
                    // 2026-12-20 P0：待审区含供货价（cost/sku_cost）时，这里一并落主表与 SKU（分润基数换新）
                    $appliedPending = ProductMaterialPendingService::apply($pid);
                } else {
                    Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->update([
                        'is_show' => 1, 'status' => 1, 'mer_status' => 1, 'is_used' => 1,
                    ]);
                }
                Db::name('meishida_product_ext')->where('product_id', $pid)->update(array_merge([
                    'audit_status' => self::AUDIT_APPROVED, 'audit_time' => $now, 'reject_reason' => '',
                    'update_time' => $now,
                ], $auditOp['columns']));
            } else {
                if ($isReaudit) {
                    // 复审驳回：丢弃待审新值，**商品仍在售**（is_show/status 不动），只记驳回原因
                    ProductMaterialPendingService::discard($pid);
                } else {
                    Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->update(['is_show' => 0]);
                }
                Db::name('meishida_product_ext')->where('product_id', $pid)->update(array_merge([
                    'audit_status' => self::AUDIT_REJECTED, 'audit_time' => $now, 'reject_reason' => $reason,
                    'update_time' => $now,
                ], $auditOp['columns']));
            }

            // 旧链同款业务日志（meishida_sima_log）；失败不阻断（与旧链一致）
            try {
                Db::name('meishida_sima_log')->insert([
                    'uid' => $adminId, 'role' => 'admin',
                    'action' => 'product_review_' . ($decision === 'approve' ? 'approve' : 'reject'),
                    'product_id' => $pid,
                    'payload' => json_encode([
                        'reason' => $reason,
                        'source' => 'v6',
                        'confirm_below_cost' => $confirmBelowCost,
                    ], JSON_UNESCAPED_UNICODE),
                    'create_time' => $now,
                ]);
            } catch (\Throwable $e) {
            }

            $after = [
                'audit_status' => $decision === 'approve' ? self::AUDIT_APPROVED : self::AUDIT_REJECTED,
                'audit_admin_id' => (int)$auditOp['admin_id'],
                'audit_admin_name' => (string)$auditOp['name'],
                'is_show' => $isReaudit ? (int)($p['is_show'] ?? 0) : ($decision === 'approve' ? 1 : 0),
                'status' => $decision === 'approve' ? 1 : (int)($p['status'] ?? 0),
                'reject_reason' => $decision === 'approve' ? '' : $reason,
                'reaudit_pending' => $isReaudit ? 1 : 0,
                'applied_pending' => array_keys($appliedPending),
            ];

            // 统一审计（成功路径 must=true → 写不进去即回滚本商品）
            V6WriteSupport::audit(
                $decision === 'approve' ? 'product.audit.approve' : 'product.audit.reject',
                [
                    'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)($p['bar_code'] ?? '')],
                    'before' => $before,
                    'after' => $after,
                    'merchant_id' => (int)($p['mer_id'] ?? 0),
                    'remark' => ($decision === 'approve' ? '商品审核通过' : '商品审核驳回') . '（' . V6WriteSupport::cut((string)$p['store_name'], 40) . '）'
                        . ($decision === 'reject' ? '：' . $reason : ''),
                ],
                array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                [],
                $mustAudit
            );

            return ['after' => $after, 'is_reaudit' => $isReaudit];
        });

        // 提交后副作用（失败只记日志、不回滚已提交的审核结果；与旧链一致）
        if ($decision === 'approve') {
            try {
                app()->make(QualityScoreService::class)->recalc($pid);
            } catch (\Throwable $e) {
                Log::warning('v6 product approve quality recalc fail pid=' . $pid . ': ' . $e->getMessage());
            }
            try {
                app()->make(SpuRepository::class)->changeStatus($pid, 0);
            } catch (\Throwable $e) {
                Log::error('v6 product approve spu sync failed pid=' . $pid . ' ' . $e->getMessage());
            }
            try {
                Cache::tag('get_product')->clear();
                cache('_get_content_' . $pid, null);
            } catch (\Throwable $e) {
            }
        } else {
            try {
                app()->make(SpuRepository::class)->changeStatus($pid, 0);
            } catch (\Throwable $e) {
                Log::error('v6 product reject spu sync failed pid=' . $pid . ' ' . $e->getMessage());
            }
        }

        $this->notifyMerchant($p, $decision, $reason, $now, $adminId, (bool)($tx['is_reaudit'] ?? false));

        return [
            'product_id' => $pid,
            'decision' => $decision,
            'audit_status' => (int)$tx['after']['audit_status'],
            'audit_status_text' => self::AUDIT_STATUS_TEXT[(int)$tx['after']['audit_status']] ?? '',
            'is_show' => (int)$tx['after']['is_show'],
            'status' => (int)$tx['after']['status'],
            'reject_reason' => $decision === 'reject' ? $reason : null,
            'audit_time' => $now,
            // 2026-12-21：审核人回传给前端（列表/详情/操作成功提示均可直接用；历史数据为 null）
            'audit_admin_id' => (int)$auditOp['admin_id'],
            'audit_admin_name' => (string)$auditOp['name'],
            'audit_role_text' => (string)$auditOp['role_text'],
            'confirm_below_cost' => $confirmBelowCost ? 1 : 0,
            'reaudit_pending' => (int)($tx['after']['reaudit_pending'] ?? 0),
            'before' => $before,
        ];
    }

    /** 通知商户（2026-12-21：新事件 product.audit.* 含审核人 → 旧事件 → 站内信兜底） */
    private function notifyMerchant(array $p, string $decision, string $reason, string $now, int $adminId, bool $reaudit = false): void
    {
        // 新事件（正文含「审核人：姓名（角色）· 时间」）优先；未注册/停用/总开关关时自动回退旧事件；
        // 任一链路被 v2 接管即不再直写站内信（避免重复通知）。
        $v2Handled = ProductAuditOperatorService::notifyResult($p, $decision, $reason, $now, $adminId, $reaudit);
        if ($v2Handled) {
            return;
        }
        try {
            $uids = Db::name('meishida_merchant_staff')
                ->where('mer_id', (int)$p['mer_id'])->where('is_del', 0)->where('role', 1)->column('uid');
            if (!$uids) {
                return;
            }
            $notice = app()->make(MerchantNoticeRepository::class);
            $name = (string)$p['store_name'];
            // 兜底站内信与事件模板正文同口径：末尾补审核人（v2 全关时才走到这里）
            $opSuffix = ProductAuditOperatorService::operatorSuffix($adminId, $now);
            if ($decision === 'approve') {
                if ($reaudit) {
                    $title = '资料变更审核通过';
                    $content = '《' . $name . '》的资料变更已通过平台审核，新信息已生效；商品始终在售，未受审核影响。' . $opSuffix;
                } else {
                    $title = '商品审核通过';
                    $content = '《' . $name . '》已通过平台审核并上架，可正常展示与交易。' . $opSuffix;
                }
            } else {
                if ($reaudit) {
                    $title = '资料变更被驳回';
                    $content = '《' . $name . '》的资料变更未通过审核：' . $reason . '。商品仍在售，对外展示的仍是原资料。' . $opSuffix;
                } else {
                    $title = '商品审核被驳回';
                    $content = '《' . $name . '》未通过审核：' . $reason . '。请修改后重新提交审核。' . $opSuffix;
                }
            }
            $link = '/pages/meishida-merchant/merchant-product-edit?id=' . (int)$p['product_id'];
            foreach ($uids as $uid) {
                $notice->push((int)$uid, (int)$p['mer_id'], 'product', $title, $content, $link);
            }
        } catch (\Throwable $e) {
            Log::error('v6 product review notice failed pid=' . (int)$p['product_id'] . ' ' . $e->getMessage());
        }
    }

    // ==================================================================
    // 批量审核（≤10；逐条独立事务；逐条留痕）
    // ==================================================================

    /**
     * @param array $params ['ids'=>[],'decision'=>'approve'|'reject','reason']
     */
    public function decideBatch(array $params, array $admin, int $adminId): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $rawIds = $params['ids'] ?? [];
        if (!is_array($rawIds)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'ids 必须是数组', ['field' => 'ids']);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds), static function ($v) {
            return $v > 0;
        })));
        if (!$ids) {
            throw new V6WriteException(400, 'PARAM_INVALID', '请选择要审核的商品', ['field' => 'ids']);
        }
        if (count($ids) > self::BATCH_LIMIT) {
            throw new V6WriteException(400, 'BATCH_TOO_LARGE', '单次最多批量审核 ' . self::BATCH_LIMIT . ' 条', [
                'field' => 'ids', 'limit' => self::BATCH_LIMIT, 'count' => count($ids),
            ]);
        }
        $decision = (string)($params['decision'] ?? '');
        $reason = trim((string)($params['reason'] ?? ''));
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'decision 只能是 approve 或 reject', ['field' => 'decision']);
        }
        if ($decision === 'reject' && $reason === '') {
            throw new V6WriteException(400, 'PARAM_INVALID', '驳回必须填写原因', ['field' => 'reason']);
        }
        $reason = V6WriteSupport::cut($reason, 255);

        // 2026-12-21 P0-3：批量前预检（dry_run=1）——只读返回「这批里哪些能过 / 哪些不能过及原因」，
        //   **不写任何库**：不落幂等账本、不落操作审计、不写 meishida_sima_log、不改 audit_status。
        //   口径与 decideOne 的通过前置校验同源（V6ProductPrecheckService）；真正提交仍逐条过闸门。
        if (!empty($params['dry_run'])) {
            return $this->decideBatchDryRun($ids, $decision, $reason);
        }

        $success = [];
        $failed = [];
        $results = [];
        foreach ($ids as $id) {
            try {
                $one = $this->decideOne($id, $decision, $reason, $adminId, false, $operator, $reqMeta, true);
                $success[] = $id;
                $results[] = ['product_id' => $id, 'ok' => true, 'code' => 'OK', 'message' => '已' . ($decision === 'approve' ? '通过' : '驳回'), 'data' => $one];
            } catch (V6WriteException $e) {
                $failed[] = ['product_id' => $id, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
                $results[] = ['product_id' => $id, 'ok' => false, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
                // 失败项也留审计（result=0；目标可定位、原因可读）
                V6WriteSupport::auditFail(
                    $decision === 'approve' ? 'product.audit.approve' : 'product.audit.reject',
                    [
                        'target' => ['type' => 'product', 'id' => $id, 'sn' => ''],
                        'before' => [],
                        'after' => [],
                        'merchant_id' => 0,
                        'remark' => '批量审核失败：' . $e->getMessage(),
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform', 'err_msg' => $e->getMessage()])
                );
            } catch (\Throwable $e) {
                $failed[] = ['product_id' => $id, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
                $results[] = ['product_id' => $id, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
                try {
                    Log::error('v6 batch decide item fail pid=' . $id . ': ' . $e->getMessage());
                } catch (\Throwable $ignore) {
                }
            }
        }

        // 批次汇总审计 + 旧链汇总日志（best-effort；逐条审计已各自落库）
        $summary = [
            'total' => count($ids),
            'success_count' => count($success),
            'failed_count' => count($failed),
        ];
        V6WriteSupport::audit(
            'product.audit.batch',
            [
                'target' => ['type' => 'product_batch', 'id' => 0, 'sn' => ''],
                'before' => ['total' => count($ids)],
                'after' => $summary,
                'merchant_id' => 0,
                'remark' => '批量' . ($decision === 'approve' ? '通过' : '驳回') . ' ' . count($ids) . ' 条：成功 ' . count($success) . '，失败 ' . count($failed),
            ],
            array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
            ['domain' => 'product', 'module' => 'product', 'action' => 'audit.batch'],
            false
        );
        try {
            Db::name('meishida_sima_log')->insert([
                'uid' => $adminId, 'role' => 'admin', 'action' => 'product_review_batch',
                'product_id' => 0,
                'payload' => json_encode([
                    'decision' => $decision,
                    'success' => $success,
                    'failed' => $failed,
                    'source' => 'v6',
                ], JSON_UNESCAPED_UNICODE),
                'create_time' => V6WriteSupport::now(),
            ]);
        } catch (\Throwable $e) {
        }

        return [
            'total' => count($ids),
            'decision' => $decision,
            'success' => $success,
            'failed' => $failed,
            'results' => $results,
            'success_count' => count($success),
            'failed_count' => count($failed),
            'limit' => self::BATCH_LIMIT,
        ];
    }

    /**
     * 批量预检（只读，0 写库）。
     *
     * 返回：
     *   {dry_run:1, decision, total, ok[], blocked[], confirm[], summary{...}, limit}
     *   · approve：ok = 可过（单条/批量都不会 409）；confirm = 负毛利需逐件确认（批量不带 confirm_below_cost → 批量必失败）；
     *              blocked = 不可过（含非待审/商品不存在/售价≤0/无主图/无可见规格/缺1件档/缺成本）
     *   · reject ：ok = 可以驳回（只要求待审）；blocked = 非待审/商品不存在，驳回必失败
     *
     * @param int[] $ids
     */
    private function decideBatchDryRun(array $ids, string $decision, string $reason): array
    {
        // 一次批量预取（商品/扩展/SKU/档位价 各 1 次 whereIn；50 件 ≤ 4 次查询，无 N+1）
        try {
            $checks = V6ProductPrecheckService::batch($ids);
        } catch (\Throwable $e) {
            throw new V6WriteException(500, 'PRECHECK_FAILED', '预检失败，请稍后重试或直接提交审核', ['action' => 'dry_run']);
        }

        $ok = [];
        $blocked = [];
        $confirm = [];
        foreach ($ids as $id) {
            $ck = $checks[$id] ?? null;
            if ($ck === null) {
                // 预检缺项（不应发生）→ 安全侧按「不可过」返回，绝不误报可过
                $blocked[] = [
                    'id' => (int)$id,
                    'product_id' => (int)$id,
                    'approve_state' => V6ProductPrecheckService::STATE_REJECT,
                    'message' => '预检结果缺失，请刷新后重试（不可视为可通过）',
                    'blocker_text' => '预检缺失',
                    'blockers' => [],
                ];
                continue;
            }
            $state = (string)$ck['approve_state'];

            if ($decision === 'reject') {
                // 驳回闸门 = assertRejectable（只要求待审）；非待审/商品不存在才驳回失败
                $statusBlocked = false;
                foreach ((array)$ck['blockers'] as $b) {
                    if (in_array((string)($b['code'] ?? ''), ['status', 'not_found'], true)) {
                        $statusBlocked = true;
                        break;
                    }
                }
                if (!$statusBlocked) {
                    $ok[] = [
                        'id' => (int)$id,
                        'product_id' => (int)$id,
                        'approve_state' => $state,
                        'approve_state_text' => (string)$ck['approve_state_text'],
                    ];
                } else {
                    $blocked[] = [
                        'id' => (int)$id,
                        'product_id' => (int)$id,
                        'approve_state' => $state,
                        'message' => $this->blockerSentence($ck),
                        'blocker_text' => (string)$ck['blocker_text'],
                        'blockers' => (array)$ck['blockers'],
                    ];
                }
                continue;
            }

            if ($state === V6ProductPrecheckService::STATE_APPROVABLE) {
                $ok[] = [
                    'id' => (int)$id,
                    'product_id' => (int)$id,
                    'approve_state' => $state,
                    'approve_state_text' => (string)$ck['approve_state_text'],
                ];
            } elseif ($state === V6ProductPrecheckService::STATE_CONFIRM) {
                $confirm[] = [
                    'id' => (int)$id,
                    'product_id' => (int)$id,
                    'approve_state' => $state,
                    'approve_state_text' => (string)$ck['approve_state_text'],
                    'message' => '负毛利：需逐件打开详情确认「已知晓负毛利」后通过并留痕，不参与批量通过',
                    'blocker_text' => (string)$ck['blocker_text'],
                    'blockers' => [],
                ];
            } else {
                $blocked[] = [
                    'id' => (int)$id,
                    'product_id' => (int)$id,
                    'approve_state' => $state,
                    'approve_state_text' => (string)$ck['approve_state_text'],
                    'message' => $this->blockerSentence($ck),
                    'blocker_text' => (string)$ck['blocker_text'],
                    'blockers' => (array)$ck['blockers'],
                ];
            }
        }

        return [
            'dry_run' => 1,
            'decision' => $decision,
            'total' => count($ids),
            'ok' => $ok,
            'blocked' => $blocked,
            'confirm' => $confirm,
            // summary 同时给新旧两套键：ok/blocked/confirm（dry_run 语义）+ approvable/reject（三态语义）
            'summary' => [
                'total' => count($ids),
                'ok' => count($ok),
                'blocked' => count($blocked),
                'confirm' => count($confirm),
                'approvable' => count($ok),
                'reject' => count($blocked),
            ],
            'limit' => self::BATCH_LIMIT,
        ];
    }

    /**
     * 阻断话术：与旧版 dry_run 弹窗同构 —— 「阻断项简称：闸门原文；闸门原文」
     */
    private function blockerSentence(array $ck): string
    {
        $labels = [];
        $texts = [];
        foreach ((array)($ck['blockers'] ?? []) as $b) {
            $lb = trim((string)($b['label'] ?? ''));
            if ($lb !== '' && !in_array($lb, $labels, true)) {
                $labels[] = $lb;
            }
            $m = trim((string)($b['message'] ?? ''));
            if ($m !== '' && !in_array($m, $texts, true)) {
                $texts[] = $m;
            }
        }
        return ($labels ? implode('、', $labels) . '：' : '') . implode('；', $texts);
    }

    // ==================================================================
    // 上/下架（走旧链 ProductManageService::shelf，同口径）
    // ==================================================================

    /**
     * @param array $params ['product_id','is_show'=>0|1,'reason']
     */
    public function shelf(array $params, array $admin, int $adminId): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $pid = (int)($params['product_id'] ?? 0);
        $isShowRaw = $params['is_show'] ?? null;
        $reason = trim((string)($params['reason'] ?? ''));

        if ($pid <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }
        if (!is_scalar($isShowRaw) || !in_array((string)$isShowRaw, ['0', '1'], true)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'is_show 只能是 0（下架）或 1（上架）', ['field' => 'is_show']);
        }
        $isShow = (int)$isShowRaw;
        $reason = V6WriteSupport::cut($reason, 255);

        $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
        if (!$p) {
            throw new V6WriteException(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $pid]);
        }
        $extBefore = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
        $before = [
            'is_show' => (int)($p['is_show'] ?? 0),
            'status' => (int)($p['status'] ?? 0),
            'audit_status' => (int)($extBefore['audit_status'] ?? -1),
        ];

        /** @var ProductManageService $svc */
        $svc = app()->make(ProductManageService::class);
        try {
            $res = Db::transaction(function () use ($svc, $params, $adminId, $pid, $isShow, $before, $operator, $reqMeta, $reason) {
                $r = $svc->shelf($params, $adminId);
                $fresh = Db::name('store_product')->where('product_id', $pid)->find() ?: [];
                $freshExt = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
                $after = [
                    'is_show' => (int)($fresh['is_show'] ?? 0),
                    'status' => (int)($fresh['status'] ?? 0),
                    'audit_status' => (int)($freshExt['audit_status'] ?? -1),
                ];
                V6WriteSupport::audit(
                    $isShow === 1 ? 'product.shelf.on' : 'product.shelf.off',
                    [
                        'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)($fresh['bar_code'] ?? '')],
                        'before' => $before,
                        'after' => $after,
                        'merchant_id' => (int)($fresh['mer_id'] ?? 0),
                        'remark' => ($isShow === 1 ? '商品上架' : '商品下架')
                            . (empty($r['data']['changed']) ? '（未变更，幂等）' : '')
                            . ($isShow === 0 && $reason !== '' ? '：' . $reason : ''),
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                    [],
                    true
                );
                return ['res' => $r, 'after' => $after];
            });
        } catch (ValidateException $e) {
            $msg = (string)$e->getMessage();
            $code = ($msg === '参数错误' || strpos($msg, '参数') === 0) ? 'PARAM_INVALID' : 'PRODUCT_STATE_INVALID';
            throw new V6WriteException($code === 'PARAM_INVALID' ? 400 : 409, $code, $msg, ['product_id' => $pid, 'is_show' => $isShow]);
        }

        $data = (array)($res['res']['data'] ?? []);
        $data['message'] = (string)($res['res']['message'] ?? '');
        $data['before'] = $before;
        $data['after'] = $res['after'];
        $data['operator'] = ['admin_id' => $adminId, 'account' => $operator['account']];
        return $data;
    }
}
