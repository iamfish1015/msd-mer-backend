<?php
// +----------------------------------------------------------------------
// | 每食达 D-705：成本模板 + 模板绑定 + 成本解析
// | 解析顺序：SKU 成本项 > 商品成本项 > SKU 模板 > 商品模板 > 商户默认成本项 > 商户默认模板 > 0
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class CostTemplateRepository
{
    const TEMPLATE = 'meishida_cost_template';
    const BINDING = 'meishida_cost_binding';
    const COST = 'meishida_cost_module';

    const TYPES = ['delivery', 'packing', 'other'];
    const TYPE_NAMES = ['delivery' => '配送费', 'packing' => '打包费', 'other' => '其他'];
    const CALC_UNITS = ['item', 'order'];

    /** 模板列表：平台模板 + 本商户模板 */
    public function lst(int $merId): array
    {
        $merIds = $merId > 0 ? [0, $merId] : [0];
        $rows = Db::name(self::TEMPLATE)->where('is_del', 0)->where('status', 1)
            ->whereIn('mer_id', $merIds)->order('mer_id asc,template_id desc')->select()->toArray();
        foreach ($rows as &$row) {
            $row['items'] = $this->decodeItems((string)$row['items_json']);
            $row['is_platform'] = (int)$row['mer_id'] === 0;
            unset($row['items_json']);
        }
        unset($row);
        return ['list' => $rows];
    }

    /** 新建/编辑模板 */
    public function save(array $data, int $merId, int $operatorId = 0): array
    {
        $id = (int)($data['template_id'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') throw new ValidateException('模板名必填');
        if (mb_strlen($name) > 64) throw new ValidateException('模板名不超过 64 字');

        $items = $data['items'] ?? [];
        if (is_string($items)) $items = json_decode($items, true) ?: [];
        if (!is_array($items) || !$items) throw new ValidateException('至少配置一个成本项');
        $clean = [];
        foreach ($items as $it) {
            $type = (string)($it['type'] ?? 'other');
            if (!in_array($type, self::TYPES, true)) throw new ValidateException('成本类型无效');
            $amount = round((float)($it['amount'] ?? 0), 2);
            if ($amount < 0) throw new ValidateException('成本金额不能为负');
            $clean[] = [
                'type' => $type,
                'name' => mb_substr(trim((string)($it['name'] ?? '')), 0, 64),
                'amount' => $amount,
            ];
        }
        $now = date('Y-m-d H:i:s');
        if ($id > 0) {
            $exists = Db::name(self::TEMPLATE)->where('template_id', $id)->where('mer_id', $merId)
                ->where('is_del', 0)->find();
            if (!$exists) throw new ValidateException('模板不存在或无权修改');
            Db::name(self::TEMPLATE)->where('template_id', $id)->update([
                'name' => $name,
                'items_json' => json_encode($clean, JSON_UNESCAPED_UNICODE),
                'operator_id' => $operatorId,
                'update_time' => $now,
            ]);
            return ['template_id' => $id, 'updated' => true];
        }
        $newId = (int)Db::name(self::TEMPLATE)->insertGetId([
            'mer_id' => $merId,
            'name' => $name,
            'items_json' => json_encode($clean, JSON_UNESCAPED_UNICODE),
            'status' => 1,
            'operator_id' => $operatorId,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        return ['template_id' => $newId, 'created' => true];
    }

    /** 删除模板（被绑定时阻止） */
    public function remove(int $id, int $merId): array
    {
        $exists = Db::name(self::TEMPLATE)->where('template_id', $id)->where('mer_id', $merId)
            ->where('is_del', 0)->find();
        if (!$exists) throw new ValidateException('模板不存在或无权删除');
        $used = Db::name(self::BINDING)->where('template_id', $id)->where('status', 1)->count();
        if ($used > 0) throw new ValidateException('模板已被 ' . $used . ' 个商品/SKU 使用，请先解绑');
        Db::name(self::TEMPLATE)->where('template_id', $id)->update([
            'is_del' => 1, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['template_id' => $id, 'deleted' => true];
    }

    /** 批量绑定：targets=[{product_id,sku_unique}]，product_id=0 表示商户默认 */
    public function bind(int $merId, int $templateId, array $targets): array
    {
        $tpl = Db::name(self::TEMPLATE)->where('template_id', $templateId)->where('is_del', 0)
            ->where('status', 1)->whereIn('mer_id', [0, $merId])->find();
        if (!$tpl) throw new ValidateException('成本模板不存在或无权使用');
        if (!$targets) throw new ValidateException('请选择要套用的商品/SKU');
        $now = date('Y-m-d H:i:s');
        $done = 0;
        Db::transaction(function () use ($merId, $templateId, $targets, $now, &$done) {
            foreach ($targets as $t) {
                $productId = (int)($t['product_id'] ?? 0);
                $sku = trim((string)($t['sku_unique'] ?? ''));
                if ($productId > 0) {
                    $product = Db::name('store_product')->where('product_id', $productId)->field('mer_id')->find();
                    if (!$product || (int)$product['mer_id'] !== $merId) throw new ValidateException('商品不存在或不属于当前商户：' . $productId);
                    if ($sku !== '' && !Db::name('store_product_attr_value')
                        ->where('product_id', $productId)->where('unique', $sku)->count()) {
                        throw new ValidateException('SKU 不存在：' . $sku);
                    }
                } else {
                    $sku = '';
                }
                $exists = Db::name(self::BINDING)->where('mer_id', $merId)
                    ->where('product_id', $productId)->where('sku_unique', $sku)->find();
                if ($exists) {
                    Db::name(self::BINDING)->where('binding_id', (int)$exists['binding_id'])->update([
                        'template_id' => $templateId, 'status' => 1, 'update_time' => $now,
                    ]);
                } else {
                    Db::name(self::BINDING)->insert([
                        'mer_id' => $merId,
                        'product_id' => $productId,
                        'sku_unique' => $sku,
                        'template_id' => $templateId,
                        'status' => 1,
                        'create_time' => $now,
                        'update_time' => $now,
                    ]);
                }
                $done++;
            }
        });
        return ['bound' => $done, 'template_id' => $templateId];
    }

    /** 解绑（恢复继承） */
    public function unbind(int $merId, array $targets): array
    {
        $done = 0;
        foreach ($targets as $t) {
            $productId = (int)($t['product_id'] ?? 0);
            $sku = trim((string)($t['sku_unique'] ?? ''));
            $done += (int)Db::name(self::BINDING)->where('mer_id', $merId)
                ->where('product_id', $productId)->where('sku_unique', $sku)->delete();
        }
        return ['unbound' => $done];
    }

    /** 绑定列表（用于页面展示） */
    public function bindings(int $merId): array
    {
        $rows = Db::name(self::BINDING)->alias('b')
            ->leftJoin(self::TEMPLATE . ' t', 't.template_id = b.template_id')
            ->where('b.mer_id', $merId)->where('b.status', 1)
            ->field('b.*,t.name AS template_name,t.mer_id AS template_mer_id')
            ->order('b.product_id asc,b.sku_unique asc')->select()->toArray();
        return ['list' => $rows];
    }

    /** 解析某商品/SKU 的成本项（按件金额已乘数量） */
    public function resolve(int $merId, int $productId, string $sku, int $num): array
    {
        $sku = trim($sku);
        $num = max(1, $num);

        // 1) SKU 成本项
        if ($productId > 0 && $sku !== '') {
            $rows = $this->costRows($merId, $productId, $sku);
            if ($rows) return $this->pack($rows, 'sku_row', $num);
        }
        // 2) 商品成本项
        if ($productId > 0) {
            $rows = $this->costRows($merId, $productId, '');
            if ($rows) return $this->pack($rows, 'product_row', $num);
        }
        // 3) SKU 模板
        if ($productId > 0 && $sku !== '') {
            $hit = $this->binding($merId, $productId, $sku);
            if ($hit) return $this->packTemplate($hit, 'sku_template', $num);
        }
        // 4) 商品模板
        if ($productId > 0) {
            $hit = $this->binding($merId, $productId, '');
            if ($hit) return $this->packTemplate($hit, 'product_template', $num);
        }
        // 5) 商户默认成本项
        $rows = $this->costRows($merId, 0, '');
        if ($rows) return $this->pack($rows, 'merchant_row', $num);
        // 6) 商户默认模板
        $hit = $this->binding($merId, 0, '');
        if ($hit) return $this->packTemplate($hit, 'merchant_template', $num);

        return ['items' => [], 'amount' => 0.0, 'source' => 'none'];
    }

    /**
     * 订单级成本（按单计价）
     * 优先级：商户默认成本项(按单) > 商户默认模板(按单) > 平台默认配送费
     * 配送费公式：基础价 + max(0, 订单总件数 − 含件数) × 每件加价
     * @param bool $hasExplicitDelivery 明细已有按件配送费时不重复计默认配送
     */
    public function resolveOrderLevel(int $merId, int $totalQty, bool $hasExplicitDelivery = false): array
    {
        $totalQty = max(1, $totalQty);
        $raw = [];
        $source = '';

        $rows = Db::name(self::COST)->where('mer_id', $merId)->where('is_del', 0)->where('status', 1)
            ->where('product_id', 0)->where('sku_unique', '')->where('calc_unit', 'order')
            ->order('cost_id asc')->select()->toArray();
        if ($rows) {
            $source = 'merchant_row';
            foreach ($rows as $row) {
                $raw[] = ['type' => (string)$row['type'], 'name' => (string)$row['name'], 'amount' => (float)$row['amount']];
            }
        }
        if (!$raw) {
            $hit = $this->binding($merId, 0, '');
            if ($hit) {
                foreach ($this->decodeItems((string)($hit['items_json'] ?? '')) as $it) {
                    if ($it['calc_unit'] !== 'order') continue;
                    $raw[] = ['type' => $it['type'], 'name' => $it['name'], 'amount' => $it['amount']];
                }
                if ($raw) $source = 'merchant_template';
            }
        }
        if (!$raw && !$hasExplicitDelivery) {
            $raw[] = ['type' => 'delivery', 'name' => '配送费（默认）', 'amount' => $this->cfgFloat('cost.delivery_base', 7)];
            $packing = $this->cfgFloat('cost.packing_base', 0);
            if ($packing > 0) {
                $raw[] = ['type' => 'packing', 'name' => '打包费（默认）', 'amount' => $packing];
            }
            $source = 'platform_default';
        }

        $included = max(0, $this->cfgInt('cost.delivery_included_qty', 3));
        $extra = $this->cfgFloat('cost.delivery_extra', 1);
        $items = [];
        $total = 0.0;
        foreach ($raw as $it) {
            if ($it['type'] === 'delivery' && $hasExplicitDelivery) continue;
            $amount = $it['amount'];
            if ($it['type'] === 'delivery') {
                $amount += max(0, $totalQty - $included) * $extra;
            }
            $amount = round($amount, 2);
            if ($amount <= 0) continue;
            $total += $amount;
            $items[] = [
                'type' => $it['type'],
                'type_name' => self::TYPE_NAMES[$it['type']] ?? $it['type'],
                'name' => $it['name'],
                'unit_amount' => round((float)$it['amount'], 2),
                'num' => 1,
                'amount' => $amount,
                'calc_unit' => 'order',
                'source' => $source,
            ];
        }
        return ['items' => $items, 'amount' => round($total, 2), 'source' => $source ?: 'none'];
    }

    private function cfgFloat(string $key, float $default): float
    {
        try {
            return app()->make(MeishidaCommissionConfigRepository::class)->getFloat($key, $default);
        } catch (\Throwable $e) {
            return $default;
        }
    }

    private function cfgInt(string $key, int $default): int
    {
        try {
            return app()->make(MeishidaCommissionConfigRepository::class)->getInt($key, $default);
        } catch (\Throwable $e) {
            return $default;
        }
    }

    private function costRows(int $merId, int $productId, string $sku): array
    {
        return Db::name(self::COST)->where('mer_id', $merId)->where('is_del', 0)->where('status', 1)
            ->where('product_id', $productId)->where('sku_unique', $sku)
            ->order('cost_id asc')->select()->toArray();
    }

    private function binding(int $merId, int $productId, string $sku): array
    {
        $row = Db::name(self::BINDING)->alias('b')
            ->leftJoin(self::TEMPLATE . ' t', 't.template_id = b.template_id')
            ->where('b.mer_id', $merId)->where('b.product_id', $productId)
            ->where('b.sku_unique', $sku)->where('b.status', 1)
            ->where('t.is_del', 0)->where('t.status', 1)
            ->field('b.*,t.name AS template_name,t.items_json,t.mer_id AS template_mer_id')
            ->find();
        return $row ?: [];
    }

    private function pack(array $rows, string $source, int $num): array
    {
        $items = [];
        $total = 0.0;
        foreach ($rows as $row) {
            // 按单计价由订单级成本统一计算，不在这里按件重复
            if ((string)($row['calc_unit'] ?? 'item') === 'order') continue;
            $amount = round((float)$row['amount'] * $num, 2);
            $total += $amount;
            $items[] = [
                'type' => (string)$row['type'],
                'type_name' => self::TYPE_NAMES[$row['type']] ?? $row['type'],
                'name' => (string)$row['name'],
                'unit_amount' => (float)$row['amount'],
                'num' => $num,
                'amount' => $amount,
                'calc_unit' => 'item',
                'source' => $source,
            ];
        }
        return ['items' => $items, 'amount' => round($total, 2), 'source' => $source];
    }

    private function packTemplate(array $binding, string $source, int $num): array
    {
        $items = [];
        $total = 0.0;
        foreach ($this->decodeItems((string)($binding['items_json'] ?? '')) as $it) {
            if ((string)($it['calc_unit'] ?? 'item') === 'order') continue;
            $amount = round((float)$it['amount'] * $num, 2);
            $total += $amount;
            $items[] = [
                'type' => (string)$it['type'],
                'type_name' => self::TYPE_NAMES[$it['type']] ?? $it['type'],
                'name' => (string)$it['name'],
                'unit_amount' => (float)$it['amount'],
                'num' => $num,
                'amount' => $amount,
                'calc_unit' => 'item',
                'source' => $source,
                'template_id' => (int)$binding['template_id'],
                'template_name' => (string)($binding['template_name'] ?? ''),
            ];
        }
        return ['items' => $items, 'amount' => round($total, 2), 'source' => $source];
    }

    private function decodeItems(string $json): array
    {
        $items = json_decode($json, true);
        if (!is_array($items)) return [];
        $out = [];
        foreach ($items as $it) {
            $type = (string)($it['type'] ?? 'other');
            $unit = (string)($it['calc_unit'] ?? 'item');
            $out[] = [
                'type' => in_array($type, self::TYPES, true) ? $type : 'other',
                'type_name' => self::TYPE_NAMES[$type] ?? $type,
                'name' => (string)($it['name'] ?? ''),
                'amount' => round((float)($it['amount'] ?? 0), 2),
                'calc_unit' => in_array($unit, self::CALC_UNITS, true) ? $unit : 'item',
            ];
        }
        return $out;
    }
}
