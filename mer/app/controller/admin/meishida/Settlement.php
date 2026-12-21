<?php
// +----------------------------------------------------------------------
// | 每食达二开：A6 分佣报表 + M3 结算提现（D-628）
// | 路由：/sys/meishida/report/commission/*、/sys/meishida/settlement/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaReportRepository;
use app\common\repositories\meishida\MeishidaSettlementRepository;
use app\common\repositories\meishida\MeishidaWithdrawRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class Settlement extends BaseController
{
    protected $report;
    protected $settlement;
    protected $withdraw;

    public function __construct(App $app, MeishidaReportRepository $report,
                                MeishidaSettlementRepository $settlement, MeishidaWithdrawRepository $withdraw)
    {
        parent::__construct($app);
        $this->report = $report;
        $this->settlement = $settlement;
        $this->withdraw = $withdraw;
    }

    public function reportSummary()
    {
        return app('json')->success($this->report->summary($this->reportWhere()));
    }

    public function reportBreakdown()
    {
        $type = (string)$this->request->param('type', 'role');
        $where = $this->reportWhere();
        $map = [
            'role' => 'byRole', 'merchant' => 'byMerchant',
            'user' => 'byUser', 'scene' => 'byScene',
        ];
        if (!isset($map[$type])) return app('json')->fail('报表类型无效');
        return app('json')->success($this->report->{$map[$type]}($where));
    }

    public function batchLst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->settlement->batches((int)$page, (int)$limit));
    }

    public function batchRun()
    {
        $result = $this->settlement->runWeekly((int)$this->request->adminId());
        if (isset($result['enabled']) && $result['enabled'] === false) {
            return app('json')->fail('计佣切换日未设置，暂不能执行周结');
        }
        $this->oplog('run', (string)$result['batch_no'], '执行周结');
        return app('json')->success($result, !empty($result['created']) ? '周结已完成' : '本周已结，未重复执行');
    }

    public function withdrawLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['uid', 'status', 'source', 'keyword', 'start_time', 'end_time']);
        return app('json')->success($this->withdraw->list($where, (int)$page, (int)$limit));
    }

    public function withdrawAudit()
    {
        $id = (int)$this->request->param('withdraw_id', 0);
        $status = (int)$this->request->param('status', 0);
        $remark = (string)$this->request->param('remark', '');
        $this->withdraw->audit($id, $status, (int)$this->request->adminId(), $remark);
        $this->oplog($status === 1 ? 'approve' : 'reject', (string)$id, $remark);
        return app('json')->success('审核完成');
    }

    public function withdrawPay()
    {
        $id = (int)$this->request->param('withdraw_id', 0);
        $voucher = (string)$this->request->param('pay_voucher', '');
        $remark = (string)$this->request->param('remark', '');
        $this->withdraw->pay($id, (int)$this->request->adminId(), $voucher, $remark);
        $this->oplog('pay', (string)$id, $remark);
        return app('json')->success('打款登记完成');
    }

    public function withdrawWechatPay()
    {
        $id = (int)$this->request->param('withdraw_id', 0);
        $result = $this->withdraw->payByWechat($id, (int)$this->request->adminId(), (bool)$this->request->param('confirm', 0));
        $this->oplog('wechat_pay', (string)$id, (string)($result['state'] ?? ''));
        return app('json')->success('微信打款已发起', $result);
    }

    public function taxRows()
    {
        $where = $this->request->params(['start_time', 'end_time']);
        return app('json')->success($this->withdraw->taxRows($where));
    }

    private function reportWhere(): array
    {
        return $this->request->params(['mer_id', 'start_time', 'end_time']);
    }

    private function oplog(string $action, string $target, string $remark = ''): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(), (string)($admin['account'] ?? ''),
            'settlement', $action, (int)$target, $remark
        );
    }
}
