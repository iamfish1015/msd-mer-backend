<?php
// +----------------------------------------------------------------------
// | 每食达二开：M1 分销推广（D-574）
// | 路由：/api/meishida/promoter/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\PromoterRepository;
use crmeb\basic\BaseController;
use think\App;

class PromoterController extends BaseController
{
    protected $repository;

    public function __construct(App $app, PromoterRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 申请推广员（提交后待平台审核，幂等） */
    public function apply()
    {
        $data = $this->repository->apply((int)$this->request->uid());
        if ((int)($data['audit_status'] ?? -1) === 0) {
            return app('json')->success('已提交，等待平台审核', $data);
        }
        return app('json')->success('已开通', $data);
    }

    /** 推广中心首页 */
    public function info()
    {
        return app('json')->success($this->repository->info((int)$this->request->uid()));
    }

    /** 生成分享链路 */
    public function share()
    {
        return app('json')->success($this->repository->createShare(
            (int)$this->request->uid(),
            (string)$this->request->param('scene', ''),
            (int)$this->request->param('target_type', 1),
            (int)$this->request->param('target_id', 0)
        ));
    }

    /** 上报有效访客 */
    public function visit()
    {
        $agent = (string)$this->request->header('user-agent', '');
        return app('json')->success($this->repository->reportVisit(
            (int)$this->request->uid(),
            trim((string)$this->request->param('share_id', '')),
            (int)$this->request->param('stay_seconds', 0),
            (string)$this->request->ip(),
            mb_substr($agent, 0, 64)
        ));
    }

    /** 奖励流水 */
    public function rewards()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->rewards((int)$this->request->uid(), $page, $limit));
    }

    /** 我的客户：有效访客 + 首购/复购 */
    public function customers()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->customers((int)$this->request->uid(), $page, $limit));
    }

    /** 我的推广二维码 */
    public function qr()
    {
        return app('json')->success($this->repository->promoterQr((int)$this->request->uid()));
    }

    /** 当月里程碑进度 */
    public function milestones()
    {
        return app('json')->success($this->repository->milestones((int)$this->request->uid()));
    }
}
