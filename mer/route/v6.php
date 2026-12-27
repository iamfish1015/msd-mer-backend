<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端 BFF 路由（/v6/api/*）
// +----------------------------------------------------------------------
// | 与旧 /sys 完全并行：新前缀、新中间件、新权限码；旧 /sys 一行不改。
// | 载入方式：route/*.php 由 think\Http::loadRoutes() 全量 glob 载入，无需改任何既有路由文件。
// | 鉴权：前 3 条公开（验证码/登录）；其余全部 V6PlatformAuthMiddleware + 路由 option['_perm']。
// | 权限码声明写在 ->option(['_perm' => 'xxx'])，多码用 | 分隔（任一即可）。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

// ------------------------- 公开（免登录） -------------------------
Route::group('v6/api', function () {
    Route::get('captcha', 'v6.Auth/captcha');
    Route::post('login', 'v6.Auth/login');

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform');

// ------------------------- 需登录（平台 token） -------------------------
Route::group('v6/api', function () {
    // 会话聚合：只要求已登录
    Route::get('session', 'v6.Session/index')->option(['_auth' => true]);
    Route::post('logout', 'v6.Auth/logout');

    // 工作台（今日成交/待审/待回客服/4 待办/7 日趋势）
    Route::get('workbench', 'v6.Workbench/index')->option([
        '_auth' => true,
        '_perm' => 'workbench.view',
    ]);
    // 工作台「今日待办」聚合（2026-12-21 工作台改造）：8 类待办卡 + 三态细分 + 前 3 条明细 + 经营/健康 KPI
    //   与上面 /workbench 同源同权限；内部再按各类别权限码逐类裁剪（没权限的类别不下发数字）
    Route::get('workbench/summary', 'v6.Workbench/summary')->option([
        '_auth' => true,
        '_perm' => 'workbench.view',
    ]);

    // 商品库列表（成本/毛利/质量分/风险标签）
    Route::get('product/list', 'v6.Product/lst')->option([
        '_auth' => true,
        '_perm' => 'product.manage.view',
    ]);

    // 商品审核队列 / 审核详情（完整商品详情）
    Route::get('product/audit/list', 'v6.Product/auditLst')->option([
        '_auth' => true,
        '_perm' => 'product.audit.view',
    ]);
    // 2026-12-21：审核台分类树（采购分类码树 + 含子类件数；scope=pending 默认）
    Route::get('product/audit/category/tree', 'v6.Product/auditCateTree')->option([
        '_auth' => true,
        '_perm' => 'product.audit.view',
    ]);
    Route::get('product/audit/detail', 'v6.Product/auditDetail')->option([
        '_auth' => true,
        '_perm' => 'product.audit.view|product.manage.view',
    ]);

    // 订单列表（全状态/金额/剩余时长）
    Route::get('order/list', 'v6.Order/lst')->option([
        '_auth' => true,
        '_perm' => 'order.view',
    ]);

    
    // ===== W1 write APIs =====
// ---------- W1 写操作：商品审核 / 上下架 / 同城派单 ----------
    // 商品审核：单条通过/驳回（仅 pending；驳回必填 reason）
    Route::post('product/audit/decide', 'v6.ProductWrite/decide')->option([
        '_auth' => true,
        '_perm' => 'product.audit.decide',
    ]);
    // 商品审核：批量通过/驳回（单次 ≤10；逐条结果）
    Route::post('product/audit/batch', 'v6.ProductWrite/batch')->option([
        '_auth' => true,
        '_perm' => 'product.audit.decide',
    ]);
    // 商品上/下架（走旧链 ProductManageService::shelf 同口径）
    Route::post('product/shelf', 'v6.ProductWrite/shelf')->option([
        '_auth' => true,
        '_perm' => 'product.shelf',
    ]);
    // 同城派单：批次 → 配送员
    Route::post('fulfill/assign', 'v6.FulfillWrite/assign')->option([
        '_auth' => true,
        '_perm' => 'fulfill.batch.edit',
    ]);

    
Route::get('refund/list', 'v6.Refund/lst')->option([
    '_auth' => true,
    '_perm' => 'order.refund.audit|order.view',
]);
Route::get('order/refund/list', 'v6.Refund/lst')->option([
    '_auth' => true,
    '_perm' => 'order.refund.audit|order.view',
]);
Route::get('fulfill/board', 'v6.FulfillOps/board')->option([
    '_auth' => true,
    '_perm' => 'fulfill.board.view',
]);
    // ---------------- 商户与认证（C 域 w2-be-cert） ----------------
    // 商户列表（在营/停业/待开通；mer_id/名称/联系人/电话尾号/员工数/商品数/注册时间）
    Route::get('merchant/list', 'v6.Merchant/lst')->option([
        '_auth' => true,
        '_perm' => 'merchant.list.view',
    ]);
    // 商户详情（基础资料/认证状态/店铺配置摘要/员工列表/商品统计）
    Route::get('merchant/detail', 'v6.Merchant/detail')->option([
        '_auth' => true,
        '_perm' => 'merchant.detail.view|merchant.list.view',
    ]);
    // 入驻申请列表（待审/需补件/已通过/已驳回；含 AI 一致性结论）
    Route::get('merchant/apply/list', 'v6.Merchant/applyLst')->option([
        '_auth' => true,
        '_perm' => 'merchant.apply.view',
    ]);
    // 入驻申请详情（执照 OCR / 一致性 hard_fail / 补件记录 / 编辑记录）
    Route::get('merchant/apply/detail', 'v6.Merchant/applyDetail')->option([
        '_auth' => true,
        '_perm' => 'merchant.apply.view',
    ]);
    // 入驻审核决定：通过 / 驳回 / 退回补件（通过前过一致性硬闸门，写审计，幂等）
    Route::post('merchant/apply/decide', 'v6.Merchant/applyDecide')->option([
        '_auth' => true,
        '_perm' => 'merchant.apply.audit',
    ]);
    // 买家认证审核（列表 + 通过/驳回）
    Route::get('merchant/buyer-auth/list', 'v6.Merchant/buyerAuthLst')->option([
        '_auth' => true,
        '_perm' => 'merchant.buyer.auth.audit',
    ]);
    Route::post('merchant/buyer-auth/decide', 'v6.Merchant/buyerAuthDecide')->option([
        '_auth' => true,
        '_perm' => 'merchant.buyer.auth.audit',
    ]);
    // ---------------- 商户停用 / 启用（B1 · 2026-12-21） ----------------
    // 停用商户：店铺 status=0 + 全部商品下架 + 审计 + 站内信（原因必填）
    // 红线码 merchant.offline 在 V6PlatformPermService::RED_LINE_CODES 里 → 只有 level=0 超管可过；
    // 非超管（哪怕角色里勾了该节点）一律 403 {code:'PERM_DENIED', missing:'merchant.offline'}。
    Route::post('merchant/disable', 'v6.Merchant/disable')->option([
        '_auth' => true,
        '_perm' => 'merchant.offline',
    ]);
    // 启用商户：只撤销平台停用（status=1 / mer_status=1），商品不自动恢复上架
    Route::post('merchant/enable', 'v6.Merchant/enable')->option([
        '_auth' => true,
        '_perm' => 'merchant.offline',
    ]);

    


    
Route::get('fulfill/order/list', 'v6.FulfillOps/orderList')->option([
    '_auth' => true,
    '_perm' => 'fulfill.board.view',
]);
Route::get('fulfill/track/map', 'v6.FulfillOps/trackMap')->option([
    '_auth' => true,
    '_perm' => 'fulfill.board.view',
]);
Route::get('fulfill/track', 'v6.FulfillOps/track')->option([
    '_auth' => true,
    '_perm' => 'fulfill.board.view',
]);
Route::get('fulfill/print/list', 'v6.FulfillOps/printList')->option([
    '_auth' => true,
    '_perm' => 'fulfill.print',
]);
Route::get('fulfill/courier/list', 'v6.FulfillOps/courierList')->option([
    '_auth' => true,
    '_perm' => 'fulfill.delivery.config',
]);
Route::post('fulfill/courier/save', 'v6.FulfillOps/courierSave')->option([
    '_auth' => true,
    '_perm' => 'fulfill.delivery.config',
]);
Route::get('fulfill/shift/config', 'v6.FulfillOps/shiftConfig')->option([
    '_auth' => true,
    '_perm' => 'fulfill.board.view',
]);
Route::get('fulfill/area/config', 'v6.FulfillOps/areaConfig')->option([
    '_auth' => true,
    '_perm' => 'fulfill.delivery.config',
]);
Route::post('fulfill/exception/handle', 'v6.FulfillOps/exceptionHandle')->option([
    '_auth' => true,
    '_perm' => 'fulfill.exception.handle',
]);

    
Route::get('profit/overview', 'v6.Profit/overview')->option([
    '_auth' => true,
    '_perm' => 'profit.view',
]);
Route::get('profit/rule/list', 'v6.Profit/ruleList')->option([
    '_auth' => true,
    '_perm' => 'profit.rule.view',
]);
Route::get('profit/settle/list', 'v6.Profit/settleList')->option([
    '_auth' => true,
    '_perm' => 'profit.settle.view',
]);
Route::get('profit/bill/list', 'v6.Profit/billList')->option([
    '_auth' => true,
    '_perm' => 'profit.bill.view',
]);
Route::get('profit/todo/list', 'v6.Profit/todoList')->option([
    '_auth' => true,
    '_perm' => 'profit.view|profit.rule.view|profit.settle.view',
]);
Route::get('profit/change/list', 'v6.Profit/changeList')->option([
    '_auth' => true,
    '_perm' => 'profit.rule.view|profit.snapshot.view',
]);

    
Route::get('market/coupon/list', 'v6.Marketing/couponList')->option([
    '_auth' => true,
    '_perm' => 'market.hall.view',
]);
Route::get('market/promoter/list', 'v6.Marketing/promoterList')->option([
    '_auth' => true,
    '_perm' => 'market.hall.view',
]);
Route::get('market/distributor/list', 'v6.Marketing/distributorList')->option([
    '_auth' => true,
    '_perm' => 'market.hall.view',
]);
Route::post('market/distributor/audit', 'v6.Marketing/distributorAudit')->option([
    '_auth' => true,
    '_perm' => 'market.distributor.audit',
]);
Route::get('market/supply/list', 'v6.Marketing/supplyList')->option([
    '_auth' => true,
    '_perm' => 'market.hall.view|market.supply.audit',
]);
Route::post('market/supply/audit', 'v6.Marketing/supplyAudit')->option([
    '_auth' => true,
    '_perm' => 'market.supply.audit',
]);
Route::get('market/activity/list', 'v6.Marketing/activityList')->option([
    '_auth' => true,
    '_perm' => 'market.hall.view|market.sample.edit|market.activity.edit',
]);
Route::get('kefu/session/list', 'v6.KefuNotice/sessionList')->option([
    '_auth' => true,
    '_perm' => 'kefu.view|kefu.merchant.monitor',
]);
Route::get('kefu/session/detail', 'v6.KefuNotice/sessionDetail')->option([
    '_auth' => true,
    '_perm' => 'kefu.view|kefu.merchant.monitor',
]);
Route::post('kefu/reply', 'v6.KefuNotice/reply')->option([
    '_auth' => true,
    '_perm' => 'kefu.reply',
]);
Route::get('notice/list', 'v6.KefuNotice/noticeList')->option([
    '_auth' => true,
    '_perm' => 'notice.view',
]);
Route::post('notice/send', 'v6.KefuNotice/noticeSend')->option([
    '_auth' => true,
    '_perm' => 'notice.edit',
]);
Route::get('sys/operator/list', 'v6.System/operatorList')->option([
    '_auth' => true,
    '_perm' => 'sys.log.view',
]);
Route::get('sys/admin/list', 'v6.System/adminList')->option([
    '_auth' => true,
    '_perm' => 'sys.admin.view',
]);
Route::get('sys/role/list', 'v6.System/roleList')->option([
    '_auth' => true,
    '_perm' => 'sys.admin.view',
]);
Route::get('sys/config/list', 'v6.System/configList')->option([
    '_auth' => true,
    '_perm' => 'sys.config.view',
]);
// 一号通账户与余额（只读；仅超管；调不通回 200 + remote.ok=false 说明原因）
Route::get('sys/serve/account', 'v6.System/serveAccount')->option([
    '_auth' => true,
    '_perm' => 'sys.config.view',
]);

    
    Route::get('order/detail/:order_id', 'v6.OrderDetail/detail')->option(['_auth' => true, '_perm' => 'order.view']);
    Route::get('order/detail', 'v6.OrderDetail/detail')->option(['_auth' => true, '_perm' => 'order.view']);
    Route::get('refund/detail', 'v6.RefundDetail/detail')->option(['_auth' => true, '_perm' => 'order.refund.audit|order.view']);
    Route::post('refund/decide', 'v6.RefundDecide/decide')->option(['_auth' => true, '_perm' => 'order.refund.audit']);
    // 2026-12-27 批量能力：售后批量处置（≤50 条/次，逐条结果；dry_run=1 只预检）
    Route::post('refund/decide/batch', 'v6.RefundDecide/batch')->option(['_auth' => true, '_perm' => 'order.refund.audit']);
    // 2026-12-27 批量能力：订单批量备注（追加到平台备注）
    Route::post('order/remark/batch', 'v6.OrderRemark/batch')->option(['_auth' => true, '_perm' => 'order.remark.edit']);
    // 2026-12-27 批量能力：配送异常真实列表 + 批量处置（逐条）+ 批量催单（留痕）
    Route::get('fulfill/exception/list', 'v6.FulfillOps/exceptionList')->option(['_auth' => true, '_perm' => 'fulfill.board.view|fulfill.exception.handle']);
    Route::post('fulfill/exception/handle/batch', 'v6.FulfillOps/exceptionHandleBatch')->option(['_auth' => true, '_perm' => 'fulfill.exception.handle']);
    Route::post('fulfill/urge/batch', 'v6.FulfillOps/urgeBatch')->option(['_auth' => true, '_perm' => 'fulfill.track.write|fulfill.board.view']);
    Route::get('fulfill/couriers', 'v6.FulfillOps/courierList')->option(['_auth' => true, '_perm' => 'fulfill.delivery.config|fulfill.board.view|fulfill.exception.handle']);
    // W2-3 退款登记（2026-12-19）：线下/人工退款的一手凭证；refund_status 0→1→2 回写
    Route::post('refund/register', 'v6.RefundRegister/register')->option(['_auth' => true, '_perm' => 'order.refund.audit']);
    Route::post('refund/register/confirm', 'v6.RefundRegister/confirm')->option(['_auth' => true, '_perm' => 'order.refund.audit']);
    Route::get('refund/register/detail', 'v6.RefundRegister/detail')->option(['_auth' => true, '_perm' => 'order.refund.audit|order.view']);
    Route::get('product/category/list', 'v6.Category/lst')->option(['_auth' => true, '_perm' => 'product.manage.view']);
    // 2026-12-21：分类树（= /product/category/list 同一实现，含含子类件数 / 待归类；前端契约用 /tree）
    Route::get('product/category/tree', 'v6.Category/tree')->option(['_auth' => true, '_perm' => 'product.manage.view']);
    Route::post('product/category/save', 'v6.Category/save')->option(['_auth' => true, '_perm' => 'product.manage.edit']);
    Route::post('product/category/delete', 'v6.Category/delete')->option(['_auth' => true, '_perm' => 'product.manage.edit']);
    // W2-1 分类回收站（2026-12-19）：软删后可恢复；彻底删除仅超管（红线码 product.manage.purge）
    Route::get('product/category/recycle/list', 'v6.Category/recycleLst')->option(['_auth' => true, '_perm' => 'product.manage.view']);
    Route::post('product/category/recycle/restore', 'v6.Category/recycleRestore')->option(['_auth' => true, '_perm' => 'product.manage.edit']);
    Route::post('product/category/recycle/purge', 'v6.Category/recyclePurge')->option(['_auth' => true, '_perm' => 'product.manage.purge']);
    Route::post('product/import', 'v6.ProductImport/import')->option(['_auth' => true, '_perm' => 'product.import']);
    Route::get('product/import/template', 'v6.ProductImport/template')->option(['_auth' => true, '_perm' => 'product.manage.view']);

    
Route::get('profit/change/detail', 'v6.Profit/changeDetail')->option([
    '_auth' => true,
    '_perm' => 'profit.rule.view|profit.snapshot.view|profit.view',
]);

// ===== 2026-12-27 分润两线（Task 8）：旧规则写接口下线（HTTP 410 + code=RULE_RETIRED）=====
// 旧「职人合作线 / 自然单 base 比例 / 变更单」写接口一律停用；新的分润设置审核走 /v6/api/profit/assign/*。
// 读接口（change/list、change/detail、rule/list、todo/list）保留给历史只读页。
Route::post('profit/change/create', function () {
    return \app\common\services\v6\V6RuleRetired::resp('platform');
})->option([
    '_auth' => true,
    '_perm' => 'profit.view',
]);

Route::post('profit/change/submit', function () {
    return \app\common\services\v6\V6RuleRetired::resp('platform');
})->option([
    '_auth' => true,
    '_perm' => 'profit.view',
]);

Route::post('profit/change/decide', function () {
    return \app\common\services\v6\V6RuleRetired::resp('platform');
})->option([
    '_auth' => true,
    '_perm' => 'profit.rule.edit|profit.change.audit',
]);

Route::post('profit/change/cancel', function () {
    return \app\common\services\v6\V6RuleRetired::resp('platform');
})->option([
    '_auth' => true,
    '_perm' => 'profit.view',
]);

Route::post('profit/line/save', function () {
    return \app\common\services\v6\V6RuleRetired::resp('platform');
})->option([
    '_auth' => true,
    '_perm' => 'profit.rule.edit',
]);

Route::post('profit/line/delete', function () {
    return \app\common\services\v6\V6RuleRetired::resp('platform');
})->option([
    '_auth' => true,
    '_perm' => 'profit.rule.edit',
]);

Route::get('profit/settle/detail', 'v6.Profit/settleDetail')->option([
    '_auth' => true,
    '_perm' => 'profit.settle.view',
]);

Route::post('profit/settle/generate', 'v6.Profit/settleGenerate')->option([
    '_auth' => true,
    '_perm' => 'profit.settle.view',
]);

Route::post('profit/settle/confirm', 'v6.Profit/settleConfirm')->option([
    '_auth' => true,
    '_perm' => 'profit.settle.view',
]);

Route::post('profit/settle/pay', 'v6.Profit/settlePay')->option([
    '_auth' => true,
    '_perm' => 'profit.settle.audit',
]);

    
    Route::get('product/delete/precheck', 'v6.ProductDelete/precheck')->option([
        '_auth' => true,
        '_perm' => 'product.manage.view',
    ]);

    Route::post('product/delete', 'v6.ProductDelete/del')->option([
        '_auth' => true,
        '_perm' => 'product.manage.delete',
    ]);

    Route::post('product/delete/batch', 'v6.ProductDelete/batch')->option([
        '_auth' => true,
        '_perm' => 'product.manage.delete',
    ]);

    Route::get('product/recycle/list', 'v6.ProductDelete/recycleLst')->option([
        '_auth' => true,
        '_perm' => 'product.manage.delete',
    ]);

    Route::post('product/recycle/restore', 'v6.ProductDelete/recycleRestore')->option([
        '_auth' => true,
        '_perm' => 'product.manage.delete',
    ]);

    Route::post('product/recycle/purge', 'v6.ProductDelete/recyclePurge')->option([
        '_auth' => true,
        '_perm' => 'product.manage.purge',
    ]);

    
Route::get('finance/withdraw/list', 'v6.Finance/withdrawList')->option([
    '_auth' => true,
    '_perm' => 'profit.settle.view',
]);

Route::get('finance/withdraw/detail', 'v6.Finance/withdrawDetail')->option([
    '_auth' => true,
    '_perm' => 'profit.settle.view',
]);

Route::post('finance/withdraw/decide', 'v6.Finance/withdrawDecide')->option([
    '_auth' => true,
    '_perm' => 'profit.settle.audit',
]);

Route::post('finance/withdraw/pay', 'v6.Finance/withdrawPay')->option([
    '_auth' => true,
    '_perm' => 'profit.settle.audit',
]);

Route::get('finance/reconcile/diff', 'v6.Finance/reconcileDiff')->option([
    '_auth' => true,
    '_perm' => 'profit.settle.view',
]);

Route::get('profit/settle/preview', 'v6.Profit/settlePreview')->option([
    '_auth' => true,
    '_perm' => 'profit.settle.view',
]);

    
Route::get('fulfill/batch/list', 'v6.FulfillBatch/lst')->option([
    '_auth' => true,
    '_perm' => 'fulfill.board.view',
]);

Route::get('fulfill/batch/detail', 'v6.FulfillBatch/detail')->option([
    '_auth' => true,
    '_perm' => 'fulfill.board.view',
]);

Route::post('fulfill/batch/group', 'v6.FulfillBatch/group')->option([
    '_auth' => true,
    '_perm' => 'fulfill.board.view',
]);

Route::post('fulfill/batch/assign', 'v6.FulfillBatch/assign')->option([
    '_auth' => true,
    '_perm' => 'fulfill.batch.edit|fulfill.delivery.config',
]);

Route::post('fulfill/batch/unassign', 'v6.FulfillBatch/unassign')->option([
    '_auth' => true,
    '_perm' => 'fulfill.batch.edit|fulfill.delivery.config',
]);

    
    Route::post('product/audit/ai-suggest', 'v6.ProductAuditAi/aiSuggest')->option([
        '_auth' => true,
        '_perm' => 'product.audit.view',
    ]);

    Route::get('product/audit/ai-suggest/state', 'v6.ProductAuditAi/aiState')->option([
        '_auth' => true,
        '_perm' => 'product.audit.view',
    ]);

    // +----------------------------------------------------------------------
// | C2 · route/v6.php 需要新增的一行（放在「需登录（平台 token）」分组内，
// |       位置：Route::get('session', ...) 之后、Route::miss(...) 之前均可）
// +----------------------------------------------------------------------
// 说明：
//   ① 只加 _auth，**不写 _perm** —— 权限按搜索类型在 V6SearchService 里逐个判；
//      写单一 _perm（如 order.view）会把「只有商户权限」的人整条接口 403。
//   ② 不加中间件：沿用该分组已有的 V6PlatformAuthMiddleware / V6MaintenanceMiddleware / AllowOriginMiddleware。
//   ③ 老路由 route/admin/meishidaSearch.php（/sys/meishida/search）保持不动，老后台继续用。

    // C2 全局搜索（2026-12-19）：按类型在服务端裁剪权限，接口级只要求已登录
    Route::get('search', 'v6.Search/index')->option(['_auth' => true]);

    // ===== AI 内容巡检（平台端；2026-12-20）=====
    Route::get('product/content-review/list', 'v6.ProductContentReview/lst')->option([
        '_auth' => true,
        '_perm' => 'product.content.view',
    ]);
    Route::get('product/content-review/detail', 'v6.ProductContentReview/detail')->option([
        '_auth' => true,
        '_perm' => 'product.content.view',
    ]);
    Route::post('product/content-review/trigger', 'v6.ProductContentReview/trigger')->option([
        '_auth' => true,
        '_perm' => 'product.content.view',
    ]);
    Route::get('product/content-review/state', 'v6.ProductContentReview/state')->option([
        '_auth' => true,
        '_perm' => 'product.content.view',
    ]);

    // ======================================================================
    // 商品审核 AI 助手（平台端；BE-1 · 2026-12-20 · D-16 拍板）
    // ----------------------------------------------------------------------
    // 插入位置：Route::miss(...) 之前（整块插入，不动其它行）。
    // 权限：读 issues/reject-template/aggregate/engine-state = product.audit.view；
    //       写 autofill / autofill-revert / greenpass / sample-* = product.audit.decide。
    //       两个码均为既有码（V6PlatformPermService::CATALOG 已登记），不新增权限数据。
    // 铁律：禁填字段（价格/供货价/SC/证照）在 Service 层代码级 403，不依赖前端隐藏。
    // ======================================================================
    Route::get('product/audit/issues/:id', 'v6.ProductAuditEngine/issues')->option([
        '_auth' => true,
        '_perm' => 'product.audit.view',
    ]);
    Route::get('product/audit/reject-template/:id', 'v6.ProductAuditEngine/rejectTemplate')->option([
        '_auth' => true,
        '_perm' => 'product.audit.view',
    ]);
    Route::get('product/audit/aggregate', 'v6.ProductAuditEngine/aggregate')->option([
        '_auth' => true,
        '_perm' => 'product.audit.view',
    ]);
    Route::get('product/audit/engine/state', 'v6.ProductAuditEngine/engineState')->option([
        '_auth' => true,
        '_perm' => 'product.audit.view',
    ]);
    Route::get('product/audit/sample/list', 'v6.ProductAuditEngine/sampleList')->option([
        '_auth' => true,
        '_perm' => 'product.audit.view',
    ]);

    Route::post('product/audit/autofill', 'v6.ProductAuditEngine/autofill')->option([
        '_auth' => true,
        '_perm' => 'product.audit.decide',
    ]);
    Route::post('product/audit/autofill/revert', 'v6.ProductAuditEngine/autofillRevert')->option([
        '_auth' => true,
        '_perm' => 'product.audit.decide',
    ]);
    Route::post('product/audit/greenpass', 'v6.ProductAuditEngine/greenpass')->option([
        '_auth' => true,
        '_perm' => 'product.audit.decide',
    ]);
    Route::post('product/audit/sample/reject', 'v6.ProductAuditEngine/sampleReject')->option([
        '_auth' => true,
        '_perm' => 'product.audit.decide',
    ]);
    Route::post('product/audit/sample/pass', 'v6.ProductAuditEngine/samplePass')->option([
        '_auth' => true,
        '_perm' => 'product.audit.decide',
    ]);

Route::miss(function () {
        return json(['status' => 404, 'code' => 'NOT_FOUND', 'message' => '接口不存在'], 404);
    });
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
