<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核 AI 助手 · 检测服务（BE-1 · 2026-12-20）
// +----------------------------------------------------------------------
// | 入口：detect($productId) / detectMany($productIds)
// | 口径（D-16 拍板）：
// |   · **规则优先**：纯 PHP/SQL，不调 AI。缺字段、类目错配、价格异常、重复商品、
// |     图片缺失/尺寸/比例、标题错字与绝对化用语、详情过短，全部规则判定；
// |   · AI 只补规则覆盖不到的（错别字语义、夸大词、类目建议、营销词），
// |     开关 msd_audit_ai_enabled 默认 0；关闭时 ai_calls=0，结果与开关无关；
// |   · 每条 issue 必带 basis ∈ {从标题解析 / 同商户继承 / 类目默认 / 执照库 / AI 判断}；
// |   · 缺数据一律 null（不拿 0/空串冒充建议值）；探针/字典不可用写 degraded[]。
// | 输出：{product_id, score, grade_text, issues[], counts{A,B,C,D}, meta{...}}
// |   issue = {code, name, level, owner, field, current, suggestion, basis, confidence,
// |            auto_pass, auto_fix, fillable, weight, extra}
// | 只读：本服务不写任何业务表（图片探针只写自己的缓存表 eb_msd_audit_image_probe）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\audit;

use think\facade\Db;

class AuditIssueDetectService
{
    const RULE_VERSION = 'audit-rule-1.0';

    /** 单次批量上限（聚合接口一次最多算这么多件，防超时） */
    const MAX_BATCH = 200;

    /** 计量单位枚举（与 config/product_schema.php unit_name.options 一致） */
    const UNIT_ENUM = ['件', '箱', '袋', '包', '盒', '瓶'];

    /** 详情/卖点长度阈值（与 AiContentRuleService 同口径：详情 80 字、卖点 12 字） */
    const DETAIL_MIN_LEN = 80;
    const INFO_MIN_LEN = 12;

    /** 图片尺寸阈值 */
    const IMG_MIN_SHORT = 750;
    const IMG_MIN_LONG = 1000;
    const IMG_ASPECT_MIN = 0.66;
    const IMG_ASPECT_MAX = 1.60;

    /** 绝对化/夸大用语（广告法风险词；只做提醒，不做审核结论） */
    const EXAGGERATE_WORDS = [
        '最好', '最佳', '最优', '最低', '最高', '最强', '第一', '销量第一', '国家级', '世界级',
        '顶级', '极品', '唯一', '独家', '首创', '万能', '永久', '彻底根治', '根治', '治愈',
        '特效', '药效', '无副作用', '纯天然', '百分之百', '100%', '无添加', '零添加', '绝对',
        '全网最低', '史上最', '秒杀全网',
    ];

    /** @var AuditIssueDictService */
    private $dict;
    /** @var AuditImageProbeService */
    private $probe;
    /** @var AuditAiSuggestService */
    private $ai;

    /** @var array|null 进程内预取缓存（同一次批量共用，避免 N+1） */
    private $cateMap = null;
    private $dupIndex = null;
    private $inheritMap = null;
    private $priceStats = null;
    private $attrDefMap = null;
    private $attrValueMap = null;
    private $attrTpl = null;
    private $typoMap = null;

    public function __construct(
        ?AuditIssueDictService $dict = null,
        ?AuditImageProbeService $probe = null,
        ?AuditAiSuggestService $ai = null
    ) {
        $this->dict = $dict ?: new AuditIssueDictService();
        $this->probe = $probe ?: new AuditImageProbeService();
        $this->ai = $ai ?: new AuditAiSuggestService();
    }

    // ==================================================================
    // 入口
    // ==================================================================

    /**
     * 单商品检测。
     * @param array $opts ['ai'=>bool(默认按开关),'image_probe'=>bool(默认按开关),'with_ai_facts'=>bool]
     * @return array 成功 {ok:true, product_id, score, issues, counts, meta}；商品不存在 {ok:false,http:404,...}
     */
    public function detect(int $productId, array $opts = []): array
    {
        if ($productId <= 0) {
            return AuditSupport::fail(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }
        $this->resetCache();
        $ctx = $this->loadContexts([$productId], $opts);
        if (!isset($ctx[$productId])) {
            return AuditSupport::fail(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $productId]);
        }
        $res = $this->evaluate($ctx[$productId], $opts);
        $res['ok'] = true;
        return $res;
    }

    /**
     * 批量检测（聚合/巡检列表用；上限 MAX_BATCH）。
     * @return array{ok:true, list:array<int,array>, total:int, meta:array}
     */
    public function detectMany(array $productIds, array $opts = []): array
    {
        $ids = [];
        foreach ($productIds as $id) {
            $id = (int)$id;
            if ($id > 0) $ids[$id] = $id;
        }
        $ids = array_slice(array_values($ids), 0, self::MAX_BATCH);
        if (!$ids) {
            return ['ok' => true, 'list' => [], 'total' => 0, 'meta' => $this->metaBase($opts)];
        }
        $this->resetCache();
        $contexts = $this->loadContexts($ids, $opts);
        $list = [];
        foreach ($ids as $id) {
            if (!isset($contexts[$id])) continue;
            $list[$id] = $this->evaluate($contexts[$id], $opts);
            $list[$id]['ok'] = true;
        }
        return ['ok' => true, 'list' => $list, 'total' => count($list), 'meta' => $this->metaBase($opts)];
    }

    /** 字典快照（运维/接口用） */
    public function dictState(): array
    {
        return [
            'source' => $this->dict->source(),
            'version' => $this->dict->version(),
            'count' => count($this->dict->all()),
            'passable' => $this->dict->passableCodes(),
            'fillable' => $this->dict->fillableCodes(),
        ];
    }

    // ==================================================================
    // 上下文装配（批量预取）
    // ==================================================================

    private function resetCache(): void
    {
        $this->cateMap = null;
        $this->dupIndex = null;
        $this->inheritMap = null;
        $this->priceStats = null;
        $this->attrDefMap = null;
        $this->attrValueMap = null;
        $this->attrTpl = null;
        $this->typoMap = null;
    }

