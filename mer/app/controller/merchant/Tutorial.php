<?php
// 每食达教程站 · 商家后台只读接口：GET /mer/tutorial/me
// 作用：商户账号登录成功后，用商户 token 换取「本人身份 + 角色 rules」→ 网关映射 B 手册 + /merchant 章节。
// 安全：只返回本人信息与规则 ID；不写库、不返回口令/token；_auth=false（登录即可调用）。

namespace app\controller\merchant;

use crmeb\basic\BaseController;
use think\App;

class Tutorial extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function me()
    {
        $info = $this->request->adminInfo();
        $arr = is_object($info) && method_exists($info, 'toArray') ? $info->toArray() : (array)$info;

        $rules = [];
        try {
            $raw = $this->request->adminRule();
            if (is_array($raw)) {
                array_walk_recursive($raw, function ($v) use (&$rules) {
                    if (is_scalar($v) && (string)$v !== '') {
                        $rules[] = (string)$v;
                    }
                });
            }
        } catch (\Throwable $e) {
            // 商户主账号（level=0）无规则，按 level=0 兜底；网关对商户登录自动映射 B 手册
        }
        $rules = array_values(array_unique($rules));

        return app('json')->success([
            'merchant_admin_id' => (int)($arr['merchant_admin_id'] ?? ($arr['admin_id'] ?? 0)),
            'mer_id' => (int)($arr['mer_id'] ?? $this->request->merId()),
            'account' => (string)($arr['account'] ?? ''),
            'real_name' => (string)($arr['real_name'] ?? ''),
            'roles' => $arr['roles'] ?? '',
            'level' => (int)($arr['level'] ?? 1),
            'rules' => $rules,
            'menu_ids' => $rules,
        ]);
    }
}
