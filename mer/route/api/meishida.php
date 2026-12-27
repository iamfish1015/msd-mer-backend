<?php
// +----------------------------------------------------------------------
// | 每食达二开：RFQ 采购需求路由（D-393 规划 / D-395 接口刀）
// | 说明：route/api.php 自动 include 本目录全部文件；
// |       UserTokenMiddleware 显式挂载（未登录 401，登录后注册 uid/userInfo 宏）；
// |       D-393 强制登录：未登录什么都看不到。
// +----------------------------------------------------------------------

use think\facade\Route;
use app\common\middleware\UserTokenMiddleware;

// D-703 商品卡批量扩展：券减/券后价/好评率
// P1-6（惠农三批一波）：挂「允许游客」的 UserToken 中间件，登录且分销员时增量返回预计可赚
Route::get('meishida/product/card-ext', [app\controller\api\meishida\ProductCardExtController::class, 'batch'])
    ->middleware(UserTokenMiddleware::class, false);

// P1-9（惠农三批一波）下单前实时价复核：当前档位价 / 档位区间文案 / 再买 N 件更便宜
// 允许游客（游客仅得跨客户类型起价，阶梯价不下发，D-660）；确认页携带本人 token 取「我的价」
Route::get('meishida/price/recheck', [app\controller\api\meishida\PriceRecheckController::class, 'recheck'])
    ->middleware(UserTokenMiddleware::class, false);

// 商户联系方式（买家端，需登录）
Route::group('meishida/merchant-contact', function () {
    Route::get('detail', [app\controller\api\meishida\MerchantContactController::class, 'detail']);
    Route::post('log', [app\controller\api\meishida\MerchantContactController::class, 'log']);
})->middleware(UserTokenMiddleware::class);

// D-622 商户公共店铺码（无需登录；只进店铺，不绑定归属）
Route::get('meishida/merchant/store-code', [app\controller\api\meishida\MerchantStoreController::class, 'code']);

// 惠农 P1-2 履约指标公开（游客可读；达标签才展示，未达标「新店·暂无履约数据」；metric_version=v1）
Route::get('meishida/merchant/metric/:mer_id', [app\controller\api\meishida\MerchantMetricController::class, 'show']);

// 2026-12-14 评分/评价展示开关状态（公开；游客可读；1=展示旧行为，0/缺省=隐藏；小程序 1.0.266 条件隐藏结构位用）
Route::get('meishida/rating/status', [app\controller\api\meishida\RatingController::class, 'status']);

// P1 入驻站点账号贯通（公开；手机号+短信验证码/密码，签发 join_token）
Route::post('meishida/join/send-code', [app\controller\api\meishida\JoinAccountController::class, 'sendCode']);
Route::post('meishida/join/register', [app\controller\api\meishida\JoinAccountController::class, 'register']);
Route::post('meishida/join/password', [app\controller\api\meishida\JoinAccountController::class, 'password']);
Route::get('meishida/join/me', [app\controller\api\meishida\JoinAccountController::class, 'me']);
Route::post('meishida/join/me', [app\controller\api\meishida\JoinAccountController::class, 'me']);
Route::get('meishida/join/apply/state', [app\controller\api\meishida\JoinApplyController::class, 'state']);
Route::post('meishida/join/logout', [app\controller\api\meishida\JoinAccountController::class, 'logout']);
// 小程序入驻：登录态换 join_token（需 UserToken）
Route::group('meishida/join', function () {
    Route::post('miniapp-token', [app\controller\api\meishida\JoinAccountController::class, 'miniappToken']);
})->middleware(UserTokenMiddleware::class);
Route::post('meishida/join/regeo', [app\controller\api\meishida\JoinMapController::class, 'regeo']);
Route::post('meishida/join/staticmap', [app\controller\api\meishida\JoinMapController::class, 'staticMap']);
Route::post('meishida/join/ai/chat', [app\controller\api\meishida\JoinAiController::class, 'chat']);
Route::post('meishida/join/asr', [app\controller\api\meishida\JoinAsrController::class, 'transcribe']);
// 营业执照 OCR（腾讯云 BizLicenseOCR，join_token 鉴权）
Route::post('meishida/join/ocr-license', [app\controller\api\meishida\JoinOcrController::class, 'license']);
// 入驻资料草稿（实时保存/恢复）
Route::get('meishida/join/draft', [app\controller\api\meishida\JoinDraftController::class, 'load']);
Route::post('meishida/join/draft/save', [app\controller\api\meishida\JoinDraftController::class, 'save']);
Route::post('meishida/join/draft/clear', [app\controller\api\meishida\JoinDraftController::class, 'clear']);

// 商品管理台 P0（sp.simadongpin.com/products）
Route::get('meishida/portal/sso/token', [app\controller\api\meishida\PortalAccountController::class, 'ssoToken']);
Route::post('meishida/portal/product/save', [app\controller\api\meishida\PortalProductController::class, 'saveProduct']);
Route::post('meishida/portal/product/upload', [app\controller\api\meishida\PortalProductController::class, 'upload']);
Route::get('meishida/portal/product/attr-template', [app\controller\api\meishida\PortalProductController::class, 'attrTemplate']);
Route::post('meishida/portal/product/quality/recalc', [app\controller\api\meishida\PortalProductController::class, 'qualityRecalc']);
Route::get('meishida/portal/product/quality/summary', [app\controller\api\meishida\PortalProductController::class, 'qualitySummary']);
Route::get('meishida/portal/product/export', [app\controller\api\meishida\PortalProductController::class, 'exportProducts']);
Route::get('meishida/portal/product/review/list', [app\controller\api\meishida\PortalProductController::class, 'reviewList']);
Route::post('meishida/portal/product/review/decide', [app\controller\api\meishida\PortalProductController::class, 'reviewDecide']);
Route::post('meishida/portal/product/audit-switch', [app\controller\api\meishida\PortalProductController::class, 'auditSwitch']);
Route::post('meishida/portal/product/ai-review', [app\controller\api\meishida\PortalProductController::class, 'aiReview']);
Route::get('meishida/portal/product/write-permission', [app\controller\api\meishida\PortalProductController::class, 'writePermission']);
Route::post('meishida/portal/product/ai/suggest', [app\controller\api\meishida\PortalProductController::class, 'aiSuggest']);
Route::post('meishida/portal/product/ai/vision', [app\controller\api\meishida\PortalProductController::class, 'aiVision']);
Route::post('meishida/portal/product/ai/image', [app\controller\api\meishida\PortalProductController::class, 'aiImage']);
Route::get('meishida/portal/product/ai/image-status', [app\controller\api\meishida\PortalProductController::class, 'aiImageQuery']);
Route::get('meishida/portal/product/schema', [app\controller\api\meishida\PortalProductController::class, 'schema']);
Route::get('meishida/portal/product/list', [app\controller\api\meishida\PortalProductController::class, 'list']);
Route::get('meishida/portal/product/detail', [app\controller\api\meishida\PortalProductController::class, 'detail']);
// M1.5 在线商品表格 /sima（模板下载、按模板上传、单个/批量维护、AI 管理）
Route::get('meishida/portal/sima/list', [app\controller\api\meishida\PortalSimaController::class, 'list']);
Route::post('meishida/portal/sima/save', [app\controller\api\meishida\PortalSimaController::class, 'save']);
Route::post('meishida/portal/sima/batch', [app\controller\api\meishida\PortalSimaController::class, 'batch']);
Route::get('meishida/portal/sima/template', [app\controller\api\meishida\PortalSimaController::class, 'template']);
Route::post('meishida/portal/sima/import', [app\controller\api\meishida\PortalSimaController::class, 'import']);
Route::post('meishida/portal/sima/ai', [app\controller\api\meishida\PortalSimaController::class, 'ai']);
Route::get('meishida/portal/sima/logs', [app\controller\api\meishida\PortalSimaController::class, 'logs']);
// M1 商品录入站（sp.simadongpin.com）：与 join 共用账号体系与短信风控，签发同域 cookie
Route::post('meishida/portal/send-code', [app\controller\api\meishida\PortalAccountController::class, 'sendCode']);
Route::post('meishida/portal/register', [app\controller\api\meishida\PortalAccountController::class, 'register']);
Route::post('meishida/portal/admin/login', [app\controller\api\meishida\PortalAccountController::class, 'adminLogin']);
Route::post('meishida/portal/login/password', [app\controller\api\meishida\PortalAccountController::class, 'password']);
Route::get('meishida/portal/me', [app\controller\api\meishida\PortalAccountController::class, 'me']);
Route::post('meishida/portal/me', [app\controller\api\meishida\PortalAccountController::class, 'me']);
Route::post('meishida/portal/logout', [app\controller\api\meishida\PortalAccountController::class, 'logout']);
Route::get('meishida/portal/categories', [app\controller\api\meishida\PortalMetaController::class, 'categories']);
Route::get('meishida/portal/brands', [app\controller\api\meishida\PortalMetaController::class, 'brands']);
Route::post('meishida/portal/merchant/claim', [app\controller\api\meishida\PortalMerchantController::class, 'claim']);
Route::get('meishida/portal/merchant/claim', [app\controller\api\meishida\PortalMerchantController::class, 'claimStatus']);
Route::post('meishida/portal/merchant/claim/upload', [app\controller\api\meishida\PortalMerchantController::class, 'claimUpload']);
// 小程序登录态换 portal 凭证（需 UserToken）
Route::group('meishida/portal', function () {
    Route::post('miniapp-token', [app\controller\api\meishida\PortalAccountController::class, 'miniappToken']);
})->middleware(UserTokenMiddleware::class);

