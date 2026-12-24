<?php
// +----------------------------------------------------------------------
// | 每食达二开：担保交易两段式订单仓库（D-393 规划 D1/D4，D-403 落地）
// | 流程：买家提交订单（阶段1 待卖家定价）→ 卖家定运费+附加费（阶段2 待买家确认）
// |       → 买家确认金额（阶段3 已确认）→ 支付（pay 入口按阶段拦截）
// | 设计取舍：旁路加列 + 旁路仓库直接 Db 操作，不覆写 CRMEB 订单仓库核心逻辑；
// |   支付拦截与建单打点各只在核心注入 1 行调用。
// | 金额口径：goods_amount = pay_price - pay_postage（下单时快照）
// |          新 pay_price = goods_amount + 卖家运费 + 附加费；total_postage/pay_postage = 卖家运费
// | 红线：不触碰 cost；不对买家下发商家成本。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\OrderSkuSnapshotService;

use think\facade\Db;
use think\exception\ValidateException;
use app\common\model\delivery\DeliveryStation;

class MeishidaOrderRepository
{
    const STAGE_NONE = 0;     // 无需两段式（历史订单/活动订单）
    const STAGE_SELLER = 1;   // 待卖家定价
    const STAGE_BUYER = 2;    // 待买家确认
    const STAGE_DONE = 3;     // 已确认待支付

    /** 微信系支付方式下标（StoreOrderRepository::PAY_TYPE：1=微信 2=小程序 3=H5 6=微信扫码 8=微信付款码） */
    const WECHAT_PAY_TYPES = [1, 2, 3, 6, 8];

    /** 超时自动取消排除的活动类型：2=预售 3=助力（各有独立超时状态机） */
    const AUTO_CANCEL_EXCLUDE_ACTIVITY = [2, 3];

    /**
     * 超时自动取消纳入的两段式阶段：
     *   0=无需两段式（历史/活动单） 3=已确认待支付（标价单直达支付，B2b 新单基本都在此阶段）
     * 阶段 1/2（待卖家定价/待买家确认）仍由 msd:order-timeout 48h 处理。
     */
    const AUTO_CANCEL_STAGES = [self::STAGE_NONE, self::STAGE_DONE];

    /** 超时自动取消安全排除的支付方式：7=线下支付（待商户确认收款，可能已线下收款，不能按 30min 自动关单） */
    const AUTO_CANCEL_EXCLUDE_PAY_TYPES = [7];

    const STAFF = 'meishida_merchant_staff';

    /**
     * 建单打点（在 v2CreateOrder 成功后调用 1 行），按组单商品决定后续阶段：
     * - 支付联调商品 / 同城平台固定运费 / 全部普通标价商品（P0-2）→ STAGE_DONE（可直接支付）
     * - 含询价商品（is_price_negotiable=1）或活动商品 → STAGE_SELLER（待卖家定价）
     */
    public function initTwoStage(int $groupId): int
    {
        if ($groupId <= 0) return self::STAGE_NONE;
        $now = time();
        // 本组单商品 ID：测试单判定与「标价单直达支付」判定共用，避免重复查询
        $orderIds = Db::name('store_order')->where('group_order_id', $groupId)->column('order_id');
        $pids = $orderIds
            ? array_values(array_unique(array_map('intval', Db::name('store_order_product')->whereIn('order_id', $orderIds)->column('product_id'))))
            : [];

        // 支付联调：msd_pay_test_pids（逗号分隔商品ID）内的商品整单跳过卖家定价，直接可支付
        $testPids = array_values(array_filter(array_map('intval', explode(',', (string)systemConfig('msd_pay_test_pids')))));
        if ($testPids) {
            if ($pids && !array_diff($pids, $testPids)) {
                Db::name('store_group_order')->where('group_order_id', $groupId)->update([
                    'msd_trade_stage' => self::STAGE_NONE,
                    'msd_stage_time' => $now,
                ]);
                Db::name('store_order')->where('group_order_id', $groupId)->update([
                    'msd_trade_stage' => self::STAGE_NONE,
                    'msd_quoted' => 1,
                    'msd_stage_time' => $now,
                ]);
                return self::STAGE_NONE;
            }
        }

        // O-40：同城平台固定运费（全部子单 city_delivery_type=3）无需卖家定价，直接待支付
        $cityRows = Db::name('store_order')->where('group_order_id', $groupId)
            ->field('order_id,city_delivery_type')->select()->toArray();
        $allPlatformCity = !empty($cityRows);
        foreach ($cityRows as $row) {
            if ((int)$row['city_delivery_type'] !== DeliveryStation::TYPE_PLATFORM) {
                $allPlatformCity = false;
                break;
            }
        }
        if ($allPlatformCity) {
            Db::name('store_group_order')->where('group_order_id', $groupId)->update([
                'msd_trade_stage' => self::STAGE_DONE,
                'msd_stage_time' => $now,
            ]);
            Db::name('store_order')->where('group_order_id', $groupId)->update([
                'msd_trade_stage' => self::STAGE_DONE,
                'msd_quoted' => 1,
                'msd_stage_time' => $now,
            ]);
            return self::STAGE_DONE;
        }

        // P0-2 标价单直达支付：全部商品均为普通标价商品（product_type=0 且 is_price_negotiable=0）
        // → 价格已按客户类型档位价在 check/下单时冻结，无需卖家再定价，直接进入「已确认待支付」
        if ($pids) {
            $products = Db::name('store_product')->whereIn('product_id', $pids)
                ->field('product_id,product_type,is_price_negotiable')->select()->toArray();
            $allFixed = count($products) === count($pids);
            if ($allFixed) {
                foreach ($products as $productRow) {
                    if ((int)$productRow['product_type'] !== 0 || (int)$productRow['is_price_negotiable'] !== 0) {
                        $allFixed = false;
                        break;
                    }
                }
            }
            if ($allFixed) {
                // 直接返回 STAGE_DONE，后面的「待卖家定价」默认分支不再执行（防覆盖）
                Db::name('store_group_order')->where('group_order_id', $groupId)->update([
                    'msd_trade_stage' => self::STAGE_DONE,
                    'msd_stage_time' => $now,
                ]);
                Db::name('store_order')->where('group_order_id', $groupId)->update([
                    'msd_trade_stage' => self::STAGE_DONE,
                    'msd_quoted' => 1,
                    'msd_stage_time' => $now,
                ]);
                return self::STAGE_DONE;
            }
        }

        Db::name('store_group_order')->where('group_order_id', $groupId)->update([
            'msd_trade_stage' => self::STAGE_SELLER,
            'msd_stage_time' => $now,
        ]);
        Db::name('store_order')->where('group_order_id', $groupId)->update([
            'msd_trade_stage' => self::STAGE_SELLER,
            'msd_quoted' => 0,
            'msd_stage_time' => $now,
        ]);
        return self::STAGE_SELLER;
    }

