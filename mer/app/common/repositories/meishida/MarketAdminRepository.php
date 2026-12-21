<?php
// +----------------------------------------------------------------------
// | 每食达 P5-4：采购大厅平台管理（采购审核 / 报价监控 / 撮合看板）
// | 独立链路：不改商城订单/分润/配送
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MarketAdminRepository
{
    const RFQ = 'meishida_rfq';
    const QUOTE = 'meishida_rfq_quote';
    const SUPPLY = 'meishida_market_supply';
    const MATCH = 'meishida_match';

    const RFQ_STATUS = [0 => '草稿', 1 => '待审核', 2 => '采购中', 3 => '报价中', 4 => '已选商', 5 => '已转订单', 6 => '已关闭', 7 => '已驳回'];

    /** 采购需求列表（平台） */
    public function rfqList(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::RFQ)->where('is_del', 0);
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $q->where('status', (int)$where['status']);
        }
        if (!empty($where['keyword'])) $q->whereLike('title', '%' . trim($where['keyword']) . '%');
        if (!empty($where['market_category_id'])) $q->where('market_category_id', (int)$where['market_category_id']);
        $count = (int)(clone $q)->count();
        $list = $q->order('rfq_id desc')->page($page, $limit)
            ->field('rfq_id,user_id,title,market_path,spec_desc,qty,unit,cycle,address,origin,expect_price_min,expect_price_max,cert_require,invoice_type,sample_flag,is_anonymous,deadline,quote_count,status,create_time')
            ->select()->toArray();
        foreach ($list as &$row) {
            $row['status_text'] = self::RFQ_STATUS[(int)$row['status']] ?? '未知';
            $row['address'] = (int)$row['is_anonymous'] === 1 ? '' : $row['address'];
            unset($row['user_id']);
        }
        unset($row);
        return compact('count', 'list');
    }

    /** 采购需求详情（平台） */
    public function rfqDetail(int $rfqId): array
    {
        $row = Db::name(self::RFQ)->where('rfq_id', $rfqId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('需求单不存在');
        $row['status_text'] = self::RFQ_STATUS[(int)$row['status']] ?? '未知';
        unset($row['is_del']);
        return $row;
    }

    /** 采购审核：仅待审核可通过/驳回 */
    public function rfqAudit(int $rfqId, int $status, string $remark, int $operatorId): array
    {
        if (!in_array($status, [2, 7], true)) throw new ValidateException('审核状态不合法');
        $row = Db::name(self::RFQ)->where('rfq_id', $rfqId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('需求单不存在');
        if ((int)$row['status'] !== 1) throw new ValidateException('仅待审核需求可审核');
        if ($status === 7 && trim($remark) === '') throw new ValidateException('驳回请填写原因');
        Db::name(self::RFQ)->where('rfq_id', $rfqId)->update([
            'status' => $status, 'update_time' => time(),
            'remark' => trim((string)$row['remark'] . ($remark !== '' ? ' [审核]' . trim($remark) : '')),
        ]);
        return $this->rfqDetail($rfqId);
    }

    /** 报价监控：异常低价/高价 + 同需求同商户重复报价 */
    public function quoteList(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::QUOTE)->alias('q')
            ->join(self::RFQ . ' r', 'r.rfq_id = q.rfq_id')
            ->where('r.is_del', 0);
        if (!empty($where['rfq_id'])) $q->where('q.rfq_id', (int)$where['rfq_id']);
        if (!empty($where['keyword'])) $q->whereLike('r.title', '%' . trim($where['keyword']) . '%');
        if (!empty($where['mer_id'])) $q->where('q.mer_id', (int)$where['mer_id']);
        $rows = $q->order('q.quote_id desc')->limit(500)
            ->field('q.quote_id,q.rfq_id,q.mer_id,q.user_id,q.unit_price,q.moq,q.supply_qty,q.freight,q.delivery_days,q.invoice_type,q.valid_until,q.status,q.create_time,r.title,r.qty as rfq_qty,r.unit as rfq_unit,r.expect_price_min,r.expect_price_max,r.market_path')
            ->select()->toArray();

        $pairCount = [];
        $active = Db::name(self::QUOTE)->whereIn('status', [1, 2])->field('rfq_id,mer_id')->select()->toArray();
        foreach ($active as $a) {
            $key = (int)$a['rfq_id'] . '-' . (int)$a['mer_id'];
            $pairCount[$key] = ($pairCount[$key] ?? 0) + 1;
        }
        $abnormalTotal = 0;
        foreach ($rows as &$row) {
            $reasons = [];
            $min = $row['expect_price_min'] !== null ? (float)$row['expect_price_min'] : 0;
            $max = $row['expect_price_max'] !== null ? (float)$row['expect_price_max'] : 0;
            $price = (float)$row['unit_price'];
            if ($min > 0 && $price < $min * 0.8) $reasons[] = '低于区间20%';
            if ($max > 0 && $price > $max * 1.2) $reasons[] = '高于区间20%';
            $key = (int)$row['rfq_id'] . '-' . (int)$row['mer_id'];
            if (($pairCount[$key] ?? 0) > 1 && (int)$row['status'] === 1) $reasons[] = '同商户重复报价';
            $row['abnormal'] = $reasons ? 1 : 0;
            $row['abnormal_text'] = implode(' / ', $reasons);
            $row['status_text'] = [1 => '有效', 2 => '已选中', 3 => '已失效', 4 => '已撤回'][(int)$row['status']] ?? '未知';
            $abnormalTotal += $reasons ? 1 : 0;
        }
        unset($row);
        if (!empty($where['abnormal'])) {
            $rows = array_values(array_filter($rows, function ($r) { return (int)$r['abnormal'] === 1; }));
        }
        $count = count($rows);
        $list = array_slice($rows, max(0, ($page - 1) * $limit), $limit);
        return ['count' => $count, 'abnormal_total' => $abnormalTotal, 'list' => $list];
    }

    // ---------------- L-18 撮合订单台账（合同/定金/履约，平台登记） ----------------

    const ORDER = 'meishida_rfq_order';
    const ORDER_LOG = 'meishida_rfq_order_log';

    /** 撮合订单列表 */
    public function orderList(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::ORDER)->where('is_del', 0);
        if (!empty($where['keyword'])) {
            $kw = trim((string)$where['keyword']);
            $q->where(function ($sub) use ($kw) {
                $sub->whereLike('title', '%' . $kw . '%')->whereOr('contract_no', 'like', '%' . $kw . '%');
            });
        }
        foreach (['perform_status', 'pay_status', 'contract_status'] as $f) {
            if (isset($where[$f]) && $where[$f] !== '' && $where[$f] !== null) $q->where($f, (int)$where[$f]);
        }
        $count = (int)(clone $q)->count();
        $rows = $q->order('id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$r) $r = $this->formatOrder($r);
        unset($r);
        return ['count' => $count, 'list' => $rows];
    }

    /** 撮合订单详情 + 合同/履约日志 */
    public function orderDetail(int $orderId): array
    {
        $row = Db::name(self::ORDER)->where('id', $orderId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('订单不存在');
        $row = $this->formatOrder($row);
        $logs = Db::name(self::ORDER_LOG)->where('order_id', $orderId)->order('log_id desc')->limit(100)->select()->toArray();
        foreach ($logs as &$l) {
            $l['create_time_text'] = $l['create_time'] ? date('Y-m-d H:i', (int)$l['create_time']) : '';
            $l['operator_role_text'] = ['buyer' => '买家', 'supplier' => '供应商', 'platform' => '平台'][$l['operator_role']] ?? $l['operator_role'];
        }
        unset($l);
        $row['logs'] = $logs;
        // 方案 A 线下收款确认记录（金额/凭证/时间/操作人）
        $receipt = Db::name('meishida_rfq_order_receipt')->where('order_id', $orderId)->find();
        if ($receipt) {
            $receipt['amount'] = number_format((float)$receipt['amount'], 2, '.', '');
            $receipt['pay_method_text'] = RfqOrderRepository::PAY_METHODS[(string)$receipt['pay_method']] ?? '';
            $receipt['status_text'] = [0 => '待确认', 1 => '已确认', 2 => '已驳回'][(int)$receipt['status']] ?? '';
            $receipt['confirm_role_text'] = ['supplier' => '卖家', 'platform' => '平台'][(string)$receipt['confirm_role']] ?? '';
            $receipt['paid_time_text'] = (int)$receipt['paid_time'] > 0 ? date('Y-m-d H:i', (int)$receipt['paid_time']) : '';
            $receipt['confirm_time_text'] = (int)$receipt['confirm_time'] > 0 ? date('Y-m-d H:i', (int)$receipt['confirm_time']) : '';
            $receipt['apply_time_text'] = (int)$receipt['apply_time'] > 0 ? date('Y-m-d H:i', (int)$receipt['apply_time']) : '';
        }
        $row['receipt'] = $receipt ?: null;
        return $row;
    }

    /** 平台代登记合同/定金/付款 */
    public function orderContract(int $orderId, array $data, int $adminId): array
    {
        $repo = new RfqOrderRepository();
        return $repo->contract($adminId, $orderId, $data, true);
    }

    /** 平台代推进履约状态 */
    public function orderPerform(int $orderId, int $performStatus, string $remark, int $adminId): array
    {
        $repo = new RfqOrderRepository();
        return $repo->perform($adminId, $orderId, $performStatus, $remark, true);
    }

    /** 平台确认线下收款（方案 A：货款线下/对公，平台只收服务费） */
    public function orderPayConfirm(int $orderId, array $data, int $adminId): array
    {
        $repo = new RfqOrderRepository();
        return $repo->confirmReceipt($adminId, $orderId, $data, true);
    }

    private function formatOrder(array $r): array
    {
        $status = (int)$r['status'];
        $payStatus = (int)($r['pay_status'] ?? 0);
        $performStatus = (int)($r['perform_status'] ?? 0);
        if ($status === RfqOrderRepository::ST_WAIT_PAY) {
            $statusText = $payStatus === RfqOrderRepository::PAY_PENDING_CONFIRM ? '待确认收款' : '待付款';
        } elseif ($status === RfqOrderRepository::ST_PERFORMING && $performStatus === 0) {
            $statusText = $payStatus === RfqOrderRepository::PAY_PAID ? '已收款·待发货' : '履约中';
        } else {
            $statusText = [
                RfqOrderRepository::ST_WAIT_CONFIRM => '待买家确认',
                RfqOrderRepository::ST_WAIT_PAY => '待付款',
                RfqOrderRepository::ST_CLOSED => '已关闭',
                RfqOrderRepository::ST_PERFORMING => '履约中',
                RfqOrderRepository::ST_DONE => '已完成',
            ][$status] ?? '未知';
        }
        $r['status_text'] = $statusText;
        $r['contract_status_text'] = [0 => '未登记', 1 => '已登记', 2 => '双方确认'][(int)($r['contract_status'] ?? 0)] ?? '未知';
        $r['deposit_status_text'] = [0 => '未收', 1 => '已收', 2 => '已退'][(int)($r['deposit_status'] ?? 0)] ?? '未知';
        $r['pay_method_text'] = RfqOrderRepository::PAY_METHODS[(string)($r['pay_method'] ?? '')] ?? '';
        $r['pay_status_text'] = [0 => '未付', 1 => '已付定金', 2 => '已付清', 3 => '待确认收款'][$payStatus] ?? '未知';
        $r['perform_status_text'] = [0 => '待履约', 1 => '备货中', 2 => '已发货', 3 => '已收货', 4 => '已完成', 5 => '异常'][(int)($r['perform_status'] ?? 0)] ?? '未知';
        $r['create_time_text'] = $r['create_time'] ? date('Y-m-d H:i', (int)$r['create_time']) : '';
        $r['contract_time_text'] = !empty($r['contract_time']) ? date('Y-m-d H:i', (int)$r['contract_time']) : '';
        $r['amount'] = number_format((float)$r['amount'], 2, '.', '');
        $r['deposit_amount'] = number_format((float)($r['deposit_amount'] ?? 0), 2, '.', '');
        return $r;
    }

    // ---------------- L-23 报价风控：黑名单 / 标记 / 作废 ----------------

    const QUOTE_BLACKLIST = 'meishida_quote_blacklist';

    public function quoteBlacklist(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::QUOTE_BLACKLIST);
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $q->where('status', (int)$where['status']);
        }
        if (!empty($where['keyword'])) $q->whereLike('reason', '%' . trim((string)$where['keyword']) . '%');
        $count = (int)(clone $q)->count();
        $rows = $q->order('id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$r) {
            $r['mer_name'] = (string)Db::name('merchant')->where('mer_id', (int)$r['mer_id'])->value('mer_name');
            $r['status_text'] = (int)$r['status'] === 1 ? '生效' : '已解除';
            $r['create_time_text'] = $r['create_time'] ? date('Y-m-d H:i', (int)$r['create_time']) : '';
        }
        unset($r);
        return ['count' => $count, 'list' => $rows];
    }

    public function quoteBlacklistSave(array $data, int $adminId): array
    {
        $merId = (int)($data['mer_id'] ?? 0);
        if ($merId <= 0) throw new ValidateException('缺少商户ID');
        $status = (int)($data['status'] ?? 1);
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态不合法');
        $reason = mb_substr(trim((string)($data['reason'] ?? '')), 0, 255);
        $now = time();
        $exists = Db::name(self::QUOTE_BLACKLIST)->where('mer_id', $merId)->find();
        if ($exists) {
            Db::name(self::QUOTE_BLACKLIST)->where('id', (int)$exists['id'])->update([
                'reason' => $reason, 'status' => $status, 'operator_uid' => $adminId, 'update_time' => $now,
            ]);
            $id = (int)$exists['id'];
        } else {
            $id = (int)Db::name(self::QUOTE_BLACKLIST)->insertGetId([
                'mer_id' => $merId, 'uid' => 0, 'reason' => $reason, 'status' => $status,
                'operator_uid' => $adminId, 'create_time' => $now, 'update_time' => $now,
            ]);
        }
        return ['id' => $id, 'mer_id' => $merId, 'status' => $status, 'reason' => $reason];
    }

    /** 报价标记/作废（risk_flag：0正常 1已标记 2已作废） */
    public function quoteRisk(array $data, int $adminId): array
    {
        $quoteId = (int)($data['quote_id'] ?? 0);
        $flag = (int)($data['risk_flag'] ?? 0);
        if ($quoteId <= 0) throw new ValidateException('缺少报价ID');
        if (!in_array($flag, [0, 1, 2], true)) throw new ValidateException('风控标记不合法');
        $quote = Db::name(self::QUOTE)->where('quote_id', $quoteId)->find();
        if (!$quote) throw new ValidateException('报价不存在');
        $remark = mb_substr(trim((string)($data['risk_remark'] ?? '')), 0, 255);
        $update = ['risk_flag' => $flag, 'risk_remark' => $remark, 'update_time' => time()];
        if ($flag === 2) $update['status'] = 3; // 作废后不可再被选中
        Db::name(self::QUOTE)->where('quote_id', $quoteId)->update($update);
        return ['quote_id' => $quoteId, 'risk_flag' => $flag, 'status' => $update['status'] ?? (int)$quote['status'], 'risk_remark' => $remark];
    }

    /** 撮合看板 */
    public function board(): array
    {
        $rfqTotal = (int)Db::name(self::RFQ)->where('is_del', 0)->count();
        $rfqOpen = (int)Db::name(self::RFQ)->where('is_del', 0)->whereIn('status', [2, 3])->count();
        $rfqPending = (int)Db::name(self::RFQ)->where('is_del', 0)->where('status', 1)->count();
        $supplyTotal = (int)Db::name(self::SUPPLY)->where('is_del', 0)->where('status', 1)->count();
        $supplyPending = (int)Db::name(self::SUPPLY)->where('is_del', 0)->where('status', 0)->count();
        $quoteTotal = (int)Db::name(self::QUOTE)->count();
        $matchTotal = (int)Db::name(self::MATCH)->where('is_del', 0)->where('status', '<>', 5)->count();
        $dealTotal = (int)Db::name(self::MATCH)->where('is_del', 0)->where('status', 3)->count();
        $conversion = $matchTotal > 0 ? round($dealTotal / $matchTotal * 100, 2) : 0;

        $category = Db::name(self::MATCH)->alias('m')
            ->join(self::RFQ . ' r', 'r.rfq_id = m.rfq_id')
            ->where('m.is_del', 0)->where('m.status', '<>', 5)
            ->group('r.market_path')
            ->field('r.market_path as name,COUNT(*) as c')
            ->order('c desc')->limit(10)->select()->toArray();
        $level = Db::name(self::MATCH)->where('is_del', 0)->where('status', '<>', 5)
            ->group('level')->field('level,COUNT(*) as c')->select()->toArray();
        $top = Db::name(self::MATCH)->alias('m')
            ->join(self::RFQ . ' r', 'r.rfq_id = m.rfq_id')
            ->where('m.is_del', 0)->where('m.status', '<>', 5)
            ->group('m.rfq_id')
            ->field('m.rfq_id,r.title,COUNT(*) as c')
            ->order('c desc')->limit(5)->select()->toArray();
        $levelText = [1 => '强匹配', 2 => '推荐', 3 => '弱匹配'];
        foreach ($level as &$l) $l['level_text'] = $levelText[(int)$l['level']] ?? '';
        unset($l);

        return [
            'rfq_total' => $rfqTotal, 'rfq_open' => $rfqOpen, 'rfq_pending' => $rfqPending,
            'supply_total' => $supplyTotal, 'supply_pending' => $supplyPending,
            'quote_total' => $quoteTotal, 'match_total' => $matchTotal, 'deal_total' => $dealTotal,
            'conversion' => $conversion,
            'category' => $category, 'level' => $level, 'top' => $top,
        ];
    }
}
