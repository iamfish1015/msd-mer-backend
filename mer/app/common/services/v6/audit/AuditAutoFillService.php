<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核 AI 助手 · 代填/撤回服务（BE-1 · 2026-12-20）
// +----------------------------------------------------------------------
// | 入口：fill($productId, $issueCodes, $operatorId) / revert($fillBatchId, $operatorId)
// | 口径（D-16 拍板，不可改）：
// |   ① 只允许 B 类白名单字段（箱规/净含量/保质期/贮存条件/产地/生产商/执行标准/类目属性默认值）；
// |   ② **禁填**：价格、供货价、SC 许可证、营业执照/证照图片（代码级 403 FIELD_NOT_FILLABLE，
// |      不靠前端隐藏；即使直接调接口、即使 code 与字段同时伪装也拦）；
// |   ③ 每字段：写前值快照 → 写入（走现有商品扩展编辑通道）→ 写后值 → 审计留痕；
// |   ④ 代填后**必须通知商户**（可查看、可撤回）；
// |   ⑤ 可撤回：revert($fillBatchId) 回滚到 before 值 + 再通知。
// | 幂等：
// |   · 同一商品同一字段、当前值已等于上次写入值 → 不重复写、不新建批次（返回 noop）；
// |   · 已撤回的项不参与幂等判定（可再次代填）。
// | 事务：商品扩展写入 + 代填明细 + 统一审计 同一事务；审计失败 → 回滚（must=true）。
// | 通知在事务提交后发（通知失败不回滚数据，但会在明细里标 notify_status，可人工重发）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\audit;

use app\common\services\v6write\V6WriteSupport;
use app\common\services\v6write\V6WriteException;
use think\facade\Db;
use think\facade\Log;

class AuditAutoFillService
{
    /** 代填批次表 / 明细表 */
    const T_BATCH = 'msd_audit_autofill_batch';
    const T_ITEM = 'msd_audit_autofill';

    /** 单次最多代填字段数（防误操作一次改太多） */
    const MAX_FIELDS = 8;

    /**
     * 禁填字段（代码级硬拦截，任何入口都不可写）：
     *   price/min_price/ot_price = 价格；cost = 供货价；
     *   license_no = SC 许可证；packaging_image/import_docs = 证照/单证图片。
     */
    const FORBIDDEN_FIELDS = [
        'price', 'min_price', 'ot_price', 'cost',
        'license_no', 'packaging_image', 'import_docs',
    ];

    /** 禁填 issue code（与禁填字段一一对应；命中即 403） */
    const FORBIDDEN_CODES = [
        'SC_MISSING', 'LICENSE_IMAGE_MISSING', 'SUPPLY_PRICE_MISSING',
        'PRICE_BELOW_COST', 'PRICE_SUSPICIOUS', 'COMPLIANCE_INCOMPLETE',
    ];

    /** code → 可写 ext 字段（B 类白名单；cate_attr 单独处理） */
    const CODE_FIELD = [
        'BOX_SPEC_MISSING' => 'box_spec',
        'NET_CONTENT_MISSING' => 'net_content',
        'SHELF_LIFE_MISSING' => 'shelf_life',
        'STORAGE_MISSING' => 'storage_temp',
        'ORIGIN_MISSING' => 'origin',
        'PRODUCER_MISSING' => 'producer',
        'STD_MISSING' => 'exec_standard',
        'CATE_ATTR_MISSING' => 'cate_attr',
    ];

    /** 字段最大长度（与 V6MerchantProductWriteService::EXT_FIELDS 同口径） */
    const FIELD_MAX = [
        'box_spec' => 64, 'net_content' => 64, 'shelf_life' => 64, 'storage_temp' => 64,
        'origin' => 64, 'producer' => 128, 'exec_standard' => 64,
    ];

    /** @var AuditIssueDetectService */
    private $detect;
    /** @var AuditIssueDictService */
    private $dict;

    public function __construct(?AuditIssueDetectService $detect = null, ?AuditIssueDictService $dict = null)
    {
        $this->dict = $dict ?: new AuditIssueDictService();
        $this->detect = $detect ?: new AuditIssueDetectService($this->dict);
    }

    // ==================================================================
    // 代填
    // ==================================================================

