<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 商品 CSV 批量导入（预检 / 落库 / 模板）
// +----------------------------------------------------------------------
// |   POST /v6/api/product/import           预检（dry_run=1）与真实导入
// |   GET  /v6/api/product/import/template  CSV 模板文本
// | 为什么新写一个而不是复用 meishida\ProductImportService：
// |   后者的 validateRows()/importRows() 在 2026-12-16 被显式 `throw ValidateException('模板升级中…')`
// |   停用（档位价改按件数），当前**整条链路不可用**；且其 19 列模板与 V6 前端
// |   （product-ops.ts IMPORT_COLUMNS 10 列）不一致。故本类按 V6 契约实现 10 列导入，
// |   落库字段口径**照抄**该服务已验证过的 upsertRow（store_product + attr_value + ext）。
// | 关键口径：
// |   1) 先解析预检：任意行有错 → 400 + 逐行 errors（不落库）；dry_run=1 只校验不落库。
// |   2) 真实导入 ≤200 行/次；整批一个事务（全成或全不成），行级失败会整批回滚并返回原因。
// |   3) 幂等：V6WriteSupport::run（X-Idempotency-Key / idempotency_key / 服务端指纹）。
// |   4) 审计：product.import（AuditCodes 已登记，must=true → 审计失败整批回滚）。
// |   5) 只写 eb_store_product / eb_store_product_attr_value / eb_meishida_product_ext；
// |      不碰价格档位、不碰资金、不改审核队列状态（新建一律 audit_status=0 草稿、is_show=0）。
// |   6) 归属商户：真实导入必须给 mer_id（平台跨商户，不能默认 0）；dry_run 可不给。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\AuditCodes;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;

class V6ProductImportService
{
    /** 单次真实导入上限（老板任务书：≤200 行/次） */
    public const MAX_ROWS = 200;

    /** CSV 文本上限 2MB */
    public const MAX_BYTES = 2097152;

    public const ACT_IMPORT = 'product.import';
    public const OP_IMPORT = AuditCodes::PRODUCT_IMPORT;

    /**
     * 列定义（与前端 product-ops.ts IMPORT_COLUMNS 一一对应；前端按 key 或中文 label 都能认）
     * key => [中文列名, 是否必填, 说明]
     */
    public const COLUMNS = [
        'store_name' => ['商品名称', true, '必填，2~60 字'],
        'cate_name' => ['所属分类', true, '必填，与商品分类树同名（平台目录）'],
        'price' => ['售价', true, '必填，> 0，两位小数'],
        'cost' => ['成本', false, '可空；空 = 未录成本（毛利显示「—」）'],
        'stock' => ['库存', true, '必填，整数 ≥ 0'],
        'unit_name' => ['单位', false, '可空，如：件/箱/袋'],
        'bar_code' => ['商品条码', false, '可空；重复条码会拒'],
        'origin' => ['产地', false, '可空，≤64 字'],
        'shelf_life' => ['保质期', false, '可空，≤64 字，如 12 个月'],
        'storage_temp' => ['储存温度', false, '可空，≤64 字，如 -18℃冷冻'],
    ];

    // ==================================================================
    // 模板
    // ==================================================================

    /** @return array{csv:string,filename:string,columns:array,rows_limit:int,encoding:string} */
    public function template(): array
    {
        $header = [];
        foreach (self::COLUMNS as $key => $meta) {
            $header[] = $meta[0];
        }
        $hint = ['##说明：本行导入时自动忽略'];
        foreach (self::COLUMNS as $key => $meta) {
            $hint[] = $meta[2];
        }
        $sample = [
            '示例商品（请删除本行）',
            '示例分类',
            '12.50',
            '8.00',
            '100',
            '袋',
            '',
            '山东',
            '12 个月',
            '-18℃冷冻',
        ];
        $csv = implode(',', $header) . "\n" . implode(',', $hint) . "\n" . implode(',', $sample) . "\n";

        $columns = [];
        foreach (self::COLUMNS as $key => $meta) {
            $columns[] = ['key' => $key, 'label' => $meta[0], 'required' => (bool)$meta[1], 'tip' => $meta[2]];
        }
        return [
            'csv' => $csv,
            'content' => $csv,
            'filename' => 'v6-product-import-template.csv',
            'columns' => $columns,
            'rows_limit' => self::MAX_ROWS,
            'encoding' => 'UTF-8',
            'note' => '首行表头；以「##」开头的说明行与「示例…」开头的示例行导入时自动忽略。',
        ];
    }

