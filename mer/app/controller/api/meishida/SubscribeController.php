<?php
// +----------------------------------------------------------------------
// | 每食达二开：订阅消息模板接口（D-472）
// | C 端登录后拉取启用中的模板，仅用于 wx.requestSubscribeMessage
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\NotifyConfigRepository;
use crmeb\basic\BaseController;
use think\App;

class SubscribeController extends BaseController
{
    protected $repository;

    public function __construct(App $app, NotifyConfigRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 启用中的订阅模板（未启用/未配 template_id 一律不下发） */
    public function templates()
    {
        $list = array_values(array_filter($this->repository->enabledList(), function ($item) {
            return trim((string)$item['template_id']) !== '';
        }));
        return app('json')->success([
            'list' => $list,
            'count' => count($list),
        ]);
    }
}
