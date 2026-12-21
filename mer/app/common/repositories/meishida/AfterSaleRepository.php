<?php
// +----------------------------------------------------------------------
// | 每食达二开：售后理赔仓库（D-393 D5 规划，D-406 落地）
// | 场景：确认收货后 48h 内可发起货损/少件/其他理赔；商家审核同意/拒绝
// | 2026-12-13 P0-① 修复（资金闭环）：审核「同意」不再只改状态，而是
// |   1) 平台/商家审核同意 → 立即调用 B2bRefundService::initiateRefund() 发起微信退款；
// |   2) 本地退款单落库（复用 eb_store_refund_order），退款单号/状态回写售后单；
// |   3) 微信退款通知（retail_refund_notify）→ B2bRefundService 回写退款单 status=3
// |      → syncAfterSaleRefundStatus() 联动售后单 refund_status=2（已退款）+ 分润冲销；
// |   4) 幂等：按售后单号派生 request_id，同一售后单重复同意/重复点击不重复退款；
// |   5) 失败不静默：退款单置 -1 + 售后单 refund_status=-1 + 支付告警表记录，后台可重试；
// |   6) 非微信/B2b 渠道：生成占位退款单（status=0，需人工退款）+ 告警，不误调微信退款。
// | 红线：退款金额 ≤ 申请金额 ≤ 订单实付；不直接改 eb_store_order.paid；终态只由通知驱动。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\pay\B2bRefundService;
use think\facade\Db;
use think\facade\Log;
use think\exception\ValidateException;

class AfterSaleRepository
{
    const TABLE = 'meishida_after_sale';

    const ST_WAIT = 1;    // 待商家审核
    const ST_AGREE = 2;   // 已同意（退款处理中/已退款/退款失败，看 refund_status）
    const ST_REFUSE = 3;  // 已拒绝
    const ST_CANCEL = 4;  // 已撤销

    /** 退款执行状态（eb_meishida_after_sale.refund_status） */
    const REFUND_NONE = 0;        // 未发起 / 占位待人工
    const REFUND_PROCESSING = 1;  // 退款中（微信已受理，等通知）
    const REFUND_DONE = 2;        // 已退款（通知回写）
    const REFUND_FAIL = -1;       // 退款失败（可重试）

    /** 退款执行状态文案 */
    const REFUND_STATUS_TEXT = [
        self::REFUND_FAIL => '退款失败',
        self::REFUND_NONE => '待退款',
        self::REFUND_PROCESSING => '退款中',
        self::REFUND_DONE => '已退款',
    ];

    /** 售后时限：确认收货后 48h */
    const DEADLINE_SECONDS = 172800;

    /** 买家申请理赔 */
    public function apply(int $uid, array $data): int
    {
        $orderId = (int)($data['order_id'] ?? 0);
        $order = Db::name('store_order')->where('order_id', $orderId)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$order) throw new ValidateException('订单不存在');
        if ((int)$order['paid'] !== 1) throw new ValidateException('订单未支付，无法申请售后');
        if (!in_array((int)$order['status'], [2, 3], true)) throw new ValidateException('确认收货后方可申请售后');
        $verifyTs = $order['verify_time'] ? strtotime((string)$order['verify_time']) : 0;
        if (!$verifyTs) throw new ValidateException('缺少确认收货时间，请联系客服');
        if (time() - $verifyTs > self::DEADLINE_SECONDS) throw new ValidateException('已超过确认收货后 48 小时售后时限');

        $type = (int)($data['type'] ?? 0);
        if (!in_array($type, [1, 2, 3], true)) throw new ValidateException('请选择理赔类型');
        $images = $data['images'] ?? [];
        if (!is_array($images)) $images = [];
        $images = array_values(array_filter(array_map('strval', $images)));
        if (count($images) > 6) throw new ValidateException('凭证图片最多 6 张');
        if ($type === 1 && !$images) throw new ValidateException('货损理赔必须上传凭证图片');
        foreach ($images as $img) {
            if ($img === '' || mb_strlen($img) > 500) throw new ValidateException('凭证图片不合法');
        }

        $amount = round((float)($data['amount'] ?? 0), 2);
        if ($amount <= 0) throw new ValidateException('请填写理赔金额');
        if ($amount > (float)$order['pay_price']) throw new ValidateException('理赔金额不能超过订单实付');

        $qty = (int)($data['qty'] ?? 0);
        if (in_array($type, [1, 2], true)) {
            if ($qty <= 0) throw new ValidateException('请填写涉及件数');
            if ($qty > (int)$order['total_num']) throw new ValidateException('涉及件数不能超过订单件数');
        } else {
            $qty = max(0, $qty);
        }

