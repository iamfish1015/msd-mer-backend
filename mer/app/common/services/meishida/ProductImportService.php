<?php
// +----------------------------------------------------------------------
// | 每食达 H：商品批量导入（模板 + 预校验 + 逐行报告 + 确认导入）
// | 表约定（本项目）：无 eb_ 前缀的表用 Db::table，有 eb_ 前缀的表用 Db::name
// |   msd_cate_def / msd_cate_migrate_map  → Db::table
// |   eb_store_product / eb_product_tier_price / eb_meishida_* → Db::name
// | 职责：
// |   1) parseCsv()    CSV（UTF-8/GBK 兜底、去 BOM、表头别名、跳过说明/示例行）
// |   2) validateRows() 逐行预校验：必填 10 项 / 分类 code 存在 / 档位价≥0.01 /
// |                      箱规正整数 / 图片 URL 格式（不发请求）/ 重名警告
// |   3) importRows()   逐行 upsert（store_product + ext + SKU + 档位价 + 参数），
// |                      事务分批 50 行；未通过校验的行跳过并回逐行报告
// | 只做预校验与写入，不联网、不决策审核：新增商品一律 is_show=0 + audit_status=0（草稿）
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ProductImportService
{
    /** 单次导入上限：500 行 / 2MB（与分类 CSV 导入同口径） */
    const MAX_ROWS = 500;
    const MAX_BYTES = 2097152;
    /** 事务分批：每 50 行一个事务（验收口径） */
    const BATCH_SIZE = 50;

    /** 无 eb_ 前缀的两张分类表必须用 Db::table（见类头部注释） */
    const CATE_TABLE = 'msd_cate_def';
    const MIGRATE_MAP_TABLE = 'msd_cate_migrate_map';

    /** 有 eb_ 前缀的表走 Db::name（自动拼 DB_PREFIX） */
    const PRODUCT_TABLE = 'store_product';
    const SKU_TABLE = 'store_product_attr_value';
    const CATEGORY_TABLE = 'store_category';
    const EXT_TABLE = 'meishida_product_ext';
    const ATTR_DEF_TABLE = 'meishida_attr_def';
    const ATTR_VALUE_TABLE = 'meishida_product_attr_value';
    const TIER_TABLE = 'product_tier_price';
    const IMPORT_JOB_TABLE = 'meishida_import_job';
    const IMPORT_ROW_TABLE = 'meishida_import_row';

    /** 客户类型档位（D-034：wholesale 二批 / chain 餐饮连锁 / restaurant 餐饮门店 / canteen 政企校食堂） */
    const CUSTOMER_TYPES = [
        'wholesale' => '二批',
        'chain' => '餐饮连锁',
        'restaurant' => '餐饮门店',
        'canteen' => '政企校食堂',
    ];

    /**
     * 模板列（顺序 = CSV 物理列顺序；与 _tmp/impl-20261212/templates/商品批量导入模板.csv
     * 及后台 pages 的 CSV_HEADER 三处必须完全一致，见 _tmp/impl-20261212/checks/check-import-consistency.mjs）
     * 16 个业务字段中「各档位价」按 4 类客户展开为 4 列 → 共 19 列。
     */
    const HEADER_ORDER = [
        'store_name', 'l1_code', 'l2_code', 'spec_model', 'net_content', 'glaze_rate',
        'process_state', 'storage_temp', 'shelf_life', 'box_spec', 'once_min_count',
        'price_wholesale', 'price_chain', 'price_restaurant', 'price_canteen',
        'image', 'detail_images', 'origin', 'brand_name',
    ];

    /** 列中文名（模板表头 + 报告文案） */
    const HEADER_LABELS = [
        'store_name' => '商品名',
        'l1_code' => '一级分类code',
        'l2_code' => '二级分类code',
        'spec_model' => '规格',
        'net_content' => '净含量',
        'glaze_rate' => '包冰率(%)',
        'process_state' => '加工状态',
        'storage_temp' => '储存方式',
        'shelf_life' => '保质期',
        'box_spec' => '箱规(件/箱)',
        'once_min_count' => '起订量',
        'price_wholesale' => '档位价-二批(元)',
        'price_chain' => '档位价-连锁(元)',
        'price_restaurant' => '档位价-餐饮门店(元)',
        'price_canteen' => '档位价-食堂(元)',
        'image' => '主图URL',
        'detail_images' => '详情图URL',
        'origin' => '产地',
        'brand_name' => '品牌',
    ];

    /** 表头别名（normalize 后匹配；改模板列名时同步改这里） */
    const HEADER_ALIASES = [
        '商品名' => 'store_name',
        '商品名称' => 'store_name',
        'store_name' => 'store_name',
        '一级分类code' => 'l1_code',
        '一级分类编码' => 'l1_code',
        'l1_code' => 'l1_code',
        '一级分类' => 'l1_code',
        '二级分类code' => 'l2_code',
        '二级分类编码' => 'l2_code',
        'l2_code' => 'l2_code',
        '二级分类' => 'l2_code',
        '规格' => 'spec_model',
        '规格型号' => 'spec_model',
        'spec_model' => 'spec_model',
        '净含量' => 'net_content',
        'net_content' => 'net_content',
        '包冰率(%)' => 'glaze_rate',
        '包冰率' => 'glaze_rate',
        'glaze_rate' => 'glaze_rate',
        '加工状态' => 'process_state',
        'process_state' => 'process_state',
        '储存方式' => 'storage_temp',
        '储存' => 'storage_temp',
        'storage_temp' => 'storage_temp',
        '保质期' => 'shelf_life',
        'shelf_life' => 'shelf_life',
        '箱规(件/箱)' => 'box_spec',
        '箱规' => 'box_spec',
        'box_spec' => 'box_spec',
        '起订量' => 'once_min_count',
        '起订量(件)' => 'once_min_count',
        'once_min_count' => 'once_min_count',
        '档位价-二批(元)' => 'price_wholesale',
        '档位价-二批' => 'price_wholesale',
        'price_wholesale' => 'price_wholesale',
        '档位价-连锁(元)' => 'price_chain',
        '档位价-连锁' => 'price_chain',
        'price_chain' => 'price_chain',
        '档位价-餐饮门店(元)' => 'price_restaurant',
        '档位价-餐饮门店' => 'price_restaurant',
        'price_restaurant' => 'price_restaurant',
        '档位价-食堂(元)' => 'price_canteen',
        '档位价-食堂' => 'price_canteen',
        'price_canteen' => 'price_canteen',
        '主图url' => 'image',
        '主图' => 'image',
        'image' => 'image',
        '详情图url' => 'detail_images',
        '详情图' => 'detail_images',
        'detail_images' => 'detail_images',
        '产地' => 'origin',
        'origin' => 'origin',
        '品牌' => 'brand_name',
        '品牌名' => 'brand_name',
        'brand_name' => 'brand_name',
    ];

    /** 必填 10 项（验收口径：10 项标准必填；价格由「价格≥0.01」规则单独约束） */
    const REQUIRED = [
        'store_name' => '商品名',
        'l1_code' => '一级分类code',
        'l2_code' => '二级分类code',
        'spec_model' => '规格',
        'net_content' => '净含量',
        'glaze_rate' => '包冰率',
        'process_state' => '加工状态',
        'storage_temp' => '储存方式',
        'shelf_life' => '保质期',
        'once_min_count' => '起订量',
    ];

    /** 储存方式枚举（config/product_schema.php storage_temp.options） */
    const STORAGE_TEMP_OPTIONS = ['-18℃冷冻', '-25℃冷冻', '冷藏 0-4℃', '冰鲜', '常温'];

    /**
     * 加工状态建议枚举（doc 30 §4.2 + config/attr_templates.php 各二级模板并集）
     * 不在其中只告警不拦截（模板随类目可扩展）
     */
    const PROCESS_STATE_OPTIONS = [
        '生制', '熟制', '调理', '切段', '切片', '整条', '裹粉', '串类',
        '整块', '切块', '切丁', '切丝', '绞肉', '卷类', '整只',
    ];

    /** 图片 URL 上限（store_product.slider_image 为 2000 字符，主图 256） */
    const MAX_SLIDER_CHARS = 2000;

    /** @var array|null 分类定义缓存 code => row */
    private $cateCache = null;
    /** @var array|null 旧分类 → 新 code 映射缓存 new_code => old_category_id */
    private $mapCache = null;
    /** @var array|null 平台旧分类名 => [id...] */
    private $platformCateCache = null;
    /** @var array|null 库中已有商品名集合（仅用于 create/update 提示） */
    private $existingNames = null;
    /** @var array|null 表头别名归一缓存 */
    private $aliasCache = null;
    /** @var array attr_key => attr_id */
    private $attrIdCache = [];

    // ==================================================================
    // 对外：CSV 解析 / 预校验 / 导入
    // ==================================================================

    /**
     * 解析 CSV 文本 → 逐行数据（含 __line 物理行号）
     * - 去 BOM；非 UTF-8 按 GBK 兜底转码
     * - 首行为表头（中文或内部 key 均可，见 HEADER_ALIASES）
     * - 跳过：空行、说明行（首列以 ## 开头）、示例行（商品名以「示例」开头）
     * 返回 ['rows'=>[], 'ignored'=>[['line'=>,'reason'=>]], 'header'=>[内部key...]]
     */
    public function parseCsv(string $raw): array
    {
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        if ($raw === '') {
            throw new ValidateException('CSV 内容为空');
        }
        if (strlen($raw) > self::MAX_BYTES) {
            throw new ValidateException('CSV 不超过 2MB');
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'GBK');
            if (!is_string($converted) || $converted === '') {
                throw new ValidateException('CSV 编码不支持，请另存为 UTF-8 编码后重试');
            }
            $raw = $converted;
        }

        $lines = preg_split('/\r\n|\r|\n/', $raw);
        if (!is_array($lines)) {
            $lines = [];
        }
        $alias = $this->aliasMap();
        $header = null;
        $rows = [];
        $ignored = [];

        foreach ($lines as $index => $line) {
            $line = (string)$line;
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line);
            if (!is_array($cells)) {
                $cells = [];
            }
            $lineNo = $index + 1;

            if ($header === null) {
                $header = [];
                foreach ($cells as $i => $cell) {
                    $key = $this->headerKey((string)$cell, $alias);
                    if ($key !== null) {
                        $header[(int)$i] = $key;
                    }
                }
                $missing = [];
                foreach (self::HEADER_ORDER as $key) {
                    if (!in_array($key, $header, true)) {
                        $missing[] = self::HEADER_LABELS[$key];
                    }
                }
                if ($missing) {
                    throw new ValidateException('CSV 表头缺少列：' . implode('、', $missing) . '（请下载最新模板）');
                }
                continue;
            }

            $row = ['__line' => $lineNo];
            foreach ($header as $i => $key) {
                $row[$key] = isset($cells[$i]) ? trim((string)$cells[$i]) : '';
            }

            // 说明行（首列 ## 开头）与示例行（商品名以「示例」开头）自动忽略
            $first = isset($row['store_name']) ? (string)$row['store_name'] : '';
            if (strncmp($first, '##', 2) === 0) {
                $ignored[] = ['line' => $lineNo, 'reason' => '字段说明行（自动忽略）'];
                continue;
            }
            if (strncmp($first, '示例', 6) === 0) {
                $ignored[] = ['line' => $lineNo, 'reason' => '示例行（自动忽略）'];
                continue;
            }

            $hasValue = false;
            foreach (self::HEADER_ORDER as $key) {
                if ((string)($row[$key] ?? '') !== '') {
                    $hasValue = true;
                    break;
                }
            }
            if (!$hasValue) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new ValidateException('单次最多导入 ' . self::MAX_ROWS . ' 行');
            }
            $rows[] = $row;
        }

        if ($header === null) {
            throw new ValidateException('CSV 表头缺失');
        }
        if (!$rows) {
            throw new ValidateException('CSV 无有效数据行（说明行与示例行会被忽略）');
        }
        return ['rows' => $rows, 'ignored' => $ignored, 'header' => array_values($header)];
    }

    /** 模板表头（供后台「下载模板」按钮/文档使用） */
    public static function templateHeader(): array
    {
        $header = [];
        foreach (self::HEADER_ORDER as $key) {
            $header[] = self::HEADER_LABELS[$key];
        }
        return $header;
    }

    /** 模板说明行（与表头同列数） */
    public static function templateHints(): array
    {
        return [
            '##说明##（本行勿删，导入时自动忽略）',
            '一级2位数字：11-17/21-25/31-32 或 99',
            '二级4位数字：须属于左侧一级（如 1101）',
            '规格型号≤40字：如 8-10 / 500-700g/片',
            '净含量≤64字：如 500g/袋',
            '0-100 的数字（可带%，如 15）',
            '生制/熟制/调理/切段/切片/整条/裹粉/串类',
            '必填：-18℃冷冻 / -25℃冷冻 / 冷藏 0-4℃ / 冰鲜 / 常温',
            '≤64字：如 12个月',
            '选填·正整数：每箱件数（如 20）',
            '必填·正整数≥1：件/箱',
            '选填·≥0.01：二批(wholesale)价',
            '选填·≥0.01：餐饮连锁(chain)价',
            '选填·≥0.01：餐饮门店(restaurant)价',
            '选填·≥0.01：政企校食堂(canteen)价',
            '选填但建议填：http(s):// 或 / 开头',
            '选填：多张用英文竖线 | 分隔，最多 9 张',
            '选填：省/市或国家',
            '选填：品牌名≤64字',
        ];
    }

    /**
     * 逐行预校验（纯校验，不写库）
     * 返回 {total, valid, warn, invalid, required_count, rule_count, rows[]}
     * rows[] = {line, store_name, status(pass|warn|fail), action(create|update),
     *           errors[], warnings[], data{...规范化后用于导入的数据}}
     */
    public function validateRows(array $rows): array
    {
        // 2026-12-16：档位价改为按件数（1 件档=对外批发价 + 最多 2 个更多件数档），旧四类导入模板暂停使用，避免导入坏数据。
        throw new ValidateException('批量导入模板升级中（档位价改为按件数），暂停导入；请先手工录入，等新模板上线后再用');
        $rows = array_values($rows);
        if (!$rows) {
            throw new ValidateException('没有可校验的数据行');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new ValidateException('单次最多校验 ' . self::MAX_ROWS . ' 行');
        }

        $cats = $this->loadCategories();
        $existing = $this->loadExistingNames();
        $seen = [];
        $result = [
            'total' => 0,
            'valid' => 0,
            'warn' => 0,
            'invalid' => 0,
            'required_count' => count(self::REQUIRED),
            'rule_count' => 6,
            'rows' => [],
        ];

        foreach ($rows as $index => $raw) {
            $line = (int)($raw['__line'] ?? ($index + 2));
            $row = $this->normalizeRow((array)$raw);
            $errors = [];
            $warnings = [];

            $this->checkRequired($row, $errors);
            $this->checkCategory($row, $cats, $errors);
            $this->checkNumbers($row, $errors);
            $this->checkEnums($row, $errors, $warnings);
            $priceResult = $this->checkPrices($row, $errors, $warnings);
            $this->checkImages($row, $errors, $warnings);
            $this->checkTexts($row, $errors, $warnings);

            // 文件内重复商品名 → 警告（后一行覆盖前一行）
            $name = (string)$row['store_name'];
            if ($name !== '') {
                if (isset($seen[$name])) {
                    $warnings[] = '商品名与文件第 ' . $seen[$name] . ' 行重复，导入时后一行覆盖前一行';
                } else {
                    $seen[$name] = $line;
                }
            }
            // 库中同名 → 提示 upsert 口径（validateRows 不含 merId，只能给全局提示）
            $action = ($name !== '' && isset($existing[$name])) ? 'update' : 'create';
            if ($action === 'update') {
                $warnings[] = '库中已存在同名商品：导入时按「所选商户内同名」更新，不会新建重复商品';
            }

            // 分类 → 旧分类 ID（P1 迁移前通过映射表/同名旧分类反查；查不到给警告）
            $cateId = 0;
            if ((string)$row['l2_code'] !== '' && !$errors) {
                $cateId = $this->resolveCateId($cats, (string)$row['l2_code'], $warnings);
            }

            $status = $errors ? 'fail' : ($warnings ? 'warn' : 'pass');
            if ($status === 'fail') {
                $result['invalid']++;
            } elseif ($status === 'warn') {
                $result['warn']++;
                $result['valid']++;
            } else {
                $result['valid']++;
            }
            $result['total']++;
            $result['rows'][] = [
                'line' => $line,
                'store_name' => $name,
                'status' => $status,
                'action' => $action,
                'errors' => $errors,
                'warnings' => $warnings,
                'data' => $this->buildRowData($row, $priceResult, $cateId, $cats),
            ];
        }
        return $result;
    }

    /**
     * 确认导入：逐行 upsert（事务分批 50 行）
     * 返回 {mer_id, mer_name, total, created, updated, skipped, failed, batch_size, batches, rows[]}
     * - errors 非空的行：跳过（计入 skipped），不写库
     * - 单个批次失败：回滚该批后逐行独立事务重试，避免一行拖垮 50 行
     */
    public function importRows(array $rows, int $merId): array
    {
        throw new ValidateException('批量导入模板升级中（档位价改为按件数），暂停导入；请先手工录入，等新模板上线后再用');
        if ($merId <= 0) {
            throw new ValidateException('请选择归属商户（mer_id）');
        }
        $merchant = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$merchant) {
            throw new ValidateException('商户不存在或已删除');
        }

        $validation = $this->validateRows($rows);
        $report = [
            'mer_id' => $merId,
            'mer_name' => (string)($merchant['mer_name'] ?? ''),
            'total' => $validation['total'],
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'batch_size' => self::BATCH_SIZE,
            'batches' => 0,
            'rows' => [],
        ];

        $valid = [];
        foreach ($validation['rows'] as $vr) {
            if ($vr['status'] === 'fail') {
                $report['skipped']++;
                $report['rows'][] = [
                    'line' => $vr['line'],
                    'store_name' => $vr['store_name'],
                    'action' => $vr['action'],
                    'state' => 'fail',
                    'product_id' => 0,
                    'errors' => $vr['errors'],
                    'warnings' => $vr['warnings'],
                ];
                continue;
            }
            $valid[] = $vr;
        }

        $chunks = array_chunk($valid, self::BATCH_SIZE);
        foreach ($chunks as $chunk) {
            $report['batches']++;
            $batchResults = [];
            try {
                Db::transaction(function () use ($chunk, $merId, &$batchResults) {
                    foreach ($chunk as $vr) {
                        $batchResults[] = $this->upsertRow($vr, $merId);
                    }
                });
                foreach ($batchResults as $one) {
                    $this->mergeRowResult($report, $one);
                }
            } catch (\Throwable $e) {
                // 整批回滚 → 逐行独立事务（行级错误不影响同批其他行）
                foreach ($chunk as $vr) {
                    $one = null;
                    try {
                        Db::transaction(function () use ($vr, $merId, &$one) {
                            $one = $this->upsertRow($vr, $merId);
                        });
                        if (is_array($one)) {
                            $this->mergeRowResult($report, $one);
                        } else {
                            $report['failed']++;
                            $report['rows'][] = [
                                'line' => $vr['line'],
                                'store_name' => $vr['store_name'],
                                'action' => $vr['action'],
                                'state' => 'fail',
                                'product_id' => 0,
                                'errors' => ['写入未返回结果'],
                                'warnings' => $vr['warnings'],
                            ];
                        }
                    } catch (\Throwable $e2) {
                        $report['failed']++;
                        $report['rows'][] = [
                            'line' => $vr['line'],
                            'store_name' => $vr['store_name'],
                            'action' => $vr['action'],
                            'state' => 'fail',
                            'product_id' => 0,
                            'errors' => ['写入失败：' . $e2->getMessage()],
                            'warnings' => $vr['warnings'],
                        ];
                    }
                }
            }
        }

        usort($report['rows'], function ($a, $b) {
            return (int)$a['line'] <=> (int)$b['line'];
        });
        $this->writeImportJob($merId, $report);
        return $report;
    }

    // ==================================================================
    // 校验子规则（验收 6 类：必填 / 分类 / 价格 / 箱规 / 图片 / 重名）
    // ==================================================================

    /** 规则①：必填 10 项 */
    private function checkRequired(array $row, array &$errors): void
    {
        foreach (self::REQUIRED as $key => $label) {
            if ((string)($row[$key] ?? '') === '') {
                $errors[] = '「' . $label . '」必填';
            }
        }
    }

    /** 规则②：一级/二级分类 code 必须存在、层级正确、启用、二级属于一级 */
    private function checkCategory(array $row, array $cats, array &$errors): void
    {
        $l1 = (string)($row['l1_code'] ?? '');
        $l2 = (string)($row['l2_code'] ?? '');

        if ($l1 !== '') {
            if (!preg_match('/^\d{2}$/', $l1)) {
                $errors[] = '一级分类code 必须是 2 位数字（如 11）';
            } elseif (!isset($cats[$l1])) {
                $errors[] = '一级分类code「' . $l1 . '」不存在';
            } elseif ((int)$cats[$l1]['tier'] !== 1) {
                $errors[] = '分类code「' . $l1 . '」不是一级分类';
            } elseif ((int)$cats[$l1]['status'] !== 1) {
                $errors[] = '一级分类「' . (string)$cats[$l1]['name'] . '」已停用';
            }
        }

        if ($l2 !== '') {
            if (!preg_match('/^\d{4}$/', $l2)) {
                $errors[] = '二级分类code 必须是 4 位数字（如 1101）';
            } elseif (!isset($cats[$l2])) {
                $errors[] = '二级分类code「' . $l2 . '」不存在';
            } elseif ((int)$cats[$l2]['tier'] !== 2) {
                $errors[] = '分类code「' . $l2 . '」不是二级分类';
            } elseif ((int)$cats[$l2]['status'] !== 1) {
                $errors[] = '二级分类「' . (string)$cats[$l2]['name'] . '」已停用';
            } elseif ($l1 !== '' && (string)$cats[$l2]['parent_code'] !== $l1) {
                $errors[] = '二级分类「' . $l2 . '」不属于一级分类「' . $l1 . '」';
            }
        }
    }

    /** 规则③（数字部分）：包冰率 0-100 / 起订量正整数 / 箱规正整数 */
    private function checkNumbers(array $row, array &$errors): void
    {
        $glaze = (string)$row['glaze_rate'];
        if ($glaze !== '') {
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $glaze)) {
                $errors[] = '包冰率必须是 0-100 的数字（可带 %，最多两位小数）';
            } else {
                $num = (float)$glaze;
                if ($num < 0 || $num > 100) {
                    $errors[] = '包冰率必须在 0-100 之间';
                }
            }
        }

        $moq = (string)$row['once_min_count'];
        if ($moq !== '' && (!preg_match('/^\d+$/', $moq) || (int)$moq < 1)) {
            $errors[] = '起订量必须是正整数（≥1）';
        }

        $box = (string)$row['box_spec'];
        if ($box !== '' && (!preg_match('/^\d+$/', $box) || (int)$box < 1)) {
            $errors[] = '箱规必须是正整数（每箱件数，≥1）';
        }
    }

    /** 规则③（枚举部分）：储存方式严格枚举；加工状态建议枚举（不符只警告） */
    private function checkEnums(array $row, array &$errors, array &$warnings): void
    {
        $storage = (string)$row['storage_temp'];
        if ($storage !== '' && !in_array($storage, self::STORAGE_TEMP_OPTIONS, true)) {
            $errors[] = '储存方式只能是：' . implode(' / ', self::STORAGE_TEMP_OPTIONS);
        }
        $process = (string)$row['process_state'];
        if ($process !== '' && !in_array($process, self::PROCESS_STATE_OPTIONS, true)) {
            $warnings[] = '加工状态「' . $process . '」不在标准枚举内，仍会写入（建议用：'
                . implode('/', array_slice(self::PROCESS_STATE_OPTIONS, 0, 8)) . '）';
        }
    }

    /**
     * 规则④：档位价 —— 至少填一档、每档≥0.01、最多两位小数
     * @return array customer_type => price(float)
     */
    private function checkPrices(array $row, array &$errors, array &$warnings): array
    {
        $prices = [];
        foreach (self::CUSTOMER_TYPES as $type => $label) {
            $key = 'price_' . $type;
            $value = (string)($row[$key] ?? '');
            if ($value === '') {
                continue;
            }
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $value)) {
                $errors[] = '档位价-'.$label.' 格式错误（须为数字，最多两位小数）';
                continue;
            }
            $num = round((float)$value, 2);
            if ($num < 0.01) {
                $errors[] = '档位价-'.$label.' 必须 ≥ 0.01 元';
                continue;
            }
            if ($num > 999999.99) {
                $errors[] = '档位价-'.$label.' 过大（≤999999.99 元）';
                continue;
            }
            $prices[$type] = $num;
        }
        if (!$prices) {
            $errors[] = '至少填写一档档位价，且价格 ≥ 0.01 元';
        } elseif (count($prices) < count(self::CUSTOMER_TYPES)) {
            $missing = [];
            foreach (self::CUSTOMER_TYPES as $type => $label) {
                if (!isset($prices[$type])) {
                    $missing[] = $label;
                }
            }
            $warnings[] = '缺少客户类型档位价：' . implode('、', $missing) . '（该类型买家暂无法报价）';
        }
        return $prices;
    }

    /** 规则⑤：图片 URL 只校验格式（http(s):// 或站内 / 开头），不发请求 */
    private function checkImages(array &$row, array &$errors, array &$warnings): void
    {
        $main = (string)$row['image'];
        $mains = [];
        if ($main !== '') {
            $parts = preg_split('/[|｜]/u', $main);
            if (!is_array($parts)) {
                $parts = [$main];
            }
            foreach ($parts as $part) {
                $part = trim((string)$part);
                if ($part === '') {
                    continue;
                }
                if (!$this->isImageUrl($part)) {
                    $errors[] = '主图URL 格式错误（须 http(s):// 或站内 / 开头）：' . mb_substr($part, 0, 60);
                } elseif (mb_strlen($part) > 255) {
                    $errors[] = '主图URL 过长（≤255 字符）';
                }
                $mains[] = $part;
            }
            if (count($mains) > 3) {
                $warnings[] = '主图超过 3 张，仅前 3 张生效';
                $mains = array_slice($mains, 0, 3);
            }
        }
        if (!$mains) {
            $warnings[] = '未填主图URL，导入后需补图才能上架';
        }

        $detailRaw = (string)$row['detail_images'];
        $details = [];
        if ($detailRaw !== '') {
            $parts = preg_split('/[|｜]/u', $detailRaw);
            if (!is_array($parts)) {
                $parts = [$detailRaw];
            }
            foreach ($parts as $part) {
                $part = trim((string)$part);
                if ($part === '') {
                    continue;
                }
                if (!$this->isImageUrl($part)) {
                    $errors[] = '详情图URL 格式错误（须 http(s):// 或站内 / 开头）：' . mb_substr($part, 0, 60);
                } elseif (mb_strlen($part) > 255) {
                    $errors[] = '详情图URL 过长（≤255 字符）';
                }
                $details[] = $part;
            }
            if (count($details) > 9) {
                $warnings[] = '详情图超过 9 张，仅前 9 张生效';
                $details = array_slice($details, 0, 9);
            }
        }
        $row['__mains'] = $mains;
        $row['__details'] = $details;

        // 主图 + 详情图合计写入 store_product.slider_image（varchar 2000；P0-3：统一逗号串，不再写 JSON 数组串）
        $sliderCsv = implode(',', array_merge($mains, $details));
        if (mb_strlen($sliderCsv) > self::MAX_SLIDER_CHARS) {
            $errors[] = '主图+详情图 URL 总长度超过 ' . self::MAX_SLIDER_CHARS . ' 字符，请减少图片数量或缩短链接';
        }
    }

    /** 规则⑥（文本部分）：长度/格式；重名警告在 validateRows 主流程 */
    private function checkTexts(array $row, array &$errors, array &$warnings): void
    {
        if (mb_strlen((string)$row['store_name']) > 60) {
            $errors[] = '商品名不能超过 60 字';
        }
        if (mb_strlen((string)$row['spec_model']) > 40) {
            $errors[] = '规格不能超过 40 字';
        }
        if (mb_strlen((string)$row['net_content']) > 64) {
            $errors[] = '净含量不能超过 64 字';
        }
        if (mb_strlen((string)$row['shelf_life']) > 64) {
            $errors[] = '保质期不能超过 64 字';
        }
        if (mb_strlen((string)$row['origin']) > 64) {
            $errors[] = '产地不能超过 64 字';
        }
        if (mb_strlen((string)$row['brand_name']) > 64) {
            $errors[] = '品牌不能超过 64 字';
        }
        $shelf = (string)$row['shelf_life'];
        if ($shelf !== '' && !preg_match('/^\d+\s*(个)?\s*(月|天|日|年)$/u', $shelf)) {
            $warnings[] = '保质期「' . $shelf . '」不是「12个月」这类规范写法，仍会写入';
        }
    }

    private function isImageUrl(string $url): bool
    {
        if ($url === '' || preg_match('/\s/u', $url)) {
            return false;
        }
        return preg_match('#^(https?://[^\s",<>]+|/[^\s",<>]*)$#i', $url) === 1;
    }

    // ==================================================================
    // 行数据处理
    // ==================================================================

    /** 把原始行按内部 key 规范化（别名/中文表头均可；去除 %、货币符号、千分位） */
    private function normalizeRow(array $raw): array
    {
        $alias = $this->aliasMap();
        $lookup = [];
        foreach ($raw as $key => $value) {
            if ((string)$key === '__line') {
                continue;
            }
            $normalizedKey = $this->normalizeHeaderKey((string)$key);
            if (isset($alias[$normalizedKey])) {
                $lookup[$alias[$normalizedKey]] = $value;
            } elseif (in_array((string)$key, self::HEADER_ORDER, true)) {
                $lookup[(string)$key] = $value;
            }
        }

        $row = [];
        foreach (self::HEADER_ORDER as $key) {
            $value = array_key_exists($key, $lookup) ? $lookup[$key] : (array_key_exists($key, $raw) ? $raw[$key] : '');
            if (is_array($value)) {
                $value = implode('|', array_map(function ($item) {
                    return is_scalar($item) ? trim((string)$item) : '';
                }, $value));
            }
            $value = trim((string)$value);
            $value = preg_replace('/[\x00-\x1F\x7F]+/u', '', $value);
            if (!is_string($value)) {
                $value = '';
            }
            $row[$key] = $this->cleanValueByKey($key, $value);
        }
        return $row;
    }

    private function cleanValueByKey(string $key, string $value): string
    {
        if ($value === '') {
            return '';
        }
        switch ($key) {
            case 'l1_code':
            case 'l2_code':
                $value = str_replace([' ', '　'], '', $value);
                if (preg_match('/^(\d+)\.0+$/', $value, $m)) {
                    $value = $m[1];
                }
                return $value;
            case 'glaze_rate':
                $value = str_replace(['%', '％', ' '], '', $value);
                return $value;
            case 'once_min_count':
            case 'box_spec':
                return str_replace([' ', '　', ','], '', $value);
            case 'price_wholesale':
            case 'price_chain':
            case 'price_restaurant':
            case 'price_canteen':
                return str_replace(['¥', '￥', '元', ',', ' '], '', $value);
            default:
                return $value;
        }
    }

    /** 组装导入用数据（含规范化后的图片、档位价、分类信息、旧 cate_id） */
    private function buildRowData(array $row, array $prices, int $cateId, array $cats): array
    {
        $l1 = (string)$row['l1_code'];
        $l2 = (string)$row['l2_code'];
        return [
            'store_name' => (string)$row['store_name'],
            'cate_l1' => $l1,
            'cate_l1_name' => isset($cats[$l1]) ? (string)$cats[$l1]['name'] : '',
            'cate_l2' => $l2,
            'cate_l2_name' => isset($cats[$l2]) ? (string)$cats[$l2]['name'] : '',
            'cate_id' => $cateId,
            'spec_model' => (string)$row['spec_model'],
            'net_content' => (string)$row['net_content'],
            'glaze_rate' => (string)$row['glaze_rate'],
            'process_state' => (string)$row['process_state'],
            'storage_temp' => (string)$row['storage_temp'],
            'shelf_life' => (string)$row['shelf_life'],
            'box_spec' => (string)$row['box_spec'],
            'once_min_count' => (int)$row['once_min_count'],
            'prices' => $prices,
            'main_images' => isset($row['__mains']) && is_array($row['__mains']) ? $row['__mains'] : [],
            'detail_images' => isset($row['__details']) && is_array($row['__details']) ? $row['__details'] : [],
            'origin' => (string)$row['origin'],
            'brand_name' => (string)$row['brand_name'],
        ];
    }

    // ==================================================================
    // 写库：逐行 upsert
    // ==================================================================

    /**
     * 单行 upsert：
     *  eb_store_product（商品主表）+ eb_meishida_product_ext（冻品/仓储扩展）
     *  + eb_store_product_attr_value（单规格 SKU）+ eb_product_tier_price（客户类型档位价）
     *  + eb_meishida_product_attr_value（规格型号/加工状态/分类code 参数）
     * 返回 {line, store_name, action(create|update), state(created|updated), product_id, warnings}
     */
    private function upsertRow(array $vr, int $merId): array
    {
        $d = (array)$vr['data'];
        $now = date('Y-m-d H:i:s');
        $warnings = array_values((array)$vr['warnings']);
        $prices = (array)$d['prices'];
        $price = $prices ? round((float)min($prices), 2) : 0.0;
        $name = (string)$d['store_name'];

        $existing = Db::name(self::PRODUCT_TABLE)
            ->where('mer_id', $merId)
            ->where('store_name', $name)
            ->where('is_del', 0)
            ->find();

        $mainImages = array_values(array_filter((array)$d['main_images']));
        $detailImages = array_values(array_filter((array)$d['detail_images']));
        $image = $mainImages ? (string)$mainImages[0] : '';
        $gallery = array_values(array_filter(array_merge($mainImages, $detailImages)));
        // P0-3：slider_image 统一逗号串（历史写入 JSON 串会导致 C 端轮播/详情图裂图、后台编辑报图片格式错误）
        $sliderCsv = implode(',', $gallery);
        if (mb_strlen($sliderCsv) > self::MAX_SLIDER_CHARS) {
            throw new ValidateException('轮播图/详情图 URL 总长度超过 ' . self::MAX_SLIDER_CHARS . ' 字符');
        }

        if (!$existing) {
            $cateId = (int)$d['cate_id'];
            if ($cateId <= 0) {
                $warnings[] = '该二级分类暂无旧分类ID映射，cate_id 暂记 0（分类code 已写入参数表，待 P1 迁移回填）';
            }
            $productId = (int)Db::name(self::PRODUCT_TABLE)->insertGetId([
                'mer_id' => $merId,
                'store_name' => mb_substr($name, 0, 128),
                'store_info' => '',
                'keyword' => '',
                'bar_code' => '',
                'cate_id' => $cateId,
                'unit_name' => '件',
                'price' => $price,
                'ot_price' => 0,
                'cost' => 0,
                'min_price' => 0,
                'stock' => 0,
                'once_min_count' => max(1, (int)$d['once_min_count']),
                'image' => $image,
                'slider_image' => $sliderCsv,
                'is_show' => 0,
                'status' => 1,
                'is_del' => 0,
                'mer_status' => 1,
                'spec_type' => 0,
                'type' => 0,
                'delivery_free' => 1,
                'extension_type' => 0,
                'is_gift_bag' => 0,
                'create_time' => $now,
            ]);
            if ($productId <= 0) {
                throw new ValidateException('商品主表写入失败');
            }
            $action = 'create';
        } else {
            $productId = (int)$existing['product_id'];
            $update = [
                'cate_id' => (int)$d['cate_id'] > 0 ? (int)$d['cate_id'] : (int)$existing['cate_id'],
                'price' => $price,
                'once_min_count' => max(1, (int)$d['once_min_count']),
            ];
            if ($image !== '') {
                $update['image'] = $image;
            }
            if ($gallery) {
                $update['slider_image'] = $sliderCsv;
            }
            Db::name(self::PRODUCT_TABLE)->where('product_id', $productId)->update($update);
            $action = 'update';
        }

        // 扩展表：必填冻品字段始终写入；选填字段仅 CSV 有值时覆盖（避免空值清掉已有资料）
        $ext = [
            'net_content' => mb_substr((string)$d['net_content'], 0, 64),
            'glaze_rate' => mb_substr((string)$d['glaze_rate'] . '%', 0, 32),
            'shelf_life' => mb_substr((string)$d['shelf_life'], 0, 64),
            'storage_temp' => mb_substr((string)$d['storage_temp'], 0, 64),
            'update_time' => $now,
        ];
        if ((string)$d['brand_name'] !== '') {
            $ext['brand_name'] = mb_substr((string)$d['brand_name'], 0, 64);
        }
        if ((string)$d['origin'] !== '') {
            $ext['origin'] = mb_substr((string)$d['origin'], 0, 64);
        }
        if ((string)$d['box_spec'] !== '') {
            $ext['box_spec'] = mb_substr('1箱=' . (string)$d['box_spec'] . '件', 0, 64);
        }
        $hasExt = Db::name(self::EXT_TABLE)->where('product_id', $productId)->find();
        if ($hasExt) {
            Db::name(self::EXT_TABLE)->where('product_id', $productId)->update($ext);
        } else {
            $ext['product_id'] = $productId;
            if ($action === 'create') {
                $ext['audit_status'] = 0; // 草稿：不直接上架
                $ext['price_risk'] = 1;   // 未设红线价
            }
            Db::name(self::EXT_TABLE)->insert($ext);
        }

        // SKU：单规格则补一条；已有多规格沿用首个 SKU（不破坏现有规格）
        $skus = Db::name(self::SKU_TABLE)->where('product_id', $productId)
            ->order('value_id asc')->select()->toArray();
        if (!$skus) {
            $unique = $this->makeUnique($merId, $productId, (string)$d['spec_model']);
            // attr_value.image 为 varchar(128)，超长 URL 不硬塞（主图仍保存在 store_product.image）
            $skuImage = ($image !== '' && mb_strlen($image) <= 128) ? $image : '';
            Db::name(self::SKU_TABLE)->insert([
                'product_id' => $productId,
                'detail' => '',
                'sku' => mb_substr((string)$d['spec_model'] !== '' ? (string)$d['spec_model'] : '默认', 0, 128),
                'stock' => 0,
                'sales' => 0,
                'image' => $skuImage,
                'bar_code' => '',
                'cost' => 0,
                'ot_price' => 0,
                'price' => $price,
                'volume' => 0,
                'weight' => 0,
                'unique' => $unique,
                'is_default_select' => 1,
                'is_show' => 1,
            ]);
            $skuUnique = $unique;
        } else {
            $skuUnique = (string)($skus[0]['unique'] ?? '');
            $valueId = (int)($skus[0]['value_id'] ?? 0);
            if ($skuUnique === '') {
                $skuUnique = $this->makeUnique($merId, $productId, (string)$d['spec_model']);
            }
            $skuUpdate = ['price' => $price, 'unique' => $skuUnique];
            if ($image !== '' && mb_strlen($image) <= 128) {
                $skuUpdate['image'] = $image;
            }
            if ($valueId > 0) {
                Db::name(self::SKU_TABLE)->where('value_id', $valueId)->update($skuUpdate);
            }
            if (count($skus) > 1) {
                $warnings[] = '商品为多规格（' . count($skus) . ' 个 SKU），档位价仅写入首个 SKU';
            }
        }

        // 档位价：按「商品 + SKU」全量替换（只动本 SKU，避免清掉其他规格）
        $this->saveTierPrices($productId, $skuUnique, $prices, max(1, (int)$d['once_min_count']));

        // 冻品参数：规格型号 / 加工状态 / 新分类 code（P1 迁移前先落参数表）
        $this->saveAttrValue($productId, 'spec_model', '规格型号', (string)$d['spec_model'], 'basic', 1, 20, $now);
        $this->saveAttrValue($productId, 'process_state', '加工状态', (string)$d['process_state'], 'process', 1, 30, $now);
        $this->saveAttrValue($productId, 'cate_l1', '分类一级code', (string)$d['cate_l1'], 'cate', 0, 200, $now);
        $this->saveAttrValue($productId, 'cate_l2', '分类二级code', (string)$d['cate_l2'], 'cate', 0, 210, $now);

        // P0-3：导入/更新后自动重算质量分（不再等运营手动「重算」）
        try {
            app()->make(\app\common\services\meishida\QualityScoreService::class)->recalc($productId);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('import product quality recalc fail pid=' . $productId . ': ' . $e->getMessage());
        }

        return [
            'line' => (int)$vr['line'],
            'store_name' => $name,
            'action' => $action,
            'state' => $action === 'create' ? 'created' : 'updated',
            'product_id' => $productId,
            'errors' => [],
            'warnings' => $warnings,
        ];
    }

    /** 档位价全量替换：eb_product_tier_price（product_id + attr_unique 维度） */
    private function saveTierPrices(int $productId, string $skuUnique, array $prices, int $minQty): void
    {
        if ($skuUnique === '') {
            throw new ValidateException('SKU 唯一值缺失，无法写入档位价');
        }
        Db::name(self::TIER_TABLE)->where('product_id', $productId)
            ->where('attr_unique', $skuUnique)->delete();
        if (!$prices) {
            return;
        }
        $version = (int)Db::name(self::TIER_TABLE)->max('price_version') + 1;
        $rows = [];
        foreach (self::CUSTOMER_TYPES as $type => $label) {
            if (!isset($prices[$type])) {
                continue;
            }
            $rows[] = [
                'product_id' => $productId,
                'attr_unique' => $skuUnique,
                'customer_type' => $type,
                'min_qty' => max(1, $minQty),
                'price' => round((float)$prices[$type], 2),
                'price_version' => $version,
                'status' => 1,
            ];
        }
        if ($rows) {
            Db::name(self::TIER_TABLE)->insertAll($rows);
        }
    }

    /** 商品参数 upsert（attr_def 不存在则按 PortalProduct 口径自动建定义） */
    private function saveAttrValue(int $productId, string $attrKey, string $name, string $value,
                                   string $group, int $showInDetail, int $sort, string $now): void
    {
        if ($value === '') {
            return;
        }
        $attrId = $this->attrKeyId($attrKey, $name, $group, $showInDetail, $sort, $now);
        if ($attrId <= 0) {
            return;
        }
        $numeric = is_numeric($value) ? (float)$value : null;
        $data = [
            'value_text' => mb_substr($value, 0, 255),
            'value_num' => $numeric,
            'update_time' => $now,
        ];
        $exists = Db::name(self::ATTR_VALUE_TABLE)->where('product_id', $productId)
            ->where('attr_id', $attrId)->find();
        if ($exists) {
            Db::name(self::ATTR_VALUE_TABLE)->where('id', $exists['id'])->update($data);
        } else {
            Db::name(self::ATTR_VALUE_TABLE)->insert(array_merge([
                'product_id' => $productId,
                'attr_id' => $attrId,
            ], $data));
        }
    }

    private function attrKeyId(string $attrKey, string $name, string $group, int $showInDetail,
                               int $sort, string $now): int
    {
        if (isset($this->attrIdCache[$attrKey])) {
            return (int)$this->attrIdCache[$attrKey];
        }
        $row = Db::name(self::ATTR_DEF_TABLE)->where('attr_key', $attrKey)->find();
        if ($row) {
            $id = (int)$row['attr_id'];
        } else {
            $id = (int)Db::name(self::ATTR_DEF_TABLE)->insertGetId([
                'attr_key' => $attrKey,
                'name' => mb_substr($name, 0, 48),
                'grp' => $group,
                'type' => 'text',
                'unit' => '',
                'required_level' => $group === 'cate' ? 0 : 1,
                'show_in_detail' => $showInDetail,
                'searchable' => 0,
                'is_custom' => 1,
                'sort' => $sort,
                'status' => 1,
                'create_time' => $now,
            ]);
        }
        $this->attrIdCache[$attrKey] = $id;
        return $id;
    }

    /** SKU unique：char(12)，按商户+商品+规格散列（同一商品多规格也不会撞） */
    private function makeUnique(int $merId, int $productId, string $spec): string
    {
        return substr(md5($merId . '|' . $productId . '|' . $spec . '|' . microtime(true)), 0, 12);
    }

    // ==================================================================
    // 分类 / 旧分类映射 / 已有商品名
    // ==================================================================

    /** 分类定义全量（msd_cate_def 无 eb_ 前缀 → Db::table） */
    private function loadCategories(): array
    {
        if (is_array($this->cateCache)) {
            return $this->cateCache;
        }
        try {
            $rows = Db::table(self::CATE_TABLE)
                ->field('code,parent_code,name,tier,status')
                ->select()->toArray();
        } catch (\Throwable $e) {
            throw new ValidateException('分类定义表（msd_cate_def）不可用，请先部署分类体系 v3');
        }
        $map = [];
        foreach ($rows as $row) {
            $map[(string)$row['code']] = $row;
        }
        $this->cateCache = $map;
        return $map;
    }

    /** 旧分类 → 新 code 映射（msd_cate_migrate_map 无 eb_ 前缀 → Db::table；表不存在时容错为空） */
    private function loadMigrateMap(): array
    {
        if (is_array($this->mapCache)) {
            return $this->mapCache;
        }
        $map = [];
        try {
            $rows = Db::table(self::MIGRATE_MAP_TABLE)
                ->where('migrated', 1)
                ->field('old_category_id,new_code')
                ->select()->toArray();
            foreach ($rows as $row) {
                $map[(string)$row['new_code']] = (int)$row['old_category_id'];
            }
        } catch (\Throwable $e) {
            $map = []; // P1 迁移前映射表可能未就绪，退化为同名反查
        }
        $this->mapCache = $map;
        return $map;
    }

    /** 平台旧分类名 => [store_category_id...]（仅用于同名反查兜底） */
    private function loadPlatformCategories(): array
    {
        if (is_array($this->platformCateCache)) {
            return $this->platformCateCache;
        }
        $map = [];
        try {
            $rows = Db::name(self::CATEGORY_TABLE)
                ->where('mer_id', 0)
                ->field('store_category_id,cate_name')
                ->select()->toArray();
            foreach ($rows as $row) {
                $name = (string)$row['cate_name'];
                if (!isset($map[$name])) {
                    $map[$name] = [];
                }
                $map[$name][] = (int)$row['store_category_id'];
            }
        } catch (\Throwable $e) {
            $map = [];
        }
        $this->platformCateCache = $map;
        return $map;
    }

    /**
     * 二级 code → 旧分类ID（cate_id）
     * 顺序：① msd_cate_migrate_map 反查 ② 平台旧分类同名唯一命中 ③ 返回 0 并告警
     */
    private function resolveCateId(array $cats, string $l2Code, array &$warnings): int
    {
        $map = $this->loadMigrateMap();
        if (isset($map[$l2Code]) && (int)$map[$l2Code] > 0) {
            return (int)$map[$l2Code];
        }
        if (!isset($cats[$l2Code])) {
            return 0;
        }
        $name = (string)$cats[$l2Code]['name'];
        $platform = $this->loadPlatformCategories();
        if (isset($platform[$name]) && count($platform[$name]) === 1) {
            return (int)$platform[$name][0];
        }
        $warnings[] = '新分类「' . $l2Code . ' ' . $name . '」暂无旧分类映射：cate_id 暂记 0，分类 code 已写入参数表，'
            . '待 P1 分类迁移（cate_l1/cate_l2）后回填';
        return 0;
    }

    /** 库中已有商品名集合（仅用于 create/update 提示，取上限 5000 条防大表） */
    private function loadExistingNames(): array
    {
        if (is_array($this->existingNames)) {
            return $this->existingNames;
        }
        $set = [];
        try {
            $names = Db::name(self::PRODUCT_TABLE)
                ->where('is_del', 0)
                ->limit(5000)
                ->column('store_name');
            foreach ($names as $name) {
                $set[(string)$name] = 1;
            }
        } catch (\Throwable $e) {
            $set = [];
        }
        $this->existingNames = $set;
        return $set;
    }

    // ==================================================================
    // 导入台账 / 结果汇总
    // ==================================================================

    private function mergeRowResult(array &$report, array $one): void
    {
        if (($one['state'] ?? '') === 'created') {
            $report['created']++;
        } else {
            $report['updated']++;
        }
        $report['rows'][] = [
            'line' => (int)($one['line'] ?? 0),
            'store_name' => (string)($one['store_name'] ?? ''),
            'action' => (string)($one['action'] ?? ''),
            'state' => (string)($one['state'] ?? ''),
            'product_id' => (int)($one['product_id'] ?? 0),
            'errors' => [],
            'warnings' => (array)($one['warnings'] ?? []),
        ];
    }

    /** 导入台账（eb_meishida_import_job / import_row，d-product-p0.sql 已建表；写失败不阻断导入） */
    private function writeImportJob(int $merId, array $report): void
    {
        try {
            $jobId = (int)Db::name(self::IMPORT_JOB_TABLE)->insertGetId([
                'mer_id' => $merId,
                'uid' => 0,
                'file_name' => 'CSV 商品批量导入',
                'total' => (int)$report['total'],
                'ok' => (int)$report['created'] + (int)$report['updated'],
                'failed' => (int)$report['skipped'] + (int)$report['failed'],
                'status' => 1,
                'report_json' => json_encode([
                    'created' => $report['created'],
                    'updated' => $report['updated'],
                    'skipped' => $report['skipped'],
                    'failed' => $report['failed'],
                    'batch_size' => $report['batch_size'],
                    'batches' => $report['batches'],
                ], JSON_UNESCAPED_UNICODE),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
            if ($jobId <= 0) {
                return;
            }
            $rows = [];
            foreach (array_slice((array)$report['rows'], 0, self::MAX_ROWS) as $item) {
                $rows[] = [
                    'job_id' => $jobId,
                    'line_no' => (int)($item['line'] ?? 0),
                    'product_id' => (int)($item['product_id'] ?? 0),
                    'action' => mb_substr((string)($item['action'] ?? ''), 0, 16),
                    'state' => (string)($item['state'] ?? '') === 'fail' ? 'fail' : 'ok',
                    'error' => mb_substr(
                        implode('；', array_merge((array)($item['errors'] ?? []), (array)($item['warnings'] ?? []))),
                        0,
                        255
                    ),
                ];
            }
            if ($rows) {
                Db::name(self::IMPORT_ROW_TABLE)->insertAll($rows);
            }
        } catch (\Throwable $e) {
            // 台账写失败不影响导入结果
        }
    }

    // ==================================================================
    // 表头归一化工具
    // ==================================================================

    /** 表头别名 map（归一化后的别名/key => 内部 key） */
    private function aliasMap(): array
    {
        if (is_array($this->aliasCache)) {
            return $this->aliasCache;
        }
        $map = [];
        foreach (self::HEADER_ALIASES as $alias => $key) {
            $map[$this->normalizeHeaderKey((string)$alias)] = $key;
        }
        foreach (self::HEADER_ORDER as $key) {
            $map[$this->normalizeHeaderKey($key)] = $key;
        }
        $this->aliasCache = $map;
        return $map;
    }

    private function headerKey(string $cell, array $alias): ?string
    {
        $normalized = $this->normalizeHeaderKey($cell);
        if ($normalized === '') {
            return null;
        }
        return isset($alias[$normalized]) ? $alias[$normalized] : null;
    }

    /** 表头归一：去 BOM/空白/全角括号，转小写 */
    private function normalizeHeaderKey(string $raw): string
    {
        $raw = str_replace(["\xEF\xBB\xBF", ' ', "\t", "\r", "\n", '　'], '', $raw);
        $raw = strtr($raw, [
            '（' => '(',
            '）' => ')',
            '：' => ':',
            '／' => '/',
            '＊' => '*',
        ]);
        return mb_strtolower($raw, 'UTF-8');
    }
}
