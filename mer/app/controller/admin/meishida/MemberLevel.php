<?php
// +----------------------------------------------------------------------
// | 每食达二开：采购会员等级规则管理（方案 B · 后台配置）
// | 路由前缀：/sys/meishida/member-level
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MemberLevelRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class MemberLevel extends BaseController
{
    protected $repository;

    public function __construct(App $app, MemberLevelRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 等级规则列表（L1–L3，含停用） */
    public function lst()
    {
        return app('json')->success($this->repository->allRules());
    }

    /** 权益勾选目录（等级权益走 buyer 组） */
    public function catalog()
    {
        return app('json')->success(\app\common\repositories\meishida\MeishidaMemberRepository::benefitCatalog('buyer'));
    }

    public function save()
    {
        $params = $this->request->params(['id', 'level', 'name', 'status', 'sort']);
        $params['upgrade_condition'] = $this->request->param('upgrade_condition', []);
        $params['benefits'] = $this->request->param('benefits', []);
        $data = $this->repository->saveRule($params);
        $this->oplog('save', (int)$data['id'], '保存等级规则 ' . $data['level_code'], $params);
        return app('json')->success($data);
    }

    public function toggle()
    {
        $id = (int)$this->request->param('id', 0);
        $status = (int)$this->request->param('status', 0);
        $data = $this->repository->toggle($id, $status);
        $this->oplog('toggle', $id, $status === 1 ? '启用' : '停用', ['status' => $status]);
        return app('json')->success($data);
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'member_level',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
