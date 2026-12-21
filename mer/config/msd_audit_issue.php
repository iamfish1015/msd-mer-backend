<?php
// +----------------------------------------------------------------------
// | 每食达 · 商品审核 AI 助手 · Issue 字典（24 条）
// +----------------------------------------------------------------------
// | 形态：**运行真源 = 表 eb_msd_audit_issue_dict**，本文件 = 种子 + 断库兜底
// |   为什么以表为真源（二选一结论）：抽检不通过要把某一个 issue code
// |   **自动降级为「人工」**（写字典状态），配置文件在运行时不可安全回写；
// |   同时运营需要在不发版的情况下调话术/关某条规则。
// |   本文件因此只承担两件事：
// |     ① 建表时 INSERT 的种子内容（sql/01 与本文件逐字段一致）；
// |     ② 字典表缺失/读失败时的兜底（服务读不到表时用本文件，保证检测不空转）。
// |   注意：两者字段口径必须一致；改本文件必须同步 sql/01（evidence 有比对脚本）。
// |
// | 字段：
// |   code       唯一码
// |   name       中文名
// |   level      A 形式（可机器修复）/ B 可代填 / C 需整改 / D 合规资金红线
// |   owner      归属：系统 / 平台 / 商户 / 人工（谁修）
// |   field      作用字段（ext 列名或逻辑字段名）
// |   fix_action 修复动作（给运营看的一句话）
// |   detect_rule 检测规则（怎么判，给技术/审计看）
// |   tpl        话术模板（{field} {current} {suggestion} {extra} 占位）
// |   auto_pass  是否允许「绿道自动通过」（仅 A 类可为 1；运行时可被降级改写）
// |   auto_fix   是否允许规则自动修复（不调 AI、不写入禁填字段）
// |   fillable   是否属于 B 类可代填白名单（价格/供货价/SC/证照一律 0）
// |   basis      建议值来源（从标题解析 / 同商户继承 / 类目默认 / 执照库 / AI 判断）
// |   weight     扣分权重（score = 100 - Σweight，下限 0）
// |   enabled    1 启用 / 0 停用（停用不参与检测与统计）
// |
// | 红线（与 D-16 一致）：
// |   · 价格 / 供货价 / SC 许可证号 / 营业执照·证照图片 **永不 fillable**；
// |   · 24 条之外的新码必须先在此登记，禁止代码里硬编码未登记 code。
// +----------------------------------------------------------------------

