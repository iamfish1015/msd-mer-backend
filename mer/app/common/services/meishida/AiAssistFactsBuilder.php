<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 审核助手：入驻申请事实包 + 规则清单构建器（确定性，不依赖模型）
// | 职责：
// |   1) 从 BetaApplyAdminRepository::detail() 结果按白名单取字段，组装最小化事实包（脱敏）；
// |   2) 生成检查清单（✅/❌/⚠️/⚪/👁 + 来源字段/规则/预审/材料/系统查重）；
// |   3) 本地查重（已有商户/同名申请/同手机号申请/黑名单）；
// |   4) 生成规则侧风险点、缺项白名单、证据 ref 白名单；
// |   5) 输出给模型的 payload（绝不包含手机号/联系人姓名/微信号/证件图 URL/银行卡/税号/uid/ip 等）。
// | 纯确定性逻辑：不读模型、不写业务表；仅 findDuplicates() 做只读查询。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;

class AiAssistFactsBuilder
{
    const SCENE = 'join_apply';
    const RULE_VERSION = '1.0';
    const SLA_HOURS = 24;

    const AD_WORDS = ['最低价', '全网最低', '第一', '最好', '最佳', '绝对', '国家级', '顶级', '100%', '保证'];
    const PLACEHOLDER_RE = '/(测试|test|demo|示例|占位|666|aaa|xxx|123|随便|临时|待定|未知|无)/iu';
    const COLD_HINT_RE = '/(冻|冷|生鲜|肉|水产|海鲜|预制|冰|雪糕|乳|禽|调理)/u';
    const IMPORT_HINT_RE = '/(进口|报关|检疫)/u';
    const VAGUE_LAUNCH_RE = '/(越快|尽快|随时|马上|立刻|待定|看情况)/u';

    /** 硬性必填清单项（缺失 → 不允许建议通过） */
    const HARD_REQUIRED_IDS = [
        'mer_name', 'mer_type', 'license_name', 'credit_code', 'category', 'city',
        'qual_license', 'qual_id_front', 'qual_id_back', 'apply_contact', 'contact_info',
    ];

    /** 缺项 → 对外话术缺项白名单（人工可读标签） */
    const RETURN_ITEM_MAP = [
        'qual_license' => '营业执照',
        'qual_id_front' => '法人身份证正面',
        'qual_id_back' => '法人身份证反面',
        'qual_food' => '食品经营许可证/备案/SC',
        'qual_brand_auth' => '品牌授权书/商标授权',
        'qual_cold_chain' => '冷链/冷库/工厂证明',
        'qual_test_report' => '商品检测报告',
        'qual_import_docs' => '进口报关单/检疫证明',
        'gallery' => '场地/商品照片',
        'mer_name' => '店铺名称',
        'mer_type' => '商户类型',
        'license_name' => '公司名称（需与营业执照一致）',
        'credit_code' => '统一社会信用代码（需与营业执照一致）',
        'license_period' => '营业执照营业期限',
        'license_type' => '执照类型与商户类型匹配',
        'license_address' => '执照住所与所在城市',
        'license_business' => '经营范围与经营类目',
        'license_legal_person' => '法人与联系人（需授权说明）',
        'image_reuse' => '资质图片复用',
        'bank_name' => '开户名称与执照名称',
        'brand' => '品牌名称',
        'category' => '完整经营类目',
        'city' => '所在城市',
        'sites' => '场地信息',
        'copy_quality' => '经营优势/冷链/运营说明',
        'price_range' => '价格区间',
        'launch_time' => '上线时间说明',
        'contact_info' => '对外联系方式',
        'apply_contact' => '申请联系人/手机号',
    ];

    // ================================================================ 入口

    /** 完整构建：事实包 + 规则清单 + 本地查重 */
    public function build(array $detail): array
    {
        $dup = $this->findDuplicates($detail);
        return $this->assemble($detail, $dup);
    }

    /**
     * 只读查重（当前申请 vs 库内其他申请 / merchant_admin / 黑名单）。
     * 只返回内部复核所需的最小标识；不返回手机号、其他商户名称（不进入模型 payload）。
     */
    public function findDuplicates(array $detail): array
    {
        $id = (int)($detail['id'] ?? 0);
        $phone = (string)($detail['phone'] ?? '');
        $merName = trim((string)($detail['mer_name'] ?? ''));
        $licenseName = trim((string)($detail['profile']['license_name'] ?? ''));
        $ownMerId = (int)($detail['mer_id'] ?? 0);
        $existingMerId = (int)($detail['existing_mer_id'] ?? 0);

        $sameName = [];
        $samePhone = [];
        $blacklistHit = 0;
        $blacklistConfigured = false;
        $blacklistError = false;

        try {
            if ($merName !== '') {
                $rows = Db::name('meishida_beta_apply')
                    ->where('is_del', 0)->where('id', '<>', $id)->where('mer_name', $merName)
                    ->field('id,status,mer_id')->order('id desc')->limit(20)->select()->toArray();
                foreach ($rows as $r) {
                    $sameName[] = ['id' => (int)$r['id'], 'status' => (int)$r['status'], 'mer_id' => (int)$r['mer_id']];
                }
            }
        } catch (\Throwable $e) {
            // 查重失败不阻断主流程（降级为"未完成查重"提示）
        }
        try {
            if ($phone !== '') {
                $rows = Db::name('meishida_beta_apply')
                    ->where('is_del', 0)->where('id', '<>', $id)->where('phone', $phone)
                    ->field('id,status,mer_id')->order('id desc')->limit(20)->select()->toArray();
                foreach ($rows as $r) {
                    $samePhone[] = ['id' => (int)$r['id'], 'status' => (int)$r['status'], 'mer_id' => (int)$r['mer_id']];
                }
            }
        } catch (\Throwable $e) {
        }
        try {
            $total = (int)Db::name('meishida_blacklist')->where('status', 1)->count();
            $blacklistConfigured = $total > 0;
            $targets = array_values(array_unique(array_filter([$phone, $merName, $licenseName], function ($v) {
                return $v !== '';
            })));
            if ($targets) {
                $blacklistHit = (int)Db::name('meishida_blacklist')->where('status', 1)->whereIn('target_value', $targets)->count();
            }
        } catch (\Throwable $e) {
            $blacklistError = true;
        }

        return [
            'own_mer_id' => $ownMerId,
            'existing_mer_id' => $existingMerId,
            'same_name' => $sameName,
            'same_phone' => $samePhone,
            'blacklist_hit' => $blacklistHit,
            'blacklist_configured' => $blacklistConfigured,
            'blacklist_error' => $blacklistError,
            'checked_at' => date('Y-m-d H:i:s'),
        ];
    }

