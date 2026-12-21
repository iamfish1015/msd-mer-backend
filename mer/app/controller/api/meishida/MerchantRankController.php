<?php
// +----------------------------------------------------------------------
// | 每食达二开：人气榜周榜接口（D-456）
// | 商品榜复用 SpuRepository::getApiSearch（价格四态同口径）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaRankRepository;
use app\common\repositories\meishida\MerchantExtRepository;
use app\common\repositories\store\product\SpuRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class MerchantRankController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaRankRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function week()
    {
        $type = (string)$this->request->param('rank_type', 'product');
        if (!in_array($type, ['product', 'shop'], true)) $type = 'product';
        $limit = min(20, max(1, (int)$this->request->param('limit', 20)));
        $data = $this->repository->latest($type, $limit);

        if ($type === 'product' && $data['list']) {
            $ids = array_values(array_unique(array_map(function ($row) { return (int)$row['target_id']; }, $data['list'])));
            $userInfo = $this->request->isLogin() ? $this->request->userInfo() : null;
            $res = app()->make(SpuRepository::class)->getApiSearch(['product_ids' => $ids], 1, count($ids), $userInfo);
            $byId = [];
            foreach (($res['list'] ?? []) as $row) $byId[(int)$row['product_id']] = $row;
            $list = [];
            foreach ($data['list'] as $snap) {
                $pid = (int)$snap['target_id'];
                if (!isset($byId[$pid])) continue;
                $item = $byId[$pid];
                $item['rank_no'] = (int)$snap['rank_no'];
                $item['week_score'] = (int)$snap['score'];
                $list[] = $item;
            }
            $data['list'] = $list;
        } elseif ($type === 'shop' && $data['list']) {
            $ids = array_values(array_unique(array_map(function ($row) { return (int)$row['target_id']; }, $data['list'])));
            $mers = Db::name('merchant')->whereIn('mer_id', $ids)
                ->where('is_del', 0)->where('status', 1)->where('mer_state', 1)
                ->field('mer_id,mer_name,mer_avatar,mer_keyword,sales,care_count')
                ->select()->toArray();
            $map = [];
            foreach ($mers as $m) $map[(int)$m['mer_id']] = $m;
            $extRepo = app()->make(MerchantExtRepository::class);
            $list = [];
            foreach ($data['list'] as $snap) {
                $mid = (int)$snap['target_id'];
                if (!isset($map[$mid])) continue;
                $item = $map[$mid];
                $info = $extRepo->info($mid);
                $item['cert_level'] = (int)$info['cert_level'];
                $item['vip_flag'] = (int)$info['vip_flag'];
                $item['subject_type'] = (int)$info['subject_type'];
                $item['selling_points'] = $info['selling_points'];
                $item['rank_no'] = (int)$snap['rank_no'];
                $item['week_score'] = (int)$snap['score'];
                $list[] = $item;
            }
            $data['list'] = $list;
        }

        $data['count'] = count($data['list']);
        return app('json')->success($data);
    }
}
