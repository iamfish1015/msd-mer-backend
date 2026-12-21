<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GET /v6/api/ai/balance · /v6/api/ai/balance/history · /v6/api/ai/usage
// +----------------------------------------------------------------------
// | 权限码：sys.config.view（路由声明；超管直通）。
// |   选择理由：本页是「平台运营看系统额度/成本」的只读视图，与既有「看系统配置（只读）」
// |   sys.config.view 语义最贴近；不新增码 = 不需要动角色码表 + 不需要给现有角色补授权，
// |   降到最小变更面。若后续要独立授权，见 09-待老板确认.md 的 ai.balance.view 升级路径。
// | 返回：V6Support::ok() 信封（status/code/message/data/server_time/timezone/degraded）
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\meishida\Ai\AiBalanceService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class AiBalance extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/ai/balance —— 余额摘要 + 今日消耗 + 阈值 */
    public function index()
    {
        try {
            /** @var AiBalanceService $svc */
            $svc = app()->make(AiBalanceService::class);
            $data = $svc->summary();
            return V6Support::ok($data, (array)($data['degraded'] ?? []));
        } catch (\Throwable $e) {
            // 不把异常细节抛给前端；降级声明 + 明确错误
            return V6Support::err(500, 'AI_BALANCE_UNAVAILABLE', '余额数据暂时读不到，请稍后重试；若持续出现请检查余额检查任务是否在跑');
        }
    }

    /** GET /v6/api/ai/balance/history?limit=20 —— 最近 N 次检查记录（默认 20，最大 100） */
    public function history()
    {
        try {
            $limit = (int)$this->request->param('limit', 20);
            /** @var AiBalanceService $svc */
            $svc = app()->make(AiBalanceService::class);
            $list = $svc->history($limit);
            $degraded = $list === [] ? ['ai_balance.history_empty'] : [];
            return V6Support::ok([
                'list' => $list,
                'total' => count($list),
                'limit' => max(1, min(100, $limit)),
                'thresholds' => $svc->thresholds(),
            ], $degraded);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'AI_BALANCE_HISTORY_UNAVAILABLE', '检查记录暂时读不到，请稍后重试');
        }
    }

    /** GET /v6/api/ai/usage?range=today|7d —— 按场景（审核建议/填价/文案/客服/其它）聚合 */
    public function usage()
    {
        $range = (string)$this->request->param('range', 'today');
        if (!in_array($range, ['today', '7d'], true)) {
            return V6Support::err(400, 'BAD_RANGE', 'range 只能是 today 或 7d');
        }
        try {
            /** @var AiBalanceService $svc */
            $svc = app()->make(AiBalanceService::class);
            $data = $svc->usage($range);
            return V6Support::ok($data, (array)($data['degraded'] ?? []));
        } catch (\Throwable $e) {
            return V6Support::err(500, 'AI_USAGE_UNAVAILABLE', 'AI 消耗统计暂时读不到，请稍后重试');
        }
    }
}
