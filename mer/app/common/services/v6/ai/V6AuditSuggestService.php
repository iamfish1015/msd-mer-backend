<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核 AI 建议（编排层：真实字段 → 脱敏 → 规则 → 已审模板 → qwen → 组装）
// +----------------------------------------------------------------------
// | 数据真源（全部为真实库字段，不编造）：
// |   商品主档/SKU/档位价/图集/合规字段/缺失项/风险标签
// |     = app\common\services\v6\V6ProductService::auditDetail($productId)（已上线，唯一口径）
// |   版本缓存因子
// |     = eb_meishida_product_ext.update_time / submit_time + SKU 数 + 图数 + 售价 + 成本状态
// |
// | 职责边界（铁律）：
// |   · 缺项 missing[]、风险 risks[]、话术 scripts[] 一律由「规则 + 已审模板库」产出，
// |     来自商品真实字段，AI 挂了也照样给（不给就是不给，不拿模型结果兜底、也不编造）；
// |   · verdict/confidence/summary/风险口语解释 只来自 qwen；模型不可用 → 这些字段为 null，
// |     degraded 带 ai.unavailable，禁止用规则结果冒充"AI 结论"；
// |   · 话术只允许已审模板库 AiAssistTemplates（T10/T11/T12）+ 模板变量；
// |     模型只可"润色"，且润色稿必须过模板库同款禁用词扫描与数字白名单，否则回落模板原文；
// |   · 本类不写任何业务表、不改审核状态、不提交审核动作（只读 + 写 AI 审计由网关完成）。
// |
// | 脱敏（复用 V6Pii / V6Support 既有口径）：
// |   手机号 138****1234；姓名只留姓；地址到区/县 + ****；自由文本内嵌证件/银行卡/邮箱按 V6Pii::text。
// |   商户名、联系人、成本金额、红线价/最低批发价/毛利额 一律不出站（facts 白名单）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\ai;

use app\common\services\meishida\AiAssistTemplates;
use app\common\services\v6\V6Pii;
use app\common\services\v6\V6ProductService;
use app\common\services\v6\V6Support;
use think\facade\Db;

class V6AuditSuggestService
{
    /** 风险码 → [中文标签, 一句解释]；码值与 V6ProductService::riskTags() 严格同源 */
    const RISK_TEXT = [
        'missing_cost' => ['缺成本价', '成本价未录，毛利无法核算，需先补录成本再判定价格风险'],
        'negotiable' => ['议价商品', '商家开启了议价，售价不固定，需确认议价区间是否合理'],
        'missing_cert' => ['缺合规字段', '合规字段存在缺项（资质/标签类），需补齐后再审'],
        'quality_unrated' => ['质量分未体检', '质量分尚未生成，页面分数为空不代表 0 分'],
        'quality_low' => ['质量分偏低', '质量分低于 60，需重点核对标题/主图/详情完整度'],
        'price_not_set' => ['价格风险未配置', '价格红线相关配置缺失，无法自动判定价格风险'],
        'price_below_line' => ['低于红线价', '售价低于平台红线价，需重点核对是否亏本或异常低价'],
        'audit_timeout' => ['审核超时', '已等待超过 24 小时，属超时件，建议优先处理'],
    ];

    /** 必填合规字段 2 项（与 V6ProductService::COMPLIANCE_FIELDS 中 required=true 一致：保质期/储存温度） */
    const REQUIRED_FIELDS = ['shelf_life', 'storage_temp'];

    /** 选填合规字段（仅作参考回传给 AI，不参与「缺项」判定，措辞中性：未填（选填）） */
    const OPTIONAL_FIELDS = ['packaging_image', 'exec_standard', 'producer', 'license_no', 'variety', 'brand_name'];

    /** 话术模板：结论倾向 → 模板 id（T10 通过 / T11 缺项整改 / T12 图文价格问题） */
    const SCRIPT_BY_VERDICT = [
        'pass_likely' => 'T10',
        'need_fix' => 'T11',
        'reject_suggest' => 'T12',
    ];

    const SCRIPT_ORDER = ['T10', 'T11', 'T12'];

    /** @var V6ProductService */
    private $productSvc;
    /** @var V6AiGateway|null */
    private $aiGateway;

