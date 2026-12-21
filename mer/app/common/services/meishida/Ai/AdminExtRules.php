<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台 AI 扩展助手（Wave 2）· 确定性规则/事实构建（审核扩展 + 公共工具）
// |
// | 原则：规则/查库/确定性计算负责事实、数字与校验；AI 只做解释、建议、话术草稿。
// |      本类只读（SELECT），不写任何表；所有交给模型的事实均经白名单与脱敏：
// |        - 不含手机号/联系人姓名/证件/账户/凭证图 URL/订单号明文/uid/mer_id；
// |        - 金额/时间/状态等业务事实保留（脱敏后的数字用于解释）；
// |        - 订单号/提现单号仅保留尾号（如 wxo***6251）。
// | 审核域：after_sale（售后） / withdraw（提现） / buyer_auth（买家认证） / promoter（推广员：apply/reward/risk）
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

use app\common\services\meishida\AiExtTaskRegistry;
use think\facade\Db;

class AdminExtRules
{
    const MAX_ITEMS = 8;
    const MAX_RISKS = 6;
    const REVIEW_REPLY_MAX = 200;
    const BUYER_FAIL_MAX = 255;

    const CUSTOMER_TYPE_TEXT = [
        'restaurant' => '餐饮门店',
        'chain' => '餐饮连锁',
        'canteen' => '食堂集采',
        'wholesale' => '二批渠道',
    ];
    const CUSTOMER_TYPE_WORDS = [
        'restaurant' => ['餐饮', '饭店', '餐厅', '餐馆', '小吃', '面馆', '火锅', '烧烤', '快餐', '食府', '酒楼'],
        'chain' => ['连锁', '集团', '品牌', '加盟'],
        'canteen' => ['食堂', '学校', '大学', '学院', '医院', '政企', '机关', '单位', '幼儿园'],
        'wholesale' => ['批发', '二批', '经销', '商贸', '贸易', '配送', '供应链'],
    ];
    const WITHDRAW_STATUS_TEXT = [0 => '待审核', 1 => '已通过（待打款）', 2 => '已打款', 3 => '已驳回', 4 => '已取消'];
    const WITHDRAW_SOURCE_TEXT = ['reward' => '推广奖励', 'profit' => '分润收益', 'staff' => '销售员提成'];
    const WITHDRAW_ACCOUNT_TEXT = ['wechat' => '微信零钱', 'bank' => '银行卡', 'alipay' => '支付宝'];
    const WITHDRAW_PROCESSING = ['INIT', 'ACCEPTED', 'PROCESSING', 'WAIT_USER_CONFIRM', 'TRANSFERING'];
    const AFTER_SALE_STATUS_TEXT = [1 => '待商家审核', 2 => '已同意', 3 => '已拒绝', 4 => '已撤销'];
    const AFTER_SALE_REFUND_TEXT = [-1 => '退款失败', 0 => '待退款', 1 => '退款中', 2 => '已退款'];
    const AFTER_SALE_TYPE_TEXT = [1 => '货损', 2 => '少件', 3 => '其他'];
    const PROMOTER_AUDIT_TEXT = [0 => '待审核', 1 => '已通过', 2 => '已驳回'];
    const REWARD_TYPE_TEXT = [1 => '访客里程碑', 2 => '买家首单', 3 => '销售佣金', 4 => '区域分润', 5 => '等级奖励'];
    const REWARD_STATUS_TEXT = [0 => '待结算', 1 => '可用', 2 => '冻结', 3 => '已扣回'];

    // ================================================================ 公共工具

    /** 单行短文本（去控制字符/折叠空白/限长） */
    public static function s($v, int $max = 120): string
    {
        if (!is_scalar($v)) return '';
        $s = (string)$v;
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
        $s = preg_replace('/\s+/u', ' ', (string)$s);
        $s = trim((string)$s);
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
    }

    /** 安全自由文本（脱敏 PII/URL + 折叠空白 + 限长） */
    public static function safeText($v, int $max = 240): string
    {
        if (!is_scalar($v)) return '';
        $s = self::s($v, $max * 2);
        $s = AiPiiGuard::safeText($s, $max);
        return $s;
    }

    public static function num($v): float
    {
        return is_numeric($v) ? (float)$v : 0.0;
    }

    public static function intval($v): int
    {
        return is_numeric($v) ? (int)$v : 0;
    }

    public static function money($v): float
    {
        return round(self::num($v), 2);
    }

    public static function moneyFmt($v): string
    {
        return number_format(self::num($v), 2, '.', '');
    }

    /** 时间显示：unix 时间戳或 datetime 字符串 → Y-m-d H:i（失败返回 ''） */
    public static function fmtTime($v): string
    {
        if ($v === null || $v === '') return '';
        if (is_numeric($v)) {
            $ts = (int)$v;
            return $ts > 0 ? date('Y-m-d H:i', $ts) : '';
        }
        $s = self::s($v, 32);
        if ($s === '' || strpos($s, '0000-00-00') === 0) return '';
        $ts = strtotime($s);
        return $ts ? date('Y-m-d H:i', $ts) : $s;
    }

    public static function maskPhone(string $phone): string
    {
        $phone = preg_replace('/\D/', '', $phone);
        $len = strlen((string)$phone);
        if ($len < 7) return $len > 0 ? '***' : '';
        return substr($phone, 0, 3) . '****' . substr($phone, -4);
    }

    public static function maskName(string $name): string
    {
        $name = trim($name);
        if ($name === '') return '';
        $n = preg_match_all('/./u', $name, $m);
        if ($n === false || $n === 0) return '**';
        if ($n === 1) return $m[0][0] . '*';
        return $m[0][0] . str_repeat('*', min(3, $n - 1));
    }

    /** 业务单号/订单号脱敏：保留前缀字母（最多3）与尾4位，避免等长数字串触发 PII 保护 */
    public static function maskSn(string $sn): string
    {
        $sn = trim($sn);
        if ($sn === '') return '';
        $prefix = '';
        if (preg_match('/^[A-Za-z]{1,6}/', $sn, $m)) $prefix = $m[0];
        $tail = substr($sn, -4);
        if ($tail === '' || !preg_match('/[A-Za-z0-9]/', $tail)) $tail = '****';
        return $prefix . '***' . $tail;
    }

    public static function check(string $code, string $label, string $status, string $message, array $extra = []): array
    {
        $status = in_array($status, ['pass', 'warn', 'fail', 'info'], true) ? $status : 'info';
        return array_merge(['code' => $code, 'label' => $label, 'status' => $status, 'message' => $message], $extra);
    }

    public static function risk(string $title, string $detail, string $level = 'medium'): array
    {
        return ['title' => self::s($title, 24), 'detail' => self::s($detail, 120), 'level' => in_array($level, ['high', 'medium', 'low'], true) ? $level : 'medium'];
    }

    /** 检查项 → 风险（仅 fail/warn） */
    public static function risksFromChecks(array $checks, array $levelMap = []): array
    {
        $out = [];
        foreach ($checks as $c) {
            $st = (string)($c['status'] ?? '');
            if ($st !== 'fail' && $st !== 'warn') continue;
            $level = $levelMap[(string)$c['code']] ?? ($st === 'fail' ? 'high' : 'low');
            $out[] = self::risk((string)($c['label'] ?? '提示'), (string)($c['message'] ?? ''), $level);
        }
        return $out;
    }

    /**
     * 建议档位（确定性；AI 不得修改）：agree 同意 / reject 驳回 / verify 人工核验/补件 / wait 已处理无需操作 /
     * pass 通过 / freeze 冻结或暂缓 / restore 解冻 / disable 停用或拉黑
     */
    public static function recommendation(string $suggestion, string $reason, float $confidence = 0.6, ?string $label = null): array
    {
        $labels = [
            'agree' => '建议同意（仍需人工确认）',
            'reject' => '建议驳回（仍需人工确认）',
            'verify' => '建议先人工核验/补件',
            'wait' => '该单已处理，无需重复操作',
            'pass' => '建议通过（仍需人工确认）',
            'freeze' => '建议冻结/暂缓（仍需人工确认）',
            'restore' => '建议解冻（仍需人工确认）',
            'disable' => '建议停用/拉黑（仍需人工确认）',
        ];
        $confidence = max(0.0, min(0.95, $confidence));
        return [
            'suggestion' => $suggestion,
            'label' => ($label !== null && $label !== '') ? self::s($label, 60) : ($labels[$suggestion] ?? '建议人工核验'),
            'reason' => self::s($reason, 160),
            'confidence' => round($confidence, 2),
        ];
    }

    /** 检查项优先级排序：fail > warn > info > pass；用于降级 items 取前 N 条 */
    public static function sortedChecks(array $checks): array
    {
        $w = ['fail' => 0, 'warn' => 1, 'info' => 2, 'pass' => 3];
        usort($checks, function ($a, $b) use ($w) {
            return ($w[$a['status'] ?? 'info'] ?? 2) <=> ($w[$b['status'] ?? 'info'] ?? 2);
        });
        return $checks;
    }

    /** 审核域 → 页面标识 */
    public static function reviewPage(string $domain, string $scene = ''): string
    {
        if ($domain === 'after_sale') return 'after-sale';
        if ($domain === 'withdraw') return 'settlement';
        if ($domain === 'buyer_auth') return 'buyer-auth';
        if ($domain === 'promoter') return $scene === 'apply' ? 'promoter-apply' : 'promoter';
        return 'after-sale';
    }

    // ================================================================ 审核事实构建入口

