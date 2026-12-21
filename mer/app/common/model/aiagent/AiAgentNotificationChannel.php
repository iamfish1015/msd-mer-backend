<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
namespace app\common\model\aiagent;
use app\common\model\BaseModel;
class AiAgentNotificationChannel extends BaseModel
{
    public static function tablePk(): string { return 'id'; }
    public static function tableName(): string { return 'ai_agent_notification_channel'; }
}
