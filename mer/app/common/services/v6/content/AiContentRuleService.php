<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · AI 内容巡检 · 规则引擎（纯规则，0 AI 成本）
// +----------------------------------------------------------------------
// | 职责三件事（对应方案 02 文档）：
// |   1) 判定「内容不达标」（9 类规则，可解释）；
// |   2) 计算 content_score（内容完成度 0-100，纯规则、可复现、可解释）；
// |   3) 输出 issues[]（结构化码 + 中文文案 + 证据），供通知与 AI 提示词使用。
// |
// | 铁律：
// |   · 本类不查库、不调 AI、不写任何表（纯函数，天然可单测）；
// |   · 分数只衡量「内容完成度」，不代表能否过审，不参与任何审核判定；
// |   · 错别字只进 issues、不扣分（防误报直接压低分数引起商户反感）。
// |
// | 五段字段（与 AiProductRules::FIELD_KEYS 完全一致）：
// |   content=商品详情 / store_info=卖点·简介 / advantage=产品优势 /
// |   fit_store=适合门店 / recommend=推荐做法
// +----------------------------------------------------------------------

namespace app\common\services\v6\content;

class AiContentRuleService
{
    /** 规则版本（改规则必须升版本，落 review.rule_version，便于回溯口径） */
    const RULE_VERSION = 'v6-content-rule-1.0';

    /** 五段键（顺序即前端展示顺序） */
    const FIELDS = ['content', 'store_info', 'advantage', 'fit_store', 'recommend'];

    /** 五段中文名（对外文案，禁止出现字段名/英文） */
    const LABELS = [
        'content' => '商品详情',
        'store_info' => '卖点 / 简介',
        'advantage' => '产品优势',
        'fit_store' => '适合门店',
        'recommend' => '推荐做法',
    ];

    /** 五段长度上限（与 AiProductRules::FIELD_LIMITS 一致） */
    const LIMITS = [
        'content' => 2000,
        'store_info' => 255,
        'advantage' => 200,
        'fit_store' => 200,
        'recommend' => 200,
    ];

    /** 阈值 */
    const DETAIL_MIN_LEN = 80;   // 详情少于 80 字判「过短」（=80 不判）
    const INFO_MIN_LEN = 12;     // 卖点少于 12 字判「偏弱」
    const PASS_SCORE = 75;       // B 级及以上视为「内容达标」（不打扰）

    /** 9 类规则码 */
    const CODES = [
        'R1_SEG_MISSING' => '五段有缺项',
        'R2_DETAIL_EMPTY' => '商品详情为空',
        'R3_DETAIL_SHORT' => '商品详情过短',
        'R4_NO_LAYOUT' => '详情没有分段',
        'R6_EXT3_MISSING' => '优势/适合门店/推荐做法有缺项',
        'R7_DETAIL_EQ_INFO' => '详情与卖点重复',
        'R9_TYPO' => '发现疑似错别字',
        'R10_PUNCT_MIX' => '中英文标点混用',
        'R12_REPEAT' => '存在重复的句子',
    ];

    /** 严重度（用于前端排序与"重要"标记；不参与分数） */
    const SEVERITY = [
        'R1_SEG_MISSING' => 'high',
        'R2_DETAIL_EMPTY' => 'high',
        'R3_DETAIL_SHORT' => 'high',
        'R4_NO_LAYOUT' => 'medium',
        'R6_EXT3_MISSING' => 'high',
        'R7_DETAIL_EQ_INFO' => 'medium',
        'R9_TYPO' => 'low',
        'R10_PUNCT_MIX' => 'low',
        'R12_REPEAT' => 'medium',
    ];

    /** @var array<string,string> wrong => right */
    private $typos;

    public function __construct(?array $typos = null)
    {
        if ($typos === null && defined('ROOT_PATH')) {
            $cfgFile = ROOT_PATH . 'config' . DIRECTORY_SEPARATOR . 'product_content_typo.php';
            if (is_file($cfgFile)) {
                $loaded = include $cfgFile;
                $typos = is_array($loaded) ? $loaded : null;
            }
        }
        $this->typos = is_array($typos) ? $typos : self::defaultTypos();
    }