    public function __construct(?V6ProductService $productSvc = null, ?V6AiGateway $aiGateway = null)
    {
        $this->productSvc = $productSvc ?: app()->make(V6ProductService::class);
        $this->aiGateway = $aiGateway;
    }

    /**
     * @param int $productId
     * @param array $ctx 平台操作人上下文：admin_id / admin_account / role
     * @return array
     */
    public function suggest(int $productId, array $ctx = []): array
    {
        $detailRes = $this->productSvc->auditDetail($productId);
        if (!empty($detailRes['not_found'])) {
            return ['not_found' => true, 'product_id' => $productId];
        }
        $detail = (array)$detailRes['data'];
        $factsDegraded = array_values(array_unique((array)($detail['degraded'] ?? [])));

        // ---------- 1) 版本因子（缓存键的一部分：product_id + 版本 → 1 小时内复用）
        $version = $this->versionOf($productId, $detail);

        // ---------- 2) 规则体检（缺项 / 风险，全部来自真实字段）
        $missing = $this->buildMissing($detail);
        $risks = $this->buildRisks($detail);
        $ruleSummary = $this->ruleSummary($detail, $missing, $risks);

        // ---------- 3) 商品事实（白名单 + 脱敏；不含商户名/联系人/成本金额/毛利）
        $facts = $this->buildFacts($detail, $factsDegraded);

        // ---------- 4) 已审话术模板（T10/T11/T12）渲染出 3 条候选
        $scripts = $this->buildScripts($detail, $missing, $risks, null);

        // ---------- 5) 调 AI（开关/预算/缓存/超时/审计都在网关内）
        $gateway = $this->gateway();
        $input = [
            'product_id' => $productId,
            'version' => $version,
            'facts' => $facts,
            'rule' => [
                'summary' => $ruleSummary,
                'missing' => array_map(static function ($m) {
                    return ['label' => $m['label'], 'detail' => $m['detail']];
                }, $missing),
                'risks' => array_map(static function ($r) {
                    return ['label' => $r['label'], 'explain' => $r['explain']];
                }, $risks),
            ],
            'scripts' => array_map(static function ($s) {
                return ['template_id' => $s['template_id'], 'when' => $s['when'], 'text' => $s['text']];
            }, $scripts),
        ];
        $envelope = $gateway->suggest($input, $this->gatewayCtx($ctx, $productId));
        $meta = (array)($envelope['meta'] ?? []);

        // ---------- 6) 组装：AI 只补 verdict/confidence/summary/风险解释/话术润色
        $aiData = (!empty($envelope['ok']) && is_array($envelope['data'])) ? $envelope['data'] : null;
        $degraded = [];
        if ($aiData === null) {
            $degraded[] = V6AiGateway::degradeCode($envelope);
        }

        $verdict = $aiData !== null ? (string)($aiData['verdict'] ?? '') : '';
        $confidence = $aiData !== null && isset($aiData['confidence']) ? (float)$aiData['confidence'] : null;
        $summary = $aiData !== null ? (string)($aiData['summary'] ?? '') : null;

        // 风险口语解释（AI 补充，只挂在"解释"上，不改风险码/标签）
        if ($aiData !== null && !empty($aiData['risk_notes']) && is_array($aiData['risk_notes'])) {
            $notes = array_values(array_filter(array_map('strval', $aiData['risk_notes'])));
            foreach ($risks as $i => $r) {
                if (!isset($notes[$i])) break;
                $risks[$i]['ai_note'] = $notes[$i];
            }
            // 规则风险条目少于 AI 补充时，多出的解释单独挂到最后一条（不新增风险码）
            if (count($notes) > count($risks) && $risks) {
                $last = count($risks) - 1;
                $extra = array_slice($notes, count($risks));
                $risks[$last]['ai_note'] = trim((string)($risks[$last]['ai_note'] ?? '') . '；' . implode('；', $extra));
            }
        }

        // 话术：按最终倾向重排 + 套 AI 润色（不通过校验则保留模板原文）
        $scripts = $this->buildScripts($detail, $missing, $risks, $verdict);
        if ($aiData !== null && !empty($aiData['script_polish']) && is_array($aiData['script_polish'])) {
            $scripts = $this->applyPolish($scripts, $aiData['script_polish']);
        }

        $degradedText = $this->degradeText($degraded);

        return [
            'product_id' => $productId,
            'version' => $version,
            'verdict' => $verdict !== '' ? $verdict : null,
            'verdict_text' => $verdict !== '' ? (V6AuditSuggestHandler::VERDICT_TEXT[$verdict] ?? null) : null,
            'confidence' => $confidence,
            'summary' => $summary !== null && $summary !== '' ? $summary : null,
            'missing' => $missing,
            'risks' => $risks,
            'scripts' => $scripts,
            'cost_cny' => (float)($meta['cost_cny'] ?? 0.0),
            'latency_ms' => (int)($meta['latency_ms'] ?? 0),
            'cached' => !empty($meta['cached']),
            'degraded' => array_values(array_unique($degraded)),
            'degraded_text' => $degradedText,
            'facts_degraded' => $factsDegraded,
            'ai' => [
                'enabled' => $gateway->switchOn(),
                'status' => (string)($meta['status'] ?? ''),
                'provider' => (string)($meta['provider'] ?? ''),
                'model' => (string)($meta['model'] ?? ''),
                'prompt_version' => (string)($meta['prompt_version'] ?? V6AiGateway::PROMPT_VERSION),
                'template_version' => AiAssistTemplates::VERSION,
                'trace_id' => (string)($meta['trace_id'] ?? ''),
                'tokens_in' => (int)($meta['tokens_in'] ?? 0),
                'tokens_out' => (int)($meta['tokens_out'] ?? 0),
                'verdict_raw' => $aiData !== null ? (string)($aiData['verdict_raw'] ?? '') : '',
                'verdict_adjusted' => $aiData !== null ? !empty($aiData['verdict_adjusted']) : false,
            ],
            'caliber' => [
                'source' => '缺项/风险/话术来自规则与已审模板库（真实商品字段）；结论倾向/摘要来自 AI 建议，仅供参考',
                'decision' => 'AI 只给建议，不写入审核状态、不自动通过或驳回',
                'cache' => 'product_id + 商品版本（更新时间/SKU/图数/价格）哈希，缓存 1 小时',
                'pii' => '手机号 138****1234 / 姓名只留姓 / 地址到区县 + ****；商户名、联系人、成本金额不出站',
            ],
        ];
    }

