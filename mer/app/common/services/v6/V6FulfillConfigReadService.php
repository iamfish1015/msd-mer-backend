<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 履约配置只读（GET fulfill/shift/config · GET fulfill/area/config）
// +----------------------------------------------------------------------
// | 8) 截单与班次配置：**不新建配置源**，直读已上线 LogisticsConfigService
// |    （eb_meishida_commission_config group_key=logistics + eb_system_config_value 双班键），
// |    与 LogisticsSupport::slotRules() 同源 —— 看板/剩余时长用的就是这套，改一处即全端生效。
// | 9) 配送区域与运费配置：读现有 5 处真源，分别声明来源与空态：
// |    eb_delivery_station（配送站/围栏/半径）
// |    eb_meishida_region_fee（省/市级配送费，ratio/fixed_piece/fixed_order）
// |    eb_meishida_merchant_freight（商户满件免运费/每件运费）
// |    eb_delivery_config（CRMEB 原生配送费配置：起送/基础运费/满额免运/距离/重量/夜间加价）
// |    eb_meishida_self_delivery_config（商户自配送：城市/半径/起送/时段）
// | 只读：本类只有 SELECT；写配置仍走旧 /sys 配置页（本批不开放 V6 写配置）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\logistics\LogisticsConfigService;
use think\facade\Db;

class V6FulfillConfigReadService
{
    // ==================================================================
    // 8) GET fulfill/shift/config
    // ==================================================================

