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


use app\AppService;
use app\common\services\meishida\v5todo\V5TodoServiceProvider;

// 系统服务定义文件
// 服务在完成全局初始化之后执行
return [
    AppService::class,
    V5TodoServiceProvider::class,
];
