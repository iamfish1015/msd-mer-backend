<?php
// +----------------------------------------------------------------------
// | 每食达二开：D-622 商户公共店铺码（无需登录）
// | 路由：GET /api/meishida/merchant/store-code?mer_id=2
// | 说明：店铺码只进店铺主页，不绑定客户、不产生佣金
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaInviteRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantStoreController extends BaseController
{
    public function code()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        return app('json')->success(
            app()->make(MeishidaInviteRepository::class)->storeCodeImage($merId)
        );
    }
}
