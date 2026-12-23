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

// +----------------------------------------------------------------------
// | 控制台配置
// +----------------------------------------------------------------------
return [
    'msd:settle-bill-monthly' => \app\command\MeishidaSettleBillMonthly::class,
    // 指令定义
    'commands' => [
        //自动同步路由权限
        'menu' => 'app\command\updateAuth',
        //将所有商品加入到spu表
        'spu' => 'app\command\updateSpu',
        //整理路由权限
        'menu:format' => 'app\command\FormatMenuPath',
        //清除缓存素材
        'clear:attachment' => 'app\command\ClearCacheAttachment',
        //版本更新
        'version:update' => 'app\command\VersionUpdate',
        //清除所有 除配置相关之外的数据
        'clear:merchant' => 'app\command\ClearMerchantData',
        //清除所有已删除的商户的商品相关数据
        'clear:redundancy' => 'app\command\ClearRedundancy',
        //重制平台管理员的密码
        'reset:password' => 'app\command\resetPassword',
        //修改图片地址前缀
        'reset:imagePath' => 'app\command\resetImagePath',
        //清除登录限制
        'clear:cache' => 'app\command\clearCache',
        //更新热卖榜单
        'change:hotTop' => 'app\command\changeHotTop',
        //更新城市数据，导入/更新子集
        'update:city' => 'app\command\updateCityArea',
        //简易脚手架
        'createTool' => 'app\command\createTool',
        //更新城市数据，导入/更新子集
        'cm_cli' => 'app\command\crmebCommand',
        //商品导入
        'product:import' => 'app\command\ProductImport',
        //导入SQL文件
        'sql:import' => 'app\command\ImportSql',
        //查询退款中的支付宝购物金退款单
        'merchant:shopping-credits-refund-query' => 'app\command\QueryShoppingCreditsRefund',
        //补发店铺会员入会和升级优惠券
        'merchant:member-level-reward-retry' => 'app\command\RetryMerchantMemberLevelReward',
        //D-405 每食达：超时订单自动关闭（两段式 48h）
        'msd:order-timeout' => 'app\command\MeishidaOrderTimeout',
        //支付监控批 每食达：未支付微信单超时自动取消（30min；取消前二次查微信，已支付则补单）
        'msd:order-auto-cancel' => 'app\command\MeishidaOrderAutoCancel',
        //O-42 每食达：内部模拟支付（仅测试账号/测试商品）
        'msd:test-pay' => 'app\command\MeishidaTestPay',
        //O-44 每食达：内部模拟发货（仅测试账号/测试商品）
        'msd:test-ship' => 'app\command\MeishidaTestShip',
        //D-426 每食达：商家入驻审核（B5）
        'msd:merchant-apply' => 'app\command\MeishidaMerchantApply',
        //O-58 每食达：拉取 join 已通过入驻申请
        'msd:merchant-apply-pull' => 'app\command\MeishidaMerchantApplyPull',
        //D-428 每食达：商家认证审核（A2）
        'msd:merchant-cert' => 'app\command\MeishidaMerchantCert',
        //D-456 每食达：人气榜周快照
        'msd:rank-snapshot' => 'app\command\MeishidaRankSnapshot',
        //D-473 每食达：VIP 线下保证金派生
        'msd:vip-sync' => 'app\command\MeishidaVipSync',
        //D-475 每食达：采购商等级快照
        'msd:buyer-level' => 'app\command\MeishidaBuyerLevel',
        //D-479 每食达：商家客服账号开通（E5 IM）
        'msd:im-service' => 'app\command\MeishidaImService',
        //D-489 每食达：行情热度日聚合
        'msd:market-heat' => 'app\command\MeishidaMarketHeat',
        //D-502 每食达：秒杀活动与商品创建/清理（G2）
        'msd:seckill' => 'app\command\MeishidaSeckill',
        //D-505 每食达：同城拼车（拼团）活动创建/清理（G3）
        'msd:group' => 'app\command\MeishidaGroup',
        //P2-3 每食达：团购差价/分润 T+6 结算
        'msd:groupbuy-settle' => 'app\command\MeishidaGroupBuySettle',
        //P3-1 每食达：邮政同城到团批次生成
        'msd:group-delivery' => 'app\command\MeishidaGroupDelivery',
        //D-509 每食达：0 元拿样活动创建/同步/清理（G4）
        'msd:sample' => 'app\command\MeishidaSample',
        //D-514 每食达：积分权益种子/清理（G5）
        'msd:points' => 'app\command\MeishidaPoints',
        //D-517 每食达：邀请码与首单奖励（G6）
        'msd:invite' => 'app\command\MeishidaInvite',
        //D-518 每食达：佣金月结（G6）
        'msd:brokerage-settle' => 'app\command\MeishidaBrokerageSettle',
        //D-574 每食达：推广首单奖励（M1）
        'msd:promoter-reward' => 'app\command\MeishidaPromoterReward',
        //D-522 每食达：开屏/弹窗/专题配置（G7）
        'msd:promo' => 'app\command\MeishidaPromo',
        //D-527 每食达：会员方案/月包/过期（G8）
        'msd:member' => 'app\command\MeishidaMember',
        //D-627 每食达：订单佣金快照 / 退款扣回（A3/A4）
        'msd:commission-settle' => 'app\command\MeishidaCommissionSettle',
        'msd:commission-refund' => 'app\command\MeishidaCommissionRefund',
        //D-628 每食达：周结批次（M3）
        'msd:settlement-weekly' => 'app\command\MeishidaSettlementWeekly',
        //D-789 每食达：区域合伙人月度账单自动生成
        'msd:region-bill' => 'app\command\MeishidaRegionBill',
        //D-791 每食达：合作期限到期合伙人自动停用
        'msd:partner-expire' => 'app\command\MeishidaPartnerExpire',
        //阶段2 每食达：订单利润快照结算（利润分成 候选C）
        'msd:profit-settle' => 'app\command\MeishidaProfitSettle',
        //每食达：分润周结算批次（商户结算单）
        'msd:profit-batch' => 'app\command\MeishidaProfitBatch',
        //每食达：M1 推广奖励池解冻（待结算→可用）
        'msd:reward-unfreeze' => 'app\command\MeishidaRewardUnfreeze',
        //每食达：step4 角色分润收益入账（幂等）
        'msd:profit-income' => 'app\command\MeishidaProfitIncome',
        //每食达：step5 成本模块默认值落商户（配送费按单）
        'msd:cost-defaults' => 'app\command\MeishidaCostDefaults',
        //每食达：P1 退款冲正（已结算生成下批负项）
        'msd:profit-refund' => 'app\command\MeishidaProfitRefund',
        //每食达：同城配送台账（批次/邮政对账单）
        'msd:delivery-ledger' => 'app\command\MeishidaDeliveryLedger',
        //每食达：存量收货地址经纬度回填（高德 geocode）
        'msd:address-geocode' => 'app\command\MeishidaAddressGeocode',
        //每食达：SPU 索引同步/重建（商品卡与商品表一致性）
        'msd:spu-sync' => 'app\command\MeishidaSpuSync',
        //每食达（spu-price-sync 20261220）：主表 ↔ SPU 一致性只读巡检（价格/划线价/名称/图片/上下架/缺失/孤儿；--json/--sample/--strict）
        'msd:spu-consistency' => 'app\command\MeishidaSpuConsistency',
        //每食达 P1-1：存量商品回填分类 v3 编码 cate_code（默认 dry-run，--apply 才写库）
        'msd:cate-code-backfill' => 'app\command\MeishidaCateCodeBackfill',
        //每食达：商户销售员提成生成 + T+N 生效（确认收货→待生效→独立钱包）
        'msd:staff-commission-settle' => 'app\command\MeishidaStaffCommissionSettle',
        //每食达：商户销售员提成退款冲正（幂等，按退款比例扣回钱包）
        'msd:staff-commission-reverse' => 'app\command\MeishidaStaffCommissionReverse',
        //每食达 P0：微信 B2b 交易账单每日自动对账（T+1；默认 auto：有账单走账单，无账单 getorder 兜底）
        'msd:pay-recon' => 'app\command\MeishidaPayRecon',
        //每食达 P1 T4/T5：分润 v2 三段引擎（开关 msd_profit_v2_enabled=0 默认关闭，关闭时不写任何数据）
        'msd:profit-settle-v2' => 'app\command\MeishidaProfitSettleV2',
        //每食达 V4.1：合作线/自然单/旧规则订单分润结算（profit.v4_enabled=1 生效；幂等/不追溯；--expire-now 过期清理）
        'msd:profit-line-settle' => 'app\command\MeishidaProfitLineSettle',
        //每食达 P1 T6：锁毛利（支付预快照=预估 → 发货锁毛利=确定；成本缺失禁止锁定）
        'msd:profit-lock' => 'app\command\MeishidaProfitLock',
        //每食达 P1 T7：分润 v2 退款回冲（只对已有 v2 快照的订单；按退款比例重算 + 冲正行，幂等）
        'msd:profit-refund-v2' => 'app\command\MeishidaProfitRefundV2',
        //每食达 P1 T10：分润 v2 对账（差异可见 + 企微告警；开关关闭输出 disabled、不写库）
        'msd:profit-recon' => 'app\command\MeishidaProfitRecon',
        //V5.9 每食达：商户身份打通巡检（uid 回填率 / 冲突清单 / 自愈补建 PC 账号）
        'msd:merchant-identity' => 'app\command\MeishidaMerchantIdentity',
        //每食达 B3：履约定时任务 T1–T4（打单超时/收货截止/发车/送达超时；P0）
        'msd:logistics-task' => 'app\command\MeishidaLogisticsTask',
        //每食达 B3：T5 自动代签（P1；P0 关闭）
        'msd:logistics-autosign' => 'app\command\MeishidaLogisticsAutosign',
        //每食达 P0-3：存量商品质量分回填（默认只补未评分；--dry-run 预演；--force 全量重算）
        'msd:quality-backfill' => 'app\command\MeishidaQualityBackfill',
        //每食达 V5.13：打印任务到期重投（失败退避 / 离线恢复补打；--dry-run 只列表）
        'msd:print-retry' => 'app\command\MeishidaPrintRetry',
        'msd:bind-merchant-admin-uid' => 'app\command\MeishidaBindMerchantAdminUid',
        'msd:profit-settle-weekly' => 'app\command\MeishidaProfitSettleWeekly',
        //每食达：阿里云余额检查 + 阈值告警（每 2 小时）
        'msd:ai-balance-check' => 'app\command\MeishidaAiBalanceCheck',
        //每食达（ai-content-inspector 20261220）：AI 内容巡检（规则打分 + 逐段改写建议 + 通知）
        'msd:ai-content-inspect' => 'app\command\MeishidaAiContentInspect',
        //每食达（品牌榜 20261223）：品牌榜排行缓存刷新（每小时；--dry-run 只算不写）
        'msd:brand-rank' => 'app\command\MeishidaBrandRank',
    ],
];
