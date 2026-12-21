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

namespace crmeb\listens;

use app\common\repositories\user\UserExtractRepository;
use app\common\repositories\delivery\DeliveryServiceWithdrawRepository;
use crmeb\interfaces\ListenerInterface;

class CompanyExtractStatusListen implements ListenerInterface
{
    public function handle($data): void
    {
        // 同一条微信转账通知可能来自用户佣金提现或配送员提现，分别尝试匹配。
        app()->make(UserExtractRepository::class)->updateStatus($data);
        app()->make(DeliveryServiceWithdrawRepository::class)->updateStatus($data);
    }
}
