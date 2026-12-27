<?php
// +----------------------------------------------------------------------
// | 每食达二开：M3 提现申请/审核/线下打款（D-628）
// | 口径（2026-12-12 提审驳回整改版）：不设提现门槛，账户内已结算佣金可全额提现；7×24 随时提交、不限次数；
// | 手续费 1%（从提现金额扣除，实际到账=申请金额×99%）；收款方式微信零钱；
// | 审核通过后 24 小时内人工打款到账（最长 1 个工作日）。不宣称自动到账。
// | 并发（2026-12-12 P0-1）：apply() 改为「事务 + eb_user 行锁（FOR UPDATE）+ 锁内余额校验 + 短窗幂等」，
// | 冻结口径维持「申请即占用（软冻结）」：不搬动资金行，待审/待打款/已打款三态金额从可提现余额扣减。
// | 钱包类型（2026-12-12 商户销售员体系）：source 保留兼容 reward/profit，新增 staff=商户销售员提成；
// | wallet_type 区分资金池：reward->reward / profit->profit / staff->merchant_staff
// | （独立钱包 eb_meishida_staff_wallet，复用同一套申请/审核/1% 手续费/线下打款流程）。
// | 2026-12-27 Task 5：source=profit 提现改为强制使用已保存的角色收款账户（eb_meishida_role_payout_account），
// |   未保存 → 「请先设置收款账户」；account_type/account_info 只取自已保存账户（account_info 仅落掩码 + 开户行）；
// |   reward / staff 两个来源逻辑不变。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\repositories\wechat\WechatUserRepository;
use crmeb\services\wechat\Payment;
use think\exception\ValidateException;
use think\facade\Db;

class MeishidaWithdrawRepository
{
    const TABLE = 'meishida_withdraw';
    const REWARD = 'meishida_reward';

    const STATUS_WAIT = 0;
    const STATUS_APPROVED = 1;
    const STATUS_PAID = 2;
    const STATUS_REJECTED = 3;
    const STATUS_CANCELED = 4;

    const ACCOUNT_TYPES = ['wechat', 'bank', 'alipay'];

    const SOURCE_REWARD = 'reward';
    const SOURCE_PROFIT = 'profit';
    const SOURCE_STAFF = 'staff';
    const SOURCES = [self::SOURCE_REWARD, self::SOURCE_PROFIT, self::SOURCE_STAFF];

    /** 资金来源 -> 钱包类型（withdraw.wallet_type；历史行 reward/profit） */
    const WALLET_TYPES = [
        self::SOURCE_REWARD => 'reward',
        self::SOURCE_PROFIT => 'profit',
        self::SOURCE_STAFF => 'merchant_staff',
    ];

    /** P0-1 幂等窗（秒）：窗口内同来源、同金额的待审申请视为重复提交，直接拒绝 */
    const DUPLICATE_WINDOW = 60;

    const PAY_CHANNEL_WECHAT = 'wechat';
    const PAY_CHANNEL_MANUAL = 'manual';

    const PAY_STATE_FAIL = 'FAIL';
    const PAY_STATE_SUCCESS = 'SUCCESS';
    const PAY_STATE_CANCELLED = 'CANCELLED';
    const PAY_STATE_PROCESSING = ['INIT', 'ACCEPTED', 'PROCESSING', 'WAIT_USER_CONFIRM', 'TRANSFERING'];

