<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台 AI 扩展助手（Wave 2）· 商品批量导入纠错（只读）
// |
// | 边界：
// |   - 不写商品/不写导入任务/不执行导入；只调用 ProductImportService::validateRows()（纯校验、只读）
// |     或使用调用方传入的预校验结果行；
// |   - 逐行中文原因 + 确定性修正建议 + 可下载修正示例 CSV（19 列模板，UTF-8 BOM）；
// |     无法确定的字段不臆造（保留原值并列入「需人工处理」）；
// |   - AI 只做解释/归类/建议；CSV 与修正值全部由确定性 fixer 生成，不采用模型给的价格/图片等数值；
// |   - 送给模型的事实不含图片 URL / 价格表原文图片链接 / 用户隐私；最多分析 20 行（失败行优先）。
// | 校验口径与 ProductImportService 完全一致：10 项必填、分类层级、数字/枚举、档位价、图片 URL、文本长度。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

use app\common\services\meishida\ProductImportService;
use think\facade\Db;

class AdminExtImportRules
{
    const MAX_ROWS_INPUT = 500;
    const MAX_ANALYZE = 20;

    const FIELD_LABELS = [
        'store_name' => '商品名', 'l1_code' => '一级分类code', 'l2_code' => '二级分类code',
        'spec_model' => '规格', 'net_content' => '净含量', 'glaze_rate' => '包冰率(%)',
        'process_state' => '加工状态', 'storage_temp' => '储存方式', 'shelf_life' => '保质期',
        'box_spec' => '箱规(件/箱)', 'once_min_count' => '起订量',
        'price_wholesale' => '档位价-二批(元)', 'price_chain' => '档位价-连锁(元)',
        'price_restaurant' => '档位价-餐饮门店(元)', 'price_canteen' => '档位价-食堂(元)',
        'image' => '主图URL', 'detail_images' => '详情图URL', 'origin' => '产地', 'brand_name' => '品牌',
    ];
    const LABEL_FIELDS = [
        '商品名' => 'store_name', '一级分类code' => 'l1_code', '二级分类code' => 'l2_code', '规格' => 'spec_model',
        '净含量' => 'net_content', '包冰率' => 'glaze_rate', '加工状态' => 'process_state', '储存方式' => 'storage_temp',
        '保质期' => 'shelf_life', '箱规' => 'box_spec', '起订量' => 'once_min_count',
        '一级分类' => 'l1_code', '二级分类' => 'l2_code', '主图URL' => 'image', '详情图URL' => 'detail_images',
        '产地' => 'origin', '品牌' => 'brand_name',
    ];
    const TEXT_LIMITS = ['store_name' => 60, 'spec_model' => 40, 'net_content' => 64, 'shelf_life' => 64, 'origin' => 64, 'brand_name' => 64];
    const PRICE_FIELDS = ['price_wholesale' => '二批', 'price_chain' => '连锁', 'price_restaurant' => '餐饮门店', 'price_canteen' => '食堂'];
    const HEADER_ORDER = [
        'store_name', 'l1_code', 'l2_code', 'spec_model', 'net_content', 'glaze_rate',
        'process_state', 'storage_temp', 'shelf_life', 'box_spec', 'once_min_count',
        'price_wholesale', 'price_chain', 'price_restaurant', 'price_canteen',
        'image', 'detail_images', 'origin', 'brand_name',
    ];

    // ================================================================ 入口

