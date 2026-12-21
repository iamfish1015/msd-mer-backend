<?php
// +----------------------------------------------------------------------
// | 每食达二开：平台审核台接口（D-439）
// | 全部路由挂 UserTokenMiddleware；白名单校验在仓库层
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantReviewRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantReviewController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantReviewRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function summary()
    {
        return app('json')->success($this->repository->summary((int)$this->request->uid()));
    }

    public function applyList()
    {
        return app('json')->success($this->repository->applyList(
            (int)$this->request->uid(),
            $this->request->params(['status', 'page', 'limit'])
        ));
    }

    public function certList()
    {
        return app('json')->success($this->repository->certList(
            (int)$this->request->uid(),
            $this->request->params(['status', 'page', 'limit'])
        ));
    }

    public function applyAudit()
    {
        return app('json')->success($this->repository->applyAudit(
            (int)$this->request->uid(),
            (int)$this->request->param('id', 0),
            (string)$this->request->param('action', ''),
            (string)$this->request->param('fail_msg', '')
        ));
    }

    public function certAudit()
    {
        return app('json')->success($this->repository->certAudit(
            (int)$this->request->uid(),
            (int)$this->request->param('id', 0),
            (string)$this->request->param('action', ''),
            (string)$this->request->param('fail_msg', '')
        ));
    }

    /** D-566 平台业务员待审 */
    public function platformList()
    {
        return app('json')->success($this->repository->platformList(
            (int)$this->request->uid(),
            $this->request->params(['status', 'page', 'limit'])
        ));
    }

    /** D-780 店铺资料修改待审 */
    public function profileList()
    {
        return app('json')->success($this->repository->profileList(
            (int)$this->request->uid(),
            $this->request->params(['page', 'limit', 'mer_id'])
        ));
    }

    /** D-780 店铺资料审核 */
    public function profileAudit()
    {
        return app('json')->success($this->repository->profileAudit(
            (int)$this->request->uid(),
            (int)$this->request->param('id', 0),
            (string)$this->request->param('action', ''),
            (string)$this->request->param('fail_msg', '')
        ));
    }

    /** D-787 卖家运费待审 */
    public function freightList()
    {
        return app('json')->success($this->repository->freightList(
            (int)$this->request->uid(),
            $this->request->params(['page', 'limit'])
        ));
    }

    /** D-787 卖家运费审核 */
    public function freightAudit()
    {
        return app('json')->success($this->repository->freightAudit(
            (int)$this->request->uid(),
            (int)$this->request->param('id', 0),
            (string)$this->request->param('action', ''),
            (string)$this->request->param('fail_msg', '')
        ));
    }

    /** D-566 平台业务员审核（rate 为百分比） */
    public function platformAudit()
    {
        return app('json')->success($this->repository->platformAudit(
            (int)$this->request->uid(),
            (int)$this->request->param('id', 0),
            (string)$this->request->param('action', ''),
            (string)$this->request->param('fail_msg', ''),
            (float)$this->request->param('rate', 0)
        ));
    }
}
