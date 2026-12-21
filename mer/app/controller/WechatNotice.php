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


namespace app\controller;

use crmeb\basic\BaseController;
use crmeb\services\QiniiOfficialAccountService;
use think\Response;
use crmeb\services\OfficialAccountMessageHandler;

/**
 * Class WechatNotice
 * @package app\controller
 * @author xaboy
 * @day 2020-04-26
 */
class WechatNotice extends BaseController
{
    /**
     * @return Response
     * @author xaboy
     * @day 2020-04-26
     */
    public function serve(QiniiOfficialAccountService $service)
    {
        ob_clean();
        return $service->serve([app()->make(OfficialAccountMessageHandler::class), 'handle']);
    }
}
