<?php
// +----------------------------------------------------------------------
// | 每食达 · 商品驳回修正助手（W4）· 规则引擎（纯逻辑，不依赖框架/不调模型）
// | 真源：data/product_fix_rules.json（关键词 -> 字段/锚点/话术/清单）。
// | 原则：规则优先、永不编造；模型只做润色（见 AiProductFixPolicy::parsePolish）。
// | 边界：只读事实包；不写任何业务表；输出文本全部脱敏。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class AiProductFixRules
{
    /** @var array|null */
    private static $spec = null;

    public static function version()
    {
        $spec = self::spec();
        return (string)($spec['version'] ?? 'rule-product-fix-20261215-v1');
    }

    public static function disclaimer()
    {
        $spec = self::spec();
        return (string)($spec['disclaimer'] ?? 'AI 建议，请核对；AI 不会自动修改商品，也不会自动提交审核。');
    }

    public static function degradeText($key)
    {
        $spec = self::spec();
        $map = is_array($spec['degrade'] ?? null) ? $spec['degrade'] : [];
        $default = (string)($map['default'] ?? 'AI 润色暂不可用，已展示规则建议（同样可照做）。');
        return (string)($map[(string)$key] ?? $default);
    }

    public static function maxAdvice()
    {
        $spec = self::spec();
        return max(1, (int)($spec['max_advice'] ?? 3));
    }

    /** 载入规则真源（异常/缺失时回退到内置最小规则，保证降级可用、永不 500） */
    public static function spec()
    {
        if (self::$spec !== null) return self::$spec;
        $file = __DIR__ . '/data/product_fix_rules.json';
        $raw = is_file($file) ? @file_get_contents($file) : '';
        $spec = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($spec) || empty($spec['causes']) || !is_array($spec['causes'])) {
            $spec = self::fallbackSpec();
        }
        self::$spec = $spec;
        return self::$spec;
    }

    /** 单测/演练可重置内存缓存（改规则文件后） */
    public static function resetSpec()
    {
        self::$spec = null;
    }

    private static function fallbackSpec()
    {
        return [
            'version' => 'rule-product-fix-fallback',
            'max_advice' => 3,
            'disclaimer' => 'AI 建议，请核对；AI 不会自动修改商品，也不会自动提交审核。',
            'checklist_tail' => ['已对照平台驳回原因原文逐项修改', '修改后回本页点「提交审核」重新提交；审核通过后自动上架'],
            'summary' => [
                'normal' => '平台驳回原因涉及 {n} 类问题（{labels}）；请按建议逐项修改后重新提交审核。',
                'more' => '另有 {n} 项问题未展开（{extra}），请对照驳回原因原文一并核对。',
                'empty' => '平台未填写具体驳回原因，已按常见审核项给出自查清单；请逐项核对后重新提交审核。',
                'other' => '平台驳回原因未命中具体类别；已按常见审核项给出核对清单，请对照原文逐项核对后重新提交审核。',
            ],
            'degrade' => [
                'default' => 'AI 润色暂不可用，已展示规则建议（同样可照做）。',
                'rate_limit' => '请求较频繁，已先展示规则建议，可稍后重试 AI 润色。',
                'payload_unsafe' => '为保护隐私，本次未调用模型，已展示规则建议。',
            ],
            'causes' => [
                [
                    'key' => 'other', 'label' => '其他/综合核对', 'severity' => 'mid', 'priority' => 900,
                    'fallback' => true, 'keywords' => [],
                    'target' => ['page' => 'edit', 'field' => '', 'anchor' => 'info'],
                    'issue' => '驳回原因未命中具体类别，需逐项核对',
                    'why' => '平台驳回原因：{reason_short}；未匹配到单一字段，可能涉及多项或需人工判断。',
                    'how' => '先看驳回原因原文，再按下方清单逐项核对商品信息、主图、规格价格、包装合规、详情与视频；修改后点「提交审核」重新提交。',
                    'checklist' => '已对照平台驳回原因原文逐项核对并修改',
                ],
                [
                    'key' => 'unknown', 'label' => '原因未填写', 'severity' => 'mid', 'priority' => 999,
                    'empty' => true, 'keywords' => [],
                    'target' => ['page' => 'edit', 'field' => '', 'anchor' => 'info'],
                    'issue' => '平台未填写具体驳回原因',
                    'why' => '驳回原因一栏为空，无法定位具体字段；请先联系平台客服确认，或按常见审核项自查。',
                    'how' => '按下方清单逐项自查商品信息、主图、规格价格、包装合规、详情与视频；修改后重新提交审核。',
                    'checklist' => '已按常见审核项完成自查（或已向平台客服确认驳回原因）',
                ],
            ],
        ];
    }

    private static function causes()
    {
        $spec = self::spec();
        $causes = array_values((array)($spec['causes'] ?? []));
        usort($causes, function ($a, $b) {
            return ((int)($a['priority'] ?? 500)) <=> ((int)($b['priority'] ?? 500));
        });
        return $causes;
    }

    private static function causeByFlag($flag)
    {
        foreach (self::causes() as $c) {
            if (!empty($c[$flag])) return $c;
        }
        $all = self::causes();
        return $all ? $all[0] : null;
    }

    private static function causeByKey($key)
    {
        foreach (self::causes() as $c) {
            if ((string)($c['key'] ?? '') === (string)$key) return $c;
        }
        return null;
    }

    /**
     * 规则匹配：驳回原因 -> 命中的问题类别（按优先级，最多 max_advice 条展开）。
     * 不调用模型；结果即最终降级底座。
     * @param string $reason 原始驳回原因（内部先脱敏）
     * @param array $facts buildFacts() 结果（可为空数组）
     * @return array{empty_reason:bool,primary:string,primary_label:string,advice:array,checklist:array,summary:string,cause_keys:array,all_cause_keys:array,extra_labels:array}
     */
    public static function mapReason($reason, array $facts = [])
    {
        $spec = self::spec();
        $clean = trim(AiProductFixFactsBuilder::redactText((string)$reason, 200));
        $empty = ($clean === '');

        $matched = [];
        if ($empty) {
            $unknown = self::causeByFlag('empty');
            if ($unknown) $matched[] = $unknown;
        } else {
            foreach (self::causes() as $c) {
                if (!empty($c['fallback']) || !empty($c['empty'])) continue;
                foreach ((array)($c['keywords'] ?? []) as $kw) {
                    $kw = (string)$kw;
                    if ($kw !== '' && stripos($clean, $kw) !== false) {
                        $matched[] = $c;
                        break;
                    }
                }
            }
            if (!$matched) {
                $other = self::causeByFlag('fallback');
                if ($other) $matched[] = $other;
            }
        }

        $max = self::maxAdvice();
        $adviceCauses = array_slice($matched, 0, $max);
        $extraCauses = array_slice($matched, $max);
        $vars = self::vars($facts, $clean);

        $advice = [];
        $checklist = [];
        foreach ($adviceCauses as $c) {
            $target = is_array($c['target'] ?? null) ? $c['target'] : [];
            if (empty($target['page'])) $target['page'] = 'edit';
            if (!isset($target['field'])) $target['field'] = '';
            if (!isset($target['anchor'])) $target['anchor'] = 'info';
            $advice[] = [
                'id' => (string)$c['key'],
                'issue' => self::render((string)$c['issue'], $vars),
                'why' => self::render((string)$c['why'], $vars),
                'how' => self::render((string)$c['how'], $vars),
                'target' => $target,
                'severity' => self::normSeverity($c['severity'] ?? 'mid'),
                'auto_fixable' => false,
                'source' => 'rule',
            ];
            $checklist[] = self::render((string)($c['checklist'] ?? ''), $vars);
        }

        $allKeys = array_values(array_map(function ($c) {
            return (string)$c['key'];
        }, $matched));
        $causeKeys = array_values(array_map(function ($c) {
            return (string)$c['key'];
        }, $adviceCauses));
        $extraLabels = array_values(array_map(function ($c) {
            return (string)$c['label'];
        }, $extraCauses));

        $isFallback = count($matched) === 1 && !empty($matched[0]['fallback']);
        $isUnknown = count($matched) === 1 && !empty($matched[0]['empty']);
        $summaryTpl = is_array($spec['summary'] ?? null) ? $spec['summary'] : [];
        if ($isUnknown) {
            $summary = (string)($summaryTpl['empty'] ?? '');
        } elseif ($isFallback) {
            $summary = (string)($summaryTpl['other'] ?? '');
        } else {
            $labels = array_values(array_map(function ($c) {
                return (string)$c['label'];
            }, $adviceCauses));
            $summary = strtr((string)($summaryTpl['normal'] ?? ''), [
                '{n}' => (string)count($adviceCauses),
                '{labels}' => implode('、', $labels),
            ]);
            if ($extraLabels) {
                $summary .= strtr((string)($summaryTpl['more'] ?? ''), [
                    '{n}' => (string)count($extraLabels),
                    '{extra}' => implode('、', $extraLabels),
                ]);
            }
        }

        if ($extraLabels) {
            $checklist[] = '驳回原因还涉及「' . implode('、', $extraLabels) . '」，请对照原文一并核对';
        }
        foreach ((array)($spec['checklist_tail'] ?? []) as $tail) {
            $checklist[] = (string)$tail;
        }

        $primary = $adviceCauses ? $adviceCauses[0] : (self::causeByFlag('fallback') ?: ['key' => 'other', 'label' => '其他/综合核对']);

        return [
            'empty_reason' => $empty,
            'primary' => (string)($primary['key'] ?? 'other'),
            'primary_label' => (string)($primary['label'] ?? '其他/综合核对'),
            'advice' => $advice,
            'checklist' => array_values(array_filter($checklist, function ($v) {
                return $v !== '';
            })),
            'summary' => trim($summary),
            'cause_keys' => $causeKeys,
            'all_cause_keys' => $allKeys,
            'extra_labels' => $extraLabels,
        ];
    }

    /** 主问题类别（用于同因聚类） */
    public static function primaryCause($reason)
    {
        $clean = trim(AiProductFixFactsBuilder::redactText((string)$reason, 200));
        if ($clean === '') {
            $c = self::causeByFlag('empty');
            return ['key' => (string)($c['key'] ?? 'unknown'), 'label' => (string)($c['label'] ?? '原因未填写')];
        }
        foreach (self::causes() as $c) {
            if (!empty($c['fallback']) || !empty($c['empty'])) continue;
            foreach ((array)($c['keywords'] ?? []) as $kw) {
                $kw = (string)$kw;
                if ($kw !== '' && stripos($clean, $kw) !== false) {
                    return ['key' => (string)$c['key'], 'label' => (string)$c['label']];
                }
            }
        }
        $c = self::causeByFlag('fallback');
        return ['key' => (string)($c['key'] ?? 'other'), 'label' => (string)($c['label'] ?? '其他/综合核对')];
    }

    /**
     * 当前商品的「同因驳回」提示（不批量改；仅提示）。
     * @param array $allRejected [{id,name,reason}] 当前商户全部驳回商品（含当前商品）
     * @param int $productId 当前商品 ID
     * @param string $reason 当前商品原始驳回原因
     */
    public static function sameCause(array $allRejected, $productId, $reason)
    {
        $primary = self::primaryCause($reason);
        $others = [];
        foreach ($allRejected as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id <= 0 || $id === (int)$productId) continue;
            $p = self::primaryCause((string)($row['reason'] ?? ''));
            if ($p['key'] === $primary['key']) {
                $others[] = [
                    'id' => $id,
                    'name' => AiProductFixFactsBuilder::redactText((string)($row['name'] ?? ''), 40),
                ];
            }
        }
        $n = count($others);
        $hint = $n > 0
            ? ('还有 ' . $n . ' 件同因驳回（' . $primary['label'] . '），可在「已驳回」列表逐件修改')
            : '';
        return [
            'cause_key' => $primary['key'],
            'cause_label' => $primary['label'],
            'count' => 1 + $n,
            'others_count' => $n,
            'others' => array_slice($others, 0, 20),
            'hint' => $hint,
        ];
    }

    /**
     * 同因聚类（product-fix-summary 用）：按主问题类别聚合；不做批量改。
     * @param array $products [{id,name,reason}]
     */
    public static function cluster(array $products)
    {
        $groups = [];
        foreach ($products as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id <= 0) continue;
            $p = self::primaryCause((string)($row['reason'] ?? ''));
            $k = $p['key'];
            if (!isset($groups[$k])) {
                $c = self::causeByKey($k);
                $groups[$k] = [
                    'cause_key' => $k,
                    'cause_label' => $p['label'],
                    'priority' => (int)($c['priority'] ?? 500),
                    'count' => 0,
                    'product_ids' => [],
                    'products' => [],
                ];
            }
            $groups[$k]['count']++;
            $groups[$k]['product_ids'][] = $id;
            $groups[$k]['products'][] = [
                'id' => $id,
                'name' => AiProductFixFactsBuilder::redactText((string)($row['name'] ?? ''), 40),
            ];
        }
        $clusters = array_values($groups);
        usort($clusters, function ($a, $b) {
            if ($a['count'] !== $b['count']) return $b['count'] <=> $a['count'];
            return $a['priority'] <=> $b['priority'];
        });
        foreach ($clusters as &$c) {
            $c['hint'] = '共 ' . $c['count'] . ' 件同因驳回（' . $c['cause_label'] . '），可按同一套建议逐件修改；需逐件人工确认，不会批量改';
            unset($c['priority']);
        }
        unset($c);
        return ['clusters' => $clusters, 'total' => array_sum(array_map(function ($c) {
            return (int)$c['count'];
        }, $clusters))];
    }

    /** 话术变量（全部来自真实商品字段；缺失写「未填写/无」，不编造） */
    public static function vars(array $facts, $cleanReason)
    {
        $p = is_array($facts['product'] ?? null) ? $facts['product'] : [];
        $c = is_array($p['compliance'] ?? null) ? $p['compliance'] : [];
        $cateLabel = (string)($p['cate']['label'] ?? '');
        $licenseNo = (string)($c['license_no'] ?? '');
        $missing = (array)($c['missing'] ?? []);
        $keyword = (string)($p['keyword'] ?? '');
        return [
            '{cate_label}' => $cateLabel !== '' ? $cateLabel : '未填写',
            '{image_count}' => (string)(int)($p['image_count'] ?? 0),
            '{title_len}' => (string)(isset($p['name_len']) ? (int)$p['name_len'] : AiProductFixFactsBuilder::uLen((string)($p['name'] ?? ''))),
            '{title}' => AiProductFixFactsBuilder::uCut((string)($p['name'] ?? ''), 20),
            '{price}' => (string)($p['price'] ?? '0.00'),
            '{license_no}' => $licenseNo !== '' ? $licenseNo : '未填写',
            '{import_text}' => !empty($c['is_import']) ? '进口商品需补报关单/入境货物检验检疫证明' : '国产商品无需进口单证',
            '{missing}' => $missing ? implode('、', $missing) : '无',
            '{content_len}' => (string)(int)($p['content_len'] ?? 0),
            '{video_text}' => !empty($p['has_video']) ? '当前已有视频' : '当前未上传视频',
            '{keyword_text}' => $keyword !== '' ? $keyword : '未填写',
            '{stock}' => (string)(int)($p['stock'] ?? 0),
            '{reason_short}' => $cleanReason !== '' ? AiProductFixFactsBuilder::uCut($cleanReason, 60) : '未填写',
        ];
    }

    private static function render($tpl, array $vars)
    {
        $out = strtr((string)$tpl, $vars);
        return trim($out);
    }

    public static function normSeverity($sev)
    {
        $sev = strtolower((string)$sev);
        return in_array($sev, ['high', 'mid', 'low'], true) ? $sev : 'mid';
    }
}
