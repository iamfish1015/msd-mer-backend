<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 审核助手：对外话术模板库（12 条，运营主管审后入库版本 tpl-20261214-v1）
// | 边界：
// |   1) 对外话术 = 已审模板 + 变量；模型只能补白名单槽位 {缺项}/{驳回依据}；
// |      模型自由文本（personal_note）不注入对外模板，避免未经审内容外发。
// |   2) 渲染后做禁用词/PII/承诺/内部信息扫描；命中即回退纯模板并标记。
// |   3) 本类是纯函数（不读库、不调模型），可在 CLI 单测中直接实例化。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class AiAssistTemplates
{
    const VERSION = 'tpl-20261215-v2';

    const DEFAULT_DEADLINE = '3个工作日';
    const DEFAULT_CONTACT = '平台运营';
    const DEFAULT_ENTRY = '小程序「我的-入驻进度」';
    // T06 正文为「可通过{申诉路径}联系平台运营复核」，故申诉路径默认到入口为止，避免“联系平台运营复核”重复
    const DEFAULT_APPEAL = '小程序「我的-入驻进度」';
    const DEFAULT_STORE = '您的门店';
    const REJECT_PLACEHOLDER = '【请运营填写具体依据】';

    /** 三套对外话术长度上限（字） */
    const MAX_LEN = ['pass' => 300, 'return' => 500, 'reject' => 400];

    /**
     * 禁用词/敏感扫描规则（§4.5）
     * 说明：对外文本中「规则」仅指平台公开规则（如 T08「平台公开招商规则」），不列入禁用词。
     * 「绝对化」作为整改指引用词在 T12 出现，故使用否定前瞻避免误伤。
     */
    const BANNED_RULES = [
        '承诺夸大' => '/保证|包过|保过|必过|稳过|100%|百分百|一定(?:能|会|通过|过|可以)|绝对(?!化)|肯定(?:能|会|通过|可以)|马上|立刻|当天(?:通过|完成|处理|生效)|必然|放心|无条件|零风险/u',
        '内部信息' => '/人工智能|大模型|AI|模型|算法|置信度|内部(?:评分|规则|备注|信息)|风控|黑名单|毛利|分润|成本价|其他商户|规则编号|系统评分|预审|审核助手/u',
        '敏感信息' => '/1[3-9]\d{9}|(?<!\d)\d{17}[\dXx](?!\d)|(?<!\d)\d{16,19}(?!\d)|https?:\/\/|[\w.+-]+@[\w-]+\.[\w.]+|微信号/u',
        '定性不当' => '/欺诈|诈骗|造假|虚假|伪造|违法|犯罪|违规|恶意|拉黑|永久拒绝|永不/u',
        '不当条款' => '/最终解释权|概不负责|不予解释|威胁|歧视/u',
        '导流营销' => '/加我微信|私人微信|返现|回扣|站外链接|扫码加/u',
    ];

    /** 12 条模板全文（§5；T01–T09 入驻 P0，T10–T12 商品 P1 预留） */
    public static function definitions(): array
    {
        return [
            'T01' => [
                'id' => 'T01', 'scene' => 'join_apply', 'verdict' => 'pass', 'title' => '入驻通过',
                'body' => '您好，您提交的「{门店名}」入驻申请（编号 {申请编号}）已审核通过，商户已开通。请使用申请手机号登录商户端/小程序，首次登录后请及时修改密码并完善经营资料。后续平台运营会与您联系对接上架与培训事宜。如有疑问，请联系{联系人}。感谢配合！',
            ],
            'T02' => [
                'id' => 'T02', 'scene' => 'join_apply', 'verdict' => 'return', 'title' => '入驻补件 · 通用（缺项清单）',
                'body' => '您好，经审核，您提交的「{门店名}」入驻申请（编号 {申请编号}）暂需补充以下材料：{缺项}。请于{期限}内通过{补件入口}补充并重新提交，逾期未补将暂缓审核。如对补件要求有疑问，请联系{联系人}。感谢配合！',
            ],
            'T03' => [
                'id' => 'T03', 'scene' => 'join_apply', 'verdict' => 'return', 'title' => '入驻补件 · 证照缺失/更换（执照/身份证/食品许可/备案/SC）',
                'body' => '您好，经审核，您提交的「{门店名}」入驻申请（编号 {申请编号}）需补充或更换以下证照材料：{缺项}。请确保照片完整、清晰、在有效期内，且证件名称/姓名与申请主体信息一致；食品经营许可证、仅销售预包装食品备案、SC 生产许可证按实际经营类型提供其一即可。请于{期限}内通过{补件入口}重新上传，逾期未补将暂缓审核。如对证照要求有疑问，请联系{联系人}。感谢配合！',
            ],
            'T04' => [
                'id' => 'T04', 'scene' => 'join_apply', 'verdict' => 'return', 'title' => '入驻补件 · 信息不一致 / 类目不符',
                'body' => '您好，经核对，您提交的「{门店名}」入驻申请（编号 {申请编号}）需修改以下信息后重新提交：{缺项}。请确保店铺名称、营业执照名称、品牌信息与实际经营类目保持一致；品牌/授权经营请补充品牌授权材料；如经营类目与所选类目不符，请调整类目并说明实际经营范围。请于{期限}内通过{补件入口}修改并重新提交。如对要求有疑问，请联系{联系人}。感谢配合！',
            ],
            'T05' => [
                'id' => 'T05', 'scene' => 'join_apply', 'verdict' => 'return', 'title' => '入驻补件 · 图片/包装图/场地照片缺失或模糊',
                'body' => '您好，经审核，您提交的「{门店名}」入驻申请（编号 {申请编号}）需补充或重传以下图片材料：{缺项}。请提供清晰、完整、无遮挡的包装图/商品图/场地照片/证明文件，确保能看清主体名称、关键信息与拍摄环境；避免翻拍屏幕、过度压缩、拼接或截断。请于{期限}内通过{补件入口}重新上传，逾期未补将暂缓审核。如对拍摄要求有疑问，请联系{联系人}。感谢配合！',
            ],
            'T06' => [
                'id' => 'T06', 'scene' => 'join_apply', 'verdict' => 'reject', 'title' => '入驻驳回 · 材料/信息经复核暂无法通过（需主管确认）',
                'body' => '您好，经复核，您提交的「{门店名}」入驻申请（编号 {申请编号}）因{驳回依据}，本次暂无法通过审核。请在{期限}内核对并补充真实、完整的材料后重新提交；如对审核结果有异议，可通过{申诉路径}联系平台运营复核。感谢理解与配合。',
            ],
            'T07' => [
                'id' => 'T07', 'scene' => 'join_apply', 'verdict' => 'reject', 'title' => '入驻驳回 · 重复申请/已开通',
                'body' => '您好，经核对，您提交的「{门店名}」入驻申请（编号 {申请编号}）与已有商户/申请信息重复：{驳回依据}。为避免重复开通，本次暂无法通过。如您需要变更经营主体或新增门店，请联系{联系人}按指引补充材料后重新提交；如为误操作，可忽略本通知。感谢理解与配合。',
            ],
            'T08' => [
                'id' => 'T08', 'scene' => 'join_apply', 'verdict' => 'reject', 'title' => '入驻驳回 · 经营范围/品类暂不符合准入（需运营给清单/主管确认）',
                'body' => '您好，您申请的「{门店名}」经营范围包含{品类}，该品类/经营方式暂不符合平台当前准入要求（{驳回依据}），本次暂无法通过。如您调整经营范围后重新申请，可按{补件入口}重新提交；具体准入范围以平台公开招商规则为准，可联系{联系人}确认。感谢理解与配合。',
            ],
            'T09' => [
                'id' => 'T09', 'scene' => 'join_apply', 'verdict' => 'return', 'title' => '入驻超时补件提醒',
                'body' => '您好，您提交的「{门店名}」入驻申请（编号 {申请编号}）尚需补充：{缺项}。请于{期限}内通过{补件入口}完成补充并重新提交；逾期未补，申请将暂缓处理。如已完成补件请忽略本提醒。如有疑问，请联系{联系人}。感谢配合！',
            ],
            'T10' => [
                'id' => 'T10', 'scene' => 'product_audit', 'verdict' => 'pass', 'title' => '商品审核通过并上架',
                'body' => '您好，您提交的商品《{商品名}》（商品ID {商品ID}）已通过平台审核并上架，可在小程序「我的-商品管理」查看。请核对售价、库存与配送规则准确；后续如修改商品信息，可能触发重新审核。感谢配合！',
            ],
            'T11' => [
                'id' => 'T11', 'scene' => 'product_audit', 'verdict' => 'reject', 'title' => '商品驳回 · 合规字段缺失 + 整改指引',
                'body' => '您好，您提交的商品《{商品名}》（商品ID {商品ID}）暂未通过审核，需补充/修正：{缺项}。请对照包装实物逐项填写净含量、规格、产地、生产商、SC/生产许可证号、保质期与储存条件，并上传能看清上述信息的包装图；如为进口商品，请补充报关单/入境货物检验检疫证明。请于{期限}内在小程序「我的-商品管理」修改后重新提交审核。如有疑问，请联系{联系人}。感谢配合！',
            ],
            'T12' => [
                'id' => 'T12', 'scene' => 'product_audit', 'verdict' => 'reject', 'title' => '商品驳回 · 图文不符 / 类目错放 / 价格异常 + 整改指引',
                'body' => '您好，您提交的商品《{商品名}》（商品ID {商品ID}）存在以下问题：{问题类型}。请按实物与平台规则修改标题、主图、详情、类目与价格后重新提交；价格信息需真实、可核验，并与商品规格/市场水平相符；宣传文案请避免绝对化或无法验证的表述。请于{期限}内在小程序「我的-商品管理」修改后重新提交审核。如有疑问，请联系{联系人}。感谢配合！',
            ],
        ];
    }

    public static function get(string $id): ?array
    {
        $all = self::definitions();
        return $all[$id] ?? null;
    }

    public static function all(): array
    {
        return array_values(self::definitions());
    }

    public static function baseVars(array $override = []): array
    {
        $vars = [
            '门店名' => self::DEFAULT_STORE,
            '申请编号' => '',
            '缺项' => '',
            '期限' => self::DEFAULT_DEADLINE,
            '补件入口' => self::DEFAULT_ENTRY,
            '联系人' => self::DEFAULT_CONTACT,
            '申诉路径' => self::DEFAULT_APPEAL,
            '驳回依据' => self::REJECT_PLACEHOLDER,
            '商品名' => '',
            '商品ID' => '',
            '问题类型' => '',
            '品类' => '相关品类',
        ];
        foreach ($override as $k => $v) {
            if (array_key_exists($k, $vars) && $v !== null) {
                $vars[$k] = is_string($v) ? $v : (string)$v;
            }
        }
        return self::sanitizeVars($vars);
    }

    /** 变量清洗：长度、控制字符、占位符安全；不含敏感明文（不使用联系人姓名/手机号） */
    public static function sanitizeVars(array $vars): array
    {
        $out = [];
        foreach ($vars as $k => $v) {
            $v = is_string($v) ? $v : (string)$v;
            $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $v);
            $v = str_replace(['{', '}', "\r", "\n", "\t"], ['', '', ' ', ' ', ' '], (string)$v);
            $v = trim(preg_replace('/\s+/u', ' ', (string)$v));
            $out[$k] = $v;
        }
        // 逐项约束
        $out['门店名'] = mb_substr($out['门店名'] ?? '', 0, 30);
        if ($out['门店名'] === '') $out['门店名'] = self::DEFAULT_STORE;
        $out['申请编号'] = preg_match('/^RZ\d{6}$/', (string)($out['申请编号'] ?? '')) ? $out['申请编号'] : '';
        $out['期限'] = mb_substr(($out['期限'] ?? '') !== '' ? $out['期限'] : self::DEFAULT_DEADLINE, 0, 20);
        $out['补件入口'] = mb_substr(($out['补件入口'] ?? '') !== '' ? $out['补件入口'] : self::DEFAULT_ENTRY, 0, 40);
        $out['联系人'] = mb_substr(($out['联系人'] ?? '') !== '' ? $out['联系人'] : self::DEFAULT_CONTACT, 0, 20);
        $out['申诉路径'] = mb_substr(($out['申诉路径'] ?? '') !== '' ? $out['申诉路径'] : self::DEFAULT_APPEAL, 0, 60);
        $out['品类'] = mb_substr(($out['品类'] ?? '') !== '' ? $out['品类'] : '相关品类', 0, 20);
        $out['商品名'] = mb_substr($out['商品名'] ?? '', 0, 40);
        $out['商品ID'] = mb_substr($out['商品ID'] ?? '', 0, 20);
        $out['问题类型'] = mb_substr($out['问题类型'] ?? '', 0, 80);
        $basis = trim((string)($out['驳回依据'] ?? ''));
        $out['驳回依据'] = ($basis === '' || $basis === self::REJECT_PLACEHOLDER) ? self::REJECT_PLACEHOLDER : mb_substr($basis, 0, 80);
        $items = self::normalizeItems($out['缺项'] ?? '', 100);
        $out['缺项'] = $items;
        return $out;
    }

    /** 缺项：顿号连接、去重、限长 100 字（按项截断，不切半截项） */
    public static function normalizeItems($items, int $maxLen = 100): string
    {
        if (is_array($items)) {
            $list = $items;
        } else {
            $list = preg_split('/[、,，;；\n]+/u', (string)$items);
        }
        $clean = [];
        foreach ((array)$list as $it) {
            $it = trim((string)$it);
            $it = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $it);
            $it = str_replace(['{', '}'], '', (string)$it);
            $it = trim(preg_replace('/\s+/u', ' ', (string)$it));
            if ($it === '' || in_array($it, $clean, true)) continue;
            // 单项上限 80 字：容纳"执照名称不一致：填报X/执照Y"等硬失败依据（完整含双方公司名）
            $clean[] = mb_substr($it, 0, 80);
            if (count($clean) >= 8) break;
        }
        // 逐项拼接，超长则舍弃尾部项，并加“等”提示
        $out = '';
        foreach ($clean as $it) {
            $next = $out === '' ? $it : $out . '、' . $it;
            if (mb_strlen($next) > $maxLen) break;
            $out = $next;
        }
        if ($out === '' && $clean) $out = mb_substr($clean[0], 0, $maxLen);
        return $out;
    }

    public static function render(string $templateId, array $vars): string
    {
        $tpl = self::get($templateId);
        if (!$tpl) return '';
        $clean = self::sanitizeVars($vars);
        $map = [];
        foreach ($clean as $k => $v) {
            $map['{' . $k . '}'] = $v;
        }
        $text = strtr($tpl['body'], $map);
        return trim($text);
    }

    /** @return string[] 命中的禁用词/敏感问题（空数组=通过） */
    public static function scan(string $text): array
    {
        $hits = [];
        foreach (self::BANNED_RULES as $label => $pattern) {
            if (@preg_match($pattern, $text, $m) && !empty($m[0])) {
                $hits[] = $label . '：' . $m[0];
            }
        }
        return array_values(array_unique($hits));
    }

    public static function isSafe(string $text): bool
    {
        return count(self::scan($text)) === 0;
    }

    /**
     * 渲染一条对外话术并做安全扫描/长度控制。
     * 若扫描/长度不通过 → 回退为"纯模板 + 空槽位兜底"（仍带模板变量，但不含模型槽位），并标记 fallback。
     */
    public static function buildScript(string $templateId, array $vars, array $opts = []): array
    {
        $tpl = self::get($templateId);
        if (!$tpl) {
            $tpl = self::get('T02');
            $templateId = 'T02';
        }
        $verdict = (string)$tpl['verdict'];
        $maxLen = (int)(self::MAX_LEN[$verdict] ?? 500);
        $cleanVars = self::sanitizeVars($vars);

        $text = self::render($templateId, $cleanVars);
        $issues = self::scan($text);
        $fallback = false;

        // 长度超限：优先压缩缺项/驳回依据后再试；仍超限则截断
        if (mb_strlen($text) > $maxLen) {
            $retry = $cleanVars;
            if (isset($retry['缺项']) && $retry['缺项'] !== '') $retry['缺项'] = self::normalizeItems($retry['缺项'], 100);
            if (isset($retry['驳回依据']) && $retry['驳回依据'] !== self::REJECT_PLACEHOLDER) $retry['驳回依据'] = mb_substr($retry['驳回依据'], 0, 40);
            $text = self::render($templateId, $retry);
            if (mb_strlen($text) > $maxLen) {
                $text = mb_substr($text, 0, $maxLen);
            }
            $cleanVars = $retry;
            $issues = self::scan($text);
        }

        if ($issues) {
            // 回退：仅保留本地安全变量；缺项回退为通用措辞，驳回依据回退占位符
            $fallbackVars = $cleanVars;
            if (isset($fallbackVars['缺项']) && $fallbackVars['缺项'] !== '') $fallbackVars['缺项'] = self::normalizeItems($fallbackVars['缺项'], 60);
            if ($verdict === 'reject') {
                $fallbackVars['驳回依据'] = self::REJECT_PLACEHOLDER;
            }
            $text = self::render($templateId, $fallbackVars);
            $issues2 = self::scan($text);
            if ($issues2) {
                // 理论上已审模板不会命中；极端兜底：纯静态兜底文本（无变量）
                $text = $verdict === 'pass'
                    ? '您好，您提交的入驻申请已审核通过，商户已开通。请使用申请手机号登录商户端/小程序，首次登录后请及时修改密码并完善经营资料。后续平台运营会与您联系对接。如有疑问，请联系平台运营。感谢配合！'
                    : ($verdict === 'reject'
                        ? '您好，经复核，您提交的入驻申请本次暂无法通过审核。请在3个工作日内核对并补充真实、完整的材料后重新提交；如对审核结果有异议，可通过小程序「我的-入驻进度」联系平台运营复核。感谢理解与配合。'
                        : '您好，经审核，您提交的入驻申请暂需补充相关材料。请于3个工作日内通过小程序「我的-入驻进度」补充并重新提交。如对补件要求有疑问，请联系平台运营。感谢配合！');
                $fallbackVars = self::baseVars();
                $issues = [];
            }
            $fallback = true;
        }

        $modelSlots = !empty($opts['model_slots']);
        return [
            'template_id' => $templateId,
            'template_version' => self::VERSION,
            'title' => (string)$tpl['title'],
            'text' => $text,
            'editable' => true,
            'needs_confirm' => true,
            'source' => $fallback ? 'template_fallback' : ($modelSlots ? 'template+ai_slots' : 'template'),
            'scan_ok' => true,
            'scan_fallback' => $fallback,
        ];
    }

    /**
     * 依据缺项 id/类别选择补件模板：
     *   仅证照 → T03；仅信息 → T04；仅图片/证明文件 → T05；混合 → T02
     */
    public static function selectReturnTemplate(array $missingIds): string
    {
        $cert = ['qual_license', 'qual_id_front', 'qual_id_back', 'qual_food'];
        $info = ['mer_name', 'mer_type', 'brand', 'category', 'license_name', 'city', 'sites', 'copy_quality', 'price_range', 'launch_time', 'contact_info', 'apply_contact'];
        $docs = ['qual_brand_auth', 'qual_cold_chain', 'qual_test_report', 'qual_import_docs', 'gallery'];
        $kinds = [];
        foreach ((array)$missingIds as $id) {
            if (in_array($id, $cert, true)) $kinds['cert'] = 1;
            elseif (in_array($id, $info, true)) $kinds['info'] = 1;
            elseif (in_array($id, $docs, true)) $kinds['docs'] = 1;
        }
        if (count($kinds) === 1) {
            if (isset($kinds['cert'])) return 'T03';
            if (isset($kinds['info'])) return 'T04';
            if (isset($kinds['docs'])) return 'T05';
        }
        return 'T02';
    }

    /** 渲染三套对外话术；$chosen = ['pass'=>'T01','return'=>'T02','reject'=>'T06']，可覆盖 */
    public static function buildAll(array $vars, array $chosen = [], array $opts = []): array
    {
        $map = array_merge(['pass' => 'T01', 'return' => 'T02', 'reject' => 'T06'], $chosen);
        $out = [];
        foreach (['pass', 'return', 'reject'] as $k) {
            $sm = $opts[$k] ?? [];
            $out[$k] = self::buildScript((string)$map[$k], $vars, $sm);
        }
        return $out;
    }

    /** 变量取值（仅白名单业务变量；不取联系人姓名/手机号） */
    public static function varsFromFacts(array $facts, array $override = []): array
    {
        $merName = trim((string)($facts['mer_name'] ?? ''));
        $appNo = (string)($facts['apply_sn'] ?? '');
        if ($appNo === '' && !empty($facts['apply_id'])) {
            $appNo = 'RZ' . str_pad((string)(int)$facts['apply_id'], 6, '0', STR_PAD_LEFT);
        }
        return self::baseVars(array_merge([
            '门店名' => $merName !== '' ? $merName : self::DEFAULT_STORE,
            '申请编号' => $appNo,
            '期限' => self::DEFAULT_DEADLINE,
            '补件入口' => self::DEFAULT_ENTRY,
            '联系人' => self::DEFAULT_CONTACT,
            '申诉路径' => self::DEFAULT_APPEAL,
            '驳回依据' => self::REJECT_PLACEHOLDER,
        ], $override));
    }
}