    /**
     * 余额（按来源拆分）：
     *   reward = 推广奖励池可用；profit = 角色分润累计入账；
     *   可提现 = 来源可用 − 该来源已占用（待审/待打款/已打款）。
     */
    public function balance(int $uid): array
    {
        $rewardAvailable = (float)Db::name(self::REWARD)->where('uid', $uid)->where('status', 1)->sum('amount');
        $pending = (float)Db::name(self::REWARD)->where('uid', $uid)->where('status', 0)->sum('amount');
        $frozen = (float)Db::name(self::REWARD)->where('uid', $uid)->where('status', 2)->sum('amount');
        $profitAvailable = (float)Db::name('meishida_role_income')->where('uid', $uid)->sum('income_amount');

        $usedReward = (float)Db::name(self::TABLE)->where('uid', $uid)
            ->where('source', self::SOURCE_REWARD)
            ->whereIn('status', [self::STATUS_WAIT, self::STATUS_APPROVED, self::STATUS_PAID])->sum('amount');
        $usedProfit = (float)Db::name(self::TABLE)->where('uid', $uid)
            ->where('source', self::SOURCE_PROFIT)
            ->whereIn('status', [self::STATUS_WAIT, self::STATUS_APPROVED, self::STATUS_PAID])->sum('amount');

        $withdrawableReward = round(max(0, $rewardAvailable - $usedReward), 2);
        $withdrawableProfit = round(max(0, $profitAvailable - $usedProfit), 2);

        // 商户销售员提成：独立钱包，可提现 = 钱包可用 − 未结提成提现单（口径与上面两类一致）
        // 部署顺序容错：wallet 表未迁移时按 0 处理，不影响 reward/profit 既有余额
        try {
            $staffBalance = app()->make(StaffWalletRepository::class)->balance($uid);
        } catch (\Throwable $e) {
            $staffBalance = ['available' => 0, 'withdrawable' => 0, 'used' => 0];
        }
        $staffAvailable = round((float)($staffBalance['available'] ?? 0), 2);
        $staffWithdrawable = round((float)($staffBalance['withdrawable'] ?? 0), 2);
        $usedStaff = round((float)($staffBalance['used'] ?? 0), 2);

        return [
            'available' => round($rewardAvailable, 2),
            'pending' => round($pending, 2),
            'frozen' => round($frozen, 2),
            'used' => round($usedReward + $usedProfit + $usedStaff, 2),
            'withdrawable' => round($withdrawableReward + $withdrawableProfit + $staffWithdrawable, 2),
            'reward_available' => round($rewardAvailable, 2),
            'reward_withdrawable' => $withdrawableReward,
            'profit_available' => round($profitAvailable, 2),
            'profit_withdrawable' => $withdrawableProfit,
            'staff_available' => $staffAvailable,
            'staff_withdrawable' => $staffWithdrawable,
        ];
    }

    public function apply(int $uid, float $amount, string $accountType, string $accountInfo, string $remark = '', string $source = self::SOURCE_REWARD): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $source = trim($source);
        if (!in_array($source, self::SOURCES, true)) throw new ValidateException('资金来源无效');
        // 钱包类型：reward/profit 兼容历史；staff=商户销售员独立提成钱包（merchant_staff）
        $walletType = self::WALLET_TYPES[$source] ?? self::WALLET_TYPES[self::SOURCE_PROFIT];
        $staffMerId = 0;
        if ($source === self::SOURCE_STAFF) {
            $staffRepo = app()->make(StaffCommissionRepository::class);
            $staffMerId = $staffRepo->staffMerId($uid);
            // 离职后不再产生新提成，但钱包里的历史已生效提成仍可提取（设计 §2.9 离职口径）
            if ($staffMerId <= 0) $staffMerId = app()->make(StaffWalletRepository::class)->merIdOf($uid);
            if ($staffMerId <= 0) throw new ValidateException('您不是品牌销售员，无法申请提成提现');
        }
        $amount = round($amount, 2);
        $cfg = app()->make(MeishidaCommissionConfigRepository::class);
        $min = $cfg->getFloat('withdraw.min_amount', 0);
        if ($amount <= 0) throw new ValidateException('提现金额须大于 0');
        // 2026-12-12 提审驳回整改：不设提现门槛（min=0 时不校验下限，账户内已结算佣金可全额提现）
        if ($min > 0 && $amount < $min) throw new ValidateException('单笔最低提现 ¥' . number_format($min, 2));
        $max = $cfg->getFloat('withdraw.max_amount', 0);
        if ($max > 0 && $amount > $max) {
            throw new ValidateException('单笔最高提现 ¥' . number_format($max, 2));
        }
        $accountType = trim($accountType);
        $accountInfo = trim($accountInfo);
        if ($source === self::SOURCE_PROFIT) {
            // Task 5（2026-12-27 评审 Important 1）：分润收益提现只能打款到已保存的角色收款账户
            // （eb_meishida_role_payout_account）。未保存 → 拒绝「请先设置收款账户」；
            // 已保存 → 收款方式/收款信息只取自已保存账户（account_info 只落掩码 + 开户行，绝不落完整账号），
            // 不信任前端传来的 account_type / account_info。
            $payout = $this->profitPayoutAccount($uid);
            $accountType = $payout['account_type'];
            $accountInfo = $payout['account_info'];
        }
        if (!in_array($accountType, self::ACCOUNT_TYPES, true)) throw new ValidateException('收款方式无效');
        if ($accountType === 'wechat') {
            if ($this->routineOpenid($uid) === '') {
                throw new ValidateException('请先用微信登录小程序后再申请提现');
            }
            $accountInfo = $accountInfo === '' ? '微信零钱' : $accountInfo;
        }
        if ($accountInfo === '' || mb_strlen($accountInfo) > 500) throw new ValidateException('请填写收款信息');

