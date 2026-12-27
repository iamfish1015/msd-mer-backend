<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「推广码发放」接口（分润两线 · 平台定向发码 / 停码；商户端只读）
// ----------------------------------------------------------------------
// 路由：route/v6-profit-shop-code.fragment.php（独立 fragment，glob 升序先于 route/v6.php 载入）
// 权限码（复用现网 CATALOG）：
//   读：profit.view
//   写：profit.rule.edit（红线码：仅超管）
// 写接口统一走 V6WriteSupport::run（X-Idempotency-Key 幂等 + 统一信封）。
// 码表：eb_meishida_invite_code（create_type='shop'）；审计：profit.shop_code.issue / stop。
// ----------------------------------------------------------------------
// GET  profit/shop-code/list?keyword=           每家非删除商户：{mer_id, mer_name, code, status, bound_count, pending_count}（+ status_text / last_code / update_time）
// POST profit/shop-code/issue  {mer_id}         发放 / 重新生成（无启用码→新建；有启用码→旧码停用+新码）
// POST profit/shop-code/stop   {mer_id}         停用（启用码置 status=0；无启用码 → 400 PARAM_INVALID）
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\repositories\meishida\ProfitShopBindRepository;
use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class ProfitShopCode extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/profit/shop-code/list?keyword= */
    public function lst()
    {
        $keyword = $this->request->param('keyword', '');
        if (!is_scalar($keyword)) {
            $keyword = '';
        }
        $keyword = trim((string)$keyword);
        return $this->read('v6/profit/shop-code/list', function () use ($keyword) {
            return $this->repo()->platformShopCodeList($keyword);
        });
    }

    /** POST /v6/api/profit/shop-code/issue {mer_id} */
    public function issue()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        if ($merId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少商户ID');
        }
        $params = ['mer_id' => $merId];
        return $this->write('v6/profit/shop-code/issue', 'profit/shop-code/issue', 'issue', $params, function (array $ctx) use ($merId) {
            return $this->repo()->issueShopCode($merId, (int)$ctx['operator_id']);
        });
    }

    /** POST /v6/api/profit/shop-code/stop {mer_id} */
    public function stop()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        if ($merId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少商户ID');
        }
        $params = ['mer_id' => $merId];
        return $this->write('v6/profit/shop-code/stop', 'profit/shop-code/stop', 'stop', $params, function (array $ctx) use ($merId) {
            return $this->repo()->stopShopCode($merId, (int)$ctx['operator_id']);
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function repo(): ProfitShopBindRepository
    {
        return app()->make(ProfitShopBindRepository::class);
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
        ];
    }

    /** 读接口统一收敛：ValidateException → 400；其余 → 500（不外泄堆栈） */
    private function read(string $api, callable $fn)
    {
        try {
            $data = $fn();
        } catch (ValidateException $e) {
            return V6Support::err(400, 'PARAM_INVALID', $e->getMessage());
        } catch (\Throwable $e) {
            try {
                Log::error('[v6profit.shopcode] ' . $api . ' uncaught: ' . $e->getMessage()
                    . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试');
        }
        $this->trace($api, 200, []);
        return V6Support::ok($data);
    }

    /** 写统一通道：幂等 + 统一信封；ValidateException → 400 PARAM_INVALID（消息即用户文案） */
    private function write(string $api, string $action, string $shortAction, array $params, callable $fn)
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
        $res = V6WriteSupport::run($action, 'platform', $params, $meta, function () use ($fn, $ctx) {
            try {
                $r = $fn($ctx);
            } catch (ValidateException $e) {
                throw new V6WriteException(400, 'PARAM_INVALID', $e->getMessage());
            }
            return ['data' => $r];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        $rowId = 0;
        if (isset($body['data']) && is_array($body['data'])) {
            $rowId = (int)($body['data']['code_id'] ?? ($body['data']['mer_id'] ?? 0));
        }
        $this->trace($api, (int)($res['http'] ?? 200), [
            'action' => $shortAction,
            'replayed' => !empty($res['replayed']),
            'row_id' => $rowId,
        ]);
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
            Log::info('[v6profit.shopcode] ' . $api, array_merge([
                'http' => $http,
                'admin_id' => $adminId,
                'at' => date('Y-m-d H:i:s'),
            ], $extra));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
