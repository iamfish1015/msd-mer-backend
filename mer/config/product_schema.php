<?php
// +----------------------------------------------------------------------
// | 商品字段单一真源（PC / 手机 / 导入模板 / AI / 小程序 全部读这里）
// | 字段结构：key => [
// |   name 名称 | type text/number/enum/bool/multi/textarea/money/int | grp 分组
// |   required 0可选 1必填 2条件必填 | rule 前端/后端校验 | options 枚举
// |   column 是否可作为列表列 | default_col 列表默认显示 | unit 单位 | hint 提示
// |   admin_only 仅平台超管可写/可见 | trigger 条件必填触发字段
// | ]
// +----------------------------------------------------------------------

return [
    // 分组顺序与标题
    'groups' => [
        'basic'      => '基础信息',
        'spec'       => '规格与价格',
        'compliance' => '合规与仓储',
        'attr'       => '类目属性',
        'custom'     => '自定义属性',
        'detail'     => '商品详情',
    ],

    'fields' => [
        // ---------------- 基础信息 ----------------
        'store_name' => ['name' => '商品名称', 'type' => 'text', 'grp' => 'basic', 'required' => 1, 'max' => 60,
            'column' => 1, 'default_col' => 1, 'rule' => 'required|max:60'],
        'store_info' => ['name' => '卖点 / 简介', 'type' => 'textarea', 'grp' => 'basic', 'required' => 0, 'max' => 120],
        'cate_id'    => ['name' => '类目', 'type' => 'enum', 'grp' => 'basic', 'required' => 1,
            'column' => 1, 'default_col' => 1, 'rule' => 'required|number'],
        'unit_name'  => ['name' => '销售单位', 'type' => 'enum', 'grp' => 'basic', 'required' => 1,
            'options' => ['件', '箱', '袋', '包', '盒', '瓶'], 'column' => 1, 'default_col' => 0],
        'keyword'    => ['name' => '关键词', 'type' => 'text', 'grp' => 'basic', 'required' => 0, 'max' => 60],
        'video_link' => ['name' => '商品视频', 'type' => 'text', 'grp' => 'basic', 'required' => 0, 'hint' => '选填，http(s) 直链'],

        // ---------------- 规格与价格 ----------------
        'spec_type'       => ['name' => '规格类型', 'type' => 'enum', 'grp' => 'spec', 'required' => 1,
            'options' => ['单规格', '多规格'], 'default' => '单规格'],
        'price'           => ['name' => '零售价', 'type' => 'money', 'grp' => 'spec', 'required' => 1,
            'column' => 1, 'default_col' => 1, 'rule' => 'required|gt:0', 'hint' => '1 件档价（对外批发价）；不得低于成本价（红线价）'],
        'cost'            => ['name' => '最低成本价 / 红线价（供货价）', 'type' => 'money', 'grp' => 'spec', 'required' => 0,
            'column' => 1, 'default_col' => 1, 'hint' => '商户设置的红线价；售价/档位价低于成本价按负毛利转审核人工确认'],
        'min_price'       => ['name' => '最低批发价（≥红线价）', 'type' => 'money', 'grp' => 'spec', 'required' => 0,
            'column' => 1, 'default_col' => 0],
        'ot_price'        => ['name' => '市场价 / 划线价', 'type' => 'money', 'grp' => 'spec', 'required' => 0,
            'column' => 1, 'default_col' => 0],
        'is_show'         => ['name' => '是否在售', 'type' => 'bool', 'grp' => 'spec', 'required' => 0, 'admin_only' => 0],
        'stock'           => ['name' => '库存', 'type' => 'int', 'grp' => 'spec', 'required' => 1,
            'column' => 1, 'default_col' => 1, 'rule' => 'required|egt:0'],
        'once_min_count'  => ['name' => '起批量', 'type' => 'int', 'grp' => 'spec', 'required' => 1, 'default' => 1,
            'column' => 1, 'default_col' => 0],
        'tier2_value'     => ['name' => '第二档加价点数', 'type' => 'number', 'grp' => 'spec', 'required' => 0, 'hint' => '小程序价格分润用'],
        'tier_price_json' => ['name' => '阶梯价', 'type' => 'json', 'grp' => 'spec', 'required' => 0, 'hint' => '客户类型 × 起批量/价格'],

        // ---------------- 合规与仓储（第 1 层，必填 3 项 + 选填 5 项 + 进口条件项） ----------------
        // P0-2 预包装合规（2026-12-13 上线；2026-12-20 老板拍板口径 3+）：
        //   提交审核（publish/submit=1）必填 3 项：净含量/保质期/贮存条件；
        //   选填（建议填写）5 项：产地、生产商、生产许可证号(SC)、执行标准、包装图
        //   （包装图保留「建议上传」语义：缺失不拦提交，审核端可要求补图；字段仍落库/回显/展示）；
        //   条件必填：进口单证（is_import=1 时必填）。存草稿不拦。
        //   映射：外部合规 key `storage` → ext 列 `storage_temp`；`exec_standard`/`box_spec` → 同名 ext 列。
        'box_spec'     => ['name' => '箱规', 'type' => 'text', 'grp' => 'compliance', 'required' => 0, 'hint' => '每件内装数/箱规：如 20包/件、1箱=10包（选填）'],
        'net_content'  => ['name' => '净含量', 'type' => 'text', 'grp' => 'compliance', 'required' => 1, 'rule' => 'required', 'hint' => '预包装食品必填：如 10kg / 2.5kg×4包'],
        'bar_code'     => ['name' => '69 码', 'type' => 'text', 'grp' => 'compliance', 'required' => 0, 'hint' => '13 位数字（选填；没有条码可留空，资料完整度会少 6 分）'],
        'shelf_life'   => ['name' => '保质期', 'type' => 'text', 'grp' => 'compliance', 'required' => 1, 'rule' => 'required', 'hint' => '预包装食品必填：如 12个月'],
        'storage'      => ['name' => '贮存条件', 'type' => 'enum', 'grp' => 'compliance', 'required' => 1, 'rule' => 'required',
            'options' => ['-18℃冷冻', '-25℃冷冻', '冷藏 0-4℃', '冰鲜', '常温'], 'default' => '-18℃冷冻', 'column' => 'storage_temp',
            'hint' => '预包装食品必填：如 -18℃冷冻（映射 ext.storage_temp）'],
        // 旧字段兼容：PC/旧接口仍可能读写 storage_temp；新口径统一用 storage（映射 storage_temp）
        'storage_temp' => ['name' => '储存方式/温度（旧字段兼容）', 'type' => 'enum', 'grp' => 'compliance', 'required' => 0,
            'options' => ['-18℃冷冻', '-25℃冷冻', '冷藏 0-4℃', '冰鲜', '常温'], 'default' => '-18℃冷冻',
            'hint' => '旧字段兼容；新口径请使用 storage（同映射 ext.storage_temp）'],
        'origin'       => ['name' => '产地', 'type' => 'text', 'grp' => 'compliance', 'required' => 0, 'hint' => '选填（建议填写）：省/市或国家，不阻断提交'],
        'is_import'    => ['name' => '是否进口', 'type' => 'bool', 'grp' => 'compliance', 'required' => 0, 'default' => 0],
        'producer'     => ['name' => '生产商', 'type' => 'text', 'grp' => 'compliance', 'required' => 0, 'max' => 128,
            'hint' => '选填（建议填写）：包装标签上的生产者名称，不阻断提交'],
        'license_no'   => ['name' => '生产许可证号(SC)', 'type' => 'text', 'grp' => 'compliance', 'required' => 0, 'max' => 64,
            'hint' => '选填：包装上有就填 SC 编号（如 SC10445010200123），缺失不阻断提交'],
        'exec_standard' => ['name' => '执行标准', 'type' => 'text', 'grp' => 'compliance', 'required' => 0, 'max' => 64,
            'hint' => '选填：包装标签上的执行标准，如 SB/T 10379、GB 2707'],
        'packaging_image' => ['name' => '包装图', 'type' => 'text', 'grp' => 'compliance', 'required' => 0,
            'hint' => '选填（建议上传）：包装正面标签图（图片地址，小程序端可上传）；缺失不阻断提交，审核可能要求补图'],
        'import_docs'  => ['name' => '报关单/检疫证明', 'type' => 'text', 'grp' => 'compliance', 'required' => 2,
            'trigger' => ['is_import' => 1], 'max' => 500,
            'hint' => '进口=是时必传：报关单 + 入境货物检验检疫证明（多个地址用逗号分隔）'],
        'variety'      => ['name' => '品种', 'type' => 'text', 'grp' => 'compliance', 'required' => 0],

        // ---------------- 详情 ----------------
        'content_text' => ['name' => '商品详情', 'type' => 'textarea', 'grp' => 'detail', 'required' => 0],

        // ---------------- 图片（非表字段，表单专用） ----------------
        'images_main'   => ['name' => '主图', 'type' => 'images', 'grp' => 'basic', 'required' => 1, 'max' => 3],
        'images_detail' => ['name' => '详情图', 'type' => 'images', 'grp' => 'detail', 'required' => 0, 'max' => 9],
        'images_shot'   => ['name' => '实拍图', 'type' => 'images', 'grp' => 'detail', 'required' => 0, 'max' => 3],
    ],

    // 列表列（完整 17 列；默认 10 列）
    'columns' => [
        'image'          => ['name' => '图', 'default' => 1],
        'store_name'     => ['name' => '商品名称', 'default' => 1],
        'cate'           => ['name' => '类目', 'default' => 1],
        'spec'           => ['name' => '规格', 'default' => 1],
        'price'          => ['name' => '售价', 'default' => 1],
        'cost'           => ['name' => '红线价', 'default' => 1, 'admin_only' => 0],
        'stock'          => ['name' => '库存', 'default' => 1],
        'status'         => ['name' => '状态', 'default' => 1],
        'quality'        => ['name' => '资料完整度', 'default' => 1],
        'updated_at'     => ['name' => '更新时间', 'default' => 1],
        'unit_name'      => ['name' => '单位', 'default' => 0],
        'once_min_count' => ['name' => '起批量', 'default' => 0],
        'min_price'      => ['name' => '最低批发价', 'default' => 0],
        'ot_price'       => ['name' => '市场价', 'default' => 0],
        'bar_code'       => ['name' => '69 码', 'default' => 0],
        'shelf_life'     => ['name' => '保质期', 'default' => 0],
        'origin'         => ['name' => '产地/进口', 'default' => 0],
        'merchant'       => ['name' => '商户', 'default' => 0, 'platform_only' => 1],
    ],
];
