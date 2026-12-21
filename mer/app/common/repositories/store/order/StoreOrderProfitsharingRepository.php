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


namespace app\common\repositories\store\order;


use crmeb\services\pay\Pay;
use app\common\dao\store\order\StoreOrderProfitsharingDao;
use app\common\model\delivery\DeliveryService;
use app\common\model\store\order\StoreOrder;
use app\common\model\store\order\StoreOrderProfitsharing;
use app\common\model\store\order\StoreRefundOrder;
use app\common\model\user\User;
use app\common\repositories\BaseRepository;
use app\common\repositories\delivery\DeliveryServiceBillRepository;
use app\common\repositories\wechat\WechatUserRepository;
use think\exception\ValidateException;

/**
 * 分账
 */
class StoreOrderProfitsharingRepository extends BaseRepository
{
    const PROFITSHARING_TYPE_ORDER = 'order';
    const PROFITSHARING_TYPE_PRESELL = 'presell';
    const OBJECT_TYPE_PLATFORM = 'platform';
    const OBJECT_TYPE_BROKERAGE = 'brokerage';
    const OBJECT_TYPE_DELIVERY = 'delivery_service';

    /**
     * @var StoreOrderProfitsharingDao
     */
    protected $dao;

    public function __construct(StoreOrderProfitsharingDao $storeOrderProfitsharingDao)
    {
        $this->dao = $storeOrderProfitsharingDao;
    }

    /**
     * 构建单表多行分账记录。每个推广员、配送员和平台各占一行，profitsharing_sn 相同表示一次微信请求。
     */
    public function buildProfitsharingRows(
        StoreOrder $order,
        int $isCombine,
        string $type,
        string $platformPrice,
        string $deliveryPrice,
        string $profitsharingSn = ''
    ): array {
        $profitsharingSn = $profitsharingSn ?: $this->getOrderSn();
        $base = [
            'profitsharing_sn' => $profitsharingSn,
            'order_id' => $order->order_id,
            'transaction_id' => $order->transaction_id ?? '',
            'mer_id' => $order->mer_id,
            'profitsharing_refund' => '0.00',
            'type' => $type,
            'is_combine' => $isCombine,
            'status' => 0,
        ];
        $rows = [];
        $platform = $this->platformReceiver();

        if (bccomp($platformPrice, '0', 2) > 0) {
            $rows[] = array_merge($base, [
                'profitsharing_price' => $platformPrice,
                'object_type' => self::OBJECT_TYPE_PLATFORM,
                'object_id' => 0,
                'object_name' => '平台',
                'receiver_type' => $platform['type'],
                'receiver_account' => $platform['account'],
                'receiver_name' => '',
                'settlement_type' => 2,
            ]);
        }

        [$spreadUid, $topUid] = $this->resolveBrokerageUsers($order);
        // 推广员方法返回一条关联数组记录，必须作为一行追加，不能用 array_merge 展平字段值。
        foreach ([
            [$spreadUid, $order->extension_one],
            [$topUid, $order->extension_two],
        ] as [$uid, $amount]) {
            $row = $this->buildPersonalOrPlatformRow(
                $base,
                self::OBJECT_TYPE_BROKERAGE,
                (int)$uid,
                $amount,
                $order,
                $platform
            );
            if ($row !== []) {
                $rows[] = $row;
            }
        }

        if (bccomp($deliveryPrice, '0', 2) > 0) {
            // 支付时只保存配送费金额，配送员及实际接收方必须等配送完成后再确定。
            $rows[] = array_merge($base, [
                'profitsharing_price' => $deliveryPrice,
                'object_type' => self::OBJECT_TYPE_DELIVERY,
                'object_id' => 0,
                'object_name' => '配送员',
                'receiver_type' => $platform['type'],
                'receiver_account' => $platform['account'],
                'receiver_name' => $platform['name'],
                'settlement_type' => $platform['settlement_type'],
            ]);
        }

        // 同一推广员可能同时拿到一级和二级佣金，数据库只保留一个对象行，金额在该行累加。
        $mergedRows = [];
        foreach ($rows as $row) {
            $key = (string)$row['object_type'] . ':' . (int)$row['object_id'];
            if (!isset($mergedRows[$key])) {
                $mergedRows[$key] = $row;
                continue;
            }
            $mergedRows[$key]['profitsharing_price'] = bcadd(
                (string)$mergedRows[$key]['profitsharing_price'],
                (string)$row['profitsharing_price'],
                2
            );
        }
        return array_values($mergedRows);
    }

