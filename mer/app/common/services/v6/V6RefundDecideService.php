<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 退款/售后处置（POST /v6/api/refund/decide）
// +----------------------------------------------------------------------
// | 能力复用（不重写资金逻辑）：
// |   AfterSaleRepository::auditByPlatform() → executeRefund() → B2bRefundService::initiateRefund()
// |   即：审核同意后走**既有微信退款链路**（金额校验 / 幂等 / 退款单落库 / 通知回写 /
// |       分润冲销）；非微信渠道落「待人工退款」占位退款单。本类**不写任何资金逻辑**。
// | 三大保障：
// |   1) 幂等：复用 V6WriteSupport::run（同键重放返回首次响应；同键不同参 409；
// |      处理中 409 REQUEST_IN_PROGRESS；服务端指纹兜底）。
// |   2) 审计：复用 V6WriteSupport::audit（成功路径 must=true → 审计写不进去就抛异常回滚）；
// |      操作码 refund.audit.approve / refund.audit.reject（AuditCodes 已登记，不新增码）。
// |   3) 事务/并发：状态迁移由仓库层「条件更新 where status=待审核」保证只有一次成功
// |      （affected=1 者才下发退款，重复提交直接 409）；**不额外套外层事务**——
// |      因为退款是远程 HTTP，长事务会持有行锁且无法回滚已发出的微信请求（详见 05 文档）。
// | 404 同构：工单不存在 / 无权操作 → 404 REFUND_NOT_FOUND（不泄漏存在性）。
// | 只读引用：v6write 目录一行不改。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\AfterSaleRepository;
use app\common\services\meishida\AuditCodes;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\exception\ValidateException;

class V6RefundDecideService
{
    /** 幂等/审计动作码 */
    public const ACTION = 'order.refund.decide';

    /** 驳回原因最少字数（与前端 AfterSale.vue 的 ≥4 字校验同源） */
    public const REASON_MIN = 4;

    /** 驳回原因最大字数（AfterSaleRepository::doAudit 上限 200） */
    public const REASON_MAX = 200;

    /**
     * 执行处置（供控制器调用；幂等信封由 V6WriteSupport::run 统一给）。
     *
     * @param array $admin  eb_system_admin 行
     * @param int   $adminId
     * @param array $params ['after_sale_id'=>int,'decision'=>string,'approved_amount'=>mixed,'reason'=>string]
     * @return array{http:int,body:array,replayed:bool}
     */
    public function decide(array $admin, int $adminId, array $params): array
    {
        $id = (int)($params['after_sale_id'] ?? 0);
        $decision = $this->normalizeDecision((string)($params['decision'] ?? ''));
        $reason = trim((string)($params['reason'] ?? ''));
        $approvedRaw = $params['approved_amount'] ?? null;

        // ---- 纯参数校验（不写幂等账本，先拒掉明显非法请求）----
        if ($id <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少 after_sale_id', ['field' => 'after_sale_id']);
        }
        if ($decision === null) {
            return $this->fail(400, 'PARAM_INVALID', 'decision 仅支持 agree / refuse（reject 视同 refuse）', [
                'field' => 'decision',
                'accepted' => ['agree', 'refuse', 'reject'],
            ]);
        }
        if ($decision === 'refuse') {
            $len = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
            if ($len < self::REASON_MIN) {
                return $this->fail(400, 'PARAM_INVALID', '驳回必须填写原因（至少 ' . self::REASON_MIN . ' 个字）', [
                    'field' => 'reason',
                    'min_length' => self::REASON_MIN,
                ]);
            }
        }
        $reasonLen = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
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

        $agree = $decision === 'agree';
        $idemParams = [
            'after_sale_id' => $id,
            'decision' => $decision,
            'approved_amount' => $approved,
            'reason' => $reason,
        ];
        // 无客户端幂等键时注入一次性 nonce（避免历史失败被服务端指纹永久钉死，见 V6Idem）
        $idemParams = V6Idem::withNonceIfKeyless($idemParams);
        $meta = [
            'operator_type' => AuditCodes::OP_PLATFORM_ADMIN,
            'operator_id' => $adminId,
            'mer_id' => 0,
        ];

        return V6WriteSupport::run(self::ACTION, 'platform', $idemParams, $meta, function () use ($admin, $adminId, $id, $agree, $approved, $reason, $decision) {
            return $this->execute($admin, $adminId, $id, $agree, $approved, $reason, $decision);
        });
    }

    /**
     * 真正执行（幂等/审计已由 V6WriteSupport 包好）。
     */
    private function execute(array $admin, int $adminId, int $id, bool $agree, ?float $approved, string $reason, string $decision): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $auditOpt = array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_PLATFORM]);

        /** @var AfterSaleRepository $repo */
        $repo = app()->make(AfterSaleRepository::class);

        // 处置前快照（审计 before 用；读失败不影响主流程，置 null 由审计层处理）
        $before = null;
        try {
            $beforeRow = $repo->platformDetail($id);
            $before = [
                'status' => (int)($beforeRow['status'] ?? 0),
                'refund_status' => (int)($beforeRow['refund_status'] ?? 0),
                'amount' => V6Support::moneyOrNull($beforeRow['amount'] ?? null),
            ];
        } catch (\Throwable $e) {
            $before = null;
        }

        try {
            $detail = $repo->auditByPlatform($adminId, $id, $agree, $approved, $reason);
        } catch (ValidateException $e) {
            $msg = (string)$e->getMessage();
            [$http, $code, $data] = $this->mapValidateError($msg);
            // 失败审计 best-effort（不抛，不影响错误信封）
            try {
                V6WriteSupport::auditFail(
                    $agree ? AuditCodes::REFUND_AUDIT_APPROVE : AuditCodes::REFUND_AUDIT_REJECT,
                    [
                        'target' => ['type' => 'aftersale', 'id' => $id, 'sn' => ''],
                        'before' => $before ?: new \stdClass(),
                        'after' => new \stdClass(),
                        'merchant_id' => 0,
                        'remark' => '售后处置失败：' . V6WriteSupport::cut($msg, 100),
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

        // 成功审计：must=true（写不进去 → 抛异常 → 幂等账本记失败，前端收到 500 并可换键重试）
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
                'merchant_id' => (int)($detail['mer_id'] ?? 0),
                'remark' => ($agree ? '售后同意并发起退款' : '售后驳回') . '：' . V6WriteSupport::cut($reason !== '' ? $reason : '无备注', 80),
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
            // 同意成功但退款发起失败：业务已落库（status=2），退款由退款单/重试链路跟进
            $degraded[] = 'refund.initiate.failed';
        }
        if ($agree && $refundOk === null) {
            $degraded[] = 'refund.initiate.unknown';
        }

        return [
            'data' => [
                'after_sale_id' => $id,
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
     * 仓库层 ValidateException → V6 错误口径。
     * 口径：
     *   不存在 / 无权操作            → 404 REFUND_NOT_FOUND（404 同构，不泄漏）
     *   已处理 / 已退款 / 处理中重试 → 409 REFUND_ALREADY_DECIDED
     *   其余（金额越界/原因缺失等）  → 400 PARAM_INVALID（带 field）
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