    /** 组装（纯逻辑，不读库；$dup 由 findDuplicates 提供，便于单测） */
    public function assemble(array $detail, array $dup = []): array
    {
        $id = (int)($detail['id'] ?? 0);
        $applySn = (string)($detail['apply_sn'] ?? ('RZ' . str_pad((string)$id, 6, '0', STR_PAD_LEFT)));
        $profile = is_array($detail['profile'] ?? null) ? $detail['profile'] : [];
        $quals = is_array($detail['qualifications'] ?? null) ? $detail['qualifications'] : [];
        $products = is_array($detail['products'] ?? null) ? array_values($detail['products']) : [];
        $sites = is_array($detail['sites'] ?? null) ? array_values($detail['sites']) : [];
        $images = is_array($detail['images'] ?? null) ? array_values($detail['images']) : [];
        $quality = is_array($detail['quality'] ?? null) ? $detail['quality'] : [];
        $warnings = is_array($quality['warnings'] ?? null) ? array_values($quality['warnings']) : [];
        $blocking = is_array($quality['blocking'] ?? null) ? array_values($quality['blocking']) : [];

        $merName = trim((string)($detail['mer_name'] ?? ''));
        $merTypeRaw = trim((string)($detail['mer_type'] ?? ''));
        $merType = JoinRuleService::normalizeMerType($merTypeRaw);
        $category = trim((string)($detail['category'] ?? ''));
        $city = trim((string)($detail['city'] ?? ''));
        $brand = trim((string)($detail['brand'] ?? ''));
        $licenseName = trim((string)($profile['license_name'] ?? ''));
        $companyName = $licenseName; // 公司名称（用户核对确认值/OCR）；店铺名 mer_name 可≠公司名
        $trademarkName = trim((string)($profile['trademark_name'] ?? ''));
        $advantages = trim((string)($profile['advantages'] ?? ''));
        $coldChain = trim((string)($profile['cold_chain'] ?? ''));
        $operation = trim((string)($profile['operation'] ?? ''));
        $settlement = trim((string)($profile['settlement'] ?? ''));
        $delivery = is_array($profile['delivery'] ?? null) ? array_values($profile['delivery']) : [];
        $launchTime = trim((string)($profile['launch_time'] ?? ''));
        $launchNote = trim((string)($profile['launch_time_note'] ?? ''));
        $priceRange = trim((string)($detail['price_range'] ?? ''));
        $remark = trim((string)($detail['remark'] ?? ''));
        $serviceTime = trim((string)($detail['service_time'] ?? ''));
        $contactShow = (int)($detail['contact_show'] ?? 0);
        $contactName = trim((string)($detail['contact_name'] ?? ''));
        $phone = trim((string)($detail['phone'] ?? ''));
        $contactPhone = trim((string)($detail['contact_phone'] ?? ''));
        $contactWechat = trim((string)($detail['contact_wechat'] ?? ''));
        $waitHours = (int)($detail['wait_hours'] ?? 0);
        $overdue = !empty($detail['overdue']);
        $resubmitCount = (int)($detail['resubmit_count'] ?? 0);
        $status = (int)($detail['status'] ?? 0);
        $returnReason = trim((string)($detail['return_reason'] ?? ''));
        $rejectReason = trim((string)($detail['reject_reason'] ?? ''));
        $galleryCount = count($images);
        $productCount = count($products);
        $siteCount = count($sites);

        $pre = $this->preReviewIndex($warnings, $blocking);

        // ---------------------------------------------------------------- 执照 OCR 一致性（P0 Bug 修复）
        // 优先使用上游（AiAssistService）注入的真实 OCR 评估；直接调用 builder 时仅用已存 profile.license_ocr（不触网）。
        $licenseEval = is_array($detail['license_consistency'] ?? null) ? $detail['license_consistency'] : null;
        if ($licenseEval === null) {
            try {
                $noOcr = function () { throw new \RuntimeException('ocr_not_loaded_in_builder'); };
                $svc = new LicenseConsistencyService($noOcr, function () { return null; }, function () {}, null, function () { return ''; });
                $licenseEval = $svc->evaluate($detail, ['force_ocr' => false]);
            } catch (\Throwable $e) {
                $licenseEval = null;
            }
        }
        $ocrOk = !empty($licenseEval['ocr_ok']);
        $licenseOcr = is_array($licenseEval['license_ocr'] ?? null) ? $licenseEval['license_ocr'] : [];
        $consistency = is_array($licenseEval['consistency'] ?? null) ? $licenseEval['consistency'] : [];
        $hardFail = is_array($licenseEval['hard_fail'] ?? null) ? $licenseEval['hard_fail'] : [];
        $hardFailCodes = array_values(array_map(function ($h) { return (string)($h['code'] ?? ''); }, $hardFail));
        $lcByKey = [];
        foreach ($consistency as $c) {
            if (is_array($c) && isset($c['key'])) $lcByKey[(string)$c['key']] = $c;
        }

        // 业务类型推断
        $textAll = implode(' ', [$merName, $category, $brand, $licenseName, $advantages, $coldChain, $operation, $remark]);
        $isCold = (bool)preg_match(self::COLD_HINT_RE, $textAll);
        $isImport = false;
        foreach ($products as $p) {
            if ((int)($p['is_import'] ?? 0) === 1) {
                $isImport = true;
                break;
            }
        }
        if (!$isImport && preg_match(self::IMPORT_HINT_RE, $textAll)) $isImport = true;
        $isFactory = in_array($merType, ['品牌方/工厂', '品牌方'], true);
        $isBrandType = in_array($merType, ['品牌方/工厂', '品牌方'], true);

        $redactions = 0;
        $checklist = [];
        $add = function (string $id, string $group, string $label, string $status, string $statusText,
                         bool $required, string $severity, string $detail, array $evidence = [], string $source = 'rule')
        use (&$checklist) {
            $checklist[] = [
                'id' => $id,
                'group' => $group,
                'label' => $label,
                'status' => $status,
                'status_text' => $statusText,
                'required' => $required,
                'severity' => $severity,
                'detail' => mb_substr($detail, 0, 120),
                'evidence' => array_values($evidence),
                'source' => $source,
            ];
        };
        $ev = function (string $type, string $ref, string $label): array {
            return ['type' => $type, 'ref' => $ref, 'label' => $label];
        };

        // ---------------------------------------------------------------- A 主体与店铺
        $namePlaceholder = $merName === '' ? false : (
            (bool)preg_match(self::PLACEHOLDER_RE, $merName) || $pre['has']('placeholder_name')
        );
        // 店铺名称 = 展示名（可≠公司名）：仅占位/敏感/含公司字样但≠执照公司名时提示品牌授权；不因"店铺名≠执照"报错
        $shopCompanyLike = $merName !== '' && (bool)preg_match('/(公司|厂|商行)/u', $merName);
        $shopDiffers = false;
        if ($shopCompanyLike && $companyName !== '') {
            $shopDiffers = LicenseConsistencyService::compareNames($merName, $companyName)['match'] !== true;
        }
        if ($merName === '') {
            $add('mer_name', 'A 主体与店铺', '店铺名称（展示名）', 'missing', '未填写', true, 'high',
                '未填写店铺名称（展示名，必填）', [$ev('field', 'field:mer_name', '字段·店铺名称'), $ev('rule', 'rule:required.mer_name', '规则·店铺名称必填')]);
        } elseif ($namePlaceholder || $shopDiffers) {
            $parts = [];
            if ($namePlaceholder) $parts[] = '店铺名称疑似测试占位/临时名称，请核对是否为正式店铺名';
            if ($shopDiffers) $parts[] = '店铺名称含公司字样但与执照公司名称不同；如为品牌/店铺展示名请确认并补充品牌授权/说明（店铺名称无需与执照一致）';
            $evidence = [$ev('field', 'field:mer_name', '字段·店铺名称')];
            if ($pre['has']('placeholder_name')) $evidence[] = $ev('pre_review', 'pre_review:placeholder_name', '预审·测试占位');
            if ($shopDiffers) $evidence[] = $ev('field', 'field:profile.license_name', '字段·公司名称');
            $add('mer_name', 'A 主体与店铺', '店铺名称（展示名）', 'warn', '需核对', true, 'high', implode('；', $parts), $evidence);
        } else {
            $add('mer_name', 'A 主体与店铺', '店铺名称（展示名）', 'ok', '已填写', true, 'high',
                '已填写店铺名称（展示名；可与执照公司名称不同）', [$ev('field', 'field:mer_name', '字段·店铺名称')]);
        }

        $validMerTypes = ['品牌方/工厂', '品牌方', '经销商'];
        if ($merTypeRaw === '' || !in_array($merType, $validMerTypes, true)) {
            $add('mer_type', 'A 主体与店铺', '商户类型', 'missing', '未填写/无法识别', true, 'high',
                '未填写或无法识别商户类型（品牌方/工厂、品牌方、经销商）',
                [$ev('field', 'field:mer_type', '字段·商户类型'), $ev('rule', 'rule:required.mer_type', '规则·商户类型必填')]);
        } else {
            $add('mer_type', 'A 主体与店铺', '商户类型', 'ok', '已填写', true, 'high',
                '商户类型：' . $merType, [$ev('field', 'field:mer_type', '字段·商户类型')]);
        }

        // 营业执照名称：以 OCR 识别值 vs 填报公司名称为准（硬失败=名称不一致；OCR 未核对=需人工核对）
        $nameC = $lcByKey['license_name'] ?? null;
        $nameMatch = is_array($nameC) ? ($nameC['match'] ?? null) : null;
        $ocrNameVal = (string)($licenseOcr['name'] ?? '');
        $companyVal = $companyName !== '' ? $companyName : $ocrNameVal;
        if ($nameMatch === false) {
            $add('license_name', 'A 主体与店铺', '公司名称（执照）', 'fail', '不一致', true, 'high',
                (string)($nameC['detail'] ?? ('公司名称不一致：填报/确认「' . $companyVal . '」｜ 执照「' . $ocrNameVal . '」，请将公司名称改为与营业执照一致（或重新上传执照）后重新提交')),
                [$ev('ocr', 'ocr:license.name', 'OCR·公司名称'), $ev('field', 'field:profile.license_name', '字段·公司名称'), $ev('rule', 'rule:license_name_consistency', '规则·公司名称与执照一致')]);
        } elseif ($nameMatch === true) {
            $add('license_name', 'A 主体与店铺', '公司名称（执照）', 'ok', '一致', true, 'high',
                (string)($nameC['detail'] ?? '公司名称与执照名称一致'),
                [$ev('ocr', 'ocr:license.name', 'OCR·公司名称'), $ev('field', 'field:profile.license_name', '字段·公司名称')]);
        } elseif ($companyName === '') {
            $m = $ocrOk
                ? ('未填写/确认公司名称（OCR 识别为「' . $ocrNameVal . '」，请填写/确认公司名称，必填）')
                : '未填写公司名称（必填；OCR 未核对，请填写并人工核对）';
            $add('license_name', 'A 主体与店铺', '公司名称（执照）', 'missing', '未填写', true, 'high', $m,
                [$ev('manual', 'manual:license_ocr', '人工·执照 OCR 核对'), $ev('field', 'field:profile.license_name', '字段·公司名称'), $ev('rule', 'rule:required.license_name', '规则·公司名称必填')]);
        } else {
            $add('license_name', 'A 主体与店铺', '公司名称（执照）', 'warn', '需人工核对', true, 'high',
                '执照 OCR 未核对/未识别到名称：需人工看图核对公司名称「' . $companyName . '」与执照是否一致',
                [$ev('manual', 'manual:license_ocr', '人工·执照 OCR 核对'), $ev('field', 'field:profile.license_name', '字段·公司名称')]);
        }

        // 统一社会信用代码 ↔ OCR（不一致=hard_fail；空=missing；OCR 失败需手填/人工核对）
        $creditC = $lcByKey['credit_code'] ?? null;
        $creditMatch = is_array($creditC) ? ($creditC['match'] ?? null) : null;
        $declaredCredit = trim((string)($profile['credit_code'] ?? ''));
        $ocrCredit = (string)($licenseOcr['credit_code'] ?? '');
        if ($creditMatch === false) {
            $add('credit_code', 'A 主体与店铺', '统一社会信用代码', 'fail', '不一致', true, 'high',
                (string)($creditC['detail'] ?? ('统一社会信用代码不一致：填写「' . $declaredCredit . '」｜ 执照「' . $ocrCredit . '」，请核对后重新提交')),
                [$ev('ocr', 'ocr:license.credit_code', 'OCR·统一社会信用代码'), $ev('field', 'field:profile.credit_code', '字段·统一社会信用代码'), $ev('rule', 'rule:credit_code_consistency', '规则·信用代码与执照一致')]);
        } elseif ($creditMatch === true) {
            $add('credit_code', 'A 主体与店铺', '统一社会信用代码', 'ok', '一致', true, 'high',
                (string)($creditC['detail'] ?? '统一社会信用代码与执照一致'),
                [$ev('ocr', 'ocr:license.credit_code', 'OCR·统一社会信用代码'), $ev('field', 'field:profile.credit_code', '字段·统一社会信用代码')]);
        } elseif ($declaredCredit === '') {
            $m = $ocrOk && $ocrCredit !== ''
                ? ('未填写统一社会信用代码（OCR 识别为「' . $ocrCredit . '」，请填写/确认，必填）')
                : '未填写统一社会信用代码（必填；OCR 未核对，请手填并人工核对）';
            $add('credit_code', 'A 主体与店铺', '统一社会信用代码', 'missing', '未填写', true, 'high', $m,
                [$ev('manual', 'manual:license_ocr', '人工·执照 OCR 核对'), $ev('field', 'field:profile.credit_code', '字段·统一社会信用代码'), $ev('rule', 'rule:required.credit_code', '规则·信用代码必填')]);
        } else {
            $add('credit_code', 'A 主体与店铺', '统一社会信用代码', 'warn', '需人工核对', true, 'high',
                '信用代码 OCR 未核对：需人工核对「' . $declaredCredit . '」与执照是否一致（以执照为准）',
                [$ev('manual', 'manual:license_ocr', '人工·执照 OCR 核对'), $ev('field', 'field:profile.credit_code', '字段·统一社会信用代码')]);
        }

        // 一致性矩阵其余项（A 主体与店铺）
        $typeC = $lcByKey['license_type'] ?? null;
        $typeMatch = is_array($typeC) ? ($typeC['match'] ?? null) : null;
        $add('license_type', 'A 主体与店铺', '执照类型↔商户类型',
            $typeMatch === true ? 'ok' : 'warn',
            $typeMatch === true ? '匹配' : '需核对', false, 'medium',
            (string)($typeC['detail'] ?? 'OCR 未核对，需人工核对执照类型与商户类型'),
            [$ev('ocr', 'ocr:license.type', 'OCR·执照类型'), $ev('field', 'field:mer_type', '字段·商户类型')]);

        $addrC = $lcByKey['license_address'] ?? null;
        $addrMatch = is_array($addrC) ? ($addrC['match'] ?? null) : null;
        $add('license_address', 'A 主体与店铺', '执照住所↔所在城市',
            $addrMatch === true ? 'ok' : 'warn',
            $addrMatch === true ? '一致' : '需核对', false, $addrMatch === false ? 'high' : 'medium',
            (string)($addrC['detail'] ?? 'OCR 未核对，需人工核对执照住所与所在城市'),
            [$ev('ocr', 'ocr:license.address', 'OCR·执照住所'), $ev('field', 'field:city', '字段·所在城市')]);

        $bizC = $lcByKey['license_business'] ?? null;
        $bizMatch = is_array($bizC) ? ($bizC['match'] ?? null) : null;
        $add('license_business', 'A 主体与店铺', '经营范围↔经营类目',
            $bizMatch === true ? 'ok' : 'warn',
            $bizMatch === true ? '匹配' : '需核对', false, $bizMatch === false ? 'high' : 'medium',
            (string)($bizC['detail'] ?? 'OCR 未核对，需人工核对经营范围与经营类目'),
            [$ev('ocr', 'ocr:license.business', 'OCR·经营范围'), $ev('field', 'field:category', '字段·经营类目')]);

        $legalC = $lcByKey['legal_person_contact'] ?? null;
        $legalMatch = is_array($legalC) ? ($legalC['match'] ?? null) : null;
        $add('license_legal_person', 'A 主体与店铺', '法人↔联系人',
            $legalMatch === true ? 'ok' : 'warn',
            $legalMatch === true ? '一致' : '需核对', false, 'medium',
            (string)($legalC['detail'] ?? 'OCR 未核对，需人工核对联系人与法人关系（非法人联系人需授权说明）'),
            [$ev('ocr', 'ocr:license.legal_person', 'OCR·法人（脱敏）'), $ev('field', 'field:apply_contact', '字段·联系人')]);

        $creditC = $lcByKey['credit_code'] ?? null;
        $creditMatch = is_array($creditC) ? ($creditC['match'] ?? null) : null;
        $add('license_credit_code', 'A 主体与店铺', '信用代码↔填报',
            $creditMatch === true ? 'ok' : ($creditMatch === null ? 'na' : 'warn'),
            $creditMatch === true ? '一致' : ($creditMatch === null ? '未填/未识别（选填）' : '需核对'), false, 'medium',
            (string)($creditC['detail'] ?? '未填信用代码或未识别（选填，P1 字段）'),
            [$ev('ocr', 'ocr:license.credit_code', 'OCR·信用代码'), $ev('field', 'field:profile.credit_code', '字段·信用代码')]);

        $bankC = $lcByKey['bank_name'] ?? null;
        $bankMatch = is_array($bankC) ? ($bankC['match'] ?? null) : null;
        $bankFilled = trim((string)($profile['finance']['bank_name'] ?? '')) !== '';
        // 2026-12-22 Linf：个体户的收款账户开户名 = 经营者姓名，本来就与字号（执照名称）不同 ——
        //   个体户不一致只作「需人工核对」，不判 fail；企业才要求严格一致。
        // 2026-12-22 B1 修：原来只看 $profile['mer_type'] 里有没有「个体/个人」两个字，
        //   但主体的权威判定是 subject_type 枚举（SUBJECT_TYPE_INDIVIDUAL）—— 提交流程走微信进件的单子
        //   mer_type 是「品牌方/工厂/批发商」这类经营角色，根本不含「个体」→ 个体户被误判成企业 → 判 fail。
        //   现统一走 LicenseConsistencyService::isIndividualSubject()（subject_type 权威 + mer_type 兜底）。
        $isIndividual = LicenseConsistencyService::isIndividualSubject($detail, $profile);
        if ($bankMatch === false && $isIndividual) {
            $add('bank_name', 'A 主体与店铺', '开户名称↔执照名称', 'warn', '个体户允许不同（需人工核对）', false, 'medium',
                (string)($bankC['detail'] ?? '个体户收款账户开户名通常为经营者姓名，可与字号不同；请人工核对经营者身份'),
                [$ev('field', 'field:profile.finance.bank_name', '字段·开户名称'), $ev('manual', 'manual:license_ocr', '人工·执照/经营者核对')]);
        } elseif ($bankMatch === false) {
            $add('bank_name', 'A 主体与店铺', '开户名称↔执照名称', 'fail', '不一致', false, 'high',
                (string)($bankC['detail'] ?? '开户名称与执照名称不一致，请统一后重新提交'),
                [$ev('field', 'field:profile.finance.bank_name', '字段·开户名称'), $ev('ocr', 'ocr:license.name', 'OCR·执照名称')]);
        } elseif (!$bankFilled) {
            $add('bank_name', 'A 主体与店铺', '开户名称↔执照名称', 'na', '未填写（选填）', false, 'low',
                (string)($bankC['detail'] ?? ($isIndividual
                    ? '未填写开户名称（选填；个体户开户名一般为经营者姓名，可与字号不同）'
                    : '未填写开户名称（选填；如填写须与执照名称一致）')),
                [$ev('field', 'field:profile.finance.bank_name', '字段·开户名称')]);
        } elseif ($bankMatch === true) {
            $add('bank_name', 'A 主体与店铺', '开户名称↔执照名称', 'ok', '一致', false, 'high',
                (string)($bankC['detail'] ?? '开户名称与执照名称一致'),
                [$ev('field', 'field:profile.finance.bank_name', '字段·开户名称'), $ev('ocr', 'ocr:license.name', 'OCR·执照名称')]);
        } else {
            $add('bank_name', 'A 主体与店铺', '开户名称↔执照名称', 'warn', '需人工核对', false, 'high',
                (string)($bankC['detail'] ?? '缺少执照名称，无法核对开户名称'),
                [$ev('field', 'field:profile.finance.bank_name', '字段·开户名称'), $ev('manual', 'manual:license_ocr', '人工·执照 OCR 核对')]);
        }

        $categoryCodeOnly = $category !== '' && (preg_match('/^\d+$/', $category) || mb_strlen($category) <= 2);
        if ($category === '') {
            $add('category', 'A 主体与店铺', '经营类目', 'missing', '未填写', true, 'high',
                '未填写经营类目（必填）',
                [$ev('field', 'field:category', '字段·经营类目'), $ev('rule', 'rule:required.category', '规则·类目必填')]);
        } elseif ($categoryCodeOnly) {
            $evidence = [$ev('field', 'field:category', '字段·经营类目'), $ev('rule', 'rule:category_code', '规则·类目需完整名称')];
            if ($pre['has']('category_code')) $evidence[] = $ev('pre_review', 'pre_review:category_code', '预审·类目仅代码');
            $add('category', 'A 主体与店铺', '经营类目', 'warn', '类目不完整', true, 'high',
                '经营类目仅填写代码/过短，请补充完整类目名称', $evidence);
        } else {
            $add('category', 'A 主体与店铺', '经营类目', 'ok', '已填写', true, 'high',
                '经营类目：' . $category, [$ev('field', 'field:category', '字段·经营类目')]);
        }

        if ($city === '') {
            $add('city', 'A 主体与店铺', '所在城市/区域', 'missing', '未填写', true, 'high', '未填写所在城市/区域（必填）',
                [$ev('field', 'field:city', '字段·城市'), $ev('rule', 'rule:required.city', '规则·城市必填')]);
        } else {
            $add('city', 'A 主体与店铺', '所在城市/区域', 'ok', '已填写', true, 'high',
                '已填写所在城市/区域', [$ev('field', 'field:city', '字段·城市')]);
        }

        if ($isBrandType && $brand === '') {
            $evidence = [$ev('field', 'field:brand', '字段·品牌'), $ev('rule', 'rule:brand_missing', '规则·品牌方需品牌')];
            if ($pre['has']('brand_missing')) $evidence[] = $ev('pre_review', 'pre_review:brand_missing', '预审·品牌缺失');
            $add('brand', 'A 主体与店铺', '品牌与类型匹配', 'warn', '品牌缺失', false, 'high',
                '商户类型为' . $merType . '但未填写品牌名称；品牌授权材料也需补充', $evidence);
        } elseif ($brand === '') {
            $add('brand', 'A 主体与店铺', '品牌与类型匹配', 'warn', '品牌未填', false, 'medium',
                '未填写经销品牌（如有品牌请补充，便于核对品牌授权）', [$ev('field', 'field:brand', '字段·品牌')]);
        } else {
            $add('brand', 'A 主体与店铺', '品牌与类型匹配', 'ok', '已填写', false, 'medium',
                '已填写品牌名称' . ($isBrandType ? '' : '（经销商）'), [$ev('field', 'field:brand', '字段·品牌')]);
        }

        if ($priceRange === '') {
            $add('price_range', 'A 主体与店铺', '价格区间', 'warn', '未填写', false, 'low',
                '未填写价格区间（参考项，不影响硬门槛）', [$ev('field', 'field:price_range', '字段·价格区间')]);
        } else {
            $add('price_range', 'A 主体与店铺', '价格区间', 'ok', '已填写', false, 'low',
                '已填写价格区间', [$ev('field', 'field:price_range', '字段·价格区间')]);
        }

        if ($launchTime === '' && $launchNote === '') {
            $add('launch_time', 'A 主体与店铺', '上线时间/合作诉求', 'warn', '未填写', false, 'low',
                '未填写期望上线时间/合作诉求（参考项）', [$ev('field', 'field:profile.launch_time', '字段·上线时间')]);
        } elseif ($launchTime === '其他' && $launchNote === '') {
            $add('launch_time', 'A 主体与店铺', '上线时间/合作诉求', 'missing', '需补充说明', false, 'high',
                '上线时间选择「其他」但未填写说明（规则必填）',
                [$ev('field', 'field:profile.launch_time', '字段·上线时间'), $ev('field', 'field:profile.launch_time_note', '字段·上线说明')]);
        } elseif (preg_match(self::VAGUE_LAUNCH_RE, $launchTime)) {
            $add('launch_time', 'A 主体与店铺', '上线时间/合作诉求', 'warn', '表述较模糊', false, 'low',
                '上线时间表述较模糊（如「' . mb_substr($launchTime, 0, 12) . '」），建议确认具体时间',
                [$ev('field', 'field:profile.launch_time', '字段·上线时间')]);
        } else {
            $add('launch_time', 'A 主体与店铺', '上线时间/合作诉求', 'ok', '已填写', false, 'low',
                '已填写上线时间/合作诉求', [$ev('field', 'field:profile.launch_time', '字段·上线时间')]);
        }

        // ---------------------------------------------------------------- B 资质材料
        $qCount = function (string $key) use ($quals): int {
            $v = $quals[$key] ?? [];
            return is_array($v) ? count(array_filter($v, function ($u) {
                return is_string($u) && trim($u) !== '';
            })) : 0;
        };
        $qLicense = $qCount('license');
        $qIdFront = $qCount('id_front');
        $qIdBack = $qCount('id_back');
        $qFoodLicense = $qCount('food_license');
        $qFoodFiling = $qCount('food_filing');
        $qSc = $qCount('sc_license');
        $qCold = $qCount('cold_chain_proof');
        $qBrandAuth = $qCount('brand_auth');
        $qTest = $qCount('test_report');
        $qImport = $qCount('import_docs');
        $qOther = $qCount('other');
        $foodTypes = [];
        if ($qFoodLicense > 0) $foodTypes[] = '食品经营许可证';
        if ($qFoodFiling > 0) $foodTypes[] = '仅销售预包装食品备案';
        if ($qSc > 0) $foodTypes[] = 'SC 生产许可证';

        if ($qLicense === 0) {
            $add('qual_license', 'B 资质材料', '营业执照', 'missing', '未上传', true, 'high',
                '未上传营业执照（硬性必传）；OCR/清晰度/有效期需人工核对',
                [$ev('material', 'material:license', '材料·营业执照'), $ev('rule', 'rule:qualifications.license.required', '规则·执照必传')]);
        } else {
            $add('qual_license', 'B 资质材料', '营业执照', 'ok', '已上传', true, 'high',
                '已上传 ' . $qLicense . ' 张；' . ($ocrOk ? 'OCR 已识别名称/期限等（仍可能识别误差），清晰度/真伪需人工看图核对' : 'OCR 未核对，清晰度/名称/期限/真伪需人工看图核对'),
                [$ev('material', 'material:license', '材料·营业执照'), $ev('rule', 'rule:qualifications.license.required', '规则·执照必传')]);
        }
        // 营业执照 OCR 核验 / 营业期限（B 资质材料）
        if ($ocrOk) {
            $add('license_ocr', 'B 资质材料', '营业执照 OCR 核验', 'ok', '已识别', true, 'high',
                '腾讯云 OCR 已识别（' . (string)($licenseOcr['source'] ?? 'tencent_ocr') . '，' . (string)($licenseOcr['checked_at'] ?? '') . '）：名称、信用代码、法人、住所、经营范围、类型、期限；清晰度/真伪仍需人工看图核对',
                [$ev('ocr', 'ocr:license.name', 'OCR·执照名称'), $ev('rule', 'rule:license_ocr', '规则·执照 OCR 核验')]);
        } else {
            $add('license_ocr', 'B 资质材料', '营业执照 OCR 核验', 'warn', '未核对（需人工）', true, 'high',
                'OCR 未核对：' . ((string)($licenseOcr['error'] ?? '') ?: '识别失败/未配置') . '；须人工看图核对执照名称/期限/清晰度（通过前需勾选已人工核对执照）',
                [$ev('manual', 'manual:license_ocr', '人工·执照 OCR 核对'), $ev('rule', 'rule:license_ocr', '规则·执照 OCR 核验')]);
        }
        $periodC = $lcByKey['license_period'] ?? null;
        $periodMatch = is_array($periodC) ? ($periodC['match'] ?? null) : null;
        if ($periodMatch === false) {
            $add('license_period', 'B 资质材料', '营业执照营业期限', 'fail', '已过期', true, 'high',
                (string)($periodC['detail'] ?? '营业执照已过营业期限，请更换有效执照'),
                [$ev('ocr', 'ocr:license.period', 'OCR·营业期限'), $ev('field', 'field:qualifications.license', '字段·营业执照')]);
        } elseif (is_array($periodC) && ($periodC['severity'] ?? '') === 'medium' && $periodMatch === true) {
            $add('license_period', 'B 资质材料', '营业执照营业期限', 'warn', '即将到期', false, 'medium',
                (string)($periodC['detail'] ?? '营业执照即将到期，请提醒续期'),
                [$ev('ocr', 'ocr:license.period', 'OCR·营业期限'), $ev('field', 'field:qualifications.license', '字段·营业执照')]);
        } elseif ($periodMatch === true) {
            $add('license_period', 'B 资质材料', '营业执照营业期限', 'ok', '有效期内', true, 'high',
                (string)($periodC['detail'] ?? '营业执照在有效期内'),
                [$ev('ocr', 'ocr:license.period', 'OCR·营业期限')]);
        } else {
            $add('license_period', 'B 资质材料', '营业执照营业期限', 'warn', '需人工核对', false, 'high',
                (string)($periodC['detail'] ?? '营业期限未识别，需人工核对是否在有效期内'),
                [$ev('manual', 'manual:license_ocr', '人工·执照 OCR 核对'), $ev('ocr', 'ocr:license.period', 'OCR·营业期限')]);
        }
        if ($qIdFront === 0) {
            $add('qual_id_front', 'B 资质材料', '法人身份证正面', 'missing', '未上传', true, 'high',
                '未上传法人身份证正面（硬性必传）；清晰度/有效期需人工看图核对',
                [$ev('material', 'material:id_front', '材料·身份证正面'), $ev('rule', 'rule:qualifications.id_front.required', '规则·身份证正面必传')]);
        } else {
            $add('qual_id_front', 'B 资质材料', '法人身份证正面', 'ok', '已上传', true, 'high',
                '已上传 ' . $qIdFront . ' 张；清晰度/有效期需人工看图核对',
                [$ev('material', 'material:id_front', '材料·身份证正面'), $ev('rule', 'rule:qualifications.id_front.required', '规则·身份证正面必传')]);
        }
        if ($qIdBack === 0) {
            $add('qual_id_back', 'B 资质材料', '法人身份证反面', 'missing', '未上传', true, 'high',
                '未上传法人身份证反面（硬性必传）；清晰度/有效期需人工看图核对',
                [$ev('material', 'material:id_back', '材料·身份证反面'), $ev('rule', 'rule:qualifications.id_back.required', '规则·身份证反面必传')]);
        } else {
            $add('qual_id_back', 'B 资质材料', '法人身份证反面', 'ok', '已上传', true, 'high',
                '已上传 ' . $qIdBack . ' 张；清晰度/有效期需人工看图核对',
                [$ev('material', 'material:id_back', '材料·身份证反面'), $ev('rule', 'rule:qualifications.id_back.required', '规则·身份证反面必传')]);
        }
        if (!$foodTypes) {
            $evidence = [$ev('rule', 'rule:qualifications.food.deferred', '规则·食品资质可后补')];
            if ($pre['hasField']('qualifications.food') || $pre['hasField']('qualifications.sc_license') || $pre['hasCode']('deferred')) {
                $evidence[] = $ev('pre_review', 'pre_review:qualifications.food', '预审·食品资质缺少');
            }
            $d = '食品经营许可证、仅销售预包装食品备案、SC 生产许可证均未上传（可后补，初审前需补）';
            if ($merType === '品牌方/工厂') $d .= '；品牌方/工厂建议补充 SC 生产许可证';
            $add('qual_food', 'B 资质材料', '食品经营许可证/备案/SC', 'warn', '未上传（可后补，初审前需补）', false, 'high', $d, $evidence);
        } else {
            $add('qual_food', 'B 资质材料', '食品经营许可证/备案/SC', 'ok', '已上传', false, 'high',
                '已上传：' . implode('、', $foodTypes),
                [$ev('material', 'material:food', '材料·食品资质'), $ev('rule', 'rule:qualifications.food.deferred', '规则·食品资质可后补')]);
        }

        if ($qBrandAuth === 0) {
            $evidence = [$ev('rule', 'rule:qualifications.brand_auth.deferred', '规则·品牌授权可后补')];
            if ($pre['hasField']('qualifications.brand_auth')) $evidence[] = $ev('pre_review', 'pre_review:qualifications.brand_auth', '预审·品牌授权未传');
            $add('qual_brand_auth', 'B 资质材料', '品牌授权书/商标授权', 'warn', '未上传', false, 'medium',
                ($isBrandType ? '品牌方/品牌类型建议补充品牌授权或商标证明' : '未上传品牌授权书/商标授权（按经营类型补充）'), $evidence);
        } else {
            $add('qual_brand_auth', 'B 资质材料', '品牌授权书/商标授权', 'ok', '已上传', false, 'medium',
                '已上传 ' . $qBrandAuth . ' 张品牌/商标授权', [$ev('material', 'material:brand_auth', '材料·品牌授权')]);
        }

        $coldSeverity = $isCold ? 'high' : 'medium';
        if ($qCold === 0) {
            $evidence = [$ev('rule', 'rule:qualifications.cold_chain.deferred', '规则·冷链证明可后补')];
            if ($pre['hasField']('qualifications.cold_chain_proof')) $evidence[] = $ev('pre_review', 'pre_review:qualifications.cold_chain_proof', '预审·冷链证明未传');
            $add('qual_cold_chain', 'B 资质材料', '冷链/冷库/工厂证明', 'warn', '未上传', false, $coldSeverity,
                '未上传工厂/冷库/冷链证明' . ($isCold ? '（经营涉及冷链/冻品/生鲜，建议初审前补充）' : '（按经营类型补充）'), $evidence);
        } else {
            $add('qual_cold_chain', 'B 资质材料', '冷链/冷库/工厂证明', 'ok', '已上传', false, $coldSeverity,
                '已上传 ' . $qCold . ' 张冷链/冷库/工厂证明', [$ev('material', 'material:cold_chain_proof', '材料·冷链证明')]);
        }

        $testSeverity = ($isCold || $isFactory) ? 'medium' : 'low';
        if ($qTest === 0) {
            $evidence = [$ev('rule', 'rule:qualifications.test_report.deferred', '规则·检测报告可后补')];
            if ($pre['hasField']('qualifications.test_report')) $evidence[] = $ev('pre_review', 'pre_review:qualifications.test_report', '预审·检测报告未传');
            $add('qual_test_report', 'B 资质材料', '商品检测报告', 'warn', '未上传', false, $testSeverity,
                '未上传商品检测报告（按品类/客户要求补充）', $evidence);
        } else {
            $add('qual_test_report', 'B 资质材料', '商品检测报告', 'ok', '已上传', false, $testSeverity,
                '已上传 ' . $qTest . ' 张商品检测报告', [$ev('material', 'material:test_report', '材料·检测报告')]);
        }

        if ($qImport > 0) {
            $add('qual_import_docs', 'B 资质材料', '进口报关单/检疫证明', 'ok', '已上传', false, 'medium',
                '已上传 ' . $qImport . ' 张进口报关/检疫材料', [$ev('material', 'material:import_docs', '材料·进口单证')]);
        } elseif ($isImport) {
            $add('qual_import_docs', 'B 资质材料', '进口报关单/检疫证明', 'warn', '未上传', false, 'medium',
                '涉及进口商品/进口业务，未上传报关单/入境货物检验检疫证明', [$ev('rule', 'rule:qualifications.import_docs.deferred', '规则·进口单证可后补')]);
        } else {
            $add('qual_import_docs', 'B 资质材料', '进口报关单/检疫证明', 'na', '未涉及进口，暂不适用', false, 'low',
                '未上传进口单证；当前资料未体现进口业务，暂不适用', [$ev('rule', 'rule:qualifications.import_docs.deferred', '规则·进口单证可后补')]);
        }

        if ($galleryCount === 0) {
            $add('gallery', 'B 资质材料', '场地/商品照片图集', 'warn', '未上传', false, 'medium',
                '未上传场地/商品照片图集（建议补充场地或商品实拍）', [$ev('field', 'field:images', '字段·照片图集')]);
        } else {
            $add('gallery', 'B 资质材料', '场地/商品照片图集', 'ok', '已上传', false, 'medium',
                '已上传 ' . $galleryCount . ' 张照片（不含资质）', [$ev('field', 'field:images', '字段·照片图集')]);
        }
        $reuseC = $lcByKey['image_reuse'] ?? null;
        $reuseMatch = is_array($reuseC) ? ($reuseC['match'] ?? null) : null;
        $add('image_reuse', 'B 资质材料', '资质图片复用核验',
            $reuseMatch === false ? 'warn' : 'ok',
            $reuseMatch === false ? '疑似复用' : '未发现复用', false, 'medium',
            (string)($reuseC['detail'] ?? '未发现执照图片与其它资质/图集重复'),
            [$ev('field', 'field:qualifications.license', '字段·营业执照'), $ev('field', 'field:qualifications', '字段·资质材料')]);

        $prodOldWarn = $pre['hasField']('products');
        $prodDetail = '商品清单已迁至 sp 商品站，不作入驻硬门槛；本单填写 ' . $productCount . ' 个商品（仅参考）';
        if ($prodOldWarn) $prodDetail .= '；预审旧口径提示商品缺失/为空，已按现行政策（商品迁 sp）不阻断';
        $prodEvidence = [$ev('rule', 'rule:products.offline', '规则·商品迁 sp 不阻断'), $ev('field', 'field:products', '字段·商品清单')];
        if ($prodOldWarn) $prodEvidence[] = $ev('pre_review', 'pre_review:products', '预审·商品清单（旧口径）');
        $add('qual_product_list', 'B 资质材料', '商品清单', 'na', '已迁 sp，不作硬门槛', false, 'low', $prodDetail, $prodEvidence);

        // ---------------------------------------------------------------- C 经营与场地
        if ($siteCount === 0) {
            $severity = $isFactory ? 'high' : 'medium';
            $evidence = [$ev('field', 'field:sites', '字段·场地')];
            if ($pre['hasField']('sites')) $evidence[] = $ev('pre_review', 'pre_review:sites', '预审·场地未登记');
            if ($isFactory) $evidence[] = $ev('rule', 'rule:sites.factory_deferred', '规则·工厂场地可后补');
            $add('sites', 'C 经营与场地', '经营场地登记', 'warn', '未登记', false, $severity,
                '未登记经营场地（店铺/冷库/工厂）' . ($isFactory ? '；工厂型场地可初审前补充' : '；建议补充场地信息'), $evidence);
        } else {
            $missingType = false;
            $noCoord = 0;
            foreach ($sites as $s) {
                if (trim((string)($s['site_type'] ?? '')) === '') $missingType = true;
                if ((float)($s['lng'] ?? 0) == 0 && (float)($s['lat'] ?? 0) == 0) $noCoord++;
            }
            if ($missingType) {
                $add('sites', 'C 经营与场地', '经营场地登记', 'missing', '场地类型缺失', false, 'high',
                    '已登记 ' . $siteCount . ' 个场地，但存在未填写场地类型（规则必填）',
                    [$ev('field', 'field:sites', '字段·场地')]);
            } elseif ($noCoord > 0) {
                $add('sites', 'C 经营与场地', '经营场地登记', 'warn', '部分场地未标坐标', false, 'low',
                    '已登记 ' . $siteCount . ' 个场地；' . $noCoord . ' 个未标注地图位置（低风险）',
                    [$ev('field', 'field:sites', '字段·场地')]);
            } else {
                $add('sites', 'C 经营与场地', '经营场地登记', 'ok', '已登记', false, 'medium',
                    '已登记 ' . $siteCount . ' 个场地', [$ev('field', 'field:sites', '字段·场地')]);
            }
        }

        // 经营优势/冷链/运营说明
        $copyMissing = [];
        if (mb_strlen($advantages) < 10) $copyMissing[] = '经营优势' . ($advantages === '' ? '为空' : '过于简略');
        if (mb_strlen($coldChain) < 10) $copyMissing[] = '冷链能力' . ($coldChain === '' ? '为空' : '过于简略');
        if (mb_strlen($operation) < 10) $copyMissing[] = '运营说明' . ($operation === '' ? '为空' : '过于简略');
        $adHits = [];
        $copyText = $advantages . "\n" . $coldChain . "\n" . $operation;
        foreach (self::AD_WORDS as $w) {
            if ($w !== '' && mb_strpos($copyText, $w) !== false) $adHits[] = $w;
        }
        if ($pre['hasCode']('ad_law')) $adHits[] = '预审提示极限词';
        $adHits = array_values(array_unique($adHits));
        if ($copyMissing || $adHits) {
            $parts = [];
            if ($copyMissing) $parts[] = implode('、', $copyMissing);
            if ($adHits) $parts[] = '文案含绝对化/极限词：' . implode('、', $adHits);
            $severity = ($isCold && mb_strlen($coldChain) < 10) ? 'high' : 'medium';
            $evidence = [
                $ev('field', 'field:profile.advantages', '字段·经营优势'),
                $ev('field', 'field:profile.cold_chain', '字段·冷链能力'),
                $ev('field', 'field:profile.operation', '字段·运营说明'),
            ];
            if ($pre['hasField']('advantages') || $pre['hasField']('cold_chain') || $pre['hasField']('operation')) {
                $evidence[] = $ev('pre_review', 'pre_review:copy', '预审·文案空泛/缺失');
            }
            if ($adHits) $evidence[] = $ev('rule', 'rule:ad_law', '规则·绝对化表述');
            $add('copy_quality', 'C 经营与场地', '经营优势/冷链/运营说明', 'warn', '空泛/缺失/需核对', false, $severity,
                implode('；', $parts), $evidence);
        } else {
            $add('copy_quality', 'C 经营与场地', '经营优势/冷链/运营说明', 'ok', '已填写', false, 'medium',
                '经营优势、冷链能力、运营说明均已填写且未发现明显极限词',
                [$ev('field', 'field:profile.advantages', '字段·经营优势'), $ev('field', 'field:profile.cold_chain', '字段·冷链能力'), $ev('field', 'field:profile.operation', '字段·运营说明')]);
        }

        if ($settlement === '' && !$delivery) {
            $add('settlement_delivery', 'C 经营与场地', '结算/配送方式', 'warn', '未填写', false, 'low',
                '未填写结算方式/配送方式（参考项）', [$ev('field', 'field:profile.settlement', '字段·结算方式'), $ev('field', 'field:profile.delivery', '字段·配送方式')]);
        } else {
            $add('settlement_delivery', 'C 经营与场地', '结算/配送方式', 'ok', '已填写', false, 'low',
                '已填写结算/配送方式（参考项）', [$ev('field', 'field:profile.settlement', '字段·结算方式'), $ev('field', 'field:profile.delivery', '字段·配送方式')]);
        }

        $add('finance_offline', 'C 经营与场地', '财税/开票信息', 'na', '改微信群收集，不作硬门槛', false, 'low',
            '财税信息改为微信群收集，不作入驻硬门槛（不参与 AI 判断）', [$ev('rule', 'rule:finance.offline', '规则·财税已迁出')]);

        // ---------------------------------------------------------------- D 联系方式与服务
        $cpOk = $contactPhone !== '' && (bool)preg_match('/^[0-9+\-\s]{5,30}$/', $contactPhone);
        $cwOk = $contactWechat !== '';
        $contactMissing = [];
        if (!$cpOk) $contactMissing[] = '对外联系电话' . ($contactPhone === '' ? '未填写' : '格式异常');
        if (!$cwOk) $contactMissing[] = '对外微信号未填写';
        if ($contactMissing) {
            $add('contact_info', 'D 联系方式与服务', '对外联系方式', 'missing', '缺失/格式异常', true, 'high',
                implode('；', $contactMissing) . '（必填；话术不展示完整号码）',
                [$ev('field', 'field:contact_flags', '字段·联系方式脱敏标记'), $ev('rule', 'rule:required.contact', '规则·对外联系方式必填')]);
        } elseif ($serviceTime === '') {
            $add('contact_info', 'D 联系方式与服务', '对外联系方式', 'warn', '服务时段未填', true, 'low',
                '对外电话/微信已填写（不展示号码）；服务时段未填（建议补充）；对外展示：' . ($contactShow === 1 ? '开' : '关'),
                [$ev('field', 'field:contact_flags', '字段·联系方式脱敏标记'), $ev('rule', 'rule:required.contact', '规则·对外联系方式必填')]);
        } else {
            $add('contact_info', 'D 联系方式与服务', '对外联系方式', 'ok', '已填写', true, 'high',
                '对外电话/微信/服务时段已填写（不展示号码）；对外展示：' . ($contactShow === 1 ? '开' : '关'),
                [$ev('field', 'field:contact_flags', '字段·联系方式脱敏标记'), $ev('rule', 'rule:required.contact', '规则·对外联系方式必填')]);
        }

        $phoneOk = (bool)preg_match('/^1\d{10}$/', $phone);
        if ($contactName === '' || !$phoneOk) {
            $bits = [];
            if ($contactName === '') $bits[] = '联系人未填写';
            if (!$phoneOk) $bits[] = '申请手机号格式异常';
            $add('apply_contact', 'D 联系方式与服务', '申请联系人/手机号', 'missing', '缺失/格式异常', true, 'high',
                implode('；', $bits) . '（必填；不展示明文，不传模型）',
                [$ev('field', 'field:contact_flags', '字段·联系方式脱敏标记'), $ev('rule', 'rule:required.contact', '规则·申请联系人必填')]);
        } else {
            $add('apply_contact', 'D 联系方式与服务', '申请联系人/手机号', 'ok', '已填写', true, 'high',
                '申请联系人/手机号已填写（不展示明文，不传模型）',
                [$ev('field', 'field:contact_flags', '字段·联系方式脱敏标记'), $ev('rule', 'rule:required.contact', '规则·申请联系人必填')]);
        }

        // ---------------------------------------------------------------- E 历史与风险
        $dupFlags = $this->duplicateFlags($dup);
        $dupHigh = $dupFlags['existing_merchant'] || $dupFlags['own_opened'] || $dupFlags['same_name_approved']
            || $dupFlags['same_phone_approved'] || $dupFlags['blacklist_hit'];
        $dupPending = $dupFlags['same_name_pending'] || $dupFlags['same_phone_pending'];
        $dupDetail = [];
        if ($dupFlags['existing_merchant']) $dupDetail[] = '该手机号已存在商户 #' . (int)($dup['existing_mer_id'] ?? 0);
        if ($dupFlags['own_opened']) $dupDetail[] = '本申请已绑定商户 #' . (int)($dup['own_mer_id'] ?? 0);
        if ($dupFlags['same_name_approved']) {
            $ids = [];
            foreach (($dup['same_name'] ?? []) as $r) if ((int)$r['status'] === 2) $ids[] = '#' . (int)$r['id'];
            $dupDetail[] = '同名申请已通过：' . implode('、', array_slice($ids, 0, 5));
        }
        if ($dupFlags['same_name_pending']) {
            $ids = [];
            foreach (($dup['same_name'] ?? []) as $r) if (in_array((int)$r['status'], [0, 1], true)) $ids[] = '#' . (int)$r['id'];
            $dupDetail[] = '同名申请在办：' . implode('、', array_slice($ids, 0, 5));
        }
        if ($dupFlags['same_phone_approved']) {
            $ids = [];
            foreach (($dup['same_phone'] ?? []) as $r) if ((int)$r['status'] === 2) $ids[] = '#' . (int)$r['id'];
            $dupDetail[] = '同手机号另有已通过申请：' . implode('、', array_slice($ids, 0, 5));
        }
        if ($dupFlags['same_phone_pending']) {
            $ids = [];
            foreach (($dup['same_phone'] ?? []) as $r) if (in_array((int)$r['status'], [0, 1], true)) $ids[] = '#' . (int)$r['id'];
            $dupDetail[] = '同手机号另有在办申请：' . implode('、', array_slice($ids, 0, 5));
        }
        if ($dupFlags['blacklist_hit']) $dupDetail[] = '命中黑名单/禁入记录 ' . (int)($dup['blacklist_hit'] ?? 0) . ' 条';
        $dupEvidence = [$ev('system', 'system:duplicate_check', '系统·查重')];
        if ($dupFlags['existing_merchant']) $dupEvidence[] = $ev('system', 'system:existing_merchant', '系统·手机号已有商户');
        if ($dupFlags['own_opened']) $dupEvidence[] = $ev('system', 'system:already_opened', '系统·本单已开通');
        if ($dupFlags['same_name_approved'] || $dupFlags['same_name_pending']) $dupEvidence[] = $ev('system', 'system:duplicate_name', '系统·同名申请');
        if ($dupFlags['same_phone_approved'] || $dupFlags['same_phone_pending']) $dupEvidence[] = $ev('system', 'system:same_phone_apply', '系统·同手机号申请');
        if ($dupFlags['blacklist_hit']) $dupEvidence[] = $ev('system', 'system:blacklist', '系统·黑名单命中');
        $blackNote = ($dup['blacklist_error'] ?? false)
            ? '；黑名单查询异常，需人工核对'
            : (!($dup['blacklist_configured'] ?? false) ? '；黑名单/禁入清单当前未配置数据（暂无命中）' : '');
        if ($dupHigh) {
            $add('duplicate', 'E 历史与风险', '重复申请/已开通', 'warn', '需人工确认重复/已开通', false, 'high',
                implode('；', $dupDetail) . $blackNote . '；请确认重复申请或主体变更', $dupEvidence);
        } elseif ($dupPending) {
            $add('duplicate', 'E 历史与风险', '重复申请/已开通', 'warn', '存在同名/同手机号在办申请', false, 'medium',
                implode('；', $dupDetail) . $blackNote . '；请核对是否重复提交', $dupEvidence);
        } else {
            $add('duplicate', 'E 历史与风险', '重复申请/已开通', 'ok', '未发现重复', false, 'medium',
                '未发现重复申请/已开通' . $blackNote, $dupEvidence);
        }

        $histBits = [];
        if ($resubmitCount > 0) $histBits[] = '已补件/重提 ' . $resubmitCount . ' 次';
        if ($overdue) $histBits[] = '已等待 ' . $waitHours . ' 小时，超过 SLA ' . self::SLA_HOURS . 'h';
        if ($returnReason !== '') $histBits[] = '存在历史退回说明';
        if ($rejectReason !== '') $histBits[] = '存在历史驳回原因';
        if ($histBits) {
            $severity = ($overdue || $resubmitCount >= 2) ? 'medium' : 'low';
            $add('history', 'E 历史与风险', '补件/等待/超时', 'warn', '建议关注', false, $severity,
                implode('；', $histBits), [
                    $ev('field', 'field:resubmit_count', '字段·补件次数'),
                    $ev('field', 'field:wait_hours', '字段·等待时长'),
                    $ev('rule', 'rule:sla_overdue', '规则·SLA 超时'),
                ]);
        } else {
            $add('history', 'E 历史与风险', '补件/等待/超时', 'ok', '正常', false, 'low',
                '无补件/超时异常（已等待 ' . $waitHours . ' 小时）', [
                    $ev('field', 'field:wait_hours', '字段·等待时长'),
                    $ev('rule', 'rule:sla_overdue', '规则·SLA 超时'),
                ]);
        }

        // ---------------------------------------------------------------- F 图片可核验性
        $needEye = $qLicense > 0 || $qIdFront > 0 || $qIdBack > 0 || $foodTypes || $qBrandAuth > 0 || $qCold > 0 || $qTest > 0 || $galleryCount > 0;
        $add('image_verify', 'F 图片可核验性', '证照清晰度/有效期/真伪', 'unverified', '需人工看图核对', false, 'medium',
            $needEye
                ? ($ocrOk
                    ? 'OCR 已核验执照名称/期限/经营范围等（仍可能识别误差）；证照清晰度、真伪及图片与主体一致性需人工看图核对'
                    : 'OCR 未完成/失败：执照名称/期限/清晰度/真伪及图片与主体一致性均需人工看图核对')
                : '本单暂无可核验图片（无资质/照片）；如后续上传需人工看图核对',
            [$ev('manual', 'manual:image_check', '人工·看图核对')]);

        // ---------------------------------------------------------------- 汇总
        $hardMissing = [];
        $missingIds = [];
        $failIds = [];
        $warnIds = [];
        $returnItemMap = [];
        $highWarn = false;
        $missingLabels = [];
        foreach ($checklist as $it) {
            $st = $it['status'];
            if ($st === 'missing') {
                $missingIds[] = $it['id'];
                if ($it['required']) $hardMissing[] = $it['id'];
                if ($it['severity'] === 'high') $highWarn = true;
                $missingLabels[] = $it['label'];
            } elseif ($st === 'fail') {
                // 硬性不符（执照名称不一致/过期/开户名不一致）：参与高危与硬失败判定
                $failIds[] = $it['id'];
                $highWarn = true;
                $missingLabels[] = $it['label'];
            } elseif ($st === 'warn') {
                $warnIds[] = $it['id'];
                if ($it['severity'] === 'high') $highWarn = true;
                if ($it['id'] !== 'mer_name') $missingLabels[] = $it['label'];
            }
            // 对外缺项白名单：missing 或 warn(high/medium)；排除仅内部判断项（占位店名/重复/图片未核验等）
            $inMap = isset(self::RETURN_ITEM_MAP[$it['id']]);
            $include = $inMap && (
                $st === 'missing' || $st === 'fail' || ($st === 'warn' && in_array($it['severity'], ['high', 'medium'], true))
            );
            if ($include && $it['id'] === 'mer_name' && $st === 'warn') $include = false;
            // 硬失败项由 hard_fail 动态依据承载（含执照名称），清单不再重复静态标签
            if ($include && $st === 'fail' && in_array($it['id'], ['license_name', 'credit_code', 'license_period', 'bank_name'], true)) $include = false;
            // OCR 未核对时 license_name 仅内部提示，不向申请人要"补件"
            if ($include && $it['id'] === 'license_name' && $st === 'warn') $include = false;
            // 即将到期/未识别期限仅内部提示，不向申请人发补件
            if ($include && $it['id'] === 'license_period' && $st === 'warn') $include = false;
            if ($include && $it['id'] === 'category' && $st === 'missing') $include = true;
            if ($include) {
                $returnItemMap[$it['id']] = self::RETURN_ITEM_MAP[$it['id']];
            }
        }
        $hardItems = [];
        foreach ($hardFail as $h) {
            $si = trim((string)($h['script_item'] ?? ''));
            if ($si !== '' && !in_array($si, $hardItems, true)) $hardItems[] = $si;
        }
        $returnItems = array_values(array_merge($hardItems, array_values($returnItemMap)));

        // 规则侧风险点
        $ruleRisks = $this->buildRuleRisks($checklist, $dupFlags, $pre, $isCold, $isFactory);

        // 模板选择：硬失败→T04（信息不一致）/T03（仅期限过期）；混合→T02；否则沿用原规则
        $tplIds = array_keys($returnItemMap);
        foreach ($hardFailCodes as $hc) {
            if (in_array($hc, ['license_name', 'credit_code', 'bank_name_mismatch'], true)) $tplIds[] = 'license_name';
            if ($hc === 'license_expired') $tplIds[] = 'qual_license';
        }
        $returnTpl = AiAssistTemplates::selectReturnTemplate(array_values(array_unique($tplIds)));
        if (count($hardFailCodes) === 1 && in_array($hardFailCodes[0], ['license_name', 'credit_code', 'bank_name_mismatch'], true)) {
            $returnTpl = 'T04';
        } elseif (count($hardFailCodes) === 1 && $hardFailCodes[0] === 'license_expired') {
            $returnTpl = 'T03';
        }
        $rejectBasisAuto = !empty($hardItems) ? implode('；', array_slice($hardItems, 0, 3)) : $this->duplicateRejectBasis($dupFlags, $dup);
        $rejectTpl = !empty($hardFail) ? 'T06' : ($dupHigh ? 'T07' : 'T06');
        $templateHints = ['pass' => 'T01', 'return' => $returnTpl, 'reject' => $rejectTpl];

        // 政策冲突提示
        $policyConflicts = [];
        if ($pre['hasField']('products') || $pre['hasCode']('missing_products')) {
            $policyConflicts[] = '预审提示商品清单为空/缺失，属旧口径；现行政策商品清单已迁 sp 商品站，不作为入驻硬门槛，Do not 按旧口径要求补件';
        }
        if ($pre['hasField']('finance')) {
            $policyConflicts[] = '预审提示财税信息未填，属旧口径；现行政策财税信息改微信群收集，不作入驻硬门槛';
        }
        // 去掉英文，避免内部建议外文混入
        $policyConflicts = array_map(function ($s) {
            return str_replace('Do not ', '不', $s);
        }, $policyConflicts);

        // 联系方式标记（不进模型明文）
        $contactFlags = [
            'has_contact_name' => $contactName !== '',
            'phone_valid' => $phoneOk,
            'has_contact_phone' => $cpOk,
            'has_contact_wechat' => $cwOk,
            'has_service_time' => $serviceTime !== '',
            'contact_show' => $contactShow === 1 ? 1 : 0,
            'has_wechat_qr' => trim((string)($detail['wechat_qr'] ?? '')) !== '',
            'has_gallery' => $galleryCount > 0,
        ];

        // 预审摘要（脱敏）
        $preSummary = [
            'has_pre_review' => !empty($quality),
            'rule_version' => (string)($quality['rule_version'] ?? ''),
            'dimensions' => is_array($quality['dimensions'] ?? null) ? $quality['dimensions'] : [],
            'warnings' => [],
            'blocking' => [],
            'summary' => isset($quality['summary']) ? self::redactText((string)$quality['summary']) : '',
            'llm_summary' => isset($quality['llm_summary']) ? mb_substr(self::redactText((string)$quality['llm_summary']), 0, 240) : '',
            'model' => (string)($quality['model'] ?? ''),
            'prompt_version' => (string)($quality['prompt_version'] ?? ''),
        ];
        foreach (array_slice($warnings, 0, 16) as $w) {
            if (!is_array($w)) continue;
            $msg = self::redactText((string)($w['message'] ?? ''));
            $preSummary['warnings'][] = [
                'field' => mb_substr((string)($w['field'] ?? 'general'), 0, 40),
                'code' => mb_substr((string)($w['code'] ?? ''), 0, 40),
                'severity' => in_array(($w['severity'] ?? 'medium'), ['high', 'medium', 'low'], true) ? $w['severity'] : 'medium',
                'message' => mb_substr($msg, 0, 120),
            ];
        }
        foreach (array_slice($blocking, 0, 8) as $b) {
            if (!is_array($b)) continue;
            $preSummary['blocking'][] = [
                'field' => mb_substr((string)($b['field'] ?? 'general'), 0, 40),
                'code' => mb_substr((string)($b['code'] ?? ''), 0, 40),
                'message' => mb_substr(self::redactText((string)($b['message'] ?? '')), 0, 120),
            ];
        }

        // 事实包（传给模型；严格白名单 + 脱敏）
        $briefProducts = [];
        foreach (array_slice($products, 0, 5) as $p) {
            if (!is_array($p)) continue;
            $briefProducts[] = [
                'name' => mb_substr(self::redactText(trim((string)($p['name'] ?? ''))), 0, 60),
                'spec' => mb_substr(self::redactText(trim((string)(($p['spec_unit'] ?? '') ?: ($p['box_spec'] ?? '')))), 0, 30),
            ];
        }
        $briefSites = [];
        foreach (array_slice($sites, 0, 8) as $s) {
            if (!is_array($s)) continue;
            $briefSites[] = [
                'type' => mb_substr(self::redactText(trim((string)($s['site_type'] ?? ''))), 0, 20),
                'name' => mb_substr(self::redactText(trim((string)($s['site_name'] ?? ''))), 0, 40),
                'city' => mb_substr(self::redactText(trim((string)($s['city'] ?? ''))), 0, 30),
                'district' => mb_substr(self::redactText(trim((string)($s['district'] ?? ''))), 0, 30),
                'area' => mb_substr(self::redactText(trim((string)($s['area'] ?? ''))), 0, 40),
                'capacity' => mb_substr(self::redactText(trim((string)($s['capacity'] ?? ''))), 0, 40),
                'visitable' => (int)($s['visitable'] ?? 0) === 1 ? 1 : 0,
                'has_coords' => !((float)($s['lng'] ?? 0) == 0 && (float)($s['lat'] ?? 0) == 0),
            ];
        }
        $qualCounts = [
            'license' => $qLicense, 'id_front' => $qIdFront, 'id_back' => $qIdBack,
            'food_license' => $qFoodLicense, 'food_filing' => $qFoodFiling, 'sc_license' => $qSc,
            'cold_chain_proof' => $qCold, 'brand_auth' => $qBrandAuth, 'test_report' => $qTest,
            'import_docs' => $qImport, 'other' => $qOther,
        ];
        $facts = [
            'mer_name' => mb_substr(self::redactText($merName), 0, 60),
            'mer_type' => mb_substr(self::redactText($merTypeRaw), 0, 30),
            'mer_type_normalized' => $merType,
            'category' => mb_substr(self::redactText($category), 0, 60),
            'city' => mb_substr(self::redactText($city), 0, 60),
            'brand' => mb_substr(self::redactText($brand), 0, 60),
            'price_range' => mb_substr(self::redactText($priceRange), 0, 120),
            'remark' => mb_substr(self::redactText($remark), 0, 200),
            'license_name' => mb_substr(self::redactText($licenseName), 0, 60),
            'license_ocr' => [
                'ok' => $ocrOk,
                'source' => (string)($licenseOcr['source'] ?? 'tencent_ocr'),
                'checked_at' => (string)($licenseOcr['checked_at'] ?? ''),
                'name' => mb_substr(self::redactText((string)($licenseOcr['name'] ?? '')), 0, 80),
                'credit_code' => mb_substr((string)($licenseOcr['credit_code'] ?? ''), 0, 40),
                'business' => mb_substr(self::redactText((string)($licenseOcr['business'] ?? '')), 0, 140),
                'type' => mb_substr(self::redactText((string)($licenseOcr['type'] ?? '')), 0, 80),
                'period' => mb_substr((string)($licenseOcr['period'] ?? ''), 0, 80),
                'error' => mb_substr((string)($licenseOcr['error'] ?? ''), 0, 120),
            ],
            'consistency' => $consistency,
            'hard_fail' => array_map(function ($h) {
                return ['code' => (string)($h['code'] ?? ''), 'title' => (string)($h['title'] ?? ''), 'detail' => (string)($h['detail'] ?? ''), 'evidence' => $h['evidence'] ?? []];
            }, $hardFail),
            'trademark_name' => mb_substr(self::redactText($trademarkName), 0, 60),
            'advantages' => mb_substr(self::redactText($advantages), 0, 500),
            'cold_chain' => mb_substr(self::redactText($coldChain), 0, 255),
            'operation' => mb_substr(self::redactText($operation), 0, 300),
            'settlement' => mb_substr(self::redactText($settlement), 0, 20),
            'delivery' => array_slice(array_map(function ($v) {
                return mb_substr(self::redactText(trim((string)$v)), 0, 20);
            }, $delivery), 0, 5),
            'launch_time' => mb_substr(self::redactText($launchTime), 0, 20),
            'launch_time_note' => mb_substr(self::redactText($launchNote), 0, 200),
            'product_count' => $productCount,
            'products_brief' => $briefProducts,
            'sites' => $briefSites,
            'site_count' => $siteCount,
            'gallery_count' => $galleryCount,
            'qualification_counts' => $qualCounts,
            'wait_hours' => $waitHours,
            'overdue' => $overdue,
            'sla_hours' => self::SLA_HOURS,
            'resubmit_count' => $resubmitCount,
            'has_return_history' => $returnReason !== '',
            'has_reject_history' => $rejectReason !== '',
            'contact_flags' => $contactFlags,
            'duplicate_flags' => [
                'existing_merchant' => $dupFlags['existing_merchant'],
                'own_opened' => $dupFlags['own_opened'],
                'same_name_pending' => $dupFlags['same_name_pending'],
                'same_name_approved' => $dupFlags['same_name_approved'],
                'same_phone_pending' => $dupFlags['same_phone_pending'],
                'same_phone_approved' => $dupFlags['same_phone_approved'],
                'blacklist_hit' => $dupFlags['blacklist_hit'],
                'blacklist_configured' => (bool)($dup['blacklist_configured'] ?? false),
            ],
            'policy' => [
                'hard_required' => [
                    '营业执照', '法人身份证正面', '法人身份证反面', '店铺名称（展示名）', '公司名称（营业执照）', '统一社会信用代码', '商户类型', '经营类目',
                    '所在城市', '联系人', '申请手机号', '对外联系电话', '对外微信号',
                ],
                'deferrable' => ['食品经营许可证/仅销售预包装食品备案/SC 生产许可证（初审前补充）', '工厂型场地/产能可后补'],
                'offline' => ['商品清单已迁至 sp 商品站，不作为入驻硬门槛', '财税信息改微信群收集，不作为入驻硬门槛'],
                'unverified_p0' => ['证照清晰度/真伪', '图片与主体一致性', 'OCR 未覆盖字段'],
                'duplicate' => '查重命中仅提示人工复核，不自动定性；不得建议自动通过',
                'relaxed' => true,
                'products_offline' => true,
                'finance_offline' => true,
            ],
            'pre_review' => $preSummary,
            'rule_findings' => [],
            'return_item_candidates' => $returnItems,
            'policy_flags' => [
                'has_hard_missing' => !empty($hardMissing),
                'hard_missing_labels' => array_values(array_unique($missingLabels)),
                'hard_fail' => !empty($hardFail),
                'hard_fail_count' => count($hardFail),
                'hard_fail_codes' => $hardFailCodes,
                'ocr_ok' => $ocrOk,
                'high_severity_warning' => $highWarn,
                'duplicate_high' => $dupHigh,
                'image_unverified' => true,
                'is_cold_related' => $isCold,
                'is_factory_or_brand' => $isFactory,
            ],
        ];
        foreach ($checklist as $it) {
            if (!in_array($it['status'], ['missing', 'warn', 'fail'], true)) continue;
            $refs = [];
            foreach ($it['evidence'] as $e) $refs[] = (string)$e['ref'];
            $facts['rule_findings'][] = [
                'id' => $it['id'],
                'label' => $it['label'],
                'status' => $it['status'],
                'severity' => $it['severity'],
                'detail' => $it['detail'],
                'evidence_refs' => $refs,
            ];
        }

        $allowed = $this->allowedRefs($checklist, $preSummary, $dupFlags, $dup);

        $pack = [
            'scene' => self::SCENE,
            'apply_id' => $id,
            'apply_sn' => $applySn,
            'mer_name' => $merName,
            'facts' => $facts,
            'checklist' => $checklist,
            'rule_risks' => $ruleRisks,
            'allowed_refs' => $allowed,
            'hard_missing' => array_values(array_unique($hardMissing)),
            'fail_ids' => array_values(array_unique($failIds)),
            'missing_ids' => array_values(array_unique($missingIds)),
            'warn_ids' => array_values(array_unique($warnIds)),
            'hard_fail' => $hardFail,
            'consistency' => $consistency,
            'ocr_ok' => $ocrOk,
            'license_ocr' => $licenseOcr,
            'return_item_map' => $returnItemMap,
            'return_items' => $returnItems,
            'hard_items' => $hardItems,
            'duplicate' => [
                'own_mer_id' => (int)($dup['own_mer_id'] ?? 0),
                'existing_mer_id' => (int)($dup['existing_mer_id'] ?? 0),
                'same_name' => $dup['same_name'] ?? [],
                'same_phone' => $dup['same_phone'] ?? [],
                'blacklist_hit' => (int)($dup['blacklist_hit'] ?? 0),
                'blacklist_configured' => (bool)($dup['blacklist_configured'] ?? false),
                'blacklist_error' => (bool)($dup['blacklist_error'] ?? false),
                'flags' => $dupFlags,
                'high' => $dupHigh,
                'pending' => $dupPending,
            ],
            'duplicate_high' => $dupHigh,
            'high_warn' => $highWarn,
            'image_unverified' => true,
            'policy_conflicts' => $policyConflicts,
            'template_hints' => $templateHints,
            'reject_basis_auto' => $rejectBasisAuto,
            'vars' => [
                'mer_name' => $merName,
                'apply_sn' => $applySn,
                'apply_id' => $id,
                'reject_basis_auto' => $rejectBasisAuto,
                'hard_items' => $hardItems,
            ],
            'payload' => null,
        ];
        $pack['payload'] = $this->buildPayload($pack);
        $pack['input_digest'] = substr(hash('sha256', json_encode($pack['payload'], JSON_UNESCAPED_UNICODE)), 0, 32);
        return $pack;
    }

