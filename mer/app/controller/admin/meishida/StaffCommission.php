<?php
// +----------------------------------------------------------------------
// | 每食达：商户销售员提成 · 平台后台（L0）
// | 路由前缀：/sys/meishida/staff-commission
// | 能力：全局提成参数（上限/T+N/开关/硬上限）、全平台台账、超额/双身份审核。
// | 参数读写复用 eb_meishida_commission_config（group_key=staff_commission）。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaCommissionConfigRepository;
use app\common\repositories\meishida\OperationLogRepository;
use app\common\repositories\meishida\StaffCommissionRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class StaffCommission extends BaseController
{
    protected $commission;

    public function __construct(App $app, StaffCommissionRepository $commission)
    {
        parent::__construct($app);
        $this->commission = $commission;
    }

    /** 全平台提成汇总 + 当前参数 */
    public function summary()
    {
        $where = $this->request->params(['mer_id']);
        return app('json')->success($this->commission->adminSummary($where));
    }

    /** 全平台提成台账 */
    public function ledger()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['mer_id', 'staff_uid', 'status', 'audit_status', 'order_id',
            'order_sn', 'keyword', 'start_time', 'end_time']);
        return app('json')->success($this->commission->adminList($where, (int)$page, (int)$limit));
    }

    /** 审核超额/双身份提成：status=2 通过，status=3 驳回（驳回即作废不发） */
    public function audit()
    {
        $id = (int)$this->request->param('id', 0);
        $status = (int)$this->request->param('status', 0);
        $remark = (string)$this->request->param('remark', '');
        $result = $this->commission->audit($id, $status, (int)$this->request->adminId(), $remark);
        $this->oplog($status === 2 ? 'approve' : 'reject', (string)$id, $remark);
        return app('json')->success('审核完成', $result);
    }

    /** 平台全局提成参数（staff_commission 分组） */
    public function config()
    {
        $groups = app()->make(MeishidaCommissionConfigRepository::class)->grouped();
        $staff = [];
        foreach ($groups as $group) {
            if ((string)$group['group_key'] === 'staff_commission') {
                $staff = $group;
                break;
            }
        }
        return app('json')->success([
            'group' => $staff,
            'runtime' => $this->commission->config(),
        ]);
    }

    /** 保存平台全局参数（只允许本分组 key，交由配置服务校验上下限） */
    public function configSave()
    {
        $items = $this->request->param('configs', []);
        if (!is_array($items)) throw new ValidateException('参数格式错误');
        $allowed = [];
        $groups = app()->make(MeishidaCommissionConfigRepository::class)->grouped();
        foreach ($groups as $group) {
            if ((string)$group['group_key'] !== 'staff_commission') continue;
            foreach ($group['items'] as $item) $allowed[] = (string)$item['config_key'];
        }
        $clean = [];
        foreach ($items as $item) {
            $key = trim((string)($item['config_key'] ?? ''));
            if ($key === '' || !in_array($key, $allowed, true)) {
                throw new ValidateException('不支持的参数：' . $key);
            }
            $clean[] = ['config_key' => $key, 'value' => $item['value'] ?? ''];
        }
        $result = app()->make(MeishidaCommissionConfigRepository::class)
            ->saveBatch($clean, (int)$this->request->adminId());
        $this->oplog('config', 'staff_commission', '保存销售员提成参数');
        return app('json')->success($result, '参数已保存');
    }

    private function oplog(string $action, string $target, string $remark = ''): void
    {
        try {
            $admin = $this->request->adminInfo();
            app()->make(OperationLogRepository::class)->record(
                (int)$this->request->adminId(), (string)($admin['account'] ?? ''),
                'staff_commission', $action, (int)$target, $remark
            );
        } catch (\Throwable $e) {
            // 操作日志失败不阻断业务
        }
    }
}
