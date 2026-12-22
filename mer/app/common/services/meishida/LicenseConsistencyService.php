<?php
// +----------------------------------------------------------------------
// | 每食达 · 入驻一致性核验服务（执照 OCR ↔ 填报信息；P0 Bug 修复）
// | 用途：
// |   1) 提交强校验（BetaApplyController::submit）：license[0] → 腾讯云 OCR（按 URL 缓存 24h）
// |      → OCR name vs profile.license_name（公司名称；normalize/包含）→ 不一致拒绝；店铺名 mer_name 不参与；
// |        一致/未核对写 profile_json.license_ocr（服务端可信值）；信用代码/开户名/期限/住所等见 evaluate()；
// |      OCR 失败/未配置 → 允许提交但写 ok=false（标未核对）；同时校验开户名(finance.bank_name)与执照名一致；
// |   2) AI 审核事实（AiAssistService → FactsBuilder）：历史/缺 OCR 记录审核时自动补 OCR（缓存 24h）；
// |      输出一致性矩阵 consistency + hard_fail（名称不一致/过期/开户名不一致=硬失败）；
// |   3) 通过闸门（AiAssistService 旁路 / admin approve）：hard_fail 非空 → 拒绝通过；OCR 未核对 → 需 license_checked=1；
// |      超管强制通过默认关闭（msd_review_hard_override=0；=1 且超管才放行）；
// |   4) detail/ai-assist API 输出 hard_fail/consistency/ocr_ok（前端可标红/标黄）。
// | 边界：只读业务数据；不自动通过/驳回；OCR 原文不落日志/响应（仅结构化字段）；法人/联系人姓名在一致性条目中脱敏展示。
// | 复用：TencentOcrService::recognizeLicense（既有腾讯云 OCR；证件图片不进大模型）；
// |       OCR 缓存键与 JoinOcrController 一致（msd_join_ocr_license_<md5(url)>，24h），可复用既有识别结果。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Cache;

class LicenseConsistencyService
{
    const OCR_CACHE_PREFIX = 'msd_join_ocr_license_';
    const OCR_CACHE_TTL = 86400;
    const EXPIRING_DAYS = 60;
    const SOURCE = 'tencent_ocr';
    const OVERRIDE_CONFIG_KEY = 'msd_review_hard_override';

    /** @var callable|null */
    private $ocr;
    /** @var callable|null */
    private $cacheGet;
    /** @var callable|null */
    private $cacheSet;
    /** @var callable|null */
    private $clock;
    /** @var callable|null */
    private $configGet;

    /**
     * @param callable|null $ocr       fn(string $url): array（返回 OCR 字段；默认 TencentOcrService）
     * @param callable|null $cacheGet  fn(string $key, $default = null)
     * @param callable|null $cacheSet  fn(string $key, $value, int $ttl)
     * @param callable|null $clock     fn(): int
     * @param callable|null $configGet fn(string $key): string
     */
    public function __construct(?callable $ocr = null, ?callable $cacheGet = null, ?callable $cacheSet = null, ?callable $clock = null, ?callable $configGet = null)
    {
        $this->ocr = $ocr;
        $this->cacheGet = $cacheGet;
        $this->cacheSet = $cacheSet;
        $this->clock = $clock;
        $this->configGet = $configGet;
    }

    // ================================================================ 对外：评估/提交/闸门