    /** 兜底词表（config 文件缺失时仍可工作，与 config/product_content_typo.php 保持同源） */
    public static function defaultTypos(): array
    {
        return [
            '泠冻' => '冷冻', '泠藏' => '冷藏', '泠链' => '冷链',
            '冷栋' => '冷冻', '冷臧' => '冷藏', '冷莲' => '冷链',
            '保值期' => '保质期', '保先期' => '保鲜期',
            '净含亮' => '净含量', '箱归' => '箱规', '规各' => '规格',
            '整相' => '整箱', '包装厢' => '包装箱', '厢装' => '箱装',
            '餐钦' => '餐饮', '淹制' => '腌制', '油窄' => '油炸',
            '解东' => '解冻', '速东' => '速冻',
            '检役' => '检疫', '质捡' => '质检', '合格正' => '合格证',
            '批犮' => '批发', '定单' => '订单', '供贷' => '供货',
            '贷源' => '货源', '现贷' => '现货', '到贷' => '到货', '咨洵' => '咨询',
        ];
    }

    // ==================================================================
    // 主入口
    // ==================================================================

    /**
     * 对一个商品的五段内容跑全部规则。
     *
     * @param array  $segments ['content'=>..,'store_info'=>..,'advantage'=>..,'fit_store'=>..,'recommend'=>..]
     * @param string $productName 商品名称（一起扫错别字）
     * @return array{
     *   pass:bool, score:int, grade:string, issues:array, typos:array, metrics:array
     * }
     */
    public function inspect(array $segments, string $productName = ''): array
    {
        $seg = $this->normalizeSegments($segments);
        $plain = [];
        foreach (self::FIELDS as $k) {
            $plain[$k] = self::toPlain($seg[$k]);
        }

        $detailLen = self::charLen($plain['content']);
        $paragraphs = self::paragraphs($plain['content']);
        $infoLen = self::charLen($plain['store_info']);
        $eqInfo = $plain['store_info'] !== '' && $plain['content'] !== ''
            && $plain['content'] === $plain['store_info'];

        $issues = [];
        $typos = [];

        // ---- R1 五段任一缺失
        $missing = [];
        foreach (self::FIELDS as $k) {
            if (trim($seg[$k]) === '') {
                $missing[] = self::LABELS[$k];
            }
        }
        if ($missing) {
            $issues[] = $this->issue('R1_SEG_MISSING', '还缺 ' . count($missing) . ' 段内容：' . implode('、', $missing));
        }

        // ---- R2 详情为空
        if ($plain['content'] === '') {
            $issues[] = $this->issue('R2_DETAIL_EMPTY', '商品详情是空的，买家看不到任何介绍');
        } elseif ($detailLen < self::DETAIL_MIN_LEN) {
            // ---- R3 详情过短（空即不再判短；=80 字不判）
            $issues[] = $this->issue('R3_DETAIL_SHORT', '详情只有 ' . $detailLen . ' 字，少于 ' . self::DETAIL_MIN_LEN . ' 字，信息量不足');
        }

        // ---- R4 详情无排版（非空且分段 <2）
        if ($plain['content'] !== '' && $paragraphs < 2) {
            $issues[] = $this->issue('R4_NO_LAYOUT', '整段 ' . $detailLen . ' 字连在一起，建议按「基本信息 / 卖点 / 储存 / 适用门店」分成 3–5 段');
        }

        // ---- R6 优势/适合门店/推荐做法有缺项
        $extMissing = [];
        foreach (['advantage', 'fit_store', 'recommend'] as $k) {
            if (trim($seg[$k]) === '') {
                $extMissing[] = self::LABELS[$k];
            }
        }
        if ($extMissing) {
            $issues[] = $this->issue('R6_EXT3_MISSING', '还缺 ' . implode('、', $extMissing));
        }

        // ---- R7 详情 = 卖点原文照抄
        if ($eqInfo) {
            $issues[] = $this->issue('R7_DETAIL_EQ_INFO', '详情和一句话卖点是同一段文字，详情应承载更多信息');
        }

        // ---- R9 错别字（28 条硬错字；只进 issues/typos，不扣分）
        $typos = $this->scanTypos($seg, $plain, $productName);
        if ($typos) {
            $first = $typos[0];
            $issues[] = $this->issue('R9_TYPO', '发现疑似错别字：' . $first['wrong'] . ' → ' . $first['right']
                . (count($typos) > 1 ? '（共 ' . count($typos) . ' 处）' : ''));
        }

        // ---- R10 中英文标点混用（中文正文里用了半角 , . : ; ! ? ( )）
        $punctHits = self::punctMixCount($plain);
        if ($punctHits > 0) {
            $issues[] = $this->issue('R10_PUNCT_MIX', '中文里混用了半角标点（如 , . : ; ! ? ），建议统一用中文标点');
        }

        // ---- R12 重复句（同一句在详情里出现 ≥2 次）
        $repeat = self::repeatSentences($plain['content']);
        if ($repeat) {
            $issues[] = $this->issue('R12_REPEAT', '有重复的句子：「' . $repeat[0] . '」出现了 ' . $repeat[1] . ' 次');
        }

        $score = $this->score($seg, $detailLen, $paragraphs, $infoLen, $eqInfo);

        return [
            'pass' => $score >= self::PASS_SCORE,
            'score' => $score,
            'grade' => self::grade($score),
            'issues' => $issues,
            'typos' => $typos,
            'metrics' => [
                'content_len' => $detailLen,
                'content_paragraphs' => $paragraphs,
                'store_info_len' => $infoLen,
                'detail_eq_info' => $eqInfo,
                'has_html' => (bool)preg_match('/<[a-zA-Z\/][^>]*>/', (string)($segments['content'] ?? '')),
                'punct_mix' => $punctHits,
                'repeat_sentence' => $repeat ? $repeat[0] : '',
                'seg_filled' => array_map(static function ($v) {
                    return trim((string)$v) !== '' ? 1 : 0;
                }, $seg),
                'missing_fields' => array_keys(array_filter(self::FIELDS, static function ($k) use ($seg) {
                    return trim($seg[$k]) === '';
                })),
                'rule_version' => self::RULE_VERSION,
            ],
        ];
    }

