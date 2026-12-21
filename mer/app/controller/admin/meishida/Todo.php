<?php
// +----------------------------------------------------------------------
// | 每食达：平台「待办中心」只读接口（1.0.269 · 待办 Lite）
// | 路由：GET /sys/meishida/todo/summary、GET /sys/meishida/todo/lst
// | 权限：AdminToken + AdminAuth（_form 节点：meishida/todo/summary、meishida/todo/lst；
// |       菜单 /meishida/todo 与节点由 install/msd_todo_lite_20261215.sql 种入）
// | 边界：仅只读 GET；无写接口、无已读/忽略（后置）、不写任何表；
// |       计数实时取自业务表（不复用消息表）；红点=待处理数量。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\TodoRepository;
use crmeb\basic\BaseController;
use think\App;

class Todo extends BaseController
{
    /** @var TodoRepository */
    protected $repository;

    public function __construct(App $app, TodoRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 待办汇总：5 类计数 + 明细 + 跳转 + 当前管理员对处理页的可达性（只读） */
    public function summary()
    {
        return app('json')->success($this->repository->summary($this->accessMap()));
    }

    /** 待办列表：type=all|join|product|after_sale|withdraw|rfq；等待最久优先；分页（只读） */
    public function lst()
    {
        $type = (string)$this->request->param('type', 'all');
        if ($this->repository->normalizeType($type) === null) {
            return app('json')->fail('待办类型不合法（可选 all / join / product / after_sale / withdraw / rfq）');
        }
        [$page, $limit] = $this->getPage();
        return app('json')->success(
            $this->repository->lst($type, (int)$page, (int)$limit, $this->accessMap())
        );
    }

    /**
     * 目标处理页可达性（按当前管理员对目标页列表节点的实时判权；超管 level=0 天然放行）。
     * 说明：只用于前端把「去处理」按钮降级为「无权限提示」，不是待办接口本身的鉴权；
     *       待办接口鉴权由 AdminAuthMiddleware + 本路由 _form 节点（待办节点）完成。
     *       商品审核已迁到 mer 后台「每食达→审核与风控→商品审核」；可访问性按节点 meishida/product/audit/lst 判定。
     */
    private function accessMap(): array
    {
        $admin = $this->request->adminInfo();
        $isSuper = (int)($admin['level'] ?? 1) === 0;
        $allowed = function (string $node) use ($isSuper): bool {
            if ($isSuper) return true;
            try {
                return (bool)$this->request->checkAuth($node, []);
            } catch (\Throwable $e) {
                return false;
            }
        };
        $map = [
            TodoRepository::TYPE_JOIN => [
                'can_access' => $allowed('meishida/beta-apply/lst'),
                'access_note' => '',
            ],
            TodoRepository::TYPE_PRODUCT => [
                'can_access' => $allowed('meishida/product/audit/lst'),
                'access_note' => '',
            ],
            TodoRepository::TYPE_AFTER_SALE => [
                'can_access' => $allowed('meishidaAfterSaleLst'),
                'access_note' => '',
            ],
            TodoRepository::TYPE_WITHDRAW => [
                'can_access' => $allowed('meishida/settlement/withdraw/lst'),
                'access_note' => '',
            ],
            TodoRepository::TYPE_RFQ => [
                'can_access' => $allowed('meishida/market-manage/rfq/lst'),
                'access_note' => '',
            ],
        ];
        foreach ($map as $t => &$v) {
            if (empty($v['can_access'])) {
                $v['access_note'] = '当前账号无该处理页权限，需在「设置 → 权限管理 → 角色权限」勾选对应菜单后重试';
            }
        }
        unset($v);
        return $map;
    }
}
