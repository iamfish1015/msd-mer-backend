<?php
// +----------------------------------------------------------------------
// | 每食达 · 权限安全 P0（2026-12-15）后台路由鉴权白名单/守卫配置
// | 说明：
// |  - superadmin_only：仅平台超管(level=0)可调；非超管一律 HTTP 403（路由名或 _form 键）。
// |  - auth_whitelist.names：登录态即可访问的路由名 / _form 键（自服务、原生遗留未登记命名路由）。
// |  - auth_whitelist.paths：登录态即可访问的 URL（含 /sys 前缀；:param 按段通配；原生遗留未命名路由）。
// |  - 原生遗留 84 条：82 条显式白名单保持现状（29 无 name 走 paths + 53 未登记 name 走 names；另有 notLogin 7 条公开接口不挂中间件）；2 条上传/存储配置（systemUploadConfig/systemSaveUploadConfig）收紧为超管专属；其余未登记路由默认拒绝。P1 补齐原生节点。
// |  - 公开接口（登录/验证码等）由 route/admin/notLogin.php（不挂 AdminAuthMiddleware）或 _auth=false 处理。
// |  - P0 安全（2026-12-18）收敛：paths 移除 4 条全量访问日志 0 调用的资金/导出/上传/组合数据入口，
// |    names 移除 1 条资金类 systemMarginLocalSet，并清理 4 条已失效 name；移除后由「未登记 fail-closed」兜底 403，
// |    超管 level=0 不受影响。两条在用白名单（admin/edit、menus 等）未动。
// +----------------------------------------------------------------------

return [
    // 平台超管专属（权限管理/角色/账号/菜单/系统日志/隐藏菜单工具）
    'superadmin_only' => [
        'systemRoleGetList',
        'systemRoleCreate',
        'systemRoleCreateForm',
        'systemRoleUpdate',
        'systemRoleUpdateForm',
        'systemRoleStatus',
        'systemRoleDelete',
        'systemAdminLst',
        'systemAdminStatus',
        'systemAdminCreateForm',
        'systemAdminCreate',
        'systemAdminUpdateForm',
        'systemAdminUpdate',
        'systemAdminPasswordForm',
        'systemAdminPassword',
        'systemAdminDelete',
        'systemAdminLog',
        'systemUploadConfig',
        'systemSaveUploadConfig',
        'systemMenuGetLst',
        'systemMenuCreateForm',
        'systemMenuUpdateForm',
        'systemMenuCreate',
        'systemMenuUpdate',
        'systemMenuDelete',
        'systemMerchantMenuGetLst',
        'systemMerchantMenuCreateForm',
        'systemMerchantMenuUpdateForm',
        'systemMerchantMenuCreate',
        'systemMerchantMenuUpdate',
        'systemMerchantMenuDelete',
        'meishida/hidden-menu/lst',
        'meishida/hidden-menu/show',
        // P0 安全（2026-12-18）：从「登录态白名单」收回的未登记命名路由（资金/上传/组合数据），
        // 收回后非超管一律 HTTP 403；超管 level=0 本来就绕过全部 rules，行为不变。
        '/brokerage_list',        // GET  /sys/bill/brokerage          佣金账单（全量访问日志 0 次）
        'Attachment/uploadVideo', // POST /sys/upload/video           视频上传（0 次；图片上传仍走 uploadImage 节点）
        'Data/baseDetail',        // GET  /sys/group/data/detail/:id  组合数据详情（0 次）
    ],

    // 登录态即可访问
    'auth_whitelist' => [
        // 自服务：修改本人信息/密码（控制器仅允许 real_name/phone/pwd，不能改 roles/status）
        'names' => [
        'downProductStatusForm',
        'systemActivityCateCreate',
        'systemActivityCateDelete',
        'systemActivityCateFormCreate',
        'systemActivityCateFormUpdate',
        'systemActivityCateLst',
        'systemActivityCateUpdate',
        'systemActivityLabelCreate',
        'systemActivityLabelDelete',
        'systemActivityLabelDetail',
        'systemActivityLabelLst',
        'systemActivityLabelOptions',
        'systemActivityLabelUpdate',
        'systemAdminEdit',
        'systemAdminEditPassword',
        'systemCircleAgentGetSettlementMethod',
        'systemCircleAgentSetSettlementMethod',
        'systemCircleCheckoutCreate',
        'systemCircleCheckoutRemark',
        'systemCircleCheckoutRevoke',
        'systemCircleCheckoutSave',
        'systemDeliveryConfigForm',
        'systemDeliveryServiceBillDetail',
        'systemDeliveryServiceBillExport',
        'systemDeliveryServiceBillLst',
        'systemDeliveryServiceWithdrawAudit',
        'systemDeliveryServiceWithdrawAuditForm',
        'systemDeliveryServiceWithdrawCreate',
        'systemDeliveryServiceWithdrawCreateForm',
        'systemDeliveryServiceWithdrawDelete',
        'systemDeliveryServiceWithdrawDetail',
        'systemDeliveryServiceWithdrawExport',
        'systemDeliveryServiceWithdrawLst',
        'systemDeliveryServiceWithdrawRemark',
        'systemDeliveryServiceWithdrawRemarkForm',
        'systemDeliveryServiceWithdrawTitle',
        'systemDeliveryServiceWithdrawTransfer',
        'systemDeliveryServiceWithdrawTransferForm',
        'systemDeliveryServiceWithdrawUpdate',
        'systemDeliveryServiceWithdrawUpdateForm',
        'systemDeliveryStationDetail',
        'systemDeliveryStationlst',
        'systemDeliveryStatisticsTrend',
        'systemStoreSeckillProductSwitchStatusForm',
        'systemStoreUserCardVerify',
        'systemStoreUserCardVerifyDetail',
        'systemStoreUserCardVerifyLogList',
        'systemUserSvipCountInfo',
        'systemUserSvipPayLst',
        ],
        // 路由名未登记节点的原生遗留（P1 补齐）已在 names 中；以下为未命名路由按 URL 放行
        'paths' => [
        '/sys/auth',
        '/sys/auth_apply',
        '/sys/check/queue',
        '/sys/check_auth',
        '/sys/config',
        '/sys/delivery/station/options',
        '/sys/diy/categroy/options',
        '/sys/diy/link/list',
        '/sys/diy/select',
        '/sys/info',
        '/sys/logout',
        '/sys/marketing/spu/lst',
        '/sys/menus',
        '/sys/merchant/intention/excel',
        '/sys/merchant/mer_auth',
        '/sys/pay/auth',
        '/sys/points/cate/select',
        '/sys/system/city/lst',
        '/sys/system/form/info/:id',
        '/sys/system/form/select',
        '/sys/system/menu/getAdminMenusList',
        '/sys/system/storage/type_list',
        '/sys/user/filters',
        '/sys/user/search/:key',
        '/sys/version',
        ],
    ],
];
