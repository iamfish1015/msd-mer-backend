<?php
// +----------------------------------------------------------------------
// | 每食达二开：G9 限购商家配置（D-532，买家 token + 商家管理员绑定）
// | 路由：/api/meishida/merchant/limit/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaPurchaseLimitRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class MerchantLimitController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaPurchaseLimitRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function merId(bool $write): int
    {
        // D-784 写操作归入客户/价格配置权限（销售组 crm_write）
        // scope-batch（2026-12-20）：scoped 解析，多店账号不再串店
        return (int)app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0), $write ? 'crm_write' : false)['mer_id'];
    }

    public function lst()
    {
        $merId = $this->merId(false);
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword', 'product_id', 'source', 'status', 'period_type']);
        return app('json')->success($this->repository->ruleList($where, (int)$page, (int)$limit, $merId));
    }

    public function save()
    {
        $merId = $this->merId(true);
        $data = $this->request->params([
            'limit_id', 'product_id', 'sku', 'period_type', 'max_count', 'once_max_count',
            'start_time', 'end_time', 'status', 'remark',
        ]);
        // scope-batch：写目标必须属于解析出的 mer_id；不存在/跨店同一 404 报文（不泄露存在性，且在写库前拒绝）
        $pid = (int)($data['product_id'] ?? 0);
        $ownMerId = (int)(Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->value('mer_id') ?? 0);
        if ($pid <= 0 || $ownMerId !== $merId) {
            return app('json')->make(404, '商品不存在');
        }
        $id = $this->repository->saveRule($data, 'merchant', $merId);
        return app('json')->success(['limit_id' => $id], '保存成功');
    }

    public function toggle()
    {
        $merId = $this->merId(true);
        // scope-batch：跨店/不存在的规则统一 404「规则不存在」，且写库前拒绝
        $limitId = (int)$this->request->param('limit_id');
        $ownMerId = (int)(Db::name('meishida_purchase_limit')->where('limit_id', $limitId)->value('mer_id') ?? 0);
        if ($limitId <= 0 || $ownMerId !== $merId) {
            return app('json')->make(404, '规则不存在');
        }
        $this->repository->toggleRule(
            $limitId,
            (int)$this->request->param('status'),
            'merchant',
            $merId
        );
        return app('json')->success('操作成功');
    }
}
