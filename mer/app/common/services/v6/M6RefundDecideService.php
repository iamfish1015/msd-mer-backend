<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端售后/退款处置（POST /m6/api/refund/decide）
// +----------------------------------------------------------------------
// | 能力复用（不写资金逻辑）：
// |   AfterSaleRepository::auditByMerchant($merId,...) → doAudit(条件更新 status=待审核)
// |     → executeRefund() → B2bRefundService::initiateRefund()（既有微信退款链路；本类一行未改）
// |   非微信渠道：仓库层落「待人工退款」占位退款单（status=0），不误调微信。
// | 越权红线：mer_id 只取 token；跨店工单 → 403 CROSS_TENANT_DENIED（覆盖在幂等/审计之前，
// |   不把别人的工单写进本店幂等账本）；不存在 → 404 REFUND_NOT_FOUND。
// | 三大保障（与 /v6/api/refund/decide 同源）：
// |   1) 幂等：V6WriteSupport::run(scope=merchant)；同键重放原样返回首次响应 + replayed:true；
// |      同键不同参 409 IDEMPOTENCY_MISMATCH；处理中 409 REQUEST_IN_PROGRESS；
// |      无客户端键时注入一次性 nonce（V6Idem），避免历史上一次失败把后续重试永久钉死。
// |   2) 审计：V6WriteSupport::audit，操作码 refund.audit.approve / refund.audit.reject
// |      （AuditCodes 已登记，不新增码）；操作人=商户账号，source=merchant，merchant_id=本店。
// |      成功路径 must=true（审计写不进去 → 抛 500，让调用方换幂等键重试）。
// |   3) 事务语义：状态迁移由仓库层**条件更新** `where status=待审核`（affected=1 者才下发退款）
// |      保证只有一次成功——这是本接口的原子写屏障。**刻意不套外层长事务**：
// |      退款是远程微信 HTTP（不可回滚），长事务会锁住工单行并制造「已退款却回滚状态」的脏账。
// |      该取舍与已上线平台端 /v6/api/refund/decide 完全一致（见 05-风险与口径.md §3）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\AfterSaleRepository;
use app\common\services\meishida\AuditCodes;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\exception\ValidateException;
use think\facade\Db;

class M6RefundDecideService
{
    /** 幂等/审计动作码（与平台端同名；scope 不同，幂等键不冲突） */
    public const ACTION = 'order.refund.decide';

    /** 驳回原因最少字数（与前端售后页 ≥4 字校验同源） */
    public const REASON_MIN = 4;

    /** 驳回原因最大字数（AfterSaleRepository::doAudit 上限 200） */
    public const REASON_MAX = 200;

