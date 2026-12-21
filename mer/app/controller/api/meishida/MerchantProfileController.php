<?php
// +----------------------------------------------------------------------
// | 每食达二开：商户店铺资料接口（B6/D-437）
// | 全部路由挂 UserTokenMiddleware；mer_id 由 staff 绑定解析
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProfileRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantProfileController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantProfileRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function detail()
    {
        return app('json')->success($this->repository->detail((int)$this->request->uid()));
    }

    public function save()
    {
        $points = $this->request->param('selling_points', []);
        if (is_string($points)) {
            $decoded = json_decode($points, true);
            $points = is_array($decoded) ? $decoded : [];
        }
        $payload = [
            'cold_storage_capacity' => (string)$this->request->param('cold_storage_capacity', ''),
            'cold_truck_num' => (int)$this->request->param('cold_truck_num', 0),
            'selling_points' => is_array($points) ? $points : [],
        ];
        // D-780 核心店铺字段：仅提交审核，不直接生效
        foreach (['mer_name', 'mer_keyword', 'mer_address', 'service_phone', 'mer_info'] as $field) {
            if ($this->request->param($field, null) !== null) {
                $payload[$field] = (string)$this->request->param($field, '');
            }
        }
        // D-460 店铺坐标（成对保存/清除）
        if ($this->request->param('lat', null) !== null || $this->request->param('long', null) !== null) {
            $payload['lat'] = (string)$this->request->param('lat', '');
            $payload['long'] = (string)$this->request->param('long', '');
        }
        return app('json')->success($this->repository->save((int)$this->request->uid(), $payload));
    }

    /** D-782 商户查看驳回详情后标记已读 */
    public function markRejectRead()
    {
        return app('json')->success($this->repository->markRejectReadByUid((int)$this->request->uid()));
    }
}