    /**
     * @param array $context ['rows'=>array]（已由服务层归一；元素可为原始 CSV 行或预校验结果行）
     * @return array facts
     * @throws AiExtException 400/500
     */
    public static function importFacts(array $context): array
    {
        $rows = $context['rows'] ?? null;
        if (is_string($rows) && trim($rows) !== '') {
            $decoded = json_decode($rows, true);
            $rows = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($rows) || !$rows) {
            throw new AiExtException('请提供待分析的导入行（rows）', 400, 'bad_input');
        }
        if (count($rows) > self::MAX_ROWS_INPUT) {
            throw new AiExtException('单次最多分析 ' . self::MAX_ROWS_INPUT . ' 行，请缩小范围后重试', 400, 'bad_input');
        }
        $rows = array_values($rows);
        $inputCount = count($rows);

        $cats = self::loadCategories();
        $rawRows = [];
        $precheckRows = [];
        foreach ($rows as $i => $r) {
            if (!is_array($r)) {
                $rawRows[] = ['__line' => $i + 2, 'store_name' => ''];
                continue;
            }
            $pre = isset($r['errors']) || isset($r['warnings']) || isset($r['data']);
            if ($pre) {
                $precheckRows[] = $r;
            } else {
                $rawRows[] = $r;
            }
        }

        // 原始行：调用生产同源校验（只读）
        $validated = [];
        if ($rawRows) {
            try {
                $svc = app()->make(ProductImportService::class);
                $res = $svc->validateRows($rawRows);
                $validated = (array)($res['rows'] ?? []);
            } catch (\InvalidArgumentException $e) {
                throw new AiExtException($e->getMessage(), 400, 'bad_input');
            } catch (\Throwable $e) {
                // 分类表/校验依赖不可用时仍尽量按传入 errors 处理
                if (!$precheckRows) {
                    throw new AiExtException('导入校验服务暂不可用，请稍后重试或人工修正', 500, 'data_error');
                }
            }
        }

        $normalized = [];
        $rawIdx = 0;
        foreach ($rows as $i => $r) {
            $isPre = is_array($r) && (isset($r['errors']) || isset($r['warnings']) || isset($r['data']));
            if ($isPre) {
                $line = (int)($r['line'] ?? ($i + 2));
                $data = is_array($r['data'] ?? null) ? $r['data'] : [];
                $fields = self::fieldsFromPrecheck($r, $data);
                $errors = self::cleanList($r['errors'] ?? [], 30);
                $warnings = self::cleanList($r['warnings'] ?? [], 30);
                $status = (string)($r['status'] ?? (($errors !== []) ? 'fail' : ($warnings !== [] ? 'warn' : 'pass')));
                $storeName = (string)($r['store_name'] ?? ($fields['store_name'] ?? ''));
                $normalized[] = ['line' => $line, 'store_name' => $storeName, 'status' => $status, 'action' => (string)($r['action'] ?? ''), 'errors' => $errors, 'warnings' => $warnings, 'fields' => $fields, 'provided' => true];
            } else {
                $v = $validated[$rawIdx] ?? null;
                $rawIdx++;
                $raw = is_array($r) ? $r : [];
                $line = (int)($raw['__line'] ?? ($i + 2));
                $fields = self::mapRawFields($raw);
                if (is_array($v)) {
                    $errors = self::cleanList($v['errors'] ?? [], 30);
                    $warnings = self::cleanList($v['warnings'] ?? [], 30);
                    $status = (string)($v['status'] ?? 'pass');
                    $storeName = (string)($v['store_name'] ?? $fields['store_name']);
                    $action = (string)($v['action'] ?? '');
                } else {
                    $errors = ['未能在服务端完成校验（校验服务不可用），请稍后重试'];
                    $warnings = [];
                    $status = 'fail';
                    $storeName = (string)$fields['store_name'];
                    $action = '';
                }
                $normalized[] = ['line' => $line, 'store_name' => $storeName, 'status' => $status, 'action' => $action, 'errors' => $errors, 'warnings' => $warnings, 'fields' => $fields, 'provided' => false];
            }
        }
        usort($normalized, function ($a, $b) { return $a['line'] <=> $b['line']; });

        // 优先级：fail → warn → pass；仅分析 fail/warn，最多 MAX_ANALYZE 行
        $ordered = [];
        foreach (['fail', 'warn', 'pass'] as $st) {
            foreach ($normalized as $n) {
                if ($n['status'] === $st) $ordered[] = $n;
            }
        }
        $analyzed = [];
        $unfixableCount = 0;
        $fixCount = 0;
        foreach ($ordered as $n) {
            if ($n['status'] === 'pass') continue;
            if (count($analyzed) >= self::MAX_ANALYZE) break;
            $fix = self::fixRow($n['fields'], $n['errors'], $n['warnings'], $cats);
            $fixCount += count($fix['fixes']);
            if ($fix['remaining']) $unfixableCount++;
            $n['fix'] = $fix;
            $analyzed[] = $n;
        }
        $abnormalTotal = 0;
        $failTotal = 0;
        $warnTotal = 0;
        $passTotal = 0;
        foreach ($normalized as $n) {
            if ($n['status'] === 'fail') { $failTotal++; $abnormalTotal++; }
            elseif ($n['status'] === 'warn') { $warnTotal++; $abnormalTotal++; }
            else $passTotal++;
        }

        // 修正示例 CSV（纯 19 列模板，UTF-8 BOM；可直接重新上传预校验）
        $csvRows = [];
        $draftRows = [];
        foreach ($analyzed as $n) {
            $csvRows[] = $n['fix']['fields'];
            $draftRows[] = [
                'line' => $n['line'],
                'store_name' => AdminExtRules::s($n['store_name'], 60),
                'action' => $n['action'],
                'errors' => $n['errors'],
                'warnings' => $n['warnings'],
                'fixes' => $n['fix']['fixes'],
                'remaining_errors' => $n['fix']['remaining'],
                'auto_fixable' => $n['fix']['fixes'] !== [],
                'has_unfixable' => $n['fix']['remaining'] !== [],
            ];
        }
        $csv = self::buildCsv($csvRows);

        // 给模型的事实行（去 URL、去 CSV、保留中文原因与修正说明）
        $aiRows = [];
        foreach ($analyzed as $n) {
            $fs = $n['fields'];
            $prices = [];
            foreach (self::PRICE_FIELDS as $pf => $pl) {
                if (($fs[$pf] ?? '') !== '') $prices[$pl] = (string)$fs[$pf];
            }
            $aiRows[] = [
                '行号' => $n['line'],
                '商品名' => AdminExtRules::s($n['store_name'], 60),
                '状态' => $n['status'] === 'fail' ? '校验失败' : '有警告',
                '动作' => $n['action'] === 'update' ? '库中已有同名商品（导入时按所选商户更新）' : ($n['action'] === 'create' ? '新增' : ''),
                '错误' => array_map(function ($e) { return AdminExtRules::safeText($e, 160); }, array_slice($n['errors'], 0, 6)),
                '警告' => array_map(function ($e) { return AdminExtRules::safeText($e, 120); }, array_slice($n['warnings'], 0, 4)),
                '关键字段' => [
                    '一级分类' => (string)($fs['l1_code'] ?? ''), '二级分类' => (string)($fs['l2_code'] ?? ''),
                    '规格' => (string)($fs['spec_model'] ?? ''), '净含量' => (string)($fs['net_content'] ?? ''),
                    '包冰率' => (string)($fs['glaze_rate'] ?? ''), '加工状态' => (string)($fs['process_state'] ?? ''),
                    '储存方式' => (string)($fs['storage_temp'] ?? ''), '保质期' => (string)($fs['shelf_life'] ?? ''),
                    '箱规' => (string)($fs['box_spec'] ?? ''), '起订量' => (string)($fs['once_min_count'] ?? ''),
                    '已填档位价' => $prices, '主图数量' => count(self::splitImages((string)($fs['image'] ?? ''))),
                    '详情图数量' => count(self::splitImages((string)($fs['detail_images'] ?? ''))),
                    '产地' => (string)($fs['origin'] ?? ''), '品牌' => (string)($fs['brand_name'] ?? ''),
                ],
                '已自动修正' => array_map(function ($f) {
                    return ['字段' => (string)$f['label'], '改为' => (string)$f['after'], '说明' => (string)$f['note']];
                }, $n['fix']['fixes']),
                '需人工处理' => array_map(function ($e) { return AdminExtRules::safeText($e, 140); }, array_slice($n['fix']['remaining'], 0, 6)),
            ];
        }

        $checks = [];
        $checks[] = AdminExtRules::check('scope', '分析范围', 'info',
            '输入 ' . $inputCount . ' 行；失败 ' . $failTotal . ' 行、警告 ' . $warnTotal . ' 行、通过 ' . $passTotal . ' 行；本次分析 ' . count($analyzed) . ' 行（失败优先，最多 ' . self::MAX_ANALYZE . ' 行）'
            . (($failTotal + $warnTotal) > count($analyzed) ? '；其余异常行未展开，可分批分析' : ''));
        $checks[] = AdminExtRules::check('deterministic_fix', '确定性修正', $fixCount > 0 ? 'pass' : 'info',
            '已生成 ' . $fixCount . ' 项字段修正（仅格式/枚举/长度/可推导项；价格/分类/必填缺失等不臆造，保留给人工）');
        if ($unfixableCount > 0) {
            $checks[] = AdminExtRules::check('unfixable', '需人工处理', 'warn', $unfixableCount . ' 行存在无法自动修正的问题（如必填缺失、分类不存在、档位价缺失等），请按逐行建议补充后再重新预校验');
        }
        if (($failTotal + $warnTotal) === 0) {
            $checks[] = AdminExtRules::check('all_ok', '校验结果', 'pass', '未发现失败/警告行，无需纠错');
        }
        $checks[] = AdminExtRules::check('no_import', '操作边界', 'info', '本助手不写商品、不执行导入、不写导入任务；修正示例 CSV 仅供下载后人工核对并重新上传预校验（是否导入由人工确认）');

        $risks = [];
        if ($unfixableCount > 0) $risks[] = AdminExtRules::risk('存在需人工处理项', $unfixableCount . ' 行无法自动修正：请按逐行原因补充分类/档位价/必填项后再预校验', 'medium');
        if (($failTotal + $warnTotal) > count($analyzed)) $risks[] = AdminExtRules::risk('分析行数上限', '本次仅展开前 ' . self::MAX_ANALYZE . ' 行异常；其余 ' . (($failTotal + $warnTotal) - count($analyzed)) . ' 行请分批分析', 'low');
        if ($failTotal > 0) $risks[] = AdminExtRules::risk('校验未通过', '仍有 ' . $failTotal . ' 行失败：请先修正后再执行导入（失败行导入时会被跳过）', 'medium');

        $rec = AdminExtRules::recommendation(
            ($failTotal + $unfixableCount) > 0 ? 'verify' : 'agree',
            ($failTotal > 0 || $unfixableCount > 0) ? '请下载修正示例 CSV 并补充需人工处理项，重新上传预校验通过后再导入' : '可下载修正示例 CSV 核对后重新预校验',
            0.6
        );

        $draft = [
            'fields' => [
                ['field' => 'csv', 'label' => '修正示例 CSV（19 列模板，UTF-8 BOM，可直接重新上传预校验）', 'value' => ''],
            ],
            'rows' => $draftRows,
            'csv' => [
                'filename' => '商品批量导入-修正示例-' . date('Ymd-His') . '.csv',
                'mime' => 'text/csv;charset=utf-8',
                'row_count' => count($csvRows),
                'content' => $csv,
            ],
            'note' => '仅修正可确定项（格式/枚举/长度/可推导分类等）；未自动修正的字段保留原值，请人工补齐后再导入。',
        ];

        return [
            'task' => 'admin.import',
            'domain' => 'import',
            'page' => 'product-import',
            'mode' => 'draft',
            'topic' => '商品批量导入纠错',
            'header' => [
                'columns' => ProductImportService::templateHeader(),
                'required' => ['商品名', '一级分类code', '二级分类code', '规格', '净含量', '包冰率', '加工状态', '储存方式', '保质期', '起订量'],
                'rules' => self::rulesSummary(),
            ],
            'stats' => [
                'input_rows' => $inputCount,
                'total' => $inputCount,
                'pass' => $passTotal,
                'warn' => $warnTotal,
                'invalid' => $failTotal,
                'abnormal' => $abnormalTotal,
                'analyzed' => count($analyzed),
                'truncated' => max(0, $abnormalTotal - count($analyzed)),
                'auto_fixes' => $fixCount,
                'unfixable_rows' => $unfixableCount,
            ],
            'rows' => $aiRows,
            'checks' => $checks,
            'risks' => $risks,
            'recommendation' => $rec,
            'draft' => $draft,
            'default_draft' => null,
        ];
    }

