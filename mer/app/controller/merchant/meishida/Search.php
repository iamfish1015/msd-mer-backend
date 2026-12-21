<?php
// +----------------------------------------------------------------------
// | 每食达 V5.16 · 商户端全局搜索接口
// | 路由：GET /mer/meishida/search?q=&types=&limit=
// | 越权：mer_id 只从登录态取（$this->request->merId()），不接受客户端传参
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\SearchService;
use crmeb\basic\BaseController;
use think\App;

class Search extends BaseController
{
    /** @var SearchService */
    protected $service;

    public function __construct(App $app, SearchService $service)
    {
        parent::__construct($app);
        $this->service = $service;
    }

    public function index()
    {
        $q = (string)$this->request->param('q', '');
        $types = (string)$this->request->param('types', '');
        $limit = $this->request->param('limit', 5);
        $merId = (int)$this->request->merId();
        return app('json')->success($this->service->merchant($q, $types, $limit, $merId));
    }
}
