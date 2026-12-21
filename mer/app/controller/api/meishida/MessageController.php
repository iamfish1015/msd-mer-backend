<?php
// +----------------------------------------------------------------------
// | 每食达 V5：小程序消息未读汇总（买家 / 商户）
// | 路由：
// |   GET /api/meishida/message/summary          → 买家 {kefu_unread,kefu_unread_sessions,notice_unread,total}
// |   GET /api/meishida/merchant/message/summary → 商户
// |       {kefu_unread,kefu_unread_sessions,notice_unread,total,overdue_sessions,
// |        history_unread_sessions,history_unread_messages,can_reply}
// | 说明：UserTokenMiddleware（买家 token；商户=买家 token + 员工绑定）。
// |       商户 summary 与平台 overview 同口径：kefu 未读/会话/超时只算 active 商户；
// |       history_* 为已删/不存在商户历史未读（聚合数，不计入 total）；can_reply 店主 true/员工 false。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\services\meishida\MessageSummaryService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class MessageController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 买家消息汇总（只看自己 token 的 uid） */
    public function summary()
    {
        return app('json')->success(app()->make(MessageSummaryService::class)->buyer((int)$this->request->uid()));
    }

    /** 商户消息汇总（员工绑定；active 口径 + 历史未读 + can_reply） */
    public function merchantSummary()
    {
        $uid = (int)$this->request->uid();
        $paramMerId = (int)$this->request->param('mer_id', 0);
        // scope-batch（2026-12-20）：scoped 解析（显式 mer_id > 唯一绑定 > 唯一店主店 > 400），不再猜第一行
        $staff = app()->make(MerchantProductRepository::class)->scopedStaffRow($uid, $paramMerId > 0 ? $paramMerId : 0, false);
        $merId = (int)$staff['mer_id'];
        if ($merId <= 0) throw new ValidateException('商家未绑定');
        $canReply = (int)$staff['role'] === 1;
        return app('json')->success(app()->make(MessageSummaryService::class)->merchantMp($uid, $merId, $canReply));
    }
}
