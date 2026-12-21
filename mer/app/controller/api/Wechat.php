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


namespace app\controller\api;


use crmeb\basic\BaseController;
use crmeb\services\QiniiOfficialAccountService;

class Wechat extends BaseController
{
    public function jsConfig()
    {
        $url = $this->request->param('url/s')?:$this->request->host();
        $data = app()->make(QiniiOfficialAccountService::class)
            ->raw()
            ->jsSdk()
            ->build($url, [
                'openAddress', 'updateTimelineShareData', 'updateAppMessageShareData',
                'onMenuShareTimeline', 'onMenuShareAppMessage', 'onMenuShareQQ',
                'onMenuShareWeibo', 'onMenuShareQZone', 'startRecord', 'stopRecord',
                'onVoiceRecordEnd', 'playVoice', 'pauseVoice', 'stopVoice',
                'onVoicePlayEnd', 'uploadVoice', 'downloadVoice', 'chooseImage',
                'previewImage', 'uploadImage', 'downloadImage', 'translateVoice',
                'getNetworkType', 'openLocation', 'getLocation', 'hideOptionMenu',
                'showOptionMenu', 'hideMenuItems', 'showMenuItems', 'hideAllNonBaseMenuItem',
                'showAllNonBaseMenuItem', 'closeWindow', 'scanQRCode', 'chooseWXPay',
                'openProductSpecificView', 'addCard', 'chooseCard', 'openCard',
                'requestMerchantTransfer'
            ], [], false);
        return app('json')->success($data);
    }
}
