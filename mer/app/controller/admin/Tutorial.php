<?php
// 每食达教程站 · 平台后台只读接口：GET /sys/tutorial/me
// 作用：网关登录成功后，用当前 admin token 换取「本人身份 + 角色 rules（含 is_menu=0 节点）」→ 计算可见手册/章节组。
// 安全：只返回本人信息与规则 ID；不写库、不返回口令/token；不要求业务节点（_auth=false），登录即可调用。

namespace app\controller\admin;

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
            // adminRule 对超管/特殊账号可能不可用；下面按 level=0 兜底（网关对 level=0 直接全开）
        }
        $rules = array_values(array_unique($rules));

        // 超管兜底：部分环境下 adminInfo 不带 level；role=1 且非代理视为超管（level=0）
        $level = $arr['level'] ?? null;
        if ($level === null || $level === '') {
            $rolesStr = is_array($arr['roles'] ?? null) ? implode(',', $arr['roles']) : (string)($arr['roles'] ?? '');
            $roleArr = array_map('trim', explode(',', $rolesStr));
            $isAgent = (int)($arr['is_agent'] ?? 0);
            $level = ($isAgent === 0 && in_array('1', $roleArr, true)) ? 0 : 1;
        }

        return app('json')->success([
            'admin_id' => (int)($arr['admin_id'] ?? 0),
            'account' => (string)($arr['account'] ?? ''),
            'real_name' => (string)($arr['real_name'] ?? ''),
            'roles' => $arr['roles'] ?? '',
            'level' => (int)$level,
            'rules' => $rules,
            'menu_ids' => $rules,
        ]);
    }
}
