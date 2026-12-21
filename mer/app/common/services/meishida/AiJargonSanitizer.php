<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 输出“去代码字眼”统一清洗（第一道保险）
// | 用途：模型偶尔回显内部字段名/配置键/表名/版本号/开发说明时，统一转为业务中文。
// | 边界：只清洗用户可见文本；不修改业务码值、ID、链接、金额、文件内容。
// | 说明：前端 utils/aiTextSanitize.js 为第二道保险，两侧映射保持同口径。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class AiJargonSanitizer
{
    /** 审核 AI 专用：法规/标准引用（AI 不得自由引用；命中后按规则删除/收敛） */
    const REVIEW_LAW_RE = '/(?:(?:GB|SB|NY|QB|DB|DBS|ISO|HACCP)\s*\/?\s*T?\s*\d{2,5}(?:[.\-—]\d+)*|《[^》]{2,24}》|食品安全法|广告法|消费者权益保护法|产品质量法|预包装食品标签通则|食品标签国家标准|国家标准|法规)/iu';

    /** 审核 AI 专用：选填/建议项（缺失不阻断通过；风险里不得出现，建议里须标“选填”） */
    const REVIEW_OPTIONAL_RE = '/箱规|每件内装数|生产许可证|(?<![A-Za-z])SC(?![A-Za-z])|执行标准|包装图|包装图片|商品条码|条形码|69\s*码|产地证明/iu';

    /** 审核 AI 专用：风味/口味/风格词（不得据此推断虚假宣传或要求佐证） */
    const REVIEW_FLAVOR_RE = '/奥尔良|日式|韩式|泰式|香辣|麻辣|藤椒|孜然|原味|五香|黑椒|番茄|芝士|奶油|风味|口味/iu';

    /** 审核 AI 专用：与风味词同现即视为无依据推断的怀疑词 */
    const REVIEW_FLAVOR_SUSPICION_RE = '/虚假|误导|夸大|佐证|真实添加|违规|违法|宣传|不符|存疑|风险|核实|证明|举证|依据|标签|未说明|未标注|未注明|未体现|一致|核对|添加/iu';

    /** 审核 AI 专用：绝对化/医疗用语（仅这类可提示人工核对宣传用语，且不引法规；避免把“最低成本价”误判为“最”） */
    const REVIEW_ABSOLUTE_RE = '/最好|最佳|最高级|最高|最低价|最便宜|最实惠|最新鲜|最优质|最大|最多|最强|最安全|最健康|第一品牌|第一名|全国第一|行业第一|100\s*%|百分百|无添加|零添加|纯天然|治疗|根治|国家级|顶级|唯一|首选/iu';

    /** 审核 AI 专用：平台规则未要求的“举证/证明/细化”要求（产地证明、备案凭证、工艺说明、授权文件等） */
    const REVIEW_UNGROUNDED_RE = '/产地证明|产地备案|备案凭证|供货协议|授权证明|授权文件|工艺说明|工艺来源|口味来源|风味来源|配方来源|配料佐证|真实添加|佐证|举证/iu';

    /** 括号里可能出现的内部字段/代码词（用于去重：箱规（box_spec）→ 箱规） */
    const PAREN_KEYS = 'box_spec|shelf_life|storage_temp|exec_standard|frozen_attrs|custom_specs|bar_code|net_content|'
        . 'product_id|mer_id|mer_name|store_name|store_info|audit_status|is_del|is_show|quality_score|price_risk|'
        . 'is_import|license_no|reject_reason|slider_image|compliance|frozen|sku_count|sku|spu|uid|ext|'
        . 'msd_[a-z0-9_]+|eb_[a-z0-9_]+|role\s*2\d|[a-z][a-z0-9]*(?:_[a-z0-9]+)+';

    /** 中文开发说明/技术词 → 业务表达（顺序敏感） */
    const PHRASES = [
        ['/未匹配到具体字段/u', '未匹配到具体项目'],
        ['/未找到对应表单字段/u', '未找到对应表单项'],
        ['/该建议未匹配到可回填字段/u', '该建议未匹配到可回填内容'],
        ['/没有可回填的草稿字段/u', '没有可回填的草稿内容'],
        ['/未能回填任何字段/u', '未能回填任何内容'],
        ['/未回填任何字段/u', '未回填任何内容'],
        ['/当前页面不支持回填该字段/u', '当前页面不支持自动填入该项'],
        ['/该草稿字段不支持回填/u', '该草稿内容不支持自动填入'],
        ['/当前草稿字段不支持回填/u', '当前草稿内容不支持自动填入'],
        ['/未检测到字段修改/u', '未检测到内容修改'],
        ['/字段名/u', '项目名称'],
        ['/该字段/u', '该项'],
        ['/此字段/u', '此项'],
        ['/字段为空/u', '未填写'],
        ['/以下字段/u', '以下内容'],
        ['/字段/u', ''],
        ['/无可见\s*SKU/iu', '暂无可售规格'],
        ['/可见\s*SKU/iu', '可售规格'],
        ['/无\s*SKU/iu', '无规格'],
        ['/规格\s*[、\/]\s*SKU/iu', '规格明细'],
        ['/SKU\s*[、\/]\s*规格/iu', '规格明细'],
        ['/历史骨架/u', '历史数据'],
        ['/内部清理/u', '清理历史数据'],
        ['/服务端校验/u', '系统校验'],
        ['/后端校验/u', '系统校验'],
        ['/后端/u', '系统'],
        ['/服务端/u', '系统'],
        ['/接口权限/u', '页面权限'],
        ['/接口未返回/u', '系统暂未返回'],
        ['/接口升级窗口内/u', '系统升级期间'],
        ['/通过接口会/u', '通过时会'],
        ['/页面\s*\/\s*接口/u', '页面 / 功能'],
        ['/接口可用/u', '功能可用'],
        ['/接口不可用/u', '功能不可用'],
        ['/接口/u', '功能'],
        ['/前端不展示/u', '商城不展示'],
        ['/前端/u', '页面'],
        ['/超管/u', '平台管理员'],
        ['/平台平台管理员/u', '平台管理员'],
        ['/权限节点/u', '权限'],
        ['/灰度范围/u', '开放范围'],
        ['/灰度/u', '开放范围'],
        ['/配置项/u', '设置项'],
        ['/(?:配置项|配置)\s*(?:msd|eb)_[a-z0-9_]+\s*=\s*[-\w]+/iu', '相关设置'],
        ['/\b(?:msd|eb)_[a-z0-9_]+\s*=\s*[-\w]+/iu', '相关设置'],
        ['/设置项\s*相关设置/u', '相关设置'],
        ['/配置键/u', '设置项'],
        ['/数据表/u', '数据'],
        ['/表名/u', '名称'],
        ['/主键/u', '编码'],
        ['/枚举/u', '选项'],
        ['/不写库/u', '不保存'],
        ['/落库/u', '保存'],
        ['/写库/u', '保存'],
        ['/落记录/u', '记录'],
        ['/幂等/u', '防重复'],
        ['/联调/u', '对接'],
        ['/路由/u', '页面'],
        ['/组件/u', '模块'],
        ['/安装脚本/u', '初始化配置'],
        ['/脚本/u', '程序'],
        ['/部署/u', '配置'],
        ['/在测试环境/u', '在小范围'],
        ['/测试环境/u', '小范围'],
        ['/数据库/u', '系统数据'],
        ['/支付回调/u', '支付结果通知'],
        ['/回调/u', '结果通知'],
        ['/缓存/u', '最近结果'],
        ['/降级通道/u', '规则建议'],
        ['/规则降级/u', '规则建议'],
        ['/降级/u', '规则建议'],
        ['/追踪号/u', '本次编号'],
        ['/分润新规则规则/u', '分润新规则'],
        ['/source\s*=\s*[a-z_]+/iu', ''],
    ];

    /** 内部字段/代码词 → 业务中文（顺序敏感：长词在前） */
    // 注：英文键边界用 (?<![A-Za-z0-9_]) / (?![A-Za-z0-9_]) 而非 \b——
    //     PHP PCRE 在 /u 模式下中文紧邻英文键（如“填写完整box_spec字段”）时 \b 不成立，会漏清洗。
    const TOKENS = [
        ['/(?<![A-Za-z0-9_])box_spec(?![A-Za-z0-9_])/iu', '箱规'],
        ['/(?<![A-Za-z0-9_])shelf_life(?![A-Za-z0-9_])/iu', '保质期'],
        ['/(?<![A-Za-z0-9_])storage_temp(?![A-Za-z0-9_])/iu', '贮存条件'],
        ['/(?<![A-Za-z0-9_])exec_standard(?![A-Za-z0-9_])/iu', '执行标准'],
        ['/(?<![A-Za-z0-9_])frozen_attrs(?![A-Za-z0-9_])/iu', '商品属性'],
        ['/(?<![A-Za-z0-9_])custom_specs(?![A-Za-z0-9_])/iu', '自定义规格'],
        ['/(?<![A-Za-z0-9_])bar_code(?![A-Za-z0-9_])/iu', '商品条码'],
        ['/(?<![A-Za-z0-9_])net_content(?![A-Za-z0-9_])/iu', '净含量'],
        ['/(?<![A-Za-z0-9_])product_id(?![A-Za-z0-9_])/iu', '商品编号'],
        ['/(?<![A-Za-z0-9_])mer_id(?![A-Za-z0-9_])/iu', '商户编号'],
        ['/(?<![A-Za-z0-9_])mer_name(?![A-Za-z0-9_])/iu', '商户名称'],
        ['/(?<![A-Za-z0-9_])store_name(?![A-Za-z0-9_])/iu', '商品名称'],
        ['/(?<![A-Za-z0-9_])store_info(?![A-Za-z0-9_])/iu', '卖点简介'],
        ['/(?<![A-Za-z0-9_])audit_status(?![A-Za-z0-9_])/iu', '审核状态'],
        ['/(?<![A-Za-z0-9_])is_del(?![A-Za-z0-9_])/iu', '删除状态'],
        ['/(?<![A-Za-z0-9_])is_show(?![A-Za-z0-9_])/iu', '上架状态'],
        ['/(?<![A-Za-z0-9_])quality_score(?![A-Za-z0-9_])/iu', '质量分'],
        ['/(?<![A-Za-z0-9_])price_risk(?![A-Za-z0-9_])/iu', '价格风险'],
        ['/(?<![A-Za-z0-9_])is_import(?![A-Za-z0-9_])/iu', '是否进口'],
        ['/(?<![A-Za-z0-9_])license_no(?![A-Za-z0-9_])/iu', '生产许可证号'],
        ['/(?<![A-Za-z0-9_])reject_reason(?![A-Za-z0-9_])/iu', '驳回原因'],
        ['/(?<![A-Za-z0-9_])slider_image(?![A-Za-z0-9_])/iu', '商品图片'],
        ['/(?<![A-Za-z0-9_])sku_count(?![A-Za-z0-9_])/iu', '规格数量'],
        ['/(?<![A-Za-z0-9_])compliance(?![A-Za-z0-9_])/iu', '包装合规信息'],
        ['/(?<![A-Za-z0-9_])frozen(?![A-Za-z0-9_])/iu', '商品属性'],
        ['/(?<![A-Za-z0-9_])sku(?![A-Za-z0-9_])/iu', '规格'],
        ['/(?<![A-Za-z0-9_])spu(?![A-Za-z0-9_])/iu', '商品'],
        ['/(?<![A-Za-z0-9_])uid(?![A-Za-z0-9_])/iu', '用户编号'],
        ['/(?<![A-Za-z0-9_])ext(?![A-Za-z0-9_])/iu', '补充信息'],
        ['/(?<![A-Za-z0-9_])userId(?![A-Za-z0-9_])/iu', '用户编号'],
        ['/(?<![A-Za-z0-9_])merchantId(?![A-Za-z0-9_])/iu', '商户编号'],
        ['/(?<![A-Za-z0-9_])productId(?![A-Za-z0-9_])/iu', '商品编号'],
        ['/(?<![A-Za-z0-9_])roleId(?![A-Za-z0-9_])/iu', '角色编号'],
        ['/(?<![A-Za-z0-9_])orderId(?![A-Za-z0-9_])/iu', '订单编号'],
        ['/(?<![A-Za-z0-9_])applyId(?![A-Za-z0-9_])/iu', '申请编号'],
        ['/(?<![A-Za-z0-9_])storeId(?![A-Za-z0-9_])/iu', '门店编号'],
        ['/(?<![A-Za-z0-9_])itemId(?![A-Za-z0-9_])/iu', '条目编号'],
        ['/分润\s*V2\s*规则(?:配置)?/u', '分润新规则'],
        ['/分润\s*V2/u', '分润新规则'],
        ['/(?<![A-Za-z0-9_])V2\s*引擎(?![A-Za-z0-9_])/u', '新版分润引擎'],
        ['/(?<![A-Za-z0-9_])V2\s*规则/u', '新版规则'],
        ['/v3\s*二级分类/u', '新分类'],
        ['/v3\s*分类/u', '新分类'],
        ['/(?<![A-Za-z0-9_])(?:V2|v3|B2|B3)(?![A-Za-z0-9_])/u', '新版'],
        ['/(?<![A-Za-z0-9_])Wave\s*\d(?![A-Za-z0-9_])/iu', '新版'],
        ['/(?<![A-Za-z0-9_])legacy(?![A-Za-z0-9_])/iu', '旧版'],
        ['/(?<![A-Za-z0-9_])JSON(?![A-Za-z0-9_])/u', '数据'],
        ['/(?<![A-Za-z0-9_])DDL(?![A-Za-z0-9_])/u', '数据结构'],
        ['/(?<![A-Za-z0-9_])SQL(?![A-Za-z0-9_])/u', '数据查询'],
        ['/(?<![A-Za-z0-9_])API(?![A-Za-z0-9_])/u', '功能'],
        ['/(?<![A-Za-z0-9_])URL(?![A-Za-z0-9_])/u', '链接'],
    ];

    const LIST_KEYS = [
        'items' => true, 'risks' => true, 'warnings' => true, 'findings' => true, 'steps' => true,
        'where' => true, 'fields' => true, 'faq' => true, 'suggested_questions' => true,
        'return_items' => true, 'confirm_items' => true, 'checklist' => true, 'causes' => true,
        'reasons' => true, 'basis' => true, 'checks' => true, 'risks' => true,
    ];

    /** cleanOutcome 中保持原样的机器字段（码值/ID/路径/数据行），避免清洗误伤 */
    const SKIP_KEYS = [
        'trace_id' => true, 'traceId' => true, 'task' => true, 'mode' => true, 'page' => true, 'page_key' => true,
        'field' => true, 'suggested_value' => true, 'apply_path' => true, 'apply_paths' => true, 'apply_to' => true,
        'applyPath' => true, 'applyTo' => true, 'code' => true, 'key' => true, 'id' => true, 'link' => true,
        'url' => true, 'status' => true, 'type' => true, 'level' => true, 'provider' => true,
        'model' => true, 'prompt_version' => true, 'rule_version' => true, 'template_version' => true,
        'disclaimer' => true, 'csv' => true, 'filename' => true, 'mime' => true,
        'evidence_refs' => true, 'ref' => true, 'rows' => true, 'header' => true, 'stats' => true,
        'facts_summary' => true, 'factsSummary' => true, 'engineMode' => true, 'engine_mode' => true,
        'v2Enabled' => true, 'v2_enabled' => true, 'overrides' => true, 'source' => true, 'score' => true,
        'group' => true, 'template_id' => true, 'verdict' => true, 'suggested_action' => true, 'meta' => true,
        'assist_id' => true, 'confidence' => true, 'cached' => true, 'degraded' => true, 'hard_fail' => true,
        'ocr_ok' => true, 'license_checked' => true, 'manual_review' => true, 'domain' => true, 'scene' => true,
        'degraded_reason' => true, 'degradedReason' => true, 'fallback_reason' => true, 'fallbackReason' => true,
        'rate_limited' => true, 'model_called' => true, 'is_cached' => true, 'audit_id' => true, 'task_log_id' => true,
    ];

    /** UTF-8 安全截断 */
    public static function uCut($text, $max)
    {
        $text = (string)$text;
        if ($max <= 0 || $text === '') return $text;
        if (function_exists('mb_substr')) return mb_substr($text, 0, $max, 'UTF-8');
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return $chars === false ? substr($text, 0, $max) : implode('', array_slice($chars, 0, $max));
    }

    public static function uLen($text)
    {
        $text = (string)$text;
        if ($text === '') return 0;
        if (function_exists('mb_strlen')) return mb_strlen($text, 'UTF-8');
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return $chars === false ? strlen($text) : count($chars);
    }

    /**
     * 去掉 AI 文本开头自带的序号/项目符号（1. / 1、/（1）/ ① / - / •），
     * 避免前端统一编号后出现 “1. 1. …”。不误伤 1.5kg / 12.5元 等数值。
     */
    public static function stripListPrefix($text)
    {
        $s = trim((string)$text);
        if ($s === '') return '';
        $re = '/^(?:\d{1,2}\s*[.、．)）](?:\s+(?=[\x{4e00}-\x{9fff}A-Za-z0-9])|\s*(?=[\x{4e00}-\x{9fff}A-Za-z]))|[（(]\s*\d{1,2}\s*[)）]\s*|[\x{2460}-\x{2473}]\s*|[-*•·●○▪◦]\s*)/u';
        for ($i = 0; $i < 2; $i++) {
            $next = preg_replace($re, '', $s);
            if ($next === null || $next === $s) break;
            $s = trim($next);
        }
        return $s;
    }

    /** 清洗一段 AI 生成文本（不含编号剥离） */
    public static function cleanText($text, $max = 0)
    {
        if (is_array($text) || is_object($text)) return '';
        $s = trim((string)$text);
        if ($s === '') return '';
        // 1) 去代码围栏/反引号
        $s = preg_replace('/```[a-zA-Z0-9_-]*\s*/', '', $s);
        $s = str_replace('```', '', (string)$s);
        $s = str_replace('`', '', $s);
        // 2) 去链接、中文业务词后括号里的内部字段名、key（中文）重复
        $s = preg_replace('~https?://[^\s，。；、）)]+~iu', '链接', $s);
        $s = preg_replace('~[（(]\s*(?:' . self::PAREN_KEYS . ')\s*(?:字段)?\s*[)）]~iu', '', $s);
        $s = preg_replace('~(?<![A-Za-z0-9_])(?:' . self::PAREN_KEYS . ')\s*[（(]\s*([\x{4e00}-\x{9fff}][^）)]{0,20})\s*[)）]~iu', '$1', $s);
        // 3) 去代码路径 / SQL 文件 / 配置赋值 / 状态码
        $s = preg_replace('/\b(?:backend|frontend)\/[\w.\/-]+/iu', '相关配置', $s);
        $s = preg_replace('/\b[\w.\/-]+\.(?:sql|php|vue|ts|js)\b/iu', '相关配置', $s);
        $s = preg_replace('/[（(]\s*(?:status|is_show|is_del|audit_status|pay_status|refund_status|license_checked|gap_deduct_enabled)\s*=\s*[-\w]+\s*[)）]/iu', '', $s);
        $s = preg_replace('/[（(]\s*=\s*[-\w]+\s*[)）]/u', '', $s);
        $s = preg_replace('/\b(?:status|is_show|is_del|audit_status|pay_status|refund_status|license_checked|gap_deduct_enabled)\s*=\s*[-\w]+/iu', '对应状态', $s);
        // 4) 短语规则
        foreach (self::PHRASES as $rule) {
            $next = preg_replace($rule[0], $rule[1], $s);
            if ($next !== null) $s = $next;
        }
        // 5) 内部字段/代码词映射
        foreach (self::TOKENS as $rule) {
            $next = preg_replace($rule[0], $rule[1], $s);
            if ($next !== null) $s = $next;
        }
        // 6) 残留 snake_case 标识
        $s = preg_replace('/(?<![A-Za-z0-9_])[a-z][a-z0-9]*(?:_[a-z0-9]+)+(?![A-Za-z0-9_])/u', '相关项', $s);
        // 7) 收尾：补“请”、去多余空格
        $s = preg_replace('/(^|[，。；：]\s*)填写完整/u', '$1请填写完整', (string)$s);
        $s = preg_replace('/[（(]\s*[)）]/u', '', (string)$s);
        $s = preg_replace('/([\x{4e00}-\x{9fff}])\s+(?=[\x{4e00}-\x{9fff}])/u', '$1', (string)$s);
        $s = preg_replace('/([\x{4e00}-\x{9fff}])\s+([，。；：、！？）])/u', '$1$2', (string)$s);
        $s = preg_replace('/（\s+/u', '（', (string)$s);
        $s = preg_replace('/\s+([）】」])/u', '$1', (string)$s);
        $s = preg_replace('/\s{2,}/u', ' ', (string)$s);
        $s = preg_replace('/\s+([，。；：、！？])/u', '$1', (string)$s);
        $s = trim((string)$s);
        if ($max > 0) $s = self::uCut($s, $max);
        return $s;
    }

    /**
     * 清洗字符串数组（风险提示/修改建议等）：先去自带编号/项目符号，再清洗，空项过滤，最多 $max 条。
     */
    public static function cleanList($list, $max = 8)
    {
        if ($list === null || $list === '') return [];
        if (!is_array($list)) $list = [$list];
        $out = [];
        foreach ($list as $item) {
            if (is_array($item)) {
                $item = $item['text'] ?? ($item['message'] ?? ($item['title'] ?? ($item['content'] ?? '')));
            }
            if (!is_scalar($item)) continue;
            $t = self::cleanText(self::stripListPrefix((string)$item));
            if ($t === '') continue;
            $out[] = $t;
            if ($max > 0 && count($out) >= $max) break;
        }
        return $out;
    }

    // ==================================================================
    // 审核 AI（P0-2）：风险提示 / 修改建议 专用清洗 + 口径收敛
    //  - 去掉 AI 自带编号/项目符号，空项过滤、去重、最多 $limit 条（由前端统一重排 1. 2. 3. 4.）；
    //  - 不得输出分数/结论/通过/驳回/需补充；不自由引用法规；
    //  - 选填项不得写成“必需/必须/风险”；图片只评数量、不判断图片内容；风味词不作虚假宣传推断；
    //  - 风险提示只保留“规则体检之外、有依据的文本核对点”；不实规则项直接丢弃；
    //  - 修改建议改成可执行话术（建议补充/建议规范…），选填/图片建议标注“选填/不阻断通过”。
    // ==================================================================

    /**
     * 清洗审核 AI 的列表（风险提示/修改建议）。
     * @param array $list     模型输出的数组（字符串或对象）
     * @param bool  $isRisk   true=风险提示；false=修改建议
     * @param int   $limit    最多保留条数（默认 8）
     * @param array $ruleCheck 规则体检结果（预留：与规则卡对齐时可用于去重）
     * @return string[]
     */
    public static function cleanReviewList($list, bool $isRisk, int $limit = 8, array $ruleCheck = []): array
    {
        if ($list === null || $list === '') return [];
        if (!is_array($list)) $list = [$list];
        $out = [];
        $seen = [];
        foreach ($list as $item) {
            if (is_array($item)) {
                $item = $item['text'] ?? ($item['message'] ?? ($item['title'] ?? ($item['content'] ?? '')));
            }
            if (!is_scalar($item)) continue;
            $t = self::cleanReviewItem((string)$item, $isRisk, $ruleCheck);
            if ($t === '') continue;
            $k = preg_replace('/\s+/u', '', $t);
            if ($k === '' || isset($seen[$k])) continue;
            $seen[$k] = true;
            $out[] = $t;
            if ($limit > 0 && count($out) >= $limit) break;
        }
        return $out;
    }

    /**
     * 清洗审核 AI 的单条风险/建议；返回 '' 表示该条不展示（不实规则/越权/法规引用等）。
     */
    public static function cleanReviewItem($text, bool $isRisk, array $ruleCheck = []): string
    {
        $s = trim((string)$text);
        if ($s === '') return '';
        $s = self::cleanText(self::stripListPrefix($s));
        if ($s === '') return '';

        // 1) 去掉评分/结论/通过驳回等结论性字样（AI 只给建议，不再下结论）
        $s = preg_replace('/^\s*\d{1,3}\s*分[，,。；;：:\s]*/u', '', (string)$s);
        $s = preg_replace('/(?:AI\s*)?(?:综合|建议|参考)?(?:评分|得分|建议分)\s*[:：]?\s*\d{1,3}\s*分?/iu', '', $s);
        $s = preg_replace('/(?:AI\s*)?结论\s*[:：是为]\s*[^。；，,]*[。；，,]?/u', '', (string)$s);
        $s = preg_replace('/(?:^|[，。；：\s])(?:需补充|需整改|建议驳回|建议通过|应驳回|应通过)(?=[，。；：\s]|$)/u', '$1', (string)$s);
        $s = preg_replace('/(?:建议|应当|应|请)(?:直接)?(?:驳回|通过)(?:该商品|商品|上架|审核)?/u', '', (string)$s);
        $s = trim((string)$s);
        if ($s === '') return '';

        // 2) 法规/标准引用：AI 不自由引用；风险条目引用法规且非绝对化用语 → 整条不展示；建议条目删掉引用片段
        $hasLaw = (bool)preg_match(self::REVIEW_LAW_RE, $s);
        if ($hasLaw) {
            $s = self::stripLawCitations($s);
            if ($s === '') return '';
            if ($isRisk && !preg_match(self::REVIEW_ABSOLUTE_RE, $s)) return '';
        }

        // 3) 风味/口味推断（奥尔良/日式/麻辣…）：不得据此认定虚假宣传或要求佐证
        if (preg_match(self::REVIEW_FLAVOR_RE, $s) && preg_match(self::REVIEW_FLAVOR_SUSPICION_RE, $s)) return '';

        // 4) 能力边界：未识图 → 不得判断图片内容/清晰度/真实性；未读证照 → 不得声称已核对
        if (preg_match('/图片|主图|图集|实拍|照片/u', $s) && preg_match('/模糊|不清晰|看不清|盗图|与实物不符|内容不符|不真实|真实性|疑似|侵权|拍摄质量/u', $s)) return '';

        // 4.1) 无依据的举证/证明/细化/警示语要求（平台规则未要求，不得作为风险或整改项）
        if (preg_match(self::REVIEW_UNGROUNDED_RE, $s)) return '';
        if (preg_match('/产地[^。；]{0,28}(详细地址|区县|县级|县级行政区|精确至|精确到|具体地址|具体到县|细化|镇|街道|生产地址|溯源|规范表述|地级市|省\s*\+)/u', $s)) return '';
        if (preg_match('/(?:贮存条件|储存条件)[^。；]{0,16}(警示|提示语|严禁)/u', $s)) return '';
        // 4.2) 标点/全半角/错别字等吹毛求疵项：非平台规则，不作风险或整改要求
        if (preg_match('/全角|半角|短横线|错别字|标点符号/u', $s)) return '';

        // 5) 风险提示：不收“不实规则/越权/优化建议”类
        if ($isRisk) {
            // 5.1 选填项（箱规/SC/执行标准/包装图/条码/69码/产地证明）缺失不得列为风险
            if (preg_match(self::REVIEW_OPTIONAL_RE, $s)) return '';
            // 5.2 图片数量（仅数量，不阻断）不得列为风险
            if (preg_match('/图片|主图|图集/u', $s) && preg_match('/数量|不足|过少|至少|不少于|[≥>]\s*\d|仅\s*\d+\s*张|\d+\s*张/u', $s)) return '';
            // 5.3 非平台规则的格式/写法/细化类不得列为风险（净含量写法、产地细化、贮存警示语、标题长度等）
            if (preg_match('/(净含量|箱规|贮存条件|储存条件|产地|标题|商品名称|详情)[^。；]{0,14}(不规范|格式|写法|表述|过长|太长|未细化|易歧义|易引发|未注明|未说明|全角|半角|减号|短横线|标点)/u', $s)) return '';
            // 5.4 纯建议/优化措辞不放进风险
            if (preg_match('/^(?:建议|可优化|可补充|待补充|待完善)/u', $s)) return '';
            // 5.5 数量换算/净含量与标题是否一致：AI 不自行推算，风险不做断言（改由建议里“请核对”）
            if (preg_match('/净含量|箱规|克重|包数|数量级|计量/u', $s) && preg_match('/不一致|矛盾|不符|换算|逻辑/u', $s)) return '';
        }

        // 5.6 成本口径：规则体检未判“缺成本”时，不得断言成本未填/缺成本/待补录（商品供货价可能已填，如 #531 cost=133）
        if (preg_match('/缺成本|缺少?最低成本价|未填成本|补录最低成本价|补录成本|补填(?:最低)?成本|补充最低成本价|成本价?(?:未填|未填写|待补录|缺失|未补录|待补)/u', $s)) {
            $costBlocked = false;
            foreach ((array)($ruleCheck['blocks'] ?? []) as $b) {
                if (is_array($b) && ($b['key'] ?? '') === 'cost') $costBlocked = true;
            }
            $ruleKnown = !empty($ruleCheck['summary']) || !empty($ruleCheck['blocks']);
            if ($ruleKnown && !$costBlocked) {
                if ($isRisk) return '';
                $s = '建议补齐可售规格后，为各规格填写最低成本价（商品供货价已填；无可见规格，暂无法核对可售规格成本，请人工核对）';
            }
        }

        // 6) 绝对化/医疗用语：提示人工核对，不引法规
        if (preg_match(self::REVIEW_ABSOLUTE_RE, $s) && !preg_match('/核对/u', $s)) {
            $s = self::trimTailPunct($s) . '，请人工核对宣传用语是否合规';
        }
        // 6.1) 数量换算类（净含量/箱规/克重/包数）：AI 不自行推算，只提示人工核对
        if ($isRisk && preg_match('/净含量|箱规|克重|包数|数量级|计量/u', $s)
            && preg_match('/不一致|矛盾|不符|换算|易引发|易造成/u', $s) && !preg_match('/核对/u', $s)) {
            $s = self::trimTailPunct($s) . '，请人工核对';
        }
        // 6.2) 不复述“商品详情 N 字”等原始统计数字
        $s = preg_replace('/商品详情\s*\d+\s*字[，,、]?\s*/u', '商品详情', (string)$s);

        // 7) 措辞收敛：必须/必需 → 建议；需+动词 → 建议；填写完整/补全/补齐 → 建议补充；至少 N 张 → N 张左右
        $s = preg_replace('/必须|必需/u', '建议', $s);
        $s = preg_replace('/(?<!不)(?:需要|需)(?=填写|补充|上传|提供|完善|补齐|补传|规范|注明|标注|提供)/u', '建议', (string)$s);
        $s = preg_replace('/(?:请)?(?:填写完整|补全|补齐)/u', '建议补充', (string)$s);
        $s = preg_replace_callback('/至少\s*(\d+)\s*张/u', function ($m) {
            $n = (int)$m[1];
            return ($n > 3 ? 3 : $n) . '张左右';
        }, (string)$s);
        $s = preg_replace_callback('/不少于\s*(\d+)\s*张/u', function ($m) {
            $n = (int)$m[1];
            return ($n > 3 ? 3 : $n) . '张左右';
        }, (string)$s);
        $s = preg_replace('/需\s*[≥>]\s*\d+\s*张/u', '建议补充实拍图', (string)$s);
        $s = trim((string)$s);
        if ($s === '') return '';

        // 8) 修改建议：统一“建议…”句式；选填项/图片数量加“选填/不阻断通过”限定（仅在确实不阻断时）
        if (!$isRisk) {
            // 包装图：去掉“链接/直链/jpg/png 格式”等技术说法，统一为人话（选填，不阻断通过）
            if (preg_match('/包装图/u', $s) && preg_match('/链接|直链|jpg|jpeg|png|webp|格式|URL|地址/iu', $s)) {
                $s = '建议补传清晰的包装图实拍照片（选填，不阻断通过）';
            }
            // 生产商等企业名示例：不编造真实企业名 → 用占位示例
            if (strpos($s, 'XX食品有限公司') === false) {
                $s = preg_replace('/(?:如|例如)[：:，,]?\s*[‘\'"“]?[\x{4e00}-\x{9fff}A-Za-z0-9（）()]{2,30}(?:股份有限公司|有限责任公司|有限公司|食品厂|加工厂|集团)[’\'"”]?/u', '如“XX食品有限公司”（以包装标签为准）', (string)$s);
            }
            // 不编造标准号/法规编号示例
            $s = preg_replace('/(?:如|例如)[：:，,]?\s*[‘\'"“]?\s*(?:GB|SB|NY|QB|DB|DBS|ISO|HACCP)\s*\/?\s*T?\s*\d{2,5}(?:[.\-—]\d+)*[’\'"”]?(?:\s*或企业标准号)?/iu', '以包装标签标注为准', (string)$s);
            if (!preg_match('/^(?:建议|可|请|若|如|不)/u', $s) && !preg_match('/^.{0,8}建议/u', $s)) {
                $s = '建议' . $s;
            }
            $isPackItem = (bool)preg_match('/包装图/u', $s);
            $isImageItem = !$isPackItem && (bool)preg_match('/图片|主图|图集|实拍|照片/u', $s);
            $aboutOptional = $isPackItem || (bool)preg_match('/(?:补充|填写|完善|上传|规范|核实|补录|提供|添加)[^，。；]{0,10}(?:箱规|每件内装数|生产许可证|SC|执行标准|商品条码|条形码|69码)/u', $s);
            // 主图缺失属于阻断项：此时“上传主图/图片”是必须项，不得标“不阻断通过”
            $imageBlocked = false;
            foreach ((array)($ruleCheck['blocks'] ?? []) as $b) {
                if (is_array($b) && ($b['key'] ?? '') === 'image') $imageBlocked = true;
            }
            if (!$imageBlocked && preg_match('/缺少主图|主图缺失|无主图|没有主图/u', $s)) $imageBlocked = true;
            if ($isImageItem) {
                if (!$imageBlocked && preg_match('/\d+\s*张/u', $s) && !preg_match('/不阻断/u', $s)) {
                    $s = self::trimTailPunct($s) . '（不阻断通过）';
                }
            } elseif ($aboutOptional && !preg_match('/选填|不阻断/u', $s)) {
                $s = self::trimTailPunct($s) . '（选填，不阻断通过）';
            }
        }

        // 9) 去自我指涉/代码词收尾
        $s = preg_replace('/(?<![A-Za-z])(?:AI|人工智能|大模型|模型)(?![A-Za-z])\s*(?:初审|审核|判断|建议)?\s*[:：]?/iu', '', (string)$s);
        $s = preg_replace('/建议建议/u', '建议', (string)$s);
        $s = preg_replace('/建议(补充|填写|上传|提供|补录|添加|完善|核实|规范)的/u', '建议$1', (string)$s);
        $s = self::cleanText((string)$s);
        $s = preg_replace('/^[，。；：、,.;:\s]+/u', '', (string)$s);
        $s = preg_replace('/[，、；：,;:\s]+$/u', '', (string)$s);
        return trim((string)$s);
    }

    /** 去掉句尾标点/空白（用正则而非 rtrim 字符表，避免多字节字符被按字节截断） */
    public static function trimTailPunct($text): string
    {
        return trim((string)preg_replace('/[，。；;、,：:\s]+$/u', '', (string)$text));
    }

    /** 去掉法规/标准引用片段（用于修改建议；风险条目命中后按 cleanReviewItem 规则处理） */
    public static function stripLawCitations($text): string
    {
        $s = (string)$text;
        $s = preg_replace('/[（(][^）)]*(?:GB\s*\/?\s*T?\s*\d|《[^》]+》|食品安全法|广告法|国家标准|法规)[^）)]*[）)]/iu', '', (string)$s);
        $s = preg_replace('/(?:依据|根据|按照|参照|符合|不符合|违反|执行)?\s*(?:(?:GB|SB|NY|QB|DB|DBS|ISO|HACCP)\s*\/?\s*T?\s*\d{2,5}(?:[.\-—]\d+)*|《[^》]{2,24}》|食品安全法|广告法|消费者权益保护法|产品质量法|预包装食品标签通则|食品标签国家标准|国家标准|法规)(?:的|中|第[^，。；,]*条)?(?:规定|要求|标准|相关要求)?[，,、；;：:]?\s*/iu', '', (string)$s);
        $s = preg_replace('/\s*(?:违反|不符合)(?:国家|相关)?(?:规定|要求|标准)?\s*$/u', '', (string)$s);
        return trim((string)preg_replace('/^[，。；：、,.;:\s]+|[，、；,;：:\s]+$/u', '', (string)$s));
    }

    /**
     * 清洗 AI 结果结构（网关统一出口用）：只改展示文本，机器字段/数据行保持原样。
     * 列表字段（items/risks/checklist 等）内的文本会先剥离自带编号，便于前端统一重排。
     */
    public static function cleanOutcome($data)
    {
        return self::walkOutcome($data, '', false);
    }

    private static function walkOutcome($v, $key, $inList)
    {
        if (is_string($v)) {
            return self::cleanText($inList ? self::stripListPrefix($v) : $v);
        }
        if (!is_array($v)) return $v;
        $isSeq = array_keys($v) === range(0, count($v) - 1);
        if ($isSeq) {
            $out = [];
            foreach ($v as $item) {
                $out[] = self::walkOutcome($item, $key, $inList || isset(self::LIST_KEYS[$key]));
            }
            return $out;
        }
        $out = [];
        foreach ($v as $k => $val) {
            if (isset(self::SKIP_KEYS[$k])) {
                $out[$k] = $val;
                continue;
            }
            $out[$k] = self::walkOutcome($val, (string)$k, $inList);
        }
        return $out;
    }

    /** 清洗错误/降级提示（避免把配置键/内部码暴露给用户） */
    public static function cleanError($text)
    {
        return self::cleanText($text);
    }

    /** 追加给所有 AI 任务的输出规范（由 AiGateway 统一拼到 system 消息） */
    public static function promptRule()
    {
        return '【输出规范】只使用业务中文撰写所有面向用户的文字。除任务要求的 JSON 结构键名外，'
            . '禁止在文字内容中出现英文变量名、英文字段名、下划线代码词、表名、配置键、文件路径、SQL/DDL、代码围栏或 JSON 片段；'
            . '涉及字段时使用中文业务名称（如箱规、净含量、保质期、贮存条件、执行标准、商品条码、产地、生产商、商品属性、规格、商品名称）。'
            . '列表类内容（风险、建议、发现、步骤等）每项不要自带序号或项目符号，由系统统一编号。';
    }
}
