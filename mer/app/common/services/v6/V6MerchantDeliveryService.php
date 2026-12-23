<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「配送跟踪 / 配送设置」服务（只读 + 租户强隔离）
// +----------------------------------------------------------------------
// | 归属：R4 · 最后 2 个未接入页（商户端「配送跟踪」/「配送设置」）
// | 复用（只读，不改）：
// |   - 平台端履约服务 V6FulfillTrackingService::track()（/v6/api/fulfill/track 已上线）
// |   - 平台端配置服务 V6FulfillConfigReadService::shiftConfig() / areaConfig()
// |   - V6FulfillHelper（降级声明/脱敏/文案）、V6Support（信封/金额/时区）
// |
// | 铁律：
// |   1) 跨商户数据必须 403 TENANT_MISMATCH（先按 token 的 mer_id 取订单，mer_id 不符即拒；不接受前端传 mer_id）
// |   2) 缺数据 null + degraded[]，禁止 0 兜底；平台行 mer_id=0 的配置**不**当商户配置用
// |   3) 只读：本类只有 SELECT（DB 写=0），不新建表、不改配置
// |   4) 平台服务输出原样透传（字段全同构），商户侧只做：租户校验 + 配送员档案回填 + 平铺展示位
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\logistics\LogisticsSupport;
use think\facade\Db;

class V6MerchantDeliveryService
{
    /** 商户端权限码（真源：MerchantPermService::CATALOG，delivery 域 4 码） */
    public const CODE_VIEW = 'delivery.view';
    public const CODE_CONFIG = 'delivery.config';

    /** 订单号长度上限（防超长串打库） */
    private const SN_MAX_LEN = 64;

    // ==================================================================
    // 1) GET m6/delivery/track — 商户看自己店的同城单跟踪
    // ==================================================================

    /**
     * @param array $params order_id / order_sn（二选一，order_id 优先）
     * @param int   $merId  token 的 mer_id（唯一可信来源）
     * @return array{error:array}|array{not_found:bool}|array{forbidden:bool,order?:array}
     *               |array{data:array,degraded:array,degraded_detail:array}
     */
    public function track(array $params, int $merId): array
    {
        $orderId = (int)($params['order_id'] ?? 0);
        $orderSn = trim((string)($params['order_sn'] ?? ''));
        if ($orderId <= 0 && $orderSn === '') {
            return ['error' => ['field' => 'order_id|order_sn', 'msg' => '必须提供 order_id（订单ID）或 order_sn（订单号）']];
        }
        if ($orderSn !== '' && mb_strlen($orderSn) > self::SN_MAX_LEN) {
            return ['error' => ['field' => 'order_sn', 'msg' => 'order_sn 过长']];
        }
        if ($merId <= 0) {
            // 正常链路由 V6MerchantAuthMiddleware 拦 401；这里是兜底（fail-closed）
            return ['error' => ['field' => 'mer_id', 'msg' => '缺少品牌身份']];
        }

        // ---- ① 定位订单（只查本店：where mer_id = token 的 mer_id）----
        // 关键：跨店订单在 SQL 层就查不到，随后用「全局存在性」区分 404 与 403
        $q = Db::name('store_order')->where('is_del', 0);
        if ($orderId > 0) {
            $q->where('order_id', $orderId);
        } else {
            $q->where('order_sn', $orderSn);
        }
        $order = $q->field('order_id,order_sn,mer_id,order_type,city_delivery_type,logistics_batch_no,logistics_status,is_del')->find();
        if ($order && (int)$order['mer_id'] === $merId) {
            $orderId = (int)$order['order_id'];
        } else {
            // 不是本店（或不存在）→ 判断该单是否存在于别的店：存在=跨店越权 403；不存在=404
            $peek = Db::name('store_order')->where('is_del', 0);
            if ($orderId > 0) {
                $peek->where('order_id', $orderId);
            } else {
                $peek->where('order_sn', $orderSn);
            }
            $other = $peek->field('order_id,order_sn,mer_id')->find();
            if ($other) {
                return [
                    'forbidden' => true,
                    'order' => [
                        'order_id' => (int)$other['order_id'],
                        'order_sn' => (string)$other['order_sn'],
                        'owner_mer_id' => (int)$other['mer_id'],
                        'token_mer_id' => $merId,
                    ],
                ];
            }
            return ['not_found' => true];
        }

        $degraded = [];
        $detail = [];

        // ---- ② 复用平台端跟踪服务（同构输出：order/delivery/courier/timeline/cold_chain/exceptions）----
        /** @var V6FulfillTrackingService $platform */
        $platform = app()->make(V6FulfillTrackingService::class);
        $res = $platform->track(['order_id' => $orderId]);
        if (!empty($res['not_found'])) {
            return ['not_found' => true];
        }
        if (isset($res['error'])) {
            return ['error' => $res['error']];
        }
        $data = (array)($res['data'] ?? []);
        $degraded = $this->mergeDegraded($degraded, $detail, (array)($res['degraded'] ?? []), (array)($res['degraded_detail'] ?? []));

        // ---- ③ 纵深防御：平台服务出参里再核一次 mer_id（防止上游口径漂移导致串店）----
        $outMerId = (int)($data['order']['mer_id'] ?? 0);
        if ($outMerId > 0 && $outMerId !== $merId) {
            return [
                'forbidden' => true,
                'order' => ['order_id' => $orderId, 'owner_mer_id' => $outMerId, 'token_mer_id' => $merId],
            ];
        }

        // ---- ④ 配送员回填：批次快照是文本（无外键）→ 用 ops_staff 主档按 mer_id 内匹配回填 ----
        $data['courier'] = $this->enrichCourier($data['courier'] ?? null, $orderId, $merId, $degraded, $detail);

        // ---- ⑤ 商户视角声明 ----
        $data['tenant'] = [
            'mer_id' => $merId,
            'scope' => 'self_shop',
            'checked' => true,
            'rule' => '订单 mer_id 必须等于 token 的 mer_id，否则 403 TENANT_MISMATCH',
        ];
        $data['readonly'] = true;
        $data['server_time'] = V6Support::nowString();
        $data['timezone'] = V6FulfillHelper::TZ;

        return [
            'data' => $data,
            'degraded' => V6FulfillHelper::degradedList($degraded),
            'degraded_detail' => $detail,
        ];
    }

