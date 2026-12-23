<?php
// +----------------------------------------------------------------------
// | 每食达 V5：PC 商户端消息汇总（客服未读 + 通知未读 + 合计 + 超时会话）
// | 路由：GET /mer/meishida/message/summary（MerchantToken + MerchantAuth）
// | 强制本店（token 的 mer_id）；不接收 mer_id 越权参数。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\MessageSummaryService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class Message extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function summary()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) throw new ValidateException('品牌参数错误');
        return app('json')->success(app()->make(MessageSummaryService::class)->merchantPc($merId));
    }
}
