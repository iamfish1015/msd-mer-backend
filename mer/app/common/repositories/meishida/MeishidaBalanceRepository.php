<?php
// +----------------------------------------------------------------------
// | 每食达二开：预存 A 线 · 余额与充值业务编排
// | 覆盖：A-P0-03 充值套餐（C 端下发）/ A-P0-04 充值下单 / A-P0-05 余额支付辅助 /
// |       A-P0-06 余额台账与流水 / A-P0-07 三层限额与免审·大额审核标记
// | 依据：41-预存费用方案-20261212.md §2.2 / §2.4 / §2.5 / §2.7.2（Q2 口径锁定）
// | 不变量：INV-1 三写（now_money + eb_user_bill + eb_meishida_balance_log 同事务）
// |         INV-2 可退 = min(余额, Σ未消费充值实付)，赠送不可退
// |         Q2：单笔 200,000 / 单日累计 500,000 / 累计余额 500,000（含赠送）
// |             ≤10,000 免审 / ≥50,000 转人工审核（全部后台可配）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\model\user\User;
use app\common\model\user\UserRecharge;
use app\common\repositories\user\UserRechargeRepository;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class MeishidaBalanceRepository
{
    /** 充值支付方式白名单（小程序只允许 routine/weixin；h5 为兼容旧入口保留） */
    const PAY_TYPES = ['routine', 'weixin', 'h5', 'weixinQr'];

    /** 未支付充值单复用 TTL 上限（分钟）；实际值取配置 recharge.order_expire_minutes */
    const PENDING_TTL_MINUTES = 15;

    /** 在途未支付单计入单日限额的观察窗（秒）：超过该窗口未支付视为废弃单，释放额度 */
    const PENDING_QUOTA_WINDOW = 900;

    public function finance(): MeishidaFinanceConfigRepository
    {
        return app()->make(MeishidaFinanceConfigRepository::class);
    }

    public function packagesRepo(): RechargePackageRepository
    {
        return app()->make(RechargePackageRepository::class);
    }

    public function ledger(): BalanceLogRepository
    {
        return app()->make(BalanceLogRepository::class);
    }

    /**
     * 功能开关（原生 eb_system_config_value；不在财务配置表里重复维护）
     * @return array{recharge_switch:int,balance_func_status:int,yue_pay_status:int,min_recharge:string}
     */
    public function switches(): array
    {
        $config = systemConfig(['recharge_switch', 'balance_func_status', 'yue_pay_status', 'store_user_min_recharge']);
        return [
            'recharge_switch' => (int)($config['recharge_switch'] ?? 0),
            'balance_func_status' => (int)($config['balance_func_status'] ?? 0),
            'yue_pay_status' => (int)($config['yue_pay_status'] ?? 0),
            'min_recharge' => $this->money($config['store_user_min_recharge'] ?? '0'),
        ];
    }

    /** 限额快照 + 用户维度已用/剩余（A-P0-07） */
    public function limitView(int $uid): array
    {
        $limits = $this->finance()->limits();
        $available = $this->money($this->balanceOf($uid));
        $dailyUsed = $this->todayRechargeTotal($uid);
        return [
            'single_limit' => $limits['single_limit'],
            'daily_limit' => $limits['daily_limit'],
            'daily_used' => $dailyUsed,
            'daily_remain' => $this->maxZero(bcsub($limits['daily_limit'], $dailyUsed, 2)),
            'total_limit' => $limits['total_limit'],
            'used' => $available,
            'remain' => $this->maxZero(bcsub($limits['total_limit'], $available, 2)),
            'free_audit_limit' => $limits['free_audit_limit'],
            'manual_audit_limit' => $limits['manual_audit_limit'],
            'audit_hold' => $limits['audit_hold'] ? 1 : 0,
        ];
    }

    /**
     * A-API-01 余额总览
     * @param int $uid
     * @return array
     */
    public function info(int $uid): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $user = Db::name('user')->where('uid', $uid)->field('uid,now_money')->find();
        if (!$user) throw new ValidateException('用户不存在');

        $available = $this->money($user['now_money']);
        $totalRecharge = $this->sumRecharge($uid, 'price');
        $totalGift = $this->sumRecharge($uid, 'give_price');
        $refundedPaid = $this->ledger()->sumAmount($uid, [7], 0);
        $totalConsume = $this->ledger()->sumAmount($uid, [3], 0);

        // INV-2：消费按「先实付、后赠送」消耗 → 未消耗赠送 = 总赠送 - 超出实付的消费额
        $consumedFromPaid = bccomp($totalConsume, $totalRecharge, 2) === 1 ? $totalRecharge : $totalConsume;
        $consumedFromGift = $this->maxZero(bcsub($totalConsume, $totalRecharge, 2));
        $giftUnconsumed = $this->maxZero(bcsub($totalGift, $consumedFromGift, 2));
        // 未消费充值实付 = 累计实付 - 已退实付 - 已消费实付
        $paidNotConsumed = $this->maxZero(bcsub(bcsub($totalRecharge, $refundedPaid, 2), $consumedFromPaid, 2));
        $refundable = $this->maxZero(bcsub($available, $giftUnconsumed, 2));
        if (bccomp($refundable, $paidNotConsumed, 2) === 1) $refundable = $paidNotConsumed;

        $switches = $this->switches();
        return [
            'available' => $available,
            'total_recharge' => $totalRecharge,
            'total_gift' => $totalGift,
            'total_consume' => $totalConsume,
            'refundable' => $refundable,
            'in_transit' => '0.00', // 在途退款：P1 退款单（A-T06）落地后接入，P0 恒 0
            'limit' => $this->limitView($uid),
            'switch' => $switches,
            'ledger_ready' => $this->ledger()->tableExists() ? 1 : 0,
        ];
    }

    /**
     * A-API-02 套餐列表（含限额提示；下架/未生效不下发）
     */
    public function packages(int $uid): array
    {
        $switches = $this->switches();
        $list = [];
        if ($switches['recharge_switch'] === 1 && $switches['balance_func_status'] === 1) {
            $list = $this->packagesRepo()->publicList();
        }
        return [
            'list' => $list,
            'limit' => $this->limitView($uid),
            'switch' => $switches,
        ];
    }

    /**
     * A-API-03 创建充值单（包装原生 eb_user_recharge）
     * 幂等：同用户 dedup_seconds 内同金额未支付单复用；限额在事务内锁用户行后校验。
     *
     * @param int $uid
     * @param array $input package_id? / price? / pay_type? / return_url?
     * @return array 充值单 + 支付参数
     */
    public function createRechargeOrder(int $uid, array $input): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $switches = $this->switches();
        if ($switches['recharge_switch'] !== 1 || $switches['balance_func_status'] !== 1) {
            throw new ValidateException('余额充值功能已关闭');
        }
        // 2026-12-29：B2b 启用期间关闭在线充值 —— 旧 v3 JSAPI 会被微信 banned，B2b 充值入账/退款链路暂未打通
        try {
            /** @var \app\common\services\pay\B2bPayService $b2bChk */
            $b2bChk = app()->make(\app\common\services\pay\B2bPayService::class);
            if ($b2bChk->isEnabled()) {
                throw new ValidateException('余额充值暂未开放在线支付，请联系平台客服');
            }
        } catch (ValidateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('[预存A线] 充值通道探测失败: ' . $e->getMessage());
            throw new ValidateException('余额充值暂不可用，请稍后重试或联系客服');
        }
        $payType = trim((string)($input['pay_type'] ?? 'routine'));
        if (!in_array($payType, self::PAY_TYPES, true)) throw new ValidateException('请选择正确的支付方式');
        $packageId = (int)($input['package_id'] ?? 0);
        $limits = $this->finance()->limits();

        // ① 金额/赠送：套餐优先，其次自定义金额（自定义无赠送）
        if ($packageId > 0) {
            $package = $this->packagesRepo()->getActive($packageId);
            $this->packagesRepo()->assertPurchaseLimit($uid, $package);
            $price = $this->money($package['price']);
            $givePrice = $this->money($package['give_price']);
            $packageSnapshot = $this->packagesRepo()->snapshot($package);
        } else {
            $price = $this->money($input['price'] ?? '');
            $givePrice = '0.00';
            $packageSnapshot = '';
            if (bccomp($price, '0.01', 2) === -1) throw new ValidateException('请输入正确的充值金额');
            if (bccomp($price, $switches['min_recharge'], 2) === -1 && bccomp($switches['min_recharge'], '0.00', 2) === 1) {
                throw new ValidateException('最低充值' . $switches['min_recharge'] . '元');
            }
        }

        // ② 频控（充值 5 次/分，A-P1-08 先行校验；配置可调）
        $rateLimit = $limits['rate_limit_per_min'];
        if ($rateLimit > 0) {
            $recentCount = (int)Db::name('user_recharge')->where('uid', $uid)
                ->where('create_time', '>=', date('Y-m-d H:i:s', time() - 60))->count();
            if ($recentCount >= $rateLimit) throw new ValidateException('操作过于频繁，请稍后再试');
        }

        // ③ 60s 同金额去重：复用未支付单，避免重复点击建多单（微信侧同一 order_sn 只允许一笔支付）
        $reused = null;
        if ($limits['dedup_seconds'] > 0) {
            $reused = Db::name('user_recharge')
                ->where('uid', $uid)->where('paid', 0)->where('status', '<>', -1)
                ->where('price', $price)->where('give_price', $givePrice)
                ->where('create_time', '>=', date('Y-m-d H:i:s', time() - $limits['dedup_seconds']))
                ->order('recharge_id DESC')->find();
        }

        if ($reused) {
            $rechargeId = (int)$reused['recharge_id'];
            $orderSn = (string)$reused['order_id'];
            $auditStatus = (int)($reused['audit_status'] ?? 0);
            $deduped = true;
        } else {
            $created = null;
            Db::transaction(function () use ($uid, $price, $givePrice, $payType, $packageId, $packageSnapshot, $limits, &$created) {
                // 锁用户行：累计余额校验必须基于最新余额（A-P0-07 验收②）
                $lockedUser = Db::name('user')->where('uid', $uid)->lock(true)->find();
                if (!$lockedUser) throw new ValidateException('用户不存在');
                $check = $this->assertRechargeLimit($uid, $price, $givePrice, $limits, $lockedUser);
                /** @var \app\common\model\user\UserRecharge $recharge */
                $recharge = app()->make(UserRechargeRepository::class)->create($uid, (float)$price, (float)$givePrice, $payType);
                $snapshot = [
                    'package_id' => $packageId,
                    'package_snapshot' => $packageSnapshot,
                    'audit_status' => $check['audit_status'],
                    'limit_snapshot' => json_encode([
                        'single_limit' => $limits['single_limit'],
                        'daily_limit' => $limits['daily_limit'],
                        'daily_used' => $check['daily_used'],
                        'total_limit' => $limits['total_limit'],
                        'balance_before' => $check['balance_before'],
                        'manual_audit_limit' => $limits['manual_audit_limit'],
                        'audit_hold' => $limits['audit_hold'] ? 1 : 0,
                        'snapshot_time' => date('Y-m-d H:i:s'),
                    ], JSON_UNESCAPED_UNICODE),
                    'pay_channel' => $payType,
                    'remark' => $check['audit_status'] === 1 ? '大额充值待财务审核' : '',
                ];
                try {
                    Db::name('user_recharge')->where('recharge_id', $recharge['recharge_id'])->update($snapshot);
                } catch (\Throwable $e) {
                    // 两阶段上线兼容：加列 DDL 未执行时不阻断下单（快照缺失，回调仍按免审入账）
                    Log::warning('[预存A线] 充值单快照写入失败（user_recharge 加列 DDL 未执行？）：' . $e->getMessage());
                }
                $created = $recharge;
            });
            $rechargeId = (int)$created['recharge_id'];
            $orderSn = (string)$created['order_id'];
            $auditStatus = bccomp(bcadd($price, $givePrice, 2), $limits['manual_audit_limit'], 2) >= 0 ? 1 : 0;
            $deduped = false;
        }

        // ④ 生成支付参数（★ B2b 切换点：见 buildPayParams）
        $recharge = UserRecharge::getDB()->where('recharge_id', $rechargeId)->find();
        if (!$recharge) throw new ValidateException('充值单创建失败');
        $pay = $this->buildPayParams($uid, $recharge, $payType);
        $expireMinutes = $limits['order_expire_minutes'];

        $data = [
            'recharge_sn' => $orderSn,
            'recharge_id' => $rechargeId,
            'price' => $price,
            'give_price' => $givePrice,
            'total_price' => bcadd($price, $givePrice, 2),
            'audit_status' => $auditStatus,
            'audit_required' => $auditStatus === 1 ? 1 : 0,
            'pay_channel' => $payType,
            'deduped' => $deduped ? 1 : 0,
            'expire_at' => date('Y-m-d H:i:s', strtotime((string)$recharge['create_time']) + $expireMinutes * 60),
            'pay_params' => $pay,
        ];
        // 旧 JSAPI 参数平铺（b2b-pay.js 归一化需要；B2b 改造后由 buildPayParams 返回 b2b 结构）
        if (isset($pay['config'])) $data['config'] = $pay['config'];
        if (!empty($pay['signData'])) {
            $data['mode'] = $pay['mode'] ?? 'retail_pay_goods';
            $data['signData'] = $pay['signData'];
            $data['paySig'] = $pay['paySig'] ?? '';
            $data['signature'] = $pay['signature'] ?? '';
            $data['pay_channel'] = 'b2b';
        }
        return $data;
    }

    /**
     * A-API-04 充值单状态/结果轮询（只能查本人单）
     */
    public function rechargeResult(int $uid, string $orderSn): array
    {
        $orderSn = trim($orderSn);
        if ($orderSn === '') throw new ValidateException('充值单号不能为空');
        $row = Db::name('user_recharge')->where('order_id', $orderSn)->where('uid', $uid)->find();
        if (!$row) throw new ValidateException('充值单不存在');
        $balance = $this->balanceOf($uid);
        $auditStatus = (int)($row['audit_status'] ?? 0);
        $expireMinutes = $this->finance()->getInt('recharge.order_expire_minutes', self::PENDING_TTL_MINUTES);
        return [
            'recharge_sn' => (string)$row['order_id'],
            'recharge_id' => (int)$row['recharge_id'],
            'price' => $this->money($row['price']),
            'give_price' => $this->money($row['give_price']),
            'total_price' => bcadd($this->money($row['price']), $this->money($row['give_price']), 2),
            'paid' => (int)$row['paid'],
            'status' => $row['status'] === null ? 0 : (int)$row['status'],
            'audit_status' => $auditStatus,
            'audit_required' => $auditStatus === 1 ? 1 : 0,
            'refund_status' => (int)($row['refund_status'] ?? 0),
            'refund_price' => $this->money($row['refund_price'] ?? '0'),
            'pay_channel' => (string)($row['pay_channel'] ?? $row['recharge_type']),
            'pay_time' => (string)($row['pay_time'] ?? ''),
            'create_time' => (string)$row['create_time'],
            'expire_at' => date('Y-m-d H:i:s', strtotime((string)$row['create_time']) + $expireMinutes * 60),
            'balance' => $balance,
            'arrived' => (int)$row['paid'] === 1 && $auditStatus !== 1 ? 1 : 0,
        ];
    }

    /**
     * A-P0-07 三层限额校验（在创建充值单的事务内、用户行锁之后调用）
     *
     * @param int $uid
     * @param string $price 充值实付
     * @param string $givePrice 赠送
     * @param array $limits finance()->limits()
     * @param array|null $lockedUser 锁定后的用户行（不传则查库）
     * @return array{daily_used:string,balance_before:string,audit_status:int}
     */
    public function assertRechargeLimit(int $uid, string $price, string $givePrice, array $limits, ?array $lockedUser = null): array
    {
        $price = $this->money($price);
        $givePrice = $this->money($givePrice);
        $total = bcadd($price, $givePrice, 2);
        if (bccomp($total, '0.01', 2) === -1) throw new ValidateException('充值金额必须大于 0');
        if (bccomp($price, $limits['single_limit'], 2) === 1) {
            throw new ValidateException('单笔充值上限 ' . $limits['single_limit'] . ' 元，本次 ' . $price
                . ' 元已超限；请拆分下单或联系平台客服');
        }
        // 单日累计（已付 + 15 分钟内在途未付）
        $dailyUsed = $this->todayRechargeTotal($uid);
        $afterDaily = bcadd($dailyUsed, $total, 2);
        if (bccomp($afterDaily, $limits['daily_limit'], 2) === 1) {
            $remain = $this->maxZero(bcsub($limits['daily_limit'], $dailyUsed, 2));
            throw new ValidateException('今日累计充值已用 ' . $dailyUsed . ' 元 / 上限 ' . $limits['daily_limit']
                . ' 元，本次 ' . $total . ' 元将超限，剩余可充 ' . $remain . ' 元；如需大额充值请联系平台客服');
        }
        // 单客户累计余额（含赠送；基于锁内最新余额）
        if ($lockedUser === null) {
            $lockedUser = Db::name('user')->where('uid', $uid)->find();
            if (!$lockedUser) throw new ValidateException('用户不存在');
        }
        $balanceBefore = $this->money($lockedUser['now_money']);
        $afterBalance = bcadd($balanceBefore, $total, 2);
        if (bccomp($afterBalance, $limits['total_limit'], 2) === 1) {
            $remain = $this->maxZero(bcsub($limits['total_limit'], $balanceBefore, 2));
            throw new ValidateException('充值后余额将达 ' . $afterBalance . ' 元，超过单客户累计余额上限 '
                . $limits['total_limit'] . ' 元（含赠送）；当前余额 ' . $balanceBefore . ' 元，剩余可充 ' . $remain
                . ' 元，如有疑问请联系平台客服');
        }
        // 免审 / 大额转人工：≥manual_audit_limit 置待审核标记
        $auditStatus = bccomp($total, $limits['manual_audit_limit'], 2) >= 0 ? 1 : 0;
        return [
            'daily_used' => $dailyUsed,
            'balance_before' => $balanceBefore,
            'audit_status' => $auditStatus,
        ];
    }

    /**
     * 今日累计充值额（已付按支付时间、在途按创建时间；废弃单过 15 分钟观察窗后释放额度）
     */
    public function todayRechargeTotal(int $uid): string
    {
        $today = date('Y-m-d 00:00:00');
        $fresh = date('Y-m-d H:i:s', time() - self::PENDING_QUOTA_WINDOW);
        $paidPrice = Db::name('user_recharge')->where('uid', $uid)->where('paid', 1)
            ->where('pay_time', '>=', $today)->sum('price');
        $paidGive = Db::name('user_recharge')->where('uid', $uid)->where('paid', 1)
            ->where('pay_time', '>=', $today)->sum('give_price');
        $pendingPrice = Db::name('user_recharge')->where('uid', $uid)->where('paid', 0)
            ->where('status', '<>', -1)->where('create_time', '>=', $today)->where('create_time', '>=', $fresh)
            ->sum('price');
        $pendingGive = Db::name('user_recharge')->where('uid', $uid)->where('paid', 0)
            ->where('status', '<>', -1)->where('create_time', '>=', $today)->where('create_time', '>=', $fresh)
            ->sum('give_price');
        $total = bcadd($this->money($paidPrice ?? 0), $this->money($paidGive ?? 0), 2);
        $total = bcadd($total, $this->money($pendingPrice ?? 0), 2);
        return bcadd($total, $this->money($pendingGive ?? 0), 2);
    }

    /**
     * A-API-05 余额流水列表 / A-API-06 详情
     */
    public function logList(int $uid, array $filters, int $page, int $limit): array
    {
        return $this->ledger()->listForUser($uid, $filters, $page, $limit);
    }

    public function logDetail(int $uid, int $logId): array
    {
        return $this->ledger()->detailForUser($uid, $logId);
    }

    /**
     * A-API-16 余额规则/协议（充值前展示；口径与 41 号文一致）
     */
    public function agreement(): array
    {
        $limits = $this->finance()->limits();
        $switches = $this->switches();
        return [
            'version' => '2026-12-12',
            'title' => '每食达预存货款（余额）服务规则',
            'rules' => [
                '充值入账：微信支付成功后自动到账；余额 = 充值实付 + 套餐赠送金额。',
                '充值不开票：充值属于预收款，不确认收入、不开具发票；消费完成后按实际消费金额开票。',
                '消费抵扣：下单时可使用余额支付；余额不足时可改用微信支付补足（不支持余额+微信混合支付）。',
                '赠送额：套餐赠送额不可退、不可开票、不可提现；消费时按「先实付、后赠送」顺序抵扣。',
                '退款：未消费部分可申请原路或对公退款，赠送部分不退；退款需平台审核。',
                '上限：单笔充值上限 ' . $limits['single_limit'] . ' 元；单日累计上限 ' . $limits['daily_limit']
                    . ' 元；单客户累计余额上限 ' . $limits['total_limit'] . ' 元（含赠送）。',
                '限额调整：平台可按风控需要调整限额，调整仅对新增充值生效，不影响已入账余额。',
            ],
            'limit' => [
                'single_limit' => $limits['single_limit'],
                'daily_limit' => $limits['daily_limit'],
                'total_limit' => $limits['total_limit'],
                'free_audit_limit' => $limits['free_audit_limit'],
                'manual_audit_limit' => $limits['manual_audit_limit'],
            ],
            'switch' => $switches,
            'notice' => '如遇充值未到账，请保留支付凭证并联系平台客服处理。',
        ];
    }

    /**
     * ★ B2b 支付切换点（唯一）
     * 现状：复用现有微信 v3 JSAPI 通道（UserRechargePayFactory → PayServices）。
     * B2b 改造完成后：把下面一行替换为 B2b 统一下单服务（返回 mode/signData/paySig/signature），
     * 上层 createRechargeOrder 已自动平铺 B2b 字段、小程序 b2b-pay.js 已按渠道自动切换，无需再改前端。
     *
     * @param int $uid
     * @param UserRecharge $recharge
     * @param string $payType
     * @return array
     */
    protected function buildPayParams(int $uid, UserRecharge $recharge, string $payType): array
    {
        $user = User::getDB()->where('uid', $uid)->find();
        if (!$user) throw new ValidateException('用户不存在');
        try {
            // ↓↓↓ B2b 切换点：这一行改为 B2bPayService::prepay(...)（或按 /api/meishida/pay/channel 分支）↓↓↓
            return app()->make(UserRechargeRepository::class)->pay($payType, $user, $recharge);
            // ↑↑↑ B2b 切换点 ↑↑↑
        } catch (ValidateException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('[预存A线] 充值下单支付参数生成失败：' . $e->getMessage());
            throw new ValidateException('支付发起失败，请稍后重试或联系客服');
        }
    }

    /** 用户当前余额（2 位小数字符串） */
    public function balanceOf(int $uid): string
    {
        $nowMoney = Db::name('user')->where('uid', $uid)->value('now_money');
        return $this->money($nowMoney ?? 0);
    }

    private function sumRecharge(int $uid, string $field): string
    {
        $sum = Db::name('user_recharge')->where('uid', $uid)->where('paid', 1)->sum($field);
        return $this->money($sum ?? 0);
    }

    private function money($value): string
    {
        if ($value === '' || $value === null || !is_numeric($value)) return '0.00';
        return bcadd((string)$value, '0.00', 2);
    }

    private function maxZero(string $value): string
    {
        return bccomp($value, '0.00', 2) === -1 ? '0.00' : bcadd($value, '0.00', 2);
    }
}
