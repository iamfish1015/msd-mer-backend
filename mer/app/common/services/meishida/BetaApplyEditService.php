<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台「编辑商户入驻资料」服务（1.0.267 新需求；P1c：已通过申请同步商户主档/店铺展示）
// | 能力：
// |   1) update：部分更新 mer_name/公司名称/信用代码/类型/类目/联系人/手机/城市/时段/品牌/备注/开户名；
// |      公司名称与统一社会信用代码必须与营业执照 OCR 一致（归一化后严格相等；信用代码必填 18 位）；
// |      OCR 不可用时允许保存但标未核对（warning='未能自动核对，请人工核对执照'）；
// |      重算 completeness（复用 JoinRuleService::completeness）；写 eb_meishida_join_edit_log；
// |      P1c：status=2 且已绑定商户时，同一事务内按审批口径把本次实际改动字段同步到
// |      eb_merchant（mer_name/real_name/mer_phone/mer_address）与 eb_merchant_contact
// |      （service_time/contact_phone，仅当现值=改前申请值或为空，避免覆盖商户自设）；
// |      写 eb_msd_operation_log(module=beta_apply_edit)；不写 mer_city/mer_info/service_phone/
// |      登录账号/密码/权限/财务/归属/审核字段。
// |   2) reOcr：按执照图 URL 调 TencentOcrService::recognizeLicense（缓存 24h，key 与 JoinOcrController 一致）；
// |      只读：不写业务表、不写日志；
// |   3) editLog：编辑记录（before/after/changed_fields/原因/操作人/时间）；
// |   4) meta：判权（能 200 即已通过节点 12300）+ 可编辑状态 + 预填字段/长度。
// | 边界：不改 status/review_*/reject_*/return_*/mer_id/qualifications_json/images/products/sites；
// |      不写审核日志/时间线/通知/AI 日志（不影响 notify 与 AI 采纳逻辑）；只写业务表 + 编辑日志表。
// | 依赖：TencentOcrService（生产已配）、JoinRuleService::completeness、JoinQualificationService::flatten。
// | DDL：_build_267/join-edit/sql/01-ddl.sql（eb_meishida_join_edit_log）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\OperationLogRepository;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class BetaApplyEditService
{
    const TABLE = 'meishida_beta_apply';
    const LOG_TABLE = 'meishida_join_edit_log';
    const SITE_TABLE = 'meishida_join_site';

    /** OCR 缓存键与 JoinOcrController 一致：msd_join_ocr_license_<md5(url)>，24h */
    const OCR_CACHE_PREFIX = 'msd_join_ocr_license_';
    const OCR_CACHE_TTL = 86400;
    const OCR_SOURCE = 'tencent_ocr';

    /** 0 待审核 / 1 跟进中 / 2 已通过 / 3 需补件 / 4 已驳回 均可编辑；已通过仅改申请记录（不改已开通商户资料） */
    const EDITABLE_STATUS = [0, 1, 2, 3, 4];
    const STATUS_MAP = [0 => '待审核', 1 => '跟进中', 2 => '已通过', 3 => '需补件', 4 => '已驳回'];

    const MER_TYPES = ['品牌方/工厂', '品牌方', '经销商'];

    /** 可编辑字段（12 个；前 11 个为老板/lead 口径，bank_name 为可选补充） */
    const FIELD_KEYS = [
        'mer_name', 'company_name', 'credit_code', 'mer_type', 'category',
        'contact_name', 'phone', 'city', 'service_time', 'brand', 'remark', 'bank_name',
    ];

    const FIELD_LABELS = [
        'mer_name' => '店铺名称',
        'company_name' => '公司名称',
        'credit_code' => '统一社会信用代码',
        'mer_type' => '商户类型',
        'category' => '经营类目',
        'contact_name' => '联系人',
        'phone' => '手机号',
        'city' => '所在城市',
        'service_time' => '服务时段',
        'brand' => '品牌名称',
        'remark' => '备注',
        'bank_name' => '开户名称',
    ];

    const FIELD_MAX = [
        'mer_name' => 60, 'company_name' => 80, 'credit_code' => 18, 'mer_type' => 30,
        'category' => 60, 'contact_name' => 30, 'phone' => 11, 'city' => 60,
        'service_time' => 100, 'brand' => 60, 'remark' => 500, 'bank_name' => 60,
    ];

    const FIELD_REQUIRED = ['mer_name', 'company_name', 'credit_code', 'mer_type', 'category', 'contact_name', 'phone', 'city'];

    /** 表列字段（其余映射 profile_json） */
    const FIELD_COLUMNS = ['mer_name', 'contact_name', 'phone', 'mer_type', 'category', 'city', 'service_time', 'brand', 'remark'];

    // ---------------------------------------------------------------- P1c：已通过申请 → 商户主档/店铺展示同步
    // 口径来源（生产审批实况，2026-12-15 核对）：
    //   BetaApplyAdminRepository::approve → MerchantApplyRepository::approve 写 eb_merchant：
    //     mer_name←apply.mer_name(截30)、real_name←apply.contact_name、mer_phone←apply.phone、
    //     mer_address←apply.city（经 meishida_merchant_apply_ext.address）；
    //   syncMerchantContact 仅在无记录时回填 merchant_contact（contact_phone←contact_phone?:phone、
    //     service_time←apply.service_time 等）。
    // 因此 P1c 仅同步：mer_name / real_name / mer_phone / mer_address / service_time / contact_phone。
    const MERCHANT_TABLE = 'merchant';
    const CONTACT_TABLE = 'merchant_contact';
    const SYNC_TARGET = '商户主档/店铺展示';
    const SYNC_MERCHANT_COLUMNS = ['mer_name', 'real_name', 'mer_phone', 'mer_address'];
    const SYNC_CONTACT_COLUMNS = ['service_time', 'contact_phone'];
    /** 目标字段长度上限（与 eb_merchant/eb_merchant_contact 列宽/既有保存口径一致） */
    const SYNC_MAX_LEN = ['mer_name' => 32, 'real_name' => 32, 'mer_phone' => 13, 'mer_address' => 64, 'service_time' => 100, 'contact_phone' => 30];
    const SYNC_FIELD_LABELS = [
        'mer_name' => '店铺名称', 'real_name' => '联系人（商户姓名）', 'mer_phone' => '商户手机号',
        'mer_address' => '商户地址', 'service_time' => '对外服务时段', 'contact_phone' => '对外联系电话',
    ];
    const OPERATION_LOG_MODULE = 'beta_apply_edit';
    const OPERATION_LOG_ACTION = 'edit';

    // ================================================================ 1) 保存编辑

    /**
     * @param array $input   {id|apply_id, reason, fields?:{...}}（兼容扁平/别名/JSON 字符串）
     * @param int $adminId
     * @param string $adminName
     * @param string $ip
     * @return array
     * @throws ValidateException
     */
    public function update(array $input, int $adminId, string $adminName, string $ip = ''): array
    {
        $applyId = (int)($input['id'] ?? $input['apply_id'] ?? 0);
        if ($applyId <= 0) throw new ValidateException('缺少申请ID');

        $row = Db::name(self::TABLE)->where('id', $applyId)->find();
        if (!$row) throw new ValidateException('入驻申请不存在');
        $isDel = (int)($row['is_del'] ?? 0);
        $status = (int)($row['status'] ?? 0);
        if ($isDel === 1) throw new ValidateException('该申请已删除，不能编辑');
        if (!in_array($status, self::EDITABLE_STATUS, true)) {
            throw new ValidateException('当前状态不允许编辑');
        }

        $reason = trim((string)($input['reason'] ?? ''));
        if ($reason === '' && isset($input['fields']) && is_array($input['fields']) && isset($input['fields']['reason'])) {
            $reason = trim((string)$input['fields']['reason']);
        }
        $reasonLen = mb_strlen($reason);
        if ($reasonLen < 2 || $reasonLen > 100) {
            throw new ValidateException('请填写编辑原因（2–100 个字，内部留痕）');
        }
        $reason = mb_substr($reason, 0, 100);

        $raw = $this->extractFieldInput($input);
        $profile = $this->decodeArray($row['profile_json'] ?? '');
        $quals = $this->decodeArray($row['qualifications_json'] ?? '');
        $before = $this->snapshot($row, $profile);
        $after = $before;

        foreach ($raw as $k => $v) {
            if ($v === null) $v = '';
            if (is_array($v) || is_object($v)) {
                throw new ValidateException((self::FIELD_LABELS[$k] ?? $k) . '格式不正确');
            }
            if (is_bool($v)) $v = $v ? '1' : '';
            $v = trim((string)$v);
            if ($k === 'phone') $v = (string)preg_replace('/\s+/', '', $v);
            if ($k === 'credit_code') $v = self::normalizeCreditCode($v);
            if ($k === 'mer_type') $v = self::normalizeMerType($v);
            $after[$k] = $v;
        }

        $this->validateFields($after);

        // ---- 营业执照 OCR 一致性复核 ----
        $licenseUrl = $this->firstLicenseUrl($quals);
        $imageHash = $licenseUrl !== '' ? md5($licenseUrl) : '';
        $storedOcr = is_array($profile['license_ocr'] ?? null) ? $profile['license_ocr'] : [];
        $storedUsable = !empty($storedOcr['ok'])
            && $imageHash !== ''
            && (string)($storedOcr['image_hash'] ?? '') === $imageHash
            && trim((string)($storedOcr['name'] ?? '')) !== '';
        $identityChanged = ($after['company_name'] !== $before['company_name'])
            || ($after['credit_code'] !== $before['credit_code']);
        $needOcr = $identityChanged || !$storedUsable;

        $ocr = null;
        if ($needOcr && $licenseUrl !== '') {
            $ocr = $this->recognizeLicense($licenseUrl, false);
        }
        if ((!is_array($ocr) || empty($ocr['ok'])) && $storedUsable) {
            // 本次重识别失败但同图同 hash 已有可信 OCR：回退使用已存值（仍按未核对场景处理时不会走到这里）
            $ocr = $this->normalizeOcrRow($storedOcr, $licenseUrl, true);
        }
        if (!is_array($ocr)) {
            $ocr = $this->failedOcrRow($imageHash, $licenseUrl === '' ? '未上传营业执照图片' : 'OCR 未核对');
        }

        $warnings = [];
        $ocrOk = !empty($ocr['ok']) && trim((string)($ocr['name'] ?? '')) !== '';
        $ocrName = $ocrOk ? trim((string)$ocr['name']) : '';
        $ocrCode = $ocrOk ? self::normalizeCreditCode((string)($ocr['credit_code'] ?? '')) : '';
        $nameMatched = false;
        $creditChecked = false;
        if ($ocrOk) {
            if (self::normalizeName($after['company_name']) !== self::normalizeName($ocrName)) {
                throw new ValidateException('公司名称与营业执照不一致（执照：' . mb_substr($ocrName, 0, 80) . '），请改为执照名称或使用『采用识别值』');
            }
            $nameMatched = true;
            if ($ocrCode !== '') {
                if (self::normalizeCreditCode($after['credit_code']) !== $ocrCode) {
                    throw new ValidateException('统一社会信用代码与营业执照不一致（执照：' . mb_substr($ocrCode, 0, 40) . '），请核对后重填或使用『采用识别值』');
                }
                $creditChecked = true;
            } else {
                $warnings[] = '未能识别统一社会信用代码，请人工核对执照';
            }
        } else {
            $warnings[] = '未能自动核对，请人工核对执照';
        }

        // 店铺名：自由；含“公司/厂/商行”且与公司名不同 → 仅提示不拦
        if ($after['mer_name'] !== $after['company_name'] && preg_match('/(公司|厂|商行)/u', $after['mer_name'])) {
            $warnings[] = '店铺名称包含「公司/厂/商行」且与公司名称不同，仅作提示，不影响保存';
        }
        // 开户名称：与公司名称不一致时提示（AI 通过闸门会 hard_fail）
        if ($after['bank_name'] !== '' && self::normalizeName($after['bank_name']) !== self::normalizeName($after['company_name'])) {
            $warnings[] = '开户名称与公司名称不一致，AI 审核/通过闸门可能提示，请同步财税信息中的开户名称';
        }
        // 手机号变更：未通过时与登录账号绑定相关；已通过时仅同步商户主档（登录账号不变）
        if ($after['phone'] !== $before['phone']) {
            if ($status === 2) {
                $warnings[] = '手机号将同步到商户主档/对外联系方式；商户登录账号不变（如需改登录账号请走账号管理）';
            } else {
                $warnings[] = '手机号已变更，请确认与商户登录账号一致，否则审核通过时可能校验失败';
            }
        }
        $licenseOcr = [
            'ok' => $ocrOk,
            'checked' => $ocrOk && $nameMatched,
            'credit_checked' => $ocrOk && $creditChecked,
            'name' => $ocrOk ? mb_substr($ocrName, 0, 80) : '',
            'credit_code' => $ocrOk ? mb_substr($ocrCode, 0, 40) : '',
            'legal_person' => $ocrOk ? mb_substr((string)($ocr['legal_person'] ?? ''), 0, 40) : '',
            'address' => $ocrOk ? mb_substr((string)($ocr['address'] ?? ''), 0, 160) : '',
            'business' => $ocrOk ? mb_substr((string)($ocr['business'] ?? ''), 0, 400) : '',
            'type' => $ocrOk ? mb_substr((string)($ocr['type'] ?? ''), 0, 80) : '',
            'period' => $ocrOk ? mb_substr((string)($ocr['period'] ?? ''), 0, 80) : '',
            'checked_at' => (string)($ocr['checked_at'] ?? date('Y-m-d H:i:s')),
            'source' => self::OCR_SOURCE,
            'image_hash' => $imageHash,
            'error' => $ocrOk ? '' : mb_substr((string)($ocr['error'] ?? 'OCR 未核对'), 0, 120),
        ];

        // ---- 合并 profile_json（保留其它键与类型） ----
        $profileAfter = $profile;
        $profileAfter['license_name'] = $after['company_name'];
        $profileAfter['credit_code'] = $after['credit_code'];
        if (array_key_exists('bank_name', $raw)) {
            $finance = is_array($profileAfter['finance'] ?? null) ? $profileAfter['finance'] : [];
            $finance['bank_name'] = $after['bank_name'];
            $profileAfter['finance'] = $finance;
        }
        $profileAfter['license_ocr'] = $licenseOcr;

        // ---- 变更字段 ----
        $updated = [];
        foreach (self::FIELD_KEYS as $k) {
            if ((string)($after[$k] ?? '') !== (string)($before[$k] ?? '')) $updated[] = $k;
        }
        $warnings = array_values(array_unique(array_filter(array_map('strval', $warnings), function ($w) {
            return $w !== '';
        })));
        $warning = implode('；', $warnings);
        $beforeCompleteness = (int)($row['completeness'] ?? 0);
        $merId = (int)($row['mer_id'] ?? 0);

        // 实际无变化：不写库、不写日志
        if (empty($updated)) {
            return [
                'id' => $applyId,
                'updated' => [],
                'before' => $before,
                'after' => $before,
                'completeness' => ['before' => $beforeCompleteness, 'after' => $beforeCompleteness],
                'license_ocr' => $this->storedOcrSummary($profile),
                'warnings' => $warnings,
                'warning' => $warning,
                'log_id' => 0,
                'quality_score' => (int)($row['quality_score'] ?? 0),
                'quality_grade' => (string)($row['quality_grade'] ?? ''),
                'no_change' => true,
                'sync_merchant' => $this->syncSkippedMeta($status, $merId, '资料没有变化，未写库'),
            ];
        }

        // ---- 重算 completeness（复用现有算法） ----
        $sites = [];
        try {
            $sites = Db::name(self::SITE_TABLE)->where('apply_id', $applyId)->select()->toArray();
        } catch (\Throwable $e) {
        }
        $products = $this->decodeArray($row['products'] ?? '[]');
        $images = $this->decodeArray($row['images'] ?? '[]');
        $qualFlat = [];
        try {
            $qualFlat = app()->make(JoinQualificationService::class)->flatten($quals);
        } catch (\Throwable $e) {
        }
        $galleryCount = max(0, count($images) - count($qualFlat));
        $dataForCompleteness = $row;
        foreach (self::FIELD_COLUMNS as $col) $dataForCompleteness[$col] = $after[$col];
        $afterCompleteness = $beforeCompleteness;
        try {
            $afterCompleteness = (int)app()->make(JoinRuleService::class)
                ->completeness($dataForCompleteness, $quals, $products, $sites, $profileAfter, $galleryCount);
            $afterCompleteness = max(0, min(100, $afterCompleteness));
        } catch (\Throwable $e) {
            $warnings[] = '资料完整度未能重算，已保留原值';
            $warning = implode('；', $warnings);
            Log::warning('beta apply edit completeness fail #' . $applyId . ': ' . $e->getMessage());
        }

        // ---- 组装更新 patch ----
        $patch = [];
        foreach (self::FIELD_COLUMNS as $col) {
            if (isset($after[$col]) && (string)$after[$col] !== (string)$before[$col]) {
                $patch[$col] = $after[$col];
            }
        }
        $profileChanged = json_encode($profileAfter, JSON_UNESCAPED_UNICODE) !== json_encode($profile, JSON_UNESCAPED_UNICODE);
        if ($profileChanged) $patch['profile_json'] = $this->jsonOut($profileAfter, '{}');
        if ($afterCompleteness !== $beforeCompleteness) $patch['completeness'] = $afterCompleteness;
        if (empty($patch)) {
            // 理论上 updated 非空必有 patch；兜底按无变化处理，避免写空更新
            return [
                'id' => $applyId,
                'updated' => [],
                'before' => $before,
                'after' => $before,
                'completeness' => ['before' => $beforeCompleteness, 'after' => $beforeCompleteness],
                'license_ocr' => $this->storedOcrSummary($profile),
                'warnings' => $warnings,
                'warning' => $warning,
                'log_id' => 0,
                'quality_score' => (int)($row['quality_score'] ?? 0),
                'quality_grade' => (string)($row['quality_grade'] ?? ''),
                'no_change' => true,
                'sync_merchant' => $this->syncSkippedMeta($status, $merId, '资料没有变化，未写库'),
            ];
        }

        $now = date('Y-m-d H:i:s');
        $logId = 0;
        $beforeMeta = [
            'fields' => $before,
            'completeness' => $beforeCompleteness,
            'license_ocr' => $this->storedOcrSummary($profile),
        ];
        $afterMeta = [
            'fields' => $after,
            'completeness' => $afterCompleteness,
            'license_ocr' => $this->ocrSummary($licenseOcr),
        ];
        $changedStr = mb_substr(implode(',', $updated), 0, 255);
        $beforeJson = $this->jsonOut($beforeMeta, '{}');
        $adminNameShort = mb_substr($adminName !== '' ? $adminName : 'admin', 0, 64);
        $ipShort = mb_substr($ip !== '' ? $ip : '0.0.0.0', 0, 45);
        $syncResult = [];

        Db::transaction(function () use (
            $applyId, $patch, $adminId, $adminNameShort, $reason, $beforeJson,
            $changedStr, $ipShort, $now, $status, $merId, $before, $after, $updated, $afterMeta, &$logId, &$syncResult
        ) {
            // 行锁申请：并发下确认仍可编辑（状态/删除标记未变），避免用旧快照同步商户主档
            $curApply = Db::name(self::TABLE)->where('id', $applyId)->lock(true)->find();
            if (!$curApply || (int)($curApply['is_del'] ?? 0) === 1 || !in_array((int)($curApply['status'] ?? 0), self::EDITABLE_STATUS, true)) {
                throw new ValidateException('申请状态已变化，请刷新后重试');
            }
            if ((int)($curApply['status'] ?? 0) !== $status || (int)($curApply['mer_id'] ?? 0) !== $merId) {
                throw new ValidateException('申请状态已变化，请刷新后重试');
            }
            $n = Db::name(self::TABLE)
                ->where('id', $applyId)
                ->where('is_del', 0)
                ->whereIn('status', self::EDITABLE_STATUS)
                ->update($patch);
            if (!$n) throw new ValidateException('申请状态已变化，请刷新后重试');

            // P1c：同一事务同步商户主档/店铺展示（仅 status=2 且已绑定商户；仅本次实际改动字段）
            $syncResult = $this->syncMerchantInTransaction($status, $merId, $before, $after, $updated);
            $afterMetaForLog = $afterMeta;
            $afterMetaForLog['merchant_sync'] = $this->syncSummaryForLog($syncResult);
            $afterJsonForLog = $this->jsonOut($afterMetaForLog, '{}');

            $logId = (int)Db::name(self::LOG_TABLE)->insertGetId([
                'apply_id' => $applyId,
                'admin_id' => $adminId,
                'admin_name' => $adminNameShort,
                'reason' => mb_substr($reason, 0, 200),
                'before_json' => $beforeJson,
                'after_json' => $afterJsonForLog,
                'changed_fields' => $changedStr,
                'ip' => $ipShort,
                'create_time' => $now,
            ]);
        });

        // 同步提示并入 warnings（不重复写入其它字段）
        foreach ((array)($syncResult['warnings'] ?? []) as $sw) {
            $sw = trim((string)$sw);
            if ($sw !== '' && !in_array($sw, $warnings, true)) $warnings[] = $sw;
        }
        $warning = implode('；', $warnings);
        $syncPublic = $this->syncPublic($syncResult);

        // 操作日志：模块 beta_apply_edit（仅字段摘要/mer_id/同步结果，不含手机号/证件号/证件图）
        try {
            app()->make(OperationLogRepository::class)->record(
                $adminId,
                $adminNameShort,
                self::OPERATION_LOG_MODULE,
                self::OPERATION_LOG_ACTION,
                $applyId,
                $this->operationLogRemark($applyId, $merId, $status, $updated, $syncResult),
                $this->operationLogAfter($applyId, $merId, $status, $updated, $syncResult)
            );
        } catch (\Throwable $e) {
            Log::warning('beta apply edit oplog fail #' . $applyId . ': ' . $e->getMessage());
        }

        return [
            'id' => $applyId,
            'updated' => $updated,
            'before' => $before,
            'after' => $after,
            'completeness' => ['before' => $beforeCompleteness, 'after' => $afterCompleteness],
            'license_ocr' => $this->ocrSummary($licenseOcr),
            'warnings' => $warnings,
            'warning' => $warning,
            'log_id' => $logId,
            'quality_score' => (int)($row['quality_score'] ?? 0),
            'quality_grade' => (string)($row['quality_grade'] ?? ''),
            'no_change' => false,
            'sync_merchant' => $syncPublic,
        ];
    }

    // ================================================================ 2) 重新识别营业执照

    /**
     * 只读：不写业务表、不写编辑日志、不落 profile；仅缓存 OCR 结果 24h。
     * 识别失败仍返回 ok=false/error（HTTP 200），供 UI 提示手填；仅申请/图片缺失抛 400。
     */
    public function reOcr(array $input): array
    {
        $applyId = (int)($input['id'] ?? $input['apply_id'] ?? 0);
        if ($applyId <= 0) throw new ValidateException('缺少申请ID');
        $force = (int)($input['force'] ?? 0) === 1;

        $row = Db::name(self::TABLE)->where('id', $applyId)->find();
        if (!$row) throw new ValidateException('入驻申请不存在');
        if ((int)($row['is_del'] ?? 0) === 1) throw new ValidateException('该申请已删除');
        $profile = $this->decodeArray($row['profile_json'] ?? '');
        $quals = $this->decodeArray($row['qualifications_json'] ?? '');
        $licenseUrl = $this->firstLicenseUrl($quals);
        if ($licenseUrl === '') throw new ValidateException('该申请未上传营业执照图片，无法识别');

        $ocr = $this->recognizeLicense($licenseUrl, $force);
        $ocrOk = !empty($ocr['ok']) && trim((string)($ocr['name'] ?? '')) !== '';
        $ocrName = $ocrOk ? trim((string)$ocr['name']) : '';
        $ocrCode = $ocrOk ? self::normalizeCreditCode((string)($ocr['credit_code'] ?? '')) : '';
        $currentCompany = trim((string)($profile['license_name'] ?? ''));
        $currentCredit = self::normalizeCreditCode((string)($profile['credit_code'] ?? ''));

        $matchCompany = null;
        if ($ocrOk && $currentCompany !== '') {
            $matchCompany = self::normalizeName($currentCompany) === self::normalizeName($ocrName);
        }
        $matchCredit = null;
        if ($ocrOk && $ocrCode !== '' && $currentCredit !== '') {
            $matchCredit = $currentCredit === $ocrCode;
        }

        return [
            'ok' => $ocrOk,
            'ocr_ok' => $ocrOk,
            'name' => $ocrOk ? mb_substr($ocrName, 0, 80) : '',
            'company_name' => $ocrOk ? mb_substr($ocrName, 0, 80) : '',
            'credit_code' => $ocrOk ? mb_substr($ocrCode, 0, 40) : '',
            'legal_person' => $ocrOk ? mb_substr((string)($ocr['legal_person'] ?? ''), 0, 40) : '',
            'address' => $ocrOk ? mb_substr((string)($ocr['address'] ?? ''), 0, 160) : '',
            'business' => $ocrOk ? mb_substr((string)($ocr['business'] ?? ''), 0, 400) : '',
            'type' => $ocrOk ? mb_substr((string)($ocr['type'] ?? ''), 0, 80) : '',
            'period' => $ocrOk ? mb_substr((string)($ocr['period'] ?? ''), 0, 80) : '',
            'checked_at' => (string)($ocr['checked_at'] ?? date('Y-m-d H:i:s')),
            'source' => self::OCR_SOURCE,
            'cached' => !empty($ocr['cached']),
            'error' => $ocrOk ? '' : mb_substr((string)($ocr['error'] ?? 'OCR 未核对'), 0, 120),
            'image_hash' => md5($licenseUrl),
            'current' => ['company_name' => $currentCompany, 'credit_code' => $currentCredit],
            'match' => ['company_name' => $matchCompany, 'credit_code' => $matchCredit],
            'can_adopt' => $ocrOk,
        ];
    }

    // ================================================================ 3) 编辑记录

    public function editLog(int $applyId, int $limit = 50): array
    {
        if ($applyId <= 0) throw new ValidateException('缺少申请ID');
        $exists = Db::name(self::TABLE)->where('id', $applyId)->value('id');
        if (!$exists) throw new ValidateException('入驻申请不存在');
        $limit = max(1, min(100, $limit > 0 ? $limit : 50));
        $rows = Db::name(self::LOG_TABLE)->where('apply_id', $applyId)->order('id desc')->limit($limit)->select()->toArray();
        $list = [];
        foreach ($rows as $r) {
            $b = $this->decodeArray($r['before_json'] ?? '');
            $a = $this->decodeArray($r['after_json'] ?? '');
            $bf = is_array($b['fields'] ?? null) ? $b['fields'] : $b;
            $af = is_array($a['fields'] ?? null) ? $a['fields'] : $a;
            $changed = array_values(array_filter(array_map('trim', explode(',', (string)($r['changed_fields'] ?? ''))), function ($f) {
                return $f !== '';
            }));
            $changes = [];
            foreach ($changed as $f) {
                $changes[] = [
                    'field' => $f,
                    'label' => self::FIELD_LABELS[$f] ?? $f,
                    'before' => (string)($bf[$f] ?? ''),
                    'after' => (string)($af[$f] ?? ''),
                ];
            }
            $list[] = [
                'id' => (int)$r['id'],
                'apply_id' => (int)$r['apply_id'],
                'admin_id' => (int)$r['admin_id'],
                'admin_name' => (string)$r['admin_name'],
                'reason' => (string)$r['reason'],
                'changed_fields' => $changed,
                'changes' => $changes,
                'before' => $bf,
                'after' => $af,
                'completeness_before' => isset($b['completeness']) ? (int)$b['completeness'] : null,
                'completeness_after' => isset($a['completeness']) ? (int)$a['completeness'] : null,
                'license_ocr_before' => is_array($b['license_ocr'] ?? null) ? $b['license_ocr'] : [],
                'license_ocr_after' => is_array($a['license_ocr'] ?? null) ? $a['license_ocr'] : [],
                'merchant_sync' => is_array($a['merchant_sync'] ?? null) ? $a['merchant_sync'] : [],
                'time' => (string)$r['create_time'],
                'ip' => (string)$r['ip'],
            ];
        }
        return ['apply_id' => $applyId, 'count' => count($list), 'list' => $list];
    }

    // ================================================================ 4) 判权 + 预填元信息

    public function meta(int $applyId): array
    {
        if ($applyId <= 0) throw new ValidateException('缺少申请ID');
        $row = Db::name(self::TABLE)->where('id', $applyId)->find();
        if (!$row) throw new ValidateException('入驻申请不存在');
        $profile = $this->decodeArray($row['profile_json'] ?? '');
        $quals = $this->decodeArray($row['qualifications_json'] ?? '');
        $status = (int)($row['status'] ?? 0);
        $isDel = (int)($row['is_del'] ?? 0);
        $reason = '';
        if ($isDel === 1) $reason = '该申请已删除，不能编辑';
        elseif (!in_array($status, self::EDITABLE_STATUS, true)) $reason = '当前状态不允许编辑';
        $editable = $reason === '';

        $snap = $this->snapshot($row, $profile);
        $fields = [];
        foreach (self::FIELD_KEYS as $k) {
            $item = [
                'key' => $k,
                'label' => $k === 'company_name' ? '公司名称（须与营业执照一致）'
                    : ($k === 'credit_code' ? '统一社会信用代码（须与营业执照一致）'
                    : ($k === 'bank_name' ? '开户名称（选填，与公司名称一致）' : self::FIELD_LABELS[$k])),
                'value' => (string)($snap[$k] ?? ''),
                'maxlength' => self::FIELD_MAX[$k] ?? 60,
                'required' => in_array($k, self::FIELD_REQUIRED, true),
            ];
            if ($k === 'mer_type') {
                $item['options'] = self::MER_TYPES;
                if (!in_array($item['value'], self::MER_TYPES, true)) $item['value'] = self::normalizeMerType($item['value']);
            }
            $fields[] = $item;
        }

        $licenseUrl = $this->firstLicenseUrl($quals);
        $ocrSum = $this->storedOcrSummary($profile);
        $logCount = 0;
        try {
            $logCount = (int)Db::name(self::LOG_TABLE)->where('apply_id', $applyId)->count();
        } catch (\Throwable $e) {
        }
        $merId = (int)($row['mer_id'] ?? 0);
        $syncApplicable = ($status === 2);
        $merchantExists = null;
        if ($syncApplicable) {
            $merchantExists = $merId > 0
                && (bool)Db::name(self::MERCHANT_TABLE)->where('mer_id', $merId)->where('is_del', 0)->value('mer_id');
        }

        return [
            'can_edit' => $editable,
            'permitted' => true,
            'id' => $applyId,
            'apply_id' => $applyId,
            'status' => $status,
            'status_text' => self::STATUS_MAP[$status] ?? '未知',
            'editable' => $editable,
            'reason_not_editable' => $reason,
            'editable_status' => self::EDITABLE_STATUS,
            'fields' => $fields,
            'license' => [
                'uploaded' => $licenseUrl !== '',
                'ocr_checked' => !empty($ocrSum['checked']),
                'ocr' => $ocrSum,
            ],
            'edit_log_count' => $logCount,
            'sync_merchant' => [
                'applicable' => $syncApplicable,
                'mer_id' => $merId,
                'target' => $syncApplicable ? self::SYNC_TARGET : '',
                'merchant_exists' => $merchantExists,
                'fields' => array_merge(self::SYNC_MERCHANT_COLUMNS, self::SYNC_CONTACT_COLUMNS),
                'note' => '仅已通过申请（status=2）保存时同步；仅同步本次实际改动字段；不写登录账号/密码/权限/财务/归属/审核字段',
            ],
        ];
    }

    // ================================================================ 5) 已通过申请 → 商户主档/店铺展示同步（P1c）

    /**
     * 无变化/兜底无 patch 时的 sync_merchant 返回（不查商户、不写库；保持返回结构稳定）。
     */
    private function syncSkippedMeta(int $status, int $merId, string $reason): array
    {
        $applicable = ($status === 2);
        return [
            'applicable' => $applicable,
            'mer_id' => $merId,
            'target' => $applicable ? self::SYNC_TARGET : '',
            'synced' => false,
            'synced_fields' => [],
            'written_fields' => [],
            'skipped_fields' => [],
            'reason' => $applicable ? $reason : '',
            'message' => $applicable ? ('未同步：' . $reason) : '仅已通过申请（status=2）同步商户主档/店铺展示',
        ];
    }

    /**
     * 在调用方事务内执行：按审批口径把本次实际改动字段同步到商户主档/对外联系方式。
     * 任何写库失败抛异常 → 外层事务整体回滚（申请/日志/商户主档一致）。
     * 商户不存在/已删除/未绑定（mer_id=0）不抛异常：仅改申请，返回 synced=false + reason。
     *
     * 映射口径（生产审批实况）：
     *   mer_name→merchant.mer_name、contact_name→merchant.real_name、phone→merchant.mer_phone、
     *   city→merchant.mer_address（审批经 meishida_merchant_apply_ext.address）；
     *   service_time→merchant_contact.service_time、phone→merchant_contact.contact_phone
     *   （仅当联系方式现值=改前申请值或为空，避免覆盖商户自设）。
     * 不写：mer_city（审批未写；分润 V2 城市规则读取）、mer_info/service_phone（审批未写，商户工作台维护）、
     *   公司名/信用代码/类目/类型/品牌/备注/开户名（审批未落商户主档，保留申请+profile）、
     *   登录账号/密码/权限、财务/银行卡/佣金/归属、审核字段。
     */
    private function syncMerchantInTransaction(int $status, int $merId, array $before, array $after, array $updated): array
    {
        $applicable = ($status === 2);
        $out = [
            'applicable' => $applicable,
            'mer_id' => $merId,
            'target' => $applicable ? self::SYNC_TARGET : '',
            'synced' => false,
            'synced_fields' => [],
            'written_fields' => [],
            'skipped_fields' => [],
            'reason' => '',
            'message' => '',
            'warnings' => [],
        ];
        if (!$applicable) {
            $out['message'] = '仅已通过申请（status=2）同步商户主档/店铺展示';
            return $out;
        }
        if ($merId <= 0) {
            $out['reason'] = '未绑定商户（mer_id=0），未同步商户主档';
            $out['message'] = '未同步：' . $out['reason'];
            return $out;
        }
        $mer = Db::name(self::MERCHANT_TABLE)->where('mer_id', $merId)->lock(true)->find();
        if (!$mer || (int)($mer['is_del'] ?? 0) === 1) {
            $out['reason'] = '商户不存在或已删除，未同步商户主档';
            $out['message'] = '未同步：' . $out['reason'];
            return $out;
        }

        $changed = array_flip($updated);
        $merPatch = [];
        $contactPatch = [];
        $syncedFields = [];
        $skipped = [];
        $warnings = [];

        // 1) 商户主档：mer_name / real_name / mer_phone / mer_address
        $mapMerchant = [
            'mer_name' => 'mer_name',
            'contact_name' => 'real_name',
            'phone' => 'mer_phone',
            'city' => 'mer_address',
        ];
        foreach ($mapMerchant as $src => $col) {
            if (!isset($changed[$src])) continue;
            $new = (string)($after[$src] ?? '');
            $max = (int)(self::SYNC_MAX_LEN[$col] ?? 0);
            if ($max > 0 && mb_strlen($new) > $max) {
                $new = mb_substr($new, 0, $max);
                $warnings[] = self::SYNC_FIELD_LABELS[$col] . '超过 ' . $max . ' 字，商户主档已保留前 ' . $max . ' 字';
            }
            $cur = (string)($mer[$col] ?? '');
            if ($cur !== $new) $merPatch[$col] = $new;
            $syncedFields[] = $col;
        }

        // 2) 对外联系方式（merchant_contact）：受保护同步，仅当现值=改前申请值或为空
        $contact = null;
        if (isset($changed['service_time']) || isset($changed['phone'])) {
            $contact = Db::name(self::CONTACT_TABLE)->where('mer_id', $merId)->lock(true)->find();
        }
        if (isset($changed['service_time'])) {
            if (!$contact) {
                $skipped[] = ['field' => 'service_time', 'reason' => '未找到品牌对外联系方式记录，未同步'];
                $warnings[] = '服务时段未同步：未找到商户对外联系方式记录';
            } else {
                $cur = (string)($contact['service_time'] ?? '');
                if ($cur === '' || $cur === (string)($before['service_time'] ?? '')) {
                    if ($cur !== (string)($after['service_time'] ?? '')) $contactPatch['service_time'] = (string)($after['service_time'] ?? '');
                    $syncedFields[] = 'service_time';
                } else {
                    $skipped[] = ['field' => 'service_time', 'reason' => '品牌已自行设置对外服务时段，未覆盖'];
                    $warnings[] = '服务时段未同步：商户已自行设置对外服务时段';
                }
            }
        }
        if (isset($changed['phone'])) {
            if (!$contact) {
                $skipped[] = ['field' => 'contact_phone', 'reason' => '未找到品牌对外联系方式记录，未同步'];
            } else {
                $cur = (string)($contact['contact_phone'] ?? '');
                if ($cur === '' || $cur === (string)($before['phone'] ?? '')) {
                    if ($cur !== (string)($after['phone'] ?? '')) $contactPatch['contact_phone'] = (string)($after['phone'] ?? '');
                    $syncedFields[] = 'contact_phone';
                } else {
                    $skipped[] = ['field' => 'contact_phone', 'reason' => '品牌对外联系电话已单独设置，未覆盖'];
                    $warnings[] = '商户对外联系电话已单独设置，未同步为申请手机号';
                }
            }
        }

        // 3) 写入（与申请更新/编辑日志同一事务；失败抛异常由外层回滚）
        if ($merPatch) {
            $mn = Db::name(self::MERCHANT_TABLE)->where('mer_id', $merId)->where('is_del', 0)->update($merPatch);
            if (!$mn) throw new \RuntimeException('商户主档同步失败（影响行数为 0）');
        }
        if ($contactPatch) {
            $cn = Db::name(self::CONTACT_TABLE)->where('mer_id', $merId)->update($contactPatch);
            if (!$cn) throw new \RuntimeException('商户对外联系方式同步失败（影响行数为 0）');
        }

        $out['synced'] = true;
        $out['synced_fields'] = array_values(array_unique($syncedFields));
        $out['written_fields'] = array_values(array_unique(array_merge(array_keys($merPatch), array_keys($contactPatch))));
        $out['skipped_fields'] = $skipped;
        $out['warnings'] = array_values(array_unique($warnings));
        if ($out['synced_fields']) {
            $out['message'] = '已同步商户主档/店铺展示（商户#' . $merId . '）：' . implode(', ', $out['synced_fields']);
        } else {
            $out['message'] = '本次改动不涉及商户主档/店铺展示字段（商户#' . $merId . '）';
        }
        if ($skipped) {
            $out['message'] .= '；未同步：' . implode('、', array_map(function ($it) {
                return (string)($it['field'] ?? '');
            }, $skipped));
        }
        return $out;
    }

    /** 编辑日志 after_json 内的同步摘要（无 PII：仅字段名/mer_id/原因/跳过项） */
    private function syncSummaryForLog(array $s): array
    {
        return [
            'applicable' => !empty($s['applicable']),
            'mer_id' => (int)($s['mer_id'] ?? 0),
            'target' => (string)($s['target'] ?? ''),
            'synced' => !empty($s['synced']),
            'synced_fields' => array_values((array)($s['synced_fields'] ?? [])),
            'written_fields' => array_values((array)($s['written_fields'] ?? [])),
            'skipped_fields' => array_values((array)($s['skipped_fields'] ?? [])),
            'reason' => (string)($s['reason'] ?? ''),
        ];
    }

    /** update 返回给前端的 sync_merchant（无 PII：仅字段名/mer_id/原因/提示） */
    private function syncPublic(array $s): array
    {
        return [
            'applicable' => !empty($s['applicable']),
            'mer_id' => (int)($s['mer_id'] ?? 0),
            'target' => (string)($s['target'] ?? ''),
            'synced' => !empty($s['synced']),
            'synced_fields' => array_values((array)($s['synced_fields'] ?? [])),
            'written_fields' => array_values((array)($s['written_fields'] ?? [])),
            'skipped_fields' => array_values((array)($s['skipped_fields'] ?? [])),
            'reason' => (string)($s['reason'] ?? ''),
            'message' => (string)($s['message'] ?? ''),
        ];
    }

    /** 操作日志备注（无 PII） */
    private function operationLogRemark(int $applyId, int $merId, int $status, array $updated, array $sync): string
    {
        $parts = [];
        $parts[] = '编辑入驻资料#' . $applyId;
        $parts[] = '变更:' . (implode(',', $updated) ?: '无');
        if (!empty($sync['applicable'])) {
            if (!empty($sync['synced'])) {
                $fields = array_values((array)($sync['synced_fields'] ?? []));
                $parts[] = '同步商户主档#' . $merId . ($fields ? ':' . implode(',', $fields) : ':无商户字段变更');
            } else {
                $parts[] = '未同步商户主档#' . $merId . ':' . (string)($sync['reason'] ?? '未同步');
            }
        } else {
            $parts[] = '非已通过状态，仅更新申请';
        }
        return mb_substr(implode('；', $parts), 0, 250);
    }

    /** 操作日志 after_json（无 PII：仅字段名/mer_id/状态/同步摘要） */
    private function operationLogAfter(int $applyId, int $merId, int $status, array $updated, array $sync): array
    {
        return [
            'apply_id' => $applyId,
            'mer_id' => $merId,
            'status' => $status,
            'changed_fields' => array_values($updated),
            'sync_merchant' => $this->syncSummaryForLog($sync),
        ];
    }

    // ================================================================ 内部：入参

    /** 提取字段：扁平 + fields（fields 优先）+ 别名/profile 嵌套；兼容 fields JSON 字符串 */
    private function extractFieldInput(array $input): array
    {
        $flat = $this->pickFields($input);
        $fields = $input['fields'] ?? null;
        if (is_string($fields) && trim($fields) !== '') {
            $decoded = json_decode($fields, true);
            $fields = is_array($decoded) ? $decoded : null;
        }
        if (is_array($fields)) {
            $flat = array_merge($flat, $this->pickFields($fields));
        }
        return $flat;
    }

    private function pickFields(array $src): array
    {
        $out = [];
        foreach (self::FIELD_KEYS as $k) {
            if (array_key_exists($k, $src)) $out[$k] = $src[$k];
        }
        if (array_key_exists('license_name', $src)) $out['company_name'] = $src['license_name'];
        if (isset($src['profile']) && is_array($src['profile'])) {
            if (array_key_exists('license_name', $src['profile'])) $out['company_name'] = $src['profile']['license_name'];
            if (array_key_exists('credit_code', $src['profile'])) $out['credit_code'] = $src['profile']['credit_code'];
            if (isset($src['profile']['finance']) && is_array($src['profile']['finance'])
                && array_key_exists('bank_name', $src['profile']['finance'])) {
                $out['bank_name'] = $src['profile']['finance']['bank_name'];
            }
        }
        // 同一层级同时给 company_name 与 license_name 时，以 company_name 为准
        if (array_key_exists('company_name', $src)) $out['company_name'] = $src['company_name'];
        return $out;
    }

    // ================================================================ 内部：校验

    private function validateFields(array $v): void
    {
        $merName = trim((string)($v['mer_name'] ?? ''));
        if ($merName === '') throw new ValidateException('请填写店铺名称');
        if (mb_strlen($merName) > 60) throw new ValidateException('店铺名称最多 60 个字');

        $company = trim((string)($v['company_name'] ?? ''));
        if ($company === '') throw new ValidateException('请填写公司名称（须与营业执照一致）');
        if (mb_strlen($company) < 2 || mb_strlen($company) > 80) {
            throw new ValidateException('公司名称需为 2–80 个字（须与营业执照一致）');
        }

        $credit = trim((string)($v['credit_code'] ?? ''));
        if ($credit === '') {
            throw new ValidateException('请填写统一社会信用代码（须与营业执照一致）；可先点击「重新识别营业执照」补填');
        }
        if (!preg_match('/^[0-9A-Z]{18}$/', $credit)) {
            throw new ValidateException('统一社会信用代码应为 18 位字母/数字，请核对后重填');
        }

        $merType = self::normalizeMerType((string)($v['mer_type'] ?? ''));
        if (!in_array($merType, self::MER_TYPES, true)) {
            throw new ValidateException('品牌类型仅支持：品牌方/工厂、品牌方、经销商');
        }

        $contact = trim((string)($v['contact_name'] ?? ''));
        if ($contact === '') throw new ValidateException('请填写联系人姓名（1–30 个字）');
        if (mb_strlen($contact) > 30) throw new ValidateException('联系人姓名最多 30 个字');

        $phone = trim((string)($v['phone'] ?? ''));
        if (!preg_match('/^1\d{10}$/', $phone)) {
            throw new ValidateException('手机号格式不正确（应为 11 位大陆手机号）');
        }

        $category = trim((string)($v['category'] ?? ''));
        if ($category === '') throw new ValidateException('请填写经营类目');
        if (mb_strlen($category) > 60) throw new ValidateException('经营类目最多 60 个字');

        $city = trim((string)($v['city'] ?? ''));
        if ($city === '') throw new ValidateException('请填写所在城市');
        if (mb_strlen($city) > 60) throw new ValidateException('所在城市最多 60 个字');

        if (mb_strlen((string)($v['service_time'] ?? '')) > 100) throw new ValidateException('服务时段最多 100 个字');
        if (mb_strlen((string)($v['brand'] ?? '')) > 60) throw new ValidateException('品牌名称最多 60 个字');
        if (mb_strlen((string)($v['remark'] ?? '')) > 500) throw new ValidateException('备注最多 500 个字');
        if (mb_strlen((string)($v['bank_name'] ?? '')) > 60) throw new ValidateException('开户名称最多 60 个字');
    }

    // ================================================================ 内部：OCR

    /**
     * 识别营业执照（缓存 24h，与 JoinOcrController 同 key）。
     * 永不抛异常（失败返回 ok=false/error）；仅内部调用。
     */
    private function recognizeLicense(string $url, bool $force = false): array
    {
        $hash = md5($url);
        if ($url === '') return $this->failedOcrRow('', '未上传营业执照图片');
        $cacheKey = self::OCR_CACHE_PREFIX . $hash;
        if (!$force) {
            try {
                $cached = Cache::get($cacheKey);
            } catch (\Throwable $e) {
                $cached = null;
            }
            if (is_array($cached) && trim((string)($cached['name'] ?? '')) !== '') {
                $row = $this->normalizeOcrRow($cached, $url, true);
                if (!empty($row['ok'])) return $row;
            }
        }
        try {
            $raw = app()->make(TencentOcrService::class)->recognizeLicense($url);
            if (!is_array($raw)) return $this->failedOcrRow($hash, 'OCR 返回格式异常');
            $row = $this->normalizeOcrRow($raw, $url, false);
            if (!empty($row['ok'])) {
                try {
                    Cache::set($cacheKey, $row, self::OCR_CACHE_TTL);
                } catch (\Throwable $e) {
                }
            }
            return $row;
        } catch (\Throwable $e) {
            $msg = trim((string)$e->getMessage());
            return $this->failedOcrRow($hash, $msg !== '' ? $msg : 'OCR 识别失败');
        }
    }

    private function normalizeOcrRow(array $raw, string $url, bool $cached): array
    {
        $name = trim((string)($raw['name'] ?? ''));
        $ok = array_key_exists('ok', $raw) ? (bool)$raw['ok'] : ($name !== '');
        if ($name === '') $ok = false;
        $error = trim((string)($raw['error'] ?? ''));
        if (!$ok && $error === '') $error = $name === '' ? 'OCR 未识别到执照名称' : 'OCR 未核对';
        return [
            'ok' => $ok,
            'name' => mb_substr($name, 0, 80),
            'credit_code' => mb_substr(self::normalizeCreditCode((string)($raw['credit_code'] ?? '')), 0, 40),
            'legal_person' => mb_substr(trim((string)($raw['legal_person'] ?? '')), 0, 40),
            'address' => mb_substr(trim((string)($raw['address'] ?? '')), 0, 160),
            'business' => mb_substr(trim((string)($raw['business'] ?? '')), 0, 400),
            'type' => mb_substr(trim((string)($raw['type'] ?? '')), 0, 80),
            'period' => mb_substr(trim((string)($raw['period'] ?? '')), 0, 80),
            'checked_at' => (string)($raw['checked_at'] ?? date('Y-m-d H:i:s')),
            'source' => self::OCR_SOURCE,
            'error' => $ok ? '' : mb_substr($error, 0, 120),
            'image_hash' => md5($url),
            'cached' => $cached,
        ];
    }

    private function failedOcrRow(string $imageHash, string $error): array
    {
        return [
            'ok' => false, 'name' => '', 'credit_code' => '', 'legal_person' => '', 'address' => '',
            'business' => '', 'type' => '', 'period' => '', 'checked_at' => date('Y-m-d H:i:s'),
            'source' => self::OCR_SOURCE, 'error' => mb_substr($error !== '' ? $error : 'OCR 未核对', 0, 120),
            'image_hash' => $imageHash, 'cached' => false,
        ];
    }

    private function firstLicenseUrl(array $quals): string
    {
        $license = $quals['license'] ?? [];
        if (is_string($license)) $license = [$license];
        if (!is_array($license)) return '';
        foreach ($license as $u) {
            if (is_string($u) && trim($u) !== '') return trim($u);
        }
        return '';
    }

    // ================================================================ 内部：快照 / 工具

    private function snapshot(array $row, array $profile): array
    {
        $finance = is_array($profile['finance'] ?? null) ? $profile['finance'] : [];
        return [
            'mer_name' => (string)($row['mer_name'] ?? ''),
            'company_name' => (string)($profile['license_name'] ?? ''),
            'credit_code' => (string)($profile['credit_code'] ?? ''),
            'mer_type' => (string)($row['mer_type'] ?? ''),
            'category' => (string)($row['category'] ?? ''),
            'contact_name' => (string)($row['contact_name'] ?? ''),
            'phone' => (string)($row['phone'] ?? ''),
            'city' => (string)($row['city'] ?? ''),
            'service_time' => (string)($row['service_time'] ?? ''),
            'brand' => (string)($row['brand'] ?? ''),
            'remark' => (string)($row['remark'] ?? ''),
            'bank_name' => (string)($finance['bank_name'] ?? ''),
        ];
    }

    private function ocrSummary($ocr): array
    {
        $o = is_array($ocr) ? $ocr : [];
        return [
            'ok' => !empty($o['ok']),
            'checked' => !empty($o['checked']),
            'credit_checked' => !empty($o['credit_checked']),
            'name' => (string)($o['name'] ?? ''),
            'credit_code' => (string)($o['credit_code'] ?? ''),
            'checked_at' => (string)($o['checked_at'] ?? ''),
            'source' => (string)($o['source'] ?? ''),
            'error' => (string)($o['error'] ?? ''),
        ];
    }

    /** 已存在 profile.license_ocr 的展示摘要（兼容旧格式：无 checked 字段时按 ok 推断） */
    private function storedOcrSummary(array $profile): array
    {
        $s = is_array($profile['license_ocr'] ?? null) ? $profile['license_ocr'] : [];
        $sum = $this->ocrSummary($s);
        if (!$sum['checked'] && !empty($s['ok']) && $sum['name'] !== '') $sum['checked'] = true;
        return $sum;
    }

    private function decodeArray($json): array
    {
        if (is_array($json)) return $json;
        $s = trim((string)$json);
        if ($s === '') return [];
        $d = json_decode($s, true);
        return is_array($d) ? $d : [];
    }

    private function jsonOut($data, string $fallback = '{}'): string
    {
        $s = json_encode($data, JSON_UNESCAPED_UNICODE);
        return is_string($s) ? $s : $fallback;
    }

    // ================================================================ 静态：归一化（与 JoinRuleService/LicenseConsistencyService 等价）

    /** 公司名归一化：全半角括号统一、去空白/全角空格、小写；严格相等比较用 */
    public static function normalizeName(string $name): string
    {
        $s = trim($name);
        if ($s === '') return '';
        if (function_exists('mb_convert_kana')) $s = mb_convert_kana($s, 'as', 'UTF-8');
        $s = str_replace(['（', '）', '〔', '〕', '【', '】'], ['(', ')', '(', ')', '[', ']'], $s);
        $s = preg_replace('/[\s\x{3000}]+/u', '', $s);
        return mb_strtolower((string)$s);
    }

    /** 信用代码归一化：去空白、大写 */
    public static function normalizeCreditCode(string $code): string
    {
        return strtoupper((string)preg_replace('/\s+/', '', $code));
    }

    /** 兼容旧商户类型：生产商/工厂→品牌方/工厂；品牌商→品牌方（与 JoinRuleService::normalizeMerType 一致） */
    public static function normalizeMerType(string $type): string
    {
        $type = trim($type);
        $map = ['生产商/工厂' => '品牌方/工厂', '品牌商' => '品牌方'];
        return $map[$type] ?? $type;
    }
}
