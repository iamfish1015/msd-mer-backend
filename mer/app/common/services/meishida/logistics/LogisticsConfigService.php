<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约配置服务（热读配置表；开关不重启生效）
// | OWNER: b3-be-core
// | 配置来源：
// |   - eb_meishida_commission_config（group_key=logistics，键 logistics.*）
// |   - eb_system_config_value（P1 双班键 msd_city_*2，P0 默认关）
// | 注意：enabled()/flow()/gray() 每次调用直读 DB（不做进程/长缓存），
// |       运营后台改完 1–2 秒生效；关闭时写接口由 requireEnabled() 抛 LOGISTICS_DISABLED。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use think\facade\Db;

class LogisticsConfigService
{
    const CONFIG_TABLE = 'meishida_commission_config';
    const SYS_CONFIG_TABLE = 'system_config_value';

    /** 默认联系人与售后窗口（P0 老板拍板：48h） */
    const DEFAULT_CONTACT_PHONE = '13117715550';
    const DEFAULT_AFTER_SALE_HOURS = 48;

    /** 配置键默认值（DB 缺失时兜底） */
    const DEFAULTS = [
        'logistics.enabled' => '0',
        'logistics.flow.city' => '1',
        'logistics.flow.self' => '0',
        'logistics.flow.pickup' => '0',
        'logistics.gray_mer_ids' => '',
        'logistics.gray_station_codes' => '',
        'logistics.cutoff_morning' => '08:00',
        'logistics.cutoff_noon' => '13:00',
        'logistics.receive_deadline_morning' => '09:30',
        'logistics.receive_deadline_noon' => '14:00',
        'logistics.depart_morning' => '10:00',
        'logistics.depart_noon' => '14:30',
        'logistics.deadline_morning' => '12:00',
        'logistics.deadline_noon' => '18:00',
        'logistics.temp_frozen_max' => '-18',
        'logistics.temp_chill_min' => '0',
        'logistics.temp_chill_max' => '10',
        'logistics.qr_expire_days_order' => '30',
        'logistics.qr_expire_days_batch' => '90',
        'logistics.qr_clock_skew_days' => '7',
        'logistics.tag_reprint_max' => '3',
        'logistics.reviewer_required' => '1',
        'logistics.export_expire_hours' => '1',
        'logistics.qr_secret_version' => 'v1',
        'logistics.dual_shift' => '0',
        'logistics.after_sale_v2' => '0',
        'logistics.gap_bearer' => 'merchant',
        'logistics.gap_deduct_enabled' => '0',
        'logistics.print_fallback_enabled' => '1',
        'logistics.receipt_required' => '1',
        'logistics.receipt_ocr_enabled' => '0',
        'logistics.guide_version' => 'v1',
    ];

    /** 双班（P1）键默认值；P0 只建键默认关 */
    const SHIFT2_DEFAULTS = [
        'msd_city_shift2_enabled' => '0',
        'msd_city_cutoff_time2' => '13:00',
        'msd_city_start_time2' => '13:00',
        'msd_city_end_time2' => '18:00',
        'msd_city_receive_deadline2' => '14:00',
        'msd_city_depart2' => '14:30',
        'msd_city_deadline2' => '18:00',
    ];

    /**
     * 读取单个 logistics.* 配置（直读 DB；不存在返回默认值）
     * @param string $key 支持完整键（logistics.enabled）或短键（enabled）
     */
    public function get(string $key, $default = null)
    {
        $key = $this->normalizeKey($key);
        if ($key === '') return $default;
        try {
            $value = Db::name(self::CONFIG_TABLE)->where('config_key', $key)->where('status', 1)->value('value');
        } catch (\Throwable $e) {
            $value = null;
        }
        if ($value === null) {
            if (array_key_exists($key, self::DEFAULTS)) return self::DEFAULTS[$key];
            return $default;
        }
        return (string)$value;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $v = $this->get($key, null);
        if ($v === null) return $default;
        return (int)$v === 1;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $v = $this->get($key, null);
        return $v === null ? $default : (int)$v;
    }

    public function getFloat(string $key, float $default = 0.0): float
    {
        $v = $this->get($key, null);
        return $v === null ? $default : (float)$v;
    }

    /** 总开关（每次直读 DB，不重启生效） */
    public function enabled(): bool
    {
        return $this->getBool('logistics.enabled', false);
    }