    /** @return array<int,array> product_id => ctx */
    private function loadContexts(array $ids, array $opts): array
    {
        $products = [];
        try {
            $rows = Db::name('store_product')->whereIn('product_id', $ids)
                ->field('product_id,mer_id,store_name,store_info,cate_id,cate_code,unit_name,price,cost,min_price,ot_price,image,slider_image,is_show,status,is_del,is_price_negotiable,create_time')
                ->select()->toArray();
            foreach ($rows as $r) {
                if ((int)$r['is_del'] === 1) continue;
                $products[(int)$r['product_id']] = $r;
            }
        } catch (\Throwable $e) {
            return [];
        }
        if (!$products) return [];

        $exts = [];
        try {
            $rows = Db::name('meishida_product_ext')->whereIn('product_id', array_keys($products))->select()->toArray();
            foreach ($rows as $r) $exts[(int)$r['product_id']] = $r;
        } catch (\Throwable $e) {
        }

        $contents = [];
        try {
            $rows = Db::name('store_product_content')->whereIn('product_id', array_keys($products))->where('type', 0)
                ->field('product_id,content')->select()->toArray();
            foreach ($rows as $r) $contents[(int)$r['product_id']] = (string)$r['content'];
        } catch (\Throwable $e) {
        }

        $skus = [];
        try {
            $rows = Db::name('store_product_attr_value')->whereIn('product_id', array_keys($products))
                ->field('product_id,sku,unique,price,cost,stock,is_show')->select()->toArray();
            foreach ($rows as $r) $skus[(int)$r['product_id']][] = $r;
        } catch (\Throwable $e) {
        }

        $cateMap = $this->loadCates();
        $merIds = [];
        foreach ($products as $p) $merIds[(int)$p['mer_id']] = (int)$p['mer_id'];
        $merIds = array_values($merIds);
        $this->loadDupIndex($merIds);
        $this->loadInherit($merIds);
        $this->loadPriceStats();
        $this->loadAttrState(array_keys($products));

        $doProbe = $opts['image_probe'] ?? AuditSupport::switchOn(AuditSupport::SW_IMAGE_PROBE, '1');
        $probeResults = [];
        if ($doProbe) {
            $urls = [];
            foreach ($products as $p) {
                $imgs = $this->mainImages($p);
                if ($imgs) $urls[$imgs[0]] = $imgs[0];
            }
            if ($urls) {
                try {
                    $probeResults = $this->probe->probeMany(array_values($urls));
                } catch (\Throwable $e) {
                    $probeResults = [];
                }
            }
        }

        $out = [];
        foreach ($products as $pid => $p) {
            $cateId = (int)$p['cate_id'];
            $cate = $cateMap[$cateId] ?? null;
            $mainImgs = $this->mainImages($p);
            $out[$pid] = [
                'product' => $p,
                'ext' => $exts[$pid] ?? [],
                'content_html' => $contents[$pid] ?? '',
                'content_text' => AuditSupport::plain($contents[$pid] ?? ''),
                'cate' => $cate,
                'cate_path' => $this->catePath($cateMap, $cateId),
                'images_main' => $mainImgs,
                'skus' => $skus[$pid] ?? [],
                'image_probe' => ($mainImgs && isset($probeResults[$mainImgs[0]])) ? $probeResults[$mainImgs[0]] : null,
                'probe_enabled' => (bool)$doProbe,
            ];
        }
        return $out;
    }

    /** 主图列表（image 字段可能是 JSON 数组/逗号串/单 URL） */
    private function mainImages(array $p): array
    {
        $raw = trim((string)($p['image'] ?? ''));
        if ($raw === '') return [];
        $list = [];
        if (strlen($raw) > 1 && ($raw[0] === '[' || $raw[0] === '{')) {
            $d = json_decode($raw, true);
            if (is_array($d)) {
                foreach ($d as $one) {
                    if (is_string($one)) $list[] = $one;
                    elseif (is_array($one)) $list[] = (string)($one['url'] ?? ($one['att_dir'] ?? ''));
                }
            }
        } else {
            $list = preg_split('/[,，]/u', $raw) ?: [];
        }
        $out = [];
        foreach ($list as $u) {
            $u = trim((string)$u);
            if ($u === '') continue;
            if (!AuditSupport::isHttpUrl($u)) continue;
            $out[] = $u;
        }
        return array_values(array_unique($out));
    }

    private function loadCates(): array
    {
        if ($this->cateMap !== null) return $this->cateMap;
        $map = [];
        try {
            $rows = Db::name('store_category')->field('store_category_id,pid,cate_name,level,is_del')->select()->toArray();
            foreach ($rows as $r) {
                $id = (int)$r['store_category_id'];
                $map[$id] = [
                    'id' => $id,
                    'pid' => (int)$r['pid'],
                    'name' => (string)$r['cate_name'],
                    'level' => (int)$r['level'],
                    'is_del' => (int)$r['is_del'],
                    'child_count' => 0,
                    'is_pending' => mb_strpos((string)$r['cate_name'], '待归类') !== false,
                ];
            }
            foreach ($map as $c) {
                if ($c['pid'] > 0 && isset($map[$c['pid']])) {
                    $map[$c['pid']]['child_count']++;
                }
            }
        } catch (\Throwable $e) {
            $map = [];
        }
        $this->cateMap = $map;
        return $map;
    }

    /** 类目链（根 → 当前） */
    private function catePath(array $cateMap, int $cateId): array
    {
        $path = [];
        $guard = 0;
        $cur = $cateId;
        while ($cur > 0 && isset($cateMap[$cur]) && $guard < 6) {
            array_unshift($path, $cateMap[$cur]);
            $cur = (int)$cateMap[$cur]['pid'];
            $guard++;
        }
        return $path;
    }