    // ================================================================ payload / 白名单

    /** 给模型的 payload：只含事实包 + 白名单 refs；不含任何内部标识/敏感字段 */
    public function buildPayload(array $pack): array
    {
        $facts = $pack['facts'];
        // rule_findings 进模型前去掉内部单号（#16/#40 等只保留在本地清单/内部建议与日志中）
        $ruleFindings = [];
        foreach (($facts['rule_findings'] ?? []) as $rf) {
            if (($rf['id'] ?? '') === 'duplicate') {
                $rf['detail'] = '存在重复申请/已开通风险（已有商户、同名申请或同手机号申请，具体编号仅内部可见）；需人工确认是否重复申请或主体变更，不自动定性';
            } else {
                $rf['detail'] = preg_replace('/#[0-9]+/u', '#（内部）', (string)($rf['detail'] ?? ''));
            }
            $ruleFindings[] = $rf;
        }
        return [
            'scene' => 'join_apply',
            'policy' => $facts['policy'],
            'facts' => array_diff_key($facts, [
                'policy' => 1, 'pre_review' => 1, 'rule_findings' => 1,
                'return_item_candidates' => 1, 'policy_flags' => 1,
            ]),
            'pre_review' => $facts['pre_review'],
            'rule_findings' => $ruleFindings,
            'return_item_candidates' => $pack['return_items'],
            'allowed_evidence_refs' => $pack['allowed_refs'],
            'policy_flags' => $facts['policy_flags'],
        ];
    }

