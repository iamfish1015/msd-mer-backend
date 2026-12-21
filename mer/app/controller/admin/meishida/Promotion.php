<?php
// +----------------------------------------------------------------------
// | 每食达二开：G10 大促活动 / 满减档位平台配置（D-536）
// | 路由：/sys/meishida/promotion/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaPromotionRepository;
use crmeb\basic\BaseController;
use think\App;

class Promotion extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaPromotionRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword', 'status']);
        return app('json')->success($this->repository->promotionList($where, (int)$page, (int)$limit));
    }

    public function save()
    {
        $data = $this->request->params([
            'promotion_id', 'name', 'theme', 'banner', 'color', 'start_time', 'end_time',
            'countdown_config', 'product_ids', 'modules', 'priority', 'sort', 'status',
        ]);
        $id = $this->repository->savePromotion($data);
        return app('json')->success(['promotion_id' => $id], '保存成功');
    }

    public function toggle()
    {
        $this->repository->togglePromotion(
            (int)$this->request->param('promotion_id'),
            (int)$this->request->param('status')
        );
        return app('json')->success('操作成功');
    }

    public function discountLst()
    {
        return app('json')->success($this->repository->tierList((int)$this->request->param('promotion_id')));
    }

    public function discountSave()
    {
        $data = $this->request->params([
            'discount_id', 'promotion_id', 'threshold', 'amount', 'max_discount',
            'priority', 'status', 'remark',
        ]);
        $id = $this->repository->saveDiscount($data);
        return app('json')->success(['discount_id' => $id], '保存成功');
    }

    public function discountReview()
    {
        $this->repository->reviewDiscount(
            (int)$this->request->param('discount_id'),
            (int)$this->request->param('approval_status'),
            'admin#' . (int)$this->request->adminId(),
            (string)$this->request->param('reject_reason', '')
        );
        return app('json')->success('审批完成');
    }

    public function discountToggle()
    {
        $this->repository->toggleDiscount(
            (int)$this->request->param('discount_id'),
            (int)$this->request->param('status')
        );
        return app('json')->success('操作成功');
    }
}