        $reason = trim((string)($data['reason'] ?? ''));
        if (mb_strlen($reason) > 200) throw new ValidateException('说明不超过 200 字');

        $productId = (int)($data['order_product_id'] ?? 0);
        if ($productId > 0) {
            $exists = Db::name('store_order_product')->where('order_id', $orderId)->where('order_product_id', $productId)->count();
            if (!$exists) throw new ValidateException('商品行不存在');
        }

        $dup = Db::name(self::TABLE)
            ->where('order_id', $orderId)
            ->where('order_product_id', $productId)
            ->where('uid', $uid)
            ->where('status', self::ST_WAIT)
            ->where('is_del', 0)
            ->count();
        if ($dup) throw new ValidateException('该订单已有待审核的售后申请');

        $now = time();
        $aid = (int)Db::name(self::TABLE)->insertGetId([
            'order_id' => $orderId,
            'group_order_id' => (int)$order['group_order_id'],
            'order_product_id' => $productId,
            'uid' => $uid,
            'mer_id' => (int)$order['mer_id'],
            'type' => $type,
            'qty' => $qty,
            'amount' => $amount,
            'images' => json_encode($images, JSON_UNESCAPED_UNICODE),
            'reason' => $reason,
            'status' => self::ST_WAIT,
            'refund_status' => self::REFUND_NONE,
            'create_time' => $now,
        ]);
        // P0 通知 1.0.267：买家申请售后 → aftersale.applied（收件人=商户管理员；站内信+弹窗占位）
        try {
            $typeText = [1 => '货损理赔', 2 => '少件理赔', 3 => '其他理赔'][$type] ?? '售后申请';
            \app\common\services\meishida\NoticeDispatchService::fire('aftersale.applied', [
                'aftersale_id' => $aid,
                'order_id' => $orderId,
                'order_sn' => (string)($order['order_sn'] ?? ''),
                'aftersale_type' => $typeText,
                'amount' => number_format($amount, 2, '.', ''),
                'mer_id' => (int)$order['mer_id'],
                'uid' => $uid,
                'actor_uid' => $uid,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[msd:aftersale] notify v2 applied fail id=' . $aid . ' err=' . $e->getMessage());
        }
        return $aid;
    }

    /** 买家理赔列表 */
    public function mine(int $uid, int $page, int $limit): array
    {
        $q = Db::name(self::TABLE)->where('uid', $uid)->where('is_del', 0);
        $count = $q->count();
        $list = Db::name(self::TABLE)->where('uid', $uid)->where('is_del', 0)
            ->order('id DESC')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $this->decorate($list, true)];
    }