    /**
     * 评估一条申请（纯读；可触发 OCR 但会缓存；不写业务表）。
     * @param array $detail 申请详情（mer_name/mer_type/category/city/contact_name/profile/qualifications/images/mer_id...）
     * @param array $opts   ['force_ocr'=>bool,'now'=>int]
     * @return array{ocr_ok:bool,license_ocr:array,hard_fail:array,consistency:array,license_checked:bool,image_hash:string,ocr_cached:bool}
     */
    public function evaluate(array $detail, array $opts = []): array
    {
        $now = (int)($opts['now'] ?? $this->now());
        $profile = is_array($detail['profile'] ?? null) ? $detail['profile'] : [];
        $quals = is_array($detail['qualifications'] ?? null) ? $detail['qualifications'] : [];
        $merName = trim((string)($detail['mer_name'] ?? ''));
        $companyName = trim((string)($profile['license_name'] ?? ''));
        $merTypeRaw = trim((string)($detail['mer_type'] ?? ''));
        $merType = self::normalizeMerType($merTypeRaw);
        $category = trim((string)($detail['category'] ?? ''));
        $city = trim((string)($detail['city'] ?? ''));
        $contactName = trim((string)($detail['contact_name'] ?? ''));
        $licenseName = trim((string)($profile['license_name'] ?? ''));
        $declaredCredit = trim((string)($profile['credit_code'] ?? ''));
        $finance = is_array($profile['finance'] ?? null) ? $profile['finance'] : [];
        $bankName = trim((string)($finance['bank_name'] ?? ''));
        $images = is_array($detail['images'] ?? null) ? $detail['images'] : [];

        $licenseUrls = [];
        if (is_array($quals['license'] ?? null)) {
            foreach ($quals['license'] as $u) {
                if (is_string($u) && trim($u) !== '') $licenseUrls[] = trim($u);
            }
        }
        $licenseUrl = $licenseUrls[0] ?? '';
        $imageHash = $licenseUrl !== '' ? md5($licenseUrl) : '';

        // 1) 取 OCR：profile.license_ocr（可信值，URL hash 一致才复用）或重新识别（24h 缓存）
        $stored = is_array($profile['license_ocr'] ?? null) ? $profile['license_ocr'] : null;
        $ocrCached = false;
        $ocrRow = null;
        $forceOcr = !empty($opts['force_ocr']);
        if (!$forceOcr && $stored && !empty($stored['ok']) && $imageHash !== '' && (string)($stored['image_hash'] ?? '') === $imageHash && trim((string)($stored['name'] ?? '')) !== '') {
            $ocrRow = $stored;
            $ocrCached = true;
        } else {
            $ocrRow = $this->recognize($licenseUrl, $imageHash, $now, $ocrCached);
        }
        $ocrOk = !empty($ocrRow['ok']);
        $ocrName = $ocrOk ? trim((string)($ocrRow['name'] ?? '')) : '';
        if ($ocrOk && $ocrName === '') {
            // OCR 成功但未识别到名称：视为未核对（不硬失败）
            $ocrOk = false;
            $ocrRow['ok'] = false;
            $ocrRow['error'] = 'OCR 未识别到执照名称，请人工核对';
        }
        $ocr = [
            'ok' => $ocrOk,
            'name' => $ocrOk ? mb_substr($ocrName, 0, 80) : '',
            'credit_code' => $ocrOk ? mb_substr(trim((string)($ocrRow['credit_code'] ?? '')), 0, 40) : '',
            'legal_person' => $ocrOk ? mb_substr(trim((string)($ocrRow['legal_person'] ?? '')), 0, 40) : '',
            'address' => $ocrOk ? mb_substr(trim((string)($ocrRow['address'] ?? '')), 0, 160) : '',
            'business' => $ocrOk ? mb_substr(trim((string)($ocrRow['business'] ?? '')), 0, 400) : '',
            'type' => $ocrOk ? mb_substr(trim((string)($ocrRow['type'] ?? '')), 0, 80) : '',
            'period' => $ocrOk ? mb_substr(trim((string)($ocrRow['period'] ?? '')), 0, 80) : '',
            'checked_at' => (string)($ocrRow['checked_at'] ?? date('Y-m-d H:i:s', $now)),
            'source' => self::SOURCE,
            'image_hash' => $imageHash,
            'error' => $ocrOk ? '' : mb_substr((string)($ocrRow['error'] ?? 'OCR 未核对'), 0, 120),
        ];

        // 2) 一致性矩阵 + 硬失败
        $consistency = [];
        $hardFail = [];
        $addC = function (string $key, string $label, $declared, $extracted, $match, string $severity, string $detail = '', bool $similar = false) use (&$consistency) {
            $consistency[] = [
                'key' => $key,
                'label' => $label,
                'declared' => is_scalar($declared) || $declared === null ? $declared : json_encode($declared, JSON_UNESCAPED_UNICODE),
                'extracted' => is_scalar($extracted) || $extracted === null ? $extracted : json_encode($extracted, JSON_UNESCAPED_UNICODE),
                'match' => $match,
                'similar' => $similar, // 仅提示（简称/全称关系）；不参与 match/hard_fail
                'severity' => $severity,
                'detail' => mb_substr($detail, 0, 160),
            ];
        };

        // 2.1 OCR 状态
        $addC('license_ocr', '营业执照 OCR 核验', '已上传执照', $ocrOk ? '识别成功' : '未识别/未配置', $ocrOk ? true : null, $ocrOk ? 'low' : 'medium',
            $ocrOk ? ('OCR 已识别（' . $ocr['source'] . '，' . $ocr['checked_at'] . '）') : ('OCR 未核对：' . ($ocr['error'] ?: '识别失败') . '；需人工看图核对执照名称/期限'));

        // 2.2 公司名称（profile.license_name）↔ OCR（硬失败；店铺名 mer_name 不参与一致性判定）
        $nameCmp = self::compareNames($companyName, $ocrName);
        $nameMatch = ($ocrOk && $companyName !== '') ? $nameCmp['match'] : null;
        $nameSeverity = $nameMatch === false ? 'high' : ($nameMatch === null ? 'medium' : 'low');
        $nameDetail = '';
        if ($companyName === '') {
            $nameDetail = $ocrOk
                ? ('未填写/确认公司名称（OCR 识别为「' . $ocrName . '」，请填写/确认公司名称）')
                : '未填写公司名称，且 OCR 未核对，需人工核对';
        } elseif ($nameMatch === false) {
            $nameDetail = '公司名称不一致：填报/确认「' . $companyName . '」｜ 执照「' . $ocrName . '」'
                . (!empty($nameCmp['similar']) ? '（简称/全称不视为一致，须填写执照全称）' : '')
                . '，请将公司名称改为与营业执照一致（或重新上传执照）后重新提交';
        } elseif ($nameMatch === true) {
            $nameDetail = '公司名称与执照名称一致（归一化后严格相等）';
        } elseif (!$ocrOk) {
            $nameDetail = '执照 OCR 未核对，需人工看图核对公司名称与执照是否一致';
        }
        $addC('license_name', '公司名称（执照）↔OCR', $companyName, $ocrOk ? $ocrName : '', $nameMatch, $nameSeverity, $nameDetail, !empty($nameCmp['similar']));
        if ($nameMatch === false) {
            $hardFail[] = [
                'code' => 'license_name',
                'title' => '公司名称与营业执照不一致',
                'detail' => '公司名称不一致：填报/确认「' . $companyName . '」｜ 执照「' . $ocrName . '」，请将公司名称改为与营业执照一致（或重新上传执照）后重新提交',
                'script_item' => '公司名称不一致：填报/确认「' . $companyName . '」｜ 执照「' . $ocrName . '」，请将公司名称改为与营业执照一致（或重新上传执照）后重新提交',
                'evidence' => ['ocr:license.name', 'field:profile.license_name'],
            ];
        }

        // 2.3 信用代码 ↔ 填报（P1 字段；warn）
        $creditOcr = $ocr['credit_code'];
        $creditMatch = null;
        if ($declaredCredit !== '' && $creditOcr !== '') {
            $creditMatch = strtoupper(preg_replace('/\s+/', '', $declaredCredit)) === strtoupper(preg_replace('/\s+/', '', $creditOcr));
        }
        $creditMatch = null;
        $creditDetail = '';
        if ($declaredCredit === '') {
            $creditDetail = $ocrOk && $creditOcr !== '' ? ('未填写统一社会信用代码（OCR 识别为「' . $creditOcr . '」，请填写/确认）') : '未填写统一社会信用代码，且 OCR 未核对，请手填并人工核对';
        } elseif ($ocrOk && $creditOcr !== '') {
            $creditMatch = strtoupper(preg_replace('/\s+/', '', $declaredCredit)) === strtoupper(preg_replace('/\s+/', '', $creditOcr));
            $creditDetail = $creditMatch ? '统一社会信用代码与执照一致' : ('统一社会信用代码不一致：填写「' . $declaredCredit . '」｜ 执照「' . $creditOcr . '」，请核对后重新提交');
        } else {
            $creditDetail = '信用代码 OCR 未核对，需人工核对与执照是否一致（以执照为准）';
        }
        $addC('credit_code', '统一社会信用代码↔OCR', $declaredCredit, $creditOcr, $creditMatch,
            $creditMatch === false ? 'high' : ($creditMatch === null ? 'medium' : 'low'), $creditDetail);
        if ($creditMatch === false) {
            $hardFail[] = [
                'code' => 'credit_code',
                'title' => '统一社会信用代码与营业执照不一致',
                'detail' => '统一社会信用代码不一致：填写「' . $declaredCredit . '」｜ 执照「' . $creditOcr . '」，请核对后重新提交',
                'script_item' => '统一社会信用代码不一致：填写「' . $declaredCredit . '」｜ 执照「' . $creditOcr . '」，请核对后重新提交',
                'evidence' => ['ocr:license.credit_code', 'field:profile.credit_code'],
            ];
        }

        // 2.4 法人 ↔ 联系人（warn；脱敏展示）
        $legal = $ocr['legal_person'];
        $contactMasked = self::maskName($contactName);
        $legalMasked = self::maskName($legal);
        $legalMatch = null;
        if ($ocrOk && $legal !== '' && $contactName !== '') {
            $legalMatch = self::samePerson($contactName, $legal);
        }
        $addC('legal_person_contact', '法人↔联系人', $contactMasked, $legalMasked, $legalMatch,
            $legalMatch === false ? 'medium' : 'low',
            $legalMatch === false ? '联系人与营业执照法人不一致（姓名已脱敏）；请确认非法人联系人已获授权并补充说明' : ($legalMatch === true ? '联系人与执照法人一致' : ($ocrOk ? '未识别到法人/未填联系人，需人工核对' : 'OCR 未核对，需人工核对联系人与法人关系')));

        // 2.5 住所 ↔ 城市（warn）
        $addrMatch = null;
        $addrSummary = '';
        if ($ocrOk && $ocr['address'] !== '' && $city !== '') {
            $addrCmp = self::compareCity($city, $ocr['address']);
            $addrMatch = $addrCmp['match'];
            $addrSummary = $addrCmp['extracted'];
        }
        $addC('license_address', '执照住所↔所在城市', $city, $addrSummary, $addrMatch,
            $addrMatch === false ? 'high' : ($addrMatch === null ? 'medium' : 'low'),
            $addrMatch === false ? '执照住所与填报城市不一致，请核对实际经营/注册地址' : ($addrMatch === true ? '执照住所城市与填报城市一致' : ($ocrOk ? '执照住所未识别或未填城市，需人工核对' : 'OCR 未核对，需人工核对住所与城市')));

        // 2.6 经营范围 ↔ 经营类目（warn）
        $biz = $ocr['business'];
        $bizMatch = null;
        $foodLike = self::isFoodCategory($category);
        if ($ocrOk && $biz !== '' && $category !== '') {
            $bizMatch = true;
            $bizDetail = '经营范围与经营类目未发现明显冲突';
            if ($foodLike) {
                $hasFood = (bool)preg_match('/(食品|预包装|食用农产品|保健食品|特殊食品)/u', $biz);
                if (!$hasFood) {
                    $bizMatch = false;
                    $bizDetail = '经营类目涉及食品/冻品，但执照经营范围未体现食品/预包装/食用农产品，请核对类目或经营范围';
                }
            }
            $hasTrade = (bool)preg_match('/(销售|批发|零售|贸易|生产|加工|制造|经营|服务|咨询|电子商务)/u', $biz);
            if ($bizMatch === true && !$hasTrade) {
                $bizMatch = false;
                $bizDetail = '执照经营范围未体现销售/批发/生产/服务等经营方式，请核对经营范围';
            }
        } else {
            $bizDetail = $ocrOk ? '未填类目或未识别经营范围，需人工核对' : 'OCR 未核对，需人工核对经营范围与类目';
        }
        $addC('license_business', '经营范围↔经营类目', $category, $biz !== '' ? mb_substr($biz, 0, 80) : '', $bizMatch,
            $bizMatch === false ? 'high' : ($bizMatch === null ? 'medium' : 'low'), $bizDetail);

        // 2.7 执照类型/经营范围 ↔ 商户类型（warn）
        $typeMatch = null;
        $typeDetail = '';
        if ($ocrOk && ($biz !== '' || $ocr['type'] !== '') && $merType !== '') {
            $typeMatch = true;
            $scope = $ocr['type'] . ' ' . $biz;
            $factoryIntent = (bool)preg_match('/(工厂|品牌方\/工厂|生产)/u', $merTypeRaw);
            $hasFactory = (bool)preg_match('/(生产|制造|加工|工厂)/u', $scope);
            if ($factoryIntent && !$hasFactory) {
                $typeMatch = false;
                $typeDetail = '商户类型为「' . $merTypeRaw . '」，但执照类型/经营范围未见生产/加工/制造，请核对工厂资质（SC/场地等）';
            } elseif (!$factoryIntent && $hasFactory && !preg_match('/(销售|批发|零售|贸易)/u', $biz)) {
                $typeMatch = false;
                $typeDetail = '执照经营范围以生产/加工为主，与商户类型「' . $merTypeRaw . '」可能不匹配，请核对经营模式';
            } else {
                $typeDetail = '执照类型/经营范围与商户类型未发现明显冲突';
            }
        } else {
            $typeDetail = $ocrOk ? '未填商户类型或未识别执照类型/经营范围，需人工核对' : 'OCR 未核对，需人工核对执照类型与商户类型';
        }
        $addC('license_type', '执照类型↔商户类型', $merTypeRaw, $ocrOk ? $ocr['type'] : '', $typeMatch,
            $typeMatch === false ? 'medium' : ($typeMatch === null ? 'medium' : 'low'), $typeDetail);

        // 2.8 营业期限（过期=硬失败；快到期/无法解析=warn）
        $period = $ocrOk ? self::parsePeriod($ocr['period'], $now) : ['status' => 'unknown', 'end' => '', 'days' => null];
        $periodMatch = null;
        $periodSeverity = 'medium';
        $periodDetail = '';
        if (!$ocrOk) {
            $periodDetail = 'OCR 未核对，需人工核对营业期限';
        } elseif ($period['status'] === 'expired') {
            $periodMatch = false;
            $periodSeverity = 'high';
            $periodDetail = '营业执照已过营业期限（至 ' . $period['end'] . '），请更换有效营业执照后重新提交';
            $hardFail[] = [
                'code' => 'license_expired',
                'title' => '营业执照已过营业期限',
                'detail' => '执照营业期限至 ' . $period['end'] . '，已过期，请更换有效营业执照后重新提交',
                'script_item' => '营业执照已过营业期限（至 ' . $period['end'] . '），请更换有效营业执照后重新提交',
                'evidence' => ['ocr:license.period', 'field:qualifications.license'],
            ];
        } elseif ($period['status'] === 'expiring') {
            $periodMatch = true;
            $periodSeverity = 'medium';
            $periodDetail = '营业执照即将到期（至 ' . $period['end'] . '，剩余 ' . (int)$period['days'] . ' 天），请提醒商户及时续期';
        } elseif ($period['status'] === 'ok') {
            $periodMatch = true;
            $periodSeverity = 'low';
            $periodDetail = '营业执照在有效期内' . ($period['end'] !== '' ? '（至 ' . $period['end'] . '）' : '');
        } else {
            $periodDetail = '营业期限未识别（' . ($ocr['period'] !== '' ? 'OCR 原文：' . $ocr['period'] : 'OCR 未返回') . '），需人工核对是否在有效期内';
        }
        $addC('license_period', '营业期限/有效期', '', $ocr['period'] !== '' ? $ocr['period'] : ($ocrOk ? '未识别' : ''), $periodMatch, $periodSeverity, $periodDetail);

        // 2.9 开户名称 ↔ 户名主体（2026-12-22 Linf 口径）：
        //   企业：对公账户开户名 = 执照全称（严格一致，不一致=硬失败）；
        //   个体户：开户名 = **经营者姓名**，本来就与字号（执照名称）不同 → 只做核对提示，绝不硬失败。
        //   判主体用 subject_type（权威枚举 SUBJECT_TYPE_INDIVIDUAL），mer_type 含「个体/个人」作兜底。
        $isIndividual = self::isIndividualSubject($detail, $profile);
        $legalPerson = trim((string)($detail['legal_person'] ?? ($profile['legal_person'] ?? '')));
        $bankTarget = $ocrOk && $ocrName !== '' ? $ocrName : $companyName;
        $bankMatch = null;
        $bankDetail = '';
        $bankCmp = null;
        $bankSeverity = null;
        $bankLabel = $isIndividual ? '开户名称↔经营者/执照' : '开户名称↔公司名称';
        if ($bankName === '') {
            $bankDetail = $isIndividual
                ? '未填写开户名称（选填；个体户开户名一般为经营者姓名，可与字号不同）'
                : '未填写开户名称（选填；如填写须与执照名称一致）';
        } elseif ($isIndividual) {
            // 个体户：开户名匹配到「经营者姓名」或「执照/字号名称」任意一个即算通过；
            //   都对不上也不判失败 —— 只标「需人工核对经营者身份」（可能用了经营者曾用名/缩写）。
            $cands = [];
            if ($legalPerson !== '') $cands[] = ['name' => $legalPerson, 'why' => '经营者姓名'];
            if ($contactName !== '')  $cands[] = ['name' => $contactName,  'why' => '联系人姓名'];
            if ($bankTarget !== '')   $cands[] = ['name' => $bankTarget,   'why' => '执照/字号名称'];
            $hit = null;
            foreach ($cands as $c) {
                $cmp = self::compareNames($bankName, $c['name']);
                if ($cmp['match'] === true && $hit === null) {
                    $hit = $c;
                    $bankCmp = $cmp;
                }
            }
            if ($hit !== null) {
                $bankMatch = true;
                $bankDetail = '个体户开户名称与「' . $hit['name'] . '」（' . $hit['why'] . '）一致';
            } else {
                $bankMatch = null;
                $bankSeverity = 'medium';
                $lack = [];
                if ($legalPerson === '') $lack[] = '未填经营者姓名（可补填后自动核对）';
                $bankDetail = '个体户开户名称「' . $bankName . '」未匹配到'
                    . ($legalPerson !== '' ? '经营者姓名「' . $legalPerson . '」' : '经营者姓名')
                    . ($bankTarget !== '' ? '或执照名称「' . $bankTarget . '」' : '')
                    . '；个体户允许开户名=经营者姓名（可与字号不同），请人工核对经营者身份证'
                    . ($lack ? '；' . implode('；', $lack) : '');
            }
        } elseif ($bankTarget === '') {
            $bankDetail = '缺少执照名称，无法核对开户名称';
        } else {
            $bankCmp = self::compareNames($bankName, $bankTarget);
            $bankMatch = $bankCmp['match'];
            if ($bankMatch === false) {
                $bankDetail = '开户名称「' . $bankName . '」与公司名称「' . $bankTarget . '」不一致'
                    . (!empty($bankCmp['similar']) ? '（简称/全称不视为一致，须填写公司全称）' : '') . '，请统一后重新提交';
                $hardFail[] = [
                    'code' => 'bank_name_mismatch',
                    'title' => '开户名称与公司名称不一致',
                    'detail' => '开户名称「' . $bankName . '」与公司名称「' . $bankTarget . '」不一致，请统一后重新提交',
                    'script_item' => '开户名称与公司名称不一致：开户名「' . $bankName . '」｜ 公司名称「' . $bankTarget . '」，请统一后重新提交',
                    'evidence' => ['field:profile.finance.bank_name', 'ocr:license.name'],
                ];
            } else {
                $bankDetail = '开户名称与公司名称一致（归一化后严格相等）';
            }
        }
        $addC('bank_name', $bankLabel, $bankName, $bankTarget, $bankMatch,
            $bankSeverity !== null ? $bankSeverity : ($bankMatch === false ? 'high' : 'low'), $bankDetail, !empty($bankCmp['similar']));

        // 2.10 图片复用（执照图与其它资质/图集 URL 重复=warn）
        $otherHashes = [];
        foreach ($quals as $k => $urls) {
            if ($k === 'license' || !is_array($urls)) continue;
            foreach ($urls as $u) if (is_string($u) && trim($u) !== '') $otherHashes[md5(trim($u))] = $k;
        }
        foreach ($images as $u) if (is_string($u) && trim($u) !== '') $otherHashes[md5(trim($u))] = 'images';
        $reuse = [];
        foreach ($licenseUrls as $u) {
            $h = md5($u);
            if (isset($otherHashes[$h])) $reuse[$h] = $otherHashes[$h];
        }
        $addC('image_reuse', '图片复用核验', count($licenseUrls) . ' 张执照', count($reuse) > 0 ? ('复用 ' . count($reuse) . ' 张') : '无复用',
            count($reuse) === 0, count($reuse) > 0 ? 'medium' : 'low',
            count($reuse) > 0 ? '营业执照图片与其它资质/图集重复（可能为同一文件复用），请人工核对图片与材料对应关系' : '未发现执照图片与其它资质/图集重复');

        $licenseChecked = $ocrOk && empty($hardFail) && $companyName !== '' && $declaredCredit !== '';

        return [
            'ocr_ok' => $ocrOk,
            'license_ocr' => $ocr,
            'hard_fail' => $hardFail,
            'consistency' => $consistency,
            'license_checked' => $licenseChecked,
            'company_name' => $companyName,
            'credit_code' => $declaredCredit,
            'image_hash' => $imageHash,
            'ocr_cached' => $ocrCached,
            'evaluated_at' => date('Y-m-d H:i:s', $now),
        ];
    }

