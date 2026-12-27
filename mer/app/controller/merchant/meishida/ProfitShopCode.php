<?php
// +----------------------------------------------------------------------
// | 每食达 分润 v2 · S3 店铺码（商户 PC 后台）
// | 路由前缀：/mer/meishida/profit-shop/*
// | 能力：我的推广码（只读：码值/二维码/统计）、已绑定买家列表
// | 分润两线（2026-12-27）：推广码由平台统一发放 / 停用 / 重新生成；
// |   商户端只读，不再自动建码，也不可自助重新生成（403 SHOP_CODE_PLATFORM_ONLY）。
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

    /** 我的推广码（只读：平台未发放时返回空态「未发放」，不自动建码） */
    public function code()
    {
        $merId = (int)$this->request->merId();
        $withQr = (int)$this->request->param('with_qr', 1) === 1;
        return app('json')->success($this->repository->merchantCodeInfo($merId, $withQr));
    }

    /** 重新生成推广码：已下线 → 403 SHOP_CODE_PLATFORM_ONLY（推广码由平台统一发放） */
    public function regenerate()
    {
        return json([
            'status' => 403,
            'code' => 'SHOP_CODE_PLATFORM_ONLY',
            'message' => '推广码由平台统一发放，请联系平台',
            'data' => new \stdClass(),
        ], 403);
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
