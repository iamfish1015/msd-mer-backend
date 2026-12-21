<?php
// +----------------------------------------------------------------------
// | 每食达 V5.1 · PC 商户端「我是谁 + 我有哪些权限」（P0）
// | 路由：GET /mer/me（MerchantToken + MerchantAuth）
// | 说明：PC 与小程序共用同一份权限码集合；PC 主账号（level=0）= 店主全权。
// |       level>0 子账号 P0 不启用（生产 35/35 全是 level=0），先 fail-closed 返回空码集。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\MerchantPermService;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class Me extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /mer/me */
    public function index()
    {
        /** @var MerchantPermService $svc */
        $svc = app()->make(MerchantPermService::class);

        $raw = $this->request->adminInfo();
        $a = is_array($raw) ? $raw : (is_object($raw) ? get_object_vars($raw) : []);
        $adminId = (int)$this->request->adminId();
        $level = array_key_exists('level', $a)
            ? (int)$a['level']
            : (int)(Db::name('merchant_admin')->where('merchant_admin_id', $adminId)->value('level') ?? 1);

        $merId = (int)$this->request->merId();
        $isOwner = $level === 0;
        $perms = $isOwner ? $svc->grantableCodes() : [];

        $merName = '';
        try {
            // eb_merchant 主键是 mer_id（不是 merchant_id）
            $merName = (string)(Db::name('merchant')->where('mer_id', $merId)->value('mer_name') ?? '');
        } catch (\Throwable $e) {
            $merName = '';
        }

        return app('json')->success([
            'uid' => 0,                       // PC 账号无小程序 uid（P2 用 staff_uid 打通）
            'admin_id' => $adminId,
            'mer_id' => $merId,
            'mer_name' => $merName,
            'account' => (string)($a['account'] ?? ''),
            'real_name' => (string)($a['real_name'] ?? ''),
            'role_key' => $isOwner ? 'owner' : 'viewer',
            'is_owner' => $isOwner,
            'perms' => $perms,
            'perms_all' => $perms,
            'caps' => $svc->capsMap($perms, $isOwner),
            'perm_version' => 1,
            'perm_mode' => $svc->mode(),
            'perm_enforce' => $svc->enforce() ? 1 : 0,
            'red_line' => MerchantPermService::RED_LINE_CODES,
        ]);
    }
}