    // ==================================================================
    // 导入入口
    // ==================================================================

    /**
     * @param array $admin  eb_system_admin
     * @param int   $adminId
     * @param array $body   ['mode'=>'rows|text','rows'=>array,'text'=>string,'dry_run'=>0|1,'mer_id'=>int]
     * @return array{http:int,body:array,replayed:bool}
     */
    public function import(array $admin, int $adminId, array $body): array
    {
        $dryRun = (int)($body['dry_run'] ?? 0) === 1;
        $merId = (int)($body['mer_id'] ?? 0);

        // ---- 解析成行（rows / csv 文本两种来源）----
        try {
            $parsed = $this->parseInput($body);
        } catch (V6WriteException $e) {
            return $this->fail($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        }
        $rows = $parsed['rows'];
        $ignored = $parsed['ignored'];

        if (!$rows) {
            return $this->fail(400, 'PARAM_INVALID', '没有可导入的数据行', ['field' => 'rows']);
        }
        if (count($rows) > self::MAX_ROWS) {
            return $this->fail(400, 'IMPORT_TOO_MANY_ROWS', '单次最多导入 ' . self::MAX_ROWS . ' 行', [
                'field' => 'rows',
                'max_rows' => self::MAX_ROWS,
                'got' => count($rows),
            ]);
        }

        $merchant = null;
        if ($merId > 0) {
            $merchant = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->find();
        }
        // 校验（预检与真实导入共用同一套规则）
        $check = $this->validate($rows, $merId, $merchant);

        if ($dryRun) {
            return [
                'http' => 200,
                'body' => V6WriteSupport::okBody([
                    'dry_run' => true,
                    'total' => $check['total'],
                    'ok_count' => $check['valid'],
                    'error_count' => $check['invalid'],
                    'warn_count' => $check['warn'],
                    'rows' => $check['rows'],
                    'ignored' => $ignored,
                    'mer_id' => $merId > 0 ? $merId : null,
                    'mer_name' => $merchant ? (string)$merchant['mer_name'] : null,
                    'rows_limit' => self::MAX_ROWS,
                    'columns' => array_keys(self::COLUMNS),
                ], []),
                'replayed' => false,
            ];
        }

        // ---- 真实导入前置校验 ----
        if ($merId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '真实导入必须指定归属品牌 mer_id（平台跨品牌数据，不能默认 0）', [
                'field' => 'mer_id',
            ]);
        }
        if (!$merchant) {
            return $this->fail(404, 'MERCHANT_NOT_FOUND', '归属品牌不存在或已删除', ['field' => 'mer_id', 'mer_id' => $merId]);
        }
        if ($check['invalid'] > 0) {
            return $this->fail(400, 'IMPORT_VALIDATE_FAILED', '有 ' . $check['invalid'] . ' 行未通过校验，未写入任何数据（见 data.rows）', [
                'field' => 'rows',
                'total' => $check['total'],
                'error_count' => $check['invalid'],
                'rows' => $check['rows'],
            ]);
        }

        $meta = ['operator_type' => AuditCodes::OP_PLATFORM_ADMIN, 'operator_id' => $adminId, 'mer_id' => $merId];
        $idemParams = ['mer_id' => $merId, 'rows' => array_map(static function ($r) {
            return $r['values'];
        }, $check['rows'])];
        // 无客户端幂等键时注入一次性 nonce：避免历史失败响应被服务端指纹永久钉死（见 V6Idem 说明）
        $idemParams = V6Idem::withNonceIfKeyless($idemParams);

        return V6WriteSupport::run(self::ACT_IMPORT, 'platform', $idemParams, $meta, function () use ($admin, $adminId, $merId, $merchant, $check) {
            return $this->execute($admin, $adminId, $merId, (string)$merchant['mer_name'], $check);
        });
    }

