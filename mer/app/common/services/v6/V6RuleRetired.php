<?php
// +----------------------------------------------------------------------
// | 每食达 · 旧规则写接口统一下线响应（分润两线 2026-12-27 · Task 8）
// ----------------------------------------------------------------------
// 背景：老板 2026-12-27 拍板分润两线（自然单 40/50/10、联盟内单 40/50/10 自店 60），
//   旧的「职人合作线 / 对外合作线 / 自然单 20/80 / 可改联盟比例」写接口一律停用。
// 用法：路由文件里把旧写路由的处理器换成闭包：
//   Route::post('profit/line/save', function () { return V6RuleRetired::resp('platform'); })
//       ->option(['_auth' => true, '_perm' => 'profit.rule.edit']);
//   鉴权 / 权限码仍由既有中间件先判（未登录 401、无权限 403）；通过后返回本响应。
// 返回：HTTP 410 Gone + {status:410, code:'RULE_RETIRED', message, data:null}
// 读接口不受影响（保留给历史只读页）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

class V6RuleRetired
{
    public const CODE = 'RULE_RETIRED';

    /** @param string $scope platform | merchant */
    public static function resp(string $scope = 'platform'): \think\Response
    {
        $api = $scope === 'merchant' ? '/m6/api/profit/assign/*' : '/v6/api/profit/assign/*';
        return json([
            'status' => 410,
            'code' => self::CODE,
            'message' => '该旧规则接口已下线，请使用分润设置（' . $api . '）',
            'data' => null,
        ], 410);
    }
}
