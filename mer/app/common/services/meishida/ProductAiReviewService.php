<?php
// +----------------------------------------------------------------------
// | 每食达：商品 AI 初审建议（阿里 MaaS，OpenAI 兼容）
// | 环境：DASHSCOPE_BASE / DASHSCOPE_API_KEY / DASHSCOPE_MODEL（默认 qwen-plus）
// |
// | P0-2（2026-12-16）定位调整：AI 从“下结论/打分”降为“第二双眼睛 + 话术助手”
// |   1) 规则体检（ProductAuditRuleService）是唯一结论来源；AI 不打分、不判定通过/驳回/需补充；
// |      输出只保留 risks / suggestions 两个数组（无 score / conclusion 字段）；
// |   2) 提示词与规则同源：必填 3 项 + 进口条件项 + 选填（产地/生产商/箱规/SC/执行标准/包装图/条码）口径；
// |      禁止把选填写成必需/风险、禁止凭标题/风味推断配料或虚假宣传、禁止自由引用法规、
// |      未识图/未读证照须明示能力边界；信息不足写“请人工核对”；
// |   3) 入参补事实：可售规格/档位价/1 件档覆盖/成本状态/负毛利/图片数/包装图/进口单证/详情字数
// |      + 规则体检结论与阻断/可整改/通过项；**不传具体成本价、最低批发价/红线价、毛利金额**
// |      （成本只由规则引擎判定“待补录/缺成本/负毛利”状态，外发内容不含敏感成本）；
// |   4) 输出经 AiJargonSanitizer::cleanReviewList 清洗：去自带编号/项目符号、空项过滤、去重、
// |      最多 8 条，由前端统一编号 1. 2. 3. 4.；失败/坏 JSON 返回空数组 + source（绝不 0 分）；
// |   5) 解析失败自动重试 1 次（修复 JSON 围栏/截断/冗余文字）。
// |
// | 兼容：保留 risks / suggestions / model / source 字段（旧前端/SP 入口可继续读取）；
// |       移除 score / conclusion（旧前端缺省显示 — / 无结论，不会显示 0 分）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Log;

class ProductAiReviewService
{
    public const PROMPT_VERSION = 'p0-2-v1';
    public const MAX_ITEMS = 8;

    /** env() 有时读不到部署变量，直接回退读取 /var/www/.env */
    private function envValue(string $key, string $default = ''): string
    {
        $v = env($key, null);
        if ($v !== null && $v !== '') return (string)$v;
        $v = getenv($key);
        if ($v !== false && $v !== '') return (string)$v;
        $envFile = '/var/www/.env';
        if (is_file($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                [$k, $val] = explode('=', $line, 2);
                if (trim($k) === $key) return trim(trim($val), '"\'');
            }
        }
        return $default;
    }

    /** 价格风险码值 → 业务中文（避免模型在风险提示里回显 0/1/2 或英文码） */
    public static function priceRiskText($value): string
    {
        $v = (int)$value;
        if ($v === 2) return '低于红线价（需重点核对）';
        if ($v === 1) return '需核对（无红线价或售价低于最低批发价）';
        return '正常';
    }