    /** 重复铺货索引：mer_id => [product_id, name_norm, bar_code, image] */
    private function loadDupIndex(array $merIds): void
    {
        if ($this->dupIndex !== null) return;
        $idx = [];
        try {
            $q = Db::name('store_product')->where('is_del', 0)->field('product_id,mer_id,store_name,bar_code,image');
            if ($merIds) $q->whereIn('mer_id', $merIds);
            foreach ($q->select()->toArray() as $r) {
                $idx[(int)$r['mer_id']][] = [
                    'product_id' => (int)$r['product_id'],
                    'name_norm' => $this->normTitle((string)$r['store_name']),
                    'bar_code' => trim((string)$r['bar_code']),
                    'image' => trim((string)$r['image']),
                ];
            }
        } catch (\Throwable $e) {
            $idx = [];
        }
        $this->dupIndex = $idx;
    }

    /** 同商户继承：mer_id => field => value（取同商户其它商品里出现最多的非空值） */
    private function loadInherit(array $merIds): void
    {
        if ($this->inheritMap !== null) return;
        $fields = ['box_spec', 'net_content', 'shelf_life', 'storage_temp', 'origin', 'producer', 'exec_standard'];
        $agg = [];
        try {
            $q = Db::name('meishida_product_ext')->alias('e')
                ->join('store_product p', 'p.product_id = e.product_id')
                ->where('p.is_del', 0)
                ->field('p.mer_id,e.box_spec,e.net_content,e.shelf_life,e.storage_temp,e.origin,e.producer,e.exec_standard');
            if ($merIds) $q->whereIn('p.mer_id', $merIds);
            $rows = $q->select()->toArray();
            foreach ($rows as $r) {
                $merId = (int)$r['mer_id'];
                foreach ($fields as $f) {
                    $v = trim((string)($r[$f] ?? ''));
                    if ($v === '') continue;
                    $agg[$merId][$f][$v] = ($agg[$merId][$f][$v] ?? 0) + 1;
                }
            }
        } catch (\Throwable $e) {
            $agg = [];
        }
        $map = [];
        foreach ($agg as $merId => $byField) {
            foreach ($byField as $f => $counts) {
                arsort($counts);
                $map[$merId][$f] = (string)array_key_first($counts);
            }
        }
        $this->inheritMap = $map;
    }

    /** 类目价格带：cate_id / 父类目 => 中位价（在售样本 ≥5 才判） */
    private function loadPriceStats(): void
    {
        if ($this->priceStats !== null) return;
        $byCate = [];
        try {
            $rows = Db::name('store_product')->alias('p')
                ->join('meishida_product_ext e', 'e.product_id = p.product_id')
                ->where('p.is_del', 0)->where('p.is_show', 1)->where('p.status', 1)
                ->where('e.audit_status', 3)->where('p.price', '>', 0)
                ->field('p.cate_id,p.price')->select()->toArray();
            foreach ($rows as $r) {
                $byCate[(int)$r['cate_id']][] = (float)$r['price'];
            }
        } catch (\Throwable $e) {
            $byCate = [];
        }
        $cateMap = $this->loadCates();
        $stats = ['cate' => [], 'parent' => []];
        foreach ($byCate as $cateId => $prices) {
            $stats['cate'][$cateId] = ['n' => count($prices), 'median' => $this->median($prices)];
            $pid = (int)($cateMap[$cateId]['pid'] ?? 0);
            if ($pid > 0) {
                if (!isset($stats['parent'][$pid])) $stats['parent'][$pid] = ['prices' => []];
                $stats['parent'][$pid]['prices'] = array_merge($stats['parent'][$pid]['prices'], $prices);
            }
        }
        foreach ($stats['parent'] as $pid => $v) {
            $stats['parent'][$pid] = ['n' => count($v['prices']), 'median' => $this->median($v['prices'])];
        }
        $this->priceStats = $stats;
    }

    /** 类目属性：def + 商品已有值 */
    private function loadAttrState(array $ids): void
    {
        $defs = [];
        try {
            foreach (Db::name('meishida_attr_def')->where('status', 1)->select()->toArray() as $r) {
                $defs[(string)$r['attr_key']] = [
                    'attr_id' => (int)$r['attr_id'],
                    'name' => (string)$r['name'],
                    'type' => (string)$r['type'],
                    'options' => AuditSupport::jsonDecode((string)($r['options_json'] ?? '')),
                    'required_level' => (int)$r['required_level'],
                ];
            }
        } catch (\Throwable $e) {
            $defs = [];
        }
        $this->attrDefMap = $defs;

        $values = [];
        try {
            $rows = Db::name('meishida_product_attr_value')->whereIn('product_id', $ids)
                ->field('product_id,attr_id,value_text,value_num,value_json')->select()->toArray();
            foreach ($rows as $r) {
                $v = trim((string)($r['value_text'] ?? ''));
                if ($v === '' && $r['value_num'] !== null) $v = (string)$r['value_num'];
                if ($v === '' && !empty($r['value_json'])) $v = (string)$r['value_json'];
                if ($v !== '') $values[(int)$r['product_id']][(int)$r['attr_id']] = $v;
            }
        } catch (\Throwable $e) {
            $values = [];
        }
        $this->attrValueMap = $values;

        try {
            $tpl = (array)config('attr_templates');
            if (!$tpl) {
                $file = root_path() . 'config/attr_templates.php';
                $tpl = is_file($file) ? (array)include $file : [];
            }
        } catch (\Throwable $e) {
            $tpl = [];
        }
        $this->attrTpl = $tpl;

        try {
            $typo = (array)config('product_content_typo');
            if (!$typo) {
                $file = root_path() . 'config/product_content_typo.php';
                $typo = is_file($file) ? (array)include $file : [];
            }
        } catch (\Throwable $e) {
            $typo = [];
        }
        $this->typoMap = $typo;
    }

    // ==================================================================
    // 评估
    // ==================================================================

