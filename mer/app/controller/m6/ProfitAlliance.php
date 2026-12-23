<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「我的联盟」接口（S2，只读 + 退盟）
// ----------------------------------------------------------------------
// 路由：route/m6-profit-alliance.fragment.php（glob 升序先于 route/m6.php 载入）
// 权限码（复用商户端 CATALOG）：profit.view（看分润/我的联盟）
// 隔离：mer_id 只取会话（$this->request->merId() 由 V6MerchantAuthMiddleware 注入），
//       前端传的 mer_id 一律忽略。
// 比例：商户端只读（老板口径：比例由平台设置）；退盟仅店主（is_owner=1）。
// ----------------------------------------------------------------------
// GET  profit/alliance          我的联盟（联盟名/成员/比例/只读说明）
// POST profit/alliance/leave    商户退盟（仅店主；写审计；不物理删除）
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\repositories\meishida\ProfitLineException;
use app\common\services\meishida\ProfitAllianceService;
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

    /** GET /m6/api/profit/alliance */
    public function mine()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return V6Support::err(403, 'MERCHANT_REQUIRED', '未绑定品牌');
        }
        try {
            $res = app()->make(ProfitAllianceService::class)->myAlliance($merId);
        } catch (ProfitLineException $e) {
            return V6Support::err($e->status, $e->errorCode, $e->getMessage(), (array)$e->data);
        } catch (\Throwable $e) {
            try {
                Log::error('[m6profit.alliance] mine uncaught: ' . $e->getMessage()
                    . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试');
        }
        $this->trace('m6/profit/alliance', 200, $merId, ['joined' => (int)($res['data']['joined'] ?? 0)]);
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []));
    }

    /** POST /m6/api/profit/alliance/leave {reason?} */
    public function leave()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return json(V6WriteSupport::errBody(403, 'MERCHANT_REQUIRED', '未绑定品牌'), 403);
        }
        $ctx = $this->ctx($merId);
        if (empty($ctx['is_owner'])) {
            return json(V6WriteSupport::errBody(403, 'OWNER_ONLY', '仅店主可操作退盟', ['field' => 'is_owner']), 403);
        }
        $params = [
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        $meta = [
            'operator_type' => 'merchant_admin',
            'operator_id' => (int)$ctx['operator_id'],
            'mer_id' => $merId,
        ];
        $res = V6WriteSupport::run('profit.alliance.member.leave', 'merchant', $params, $meta, function () use ($merId, $ctx) {
            try {
                $r = app()->make(ProfitAllianceService::class)->leave($merId, $ctx);
            } catch (ProfitLineException $e) {
                throw new V6WriteException($e->status, $e->errorCode, $e->getMessage(), (array)$e->data);
            }
            return ['data' => $r['data'], 'degraded' => (array)($r['degraded'] ?? [])];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        $this->trace('m6/profit/alliance/leave', (int)($res['http'] ?? 200), $merId, ['replayed' => !empty($res['replayed'])]);
        return json($body, (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function ctx(int $merId): array
    {
        $admin = [];
        $adminId = 0;
        $isOwner = false;
        try {
            $admin = (array)$this->request->adminInfo();
            $adminId = (int)$this->request->adminId();
            $ctx = (array)$this->request->v6Merchant();
            $isOwner = !empty($ctx['is_owner']);
        } catch (\Throwable $e) {
            $isOwner = false;
        }
        return [
            'scope' => 'merchant',
            'operator_id' => $adminId,
            'admin' => $admin,
            'is_owner' => $isOwner,
            'mer_id' => $merId,
            'ip' => (string)$this->request->ip(),
            'ua' => substr((string)$this->request->header('user-agent', ''), 0, 200),
        ];
    }

    private function trace(string $api, int $http, int $merId, array $extra): void
    {
        try {
            Log::info('[m6profit.alliance] ' . $api, array_merge([
                'http' => $http,
                'mer_id' => $merId,
                'at' => date('Y-m-d H:i:s'),
            ], $extra));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