        // 手续费固定 1%（可从后台配置调整）；无税费，实际到账 = 申请金额 - 手续费。
        $feeRate = $cfg->getFloat('withdraw.fee_rate', 0.01);
        $taxRate = $cfg->getFloat('withdraw.tax_rate', 0);
        $fee = round($amount * $feeRate, 2);
        $tax = round($amount * $taxRate, 2);
        $net = round($amount - $fee - $tax, 2);
        if ($net <= 0) throw new ValidateException('扣除手续费后实际到账金额不足');

        $now = date('Y-m-d H:i:s');
        $sn = 'WD' . date('YmdHis') . random_int(1000, 9999);
        $dupSince = date('Y-m-d H:i:s', time() - self::DUPLICATE_WINDOW);

        // ---- P0-1 并发安全（2026-12-12）--------------------------------------------------
        // 冻结口径维持现状：申请即占用（软冻结）。本模块不提前搬动资金行，
        // 可提现 = 已结算可用 − 状态为「待审核/待打款/已打款」的提现单金额（见 balance()），
        // 驳回/取消后自动释放。因此下面三步必须在同一事务内、且先拿到用户资金行的行锁：
        //   ① SELECT ... FOR UPDATE 锁住 eb_user 行，把同一 uid 的提现申请串行化；
        //   ② 锁内重算 balance() 再校验（并发请求不会各自读到「未包含对方单据」的余额）；
        //   ③ 锁内写提现单。
        // 缺任一步都会退化成「先查后插」：两笔同时通过校验 → 超提。
        // 注意：行锁必须是本事务内的第一条 SQL —— RR 隔离下事务快照由第一条「一致性读」建立，
        // 锁在前，后续 balance() 才能读到并发单据已提交的金额；不要在锁之前插入普通 SELECT。
        $id = Db::transaction(function () use ($uid, $source, $walletType, $staffMerId, $amount, $accountType, $accountInfo, $remark, $fee, $tax, $net, $now, $sn, $dupSince, $cfg) {
            // ① 行锁：eb_user 是每个用户必然存在的资金锚点行；reward / profit 两个来源共用同一把锁
            $anchor = Db::name('user')->where('uid', $uid)->field('uid')->lock(true)->find();
            if (!$anchor) throw new ValidateException('用户不存在');
            // 销售员提成：同一把事务内再锁独立钱包行，串行化「提成入账 / 冲正 / 提现占用」
            if ($staffMerId > 0) {
                app()->make(StaffWalletRepository::class)->wallet($uid, $staffMerId, true, true);
            }

            // 幂等：锁内拦截「短窗口内同来源、同金额」的重复提交（双击/连点/客户端重试）
            $dup = Db::name(self::TABLE)->where('uid', $uid)->where('source', $source)
                ->where('status', self::STATUS_WAIT)->where('amount', $amount)
                ->where('create_time', '>=', $dupSince)->find();
            if ($dup) throw new ValidateException('该提现申请已提交，请勿重复提交');

            // 周次数限制（仅当配置 >0 时生效；放锁内才能与并发请求一致计数）
            $limit = $cfg->getInt('withdraw.weekly_limit', 0);
            if ($limit > 0) {
                $since = date('Y-m-d H:i:s', time() - 7 * 86400);
                $count = Db::name(self::TABLE)->where('uid', $uid)->where('status', '<>', self::STATUS_CANCELED)
                    ->where('create_time', '>=', $since)->count();
                if ($count >= $limit) throw new ValidateException('每周最多申请 ' . $limit . ' 次');
            }

            // ② 锁内重算可提现余额并校验（关键：校验必须在锁内）
            $balance = $this->balance($uid);
            if ($source === self::SOURCE_PROFIT) {
                $withdrawable = $balance['profit_withdrawable'];
                $label = '分润收益';
            } elseif ($source === self::SOURCE_STAFF) {
                $withdrawable = $balance['staff_withdrawable'];
                $label = '提成收益';
            } else {
                $withdrawable = $balance['reward_withdrawable'];
                $label = '推广奖励';
            }
            if ($amount > $withdrawable + 0.001) {
                throw new ValidateException($label . '可提现余额不足，当前 ¥' . number_format($withdrawable, 2));
            }

            // ③ 写提现单（与校验同一事务）
            return Db::name(self::TABLE)->insertGetId([
                'withdraw_sn' => $sn,
                'uid' => $uid,
                'source' => $source,
                'wallet_type' => $walletType,
                'amount' => $amount,
                'fee' => $fee,
                'tax' => $tax,
                'net_amount' => $net,
                'status' => self::STATUS_WAIT,
                'account_type' => $accountType,
                'account_info' => $accountInfo,
                'remark' => mb_substr($remark, 0, 255),
                'create_time' => $now,
                'update_time' => $now,
            ]);
        });