// D-776 公测商家资料收集（公开表单；P1 起提交需携带 join_token 绑定 uid）
Route::post('meishida/beta-apply/submit', [app\controller\api\meishida\BetaApplyController::class, 'submit']);Route::post('meishida/beta-apply/review', [app\controller\api\meishida\BetaApplyController::class, 'review']);
Route::post('meishida/beta-apply/upload', [app\controller\api\meishida\BetaApplyController::class, 'upload']);
// 小程序：我的入驻申请状态（需 UserToken）
Route::group('meishida/beta-apply', function () {
    Route::get('mine', [app\controller\api\meishida\BetaApplyController::class, 'mine']);
})->middleware(UserTokenMiddleware::class);
// D-777 资料后台（X-Beta-Admin-Key 鉴权）
// 入驻后台管理员登录/日志（独立账号，P3 起替代共享 key）
Route::post('meishida/beta-apply/admin/login', [app\controller\api\meishida\JoinAdminController::class, 'login']);
Route::post('meishida/beta-apply/admin/logout', [app\controller\api\meishida\JoinAdminController::class, 'logout']);
Route::get('meishida/beta-apply/admin/me', [app\controller\api\meishida\JoinAdminController::class, 'me']);
Route::get('meishida/beta-apply/admin/logs', [app\controller\api\meishida\JoinAdminController::class, 'logs']);

Route::get('meishida/beta-apply/admin/lst', [app\controller\api\meishida\BetaApplyController::class, 'adminLst']);
Route::get('meishida/beta-apply/admin/detail', [app\controller\api\meishida\BetaApplyController::class, 'adminDetail']);
Route::post('meishida/beta-apply/admin/status', [app\controller\api\meishida\BetaApplyController::class, 'adminStatus']);
Route::post('meishida/beta-apply/admin/return', [app\controller\api\meishida\BetaApplyController::class, 'adminReturn']);
Route::post('meishida/beta-apply/admin/return-copy', [app\controller\api\meishida\BetaApplyController::class, 'adminReturnCopy']);
Route::post('meishida/beta-apply/admin/remind', [app\controller\api\meishida\BetaApplyController::class, 'adminRemind']);
Route::post('meishida/beta-apply/resubmit', [app\controller\api\meishida\BetaApplyController::class, 'submit']);
Route::post('meishida/beta-apply/admin/approve', [app\controller\api\meishida\BetaApplyController::class, 'adminApprove']);
Route::post('meishida/beta-apply/admin/delete', [app\controller\api\meishida\BetaApplyController::class, 'adminDelete']);
Route::post('meishida/beta-apply/admin/portal-token', [app\controller\api\meishida\BetaApplyController::class, 'adminPortalToken']);
Route::get('meishida/beta-apply/admin/summary', [app\controller\api\meishida\BetaApplyController::class, 'adminSummary']);
Route::post('meishida/beta-apply/withdraw', [app\controller\api\meishida\BetaApplyController::class, 'withdraw']);
Route::get('meishida/beta-apply/admin/claim/lst', [app\controller\api\meishida\BetaApplyController::class, 'adminClaimLst']);
Route::post('meishida/beta-apply/admin/claim/decide', [app\controller\api\meishida\BetaApplyController::class, 'adminClaimDecide']);
Route::post('meishida/beta-apply/admin/claim/delete', [app\controller\api\meishida\BetaApplyController::class, 'adminClaimDelete']);
Route::post('meishida/beta-apply/admin/claim/convert', [app\controller\api\meishida\BetaApplyController::class, 'adminClaimConvert']);
Route::get('meishida/beta-apply/admin/claim/detail', [app\controller\api\meishida\BetaApplyController::class, 'adminClaimDetail']);
Route::post('meishida/beta-apply/admin/sync', [app\controller\api\meishida\BetaApplyController::class, 'adminSync']);
Route::get('meishida/beta-apply/admin/export', [app\controller\api\meishida\BetaApplyController::class, 'adminExport']);
Route::get('meishida/beta-apply/admin/contact-missing', [app\controller\api\meishida\BetaApplyController::class, 'adminContactMissing']);

// AI 资料整理（压缩包导入：上传/任务/回复/确认入库）
Route::post('meishida/beta-apply/admin/import/upload', [app\controller\api\meishida\JoinImportController::class, 'upload']);
Route::post('meishida/beta-apply/admin/import/upload-files', [app\controller\api\meishida\JoinImportController::class, 'uploadFiles']);
Route::get('meishida/beta-apply/admin/import/match', [app\controller\api\meishida\JoinImportController::class, 'match']);
Route::get('meishida/beta-apply/admin/import/lst', [app\controller\api\meishida\JoinImportController::class, 'lst']);
Route::get('meishida/beta-apply/admin/import/detail', [app\controller\api\meishida\JoinImportController::class, 'detail']);
Route::post('meishida/beta-apply/admin/import/reply', [app\controller\api\meishida\JoinImportController::class, 'reply']);
Route::post('meishida/beta-apply/admin/import/confirm', [app\controller\api\meishida\JoinImportController::class, 'confirm']);

// D-487: 小程序行情（阶段 6，三口径分列）
Route::group('meishida/market', function () {
    Route::get('overview', [app\controller\api\meishida\MarketController::class, 'overview']);
    Route::get('trend', [app\controller\api\meishida\MarketController::class, 'trend']);
    Route::get('insight', [app\controller\api\meishida\MarketController::class, 'insight']);
    Route::get('board', [app\controller\api\meishida\MarketController::class, 'board']);
    Route::get('rank', [app\controller\api\meishida\MarketController::class, 'rank']);
    Route::get('report', [app\controller\api\meishida\MarketController::class, 'report']);
    Route::get('dishes', [app\controller\api\meishida\MarketController::class, 'dishes']);
    Route::get('analysis', [app\controller\api\meishida\MarketController::class, 'analysis']);
})->middleware(UserTokenMiddleware::class);

// D-509: 0 元拿样（G4）
Route::group('meishida/sample', function () {
    Route::get('lst', [app\controller\api\meishida\MeishidaSampleController::class, 'lst']);
    Route::get('detail/:id', [app\controller\api\meishida\MeishidaSampleController::class, 'detail']);
    Route::get('quota', [app\controller\api\meishida\MeishidaSampleController::class, 'quota']);
    Route::post('check', [app\controller\api\meishida\MeishidaSampleController::class, 'check']);
    Route::get('mine', [app\controller\api\meishida\MeishidaSampleController::class, 'mine']);
})->middleware(UserTokenMiddleware::class);