    /** 写接口入口校验：总开关关闭 → LOGISTICS_DISABLED（body.status=403） */
    public function requireEnabled(): void
    {
        if (!$this->enabled()) {
            throw new LogisticsException(LogisticsErrorCode::LOGISTICS_DISABLED, '同城配送履约功能暂未开放');
        }
    }

    /** 分支开关 */
    public function flow(): array
    {
        return [
            'city' => $this->getBool('logistics.flow.city', true),
            'self' => $this->getBool('logistics.flow.self', false),
            'pickup' => $this->getBool('logistics.flow.pickup', false),
        ];
    }

    /** 灰度名单（逗号分隔；空白项忽略） */
    public function gray(): array
    {
        $merRaw = (string)$this->get('logistics.gray_mer_ids', '');
        $stationRaw = (string)$this->get('logistics.gray_station_codes', '');
        $merIds = [];
        foreach (preg_split('/[,，\s]+/u', $merRaw) as $one) {
            $one = trim($one);
            if ($one !== '' && ctype_digit($one)) $merIds[] = (int)$one;
        }
        $stationCodes = [];
        foreach (preg_split('/[,，\s]+/u', $stationRaw) as $one) {
            $one = trim($one);
            if ($one !== '') $stationCodes[] = $one;
        }
        return [
            'merIds' => array_values(array_unique($merIds)),
            'stationCodes' => array_values(array_unique($stationCodes)),
        ];
    }

    /**
     * 商户是否在灰度范围：灰度名单为空 = 不限（仅靠总开关控制）；非空 = 必须在名单内
     */
    public function isGrayMerchant(int $merId): bool
    {
        $gray = $this->gray();
        if (!$gray['merIds']) return true;
        return in_array($merId, $gray['merIds'], true);
    }

    public function isGrayStation(string $stationCode): bool
    {
        $gray = $this->gray();
        if (!$gray['stationCodes']) return true;
        $stationCode = trim($stationCode);
        if ($stationCode === '') return false;
        return in_array($stationCode, $gray['stationCodes'], true);
    }

    public function isGray(int $merId, string $stationCode = ''): bool
    {
        if (!$this->isGrayMerchant($merId)) return false;
        if ($stationCode !== '' && !$this->isGrayStation($stationCode)) return false;
        return true;
    }

    /** 联系人与售后窗口（对前台公开） */
    public function contact(): array
    {
        $phone = trim((string)$this->get('logistics.contact_phone', ''));
        return ['phone' => $phone !== '' ? $phone : self::DEFAULT_CONTACT_PHONE];
    }

    public function afterSaleWindowHours(): int
    {
        // P0 固定 48h（老板拍板）；P1 after_sale_v2 打开后由后续版本接管
        return self::DEFAULT_AFTER_SALE_HOURS;
    }

    /** 08:00 档截单时刻 HH:mm */
    public function cutoff(string $session = 'morning'): string
    {
        return $this->timeOf($session, 'cutoff', ['morning' => '08:00', 'noon' => '13:00']);
    }

    /** 冷库收货截止 HH:mm */
    public function receiveDeadline(string $session = 'morning'): string
    {
        return $this->timeOf($session, 'receive_deadline', ['morning' => '09:30', 'noon' => '14:00']);
    }

    /** 交邮政发车 HH:mm */
    public function depart(string $session = 'morning'): string
    {
        return $this->timeOf($session, 'depart', ['morning' => '10:00', 'noon' => '14:30']);
    }

    /** 送达承诺 HH:mm（内部考核；对外 18:00） */
    public function deadline(string $session = 'morning'): string
    {
        return $this->timeOf($session, 'deadline', ['morning' => '12:00', 'noon' => '18:00']);
    }

    private function timeOf(string $session, string $prefix, array $defaults): string
    {
        $session = $session === 'noon' ? 'noon' : 'morning';
        $v = trim((string)$this->get('logistics.' . $prefix . '_' . $session, $defaults[$session] ?? ''));
        return preg_match('/^\d{2}:\d{2}$/', $v) ? $v : ($defaults[$session] ?? '');
    }

