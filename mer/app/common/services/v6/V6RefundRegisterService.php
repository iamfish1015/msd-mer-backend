<?php
// +----------------------------------------------------------------------
// | 每食达 W2-3 · 退款登记（线下/人工退款的一手凭证 + refund_status 0→1→2）
// +----------------------------------------------------------------------
// |   POST /v6/api/refund/register          登记（0/-1 → 1 退款中）
// |   POST /v6/api/refund/register/confirm  确认到账（1 → 2 已退款，回写退款单/订单）
// |   GET  /v6/api/refund/register/detail   登记凭证（财务对账/审核查看）
// +----------------------------------------------------------------------
// | 缺口（2026-12-19 评审）：退款链路「已同意 → 已退款」之间没有凭证。
// |   微信 B2b 退款由平台自动发起、回调回写 refund_status=2；
// |   非微信渠道（对公转账/银行汇款/现金）现有代码只落占位退款单（status=0 待人工），
// |   实际打款完成后没有接口把 refund_status 推到 2 —— 财务对账缺一手证据。
// +----------------------------------------------------------------------
// | 口径（与既有写接口同源，不另起炉灶）：
// |   1) 状态机：eb_meishida_after_sale.refund_status
// |        0 待退款 / -1 退款失败 →（登记 register）→ 1 退款中 →（确认 confirm）→ 2 已退款
// |      写回：eb_store_refund_order.status=3（REFUND_STATUS_SUCCESS，与 B2bRefundService 同源常量）
// |            + eb_store_refund_status / eb_store_order_status 留痕
// |            + 全退时 eb_store_order.status=-1、store_order_product.is_refund
// |   2) 幂等：V6WriteSupport::run（X-Idempotency-Key 优先）+ 状态机天然幂等（重复登记 409）
// |   3) 审计：eb_msd_operation_log（V6WriteSupport::audit，成功路径 must=true）
// |   4) 金额：实退金额 ≤ 核定金额（无核定则申请金额）且 ≤ 订单实付；容差 0.01 元
// |   5) 凭证：渠道 / 流水号 / 实退金额 / 退款时间 / 凭证图（1-5 张）全部必填
// |   6) 红线：不打印凭据/手机号；资金类只做状态回写，**不做分润冲销**（见 degraded 提示，
// |      冲销走既有 msd:profit-refund 命令，避免本接口误改分润口径）
// |   7) 2026-12-19 修复（订单 990940 实测暴露）：微信自动退款与人工登记互斥。
// |      · refund_status=1/2 且**无任何登记单** → 这是系统（微信 B2b）自动发起的原路退款，
// |        不是「有待确认的登记」：register 直接返回 200 + no_need（不落库、不写审计），
// |        confirm 返回明确码 REFUND_AUTO_REFUNDED / REFUND_AUTO_REFUNDING，不再用 404 误导。
// |      · 只有**真存在 state=1 的登记单**时，register 才 409 REFUND_REGISTER_PENDING。
// |      · 非微信（线下/对公/现金）占位退款单 refund_status=0 → 仍走 登记(0→1) → 确认(1→2)，
// |        状态机不变。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\AfterSaleRepository;
use app\common\services\meishida\AuditCodes;
use app\common\services\pay\B2bRefundService;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;

class V6RefundRegisterService
{
    /** 退款登记单（Db::name 自动补 eb_ 前缀） */
    public const TABLE = 'msd_refund_register';
    public const AS_TABLE = 'meishida_after_sale';
    public const REFUND_ORDER_TABLE = 'store_refund_order';
    public const REFUND_STATUS_TABLE = 'store_refund_status';
    public const ORDER_TABLE = 'store_order';
    public const ORDER_PRODUCT_TABLE = 'store_order_product';
    public const ORDER_STATUS_TABLE = 'store_order_status';

    /** 退款渠道枚举（登记 = 钱实际怎么退回去的） */
    public const CHANNELS = [
        'wechat' => '微信退款（含商户平台手工退款）',
        'alipay' => '支付宝退款',
        'bank_transfer' => '对公转账/银行汇款',
        'cash' => '现金',
        'other' => '其他',
    ];

    /** 登记单状态 */
    public const STATE_REGISTERED = 1;   // 已登记待确认
    public const STATE_CONFIRMED = 2;    // 已确认（售后单已置已退款）
    public const STATE_VOID = -1;        // 已作废（本期不开放接口，仅预留状态位）

    public const STATE_TEXT = [
        self::STATE_REGISTERED => '待确认',
        self::STATE_CONFIRMED => '已确认',
        self::STATE_VOID => '已作废',
    ];

    /** 凭证图上限（≥1 必填） */
    public const MAX_VOUCHER = 5;

    /** 金额容差（元）：浮点比较用 */
    public const AMOUNT_TOLERANCE = 0.01;

    /** 退款时间允许的时钟偏移（秒） */
    public const CLOCK_SKEW = 600;

    /** 微信系支付方式（与 B2bRefundService::WECHAT_PAY_TYPES 同源；自动退款只会发生在这里） */
    public const WECHAT_PAY_TYPES = B2bRefundService::WECHAT_PAY_TYPES;

    /** 自动退款语义码（前端据此展示「已原路退回，无需登记」，不再当 409 状态冲突处理） */
    public const CODE_AUTO_REFUNDED = 'REFUND_AUTO_REFUNDED';
    public const CODE_AUTO_REFUNDING = 'REFUND_AUTO_REFUNDING';

    public const ACT_REGISTER = 'refund.register';
    public const ACT_CONFIRM = 'refund.register.confirm';

    public const OP_REGISTER = 'refund.register';
    public const OP_CONFIRM = 'refund.register.confirm';