    /** 商家待定价订单（B 侧列表）：绑定商家 → 未支付、未定价子单 */
    public function sellerPending(int $merId, int $page, int $limit): array
    {
        if ($merId <= 0) throw new ValidateException('仅认证品牌可查看');
        $q = Db::name('store_order')
            ->where('mer_id', $merId)
            ->where('paid', 0)
            ->where('is_del', 0)
            ->where('is_system_del', 0)
            ->where('status', 0)
            ->where('msd_quoted', 0)
            ->where('msd_trade_stage', self::STAGE_SELLER);
        $count = $q->count();
        $list = Db::name('store_order')
            ->where('mer_id', $merId)
            ->where('paid', 0)
            ->where('is_del', 0)
            ->where('is_system_del', 0)
            ->where('status', 0)
            ->where('msd_quoted', 0)
            ->where('msd_trade_stage', self::STAGE_SELLER)
            ->field('order_id,group_order_id,order_sn,total_num,total_price,total_postage,pay_price,real_name,user_phone,user_address,remark,create_time')
            ->order('order_id DESC')
            ->page($page, $limit)
            ->select()->toArray();
        foreach ($list as &$row) {
            $row['goods_amount'] = $this->goodsAmount((float)$row['pay_price'], (float)$row['total_postage']);
            $row['create_time_text'] = $row['create_time'] ? date('Y-m-d H:i', strtotime((string)$row['create_time'])) : '';
            // 订单商品无 product_name 列：名称/图取 cart_info 快照（下单时冻结，防商品改名）
            $items = Db::name('store_order_product')
                ->where('order_id', (int)$row['order_id'])
                ->field('product_id,product_num,product_price,cart_info')
                ->select()->toArray();
            $row['products'] = [];
            foreach ($items as $it) {
                $snap = json_decode((string)($it['cart_info'] ?? ''), true) ?: [];
                $p = $snap['product'] ?? [];
                $pa = $snap['productAttr'] ?? [];
                $skuUnit = OrderSkuSnapshotService::resolve($snap, (int)$it['product_id']);
                $row['products'][] = [
                    'product_id' => (int)$it['product_id'],
                    'product_name' => (string)($p['store_name'] ?? '商品'),
                    'product_image' => (string)($p['image'] ?? ''),
                    'sku' => (string)($pa['sku'] ?? ''),
                    'unit' => $skuUnit['unit'],
                    'box_spec' => $skuUnit['box_spec'],
                    'product_num' => $it['product_num'],
                    'product_price' => $it['product_price'],
                ];
            }
        }
        unset($row);
        return compact('count', 'list');
    }

