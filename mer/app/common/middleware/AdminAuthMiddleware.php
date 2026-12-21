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
// | 每食达二开（2026-12-15 权限安全 P0）：
// |  1) 平台非超管未登记权限节点的路由默认拒绝（fail-closed），不再默认放行；
// |  2) 权限管理接口（角色/账号/菜单/系统日志/隐藏菜单工具）仅平台超管(level=0)可调，非超管 HTTP 403；
// |  3) 登录态必需接口/自服务/原生遗留路由走 config/admin_auth_whitelist.php 显式白名单；
// |  4) 已有节点鉴权拒绝沿用 CRMEB 语义（HTTP 200 + 业务 status=400「没有权限访问」）。
// +----------------------------------------------------------------------


namespace app\common\middleware;

use app\common\repositories\system\auth\MenuRepository;
use app\common\repositories\system\auth\RoleRepository;
use app\Request;
use think\exception\HttpResponseException;
use think\exception\ValidateException;
use think\Response;

class AdminAuthMiddleware extends BaseMiddleware
{
    /**
     * 仅允许平台侧调用的后台账号/权限管理接口（路由名称）。
     *
     * 区域/商户代理后台的菜单是按 is_agent=1/2 从平台菜单镜像生成的，
     * 镜像树里同样存在 systemAdmin*、systemRole* 等**同名权限点**，
     * 且会被「区域默认权限」这类代理角色登记进 rules。
     * 但这些接口直接操作平台 eb_system_admin / eb_system_role（不做区域范围收敛），
     * 代理令牌一旦可调用，即可新增/改密/删除平台管理员、增删平台身份，形成越权提权链；
     * 因此按平台专属接口处理：代理即使“已登记”也一律拒绝。
     *
     * 注意：修改本人信息/密码的 systemAdminEdit / systemAdminEditPassword 不在名单内，
     * 代理仍需正常使用。
     */
    protected const PLATFORM_ONLY_ROUTES = [
        'systemAdminLst',
        'systemAdminStatus',
        'systemAdminCreate',
        'systemAdminUpdate',
        'systemAdminPassword',
        'systemAdminDelete',
        'systemAdminLog',
        'systemRoleGetList',
        'systemRoleCreate',
        'systemRoleUpdate',
        'systemRoleStatus',
        'systemRoleDelete',
        // 商圈后台身份管理（与平台身份同源，历史菜单节点可能残留）
        'systemOrganizationRoleGetList',
        'systemOrganizationRoleCreate',
        'systemOrganizationRoleUpdate',
        'systemOrganizationRoleStatus',
        'systemOrganizationRoleDelete',
        'systemOrganizationRoleOptions',
    ];

