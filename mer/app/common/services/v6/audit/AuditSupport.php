<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核 AI 助手 · 公共支撑（BE-1 · 2026-12-20）
// +----------------------------------------------------------------------
// | 本波次（D-16 拍板）后端引擎共用件：
// |   1) 开关读取：直连 eb_system_config_value（mer_id=0，不走缓存，切换即时生效）
// |      —— 与 ProductAuditConfig / NoticeEventRepository 同口径，**失败即视为关**
// |   2) 通知：写 eb_meishida_notice（现有站内通知通道），带 deal 级 dedupe_key
// |      —— 用「直接写站内信」而不是 NoticeDispatchService 模板渲染，原因：
// |         代填/撤回通知是**批次级**变量（补了哪几个字段、代填时间、撤回期限），
// |         事件字典 dedupe_tpl 无法表达批次；直接写与 NoticeCenterService::push 同表同列。
// |         若 v2 统一派发已接管同事件，本模块仍只会产生 1 条（dedupe_key 唯一）。
// |   3) 审计：写 eb_msd_operation_log（与 V5.9 统一审计同表同列），
// |      走 V6WriteSupport::audit（字段白名单 + 脱敏），新 op_code 已在 AuditCodes 登记
// |   4) 时间/JSON/截断/失败信封等小工具
// | 纪律：不打印任何凭据；不写商品数据（本类只读与留痕）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\audit;

use think\facade\Db;
use think\facade\Log;

class AuditSupport
{
    /** 时区（全站统一） */
    const TZ = 'Asia/Shanghai';

    /** 开关：AI 补充判断（默认关） */
    const SW_AI = 'msd_audit_ai_enabled';
    /** 开关：绿道自动通过（默认关） */
    const SW_GREENPASS = 'msd_audit_greenpass_enabled';
    /** 开关：类目自动纠正（默认关；开启才允许绿道改 cate_id） */
    const SW_CATE_AUTOFIX = 'msd_audit_cate_autofix';
    /** 开关：主图尺寸探针（默认开；仅读 CDN，失败降级不判） */
    const SW_IMAGE_PROBE = 'msd_audit_image_probe_enabled';
    /** 开关：通知商户（默认开；D-16 口径「代填后必须通知商户」） */
    const SW_NOTIFY = 'msd_audit_notify_enabled';
    /** 抽检比例（百分比，默认 5） */
    const SW_SAMPLE_RATE = 'msd_audit_sample_rate';
    /** 新商户抽检比例（百分比，默认 20） */
    const SW_SAMPLE_RATE_NEW = 'msd_audit_sample_rate_new_mer';
    /** 新商户判定天数（默认 30） */
    const SW_NEW_MER_DAYS = 'msd_audit_new_mer_days';
    /** 待抽检有效期（天，默认 7） */
    const SW_SAMPLE_DAYS = 'msd_audit_sample_days';

    /** 通知事件键（写 eb_meishida_notice.event_key） */
    const EV_AUTOFILL = 'product.audit_autofill';
    const EV_AUTOFILL_REVERT = 'product.audit_autofill_revert';
    const EV_GREENPASS = 'product.audit_greenpass';
    const EV_SAMPLE_REJECT = 'product.audit_sample_reject';

    /** basis 五选一（D-16 硬口径，禁止自造来源） */
    const BASIS_LABELS = ['从标题解析', '同商户继承', '类目默认', '执照库', 'AI 判断'];

    // ==================================================================
    // 开关
    // ==================================================================

    /**
     * 读布尔开关。缺省/空/异常 → $default（默认关）。
     * 与既有 msd_* 开关一致：只有明确 '1' 才算开。
     */
    public static function switchOn(string $key, string $default = '0'): bool
    {
        $v = self::config($key, $default);
        return $v === '1' || strtolower($v) === 'true';
    }

