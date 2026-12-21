<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核 AI 助手 · 驳回话术服务（BE-1 · 2026-12-20）
// +----------------------------------------------------------------------
// | 入口：build($productId)
// | 口径（D-16 第 4 条）：
// |   · **只用文字示例，不调 AI 生图**（本类不依赖任何图片/模型能力）；
// |   · 按该商品的 issue 列表逐条生成「缺什么 → 怎么补 → 示例文字」；
// |   · 运营可编辑后提交（本类只产出草稿文本，不写商品、不改审核状态、
// |     不调用驳回接口；提交仍走既有 /meishida/product/audit/decide 通道）。
// | 话术来源：字典 tpl 模板（运营可在表里改），渲染后清理空占位与重复标点。
// +----------------------------------------------------------------------

namespace app\common\services\v6\audit;

class AuditRejectTemplateService
{
    /** @var AuditIssueDetectService */
    private $detect;
    /** @var AuditIssueDictService */
    private $dict;

    public function __construct(?AuditIssueDetectService $detect = null, ?AuditIssueDictService $dict = null)
    {
        $this->dict = $dict ?: new AuditIssueDictService();
        $this->detect = $detect ?: new AuditIssueDetectService($this->dict);
    }

    /**
     * 生成驳回话术草稿。
     * @return array 成功 {ok:true,product_id,product_name,text,items[],editable,submit_hint,generated_at}
     *               失败 {ok:false,http,code,message,data}
     */
    public function build(int $productId): array
    {
        if ($productId <= 0) {
            return AuditSupport::fail(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }
        $det = $this->detect->detect($productId, ['ai' => false, 'image_probe' => false]);
        if (empty($det['ok'])) {
            return $det;
        }
        $dict = $this->dict->all();
        $productName = $this->productName($productId);
        $issues = (array)$det['issues'];
        $items = [];
        $lines = [];
        $n = 0;
        foreach ($issues as $issue) {
            $code = (string)$issue['code'];
            $meta = $dict[$code] ?? null;
            if ($meta === null) continue;
            $n++;
            $tpl = (string)($meta['tpl'] ?? '');
            $vars = [
                '{product_name}' => $productName,
                '{n}' => (string)$n,
                '{name}' => (string)$issue['name'],
                '{field}' => (string)$issue['field'],
                '{current}' => $issue['current'] !== null ? (string)$issue['current'] : '',
                '{suggestion}' => $issue['suggestion'] !== null ? (string)$issue['suggestion'] : '',
                '{basis}' => (string)$issue['basis'],
                '{fix_action}' => (string)$meta['fix_action'],
                '{extra}' => $this->extraText($issue),
            ];
            $line = $this->render($tpl, $vars);
            if ($line === '') {
                // 字典模板留空 → 用「名称 + 修复动作」兜底（不出现空话术）
                $line = '商品「' . $productName . '」' . $issue['name'] . '：' . (string)$meta['fix_action'] . '。';
            }
            // 建议值单独补一句（模板里没写 suggestion 时也提示怎么补）
            $sugLine = '';
            if ($issue['suggestion'] !== null && trim((string)$issue['suggestion']) !== '') {
                $sugLine = '建议填写：「' . (string)$issue['suggestion'] . '」';
                if ((string)$issue['basis'] !== '') $sugLine .= '（依据：' . (string)$issue['basis'] . '）';
                $sugLine .= '。';
            }
            $line = $this->clean($line);
            $items[] = [
                'code' => $code,
                'name' => (string)$issue['name'],
                'level' => (string)$issue['level'],
                'owner' => (string)$issue['owner'],
                'field' => (string)$issue['field'],
                'current' => $issue['current'],
                'suggestion' => $issue['suggestion'],
                'basis' => (string)$issue['basis'],
                'fix_action' => (string)$meta['fix_action'],
                'text' => $line,
                'suggestion_text' => $sugLine,
            ];
            $lines[] = $n . '. ' . $line . ($sugLine !== '' ? ' ' . $sugLine : '');
        }

        if (!$items) {
            $text = '《' . $productName . '》资料检查未发现问题，可直接通过审核。';
            return [
                'ok' => true,
                'product_id' => $productId,
                'product_name' => $productName,
                'text' => $text,
                'items' => [],
                'editable' => true,
                'generated_at' => AuditSupport::now(),
                'submit_hint' => '无问题时不建议驳回；如需驳回请手工补充原因',
            ];
        }

        $header = '《' . $productName . '》未通过审核，请按以下 ' . count($items) . ' 条修改后重新提交：';
        $footer = '修改完成后请在「商品管理」重新提交审核，平台会在 24 小时内处理。';
        $text = $header . "\n" . implode("\n", $lines) . "\n" . $footer;

        return [
            'ok' => true,
            'product_id' => $productId,
            'product_name' => $productName,
            'text' => AuditSupport::cut($text, 2000),
            'items' => $items,
            'issue_codes' => array_values(array_map(static function ($i) {
                return $i['code'];
            }, $items)),
            'editable' => true,
            'generated_at' => AuditSupport::now(),
            'submit_hint' => '本话术为草稿，运营可编辑后通过现有驳回接口（/sys/meishida/product/audit/decide 或 /v6 审核通道）提交；本接口不写商品数据、不改审核状态',
            'meta' => [
                'rule_version' => AuditIssueDetectService::RULE_VERSION,
                'dict_version' => $this->dict->version(),
                'ai_image_used' => false,
            ],
        ];
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function productName(int $productId): string
    {
        try {
            $name = (string)\think\facade\Db::name('store_product')->where('product_id', $productId)->value('store_name');
            return $name !== '' ? $name : ('商品' . $productId);
        } catch (\Throwable $e) {
            return '商品' . $productId;
        }
    }

    /** 额外信息（错字命中 / 重复对象 / 价格来源） */
    private function extraText(array $issue): string
    {
        $extra = (array)($issue['extra'] ?? []);
        if (!empty($extra['typos']) && is_array($extra['typos'])) {
            return implode('、', array_slice($extra['typos'], 0, 5));
        }
        if (!empty($extra['hits']) && is_array($extra['hits'])) {
            return implode('、', array_slice($extra['hits'], 0, 5));
        }
        if (!empty($extra['reason']) && $extra['reason'] === '同名') {
            return '';
        }
        return '';
    }

    /** 渲染模板（只替换已知占位；未知占位原样保留会被 clean 清掉） */
    private function render(string $tpl, array $vars): string
    {
        $t = trim($tpl);
        if ($t === '') return '';
        foreach ($vars as $k => $v) {
            $t = str_replace($k, (string)$v, $t);
        }
        // 未替换的 {xxx} 占位清空
        $t = preg_replace('/\{[a-z_]+\}/u', '', $t) ?? $t;
        return $t;
    }

    /** 清理：空引号/空括号/重复标点/多余空白 */
    private function clean(string $text): string
    {
        $t = trim($text);
        $pairs = [
            ['「」', ''], ['（）', ''], ['()', ''], ['【】', ''], ['""', ''], ["''", ''],
            ['（，', '（'], ['，）', '）'], ['（。', '（'], ['。）。', '。'],
            ['：。', '。'], ['，。', '。'], ['。。', '。'], ['，，', '，'], ['；；', '；'],
        ];
        foreach ($pairs as $p) {
            $t = str_replace($p[0], $p[1], $t);
        }
        // 占位留下「」/（）内只剩空白
        $t = preg_replace('/「\s*」/u', '', $t) ?? $t;
        $t = preg_replace('/（\s*）/u', '', $t) ?? $t;
        $t = preg_replace('/\s{2,}/u', ' ', $t) ?? $t;
        $t = trim($t);
        if ($t !== '' && !preg_match('/[。！？!?]$/u', $t)) $t .= '。';
        return $t;
    }
}
