<?php
// +----------------------------------------------------------------------
// | 每食达二开：预存 A 线 C 端接口（小程序「我的-余额 / 充值 / 流水」）
// | 路由：route/api/meishidaBalance.php → /api/meishida/balance/*
// | 接口：A-API-01 余额总览 / A-API-02 套餐列表 / A-API-03 充值下单 / A-API-04 充值单状态
// |       A-API-05 流水列表 / A-API-06 流水详情 / A-API-16 余额规则
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaBalanceRepository;
use crmeb\basic\BaseController;
use think\App;

class BalanceController extends BaseController
{
    /** @var MeishidaBalanceRepository */
    protected $repository;

    public function __construct(App $app, MeishidaBalanceRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** A-API-01 余额总览（可用余额/累计充值/累计赠送/累计消费/可退余额/上限已用与剩余） */
    public function info()
    {
        return app('json')->success($this->repository->info((int)$this->request->uid()));
    }

    /** A-API-02 充值套餐列表（含限额提示；下架/未生效不下发） */
    public function packages()
    {
        return app('json')->success($this->repository->packages((int)$this->request->uid()));
    }

    /** A-API-03 创建充值单 → 返回微信支付参数（旧 JSAPI，B2b 改造后由后端自动切换） */
    public function rechargeOrder()
    {
        $input = $this->request->params(['package_id', 'price', 'pay_type', 'return_url']);
        return app('json')->success($this->repository->createRechargeOrder((int)$this->request->uid(), $input));
    }

    /** A-API-04 充值单状态轮询（支付成功后前端轮询 3 次） */
    public function rechargeResult()
    {
        $sn = (string)$this->request->param('sn', '');
        return app('json')->success($this->repository->rechargeResult((int)$this->request->uid(), $sn));
    }

    /** A-API-05 余额流水列表（分页 + 类型/日期筛选） */
    public function logList()
    {
        [$page, $limit] = $this->getPage();
        $filters = $this->request->params(['biz_type', 'date_from', 'date_to']);
        return app('json')->success($this->repository->logList(
            (int)$this->request->uid(),
            $filters,
            (int)$page,
            min(50, max(1, (int)$limit))
        ));
    }

    /** A-API-06 流水详情（只能查本人，附关联业务单摘要） */
    public function logDetail()
    {
        $logId = (int)$this->request->param('id', 0);
        return app('json')->success($this->repository->logDetail((int)$this->request->uid(), $logId));
    }

    /** A-API-16 余额规则/协议（充值前勾选展示） */
    public function agreement()
    {
        return app('json')->success($this->repository->agreement());
    }
}
