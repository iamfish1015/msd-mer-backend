<?php
// +----------------------------------------------------------------------
// | 类目属性模板服务（三层模型第 2 层）
// | - 按二级类目名匹配模板，未命中回退一级类目名
// | - 求值条件必填（trigger）
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;

class AttrTemplateService
{
    /** 类目 → 属性集（含条件必填求值） */
    public function forCate(int $cateId, array $values = []): array
    {
        $cate = Db::name('store_category')->where('store_category_id', $cateId)->field('store_category_id,cate_name,pid')->find();
        if (!$cate) {
            return ['list' => [], 'cate_name' => '', 'parent_name' => ''];
        }
        $parent = $cate['pid'] ? Db::name('store_category')->where('store_category_id', $cate['pid'])->value('cate_name') : '';
        $all = config('attr_templates');
        $tpl = $all[$cate['cate_name']] ?? ($all[$parent] ?? []);

        $list = [];
        foreach ($tpl as $key => $def) {
            $required = (int)($def['required'] ?? 0);
            // 条件必填求值
            if ($required === 2 && !empty($def['trigger']) && is_array($def['trigger'])) {
                $ok = true;
                foreach ($def['trigger'] as $tk => $tv) {
                    if ((string)($values[$tk] ?? '') !== (string)$tv) {
                        $ok = false;
                        break;
                    }
                }
                if (!$ok) {
                    continue; // 条件不满足 → 本商品无需此属性
                }
                $required = 1;
            }
            $list[] = [
                'key'      => $key,
                'name'     => $def['name'] ?? $key,
                'type'     => $def['type'] ?? 'text',
                'unit'     => $def['unit'] ?? '',
                'options'  => $def['options'] ?? [],
                'required' => $required,
                'grp'      => $def['grp'] ?? 'basic',
                'hint'     => $def['hint'] ?? '',
                'search'   => (int)($def['search'] ?? 0),
            ];
        }
        // 已保存的值
        $saved = [];
        foreach (Db::name('meishida_product_attr_value')->where('product_id', (int)($values['_product_id'] ?? 0))->select() as $row) {
            $saved[$row['attr_id']] = $row['value_text'] !== null ? $row['value_text'] : $row['value_num'];
        }
        return ['list' => $list, 'cate_name' => $cate['cate_name'], 'parent_name' => $parent, 'saved' => $saved];
    }

    /** 兜底：属性 key → 定义（校验用） */
    public function def(string $cateName, string $attrKey): ?array
    {
        $all = config('attr_templates');
        return $all[$cateName][$attrKey] ?? null;
    }
}