    /**
     * 商家订单只读列表（2026-12-14 低成本修正 ②）：本店已支付订单，含同城单
     * filter=all（全部已支付）| ship（待发货 status=0）| city（同城单 order_type=2）
     * 只读：不提供发货/改价动作；同城平台单由平台统一履约，商户只备货送仓。
     */
    public function sellerOrders(int $merId, string $filter, int $page, int $limit): array
    {
        if ($merId <= 0) throw new ValidateException('仅认证品牌可查看');
        $filter = in_array($filter, ['all', 'ship', 'city'], true) ? $filter : 'all';
        $build = function () use ($merId, $filter) {
            $q = Db::name('store_order')
                ->where('mer_id', $merId)
                ->where('paid', 1)
                ->where('is_del', 0)
                ->where('is_system_del', 0);
            if ($filter === 'ship') {
                $q->where('status', 0);
            } elseif ($filter === 'city') {
                $q->where('order_type', 2);
            }
            return $q;
        };
        $count = (int)$build()->count();
        $rows = $build()
            ->field('order_id,group_order_id,order_sn,order_type,city_delivery_type,merchant_take_id,total_num,pay_price,status,real_name,user_phone,user_address,remark,create_time,pay_time')
            ->order('order_id DESC')
            ->page($page, $limit)
            ->select()->toArray();
        $statusMap = ['-1' => '已退款', '0' => '待发货', '1' => '待收货', '2' => '待评价', '3' => '已完成', '10' => '待付尾款', '11' => '已关闭'];
        $list = [];
        foreach ($rows as $row) {
            $cityType = (int)($row['city_delivery_type'] ?? 0);
            $isCity = ((int)$row['order_type'] === 2 || $cityType > 0) ? 1 : 0;
            $mode = '快递发货';
            if ($cityType === DeliveryStation::TYPE_PLATFORM) {
                $mode = '平台配送（南宁邮政同城专送）';
            } elseif ($cityType > 0 || (int)$row['order_type'] === 2) {
                $mode = '同城配送';
            } elseif ((int)($row['merchant_take_id'] ?? 0) > 0) {
                $mode = '自配送';
            }
            $status = (int)$row['status'];
            $statusText = $statusMap[(string)$status] ?? '处理中';
            $shipNote = '';
            if ($status === 0) {
                $shipNote = $cityType === DeliveryStation::TYPE_PLATFORM
                    ? '同城订单由平台统一分拣交邮政，商户无需点发货；请按时备货送仓。'
                    : ($isCity ? '同城配送订单由商户自行配送，请在配送单处理。' : '请在 PC 商家管理后台「订单管理」处理发货。');
            }
            $list[] = [
                'order_id' => (int)$row['order_id'],
                'order_sn' => (string)$row['order_sn'],
                'create_time_text' => $row['create_time'] ? date('Y-m-d H:i', strtotime((string)$row['create_time'])) : '',
                'pay_time_text' => !empty($row['pay_time']) ? date('Y-m-d H:i', strtotime((string)$row['pay_time'])) : '',
                'status' => $status,
                'status_text' => $statusText,
                'order_type' => (int)$row['order_type'],
                'city_delivery_type' => $cityType,
                'is_city' => $isCity,
                'delivery_mode' => $mode,
                'ship_note' => $shipNote,
                'total_num' => (int)$row['total_num'],
                'pay_price' => (string)$row['pay_price'],
                'real_name' => (string)$row['real_name'],
                'user_phone' => (string)$row['user_phone'],
                'user_address' => (string)$row['user_address'],
                'remark' => (string)$row['remark'],
            ];
        }
        return ['count' => $count, 'list' => $list, 'filter' => $filter];
    }

    /** 商家定价：运费 + 附加费 + 说明（阶段1/2 可改价，阶段3 锁定） */
    public function sellerQuote(int $uid, int $orderId, $freight, $extra, string $remark): array
    {
        $order = Db::name('store_order')->where('order_id', $orderId)->find();
        if (!$order) throw new ValidateException('订单不存在');
        // F-2（2026-12-20）：判权以「订单自身 mer_id」为权威。
        // 原实现 value('mer_id') 按 uid 取第一行（多店账号恒取 id 最小行 mer46）→ mer43 的单被判「无权操作」，
        // mer46 的单反而放行（跨店改价）。绑定 + 权限都必须在订单所属店上校验。
        $merId = (int)$order['mer_id'];
        $merchantRepo = app()->make(\app\common\repositories\meishida\MerchantProductRepository::class);
        try {
            $merchantRepo->staff($uid, $merId, false);
        } catch (ValidateException $e) {
            throw new ValidateException('无权操作该订单');
        }
        $merchantRepo->staff($uid, $merId, 'order_write');
        if ((int)$order['paid'] === 1) throw new ValidateException('订单已支付，不可改价');

        $freight = round((float)$freight, 2);
        $extra = round((float)$extra, 2);
        if ($freight < 0 || $extra < 0) throw new ValidateException('运费与附加费不能为负');
        if ($freight + $extra > 100000) throw new ValidateException('运费与附加费超出上限');
        $remark = trim($remark);
        if (mb_strlen($remark) > 120) throw new ValidateException('说明不超过 120 字');

        $groupId = (int)$order['group_order_id'];
        $group = Db::name('store_group_order')->where('group_order_id', $groupId)->find();
        if (!$group) throw new ValidateException('订单组不存在');
        $stage = (int)$group['msd_trade_stage'];
        if ($stage === self::STAGE_DONE) throw new ValidateException('买家已确认金额，改价需联系买家重新下单');
        if ((int)$group['paid'] === 1) throw new ValidateException('订单已支付，不可改价');

        $goodsAmount = $this->goodsAmount((float)$order['pay_price'], (float)$order['total_postage']);
        $newPay = round($goodsAmount + $freight + $extra, 2);
        $now = time();

        Db::transaction(function () use ($orderId, $groupId, $freight, $extra, $remark, $newPay, $now) {
            Db::name('store_order')->where('order_id', $orderId)->update([
                'msd_quoted' => 1,
                'msd_seller_freight' => $freight,
                'msd_extra_fee' => $extra,
                'msd_quote_remark' => $remark,
                'total_postage' => $freight,
                'pay_postage' => $freight,
                'pay_price' => $newPay,
                'msd_stage_time' => $now,
            ]);
            $children = Db::name('store_order')->where('group_order_id', $groupId)
                ->field('order_id,msd_quoted,pay_price,total_postage,pay_postage,total_price')
                ->select()->toArray();
            $allQuoted = true;
            $sumPay = 0.0;
            $sumPostage = 0.0;
            foreach ($children as $c) {
                if ((int)$c['msd_quoted'] !== 1) { $allQuoted = false; }
                $sumPay += (float)$c['pay_price'];
                $sumPostage += (float)$c['total_postage'];
            }
            $nextStage = $allQuoted ? self::STAGE_BUYER : self::STAGE_SELLER;
            Db::name('store_group_order')->where('group_order_id', $groupId)->update([
                'pay_price' => round($sumPay, 2),
                'total_postage' => round($sumPostage, 2),
                'pay_postage' => round($sumPostage, 2),
                'msd_trade_stage' => $nextStage,
                'msd_stage_time' => $now,
            ]);
            Db::name('store_order')->where('group_order_id', $groupId)->where('msd_quoted', 1)->update([
                'msd_trade_stage' => $nextStage,
                'msd_stage_time' => $now,
            ]);
        });

        // D-479：卖家定价后 IM 通知买家（文本 + 订单卡；异常内吞不阻断定价）
        app()->make(\app\common\services\meishida\ImMessageService::class)->orderCard(
            $merId,
            (int)$order['uid'],
            $orderId,
            '卖家已定价，请确认订单 ' . (string)$order['order_sn'] . '，应付 ¥' . number_format($newPay, 2, '.', '')
        );

        return $this->stageInfo($groupId);
    }

