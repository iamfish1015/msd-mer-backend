<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「商户入驻审核」BFF（C 域 w2-be-cert）
// |   GET  /v6/api/merchant/apply/list    入驻申请列表（待审/需补件/已通过/已驳回）
// |   GET  /v6/api/merchant/apply/detail  入驻申请详情（执照 OCR/一致性 hard_fail/补件/编辑记录）
// |   POST /v6/api/merchant/apply/decide  通过 / 驳回 / 退回补件（一致性硬闸门 + 幂等 + 审计）
// +----------------------------------------------------------------------
// | 复用（只读，不改老 /admin 链路）：
// |   BetaApplyAdminRepository   列表/详情/通过/驳回/退回补件（含 eb_meishida_beta_apply_audit
// |                              与 eb_meishida_join_apply_log 双写、站内通知）
// |   LicenseConsistencyService  执照 OCR ↔ 填报一致性（hard_fail 硬闸门 + gateApprove）
// |   OperationLogRepository     msd_operation_log 操作日志（operator/before-after/结果）
// | 表：eb_meishida_beta_apply / eb_meishida_beta_apply_audit /
// |     eb_meishida_join_apply_log / eb_meishida_join_edit_log
// | 纪律：
// |   1) 通过 = 必须先过一致性硬闸门（hard_fail 非空一律拒绝；OCR 未核对需 license_checked=1；
// |      公司名/信用代码必填）；复用老链路同一 gateApprove，不另写一套判定
// |   2) 驳回/退回补件原因必填 ≥4 字（商户端可见）
// |   3) 写操作幂等：request_id（或自动指纹）命中 300s 内同结果 → 直接回放，不重复开商户
// |   4) 审计：老链路 audit 表 + join 时间线 + msd_operation_log 三处留痕
// |   5) 缺数据 null + degraded[]；手机号/微信一律脱敏
// |   6) 不返回商户初始密码（repo 会生成，但 V6 不下发，避免凭据外泄）
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\BetaApplyAdminRepository;
use app\common\repositories\meishida\OperationLogRepository;
use app\common\services\meishida\LicenseConsistencyService;
use app\common\services\meishida\TestDataIsolationService;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;

class V6MerchantApplyService
{
    /** 状态口径（与老受理台完全一致：0 待审核 / 1 跟进中 / 2 已通过 / 3 需补件 / 4 已驳回） */
    public const STATUS_MAP = BetaApplyAdminRepository::STATUS_MAP;
    public const STATUS_PENDING = BetaApplyAdminRepository::STATUS_PENDING;

    /** 前端状态 Tab → 状态值（“需补件”= 3，与老后台一致；口径待老板确认） */
    public const TAB_STATUS = [
        'pending' => [0, 1],   // 待审（含跟进中）
        'returned' => [3],     // 需补件
        'approved' => [2],     // 已通过
        'rejected' => [4],     // 已驳回
        'all' => [],
    ];

    /** 决策动作白名单 → 规范动作 */
    public const ACTIONS = [
        'approve' => 'approve',
        'pass' => 'approve',
        'reject' => 'reject',
        'refuse' => 'reject',
        'sendback' => 'sendback',
        'send_back' => 'sendback',
        'return' => 'sendback',
    ];

    /** 幂等窗口（秒） */
    public const IDEMPOTENT_TTL = 300;

    private const SORT_WHITELIST = ['id', 'submit_time', 'create_time', 'quality_score', 'status'];

    public function caliber(): array
    {
        return [
            'status' => '0 待审核 / 1 跟进中 / 2 已通过 / 3 需补件 / 4 已驳回（与老受理台 eb_meishida_beta_apply.status 同源）',
            'pending' => '待审 Tab = status ∈ [0,1]（含跟进中）',
            'returned' => '需补件 Tab = status=3',
            'approved' => '已通过 = status=2',
            'rejected' => '已驳回 = status=4',
            'wait_hours' => '等待时长 = now - COALESCE(submit_time, create_time)，SLA 默认 24h',
            'ai_consistency' => '列表页 AI 一致性结论只读 profile_json.license_ocr（不触发 OCR）；详情页触发 LicenseConsistencyService::evaluate（24h 缓存）',
            'approve_gate' => '通过硬闸门复用 LicenseConsistencyService::gateApprove：hard_fail 非空拒绝；OCR 未核对需 license_checked=1；公司名/信用代码必填；超管 override 默认关闭',
            'test_data' => '默认排除测试入驻申请（26/29）与 is_del=1 行',
            'password' => '不返回商户初始密码；如需重置请走商户端「重置密码」',
        ];
    }

    // ==================================================================
    // 列表
    // ==================================================================

