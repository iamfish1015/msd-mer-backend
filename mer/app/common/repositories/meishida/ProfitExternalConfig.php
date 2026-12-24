<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润「对外合作线」· 平台区间配置读写
// |
// | 文件：app/common/repositories/meishida/ProfitExternalConfig.php
// | 版本：profit-external-20261221
// |
// | 配置落 eb_system_config_value（mer_id=0）：缺行 = 用默认值，不报错（照 CityDeliveryRuleRepository 同款）。
// | 默认口径（老板原文）：职人 5–30%，平台抽 10–20%，开关默认开。
// | 红线：本类只读该表 + 写 5 个 msd_profit_ext_* 键，不碰其它配置键。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitExternalConfig
{
    /** 配置键 → 默认值（键长 ≤32，符合 eb_system_config_value.config_key varchar(32)） */
    const KEYS = [
        'msd_profit_ext_enabled'   => '1',
        'msd_profit_ext_staff_min' => '5',
        'msd_profit_ext_staff_max' => '30',
        'msd_profit_ext_plat_min'  => '10',
        'msd_profit_ext_plat_max'  => '20',
    ];

    /** 允许平台后台改的键（白名单，防止越界写） */
    const WRITABLE = [
        'msd_profit_ext_enabled',
        'msd_profit_ext_staff_min',
        'msd_profit_ext_staff_max',
        'msd_profit_ext_plat_min',
        'msd_profit_ext_plat_max',
    ];

    /** 进程内缓存（仅单次请求内有效：Swoole 常驻进程跨 worker 不共享，改配置要立刻生效故不跨请求缓存） */
    private static $cache = null;

    public static function reset(): void
    {
        self::$cache = null;
    }

    /**
     * 读配置（容错：缺表/缺行/脏值全部回落默认，不抛错）
     * 说明：Swoole 常驻进程下多 worker 各自持有静态缓存 → 平台改区间/开关后其它 worker 会读到旧值；
     *       故本方法每次直读 eb_system_config_value（单次查询很轻），保证 config/save 后下一单立即生效。
     * @return array{enabled:bool,range:array{staff_min:float,staff_max:float,plat_min:float,plat_max:float},
     *               raw:array<string,string>,source:string}
     */
    public static function get(): array
    {
        self::$cache = null;
        $values = [];
        $source = 'default';
        try {
            $values = Db::name('system_config_value')
                ->where('mer_id', 0)
                ->whereIn('config_key', array_keys(self::KEYS))
                ->column('value', 'config_key');
            if (!empty($values)) {
                $source = 'config';
            }
        } catch (\Throwable $e) {
            $values = [];
            $source = 'default(exception)';
        }
        $values = is_array($values) ? $values : [];

        $raw = [];
        foreach (self::KEYS as $key => $def) {
            $v = isset($values[$key]) ? trim((string)$values[$key]) : '';
            $raw[$key] = $v === '' ? (string)$def : $v;
        }

        $range = ProfitExternalRules::normalizeRange([
            'staff_min' => $raw['msd_profit_ext_staff_min'],
            'staff_max' => $raw['msd_profit_ext_staff_max'],
            'plat_min'  => $raw['msd_profit_ext_plat_min'],
            'plat_max'  => $raw['msd_profit_ext_plat_max'],
        ]);

        self::$cache = [
            'enabled' => (string)$raw['msd_profit_ext_enabled'] === '1',
            'range'   => $range,
            'raw'     => $raw,
            'source'  => $source,
        ];
        return self::$cache;
    }

    public static function enabled(): bool
    {
        $c = self::get();
        return (bool)$c['enabled'];
    }

    public static function range(): array
    {
        $c = self::get();
        return $c['range'];
    }

    /** 给前端/后台看的一份配置（含两条线对照表，避免各端自己拼文案） */
    public static function payload(): array
    {
        $c = self::get();
        $r = $c['range'];
        return [
            'enabled'      => $c['enabled'],
            'range'        => $r,
            'range_text'   => [
                'staff'    => ProfitExternalRules::fmt($r['staff_min']) . '%–' . ProfitExternalRules::fmt($r['staff_max']) . '%',
                'platform' => ProfitExternalRules::fmt($r['plat_min']) . '%–' . ProfitExternalRules::fmt($r['plat_max']) . '%',
            ],
            'merchant_min_rate' => ProfitExternalRules::MERCHANT_MIN_RATE,
            'defaults'     => [
                'staff_rate'    => 15,
                'platform_rate' => 15,
                'merchant_rate' => 70,
            ],
            'two_lines'    => ProfitExternalRules::twoLineTable(),
            'raw'          => $c['raw'],
            'source'       => $c['source'],
        ];
    }

    /**
     * 保存配置（仅平台后台；区间非法直接抛 ValidateException，不静默夹取）
     * @param array $data 允许部分字段
     * @return array 保存后的 payload
     */
    public function save(array $data): array
    {
        $range = [
            'staff_min' => $data['staff_min'] ?? self::KEYS['msd_profit_ext_staff_min'],
            'staff_max' => $data['staff_max'] ?? self::KEYS['msd_profit_ext_staff_max'],
            'plat_min'  => $data['plat_min']  ?? self::KEYS['msd_profit_ext_plat_min'],
            'plat_max'  => $data['plat_max']  ?? self::KEYS['msd_profit_ext_plat_max'],
        ];
        $n = ProfitExternalRules::normalizeRange($range);
        if ($n['staff_min'] < 0 || $n['staff_max'] > 100 || $n['staff_min'] > $n['staff_max']) {
            throw new \think\exception\ValidateException('职人比例区间不合法（须 0–100 且下限 ≤ 上限）');
        }
        if ($n['plat_min'] < 0 || $n['plat_max'] > 100 || $n['plat_min'] > $n['plat_max']) {
            throw new \think\exception\ValidateException('平台抽成区间不合法（须 0–100 且下限 ≤ 上限）');
        }
        if ($n['staff_max'] + $n['plat_max'] > 100 - ProfitExternalRules::MERCHANT_MIN_RATE) {
            throw new \think\exception\ValidateException(sprintf(
                '职人上限 %s%% + 平台上限 %s%% 超过 %s%%，商户会拿不到 %s%% 留存',
                ProfitExternalRules::fmt($n['staff_max']),
                ProfitExternalRules::fmt($n['plat_max']),
                ProfitExternalRules::fmt(100 - ProfitExternalRules::MERCHANT_MIN_RATE),
                ProfitExternalRules::fmt(ProfitExternalRules::MERCHANT_MIN_RATE)
            ));
        }

        $write = [
            'msd_profit_ext_staff_min' => ProfitExternalRules::fmt($n['staff_min']),
            'msd_profit_ext_staff_max' => ProfitExternalRules::fmt($n['staff_max']),
            'msd_profit_ext_plat_min'  => ProfitExternalRules::fmt($n['plat_min']),
            'msd_profit_ext_plat_max'  => ProfitExternalRules::fmt($n['plat_max']),
        ];
        if (array_key_exists('enabled', $data)) {
            $write['msd_profit_ext_enabled'] = ((int)$data['enabled'] === 1) ? '1' : '0';
        }

        Db::transaction(function () use ($write) {
            foreach ($write as $key => $value) {
                if (!in_array($key, self::WRITABLE, true)) continue;
                Db::name('system_config_value')->where('mer_id', 0)->where('config_key', $key)->delete();
                Db::name('system_config_value')->insert([
                    'config_key' => $key,
                    'value'      => (string)$value,
                    'mer_id'     => 0,
                ]);
            }
        });

        self::reset();
        return self::payload();
    }
}
