<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------

use think\facade\Route;
//微信公众号回调
Route::any('wechat/serve', [app\controller\WechatNotice::class, 'serve']);

// B2b 门店助手支付/退款消息推送回调（必须注册在 notice 分组之前：
// 根分组规则按注册顺序匹配，否则会被 notice/pay/:type 动态规则截走）
// 来源：小程序【消息推送】（开发-开发管理-消息推送），非微信支付 v3 商户回调
Route::any('notice/pay/b2b', [app\controller\api\B2bNotice::class, 'notify']);

// 支付回调
Route::group('notice', function () {
    //微信支付回调:微信 服务商 收付通
    Route::any('pay/:type', [app\controller\api\Common::class, 'notify']);
    //支付宝支付回调
    Route::any('alipay', [app\controller\api\Common::class, 'alipayNotify'])->name('alipayNotify');
    //同城配送回调
    Route::any('callback', [app\controller\api\Common::class, 'deliveryNotify']);
});

// 微信退款结果回调
Route::any('pay/refund/:type', [app\controller\api\Common::class, 'refundNotify']);

// 微信分账结果回调
Route::any('pay/profitsharing/:type', [app\controller\api\Common::class, 'profitsharingNotify']);


Route::post('upload/video', [app\controller\admin\system\attachment\Attachment::class, 'uploadVideo']);
Route::get('excel/download/:id', [app\controller\merchant\store\order\Order::class, 'download']);

//企业付款到零钱回调
Route::any('notice/mchNotify/:type', [app\controller\api\Common::class, 'mchNotify'])->name('mchNotify');

Route::any('order_call_back', [app\controller\api\Common::class, 'callBackNotify'])->name('orderCallBack');
//城市列表
Route::get('system/city/lst', [app\controller\merchant\store\shipping\City::class, 'getlist']);
Route::get('v2/system/city/lst/:pid', [app\controller\merchant\store\shipping\City::class, 'lstV2']);
Route::get('v2/system/city', [app\controller\merchant\store\shipping\City::class, 'cityList']);

//热门搜索
Route::get('common/hot_keyword', [app\controller\api\Common::class, 'hotKeyword'])->append(['type' => 0]);
//社区热门搜索
Route::get('common/commuunity/hot_keyword', [app\controller\api\Common::class, 'hotKeyword'])->append(['type' => 1]);
//推荐页 banner
Route::get('common/hot_banner/:type', [app\controller\api\Common::class, 'hotBanner']);
//退款原因
Route::get('common/refund_message', [app\controller\api\Common::class, 'refundMessage']);
//充值赠送
Route::get('common/recharge_quota', [app\controller\api\Common::class, 'userRechargeQuota']);
//快递公司
Route::get('common/express', [app\controller\api\Common::class, 'express']);
//图片转 base64
Route::post('common/base64', [app\controller\api\Common::class, 'get_image_base64']);
//个人中心菜单
Route::get('common/menus', [app\controller\api\Common::class, 'menus']);
//首页数据
Route::get('common/home', [app\controller\api\Common::class, 'home']);
//经纬度转位置信息
Route::get('lbs/geocoder', [app\controller\api\Common::class, 'lbs_geocoder']);
//位置信息转经纬度
Route::get('lbs/address', [app\controller\api\Common::class, 'lbs_address']);
//获取支付宝支付链接
Route::get('common/pay_key/:key', [app\controller\api\Common::class, 'pay_key']);
//用户反馈类型
Route::get('common/feedback_type', [app\controller\api\user\FeedBackCategory::class, 'lst']);
//登录
Route::post('auth/login', [app\controller\api\Auth::class, 'login']);
//获取小程序登录是否需绑定手机号处理
Route::post('auth/mp_login_type', [app\controller\api\Auth::class, 'mpLoginType']);
//登录
Route::post('auth', [app\controller\api\Auth::class, 'authLogin']);
//短信登录
Route::post('auth/smslogin', [app\controller\api\Auth::class, 'smsLogin']);
//注册
Route::post('auth/register', [app\controller\api\Auth::class, 'register']);
//小程序手机号注册
Route::post('auth/mp_phone', [app\controller\api\Auth::class, 'mpPhone']);
//微信授权
Route::get('auth/wechat', [app\controller\api\Auth::class, 'auth']);
//小程序授权
Route::post('auth/mp', [app\controller\api\Auth::class, 'mpAuth']);
//app授权
Route::post('auth/app', [app\controller\api\Auth::class, 'appAuth']);
//apple授权
Route::post('auth/apple', [app\controller\api\Auth::class, 'appleAuth']);
//修改密码
Route::post('user/change_pwd', [app\controller\api\Auth::class, 'changePassword']);
//验证码
Route::post('auth/verify', [app\controller\api\Auth::class, 'verify']);
//微信配置
Route::get('wechat/config', [app\controller\api\Wechat::class, 'jsConfig']);
//图片验证码
Route::get('captcha', [app\controller\api\Auth::class, 'getCaptcha']);
//获取协议列表
Route::get('agreement_lst', [app\controller\admin\system\Cache::class, 'getKeyLst'])->append(['type' => 1]);
//获取协议内容
Route::get('agreement/:key', [app\controller\admin\system\Cache::class, 'getAgree']);

Route::get('copyright', [app\controller\api\Common::class, 'copyright']);

Route::get('script', [app\controller\api\Common::class, 'script']);
Route::get('appVersion', [app\controller\api\Common::class, 'appVersion']);
Route::get('micro', [app\controller\api\Common::class, 'micro']);
Route::get('version', [app\controller\admin\Common::class, 'version']);
Route::any('getVersion', [app\controller\api\Common::class, 'getVersion'])->name('getVersion');

Route::get('diy', [app\controller\api\Common::class, 'diy']);
//滑块验证码
Route::get('ajcaptcha', [app\controller\api\Auth::class, 'mobileAjcaptcha']);
Route::post('ajcheck', [app\controller\api\Auth::class, 'mobileAjcheck']);

Route::get('open_screen', [app\controller\api\Common::class, 'open_screen']);

//可以查看所有路由的接口 - 开发者使用
Route::get('route/list', [app\controller\api\Route::class, 'list']);
Route::any('store/test', [app\controller\api\Test::class, 'test']);

// 前端卡死诊断上报（匿名）
Route::post('meishida/diag/stall', [app\controller\api\meishida\Diag::class, 'stall']);