    /**
     * 提交强校验（BetaApplyController::submit 调用）。
     * - hard_fail 非空 → 拒绝提交（message 含执照名称/期限/开户名依据）；
     * - OCR 失败/未配置 → 允许提交，license_ocr.ok=false（标未核对）；
     * - 返回 license_ocr（服务端可信值，写入 profile_json）。
     */
    public function checkSubmit(array $qualifications, array $row, array $profile): array
    {
        $detail = [
            'mer_name' => (string)($row['mer_name'] ?? ''),
            'mer_type' => (string)($row['mer_type'] ?? ''),
            'category' => (string)($row['category'] ?? ''),
            'city' => (string)($row['city'] ?? ''),
            'contact_name' => (string)($row['contact_name'] ?? ''),
            'profile' => $profile,
            'qualifications' => $qualifications,
            'images' => [],
        ];
        $eval = $this->evaluate($detail, ['force_ocr' => true]);
        $hard = $eval['hard_fail'];
        $ocrOk = !empty($eval['ocr_ok']);
        $declaredCompany = trim((string)($profile['license_name'] ?? ''));
        $declaredCredit = trim((string)($profile['credit_code'] ?? ''));
        $ocrName = $eval['ocr_ok'] ? (string)($eval['license_ocr']['name'] ?? '') : '';
        $ocrCode = $eval['ocr_ok'] ? (string)($eval['license_ocr']['credit_code'] ?? '') : '';
        // FUNC-02（2026-12-15）：1.0.266 旧客户端兼容 —— 旧客户端只发 profile.license_name=mer_name，
        // 不带 profile.credit_code / profile.license_ocr。服务端重 OCR 后：
        //   · 未带 license_ocr 且 credit_code 为空 = 旧客户端 → 自动用 OCR credit_code 补齐（写服务端可信值）；
        //   · OCR 也未识别出 code → 明确报错（请重新上传营业执照）；
        //   · 新客户端（带 license_ocr 或已填 credit_code）严格按现状（空/不一致仍拒）；
        //   · 公司名称仍严格 = OCR（旧客户端 license_name=mer_name 若与 OCR 不符 → 拒绝，正好拦住原名不一致 Bug）。
        $hasLicenseOcr = !empty($profile['license_ocr']) && is_array($profile['license_ocr']);
        $legacyClient = ($declaredCredit === '' && !$hasLicenseOcr);
        $creditAutoFilled = false;
        $creditAutoFillFailed = false;
        // 公司名称/统一社会信用代码均必填（OCR 成功时须与 OCR 严格一致；OCR 失败时手填 + 18 位格式校验 + 标未核对）
        $company = $declaredCompany;
        $credit = $declaredCredit;
        if ($credit === '' && $legacyClient) {
            if ($ocrOk && $ocrCode !== '') {
                $credit = $ocrCode;
                $creditAutoFilled = true;
            } else {
                $creditAutoFillFailed = true;
            }
        }
        $missingMsg = '';
        if ($company === '') $missingMsg = '请填写公司名称（须与营业执照一致）';
        elseif ($credit === '') $missingMsg = $creditAutoFillFailed ? '未能识别统一社会信用代码，请重新上传营业执照' : '请填写统一社会信用代码（须与营业执照一致）';
        elseif (!preg_match('/^[0-9A-Za-z]{18}$/', $credit)) $missingMsg = '统一社会信用代码应为 18 位字母/数字，请核对后重新填写';
        $allowed = empty($hard) && $missingMsg === '';
        $message = '';
        if (!empty($hard)) {
            // 文案统一：「公司名称不一致：填报/确认 X ｜ 执照 Y」/「统一社会信用代码不一致…」
            $message = (string)$hard[0]['detail'];
            // 1.0.270：旧客户端（未带 credit_code/license_ocr）且公司名/代码与执照不符时，明确提示升级最新版
            if (!empty($legacyClient)) {
                $message .= '（检测到旧版小程序，请更新到最新版后重试）';
            }
        } elseif ($missingMsg !== '') {
            $message = $missingMsg;
        }
        return [
            'allowed' => $allowed,
            'message' => $message,
            'hard_fail' => $hard,
            'consistency' => $eval['consistency'],
            'ocr_ok' => $eval['ocr_ok'],
            'license_ocr' => $eval['license_ocr'],
            'company_name' => $company,
            'credit_code' => $credit,
            'credit_auto_filled' => $creditAutoFilled,
            'legacy_client' => $legacyClient,
        ];
    }