// D-511: 拿样商家端（小程序买家 token + 商家员工绑定）
Route::group('meishida/merchant/sample', function () {
    Route::get('lst', [app\controller\api\meishida\MerchantSampleController::class, 'lst']);
    Route::get('detail/:id', [app\controller\api\meishida\MerchantSampleController::class, 'detail']);
    Route::post('save', [app\controller\api\meishida\MerchantSampleController::class, 'save']);
    Route::post('toggle', [app\controller\api\meishida\MerchantSampleController::class, 'toggle']);
    Route::get('records', [app\controller\api\meishida\MerchantSampleController::class, 'records']);
})->middleware(UserTokenMiddleware::class);

// D-517: G6 邀请码绑定 / 我的邀请 / 我的客户
Route::group('meishida/invite', function () {
    Route::get('check', [app\controller\api\meishida\InviteController::class, 'check']);
    Route::post('bind', [app\controller\api\meishida\InviteController::class, 'bind']);
    // D-568: 平台业务员码扫码落地（只接受 platform 类型）
    Route::post('bind-platform', [app\controller\api\meishida\InviteController::class, 'bindPlatform']);
    Route::get('my', [app\controller\api\meishida\InviteController::class, 'my']);
    Route::get('team', [app\controller\api\meishida\InviteController::class, 'team']);
})->middleware(UserTokenMiddleware::class);

// D-517: G6 商家邀请码管理（小程序买家 token + 商家员工绑定）
Route::group('meishida/merchant/invite', function () {
    Route::get('lst', [app\controller\api\meishida\MerchantInviteController::class, 'lst']);
    Route::post('save', [app\controller\api\meishida\MerchantInviteController::class, 'save']);
    Route::post('toggle', [app\controller\api\meishida\MerchantInviteController::class, 'toggle']);
    Route::get('code-image', [app\controller\api\meishida\MerchantInviteController::class, 'codeImage']);
    Route::get('records', [app\controller\api\meishida\MerchantInviteController::class, 'records']);
})->middleware(UserTokenMiddleware::class);

// D-566: 商户员工管理（管理员管理员工 + 员工码绑定）
Route::group('meishida/merchant/staff', function () {
    Route::get('lst', [app\controller\api\meishida\MerchantStaffController::class, 'lst']);
    Route::post('add', [app\controller\api\meishida\MerchantStaffController::class, 'add']);
    Route::post('remove', [app\controller\api\meishida\MerchantStaffController::class, 'remove']);
    // D-778: 员工分组（运营/销售/客服/财务/只读）
    Route::get('groups', [app\controller\api\meishida\MerchantStaffController::class, 'groups']);
    Route::post('group', [app\controller\api\meishida\MerchantStaffController::class, 'setGroup']);
    Route::post('code', [app\controller\api\meishida\MerchantStaffController::class, 'code']);
    Route::get('codes', [app\controller\api\meishida\MerchantStaffController::class, 'codes']);
    // D-568: 员工码小程序码图
    Route::get('code-image', [app\controller\api\meishida\MerchantStaffController::class, 'codeImage']);
    Route::post('bind', [app\controller\api\meishida\MerchantStaffController::class, 'bind']);
})->middleware(UserTokenMiddleware::class);

// D-566: 平台业务员（申请 / 我的状态 / 推广码）
Route::group('meishida/platform-staff', function () {
    Route::get('my', [app\controller\api\meishida\PlatformStaffController::class, 'my']);
    Route::post('apply', [app\controller\api\meishida\PlatformStaffController::class, 'apply']);
    Route::get('codes', [app\controller\api\meishida\PlatformStaffController::class, 'codes']);
    // D-568: 推广码小程序码图
    Route::get('code-image', [app\controller\api\meishida\PlatformStaffController::class, 'codeImage']);
    Route::post('code', [app\controller\api\meishida\PlatformStaffController::class, 'code']);
    Route::post('toggle', [app\controller\api\meishida\PlatformStaffController::class, 'toggle']);
})->middleware(UserTokenMiddleware::class);

// D-527: G8 会员（买家 0 元）
Route::group('meishida/member', function () {
    Route::get('plans', [app\controller\api\meishida\MemberController::class, 'plans']);
    Route::get('status', [app\controller\api\meishida\MemberController::class, 'status']);
    Route::post('join', [app\controller\api\meishida\MemberController::class, 'join']);
})->middleware(UserTokenMiddleware::class);

Route::group('meishida/merchant/member', function () {
    Route::get('status', [app\controller\api\meishida\MerchantMemberController::class, 'status']);
    Route::post('join', [app\controller\api\meishida\MerchantMemberController::class, 'join']);
})->middleware(UserTokenMiddleware::class);

// D-532: G9 商家限购配置（小程序买家 token + 商家管理员绑定）
Route::group('meishida/merchant/limit', function () {
    Route::get('lst', [app\controller\api\meishida\MerchantLimitController::class, 'lst']);
    Route::post('save', [app\controller\api\meishida\MerchantLimitController::class, 'save']);
    Route::post('toggle', [app\controller\api\meishida\MerchantLimitController::class, 'toggle']);
})->middleware(UserTokenMiddleware::class);

// D-523: G7 开屏/弹窗/专题
Route::group('meishida/promo', function () {
    Route::get('boot', [app\controller\api\meishida\PromoController::class, 'boot']);
    Route::get('topic/:id', [app\controller\api\meishida\PromoController::class, 'topic']);
})->middleware(UserTokenMiddleware::class);

// D-537: G10 大促会场
Route::group('meishida/promotion', function () {
    Route::get('current', [app\controller\api\meishida\PromotionController::class, 'current']);
})->middleware(UserTokenMiddleware::class);

// D-519: G6 业务员/商家佣金看板
Route::group('meishida/brokerage', function () {
    Route::get('summary', [app\controller\api\meishida\BrokerageController::class, 'summary']);
    Route::get('records', [app\controller\api\meishida\BrokerageController::class, 'records']);
    // 2026-12-12 P1：现行佣金口径（分润规则 + 提现配置实时读取；修复 D-744 只写了控制器未挂路由 → 接口不存在）
    Route::get('config', [app\controller\api\meishida\BrokerageController::class, 'config']);
})->middleware(UserTokenMiddleware::class);

Route::group('meishida/merchant/brokerage', function () {
    Route::get('summary', [app\controller\api\meishida\MerchantBrokerageController::class, 'summary']);
    Route::get('records', [app\controller\api\meishida\MerchantBrokerageController::class, 'records']);
})->middleware(UserTokenMiddleware::class);

// 2026-12-14 修复：前端调用 ad/list 但只注册了 ad/lst → 接口不存在（供应大厅入口弹 toast）
Route::get('meishida/ad/list', [app\controller\api\meishida\AdController::class, 'list']);

// D-546: C 端广告位（J3）
Route::group('meishida/ad', function () {
    Route::get('lst', [app\controller\api\meishida\AdController::class, 'lst']);
    Route::post('event', [app\controller\api\meishida\AdController::class, 'event']);
})->middleware(UserTokenMiddleware::class);

// D-547: 买家客服入口（J5，HTTP；平台客服不依赖 WebSocket）
Route::group('meishida/kefu', function () {
    Route::get('entry', [app\controller\api\meishida\KefuController::class, 'entry']);
    Route::get('history', [app\controller\api\meishida\KefuController::class, 'history']);
    Route::get('sessions', [app\controller\api\meishida\KefuController::class, 'sessions']);
    Route::get('phrases', [app\controller\api\meishida\KefuController::class, 'phrases']);
    Route::post('send', [app\controller\api\meishida\KefuController::class, 'send']);
})->middleware(UserTokenMiddleware::class);

// D-547: 商家客服 HTTP 工作台（J5；买家 token + 商家员工绑定）
Route::group('meishida/merchant/kefu', function () {
    Route::get('sessions', [app\controller\api\meishida\MerchantKefuController::class, 'sessions']);
    Route::get('history', [app\controller\api\meishida\MerchantKefuController::class, 'history']);
    Route::post('reply', [app\controller\api\meishida\MerchantKefuController::class, 'reply']);
    Route::get('phrases', [app\controller\api\meishida\MerchantKefuController::class, 'phrases']);
})->middleware(UserTokenMiddleware::class);

