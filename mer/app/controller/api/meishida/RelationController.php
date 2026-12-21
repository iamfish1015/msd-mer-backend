<?php
// +----------------------------------------------------------------------
// | 每食达二开：收藏/关注（D-575 状态查询 / D-729 列表与增删）
// | 路由：/api/meishida/relation/{check,product/lst,merchant/lst,create,delete}
// | 表：eb_user_relation(uid, type_id, type, create_time)  type: 1 商品 / 10 商户
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class RelationController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** type：1 商品 / 10 商户 */
    public function check()
    {
        $uid = (int)$this->request->uid();
        $type = (int)$this->request->param('type', 1);
        $typeId = (int)$this->request->param('type_id', 0);
        if (!in_array($type, [1, 10], true) || $typeId <= 0) {
            return app('json')->fail('参数错误');
        }
        $collected = Db::name('user_relation')
            ->where('uid', $uid)
            ->where('type', $type)
            ->where('type_id', $typeId)
            ->count() > 0;

        return app('json')->success(['collected' => $collected]);
    }

    /** 收藏商品列表：只返回 ids 与时间，卡片信息由 /meishida/product/card-ext 补齐 */
    public function productLst()
    {
        $uid = (int)$this->request->uid();
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(50, max(1, (int)$this->request->param('limit', 10)));

        $base = Db::name('user_relation')->alias('r')
            ->join('store_product p', 'p.product_id = r.type_id')
            ->where('r.uid', $uid)->where('r.type', 1)->where('p.is_del', 0);

        $total = (clone $base)->count();
        $list = $base
            ->field('p.product_id,p.store_name,p.image,p.price,p.ot_price,p.unit_name,p.stock,r.create_time')
            ->order('r.create_time desc, r.type_id desc')
            ->page($page, $limit)
            ->select()->toArray();

        return app('json')->success(['list' => $list, 'total' => $total]);
    }

    /** 关注店铺列表 */
    public function merchantLst()
    {
        $uid = (int)$this->request->uid();
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(50, max(1, (int)$this->request->param('limit', 10)));

        $base = Db::name('user_relation')->alias('r')
            ->join('merchant m', 'm.mer_id = r.type_id')
            ->where('r.uid', $uid)->where('r.type', 10)->where('m.is_del', 0);

        $total = (clone $base)->count();
        $list = $base
            ->field('m.mer_id,m.mer_name,m.mer_avatar,m.mer_city,m.sales,r.create_time')
            ->order('r.create_time desc')
            ->page($page, $limit)
            ->select()->toArray();

        return app('json')->success(['list' => $list, 'total' => $total]);
    }

    /** 收藏 / 关注 */
    public function create()
    {
        $uid = (int)$this->request->uid();
        $type = (int)$this->request->param('type', 1);
        $typeId = (int)$this->request->param('type_id', 0);
        if (!in_array($type, [1, 10], true) || $typeId <= 0) {
            return app('json')->fail('参数错误');
        }
        $exists = Db::name('user_relation')
            ->where('uid', $uid)->where('type', $type)->where('type_id', $typeId)->count() > 0;
        if (!$exists) {
            Db::name('user_relation')->insert([
                'uid' => $uid,
                'type' => $type,
                'type_id' => $typeId,
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        }

        return app('json')->success(['collected' => true]);
    }

    /** 取消收藏 / 取消关注 */
    public function delete()
    {
        $uid = (int)$this->request->uid();
        $type = (int)$this->request->param('type', 1);
        $typeId = (int)$this->request->param('type_id', 0);
        if (!in_array($type, [1, 10], true) || $typeId <= 0) {
            return app('json')->fail('参数错误');
        }
        Db::name('user_relation')
            ->where('uid', $uid)->where('type', $type)->where('type_id', $typeId)->delete();

        return app('json')->success(['collected' => false]);
    }
}
