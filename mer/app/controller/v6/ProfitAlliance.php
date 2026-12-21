<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「分润 · 联盟管理」接口（S2）
// ----------------------------------------------------------------------
// 路由：route/v6-profit-alliance.fragment.php（独立 fragment，glob 升序先于 route/v6.php 载入）
// 权限码（复用现网 CATALOG，不新造）：
//   查看联盟/成员/比例   → profit.view
//   建/改/停用/成员/比例 → profit.rule.edit（红线码：仅超管，对应「商户改需平台审核」）
// 写接口统一走 V6WriteSupport::run（X-Idempotency-Key 幂等 + 审计账本）。
// ----------------------------------------------------------------------
// GET  profit/alliance/list            联盟列表（成员数/状态/汇总/当前比例）
// GET  profit/alliance/detail          联盟详情（成员明细，含已退出历史）
// GET  profit/alliance/candidates      候选商户（勾选入盟）
// GET  profit/alliance/rate            当前比例（公式/边界/回读/漂移）
// POST profit/alliance/create          建联盟（名称唯一）
// POST profit/alliance/update          改名/备注/圈主
// POST profit/alliance/status          停用/启用（不物理删除）
// POST profit/alliance/member/add      批量入盟（一商户一圈；force_move=1 强制换圈）
// POST profit/alliance/member/remove   平台移出成员
// POST profit/alliance/rate/save       保存绑定比例（平台 = 90 − 绑定；成交恒 10%）
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\repositories\meishida\ProfitLineException;
use app\common\services\meishida\ProfitAllianceService;
use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class ProfitAlliance extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/profit/alliance/list?keyword=&status=&page=&pageSize= */
    public function listAlliances()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        return $this->read('v6/profit/alliance/list', function () use ($page, $pageSize) {
            return $this->svc()->listAlliances([
                'keyword' => trim((string)$this->request->param('keyword', '')),
                'status' => $this->request->param('status', ''),
            ], $page, $pageSize);
        });
    }

    /** GET /v6/api/profit/alliance/detail?alliance_id= */
    public function detail()
    {
        return $this->read('v6/profit/alliance/detail', function () {
            return $this->svc()->detail((int)$this->request->param('alliance_id', 0));
        });
    }

    /** GET /v6/api/profit/alliance/candidates?keyword= */
    public function candidates()
    {
        return $this->read('v6/profit/alliance/candidates', function () {
            return $this->svc()->candidates(trim((string)$this->request->param('keyword', '')));
        });
    }

    /** GET /v6/api/profit/alliance/rate */
    public function rate()
    {
        return $this->read('v6/profit/alliance/rate', function () {
            return ['data' => $this->svc()->rate(), 'degraded' => $this->svc()->rate()['degraded']];
        });
    }

    /** POST /v6/api/profit/alliance/create {name, owner_mer_id?, remark?} */
    public function create()
    {
        $params = [
            'name' => trim((string)$this->request->param('name', '')),
            'owner_mer_id' => (int)$this->request->param('owner_mer_id', 0),
            'remark' => trim((string)$this->request->param('remark', '')),
        ];
        return $this->write('profit/alliance/create', 'profit.alliance.create', $params, function () use ($params) {
            return $this->svc()->create($params, $this->ctx());
        });
    }

    /** POST /v6/api/profit/alliance/update {alliance_id, name?, owner_mer_id?, remark?} */
    public function update()
    {
        $params = [
            'alliance_id' => (int)$this->request->param('alliance_id', 0),
            'name' => trim((string)$this->request->param('name', '')),
            'owner_mer_id' => $this->request->has('owner_mer_id') ? (int)$this->request->param('owner_mer_id', 0) : null,
            'remark' => trim((string)$this->request->param('remark', '')),
        ];
        if ($params['owner_mer_id'] === null) {
            unset($params['owner_mer_id']);
        }
        return $this->write('profit/alliance/update', 'profit.alliance.update', $params, function () use ($params) {
            $allianceId = (int)($params['alliance_id'] ?? 0);
            unset($params['alliance_id']);
            return $this->svc()->update($allianceId, $params, $this->ctx());
        });
    }

    /** POST /v6/api/profit/alliance/status {alliance_id, status:0|1} */
    public function status()
    {
        $params = [
            'alliance_id' => (int)$this->request->param('alliance_id', 0),
            'status' => (int)$this->request->param('status', 1),
        ];
        return $this->write('profit/alliance/status', 'profit.alliance.status', $params, function () use ($params) {
            return $this->svc()->setStatus((int)$params['alliance_id'], (int)$params['status'], $this->ctx());
        });
    }

    /** POST /v6/api/profit/alliance/member/add {alliance_id, mer_ids[], force_move?} */
    public function memberAdd()
    {
        $merIds = $this->request->param('mer_ids', []);
        if (is_string($merIds)) {
            $merIds = array_values(array_filter(array_map('intval', preg_split('/[,，\s]+/', $merIds) ?: [])));
        }
        $params = [
            'alliance_id' => (int)$this->request->param('alliance_id', 0),
            'mer_ids' => array_values(array_unique(array_map('intval', (array)$merIds))),
            'force_move' => (int)$this->request->param('force_move', 0),
        ];
        return $this->write('profit/alliance/member/add', 'profit.alliance.member.add', $params, function () use ($params) {
            $res = $this->svc()->addMembers($params, $this->ctx());
            return ['data' => $res['data'], 'degraded' => $res['degraded']];
        });
    }

    /** POST /v6/api/profit/alliance/member/remove {alliance_id, mer_id, reason?} */
    public function memberRemove()
    {
        $params = [
            'alliance_id' => (int)$this->request->param('alliance_id', 0),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        return $this->write('profit/alliance/member/remove', 'profit.alliance.member.remove', $params, function () use ($params) {
            $res = $this->svc()->removeMember($params, $this->ctx());
            return ['data' => $res['data'], 'degraded' => $res['degraded']];
        });
    }

    /** POST /v6/api/profit/alliance/rate/save {bind_rate, remark?} */
    public function rateSave()
    {
        $params = [
            'bind_rate' => $this->request->param('bind_rate', ''),
            'remark' => trim((string)$this->request->param('remark', '')),
        ];
        return $this->write('profit/alliance/rate/save', 'profit.alliance.rate.save', $params, function () use ($params) {
            return $this->svc()->saveRate($params['bind_rate'], $this->ctx(), (string)$params['remark']);
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** @return ProfitAllianceService */
    private function svc(): ProfitAllianceService
    {
        return app()->make(ProfitAllianceService::class);
    }

    private function ctx(): array
    {
        $admin = [];
        $adminId = 0;
        try {
            $admin = (array)$this->request->adminInfo();
            $adminId = (int)$this->request->adminId();
        } catch (\Throwable $e) {
            $admin = [];
            $adminId = 0;
        }
        return [
            'scope' => 'platform',
            'operator_id' => $adminId,
            'admin' => $admin,
            'is_super' => V6PlatformPermService::isSuper($admin),
            'mer_id' => 0,
            'ip' => (string)$this->request->ip(),
            'ua' => substr((string)$this->request->header('user-agent', ''), 0, 200),
        ];
    }

    /** 只读统一出参（Service 返回 ['data'=>..,'degraded'=>..]） */
    private function read(string $api, callable $fn)
    {
        try {
            $res = $fn();
        } catch (ProfitLineException $e) {
            $this->trace($api, $e->status, ['code' => $e->errorCode]);
            $data = (array)$e->data;
            if ($e->field !== '' && !isset($data['field'])) {
                $data['field'] = $e->field;
            }
            return V6Support::err($e->status, $e->errorCode, $e->getMessage(), $data ?: null);
        } catch (\Throwable $e) {
            try {
                Log::error('[v6profit.alliance] ' . $api . ' uncaught: ' . $e->getMessage()
                    . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            $this->trace($api, 500, ['code' => 'INTERNAL_ERROR']);
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试', ['api' => $api]);
        }
        $this->trace($api, 200, ['degraded' => $res['degraded'] ?? []]);
        return V6Support::ok($res['data'] ?? null, (array)($res['degraded'] ?? []));
    }

    /** 写统一通道：幂等 + 审计账本 + 统一信封 */
    private function write(string $api, string $action, array $params, callable $fn)
    {
        $ctx = $this->ctx();
        if ((int)$ctx['operator_id'] <= 0) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }
        $meta = [
            'operator_type' => 'platform_admin',
            'operator_id' => (int)$ctx['operator_id'],
            'mer_id' => 0,
        ];
        $res = V6WriteSupport::run($action, 'platform', $params, $meta, function () use ($fn) {
            try {
                $r = $fn();
            } catch (ProfitLineException $e) {
                throw new V6WriteException($e->status, $e->errorCode, $e->getMessage(), (array)$e->data);
            }
            return ['data' => $r['data'] ?? $r, 'degraded' => (array)($r['degraded'] ?? [])];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        $this->trace($api, (int)($res['http'] ?? 200), ['action' => $action, 'replayed' => !empty($res['replayed'])]);
        return json($body, (int)($res['http'] ?? 200));
    }

    private function trace(string $api, int $http, array $extra): void
    {
        try {
            $adminId = 0;
            try {
                $adminId = (int)$this->request->adminId();
            } catch (\Throwable $e) {
                $adminId = 0;
            }
            Log::info('[v6profit.alliance] ' . $api, array_merge([
                'http' => $http,
                'admin_id' => $adminId,
                'rule_version' => ProfitAllianceService::RULE_VERSION,
                'at' => date('Y-m-d H:i:s'),
            ], $extra));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