    /** 运维只读：开关/预算/版本快照（不调模型） */
    public function state(): array
    {
        return $this->gateway()->state();
    }

    private function gateway(): V6AiGateway
    {
        if ($this->aiGateway === null) {
            $this->aiGateway = new V6AiGateway();
        }
        return $this->aiGateway;
    }

    private function gatewayCtx(array $ctx, int $productId): array
    {
        $adminId = (int)($ctx['admin_id'] ?? 0);
        return [
            'subject_type' => 'admin',
            'subject_id' => $adminId > 0 ? (string)$adminId : '0',
            'role' => (string)($ctx['role'] ?? 'platform_admin'),
            'principal_key' => 'admin:' . $adminId,
            'principal_account' => (string)($ctx['admin_account'] ?? ''),
            'biz_type' => 'product',
            'biz_id' => $productId,
            'request_id' => (string)($ctx['request_id'] ?? ''),
        ];
    }

    // ================================================================ 版本因子

    private function versionOf(int $productId, array $detail): string
    {
        $rows = [];
        try {
            $rows = Db::name('meishida_product_ext')->where('product_id', $productId)
                ->field('update_time,submit_time,audit_status')->find();
        } catch (\Throwable $e) {
        }
        return implode('|', [
            (string)($rows['update_time'] ?? ''),
            (string)($rows['submit_time'] ?? ''),
            (string)($rows['audit_status'] ?? ''),
            (string)count((array)($detail['sku_list'] ?? [])),
            (string)count((array)($detail['images'] ?? [])),
            (string)($detail['price'] ?? ''),
            (string)($detail['cost_state'] ?? ''),
        ]);
    }

    // ================================================================ 缺项（真实字段）

