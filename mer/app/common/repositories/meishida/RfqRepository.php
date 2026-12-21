<?php
// +----------------------------------------------------------------------
// | 每食达二开：RFQ 采购需求仓库（D-393 规划 / D-395 接口刀）
// | 设计取舍：旁路表直接 think\facade\Db 操作，不建 Dao/Model 层——
// |   4 张旁路表无 CRMEB 软删/缓存/事件框架需求，反过度设计。
// | 状态机（eb_meishida_rfq.status）：
// |   0草稿 1待审核 2采购中 3报价中 4已选商 5已转订单 6已关闭 7已驳回
// |   一期 create 直接落 2（采购中）；J1 审核后台上线后引入 1。
// | 报价状态（eb_meishida_rfq_quote.status）：1有效 2已选中 3已失效 4已撤回
// | 红线：不涉及 cost（报价金额商家自填）；user_id 不对外下发。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\exception\ValidateException;

class RfqRepository
{
    const RFQ = 'meishida_rfq';
    const QUOTE = 'meishida_rfq_quote';
    const STAFF = 'meishida_merchant_staff';

    /** 公开大厅可见状态 */
    const HALL_STATUS = [2, 3];

    /** P1-4 急采标列（DDL 未执行时自动降级：不写该列、不筛该维、不排序） */
    private function hasUrgentColumn(): bool
    {
        static $has = null;
        if ($has !== null) return $has;
        try {
            $fields = Db::name(self::RFQ)->getTableFields();
            $has = in_array('urgent', array_map('strval', $fields), true);
        } catch (\Throwable $e) {
            $has = false;
        }
        return $has;
    }

    /** 发布需求（登录买家） */
    public function create(int $uid, array $data): int
    {
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 40) throw new ValidateException('品名必填且不超过 40 字');
        $qty = (float)($data['qty'] ?? 0);
        if ($qty <= 0) throw new ValidateException('采购量必须大于 0');
        $unit = (string)($data['unit'] ?? '');
        if (!in_array($unit, ['箱', '件', '斤', 'kg', '吨'], true)) throw new ValidateException('单位不支持');
        $cateId = (int)($data['cate_id'] ?? 0);
        $marketBreedId = (int)($data['market_breed_id'] ?? 0);
        $marketVarietyId = (int)($data['market_variety_id'] ?? 0);
        $marketCategoryId = (int)($data['market_category_id'] ?? 0);
        [$marketCategoryId, $marketVarietyId, $marketBreedId, $marketPath] =
            app()->make(\app\common\repositories\meishida\MarketCategoryRepository::class)
                ->resolve($marketBreedId, $marketVarietyId, $marketCategoryId);
        if ($marketBreedId <= 0 && $cateId <= 0) throw new ValidateException('请选择品种');
        $cycle = (int)($data['cycle'] ?? 0);
        if (!$cycle) $cycle = 1;
        if (!in_array($cycle, [1, 2], true)) throw new ValidateException('采购周期不合法');
        $qv = (int)($data['quote_visibility'] ?? 0);
        if (!$qv) $qv = 1;
        if (!in_array($qv, [1, 2], true)) throw new ValidateException('报价可见性不合法');
        $address = trim((string)($data['address'] ?? ''));
        if ($address === '' && (int)($data['region_id'] ?? 0) <= 0) throw new ValidateException('请填写收货地');
        $invoiceType = (int)($data['invoice_type'] ?? 0);
        if (!in_array($invoiceType, [0, 1, 2], true)) throw new ValidateException('发票要求不合法');
        $min = (isset($data['expect_price_min']) && $data['expect_price_min'] !== '') ? (float)$data['expect_price_min'] : null;
        $max = (isset($data['expect_price_max']) && $data['expect_price_max'] !== '') ? (float)$data['expect_price_max'] : null;
        if ($min !== null && $max !== null && $min > $max) throw new ValidateException('价格预期区间不合法');