    public static function rulesSummary(): array
    {
        return [
            '10 项必填：商品名/一级分类code/二级分类code/规格/净含量/包冰率/加工状态/储存方式/保质期/起订量',
            '一级分类为 2 位数字；二级分类为 4 位数字且必须属于所选一级分类；分类须存在且启用',
            '包冰率 0–100（最多两位小数）；起订量/箱规为正整数（≥1）',
            '储存方式必须为：-18℃冷冻 / -25℃冷冻 / 冷藏 0-4℃ / 冰鲜 / 常温；加工状态不在标准枚举内仅警告',
            '至少填写一档档位价，每档 ≥0.01 元且最多两位小数（建议四档都填）',
            '主图/详情图 URL 须以 http(s):// 或 / 开头；主图最多 3 张、详情图最多 9 张，主图+详情图总长度有限制',
            '文本长度：商品名≤60、规格≤40、净含量≤64、保质期≤64、产地≤64、品牌≤64 字',
            '保质期建议写法：如 12个月；库中同名商品导入时按所选商户更新（不新建重复商品）',
        ];
    }

    // ================================================================ 行/字段归一

    private static function loadCategories(): array
    {
        try {
            $rows = Db::table('msd_cate_def')->field('code,parent_code,name,tier,status')->select()->toArray();
            $map = [];
            foreach ($rows as $r) $map[(string)$r['code']] = $r;
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function cleanList($list, int $max = 30): array
    {
        if (!is_array($list)) return [];
        $out = [];
        foreach ($list as $e) {
            if (!is_scalar($e)) continue;
            $s = AdminExtRules::safeText((string)$e, 240);
            if ($s !== '') $out[] = $s;
            if (count($out) >= $max) break;
        }
        return $out;
    }

    private static function splitImages(string $v): array
    {
        if (trim($v) === '') return [];
        $parts = preg_split('/[|｜]/u', $v);
        return array_values(array_filter(array_map('trim', is_array($parts) ? $parts : []), function ($x) { return $x !== ''; }));
    }

    /** 表头归一（与 ProductImportService 同规则） */
    private static function normKey(string $raw): string
    {
        $raw = str_replace(["\xEF\xBB\xBF", ' ', "\t", "\r", "\n", '　'], '', $raw);
        $raw = strtr($raw, ['（' => '(', '）' => ')', '：' => ':', '／' => '/', '＊' => '*']);
        return mb_strtolower($raw, 'UTF-8');
    }

    /** 原始行 → 19 字段（支持中文表头别名/内部键/大小写） */
    private static function mapRawFields(array $raw): array
    {
        $alias = [];
        foreach (ProductImportService::HEADER_ALIASES as $k => $v) $alias[self::normKey((string)$k)] = $v;
        $out = array_fill_keys(self::HEADER_ORDER, '');
        foreach ($raw as $k => $v) {
            if ((string)$k === '__line') continue;
            $key = (string)$k;
            $mapped = '';
            if (in_array($key, self::HEADER_ORDER, true)) $mapped = $key;
            else {
                $nk = self::normKey($key);
                if (isset($alias[$nk])) $mapped = $alias[$nk];
            }
            if ($mapped === '') continue;
            if (is_array($v)) $v = implode('|', array_map(function ($x) { return is_scalar($x) ? trim((string)$x) : ''; }, $v));
            $s = trim((string)$v);
            $s = preg_replace('/[\x00-\x1F\x7F]+/u', '', $s);
            $out[$mapped] = (string)$s;
        }
        foreach (['glaze_rate'] as $k) {
            $out[$k] = trim(str_replace(['%', '％'], '', (string)$out[$k]));
        }
        return $out;
    }

    /** 预校验结果行（含 data）→ 19 字段 */
    private static function fieldsFromPrecheck(array $r, array $data): array
    {
        $out = array_fill_keys(self::HEADER_ORDER, '');
        $map = [
            'store_name' => 'store_name', 'l1_code' => 'cate_l1', 'l2_code' => 'cate_l2', 'spec_model' => 'spec_model',
            'net_content' => 'net_content', 'glaze_rate' => 'glaze_rate', 'process_state' => 'process_state',
            'storage_temp' => 'storage_temp', 'shelf_life' => 'shelf_life', 'box_spec' => 'box_spec',
            'once_min_count' => 'once_min_count', 'origin' => 'origin', 'brand_name' => 'brand_name',
        ];
        foreach ($map as $fk => $dk) {
            if (isset($data[$dk]) && is_scalar($data[$dk])) $out[$fk] = trim((string)$data[$dk]);
        }
        $prices = is_array($data['prices'] ?? null) ? $data['prices'] : [];
        foreach (self::PRICE_FIELDS as $pf => $pl) {
            $type = substr($pf, 6);
            if (isset($prices[$type]) && is_scalar($prices[$type])) $out[$pf] = (string)$prices[$type];
        }
        if (is_array($data['main_images'] ?? null)) $out['image'] = implode('|', array_map('strval', $data['main_images']));
        if (is_array($data['detail_images'] ?? null)) $out['detail_images'] = implode('|', array_map('strval', $data['detail_images']));
        // 若入参直接带 19 字段/中文表头，以入参为准（保留原始非法值用于修正）
        $rawLike = self::mapRawFields($r);
        foreach ($rawLike as $k => $v) {
            if ($v !== '') $out[$k] = $v;
        }
        return $out;
    }

    // ================================================================ 确定性 fixer

    /**
     * @return array{fields:array,fixes:array,remaining:array}
     */
    private static function fixRow(array $fields, array $errors, array $warnings, array $cats): array
    {
        $f = $fields;
        $fixes = [];
        $remaining = [];
        $fix = function (string $field, string $after, string $note) use (&$f, &$fixes, $fields) {
            $after = (string)$after;
            $before = (string)($fields[$field] ?? '');
            if ($after === $before) return;
            $f[$field] = $after;
            $fixes[] = [
                'field' => $field,
                'label' => self::FIELD_LABELS[$field] ?? $field,
                'before' => AdminExtRules::s($before, 60),
                'after' => AdminExtRules::s($after, 60),
                'note' => $note,
            ];
        };
        $handledFields = [];

        // 主动安全规范化（即使校验未报错，也按模板规范做可推断修正；均标注请核对）
        foreach (['image', 'detail_images'] as $imgField) {
            $parts = self::splitImages((string)($f[$imgField] ?? ''));
            $changed = false;
            foreach ($parts as &$p) {
                if (strpos($p, '//') === 0 && preg_match('#^//[A-Za-z0-9.-]+\.[A-Za-z]{2,}/#', $p)) {
                    $p = 'https:' . $p;
                    $changed = true;
                }
            }
            unset($p);
            if ($changed) $fix($imgField, implode('|', $parts), '协议相对图片链接已补全为 https 协议，请核对链接可访问');
        }
        if (preg_match('/^(\d+)\s*月$/u', (string)($f['shelf_life'] ?? ''), $m)) {
            $fix('shelf_life', $m[1] . '个月', '按「数字+个月」规范写法自动修正，请核对');
        } elseif (preg_match('/^(\d+)\s*日$/u', (string)($f['shelf_life'] ?? ''), $m)) {
            $fix('shelf_life', $m[1] . '天', '按「数字+天」规范写法自动修正，请核对');
        }

        foreach ($errors as $err) {
            $matched = false;
            // 必填缺失
            if (preg_match('/^「(.+?)」必填$/u', $err, $m)) {
                $field = self::LABEL_FIELDS[$m[1]] ?? '';
                if ($field !== '') {
                    $handledFields[$field] = true;
                    $remaining[] = $err . '（请人工补充）';
                } else {
                    $remaining[] = $err;
                }
                $matched = true;
            }
            // 分类
            if (!$matched && preg_match('/一级分类code 必须是 2 位数字/u', $err)) {
                $handledFields['l1_code'] = true;
                $cand = self::cateCandidates($cats, 1);
                $remaining[] = $err . ($cand ? ('；可选一级分类：' . $cand) : '');
                $matched = true;
            }
            if (!$matched && preg_match('/一级分类code「(.+?)」不存在/u', $err, $m)) {
                $handledFields['l1_code'] = true;
                $remaining[] = $err . '；可选一级分类：' . self::cateCandidates($cats, 1);
                $matched = true;
            }
            if (!$matched && preg_match('/一级分类「(.+?)」已停用/u', $err, $m)) {
                $handledFields['l1_code'] = true;
                $remaining[] = $err . '；请改用启用的分类：' . self::cateCandidates($cats, 1);
                $matched = true;
            }
            if (!$matched && preg_match('/分类code「(.+?)」不是一级分类/u', $err, $m)) {
                $handledFields['l1_code'] = true;
                $remaining[] = $err . '；可选一级分类：' . self::cateCandidates($cats, 1);
                $matched = true;
            }
            if (!$matched && preg_match('/二级分类code 必须是 4 位数字/u', $err)) {
                $handledFields['l2_code'] = true;
                $l1 = (string)($f['l1_code'] ?? '');
                $remaining[] = $err . ($l1 !== '' ? ('；' . $l1 . ' 下可选二级分类：' . self::cateCandidates($cats, 2, $l1)) : '');
                $matched = true;
            }
            if (!$matched && preg_match('/二级分类code「(.+?)」不存在/u', $err, $m)) {
                $handledFields['l2_code'] = true;
                $l1 = (string)($f['l1_code'] ?? '');
                $remaining[] = $err . ($l1 !== '' ? ('；' . $l1 . ' 下可选二级分类：' . self::cateCandidates($cats, 2, $l1)) : '；请核对分类编码');
                $matched = true;
            }
            if (!$matched && preg_match('/二级分类「(.+?)」已停用/u', $err, $m)) {
                $handledFields['l2_code'] = true;
                $l1 = (string)($f['l1_code'] ?? '');
                $remaining[] = $err . ($l1 !== '' ? ('；' . $l1 . ' 下可选二级分类：' . self::cateCandidates($cats, 2, $l1)) : '');
                $matched = true;
            }
            if (!$matched && preg_match('/二级分类「(.+?)」不属于一级分类「(.+?)」/u', $err, $m)) {
                $handledFields['l2_code'] = true;
                $l2 = (string)($f['l2_code'] ?? '');
                $parent = isset($cats[$l2]) ? (string)($cats[$l2]['parent_code'] ?? '') : '';
                if ($parent !== '' && (string)($f['l1_code'] ?? '') !== $parent) {
                    $fix('l1_code', $parent, '按二级分类所属一级自动更正一级分类，请核对');
                    $handledFields['l1_code'] = true;
                    $fixes[] = ['field' => 'l2_code', 'label' => '二级分类code', 'before' => AdminExtRules::s($l2, 60), 'after' => AdminExtRules::s($l2, 60), 'note' => '二级分类本身有效，已改一级分类以匹配'];
                } else {
                    $remaining[] = $err;
                }
                $matched = true;
            }
            if (!$matched && preg_match('/分类code「(.+?)」不是二级分类/u', $err, $m)) {
                $handledFields['l2_code'] = true;
                $l1 = (string)($f['l1_code'] ?? '');
                $remaining[] = $err . ($l1 !== '' ? ('；' . $l1 . ' 下可选二级分类：' . self::cateCandidates($cats, 2, $l1)) : '');
                $matched = true;
            }
            // 数字
            if (!$matched && preg_match('/包冰率/u', $err)) {
                $handledFields['glaze_rate'] = true;
                $v = (string)($f['glaze_rate'] ?? '');
                $num = preg_replace('/[^\d.\-]/', '', $v);
                if ($num !== '' && is_numeric($num)) {
                    $n = (float)$num;
                    $n = max(0.0, min(100.0, $n));
                    $n = round($n, 2);
                    $fix('glaze_rate', rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.'), '按 0–100 区间/两位小数自动修正，请核对');
                } else {
                    $remaining[] = $err . '（请填写 0–100 的数字）';
                }
                $matched = true;
            }
            if (!$matched && preg_match('/起订量必须是正整数/u', $err)) {
                $handledFields['once_min_count'] = true;
                $v = (string)($f['once_min_count'] ?? '');
                $n = (int)preg_replace('/\D/', '', $v);
                if ($n < 1) $n = 1;
                $fix('once_min_count', (string)$n, '按正整数（≥1）自动修正，请核对');
                $matched = true;
            }
            if (!$matched && preg_match('/箱规必须是正整数/u', $err)) {
                $handledFields['box_spec'] = true;
                $v = (string)($f['box_spec'] ?? '');
                if ($v === '') {
                    $remaining[] = $err . '（选填；请填写每箱件数）';
                } else {
                    $n = (int)preg_replace('/\D/', '', $v);
                    if ($n < 1) $n = 1;
                    $fix('box_spec', (string)$n, '按正整数（≥1）自动修正，请核对');
                }
                $matched = true;
            }
            // 枚举
            if (!$matched && preg_match('/储存方式只能是/u', $err)) {
                $handledFields['storage_temp'] = true;
                $v = (string)($f['storage_temp'] ?? '');
                $sug = self::suggestStorage($v);
                if ($sug !== '') {
                    $fix('storage_temp', $sug, '按关键词匹配标准枚举自动修正，请核对');
                } else {
                    $remaining[] = $err . '（请选择：-18℃冷冻 / -25℃冷冻 / 冷藏 0-4℃ / 冰鲜 / 常温）';
                }
                $matched = true;
            }
            // 档位价
            if (!$matched && preg_match('/档位价-(.+?) 格式错误/u', $err, $m)) {
                $field = '';
                foreach (self::PRICE_FIELDS as $pf => $pl) {
                    if ($pl === $m[1] || strpos($m[1], $pl) !== false) { $field = $pf; break; }
                }
                if ($field !== '') {
                    $handledFields[$field] = true;
                    $v = (string)($f[$field] ?? '');
                    $num = preg_replace('/[¥￥,\s元]/u', '', $v);
                    if ($num !== '' && is_numeric($num)) {
                        $fix($field, number_format(round((float)$num, 2), 2, '.', ''), '去除货币符号/千分位并按两位小数自动修正，请核对');
                    } else {
                        $remaining[] = $err . '（请填写数字价格，最多两位小数）';
                    }
                } else {
                    $remaining[] = $err;
                }
                $matched = true;
            }
            if (!$matched && preg_match('/档位价-(.+?) 必须 ≥ 0.01 元/u', $err, $m)) {
                $field = self::priceFieldByLabel($m[1]);
                if ($field !== '') $handledFields[$field] = true;
                $remaining[] = $err . '（请填写实际售价，AI 不臆造价格）';
                $matched = true;
            }
            if (!$matched && preg_match('/档位价-(.+?) 过大/u', $err, $m)) {
                $field = self::priceFieldByLabel($m[1]);
                if ($field !== '') $handledFields[$field] = true;
                $remaining[] = $err . '（请核对价格是否录入错误）';
                $matched = true;
            }
            if (!$matched && preg_match('/至少填写一档档位价/u', $err)) {
                $remaining[] = $err . '（请至少填写一档真实售价，AI 不臆造价格）';
                $matched = true;
            }
            // 图片
            if (!$matched && preg_match('/^(主图URL|详情图URL) 格式错误/u', $err, $m)) {
                $field = $m[1] === '主图URL' ? 'image' : 'detail_images';
                $handledFields[$field] = true;
                $v = (string)($f[$field] ?? '');
                $fixed = self::fixImageUrls($v);
                if ($fixed !== $v) {
                    $fix($field, $fixed, '规范化图片链接（补全协议/去除空白），请核对链接可访问');
                } else {
                    $remaining[] = $err . '（请改为以 http(s):// 或 / 开头的有效链接）';
                }
                $matched = true;
            }
            if (!$matched && preg_match('/^(主图URL|详情图URL) 过长/u', $err, $m)) {
                $field = $m[1] === '主图URL' ? 'image' : 'detail_images';
                $handledFields[$field] = true;
                $remaining[] = $err . '（请缩短链接或改用本站素材地址）';
                $matched = true;
            }
            if (!$matched && preg_match('/主图\+详情图 URL 总长度超过/u', $err)) {
                $handledFields['image'] = true;
                $handledFields['detail_images'] = true;
                $remaining[] = $err . '（请减少图片数量或缩短链接）';
                $matched = true;
            }
            // 文本长度
            if (!$matched && preg_match('/^(商品名|规格|净含量|保质期|产地|品牌)不能超过 (\d+) 字/u', $err, $m)) {
                $map = ['商品名' => 'store_name', '规格' => 'spec_model', '净含量' => 'net_content', '保质期' => 'shelf_life', '产地' => 'origin', '品牌' => 'brand_name'];
                $field = $map[$m[1]] ?? '';
                $limit = (int)$m[2];
                if ($field !== '') {
                    $handledFields[$field] = true;
                    $v = (string)($f[$field] ?? '');
                    if (mb_strlen($v) > $limit) {
                        $fix($field, mb_substr($v, 0, $limit), '已截断至 ' . $limit . ' 字上限，请核对语义完整');
                    }
                }
                $matched = true;
            }
            if (!$matched) {
                $remaining[] = $err;
            }
        }

        // 警告类：能安全规范化的做规范化（不阻塞）
        foreach ($warnings as $w) {
            if (preg_match('/保质期「(.+?)」不是/u', $w, $m)) {
                $field = 'shelf_life';
                if (!isset($handledFields[$field])) {
                    $v = (string)($f[$field] ?? '');
                    $sug = self::suggestShelfLife($v);
                    if ($sug !== '' && $sug !== $v) $fix($field, $sug, '按「数字+月/天/年」规范写法自动修正，请核对');
                }
            }
            if (preg_match('/加工状态「(.+?)」不在标准枚举内/u', $w, $m)) {
                $v = (string)($f['process_state'] ?? '');
                $sug = self::suggestProcess($v);
                if ($sug !== '' && $sug !== $v) $fix('process_state', $sug, '按标准枚举自动修正，请核对');
                else $remaining[] = $w . '（建议改用标准加工状态，如：生制/熟制/调理/切段/切片/整条/裹粉/串类）';
            }
            if (preg_match('/缺主图URL/u', $w)) {
                $remaining[] = $w . '（建议补充主图链接，素材可由运营上传）';
            }
            if (preg_match('/缺少客户类型档位价/u', $w)) {
                $remaining[] = $w . '（建议补齐四档价格，避免对应类型买家无法报价）';
            }
        }

        // 去重 remaining
        $remaining = array_values(array_unique($remaining));
        return ['fields' => $f, 'fixes' => $fixes, 'remaining' => $remaining];
    }

    private static function priceFieldByLabel(string $label): string
    {
        foreach (self::PRICE_FIELDS as $pf => $pl) {
            if ($label === $pl || strpos($label, $pl) !== false) return $pf;
        }
        return '';
    }

    private static function cateCandidates(array $cats, int $tier, string $parent = '', int $limit = 8): string
    {
        $out = [];
        foreach ($cats as $code => $c) {
            if ((int)($c['tier'] ?? 0) !== $tier || (int)($c['status'] ?? 0) !== 1) continue;
            if ($parent !== '' && (string)($c['parent_code'] ?? '') !== $parent) continue;
            $out[] = $code . ' ' . (string)($c['name'] ?? '');
            if (count($out) >= $limit) break;
        }
        return implode('、', $out);
    }

    private static function suggestStorage(string $v): string
    {
        $v = trim($v);
        if ($v === '') return '';
        $opts = ['-18℃冷冻', '-25℃冷冻', '冷藏 0-4℃', '冰鲜', '常温'];
        foreach ($opts as $o) if ($o === $v) return $o;
        if (strpos($v, '-25') !== false || strpos($v, '零下25') !== false) return '-25℃冷冻';
        if (strpos($v, '冷冻') !== false || strpos($v, '冻') !== false) return '-18℃冷冻';
        if (strpos($v, '冷藏') !== false || strpos($v, '0-4') !== false || strpos($v, '保鲜') !== false) return '冷藏 0-4℃';
        if (strpos($v, '冰鲜') !== false || strpos($v, '冰') !== false) return '冰鲜';
        if (strpos($v, '常温') !== false || strpos($v, '干燥') !== false) return '常温';
        return '';
    }

    private static function suggestProcess(string $v): string
    {
        $v = trim($v);
        if ($v === '') return '';
        $opts = ['生制', '熟制', '调理', '切段', '切片', '整条', '裹粉', '串类'];
        foreach ($opts as $o) if ($o === $v || mb_strpos($v, $o) !== false) return $o;
        if (mb_strpos($v, '熟') !== false) return '熟制';
        if (mb_strpos($v, '生') !== false) return '生制';
        if (mb_strpos($v, '切') !== false) return '切片';
        if (mb_strpos($v, '串') !== false) return '串类';
        return '';
    }

    private static function suggestShelfLife(string $v): string
    {
        $v = trim($v);
        if ($v === '') return '';
        if (preg_match('/^(\d+)\s*个?\s*月$/u', $v, $m)) return $m[1] . '个月';
        if (preg_match('/^(\d+)\s*天$/u', $v, $m)) return $m[1] . '天';
        if (preg_match('/^(\d+)\s*日$/u', $v, $m)) return $m[1] . '天';
        if (preg_match('/^(\d+)\s*年$/u', $v, $m)) return $m[1] . '年';
        if (preg_match('/(\d+)\s*(月|天|日|年)/u', $v, $m)) {
            $unit = $m[2] === '日' ? '天' : $m[2];
            return $m[1] . $unit;
        }
        return '';
    }

    private static function fixImageUrls(string $v): string
    {
        $parts = self::splitImages($v);
        if (!$parts) return $v;
        $out = [];
        foreach ($parts as $p) {
            $p = trim(preg_replace('/\s+/u', '', $p));
            if ($p === '') continue;
            if (strpos($p, '//') === 0) $p = 'https:' . $p;
            elseif (preg_match('#^(https?://|/)#i', $p)) {
                // ok
            } elseif (preg_match('#^[\w.-]+\.[a-z]{2,}/#i', $p)) $p = 'https://' . $p;
            else continue; // 无法安全推断
            $out[] = $p;
        }
        return implode('|', $out);
    }

    // ================================================================ CSV 构建

    public static function buildCsv(array $rows): string
    {
        $header = ProductImportService::templateHeader();
        $lines = [self::csvLine($header)];
        foreach ($rows as $r) {
            $line = [];
            foreach (self::HEADER_ORDER as $k) $line[] = (string)($r[$k] ?? '');
            $lines[] = self::csvLine($line);
        }
        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    private static function csvLine(array $cells): string
    {
        $out = [];
        foreach ($cells as $c) {
            $c = (string)$c;
            if (preg_match('/[",\r\n]/', $c)) $c = '"' . str_replace('"', '""', $c) . '"';
            $out[] = $c;
        }
        return implode(',', $out);
    }

    // ================================================================ 降级/摘要

    public static function fallback(array $facts, string $mode = 'draft'): array
    {
        $stats = (array)($facts['stats'] ?? []);
        $rows = (array)($facts['rows'] ?? []);
        $items = [];
        foreach ($rows as $r) {
            if (count($items) >= 8) break;
            $errs = (array)($r['错误'] ?? []);
            $fixes = (array)($r['已自动修正'] ?? []);
            $rem = (array)($r['需人工处理'] ?? []);
            $sug = [];
            if ($fixes) {
                $parts = [];
                foreach (array_slice($fixes, 0, 3) as $fx) $parts[] = (string)($fx['字段'] ?? '') . '→' . (string)($fx['改为'] ?? '');
                $sug[] = '已自动修正：' . implode('、', $parts);
            }
            if ($rem) $sug[] = '需人工处理：' . implode('；', array_slice($rem, 0, 2));
            $items[] = [
                'title' => '第' . (int)($r['行号'] ?? 0) . '行 ' . AdminExtRules::s((string)($r['商品名'] ?? ''), 16),
                'detail' => AdminExtRules::s(implode('；', array_slice($errs, 0, 2)), 120),
                'suggestion' => AdminExtRules::s($sug ? implode('；', $sug) : '请按错误原因修正后重新预校验', 120),
                'confidence' => 0.85,
            ];
        }
        if (!$items) {
            $items[] = ['title' => '未发现需纠错行', 'detail' => '本次输入未发现失败或警告行', 'suggestion' => '可直接按页面流程人工确认导入', 'confidence' => 0.8];
        }
        return ['summary' => self::summary($facts), 'items' => $items, 'risks' => (array)($facts['risks'] ?? []), 'draft' => null];
    }

    public static function summary(array $facts): string
    {
        $s = (array)($facts['stats'] ?? []);
        return AdminExtRules::s('商品导入纠错：输入 ' . (int)($s['input_rows'] ?? 0) . ' 行，失败 ' . (int)($s['invalid'] ?? 0) . ' 行、警告 ' . (int)($s['warn'] ?? 0)
            . ' 行；本次分析 ' . (int)($s['analyzed'] ?? 0) . ' 行，自动修正 ' . (int)($s['auto_fixes'] ?? 0) . ' 项、需人工处理 ' . (int)($s['unfixable_rows'] ?? 0)
            . ' 行；已生成修正示例 CSV（不执行导入，需人工核对后重新预校验）', 160);
    }
}