    private function buildMissing(array $detail): array
    {
        $out = [];
        foreach ((array)($detail['missing'] ?? []) as $m) {
            if (!is_array($m)) continue;
            $field = (string)($m['field'] ?? '');
            $out[] = [
                'code' => $field !== '' ? $field : 'compliance',
                'type' => 'compliance',
                'label' => (string)($m['label'] ?? '合规字段'),
                'detail' => (string)($m['missing'] ?? '未填写'),
                'fix' => (string)($m['fix'] ?? ''),
                'impact' => (string)($m['impact'] ?? ''),
            ];
        }
        // 成本
        if ((string)($detail['cost_state'] ?? '') === 'missing') {
            $out[] = [
                'code' => 'cost',
                'type' => 'cost',
                'label' => '成本价',
                'detail' => '成本价待补录',
                'fix' => '在商品管理补录成本价（采购/供货成本）',
                'impact' => '毛利无法核算、价格风险无法判定',
            ];
        }
        // 主图
        if (empty($detail['images'])) {
            $out[] = [
                'code' => 'main_image',
                'type' => 'image',
                'label' => '商品主图',
                'detail' => '没上传商品主图',
                'fix' => '上传 1 张清晰实物主图（建议再补 2～3 张实拍，选填）',
                'impact' => '买家看不到实物、审核无法核验',
            ];
        }
        // SKU
        if (empty($detail['sku_list'])) {
            $out[] = [
                'code' => 'sku',
                'type' => 'sku',
                'label' => '规格/SKU',
                'detail' => '没有可售规格',
                'fix' => '补齐规格（如 1kg/包、5 包/件）与各规格库存',
                'impact' => '买家无法下单、档位价无法生效',
            ];
        }
        return $out;
    }

    /** 风险标签（码值与 V6ProductService::riskTags 同源）+ 中文解释 */
    private function buildRisks(array $detail): array
    {
        $out = [];
        foreach ((array)($detail['risk'] ?? []) as $code) {
            $code = (string)$code;
            $meta = self::RISK_TEXT[$code] ?? [$code, ''];
            $out[] = [
                'code' => $code,
                'label' => $meta[0],
                'explain' => $meta[1],
            ];
        }
        return $out;
    }

    private function ruleSummary(array $detail, array $missing, array $risks): string
    {
        $parts = [];
        $parts[] = $missing
            ? '缺项 ' . count($missing) . ' 项（' . implode('、', array_slice(array_map(static function ($m) {
                return $m['label'];
            }, $missing), 0, 4)) . (count($missing) > 4 ? ' 等' : '') . '）'
            : '必填项齐全';
        if ($risks) {
            $parts[] = '风险标签 ' . count($risks) . ' 个（' . implode('、', array_slice(array_map(static function ($r) {
                return $r['label'];
            }, $risks), 0, 4)) . (count($risks) > 4 ? ' 等' : '') . '）';
        }
        $q = $detail['quality_score'] ?? null;
        $parts[] = $q === null ? '质量分未体检' : ('质量分 ' . (int)$q);
        return implode('；', $parts);
    }

    // ================================================================ 事实（白名单 + 脱敏）

