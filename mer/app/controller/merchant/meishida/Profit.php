<?php
// +----------------------------------------------------------------------
// | 每食达 阶段2：商户后台分润（规则/成本模块/利润流水）
// | 路由前缀：/merchant/meishida/profit/*
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\CostTemplateRepository;
use app\common\repositories\meishida\ProfitBatchRepository;
use app\common\repositories\meishida\ProfitCalcRepository;
use app\common\repositories\meishida\ProfitRuleRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class Profit extends BaseController
{
    protected $ruleRepo;
    protected $calcRepo;
    protected $batchRepo;
    protected $costTplRepo;

    public function __construct(App $app, ProfitRuleRepository $ruleRepo, ProfitCalcRepository $calcRepo, ProfitBatchRepository $batchRepo, CostTemplateRepository $costTplRepo)
    {
        parent::__construct($app);
        $this->ruleRepo = $ruleRepo;
        $this->calcRepo = $calcRepo;
        $this->batchRepo = $batchRepo;
        $this->costTplRepo = $costTplRepo;
    }

    /** 规则列表（本商户 + 全局只读） */
    public function rules()
    {
        $merId = (int)$this->request->merId();
        $where = ['mer_id' => $merId];
        $productId = $this->request->param('product_id', null);
        if ($productId !== null && $productId !== '') $where['product_id'] = (int)$productId;
        $sku = $this->request->param('sku_unique', null);
        if ($sku !== null && $sku !== '') $where['sku_unique'] = (string)$sku;
        return app('json')->success($this->ruleRepo->lst(
            $where,
            (int)$this->request->param('page', 1),
            (int)$this->request->param('limit', 20)
        ));
    }

    /** 解析某商品/SKU 的生效规则与成本 */
    public function resolve()
    {
        $merId = (int)$this->request->merId();
        $productId = (int)$this->request->param('product_id', 0);
        $sku = (string)$this->request->param('sku_unique', '');
        return app('json')->success([
            'rule' => $this->ruleRepo->resolve($merId, $productId, $sku),
            'cost' => $this->costTplRepo->resolve($merId, $productId, $sku, 1),
        ]);
    }

    /** 商品/SKU 方案列表：读取生效规则、成本、模板绑定 */
    public function skus()
    {
        $merId = (int)$this->request->merId();
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = max(1, min(100, (int)$this->request->param('limit', 20)));
        $keyword = trim((string)$this->request->param('keyword', ''));
        $onlySet = (int)$this->request->param('only_set', 0) === 1;
        $productId = (int)$this->request->param('product_id', 0);

        $q = Db::name('store_product')->alias('p')->where('p.is_del', 0)->where('p.mer_id', $merId);
        if ($keyword !== '') $q->whereLike('p.store_name', '%' . $keyword . '%');
        if ($productId > 0) $q->where('p.product_id', $productId);
        $count = (int)(clone $q)->count();
        $products = $q->field('p.product_id,p.store_name,p.image,p.price,p.cost,p.spec_type')
            ->order('p.product_id desc')->page($page, $limit)->select()->toArray();

        $bindingRows = $this->costTplRepo->bindings($merId)['list'];
        $bindingMap = [];
        foreach ($bindingRows as $b) {
            $bindingMap[(int)$b['product_id'] . '|' . (string)$b['sku_unique']] = $b;
        }

        $list = [];
        foreach ($products as $p) {
            $pid = (int)$p['product_id'];
            $attrs = Db::name('store_product_attr_value')->where('product_id', $pid)
                ->field('unique,sku,price,cost,stock')->order('value_id asc')->select()->toArray();
            if (!$attrs) {
                $attrs = [['unique' => '', 'sku' => '', 'price' => $p['price'], 'cost' => $p['cost'], 'stock' => 0]];
            }
            foreach ($attrs as $a) {
                $sku = (string)$a['unique'];
                $rule = $this->ruleRepo->resolve($merId, $pid, $sku);
                $cost = $this->costTplRepo->resolve($merId, $pid, $sku, 1);
                $binding = $bindingMap[$pid . '|' . $sku] ?? ($bindingMap[$pid . '|'] ?? ($bindingMap['0|'] ?? null));
                $set = !in_array($rule['source'], ['merchant', 'platform', 'default'], true)
                    || (int)$rule['cost_template_id'] > 0
                    || $binding !== null;
                if ($onlySet && !$set) continue;
                $list[] = [
                    'product_id' => $pid,
                    'store_name' => (string)$p['store_name'],
                    'image' => (string)$p['image'],
                    'sku_unique' => $sku,
                    'sku_name' => (string)($a['sku'] ?: ($sku !== '' ? $sku : '默认')),
                    'price' => (float)($a['price'] ?: $p['price']),
                    'cost' => (float)($a['cost'] ?: $p['cost']),
                    'rule_id' => (int)$rule['rule_id'],
                    'rule_name' => (string)$rule['rule_name'],
                    'rule_source' => (string)$rule['source'],
                    'cost_template_id' => (int)$rule['cost_template_id'],
                    'cost_source' => (string)$cost['source'],
                    'cost_items' => $cost['items'],
                    'cost_amount' => (float)$cost['amount'],
                    'binding_template_id' => $binding ? (int)$binding['template_id'] : 0,
                    'binding_template_name' => $binding ? (string)$binding['template_name'] : '',
                    'is_set' => $set,
                ];
            }
        }
        return app('json')->success(['count' => $count, 'list' => $list]);
    }

    /** 保存规则（本商户级/商品级/SKU 级） */
    public function saveRule()
    {
        $data = $this->request->params(['rule_name', 'items', 'effective_from', 'effective_to', 'remark']);
        $data['mer_id'] = (int)$this->request->merId();
        $data['product_id'] = (int)$this->request->param('product_id', 0);
        $data['sku_unique'] = (string)$this->request->param('sku_unique', '');
        $data['cost_template_id'] = (int)$this->request->param('cost_template_id', 0);
        if (is_string($data['items'])) $data['items'] = json_decode($data['items'], true) ?: [];
        // 动态区间引擎：客户端回写比例 + 服务端可选归一（normalize=1 时以服务端结果为准）
        $data['normalize'] = (int)$this->request->param('normalize', 0) === 1;
        $data['target_total'] = (int)$this->request->param('target_total', 0);
        $data['edited_role'] = (string)$this->request->param('edited_role', '');
        $data['range_mode'] = (string)$this->request->param('range_mode', 'platform');
        // 权限层级（L3 商户管理员）：仅本店范围；分销员 30%–60%（平台授权）；>90% 转平台审核
        $identity = $this->ruleRepo->callerIdentity('merchant');
        return app('json')->success($this->ruleRepo->save($data, (int)$this->request->adminId(), $identity));
    }

    /** 分润比例区间/上限配置（商户后台设置页读取；按 L3 商户身份返回可编辑角色/平台授权区间） */
    public function ruleLimits()
    {
        return app('json')->success($this->ruleRepo->limitConfig($this->ruleRepo->callerIdentity('merchant')));
    }

    public function disableRule($ruleId)
    {
        return app('json')->success($this->ruleRepo->disable((int)$ruleId));
    }

    /** 成本模板列表（平台 + 本店） */
    public function templates()
    {
        return app('json')->success($this->costTplRepo->lst((int)$this->request->merId()));
    }

    /** 保存成本模板 */
    public function saveTemplate()
    {
        $data = $this->request->params(['template_id', 'name', 'items']);
        if (is_string($data['items'] ?? null)) $data['items'] = json_decode($data['items'], true) ?: [];
        return app('json')->success($this->costTplRepo->save(
            $data, (int)$this->request->merId(), (int)$this->request->adminId()
        ));
    }

    public function removeTemplate($templateId)
    {
        return app('json')->success($this->costTplRepo->remove((int)$templateId, (int)$this->request->merId()));
    }

    /** 批量套用成本模板 */
    public function bindTemplate()
    {
        $templateId = (int)$this->request->param('template_id', 0);
        $targets = $this->request->param('targets', []);
        if (is_string($targets)) $targets = json_decode($targets, true) ?: [];
        if ((string)$this->request->param('scope', '') === 'merchant') {
            $targets = [['product_id' => 0, 'sku_unique' => '']];
        }
        return app('json')->success($this->costTplRepo->bind((int)$this->request->merId(), $templateId, $targets));
    }

    /** 解绑成本模板（恢复继承） */
    public function unbindTemplate()
    {
        $targets = $this->request->param('targets', []);
        if (is_string($targets)) $targets = json_decode($targets, true) ?: [];
        return app('json')->success($this->costTplRepo->unbind((int)$this->request->merId(), $targets));
    }

    /** 成本模板绑定列表 */
    public function bindings()
    {
        return app('json')->success($this->costTplRepo->bindings((int)$this->request->merId()));
    }

    /** 成本模块列表 */
    public function costModules()
    {
        $merId = (int)$this->request->merId();
        $productId = (int)$this->request->param('product_id', 0);
        $sku = (string)$this->request->param('sku_unique', '');
        $query = Db::name('meishida_cost_module')->where('is_del', 0)->where('mer_id', $merId);
        if ($productId > 0) $query->where('product_id', $productId);
        if ($sku !== '') $query->where('sku_unique', $sku);
        return app('json')->success($query->order('cost_id desc')->select()->toArray());
    }

    /** 保存成本模块 */
    public function saveCostModule()
    {
        $data = $this->request->params(['product_id', 'sku_unique', 'type', 'name', 'amount', 'status', 'calc_unit']);
        $merId = (int)$this->request->merId();
        $type = (string)($data['type'] ?? 'other');
        if (!in_array($type, ['delivery', 'packing', 'other'], true)) {
            return app('json')->fail('成本类型无效');
        }
        $amount = (float)($data['amount'] ?? 0);
        if ($amount < 0) return app('json')->fail('金额不能为负');
        $now = date('Y-m-d H:i:s');
        $costId = (int)($this->request->param('cost_id', 0));
        $productId = (int)($data['product_id'] ?? 0);
        $sku = (string)($data['sku_unique'] ?? '');
        $calcUnit = (string)($data['calc_unit'] ?? '');
        if ($calcUnit === '' && $costId > 0) {
            $calcUnit = (string)Db::name('meishida_cost_module')->where('cost_id', $costId)->value('calc_unit');
        }
        if (!in_array($calcUnit, ['item', 'order'], true)) $calcUnit = 'item';
        // 商品/SKU 级只支持按件；按单仅用于全店默认成本项
        if ($productId > 0 || $sku !== '') $calcUnit = 'item';
        $row = [
            'mer_id' => $merId,
            'product_id' => $productId,
            'sku_unique' => $sku,
            'type' => $type,
            'name' => (string)($data['name'] ?? ''),
            'amount' => $amount,
            'calc_unit' => $calcUnit,
            'status' => (int)($data['status'] ?? 1),
            'update_time' => $now,
        ];
        if ($costId > 0) {
            Db::name('meishida_cost_module')->where('cost_id', $costId)->where('mer_id', $merId)->update($row);
        } else {
            $row['create_time'] = $now;
            $costId = (int)Db::name('meishida_cost_module')->insertGetId($row);
        }
        return app('json')->success(['cost_id' => $costId]);
    }

    public function deleteCostModule($costId)
    {
        $merId = (int)$this->request->merId();
        Db::name('meishida_cost_module')->where('cost_id', (int)$costId)->where('mer_id', $merId)
            ->update(['is_del' => 1, 'update_time' => date('Y-m-d H:i:s')]);
        return app('json')->success([]);
    }

    /** 利润流水（逐笔） */
    public function orders()
    {
        return app('json')->success($this->calcRepo->listByMer(
            (int)$this->request->merId(),
            (int)$this->request->param('page', 1),
            (int)$this->request->param('limit', 20),
            (string)$this->request->param('month', '')
        ));
    }

    /** 利润汇总 */
    public function summary()
    {
        return app('json')->success($this->calcRepo->summary(
            (int)$this->request->merId(),
            (string)$this->request->param('month', '')
        ));
    }

    /** 结算单列表（本店） */
    public function batches()
    {
        return app('json')->success($this->batchRepo->batches(
            (int)$this->request->merId(),
            (int)$this->request->param('page', 1),
            (int)$this->request->param('limit', 20),
            (string)$this->request->param('week_no', '')
        ));
    }

    /** 结算单详情（本店） */
    public function batchDetail($batchId)
    {
        $detail = $this->batchRepo->detail((int)$batchId, (int)$this->request->merId());
        if (!$detail) return app('json')->fail('结算单不存在');
        return app('json')->success($detail);
    }
}