    /**
     * 配送完成后更新该订单所有待处理的配送员分账记录。
     *
     * 普通订单和预售尾款可能分别生成一组分账记录，因此这里不能只更新一条记录。
     */
    public function ensureDeliveryProfitsharingForOrder(StoreOrder $order): void
    {
        $rows = StoreOrderProfitsharing::getDB()
            ->where('order_id', $order->order_id)
            ->where('object_type', self::OBJECT_TYPE_DELIVERY)
            ->whereIn('status', [0, -2])
            ->select();

        foreach ($rows as $row) {
            $this->ensureDeliveryProfitsharing($row);
        }
    }

    /** 更新配送完成后才确定的配送员分账接收方。 */
    public function ensureDeliveryProfitsharing(StoreOrderProfitsharing $profitsharing): void
    {
        $order = $profitsharing->order;
        $deliveryOrder = $order ? $order->deliveryOrder : null;
        if (!$deliveryOrder || (int)$deliveryOrder->status !== 4) {
            return;
        }

        $rowQuery = StoreOrderProfitsharing::getDB()
            ->where('object_type', self::OBJECT_TYPE_DELIVERY)
            ->whereIn('status', [0, -2])
            ->order('profitsharing_id ASC');
        if ((string)$profitsharing->profitsharing_sn !== '') {
            $rowQuery->where('profitsharing_sn', $profitsharing->profitsharing_sn);
        } else {
            $rowQuery->where('profitsharing_id', $profitsharing->profitsharing_id);
        }
        $row = $rowQuery->find();
        if (!$row) {
            return;
        }

        $serviceId = (int)$deliveryOrder->service_id;
        $platform = $this->platformReceiver();
        $service = $serviceId > 0
            ? DeliveryService::getDB()->where('service_id', $serviceId)->find()
            : null;
        $receiver = $service
            ? $this->resolvePersonalReceiver(
                (int)$service->uid,
                (int)($order->pay_type ?? 0),
                (string)($service->name ?? '配送员'),
                $platform
            )
            : $platform;
        $row->object_id = $serviceId;
        $row->object_name = (string)($service->name ?? '配送员');
        $row->receiver_type = $receiver['type'];
        $row->receiver_account = $receiver['account'];
        $row->receiver_name = $receiver['name'];
        $row->settlement_type = $receiver['settlement_type'];
        $row->save();
    }

    /** 配送费分账必须在配送完成并确定接收方后才能提交。 */
    protected function deliveryProfitsharingReady(StoreOrderProfitsharing $profitsharing): bool
    {
        $order = $profitsharing->order;
        $deliveryOrder = $order ? $order->deliveryOrder : null;

        foreach ($profitsharing->profitsharingRows() as $row) {
            if (
                $row->object_type !== self::OBJECT_TYPE_DELIVERY
                || (int)$row->status === -1
                || bccomp(
                    bcsub((string)$row->profitsharing_price, (string)$row->profitsharing_refund, 2),
                    '0',
                    2
                ) <= 0
            ) {
                continue;
            }

            if (!$deliveryOrder || (int)$deliveryOrder->status !== 4) {
                return false;
            }

            $serviceId = (int)$deliveryOrder->service_id;
            if ($serviceId > 0 && (int)$row->object_id !== $serviceId) {
                return false;
            }
            if (!$row->receiver_type || !$row->receiver_account) {
                return false;
            }
        }

        return true;
    }

    protected function resolveBrokerageUsers(StoreOrder $order): array
    {
        $user = $order->user ?: User::getDB()->where('uid', $order->uid)->find();
        $userSpreadUid = (int)($user->spread_uid ?? 0);
        $userTopUid = (int)($user->top_uid ?? 0);
        $spreadUid = (int)($order->spread_uid ?? 0);
        $topUid = (int)($order->top_uid ?? 0);
        if (!$spreadUid && $order->is_selfbuy) {
            $spreadUid = (int)($order->uid ?? 0);
            $topUid = $userSpreadUid;
        } elseif (!$spreadUid) {
            $spreadUid = $userSpreadUid;
            $topUid = $userTopUid;
        }
        return [$spreadUid, $topUid];
    }

