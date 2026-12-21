<?php
// +----------------------------------------------------------------------
// | 每食达：商家入驻引导页留资（2026-12-08）
// | 路由：POST /api/meishida/merchant-guide/lead
// | 说明：公开接口；姓名/手机号/微信号必填；同手机号 60 秒内限 1 次
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use crmeb\basic\BaseController;
use think\facade\Db;

class MerchantGuideController extends BaseController
{
    public function lead()
    {
        $data = $this->request->post();
        $name = trim((string)($data['name'] ?? ''));
        $phone = trim((string)($data['phone'] ?? ''));
        $wechat = trim((string)($data['wechat'] ?? ''));
        $company = trim((string)($data['company'] ?? ''));

        if ($name === '') {
            return app('json')->fail('请填写姓名');
        }
        if (!preg_match('/^1\d{10}$/', $phone)) {
            return app('json')->fail('请填写正确的手机号');
        }
        if ($wechat === '') {
            return app('json')->fail('请填写微信号');
        }
        $recent = Db::name('meishida_merchant_lead')
            ->where('phone', $phone)
            ->where('create_time', '>', time() - 60)
            ->find();
        if ($recent) {
            return app('json')->fail('请勿重复提交');
        }

        Db::name('meishida_merchant_lead')->insert([
            'uid' => 0,
            'name' => mb_substr($name, 0, 20),
            'company' => mb_substr($company, 0, 60),
            'phone' => $phone,
            'wechat' => mb_substr($wechat, 0, 60),
            'source' => 'miniapp_guide',
            'status' => 0,
            'create_time' => time(),
            'update_time' => time(),
        ]);

        return app('json')->success('提交成功，客服会尽快联系你');
    }
}

