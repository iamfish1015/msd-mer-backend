<?php
// +----------------------------------------------------------------------
// | 每食达二开：惠农 P1-2 商家履约指标（公开只读，metric_version=v1）
// +----------------------------------------------------------------------
// | 目标：店铺页展示「发货准时率 / 售后率 / 服务年限」，让买家看得见履约质量。
// | 口径（D-817 决策 #3-C 锁定，公开后不得随意改；改口径必须升 metric_version）：
// |   - 窗口：近 90 天（按订单 pay_time）
// |   - 发货准时率 = 支付后 24h 内完成发货的订单 / 已可判定发货的订单
// |       发货时间优先取「配送轨迹 pickup（取货=发货）」真实节点，缺失时退回订单状态流水
// |       （delivery_0 快递 / delivery_1 送货 / delivery_2 虚拟 / delivery_5 同城 / delivery_8 商家寄件）；
// |       已支付且超过 24h 仍未发货的订单计入分母（计超时，不因未发货而消失）。
// |   - 售后率 = 近 90 天售后申请单（不含买家撤销 status=4，含冷链货损 type=1）/ 近 90 天已支付订单
// |   - 达标签才展示：有效订单 ≥30 单 且 经营 ≥3 个整月；未达标一律「新店·暂无履约数据」，
// |       禁止下发 0% / 100% 假分；服务年限（service_months）不受门槛影响，始终下发。
// | 性能：SQL 聚合（3-4 条查询）+ 10 分钟缓存，不在请求内逐单实时算。
// | 红线：只读订单/轨迹/售后/商家表；不读不传 cost、资金、保证金字段。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Cache;
use think\facade\Db;

class MerchantMetricRepository
{
    const VERSION = 'v1';
    const WINDOW_DAYS = 90;
    const MIN_ORDERS = 30;          // 展示门槛：近窗口有效订单数
    const MIN_SERVICE_MONTHS = 3;   // 展示门槛：经营满整月数
    const ON_TIME_HOURS = 24;       // 准时判定：支付后 N 小时内发货
    const MIN_SHIP_JUDGED = 10;     // 准时率最小可判定样本（不足则不下发假分）
    const CACHE_TTL = 600;          // 10 分钟

    /** 有效订单状态（已支付且未退款/未关闭）：待发货/待收货/待评价/已完成/待核销 */
    const VALID_ORDER_STATUS = [0, 1, 2, 3, 20];

    /** 订单状态流水里的「发货」类 change_type（见 StoreOrderStatusRepository 常量） */
    const SHIP_CHANGE_TYPES = ['delivery_0', 'delivery_1', 'delivery_2', 'delivery_5', 'delivery_8'];

    /**
     * 店铺履约指标（公开接口用，带身份校验由调用方负责）
     *
     * @param int $merId
     * @return array
     */
    public function get(int $merId): array
    {
        $merId = (int)$merId;
        if ($merId <= 0) return $this->emptyMetric($merId, 'new_store');
        $cacheKey = 'msd_merchant_metric_' . self::VERSION . '_' . $merId;
        $metric = Cache::remember($cacheKey, function () use ($merId) {
            return $this->compute($merId);
        }, self::CACHE_TTL);
        return is_array($metric) ? $metric + ['metric_version' => self::VERSION] : $this->emptyMetric($merId, 'new_store');
    }