    /**
     * @param string $domain after_sale|withdraw|buyer_auth|promoter
     * @param int $id 业务主键（promoter: uid 或 reward_id）
     * @param string $scene 仅 promoter：apply|reward|risk
     * @param array $context 白名单：approved_amount/plan
     * @return array facts（无原始 PII；含 checks/risks/recommendation/templates）
     * @throws AiExtException 400/404/500
     */
    public static function reviewFacts(string $domain, int $id, string $scene, array $context): array
    {
        if (!in_array($domain, AiExtTaskRegistry::REVIEW_DOMAINS, true)) {
            throw new AiExtException('domain 不合法（需为 after_sale/withdraw/buyer_auth/promoter）', 400, 'bad_input');
        }
        if ($id <= 0) throw new AiExtException('缺少业务单据 id', 400, 'bad_input');
        $plan = strtolower(self::s($context['plan'] ?? '', 12));
        if (!in_array($plan, ['', 'agree', 'reject'], true)) $plan = '';
        // 注意：approved_amount 需显式初始化 null，避免售后规则读取未定义键触发 warning→异常
        $ctx = ['plan' => $plan, 'approved_amount' => null];
        if (isset($context['approved_amount']) && $context['approved_amount'] !== '' && $context['approved_amount'] !== null) {
            if (!is_numeric($context['approved_amount'])) {
                throw new AiExtException('核定金额格式不正确', 400, 'bad_input');
            }
            $ctx['approved_amount'] = round((float)$context['approved_amount'], 2);
        }

        try {
            if ($domain === 'after_sale') return self::afterSaleFacts($id, $ctx);
            if ($domain === 'withdraw') return self::withdrawFacts($id, $ctx);
            if ($domain === 'buyer_auth') return self::buyerAuthFacts($id, $ctx);
            return self::promoterFacts($id, $scene, $ctx);
        } catch (AiExtException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new AiExtException('业务数据读取异常，请稍后重试或人工处理', 500, 'data_error');
        }
    }

    // ---------------------------------------------------------------- 售后

    private static function afterSaleFacts(int $id, array $ctx): array
    {
        $row = Db::name('meishida_after_sale')->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new AiExtException('售后单不存在或已删除', 404, 'not_found');
        $orderId = (int)($row['order_id'] ?? 0);
        $order = $orderId > 0
            ? Db::name('store_order')->where('order_id', $orderId)
                ->field('order_id,order_sn,total_num,pay_price,verify_time,paid,status,pay_type')->find()
            : null;
        $status = (int)($row['status'] ?? 0);
        $refundStatus = isset($row['refund_status']) ? (int)$row['refund_status'] : 0;
        $type = (int)($row['type'] ?? 3);
        $images = json_decode((string)($row['images'] ?? '[]'), true);
        $imgCount = is_array($images) ? count($images) : 0;
        $applyAmount = self::money($row['amount'] ?? 0);
        $approved = self::money($row['approved_amount'] ?? 0);
        $payPrice = $order ? self::money($order['pay_price'] ?? 0) : 0.0;
        $paid = $order ? ((int)($order['paid'] ?? 0) === 1) : false;
        $createTs = (int)($row['create_time'] ?? 0);
        $verifyTs = $order && !empty($order['verify_time']) ? (int)strtotime((string)$order['verify_time']) : 0;
        $within48 = true;
        $timeKnown = $verifyTs > 0 && $createTs > 0;
        if ($timeKnown) $within48 = ($createTs - $verifyTs) <= 172800;
        $canRetry = $status === 2 && $refundStatus === -1;

        $subject = [
            'type_text' => self::AFTER_SALE_TYPE_TEXT[$type] ?? '其他',
            'status_text' => self::AFTER_SALE_STATUS_TEXT[$status] ?? '未知',
            'status_code' => $status,
            'refund_status_text' => self::AFTER_SALE_REFUND_TEXT[$refundStatus] ?? '待退款',
            'apply_amount' => $applyAmount,
            'approved_amount' => $approved,
            'order_pay_price' => $payPrice,
            'qty' => (int)($row['qty'] ?? 0),
            'order_num' => $order ? (int)($order['total_num'] ?? 0) : 0,
            'evidence_count' => $imgCount,
            'apply_time' => self::fmtTime($row['create_time'] ?? ''),
            'audit_time' => self::fmtTime($row['audit_time'] ?? ''),
            'refund_time' => self::fmtTime($row['refund_time'] ?? ''),
            'order_paid' => $paid,
            'order_status_text' => $order ? self::orderStatusText((int)($order['status'] ?? 0)) : '订单不存在',
            'order_sn_tail' => $order ? self::maskSn((string)($order['order_sn'] ?? '')) : '',
            'can_retry' => $canRetry,
            'reason' => self::safeText($row['reason'] ?? '', 200),
            'merchant_reply' => self::safeText($row['merchant_reply'] ?? '', 160),
            'refund_fail_reason' => self::safeText($row['refund_fail_reason'] ?? '', 120),
            'order_verified' => $timeKnown,
            'within_48h' => $within48,
            'approved_preview' => $ctx['approved_amount'] ?? null,
        ];

        $checks = [];
        $checks[] = self::check('state_pending', '单据状态', $status === 1 ? 'pass' : 'fail',
            $status === 1 ? '当前为「待商家审核」，可进行平台审核'
                : ('当前为「' . (self::AFTER_SALE_STATUS_TEXT[$status] ?? '未知') . '」，仅待处理售后单可审核/驳回'));
        if (!$order) {
            $checks[] = self::check('order_paid', '关联订单', 'fail', '关联订单不存在或已删除，无法核验支付与实付金额，请人工核对');
        } else {
            $checks[] = self::check('order_paid', '订单支付状态', $paid ? 'pass' : 'fail',
                $paid ? ('订单已支付，实付 ¥' . self::moneyFmt($payPrice) . '，订单状态：' . self::orderStatusText((int)($order['status'] ?? 0)))
                    : '订单未支付，不符合售后退款条件');
        }
        if ($timeKnown) {
            $checks[] = self::check('time_limit_48h', '售后时限（确认收货后48小时）', $within48 ? 'pass' : 'warn',
                $within48 ? '申请时间在确认收货后 48 小时内'
                    : '申请时间超过确认收货后 48 小时（申请时间 ' . self::fmtTime($createTs) . '），请人工核对是否受理');
        } else {
            $checks[] = self::check('time_limit_48h', '售后时限（确认收货后48小时）', 'warn', '缺少确认收货时间或申请时间，无法核验 48 小时时限，请人工确认');
        }
        $amountOk = $applyAmount > 0 && ($order ? $applyAmount <= $payPrice + 0.001 : true);
        $checks[] = self::check('amount_valid', '申请金额与订单实付', $amountOk ? 'pass' : 'fail',
            $order
                ? ('申请金额 ¥' . self::moneyFmt($applyAmount) . '，订单实付 ¥' . self::moneyFmt($payPrice) . '，申请金额不得超过订单实付')
                : '无法核对申请金额与订单实付（订单缺失）');
        if ($ctx['approved_amount'] !== null) {
            $preview = (float)$ctx['approved_amount'];
            $ok = $preview > 0 && $preview <= $applyAmount + 0.001 && ($order ? $preview <= $payPrice + 0.001 : true);
            $checks[] = self::check('approved_amount_preview', '拟核定金额', $ok ? 'pass' : 'fail',
                '拟核定金额 ¥' . self::moneyFmt($preview) . '（须 >0、≤申请金额 ¥' . self::moneyFmt($applyAmount) . ' 且 ≤订单实付）');
        }
        if ($approved > 0) {
            $checks[] = self::check('approved_amount_recorded', '已核定金额', ($approved <= $applyAmount + 0.001 && ($order ? $approved <= $payPrice + 0.001 : true)) ? 'pass' : 'warn',
                '单据记录核定金额 ¥' . self::moneyFmt($approved) . '（申请金额 ¥' . self::moneyFmt($applyAmount) . '）');
        }
        if ($type === 1) {
            $checks[] = self::check('evidence', '货损凭证图片', $imgCount > 0 ? 'pass' : 'fail',
                $imgCount > 0 ? ('已上传 ' . $imgCount . ' 张凭证图片（图片不送模型）') : '货损理赔必须上传凭证图片；当前无凭证，不建议直接同意');
        } elseif ($type === 2) {
            $checks[] = self::check('evidence', '少件凭证图片', $imgCount > 0 ? 'pass' : 'warn',
                $imgCount > 0 ? ('已上传 ' . $imgCount . ' 张凭证图片（图片不送模型）') : '少件理赔建议上传凭证图片，当前无凭证，请人工确认');
        }
        if ($applyAmount > 0 && $order && abs($applyAmount - $payPrice) < 0.005) {
            $checks[] = self::check('full_refund', '全额退款', 'info', '申请金额等于订单实付（全额），请确认是否需买家退回商品或已补凭证');
        }
        if ($status === 2) {
            if ($refundStatus === 2) {
                $checks[] = self::check('refund_state', '退款执行状态', 'info', '已同意且已退款完成，无需再次操作');
            } elseif ($refundStatus === 1) {
                $checks[] = self::check('refund_state', '退款执行状态', 'info', '已同意，退款处理中：请等待微信退款通知回写，不要重复发起退款');
            } elseif ($refundStatus === -1) {
                $checks[] = self::check('refund_state', '退款执行状态', 'warn', '已同意但退款失败' . ($subject['refund_fail_reason'] !== '' ? '（' . $subject['refund_fail_reason'] . '）' : '') . '，请使用「重试退款」而非重新审核');
            } else {
                $checks[] = self::check('refund_state', '退款执行状态', 'warn', '已同意但退款未发起/为占位待人工处理，请按页面提示人工核实退款');
            }
        }
        if (($row['reason'] ?? '') !== '' && self::safeText($row['reason'], 200) !== self::s($row['reason'], 200)) {
            $checks[] = self::check('reason_pii', '申请原因', 'info', '申请原因中的联系方式等敏感信息已脱敏，仅用于理解原因');
        }
        $checks[] = self::check('reply_rule', '审核回复', 'info', '拒绝必须填写驳回原因；回复不超过 ' . self::REVIEW_REPLY_MAX . ' 字');

        $fails = array_values(array_filter($checks, function ($c) { return $c['status'] === 'fail'; }));
        $warns = array_values(array_filter($checks, function ($c) { return $c['status'] === 'warn'; }));

        $hardRejectCodes = ['order_paid'];
        $hasHardReject = false;
        foreach ($fails as $f) {
            if (in_array((string)$f['code'], $hardRejectCodes, true)) $hasHardReject = true;
        }
        if ($status !== 1) {
            $rec = self::recommendation('wait', '该售后单已处理（' . (self::AFTER_SALE_STATUS_TEXT[$status] ?? '未知') . '），无需再次审核', 0.9);
        } elseif ($hasHardReject) {
            $rec = self::recommendation('reject', '订单未支付或关联订单异常，不符合退款条件，建议驳回并说明原因', 0.75);
        } elseif ($fails) {
            $rec = self::recommendation('verify', '存在未通过的硬性校验（' . $fails[0]['label'] . '），建议先核验/补件，不建议直接同意', 0.55);
        } elseif ($warns) {
            $rec = self::recommendation('agree', '硬性校验通过，但有提醒项需人工确认', 0.55);
        } else {
            $rec = self::recommendation('agree', '硬性校验通过，可按申请金额（或核定金额）同意并发起退款', 0.68);
        }

        $approveAmount = $ctx['approved_amount'] !== null ? (float)$ctx['approved_amount'] : ($approved > 0 ? $approved : $applyAmount);
        $templates = self::afterSaleTemplates($checks, $approveAmount);

        return [
            'task' => 'admin.review',
            'domain' => 'after_sale',
            'page' => 'after-sale',
            'scene' => 'after_sale',
            'topic' => '售后审核',
            'subject' => $subject,
            'checks' => $checks,
            'risks' => self::risksFromChecks($checks),
            'recommendation' => $rec,
            'templates' => $templates,
            'apply_path' => 'reply',
            'apply_label' => '审核回复 / 驳回原因',
            'draft_paths' => ['reply'],
            'draft_max' => self::REVIEW_REPLY_MAX,
            'default_draft' => $rec['suggestion'] === 'agree' ? $templates['approve'] : ($rec['suggestion'] === 'reject' || $rec['suggestion'] === 'verify' ? $templates['reject'] : $templates['approve']),
            'plan' => $ctx['plan'],
        ];
    }