    /** 允许的证据 ref 集合（模型 risks.evidence_refs 必须命中） */
    public function allowedRefs(array $checklist, array $preSummary, array $dupFlags, array $dup): array
    {
        $refs = [];
        foreach ($checklist as $it) {
            foreach (($it['evidence'] ?? []) as $e) {
                if (!empty($e['ref'])) $refs[] = (string)$e['ref'];
            }
        }
        // 字段白名单（与 facts 对应；不含手机号/联系人/微信号等字段 ref）
        foreach ([
            'field:mer_name', 'field:mer_type', 'field:category', 'field:city', 'field:brand',
            'field:price_range', 'field:remark', 'field:profile.license_name', 'field:profile.trademark_name',
            'field:profile.advantages', 'field:profile.cold_chain', 'field:profile.operation',
            'field:profile.settlement', 'field:profile.delivery', 'field:profile.launch_time',
            'field:profile.launch_time_note', 'field:sites', 'field:products', 'field:images',
            'field:qualifications.food', 'field:contact_flags', 'field:wait_hours', 'field:resubmit_count',
        ] as $r) $refs[] = $r;
        // 规则 refs
        foreach ([
            'rule:required.mer_name', 'rule:required.mer_type', 'rule:required.category', 'rule:required.city',
            'rule:required.license_name', 'rule:required.contact', 'rule:qualifications.license.required',
            'rule:qualifications.id_front.required', 'rule:qualifications.id_back.required',
            'rule:qualifications.food.deferred', 'rule:qualifications.sc.deferred',
            'rule:qualifications.brand_auth.deferred', 'rule:qualifications.cold_chain.deferred',
            'rule:qualifications.test_report.deferred', 'rule:qualifications.import_docs.deferred',
            'rule:products.offline', 'rule:finance.offline', 'rule:placeholder_name', 'rule:category_code',
            'rule:brand_missing', 'rule:ad_law', 'rule:copy_missing', 'rule:sla_overdue',
            'rule:resubmit_history', 'rule:duplicate', 'rule:image_unverified',
        ] as $r) $refs[] = $r;
        // 预审 refs
        $refs[] = 'pre_review:llm_summary';
        $refs[] = 'pre_review:dimensions';
        $refs[] = 'pre_review:summary';
        $refs[] = 'pre_review:blocking';
        foreach (($preSummary['warnings'] ?? []) as $w) {
            $f = (string)($w['field'] ?? '');
            $c = (string)($w['code'] ?? '');
            if ($f !== '') {
                $refs[] = 'pre_review:' . $f;
                if ($c !== '') $refs[] = 'pre_review:' . $f . '.' . $c;
            }
            if ($c !== '') $refs[] = 'pre_review:' . $c;
        }
        foreach (($preSummary['blocking'] ?? []) as $b) {
            $refs[] = 'pre_review:blocking.' . (string)($b['field'] ?? 'general');
        }
        // 系统/人工 refs
        foreach ([
            'system:duplicate_check', 'system:existing_merchant', 'system:already_opened',
            'system:duplicate_name', 'system:same_phone_apply', 'system:blacklist',
            'manual:image_check', 'manual:license_ocr',
            'ocr:license.name', 'ocr:license.period', 'ocr:license.type', 'ocr:license.business',
            'ocr:license.address', 'ocr:license.legal_person', 'ocr:license.credit_code',
            'rule:license_ocr', 'rule:license_name_consistency',
            'field:profile.finance.bank_name', 'field:apply_contact',
        ] as $r) $refs[] = $r;
        return array_values(array_unique($refs));
    }

