<?php
// +----------------------------------------------------------------------
// | 每食达：SPU 索引维护（平台后台）
// | 前缀：/sys/meishida/spu
// +----------------------------------------------------------------------
namespace app\admin\controller\meishida;

use app\common\service\meishida\SpuSyncService;
use crmeb\basic\BaseController;
use think\facade\Cache;

class Spu extends BaseController
{
    /** 索引健康度：漂移/孤儿统计 */
    public function stat()
    {
        $svc = new SpuSyncService();
        return app('json')->success($svc->stat());
    }

    /** 全量重建索引 */
    public function rebuild()
    {
        $svc = new SpuSyncService();
        $r = $svc->rebuild();
        try {
            Cache::tag('get_product')->clear();
        } catch (\Throwable $e) {
        }
        return app('json')->success($r);
    }
}