    private static function afterSaleTemplates(array $checks, float $approveAmount): array
    {
        $tpls = [];
        $codes = [];
        foreach ($checks as $c) if (($c['status'] ?? '') === 'fail') $codes[(string)$c['code']] = true;
        if (isset($codes['order_paid'])) {
            $tpls[] = ['id' => 'order_unpaid', 'label' => '订单支付状态异常', 'text' => '经核对订单支付状态异常，暂无法办理售后赔付，请联系平台客服核实后处理。'];
        }
        if (isset($codes['evidence'])) {
            $tpls[] = ['id' => 'evidence_missing', 'label' => '缺凭证图', 'text' => '本次货损理赔未提供有效凭证图片，暂无法核定赔付，请补充货损照片后重新提交。'];
        }
        if (isset($codes['amount_valid'])) {
            $tpls[] = ['id' => 'amount_exceed', 'label' => '金额超实付', 'text' => '申请金额超过订单实付金额，暂无法按申请金额赔付，请核对金额后重新提交。'];
        }
        if (isset($codes['approved_amount_preview'])) {
            $tpls[] = ['id' => 'approved_invalid', 'label' => '核定金额不合规', 'text' => '核定金额须大于 0 且不超过申请金额与订单实付金额，请调整后重新提交。'];
        }
        $tpls[] = ['id' => 'general', 'label' => '通用驳回', 'text' => '经核对，本次售后申请暂不符合赔付条件，如有疑问请联系平台客服并补充相关凭证。'];
        $rejectDefault = $tpls[0]['text'];
        $approve = '同意售后申请，将按核定金额 ¥' . self::moneyFmt($approveAmount) . ' 发起退款，请留意退款到账通知。';
        return ['approve' => $approve, 'reject' => $rejectDefault, 'reject_templates' => $tpls];
    }

    private static function orderStatusText(int $status): string
    {
        $map = [0 => '待发货', 1 => '待收货', 2 => '待评价', 3 => '已完成', 4 => '待核销', -1 => '已退款', -2 => '已取消'];
        return $map[$status] ?? '其他状态';
    }

    // ---------------------------------------------------------------- 提现