    /** 真实聚合（缓存内执行） */
    public function compute(int $merId): array
    {
        $now = time();
        $startTs = $now - self::WINDOW_DAYS * 86400;
        $start = date('Y-m-d H:i:s', $startTs);
        $merchant = Db::name('merchant')->where('mer_id', $merId)
            ->field('mer_id,mer_name,create_time,is_del,status')->find();
        if (!$merchant) return $this->emptyMetric($merId, 'new_store');

        $service = $this->serviceMonths((string)$merchant['create_time'], $now);

        // ① 有效订单（近 90 天已支付、未取消/未退款）
        $orders = Db::name('store_order')
            ->where('mer_id', $merId)
            ->where('paid', 1)
            ->where('is_del', 0)
            ->whereIn('status', self::VALID_ORDER_STATUS)
            ->where('pay_time', '>=', $start)
            ->where('pay_time', '<=', date('Y-m-d H:i:s', $now))
            ->field('order_id,pay_time,status')
            ->select()->toArray();
        $orderCnt = count($orders);

        // ② 发货时间（轨迹 pickup 优先，缺失退回发货状态流水）
        $shipMap = $this->shipTimeMap(array_column($orders, 'order_id'));

        $judged = 0;
        $onTime = 0;
        $deadline = self::ON_TIME_HOURS * 3600;
        foreach ($orders as $order) {
            $payTs = strtotime((string)$order['pay_time']);
            if (!$payTs) continue;
            $shipTs = (int)($shipMap[(int)$order['order_id']] ?? 0);
            if ($shipTs > 0) {
                $judged++;
                if ($shipTs - $payTs <= $deadline) $onTime++;
            } elseif ((int)$order['status'] === 0 && $now > $payTs + $deadline) {
                // 已超 24h 仍未发货：计入分母（超时）
                $judged++;
            }
        }

        // ③ 售后（近 90 天申请，不含买家撤销）
        $afterSaleCnt = (int)Db::name('meishida_after_sale')
            ->where('mer_id', $merId)
            ->where('create_time', '>=', $startTs)
            ->where('status', '<>', 4)
            ->count();
        $coldClaimCnt = (int)Db::name('meishida_after_sale')
            ->where('mer_id', $merId)
            ->where('create_time', '>=', $startTs)
            ->where('status', '<>', 4)
            ->where('type', 1) // 货损（冷链类）
            ->count();

        // ④ 门槛：达标签才展示（决策 #3-C）
        $qualified = $orderCnt >= self::MIN_ORDERS && $service['months'] >= self::MIN_SERVICE_MONTHS;
        $onTimeRate = null;
        $afterSaleRate = null;
        $reason = '';
        if (!$qualified) {
            $reason = '新店·暂无履约数据';
        } else {
            // 准时率样本不足时不下发假分，由前端显示「暂无足够发货记录」
            if ($judged >= self::MIN_SHIP_JUDGED) {
                $onTimeRate = number_format($onTime / $judged * 100, 1, '.', '');
            }
            $afterSaleRate = number_format($afterSaleCnt / max(1, $orderCnt) * 100, 1, '.', '');
        }

        return $this->payload($merId, [
            'qualified' => $qualified,
            'status' => $qualified ? 'ok' : 'new_store',
            'status_text' => $reason,
            'service_months' => $service['months'],
            'service_since' => $service['since'],
            'order_cnt' => $orderCnt,
            'ship_judged_cnt' => $judged,
            'ship_on_time_cnt' => $onTime,
            'after_sale_cnt' => $afterSaleCnt,
            'cold_chain_claim_cnt' => $coldClaimCnt,
            'on_time_ship_rate' => $onTimeRate,
            'after_sale_rate' => $afterSaleRate,
        ]);
    }

    /**
     * 发货时间映射：order_id => 最早一次发货时间戳
     * 优先「配送轨迹 pickup 节点」（取货=发货，真实动作），缺失时退回订单状态流水。
     */
    private function shipTimeMap(array $orderIds): array
    {
        $map = [];
        $orderIds = array_values(array_filter(array_map('intval', $orderIds)));
        if (!$orderIds) return $map;
        foreach (array_chunk($orderIds, 500) as $chunk) {
            $tracks = Db::name('meishida_delivery_track')
                ->whereIn('order_id', $chunk)
                ->where('node', 'pickup')
                ->field('order_id,MIN(create_time) AS ship_time')
                ->group('order_id')->select()->toArray();
            foreach ($tracks as $row) {
                $ts = strtotime((string)$row['ship_time']);
                if ($ts) $map[(int)$row['order_id']] = $ts;
            }
            $logs = Db::name('store_order_status')
                ->whereIn('order_id', $chunk)
                ->where('type', 'order')
                ->whereIn('change_type', self::SHIP_CHANGE_TYPES)
                ->field('order_id,MIN(change_time) AS ship_time')
                ->group('order_id')->select()->toArray();
            foreach ($logs as $row) {
                $ts = strtotime((string)$row['ship_time']);
                if (!$ts) continue;
                $oid = (int)$row['order_id'];
                if (!isset($map[$oid]) || $ts < $map[$oid]) {
                    // 轨迹缺失时用流水；两者都有时取更早的登记时间（对商家不苛刻）
                    $map[$oid] = isset($map[$oid]) ? min($map[$oid], $ts) : $ts;
                }
            }
        }
        return $map;
    }