// 站内消息中心（P0 路由收敛 1.0.267）：原 D-585（lst/unread/read）与 D-452（summary/lst/read/:id/read-all）
// 两组同前缀路由合并为单一入口 NoticeController；lst 返回超集字段，旧版小程序/旧页面兼容。
// 修复：原两组 route 重复注册 lst，先注册的 D-585 覆盖 D-452 → merchant-notice 页面 unread/status/time_text 丢失。
Route::group('meishida/notice', function () {
    Route::get('lst', [app\controller\api\meishida\NoticeController::class, 'lst']);
    Route::get('unread', [app\controller\api\meishida\NoticeController::class, 'unread']);
    Route::get('summary', [app\controller\api\meishida\NoticeController::class, 'summary']);
    Route::post('read', [app\controller\api\meishida\NoticeController::class, 'read']);
    Route::post('read-all', [app\controller\api\meishida\NoticeController::class, 'readAll']);
    Route::post('read/:id', [app\controller\api\meishida\NoticeController::class, 'readById']);
})->middleware(UserTokenMiddleware::class);

// D-545: C 端商户分组（J2）
Route::group('meishida/merchant-group', function () {
    Route::get('lst', [app\controller\api\meishida\MerchantGroupController::class, 'lst']);
    Route::get('merchants', [app\controller\api\meishida\MerchantGroupController::class, 'merchants']);
})->middleware(UserTokenMiddleware::class);

Route::group('meishida/merchant/report', function () {
    Route::get('dashboard', [app\controller\api\meishida\MerchantReportController::class, 'dashboard']);
})->middleware(UserTokenMiddleware::class);

// D-513: G5 签到 + 积分明细
Route::group('meishida/sign', function () {
    Route::get('info', [app\controller\api\meishida\SignController::class, 'info']);
    Route::post('create', [app\controller\api\meishida\SignController::class, 'create']);
})->middleware(UserTokenMiddleware::class);

Route::group('meishida/integral', function () {
    Route::get('records', [app\controller\api\meishida\SignController::class, 'integralRecords']);
})->middleware(UserTokenMiddleware::class);

// D-514: G5 积分兑换权益
Route::group('meishida/points', function () {
    Route::get('goods', [app\controller\api\meishida\PointsController::class, 'goods']);
    Route::post('exchange', [app\controller\api\meishida\PointsController::class, 'exchange']);
    Route::get('records', [app\controller\api\meishida\PointsController::class, 'records']);
})->middleware(UserTokenMiddleware::class);

// P5-1: 采购大厅三级类目（独立于商品分类）
Route::get('meishida/market/category/tree', [app\controller\api\meishida\MarketCategoryController::class, 'tree']);

// P0-E: 商品分类体系 v3（一/二级 + 兜底层，表 msd_cate_def）
// tree/map 公开只读（C 端首页/分类页/迁移期双读）；classify 挂 UserToken，
// 但 UserTokenMiddleware(false) 允许游客（后台「AI 判定测试」复用本接口，无买家 token）。
Route::get('meishida/cate/tree', [app\controller\api\meishida\CateController::class, 'tree']);
Route::get('meishida/cate/map', [app\controller\api\meishida\CateController::class, 'map']);
Route::post('meishida/cate/classify', [app\controller\api\meishida\CateController::class, 'classify'])
    ->middleware(UserTokenMiddleware::class, false);

// P5-2: 供应/大宗批发 + 供应商主体 + 年框
Route::group('meishida/market/supply', function () {
    Route::post('supplier/apply', [app\controller\api\meishida\MarketSupplyController::class, 'supplierApply']);
    Route::get('supplier/mine', [app\controller\api\meishida\MarketSupplyController::class, 'supplierMine']);
    Route::post('create', [app\controller\api\meishida\MarketSupplyController::class, 'create']);
    Route::get('lst', [app\controller\api\meishida\MarketSupplyController::class, 'hall']);
    Route::get('detail/:id', [app\controller\api\meishida\MarketSupplyController::class, 'detail']);
    // P0 合规：货源联系方式申请（脱敏展示 → 申请后可见/拨号 + 留痕）
    Route::post('contact/apply', [app\controller\api\meishida\MarketSupplyController::class, 'contactApply']);
    Route::get('mine', [app\controller\api\meishida\MarketSupplyController::class, 'mine']);
    Route::post('off/:id', [app\controller\api\meishida\MarketSupplyController::class, 'off']);
    Route::post('framework/create', [app\controller\api\meishida\MarketSupplyController::class, 'frameworkCreate']);
    Route::get('framework/mine', [app\controller\api\meishida\MarketSupplyController::class, 'frameworkMine']);
})->middleware(UserTokenMiddleware::class);

// P5-3: 撮合匹配 + 撮合中心
Route::group('meishida/match', function () {
    Route::get('center', [app\controller\api\meishida\MatchController::class, 'center']);
    Route::get('mine', [app\controller\api\meishida\MatchController::class, 'mine']);
    Route::get('rfq/:rfqId', [app\controller\api\meishida\MatchController::class, 'rfqMatches']);
    Route::post('generate', [app\controller\api\meishida\MatchController::class, 'generate']);
    Route::get('quotes/mine', [app\controller\api\meishida\MatchController::class, 'myQuotes']);
    Route::post('status', [app\controller\api\meishida\MatchController::class, 'updateStatus']);
})->middleware(UserTokenMiddleware::class);

Route::group('meishida/rfq', function () {
    Route::post('create', [app\controller\api\meishida\RfqController::class, 'create']);
    Route::get('lst', [app\controller\api\meishida\RfqController::class, 'lst']);
    Route::get('detail/:id', [app\controller\api\meishida\RfqController::class, 'detail']);
    Route::post('close/:id', [app\controller\api\meishida\RfqController::class, 'close']);
    Route::post('quote', [app\controller\api\meishida\RfqController::class, 'quote']);
    Route::get('quotes/:id', [app\controller\api\meishida\RfqController::class, 'quotes']);
    Route::post('choose/:id', [app\controller\api\meishida\RfqController::class, 'choose']);
    Route::get('mine', [app\controller\api\meishida\RfqController::class, 'mine']);
    // D-410 撮合订单（RFQ 转订单）
    Route::post('to-order', [app\controller\api\meishida\RfqController::class, 'toOrder']);
    Route::get('order/mine', [app\controller\api\meishida\RfqController::class, 'orderMine']);
    Route::post('order/confirm', [app\controller\api\meishida\RfqController::class, 'orderConfirm']);
    // L-18 合同/定金/履约登记（不接真实支付）
    Route::post('order/contract', [app\controller\api\meishida\RfqController::class, 'orderContract']);
    Route::post('order/perform', [app\controller\api\meishida\RfqController::class, 'orderPerform']);
    Route::get('order/log/:id', [app\controller\api\meishida\RfqController::class, 'orderLog']);
    // 方案 A 线下收款确认（买家提交凭证 → 卖家/平台确认收款）
    Route::post('order/pay-apply', [app\controller\api\meishida\RfqController::class, 'orderPayApply']);
    Route::post('order/pay-confirm', [app\controller\api\meishida\RfqController::class, 'orderPayConfirm']);
    Route::get('order/receipt/:id', [app\controller\api\meishida\RfqController::class, 'orderReceipt']);
    Route::get('order/:id', [app\controller\api\meishida\RfqController::class, 'orderDetail']);
})->middleware(UserTokenMiddleware::class);

// D-403: 担保交易两段式（卖家定价 → 买家确认 → 支付）
Route::group('meishida/order', function () {
    Route::get('seller/pending', [app\controller\api\meishida\MeishidaOrderController::class, 'sellerPending']);
    // 2026-12-14 商户订单只读列表（含同城单；不提供发货等写操作）
    Route::get('seller/list', [app\controller\api\meishida\MeishidaOrderController::class, 'sellerList']);
    Route::post('seller/quote', [app\controller\api\meishida\MeishidaOrderController::class, 'sellerQuote']);
    Route::post('buyer/confirm', [app\controller\api\meishida\MeishidaOrderController::class, 'buyerConfirm']);
    Route::get('buyer/pending-count', [app\controller\api\meishida\MeishidaOrderController::class, 'buyerPendingCount']);
    // K：买家取消/删除订单（仅未支付可取消，仅终态可删除）
    Route::post('cancel', [app\controller\api\meishida\MeishidaOrderController::class, 'cancel']);
    Route::post('delete', [app\controller\api\meishida\MeishidaOrderController::class, 'delete']);
    Route::get('stage/:id', [app\controller\api\meishida\MeishidaOrderController::class, 'stage']);
    // L：微信「订单管理」path 对接（按 order_sn 直查本人订单详情，常规支付 out_trade_no 为组单号）
    Route::get('detail-by-sn', [app\controller\api\store\order\StoreOrder::class, 'detailBySn']);
})->middleware(UserTokenMiddleware::class);