        $now = time();
        $row = [
            'user_id' => $uid,
            'title' => $title,
            'cate_id' => $cateId,
            'market_category_id' => $marketCategoryId,
            'market_variety_id' => $marketVarietyId,
            'market_breed_id' => $marketBreedId,
            'market_path' => $marketPath,
            'spec_desc' => trim((string)($data['spec_desc'] ?? '')),
            'qty' => $qty,
            'unit' => $unit,
            'cycle' => $cycle,
            'expect_date' => !empty($data['expect_date']) ? (string)$data['expect_date'] : null,
            'region_id' => (int)($data['region_id'] ?? 0),
            'address' => $address,
            'origin' => trim((string)($data['origin'] ?? '')),
            'expect_price_min' => $min,
            'expect_price_max' => $max,
            'cert_require' => trim((string)($data['cert_require'] ?? '')),
            'invoice_type' => $invoiceType,
            'sample_flag' => (int)!empty($data['sample_flag']),
            'cold_chain' => trim((string)($data['cold_chain'] ?? '')),
            'remark' => trim((string)($data['remark'] ?? '')),
            'is_anonymous' => (int)!empty($data['is_anonymous']),
            'deadline' => !empty($data['deadline']) ? (string)$data['deadline'] : date('Y-m-d', $now + 15 * 86400),
            'quote_visibility' => $qv,
            'status' => 2,
            'create_time' => $now,
            'update_time' => $now,
        ];
        // P1-4 急采标：DDL 就位才写列（未执行 DDL 时静默忽略，不破坏发布主流程）
        if ($this->hasUrgentColumn()) {
            $row['urgent'] = (int)!empty($data['urgent']);
        }
        return (int)Db::name(self::RFQ)->insertGetId($row);
    }

    /** 采购大厅列表（脱敏：匿名单不显示地址；不下发 user_id） */
    public function hall(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::RFQ)->alias('r')
            ->whereIn('r.status', self::HALL_STATUS)->where('r.is_del', 0);
        if (!empty($where['cate_id'])) $q->where('r.cate_id', (int)$where['cate_id']);
        if (!empty($where['market_breed_id'])) {
            $q->where('r.market_breed_id', (int)$where['market_breed_id']);
        } elseif (!empty($where['market_variety_id'])) {
            $q->where('r.market_variety_id', (int)$where['market_variety_id']);
        } elseif (!empty($where['market_category_id'])) {
            $q->where('r.market_category_id', (int)$where['market_category_id']);
        }
        if (!empty($where['keyword'])) {
            $kw = trim((string)$where['keyword']);
            // L-22 同义词：命中类目同义词时，扩展为对应类目/品类/品种
            $catIds = (new MarketCategoryRepository())->matchIdsByKeyword($kw);
            $q->where(function ($w) use ($kw, $catIds) {
                $w->whereLike('r.title', '%' . $kw . '%');
                if ($catIds) {
                    $w->whereOr(function ($sub) use ($catIds) {
                        $sub->whereIn('r.market_category_id', $catIds)
                            ->whereOr('r.market_variety_id', 'in', $catIds)
                            ->whereOr('r.market_breed_id', 'in', $catIds);
                    });
                }
            });
        }
        if (!empty($where['cycle'])) $q->where('r.cycle', (int)$where['cycle']);
        // P1-4 急采标：可筛急采 + 急采优先展示（DDL 未执行时自动降级）
        $hasUrgent = $this->hasUrgentColumn();
        if ($hasUrgent && !empty($where['urgent'])) $q->where('r.urgent', 1);
        $count = $q->count();
        $field = 'r.rfq_id,r.title,r.cate_id,r.market_category_id,r.market_variety_id,r.market_breed_id,r.market_path,r.spec_desc,r.qty,r.unit,r.cycle,r.expect_date,r.address,r.origin,r.invoice_type,r.sample_flag,r.is_anonymous,r.cold_chain,r.quote_count,r.deadline,r.create_time,r.status'
            . ($hasUrgent ? ',r.urgent' : '');
        $list = $q->order($hasUrgent ? 'r.urgent DESC, r.create_time DESC' : 'r.create_time DESC')
            ->page($page, $limit)->field($field)->select()->toArray();
        foreach ($list as &$row) {
            if ((int)$row['is_anonymous']) $row['address'] = '';
            $row['urgent'] = (int)($row['urgent'] ?? 0);
            $row['urgent_text'] = $row['urgent'] === 1 ? '急采' : '';
        }
        return compact('count', 'list');
    }

    /** 需求详情（本人全量；非本人按匿名/可见性脱敏） */
    public function detail(int $id, int $uid): array
    {
        $rfq = Db::name(self::RFQ)->where('rfq_id', $id)->where('is_del', 0)->find();
        if (!$rfq) throw new ValidateException('需求单不存在');
        $rfq['urgent'] = (int)($rfq['urgent'] ?? 0);
        $rfq['urgent_text'] = $rfq['urgent'] === 1 ? '急采' : '';
        $isOwner = (int)$rfq['user_id'] === $uid;
        if (!$isOwner) {
            if ((int)$rfq['is_anonymous']) $rfq['address'] = '';
            if ((int)$rfq['quote_visibility'] !== 2) {
                unset($rfq['expect_price_min'], $rfq['expect_price_max']);
            }
        }
        unset($rfq['user_id'], $rfq['is_del']);
        $rfq['is_owner'] = $isOwner;
        return $rfq;
    }

    /** 撤销关闭（本人 + 采购中/报价中） */
    public function close(int $id, int $uid): void
    {
        $rfq = Db::name(self::RFQ)->where('rfq_id', $id)->where('is_del', 0)->find();
        if (!$rfq) throw new ValidateException('需求单不存在');
        if ((int)$rfq['user_id'] !== $uid) throw new ValidateException('无权操作');
        if (!in_array((int)$rfq['status'], [2, 3], true)) throw new ValidateException('当前状态不可关闭');
        Db::name(self::RFQ)->where('rfq_id', $id)->update(['status' => 6, 'update_time' => time()]);
    }

    /** 商家报价（商家员工绑定 + 需求可报价 + 防自报 + 防重复有效报价） */
    public function quote(int $uid, int $merId, array $data): int
    {
        $rfqId = (int)($data['rfq_id'] ?? 0);
        if ($rfqId <= 0) throw new ValidateException('缺少需求单');
        $unitPrice = (float)($data['unit_price'] ?? 0);
        if ($unitPrice <= 0) throw new ValidateException('单价必须大于 0');
        $supplyQty = (float)($data['supply_qty'] ?? 0);
        if ($supplyQty <= 0) throw new ValidateException('可供量必须大于 0');
        $deliveryDays = (int)($data['delivery_days'] ?? 0);
        if ($deliveryDays < 0) throw new ValidateException('交货天数不合法');
        $payType = (int)($data['pay_type'] ?? 0);
        if (!$payType) $payType = 1;
        if (!in_array($payType, [1, 2], true)) throw new ValidateException('付款方式不合法');
        $invoiceType = (int)($data['invoice_type'] ?? 0);
        if (!in_array($invoiceType, [0, 1, 2], true)) throw new ValidateException('发票类型不合法');

        $quoteId = 0;
        $notify = null;
        Db::transaction(function () use (&$quoteId, &$notify, $rfqId, $uid, $merId, $unitPrice, $supplyQty, $deliveryDays, $payType, $invoiceType, $data) {
            $rfq = Db::name(self::RFQ)->where('rfq_id', $rfqId)->lock(true)->find();
            if (!$rfq || !in_array((int)$rfq['status'], [2, 3], true)) throw new ValidateException('需求单当前不可报价');
            if ((int)$rfq['user_id'] === $uid) throw new ValidateException('不能给自己的需求报价');
            // L-23 报价黑名单：生效期内拒绝报价
            $blocked = Db::name('meishida_quote_blacklist')->where('mer_id', $merId)->where('status', 1)->find();
            if ($blocked) {
                $reason = trim((string)$blocked['reason']);
                throw new ValidateException('报价资格已暂停' . ($reason !== '' ? '：' . $reason : '，请联系平台'));
            }
            $exists = Db::name(self::QUOTE)->where('rfq_id', $rfqId)->where('mer_id', $merId)->where('status', 1)->find();
            if ($exists) throw new ValidateException('您已有有效报价，请撤回后重报');
            $now = time();
            $quoteId = (int)Db::name(self::QUOTE)->insertGetId([
                'rfq_id' => $rfqId, 'mer_id' => $merId, 'user_id' => $uid,
                'unit_price' => $unitPrice, 'moq' => (float)($data['moq'] ?? 0),
                'supply_qty' => $supplyQty, 'freight' => (float)($data['freight'] ?? 0),
                'delivery_days' => $deliveryDays, 'pay_type' => $payType,
                'invoice_type' => $invoiceType,
                'valid_until' => !empty($data['valid_until']) ? (string)$data['valid_until'] : date('Y-m-d', time() + 7 * 86400),
                'remark' => trim((string)($data['remark'] ?? '')),
                'status' => 1, 'create_time' => $now, 'update_time' => $now,
            ]);
            Db::name(self::RFQ)->where('rfq_id', $rfqId)
                ->inc('quote_count')->update(['status' => 3, 'update_time' => $now]);
            // D-472：通知需求发布者（事务提交后发送）
            $notify = [
                'uid' => (int)$rfq['user_id'],
                'ctx' => ['rfq' => [
                    'title' => (string)$rfq['title'],
                    'rfq_sn' => 'RFQ' . str_pad((string)$rfqId, 6, '0', STR_PAD_LEFT),
                ], 'quote' => [
                    'price' => number_format($unitPrice, 2, '.', ''),
                ]],
            ];
        });
        if ($notify) {
            app()->make(\app\common\services\meishida\SubscribeNotifyService::class)
                ->rfqQuote($notify['uid'], $rfqId, $notify['ctx']);
            // D-479：报价后 IM 通知需求发布者（异常内吞）
            app()->make(\app\common\services\meishida\ImMessageService::class)->text(
                $merId,
                (int)$notify['uid'],
                '您的采购需求《' . $notify['ctx']['rfq']['title'] . '》收到新报价 ¥'
                . $notify['ctx']['quote']['price'] . '，请查看。'
            );
            // P0 通知 1.0.267：新报价 → rfq.new_quote（站内信给需求发布者；旧订阅/IM 保留）
            try {
                $rfqRow = Db::name(self::RFQ)->where('rfq_id', $rfqId)->field('title,user_id')->find() ?: [];
                $merName = (string)Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
                \app\common\services\meishida\NoticeDispatchService::fire('rfq.new_quote', [
                    'rfq_id' => $rfqId,
                    'rfq_title' => (string)($rfqRow['title'] ?? ($notify['ctx']['rfq']['title'] ?? '')),
                    'quote_id' => $quoteId,
                    'quote_amount' => number_format($unitPrice, 2, '.', ''),
                    'mer_name' => $merName,
                    'quote_time' => date('Y-m-d H:i:s'),
                    'uid' => (int)($rfqRow['user_id'] ?? $notify['uid']),
                    'actor_uid' => $uid,
                ]);
            } catch (\Throwable $e) {
                \think\facade\Log::warning('notify v2 rfq quote fail rfq=' . $rfqId . ': ' . $e->getMessage());
            }
        }
        return $quoteId;
    }

    /** 比价列表（仅需求发布者；带商家名，按单价升序） */
    public function quotes(int $id, int $uid): array
    {
        $rfq = Db::name(self::RFQ)->where('rfq_id', $id)->where('is_del', 0)->find();
        if (!$rfq) throw new ValidateException('需求单不存在');
        if ((int)$rfq['user_id'] !== $uid) throw new ValidateException('无权查看');
        $list = Db::name(self::QUOTE)->alias('q')
            ->join('merchant m', 'm.mer_id = q.mer_id')
            ->where('q.rfq_id', $id)->whereIn('q.status', [1, 2, 3])
            ->field('q.quote_id,q.mer_id,m.mer_name,q.unit_price,q.moq,q.supply_qty,q.freight,q.delivery_days,q.pay_type,q.invoice_type,q.valid_until,q.remark,q.status,q.create_time')
            ->order('q.unit_price ASC')->select()->toArray();
        return ['rfq_status' => (int)$rfq['status'], 'selected_quote_id' => (int)$rfq['selected_quote_id'], 'list' => $list];
    }

    /** 选商（本人 + 有效报价；事务迁移，其余报价全部失效） */
    public function choose(int $id, int $uid, int $quoteId): void
    {
        Db::transaction(function () use ($id, $uid, $quoteId) {
            $rfq = Db::name(self::RFQ)->where('rfq_id', $id)->where('is_del', 0)->lock(true)->find();
            if (!$rfq) throw new ValidateException('需求单不存在');
            if ((int)$rfq['user_id'] !== $uid) throw new ValidateException('无权操作');
            if (!in_array((int)$rfq['status'], [2, 3], true)) throw new ValidateException('当前状态不可选商');
            $quote = Db::name(self::QUOTE)->where('quote_id', $quoteId)->where('rfq_id', $id)->where('status', 1)->find();
            if (!$quote) throw new ValidateException('报价无效或已失效');
            $now = time();
            Db::name(self::RFQ)->where('rfq_id', $id)
                ->update(['status' => 4, 'selected_quote_id' => $quoteId, 'update_time' => $now]);
            Db::name(self::QUOTE)->where('quote_id', $quoteId)->update(['status' => 2, 'update_time' => $now]);
            Db::name(self::QUOTE)->where('rfq_id', $id)->where('status', 1)->update(['status' => 3, 'update_time' => $now]);
        });
        // P0 通知 1.0.267：选商 → rfq.quote_selected（收件人=被选中报价的商户管理员）
        try {
            $rfqRow = Db::name(self::RFQ)->where('rfq_id', $id)->field('title,user_id')->find() ?: [];
            $quoteRow = Db::name(self::QUOTE)->where('quote_id', $quoteId)->field('quote_id,mer_id,unit_price')->find() ?: [];
            if ($quoteRow) {
                \app\common\services\meishida\NoticeDispatchService::fire('rfq.quote_selected', [
                    'rfq_id' => $id,
                    'rfq_title' => (string)($rfqRow['title'] ?? ''),
                    'quote_id' => $quoteId,
                    'quote_amount' => number_format((float)($quoteRow['unit_price'] ?? 0), 2, '.', ''),
                    'mer_id' => (int)($quoteRow['mer_id'] ?? 0),
                    'uid' => (int)($rfqRow['user_id'] ?? 0),
                    'actor_uid' => $uid,
                ]);
            }
        } catch (\Throwable $e) {
            \think\facade\Log::warning('notify v2 rfq choose fail rfq=' . $id . ': ' . $e->getMessage());
        }
    }

    /** 我的需求（全部状态） */
    public function mine(int $uid, int $page, int $limit): array
    {
        $q = Db::name(self::RFQ)->where('user_id', $uid)->where('is_del', 0);
        $count = $q->count();
        $list = $q->order('create_time DESC')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) unset($row['user_id'], $row['is_del']);
        return compact('count', 'list');
    }

    /**
     * 商家绑定查询（eb_meishida_merchant_staff，D-395 新建）
     *
     * scope-batch2（2026-12-20）：原实现 `value('mer_id')`（无 order by，取物理首行），
     * 一账号多店时（uid18）商家报价（**写**）会落到别家店，属「按 uid 猜店」。
     * 现统一委托 MerchantProductRepository::resolveMerchantScope()（fail-closed）：
     *   显式 mer_id > 唯一绑定 > 唯一店主店 > 否则 400 MERCHANT_AMBIGUOUS。
     * 契约保持：无绑定仍返回 0（调用方回「仅认证商家可报价」）；真歧义原样抛出 400。
     */
    public function merchantIdOf(int $uid): int
    {
        try {
            return app()->make(MerchantProductRepository::class)->resolveMerchantScope($uid);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            return 0;
        }
    }
}