    /**
     * 执行处置（幂等信封由 V6WriteSupport::run 统一给）。
     *
     * @param array $ctx    商户上下文（V6MerchantContextService::resolve 结果）
     * @param int   $merId  token 上下文 mer_id
     * @param array $params ['after_sale_id'=>int,'decision'=>string,'approved_amount'=>mixed,'reason'=>string]
     * @return array{http:int,body:array,replayed:bool}
     */
    public function decide(array $ctx, int $merId, array $params): array
    {
        if ($merId <= 0 || empty($ctx['ok'])) {
            return $this->fail(401, 'UNAUTHORIZED', '未登录或登录已过期');
        }

        $id = (int)($params['after_sale_id'] ?? 0);
        $decision = $this->normalizeDecision((string)($params['decision'] ?? ''));
        $reason = trim((string)($params['reason'] ?? ''));
        $approvedRaw = $params['approved_amount'] ?? null;

        // ---- 纯参数校验（先拒掉明显非法请求，不写幂等账本）----
        if ($id <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少售后单号 after_sale_id', ['field' => 'after_sale_id']);
        }
        if ($decision === null) {
            return $this->fail(400, 'PARAM_INVALID', 'decision 仅支持 agree / refuse（reject 视同 refuse）', [
                'field' => 'decision',
                'accepted' => ['agree', 'refuse', 'reject'],
            ]);
        }
        $reasonLen = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
        if ($decision === 'refuse' && $reasonLen < self::REASON_MIN) {
            return $this->fail(400, 'PARAM_INVALID', '驳回必须填写原因（至少 ' . self::REASON_MIN . ' 个字）', [
                'field' => 'reason',
                'min_length' => self::REASON_MIN,
            ]);
        }
        if ($reasonLen > self::REASON_MAX) {
            return $this->fail(400, 'PARAM_INVALID', '原因不超过 ' . self::REASON_MAX . ' 字', ['field' => 'reason']);
        }
        $approved = null;
        if ($decision === 'agree' && $approvedRaw !== null && $approvedRaw !== '') {
            if (!is_numeric($approvedRaw)) {
                return $this->fail(400, 'PARAM_INVALID', 'approved_amount 必须为数字', ['field' => 'approved_amount']);
            }
            $approved = round((float)$approvedRaw, 2);
            if ($approved <= 0) {
                return $this->fail(400, 'PARAM_INVALID', '核定金额必须大于 0', ['field' => 'approved_amount']);
            }
        }

        // ---- 归属预检（在幂等账本/审计之前）----
        $own = null;
        try {
            $own = Db::name(AfterSaleRepository::TABLE)->where('id', $id)->where('is_del', 0)->field('id,mer_id,status')->find();
        } catch (\Throwable $e) {
            return $this->fail(503, 'DEPENDENCY_UNAVAILABLE', '售后单暂不可读，请稍后重试');
        }
        if (!$own) {
            return $this->fail(404, 'REFUND_NOT_FOUND', '售后单不存在', ['missing' => 'refund']);
        }
        if ((int)$own['mer_id'] !== $merId) {
            // 跨店：403（不泄漏对方工单内容；与列表/详情口径一致）
            return $this->fail(403, 'CROSS_TENANT_DENIED', '无权操作其他店铺的售后单', ['missing' => 'mer.scope']);
        }

        $agree = $decision === 'agree';
        $idemParams = [
            'after_sale_id' => $id,
            'decision' => $decision,
            'approved_amount' => $approved,
            'reason' => $reason,
        ];
        $idemParams = V6Idem::withNonceIfKeyless($idemParams);

        $op = V6WriteSupport::merchantOperator($ctx);
        $meta = [
            'operator_type' => $op['type'],
            'operator_id' => $op['id'],
            'mer_id' => $merId,
        ];

        return V6WriteSupport::run(self::ACTION, 'merchant', $idemParams, $meta, function () use ($ctx, $merId, $id, $agree, $approved, $reason, $decision) {
            return $this->execute($ctx, $merId, $id, $agree, $approved, $reason, $decision);
        });
    }