// D-406: 售后理赔（确认收货后 48h，货损/少件/其他）
Route::group('meishida/after-sale', function () {
    Route::post('apply', [app\controller\api\meishida\AfterSaleController::class, 'apply']);
    Route::get('mine', [app\controller\api\meishida\AfterSaleController::class, 'mine']);
    Route::get('seller/pending', [app\controller\api\meishida\AfterSaleController::class, 'sellerPending']);
    Route::post('audit', [app\controller\api\meishida\AfterSaleController::class, 'audit']);
    Route::post('cancel', [app\controller\api\meishida\AfterSaleController::class, 'cancel']);
})->middleware(UserTokenMiddleware::class);

// D-574: M1 分销推广（推广员 / 分享 / 有效访客 / 奖励 / 里程碑）
Route::group('meishida/promoter', function () {
    Route::post('apply', [app\controller\api\meishida\PromoterController::class, 'apply']);
    Route::get('info', [app\controller\api\meishida\PromoterController::class, 'info']);
    Route::post('share', [app\controller\api\meishida\PromoterController::class, 'share']);
    Route::post('visit', [app\controller\api\meishida\PromoterController::class, 'visit']);
    Route::get('rewards', [app\controller\api\meishida\PromoterController::class, 'rewards']);
    Route::get('customers', [app\controller\api\meishida\PromoterController::class, 'customers']);
    Route::get('qr', [app\controller\api\meishida\PromoterController::class, 'qr']);
    Route::get('milestones', [app\controller\api\meishida\PromoterController::class, 'milestones']);
})->middleware(UserTokenMiddleware::class);

// D-813 刀4：私信（达人 × 商户，仅招募上下文）
Route::group('meishida/im', function () {
    Route::post('open', [app\controller\api\meishida\ImController::class, 'open']);
    Route::get('sessions', [app\controller\api\meishida\ImController::class, 'sessions']);
    Route::get('history', [app\controller\api\meishida\ImController::class, 'history']);
    Route::post('send', [app\controller\api\meishida\ImController::class, 'send']);
    Route::get('unread', [app\controller\api\meishida\ImController::class, 'unread']);
})->middleware(UserTokenMiddleware::class);
// D-813: 达人招募闭环（刀2+刀3）：商户发招募/选中/成交，达人报名/我的接单
Route::group('meishida/star-recruit', function () {
    Route::post('publish', [app\controller\api\meishida\StarRecruitController::class, 'publish']);
    Route::get('merchant-lst', [app\controller\api\meishida\StarRecruitController::class, 'merchantLst']);
    Route::post('close', [app\controller\api\meishida\StarRecruitController::class, 'close']);
    Route::get('apply-lst', [app\controller\api\meishida\StarRecruitController::class, 'applyLst']);
    Route::post('select', [app\controller\api\meishida\StarRecruitController::class, 'selectStar']);
    Route::post('deal-create', [app\controller\api\meishida\StarRecruitController::class, 'dealCreate']);
    Route::get('deal-lst', [app\controller\api\meishida\StarRecruitController::class, 'dealLst']);
    Route::get('hall', [app\controller\api\meishida\StarRecruitController::class, 'hall']);
    Route::get('detail', [app\controller\api\meishida\StarRecruitController::class, 'detail']);
    Route::post('apply', [app\controller\api\meishida\StarRecruitController::class, 'apply']);
    Route::get('my-board', [app\controller\api\meishida\StarRecruitController::class, 'myBoard']);
})->middleware(UserTokenMiddleware::class);
// D-813: 达人广场（刀1 认证与档案）
Route::group('meishida/star', function () {
    Route::get('lst', [app\controller\api\meishida\StarController::class, 'lst']);
    Route::get('rank', [app\controller\api\meishida\StarController::class, 'rank']);
    Route::get('detail/:uid', [app\controller\api\meishida\StarController::class, 'detail']);
    Route::get('my', [app\controller\api\meishida\StarController::class, 'my']);
    Route::post('apply', [app\controller\api\meishida\StarController::class, 'apply']);
})->middleware(UserTokenMiddleware::class);

// D-628: M3 提现（统一奖励池）
Route::group('meishida/withdraw', function () {
    Route::get('config', [app\controller\api\meishida\WithdrawController::class, 'config']);
    Route::post('apply', [app\controller\api\meishida\WithdrawController::class, 'apply']);
    Route::get('lst', [app\controller\api\meishida\WithdrawController::class, 'lst']);
    Route::post('cancel', [app\controller\api\meishida\WithdrawController::class, 'cancel']);
})->middleware(UserTokenMiddleware::class);

// D-575/D-729: 收藏/关注（商品 type=1，商户 type=10）
Route::group('meishida/relation', function () {
    Route::get('check', [app\controller\api\meishida\RelationController::class, 'check']);
    Route::get('product/lst', [app\controller\api\meishida\RelationController::class, 'productLst']);
    Route::get('merchant/lst', [app\controller\api\meishida\RelationController::class, 'merchantLst']);
    Route::post('create', [app\controller\api\meishida\RelationController::class, 'create']);
    Route::post('delete', [app\controller\api\meishida\RelationController::class, 'delete']);
})->middleware(UserTokenMiddleware::class);

// D-734: 个人资料（头像/昵称）；上传走 /api/upload/image/file
Route::group('meishida/profile', function () {
    Route::post('avatar', [app\controller\api\meishida\ProfileController::class, 'avatar']);
    Route::post('nickname', [app\controller\api\meishida\ProfileController::class, 'nickname']);
})->middleware(UserTokenMiddleware::class);

Route::group('meishida/merchant', function () {
    // D-396: 商家 VIP/卖点接口（vip/save 需商家绑定，selling-points 登录即可）
    Route::get('vip', [app\controller\api\meishida\MerchantController::class, 'vip']);
    Route::get('selling-points', [app\controller\api\meishida\MerchantController::class, 'sellingPoints']);
    Route::post('selling-point/save', [app\controller\api\meishida\MerchantController::class, 'savePoints']);
    // D-424: 商家经营指标（阶段 4 / B2）
    Route::get('stats', [app\controller\api\meishida\MerchantStatsController::class, 'stats']);
})->middleware(UserTokenMiddleware::class);

// D-426: 商家入驻申请（B5）
Route::group('meishida/merchant-apply', function () {
    Route::post('create', [app\controller\api\meishida\MerchantApplyController::class, 'create']);
    Route::post('update/:id', [app\controller\api\meishida\MerchantApplyController::class, 'update']);
    Route::get('mine', [app\controller\api\meishida\MerchantApplyController::class, 'mine']);
    Route::get('detail/:id', [app\controller\api\meishida\MerchantApplyController::class, 'detail']);
})->middleware(UserTokenMiddleware::class);

// D-428: 商家认证（A2：L1 主体 / L2 食品资质 / L3 冷链 / L4 实地）
Route::group('meishida/merchant/cert', function () {
    Route::post('submit', [app\controller\api\meishida\MerchantCertController::class, 'submit']);
    Route::get('mine', [app\controller\api\meishida\MerchantCertController::class, 'mine']);
    Route::get('detail/:id', [app\controller\api\meishida\MerchantCertController::class, 'detail']);
})->middleware(UserTokenMiddleware::class);

// D-437: 商家店铺资料（B6：冷链能力/卖点维护 + 认证状态）
Route::group('meishida/merchant/profile', function () {
    Route::get('detail', [app\controller\api\meishida\MerchantProfileController::class, 'detail']);
    Route::post('save', [app\controller\api\meishida\MerchantProfileController::class, 'save']);
    Route::post('reject/read', [app\controller\api\meishida\MerchantProfileController::class, 'markRejectRead']);
})->middleware(UserTokenMiddleware::class);

