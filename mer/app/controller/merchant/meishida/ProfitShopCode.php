<?php
// +----------------------------------------------------------------------
// | 每食达 分润 v2 · S3 店铺码（商户 PC 后台）
// | 路由前缀：/merchant/meishida/profit-shop/*
// | 能力：我的店铺码（码值/二维码/统计）、重新生成、已绑定买家列表
// | 红线：商户端没有解绑接口（解绑只能平台强制：原因 + 双人复核 + 审计）
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\ProfitShopBindRepository;
use crmeb\basic\BaseController;
use think\App;

class ProfitShopCode extends BaseController
{
    protected $repository;

    public function __construct(App $app, ProfitShopBindRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 我的店铺码 */
    public function code()
    {
        $merId = (int)$this->request->merId();
        $withQr = (int)$this->request->param('with_qr', 1) === 1;
        return app('json')->success($this->repository->merchantCodeInfo($merId, $withQr));
    }

    /** 重新生成店铺码（商户管理员；旧码立即失效，历史绑定快照不变） */
    public function regenerate()
    {
        $merId = (int)$this->request->merId();
        $res = $this->repository->regenerateShopCode($merId, 'pc_merchant', (int)$this->request->merId());
        return app('json')->success($res, '已重新生成店铺码（旧码立即失效）');
    }

    /** 已绑定买家列表 */
    public function buyers()
    {
        $merId = (int)$this->request->merId();
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['state', 'keyword']);
        return app('json')->success($this->repository->merchantBoundBuyers($merId, $where, (int)$page, (int)$limit));
    }
}