    protected function buildPersonalOrPlatformRow(
        array $base,
        string $objectType,
        int $uid,
        $amount,
        StoreOrder $order,
        array $platform
    ): array {
        if (bccomp((string)$amount, '0', 2) <= 0) {
            return [];
        }
        $user = $uid > 0 ? User::getDB()->where('uid', $uid)->find() : null;
        $receiver = $user
            ? $this->resolvePersonalReceiver($uid, (int)$order->pay_type, (string)($user->real_name ?? ''), $platform)
            : $platform;
        return array_merge($base, [
            'profitsharing_price' => (string)$amount,
            'object_type' => $objectType,
            'object_id' => $uid,
            'object_name' => (string)($user->real_name ?? $user->nickname ?? '推广员'),
            'receiver_type' => $receiver['type'],
            'receiver_account' => $receiver['account'],
            'receiver_name' => $receiver['name'],
            'settlement_type' => $receiver['settlement_type'],
        ]);
    }

    protected function resolvePersonalReceiver(int $uid, int $payType, string $name, array $platform): array
    {
        $user = User::getDB()->where('uid', $uid)->find();
        $wechatUserId = (int)($user->wechat_user_id ?? 0);
        $openid = '';
        if ($wechatUserId > 0) {
            $wechatUserRepository = app()->make(WechatUserRepository::class);
            $openid = (string)($payType === 2
                ? $wechatUserRepository->idByRoutineId($wechatUserId)
                : $wechatUserRepository->idByOpenId($wechatUserId));
            if ($openid === '') {
                $openid = (string)($payType === 2
                    ? $wechatUserRepository->idByOpenId($wechatUserId)
                    : $wechatUserRepository->idByRoutineId($wechatUserId));
            }
        }
        if ($openid === '' || trim($name) === '') {
            return $platform;
        }
        return [
            'type' => 'PERSONAL_OPENID',
            'account' => $openid,
            'name' => trim($name),
            'settlement_type' => 1,
        ];
    }

    protected function platformReceiver(): array
    {
        return [
            'type' => 'MERCHANT_ID',
            'account' => (string)systemConfig('wechat_service_merid'),
            'name' => '',
            'settlement_type' => 2,
        ];
    }

    /**
     * 根据条件获取列表数据
     *
     * 本函数用于根据给定的条件查询数据库，并返回分页后的数据列表以及总条数。
     * 主要用于后台管理界面的数据展示，支持条件查询、分页和数据附加字段。
     *
     * @param array $where 查询条件，以数组形式传递，用于构建查询条件。
     * @param int $page 当前页码，用于分页查询。
     * @param int $limit 每页数据条数，用于分页查询。
     * @param bool $merchant 是否为商家查询，商家查询不返回某些字段。
     * @return array 返回包含数据列表和总条数的数组。
     */
    public function getList(array $where, $page, $limit, $merchant = false)
    {
        // 构建查询条件，根据$where参数进行搜索，并关联查询订单信息，只获取订单ID和订单号。
        $query = $this->dao->search($where)
            ->with(['order' => function ($query) {
                $query->field('order_id,order_sn');
            }])
            ->order('create_time DESC');

        // 计算满足条件的数据总条数。
        $count = $query->count();

        // 定义需要附加到数据列表中的字段，用于丰富返回的数据。
        $append = ['statusName', 'typeName'];

        // 如果不是商家查询，追加'merchant'字段到附加字段列表。
        if (!$merchant) {
            $append[] = 'merchant';
        }

        // 执行分页查询，并附加指定的字段，返回查询结果。
        $list = $query->page($page, $limit)->append($append, true)->select();

        // 返回数据列表和总条数的组合。
        return compact('list', 'count');
    }