    /** 买家确认卖家调整后的金额 */
    public function buyerConfirm(int $uid, int $groupId): array
    {
        $group = Db::name('store_group_order')->where('group_order_id', $groupId)->find();
        if (!$group) throw new ValidateException('订单不存在');
        if ((int)$group['uid'] !== $uid) throw new ValidateException('无权操作该订单');
        if ((int)$group['paid'] === 1) throw new ValidateException('订单已支付');
        $stage = (int)$group['msd_trade_stage'];
        if ($stage === self::STAGE_SELLER) throw new ValidateException('卖家尚未完成定价，请稍候');
        if ($stage === self::STAGE_DONE) return $this->stageInfo($groupId);
        if ($stage !== self::STAGE_BUYER) throw new ValidateException('当前订单无需确认');

        $now = time();
        Db::transaction(function () use ($groupId, $now) {
            Db::name('store_group_order')->where('group_order_id', $groupId)->update([
                'msd_trade_stage' => self::STAGE_DONE,
                'msd_stage_time' => $now,
            ]);
            Db::name('store_order')->where('group_order_id', $groupId)->update([
                'msd_trade_stage' => self::STAGE_DONE,
                'msd_stage_time' => $now,
            ]);
        });
        return $this->stageInfo($groupId);
    }

    /** 支付前拦截：未完成两段式的订单禁止支付（groupOrderPay 注入 1 行） */
    public function guardPay(int $groupId): void
    {
        $stage = (int)Db::name('store_group_order')->where('group_order_id', $groupId)->value('msd_trade_stage');
        if ($stage === self::STAGE_SELLER) throw new ValidateException('等待卖家确认运费，暂不可支付');
        if ($stage === self::STAGE_BUYER) throw new ValidateException('请先确认卖家调整后的金额再支付');
    }

    /** 阶段与金额摘要（买家/卖家共用） */
    public function stageInfo(int $groupId): array
    {
        $group = Db::name('store_group_order')->where('group_order_id', $groupId)
            ->field('group_order_id,uid,pay_price,total_postage,pay_postage,paid,msd_trade_stage,msd_stage_time')->find();
        if (!$group) throw new ValidateException('订单不存在');
        $children = Db::name('store_order')->where('group_order_id', $groupId)
            ->field('order_id,mer_id,pay_price,total_postage,msd_quoted,msd_seller_freight,msd_extra_fee,msd_quote_remark,msd_trade_stage')
            ->select()->toArray();
        $stage = (int)$group['msd_trade_stage'];
        $text = [0 => '无需确认', 1 => '待卖家定价', 2 => '待买家确认', 3 => '待支付'][$stage] ?? '未知';
        return [
            'group_order_id' => (int)$group['group_order_id'],
            'trade_stage' => $stage,
            'stage_text' => $text,
            'pay_price' => $group['pay_price'],
            'total_postage' => $group['total_postage'],
            'paid' => (int)$group['paid'],
            'stage_time' => (int)$group['msd_stage_time'],
            'children' => $children,
        ];
    }