    /** 第二班配置（P1；P0 只建键默认关，不参与业务） */
    public function shift2(): array
    {
        $rows = [];
        try {
            $rows = Db::name(self::SYS_CONFIG_TABLE)
                ->whereIn('config_key', array_keys(self::SHIFT2_DEFAULTS))
                ->where('mer_id', 0)->column('value', 'config_key');
        } catch (\Throwable $e) {
            $rows = [];
        }
        $pick = function (string $key) use ($rows) {
            $v = isset($rows[$key]) && $rows[$key] !== null ? (string)$rows[$key] : self::SHIFT2_DEFAULTS[$key];
            return $v;
        };
        return [
            'enabled' => (int)$pick('msd_city_shift2_enabled') === 1,
            'cutoff' => $pick('msd_city_cutoff_time2'),
            'start' => $pick('msd_city_start_time2'),
            'end' => $pick('msd_city_end_time2'),
            'receiveDeadline' => $pick('msd_city_receive_deadline2'),
            'depart' => $pick('msd_city_depart2'),
            'deadline' => $pick('msd_city_deadline2'),
        ];
    }

    /** 温控判定：frozen ≤ -18；chill 0..10；ambient 恒合格 */
    public function tempOk(string $tempZone, float $tempC): bool
    {
        $zone = $tempZone !== '' ? $tempZone : 'frozen';
        if ($zone === 'frozen') {
            return $tempC <= $this->getFloat('logistics.temp_frozen_max', -18.0);
        }
        if ($zone === 'chill') {
            $min = $this->getFloat('logistics.temp_chill_min', 0.0);
            $max = $this->getFloat('logistics.temp_chill_max', 10.0);
            return $tempC >= $min && $tempC <= $max;
        }
        return true;
    }

    /** 码有效期天数：order/tag=30 天，batch=90 天 */
    public function qrExpireDays(string $type = 'order'): int
    {
        if ($type === 'batch') return max(1, $this->getInt('logistics.qr_expire_days_batch', 90));
        return max(1, $this->getInt('logistics.qr_expire_days_order', 30));
    }

    public function qrClockSkewDays(): int
    {
        return max(0, $this->getInt('logistics.qr_clock_skew_days', 7));
    }

    public function reprintMax(): int
    {
        return max(1, $this->getInt('logistics.tag_reprint_max', 3));
    }

    public function reviewerRequired(): bool
    {
        return $this->getBool('logistics.reviewer_required', true);
    }

    public function printFallbackEnabled(): bool
    {
        return $this->getBool('logistics.print_fallback_enabled', true);
    }

    public function receiptRequired(): bool
    {
        return $this->getBool('logistics.receipt_required', true);
    }

    public function receiptOcrEnabled(): bool
    {
        return $this->getBool('logistics.receipt_ocr_enabled', false);
    }

    public function gapBearer(): string
    {
        $v = (string)$this->get('logistics.gap_bearer', 'merchant');
        return $v !== '' ? $v : 'merchant';
    }

    public function gapDeductEnabled(): bool
    {
        return $this->getBool('logistics.gap_deduct_enabled', false);
    }

    public function dualShift(): bool
    {
        return $this->getBool('logistics.dual_shift', false);
    }

    public function exportExpireHours(): int
    {
        return max(1, $this->getInt('logistics.export_expire_hours', 1));
    }

    /** 对前台公开的配置（GET /api/meishida/logistics/config；不返回密钥/灰度名单/内部成本） */
    public function publicConfig(): array
    {
        $flow = $this->flow();
        $shift2 = $this->shift2();
        $dual = $this->dualShift();
        return [
            'enabled' => $this->enabled(),
            'flow' => $flow,
            'cutoff' => [
                'morning' => $this->cutoff('morning'),
                'noon' => $this->cutoff('noon'),
                'shift2Enabled' => $dual && $shift2['enabled'],
            ],
            'deadline' => [
                'morning' => $this->deadline('morning'),
                'noon' => $this->deadline('noon'),
            ],
            'contact' => $this->contact(),
            'afterSale' => ['windowHours' => $this->afterSaleWindowHours()],
            'guideVersion' => (string)$this->get('logistics.guide_version', 'v1'),
        ];
    }

    private function normalizeKey(string $key): string
    {
        $key = trim($key);
        if ($key === '') return '';
        if (strpos($key, 'logistics.') !== 0) {
            if (array_key_exists('logistics.' . $key, self::DEFAULTS)) return 'logistics.' . $key;
        }
        return $key;
    }
}