    /** 真正执行（幂等/审计已由 V6WriteSupport 包好） */
    private function execute(array $ctx, int $merId, int $id, bool $agree, ?float $approved, string $reason, string $decision): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::merchantOperator($ctx);
        $auditOpt = array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_MERCHANT]);

        /** @var AfterSaleRepository $repo */
        $repo = app()->make(AfterSaleRepository::class);

        // 处置前快照（审计 before；读失败不影响主流程）
        $before = null;
        try {
            $beforeRow = $repo->platformDetail($id);
            $before = [
                'status' => (int)($beforeRow['status'] ?? 0),
                'status_text' => (string)($beforeRow['status_text'] ?? ''),
                'refund_status' => (int)($beforeRow['refund_status'] ?? 0),
                'amount' => V6Support::moneyOrNull($beforeRow['amount'] ?? null),
            ];
        } catch (\Throwable $e) {
            $before = null;
        }

        try {
            $detail = $repo->auditByMerchant($merId, $id, $agree, $approved, $reason);
        } catch (ValidateException $e) {
            $msg = (string)$e->getMessage();
            [$http, $code, $data] = $this->mapValidateError($msg);
            try {
                V6WriteSupport::auditFail(
                    $agree ? AuditCodes::REFUND_AUDIT_APPROVE : AuditCodes::REFUND_AUDIT_REJECT,
                    [
                        'target' => ['type' => 'aftersale', 'id' => $id, 'sn' => ''],
                        'before' => $before ?: new \stdClass(),
                        'after' => new \stdClass(),
                        'merchant_id' => $merId,
                        'remark' => '商户售后处置失败：' . V6WriteSupport::cut($msg, 100),
                    ],
                    array_merge($auditOpt, ['err_msg' => V6WriteSupport::sanitizeError($msg)]),
                    ['domain' => 'order', 'module' => 'aftersale', 'action' => $agree ? 'refund.approve' : 'refund.reject']
                );
            } catch (\Throwable $ignore) {
            }
            throw new V6WriteException($http, $code, $msg, $data);
        }

        $after = [
            'status' => (int)($detail['status'] ?? 0),
            'status_text' => (string)($detail['status_text'] ?? ''),
            'refund_status' => (int)($detail['refund_status'] ?? 0),
            'refund_status_text' => (string)($detail['refund_status_text'] ?? ''),
            'approved_amount' => V6Support::moneyOrNull($detail['approved_amount'] ?? null),
            'refund_order_sn' => (string)($detail['refund_order_sn'] ?? ''),
        ];

        // 成功审计 must=true：写不进去 → 幂等账本记失败、前端 500（换键可重试）
        V6WriteSupport::audit(
            $agree ? AuditCodes::REFUND_AUDIT_APPROVE : AuditCodes::REFUND_AUDIT_REJECT,
            [
                'target' => [
                    'type' => 'aftersale',
                    'id' => $id,
                    'sn' => (string)($detail['refund_order_sn'] ?? ''),
                ],
                'before' => $before ?: new \stdClass(),
                'after' => $after,
                'merchant_id' => $merId,
                'remark' => ($agree ? '商户同意售后并发起退款' : '商户驳回售后') . '：' . V6WriteSupport::cut($reason !== '' ? $reason : '无备注', 80),
            ],
            $auditOpt,
            ['domain' => 'order', 'module' => 'aftersale', 'action' => $agree ? 'refund.approve' : 'refund.reject'],
            true
        );

        $refundOk = null;
        $refundMsg = null;
        if (isset($detail['refund_result']) && is_array($detail['refund_result'])) {
            $refundOk = (bool)($detail['refund_result']['ok'] ?? false);
            $refundMsg = (string)($detail['refund_result']['msg'] ?? '');
        }

        $degraded = [];
        if ($agree && $refundOk === false) {
            $degraded[] = 'refund.initiate.failed';
        }
        if ($agree && $refundOk === null) {
            $degraded[] = 'refund.initiate.unknown';
        }

        return [
            'data' => [
                'after_sale_id' => $id,
                'mer_id' => $merId,
                'decision' => $decision,
                'status' => (int)($detail['status'] ?? 0),
                'status_text' => (string)($detail['status_text'] ?? ''),
                'refund_status' => (int)($detail['refund_status'] ?? 0),
                'refund_status_text' => (string)($detail['refund_status_text'] ?? ''),
                'approved_amount' => V6Support::moneyOrNull($detail['approved_amount'] ?? null),
                'refund_order_sn' => (string)($detail['refund_order_sn'] ?? '') ?: null,
                'refund_initiated' => $refundOk,
                'refund_message' => V6Pii::text($refundMsg, 200),
                'audit_time' => (string)($detail['audit_time_text'] ?? '') ?: null,
                'operator' => [
                    'type' => (string)($operator['type'] ?? ''),
                    'id' => (int)($operator['id'] ?? 0),
                    'name' => V6Pii::name($operator['name'] ?? ''),
                ],
            ],
            'degraded' => $degraded,
        ];
    }

    // ==================================================================
    // 参数归一 / 错误映射
    // ==================================================================

    /** decision 归一：agree / refuse；其它返回 null */
    private function normalizeDecision(string $raw): ?string
    {
        $d = strtolower(trim($raw));
        if (in_array($d, ['agree', 'agreed', 'approve', 'approved', 'pass', '1', 'true'], true)) {
            return 'agree';
        }
        if (in_array($d, ['refuse', 'refused', 'reject', 'rejected', 'deny', '0', 'false'], true)) {
            return 'refuse';
        }
        return null;
    }

    /**
     * 仓库层 ValidateException → M6 错误口径（与平台端一致）
     *   不存在/无权操作          → 404 REFUND_NOT_FOUND（同构；跨店已在预检拦成 403）
     *   已处理/已退款/无需重试   → 409 REFUND_ALREADY_DECIDED
     *   其余（金额/原因/参数）   → 400 PARAM_INVALID（带 field）
     *
     * @return array{0:int,1:string,2:array}
     */
    private function mapValidateError(string $msg): array
    {
        if (strpos($msg, '不存在') !== false || strpos($msg, '无权操作') !== false) {
            return [404, 'REFUND_NOT_FOUND', ['missing' => 'refund']];
        }
        if (strpos($msg, '已处理') !== false || strpos($msg, '已退款') !== false || strpos($msg, '无需重试') !== false) {
            return [409, 'REFUND_ALREADY_DECIDED', ['field' => 'status']];
        }
        if (strpos($msg, '核定金额') !== false || strpos($msg, 'approved_amount') !== false) {
            return [400, 'PARAM_INVALID', ['field' => 'approved_amount']];
        }
        if (strpos($msg, '原因') !== false || strpos($msg, '回复') !== false) {
            return [400, 'PARAM_INVALID', ['field' => 'reason']];
        }
        return [400, 'PARAM_INVALID', ['field' => '']];
    }

    private function fail(int $http, string $code, string $message, $data = null): array
    {
        return ['http' => $http, 'body' => V6WriteSupport::errBody($http, $code, $message, $data), 'replayed' => false];
    }
}