    /**
     * F-1/F-2（2026-12-20）订单阶段摘要 —— 带归属校验（修复 IDOR：任意 order_id 可读他人订单金额/阶段）
     *
     * 可见性（fail-closed）：
     *   ① 组单买家本人（group_order.uid == $uid）→ 可见；
     *   ② 该组单下任一子单所属商户的员工（eb_meishida_merchant_staff 有绑定）→ 可见（卖家侧两段式定价/发货要用）；
     *   ③ 其它一律拒绝，且**与「订单不存在」返回完全相同的报文/文案**（不区分不存在与无权，防止遍历探测）。
     *
     * 说明：HTTP 层沿用旧链统一异常信封（ValidateException → 400 同文案），不为此单独改全局 404 映射，
     * 以免影响其它接口契约；安全属性（不可区分、无数据回显）由「同报文」保证。
     */
    public function stageInfoFor(int $groupId, int $uid): array
    {
        if ($groupId <= 0 || $uid <= 0) {
            throw new ValidateException('订单不存在');
        }
        $group = Db::name('store_group_order')->where('group_order_id', $groupId)->find();
        if (!$group) {
            throw new ValidateException('订单不存在');
        }
        if ((int)$group['uid'] !== $uid) {
            $merIds = Db::name('store_order')->where('group_order_id', $groupId)->column('mer_id');
            $merIds = array_values(array_unique(array_filter(array_map('intval', (array)$merIds))));
            $allowed = false;
            $merchantRepo = app()->make(\app\common\repositories\meishida\MerchantProductRepository::class);
            foreach ($merIds as $merId) {
                try {
                    $merchantRepo->staff($uid, (int)$merId, false);
                    $allowed = true;
                    break;
                } catch (\Throwable $e) {
                    // 不属于该店：继续试下一个子单商户；全部不匹配 → 统一按「订单不存在」拒绝
                }
            }
            if (!$allowed) {
                throw new ValidateException('订单不存在');
            }
        }
        return $this->stageInfo($groupId);
    }

    /** 商品金额 = 应付 - 运费（下单快照口径，负值归零） */
    private function goodsAmount(float $payPrice, float $postage): float    {
        $goods = round($payPrice - $postage, 2);
        return $goods > 0 ? $goods : 0.0;
    }

    /** 超时阈值（秒，D-393 拍板 48h；后台可配随 J 运营后台） */
    const TIMEOUT_SECONDS = 172800;

    /**
     * 两段式协商超时（msd:order-timeout）纳入的阶段：1=待卖家定价 2=待买家确认。
     * 阶段 0/3 属「支付等待窗口」，由 msd:order-auto-cancel（未支付 30 分钟）统一处理，
     * 两者阶段集合互斥，避免同一订单被两个定时任务重复关单。
     */
    const TIMEOUT_STAGES = [self::STAGE_SELLER, self::STAGE_BUYER];

    /**
     * D-405 两段式协商超时：阶段 1/2 超 48h 未推进 → 关单
     * 注意：阶段 3（已确认待支付）不在本方法处理范围，支付等待窗口由
     *   msd:order-auto-cancel --minutes=30 负责（与订单页「超时订单将自动关闭」文案一致）。
     * 为什么不用 CRMEB 原生 StoreGroupOrderRepository::cancel：原生只置 is_del 与状态日志，
     * 不回滚下单时已扣的 SKU/商品库存（StoreOrderCreateRepository 建单即 descStock），会漏库存。
     * 本方法在原生口径基础上补：库存回滚（attr_value + product）+ 积分退回 + 状态日志（系统）。
     * @param int $hours 超时小时数（测试可传 0 立即过期）
     * @param int $limit 单次处理上限（防长事务）
     * @return array ['canceled'=>[groupIds], 'failed'=>[[id,msg]], 'scanned'=>n]
     */
    public function cancelTimeoutOrders(int $hours = 48, int $limit = 200): array
    {
        $seconds = max(0, $hours) * 3600;
        $deadline = time() - $seconds;
        $groups = Db::name('store_group_order')
            ->where('paid', 0)
            ->where('is_del', 0)
            ->whereIn('msd_trade_stage', self::TIMEOUT_STAGES)
            ->where('msd_stage_time', '>', 0)
            ->where('msd_stage_time', '<=', $deadline)
            ->order('group_order_id ASC')
            ->limit($limit)
            ->field('group_order_id,uid,integral')
            ->select()->toArray();

        $canceled = [];
        $failed = [];
        foreach ($groups as $g) {
            $gid = (int)$g['group_order_id'];
            try {
                $this->cancelOneGroup($gid, (int)$g['uid'], (int)$g['integral']);
                $canceled[] = $gid;
            } catch (\Throwable $e) {
                $failed[] = [$gid, $e->getMessage()];
            }
        }
        return ['canceled' => $canceled, 'failed' => $failed, 'scanned' => count($groups)];
    }

    // =====================================================================
    // 挂单超时治理（2026-12-13 支付监控批）：
    // 未支付微信单超时自动取消前，必须先查微信侧状态（cmd 内做），
    // 已支付则补单不取消；本仓库只负责「候选选择」与「事务化安全取消」。
    // =====================================================================