    /**
     * 计算并处理退款金额
     *
     * 此方法用于根据退款订单、原价格和商家退款金额，执行具体的退款金额计算和处理逻辑。
     * 它调用了另一个方法`refundPresallPrice`来实现这一功能。
     *
     * @param StoreRefundOrder $refundOrder 退款订单对象，包含退款订单的相关信息。
     * @param float $price 原价格，即商品的原始购买价格。
     * @param float $refundMerPrice 商家退款金额，即商家实际退还给用户的金额。
     */
    public function refundPrice(StoreRefundOrder $refundOrder, $price, $refundMerPrice)
    {
        // 调用退款预计算方法，进行退款金额的计算和处理。
        $this->refundPresallPrice($refundOrder, $price, $refundMerPrice, true);
    }

    /**
     * 根据预售订单或普通订单类型，将实际分出去的退款金额分摊到各对象行。
     * 当某个对象行已全额退款时，将该行标记为已退款，商户退款部分不写入对象分账金额。
     *
     * @param StoreRefundOrder $refundOrder 退款订单对象，包含相关的订单信息。
     * @param float $price 用户退款的金额，用于更新分账退款金额。
     * @param float $refundMerPrice 商户退款的金额，用于更新商户的分账金额。
     * @param bool $order 指示当前处理的是普通订单还是预售订单，默认为false表示预售订单。
     * @throws ValidateException 如果找不到相应的分账订单，则抛出异常。
     */
    public function refundPresallPrice(StoreRefundOrder $refundOrder, $price, $refundMerPrice, $order = false)
    {
        // 根据订单类型选择正确的分账订单模型
        $model = $order ? $refundOrder->order->firstProfitsharing : $refundOrder->order->presellProfitsharing;

        // 如果找不到对应的分账订单模型，则抛出异常
        if (!$model)
            throw new ValidateException('分账订单不存在');

        // 只有订单实际分出去的部分需要回写到各对象行，商户退款部分不应计入对象退款。
        $distributionRefund = bcsub((string)$price, (string)$refundMerPrice, 2);
        if (bccomp($distributionRefund, '0', 2) < 0) {
            $distributionRefund = '0.00';
        }

        $rows = $model->profitsharingRows();
        $totalAvailable = '0.00';
        foreach ($rows as $row) {
            $available = bcsub((string)$row->profitsharing_price, (string)$row->profitsharing_refund, 2);
            if (bccomp($available, '0.00', 2) < 0) {
                $available = '0.00';
            }
            $totalAvailable = bcadd(
                $totalAvailable,
                $available,
                2
            );
        }

        // 退款已覆盖本次分账批次全部剩余金额时，所有对象行都必须终止，避免配送员行继续进入自动分账队列。
        $fullDistributionRefund = bccomp($distributionRefund, $totalAvailable, 2) >= 0;
        $remaining = $distributionRefund;
        foreach ($rows as $row) {
            if (bccomp($remaining, '0', 2) <= 0) {
                break;
            }
            $available = bcsub((string)$row->profitsharing_price, (string)$row->profitsharing_refund, 2);
            if (bccomp($available, '0', 2) <= 0) {
                continue;
            }
            $refund = bccomp($available, $remaining, 2) <= 0 ? $available : $remaining;
            $row->profitsharing_refund = bcadd((string)$row->profitsharing_refund, $refund, 2);
            if ($fullDistributionRefund || bccomp($row->profitsharing_refund, $row->profitsharing_price, 2) >= 0) {
                $row->profitsharing_refund = $row->profitsharing_price;
                $row->status = -1;
            }
            $row->save();
            $remaining = bcsub($remaining, $refund, 2);
        }

        if ($fullDistributionRefund) {
            $this->closeProfitsharingRows($model);
        }

    }

    /**
     * 分享利润订单处理函数
     *
     * 本函数用于处理店铺订单的利润分享。它遍历订单中的每个利润分享项，
     * 并调用利润分享功能来处理这些分享项。
     *
     * @param StoreOrder $storeOrder 包含利润分享信息的店铺订单对象。
     */
    public function profitsharingOrder(StoreOrder $storeOrder)
    {
        $seen = [];
        // 遍历订单中的每个利润分享项，并进行处理
        foreach ($storeOrder->profitsharing as $profitsharing) {
            if (isset($seen[$profitsharing->profitsharing_sn])) {
                continue;
            }
            $seen[$profitsharing->profitsharing_sn] = true;
            $this->profitsharing($profitsharing);
        }
    }