    // ==================================================================
    // 打分（0-100，纯规则）
    // ==================================================================

    /**
     * 五段齐全 40（每段 8）
     * + 详情充实度 25（0 字 0 / 1-79 字 8 / 80-199 字 16 / 200-499 字 22 / >=500 字 25）
     * + 详情排版 20（0 段 0 / 1 段 4 / 2 段 11 / 3-4 段 17 / >=5 段 20）
     * + 卖点质量 8（空 0 / 1-11 字 3 / >=12 字 8）
     * + 文案独立性 7（详情=卖点 0 / 否则 7）
     */
    private function score(array $seg, int $detailLen, int $paragraphs, int $infoLen, bool $eqInfo): int
    {
        $s = 0;
        foreach (self::FIELDS as $k) {
            if (trim($seg[$k]) !== '') {
                $s += 8;
            }
        }

        if ($detailLen <= 0) {
            $s += 0;
        } elseif ($detailLen < 80) {
            $s += 8;
        } elseif ($detailLen < 200) {
            $s += 16;
        } elseif ($detailLen < 500) {
            $s += 22;
        } else {
            $s += 25;
        }

        if ($paragraphs <= 0) {
            $s += 0;
        } elseif ($paragraphs === 1) {
            $s += 4;
        } elseif ($paragraphs === 2) {
            $s += 11;
        } elseif ($paragraphs <= 4) {
            $s += 17;
        } else {
            $s += 20;
        }

        if ($infoLen <= 0) {
            $s += 0;
        } elseif ($infoLen < self::INFO_MIN_LEN) {
            $s += 3;
        } else {
            $s += 8;
        }

        $s += $eqInfo ? 0 : 7;

        return max(0, min(100, (int)$s));
    }

    public static function grade(int $score): string
    {
        if ($score >= 90) {
            return 'A';
        }
        if ($score >= 75) {
            return 'B';
        }
        if ($score >= 60) {
            return 'C';
        }
        return 'D';
    }

    public static function gradeText(string $grade): string
    {
        $map = ['A' => '内容优秀', 'B' => '内容良好', 'C' => '内容偏弱', 'D' => '内容不达标'];
        return $map[$grade] ?? '待检查';
    }

    /** issues 摘要（通知/列表用；≤3 条，超出的写"等 N 项"） */
    public static function issueSummary(array $issues, int $max = 3): string
    {
        $titles = [];
        foreach ($issues as $it) {
            $t = (string)($it['label'] ?? '');
            if ($t !== '' && !in_array($t, $titles, true)) {
                $titles[] = $t;
            }
        }
        if (!$titles) {
            return '内容还有提升空间';
        }
        $more = count($titles) - $max;
        $out = implode('、', array_slice($titles, 0, $max));
        return $more > 0 ? $out . ' 等 ' . count($titles) . ' 项' : $out;
    }

    // ==================================================================
    // 文本工具（HTML 归一 / 长度 / 分段）
    // ==================================================================

    private function normalizeSegments(array $segments): array
    {
        $out = [];
        foreach (self::FIELDS as $k) {
            $v = $segments[$k] ?? '';
            if (is_array($v)) {
                $v = implode("\n", array_map('strval', $v));
            }
            $out[$k] = (string)$v;
        }
        return $out;
    }