    public function caliber(): array
    {
        return [
            'state_machine' => 'refund_status 0待退款/-1失败 →（register）1退款中 →（confirm）2已退款',
            'channels' => self::CHANNELS,
            'required' => 'channel / trade_no / real_amount / refund_time / voucher_images(1-5) 全部必填',
            'amount_rule' => '实退金额 ≤ 核定金额（无核定用申请金额）且 ≤ 订单实付；容差 0.01 元',
            'write_back' => '确认时回写 eb_store_refund_order.status=3 + eb_store_refund_status + 全退时 eb_store_order.status=-1',
            'profit_reversal' => '本接口不做分润/佣金冲销（需走既有 msd:profit-refund 命令），确认成功会返回 degraded 提示',
            'source_table' => 'eb_msd_refund_register（一手凭证：渠道/流水号/实退金额/退款时间/凭证图）',
            'auto_refund_rule' => '微信自动原路退款的单（refund_status 1/2 且无任何登记单）不允许人工登记：register 返回 200 + no_need，confirm 返回明确码',
        ];
    }

    // ==================================================================
    // 0) 自动退款判定：refund_status=1/2 且**没有登记单** = 系统（微信 B2b）自动发起的原路退款
    // ==================================================================

    /**
     * 判断这笔售后是不是「系统自动退款、无需人工登记」的场景。
     *
     * 依据（均为现有数据，不新增列）：
     *   · eb_meishida_after_sale.refund_status = 1（微信已受理等回调）或 2（回调已回写已退款）；
     *   · eb_store_refund_order.status = 3（已退款，与 B2bRefundService::REFUND_STATUS_SUCCESS 同源）；
     *   · eb_msd_refund_register 里**没有任何** state∈{1,2} 的登记单。
     * 只要存在登记单（待确认/已确认），就按人工登记场景处理，本方法返回 null。
     *
     * @return array|null null=不是自动退款场景；数组=自动退款语义（供 200 no_need / 明确错误码使用）
     */
    public function autoRefundInfo(int $afterSaleId): ?array
    {
        if ($afterSaleId <= 0) {
            return null;
        }
        $as = Db::name(self::AS_TABLE)->where('id', $afterSaleId)->where('is_del', 0)->find();
        if (!$as) {
            return null;
        }
        /* 只有「已同意」才谈得上退款；其它状态交给原有分支给更准确的错误 */
        if ((int)$as['status'] !== AfterSaleRepository::ST_AGREE) {
            return null;
        }
        /* 有登记单（待确认或已确认）→ 人工登记场景，不按自动退款处理 */
        $hasRegister = (int)Db::name(self::TABLE)->where('after_sale_id', $afterSaleId)
            ->whereIn('state', [self::STATE_REGISTERED, self::STATE_CONFIRMED])->count();
        if ($hasRegister > 0) {
            return null;
        }

        $refundStatus = (int)($as['refund_status'] ?? AfterSaleRepository::REFUND_NONE);
        $refundOrderId = (int)($as['refund_order_id'] ?? 0);
        $ro = null;
        if ($refundOrderId > 0) {
            $ro = Db::name(self::REFUND_ORDER_TABLE)->where('refund_order_id', $refundOrderId)->find();
        }
        $roStatus = $ro ? (int)$ro['status'] : null;
        $done = ($refundStatus === AfterSaleRepository::REFUND_DONE)
            || ($roStatus === (int)B2bRefundService::REFUND_STATUS_SUCCESS);
        $inflight = (!$done && $refundStatus === AfterSaleRepository::REFUND_PROCESSING);
        if (!$done && !$inflight) {
            return null;
        }

        /* 渠道：自动退款只发生在微信系支付；非微信即便状态异常也按「原路退回」中性文案，不冒充微信 */
        $payType = (int)Db::name(self::ORDER_TABLE)->where('order_id', (int)($as['order_id'] ?? 0))->value('pay_type');
        $wechat = in_array($payType, self::WECHAT_PAY_TYPES, true);
        $channel = $wechat ? 'wechat' : 'other';

        $amount = null;
        if ($ro && (float)($ro['refund_price'] ?? 0) > 0) {
            $amount = number_format((float)$ro['refund_price'], 2, '.', '');
        } elseif ((float)($as['approved_amount'] ?? 0) > 0) {
            $amount = number_format((float)$as['approved_amount'], 2, '.', '');
        }

        $at = '';
        if ($ro && trim((string)($ro['status_time'] ?? '')) !== '') {
            $at = trim((string)$ro['status_time']);
        } elseif (trim((string)($as['refund_time'] ?? '')) !== '') {
            $at = trim((string)$as['refund_time']);
        }

        $state = $done ? 'done' : 'processing';
        $stateText = $done ? '已退款' : '退款中';
        $channelText = $wechat ? '微信原路退回' : '原路退回';
        $info = [
            'after_sale_id' => $afterSaleId,
            'no_need' => true,
            'auto_refunded' => true,
            'auto_refund_state' => $state,
            'auto_refund_state_text' => $stateText,
            'channel' => $channel,
            'channel_text' => $channelText,
            'refunded_amount' => $amount,
            'refunded_time' => $at !== '' ? $at : null,
            'refund_status' => $refundStatus,
            'refund_status_text' => AfterSaleRepository::REFUND_STATUS_TEXT[$refundStatus] ?? '',
            'refund_order' => [
                'refund_order_id' => (int)($ro['refund_order_id'] ?? $refundOrderId),
                'refund_order_sn' => trim((string)($ro['refund_order_sn'] ?? ($as['refund_order_sn'] ?? ''))) ?: null,
                'status' => $roStatus,
                'status_text' => $roStatus === null ? null : (B2bRefundService::REFUND_STATUS_TEXT[$roStatus] ?? null),
            ],
            'next_action' => 'none',
            'caliber' => $this->caliber(),
        ];
        $info['next_action_text'] = $this->autoRefundMessage($info, '登记');
        return $info;
    }

    /**
     * 自动退款的人话：已退款带金额/到账时间；退款中说明等回调。
     *
     * @param string $action 登记|确认 —— 只影响结尾的「无需人工…」措辞
     */
    public function autoRefundMessage(array $auto, string $action = '登记'): string
    {
        $channelText = (string)($auto['channel_text'] ?? '原路退回');
        $amount = (string)($auto['refunded_amount'] ?? '');
        $at = (string)($auto['refunded_time'] ?? '');
        $tail = '无需人工' . $action;
        if (($auto['auto_refund_state'] ?? '') === 'done') {
            $detail = [];
            if ($amount !== '') {
                $detail[] = '¥' . $amount;
            }
            if ($at !== '') {
                $detail[] = $at;
            }
            return '该售后单已通过' . $channelText . ($detail ? '（' . implode('，', $detail) . '）' : '') . '，' . $tail . '；系统已自动回写退款单与订单，不需要再登记凭证。';
        }
        return '该售后单已由系统发起' . $channelText . '（退款中'
            . ($amount !== '' ? '，¥' . $amount : '') . '），请等待到账，' . $tail . '。';
    }

