<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「支付监控」接口
// +----------------------------------------------------------------------
// | 路由：route/v6-pay-monitor.php（/v6/api/pay-monitor/*）
// |   GET  /v6/api/pay-monitor/overview            总览（今日支付/回调失败/对账）
// |   GET  /v6/api/pay-monitor/alerts              告警列表（状态/类型/关键词/日期）
// |   GET  /v6/api/pay-monitor/alerts/:id          告警详情（失败明细 + 本地订单快照）
// |   POST /v6/api/pay-monitor/alerts/:id/handle   处理（2 已恢复 / 3 已忽略）
// |   POST /v6/api/pay-monitor/alerts/:id/requery  重查微信侧并幂等补单
// | 权限码：读 pay.monitor.view；写 pay.monitor.handle（路由 _perm）
// | 数据：复用 MeishidaPayAlertRepository / MeishidaPayRecoveryService，不另建口径
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\repositories\meishida\MeishidaPayAlertRepository;
use app\common\services\pay\MeishidaPayRecoveryService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Db;

class PayMonitor extends BaseController
{
    /** @var MeishidaPayAlertRepository */
    private $repo;

    public function __construct(App $app, MeishidaPayAlertRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    /** 看板总览：今日支付/回调统计 + 失败原因分类 + 对账差异 */
    public function overview()
    {
        try {
            $data = $this->repo->overview();
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '支付监控总览读取失败，请稍后重试');
        }
        $degraded = !empty($data['alert_ready']) ? [] : ['pay_monitor.alert_table_not_ready'];
        return V6Support::ok($data, $degraded);
    }

    /** 告警列表（状态/类型/关键词/日期筛 + 分页 + 各状态汇总） */
    public function lst()
    {
        $page = max(1, (int)$this->request->param('page', 1));
        $pageSize = (int)$this->request->param('pageSize', 20);
        if ($pageSize < 1) $pageSize = 20;
        if ($pageSize > 100) $pageSize = 100;
        $where = [
            'status' => $this->request->param('status', ''),
            'alert_type' => (string)$this->request->param('alert_type', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
            'start_date' => (string)$this->request->param('start_date', ''),
            'end_date' => (string)$this->request->param('end_date', ''),
        ];
        try {
            $res = $this->repo->alertList($where, $page, $pageSize);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '支付告警列表读取失败，请稍后重试');
        }
        $degraded = !empty($res['alert_ready']) ? [] : ['pay_monitor.alert_table_not_ready'];
        return V6Support::ok([
            'list' => $res['list'] ?? [],
            'total' => (int)($res['count'] ?? 0),
            'page' => $page,
            'pageSize' => $pageSize,
            'summary' => $res['summary'] ?? ['pending' => 0, 'manual' => 0, 'recovered' => 0, 'ignored' => 0, 'total' => 0],
            'alert_ready' => !empty($res['alert_ready']),
            'note' => (string)($res['note'] ?? ''),
        ], $degraded);
    }