    /**
     * 分享利润处理函数
     * 该函数用于处理店铺订单的利润分享操作。根据利润分享金额和商家分成金额的比较，决定是发起利润分享订单还是结束利润分享订单。
     *
     * @param StoreOrderProfitsharing $profitsharing 利润分享对象，包含利润分享的相关信息。
     * @return bool 返回操作是否成功的标志。成功返回true，失败返回false。
     */
    public function profitsharing(StoreOrderProfitsharing $profitsharing)
    {
        // 历史退款回调可能只关闭了平台行；自动任务再次捞到该批次时，先关闭全部对象行，禁止继续分账。
        if ($profitsharing->order && (int)$profitsharing->order->status === -1) {
            $this->closeProfitsharingRows($profitsharing);
            return false;
        }

        // 同一分账单可能被支付回调和定时任务同时触发，已提交或完成的请求不重复提交微信。
        foreach ($profitsharing->profitsharingRows() as $row) {
            if (in_array((int)$row->status, [1, 2], true)) {
                return true;
            }
        }
        $this->ensureDeliveryProfitsharing($profitsharing);
        if (!$this->deliveryProfitsharingReady($profitsharing)) {
            return false;
        }
        // 微信分账为异步处理，创建后默认进入状态查询队列。
        $status = 2;
        $error_msg = '';
        $flag = true;

        if ($profitsharing->is_combine == 2) {
            $server = new Pay('partner');
        } else {
            $server = new Pay('combine');
        }
        try {
            // 分账表现在是一行一个对象，先汇总同一 profitsharing_sn 的待分金额。
            if (bccomp($profitsharing->getProfitsharingAmount(), '0', 2) > 0) {
                // 分账并解冻
                $res = $server->profitsharingOrder($profitsharing->getProfitsharingParmas($profitsharing->is_combine), true);
            } else {
                // 直接解冻
                $res = $server->profitsharingFinishOrder($profitsharing->getProfitsharingFinishParmas($profitsharing->is_combine));
            }
            $res = $this->normalizeProfitsharingResult($res);
            $state = strtoupper((string)($res['state'] ?? $res['profit_sharing_state'] ?? 'PROCESSING'));
            if (in_array($state, ['FINISHED', 'SUCCESS'], true)) {
                $profitsharing->profitsharing_time = date('Y-m-d H:i:s');
                $status = 1;
            } elseif (in_array($state, ['FAILED', 'FAIL', 'CLOSED'], true)) {
                $status = -2;
                $error_msg = (string)($res['message'] ?? $res['error_message'] ?? '微信分账失败');
                $flag = false;
            }
        } catch (\Exception $e) {
            // 捕获异常，更新状态变量为失败
            $status = -2;
            $error_msg = $e->getMessage();
            $flag = false;
        }

        $this->updateProfitsharingGroup($profitsharing, $status, $error_msg);

        if ($status === 1) {
            $this->syncDeliverySettlement($profitsharing);
        }

        return $flag;
    }

    /**
     * 关闭同一分账批次的全部对象行，防止全额退款后仍有对象进入自动分账。
     * @param StoreOrderProfitsharing $profitsharing 分账批次中的任一记录
     * @return void
     */
    protected function closeProfitsharingRows(StoreOrderProfitsharing $profitsharing): void
    {
        foreach ($profitsharing->profitsharingRows() as $row) {
            if (
                (int)$row->status === -1
                && bccomp((string)$row->profitsharing_refund, (string)$row->profitsharing_price, 2) >= 0
            ) {
                continue;
            }
            $row->profitsharing_refund = $row->profitsharing_price;
            $row->status = -1;
            $row->error_msg = $row->error_msg ?: '订单已退款，未提交的分账已关闭';
            $row->save();
        }
    }

    public function profitsharingStatus(StoreOrderProfitsharing $profitsharing)
    {
        if ($profitsharing->order && (int)$profitsharing->order->status === -1) {
            $this->closeProfitsharingRows($profitsharing);
            return false;
        }
        $services = new Pay($profitsharing->is_combine == 1 ? 'combine' : 'partner');
        $res = $this->normalizeProfitsharingResult($services->profitsharingStatus($profitsharing));
        $state = strtoupper((string)($res['state'] ?? $res['profit_sharing_state'] ?? ''));
        if (in_array($state, ['FINISHED', 'SUCCESS'], true)) {
            $this->updateProfitsharingGroup($profitsharing, 1, '');
            $this->syncDeliverySettlement($profitsharing);
        } elseif (in_array($state, ['FAILED', 'FAIL', 'CLOSED'], true)) {
            $this->updateProfitsharingGroup(
                $profitsharing,
                -2,
                (string)($res['message'] ?? $res['error_message'] ?? '微信分账失败')
            );
        }
    }