    // ==================================================================
    // 入参解析
    // ==================================================================

    /**
     * 支持三种来源：rows 数组（前端已解析）/ text|csv 字符串 / 由控制器先行落地的 rows。
     * @return array{rows:array,ignored:array}
     */
    private function parseInput(array $body): array
    {
        if (!empty($body['rows']) && is_array($body['rows'])) {
            $rows = [];
            foreach (array_values($body['rows']) as $i => $raw) {
                $rows[] = ['line' => $i + 2, 'values' => $this->normalizeRow((array)$raw)];
            }
            return ['rows' => $rows, 'ignored' => []];
        }
        $text = (string)($body['text'] ?? '');
        if ($text === '') {
            throw new V6WriteException(400, 'PARAM_INVALID', '请传入 rows 数组或 CSV 文本（text）', ['field' => 'rows']);
        }
        return $this->parseCsv($text);
    }

    /** CSV 文本 → 行（支持 # 说明行与「示例」行忽略、BOM、GBK 兜底） */
    public function parseCsv(string $raw): array
    {
        if (strlen($raw) > self::MAX_BYTES) {
            throw new V6WriteException(400, 'IMPORT_TOO_LARGE', 'CSV 不超过 2MB', ['field' => 'text']);
        }
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'GBK');
            if (!is_string($converted) || $converted === '') {
                throw new V6WriteException(400, 'IMPORT_ENCODING', 'CSV 编码不支持，请另存为 UTF-8 后重试', ['field' => 'text']);
            }
            $raw = $converted;
        }

        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $header = null;
        $rows = [];
        $ignored = [];
        foreach ($lines as $index => $line) {
            if (trim((string)$line) === '') {
                continue;
            }
            $cells = str_getcsv((string)$line);
            if (!is_array($cells)) {
                $cells = [];
            }
            if ($header === null) {
                $header = [];
                foreach ($cells as $i => $cell) {
                    $key = $this->headerKey((string)$cell);
                    if ($key !== null) {
                        $header[(int)$i] = $key;
                    }
                }
                if (!$header) {
                    throw new V6WriteException(400, 'IMPORT_HEADER', 'CSV 表头无法识别，请下载最新模板', ['field' => 'text']);
                }
                foreach (self::COLUMNS as $key => $meta) {
                    if ($meta[1] && !in_array($key, $header, true)) {
                        throw new V6WriteException(400, 'IMPORT_HEADER', 'CSV 表头缺少必填列「' . $meta[0] . '」', [
                            'field' => 'text',
                            'missing' => $key,
                        ]);
                    }
                }
                continue;
            }
            $lineNo = $index + 1;
            $values = [];
            foreach ($header as $i => $key) {
                $values[$key] = isset($cells[$i]) ? trim((string)$cells[$i]) : '';
            }
            $first = (string)($values['store_name'] ?? '');
            if (strncmp($first, '##', 2) === 0) {
                $ignored[] = ['line' => $lineNo, 'reason' => '字段说明行（自动忽略）'];
                continue;
            }
            if (strncmp($first, '示例', 6) === 0) {
                $ignored[] = ['line' => $lineNo, 'reason' => '示例行（自动忽略）'];
                continue;
            }
            $hasValue = false;
            foreach ($values as $v) {
                if ((string)$v !== '') {
                    $hasValue = true;
                    break;
                }
            }
            if (!$hasValue) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new V6WriteException(400, 'IMPORT_TOO_MANY_ROWS', '单次最多导入 ' . self::MAX_ROWS . ' 行', [
                    'max_rows' => self::MAX_ROWS,
                ]);
            }
            $rows[] = ['line' => $lineNo, 'values' => $values];
        }
        if ($header === null) {
            throw new V6WriteException(400, 'IMPORT_HEADER', 'CSV 表头缺失', ['field' => 'text']);
        }
        return ['rows' => $rows, 'ignored' => $ignored];
    }

    /** 表头 → 列 key（中文 label 或英文 key 均可，忽略空白差异） */
    private function headerKey(string $header): ?string
    {
        $h = trim($header);
        if ($h === '') {
            return null;
        }
        $h = (string)preg_replace('/\s+/u', '', $h);
        foreach (self::COLUMNS as $key => $meta) {
            $label = (string)preg_replace('/\s+/u', '', $meta[0]);
            if ($h === $label || $h === $key) {
                return $key;
            }
        }
        return null;
    }

    /** 行数据归一：只留 10 列 + 中文 label → key 映射 + 去空白 */
    private function normalizeRow(array $raw): array
    {
        $out = [];
        foreach (self::COLUMNS as $key => $meta) {
            $v = $raw[$key] ?? null;
            if ($v === null) {
                $v = $raw[$meta[0]] ?? '';
            }
            $out[$key] = trim((string)$v);
        }
        return $out;
    }

    // ==================================================================
    // 校验（预检与落库共用）
    // ==================================================================

    /**
     * @return array{total:int,valid:int,invalid:int,warn:int,rows:array}
     */
    private function validate(array $rows, int $merId, ?array $merchant): array
    {
        // 分类名 → cate_id（平台目录 mer_id=0）
        $cateMap = [];
        $cateDegraded = false;
        try {
            $cates = Db::name('store_category')->where('mer_id', 0)->field('store_category_id,cate_name')->select()->toArray();
            foreach ($cates as $c) {
                $cateMap[(string)$c['cate_name']] = (int)$c['store_category_id'];
            }
        } catch (\Throwable $e) {
            $cateDegraded = true;
        }

        // 已有商品（同商户同名校验 upsert 目标；条码重复校验）
        $existingByName = [];
        $existingBarcode = [];
        if ($merId > 0) {
            try {
                $prods = Db::name('store_product')->where('mer_id', $merId)->where('is_del', 0)
                    ->field('product_id,store_name,bar_code')->select()->toArray();
                foreach ($prods as $p) {
                    $existingByName[(string)$p['store_name']] = (int)$p['product_id'];
                    $bc = trim((string)$p['bar_code']);
                    if ($bc !== '') {
                        $existingBarcode[$bc] = (int)$p['product_id'];
                    }
                }
            } catch (\Throwable $e) {
                // 查不到已有商品时仍可校验结构（action 一律 create），但会重复建同名商品 → 降级提示
            }
        }

        $total = 0;
        $valid = 0;
        $invalid = 0;
        $warn = 0;
        $seenName = [];
        $seenBarcode = [];
        $out = [];

        foreach ($rows as $row) {
            $total++;
            $values = (array)$row['values'];
            $line = (int)$row['line'];
            $errors = [];
            $warnings = [];

            $name = (string)($values['store_name'] ?? '');
            $nameLen = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
            if ($name === '') {
                $errors[] = '商品名称为空';
            } elseif ($nameLen < 2 || $nameLen > 60) {
                $errors[] = '商品名称长度须 2~60 字（当前 ' . $nameLen . '）';
            }
            if ($name !== '') {
                if (isset($seenName[$name])) {
                    $errors[] = '本批次商品名称重复（与第 ' . $seenName[$name] . ' 行同名）';
                } else {
                    $seenName[$name] = $line;
                }
            }

            $cateName = (string)($values['cate_name'] ?? '');
            $cateId = 0;
            if ($cateName === '') {
                $errors[] = '所属分类为空';
            } elseif ($cateDegraded) {
                $errors[] = '分类数据暂不可读，请稍后重试（未写入任何数据）';
            } elseif (!isset($cateMap[$cateName])) {
                $errors[] = '分类「' . V6WriteSupport::cut($cateName, 20) . '」不存在（平台目录）';
            } else {
                $cateId = (int)$cateMap[$cateName];
            }

            $price = (string)($values['price'] ?? '');
            $priceVal = 0.0;
            if ($price === '') {
                $errors[] = '售价为空';
            } elseif (!preg_match('/^\d+(\.\d{1,2})?$/', $price)) {
                $errors[] = '售价格式不对（最多两位小数，> 0）';
            } else {
                $priceVal = round((float)$price, 2);
                if ($priceVal <= 0) {
                    $errors[] = '售价必须 > 0';
                }
            }

            $costRaw = (string)($values['cost'] ?? '');
            $costVal = null;
            if ($costRaw !== '') {
                if (!preg_match('/^\d+(\.\d{1,2})?$/', $costRaw)) {
                    $errors[] = '成本格式不对（最多两位小数，≥ 0）';
                } else {
                    $costVal = round((float)$costRaw, 2);
                    if ($priceVal > 0 && $costVal > $priceVal) {
                        $warnings[] = '成本（' . $costRaw . '）高于售价（' . $price . '），负毛利';
                    }
                }
            } else {
                $warnings[] = '未填成本（毛利将显示「—」）';
            }

            $stockRaw = (string)($values['stock'] ?? '');
            $stockVal = 0;
            if ($stockRaw === '') {
                $errors[] = '库存为空';
            } elseif (!preg_match('/^\d+$/', $stockRaw)) {
                $errors[] = '库存必须是整数（≥ 0）';
            } else {
                $stockVal = (int)$stockRaw;
            }

            $unitName = (string)($values['unit_name'] ?? '');
            if ($unitName !== '' && (function_exists('mb_strlen') ? mb_strlen($unitName, 'UTF-8') : strlen($unitName)) > 16) {
                $errors[] = '单位不超过 16 字';
            }

            $barCode = (string)($values['bar_code'] ?? '');
            if ($barCode !== '' && strlen($barCode) > 15) {
                $errors[] = '商品条码不超过 15 位';
            }
            if ($barCode !== '') {
                if (isset($existingBarcode[$barCode]) && (!isset($existingByName[$name]) || $existingBarcode[$barCode] !== $existingByName[$name])) {
                    $errors[] = '商品条码「' . $barCode . '」已被其他商品占用';
                }
                if (isset($seenBarcode[$barCode])) {
                    $errors[] = '本批次商品条码重复（与第 ' . $seenBarcode[$barCode] . ' 行重复）';
                } else {
                    $seenBarcode[$barCode] = $line;
                }
            }

            foreach (['origin', 'shelf_life', 'storage_temp'] as $extraKey) {
                $v = (string)($values[$extraKey] ?? '');
                $len = function_exists('mb_strlen') ? mb_strlen($v, 'UTF-8') : strlen($v);
                if ($len > 64) {
                    $errors[] = self::COLUMNS[$extraKey][0] . '不超过 64 字';
                }
            }

            $action = isset($existingByName[$name]) ? 'update' : 'create';
            if ($action === 'update') {
                $warnings[] = '同商户已存在同名商品，将更新其售价/成本/库存/分类';
            }

            if (!$errors) {
                $valid++;
            } else {
                $invalid++;
            }
            if ($warnings) {
                $warn++;
            }

            $out[] = [
                'line' => $line,
                'store_name' => $name !== '' ? $name : null,
                'action' => $action,
                'status' => $errors ? 'fail' : ($warnings ? 'pass_with_warning' : 'pass'),
                'errors' => $errors,
                'warnings' => $warnings,
                'values' => $values,
                'data' => [
                    'store_name' => $name,
                    'cate_id' => $cateId,
                    'cate_name' => $cateName,
                    'price' => $priceVal > 0 ? number_format($priceVal, 2, '.', '') : null,
                    'cost' => $costVal === null ? null : number_format($costVal, 2, '.', ''),
                    'stock' => $stockVal,
                    'unit_name' => $unitName,
                    'bar_code' => $barCode,
                    'origin' => (string)($values['origin'] ?? ''),
                    'shelf_life' => (string)($values['shelf_life'] ?? ''),
                    'storage_temp' => (string)($values['storage_temp'] ?? ''),
                ],
            ];
        }

        return ['total' => $total, 'valid' => $valid, 'invalid' => $invalid, 'warn' => $warn, 'rows' => $out];
    }

    // ==================================================================
    // 落库（单事务，全成或全不成）
    // ==================================================================

    private function execute(array $admin, int $adminId, int $merId, string $merName, array $check): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $auditOpt = array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_PLATFORM]);

        $created = 0;
        $updated = 0;
        $rowsOut = [];
        $now = date('Y-m-d H:i:s');

        Db::transaction(function () use ($check, $merId, $merName, $now, $auditOpt, &$created, &$updated, &$rowsOut) {
            foreach ($check['rows'] as $vr) {
                $d = (array)$vr['data'];
                $pid = $this->upsertRow($d, $merId, $now);
                if ($vr['action'] === 'create') {
                    $created++;
                } else {
                    $updated++;
                }
                $rowsOut[] = [
                    'line' => (int)$vr['line'],
                    'store_name' => (string)$d['store_name'],
                    'action' => (string)$vr['action'],
                    'state' => (string)$vr['action'] === 'create' ? 'created' : 'updated',
                    'product_id' => $pid,
                    'warnings' => (array)$vr['warnings'],
                ];
            }

            V6WriteSupport::audit(
                self::OP_IMPORT,
                [
                    'target' => ['type' => 'merchant', 'id' => $merId, 'sn' => ''],
                    'before' => new \stdClass(),
                    'after' => [
                        'mer_id' => $merId,
                        'created' => $created,
                        'updated' => $updated,
                        'total' => count($check['rows']),
                        'is_import' => 1,
                    ],
                    'merchant_id' => $merId,
                    'module' => 'product',
                    'action' => 'import',
                    'remark' => sprintf(
                        '平台商品批量导入（商户 %d %s）：新增 %d / 更新 %d / 共 %d 行',
                        $merId,
                        V6WriteSupport::cut($merName, 30),
                        $created,
                        $updated,
                        count($check['rows'])
                    ),
                ],
                $auditOpt,
                ['domain' => 'product', 'module' => 'product', 'action' => 'import'],
                true
            );
        });

        return [
            'data' => [
                'dry_run' => false,
                'message' => sprintf('导入完成：新增 %d / 更新 %d / 共 %d 行', $created, $updated, count($rowsOut)),
                'accepted' => $created + $updated,
                'success_count' => $created + $updated,
                'created' => $created,
                'updated' => $updated,
                'total' => count($rowsOut),
                'mer_id' => $merId,
                'mer_name' => $merName,
                'rows' => $rowsOut,
                'rows_limit' => self::MAX_ROWS,
            ],
            'degraded' => [],
        ];
    }

    /**
     * 单行 upsert：eb_store_product + eb_store_product_attr_value + eb_meishida_product_ext
     * 字段口径照抄 meishida\ProductImportService::upsertRow（已验证过的主表/SKU/扩展字段）。
     */
    private function upsertRow(array $d, int $merId, string $now): int
    {
        $name = (string)$d['store_name'];
        $price = (string)($d['price'] ?? '0.00');
        $cost = (string)($d['cost'] ?? '0.00');
        $stock = (int)($d['stock'] ?? 0);
        $cateId = (int)($d['cate_id'] ?? 0);

        $existing = Db::name('store_product')
            ->where('mer_id', $merId)
            ->where('store_name', $name)
            ->where('is_del', 0)
            ->find();

        if ($existing) {
            $productId = (int)$existing['product_id'];
            $update = [
                'price' => $price,
                'stock' => $stock,
                'cost' => $cost,
            ];
            if ($cateId > 0) {
                $update['cate_id'] = $cateId;
            }
            if ((string)($d['unit_name'] ?? '') !== '') {
                $update['unit_name'] = mb_substr((string)$d['unit_name'], 0, 16);
            }
            Db::name('store_product')->where('product_id', $productId)->update($update);
        } else {
            $image = '';
            $productId = (int)Db::name('store_product')->insertGetId([
                'mer_id' => $merId,
                'store_name' => mb_substr($name, 0, 128),
                'store_info' => '',
                'keyword' => '',
                'bar_code' => mb_substr((string)($d['bar_code'] ?? ''), 0, 15),
                'cate_id' => $cateId,
                'unit_name' => (string)($d['unit_name'] ?? '') !== '' ? mb_substr((string)$d['unit_name'], 0, 16) : '件',
                'price' => $price,
                'ot_price' => '0.00',
                'cost' => $cost,
                'min_price' => '0.00',
                'stock' => $stock,
                'image' => $image,
                'slider_image' => '',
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
                throw new V6WriteException(500, 'IMPORT_WRITE_FAILED', '商品主表写入失败（第 ' . $name . ' 行）');
            }
        }

        // 扩展表（产地/保质期/储存温度 + 导入标记；新建为草稿 audit_status=0）
        $ext = [
            'shelf_life' => mb_substr((string)($d['shelf_life'] ?? ''), 0, 64),
            'storage_temp' => mb_substr((string)($d['storage_temp'] ?? ''), 0, 64),
            'origin' => mb_substr((string)($d['origin'] ?? ''), 0, 64),
            'is_import' => 1,
            'update_time' => $now,
        ];
        $hasExt = Db::name('meishida_product_ext')->where('product_id', $productId)->find();
        if ($hasExt) {
            Db::name('meishida_product_ext')->where('product_id', $productId)->update($ext);
        } else {
            $ext['product_id'] = $productId;
            $ext['audit_status'] = 0;
            $ext['price_risk'] = 1;
            $ext['quality_score'] = 0;
            Db::name('meishida_product_ext')->insert($ext);
        }

        // 单规格 SKU：无 SKU 补一条；已有则同步价格/库存（不破坏多规格）
        $skus = Db::name('store_product_attr_value')->where('product_id', $productId)
            ->order('value_id', 'asc')->select()->toArray();
        if (!$skus) {
            $unique = substr(md5($merId . '|' . $productId . '|default|' . microtime(true)), 0, 12);
            Db::name('store_product_attr_value')->insert([
                'product_id' => $productId,
                'detail' => '',
                'sku' => '默认',
                'stock' => $stock,
                'sales' => 0,
                'image' => '',
                'bar_code' => mb_substr((string)($d['bar_code'] ?? ''), 0, 50),
                'cost' => $cost,
                'ot_price' => '0.00',
                'price' => $price,
                'volume' => 0,
                'weight' => 0,
                'unique' => $unique,
                'is_default_select' => 1,
                'is_show' => 1,
            ]);
        } else {
            $first = $skus[0];
            $skuUpdate = ['price' => $price, 'cost' => $cost, 'stock' => $stock];
            if ((string)($first['unique'] ?? '') === '') {
                $skuUpdate['unique'] = substr(md5($merId . '|' . $productId . '|default|' . microtime(true)), 0, 12);
            }
            Db::name('store_product_attr_value')->where('value_id', (int)$first['value_id'])->update($skuUpdate);
        }

        // 质量分重算（best-effort：失败不影响导入结果）
        try {
            app()->make(\app\common\services\meishida\QualityScoreService::class)->recalc($productId);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('[v6gap2] import quality recalc fail pid=' . $productId . ': ' . $e->getMessage());
        }

        // 导入（新建/按名称命中后改价改库存）直写主表：同步补建/回刷 SPU 索引行，
        // 否则导入修改价格的商品在 spu/lst、搜索里仍是旧价（C 端列表/搜索真源 = eb_store_spu）。
        app()->make(\app\common\service\meishida\SpuSyncService::class)->safeSync((int)$productId, (int)$merId);

        return $productId;
    }

    // ==================================================================

    private function fail(int $http, string $code, string $message, $data = null): array
    {
        return ['http' => $http, 'body' => V6WriteSupport::errBody($http, $code, $message, $data), 'replayed' => false];
    }
}
