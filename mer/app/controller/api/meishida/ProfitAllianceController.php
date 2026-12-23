<?php
// +----------------------------------------------------------------------
// | 每食达 · 小程序商户端「联盟信息卡片」接口（S2，只读）
// ----------------------------------------------------------------------
// 路由：route/api/meishidaProfitAlliance.php  →  GET /api/meishida/profit/alliance
// 鉴权：与 ProfitController 同链（登录 uid → 商户身份链解析 mer_id，多店账号按 mer_id 参数 scoped）
// 用途：小程序「分润账单」页顶部的联盟信息卡片（联盟名 / 成员数 / 三方比例 / 是否在盟）
// 口径：比例只读；平台 = 90 − 绑定比例；成交商户恒 10%
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\services\meishida\ProfitAllianceService;
use crmeb\basic\BaseController;
use think\App;

class ProfitAllianceController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /api/meishida/profit/alliance */
    public function card()
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) {
            return app('json')->fail('请先登录');
        }
        $merId = $this->merId();
        if ($merId <= 0) {
            return app('json')->fail('未绑定品牌');
        }
        try {
            $res = app()->make(ProfitAllianceService::class)->myAlliance($merId);
        } catch (\Throwable $e) {
            return app('json')->fail('联盟信息暂不可用');
        }
        $data = (array)($res['data'] ?? []);
        $alliance = $data['alliance'] ?? null;
        $rate = (array)($data['rate'] ?? []);

        return app('json')->success([
            'mer_id' => $merId,
            'joined' => (int)($data['joined'] ?? 0),
            'alliance_name' => (string)($alliance['name'] ?? ''),
            'alliance_status' => (int)($alliance['status'] ?? 0),
            'member_count' => (int)($alliance['member_count'] ?? 0),
            'bind_rate' => (float)($rate['bind_rate'] ?? 0),
            'platform_rate' => (float)($rate['platform_rate'] ?? 0),
            'deal_rate' => (float)($rate['deal_rate'] ?? 0),
            'formula' => (string)($rate['formula'] ?? ''),
            'readonly' => true,
            'note' => (string)($data['note'] ?? ''),
            'degraded' => array_values((array)($res['degraded'] ?? [])),
        ]);
    }

    /** mer_id 解析：登录 uid → 商户身份链（scoped，多店账号不串店） */
    private function merId(): int
    {
        $uid = (int)$this->request->uid();
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow($uid, (int)$this->request->param('mer_id', 0), false);
        return (int)($staff['mer_id'] ?? 0);
    }
}