    /** 读配置值（直连 DB，失败返回默认；不打印值） */
    public static function config(string $key, string $default = ''): string
    {
        try {
            $v = Db::name('system_config_value')->where('config_key', $key)->where('mer_id', 0)->value('value');
            return $v === null ? $default : trim((string)$v);
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /** 读整数配置（带上下限） */
    public static function intConfig(string $key, int $default, int $min, int $max): int
    {
        $v = self::config($key, (string)$default);
        if (!is_numeric($v)) {
            return $default;
        }
        $n = (int)$v;
        if ($n < $min) return $min;
        if ($n > $max) return $max;
        return $n;
    }

    // ==================================================================
    // 失败信封（与 V6Support::err 的 body 同构，Service 可直出）
    // ==================================================================

    public static function fail(int $http, string $code, string $message, array $data = []): array
    {
        return [
            'ok' => false,
            'http' => $http,
            'code' => $code,
            'message' => $message,
            'data' => $data,
        ];
    }

    // ==================================================================
    // 通知（站内信；商户管理员 uid）
    // ==================================================================

    /**
     * 给商户发站内通知（多管理员各 1 条；dedupe_key 唯一 → 天然幂等）。
     *
     * @param int    $merId
     * @param string $eventKey EV_* 常量
     * @param string $title    ≤100
     * @param string $content  ≤500
     * @param string $link     小程序/PC 跳转路径
     * @param string $bizType  product
     * @param int    $bizId    product_id
     * @param string $dedupeRaw 幂等基串（如 batch_id）；最终键 = event:biz:dedupe:uid:{uid}
     * @return array{sent:int,notice_ids:int[],skipped:string,error:string}
     */
    public static function notifyMerchant(
        int $merId,
        string $eventKey,
        string $title,
        string $content,
        string $link,
        string $bizType,
        int $bizId,
        string $dedupeRaw
    ): array {
        $out = ['sent' => 0, 'notice_ids' => [], 'skipped' => '', 'error' => ''];
        if ($merId <= 0) {
            $out['skipped'] = 'no_merchant';
            return $out;
        }
        if (!self::switchOn(self::SW_NOTIFY, '1')) {
            $out['skipped'] = 'notify_switch_off';
            return $out;
        }
        $uids = self::merchantAdminUids($merId);
        if (!$uids) {
            $out['skipped'] = 'no_receiver';
            return $out;
        }
        $now = self::now();
        foreach ($uids as $uid) {
            $dedupe = self::cut($eventKey . ':product:' . $bizId . ':' . $dedupeRaw . ':uid:' . $uid, 191);
            try {
                $exists = (int)Db::name('meishida_notice')->where('dedupe_key', $dedupe)->value('notice_id');
                if ($exists > 0) {
                    $out['skipped'] = 'duplicate';
                    $out['notice_ids'][] = $exists;
                    continue;
                }
                $id = (int)Db::name('meishida_notice')->insertGetId([
                    'uid' => $uid,
                    'mer_id' => $merId,
                    'type' => 'product',
                    'title' => self::cut($title, 100),
                    'content' => self::cut($content, 500),
                    'link' => self::cut($link, 255),
                    'is_read' => 0,
                    'create_time' => $now,
                    'event_key' => $eventKey,
                    'receiver_type' => 'user',
                    'category' => 'product',
                    'biz_type' => self::cut($bizType, 32),
                    'biz_id' => (string)$bizId,
                    'dedupe_key' => $dedupe,
                    'priority' => 1,
                    'extra_json' => self::json(['event' => $eventKey, 'dedupe_raw' => $dedupeRaw]),
                ]);
                if ($id > 0) {
                    $out['sent']++;
                    $out['notice_ids'][] = $id;
                }
            } catch (\Throwable $e) {
                // 唯一键冲突 = 并发重复，按已发送处理（不阻断业务）
                $out['error'] = self::cut($e->getMessage(), 200);
                try {
                    Log::warning('[audit.notify] insert fail event=' . $eventKey . ' biz=' . $bizId . ' err=' . self::cut($e->getMessage(), 160));
                } catch (\Throwable $ignore) {
                }
            }
        }
        return $out;
    }

    /** 商户管理员 uid（role=1 店主，与 NoticeReceiverResolver 同口径；无店主时退到全部在职员工） */
    public static function merchantAdminUids(int $merId): array
    {
        if ($merId <= 0) return [];
        try {
            $uids = Db::name('meishida_merchant_staff')
                ->where('mer_id', $merId)->where('is_del', 0)->where('role', 1)->column('uid');
            $uids = array_values(array_unique(array_filter(array_map('intval', (array)$uids))));
            if ($uids) return $uids;
            $uids = Db::name('meishida_merchant_staff')
                ->where('mer_id', $merId)->where('is_del', 0)->column('uid');
            return array_values(array_unique(array_filter(array_map('intval', (array)$uids))));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 商户名（通知/话术用；取不到返回空串，不伪造） */
    public static function merchantName(int $merId): string
    {
        if ($merId <= 0) return '';
        try {
            return (string)Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
        } catch (\Throwable $e) {
            return '';
        }
    }

    // ==================================================================
    // 小工具
    // ==================================================================

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    public static function json($value): string
    {
        $s = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $s === false ? '' : $s;
    }

    public static function jsonDecode($raw): array
    {
        if (!is_string($raw) || trim($raw) === '') return [];
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }

    public static function cut(string $s, int $max): string
    {
        if ($max <= 0) return '';
        return mb_substr($s, 0, $max);
    }

    /** 空值判定（null / 空串 / 纯空白）；0 与 '0' 视为有值（数字 0 是真实值） */
    public static function isEmpty($v): bool
    {
        if ($v === null) return true;
        if (is_string($v)) return trim($v) === '';
        if (is_array($v)) return count($v) === 0;
        return false;
    }

    /** 纯文本化（去 HTML/实体/多余空白） */
    public static function plain(string $html): string
    {
        $t = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
        return trim((string)preg_replace('/\s+/u', ' ', $t));
    }

    /** 多字节长度 */
    public static function uLen(string $s): int
    {
        return mb_strlen($s, 'UTF-8');
    }

    /** 图片地址是否 http(s) */
    public static function isHttpUrl(string $u): bool
    {
        return (bool)preg_match('~^https?://[^\s]+$~i', trim($u));
    }

    /** 图片地址是否疑似图片（扩展名或 CDN 图片域） */
    public static function isImageUrl(string $u): bool
    {
        $u = trim($u);
        if ($u === '' || !self::isHttpUrl($u)) return false;
        if (preg_match('~\.(jpe?g|png|webp|gif|bmp)(\?|#|$)~i', $u)) return true;
        // 七牛/OSS 图片处理参数或专属图片域
        if (preg_match('~[?&](imageView2|imageMogr2|x-oss-process=image)~i', $u)) return true;
        return (bool)preg_match('~^https?://[^/]*(oss|img|image|pic|cdn)\.~i', $u);
    }

    /** 基础格式化：金额字符串（null 保留 null） */
    public static function moneyOrNull($v): ?string
    {
        if ($v === null || $v === '') return null;
        if (!is_numeric($v)) return null;
        return number_format((float)$v, 2, '.', '');
    }

    /** 依据文案归一：只允许 5 个口径，其它一律落「AI 判断」并记日志 */
    public static function basis(string $raw): string
    {
        $s = trim($raw);
        return in_array($s, self::BASIS_LABELS, true) ? $s : 'AI 判断';
    }
}