    private static function withdrawFacts(int $id, array $ctx): array
    {
        $row = Db::name('meishida_withdraw')->where('withdraw_id', $id)->find();
        if (!$row) throw new AiExtException('提现申请不存在', 404, 'not_found');
        $uid = (int)($row['uid'] ?? 0);
        $user = $uid > 0 ? Db::name('user')->where('uid', $uid)->field('uid,nickname,phone')->find() : null;

        $cfg = [
            'fee_rate' => 0.01, 'tax_rate' => 0.0, 'min_amount' => 0.0, 'max_amount' => 0.0,
            'weekly_limit' => 0, 'auto_pay' => false, 'wechat_pay_enabled' => false,
        ];
        try {
            $c = app()->make(\app\common\repositories\meishida\MeishidaWithdrawRepository::class)->configForUser($uid);
            if (is_array($c)) {
                $cfg = [
                    'fee_rate' => self::num($c['fee_rate'] ?? 0.01),
                    'tax_rate' => self::num($c['tax_rate'] ?? 0.0),
                    'min_amount' => self::num($c['min_amount'] ?? 0.0),
                    'max_amount' => self::num($c['max_amount'] ?? 0.0),
                    'weekly_limit' => (int)($c['weekly_limit'] ?? 0),
                    'auto_pay' => !empty($c['auto_pay']),
                    'wechat_pay_enabled' => (string)($c['pay_channel'] ?? '') === 'wechat',
                ];
            }
        } catch (\Throwable $e) {
        }

        $amount = self::money($row['amount'] ?? 0);
        $fee = self::money($row['fee'] ?? 0);
        $tax = self::money($row['tax'] ?? 0);
        $net = self::money($row['net_amount'] ?? 0);
        $status = (int)($row['status'] ?? 0);
        $source = (string)($row['source'] ?? 'reward');
        $accountType = (string)($row['account_type'] ?? '');
        $payState = strtoupper((string)($row['pay_state'] ?? ''));
        $payChannel = (string)($row['pay_channel'] ?? '');

        $weeklyCount = 0;
        $dupPending = 0;
        try {
            $weeklyCount = (int)Db::name('meishida_withdraw')->where('uid', $uid)
                ->where('status', '<>', 4)->where('create_time', '>=', date('Y-m-d H:i:s', time() - 7 * 86400))->count();
            $dupPending = (int)Db::name('meishida_withdraw')->where('uid', $uid)->where('source', $source)
                ->where('amount', $amount)->where('status', 0)->where('withdraw_id', '<>', $id)->count();
        } catch (\Throwable $e) {
        }

        $nickname = $user ? self::maskName((string)($user['nickname'] ?? '')) : '';
        $phoneMasked = $user ? self::maskPhone((string)($user['phone'] ?? '')) : '';
        $accountText = self::WITHDRAW_ACCOUNT_TEXT[$accountType] ?? '其他收款方式';
        $accountInfoMasked = $accountType === 'wechat' ? '微信零钱' : ($row['account_info'] ? '收款账户信息已脱敏（不送模型）' : '');

        $subject = [
            'source_text' => self::WITHDRAW_SOURCE_TEXT[$source] ?? $source,
            'wallet_type' => (string)($row['wallet_type'] ?? ''),
            'status_text' => self::WITHDRAW_STATUS_TEXT[$status] ?? '未知',
            'status_code' => $status,
            'amount' => $amount,
            'fee' => $fee,
            'tax' => $tax,
            'net_amount' => $net,
            'fee_rate_pct' => round($cfg['fee_rate'] * 100, 2),
            'tax_rate_pct' => round($cfg['tax_rate'] * 100, 2),
            'account_type_text' => $accountText,
            'account_info_masked' => $accountInfoMasked,
            'apply_time' => self::fmtTime($row['create_time'] ?? ''),
            'audit_time' => self::fmtTime($row['audit_time'] ?? ''),
            'pay_time' => self::fmtTime($row['pay_time'] ?? ''),
            'withdraw_sn_tail' => self::maskSn((string)($row['withdraw_sn'] ?? '')),
            'user_nickname_masked' => $nickname,
            'user_phone_masked' => $phoneMasked,
            'user_exists' => (bool)$user,
            'remark' => self::safeText($row['remark'] ?? '', 160),
            'admin_remark' => self::safeText($row['admin_remark'] ?? '', 160),
            'pay_state' => $payState,
            'pay_state_text' => self::payStateText($payState),
            'pay_channel_text' => $payChannel === 'wechat' ? '微信零钱打款' : ($payChannel === 'manual' ? '线下/人工打款' : '未打款'),
            'has_voucher' => trim((string)($row['pay_voucher'] ?? '')) !== '',
            'weekly_count' => $weeklyCount,
            'duplicate_pending' => $dupPending,
            'config_min_amount' => $cfg['min_amount'],
            'config_max_amount' => $cfg['max_amount'],
            'config_weekly_limit' => $cfg['weekly_limit'],
            'config_auto_pay' => $cfg['auto_pay'],
            'config_wechat_pay_enabled' => $cfg['wechat_pay_enabled'],
        ];

        $checks = [];
        $checks[] = self::check('state_pending', '单据状态', $status === 0 ? 'pass' : 'fail',
            $status === 0 ? '当前为「待审核」，可进行审核' : ('当前为「' . (self::WITHDRAW_STATUS_TEXT[$status] ?? '未知') . '」，仅待审核提现单可审核'));
        $checks[] = self::check('user_exists', '申请人', $user ? 'pass' : 'fail', $user ? '申请人存在（昵称/手机号已脱敏）' : '申请人账号不存在，请人工核对');
        $checks[] = self::check('amount_valid', '提现金额', ($amount > 0 && $net > 0) ? 'pass' : 'fail',
            '申请金额 ¥' . self::moneyFmt($amount) . '，手续费 ¥' . self::moneyFmt($fee) . '，税费 ¥' . self::moneyFmt($tax) . '，实际到账 ¥' . self::moneyFmt($net) . '（须 >0）');
        $expFee = round($amount * $cfg['fee_rate'], 2);
        $expTax = round($amount * $cfg['tax_rate'], 2);
        $expNet = round($amount - $expFee - $expTax, 2);
        $feeConsistent = abs($fee - $expFee) < 0.011 && abs($tax - $expTax) < 0.011 && abs($net - $expNet) < 0.011;
        $checks[] = self::check('fee_consistent', '手续费/到账金额一致性', $feeConsistent ? 'pass' : 'warn',
            $feeConsistent
                ? ('按当前配置（手续费率 ' . self::pct($cfg['fee_rate'] * 100) . '%、税率 ' . self::pct($cfg['tax_rate'] * 100) . '%）核算：手续费 ¥' . self::moneyFmt($expFee) . '，实际到账 ¥' . self::moneyFmt($expNet) . '，与单据一致')
                : ('按当前配置核算应为：手续费 ¥' . self::moneyFmt($expFee) . '、实际到账 ¥' . self::moneyFmt($expNet) . '，与单据记录不一致（可能为历史申请），请人工核对后再审核'));
        if ($cfg['min_amount'] > 0) {
            $checks[] = self::check('min_amount', '单笔最低提现', $amount >= $cfg['min_amount'] - 0.001 ? 'pass' : 'warn',
                '当前配置单笔最低 ¥' . self::moneyFmt($cfg['min_amount']) . '，本单 ¥' . self::moneyFmt($amount));
        }
        if ($cfg['max_amount'] > 0) {
            $checks[] = self::check('max_amount', '单笔最高提现', $amount <= $cfg['max_amount'] + 0.001 ? 'pass' : 'warn',
                '当前配置单笔最高 ¥' . self::moneyFmt($cfg['max_amount']) . '，本单 ¥' . self::moneyFmt($amount));
        }
        if ($cfg['weekly_limit'] > 0) {
            $checks[] = self::check('weekly_limit', '每周次数限制', $weeklyCount <= $cfg['weekly_limit'] ? 'pass' : 'warn',
                '当前配置每周最多 ' . $cfg['weekly_limit'] . ' 次；该用户近 7 天（含本单）已申请 ' . $weeklyCount . ' 次');
        }
        if ($accountType === 'wechat') {
            $checks[] = self::check('account_type', '收款方式', 'pass', '微信零钱收款；打款渠道：' . ($cfg['wechat_pay_enabled'] ? '微信零钱打款已启用（可发起自动打款）' : '未启用微信打款，需人工打款登记'));
        } elseif (in_array($accountType, ['bank', 'alipay'], true)) {
            $checks[] = self::check('account_type', '收款方式', 'warn', $accountText . '收款：请人工核对收款账户实况（账户信息不送模型、不在 AI 面板展示），非微信零钱需线下打款并登记凭证');
        } else {
            $checks[] = self::check('account_type', '收款方式', 'warn', '收款方式未识别或异常，请人工核对收款信息');
        }
        if ($payState !== '') {
            if (in_array($payState, self::WITHDRAW_PROCESSING, true)) {
                $checks[] = self::check('pay_state', '打款状态', 'warn', '微信打款处理中（' . $payState . '）：请勿重复发起打款，等待回写');
            } elseif ($payState === 'FAIL') {
                $checks[] = self::check('pay_state', '打款状态', 'warn', '上次打款失败' . ($subject['pay_state_text'] !== '' ? '（' . $subject['pay_state_text'] . '）' : '') . '，请核对失败原因后再处理');
            } elseif ($payState === 'SUCCESS' && $status !== 2) {
                $checks[] = self::check('pay_state', '打款状态', 'warn', '打款状态显示成功，但申请状态不是「已打款」，请人工核对是否需同步状态');
            } elseif ($payState === 'SUCCESS') {
                $checks[] = self::check('pay_state', '打款状态', 'info', '已打款成功，无需重复操作');
            }
        }
        if ($dupPending > 0) {
            $checks[] = self::check('duplicate_pending', '重复申请检查', 'warn', '该用户存在 ' . $dupPending . ' 笔同来源、同金额的待审核提现申请，请注意是否重复提交');
        }
        if ($status === 1) {
            $checks[] = self::check('next_step', '后续动作', 'info', '已审核通过：请按页面打款登记/微信零钱打款流程处理，打款后状态才变为已打款');
        }
        $checks[] = self::check('reply_rule', '审核备注', 'info', '驳回/通过均建议填写审核备注（≤255 字），便于申请人查看与审计');

        $fails = array_values(array_filter($checks, function ($c) { return $c['status'] === 'fail'; }));
        $warns = array_values(array_filter($checks, function ($c) { return $c['status'] === 'warn'; }));
        if ($status !== 0) {
            $rec = self::recommendation('wait', '该提现单当前为「' . (self::WITHDRAW_STATUS_TEXT[$status] ?? '未知') . '」，无需再次审核', 0.9);
        } elseif ($fails) {
            $rec = self::recommendation('verify', '存在未通过的硬性校验（' . $fails[0]['label'] . '），建议先人工核对', 0.55);
        } elseif ($warns) {
            $rec = self::recommendation('agree', '硬性校验通过，但有提醒项需人工确认', 0.55);
        } else {
            $rec = self::recommendation('agree', '金额/手续费/收款方式校验通过，可按流程审核通过并打款', 0.68);
        }

        $subjectText = '提现审核：' . (self::WITHDRAW_STATUS_TEXT[$status] ?? '未知') . '，申请 ¥' . self::moneyFmt($amount)
            . '，实际到账 ¥' . self::moneyFmt($net) . '，收款方式：' . $accountText;
        $tpls = [];
        if ($warns) {
            foreach ($warns as $w) {
                $tpls[] = ['id' => 'warn_' . $w['code'], 'label' => $w['label'], 'text' => '经核对，' . $w['message'] . '；本次提现申请暂缓处理，请核对后重新提交或联系平台客服。'];
            }
        }
        $tpls[] = ['id' => 'info_incomplete', 'label' => '收款信息/账户待核对', 'text' => '经核对，收款信息或账户状态需进一步确认，本次提现申请暂缓处理，请核对收款信息后重新提交或联系平台客服。'];
        $tpls[] = ['id' => 'general', 'label' => '通用驳回', 'text' => '经核对，本次提现申请暂不符合打款条件，请核对后重新提交或联系平台客服。'];
        $approve = '提现审核通过，将按流程在 24 小时内打款，实际到账 ¥' . self::moneyFmt($net) . '，请留意到账通知。';
        $rejectDefault = $tpls[0]['text'];

        return [
            'task' => 'admin.review',
            'domain' => 'withdraw',
            'page' => 'settlement',
            'scene' => 'withdraw',
            'topic' => '提现审核',
            'subject' => $subject,
            'subject_text' => $subjectText,
            'checks' => $checks,
            'risks' => self::risksFromChecks($checks),
            'recommendation' => $rec,
            'templates' => ['approve' => $approve, 'reject' => $rejectDefault, 'reject_templates' => $tpls],
            'apply_path' => 'remark',
            'apply_label' => '审核备注 / 驳回原因',
            'draft_paths' => ['remark'],
            'draft_max' => 255,
            'default_draft' => $rec['suggestion'] === 'agree' ? $approve : ($rec['suggestion'] === 'wait' ? '' : $rejectDefault),
            'plan' => $ctx['plan'],
        ];
    }

