<?php
// +----------------------------------------------------------------------
// | 每食达二开：平台审核配置（D-439 审核后台 MVP）
// | reviewer_uids：允许使用审核台的用户 uid 白名单（逗号分隔）
// | 说明：测试站默认 uid=2（可在 .env 用 MSD_REVIEWER_UIDS 覆盖）；
// |       正式上线应改为平台管理员 RBAC，不得沿用用户 uid 白名单。
// +----------------------------------------------------------------------
return [
    'reviewer_uids' => array_values(array_filter(array_map('intval', explode(',', (string)env('MSD_REVIEWER_UIDS', '2'))))),
];