    /**
     * 配送员回填（ops_staff 主档 / ops_staff.operator_id → PAD 子表 msd_logistics_operator）
     * 依据：批次 courier 是文本快照（batch.courier/courier_phone），无外键；
     *       eb_meishida_ops_staff 是人员主档（mer_id + staff_type=courier + staff_name/mobile），
     *       eb_msd_logistics_operator 是 PAD 子表（ops_staff.operator_id 回填）。
     * 匹配顺序：① 节点 operator_no == staff_no（强键）② staff_name == 批次 courier 名（弱键，需唯一）。
     * 匹配不到 → courier 原样返回 + degraded（不编造）。
     */
    private function enrichCourier($courier, int $orderId, int $merId, array &$degraded, array &$detail)
    {
        if (!is_array($courier) || $courier === []) {
            return $courier;
        }
        $staff = null;
        $matchBy = null;

        // ① 强键：节点上带了 operator_no（= 人员工号 staff_no）
        $operatorNo = null;
        try {
            $operatorNo = V6FulfillHelper::str(Db::name('msd_logistics_node')
                ->where('order_id', $orderId)
                ->where('operator_no', '<>', '')
                ->order('node_seq desc,node_id desc')
                ->value('operator_no'));
        } catch (\Throwable $e) {
            $operatorNo = null;
        }
        if ($operatorNo !== null) {
            try {
                $staff = Db::name('meishida_ops_staff')
                    ->where('mer_id', $merId)
                    ->where('is_del', 0)
                    ->where('staff_no', $operatorNo)
                    ->find() ?: null;
                if ($staff) {
                    $matchBy = 'node_operator_no';
                }
            } catch (\Throwable $e) {
                $staff = null;
            }
        }

        // ② 弱键：批次快照里的配送员姓名（必须本店 + 唯一命中）
        if (!$staff) {
            $name = V6FulfillHelper::str($courier['name'] ?? null);
            if ($name !== null) {
                try {
                    $rows = Db::name('meishida_ops_staff')
                        ->where('mer_id', $merId)
                        ->where('is_del', 0)
                        ->where('staff_type', 'courier')
                        ->where('staff_name', $name)
                        ->limit(3)
                        ->select()->toArray();
                    if (count($rows) === 1) {
                        $staff = $rows[0];
                        $matchBy = 'staff_name';
                    } elseif (count($rows) > 1) {
                        V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.track.courier_ambiguous', '本店存在多名同名配送员「' . $name . '」：不猜测绑定，配送员档案字段为 null');
                    }
                } catch (\Throwable $e) {
                    $staff = null;
                }
            }
        }

        if (!$staff) {
            V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.track.courier_staff_missing', '批次承运人未匹配到本店人员主档（eb_meishida_ops_staff）：staff/工号/车辆为 null，配送员姓名取批次文本快照');
            $courier['staff'] = null;
            $courier['staff_match'] = null;
            return $courier;
        }

        // PAD 子表（只读；operator_id 由 ops_staff 回填）
        $pad = null;
        $operatorId = (int)($staff['operator_id'] ?? 0);
        if ($operatorId > 0) {
            try {
                $pad = Db::name('msd_logistics_operator')->where('operator_id', $operatorId)->find() ?: null;
            } catch (\Throwable $e) {
                $pad = null;
            }
        }
        $courier['staff'] = [
            'staff_id' => (int)($staff['staff_id'] ?? 0),
            'staff_no' => V6FulfillHelper::str($staff['staff_no'] ?? null),
            'staff_name' => V6FulfillHelper::str($staff['staff_name'] ?? null),
            'staff_type' => V6FulfillHelper::str($staff['staff_type'] ?? null),
            'mobile_masked' => V6Support::maskPhone((string)($staff['mobile'] ?? '')),
            'job_title' => V6FulfillHelper::str($staff['job_title'] ?? null),
            'vehicle_type' => V6FulfillHelper::str($staff['vehicle_type'] ?? null),
            'vehicle_plate' => V6FulfillHelper::str($staff['vehicle_plate'] ?? null),
            'shift' => V6FulfillHelper::str($staff['shift'] ?? null),
            'on_duty' => (int)($staff['on_duty'] ?? 0) === 1,
            'status' => (int)($staff['status'] ?? 0),
            'status_text' => (int)($staff['status'] ?? 0) === 1 ? '在岗' : '停用',
            'audit_status' => V6FulfillHelper::str($staff['audit_status'] ?? null),
            'health_cert_expire' => V6FulfillHelper::str($staff['health_cert_expire'] ?? null),
            'station_code' => V6FulfillHelper::str($staff['station_code'] ?? null),
            'route_line' => V6FulfillHelper::str($staff['route_line'] ?? null),
            'operator_id' => $operatorId > 0 ? $operatorId : null,
            'operator_no' => $pad ? V6FulfillHelper::str($pad['operator_no'] ?? null) : null,
            'source' => 'eb_meishida_ops_staff（person 主档）+ eb_msd_logistics_operator（PAD 子表，operator_id 回填）',
        ];
        $courier['staff_match'] = $matchBy;
        // 姓名/电话以人员主档为准（批次文本快照可能过期）
        $courier['name'] = V6FulfillHelper::str($staff['staff_name'] ?? null) ?? ($courier['name'] ?? null);
        if ($courier['staff']['mobile_masked'] !== '') {
            $courier['phone_masked'] = $courier['staff']['mobile_masked'];
        }
        if ($operatorId > 0) {
            $courier['operator_id'] = $operatorId;
        }
        $courier['operator_link'] = 'ops_staff.operator_id';
        unset($degraded['fulfill.track.courier_no_fk'], $detail['fulfill.track.courier_no_fk']);
        return $courier;
    }