    /** 经营整月数（按建店/入驻时间，满整月计；不足 1 月为 0） */
    private function serviceMonths(string $createTime, int $now): array
    {
        $since = $createTime ? strtotime($createTime) : 0;
        if (!$since || $since > $now) return ['months' => 0, 'since' => ''];
        $d1 = new \DateTime(date('Y-m-01', $since));
        $d2 = new \DateTime(date('Y-m-01', $now));
        $diff = $d1->diff($d2);
        $months = $diff->y * 12 + $diff->m;
        // 当月天数不足建店日 → 未满整月，减 1（例：3-15 建店，6-10 只算 2 个整月）
        if ((int)date('d', $now) < (int)date('d', $since)) $months = max(0, $months - 1);
        return ['months' => max(0, $months), 'since' => date('Y-m-d', $since)];
    }

    /** 统一响应体（含口径版本 / 门槛 / 规则文案，前端「如何计算」直接渲染，确保与后端公式一致） */
    private function payload(int $merId, array $metrics): array
    {
        return array_merge([
            'mer_id' => $merId,
            'metric_version' => self::VERSION,
            'window_days' => self::WINDOW_DAYS,
            'generated_at' => date('Y-m-d H:i:s'),
            'thresholds' => [
                'min_orders' => self::MIN_ORDERS,
                'min_service_months' => self::MIN_SERVICE_MONTHS,
                'on_time_hours' => self::ON_TIME_HOURS,
                'min_ship_judged' => self::MIN_SHIP_JUDGED,
                'window_days' => self::WINDOW_DAYS,
            ],
            'rule' => [
                ['k' => '发货准时率', 'v' => '近 ' . self::WINDOW_DAYS . ' 天已支付订单中，支付后 ' . self::ON_TIME_HOURS . ' 小时内完成发货（有取货/发货记录）的订单占比；超过 ' . self::ON_TIME_HOURS . ' 小时仍未发货的订单计入分母。'],
                ['k' => '售后率', 'v' => '近 ' . self::WINDOW_DAYS . ' 天售后申请单（不含买家撤销，含冷链货损）占已支付订单的比例。'],
                ['k' => '服务年限', 'v' => '按入驻（建店）时间计算，始终展示，不受展示门槛影响。'],
                ['k' => '展示门槛', 'v' => '近 ' . self::WINDOW_DAYS . ' 天有效订单 ≥ ' . self::MIN_ORDERS . ' 单且经营 ≥ ' . self::MIN_SERVICE_MONTHS . ' 个月才展示准时率/售后率；未达标显示「新店·暂无履约数据」，不展示 0% / 100% 假分。'],
                ['k' => '口径版本', 'v' => 'metric_version=' . self::VERSION . '；口径变更升版本并保留旧快照，历史展示不追溯改写。'],
            ],
        ], $metrics);
    }

    /** 空指标（商家不存在/未达标） */
    private function emptyMetric(int $merId, string $status): array
    {
        return $this->payload($merId, [
            'qualified' => false,
            'status' => $status,
            'status_text' => '新店·暂无履约数据',
            'service_months' => 0,
            'service_since' => '',
            'order_cnt' => 0,
            'ship_judged_cnt' => 0,
            'ship_on_time_cnt' => 0,
            'after_sale_cnt' => 0,
            'cold_chain_claim_cnt' => 0,
            'on_time_ship_rate' => null,
            'after_sale_rate' => null,
        ]);
    }
}
