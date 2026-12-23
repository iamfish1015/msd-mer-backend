<?php
// +----------------------------------------------------------------------
// | 每食达二开：G9 限购（D-531 规则引擎）
// | 口径：
// |   1) 商品级 + SKU 级；平台/商家多规则取严（每单取最小、各周期上限取最小）；
// |   2) 周期 none/day/month/activity，默认 activity；
// |   3) 计数按已支付有效订单实时聚合（paid=1, status>=0, is_del=0），
// |      整单退款/取消（status=-1）自动回补；已发货后的部分退款/售后仍计入；
// |   4) 未配置规则时回落原生 pay_limit/once_max_count（由原生链路继续校验）。
// | 红线：只约束数量，不读写价格/档位价/券门槛。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MeishidaPurchaseLimitRepository
{
    const TABLE = 'meishida_purchase_limit';
    const PERIODS = ['none', 'day', 'month', 'activity'];

    /** 单商品有效规则（含 SKU 过滤；空 sku 规则对所有 SKU 生效） */
    public function rulesOf(int $productId, string $sku = ''): array
    {
        if ($productId <= 0) return [];
        $rows = $this->queryRules([$productId]);
        return array_values(array_filter($rows, function ($r) use ($sku) {
            return (string)$r['sku'] === '' || (string)$r['sku'] === $sku;
        }));
    }

    /**
     * 合并规则取严：每单上限取最小；各周期上限分别取最小
     * @return array{once:int, limits:array<string,int>, rules:array}
     */
    public function effective(int $productId, string $sku = ''): array
    {
        $rows = $this->rulesOf($productId, $sku);
        $once = 0;
        $limits = [];
        foreach ($rows as $r) {
            $onceC = (int)$r['once_max_count'];
            if ($onceC > 0 && ($once === 0 || $onceC < $once)) $once = $onceC;
            $max = (int)$r['max_count'];
            $period = (string)$r['period_type'];
            if ($max > 0 && in_array($period, self::PERIODS, true)) {
                if (!isset($limits[$period]) || $max < $limits[$period]) $limits[$period] = $max;
            }
        }
        return ['once' => $once, 'limits' => $limits, 'rules' => $rows];
    }

    /**
     * 限购校验（加购/改数量/确认/建单共用）
     * @param int $uid 用户
     * @param int $productId 商品
     * @param string $sku SKU unique
     * @param int $incoming 本次购买/下单数量
     * @param int $extraCart 其他未支付购物车数量（加购/改数量时传入）
     * @param string $name 商品名（提示用，截断）
     */
    public function check(int $uid, int $productId, string $sku, int $incoming, int $extraCart = 0, string $name = ''): void
    {
        if ($uid <= 0 || $productId <= 0 || $incoming < 1) return;
        $eff = $this->effective($productId, $sku);
        if (!$eff['once'] && !$eff['limits']) return;

        $qty = $incoming + max(0, $extraCart);
        $prefix = $name !== '' ? '[' . mb_substr($name, 0, 10) . '] ' : '';

        if ($eff['once'] > 0 && $qty > $eff['once']) {
            throw new ValidateException($prefix . '每人每单限购 ' . $eff['once'] . ' 件');
        }
        $labels = [
            'none' => '每人限购',
            'day' => '每人每日限购',
            'month' => '每人每月限购',
            'activity' => '活动期每人限购',
        ];
        foreach ($eff['limits'] as $period => $max) {
            $paid = $this->paidCount($uid, $productId, $sku, $period, $eff['rules']);
            if ($paid + $qty > $max) {
                throw new ValidateException($prefix . $labels[$period] . ' ' . $max . ' 件，已购 ' . min($paid, $max) . ' 件');
            }
        }
    }

    /** 加购/改数量：把该商品同 SKU 的其他未支付购物车数量计入 */
    public function checkCart(int $uid, int $productId, string $sku, int $incoming, int $excludeCartNum = 0, string $name = ''): void
    {
        if ($uid <= 0 || $productId <= 0) return;
        $where = [
            'uid' => $uid, 'product_id' => $productId,
            'is_del' => 0, 'is_fail' => 0, 'is_pay' => 0,
        ];
        $q = Db::name('store_cart')->where($where);
        if ($sku !== '') $q->where('product_attr_unique', $sku);
        $extra = max(0, (int)$q->sum('cart_num') - max(0, $excludeCartNum));
        $this->check($uid, $productId, $sku, $incoming, $extra, $name);
    }

    /** 已支付有效订单数量（整单退款/取消 status=-1 不计；部分退款/售后仍计） */
    public function paidCount(int $uid, int $productId, string $sku, string $period, array $rules = []): int
    {
        $q = Db::name('store_order_product')->alias('op')
            ->join('store_order o', 'o.order_id = op.order_id')
            ->where('o.uid', $uid)->where('o.paid', 1)
            ->where('o.status', '>=', 0)->where('o.is_del', 0)
            ->where('op.product_id', $productId);
        if ($sku !== '') $q->where('op.product_sku', $sku);
        if ($period === 'day') {
            $q->where('o.pay_time', '>=', date('Y-m-d 00:00:00'));
        } elseif ($period === 'month') {
            $q->where('o.pay_time', '>=', date('Y-m-01 00:00:00'));
        } elseif ($period === 'activity') {
            [$start, $end] = $this->activityWindow($rules);
            if ($start) $q->where('o.pay_time', '>=', $start);
            if ($end) $q->where('o.pay_time', '<=', $end);
        }
        return (int)$q->sum('op.product_num');
    }

    /** 商品限购文案（自定义规则优先，未配置回落原生 pay_limit；$product 支持数组/模型） */
    public function textForProduct($product, string $sku = ''): string
    {
        if (is_object($product)) {
            $product = method_exists($product, 'toArray') ? $product->toArray() : (array)$product;
        }
        $product = is_array($product) ? $product : [];
        $pid = (int)($product['product_id'] ?? 0);
        if ($pid > 0) {
            $eff = $this->effective($pid, $sku);
            $parts = [];
            if ($eff['once'] > 0) $parts[] = '每单限购 ' . $eff['once'] . ' 件';
            $labels = [
                'none' => '每人限购',
                'day' => '每人每日限购',
                'month' => '每人每月限购',
                'activity' => '活动期每人限购',
            ];
            foreach ($eff['limits'] as $period => $max) {
                $parts[] = $labels[$period] . ' ' . $max . ' 件';
            }
            if ($parts) return implode('；', $parts);
        }
        return $this->nativeText($product);
    }

    /** 列表批量装饰 limit_text（商品级规则一次查询；SKU 级规则在详情/选规格时体现） */
    public function decorateList(array $list): array
    {
        if (!$list) return $list;
        $ids = [];
        foreach ($list as $item) {
            $pid = (int)($item['product_id'] ?? 0);
            if ($pid > 0) $ids[$pid] = $pid;
        }
        $textMap = [];
        if ($ids) {
            $rows = $this->queryRules(array_values($ids), true);
            $group = [];
            foreach ($rows as $r) {
                $group[(int)$r['product_id']][] = $r;
            }
            foreach ($group as $pid => $rules) {
                $textMap[$pid] = $this->textFromRules($rules);
            }
        }
        foreach ($list as &$item) {
            $pid = (int)($item['product_id'] ?? 0);
            $item['limit_text'] = $textMap[$pid] ?? $this->nativeText($item);
        }
        unset($item);
        return $list;
    }

    /** 规则文案（同商品多规则取严后输出） */
    private function textFromRules(array $rules): string
    {
        $once = 0;
        $limits = [];
        foreach ($rules as $r) {
            $onceC = (int)$r['once_max_count'];
            if ($onceC > 0 && ($once === 0 || $onceC < $once)) $once = $onceC;
            $max = (int)$r['max_count'];
            $period = (string)$r['period_type'];
            if ($max > 0 && in_array($period, self::PERIODS, true)) {
                if (!isset($limits[$period]) || $max < $limits[$period]) $limits[$period] = $max;
            }
        }
        $parts = [];
        if ($once > 0) $parts[] = '每单限购 ' . $once . ' 件';
        $labels = [
            'none' => '每人限购',
            'day' => '每人每日限购',
            'month' => '每人每月限购',
            'activity' => '活动期每人限购',
        ];
        foreach ($limits as $period => $max) {
            $parts[] = $labels[$period] . ' ' . $max . ' 件';
        }
        return implode('；', $parts);
    }

    /** 原生限购文案（未配置自定义规则时） */
    private function nativeText(array $p): string
    {
        $pay = (int)($p['pay_limit'] ?? 0);
        $max = (int)($p['once_max_count'] ?? 0);
        if ($max <= 0) return '';
        if ($pay === 1) return '每单限购 ' . $max . ' 件';
        if ($pay === 2) return '每人限购 ' . $max . ' 件';
        return '';
    }

    /** 查询启用且时间窗内的规则（批量；productLevel=true 只取商品级 sku=''） */
    private function queryRules(array $productIds, bool $productLevel = false): array
    {
        $now = date('Y-m-d H:i:s');
        $q = Db::name(self::TABLE)->whereIn('product_id', $productIds)->where('status', 1)
            ->where(function ($q) use ($now) {
                $q->whereNull('start_time')->whereOr('start_time', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('end_time')->whereOr('end_time', '>=', $now);
            });
        if ($productLevel) $q->where('sku', '');
        return $q->select()->toArray();
    }

    /** 活动期计数窗口：多条活动规则取最晚开始、最早结束 */
    private function activityWindow(array $rules): array
    {
        $start = null;
        $end = null;
        foreach ($rules as $r) {
            if ((string)$r['period_type'] !== 'activity') continue;
            if (!empty($r['start_time'])) $start = $start === null ? $r['start_time'] : max($start, $r['start_time']);
            if (!empty($r['end_time'])) $end = $end === null ? $r['end_time'] : min($end, $r['end_time']);
        }
        return [$start, $end];
    }

    /**
     * 后台规则列表（D-532）
     * @param array $where keyword/product_id/source/status/period_type
     * @param int $merId -1=平台全量；>=0=仅该商家
     */
    public function ruleList(array $where, int $page, int $limit, int $merId = -1): array
    {
        $build = function () use ($where, $merId) {
            $q = Db::name(self::TABLE);
            if ($merId >= 0) $q->where('mer_id', $merId);
            if (!empty($where['source'])) $q->where('source', (string)$where['source']);
            if (isset($where['status']) && $where['status'] !== '') $q->where('status', (int)$where['status']);
            if (!empty($where['period_type'])) $q->where('period_type', (string)$where['period_type']);
            if (!empty($where['product_id'])) $q->where('product_id', (int)$where['product_id']);
            if (!empty($where['keyword'])) {
                $ids = Db::name('store_product')->whereLike('store_name', '%' . $where['keyword'] . '%')->column('product_id');
                $q->whereIn('product_id', $ids ?: [-1]);
            }
            return $q;
        };
        $count = (int)$build()->count();
        $rows = $build()->order('limit_id desc')->page($page, $limit)->select()->toArray();
        $pids = array_values(array_unique(array_map('intval', array_column($rows, 'product_id'))));
        $products = $pids
            ? Db::name('store_product')->whereIn('product_id', $pids)->field('product_id,store_name,mer_id')->select()->toArray()
            : [];
        $pmap = [];
        foreach ($products as $p) $pmap[(int)$p['product_id']] = $p;
        $periods = $this->periodTexts();
        foreach ($rows as &$r) {
            $r['product_name'] = $pmap[(int)$r['product_id']]['store_name'] ?? '';
            $r['product_mer_id'] = (int)($pmap[(int)$r['product_id']]['mer_id'] ?? 0);
            $r['period_text'] = $periods[(string)$r['period_type']] ?? (string)$r['period_type'];
            $r['status'] = (int)$r['status'];
            $r['max_count'] = (int)$r['max_count'];
            $r['once_max_count'] = (int)$r['once_max_count'];
        }
        unset($r);
        return ['count' => $count, 'list' => $rows];
    }

    /** 保存规则（平台/商家，D-532；同 source+商品+SKU+周期 唯一，重复保存即更新） */
    public function saveRule(array $data, string $source, int $merId = 0): int
    {
        $pid = (int)($data['product_id'] ?? 0);
        $product = $pid > 0
            ? Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find()
            : null;
        if (!$product) throw new ValidateException('商品不存在');
        if ($source === 'merchant' && (int)$product['mer_id'] !== $merId) {
            throw new ValidateException('只能配置本品牌商品');
        }
        $sku = trim((string)($data['sku'] ?? ''));
        if ($sku !== '') {
            $skuExists = Db::name('store_product_attr_value')->where('product_id', $pid)
                ->where('unique', $sku)->count();
            if (!$skuExists) throw new ValidateException('SKU 不属于该商品');
        }
        $period = (string)($data['period_type'] ?? 'activity');
        if (!in_array($period, self::PERIODS, true)) throw new ValidateException('周期类型不合法');
        $max = (int)($data['max_count'] ?? 0);
        $once = (int)($data['once_max_count'] ?? 0);
        if ($max < 0 || $once < 0) throw new ValidateException('限购数量不能为负数');
        if ($max === 0 && $once === 0) throw new ValidateException('周期上限与每单上限至少填一项');
        $start = $this->normalizeTime($data['start_time'] ?? '');
        $end = $this->normalizeTime($data['end_time'] ?? '');
        if ($start && $end && $start >= $end) throw new ValidateException('开始时间需早于结束时间');
        $status = isset($data['status']) && $data['status'] !== '' ? ((int)$data['status'] ? 1 : 0) : 1;
        $now = date('Y-m-d H:i:s');
        $row = [
            'scope' => $sku === '' ? 'product' : 'sku',
            'source' => $source,
            'mer_id' => $source === 'merchant' ? $merId : 0,
            'product_id' => $pid,
            'sku' => $sku,
            'period_type' => $period,
            'max_count' => $max,
            'once_max_count' => $once,
            'start_time' => $start,
            'end_time' => $end,
            'status' => $status,
            'remark' => mb_substr((string)($data['remark'] ?? ''), 0, 120),
            'update_time' => $now,
        ];
        $id = (int)($data['limit_id'] ?? 0);
        if ($id > 0) {
            $exists = Db::name(self::TABLE)->where('limit_id', $id)->find();
            if (!$exists) throw new ValidateException('规则不存在');
            $this->assertOwn($exists, $source, $merId);
            Db::name(self::TABLE)->where('limit_id', $id)->update($row);
            return $id;
        }
        $dup = Db::name(self::TABLE)->where('source', $source)->where('product_id', $pid)
            ->where('sku', $sku)->where('period_type', $period)->find();
        if ($dup) {
            Db::name(self::TABLE)->where('limit_id', (int)$dup['limit_id'])->update($row);
            return (int)$dup['limit_id'];
        }
        $row['create_time'] = $now;
        return (int)Db::name(self::TABLE)->insertGetId($row);
    }

    /** 上下线规则（平台可操作全部；商家仅本店商品） */
    public function toggleRule(int $id, int $status, string $source, int $merId = 0): void
    {
        $row = Db::name(self::TABLE)->where('limit_id', $id)->find();
        if (!$row) throw new ValidateException('规则不存在');
        $this->assertOwn($row, $source, $merId);
        Db::name(self::TABLE)->where('limit_id', $id)
            ->update(['status' => $status ? 1 : 0, 'update_time' => date('Y-m-d H:i:s')]);
    }

    /** 越权校验：商家只能操作本店规则，平台只能操作平台规则 */
    private function assertOwn(array $row, string $source, int $merId): void
    {
        if ($source === 'merchant' && (int)$row['mer_id'] !== $merId) {
            throw new ValidateException('无权操作该规则');
        }
        if ($source === 'platform' && (string)$row['source'] !== 'platform') {
            throw new ValidateException('无权操作该规则');
        }
    }

    /** 时间规范化：空=长期；非法报错；统一 Y-m-d H:i:s */
    private function normalizeTime($value): ?string
    {
        $value = trim((string)$value);
        if ($value === '') return null;
        $ts = strtotime($value);
        if ($ts === false) throw new ValidateException('时间格式错误');
        return date('Y-m-d H:i:s', $ts);
    }

    private function periodTexts(): array
    {
        return [
            'none' => '不限周期',
            'day' => '每人每日',
            'month' => '每人每月',
            'activity' => '活动期',
        ];
    }
}