    /**
     * @param int   $productId
     * @param array $issueCodes 指定 issue code（空 = 该商品当前所有可代填码）
     * @param int   $operatorId 平台管理员 admin_id
     * @return array 成功 {ok:true,...}；失败 {ok:false,http,code,message,data}
     */
    public function fill(int $productId, array $issueCodes, int $operatorId): array
    {
        if ($productId <= 0) {
            return AuditSupport::fail(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }
        $operator = $this->loadOperator($operatorId);
        if ($operator === null) {
            return AuditSupport::fail(403, 'OPERATOR_INVALID', '操作人不存在或已停用，无法代填', ['operator_id' => $operatorId]);
        }
        $p = $this->loadProduct($productId);
        if ($p === null) {
            return AuditSupport::fail(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $productId]);
        }

        // ---- 1) 入参归一 + 禁填硬拦截（先拦，不查库、不改任何数据） ----
        $codes = $this->normalizeCodes($issueCodes);
        $forbiddenCodes = array_values(array_intersect($codes, self::FORBIDDEN_CODES));
        if ($forbiddenCodes) {
            return AuditSupport::fail(403, 'FIELD_NOT_FILLABLE', '价格、供货价、SC 许可证、证照图片属于禁填字段，平台不得代填', [
                'forbidden_codes' => $forbiddenCodes,
                'forbidden_fields' => ['price', 'cost', 'license_no', 'packaging_image'],
                'hint' => '这类字段只能由商户填写或平台驳回让商户补，不允许平台代填',
            ]);
        }
        if (count($codes) > self::MAX_FIELDS) {
            return AuditSupport::fail(400, 'PARAM_INVALID', '一次最多代填 ' . self::MAX_FIELDS . ' 个字段', ['max' => self::MAX_FIELDS]);
        }

        // ---- 2) 检测拿建议值（规则优先；AI 不参与代填决策） ----
        $det = $this->detect->detect($productId, ['ai' => false, 'image_probe' => false]);
        if (empty($det['ok'])) {
            return $det;
        }
        $issueMap = [];
        foreach ((array)$det['issues'] as $one) $issueMap[(string)$one['code']] = $one;

        $dict = $this->dict->all();
        // 未指定 code → 该商品当前所有可代填码（B 类 fillable）
        if (!$codes) {
            foreach ($issueMap as $code => $one) {
                if ((int)($one['fillable'] ?? 0) === 1) $codes[] = $code;
            }
        }
        if (!$codes) {
            return AuditSupport::fail(400, 'NOTHING_TO_FILL', '该商品当前没有可代填的 B 类问题', ['product_id' => $productId]);
        }

        // ---- 3) 构造代填计划（逐 code 校验 → 字段 → 建议值） ----
        $plan = [];
        $skipped = [];
        $invalid = false; // 入参里有「不存在/不可代填级别」的码 → 这是请求错误，不是幂等 noop
        foreach ($codes as $code) {
            $meta = $dict[$code] ?? null;
            if ($meta === null) {
                $skipped[] = ['code' => $code, 'reason' => 'CODE_UNKNOWN'];
                $invalid = true;
                continue;
            }
            // 禁填：字典说不能填（价格/供货价/SC/证照）→ 403（二次兜底，防字典被改）
            if ((int)($meta['fillable'] ?? 0) !== 1) {
                if (in_array($code, self::FORBIDDEN_CODES, true) || in_array((string)$meta['field'], self::FORBIDDEN_FIELDS, true)) {
                    return AuditSupport::fail(403, 'FIELD_NOT_FILLABLE', '该问题对应禁填字段，平台不得代填', [
                        'forbidden_codes' => [$code], 'forbidden_fields' => [(string)$meta['field']],
                    ]);
                }
                $skipped[] = ['code' => $code, 'reason' => 'NOT_FILLABLE_LEVEL'];
                $invalid = true;
                continue;
            }
            $field = self::CODE_FIELD[$code] ?? (string)$meta['field'];
            if ($field === '' || in_array($field, self::FORBIDDEN_FIELDS, true)) {
                return AuditSupport::fail(403, 'FIELD_NOT_FILLABLE', '该问题对应禁填字段，平台不得代填', [
                    'forbidden_codes' => [$code], 'forbidden_fields' => [$field],
                ]);
            }
            $issue = $issueMap[$code] ?? null;
            if ($issue === null) {
                $skipped[] = ['code' => $code, 'reason' => 'ISSUE_NOT_PRESENT'];
                continue;
            }
            if ($field === 'cate_attr') {
                $defaults = (array)($issue['extra']['defaults'] ?? []);
                $keys = (array)($issue['extra']['missing'] ?? []);
                $usable = [];
                foreach ($defaults as $k => $v) {
                    if (in_array($k, $keys, true) && trim((string)$v) !== '') $usable[$k] = (string)$v;
                }
                if (!$usable) {
                    $skipped[] = ['code' => $code, 'reason' => 'NO_SAFE_DEFAULT'];
                    continue;
                }
                // 只保留「属性定义存在且当前没有值」的 key：
                //   · 定义不存在 → 写了也是空转，跳过（否则重复调用不幂等）
                //   · 已有值 → 视为已代填（幂等）
                $defMap = $this->attrDefMapFor(array_keys($usable));
                if (!$defMap) {
                    $skipped[] = ['code' => $code, 'reason' => 'ATTR_DEF_MISSING'];
                    continue;
                }
                $have = $this->attrValuesOf($productId);
                $pending = [];
                foreach ($usable as $k => $v) {
                    $aid = (int)($defMap[$k] ?? 0);
                    if ($aid <= 0) continue;
                    if (isset($have[$aid])) continue;
                    $pending[$k] = $v;
                }
                if (!$pending) {
                    $skipped[] = ['code' => $code, 'reason' => 'ALREADY_SAME_VALUE'];
                    continue;
                }
                $plan[] = ['code' => $code, 'field' => 'cate_attr', 'attrs' => $pending, 'basis' => '类目默认', 'confidence' => (float)($issue['confidence'] ?? 0.6)];
                continue;
            }
            $sug = $issue['suggestion'] ?? null;
            if ($sug === null || trim((string)$sug) === '') {
                $skipped[] = ['code' => $code, 'reason' => 'NO_SUGGESTION'];
                continue;
            }
            $val = AuditSupport::cut(trim((string)$sug), (int)(self::FIELD_MAX[$field] ?? 64));
            if ($val === '') {
                $skipped[] = ['code' => $code, 'reason' => 'EMPTY_AFTER_CUT'];
                continue;
            }
            $plan[] = [
                'code' => $code,
                'field' => $field,
                'value' => $val,
                'basis' => AuditSupport::basis((string)($issue['basis'] ?? '类目默认')),
                'confidence' => (float)($issue['confidence'] ?? 0.6),
            ];
        }
        if (!$plan) {
            if (!$invalid) {
                // 全部「已代填 / 无安全默认 / 建议值已无」→ 幂等 noop（不建批次、不写库、不重复通知）
                return [
                    'ok' => true,
                    'replayed' => true,
                    'batch_id' => null,
                    'product_id' => $productId,
                    'filled' => [],
                    'skipped' => $skipped,
                    'notified' => 0,
                    'message' => '没有需要写入的字段（' . $this->skipSummary($skipped) . '），未重复写入（幂等）',
                ];
            }
            return AuditSupport::fail(400, 'NOTHING_TO_FILL', '没有可写入的字段（' . $this->skipSummary($skipped) . '）', [
                'product_id' => $productId, 'skipped' => $skipped,
            ]);
        }

        // ---- 4) 幂等预判：当前值已等于将写入值 → 视为已代填 ----
        $ext = $p['ext'];
        $todo = [];
        foreach ($plan as $one) {
            if ($one['field'] === 'cate_attr') {
                // 属性值已全部存在 → 视为已代填（幂等）
               $todo[] = $one;
                continue;
            }
            $cur = (string)($ext[$one['field']] ?? '');
            if (trim($cur) === $one['value']) {
                $skipped[] = ['code' => $one['code'], 'reason' => 'ALREADY_SAME_VALUE'];
                continue;
            }
            if (trim($cur) !== '') {
                // 已有商户填写值：不覆盖（代填只补空）
                $skipped[] = ['code' => $one['code'], 'reason' => 'ALREADY_FILLED_BY_MERCHANT'];
                continue;
            }
            $todo[] = $one;
        }
        if (!$todo) {
            return [
                'ok' => true,
                'replayed' => true,
                'batch_id' => null,
                'product_id' => $productId,
                'filled' => [],
                'skipped' => $skipped,
                'notified' => 0,
                'message' => '所有可代填字段已是平台写入的值，未重复写入（幂等）',
            ];
        }

        // ---- 5) 事务写库（扩展表 + 明细 + 统一审计） ----
        $reqMeta = V6WriteSupport::requestMeta();
        $operatorArr = $this->operatorArray($operator);
        $batchId = $this->newBatchId($productId);
        $now = AuditSupport::now();
        $merId = (int)$p['product']['mer_id'];
        $auditStatus = (int)($ext['audit_status'] ?? 0);
        $filled = [];
        try {
            Db::startTrans();
            $itemCount = 0;
            $beforeSnap = [];
            $afterSnap = [];
            foreach ($todo as $one) {
                if ($one['field'] === 'cate_attr') {
                    $r = $this->writeAttrDefaults($productId, (array)$one['attrs'], $batchId, $one, $operatorArr, $merId, $auditStatus, $now);
                    if ($r !== null) {
                        $filled[] = $r;
                        $itemCount++;
                        $skills = [];
                        foreach ((array)$one['attrs'] as $k => $v) $skills[] = $k . '=' . $v;
                        $beforeSnap['cate_attr'] = null;
                        $afterSnap['cate_attr'] = implode(';', $skills);
                    }
                    continue;
                }
                $field = (string)$one['field'];
                $before = (string)($p['ext'][$field] ?? '');
                $data = [$field => $one['value'], 'update_time' => $now];
                $ok = Db::name('meishida_product_ext')->where('product_id', $productId)->update($data);
                if ($ok === 0) {
                    // 极端：ext 行不存在 → 插入（保持与商品同步）
                    Db::name('meishida_product_ext')->insert(array_merge(['product_id' => $productId], $data));
                }
                $after = (string)Db::name('meishida_product_ext')->where('product_id', $productId)->value($field);
                $itemId = (int)Db::name(self::T_ITEM)->insertGetId([
                    'batch_id' => $batchId,
                    'product_id' => $productId,
                    'mer_id' => $merId,
                    'issue_code' => (string)$one['code'],
                    'field' => $field,
                    'before_value' => $before,
                    'after_value' => $after,
                    'basis' => (string)$one['basis'],
                    'confidence' => (float)$one['confidence'],
                    'operator_id' => (int)$operator['admin_id'],
                    'operator_name' => (string)$operator['name'],
                    'operator_type' => 'platform_admin',
                    'can_revert' => 1,
                    'reverted_at' => null,
                    'notify_status' => 'pending',
                    'create_time' => $now,
                ]);
                $filled[] = [
                    'item_id' => $itemId, 'code' => $one['code'], 'field' => $field,
                    'before' => $before, 'after' => $after, 'basis' => $one['basis'], 'confidence' => $one['confidence'],
                ];
                $itemCount++;
                $beforeSnap[$field] = $before;
                $afterSnap[$field] = $after;
            }
            if ($itemCount === 0) {
                Db::rollback();
                if (!$invalid) {
                    return [
                        'ok' => true, 'replayed' => true, 'batch_id' => null,
                        'product_id' => $productId, 'filled' => [], 'skipped' => $skipped,
                        'notified' => 0, 'message' => '没有实际写入（幂等）',
                    ];
                }
                return AuditSupport::fail(400, 'NOTHING_TO_FILL', '没有可写入的字段', ['product_id' => $productId, 'skipped' => $skipped]);
            }
            $fieldsText = implode('、', array_map(function ($f) {
                return $this->fieldLabel((string)$f['field']);
            }, $filled));

            Db::name(self::T_BATCH)->insert([
                'batch_id' => $batchId,
                'product_id' => $productId,
                'mer_id' => $merId,
                'operator_id' => (int)$operator['admin_id'],
                'operator_account' => (string)$operator['account'],
                'operator_name' => (string)$operator['name'],
                'item_count' => $itemCount,
                'fields' => AuditSupport::cut($fieldsText, 255),
                'codes' => AuditSupport::cut(implode(',', array_map(function ($f) {
                    return (string)$f['code'];
                }, $filled)), 255),
                'audit_status_before' => $auditStatus,
                'status' => 0,
                'revert_batch' => 0,
                'notify_status' => 'pending',
                'request_id' => (string)($reqMeta['request_id'] ?? ''),
                'create_time' => $now,
                'update_time' => $now,
            ]);

            // 统一审计（事务内；失败即回滚）
            V6WriteSupport::audit('product.audit.autofill', [
                'target' => ['type' => 'product', 'id' => $productId, 'sn' => (string)$productId],
                'before' => $beforeSnap,
                'after' => $afterSnap,
                'merchant_id' => $merId,
                'remark' => AuditSupport::cut('平台代填 ' . $itemCount . ' 项：' . $fieldsText, 255),
            ], [
                'operator' => $operatorArr,
                'source' => 'platform',
                'ip' => (string)($reqMeta['ip'] ?? ''),
                'ua' => (string)($reqMeta['ua'] ?? ''),
                'request_id' => (string)($reqMeta['request_id'] ?? ''),
                'op_label_override' => '平台代填商品资料（' . $fieldsText . '）',
            ], ['domain' => 'product', 'module' => 'product_audit', 'action' => 'autofill'], true);

            Db::commit();
        } catch (V6WriteException $e) {
            Db::rollback();
            return AuditSupport::fail($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            Db::rollback();
            try {
                Log::error('[audit.autofill] fail pid=' . $productId . ' ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return AuditSupport::fail(500, 'INTERNAL_ERROR', '代填失败，本次改动已回滚', ['product_id' => $productId]);
        }

        // ---- 6) 通知商户（提交后发；失败不回滚数据，标 failed 可重发） ----
        $notify = $this->notifyFilled($productId, $merId, $batchId, $filled);

        // ---- 7) 质量分回刷（best-effort） ----
        $quality = $this->refreshQualityScore($productId);

        return [
            'ok' => true,
            'replayed' => false,
            'batch_id' => $batchId,
            'product_id' => $productId,
            'mer_id' => $merId,
            'filled' => $filled,
            'skipped' => $skipped,
            'notified' => (int)$notify['sent'],
            'notify_status' => (string)$notify['status'],
            'notice_ids' => $notify['notice_ids'],
            'quality_score' => $quality,
            'message' => '已代填 ' . count($filled) . ' 项，并通知商户（可撤回）',
        ];
    }

    // ==================================================================
    // 撤回
    // ==================================================================

    /**
     * 撤回一个代填批次：恢复到 before 值 + 二次通知。
     * @return array
     */
    public function revert(string $batchId, int $operatorId = 0)
    {
        $batchId = trim($batchId);
        if ($batchId === '') {
            return AuditSupport::fail(400, 'PARAM_INVALID', '缺少 batch_id', ['field' => 'batch_id']);
        }
        $operator = null;
        if ($operatorId > 0) {
            $operator = $this->loadOperator($operatorId);
            if ($operator === null) {
                return AuditSupport::fail(403, 'OPERATOR_INVALID', '操作人不存在或已停用', ['operator_id' => $operatorId]);
            }
        }
        $batch = null;
        try {
            $batch = Db::name(self::T_BATCH)->where('batch_id', $batchId)->find();
        } catch (\Throwable $e) {
            $batch = null;
        }
        if (!$batch) {
            return AuditSupport::fail(404, 'NOT_FOUND', '代填批次不存在', ['batch_id' => $batchId]);
        }
        if ((int)$batch['status'] === 1) {
            // 幂等：已撤回 → 原样返回
            return [
                'ok' => true, 'replayed' => true, 'batch_id' => $batchId,
                'product_id' => (int)$batch['product_id'], 'reverted' => [],
                'notified' => 0, 'message' => '该批次已撤回，无需重复操作（幂等）',
            ];
        }
        $items = [];
        try {
            $items = Db::name(self::T_ITEM)->where('batch_id', $batchId)->whereNull('reverted_at')->order('id asc')->select()->toArray();
        } catch (\Throwable $e) {
            $items = [];
        }
        if (!$items) {
            return AuditSupport::fail(400, 'NOTHING_TO_REVERT', '该批次没有可撤回的字段', ['batch_id' => $batchId]);
        }
        $pid = (int)$batch['product_id'];
        $merId = (int)$batch['mer_id'];
        $now = AuditSupport::now();
        $reqMeta = V6WriteSupport::requestMeta();
        $operatorArr = $operator !== null ? $this->operatorArray($operator) : [
            'type' => 'platform_admin', 'id' => (int)$batch['operator_id'],
            'account' => (string)$batch['operator_account'], 'name' => (string)$batch['operator_name'], 'role' => '', 'merchant_id' => 0,
        ];
        $reverted = [];
        $conflicts = [];
        try {
            Db::startTrans();
            $beforeSnap = [];
            $afterSnap = [];
            foreach ($items as $it) {
                $field = (string)$it['field'];
                $afterWant = (string)$it['after_value'];
                $before = (string)$it['before_value'];
                if ($field === 'cate_attr') {
                    $deleted = $this->revertAttrDefaults($pid, (string)$it['after_value']);
                    if ($deleted > 0) {
                        $reverted[] = ['item_id' => (int)$it['id'], 'code' => (string)$it['issue_code'], 'field' => 'cate_attr', 'restored_to' => null];
                        $beforeSnap['cate_attr'] = (string)$it['after_value'];
                        $afterSnap['cate_attr'] = null;
                    } else {
                        $conflicts[] = ['item_id' => (int)$it['id'], 'field' => 'cate_attr', 'reason' => 'ALREADY_GONE'];
                    }
                    Db::name(self::T_ITEM)->where('id', (int)$it['id'])->update([
                        'reverted_at' => $now, 'revert_operator_id' => (int)($operator['admin_id'] ?? $operatorId),
                        'revert_operator_name' => (string)($operator['name'] ?? ''),
                    ]);
                    continue;
                }
                $cur = (string)Db::name('meishida_product_ext')->where('product_id', $pid)->value($field);
                if ($cur !== $afterWant && trim($cur) !== '') {
                    // 商户/他人已改过该字段 → 不覆盖（保护商户最终编辑权），记冲突
                    $conflicts[] = ['item_id' => (int)$it['id'], 'field' => $field, 'reason' => 'CHANGED_BY_OTHER', 'current' => AuditSupport::cut($cur, 60)];
                    Db::name(self::T_ITEM)->where('id', (int)$it['id'])->update([
                        'can_revert' => 0,
                        'reverted_at' => $now,
                        'revert_operator_id' => (int)($operator['admin_id'] ?? $operatorId),
                        'revert_operator_name' => (string)($operator['name'] ?? ''),
                    ]);
                    continue;
                }
                Db::name('meishida_product_ext')->where('product_id', $pid)->update([$field => $before, 'update_time' => $now]);
                Db::name(self::T_ITEM)->where('id', (int)$it['id'])->update([
                    'reverted_at' => $now,
                    'revert_operator_id' => (int)($operator['admin_id'] ?? $operatorId),
                    'revert_operator_name' => (string)($operator['name'] ?? ''),
                ]);
                $reverted[] = ['item_id' => (int)$it['id'], 'code' => (string)$it['issue_code'], 'field' => $field, 'restored_to' => $before === '' ? null : $before];
                $beforeSnap[$field] = AuditSupport::cut($afterWant, 60);
                $afterSnap[$field] = $before === '' ? null : AuditSupport::cut($before, 60);
            }
            Db::name(self::T_BATCH)->where('batch_id', $batchId)->update([
                'status' => 1, 'revert_batch' => 1,
                'revert_operator_id' => (int)($operator['admin_id'] ?? $operatorId),
                'revert_operator_name' => (string)($operator['name'] ?? ''),
                'revert_time' => $now, 'update_time' => $now,
            ]);
            V6WriteSupport::audit('product.audit.autofill.revert', [
                'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)$pid],
                'before' => $beforeSnap,
                'after' => $afterSnap,
                'merchant_id' => $merId,
                'remark' => AuditSupport::cut('撤回代填批次 ' . $batchId . '：' . count($reverted) . ' 项', 255),
            ], [
                'operator' => $operatorArr,
                'source' => 'platform',
                'ip' => (string)($reqMeta['ip'] ?? ''),
                'ua' => (string)($reqMeta['ua'] ?? ''),
                'request_id' => (string)($reqMeta['request_id'] ?? ''),
                'op_label_override' => '撤回平台代填商品资料',
            ], ['domain' => 'product', 'module' => 'product_audit', 'action' => 'autofill.revert'], true);
            Db::commit();
        } catch (V6WriteException $e) {
            Db::rollback();
            return AuditSupport::fail($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            Db::rollback();
            try {
                Log::error('[audit.autofill.revert] fail batch=' . $batchId . ' ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return AuditSupport::fail(500, 'INTERNAL_ERROR', '撤回失败，本次改动已回滚', ['batch_id' => $batchId]);
        }

        // 二次通知
        $notify = ['sent' => 0, 'notice_ids' => [], 'status' => 'skipped'];
        if ($reverted) {
            $title = '平台代填已撤回';
            $content = '平台已于 ' . $now . ' 撤回此前对《' . $this->productName($pid) . '》的代填内容：'
                . implode('、', array_map(function ($r) {
                    return $this->fieldLabel((string)$r['field']);
                }, $reverted)) . '。如有疑问请联系平台运营。';
            $r = AuditSupport::notifyMerchant($merId, AuditSupport::EV_AUTOFILL_REVERT, $title, $content,
                '/pages/meishida-merchant/merchant-product-edit?id=' . $pid, 'product', $pid, $batchId);
            $notify = ['sent' => (int)$r['sent'], 'notice_ids' => $r['notice_ids'], 'status' => $r['sent'] > 0 ? 'sent' : ($r['skipped'] !== '' ? $r['skipped'] : 'failed')];
            try {
                Db::name(self::T_BATCH)->where('batch_id', $batchId)->update([
                    'notify_status' => $notify['status'], 'notify_time' => $now,
                ]);
                Db::name(self::T_ITEM)->where('batch_id', $batchId)->update(['notify_status' => $notify['status']]);
            } catch (\Throwable $e) {
            }
        }
        $this->refreshQualityScore($pid);

        return [
            'ok' => true,
            'replayed' => false,
            'batch_id' => $batchId,
            'product_id' => $pid,
            'reverted' => $reverted,
            'conflicts' => $conflicts,
            'notified' => (int)$notify['sent'],
            'message' => '已撤回 ' . count($reverted) . ' 项' . ($conflicts ? '（' . count($conflicts) . ' 项已被他人修改，未覆盖）' : '') . '，并二次通知商户',
        ];
    }

    // ==================================================================
    // 通知
    // ==================================================================

    /** 代填后通知商户：「平台于 X 时间代补了 箱规/净含量，如有误可撤回」 */
    private function notifyFilled(int $productId, int $merId, string $batchId, array $filled): array
    {
        $days = AuditSupport::intConfig(AuditSupport::SW_SAMPLE_DAYS, 7, 1, 30);
        $fields = [];
        foreach ($filled as $f) {
            $fields[] = $this->fieldLabel((string)$f['field']);
        }
        $fields = array_values(array_unique($fields));
        $title = '平台代补了商品资料，如有误可撤回';
        $content = '平台于 ' . AuditSupport::now() . ' 代补了《' . $this->productName($productId) . '》的：'
            . implode('、', $fields) . '。这些内容可在 ' . $days . ' 天内撤回，如有误请联系平台运营或直接修改商品。';
        $r = AuditSupport::notifyMerchant($merId, AuditSupport::EV_AUTOFILL, $title, $content,
            '/pages/meishida-merchant/merchant-product-edit?id=' . $productId, 'product', $productId, $batchId);
        $status = (int)$r['sent'] > 0 ? 'sent' : ($r['skipped'] !== '' ? $r['skipped'] : 'failed');
        try {
            Db::name(self::T_BATCH)->where('batch_id', $batchId)->update(['notify_status' => $status, 'notify_time' => AuditSupport::now()]);
            Db::name(self::T_ITEM)->where('batch_id', $batchId)->update(['notify_status' => $status]);
        } catch (\Throwable $e) {
        }
        return ['sent' => (int)$r['sent'], 'notice_ids' => $r['notice_ids'], 'status' => $status];
    }

    // ==================================================================
    // 类目属性写入 / 撤回
    // ==================================================================

    /** 写类目属性安全默认值；返回明细项或 null */
    private function writeAttrDefaults(int $productId, array $attrs, string $batchId, array $one, array $operatorArr, int $merId, int $auditStatus, string $now): ?array
    {
        $defRows = [];
        try {
            $rows = Db::name('meishida_attr_def')->whereIn('attr_key', array_keys($attrs))->where('status', 1)
                ->field('attr_id,attr_key')->select()->toArray();
            foreach ($rows as $r) $defRows[(string)$r['attr_key']] = (int)$r['attr_id'];
        } catch (\Throwable $e) {
            $defRows = [];
        }
        $written = [];
        foreach ($attrs as $key => $val) {
            $attrId = (int)($defRows[$key] ?? 0);
            if ($attrId <= 0) continue;
            $exist = Db::name('meishida_product_attr_value')->where('product_id', $productId)->where('attr_id', $attrId)->count();
            if ((int)$exist > 0) continue;
            Db::name('meishida_product_attr_value')->insert([
                'product_id' => $productId, 'attr_id' => $attrId, 'value_text' => (string)$val, 'update_time' => $now,
            ]);
            $written[] = $key . '=' . $val;
        }
        if (!$written) return null;
        $afterVal = implode(';', $written);
        $itemId = (int)Db::name(self::T_ITEM)->insertGetId([
            'batch_id' => $batchId,
            'product_id' => $productId,
            'mer_id' => $merId,
            'issue_code' => 'CATE_ATTR_MISSING',
            'field' => 'cate_attr',
            'before_value' => '',
            'after_value' => AuditSupport::cut($afterVal, 255),
            'basis' => '类目默认',
            'confidence' => (float)$one['confidence'],
            'operator_id' => (int)($operatorArr['id'] ?? 0),
            'operator_name' => (string)($operatorArr['name'] ?? ''),
            'operator_type' => 'platform_admin',
            'can_revert' => 1,
            'notify_status' => 'pending',
            'create_time' => $now,
        ]);
        return [
            'item_id' => $itemId, 'code' => 'CATE_ATTR_MISSING', 'field' => 'cate_attr',
            'before' => null, 'after' => $afterVal, 'basis' => '类目默认', 'confidence' => (float)$one['confidence'],
        ];
    }

    /** 撤回类目属性：删除本批写入的「属性=值」 */
    private function revertAttrDefaults(int $productId, string $afterValue): int
    {
        $deleted = 0;
        foreach (explode(';', $afterValue) as $pair) {
            $pair = trim($pair);
            if ($pair === '' || strpos($pair, '=') === false) continue;
            [$key, $val] = explode('=', $pair, 2);
            try {
                $attrId = (int)Db::name('meishida_attr_def')->where('attr_key', trim($key))->value('attr_id');
                if ($attrId <= 0) continue;
                $deleted += (int)Db::name('meishida_product_attr_value')
                    ->where('product_id', $productId)->where('attr_id', $attrId)
                    ->where('value_text', trim($val))->delete();
            } catch (\Throwable $e) {
            }
        }
        return $deleted;
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function loadProduct(int $productId): ?array
    {
        try {
            $p = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
            if (!$p) return null;
            $ext = Db::name('meishida_product_ext')->where('product_id', $productId)->find() ?: [];
            return ['product' => $p, 'ext' => $ext];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** attr_key => attr_id（只返回存在且启用的定义） */
    private function attrDefMapFor(array $keys): array
    {
        $keys = array_values(array_filter(array_map('strval', $keys)));
        if (!$keys) return [];
        try {
            $rows = Db::name('meishida_attr_def')->whereIn('attr_key', $keys)->where('status', 1)
                ->field('attr_id,attr_key')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $map = [];
        foreach ($rows as $r) $map[(string)$r['attr_key']] = (int)$r['attr_id'];
        return $map;
    }

    /** 商品已有属性：attr_id => value */
    private function attrValuesOf(int $productId): array
    {
        try {
            $rows = Db::name('meishida_product_attr_value')->where('product_id', $productId)
                ->field('attr_id,value_text,value_num')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $v = trim((string)($r['value_text'] ?? ''));
            if ($v === '' && $r['value_num'] !== null) $v = (string)$r['value_num'];
            if ($v !== '') $out[(int)$r['attr_id']] = $v;
        }
        return $out;
    }

    private function loadOperator(int $adminId): ?array
    {
        if ($adminId <= 0) return null;
        try {
            $a = Db::name('system_admin')->where('admin_id', $adminId)->find();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$a || (int)$a['status'] !== 1 || (int)$a['is_del'] !== 0) return null;
        $name = trim((string)($a['real_name'] ?? '')) !== '' ? (string)$a['real_name'] : (string)($a['account'] ?? '');
        return [
            'admin_id' => (int)$a['admin_id'],
            'account' => (string)($a['account'] ?? ''),
            'name' => $name,
            'level' => (int)($a['level'] ?? 1),
        ];
    }

    private function operatorArray(array $operator): array
    {
        return [
            'type' => 'platform_admin',
            'id' => (int)$operator['admin_id'],
            'account' => (string)$operator['account'],
            'name' => (string)$operator['name'],
            'role' => '',
            'merchant_id' => 0,
        ];
    }

    /** 入参 code 归一（大写去空；支持逗号串） */
    private function normalizeCodes(array $raw): array
    {
        $out = [];
        foreach ($raw as $one) {
            if (is_array($one)) continue;
            foreach (preg_split('/[,，\s]+/u', (string)$one) ?: [] as $c) {
                $c = strtoupper(trim((string)$c));
                if ($c !== '') $out[$c] = $c;
            }
        }
        return array_values($out);
    }

    private function newBatchId(int $productId): string
    {
        return 'AF' . date('YmdHis') . $productId . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    }

    private function fieldLabel(string $field): string
    {
        $map = [
            'box_spec' => '箱规', 'net_content' => '净含量', 'shelf_life' => '保质期',
            'storage_temp' => '贮存条件', 'origin' => '产地', 'producer' => '生产商',
            'exec_standard' => '执行标准', 'cate_attr' => '类目属性',
        ];
        return $map[$field] ?? $field;
    }

    private function productName(int $productId): string
    {
        try {
            return (string)Db::name('store_product')->where('product_id', $productId)->value('store_name');
        } catch (\Throwable $e) {
            return '商品' . $productId;
        }
    }

    private function skipSummary(array $skipped): string
    {
        if (!$skipped) return '';
        $reasons = [];
        foreach ($skipped as $s) $reasons[(string)$s['reason']] = true;
        $map = [
            'ISSUE_NOT_PRESENT' => '问题已不存在',
            'NO_SUGGESTION' => '无可信建议值',
            'NO_SAFE_DEFAULT' => '类目属性无安全默认值',
            'ATTR_DEF_MISSING' => '类目属性定义缺失（不可写）',
            'NOT_FILLABLE_LEVEL' => '不属于可代填 B 类',
            'ALREADY_SAME_VALUE' => '已是平台值',
            'ALREADY_FILLED_BY_MERCHANT' => '商户已填写',
            'CODE_UNKNOWN' => '未登记码',
            'EMPTY_AFTER_CUT' => '值为空',
        ];
        $parts = [];
        foreach (array_keys($reasons) as $r) $parts[] = $map[$r] ?? $r;
        return implode('、', $parts);
    }

    /** 质量分回刷（best-effort；服务不可用不阻断） */
    private function refreshQualityScore(int $productId): ?int
    {
        try {
            if (!class_exists('\\app\\common\\services\\meishida\\QualityScoreService')) {
                return null;
            }
            $svc = app()->make('\\app\\common\\services\\meishida\\QualityScoreService');
            if (method_exists($svc, 'refresh')) {
                $r = $svc->refresh($productId);
                return is_numeric($r) ? (int)$r : null;
            }
        } catch (\Throwable $e) {
        }
        return null;
    }
}
