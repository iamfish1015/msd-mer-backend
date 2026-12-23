<?php
// +----------------------------------------------------------------------
// | 每食达二开：商户商品录入站（sp.simadongpin.com）字典接口
// | 路由：/api/meishida/portal/categories、/api/meishida/portal/brands
// | 说明：
// |   1) 分类只返回「8 个一级 + 其下二级」，过滤掉商户自建的 10 个空根
// |      （eb_store_category 里 mer_id>0 的空「水产冻品」根，0 商品）；
// |   2) 只返回 is_show=1 的分类，与小程序端一致。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\JoinTokenService;
use app\common\services\meishida\PortalContextService;
use think\exception\ValidateException;
use think\facade\Db;

class PortalMetaController extends PortalAccountController
{
    /**
     * 分类树：8 一级 + 二级
     */
    public function categories()
    {
        $this->requireProductCap();

        $rows = Db::name('store_category')
            ->where('mer_id', 0)
            ->where('is_show', 1)
            ->field('store_category_id,pid,level,cate_name,sort')
            ->order('level asc,sort asc,store_category_id asc')
            ->select()
            ->toArray();

        // 平台根（冷冻食品，pid=0）→ 一级（level=1）→ 二级（level=2）
        $roots = array_values(array_filter($rows, fn($r) => (int)$r['pid'] === 0 && (int)$r['level'] === 0));
        $rootIds = array_column($roots, 'store_category_id');

        $level1 = array_values(array_filter(
            $rows,
            fn($r) => (int)$r['level'] === 1 && in_array((int)$r['pid'], array_map('intval', $rootIds), true)
        ));
        $level1Ids = array_map('intval', array_column($level1, 'store_category_id'));

        $tree = [];
        foreach ($level1 as $l1) {
            $children = [];
            foreach ($rows as $r) {
                if ((int)$r['level'] === 2 && (int)$r['pid'] === (int)$l1['store_category_id']) {
                    $children[] = [
                        'id'   => (int)$r['store_category_id'],
                        'name' => (string)$r['cate_name'],
                    ];
                }
            }
            $tree[] = [
                'id'       => (int)$l1['store_category_id'],
                'name'     => (string)$l1['cate_name'],
                'children' => $children,
            ];
        }

        return app('json')->success([
            'root_ids' => array_map('intval', $rootIds),
            'level1_ids' => $level1Ids,
            'tree' => $tree,
            'count' => ['level1' => count($tree), 'level2' => array_sum(array_map(fn($t) => count($t['children']), $tree))],
        ]);
    }

    /**
     * 品牌列表（供下拉；商户可留空）
     */
    public function brands()
    {
        $this->requireProductCap();

        $rows = Db::name('store_brand')
            ->where('is_show', 1)
            ->field('brand_id,brand_name,sort')
            ->order('sort asc,brand_id asc')
            ->limit(1000)
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $r) {
            $list[] = ['id' => (int)$r['brand_id'], 'name' => (string)$r['brand_name']];
        }

        return app('json')->success(['list' => $list, 'count' => count($list)]);
    }

    /**
     * 有商品录入权限才允许读取字典
     */
    private function requireProductCap(): void
    {
        /** @var JoinTokenService $svc */
        $svc = app()->make(JoinTokenService::class);
        $auth = $svc->resolve($this->portalToken());

        /** @var PortalContextService $ctx */
        $ctx = app()->make(PortalContextService::class)->context($auth);
        if ((int)($ctx['caps']['can_product'] ?? 0) !== 1) {
            throw new ValidateException('当前账号没有商品录入权限，请联系品牌管理员');
        }
    }
}