    // ================================================================ 风险 / 查重辅助

    /** 规则侧风险点（内部），最多 6 条，每条带合法 evidence_refs */
    public function buildRuleRisks(array $checklist, array $dupFlags, array $pre, bool $isCold, bool $isFactory): array
    {
        $byId = [];
        foreach ($checklist as $it) $byId[$it['id']] = $it;
        $riskOf = function (string $id, string $level, string $title, string $detail, array $extraRefs = []) use ($byId): ?array {
            if (!isset($byId[$id])) return null;
            $it = $byId[$id];
            if (!in_array($it['status'], ['missing', 'warn', 'unverified', 'fail'], true)) return null;
            $refs = [];
            foreach (($it['evidence'] ?? []) as $e) if (!empty($e['ref'])) $refs[] = (string)$e['ref'];
            foreach ($extraRefs as $r) $refs[] = $r;
            return [
                'level' => $level,
                'title' => mb_substr($title, 0, 40),
                'detail' => mb_substr($detail, 0, 160),
                'evidence_refs' => array_values(array_unique($refs)),
                'internal_only' => true,
                'source' => 'rule',
            ];
        };
        $out = [];
        // 硬性不符（执照名称不一致/过期/开户名不一致等）：最高优先级风险，直接阻断"建议通过"
        foreach ($checklist as $it) {
            if ($it['status'] !== 'fail') continue;
            $refs = [];
            foreach (($it['evidence'] ?? []) as $e) if (!empty($e['ref'])) $refs[] = (string)$e['ref'];
            $out[] = [
                'level' => 'high',
                'title' => mb_substr($it['label'] . '不符', 0, 40),
                'detail' => mb_substr((string)$it['detail'], 0, 160),
                'evidence_refs' => array_values(array_unique($refs)),
                'internal_only' => true,
                'source' => 'rule',
            ];
        }
        // 硬性缺失
        $hardLabels = [];
        foreach ($checklist as $it) {
            if ($it['required'] && $it['status'] === 'missing') $hardLabels[] = $it['label'];
        }
        if ($hardLabels) {
            $refs = [];
            foreach ($checklist as $it) {
                if ($it['required'] && $it['status'] === 'missing') {
                    foreach ($it['evidence'] as $e) if (!empty($e['ref'])) $refs[] = (string)$e['ref'];
                }
            }
            $out[] = [
                'level' => 'high',
                'title' => '硬性材料/字段缺失（' . count($hardLabels) . ' 项）',
                'detail' => mb_substr(implode('、', array_slice($hardLabels, 0, 5)) . ' 未满足；硬门槛不齐不得建议通过', 0, 160),
                'evidence_refs' => array_values(array_unique($refs)),
                'internal_only' => true,
                'source' => 'rule',
            ];
        }
        if (!empty($dupFlags['existing_merchant']) || !empty($dupFlags['own_opened']) || !empty($dupFlags['same_name_approved'])
            || !empty($dupFlags['same_phone_approved']) || !empty($dupFlags['blacklist_hit'])) {
            $parts = [];
            if (!empty($dupFlags['existing_merchant'])) $parts[] = '手机号已有商户';
            if (!empty($dupFlags['own_opened'])) $parts[] = '本单已开通商户';
            if (!empty($dupFlags['same_name_approved'])) $parts[] = '同名申请已通过';
            if (!empty($dupFlags['same_phone_approved'])) $parts[] = '同手机号另有已通过申请';
            if (!empty($dupFlags['blacklist_hit'])) $parts[] = '命中黑名单/禁入记录';
            $refs = ['system:duplicate_check'];
            if (!empty($dupFlags['existing_merchant'])) $refs[] = 'system:existing_merchant';
            if (!empty($dupFlags['own_opened'])) $refs[] = 'system:already_opened';
            if (!empty($dupFlags['same_name_approved'])) $refs[] = 'system:duplicate_name';
            if (!empty($dupFlags['same_phone_approved'])) $refs[] = 'system:same_phone_apply';
            if (!empty($dupFlags['blacklist_hit'])) $refs[] = 'system:blacklist';
            $out[] = [
                'level' => 'high',
                'title' => '重复申请/已开通风险',
                'detail' => implode('；', $parts) . '；请人工确认是否重复申请或主体变更，确认前不建议通过',
                'evidence_refs' => array_values(array_unique($refs)),
                'internal_only' => true,
                'source' => 'rule',
            ];
        }
        $r = $riskOf('qual_food', 'high', '食品经营资质缺失', '食品经营许可证/仅销售预包装食品备案/SC 生产许可证均未上传；按现行口径可后补，但初审前需补齐。', ['rule:qualifications.food.deferred']);
        if ($r) $out[] = $r;
        $r = $riskOf('sites', ($isFactory ? 'high' : 'medium'), '经营场地未登记', '未登记店铺/冷库/工厂场地；工厂型场地可初审前补充，工厂型商户建议优先核对。', $isFactory ? ['rule:sites.factory_deferred'] : []);
        if ($r) $out[] = $r;
        $r = $riskOf('copy_quality', ($isCold ? 'high' : 'medium'), '经营/冷链描述缺失或空泛', '经营优势、冷链能力或运营说明缺失/过于简略，无法核验供应链与履约能力；不因空泛直接驳回。');
        if ($r) $out[] = $r;
        $r = $riskOf('mer_name', 'high', '店铺名称疑似测试占位/不一致', '店铺名称疑似测试占位或与营业执照名称不一致，请人工核对此单是否为正式申请。');
        if ($r) $out[] = $r;
        $r = $riskOf('category', 'high', '经营类目信息不完整', '经营类目仅填代码或过短，无法判断与实际经营范围是否一致。');
        if ($r) $out[] = $r;
        $r = $riskOf('brand', 'high', '品牌信息缺失', '品牌方/品牌类型未填写品牌名称，需核对品牌与授权是否匹配。');
        if ($r) $out[] = $r;
        $r = $riskOf('duplicate', 'medium', '存在同名/同手机号在办申请', '存在同名或同手机号在办申请，请核对是否重复提交。');
        if ($r) $out[] = $r;
        $r = $riskOf('history', 'medium', '补件/超时关注', '存在多次补件或已超 SLA 未处理，建议优先处理。');
        if ($r) $out[] = $r;
        // 图片未核验（低风险提示，非结论依据）
        $out[] = [
            'level' => 'low',
            'title' => '证照清晰度/有效期需人工看图',
            'detail' => 'OCR 仅核验执照名称/期限/经营范围等结构化字段（仍可能识别误差）；证照清晰度、真伪及图片与主体一致性无法自动核验，须人工看图确认。',
            'evidence_refs' => ['manual:image_check'],
            'internal_only' => true,
            'source' => 'rule',
        ];
        // 排序 + 去重 + 最多 6 条
        $order = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($out, function ($a, $b) use ($order) {
            $d = ($order[$a['level']] ?? 9) - ($order[$b['level']] ?? 9);
            return $d !== 0 ? $d : 0;
        });
        $seen = [];
        $final = [];
        foreach ($out as $item) {
            $k = $item['title'] . '|' . $item['level'];
            if (isset($seen[$k])) continue;
            $seen[$k] = 1;
            $final[] = $item;
            if (count($final) >= 6) break;
        }
        return $final;
    }

