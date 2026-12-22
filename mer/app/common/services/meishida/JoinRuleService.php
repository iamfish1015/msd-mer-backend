<?php
// +----------------------------------------------------------------------
// | 每食达二开：入驻资料规则引擎 + 质量评分
// | 说明：硬错误进入 blocking；建议/文案问题进入 warnings；评分可解释、可配置。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class JoinRuleService
{
    const RULE_VERSION = '1.0';
    // 2026-12-10：商品迁到 sp.simadongpin.com，财税改为微信群收集；规则按“不适用”处理
    const PRODUCTS_OFFLINE = true;
    const FINANCE_OFFLINE = true;

    private $qual;

    public function __construct()
    {
        $this->qual = new JoinQualificationService();
    }

    /**
     * @param array $data 顶层字段
     * @param array $quals 资质
     * @param array $products 商品
     * @param array $sites 场地
     * @param array $profile 优势/冷链/结算等
     * @param int $galleryCount 照片图集数量（不含资质）
     */
    public function evaluate(array $data, array $quals, array $products, array $sites, array $profile, int $galleryCount, bool $relaxed = false): array
    {
        $blocking = [];
        $warnings = [];
        $add = function (array &$list, string $field, string $code, string $message, string $severity = 'medium', string $suggestion = '') {
            $list[] = ['field' => $field, 'code' => $code, 'message' => $message, 'severity' => $severity, 'suggestion' => $suggestion];
        };

        $merType = self::normalizeMerType((string)($data['mer_type'] ?? ''));
        if (!in_array($merType, ['品牌方/工厂', '品牌方', '经销商'], true)) {
            $add($blocking, 'mer_type', 'required', '请选择商户类型：品牌方/工厂、品牌方或经销商', 'high');
        }

        // 必填与格式
        foreach (['mer_name' => '店铺名称', 'category' => '经营类目', 'mer_type' => '商户类型', 'city' => '所在城市', 'contact_name' => '联系人'] as $k => $label) {
            if (trim((string)($data[$k] ?? '')) === '') $add($blocking, $k, 'required', '请填写' . $label, 'high');
        }
        if (!preg_match('/^1\d{10}$/', (string)($data['phone'] ?? ''))) {
            $add($blocking, 'phone', 'format', '注册手机号格式不正确', 'high');
        }
        $contactPhone = trim((string)($data['contact_phone'] ?? ''));
        if ($contactPhone === '' || !preg_match('/^[0-9+\-\s]{5,30}$/', $contactPhone)) {
            $add($blocking, 'contact_phone', 'format', '对外联系电话格式不正确', 'high');
        }
        if (trim((string)($data['contact_wechat'] ?? '')) === '') {
            $add($blocking, 'contact_wechat', 'required', '请填写对外微信号', 'high');
        }

        // 资质：提交时仅营业执照/身份证阻断，其余作为可后补提醒
        foreach ($this->qual->missingRequired($quals, $merType, $relaxed) as $issue) {
            $blocking[] = $issue + ['suggestion' => ''];
        }
        if ($relaxed) {
            foreach ($this->qual->missingDeferred($quals, $merType) as $issue) {
                $warnings[] = $issue + ['suggestion' => '可在初审或上架前补充'];
            }
        }

        // 商品（已迁至 sp 站，不再收集/校验）
        $productImageCount = 0;
        if (!self::PRODUCTS_OFFLINE) {
        if (!$products) {
            $add($warnings, 'products', 'empty', '还没有录入商品，建议至少填写 1 个，方便平台代上架', 'medium');
        }
        $names = [];
        $productImageCount = 0;
        foreach ($products as $i => $p) {
            $label = '第 ' . ($i + 1) . ' 个商品';
            $name = trim((string)($p['name'] ?? ''));
            if ($name === '') $add($blocking, 'products.' . $i . '.name', 'required', $label . '缺少商品名', 'high');
            if ($name !== '' && in_array($name, $names, true)) $add($warnings, 'products.' . $i . '.name', 'duplicate', $label . '与前面的商品重名', 'low');
            if ($name !== '') $names[] = $name;
            $supply = (float)($p['supply_price'] ?? 0);
            $min = (float)($p['min_price'] ?? 0);
            $market = (float)($p['market_price'] ?? 0);
            if ($supply <= 0 || $min <= 0) {
                $add($blocking, 'products.' . $i . '.price', 'required', $label . '缺少成本价/供货价或最低批发价-对外', 'high');
            } elseif ($supply > $min) {
                $add($warnings, 'products.' . $i . '.price', 'price_order', $label . '成本价/供货价高于最低批发价-对外，请核对', 'high', '确认是否填反了价格');
            }
            if ($market > 0 && $min > $market) {
                $add($warnings, 'products.' . $i . '.price', 'price_order', $label . '最低批发价-对外高于市场价，请核对', 'medium');
            }
            // 69 码：选填，填了必须是 13 位且 69 开头；单位仅允许件/箱
            $barcode = trim((string)($p['barcode'] ?? ''));
            $barcodeUnit = trim((string)($p['barcode_unit'] ?? ''));
            if ($barcode !== '' && !preg_match('/^69\d{11}$/', $barcode)) {
                $add($blocking, 'products.' . $i . '.barcode', 'format', $label . '的69码应为13位数字且以69开头', 'high');
            }
            if ($barcode !== '' && !in_array($barcodeUnit, ['件', '箱'], true)) {
                $add($blocking, 'products.' . $i . '.barcode_unit', 'required', $label . '请选择69码单位（件/箱）', 'high');
            }
            if ((int)($p['stock'] ?? 0) < 0 || (int)($p['moq'] ?? 0) < 0) {
                $add($blocking, 'products.' . $i . '.stock', 'format', $label . '库存或起批量不能为负数', 'high');
            }
            if ((int)($p['is_import'] ?? 0) === 1) {
                $customs = is_array($p['customs_declaration'] ?? null) ? $p['customs_declaration'] : [];
                $inspection = is_array($p['inspection_certificate'] ?? null) ? $p['inspection_certificate'] : [];
                if (!$customs) $add($blocking, 'products.' . $i . '.customs_declaration', 'required', $label . '为进口商品，请上传进口报关单', 'high');
                if (!$inspection) $add($blocking, 'products.' . $i . '.inspection_certificate', 'required', $label . '为进口商品，请上传入境货物检验检疫证明', 'high');
            }
            $productImageCount += is_array($p['images'] ?? null) ? count($p['images']) : 0;
        }
        }

        // 场地
        if (!$sites) {
            $add($warnings, 'sites', 'empty', '还没有添加场地，建议补充店铺/冷库/工厂信息', 'medium');
        }
        foreach ($sites as $i => $s) {
            if (trim((string)($s['site_type'] ?? '')) === '') {
                $add($blocking, 'sites.' . $i . '.site_type', 'required', '第 ' . ($i + 1) . ' 个场地缺少类型', 'high');
            }
            if ((float)($s['lng'] ?? 0) == 0 && (float)($s['lat'] ?? 0) == 0) {
                $add($warnings, 'sites.' . $i . '.map', 'no_coord', '第 ' . ($i + 1) . ' 个场地未标注地图位置', 'low');
            }
        }

        // 工厂型商户：场地与字段均为可后补提醒（2026-12-10 起不阻断）
        if ($merType === '品牌方/工厂') {
            $factory = null;
            foreach ($sites as $s) {
                if (($s['site_type'] ?? '') === 'factory') { $factory = $s; break; }
            }
            if (!$factory) {
                $add($warnings, 'sites', 'factory_deferred', '品牌方/工厂建议补充工厂场地，可在初审前补充', 'medium', '');
            } else {
                foreach (['site_name' => '工厂名称', 'address' => '详细地址', 'area' => '面积', 'capacity' => '产能/库容'] as $k => $label) {
                    if (trim((string)($factory[$k] ?? '')) === '') {
                        $add($warnings, 'sites.factory.' . $k, 'deferred', '工厂场地' . $label . '未填写，初审前补充', 'medium');
                    }
                }
            }
        }

        // 文案红线
        $copyText = (string)($profile['advantages'] ?? '') . "\n" . (string)($profile['cold_chain'] ?? '') . "\n" . (string)($profile['operation'] ?? '');
        foreach (['最低价', '全网最低', '第一', '最好', '最佳', '绝对', '国家级', '顶级', '100%', '保证'] as $word) {
            if ($word !== '' && mb_strpos($copyText, $word) !== false) {
                $add($warnings, 'advantages', 'ad_law', '文案中出现“' . $word . '”等绝对化表述，建议改为可验证描述', 'medium', '避免极限词，改为具体事实/数据');
                break;
            }
        }

        // 期望上线时间“其他”原因
        if (($profile['launch_time'] ?? '') === '其他' && trim((string)($profile['launch_time_note'] ?? '')) === '') {
            $add($blocking, 'launch_time', 'required', '请说明其他上线时间的原因', 'high');
        }

        // 营业执照名称（公司全称）与店铺名分开收集
        $licenseName = trim((string)($profile['license_name'] ?? ''));
        if ($licenseName === '') {
            $add($blocking, 'license_name', 'required', '请填写营业执照名称（公司全称）', 'high');
        }

        // 财税信息（改为微信群收集，不再收集/校验）
        if (!self::FINANCE_OFFLINE) {
        $finance = is_array($profile['finance'] ?? null) ? $profile['finance'] : [];
        $bankName = trim((string)($finance['bank_name'] ?? ''));
        // 2026-12-22 Linf：个体户的开户名 = 经营者姓名，本来就 ≠ 字号（执照名称）→ 不能按「须与执照一致」阻断。
        //   企业仍严格一致。判主体走 LicenseConsistencyService::isIndividualSubject（subject_type 权威 + mer_type 兜底）。
        $isIndividualSubject = LicenseConsistencyService::isIndividualSubject($data, $profile);
        if (!$isIndividualSubject && $bankName !== '' && $licenseName !== ''
            && self::normalizeCompanyName($bankName) !== self::normalizeCompanyName($licenseName)) {
            $add($blocking, 'finance.bank_name', 'mismatch',
                '对公户开户名称须与营业执照名称一致：执照为「' . mb_substr($licenseName, 0, 30)
                . '」，当前为「' . mb_substr($bankName, 0, 30) . '」', 'high');
        }

        $bankMissing = [];
        foreach ([
            'bank_name' => '对公户开户名称（户名）',
            'bank_branch' => '开户银行',
            'bank_sub_branch' => '开户支行/网点',
            'bank_account' => '对公银行账号',
        ] as $k => $label) {
            if (trim((string)($finance[$k] ?? '')) === '') {
                if ($relaxed) {
                    $bankMissing[] = $label;
                } else {
                    $add($blocking, 'finance.' . $k, 'required', '请填写' . $label, 'high');
                }
            }
        }
        if ($relaxed && $bankMissing) {
            $add($warnings, 'finance.bank', 'deferred', '对公户信息未填完整（' . implode('、', $bankMissing) . '），签约/首次结算前补充', 'medium', '可在商户后台补充');
        }

        $wxQr = is_array($finance['wechat_qr'] ?? null) ? $finance['wechat_qr'] : [];
        $aliQr = is_array($finance['alipay_qr'] ?? null) ? $finance['alipay_qr'] : [];
        if (!$wxQr && !$aliQr) {
            if ($relaxed) {
                $add($warnings, 'finance.wechat_qr', 'deferred', '个人微信/支付宝收款码未上传，初审前补充；如涉及二次结算需提供', 'medium');
            } else {
                $add($blocking, 'finance.wechat_qr', 'required', '请至少上传个人微信收款码或支付宝收款码', 'high');
            }
        }

        $invoiceType = trim((string)($finance['invoice_type'] ?? ''));
        if ($invoiceType === '') {
            if ($relaxed) {
                $add($warnings, 'finance.invoice_type', 'deferred', '开票类型未选择，签约前补充', 'medium');
            } else {
                $add($blocking, 'finance.invoice_type', 'required', '请选择开票类型（专票/普票/暂不开票）', 'high');
            }
        } elseif ($invoiceType !== '暂不开票') {
            $invoiceChecks = [
                'taxpayer_type' => ['纳税人类型', '请选择纳税人类型'],
                'invoice_title' => ['发票抬头', '请填写发票抬头'],
                'tax_no' => ['纳税人识别号', '请填写纳税人识别号'],
            ];
            if ($invoiceType === '增值税专用发票') {
                $invoiceChecks += [
                    'invoice_address' => ['注册地址', '开专票请填写注册地址'],
                    'invoice_phone' => ['注册电话', '开专票请填写注册电话'],
                    'invoice_bank' => ['开户银行', '开专票请填写开户银行'],
                    'invoice_account' => ['银行账号', '开专票请填写银行账号'],
                ];
            }
            $invoiceMissing = [];
            foreach ($invoiceChecks as $k => $meta) {
                if (trim((string)($finance[$k] ?? '')) === '') {
                    $invoiceMissing[] = $meta[0];
                    if (!$relaxed) {
                        $add($blocking, 'finance.' . $k, 'required', $meta[1], 'high');
                    }
                }
            }
            if ($relaxed && $invoiceMissing) {
                $add($warnings, 'finance.invoice', 'deferred', '开票信息未填完整（' . implode('、', $invoiceMissing) . '），签约前补充', 'medium');
            }
        }
        }

        $completeness = $this->completeness($data, $quals, $products, $sites, $profile, $galleryCount);
        $correctness = max(0, 100 - count($blocking) * 20 - count($warnings) * 5);
        $imageScore = (int)round($this->qual->score($quals) * 0.7 + min(20, $galleryCount * 2) + min(10, $productImageCount));
        $imageScore = max(0, min(100, $imageScore));

        $productScore = self::PRODUCTS_OFFLINE ? 40 : (count($products) >= 3 ? 40 : (count($products) === 2 ? 30 : (count($products) === 1 ? 20 : 0)));
        $siteScore = count($sites) >= 3 ? 30 : (count($sites) === 2 ? 25 : (count($sites) === 1 ? 15 : 0));
        $textScore = 0;
        if (trim((string)($profile['advantages'] ?? '')) !== '') $textScore += 15;
        if (trim((string)($profile['cold_chain'] ?? '')) !== '') $textScore += 15;
        $depth = $productScore + $siteScore + $textScore;

        $score = (int)round($completeness * 0.4 + $correctness * 0.25 + $imageScore * 0.2 + $depth * 0.15);
        $score = max(0, min(100, $score));
        $grade = $score >= 85 ? 'A' : ($score >= 70 ? 'B' : ($score >= 60 ? 'C' : 'D'));
        if (!empty($blocking)) {
            $score = min($score, 59);
            $grade = 'D';
        }

        return [
            'rule_version' => self::RULE_VERSION,
            'score' => $score,
            'grade' => $grade,
            'dimensions' => [
                'completeness' => $completeness,
                'correctness' => $correctness,
                'images' => $imageScore,
                'depth' => $depth,
            ],
            'blocking' => $blocking,
            'warnings' => $warnings,
            'summary' => '完整度 ' . $completeness . '%，质量评分 ' . $score . '（' . $grade . '），硬性缺项 ' . count($blocking) . ' 条，建议 ' . count($warnings) . ' 条',
        ];
    }

    // 企业名称归一：去空格、全角转半角、括号统一、英文小写
    public static function normalizeCompanyName(string $name): string
    {
        $s = trim($name);
        if ($s === '') return '';
        if (function_exists('mb_convert_kana')) {
            $s = mb_convert_kana($s, 'as', 'UTF-8');
        }
        $s = str_replace(['（', '）', '〔', '〕', '【', '】'], ['(', ')', '(', ')', '[', ']'], $s);
        $s = preg_replace('/[\s\x{3000}]+/u', '', $s);
        return mb_strtolower((string)$s);
    }

    /** 兼容旧选项：生产商/工厂→品牌方/工厂，品牌商→品牌方 */
    public static function normalizeMerType(string $type): string
    {
        $type = trim($type);
        $map = ['生产商/工厂' => '品牌方/工厂', '品牌商' => '品牌方'];
        return $map[$type] ?? $type;
    }

    /** 与前端/后台一致的完整度 0-100 */
    public function completeness(array $data, array $quals, array $products, array $sites, array $profile, int $galleryCount): int
    {
        $score = 0;
        if (($data['mer_name'] ?? '') !== '' && ($data['category'] ?? '') !== '' && ($data['mer_type'] ?? '') !== ''
            && ($data['city'] ?? '') !== '' && ($data['contact_name'] ?? '') !== '' && ($data['phone'] ?? '') !== '') {
            $score += 28;
        }
        if (count($sites) > 0) $score += 16;
        if (self::PRODUCTS_OFFLINE || count($products) > 0) $score += 14;
        if (trim((string)($profile['advantages'] ?? '')) !== '') $score += 5;
        if (($profile['settlement'] ?? '') !== '' || !empty($profile['delivery'])) $score += 6;
        // 对外联系方式 4 分
        if (trim((string)($data['contact_wechat'] ?? '')) !== '') $score += 2;
        if (trim((string)($data['service_time'] ?? '')) !== '') $score += 1;
        if (trim((string)($data['wechat_qr'] ?? '')) !== '') $score += 1;
        // 资质 15 分 + 图集 5 分
        if (!empty($quals['license'])) $score += 3;
        if (!empty($quals['id_front'])) $score += 2;
        if (!empty($quals['id_back'])) $score += 2;
        if (!empty($quals['food_license']) || !empty($quals['food_filing']) || !empty($quals['sc_license'])) $score += 2;
        if (!empty($quals['cold_chain_proof'])) $score += 2;
        if (!empty($quals['brand_auth'])) $score += 2;
        if (!empty($quals['test_report'])) $score += 2;
        if ($galleryCount > 0) $score += 5;
        // 财税 7 分：改为微信群收集，按“不适用”满分计入
        if (self::FINANCE_OFFLINE) {
            $score += 7;
        } else {
        $finance = is_array($profile['finance'] ?? null) ? $profile['finance'] : [];
        if (trim((string)($finance['bank_name'] ?? '')) !== '' && trim((string)($finance['bank_branch'] ?? '')) !== ''
            && trim((string)($finance['bank_sub_branch'] ?? '')) !== '' && trim((string)($finance['bank_account'] ?? '')) !== '') {
            $score += 3;
        }
        if (!empty($finance['wechat_qr']) || !empty($finance['alipay_qr'])) $score += 2;
        $invoiceType = trim((string)($finance['invoice_type'] ?? ''));
        if ($invoiceType !== '' && ($invoiceType === '暂不开票'
            || (trim((string)($finance['invoice_title'] ?? '')) !== '' && trim((string)($finance['tax_no'] ?? '')) !== ''))) {
            $score += 2;
        }
        }
        return min(100, $score);
    }
}