    private function evaluate(array $ctx, array $opts): array
    {
        $dict = $this->dict->all();
        $p = $ctx['product'];
        $ext = $ctx['ext'];
        $pid = (int)$p['product_id'];
        $merId = (int)$p['mer_id'];
        $issues = [];
        $degraded = [];

        $push = function (string $code, array $data) use (&$issues, $dict) {
            $meta = $dict[$code] ?? null;
            if (!$meta) return; // 未登记码不产（红线：禁止硬编码未登记 code）
            $issue = [
                'code' => $code,
                'name' => $meta['name'],
                'level' => $meta['level'],
                'owner' => $meta['owner'],
                'field' => $data['field'] ?? $meta['field'],
                'current' => $data['current'] ?? null,
                'suggestion' => $data['suggestion'] ?? null,
                'basis' => AuditSupport::basis((string)($data['basis'] ?? $meta['basis'])),
                'confidence' => round((float)($data['confidence'] ?? 0.9), 2),
                'auto_pass' => (int)$meta['auto_pass'],
                'auto_fix' => (int)$meta['auto_fix'],
                'fillable' => (int)$meta['fillable'],
                'weight' => (int)$meta['weight'],
                'extra' => $data['extra'] ?? null,
            ];
            // 同码只保留一条（先到先得；AI 补充时再按码更新 suggestion）
            foreach ($issues as $one) {
                if ($one['code'] === $code) return;
            }
            $issues[] = $issue;
        };

        // ---------------- A 类 ----------------
        // 1) UNIT_MISSING
        $unit = trim((string)($p['unit_name'] ?? ''));
        if ($unit === '' || !in_array($unit, self::UNIT_ENUM, true)) {
            $push('UNIT_MISSING', [
                'field' => 'unit_name',
                'current' => $unit === '' ? null : $unit,
                'suggestion' => '件',
                'basis' => '类目默认',
                'confidence' => 0.95,
            ]);
        }

        // 2) CATE_MISMATCH
        $cate = $ctx['cate'];
        $cateBad = false;
        $cateCurrent = null;
        $cateReason = '';
        if (!$cate) {
            $cateBad = true;
            $cateCurrent = '类目不存在(ID ' . (int)$p['cate_id'] . ')';
            $cateReason = 'missing';
        } elseif ((int)$cate['is_del'] !== 0) {
            $cateBad = true;
            $cateCurrent = $cate['name'] . '（已删除）';
            $cateReason = 'deleted';
        } elseif ((int)$cate['child_count'] > 0) {
            $cateBad = true;
            $cateCurrent = $cate['name'] . '（非叶子类目）';
            $cateReason = 'not_leaf';
        } elseif (!empty($cate['is_pending'])) {
            $cateBad = true;
            $cateCurrent = $cate['name'];
            $cateReason = 'pending';
        }
        if ($cateBad) {
            $target = $this->suggestCate($ctx, $ctx['cate_path']);
            $push('CATE_MISMATCH', [
                'field' => 'cate_id',
                'current' => $cateCurrent,
                'suggestion' => $target ? ($target['name'] . '(ID ' . $target['id'] . ')') : null,
                'basis' => $target ? $target['basis'] : '类目默认',
                'confidence' => $target ? $target['confidence'] : 0.9,
                'extra' => ['reason' => $cateReason, 'target_id' => $target['id'] ?? null],
            ]);
        }

        // 3) IMG_ASPECT_BAD
        $probe = $ctx['image_probe'];
        // 只有「有主图但探针失败」才算降级；无主图不探测属正常（另有 IMG_MAIN_MISSING 规则）
        if ($ctx['probe_enabled'] && $probe === null && $ctx['images_main']) {
            $degraded[] = 'image_probe.failed';
        } elseif (is_array($probe) && ($probe['status'] ?? '') === 'ok') {
            $w = (int)($probe['width'] ?? 0);
            $h = (int)($probe['height'] ?? 0);
            if ($w > 0 && $h > 0) {
                $ratio = $w / $h;
                if ($ratio < self::IMG_ASPECT_MIN || $ratio > self::IMG_ASPECT_MAX) {
                    $push('IMG_ASPECT_BAD', [
                        'field' => 'image',
                        'current' => $w . '×' . $h . '（比例 ' . round($ratio, 2) . '）',
                        'suggestion' => '按 1:1 或 4:3 重新出图',
                        'basis' => 'AI 判断',
                        'confidence' => 0.8,
                    ]);
                }
            }
        }

        // ---------------- B 类（可代填；建议值来自 标题解析 / 同商户继承 / 类目默认） ----------------
        $inherit = $this->inheritMap[$merId] ?? [];
        $parsed = $this->parseSpecFromTitle((string)$p['store_name']);

        $this->pushMissing($push, 'BOX_SPEC_MISSING', 'box_spec', $ext, $parsed['box_spec'] ?? null, $inherit);
        $this->pushMissing($push, 'NET_CONTENT_MISSING', 'net_content', $ext, $parsed['net_content'] ?? null, $inherit);
        $this->pushMissing($push, 'SHELF_LIFE_MISSING', 'shelf_life', $ext, $inherit['shelf_life'] ?? '12个月', $inherit);
        $this->pushMissing($push, 'STORAGE_MISSING', 'storage_temp', $ext, $inherit['storage_temp'] ?? '-18℃冷冻', $inherit);
        $this->pushMissing($push, 'ORIGIN_MISSING', 'origin', $ext, $inherit['origin'] ?? null, $inherit);
        $this->pushMissing($push, 'PRODUCER_MISSING', 'producer', $ext, $inherit['producer'] ?? null, $inherit);
        $this->pushMissing($push, 'STD_MISSING', 'exec_standard', $ext, $inherit['exec_standard'] ?? null, $inherit);

        // 类目属性缺失（含可安全默认值）
        $attrMissing = $this->detectAttrMissing($ctx);
        if ($attrMissing) {
            $push('CATE_ATTR_MISSING', [
                'field' => 'cate_attr',
                'current' => null,
                'suggestion' => $attrMissing['label'],
                'basis' => '类目默认',
                'confidence' => 0.6,
                'extra' => ['missing' => $attrMissing['keys'], 'defaults' => $attrMissing['defaults']],
            ]);
        }

        // ---------------- C 类 ----------------
        // 1) IMG_MAIN_MISSING
        if (!$ctx['images_main']) {
            $push('IMG_MAIN_MISSING', [
                'field' => 'image',
                'current' => trim((string)$p['image']) === '' ? null : AuditSupport::cut((string)$p['image'], 60),
                'suggestion' => null,
                'basis' => '类目默认',
                'confidence' => 0.99,
            ]);
        }

        // 2) IMG_LOW_RES
        if (is_array($probe) && ($probe['status'] ?? '') === 'ok') {
            $w = (int)($probe['width'] ?? 0);
            $h = (int)($probe['height'] ?? 0);
            if ($w > 0 && $h > 0 && (min($w, $h) < self::IMG_MIN_SHORT || max($w, $h) < self::IMG_MIN_LONG)) {
                $push('IMG_LOW_RES', [
                    'field' => 'image',
                    'current' => $w . '×' . $h,
                    'suggestion' => '长边 ≥750px 清晰图',
                    'basis' => 'AI 判断',
                    'confidence' => 0.9,
                ]);
            }
        }

        // 3) TITLE_TYPO（错字表 + 格式异常）
        $typo = $this->detectTitleTypo((string)$p['store_name']);
        if ($typo) {
            $push('TITLE_TYPO', [
                'field' => 'store_name',
                'current' => AuditSupport::cut((string)$p['store_name'], 60),
                'suggestion' => $typo['suggestion'],
                'basis' => '从标题解析',
                'confidence' => 0.95,
                'extra' => ['typos' => $typo['typos'], 'format' => $typo['format']],
            ]);
        }

        // 4) TITLE_EXAGGERATE（绝对化用语）
        $exa = $this->detectExaggerate((string)$p['store_name']);
        if ($exa) {
            $push('TITLE_EXAGGERATE', [
                'field' => 'store_name',
                'current' => $exa['hits'],
                'suggestion' => $exa['suggestion'],
                'basis' => '从标题解析',
                'confidence' => 0.9,
                'extra' => ['hits' => $exa['hits']],
            ]);
        }

        // 5) DUP_PRODUCT
        $dup = $this->detectDup($p);
        if ($dup) {
            $push('DUP_PRODUCT', [
                'field' => 'store_name',
                'current' => AuditSupport::cut((string)$p['store_name'], 60),
                'suggestion' => (string)$dup['other_id'],
                'basis' => '从标题解析',
                'confidence' => 0.9,
                'extra' => ['reason' => $dup['reason'], 'other_id' => $dup['other_id']],
            ]);
        }

        // 6) PRICE_SUSPICIOUS（零毛利 / 偏离类目中位价）
        $sus = $this->detectPriceSuspicious($p, $ctx);
        if ($sus) {
            $push('PRICE_SUSPICIOUS', [
                'field' => 'price',
                'current' => $sus['current'],
                'suggestion' => null,
                'basis' => 'AI 判断',
                'confidence' => $sus['confidence'],
                'extra' => $sus['extra'],
            ]);
        }

        // 7) DESC_TOO_SHORT
        $descLen = AuditSupport::uLen((string)$ctx['content_text']);
        $infoLen = AuditSupport::uLen(trim((string)($p['store_info'] ?? '')));
        if ($descLen < self::DETAIL_MIN_LEN || $infoLen < self::INFO_MIN_LEN) {
            $cur = '详情 ' . $descLen . ' 字';
            if ($descLen >= self::DETAIL_MIN_LEN) $cur .= '／卖点 ' . $infoLen . ' 字';
            $push('DESC_TOO_SHORT', [
                'field' => 'content',
                'current' => $cur,
                'suggestion' => null,
                'basis' => '类目默认',
                'confidence' => 0.95,
            ]);
        }

        // ---------------- D 类 ----------------
        // 1) SC_MISSING
        $license = strtoupper(trim((string)($ext['license_no'] ?? '')));
        if ($license === '' || !preg_match('/^SC\d{14}$/', $license)) {
            $push('SC_MISSING', [
                'field' => 'license_no',
                'current' => $license === '' ? null : '格式不合规',
                'suggestion' => null,
                'basis' => '执照库',
                'confidence' => 0.9,
            ]);
        }

        // 2) LICENSE_IMAGE_MISSING
        $pack = trim((string)($ext['packaging_image'] ?? ''));
        $packOk = false;
        if ($pack !== '') {
            $packOk = true;
            foreach (preg_split('/[,，]/u', $pack) ?: [] as $one) {
                if (!AuditSupport::isImageUrl(trim((string)$one))) {
                    $packOk = false;
                    break;
                }
            }
        }
        if (!$packOk) {
            $push('LICENSE_IMAGE_MISSING', [
                'field' => 'packaging_image',
                'current' => $pack === '' ? null : AuditSupport::cut($pack, 60),
                'suggestion' => null,
                'basis' => '执照库',
                'confidence' => 0.9,
            ]);
        }

        // 3) SUPPLY_PRICE_MISSING
        $cost = (float)($p['cost'] ?? 0);
        $skuCostMissing = false;
        foreach ($ctx['skus'] as $s) {
            if ((int)($s['is_show'] ?? 1) !== 1) continue;
            if ((float)($s['cost'] ?? 0) <= 0) {
                $skuCostMissing = true;
                break;
            }
        }
        if ($cost <= 0 || $skuCostMissing) {
            $push('SUPPLY_PRICE_MISSING', [
                'field' => 'cost',
                'current' => $cost <= 0 ? null : '存在规格未填成本',
                'suggestion' => null,
                'basis' => '执照库',
                'confidence' => 0.95,
            ]);
        }

        // 4) PRICE_BELOW_COST
        $below = $this->detectBelowCost($p, $ctx);
        if ($below) {
            $push('PRICE_BELOW_COST', [
                'field' => 'price',
                'current' => $below['current'],
                'suggestion' => null,
                'basis' => 'AI 判断',
                'confidence' => 0.99,
                'extra' => $below['extra'],
            ]);
        }

        // 5) COMPLIANCE_INCOMPLETE（进口单证）
        if ((int)($ext['is_import'] ?? 0) === 1 && AuditSupport::isEmpty($ext['import_docs'] ?? null)) {
            $push('COMPLIANCE_INCOMPLETE', [
                'field' => 'import_docs',
                'current' => null,
                'suggestion' => null,
                'basis' => '执照库',
                'confidence' => 0.95,
            ]);
        }

        // ---------------- AI 补充（开关默认关） ----------------
        $aiCalls = 0;
        $aiEnabled = (bool)($opts['ai'] ?? $this->ai->enabled());
        if ($aiEnabled) {
            $facts = AuditAiSuggestService::buildFacts($p, $ext, (string)$ctx['content_text'], (string)($cate['name'] ?? ''), (string)($ctx['images_main'][0] ?? ''));
            $ai = $this->ai->suggest($facts, $issues);
            $aiCalls = (int)$ai['calls'];
            foreach ((array)$ai['degraded'] as $d) $degraded[] = (string)$d;
            if (!empty($ai['issues'])) {
                $issues = $this->mergeAiIssues($issues, (array)$ai['issues'], $dict);
            }
        }

        // ---------------- 汇总 ----------------
        $score = 100;
        $counts = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
        foreach ($issues as $one) {
            $lv = (string)$one['level'];
            if (isset($counts[$lv])) $counts[$lv]++;
            $score -= (int)$one['weight'];
        }
        if ($score < 0) $score = 0;

        $sort = ['A' => 0, 'B' => 1, 'C' => 2, 'D' => 3];
        usort($issues, static function ($a, $b) use ($sort) {
            $d = ($sort[$a['level']] ?? 9) - ($sort[$b['level']] ?? 9);
            return $d !== 0 ? $d : strcmp($a['code'], $b['code']);
        });

        return [
            'product_id' => $pid,
            'mer_id' => $merId,
            'score' => $score,
            'grade_text' => $this->gradeText($score),
            'issues' => $issues,
            'counts' => $counts,
            'issue_codes' => array_values(array_map(static function ($i) {
                return $i['code'];
            }, $issues)),
            'meta' => [
                'rule_version' => self::RULE_VERSION,
                'dict_version' => $this->dict->version(),
                'dict_source' => $this->dict->source(),
                'ai_enabled' => $aiEnabled,
                'ai_calls' => $aiCalls,
                'image_probed' => (bool)$ctx['probe_enabled'],
                'degraded' => array_values(array_unique(array_filter($degraded))),
            ],
        ];
    }

