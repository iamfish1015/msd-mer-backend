<?php
// +----------------------------------------------------------------------
// | 每食达二开：商品卡批量扩展（D-703）
// | 输入 ids（逗号分隔，≤30）；输出每个商品的券减金额、券后价、好评率
// | P1-6（惠农三批一波）：开关开 + 已登录 + 分销员身份时，增量返回预计可赚（earn_est）
// | 只读：不改价格、不下单；无券/无评价返回 0/空
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaCommissionConfigRepository;
use app\common\repositories\meishida\ProfitRoleOverrideRepository;
use app\common\repositories\meishida\ProfitRuleRepository;
use app\common\repositories\store\product\ProductTierPriceRepository;
use app\common\services\meishida\RatingVisibilityService;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class ProductCardExtController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function batch()
    {
        $ids = (string)$this->request->param('ids/s', '');
        $ids = array_values(array_filter(array_map('intval', explode(',', $ids))));
        $ids = array_slice(array_values(array_unique($ids)), 0, 30);
        if (!$ids) return app('json')->success([]);

        $rows = Db::name('store_product')->whereIn('product_id', $ids)
            ->field('product_id,mer_id,price,ot_price,cost,rate,reply_count,store_name,product_type,is_price_negotiable')
            ->select()->toArray();
        if (!$rows) return app('json')->success([]);

        // 好评率：product_score >= 4 视为好评；评分展示关闭时跳过评价查询（2026-12-14 隐藏期）
        $rates = [];
        $reviewOn = RatingVisibilityService::enabled();
        $reply = $reviewOn ? Db::name('store_product_reply')->whereIn('product_id', $ids)
            ->where('is_del', 0)
            ->field('product_id, COUNT(*) total, SUM(IF(product_score>=4,1,0)) good')
            ->group('product_id')->select()->toArray() : [];
        if ($reviewOn) {
            foreach ($reply as $r) {
                $total = (int)$r['total'];
                if ($total > 0) $rates[(int)$r['product_id']] = round(((int)$r['good']) / $total * 100) . '%';
            }
        }

        // 商户领取型券（send_type=0，店铺券/店铺商品券）
        $merIds = array_values(array_unique(array_map(function ($r) { return (int)$r['mer_id']; }, $rows)));
        $now = time();
        $coupons = Db::name('store_coupon')->whereIn('mer_id', $merIds)
            ->where('status', 1)->where('is_del', 0)
            ->where('type', '<', 10)->where('send_type', 0)
            ->select()->toArray();
        $valid = [];
        foreach ($coupons as $c) {
            if ((int)($c['is_limited'] ?? 0) === 1 && (int)($c['remain_count'] ?? 0) <= 0) continue;
            if ((int)($c['is_timeout'] ?? 0) === 1) {
                $s = $this->ts($c['start_time'] ?? 0);
                $e = $this->ts($c['end_time'] ?? 0);
                if (($s && $s > $now) || ($e && $e < $now)) continue;
            }
            if ((int)($c['coupon_type'] ?? 0) === 1) {
                $e = $this->ts($c['use_end_time'] ?? 0);
                if ($e && $e < $now) continue;
            }
            $valid[] = $c;
        }
        $cpSet = [];
        if ($valid) {
            $cpRows = Db::name('store_coupon_product')
                ->whereIn('coupon_id', array_column($valid, 'coupon_id'))
                ->field('coupon_id,product_id')->select()->toArray();
            foreach ($cpRows as $m) $cpSet[$m['coupon_id'] . '_' . $m['product_id']] = 1;
        }

        $out = [];
        foreach ($rows as $p) {
            $pid = (int)$p['product_id'];
            $merId = (int)$p['mer_id'];
            $price = (float)$p['price'];
            $best = 0;
            foreach ($valid as $c) {
                if ((int)$c['mer_id'] !== $merId) continue;
                if ((int)$c['type'] === 1 && empty($cpSet[$c['coupon_id'] . '_' . $pid])) continue;
                if ($price < (float)($c['use_min_price'] ?? 0)) continue;
                $best = max($best, (float)($c['coupon_price'] ?? 0));
            }
            $out[(string)$pid] = [
                'coupon_discount' => round($best, 2),
                'after_coupon_price' => $best > 0 ? max(0, round($price - $best, 2)) : 0,
                'review_rate' => $reviewOn ? ($rates[$pid] ?? '') : '',
                'reply_count' => $reviewOn ? (int)($p['reply_count'] ?? 0) : 0,
            ];
        }
        // P1-6 预计可赚：纯增量字段，未命中（开关关/未登录/非分销员/无价）时一个字段都不加
        $earn = $this->earningFields($rows);
        foreach ($earn as $pid => $fields) {
            if (isset($out[$pid])) $out[$pid] = array_merge($out[$pid], $fields);
        }
        return app('json')->success($out);
    }

    /**
     * P1-6 预计可赚（分享可赚 ¥x）
     * 口径（D-813-R2 / 计划 §3.4）：
     *   1) 比例：上级自定义覆盖 > 命中规则的分销员行 > 角色默认值（profit.salesman_default）；
     *   2) 基数：用户本人实际档位价（「我的价」，含大客户专属价），禁止用列表价；
     *   3) 金额：四舍五入到分；低于展示门槛不展示（不出现「预计可赚 ¥0.00」）；
     *   4) 风控：仅开关开 + 已登录 + 生效分销员身份（salesman/distributor）时展示；
     *      未登录/普通买家一律不返回字段（lead 风控口径，严于计划 §3.4 验收 2 的「成为分销员可赚」）。
     * @param array $rows store_product 行（含 product_id/mer_id/price/cost 等）
     * @return array pid => 增量字段
     */
    private function earningFields(array $rows): array
    {
        // 先判登录（零查询）：未登录直接返回，游客/普通访客不做任何多余查询
        $uid = ($this->request->hasMacro('isLogin') && $this->request->isLogin()) ? (int)$this->request->uid() : 0;
        if ($uid <= 0) return [];
        try {
            $cfg = app()->make(MeishidaCommissionConfigRepository::class);
            if (!$cfg->getBool('card_earning.switch', false)) return [];
        } catch (\Throwable $e) {
            return [];
        }
        // D-814-R2 身份互斥：以生效的 role_binding(salesman/distributor) 判定分销员身份
        $isSalesman = Db::name('meishida_role_binding')->where('uid', $uid)
            ->whereIn('role_key', ['salesman', 'distributor'])
            ->where('status', 1)->where('is_del', 0)->count() > 0;
        if (!$isSalesman) return [];

        // 1) 比例：批量命中规则（商品级 > 商户默认 > 平台全局）
        $pairs = [];
        foreach ($rows as $row) {
            $pairs[] = ['mer_id' => (int)$row['mer_id'], 'product_id' => (int)$row['product_id']];
        }
        $rules = [];
        try {
            $rules = app()->make(ProfitRuleRepository::class)->resolveMany($pairs);
        } catch (\Throwable $e) {
            $rules = [];
        }
        // 1.1) 上级（L4）对下属分销员的自定义比例：商户级覆盖 > 全商户覆盖（表缺失时静默降级）
        $overrideRates = [];
        try {
            $overrideRepo = app()->make(ProfitRoleOverrideRepository::class);
            if ($overrideRepo->tableReady()) {
                $merIds = array_values(array_unique(array_map(function ($r) { return (int)$r['mer_id']; }, $rows)));
                foreach ($merIds as $merId) {
                    $override = $overrideRepo->effectiveRate($uid, $merId);
                    if ($override && (int)$override['rate'] > 0) $overrideRates[$merId] = (int)$override['rate'];
                }
            }
        } catch (\Throwable $e) {
            $overrideRates = [];
        }

        // 2) 基数：按「我的价」（档位价 / 大客户专属价）批量取价，不用列表价（D-813-R2 基数口径）
        $priceRows = [];
        foreach ($rows as $row) {
            $priceRows[] = [
                'product_id' => (int)$row['product_id'],
                'mer_id' => (int)$row['mer_id'],
                'price' => (float)$row['price'],
                'ot_price' => (float)($row['ot_price'] ?? 0),
                'cost' => (float)($row['cost'] ?? 0),
                'product_type' => (int)($row['product_type'] ?? 0),
                'is_price_negotiable' => (int)($row['is_price_negotiable'] ?? 0),
            ];
        }
        $priceMap = [];
        try {
            $userInfo = $this->request->userInfo();
            app()->make(ProductTierPriceRepository::class)->applyListPrices($priceRows, $userInfo);
            foreach ($priceRows as $row) {
                $priceMap[(int)$row['product_id']] = [
                    'price' => (float)($row['price'] ?? 0),
                    'price_visible' => (int)($row['price_visible'] ?? 0),
                    'is_mine' => (int)($row['is_mine'] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            $priceMap = [];
        }

        // 3) 展示配置（后台「佣金/推广参数」可调）
        $text = '分享可赚';
        $tip = '预计佣金，以结算为准';
        $minAmount = 0.01;
        $defaultRate = (float)ProfitRuleRepository::SALESMAN_DEFAULT;
        try {
            $text = $this->cfgText($cfg, 'card_earning.text', $text);
            $tip = $this->cfgText($cfg, 'card_earning.tip', $tip);
            $minAmount = max(0, $cfg->getFloat('card_earning.min_amount', $minAmount));
            $defaultRate = $cfg->getFloat('profit.salesman_default', $defaultRate);
        } catch (\Throwable $e) {
        }

        $out = [];
        foreach ($rows as $row) {
            $pid = (int)$row['product_id'];
            $merId = (int)$row['mer_id'];
            $price = (float)($priceMap[$pid]['price'] ?? 0);
            $visible = (int)($priceMap[$pid]['price_visible'] ?? 0);
            $isMine = (int)($priceMap[$pid]['is_mine'] ?? 0);
            // 无价（未认证/无配价/议价）或未按本人客户类型定档 → 不估算，避免误导
            if ($price <= 0 || $visible !== ProductTierPriceRepository::VISIBLE_OK || $isMine !== 1) continue;

            $rate = 0.0;
            $rateSource = '';
            if (isset($overrideRates[$merId])) {
                $rate = (float)$overrideRates[$merId];
                $rateSource = 'override';
            } else {
                $rule = $rules[$merId . ':' . $pid] ?? null;
                if ($rule) {
                    foreach ($rule['items'] as $item) {
                        if ((string)$item['role_key'] !== 'salesman') continue;
                        if ((int)$item['rate_type'] !== 1) continue; // 定额项不参与比例估算
                        $rate = (float)$item['value'];
                        $rateSource = 'rule';
                        break;
                    }
                }
                if ($rate <= 0 && $defaultRate > 0) {
                    $rate = $defaultRate;
                    $rateSource = 'default';
                }
            }
            if ($rate <= 0 || $rate > 100) continue;

            $earn = round($price * $rate / 100, 2); // 四舍五入到分
            if ($earn < $minAmount) continue;
            $out[(string)$pid] = [
                'earn_est' => $earn,
                'earn_est_text' => $text . ' ¥' . number_format($earn, 2, '.', ''),
                'earn_rate' => round($rate, 2),
                'earn_rate_source' => $rateSource,
                'earn_tip' => $tip,
            ];
        }
        return $out;
    }

    /** 配置文本值（空串回落默认） */
    private function cfgText(MeishidaCommissionConfigRepository $cfg, string $key, string $default): string
    {
        $row = $cfg->get($key);
        if (!$row || !isset($row['value'])) return $default;
        $value = trim((string)$row['value']);
        return $value !== '' ? $value : $default;
    }

    private function ts($value): int
    {
        if (!$value) return 0;
        if (is_numeric($value)) return (int)$value;
        $t = strtotime((string)$value);
        return $t ?: 0;
    }
}
