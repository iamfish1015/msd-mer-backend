<?php
// +----------------------------------------------------------------------
// | 每食达 阶段1 价格模块（方案 10-方案-商品分润与价格体系-20261201.md §2）
// | 最低销售价必设 / 两档自动生成 / 大客户专属价 / 低于成本保护（预警+双重确认+审计）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class ProductPricingRepository
{
    const TIER_TABLE = 'meishida_price_tier';
    const GROUP_TABLE = 'meishida_buyer_group';
    const MEMBER_TABLE = 'meishida_buyer_group_member';
    const CUSTOMER_PRICE_TABLE = 'meishida_customer_price';
    const BELOW_COST_TABLE = 'meishida_below_cost_log';
    const RULE_ACK_TABLE = 'meishida_delivery_rule_ack';
    const DELIVERY_RULE_VERSION = 'v1-20261202';

    /** 读取商品价格模块全量数据 */
    public function get(int $productId, int $merId = 0): array
    {
        $product = Db::name('store_product')->where('product_id', $productId)
            ->where('is_del', 0)->find();
        if (!$product) throw new ValidateException('商品不存在');
        if ($merId > 0 && (int)$product['mer_id'] !== $merId) throw new ValidateException('无权操作该商品');

        $attrs = Db::name('store_product_attr_value')->where('product_id', $productId)
            ->field('value_id,sku,unique,cost,price,min_price')->select()->toArray();
        $tiers = Db::name(self::TIER_TABLE)->where('product_id', $productId)
            ->where('status', 1)->order('tier_no asc')->select()->toArray();
        $customerPrices = Db::name(self::CUSTOMER_PRICE_TABLE)->alias('c')
            ->leftJoin('meishida_buyer_group g', 'g.group_id = c.group_id')
            ->where('c.product_id', $productId)->where('c.status', 1)
            ->field('c.cp_id,c.sku_unique,c.group_id,c.price_type,c.value,g.group_name,g.level')
            ->select()->toArray();

        return [
            'product_id' => $productId,
            'mer_id' => (int)$product['mer_id'],
            'cost' => round((float)$product['cost'], 2),
            'min_price' => round((float)$product['min_price'], 2),
            'price' => round((float)$product['price'], 2),
            'ot_price' => round((float)$product['ot_price'], 2),
            'attrs' => array_map(function ($a) {
                $a['cost'] = round((float)$a['cost'], 2);
                $a['min_price'] = round((float)$a['min_price'], 2);
                $a['price'] = round((float)$a['price'], 2);
                return $a;
            }, $attrs),
            'tiers' => $this->withTierPrices($product, $tiers),
            'customer_prices' => $customerPrices,
        ];
    }

    /**
     * 保存价格设置：min_price（必设）+ 档位规则
     * data: { min_price, sku_min_price:{unique:price}, tiers:[{sku_unique,tier_no,mode,value}] }
     */
    public function saveTiers(int $productId, int $merId, array $data, int $operatorId = 0): array
    {
        $product = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$product) throw new ValidateException('商品不存在');
        if ($merId > 0 && (int)$product['mer_id'] !== $merId) throw new ValidateException('无权操作该商品');

        // 最低销售价必设
        $minPrice = isset($data['min_price']) ? (float)$data['min_price'] : 0;
        if ($minPrice <= 0) throw new ValidateException('最低销售价必须设置且大于 0');

        $cost = (float)$product['cost'];
        $now = date('Y-m-d H:i:s');
        $tierRows = [];
        $tier2 = null;
        foreach (($data['tiers'] ?? []) as $t) {
            $tierNo = (int)($t['tier_no'] ?? 2);
            $mode = (int)($t['mode'] ?? 1);
            $value = (float)($t['value'] ?? 0);
            if ($tierNo <= 1) continue; // 档1=最低销售价，系统固定
            $tierRows[] = [
                'mer_id' => (int)$product['mer_id'],
                'product_id' => $productId,
                'sku_unique' => (string)($t['sku_unique'] ?? ''),
                'tier_no' => $tierNo,
                'mode' => in_array($mode, [1, 2], true) ? $mode : 1,
                'value' => $value,
                'status' => 1,
                'create_time' => $now,
                'update_time' => $now,
            ];
            $tier2 = end($tierRows);
        }
        Db::transaction(function () use ($productId, $minPrice, $tierRows, $data) {
            $update = ['min_price' => $minPrice];
            // 成本价录入（商品级）
            if (isset($data['cost'])) {
                $update['cost'] = max(0, (float)$data['cost']);
            }
            Db::name('store_product')->where('product_id', $productId)->update($update);
            // SKU 级成本价 + 最低销售价
            foreach (($data['sku_costs'] ?? []) as $unique => $c) {
                Db::name('store_product_attr_value')->where('product_id', $productId)
                    ->where('unique', (string)$unique)
                    ->update(['cost' => max(0, (float)$c)]);
            }
            Db::name(self::TIER_TABLE)->where('product_id', $productId)->delete();
            if ($tierRows) Db::name(self::TIER_TABLE)->insertAll($tierRows);
            // SKU 级最低销售价（可覆盖）
            foreach (($data['sku_min_price'] ?? []) as $unique => $mp) {
                Db::name('store_product_attr_value')->where('product_id', $productId)
                    ->where('unique', (string)$unique)
                    ->update(['min_price' => max(0, (float)$mp)]);
            }
        });

        $tierPrice = null;
        if ($tier2) {
            $tierPrice = $tier2['mode'] === 1
                ? round($minPrice * (1 + $tier2['value'] / 100), 2)
                : round($minPrice + $tier2['value'], 2);
        }
        $warnings = $this->belowCostItems($productId, (int)$product['mer_id'], $operatorId, true);
        return [
            'product_id' => $productId,
            'min_price' => round($minPrice, 2),
            'tier1_price' => round($minPrice, 2),
            'tier2_price' => $tierPrice,
            'cost' => $cost,
            'below_cost' => $warnings,
        ];
    }

    /** 档位价格预览（不落库）：按规则从最低售价推导 */
    public function previewTiers(float $minPrice, array $tiers): array
    {
        $out = [['tier_no' => 1, 'name' => '最低销售价（统一销售价）', 'price' => round($minPrice, 2)]];
        foreach ($tiers as $t) {
            $mode = (int)($t['mode'] ?? 1);
            $value = (float)($t['value'] ?? 0);
            $price = $mode === 1 ? $minPrice * (1 + $value / 100) : $minPrice + $value;
            $out[] = [
                'tier_no' => (int)($t['tier_no'] ?? 2),
                'name' => '第' . (int)($t['tier_no'] ?? 2) . '档',
                'mode' => $mode,
                'value' => $value,
                'price' => round($price, 2),
            ];
        }
        return $out;
    }

    /** 大客户专属价批量保存 */
    public function saveCustomerPrices(int $productId, int $merId, array $rows, int $operatorId = 0): array
    {
        $product = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$product) throw new ValidateException('商品不存在');
        if ($merId > 0 && (int)$product['mer_id'] !== $merId) throw new ValidateException('无权操作该商品');

        $now = date('Y-m-d H:i:s');
        $insert = [];
        foreach ($rows as $r) {
            $groupId = (int)($r['group_id'] ?? 0);
            if ($groupId <= 0) throw new ValidateException('买家分组必选');
            if (!Db::name(self::GROUP_TABLE)->where('group_id', $groupId)->where('is_del', 0)->count()) {
                throw new ValidateException('买家分组不存在');
            }
            $insert[] = [
                'mer_id' => (int)$product['mer_id'],
                'product_id' => $productId,
                'sku_unique' => (string)($r['sku_unique'] ?? ''),
                'group_id' => $groupId,
                'price_type' => (int)($r['price_type'] ?? 1) === 2 ? 2 : 1,
                'value' => (float)($r['value'] ?? 0),
                'status' => 1,
                'operator_id' => $operatorId,
                'create_time' => $now,
                'update_time' => $now,
            ];
        }
        Db::transaction(function () use ($productId, $insert, $now) {
            Db::name(self::CUSTOMER_PRICE_TABLE)->where('product_id', $productId)->update(['status' => 0, 'update_time' => $now]);
            if ($insert) Db::name(self::CUSTOMER_PRICE_TABLE)->insertAll($insert);
        });
        return $this->belowCostItems($productId, (int)$product['mer_id'], $operatorId, true);
    }

    /** 买家分组 */
    public function groups(int $merId): array
    {
        return Db::name(self::GROUP_TABLE)->where('mer_id', $merId)->where('is_del', 0)
            ->order('level asc,group_id asc')->select()->toArray();
    }

    public function saveGroup(int $merId, array $data, int $operatorId = 0): array
    {
        $name = trim((string)($data['group_name'] ?? ''));
        if ($name === '') throw new ValidateException('分组名必填');
        $level = (int)($data['level'] ?? 1);
        if (!in_array($level, [1, 2, 3], true)) throw new ValidateException('分组层级无效');
        $now = date('Y-m-d H:i:s');
        $groupId = (int)($data['group_id'] ?? 0);
        if ($groupId > 0) {
            Db::name(self::GROUP_TABLE)->where('group_id', $groupId)->where('mer_id', $merId)->update([
                'group_name' => $name, 'level' => $level,
                'remark' => (string)($data['remark'] ?? ''), 'update_time' => $now,
            ]);
        } else {
            $groupId = (int)Db::name(self::GROUP_TABLE)->insertGetId([
                'mer_id' => $merId, 'group_name' => $name, 'level' => $level,
                'remark' => (string)($data['remark'] ?? ''), 'create_time' => $now, 'update_time' => $now,
            ]);
        }
        return ['group_id' => $groupId];
    }

    public function setGroupMembers(int $merId, int $groupId, array $uids): array
    {
        $group = Db::name(self::GROUP_TABLE)->where('group_id', $groupId)->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$group) throw new ValidateException('分组不存在');
        // 支持传 uid 或 11 位手机号（商户按手机号维护客户）
        $cleanUids = [];
        foreach ($uids as $token) {
            $token = trim((string)$token);
            if ($token === '') continue;
            if (preg_match('/^1[3-9]\d{9}$/', $token)) {
                $uid = (int)Db::name('user')->where('phone', $token)->value('uid');
            } else {
                $uid = (int)$token;
            }
            if ($uid > 0) $cleanUids[$uid] = $uid;
        }
        $cleanUids = array_values($cleanUids);
        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($groupId, $cleanUids, $now) {
            Db::name(self::MEMBER_TABLE)->where('group_id', $groupId)->delete();
            foreach ($cleanUids as $uid) {
                Db::name(self::MEMBER_TABLE)->insert(['group_id' => $groupId, 'uid' => $uid, 'create_time' => $now]);
            }
        });
        return ['group_id' => $groupId, 'count' => count($cleanUids)];
    }

    public function groupMembers(int $merId, int $groupId): array
    {
        $group = Db::name(self::GROUP_TABLE)->where('group_id', $groupId)->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$group) throw new ValidateException('分组不存在');
        $uids = Db::name(self::MEMBER_TABLE)->where('group_id', $groupId)->column('uid');
        $users = $uids ? Db::name('user')->whereIn('uid', $uids)->field('uid,nickname,phone')->select()->toArray() : [];
        return ['group_id' => $groupId, 'members' => $users];
    }

    /** 低于成本检查：返回预警清单（不落审计） */
    public function checkBelowCost(int $productId, int $merId = 0): array
    {
        $product = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$product) throw new ValidateException('商品不存在');
        if ($merId > 0 && (int)$product['mer_id'] !== $merId) throw new ValidateException('无权操作该商品');
        return $this->belowCostItems($productId, (int)$product['mer_id'], 0, false);
    }

    /**
     * 低于成本确认/审批（双重确认 + 审计）
     * action: 1=商户逐项确认 2=平台审批通过 3=平台驳回
     */
    public function auditBelowCost(int $productId, array $items, string $reason, int $operatorId, string $operatorType = 'merchant', int $action = 1): array
    {
        $product = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$product) throw new ValidateException('商品不存在');
        $operatorType = $operatorType === 'platform' ? 'platform' : 'merchant';
        if (!in_array($action, [1, 2, 3], true)) throw new ValidateException('动作无效');
        if (!$items) throw new ValidateException('确认明细为空');

        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($items as $it) {
            $rows[] = [
                'mer_id' => (int)$product['mer_id'],
                'product_id' => $productId,
                'sku_unique' => (string)($it['sku_unique'] ?? ''),
                'cost' => round((float)($it['cost'] ?? 0), 2),
                'sale_price' => round((float)($it['sale_price'] ?? 0), 2),
                'diff' => round((float)($it['sale_price'] ?? 0) - (float)($it['cost'] ?? 0), 2),
                'action' => $action,
                'operator_id' => $operatorId,
                'operator_type' => $operatorType,
                'reason' => $reason,
                'confirm_items' => json_encode($items, JSON_UNESCAPED_UNICODE),
                'create_time' => $now,
            ];
        }
        Db::name(self::BELOW_COST_TABLE)->insertAll($rows);
        return ['logged' => count($rows)];
    }

    /** 审计日志 */
    public function logs(int $productId, int $page = 1, int $limit = 20): array
    {
        $query = Db::name(self::BELOW_COST_TABLE)->where('product_id', $productId);
        $count = (int)(clone $query)->count();
        $list = $query->order('log_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['confirm_items'] = json_decode((string)$row['confirm_items'], true) ?: [];
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    /** 档位数据附带计算价 */
    private function withTierPrices(array $product, array $tiers): array
    {
        $minPrice = (float)($product['min_price'] > 0 ? $product['min_price'] : $product['price']);
        $out = [[
            'tier_no' => 1,
            'name' => '最低销售价（统一销售价）',
            'mode' => 0,
            'value' => 0,
            'price' => round($minPrice, 2),
            'sku_unique' => '',
        ]];
        foreach ($tiers as $t) {
            $mode = (int)$t['mode'];
            $value = (float)$t['value'];
            $price = $mode === 1 ? $minPrice * (1 + $value / 100) : $minPrice + $value;
            $out[] = [
                'tier_no' => (int)$t['tier_no'],
                'name' => '第' . (int)$t['tier_no'] . '档',
                'mode' => $mode,
                'value' => $value,
                'price' => round($price, 2),
                'sku_unique' => (string)$t['sku_unique'],
            ];
        }
        return $out;
    }

    /** 汇总低于成本项：档位价/大客户价 < 成本（SKU 成本优先） */
    private function belowCostItems(int $productId, int $merId, int $operatorId = 0, bool $writeLog = false): array
    {
        $product = Db::name('store_product')->where('product_id', $productId)->find();
        if (!$product) return [];
        $pCost = (float)$product['cost'];
        $minPrice = (float)$product['min_price'];
        $items = [];

        // 产品级
        if ($minPrice > 0 && $pCost > 0 && $minPrice < $pCost) {
            $items[] = [
                'scope' => 'product', 'sku_unique' => '',
                'cost' => round($pCost, 2), 'sale_price' => round($minPrice, 2),
                'diff' => round($minPrice - $pCost, 2), 'target' => '最低销售价',
            ];
        }
        // 档位价
        $tiers = Db::name(self::TIER_TABLE)->where('product_id', $productId)->where('status', 1)->select()->toArray();
        foreach ($tiers as $t) {
            $mode = (int)$t['mode'];
            $value = (float)$t['value'];
            $price = $mode === 1 ? $minPrice * (1 + $value / 100) : $minPrice + $value;
            if ($pCost > 0 && $price < $pCost) {
                $items[] = [
                    'scope' => 'tier', 'sku_unique' => (string)$t['sku_unique'],
                    'cost' => round($pCost, 2), 'sale_price' => round($price, 2),
                    'diff' => round($price - $pCost, 2), 'target' => '第' . (int)$t['tier_no'] . '档',
                ];
            }
        }
        // 大客户专属价
        $cps = Db::name(self::CUSTOMER_PRICE_TABLE)->where('product_id', $productId)->where('status', 1)->select()->toArray();
        $attrCosts = Db::name('store_product_attr_value')->where('product_id', $productId)
            ->column('cost', 'unique');
        foreach ($cps as $c) {
            if ((int)$c['price_type'] !== 1) continue; // 折扣点数不直接比价
            $cost = (string)$c['sku_unique'] !== '' && isset($attrCosts[(string)$c['sku_unique']])
                ? (float)$attrCosts[(string)$c['sku_unique']] : $pCost;
            $price = (float)$c['value'];
            if ($cost > 0 && $price < $cost) {
                $items[] = [
                    'scope' => 'customer_price', 'sku_unique' => (string)$c['sku_unique'],
                    'cost' => round($cost, 2), 'sale_price' => round($price, 2),
                    'diff' => round($price - $cost, 2), 'target' => '大客户专属价(组' . (int)$c['group_id'] . ')',
                ];
            }
        }
        return $items;
    }

    /**
     * 平台统一配送规则（商户端展示 + 确认状态）
     * 1.0.273（2026-12-16）：文案精简为商户可读口径，删除「用户端运费」条目（共 3 条）；
     * 同城按生产当前 msd_city_shift2_enabled=1 双截单口径（08:00 / 13:00）撰写；
     * ackDeliveryRule 留痕逻辑与 DELIVERY_RULE_VERSION 均不变（旧确认记录继续有效）。
     */
    public function deliveryRule(int $merId): array
    {
        $rules = [
            ['key' => 'city', 'title' => '南宁邮政 · 同城配送', 'desc' => '平台统一安排南宁邮政配送；每天 08:00、13:00 截单，截单前下单当天送达，13:00 后次日送达（以结算页为准）。'],
            ['key' => 'express', 'title' => '全国物流', 'desc' => '按订单安排快递发货（顺丰/邮政等），运费与时效以结算页及物流为准。'],
            ['key' => 'self', 'title' => '自配送', 'desc' => '品牌自行配送；配送范围与送达时间以品牌约定为准。'],
        ];
        $ack = Db::name(self::RULE_ACK_TABLE)
            ->where('mer_id', $merId)
            ->where('rule_version', self::DELIVERY_RULE_VERSION)
            ->find();
        return [
            'version' => self::DELIVERY_RULE_VERSION,
            'rules' => $rules,
            'acked' => (bool)$ack,
            'ack_time' => $ack['ack_time'] ?? '',
        ];
    }

    /** 商户确认配送规则（mer_id + 版本唯一，留痕） */
    public function ackDeliveryRule(int $merId, int $adminId = 0): array
    {
        if ($merId <= 0) throw new ValidateException('品牌信息缺失');
        $now = date('Y-m-d H:i:s');
        $exists = Db::name(self::RULE_ACK_TABLE)
            ->where('mer_id', $merId)
            ->where('rule_version', self::DELIVERY_RULE_VERSION)
            ->find();
        if ($exists) {
            if (!$exists['ack_time']) {
                Db::name(self::RULE_ACK_TABLE)->where('ack_id', $exists['ack_id'])
                    ->update(['ack_time' => $now, 'admin_id' => $adminId]);
            }
        } else {
            Db::name(self::RULE_ACK_TABLE)->insert([
                'mer_id' => $merId,
                'admin_id' => $adminId,
                'rule_version' => self::DELIVERY_RULE_VERSION,
                'ack_time' => $now,
            ]);
        }
        return ['acked' => true, 'ack_time' => $now, 'version' => self::DELIVERY_RULE_VERSION];
    }
}