    private static function pct($v): string
    {
        $v = round((float)$v, 2);
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    private static function payStateText(string $state): string
    {
        $map = [
            'SUCCESS' => '打款成功', 'FAIL' => '打款失败', 'CANCELLED' => '已取消',
            'INIT' => '初始化', 'ACCEPTED' => '已受理', 'PROCESSING' => '处理中',
            'WAIT_USER_CONFIRM' => '待用户确认', 'TRANSFERING' => '转账中',
        ];
        return $map[$state] ?? '';
    }

    // ---------------------------------------------------------------- 买家认证

    private static function buyerAuthFacts(int $id, array $ctx): array
    {
        $row = Db::name('meishida_buyer_auth')->where('id', $id)->find();
        if (!$row) throw new AiExtException('买家认证申请不存在', 404, 'not_found');
        $uid = (int)($row['uid'] ?? 0);
        $user = $uid > 0 ? Db::name('user')->where('uid', $uid)->field('uid,customer_type,create_time')->find() : null;
        $prior = [];
        try {
            $rows = Db::name('meishida_buyer_auth')->where('uid', $uid)->where('id', '<>', $id)
                ->order('id desc')->limit(3)->field('id,status,fail_msg,customer_type,create_time')->select()->toArray();
            foreach ($rows as $r) {
                $prior[] = [
                    'status_text' => [0 => '待审核', 1 => '已通过', 2 => '已驳回'][(int)$r['status']] ?? '未知',
                    'fail_msg' => self::safeText($r['fail_msg'] ?? '', 120),
                    'apply_time' => self::fmtTime($r['create_time'] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
        }
        $status = (int)($row['status'] ?? 0);
        $type = (string)($row['customer_type'] ?? '');
        $typeText = self::CUSTOMER_TYPE_TEXT[$type] ?? '';
        $shopRaw = (string)($row['shop_name'] ?? '');
        $shopMasked = $shopRaw === '' ? '' : (mb_substr($shopRaw, 0, 2) . str_repeat('*', max(2, min(6, mb_strlen($shopRaw) - 2))));
        $contactRaw = (string)($row['contact_name'] ?? '');
        $phoneRaw = (string)($row['contact_phone'] ?? '');
        $phoneOk = preg_match('/^1[3-9]\d{9}$/', $phoneRaw) === 1;
        $hasLicense = trim((string)($row['license_image'] ?? '')) !== '';
        $userCertified = $user && trim((string)($user['customer_type'] ?? '')) !== '';
        $userCertType = $user ? (string)($user['customer_type'] ?? '') : '';

        $subject = [
            'status_text' => [0 => '待审核', 1 => '已通过', 2 => '已驳回'][$status] ?? '未知',
            'status_code' => $status,
            'shop_name_masked' => $shopMasked,
            'shop_name_len' => mb_strlen($shopRaw),
            'customer_type' => $type,
            'customer_type_text' => $typeText,
            'has_license' => $hasLicense,
            'contact_masked' => self::maskName($contactRaw),
            'contact_phone_masked' => self::maskPhone($phoneRaw),
            'contact_phone_format_ok' => $phoneOk,
            'region' => self::s($row['region'] ?? '', 64),
            'fail_msg' => self::safeText($row['fail_msg'] ?? '', 160),
            'apply_time' => self::fmtTime($row['create_time'] ?? ''),
            'audit_time' => self::fmtTime($row['audit_time'] ?? ''),
            'user_exists' => (bool)$user,
            'user_already_certified' => (bool)$userCertified,
            'user_certified_type_text' => $userCertified ? (self::CUSTOMER_TYPE_TEXT[$userCertType] ?? $userCertType) : '',
            'prior_applications' => $prior,
            'reapply_after_reject' => (bool)($prior && (($prior[0]['status_text'] ?? '') === '已驳回')),
        ];

        $checks = [];
        $checks[] = self::check('state_pending', '申请状态', $status === 0 ? 'pass' : 'fail',
            $status === 0 ? '当前为「待审核」，可进行审核' : ('当前为「' . (([0 => '待审核', 1 => '已通过', 2 => '已驳回'][$status] ?? '未知')) . '」，仅待审核申请可审核'));
        $checks[] = self::check('user_exists', '买家账号', $user ? 'pass' : 'fail', $user ? '买家账号存在' : '买家账号不存在，请人工核对');
        $checks[] = self::check('shop_name', '门店/企业名称', (mb_strlen($shopRaw) >= 2 && mb_strlen($shopRaw) <= 64) ? 'pass' : ($shopRaw === '' ? 'fail' : 'warn'),
            $shopRaw === '' ? '未填写门店/企业名称' : ('已填写（长度 ' . mb_strlen($shopRaw) . ' 字，名称已脱敏，≤64 字）'));
        $checks[] = self::check('customer_type', '客户类型', isset(self::CUSTOMER_TYPE_TEXT[$type]) ? 'pass' : 'fail',
            isset(self::CUSTOMER_TYPE_TEXT[$type]) ? ('已选择客户类型：' . $typeText . '（决定可命中的档位价）') : '客户类型缺失或不在四类枚举内（餐饮门店/餐饮连锁/食堂集采/二批渠道）');
        $checks[] = self::check('license', '营业执照', $hasLicense ? 'pass' : 'fail', $hasLicense ? '已上传营业执照（凭证图片不送模型，请人工核对清晰度与经营范围）' : '未上传营业执照，不建议通过');
        $checks[] = self::check('contact', '联系人/联系电话', ($contactRaw !== '' && $phoneOk) ? 'pass' : 'fail',
            ($contactRaw === '' ? '未填写联系人' : '联系人已填（已脱敏）') . '；' . ($phoneOk ? '联系电话格式正确（已脱敏）' : '联系电话缺失或格式不正确'));
        $checks[] = self::check('region', '常驻区域', trim((string)($row['region'] ?? '')) !== '' ? 'pass' : 'warn',
            trim((string)($row['region'] ?? '')) !== '' ? ('区域：' . self::s($row['region'] ?? '', 64)) : '未填写常驻区域');
        if ($userCertified) {
            $checks[] = self::check('already_certified', '买家当前定档', 'warn',
                '该买家已定档为「' . (self::CUSTOMER_TYPE_TEXT[$userCertType] ?? $userCertType) . '」' . ($type !== '' && $type !== $userCertType ? ('，本次申请为「' . $typeText . '」，通过将变更客户类型') : '') . '，请人工确认');
        }
        // 名称语义 vs 客户类型 启发式一致性（仅提示）
        if ($shopRaw !== '' && isset(self::CUSTOMER_TYPE_TEXT[$type])) {
            $hint = self::shopTypeHint($shopRaw);
            if ($hint !== '' && $hint !== $type) {
                $checks[] = self::check('type_consistency', '类型与名称语义', 'warn',
                    '门店名称语义更接近「' . (self::CUSTOMER_TYPE_TEXT[$hint] ?? $hint) . '」，与所选「' . $typeText . '」可能不一致，请以营业执照经营范围为准人工核对');
            }
        }
        if ($prior) {
            $last = $prior[0];
            $checks[] = self::check('prior_history', '历史申请', ($last['status_text'] ?? '') === '已驳回' ? 'info' : 'info',
                '该买家此前有 ' . count($prior) . ' 条认证记录，最近一条：' . ($last['status_text'] ?? '') . ($last['fail_msg'] !== '' ? '（驳回原因：' . $last['fail_msg'] . '）' : '') . '；如本次为驳回后重提，请确认已补正');
        }
        $checks[] = self::check('fail_msg_rule', '驳回原因', 'info', '驳回必须填写原因（≤' . self::BUYER_FAIL_MAX . ' 字）；通过时留空');
        $checks[] = self::check('tier_effect', '通过后影响', 'info', '通过后将写入买家客户类型，买家登录即可命中对应档位价；请确认客户类型选择准确');

        $fails = array_values(array_filter($checks, function ($c) { return $c['status'] === 'fail'; }));
        $warns = array_values(array_filter($checks, function ($c) { return $c['status'] === 'warn'; }));
        if ($status !== 0) {
            $rec = self::recommendation('wait', '该认证申请已处理（' . (([0 => '待审核', 1 => '已通过', 2 => '已驳回'][$status] ?? '未知')) . '），无需再次审核', 0.9);
        } elseif ($fails) {
            $rec = self::recommendation('reject', '存在未通过的硬性校验（' . $fails[0]['label'] . '），建议驳回并写明需补正内容', 0.62);
        } elseif ($warns) {
            $rec = self::recommendation('agree', '硬性校验通过，但有提醒项需人工确认', 0.55);
        } else {
            $rec = self::recommendation('agree', '资料齐全且客户类型有效，可按所选类型通过认证', 0.68);
        }

        $tpls = [];
        if (isset($fails) && $fails) {
            foreach ($fails as $f) {
                $tpls[] = ['id' => 'fail_' . $f['code'], 'label' => $f['label'], 'text' => '驳回原因：' . $f['message'] . '，请补正后重新提交。'];
            }
        }
        if ($warns) {
            foreach ($warns as $w) {
                $tpls[] = ['id' => 'warn_' . $w['code'], 'label' => $w['label'], 'text' => '驳回原因：' . $w['message'] . '，请核对后重新提交。'];
            }
        }
        $tpls[] = ['id' => 'license_unclear', 'label' => '执照不清晰/信息不符', 'text' => '驳回原因：营业执照图片不清晰或经营范围与所选客户类型不符，请重新上传清晰执照并选择对应客户类型。'];
        $tpls[] = ['id' => 'info_incomplete', 'label' => '资料不完整', 'text' => '驳回原因：认证资料不完整，请补充门店名称、联系人、联系电话、常驻区域后重新提交。'];
        $tpls[] = ['id' => 'general', 'label' => '通用驳回', 'text' => '驳回原因：本次认证资料暂不符合要求，请核对后重新提交。'];
        $approve = '采购资质认证已通过，客户类型：' . ($typeText !== '' ? $typeText : '待确认') . '；登录后即可查看对应档位价。';
        $rejectDefault = $tpls[0]['text'];

        return [
            'task' => 'admin.review',
            'domain' => 'buyer_auth',
            'page' => 'buyer-auth',
            'scene' => 'buyer_auth',
            'topic' => '买家认证审核',
            'subject' => $subject,
            'checks' => $checks,
            'risks' => self::risksFromChecks($checks),
            'recommendation' => $rec,
            'templates' => ['approve' => $approve, 'reject' => $rejectDefault, 'reject_templates' => $tpls],
            'apply_path' => 'fail_msg',
            'apply_label' => '驳回原因',
            'draft_paths' => ['fail_msg', 'customer_type'],
            'draft_max' => self::BUYER_FAIL_MAX,
            'default_draft' => in_array($rec['suggestion'], ['reject', 'verify'], true) ? $rejectDefault : '',
            'default_customer_type' => isset(self::CUSTOMER_TYPE_TEXT[$type]) ? $type : '',
            'plan' => $ctx['plan'],
        ];
    }

    private static function shopTypeHint(string $shopName): string
    {
        foreach (self::CUSTOMER_TYPE_WORDS as $type => $words) {
            foreach ($words as $w) {
                if ($w !== '' && mb_strpos($shopName, $w) !== false) return $type;
            }
        }
        return '';
    }

    // ---------------------------------------------------------------- 推广员

    private static function promoterFacts(int $id, string $scene, array $ctx): array
    {
        if (!in_array($scene, ['apply', 'reward', 'risk'], true)) {
            throw new AiExtException('scene 不合法（仅支持 apply/reward/risk）', 400, 'bad_input');
        }
        if ($scene === 'reward') return self::promoterRewardFacts($id, $ctx);
        if ($scene === 'risk') return self::promoterRiskFacts($id, $ctx);
        return self::promoterApplyFacts($id, $ctx);
    }

    private static function promoterApplyFacts(int $id, array $ctx): array
    {
        $row = Db::name('meishida_promoter')->where('uid', $id)->find();
        if (!$row) throw new AiExtException('推广员申请不存在', 404, 'not_found');
        $user = Db::name('user')->where('uid', $id)->field('uid,nickname,phone,create_time')->find();
        $auditStatus = (int)($row['audit_status'] ?? 0);
        $status = (int)($row['status'] ?? 0);
        $blacklisted = false;
        try {
            $blacklisted = (int)Db::name('meishida_blacklist')->where('target_type', 1)->where('target_value', (string)$id)
                ->where('status', 1)->count() > 0;
        } catch (\Throwable $e) {
        }
        $rewardCnt = 0;
        try {
            $rewardCnt = (int)Db::name('meishida_reward')->where('uid', $id)->count();
        } catch (\Throwable $e) {
        }
        $registerDays = null;
        if ($user && !empty($user['create_time'])) {
            $ts = strtotime((string)$user['create_time']);
            if ($ts) $registerDays = max(0, (int)floor((time() - $ts) / 86400));
        }

        $subject = [
            'audit_status_text' => self::PROMOTER_AUDIT_TEXT[$auditStatus] ?? '未知',
            'audit_status' => $auditStatus,
            'promoter_status_text' => $status === 1 ? '正常' : '已停用',
            'apply_time' => self::fmtTime($row['create_time'] ?? ''),
            'audit_time' => self::fmtTime($row['audit_time'] ?? ''),
            'open_time' => self::fmtTime($row['open_time'] ?? ''),
            'audit_remark' => self::safeText($row['audit_remark'] ?? '', 160),
            'nickname_masked' => $user ? self::maskName((string)($user['nickname'] ?? '')) : '',
            'phone_masked' => $user ? self::maskPhone((string)($user['phone'] ?? '')) : '',
            'user_exists' => (bool)$user,
            'blacklisted' => $blacklisted,
            'register_days' => $registerDays,
            'existing_reward_count' => $rewardCnt,
            'has_open_time' => !empty($row['open_time']),
        ];

        $checks = [];
        $checks[] = self::check('state_pending', '申请状态', $auditStatus === 0 ? 'pass' : 'fail',
            $auditStatus === 0 ? '当前为「待审核」，可通过或驳回' : ('当前为「' . (self::PROMOTER_AUDIT_TEXT[$auditStatus] ?? '未知') . '」，仅待审核申请可审核'));
        $checks[] = self::check('user_exists', '申请人', $user ? 'pass' : 'fail', $user ? '申请人账号存在（昵称/手机号已脱敏）' : '申请人账号不存在，请人工核对');
        $checks[] = self::check('blacklist', '黑名单状态', $blacklisted ? 'fail' : 'pass',
            $blacklisted ? '该用户当前在生效黑名单中，不建议开通推广资格（如已解除请先处理黑名单）' : '未命中生效黑名单');
        if ($registerDays !== null) {
            $checks[] = self::check('account_age', '账号注册时长', $registerDays < 1 ? 'warn' : 'pass',
                $registerDays < 1 ? '账号注册不足 1 天，请留意批量注册/风控风险' : ('账号注册约 ' . $registerDays . ' 天'));
        }
        if ($status === 1 && $auditStatus === 0) {
            $checks[] = self::check('status_conflict', '状态一致性', 'warn', '申请待审核但推广员状态已为「正常」，请核对是否存在历史数据异常');
        }
        if ($rewardCnt > 0) {
            $checks[] = self::check('reward_history', '历史奖励', 'info', '该用户已有 ' . $rewardCnt . ' 笔推广奖励记录，请核对是否存在异常收益');
        }
        $checks[] = self::check('reject_reason_rule', '驳回原因', 'info', '驳回必须填写原因（≤200 字），申请人可在端内看到；通过时原因可留空');

        $fails = array_values(array_filter($checks, function ($c) { return $c['status'] === 'fail'; }));
        $warns = array_values(array_filter($checks, function ($c) { return $c['status'] === 'warn'; }));
        if ($auditStatus !== 0) {
            $rec = self::recommendation('wait', '该推广员申请已审核（' . (self::PROMOTER_AUDIT_TEXT[$auditStatus] ?? '未知') . '），无需重复操作', 0.9);
        } elseif ($blacklisted) {
            $rec = self::recommendation('reject', '申请人命中黑名单，不建议开通推广资格', 0.72);
        } elseif ($fails) {
            $rec = self::recommendation('reject', '存在未通过的硬性校验（' . $fails[0]['label'] . '），建议驳回并写明原因', 0.6);
        } elseif ($warns) {
            $rec = self::recommendation('agree', '硬性校验通过，但有提醒项需人工确认', 0.55);
        } else {
            $rec = self::recommendation('agree', '申请信息正常，可通过并开通推广资格', 0.68);
        }

        $tpls = [];
        if ($blacklisted) $tpls[] = ['id' => 'blacklist', 'label' => '黑名单', 'text' => '经审核，您的账号当前存在风控限制，暂不符合推广员开通条件，请联系平台客服核实。'];
        if ($fails) {
            foreach ($fails as $f) {
                if ($f['code'] === 'blacklist') continue;
                $tpls[] = ['id' => 'fail_' . $f['code'], 'label' => $f['label'], 'text' => '经审核，' . $f['message'] . '，暂不符合推广员开通条件，请核对后重新申请。'];
            }
        }
        if ($warns) {
            foreach ($warns as $w) {
                $tpls[] = ['id' => 'warn_' . $w['code'], 'label' => $w['label'], 'text' => '经审核，' . $w['message'] . '，本次申请暂缓通过，请补充/核对后重新申请。'];
            }
        }
        $tpls[] = ['id' => 'info_incomplete', 'label' => '资料不完整', 'text' => '经审核，申请资料不完整，暂不符合推广员开通条件，请补充后重新申请。'];
        $tpls[] = ['id' => 'general', 'label' => '通用驳回', 'text' => '经审核，暂不符合推广员开通条件，请核对后重新申请或联系平台客服。'];
        $approve = '推广员申请已通过，推广资格已开通，可在推广中心查看推广素材与收益规则。';
        $rejectDefault = $tpls[0]['text'];

        return [
            'task' => 'admin.review',
            'domain' => 'promoter',
            'page' => 'promoter-apply',
            'scene' => 'promoter_apply',
            'topic' => '推广员申请审核',
            'subject' => $subject,
            'checks' => $checks,
            'risks' => self::risksFromChecks($checks),
            'recommendation' => $rec,
            'templates' => ['approve' => $approve, 'reject' => $rejectDefault, 'reject_templates' => $tpls],
            'apply_path' => 'reason',
            'apply_label' => '审核原因 / 驳回原因',
            'draft_paths' => ['reason'],
            'draft_max' => 200,
            'default_draft' => $rec['suggestion'] === 'agree' ? $approve : ($rec['suggestion'] === 'wait' ? '' : $rejectDefault),
            'plan' => $ctx['plan'],
        ];
    }

    private static function promoterRewardFacts(int $id, array $ctx): array
    {
        $row = Db::name('meishida_reward')->where('reward_id', $id)->find();
        if (!$row) throw new AiExtException('推广奖励记录不存在', 404, 'not_found');
        $uid = (int)($row['uid'] ?? 0);
        $related = (int)($row['related_uid'] ?? 0);
        $users = [];
        $uids = array_values(array_unique(array_filter([$uid, $related])));
        if ($uids) {
            try {
                $users = Db::name('user')->whereIn('uid', $uids)->column('nickname,phone', 'uid');
            } catch (\Throwable $e) {
            }
        }
        $blackUid = false;
        $blackRel = false;
        $invalidVisits = 0;
        try {
            $blackUid = (int)Db::name('meishida_blacklist')->where('target_type', 1)->where('target_value', (string)$uid)->where('status', 1)->count() > 0;
            if ($related > 0) {
                $blackRel = (int)Db::name('meishida_blacklist')->where('target_type', 1)->where('target_value', (string)$related)->where('status', 1)->count() > 0;
                $invalidVisits = (int)Db::name('meishida_visit')->where('visitor_uid', $related)
                    ->where('visit_date', date('Y-m-d'))->where('valid', 0)->where('reason', '<>', '')->count();
            }
        } catch (\Throwable $e) {
        }
        $status = (int)($row['status'] ?? 0);
        $type = (int)($row['type'] ?? 0);
        $amount = self::money($row['amount'] ?? 0);
        $sourceType = self::s($row['source_type'] ?? '', 32);

        $subject = [
            'type_text' => self::REWARD_TYPE_TEXT[$type] ?? '奖励',
            'status_text' => self::REWARD_STATUS_TEXT[$status] ?? '未知',
            'status_code' => $status,
            'amount' => $amount,
            'source_type' => $sourceType,
            'remark' => self::safeText($row['remark'] ?? '', 160),
            'create_time' => self::fmtTime($row['create_time'] ?? ''),
            'promoter_masked' => isset($users[$uid]) ? self::maskName((string)($users[$uid]['nickname'] ?? '')) : '',
            'promoter_phone_masked' => isset($users[$uid]) ? self::maskPhone((string)($users[$uid]['phone'] ?? '')) : '',
            'related_exists' => $related > 0,
            'blacklisted' => $blackUid,
            'related_blacklisted' => $blackRel,
            'related_invalid_visits_today' => $invalidVisits,
        ];

        $checks = [];
        $checks[] = self::check('state_actionable', '奖励状态', in_array($status, [0, 2], true) ? 'pass' : ($status === 3 ? 'fail' : 'warn'),
            $status === 0 ? '当前为「待结算」，可执行 通过/冻结'
                : ($status === 1 ? '当前为「可用」，如需冻结/拉黑请用处置入口（通过操作不适用）'
                    : ($status === 2 ? '当前为「冻结」，如需恢复请用解冻（恢复待结算）' : '当前为「已扣回」，不可再审核')));
        $checks[] = self::check('amount_valid', '奖励金额', $amount > 0 ? 'pass' : 'fail', '奖励金额 ¥' . self::moneyFmt($amount) . '（须 >0）');
        if ($amount > 10000) {
            $checks[] = self::check('amount_large', '金额较大', 'warn', '单笔奖励 ¥' . self::moneyFmt($amount) . ' 较大，请人工复核来源与规则');
        }
        $checks[] = self::check('blacklist_uid', '推广员黑名单', $blackUid ? 'fail' : 'pass',
            $blackUid ? '推广员在生效黑名单中：不建议通过，建议冻结/维持冻结并核实' : '推广员未命中黑名单');
        if ($related > 0) {
            $checks[] = self::check('blacklist_related', '关联买家黑名单', $blackRel ? 'warn' : 'pass',
                $blackRel ? '关联买家在生效黑名单中，存在套利/刷单风险，请人工核实' : '关联买家未命中黑名单');
            $checks[] = self::check('visit_risk', '买家今日访问异常', $invalidVisits >= 3 ? 'warn' : 'pass',
                $invalidVisits >= 3 ? ('关联买家今日异常访问 ' . $invalidVisits . ' 次，存在刷单风险，请人工核实') : ('关联买家今日异常访问 ' . $invalidVisits . ' 次'));
        }
        $checks[] = self::check('source', '奖励来源', $sourceType !== '' ? 'pass' : 'info', '来源类型：' . ($sourceType !== '' ? $sourceType : '未记录（请人工核对来源单据）'));
        $checks[] = self::check('reason_rule', '原因/备注', 'info', '冻结（或驳回/暂缓）必须填写原因（≤100 字）；通过时可留空');

        $fails = array_values(array_filter($checks, function ($c) { return $c['status'] === 'fail'; }));
        $warns = array_values(array_filter($checks, function ($c) { return $c['status'] === 'warn'; }));
        if ($status === 3) {
            $rec = self::recommendation('wait', '该奖励已扣回，不可再审核', 0.9);
        } elseif ($blackUid) {
            $rec = self::recommendation('freeze', '推广员在生效黑名单中，建议冻结/维持冻结并核实', 0.7);
        } elseif ($fails) {
            $rec = self::recommendation('verify', '存在未通过的硬性校验（' . $fails[0]['label'] . '），请先人工核实', 0.55);
        } elseif ($warns) {
            $rec = self::recommendation($status === 2 ? 'verify' : 'freeze', '存在风险提醒（' . $warns[0]['label'] . '），建议先核实/暂缓通过', 0.5);
        } elseif ($status === 2) {
            $rec = self::recommendation('restore', '奖励当前冻结且未见风险项，如无其他问题可解冻为待结算', 0.4);
        } else {
            $rec = self::recommendation('pass', '奖励金额/黑名单/访问风险检查通过，可通过转为可用', 0.65);
        }

        $tpls = [];
        if ($blackUid) $tpls[] = ['id' => 'blacklist', 'label' => '黑名单', 'text' => '该推广员处于黑名单中，奖励暂缓结算并冻结，待风控核实后处理。'];
        if ($warns) {
            foreach ($warns as $w) {
                $tpls[] = ['id' => 'warn_' . $w['code'], 'label' => $w['label'], 'text' => '风控提醒：' . $w['message'] . '；本次奖励暂缓结算/冻结，待人工核实。'];
            }
        }
        $tpls[] = ['id' => 'risk_verify', 'label' => '疑似异常奖励', 'text' => '该笔奖励存在异常风险，暂缓结算并冻结，待人工核实来源与订单真实性。'];
        $tpls[] = ['id' => 'general', 'label' => '通用说明', 'text' => '该笔奖励暂不符合结算条件，已暂缓处理，待人工核实。'];
        $approve = '奖励通过：待结算奖励已转为可用，可在余额中查看并申请提现。';
        $rejectDefault = $tpls[0]['text'];

        return [
            'task' => 'admin.review',
            'domain' => 'promoter',
            'page' => 'promoter',
            'scene' => 'promoter_reward',
            'topic' => '推广奖励审核',
            'subject' => $subject,
            'checks' => $checks,
            'risks' => self::risksFromChecks($checks),
            'recommendation' => $rec,
            'templates' => ['approve' => $approve, 'reject' => $rejectDefault, 'reject_templates' => $tpls],
            'apply_path' => 'reason',
            'apply_label' => '原因 / 备注',
            'draft_paths' => ['reason'],
            'draft_max' => 100,
            'default_draft' => in_array($rec['suggestion'], ['freeze', 'verify', 'reject'], true) ? $rejectDefault : '',
            'plan' => $ctx['plan'],
        ];
    }

    private static function promoterRiskFacts(int $id, array $ctx): array
    {
        $row = Db::name('meishida_promoter')->where('uid', $id)->find();
        if (!$row) throw new AiExtException('推广员不存在', 404, 'not_found');
        $user = Db::name('user')->where('uid', $id)->field('uid,nickname,phone')->find();
        $blacklisted = false;
        $rewards = ['pending' => 0, 'available' => 0, 'frozen' => 0, 'total' => 0.0];
        $monthVisits = 0;
        try {
            $blacklisted = (int)Db::name('meishida_blacklist')->where('target_type', 1)->where('target_value', (string)$id)->where('status', 1)->count() > 0;
            $rows = Db::name('meishida_reward')->where('uid', $id)->field('status,COUNT(*) c,COALESCE(SUM(amount),0) s')->group('status')->select()->toArray();
            foreach ($rows as $r) {
                $st = (int)$r['status'];
                if ($st === 0) $rewards['pending'] = (int)$r['c'];
                if ($st === 1) $rewards['available'] = (int)$r['c'];
                if ($st === 2) $rewards['frozen'] = (int)$r['c'];
                $rewards['total'] = round($rewards['total'] + (float)$r['s'], 2);
            }
            $monthVisits = (int)Db::name('meishida_visit')->where('promoter_uid', $id)->where('valid', 1)
                ->where('visit_date', '>=', date('Y-m-01'))->count();
        } catch (\Throwable $e) {
        }
        $status = (int)($row['status'] ?? 0);
        $auditStatus = (int)($row['audit_status'] ?? 0);

        $subject = [
            'promoter_status_text' => $status === 1 ? '正常' : '已停用',
            'promoter_status_code' => $status,
            'audit_status_text' => self::PROMOTER_AUDIT_TEXT[$auditStatus] ?? '未知',
            'audit_status_code' => $auditStatus,
            'blacklisted' => $blacklisted,
            'nickname_masked' => $user ? self::maskName((string)($user['nickname'] ?? '')) : '',
            'phone_masked' => $user ? self::maskPhone((string)($user['phone'] ?? '')) : '',
            'open_time' => self::fmtTime($row['open_time'] ?? ''),
            'audit_remark' => self::safeText($row['audit_remark'] ?? '', 160),
            'rewards_pending_count' => $rewards['pending'],
            'rewards_available_count' => $rewards['available'],
            'rewards_frozen_count' => $rewards['frozen'],
            'rewards_total_amount' => $rewards['total'],
            'month_valid_visits' => $monthVisits,
        ];

        $checks = [];
        $checks[] = self::check('audit_passed', '推广员资格', $auditStatus === 1 ? 'pass' : 'fail',
            $auditStatus === 1 ? '推广员申请已通过' : ('推广员申请状态为「' . (self::PROMOTER_AUDIT_TEXT[$auditStatus] ?? '未知') . '」，不在推广员风控列表'));
        $checks[] = self::check('blacklist_consistency', '黑名单与状态一致性',
            ($blacklisted && $status === 1) ? 'fail' : 'pass',
            ($blacklisted && $status === 1) ? '该推广员已在黑名单中，但仍为「正常」状态：建议停用/拉黑联动处理'
                : ($blacklisted ? '已在黑名单且已停用，状态一致' : '未命中黑名单'));
        $checks[] = self::check('frozen_rewards', '冻结奖励', $rewards['frozen'] > 0 ? 'warn' : 'info',
            $rewards['frozen'] > 0 ? ('存在 ' . $rewards['frozen'] . ' 笔冻结奖励（合计 ¥' . self::moneyFmt($rewards['total']) . ' 中含冻结部分），解除黑名单后记得批量解冻') : '无冻结奖励');
        $checks[] = self::check('activity', '当月有效访问', $monthVisits > 0 ? 'pass' : 'info', '当月有效访问 ' . $monthVisits . ' 次' . ($monthVisits === 0 ? '（无有效推广访问，请留意是否为无效推广员）' : ''));
        $checks[] = self::check('reason_rule', '处置原因', 'info', '停用/拉黑必须填写原因（≤200 字），用于审计与端内提示');

        $fails = array_values(array_filter($checks, function ($c) { return $c['status'] === 'fail'; }));
        $warns = array_values(array_filter($checks, function ($c) { return $c['status'] === 'warn'; }));
        if ($auditStatus !== 1) {
            $rec = self::recommendation('wait', '该用户推广员申请尚未通过，无需在风控台处置', 0.85);
        } elseif ($blacklisted && $status === 1) {
            $rec = self::recommendation('disable', '已在黑名单但状态仍正常，建议停用/拉黑联动并核对冻结奖励', 0.72);
        } elseif ($warns) {
            $rec = self::recommendation('verify', '存在提醒项（' . $warns[0]['label'] . '），请人工核对是否需要处置', 0.55);
        } else {
            $rec = self::recommendation('wait', '当前未发现异常，如无其他线索无需处置', 0.6);
        }

        $tpls = [];
        if ($blacklisted && $status === 1) $tpls[] = ['id' => 'blacklist_conflict', 'label' => '黑名单状态不一致', 'text' => '该推广员已在黑名单中但状态仍为正常，现停用账号并核对冻结奖励，待风控核实后处理。'];
        if ($warns) {
            foreach ($warns as $w) $tpls[] = ['id' => 'warn_' . $w['code'], 'label' => $w['label'], 'text' => $w['message'] . '；为保障资金安全，先停用推广员并冻结相关奖励，待人工核实。'];
        }
        $tpls[] = ['id' => 'risk_control', 'label' => '风控停用', 'text' => '经风控核查，该推广员存在异常推广行为，现停用推广资格并冻结相关奖励，待核实后处理。'];
        $tpls[] = ['id' => 'general', 'label' => '通用处置说明', 'text' => '按平台推广风控规则处理，停用期间暂停推广与奖励结算。'];

        return [
            'task' => 'admin.review',
            'domain' => 'promoter',
            'page' => 'promoter',
            'scene' => 'promoter_risk',
            'topic' => '推广员风控处置',
            'subject' => $subject,
            'checks' => $checks,
            'risks' => self::risksFromChecks($checks),
            'recommendation' => $rec,
            'templates' => ['approve' => '已启用推广员资格，恢复推广与奖励结算。', 'reject' => $tpls[0]['text'], 'reject_templates' => $tpls],
            'apply_path' => 'reason',
            'apply_label' => '处置原因',
            'draft_paths' => ['reason'],
            'draft_max' => 200,
            'default_draft' => in_array($rec['suggestion'], ['disable', 'reject'], true) ? $tpls[0]['text'] : '',
            'plan' => $ctx['plan'],
        ];
    }

    // ================================================================ 审核降级数据（不调模型）

    public static function reviewFallback(array $facts, string $mode = 'suggest'): array
    {
        $checks = self::sortedChecks((array)($facts['checks'] ?? []));
        $items = [];
        foreach ($checks as $c) {
            if (count($items) >= 6) break;
            $st = (string)($c['status'] ?? 'info');
            if ($st === 'pass') continue;
            $items[] = [
                'title' => self::s($c['label'] ?? '检查项', 24),
                'detail' => self::s($c['message'] ?? '', 120),
                'suggestion' => $st === 'fail' ? '请先处理该项后再审核；不确定时人工核验/补件' : ($st === 'warn' ? '请人工确认该项' : '供参考'),
                'confidence' => $st === 'fail' ? 0.85 : 0.6,
            ];
        }
        if (!$items) {
            $items[] = [
                'title' => '规则校验通过',
                'detail' => (string)(($facts['recommendation']['reason'] ?? '确定性校验未发现异常')),
                'suggestion' => (string)($facts['recommendation']['label'] ?? '请人工确认后操作'),
                'confidence' => 0.65,
            ];
        }
        $summary = self::reviewSummary($facts);
        return ['summary' => $summary, 'items' => $items, 'risks' => (array)($facts['risks'] ?? []), 'draft' => null];
    }

    public static function reviewSummary(array $facts): string
    {
        $topic = (string)($facts['topic'] ?? '审核');
        $rec = (array)($facts['recommendation'] ?? []);
        $label = (string)($rec['label'] ?? '请人工确认');
        $text = (string)($facts['subject_text'] ?? '');
        if ($text === '') {
            $subject = (array)($facts['subject'] ?? []);
            $pieces = [];
            foreach (['type_text', 'status_text', 'apply_amount', 'amount', 'customer_type_text', 'audit_status_text', 'promoter_status_text'] as $k) {
                if (isset($subject[$k]) && $subject[$k] !== '' && $subject[$k] !== null) {
                    $pieces[] = is_numeric($subject[$k]) ? ('¥' . self::moneyFmt($subject[$k])) : (string)$subject[$k];
                }
            }
            $text = implode('，', array_slice($pieces, 0, 3));
        }
        $fails = 0;
        foreach ((array)($facts['checks'] ?? []) as $c) {
            if (($c['status'] ?? '') === 'fail') $fails++;
        }
        $tail = $fails > 0 ? ('；未通过 ' . $fails . ' 项硬性校验') : '；确定性校验未见硬性失败项';
        return self::s($topic . '：' . ($text !== '' ? $text . '；' : '') . $label . $tail . '（AI 仅解释，不自动审核）', 160);
    }

    // ================================================================ 统一降级入口

    /**
     * 模型失败/超时/坏 JSON/超预算/限流/关总闸时的规则模板降级数据（与模型输出同契约）。
     */
    public static function fallbackFor(string $task, array $facts, string $mode = 'suggest'): array
    {
        try {
            if ($task === 'admin.review') return self::reviewFallback($facts, $mode);
            if ($task === 'admin.profit') return AdminExtProfitRules::fallback($facts, $mode);
            if ($task === 'admin.import') return AdminExtImportRules::fallback($facts, $mode);
            if ($task === 'admin.diag') return AdminExtDiagRules::fallback($facts, $mode);
            if ($task === 'admin.help') return AdminExtHelp::fallback($facts, $mode);
        } catch (\Throwable $e) {
        }
        return [
            'summary' => 'AI 暂不可用，已按规则提示人工核对（可稍后重试）。',
            'items' => [['title' => 'AI 暂不可用', 'detail' => '模型或规则服务暂不可用，未生成 AI 建议；请人工核对页面事实。', 'suggestion' => '请稍后重试或人工处理。', 'confidence' => null]],
            'risks' => [],
            'draft' => null,
        ];
    }

    // ================================================================ 模型输出公共校验/数字白名单

    /** 递归收集数字（用于「不造数字」白名单：AI 文本中出现的数字必须来自事实） */
    public static function collectNumbers($data, array &$out): void
    {
        if (is_int($data) || is_float($data)) {
            $out[] = self::numKey($data);
            return;
        }
        if (is_string($data)) {
            if (preg_match_all('/\d+(?:\.\d+)?/', $data, $m)) {
                foreach ($m[0] as $n) $out[] = self::numKey($n);
            }
            return;
        }
        if (is_array($data)) {
            foreach ($data as $k => $v) {
                if (is_string($k) && preg_match_all('/\d+(?:\.\d+)?/', $k, $m)) {
                    foreach ($m[0] as $n) $out[] = self::numKey($n);
                }
                self::collectNumbers($v, $out);
            }
        }
    }

    public static function numKey($v): string
    {
        $f = (float)$v;
        if (abs($f - round($f)) < 0.0000001) return (string)(int)round($f);
        return rtrim(rtrim(number_format($f, 4, '.', ''), '0'), '.');
    }

    /**
     * 校验 AI 文本中出现的数字是否都在白名单内（避免模型编造金额/比例）。
     * 允许：事实中的数字 + 常见结构性数字（0-10、12、15、20、24、30、48、60、90、100 等）。
     */
    public static function numbersAllowed(string $text, array $facts): bool
    {
        if ($text === '') return true;
        $allowed = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 12, 15, 19, 20, 24, 30, 48, 60, 90, 98, 99, 100, 200, 255, 300, 1000, 10000, 100000];
        $extra = [];
        self::collectNumbers($facts, $extra);
        // 常见百分比/金额写法：15.5 等取整也允许其整数部分
        $set = [];
        foreach (array_merge($allowed, $extra) as $n) {
            $set[self::numKey($n)] = true;
            $f = (float)$n;
            $set[(string)(int)round($f)] = true;
            $set[(string)(int)floor($f)] = true;
        }
        if (!preg_match_all('/\d+(?:\.\d+)?/', $text, $m)) return true;
        foreach ($m[0] as $tok) {
            $k = self::numKey($tok);
            if (isset($set[$k])) continue;
            $f = (float)$tok;
            // 允许「约/±」类的整数四舍五入近似（仅当整数值在事实中出现）
            if (isset($set[(string)(int)round($f)])) continue;
            return false;
        }
        return true;
    }
}
