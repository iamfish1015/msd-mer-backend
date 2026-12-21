<?php
// +----------------------------------------------------------------------
// | 每食达 · 入驻 AI 陪跑/补件助手：确定性规则层（不调模型、不写库、不依赖 wx）
// | 覆盖：v3 类目关键词推荐 Top3（msd_cate_def 可叠加）、店名规范/重名、服务时段模板与解析、
// |       缺项清单、按类目资质清单、补件 todo/checklist/话术模板、图片本地规则检查（槽位/宽高/字节）。
// | 规则版本：RULE_VERSION（配合 PROMPT_VERSION / TEMPLATE_VERSION 做缓存键与审计）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class AiJoinRules
{
    const RULE_VERSION = '1.0';
    const TEMPLATE_VERSION = 'tpl-join-20261215-v1';
    const STATUS_TEXT = [0 => '待审核', 1 => '跟进中', 2 => '已通过', 3 => '需补件', 4 => '已驳回'];
    const STAGE_NAMES = [1 => '主体与店铺', 2 => '资质与合规', 3 => '结算与开票'];
    const MAX_TODO = 6;

    // ================================================================ 类目（v3）
    // 与生产 msd_cate_def（L1 11–17 / 21–25 / 31–32 + 酒水饮料/餐厨耗材）及小程序 join-steps.CATE_OPTIONS 对齐；
    // code 即前端写入 category_codes / category 的值（酒水饮料、餐厨耗材平台暂无 code，沿用名称兜底）。
    const CATEGORIES = [
        ['code' => '11', 'name' => '水产海鲜', 'group' => 'A', 'keywords' => ['水产', '海鲜', '海产', '虾仁', '虾滑', '虾尾', '基围虾', '明虾', '青虾', '龙虾', '虾', '鱼丸', '鱼豆腐', '鱼片', '鱼柳', '鱼排', '鱼糜', '带鱼', '鲈鱼', '黄鱼', '三文鱼', '鳕鱼', '巴沙鱼', '秋刀鱼', '鲫鱼', '草鱼', '鲤鱼', '黑鱼', '鲳鱼', '多宝鱼', '罗非鱼', '鱼', '蟹', '贝', '生蚝', '蛤蜊', '扇贝', '鲍鱼', '花甲', '牡蛎', '青口', '蛏子', '鱿鱼', '墨鱼', '章鱼', '海参', '海蜇', '螺', '鳗', '海带', '紫菜', '海藻']],
        ['code' => '12', 'name' => '鸡肉', 'group' => 'A', 'keywords' => ['鸡肉', '鸡翅', '鸡腿', '鸡胸', '鸡爪', '鸡胗', '鸡架', '鸡脖', '鸡头', '鸡翅根', '鸡翅中', '鸡琵琶腿', '整鸡', '白条鸡', '鸡分割', '鸡副', '鸡心', '鸡肝', '鸡肠', '鸡']],
        ['code' => '13', 'name' => '鸭肉', 'group' => 'A', 'keywords' => ['鸭肉', '鸭翅', '鸭腿', '鸭胸', '鸭掌', '鸭脖', '鸭头', '鸭舌', '鸭锁骨', '整鸭', '白条鸭', '鸭分割', '鸭副', '鸭肠', '鸭胗', '鸭血', '鸭']],
        ['code' => '14', 'name' => '猪肉', 'group' => 'A', 'keywords' => ['猪肉', '五花', '排骨', '里脊', '猪蹄', '猪前腿', '猪后腿', '猪分割', '猪头', '猪副', '猪肚', '猪肠', '猪肝', '猪心', '猪舌', '猪耳', '猪肘', '猪骨', '筒骨', '猪颈肉', '梅花肉', '猪']],
        ['code' => '15', 'name' => '牛肉', 'group' => 'A', 'keywords' => ['牛肉', '牛排', '肥牛', '牛腩', '牛腱', '牛尾', '牛骨', '牛分割', '牛副', '牛肚', '牛百叶', '牛筋', '牛心', '牛舌', '牛肉卷', '牛肋条', '雪花牛', '牛']],
        ['code' => '16', 'name' => '羊肉', 'group' => 'A', 'keywords' => ['羊肉', '羊排', '羊腿', '羊蝎子', '羊分割', '羊肉卷', '羊肉串', '羊肉片', '整羊', '羊杂', '羊']],
        ['code' => '17', 'name' => '其他肉禽', 'group' => 'A', 'keywords' => ['鹅', '鸽', '鹌鹑', '兔肉', '兔', '驴肉', '驴', '鹿肉', '鹿', '肉禽', '禽畜']],
        ['code' => '21', 'name' => '调理半成品', 'group' => 'B', 'keywords' => ['调理', '腌制', '腌肉', '奥尔良', '黑椒', '裹粉', '鸡排', '鸡米花', '鸡块', '肉串', '串类', '肉丸', '牛肉丸', '猪肉丸', '鱼丸', '虾滑', '丸滑', '丸子', '半成品']],
        ['code' => '22', 'name' => '预制菜肴', 'group' => 'B', 'keywords' => ['预制菜', '料理包', '方便菜', '方便速食', '快手菜', '即食', '自热', '梅菜扣肉', '红烧肉', '红烧', '咖喱', '酸菜鱼', '烤鱼', '佛跳墙', '宴会菜', '酒店菜', '大菜', '肉菜', '预制']],
        ['code' => '23', 'name' => '面点主食', 'group' => 'B', 'keywords' => ['面点', '包点', '包子', '馒头', '花卷', '饺子', '云吞', '馄饨', '抄手', '烧麦', '糯米鸡', '粽子', '面条', '手抓饼', '油条', '米面', '烘焙', '面包', '蛋糕', '糕点', '面食', '汤圆', '春卷', '馅饼', '锅贴', '速冻面点', '主食']],
        ['code' => '24', 'name' => '火锅烧烤', 'group' => 'B', 'keywords' => ['火锅', '烧烤', '烤肉', '涮', '毛肚', '鸭肠', '黄喉', '火锅肉', '火锅底料', '底料', '蘸料', '烤串', '肉串', '羊肉串', '丸滑', '豆制品', '千张', '腐竹', '豆腐', '牛百叶', '虾滑', '鸭血', '宽粉', '火锅食材', '烧烤食材']],
        ['code' => '25', 'name' => '油炸西快', 'group' => 'B', 'keywords' => ['油炸', '炸鸡', '炸串', '薯条', '汉堡', '西快', '西式快餐', '鸡柳', '鸡堡', '鸡条', '炸物']],
        ['code' => '31', 'name' => '果蔬蛋豆', 'group' => 'C', 'keywords' => ['果蔬', '蔬菜', '水果', '净菜', '青菜', '白菜', '土豆', '番茄', '西红柿', '洋葱', '萝卜', '黄瓜', '辣椒', '茄子', '豆角', '玉米', '西兰花', '生菜', '包菜', '苹果', '橙', '香蕉', '梨', '葡萄', '西瓜', '鸡蛋', '鸭蛋', '蛋', '豆腐', '豆制品', '豆皮', '千张', '腐竹', '黄豆', '绿豆', '干菜', '干货', '木耳', '香菇', '菌菇']],
        ['code' => '32', 'name' => '粮油调味', 'group' => 'C', 'keywords' => ['粮油', '粮食', '大米', '面粉', '杂粮', '米面', '糯米', '食用油', '调和油', '花生油', '菜籽油', '大豆油', '油', '调料', '调味', '酱料', '酱油', '醋', '盐', '糖', '香料', '料酒', '淀粉', '鸡精', '味精', '花椒', '八角', '粉丝', '粉条', '挂面', '方便面']],
        ['code' => '酒水饮料', 'name' => '酒水饮料', 'group' => 'C', 'keywords' => ['酒水', '饮料', '白酒', '啤酒', '红酒', '葡萄酒', '黄酒', '米酒', '果酒', '果汁', '汽水', '矿泉水', '饮用水', '纯净水', '茶饮', '奶茶', '咖啡', '功能饮料', '苏打水', '气泡水', '酒', '饮品']],
        ['code' => '餐厨耗材', 'name' => '餐厨耗材', 'group' => 'C', 'keywords' => ['餐厨', '耗材', '餐盒', '打包盒', '一次性', '筷子', '勺子', '叉子', '打包袋', '袋子', '保鲜膜', '保鲜袋', '纸杯', '杯子', '餐具', '厨房用品', '清洁', '洗洁精', '抹布', '手套', '围裙', '吸管', '打包']],
    ];

    // L2 细分（与生产 msd_cate_def tier=2 对齐；DB 可覆盖名称，无 DB 时用内置）
    const L2 = [
        '11' => ['1101' => '鱼类', '1102' => '虾类', '1103' => '蟹贝类', '1104' => '软体类', '1105' => '水产加工品'],
        '12' => ['1201' => '整鸡', '1202' => '鸡分割件', '1203' => '鸡副产品'],
        '13' => ['1301' => '整鸭', '1302' => '鸭分割件', '1303' => '鸭副产品'],
        '14' => ['1401' => '猪分割件', '1402' => '猪副产品', '1403' => '猪调理品'],
        '15' => ['1501' => '牛分割件', '1502' => '牛副产品', '1503' => '牛排/肥牛'],
        '16' => ['1601' => '羊分割件', '1602' => '羊肉卷/串'],
        '17' => ['1701' => '鹅鸽鹌鹑', '1702' => '其他禽畜'],
        '21' => ['2101' => '腌制调理肉', '2102' => '裹粉/串类', '2103' => '丸滑制品', '2104' => '其他半成品'],
        '22' => ['2201' => '料理包/方便菜', '2202' => '肉菜预制菜', '2203' => '水产预制菜', '2204' => '宴会酒店菜'],
        '23' => ['2301' => '包点', '2302' => '饺子云吞', '2303' => '烧麦糯米鸡', '2304' => '米面制品'],
        '24' => ['2401' => '火锅肉类', '2402' => '丸滑豆制品', '2403' => '底料蘸料', '2404' => '烤串类'],
        '25' => ['2501' => '炸鸡半成品', '2502' => '油炸小吃', '2503' => '汉堡/薯条'],
        '31' => ['3101' => '蔬菜', '3102' => '干菜干货', '3103' => '蛋/豆制品'],
        '32' => ['3201' => '米面杂粮', '3202' => '食用油', '3203' => '调料酱料'],
    ];
    const L2_KW = [
        '11' => ['1101' => ['带鱼', '鲈鱼', '黄鱼', '三文鱼', '鳕鱼', '巴沙鱼', '秋刀鱼', '鲫鱼', '草鱼', '鲤鱼', '黑鱼', '鲳鱼', '多宝鱼', '罗非鱼', '鱼片', '鱼柳', '鱼排', '鱼'], '1102' => ['虾仁', '虾滑', '虾尾', '基围虾', '明虾', '青虾', '龙虾', '虾'], '1103' => ['蟹', '贝', '生蚝', '蛤蜊', '扇贝', '鲍鱼', '花甲', '牡蛎', '青口', '蛏子', '螺'], '1104' => ['鱿鱼', '墨鱼', '章鱼', '海参', '海蜇', '鳗'], '1105' => ['鱼丸', '鱼豆腐', '鱼糜', '水产加工']],
        '12' => ['1201' => ['整鸡', '白条鸡'], '1202' => ['鸡翅', '鸡腿', '鸡胸', '鸡爪', '鸡胗', '鸡架', '鸡分割', '鸡排'], '1203' => ['鸡副', '鸡心', '鸡肝', '鸡肠', '鸡脖', '鸡头']],
        '13' => ['1301' => ['整鸭', '白条鸭'], '1302' => ['鸭翅', '鸭腿', '鸭胸', '鸭掌', '鸭脖'], '1303' => ['鸭副', '鸭肠', '鸭胗', '鸭血', '鸭头', '鸭舌']],
        '14' => ['1401' => ['五花', '排骨', '里脊', '猪蹄', '猪前腿', '猪后腿', '猪分割', '猪头', '猪肘', '猪骨', '筒骨'], '1402' => ['猪副', '猪肚', '猪肠', '猪肝', '猪心', '猪舌', '猪耳'], '1403' => ['猪调理']],
        '15' => ['1501' => ['牛腩', '牛腱', '牛尾', '牛骨', '牛分割', '牛肋条'], '1502' => ['牛副', '牛肚', '牛百叶', '牛筋', '牛心', '牛舌'], '1503' => ['牛排', '肥牛', '牛肉卷', '雪花牛']],
        '16' => ['1601' => ['羊排', '羊腿', '羊蝎子', '羊分割', '整羊', '羊杂'], '1602' => ['羊肉卷', '羊肉串', '羊肉片']],
        '17' => ['1701' => ['鹅', '鸽', '鹌鹑'], '1702' => ['兔', '驴', '鹿', '禽畜']],
        '21' => ['2101' => ['腌制', '腌肉', '奥尔良', '黑椒'], '2102' => ['裹粉', '串', '鸡排', '鸡米花', '鸡块'], '2103' => ['丸', '滑', '肉丸', '鱼丸', '虾滑'], '2104' => ['半成品']],
        '22' => ['2201' => ['料理包', '方便菜', '即食', '自热'], '2202' => ['梅菜扣肉', '红烧肉', '红烧', '咖喱', '肉菜'], '2203' => ['酸菜鱼', '烤鱼', '水产预制'], '2204' => ['宴会', '酒店菜', '佛跳墙', '大菜']],
        '23' => ['2301' => ['包子', '馒头', '花卷', '包点'], '2302' => ['饺子', '云吞', '馄饨', '抄手'], '2303' => ['烧麦', '糯米鸡', '粽子'], '2304' => ['面条', '手抓饼', '油条', '米面', '面点', '烘焙', '面包', '蛋糕', '糕点']],
        '24' => ['2401' => ['火锅', '涮', '毛肚', '黄喉', '火锅肉'], '2402' => ['丸滑', '豆制品', '豆腐', '千张', '腐竹', '虾滑'], '2403' => ['底料', '蘸料', '火锅底料'], '2404' => ['烤串', '烧烤', '肉串', '羊肉串']],
        '25' => ['2501' => ['炸鸡', '鸡块', '鸡米花'], '2502' => ['油炸', '薯条', '小吃', '鸡柳', '春卷'], '2503' => ['汉堡', '薯条', '西快']],
        '31' => ['3101' => ['蔬菜', '青菜', '白菜', '土豆', '番茄', '西红柿', '洋葱', '净菜', '辣椒', '黄瓜'], '3102' => ['干菜', '干货', '木耳', '香菇', '菌菇'], '3103' => ['鸡蛋', '鸭蛋', '蛋', '豆腐', '豆制品', '豆皮']],
        '32' => ['3201' => ['大米', '面粉', '杂粮', '米面', '糯米', '挂面', '粉丝'], '3202' => ['食用油', '调和油', '花生油', '菜籽油', '大豆油', '油'], '3203' => ['调料', '调味', '酱料', '酱油', '醋', '盐', '糖', '香料', '料酒', '淀粉']],
    ];

    // 店名「与主营不符」提示用强特征词（只在店名明确含某品类特征词且未选该类目时提示）
    const NAME_MARKERS = [
        '11' => ['水产', '海鲜', '海产', '鱼', '虾', '蟹', '贝'],
        '12' => ['鸡'], '13' => ['鸭'], '14' => ['猪'], '15' => ['牛'], '16' => ['羊'],
        '17' => ['鹅', '鸽', '鹌鹑', '兔'],
        '21' => ['调理', '半成品'], '22' => ['预制菜', '料理包', '方便菜'], '23' => ['面点', '包点', '面食', '烘焙'],
        '24' => ['火锅', '烧烤'], '25' => ['炸鸡', '西快', '油炸'],
        '31' => ['果蔬', '蔬菜', '水果', '蛋'], '32' => ['粮油', '调味', '调料'],
        '酒水饮料' => ['酒水', '饮料'], '餐厨耗材' => ['餐厨', '耗材', '餐盒'],
    ];

    const FALLBACK_CATE_NAMES = ['水产海鲜', '猪肉', '预制菜肴'];

    // 店名违规/敏感词（error）与极限词（warn）
    const NAME_BANNED = ['赌博', '赌场', '博彩', '毒品', '枪支', '弹药', '色情', '涉黄', '代开', '办证', '刻章', '套现', '洗钱', '诈骗', '刷单', '传销', '高利贷', '贷款', '医疗', '治病', '抗癌', '药到病除', '假货', '高仿', '仿冒', '走私', '水货', '特供', '专供', '军供', '内部特供', '彩票', '抽奖', '返利', '刷单返现'];
    const NAME_EXAGGERATION = ['国家级', '世界级', '最高级', '第一品牌', '唯一', '顶级', '极致', '万能', '绝对', '100%', '百分百', '全网最低', '最低价', '最便宜', '第一'];

    const SHOOTING_TIPS = [
        '四角完整：证件四个角都要在画面内，不要裁边',
        '公章清晰：营业执照上的公章/登记机关章要能看清',
        '避免反光：关掉闪光灯、避开强光反射，文字不泛白',
        '不要遮挡：手指、物品不要挡住文字、证件号与公章',
        '请用相机拍原件：不要翻拍屏幕、截图或拼接图片',
        '证件须在有效期内；名称与店铺名、法人信息保持一致',
        '图片仅用于平台审核，不传给 AI 模型、不对外展示',
    ];

    const MAX_TOTAL_IMAGES = 60;

    // ================================================================ 通用

    public static function str($v): string
    {
        return trim((string)($v ?? ''));
    }

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    // ================================================================ 类目推荐

    /**
     * 读取 msd_cate_def 行（由 Service 传入；为空则用内置表）。
     * 行结构：code,parent_code,name,tier,keywords,synonyms,ai_hint,sort,status
     */
    public static function cateOverlay(array $rows): array
    {
        $l1 = [];
        $l2 = [];
        $l2kw = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $code = trim((string)($r['code'] ?? ''));
            $name = trim((string)($r['name'] ?? ''));
            if ($code === '' || $name === '') continue;
            if ((int)($r['status'] ?? 1) !== 1) continue;
            $tier = (int)($r['tier'] ?? 0);
            $parent = trim((string)($r['parent_code'] ?? ''));
            $kw = self::splitKeywords(implode(' ', [(string)($r['keywords'] ?? ''), (string)($r['synonyms'] ?? ''), (string)($r['ai_hint'] ?? '')]));
            if ($tier === 1) {
                $l1[$code] = ['name' => $name, 'keywords' => $kw];
            } elseif ($tier === 2 && $parent !== '') {
                $l2[$parent][$code] = $name;
                if ($kw) $l2kw[$parent][$code] = $kw;
            }
        }
        return ['l1' => $l1, 'l2' => $l2, 'l2kw' => $l2kw];
    }

    public static function splitKeywords(string $s): array
    {
        $s = trim($s);
        if ($s === '') return [];
        $parts = preg_split('/[,，、;；\s]+/u', $s);
        $out = [];
        foreach ((array)$parts as $p) {
            $p = trim((string)$p);
            if ($p !== '' && mb_strlen($p) <= 12) $out[] = $p;
        }
        return array_values(array_unique($out));
    }

    /** 合并内置 + DB 覆盖后的 L1 列表（含 keywords） */
    public static function allCategories(array $overlay = []): array
    {
        $l1 = $overlay['l1'] ?? [];
        $out = [];
        $seen = [];
        foreach (self::CATEGORIES as $c) {
            $code = $c['code'];
            $seen[$code] = true;
            $item = $c;
            if (isset($l1[$code])) {
                $item['name'] = $l1[$code]['name'];
                if (!empty($l1[$code]['keywords'])) {
                    $item['keywords'] = array_values(array_unique(array_merge($c['keywords'], $l1[$code]['keywords'])));
                }
            }
            $out[] = $item;
        }
        // DB 新增的一级（排除 99 其他/待归类）：无内置关键词，仅允许模型/人工识别
        foreach ($l1 as $code => $info) {
            $code = (string)$code;
            if (isset($seen[$code]) || $code === '99') continue;
            $out[] = ['code' => $code, 'name' => $info['name'], 'group' => 'Z', 'keywords' => $info['keywords'] ?? []];
        }
        return $out;
    }

    public static function allowedCategoryNames(array $overlay = []): array
    {
        $names = [];
        foreach (self::allCategories($overlay) as $c) $names[] = $c['name'];
        return array_values(array_unique($names));
    }

    public static function categoryNameByCode(string $code, array $overlay = []): string
    {
        foreach (self::allCategories($overlay) as $c) {
            if ((string)$c['code'] === $code || (string)$c['name'] === $code) return (string)$c['name'];
        }
        return '';
    }

    public static function categoryCodeByName(string $name, array $overlay = []): string
    {
        foreach (self::allCategories($overlay) as $c) {
            if ((string)$c['name'] === $name) return (string)$c['code'];
        }
        return '';
    }

    /** 单选文本中的关键词命中（长词优先、子串去重） */
    private static function hitKeywords(string $textLower, array $keywords): array
    {
        $sorted = $keywords;
        usort($sorted, function ($a, $b) {
            return mb_strlen($b) - mb_strlen($a);
        });
        $hits = [];
        foreach ($sorted as $kw) {
            $k = mb_strtolower((string)$kw);
            if ($k === '') continue;
            if (mb_strpos($textLower, $k) === false) continue;
            $skip = false;
            foreach ($hits as $h) {
                if (mb_strpos($h, $k) !== false) {
                    $skip = true;
                    break;
                }
            }
            if (!$skip) $hits[] = $k;
        }
        return $hits;
    }

    /** 精细 L2 选择：返回 [l2code, l2name] 或 ['', ''] */
    private static function pickL2(string $textLower, string $code, array $overlay): array
    {
        $names = $overlay['l2'][$code] ?? self::L2[$code] ?? [];
        $kws = $overlay['l2kw'][$code] ?? self::L2_KW[$code] ?? [];
        $best = ['', '', 0];
        foreach ($names as $l2code => $l2name) {
            $list = $kws[$l2code] ?? [];
            if (!$list) continue;
            $hits = self::hitKeywords($textLower, $list);
            $len = 0;
            foreach ($hits as $h) $len += mb_strlen($h);
            if ($len > $best[2]) $best = [$l2code, $l2name, $len];
        }
        return [$best[0], $best[1]];
    }

    /**
     * 类目推荐 TopN（规则优先，确定性）。
     * @param string $text 品类描述（自由文本/关键词，已脱敏）
     * @param array $overlay cateOverlay() 结果
     * @return array<int,array{code:string,name:string,path:string,confidence:float,reason:string}>
     */
    public static function recommend(string $text, array $overlay = [], int $limit = 3): array
    {
        $limit = max(1, min(5, $limit));
        $textLower = mb_strtolower(trim($text));
        $cats = self::allCategories($overlay);
        $scored = [];
        if ($textLower !== '') {
            foreach ($cats as $idx => $c) {
                $hits = self::hitKeywords($textLower, $c['keywords'] ?? []);
                if (!$hits) continue;
                $sumLen = 0;
                foreach ($hits as $h) $sumLen += mb_strlen($h);
                $score = $sumLen + 0.5 * count($hits);
                $scored[] = ['idx' => $idx, 'cat' => $c, 'hits' => $hits, 'score' => $score, 'sumLen' => $sumLen];
            }
            usort($scored, function ($a, $b) {
                if ($a['score'] != $b['score']) return $a['score'] < $b['score'] ? 1 : -1;
                return $a['idx'] <=> $b['idx'];
            });
        }
        $out = [];
        foreach ($scored as $s) {
            if (count($out) >= $limit) break;
            $c = $s['cat'];
            list($l2code, $l2name) = self::pickL2($textLower, (string)$c['code'], $overlay);
            $path = $l2name !== '' ? ($c['name'] . ' > ' . $l2name) : $c['name'];
            $conf = 0.45 + 0.09 * $s['sumLen'] + 0.03 * count($s['hits']);
            $conf = max(0.35, min(0.90, $conf));
            $reason = '命中关键词：' . implode('、', $s['hits']);
            if ($l2name !== '') $reason .= '；细分：' . $l2name;
            $out[] = [
                'code' => (string)$c['code'],
                'name' => (string)$c['name'],
                'path' => $path,
                'confidence' => round($conf, 2),
                'reason' => $reason,
            ];
        }
        if (count($out) < $limit) {
            $have = [];
            foreach ($out as $o) $have[$o['name']] = true;
            foreach (self::FALLBACK_CATE_NAMES as $fname) {
                if (count($out) >= $limit) break;
                if (isset($have[$fname])) continue;
                $code = self::categoryCodeByName($fname, $overlay);
                if ($code === '') continue;
                $out[] = [
                    'code' => $code,
                    'name' => $fname,
                    'path' => $fname,
                    'confidence' => 0.35,
                    'reason' => '未识别到明确关键词，按常用类目推荐，请手动确认',
                ];
                $have[$fname] = true;
            }
        }
        // 关键词候选不足 3 且已有命中：仍补足到 limit（低置信，方便点选）
        return array_slice($out, 0, $limit);
    }

    /** 模型候选合并：模型只能从允许类目里选/排序并给理由；规则置信度与候选为准 */
    public static function mergeModelCandidates(array $ruleCands, array $modelCands, array $overlay = [], int $limit = 3): array
    {
        $limit = max(1, min(5, $limit));
        $allowed = [];
        foreach (self::allCategories($overlay) as $c) $allowed[$c['name']] = $c;
        $ruleByName = [];
        foreach ($ruleCands as $r) $ruleByName[$r['name']] = $r;
        // 模型候选规范化
        $mNames = [];
        $mReasons = [];
        foreach ($modelCands as $mc) {
            $name = is_array($mc) ? trim((string)($mc['name'] ?? '')) : trim((string)$mc);
            if ($name === '' || !isset($allowed[$name])) continue;
            $reason = is_array($mc) ? trim((string)($mc['reason'] ?? '')) : '';
            $reason = AiJoinPii::redactText(mb_substr($reason, 0, 40), false);
            if ($reason !== '' && AiJoinPii::scanPii($reason)) $reason = '';
            if (isset($mNames[$name])) continue;
            $mNames[] = $name;
            $mReasons[$name] = $reason;
        }
        $out = [];
        $used = [];
        // 1) 模型顺序优先；规则已有则用规则置信度+理由（可用模型润色理由），否则低置信新增
        foreach ($mNames as $name) {
            if (count($out) >= $limit) break;
            if (isset($ruleByName[$name])) {
                $entry = $ruleByName[$name];
                if (!empty($mReasons[$name])) $entry['reason'] = $mReasons[$name];
                $out[] = $entry;
            } else {
                $c = $allowed[$name];
                $out[] = [
                    'code' => (string)$c['code'],
                    'name' => $name,
                    'path' => $name,
                    'confidence' => 0.45,
                    'reason' => $mReasons[$name] !== '' ? $mReasons[$name] : 'AI 根据你的描述推荐，请确认',
                ];
            }
            $used[$name] = true;
        }
        // 2) 规则候选补足
        foreach ($ruleCands as $r) {
            if (count($out) >= $limit) break;
            if (isset($used[$r['name']])) continue;
            $out[] = $r;
            $used[$r['name']] = true;
        }
        return array_slice($out, 0, $limit);
    }

    // ================================================================ 店名规则

    public static function normalizeName(string $name): string
    {
        $s = trim($name);
        if ($s === '') return '';
        if (function_exists('mb_convert_kana')) $s = mb_convert_kana($s, 'as', 'UTF-8');
        $s = str_replace(['（', '）', '〔', '〕', '【', '】'], ['(', ')', '(', ')', '[', ']'], $s);
        $s = (string)preg_replace('/[\s\x{3000}]+/u', '', $s);
        return mb_strtolower($s);
    }

    public static function isPlaceholderName(string $name): bool
    {
        $s = trim($name);
        if ($s === '') return false;
        if (preg_match('/^(test|demo|sample|testing)[\d\W_]*$/iu', $s)) return true;
        if (preg_match('/(测试|示例|样例|占位|临时|待定|未定|暂无|随便|无名|默认|新店)[\d\W_]*$/u', $s)) return true;
        if (preg_match('/^(测试|示例|demo|test)/iu', $s)) return true;
        if (preg_match('/^[0-9a-z]{1,4}$/iu', $s)) return true;
        if (preg_match('/^(.)\1{3,}$/u', $s)) return true;
        return false;
    }

    /**
     * 店名规范检查。
     * @param string $raw 原始店名（清理后；可含联系方式 → 会被识别并建议去掉）
     * @param array $ctx category_names, category_codes, mer_type, apply_candidates([[mer_name,status,uid]]), uid
     * @return array{ok:bool,issues:array,suggestion:string,suggestion_reason:string,length:int,duplicate_count:int}
     */
    public static function checkStoreName(string $raw, array $ctx = []): array
    {
        $name = trim($raw);
        $issues = [];
        $add = function (string $code, string $level, string $message) use (&$issues) {
            $issues[] = ['code' => $code, 'level' => $level, 'message' => $message];
        };
        $len = mb_strlen($name);
        $hasContact = AiJoinPii::hasContactInfo($name);
        $placeholder = self::isPlaceholderName($name);

        if ($name === '') {
            $add('required', 'error', '请填写店铺名称');
            return ['ok' => false, 'issues' => $issues, 'suggestion' => '', 'suggestion_reason' => '', 'length' => 0, 'duplicate_count' => 0];
        }
        if ($len < 2) {
            $add('too_short', 'error', '店铺名称至少 2 个字');
        }
        if ($len > 60) {
            $add('too_long', 'error', '店铺名称最多 60 个字，请精简后填写');
        } elseif ($len > 30) {
            $add('long', 'warn', '店铺名称较长（' . $len . ' 字），建议控制在 30 字内；如为品牌/简称可保留');
        }
        if ($placeholder) {
            $add('placeholder', 'error', '疑似测试/占位名称，请填写真实店铺名称');
        }
        if (preg_match('/^[\d\W_]+$/u', $name)) {
            $add('invalid_format', 'error', '店铺名称不能只有数字或符号，请填写真实店铺名称');
        } elseif (!preg_match('/[\x{4e00}-\x{9fa5}]/u', $name) && $len < 3) {
            $add('invalid_format', 'warn', '店铺名称较短且无中文，建议使用中文名称或品牌名');
        }
        foreach (self::NAME_BANNED as $w) {
            if (mb_strpos($name, $w) !== false) {
                $add('banned_word', 'error', '店名包含违规/敏感词「' . $w . '」，请修改为真实店铺名称');
                break;
            }
        }
        foreach (self::NAME_EXAGGERATION as $w) {
            if (mb_strpos($name, $w) !== false) {
                $add('exaggeration', 'warn', '店名包含极限词「' . $w . '」，可能涉及广告法风险，建议修改');
                break;
            }
        }
        if ($hasContact) {
            $add('contact_info', 'error', '店铺名称请勿包含手机号、网址、微信号、QQ 等联系方式');
        }
        // 与主营不符提示
        $catCodes = array_values(array_filter(array_map('strval', (array)($ctx['category_codes'] ?? []))));
        $catNames = array_values(array_filter(array_map('strval', (array)($ctx['category_names'] ?? []))));
        $overlay = is_array($ctx['overlay'] ?? null) ? $ctx['overlay'] : [];
        $catCodesByName = [];
        foreach ($catNames as $n) {
            $code = self::categoryCodeByName($n, $overlay);
            if ($code !== '') $catCodesByName[] = $code;
        }
        $selected = array_values(array_unique(array_merge($catCodes, $catCodesByName)));
        $markerHits = []; // code => [marker,...]
        $nameCats = [];
        foreach (self::NAME_MARKERS as $code => $markers) {
            foreach ($markers as $m) {
                if (mb_strpos($name, $m) !== false) {
                    $markerHits[$code][] = $m;
                    $nameCats[$code] = true;
                }
            }
        }
        $mismatch = [];
        if ($selected) {
            foreach ($nameCats as $code => $_) {
                if (!in_array((string)$code, $selected, true)) $mismatch[] = (string)$code;
            }
        }
        if ($mismatch) {
            $firstCode = $mismatch[0];
            $markers = [];
            foreach ($mismatch as $code) {
                foreach (($markerHits[$code] ?? []) as $m) $markers[] = $m;
            }
            $markers = array_values(array_unique($markers));
            $selNames = [];
            foreach ($selected as $code) {
                $n = self::categoryNameByCode($code, $overlay);
                if ($n !== '') $selNames[] = $n;
            }
            $add('category_mismatch', 'warn', '店名含「' . implode('、', $markers) . '」，与所选主营类目「' . implode('、', $selNames) . '」不一致；如实际经营该品类请调整类目，否则建议修改店名');
        }
        // 店铺名称不必等于公司名称；含「公司/厂/商行」等主体字样且与执照公司名称明显不同 → 黄提示（不拦截，可提交）
        $companyName = trim((string)($ctx['company_name'] ?? ''));
        if ($companyName !== '' && preg_match('/(公司|厂|商行|经营部|中心|合作社|超市|商贸|供应链|食品)/u', $name)) {
            $nStore = self::normalizeName($name);
            $nComp = self::normalizeName($companyName);
            if ($nStore !== '' && $nComp !== '' && $nStore !== $nComp && mb_strpos($nStore, $nComp) === false && mb_strpos($nComp, $nStore) === false) {
                $add('store_company_hint', 'warn', '店铺名称含「公司/厂/商行」等字样，与执照公司名称「' . $companyName . '」不一致；如为品牌/简称请确保有品牌授权或说明（不影响提交）');
            }
        }
        // 重名检查（仅其他用户的在办/已通过申请；同用户不提示）
        $dupCount = 0;
        $myUid = (int)($ctx['uid'] ?? 0);
        $norm = self::normalizeName($name);
        foreach ((array)($ctx['apply_candidates'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $rName = trim((string)($row['mer_name'] ?? ''));
            if ($rName === '') continue;
            $rUid = (int)($row['uid'] ?? 0);
            if ($myUid > 0 && $rUid === $myUid) continue;
            $st = (int)($row['status'] ?? 0);
            if (!in_array($st, [0, 1, 2], true)) continue;
            if (self::normalizeName($rName) === $norm) $dupCount++;
        }
        if ($dupCount > 0) {
            $add('duplicate', 'error', '已有同名店铺的申请或已开通商户，请核对是否重复提交（同一主体请勿重复申请）');
        }

        // 建议：去联系方式 → 修正类目字样 → 截断
        $cand = $name;
        $reasons = [];
        if ($hasContact) {
            $cand = AiJoinPii::stripContact($cand);
            if ($cand !== '' && $cand !== $name) $reasons[] = '已去掉联系方式，仅保留店铺名称';
        }
        if ($mismatch && $cand !== '') {
            $allMarkers = [];
            foreach (self::NAME_MARKERS as $code => $markers) {
                if (in_array((string)$code, $mismatch, true)) {
                    foreach ($markers as $m) {
                        if (mb_strlen($m) >= 2) $allMarkers[] = $m;
                    }
                }
            }
            usort($allMarkers, function ($a, $b) {
                return mb_strlen($b) - mb_strlen($a);
            });
            $replaced = $cand;
            foreach ($allMarkers as $m) {
                $replaced = str_replace($m, '食品', $replaced);
            }
            $replaced = (string)preg_replace('/食品{2,}/u', '食品', $replaced);
            if ($replaced !== $cand && mb_strlen($replaced) >= 2 && !self::isPlaceholderName($replaced)) {
                $cand = $replaced;
                $reasons[] = '已将类目相关字样替换为通用「食品」；也可保持与品牌/执照名称一致';
            }
        }
        $suggestion = '';
        if ($cand !== '' && $cand !== $name && mb_strlen($cand) >= 2 && !self::isPlaceholderName($cand) && !AiJoinPii::hasContactInfo($cand)) {
            $suggestion = $cand;
        }
        $hasError = false;
        foreach ($issues as $it) {
            if (($it['level'] ?? '') === 'error') {
                $hasError = true;
                break;
            }
        }
        return [
            'ok' => !$hasError,
            'issues' => $issues,
            'suggestion' => $suggestion,
            'suggestion_reason' => $suggestion !== '' ? implode('；', $reasons) : '',
            'length' => $len,
            'duplicate_count' => $dupCount,
        ];
    }

    // ================================================================ 服务时段

    public static function pad2(int $n): string
    {
        return ($n < 10 ? '0' : '') . $n;
    }

    public static function cnNum(string $s): int
    {
        $s = trim($s);
        if ($s === '') return -1;
        if (preg_match('/^\d{1,2}$/', $s)) return (int)$s;
        $map = ['零' => 0, '一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];
        if ($s === '十') return 10;
        if (mb_strpos($s, '十') !== false) {
            $parts = explode('十', $s);
            $tens = $parts[0] === '' ? 1 : ($map[$parts[0]] ?? -1);
            $ones = ($parts[1] ?? '') === '' ? 0 : ($map[$parts[1]] ?? -1);
            if ($tens < 0 || $ones < 0) return -1;
            return $tens * 10 + $ones;
        }
        return $map[$s] ?? -1;
    }

    private static function applyMeridiem(int $h, string $mer): int
    {
        if ($mer === '下午' || $mer === '傍晚' || $mer === '晚上' || $mer === '夜里') {
            if ($h < 12) $h += 12;
        } elseif ($mer === '中午') {
            if ($h < 11) $h += 12;
        } elseif ($mer === '凌晨') {
            if ($h === 12) $h = 0;
        }
        return $h;
    }

    private static function buildRange(int $sh, int $sm, int $eh, int $em): array
    {
        if ($sm < 0 || $sm > 59 || $em < 0 || $em > 59) return ['ok' => false, 'reason' => 'unparsed', 'message' => '未能识别营业时间'];
        if ($sh < 0 || $sh > 24 || $eh < 0 || $eh > 24) return ['ok' => false, 'reason' => 'unparsed', 'message' => '未能识别营业时间'];
        if ($sh === 24 && $sm > 0) return ['ok' => false, 'reason' => 'unparsed', 'message' => '未能识别营业时间'];
        $start = $sh * 60 + $sm;
        $end = $eh * 60 + $em;
        if ($end <= $start) {
            // 结束时间 <= 开始时间：尝试按 12 小时制补下午（如 8点到6点 → 08:00-18:00）
            if ($eh <= 12 && $eh + 12 <= 24 && ($eh + 12) * 60 + $em > $start) {
                $end = ($eh + 12) * 60 + $em;
                $eh += 12;
            } else {
                return ['ok' => false, 'reason' => 'overnight', 'message' => '仅支持当天内的营业时段（结束需晚于开始）；跨天请用自定义时间选择器'];
            }
        }
        $value = self::pad2($sh) . ':' . self::pad2($sm) . '-' . self::pad2($eh) . ':' . self::pad2($em);
        return ['ok' => true, 'value' => $value, 'start' => self::pad2($sh) . ':' . self::pad2($sm), 'end' => self::pad2($eh) . ':' . self::pad2($em), 'label' => self::pad2($sh) . ':' . self::pad2($sm) . '–' . self::pad2($eh) . ':' . self::pad2($em)];
    }

    /**
     * 自由文本 → 服务时段（支持 "8点到18点"、"早上6点半到晚上8点"、"08:00-18:00"、"全天"、"8-18点" 等）。
     * @return array{ok:bool,value?:string,start?:string,end?:string,label?:string,reason?:string,message?:string}
     */
    public static function parseServiceTimeText(string $text): array
    {
        $s = trim($text);
        if ($s === '') return ['ok' => false, 'reason' => 'empty'];
        if (preg_match('/(全天|全天候|24\s*小时|00\s*[:：]\s*00\s*[-~—－至到]\s*24\s*[:：]\s*00)/u', $s)) {
            return self::buildRange(0, 0, 24, 0);
        }
        // 1) "HH:MM-HH:MM"
        if (preg_match('/(\d{1,2})\s*[:：]\s*(\d{2})\s*[-~—－至到]\s*(\d{1,2})\s*[:：]\s*(\d{2})/u', $s, $m)) {
            return self::buildRange((int)$m[1], (int)$m[2], (int)$m[3], (int)$m[4]);
        }
        $mer = '(凌晨|早上|上午|中午|下午|傍晚|晚上|夜里)?';
        $num = '(\d{1,2}|[一二两三四五六七八九十]{1,3})';
        $min = '(?:[:：]?\s*(半|\d{1,2})\s*分?)?';
        // 2) 带「点/时」："早上6点半到晚上8点"
        if (preg_match('/' . $mer . '\s*' . $num . '\s*[点时]' . $min . '\s*(?:到|至|[-~—－])\s*' . $mer . '\s*' . $num . '\s*[点时]' . $min . '/u', $s, $m)) {
            $sh = self::cnNum($m[2]);
            $eh = self::cnNum($m[5]);
            $sm = ($m[3] ?? '') === '' ? 0 : (($m[3] === '半') ? 30 : (int)$m[3]);
            $em = ($m[6] ?? '') === '' ? 0 : (($m[6] === '半') ? 30 : (int)$m[6]);
            $sh = self::applyMeridiem($sh, (string)($m[1] ?? ''));
            $eh = self::applyMeridiem($eh, (string)($m[4] ?? ''));
            return self::buildRange($sh, $sm, $eh, $em);
        }
        // 3) "8-18点" / "8点到18"
        if (preg_match('/' . $mer . '\s*' . $num . '\s*(?:[-~—－至到])\s*' . $mer . '\s*' . $num . '\s*[点时]/u', $s, $m)) {
            $sh = self::cnNum($m[2]);
            $eh = self::cnNum($m[4]);
            $sh = self::applyMeridiem($sh, (string)($m[1] ?? ''));
            $eh = self::applyMeridiem($eh, (string)($m[3] ?? ''));
            return self::buildRange($sh, 0, $eh, 0);
        }
        return ['ok' => false, 'reason' => 'unparsed', 'message' => '未能识别营业时间，请直接选择下方时段或自定义'];
    }

    public static function normalizeServiceTime(string $v): string
    {
        $r = self::parseServiceTimeText($v);
        return !empty($r['ok']) ? (string)$r['value'] : '';
    }

    /**
     * 服务时段候选：解析出的自定义（若有）+ 4 个模板；recommended 依类目/描述推荐。
     */
    public static function serviceTimeTemplates(array $ctx = []): array
    {
        $parsed = null;
        $svcInput = trim((string)($ctx['service_times'] ?? ''));
        $parseState = 'empty';
        if ($svcInput !== '') {
            $r = self::parseServiceTimeText($svcInput);
            if (!empty($r['ok'])) {
                $parsed = $r;
                $parseState = 'ok';
            } else {
                $parseState = (string)($r['reason'] ?? 'unparsed');
            }
        }
        $templates = [
            ['value' => '08:00-18:00', 'label' => '08:00–18:00', 'reason' => '常见日间营业时段'],
            ['value' => '09:00-20:00', 'label' => '09:00–20:00', 'reason' => '门店/零售常用'],
            ['value' => '06:00-18:00', 'label' => '06:00–18:00', 'reason' => '批发/早市常用'],
            ['value' => '00:00-24:00', 'label' => '全天 00:00–24:00', 'reason' => '全天可联系'],
        ];
        // 推荐：描述提到全天 → 00:00-24:00；水产/肉禽/果蔬/粮油（批发属性）→ 06:00-18:00；其余 08:00-18:00
        $hint = mb_strtolower((string)($ctx['category_hint'] ?? '') . ' ' . (string)($ctx['notes'] ?? ''));
        $codes = array_values(array_filter(array_map('strval', (array)($ctx['category_codes'] ?? []))));
        $recValue = '08:00-18:00';
        if (preg_match('/(全天|24\s*小时|随时|全天候)/u', $hint)) {
            $recValue = '00:00-24:00';
        } elseif (array_intersect($codes, ['11', '12', '13', '14', '15', '16', '17', '31', '32'])) {
            $recValue = '06:00-18:00';
        } elseif (array_intersect($codes, ['21', '22', '23', '24', '25'])) {
            $recValue = '08:00-18:00';
        }
        $entries = [];
        foreach ($templates as $t) {
            $t['recommended'] = ($parseState !== 'ok' && $t['value'] === $recValue);
            $t['parsed'] = false;
            $t['source'] = 'template';
            $entries[] = $t;
        }
        if ($parseState === 'ok' && $parsed) {
            $found = false;
            foreach ($entries as &$e) {
                if ($e['value'] === $parsed['value']) {
                    $e['recommended'] = true;
                    $e['parsed'] = true;
                    $found = true;
                } else {
                    $e['recommended'] = false;
                }
            }
            unset($e);
            if (!$found) {
                array_unshift($entries, [
                    'value' => $parsed['value'],
                    'label' => $parsed['label'],
                    'reason' => '已按你的描述识别为 ' . $parsed['label'],
                    'recommended' => true,
                    'parsed' => true,
                    'source' => 'parsed',
                ]);
            }
        }
        return ['entries' => array_values($entries), 'parse_state' => $parseState, 'parsed' => $parsed];
    }

    // ================================================================ 缺项清单

    public static function missingForStep1(array $input, array $candidates = []): array
    {
        $storeName = trim((string)($input['store_name'] ?? ''));
        $hint = trim((string)($input['category_hint'] ?? ''));
        $svc = trim((string)($input['service_times'] ?? ''));
        return [
            ['field' => 'mer_name', 'label' => '店铺名称', 'required' => true, 'status' => $storeName !== '' ? 'done' : 'missing', 'hint' => '店铺展示名称，可与公司名称不同；审核通过后不可修改'],
            ['field' => 'category', 'label' => '经营类目', 'required' => true, 'status' => ($hint !== '' || !empty($candidates)) ? 'done' : 'missing', 'hint' => '最多 3 个，第 1 个为主营'],
            ['field' => 'contact_name', 'label' => '联系人', 'required' => true, 'status' => 'manual', 'hint' => '需在表单手填，AI 不代填'],
            ['field' => 'contact_phone', 'label' => '手机号', 'required' => true, 'status' => 'manual', 'hint' => '默认注册手机号，可在表单修改'],
            ['field' => 'city', 'label' => '所在城市区域', 'required' => true, 'status' => 'manual', 'hint' => '在表单选择省/市/区'],
            ['field' => 'service_time', 'label' => '服务时段', 'required' => true, 'status' => $svc !== '' ? 'done' : 'missing', 'hint' => '点选模板或自定义，如 08:00-18:00'],
        ];
    }

    /**
     * 第 2 步：按类目/商户类型给资质清单（必传 3 张 + 可能还需）。
     * @return array<int,array{field:string,slot:string,label:string,required:bool,status:string,hint:string}>
     */
    public static function qualificationGuide(array $categoryCodes, array $ctx = []): array
    {
        $codes = array_values(array_filter(array_map('strval', $categoryCodes)));
        $merType = trim((string)($ctx['mer_type'] ?? ''));
        $hintText = (string)($ctx['category_hint'] ?? '') . ' ' . (string)($ctx['notes'] ?? '');
        $items = [];
        $add = function (string $slot, string $label, string $hint, bool $required = false) use (&$items) {
            if (isset($items[$slot])) return;
            $items[$slot] = [
                'field' => 'qualifications.' . $slot,
                'slot' => $slot,
                'label' => $label,
                'required' => $required,
                'status' => $required ? 'required' : 'suggested',
                'hint' => $hint,
            ];
        };
        // 必传 3 张
        $add('license', '营业执照', '四角完整、公章清晰、在有效期内；上传后自动识别并核对公司名称/统一社会信用代码', true);
        $add('id_front', '法人身份证正面（人像面）', '人像面 1 张，姓名与执照法人一致', true);
        $add('id_back', '法人身份证反面（国徽面）', '国徽面 1 张，四角完整、无反光', true);

        $isMeat = (bool)array_intersect($codes, ['11', '12', '13', '14', '15', '16', '17']);
        $isProcessed = (bool)array_intersect($codes, ['21', '22', '23', '24', '25']);
        $isFresh = (bool)array_intersect($codes, ['31', '32']);
        $isDrink = in_array('酒水饮料', $codes, true);
        $isSupply = in_array('餐厨耗材', $codes, true);
        $isImport = (bool)preg_match('/(进口|报关|检疫|境外)/u', $hintText);

        if ($isMeat) {
            $add('cold_chain_proof', '冷链/冷库/工厂证明', '肉禽水产类建议提供冷库、冷链或工厂证明（选填，可后补）');
            $add('test_report', '商品检测报告', '建议提供对应批次的检测报告（选填，可后补）');
        }
        if ($isProcessed || $isFresh || $isDrink) {
            if ($merType === '品牌方/工厂') {
                $add('sc_license', 'SC 生产许可证', '工厂/生产商建议提供 SC 生产许可证（选填，可后补）');
            } else {
                $add('food_license', '食品经营许可证 / 备案 / SC（按实际经营三选一）', '仅销售预包装食品可用备案表；工厂/生产商可用 SC 生产许可证');
            }
            if ($isProcessed) $add('test_report', '商品检测报告', '建议提供对应批次检测报告（选填，可后补）');
        }
        if ($isSupply) {
            $add('test_report', '材质/检测报告', '餐厨耗材建议提供材质或检测报告（选填，可后补）');
            $add('other', '其他资质', '如生产许可、质检证明等（选填，可后补）');
        }
        if ($merType === '品牌方/工厂') {
            $add('sc_license', 'SC 生产许可证', '工厂/生产商建议提供 SC 生产许可证（选填，可后补）');
            $add('brand_auth', '品牌授权/商标', '品牌方/工厂建议提供商标注册证或品牌授权链（选填，可后补）');
        } elseif ($merType === '品牌方') {
            $add('brand_auth', '品牌授权/商标', '品牌方建议提供商标注册证或品牌授权链（选填，可后补）');
        } elseif ($merType === '经销商') {
            $add('brand_auth', '品牌授权/商标', '经销商建议提供上游品牌授权书或进货凭证（选填，可后补）');
        } elseif ($merType === '') {
            $add('brand_auth', '品牌授权/商标', '如经营品牌商品，建议提供品牌授权书或商标证明（选填，可后补）');
        }
        if ($isImport) {
            $add('import_docs', '进口报关单/入境货物检验检疫证明', '涉及进口商品请提供报关单与检疫证明（选填，可后补）');
        }
        $add('other', '其他资质', '如生产许可、质检证明、荣誉资质等（选填，可后补）');
        // 排序：必传 3 张按 license/id_front/id_back；其余按加入顺序
        $ordered = [];
        foreach (['license', 'id_front', 'id_back'] as $k) {
            if (isset($items[$k])) $ordered[] = $items[$k];
        }
        foreach ($items as $k => $it) {
            if (in_array($k, ['license', 'id_front', 'id_back'], true)) continue;
            $ordered[] = $it;
        }
        return $ordered;
    }

    public static function tipsForStep2(array $missing, array $ctx = []): array
    {
        $tips = self::SHOOTING_TIPS;
        $codes = array_values(array_filter(array_map('strval', (array)($ctx['category_codes'] ?? []))));
        $merType = trim((string)($ctx['mer_type'] ?? ''));
        if (array_intersect($codes, ['11', '12', '13', '14', '15', '16', '17'])) {
            $tips[] = '肉禽水产类：建议同步补充冷链/冷库/工厂证明与检测报告（选填，初审前补更顺）';
        }
        if ($merType === '品牌方/工厂') {
            $tips[] = '品牌方/工厂：建议补充 SC 生产许可证与品牌授权/商标';
        }
        $tips[] = '其余资质均为选填、可后补；不影响本次提交，但审核通过前补齐更顺';
        return array_values(array_unique($tips));
    }

    // ================================================================ 补件助手（join-fix）

    /** 审核意见关键词 → 待办映射（按顺序匹配；同一句可命中多条） */
    private static function fixRules(): array
    {
        return [
        ['key' => 'license', 'regex' => '/营业执照|执照/u', 'item' => '营业执照', 'how' => '重新拍摄并上传营业执照：四角完整、公章清晰、无反光/遮挡/不裁边；上传后核对公司名称、统一社会信用代码与执照一致，且在有效期内。', 'line' => '重新拍摄并上传营业执照，确保四角完整、公章清晰、无反光/遮挡/不裁边', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'license']],
            ['key' => 'id_front', 'regex' => '/法人身份证正面|身份证正面|人像面/u', 'item' => '法人身份证正面（人像面）', 'how' => '重新拍摄并上传法人身份证人像面：四角完整、文字清晰、无反光；姓名与营业执照法人一致。', 'line' => '重新拍摄并上传法人身份证人像面（四角完整、文字清晰、无反光）', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'id_front']],
            ['key' => 'id_back', 'regex' => '/法人身份证反面|身份证反面|国徽面/u', 'item' => '法人身份证反面（国徽面）', 'how' => '重新拍摄并上传法人身份证国徽面：四角完整、文字清晰、无反光；有效期与正面对应。', 'line' => '重新拍摄并上传法人身份证国徽面（四角完整、文字清晰、无反光）', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'id_back']],
            ['key' => 'id_both', 'regex' => '/身份证|法人证件/u', 'item' => '法人身份证（人像面+国徽面）', 'how' => '重新拍摄并上传法人身份证人像面与国徽面：四角完整、文字清晰、无反光；姓名与营业执照法人一致、在有效期内。', 'line' => '重新拍摄并上传法人身份证人像面与国徽面（四角完整、文字清晰、无反光）', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'id_front']],
            ['key' => 'food_license', 'regex' => '/食品经营许可证|食品经营许可|食品许可证/u', 'item' => '食品经营许可证', 'how' => '在「更多资质」上传食品经营许可证（清晰完整、在有效期内、经营项目与实际一致）；如为工厂/生产商可改传 SC 生产许可证，仅销售预包装食品可传备案表。', 'line' => '补充上传食品经营许可证（清晰完整、在有效期内）', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'food_license']],
            ['key' => 'food_filing', 'regex' => '/预包装食品.*备案|备案表|食品备案/u', 'item' => '仅销售预包装食品备案表', 'how' => '在「更多资质」上传仅销售预包装食品经营者备案信息采集表（清晰完整、在有效期内）。', 'line' => '补充上传仅销售预包装食品经营者备案信息采集表', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'food_filing']],
            ['key' => 'sc_license', 'regex' => '/\bSC\b|SC生产|生产许可证|生产许可/ui', 'item' => 'SC 生产许可证', 'how' => '在「更多资质」上传 SC 生产许可证（清晰完整、在有效期内、品类与生产范围一致）。', 'line' => '补充上传 SC 生产许可证（清晰完整、在有效期内）', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'sc_license']],
            ['key' => 'brand_auth', 'regex' => '/品牌授权|商标授权|授权书|商标/u', 'item' => '品牌授权/商标', 'how' => '在「更多资质」上传品牌授权书或商标注册证；授权链需能对应到申请主体，且在有效期内。', 'line' => '补充上传品牌授权书或商标注册证（授权链对应申请主体、在有效期内）', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'brand_auth']],
            ['key' => 'cold_chain', 'regex' => '/冷链|冷库|工厂证明|加工厂/u', 'item' => '冷链/冷库/工厂证明', 'how' => '在「更多资质」上传冷库/冷链/工厂证明（如租赁合同、冷库照片、工厂资质等），能体现经营场地与冷链能力。', 'line' => '补充上传冷链/冷库/工厂证明', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'cold_chain_proof']],
            ['key' => 'test_report', 'regex' => '/检测报告|质检报告|检验报告|检测/u', 'item' => '商品检测报告', 'how' => '在「更多资质」上传与经营商品对应的检测报告（清晰完整、在有效期内、批次/品名可对应）。', 'line' => '补充上传对应商品的检测报告（清晰完整、在有效期内）', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'test_report']],
            ['key' => 'import_docs', 'regex' => '/进口报关|报关单|检疫证明|入境货物|进口/u', 'item' => '进口报关单/检疫证明', 'how' => '在「更多资质」上传进口报关单与入境货物检验检疫证明（清晰完整、与商品对应）。', 'line' => '补充上传进口报关单与入境货物检验检疫证明', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'import_docs']],
            ['key' => 'category', 'regex' => '/完整经营类目|经营类目|经营范围|类目|品类|主营/u', 'item' => '经营类目', 'how' => '在「经营类目」重新选择与实物及营业执照经营范围一致的类目（最多 3 个，第 1 个为主营）；不要选择与实物不符的类目。', 'line' => '按实际经营范围调整经营类目（最多 3 个，第 1 个为主营）', 'action' => ['type' => 'field', 'step' => 1, 'field' => 'category']],
        ['key' => 'mer_name', 'regex' => '/店铺名称|店铺名|店名|主体名称|企业名称|商号|执照名称/u', 'item' => '店铺名称', 'how' => '按审核意见修改「店铺名称」；店铺名称可与公司名称不同，如为品牌/简称请在补充说明中说明授权或关系（审核通过后名称不可修改）。', 'line' => '将按审核意见修改店铺名称（如为品牌/简称会在补充说明中说明）', 'action' => ['type' => 'field', 'step' => 1, 'field' => 'mer_name']],
            ['key' => 'contact_name', 'regex' => '/联系人/u', 'item' => '联系人', 'how' => '在「联系人」填写实际负责人姓名（与法人或授权联系人一致）。', 'line' => '更正联系人姓名（与实际负责人一致）', 'action' => ['type' => 'field', 'step' => 1, 'field' => 'contact_name']],
            ['key' => 'contact_phone', 'regex' => '/对外联系方式|联系方式|手机号|手机号码|联系电话/u', 'item' => '对外联系方式', 'how' => '在「手机号」填写可接听的 11 位手机号（默认注册手机号）；买家与审核均使用该号码。', 'line' => '更正对外联系手机号（确保可接通）', 'action' => ['type' => 'field', 'step' => 1, 'field' => 'contact_phone']],
            ['key' => 'contact_wechat', 'regex' => '/微信/u', 'item' => '对外微信号', 'how' => '在「对外微信号」填写可添加的微信号（默认注册手机号，可修改；请勿填写昵称）。', 'line' => '更正对外微信号（确保可添加）', 'action' => ['type' => 'field', 'step' => 1, 'field' => 'contact_wechat']],
            ['key' => 'city', 'regex' => '/所在城市|城市区域|所在区域|地址|城市/u', 'item' => '所在城市区域', 'how' => '在「所在城市区域」重新选择省/市/区（与营业执照住所或实际经营地一致）。', 'line' => '更正所在城市区域（与营业执照住所或实际经营地一致）', 'action' => ['type' => 'field', 'step' => 1, 'field' => 'city']],
            ['key' => 'service_time', 'regex' => '/服务时段|营业时间/u', 'item' => '服务时段', 'how' => '在「服务时段」选择或自定义可联系时段（如 08:00-18:00；结束时间需晚于开始时间）。', 'line' => '更正服务时段（确保审核与买家可在该时段联系到）', 'action' => ['type' => 'field', 'step' => 1, 'field' => 'service_time']],
        ['key' => 'finance', 'regex' => '/财税|开票|发票|税号|对公|收款|银行账户|账户信息/u', 'item' => '收款与开票信息', 'how' => '在「结算与开票」补充对公账户/开票信息：对公账户开户名称与公司名称一致；开票信息与税务登记一致；选「暂不开票」可跳过。', 'line' => '补充/更正结算收款与开票信息（开户名称与公司名称一致）', 'action' => ['type' => 'field', 'step' => 3, 'field' => 'invoice_title']],
            ['key' => 'brand_name', 'regex' => '/品牌名称|品牌信息/u', 'item' => '品牌信息/品牌授权', 'how' => '在「补充说明」写明品牌名称与授权关系；品牌方/工厂/经销商请在「更多资质」补充品牌授权书或商标证明。', 'line' => '在补充说明中写明品牌名称与授权关系，并补充品牌授权/商标证明', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'brand_auth']],
            ['key' => 'site', 'regex' => '/场地照片|场地|门头|工厂照片|图集/u', 'item' => '场地/照片资料', 'how' => '当前入驻向导不收集场地照片；请在「补充说明」写明场地/冷库/工厂情况，或审核通过后在「商户中心 → 商户资料」补充。', 'line' => '场地/冷库情况在补充说明中说明（审核通过后在商户中心补充照片）', 'action' => ['type' => 'none', 'step' => 0, 'field' => '']],
            ['key' => 'product', 'regex' => '/商品清单|商品资料|商品信息|商品|包装|标签|净含量|保质期|产地|规格/u', 'item' => '商品资料/包装信息', 'how' => '商品与包装标签信息不在入驻向导中收集；请在「补充说明」写明实际经营商品，或审核通过后在「商户中心 → 商品管理」维护。', 'line' => '实际经营商品/包装信息在补充说明中说明（审核通过后在商品管理维护）', 'action' => ['type' => 'none', 'step' => 0, 'field' => '']],
            ['key' => 'generic_qual', 'regex' => '/资质|证件|材料|(?<!商品)资料/u', 'item' => '资质材料', 'how' => '在「资质与合规」补充/更换审核意见对应的证件：营业执照、法人身份证正反面为必传 3 张；食品经营许可证/备案/SC 按实际经营补充。', 'line' => '在「资质与合规」补充/更换审核意见对应的证件（必传 3 张：营业执照、法人身份证正反面）', 'action' => ['type' => 'field', 'step' => 2, 'field' => 'license']],
        ];
    }

    /** 退回项枚举（admin 下拉）→ 规则 key（精确映射优先） */
    private static function fixItemExact(): array
    {
        return [
            '营业执照' => 'license',
            '法人身份证正面' => 'id_front',
            '法人身份证反面' => 'id_back',
            '食品经营许可证/SC' => 'food_license',
            '品牌授权书' => 'brand_auth',
            '商品检测报告' => 'test_report',
            '冷链/冷库证明' => 'cold_chain',
            '场地照片' => 'site',
            '商品清单' => 'product',
            '对外联系方式' => 'contact_phone',
            '财税/开票信息' => 'finance',
            '完整经营类目' => 'category',
            '品牌名称' => 'brand_name',
        ];
    }

    private static function ruleByKey(string $key): ?array
    {
        foreach (self::fixRules() as $r) {
            if ($r['key'] === $key) return $r;
        }
        return null;
    }

    private static function todoEntry(array $rule): array
    {
        return [
            'item' => $rule['item'],
            'how' => $rule['how'],
            'line' => $rule['line'],
            'action' => $rule['action'],
            'source' => 'rule',
        ];
    }

    private static function fallbackEntry(string $clause): array
    {
        $clean = AiJoinPii::redactText($clause, true);
        $clean = trim((string)preg_replace('/[\s，。；、:：]+/u', ' ', $clean));
        $clean = mb_substr($clean, 0, 24);
        $item = $clean !== '' ? ('按审核意见修改：' . $clean) : '按审核意见补充/修改';
        return [
            'item' => $item,
            'how' => '请对照审核意见补充/修改真实资料；如不确定具体要改哪一项，可先联系平台运营确认。',
            'line' => '按审核意见补充/修改相关真实资料',
            'action' => ['type' => 'none', 'step' => 0, 'field' => ''],
            'source' => 'fallback',
        ];
    }

    public static function splitReasonClauses(string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') return [];
        $parts = preg_split('/[；;。\n\r]+/u', $reason);
        $out = [];
        foreach ((array)$parts as $p) {
            $p = trim((string)$p);
            if ($p !== '' && mb_strlen($p) >= 2) $out[] = $p;
        }
        return $out;
    }

    /**
     * 审核意见/退回项 → todo 待办（1..6 条）。
     * @return array<int,array{item:string,how:string,line:string,action:array,source:string}>
     */
    public static function buildFixTodo(array $apply): array
    {
        $items = $apply['return_items'] ?? [];
        if (is_string($items)) {
            $d = json_decode($items, true);
            $items = is_array($d) ? $d : [];
        }
        $reason = trim((string)($apply['reject_reason'] ?? '')) !== ''
            ? (string)$apply['reject_reason']
            : (string)($apply['return_reason'] ?? '');
        $entries = [];
        $seen = [];
        $add = function (array $e) use (&$entries, &$seen) {
            $k = $e['item'];
            $act = $e['action'] ?? [];
            $type = (string)($act['type'] ?? '');
            $field = (string)($act['field'] ?? '');
            // 身份证（正反面）合并项：替换已有单面/正反面条目，保留最早出现的位置
            if ($k === '法人身份证（人像面+国徽面）') {
                $idx = null;
                foreach ($entries as $i => $x) {
                    $xf = (string)($x['action']['field'] ?? '');
                    $xi = (string)($x['item'] ?? '');
                    if (in_array($xf, ['id_front', 'id_back'], true) || in_array($xi, ['法人身份证正面（人像面）', '法人身份证反面（国徽面）', '法人身份证（人像面+国徽面）'], true)) {
                        if ($idx === null || $i < $idx) $idx = $i;
                        unset($seen[$xi]);
                        unset($entries[$i]);
                    }
                }
                $entries = array_values($entries);
                if (isset($seen[$k])) return;
                if ($idx === null) {
                    if (count($entries) >= self::MAX_TODO) return;
                    $entries[] = $e;
                } else {
                    array_splice($entries, min($idx, count($entries)), 0, [$e]);
                }
                $seen[$k] = true;
                return;
            }
            // 单面身份证：已有合并项或同字段条目 → 跳过
            if ($k === '法人身份证正面（人像面）' || $k === '法人身份证反面（国徽面）') {
                if (isset($seen['法人身份证（人像面+国徽面）'])) return;
                foreach ($entries as $x) {
                    if ($field !== '' && (string)($x['action']['field'] ?? '') === $field) return;
                }
            }
            if (isset($seen[$k])) return;
            // 同 action(step+field) 已存在 → 跳过（避免 generic_qual 与具体证件重复等）
            if ($type === 'field' && $field !== '') {
                foreach ($entries as $x) {
                    $xa = $x['action'] ?? [];
                    if (($xa['type'] ?? '') === 'field' && (int)($xa['step'] ?? 0) === (int)($act['step'] ?? 0) && (string)($xa['field'] ?? '') === $field) return;
                }
            }
            if (count($entries) >= self::MAX_TODO) return;
            $seen[$k] = true;
            $entries[] = $e;
        };
        $exact = self::fixItemExact();
        $rules = self::fixRules();
        $matchRules = function (string $text) use ($rules): array {
            $keys = [];
            foreach ($rules as $r) {
                if (preg_match($r['regex'], $text)) $keys[] = $r['key'];
            }
            // 同一句内的重叠归并：正/反面已命中 → 不再给「身份证（正反面）」；食品经营许可证已命中 → 不再单列 SC
            if (in_array('id_front', $keys, true) || in_array('id_back', $keys, true)) {
                $keys = array_values(array_diff($keys, ['id_both']));
            }
            if (in_array('food_license', $keys, true) && in_array('sc_license', $keys, true) && mb_strpos($text, '食品经营许可证') !== false) {
                $keys = array_values(array_diff($keys, ['sc_license']));
            }
            return array_values(array_unique($keys));
        };
        // 1) 结构化退回项（admin 下拉/历史 AI 缺项）
        foreach ((array)$items as $it) {
            $it = trim((string)$it);
            if ($it === '') continue;
            if (isset($exact[$it])) {
                $rule = self::ruleByKey($exact[$it]);
                if ($rule) {
                    $add(self::todoEntry($rule));
                    continue;
                }
            }
            $matched = false;
            foreach ($matchRules($it) as $key) {
                $rule = self::ruleByKey($key);
                if ($rule) {
                    $add(self::todoEntry($rule));
                    $matched = true;
                }
            }
            if (!$matched) $add(self::fallbackEntry($it));
        }
        // 2) 自由文本原因逐句映射（一句可命中多条）
        foreach (self::splitReasonClauses($reason) as $clause) {
            $matched = false;
            foreach ($matchRules($clause) as $key) {
                $rule = self::ruleByKey($key);
                if ($rule) {
                    $add(self::todoEntry($rule));
                    $matched = true;
                }
            }
            if (!$matched) $add(self::fallbackEntry($clause));
        }
        if (!$entries) {
            $entries[] = [
                'item' => '按审核意见补充/修改',
                'how' => '请对照审核意见补充真实、完整的资料后重新提交；如审核意见为空或不清楚，请先联系平台运营确认。',
                'line' => '按审核意见补充/修改相关真实资料',
                'action' => ['type' => 'none', 'step' => 0, 'field' => ''],
                'source' => 'fallback',
            ];
        }
        return $entries;
    }

    /** 补件核对清单（结合申请已有资质与待办） */
    public static function buildFixChecklist(array $apply, array $todo): array
    {
        $quals = $apply['qualifications'] ?? [];
        if (is_string($quals)) {
            $d = json_decode($quals, true);
            $quals = is_array($d) ? $d : [];
        }
        $q = function (string $k) use ($quals): bool {
            return !empty($quals[$k]) && is_array($quals[$k]) && count($quals[$k]) > 0;
        };
        $todoText = '';
        $todoFields = [];
        foreach ($todo as $t) {
            $todoText .= ' ' . (string)($t['item'] ?? '') . ' ' . (string)($t['how'] ?? '');
            $f = (string)($t['action']['field'] ?? '');
            if ($f !== '') $todoFields[$f] = true;
        }
        $flagId = isset($todoFields['id_front']) || isset($todoFields['id_back']) || mb_strpos($todoText, '身份证') !== false;
        $flagLicense = isset($todoFields['license']) || mb_strpos($todoText, '营业执照') !== false;
        $flagFood = isset($todoFields['food_license']) || isset($todoFields['food_filing']) || isset($todoFields['sc_license']) || (bool)preg_match('/(食品经营|食品许可|\bSC\b|备案)/u', $todoText);
        $flagCold = isset($todoFields['cold_chain_proof']) || (bool)preg_match('/(冷链|冷库|工厂)/u', $todoText);
        $flagBrand = isset($todoFields['brand_auth']) || (bool)preg_match('/(品牌|授权|商标)/u', $todoText);
        $flagReport = isset($todoFields['test_report']) || (bool)preg_match('/(检测|质检)/u', $todoText);
        $flagImport = isset($todoFields['import_docs']) || (bool)preg_match('/(进口|报关|检疫)/u', $todoText);
        $out = [];
        $out[] = ['key' => 'license', 'label' => '营业执照', 'status' => ($flagLicense || !$q('license')) ? 'todo' : 'ok', 'hint' => $flagLicense ? '按审核意见重拍/更换' : ($q('license') ? '已上传，核对四角完整、公章清晰' : '必传，请上传')];
        $out[] = ['key' => 'id_front', 'label' => '法人身份证正面（人像面）', 'status' => ($flagId || !$q('id_front')) ? 'todo' : 'ok', 'hint' => $flagId ? '按审核意见重拍/更换' : ($q('id_front') ? '已上传，核对清晰完整' : '必传，请上传')];
        $out[] = ['key' => 'id_back', 'label' => '法人身份证反面（国徽面）', 'status' => ($flagId || !$q('id_back')) ? 'todo' : 'ok', 'hint' => $flagId ? '按审核意见重拍/更换' : ($q('id_back') ? '已上传，核对清晰完整' : '必传，请上传')];
        $foodUploaded = $q('food_license') || $q('food_filing') || $q('sc_license');
        $out[] = ['key' => 'food', 'label' => '食品经营许可证 / 备案 / SC（如适用）', 'status' => $flagFood ? 'todo' : ($foodUploaded ? 'ok' : 'info'), 'hint' => $flagFood ? '按审核意见补充/更换' : ($foodUploaded ? '已上传' : '选填，可按实际经营补充')];
        if ($flagCold || $q('cold_chain_proof')) {
            $out[] = ['key' => 'cold_chain', 'label' => '冷链/冷库/工厂证明', 'status' => $flagCold ? 'todo' : 'ok', 'hint' => $flagCold ? '按审核意见补充/更换' : '已上传'];
        }
        if ($flagBrand || $q('brand_auth')) {
            $out[] = ['key' => 'brand_auth', 'label' => '品牌授权/商标', 'status' => $flagBrand ? 'todo' : 'ok', 'hint' => $flagBrand ? '按审核意见补充/更换' : '已上传'];
        }
        if ($flagReport || $q('test_report')) {
            $out[] = ['key' => 'test_report', 'label' => '商品检测报告', 'status' => $flagReport ? 'todo' : 'ok', 'hint' => $flagReport ? '按审核意见补充/更换' : '已上传'];
        }
        if ($flagImport || $q('import_docs')) {
            $out[] = ['key' => 'import_docs', 'label' => '进口报关单/检疫证明', 'status' => $flagImport ? 'todo' : 'ok', 'hint' => $flagImport ? '按审核意见补充/更换' : '已上传'];
        }
        $out[] = ['key' => 'items_done', 'label' => '已按待办逐项完成补充/修改', 'status' => 'todo', 'hint' => '共 ' . count($todo) . ' 项待办，逐项核对'];
        $out[] = ['key' => 'script', 'label' => '核对补充说明话术（可复制填写）', 'status' => 'info', 'hint' => 'AI 草拟，请核对后使用；不会自动提交或发送'];
        $out[] = ['key' => 'resubmit', 'label' => '在入驻进度页重新提交', 'status' => 'todo', 'hint' => '提交后平台 1–2 个工作日复核'];
        return $out;
    }

    /** 补充说明话术模板（不虚构已完成事项；不承诺通过） */
    public static function buildFixScript(array $apply, array $todo): string
    {
        $id = (int)($apply['id'] ?? 0);
        $no = 'RZ' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
        $name = trim((string)($apply['mer_name'] ?? ''));
        $name = AiJoinPii::redactText($name, false);
        if ($name !== '' && AiJoinPii::scanPii($name)) $name = '';
        if ($name === '') $name = '您的门店';
        $lines = [];
        $lines[] = '【补充/修改说明】';
        $lines[] = '审核老师您好，关于我的入驻申请（编号 ' . $no . '，门店「' . $name . '」）的审核意见，我已核对，补充/修改说明如下：';
        $i = 1;
        foreach ($todo as $t) {
            $line = trim((string)($t['line'] ?? ''));
            if ($line === '') $line = trim((string)($t['item'] ?? ''));
            if ($line === '') continue;
            $lines[] = $i . '. ' . $line . '；';
            $i++;
            if ($i > 7) break;
        }
        $lines[] = '以上内容均为真实情况，我会在完成补充/修改后重新提交，烦请复核；如仍需补充，请告知，我会尽快配合。感谢！';
        $script = implode("\n", $lines);
        $script = AiJoinPii::redactText($script, true);
        return mb_substr($script, 0, 500);
    }

    public static function fixTips(array $apply, array $todo): array
    {
        $tips = [];
        $status = (int)($apply['status'] ?? 0);
        $stage = (int)($apply['return_stage'] ?? 0);
        if ($status === 4) {
            $tips[] = '本次申请已驳回：可补充真实资料后重新提交；如对结果有异议，可联系平台运营复核。';
        } elseif ($stage > 0 && isset(self::STAGE_NAMES[$stage])) {
            $tips[] = '本次退回阶段：' . self::STAGE_NAMES[$stage] . '，请优先处理该阶段资料。';
        }
        $tips[] = '请先按待办逐项完成补充/修改，再复制补充说明并重新提交（AI 不会自动提交或发送）。';
        $tips[] = '证件类请用相机拍摄原件：四角完整、公章/文字清晰、无反光、无遮挡、不裁边；不要翻拍屏幕或截图。';
        $tips[] = '补充说明请写真实情况，不要写「保证通过」「包过」等承诺；不确定的请先联系平台运营确认。';
        $tips[] = '重新提交后平台会重新复核，请留意「入驻进度」与站内消息。';
        if (count($todo) >= self::MAX_TODO) {
            $tips[] = '审核意见较多，已按要点归并；如未列全，请以审核意见原文为准。';
        }
        return array_values(array_unique($tips));
    }

    public static function fixStageName(int $stage): string
    {
        return self::STAGE_NAMES[$stage] ?? '';
    }

    // ================================================================ 图片本地规则检查（绝不收图片 URL/文件）

    const IMAGE_SLOTS = [
        'license' => '营业执照',
        'id_front' => '法人身份证正面',
        'id_back' => '法人身份证反面',
        'food_license' => '食品经营许可证',
        'food_filing' => '仅销售预包装食品备案表',
        'sc_license' => 'SC 生产许可证',
        'import_docs' => '进口报关单/检疫证明',
        'brand_auth' => '品牌授权/商标',
        'test_report' => '商品检测报告',
        'cold_chain_proof' => '冷链/冷库/工厂证明',
        'other' => '其他资质',
    ];
    const IMAGE_REQUIRED = ['license', 'id_front', 'id_back'];
    const IMAGE_ALLOWED_KEYS = ['slot', 'width', 'height', 'bytes', 'mime'];
    const IMAGE_DROP_KEYS = ['url', 'path', 'file', 'file_url', 'image', 'image_url', 'src', 'base64', 'data', 'thumb', 'tempFilePath', 'oss', 'key'];

    /**
     * 仅接收 images_meta：[{slot,width,height,bytes}]；URL/文件/base64 等字段一律丢弃。
     */
    public static function sanitizeImagesMeta($raw): array
    {
        $list = is_array($raw) ? $raw : [];
        $out = [];
        $droppedKeys = 0;
        $ignoredItems = 0;
        foreach (array_slice($list, 0, 20) as $item) {
            if (!is_array($item)) {
                $ignoredItems++;
                continue;
            }
            $clean = [];
            $slot = trim((string)($item['slot'] ?? ''));
            if (!isset(self::IMAGE_SLOTS[$slot])) {
                $ignoredItems++;
                continue;
            }
            $clean['slot'] = $slot;
            $w = (int)($item['width'] ?? 0);
            $h = (int)($item['height'] ?? 0);
            $b = (int)($item['bytes'] ?? 0);
            $clean['width'] = max(0, min(20000, $w));
            $clean['height'] = max(0, min(20000, $h));
            $clean['bytes'] = max(0, min(50 * 1024 * 1024, $b));
            $mime = trim((string)($item['mime'] ?? ''));
            if ($mime !== '' && preg_match('#^image/[a-z0-9.+-]{2,20}$#i', $mime)) $clean['mime'] = strtolower($mime);
            foreach ($item as $k => $v) {
                if (in_array((string)$k, self::IMAGE_DROP_KEYS, true)) $droppedKeys++;
            }
            $out[] = $clean;
        }
        return ['items' => $out, 'dropped_keys' => $droppedKeys, 'ignored_items' => $ignoredItems];
    }

    /**
     * 本地图片规则检查：过小/比例异常/疑似截图/缺槽位；不调用模型、不接触图片本体/URL。
     */
    public static function materialCheck(array $imagesMeta): array
    {
        $san = self::sanitizeImagesMeta($imagesMeta);
        $items = $san['items'];
        $bySlot = [];
        foreach ($items as $it) $bySlot[$it['slot']] = $it;
        $checks = [];
        $missing = [];
        $ok = true;
        $required = self::IMAGE_REQUIRED;
        foreach ($required as $slot) {
            if (!isset($bySlot[$slot])) {
                $missing[] = ['slot' => $slot, 'label' => self::IMAGE_SLOTS[$slot], 'required' => true];
                $ok = false;
            }
        }
        foreach ($bySlot as $slot => $it) {
            $label = self::IMAGE_SLOTS[$slot] ?? $slot;
            $w = (int)$it['width'];
            $h = (int)$it['height'];
            $b = (int)$it['bytes'];
            $issues = [];
            $isReq = in_array($slot, $required, true);
            $minSide = min($w, $h);
            $maxSide = max($w, $h);
            $ratio = $minSide > 0 ? round($maxSide / $minSide, 2) : 0;
            if ($w <= 0 || $h <= 0) {
                $issues[] = ['code' => 'no_size', 'level' => 'warn', 'message' => '未取到图片宽高，无法做清晰度检查，请肉眼确认清晰完整'];
            } else {
                if ($minSide < 320) {
                    $issues[] = ['code' => 'too_small', 'level' => 'warn', 'message' => '图片分辨率偏低（' . $w . '×' . $h . '，短边 ' . $minSide . 'px），建议上传原图更清晰（不阻塞提交）'];
                }
                if ($b > 0 && $b < 30 * 1024) {
                    $issues[] = ['code' => 'low_bytes', 'level' => 'warn', 'message' => '文件较小（' . max(1, (int)round($b / 1024)) . 'KB），可能被压缩过度，建议上传原图'];
                }
                if ($ratio > 3.5 || $ratio < 0.28) {
                    $issues[] = ['code' => 'bad_ratio', 'level' => 'warn', 'message' => '画面比例偏长（' . $w . '×' . $h . '），请确认拍摄完整（不阻塞提交）'];
                }
                $screenshot = false;
                // 2026-12-21 热修：身份证横拍/竖拍都正常，不参与「疑似截图/竖长图」判定
                $isIdCardSlot = in_array($slot, ['id_front', 'id_back'], true);
                if ($isReq && !$isIdCardSlot) {
                    if ($h > $w && ($h / max(1, $w)) >= 1.85) $screenshot = true;
                    if ($ratio >= 2.3) $screenshot = true;
                    if (in_array($w, [720, 750, 828, 1080, 1170, 1242, 1284, 1290], true) && $h > $w * 1.6) $screenshot = true;
                }
                if ($screenshot) {
                    $issues[] = ['code' => 'screenshot_suspect', 'level' => 'warn', 'message' => '疑似手机截图/竖长图，请用相机拍摄证件原件（四角完整、不裁边、不翻拍屏幕）'];
                }
                if (in_array($slot, ['id_front', 'id_back'], true) && $h > $w) {
                    $issues[] = ['code' => 'portrait', 'level' => 'warn', 'message' => '身份证建议横版拍摄，确保人像面/国徽面完整清晰'];
                }
                if ($isReq && $ratio <= 3.5 && $ratio >= 0.28 && !$screenshot && $minSide >= 320 && !($b > 0 && $b < 30 * 1024)) {
                    $issues[] = ['code' => 'ok', 'level' => 'ok', 'message' => '尺寸与比例正常；请再确认四角完整、公章/文字清晰、无反光遮挡'];
                }
            }
            $level = 'ok';
            foreach ($issues as $is) {
                if ($is['level'] === 'error') {
                    $level = 'error';
                    break;
                }
                if ($is['level'] === 'warn') $level = 'warn';
            }
            if ($level === 'error') $ok = false;
            $checks[] = [
                'slot' => $slot,
                'label' => $label,
                'required' => $isReq,
                'width' => $w,
                'height' => $h,
                'bytes' => $b,
                'ratio' => $ratio,
                'level' => $level,
                'issues' => $issues,
            ];
        }
        // 建议槽位（非必传）缺失不阻塞
        foreach (['food_license', 'cold_chain_proof', 'brand_auth', 'test_report'] as $slot) {
            if (!isset($bySlot[$slot])) {
                $missing[] = ['slot' => $slot, 'label' => self::IMAGE_SLOTS[$slot], 'required' => false];
            }
        }
        $tips = [
            '四角完整、公章/文字清晰、无反光、不遮挡、不裁边；用相机拍原件，不要翻拍屏幕或截图',
            '必传 3 张：营业执照、法人身份证正面（人像面）、法人身份证反面（国徽面）',
            '图片仅在本机做尺寸/比例检查，不上传 AI 模型；上传仍走原有资质上传接口',
        ];
        $summary = $ok ? '图片尺寸/比例检查通过；请再核对四角完整、清晰、无反光' : '有图片未通过本地检查，请按提示重拍后再上传';
        if ($missing) {
            $reqMissing = array_values(array_filter($missing, function ($m) {
                return !empty($m['required']);
            }));
            if ($reqMissing) {
                $summary = '还缺必传图片：' . implode('、', array_map(function ($m) {
                    return $m['label'];
                }, $reqMissing)) . '；请上传后再提交';
            }
        }
        return [
            'ok' => $ok,
            'checks' => $checks,
            'missing' => $missing,
            'tips' => $tips,
            'summary' => $summary,
            'ignored_items' => (int)$san['ignored_items'],
            'dropped_keys' => (int)$san['dropped_keys'],
            'rules_version' => self::RULE_VERSION,
        ];
    }

    // ================================================================ 话术安全

    public static function isSafeScript(string $text): bool
    {
        $t = trim($text);
        if ($t === '') return false;
        if (AiJoinPii::scanPii($t, true)) return false;
        if (preg_match('/(保证通过|保证过审|包过|包过审|百分百|100%通过|一定通过|必过|稳过|绝对通过|已审核通过|已通过审核|内部关系|付费加急|加急通过|内部渠道)/u', $t)) return false;
        return true;
    }
}
