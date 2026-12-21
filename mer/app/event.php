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

// 事件定义文件
return [
    'bind' => [],

    'listen' => [
        'AppInit' => [],
        'HttpRun' => [],
        'HttpEnd' => [],
        'LogLevel' => [],
        'LogWrite' => [],
        'swoole.task' => [\crmeb\listens\SwooleTaskListen::class],
        // D-764：金币订单抵扣/返币钩子
        'order.take' => [\app\listener\meishida\OrderCoinTakeListener::class, \app\listener\meishida\OrderReceivedNotifyListener::class],
        'order.cancel' => [\app\listener\meishida\OrderCoinCancelListener::class],
        'order.refundAll' => [\app\listener\meishida\OrderCoinRefundListener::class],
        'swoole.init' => [
            \crmeb\listens\InitSwooleLockListen::class
        ],
        'swoole.workerStart' => [
            \app\webscoket\SwooleWorkerStart::class,
            \crmeb\listens\CreateTimerListen::class,
        ],
        'swoole.workerExit' => [\crmeb\listens\SwooleWorkerExitListen::class],
        'swoole.workerError' => [\crmeb\listens\SwooleWorkerExitListen::class],
        'swoole.workerStop' => [\crmeb\listens\SwooleWorkerExitListen::class],
        'create_timer' => env('INSTALLED', false) ? [
            /**
             * 这里存在的事件是有执行的，可根据需求适当关闭调整等；
             * 如果这里不存在，但是代码逻辑中存在的定义事件，为：预留事件，就是没有实际的事件方法；是为了给需要二开，但是又不想修改源代码预留的；不用可以忽略。
             */

            //自动分账
            \crmeb\listens\AutoOrderProfitsharingListen::class,
            \crmeb\listens\AutoOrderProfitsharingStatusListen::class,
            //自动收货，用户未确认收货，超过15天未确认收货，自动确认收货
            \crmeb\listens\AuthTakeOrderListen::class,
            //取消订单，未支付的订单自动取消
            \crmeb\listens\AutoCancelGroupOrderListen::class,
            // 取消预售订单，自动取消
            \crmeb\listens\AuthCancelPresellOrderListen::class,
            // 自动解冻佣金
            \crmeb\listens\AutoUnLockBrokerageListen::class,
            // 自动发送短信提醒用户支付 10分钟未支付提醒
            \crmeb\listens\AutoSendPayOrderSmsListen::class,
            //自动同步短信状态
            // D-542：生产 Swoole 未编译 --enable-openssl，云信 HTTPS 每 5 分钟报错；短信未启用期间关闭该定时器
            // \crmeb\listens\SyncSmsResultCodeListen::class,
            // 自动同步直播间状态，直播间同步监听，未开启可删除次行
            // \crmeb\listens\SyncBroadcastStatusListen::class,
            //商户长时间未处理退款订单，自动退款
            \crmeb\listens\RefundOrderAgreeListen::class,
            // 自动检测秒杀商品状态
            \crmeb\listens\SeckillTImeCheckListen::class,
            // 自动评价商品
            \crmeb\listens\AutoOrderReplyListen::class,
            // 预售商品状态检测
            \crmeb\listens\ProductPresellStatusListen::class,
            //检测拼团状态，团队是否成功和超时等
            \crmeb\listens\ProductGroupStatusCheckListen::class,
            //同步分销员状态
            \crmeb\listens\SyncSpreadStatusListen::class,
            // 保障服务使用数量统计
            \crmeb\listens\GuaranteeCountListen::class,
            // 自动解冻积分
            \crmeb\listens\AutoUnLockIntegralListen::class,
            // 自动清空积分
            \crmeb\listens\AutoClearIntegralListen::class,
            // 自动分账，商户入驻申请状态同步
            \crmeb\listens\MerchantApplyMentsCheckListen::class,
             //\crmeb\listens\MerchantApplyMentsRatekListen::class,
            // 自动解冻商户金额
            \crmeb\listens\AutoUnlockMerchantMoneyListen::class,
            // 自动同步社区话题热度
             \crmeb\listens\SumCountListen::class,
            // 同步热卖排行商品
            \crmeb\listens\SyncHotRankingListen::class,
            // 检测活动状态（氛围图/活动边框/系统表单）
            \crmeb\listens\AuthCancelActivityListen::class,
            // 自动关闭用户到期付费会员
            \crmeb\listens\CloseUserSvipListen::class,
             // 自动发送付费会员优惠券
            \crmeb\listens\SendSvipCouponListen::class,
             // 自动同步商户保证金状态
            \crmeb\listens\SyncMerchantMarginStatusListen::class,
            // 检查队列状态
            \crmeb\listens\SyncQueueStatusListen::class,
            // 定时上下架监听
            \crmeb\listens\AutoUpDownShelvesListen::class,
             // 代客下单扫码枪支付订单结果查询
            \crmeb\listens\pay\BarCodePayStatusListen::class,
            //次卡过期监听
            \crmeb\listens\ValidateCardEndTimeListen::class,
            //重试购物金退款中的订单，兼容支付宝无退款回调场景
            \crmeb\listens\RetryMerchantShoppingCreditsRefundListen::class,
            //补发失败的店铺会员入会和升级优惠券
            \crmeb\listens\RetryMerchantMemberLevelRewardListen::class
        ] : [],
        // 支付相关回调 处理逻辑
        'pay_success_user_recharge' => [\crmeb\listens\pay\UserRechargeSuccessListen::class],
        'pay_success_merchant_shopping_credits' => [\crmeb\listens\pay\MerchantShoppingCreditsSuccessListen::class],
        'pay.refunded.notify' => [\crmeb\listens\pay\MerchantShoppingCreditsRefundListen::class],
        'pay_success_user_order' => [\crmeb\listens\pay\UserOrderSuccessListen::class],
        'pay_success_presell' => [\crmeb\listens\pay\PresellPaySuccessListen::class],
        'pay_success_order' => [\crmeb\listens\pay\OrderPaySuccessListen::class],
        'pay_success_meal' => [\crmeb\listens\pay\MealSuccessListen::class],
        // 角色7 P1-2：社区团购团订单支付成功（attach=groupbuy）→ 幂等置已支付
        'pay_success_groupbuy' => [\app\listener\meishida\GroupBuyPaySuccessListener::class],
        // 商家转帐到零钱状态处理事件
        'company_extract_status' => [\crmeb\listens\CompanyExtractStatusListen::class, \crmeb\listens\MeishidaWithdrawPayListen::class],
        // 小程序发货管理事件
        'mini_order_shipping' => [\crmeb\listens\MiniOrderShippingListen::class],
        //数据大屏
        'data.screen.send' =>[\crmeb\listens\DataScreenListen::class],
        //操作日志
        'create_operate_log' => [\crmeb\listens\CreateOperateLogListen::class],
        // D-574 M1-B 建单归因（每食达推广分享）
        'order.create' => [\crmeb\listens\MeishidaPromoterAttributionListen::class],
        // 每食达：支付成功即落分润快照（角色链路点火；异常内吞，不影响支付）
        'order.paySuccess' => [\app\listener\meishida\OrderProfitSettleListener::class, \app\listener\meishida\LogisticsPaidListener::class],
        // 每食达 P1 T6：发货/确认收货 → 锁毛利（成本口径定稿；开关 msd_profit_v2_enabled=0 时零写入）
        'order.delivery' => [\app\listener\meishida\OrderProfitLockListener::class],
        'order.verify' => [\app\listener\meishida\OrderProfitLockListener::class],
    ],

    'subscribe' => [],
];
