<?php
// +----------------------------------------------------------------------
// | 每食达二开：买家采购资质认证 API（P0-1 认证闭环买家侧）
// | 路由：/api/meishida/buyer/auth/{apply,mine}（UserTokenMiddleware 强制登录）
// | 说明：apply 提交认证申请；mine 返回认证状态/驳回原因/可提交性/客户类型选项
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\BuyerAuthRepository;
use app\common\repositories\meishida\MeishidaSampleRepository;
use crmeb\basic\BaseController;
use think\App;

class BuyerAuthController extends BaseController
{
    protected $repository;

    public function __construct(App $app, BuyerAuthRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 提交采购资质认证申请（W2-2 双图 + W3-1 旧客户端兼容）
     *  • 新客户端（请求体**带** shopfront_image 字段）：门头照 + 营业执照严格校验，缺一即 400；
     *  • 旧客户端（请求体**不含** shopfront_image 字段，如线上 1.0.281）：不再 400，
     *    正常落库并写 fail_code=MATERIAL_MISSING / fail_msg=待补充门头照（旧版小程序提交），
     *    平台审核端仍禁止通过（见 BuyerAuthRepository::adminAudit）。
     *  • 判定口径是「字段是否存在」，不是「值是否为空」：传了空串 / 伪协议仍照旧拒绝。
     */
    public function apply()
    {
        $shopfrontPresent = self::shopfrontFieldPresent($this->request);
        $data = $this->request->params([
            'shop_name', 'customer_type', 'shopfront_image', 'license_image', 'contact_name', 'contact_phone', 'region',
        ]);
        // 内部标记（由服务端判定，客户端无法伪造）：1=字段存在（新客户端，走严格校验） 0=字段缺失（旧客户端，放行+标记）
        $data['_shopfront_present'] = $shopfrontPresent ? 1 : 0;
        return app('json')->success('已提交，等待平台审核', $this->repository->submit($this->loginUid(), $data));
    }

    /**
     * 判定请求体是否「带了 shopfront_image 字段」——旧/新客户端分流的唯一依据。
     * TP6 的 param()/params() 对缺失字段返回 ''，无法区分「没传」与「传了空」；
     * 这里用 array_key_exists 对合并后的请求参数（JSON 体 / 表单体均已并入 param）做存在性判定。
     */
    public static function shopfrontFieldPresent(\think\Request $request): bool
    {
        return array_key_exists('shopfront_image', (array)$request->param());
    }

    /**
     * 我的认证状态
     * 阶段二（1.0.269）：附 sample 块（拿样开关/资格/额度/已用/剩余），认证页据此展示
     * 「认证后：专属档位价 + 按等级每月拿样额度」并按开关显示拿样入口；开关 0 时 enabled=false。
     */
    public function mine()
    {
        $uid = $this->loginUid();
        $data = $this->repository->mine($uid);
        try {
            $data['sample'] = app()->make(MeishidaSampleRepository::class)->quotaInfo($uid);
        } catch (\Throwable $e) {
            $data['sample'] = [
                'enabled' => false, 'eligible' => false,
                'level' => 0, 'level_name' => '',
                'level_quota' => 0, 'quota' => 0, 'bonus' => 0, 'member_bonus' => 0,
                'used' => 0, 'remaining' => 0, 'month' => date('Y-m'),
            ];
        }
        return app('json')->success($data);
    }

    /** 统一登录校验（userInfo 兼容数组/对象/缺失三种形态） */
    private function loginUid(): int
    {
        $user = null;
        try {
            $user = $this->request->userInfo();
        } catch (\Throwable $e) {
            $user = null;
        }
        $uid = (int)(is_array($user) ? ($user['uid'] ?? 0) : (is_object($user) ? ($user->uid ?? 0) : 0));
        if ($uid <= 0) throw new \think\exception\ValidateException('请先登录');
        return $uid;
    }
}