// D-787: 商家运费设置（修改走平台审核）
Route::group('meishida/merchant/freight', function () {
    Route::get('detail', [app\controller\api\meishida\MerchantFreightController::class, 'detail']);
    Route::post('save', [app\controller\api\meishida\MerchantFreightController::class, 'save']);
})->middleware(UserTokenMiddleware::class);

// D-577: 店铺图集（商家上传 + 买家展示）
Route::group('meishida/shop/gallery', function () {
    Route::get('lst', [app\controller\api\meishida\MerchantGalleryController::class, 'buyerList']);
})->middleware(UserTokenMiddleware::class);
Route::group('meishida/merchant/gallery', function () {
    Route::get('lst', [app\controller\api\meishida\MerchantGalleryController::class, 'mine']);
    Route::post('save', [app\controller\api\meishida\MerchantGalleryController::class, 'save']);
    Route::post('remove', [app\controller\api\meishida\MerchantGalleryController::class, 'remove']);
})->middleware(UserTokenMiddleware::class);

// D-439: 平台审核台（入驻申请 / 商家认证）
Route::group('meishida/review', function () {    Route::get('summary', [app\controller\api\meishida\MerchantReviewController::class, 'summary']);
    Route::get('apply', [app\controller\api\meishida\MerchantReviewController::class, 'applyList']);
    Route::get('cert', [app\controller\api\meishida\MerchantReviewController::class, 'certList']);
    Route::get('platform', [app\controller\api\meishida\MerchantReviewController::class, 'platformList']);
    Route::post('apply/audit', [app\controller\api\meishida\MerchantReviewController::class, 'applyAudit']);
    Route::post('cert/audit', [app\controller\api\meishida\MerchantReviewController::class, 'certAudit']);
    Route::post('platform/audit', [app\controller\api\meishida\MerchantReviewController::class, 'platformAudit']);
    // D-780: 店铺资料修改审核
    Route::get('profile', [app\controller\api\meishida\MerchantReviewController::class, 'profileList']);
    Route::post('profile/audit', [app\controller\api\meishida\MerchantReviewController::class, 'profileAudit']);
    // D-787: 卖家运费修改审核
    Route::get('freight', [app\controller\api\meishida\MerchantReviewController::class, 'freightList']);
    Route::post('freight/audit', [app\controller\api\meishida\MerchantReviewController::class, 'freightAudit']);
    // D-578: M1-6 推广奖励人工审核队列（待结算/冻结/拉黑）
    Route::get('promoter', [app\controller\api\meishida\PromoterReviewController::class, 'rewardList']);
    Route::post('promoter/audit', [app\controller\api\meishida\PromoterReviewController::class, 'rewardAudit']);
    Route::get('promoter/blacklist', [app\controller\api\meishida\PromoterReviewController::class, 'blacklist']);
    Route::post('promoter/blacklist/add', [app\controller\api\meishida\PromoterReviewController::class, 'blacklistAdd']);
    Route::post('promoter/blacklist/toggle', [app\controller\api\meishida\PromoterReviewController::class, 'blacklistToggle']);
})->middleware(UserTokenMiddleware::class);

// P1-3 服务商工作台
    Route::group('meishida/service-provider', function () {
    Route::get('overview', [app\controller\api\meishida\ServiceProviderController::class, 'overview']);
    Route::get('merchants', [app\controller\api\meishida\ServiceProviderController::class, 'merchants']);
    Route::get('orders', [app\controller\api\meishida\ServiceProviderController::class, 'orders']);
    Route::get('team', [app\controller\api\meishida\ServiceProviderController::class, 'team']);
    Route::get('bindings', [app\controller\api\meishida\ServiceProviderController::class, 'bindings']);
    Route::post('bind', [app\controller\api\meishida\ServiceProviderController::class, 'bind']);
    // 角色9 P1-2：服务商拓展商户（申请 → 平台审核 → 写商户归属）
    Route::post('merchant-apply', [app\controller\api\meishida\ServiceProviderController::class, 'merchantApplySave']);
    Route::get('merchant-applies', [app\controller\api\meishida\ServiceProviderController::class, 'merchantApplies']);
})->middleware(UserTokenMiddleware::class);

// P2-2 社区团购
Route::group('meishida/group', function () {
    Route::get('leader/overview', [app\controller\api\meishida\GroupBuyController::class, 'leaderOverview']);
    Route::get('leader/lst', [app\controller\api\meishida\GroupBuyController::class, 'leaderActivities']);
    Route::post('leader/save', [app\controller\api\meishida\GroupBuyController::class, 'saveActivity']);
    Route::get('leader/orders', [app\controller\api\meishida\GroupBuyController::class, 'activityOrders']);
    Route::post('leader/freight', [app\controller\api\meishida\GroupBuyController::class, 'adjustFreight']);
    Route::post('leader/close', [app\controller\api\meishida\GroupBuyController::class, 'closeActivity']);
    Route::post('leader/pickup', [app\controller\api\meishida\GroupBuyController::class, 'pickupOrder']);
    Route::get('leader/settlements', [app\controller\api\meishida\GroupBuyController::class, 'leaderSettlements']);
    Route::get('pickup-point/lst', [app\controller\api\meishida\GroupBuyController::class, 'pointLst']);
    Route::post('pickup-point/save', [app\controller\api\meishida\GroupBuyController::class, 'pointSave']);
    Route::post('pickup-point/remove', [app\controller\api\meishida\GroupBuyController::class, 'pointRemove']);
    Route::get('hall', [app\controller\api\meishida\GroupBuyController::class, 'hall']);
    Route::get('detail/:activityId', [app\controller\api\meishida\GroupBuyController::class, 'detail']);
    Route::post('join', [app\controller\api\meishida\GroupBuyController::class, 'join']);
    // 角色7 P1-2：团购订单支付（复用小程序微信支付；受限时降级联系客服）
    Route::post('pay', [app\controller\api\meishida\GroupBuyController::class, 'pay']);
    // 角色7 P1-4：提货价/团价下限查询（团长端前端双校验）
    Route::get('price-floor', [app\controller\api\meishida\GroupBuyController::class, 'priceFloor']);
    Route::get('delivery/lst', [app\controller\api\meishida\GroupDeliveryController::class, 'lst']);
    Route::get('delivery/detail/:batchId', [app\controller\api\meishida\GroupDeliveryController::class, 'detail']);
    Route::post('delivery/generate', [app\controller\api\meishida\GroupDeliveryController::class, 'generate']);
    Route::post('delivery/status', [app\controller\api\meishida\GroupDeliveryController::class, 'status']);
    Route::get('delivery/receipts', [app\controller\api\meishida\GroupDeliveryController::class, 'receiptLst']);
    Route::post('delivery/receipt/save', [app\controller\api\meishida\GroupDeliveryController::class, 'receiptSave']);
    Route::post('delivery/exception/report', [app\controller\api\meishida\GroupDeliveryExceptionController::class, 'report']);
    Route::get('delivery/exception/lst', [app\controller\api\meishida\GroupDeliveryExceptionController::class, 'lst']);
    Route::get('delivery/exception/detail/:exceptionId', [app\controller\api\meishida\GroupDeliveryExceptionController::class, 'detail']);
})->middleware(UserTokenMiddleware::class);

// B2b 支付渠道探针（游客可读，仅下发渠道与开关状态，不含任何密钥）
// 决策：自营直供 → b2b / 撮合交易 → offline / 未切换 → jsapi
Route::get('meishida/pay/channel', [app\controller\api\meishida\B2bPayController::class, 'channel'])
    ->middleware(UserTokenMiddleware::class, false);

// P2-1 团长中心（一级/二级）
Route::group('meishida/leader', function () {
    Route::get('my', [app\controller\api\meishida\LeaderController::class, 'my']);
    Route::post('apply', [app\controller\api\meishida\LeaderController::class, 'apply']);
    Route::post('set-sub', [app\controller\api\meishida\LeaderController::class, 'setSub']);
    Route::get('team', [app\controller\api\meishida\LeaderController::class, 'team']);
})->middleware(UserTokenMiddleware::class);

