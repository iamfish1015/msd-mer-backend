<?php

// +----------------------------------------------------------------------
// | 每食达：平台同城配送规则（唯一配置源）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class CityDeliveryRuleRepository
{
    /**
     * 配置键与默认值（eb_system_config_value，mer_id=0）
     */
    public const KEYS = [
        'msd_city_user_fee'                  => '3.50',
        'msd_city_free_count'                => '2',
        'msd_city_postal_base_cost'          => '7.00',
        'msd_city_postal_base_count'         => '3',
        'msd_city_postal_step_cost'          => '1.00',
        'msd_city_cost_mode'                 => 'batch',
        'msd_city_start_time'                => '06:00',
        'msd_city_end_time'                  => '18:00',
        'msd_city_cutoff_time'               => '08:00',
        // 1.0.268 双截单（08:00 / 13:00）：第二截单时间与双班开关。
        // 仅读取；save()/后台表单暂不支持（1.0.268 由 SQL 置 msd_city_shift2_enabled=1，后台页排 1.0.269）。
        // save() 只按 FIELD_MAP 覆盖既有键，不会删除/覆盖这两个键。
        'msd_city_cutoff_time2'              => '13:00',
        'msd_city_shift2_enabled'            => '0',
        'msd_city_radius'                    => '20',
        'msd_city_platform_subsidy'          => '0',
        'msd_group_user_fee_enabled'         => '1',
        'msd_group_min_pieces'               => '3',
        'msd_group_freight_adjust_max'       => '20',
        'msd_group_prompt_text'              => '本团不足{count}件，配送费按{cost}元/网点收取；可提醒团员加购或合并取货',
        'msd_merchant_freight_default_fee'   => '3.50',
        'msd_merchant_freight_free_count'    => '2',
    ];

    /** 表单字段 => 配置键 */
    public const FIELD_MAP = [
        'user_fee'                    => 'msd_city_user_fee',
        'free_count'                  => 'msd_city_free_count',
        'postal_base_cost'            => 'msd_city_postal_base_cost',
        'postal_base_count'           => 'msd_city_postal_base_count',
        'postal_step_cost'            => 'msd_city_postal_step_cost',
        'cost_mode'                   => 'msd_city_cost_mode',
        'start_time'                  => 'msd_city_start_time',
        'end_time'                    => 'msd_city_end_time',
        'cutoff_time'                 => 'msd_city_cutoff_time',
        'radius'                      => 'msd_city_radius',
        'platform_subsidy_enabled'    => 'msd_city_platform_subsidy',
        'group_user_fee_enabled'      => 'msd_group_user_fee_enabled',
        'group_min_pieces'            => 'msd_group_min_pieces',
        'group_freight_adjust_max'    => 'msd_group_freight_adjust_max',
        'group_prompt_text'           => 'msd_group_prompt_text',
        'merchant_freight_default_fee' => 'msd_merchant_freight_default_fee',
        'merchant_freight_free_count' => 'msd_merchant_freight_free_count',
    ];

    /**
     * 读取规则（缺失键回落到默认值）
     */
    public function get(): array
    {
        $values = [];
        try {
            $values = Db::name('system_config_value')
                ->where('mer_id', 0)
                ->whereIn('config_key', array_keys(self::KEYS))
                ->column('value', 'config_key');
        } catch (\Throwable $e) {
            $values = [];
        }

        $rule = [];
        foreach (self::KEYS as $key => $default) {
            $rule[$key] = (string)($values[$key] ?? $default);
        }

        $costMode = strtolower($rule['msd_city_cost_mode']);
        if (!in_array($costMode, ['batch', 'order'], true)) $costMode = 'batch';
        $prompt = trim($rule['msd_group_prompt_text']);
        if ($prompt === '') $prompt = self::KEYS['msd_group_prompt_text'];
        $cutoffTime2 = trim($rule['msd_city_cutoff_time2']);
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $cutoffTime2)) {
            $cutoffTime2 = self::KEYS['msd_city_cutoff_time2'];
        }

        return [
            'user_fee'                     => (float)$rule['msd_city_user_fee'],
            'free_count'                   => max(1, (int)$rule['msd_city_free_count']),
            'postal_base_cost'             => (float)$rule['msd_city_postal_base_cost'],
            'postal_base_count'            => max(1, (int)$rule['msd_city_postal_base_count']),
            'postal_step_cost'             => (float)$rule['msd_city_postal_step_cost'],
            'cost_mode'                    => $costMode,
            'start_time'                   => $rule['msd_city_start_time'],
            'end_time'                     => $rule['msd_city_end_time'],
            'cutoff_time'                  => $rule['msd_city_cutoff_time'],
            'cutoff_time2'                 => $cutoffTime2,
            'second_shift_enabled'         => (int)$rule['msd_city_shift2_enabled'] === 1 ? 1 : 0,
            'radius'                       => (float)$rule['msd_city_radius'],
            'platform_subsidy_enabled'     => (int)$rule['msd_city_platform_subsidy'] === 1 ? 1 : 0,
            'group_user_fee_enabled'       => (int)$rule['msd_group_user_fee_enabled'] === 1 ? 1 : 0,
            'group_min_pieces'             => max(1, (int)$rule['msd_group_min_pieces']),
            'group_freight_adjust_max'     => max(0, (float)$rule['msd_group_freight_adjust_max']),
            'group_prompt_text'            => $prompt,
            'merchant_freight_default_fee' => (float)$rule['msd_merchant_freight_default_fee'],
            'merchant_freight_free_count'  => max(2, (int)$rule['msd_merchant_freight_free_count']),
            'delivery_modes'               => (string)(systemConfig('msd_delivery_modes') ?: '3,4'),
        ];
    }

    /**
     * 解析第二截单时间（缺省/格式非法/不满足 cutoff1 < cutoff2 <= end_time 时回退 13:00）
     * 兼容 get() 返回的 short key 与配置原始 key（便于单测直接传数组）。
     */
    public static function resolveCutoffTime2(array $cityRule): string
    {
        $default = self::KEYS['msd_city_cutoff_time2']; // 13:00
        $cutoff2 = trim((string)($cityRule['cutoff_time2'] ?? $cityRule['msd_city_cutoff_time2'] ?? ''));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $cutoff2)) {
            return $default;
        }
        $cutoff1 = trim((string)($cityRule['cutoff_time'] ?? $cityRule['msd_city_cutoff_time'] ?? '08:00'));
        $endTime = trim((string)($cityRule['end_time'] ?? $cityRule['msd_city_end_time'] ?? '18:00'));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $cutoff1)) $cutoff1 = '08:00';
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $endTime)) $endTime = '18:00';
        if ($cutoff2 <= $cutoff1 || $cutoff2 > $endTime) {
            return $default;
        }
        return $cutoff2;
    }

    /**
     * 双截单（second_shift_enabled=1）同城配送时段 / 截单校验（纯函数，不读 DB、不取系统时钟）
     *
     * 口径（老板 2026-12-15 确认：每天 08:00、13:00 两次截单，两班均当日送达，超过 13:00 次日送达）：
     *  - date > 今天：仅要求 start ∈ [start_time, end_time)（次日 08:00 等，无截单限制）
     *  - date < 今天：拒绝「配送日期不能早于今天」
     *  - date == 今天：
     *      now <  cutoff1(08:00)：早班，允许 start ∈ [start_time, cutoff2)；start < now 拒绝「所选配送时段已过」
     *      cutoff1 <= now < cutoff2(13:00)：午班，允许 start ∈ [cutoff2, end_time)；选早班 start(<cutoff2) 拒绝
     *      now >= cutoff2：拒绝「今日已过 13:00 截单，请选择明天配送」
     *  - 缺 date：保持旧行为，仅校验 [start_time, end_time) 时段
     *  - start/end 基准校验与旧逻辑一致：start < start_time || start >= end_time → 「平台同城配送时段为 ...」
     *
     * @param string      $deliveryTime 前端提交的 time（如 08:00-12:00 / 13:00-18:00；取首个 HH:MM 为 start）
     * @param string|null $deliveryDate 前端提交的 date（Y-m-d）
     * @param array       $cityRule     CityDeliveryRuleRepository::get() 返回的规则（或等价数组）
     * @param string      $now          服务器本地时间 'Y-m-d H:i'（测试可注入；运行时=date('Y-m-d H:i')）
     * @return string|null 失败文案；null 表示校验通过
     */
    public static function validateSecondShiftWindow(string $deliveryTime, ?string $deliveryDate, array $cityRule, string $now): ?string
    {
        $start = '';
        if (preg_match('/([01]\d|2[0-3]):[0-5]\d/', $deliveryTime, $m)) $start = $m[0];
        if ($start === '') {
            return null;
        }

        $startTime = (string)($cityRule['start_time'] ?? $cityRule['msd_city_start_time'] ?? '08:00');
        $endTime = (string)($cityRule['end_time'] ?? $cityRule['msd_city_end_time'] ?? '18:00');
        $cutoffTime = (string)($cityRule['cutoff_time'] ?? $cityRule['msd_city_cutoff_time'] ?? '08:00');
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startTime)) $startTime = '08:00';
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $endTime)) $endTime = '18:00';
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $cutoffTime)) $cutoffTime = '08:00';
        if ($start < $startTime || $start >= $endTime) {
            return '平台同城配送时段为 ' . $startTime . '-' . $endTime;
        }

        if (!$deliveryDate) {
            return null;
        }
        $today = substr($now, 0, 10);
        $nowHm = substr($now, 11, 5);
        if ($deliveryDate < $today) {
            return '配送日期不能早于今天';
        }
        if ($deliveryDate > $today) {
            // 次日及以后：仅受 [start_time, end_time) 约束，不做截单限制
            return null;
        }

        $cutoff2 = self::resolveCutoffTime2($cityRule);
        if ($nowHm >= $cutoff2) {
            return '今日已过 ' . $cutoff2 . ' 截单，请选择明天配送';
        }
        if ($nowHm < $cutoffTime) {
            // 早班：允许 [start_time, cutoff2)；不能选午班 start，且所选时段不能已过
            if ($start >= $cutoff2) {
                return '所选配送时段不可用，请重新选择';
            }
            if ($start < $nowHm) {
                return '所选配送时段已过，请重新选择';
            }
            return null;
        }
        // 午班：允许 [cutoff2, end_time)；早班 start（< cutoff2）已过/不适用
        if ($start < $cutoff2) {
            return '所选配送时段已过，请重新选择';
        }
        if ($start < $nowHm) {
            return '所选配送时段已过，请重新选择';
        }
        return null;
    }

    /**
     * 单截单（second_shift_enabled=0）同城配送时段 / 截单校验（纯函数，不读 DB、不取系统时钟）
     *
     * 1.0.268 及以前旧口径：每天 08:00 单次截单；08:00 前下单当日送达，超过 08:00 顺延次日。
     * 本方法由 StoreOrderCreateRepository::validatePlatformCityDelivery() 旧分支逐字抽取而来，
     * 供 check 与 1.0.269 create 时权威重校验共用，保证两条路径文案与判定完全一致：
     *  - 先校验 start ∈ [start_time, end_time) → 「平台同城配送时段为 ...」
     *  - date < 今天 → 「配送日期不能早于今天」
     *  - date == 今天 && now > cutoff_time → 「今日已过 HH:MM 截单，请选择明天配送」（整点相等仍允许，保持旧口径）
     *  - date == 今天 && start < now → 「所选配送时段已过，请重新选择」
     *  - date > 今天 / 缺 date → 仅做时段校验
     *
     * @param string      $deliveryTime 前端提交的 time（如 08:00-12:00；取首个 HH:MM 为 start）
     * @param string|null $deliveryDate 前端提交的 date（Y-m-d）
     * @param array       $cityRule     CityDeliveryRuleRepository::get() 返回的规则（或等价数组）
     * @param string      $now          服务器本地时间 'Y-m-d H:i'（测试可注入；运行时=date('Y-m-d H:i')）
     * @return string|null 失败文案；null 表示校验通过
     */
    public static function validateSingleShiftWindow(string $deliveryTime, ?string $deliveryDate, array $cityRule, string $now): ?string
    {
        $start = '';
        if (preg_match('/([01]\d|2[0-3]):[0-5]\d/', $deliveryTime, $m)) $start = $m[0];
        if ($start === '') {
            return null;
        }

        $startTime = (string)($cityRule['start_time'] ?? $cityRule['msd_city_start_time'] ?? '08:00');
        $endTime = (string)($cityRule['end_time'] ?? $cityRule['msd_city_end_time'] ?? '18:00');
        $cutoffTime = (string)($cityRule['cutoff_time'] ?? $cityRule['msd_city_cutoff_time'] ?? '08:00');
        if ($start < $startTime || $start >= $endTime) {
            return '平台同城配送时段为 ' . $startTime . '-' . $endTime;
        }

        if (!$deliveryDate) {
            return null;
        }
        $today = substr($now, 0, 10);
        $nowHm = substr($now, 11, 5);
        if ($deliveryDate < $today) {
            return '配送日期不能早于今天';
        }
        if ($deliveryDate === $today && $nowHm > $cutoffTime) {
            return '今日已过 ' . $cutoffTime . ' 截单，请选择明天配送';
        }
        if ($deliveryDate === $today && $start < $nowHm) {
            return '所选配送时段已过，请重新选择';
        }
        return null;
    }

    /**
     * 同城截单/班次窗口校验统一入口（纯函数）：按当前双班开关分发到双截单或旧单截单口径。
     *
     * 1.0.269：check（validatePlatformCityDelivery）与 create 时权威重校验（assertCityDeliveryWindowAtCreate）
     * 共用本入口，规则/文案只有一处真源；create 时刻传「服务端当前时间 + 现读最新配置」。
     *
     * @param string      $deliveryTime 如 08:00-12:00 / 13:00-18:00
     * @param string|null $deliveryDate Y-m-d
     * @param array       $cityRule     CityDeliveryRuleRepository::get() 返回的规则
     * @param string      $now          服务器本地时间 'Y-m-d H:i'（测试可注入）
     * @return string|null 失败文案；null 表示通过
     */
    public static function validateCityWindow(string $deliveryTime, ?string $deliveryDate, array $cityRule, string $now): ?string
    {
        if ((int)($cityRule['second_shift_enabled'] ?? 0) === 1) {
            return self::validateSecondShiftWindow($deliveryTime, $deliveryDate, $cityRule, $now);
        }
        return self::validateSingleShiftWindow($deliveryTime, $deliveryDate, $cityRule, $now);
    }

    /**
     * 保存规则（仅平台后台，mer_id=0）
     */
    public function save(array $data): array
    {
        $rule = $this->normalize($data);

        Db::transaction(function () use ($rule) {
            foreach (self::FIELD_MAP as $field => $configKey) {
                $value = $rule[$field] ?? self::KEYS[$configKey];
                Db::name('system_config_value')
                    ->where('mer_id', 0)
                    ->where('config_key', $configKey)
                    ->delete();
                Db::name('system_config_value')->insert([
                    'config_key' => $configKey,
                    'value'      => (string)$value,
                    'mer_id'     => 0,
                ]);
            }
        });

        return $this->get();
    }

    /**
     * 参数字段：user_fee/free_count/postal_base_cost/postal_base_count/postal_step_cost/
     * cost_mode/start_time/end_time/cutoff_time/radius/platform_subsidy_enabled/
     * group_user_fee_enabled/group_min_pieces/group_prompt_text/
     * merchant_freight_default_fee/merchant_freight_free_count
     */
    private function normalize(array $data): array
    {
        $time = function ($value, string $default): string {
            $value = trim((string)$value);
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
                throw new \think\exception\ValidateException('时间格式应为 HH:MM');
            }
            return $value;
        };
        $costMode = strtolower(trim((string)($data['cost_mode'] ?? 'batch')));
        if (!in_array($costMode, ['batch', 'order'], true)) {
            throw new \think\exception\ValidateException('成本合批模式只支持 batch/order');
        }
        $prompt = mb_substr(trim((string)($data['group_prompt_text'] ?? '')), 0, 200);
        if ($prompt === '') $prompt = self::KEYS['msd_group_prompt_text'];

        $rule = [
            'user_fee'                     => max(0, (float)($data['user_fee'] ?? 3.5)),
            'free_count'                   => max(1, (int)($data['free_count'] ?? 2)),
            'postal_base_cost'             => max(0, (float)($data['postal_base_cost'] ?? 7)),
            'postal_base_count'            => max(1, (int)($data['postal_base_count'] ?? 3)),
            'postal_step_cost'             => max(0, (float)($data['postal_step_cost'] ?? 1)),
            'cost_mode'                    => $costMode,
            'start_time'                   => $time($data['start_time'] ?? '06:00', '06:00'),
            'end_time'                     => $time($data['end_time'] ?? '18:00', '18:00'),
            'cutoff_time'                  => $time($data['cutoff_time'] ?? '08:00', '08:00'),
            'radius'                       => max(1, (float)($data['radius'] ?? 20)),
            'platform_subsidy_enabled'     => (int)($data['platform_subsidy_enabled'] ?? 0) === 1 ? 1 : 0,
            'group_user_fee_enabled'       => (int)($data['group_user_fee_enabled'] ?? 1) === 1 ? 1 : 0,
            'group_min_pieces'             => min(99, max(1, (int)($data['group_min_pieces'] ?? 3))),
            'group_freight_adjust_max'     => min(100, max(0, (float)($data['group_freight_adjust_max'] ?? 20))),
            'group_prompt_text'            => $prompt,
            'merchant_freight_default_fee' => min(100, max(0, (float)($data['merchant_freight_default_fee'] ?? 3.5))),
            'merchant_freight_free_count'  => min(99, max(2, (int)($data['merchant_freight_free_count'] ?? 2))),
        ];

        if ($rule['start_time'] >= $rule['end_time']) {
            throw new \think\exception\ValidateException('配送开始时间必须早于结束时间');
        }
        if ($rule['cutoff_time'] < $rule['start_time'] || $rule['cutoff_time'] > $rule['end_time']) {
            throw new \think\exception\ValidateException('截单时间必须在配送时段内');
        }

        return $rule;
    }
}