    /**
     * 通过闸门（admin approve / batchApprove 调用）。
     * opts: license_checked(bool 人工已核对), is_super(bool 超管), now(int)
     * @return array{allowed:bool,code:string,message:string,hard_fail:array,consistency:array,ocr_ok:bool,license_checked:bool,hard_override:bool,license_ocr:?array}
     */
    public function gateApprove(array $detail, array $opts = []): array
    {
        $licenseChecked = !empty($opts['license_checked']);
        $isSuper = !empty($opts['is_super']);
        // 已开通（幂等重试）不拦：不重复开通、不改变既有结果
        if ((int)($detail['mer_id'] ?? 0) > 0) {
            return [
                'allowed' => true, 'code' => 'already_opened', 'message' => '该申请已开通商户（幂等）',
                'hard_fail' => [], 'consistency' => [], 'ocr_ok' => true, 'license_checked' => true,
                'hard_override' => false, 'license_ocr' => null, 'skipped_ocr' => true,
            ];
        }
        $eval = $this->evaluate($detail, $opts);
        $hardFail = $eval['hard_fail'];
        $overrideEnabled = $this->config(self::OVERRIDE_CONFIG_KEY) === '1';

        if (!empty($hardFail)) {
            if ($overrideEnabled && $isSuper) {
                return [
                    'allowed' => true, 'code' => 'hard_override',
                    'message' => '超管强制通过（msd_review_hard_override=1）：' . $hardFail[0]['title'] . ' — ' . $hardFail[0]['detail'],
                    'hard_fail' => $hardFail, 'consistency' => $eval['consistency'], 'ocr_ok' => $eval['ocr_ok'],
                    'license_checked' => $licenseChecked, 'hard_override' => true, 'license_ocr' => null,
                ];
            }
            return [
                'allowed' => false, 'code' => 'license_hard_fail',
                'message' => '无法通过：' . $hardFail[0]['title'] . '（' . $hardFail[0]['detail'] . '）；请退回补件或驳回',
                'hard_fail' => $hardFail, 'consistency' => $eval['consistency'], 'ocr_ok' => $eval['ocr_ok'],
                'license_checked' => $licenseChecked, 'hard_override' => false, 'license_ocr' => null,
            ];
        }
        if (!$eval['ocr_ok'] && !$licenseChecked) {
            return [
                'allowed' => false, 'code' => 'license_unchecked',
                'message' => '无法通过：营业执照 OCR 未核对（' . ($eval['license_ocr']['error'] ?: '识别失败/未配置') . '）；请人工看图核对执照后勾选「已人工核对执照」再通过（license_checked=1）',
                'hard_fail' => [], 'consistency' => $eval['consistency'], 'ocr_ok' => false,
                'license_checked' => false, 'hard_override' => false, 'license_ocr' => null,
            ];
        }
        // 公司名称/信用代码必填：空值不允许通过（AI 清单为 missing/high；避免"未填也放行"）
        if ((string)($eval['company_name'] ?? '') === '' || (string)($eval['credit_code'] ?? '') === '') {
            $miss = (string)($eval['company_name'] ?? '') === '' ? '公司名称' : '统一社会信用代码';
            return [
                'allowed' => false, 'code' => 'license_incomplete',
                'message' => '无法通过：' . $miss . '未填写（必填），请退回补件/编辑资料后再通过',
                'hard_fail' => [], 'consistency' => $eval['consistency'], 'ocr_ok' => $eval['ocr_ok'],
                'license_checked' => $licenseChecked, 'hard_override' => false, 'license_ocr' => null,
            ];
        }
        return [
            'allowed' => true, 'code' => $eval['ocr_ok'] ? 'ok' : 'license_checked',
            'message' => $eval['ocr_ok'] ? '' : 'OCR 未核对，已由人工确认执照（license_checked=1）',
            'hard_fail' => [], 'consistency' => $eval['consistency'], 'ocr_ok' => $eval['ocr_ok'],
            'license_checked' => $licenseChecked || $eval['ocr_ok'], 'hard_override' => false, 'license_ocr' => null,
        ];
    }

