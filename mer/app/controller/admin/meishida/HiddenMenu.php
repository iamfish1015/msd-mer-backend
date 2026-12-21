<?php
// +----------------------------------------------------------------------
// | 每食达：后台「维护 → 隐藏菜单」（2026-12-10）
// | 用途：集中查看/恢复被隐藏的后台菜单，避免「隐藏了但没人记得」
// | 路由：/sys/meishida/hidden-menu/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class HiddenMenu extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /**
     * 隐藏菜单列表（平台端 is_agent=0）
     * 只返回「菜单节点」is_menu=1，权限按钮点 is_menu=0 不计入，避免列表噪音
     */
    public function lst()
    {
        $rows = Db::name('system_menu')
            ->field('menu_id,pid,menu_name,route,icon,is_show,is_menu,is_agent,sort,update_time')
            ->where('is_agent', 0)
            ->select()->toArray();

        $byId = [];
        foreach ($rows as $r) {
            $byId[(int)$r['menu_id']] = $r;
        }

        $list = [];
        $hiddenTotal = 0;
        $hiddenLeaf = 0;
        $groupCount = [];
        foreach ($rows as $r) {
            if ((int)$r['is_show'] !== 0) {
                continue;
            }
            if ((int)$r['is_menu'] !== 1) {
                $hiddenLeaf++;
                continue;
            }
            $hiddenTotal++;

            // 父级链路名称 + 顶层分组
            $pathNames = [];
            $topName = (string)$r['menu_name'];
            $p = (int)$r['pid'];
            $guard = 0;
            while ($p > 0 && isset($byId[$p]) && $guard < 10) {
                array_unshift($pathNames, $byId[$p]['menu_name']);
                $topName = $byId[$p]['menu_name'];
                $p = (int)$byId[$p]['pid'];
                $guard++;
            }
            $groupCount[$topName] = ($groupCount[$topName] ?? 0) + 1;

            $list[] = [
                'menu_id' => (int)$r['menu_id'],
                'menu_name' => (string)$r['menu_name'],
                'route' => (string)$r['route'],
                'icon' => (string)$r['icon'],
                'sort' => (int)$r['sort'],
                'pid' => (int)$r['pid'],
                'parent_path' => implode(' / ', $pathNames),
                'update_time' => (string)$r['update_time'],
            ];
        }

        $groups = [];
        foreach ($groupCount as $name => $cnt) {
            $groups[] = ['name' => $name, 'count' => $cnt];
        }
        usort($groups, function ($a, $b) {
            return $b['count'] <=> $a['count'];
        });

        usort($list, function ($a, $b) {
            if ($a['parent_path'] === $b['parent_path']) {
                return $a['sort'] <=> $b['sort'];
            }
            return strcmp($a['parent_path'], $b['parent_path']);
        });

        return app('json')->success([
            'count' => count($list),
            'hidden_leaf_count' => $hiddenLeaf,
            'groups' => $groups,
            'list' => $list,
        ]);
    }

    /**
     * 恢复显示某个隐藏菜单（连同其全部上级一起恢复，否则恢复了也看不见）
     */
    public function show()
    {
        $menuId = (int)$this->request->param('menu_id', 0);
        if ($menuId <= 0) {
            return app('json')->fail('参数错误：缺少 menu_id');
        }

        $row = Db::name('system_menu')->where('menu_id', $menuId)->find();
        if (!$row) {
            return app('json')->fail('菜单不存在');
        }
        if ((int)$row['is_agent'] !== 0) {
            return app('json')->fail('仅支持恢复平台端菜单');
        }

        $ids = [$menuId];
        $p = (int)$row['pid'];
        $guard = 0;
        while ($p > 0 && $guard < 10) {
            $parent = Db::name('system_menu')->where('menu_id', $p)->find();
            if (!$parent) {
                break;
            }
            $ids[] = $p;
            $p = (int)$parent['pid'];
            $guard++;
        }

        Db::name('system_menu')->whereIn('menu_id', $ids)->update([
            'is_show' => 1,
            'update_time' => date('Y-m-d H:i:s'),
        ]);

        return app('json')->success(
            ['menu_id' => $menuId, 'restored' => $ids],
            '已恢复显示（含上级共 ' . count($ids) . ' 项）'
        );
    }
}
