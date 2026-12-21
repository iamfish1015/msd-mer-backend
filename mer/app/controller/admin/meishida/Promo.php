<?php
// +----------------------------------------------------------------------
// | 每食达二开：G7 开屏/弹窗/专题平台配置（D-523）
// | 路由：/sys/meishida/promo/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaPromoRepository;
use crmeb\basic\BaseController;
use think\App;

class Promo extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaPromoRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function popupLst()
    {
        [$page, $limit] = $this->getPage();
        $type = (string)$this->request->param('type', 'splash');
        $where = $this->request->params(['status']);
        return app('json')->success($this->repository->popupList($type, $where, $page, $limit));
    }

    public function popupSave()
    {
        $data = $this->request->params([
            'promo_id', 'type', 'title', 'image', 'link_type', 'link_value', 'audience',
            'min_level', 'start_time', 'end_time', 'frequency', 'priority', 'status',
        ]);
        $id = $this->repository->savePopup($data);
        return app('json')->success(['promo_id' => $id], '保存成功');
    }

    public function popupToggle()
    {
        $this->repository->togglePopup((int)$this->request->param('promo_id'), (int)$this->request->param('status'));
        return app('json')->success('操作成功');
    }

    public function topicLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status']);
        return app('json')->success($this->repository->topicList($where, $page, $limit));
    }

    public function topicSave()
    {
        $data = $this->request->params([
            'topic_id', 'title', 'subtitle', 'theme', 'banner', 'product_ids',
            'sort', 'start_time', 'end_time', 'status',
        ]);
        $id = $this->repository->saveTopic($data);
        return app('json')->success(['topic_id' => $id], '保存成功');
    }

    public function topicToggle()
    {
        $this->repository->toggleTopic((int)$this->request->param('topic_id'), (int)$this->request->param('status'));
        return app('json')->success('操作成功');
    }
}