    /** 读售后单当前退款状态（只读；不存在返回 null） */
    private function refundStatusOf(int $afterSaleId): ?int
    {
        if ($afterSaleId <= 0) {
            return null;
        }
        $v = Db::name(self::AS_TABLE)->where('id', $afterSaleId)->where('is_del', 0)->value('refund_status');
        return $v === null ? null : (int)$v;
    }

    /**
     * confirm 时「确实没有登记单」的人话（按 refund_status 给下一步指引）。
     * 注意：自动退款场景在调用前已被 autoRefundInfo 拦截，不会走到这里。
     */
    private function notRegisteredMessage(int $afterSaleId): string
    {
        $rs = $this->refundStatusOf($afterSaleId);
        if ($rs === AfterSaleRepository::REFUND_PROCESSING) {
            return '这笔退款还在处理中，没有可确认的登记记录，请等到账后刷新查看';
        }
        if ($rs === AfterSaleRepository::REFUND_DONE) {
            return '这笔已经退款完成，没有待确认的登记记录';
        }
        if ($rs === AfterSaleRepository::REFUND_NONE) {
            return '这笔还没有登记退款，请先登记退款凭证（渠道/流水号/实退金额/凭证图）';
        }
        if ($rs === AfterSaleRepository::REFUND_FAIL) {
            return '这笔退款失败过，请先重新登记退款，再确认到账';
        }
        return '未找到待确认的退款登记，请先登记';
    }

    // ==================================================================
    // 1) 登记：0/-1 → 1（退款中）
    // ==================================================================

    /**
     * @param array $params after_sale_id / channel / trade_no / real_amount / refund_time /
     *                      voucher_images(数组或JSON或逗号分隔) / remark
     * @return array{http:int,body:array,replayed:bool}
     */
    public function register(array $admin, int $adminId, array $params): array
    {
        $afterSaleId = (int)($params['after_sale_id'] ?? 0);
        if ($afterSaleId <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少 after_sale_id（售后工单ID）', ['field' => 'after_sale_id']);
        }
        /* 自动退款场景（微信原路退回）不要求填任何登记参数：直接 200 + no_need，
           不落库/不写审计/不进幂等账本（纯只读判定），避免「已退款的单却要你填凭证」的荒谬 + 409 误导。 */
        $auto = $this->autoRefundInfo($afterSaleId);
        if ($auto !== null) {
            return [
                'http' => 200,
                'body' => V6WriteSupport::okBody($auto),
                'replayed' => false,
            ];
        }
        $channel = strtolower(trim((string)($params['channel'] ?? '')));
        if (!isset(self::CHANNELS[$channel])) {
            return $this->fail(400, 'PARAM_INVALID', '退款渠道非法', [
                'field' => 'channel',
                'accepted' => array_keys(self::CHANNELS),
            ]);
        }
        $tradeNo = V6WriteSupport::cut(trim((string)($params['trade_no'] ?? '')), 64);
        if ($tradeNo === '') {
            return $this->fail(400, 'PARAM_INVALID', '请填写渠道流水号/回单号', ['field' => 'trade_no']);
        }
        $amount = $this->parseAmount($params['real_amount'] ?? null);
        if ($amount === null) {
            return $this->fail(400, 'PARAM_INVALID', '实退金额必须为大于 0 的金额（最多两位小数）', ['field' => 'real_amount']);
        }
        $refundTime = $this->parseTime((string)($params['refund_time'] ?? ''));
        if ($refundTime === null) {
            return $this->fail(400, 'PARAM_INVALID', '退款时间格式非法（示例：2026-12-19 10:30:00）', ['field' => 'refund_time']);
        }
        $vouchers = $this->parseVouchers($params['voucher_images'] ?? ($params['voucher_image'] ?? ''));
        if (count($vouchers) < 1) {
            return $this->fail(400, 'PARAM_INVALID', '请上传退款凭证图（至少 1 张，最多 ' . self::MAX_VOUCHER . ' 张）', ['field' => 'voucher_images']);
        }
        $remark = V6WriteSupport::cut(trim((string)($params['remark'] ?? '')), 200);

        $idem = [
            'after_sale_id' => $afterSaleId,
            'channel' => $channel,
            'trade_no' => $tradeNo,
            'real_amount' => $amount,
            'refund_time' => $refundTime,
            'voucher_count' => count($vouchers),
            'remark' => $remark,
        ];
        $meta = ['operator_type' => AuditCodes::OP_PLATFORM_ADMIN, 'operator_id' => $adminId, 'mer_id' => 0];

        return V6WriteSupport::run(self::ACT_REGISTER, 'platform', V6Idem::withNonceIfKeyless($idem), $meta,
            function () use ($admin, $adminId, $afterSaleId, $channel, $tradeNo, $amount, $refundTime, $vouchers, $remark) {
                return $this->doRegister($admin, $adminId, $afterSaleId, $channel, $tradeNo, $amount, $refundTime, $vouchers, $remark);
            });
    }