    /**
     * 超时取消候选查询构造器
     * 口径：paid=0 且未删除，阶段 0/3，排除预售/助力；超时判定：
     *   - 阶段 0：create_time <= deadline（无两段式，创建即支付窗口）
     *   - 阶段 3：create_time <= deadline 且（stage_time<=0 或 stage_time <= deadline 秒级）
     *     （阶段 3 可能是两段式买家确认后才进入，取「创建」与「进入待支付」双条件更严格）
     * 不再以 pay_type 判渠道（pay_type 不代表真实渠道，由命令侧 resolveOrderChannel 判定），
     * 仅安全排除 7=线下支付待确认单。
     */
    private function autoCancelQuery(int $deadlineTs, string $deadlineStr)
    {
        return Db::name('store_group_order')
            ->where('paid', 0)
            ->where('is_del', 0)
            ->whereIn('msd_trade_stage', self::AUTO_CANCEL_STAGES)
            // activity_type 历史数据可为 NULL（旧订单），NOT IN 对 NULL 结果为 NULL 会漏选：
            // 显式兼容 NULL，仅排除预售(2)/助力(3)
            ->whereRaw('(activity_type IS NULL OR activity_type NOT IN (' . implode(',', self::AUTO_CANCEL_EXCLUDE_ACTIVITY) . '))')
            ->whereNotIn('pay_type', self::AUTO_CANCEL_EXCLUDE_PAY_TYPES)
            ->where(function ($q) use ($deadlineTs, $deadlineStr) {
                // 阶段 0：创建即支付窗口
                $q->where(function ($s0) use ($deadlineStr) {
                    $s0->where('msd_trade_stage', self::STAGE_NONE)
                        ->where('create_time', '<=', $deadlineStr);
                })->whereOr(function ($s3) use ($deadlineTs, $deadlineStr) {
                    // 阶段 3：创建需超时，且「进入待支付」也需超时（stage_time 秒级时间戳，无时区问题）
                    $s3->where('msd_trade_stage', self::STAGE_DONE)
                        ->where('create_time', '<=', $deadlineStr)
                        ->where('msd_stage_time', '<=', $deadlineTs);
                });
            });
    }

    /**
     * 选择超时取消候选（只读；dry-run 与实跑共用）
     * @param int $minutes 超时分钟数（创建时间早于 now-minutes）
     * @param int $limit 单次上限
     * @param bool $withSql 是否返回命中 SQL（dry-run 报告用）
     * @return array{rows:array,sql:string,total:int,deadline:string,pay_types:array,exclude_stage:array}
     */
    public function selectAutoCancelCandidates(int $minutes, int $limit = 200, bool $withSql = false): array
    {
        $minutes = max(1, $minutes);
        $limit = max(1, $limit);
        $deadlineTs = time() - $minutes * 60;
        $deadline = date('Y-m-d H:i:s', $deadlineTs);

        $total = (int)$this->autoCancelQuery($deadlineTs, $deadline)->count();
        $rows = $this->autoCancelQuery($deadlineTs, $deadline)
            ->field('group_order_id,group_order_sn,uid,pay_type,pay_price,integral,msd_trade_stage,msd_stage_time,create_time')
            ->order('group_order_id ASC')
            ->limit($limit)
            ->select()->toArray();
        $sql = '';
        if ($withSql) {
            $sql = (string)$this->autoCancelQuery($deadlineTs, $deadline)
                ->field('group_order_id,group_order_sn,uid,pay_type,pay_price,integral,msd_trade_stage,msd_stage_time,create_time')
                ->order('group_order_id ASC')
                ->limit($limit)
                ->fetchSql(true)
                ->select();
        }
        return [
            'rows' => $rows,
            'sql' => $sql,
            'total' => $total,
            'deadline' => $deadline,
            'minutes' => $minutes,
            'stages' => self::AUTO_CANCEL_STAGES,
            'exclude_pay_types' => self::AUTO_CANCEL_EXCLUDE_PAY_TYPES,
            'exclude_activity_types' => self::AUTO_CANCEL_EXCLUDE_ACTIVITY,
        ];
    }

    /**
     * 系统超时关单（事务 + 幂等）：微信二次查单确认未支付后才调用。
     * 与买家取消同口径：库存回滚 + 优惠券/积分退回 + 系统状态流水 + 金币抵扣退回钩子。
     * @return array{canceled:bool,reason:string,group_order_id:int,group_order_sn:string}
     * @throws ValidateException 状态已变化（已支付/已取消）
     */
    public function systemCancelUnpaidGroup(int $groupId, string $message = '订单超时未支付，系统自动关闭'): array
    {
        $group = Db::name('store_group_order')->where('group_order_id', $groupId)->find();
        if (!$group) {
            throw new ValidateException('订单不存在');
        }
        if ((int)$group['paid'] === 1) {
            return ['canceled' => false, 'reason' => 'paid', 'group_order_id' => $groupId, 'group_order_sn' => (string)$group['group_order_sn']];
        }
        if ((int)$group['is_del'] === 1) {
            return ['canceled' => false, 'reason' => 'already_cancelled', 'group_order_id' => $groupId, 'group_order_sn' => (string)$group['group_order_sn']];
        }
        $this->cancelOneGroup($groupId, (int)$group['uid'], (int)$group['integral'], $message);
        // D-764：金币订单抵扣退回钩子（与原生 StoreGroupOrderRepository::cancel 同口径）
        event('order.cancel', ['groupOrder' => $group]);
        return ['canceled' => true, 'reason' => 'ok', 'group_order_id' => $groupId, 'group_order_sn' => (string)$group['group_order_sn']];
    }

