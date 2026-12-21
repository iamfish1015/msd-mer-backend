<?php
// +----------------------------------------------------------------------
// | 每食达：支付监控看板（平台后台）
// | 路由：/sys/meishida/pay-monitor/*
// | 数据：今日微信支付笔数/金额/成功率、回调失败按原因分类、告警/待补单列表、
// |       对账差异数（预留，接对账脚本产出）
// | 告警出口：后台顶栏红点（statistics/get_admin_todo）+ 本页列表，不做短信/推送
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaPayAlertRepository;
use app\common\services\pay\MeishidaPayRecoveryService;
use crmeb\basic\BaseController;
use think\App;

class PayMonitor extends BaseController
{
    /** @var MeishidaPayAlertRepository */
    protected $repository;

    public function __construct(App $app, MeishidaPayAlertRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 看板总览：今日支付/回调统计 + 失败原因分类 + 对账差异（预留） */
    public function overview()
    {
        return app('json')->success($this->repository->overview());
    }

    /** 告警列表（含状态/类型/单号/日期筛选 + 状态汇总） */
    public function lst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->alertList(
            $this->request->params(['status', 'alert_type', 'keyword', 'start_date', 'end_date']),
            $page,
            $limit
        ));
    }

    /** 告警详情（失败明细 + 本地订单快照） */
    public function detail($id)
    {
        $detail = $this->repository->alertDetail((int)$id);
        $sn = (string)($detail['alert']['out_trade_no'] ?? '');
        if ($sn !== '') {
            $detail['local'] = app()->make(MeishidaPayRecoveryService::class)->verifyLocalPaid($sn);
        } else {
            $detail['local'] = ['found' => false, 'biz' => 'unknown', 'paid' => false, 'cancelled' => false, 'raw' => []];
        }
        return app('json')->success($detail);
    }

    /** 后台处理：标记已恢复(2)/已忽略(3) */
    public function handle($id)
    {
        $status = (int)$this->request->param('status', 0);
        $remark = (string)$this->request->param('remark', '');
        $row = $this->repository->handle((int)$id, $status, (int)$this->request->adminId(), $remark);
        return app('json')->success('处理成功', $row);
    }

    /** 重查补单：查微信侧状态，已支付则复用 pay_success_* 事件幂等补单 */
    public function requery($id)
    {
        $detail = $this->repository->alertDetail((int)$id);
        $alert = $detail['alert'];
        $sn = (string)($alert['out_trade_no'] ?? '');
        if ($sn === '') {
            return app('json')->fail('该告警无业务单号（验签/解析失败类），无法自动重查补单，请按 errmsg 排查配置');
        }
        $recovery = app()->make(MeishidaPayRecoveryService::class);
        $local = $recovery->verifyLocalPaid($sn);
        $payType = (int)($local['raw']['pay_type'] ?? 0);
        $result = $recovery->requeryAndReplay($sn, $payType);
        if (!empty($result['ok'])) {
            $this->repository->handle((int)$id, MeishidaPayAlertRepository::STATUS_RECOVERED,
                (int)$this->request->adminId(), '后台重查补单成功');
            return app('json')->success('重查补单成功', $result);
        }
        return app('json')->fail($result['msg'] ?: '重查补单失败');
    }
}
