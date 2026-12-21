<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家客户 CRM 控制器（D-477 / 阶段 5 · E3+E4）
// | 鉴权：UserTokenMiddleware + 商家员工绑定（eb_meishida_merchant_staff）。
// | 隐私：只下发昵称/头像/客户类型/行为统计；不下发手机号/真实姓名/地址。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantCustomerRepository;
use app\common\repositories\meishida\MerchantExtRepository;
use app\common\repositories\meishida\LeadCampaignRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantCustomerController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantCustomerRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 客户列表：type=all|visitor|intent|old */
    public function lst()
    {
        $merId = $this->merchantId();
        $params = $this->request->params(['type', 'page', 'limit']);
        $result = $this->repository->lst($merId, $params);
        // P1-4：列表附加「已退订 / 最近一次群发」标记（三张新表缺失时静默降级为空）
        $uids = array_map(function ($row) {
            return (int)$row['uid'];
        }, $result['list'] ?? []);
        $extras = app()->make(LeadCampaignRepository::class)->customerExtras($merId, $uids);
        foreach ($result['list'] as &$row) {
            $uid = (int)$row['uid'];
            $row['opted_out'] = isset($extras['optout'][$uid]);
            $lastSend = (int)($extras['last_send'][$uid] ?? 0);
            $row['last_send_time'] = $lastSend > 0 ? date('Y-m-d H:i', $lastSend) : '';
        }
        unset($row);
        return app('json')->success($result);
    }

    /** 分层数量汇总 */
    public function summary()
    {
        return app('json')->success($this->repository->summary($this->merchantId()));
    }

    /** 客户详情 */
    public function detail($uid)
    {
        return app('json')->success($this->repository->detail($this->merchantId(), (int)$uid));
    }

    /** 跟进记录列表 */
    public function notes()
    {
        $uid = (int)$this->request->param('uid', 0);
        return app('json')->success($this->repository->notes($this->merchantId(), $uid));
    }

    /** 新增跟进记录 */
    public function addNote()
    {
        // D-784 写跟进需销售分组权限（管理员直通）
        // scope-batch（2026-12-20）：scoped 解析 + crm_write 强校验（不再猜店）
        app()->make(\app\common\repositories\meishida\MerchantProductRepository::class)
            ->scopedStaffRow($this->loginUid(), (int)$this->request->param('mer_id', 0), 'crm_write');
        $uid = (int)$this->request->param('uid', 0);
        $content = (string)$this->request->param('content', '');
        return app('json')->success(
            $this->repository->addNote($this->merchantId(), $uid, $this->loginUid(), $content)
        );
    }

    /** 当前登录用户绑定的商家ID */
    private function merchantId(): int
    {
        // scope-batch（2026-12-20）：不再用 staffOf() 取「第一条绑定」（多店会串店）；
        // 统一走 MerchantProductRepository::scopedStaffRow()（显式 mer_id > 唯一绑定 > 唯一店主店 > 400）
        $staff = app()->make(\app\common\repositories\meishida\MerchantProductRepository::class)
            ->scopedStaffRow($this->loginUid(), (int)$this->request->param('mer_id', 0), false);
        return (int)$staff['mer_id'];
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
}
