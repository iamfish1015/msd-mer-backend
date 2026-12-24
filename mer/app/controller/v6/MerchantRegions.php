<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端商户区域字典（只读下拉）
// |   GET /v6/api/merchant/regions   _perm merchant.list.view
// | 返回 {list:[{id,region_id,name,region_name,pid,parent_id}],total}；
// | eb_merchant_region 为空时返回 list=[]（真实空列表），不 404/500。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class MerchantRegions extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/merchant/regions */
    public function lst()
    {
        $degraded = [];
        $rows = [];
        try {
            $rows = Db::name('merchant_region')->where('status', 1)
                ->field('region_id,name,pid,sort,status')
                ->order('sort', 'asc')->order('region_id', 'asc')
                ->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'merchant.region.unavailable';
        }
        $list = [];
        foreach ($rows as $r) {
            $id = (int)($r['region_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $name = (string)($r['name'] ?? '');
            $pid = (int)($r['pid'] ?? 0);
            $list[] = [
                'id' => $id,
                'region_id' => $id,
                'name' => $name,
                'region_name' => $name,
                'pid' => $pid,
                'parent_id' => $pid,
                'sort' => (int)($r['sort'] ?? 0),
            ];
        }
        return V6Support::ok([
            'list' => $list,
            'total' => count($list),
            'items' => $list,
        ], $degraded);
    }
}