    public function duplicateFlags(array $dup): array
    {
        $sameName = $dup['same_name'] ?? [];
        $samePhone = $dup['same_phone'] ?? [];
        $flags = [
            'existing_merchant' => (int)($dup['existing_mer_id'] ?? 0) > 0,
            'own_opened' => (int)($dup['own_mer_id'] ?? 0) > 0,
            'same_name_pending' => false,
            'same_name_approved' => false,
            'same_phone_pending' => false,
            'same_phone_approved' => false,
            'blacklist_hit' => (int)($dup['blacklist_hit'] ?? 0) > 0,
        ];
        foreach ($sameName as $r) {
            if ((int)$r['status'] === 2) $flags['same_name_approved'] = true;
            if (in_array((int)$r['status'], [0, 1], true)) $flags['same_name_pending'] = true;
        }
        foreach ($samePhone as $r) {
            if ((int)$r['status'] === 2) $flags['same_phone_approved'] = true;
            if (in_array((int)$r['status'], [0, 1], true)) $flags['same_phone_pending'] = true;
        }
        return $flags;
    }

    /** 重复类驳回的受控依据（本地事实推导，不交给模型自由生成） */
    public function duplicateRejectBasis(array $dupFlags, array $dup): string
    {
        $parts = [];
        if (!empty($dupFlags['existing_merchant'])) $parts[] = '同一手机号已存在有效商户';
        if (!empty($dupFlags['own_opened'])) $parts[] = '本申请已开通商户';
        if (!empty($dupFlags['same_name_approved'])) $parts[] = '同一主体名称已有已通过申请';
        if (!empty($dupFlags['same_phone_approved'])) $parts[] = '同一手机号已有已通过申请';
        if (!empty($dupFlags['blacklist_hit'])) $parts[] = '存在需人工核实的限制记录';
        if ($parts) return mb_substr(implode('；', array_slice(array_unique($parts), 0, 2)), 0, 60);
        if (!empty($dupFlags['same_name_pending'])) return '同一主体名称已有在办申请';
        if (!empty($dupFlags['same_phone_pending'])) return '同一手机号已有在办申请';
        return '';
    }

