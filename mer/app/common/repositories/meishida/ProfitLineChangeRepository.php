<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：变更单状态机 / 审核 / 确认 / 要求修改 / 商户直改 / 回退 / 过期 / 催办
// | 状态：0待超管审核 1待商户确认 2已生效 3待修改 4已拒绝 5已撤回 6已过期
// | 类型：platform / distributor_proxy / distributor_merchant / rollback_legacy
// | 原则：服务端重算红线与真实 diff；条件更新 CAS 防并发；同商户仅一张进行中（0/1）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitLineChangeRepository
{
    /** @var ProfitLineRepository */
    private $repo;

    public function __construct(?ProfitLineRepository $repo = null)
    {
        $this->repo = $repo ?: new ProfitLineRepository();
    }

    // ==================================================================
    // 公共小工具
    // ==================================================================

    private function now(): string
    {
        return ProfitLineRules::now();
    }

    private function expireFrom(string $now): string
    {
        $days = (int)ProfitLineRules::cfg('expire_days', 7);
        return date('Y-m-d H:i:s', strtotime($now) + max(1, $days) * 86400);
    }

    private function newChangeNo(): string
    {
        for ($i = 0; $i < 8; $i++) {
            $no = 'PLC' . date('YmdHis') . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            if (Db::name(ProfitLineRepository::CHANGE)->where('change_no', $no)->count() === 0) {
                return $no;
            }
        }
        return 'PLC' . date('YmdHis') . substr((string)microtime(true), -6);
    }

    private function newBatchNo(): string
    {
        return 'PLB' . date('YmdHis') . str_pad((string)random_int(0, 999), 3, '0', STR_PAD_LEFT);
    }

    private function log(int $merId, int $changeId, string $action, array $actor, array $detail = [], int $orderId = 0, string $ip = ''): void
    {
        Db::name(ProfitLineRepository::LOG)->insert([
            'mer_id' => $merId,
            'change_id' => $changeId,
            'order_id' => $orderId,
            'action' => $action,
            'actor_type' => (string)($actor['type'] ?? 'system'),
            'actor_id' => (int)($actor['id'] ?? 0),
            'actor_name' => (string)($actor['name'] ?? ''),
            'actor_role' => (string)($actor['role'] ?? ''),
            'detail_json' => $this->repo->encodeJson($detail),
            'ip' => $ip,
            'create_time' => $this->now(),
        ]);
    }

    private function adminActor(array $admin): array
    {
        $role = ProfitLineAuth::adminRole($admin);
        return [
            'type' => 'admin',
            'id' => (int)$admin['admin_id'],
            'name' => (string)$admin['account'],
            'role' => $role . ($admin['roles'] ? ':' . implode(',', $admin['roles']) : ''),
        ];
    }

    private function merchantActor(array $merchant): array
    {
        return [
            'type' => 'merchant',
            'id' => (int)$merchant['admin_id'],
            'name' => (string)($merchant['account'] !== '' ? $merchant['account'] : ('主账号#' . $merchant['admin_id'])),
            'role' => 'merchant_owner',
        ];
    }

    private function loadChange(int $changeId, ?int $merId = null): array
    {
        $row = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)->find();
        if ($merId !== null && (int)$row['mer_id'] !== $merId) {
            $row = null;
        }
        if (!$row) {
            throw ProfitLineException::fail('V4_CHANGE_NOT_FOUND', '变更单不存在', 404);
        }
        return $row;
    }

    /** 旧单已被替换归档（status=7 或 archived=1）→ 409 V4_CHANGE_ARCHIVED */
    private function assertNotArchived(array $row): void
    {
        if ((int)($row['archived'] ?? 0) === 1 || (int)$row['status'] === ProfitLineRules::STATUS_ARCHIVED) {
            throw ProfitLineException::fail(
                'V4_CHANGE_ARCHIVED',
                '该调整已被新提交替换归档，请以最新为准',
                409,
                [
                    'change_id' => (int)$row['change_id'],
                    'status' => (int)$row['status'],
                    'archived_by_change_id' => (int)($row['archived_by_change_id'] ?? 0),
                ]
            );
        }
    }

    private function decode($raw): array
    {
        return $this->repo->decodeJson($raw);
    }

    // ==================================================================
    // 单商户目标态求值（平台 save / precheck 共用）
    // ==================================================================

    /**
     * @param bool $collectErrors true=收集红线错误（precheck）；false=遇错即抛（save）
     * @return array
     */
    private function evaluateSingle(int $merId, array $params, bool $collectErrors = false): array
    {
        $mer = $this->repo->merchantRow($merId);
        if (!$mer) {
            throw ProfitLineException::fail('V4_MERCHANT_NOT_FOUND', '商户不存在或已关闭', 404, [], 'mer_id');
        }
        $brief = $this->repo->merchantBrief($mer);
        $plan = $this->repo->getPlan($merId);
        $baseline = $this->repo->getBaseline($merId);
        $existing = [];
        foreach ($baseline['lines'] as $l) {
            $existing[(int)$l['distributor_uid']] = $l;
        }
        $mode = isset($params['mode']) && $params['mode'] !== '' ? (string)$params['mode'] : 'new';
        if ($mode !== 'new') {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '切新/变更请使用 mode=new；回退旧规则请走回退入口', 400, [], 'mode');
        }
        if (!array_key_exists('lines', $params) || !is_array($params['lines'])) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 lines（目标合作线列表，可为空数组）', 400, [], 'lines');
        }
        $errors = [];
        $base = null;
        if (array_key_exists('base_platform_rate', $params) && $params['base_platform_rate'] !== null && $params['base_platform_rate'] !== '') {
            try {
                $base = ProfitLineRules::naturalRates($params['base_platform_rate'])['platform_rate'];
            } catch (ProfitLineException $e) {
                if (!$collectErrors) {
                    throw $e;
                }
                $errors[] = $this->redlineError($e);
                $base = (float)ProfitLineRules::cfg('platform_default', 20);
            }
        } else {
            $base = $plan['mode'] === 'new' ? $plan['base_platform_rate'] : (float)ProfitLineRules::cfg('platform_default', 20);
        }

        $seen = [];
        $proposedLines = [];
        $inputLines = array_values($params['lines']);
        foreach ($inputLines as $idx => $in) {
            $field = 'lines[' . $idx . ']';
            if (!is_array($in)) {
                $errors[] = ['error_code' => 'V4_PARAM_INVALID', 'message' => '合作线项格式错误', 'field' => $field];
                continue;
            }
            $uid = (int)($in['distributor_uid'] ?? 0);
            if ($uid <= 0) {
                $errors[] = ['error_code' => 'V4_PARAM_INVALID', 'message' => '请选择分销职人', 'field' => $field . '.distributor_uid'];
                continue;
            }
            if (isset($seen[$uid])) {
                $e = ProfitLineException::fail('V4_DUPLICATE_LINE', '同一职人在本店只能有一条合作线（重复职人 uid=' . $uid . '）', 400, ['distributor_uid' => $uid], $field . '.distributor_uid');
                if (!$collectErrors) {
                    throw $e;
                }
                $errors[] = $this->redlineError($e);
                continue;
            }
            $seen[$uid] = true;
            $name = $this->repo->distributorName($uid);
            $isNew = !isset($existing[$uid]);
            if ($isNew) {
                if (!$this->repo->userExists($uid)) {
                    $e = ProfitLineException::fail('V4_DISTRIBUTOR_NOT_FOUND', '分销职人不存在（uid=' . $uid . '）', 404, ['distributor_uid' => $uid], $field . '.distributor_uid');
                    if (!$collectErrors) {
                        throw $e;
                    }
                    $errors[] = $this->redlineError($e);
                    continue;
                }
                if (!$this->repo->isStoreDistributor($merId, $uid)) {
                    $e = ProfitLineException::fail('V4_NOT_STORE_DISTRIBUTOR', '新增合作线的职人须为本店分销职人（' . $name . ' 未绑定/未通过）', 400, ['distributor_uid' => $uid, 'distributor_name' => $name], $field . '.distributor_uid');
                    if (!$collectErrors) {
                        throw $e;
                    }
                    $errors[] = $this->redlineError($e);
                    continue;
                }
            }
            $dRaw = array_key_exists('distributor_rate', $in) ? $in['distributor_rate'] : null;
            if ($dRaw === null || $dRaw === '') {
                $e = ProfitLineException::fail('V4_PARAM_INVALID', '请填写分销职人佣金比例', 400, ['distributor_uid' => $uid, 'distributor_name' => $name], $field . '.distributor_rate');
                if (!$collectErrors) {
                    throw $e;
                }
                $errors[] = $this->redlineError($e);
                continue;
            }
            if (array_key_exists('platform_rate', $in) && $in['platform_rate'] !== null && $in['platform_rate'] !== '') {
                $pRaw = $in['platform_rate'];
            } elseif (isset($existing[$uid])) {
                $pRaw = $existing[$uid]['platform_rate'];
            } else {
                $pRaw = $base;
            }
            try {
                $rates = ProfitLineRules::lineRates($pRaw, $dRaw, [
                    'distributor_uid' => $uid,
                    'distributor_name' => $name,
                    'field' => $field,
                ]);
            } catch (ProfitLineException $e) {
                if (!$collectErrors) {
                    throw $e;
                }
                $errors[] = $this->redlineError($e);
                continue;
            }
            $proposedLines[] = [
                'distributor_uid' => $uid,
                'distributor_name' => $name,
                'platform_rate' => $rates['platform_rate'],
                'distributor_rate' => $rates['distributor_rate'],
                'merchant_rate' => $rates['merchant_rate'],
            ];
        }

        $proposed = ['mode' => 'new', 'base_platform_rate' => $base, 'lines' => $proposedLines];
        $type = ProfitLineRules::changeType($baseline, $proposed);
        $noChange = $type === null;
        $effectiveType = $type ?: ProfitLineRules::TYPE_PLATFORM;
        $diff = $noChange ? [] : ProfitLineRules::buildDiff($baseline, $proposed, $effectiveType);

        // 冲突候选（0待审核/1待确认/3待修改/4已拒绝，未归档）：v4.1-coop-2 起均可在
        // replace_archive=1 + 显式确认下被替换归档；未带时 409 让前端弹冲突确认
        $blockers = [];
        $parent = null;
        $parentId = (int)($params['parent_change_id'] ?? 0);
        $parentRow = null;
        if ($parentId > 0) {
            $parentRow = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $parentId)->find();
            if (!$parentRow || (int)$parentRow['mer_id'] !== $merId || (int)$parentRow['status'] !== 3 || (int)$parentRow['archived'] === 1) {
                throw ProfitLineException::fail('V4_CHANGE_NOT_FOUND', '原待修改变更单不存在或状态不符，无法重提', 404, [], 'parent_change_id');
            }
            $parent = $parentRow;
        }
        $archiveCandidates = [];
        $hasPending = false;
        $oldRows = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)
            ->whereIn('status', [0, 1, 3, 4])->where('archived', 0)->order('change_id desc')->select()->toArray();
        foreach ($oldRows as $o) {
            if ($parentRow && (int)$o['change_id'] === (int)$parentRow['change_id']) {
                continue;
            }
            $st = (int)$o['status'];
            $conflict = in_array($st, [0, 1], true) ? 'pending' : ($st === 3 ? 'revise' : 'rejected');
            if ($conflict === 'pending') {
                $hasPending = true;
            }
            $archiveCandidates[] = [
                'change_id' => (int)$o['change_id'],
                'change_no' => (string)$o['change_no'],
                'status' => $st,
                'status_text' => ProfitLineRules::STATUS_TEXT[$st] ?? '',
                'conflict' => $conflict,
            ];
        }
        $archiveConfirmed = !empty($params['replace_archive']) || $parentRow !== null;
        if ($archiveCandidates && !$archiveConfirmed) {
            $blockers[] = [
                'code' => 'V4_ARCHIVE_CONFIRM_REQUIRED',
                'error_code' => 'V4_ARCHIVE_CONFIRM_REQUIRED',
                'message' => '存在待审核/待确认/待修改/已拒绝旧记录，提交将替换归档，请勾选确认（replace_archive=1）',
                'candidates' => $archiveCandidates,
                'has_pending' => $hasPending,
                'candidates_count' => count($archiveCandidates),
            ];
        }

        return [
            'mer_id' => $merId,
            'mer' => $brief,
            'baseline' => $baseline,
            'proposed' => $proposed,
            'change_type' => $type,
            'diff' => $diff,
            'no_change' => $noChange,
            'errors' => $errors,
            'blockers' => $blockers,
            'archive_candidates' => $archiveCandidates,
            'archive_confirmed' => $archiveConfirmed,
            'has_pending' => $hasPending,
            'parent_id' => $parentId,
            'parent' => $parentRow,
        ];
    }

    private function redlineError(ProfitLineException $e): array
    {
        $data = $e->data;
        return [
            'error_code' => $e->errorCode,
            'code' => $e->errorCode,
            'message' => $e->getMessage(),
            'field' => $e->field !== '' ? $e->field : ($data['field'] ?? ''),
            'distributor_uid' => $data['distributor_uid'] ?? null,
            'distributor_name' => $data['distributor_name'] ?? null,
            'platform_rate' => $data['platform_rate'] ?? null,
            'distributor_rate' => $data['distributor_rate'] ?? null,
            'merchant_rate' => $data['merchant_rate'] ?? null,
        ];
    }

    // ==================================================================
    // 预检 / 提交
    // ==================================================================

    /** POST precheck：不落库；单商户或批量（批量语义：统一调平台%/可选统一职人%） */
    public function precheck(array $params, array $admin): array
    {
        ProfitLineAuth::assertAdmin($admin, 'save');
        $targets = $this->buildTargets($params, true);
        if ($targets['mode'] === 'single') {
            $t = $targets['items'][0];
            $lines = ['added' => [], 'updated' => [], 'removed' => []];
            foreach (($t['diff']['lines'] ?? []) as $l) {
                $entry = [
                    'distributor_uid' => $l['distributor_uid'],
                    'distributor_name' => $l['distributor_name'],
                    'action' => $l['action'],
                    'platform_rate' => $l['platform_rate']['to'],
                    'distributor_rate' => $l['distributor_rate']['to'],
                    'merchant_rate' => $l['merchant_rate']['to'],
                ];
                if ($l['action'] === 'add') {
                    $lines['added'][] = $entry;
                } elseif ($l['action'] === 'update') {
                    $lines['updated'][] = $entry;
                } elseif ($l['action'] === 'remove') {
                    $lines['removed'][] = $entry;
                }
            }
            $ok = empty($t['errors']) && empty($t['blockers']) && !$t['no_change'];
            return [
                'ok' => $ok,
                'mer_id' => $t['mer_id'],
                'mer_name' => $t['mer']['mer_name'],
                'change_type' => $t['change_type'] ?: ProfitLineRules::TYPE_PLATFORM,
                'change_type_text' => ProfitLineRules::TYPE_TEXT[$t['change_type'] ?: ProfitLineRules::TYPE_PLATFORM] ?? '',
                'mode' => ['from' => $t['baseline']['mode'], 'to' => 'new', 'changed' => $t['baseline']['mode'] !== 'new'],
                'base_platform_rate' => ['from' => $t['baseline']['base_platform_rate'], 'to' => $t['proposed']['base_platform_rate']],
                'lines' => $lines,
                'diff' => $t['diff'],
                'redlines' => $t['errors'],
                'blockers' => $t['blockers'],
                'archive_required' => (bool)$t['archive_candidates'] && !$t['archive_confirmed'],
                'archive_candidates' => $t['archive_candidates'],
                'has_pending' => !empty($t['has_pending']),
                'no_change' => $t['no_change'],
                'fix_hints' => $this->fixHints($t['errors']),
            ];
        }
        $items = [];
        $okCount = 0;
        $blockedCount = 0;
        $confirmCount = 0;
        $noChangeCount = 0;
        foreach ($targets['items'] as $t) {
            $needConfirm = !empty($t['need_confirm']);
            $ok = empty($t['errors']) && empty($t['blockers']) && !$t['no_change'] && !$needConfirm;
            if ($ok) {
                $okCount++;
            } elseif ($needConfirm) {
                $confirmCount++;
            } elseif ($t['no_change']) {
                $noChangeCount++;
            } else {
                $blockedCount++;
            }
            $items[] = [
                'mer_id' => $t['mer_id'],
                'mer_name' => $t['mer']['mer_name'],
                'ok' => $ok,
                'need_confirm' => $needConfirm,
                'change_type' => $t['change_type'],
                'no_change' => $t['no_change'],
                'redlines' => $t['errors'],
                'blockers' => $t['blockers'],
                'archive_candidates' => $t['archive_candidates'] ?? [],
                'has_pending' => !empty($t['has_pending']),
                'diff' => $t['diff'],
            ];
        }
        return [
            'ok' => $okCount > 0 && $blockedCount === 0,
            'items' => $items,
            'counts' => ['ok' => $okCount, 'confirm' => $confirmCount, 'blocked' => $blockedCount, 'no_change' => $noChangeCount],
        ];
    }

    private function fixHints(array $errors): array
    {
        $hints = [];
        foreach ($errors as $e) {
            $code = $e['error_code'] ?? '';
            if ($code === 'V4_REDLINE_SUM_OVER_80' || $code === 'V4_REDLINE_MERCHANT_FLOOR') {
                $hints[] = '平台分润佣金 + 分销职人佣金 须 ≤ 80%，且商户毛利 ≥ 20%（张三 60% + 平台 20% = 商户毛利 20% 允许；70% 会拦截）';
            } elseif ($code === 'V4_NOT_STORE_DISTRIBUTOR') {
                $hints[] = '新增合作线前，该职人须先通过本店职人审核/绑定';
            } elseif ($code === 'V4_DUPLICATE_LINE') {
                $hints[] = '同一职人在同一商户只能有一条合作线，不可重复新增';
            } elseif ($code === 'V4_REDLINE_PLATFORM_RANGE') {
                $hints[] = '平台分润佣金须在 0–20%（自然单基础平台分润佣金同）';
            } elseif ($code === 'V4_REDLINE_DISTRIBUTOR_RANGE') {
                $hints[] = '分销职人佣金须在 0–60%';
            }
        }
        return array_values(array_unique($hints));
    }

    /**
     * 统一构建提交目标：单商户（完整 lines）/ 批量或全部（仅统一调平台%/可选统一职人%，不增删线）
     * @return array{mode:string,items:array,all:bool,mer_ids:array,batch_no:string}
     */
    private function buildTargets(array $params, bool $forPrecheck): array
    {
        $all = !empty($params['all']);
        $merIds = $params['mer_ids'] ?? null;
        $isBatch = $all || (is_array($merIds) && count($merIds) > 0);
        if ($all) {
            if (empty($params['confirm_all'])) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '“全部商户”操作必须二次确认（confirm_all=1）', 400, [], 'confirm_all');
            }
            $rows = Db::name('merchant')->where('is_del', 0)->order('mer_id asc')->column('mer_name', 'mer_id');
            $ids = [];
            foreach ($rows as $mid => $name) {
                if (mb_strpos((string)$name, '测试') !== false) {
                    continue; // 全部商户不含测试商户
                }
                $ids[] = (int)$mid;
            }
            $merIds = $ids;
        } elseif ($isBatch) {
            $merIds = array_values(array_unique(array_map('intval', (array)$merIds)));
            $merIds = array_values(array_filter($merIds));
            if (!$merIds) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '请先选择商户', 400, [], 'mer_ids');
            }
        }

        if (!$isBatch) {
            $merId = (int)($params['mer_id'] ?? 0);
            if ($merId <= 0) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '请选择商户', 400, [], 'mer_id');
            }
            return [
                'mode' => 'single',
                'items' => [$this->evaluateSingle($merId, $params, $forPrecheck)],
                'all' => false,
                'mer_ids' => [$merId],
                'batch_no' => '',
            ];
        }

        // 批量/全部：统一平台%/可选统一职人%
        $batchBase = null;
        $batchLinePlatform = null;
        $batchDistributor = null;
        $hasBase = array_key_exists('base_platform_rate', $params) && $params['base_platform_rate'] !== null && $params['base_platform_rate'] !== '';
        $hasLineP = array_key_exists('line_platform_rate', $params) && $params['line_platform_rate'] !== null && $params['line_platform_rate'] !== '';
        $hasDist = array_key_exists('distributor_rate', $params) && $params['distributor_rate'] !== null && $params['distributor_rate'] !== '';
        if (!$hasBase && !$hasLineP && !$hasDist) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '批量/全部商户仅支持统一调整平台分润佣金%（可同时统一分销职人佣金%）；增删线/按人不同比例请选择单商户', 400);
        }
        try {
            if ($hasBase) {
                $batchBase = ProfitLineRules::naturalRates($params['base_platform_rate'])['platform_rate'];
            }
            if ($hasLineP) {
                $batchLinePlatform = ProfitLineRules::parseRate($params['line_platform_rate'], 'line_platform_rate', ProfitLineRules::cfg('platform_min'), ProfitLineRules::cfg('platform_max'), 'V4_REDLINE_PLATFORM_RANGE');
            }
            if ($hasDist) {
                $batchDistributor = ProfitLineRules::parseRate($params['distributor_rate'], 'distributor_rate', ProfitLineRules::cfg('distributor_min'), ProfitLineRules::cfg('distributor_max'), 'V4_REDLINE_DISTRIBUTOR_RANGE');
            }
        } catch (ProfitLineException $e) {
            // 批量/统一入参级红线（如统一职人% 61）：逐商户列 blocked（不整批抛错；单商户仍直接抛）
            $items = [];
            foreach ($merIds as $mid) {
                $mer = $this->repo->merchantRow($mid);
                $items[] = [
                    'mer_id' => $mid,
                    'mer' => $mer ? $this->repo->merchantBrief($mer) : ['mer_id' => $mid, 'mer_name' => '', 'contact' => '', 'phone_tail' => ''],
                    'baseline' => [],
                    'proposed' => [],
                    'change_type' => null,
                    'diff' => [],
                    'no_change' => false,
                    'errors' => [$this->redlineError($e)],
                    'blockers' => [],
                    'archive_candidates' => [],
                    'archive_confirmed' => false,
                    'parent_id' => 0,
                    'parent' => null,
                ];
            }
            return ['mode' => 'batch', 'items' => $items, 'all' => $all, 'mer_ids' => $merIds, 'batch_no' => ''];
        }

        $replaceArchive = !empty($params['replace_archive']);
        $items = [];
        foreach ($merIds as $mid) {
            $mer = $this->repo->merchantRow($mid);
            if (!$mer) {
                $items[] = [
                    'mer_id' => $mid,
                    'mer' => ['mer_id' => $mid, 'mer_name' => '', 'contact' => '', 'phone_tail' => ''],
                    'baseline' => [], 'proposed' => [], 'change_type' => null, 'diff' => [],
                    'no_change' => false, 'errors' => [],
                    'blockers' => [['code' => 'V4_MERCHANT_NOT_FOUND', 'error_code' => 'V4_MERCHANT_NOT_FOUND', 'message' => '品牌不存在或已关闭']],
                    'archive_candidates' => [], 'archive_confirmed' => false, 'parent_id' => 0, 'parent' => null,
                ];
                continue;
            }
            $brief = $this->repo->merchantBrief($mer);
            $plan = $this->repo->getPlan($mid);
            $baseline = $this->repo->getBaseline($mid);
            if ($plan['mode'] !== 'new') {
                $items[] = [
                    'mer_id' => $mid, 'mer' => $brief, 'baseline' => $baseline, 'proposed' => $baseline,
                    'change_type' => null, 'diff' => [], 'no_change' => false, 'errors' => [],
                    'blockers' => [['code' => 'V4_MODE_LEGACY_SKIP', 'error_code' => 'V4_MODE_LEGACY_SKIP', 'message' => '旧规则品牌不参与批量调整，请单品牌切换合作线']],
                    'archive_candidates' => [], 'archive_confirmed' => false, 'need_confirm' => false, 'has_pending' => false,
                    'parent_id' => 0, 'parent' => null,
                    'skip_code' => 'V4_MODE_LEGACY_SKIP',
                ];
                continue;
            }
            $errors = [];
            $newBase = $hasBase ? $batchBase : $plan['base_platform_rate'];
            $newLines = [];
            foreach ($baseline['lines'] as $l) {
                $p = $hasLineP ? $batchLinePlatform : ($hasBase ? $newBase : $l['platform_rate']);
                $d = $hasDist ? $batchDistributor : $l['distributor_rate'];
                try {
                    $rates = ProfitLineRules::lineRates($p, $d, [
                        'distributor_uid' => $l['distributor_uid'],
                        'distributor_name' => $l['distributor_name'],
                        'field' => 'lines[' . $l['distributor_uid'] . ']',
                    ]);
                } catch (ProfitLineException $e) {
                    $errors[] = $this->redlineError($e);
                    continue;
                }
                $newLines[] = [
                    'distributor_uid' => $l['distributor_uid'],
                    'distributor_name' => $l['distributor_name'],
                    'platform_rate' => $rates['platform_rate'],
                    'distributor_rate' => $rates['distributor_rate'],
                    'merchant_rate' => $rates['merchant_rate'],
                ];
            }
            $proposed = ['mode' => 'new', 'base_platform_rate' => $newBase, 'lines' => $newLines];
            $type = $errors ? null : ProfitLineRules::changeType($baseline, $proposed);
            $noChange = !$errors && $type === null;
            $diff = ($errors || $noChange) ? [] : ProfitLineRules::buildDiff($baseline, $proposed, $type);
            $blockers = [];
            $archiveCandidates = [];
            $hasPending = false;
            if (!$errors) {
                $old = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $mid)->whereIn('status', [0, 1, 3, 4])
                    ->where('archived', 0)->order('change_id desc')->select()->toArray();
                foreach ($old as $o) {
                    $st = (int)$o['status'];
                    $conflict = in_array($st, [0, 1], true) ? 'pending' : ($st === 3 ? 'revise' : 'rejected');
                    if ($conflict === 'pending') {
                        $hasPending = true;
                    }
                    $archiveCandidates[] = [
                        'change_id' => (int)$o['change_id'],
                        'change_no' => (string)$o['change_no'],
                        'status' => $st,
                        'status_text' => ProfitLineRules::STATUS_TEXT[$st] ?? '',
                        'conflict' => $conflict,
                    ];
                }
                if ($archiveCandidates && !$replaceArchive) {
                    $blockers[] = [
                        'code' => 'V4_ARCHIVE_CONFIRM_REQUIRED',
                        'error_code' => 'V4_ARCHIVE_CONFIRM_REQUIRED',
                        'message' => '存在待审核/待确认/待修改/已拒绝旧记录，需 replace_archive=1 替换归档',
                        'candidates' => $archiveCandidates,
                        'has_pending' => $hasPending,
                        'candidates_count' => count($archiveCandidates),
                    ];
                }
            }
            $needConfirm = !$errors && (bool)$archiveCandidates && !$replaceArchive;
            $items[] = [
                'mer_id' => $mid, 'mer' => $brief, 'baseline' => $baseline, 'proposed' => $proposed,
                'change_type' => $type, 'diff' => $diff, 'no_change' => $noChange,
                'errors' => $errors, 'blockers' => $blockers,
                'archive_candidates' => $archiveCandidates, 'archive_confirmed' => $replaceArchive,
                'need_confirm' => $needConfirm, 'has_pending' => $hasPending,
                'parent_id' => 0, 'parent' => null,
            ];
        }
        return ['mode' => 'batch', 'items' => $items, 'all' => $all, 'mer_ids' => $merIds, 'batch_no' => ''];
    }

    /** POST save（平台提交：单商户 / 批量 / 全部） */
    public function submit(array $params, array $admin): array
    {
        ProfitLineAuth::assertAdmin($admin, 'save');
        $this->expireStale();
        $now = $this->now();
        $actor = $this->adminActor($admin);
        $requestId = trim((string)($params['request_id'] ?? ''));
        // 幂等优先：同 request_id 已存在未归档变更 → 直接返回首次结果（避免被自身生成的 pending 判冲突）
        if ($requestId !== '' && empty($params['all']) && empty($params['mer_ids']) && (int)($params['mer_id'] ?? 0) > 0) {
            $existReq = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', (int)$params['mer_id'])
                ->where('request_id', $requestId)->where('archived', 0)->order('change_id desc')->find();
            if ($existReq) {
                return $this->submitSingleResponse($existReq, [], true);
            }
        }
        $targets = $this->buildTargets($params, false);

        // ---------- 单商户 ----------
        if ($targets['mode'] === 'single') {
            $t = $targets['items'][0];
            $merId = $t['mer_id'];
            if ($t['errors']) {
                $first = $t['errors'][0];
                throw ProfitLineException::fail(
                    $first['error_code'],
                    $first['message'],
                    400,
                    [
                        'distributor_uid' => $first['distributor_uid'] ?? null,
                        'platform_rate' => $first['platform_rate'] ?? null,
                        'distributor_rate' => $first['distributor_rate'] ?? null,
                        'merchant_rate' => $first['merchant_rate'] ?? null,
                        'all_errors' => $t['errors'],
                    ],
                    (string)($first['field'] ?? '')
                );
            }
            if ($t['blockers']) {
                $b = $t['blockers'][0];
                $status = in_array($b['code'], ['V4_PENDING_EXISTS', 'V4_ARCHIVE_CONFIRM_REQUIRED'], true) ? 409 : 400;
                throw ProfitLineException::fail($b['error_code'] ?? $b['code'], $b['message'], $status, $b);
            }
            if ($t['no_change']) {
                throw ProfitLineException::fail('V4_NO_CHANGE', '提交内容与当前生效态一致，没有变化', 400);
            }
            if ($requestId !== '') {
                $exist = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->where('request_id', $requestId)
                    ->where('archived', 0)->order('change_id desc')->find();
                if ($exist) {
                    return $this->submitSingleResponse($exist, [], true);
                }
            }
            try {
                $created = $this->createChange($t, $actor, $now, '', $requestId, $targets['all']);
                return $created['response'];
            } catch (ProfitLineException $e) {
                throw $e;
            } catch (\Throwable $e) {
                if (ProfitLineRules::isDuplicateKey($e)) {
                    throw ProfitLineException::fail('V4_STATE_CONFLICT', '并发冲突：该商户变更状态已变化，请刷新后重试', 409);
                }
                throw $e;
            }
        }

        // ---------- 批量 / 全部 ----------
        $batchNo = $this->newBatchNo();
        $created = [];
        $blocked = [];
        $confirm = [];
        $skipped = [];
        $items = [];
        foreach ($targets['items'] as $t) {
            $mid = $t['mer_id'];
            $briefName = (string)$t['mer']['mer_name'];
            if ($requestId !== '') {
                $exist = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $mid)->where('request_id', $requestId)
                    ->where('archived', 0)->order('change_id desc')->find();
                if ($exist) {
                    $it = [
                        'mer_id' => $mid, 'mer_name' => $briefName,
                        'change_id' => (int)$exist['change_id'], 'change_no' => (string)$exist['change_no'],
                        'change_type' => (string)$exist['change_type'],
                        'status' => (int)$exist['status'], 'status_text' => ProfitLineRules::STATUS_TEXT[(int)$exist['status']] ?? '',
                        'idempotent' => true,
                    ];
                    $created[] = $it;
                    $items[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'ok' => true, 'change_id' => (int)$exist['change_id'], 'change_no' => (string)$exist['change_no'], 'error_code' => '', 'candidates' => [], 'message' => '幂等返回', 'result' => 'created', 'idempotent' => true];
                    continue;
                }
            }
            if (!empty($t['skip_code'])) {
                $msg = $t['blockers'][0]['message'] ?? '跳过';
                $skipped[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'code' => $t['skip_code'], 'message' => $msg];
                $items[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'ok' => false, 'change_id' => 0, 'change_no' => '', 'error_code' => $t['skip_code'], 'candidates' => [], 'message' => $msg, 'result' => 'skipped'];
                continue;
            }
            if ($t['errors']) {
                $first = $t['errors'][0];
                $blocked[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'code' => $first['error_code'], 'message' => $first['message'], 'redlines' => $t['errors']];
                $items[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'ok' => false, 'change_id' => 0, 'change_no' => '', 'error_code' => $first['error_code'], 'candidates' => [], 'message' => $first['message'], 'result' => 'blocked'];
                continue;
            }
            if (!empty($t['need_confirm'])) {
                $cands = $t['archive_candidates'] ?? [];
                $msg = '需替换归档 ' . count($cands) . ' 张旧记录（replace_archive=1）';
                $confirm[] = [
                    'mer_id' => $mid, 'mer_name' => $briefName, 'candidates' => $cands,
                    'has_pending' => !empty($t['has_pending']), 'candidates_count' => count($cands), 'message' => $msg,
                ];
                $items[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'ok' => false, 'change_id' => 0, 'change_no' => '', 'error_code' => 'V4_ARCHIVE_CONFIRM_REQUIRED', 'candidates' => $cands, 'message' => $msg, 'result' => 'confirm'];
                continue;
            }
            if ($t['no_change']) {
                $skipped[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'code' => 'V4_NO_CHANGE', 'message' => '无变化，跳过'];
                $items[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'ok' => false, 'change_id' => 0, 'change_no' => '', 'error_code' => 'V4_NO_CHANGE', 'candidates' => [], 'message' => '无变化，跳过', 'result' => 'skipped'];
                continue;
            }
            try {
                $res = $this->createChange($t, $actor, $now, $batchNo, $requestId, $targets['all']);
                $created[] = $res['item'];
                $items[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'ok' => true, 'change_id' => (int)$res['item']['change_id'], 'change_no' => (string)$res['item']['change_no'], 'error_code' => '', 'candidates' => [], 'message' => '', 'result' => 'created'];
            } catch (ProfitLineException $e) {
                $blocked[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'code' => $e->errorCode, 'message' => $e->getMessage()];
                $items[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'ok' => false, 'change_id' => 0, 'change_no' => '', 'error_code' => $e->errorCode, 'candidates' => $e->data['candidates'] ?? [], 'message' => $e->getMessage(), 'result' => 'blocked'];
            } catch (\Throwable $e) {
                if (ProfitLineRules::isDuplicateKey($e)) {
                    $code = 'V4_STATE_CONFLICT';
                    $msg = '并发冲突：该商户变更状态已变化，请刷新后重试';
                } else {
                    $code = 'V4_STATE_CONFLICT';
                    $msg = '提交失败：' . $e->getMessage();
                }
                $blocked[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'code' => $code, 'message' => $msg];
                $items[] = ['mer_id' => $mid, 'mer_name' => $briefName, 'ok' => false, 'change_id' => 0, 'change_no' => '', 'error_code' => $code, 'candidates' => [], 'message' => $msg, 'result' => 'blocked'];
            }
        }
        return [
            'batch_no' => $batchNo,
            'all' => $targets['all'],
            'created' => $created,
            'blocked' => $blocked,
            'confirm' => $confirm,
            'skipped' => $skipped,
            'items' => $items,
            'counts' => ['created' => count($created), 'blocked' => count($blocked), 'confirm' => count($confirm), 'skipped' => count($skipped)],
        ];
    }

    /** 事务内建单：插入 change + 归档旧记录 + 写日志；返回 response/item */
    private function createChange(array $t, array $actor, string $now, string $batchNo, string $requestId, bool $isAll): array
    {
        $merId = (int)$t['mer_id'];
        $type = (string)$t['change_type'];
        $status = $type === ProfitLineRules::TYPE_PROXY ? ProfitLineRules::STATUS_PENDING_CONFIRM : ProfitLineRules::STATUS_PENDING_AUDIT;
        $sentAt = $status === ProfitLineRules::STATUS_PENDING_CONFIRM ? $now : null;
        $expireAt = $status === ProfitLineRules::STATUS_PENDING_CONFIRM ? $this->expireFrom($now) : null;

        $result = Db::transaction(function () use ($t, $actor, $now, $batchNo, $requestId, $merId, $type, $status, $sentAt, $expireAt) {
            $archiveConfirmed = !empty($t['archive_confirmed']) || !empty($t['parent_id']);
            // 事务内二次校验：0/1/3/4 未归档旧记录 —— 未确认替换则 409；确认则先归档（释放 uk_pending）再建新单
            $conflicts = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)
                ->whereIn('status', [0, 1, 3, 4])->where('archived', 0)->order('change_id desc')->select()->toArray();
            if ($conflicts && !$archiveConfirmed) {
                $cands = [];
                $hasPending = false;
                foreach ($conflicts as $o) {
                    $st = (int)$o['status'];
                    $conflict = in_array($st, [0, 1], true) ? 'pending' : ($st === 3 ? 'revise' : 'rejected');
                    if ($conflict === 'pending') {
                        $hasPending = true;
                    }
                    $cands[] = ['change_id' => (int)$o['change_id'], 'change_no' => (string)$o['change_no'], 'status' => $st, 'status_text' => ProfitLineRules::STATUS_TEXT[$st] ?? '', 'conflict' => $conflict];
                }
                throw ProfitLineException::fail('V4_ARCHIVE_CONFIRM_REQUIRED', '存在待审核/待确认/待修改/已拒绝旧记录，提交将替换归档，请勾选确认（replace_archive=1）', 409, [
                    'candidates' => $cands, 'has_pending' => $hasPending, 'candidates_count' => count($cands),
                ]);
            }
            $archivedOld = [];
            if ($archiveConfirmed) {
                foreach ($conflicts as $o) {
                    $oldId = (int)$o['change_id'];
                    $oldSt = (int)$o['status'];
                    $upd = ['archived' => 1, 'update_time' => $now];
                    if (in_array($oldSt, [0, 1], true)) {
                        $upd['status'] = ProfitLineRules::STATUS_ARCHIVED; // 释放 pending_flag / uk_pending
                    }
                    Db::name(ProfitLineRepository::CHANGE)->where('change_id', $oldId)->where('archived', 0)->update($upd);
                    $archivedOld[] = [
                        'change_id' => $oldId,
                        'change_no' => (string)$o['change_no'],
                        'old_status' => $oldSt,
                        'conflict' => in_array($oldSt, [0, 1], true) ? 'pending' : ($oldSt === 3 ? 'revise' : 'rejected'),
                    ];
                }
            }
            $changeNo = $this->newChangeNo();
            $data = [
                'change_no' => $changeNo,
                'batch_no' => $batchNo,
                'mer_id' => $merId,
                'mer_name' => $t['mer']['mer_name'],
                'change_type' => $type,
                'status' => $status,
                'source' => 'admin',
                'baseline_json' => $this->repo->encodeJson($t['baseline']),
                'proposed_json' => $this->repo->encodeJson($t['proposed']),
                'diff_json' => $this->repo->encodeJson($t['diff']),
                'reason' => mb_substr((string)($t['reason'] ?? ''), 0, 255),
                'operator_id' => (int)$actor['id'],
                'operator_name' => (string)$actor['name'],
                'operator_role' => (string)$actor['role'],
                'submitted_at' => $now,
                'sent_at' => $sentAt,
                'expire_at' => $expireAt,
                'parent_change_id' => (int)($t['parent_id'] ?? 0),
                'request_id' => $requestId,
                'create_time' => $now,
                'update_time' => $now,
            ];
            $changeId = (int)Db::name(ProfitLineRepository::CHANGE)->insertGetId($data);
            // 回填 archived_by_change_id + 留痕（旧单号/新单号/actor）
            $archiveIds = [];
            foreach ($archivedOld as $ao) {
                $archiveIds[] = $ao['change_id'];
                Db::name(ProfitLineRepository::CHANGE)->where('change_id', $ao['change_id'])
                    ->update(['archived_by_change_id' => $changeId, 'update_time' => $now]);
                $this->log($merId, $ao['change_id'], 'archive', $actor, [
                    'old_change_id' => $ao['change_id'],
                    'old_change_no' => $ao['change_no'],
                    'old_status' => $ao['old_status'],
                    'conflict' => $ao['conflict'],
                    'new_change_id' => $changeId,
                    'new_change_no' => $changeNo,
                    'batch_no' => $batchNo,
                ]);
            }
            $this->log($merId, $changeId, 'submit', $actor, [
                'change_type' => $type,
                'status' => $status,
                'human' => $t['diff']['human'] ?? [],
                'reason' => $t['reason'] ?? '',
                'batch_no' => $batchNo,
                'archived_ids' => $archiveIds,
            ]);
            return ['change_id' => $changeId, 'change_no' => $changeNo, 'status' => $status, 'archived_ids' => $archiveIds];
        });

        $item = [
            'mer_id' => $merId,
            'mer_name' => $t['mer']['mer_name'],
            'change_id' => (int)$result['change_id'],
            'change_no' => $result['change_no'],
            'change_type' => $type,
            'change_type_text' => ProfitLineRules::TYPE_TEXT[$type] ?? '',
            'status' => (int)$result['status'],
            'status_text' => ProfitLineRules::STATUS_TEXT[(int)$result['status']] ?? '',
            'batch_no' => $batchNo,
            'sent_at' => $sentAt,
            'expire_at' => $expireAt,
        ];
        $response = array_merge($item, [
            'summary' => $t['diff']['summary'] ?? [],
            'human' => $t['diff']['human'] ?? [],
            'archived_ids' => $result['archived_ids'],
            'idempotent' => false,
        ]);
        return ['response' => $response, 'item' => $item];
    }

    private function submitSingleResponse(array $row, array $archivedIds, bool $idempotent): array
    {
        $diff = $this->decode($row['diff_json'] ?? '');
        $type = (string)$row['change_type'];
        return [
            'mer_id' => (int)$row['mer_id'],
            'mer_name' => (string)$row['mer_name'],
            'change_id' => (int)$row['change_id'],
            'change_no' => (string)$row['change_no'],
            'change_type' => $type,
            'change_type_text' => ProfitLineRules::TYPE_TEXT[$type] ?? '',
            'status' => (int)$row['status'],
            'status_text' => ProfitLineRules::STATUS_TEXT[(int)$row['status']] ?? '',
            'batch_no' => (string)($row['batch_no'] ?? ''),
            'sent_at' => $row['sent_at'] ?? null,
            'expire_at' => $row['expire_at'] ?? null,
            'summary' => $diff['summary'] ?? [],
            'human' => $diff['human'] ?? [],
            'archived_ids' => $archivedIds,
            'idempotent' => $idempotent,
        ];
    }

    // ==================================================================
    // 超管审核 / 撤回 / 催办 / 回退
    // ==================================================================

    /** POST audit（超管：通过/退回；回退单通过即生效） */
    public function audit(array $params, array $admin): array
    {
        ProfitLineAuth::assertAdmin($admin, 'audit');
        $this->expireStale();
        $changeId = (int)($params['change_id'] ?? 0);
        if ($changeId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 change_id', 400, [], 'change_id');
        }
        $approve = (int)($params['approve'] ?? -1);
        if (!in_array($approve, [0, 1], true)) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', 'approve 只能为 1（通过）或 0（退回）', 400, [], 'approve');
        }
        $remark = mb_substr(trim((string)($params['remark'] ?? '')), 0, 255);
        $row = $this->loadChange($changeId);
        $this->assertNotArchived($row);
        $now = $this->now();
        $actor = $this->adminActor($admin);
        $type = (string)$row['change_type'];
        if ((int)$row['status'] !== ProfitLineRules::STATUS_PENDING_AUDIT) {
            throw ProfitLineException::fail('V4_STATE_CONFLICT', '该变更单当前状态不可审核（' . (ProfitLineRules::STATUS_TEXT[(int)$row['status']] ?? '') . '）', 409, [
                'change_id' => $changeId, 'status' => (int)$row['status'],
            ]);
        }
        if ($approve === 0 && $remark === '') {
            throw ProfitLineException::fail('V4_REASON_REQUIRED', '退回/驳回须填写原因', 400, [], 'remark');
        }

        if ($approve === 1 && $type === ProfitLineRules::TYPE_ROLLBACK) {
            // 回退：超管确认即生效（无需商户确认）
            $res = Db::transaction(function () use ($row, $changeId, $admin, $actor, $now, $remark) {
                $affected = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)
                    ->where('status', ProfitLineRules::STATUS_PENDING_AUDIT)->update([
                        'status' => ProfitLineRules::STATUS_EFFECTIVE,
                        'audited_by' => (int)$admin['admin_id'],
                        'audited_by_name' => (string)$admin['account'],
                        'audited_at' => $now,
                        'audit_remark' => $remark,
                        'confirmed_by' => (int)$admin['admin_id'],
                        'confirmed_by_name' => (string)$admin['account'],
                        'confirmed_at' => $now,
                        'confirm_source' => 'admin',
                        'effective_at' => $now,
                        'update_time' => $now,
                    ]);
                if ($affected !== 1) {
                    throw ProfitLineException::fail('V4_STATE_CONFLICT', '状态已变化，请刷新后重试', 409, ['change_id' => $changeId]);
                }
                $merId = (int)$row['mer_id'];
                $plan = $this->repo->getPlan($merId);
                $legacy = $this->repo->legacyRates($merId);
                // 回退只切 mode=legacy；线表保留不删（legacy 下不读）；历史快照不变
                Db::name(ProfitLineRepository::PLAN)->where('mer_id', $merId)->update([
                    'mode' => 'legacy',
                    'mode_changed_at' => $now,
                    'effective_change_id' => $changeId,
                    'operator_id' => (int)$admin['admin_id'],
                    'confirmed_by' => (int)$admin['admin_id'],
                    'confirmed_at' => $now,
                    'update_time' => $now,
                ]);
                $this->log($merId, $changeId, 'audit_pass', $actor, ['approve' => 1, 'remark' => $remark, 'mode' => 'legacy', 'legacy' => $legacy]);
                $this->log($merId, $changeId, 'rollback', $actor, ['to' => 'legacy', 'legacy' => $legacy, 'remark' => $remark]);
                return ['mer_id' => $merId, 'legacy' => $legacy];
            });
            return [
                'change_id' => $changeId,
                'status' => ProfitLineRules::STATUS_EFFECTIVE,
                'status_text' => '已生效',
                'mode' => 'legacy',
                'effective_at' => $now,
                'legacy' => $res['legacy'],
            ];
        }

        // 平台单/代录单：审核
        $res = Db::transaction(function () use ($row, $changeId, $admin, $actor, $now, $approve, $remark, $type) {
            if ($approve === 1) {
                $up = [
                    'status' => ProfitLineRules::STATUS_PENDING_CONFIRM,
                    'audited_by' => (int)$admin['admin_id'],
                    'audited_by_name' => (string)$admin['account'],
                    'audited_at' => $now,
                    'audit_remark' => $remark,
                    'sent_at' => $now,
                    'expire_at' => $this->expireFrom($now),
                    'update_time' => $now,
                ];
                $affected = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)
                    ->where('status', ProfitLineRules::STATUS_PENDING_AUDIT)->update($up);
                if ($affected !== 1) {
                    throw ProfitLineException::fail('V4_STATE_CONFLICT', '状态已变化，请刷新后重试', 409, ['change_id' => $changeId]);
                }
                $this->log((int)$row['mer_id'], $changeId, 'audit_pass', $actor, ['approve' => 1, 'remark' => $remark, 'sent_at' => $now]);
                return ['status' => ProfitLineRules::STATUS_PENDING_CONFIRM, 'sent_at' => $now, 'expire_at' => $up['expire_at']];
            }
            $newStatus = $type === ProfitLineRules::TYPE_ROLLBACK ? ProfitLineRules::STATUS_REJECTED : ProfitLineRules::STATUS_PENDING_REVISE;
            $affected = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)
                ->where('status', ProfitLineRules::STATUS_PENDING_AUDIT)->update([
                    'status' => $newStatus,
                    'audited_by' => (int)$admin['admin_id'],
                    'audited_by_name' => (string)$admin['account'],
                    'audited_at' => $now,
                    'audit_remark' => $remark,
                    'update_time' => $now,
                ]);
            if ($affected !== 1) {
                throw ProfitLineException::fail('V4_STATE_CONFLICT', '状态已变化，请刷新后重试', 409, ['change_id' => $changeId]);
            }
            $this->log((int)$row['mer_id'], $changeId, 'audit_reject', $actor, ['approve' => 0, 'remark' => $remark]);
            return ['status' => $newStatus];
        });
        return [
            'change_id' => $changeId,
            'status' => (int)$res['status'],
            'status_text' => ProfitLineRules::STATUS_TEXT[(int)$res['status']] ?? '',
            'sent_at' => $res['sent_at'] ?? null,
            'expire_at' => $res['expire_at'] ?? null,
            'audit_remark' => $remark,
        ];
    }

    /** POST withdraw（0/1 → 5） */
    public function withdraw(array $params, array $admin): array
    {
        ProfitLineAuth::assertAdmin($admin, 'withdraw');
        $changeId = (int)($params['change_id'] ?? 0);
        if ($changeId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 change_id', 400, [], 'change_id');
        }
        $row = $this->loadChange($changeId);
        $this->assertNotArchived($row);
        if (!in_array((int)$row['status'], [0, 1], true)) {
            throw ProfitLineException::fail('V4_CANNOT_WITHDRAW', '仅待审核/待商户确认状态可撤回', 409, ['change_id' => $changeId, 'status' => (int)$row['status']]);
        }
        $now = $this->now();
        $actor = $this->adminActor($admin);
        $reason = mb_substr(trim((string)($params['reason'] ?? '')), 0, 255);
        $affected = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)
            ->whereIn('status', [0, 1])->update(['status' => ProfitLineRules::STATUS_WITHDRAWN, 'update_time' => $now]);
        if ($affected !== 1) {
            throw ProfitLineException::fail('V4_STATE_CONFLICT', '状态已变化，请刷新后重试', 409, ['change_id' => $changeId]);
        }
        $this->log((int)$row['mer_id'], $changeId, 'withdraw', $actor, ['reason' => $reason, 'from_status' => (int)$row['status']]);
        return ['change_id' => $changeId, 'status' => ProfitLineRules::STATUS_WITHDRAWN, 'status_text' => '已撤回'];
    }

    /** POST remind（催办 + 话术；限频 30 分钟） */
    public function remind(array $params, array $admin): array
    {
        ProfitLineAuth::assertAdmin($admin, 'remind');
        $this->expireStale();
        $changeId = (int)($params['change_id'] ?? 0);
        if ($changeId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 change_id', 400, [], 'change_id');
        }
        $row = $this->loadChange($changeId);
        $this->assertNotArchived($row);
        if ((int)$row['status'] !== ProfitLineRules::STATUS_PENDING_CONFIRM) {
            throw ProfitLineException::fail('V4_URGE_NOT_ALLOWED', '仅待商户确认的变更可催办', 409, ['change_id' => $changeId, 'status' => (int)$row['status']]);
        }
        $now = $this->now();
        if (!empty($row['last_urge_at']) && strtotime($now) - strtotime((string)$row['last_urge_at']) < 1800) {
            $next = date('Y-m-d H:i:s', strtotime((string)$row['last_urge_at']) + 1800);
            throw ProfitLineException::fail('V4_URGE_TOO_FREQUENT', '催办过于频繁，请 30 分钟后再试', 429, ['next_allowed_at' => $next]);
        }
        $actor = $this->adminActor($admin);
        $newCount = (int)$row['urge_count'] + 1;
        $affected = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)
            ->where('status', ProfitLineRules::STATUS_PENDING_CONFIRM)->where('urge_count', (int)$row['urge_count'])
            ->update(['urge_count' => $newCount, 'last_urge_at' => $now, 'update_time' => $now]);
        if ($affected !== 1) {
            throw ProfitLineException::fail('V4_STATE_CONFLICT', '状态已变化，请刷新后重试', 409, ['change_id' => $changeId]);
        }
        $diff = $this->decode($row['diff_json'] ?? '');
        $url = '/meishida/profit-more/confirm?change=' . $changeId;
        $script = ProfitLineRules::changeScript($row, $diff, $url);
        $this->log((int)$row['mer_id'], $changeId, 'remind', $actor, ['urge_count' => $newCount, 'script' => $script]);
        return [
            'change_id' => $changeId,
            'urge_count' => $newCount,
            'last_urge_at' => $now,
            'expire_at' => $row['expire_at'] ?? null,
            'script' => $script,
            'confirm_url' => $url,
        ];
    }

    /** POST rollback（运营发起回退；需超管确认） */
    public function rollback(array $params, array $admin): array
    {
        ProfitLineAuth::assertAdmin($admin, 'rollback');
        $this->expireStale();
        $merId = (int)($params['mer_id'] ?? 0);
        if ($merId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '请选择商户', 400, [], 'mer_id');
        }
        $reason = mb_substr(trim((string)($params['reason'] ?? '')), 0, 255);
        if ($reason === '') {
            throw ProfitLineException::fail('V4_REASON_REQUIRED', '回退旧规则须填写原因', 400, [], 'reason');
        }
        $mer = $this->repo->merchantRow($merId);
        if (!$mer) {
            throw ProfitLineException::fail('V4_MERCHANT_NOT_FOUND', '商户不存在或已关闭', 404, [], 'mer_id');
        }
        $plan = $this->repo->getPlan($merId);
        $brief = $this->repo->merchantBrief($mer);
        if ($plan['mode'] !== 'new' || $plan['legacy_ever'] !== 1) {
            throw ProfitLineException::fail('V4_ROLLBACK_NOT_AVAILABLE', '仅曾按旧规则运行且当前为合作线的商户可回退旧规则', 400, [], 'mer_id');
        }
        if (Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->whereIn('status', [0, 1])->where('archived', 0)->count() > 0) {
            throw ProfitLineException::fail('V4_PENDING_EXISTS', '该商户有待处理变更，请先处理后再发起回退', 409);
        }
        $baseline = $this->repo->getBaseline($merId);
        $proposed = [
            'mode' => 'legacy',
            'base_platform_rate' => $plan['base_platform_rate'],
            'lines' => array_map(function ($l) {
                return [
                    'distributor_uid' => $l['distributor_uid'],
                    'distributor_name' => $l['distributor_name'],
                    'platform_rate' => $l['platform_rate'],
                    'distributor_rate' => $l['distributor_rate'],
                    'merchant_rate' => $l['merchant_rate'],
                ];
            }, $baseline['lines']),
        ];
        $diff = ProfitLineRules::buildDiff($baseline, $proposed, ProfitLineRules::TYPE_ROLLBACK);
        $now = $this->now();
        $actor = $this->adminActor($admin);
        $requestId = trim((string)($params['request_id'] ?? ''));
        if ($requestId !== '') {
            $exist = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->where('request_id', $requestId)->where('archived', 0)->find();
            if ($exist) {
                return $this->submitSingleResponse($exist, [], true);
            }
        }
        try {
            $changeId = Db::transaction(function () use ($merId, $brief, $baseline, $proposed, $diff, $reason, $actor, $now, $requestId) {
                if (Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->whereIn('status', [0, 1])->where('archived', 0)->count() > 0) {
                    throw ProfitLineException::fail('V4_PENDING_EXISTS', '该商户有待处理变更', 409);
                }
                $no = $this->newChangeNo();
                $id = (int)Db::name(ProfitLineRepository::CHANGE)->insertGetId([
                    'change_no' => $no,
                    'batch_no' => '',
                    'mer_id' => $merId,
                    'mer_name' => $brief['mer_name'],
                    'change_type' => ProfitLineRules::TYPE_ROLLBACK,
                    'status' => ProfitLineRules::STATUS_PENDING_AUDIT,
                    'source' => 'admin',
                    'baseline_json' => $this->repo->encodeJson($baseline),
                    'proposed_json' => $this->repo->encodeJson($proposed),
                    'diff_json' => $this->repo->encodeJson($diff),
                    'reason' => $reason,
                    'operator_id' => (int)$actor['id'],
                    'operator_name' => (string)$actor['name'],
                    'operator_role' => (string)$actor['role'],
                    'submitted_at' => $now,
                    'request_id' => $requestId,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                $this->log($merId, $id, 'submit', $actor, ['change_type' => ProfitLineRules::TYPE_ROLLBACK, 'reason' => $reason, 'human' => $diff['human']]);
                return $id;
            });
        } catch (\Throwable $e) {
            if (ProfitLineRules::isDuplicateKey($e)) {
                throw ProfitLineException::fail('V4_PENDING_EXISTS', '该商户有待处理变更，请先处理后再发起回退', 409);
            }
            throw $e;
        }
        $row = $this->loadChange($changeId);
        $resp = $this->submitSingleResponse($row, [], false);
        $resp['change_type'] = ProfitLineRules::TYPE_ROLLBACK;
        $resp['change_type_text'] = ProfitLineRules::TYPE_TEXT[ProfitLineRules::TYPE_ROLLBACK];
        $resp['status'] = ProfitLineRules::STATUS_PENDING_AUDIT;
        $resp['status_text'] = ProfitLineRules::STATUS_TEXT[ProfitLineRules::STATUS_PENDING_AUDIT];
        return $resp;
    }

    // ==================================================================
    // 商户确认 / 拒绝 / 要求修改 / 已读 / 回执
    // ==================================================================

    private function assertMerchantChange(array $change, array $merchant): void
    {
        if ((int)$change['mer_id'] !== (int)$merchant['mer_id']) {
            throw ProfitLineException::fail('V4_CHANGE_NOT_FOUND', '变更单不存在', 404);
        }
    }

    private function normalizeConfirm(?array $row): ?array
    {
        if (!$row) {
            return null;
        }
        return [
            'confirm_id' => (int)$row['confirm_id'],
            'change_id' => (int)$row['change_id'],
            'action' => (string)$row['action'],
            'action_text' => ['agree' => '已同意', 'reject' => '已拒绝', 'revise' => '要求修改'][$row['action']] ?? (string)$row['action'],
            'reason' => (string)($row['reason'] ?? ''),
            'revise_target' => (string)($row['revise_target'] ?? ''),
            'expected_platform_rate' => $row['expected_platform_rate'] !== null ? ProfitLineRules::rateNum($row['expected_platform_rate']) : null,
            'expected_platform_rates' => $this->decode($row['expected_platform_rates_json'] ?? ''),
            'confirmer_uid' => (int)($row['confirmer_uid'] ?? 0),
            'confirmer_name' => (string)($row['confirmer_name'] ?? ''),
            'confirmer_account' => (string)($row['confirmer_account'] ?? ''),
            'source' => (string)($row['source'] ?? ''),
            'create_time' => $row['create_time'] ?? null,
        ];
    }

    /** POST confirm（商户主账号：agree / reject / revise） */
    public function confirm(array $params, array $merchant): array
    {
        ProfitLineAuth::assertMerchant($merchant, 'confirm');
        $this->expireStale();
        $changeId = (int)($params['change_id'] ?? 0);
        if ($changeId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 change_id', 400, [], 'change_id');
        }
        $row = $this->loadChange($changeId);
        $this->assertMerchantChange($row, $merchant);
        $this->assertNotArchived($row);
        $action = (string)($params['action'] ?? '');
        if (!in_array($action, ['agree', 'reject', 'revise'], true)) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', 'action 只能为 agree / reject / revise', 400, [], 'action');
        }
        $now = $this->now();
        $actor = $this->merchantActor($merchant);
        $merId = (int)$merchant['mer_id'];
        $status = (int)$row['status'];

        // 幂等：已生效且本次 agree
        if ($status === ProfitLineRules::STATUS_EFFECTIVE) {
            if ($action === 'agree') {
                $conf = Db::name(ProfitLineRepository::CONFIRM)->where('change_id', $changeId)->find();
                if ($conf && $conf['action'] === 'agree') {
                    return [
                        'change_id' => $changeId,
                        'status' => ProfitLineRules::STATUS_EFFECTIVE,
                        'status_text' => '已生效',
                        'effective_at' => $row['effective_at'] ?? null,
                        'receipt' => $this->receiptPayload($row, $conf),
                        'idempotent' => true,
                    ];
                }
            }
            throw ProfitLineException::fail('V4_NOT_PENDING_CONFIRM', '该变更单已生效/已处理，不可再确认', 409, ['change_id' => $changeId, 'status' => $status]);
        }
        if ($status === ProfitLineRules::STATUS_EXPIRED) {
            throw ProfitLineException::fail('V4_CHANGE_EXPIRED', '该变更单已过期，请平台重新提交', 409, ['change_id' => $changeId]);
        }
        if ($status !== ProfitLineRules::STATUS_PENDING_CONFIRM) {
            throw ProfitLineException::fail('V4_NOT_PENDING_CONFIRM', '该变更单当前状态不可确认（' . (ProfitLineRules::STATUS_TEXT[$status] ?? '') . '）', 409, ['change_id' => $changeId, 'status' => $status]);
        }
        if (!empty($row['expire_at']) && strtotime((string)$row['expire_at']) < strtotime($now)) {
            $this->expireOne($changeId, $now);
            throw ProfitLineException::fail('V4_CHANGE_EXPIRED', '该变更单已过期，请平台重新提交', 409, ['change_id' => $changeId]);
        }

        $diff = $this->decode($row['diff_json'] ?? '');
        $snapshot = $this->repo->encodeJson(['diff' => $diff, 'confirmed_at' => $now, 'change_no' => $row['change_no']]);

        // 参数校验
        $reason = mb_substr(trim((string)($params['reason'] ?? '')), 0, 255);
        $reviseTarget = (string)($params['revise_target'] ?? '');
        $expectedRate = null;
        $expectedRates = [];
        if ($action === 'reject' || $action === 'revise') {
            if ($reason === '') {
                throw ProfitLineException::fail('V4_REASON_REQUIRED', $action === 'reject' ? '拒绝须填写原因' : '要求修改须填写原因', 400, [], 'reason');
            }
        }
        if ($action === 'revise') {
            $expectedRateRaw = $params['expected_platform_rate'] ?? null;
            $expectedRatesRaw = $params['expected_platform_rates'] ?? null;
            if ($expectedRateRaw !== null && $expectedRateRaw !== '') {
                try {
                    $expectedRate = ProfitLineRules::parseRate($expectedRateRaw, 'expected_platform_rate', 0, ProfitLineRules::cfg('platform_max'), 'V4_EXPECTED_RATE_INVALID');
                } catch (ProfitLineException $e) {
                    throw ProfitLineException::fail('V4_EXPECTED_RATE_INVALID', '期望平台分润佣金须为 0–20% 的数字', 400, ['value' => $expectedRateRaw], 'expected_platform_rate');
                }
            }
            if (is_array($expectedRatesRaw)) {
                if (isset($expectedRatesRaw['natural']) && $expectedRatesRaw['natural'] !== '' && $expectedRatesRaw['natural'] !== null) {
                    $expectedRates['natural'] = ProfitLineRules::parseRate($expectedRatesRaw['natural'], 'expected_platform_rates.natural', 0, ProfitLineRules::cfg('platform_max'), 'V4_EXPECTED_RATE_INVALID');
                }
                if (isset($expectedRatesRaw['lines']) && is_array($expectedRatesRaw['lines'])) {
                    $linesMap = [];
                    foreach ($expectedRatesRaw['lines'] as $uid => $rate) {
                        $uid = (int)$uid;
                        if ($uid <= 0) {
                            continue;
                        }
                        $linesMap[(string)$uid] = ProfitLineRules::parseRate($rate, 'expected_platform_rates.lines.' . $uid, 0, ProfitLineRules::cfg('platform_max'), 'V4_EXPECTED_RATE_INVALID');
                    }
                    if ($linesMap) {
                        $expectedRates['lines'] = $linesMap;
                    }
                }
            }
            if ($expectedRate === null && !$expectedRates) {
                throw ProfitLineException::fail('V4_EXPECTED_RATE_INVALID', '要求修改请填写期望平台分润佣金（0–20%）或按线期望比例', 400, [], 'expected_platform_rate');
            }
            if ($reviseTarget === '') {
                $reviseTarget = 'all';
            }
            if (!preg_match('/^(all|natural|line:\d+)$/', $reviseTarget)) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', 'revise_target 只能为 all / natural / line:<uid>', 400, [], 'revise_target');
            }
        }

        // 生效/处理（事务 + CAS）
        if ($action === 'agree') {
            $result = Db::transaction(function () use ($row, $changeId, $merId, $merchant, $actor, $now, $snapshot, $diff, $reason, $reviseTarget, $expectedRate, $expectedRates) {
                $affected = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)
                    ->where('status', ProfitLineRules::STATUS_PENDING_CONFIRM)->update([
                        'status' => ProfitLineRules::STATUS_EFFECTIVE,
                        'confirmed_by' => (int)$merchant['admin_id'],
                        'confirmed_by_name' => (string)$merchant['name'],
                        'confirmed_at' => $now,
                        'confirm_source' => (string)$merchant['source'],
                        'effective_at' => $now,
                        'merchant_reply' => '',
                        'update_time' => $now,
                    ]);
                if ($affected !== 1) {
                    throw ProfitLineException::fail('V4_STATE_CONFLICT', '状态已变化，请刷新后重试', 409, ['change_id' => $changeId]);
                }
                $proposed = $this->decode($row['proposed_json'] ?? '');
                $this->repo->applyProposed($merId, $proposed, $changeId, $actor, $now, (int)$merchant['admin_id']);
                $conf = $this->insertConfirm($row, 'agree', $reason, $reviseTarget, $expectedRate, $expectedRates, $merchant, $now, $snapshot);
                $this->log($merId, $changeId, 'confirm_agree', $actor, ['human' => $diff['human'] ?? [], 'effective_at' => $now]);
                return ['conf' => $conf];
            });
            return [
                'change_id' => $changeId,
                'status' => ProfitLineRules::STATUS_EFFECTIVE,
                'status_text' => '已生效',
                'effective_at' => $now,
                'receipt' => $this->receiptPayload($this->loadChange($changeId), $result['conf']),
                'idempotent' => false,
            ];
        }

        if ($action === 'reject') {
            $conf = Db::transaction(function () use ($row, $changeId, $merchant, $actor, $now, $reason, $reviseTarget, $expectedRate, $expectedRates, $snapshot) {
                $affected = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)
                    ->where('status', ProfitLineRules::STATUS_PENDING_CONFIRM)->update([
                        'status' => ProfitLineRules::STATUS_REJECTED,
                        'confirmed_by' => (int)$merchant['admin_id'],
                        'confirmed_by_name' => (string)$merchant['name'],
                        'confirmed_at' => $now,
                        'confirm_source' => (string)$merchant['source'],
                        'merchant_reply' => $reason,
                        'update_time' => $now,
                    ]);
                if ($affected !== 1) {
                    throw ProfitLineException::fail('V4_STATE_CONFLICT', '状态已变化，请刷新后重试', 409, ['change_id' => $changeId]);
                }
                $conf = $this->insertConfirm($row, 'reject', $reason, '', null, [], $merchant, $now, $snapshot);
                $this->log((int)$row['mer_id'], $changeId, 'confirm_reject', $actor, ['reason' => $reason]);
                return $conf;
            });
            return [
                'change_id' => $changeId,
                'status' => ProfitLineRules::STATUS_REJECTED,
                'status_text' => '已拒绝',
                'receipt' => $this->receiptPayload($this->loadChange($changeId), $conf),
                'idempotent' => false,
            ];
        }

        // revise
        $conf = Db::transaction(function () use ($row, $changeId, $merchant, $actor, $now, $reason, $reviseTarget, $expectedRate, $expectedRates, $snapshot) {
            $expectedJson = $expectedRates ? $this->repo->encodeJson($expectedRates) : '';
            $affected = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)
                ->where('status', ProfitLineRules::STATUS_PENDING_CONFIRM)->update([
                    'status' => ProfitLineRules::STATUS_PENDING_REVISE,
                    'confirmed_by' => (int)$merchant['admin_id'],
                    'confirmed_by_name' => (string)$merchant['name'],
                    'confirmed_at' => $now,
                    'confirm_source' => (string)$merchant['source'],
                    'merchant_reply' => $reason,
                    'revise_target' => $reviseTarget,
                    'expected_platform_rate' => $expectedRate,
                    'expected_platform_rates_json' => $expectedJson,
                    'update_time' => $now,
                ]);
            if ($affected !== 1) {
                throw ProfitLineException::fail('V4_STATE_CONFLICT', '状态已变化，请刷新后重试', 409, ['change_id' => $changeId]);
            }
            $conf = $this->insertConfirm($row, 'revise', $reason, $reviseTarget, $expectedRate, $expectedRates, $merchant, $now, $snapshot);
            $this->log((int)$row['mer_id'], $changeId, 'confirm_revise', $actor, [
                'reason' => $reason, 'revise_target' => $reviseTarget,
                'expected_platform_rate' => $expectedRate, 'expected_platform_rates' => $expectedRates,
            ]);
            return $conf;
        });
        return [
            'change_id' => $changeId,
            'status' => ProfitLineRules::STATUS_PENDING_REVISE,
            'status_text' => '待修改',
            'receipt' => $this->receiptPayload($this->loadChange($changeId), $conf),
            'idempotent' => false,
        ];
    }

    private function insertConfirm(array $row, string $action, string $reason, string $reviseTarget, ?float $expectedRate, array $expectedRates, array $merchant, string $now, string $snapshot, string $clientIp = '', string $clientUa = ''): array
    {
        $changeId = (int)$row['change_id'];
        try {
            $data = [
                'change_id' => $changeId,
                'mer_id' => (int)$row['mer_id'],
                'action' => $action,
                'reason' => $reason,
                'revise_target' => $reviseTarget,
                'expected_platform_rate' => $expectedRate,
                'expected_platform_rates_json' => $expectedRates ? $this->repo->encodeJson($expectedRates) : '',
                'confirmer_uid' => (int)$merchant['admin_id'],
                'confirmer_name' => (string)$merchant['name'],
                'confirmer_account' => (string)$merchant['account'],
                'source' => (string)$merchant['source'],
                'ip' => $clientIp,
                'ua' => mb_substr($clientUa, 0, 255),
                'snapshot_json' => $snapshot,
                'create_time' => $now,
            ];
            $id = (int)Db::name(ProfitLineRepository::CONFIRM)->insertGetId($data);
            $data['confirm_id'] = $id;
            return $data;
        } catch (\Throwable $e) {
            if (ProfitLineRules::isDuplicateKey($e)) {
                $exist = Db::name(ProfitLineRepository::CONFIRM)->where('change_id', $changeId)->find();
                if ($exist) {
                    return $exist;
                }
            }
            throw $e;
        }
    }

    private function expireOne(int $changeId, string $now): void
    {
        $affected = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)
            ->where('status', ProfitLineRules::STATUS_PENDING_CONFIRM)->update([
                'status' => ProfitLineRules::STATUS_EXPIRED, 'update_time' => $now,
            ]);
        if ($affected === 1) {
            $row = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)->find();
            if ($row) {
                $this->log((int)$row['mer_id'], $changeId, 'expire', ['type' => 'system', 'id' => 0, 'name' => 'system', 'role' => 'system'], ['expire_at' => $row['expire_at'] ?? null]);
            }
        }
    }

    /** 惰性过期：待商户确认且已过期 → 6（仅清理待确认，不改已生效） */
    public function expireStale(): int
    {
        $now = $this->now();
        $rows = Db::name(ProfitLineRepository::CHANGE)->where('status', ProfitLineRules::STATUS_PENDING_CONFIRM)
            ->whereNotNull('expire_at')->where('expire_at', '<', $now)->select()->toArray();
        $n = 0;
        foreach ($rows as $r) {
            $affected = Db::name(ProfitLineRepository::CHANGE)->where('change_id', (int)$r['change_id'])
                ->where('status', ProfitLineRules::STATUS_PENDING_CONFIRM)->update([
                    'status' => ProfitLineRules::STATUS_EXPIRED, 'update_time' => $now,
                ]);
            if ($affected === 1) {
                $n++;
                $this->log((int)$r['mer_id'], (int)$r['change_id'], 'expire', ['type' => 'system', 'id' => 0, 'name' => 'system', 'role' => 'system'], ['expire_at' => $r['expire_at'] ?? null]);
            }
        }
        return $n;
    }

    private function receiptPayload(array $row, array $conf): array
    {
        $diff = $this->decode($row['diff_json'] ?? '');
        $snap = $this->decode($conf['snapshot_json'] ?? '');
        return [
            'change_id' => (int)$row['change_id'],
            'change_no' => (string)$row['change_no'],
            'mer_id' => (int)$row['mer_id'],
            'mer_name' => (string)$row['mer_name'],
            'action' => (string)$conf['action'],
            'action_text' => ['agree' => '已同意', 'reject' => '已拒绝', 'revise' => '要求修改'][$conf['action']] ?? (string)$conf['action'],
            'reason' => (string)($conf['reason'] ?? ''),
            'revise_target' => (string)($conf['revise_target'] ?? ''),
            'expected_platform_rate' => $conf['expected_platform_rate'] !== null ? ProfitLineRules::rateNum($conf['expected_platform_rate']) : null,
            'expected_platform_rates' => $this->decode($conf['expected_platform_rates_json'] ?? ''),
            'confirmer_name' => (string)($conf['confirmer_name'] ?? ''),
            'confirmed_at' => $row['confirmed_at'] ?? ($conf['create_time'] ?? null),
            'source' => (string)($conf['source'] ?? ''),
            'snapshot' => $snap['diff'] ?? $diff,
        ];
    }

    /** GET receipt（商户回执） */
    public function receipt(array $params, array $merchant): array
    {
        ProfitLineAuth::assertMerchant($merchant, 'view');
        $changeId = (int)($params['change_id'] ?? 0);
        if ($changeId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 change_id', 400, [], 'change_id');
        }
        $row = $this->loadChange($changeId);
        $this->assertMerchantChange($row, $merchant);
        $conf = Db::name(ProfitLineRepository::CONFIRM)->where('change_id', $changeId)->find();
        if (!$conf) {
            throw ProfitLineException::fail('V4_NOT_FOUND', '暂无确认记录', 404);
        }
        return $this->receiptPayload($row, $conf);
    }

    /** 记已读（商户打开确认卡） */
    public function markRead(int $changeId, array $merchant): array
    {
        ProfitLineAuth::assertMerchant($merchant, 'view');
        $row = Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)->where('mer_id', (int)$merchant['mer_id'])->find();
        if (!$row) {
            throw ProfitLineException::fail('V4_CHANGE_NOT_FOUND', '变更单不存在', 404);
        }
        // 员工只读：不记已读
        if (!ProfitLineAuth::merchantIsOwner($merchant)) {
            return ['change_id' => $changeId, 'read_at' => $row['read_at'] ?? null];
        }
        if ((int)$row['status'] === ProfitLineRules::STATUS_PENDING_CONFIRM && empty($row['read_at'])) {
            $now = $this->now();
            Db::name(ProfitLineRepository::CHANGE)->where('change_id', $changeId)->whereNull('read_at')
                ->update(['read_at' => $now, 'update_time' => $now]);
            $row['read_at'] = $now;
        }
        return ['change_id' => $changeId, 'read_at' => $row['read_at'] ?? null];
    }

    // ==================================================================
    // 商户主账号直改（职人%/新增线/删除线 → 即生效+留痕）
    // ==================================================================

    public function merchantSave(array $params, array $merchant): array
    {
        ProfitLineAuth::assertMerchant($merchant, 'edit');
        $this->expireStale();
        $merId = (int)$merchant['mer_id'];
        $mer = $this->repo->merchantRow($merId);
        if (!$mer) {
            throw ProfitLineException::fail('V4_MERCHANT_NOT_FOUND', '商户不存在或已关闭', 404);
        }
        $brief = $this->repo->merchantBrief($mer);
        $plan = $this->repo->getPlan($merId);
        if ($plan['mode'] !== 'new') {
            throw ProfitLineException::fail('V4_MODE_LEGACY', '当前为旧规则，暂不支持直接调整；请等待平台切换合作线', 409);
        }
        $pending = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->whereIn('status', [0, 1])->where('archived', 0)->find();
        if ($pending) {
            throw ProfitLineException::fail('V4_PENDING_EXISTS', '有待确认的调整，完成确认后再修改分销职人佣金', 409, [
                'change_id' => (int)$pending['change_id'], 'status' => (int)$pending['status'],
            ]);
        }
        $baseline = $this->repo->getBaseline($merId);
        $existing = [];
        foreach ($baseline['lines'] as $l) {
            $existing[(int)$l['distributor_uid']] = $l;
        }
        $base = $plan['base_platform_rate'];
        // 平台分润佣金只读校验：若传入且与现状不同 → 拒绝
        if (array_key_exists('base_platform_rate', $params) && $params['base_platform_rate'] !== null && $params['base_platform_rate'] !== '') {
            if (abs((float)$params['base_platform_rate'] - $base) > 1e-9) {
                throw ProfitLineException::fail('V4_PLATFORM_RATE_READONLY', '平台分润佣金由平台设置，商户端只读', 400, [], 'base_platform_rate');
            }
        }
        if (!array_key_exists('lines', $params) || !is_array($params['lines'])) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 lines（目标合作线列表）', 400, [], 'lines');
        }
        $seen = [];
        $proposedLines = [];
        $newUids = [];
        foreach (array_values($params['lines']) as $idx => $in) {
            $field = 'lines[' . $idx . ']';
            if (!is_array($in)) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '合作线项格式错误', 400, [], $field);
            }
            $uid = (int)($in['distributor_uid'] ?? 0);
            if ($uid <= 0) {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '请选择分销职人', 400, [], $field . '.distributor_uid');
            }
            if (isset($seen[$uid])) {
                throw ProfitLineException::fail('V4_DUPLICATE_LINE', '同一职人在本店只能有一条合作线（重复职人 uid=' . $uid . '）', 400, ['distributor_uid' => $uid], $field . '.distributor_uid');
            }
            $seen[$uid] = true;
            $name = $this->repo->distributorName($uid);
            $isNew = !isset($existing[$uid]);
            $platform = $isNew ? $base : $existing[$uid]['platform_rate'];
            if (array_key_exists('platform_rate', $in) && $in['platform_rate'] !== null && $in['platform_rate'] !== '') {
                if (abs((float)$in['platform_rate'] - $platform) > 1e-9) {
                    throw ProfitLineException::fail('V4_PLATFORM_RATE_READONLY', '平台分润佣金由平台设置，商户端只读', 400, ['distributor_uid' => $uid], $field . '.platform_rate');
                }
            }
            if ($isNew) {
                if (!$this->repo->userExists($uid)) {
                    throw ProfitLineException::fail('V4_DISTRIBUTOR_NOT_FOUND', '分销职人不存在（uid=' . $uid . '）', 404, ['distributor_uid' => $uid], $field . '.distributor_uid');
                }
                if (!$this->repo->isStoreDistributor($merId, $uid)) {
                    throw ProfitLineException::fail('V4_NOT_STORE_DISTRIBUTOR', '新增合作线的职人须为本店分销职人（' . $name . ' 未绑定/未通过）', 400, ['distributor_uid' => $uid, 'distributor_name' => $name], $field . '.distributor_uid');
                }
            }
            $dRaw = array_key_exists('distributor_rate', $in) ? $in['distributor_rate'] : null;
            if ($dRaw === null || $dRaw === '') {
                throw ProfitLineException::fail('V4_PARAM_INVALID', '请填写分销职人佣金比例', 400, ['distributor_uid' => $uid], $field . '.distributor_rate');
            }
            $rates = ProfitLineRules::lineRates($platform, $dRaw, [
                'distributor_uid' => $uid, 'distributor_name' => $name, 'field' => $field,
            ]);
            $proposedLines[] = [
                'distributor_uid' => $uid,
                'distributor_name' => $name,
                'platform_rate' => $rates['platform_rate'],
                'distributor_rate' => $rates['distributor_rate'],
                'merchant_rate' => $rates['merchant_rate'],
            ];
            if ($isNew) {
                $newUids[] = $uid;
            }
        }
        $proposed = ['mode' => 'new', 'base_platform_rate' => $base, 'lines' => $proposedLines];
        $type = ProfitLineRules::changeType($baseline, $proposed);
        if ($type === null) {
            throw ProfitLineException::fail('V4_NO_CHANGE', '未检测到变化，无需保存', 400);
        }
        $diff = ProfitLineRules::buildDiff($baseline, $proposed, ProfitLineRules::TYPE_MERCHANT);
        $diff['effective_note'] = '保存后新订单生效 · 历史订单不变';
        $now = $this->now();
        $actor = $this->merchantActor($merchant);
        $requestId = trim((string)($params['request_id'] ?? ''));
        if ($requestId !== '') {
            $exist = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->where('request_id', $requestId)
                ->where('change_type', ProfitLineRules::TYPE_MERCHANT)->where('archived', 0)->order('change_id desc')->find();
            if ($exist) {
                return $this->merchantSaveResponse($exist, $diff, true);
            }
        }
        $reason = mb_substr(trim((string)($params['reason'] ?? '')), 0, 255);
        // 事务内：CAS 防并发 + 建生效单 + 落线 + 留痕（不生成确认）
        $changeId = Db::transaction(function () use ($merId, $brief, $baseline, $proposed, $diff, $actor, $merchant, $now, $requestId, $reason) {
            $pending = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->whereIn('status', [0, 1])->where('archived', 0)->find();
            if ($pending) {
                throw ProfitLineException::fail('V4_PENDING_EXISTS', '有待确认的调整，完成确认后再修改', 409, ['change_id' => (int)$pending['change_id']]);
            }
            // 归档旧的待修改/已拒绝平台单？按契约：商户直改不归档平台单
            $no = $this->newChangeNo();
            $id = (int)Db::name(ProfitLineRepository::CHANGE)->insertGetId([
                'change_no' => $no,
                'batch_no' => '',
                'mer_id' => $merId,
                'mer_name' => $brief['mer_name'],
                'change_type' => ProfitLineRules::TYPE_MERCHANT,
                'status' => ProfitLineRules::STATUS_EFFECTIVE,
                'source' => 'merchant',
                'baseline_json' => $this->repo->encodeJson($baseline),
                'proposed_json' => $this->repo->encodeJson($proposed),
                'diff_json' => $this->repo->encodeJson($diff),
                'reason' => $reason,
                'operator_id' => (int)$merchant['admin_id'],
                'operator_name' => (string)$merchant['name'],
                'operator_role' => 'merchant_owner',
                'submitted_at' => $now,
                'confirmed_by' => (int)$merchant['admin_id'],
                'confirmed_by_name' => (string)$merchant['name'],
                'confirmed_at' => $now,
                'confirm_source' => (string)$merchant['source'],
                'effective_at' => $now,
                'request_id' => $requestId,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            $this->repo->applyProposed($merId, $proposed, $id, $actor, $now, (int)$merchant['admin_id']);
            $this->log($merId, $id, 'merchant_save', $actor, [
                'human' => $diff['human'] ?? [], 'reason' => $reason,
                'baseline' => ['base_platform_rate' => $baseline['base_platform_rate'], 'lines' => $baseline['lines']],
                'proposed' => ['base_platform_rate' => $proposed['base_platform_rate'], 'lines' => $proposed['lines']],
            ]);
            return $id;
        });
        $row = $this->loadChange($changeId);
        return $this->merchantSaveResponse($row, $diff, false);
    }

    private function merchantSaveResponse(array $row, array $diff, bool $idempotent): array
    {
        return [
            'change_id' => (int)$row['change_id'],
            'change_no' => (string)$row['change_no'],
            'mer_id' => (int)$row['mer_id'],
            'change_type' => (string)$row['change_type'],
            'status' => (int)$row['status'],
            'status_text' => ProfitLineRules::STATUS_TEXT_MERCHANT[(int)$row['status']] ?? '',
            'effective_at' => $row['effective_at'] ?? null,
            'lines' => $this->repo->getActiveLines((int)$row['mer_id']),
            'summary' => $diff['summary'] ?? [],
            'human' => $diff['human'] ?? [],
            'idempotent' => $idempotent,
        ];
    }

    // ==================================================================
    // 商户端读模型：我的分润 / 待确认 / 变更记录
    // ==================================================================

    private function pendingCard(array $row, array $merchant): array
    {
        $diff = $this->decode($row['diff_json'] ?? '');
        $status = (int)$row['status'];
        $expired = !empty($row['expire_at']) && strtotime((string)$row['expire_at']) < time();
        $owner = ProfitLineAuth::merchantIsOwner($merchant);
        return [
            'change_id' => (int)$row['change_id'],
            'change_no' => (string)$row['change_no'],
            'change_type' => (string)$row['change_type'],
            'change_type_text' => ProfitLineRules::TYPE_TEXT_MERCHANT[$row['change_type']] ?? '',
            'status' => $status,
            'status_text' => ProfitLineRules::STATUS_TEXT_MERCHANT[$status] ?? '',
            'sent_at' => $row['sent_at'] ?? null,
            'expire_at' => $row['expire_at'] ?? null,
            'read_at' => $row['read_at'] ?? null,
            'urge_count' => (int)($row['urge_count'] ?? 0),
            'can_confirm' => $owner && $status === ProfitLineRules::STATUS_PENDING_CONFIRM && !$expired,
            'is_owner' => $owner,
            'card' => $diff,
        ];
    }

    /**
     * GET plan 两线新口径（2026-12-27 分润两线 · fix wave 1 W1-H）。
     * 旧合作线 / 职人 / 20-0-80 / 90−绑定 等旧口径一律不再下发：
     *   mode=two_line，natural={platform_rate:40,mid_rate:50,merchant_rate:10,has_assign}，
     *   alliance={platform_rate:40,bind_merchant_rate:50,deal_merchant_rate:10,self_store_rate:60}，lines=[]。
     * 保留旧顶层键（is_owner / mer / base_platform_rate / natural / lines / legacy / pending / revise / can /
     * change_records / distributor_candidates）以兼容现有读端（/mer、/api 小程序、admin plan）。
     */
    public function merchantPlanTwoLine(array $merchant): array
    {
        ProfitLineAuth::assertMerchant($merchant, 'view');
        $merId = (int)($merchant['mer_id'] ?? 0);
        $mer = $this->repo->merchantRow($merId);
        if (!$mer) {
            throw ProfitLineException::fail('V4_MERCHANT_NOT_FOUND', '商户不存在或已关闭', 404);
        }
        $brief = $this->repo->merchantBrief($mer);
        $owner = ProfitLineAuth::merchantIsOwner($merchant);
        $natural = ProfitTwoLinePlan::natural($merId);
        $alliance = ProfitTwoLinePlan::alliance();
        return [
            'is_owner' => $owner,
            'mer' => ['mer_id' => $merId, 'mer_name' => (string)($brief['mer_name'] ?? '')],
            'mode' => ProfitTwoLinePlan::MODE,
            'mode_text' => ProfitTwoLinePlan::MODE_TEXT,
            'base_platform_rate' => $natural['platform_rate'],
            'natural' => [
                'platform_rate' => $natural['platform_rate'],
                'mid_rate' => $natural['mid_rate'],
                'merchant_rate' => $natural['merchant_rate'],
                'has_assign' => $natural['has_assign'],
            ],
            'alliance' => $alliance,
            'lines' => [],
            'line_count' => 0,
            'legacy' => null,
            'pending' => null,
            'revise' => null,
            'can' => ['edit' => false, 'delete_line' => false, 'confirm' => false, 'appeal' => false],
            'change_records' => [],
            'distributor_candidates' => [],
            'caliber' => ProfitTwoLinePlan::caliber(),
        ];
    }

    /** GET plan（商户我的分润 / 小程序） */
    public function merchantPlan(array $merchant): array
    {
        ProfitLineAuth::assertMerchant($merchant, 'view');
        $this->expireStale();
        $merId = (int)$merchant['mer_id'];
        $mer = $this->repo->merchantRow($merId);
        if (!$mer) {
            throw ProfitLineException::fail('V4_MERCHANT_NOT_FOUND', '商户不存在或已关闭', 404);
        }
        $brief = $this->repo->merchantBrief($mer);
        $plan = $this->repo->getPlan($merId);
        $lines = $this->repo->getActiveLines($merId);
        $legacy = $this->repo->legacyRates($merId);
        $owner = ProfitLineAuth::merchantIsOwner($merchant);
        $pendingRow = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->whereIn('status', [0, 1])->where('archived', 0)->order('change_id desc')->find();
        $reviseRow = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->where('status', 3)->where('archived', 0)->order('change_id desc')->find();
        $pending = $pendingRow ? $this->pendingCard($pendingRow, $merchant) : null;
        $revise = null;
        if ($reviseRow) {
            $revise = [
                'change_id' => (int)$reviseRow['change_id'],
                'change_no' => (string)$reviseRow['change_no'],
                'merchant_reply' => (string)$reviseRow['merchant_reply'],
                'revise_target' => (string)$reviseRow['revise_target'],
                'expected_platform_rate' => $reviseRow['expected_platform_rate'] !== null ? ProfitLineRules::rateNum($reviseRow['expected_platform_rate']) : null,
                'expected_platform_rates' => $this->decode($reviseRow['expected_platform_rates_json'] ?? ''),
                'confirmed_at' => $reviseRow['confirmed_at'] ?? null,
            ];
        }
        if ($plan['mode'] === 'new') {
            $natural = ProfitLineRules::naturalRates($plan['base_platform_rate']);
            $editableLines = $lines;
            $legacyOut = $plan['legacy_ever'] === 1 ? [
                'platform_rate' => $legacy['platform_rate'],
                'distributor_rate' => $legacy['distributor_rate'],
                'merchant_rate' => $legacy['merchant_rate'],
                'natural' => $legacy['natural'],
                'rule_name' => $legacy['rule_name'],
            ] : null;
        } else {
            $legacyOut = [
                'platform_rate' => $legacy['platform_rate'],
                'distributor_rate' => $legacy['distributor_rate'],
                'merchant_rate' => $legacy['merchant_rate'],
                'natural' => $legacy['natural'],
                'rule_name' => $legacy['rule_name'],
            ];
            $natural = $legacy['natural'];
            $editableLines = [];
        }
        $records = [];
        $rows = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->where('archived', 0)
            ->order('change_id desc')->limit(10)->select()->toArray();
        foreach ($rows as $r) {
            $d = $this->decode($r['diff_json'] ?? '');
            $records[] = [
                'change_id' => (int)$r['change_id'],
                'change_no' => (string)$r['change_no'],
                'change_type' => (string)$r['change_type'],
                'change_type_text' => ProfitLineRules::TYPE_TEXT_MERCHANT[$r['change_type']] ?? '',
                'status' => (int)$r['status'],
                'status_text' => ProfitLineRules::STATUS_TEXT_MERCHANT[(int)$r['status']] ?? '',
                'reason' => (string)($r['reason'] ?? ''),
                'merchant_reply' => (string)($r['merchant_reply'] ?? ''),
                'effective_at' => $r['effective_at'] ?? null,
                'submitted_at' => $r['submitted_at'] ?? null,
                'human' => $d['human'] ?? [],
                'headline' => $d['summary']['headline'] ?? '',
            ];
        }
        $cands = [];
        foreach ($this->repo->distributors($merId)['list'] as $d) {
            $cands[] = ['uid' => $d['uid'], 'name' => $d['name'], 'has_line' => $d['has_line']];
        }
        $can = ProfitLineAuth::merchantCanMap($merchant);
        $can['edit'] = $can['edit'] && $plan['mode'] === 'new' && !$pendingRow;
        $can['add_line'] = $can['edit'];
        $can['delete_line'] = $can['edit'];
        $can['confirm'] = $can['confirm'] && $pending !== null && $pending['can_confirm'];

        $naturalOut = $plan['mode'] === 'new'
            ? ['platform_rate' => $natural['platform_rate'], 'distributor_rate' => 0.0, 'merchant_rate' => $natural['merchant_rate'], 'merchant_gross_per_100' => $natural['merchant_gross_per_100']]
            : ['platform_rate' => $natural['platform_rate'], 'distributor_rate' => 0.0, 'merchant_rate' => $natural['merchant_rate'], 'merchant_gross_per_100' => $natural['merchant_rate']];

        return [
            'is_owner' => $owner,
            'mer' => ['mer_id' => $merId, 'mer_name' => $brief['mer_name']],
            'mode' => $plan['mode'],
            'mode_text' => $plan['mode'] === 'new' ? '合作线' : '旧规则',
            'base_platform_rate' => $plan['base_platform_rate'],
            'natural' => $naturalOut,
            'lines' => array_map(function ($l) use ($can, $owner) {
                $l['editable'] = $can['edit'];
                $l['deletable'] = $can['delete_line'];
                $l['distributor_name'] = $l['distributor_name'];
                return $l;
            }, $editableLines),
            'legacy' => $legacyOut,
            'pending' => $pending,
            'revise' => $revise,
            'can' => $can,
            'change_records' => $records,
            'distributor_candidates' => $cands,
        ];
    }

    /** GET pending（商户待确认卡；mark_read=1 记已读） */
    public function merchantPending(array $merchant, bool $markRead = false): array
    {
        ProfitLineAuth::assertMerchant($merchant, 'view');
        $this->expireStale();
        $merId = (int)$merchant['mer_id'];
        $pendingRow = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->whereIn('status', [0, 1])->where('archived', 0)->order('change_id desc')->find();
        $reviseRow = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->where('status', 3)->where('archived', 0)->order('change_id desc')->find();
        $pending = null;
        if ($pendingRow) {
            if ($markRead && ProfitLineAuth::merchantIsOwner($merchant) && (int)$pendingRow['status'] === ProfitLineRules::STATUS_PENDING_CONFIRM && empty($pendingRow['read_at'])) {
                $this->markRead((int)$pendingRow['change_id'], $merchant);
                $pendingRow = Db::name(ProfitLineRepository::CHANGE)->where('change_id', (int)$pendingRow['change_id'])->find();
            }
            $pending = $this->pendingCard($pendingRow, $merchant);
        }
        $revise = null;
        if ($reviseRow) {
            $revise = [
                'change_id' => (int)$reviseRow['change_id'],
                'change_no' => (string)$reviseRow['change_no'],
                'merchant_reply' => (string)$reviseRow['merchant_reply'],
                'revise_target' => (string)$reviseRow['revise_target'],
                'expected_platform_rate' => $reviseRow['expected_platform_rate'] !== null ? ProfitLineRules::rateNum($reviseRow['expected_platform_rate']) : null,
                'expected_platform_rates' => $this->decode($reviseRow['expected_platform_rates_json'] ?? ''),
                'confirmed_at' => $reviseRow['confirmed_at'] ?? null,
                'card' => $this->decode($reviseRow['diff_json'] ?? ''),
            ];
        }
        $expired = [];
        foreach (Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId)->whereIn('status', [6, 7])
                     ->order('change_id desc')->limit(5)->select()->toArray() as $r) {
            $expired[] = [
                'change_id' => (int)$r['change_id'],
                'change_no' => (string)$r['change_no'],
                'status' => (int)$r['status'],
                'status_text' => ProfitLineRules::STATUS_TEXT_MERCHANT[(int)$r['status']] ?? '',
                'expire_at' => $r['expire_at'] ?? null,
                'note' => (int)$r['status'] === 7 ? '已被新调整替换，请以最新为准' : '已过期，请等待平台重新提交',
            ];
        }
        return ['pending' => $pending, 'revise' => $revise, 'expired' => $expired, 'is_owner' => ProfitLineAuth::merchantIsOwner($merchant)];
    }

    /** 商户变更记录列表（本店；默认不含已归档；status=7 可筛） */
    public function merchantChangeList(array $merchant, array $filters, int $page = 1, int $limit = 20): array
    {
        ProfitLineAuth::assertMerchant($merchant, 'view');
        $this->expireStale();
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        $merId = (int)$merchant['mer_id'];
        $q = Db::name(ProfitLineRepository::CHANGE)->where('mer_id', $merId);
        $statusParam = (string)($filters['status'] ?? '');
        $wantsArchived = !empty($filters['include_archived']) || $statusParam === '7'
            || (strpos($statusParam, ',') !== false && in_array(7, array_map('intval', explode(',', $statusParam)), true));
        if (!$wantsArchived) {
            $q->where('archived', 0);
        }
        if ($statusParam !== '' && $statusParam !== 'all') {
            if ($statusParam === 'pending') {
                $q->whereIn('status', [0, 1]);
            } elseif ($statusParam === 'history') {
                $q->whereIn('status', [2, 3, 4, 5, 6, 7]);
            } else {
                $ids = array_values(array_filter(array_map('intval', explode(',', $statusParam)), function ($v) {
                    return $v >= 0 && $v <= 7;
                }));
                if ($ids) {
                    $q->whereIn('status', $ids);
                }
            }
        }
        $count = (int)(clone $q)->count();
        $rows = $q->order('change_id desc')->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $r) {
            $d = $this->decode($r['diff_json'] ?? '');
            $list[] = [
                'change_id' => (int)$r['change_id'],
                'change_no' => (string)$r['change_no'],
                'change_type' => (string)$r['change_type'],
                'change_type_text' => ProfitLineRules::TYPE_TEXT_MERCHANT[$r['change_type']] ?? '',
                'status' => (int)$r['status'],
                'status_text' => ProfitLineRules::STATUS_TEXT_MERCHANT[(int)$r['status']] ?? '',
                'reason' => (string)($r['reason'] ?? ''),
                'merchant_reply' => (string)($r['merchant_reply'] ?? ''),
                'effective_at' => $r['effective_at'] ?? null,
                'submitted_at' => $r['submitted_at'] ?? null,
                'archived' => (int)($r['archived'] ?? 0),
                'human' => $d['human'] ?? [],
                'headline' => $d['summary']['headline'] ?? '',
            ];
        }
        return ['list' => $list, 'count' => $count, 'page' => $page, 'limit' => $limit];
    }

    // ==================================================================
    // 平台变更记录 / 详情 / 重提带出 / 话术
    // ==================================================================

    /** GET change/lst */
    public function changeList(array $filters, array $admin, int $page = 1, int $limit = 20): array
    {
        ProfitLineAuth::assertAdmin($admin, 'changeLst');
        $this->expireStale();
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        $q = Db::name(ProfitLineRepository::CHANGE);
        if (!empty($filters['mer_id'])) {
            $q->where('mer_id', (int)$filters['mer_id']);
        }
        if (!empty($filters['change_type'])) {
            $q->where('change_type', (string)$filters['change_type']);
        }
        if (!empty($filters['batch_no'])) {
            $q->where('batch_no', (string)$filters['batch_no']);
        }
        if (!empty($filters['keyword'])) {
            $kw = trim((string)$filters['keyword']);
            $q->where('mer_name', 'like', '%' . $kw . '%');
        }
        $statusParam = $filters['status'] ?? '';
        if ($statusParam !== '' && $statusParam !== null) {
            if ($statusParam === 'pending') {
                $q->whereIn('status', [0, 1]);
            } elseif ($statusParam === 'history') {
                $q->whereIn('status', [2, 3, 4, 5, 6, 7]);
            } else {
                $ids = array_values(array_filter(array_map('intval', explode(',', (string)$statusParam)), function ($v) {
                    return $v >= 0 && $v <= 7;
                }));
                if ($ids) {
                    $q->whereIn('status', $ids);
                }
            }
        }
        $wantsArchived = !empty($filters['include_archived'])
            || (string)($statusParam ?? '') === '7'
            || (strpos((string)($statusParam ?? ''), ',') !== false && in_array(7, array_map('intval', explode(',', (string)$statusParam)), true));
        if (!$wantsArchived) {
            $q->where('archived', 0);
        }
        if (!empty($filters['start_date'])) {
            $q->where('submitted_at', '>=', $filters['start_date'] . ' 00:00:00');
        }
        if (!empty($filters['end_date'])) {
            $q->where('submitted_at', '<=', $filters['end_date'] . ' 23:59:59');
        }
        $count = (int)(clone $q)->count();
        $rows = $q->order('change_id desc')->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $r) {
            $item = $this->repo->changeSummaryRow($r);
            $item['batch_no'] = (string)($r['batch_no'] ?? '');
            $item['source'] = (string)($r['source'] ?? '');
            $item['audited_at'] = $r['audited_at'] ?? null;
            $item['confirmed_at'] = $r['confirmed_at'] ?? null;
            $item['revise_target'] = (string)($r['revise_target'] ?? '');
            $item['expected_platform_rate'] = $r['expected_platform_rate'] !== null ? ProfitLineRules::rateNum($r['expected_platform_rate']) : null;
            $item['expected_platform_rates'] = $this->decode($r['expected_platform_rates_json'] ?? '');
            $item['parent_change_id'] = (int)($r['parent_change_id'] ?? 0);
            $item['archived'] = (int)($r['archived'] ?? 0);
            $list[] = $item;
        }
        $counts = ['pending_audit' => 0, 'pending_confirm' => 0, 'pending_revise' => 0, 'rejected' => 0, 'returned' => 0, 'effective' => 0, 'expired' => 0, 'superseded' => 0];
        $base = Db::name(ProfitLineRepository::CHANGE)->where('archived', 0);
        if (!empty($filters['mer_id'])) {
            $base->where('mer_id', (int)$filters['mer_id']);
        }
        foreach ($base->select()->toArray() as $r) {
            $st = (int)$r['status'];
            if ($st === 0) {
                $counts['pending_audit']++;
            } elseif ($st === 1) {
                $counts['pending_confirm']++;
            } elseif ($st === 2) {
                $counts['effective']++;
            } elseif ($st === 3) {
                $counts['pending_revise']++;
            } elseif ($st === 4) {
                $counts['rejected']++;
            } elseif ($st === 5) {
                $counts['returned']++;
            } elseif ($st === 6) {
                $counts['expired']++;
            } elseif ($st === 7) {
                // status=7 的旧单总是 archived=1；在下方单独统计
            }
        }
        try {
            $sq = Db::name(ProfitLineRepository::CHANGE)->where('status', ProfitLineRules::STATUS_ARCHIVED);
            if (!empty($filters['mer_id'])) {
                $sq->where('mer_id', (int)$filters['mer_id']);
            }
            $counts['superseded'] = (int)$sq->count();
        } catch (\Throwable $e) {
            $counts['superseded'] = 0;
        }
        return ['list' => $list, 'count' => $count, 'page' => $page, 'limit' => $limit, 'counts' => $counts];
    }

    /** GET change/detail */
    public function changeDetail(int $changeId, array $admin): array
    {
        ProfitLineAuth::assertAdmin($admin, 'changeDetail');
        $this->expireStale();
        $row = $this->loadChange($changeId);
        $confirm = Db::name(ProfitLineRepository::CONFIRM)->where('change_id', $changeId)->find();
        $logs = [];
        foreach (Db::name(ProfitLineRepository::LOG)->where('change_id', $changeId)->order('log_id asc')->select()->toArray() as $l) {
            $logs[] = [
                'action' => (string)$l['action'],
                'actor_type' => (string)$l['actor_type'],
                'actor_id' => (int)$l['actor_id'],
                'actor_name' => (string)$l['actor_name'],
                'actor_role' => (string)$l['actor_role'],
                'detail' => $this->decode($l['detail_json'] ?? ''),
                'create_time' => $l['create_time'] ?? null,
            ];
        }
        $merId = (int)$row['mer_id'];
        $plan = $this->repo->getPlan($merId);
        $archivedOrSuperseded = (int)($row['archived'] ?? 0) === 1 || (int)$row['status'] === ProfitLineRules::STATUS_ARCHIVED;
        $can = $archivedOrSuperseded ? [
            'audit' => false, 'withdraw' => false, 'remind' => false, 'rollback' => false, 'prefill' => false,
        ] : [
            'audit' => ProfitLineAuth::adminCan($admin, 'audit') && (int)$row['status'] === 0,
            'withdraw' => ProfitLineAuth::adminCan($admin, 'write') && in_array((int)$row['status'], [0, 1], true),
            'remind' => ProfitLineAuth::adminCan($admin, 'write') && (int)$row['status'] === 1,
            'rollback' => ProfitLineAuth::adminCan($admin, 'write') && $plan['mode'] === 'new' && $plan['legacy_ever'] === 1,
            'prefill' => ProfitLineAuth::adminCan($admin, 'write') && (int)$row['status'] === 3,
        ];
        $change = [
            'change_id' => (int)$row['change_id'],
            'change_no' => (string)$row['change_no'],
            'batch_no' => (string)($row['batch_no'] ?? ''),
            'mer_id' => $merId,
            'mer_name' => (string)$row['mer_name'],
            'change_type' => (string)$row['change_type'],
            'change_type_text' => ProfitLineRules::TYPE_TEXT[$row['change_type']] ?? '',
            'status' => (int)$row['status'],
            'status_text' => ProfitLineRules::STATUS_TEXT[(int)$row['status']] ?? '',
            'source' => (string)($row['source'] ?? ''),
            'reason' => (string)($row['reason'] ?? ''),
            'operator_id' => (int)$row['operator_id'],
            'operator_name' => (string)$row['operator_name'],
            'operator_role' => (string)$row['operator_role'],
            'submitted_at' => $row['submitted_at'] ?? null,
            'audited_by' => (int)($row['audited_by'] ?? 0),
            'audited_by_name' => (string)($row['audited_by_name'] ?? ''),
            'audited_at' => $row['audited_at'] ?? null,
            'audit_remark' => (string)($row['audit_remark'] ?? ''),
            'confirmed_by' => (int)($row['confirmed_by'] ?? 0),
            'confirmed_by_name' => (string)($row['confirmed_by_name'] ?? ''),
            'confirmed_at' => $row['confirmed_at'] ?? null,
            'confirm_source' => (string)($row['confirm_source'] ?? ''),
            'effective_at' => $row['effective_at'] ?? null,
            'sent_at' => $row['sent_at'] ?? null,
            'expire_at' => $row['expire_at'] ?? null,
            'read_at' => $row['read_at'] ?? null,
            'urge_count' => (int)($row['urge_count'] ?? 0),
            'last_urge_at' => $row['last_urge_at'] ?? null,
            'merchant_reply' => (string)($row['merchant_reply'] ?? ''),
            'revise_target' => (string)($row['revise_target'] ?? ''),
            'expected_platform_rate' => $row['expected_platform_rate'] !== null ? ProfitLineRules::rateNum($row['expected_platform_rate']) : null,
            'expected_platform_rates' => $this->decode($row['expected_platform_rates_json'] ?? ''),
            'parent_change_id' => (int)($row['parent_change_id'] ?? 0),
            'archived' => (int)($row['archived'] ?? 0),
            'archived_by_change_id' => (int)($row['archived_by_change_id'] ?? 0),
            'baseline' => $this->decode($row['baseline_json'] ?? ''),
            'proposed' => $this->decode($row['proposed_json'] ?? ''),
            'diff' => $this->decode($row['diff_json'] ?? ''),
        ];
        return [
            'change' => $change,
            'confirm' => $this->normalizeConfirm($confirm ?: null),
            'receipt' => $confirm ? $this->receiptPayload($row, $confirm) : null,
            'logs' => $logs,
            'can' => $can,
        ];
    }

    /** GET change/prefill（要求修改后重提带出） */
    public function changePrefill(int $parentChangeId, ?array $admin = null): array
    {
        if ($admin !== null) {
            ProfitLineAuth::assertAdmin($admin, 'changePrefill');
        }
        $parent = $this->loadChange($parentChangeId);
        if ((int)$parent['status'] !== 3) {
            throw ProfitLineException::fail('V4_STATE_CONFLICT', '仅待修改的变更单可带出重提', 409, ['change_id' => $parentChangeId, 'status' => (int)$parent['status']]);
        }
        $proposed = $this->decode($parent['proposed_json'] ?? '');
        $baseline = $this->decode($parent['baseline_json'] ?? '');
        $diff = $this->decode($parent['diff_json'] ?? '');
        $expectedRate = $parent['expected_platform_rate'] !== null ? ProfitLineRules::rateNum($parent['expected_platform_rate']) : null;
        $expectedRates = $this->decode($parent['expected_platform_rates_json'] ?? '');
        $target = (string)($parent['revise_target'] ?? 'all');

        $suggestBase = isset($proposed['base_platform_rate']) ? ProfitLineRules::rateNum($proposed['base_platform_rate']) : 20.0;
        $lines = [];
        foreach (($proposed['lines'] ?? []) as $l) {
            $lines[(int)$l['distributor_uid']] = [
                'distributor_uid' => (int)$l['distributor_uid'],
                'distributor_name' => (string)($l['distributor_name'] ?? ''),
                'platform_rate' => ProfitLineRules::rateNum($l['platform_rate']),
                'distributor_rate' => ProfitLineRules::rateNum($l['distributor_rate']),
            ];
        }
        $warnings = [];
        if ($expectedRates) {
            if (isset($expectedRates['natural'])) {
                $suggestBase = ProfitLineRules::rateNum($expectedRates['natural']);
            }
            if (isset($expectedRates['lines']) && is_array($expectedRates['lines'])) {
                foreach ($expectedRates['lines'] as $uid => $rate) {
                    $uid = (int)$uid;
                    if (isset($lines[$uid])) {
                        $lines[$uid]['platform_rate'] = ProfitLineRules::rateNum($rate);
                    } else {
                        $warnings[] = '期望修改的职人（uid=' . $uid . '）不在原提交的合作线中，重提时如新增请填写其分销职人佣金';
                    }
                }
            }
        }
        if ($expectedRate !== null) {
            if ($target === 'all' || $target === 'natural') {
                $suggestBase = $expectedRate;
            }
            if ($target === 'all') {
                foreach ($lines as $uid => $l) {
                    $lines[$uid]['platform_rate'] = $expectedRate;
                }
            } elseif (strpos($target, 'line:') === 0) {
                $uid = (int)substr($target, 5);
                if (isset($lines[$uid])) {
                    $lines[$uid]['platform_rate'] = $expectedRate;
                } else {
                    $warnings[] = '期望修改的职人（uid=' . $uid . '）不在原提交的合作线中';
                }
            }
        }
        // 红线预检（带出建议）
        $redlines = [];
        try {
            ProfitLineRules::naturalRates($suggestBase);
        } catch (ProfitLineException $e) {
            $redlines[] = ['error_code' => $e->errorCode, 'message' => $e->getMessage(), 'field' => 'base_platform_rate'];
        }
        foreach ($lines as $uid => $l) {
            try {
                ProfitLineRules::lineRates($l['platform_rate'], $l['distributor_rate'], ['distributor_uid' => $uid, 'distributor_name' => $l['distributor_name']]);
            } catch (ProfitLineException $e) {
                $redlines[] = ['error_code' => $e->errorCode, 'message' => $e->getMessage(), 'distributor_uid' => $uid];
            }
        }
        return [
            'change_id' => (int)$parent['change_id'],
            'change_no' => (string)$parent['change_no'],
            'mer_id' => (int)$parent['mer_id'],
            'mer_name' => (string)$parent['mer_name'],
            'merchant_reply' => (string)$parent['merchant_reply'],
            'revise_target' => $target,
            'expected_platform_rate' => $expectedRate,
            'expected_platform_rates' => $expectedRates,
            'baseline' => $baseline,
            'proposed' => $proposed,
            'diff' => $diff,
            'suggest' => [
                'base_platform_rate' => $suggestBase,
                'lines' => array_values($lines),
            ],
            'warnings' => array_values(array_unique($warnings)),
            'redlines' => $redlines,
        ];
    }

    /** GET change/script（发送话术/确认链接） */
    public function changeScript(int $changeId, array $admin): array
    {
        ProfitLineAuth::assertAdmin($admin, 'changeScript');
        $row = $this->loadChange($changeId);
        $diff = $this->decode($row['diff_json'] ?? '');
        $url = '/meishida/profit-more/confirm?change=' . $changeId;
        return [
            'change_id' => $changeId,
            'script' => ProfitLineRules::changeScript($row, $diff, $url),
            'confirm_url' => $url,
            'expire_at' => $row['expire_at'] ?? null,
        ];
    }

    /** 平台操作记录（logs） */
    public function logs(array $filters, array $admin, int $page = 1, int $limit = 20): array
    {
        ProfitLineAuth::assertAdmin($admin, 'logs');
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        $q = Db::name(ProfitLineRepository::LOG);
        foreach (['mer_id', 'change_id', 'order_id'] as $k) {
            if (!empty($filters[$k])) {
                $q->where($k, (int)$filters[$k]);
            }
        }
        if (!empty($filters['action'])) {
            $q->where('action', (string)$filters['action']);
        }
        if (!empty($filters['start_date'])) {
            $q->where('create_time', '>=', $filters['start_date'] . ' 00:00:00');
        }
        if (!empty($filters['end_date'])) {
            $q->where('create_time', '<=', $filters['end_date'] . ' 23:59:59');
        }
        $count = (int)(clone $q)->count();
        $rows = $q->order('log_id desc')->page($page, $limit)->select()->toArray();
        $list = [];
        foreach ($rows as $l) {
            $list[] = [
                'log_id' => (int)$l['log_id'],
                'mer_id' => (int)$l['mer_id'],
                'change_id' => (int)$l['change_id'],
                'order_id' => (int)$l['order_id'],
                'action' => (string)$l['action'],
                'actor_type' => (string)$l['actor_type'],
                'actor_id' => (int)$l['actor_id'],
                'actor_name' => (string)$l['actor_name'],
                'actor_role' => (string)$l['actor_role'],
                'detail' => $this->decode($l['detail_json'] ?? ''),
                'create_time' => $l['create_time'] ?? null,
            ];
        }
        return ['list' => $list, 'count' => $count, 'page' => $page, 'limit' => $limit];
    }
}