    /** 商家待审核理赔列表 */
    public function sellerPending(int $merId, int $page, int $limit, int $status = self::ST_WAIT): array
    {
        $q = Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0);
        if ($status) $q->where('status', $status);
        $count = $q->count();
        $list = Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0)
            ->when($status, function ($qq) use ($status) { $qq->where('status', $status); })
            ->order('id DESC')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $this->decorate($list, false)];
    }

    /** 商家后台理赔列表（status=0 全部；1/2/3/4 按状态） */
    public function merchantList(int $merId, int $status, int $page, int $limit): array
    {
        $q = Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0);
        if (in_array($status, [self::ST_WAIT, self::ST_AGREE, self::ST_REFUSE, self::ST_CANCEL], true)) {
            $q->where('status', $status);
        }
        $count = $q->count();
        $list = Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0)
            ->when(in_array($status, [self::ST_WAIT, self::ST_AGREE, self::ST_REFUSE, self::ST_CANCEL], true),
                function ($qq) use ($status) { $qq->where('status', $status); })
            ->order('id DESC')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $this->decorate($list, false)];
    }

    /** 商家后台状态计数 */
    public function summary(int $merId): array
    {
        return $this->statusSummary(Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0));
    }

    // =====================================================================
    // 平台后台（2026-12-13 P0-①/C1：平台售后审核页）
    // =====================================================================

    /** 平台后台售后列表 */
    public function platformList(array $where, int $page, int $limit): array
    {
        $count = (int)$this->platformQuery($where)->count();
        $list = $this->platformQuery($where)->order('id DESC')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $this->decorate($list, false)];
    }

    /** 平台后台售后状态计数（含退款执行状态） */
    public function platformSummary(?array $where = []): array
    {
        $where = $where ?: [];
        $map = ['wait' => 0, 'agree' => 0, 'refuse' => 0, 'cancel' => 0, 'total' => 0,
            'refund_done' => 0, 'refund_processing' => 0, 'refund_fail' => 0, 'refund_none' => 0];
        $rows = $this->platformQuery($where)->field('status,COUNT(*) c')->group('status')->select()->toArray();
        foreach ($rows as $r) {
            $st = (int)$r['status'];
            $c = (int)$r['c'];
            $map['total'] += $c;
            if ($st === self::ST_WAIT) $map['wait'] = $c;
            if ($st === self::ST_AGREE) $map['agree'] = $c;
            if ($st === self::ST_REFUSE) $map['refuse'] = $c;
            if ($st === self::ST_CANCEL) $map['cancel'] = $c;
        }
        // 已同意单的退款执行状态（仅统计 status=2，避免与上面的口径重复）
        $rRows = $this->platformQuery($where)->where('status', self::ST_AGREE)
            ->field('refund_status,COUNT(*) c')->group('refund_status')->select()->toArray();
        foreach ($rRows as $r) {
            $rs = (int)$r['refund_status'];
            $c = (int)$r['c'];
            if ($rs === self::REFUND_DONE) $map['refund_done'] = $c;
            elseif ($rs === self::REFUND_PROCESSING) $map['refund_processing'] = $c;
            elseif ($rs === self::REFUND_FAIL) $map['refund_fail'] = $c;
            else $map['refund_none'] = $c;
        }
        return $map;
    }

    private function platformQuery(array $where)
    {
        $q = Db::name(self::TABLE)->where('is_del', 0);
        $status = (int)($where['status'] ?? 0);
        if ($status > 0) $q->where('status', $status);
        $refundStatus = $where['refund_status'] ?? null;
        if ($refundStatus !== null && $refundStatus !== '') {
            $q->where('refund_status', (int)$refundStatus);
        }
        $merId = (int)($where['mer_id'] ?? 0);
        if ($merId > 0) $q->where('mer_id', $merId);
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $orderIds = Db::name('store_order')
                ->where('order_sn', 'like', '%' . $keyword . '%')
                ->whereOr('real_name', 'like', '%' . $keyword . '%')
                ->whereOr('user_phone', 'like', '%' . $keyword . '%')
                ->limit(200)->column('order_id');
            $orderIds = array_map('intval', $orderIds);
            if ($orderIds) {
                $q->whereIn('order_id', $orderIds);
            } else {
                $q->where('id', -1); // 无匹配订单 → 空结果
            }
        }
        return $q;
    }

    /** 平台后台单条（不校验商户归属） */
    public function platformDetail(int $id): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('理赔单不存在');
        $rows = $this->decorate([$row], false);
        $detail = $rows[0];
        // 关联退款单进度（有退款单号时给出本地退款单实况）
        $detail['refund_order'] = null;
        if ((int)($row['refund_order_id'] ?? 0) > 0 || (string)($row['refund_order_sn'] ?? '') !== '') {
            $refund = Db::name('store_refund_order')
                ->where('refund_order_id', (int)($row['refund_order_id'] ?? 0))
                ->whereOr('refund_order_sn', (string)($row['refund_order_sn'] ?? ''))
                ->find();
            if ($refund) {
                $detail['refund_order'] = [
                    'refund_order_id' => (int)$refund['refund_order_id'],
                    'refund_order_sn' => (string)$refund['refund_order_sn'],
                    'refund_price' => (string)$refund['refund_price'],
                    'status' => (int)$refund['status'],
                    'status_text' => B2bRefundService::REFUND_STATUS_TEXT[(int)$refund['status']] ?? '未知',
                    'fail_message' => (string)($refund['fail_message'] ?? ''),
                    'create_time' => (string)$refund['create_time'],
                    'status_time' => (string)$refund['status_time'],
                ];
            }
        }
        return $detail;
    }

    /** 商家审核（买家 token 绑定员工）：同意（可调低核定金额）/ 拒绝 */
    public function audit(int $uid, int $id, bool $agree, $approvedAmount, string $reply): array
    {
        // F-2（2026-12-20）：判权以「理赔单自身 mer_id」为权威，不再 value('mer_id') 按 uid 取第一行。
        // 原实现多店账号（uid18：mer43 店主 + mer46 员工）恒取 mer46 → 自家 mer43 的理赔单被判「无权操作」，
        // 而 mer46 的理赔单反而放行（跨店）。现在：uid 必须是该理赔单所属店的员工（且具备 aftersale_write），否则统一拒绝。
        $row = Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('理赔单不存在');
        $merId = (int)$row['mer_id'];
        if ($merId <= 0) throw new ValidateException('仅认证商家可操作');
        $merchantRepo = app()->make(\app\common\repositories\meishida\MerchantProductRepository::class);
        try {
            // 绑定校验：uid 不属于该理赔单所属店 → 与「他人理赔单」同口径拒绝（不区分无权/不存在，防遍历）
            $merchantRepo->staff($uid, $merId, false);
        } catch (ValidateException $e) {
            throw new ValidateException('无权操作该理赔单');
        }
        // 权限校验：只读员工 / 无售后码 → 沿用原权限文案（fail-closed）
        $merchantRepo->staff($uid, $merId, 'aftersale_write');
        return $this->doAudit($id, $agree, $approvedAmount, $reply, $merId, 0, 3, false);
    }

    /** 商家后台审核（商家 token）：拒绝必填原因 */
    public function auditByMerchant(int $merId, int $id, bool $agree, $approvedAmount, string $reply): array
    {
        if ($merId <= 0) throw new ValidateException('商户参数错误');
        return $this->doAudit($id, $agree, $approvedAmount, $reply, $merId, 0, 3, true);
    }

    /** 平台后台审核（平台 token）：同意即发起微信退款；拒绝必填原因 */
    public function auditByPlatform(int $adminId, int $id, bool $agree, $approvedAmount, string $reply): array
    {
        if ($adminId <= 0) throw new ValidateException('管理员参数错误');
        return $this->doAudit($id, $agree, $approvedAmount, $reply, null, $adminId, 2, true);
    }

    /**
     * 审核执行（商家/平台共用）
     * @param int|null $merId 商家审核时必填（校验归属）；平台审核传 null
     * @param int $operatorAdminId 平台/商家操作人（退款单 admin_id）
     * @param int $userType 退款单 user_type：2 平台 / 3 商户
     * @param bool $requireRefuseReason 拒绝时是否强制填写原因（商家后台/平台后台强制）
     */
    private function doAudit(int $id, bool $agree, $approvedAmount, string $reply, ?int $merId, int $operatorAdminId, int $userType, bool $requireRefuseReason = true): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('理赔单不存在');
        if ($merId !== null && (int)$row['mer_id'] !== $merId) throw new ValidateException('无权操作该理赔单');
        if ((int)$row['status'] !== self::ST_WAIT) throw new ValidateException('该理赔单已处理');

        $reply = trim($reply);
        if (mb_strlen($reply) > 200) throw new ValidateException('回复不超过 200 字');
        if (!$agree && $requireRefuseReason && $reply === '') throw new ValidateException('请填写驳回原因');

        $now = time();
        $approved = 0.0;
        if ($agree) {
            $approved = ($approvedAmount === null || $approvedAmount === '') ? (float)$row['amount'] : round((float)$approvedAmount, 2);
            if ($approved <= 0) throw new ValidateException('核定金额必须大于 0');
            if ($approved > (float)$row['amount']) throw new ValidateException('核定金额不能超过申请金额');
            // 资金安全：核定金额必须 ≤ 订单实付（申请时已校验，此处按当前订单状态复核，防历史/异常数据）
            $orderPay = (float)Db::name('store_order')->where('order_id', (int)$row['order_id'])->value('pay_price');
            if ($approved > $orderPay) throw new ValidateException('核定金额不能超过订单实付');
        }

        // 条件更新保证并发/重复提交下只有一次状态迁移（affected=1 者才下发退款）
        $affected = Db::name(self::TABLE)
            ->where('id', $id)->where('status', self::ST_WAIT)
            ->update($agree ? [
                'status' => self::ST_AGREE,
                'approved_amount' => $approved,
                'merchant_reply' => $reply,
                'audit_time' => $now,
            ] : [
                'status' => self::ST_REFUSE,
                'approved_amount' => 0,
                'merchant_reply' => $reply,
                'audit_time' => $now,
            ]);
        if ((int)$affected !== 1) throw new ValidateException('该理赔单已处理');

        $refundResult = null;
        $detail = null;
        if ($agree) {
            // 同意 → 立即发起退款（微信 B2b；非微信渠道落占位退款单）
            $refundResult = $this->executeRefund($id, $row, $approved, $operatorAdminId, $userType);
            $detail = $this->detail($id);
        } else {
            $detail = $this->detail($id);
        }

        // D-472：售后审核结果通知买家（异常在服务内吞掉，不影响审核结果）
        $resultText = $agree ? '已同意，退款处理中' : '已拒绝';
        if ($agree && $refundResult !== null) {
            if (empty($refundResult['ok'])) {
                $resultText = '已同意（退款发起失败，平台将跟进处理）';
            }
        }
        try {
            app()->make(\app\common\services\meishida\SubscribeNotifyService::class)->afterSaleResult(
                (int)$row['uid'], $id, ['aftersale' => [
                    'order_sn' => (string)$detail['order_sn'],
                    'result_text' => $resultText,
                    'approved_amount' => number_format($approved, 2, '.', ''),
                    'audit_time' => date('Y-m-d H:i'),
                    'product_name' => '售后商品',
                ]]
            );
        } catch (\Throwable $e) {
            Log::warning('[msd:aftersale] subscribe notify fail id=' . $id . ' err=' . $e->getMessage());
        }
        // P0 通知 1.0.267：售后审核结果 → aftersale.approved / aftersale.rejected
        // 开关=1 时接管站内信（旧订阅链与 IM 保留）；=0 时走下方旧逻辑不变。
        $v2AfterSale = false;
        try {
            $v2AfterSale = \app\common\services\meishida\NoticeDispatchService::fire($agree ? 'aftersale.approved' : 'aftersale.rejected', [
                'aftersale_id' => $id,
                'order_id' => (int)($row['order_id'] ?? 0),
                'order_sn' => (string)$detail['order_sn'],
                'amount' => number_format($approved, 2, '.', ''),
                'result' => $resultText,
                'reason' => $reply,
                'audit_time' => date('Y-m-d H:i:s', $now),
                'uid' => (int)$row['uid'],
                'mer_id' => (int)$row['mer_id'],
                'order_mer_id' => (int)$row['mer_id'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('[msd:aftersale] notify v2 result fail id=' . $id . ' err=' . $e->getMessage());
        }
        // 1.0.285：平台审核（userType=2）时补发「商户侧」售后结果；商户自己审核不给自己发通知
        if ($userType === 2) {
            try {
                \app\common\services\meishida\NoticeDispatchService::fire(
                    $agree ? 'aftersale.merchant_agreed' : 'aftersale.merchant_refused',
                    [
                        'aftersale_id' => $id,
                        'order_id' => (int)($row['order_id'] ?? 0),
                        'order_sn' => (string)($detail['order_sn'] ?? ''),
                        'amount' => number_format($approved, 2, '.', ''),
                        'result' => $agree ? '同意' : '拒绝',
                        'reason' => $reply,
                        'audit_time' => date('Y-m-d H:i:s', $now),
                        'uid' => (int)$row['uid'],
                        'mer_id' => (int)$row['mer_id'],
                        'order_mer_id' => (int)$row['mer_id'],
                        'actor_admin_id' => $operatorAdminId,
                    ],
                    ['type' => 'after_sale', 'id' => $id]
                );
            } catch (\Throwable $e) {
                Log::warning('[msd:aftersale] notify v2 merchant result fail id=' . $id . ' err=' . $e->getMessage());
            }
        }
        // D-585：售后审核结果站内消息（旧逻辑；v2 接管时跳过；link 修正为有效页面 order-detail）
        if (!$v2AfterSale) {
            try {
                app()->make(\app\common\services\meishida\NoticeCenterService::class)->push(
                    (int)$row['uid'],
                    'after_sale',
                    '售后审核结果',
                    '您的售后申请' . $resultText . '，订单 ' . (string)$detail['order_sn'],
                    '/pages/meishida-order/order-detail?order_id=' . (int)($row['order_id'] ?? 0),
                    (int)$row['mer_id']
                );
            } catch (\Throwable $e) {
                Log::warning('[msd:aftersale] notice push fail id=' . $id . ' err=' . $e->getMessage());
            }
        }
        // D-479：售后审核结果 IM 通知买家（异常内吞）
        try {
            app()->make(\app\common\services\meishida\ImMessageService::class)->text(
                (int)$row['mer_id'],
                (int)$row['uid'],
                '售后审核结果：' . $resultText . '，订单 ' . (string)$detail['order_sn']
                . '，核定金额 ¥' . number_format($approved, 2, '.', '')
            );
        } catch (\Throwable $e) {
            Log::warning('[msd:aftersale] im notify fail id=' . $id . ' err=' . $e->getMessage());
        }

        $detail['refund_result'] = $refundResult ? [
            'ok' => (bool)($refundResult['ok'] ?? false),
            'msg' => (string)($refundResult['msg'] ?? ''),
        ] : null;
        return $detail;
    }

    /**
     * 执行退款（审核同意 / 重试共用）
     * - 微信 B2b：调用 B2bRefundService::initiateRefund（金额校验/幂等/告警/退款单落库）
     * - 非微信渠道：不调微信，落占位退款单（status=0 需人工退款）+ 告警
     * - 结果回写售后单 refund_order_id / refund_order_sn / refund_status / refund_attempts
     *
     * @return array{ok:bool,msg:string,data:array}
     */
    private function executeRefund(int $id, array $row, float $approved, int $operatorAdminId, int $userType): array
    {
        $attempt = (int)Db::name(self::TABLE)->where('id', $id)->value('refund_attempts') + 1;
        // 幂等键：首次固定 aftersale:{id}（重复点击同号）；重试追加轮次（避免命中上次失败单）
        $requestId = 'aftersale:' . $id . ($attempt > 1 ? ':r' . $attempt : '');
        $reason = '售后理赔#' . $id . '：' . mb_substr(trim((string)$row['reason']), 0, 80);
        $now = date('Y-m-d H:i:s');

        try {
            /** @var B2bRefundService $refundService */
            $refundService = app()->make(B2bRefundService::class);
            $res = $refundService->initiateRefund([
                'order_id' => (int)$row['order_id'],
                'refund_amount' => number_format($approved, 2, '.', ''),
                'reason' => $reason,
                'request_id' => $requestId,
                'admin_id' => $operatorAdminId,
                'user_type' => $userType,
                'source' => 'aftersale',
            ]);
        } catch (\Throwable $e) {
            Log::error('[msd:aftersale] refund invoke fail id=' . $id . ' err=' . $e->getMessage());
            $res = ['ok' => false, 'msg' => '退款服务异常：' . $e->getMessage(), 'data' => []];
        }

        if (!empty($res['ok'])) {
            $data = $res['data'] ?? [];
            $done = (int)($data['status'] ?? 0) === B2bRefundService::REFUND_STATUS_SUCCESS;
            Db::name(self::TABLE)->where('id', $id)->update([
                'refund_order_id' => (int)($data['refund_order_id'] ?? 0),
                'refund_order_sn' => (string)($data['out_refund_no'] ?? ''),
                'refund_status' => $done ? self::REFUND_DONE : self::REFUND_PROCESSING,
                'refund_fail_reason' => '',
                'refund_attempts' => $attempt,
                'refund_time' => $now,
            ]);
            Log::info('[msd:aftersale] refund accepted id=' . $id . ' order_id=' . (int)$row['order_id']
                . ' amount=' . number_format($approved, 2) . ' sn=' . (string)($data['out_refund_no'] ?? '')
                . ' attempt=' . $attempt);
            return $res;
        }

        // 失败：可自动退款渠道失败 → 关联失败退款单 + 告警（后台可重试）
        $msg = (string)($res['msg'] ?? '退款发起失败');
        $data = $res['data'] ?? [];
        $nonWechat = (strpos($msg, '非微信系支付订单') !== false);
        if ($nonWechat) {
            // 非微信/B2b 渠道：落占位退款单（需人工退款/对公转账），并告警；不误调微信
            $placeholder = $this->createPlaceholderRefund($id, $row, $approved, $operatorAdminId, $userType, $msg);
            $data = $placeholder;
        }
        Db::name(self::TABLE)->where('id', $id)->update([
            'refund_order_id' => (int)($data['refund_order_id'] ?? 0),
            'refund_order_sn' => (string)($data['out_refund_no'] ?? ''),
            'refund_status' => $nonWechat ? self::REFUND_NONE : self::REFUND_FAIL,
            'refund_fail_reason' => mb_substr($msg, 0, 250, 'UTF-8'),
            'refund_attempts' => $attempt,
            'refund_time' => $now,
        ]);
        // 告警落表（表未部署时静默；不影响审核结果）
        $this->recordRefundAlert($id, $row, $msg, $nonWechat);
        Log::warning('[msd:aftersale] refund fail id=' . $id . ' order_id=' . (int)$row['order_id']
            . ' msg=' . $msg . ' non_wechat=' . ($nonWechat ? 1 : 0) . ' attempt=' . $attempt);
        return $res;
    }

    /** 非微信渠道：生成占位退款单（status=0 待人工处理），保证有单据可对账 */
    private function createPlaceholderRefund($id, array $row, float $approved, int $operatorAdminId, int $userType, string $why): array
    {
        $sn = 'MSDAS' . $id . date('YmdHis');
        $now = date('Y-m-d H:i:s');
        try {
            $exists = Db::name('store_refund_order')->where('order_id', (int)$row['order_id'])
                ->where('status', 0)->where('is_del', 0)->where('refund_price', number_format($approved, 2, '.', ''))->find();
            if ($exists) {
                return ['refund_order_id' => (int)$exists['refund_order_id'], 'out_refund_no' => (string)$exists['refund_order_sn'], 'placeholder' => true];
            }
            $refundOrderId = (int)Db::name('store_refund_order')->insertGetId([
                'refund_order_sn' => $sn,
                'order_id' => (int)$row['order_id'],
                'uid' => (int)$row['uid'],
                'mer_id' => (int)$row['mer_id'],
                'refund_type' => 1,
                'refund_message' => mb_strcut('售后理赔#' . $id . ' 需人工退款', 0, 120, 'UTF-8'),
                'refund_price' => number_format($approved, 2, '.', ''),
                'refund_num' => 0,
                'status' => 0,
                'status_time' => $now,
                'create_time' => $now,
                'admin_id' => $operatorAdminId,
                'user_type' => $userType,
                'mark' => mb_strcut('售后同意退款：' . $why . '（占位单，需人工退款/对公转账）', 0, 200, 'UTF-8'),
            ]);
            Db::name('store_refund_status')->insert([
                'refund_order_id' => $refundOrderId,
                'change_type' => 'refund_create',
                'change_message' => mb_strcut('售后理赔#' . $id . ' 非微信渠道，生成人工退款占位单：' . $why, 0, 256, 'UTF-8'),
                'change_time' => $now,
            ]);
            return ['refund_order_id' => $refundOrderId, 'out_refund_no' => $sn, 'placeholder' => true];
        } catch (\Throwable $e) {
            Log::error('[msd:aftersale] placeholder refund create fail id=' . $id . ' err=' . $e->getMessage());
            return [];
        }
    }

    /** 退款失败告警（复用支付告警表；表未部署时静默降级） */
    private function recordRefundAlert(int $id, array $row, string $msg, bool $placeholder = false): void
    {
        try {
            $repo = app()->make(MeishidaPayAlertRepository::class);
            $orderSn = (string)Db::name('store_order')->where('order_id', (int)$row['order_id'])->value('order_sn');
            $repo->recordFailure([
                'alert_type' => 'aftersale_refund_fail',
                'reason' => $placeholder ? 'non_wechat_manual_refund' : 'refund_api_fail',
                'out_trade_no' => $orderSn,
                'biz_type' => 'order',
                'event' => 'aftersale_audit_refund',
                'pay_status' => '',
                'errmsg' => mb_substr('售后理赔#' . $id . '：' . $msg, 0, 480, 'UTF-8'),
                'raw' => (string)json_encode(['after_sale_id' => $id, 'order_id' => (int)$row['order_id'], 'msg' => $msg], JSON_UNESCAPED_UNICODE),
                'request_ip' => '',
                'escalate' => true,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[msd:aftersale] refund alert skip id=' . $id . ' err=' . $e->getMessage());
        }
    }

    /**
     * 退款重试（平台后台；仅「已同意 + 退款失败」的售后单）
     */
    public function retryRefund(int $id, int $adminId): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('理赔单不存在');
        if ((int)$row['status'] !== self::ST_AGREE) throw new ValidateException('仅已同意的售后单可重试退款');
        $refundStatus = (int)($row['refund_status'] ?? self::REFUND_NONE);
        if ($refundStatus === self::REFUND_DONE) throw new ValidateException('该售后单已退款，无需重试');
        if ($refundStatus === self::REFUND_PROCESSING) {
            // 已有退款单：若本地退款单已失败/已退款则先同步，否则提示等待通知
            $refund = Db::name('store_refund_order')->where('refund_order_id', (int)($row['refund_order_id'] ?? 0))->find();
            if ($refund && (int)$refund['status'] === B2bRefundService::REFUND_STATUS_SUCCESS) {
                Db::name(self::TABLE)->where('id', $id)->update([
                    'refund_status' => self::REFUND_DONE,
                    'refund_time' => date('Y-m-d H:i:s'),
                ]);
                throw new ValidateException('该售后单退款已完成（已同步）');
            }
            if (!$refund || (int)$refund['status'] !== -1) {
                throw new ValidateException('退款处理中，请等待微信退款通知，勿重复重试');
            }
            // 退款单已失败：允许重试
        }
        if ($refundStatus === self::REFUND_NONE) {
            throw new ValidateException('该售后单为非微信渠道/待人工退款，请按线下退款流程处理');
        }
        $approved = (float)$row['approved_amount'];
        if ($approved <= 0) throw new ValidateException('核定金额异常，无法退款');
        $res = $this->executeRefund($id, $row, $approved, $adminId, 2);
        $detail = $this->detail($id);
        $detail['refund_result'] = ['ok' => (bool)($res['ok'] ?? false), 'msg' => (string)($res['msg'] ?? '')];
        return $detail;
    }

    /** 买家撤销（仅待审核） */
    public function cancel(int $uid, int $id): void
    {
        $row = Db::name(self::TABLE)->where('id', $id)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('理赔单不存在');
        if ((int)$row['status'] !== self::ST_WAIT) throw new ValidateException('该理赔单已处理，不可撤销');
        Db::name(self::TABLE)->where('id', $id)->update(['status' => self::ST_CANCEL, 'audit_time' => time()]);
    }

    /** 单条（含买家/商家共用字段裁剪） */
    public function detail(int $id): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('理赔单不存在');
        $rows = $this->decorate([$row], true);
        return $rows[0];
    }

    /** 状态计数（商家） */
    private function statusSummary(int $merId): array
    {
        $rows = Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0)
            ->field('status,COUNT(*) c')->group('status')->select()->toArray();
        $map = [self::ST_WAIT => 0, self::ST_AGREE => 0, self::ST_REFUSE => 0, self::ST_CANCEL => 0];
        foreach ($rows as $r) $map[(int)$r['status']] = (int)$r['c'];
        return [
            'wait' => $map[self::ST_WAIT],
            'agree' => $map[self::ST_AGREE],
            'refuse' => $map[self::ST_REFUSE],
            'cancel' => $map[self::ST_CANCEL],
            'total' => array_sum($map),
        ];
    }

    /** 装饰：状态文案 + 图片解析 + 订单摘要 + 退款执行状态 */
    private function decorate(array $list, bool $forBuyer): array
    {
        if (!$list) return [];
        $orderIds = array_values(array_unique(array_map(function ($r) { return (int)$r['order_id']; }, $list)));
        $orders = Db::name('store_order')->whereIn('order_id', $orderIds)
            ->field('order_id,order_sn,total_num,pay_price,real_name,user_phone,pay_type,status,paid')
            ->select()->toArray();
        $map = [];
        foreach ($orders as $o) $map[(int)$o['order_id']] = $o;
        $text = [1 => '待商家审核', 2 => '已同意', 3 => '已拒绝', 4 => '已撤销'];
        foreach ($list as &$r) {
            $r['type_text'] = [1 => '货损', 2 => '少件', 3 => '其他'][(int)$r['type']] ?? '其他';
            $r['status_text'] = $text[(int)$r['status']] ?? '未知';
            $r['images'] = json_decode((string)$r['images'], true) ?: [];
            $r['create_time_text'] = $r['create_time'] ? date('Y-m-d H:i', (int)$r['create_time']) : '';
            $r['audit_time_text'] = $r['audit_time'] ? date('Y-m-d H:i', (int)$r['audit_time']) : '';
            $r['refund_status'] = (int)($r['refund_status'] ?? self::REFUND_NONE);
            $r['refund_status_text'] = self::REFUND_STATUS_TEXT[$r['refund_status']] ?? '待退款';
            $r['refund_order_sn'] = (string)($r['refund_order_sn'] ?? '');
            $r['refund_fail_reason'] = (string)($r['refund_fail_reason'] ?? '');
            $r['refund_time_text'] = !empty($r['refund_time']) ? (string)$r['refund_time'] : '';
            // 已同意 + 退款失败 → 可重试；已同意 + 未发起/占位 → 需人工处理（不可自动重试）
            $r['can_retry'] = ((int)$r['status'] === self::ST_AGREE && (int)$r['refund_status'] === self::REFUND_FAIL);
            $o = $map[(int)$r['order_id']] ?? [];
            $r['order_sn'] = $o['order_sn'] ?? '';
            $r['order_num'] = (int)($o['total_num'] ?? 0);
            $r['order_pay_price'] = $o['pay_price'] ?? '0.00';
            $r['order_pay_type'] = (int)($o['pay_type'] ?? 0);
            $r['order_status'] = (int)($o['status'] ?? 0);
            if ($forBuyer) {
                unset($r['mer_id'], $r['uid'], $r['is_del']);
            } else {
                $r['buyer_name'] = $o['real_name'] ?? '';
                $r['buyer_phone'] = $o['user_phone'] ?? '';
                unset($r['uid'], $r['is_del']);
            }
        }
        unset($r);
        return $list;
    }
}