    private function preReviewIndex(array $warnings, array $blocking): array
    {
        $fields = [];
        $codes = [];
        foreach ($warnings as $w) {
            if (!is_array($w)) continue;
            $f = (string)($w['field'] ?? '');
            $c = (string)($w['code'] ?? '');
            if ($f !== '') $fields[$f] = true;
            if ($c !== '') $codes[$c] = true;
        }
        foreach ($blocking as $b) {
            if (!is_array($b)) continue;
            $f = (string)($b['field'] ?? '');
            $c = (string)($b['code'] ?? '');
            if ($f !== '') $fields[$f] = true;
            if ($c !== '') $codes[$c] = true;
        }
        return [
            'fields' => $fields,
            'codes' => $codes,
            'hasField' => function (string $f) use ($fields): bool {
                if (isset($fields[$f])) return true;
                foreach (array_keys($fields) as $k) {
                    if (strpos($k, $f) === 0 || strpos($f, $k) === 0) return true;
                }
                return false;
            },
            'hasCode' => function (string $c) use ($codes): bool {
                return isset($codes[$c]);
            },
            'has' => function (string $c) use ($codes, $fields): bool {
                return isset($codes[$c]) || isset($fields[$c]);
            },
        ];
    }

    // ================================================================ PII 脱敏 / 扫描