    private function doRegister(
        array $admin,
        int $adminId,
        int $afterSaleId,
        string $channel,
        string $tradeNo,
        string $amount,
        string $refundTime,
        array $vouchers,
        string $remark
    ): array {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $auditOpt = array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_PLATFORM]);
        $now = V6WriteSupport::now();
        $registerNo = 'RR' . date('YmdHis') . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);

        return Db::transaction(function () use ($adminId, $afterSaleId, $channel, $tradeNo, $amount, $refundTime, $vouchers, $remark, $auditOpt, $operator, $now, $registerNo) {
            // 锁售后单：并发登记串行化（同一工单只允许一条待确认登记）
            $as = Db::name(self::AS_TABLE)->where('id', $afterSaleId)->where('is_del', 0)->lock(true)->find();
            if (!$as) {
                throw new V6WriteException(404, 'REFUND_NOT_FOUND', '售后工单不存在', ['after_sale_id' => $afterSaleId]);
            }
            if ((int)$as['status'] !== AfterSaleRepository::ST_AGREE) {
                throw new V6WriteException(409, 'REFUND_NOT_APPROVED', '仅「已同意」的售后单可登记退款', [
                    'after_sale_id' => $afterSaleId,
                    'status' => (int)$as['status'],
                ]);
            }
            $refundStatus = (int)($as['refund_status'] ?? AfterSaleRepository::REFUND_NONE);
            if ($refundStatus === AfterSaleRepository::REFUND_DONE) {
                /* 走到这里说明**存在登记单**（无登记单的已退款单在 register() 入口已按自动退款返回 200 no_need）；
                   已确认的登记单给更准确的话术，仍 409 但说清楚是「登记已确认」而不是「已有待确认」。 */
                $doneRow = Db::name(self::TABLE)->where('after_sale_id', $afterSaleId)
                    ->where('state', self::STATE_CONFIRMED)->order('id', 'desc')->find();
                if ($doneRow) {
                    throw new V6WriteException(409, 'REFUND_ALREADY_DONE', '这笔退款的登记已确认到账（登记单 '
                        . (string)$doneRow['register_no'] . '），无需重复登记', [
                        'after_sale_id' => $afterSaleId,
                        'register_no' => (string)$doneRow['register_no'],
                        'confirmed_at' => (string)($doneRow['confirm_at'] ?? ''),
                    ]);
                }
                throw new V6WriteException(409, 'REFUND_ALREADY_DONE', '该售后单已退款，无需重复登记', [
                    'after_sale_id' => $afterSaleId,
                ]);
            }
            if ($refundStatus === AfterSaleRepository::REFUND_PROCESSING) {
                $exist = Db::name(self::TABLE)->where('after_sale_id', $afterSaleId)
                    ->where('state', self::STATE_REGISTERED)->find();
                if ($exist) {
                    /* 真有待确认登记（库里有行）→ 409 文案与事实一致，并带上登记单号 */
                    throw new V6WriteException(409, 'REFUND_REGISTER_PENDING', '这笔已有待确认的退款登记（登记单 '
                        . (string)$exist['register_no'] . '），请先确认到账', [
                        'after_sale_id' => $afterSaleId,
                        'register_no' => (string)$exist['register_no'],
                        'register_at' => (string)($exist['register_at'] ?? ''),
                    ]);
                }
                /* 兜底：无登记行的「退款中」只可能来自系统自动退款（入口 autoRefundInfo 已拦截，
                   这里防并发/状态竞态，仍给明确码而不是「已有待确认登记」这句假话） */
                throw new V6WriteException(409, self::CODE_AUTO_REFUNDING,
                    '该售后单已由系统发起原路退款（退款中），无需人工登记', [
                    'after_sale_id' => $afterSaleId,
                    'no_need' => true,
                    'auto_refunded' => true,
                    'refund_status' => $refundStatus,
                ]);
            }

            // 金额闸门：实退 ≤ 核定（无核定用申请）且 ≤ 订单实付
            $approved = (float)($as['approved_amount'] ?? 0) > 0 ? (float)$as['approved_amount'] : (float)($as['amount'] ?? 0);
            if ($approved > 0 && (float)$amount > $approved + self::AMOUNT_TOLERANCE) {
                throw new V6WriteException(400, 'AMOUNT_EXCEEDED', '实退金额不能超过核定金额 ¥' . number_format($approved, 2, '.', ''), [
                    'field' => 'real_amount',
                    'approved_amount' => number_format($approved, 2, '.', ''),
                ]);
            }
            $order = Db::name(self::ORDER_TABLE)->where('order_id', (int)$as['order_id'])
                ->field('order_id,order_sn,pay_price,status,uid,mer_id')->find();
            if ($order && (float)$order['pay_price'] + self::AMOUNT_TOLERANCE < (float)$amount) {
                throw new V6WriteException(400, 'AMOUNT_EXCEEDED', '实退金额不能超过订单实付 ¥' . number_format((float)$order['pay_price'], 2, '.', ''), [
                    'field' => 'real_amount',
                    'order_pay_price' => number_format((float)$order['pay_price'], 2, '.', ''),
                ]);
            }
            // 时间闸门：不能晚于当前（允许时钟偏移）、不能早于售后同意时间
            $ts = strtotime($refundTime);
            if ($ts > time() + self::CLOCK_SKEW) {
                throw new V6WriteException(400, 'TIME_INVALID', '退款时间不能晚于当前时间', ['field' => 'refund_time']);
            }
            $auditTs = (int)($as['audit_time'] ?? 0);
            if ($auditTs > 0 && $ts + 60 < $auditTs) {
                throw new V6WriteException(400, 'TIME_INVALID', '退款时间不能早于售后同意时间', ['field' => 'refund_time']);
            }

            $before = [
                'refund_status' => $refundStatus,
                'refund_status_text' => AfterSaleRepository::REFUND_STATUS_TEXT[$refundStatus] ?? '',
                'approved_amount' => V6Support::moneyOrNull($as['approved_amount'] ?? null),
            ];

            $id = (int)Db::name(self::TABLE)->insertGetId([
                'register_no' => $registerNo,
                'after_sale_id' => $afterSaleId,
                'order_id' => (int)$as['order_id'],
                'mer_id' => (int)$as['mer_id'],
                'uid' => (int)$as['uid'],
                'refund_order_id' => (int)($as['refund_order_id'] ?? 0),
                'refund_order_sn' => (string)($as['refund_order_sn'] ?? ''),
                'channel' => $channel,
                'trade_no' => $tradeNo,
                'real_amount' => $amount,
                'refund_time' => $refundTime,
                'voucher_images' => (string)json_encode(array_values($vouchers), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'voucher_count' => count($vouchers),
                'state' => self::STATE_REGISTERED,
                'remark' => $remark,
                'register_by' => $adminId,
                'register_by_name' => V6WriteSupport::cut((string)($operator['name'] ?? ''), 64),
                'register_ip' => V6WriteSupport::cut((string)($reqMeta['ip'] ?? ''), 64),
                'register_at' => $now,
                'confirm_by' => 0,
                'confirm_by_name' => '',
                'confirm_ip' => '',
                'confirm_at' => null,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            if ($id <= 0) {
                throw new V6WriteException(500, 'REGISTER_WRITE_FAILED', '退款登记写入失败');
            }

            // 0/-1 → 1（退款中）；不动 refund_time（那是对账口径的「到账时间」，确认时才落）
            Db::name(self::AS_TABLE)->where('id', $afterSaleId)->update([
                'refund_status' => AfterSaleRepository::REFUND_PROCESSING,
                'refund_fail_reason' => '',
            ]);

            V6WriteSupport::audit(
                self::OP_REGISTER,
                [
                    'target' => ['type' => 'aftersale', 'id' => $afterSaleId, 'sn' => $registerNo],
                    'before' => $before,
                    'after' => [
                        'refund_status' => AfterSaleRepository::REFUND_PROCESSING,
                        'refund_status_text' => '退款中',
                        'channel' => $channel,
                        'channel_text' => self::CHANNELS[$channel] ?? '',
                        'trade_no' => $tradeNo,
                        'real_amount' => $amount,
                        'refund_time' => $refundTime,
                        'voucher_count' => count($vouchers),
                        'register_no' => $registerNo,
                    ],
                    'merchant_id' => (int)$as['mer_id'],
                    'remark' => '退款登记（待确认）：' . (self::CHANNELS[$channel] ?? $channel)
                        . ' 流水号 ' . V6WriteSupport::cut($tradeNo, 40) . ' 实退 ¥' . $amount
                        . '；登记单 ' . $registerNo,
                ],
                $auditOpt,
                ['domain' => 'order', 'module' => 'refund', 'action' => 'register'],
                true
            );

            return [
                'data' => [
                    'after_sale_id' => $afterSaleId,
                    'register_no' => $registerNo,
                    'state' => self::STATE_REGISTERED,
                    'state_text' => self::STATE_TEXT[self::STATE_REGISTERED],
                    'refund_status' => AfterSaleRepository::REFUND_PROCESSING,
                    'refund_status_text' => AfterSaleRepository::REFUND_STATUS_TEXT[AfterSaleRepository::REFUND_PROCESSING],
                    'channel' => $channel,
                    'channel_text' => self::CHANNELS[$channel] ?? '',
                    'trade_no' => $tradeNo,
                    'real_amount' => $amount,
                    'refund_time' => $refundTime,
                    'voucher_images' => array_values($vouchers),
                    'voucher_count' => count($vouchers),
                    'order' => [
                        'order_id' => (int)($as['order_id'] ?? 0),
                        'order_sn' => (string)($order['order_sn'] ?? '') ?: null,
                        'pay_price' => $order ? V6Support::moneyOrNull($order['pay_price'] ?? null) : null,
                        'status' => $order ? (int)$order['status'] : null,
                    ],
                    'next_action' => 'confirm',
                    'next_action_text' => '核对到账后调用 POST /v6/api/refund/register/confirm 确认',
                    'caliber' => $this->caliber(),
                ],
                'degraded' => [],
            ];
        });
    }

    // ==================================================================
    // 2) 确认：1 → 2（已退款），回写退款单/订单
    // ==================================================================

    /**
     * @param array $params after_sale_id 或 register_no / note
     * @return array{http:int,body:array,replayed:bool}
     */
    public function confirm(array $admin, int $adminId, array $params): array
    {
        $afterSaleId = (int)($params['after_sale_id'] ?? 0);
        $registerNo = trim((string)($params['register_no'] ?? ''));
        if ($afterSaleId <= 0 && $registerNo === '') {
            return $this->fail(400, 'PARAM_INVALID', '缺少 after_sale_id 或 register_no', ['field' => 'after_sale_id']);
        }
        $note = V6WriteSupport::cut(trim((string)($params['note'] ?? '')), 190);
        $idem = ['after_sale_id' => $afterSaleId, 'register_no' => $registerNo, 'note' => $note];
        $meta = ['operator_type' => AuditCodes::OP_PLATFORM_ADMIN, 'operator_id' => $adminId, 'mer_id' => 0];

        return V6WriteSupport::run(self::ACT_CONFIRM, 'platform', V6Idem::withNonceIfKeyless($idem), $meta,
            function () use ($admin, $adminId, $afterSaleId, $registerNo, $note) {
                return $this->doConfirm($admin, $adminId, $afterSaleId, $registerNo, $note);
            });
    }

    private function doConfirm(array $admin, int $adminId, int $afterSaleId, string $registerNo, string $note): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $auditOpt = array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_PLATFORM]);
        $now = V6WriteSupport::now();

        return Db::transaction(function () use ($adminId, $afterSaleId, $registerNo, $note, $auditOpt, $operator, $reqMeta, $now) {
            $q = Db::name(self::TABLE)->where('state', self::STATE_REGISTERED);
            if ($registerNo !== '') {
                $q->where('register_no', $registerNo);
            } else {
                $q->where('after_sale_id', $afterSaleId);
            }
            $reg = $q->lock(true)->find();
            if (!$reg) {
                // 已确认过 → 幂等友好的 409；否则就是没登记
                $doneQ = Db::name(self::TABLE)->where('state', self::STATE_CONFIRMED);
                if ($registerNo !== '') $doneQ->where('register_no', $registerNo);
                else $doneQ->where('after_sale_id', $afterSaleId);
                $done = $doneQ->order('id', 'desc')->find();
                if ($done) {
                    throw new V6WriteException(409, 'REFUND_ALREADY_DONE', '该退款登记已确认，无需重复确认', [
                        'register_no' => (string)$done['register_no'],
                        'confirmed_at' => (string)($done['confirm_at'] ?? ''),
                    ]);
                }
                /* 没有任何登记单时，先判断是不是「系统自动退款」：是则给明确语义，
                   不再用 404 REGISTER_NOT_FOUND（它会让人以为「登记丢了」，实际钱早就原路退回）。 */
                if ($afterSaleId > 0) {
                    $auto = $this->autoRefundInfo($afterSaleId);
                    if ($auto !== null) {
                        $isDone = ($auto['auto_refund_state'] ?? '') === 'done';
                        $code = $isDone ? self::CODE_AUTO_REFUNDED : self::CODE_AUTO_REFUNDING;
                        throw new V6WriteException(409, $code, $this->autoRefundMessage($auto, '确认到账'), $auto);
                    }
                }
                throw new V6WriteException(404, 'REGISTER_NOT_FOUND', $this->notRegisteredMessage($afterSaleId), [
                    'after_sale_id' => $afterSaleId,
                    'refund_status' => $this->refundStatusOf($afterSaleId),
                ]);
            }
            $afterSaleId = (int)$reg['after_sale_id'];

            $as = Db::name(self::AS_TABLE)->where('id', $afterSaleId)->where('is_del', 0)->lock(true)->find();
            if (!$as) {
                throw new V6WriteException(404, 'REFUND_NOT_FOUND', '售后工单不存在', ['after_sale_id' => $afterSaleId]);
            }
            $refundStatus = (int)($as['refund_status'] ?? AfterSaleRepository::REFUND_NONE);
            if ($refundStatus === AfterSaleRepository::REFUND_DONE) {
                throw new V6WriteException(409, 'REFUND_ALREADY_DONE', '该售后单已退款', ['after_sale_id' => $afterSaleId]);
            }
            if ($refundStatus !== AfterSaleRepository::REFUND_PROCESSING) {
                throw new V6WriteException(409, 'REFUND_NOT_REGISTERED', '售后单不在「退款中」，无法确认（请先登记）', [
                    'after_sale_id' => $afterSaleId,
                    'refund_status' => $refundStatus,
                ]);
            }

            $degraded = [];
            // ① 登记单 1 → 2
            Db::name(self::TABLE)->where('id', (int)$reg['id'])->where('state', self::STATE_REGISTERED)->update([
                'state' => self::STATE_CONFIRMED,
                'confirm_by' => $adminId,
                'confirm_by_name' => V6WriteSupport::cut((string)($operator['name'] ?? ''), 64),
                'confirm_ip' => V6WriteSupport::cut((string)($reqMeta['ip'] ?? ''), 64),
                'confirm_at' => $now,
                'update_time' => $now,
            ]);

            // ② 售后单 1 → 2（退款时间取登记的「实际到账时间」）
            Db::name(self::AS_TABLE)->where('id', $afterSaleId)->update([
                'refund_status' => AfterSaleRepository::REFUND_DONE,
                'refund_time' => (string)($reg['refund_time'] ?? $now),
                'refund_fail_reason' => '',
            ]);

            // ③ 本地退款单 → 成功（占位单 status=0 也在这里闭环）
            $refundOrderId = (int)($reg['refund_order_id'] ?? 0);
            if ($refundOrderId <= 0) {
                $refundOrderId = (int)($as['refund_order_id'] ?? 0);
            }
            $refundOrderSn = (string)($reg['refund_order_sn'] ?? '');
            $refundOrderWritten = null;
            if ($refundOrderId > 0) {
                $ro = Db::name(self::REFUND_ORDER_TABLE)->where('refund_order_id', $refundOrderId)->lock(true)->find();
                if ($ro) {
                    $refundOrderSn = (string)$ro['refund_order_sn'];
                    $targetStatus = (int)B2bRefundService::REFUND_STATUS_SUCCESS; // =3 已退款完成
                    $mark = 'W2退款登记确认 渠道=' . (string)$reg['channel'] . ' 流水号=' . (string)$reg['trade_no']
                        . ' 实退=' . (string)$reg['real_amount'] . ' 登记单=' . (string)$reg['register_no']
                        . ' 确认人=' . (int)$adminId . ' 确认时间=' . $now;
                    if ((int)$ro['status'] !== $targetStatus) {
                        Db::name(self::REFUND_ORDER_TABLE)->where('refund_order_id', $refundOrderId)->update([
                            'status' => $targetStatus,
                            'status_time' => $now,
                            'admin_mark' => V6WriteSupport::cut($mark, 255),
                        ]);
                    }
                    // 实退与退款单金额不一致 → 不擅自改金额，提示人工核对
                    if (abs((float)$ro['refund_price'] - (float)$reg['real_amount']) > self::AMOUNT_TOLERANCE) {
                        $degraded[] = 'refund.register.amount_differs';
                    }
                    // 退款单状态链（同一退款单同一 change_type 只写一次）
                    $hasLog = (int)Db::name(self::REFUND_STATUS_TABLE)->where('refund_order_id', $refundOrderId)
                        ->where('change_type', 'refund_register_confirm')->count();
                    if ($hasLog === 0) {
                        Db::name(self::REFUND_STATUS_TABLE)->insert([
                            'refund_order_id' => $refundOrderId,
                            'change_type' => 'refund_register_confirm',
                            'change_message' => V6WriteSupport::cut('退款登记确认（线下/人工）：' . (string)$reg['channel']
                                . ' 流水号 ' . (string)$reg['trade_no'] . ' 实退 ¥' . (string)$reg['real_amount'], 256),
                            'change_time' => $now,
                        ]);
                    }
                    $refundOrderWritten = [
                        'refund_order_id' => $refundOrderId,
                        'refund_order_sn' => $refundOrderSn ?: null,
                        'status' => $targetStatus,
                    ];
                }
            }

            // ④ 订单回写（全额退款 → 订单 status=-1；商品行 is_refund 标记）
            $orderWritten = $this->writeBackOrder((int)$as['order_id'], $refundOrderId, $refundOrderSn, $now);

            V6WriteSupport::audit(
                self::OP_CONFIRM,
                [
                    'target' => ['type' => 'aftersale', 'id' => $afterSaleId, 'sn' => (string)$reg['register_no']],
                    'before' => [
                        'refund_status' => AfterSaleRepository::REFUND_PROCESSING,
                        'refund_status_text' => '退款中',
                        'register_state' => self::STATE_REGISTERED,
                    ],
                    'after' => [
                        'refund_status' => AfterSaleRepository::REFUND_DONE,
                        'refund_status_text' => '已退款',
                        'refund_time' => (string)($reg['refund_time'] ?? ''),
                        'register_state' => self::STATE_CONFIRMED,
                        'channel' => (string)$reg['channel'],
                        'trade_no' => (string)$reg['trade_no'],
                        'real_amount' => (string)$reg['real_amount'],
                        'refund_order_id' => $refundOrderId,
                        'order_status' => $orderWritten['order_status'] ?? null,
                    ],
                    'merchant_id' => (int)$as['mer_id'],
                    'remark' => '退款登记确认（已退款）：登记单 ' . (string)$reg['register_no']
                        . ' 实退 ¥' . (string)$reg['real_amount'] . ($note !== '' ? '；备注：' . V6WriteSupport::cut($note, 80) : ''),
                ],
                $auditOpt,
                ['domain' => 'order', 'module' => 'refund', 'action' => 'register.confirm'],
                true
            );

            // 资金口径提示：分润/佣金冲销不在本接口（走既有命令），明确告知调用方
            $degraded[] = 'refund.profit.reversal.manual';

            return [
                'data' => [
                    'after_sale_id' => $afterSaleId,
                    'register_no' => (string)$reg['register_no'],
                    'state' => self::STATE_CONFIRMED,
                    'state_text' => self::STATE_TEXT[self::STATE_CONFIRMED],
                    'refund_status' => AfterSaleRepository::REFUND_DONE,
                    'refund_status_text' => AfterSaleRepository::REFUND_STATUS_TEXT[AfterSaleRepository::REFUND_DONE],
                    'refund_time' => (string)($reg['refund_time'] ?? ''),
                    'channel' => (string)$reg['channel'],
                    'channel_text' => self::CHANNELS[(string)$reg['channel']] ?? '',
                    'trade_no' => (string)$reg['trade_no'],
                    'real_amount' => V6Support::moneyOrNull($reg['real_amount'] ?? null),
                    'voucher_images' => $this->decodeVouchers($reg['voucher_images'] ?? ''),
                    'confirmed_at' => $now,
                    'refund_order' => $refundOrderWritten,
                    'order' => $orderWritten,
                    'profit_reversal' => [
                        'done' => 0,
                        'note' => '分润/佣金冲销需另跑 msd:profit-refund 命令（本接口不改资金分配口径）',
                    ],
                ],
                'degraded' => array_values(array_unique($degraded)),
            ];
        });
    }

    /**
     * 订单回写（与 B2bRefundService::applyRefundState 同口径的**只读+最小写子集**）：
     *  · 商品行 is_refund：全额 3 / 部分 2
     *  · 全额退款：eb_store_order.status=-1（不动 paid 已支付事实）+ store_order_status 留痕
     * @return array{order_id:int,total_refunded:?string,full_refund:bool,order_status:?int,degraded:array}
     */
    private function writeBackOrder(int $orderId, int $refundOrderId, string $refundOrderSn, string $now): array
    {
        $out = ['order_id' => $orderId, 'total_refunded' => null, 'full_refund' => false, 'order_status' => null];
        if ($orderId <= 0) {
            return $out;
        }
        try {
            $order = Db::name(self::ORDER_TABLE)->where('order_id', $orderId)
                ->field('order_id,order_sn,pay_price,status')->find();
            if (!$order) {
                return $out;
            }
            $pay = (float)$order['pay_price'];
            $refunded = (float)Db::name(self::REFUND_ORDER_TABLE)
                ->where('order_id', $orderId)->where('is_del', 0)
                ->where('status', (int)B2bRefundService::REFUND_STATUS_SUCCESS)
                ->sum('refund_price');
            $full = $pay > 0 && $refunded + 0.001 >= $pay;

            // 商品行退款标记（0未退款 1退款中 2部分退款 3全退）
            $target = $full ? 3 : 2;
            Db::name(self::ORDER_PRODUCT_TABLE)->where('order_id', $orderId)
                ->where('is_refund', '<>', $target)->update(['is_refund' => $target]);

            if ($full) {
                Db::name(self::ORDER_TABLE)->where('order_id', $orderId)->where('status', '<>', -1)
                    ->update(['status' => -1]);
                $hasLog = (int)Db::name(self::ORDER_STATUS_TABLE)->where('order_id', $orderId)
                    ->where('type', 'order')->where('change_type', 'refund_all')->count();
                if ($hasLog === 0) {
                    Db::name(self::ORDER_STATUS_TABLE)->insert([
                        'order_id' => $orderId,
                        'order_sn' => (string)$order['order_sn'],
                        'type' => 'order',
                        'change_type' => 'refund_all',
                        'change_message' => V6WriteSupport::cut('订单已全部退款（退款登记确认，登记单对应退款单 ' . $refundOrderSn . '）', 200),
                        'nickname' => '平台',
                        'uid' => 0,
                        'user_type' => 0,
                        'change_time' => $now,
                    ]);
                }
                // 退款单维度日志（与 B2b 同结构，幂等）
                if ($refundOrderId > 0) {
                    $hasRefundLog = (int)Db::name(self::ORDER_STATUS_TABLE)->where('order_id', $refundOrderId)
                        ->where('type', 'refund')->where('change_type', 'refund_price')->count();
                    if ($hasRefundLog === 0) {
                        Db::name(self::ORDER_STATUS_TABLE)->insert([
                            'order_id' => $refundOrderId,
                            'order_sn' => $refundOrderSn,
                            'type' => 'refund',
                            'change_type' => 'refund_price',
                            'change_message' => V6WriteSupport::cut('退款成功（退款登记确认）', 200),
                            'nickname' => '平台',
                            'uid' => 0,
                            'user_type' => 0,
                            'change_time' => $now,
                        ]);
                    }
                }
            }

            $out['total_refunded'] = V6Support::moneyOrNull($refunded);
            $out['full_refund'] = $full;
            $out['order_status'] = (int)Db::name(self::ORDER_TABLE)->where('order_id', $orderId)->value('status');
        } catch (\Throwable $e) {
            $out['degraded'] = ['refund.order.writeback.failed'];
        }
        return $out;
    }

    // ==================================================================
    // 3) 登记凭证查询（财务对账 / 审核查看）
    // ==================================================================

    /**
     * @param array $params after_sale_id / order_id / state / page / pageSize
     * @return array{data:array,degraded:array}
     */
    public function detail(array $params): array
    {
        $afterSaleId = (int)($params['after_sale_id'] ?? 0);
        $orderId = (int)($params['order_id'] ?? 0);
        if ($afterSaleId <= 0 && $orderId <= 0) {
            return ['data' => V6Support::pageEnvelope([], 0, 1, 20, []) + ['list' => []], 'degraded' => ['refund.register.query.missing_key']];
        }
        $page = max(1, (int)($params['page'] ?? 1));
        $pageSize = min(V6Support::PAGE_MAX, max(1, (int)($params['pageSize'] ?? V6Support::PAGE_DEFAULT)));
        $degraded = [];
        try {
            $q = Db::name(self::TABLE);
            if ($afterSaleId > 0) $q->where('after_sale_id', $afterSaleId);
            if ($orderId > 0) $q->where('order_id', $orderId);
            if (isset($params['state']) && $params['state'] !== '' && $params['state'] !== null) {
                $q->where('state', (int)$params['state']);
            }
            $total = (int)(clone $q)->count();
            $rows = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            return ['data' => V6Support::pageEnvelope([], 0, $page, $pageSize, ['caliber' => $this->caliber()]), 'degraded' => ['refund.register.source.unavailable']];
        }

        $list = [];
        foreach ($rows as $r) {
            $state = (int)$r['state'];
            $list[] = [
                'register_no' => (string)$r['register_no'],
                'after_sale_id' => (int)$r['after_sale_id'],
                'order_id' => (int)$r['order_id'],
                'refund_order_id' => (int)$r['refund_order_id'],
                'channel' => (string)$r['channel'],
                'channel_text' => self::CHANNELS[(string)$r['channel']] ?? '',
                'trade_no' => (string)$r['trade_no'],
                'real_amount' => V6Support::moneyOrNull($r['real_amount'] ?? null),
                'refund_time' => (string)($r['refund_time'] ?? '') ?: null,
                'voucher_images' => $this->decodeVouchers($r['voucher_images'] ?? ''),
                'voucher_count' => (int)$r['voucher_count'],
                'state' => $state,
                'state_text' => self::STATE_TEXT[$state] ?? '未知',
                'remark' => (string)($r['remark'] ?? ''),
                'register' => [
                    'admin_id' => (int)$r['register_by'],
                    'name' => (string)$r['register_by_name'],
                    'at' => (string)($r['register_at'] ?? '') ?: null,
                ],
                'confirm' => [
                    'admin_id' => (int)$r['confirm_by'],
                    'name' => (string)$r['confirm_by_name'],
                    'at' => (string)($r['confirm_at'] ?? '') ?: null,
                ],
            ];
        }
        return [
            'data' => V6Support::pageEnvelope($list, $total, $page, $pageSize, ['caliber' => $this->caliber()]),
            'degraded' => $degraded,
        ];
    }

    /** 退款详情页用：某售后单的最近一条登记（含凭证），没有 → null */
    public function latestForDetail(int $afterSaleId): ?array
    {
        if ($afterSaleId <= 0) return null;
        try {
            $r = Db::name(self::TABLE)->where('after_sale_id', $afterSaleId)->order('id', 'desc')->find();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$r) return null;
        $state = (int)$r['state'];
        return [
            'register_no' => (string)$r['register_no'],
            'channel' => (string)$r['channel'],
            'channel_text' => self::CHANNELS[(string)$r['channel']] ?? '',
            'trade_no' => (string)$r['trade_no'],
            'real_amount' => V6Support::moneyOrNull($r['real_amount'] ?? null),
            'refund_time' => (string)($r['refund_time'] ?? '') ?: null,
            'voucher_images' => $this->decodeVouchers($r['voucher_images'] ?? ''),
            'voucher_count' => (int)$r['voucher_count'],
            'state' => $state,
            'state_text' => self::STATE_TEXT[$state] ?? '未知',
            'register_by_name' => (string)$r['register_by_name'],
            'register_at' => (string)($r['register_at'] ?? '') ?: null,
            'confirm_by_name' => (string)$r['confirm_by_name'],
            'confirm_at' => (string)($r['confirm_at'] ?? '') ?: null,
        ];
    }

    // ==================================================================
    // 内部工具
    // ==================================================================

    private function parseAmount($raw): ?string
    {
        if ($raw === null || $raw === '' || !is_numeric($raw)) return null;
        $v = round((float)$raw, 2);
        if ($v <= 0) return null;
        if ($v > 99999999.99) return null;
        return number_format($v, 2, '.', '');
    }

    private function parseTime(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') return null;
        $ts = strtotime($raw);
        if ($ts === false || $ts <= 0) return null;
        return date('Y-m-d H:i:s', $ts);
    }

    /** 凭证图：数组 / JSON 数组 / 逗号分隔 三种入参都支持；去重、限 5 张、只允许 http(s)//相对路径 */
    private function parseVouchers($raw): array
    {
        $arr = [];
        if (is_array($raw)) {
            $arr = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $trim = trim($raw);
            if ($trim[0] === '[') {
                $decoded = json_decode($trim, true);
                $arr = is_array($decoded) ? $decoded : [];
            } else {
                $arr = explode(',', $trim);
            }
        }
        $out = [];
        foreach ($arr as $one) {
            $url = trim((string)$one);
            if ($url === '') continue;
            if (!preg_match('#^(https?://|/)#i', $url)) continue;
            $url = mb_substr($url, 0, 255);
            if (!in_array($url, $out, true)) $out[] = $url;
            if (count($out) >= self::MAX_VOUCHER) break;
        }
        return $out;
    }

    private function decodeVouchers($raw): array
    {
        if ($raw === null || $raw === '') return [];
        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) return [];
        $out = [];
        foreach ($decoded as $one) {
            $url = trim((string)$one);
            if ($url !== '') $out[] = $url;
        }
        return $out;
    }

    private function fail(int $http, string $code, string $message, $data = null): array
    {
        return ['http' => $http, 'body' => V6WriteSupport::errBody($http, $code, $message, $data), 'replayed' => false];
    }
}