    /** 供 oplog/审计的闸门摘要（不含 OCR 原文/法人/地址；company names 在 detail 中） */
    public static function gateSummary(array $gate): array
    {
        $hf = [];
        foreach ((array)($gate['hard_fail'] ?? []) as $h) {
            $hf[] = ['code' => (string)($h['code'] ?? ''), 'title' => (string)($h['title'] ?? ''), 'detail' => (string)($h['detail'] ?? '')];
        }
        $cons = [];
        foreach ((array)($gate['consistency'] ?? []) as $c) {
            $cons[] = ['key' => (string)($c['key'] ?? ''), 'match' => $c['match'] ?? null, 'severity' => (string)($c['severity'] ?? '')];
        }
        return [
            'allowed' => (bool)($gate['allowed'] ?? false),
            'code' => (string)($gate['code'] ?? ''),
            'message' => (string)($gate['message'] ?? ''),
            'ocr_ok' => (bool)($gate['ocr_ok'] ?? false),
            'license_checked' => (bool)($gate['license_checked'] ?? false),
            'hard_override' => (bool)($gate['hard_override'] ?? false),
            'hard_fail' => $hf,
            'consistency' => $cons,
        ];
    }

    // ================================================================ OCR / 缓存

    /**
     * @return array 规范化 OCR 行（ok/name/.../error/checked_at/source/image_hash）
     */
    private function recognize(string $licenseUrl, string $imageHash, int $now, bool &$cached): array
    {
        $base = [
            'ok' => false, 'name' => '', 'credit_code' => '', 'legal_person' => '', 'address' => '',
            'business' => '', 'type' => '', 'period' => '', 'checked_at' => date('Y-m-d H:i:s', $now),
            'source' => self::SOURCE, 'image_hash' => $imageHash, 'error' => '',
        ];
        if ($licenseUrl === '') {
            $base['error'] = '未上传营业执照图片';
            return $base;
        }
        $cacheKey = self::OCR_CACHE_PREFIX . md5($licenseUrl);
        $cachedRow = $this->cacheGetValue($cacheKey);
        if (is_array($cachedRow) && trim((string)($cachedRow['name'] ?? '')) !== '') {
            $cached = true;
            return $this->normalizeOcrRow($cachedRow, $imageHash, $now);
        }
        try {
            if ($this->ocr !== null) {
                $raw = ($this->ocr)($licenseUrl);
            } else {
                $raw = app()->make(TencentOcrService::class)->recognizeLicense($licenseUrl);
            }
            if (!is_array($raw)) throw new \RuntimeException('OCR 返回格式异常');
            $row = $this->normalizeOcrRow($raw, $imageHash, $now);
            if ($row['ok']) $this->cacheSetValue($cacheKey, $row, self::OCR_CACHE_TTL);
            return $row;
        } catch (\Throwable $e) {
            $base['error'] = self::safeError($e->getMessage());
            return $base;
        }
    }

