<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核 AI 助手 · 绿道与抽检服务（BE-1 · 2026-12-20）
// +----------------------------------------------------------------------
// | 绿道口径（D-16 拍板，先跑 2 周）：
// |   ① 开关 msd_audit_greenpass_enabled 默认 0；关着一律 403 GREENPASS_DISABLED；
// |   ② 前置：商品待审(audit_status=1) + **只有 A 类 issue** + A 类已全部规则自动修复；
// |   ③ 通过后：audit_status=3、is_show=1、写 pending_verify=1（eb_msd_audit_sample，7 天到期）；
// |   ④ 抽检：按件数抽（默认 5%，新商户 20%，= 每 20 / 5 件抽 1 件）+ 强制抽检入口；
// |   ⑤ 抽检不通过：回滚该商品（驳回态、下架） + 该 issue code 字典自动降级为「人工」。
// | 说明（为什么 A 类只有 3 个码）：
// |   「纯形式问题」里**能被机器确定性修复**的只有：计量单位缺失（可补默认单位）、
// |   类目错配（可由类目编码/标题纠正）、主图比例（需重新出图，故只标记不自动修）。
// |   其余 21 个码是 B 代填 / C 整改 / D 红线，任何一条出现都不进绿道。
// | 幂等：
// |   · 商品已通过且有未撤销的抽检记录 → 原样返回（不重复写、不重复建任务）；
// |   · 抽检驳回重复调用 → 第二次返回 409（状态已变更），不产生第二条回滚记录。
// +----------------------------------------------------------------------

namespace app\common\services\v6\audit;

use app\common\services\v6write\V6WriteSupport;
use app\common\services\v6write\V6WriteException;
use think\facade\Db;
use think\facade\Log;

class AuditGreenPassService
{
    /** 抽检表 */
    const T_SAMPLE = 'msd_audit_sample';

    /** 单批最多件数 */
    const MAX_BATCH = 50;

    /** 待抽检状态 */
    const SAMPLE_PENDING = 0;   // 待抽检（任务已生成，未处理）
    const SAMPLE_PASS = 1;      // 抽检通过
    const SAMPLE_REJECT = 2;    // 抽检不通过（已回滚）
    const SAMPLE_EXPIRED = 3;   // 已过期（7 天未抽，视为通过）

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
    // 绿道通过
    // ==================================================================