    private function buildFacts(array $detail, array $degraded): array
    {
        $compliance = (array)($detail['compliance'] ?? []);
        $required = [];
        $aux = [];
        foreach (self::REQUIRED_FIELDS as $f) {
            $label = (string)($compliance[$f]['label'] ?? $f);
            $required[$label] = !empty($compliance[$f]['filled']) ? '已填' : '未填';
        }
        foreach (self::OPTIONAL_FIELDS as $f) {
            $label = (string)($compliance[$f]['label'] ?? $f);
            $aux[$label . '（选填）'] = $this->maskFieldValue($compliance[$f]['value'] ?? null);
        }
        foreach (['origin' => '产地', 'net_content' => '净含量', 'box_spec' => '箱规', 'glaze_rate' => '包冰率'] as $f => $label) {
            $aux[$label] = $this->maskFieldValue($compliance[$f]['value'] ?? null);
        }

        $waitHours = null;
        $createTs = strtotime((string)($detail['create_time'] ?? ''));
        if ($createTs) {
            $waitHours = round(max(0, time() - $createTs) / 3600, 1);
        }

        $facts = [
            '商品名称' => $this->maskFieldValue($detail['store_name'] ?? null, 40),
            '所属分类' => (string)($detail['cate_name'] ?? ''),
            '计价单位' => (string)($detail['unit_name'] ?? ''),
            '售价（元）' => $detail['price'] ?? null,
            '库存（件）' => $detail['stock'] ?? null,
            '是否议价' => !empty($detail['is_price_negotiable']) ? '是（商家可改价）' : '否',
            '商品条码' => !empty($detail['bar_code']) ? '已填' : '未填',
            '商品图张数' => count((array)($detail['images'] ?? [])),
            '可售规格数' => count((array)($detail['sku_list'] ?? [])),
            '商品简介字数' => mb_strlen(trim((string)($detail['store_info'] ?? '')), 'UTF-8'),
            '已等待（小时）' => $waitHours,
            '质量分' => $detail['quality_score'] === null ? '未体检' : (int)$detail['quality_score'],
            '成本价情况' => (string)($detail['cost_state'] ?? '') === 'missing' ? '待补录' : '已填',
            '必填合规字段' => $required,
            '辅助字段' => $aux,
            '能力边界' => '未识别图片内容；未读取证照原件与包装标签实拍；仅依据上述业务文本与规则体检结果；AI 不引用法规、不替审核员做决定',
        ];
        if ($degraded) {
            $facts['数据不完整提示'] = '部分明细读取失败：' . implode('、', $degraded);
        }
        return $facts;
    }

    /**
     * 字段值脱敏：
     *   1) 内嵌手机号/证件/银行卡/邮箱 → V6Pii::text（138****1234 口径）
     *   2) 疑似人名（2～4 个汉字且非企业/机构名）→ 只留姓（V6Pii::name）
     *   3) 地址类（含路/街/号/栋/村/镇/园区等门牌级信息）→ V6Pii::address（保留到区/县 + ****）
     *   4) 纯地区（省+市，无门牌）按原样保留（商品产地不是个人地址）
     *   5) 空值 → null（不用 0/空串兜底）
     */
    private function maskFieldValue($value, int $max = 60)
    {
        if ($value === null) return null;
        $s = trim((string)$value);
        if ($s === '') return null;
        $s = (string)V6Pii::text($s, $max);
        if ($s === '') return null;
        if ($this->looksLikeAddress($s)) {
            return (string)V6Pii::address($s);
        }
        if ($this->looksLikePersonName($s)) {
            $s = (string)V6Pii::name($s);
        }
        return $s;
    }

    /** 含门牌级信息（路/街/巷/号/栋/楼/室/村/镇/乡/园区）→ 按地址处理 */
    private function looksLikeAddress(string $s): bool
    {
        if (mb_strlen($s, 'UTF-8') < 6) return false;
        return (bool)preg_match('/[路街巷号栋楼室村镇乡]|园区/u', $s);
    }

    /** 2～4 个汉字、且不含企业/机构常见后缀 → 按人名处理 */
    private function looksLikePersonName(string $s): bool
    {
        if (!preg_match('/^[\x{4e00}-\x{9fa5}]{2,4}$/u', $s)) return false;
        $orgSuffix = ['公司', '厂', '店', '合作社', '商行', '中心', '集团', '有限', '贸易', '食品', '商超', '超市', '农贸', '市场', '基地', '园区', '农场', '品牌', '无品牌'];
        foreach ($orgSuffix as $suffix) {
            if (mb_strpos($s, $suffix, 0, 'UTF-8') !== false) return false;
        }
        return true;
    }

    // ================================================================ 话术（已审模板库）

