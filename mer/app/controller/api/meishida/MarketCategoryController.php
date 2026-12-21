<?php
// +----------------------------------------------------------------------
// | 每食达 P5-1：采购大厅三级类目接口
// | 独立于商品分类；采购大厅使用
// | P0-a（2026-12-14）：返回 data = { list, counts, zero_gray, version, generated_at }
// |   list 契约向后兼容（id/pid/level/name/alias/synonyms/icon/children 全保留），
// |   新增 code/sort/status/child_count/item_count/supply_count/rfq_count。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\MarketCategoryRepository;

class MarketCategoryController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MarketCategoryRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 三级类目树（公开只读；P0-a 只读扩展，不改变旧字段语义） */
    public function tree()
    {
        return app('json')->success($this->repository->treePayload());
    }
}