    /** 缺字段 → issue（建议值优先级：标题解析 > 同商户继承 > 类目默认） */
    private function pushMissing(callable $push, string $code, string $field, array $ext, ?string $titleValue, array $inherit): void
    {
        if (!AuditSupport::isEmpty($ext[$field] ?? null)) return;
        $suggestion = null;
        $basis = '类目默认';
        $confidence = 0.5;
        if ($titleValue !== null && trim((string)$titleValue) !== '') {
            $suggestion = (string)$titleValue;
            $basis = '从标题解析';
            $confidence = 0.6;
        } elseif (isset($inherit[$field]) && trim((string)$inherit[$field]) !== '') {
            $suggestion = (string)$inherit[$field];
            $basis = '同商户继承';
            $confidence = 0.7;
        } else {
            // 类目默认：仅 shelf_life/storage_temp 给了安全默认（由调用方传入）
            $suggestion = null;
            $basis = '类目默认';
            $confidence = 0.4;
        }
        $push($code, [
            'field' => $field,
            'current' => null,
            'suggestion' => $suggestion,
            'basis' => $basis,
            'confidence' => $confidence,
        ]);
    }

    /** 类目属性缺失判定；返回缺失 key + 可安全默认值 */
    private function detectAttrMissing(array $ctx): ?array
    {
        $cate = $ctx['cate'];
        if (!$cate || !$this->attrTpl) return null;
        $name = (string)$cate['name'];
        $tpl = $this->attrTpl[$name] ?? null;
        if (!is_array($tpl) && (int)$cate['pid'] > 0) {
            // 三级类目：退到二级类目名
            $pid = (int)$cate['pid'];
            $parent = $this->cateMap[$pid] ?? null;
            if ($parent) $tpl = $this->attrTpl[(string)$parent['name']] ?? null;
        }
        if (!is_array($tpl) || !$tpl) return null;

        $pid = (int)$ctx['product']['product_id'];
        $have = $this->attrValueMap[$pid] ?? [];
        $missing = [];
        $defaults = [];
        $labels = [];
        foreach ($tpl as $key => $meta) {
            if (!is_array($meta)) continue;
            if ((int)($meta['required'] ?? 0) !== 1) continue;
            $def = $this->attrDefMap[$key] ?? null;
            if (!$def) continue; // 属性定义缺失不判（无法核验）
            if (isset($have[$def['attr_id']])) continue;
            $missing[] = $key;
            $labels[] = (string)($meta['name'] ?? $key);
            $d = $this->safeAttrDefault($meta, $def);
            if ($d !== null) $defaults[$key] = $d;
        }
        if (!$missing) return null;
        return [
            'keys' => $missing,
            'label' => implode('、', array_slice($labels, 0, 3)) . '（共 ' . count($missing) . ' 项）',
            'defaults' => $defaults,
        ];
    }

