<?php
// +----------------------------------------------------------------------
// | 每食达 P5-1：采购大厅三级类目（类目 → 品类 → 品种）
// | 独立于商品分类 eb_store_product_cate，不复用商户链路
// | P0-a（2026-12-14）撮合类目数据层升级：
// |   一级 2→15（14 食品向 + 兜底「其他/待归类」）、二级 10→50；
// |   code 与商品分类 v3（msd_cate_def）1:1 对齐，承载在既有 alias 字段，零改表结构；
// |   接口「只读扩展」：code/sort/status/child_count/item_count/supply_count/rfq_count，
// |   顶层 zero_gray = 0 商品类目置灰开关（msd_category_zero_gray，缺省 1=置灰）。
// | 兼容：tree() 原有字段（id/pid/level/name/alias/synonyms/icon/children）全部保留。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class MarketCategoryRepository
{
    const TABLE = 'meishida_market_category';
    /** P0-a 老 → 新 迁移映射表（存量 supply/rfq 的 id 归算用；未建表时自动降级为空） */
    const MAP_TABLE = 'meishida_market_category_map';
    /** 0 商品类目置灰开关（缺省 1=置灰；配置值 '0' = 不置灰） */
    const ZERO_GRAY_KEY = 'msd_category_zero_gray';

    /** 返回三级树：id/name/level/children（向后兼容；P0-a 起追加 code/sort/status/child_count/item_count）
     *  统计口径：
     *    现货 supply_count = meishida_market_supply 中 status IN (0,1) AND is_del=0（待审核+在售）
     *    求购 rfq_count   = meishida_rfq 中 status IN (1,2,3,4) AND is_del=0（待审核/采购中/报价中/已选商）
     *    item_count = supply_count + rfq_count；一级/二级/三级各自按层级归算，存量老 id 走映射表 + breed 父链
     */
    public function tree(): array
    {
        $rows = Db::name(self::TABLE)
            ->where('status', 1)
            ->field('category_id,pid,level,name,alias,synonyms,icon,sort')
            ->order('level asc,sort asc,category_id asc')
            ->select()->toArray();

        $all = $this->allRows();
        $stats = $this->itemStats();
        $v3Icons = $this->v3Icons();

        $map = [];
        foreach ($rows as $row) {
            $id = (int)$row['category_id'];
            $code = (string)($row['alias'] ?? '');
            $icon = (string)($row['icon'] ?? '');
            // P0-a 补丁：本地 icon 为空时用商品分类 v3 同 code 图标兜底（空值仍返回空串，不下发 null）
            if ($icon === '' && $code !== '' && isset($v3Icons[$code])) {
                $icon = (string)$v3Icons[$code];
            }
            $map[$id] = [
                'id' => $id,
                'pid' => (int)$row['pid'],
                'level' => (int)$row['level'],
                'name' => (string)$row['name'],
                'code' => $code,
                'alias' => $code,
                'synonyms' => (string)($row['synonyms'] ?? ''),
                'icon' => $icon,
                'sort' => (int)($row['sort'] ?? 0),
                'status' => 1,
                'child_count' => 0,
                'supply_count' => 0,
                'rfq_count' => 0,
                'item_count' => 0,
                'children' => [],
            ];
        }

        $tree = [];
        foreach ($map as $id => &$node) {
            if ($node['level'] === 1 || !isset($map[$node['pid']])) {
                $tree[] = &$node;
            } else {
                $map[$node['pid']]['children'][] = &$node;
                $map[$node['pid']]['child_count']++;
            }
        }
        unset($node);

        foreach (['supply' => $stats['supply'], 'rfq' => $stats['rfq']] as $kind => $groups) {
            foreach ($groups as $g) {
                $ids = $this->resolveChainIds($all, (int)$g['breed'], (int)$g['variety'], (int)$g['category']);
                foreach ($ids as $nid) {
                    if (!isset($map[$nid])) continue;
                    $map[$nid][$kind . '_count'] += (int)$g['cnt'];
                }
            }
        }
        foreach ($map as &$node) {
            $node['item_count'] = (int)$node['supply_count'] + (int)$node['rfq_count'];
        }
        unset($node);

        return $tree;
    }

    /** P0-a 接口完整载荷（tree 列表 + 计数 + 置灰开关），保持 data.list 旧契约 */
    public function treePayload(): array
    {
        $list = $this->tree();
        $counts = ['l1' => 0, 'l2' => 0, 'l3' => 0];
        $walk = function ($nodes) use (&$walk, &$counts) {
            if (!is_array($nodes)) return;
            foreach ($nodes as $n) {
                $lv = (int)($n['level'] ?? 0);
                if ($lv === 1) $counts['l1']++;
                elseif ($lv === 2) $counts['l2']++;
                elseif ($lv === 3) $counts['l3']++;
                if (!empty($n['children'])) $walk($n['children']);
            }
        };
        $walk($list);
        return [
            'list' => $list,
            'counts' => $counts,
            'zero_gray' => $this->zeroGray(),
            'version' => 'p0a-20261214',
            'generated_at' => time(),
        ];
    }

    /** 全表（含停用）索引：父链上溯用；数据量 <= 数百行，不加缓存避免 Swoole 常驻脏读 */
    private function allRows(): array
    {
        $out = [];
        try {
            $rows = Db::name(self::TABLE)->field('category_id,pid,level,status')->select()->toArray();
            foreach ($rows as $r) $out[(int)$r['category_id']] = $r;
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** 商品分类 v3 图标表（code → icon）；表不存在/异常时返回空，接口不报错
     *  注：msd_cate_def 为无 eb_ 前缀表，必须用 Db::table（Db::name 会拼前缀） */
    private function v3Icons(): array
    {
        $out = [];
        try {
            $rows = Db::table('msd_cate_def')->where('icon', '<>', '')
                ->field('code,icon')->select()->toArray();
            foreach ($rows as $r) {
                $out[(string)$r['code']] = (string)$r['icon'];
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** 老 id → 新 id 映射（表不存在时返回空，接口不报错） */
    private function mapRows(): array
    {
        $out = [];
        try {
            $rows = Db::name(self::MAP_TABLE)->field('old_category_id,new_category_id,new_l1_id')->select()->toArray();
            foreach ($rows as $r) {
                $out[(int)$r['old_category_id']] = [
                    'new_id' => (int)$r['new_category_id'],
                    'new_l1' => (int)$r['new_l1_id'],
                ];
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** 现货/求购 按 (三级, 二级, 一级) 分组计数 */
    private function itemStats(): array
    {
        $supply = [];
        $rfq = [];
        try {
            $supply = Db::name('meishida_market_supply')
                ->where('is_del', 0)->whereIn('status', [0, 1])
                ->field('breed_id AS breed,variety_id AS variety,category_id AS category,COUNT(*) AS cnt')
                ->group('breed_id,variety_id,category_id')->select()->toArray();
        } catch (\Throwable $e) {
        }
        try {
            $rfq = Db::name('meishida_rfq')
                ->where('is_del', 0)->whereIn('status', [1, 2, 3, 4])
                ->field('market_breed_id AS breed,market_variety_id AS variety,market_category_id AS category,COUNT(*) AS cnt')
                ->group('market_breed_id,market_variety_id,market_category_id')->select()->toArray();
        } catch (\Throwable $e) {
        }
        return ['supply' => $supply, 'rfq' => $rfq];
    }

    /** 把一条记录的 (三级/二级/一级 id) 归算成「当前启用树」的节点 id 链
     *  ① 有三级品种：沿父链上溯（三级→二级→一级），P0-a 迁移后新父链即新类目；
     *  ② 无三级：映射表兜底（老 id→新 id）；③ 再退化为原 id 本身。*/
    private function resolveChainIds(array $all, int $breed, int $variety, int $cat): array
    {
        if ($breed > 0 && isset($all[$breed])) {
            $out = [];
            $this->climb($all, $breed, $out);
            if ($out) return $out;
        }
        $mp = $this->mapRows();
        if ($variety > 0 && isset($mp[$variety])) {
            return array_values(array_filter([(int)$mp[$variety]['new_id'], (int)$mp[$variety]['new_l1']]));
        }
        if ($variety > 0 && isset($all[$variety])) {
            $out = [];
            $this->climb($all, $variety, $out);
            if ($out) return $out;
        }
        if ($cat > 0 && isset($mp[$cat])) return [(int)$mp[$cat]['new_l1']];
        if ($cat > 0) return [$cat];
        return [];
    }

    /** 沿 pid 上溯，最多 3 层（品种/品类/类目） */
    private function climb(array $all, int $id, array &$out): void
    {
        $guard = 0;
        while ($id > 0 && isset($all[$id]) && $guard++ < 3) {
            $out[] = $id;
            $id = (int)($all[$id]['pid'] ?? 0);
        }
    }

    /** 0 商品类目置灰开关（P0-a）：缺省/异常一律 1=置灰，fail-safe */
    private function zeroGray(): int
    {
        try {
            if (function_exists('systemConfigNoCache')) {
                return (string)systemConfigNoCache(self::ZERO_GRAY_KEY) === '0' ? 0 : 1;
            }
        } catch (\Throwable $e) {
        }
        return 1;
    }

    /** 校验并返回 [category_id, variety_id, breed_id, path] */
    public function resolve(int $breedId = 0, int $varietyId = 0, int $categoryId = 0): array
    {
        $breed = null;
        if ($breedId > 0) {
            $breed = Db::name(self::TABLE)->where('category_id', $breedId)->where('level', 3)->where('status', 1)->find();
            if (!$breed) throw new \think\exception\ValidateException('品种不存在或已停用');
        } elseif ($varietyId > 0) {
            $variety = Db::name(self::TABLE)->where('category_id', $varietyId)->where('level', 2)->where('status', 1)->find();
            if (!$variety) throw new \think\exception\ValidateException('品类不存在或已停用');
        } elseif ($categoryId > 0) {
            $category = Db::name(self::TABLE)->where('category_id', $categoryId)->where('level', 1)->where('status', 1)->find();
            if (!$category) throw new \think\exception\ValidateException('类目不存在或已停用');
        } else {
            return [0, 0, 0, ''];
        }

        if ($breed) {
            $variety = Db::name(self::TABLE)->where('category_id', (int)$breed['pid'])->where('level', 2)->find();
            if (!$variety) throw new \think\exception\ValidateException('品种所属品类不存在');
            $category = Db::name(self::TABLE)->where('category_id', (int)$variety['pid'])->where('level', 1)->find();
            if (!$category) throw new \think\exception\ValidateException('品类所属类目不存在');
            return [(int)$category['category_id'], (int)$variety['category_id'], (int)$breed['category_id'],
                $category['name'] . '/' . $variety['name'] . '/' . $breed['name']];
        }

        if (!empty($variety)) {
            $category = Db::name(self::TABLE)->where('category_id', (int)$variety['pid'])->where('level', 1)->find();
            if (!$category) throw new \think\exception\ValidateException('品类所属类目不存在');
            return [(int)$category['category_id'], (int)$variety['category_id'], 0,
                $category['name'] . '/' . $variety['name']];
        }

        return [(int)$categoryId, 0, 0, (string)$category['name']];
    }

    /** 平台类目树（含停用） */
    public function adminTree(): array
    {
        $rows = Db::name(self::TABLE)->order('level asc,sort asc,category_id asc')->select()->toArray();
        $map = [];
        foreach ($rows as $row) {
            $id = (int)$row['category_id'];
            $map[$id] = [
                'id' => $id, 'category_id' => $id, 'pid' => (int)$row['pid'],
                'level' => (int)$row['level'], 'name' => (string)$row['name'],
                'alias' => (string)$row['alias'], 'synonyms' => (string)($row['synonyms'] ?? ''),
                'icon' => (string)($row['icon'] ?? ''), 'spec_template_json' => (string)($row['spec_template_json'] ?? ''),
                'sort' => (int)$row['sort'],
                'status' => (int)$row['status'], 'children' => [],
            ];
        }
        $tree = [];
        foreach ($map as $id => &$node) {
            if ($node['level'] === 1 || !isset($map[$node['pid']])) {
                $tree[] = &$node;
            } else {
                $map[$node['pid']]['children'][] = &$node;
            }
        }
        unset($node);
        return $tree;
    }

    /** 新增/编辑类目 */
    public function save(array $data): array
    {
        $id = (int)($data['category_id'] ?? 0);
        $pid = (int)($data['pid'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 50) throw new \think\exception\ValidateException('类目名称必填且不超过 50 字');
        $level = 1;
        if ($pid > 0) {
            $parent = Db::name(self::TABLE)->where('category_id', $pid)->find();
            if (!$parent) throw new \think\exception\ValidateException('上级类目不存在');
            if ((int)$parent['level'] >= 3) throw new \think\exception\ValidateException('三级品种下不能建子级');
            $level = (int)$parent['level'] + 1;
        }
        $dup = Db::name(self::TABLE)->where('pid', $pid)->where('name', $name);
        if ($id > 0) $dup->where('category_id', '<>', $id);
        if ($dup->find()) throw new \think\exception\ValidateException('同级类目名称重复');

        $now = time();
        $row = [
            'pid' => $pid, 'level' => $level, 'name' => $name,
            'alias' => trim((string)($data['alias'] ?? '')),
            'synonyms' => mb_substr(trim((string)($data['synonyms'] ?? '')), 0, 255),
            'icon' => mb_substr(trim((string)($data['icon'] ?? '')), 0, 255),
            'sort' => (int)($data['sort'] ?? 0),
            'status' => isset($data['status']) ? (int)$data['status'] : 1,
            'update_time' => $now,
        ];
        if (array_key_exists('spec_template_json', $data)) {
            $spec = $data['spec_template_json'];
            $row['spec_template_json'] = is_array($spec) ? json_encode($spec, JSON_UNESCAPED_UNICODE) : (string)$spec;
        }
        if ($id > 0) {
            $old = Db::name(self::TABLE)->where('category_id', $id)->find();
            if (!$old) throw new \think\exception\ValidateException('类目不存在');
            if ($pid === $id) throw new \think\exception\ValidateException('不能以自身为上级');
            $p = $pid;
            while ($p > 0) {
                if ($p === $id) throw new \think\exception\ValidateException('不能移动到自身下级');
                $p = (int)Db::name(self::TABLE)->where('category_id', $p)->value('pid');
            }
            $hasChild = Db::name(self::TABLE)->where('pid', $id)->count() > 0;
            if ($hasChild && $level !== (int)$old['level']) throw new \think\exception\ValidateException('有子级时不可变更层级');
            Db::name(self::TABLE)->where('category_id', $id)->update($row);
        } else {
            $row['create_time'] = $now;
            $id = (int)Db::name(self::TABLE)->insertGetId($row);
        }
        return Db::name(self::TABLE)->where('category_id', $id)->find();
    }

    /** L-22 同义词搜索：命中的类目及其下级 ID（最多三层） */
    public function matchIdsByKeyword(string $keyword): array
    {
        $kw = trim($keyword);
        if ($kw === '') return [];
        $ids = Db::name(self::TABLE)->whereLike('synonyms', '%' . $kw . '%')
            ->where('status', 1)->column('category_id');
        if (!$ids) return [];
        $ids = array_map('intval', $ids);
        $children = Db::name(self::TABLE)->whereIn('pid', $ids)->where('status', 1)->column('category_id');
        $grand = $children ? Db::name(self::TABLE)->whereIn('pid', $children)->where('status', 1)->column('category_id') : [];
        return array_values(array_unique(array_merge($ids, array_map('intval', $children), array_map('intval', $grand))));
    }

    /** 启用/停用 */
    public function setStatus(int $id, int $status): void
    {
        if (!in_array($status, [0, 1], true)) throw new \think\exception\ValidateException('状态不合法');
        if (!Db::name(self::TABLE)->where('category_id', $id)->find()) {
            throw new \think\exception\ValidateException('类目不存在');
        }
        Db::name(self::TABLE)->where('category_id', $id)->update(['status' => $status, 'update_time' => time()]);
    }

    /** 删除（有子级或被需求/供应引用时拒绝） */
    public function remove(int $id): void
    {
        if (!Db::name(self::TABLE)->where('category_id', $id)->find()) {
            throw new \think\exception\ValidateException('类目不存在');
        }
        if (Db::name(self::TABLE)->where('pid', $id)->count() > 0) {
            throw new \think\exception\ValidateException('请先删除子级类目');
        }
        $refRfq = Db::name('meishida_rfq')->where(function ($w) use ($id) {
            $w->where('market_category_id', $id)->whereOr('market_variety_id', $id)->whereOr('market_breed_id', $id);
        })->count();
        $refSupply = Db::name('meishida_market_supply')->where(function ($w) use ($id) {
            $w->where('category_id', $id)->whereOr('variety_id', $id)->whereOr('breed_id', $id);
        })->count();
        if ($refRfq > 0 || $refSupply > 0) {
            throw new \think\exception\ValidateException('类目已被采购需求/供应引用，不可删除');
        }
        Db::name(self::TABLE)->where('category_id', $id)->delete();
    }
}