    /** 文本脱敏：手机号/身份证/银行卡/URL/邮箱/微信号模式 */
    public static function redactText(string $text): string
    {
        if ($text === '') return '';
        $t = $text;
        $t = preg_replace('/(?<!\d)1[3-9]\d{9}(?!\d)/u', '[手机号已脱敏]', $t);
        $t = preg_replace('/(?<!\d)\d{17}[\dXx](?!\d)/u', '[证件号已脱敏]', $t);
        $t = preg_replace('#https?://[^\s，。；、）)】\]"\'<>]+#iu', '[链接已省略]', $t);
        $t = preg_replace('#[\w.+-]+@[\w-]+\.[\w.]+#u', '[邮箱已省略]', $t);
        $t = preg_replace('#(?:微信号?|wechat|wx)\s*[:：]?\s*[A-Za-z][A-Za-z0-9_-]{4,}#iu', '[微信号已省略]', $t);
        $t = preg_replace('#(?:联系电话|手机号码?|电话|微信|QQ)\s*[:：]?\s*[0-9A-Za-z_-]{5,}#u', '联系方式已脱敏', $t);
        $t = preg_replace('/(?<!\d)\d{16,19}(?!\d)/u', '[号码已脱敏]', $t);
        return (string)$t;
    }

    /** @return string[] 命中的敏感类型 */
    public static function scanPii(string $text): array
    {
        $hits = [];
        if (preg_match('/(?<!\d)1[3-9]\d{9}(?!\d)/u', $text)) $hits[] = 'phone';
        if (preg_match('/(?<!\d)\d{17}[\dXx](?!\d)/u', $text)) $hits[] = 'id_card';
        if (preg_match('#https?://#iu', $text)) $hits[] = 'url';
        if (preg_match('#[\w.+-]+@[\w-]+\.[\w.]+#u', $text)) $hits[] = 'email';
        if (preg_match('/(?<!\d)\d{16,19}(?!\d)/u', $text)) $hits[] = 'long_number';
        return array_values(array_unique($hits));
    }

    /** 递归脱敏（用于日志/输出兜底；不用于模型 payload 的 list 结构） */
    public static function redactDeep($value)
    {
        if (is_string($value)) return self::redactText($value);
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) $out[$k] = self::redactDeep($v);
            return $out;
        }
        return $value;
    }
}
