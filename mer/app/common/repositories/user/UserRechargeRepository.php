<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------


namespace app\common\repositories\user;

use app\common\dao\user\UserRechargeDao;
use app\common\model\user\User;
use app\common\model\user\UserRecharge;
use app\common\repositories\BaseRepository;
use crmeb\jobs\SendSmsJob;
use crmeb\services\pay\dto\PayRefundDto;
use crmeb\services\pay\factory\UserRechargePayFactory;
use crmeb\services\pay\PayAttach;
use crmeb\services\pay\PayServices;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Queue;

/**
 * Class UserRechargeRepository
 * @package app\common\repositories\user
 * @author xaboy
 * @day 2020/6/2
 * @mixin UserRechargeDao
 */
class UserRechargeRepository extends BaseRepository
{
    const TYPE_WECHAT = 'weixin';
    const TYPE_ROUTINE = 'routine';
    /**
     * UserRechargeRepository constructor.
     * @param UserRechargeDao $dao
     */
    public function __construct(UserRechargeDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * 创建充值订单
     *
     * 本函数用于生成一个新的充值订单。它根据传入的用户ID、充值金额、赠送金额和充值类型，
     * 创建一个订单并返回订单数据。订单初始状态为未支付。
     *
     * @param int $uid 用户ID，用于关联订单和用户。
     * @param float $price 充值金额，单位为元，精确到小数点后两位。
     * @param float $givePrice 赠送金额，单位为元，精确到小数点后两位。
     * @param string $type 充值类型，用于区分不同的充值方式，如：支付宝、微信等。
     * @return array 返回新创建的订单数据。
     */
    public function create($uid, float $price, float $givePrice, string $type)
    {
        // 生成订单数据数组，包含用户ID、充值金额、赠送金额、充值类型、初始支付状态和订单ID。
        $orderData = [
            'uid' => $uid,
            'price' => $price,
            'give_price' => $givePrice,
            'recharge_type' => $type,
            'paid' => 0, // 订单初始支付状态为未支付。
            'order_id' => $this->dao->createOrderId($uid) // 生成唯一的订单ID。
        ];

        // 调用DAO层的方法创建订单，并返回创建的订单数据。
        return $this->dao->create($orderData);
    }

    /**
     * 获取列表数据
     * 通过此方法可以从数据库中检索满足特定条件的列表数据。它支持分页查询，以优化大型数据集的处理。
     *
     * @param string $where 查询条件，用于筛选数据。这是一个字符串，可能包含SQL的WHERE子句条件。
     * @param int $page 当前页码，用于分页查询。
     * @param int $limit 每页的数据条数，用于分页查询。
     * @return array 返回一个包含两个元素的数组，'count'表示数据总数，'list'表示当前页的数据列表。
     */
    public function getList($where, $page, $limit)
    {
        // 构建查询语句，包括JOIN操作和排序规则
        $query = $this->dao->searchJoinQuery($where)->order('a.pay_time DESC,a.create_time DESC');

        // 计算满足条件的数据总数
        $count = $query->count();

        // 执行分页查询，并获取当前页的数据列表
        $list = $query->page($page, $limit)->select();

        // 将数据总数和数据列表打包成数组返回
        return compact('count', 'list');
    }



    /**
     * 根据充值金额获取赠送金额。
     *
     * 本函数用于根据用户充值的金额，确定相应的赠送金额。系统预设了不同充值金额区间的赠送规则，
     * 本函数通过查询这些规则，找到适用的赠送金额。
     *
     * @param float $price 充值金额。
     * @return float 返回应赠送的金额。
     */
    public function priceByGive($price)
    {
        // 获取系统设置的充值额度和赠送额度规则
        $quota = systemGroupData('user_recharge_quota');
        $give = 0.0; // 初始化赠送金额为0

        // 遍历规则数组，找出适用的赠送规则
        foreach ($quota as $item) {
            $min = floatval($item['price']); // 当前规则的最低充值金额
            $_give = floatval($item['give']); // 当前规则的赠送金额

            // 如果当前充值金额大于等于当前规则的最低充值金额，更新赠送金额
            if ($price >= $min) {
                $give = $_give;
            }
        }

        return $give; // 返回计算出的赠送金额
    }

    /**
     * 处理用户充值支付逻辑。
     *
     * 根据支付类型和是否为APP环境，生成相应的支付配置。支持微信和支付宝两种支付方式，
     * 当在APP环境中支付时，支付类型会相应地加上App后缀。在支付前，会触发一个before充值事件，
     * 允许其他功能模块在充值前进行额外的操作或校验。最终，返回包含支付配置和充值ID等信息的数组。
     *
     * @param string $type 支付方式，支持'weixin'和'alipay'。
     * @param User $user 进行充值的用户对象。
     * @param UserRecharge $recharge 用户充值记录对象。
     * @param string $return_url 支付宝充值成功后的回调URL，可选。
     * @param bool $isApp 是否在APP环境中支付，默认为false。
     * @return array 包含支付配置和充值ID等信息的数组。
     */
    public function pay(string $type, User $user, UserRecharge $recharge, $return_url = '', $isApp = false)
    {
        // 触发用户充值前的事件，允许其他功能模块介入
        event('user.recharge.before', compact('user', 'recharge', 'type', 'isApp'));

        $dto = UserRechargePayFactory::make($type, $user, $recharge, $return_url, $isApp);
        $config = app()->make(PayServices::class)->pay($dto);

        // 返回支付配置，加上充值ID和支付类型，供前端进行支付操作
        return $config + ['recharge_id' => $recharge['recharge_id'], 'type' => $dto->payType];
    }

    /**
     * 余额充值成功（微信/支付宝异步通知）
     *
     * 资金安全（A-P0-01）：幂等键 = eb_user_recharge.order_id（表级唯一键 UK）。
     * 整段入账在同一事务内完成：
     *   ① 按 order_id 加行锁 SELECT ... FOR UPDATE；② 锁内校验 paid=0；
     *   ③ 锁用户行后改余额 + 写 eb_user_bill；④ 条件更新充值单 WHERE paid=0（affected_rows=1 才算入账）。
     * 重复通知/并发通知在锁内被识别 → 直接返回，不再加余额、不再发短信/事件（渠道按成功处理）。
     *
     * @param array $data 回调数据：order_sn=充值单号，data=渠道回调报文
     * @return void
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     * @author xaboy
     * @day 2020/6/19
     */
    public function paySuccess($data)
    {
        $orderId = $data['order_sn'] ?? '';
        if ($orderId === '') {
            throw new ValidateException('充值回调缺少充值单号');
        }
        $transaction_id = $data['data']['transaction_id'] ?? '';
        $payTime = date('Y-m-d H:i:s');
        /** @var \app\common\repositories\meishida\BalanceLogRepository $ledger */
        $ledger = app()->make(\app\common\repositories\meishida\BalanceLogRepository::class);
        /** @var \app\common\repositories\meishida\MeishidaFinanceConfigRepository $finance */
        $finance = app()->make(\app\common\repositories\meishida\MeishidaFinanceConfigRepository::class);

        $result = Db::transaction(function () use ($orderId, $transaction_id, $payTime, $ledger, $finance) {
            // ① 事务内按幂等键 order_id（唯一索引）加行锁：同一充值单的并发/重复通知在此串行
            /** @var UserRecharge|null $recharge */
            $recharge = UserRecharge::getDB()->where('order_id', $orderId)->lock(true)->find();
            if (!$recharge) {
                // 订单不存在不能静默成功（钱可能已经付了），抛错让渠道按失败重试并留痕告警
                throw new ValidateException('充值订单不存在:' . $orderId);
            }
            // ② 锁内幂等判断：后到的事务会等前一个事务提交后再读到 paid=1，直接返回不重复入账
            if ((int)$recharge['paid'] === 1) {
                return null;
            }

            // ③ 大额待审核闸门（A-P0-07）：≥50,000 且开启 audit_hold 时，先标记已支付、暂不入账，
            //    等财务审核通过再入账（doc A-P0-07 审核接口上线前默认 audit_hold=0，即自动入账）。
            $auditStatus = (int)($recharge['audit_status'] ?? 0);
            if ($auditStatus === 1 && $finance->getBool('recharge.audit_hold', false)) {
                $affected = UserRecharge::getDB()
                    ->where('recharge_id', $recharge['recharge_id'])
                    ->where('paid', 0)
                    ->update([
                        'paid' => 1,
                        'pay_time' => $payTime,
                        'transaction_id' => (string)$transaction_id,
                        'status' => 1,
                        'remark' => '大额充值已支付，待财务审核入账',
                    ]);
                if ($affected !== 1) {
                    throw new ValidateException('充值订单已处理:' . $orderId);
                }
                $recharge->paid = 1;
                $recharge->pay_time = $payTime;
                $recharge->transaction_id = (string)$transaction_id;
                $recharge->status = 1;
                return ['recharge' => $recharge, 'hold' => true];
            }

            // ④ 锁用户行（与余额支付/充值退款保持「先单据、后用户」的加锁顺序，避免交叉死锁）
            /** @var User|null $user */
            $user = User::getDB()->where('uid', $recharge['uid'])->lock(true)->find();
            if (!$user) {
                throw new ValidateException('充值用户不存在:' . $recharge['uid']);
            }

            $price = bcadd($recharge['price'], $recharge['give_price'], 2);
            $balanceBefore = (string)$user['now_money'];
            $balance = bcadd($balanceBefore, $price, 2);
            $mark = '成功充值余额' . floatval($recharge['price']) . '元' . ($recharge['give_price'] > 0 ? ',赠送' . $recharge['give_price'] . '元' : '');

            // ⑤ 余额流水（同事务写入，balance = 入账后余额）
            /** @var \app\common\model\user\UserBill|null $bill */
            $bill = app()->make(UserBillRepository::class)->incBill((int)$recharge['uid'], 'now_money', 'recharge', [
                'link_id' => $recharge['recharge_id'],
                'status' => 1,
                'title' => '余额充值',
                'number' => $price,
                'mark' => $mark,
                'balance' => $balance
            ]);

            // ⑥ 业务台账第三写（INV-1：biz_key=recharge:{recharge_id} 兜底幂等，A-P0-06）
            $ledger->writeRecharge(
                (int)$recharge['uid'],
                (int)$recharge['recharge_id'],
                (string)$orderId,
                $price,
                $balanceBefore,
                $balance,
                (int)($bill['bill_id'] ?? 0),
                (string)$recharge['recharge_type']
            );

            // ⑦ 改余额：已持行锁，直接用锁内读到的值计算，禁止用事务外读到的旧值覆盖并发写入
            $user->save(['now_money' => $balance]);

            // ⑧ 条件更新充值单：WHERE paid=0，affected_rows=1 才代表本次真正入账（幂等最后一道兜底）
            $update = [
                'paid' => 1,
                'pay_time' => $payTime,
                'transaction_id' => (string)$transaction_id,
                'status' => 1
            ];
            // 大额单已设 audit_status=1（列存在才会读到 1）：审核挂起未开启时自动置「2 通过」
            if ($auditStatus === 1) {
                $update['audit_status'] = 2;
            }
            $affected = UserRecharge::getDB()
                ->where('recharge_id', $recharge['recharge_id'])
                ->where('paid', 0)
                ->update($update);
            if ($affected !== 1) {
                // 有行锁时理论上不会发生；一旦发生整体回滚，宁可本次不入账也不允许双入账
                throw new ValidateException('充值订单已处理:' . $orderId);
            }

            $recharge->paid = 1;
            $recharge->pay_time = $payTime;
            $recharge->transaction_id = (string)$transaction_id;
            $recharge->status = 1;
            return ['recharge' => $recharge, 'hold' => false];
        });

        // 重复/并发回调：不重复发短信、不重复触发事件，直接返回（调用方据此返回 success）
        if (!$result) {
            return;
        }
        if (!empty($result['hold'])) {
            // 大额待审核：钱已付但余额未入账，只发审核提醒，不发余额变动短信
            event('user.recharge.audit_pending', ['recharge' => $result['recharge']]);
            return;
        }
        $recharge = $result['recharge'];

        Queue::push(SendSmsJob::class,['tempId' => 'USER_BALANCE_CHANGE', 'id' =>$orderId]);

        //小程序发货管理
        event('mini_order_shipping', ['recharge', $recharge, 3, '', '']);

        event('user.recharge',compact('recharge'));
    }

    /**
     * 后台充值订单原路退款
     * @param int $id
     * @param float $refundPrice
     * @return void
     */
    public function refund(int $id, float $refundPrice)
    {
        if ($refundPrice <= 0) {
            throw new ValidateException('请输入正确的退款金额');
        }
        $refundPrice = sprintf('%.2f', $refundPrice);

        /** @var UserRecharge|null $recharge */
        $recharge = UserRecharge::getDB()->where('recharge_id', $id)->find();
        if (!$recharge) {
            throw new ValidateException('充值订单不存在');
        }
        if (!$recharge->paid) {
            throw new ValidateException('未支付的充值订单不能退款');
        }
        if ((int)($recharge->status ?? 0) === -1) {
            throw new ValidateException('该充值订单已退款');
        }
        if (!in_array($recharge->recharge_type, ['weixin', 'wechat', 'routine', 'h5', 'weixinQr', 'alipay', 'alipayQr'], true)) {
            throw new ValidateException('当前充值方式不支持原路退款');
        }
        if (bccomp($refundPrice, $recharge->price, 2) === 1) {
            throw new ValidateException('退款金额不能超过充值金额');
        }

        $refundedPrice = $recharge->refund_price ?: '0.00';
        $remainingPrice = bcsub($recharge->price, $refundedPrice, 2);
        if (bccomp($remainingPrice, '0.00', 2) <= 0) {
            throw new ValidateException('该充值订单已全部退款');
        }
        if (bccomp($refundPrice, $remainingPrice, 2) === 1) {
            throw new ValidateException('退款金额不能超过剩余可退金额');
        }

        $user = User::getDB()->where('uid', $recharge->uid)->find();
        if (!$user) {
            throw new ValidateException('用户不存在');
        }

        $refundData = [
            'recharge_id' => $recharge->recharge_id,
            'uid' => $recharge->uid,
            'recharge_type' => $recharge->recharge_type,
            'order_id' => $recharge->order_id,
            'transaction_id' => $recharge->transaction_id,
            'price' => $recharge->price,
            'give_price' => $recharge->give_price,
            'refund_price' => $refundPrice,
            'refund_id' => 'URR' . $recharge->recharge_id . $recharge->order_id,
        ];

        try {
            $refundDto = PayRefundDto::fromPayType($refundData['recharge_type'], $refundData['order_id'], [
                'attach' => PayAttach::USER_RECHARGE,
                'refund_id' => $refundData['refund_id'],
                'refund_no' => $refundData['refund_id'],
                'pay_price' => $refundData['price'],
                'refund_price' => $refundData['refund_price'],
                'transaction_id' => $refundData['transaction_id'],
                'recharge_type' => $refundData['recharge_type'],
            ]);
            app()->make(PayServices::class)->refund($refundDto);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            if ($message === '' || preg_match('//u', $message) !== 1 || stripos($message, 'Malformed UTF-8') !== false) {
                $message = '原路退款失败';
            }
            throw new ValidateException($message);
        }

        Db::transaction(function () use ($refundData) {
            /** @var UserRecharge|null $recharge */
            $recharge = UserRecharge::getDB()->where('recharge_id', $refundData['recharge_id'])->lock(true)->find();
            if (!$recharge) {
                throw new ValidateException('充值订单不存在');
            }
            if ((int)($recharge->status ?? 0) === -1) {
                throw new ValidateException('该充值订单已退款');
            }

            $refundedPrice = $recharge->refund_price ?: '0.00';
            $remainingPrice = bcsub($recharge->price, $refundedPrice, 2);
            if (bccomp($remainingPrice, $refundData['refund_price'], 2) === -1) {
                throw new ValidateException('退款金额不能超过剩余可退金额');
            }

            $user = User::getDB()->where('uid', $refundData['uid'])->lock(true)->find();
            if (!$user) {
                throw new ValidateException('用户不存在');
            }
            $deductPrice = bcadd(
                $refundData['refund_price'],
                bccomp($refundedPrice, '0.00', 2) === 0 ? $refundData['give_price'] : '0.00',
                2
            );
            $balanceBefore = (string)$user->now_money;
            $actualDeductPrice = bccomp($user->now_money, $deductPrice, 2) === -1 ? $user->now_money : $deductPrice;
            $balance = bcsub($user->now_money, $actualDeductPrice, 2);
            $user->save(['now_money' => $balance]);
            $recharge->refund_price = bcadd($refundedPrice, $refundData['refund_price'], 2);
            $recharge->status = -1;
            $recharge->save();

            if (bccomp($actualDeductPrice, '0.00', 2) === 1) {
                /** @var \app\common\model\user\UserBill|null $bill */
                $bill = app()->make(UserBillRepository::class)->decBill($user->uid, 'now_money', 'sys_dec_money', [
                    'link_id' => $refundData['recharge_id'],
                    'status' => 1,
                    'title' => '充值退款扣除余额',
                    'number' => $actualDeductPrice,
                    'mark' => '充值订单退款，扣除余额' . floatval($actualDeductPrice) . '元' .
                        (bccomp($actualDeductPrice, $deductPrice, 2) === -1 ? '，余额不足已扣至0' : ''),
                    'balance' => $balance
                ]);
                // A-P0-06 第三写：充值退款扣减台账（biz_key 含累计已退额，支持一单多次部分退款）
                app()->make(\app\common\repositories\meishida\BalanceLogRepository::class)->writeRechargeRefund(
                    (int)$user->uid,
                    (int)$recharge->recharge_id,
                    (string)$recharge->order_id,
                    $actualDeductPrice,
                    $balanceBefore,
                    $balance,
                    (int)($bill['bill_id'] ?? 0),
                    (string)$recharge->refund_price
                );
            }
        });
    }
}
