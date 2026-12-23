<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 微信扫码登录 —— 小程序侧确认接口（后端）
// +----------------------------------------------------------------------
// | PC 端 /mer/login 出一次性二维码（scene=v59qr:<key>）；
// | 商户用「已经登录过小程序的那台手机」扫码 → 小程序调本文件两个接口：
// |   1) GET  /api/meishida/merchant-qr/shops?key=xxx   看候选店（确认页要显示店名，防钓鱼）
// |   2) POST /api/meishida/merchant-qr/confirm         {"key":"xxx","mer_id":N} 确认登录
// | 之后 PC 轮询 /mer/login/qr/poll 拿到 token。
// |
// | 身份来源：小程序登录态换来的 join token（x-join-token）。**不信任前端传 uid**。
// | 前端改动属另一条线（小程序构建包不在本包范围）；本包只提供后端契约。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\MerchantIdentityService;
use think\App;
use think\exception\ValidateException;

class MerchantQrController extends JoinAccountController
{
    /** @var MerchantIdentityService */
    protected $identity;

    public function __construct(App $app, MerchantIdentityService $identity)
    {
        parent::__construct($app);
        $this->identity = $identity;
    }

    /**
     * 候选店列表（确认页展示：店名 + 角色；多店时让商户在手机上选店后再确认）
     */
    public function shops()
    {
        $auth = $this->resolveToken();                 // 无效/过期会抛 ValidateException
        $uid  = (int)($auth['uid'] ?? 0);
        $key  = trim((string)$this->request->param('key', ''));

        $list = $this->identity->shopsOfUid($uid);
        if (!$list) {
            return app('json')->fail('这个微信号还不是品牌，请先用同一身份完成入驻', ['code' => 'NOT_MERCHANT']);
        }
        return app('json')->success('ok', [
            'key'   => $key,
            'shops' => $list,
        ]);
    }

    /**
     * 确认登录（确认前必须由小程序界面把店名展示给用户）
     */
    public function confirm()
    {
        $auth = $this->resolveToken();
        $uid  = (int)($auth['uid'] ?? 0);
        if ($uid <= 0) {
            throw new ValidateException('请先在小程序登录');
        }
        $key   = trim((string)$this->request->param('key', ''));
        $merId = (int)$this->request->param('mer_id', 0);
        if ($key === '') {
            throw new ValidateException('缺少扫码参数，请重新扫码');
        }

        $res = $this->identity->confirmQr($key, $uid, $merId);
        if (!empty($res['need_select'])) {
            // 多店：让小程序弹选择，选完再调一次 confirm
            return app('json')->success('请选择要登录的店铺', [
                'need_select' => true,
                'shops'       => $res['shops'] ?? [],
                'key'         => $key,
            ]);
        }

        return app('json')->success('已确认，请在电脑上继续', [
            'need_select' => false,
            'key'         => $key,
            'mer_id'      => (int)($res['mer_id'] ?? 0),
            'mer_name'    => (string)($res['mer_name'] ?? ''),
        ]);
    }
}
