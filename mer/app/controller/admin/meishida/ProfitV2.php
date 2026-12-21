<?php
// +----------------------------------------------------------------------
// | 每食达 P1：分润 v2 规则配置后台控制器（T2）+ 渠道组织树（T3）
// | 路由前缀：/sys/meishida/profit-v2/*（route/admin/meishidaProfitV2.php）
// | 开关：msd_profit_v2_enabled 默认 0（关闭时除 boot 外全部返回「未启用」；旧接口 /ml/meishida/profit/* 不受影响）
// | 权限：复用 ProfitRuleRepository::callerIdentity 的 L0–L4 判定；角色类型管理仅 L0
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\ChannelTreeRepository;
use app\common\repositories\meishida\ProfitRuleRepository;
use app\common\repositories\meishida\ProfitRuleSetRepository;
use app\common\repositories\meishida\ProfitSnapshotRepository;
use app\common\repositories\meishida\ProfitReconRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class ProfitV2 extends BaseController
{
    /** @var ProfitRuleSetRepository */
    protected $repo;

    public function __construct(App $app, ProfitRuleSetRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    /** 开关 + 当前身份 + 枚举 + 生效版本（页面骨架初始化；关闭时也返回 enabled=false） */
    public function boot()
    {
        return app('json')->success($this->repo->boot($this->identity()));
    }

    // ==================================================================
    // 角色类型（页面 3）
    // ==================================================================

    public function roleTypes()
    {
        $this->repo->assertEnabled();
        return app('json')->success($this->repo->roleTypes([
            'segment' => (string)$this->request->param('segment', ''),
            'status' => $this->request->param('status', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
        ]));
    }

    public function saveRoleType()
    {
        $data = $this->request->params([
            'role_type_id', 'role_key', 'role_name', 'segment', 'bind_mode', 'level_no',
            'cap_ratio', 'cap_group', 'cap_group_ratio', 'editable_levels', 'is_system',
            'status', 'sort', 'remark', 'reason',
        ]);
        list($operatorId, $operatorName) = $this->operator();
        $data['operator_name'] = $operatorName;
        return app('json')->success($this->repo->saveRoleType($data, $operatorId, $operatorName, $this->identity()));
    }

    public function roleTypeStatus()
    {
        $roleTypeId = (int)$this->request->param('role_type_id', 0);
        $status = (int)$this->request->param('status', 0);
        if ($roleTypeId <= 0) return app('json')->fail('缺少 role_type_id');
        list($operatorId, $operatorName) = $this->operator();
        return app('json')->success($this->repo->setRoleTypeStatus(
            $roleTypeId, $status, $operatorId, $operatorName, $this->identity(),
            (string)$this->request->param('reason', '')
        ));
    }

    // ==================================================================
    // 规则集（页面 1/2）
    // ==================================================================

    public function ruleSets()
    {
        $this->repo->assertEnabled();
        return app('json')->success($this->repo->ruleSets([
            'scope_type' => (string)$this->request->param('scope_type', ''),
            'scope_id' => $this->request->param('scope_id', ''),
            'status' => $this->request->param('status', ''),
            'audit_status' => $this->request->param('audit_status', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
        ], (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20)));
    }

    public function ruleSetDetail()
    {
        $this->repo->assertEnabled();
        $setId = (int)$this->request->param('set_id', 0);
        if ($setId <= 0) return app('json')->fail('缺少 set_id');
        return app('json')->success($this->repo->ruleSetDetail($setId));
    }

    public function saveRuleSet()
    {
        $this->repo->assertEnabled();
        $data = $this->request->params([
            'set_id', 'set_name', 'scope_type', 'scope_id', 'priority',
            'effective_from', 'effective_to', 'rules', 'remark', 'reason',
        ]);
        list($operatorId, $operatorName) = $this->operator();
        $data['operator_name'] = $operatorName;
        return app('json')->success($this->repo->saveRuleSet($data, $operatorId, $operatorName, $this->identity()));
    }

    public function publishRuleSet()
    {
        $this->repo->assertEnabled();
        $setId = (int)$this->request->param('set_id', 0);
        if ($setId <= 0) return app('json')->fail('缺少 set_id');
        list($operatorId, $operatorName) = $this->operator();
        return app('json')->success($this->repo->publishRuleSet(
            $setId, $operatorId, $operatorName, $this->identity(), (string)$this->request->param('reason', '')
        ));
    }

    public function archiveRuleSet()
    {
        $this->repo->assertEnabled();
        $setId = (int)$this->request->param('set_id', 0);
        if ($setId <= 0) return app('json')->fail('缺少 set_id');
        list($operatorId, $operatorName) = $this->operator();
        return app('json')->success($this->repo->archiveRuleSet(
            $setId, $operatorId, $operatorName, $this->identity(), (string)$this->request->param('reason', '')
        ));
    }

    public function auditRuleSet()
    {
        $this->repo->assertEnabled();
        $targetType = (string)$this->request->param('target_type', 'set');
        if (!in_array($targetType, ['set', 'rule'], true)) return app('json')->fail('target_type 只能为 set / rule');
        if ($targetType === 'set' && (int)$this->request->param('set_id', 0) <= 0) return app('json')->fail('缺少 set_id');
        if ($targetType === 'rule' && (int)$this->request->param('rule_id', 0) <= 0) return app('json')->fail('缺少 rule_id');
        list($operatorId, $operatorName) = $this->operator();
        if ($targetType === 'rule') {
            return app('json')->success($this->repo->auditRule(
                (int)$this->request->param('rule_id', 0), (int)$this->request->param('approve', 0),
                $operatorId, $operatorName, $this->identity(), (string)$this->request->param('remark', '')
            ));
        }
        return app('json')->success($this->repo->auditRuleSet(
            (int)$this->request->param('set_id', 0), (int)$this->request->param('approve', 0), $operatorId, $operatorName,
            $this->identity(), (string)$this->request->param('remark', '')
        ));
    }

    // ==================================================================
    // 规则 / 规则变更审计（页面 2/4/9）
    // ==================================================================

    public function rules()
    {
        $this->repo->assertEnabled();
        return app('json')->success($this->repo->rules([
            'set_id' => $this->request->param('set_id', ''),
            'rule_scope' => (string)$this->request->param('rule_scope', ''),
            'segment' => (string)$this->request->param('segment', ''),
            'status' => $this->request->param('status', ''),
            'subject_id' => (string)$this->request->param('subject_id', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
        ], (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20)));
    }

    public function saveRule()
    {
        $this->repo->assertEnabled();
        $data = $this->request->params([
            'rule_id', 'rule_scope', 'set_id', 'segment', 'rule_name', 'subject_type', 'subject_id',
            'value_base', 'calc_type', 'value', 'fixed_amount', 'scope_type', 'mer_id', 'category_id',
            'product_id', 'sku_unique', 'min_order', 'max_order', 'priority',
            'effective_from', 'effective_to', 'status', 'tiers', 'remark', 'reason',
        ]);
        list($operatorId, $operatorName) = $this->operator();
        return app('json')->success($this->repo->saveRule($data, $operatorId, $operatorName, $this->identity()));
    }

    public function ruleChanges()
    {
        return app('json')->success($this->repo->ruleChanges([
            'target_type' => (string)$this->request->param('target_type', ''),
            'target_id' => $this->request->param('target_id', ''),
            'action' => (string)$this->request->param('action', ''),
            'operator_id' => $this->request->param('operator_id', ''),
            'start_time' => (string)$this->request->param('start_time', ''),
            'end_time' => (string)$this->request->param('end_time', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
        ], (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20)));
    }

    // ==================================================================
    // 分润明细 / 快照查询（T8，只读；数据由 T4/T5 ProfitSnapshotRepository 落库）
    // 约束：仅 SELECT / 仓储读方法，无任何写库路径；开关关闭时与其他 v2 接口一致返回「未启用」
    // ==================================================================

    /** 快照列表：按订单号 / 商户 / 时间区间 / calc_version 查询（分页） */
    public function snapshots()
    {
        $this->repo->assertEnabled();
        $where = [
            'order_id' => $this->request->param('order_id', ''),
            'mer_id' => $this->request->param('mer_id', ''),
            'calc_version' => (string)$this->request->param('calc_version', ''),
            'start_time' => (string)$this->request->param('start_time', ''),
            'end_time' => (string)$this->request->param('end_time', ''),
        ];
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(100, max(1, (int)$this->request->param('limit', 20)));
        try {
            /** @var ProfitSnapshotRepository $snapRepo */
            $snapRepo = app()->make(ProfitSnapshotRepository::class);
            $result = $snapRepo->lst($where, $page, $limit);
        } catch (\Throwable $e) {
            // 快照仓储/新表未部署（如生产 T1、T5 尚未执行）→ 友好返回，不 500
            return app('json')->fail('快照查询组件未就绪：' . ($e->getMessage() ?: 'ProfitSnapshotRepository 不可用'));
        }
        $list = $result['list'] ?? [];
        $this->decorateSnapshots($list);
        return app('json')->success(['count' => (int)($result['count'] ?? count($list)), 'list' => $list]);
    }

    /** 快照详情：按订单号读主行 + 逐主体明细 + 规则版本（只读） */
    public function snapshotDetail()
    {
        $this->repo->assertEnabled();
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) return app('json')->fail('缺少订单号 order_id');
        try {
            /** @var ProfitSnapshotRepository $snapRepo */
            $snapRepo = app()->make(ProfitSnapshotRepository::class);
            $detail = $snapRepo->detail($orderId);
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage() ?: ('该订单暂无分润快照：' . $orderId));
        }
        $rows = [$detail['profit']];
        $this->decorateSnapshots($rows);
        $detail['profit'] = $rows[0];
        // T9：补「原应发 / 已冲正 / 净额」（只读；T7 冲正行/冲正记录）
        $detail = $this->decorateSnapshotNet($detail);
        return app('json')->success($detail);
    }

    /**
     * T9 只读扩展：快照详情补冲正/净额（原应发 / 已冲正 / 净额 + 逐主体净额 + 冲正记录）
     * 数据来源：T7 已落库的 profit_snapshot_item(status=3) 与 profit_reversal（表不存在时降级为空）
     * @param array $detail ProfitSnapshotRepository::detail() 结果
     */
    private function decorateSnapshotNet(array $detail): array
    {
        $profit = $detail['profit'] ?? [];
        $profitId = (int)($profit['id'] ?? 0);
        $orderId = (int)($profit['order_id'] ?? 0);
        $original = round((float)($profit['profit_amount'] ?? 0), 2);
        $items = (array)($detail['items'] ?? []);

        $reversalRows = [];
        $reversalRecords = [];
        if ($profitId > 0) {
            try {
                /** @var ProfitSnapshotRepository $snapRepo */
                $snapRepo = app()->make(ProfitSnapshotRepository::class);
                $reversalRows = $snapRepo->reversals($profitId);
            } catch (\Throwable $e) {
                // 冲正表未执行/查询异常：按无冲正处理（不影响原快照展示）
                $reversalRows = [];
            }
        }
        try {
            if ($orderId > 0) {
                $reversalRecords = Db::name('meishida_profit_reversal')->where('order_id', $orderId)
                    ->field('id,order_id,refund_order_id,refund_type,refund_goods_amount,cumulative_refund_amount,'
                        . 'refund_ratio,before_profit,current_net_profit,after_profit,item_count,total_reversal,'
                        . 'rule_set_id,rule_set_version,snapshot_hash,status,source,create_time')
                    ->order('id asc')->select()->toArray();
            }
        } catch (\Throwable $e) {
            $reversalRecords = [];
        }

        // 逐主体净额：原行(amount) / 已冲正(同主体冲正行合计) / 净额
        $reversalByItem = [];
        $reversalBySubject = [];
        foreach ($reversalRows as $row) {
            $reversalByItem[(int)($row['reversal_of'] ?? 0)] =
                ($reversalByItem[(int)($row['reversal_of'] ?? 0)] ?? 0.0) + (float)$row['amount'];
            $key = $this->netSubjectKey($row);
            $reversalBySubject[$key] = ($reversalBySubject[$key] ?? 0.0) + (float)$row['amount'];
        }
        $itemNet = [];
        $sumOriginal = 0.0;
        $sumReversal = 0.0;
        foreach ($items as $item) {
            $orig = round((float)($item['amount'] ?? 0), 2);
            $rev = round($reversalByItem[(int)($item['item_id'] ?? 0)] ?? 0.0, 2);
            $sumOriginal += $orig;
            $sumReversal += $rev;
            $itemNet[] = [
                'item_id' => (int)($item['item_id'] ?? 0),
                'segment' => (string)($item['segment'] ?? ''),
                'subject_type' => (string)($item['subject_type'] ?? ''),
                'subject_id' => (string)($item['subject_id'] ?? ''),
                'role_key' => (string)($item['role_key'] ?? ''),
                'role_name' => (string)($item['role_name'] ?? ''),
                'original_amount' => $orig,
                'reversal_amount' => $rev,
                'net_amount' => round($orig + $rev, 2),
            ];
        }
        $netAmount = round($sumOriginal + $sumReversal, 2);
        $detail['net'] = [
            'original_amount' => round($original, 2),          // 原应发（=快照毛利池 G，不可变）
            'reversed_amount' => round(-$sumReversal, 2),     // 已冲正（正数展示）
            'net_amount' => $netAmount,                        // 净额 = 原应发 − 已冲正
            'reversal_count' => count($reversalRows),
            'closed' => abs($netAmount - round($original + $sumReversal, 2)) < 0.005,
            'items' => $itemNet,
            'reversal_records' => $reversalRecords,
        ];
        return $detail;
    }

    /** 净额按主体聚合 key（与快照行 uk_item 语义一致：段+主体类型+主体ID+角色） */
    private function netSubjectKey(array $item): string
    {
        return (string)($item['segment'] ?? '') . '|' . (string)($item['subject_type'] ?? '')
            . '|' . (string)($item['subject_id'] ?? '') . '|' . (string)($item['role_key'] ?? '');
    }

    /**
     * 快照列表展示增强（只读）：商户名 / 订单号 / 规则集名 / 段金额 / 渠道段明细
     * @param array $list 快照主行（来自 ProfitSnapshotRepository::lst）
     */
    private function decorateSnapshots(array &$list): void
    {
        if (!$list) return;
        $merIds = [];
        $orderIds = [];
        $setIds = [];
        $profitIds = [];
        foreach ($list as $row) {
            $merIds[] = (int)$row['mer_id'];
            $orderIds[] = (int)$row['order_id'];
            $setIds[] = (int)$row['rule_set_id'];
            $profitIds[] = (int)$row['id'];
        }
        $merNames = $merIds
            ? Db::name('merchant')->whereIn('mer_id', array_values(array_unique($merIds)))->column('mer_name', 'mer_id')
            : [];
        $orderSns = $orderIds
            ? Db::name('store_order')->whereIn('order_id', array_values(array_unique($orderIds)))->column('order_sn', 'order_id')
            : [];
        $setIds = array_values(array_unique(array_filter($setIds)));
        $setNames = $setIds
            ? Db::name(ProfitRuleSetRepository::SET_TABLE)->whereIn('set_id', $setIds)->column('set_name', 'set_id')
            : [];
        $itemsMap = [];
        if ($profitIds) {
            $itemRows = Db::name('meishida_profit_snapshot_item')
                ->whereIn('profit_id', array_values(array_unique($profitIds)))
                ->where('status', 1)
                ->field('profit_id,segment,subject_type,subject_id,role_key,role_name,amount,is_capped')
                ->order('item_id asc')->select()->toArray();
            foreach ($itemRows as $item) {
                $itemsMap[(int)$item['profit_id']][] = [
                    'segment' => (string)$item['segment'],
                    'role_key' => (string)$item['role_key'],
                    'role_name' => (string)$item['role_name'],
                    'subject_type' => (string)$item['subject_type'],
                    'subject_id' => (string)$item['subject_id'],
                    'amount' => (float)$item['amount'],
                    'is_capped' => (int)$item['is_capped'],
                ];
            }
        }
        foreach ($list as &$row) {
            $row['order_sn'] = (string)($orderSns[(int)$row['order_id']] ?? '');
            $row['mer_name'] = (string)($merNames[(int)$row['mer_id']] ?? '');
            $row['rule_set_name'] = (string)($setNames[(int)$row['rule_set_id']] ?? '');
            $segment = json_decode((string)($row['segment_json'] ?? ''), true);
            $row['segment_detail'] = is_array($segment) ? $segment : [];
            $items = $itemsMap[(int)$row['id']] ?? [];
            $row['channel_items'] = array_values(array_filter($items, function ($item) {
                return $item['segment'] === 'channel';
            }));
            $row['item_count'] = count($items);
        }
        unset($row);
    }

    // ==================================================================
    // 业务监控（P1 T10，只读）：分润 v2 健康摘要
    // 约束：仅 SELECT + 读 runtime 对账状态文件（last-recon.json）；无任何写库路径
    // 开关关闭时也返回 enabled=false（监控可用于上线前观测），不报错、不写库
    // ==================================================================

    /** GET /sys/meishida/profit-v2/health：今日快照数 / 计算失败数 / G≤0 单数 / 冲正数 / 最近对账时间与结果 */
    public function health()
    {
        try {
            /** @var ProfitReconRepository $reconRepo */
            $reconRepo = app()->make(ProfitReconRepository::class);
            return app('json')->success($reconRepo->health());
        } catch (\Throwable $e) {
            // 表未就绪/组件未部署：降级返回最小信息，不 500、不写库
            return app('json')->success([
                'enabled' => false,
                'env' => 'unknown',
                'date' => date('Y-m-d'),
                'tables_ready' => false,
                'readonly' => true,
                'degraded' => true,
                'message' => '分润对账组件未就绪：' . ($e->getMessage() ?: 'ProfitReconRepository 不可用'),
                'generated_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    // ==================================================================
    // 渠道组织树（T3；页面在 T8）
    // ==================================================================

    public function channelTree()
    {
        $this->repo->assertEnabled();
        return app('json')->success($this->channelRepo()->listAll([
            'role_key' => (string)$this->request->param('role_key', ''),
            'mer_id' => $this->request->param('mer_id', ''),
            'status' => $this->request->param('status', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
        ]));
    }

    public function saveChannel()
    {
        $this->repo->assertEnabled();
        $data = $this->request->params([
            'role_key', 'subject_type', 'subject_id', 'mer_id', 'region_code', 'region_level',
            'region_name', 'subject_ratio_cap', 'effective_from', 'effective_to',
            'parent_subject_type', 'parent_subject_id', 'source', 'remark', 'reason',
        ]);
        list($operatorId, $operatorName) = $this->operator();
        return app('json')->success($this->channelRepo()->save($data, $operatorId, $operatorName));
    }

    public function disableChannel()
    {
        $this->repo->assertEnabled();
        $id = (int)$this->request->param('id', 0);
        if ($id <= 0) return app('json')->fail('缺少 id');
        list($operatorId, $operatorName) = $this->operator();
        return app('json')->success($this->channelRepo()->disable(
            $id, $operatorId, $operatorName, (string)$this->request->param('reason', '')
        ));
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function channelRepo(): ChannelTreeRepository
    {
        return app()->make(ChannelTreeRepository::class);
    }

    private function identity(): array
    {
        /** @var ProfitRuleRepository $ruleRepo */
        $ruleRepo = app()->make(ProfitRuleRepository::class);
        return $ruleRepo->callerIdentity('admin');
    }

    /** @return array{0:int,1:string} */
    private function operator(): array
    {
        $admin = $this->request->adminInfo();
        return [(int)$this->request->adminId(), (string)($admin->account ?? '')];
    }
}