    /**
     * 单商品绿道通过。
     * @param array $opts ['force_sample'=>bool 演练/人工指定抽检, 'dry_run'=>bool 只判定不写]
     * @return array
     */
    public function tryPass(int $productId, array $opts = [], int $operatorId = 0): array
    {
        if (!AuditSupport::switchOn(AuditSupport::SW_GREENPASS, '0')) {
            return AuditSupport::fail(403, 'GREENPASS_DISABLED', '绿道自动通过未开启（开关 msd_audit_greenpass_enabled=0）', [
                'switch' => AuditSupport::SW_GREENPASS,
            ]);
        }
        if ($productId <= 0) {
            return AuditSupport::fail(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }
        $p = $this->loadProduct($productId);
        if ($p === null) {
            return AuditSupport::fail(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $productId]);
        }
        $ext = $p['ext'];
        $merId = (int)$p['product']['mer_id'];
        $auditStatus = (int)($ext['audit_status'] ?? 0);

        // 幂等：已通过 + 有未撤销抽检记录 → 原样返回
        if ($auditStatus === 3) {
            $exist = $this->findActiveSample($productId);
            if ($exist) {
                return [
                    'ok' => true, 'replayed' => true, 'product_id' => $productId,
                    'audit_status' => 3, 'is_show' => (int)$p['product']['is_show'],
                    'pending_verify' => 1, 'sample_id' => (int)$exist['sample_id'],
                    'is_sampled' => (int)$exist['is_sampled'],
                    'expire_time' => (string)$exist['expire_time'],
                    'fixed' => [], 'message' => '该商品已通过绿道，未重复处理（幂等）',
                ];
            }
        }
        if ($auditStatus !== 1) {
            return AuditSupport::fail(400, 'NOT_PENDING', '只有待审核商品可以走绿道', [
                'product_id' => $productId, 'audit_status' => $auditStatus,
            ]);
        }

        // ---- 1) 检测：只允许 A 类 ----
        $det = $this->detect->detect($productId, ['ai' => false]);
        if (empty($det['ok'])) return $det;
        $issues = (array)$det['issues'];
        $blocking = [];
        $aIssues = [];
        foreach ($issues as $one) {
            if ((string)$one['level'] === 'A') {
                $aIssues[] = $one;
            } else {
                $blocking[] = $one;
            }
        }
        if ($blocking) {
            return AuditSupport::fail(409, 'GREENPASS_NOT_ELIGIBLE', '存在非 A 类问题，不能走绿道（需人工审核）', [
                'product_id' => $productId,
                'blocking' => array_values(array_map(static function ($i) {
                    return ['code' => $i['code'], 'level' => $i['level'], 'name' => $i['name']];
                }, $blocking)),
            ]);
        }

        // ---- 2) A 类自动修复（规则；不调 AI） ----
        // dry_run 只判定「能不能修」，**不写库**（否则演练会真的改商品，且会让真跑时无 A 可修）
        $isDryRun = !empty($opts['dry_run']);
        $fix = $this->autoFixA($productId, $aIssues, $ext, $operatorId, !$isDryRun);
        if (!empty($fix['error'])) {
            return $fix['error'];
        }
        if (!empty($fix['unfixable'])) {
            return AuditSupport::fail(409, 'GREENPASS_NOT_AUTOFIXED', 'A 类问题无法全部自动修复，不能走绿道', [
                'product_id' => $productId,
                'unfixable' => $fix['unfixable'],
            ]);
        }
        // 修复后复检（仍未通过说明修复没生效/有新增）
        if (!$isDryRun && ($fix['fixed'] || $fix['changed'])) {
            $det2 = $this->detect->detect($productId, ['ai' => false]);
            $leftA = [];
            foreach ((array)($det2['issues'] ?? []) as $one) {
                if ((string)$one['level'] === 'A') $leftA[] = $one['code'];
            }
            if ($leftA) {
                return AuditSupport::fail(409, 'GREENPASS_NOT_AUTOFIXED', 'A 类问题复检未通过，不能走绿道', [
                    'product_id' => $productId, 'left' => $leftA,
                ]);
            }
        }
        if ($isDryRun) {
            return [
                'ok' => true, 'dry_run' => true, 'product_id' => $productId,
                'eligible' => true, 'a_issues' => array_values(array_map(static function ($i) {
                    return $i['code'];
                }, $aIssues)), 'fixed' => $fix['fixed'],
                'message' => '符合绿道条件（演练模式未写入）',
            ];
        }

        // ---- 3) 抽检抽样决策 ----
        $sample = $this->decideSample($merId, !empty($opts['force_sample']));

        // ---- 4) 事务：通过 + 抽检任务 ----
        $now = AuditSupport::now();
        $expire = date('Y-m-d H:i:s', time() + $sample['days'] * 86400);
        $reqMeta = V6WriteSupport::requestMeta();
        $operatorArr = $this->operatorArray($operatorId);
        $sampleId = 0;
        try {
            Db::startTrans();
            Db::name('meishida_product_ext')->where('product_id', $productId)->update([
                'audit_status' => 3,
                'audit_time' => $now,
                'reject_reason' => '',
                'update_time' => $now,
            ]);
            Db::name('store_product')->where('product_id', $productId)->update([
                'status' => 1,
                'is_show' => 1,
            ]);
            $sampleId = (int)Db::name(self::T_SAMPLE)->insertGetId([
                'product_id' => $productId,
                'mer_id' => $merId,
                'batch_key' => date('Ymd') . '-' . $productId,
                'pending_verify' => 1,
                'is_sampled' => $sample['is_sampled'] ? 1 : 0,
                'sample_rate' => $sample['rate'],
                'sample_status' => self::SAMPLE_PENDING,
                'fixed_codes' => AuditSupport::cut(implode(',', array_map(static function ($f) {
                    return (string)$f['code'];
                }, $fix['fixed'])), 255),
                'greenpass_time' => $now,
                'expire_time' => $expire,
                'operator_id' => $operatorId,
                'operator_name' => (string)$operatorArr['name'],
                'sample_admin_id' => 0,
                'sample_time' => null,
                'sample_remark' => '',
                'rolled_back' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            V6WriteSupport::audit('product.audit.greenpass', [
                'target' => ['type' => 'product', 'id' => $productId, 'sn' => (string)$productId],
                'before' => ['audit_status' => 1, 'is_show' => (int)$p['product']['is_show']],
                'after' => [
                    'audit_status' => 3, 'is_show' => 1, 'pending_verify' => 1,
                    'sample_id' => $sampleId, 'is_sampled' => $sample['is_sampled'] ? 1 : 0,
                    'fixed_codes' => implode(',', array_map(static function ($f) {
                        return (string)$f['code'];
                    }, $fix['fixed'])),
                ],
                'merchant_id' => $merId,
                'remark' => AuditSupport::cut('绿道自动通过（A 类自动修复 ' . count($fix['fixed']) . ' 项，' . ($sample['is_sampled'] ? '已抽检' : '待抽检') . '）', 255),
            ], [
                'operator' => $operatorArr,
                'source' => 'platform',
                'ip' => (string)($reqMeta['ip'] ?? ''),
                'ua' => (string)($reqMeta['ua'] ?? ''),
                'request_id' => (string)($reqMeta['request_id'] ?? ''),
                'op_label_override' => '商品绿道自动通过',
            ], ['domain' => 'product', 'module' => 'product_audit', 'action' => 'greenpass'], true);
            Db::commit();
        } catch (V6WriteException $e) {
            Db::rollback();
            return AuditSupport::fail($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            Db::rollback();
            try {
                Log::error('[audit.greenpass] fail pid=' . $productId . ' ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return AuditSupport::fail(500, 'INTERNAL_ERROR', '绿道通过失败，本次改动已回滚', ['product_id' => $productId]);
        }

        // ---- 5) 通知（复用已有 product.approved 事件；不可用时直写站内信） ----
        $notice = $this->notifyApproved($productId, $merId, (string)($p['product']['store_name'] ?? ''), $now);

        return [
            'ok' => true,
            'replayed' => false,
            'product_id' => $productId,
            'mer_id' => $merId,
            'audit_status' => 3,
            'is_show' => 1,
            'pending_verify' => 1,
            'sample_id' => $sampleId,
            'is_sampled' => $sample['is_sampled'] ? 1 : 0,
            'sample_rate' => $sample['rate'],
            'sample_task_created' => $sample['is_sampled'] ? 1 : 0,
            'expire_time' => $expire,
            'fixed' => $fix['fixed'],
            'notified' => (int)$notice['sent'],
            'message' => '已绿道通过并生成' . ($sample['is_sampled'] ? '抽检任务' : '待抽检记录') . '（' . $sample['days'] . ' 天到期）',
        ];
    }

    /** 批量绿道（单条/批量同一入口） */
    public function tryPassBatch(array $productIds, array $opts = [], int $operatorId = 0): array
    {
        $ids = [];
        foreach ($productIds as $id) {
            $id = (int)$id;
            if ($id > 0) $ids[$id] = $id;
        }
        $ids = array_values($ids);
        if (!$ids) {
            return AuditSupport::fail(400, 'PARAM_INVALID', '缺少 product_id / product_ids', ['field' => 'product_ids']);
        }
        if (count($ids) > self::MAX_BATCH) {
            return AuditSupport::fail(400, 'PARAM_INVALID', '一次最多 ' . self::MAX_BATCH . ' 件', ['max' => self::MAX_BATCH]);
        }
        // 开关关：整批同一错误（避免逐条重复报错）
        if (!AuditSupport::switchOn(AuditSupport::SW_GREENPASS, '0')) {
            return AuditSupport::fail(403, 'GREENPASS_DISABLED', '绿道自动通过未开启（开关 msd_audit_greenpass_enabled=0）', [
                'switch' => AuditSupport::SW_GREENPASS,
            ]);
        }
        $results = [];
        $passed = 0;
        $failed = 0;
        foreach ($ids as $id) {
            $r = $this->tryPass($id, $opts, $operatorId);
            $results[] = ['product_id' => $id, 'ok' => !empty($r['ok']), 'code' => (string)($r['code'] ?? 'OK'),
                'message' => (string)($r['message'] ?? ''), 'sample_id' => (int)($r['sample_id'] ?? 0)];
            if (!empty($r['ok'])) $passed++;
            else $failed++;
        }
        return [
            'ok' => true, 'total' => count($ids), 'passed' => $passed, 'failed' => $failed,
            'results' => $results,
        ];
    }

    // ==================================================================
    // 抽检
    // ==================================================================

    /** 抽检通过：只改抽检任务状态（商品保持通过） */
    public function passSample(int $sampleId, int $operatorId, string $remark = ''): array
    {
        $row = $this->loadSample($sampleId);
        if ($row === null) return AuditSupport::fail(404, 'NOT_FOUND', '抽检任务不存在', ['sample_id' => $sampleId]);
        if ((int)$row['sample_status'] !== self::SAMPLE_PENDING) {
            return AuditSupport::fail(409, 'SAMPLE_ALREADY_HANDLED', '该抽检任务已处理', ['sample_id' => $sampleId, 'sample_status' => (int)$row['sample_status']]);
        }
        $now = AuditSupport::now();
        Db::name(self::T_SAMPLE)->where('sample_id', $sampleId)->update([
            'sample_status' => self::SAMPLE_PASS,
            'sample_admin_id' => $operatorId,
            'sample_time' => $now,
            'sample_remark' => AuditSupport::cut($remark, 255),
            'pending_verify' => 0,
            'update_time' => $now,
        ]);
        return ['ok' => true, 'sample_id' => $sampleId, 'product_id' => (int)$row['product_id'],
            'sample_status' => self::SAMPLE_PASS, 'message' => '抽检通过，商品保持通过状态'];
    }

    /**
     * 抽检不通过：回滚商品 + 字典降级 + 通知商户。
     * 口径：商品回到「已驳回」（audit_status=2、status=-1、is_show=0），
     *       本批绿道里被自动修复的 A 类码 → 字典 auto_pass=0、owner=人工、记 degrade_reason。
     */
    public function rejectSample(int $sampleId, int $operatorId, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            return AuditSupport::fail(400, 'PARAM_INVALID', '抽检驳回必须填写原因', ['field' => 'reason']);
        }
        $row = $this->loadSample($sampleId);
        if ($row === null) return AuditSupport::fail(404, 'NOT_FOUND', '抽检任务不存在', ['sample_id' => $sampleId]);
        if ((int)$row['sample_status'] !== self::SAMPLE_PENDING) {
            return AuditSupport::fail(409, 'SAMPLE_ALREADY_HANDLED', '该抽检任务已处理', ['sample_id' => $sampleId, 'sample_status' => (int)$row['sample_status']]);
        }
        $pid = (int)$row['product_id'];
        $merId = (int)$row['mer_id'];
        $p = $this->loadProduct($pid);
        if ($p === null) {
            return AuditSupport::fail(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $pid]);
        }
        $codes = array_values(array_filter(array_map('trim', explode(',', (string)($row['fixed_codes'] ?? '')))));
        $now = AuditSupport::now();
        $reqMeta = V6WriteSupport::requestMeta();
        $operatorArr = $this->operatorArray($operatorId);
        $degraded = ['degraded' => [], 'skipped' => [], 'missing' => []];
        try {
            Db::startTrans();
            // 回滚商品
            Db::name('meishida_product_ext')->where('product_id', $pid)->update([
                'audit_status' => 2,
                'audit_time' => $now,
                'reject_reason' => AuditSupport::cut('抽检不通过：' . $reason, 255),
                'update_time' => $now,
            ]);
            Db::name('store_product')->where('product_id', $pid)->update([
                'status' => -1,
                'is_show' => 0,
            ]);
            // 抽检任务落结果
            Db::name(self::T_SAMPLE)->where('sample_id', $sampleId)->update([
                'sample_status' => self::SAMPLE_REJECT,
                'pending_verify' => 0,
                'sample_admin_id' => $operatorId,
                'sample_time' => $now,
                'sample_remark' => AuditSupport::cut($reason, 255),
                'rolled_back' => 1,
                'rollback_at' => $now,
                'degrade_codes' => AuditSupport::cut(implode(',', $codes), 255),
                'update_time' => $now,
            ]);
            // 字典降级（抽检不通过 → 该 issue code 自动降级为「人工」）
            if ($codes) {
                $degraded = $this->dict->degradeToManual($codes, '抽检不通过（sample_id=' . $sampleId . '）：' . $reason, $operatorId);
            }
            V6WriteSupport::audit('product.audit.sample.reject', [
                'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)$pid],
                'before' => ['audit_status' => 3, 'is_show' => 1, 'pending_verify' => 1],
                'after' => ['audit_status' => 2, 'is_show' => 0, 'pending_verify' => 0],
                'merchant_id' => $merId,
                'remark' => AuditSupport::cut('抽检不通过回滚：' . $reason . '；降级码：' . implode(',', $codes), 255),
            ], [
                'operator' => $operatorArr,
                'source' => 'platform',
                'ip' => (string)($reqMeta['ip'] ?? ''),
                'ua' => (string)($reqMeta['ua'] ?? ''),
                'request_id' => (string)($reqMeta['request_id'] ?? ''),
                'op_label_override' => '绿道抽检不通过（回滚商品）',
            ], ['domain' => 'product', 'module' => 'product_audit', 'action' => 'sample.reject'], true);
            Db::commit();
        } catch (V6WriteException $e) {
            Db::rollback();
            return AuditSupport::fail($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            Db::rollback();
            try {
                Log::error('[audit.greenpass.reject] fail sample=' . $sampleId . ' ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return AuditSupport::fail(500, 'INTERNAL_ERROR', '抽检驳回失败，本次改动已回滚', ['sample_id' => $sampleId]);
        }

        $notice = AuditSupport::notifyMerchant($merId, AuditSupport::EV_SAMPLE_REJECT, '商品抽检未通过，已下架',
            '《' . (string)($p['product']['store_name'] ?? '') . '》抽检未通过：' . $reason . '。商品已回滚为驳回状态并下架，请修改后重新提交审核。',
            '/pages/meishida-merchant/merchant-product-edit?id=' . $pid, 'product', $pid, 'sample' . $sampleId);

        return [
            'ok' => true,
            'sample_id' => $sampleId,
            'product_id' => $pid,
            'audit_status' => 2,
            'is_show' => 0,
            'rolled_back' => true,
            'degraded_codes' => $degraded['degraded'],
            'degrade_skipped' => $degraded['skipped'],
            'degrade_missing' => $degraded['missing'],
            'notified' => (int)$notice['sent'],
            'message' => '已回滚商品为驳回状态并下架，issue 字典已降级为「人工」',
        ];
    }

    /** 抽检列表（运营页用；只读） */
    public function listSamples(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $size = (int)($params['pageSize'] ?? 20);
        if ($size < 1) $size = 20;
        if ($size > 100) $size = 100;
        $q = Db::name(self::T_SAMPLE)->alias('s')
            ->leftJoin('store_product p', 'p.product_id = s.product_id')
            ->leftJoin('merchant m', 'm.mer_id = s.mer_id');
        $status = $params['sample_status'] ?? '';
        if ($status !== '' && $status !== null) $q->where('s.sample_status', (int)$status);
        $sampled = $params['is_sampled'] ?? '';
        if ($sampled !== '' && $sampled !== null) $q->where('s.is_sampled', (int)$sampled);
        if (!empty($params['mer_id'])) $q->where('s.mer_id', (int)$params['mer_id']);
        if (!empty($params['keyword'])) {
            $kw = trim((string)$params['keyword']);
            if ($kw !== '') $q->whereLike('p.store_name', '%' . $kw . '%');
        }
        $total = (int)(clone $q)->count();
        $rows = $q->field('s.*,p.store_name,p.status AS product_status,p.is_show,m.mer_name')
            ->order('s.sample_id desc')->page($page, $size)->select()->toArray();
        $now = time();
        $list = [];
        foreach ($rows as $r) {
            $expireTs = strtotime((string)($r['expire_time'] ?? ''));
            $list[] = [
                'sample_id' => (int)$r['sample_id'],
                'product_id' => (int)$r['product_id'],
                'product_name' => (string)($r['store_name'] ?? ''),
                'mer_id' => (int)$r['mer_id'],
                'mer_name' => (string)($r['mer_name'] ?? ''),
                'pending_verify' => (int)$r['pending_verify'],
                'is_sampled' => (int)$r['is_sampled'],
                'sample_rate' => (int)$r['sample_rate'],
                'sample_status' => (int)$r['sample_status'],
                'sample_status_text' => $this->sampleStatusText((int)$r['sample_status'], (int)$r['is_sampled']),
                'fixed_codes' => (string)($r['fixed_codes'] ?? ''),
                'greenpass_time' => (string)$r['greenpass_time'],
                'expire_time' => (string)$r['expire_time'],
                'expire_in_hours' => $expireTs ? max(0, (int)round(($expireTs - $now) / 3600)) : null,
                'sample_remark' => (string)($r['sample_remark'] ?? ''),
                'rolled_back' => (int)$r['rolled_back'],
                'degrade_codes' => (string)($r['degrade_codes'] ?? ''),
            ];
        }
        return ['list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $size];
    }

    // ==================================================================
    // A 类自动修复
    // ==================================================================

    /**
     * 修复 A 类问题（只写 A 类允许的字段：unit_name / cate_id）。
     * @return array{fixed:array,changed:bool,unfixable:array,error:?array}
     */
    private function autoFixA(int $productId, array $aIssues, array $ext, int $operatorId, bool $apply = true): array
    {
        $out = ['fixed' => [], 'changed' => false, 'unfixable' => [], 'error' => null];
        $now = AuditSupport::now();
        foreach ($aIssues as $issue) {
            $code = (string)$issue['code'];
            $dict = $this->dict->get($code);
            $autoFix = (int)($dict['auto_fix'] ?? 0) === 1;
            if (!$autoFix) {
                $out['unfixable'][] = ['code' => $code, 'reason' => 'RULE_NOT_AUTOFIXABLE'];
                continue;
            }
            if ($code === 'UNIT_MISSING') {
                $unit = (string)($issue['suggestion'] ?? '');
                if ($unit === '' || !in_array($unit, AuditIssueDetectService::UNIT_ENUM, true)) {
                    $out['unfixable'][] = ['code' => $code, 'reason' => 'NO_DEFAULT_UNIT'];
                    continue;
                }
                $before = (string)Db::name('store_product')->where('product_id', $productId)->value('unit_name');
                if ($apply) {
                    Db::name('store_product')->where('product_id', $productId)->update(['unit_name' => $unit]);
                }
                $out['fixed'][] = ['code' => $code, 'field' => 'unit_name', 'before' => $before, 'after' => $unit];
                $out['changed'] = $out['changed'] || $apply;
                continue;
            }
            if ($code === 'CATE_MISMATCH') {
                if (!AuditSupport::switchOn(AuditSupport::SW_CATE_AUTOFIX, '0')) {
                    $out['unfixable'][] = ['code' => $code, 'reason' => 'CATE_AUTOFIX_SWITCH_OFF'];
                    continue;
                }
                $targetId = (int)($issue['extra']['target_id'] ?? 0);
                if ($targetId <= 0) {
                    $out['unfixable'][] = ['code' => $code, 'reason' => 'NO_TARGET_CATE'];
                    continue;
                }
                // 目标类目必须存在、未删、是叶子
                $t = Db::name('store_category')->where('store_category_id', $targetId)->find();
                if (!$t || (int)$t['is_del'] !== 0) {
                    $out['unfixable'][] = ['code' => $code, 'reason' => 'TARGET_CATE_INVALID'];
                    continue;
                }
                $child = (int)Db::name('store_category')->where('pid', $targetId)->count();
                if ($child > 0) {
                    $out['unfixable'][] = ['code' => $code, 'reason' => 'TARGET_NOT_LEAF'];
                    continue;
                }
                $before = (int)Db::name('store_product')->where('product_id', $productId)->value('cate_id');
                if ($apply) {
                    Db::name('store_product')->where('product_id', $productId)->update(['cate_id' => $targetId]);
                }
                $out['fixed'][] = ['code' => $code, 'field' => 'cate_id', 'before' => $before, 'after' => $targetId];
                $out['changed'] = $out['changed'] || $apply;
                continue;
            }
            $out['unfixable'][] = ['code' => $code, 'reason' => 'NO_AUTOFIX_IMPL'];
        }
        return $out;
    }

    // ==================================================================
    // 抽样决策
    // ==================================================================

    /**
     * 抽检决策：默认 5%（=每 20 件抽 1），新商户 20%（=每 5 件抽 1）。
     * 计数口径：当日已通过绿道的件数（含本次），命中 seq % N == 0 即抽。
     * @return array{is_sampled:bool,rate:int,days:int,n:int,seq:int,is_new:bool}
     */
    private function decideSample(int $merId, bool $force): array
    {
        $days = AuditSupport::intConfig(AuditSupport::SW_SAMPLE_DAYS, 7, 1, 30);
        $isNew = $this->isNewMerchant($merId);
        $rate = $isNew
            ? AuditSupport::intConfig(AuditSupport::SW_SAMPLE_RATE_NEW, 20, 1, 100)
            : AuditSupport::intConfig(AuditSupport::SW_SAMPLE_RATE, 5, 1, 100);
        $n = max(1, (int)round(100 / max(1, $rate)));
        $seq = 0;
        try {
            $seq = (int)Db::name(self::T_SAMPLE)->where('greenpass_time', '>=', date('Y-m-d') . ' 00:00:00')->count() + 1;
        } catch (\Throwable $e) {
            $seq = 1;
        }
        $isSampled = $force || ($seq % $n === 0);
        return ['is_sampled' => $isSampled, 'rate' => $rate, 'days' => $days, 'n' => $n, 'seq' => $seq, 'is_new' => $isNew];
    }

    /** 新商户：入驻 ≤ N 天（默认 30 天） */
    private function isNewMerchant(int $merId): bool
    {
        $days = AuditSupport::intConfig(AuditSupport::SW_NEW_MER_DAYS, 30, 1, 365);
        try {
            $t = (string)Db::name('merchant')->where('mer_id', $merId)->value('create_time');
            $ts = $t !== '' ? strtotime($t) : 0;
            return $ts > 0 && (time() - $ts) <= $days * 86400;
        } catch (\Throwable $e) {
            return false;
        }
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

    private function loadSample(int $sampleId): ?array
    {
        if ($sampleId <= 0) return null;
        try {
            $r = Db::name(self::T_SAMPLE)->where('sample_id', $sampleId)->find();
            return $r ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function findActiveSample(int $productId): ?array
    {
        try {
            $r = Db::name(self::T_SAMPLE)->where('product_id', $productId)
                ->where('rolled_back', 0)->whereIn('sample_status', [self::SAMPLE_PENDING, self::SAMPLE_PASS])
                ->order('sample_id desc')->find();
            return $r ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function operatorArray(int $operatorId): array
    {
        $account = '';
        $name = '';
        if ($operatorId > 0) {
            try {
                $a = Db::name('system_admin')->where('admin_id', $operatorId)->find();
                if ($a) {
                    $account = (string)($a['account'] ?? '');
                    $name = trim((string)($a['real_name'] ?? '')) !== '' ? (string)$a['real_name'] : $account;
                }
            } catch (\Throwable $e) {
            }
        }
        return [
            'type' => $operatorId > 0 ? 'platform_admin' : 'system',
            'id' => $operatorId,
            'account' => $account,
            'name' => $operatorId > 0 ? $name : '系统（绿道）',
            'role' => '',
            'merchant_id' => 0,
        ];
    }

    /** 通过通知：优先复用 product.approved 统一事件，未接管则直写站内信 */
    private function notifyApproved(int $productId, int $merId, string $productName, string $now): array
    {
        $handled = false;
        try {
            if (class_exists('\\app\\common\\services\\meishida\\NoticeDispatchService')) {
                $handled = (bool)\app\common\services\meishida\NoticeDispatchService::fire('product.approved', [
                    'product_id' => $productId,
                    'product_name' => $productName,
                    'mer_id' => $merId,
                    'audit_time' => $now,
                ], ['type' => 'product', 'id' => $productId]);
            }
        } catch (\Throwable $e) {
            $handled = false;
        }
        if ($handled) {
            return ['sent' => 1, 'notice_ids' => [], 'status' => 'sent'];
        }
        $r = AuditSupport::notifyMerchant($merId, AuditSupport::EV_GREENPASS, '商品审核通过',
            '《' . $productName . '》已通过平台审核并上架（绿道自动通过，平台将在 7 天内抽检）。',
            '/pages/meishida-merchant/merchant-product-edit?id=' . $productId, 'product', $productId, 'greenpass' . $productId);
        return ['sent' => (int)$r['sent'], 'notice_ids' => $r['notice_ids'], 'status' => $r['sent'] > 0 ? 'sent' : 'failed'];
    }

    private function sampleStatusText(int $status, int $isSampled): string
    {
        if ($status === self::SAMPLE_PENDING) return $isSampled === 1 ? '待抽检' : '待抽检（未抽中，到期自动通过）';
        if ($status === self::SAMPLE_PASS) return '抽检通过';
        if ($status === self::SAMPLE_REJECT) return '抽检不通过（已回滚）';
        return '已过期';
    }
}
