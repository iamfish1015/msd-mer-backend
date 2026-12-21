<?php
// +----------------------------------------------------------------------
// | 每食达 P5-2：采购大厅供应/大宗批发（小程序）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\MarketSupplyRepository as repository;

class MarketSupplyController extends BaseController
{
    protected $repository;

    public function __construct(App $app, repository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function loginUid(): int
    {
        $user = null;
        try {
            $user = $this->request->userInfo();
        } catch (\Throwable $e) {
            $user = null;
        }
        $uid = (int)(is_array($user) ? ($user['uid'] ?? 0) : (is_object($user) ? ($user->uid ?? 0) : 0));
        if ($uid <= 0) throw new \think\exception\ValidateException('请先登录');
        return $uid;
    }

    /** 供应商资料提交/更新 */
    public function supplierApply()
    {
        $uid = $this->loginUid();
        $data = $this->request->params(['supplier_type', 'company', 'contact_name', 'phone', 'origin', 'mer_id', 'cert_json']);
        return app('json')->success($this->repository->supplierApply($uid, $data));
    }

    /** 我的供应商资料 */
    public function supplierMine()
    {
        return app('json')->success(['supplier' => $this->repository->supplierMine($this->loginUid())]);
    }

    /** 发布供应 */
    public function create()
    {
        $uid = $this->loginUid();
        // P0 supply-publish（2026-12-19）：补齐分类 v3 四码白名单（cate_id / cate_code / cate_l1_code / cate_l2_code），
        // 兼容小程序历史上送的一级/二级简写 cate_l1 / cate_l2；breed_id 保留，旧调用零改动。
        $data = $this->request->params([
            'title', 'breed_id', 'cate_id', 'cate_code', 'cate_l1_code', 'cate_l2_code', 'cate_l1', 'cate_l2',
            'spec', 'supply_qty', 'unit', 'moq', 'base_price',
            'price_tiers', 'origin', 'ship_from', 'cold_chain', 'cert_json', 'invoice_type',
            'delivery_days', 'sample_flag', 'valid_until', 'contact_name', 'phone', 'images',
            'remark', 'is_framework'
        ]);
        return app('json')->success(['supply_id' => $this->repository->create($uid, $data)]);
    }

    /**
     * 供应大厅（P1-8 六维筛选）
     * 一次返回 list + options（筛选项/模式/覆盖率/类目树），打开筛选面板 0 请求。
     * 六维：价格区间 / 起批量 / 发货距离 / 温区 / 更新时间 / 商家认证；
     * 经纬度覆盖率 <70% 时后端自动降级 B（距离→发货地城市，加类目/可开票/年框）。
     */
    public function hall()
    {
        $this->loginUid();
        [$page, $limit] = $this->getPage();
        $where = $this->request->params([
            'keyword', 'category_id', 'variety_id', 'breed_id',
            // 旧维度
            'cold_chain', 'framework',
            // A 方案六维
            'price_on', 'price_off', 'moq_max', 'distance', 'latitude', 'longitude',
            'update_days', 'cert_min', 'sort',
            // B 方案降级维
            'invoice_type', 'ship_city',
        ]);
        return app('json')->success($this->repository->hall($where, (int)$page, (int)$limit));
    }

    /** 供应详情 */
    public function detail($id)
    {
        return app('json')->success($this->repository->detail((int)$id, $this->loginUid()));
    }

    /** 货源联系方式申请（留痕后下发完整号码；可重复调用，每次留痕） */
    public function contactApply()
    {
        $uid = $this->loginUid();
        $supplyId = (int)$this->request->param('supply_id', 0);
        if ($supplyId <= 0) return app('json')->fail('供应参数错误');
        return app('json')->success($this->repository->contactApply(
            $supplyId,
            $uid,
            (string)$this->request->ip(),
            (string)$this->request->header('user-agent', '')
        ));
    }

    /** 我的供应 */
    public function mine()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->mine($this->loginUid(), (int)$page, (int)$limit));
    }

    /** 下架 */
    public function off($id)
    {
        $this->repository->off((int)$id, $this->loginUid());
        return app('json')->success('已下架');
    }

    /** 年框申请 */
    public function frameworkCreate()
    {
        $uid = $this->loginUid();
        $data = $this->request->params(['supply_id', 'period_type', 'monthly_qty', 'price_mode', 'start_date', 'end_date', 'remark']);
        return app('json')->success(['framework_id' => $this->repository->frameworkCreate($uid, $data)]);
    }

    /** 我的年框 */
    public function frameworkMine()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->frameworkMine($this->loginUid(), (int)$page, (int)$limit));
    }
}