    /**
     * 基础事实（无规则体检入参时的兜底；与规则体检 ai_facts 键名保持一致）。
     * 注意：不包含具体成本价 / 最低批发价 / 毛利金额。
     */
    public static function basicFacts(array $product): array
    {
        $price = (float)($product['price'] ?? 0);
        $cost = (float)($product['cost'] ?? 0);
        $isImport = (int)($product['is_import'] ?? 0) === 1;
        $packRaw = trim((string)($product['packaging_image'] ?? ''));
        $packText = '未上传';
        if ($packRaw !== '') {
            $packText = ProductAuditRuleService::isMediaUrl($packRaw) ? '已上传' : '已填内容无法识别为图片链接，请人工核对';
        }
        return [
            '商品名称' => (string)($product['store_name'] ?? ''),
            '商品分类' => (string)($product['cate_name'] ?? ''),
            '对外批发价（元）' => $price,
            '库存（件）' => (int)($product['stock'] ?? 0),
            '净含量（必填）' => self::textOrUndef($product['net_content'] ?? ''),
            '保质期（必填）' => self::textOrUndef($product['shelf_life'] ?? ''),
            '贮存条件（必填）' => self::textOrUndef($product['storage_temp'] ?? ($product['storage'] ?? '')),
            '产地（必填）' => self::textOrUndef($product['origin'] ?? ''),
            '生产商（必填）' => self::textOrUndef($product['producer'] ?? ''),
            '是否进口' => $isImport ? '是' : '否',
            '每件内装数（箱规，选填）' => self::textOrUndef($product['box_spec'] ?? ''),
            '生产许可证号（SC，选填）' => trim((string)($product['license_no'] ?? '')) === '' ? '未填' : '已填',
            '执行标准（选填）' => trim((string)($product['exec_standard'] ?? '')) === '' ? '未填' : '已填',
            '商品条码（选填）' => trim((string)($product['bar_code'] ?? '')) === '' ? '未填' : '已填',
            '包装图（选填，建议上传）' => $packText,
            '进口单证（进口商品条件必填）' => !$isImport
                ? '不适用（非进口）'
                : (trim((string)($product['import_docs'] ?? '')) === '' ? '未上传' : '已上传'),
            '图片数量（张，仅数量，未识别图片内容）' => (int)($product['image_count'] ?? 0),
            '商品详情字数' => ProductAuditRuleService::uLen(trim((string)($product['content_text'] ?? ''))),
            '成本价情况' => $cost > 0 ? '已填' : '待补录',
            '负毛利情况' => '未提供（以规则体检为准）',
            '能力边界' => '未识别图片内容；未读取证照原件、配料表/包装标签实拍；仅依据上述业务文本与规则体检结果；AI 不引用法规、不打分、不判定通过/驳回',
        ];
    }

    private static function textOrUndef($v): string
    {
        $s = trim((string)$v);
        return $s === '' ? '未填' : $s;
    }

    /**
     * 构造模型入参：全部中文业务键/中文值 + 规则体检事实（不给具体成本/红线价）。
     * @param array $product   商品 + ext 合并数据
     * @param array $ruleCheck ProductAuditRuleService::evaluate() 结果（可为空）
     * @return array<string,mixed>
     */
    public static function buildPayload(array $product, array $ruleCheck = []): array
    {
        $payload = (!empty($ruleCheck['ai_facts']) && is_array($ruleCheck['ai_facts']))
            ? $ruleCheck['ai_facts']
            : self::basicFacts($product);

        $titles = function ($list) {
            $out = [];
            foreach ((array)$list as $it) {
                if (is_array($it) && isset($it['title']) && (string)$it['title'] !== '') $out[] = (string)$it['title'];
            }
            return $out;
        };
        if (!empty($ruleCheck['summary']) && is_array($ruleCheck['summary'])) {
            $payload['规则体检结论'] = (string)($ruleCheck['summary']['text'] ?? '');
        }
        if (isset($ruleCheck['blocks']) && is_array($ruleCheck['blocks'])) {
            $payload['阻断项（规则，不可通过）'] = $titles($ruleCheck['blocks']);
        }
        if (isset($ruleCheck['confirms']) && is_array($ruleCheck['confirms'])) {
            $payload['需人工确认项（规则，不阻断通过）'] = $titles($ruleCheck['confirms']);
        }
        if (isset($ruleCheck['suggestions']) && is_array($ruleCheck['suggestions'])) {
            $payload['可整改项（规则，不阻断通过）'] = $titles($ruleCheck['suggestions']);
        }
        if (isset($ruleCheck['passed']) && is_array($ruleCheck['passed'])) {
            $labels = [];
            foreach ($ruleCheck['passed'] as $p) {
                if (is_array($p) && isset($p['label']) && (string)$p['label'] !== '') $labels[] = (string)$p['label'];
            }
            $payload['通过项（规则）'] = $labels;
        }
        return $payload;
    }