    public function before(Request $request)
    {
        $admin = $request->adminInfo();

        /** @var RoleRepository $role */
        $role = app()->make(RoleRepository::class);

        /** @var MenuRepository $menu */
        $menu = app()->make(MenuRepository::class);

        $rules = [];
        $menus = [];
        $authMenus = [];
        if ($admin->level) {
            if ($admin->is_agent) {
                $admin->append(['region_name']);
                $regions = $admin->region_name;
                foreach ($regions as $region) {
                    $rules[$region['circle_id']] = $role->idsByRules(0, [$region['role_id']]);
                }
                foreach($rules as $key => $regionRules) {
                    $menus[$key] = $menu->idsByRoutes($regionRules, 0, $admin->is_agent);
                    $authMenus = array_merge($authMenus, $menus[$key]);
                }
            } else {
                $rules = $role->idsByRules(0, $admin->roles);
                $menus = $menu->idsByRoutes($rules, 0, 0);
                $authMenus = $menus;
            }
        }

        $request->macro('adminAuth', function () use (&$menus) {
            return $menus;
        });

        $request->macro('adminRule', function () use (&$rules) {
            return $rules;
        });

        $request->macro('checkAuth', function ($name, $vars) use (&$admin, &$authMenus, &$menu) {
            if (!$name || !$admin->level) return true;
            $isAgent = (int)($admin->is_agent ?? 0);
            // 平台账号/权限管理接口仅平台侧可用：代理镜像菜单里即使登记了同名权限点也拒绝
            if ($isAgent && in_array($name, AdminAuthMiddleware::PLATFORM_ONLY_ROUTES, true)) {
                return false;
            }
            $isset = false;
            foreach ($authMenus as $_menu) {
                $keys = $menu->tidyParams($_menu['params']);
                if ($_menu['route'] != $name) continue;
                $isset = true;
                // P1-7 代理 fail-closed 补强：节点已隐藏（is_show=0）视为已撤权。
                // 历史数据里「菜单隐藏」只控制展示、不回收 rules，代理令牌仍可直调被隐藏模块的接口；
                // 这里对代理令牌按「隐藏即撤权」处理（$isset 已置 true，循环结束后落到 return false 拒绝）。
                if ($isAgent && isset($_menu['is_show']) && (int)$_menu['is_show'] === 0) {
                    continue;
                }
                if (!count($keys)) return true;
                if ($menu->checkParams($keys, $vars))
                    return true;
            }
            if ($isset || $menu->routeExists($name, 0))
                return false;
            // 代理令牌 fail-closed：角色规则中未登记的权限点一律拒绝
            if ($isAgent) return false;
            // 权限安全 P0：平台账号同样 fail-closed（此前默认 return true 导致未登记路由旁路）。
            // 需要「登录态即可访问」的接口必须显式列入 config/admin_auth_whitelist.php，由中间件入口放行。
            return false;
        });

        $rule = $request->rule();
        if (!$rule) {
            return true;
        }
        $options = $rule->getOption();
        $routeName = $rule->getName();

        // 权限安全 P0：白名单/超管守卫配置（config/admin_auth_whitelist.php）
        $authConfig = config('admin_auth_whitelist');
        if (!is_array($authConfig)) $authConfig = [];
        $superadminOnly = $authConfig['superadmin_only'] ?? [];
        $whitelistNames = $authConfig['auth_whitelist']['names'] ?? [];
        $whitelistPaths = $authConfig['auth_whitelist']['paths'] ?? [];

        $formKey = $options['_form'] ?? null;
        $candidateKeys = [];
        if (is_string($formKey) && $formKey !== '') $candidateKeys[] = $formKey;
        if (is_string($routeName) && $routeName !== '') $candidateKeys[] = $routeName;

        // 1) 权限管理接口仅平台超管可调：非超管一律 403（即使将来被授予了权限管理节点）
        if ($superadminOnly && $candidateKeys && array_intersect($candidateKeys, $superadminOnly)) {
            if ((int)$admin->level !== 0) {
                $this->deny('仅超级管理员可操作', ['code' => 'superadmin_only']);
            }
            return true;
        }

        // 超管不受阻：保持 CRMEB 既有语义（level=0 绕过全部 rules）
        if (!(int)$admin->level) {
            return true;
        }

        // 2) 公开路由（_auth=false 且未声明 _form）保持原样
        if (!($options['_auth'] ?? true) && !isset($options['_form'])) {
            return true;
        }

        // 3) 显式白名单：登录态即可访问（自服务 + 核心基础接口 + 原生遗留未登记路由，见 config 注释）
        $path = '/' . ltrim((string)$request->baseUrl(), '/');
        if ($candidateKeys && array_intersect($candidateKeys, $whitelistNames)) {
            return true;
        }
        if ($this->pathWhitelisted($path, $whitelistPaths)) {
            return true;
        }

        // 4) 解析权限节点键：优先 _form；否则取路由名
        if (isset($options['_form'])) {
            $name = $options['_form'];
            $var = $options['_form_val'] ?? [];
        } else {
            $name = $routeName;
            $var = $rule->getVars();
        }

        // 5) 未登记（无 name 且无 _form）：默认拒绝
        if (!is_string($name) || $name === '') {
            $this->deny('接口未登记权限节点，已默认拒绝', [
                'code' => 'route_not_registered',
                'method' => $request->method(),
                'path' => $path,
            ]);
        }

        // 6) 节点鉴权：拒绝沿用 CRMEB 既有语义（HTTP 200 / 业务 status=400）
        if (!$request->checkAuth($name, $var)) {
            throw new ValidateException('没有权限访问');
        }
    }

    public function after(Response $response)
    {
        // TODO: Implement after() method.
    }

    /**
     * 默认拒绝（HTTP 403）：用于权限管理越权与未登记路由旁路。
     * @param string $message
     * @param array $data
     * @throws HttpResponseException
     */
    protected function deny(string $message, array $data = []): void
    {
        $payload = ['status' => 403, 'message' => $message];
        if ($data) $payload['data'] = $data;
        throw new HttpResponseException(Response::create($payload, 'json', 403));
    }

    /**
     * URL 白名单匹配（按 / 分段；以 : 开头的段通配）。
     * @param string $path 请求路径（含 /sys 前缀，已去 query）
     * @param array $patterns
     * @return bool
     */
    protected function pathWhitelisted(string $path, array $patterns): bool
    {
        $rSeg = explode('/', trim($path, '/'));
        foreach ($patterns as $pattern) {
            if (!is_string($pattern) || $pattern === '') continue;
            if ($pattern === $path) return true;
            if (trim($pattern, '/') === trim($path, '/')) return true;
            $pSeg = explode('/', trim($pattern, '/'));
            if (count($pSeg) !== count($rSeg)) continue;
            $ok = true;
            foreach ($pSeg as $i => $seg) {
                if ($seg !== '' && $seg[0] === ':') continue;
                if ($seg !== $rSeg[$i]) { $ok = false; break; }
            }
            if ($ok) return true;
        }
        return false;
    }
}