    /**
     * HTML / 实体 / &nbsp; 统一转纯文本分段（换行保留）：
     *   <p> / <br> / </div> 等块级标签 → \n；strip_tags；html_entity_decode；&nbsp; → 空格。
     */
    public static function toPlain(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        $s = $raw;
        $s = (string)preg_replace('/<br\s*\/?>/i', "\n", $s);
        $s = (string)preg_replace('/<\/(p|div|li|h[1-6]|tr|section|article)>/i', "\n", $s);
        $s = (string)preg_replace('/<(p|div|li|h[1-6]|tr|section|article)[^>]*>/i', "\n", $s);
        $s = strip_tags($s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace(["\xC2\xA0", '&nbsp;'], ' ', $s);
        $s = (string)preg_replace('/[ \t\x{3000}]+/u', ' ', $s);
        $s = (string)preg_replace('/\r\n?/', "\n", $s);
        $s = (string)preg_replace('/\n[ \t]+/u', "\n", $s);
        $s = (string)preg_replace('/\n{3,}/', "\n\n", $s);
        return trim($s);
    }

    /** 纯文本长度（不计空白；中文按字计） */
    public static function charLen(string $plain): int
    {
        if ($plain === '') {
            return 0;
        }
        $compact = (string)preg_replace('/\s+/u', '', $plain);
        return (int)mb_strlen($compact, 'UTF-8');
    }

    /** 分段数 = 非空行数（`<p>`/`<br>`/换行 已归一为 \n） */
    public static function paragraphs(string $plain): int
    {
        if ($plain === '') {
            return 0;
        }
        $lines = preg_split('/\n+/', $plain) ?: [];
        $n = 0;
        foreach ($lines as $line) {
            if (trim((string)$line) !== '') {
                $n++;
            }
        }
        return $n;
    }

    /** 中英文标点混用命中数（中文相邻位置出现半角标点） */
    public static function punctMixCount(array $plain): int
    {
        $cjk = '\x{4e00}-\x{9fa5}';
        $n = 0;
        foreach (['content', 'store_info', 'advantage', 'fit_store', 'recommend'] as $k) {
            $t = (string)($plain[$k] ?? '');
            if ($t === '') {
                continue;
            }
            $n += (int)preg_match_all('/[' . $cjk . '][,\.:;!\?\(\)]|[,\.:;!\?\(\)][' . $cjk . ']/u', $t);
        }
        return $n;
    }

    /**
     * 重复句检测：按 。！？!?；; 与换行切句，长度 >=8 且原样出现 ≥2 次即算重复。
     * 只做「完全一致」判定（零误报优先）。
     *
     * @return array{0:string,1:int}|null [句子, 次数]
     */
    public static function repeatSentences(string $plain): ?array
    {
        if ($plain === '') {
            return null;
        }
        $parts = preg_split('/[。！？!?；;\n]+/u', $plain) ?: [];
        $seen = [];
        foreach ($parts as $p) {
            $t = trim((string)preg_replace('/\s+/u', '', $p));
            if (mb_strlen($t, 'UTF-8') < 8) {
                continue;
            }
            $seen[$t] = ($seen[$t] ?? 0) + 1;
            if ($seen[$t] >= 2) {
                return [mb_substr($t, 0, 24, 'UTF-8'), $seen[$t]];
            }
        }
        return null;
    }

    // ==================================================================
    // 错别字扫描
    // ==================================================================

    /**
     * @param array $seg   原始五段
     * @param array $plain 纯文本五段
     * @return array<int,array{wrong:string,right:string,where:string,context:string}>
     */
    private function scanTypos(array $seg, array $plain, string $productName): array
    {
        $hits = [];
        $texts = [];
        foreach (self::FIELDS as $k) {
            $texts[$k] = $plain[$k] !== '' ? $plain[$k] : self::toPlain($seg[$k]);
        }
        $texts['product_name'] = trim($productName);

        foreach ($this->typos as $wrong => $right) {
            if (!is_string($wrong) || $wrong === '' || !is_string($right) || $right === '') {
                continue;
            }
            foreach ($texts as $where => $text) {
                if ($text === '' || mb_strpos($text, $wrong, 0, 'UTF-8') === false) {
                    continue;
                }
                $pos = (int)mb_strpos($text, $wrong, 0, 'UTF-8');
                $start = max(0, $pos - 10);
                $ctx = mb_substr($text, $start, mb_strlen($wrong, 'UTF-8') + 20, 'UTF-8');
                $hits[] = [
                    'wrong' => $wrong,
                    'right' => $right,
                    'where' => $where === 'product_name' ? 'store_name' : $where,
                    'context' => $ctx,
                ];
                if (count($hits) >= 10) {
                    return $hits;
                }
            }
        }
        return $hits;
    }

    private function issue(string $code, string $detail): array
    {
        return [
            'code' => $code,
            'label' => self::CODES[$code] ?? '内容可以更好',
            'severity' => self::SEVERITY[$code] ?? 'low',
            'detail' => $detail,
        ];
    }
}
