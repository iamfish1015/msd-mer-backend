<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润规则试算（B2，1.0.269）· 平台后台控制器（只读）
// | 路由前缀：/sys/meishida/profit-sim/*（route/admin/meishidaProfitSim.php）
// | 鉴权：AdminTokenMiddleware + AdminAuthMiddleware（权限节点 msdProfitSimConfig / msdProfitSimRun）
// | 说明：
// |   - 独立开关 msd_ai_profit_rule_sim_enabled（默认 0）；不依赖 msd_profit_v2_enabled（V2 未启用也可只读预演，
// |     响应/页面显著提示「V2 未启用，仅规则集预演，不代表现行结算」）；
// |   - 金额全部由 MeishidaProfitV2CalcRepository::simulate() 同源计算；不写快照/不改规则/不落库；
// |   - AI 只解释、不参与分配；失败模板回退；日志复用 eb_meishida_ai_prod_log（task=profit_sim_rule）。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\ProfitRuleRepository;
use app\common\services\meishida\ProfitSimService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class ProfitSim extends BaseController
{
    /** GET /sys/meishida/profit-sim/simulate-config（开关/引擎状态/生效规则集/段比例/渠道角色比例；不调模型） */
    public function simConfig()
    {
        return app('json')->success(app()->make(ProfitSimService::class)->ruleConfig());
    }

    /** POST /sys/meishida/profit-sim/simulate（规则试算；只读；参数非法→envelope 400） */
    public function simulate()
    {
        $raw = $this->request->param();
        if (!is_array($raw)) $raw = [];
        try {
            $res = app()->make(ProfitSimService::class)->ruleSimulate(
                (int)$this->request->adminId(),
                $raw,
                $this->identity()
            );
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_profit_sim] rule simulate 异常：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return app('json')->fail('试算服务暂不可用，请稍后重试');
        }
        return app('json')->success($res);
    }

    private function identity(): array
    {
        try {
            /** @var ProfitRuleRepository $ruleRepo */
            $ruleRepo = app()->make(ProfitRuleRepository::class);
            $id = $ruleRepo->callerIdentity('admin');
            return is_array($id) ? $id : [];
        } catch (\Throwable $e) {
            return [];
        }
    }
}
