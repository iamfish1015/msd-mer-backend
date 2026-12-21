<?php
// +----------------------------------------------------------------------
// | 每食达 · 商户 PC（/mer）· 分润「对外合作线」
// |
// | 文件：app/controller/merchant/meishida/ProfitExternal.php
// | 路由：route/merchant/meishidaProfitExternal.php（route/merchant.php 自动挂 /mer/ 组）
// |
// | 说明：本控制器是老板施工单里 `/mer/meishida/profit-external/*` 那套路径的落点，
// |       与 M6 BFF（/m6/api/profit/external/*）共用同一个仓储（ProfitExternalRepository），
// |       两条入口的口径、校验、文案完全一致（不各写一套）。
// | 权限：主账号可写；员工只读（服务端强制）。
// | 接口：
// |   GET  /mer/meishida/profit-external/list        我的对外合作
// |   POST /mer/meishida/profit-external/create      发起合作
// |   POST /mer/meishida/profit-external/status      停用/启用
// |   GET  /mer/meishida/profit-external/candidates  搜外部职人
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\ProfitExternalConfig;
use app\common\repositories\meishida\ProfitExternalRepository;
use app\common\repositories\meishida\ProfitExternalRules;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class ProfitExternal extends BaseController
{
    /** @var ProfitExternalRepository */
    private $repo;

    public function __construct(App $app, ProfitExternalRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    private function merId(): int
    {
        return (int)$this->request->merId();
    }

    /** 主账号（level=0）才能改；员工只读 */
    private function isOwner(): bool
    {
        try {
            $lvl = (int)\think\facade\Db::name('merchant_admin')
                ->where('merchant_admin_id', (int)$this->request->adminId())
                ->value('level');
            return $lvl === 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function ok($data, array $degraded = []): \think\response\Json
    {
        return json(['status' => 200, 'code' => 'OK', 'message' => 'success', 'data' => $data, 'degraded' => $degraded]);
    }

    private function fail(string $message, int $http = 400, string $code = 'PARAM_INVALID'): \think\response\Json
    {
        return json(['status' => $http, 'code' => $code, 'message' => $message], $http);
    }

    /** GET /mer/meishida/profit-external/list */
    public function lst()
    {
        $page = max(1, (int)$this->request->param('page', 1));
        $pageSize = min(100, max(1, (int)$this->request->param('pageSize', 20)));
        $res = $this->repo->merchantList($this->merId(), [
            'page'     => $page,
            'pageSize' => $pageSize,
            'keyword'  => trim((string)$this->request->param('keyword', '')),
            'status'   => $this->request->param('status', ''),
        ]);
        $res['is_owner'] = $this->isOwner() ? 1 : 0;
        $res['line_type'] = ProfitExternalRules::LINE_EXTERNAL;
        $res['line_text'] = ProfitExternalRules::LINE_TEXT[ProfitExternalRules::LINE_EXTERNAL];
        $res['lines'] = ProfitExternalRules::twoLineTable();
        return $this->ok($res, (array)($res['degraded'] ?? []));
    }

    /** POST /mer/meishida/profit-external/create */
    public function create()
    {
        if (!$this->isOwner()) {
            return $this->fail('只有店主能发起对外合作（员工只能查看）', 403, 'FORBIDDEN');
        }
        try {
            $res = $this->repo->create($this->merId(), (int)$this->request->adminId(), [
                'staff_uid'     => (int)$this->request->param('staff_uid', 0),
                'staff_type'    => (int)$this->request->param('staff_type', 1),
                'bind_rate'     => $this->request->param('bind_rate', null),
                'platform_rate' => $this->request->param('platform_rate', null),
                'start_at'      => (string)$this->request->param('start_at', ''),
                'end_at'        => (string)$this->request->param('end_at', ''),
                'agreement_url' => (string)$this->request->param('agreement_url', ''),
                'remark'        => (string)$this->request->param('remark', ''),
            ]);
        } catch (ValidateException $e) {
            return $this->fail($e->getMessage());
        }
        return $this->ok($res);
    }

    /** POST /mer/meishida/profit-external/status */
    public function status()
    {
        if (!$this->isOwner()) {
            return $this->fail('只有店主能停用/启用对外合作（员工只能查看）', 403, 'FORBIDDEN');
        }
        $id = (int)$this->request->param('id', 0);
        if ($id <= 0) {
            return $this->fail('缺少 id');
        }
        try {
            $row = $this->repo->setStatus($this->merId(), $id, (int)$this->request->param('status', 0));
        } catch (ValidateException $e) {
            return $this->fail($e->getMessage());
        }
        return $this->ok(['row' => $row]);
    }

    /** GET /mer/meishida/profit-external/candidates */
    public function candidates()
    {
        $res = $this->repo->candidates(
            $this->merId(),
            trim((string)$this->request->param('keyword', '')),
            (int)$this->request->param('limit', 20)
        );
        $res['config'] = ProfitExternalConfig::payload();
        return $this->ok($res, (array)($res['degraded'] ?? []));
    }
}