// 分销员双通道申请（商户分销员 / 平台分销员）
Route::group('meishida/distributor-apply', function () {
    Route::get('my', [app\controller\api\meishida\DistributorApplyController::class, 'my']);
    Route::get('merchants', [app\controller\api\meishida\DistributorApplyController::class, 'merchants']);
    Route::post('submit', [app\controller\api\meishida\DistributorApplyController::class, 'submit']);
    Route::get('merchant/lst', [app\controller\api\meishida\DistributorApplyController::class, 'merchantList']);
    Route::post('merchant/audit', [app\controller\api\meishida\DistributorApplyController::class, 'merchantAudit']);
})->middleware(UserTokenMiddleware::class);

// P1-4 推广员中心 / 分销员工作台
Route::group('meishida/promoter-center', function () {
    Route::get('overview', [app\controller\api\meishida\PromoterCenterController::class, 'promoterOverview']);
    Route::get('merchants', [app\controller\api\meishida\PromoterCenterController::class, 'promoterMerchants']);
    Route::post('upgrade', [app\controller\api\meishida\PromoterCenterController::class, 'upgrade']);
})->middleware(UserTokenMiddleware::class);
Route::group('meishida/distributor-workbench', function () {
    Route::get('overview', [app\controller\api\meishida\PromoterCenterController::class, 'distributorOverview']);
    Route::get('merchants', [app\controller\api\meishida\PromoterCenterController::class, 'distributorMerchants']);
})->middleware(UserTokenMiddleware::class);

// D-785: 区域合伙人（省/市）
Route::group('meishida/region-partner', function () {
    Route::get('mine', [app\controller\api\meishida\RegionPartnerController::class, 'mine']);
    // 角色8 P1-1：区域合伙人自助申请（省/市，走统一入驻审核台）
    Route::post('apply', [app\controller\api\meishida\RegionPartnerController::class, 'apply']);
    // 角色8 P1-1：区域商户拓展——帮录商户（初审提交）
    Route::get('merchant-apply/lst', [app\controller\api\meishida\RegionPartnerController::class, 'merchantApplies']);
    Route::post('merchant-apply/save', [app\controller\api\meishida\RegionPartnerController::class, 'merchantApplySave']);
    Route::get('workbench', [app\controller\api\meishida\RegionPartnerController::class, 'workbench']);
    Route::get('team', [app\controller\api\meishida\RegionPartnerController::class, 'team']);
    Route::get('merchants', [app\controller\api\meishida\RegionPartnerController::class, 'merchants']);
    Route::get('orders', [app\controller\api\meishida\RegionPartnerController::class, 'orders']);
    Route::get('bills', [app\controller\api\meishida\RegionPartnerController::class, 'bills']);
    Route::post('bill/generate', [app\controller\api\meishida\RegionPartnerController::class, 'billGenerate']);
    Route::post('bill/confirm', [app\controller\api\meishida\RegionPartnerController::class, 'billConfirm']);
    Route::get('payouts', [app\controller\api\meishida\RegionPartnerController::class, 'payouts']);
    Route::post('invite/create', [app\controller\api\meishida\RegionPartnerController::class, 'inviteCreate']);
    Route::get('invite/qr', [app\controller\api\meishida\RegionPartnerController::class, 'inviteQr']);
    Route::get('invite/lst', [app\controller\api\meishida\RegionPartnerController::class, 'inviteList']);
    Route::post('invite/toggle', [app\controller\api\meishida\RegionPartnerController::class, 'inviteToggle']);
    Route::post('invite/bind', [app\controller\api\meishida\RegionPartnerController::class, 'inviteBind']);
    Route::get('lst', [app\controller\api\meishida\RegionPartnerController::class, 'lst']);
    Route::post('assign', [app\controller\api\meishida\RegionPartnerController::class, 'assign']);
    Route::post('remove', [app\controller\api\meishida\RegionPartnerController::class, 'remove']);
})->middleware(UserTokenMiddleware::class);

// D-3 角色快捷入口（小程序）
Route::group('meishida/quick-entry', function () {
    Route::get('lst', [app\controller\api\meishida\QuickEntryController::class, 'lst']);
})->middleware(UserTokenMiddleware::class);

// 阶段1 价格模块（方案 10-方案 20261201 §2，小程序商户端）
Route::group('meishida/product-pricing', function () {
    Route::get('detail/:productId', [app\controller\api\meishida\ProductPricingController::class, 'detail']);
    Route::post('tiers', [app\controller\api\meishida\ProductPricingController::class, 'saveTiers']);
    Route::post('preview', [app\controller\api\meishida\ProductPricingController::class, 'preview']);
    Route::post('customer-prices', [app\controller\api\meishida\ProductPricingController::class, 'saveCustomerPrices']);
    Route::get('below-cost/check/:productId', [app\controller\api\meishida\ProductPricingController::class, 'belowCostCheck']);
    Route::post('below-cost/confirm', [app\controller\api\meishida\ProductPricingController::class, 'belowCostConfirm']);
    Route::get('groups', [app\controller\api\meishida\ProductPricingController::class, 'groups']);
    Route::post('group/save', [app\controller\api\meishida\ProductPricingController::class, 'saveGroup']);
    Route::get('group/members/:groupId', [app\controller\api\meishida\ProductPricingController::class, 'groupMembers']);
    Route::post('group/members', [app\controller\api\meishida\ProductPricingController::class, 'setGroupMembers']);
    Route::get('delivery-rule', [app\controller\api\meishida\ProductPricingController::class, 'deliveryRule']);
    Route::post('delivery-rule/ack', [app\controller\api\meishida\ProductPricingController::class, 'ackDeliveryRule']);
})->middleware(UserTokenMiddleware::class);

// 阶段5 自配送设置（小程序商户端）
Route::group('meishida/delivery', function () {
    Route::get('self-config', [app\controller\api\meishida\DeliveryController::class, 'selfConfig']);
    Route::post('self-config', [app\controller\api\meishida\DeliveryController::class, 'saveSelfConfig']);
})->middleware(UserTokenMiddleware::class);

// 阶段5 切片5.2 配送轨迹（商户接单/取货/送达 + 照片；买家可查看本人订单）
Route::group('meishida/delivery/track', function () {
    Route::get('lst', [app\controller\api\meishida\DeliveryTrackController::class, 'lst']);
    Route::post('node', [app\controller\api\meishida\DeliveryTrackController::class, 'node']);
    Route::get('detail/:orderId', [app\controller\api\meishida\DeliveryTrackController::class, 'detail']);
})->middleware(UserTokenMiddleware::class);

// P1 服务商/团长入驻申请（小程序）
Route::group('meishida/role-apply', function () {
    Route::get('my', [app\controller\api\meishida\RoleApplyController::class, 'my']);
    Route::post('submit', [app\controller\api\meishida\RoleApplyController::class, 'submit']);
})->middleware(UserTokenMiddleware::class);

