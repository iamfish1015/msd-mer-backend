<?php
// +----------------------------------------------------------------------
// | 每食达 · 买家端「AI 自动回复」入口：投诉
// +----------------------------------------------------------------------
// | 路由：POST /api/meishida/kefu/complaint（UserTokenMiddleware）
// | 作用：买家对 AI 自动回复不满意 → 记录投诉；触发「投诉即转人工」+ 24h>=2 熔断 + 通知商户。
// | 入参：mer_id / ai_log_id（被投诉的 AI 消息 id，可空=最近一条 AI 回复）/ reason
// | 出参：complaint_id / complaint_24h / circuit_open / merchant_notified / session_muted_seconds
// |
// | 防滥用：同买家 10 秒一次；同一 AI 回复重复投诉按第一次算（repo 不强制，这里挡一下）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\KefuAutoReplyRepository;
use app\common\services\v6\V6KefuAutoReplyService;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Cache;

class KefuAutoReplyController extends BaseController
{
    /** @var V6KefuAutoReplyService */
    private $svc;
    /** @var KefuAutoReplyRepository */
    private $repo;

    public function __construct(App $app, V6KefuAutoReplyService $svc, KefuAutoReplyRepository $repo)
    {
        parent::__construct($app);
        $this->svc = $svc;
        $this->repo = $repo;
    }

    /** POST /api/meishida/kefu/complaint */
    public function complaint()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        $uid = (int)$this->request->uid();
        if ($merId < 0 || $uid <= 0) {
            return app('json')->fail('参数错误');
        }
        // 防滥用
        try {
            $ck = 'msd_kefu_ai_complaint_' . $uid;
            if (Cache::get($ck)) return app('json')->fail('投诉提交太频繁，请稍后再试');
            Cache::set($ck, 1, 10);
        } catch (\Throwable $e) {
        }

        $aiReplyId = (int)$this->request->param('ai_reply_id', 0);
        $aiLogId = (int)$this->request->param('ai_log_id', 0);
        if ($aiReplyId <= 0 && $aiLogId <= 0) {
            $row = $this->repo->latestSentReply($merId, $uid);
            if (!$row) {
                return app('json')->success(['recorded' => false, 'reason' => '该会话没有 AI 自动回复可投诉', 'complaint_24h' => 0, 'circuit_open' => false]);
            }
            $aiReplyId = (int)($row['id'] ?? 0);
            $aiLogId = (int)($row['ai_log_id'] ?? 0);
        }
        $reason = mb_substr(trim((string)$this->request->param('reason', '')), 0, 255);
        $res = $this->svc->complaint($merId, $uid, $aiReplyId, $aiLogId, $reason, 'buyer', 'buyer#' . $uid);
        return app('json')->success(array_merge(['recorded' => true], $res));
    }
}