    /** 告警详情（失败事件明细 + 本地订单支付状态复核） */
    public function detail($id)
    {
        $alertId = (int)$id;
        if ($alertId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '告警编号不存在');
        }
        try {
            $detail = $this->repo->alertDetail($alertId);
            $sn = (string)($detail['alert']['out_trade_no'] ?? '');
            if ($sn !== '') {
                $detail['local'] = app()->make(MeishidaPayRecoveryService::class)->verifyLocalPaid($sn);
            } else {
                $detail['local'] = ['found' => false, 'biz' => 'unknown', 'paid' => false, 'cancelled' => false, 'raw' => []];
            }
            return V6Support::ok($detail);
        } catch (ValidateException $e) {
            return V6Support::err(404, 'NOT_FOUND', $e->getMessage());
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '支付告警详情读取失败，请稍后重试');
        }
    }

    /** 后台处理：标记已恢复(2) / 已忽略(3) */
    public function handle($id)
    {
        $alertId = (int)$id;
        if ($alertId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '告警编号不存在');
        }
        $status = (int)$this->request->param('status', 0);
        if (!in_array($status, [MeishidaPayAlertRepository::STATUS_RECOVERED, MeishidaPayAlertRepository::STATUS_IGNORED], true)) {
            return V6Support::err(400, 'PARAM_INVALID', '处理状态不合法（只能标记已恢复或已忽略）');
        }
        $remark = mb_substr(trim((string)$this->request->param('remark', '')), 0, 255);
        try {
            // 2026-12-27 评审修复：处理告警与审计同事务（must=true），留操作人/前后状态；不存在告警统一 404
            $beforeDetail = $this->repo->alertDetail($alertId);
            $beforeStatus = (int)($beforeDetail['alert']['status'] ?? 0);
            $admin = (array)$this->request->adminInfo();
            $adminId = (int)($admin['admin_id'] ?? 0);
            $operator = V6WriteSupport::platformOperator($admin, $adminId);
            $reqMeta = V6WriteSupport::requestMeta();
            Db::transaction(function () use ($alertId, $status, $adminId, $remark, $beforeStatus, $operator, $reqMeta) {
                $this->repo->handle($alertId, $status, $adminId, $remark);
                V6WriteSupport::audit(
                    'pay.alert.handle',
                    [
                        'target' => ['type' => 'pay_alert', 'id' => $alertId, 'sn' => ''],
                        'before' => ['status' => $beforeStatus],
                        'after' => ['status' => $status],
                        'merchant_id' => 0,
                        'remark' => '支付告警处理（' . ($status === MeishidaPayAlertRepository::STATUS_RECOVERED ? '已恢复' : '已忽略') . '）'
                            . ($remark !== '' ? '：' . $remark : ''),
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                    ['domain' => 'pay', 'module' => 'pay_alert', 'action' => 'handle'],
                    true
                );
            });
            $detail = $this->repo->alertDetail($alertId);
            return V6Support::ok(
                ['alert' => $detail['alert'] ?? []],
                [],
                ['message' => $status === MeishidaPayAlertRepository::STATUS_RECOVERED ? '已标记为已恢复' : '已忽略该告警']
            );
        } catch (ValidateException $e) {
            return V6Support::err(404, 'NOT_FOUND', $e->getMessage());
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '处理支付告警失败，请稍后重试');
        }
    }

    /** 重查补单：查微信侧状态，已支付则复用 pay_success_* 事件幂等补单，成功后告警置已恢复 */
    public function requery($id)
    {
        $alertId = (int)$id;
        if ($alertId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '告警编号不存在');
        }
        try {
            $detail = $this->repo->alertDetail($alertId);
        } catch (ValidateException $e) {
            return V6Support::err(404, 'NOT_FOUND', $e->getMessage());
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '支付告警读取失败，请稍后重试');
        }
        $alert = $detail['alert'] ?? [];
        $sn = trim((string)($alert['out_trade_no'] ?? ''));
        if ($sn === '') {
            return V6Support::err(400, 'NO_TRADE_NO', '该告警没有业务单号（验签/解析失败类），无法自动重查补单，请按错误信息排查配置');
        }
        try {
            /** @var MeishidaPayRecoveryService $recovery */
            $recovery = app()->make(MeishidaPayRecoveryService::class);
            $local = $recovery->verifyLocalPaid($sn);
            $payType = (int)($local['raw']['pay_type'] ?? 0);
            $result = $recovery->requeryAndReplay($sn, $payType);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '重查补单失败，请稍后重试');
        }
        if (empty($result['ok'])) {
            $msg = (string)($result['msg'] ?? '');
            if ($msg === '') {
                $msg = '重查补单失败';
            }
            return V6Support::err(422, 'REQUERY_FAILED', $msg, ['result' => $result]);
        }
        try {
            $admin = (array)$this->request->adminInfo();
            $adminId = (int)($admin['admin_id'] ?? 0);
            $operator = V6WriteSupport::platformOperator($admin, $adminId);
            $reqMeta = V6WriteSupport::requestMeta();
            $beforeStatus = (int)($alert['status'] ?? 0);
            $snLog = (string)($alert['out_trade_no'] ?? '');
            // 2026-12-27 评审修复：重查补单成功后的状态回写与审计同事务（must=true），资金相关操作可追溯
            Db::transaction(function () use ($alertId, $adminId, $snLog, $beforeStatus, $operator, $reqMeta) {
                $this->repo->handle(
                    $alertId,
                    MeishidaPayAlertRepository::STATUS_RECOVERED,
                    $adminId,
                    '后台重查补单成功'
                );
                V6WriteSupport::audit(
                    'pay.alert.requery',
                    [
                        'target' => ['type' => 'pay_alert', 'id' => $alertId, 'sn' => $snLog],
                        'before' => ['status' => $beforeStatus],
                        'after' => ['status' => MeishidaPayAlertRepository::STATUS_RECOVERED],
                        'merchant_id' => 0,
                        'remark' => '支付告警重查补单成功并置已恢复',
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                    ['domain' => 'pay', 'module' => 'pay_alert', 'action' => 'requery'],
                    true
                );
            });
            $after = $this->repo->alertDetail($alertId);
            return V6Support::ok(
                ['alert' => $after['alert'] ?? [], 'result' => $result],
                [],
                ['message' => '重查补单成功']
            );
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '重查已成功，但告警状态回写失败，请刷新后确认');
        }
    }

    private function adminId(): int
    {
        try {
            $admin = (array)$this->request->adminInfo();
            return (int)($admin['admin_id'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