// 阶段2 分润（小程序商户端）· 2026-12-27 fix wave 1（W1-H）：
//   旧引擎口径读接口 summary / orders / rule（20-80 等旧规则）→ HTTP 410 + code=RULE_RETIRED；
//   保留 live 读接口：mine（角色收益流水）/ settle-summary（我的页摘要，统一口径）。
//   两线固定方案读 /m6/api/profit/line/list。
Route::group('meishida/profit', function () {
    Route::get('summary', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('orders', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('rule', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('mine', [app\controller\api\meishida\ProfitController::class, 'mine']);
    // 2026-12-25：我的页「待结算/分润」摘要（统一口径，只读本人；分销员+供货方）
    Route::get('settle-summary', [app\controller\api\meishida\ProfitController::class, 'settleSummary']);
})->middleware(UserTokenMiddleware::class);

// D-456: 人气榜周榜（D-456 快照）
Route::group('meishida/rank', function () {
    Route::get('week', [app\controller\api\meishida\MerchantRankController::class, 'week']);
})->middleware(UserTokenMiddleware::class);

// D-452: 站内通知（入驻/认证审核结果）——P0 1.0.267 已并入上方 meishida/notice 单一入口
// （原 summary/lst/read/:id/read-all 路由与 D-585 重复；现由 NoticeController 统一提供，保持路径兼容；
//   MerchantNoticeController 保留为兼容壳，不再注册路由）

// D-472: 订阅消息模板下发（仅启用项，供 wx.requestSubscribeMessage）
Route::group('meishida/subscribe', function () {
    Route::get('templates', [app\controller\api\meishida\SubscribeController::class, 'templates']);
})->middleware(UserTokenMiddleware::class);

// D-474: 采购需求偏好（A4：只影响推荐，不参与定价）
Route::group('meishida/buyer', function () {
    Route::get('pref', [app\controller\api\meishida\BuyerPrefController::class, 'detail']);
    Route::post('pref', [app\controller\api\meishida\BuyerPrefController::class, 'save']);
    // D-475: 采购商等级（A3：只给服务权益，不参与定价）
    Route::get('level', [app\controller\api\meishida\BuyerLevelController::class, 'detail']);
    // P0-1: 买家采购资质认证（提交申请 / 我的认证状态）
    Route::post('auth/apply', [app\controller\api\meishida\BuyerAuthController::class, 'apply']);
    Route::get('auth/mine', [app\controller\api\meishida\BuyerAuthController::class, 'mine']);
    // P0-1 兼容 C03 验收基线路径（/buyer/cert/submit ↔ /buyer/auth/apply，同一实现）
    Route::post('cert/submit', [app\controller\api\meishida\BuyerAuthController::class, 'apply']);
    Route::get('cert/mine', [app\controller\api\meishida\BuyerAuthController::class, 'mine']);
})->middleware(UserTokenMiddleware::class);

// D-477: 商家客户 CRM（E3/E4：访客/意向/老客户 + 跟进记录）
Route::group('meishida/merchant/customers', function () {
    Route::get('lst', [app\controller\api\meishida\MerchantCustomerController::class, 'lst']);
    Route::get('summary', [app\controller\api\meishida\MerchantCustomerController::class, 'summary']);
    Route::get('detail/:uid', [app\controller\api\meishida\MerchantCustomerController::class, 'detail']);
    Route::get('notes', [app\controller\api\meishida\MerchantCustomerController::class, 'notes']);
    Route::post('note', [app\controller\api\meishida\MerchantCustomerController::class, 'addNote']);
    // P1-4 卖家线索批量触达（批量群发 + 频控 + 退订 + 效果回流）
    Route::get('templates', [app\controller\api\meishida\LeadCampaignController::class, 'templates']);
    Route::post('batch-preview', [app\controller\api\meishida\LeadCampaignController::class, 'batchPreview']);
    Route::post('batch-send', [app\controller\api\meishida\LeadCampaignController::class, 'batchSend']);
    Route::get('batch-lst', [app\controller\api\meishida\LeadCampaignController::class, 'batchLst']);
    Route::get('batch-detail/:id', [app\controller\api\meishida\LeadCampaignController::class, 'batchDetail']);
    Route::post('batch-cancel/:id', [app\controller\api\meishida\LeadCampaignController::class, 'batchCancel']);
    // 客户退订（买家侧；uid 从 token 取）
    Route::post('optout', [app\controller\api\meishida\LeadCampaignController::class, 'optout']);
    Route::get('optout-status', [app\controller\api\meishida\LeadCampaignController::class, 'optoutStatus']);
})->middleware(UserTokenMiddleware::class);

// L2 AI 录入助手：商户发布商品时上传包装图，提取商品参数（净含量/规格/产地/保质期/配料/储存/品牌）
// 开关：系统配置 msd_ai_enabled（关闭/失败均返回 200 + enabled/failed 标记，前端静默降级手填）
Route::group('meishida/pack', function () {
    Route::post('extract', [app\controller\api\meishida\PackOcrController::class, 'extract']);
})->middleware(UserTokenMiddleware::class);

// D-421: 商家商品管理（C1 发布/编辑/上下架）
Route::group('meishida/merchant/product', function () {
    Route::get('lst', [app\controller\api\meishida\MerchantProductController::class, 'lst']);
    Route::get('categories', [app\controller\api\meishida\MerchantProductController::class, 'categories']);
    Route::get('detail/:id', [app\controller\api\meishida\MerchantProductController::class, 'detail']);
    Route::post('create', [app\controller\api\meishida\MerchantProductController::class, 'create']);
    Route::post('video', [app\controller\api\meishida\MerchantProductController::class, 'uploadVideo']);
    Route::post('update/:id', [app\controller\api\meishida\MerchantProductController::class, 'update']);
    Route::post('publish/:id', [app\controller\api\meishida\MerchantProductController::class, 'publish']);
    Route::post('offline/:id', [app\controller\api\meishida\MerchantProductController::class, 'offline']);
})->middleware(UserTokenMiddleware::class);

// D-764: 金币订单抵扣 / 返币
Route::group('meishida/coin/order', function () {
    Route::get('preview', [app\controller\api\meishida\OrderCoinController::class, 'preview']);
    Route::post('deduct', [app\controller\api\meishida\OrderCoinController::class, 'deduct']);
    Route::get('status', [app\controller\api\meishida\OrderCoinController::class, 'status']);
    Route::get('batch', [app\controller\api\meishida\OrderCoinController::class, 'batch']);
})->middleware(UserTokenMiddleware::class);

// D-759: 达达冰雪家园 M3（状态机：status / water / fert / harvest）
Route::group('meishida/farm', function () {
    Route::get('status', [app\controller\api\meishida\FarmController::class, 'status']);
    Route::get('home', [app\controller\api\meishida\FarmController::class, 'home']);
    Route::get('plots', [app\controller\api\meishida\FarmController::class, 'plots']);
    Route::post('water', [app\controller\api\meishida\FarmController::class, 'water']);
    Route::post('fert', [app\controller\api\meishida\FarmController::class, 'fert']);
    Route::post('harvest', [app\controller\api\meishida\FarmController::class, 'harvest']);
})->middleware(UserTokenMiddleware::class);

// 以下两组为线上已存在的路由，回填源码防止下次部署覆盖
// 红包 R1
Route::group('meishida/redpacket', function () {
    Route::get('info', [app\controller\api\meishida\RedpacketController::class, 'info']);
    Route::post('draw', [app\controller\api\meishida\RedpacketController::class, 'draw']);
})->middleware(UserTokenMiddleware::class);

// D-748: 金币体系 G0（账户/签到/任务/兑券/抽奖/返币）
Route::group('meishida/coin', function () {
    Route::get('config', [app\controller\api\meishida\CoinController::class, 'config']);
    Route::get('summary', [app\controller\api\meishida\CoinController::class, 'summary']);
    Route::get('flow', [app\controller\api\meishida\CoinController::class, 'flow']);
    Route::get('sign/board', [app\controller\api\meishida\CoinController::class, 'signBoard']);
    Route::post('sign', [app\controller\api\meishida\CoinController::class, 'sign']);
    Route::get('task', [app\controller\api\meishida\CoinController::class, 'tasks']);
    Route::post('task/claim', [app\controller\api\meishida\CoinController::class, 'claimTask']);
    Route::get('coupon', [app\controller\api\meishida\CoinController::class, 'coupons']);
    Route::post('coupon/exchange', [app\controller\api\meishida\CoinController::class, 'exchange']);
    Route::post('lottery/draw', [app\controller\api\meishida\CoinController::class, 'lotteryDraw']);
    Route::post('lottery/redeem', [app\controller\api\meishida\CoinController::class, 'lotteryRedeem']);
    Route::post('rebate/claim', [app\controller\api\meishida\CoinController::class, 'rebateClaim']);
    Route::get('lottery', [app\controller\api\meishida\CoinController::class, 'lottery']);
})->middleware(UserTokenMiddleware::class);

// D-794: 天天砍价（列表/详情/规则可游客浏览；发起/助力/我的必须登录）
Route::group('meishida/bargain', function () {
    Route::get('list', [app\controller\api\meishida\BargainController::class, 'lst']);
    Route::get('detail', [app\controller\api\meishida\BargainController::class, 'detail']);
    Route::get('rules', [app\controller\api\meishida\BargainController::class, 'rules']);
})->middleware(UserTokenMiddleware::class, false);

Route::group('meishida/bargain', function () {
    Route::post('start', [app\controller\api\meishida\BargainController::class, 'start']);
    Route::post('help', [app\controller\api\meishida\BargainController::class, 'help']);
    Route::get('mine', [app\controller\api\meishida\BargainController::class, 'mine']);
})->middleware(UserTokenMiddleware::class);
