<?php
// +----------------------------------------------------------------------
// | 每食达二开：买家客服入口（D-547 / 阶段 8 J5）
// | 路由：/api/meishida/kefu/*（UserTokenMiddleware）
// | 说明：HTTP 通道，平台客服不依赖 WebSocket；离线也落 IM 日志。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\KefuRepository;
use crmeb\basic\BaseController;
use think\App;

class KefuController extends BaseController
{
    protected $repository;

    public function __construct(App $app, KefuRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function entry()
    {
        return app('json')->success($this->repository->buyerEntry(
            (int)$this->request->param('mer_id', 0)
        ));
    }

    public function history()
    {
        $res = $this->repository->buyerHistory(
            (int)$this->request->param('mer_id', 0),
            (int)$this->request->uid(),
            (int)$this->request->param('limit', 30)
        );
        // 2026-12-22：AI 自动回复标识 —— 每条消息补 sender_type（buyer/service/ai）+ ai_label
        // 只改出参，不动消息表/读取逻辑；AI 消息仍是正常客服消息，买家端据此显示「AI 自动回复」
        try {
            if (!empty($res['list'])) {
                $res['list'] = app()->make(\app\common\repositories\meishida\KefuAutoReplyRepository::class)
                    ->decorateMessages((array)$res['list']);
            }
        } catch (\Throwable $e) {
        }
        return app('json')->success($res);
    }

    public function sessions()
    {
        $res = $this->repository->buyerSessions(
            (int)$this->request->uid(),
            (int)$this->request->param('limit', 50)
        );
        // 2026-12-22：消息中心列表最后一条若是 AI 回的 → last_sender_type=ai / last_ai_label
        try {
            if (!empty($res['list'])) {
                $aiRepo = app()->make(\app\common\repositories\meishida\KefuAutoReplyRepository::class);
                foreach ($res['list'] as &$row) {
                    $meta = $aiRepo->aiMetaOfMessage((int)($row['last_log_id'] ?? 0));
                    $row['last_sender_type'] = (string)($meta['sender_type'] ?? '');
                    $row['last_ai_label'] = (string)($meta['ai_label'] ?? '');
                }
                unset($row);
            }
        } catch (\Throwable $e) {
        }
        return app('json')->success($res);
    }

    public function phrases()
    {
        return app('json')->success($this->repository->buyerPhrases(
            (int)$this->request->param('mer_id', 0)
        ));
    }

    public function send()
    {
        return app('json')->success($this->repository->buyerSend(
            (int)$this->request->param('mer_id', 0),
            (int)$this->request->uid(),
            (string)$this->request->param('content', '')
        ));
    }
}
