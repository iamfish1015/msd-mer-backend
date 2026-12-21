<?php
// +----------------------------------------------------------------------
// | 每食达 P1-4：卖家线索批量触达控制器（商户端）
// | 路由前缀：/api/meishida/merchant/customers
// |   GET  templates                 群发模板（内置+后台可配）
// |   POST batch-preview             预览（人数/内容/抽样，不落库）
// |   POST batch-send                批量发送（≤200/次、3 天频控、退订过滤）
// |   GET  batch-lst                 触达任务列表
// |   GET  batch-detail/:id          任务详情（发送/成功/回复率/成单 + 逐客户）
// |   POST batch-cancel/:id          取消未完成任务
// |   POST optout                    客户退订（uid 从 token 取，客户端触发）
// |   GET  optout-status             我的退订状态
// | 鉴权：UserTokenMiddleware + 商家员工绑定；mer_id 只从 token 取（越权 403 口径）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\LeadCampaignRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class LeadCampaignController extends BaseController
{
    protected $repository;

    public function __construct(App $app, LeadCampaignRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 群发模板 */
    public function templates()
    {
        $merId = $this->merchantId();
        return app('json')->success([
            'list' => $this->repository->templates($merId),
            'max_batch' => $this->repository->maxBatch(),
            'freq_days' => $this->repository->freqDays(),
            'enabled' => $this->repository->switchOn(),
        ]);
    }

    /** 预览（不落库、不发送） */
    public function batchPreview()
    {
        $merId = $this->merchantId();
        $uids = $this->request->param('uids', []);
        $content = (string)$this->request->param('content', '');
        $templateKey = (string)$this->request->param('template_key', '');
        return app('json')->success($this->repository->preview($merId, $uids, $content, $templateKey));
    }

    /** 批量发送 */
    public function batchSend()
    {
        $merId = $this->merchantId();
        $data = $this->request->params(['uids', 'content', 'template_key', 'title', 'target_type']);
        return app('json')->success(
            $this->repository->batchSend($merId, $this->loginUid(), $data),
            '群发已完成'
        );
    }

    /** 触达任务列表 */
    public function batchLst()
    {
        $merId = $this->merchantId();
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->campaignList($merId, (int)$page, (int)$limit));
    }

    /** 任务详情（效果回流） */
    public function batchDetail($id)
    {
        $merId = $this->merchantId();
        return app('json')->success($this->repository->campaignDetail($merId, (int)$id));
    }

    /** 取消未完成任务 */
    public function batchCancel($id)
    {
        $merId = $this->merchantId();
        return app('json')->success($this->repository->cancel($merId, (int)$id), '已取消');
    }

    /** 客户退订（买家侧触发；uid 从 token 取） */
    public function optout()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        $reason = (string)$this->request->param('reason', '');
        return app('json')->success($this->repository->optout($this->loginUid(), $merId, $reason, 'page'));
    }

    /** 我的退订状态 */
    public function optoutStatus()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        return app('json')->success($this->repository->optoutStatus($this->loginUid(), $merId));
    }

    /** 当前登录用户绑定的商家 ID（只从 token → 员工绑定取，绝不从入参取） */
    private function merchantId(): int
    {
        $merId = $this->repository->merchantIdOf($this->loginUid());
        if ($merId <= 0) throw new ValidateException('仅认证商家可批量触达');
        return $merId;
    }

    private function loginUid(): int
    {
        $user = null;
        try {
            $user = $this->request->userInfo();
        } catch (\Throwable $e) {
            $user = null;
        }
        $uid = (int)(is_array($user) ? ($user['uid'] ?? 0) : (is_object($user) ? ($user->uid ?? 0) : 0));
        if ($uid <= 0) throw new ValidateException('请先登录');
        return $uid;
    }
}