    private function buildScripts(array $detail, array $missing, array $risks, ?string $verdict): array
    {
        $vars = AiAssistTemplates::baseVars([
            '商品名' => $this->maskFieldValue($detail['store_name'] ?? null, 40) ?: '',
            '商品ID' => (string)(int)($detail['product_id'] ?? 0),
            '缺项' => implode('、', array_map(static function ($m) {
                return $m['label'];
            }, $missing)),
            '问题类型' => implode('、', array_map(static function ($r) {
                return $r['label'];
            }, $risks)),
            '期限' => AiAssistTemplates::DEFAULT_DEADLINE,
            '联系人' => AiAssistTemplates::DEFAULT_CONTACT,
        ]);

        $out = [];
        foreach (self::SCRIPT_ORDER as $tplId) {
            $when = array_search($tplId, self::SCRIPT_BY_VERDICT, true);
            $built = AiAssistTemplates::buildScript($tplId, $vars);
            $out[] = [
                'template_id' => $tplId,
                'title' => (string)($built['title'] ?? ''),
                'when' => $when !== false ? $when : '',
                'when_text' => $when !== false ? (V6AuditSuggestHandler::VERDICT_TEXT[$when] ?? '') : '',
                'text' => (string)($built['text'] ?? ''),
                'source' => 'template',
                'template_version' => (string)($built['template_version'] ?? AiAssistTemplates::VERSION),
                'scan_ok' => !empty($built['scan_ok']),
                'scan_fallback' => !empty($built['scan_fallback']),
                'recommended' => $verdict !== null && $when === $verdict,
            ];
        }
        // 推荐项排最前（前端按顺序展示，第一条就是当前倾向对应的话术）
        usort($out, static function ($a, $b) {
            if ($a['recommended'] === $b['recommended']) {
                return array_search($a['template_id'], self::SCRIPT_ORDER, true) <=> array_search($b['template_id'], self::SCRIPT_ORDER, true);
            }
            return $a['recommended'] ? -1 : 1;
        });
        return $out;
    }

    /**
     * AI 润色落地：只接受"纯措辞改动"。
     * 校验（任一不通过即保留模板原文）：
     *   a) 非空且不超过原模板长度 ×1.2；
     *   b) 过 AiAssistTemplates 禁用词扫描（承诺夸大/内部信息/敏感信息/定性不当/不当条款/导流营销）；
     *   c) 数字白名单：润色稿中的数字串必须全部出现在原模板里（禁止塞金额/期限/数量/标准号）。
     */
    private function applyPolish(array $scripts, array $polish): array
    {
        foreach ($scripts as $i => $s) {
            $id = (string)($s['template_id'] ?? '');
            $candidate = trim((string)($polish[$id] ?? ''));
            if ($candidate === '') continue;
            $original = (string)$s['text'];
            $reasons = [];
            if (mb_strlen($candidate, 'UTF-8') > (int)ceil(mb_strlen($original, 'UTF-8') * 1.2)) {
                $reasons[] = 'too_long';
            }
            if (!AiAssistTemplates::isSafe($candidate)) {
                $reasons[] = 'banned_words';
            }
            if (!$this->digitsSubset($candidate, $original)) {
                $reasons[] = 'new_numbers';
            }
            if ($reasons) {
                $scripts[$i]['polish_rejected'] = $reasons;
                continue;
            }
            $scripts[$i]['text'] = $candidate;
            $scripts[$i]['source'] = 'template+ai';
        }
        return $scripts;
    }

    /** 候选文本里的数字串是否全部出现在原文里（防止模型塞入新金额/数量/期限/标准号） */
    private function digitsSubset(string $candidate, string $original): bool
    {
        if (!preg_match_all('/\d+/u', $candidate, $m)) return true;
        foreach (array_unique($m[0]) as $num) {
            if (strpos($original, $num) === false) return false;
        }
        return true;
    }

    // ================================================================ 降级文案

    private function degradeText(array $degraded): string
    {
        if (!$degraded) return '';
        $map = [
            'ai.disabled' => 'AI 未启用（可在平台端开关里开启 AI 审核建议）',
            'ai.budget_exceeded' => '今日 AI 预算已达上限，明日恢复',
            'ai.rate_limited' => '操作过于频繁，请稍后再试',
            'ai.quota_exceeded' => '今日 AI 调用配额已用完，明日恢复',
            'ai.bad_input' => '商品数据不足以生成建议，请人工核对',
            'ai.blocked' => '当前账号不在 AI 建议可用范围内',
            'ai.unavailable' => 'AI 暂不可用，请稍后重试或按缺项清单人工处理',
        ];
        $out = [];
        foreach ($degraded as $code) {
            $out[] = $map[$code] ?? $map['ai.unavailable'];
        }
        return implode('；', array_values(array_unique($out)));
    }
}