        return [
            'withdraw_id' => $id, 'withdraw_sn' => $sn, 'source' => $source,
            'wallet_type' => $walletType, 'amount' => $amount,
            'fee' => $fee, 'tax' => $tax, 'net_amount' => $net, 'actual_amount' => $net,
        ];
    }

    /**
     * 分润收益（source=profit）收款账户门禁（Task 5，2026-12-27）：
     * 只认已保存的角色收款账户 eb_meishida_role_payout_account（status=1，默认账户优先）。
     * 未保存 / 表不可用 / 掩码缺失 → ValidateException('请先设置收款账户')（fail-closed）。
     * 返回的 account_info 仅含掩码（+ 银行卡开户行），绝不含完整账号/密文/哈希。
     * @return array{account_id:int,account_type:string,account_info:string}
     */
    public function profitPayoutAccount(int $uid): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        try {
            $saved = Db::name('meishida_role_payout_account')->where('uid', $uid)->where('status', 1)
                ->order('is_default desc, id asc')->find();
        } catch (\Throwable $e) {
            $saved = null;
        }
        if (!$saved) throw new ValidateException('请先设置收款账户');
        $type = (string)($saved['account_type'] ?? '');
        if (!in_array($type, self::ACCOUNT_TYPES, true)) $type = 'bank';
        $masked = trim((string)($saved['account_masked'] ?? ''));
        if ($masked === '') throw new ValidateException('请先设置收款账户');
        $info = $masked;
        if ($type === 'bank') {
            $bank = trim((string)($saved['bank_name'] ?? ''));
            if ($bank !== '') $info .= ' ' . $bank;
        }
        return [
            'account_id' => (int)($saved['id'] ?? 0),
            'account_type' => $type,
            'account_info' => mb_substr($info, 0, 120),
        ];
    }

    public function cancel(int $uid, int $id): bool
    {
        $row = Db::name(self::TABLE)->where('withdraw_id', $id)->where('uid', $uid)->find();
        if (!$row) throw new ValidateException('提现申请不存在');
        if ((int)$row['status'] !== self::STATUS_WAIT) throw new ValidateException('当前状态不可取消');
        Db::name(self::TABLE)->where('withdraw_id', $id)->update([
            'status' => self::STATUS_CANCELED, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return true;
    }

    /**
     * 审核提现申请。
     * $allowProfit=false（默认，旧 /sys 后台路径）：对 source=profit 的分润提现直接拒绝
     * （fix wave 2 · E1：分润提现只能走 v6「分润提现审批」红线权限 + 审计 + 行锁路径）；
     * v6 ProfitWithdrawService 显式传 true。
     */
    public function audit(int $id, int $status, int $adminId, string $remark = '', bool $allowProfit = false): bool
    {
        if (!in_array($status, [self::STATUS_APPROVED, self::STATUS_REJECTED], true)) {
            throw new ValidateException('审核状态无效');
        }
        $row = Db::name(self::TABLE)->where('withdraw_id', $id)->find();
        if (!$row) throw new ValidateException('提现申请不存在');
        if (!$allowProfit && (string)($row['source'] ?? '') === self::SOURCE_PROFIT) {
            throw new ValidateException('分润提现请到平台「分润提现审批」处理');
        }
        if ((int)$row['status'] !== self::STATUS_WAIT) throw new ValidateException('该申请不在待审核状态');
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('withdraw_id', $id)->update([
            'status' => $status, 'admin_id' => $adminId, 'admin_remark' => mb_substr($remark, 0, 255),
            'audit_time' => $now, 'update_time' => $now,
        ]);
        // P0 通知 1.0.267：提现审核结果 → withdraw.approved / withdraw.rejected（收件人=申请人）
        try {
            $fresh = Db::name(self::TABLE)->where('withdraw_id', $id)->find() ?: $row;
            \app\common\services\meishida\NoticeDispatchService::fire($status === self::STATUS_APPROVED ? 'withdraw.approved' : 'withdraw.rejected', [
                'withdraw_id' => $id,
                'withdraw_sn' => (string)($fresh['withdraw_sn'] ?? ''),
                'uid' => (int)($fresh['uid'] ?? 0),
                'amount' => number_format((float)($fresh['amount'] ?? 0), 2, '.', ''),
                'net_amount' => number_format((float)($fresh['net_amount'] ?? 0), 2, '.', ''),
                'reason' => $remark,
                'audit_time' => $now,
                'actor_admin_id' => $adminId,
            ]);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('notify v2 withdraw audit fail id=' . $id . ': ' . $e->getMessage());
        }
        return true;
    }

    /** 登记打款；$allowProfit=false（旧 /sys 路径）拒绝 source=profit（见 audit() 注释） */
    public function pay(int $id, int $adminId, string $voucher = '', string $remark = '', bool $allowProfit = false): bool
    {
        $row = Db::name(self::TABLE)->where('withdraw_id', $id)->find();
        if (!$row) throw new ValidateException('提现申请不存在');
        if (!$allowProfit && (string)($row['source'] ?? '') === self::SOURCE_PROFIT) {
            throw new ValidateException('分润提现请到平台「分润提现审批」处理');
        }
        if ((int)$row['status'] !== self::STATUS_APPROVED) throw new ValidateException('请先审核通过再登记打款');
        if (in_array((string)($row['pay_state'] ?? ''), self::PAY_STATE_PROCESSING, true)) {
            throw new ValidateException('微信打款处理中，不能重复登记');
        }
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('withdraw_id', $id)->update([
            'status' => self::STATUS_PAID,
            'pay_channel' => self::PAY_CHANNEL_MANUAL,
            'pay_state' => self::PAY_STATE_SUCCESS,
            'admin_id' => $adminId,
            'admin_remark' => mb_substr($remark, 0, 255),
            'pay_voucher' => mb_substr($voucher, 0, 255),
            'pay_time' => $now,
            'update_time' => $now,
        ]);
        $this->markStaffWithdrawn($row);
        return true;
    }

    /** 财务手动发起微信零钱打款（D-629）；旧 /sys 路径对 source=profit 直接拒绝 */
    public function payByWechat(int $id, int $adminId, bool $confirmRetry = false, bool $allowProfit = false): array
    {
        $row = Db::name(self::TABLE)->where('withdraw_id', $id)->find();
        if (!$row) throw new ValidateException('提现申请不存在');
        if (!$allowProfit && (string)($row['source'] ?? '') === self::SOURCE_PROFIT) {
            throw new ValidateException('分润提现请到平台「分润提现审批」处理');
        }
        $cfg = app()->make(MeishidaCommissionConfigRepository::class);
        if (!$cfg->getBool('withdraw.wechat_pay_enabled', false)) {
            throw new ValidateException('微信打款未启用，请先在佣金设置中开启');
        }
        if ((int)$row['status'] === self::STATUS_PAID) throw new ValidateException('该笔已打款');
        if ((int)$row['status'] !== self::STATUS_APPROVED) throw new ValidateException('请先审核通过再发起微信打款');
        if ((string)$row['account_type'] !== 'wechat') throw new ValidateException('该笔收款方式不是微信零钱');
        if ((float)$row['net_amount'] <= 0) throw new ValidateException('到账金额异常');
        $state = (string)($row['pay_state'] ?? '');
        if (in_array($state, self::PAY_STATE_PROCESSING, true)) throw new ValidateException('打款处理中，请勿重复发起');
        if ($state === self::PAY_STATE_SUCCESS) throw new ValidateException('该笔已打款成功');
        $openid = $this->routineOpenid((int)$row['uid']);
        if ($openid === '') throw new ValidateException('用户未绑定小程序微信，无法转账到零钱');
        if (!systemConfig('transfer_scene_id')) {
            throw new ValidateException('请先在支付设置中配置品牌转账场景ID');
        }

        $retry = (int)($row['pay_retry'] ?? 0);
        if ($retry > 0 && !$confirmRetry) {
            throw new ValidateException('该笔曾发起过微信打款，请先在商户平台确认未出款后再重试');
        }
        // 微信要求重试沿用原商户单号，避免重复出款；不要生成新单号。
        $outBillNo = trim((string)($row['pay_out_bill_no'] ?? ''));
        if ($outBillNo === '') $outBillNo = (string)$row['withdraw_sn'];
        $now = date('Y-m-d H:i:s');
        $locked = Db::name(self::TABLE)->where('withdraw_id', $id)
            ->where('status', self::STATUS_APPROVED)
            ->whereIn('pay_state', ['', self::PAY_STATE_FAIL, self::PAY_STATE_CANCELLED])
            ->update([
                'pay_channel' => self::PAY_CHANNEL_WECHAT,
                'pay_state' => 'INIT',
                'pay_out_bill_no' => $outBillNo,
                'pay_retry' => $retry + 1,
                'pay_error' => '',
                'update_time' => $now,
            ]);
        if (!$locked) throw new ValidateException('该笔状态已变化，请刷新后重试');

        $source = (string)($row['source'] ?? self::SOURCE_REWARD);
        if ($source === self::SOURCE_PROFIT) {
            $sourceText = '分润收益';
            $roleText = '分润角色';
        } elseif ($source === self::SOURCE_STAFF) {
            $sourceText = '提成收益';
            $roleText = '商户销售员';
        } else {
            $sourceText = '推广奖励';
            $roleText = '推广员';
        }
        try {
            $res = Payment::merchantPay(
                'routine',
                $openid,
                $outBillNo,
                (string)$row['net_amount'],
                $sourceText . '提现:' . $row['withdraw_sn'],
                '',
                [
                    ['info_type' => '岗位类型', 'info_content' => $roleText],
                    ['info_type' => '报酬说明', 'info_content' => $sourceText . '提现'],
                ],
                '劳务报酬'
            );
        } catch (\Throwable $e) {
            Db::name(self::TABLE)->where('withdraw_id', $id)->update([
                'pay_state' => self::PAY_STATE_FAIL,
                'pay_error' => mb_substr($e->getMessage(), 0, 255),
                'update_time' => date('Y-m-d H:i:s'),
            ]);
            throw new ValidateException($e->getMessage());
        }

        $payState = self::PAY_STATE_SUCCESS;
        $update = [
            'pay_state' => $payState,
            'pay_error' => '',
            'update_time' => date('Y-m-d H:i:s'),
        ];
        if (is_array($res)) {
            $payState = (string)($res['state'] ?? '') ?: 'ACCEPTED';
            $update['pay_state'] = $payState;
            $update['pay_bill_no'] = (string)($res['transfer_bill_no'] ?? '');
            $update['pay_package_info'] = (string)($res['package_info'] ?? '');
            $update['pay_app_id'] = (string)($res['app_id'] ?? '') ?: (string)systemConfig('routine_appId');
            $update['pay_mch_id'] = (string)($res['mch_id'] ?? '') ?: (string)systemConfig('pay_routine_mchid');
        }
        if ($payState === self::PAY_STATE_SUCCESS) {
            $update['status'] = self::STATUS_PAID;
            $update['pay_time'] = date('Y-m-d H:i:s');
        }
        Db::name(self::TABLE)->where('withdraw_id', $id)->update($update);
        if (($update['status'] ?? 0) === self::STATUS_PAID) {
            $this->markStaffWithdrawn($row);
        }
        return [
            'withdraw_id' => $id,
            'state' => $payState,
            'transfer_bill_no' => $update['pay_bill_no'] ?? '',
            'package_info' => $update['pay_package_info'] ?? '',
        ];
    }

    /** 微信商家转账回调：按商户转账单号幂等更新（D-629） */
    public function syncPayState(string $outBillNo, string $state, array $notify = []): bool
    {
        if ($outBillNo === '' || $state === '') return false;
        $row = Db::name(self::TABLE)->where('pay_out_bill_no', $outBillNo)->find();
        if (!$row) $row = Db::name(self::TABLE)->where('withdraw_sn', $outBillNo)->find();
        if (!$row) return false;
        if ((int)$row['status'] === self::STATUS_PAID && $state !== self::PAY_STATE_SUCCESS) return true;
        $update = ['pay_state' => $state, 'update_time' => date('Y-m-d H:i:s')];
        if (!empty($notify['transfer_bill_no'])) $update['pay_bill_no'] = (string)$notify['transfer_bill_no'];
        if ($state === self::PAY_STATE_SUCCESS) {
            $update['status'] = self::STATUS_PAID;
            $update['pay_time'] = $row['pay_time'] ?: date('Y-m-d H:i:s');
            $update['pay_error'] = '';
        } elseif (in_array($state, [self::PAY_STATE_FAIL, self::PAY_STATE_CANCELLED], true)) {
            $update['pay_error'] = mb_substr((string)($notify['fail_reason'] ?? $state), 0, 255);
        }
        Db::name(self::TABLE)->where('withdraw_id', $row['withdraw_id'])->update($update);
        if ($state === self::PAY_STATE_SUCCESS) {
            $this->markStaffWithdrawn($row);
        }
        return true;
    }

    /** 提现打款成功后回写销售员钱包累计已提现（只影响统计口径，不搬资金行） */
    private function markStaffWithdrawn(array $row): void
    {
        if ((string)($row['source'] ?? '') !== self::SOURCE_STAFF) return;
        try {
            $merId = app()->make(StaffCommissionRepository::class)->staffMerId((int)$row['uid']);
            if ($merId <= 0) $merId = app()->make(StaffWalletRepository::class)->merIdOf((int)$row['uid']);
            if ($merId > 0) {
                app()->make(StaffWalletRepository::class)
                    ->markWithdrawn((int)$row['uid'], $merId, (float)$row['amount']);
            }
        } catch (\Throwable $e) {
            // 统计回写失败不阻断打款主流程
        }
    }

    protected function routineOpenid(int $uid): string
    {
        $wechatUserId = (int)Db::name('user')->where('uid', $uid)->value('wechat_user_id');
        if ($wechatUserId <= 0) return '';
        return (string)app()->make(WechatUserRepository::class)->idByRoutineId($wechatUserId);
    }

    public function list(array $where, int $page, int $limit): array
    {
        // fix wave 3 · minor：旧 /sys 提现列表不再列出 source=profit（分润提现只在平台 v6「分润提现审批」可见可审）
        $query = Db::name(self::TABLE)->alias('a')
            ->leftJoin('user u', 'u.uid = a.uid')
            ->where('a.source', '<>', self::SOURCE_PROFIT);
        if (!empty($where['uid'])) $query->where('a.uid', (int)$where['uid']);
        if (!empty($where['source'])) $query->where('a.source', (string)$where['source']);
        if (!empty($where['wallet_type'])) $query->where('a.wallet_type', (string)$where['wallet_type']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('a.status', (int)$where['status']);
        if (!empty($where['keyword'])) {
            $kw = (string)$where['keyword'];
            $query->where(function ($q) use ($kw) {
                $q->whereLike('a.withdraw_sn', '%' . $kw . '%')
                    ->whereOr('a.account_info', 'like', '%' . $kw . '%')
                    ->whereOr('u.nickname', 'like', '%' . $kw . '%')
                    ->whereOr('u.phone', 'like', '%' . $kw . '%');
            });
        }
        if (!empty($where['start_time'])) $query->where('a.create_time', '>=', $where['start_time']);
        if (!empty($where['end_time'])) $query->where('a.create_time', '<=', $where['end_time']);
        $count = (clone $query)->count();
        $sum = (clone $query)->sum('a.amount');
        $list = $query->field('a.*,u.nickname,u.phone')->order('a.withdraw_id desc')
            ->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'sum' => round((float)$sum, 2), 'list' => $list];
    }

    public function userList(int $uid, int $page, int $limit): array
    {
        $count = Db::name(self::TABLE)->where('uid', $uid)->count();
        $list = Db::name(self::TABLE)->where('uid', $uid)->order('withdraw_id desc')
            ->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    public function configForUser(int $uid): array
    {
        $cfg = app()->make(MeishidaCommissionConfigRepository::class);
        $feeRate = $cfg->getFloat('withdraw.fee_rate', 0.01);
        $taxRate = $cfg->getFloat('withdraw.tax_rate', 0);
        $balance = $this->balance($uid);
        $sources = [
            ['key' => self::SOURCE_REWARD, 'name' => '推广奖励'],
            ['key' => self::SOURCE_PROFIT, 'name' => '分润收益'],
        ];
        $staffRepo = app()->make(StaffCommissionRepository::class);
        $staffMerId = $staffRepo->staffMerId($uid);
        if ($staffMerId <= 0) $staffMerId = app()->make(StaffWalletRepository::class)->merIdOf($uid);
        if ($staffMerId > 0 && ($staffRepo->isSalesman($staffMerId, $uid) || $balance['staff_available'] > 0)) {
            $sources[] = ['key' => self::SOURCE_STAFF, 'name' => '销售员提成'];
        }
        return [
            'min_amount' => $cfg->getFloat('withdraw.min_amount', 0),
            'max_amount' => $cfg->getFloat('withdraw.max_amount', 0),
            'fee_rate' => $feeRate,
            'fee_percent' => round($feeRate * 100, 2),
            'tax_rate' => $taxRate,
            'weekly_limit' => $cfg->getInt('withdraw.weekly_limit', 0),
            'auto_pay' => $cfg->getBool('withdraw.auto_pay', false),
            'pay_channel' => $cfg->getBool('withdraw.wechat_pay_enabled', false) ? 'wechat' : 'manual',
            'arrival_desc' => '微信零钱；平台人工审核通过后 24 小时内打款到账（最长 1 个工作日）',
            'rule_desc' => '不设提现门槛，账户内已结算佣金可全额申请；7×24 随时提交、不限次数；手续费 1%（实际到账=申请金额×99%）；人工审核通过后 24 小时内打款到账',
            'balance' => $balance,
            'staff_balance' => [
                'available' => $balance['staff_available'],
                'withdrawable' => $balance['staff_withdrawable'],
            ],
            'sources' => $sources,
        ];
    }

    public function taxRows(array $where, int $limit = 5000): array
    {
        // fix wave 3 · minor：旧 /sys 财税明细不再导出 source=profit（分润提现归平台 v6 审批/打款链路）
        $query = Db::name(self::TABLE)->where('status', self::STATUS_PAID)
            ->where('source', '<>', self::SOURCE_PROFIT);
        if (!empty($where['start_time'])) $query->where('pay_time', '>=', $where['start_time']);
        if (!empty($where['end_time'])) $query->where('pay_time', '<=', $where['end_time']);
        return $query->order('withdraw_id asc')->limit($limit)->select()->toArray();
    }
}