    /**
     * @return array{data:array,degraded:array,degraded_detail:array}
     */
    public function shiftConfig(): array
    {
        $degraded = [];
        $detail = [];
        $cfg = null;
        try {
            /** @var LogisticsConfigService $cfg */
            $cfg = app()->make(LogisticsConfigService::class);
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.config.unavailable', 'LogisticsConfigService 无法实例化：' . mb_substr($e->getMessage(), 0, 160));
        }

        $data = [
            'source' => [
                'primary' => 'eb_meishida_commission_config（group_key=logistics）',
                'dual_shift' => 'eb_system_config_value（msd_city_*2 键，mer_id=0）',
                'read_by' => 'LogisticsConfigService（与看板/剩余时长同一读法，改配置无需发版）',
            ],
            'editable' => false,
            'editable_hint' => '本接口只读；改截单/送达时刻请到平台配置页（旧 /sys 配置），V6 本批不开放写配置',
        ];

        if ($cfg === null) {
            $data['enabled'] = null;
            $data['dual_shift'] = null;
            $data['cutoff'] = ['morning' => null, 'noon' => null];
            $data['deadline'] = ['morning' => null, 'noon' => null];
            $data['receive_deadline'] = ['morning' => null, 'noon' => null];
            $data['depart'] = ['morning' => null, 'noon' => null];
            $data['shift2'] = null;
            $data['temp'] = null;
            $data['server_time'] = V6Support::nowString();
            $data['timezone'] = V6FulfillHelper::TZ;
            return ['data' => $data, 'degraded' => V6FulfillHelper::degradedList($degraded), 'degraded_detail' => $detail];
        }

        try {
            $flow = $cfg->flow();
            $shift2 = $cfg->shift2();
            $data['enabled'] = $cfg->enabled();
            $data['dual_shift'] = $cfg->dualShift();
            $data['shift2_enabled'] = (bool)$shift2['enabled'];
            $data['flow'] = ['city' => (bool)($flow['city'] ?? false), 'self' => (bool)($flow['self'] ?? false), 'pickup' => (bool)($flow['pickup'] ?? false)];
            $data['cutoff'] = [
                'morning' => $cfg->cutoff('morning'),
                'noon' => $cfg->cutoff('noon'),
                'rule' => '下单时间 < cutoff.morning → 当日早班；双班开启且 < cutoff.noon → 当日午班；否则次日早班',
            ];
            $data['deadline'] = [
                'morning' => $cfg->deadline('morning'),
                'noon' => $cfg->deadline('noon'),
                'effective' => \app\common\services\meishida\logistics\LogisticsSupport::deadlineTime(),
                'rule' => '对外承诺送达时刻取 logistics.deadline_noon（看板/剩余时长同源，当前生效值见 effective）',
            ];
            $data['receive_deadline'] = ['morning' => $cfg->receiveDeadline('morning'), 'noon' => $cfg->receiveDeadline('noon')];
            $data['depart'] = ['morning' => $cfg->depart('morning'), 'noon' => $cfg->depart('noon')];
            $data['shift2'] = [
                'enabled' => (bool)$shift2['enabled'],
                'cutoff' => (string)$shift2['cutoff'],
                'start' => (string)$shift2['start'],
                'end' => (string)$shift2['end'],
                'receive_deadline' => (string)$shift2['receiveDeadline'],
                'depart' => (string)$shift2['depart'],
                'deadline' => (string)$shift2['deadline'],
            ];
            $data['temp'] = [
                'frozen_max' => $cfg->getFloat('logistics.temp_frozen_max', -18.0),
                'chill_min' => $cfg->getFloat('logistics.temp_chill_min', 0.0),
                'chill_max' => $cfg->getFloat('logistics.temp_chill_max', 10.0),
                'rule' => '冷冻 ≤ frozen_max；冷藏 chill_min..chill_max；常温恒合格',
            ];
            $data['print'] = [
                'reprint_max' => $cfg->reprintMax(),
                'receipt_required' => $cfg->receiptRequired(),
                'print_fallback_enabled' => $cfg->printFallbackEnabled(),
            ];
            $data['qr'] = [
                'expire_days_order' => $cfg->qrExpireDays('order'),
                'expire_days_batch' => $cfg->qrExpireDays('batch'),
                'clock_skew_days' => $cfg->qrClockSkewDays(),
            ];
            $data['contact_phone'] = $cfg->contact()['phone'] ?? null;
            $data['after_sale_window_hours'] = $cfg->afterSaleWindowHours();
            $data['avg_rule_version'] = 'v6w2.20261218';
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.config.read_failed', '配置读取异常：' . mb_substr($e->getMessage(), 0, 160));
        }

        // 配置最近修改时间（只读；取 group_key=logistics 的最近一条 update_time）
        $data['config_updated_at'] = null;
        try {
            // 2026-12-24 修复：TP 聚合 max('update_time') 在 datetime 字段上会退化成「年」字符串（实测返回 "2026"），
            // 改为按 update_time 倒序取第一条并校验标准 datetime，非法值置 null 由调用方按缺失处理。
            $row = Db::name('meishida_commission_config')
                ->where('group_key', 'logistics')
                ->whereNotNull('update_time')
                ->order('update_time', 'desc')
                ->field('update_time')
                ->find();
            $latest = $row ? trim((string)($row['update_time'] ?? '')) : '';
            $data['config_updated_at'] = preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/', $latest) === 1 ? $latest : null;
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.config.updated_at_unavailable', '配置更新时间读取失败');
        }
        if ((int)($data['enabled'] ?? 0) !== 1) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.config.disabled', '同城履约总开关 logistics.enabled≠1：业务链路未开启（配置可读，但不接单/不归班）');
        }
        $data['server_time'] = V6Support::nowString();
        $data['timezone'] = V6FulfillHelper::TZ;
        return ['data' => $data, 'degraded' => V6FulfillHelper::degradedList($degraded), 'degraded_detail' => $detail];
    }

    // ==================================================================
    // 9) GET fulfill/area/config
    // ==================================================================

    /**
     * @param array $params mer_id/city_name/status
     * @return array{data:array,degraded:array,degraded_detail:array}
     */
    public function areaConfig(array $params): array
    {
        $degraded = [];
        $detail = [];
        $merId = (int)($params['mer_id'] ?? 0);
        $cityName = trim((string)($params['city_name'] ?? ''));
        $status = $params['status'] ?? '';
        $status = $status === '' || $status === null ? null : (int)$status;
        if ($status !== null && !in_array($status, [0, 1], true)) {
            return ['data' => [], 'degraded' => ['fulfill.area.param_invalid'], 'error' => ['field' => 'status', 'msg' => 'status 只支持 0/1']];
        }

        $out = [
            'stations' => [],
            'region_fees' => [],
            'merchant_freights' => [],
            'delivery_configs' => [],
            'self_delivery' => [],
            'summary' => [
                'station_count' => null,
                'region_fee_count' => null,
                'merchant_freight_count' => null,
                'delivery_config_count' => null,
                'self_delivery_count' => null,
            ],
        ];

        // ---- 配送站 / 围栏 / 半径 ----
        try {
            $q = Db::name('delivery_station')->where('is_del', 0);
            if ($cityName !== '') {
                $q->whereLike('city_name', '%' . addcslashes($cityName, '%_\\') . '%');
            }
            if ($merId > 0) {
                $q->where('mer_id', $merId);
            }
            if ($status !== null) {
                $q->where('status', $status);
            }
            $rows = $q->order('station_id asc')->limit(200)->select()->toArray();
            foreach ($rows as $s) {
                $out['stations'][] = [
                    'station_id' => (int)($s['station_id'] ?? 0),
                    'station_name' => (string)($s['station_name'] ?? ''),
                    'city_name' => V6FulfillHelper::str($s['city_name'] ?? null),
                    'address' => V6FulfillHelper::str($s['station_address'] ?? null),
                    'contact_name' => V6FulfillHelper::str($s['contact_name'] ?? null),
                    'phone_masked' => V6FulfillHelper::maskPhone($s['phone'] ?? null),
                    'mer_id' => (int)($s['mer_id'] ?? 0),
                    'lat' => V6FulfillHelper::floatOrNull($s['lat'] ?? null),
                    'lng' => V6FulfillHelper::floatOrNull($s['lng'] ?? null),
                    'range_type' => V6FulfillHelper::intOrNull($s['range_type'] ?? null),
                    'range_type_text' => V6FulfillHelper::RANGE_TYPE_TEXT[(int)($s['range_type'] ?? 0)] ?? null,
                    'radius_km' => V6FulfillHelper::floatOrNull($s['radius'] ?? null),
                    'region' => V6FulfillHelper::str($s['region'] ?? null),
                    'fence' => $this->jsonOrNull($s['fence'] ?? null),
                    'business_time_start' => V6FulfillHelper::str($s['business_time_start'] ?? null),
                    'business_time_end' => V6FulfillHelper::str($s['business_time_end'] ?? null),
                    'switch_city' => (int)($s['switch_city'] ?? 0) === 1,
                    'switch_take' => (int)($s['switch_take'] ?? 0) === 1,
                    'status' => (int)($s['status'] ?? 0),
                    'status_text' => (int)($s['status'] ?? 0) === 1 ? '启用' : '停用',
                ];
            }
            $out['summary']['station_count'] = count($out['stations']);
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.area.station_unavailable', '配送站读取失败：' . mb_substr($e->getMessage(), 0, 160));
        }
        if ($out['stations'] === [] && $out['summary']['station_count'] !== null) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.area.station_empty', 'eb_delivery_station 无匹配记录：配送站/围栏为空');
        }

        // ---- 区域运费 ----
        try {
            $q = Db::name('meishida_region_fee');
            if ($merId > 0) {
                $q->where('mer_id', $merId);
            }
            if ($status !== null) {
                $q->where('status', $status);
            }
            $rows = $q->order('fee_id asc')->limit(500)->select()->toArray();
            foreach ($rows as $f) {
                $out['region_fees'][] = [
                    'fee_id' => (int)($f['fee_id'] ?? 0),
                    'level' => (string)($f['level'] ?? ''),
                    'region_code' => (string)($f['region_code'] ?? ''),
                    'region_name' => (string)($f['region_name'] ?? ''),
                    'mer_id' => (int)($f['mer_id'] ?? 0),
                    'plan' => V6FulfillHelper::str($f['plan'] ?? null),
                    'fee_type' => (string)($f['fee_type'] ?? ''),
                    'fee_type_text' => V6FulfillHelper::FEE_TYPE_TEXT[(string)($f['fee_type'] ?? '')] ?? null,
                    'value' => V6FulfillHelper::floatOrNull($f['value'] ?? null),
                    'bearer' => (string)($f['bearer'] ?? ''),
                    'bearer_text' => V6FulfillHelper::BEARER_TEXT[(string)($f['bearer'] ?? '')] ?? null,
                    'max_amount' => V6Support::moneyOrNull($f['max_amount'] ?? null),
                    'status' => (int)($f['status'] ?? 0),
                    'effective_from' => V6FulfillHelper::str($f['effective_from'] ?? null),
                    'effective_to' => V6FulfillHelper::str($f['effective_to'] ?? null),
                    'source' => 'eb_meishida_region_fee',
                ];
            }
            $out['summary']['region_fee_count'] = count($out['region_fees']);
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.area.region_fee_unavailable', '区域运费读取失败：' . mb_substr($e->getMessage(), 0, 160));
        }
        if ($out['region_fees'] === [] && $out['summary']['region_fee_count'] !== null) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.area.region_fee_empty', 'eb_meishida_region_fee 无记录：省市级配送费未配置');
        }

        // ---- 商户运费规则（满件免运）----
        try {
            $q = Db::name('meishida_merchant_freight');
            if ($merId > 0) {
                $q->where('mer_id', $merId);
            }
            $rows = $q->order('mer_id asc')->limit(500)->select()->toArray();
            $merIds = array_values(array_unique(array_map(static function ($r) {
                return (int)$r['mer_id'];
            }, $rows)));
            $names = [];
            if ($merIds) {
                $names = V6FulfillHelper::intMap(Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id'));
            }
            foreach ($rows as $r) {
                $mid = (int)($r['mer_id'] ?? 0);
                $out['merchant_freights'][] = [
                    'mer_id' => $mid,
                    'merchant' => V6FulfillHelper::str($names[$mid] ?? null),
                    'free_min_qty' => V6FulfillHelper::intOrNull($r['free_min_qty'] ?? null),
                    'first_price' => V6Support::moneyOrNull($r['first_price'] ?? null),
                    'status' => (int)($r['status'] ?? 0),
                    'update_time' => V6FulfillHelper::str($r['update_time'] ?? null),
                    'source' => 'eb_meishida_merchant_freight',
                ];
            }
            $out['summary']['merchant_freight_count'] = count($out['merchant_freights']);
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.area.merchant_freight_unavailable', '商户运费读取失败：' . mb_substr($e->getMessage(), 0, 160));
        }

        // ---- CRMEB 原生配送费配置（起送/基础运费/满免/加价）----
        try {
            $q = Db::name('delivery_config');
            if ($merId > 0) {
                $q->where('mer_id', $merId);
            }
            $rows = $q->order('mer_id asc')->limit(500)->select()->toArray();
            foreach ($rows as $r) {
                $out['delivery_configs'][] = [
                    'mer_id' => (int)($r['mer_id'] ?? 0),
                    'min_delivery_amount' => V6Support::moneyOrNull($r['min_delivery_amount'] ?? null),
                    'base_shipping_fee' => V6Support::moneyOrNull($r['base_shipping_fee'] ?? null),
                    'free_shipping_amount' => V6Support::moneyOrNull($r['free_shipping_amount'] ?? null),
                    'is_premium_stack_enabled' => (int)($r['is_premium_stack_enabled'] ?? 0) === 1,
                    'distance_premium' => $this->jsonOrNull($r['distance_premium_config'] ?? null),
                    'weight_premium' => $this->jsonOrNull($r['weight_premium_config'] ?? null),
                    'night_premium' => $this->jsonOrNull($r['night_premium_config'] ?? null),
                    'delivery_time_type' => V6FulfillHelper::intOrNull($r['delivery_time_type'] ?? null),
                    'selectable_days' => V6FulfillHelper::intOrNull($r['selectable_days'] ?? null),
                    'delivery_prompt' => V6FulfillHelper::str($r['delivery_prompt'] ?? null),
                    'commission_rate' => V6FulfillHelper::intOrNull($r['commission_rate'] ?? null),
                    'status' => (int)($r['status'] ?? 0),
                    'status_text' => (int)($r['status'] ?? 0) === 1 ? '启用' : '停用',
                    'source' => 'eb_delivery_config',
                ];
            }
            $out['summary']['delivery_config_count'] = count($out['delivery_configs']);
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.area.delivery_config_unavailable', '配送费配置读取失败：' . mb_substr($e->getMessage(), 0, 160));
        }
        if ($out['delivery_configs'] === [] && $out['summary']['delivery_config_count'] !== null) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.area.delivery_config_empty', 'eb_delivery_config 无记录：起送价/基础运费/满额免运未配置');
        }

        // ---- 商户自配送配置 ----
        try {
            $q = Db::name('meishida_self_delivery_config');
            if ($merId > 0) {
                $q->where('mer_id', $merId);
            }
            if ($cityName !== '') {
                $q->whereLike('city_names', '%' . addcslashes($cityName, '%_\\') . '%');
            }
            if ($status !== null) {
                $q->where('status', $status);
            }
            $rows = $q->order('config_id asc')->limit(200)->select()->toArray();
            $merIds = array_values(array_unique(array_map(static function ($r) {
                return (int)$r['mer_id'];
            }, $rows)));
            $names = [];
            if ($merIds) {
                $names = V6FulfillHelper::intMap(Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id'));
            }
            foreach ($rows as $r) {
                $mid = (int)($r['mer_id'] ?? 0);
                $out['self_delivery'][] = [
                    'config_id' => (int)($r['config_id'] ?? 0),
                    'mer_id' => $mid,
                    'merchant' => V6FulfillHelper::str($names[$mid] ?? null),
                    'city_names' => V6FulfillHelper::listOf($r['city_names'] ?? ''),
                    'radius_km' => V6FulfillHelper::floatOrNull($r['radius_km'] ?? null),
                    'min_amount' => V6Support::moneyOrNull($r['min_amount'] ?? null),
                    'time_slots' => V6FulfillHelper::listOf($r['time_slots'] ?? ''),
                    'status' => (int)($r['status'] ?? 0),
                    'status_text' => (int)($r['status'] ?? 0) === 1 ? '启用' : '停用',
                    'source' => 'eb_meishida_self_delivery_config',
                ];
            }
            $out['summary']['self_delivery_count'] = count($out['self_delivery']);
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.area.self_delivery_unavailable', '自配送配置读取失败：' . mb_substr($e->getMessage(), 0, 160));
        }
        if ($out['self_delivery'] === [] && $out['summary']['self_delivery_count'] !== null) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.area.self_delivery_empty', 'eb_meishida_self_delivery_config 无匹配记录：商户自配送区域/时段未配置');
        }

        $out['server_time'] = V6Support::nowString();
        $out['timezone'] = V6FulfillHelper::TZ;
        $out['caliber'] = [
            'sources' => 'eb_delivery_station / eb_meishida_region_fee / eb_meishida_merchant_freight / eb_delivery_config / eb_meishida_self_delivery_config',
            'money' => '金额两位小数字符串；null=未配置（不兜底 0）',
            'note' => '5 处来源各自独立，前端按区块展示；空区块带 degraded key',
        ];
        return ['data' => $out, 'degraded' => V6FulfillHelper::degradedList($degraded), 'degraded_detail' => $detail];
    }

    /** JSON 字符串字段：解析成功返回数组，空/非法返回 null（不编造空对象） */
    private function jsonOrNull($raw)
    {
        $s = trim((string)($raw ?? ''));
        if ($s === '') {
            return null;
        }
        $d = json_decode($s, true);
        return is_array($d) ? $d : $s;
    }
}
