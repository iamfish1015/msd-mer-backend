<?php
// +----------------------------------------------------------------------
// | 每食达二开：行情采集后台接口（D-486）
// | 鉴权：AdminTokenMiddleware + AdminAuthMiddleware（CRMEB 后台管理员）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MarketPriceRepository;
use crmeb\basic\BaseController;
use think\App;

class MarketPrice extends BaseController
{
    protected $repository;

    public function __construct(App $app, MarketPriceRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function cates()
    {
        return app('json')->success($this->repository->cates());
    }

    public function specs()
    {
        return app('json')->success($this->repository->specs((int)$this->request->param('market_cate_id', 0)));
    }

    public function specSave()
    {
        $data = $this->request->params([
            'spec_id', 'market_cate_id', 'spec_name', 'unit', 'sort',
        ]);
        return app('json')->success($this->repository->saveSpec($data));
    }

    public function specDelete($id)
    {
        return app('json')->success($this->repository->deleteSpec((int)$id));
    }

    public function priceLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params([
            'price_type', 'market_cate_id', 'date_start', 'date_end', 'keyword',
        ]);
        return app('json')->success($this->repository->priceList($where, $page, $limit));
    }

    public function priceSave()
    {
        $data = $this->request->params([
            'price_id', 'price_type', 'market_cate_id', 'spec_id', 'spec_name', 'unit',
            'region', 'market_code', 'market_name', 'price_main', 'price_min', 'price_max',
            'period_type', 'price_date', 'source_type', 'source_url', 'evidence_path',
            'collector', 'sample_count', 'remark',
        ]);
        return app('json')->success($this->repository->savePrice($data));
    }

    public function priceImport()
    {
        $rows = $this->request->param('rows', []);
        if (!is_array($rows)) $rows = [];
        return app('json')->success($this->repository->importRows($rows));
    }

    public function priceDelete($id)
    {
        return app('json')->success($this->repository->deletePrice((int)$id));
    }

    public function summary()
    {
        return app('json')->success($this->repository->summary());
    }
}
