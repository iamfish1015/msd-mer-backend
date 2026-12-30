<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端 BFF 路由（/m6/api/*）
// +----------------------------------------------------------------------
// | 与旧 /mer 并行；鉴权 V6MerchantAuthMiddleware（merchant token，mer_id 强绑定）。
// | 读接口也校验身份：所有查询 where mer_id = token 的 mer_id（不接受前端传 mer_id）。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6MerchantAuthMiddleware;
use think\facade\Route;

// ------------------------- 公开（免登录） -------------------------
Route::group('m6/api', function () {
    Route::get('captcha', 'm6.Auth/captcha');
    Route::post('login', 'm6.Auth/login');
    Route::post('login/shop-select', 'm6.Auth/shopSelect');

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'merchant');

// ------------------------- 需登录（商户 token） -------------------------
Route::group('m6/api', function () {
    Route::get('session', 'm6.Session/index')->option(['_auth' => true]);
    Route::post('logout', 'm6.Auth/logout');

    // 商户工作台（待发货/待回复/售后/今日成交/毛利/待收款/库存预警）
    Route::get('workbench', 'm6.Workbench/index')->option([
        '_auth' => true,
        '_perm' => 'order.view',
    ]);

    // 本商户商品列表（成本/毛利按码裁剪 + 缺项标记）
    Route::get('product/list', 'm6.Product/lst')->option([
        '_auth' => true,
        '_perm' => 'product.view',
    ]);
    // 2026-12-21：商品列表「分类树筛选」——平台分类树 + 本店件数（含子类；父类 = 自己 + 全部后代）
    //   注意与 product/category/tree（商品发布的采购类目树）不是同一棵树，故单独用 /list 路径。
    Route::get('product/category/list', 'm6.Product/cateTree')->option([
        '_auth' => true,
        '_perm' => 'product.view',
    ]);

    // 本商户订单列表（含剩余发货时长）
    Route::get('order/list', 'm6.Order/lst')->option([
        '_auth' => true,
        '_perm' => 'order.view',
    ]);

    
    // ===== W1 write APIs =====
// ---------- W1 写操作：商品编辑保存 / 发货 ----------
    // 商户商品编辑保存（mer_id 只取 token；材料变更按审核开关提交）
    Route::post('product/save', 'm6.ProductWrite/save')->option([
        '_auth' => true,
        '_perm' => 'product.edit',
    ]);
    // 商户发货（快递单号 / 自送；仅待发货可发）
    Route::post('order/ship', 'm6.OrderShip/ship')->option([
        '_auth' => true,
        '_perm' => 'order.ship',
    ]);
    // 发货弹窗的快递公司下拉数据（只回在用的公司；≤50 条）
    Route::get('order/express/list', 'm6.OrderShip/expressList')->option([
        '_auth' => true,
        '_perm' => 'order.view',
    ]);

    
Route::get('customer/list', 'm6.Customer/lst')->option([
    '_auth' => true,
    '_perm' => 'customer.view',
]);
Route::get('bill/list', 'm6.Bill/lst')->option([
    '_auth' => true,
    '_perm' => 'profit.bill.view',
]);
Route::get('bill/summary', 'm6.Bill/summary')->option([
    '_auth' => true,
    '_perm' => 'profit.bill.view',
]);

    
Route::get('finance/capital/list', 'm6.Finance/capitalList')->option([
    '_auth' => true,
    '_perm' => 'finance.recon.view',
]);
Route::get('withdraw/list', 'm6.Finance/withdrawList')->option([
    '_auth' => true,
    '_perm' => 'withdraw.view',
]);
Route::post('withdraw/apply', 'm6.Finance/withdrawApply')->option([
    '_auth' => true,
    '_perm' => 'withdraw.view',
]);
Route::get('finance/reconcile', 'm6.Finance/reconcile')->option([
    '_auth' => true,
    '_perm' => 'finance.recon.view',
]);

    
    Route::get('delivery/track', 'm6.Delivery/track')->option([
        '_auth' => true,
        '_perm' => 'delivery.view',
    ]);
    Route::get('delivery/config', 'm6.Delivery/config')->option([
        '_auth' => true,
        '_perm' => 'delivery.config',
    ]);

    
Route::get('profit/line/list', 'm6.ProfitLine/lineList')->option([
    '_auth' => true,
    '_perm' => 'profit.view',
]);

// 2026-12-27 分润两线（fix wave 1 W1-H）：旧「合作线」变更单读接口也下线（410 RULE_RETIRED）；
// 新口径读接口 profit/line/list 保留（两线固定方案）。
Route::get('profit/change/list', function () {
    return \app\common\services\v6\V6RuleRetired::resp('merchant');
})->option([
    '_auth' => true,
    '_perm' => 'profit.view',
]);

Route::get('profit/change/detail', function () {
    return \app\common\services\v6\V6RuleRetired::resp('merchant');
})->option([
    '_auth' => true,
    '_perm' => 'profit.view',
]);

// ===== 2026-12-27 分润两线（Task 8）：旧「职人合作线 / 变更单」写接口下线（HTTP 410 + code=RULE_RETIRED）=====
// 新的分润设置走 /m6/api/profit/assign/*；读接口 profit/line/list 保留（两线固定方案）。
Route::post('profit/change/create', function () {
    return \app\common\services\v6\V6RuleRetired::resp('merchant');
})->option([
    '_auth' => true,
    '_perm' => 'profit.line.edit',
]);

Route::post('profit/change/cancel', function () {
    return \app\common\services\v6\V6RuleRetired::resp('merchant');
})->option([
    '_auth' => true,
    '_perm' => 'profit.line.edit',
]);

Route::post('profit/line/save', function () {
    return \app\common\services\v6\V6RuleRetired::resp('merchant');
})->option([
    '_auth' => true,
    '_perm' => 'profit.line.edit',
]);

Route::post('profit/line/delete', function () {
    return \app\common\services\v6\V6RuleRetired::resp('merchant');
})->option([
    '_auth' => true,
    '_perm' => 'profit.line.edit',
]);

    // ===== V6-PUBLISH：商户商品从零发布（新建 / 编辑 / 提交审核 / 详情 / 软删 / 草稿箱 / 类目树）=====
    Route::post('product/create', 'm6.ProductPublish/create')->option(['_auth' => true, '_perm' => 'product.edit']);
    Route::post('product/update/:id', 'm6.ProductPublish/update')->option(['_auth' => true, '_perm' => 'product.edit']);
    Route::post('product/submit/:id', 'm6.ProductPublish/submit')->option(['_auth' => true, '_perm' => 'product.publish']);
    Route::post('product/delete/batch', 'm6.ProductPublish/delBatch')->option(['_auth' => true, '_perm' => 'product.edit']);
    Route::post('product/delete/:id', 'm6.ProductPublish/del')->option(['_auth' => true, '_perm' => 'product.edit']);
    Route::get('product/detail/:id', 'm6.ProductPublish/detail')->option(['_auth' => true, '_perm' => 'product.edit']);
    Route::get('product/draft/list', 'm6.ProductPublish/draftLst')->option(['_auth' => true, '_perm' => 'product.edit']);
    Route::get('product/category/tree', 'm6.ProductPublish/categoryTree')->option(['_auth' => true, '_perm' => 'product.edit']);
    // ===== /V6-PUBLISH =====
    
Route::get('finance/account', 'm6.Finance/accountGet')->option([
    '_auth' => true,
    '_perm' => 'finance.recon.view',
]);

Route::post('finance/account/save', 'm6.Finance/accountSave')->option([
    '_auth' => true,
    '_perm' => 'withdraw.view',
]);

    
    Route::get('refund/list', 'm6.Refund/lst')->option(['_auth' => true, '_perm' => 'after_sale.view|order.view']);

    Route::get('refund/detail', 'm6.Refund/detail')->option(['_auth' => true, '_perm' => 'after_sale.view|order.view']);

    Route::post('refund/decide', 'm6.RefundDecide/decide')->option(['_auth' => true, '_perm' => 'after_sale.audit']);

    // ===== 2026-12-27 批量能力：商户自行上下架 / 批量改价库存 / 售后批量处置 =====
    Route::post('product/shelf', 'm6.ProductBatch/shelf')->option(['_auth' => true, '_perm' => 'product.publish']);
    Route::post('product/shelf/batch', 'm6.ProductBatch/shelfBatch')->option(['_auth' => true, '_perm' => 'product.publish']);
    Route::post('product/batch_update', 'm6.ProductBatch/batchUpdate')->option(['_auth' => true, '_perm' => 'product.price.edit']); // 2026-12-27 评审修复：与前端「批量调价」按钮同权
    Route::post('refund/decide/batch', 'm6.RefundDecide/batch')->option(['_auth' => true, '_perm' => 'after_sale.audit']);

    // ===== AI 内容巡检（商户端；2026-12-20）=====
    Route::get('product/content-review/:product_id', 'm6.ProductContentReview/latest')->option([
        '_auth' => true,
        '_perm' => 'product.edit',
    ]);
    Route::post('product/content-review/:id/adopt', 'm6.ProductContentReview/adopt')->option([
        '_auth' => true,
        '_perm' => 'product.edit',
    ]);
    Route::post('product/content-review/:id/ignore', 'm6.ProductContentReview/ignore')->option([
        '_auth' => true,
        '_perm' => 'product.edit',
    ]);

    Route::miss(function () {
        return json(['status' => 404, 'code' => 'NOT_FOUND', 'message' => '接口不存在'], 404);
    });
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'merchant')
    ->middleware(V6MerchantAuthMiddleware::class);