return [
    // ============================ A 类：形式问题（可机器修复） ============================
    'UNIT_MISSING' => [
        'code' => 'UNIT_MISSING', 'name' => '计量单位缺失或非法', 'level' => 'A', 'owner' => '系统',
        'field' => 'unit_name',
        'fix_action' => '按类目默认单位补齐（默认「件」），不改数量口径',
        'detect_rule' => 'unit_name 为空 或 不在枚举（件/箱/袋/包/盒/瓶）内',
        'tpl' => '商品「{product_name}」未填计量单位（应在 件/箱/袋/包/盒/瓶 中选择）。',
        'auto_pass' => 1, 'auto_fix' => 1, 'fillable' => 0, 'basis' => '类目默认', 'weight' => 2, 'enabled' => 1,
    ],
    'CATE_MISMATCH' => [
        'code' => 'CATE_MISMATCH', 'name' => '类目错配或未归类', 'level' => 'A', 'owner' => '系统',
        'field' => 'cate_id',
        'fix_action' => '按类目编码/标题关键词纠正到三级叶子类目；无法唯一确定则不自动改，转人工',
        'detect_rule' => 'cate_id 不存在 / 已删除 / 挂在非叶子节点（有子类目） / 挂在「待归类」类目',
        'tpl' => '商品「{product_name}」类目「{current}」不属于可售叶子类目，请重选类目。',
        'auto_pass' => 1, 'auto_fix' => 1, 'fillable' => 0, 'basis' => '从标题解析', 'weight' => 3, 'enabled' => 1,
    ],
    'IMG_ASPECT_BAD' => [
        'code' => 'IMG_ASPECT_BAD', 'name' => '主图比例异常', 'level' => 'A', 'owner' => '商户',
        'field' => 'image',
        'fix_action' => '主图按 1:1 或 4:3 出图（宽高比 0.66~1.60 之间）',
        'detect_rule' => '主图宽高比 < 0.66 或 > 1.60（宽高由图片探针读取，失败则本条不判）',
        'tpl' => '主图比例异常（{current}），建议{fix_action}。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => 'AI 判断', 'weight' => 2, 'enabled' => 1,
    ],

    // ============================ B 类：可代填字段（平台可补，商户可撤回） ============================
    'BOX_SPEC_MISSING' => [
        'code' => 'BOX_SPEC_MISSING', 'name' => '箱规缺失', 'level' => 'B', 'owner' => '平台',
        'field' => 'box_spec',
        'fix_action' => '按标题/同商户同类商品推断箱规（如「1箱10包」）后回填',
        'detect_rule' => 'eb_meishida_product_ext.box_spec 为空',
        'tpl' => '商品「{product_name}」缺少箱规，请按包装填写每箱内装数。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 1, 'basis' => '从标题解析', 'weight' => 5, 'enabled' => 1,
    ],
    'NET_CONTENT_MISSING' => [
        'code' => 'NET_CONTENT_MISSING', 'name' => '净含量缺失', 'level' => 'B', 'owner' => '平台',
        'field' => 'net_content',
        'fix_action' => '从标题规格（1kg*10包 / 2.5kg×4包）解析净含量后回填',
        'detect_rule' => 'ext.net_content 为空（预包装食品必填）',
        'tpl' => '商品「{product_name}」缺少净含量，请按包装标注填写。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 1, 'basis' => '从标题解析', 'weight' => 5, 'enabled' => 1,
    ],
    'SHELF_LIFE_MISSING' => [
        'code' => 'SHELF_LIFE_MISSING', 'name' => '保质期缺失', 'level' => 'B', 'owner' => '平台',
        'field' => 'shelf_life',
        'fix_action' => '同商户同类商品继承；无继承时按类目默认（12 个月）并标注依据',
        'detect_rule' => 'ext.shelf_life 为空',
        'tpl' => '商品「{product_name}」缺少保质期，请按包装标注填写。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 1, 'basis' => '同商户继承', 'weight' => 5, 'enabled' => 1,
    ],
    'STORAGE_MISSING' => [
        'code' => 'STORAGE_MISSING', 'name' => '贮存条件缺失', 'level' => 'B', 'owner' => '平台',
        'field' => 'storage_temp',
        'fix_action' => '按冷链类目默认「-18℃冷冻」回填（枚举内取值）',
        'detect_rule' => 'ext.storage_temp 为空',
        'tpl' => '商品「{product_name}」缺少贮存条件，请按包装标注填写。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 1, 'basis' => '类目默认', 'weight' => 5, 'enabled' => 1,
    ],
    'ORIGIN_MISSING' => [
        'code' => 'ORIGIN_MISSING', 'name' => '产地缺失', 'level' => 'B', 'owner' => '平台',
        'field' => 'origin',
        'fix_action' => '同商户同类商品继承产地后回填；无继承不猜',
        'detect_rule' => 'ext.origin 为空',
        'tpl' => '商品「{product_name}」缺少产地，请填写省/市或国家。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 1, 'basis' => '同商户继承', 'weight' => 5, 'enabled' => 1,
    ],
    'PRODUCER_MISSING' => [
        'code' => 'PRODUCER_MISSING', 'name' => '生产商缺失', 'level' => 'B', 'owner' => '平台',
        'field' => 'producer',
        'fix_action' => '同商户已有生产商继承；否则取执照库商户主体名称',
        'detect_rule' => 'ext.producer 为空',
        'tpl' => '商品「{product_name}」缺少生产商，请按包装标签填写全称。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 1, 'basis' => '同商户继承', 'weight' => 5, 'enabled' => 1,
    ],
    'STD_MISSING' => [
        'code' => 'STD_MISSING', 'name' => '执行标准缺失', 'level' => 'B', 'owner' => '平台',
        'field' => 'exec_standard',
        'fix_action' => '同商户同类商品继承执行标准；无继承不猜（标准号必须真实）',
        'detect_rule' => 'ext.exec_standard 为空',
        'tpl' => '商品「{product_name}」缺少执行标准，请按包装标签填写标准号。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 1, 'basis' => '同商户继承', 'weight' => 5, 'enabled' => 1,
    ],
    'CATE_ATTR_MISSING' => [
        'code' => 'CATE_ATTR_MISSING', 'name' => '类目属性缺失', 'level' => 'B', 'owner' => '平台',
        'field' => 'cate_attr',
        'fix_action' => '按类目属性模板补默认值（仅补齐布尔/枚举安全默认，不编造数值）',
        'detect_rule' => '类目命中属性模板（config/attr_templates.php）且必填属性无取值',
        'tpl' => '商品「{product_name}」缺 {n} 项类目属性，请按类目要求补齐。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 1, 'basis' => '类目默认', 'weight' => 4, 'enabled' => 1,
    ],

    // ============================ C 类：需整改（图片/标题/重复/价格可疑/详情） ============================
    'IMG_MAIN_MISSING' => [
        'code' => 'IMG_MAIN_MISSING', 'name' => '主图缺失', 'level' => 'C', 'owner' => '商户',
        'field' => 'image',
        'fix_action' => '上传 1:1 白底主图（≥750×750），不得使用截图/拼图',
        'detect_rule' => 'image 为空 或 不是 http(s) 图片地址',
        'tpl' => '商品「{product_name}」没有主图，请上传 1:1 白底主图后重新提交。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => '类目默认', 'weight' => 8, 'enabled' => 1,
    ],
    'IMG_WATERMARK' => [
        'code' => 'IMG_WATERMARK', 'name' => '图片含水印/联系方式', 'level' => 'C', 'owner' => '人工',
        'field' => 'image',
        'fix_action' => '更换无水印、无手机号/微信/二维码的图片',
        'detect_rule' => '规则层不判（需像素/OCR 或视觉模型）；AI 开关开启时由视觉判断，否则人工抽查',
        'tpl' => '主图疑似含水印/联系方式，请更换无水印图片。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => 'AI 判断', 'weight' => 6, 'enabled' => 1,
    ],
    'IMG_LOW_RES' => [
        'code' => 'IMG_LOW_RES', 'name' => '图片分辨率过低', 'level' => 'C', 'owner' => '商户',
        'field' => 'image',
        'fix_action' => '重新上传长边 ≥750px 的清晰图',
        'detect_rule' => '主图短边 < 750px 或长边 < 1000px（尺寸由图片探针读取，失败则本条不判）',
        'tpl' => '主图分辨率过低（{current}），请上传长边 ≥750px 的清晰图。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => 'AI 判断', 'weight' => 6, 'enabled' => 1,
    ],
    'TITLE_TYPO' => [
        'code' => 'TITLE_TYPO', 'name' => '标题错别字/格式异常', 'level' => 'C', 'owner' => '商户',
        'field' => 'store_name',
        'fix_action' => '按错字表纠正；重复标点/全角空格/异常符号一并清理',
        'detect_rule' => '命中硬错字表（config/product_content_typo.php）/ 连续标点 / 首尾空白 / 超长',
        'tpl' => '标题「{current}」存在{extra}，请修正为「{suggestion}」。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => '从标题解析', 'weight' => 4, 'enabled' => 1,
    ],
    'DUP_PRODUCT' => [
        'code' => 'DUP_PRODUCT', 'name' => '重复铺货', 'level' => 'C', 'owner' => '商户',
        'field' => 'store_name',
        'fix_action' => '合并为 1 个链接或下架重复链接',
        'detect_rule' => '同商户下「归一化标题」或「69 码」或「主图 URL」与其它在库未删商品重复',
        'tpl' => '商品「{product_name}」与在库商品（ID {suggestion}）重复，请合并后保留 1 个链接。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => '从标题解析', 'weight' => 8, 'enabled' => 1,
    ],
    'PRICE_SUSPICIOUS' => [
        'code' => 'PRICE_SUSPICIOUS', 'name' => '价格可疑（零毛利/偏离类目均值）', 'level' => 'C', 'owner' => '人工',
        'field' => 'price',
        'fix_action' => '人工核对售价与供货价：零毛利需说明，偏离类目中位价 3 倍需核实',
        'detect_rule' => '售价 = 成本（零毛利） 或 售价 > 同类目在售中位价 ×3 / < 中位价 ÷3（样本 ≥5 才判）',
        'tpl' => '商品「{product_name}」价格可疑（{current}），请核实售价与供货价。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => 'AI 判断', 'weight' => 6, 'enabled' => 1,
    ],
    'DESC_TOO_SHORT' => [
        'code' => 'DESC_TOO_SHORT', 'name' => '商品详情过短', 'level' => 'C', 'owner' => '商户',
        'field' => 'content',
        'fix_action' => '补充规格/做法/适用场景/储存说明，正文不少于 80 字',
        'detect_rule' => '详情纯文本 < 80 字 或 卖点 < 12 字',
        'tpl' => '商品详情过短（{current}），请补充规格、做法、适用场景等信息。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => '类目默认', 'weight' => 3, 'enabled' => 1,
    ],

    // ============================ D 类：合规 / 资金红线（禁自动通过、禁代填） ============================
    'TITLE_EXAGGERATE' => [
        'code' => 'TITLE_EXAGGERATE', 'name' => '标题夸大/绝对化用语', 'level' => 'D', 'owner' => '人工',
        'field' => 'store_name',
        'fix_action' => '删除绝对化/功效/虚假宣传用语（最、第一、100%、纯天然、根治等）',
        'detect_rule' => '命中绝对化用语词表（广告法风险词）',
        'tpl' => '标题含夸大/绝对化用语（{current}），请删除后重新提交。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => '从标题解析', 'weight' => 12, 'enabled' => 1,
    ],
    'SC_MISSING' => [
        'code' => 'SC_MISSING', 'name' => 'SC 生产许可证号缺失', 'level' => 'D', 'owner' => '商户',
        'field' => 'license_no',
        'fix_action' => '商户上传包装标签并填写 SC 编号；平台不得代填（禁填字段）',
        'detect_rule' => 'ext.license_no 为空 或 不符合 SC+14 位数字格式',
        'tpl' => '商品「{product_name}」缺少生产许可证号（SC），请按包装标签填写。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => '执照库', 'weight' => 15, 'enabled' => 1,
    ],
    'LICENSE_IMAGE_MISSING' => [
        'code' => 'LICENSE_IMAGE_MISSING', 'name' => '包装/证照图缺失或非法', 'level' => 'D', 'owner' => '商户',
        'field' => 'packaging_image',
        'fix_action' => '商户上传含标签信息的包装正面图；平台不得代传（禁填字段）',
        'detect_rule' => 'ext.packaging_image 为空 或 内容不是可识别的图片地址',
        'tpl' => '商品「{product_name}」缺少包装/标签图，请上传包装正面清晰图。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => '执照库', 'weight' => 15, 'enabled' => 1,
    ],
    'SUPPLY_PRICE_MISSING' => [
        'code' => 'SUPPLY_PRICE_MISSING', 'name' => '供货价缺失', 'level' => 'D', 'owner' => '人工',
        'field' => 'cost',
        'fix_action' => '商户填写供货价/红线价；平台不得代填（禁填字段）',
        'detect_rule' => '商品级 cost ≤ 0 或 存在可见 SKU 的 cost ≤ 0',
        'tpl' => '商品「{product_name}」缺少供货价（成本价），请商户补齐后重新提交。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => '执照库', 'weight' => 15, 'enabled' => 1,
    ],
    'PRICE_BELOW_COST' => [
        'code' => 'PRICE_BELOW_COST', 'name' => '售价低于供货价（负毛利）', 'level' => 'D', 'owner' => '人工',
        'field' => 'price',
        'fix_action' => '平台人工确认负毛利或驳回调价；平台不得代填价格（禁填字段）',
        'detect_rule' => '售价 < 商品级成本 或 任一可见 SKU 售价 < 该 SKU 成本',
        'tpl' => '商品「{product_name}」售价低于供货价（{current}），需人工确认后方可通过。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => 'AI 判断', 'weight' => 15, 'enabled' => 1,
    ],
    'COMPLIANCE_INCOMPLETE' => [
        'code' => 'COMPLIANCE_INCOMPLETE', 'name' => '进口单证不全', 'level' => 'D', 'owner' => '商户',
        'field' => 'import_docs',
        'fix_action' => '补充报关单 + 入境货物检验检疫证明；平台不得代传（禁填字段）',
        'detect_rule' => 'ext.is_import=1 且 ext.import_docs 为空',
        'tpl' => '进口商品「{product_name}」缺少报关单/检疫证明，请补齐单证。',
        'auto_pass' => 0, 'auto_fix' => 0, 'fillable' => 0, 'basis' => '执照库', 'weight' => 15, 'enabled' => 1,
    ],
];