    private function normalizeOcrRow(array $raw, string $imageHash, int $now): array
    {
        $name = trim((string)($raw['name'] ?? ''));
        return [
            'ok' => $name !== '',
            'name' => $name,
            'credit_code' => trim((string)($raw['credit_code'] ?? '')),
            'legal_person' => trim((string)($raw['legal_person'] ?? '')),
            'address' => trim((string)($raw['address'] ?? '')),
            'business' => trim((string)($raw['business'] ?? '')),
            'type' => trim((string)($raw['type'] ?? '')),
            'period' => trim((string)($raw['period'] ?? '')),
            'checked_at' => (string)($raw['checked_at'] ?? date('Y-m-d H:i:s', $now)),
            'source' => self::SOURCE,
            'image_hash' => $imageHash,
            'error' => $name === '' ? 'OCR 未识别到执照名称' : '',
        ];
    }

    private function cacheGetValue(string $key)
    {
        try {
            if ($this->cacheGet !== null) return ($this->cacheGet)($key, null);
            $v = Cache::get($key);
            return $v === null ? null : $v;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function cacheSetValue(string $key, array $value, int $ttl): void
    {
        try {
            if ($this->cacheSet !== null) { ($this->cacheSet)($key, $value, $ttl); return; }
            Cache::set($key, $value, $ttl);
        } catch (\Throwable $e) {
        }
    }

    private function config(string $key): string
    {
        try {
            if ($this->configGet !== null) return trim((string)($this->configGet)($key));
            if (function_exists('systemConfigNoCache')) return trim((string)systemConfigNoCache($key));
        } catch (\Throwable $e) {
        }
        return '';
    }

    private function now(): int
    {
        try {
            if ($this->clock !== null) return (int)($this->clock)();
        } catch (\Throwable $e) {
        }
        return time();
    }

    private static function safeError(string $msg): string
    {
        $msg = trim($msg);
        if ($msg === '') return 'OCR 识别失败';
        return mb_substr(preg_replace('/\s+/u', ' ', $msg), 0, 120);
    }

    // ================================================================ 比较 / 解析（纯函数，可单测）

    /** 公司名归一化（与 JoinRuleService::normalizeCompanyName 等价） */
    public static function normalizeName(string $name): string
    {
        $s = trim($name);
        if ($s === '') return '';
        if (function_exists('mb_convert_kana')) $s = mb_convert_kana($s, 'as', 'UTF-8');
        $s = str_replace(['（', '）', '〔', '〕', '【', '】'], ['(', ')', '(', ')', '[', ']'], $s);
        $s = preg_replace('/[\s\x{3000}]+/u', '', $s);
        return mb_strtolower((string)$s);
    }

    /** @return array{match:?bool,type:string} */
    public static function compareNames(string $declared, string $extracted): array
    {
        $a = self::normalizeName($declared);
        $b = self::normalizeName($extracted);
        // FUNC-01（2026-12-15）：公司名称必须与执照 OCR **归一化后严格相等**；简称/全称包含仅作提示（similar），
        // 不再视为 match、不绕过 hard_fail（W2 前端与 join-edit 均严格归一化相等）。
        if ($a === '' || $b === '') return ['match' => null, 'type' => 'unknown', 'similar' => false];
        if ($a === $b) return ['match' => true, 'type' => 'exact', 'similar' => false];
        $similar = mb_strpos($b, $a) !== false || mb_strpos($a, $b) !== false;
        return ['match' => false, 'type' => $similar ? 'contains' : 'mismatch', 'similar' => $similar];
    }

    public static function maskName(string $name): string
    {
        $name = trim($name);
        if ($name === '') return '';
        $len = mb_strlen($name);
        if ($len <= 1) return '*';
        return mb_substr($name, 0, 1) . str_repeat('*', min(3, $len - 1));
    }

    private static function samePerson(string $a, string $b): bool
    {
        $na = preg_replace('/\s+/u', '', $a);
        $nb = preg_replace('/\s+/u', '', $b);
        $na = mb_strtolower((string)$na);
        $nb = mb_strtolower((string)$nb);
        return $na !== '' && $nb !== '' && ($na === $nb || mb_strpos($na, $nb) !== false || mb_strpos($nb, $na) !== false);
    }

    /**
     * 2026-12-22 Linf：「个体户」判定（收款户名规则的唯一开关）。
     *
     * 权威口径 = 主体类型枚举 subject_type（SUBJECT_TYPE_INDIVIDUAL，见 MerchantApplymentsRepository 常量）；
     * mer_type 含「个体/个人/individual」作为兜底（早期表单没有 subject_type，只填了中文类型）。
     *
     * 之所以做成可变参：不同调用方拿到的数组形状不一样
     * （申请详情是 detail['subject_info']['subject_type']，预审是 profile['mer_type']），
     * 与其让每个调用方各自拼一份，不如这里统一扫。
     */
    public static function isIndividualSubject(array ...$bags): bool
    {
        foreach ($bags as $bag) {
            if (!is_array($bag)) continue;
            if (self::subjectTypeIsIndividual((string)($bag['subject_type'] ?? ''))) {
                return true;
            }
            if (isset($bag['subject_info']) && is_array($bag['subject_info'])
                && self::subjectTypeIsIndividual((string)($bag['subject_info']['subject_type'] ?? ''))) {
                return true;
            }
            foreach (['mer_type', 'mer_type_normalized'] as $k) {
                $v = trim((string)($bag[$k] ?? ''));
                if ($v === '') continue;
                if (mb_strpos($v, '个体') !== false || mb_strpos($v, '个人') !== false) return true;
                if (stripos($v, 'individual') !== false) return true;
            }
        }
        return false;
    }

    private static function subjectTypeIsIndividual(string $type): bool
    {
        $t = strtoupper(trim($type));
        return $t !== '' && strpos($t, 'INDIVIDUAL') !== false;
    }

    public static function normalizeMerType(string $type): string
    {
        $type = trim($type);
        $map = ['生产商/工厂' => '品牌方/工厂', '品牌商' => '品牌方'];
        return $map[$type] ?? $type;
    }

    /** 城市 ↔ 住所比较：声明的省/市/区 token 是否出现在 OCR 住所中 */
    public static function compareCity(string $city, string $address): array
    {
        $cityNorm = preg_replace('/[\s,，\/]+/u', '', $city);
        $addrNorm = preg_replace('/[\s,，\/]+/u', '', $address);
        $tokens = [];
        if (preg_match_all('/([\x{4e00}-\x{9fa5}]{2,10}?(?:省|自治区|市|区|县|州|盟|旗))/u', $city, $m)) {
            foreach ($m[1] as $t) $tokens[] = $t;
        }
        foreach (preg_split('/[\s,，\/]+/u', $city) as $t) {
            $t = trim((string)$t);
            if (mb_strlen($t) >= 2) $tokens[] = $t;
        }
        $tokens = array_values(array_unique($tokens));
        $hit = [];
        foreach ($tokens as $t) {
            if ($t !== '' && mb_strpos($addrNorm, $t) !== false) $hit[] = $t;
        }
        // 住所中提取城市/区摘要（不返回完整地址）
        $addrTokens = [];
        if (preg_match_all('/([\x{4e00}-\x{9fa5}]{2,10}?(?:省|自治区|市|区|县))/u', $address, $mm)) {
            $addrTokens = array_values(array_unique($mm[1]));
        }
        $extracted = implode('', array_slice($addrTokens ?: [$addrNorm === '' ? '' : mb_substr($addrNorm, 0, 12)], 0, 4));
        if ($tokens && $hit) return ['match' => true, 'extracted' => $extracted, 'matched' => $hit];
        if ($addrNorm === '' || !$tokens) return ['match' => null, 'extracted' => $extracted, 'matched' => []];
        // 兜底：声明城市字符串整体出现在住所，或住所城市出现在声明城市
        if (mb_strpos($addrNorm, $cityNorm) !== false || ($extracted !== '' && mb_strpos($cityNorm, mb_substr($extracted, 0, 4)) !== false)) {
            return ['match' => true, 'extracted' => $extracted, 'matched' => []];
        }
        return ['match' => false, 'extracted' => $extracted, 'matched' => []];
    }

    public static function isFoodCategory(string $category): bool
    {
        return (bool)preg_match('/(食品|冻品|冻货|生鲜|肉类|肉制品|水产|海鲜|蔬果|水果|蔬菜|乳制品|禽蛋|蛋品|粮油|调味|预制菜|速冻|雪糕|冰淇淋|饮料|酒类)/u', $category);
    }

    /**
     * 解析营业期限：返回 ['status'=>'ok'|'expiring'|'expired'|'unknown','end'=>'Y-m-d','days'=>?int]
     * 支持：2020年01月01日至2030年01月01日 / 2020-01-01至2030-01-01 / 长期 / 永久 / 无固定期限。
     */
    public static function parsePeriod(string $period, ?int $now = null): array
    {
        $now = $now ?? time();
        $p = trim($period);
        $out = ['status' => 'unknown', 'end' => '', 'days' => null];
        if ($p === '') return $out;
        if (preg_match('/(长期|永久|无固定期限|长期有效)/u', $p)) {
            return ['status' => 'ok', 'end' => '', 'days' => null];
        }
        $dates = [];
        if (preg_match_all('/(\d{4})\s*[年\-\/.]\s*(\d{1,2})\s*[月\-\/.]\s*(\d{1,2})\s*日?/u', $p, $m, PREG_SET_ORDER)) {
            foreach ($m as $g) {
                $y = (int)$g[1]; $mo = (int)$g[2]; $d = (int)$g[3];
                if ($y < 1900 || $y > 2200 || !checkdate($mo, $d, $y)) continue;
                $dates[] = sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }
        }
        if (!$dates) return $out;
        $end = count($dates) >= 2 ? end($dates) : (preg_match('/至|到|~|—|-/u', $p) ? $dates[0] : '');
        if ($end === '') return $out;
        $endTs = strtotime($end . ' 23:59:59');
        if ($endTs === false) return $out;
        $days = (int)floor(($endTs - $now) / 86400);
        $out['end'] = $end;
        $out['days'] = $days;
        if ($endTs < $now) $out['status'] = 'expired';
        elseif ($days <= self::EXPIRING_DAYS) $out['status'] = 'expiring';
        else $out['status'] = 'ok';
        return $out;
    }
}