    /**
     * 买家取消订单（仅未支付：paid=0 且 status=0；按组单整单取消）
     *
     * 取消态采用 CRMEB 口径 is_del=1（OrderStatus 注释：is_del = 1 已取消），不写 status=-1：
     * status=-1 在 CRMEB 表示「已退款」由退款链路写入，未支付单写 -1 会污染售后退款判断。
     * 复用超时关单 cancelOneGroup：库存回滚 + 积分/优惠券退回 + 取消流水；另补金币抵扣退回事件（D-764）。
     *
     * @param int $uid 买家 uid
     * @param int $orderId 子单 order_id（兼容传组单 group_order_id）
     */
    public function buyerCancel(int $uid, int $orderId): array
    {
        [$order, $groupId, $group] = $this->resolveBuyerOrder($uid, $orderId);
        $orderId = (int)$order['order_id'];
        $data = ['order_id' => $orderId, 'group_order_id' => $groupId];

        // 幂等：已取消（is_del=1）直接返回成功
        if ((int)$group['is_del'] === 1 || (int)$order['is_del'] === 1) {
            return $data + ['status_text' => '已取消'];
        }
        if ((int)$group['paid'] === 1 || (int)$order['paid'] === 1 || (int)$order['status'] !== 0) {
            throw new ValidateException('订单已支付或已进入履约，不可取消');
        }

        $this->cancelOneGroup($groupId, $uid, (int)$group['integral'], '买家取消订单', true);
        // D-764：金币订单抵扣退回钩子（与原生 StoreGroupOrderRepository::cancel 同口径）
        event('order.cancel', ['groupOrder' => $group]);
        return $data + ['status_text' => '已取消'];
    }

    /**
     * 买家删除订单（逻辑删除 is_del=1）：仅终态允许
     *
     * 已完成（paid=1 且 status=3）复用原生 StoreOrderRepository::userDel（写删除流水，已完成不回滚库存）；
     * 已退款/尾款超时（status -1 / 11）直接软删并写流水，不复用原生 userDel：
     * 原生 delOrder 对 status!=3 会整单回补库存，已退款订单会被二次加库存。
     * 已取消（is_del=1）幂等返回成功。
     *
     * @param int $uid 买家 uid
     * @param int $orderId 子单 order_id（兼容传组单 group_order_id）
     */
    public function buyerDelete(int $uid, int $orderId): array
    {
        [$order, $groupId] = $this->resolveBuyerOrder($uid, $orderId);
        $orderId = (int)$order['order_id'];
        $data = ['order_id' => $orderId, 'group_order_id' => $groupId];

        // 幂等：已取消/已删除
        if ((int)$order['is_del'] === 1) {
            return $data + ['is_del' => 1];
        }
        $paid = (int)$order['paid'];
        $status = (int)$order['status'];
        if ($paid === 1 && $status === 3) {
            app()->make(\app\common\repositories\store\order\StoreOrderRepository::class)->userDel($orderId, $uid);
            return $data + ['is_del' => 1];
        }
        if (in_array($status, [-1, 11], true)) {
            $statusRepo = app()->make(\app\common\repositories\store\order\StoreOrderStatusRepository::class);
            Db::transaction(function () use ($order, $orderId, $uid, $statusRepo) {
                Db::name('store_order')->where('order_id', $orderId)->update(['is_del' => 1]);
                $statusRepo->createUserLog($uid, [
                    'order_id' => $orderId,
                    'order_sn' => $order['order_sn'],
                    'type' => $statusRepo::TYPE_ORDER,
                    'change_message' => '订单删除',
                    'change_type' => $statusRepo::ORDER_STATUS_DELETE,
                ]);
            });
            return $data + ['is_del' => 1];
        }
        throw new ValidateException('当前订单状态不可删除');
    }

    /**
     * 买家订单定位：优先按子单 order_id，兼容前端传组单 group_order_id；校验订单归属。
     *
     * @return array [子单行, 组单ID, 组单行]
     */
    private function resolveBuyerOrder(int $uid, int $orderId): array
    {
        $order = Db::name('store_order')->where('order_id', $orderId)->find();
        if ($order) {
            if ((int)$order['uid'] !== $uid) throw new ValidateException('无权操作该订单');
            $groupId = (int)$order['group_order_id'];
        } else {
            // 兼容传组单 group_order_id
            $group = Db::name('store_group_order')->where('group_order_id', $orderId)->where('uid', $uid)->find();
            if (!$group) throw new ValidateException('订单不存在');
            $groupId = $orderId;
            $order = Db::name('store_order')->where('group_order_id', $groupId)->where('uid', $uid)->find();
            if (!$order) throw new ValidateException('订单不存在');
        }
        $group = Db::name('store_group_order')->where('group_order_id', $groupId)->find();
        if (!$group) throw new ValidateException('订单不存在');
        if ((int)$group['uid'] !== $uid) throw new ValidateException('无权操作该订单');
        return [$order, $groupId, $group];
    }