    /** 根据微信分账通知同步本地状态，重复通知保持幂等。 */
    public function syncProfitsharingNotify(array $data): bool
    {
        $outOrderNo = (string)($data['out_order_no']
            ?? $data['outOrderNo']
            ?? ($data['resource']['out_order_no'] ?? ''));
        if ($outOrderNo === '') {
            return false;
        }
        $profitsharing = $this->dao->getWhere(['profitsharing_sn' => $outOrderNo]);
        if (!$profitsharing) {
            return false;
        }
        if ($profitsharing->order && (int)$profitsharing->order->status === -1) {
            $this->closeProfitsharingRows($profitsharing);
            return true;
        }
        $state = strtoupper((string)($data['state'] ?? $data['profit_sharing_state'] ?? ''));
        if ($state === 'FINISHED' || $state === 'SUCCESS') {
            $this->updateProfitsharingGroup($profitsharing, 1, '');
            $this->syncDeliverySettlement($profitsharing);
            return true;
        }
        if (in_array($state, ['FAILED', 'FAIL', 'CLOSED'], true)) {
            $this->updateProfitsharingGroup(
                $profitsharing,
                -2,
                (string)($data['fail_reason'] ?? $data['message'] ?? '微信分账失败')
            );
        }
        return true;
    }

    protected function deliverySettlementStatus(StoreOrderProfitsharing $profitsharing): int
    {
        foreach ($profitsharing->profitsharingRows() as $row) {
            if (
                $row->object_type !== self::OBJECT_TYPE_DELIVERY
                || (int)$row->status === -1
                || bccomp(
                    bcsub((string)$row->profitsharing_price, (string)$row->profitsharing_refund, 2),
                    '0',
                    2
                ) <= 0
            ) {
                continue;
            }
            return (int)$row->settlement_type === 1
                ? DeliveryServiceBillRepository::SETTLEMENT_PERSONAL
                : DeliveryServiceBillRepository::SETTLEMENT_PLATFORM;
        }
        return DeliveryServiceBillRepository::SETTLEMENT_PLATFORM;
    }

    protected function updateProfitsharingGroup(StoreOrderProfitsharing $profitsharing, int $status, string $errorMsg): void
    {
        $time = $status === 1 ? date('Y-m-d H:i:s') : null;
        foreach ($profitsharing->profitsharingRows() as $row) {
            // 已全额退款的对象保持退款状态，不能被同一分账单的异步回调覆盖为成功或失败。
            if ((int)$row->status === -1) {
                continue;
            }
            $row->status = $status;
            $row->error_msg = $errorMsg;
            if ($time) {
                $row->profitsharing_time = $row->profitsharing_time ?: $time;
            }
            $row->save();
        }
    }

    protected function syncDeliverySettlement(StoreOrderProfitsharing $profitsharing): void
    {
        foreach ($profitsharing->profitsharingRows() as $row) {
            if (
                $row->object_type !== self::OBJECT_TYPE_DELIVERY
                || (int)$row->status === -1
                || bccomp(
                    bcsub((string)$row->profitsharing_price, (string)$row->profitsharing_refund, 2),
                    '0',
                    2
                ) <= 0
            ) {
                continue;
            }
            app()->make(DeliveryServiceBillRepository::class)
                ->syncProfitsharingSettlement(
                    (int)$row->profitsharing_id,
                    $this->deliverySettlementStatus($profitsharing)
                );
        }
    }

    /** 兼容旧支付驱动和 Qinii 原始分账响应的返回层级。 */
    protected function normalizeProfitsharingResult($result): array
    {
        $result = is_array($result) ? $result : [];
        if (isset($result['config']) && is_array($result['config'])) {
            return $result['config'];
        }
        return $result;
    }

}
