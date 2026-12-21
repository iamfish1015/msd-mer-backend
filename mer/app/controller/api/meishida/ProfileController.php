<?php
// +----------------------------------------------------------------------
// | 每食达二开：个人资料（D-734 头像/昵称）
// | 路由：POST /api/meishida/profile/{avatar,nickname}
// | 说明：原生 user_info 页调用 /api/user/avatar、/api/upload/image 在生产均为「接口不存在」，
// |       本控制器提供小程序端可用的头像/昵称保存；上传走已部署的 /api/upload/image/file
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class ProfileController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /**
     * 保存头像：只接受永久地址（/uploads/ 站内相对路径或 http(s) 永久 URL）
     * D-734+ 头像持久化：微信临时头像（http(s)://tmp|usr/、wxfile://）明确拒绝——
     * 这类地址会随微信清理失效，存进库就是必然裂图。
     */
    public function avatar()
    {
        $uid = (int)$this->request->uid();
        $avatar = trim((string)$this->request->param('avatar', ''));
        if ($avatar === '') {
            return app('json')->fail('参数错误');
        }
        if (!msd_is_permanent_avatar_url($avatar)) {
            return app('json')->fail('头像地址不合法（请重新上传后再保存）');
        }
        if (mb_strlen($avatar, 'UTF-8') > 255) {
            return app('json')->fail('头像地址过长');
        }
        Db::name('user')->where('uid', $uid)->update(['avatar' => $avatar]);

        return app('json')->success(['avatar' => $avatar]);
    }

    /** 保存昵称：1–20 字 */
    public function nickname()
    {
        $uid = (int)$this->request->uid();
        $nickname = trim((string)$this->request->param('nickname', ''));
        $len = mb_strlen($nickname, 'UTF-8');
        if ($len < 1 || $len > 20) {
            return app('json')->fail('昵称需 1–20 字');
        }
        Db::name('user')->where('uid', $uid)->update(['nickname' => $nickname]);

        return app('json')->success(['nickname' => $nickname]);
    }
}