    /**
     * 单个组单关单（事务：库存回滚 + 积分/优惠券退回 + 软删 + 状态日志）
     *
     * @param string $message 取消流水文案
     * @param bool $byUser 是否买家主动取消（决定流水操作者口径）
     */
    private function cancelOneGroup(int $groupId, int $uid, int $integral, string $message = '超时未确认/未支付，系统自动关闭', bool $byUser = false): void
    {
        $attrDao = app()->make(\app\common\dao\store\product\ProductAttrValueDao::class);
        $productDao = app()->make(\app\common\dao\store\product\ProductDao::class);
        $statusRepo = app()->make(\app\common\repositories\store\order\StoreOrderStatusRepository::class);

        Db::transaction(function () use ($groupId, $uid, $integral, $message, $byUser, $attrDao, $productDao, $statusRepo) {
            // 取消前抢占：仅 paid=0 且未删除的组单可被本次关单处理。
            // 与支付回调并发时，支付事务先提交 paid=1 → 本 UPDATE 影响 0 行 → 抛错回滚，
            // 防止「库存已回补 + 订单已取消」但实际已支付的不一致状态。
            $claimedGroup = Db::name('store_group_order')
                ->where('group_order_id', $groupId)
                ->where('paid', 0)
                ->where('is_del', 0)
                ->update([
                    'is_del' => 1,
                    'msd_trade_stage' => self::STAGE_NONE,
                    'msd_stage_time' => time(),
                ]);
            if ($claimedGroup <= 0) {
                throw new ValidateException('订单状态已变化（已支付或已取消），本次取消中止');
            }
            $orders = Db::name('store_order')
                ->where('group_order_id', $groupId)
                ->where('is_del', 0)
                ->field('order_id,order_sn,uid,coupon_id')
                ->select()->toArray();
            $logs = [];
            $couponIds = [];
            $groupCouponId = (string)Db::name('store_group_order')->where('group_order_id', $groupId)->value('coupon_id');
            if ($groupCouponId !== '') $couponIds[] = $groupCouponId;
            foreach ($orders as $o) {
                // 抢占取消：仅当子单仍未删除时由本次关单处理，防止并发/重复取消重复回补库存
                $claimed = Db::name('store_order')->where('order_id', (int)$o['order_id'])->where('is_del', 0)
                    ->update([
                        'is_del' => 1,
                        'msd_trade_stage' => self::STAGE_NONE,
                        'msd_stage_time' => time(),
                    ]);
                if ($claimed <= 0) continue;
                // 库存回滚（下单时扣过：SKU + 商品两处）
                $items = Db::name('store_order_product')
                    ->where('order_id', (int)$o['order_id'])
                    ->field('product_id,product_num,cart_info')
                    ->select()->toArray();
                foreach ($items as $it) {
                    $snap = json_decode((string)($it['cart_info'] ?? ''), true) ?: [];
                    $pa = $snap['productAttr'] ?? [];
                    $num = (int)$it['product_num'];
                    $pid = (int)$it['product_id'];
                    if ($num <= 0 || $pid <= 0) continue;
                    $unique = (string)($pa['unique'] ?? '');
                    if ($unique !== '') $attrDao->incStock($pid, $unique, $num);
                    $productDao->incStock($pid, $num);
                }
                if ((string)($o['coupon_id'] ?? '') !== '') {
                    $couponIds = array_merge($couponIds, explode(',', (string)$o['coupon_id']));
                }
                $logs[] = [
                    'order_id' => (int)$o['order_id'],
                    'order_sn' => $o['order_sn'],
                    'type' => $statusRepo::TYPE_ORDER,
                    'change_message' => $message,
                    'change_type' => $statusRepo::ORDER_STATUS_CANCEL,
                    'uid' => $byUser ? $uid : 0,
                    'nickname' => $byUser ? '买家' : '系统',
                    'user_type' => $byUser ? $statusRepo::U_TYPE_USER : $statusRepo::U_TYPE_SYSTEM,
                ];
            }
            // 优惠券退回（与原生 CancelGroupOrderJob 同口径：置回未使用）
            $couponIds = array_values(array_unique(array_filter(array_map('trim', $couponIds))));
            if ($couponIds) {
                app()->make(\app\common\repositories\store\coupon\StoreCouponUserRepository::class)->updates($couponIds, ['status' => 0]);
            }
            // 积分退回（与原生 cancel 同口径）
            if ($integral > 0) {
                $userRepo = app()->make(\app\common\repositories\user\UserRepository::class);
                $userRepo->update($uid, ['integral' => Db::raw('integral+' . $integral)]);
                app()->make(\app\common\repositories\user\UserBillRepository::class)->incBill($uid, 'integral', 'cancel', [
                    'link_id' => $groupId,
                    'status' => 1,
                    'title' => '退回金币',
                    'number' => $integral,
                    'mark' => ($byUser ? '取消订单，退回' : '订单超时自动关闭，退回') . $integral . '金币',
                    'balance' => $userRepo->get($uid)->integral,
                ]);
            }
            if ($logs) $statusRepo->batchCreateLog($logs);
        });
    }
}