    /** 类目属性安全默认值：布尔→0；枚举含「其他」→其他；其余不猜（返回 null） */
    private function safeAttrDefault(array $tplMeta, array $def): ?string
    {
        $type = (string)($tplMeta['type'] ?? $def['type'] ?? '');
        if ($type === 'bool') return '0';
        $options = (array)($tplMeta['options'] ?? $def['options'] ?? []);
        if ($options) {
            foreach ($options as $opt) {
                if ((string)$opt === '其他') return '其他';
            }
        }
        return null;
    }

    /** 标题错字 / 格式异常 */
    private function detectTitleTypo(string $title): ?array
    {
        $t = trim($title);
        if ($t === '') return null;
        $typos = [];
        $fixed = $t;
        foreach ((array)$this->typoMap as $wrong => $correct) {
            $wrong = (string)$wrong;
            $correct = (string)$correct;
            if ($wrong === '' || $correct === '') continue;
            if (mb_strpos($fixed, $wrong) !== false) {
                $typos[] = $wrong . '→' . $correct;
                $fixed = str_replace($wrong, $correct, $fixed);
            }
        }
        $format = [];
        if (preg_match('/([，。、,\.!？?！])\1{1,}/u', $t)) $format[] = '连续标点';
        if (preg_match('/[\x{3000}]/u', $t)) $format[] = '全角空格';
        if (preg_match('/^\s|\s$/u', $title)) $format[] = '首尾空白';
        if (preg_match('/\[\]【】\(\)（）/u', $t) && preg_match('/[\[\]【】]/u', $t) && !preg_match('/【[^】]{2,}】/u', $t)) {
            $format[] = '括号不完整';
        }
        if (AuditSupport::uLen($t) > 60) $format[] = '超出 60 字';
        if (!$typos && !$format) return null;
        $suggestion = $fixed;
        if ($format) {
            $suggestion = trim(preg_replace('/[\x{3000}]+/u', ' ', $suggestion) ?? $suggestion);
            $suggestion = trim(preg_replace('/([，。、,\.!？?！])\1{1,}/u', '$1', $suggestion) ?? $suggestion);
            if (AuditSupport::uLen($suggestion) > 60) $suggestion = mb_substr($suggestion, 0, 60);
        }
        return ['typos' => $typos, 'format' => $format, 'suggestion' => $suggestion];
    }

