<?php
// +----------------------------------------------------------------------
// | 每食达二开：预存 A 线平台后台（充值套餐 + 限额/阈值配置）
// | 路由：route/admin/meishidaRecharge.php → /sys/meishida/recharge/*
// | 接口：A-API-26 套餐列表 / A-API-27 新增套餐 / A-API-28 编辑套餐 / A-API-29 上下架
// |       A-API-47 限额/阈值配置（P0 部分：充值限额 5 档 + 补偿/退款阈值 + 开关只读）
// | 留痕：每个写操作写 eb_msd_operation_log（module=recharge_package / finance_config）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaBalanceRepository;
use app\common\repositories\meishida\MeishidaFinanceConfigRepository;
use app\common\repositories\meishida\OperationLogRepository;
use app\common\repositories\meishida\RechargePackageRepository;
use crmeb\basic\BaseController;
use think\App;

class Recharge extends BaseController
{
    /** @var RechargePackageRepository */
    protected $packageRepository;

    public function __construct(App $app, RechargePackageRepository $packageRepository)
    {
        parent::__construct($app);
        $this->packageRepository = $packageRepository;
    }

    /** A-API-26 套餐列表（含下架/未生效，标记 effective） */
    public function packageList()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword', 'status']);
        return app('json')->success($this->packageRepository->adminList($where, (int)$page, (int)$limit));
    }

    /** A-API-27 / A-API-28 新增/编辑套餐（带 id 即编辑；变更留痕 + 赠送比例上限校验） */
    public function packageSave()
    {
        $data = $this->request->params([
            'package_id', 'package_code', 'title', 'price', 'give_price', 'tag',
            'limit_per_user', 'limit_daily', 'sort', 'status', 'start_time', 'end_time',
        ]);
        $maxGiveRate = app()->make(MeishidaFinanceConfigRepository::class)
            ->getValue('recharge.give_rate_max', '0.3000');
        $result = $this->packageRepository->save($data, (int)$this->request->adminId(), $maxGiveRate);
        $this->oplog(
            $result['created'] ? 'create' : 'update',
            (int)$result['package_id'],
            ($data['package_code'] ?? '') . ' ' . ($data['title'] ?? ''),
            ['before' => $result['before'], 'after' => $result['after']],
            'recharge_package'
        );
        return app('json')->success($result, $result['created'] ? '套餐已创建' : '套餐已保存');
    }

    /** A-API-29 上下架（下架不影响已下单） */
    public function packageToggle()
    {
        $packageId = (int)$this->request->param('package_id', 0);
        $status = (int)$this->request->param('status', 0);
        $result = $this->packageRepository->toggle($packageId, $status, (int)$this->request->adminId());
        $this->oplog('toggle', $packageId, $status === 1 ? '上架' : '下架', ['status' => $status], 'recharge_package');
        return app('json')->success($result, '操作成功');
    }

    /** A-API-47 P0：限额/阈值配置（含原生充值/余额开关只读展示） */
    public function config()
    {
        $finance = app()->make(MeishidaFinanceConfigRepository::class);
        $balance = app()->make(MeishidaBalanceRepository::class);
        return app('json')->success([
            'groups' => $finance->grouped(),
            'switches' => $balance->switches(),
            'readonly_notice' => '充值/余额总闸（recharge_switch / balance_func_status / yue_pay_status）在「商城配置」维护；本页只维护 A 线限额与审核阈值。',
        ]);
    }

    /** A-API-47 保存配置：服务端逐项校验 + 跨字段约束 + 缓存刷新（本配置无缓存直读） */
    public function configSave()
    {
        $items = $this->request->param('configs', []);
        $result = app()->make(MeishidaFinanceConfigRepository::class)
            ->saveBatch(is_array($items) ? $items : [], (int)$this->request->adminId());
        $this->oplog('config', 0, '保存充值限额/阈值配置', $items, 'finance_config');
        return app('json')->success($result, '参数已保存');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null, string $module = 'recharge_package'): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            $module,
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
