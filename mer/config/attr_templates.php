<?php
// +----------------------------------------------------------------------
// | 类目属性模板 v1（三层模型的第 2 层）
// | 键：二级类目名称（生产库现有 29 个二级）；未命中时按一级类目兜底。
// | 属性结构：key => [name, type, unit, options, required(0可选/1必填), grp, show(详情展示), search(可筛)]
// | 条件必填用 trigger 表达：['is_import'=>1] 等（由 AttrTemplateService 求值）
// +----------------------------------------------------------------------

return [

    // ======================= 水产海鲜 =======================
    '巴沙鱼' => [
        'fish_variety' => ['name' => '品种', 'type' => 'enum', 'options' => ['巴沙鱼', '龙利鱼', '其他'], 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'fish_cut'     => ['name' => '加工形态', 'type' => 'enum', 'options' => ['带皮鱼柳', '去皮鱼柳', '开背', '整条', '鱼段', '鱼片'], 'required' => 1, 'grp' => 'process', 'search' => 1],
        'glaze_rate'   => ['name' => '包冰率(%)', 'type' => 'number', 'unit' => '%', 'required' => 1, 'grp' => 'process', 'hint' => '常见 10%–30%'],
        'fish_grade'   => ['name' => '规格等级', 'type' => 'text', 'required' => 0, 'grp' => 'basic', 'hint' => '如 500-700g/片、5/6 片/包'],
        'raw_origin'   => ['name' => '原料产地', 'type' => 'text', 'required' => 1, 'grp' => 'compliance'],
        'factory_no'   => ['name' => '加工厂号', 'type' => 'text', 'required' => 2, 'grp' => 'compliance', 'trigger' => ['is_import' => 1]],
    ],
    '整鱼' => [
        'fish_variety' => ['name' => '品种', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'fish_grade'   => ['name' => '规格（条/斤）', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1, 'hint' => '如 3-4 条/件'],
        'process'      => ['name' => '处理方式', 'type' => 'enum', 'options' => ['活冻', '去鳞去内脏', '切段'], 'required' => 1, 'grp' => 'process'],
        'glaze_rate'   => ['name' => '包冰率(%)', 'type' => 'number', 'unit' => '%', 'required' => 0, 'grp' => 'process'],
        'raw_origin'   => ['name' => '原料产地', 'type' => 'text', 'required' => 1, 'grp' => 'compliance'],
    ],
    '鱿鱼' => [
        'fish_variety' => ['name' => '品种', 'type' => 'enum', 'options' => ['鱿鱼须', '鱿鱼圈', '鱿鱼花', '鱿鱼脖', '整只鱿鱼', '其他'], 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'fish_grade'   => ['name' => '规格（只/斤）', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'glaze_rate'   => ['name' => '包冰率(%)', 'type' => 'number', 'unit' => '%', 'required' => 1, 'grp' => 'process'],
        'raw_origin'   => ['name' => '原料产地', 'type' => 'text', 'required' => 1, 'grp' => 'compliance'],
    ],
    '鱼片鱼段' => [
        'fish_variety' => ['name' => '品种', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'cut_shape'    => ['name' => '形态', 'type' => 'enum', 'options' => ['鱼片', '鱼段', '鱼块'], 'required' => 1, 'grp' => 'process'],
        'glaze_rate'   => ['name' => '包冰率(%)', 'type' => 'number', 'unit' => '%', 'required' => 1, 'grp' => 'process'],
        'raw_origin'   => ['name' => '原料产地', 'type' => 'text', 'required' => 1, 'grp' => 'compliance'],
    ],
    '虾' => [
        'shrimp_type'  => ['name' => '品种', 'type' => 'enum', 'options' => ['清水虾', '调味虾', '虾仁', '虾滑', '凤尾虾', '整虾'], 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'shrimp_grade' => ['name' => '规格（钱/斤）', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1, 'hint' => '如 4-6 钱、20-25 只/斤'],
        'is_seasoned'  => ['name' => '是否调味', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'glaze_rate'   => ['name' => '包冰率(%)', 'type' => 'number', 'unit' => '%', 'required' => 0, 'grp' => 'process'],
        'raw_origin'   => ['name' => '原料产地', 'type' => 'text', 'required' => 1, 'grp' => 'compliance'],
    ],

    // ======================= 肉禽系列 =======================
    '猪肉' => [
        'pig_part'        => ['name' => '细分部位', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1, 'hint' => '如 猪小肚、五花、里脊、肋排'],
        'is_prepared'     => ['name' => '是否调理品', 'type' => 'bool', 'required' => 1, 'grp' => 'process', 'search' => 1],
        'is_precooked'    => ['name' => '是否预熟', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'process_state'   => ['name' => '加工状态', 'type' => 'enum', 'options' => ['整块', '切片', '切丁', '切丝', '绞肉'], 'required' => 1, 'grp' => 'process'],
        'water_loss'      => ['name' => '自然解冻失水率', 'type' => 'text', 'required' => 0, 'grp' => 'process', 'hint' => '如 6%-10%'],
        'meat_ratio'      => ['name' => '含肉率(%)', 'type' => 'number', 'unit' => '%', 'required' => 0, 'grp' => 'process'],
        'factory_no'      => ['name' => '厂号', 'type' => 'text', 'required' => 2, 'grp' => 'compliance', 'trigger' => ['is_import' => 1]],
    ],
    '鸡肉' => [
        'chicken_part'    => ['name' => '细分部位', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1, 'hint' => '如 琵琶腿、鸡胸、鸡米花'],
        'is_prepared'     => ['name' => '是否调理品', 'type' => 'bool', 'required' => 1, 'grp' => 'process', 'search' => 1],
        'is_precooked'    => ['name' => '是否预熟', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'process_state'   => ['name' => '加工状态', 'type' => 'enum', 'options' => ['整块', '切块', '裹粉', '串类'], 'required' => 1, 'grp' => 'process'],
        'meat_ratio'      => ['name' => '含肉率(%)', 'type' => 'number', 'unit' => '%', 'required' => 0, 'grp' => 'process'],
        'factory_no'      => ['name' => '厂号', 'type' => 'text', 'required' => 2, 'grp' => 'compliance', 'trigger' => ['is_import' => 1]],
    ],
    '牛肉' => [
        'beef_part'       => ['name' => '细分部位', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1, 'hint' => '如 肥牛卷、牛腩、牛腱'],
        'is_prepared'     => ['name' => '是否调理品', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'process_state'   => ['name' => '加工状态', 'type' => 'enum', 'options' => ['整块', '切片', '卷类', '切丁'], 'required' => 1, 'grp' => 'process'],
        'water_loss'      => ['name' => '自然解冻失水率', 'type' => 'text', 'required' => 0, 'grp' => 'process'],
        'factory_no'      => ['name' => '厂号', 'type' => 'text', 'required' => 2, 'grp' => 'compliance', 'trigger' => ['is_import' => 1]],
    ],
    '鸭肉' => [
        'duck_part'       => ['name' => '细分部位', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'is_prepared'     => ['name' => '是否调理品', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'process_state'   => ['name' => '加工状态', 'type' => 'enum', 'options' => ['整只', '切块', '切片', '串类'], 'required' => 1, 'grp' => 'process'],
        'factory_no'      => ['name' => '厂号', 'type' => 'text', 'required' => 2, 'grp' => 'compliance', 'trigger' => ['is_import' => 1]],
    ],

    // ======================= 面点主食 =======================
    '中式包点' => [
        'filled'        => ['name' => '是否含馅', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'piece_weight'  => ['name' => '单个克重(g)', 'type' => 'number', 'unit' => 'g', 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'cook_method'   => ['name' => '烹饪方式', 'type' => 'multi', 'options' => ['蒸', '煎', '炸', '微波'], 'required' => 1, 'grp' => 'process'],
        'cook_time'     => ['name' => '蒸制/加热时间', 'type' => 'text', 'required' => 0, 'grp' => 'process', 'hint' => '如 蒸 8 分钟'],
    ],
    '烧麦' => [
        'filled'        => ['name' => '是否含馅', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'piece_weight'  => ['name' => '单个克重(g)', 'type' => 'number', 'unit' => 'g', 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'cook_method'   => ['name' => '烹饪方式', 'type' => 'multi', 'options' => ['蒸', '煎', '炸'], 'required' => 1, 'grp' => 'process'],
    ],
    '炒饭' => [
        'rice_type'     => ['name' => '米种', 'type' => 'text', 'required' => 0, 'grp' => 'basic'],
        'cook_method'   => ['name' => '烹饪方式', 'type' => 'multi', 'options' => ['微波', '热炒', '复热'], 'required' => 1, 'grp' => 'process'],
        'serving'       => ['name' => '份量', 'type' => 'text', 'required' => 0, 'grp' => 'basic'],
    ],
    '糯米鸡' => [
        'piece_weight'  => ['name' => '单个克重(g)', 'type' => 'number', 'unit' => 'g', 'required' => 1, 'grp' => 'basic'],
        'cook_method'   => ['name' => '烹饪方式', 'type' => 'multi', 'options' => ['蒸', '微波'], 'required' => 1, 'grp' => 'process'],
    ],
    '云吞' => [
        'filled'        => ['name' => '是否含馅', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'piece_weight'  => ['name' => '单个克重(g)', 'type' => 'number', 'unit' => 'g', 'required' => 0, 'grp' => 'basic'],
        'cook_method'   => ['name' => '烹饪方式', 'type' => 'multi', 'options' => ['煮', '蒸', '煎'], 'required' => 1, 'grp' => 'process'],
    ],

    // ======================= 小龙虾 =======================
    '调味虾' => [
        'crayfish_grade' => ['name' => '规格（钱）', 'type' => 'enum', 'options' => ['3-5钱', '4-6钱', '7-9钱', '10钱以上'], 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'flavor'         => ['name' => '口味', 'type' => 'enum', 'options' => ['蒜香', '十三香', '麻辣', '清水', '其他'], 'required' => 1, 'grp' => 'process', 'search' => 1],
        'is_seasoned'    => ['name' => '是否调味', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'cook_method'    => ['name' => '加热方式', 'type' => 'multi', 'options' => ['微波', '复热', '炒制'], 'required' => 0, 'grp' => 'process'],
    ],
    '清水虾' => [
        'crayfish_grade' => ['name' => '规格（钱）', 'type' => 'enum', 'options' => ['3-5钱', '4-6钱', '7-9钱', '10钱以上'], 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'is_seasoned'    => ['name' => '是否调味', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
    ],

    // ======================= 酒店菜肴 =======================
    '料理菜' => [
        'cuisine'       => ['name' => '菜系/适用场景', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1, 'hint' => '如 粤菜、湘菜、宴席'],
        'serving'       => ['name' => '份数/人份', 'type' => 'text', 'required' => 0, 'grp' => 'basic'],
        'is_premade'    => ['name' => '是否预制菜', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'reheat_way'    => ['name' => '复热方式', 'type' => 'multi', 'options' => ['微波', '蒸', '炒', '炸'], 'required' => 0, 'grp' => 'process'],
    ],
    '宴会菜' => [
        'cuisine'       => ['name' => '菜系/适用场景', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1],
        'serving'       => ['name' => '份数/人份', 'type' => 'text', 'required' => 1, 'grp' => 'basic'],
        'is_premade'    => ['name' => '是否预制菜', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'reheat_way'    => ['name' => '复热方式', 'type' => 'multi', 'options' => ['微波', '蒸', '炒', '炸'], 'required' => 0, 'grp' => 'process'],
    ],

    // ======================= 油炸食品 =======================
    '鸡肉类' => [
        'batter'        => ['name' => '裹粉/裹浆', 'type' => 'enum', 'options' => ['裹粉', '裹浆', '面包糠', '无'], 'required' => 1, 'grp' => 'process'],
        'meat_ratio'    => ['name' => '含肉率(%)', 'type' => 'number', 'unit' => '%', 'required' => 0, 'grp' => 'process'],
        'fry_temp'      => ['name' => '油炸温度/时间', 'type' => 'text', 'required' => 0, 'grp' => 'process', 'hint' => '如 175℃ 3-4 分钟'],
    ],
    '果蔬类' => [
        'batter'        => ['name' => '裹粉/裹浆', 'type' => 'enum', 'options' => ['裹粉', '裹浆', '面包糠', '无'], 'required' => 1, 'grp' => 'process'],
        'fry_temp'      => ['name' => '油炸温度/时间', 'type' => 'text', 'required' => 0, 'grp' => 'process'],
    ],

    // ======================= 烤肠肉肠 =======================
    '烤肠' => [
        'meat_ratio'    => ['name' => '肉含量(%)', 'type' => 'number', 'unit' => '%', 'required' => 1, 'grp' => 'process', 'search' => 1],
        'casing_type'   => ['name' => '肠衣类型', 'type' => 'enum', 'options' => ['天然肠衣', '胶原肠衣', '塑料肠衣'], 'required' => 1, 'grp' => 'process'],
        'is_smoked'     => ['name' => '是否烟熏', 'type' => 'bool', 'required' => 0, 'grp' => 'process'],
        'piece_count'   => ['name' => '规格（根数/箱）', 'type' => 'text', 'required' => 1, 'grp' => 'basic', 'search' => 1],
    ],
    '小肠' => [
        'meat_ratio'    => ['name' => '肉含量(%)', 'type' => 'number', 'unit' => '%', 'required' => 1, 'grp' => 'process'],
        'piece_count'   => ['name' => '规格（根数/箱）', 'type' => 'text', 'required' => 1, 'grp' => 'basic'],
    ],
    '猪肉肠' => [
        'meat_ratio'    => ['name' => '肉含量(%)', 'type' => 'number', 'unit' => '%', 'required' => 1, 'grp' => 'process'],
        'casing_type'   => ['name' => '肠衣类型', 'type' => 'enum', 'options' => ['天然肠衣', '胶原肠衣', '塑料肠衣'], 'required' => 1, 'grp' => 'process'],
        'piece_count'   => ['name' => '规格（根数/箱）', 'type' => 'text', 'required' => 1, 'grp' => 'basic'],
    ],

    // ======================= 凉菜宵夜 =======================
    '凉菜' => [
        'ready_to_eat'  => ['name' => '是否开袋即食', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'flavor'        => ['name' => '口味', 'type' => 'text', 'required' => 0, 'grp' => 'basic'],
        'need_heat'     => ['name' => '是否需加热', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
    ],
    '钉螺' => [
        'ready_to_eat'  => ['name' => '是否开袋即食', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'flavor'        => ['name' => '口味', 'type' => 'text', 'required' => 0, 'grp' => 'basic'],
    ],
    '鱼皮' => [
        'ready_to_eat'  => ['name' => '是否开袋即食', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
        'flavor'        => ['name' => '口味', 'type' => 'text', 'required' => 0, 'grp' => 'basic'],
    ],

    // ======================= 兜底（一级类目名） =======================
    '水产海鲜' => [
        'raw_origin' => ['name' => '原料产地', 'type' => 'text', 'required' => 1, 'grp' => 'compliance'],
    ],
    '肉禽系列' => [
        'meat_part'  => ['name' => '细分部位', 'type' => 'text', 'required' => 1, 'grp' => 'basic'],
        'is_prepared'=> ['name' => '是否调理品', 'type' => 'bool', 'required' => 1, 'grp' => 'process'],
    ],
];