    /** 绝对化用语 */
    private function detectExaggerate(string $title): ?array
    {
        $t = trim($title);
        if ($t === '') return null;
        $hits = [];
        $fixed = $t;
        foreach (self::EXAGGERATE_WORDS as $w) {
            if (mb_strpos($fixed, $w) !== false) {
                $hits[] = $w;
                $fixed = str_replace($w, '', $fixed);
            }
        }
        if (!$hits) return null;
        $fixed = trim(preg_replace('/\s{2,}/u', ' ', $fixed) ?? $fixed);
        return ['hits' => array_values(array_unique($hits)), 'suggestion' => $fixed !== '' ? $fixed : '删除夸大用语'];
    }

    /** 重复铺货：同商户 归一化标题 / 69码 / 主图 任一相同 */
    private function detectDup(array $p): ?array
    {
        $pid = (int)$p['product_id'];
        $merId = (int)$p['mer_id'];
        $pool = $this->dupIndex[$merId] ?? [];
        if (!$pool) return null;
        $nameNorm = $this->normTitle((string)$p['store_name']);
        $bar = trim((string)($p['bar_code'] ?? ''));
        $img = trim((string)($p['image'] ?? ''));
        $hits = [];
        foreach ($pool as $one) {
            if ($one['product_id'] === $pid) continue;
            $reason = '';
            if ($nameNorm !== '' && $one['name_norm'] === $nameNorm) $reason = '同名';
            elseif ($bar !== '' && $one['bar_code'] === $bar) $reason = '同69码';
            elseif ($img !== '' && $one['image'] === $img) $reason = '同主图';
            if ($reason !== '') $hits[] = ['id' => $one['product_id'], 'reason' => $reason];
        }
        if (!$hits) return null;
        usort($hits, static function ($a, $b) {
            return $a['id'] - $b['id'];
        });
        return ['other_id' => $hits[0]['id'], 'reason' => $hits[0]['reason'], 'count' => count($hits)];
    }

    /** 售价低于成本 */
    private function detectBelowCost(array $p, array $ctx): ?array
    {
        $price = (float)($p['price'] ?? 0);
        $cost = (float)($p['cost'] ?? 0);
        if ($price > 0 && $cost > 0 && $price < $cost) {
            return [
                'current' => '售价 ' . AuditSupport::moneyOrNull($price) . ' < 成本 ' . AuditSupport::moneyOrNull($cost),
                'extra' => ['scope' => 'product', 'price' => $price, 'cost' => $cost],
            ];
        }
        foreach ($ctx['skus'] as $s) {
            if ((int)($s['is_show'] ?? 1) !== 1) continue;
            $sp = (float)($s['price'] ?? 0);
            $sc = (float)($s['cost'] ?? 0);
            if ($sp > 0 && $sc > 0 && $sp < $sc) {
                return [
                    'current' => '规格「' . AuditSupport::cut((string)($s['sku'] ?? ''), 20) . '」售价 ' . AuditSupport::moneyOrNull($sp) . ' < 成本 ' . AuditSupport::moneyOrNull($sc),
                    'extra' => ['scope' => 'sku', 'unique' => (string)($s['unique'] ?? ''), 'price' => $sp, 'cost' => $sc],
                ];
            }
        }
        return null;
    }

    /** 价格可疑：零毛利 / 偏离类目中位价 3 倍 */
    private function detectPriceSuspicious(array $p, array $ctx): ?array
    {
        $price = (float)($p['price'] ?? 0);
        $cost = (float)($p['cost'] ?? 0);
        if ($price <= 0) return null;
        if ($cost > 0 && abs($price - $cost) < 0.005) {
            return [
                'current' => '售价=成本（' . AuditSupport::moneyOrNull($price) . '，零毛利）',
                'confidence' => 0.7,
                'extra' => ['reason' => 'zero_margin', 'price' => $price, 'cost' => $cost],
            ];
        }
        $cateId = (int)$p['cate_id'];
        $stats = $this->priceStats ?? ['cate' => [], 'parent' => []];
        $cand = $stats['cate'][$cateId] ?? null;
        if (!$cand || (int)$cand['n'] < 5) {
            $pCate = (int)($ctx['cate']['pid'] ?? 0);
            $cand = $stats['parent'][$pCate] ?? null;
        }
        if ($cand && (int)$cand['n'] >= 5 && (float)$cand['median'] > 0) {
            $median = (float)$cand['median'];
            $ratio = $price / $median;
            if ($ratio >= 3 || $ratio <= 1 / 3) {
                return [
                    'current' => '售价 ' . AuditSupport::moneyOrNull($price) . '，类目中位价 ' . AuditSupport::moneyOrNull($median) . '，倍数 ' . round($ratio, 2),
                    'confidence' => 0.55,
                    'extra' => ['reason' => 'price_band', 'median' => $median, 'ratio' => round($ratio, 2), 'sample' => (int)$cand['n']],
                ];
            }
        }
        return null;
    }