    /**
     * @param array $params page/pageSize/tab/status/keyword/grade/region/stage/start_time/end_time/overdue/sla_hours/sort
     * @return array{data:array,degraded:array}
     */
    public function listApplies(array $params): array
    {
        [$page, $pageSize] = $params['page'];
        $degraded = [];
        $slaHours = $this->normalizeSla((int)($params['sla_hours'] ?? 0));

        $q = $this->baseQuery($params);
        $total = (int)(clone $q)->count();

        [$sort, $dir] = $params['sort'];
        if ($sort === 'status') {
            $order = 'status asc,id desc';
        } else {
            $order = $sort . ' ' . $dir;
        }
        $rows = $q->field('id,mer_name,contact_name,phone,uid,mer_type,category,city,brand,quality_grade,'
                . 'quality_score,completeness,ai_review_status,status,apply_stage,return_stage,return_reason,'
                . 'reject_reason,resubmit_count,site_count,submit_time,create_time,review_time,mer_id,profile_json')
            ->order($order)
            ->page(max(1, $page), max(1, $pageSize))
            ->select()->toArray();

        $list = [];
        foreach ($rows as $row) {
            $item = $this->formatListRow($row, $slaHours);
            if ($item['ai_consistency'] === null) {
                $degraded[] = 'apply.ai_consistency';
            }
            $list[] = $item;
        }

        $tabCounts = $this->tabCounts();
        if ($tabCounts === null) $degraded[] = 'apply.tab_counts';

        return [
            'data' => V6Support::pageEnvelope($list, $total, $page, $pageSize, [
                'tab' => (string)($params['tab'] ?? 'all'),
                'tab_counts' => $tabCounts,
                'status_map' => self::STATUS_MAP,
                'sla_hours' => $slaHours,
                'caliber' => $this->caliber(),
            ]),
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    // ==================================================================
    // 详情
    // ==================================================================

    /**
     * @param array $admin 当前平台管理员（含 level）
     * @return array{not_found?:bool,data?:array,degraded:array}
     */
    public function detail(int $applyId, array $admin): array
    {
        $degraded = [];
        /** @var BetaApplyAdminRepository $repo */
        $repo = app()->make(BetaApplyAdminRepository::class);
        try {
            $d = $repo->detail($applyId);
        } catch (ValidateException $e) {
            return ['not_found' => true, 'degraded' => []];
        } catch (\Throwable $e) {
            return ['not_found' => true, 'degraded' => []];
        }

        // ---- 执照 OCR / 一致性（detail 即触发；24h 缓存；失败降级不阻断详情）
        $licenseCheck = null;
        try {
            $eval = app()->make(LicenseConsistencyService::class)->evaluate($d);
            $licenseCheck = [
                'ocr_ok' => (bool)($eval['ocr_ok'] ?? false),
                'license_checked' => (bool)($eval['license_checked'] ?? false),
                'ocr_cached' => (bool)($eval['ocr_cached'] ?? false),
                'hard_fail' => (array)($eval['hard_fail'] ?? []),
                'hard_fail_count' => count((array)($eval['hard_fail'] ?? [])),
                'consistency' => (array)($eval['consistency'] ?? []),
                'license_ocr' => $eval['license_ocr'] ?? null,
                'company_name' => (string)($eval['company_name'] ?? ''),
                'credit_code' => (string)($eval['credit_code'] ?? ''),
                'evaluated_at' => (string)($eval['evaluated_at'] ?? ''),
                'ocr_error' => (string)($eval['license_ocr']['error'] ?? ''),
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'apply.license_check';
        }

        // ---- 通过闸门预判（只读；告诉前端这批资料能否通过、缺什么）
        $gatePreview = null;
        if ($licenseCheck !== null) {
            try {
                $gate = app()->make(LicenseConsistencyService::class)->gateApprove($d, [
                    'license_checked' => false,
                    'is_super' => (int)($admin['level'] ?? 1) === 0,
                ]);
                $gatePreview = LicenseConsistencyService::gateSummary($gate);
                $gatePreview['needs_manual_license_check'] = ((string)($gate['code'] ?? '') === 'license_unchecked');
                $gatePreview['can_approve_now'] = (bool)($gate['allowed'] ?? false);
            } catch (\Throwable $e) {
                $degraded[] = 'apply.gate_preview';
            }
        }

        // ---- 编辑记录（eb_meishida_join_edit_log）
        $editLogs = null;
        try {
            $rows = Db::name('meishida_join_edit_log')->where('apply_id', $applyId)
                ->order('id desc')->limit(50)->select()->toArray();
            $editLogs = [];
            foreach ($rows as $r) {
                $before = json_decode((string)($r['before_json'] ?? '{}'), true);
                $after = json_decode((string)($r['after_json'] ?? '{}'), true);
                $changed = V6Support::toArray($r['changed_fields'] ?? '');
                if (!$changed && is_array($before) && is_array($after)) {
                    $changed = $this->diffKeys($before, $after);
                }
                $editLogs[] = [
                    'log_id' => (int)$r['id'],
                    'admin_id' => (int)($r['admin_id'] ?? 0),
                    'admin_name' => (string)($r['admin_name'] ?? ''),
                    'reason' => (string)($r['reason'] ?? ''),
                    'changed_fields' => array_values($changed),
                    'ip_masked' => $this->maskIp((string)($r['ip'] ?? '')),
                    'create_time' => (string)($r['create_time'] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'apply.edit_logs';
        }

        // ---- 补件记录（当前补件状态 + 时间线中的 return/resubmit）
        $supplement = [
            'return_stage' => (int)($d['return_stage'] ?? 0),
            'return_reason' => (string)($d['return_reason'] ?? ''),
            'return_items' => (array)($d['return_items'] ?? []),
            'return_time' => (string)($d['return_time'] ?? ''),
            'return_by' => (string)($d['return_by'] ?? ''),
            'resubmit_count' => (int)($d['resubmit_count'] ?? 0),
            'last_resubmit_time' => (string)($d['last_resubmit_time'] ?? ''),
            'records' => [],
        ];
        foreach ((array)($d['timeline'] ?? []) as $t) {
            $act = (string)($t['action'] ?? '');
            if (in_array($act, ['return', 'resubmit', 'submit', 'reject', 'approve'], true)) {
                $supplement['records'][] = $t;
            }
        }

        // ---- PII 脱敏（响应里不出现完整手机号/微信）
        $d['phone'] = V6Support::maskPhone((string)($d['phone'] ?? ''));
        $d['contact_phone'] = V6Support::maskPhone((string)($d['contact_phone'] ?? ''));
        $d['phone_tail'] = $this->phoneTail((string)($d['phone'] ?? ''));
        $d['contact_phone_tail'] = $this->phoneTail((string)($d['contact_phone'] ?? ''));
        // P1-02：微信/联系人微信同属联系方式，必须与手机号同口径脱敏
        $d['wechat'] = $this->maskWechat((string)($d['wechat'] ?? ''));
        $d['contact_wechat'] = $this->maskWechat((string)($d['contact_wechat'] ?? ''));
        if (!empty($d['user']) && is_array($d['user']) && isset($d['user']['wechat'])) {
            $d['user']['wechat'] = $this->maskWechat((string)$d['user']['wechat']);
        }
        if (!empty($d['merchant']) && is_array($d['merchant']) && isset($d['merchant']['mer_wechat'])) {
            $d['merchant']['mer_wechat'] = $this->maskWechat((string)$d['merchant']['mer_wechat']);
        }
        $d['phone_full_returned'] = false;
        if (!empty($d['user']) && is_array($d['user'])) {
            $d['user']['phone'] = V6Support::maskPhone((string)($d['user']['phone'] ?? ''));
        }
        if (!empty($d['merchant']) && is_array($d['merchant'])) {
            $d['merchant']['mer_phone'] = V6Support::maskPhone((string)($d['merchant']['mer_phone'] ?? ''));
        }
        unset($d['ip'], $d['ua'], $d['del_uid'], $d['del_reason']);

        $d['license_check'] = $licenseCheck;
        $d['approve_gate'] = $gatePreview;
        $d['edit_logs'] = $editLogs;
        $d['supplement'] = $supplement;
        $d['status_text'] = self::STATUS_MAP[(int)($d['status'] ?? 0)] ?? '未知';
        $d['degraded'] = array_values(array_unique($degraded));

        return ['data' => $d, 'degraded' => $d['degraded']];
    }

    // ==================================================================
    // 决策：通过 / 驳回 / 退回补件
    // ==================================================================

    /**
     * @param array $admin 当前平台管理员（level/account/admin_id 由控制器注入）
     * @return array{ok:bool,http:int,code:string,message:string,data:array,degraded:array}
     */
    public function decide(int $applyId, string $action, array $input, array $admin, string $requestId = ''): array
    {
        $action = self::ACTIONS[strtolower(trim($action))] ?? '';
        if ($action === '') {
            return $this->fail(400, 'PARAM_INVALID', 'action 非法：仅支持 approve / reject / sendback', ['field' => 'action']);
        }
        if ($applyId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少 apply_id', ['field' => 'apply_id']);
        }

        $adminId = (int)($admin['admin_id'] ?? 0);
        $account = (string)($admin['account'] ?? 'admin');
        $reason = mb_substr(trim((string)($input['reason'] ?? '')), 0, 500);
        $stage = (int)($input['stage'] ?? 0);
        $items = $this->cleanItems($input['items'] ?? []);
        $licenseChecked = !empty($input['license_checked']);

        // ---- 参数前置校验（与老链路同口径，提前给出 400 而不是等 repo 抛异常）
        if (in_array($action, ['reject', 'sendback'], true) && mb_strlen($reason) < 4) {
            return $this->fail(400, 'PARAM_INVALID', '驳回/退回补件必须填写原因（至少 4 个字，品牌端可见）', ['field' => 'reason']);
        }
        if ($action === 'sendback' && !in_array($stage, [1, 2, 3], true)) {
            return $this->fail(400, 'PARAM_INVALID', '退回补件必须指定阶段 stage ∈ 1/2/3', ['field' => 'stage']);
        }

        // ---- 幂等：同 apply + 同指纹（request_id 或内容指纹）300s 内直接回放成功结果
        $fingerprint = $this->fingerprint($applyId, $action, $reason, $stage, $items, $licenseChecked, $adminId, $requestId);
        $cacheKey = 'v6:merchant:apply:decide:' . $applyId . ':' . $fingerprint;
        $cached = $this->cacheGet($cacheKey);
        $idempotencyStore = $cached !== null ? 'ok' : 'ok';
        if (is_array($cached) && !empty($cached['data'])) {
            $data = $cached['data'];
            $data['idempotent_replay'] = true;
            return [
                'ok' => true, 'http' => 200, 'code' => 'OK',
                'message' => (string)($cached['message'] ?? '已处理（幂等回放）'),
                'data' => $data, 'degraded' => [],
            ];
        }

        // ---- 执行前快照（before）
        $before = Db::name('meishida_beta_apply')->where('id', $applyId)->where('is_del', 0)->find();
        if (!$before) {
            return $this->fail(404, 'NOT_FOUND', '入驻申请不存在或已删除', ['apply_id' => $applyId]);
        }
        $beforeSnapshot = [
            'status' => (int)$before['status'],
            'status_text' => self::STATUS_MAP[(int)$before['status']] ?? '未知',
            'mer_id' => (int)$before['mer_id'],
            'apply_stage' => (int)$before['apply_stage'],
            'return_stage' => (int)$before['return_stage'],
        ];
        $auditCountBefore = $this->auditCount($applyId);

        /** @var BetaApplyAdminRepository $repo */
        $repo = app()->make(BetaApplyAdminRepository::class);
        $licenseGate = null;

        try {
            if ($action === 'approve') {
                // ① 一致性硬闸门：必须先过，再谈开通
                $detail = $repo->detail($applyId);
                $gate = app()->make(LicenseConsistencyService::class)->gateApprove($detail, [
                    'license_checked' => $licenseChecked,
                    'is_super' => (int)($admin['level'] ?? 1) === 0,
                ]);
                $licenseGate = LicenseConsistencyService::gateSummary($gate);
                if (empty($gate['allowed'])) {
                    $this->oplog($adminId, $account, 'approve_blocked', $applyId,
                        (string)($gate['message'] ?? '通过闸门拒绝'),
                        ['operator' => ['admin_id' => $adminId, 'account' => $account],
                         'before' => $beforeSnapshot, 'after' => null,
                         'result' => ['ok' => false, 'code' => (string)($gate['code'] ?? 'license_gate_blocked')],
                         'license_gate' => $licenseGate]);
                    $http = in_array((string)($gate['code'] ?? ''), ['not_found'], true) ? 404 : 409;
                    return [
                        'ok' => false, 'http' => $http,
                        'code' => (string)($gate['code'] ?? 'license_gate_blocked'),
                        'message' => (string)($gate['message'] ?? '无法通过：执照/信息一致性未通过'),
                        'data' => [
                            'apply_id' => $applyId,
                            'action' => $action,
                            'allowed' => false,
                            'from_status' => $beforeSnapshot['status'],
                            'to_status' => $beforeSnapshot['status'],
                            'status_text' => $beforeSnapshot['status_text'],
                            'license_gate' => $licenseGate,
                            'hard_fail' => (array)($gate['hard_fail'] ?? []),
                            'consistency' => (array)($gate['consistency'] ?? []),
                            'ocr_ok' => (bool)($gate['ocr_ok'] ?? false),
                            'license_checked' => (bool)($gate['license_checked'] ?? false),
                            'hard_override' => (bool)($gate['hard_override'] ?? false),
                        ],
                        'degraded' => [],
                    ];
                }
                $repoResult = $repo->approve($adminId, $account, $applyId, [
                    'fast' => (int)($input['fast'] ?? 0),
                    'mer_name' => (string)($input['mer_name'] ?? ''),
                    'merchant_category_id' => (int)($input['merchant_category_id'] ?? 1),
                    'mer_type_id' => (int)($input['mer_type_id'] ?? 1),
                    'region_id' => (int)($input['region_id'] ?? 0),
                    'license_checked' => $licenseChecked ? 1 : 0,
                ]);
            } elseif ($action === 'reject') {
                $repoResult = $repo->reject($adminId, $account, $applyId, $reason);
            } else {
                $repoResult = $repo->sendBack($adminId, $account, $applyId, $stage, $reason, $items);
            }
        } catch (ValidateException $e) {
            [$http, $code] = $this->classifyThrowable($e);
            $this->oplog($adminId, $account, $action . '_failed', $applyId, mb_substr($e->getMessage(), 0, 240), [
                'operator' => ['admin_id' => $adminId, 'account' => $account],
                'before' => $beforeSnapshot, 'after' => null,
                'result' => ['ok' => false, 'code' => $code, 'message' => $e->getMessage()],
            ]);
            return $this->fail($http, $code, $e->getMessage(), [
                'apply_id' => $applyId,
                'action' => $action,
                'from_status' => $beforeSnapshot['status'],
                'to_status' => $beforeSnapshot['status'],
                'license_gate' => $licenseGate,
            ]);
        } catch (\Throwable $e) {
            $this->oplog($adminId, $account, $action . '_error', $applyId, '审核处理异常', [
                'operator' => ['admin_id' => $adminId, 'account' => $account],
                'before' => $beforeSnapshot, 'after' => null,
                'result' => ['ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => $e->getMessage()],
            ]);
            return $this->fail(500, 'INTERNAL_ERROR', '审核处理异常，请稍后重试或联系技术', ['apply_id' => $applyId]);
        }

        // ---- 回读新状态（结果里必须返回 DB 真实新状态，不是内存推断）
        $afterRow = Db::name('meishida_beta_apply')->where('id', $applyId)->find();
        $afterSnapshot = [
            'status' => (int)($afterRow['status'] ?? 0),
            'status_text' => self::STATUS_MAP[(int)($afterRow['status'] ?? 0)] ?? '未知',
            'mer_id' => (int)($afterRow['mer_id'] ?? 0),
            'review_time' => (string)($afterRow['review_time'] ?? ''),
            'return_stage' => (int)($afterRow['return_stage'] ?? 0),
            'reject_reason' => (string)($afterRow['reject_reason'] ?? ''),
            'resubmit_count' => (int)($afterRow['resubmit_count'] ?? 0),
        ];
        $auditCountAfter = $this->auditCount($applyId);

        // ---- 三处留痕：msd_operation_log（operator/before-after/结果）；repo 已写 audit 表 + join 时间线
        $this->oplog($adminId, $account, $action, $applyId,
            $reason !== '' ? $reason : ('入驻审核' . ($action === 'approve' ? '通过' : '处理')),
            [
                'operator' => ['admin_id' => $adminId, 'account' => $account],
                'before' => $beforeSnapshot,
                'after' => $afterSnapshot,
                'result' => ['ok' => true, 'code' => (string)($repoResult['message'] ?? '')],
                'license_gate' => $licenseGate,
            ]);

        $data = [
            'apply_id' => $applyId,
            'action' => $action,
            'from_status' => $beforeSnapshot['status'],
            'from_status_text' => $beforeSnapshot['status_text'],
            'to_status' => $afterSnapshot['status'],
            'to_status_text' => $afterSnapshot['status_text'],
            'mer_id' => $afterSnapshot['mer_id'],
            'mer_account' => $action === 'approve' ? (string)($repoResult['mer_account'] ?? '') : null,
            'mer_password_returned' => false,
            'already' => (bool)($repoResult['already'] ?? false),
            'existing' => (bool)($repoResult['existing'] ?? false),
            'reason' => $reason !== '' ? $reason : null,
            'stage' => $action === 'sendback' ? $stage : null,
            'items' => $action === 'sendback' ? $items : [],
            'license_gate' => $licenseGate,
            'audit' => [
                'operator' => ['admin_id' => $adminId, 'account' => $account],
                'before' => $beforeSnapshot,
                'after' => $afterSnapshot,
                'legacy_audit_written' => $auditCountAfter > $auditCountBefore,
                'operation_log' => 'msd_operation_log',
                'audit_table' => 'eb_meishida_beta_apply_audit',
                'timeline_table' => 'eb_meishida_join_apply_log',
            ],
            'idempotent_replay' => false,
            'decided_at' => date('Y-m-d H:i:s'),
            'status_snapshot' => $afterSnapshot,
            'idempotency_store' => $idempotencyStore,
        ];

        $this->cacheSet($cacheKey, ['message' => (string)($repoResult['message'] ?? '处理成功'), 'data' => $data]);

        return [
            'ok' => true, 'http' => 200, 'code' => 'OK',
            'message' => (string)($repoResult['message'] ?? '处理成功'),
            'data' => $data, 'degraded' => [],
        ];
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function baseQuery(array $params)
    {
        $q = Db::name('meishida_beta_apply')->where('is_del', 0);
        try {
            TestDataIsolationService::excludeTestJoinApplies($q, 'id');
        } catch (\Throwable $e) {
        }

        $tab = (string)($params['tab'] ?? '');
        $status = $params['status'] ?? '';
        if ($tab !== '' && isset(self::TAB_STATUS[$tab]) && self::TAB_STATUS[$tab]) {
            $q->whereIn('status', self::TAB_STATUS[$tab]);
        } elseif ($status !== '' && $status !== null && (string)$status !== 'all') {
            if (is_string($status) && strpos($status, ',') !== false) {
                $ids = array_values(array_filter(array_map('intval', explode(',', $status)), static function ($v) {
                    return $v >= 0 && $v <= 4;
                }));
                if ($ids) $q->whereIn('status', $ids);
            } else {
                $q->where('status', (int)$status);
            }
        }

        $keyword = trim((string)($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], $keyword) . '%';
            $q->where(function ($sub) use ($kw, $keyword) {
                $sub->whereLike('mer_name', $kw)
                    ->whereOr('contact_name', 'like', $kw)
                    ->whereOr('phone', 'like', $kw);
                if (ctype_digit($keyword)) {
                    $sub->whereOr('id', (int)$keyword)
                        ->whereOr('uid', (int)$keyword)
                        ->whereOr('mer_id', (int)$keyword);
                }
            });
        }

        $grade = trim((string)($params['grade'] ?? ''));
        if ($grade !== '') $q->where('quality_grade', $grade);
        if (!empty($params['stage'])) $q->where('apply_stage', (int)$params['stage']);
        $region = trim((string)($params['region'] ?? ''));
        if ($region !== '') {
            $q->whereLike('city', '%' . str_replace(['%', '_'], ['\%', '\_'], $region) . '%');
        }
        $start = trim((string)($params['start_time'] ?? ''));
        if ($start !== '') $q->whereRaw('COALESCE(submit_time, create_time) >= ?', [$start . ' 00:00:00']);
        $end = trim((string)($params['end_time'] ?? ''));
        if ($end !== '') $q->whereRaw('COALESCE(submit_time, create_time) <= ?', [$end . ' 23:59:59']);
        if ((int)($params['overdue'] ?? 0) === 1) {
            $sla = $this->normalizeSla((int)($params['sla_hours'] ?? 0));
            $deadline = date('Y-m-d H:i:s', time() - $sla * 3600);
            $q->whereIn('status', self::STATUS_PENDING)
                ->whereRaw('COALESCE(submit_time, create_time) < ?', [$deadline]);
        }
        return $q;
    }

    private function formatListRow(array $row, int $slaHours = 24): array
    {
        $status = (int)($row['status'] ?? 0);
        $submit = (string)(($row['submit_time'] ?? '') ?: ($row['create_time'] ?? ''));
        $waitHours = null;
        if ($submit !== '') {
            $ts = strtotime($submit);
            if ($ts) $waitHours = max(0, (int)floor((time() - $ts) / 3600));
        }
        $overdue = $waitHours === null ? null : (in_array($status, self::STATUS_PENDING, true) && $waitHours >= $slaHours);
        $profile = json_decode((string)($row['profile_json'] ?? '{}'), true);

        return [
            'apply_id' => (int)$row['id'],
            'apply_sn' => 'RZ' . str_pad((string)(int)$row['id'], 6, '0', STR_PAD_LEFT),
            'mer_name' => (string)($row['mer_name'] ?? ''),
            'contact_name' => (string)($row['contact_name'] ?? ''),
            'phone_masked' => V6Support::maskPhone((string)($row['phone'] ?? '')),
            'phone_tail' => $this->phoneTail((string)($row['phone'] ?? '')),
            'mer_type' => (string)($row['mer_type'] ?? ''),
            'category' => (string)($row['category'] ?? ''),
            'city' => (string)($row['city'] ?? ''),
            'brand' => (string)($row['brand'] ?? ''),
            'quality_grade' => (string)($row['quality_grade'] ?? ''),
            'quality_score' => (int)($row['quality_score'] ?? 0),
            'completeness' => (int)($row['completeness'] ?? 0),
            'ai_review_status' => (string)($row['ai_review_status'] ?? ''),
            'ai_consistency' => $this->storedAiConsistency(is_array($profile) ? $profile : null),
            'status' => $status,
            'status_text' => self::STATUS_MAP[$status] ?? '未知',
            'apply_stage' => (int)($row['apply_stage'] ?? 1),
            'return_stage' => (int)($row['return_stage'] ?? 0),
            'return_reason' => (string)($row['return_reason'] ?? ''),
            'reject_reason' => (string)($row['reject_reason'] ?? ''),
            'resubmit_count' => (int)($row['resubmit_count'] ?? 0),
            'site_count' => (int)($row['site_count'] ?? 0),
            'submit_time' => $submit,
            'create_time' => (string)($row['create_time'] ?? ''),
            'review_time' => (string)($row['review_time'] ?? ''),
            'wait_hours' => $waitHours,
            'overdue' => $overdue,
            'mer_id' => (int)($row['mer_id'] ?? 0),
        ];
    }

    /**
     * 列表页 AI 一致性结论：只读 profile_json.license_ocr（不触发 OCR，零外部调用）。
     * 返回 null = 无 OCR 记录（degraded）；有记录 = 名称/信用代码/期限三项比对结论。
     */
    private function storedAiConsistency(?array $profile): ?array
    {
        if (!$profile) return null;
        $ocr = $profile['license_ocr'] ?? null;
        $company = trim((string)($profile['license_name'] ?? ''));
        $credit = trim((string)($profile['credit_code'] ?? ''));
        if (!is_array($ocr) || empty($ocr['ok'])) {
            return [
                'source' => 'stored_ocr',
                'ocr_ok' => false,
                'ocr_checked_at' => (string)($ocr['checked_at'] ?? ''),
                'ocr_error' => (string)($ocr['error'] ?? 'OCR 未核对'),
                'company_name' => $company,
                'name_match' => null,
                'credit_match' => null,
                'period_status' => 'unknown',
                'hard_fail_count' => null,
                'hard_fail_codes' => [],
                'conclusion' => 'ocr_unchecked',
            ];
        }
        $ocrName = trim((string)($ocr['name'] ?? ''));
        $ocrCredit = strtoupper(preg_replace('/\s+/', '', (string)($ocr['credit_code'] ?? '')));
        $declaredCredit = strtoupper(preg_replace('/\s+/', '', $credit));
        $nameCmp = $company !== '' && $ocrName !== ''
            ? LicenseConsistencyService::compareNames($company, $ocrName)
            : ['match' => null, 'similar' => false];
        $creditMatch = ($declaredCredit !== '' && $ocrCredit !== '') ? ($declaredCredit === $ocrCredit) : null;
        $period = LicenseConsistencyService::parsePeriod((string)($ocr['period'] ?? ''));

        $hardCodes = [];
        if ($nameCmp['match'] === false) $hardCodes[] = 'license_name';
        if ($creditMatch === false) $hardCodes[] = 'credit_code';
        if (($period['status'] ?? '') === 'expired') $hardCodes[] = 'license_expired';
        if ($credit === '' ) $hardCodes[] = 'credit_code_missing';
        if ($company === '') $hardCodes[] = 'company_name_missing';

        $conclusion = 'consistent';
        if (in_array('license_expired', $hardCodes, true)) {
            $conclusion = 'expired';
        } elseif (in_array('license_name', $hardCodes, true) || in_array('credit_code', $hardCodes, true)) {
            $conclusion = 'mismatch';
        } elseif (in_array('credit_code_missing', $hardCodes, true) || in_array('company_name_missing', $hardCodes, true)) {
            $conclusion = 'incomplete';
        }

        return [
            'source' => 'stored_ocr',
            'ocr_ok' => true,
            'ocr_checked_at' => (string)($ocr['checked_at'] ?? ''),
            'ocr_error' => '',
            'company_name' => $company,
            'ocr_company_name' => $ocrName,
            'name_match' => $nameCmp['match'],
            'name_similar' => (bool)($nameCmp['similar'] ?? false),
            'credit_match' => $creditMatch,
            'period_status' => (string)($period['status'] ?? 'unknown'),
            'period_end' => (string)($period['end'] ?? ''),
            'hard_fail_count' => count($hardCodes),
            'hard_fail_codes' => $hardCodes,
            'conclusion' => $conclusion,
        ];
    }

    /** tab 计数（前端徽标）；失败 null */
    private function tabCounts(): ?array
    {
        try {
            $q = Db::name('meishida_beta_apply')->where('is_del', 0);
            try {
                TestDataIsolationService::excludeTestJoinApplies($q, 'id');
            } catch (\Throwable $e) {
            }
            return [
                'pending' => (int)(clone $q)->whereIn('status', self::TAB_STATUS['pending'])->count(),
                'returned' => (int)(clone $q)->where('status', 3)->count(),
                'approved' => (int)(clone $q)->where('status', 2)->count(),
                'rejected' => (int)(clone $q)->where('status', 4)->count(),
                'all' => (int)(clone $q)->count(),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function normalizeSla(int $slaHours): int
    {
        if ($slaHours <= 0) return 24;
        return min(720, max(1, $slaHours));
    }

    private function phoneTail(string $phone): string
    {
        $p = preg_replace('/\D/', '', $phone);
        return strlen($p) >= 4 ? substr($p, -4) : '';
    }

    private function cleanItems($items): array
    {
        if (is_string($items)) {
            $decoded = json_decode($items, true);
            $items = is_array($decoded) ? $decoded : ($items !== '' ? explode(',', $items) : []);
        }
        $out = [];
        foreach ((array)$items as $one) {
            $one = mb_substr(trim((string)$one), 0, 60);
            if ($one !== '') $out[$one] = true;
        }
        return array_keys($out);
    }

    private function diffKeys(array $before, array $after): array
    {
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        $out = [];
        foreach ($keys as $k) {
            if (json_encode($before[$k] ?? null) !== json_encode($after[$k] ?? null)) $out[] = (string)$k;
        }
        return $out;
    }

    /** P1-02：微信号脱敏（11 位手机号走统一手机号脱敏；其它保留首尾） */
    private function maskWechat(string $v): string
    {
        $v = trim($v);
        if ($v === '') { return ''; }
        if (preg_match('/^1[3-9]\d{9}$/', $v)) { return V6Support::maskPhone($v); }
        $len = mb_strlen($v);
        if ($len <= 2) { return str_repeat('*', $len); }
        if ($len <= 6) { return mb_substr($v, 0, 1) . str_repeat('*', $len - 2) . mb_substr($v, -1); }
        return mb_substr($v, 0, 2) . '***' . mb_substr($v, -2);
    }

    private function maskIp(string $ip): string
    {
        if ($ip === '') return '';
        $parts = explode('.', $ip);
        if (count($parts) === 4) return $parts[0] . '.' . $parts[1] . '.*.*';
        return $ip;
    }

    private function auditCount(int $applyId): int
    {
        try {
            return (int)Db::name('meishida_beta_apply_audit')->where('apply_id', $applyId)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function fingerprint(int $applyId, string $action, string $reason, int $stage, array $items, bool $licenseChecked, int $adminId, string $requestId): string
    {
        $rid = trim($requestId);
        if ($rid !== '') return 'req_' . substr(sha1($rid), 0, 24);
        return 'fp_' . substr(sha1(json_encode([$applyId, $action, $reason, $stage, $items, $licenseChecked, $adminId])), 0, 24);
    }

    private function cacheGet(string $key)
    {
        try {
            return Cache::get($key);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function cacheSet(string $key, array $value): void
    {
        try {
            Cache::set($key, $value, self::IDEMPOTENT_TTL);
        } catch (\Throwable $e) {
        }
    }

    /** 审计日志（msd_operation_log）；失败不阻断业务 */
    private function oplog(int $adminId, string $account, string $action, int $targetId, string $remark, array $after): void
    {
        try {
            app()->make(OperationLogRepository::class)->record($adminId, $account, 'beta_apply', $action, $targetId, $remark, $after);
        } catch (\Throwable $e) {
        }
    }

    /** ValidateException → [http, code]（状态机冲突 409，参数错 400，不存在 404） */
    private function classifyThrowable(\Throwable $e): array
    {
        $msg = (string)$e->getMessage();
        if (mb_strpos($msg, '不存在') !== false || mb_strpos($msg, '已删除') !== false) {
            return [404, 'NOT_FOUND'];
        }
        if (preg_match('/不能|已开通|不在待审核|状态/u', $msg)) {
            return [409, 'STATE_CONFLICT'];
        }
        return [400, 'PARAM_INVALID'];
    }

    private function fail(int $http, string $code, string $message, array $data = []): array
    {
        return ['ok' => false, 'http' => $http, 'code' => $code, 'message' => $message, 'data' => $data, 'degraded' => []];
    }
}