    // ==================================================================
    // 2) GET m6/delivery/config — 商户配送设置（只读）
    // ==================================================================

    /**
     * 平台统一下发规则 + 本店自己的配置；缺项一律 null + degraded（不用平台行 mer_id=0 兜底）
     * @return array{data:array,degraded:array,degraded_detail:array}
     */
    public function config(int $merId, array $ctx = []): array
    {
        $degraded = [];
        $detail = [];

        // ---------------- 平台统一下发规则（复用已上线配置服务）----------------
        $platform = [
            'source' => 'V6FulfillConfigReadService（eb_meishida_commission_config group_key=logistics + eb_system_config_value 双班键）',
            'editable' => false,
        ];
        try {
            /** @var V6FulfillConfigReadService $cfgSvc */
            $cfgSvc = app()->make(V6FulfillConfigReadService::class);
            $shift = $cfgSvc->shiftConfig();
            $sh = (array)($shift['data'] ?? []);
            // 上游 shiftConfig 的 config_updated_at 在 TP 的 max('update_time') 下会退化成「年份」（如 "2026"）；
            // 商户端不转发这种脏值：不符合 datetime 就置 null 并声明 degraded。
            $updatedAt = isset($sh['config_updated_at']) ? (string)$sh['config_updated_at'] : '';
            $updatedAtOk = preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/', $updatedAt) === 1;
            if ($updatedAt !== '' && !$updatedAtOk) {
                V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.updated_at_invalid', '平台配置更新时间上游返回非标准值「' . mb_substr($updatedAt, 0, 20) . '」（已知上游 max(update_time) 退化）：本接口置 null，不转脏值');
            }
            $platform = array_merge($platform, [
                'enabled' => $sh['enabled'] ?? null,
                'dual_shift' => $sh['dual_shift'] ?? null,
                'shift2_enabled' => $sh['shift2_enabled'] ?? null,
                'flow' => $sh['flow'] ?? null,
                'cutoff' => $sh['cutoff'] ?? ['morning' => null, 'noon' => null],
                'deadline' => $sh['deadline'] ?? ['morning' => null, 'noon' => null],
                'receive_deadline' => $sh['receive_deadline'] ?? ['morning' => null, 'noon' => null],
                'depart' => $sh['depart'] ?? ['morning' => null, 'noon' => null],
                'shift2' => $sh['shift2'] ?? null,
                'temp' => $sh['temp'] ?? null,
                'config_updated_at' => $updatedAtOk ? $updatedAt : null,
                'editable_hint' => '截单/送达时刻/冷链阈值为平台统一配置；品牌端只读，如需调整请联系平台运营（旧 /sys 配置页维护）',
            ]);
            $degraded = $this->mergeDegraded($degraded, $detail, (array)($shift['degraded'] ?? []), (array)($shift['degraded_detail'] ?? []));
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.platform_unavailable', '平台履约配置读取失败：' . mb_substr($e->getMessage(), 0, 120));
            $platform = array_merge($platform, [
                'enabled' => null, 'dual_shift' => null, 'shift2_enabled' => null, 'flow' => null,
                'cutoff' => ['morning' => null, 'noon' => null],
                'deadline' => ['morning' => null, 'noon' => null],
                'receive_deadline' => ['morning' => null, 'noon' => null],
                'depart' => ['morning' => null, 'noon' => null],
                'shift2' => null, 'temp' => null, 'config_updated_at' => null,
            ]);
        }

        // ---------------- 本店：门店档案（名称/地址/坐标/配送方式）----------------
        $shop = [
            'mer_id' => $merId,
            'mer_name' => null,
            'real_name' => null,
            'phone_masked' => null,
            'address' => null,
            'city' => null,
            'lat' => null,
            'lng' => null,
            'location_source' => null,
            'delivery_way' => null,
            'delivery_way_text' => null,
        ];
        try {
            $mer = Db::name('merchant')->where('mer_id', $merId)->find();
            if ($mer) {
                $shop['mer_name'] = V6FulfillHelper::str($mer['mer_name'] ?? null);
                $shop['real_name'] = V6FulfillHelper::str($mer['real_name'] ?? null);
                $shop['phone_masked'] = V6Support::maskPhone((string)($mer['mer_phone'] ?? ''));
                $shop['address'] = V6FulfillHelper::str($mer['mer_address'] ?? null);
                $shop['city'] = V6FulfillHelper::str($mer['mer_city'] ?? null);
                // eb_merchant 坐标列名是 lat / long（不是 lng）；varchar，需 float 化
                // 注意：不能用 V6FulfillHelper::floatOrNull()——它 round(,2)，会把 22.755929 变成 22.76（≈1km 误差）
                $lat = $this->coord($mer['lat'] ?? null, 90.0);
                $lng = $this->coord($mer['long'] ?? null, 180.0);
                $shop['lat'] = $lat;
                $shop['lng'] = $lng;
                $shop['location_source'] = ($lat !== null && $lng !== null) ? 'eb_merchant.lat/long' : null;
                $shop['delivery_way'] = V6FulfillHelper::str($mer['delivery_way'] ?? null);
            } else {
                V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.shop_missing', '本店档案 eb_merchant 无记录：门店名称/地址/坐标为 null');
            }
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.shop_unavailable', '本店档案读取失败：' . mb_substr($e->getMessage(), 0, 120));
        }
        if ($shop['lat'] === null || $shop['lng'] === null) {
            V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.shop_location_missing', '本店未维护门店坐标（eb_merchant.lat/long 为空或非法）：lat/lng 为 null，不是 0');
        }
        if ($shop['city'] === null) {
            V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.shop_city_missing', '本店档案未填所在城市（eb_merchant.mer_city 为空）：city 为 null，不从地址猜城市');
        }
        if ($shop['delivery_way'] !== null) {
            // 已知缺口 G-08：eb_merchant.delivery_way 取值语义（1/2/3/4）代码里无字典，不猜测文案
            V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.delivery_way_dict_missing', '配送方式原文为「' . $shop['delivery_way'] . '」，但 delivery_way 取值字典未定义（G-08）：delivery_way_text 为 null，不猜文案');
        }

        // ---------------- 本店：自配送配置（开关/半径/起送价/城市/时段）----------------
        $selfDelivery = null;
        try {
            $row = Db::name('meishida_self_delivery_config')->where('mer_id', $merId)->find();
            if ($row) {
                $selfDelivery = [
                    'config_id' => (int)($row['config_id'] ?? 0),
                    'enabled' => (int)($row['status'] ?? 0) === 1,
                    'status' => (int)($row['status'] ?? 0),
                    'status_text' => (int)($row['status'] ?? 0) === 1 ? '开启' : '停用',
                    'city_names' => V6FulfillHelper::listOf($row['city_names'] ?? ''),
                    'radius_km' => V6FulfillHelper::floatOrNull($row['radius_km'] ?? null),
                    'min_amount' => V6Support::moneyOrNull($row['min_amount'] ?? null),
                    'time_slots' => V6FulfillHelper::listOf($row['time_slots'] ?? ''),
                    'update_time' => V6FulfillHelper::str($row['update_time'] ?? null),
                    'source' => 'eb_meishida_self_delivery_config（mer_id=' . $merId . '）',
                ];
            } else {
                V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.self_delivery_missing', '本店无自配送配置行（eb_meishida_self_delivery_config mer_id=' . $merId . ' 0 行）：自配送开关/半径/起送价为 null，不是 0');
            }
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.self_delivery_unavailable', '自配送配置读取失败：' . mb_substr($e->getMessage(), 0, 120));
        }

        // ---------------- 本店：运费规则（满件免运 / 每件运费）----------------
        $freight = null;
        try {
            $row = Db::name('meishida_merchant_freight')->where('mer_id', $merId)->find();
            if ($row) {
                $freight = [
                    'mer_id' => $merId,
                    'first_price' => V6Support::moneyOrNull($row['first_price'] ?? null),
                    'free_min_qty' => V6FulfillHelper::intOrNull($row['free_min_qty'] ?? null),
                    'status' => (int)($row['status'] ?? 0),
                    'status_text' => (int)($row['status'] ?? 0) === 1 ? '启用' : '停用',
                    'update_time' => V6FulfillHelper::str($row['update_time'] ?? null),
                    'rule_text' => $this->freightRuleText(
                        V6Support::moneyOrNull($row['first_price'] ?? null),
                        V6FulfillHelper::intOrNull($row['free_min_qty'] ?? null)
                    ),
                    'source' => 'eb_meishida_merchant_freight（平台下发规则，商户端只读）',
                ];
            } else {
                V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.freight_missing', '本店无运费规则行（eb_meishida_merchant_freight mer_id=' . $merId . ' 0 行）：运费/满件免运为 null，不是 0');
            }
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.freight_unavailable', '运费规则读取失败：' . mb_substr($e->getMessage(), 0, 120));
        }

        // ---------------- 本店：CRMEB 配送费配置（起送价/基础运费/满额免运）----------------
        // 注意：只认 mer_id=本店 的行；平台行 mer_id=0 的 0.00 不拿来兜底（否则等于用 0 冒充已配置）
        $deliveryConfig = null;
        try {
            $row = Db::name('delivery_config')->where('mer_id', $merId)->find();
            if ($row) {
                $deliveryConfig = [
                    'delivery_config_id' => (int)($row['delivery_config_id'] ?? 0),
                    'min_delivery_amount' => V6Support::moneyOrNull($row['min_delivery_amount'] ?? null),
                    'base_shipping_fee' => V6Support::moneyOrNull($row['base_shipping_fee'] ?? null),
                    'free_shipping_amount' => V6Support::moneyOrNull($row['free_shipping_amount'] ?? null),
                    'delivery_time_type' => V6FulfillHelper::intOrNull($row['delivery_time_type'] ?? null),
                    'selectable_days' => V6FulfillHelper::intOrNull($row['selectable_days'] ?? null),
                    'delivery_prompt' => V6FulfillHelper::str($row['delivery_prompt'] ?? null),
                    'status' => (int)($row['status'] ?? 0),
                    'status_text' => (int)($row['status'] ?? 0) === 1 ? '启用' : '停用',
                    'source' => 'eb_delivery_config（mer_id=' . $merId . '）',
                ];
            } else {
                V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.delivery_config_missing', '本店无配送费配置行（eb_delivery_config mer_id=' . $merId . ' 0 行）：起送价/基础运费/满额免运为 null；平台行 mer_id=0 不代本店（避免 0 兜底）');
            }
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.delivery_config_unavailable', '配送费配置读取失败：' . mb_substr($e->getMessage(), 0, 120));
        }

        // ---------------- 平台同城围栏（配送站/半径；只读，不按 mer 过滤以免误把别店站区算本店）----------------
        $stations = [];
        $stationDegraded = false;
        try {
            $rows = Db::name('delivery_station')->where('is_del', 0)->where('status', 1)
                ->order('station_id asc')->limit(20)->select()->toArray();
            foreach ($rows as $s) {
                $stations[] = [
                    'station_id' => (int)($s['station_id'] ?? 0),
                    'station_name' => V6FulfillHelper::str($s['station_name'] ?? null),
                    'city_name' => V6FulfillHelper::str($s['city_name'] ?? null),
                    'mer_id' => (int)($s['mer_id'] ?? 0),
                    'lat' => $this->coord($s['lat'] ?? null, 90.0),
                    'lng' => $this->coord($s['lng'] ?? null, 180.0),
                    'radius_km' => V6FulfillHelper::floatOrNull($s['radius'] ?? null),
                    'range_type' => V6FulfillHelper::intOrNull($s['range_type'] ?? null),
                    'range_type_text' => V6FulfillHelper::RANGE_TYPE_TEXT[(int)($s['range_type'] ?? 0)] ?? null,
                ];
            }
        } catch (\Throwable $e) {
            $stationDegraded = true;
            V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.station_unavailable', '配送站读取失败：' . mb_substr($e->getMessage(), 0, 120));
        }
        if (!$stationDegraded && $stations === []) {
            V6FulfillHelper::degrade($degraded, $detail, 'm6.delivery.config.station_empty', '平台无启用中的配送站（eb_delivery_station）：同城围栏/站点半径为 null');
        }

        // ---------------- 平铺展示位（兼容现有商户端页面字段，FE 无需改代码）----------------
        // 数据源优先级：本店真实行 > null（绝不用平台默认值冒充）
        $flat = [
            'cutoff_morning' => $platform['cutoff']['morning'] ?? null,
            'cutoff_noon' => $platform['cutoff']['noon'] ?? null,
            'deadline' => $platform['deadline']['effective'] ?? null,
            'radius_km' => $selfDelivery['radius_km'] ?? null,
            'min_amount' => $selfDelivery['min_amount'] ?? null,
            'free_shipping_amount' => $deliveryConfig['free_shipping_amount'] ?? null,
            'self_delivery' => $selfDelivery['status_text'] ?? null,
            'first_price' => $freight['first_price'] ?? null,
            'free_min_qty' => $freight['free_min_qty'] ?? null,
            'freight_rule_text' => $freight['rule_text'] ?? null,
        ];

        $data = [
            'readonly' => true,
            'readonly_hint' => '品牌端配送设置只读：平台统一口径（截单/送达/冷链），品牌不可自改；如需调整请联系平台运营',
            'platform' => $platform,
            'shop' => $shop,
            'freight' => $freight,
            // 注意：平铺展示位 `self_delivery`（字符串，给现有商户端页面直接展示）在下面 array_merge($data,$flat)
            // 时会作为展示值出现；结构化本体放 self_delivery_config，避免同名覆盖
            'self_delivery_config' => $selfDelivery,
            'delivery_config' => $deliveryConfig,
            'stations' => $stations,
            'caliber' => [
                'platform' => '截单/送达/收货截止/发车/双班/冷链阈值 ← V6FulfillConfigReadService::shiftConfig()（与平台看板、剩余时长同源）',
                'freight' => '运费/满件免运 ← eb_meishida_merchant_freight（mer_id=本店）',
                'self_delivery' => '自配送开关/半径/起送价/城市/时段 ← eb_meishida_self_delivery_config（mer_id=本店）；结构化见 self_delivery_config，平铺展示位 self_delivery 为开关文案',
                'delivery_config' => '起送价/基础运费/满额免运 ← eb_delivery_config（mer_id=本店；平台行 mer_id=0 不代本店）',
                'shop' => '门店名称/地址/坐标 ← eb_merchant（lat/long；注意列名是 long 不是 lng）',
                'missing' => 'null + degraded[]，禁止 0 兜底',
            ],
            'server_time' => V6Support::nowString(),
            'timezone' => V6FulfillHelper::TZ,
        ];

        return [
            'data' => array_merge($data, $flat),
            'degraded' => V6FulfillHelper::degradedList($degraded),
            'degraded_detail' => $detail,
        ];
    }

