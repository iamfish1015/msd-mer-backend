<?php
// +----------------------------------------------------------------------
// | 每食达二开：G10 大促氛围（D-535 平台满减引擎）
// | 口径：
// |   1) 仅普通商品（product_type=0）参与；拿样副本/秒杀/拼车/拿样等活动商品不参与；
// |   2) 门槛与分摊基数 = 商品实付（不含运费）；
// |   3) 最高一档生效；与平台券互斥取金额大者，相等时满减生效（券保留）；
// |   4) 单档减免 >5000 元需审批通过后才参与计算；
// |   5) 订单落旁路快照，退款按快照分摊回补；不改 store_order 核心字段、不改商品价格。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MeishidaPromotionRepository
{
    const PROMOTION_TABLE = 'meishida_promotion';
    const DISCOUNT_TABLE = 'meishida_promotion_discount';
    const ORDER_TABLE = 'meishida_promotion_order';

    /** 单档减免审批线（元） */
    const APPROVAL_LINE = 5000.00;

    /**
     * 当前生效活动：启用、未删除、时间窗内；多活动取 priority 最大（再按 ID 倒序）
     */
    public function currentPromotion(): ?array
    {
        $now = date('Y-m-d H:i:s');
        $row = Db::name(self::PROMOTION_TABLE)
            ->where('status', 1)->where('is_del', 0)
            ->where(function ($q) use ($now) {
                $q->whereNull('start_time')->whereOr('start_time', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('end_time')->whereOr('end_time', '>=', $now);
            })
            ->order('priority desc, promotion_id desc')
            ->find();
        return $row ?: null;
    }

    /** 活动档位（启用，门槛倒序） */
    public function tiers(int $promotionId): array
    {
        if ($promotionId <= 0) return [];
        return Db::name(self::DISCOUNT_TABLE)
            ->where('promotion_id', $promotionId)
            ->where('status', 1)
            ->order('threshold desc, priority desc, discount_id asc')
            ->select()->toArray();
    }

    /**
     * 满减试算：命中最高减免档位
     * @param float $base 商品实付（不含运费）
     * @return array|null promotion_id/discount_id/name/threshold/amount/discount_amount
     */
    public function quote(float $base): ?array
    {
        if ($base <= 0) return null;
        $promotion = $this->currentPromotion();
        if (!$promotion) return null;
        $best = null;
        foreach ($this->tiers((int)$promotion['promotion_id']) as $tier) {
            $threshold = (float)$tier['threshold'];
            if ($threshold > $base) continue;
            $amount = (float)$tier['amount'];
            if ($amount <= 0) continue;
            // 审批线：档位减免 >5000 且未审批通过，不参与计算
            if ((float)$tier['amount'] > self::APPROVAL_LINE && (int)$tier['approval_status'] !== 1) continue;
            if ((float)$tier['max_discount'] > 0) {
                $amount = min($amount, (float)$tier['max_discount']);
            }
            // 最高一档：门槛最高者生效；同门槛取减免大者、再取优先级高者
            if ($best === null
                || $threshold > $best['threshold']
                || ($threshold == $best['threshold'] && $amount > $best['discount_amount'])
                || ($threshold == $best['threshold'] && $amount == $best['discount_amount']
                    && (int)$tier['priority'] > $best['priority'])) {
                $best = [
                    'promotion_id' => (int)$promotion['promotion_id'],
                    'discount_id' => (int)$tier['discount_id'],
                    'name' => (string)$promotion['name'],
                    'threshold' => (string)$tier['threshold'],
                    'amount' => (string)$tier['amount'],
                    'discount_amount' => round($amount, 2),
                    'priority' => (int)$tier['priority'],
                ];
            }
        }
        if ($best === null) return null;
        // 减免不超过可分摊基数
        $best['discount_amount'] = min($best['discount_amount'], round($base, 2));
        $best['discount_amount'] = number_format($best['discount_amount'], 2, '.', '');
        return $best;
    }

    /**
     * 按行分摊到分，尾差由最后一行承担
     * @param float $amount 减免金额
     * @param array $items [['cart_id'=>int,'amount'=>'170.88'], ...]
     * @return array cart_id => '15.57'
     */
    public function allocate(float $amount, array $items): array
    {
        if ($amount <= 0 || !$items) return [];
        $amountCents = (int)round($amount * 100);
        $totalCents = 0;
        foreach ($items as $item) {
            $totalCents += (int)round((float)$item['amount'] * 100);
        }
        if ($totalCents <= 0) return [];

        $result = [];
        $remaining = $amountCents;
        $count = count($items);
        $index = 0;
        foreach ($items as $item) {
            $index++;
            $baseCents = (int)round((float)$item['amount'] * 100);
            if ($index === $count) {
                $cents = $remaining;
            } else {
                $cents = (int)round($amountCents * $baseCents / $totalCents);
            }
            $cents = max(0, min($cents, $baseCents, $remaining));
            $result[(int)$item['cart_id']] = number_format($cents / 100, 2, '.', '');
            $remaining -= $cents;
            if ($remaining <= 0) break;
        }
        // 最后一行被行金额截断时，剩余尾差按顺序补给仍有额度的行
        if ($remaining > 0) {
            foreach ($items as $item) {
                $cartId = (int)$item['cart_id'];
                $baseCents = (int)round((float)$item['amount'] * 100);
                $currentCents = (int)round((float)($result[$cartId] ?? 0) * 100);
                $add = min($remaining, $baseCents - $currentCents);
                if ($add > 0) {
                    $result[$cartId] = number_format(($currentCents + $add) / 100, 2, '.', '');
                    $remaining -= $add;
                }
                if ($remaining <= 0) break;
            }
        }
        return $result;
    }

    /**
     * 写订单满减快照
     * @param array $data order_id/promotion_id/discount_id/threshold/amount/discount_amount/items/coupon_compare
     */
    public function snapshot(array $data): int
    {
        $now = date('Y-m-d H:i:s');
        return (int)Db::name(self::ORDER_TABLE)->insertGetId([
            'order_id' => (int)($data['order_id'] ?? 0),
            'promotion_id' => (int)($data['promotion_id'] ?? 0),
            'discount_id' => (int)($data['discount_id'] ?? 0),
            'threshold' => (string)($data['threshold'] ?? '0.00'),
            'amount' => (string)($data['amount'] ?? '0.00'),
            'discount_amount' => (string)($data['discount_amount'] ?? '0.00'),
            'allocation_json' => json_encode(['items' => $data['items'] ?? []], JSON_UNESCAPED_UNICODE),
            'coupon_compare' => json_encode($data['coupon_compare'] ?? [], JSON_UNESCAPED_UNICODE),
            'refund_amount' => '0.00',
            'status' => 1,
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }

    /** 订单满减快照 */
    public function findByOrder(int $orderId): ?array
    {
        if ($orderId <= 0) return null;
        $row = Db::name(self::ORDER_TABLE)->where('order_id', $orderId)->find();
        return $row ?: null;
    }

    /**
     * 后台活动列表（含档位，D-536）
     * @param array $where keyword/status
     */
    public function promotionList(array $where, int $page, int $limit): array
    {
        $build = function () use ($where) {
            $q = Db::name(self::PROMOTION_TABLE)->where('is_del', 0);
            if (!empty($where['keyword'])) {
                $q->whereLike('name', '%' . $where['keyword'] . '%');
            }
            if (isset($where['status']) && $where['status'] !== '') {
                $q->where('status', (int)$where['status']);
            }
            return $q;
        };
        $count = (int)$build()->count();
        $rows = $build()->order('priority desc, promotion_id desc')->page($page, $limit)->select()->toArray();
        $ids = array_map('intval', array_column($rows, 'promotion_id'));
        $tiers = $ids
            ? Db::name(self::DISCOUNT_TABLE)->whereIn('promotion_id', $ids)
                ->order('threshold desc, discount_id asc')->select()->toArray()
            : [];
        $group = [];
        foreach ($tiers as $tier) {
            $tier = $this->formatTier($tier);
            $group[(int)$tier['promotion_id']][] = $tier;
        }
        foreach ($rows as &$row) {
            $row['promotion_id'] = (int)$row['promotion_id'];
            $row['priority'] = (int)$row['priority'];
            $row['sort'] = (int)$row['sort'];
            $row['status'] = (int)$row['status'];
            $row['modules'] = json_decode((string)$row['modules'], true) ?: [];
            $row['countdown_config'] = json_decode((string)$row['countdown_config'], true) ?: [];
            $row['tiers'] = $group[(int)$row['promotion_id']] ?? [];
            $row['tier_count'] = count($row['tiers']);
        }
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    /** 保存活动（平台，D-536） */
    public function savePromotion(array $data): int
    {
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') throw new ValidateException('活动名称不能为空');
        $start = $this->normalizeTime($data['start_time'] ?? '');
        $end = $this->normalizeTime($data['end_time'] ?? '');
        if ($start && $end && $start >= $end) throw new ValidateException('开始时间需早于结束时间');
        $status = isset($data['status']) && $data['status'] !== '' ? ((int)$data['status'] ? 1 : 0) : 1;
        $modules = $this->normalizeJson($data['modules'] ?? [], [
            'coupon' => 1, 'seckill' => 1, 'group' => 1, 'sample' => 1,
        ]);
        $countdown = $this->normalizeJson($data['countdown_config'] ?? [], ['enabled' => 1]);
        $row = [
            'name' => mb_substr($name, 0, 64),
            'theme' => mb_substr((string)($data['theme'] ?? ''), 0, 32),
            'banner' => mb_substr((string)($data['banner'] ?? ''), 0, 255),
            'color' => mb_substr((string)($data['color'] ?? ''), 0, 16),
            'start_time' => $start,
            'end_time' => $end,
            'countdown_config' => json_encode($countdown, JSON_UNESCAPED_UNICODE),
            'product_ids' => $this->normalizeIds($data['product_ids'] ?? ''),
            'modules' => json_encode($modules, JSON_UNESCAPED_UNICODE),
            'priority' => (int)($data['priority'] ?? 0),
            'sort' => (int)($data['sort'] ?? 0),
            'status' => $status,
            'is_del' => 0,
            'update_time' => date('Y-m-d H:i:s'),
        ];
        $id = (int)($data['promotion_id'] ?? 0);
        if ($id > 0) {
            $exists = Db::name(self::PROMOTION_TABLE)->where('promotion_id', $id)->where('is_del', 0)->find();
            if (!$exists) throw new ValidateException('活动不存在');
            Db::name(self::PROMOTION_TABLE)->where('promotion_id', $id)->update($row);
            return $id;
        }
        $row['create_time'] = date('Y-m-d H:i:s');
        return (int)Db::name(self::PROMOTION_TABLE)->insertGetId($row);
    }

    /** 活动上下线（D-536） */
    public function togglePromotion(int $id, int $status): void
    {
        $row = Db::name(self::PROMOTION_TABLE)->where('promotion_id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('活动不存在');
        Db::name(self::PROMOTION_TABLE)->where('promotion_id', $id)
            ->update(['status' => $status ? 1 : 0, 'update_time' => date('Y-m-d H:i:s')]);
    }

    /** 活动档位列表（含停用/待审，D-536） */
    public function tierList(int $promotionId): array
    {
        $promotion = Db::name(self::PROMOTION_TABLE)->where('promotion_id', $promotionId)->where('is_del', 0)->find();
        if (!$promotion) throw new ValidateException('活动不存在');
        $rows = Db::name(self::DISCOUNT_TABLE)->where('promotion_id', $promotionId)
            ->order('threshold desc, discount_id asc')->select()->toArray();
        $list = [];
        foreach ($rows as $row) $list[] = $this->formatTier($row);
        return ['promotion_id' => $promotionId, 'promotion_name' => (string)$promotion['name'], 'list' => $list];
    }

    /**
     * 保存档位（D-536）
     * 单档减免 >5000：新档/改额/改门槛 → 待审；原已通过且金额门槛未变 → 保持通过
     * 单档减免 <=5000：直接通过
     */
    public function saveDiscount(array $data): int
    {
        $promotionId = (int)($data['promotion_id'] ?? 0);
        $promotion = Db::name(self::PROMOTION_TABLE)->where('promotion_id', $promotionId)->where('is_del', 0)->find();
        if (!$promotion) throw new ValidateException('活动不存在');
        $threshold = round((float)($data['threshold'] ?? 0), 2);
        $amount = round((float)($data['amount'] ?? 0), 2);
        $maxDiscount = round((float)($data['max_discount'] ?? 0), 2);
        if ($threshold <= 0) throw new ValidateException('门槛金额需大于 0');
        if ($amount <= 0) throw new ValidateException('减免金额需大于 0');
        if ($amount > $threshold) throw new ValidateException('减免金额不能大于门槛金额');
        if ($maxDiscount < 0) throw new ValidateException('减免上限不能为负数');
        $status = isset($data['status']) && $data['status'] !== '' ? ((int)$data['status'] ? 1 : 0) : 1;

        $id = (int)($data['discount_id'] ?? 0);
        $exists = null;
        if ($id > 0) {
            $exists = Db::name(self::DISCOUNT_TABLE)->where('discount_id', $id)
                ->where('promotion_id', $promotionId)->find();
            if (!$exists) throw new ValidateException('档位不存在');
        }

        $approvalStatus = 1;
        $approver = 'system';
        $approveTime = date('Y-m-d H:i:s');
        $rejectReason = '';
        if ($amount > self::APPROVAL_LINE) {
            $sameApproved = $exists
                && (int)$exists['approval_status'] === 1
                && (float)$exists['threshold'] === $threshold
                && (float)$exists['amount'] === $amount;
            if ($sameApproved) {
                $approver = (string)$exists['approver'];
                $approveTime = $exists['approve_time'];
            } else {
                $approvalStatus = 0;
                $approver = '';
                $approveTime = null;
            }
        }

        $row = [
            'promotion_id' => $promotionId,
            'threshold' => $threshold,
            'amount' => $amount,
            'max_discount' => $maxDiscount,
            'priority' => (int)($data['priority'] ?? 0),
            'approval_status' => $approvalStatus,
            'approver' => $approver,
            'approve_time' => $approveTime,
            'reject_reason' => $rejectReason,
            'status' => $status,
            'remark' => mb_substr((string)($data['remark'] ?? ''), 0, 128),
            'update_time' => date('Y-m-d H:i:s'),
        ];
        if ($exists) {
            Db::name(self::DISCOUNT_TABLE)->where('discount_id', $id)->update($row);
            return $id;
        }
        $row['create_time'] = date('Y-m-d H:i:s');
        return (int)Db::name(self::DISCOUNT_TABLE)->insertGetId($row);
    }

    /** 审批 >5000 档位（1 通过 / 2 拒绝，D-536） */
    public function reviewDiscount(int $id, int $status, string $approver, string $reason = ''): void
    {
        $row = Db::name(self::DISCOUNT_TABLE)->where('discount_id', $id)->find();
        if (!$row) throw new ValidateException('档位不存在');
        if ((float)$row['amount'] <= self::APPROVAL_LINE) throw new ValidateException('该档位未超过审批线，无需审批');
        if (!in_array($status, [1, 2], true)) throw new ValidateException('审批状态不合法');
        $reason = trim($reason);
        if ($status === 2 && $reason === '') throw new ValidateException('拒绝时必须填写原因');
        Db::name(self::DISCOUNT_TABLE)->where('discount_id', $id)->update([
            'approval_status' => $status,
            'approver' => mb_substr($approver, 0, 64),
            'approve_time' => date('Y-m-d H:i:s'),
            'reject_reason' => $status === 2 ? mb_substr($reason, 0, 255) : '',
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 档位上下线（D-536） */
    public function toggleDiscount(int $id, int $status): void
    {
        $row = Db::name(self::DISCOUNT_TABLE)->where('discount_id', $id)->find();
        if (!$row) throw new ValidateException('档位不存在');
        Db::name(self::DISCOUNT_TABLE)->where('discount_id', $id)
            ->update(['status' => $status ? 1 : 0, 'update_time' => date('Y-m-d H:i:s')]);
    }

    /** 商品满减标签（详情，D-537） */
    public function productText(float $price): string
    {
        $promotion = $this->currentPromotion();
        if (!$promotion) return '';
        $tiers = $this->approvedTiers((int)$promotion['promotion_id']);
        return $this->tierTextForPrice($tiers, $price);
    }

    /** 商品列表满减标签（D-537，一次批量取活动与档位） */
    public function decorateList(array $list): array
    {
        if (!$list) return $list;
        $promotion = $this->currentPromotion();
        $tiers = $promotion ? $this->approvedTiers((int)$promotion['promotion_id']) : [];
        foreach ($list as &$item) {
            if ((int)($item['product_type'] ?? 0) !== 0) {
                $item['promotion_text'] = '';
                continue;
            }
            $item['promotion_text'] = $this->tierTextForPrice($tiers, (float)($item['price'] ?? 0));
        }
        unset($item);
        return $list;
    }

    /** 生效档位（启用 + 金额>0 + 审批线通过） */
    private function approvedTiers(int $promotionId): array
    {
        $tiers = [];
        foreach ($this->tiers($promotionId) as $tier) {
            if ((float)$tier['amount'] <= 0) continue;
            if ((float)$tier['amount'] > self::APPROVAL_LINE && (int)$tier['approval_status'] !== 1) continue;
            $tiers[] = $tier;
        }
        return $tiers;
    }

    /** 按价格取最高命中档位文案；未命中取最低门槛档 */
    private function tierTextForPrice(array $tiers, float $price): string
    {
        if (!$tiers) return '';
        foreach ($tiers as $tier) {
            if ($price >= (float)$tier['threshold']) {
                return '满' . $this->plainMoney($tier['threshold']) . '减' . $this->plainMoney($tier['amount']);
            }
        }
        $lowest = $tiers[count($tiers) - 1];
        return '满' . $this->plainMoney($lowest['threshold']) . '减' . $this->plainMoney($lowest['amount']);
    }

    /**
     * 小程序大促会场（D-537）
     * 返回活动氛围、档位说明、四模块入口、会场商品卡（按用户档位价）
     * @param mixed $user 登录用户（数组/对象）
     */
    public function venue($user): array
    {
        $promotion = $this->currentPromotion();
        if (!$promotion) {
            return ['promotion' => null, 'tiers' => [], 'products' => [], 'entries' => []];
        }
        $tiers = [];
        foreach ($this->tiers((int)$promotion['promotion_id']) as $tier) {
            if ((float)$tier['amount'] <= 0) continue;
            if ((float)$tier['amount'] > self::APPROVAL_LINE && (int)$tier['approval_status'] !== 1) continue;
            $tiers[] = [
                'threshold' => (string)$tier['threshold'],
                'amount' => (string)$tier['amount'],
                'text' => '满' . $this->plainMoney($tier['threshold']) . '减' . $this->plainMoney($tier['amount']),
            ];
        }
        $modules = json_decode((string)$promotion['modules'], true) ?: [];
        $countdown = json_decode((string)$promotion['countdown_config'], true) ?: [];
        $allEntries = [
            'coupon' => ['key' => 'coupon', 'name' => '领券中心', 'sub' => '平台券天天领', 'url' => '/pages/meishida-cate/coupon'],
            'seckill' => ['key' => 'seckill', 'name' => '限时秒杀', 'sub' => '整点开抢', 'url' => '/pages/meishida-cate/seckill'],
            'group' => ['key' => 'group', 'name' => '同城拼车', 'sub' => '凑单更省', 'url' => '/pages/meishida-cate/group'],
            'sample' => ['key' => 'sample', 'name' => '0 元拿样', 'sub' => '先试样再进货', 'url' => '/pages/meishida-cate/sample'],
        ];
        $entries = [];
        foreach ($allEntries as $key => $entry) {
            if (!isset($modules[$key]) || (int)$modules[$key] === 1) $entries[] = $entry;
        }

        $ids = array_values(array_filter(array_map('intval', explode(',', (string)$promotion['product_ids']))));
        $ids = array_slice(array_unique($ids), 0, 20);
        $products = [];
        if ($ids) {
            $rows = Db::name('store_product')->whereIn('product_id', $ids)
                ->where('is_show', 1)->where('is_del', 0)->where('status', 1)
                ->field('product_id,store_name,image,price,ot_price,unit_name,product_type')
                ->select()->toArray();
            $map = array_column($rows, null, 'product_id');
            $ordered = [];
            foreach ($ids as $pid) {
                if (!isset($map[$pid])) continue;
                if ((int)$map[$pid]['product_type'] !== 0) continue;
                $ordered[] = $map[$pid];
            }
            app()->make(\app\common\repositories\store\product\ProductTierPriceRepository::class)
                ->applyListPrices($ordered, $user);
            foreach ($ordered as $row) {
                $price = (float)$row['price'];
                $promotionText = '';
                foreach ($tiers as $tier) {
                    if ($price >= (float)$tier['threshold']) {
                        $promotionText = $tier['text'];
                        break;
                    }
                }
                if ($promotionText === '' && $tiers) {
                    $promotionText = $tiers[count($tiers) - 1]['text'];
                }
                $products[] = [
                    'product_id' => (int)$row['product_id'],
                    'store_name' => (string)$row['store_name'],
                    'image' => (string)$row['image'],
                    'price' => (string)$row['price'],
                    'ot_price' => (string)$row['ot_price'],
                    'unit_name' => (string)($row['unit_name'] ?: '件'),
                    'price_visible' => (int)($row['price_visible'] ?? 0),
                    'promotion_text' => $promotionText,
                ];
            }
        }

        return [
            'promotion' => [
                'promotion_id' => (int)$promotion['promotion_id'],
                'name' => (string)$promotion['name'],
                'theme' => (string)$promotion['theme'],
                'banner' => (string)$promotion['banner'],
                'color' => (string)($promotion['color'] ?: '#E4393C'),
                'start_time' => $promotion['start_time'],
                'end_time' => $promotion['end_time'],
                'countdown' => [
                    'enabled' => (int)(($countdown ?? [])['enabled'] ?? 1),
                    'start_time' => $promotion['start_time'],
                    'end_time' => $promotion['end_time'],
                    'server_time' => date('Y-m-d H:i:s'),
                ],
                'modules' => $modules,
            ],
            'tiers' => $tiers,
            'products' => $products,
            'entries' => $entries,
        ];
    }

    /** 金额去尾零：10.00 → 10；10.50 → 10.5 */
    private function plainMoney($value): string
    {
        $s = rtrim(rtrim(number_format((float)$value, 2, '.', ''), '0'), '.');
        return $s === '' ? '0' : $s;
    }

    /** 档位输出统一类型 + 审批线标记 */
    private function formatTier(array $tier): array
    {
        $tier['discount_id'] = (int)$tier['discount_id'];
        $tier['promotion_id'] = (int)$tier['promotion_id'];
        $tier['threshold'] = (string)$tier['threshold'];
        $tier['amount'] = (string)$tier['amount'];
        $tier['max_discount'] = (string)$tier['max_discount'];
        $tier['priority'] = (int)$tier['priority'];
        $tier['approval_status'] = (int)$tier['approval_status'];
        $tier['status'] = (int)$tier['status'];
        $tier['over_line'] = (float)$tier['amount'] > self::APPROVAL_LINE;
        return $tier;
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

    /** JSON 配置规范化：字符串尝试解析，数组直用，缺省补默认项 */
    private function normalizeJson($value, array $default): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value)) $value = [];
        return array_merge($default, $value);
    }

    /** 商品池 ID 规范化：逗号串/数组 → 去重正整数逗号串 */
    private function normalizeIds($value): string
    {
        $ids = is_array($value) ? $value : explode(',', (string)$value);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
        return implode(',', $ids);
    }

    /**
     * 退款按快照分摊回补（旁路记录，不改变退款金额）
     * @param int $orderId 订单ID
     * @param array $products [['product_id'=>int,'refund_num'=>int], ...]
     */
    public function recordRefund(int $orderId, array $products): array
    {
        $row = $this->findByOrder($orderId);
        if (!$row) return ['ok' => false, 'msg' => 'no promotion snapshot'];

        $allocation = json_decode((string)$row['allocation_json'], true) ?: [];
        $items = $allocation['items'] ?? [];
        $remaining = [];
        foreach ($items as $item) {
            $productId = (int)$item['product_id'];
            $remaining[$productId][] = [
                'num' => (int)$item['num'],
                'discount' => (string)$item['discount'],
            ];
        }

        $refund = '0.00';
        foreach ($products as $product) {
            $productId = (int)($product['product_id'] ?? 0);
            $num = (int)($product['refund_num'] ?? 0);
            if ($productId <= 0 || $num <= 0 || empty($remaining[$productId])) continue;
            foreach ($remaining[$productId] as &$item) {
                if ($num <= 0 || $item['num'] <= 0) continue;
                $take = min($num, $item['num']);
                $unit = bcdiv($item['discount'], (string)$item['num'], 6);
                $refund = bcadd($refund, bcmul($unit, (string)$take, 2), 2);
                $item['num'] -= $take;
                $num -= $take;
            }
            unset($item);
        }

        $max = bcsub((string)$row['discount_amount'], (string)$row['refund_amount'], 2);
        if (bccomp($refund, '0', 2) <= 0 || bccomp($max, '0', 2) <= 0) {
            return ['ok' => true, 'refund_amount' => (string)$row['refund_amount'], 'status' => (int)$row['status']];
        }
        if (bccomp($refund, $max, 2) > 0) $refund = $max;
        $newRefund = bcadd((string)$row['refund_amount'], $refund, 2);
        $status = bccomp($newRefund, (string)$row['discount_amount'], 2) >= 0 ? 2 : 1;
        Db::name(self::ORDER_TABLE)->where('id', (int)$row['id'])->update([
            'refund_amount' => $newRefund,
            'status' => $status,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['ok' => true, 'refund_amount' => $newRefund, 'status' => $status];
    }
}
