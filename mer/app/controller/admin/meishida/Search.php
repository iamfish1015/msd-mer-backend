<?php
// +----------------------------------------------------------------------
// | 每食达 V5.16 · 平台端全局搜索接口
// | 路由：GET /sys/meishida/search?q=&types=&limit=
// | 权限：平台管理员登录态（AdminToken + AdminAuth）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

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
        return app('json')->success($this->service->platform($q, $types, $limit));
    }
}