    /** 运费人话：¥3.50/单，满 2 件免运费 */
    private function freightRuleText(?string $firstPrice, ?int $freeMinQty): ?string
    {
        if ($firstPrice === null && $freeMinQty === null) {
            return null;
        }
        $parts = [];
        if ($firstPrice !== null) {
            $parts[] = '每单运费 ¥' . $firstPrice;
        }
        if ($freeMinQty !== null && $freeMinQty > 0) {
            $parts[] = '满 ' . $freeMinQty . ' 件免运费';
        }
        return $parts === [] ? null : implode('；', $parts);
    }

    /**
     * 经纬度：保留 6 位小数（坐标不能用 floatOrNull 的 round(,2)，否则 22.755929 → 22.76 丢精度）
     * 非法/超范围 → null（由调用方声明 degraded，不写 0）
     */
    private function coord($v, float $limit): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_numeric($v)) {
            return null;
        }
        $f = (float)$v;
        if (abs($f) > $limit) {
            return null;
        }
        return round($f, 6);
    }

    /**
     * 上游 degraded 合并（平台服务给的是 key 列表 + detail 映射）
     * @return array 合并后的 degraded 集合（key=>true）
     */
    private function mergeDegraded(array $degraded, array &$detail, array $keys, array $details): array
    {
        foreach ($keys as $k) {
            $k = trim((string)$k);
            if ($k === '') {
                continue;
            }
            $degraded[$k] = true;
            if (!isset($detail[$k]) && isset($details[$k])) {
                $detail[$k] = (string)$details[$k];
            }
        }
        return $degraded;
    }
}
