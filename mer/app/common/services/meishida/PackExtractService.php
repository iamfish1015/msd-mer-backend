<?php
// +----------------------------------------------------------------------
// | 每食达 L2 AI 录入助手：商品包装图参数提取服务
// | 入口：POST /api/meishida/pack/extract（商户小程序「发布商品」页）
// | 依赖：复用 app\common\services\meishida\MeishidaAiService::vision()，不新建 AI 客户端
// | 红线：AI 关闭 / 调用失败 / 超时 / 频控 → 只返回降级标记（enabled/failed），
// |       绝不抛 500、绝不阻塞商户发布（前端收到失败即保持原表单走手填）
// | 输出字段（旧 8 项保持原 key/顺序不变；1.0.267 追加 4 项 → 12 项，向后兼容）：
// |           product_name / brand / net_content / spec / origin / shelf_life /
// |           storage / ingredients / exec_standard / sc / manufacturer / package / confidence
// | 1.0.267（W3）最小增量：仅扩 FIELD_LIMITS + prompt + PROMPT_VERSION；旧字段、旧返回、旧调用、频控/日志/降级逻辑不变。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class PackExtractService
{
    /** 视觉模型默认值（仅用于日志标注；实际模型以 MeishidaAiService 配置为准） */
    const MODEL_LABEL = 'qwen3-vl-plus';
    /** Prompt 版本：改动 prompt 文本必须递增，便于日志回溯准确率（1.0.267：扩 4 字段 → v2） */
    const PROMPT_VERSION = 'v2';
    /** 频控：同一 uid 每 10 分钟最多 10 次（Cache 固定窗口计数） */
    const RATE_LIMIT = 10;
    const RATE_WINDOW = 600;
    /** 多图串行识别总预算（秒）：防止 5 图 × 单次 60s 拖垮 HTTP 请求 */
    const TIME_BUDGET = 45;
    /** 识别日志表（think-orm 自动加 DB_PREFIX=eb_） */
    const LOG_TABLE = 'meishida_pack_ocr_log';
    /** 允许提取的字段及长度上限（配料表原文可能较长，单独放宽到 500）
     *  1.0.267：末尾追加 exec_standard / sc / manufacturer / package（旧 8 项 key/顺序不变；旧客户端忽略新增 key 即可） */
    const FIELD_LIMITS = [
        'product_name' => 60,
        'brand' => 64,
        'net_content' => 64,
        'spec' => 64,
        'origin' => 64,
        'shelf_life' => 64,
        'storage' => 64,
        'ingredients' => 500,
        'exec_standard' => 64,
        'sc' => 64,
        'manufacturer' => 128,
        'package' => 64,
    ];
    /** 模型可能返回的「空值」占位写法，统一归一为 null */
    const EMPTY_VALUES = ['', 'null', 'NULL', 'Null', '无', '无。', '-', '—', 'N/A', 'n/a', 'unknown', 'Unknown', '未知', '不详'];

    /** @var MeishidaAiService */
    protected $ai;

    public function __construct(MeishidaAiService $ai)
    {
        $this->ai = $ai;
    }

    /**
     * 总开关：后台配置 msd_ai_enabled（systemConfigNoCache 不读缓存，改配置即时生效）。
     * 未配置 / 非 '1' / 读配置异常 一律视为关闭。
     */
    public function enabled(): bool
    {
        try {
            return systemConfigNoCache('msd_ai_enabled') === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 识别 prompt：只提取包装上可见信息，不推测，缺失返回 null */
    public function prompt(): string
    {
        return '你是每食达（B2B 冻品供应链）的商品包装信息识别助手。'
            . '请只根据图片中商品包装上真实可见的文字提取商品参数，不要推测、不要补全、不要编造。'
            . '看不清或图片中没有的字段必须返回 null。'
            . '只输出一个 JSON 对象，不要输出解释，不要用 Markdown 代码块包裹。'
            . 'JSON 字段（全部必带，缺内容填 null）：'
            . '{'
            . '"product_name":"商品名称","brand":"品牌","net_content":"净含量（如 500g/袋）",'
            . '"spec":"规格（如 500g×20袋/件）","origin":"产地","shelf_life":"保质期（如 12个月）",'
            . '"storage":"储存条件（如 -18℃冷冻）","ingredients":"配料表（原样摘录）",'
            . '"exec_standard":"执行标准（如 GB 2707）","sc":"生产许可证编号（SC 开头，如 SC10445010200123）",'
            . '"manufacturer":"生产商/生产者（包装上的生产者或制造商名称）","package":"包装方式（如 10kg/箱、500g×20袋/件）",'
            . '"confidence":0.0'
            . '}。'
            . '规则：1) 只提取包装上可见信息，不推测；2) 缺失字段返回 null；'
            . '3) 数值与单位保留包装原始写法，不要换算；'
            . '4) 一张图可能只是包装的正面/背面/侧面之一，只取该面可见内容；'
            . '5) confidence 是你对本次整体识别结果的置信度，0-1 之间的小数；'
            . '6) sc 只在包装上清晰印有 SC 编号时原样摘录，看不清或没有就返回 null，不要猜测补全；'
            . '7) manufacturer 只取包装上标注的生产者/制造商名称，不要用品牌名代替；'
            . '8) package 描述包装方式/规格（如 10kg/箱、500g×20袋/件），不要与净含量混填；'
            . '9) 1.0.267 新增 4 项未识别时返回 null，不要编造。';
    }

    /**
     * 主流程：返回给控制器的 data 数组。
     * - 关闭：['enabled' => false]
     * - 失败：['enabled' => true, 'failed' => true, 'msg' => '...']（HTTP 仍为 200）
     * - 成功：['enabled' => true, 'failed' => false, 'fields' => [...]]
     *
     * @param int $uid 当前登录用户 UID（商户账号或商户员工账号）
     * @param string[] $images 1-5 张 http(s) 图片 URL
     * @return array
     */
    public function extract(int $uid, array $images): array
    {
        $started = microtime(true);
        if (!$this->enabled()) {
            // 关闭态不写 AI 日志（未发生 AI 调用）；前端按 enabled=false 静默降级手填
            return ['enabled' => false];
        }

        if ($this->rateLimited($uid)) {
            $this->writeLog($uid, $images, 3, 'rate_limited', $this->elapsedMs($started), 0.0, []);
            return [
                'enabled' => true,
                'failed' => true,
                'msg' => '识别太频繁，请稍后再试或手动填写',
                'duration_ms' => $this->elapsedMs($started),
            ];
        }

        $merged = array_fill_keys(array_keys(self::FIELD_LIMITS), null);
        $confidences = [];
        $successCalls = 0;
        $lastError = '';
        $deadline = $started + self::TIME_BUDGET;
        foreach ($images as $url) {
            if (microtime(true) > $deadline) {
                if ($lastError === '') $lastError = '识别超时';
                break;
            }
            $one = $this->extractOne((string)$url);
            if (empty($one['ok'])) {
                $lastError = (string)($one['msg'] ?? 'AI 调用失败');
                continue;
            }
            $successCalls++;
            $merged = $this->mergeFields($merged, (array)$one['fields']);
            if ((float)$one['confidence'] > 0) $confidences[] = (float)$one['confidence'];
            if ($this->filledCount($merged) >= count(self::FIELD_LIMITS)) break;
        }

        $found = $this->filledCount($merged);
        if ($successCalls === 0) {
            $reason = $lastError !== '' ? $lastError : 'vision 调用失败';
            $this->writeLog($uid, $images, 0, $reason, $this->elapsedMs($started), 0.0, $merged);
            return [
                'enabled' => true,
                'failed' => true,
                'msg' => '识别失败，请手动填写',
                'duration_ms' => $this->elapsedMs($started),
            ];
        }
        if ($found === 0) {
            $this->writeLog($uid, $images, 0, 'no_field_recognized', $this->elapsedMs($started), 0.0, $merged);
            return [
                'enabled' => true,
                'failed' => true,
                'msg' => '未识别到包装信息，请手动填写',
                'duration_ms' => $this->elapsedMs($started),
            ];
        }

        $confidence = 0.0;
        if ($confidences) {
            $confidence = round(array_sum($confidences) / count($confidences), 2);
            if ($confidence < 0) $confidence = 0.0;
            if ($confidence > 1) $confidence = 1.0;
        }
        $fields = [];
        foreach (self::FIELD_LIMITS as $key => $maxLength) {
            $fields[$key] = $merged[$key];
        }
        $fields['confidence'] = $confidence;

        $this->writeLog($uid, $images, 1, '', $this->elapsedMs($started), $confidence, $fields);

        return [
            'enabled' => true,
            'failed' => false,
            'fields' => $fields,
            'model' => self::MODEL_LABEL,
            'prompt_version' => self::PROMPT_VERSION,
            'duration_ms' => $this->elapsedMs($started),
        ];
    }

    /**
     * 单图识别：调用复用 MeishidaAiService::vision()，解析 JSON 并归一化字段。
     *
     * @param string $imageUrl
     * @return array{ok:bool,msg:string,fields:array,confidence:float}
     */
    protected function extractOne(string $imageUrl): array
    {
        try {
            $res = $this->ai->vision($imageUrl, $this->prompt());
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => '识别服务异常', 'fields' => [], 'confidence' => 0.0];
        }
        if (empty($res['ok'])) {
            $msg = trim((string)($res['msg'] ?? ''));
            return [
                'ok' => false,
                'msg' => $msg !== '' ? $msg : '识别服务不可用',
                'fields' => [],
                'confidence' => 0.0,
            ];
        }

        $raw = is_array($res['data'] ?? null) ? $res['data'] : [];
        $choice = (isset($raw['choices']) && is_array($raw['choices'])) ? ($raw['choices'][0] ?? []) : [];
        $content = (is_array($choice) && isset($choice['message']['content'])) ? $choice['message']['content'] : '';
        if (is_array($content)) {
            // 兼容分段 content（[{type:text,text:...}]）
            $text = '';
            foreach ($content as $part) {
                if (is_array($part) && isset($part['text'])) {
                    $text .= (string)$part['text'];
                } elseif (is_string($part)) {
                    $text .= $part;
                }
            }
            $content = $text;
        }
        $text = trim((string)$content);
        $text = preg_replace('/```(?:json)?/i', '', $text);
        $text = trim((string)$text);
        if ($text === '') {
            return ['ok' => false, 'msg' => '识别结果为空', 'fields' => [], 'confidence' => 0.0];
        }

        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return ['ok' => false, 'msg' => '识别结果非 JSON', 'fields' => [], 'confidence' => 0.0];
        }
        $json = json_decode(substr($text, $start, $end - $start + 1), true);
        if (!is_array($json)) {
            return ['ok' => false, 'msg' => '识别结果解析失败', 'fields' => [], 'confidence' => 0.0];
        }

        return array_merge(
            $this->normalize($json),
            ['ok' => true, 'msg' => '']
        );
    }

    /** 字段归一化：非标量转字符串、占位空值转 null、按上限截断、confidence 夹取 0-1 */
    protected function normalize(array $raw): array
    {
        $fields = [];
        foreach (self::FIELD_LIMITS as $key => $maxLength) {
            $value = $raw[$key] ?? null;
            if (is_array($value)) {
                $parts = [];
                foreach ($value as $item) {
                    if (is_scalar($item)) $parts[] = trim((string)$item);
                }
                $value = implode('；', $parts);
            }
            if (!is_scalar($value) && $value !== null) $value = '';
            $value = trim((string)$value);
            if (in_array($value, self::EMPTY_VALUES, true)) {
                $fields[$key] = null;
                continue;
            }
            $fields[$key] = mb_substr($value, 0, $maxLength);
        }
        $confidence = isset($raw['confidence']) && is_numeric($raw['confidence']) ? (float)$raw['confidence'] : 0.0;
        if ($confidence > 1) $confidence = $confidence > 100 ? 0.0 : round($confidence / 100, 2);
        if ($confidence < 0) $confidence = 0.0;
        if ($confidence > 1) $confidence = 1.0;

        return ['fields' => $fields, 'confidence' => $confidence];
    }

    /** 多图合并：先到先得，后续图片只补空字段（front/back/side 各取所需） */
    protected function mergeFields(array $base, array $next): array
    {
        foreach (self::FIELD_LIMITS as $key => $maxLength) {
            if (!empty($base[$key])) continue;
            $value = $next[$key] ?? null;
            if (is_string($value) && $value !== '') $base[$key] = $value;
        }
        return $base;
    }

    protected function filledCount(array $fields): int
    {
        $count = 0;
        foreach (self::FIELD_LIMITS as $key => $maxLength) {
            if (!empty($fields[$key])) $count++;
        }
        return $count;
    }

    /** 频控计数：Cache 固定 10 分钟窗口；缓存异常时放行（不阻塞发布优先） */
    protected function rateLimited(int $uid): bool
    {
        $bucket = (int)floor(time() / self::RATE_WINDOW);
        $key = 'msd_pack_ocr_uid' . $uid . '_' . $bucket;
        try {
            $used = (int)Cache::get($key, 0);
            if ($used >= self::RATE_LIMIT) return true;
            Cache::set($key, $used + 1, self::RATE_WINDOW);
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    protected function elapsedMs(float $started): int
    {
        return (int)round((microtime(true) - $started) * 1000);
    }

    /**
     * 写识别日志（新表 eb_meishida_pack_ocr_log，风格对齐 msd_cate_ai_log）。
     * 日志失败绝不影响主流程：表未建 / DB 异常只记系统日志。
     *
     * @param int $uid
     * @param string[] $images
     * @param int $status 1成功 0失败 3频控拦截（2=关闭未调用，暂不落库）
     * @param string $reason 失败原因（截断，不含任何密钥）
     * @param int $durationMs
     * @param float $confidence
     * @param array $fields
     */
    protected function writeLog(int $uid, array $images, int $status, string $reason, int $durationMs, float $confidence, array $fields): void
    {
        try {
            $detail = $fields ? json_encode($fields, JSON_UNESCAPED_UNICODE) : '';
            if (!is_string($detail)) $detail = '';
            Db::name(self::LOG_TABLE)->insert([
                'uid' => $uid,
                'source' => 'ai',
                'image_count' => count($images),
                'image_urls' => mb_substr(implode(',', $images), 0, 1000),
                'prompt_version' => self::PROMPT_VERSION,
                'model' => self::MODEL_LABEL,
                'status' => $status,
                'fail_reason' => mb_substr($reason, 0, 255),
                'duration_ms' => max(0, $durationMs),
                'confidence' => round(max(0.0, min(1.0, $confidence)), 2),
                'fields_json' => mb_substr($detail, 0, 2000),
                'ip' => mb_substr((string)request()->ip(), 0, 46),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_pack_ocr] 日志写入失败：' . $e->getMessage());
            } catch (\Throwable $ignore) {
                // 系统日志也不可用时静默：AI 主流程不受影响
            }
        }
    }
}
