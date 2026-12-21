<?php
// +----------------------------------------------------------------------
// | 每食达：0 元拿样 C 端接口（G4 / D-509）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaSampleRepository;
use app\common\services\meishida\BuyerRightsRules;
use crmeb\basic\BaseController;
use think\App;

class MeishidaSampleController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaSampleRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 拿样活动列表 */
    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['mer_id', 'product_id']);
        return app('json')->success($this->repository->apiList($where, $page, $limit));
    }

    /** 拿样活动详情 */
    public function detail($id)
    {
        return app('json')->success($this->repository->apiDetail((int)$id, (int)$this->request->uid()));
    }

    /** 当前用户拿样额度 */
    public function quota()
    {
        $data = $this->repository->quotaInfo((int)$this->request->uid());
        // 规则说明与判定同源（BuyerRightsRules::ruleLines；只列真实可兑现项）
        $data['rule_lines'] = BuyerRightsRules::ruleLines();
        return app('json')->success($data);
    }

    /** 拿样资格校验并生成待关联记录 */
    public function check()
    {
        $activityId = (int)$this->request->param('activity_id');
        return app('json')->success($this->repository->check((int)$this->request->uid(), $activityId));
    }

    /** 我的拿样 */
    public function mine()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->mine((int)$this->request->uid(), $page, $limit));
    }
}