    /** System Prompt：第二双眼睛 + 话术助手；与规则体检同源；不打分/不下结论 */
    public static function buildSystemPrompt(): string
    {
        return '你是每食达（冻品供应链）商品审核的“第二双眼睛 + 话术助手”。规则体检由系统规则引擎给出，是唯一结论来源；'
            . '你不打分、不判定通过/驳回/需补充，只补充风险提示与可执行修改建议，供审核员核对和复制给商户。'
            . '只输出一个 JSON 对象，不要输出解释、Markdown 或代码围栏：'
            . '{"risks":["风险提示1"],"suggestions":["修改建议1"]}。'
            . '硬性要求：'
            . '1) risks 与 suggestions 均为字符串数组，各最多 6 条（最多不超过 8 条），每条尽量不超过 40 字；'
            . '每条不要自带序号、项目符号或数字前缀（由系统统一编号为 1. 2. 3. 4.）；风险与建议尽量一一对应；没有内容时返回空数组 []。'
            . '2) 只依据“商品数据与规则体检”作答，不得编造未提供的信息；信息不足或无法确认时写“请人工核对”。'
            . '3) 规则体检结论优先：已有阻断项时不得淡化、不得说“补齐即可通过”，不得给出与规则体检相反的判断；'
            . '不要原样照抄规则体检已有条目，重点补充规则之外的文本核对点与可发商户的整改话术。'
            . '4) 必填/选填口径以规则体检为准：必填 3 项=净含量、保质期、贮存条件；进口单证仅进口商品条件必填；'
            . '选填（建议填写）=产地、生产商、每件内装数（箱规）、生产许可证号（SC）、执行标准、包装图、商品条码（69码）。'
            . '选填项缺失只能写“建议补充（选填，不阻断通过）”，严禁写“必需/必须/缺少/未填/风险”，不得把选填项列入风险。'
            . '5) 图片：主图 1 张为必填（规则体检已判定）；建议补充至 3 张实拍图仅作优化建议，不得写“至少需 3 张/5 张”，不得把图片数量列为风险；'
            . '未识别图片内容，不得判断图片清晰度、内容真实性、是否盗图/与实物不符；未读证照原件、配料表/包装标签实拍，不得声称已核对。'
            . '6) 不得引用任何法律法规、国家标准或条款编号（如 GB 7718、GB 2760、食品安全法、广告法、预包装食品标签通则等），也不得写“违反国家标准/法规”。'
            . '7) 标题/口味：奥尔良、日式、香辣、麻辣、原味等风味/口味/风格词只是口味描述，不得据此认定虚假宣传或要求提供“真实添加/佐证”；'
            . '只有标题出现“最、第一、100%、无添加、零添加、治疗、根治、国家级”等绝对化或医疗用语时，才可提示“请人工核对宣传用语是否合规”，且不引用法规。'
            . '8) 风险写清“看哪里、为什么需要核对”；建议写清“补什么、怎么改、示例”；面向商户的建议不得出现 AI、模型、字段名、接口、系统表、审核员内部判断、法规编号或代码词。'
            . '9) 严禁输出 score、conclusion、通过、驳回、需补充、评分、结论 等结论性字段或字样；'
            . '严禁出现英文变量名、英文字段名、下划线代码词、表名、键名、配置键、文件路径、SQL/DDL。'
            . '10) 涉及净含量、箱规、克重/包数等数量换算时，不要自行推算或断言“不一致/矛盾”，只写“请人工核对数量是否一致”。'
            . '11) 示例不要编造真实企业名、品牌名、地址或标准编号；企业名示例写“XX食品有限公司”；不要复述字数、张数等原始统计数字。'
            . '12) 包装图建议写“补传清晰的包装图实拍照片（选填，不阻断通过）”；不要写链接、直链、jpg/png 格式等技术说法。'
            . '13) 成本口径以规则体检为准：规则体检未列“缺成本”阻断时，严禁写“缺成本/缺少最低成本价/未填成本/成本待补录”；'
            . '商品供货价已填但无可见规格时，只能写“无可见规格，无法核对可售规格成本，请人工核对”；不确定时写“请人工核对”，不要断言未填。'
            . '涉及字段时只用业务名称：箱规、净含量、保质期、贮存条件、执行标准、生产许可证号、包装图、商品条码、产地、生产商、规格、商品详情、主图。';
    }

