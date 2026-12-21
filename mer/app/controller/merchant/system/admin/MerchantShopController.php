<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户 PC 后台 —— 一人多店「选店」
// +----------------------------------------------------------------------
// | 场景：同一个 uid 管 2 家店（老板开分店 / 店主兼别店员工）。
// | 登录时若命中多店，不发 token，只发「选店票」（5 分钟、一次性、带候选白名单）；
// | 前端选中后调本接口换正式 token。
// |
// | 越权防线：
// |   · 只认票里的 mer_ids 白名单，前端传别的 mer_id 一律 400（防串店）；
// |   · 换到 token 后立刻销毁票，重放无效；
// |   · 票里不存 token，只存 uid + 候选，泄露也换不到别的店。
// +----------------------------------------------------------------------

namespace app\controller\merchant\system\admin;

use app\common\services\meishida\MerchantIdentityService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class MerchantShopController extends BaseController
{
    /** @var MerchantIdentityService */
    protected $identity;

    public function __construct(App $app, MerchantIdentityService $identity)
    {
        parent::__construct($app);
        $this->identity = $identity;
    }

    /**
     * 用选店票列出候选店铺（可选：前端拿到票后先查一次，刷新页面也能重列）
     */
    public function shopList()
    {
        $ticket = trim((string)$this->request->param('ticket', ''));
        if ($ticket === '') {
            throw new ValidateException('缺少选店凭证');
        }
        // 只读票，不销毁（销毁发生在 select）
        $data = \think\facade\Cache::get(MerchantIdentityService::TICKET_PREFIX . $ticket);
        if (!is_array($data) || (int)($data['expire'] ?? 0) < time()) {
            throw new ValidateException('选店凭证已过期，请重新登录');
        }
        $shops = $this->identity->shopsOfUid((int)($data['uid'] ?? 0));
        return app('json')->success('ok', [
            'ticket' => $ticket,
            'shops'  => $shops,
            'expire' => MerchantIdentityService::TICKET_TTL,
        ]);
    }

    /**
     * 选定店铺 → 换 PC token
     */
    public function shopSelect()
    {
        $ticket = trim((string)$this->request->param('ticket', ''));
        $merId  = (int)$this->request->param('mer_id', 0);
        if ($ticket === '') {
            throw new ValidateException('缺少选店凭证，请重新登录');
        }
        if ($merId <= 0) {
            throw new ValidateException('请选择要进入的店铺');
        }

        $res = $this->identity->selectShopByTicket($ticket, $merId);
        if (empty($res['token'])) {
            return app('json')->fail('登录失败，请重试');
        }

        return app('json')->success('登录成功', [
            'token'      => (string)$res['token'],
            'exp'        => (int)($res['exp'] ?? 0),
            'uid'        => (int)($res['uid'] ?? 0),
            'via'        => (string)($res['via'] ?? ''),
            'admin'      => $res['admin'] ?? [],
            'merchant'   => $res['merchant'] ?? [],
        ]);
    }
}