    /** 类目纠正建议：① 标题关键词命中叶子类目 ② cate_code 前两位 → 叶子类目 */
    private function suggestCate(array $ctx, array $catePath): ?array
    {
        $p = $ctx['product'];
        $title = mb_strtolower(trim((string)$p['store_name']));
        $cateMap = $this->cateMap ?: [];
        $best = null;
        if ($title !== '') {
            foreach ($cateMap as $c) {
                if ((int)$c['is_del'] !== 0 || (int)$c['child_count'] > 0 || !empty($c['is_pending'])) continue;
                $name = mb_strtolower((string)$c['name']);
                if (AuditSupport::uLen($name) < 2) continue;
                if (mb_strpos($title, $name) !== false) {
                    $len = AuditSupport::uLen($name);
                    if ($best === null || $len > $best['len']) {
                        $best = ['id' => (int)$c['id'], 'name' => (string)$c['name'], 'len' => $len, 'basis' => '从标题解析', 'confidence' => 0.75];
                    }
                }
            }
        }
        if ($best !== null) {
            unset($best['len']);
            return $best;
        }
        $code = trim((string)($p['cate_code'] ?? ''));
        if (preg_match('/^(\d{2})\d{2}$/', $code, $m)) {
            $targetId = (int)$m[1];
            $c = $cateMap[$targetId] ?? null;
            if ($c && (int)$c['is_del'] === 0 && (int)$c['child_count'] === 0 && empty($c['is_pending'])) {
                return ['id' => (int)$c['id'], 'name' => (string)$c['name'], 'basis' => '类目默认', 'confidence' => 0.6];
            }
        }
        return null;
    }

    // ==================================================================
    // AI 结果合并
    // ==================================================================

    /** 合并 AI 补充：只允许白名单码；只新增或替换 suggestion，不改 level/owner/basis 之外的结论 */
    private function mergeAiIssues(array $issues, array $aiIssues, array $dict): array
    {
        $byCode = [];
        foreach ($issues as $i => $one) $byCode[$one['code']] = $i;
        foreach ($aiIssues as $ai) {
            $code = (string)($ai['code'] ?? '');
            if (!in_array($code, AuditAiSuggestService::ALLOWED_CODES, true)) continue;
            $meta = $dict[$code] ?? null;
            if (!$meta) continue;
            if (isset($byCode[$code])) {
                // 规则已命中：仅当 AI 建议更具体时替换 suggestion（置信度取两者较高）
                $idx = $byCode[$code];
                $cur = (string)($issues[$idx]['suggestion'] ?? '');
                $new = (string)($ai['suggestion'] ?? '');
                if ($new !== '' && $new !== $cur) {
                    $issues[$idx]['suggestion'] = $new;
                    $issues[$idx]['basis'] = 'AI 判断';
                    $issues[$idx]['confidence'] = max((float)$issues[$idx]['confidence'], (float)$ai['confidence']);
                    $issues[$idx]['extra'] = array_merge((array)($issues[$idx]['extra'] ?? []), ['ai' => true]);
                }
                continue;
            }
            $issues[] = [
                'code' => $code,
                'name' => $meta['name'],
                'level' => $meta['level'],
                'owner' => $meta['owner'],
                'field' => (string)($ai['field'] !== '' ? $ai['field'] : $meta['field']),
                'current' => $ai['current'] !== '' ? $ai['current'] : null,
                'suggestion' => $ai['suggestion'] !== '' ? $ai['suggestion'] : null,
                'basis' => 'AI 判断',
                'confidence' => (float)$ai['confidence'],
                'auto_pass' => (int)$meta['auto_pass'],
                'auto_fix' => 0, // AI 补充的问题一律不自动修复（需人工/商户处理）
                'fillable' => 0,
                'weight' => (int)$meta['weight'],
                'extra' => ['ai' => true],
            ];
            $byCode[$code] = count($issues) - 1;
        }
        return $issues;
    }

    // ==================================================================
    // 小工具
    // ==================================================================

    /** 标题归一（去空白/标点/符号，小写）：重复判定用 */
    private function normTitle(string $title): string
    {
        $t = mb_strtolower(trim($title));
        $t = preg_replace('/[\s\x{3000}\p{P}\p{S}]+/u', '', $t);
        return $t === null ? '' : $t;
    }

    /**
     * 从标题解析规格（打包/净含量）。只解析「数字+单位」与「×N 包/袋」两类确定性模式。
     * @return array{net_content:?string,box_spec:?string}
     */
    private function parseSpecFromTitle(string $title): array
    {
        $net = null;
        $box = null;
        $unitPat = '(kg|KG|Kg|g|G|ml|ML|mL|L|千克|公斤|克|升)';
        $packPat = '(包|袋|盒|瓶|只|个|支|条|片|串)';
        if (preg_match('/(\d+(?:\.\d+)?)\s*' . $unitPat . '\s*[*xX×]\s*(\d+)\s*' . $packPat . '/u', $title, $m)) {
            $net = $m[1] . strtolower($m[2]) . '×' . $m[3] . $m[4];
            $box = '1箱' . $m[3] . $m[4];
        } elseif (preg_match('/(\d+(?:\.\d+)?)\s*' . $unitPat . '/u', $title, $m)) {
            $net = $m[1] . strtolower($m[2]);
        }
        // 注意：/ 定界符在字符类内也必须转义（PHP preg 不跳过 [ ]），故写 [\/／]
        if ($box === null && preg_match('/(\d+)\s*' . $packPat . '\s*[\/／]\s*(?:箱|件)/u', $title, $m)) {
            $box = '1箱' . $m[1] . $m[2];
        }
        return ['net_content' => $net, 'box_spec' => $box];
    }

    private function median(array $nums): float
    {
        $n = count($nums);
        if ($n === 0) return 0.0;
        sort($nums, SORT_NUMERIC);
        $mid = intdiv($n, 2);
        if ($n % 2 === 1) return (float)$nums[$mid];
        return ((float)$nums[$mid - 1] + (float)$nums[$mid]) / 2;
    }

    private function gradeText(int $score): string
    {
        if ($score >= 90) return '资料基本合规';
        if ($score >= 75) return '有少量待补';
        if ($score >= 60) return '待补项较多';
        return '资料缺口大';
    }

    private function metaBase(array $opts): array
    {
        return [
            'rule_version' => self::RULE_VERSION,
            'dict_version' => $this->dict->version(),
            'dict_source' => $this->dict->source(),
            'ai_enabled' => (bool)($opts['ai'] ?? $this->ai->enabled()),
        ];
    }
}