    /** 构造用户消息（商品数据 + 规则体检结果，键名均为中文） */
    public static function buildUserMessage(array $product, array $ruleCheck = []): string
    {
        return '商品数据与规则体检（业务中文）：' . json_encode(self::buildPayload($product, $ruleCheck), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 清洗模型输出：只保留 risks/suggestions（丢弃 score/conclusion 等结论字段）。
     * 兼容 items 数组（[{type/level, text}]）结构；空项过滤、去重、最多 $limit 条。
     * @return array{risks:string[],suggestions:string[]}
     */
    public static function sanitizeResult(array $data, int $limit = self::MAX_ITEMS, array $ruleCheck = []): array
    {
        $rawRisks = (isset($data['risks']) && is_array($data['risks'])) ? $data['risks'] : [];
        $rawSuggestions = (isset($data['suggestions']) && is_array($data['suggestions'])) ? $data['suggestions'] : [];
        if (!empty($data['items']) && is_array($data['items'])) {
            foreach ($data['items'] as $it) {
                if (!is_array($it)) continue;
                $text = $it['text'] ?? ($it['message'] ?? ($it['title'] ?? ($it['content'] ?? '')));
                $type = strtolower((string)($it['type'] ?? ($it['level'] ?? '')));
                if (in_array($type, ['risk', 'risks', 'warning', 'warn', '风险', '风险提示'], true)) {
                    $rawRisks[] = $text;
                } elseif (in_array($type, ['suggestion', 'suggestions', 'fix', 'advice', '建议', '修改建议'], true)) {
                    $rawSuggestions[] = $text;
                }
            }
        }
        return [
            'risks' => AiJargonSanitizer::cleanReviewList($rawRisks, true, $limit, $ruleCheck),
            'suggestions' => AiJargonSanitizer::cleanReviewList($rawSuggestions, false, $limit, $ruleCheck),
        ];
    }

    /** 解析模型 JSON 文本（去围栏/取对象子串/容忍尾逗号） */
    public static function parseModelJson(string $text): ?array
    {
        $t = trim($text);
        if ($t === '') return null;
        $t = preg_replace('/^```(?:json)?\s*/i', '', $t);
        $t = preg_replace('/\s*```$/i', '', (string)$t);
        $t = trim((string)$t);
        $data = json_decode($t, true);
        if (is_array($data)) return $data;
        $start = strpos($t, '{');
        $end = strrpos($t, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $sub = substr($t, $start, $end - $start + 1);
            $sub = preg_replace('/,\s*([}\]])/', '$1', $sub);
            $data = json_decode((string)$sub, true);
            if (is_array($data)) return $data;
        }
        return null;
    }

    /** 模型返回结构是否包含可用的建议字段 */
    private static function hasAdviceShape(array $data): bool
    {
        return array_key_exists('risks', $data) || array_key_exists('suggestions', $data) || array_key_exists('items', $data);
    }

    /** 一次模型调用 */
    private function callModel(string $url, string $key, array $messages): array
    {
        $body = json_encode([
            'model' => $this->modelName,
            'temperature' => 0.2,
            'messages' => $messages,
        ], JSON_UNESCAPED_UNICODE);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['resp' => $resp, 'err' => (string)$err, 'code' => $code];
    }

    private string $modelName = 'qwen-plus';

    private function meta(string $model): array
    {
        return [
            'prompt_version' => self::PROMPT_VERSION,
            'rule_version' => ProductAuditRuleService::RULE_VERSION,
            'model' => $model,
            'generated_at' => date('c'),
            'trace_id' => bin2hex(random_bytes(6)),
        ];
    }

    /** 降级/失败返回：无分数、无结论；risks/suggestions 为空；rule_check 仍返回，供弹窗先展示规则体检 */
    private function degraded(string $source, array $ruleCheck, array $meta, string $raw = ''): array
    {
        return [
            'risks' => [],
            'suggestions' => [],
            'model' => (string)($meta['model'] ?? ''),
            'source' => $source,
            'rule_check' => $ruleCheck,
            'meta' => $meta,
            'raw' => $raw,
        ];
    }

    /**
     * AI 初审建议（只给建议/话术；不改变规则体检结论）。
     * @param array $product   商品 + ext 合并数据（含 product_id）
     * @param array $ruleCheck ProductAuditRuleService::evaluate() 结果；为空时尝试内部计算（非 DB 环境可传空）
     * @return array{risks:array,suggestions:array,model:string,source:string,rule_check:array,meta:array,raw?:string}
     */
    public function review(array $product, array $ruleCheck = []): array
    {
        $base = rtrim($this->envValue('DASHSCOPE_BASE', '') ?: 'https://dashscope.aliyuncs.com/compatible-mode/v1', '/');
        $key = $this->envValue('DASHSCOPE_API_KEY', '');
        $model = $this->envValue('DASHSCOPE_MODEL', '') ?: 'qwen-plus';
        $this->modelName = $model;
        $meta = $this->meta($model);

        if (empty($ruleCheck)) {
            $pid = (int)($product['product_id'] ?? 0);
            if ($pid > 0 && class_exists(ProductAuditRuleService::class)) {
                try {
                    $ruleCheck = ProductAuditRuleService::check($pid, $product, $product);
                } catch (\Throwable $e) {
                    $ruleCheck = [];
                }
            }
        }

        if ($key === '') {
            return $this->degraded('skipped', $ruleCheck, $meta, '未配置 AI 服务密钥');
        }
        if (strpos($base, '/v1') === false) $base .= '/v1';
        $url = $base . '/chat/completions';

        $messages = [
            ['role' => 'system', 'content' => self::buildSystemPrompt()],
            ['role' => 'user', 'content' => self::buildUserMessage($product, $ruleCheck)],
        ];

        $first = $this->callModel($url, $key, $messages);
        if ($first['resp'] === false || $first['code'] >= 400) {
            // 网络/上游异常：重试 1 次；仍失败则返回暂不可用（不展示 0 分/结论）
            $second = $this->callModel($url, $key, $messages);
            if ($second['resp'] === false || $second['code'] >= 400) {
                Log::error('product ai review failed: ' . ($second['err'] ?: $first['err']) . ' http=' . ($second['code'] ?: $first['code']));
                $raw = AiJargonSanitizer::cleanText(mb_substr((string)($second['resp'] === false ? '' : $second['resp']), 0, 300));
                return $this->degraded('error', $ruleCheck, $meta, $raw);
            }
            $first = $second;
        }
        $json = json_decode((string)$first['resp'], true);
        $text = (string)($json['choices'][0]['message']['content'] ?? '');
        $data = self::parseModelJson($text);
        if (!is_array($data)) {
            // 坏 JSON：自动重试 1 次（只要求输出 JSON 对象）
            $retryMessages = $messages;
            $retryMessages[] = ['role' => 'assistant', 'content' => mb_substr($text, 0, 400)];
            $retryMessages[] = ['role' => 'user', 'content' => '上一条回复不是合法 JSON。请只输出一个 JSON 对象：{"risks":[],"suggestions":[]}，不要任何解释或代码围栏。'];
            $second = $this->callModel($url, $key, $retryMessages);
            if ($second['resp'] !== false && $second['code'] < 400) {
                $json2 = json_decode((string)$second['resp'], true);
                $text2 = (string)($json2['choices'][0]['message']['content'] ?? '');
                $data = self::parseModelJson($text2);
                if (is_array($data)) $text = $text2;
            }
        }
        if (!is_array($data) || !self::hasAdviceShape($data)) {
            return $this->degraded('bad_json', $ruleCheck, $meta, AiJargonSanitizer::cleanText(mb_substr($text, 0, 300)));
        }
        $clean = self::sanitizeResult($data, self::MAX_ITEMS, $ruleCheck);
        return [
            'risks' => $clean['risks'],
            'suggestions' => $clean['suggestions'],
            'model' => $model,
            'source' => 'ai',
            'rule_check' => $ruleCheck,
            'meta' => $meta,
        ];
    }
}
