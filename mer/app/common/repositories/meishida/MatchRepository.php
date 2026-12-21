<?php
// +----------------------------------------------------------------------
// | 每食达 P5-3：采购撮合匹配（硬筛选 + 加权评分）
// | 独立链路：匹配/成交仅登记，不写 store_order，不进商户分润/配送/结算
// | 状态：1推荐 2已联系 3已成交 4已忽略 5已失效
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MatchRepository
{
    const MATCH = 'meishida_match';
    const RFQ = 'meishida_rfq';
    const SUPPLY = 'meishida_market_supply';
    const SUPPLIER = 'meishida_market_supplier';
    const QUOTE = 'meishida_rfq_quote';
    const STAFF = 'meishida_merchant_staff';

    const STATUS_TEXT = [1 => '推荐中', 2 => '已联系', 3 => '已成交', 4 => '已忽略', 5 => '已失效'];

    /** 生成/刷新某需求的匹配（仅需求本人；uid=0 供系统任务） */
    public function generate(int $rfqId, int $uid = 0): array
    {
        $rfq = Db::name(self::RFQ)->where('rfq_id', $rfqId)->where('is_del', 0)->find();
        if (!$rfq) throw new ValidateException('需求单不存在');
        if ($uid > 0 && (int)$rfq['user_id'] !== $uid) throw new ValidateException('无权操作');
        if (!in_array((int)$rfq['status'], [2, 3, 4], true)) throw new ValidateException('当前需求状态不可撮合');

        $q = Db::name(self::SUPPLY)->alias('s')
            ->join('meishida_market_supplier p', 'p.supplier_id = s.supplier_id')
            ->where('s.status', 1)->where('s.is_del', 0)
            ->where(function ($w) {
                $w->whereNull('s.valid_until')->whereOr('s.valid_until', '>=', date('Y-m-d'));
            });
        if ((int)$rfq['market_category_id'] > 0) {
            $q->where('s.category_id', (int)$rfq['market_category_id']);
        }
        $supplies = $q->field('s.*,p.company,p.score as supplier_score')->select()->toArray();

        $now = time();
        $validSupplyIds = [];
        $stat = ['total' => 0, 'strong' => 0, 'medium' => 0, 'weak' => 0, 'pushed' => 0];
        $newPushed = [];
        foreach ($supplies as $supply) {
            $scored = $this->scorePair($rfq, $supply);
            if ($scored === null || $scored['score'] < 40) continue;
            $validSupplyIds[] = (int)$supply['supply_id'];
            $exists = Db::name(self::MATCH)->where('rfq_id', $rfqId)->where('supply_id', (int)$supply['supply_id'])->find();
            $isNewPush = $scored['pushed'] && (!$exists || (int)$exists['pushed'] === 0);
            if ($isNewPush) {
                $newPushed[] = [
                    'uid' => (int)$supply['uid'],
                    'title' => (string)$supply['title'],
                    'score' => (int)$scored['score'],
                ];
            }
            $row = [
                'score' => $scored['score'], 'level' => $scored['level'],
                'pushed' => $scored['pushed'], 'reasons_json' => json_encode($scored['reasons'], JSON_UNESCAPED_UNICODE),
                'update_time' => $now,
            ];
            if ($exists) {
                if (!in_array((int)$exists['status'], [3, 4], true)) {
                    Db::name(self::MATCH)->where('match_id', (int)$exists['match_id'])->update($row);
                } else {
                    Db::name(self::MATCH)->where('match_id', (int)$exists['match_id'])
                        ->update(['score' => $row['score'], 'level' => $row['level'], 'pushed' => $row['pushed'],
                            'reasons_json' => $row['reasons_json'], 'update_time' => $now]);
                }
            } else {
                Db::name(self::MATCH)->insert(array_merge($row, [
                    'rfq_id' => $rfqId, 'supply_id' => (int)$supply['supply_id'],
                    'buyer_uid' => (int)$rfq['user_id'], 'supplier_uid' => (int)$supply['uid'],
                    'status' => 1, 'push_time' => $scored['pushed'] ? $now : 0,
                    'action_time' => 0, 'create_time' => $now, 'is_del' => 0,
                ]));
            }
            $stat['total']++;
            $stat['strong'] += $scored['level'] === 1 ? 1 : 0;
            $stat['medium'] += $scored['level'] === 2 ? 1 : 0;
            $stat['weak'] += $scored['level'] === 3 ? 1 : 0;
            $stat['pushed'] += $scored['pushed'];
        }
        // 失效：已有推荐但本次不再命中
        $old = Db::name(self::MATCH)->where('rfq_id', $rfqId)->where('status', 1)->column('supply_id');
        foreach ($old as $sid) {
            if (!in_array((int)$sid, $validSupplyIds, true)) {
                Db::name(self::MATCH)->where('rfq_id', $rfqId)->where('supply_id', (int)$sid)
                    ->update(['status' => 5, 'update_time' => $now]);
            }
        }
        if ($newPushed) $this->pushNewMatches($rfq, $newPushed);
        return $stat;
    }

    /** L-20 匹配推送：站内信 + 订阅消息（失败不影响匹配生成） */
    private function pushNewMatches(array $rfq, array $rows): void
    {
        try {
            $rfqId = (int)$rfq['rfq_id'];
            $buyerUid = (int)$rfq['user_id'];
            $rfqSn = 'RFQ' . str_pad((string)$rfqId, 6, '0', STR_PAD_LEFT);
            $count = count($rows);
            $notice = new NoticeRepository();
            $notice->add($buyerUid, 'match', '新增 ' . $count . ' 家匹配供应商',
                '需求「' . $rfq['title'] . '」新增 ' . $count . ' 家匹配供应商，可进入撮合中心查看',
                '/pages/meishida-publish/rfq-detail?id=' . $rfqId);
            $service = app()->make(\app\common\services\meishida\SubscribeNotifyService::class);
            $service->matchPush($buyerUid, $rfqId, [
                'rfq' => ['title' => (string)$rfq['title'], 'rfq_sn' => $rfqSn],
                'match' => ['count' => $count],
            ]);
            $sent = [];
            foreach ($rows as $row) {
                $uid = (int)$row['uid'];
                if ($uid <= 0 || in_array($uid, $sent, true)) continue;
                $sent[] = $uid;
                $notice->add($uid, 'match', '供应有新匹配需求',
                    '您的供应「' . $row['title'] . '」匹配到采购需求：' . $rfq['title'],
                    '/pages/meishida-publish/match-center');
                $service->matchPush($uid, $rfqId, [
                    'rfq' => ['title' => (string)$rfq['title'], 'rfq_sn' => $rfqSn],
                    'match' => ['count' => 1],
                ]);
            }
        } catch (\Throwable $e) {
            \think\facade\Log::error('L-20 match push failed: ' . $e->getMessage());
        }
    }

    /** 评分：硬筛选不通过返回 null */
    public function scorePair(array $rfq, array $supply): ?array
    {
        $qty = (float)$rfq['qty'];
        if ($qty <= 0) return null;
        if ((float)$supply['supply_qty'] < $qty) return null;
        if ((float)$supply['moq'] > $qty) return null;

        $price = $this->effectivePrice($supply, $qty);
        $min = $rfq['expect_price_min'] !== null && $rfq['expect_price_min'] !== '' ? (float)$rfq['expect_price_min'] : null;
        $max = $rfq['expect_price_max'] !== null && $rfq['expect_price_max'] !== '' ? (float)$rfq['expect_price_max'] : null;
        if ($min !== null && $max !== null && ($price < $min || $price > $max)) return null;

        $rfqCold = trim((string)($rfq['cold_chain'] ?? ''));
        $supCold = trim((string)($supply['cold_chain'] ?? ''));
        if ($rfqCold !== '' && $supCold !== '' && $rfqCold !== $supCold) return null;

        $rfqInv = (int)($rfq['invoice_type'] ?? 0);
        $supInv = (int)($supply['invoice_type'] ?? 0);
        if ($rfqInv === 2 && $supInv < 2) return null;
        if ($rfqInv === 1 && $supInv < 1) return null;

        $certReq = trim((string)($rfq['cert_require'] ?? ''));
        $supCert = json_decode((string)($supply['cert_json'] ?? '[]'), true);
        if ($certReq !== '' && (!is_array($supCert) || !$supCert)) return null;

        // 品种/品类/类目
        $reasons = [];
        if ((int)$rfq['market_breed_id'] > 0 && (int)$rfq['market_breed_id'] === (int)$supply['breed_id']) {
            $base = 40;
            $reasons[] = '品种一致';
        } elseif ((int)$rfq['market_variety_id'] > 0 && (int)$rfq['market_variety_id'] === (int)$supply['variety_id']) {
            $base = 25;
            $reasons[] = '品类一致';
        } else {
            $base = 10;
            $reasons[] = '类目一致';
        }

        // 产地
        $rfqOrigin = trim((string)($rfq['origin'] ?? ''));
        $supOrigin = trim((string)($supply['origin'] ?? ''));
        if ($rfqOrigin === '' || $supOrigin === '') {
            $originScore = 8;
        } elseif (mb_strpos($supOrigin, $rfqOrigin) !== false || mb_strpos($rfqOrigin, $supOrigin) !== false) {
            $originScore = 15;
            $reasons[] = '产地匹配';
        } else {
            $originScore = 0;
        }

        // 价格
        if ($min !== null && $max !== null) {
            $priceScore = 15;
            $reasons[] = '价格在区间';
        } else {
            $priceScore = 8;
        }

        // 交货
        $deliveryScore = 5;
        if (!empty($rfq['expect_date'])) {
            $days = (int)ceil((strtotime((string)$rfq['expect_date']) - strtotime(date('Y-m-d'))) / 86400);
            if ($days >= 0 && (int)$supply['delivery_days'] <= $days) {
                $deliveryScore = 10;
                $reasons[] = '交货满足';
            } else {
                $deliveryScore = 0;
            }
        }

        // 发票 + 资质
        $invoiceFull = $rfqInv === 0 || $supInv >= $rfqInv;
        $certFull = $certReq === '' || (is_array($supCert) && count($supCert) > 0);
        if ($invoiceFull && $certFull) {
            $certScore = 10;
            $reasons[] = '发票资质满足';
        } elseif ($invoiceFull || $certFull) {
            $certScore = 5;
        } else {
            $certScore = 0;
        }

        // 冷链
        $coldScore = $rfqCold === '' ? 5 : ($supCold === $rfqCold ? 5 : 0);
        if ($rfqCold !== '' && $supCold === $rfqCold) $reasons[] = '冷链一致';

        $raw = $base + $originScore + $priceScore + $deliveryScore + $certScore + $coldScore;
        $score = min(100, (int)round($raw * 100 / 95));
        $level = $score >= 80 ? 1 : ($score >= 60 ? 2 : 3);
        return ['score' => $score, 'level' => $level, 'pushed' => $score >= 60 ? 1 : 0, 'reasons' => $reasons, 'price' => $price];
    }

    /** 有效价：阶梯价（按需求量）优先，否则基础价 */
    public function effectivePrice(array $supply, float $qty): float
    {
        $tiers = json_decode((string)($supply['price_tiers_json'] ?? ''), true);
        if (is_array($tiers) && $tiers) {
            $price = MarketSupplyRepository::tierPrice($tiers, $qty);
            if ($price !== null) return (float)$price;
        }
        return (float)$supply['base_price'];
    }

    /** 某需求的匹配（仅需求本人） */
    public function rfqMatches(int $rfqId, int $uid): array
    {
        $rfq = Db::name(self::RFQ)->where('rfq_id', $rfqId)->where('is_del', 0)->find();
        if (!$rfq) throw new ValidateException('需求单不存在');
        if ((int)$rfq['user_id'] !== $uid) throw new ValidateException('无权查看');
        $rows = Db::name(self::MATCH)->alias('m')
            ->join('meishida_market_supply s', 's.supply_id = m.supply_id')
            ->join('meishida_market_supplier p', 'p.supplier_id = s.supplier_id')
            ->where('m.rfq_id', $rfqId)->where('m.is_del', 0)
            ->field('m.*,s.title,s.market_path,s.spec,s.supply_qty,s.unit,s.moq,s.base_price,s.price_tiers_json,s.origin,s.ship_from,s.cold_chain,s.delivery_days,s.invoice_type,s.sample_flag,s.valid_until,p.company,p.score as supplier_score')
            ->order('m.score desc,m.match_id asc')->select()->toArray();
        $qty = (float)$rfq['qty'];
        foreach ($rows as &$row) {
            $row = $this->format($row);
            $row['effective_price'] = number_format($this->effectivePrice($row, $qty), 2, '.', '');
        }
        unset($row);
        return ['rfq' => ['rfq_id' => (int)$rfq['rfq_id'], 'title' => $rfq['title'], 'qty' => $rfq['qty'],
            'unit' => $rfq['unit'], 'market_path' => $rfq['market_path'], 'status' => (int)$rfq['status']], 'list' => $rows];
    }

    /** 撮合中心：买家匹配 + 供应商匹配 */
    public function mine(int $uid): array
    {
        $buyer = Db::name(self::MATCH)->alias('m')
            ->join(self::RFQ . ' r', 'r.rfq_id = m.rfq_id')
            ->join('meishida_market_supply s', 's.supply_id = m.supply_id')
            ->join('meishida_market_supplier p', 'p.supplier_id = s.supplier_id')
            ->where('r.user_id', $uid)->where('r.is_del', 0)->where('m.is_del', 0)
            ->field('m.*,r.title as rfq_title,r.qty as rfq_qty,r.unit as rfq_unit,r.market_path as rfq_path,s.title as supply_title,s.origin,s.cold_chain,s.delivery_days,p.company,s.base_price,s.price_tiers_json,s.moq,s.unit as supply_unit')
            ->order('m.score desc,m.match_id desc')->limit(100)->select()->toArray();

        $supplier = Db::name(self::MATCH)->alias('m')
            ->join('meishida_market_supply s', 's.supply_id = m.supply_id')
            ->join(self::RFQ . ' r', 'r.rfq_id = m.rfq_id')
            ->where('s.uid', $uid)->where('s.is_del', 0)->where('m.is_del', 0)->where('r.is_del', 0)
            ->field('m.*,r.title as rfq_title,r.qty as rfq_qty,r.unit as rfq_unit,r.market_path as rfq_path,r.address as rfq_address,r.is_anonymous,s.title as supply_title,s.base_price,s.price_tiers_json,s.moq,s.unit as supply_unit')
            ->order('m.score desc,m.match_id desc')->limit(100)->select()->toArray();

        foreach ($buyer as &$row) {
            $row = $this->format($row);
            $row['effective_price'] = number_format($this->effectivePrice($row, (float)$row['rfq_qty']), 2, '.', '');
            unset($row['price_tiers_json']);
        }
        unset($row);
        foreach ($supplier as &$row) {
            if ((int)$row['is_anonymous'] === 1) $row['rfq_address'] = '';
            $row = $this->format($row);
            $row['effective_price'] = number_format($this->effectivePrice($row, (float)$row['rfq_qty']), 2, '.', '');
            unset($row['price_tiers_json']);
        }
        unset($row);
        return ['buyer' => $buyer, 'supplier' => $supplier];
    }

    /** 我的报价（本人或所属商户的报价） */
    public function myQuotes(int $uid, int $page, int $limit): array
    {
        $merIds = Db::name(self::STAFF)->where('uid', $uid)->where('is_del', 0)->column('mer_id');
        $q = Db::name(self::QUOTE)->alias('q')
            ->join(self::RFQ . ' r', 'r.rfq_id = q.rfq_id')
            ->where('r.is_del', 0)
            ->where(function ($w) use ($uid, $merIds) {
                $w->where('q.user_id', $uid);
                if ($merIds) $w->whereOr('q.mer_id', 'in', $merIds);
            });
        $count = (int)(clone $q)->count();
        $list = $q->order('q.quote_id desc')->page($page, $limit)
            ->field('q.quote_id,q.rfq_id,q.mer_id,q.unit_price,q.moq,q.supply_qty,q.freight,q.delivery_days,q.pay_type,q.invoice_type,q.valid_until,q.status,q.create_time,r.title as rfq_title,r.market_path,r.qty as rfq_qty,r.unit as rfq_unit,r.status as rfq_status,r.deadline')
            ->select()->toArray();
        $quoteStatus = [1 => '有效', 2 => '已选中', 3 => '已失效', 4 => '已撤回'];
        $rfqStatus = [2 => '采购中', 3 => '报价中', 4 => '已选商', 5 => '已转订单', 6 => '已关闭', 7 => '已驳回'];
        foreach ($list as &$row) {
            $row['quote_status_text'] = $quoteStatus[(int)$row['status']] ?? '未知';
            $row['rfq_status_text'] = $rfqStatus[(int)$row['rfq_status']] ?? '未知';
            $row['unit_price'] = number_format((float)$row['unit_price'], 2, '.', '');
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    /** 撮合中心计数 */
    public function center(int $uid): array
    {
        $myRfq = (int)Db::name(self::RFQ)->where('user_id', $uid)->where('is_del', 0)->whereIn('status', [2, 3, 4, 5])->count();
        $merIds = Db::name(self::STAFF)->where('uid', $uid)->where('is_del', 0)->column('mer_id');
        $quoteQuery = Db::name(self::QUOTE)->where(function ($w) use ($uid, $merIds) {
            $w->where('user_id', $uid);
            if ($merIds) $w->whereOr('mer_id', 'in', $merIds);
        });
        $myQuote = (int)$quoteQuery->count();
        $buyerMatch = (int)Db::name(self::MATCH)->alias('m')->join(self::RFQ . ' r', 'r.rfq_id = m.rfq_id')
            ->where('r.user_id', $uid)->where('r.is_del', 0)->where('m.is_del', 0)
            ->whereIn('m.status', [1, 2, 3])->count();
        $supplierMatch = (int)Db::name(self::MATCH)->alias('m')->join('meishida_market_supply s', 's.supply_id = m.supply_id')
            ->where('s.uid', $uid)->where('s.is_del', 0)->where('m.is_del', 0)
            ->whereIn('m.status', [1, 2, 3])->count();
        $deal = (int)Db::name(self::MATCH)->alias('m')
            ->join(self::RFQ . ' r', 'r.rfq_id = m.rfq_id')
            ->join('meishida_market_supply s', 's.supply_id = m.supply_id')
            ->where(function ($w) use ($uid) {
                $w->where('r.user_id', $uid)->whereOr('s.uid', $uid);
            })->where('m.status', 3)->where('m.is_del', 0)->count();
        return ['my_rfq' => $myRfq, 'my_quote' => $myQuote, 'buyer_match' => $buyerMatch, 'supplier_match' => $supplierMatch, 'deal' => $deal];
    }

    /** 更新匹配状态（买卖双方均可；2已联系 3已成交 4已忽略） */
    public function updateStatus(int $matchId, int $uid, int $status): array
    {
        if (!in_array($status, [2, 3, 4], true)) throw new ValidateException('状态不合法');
        $row = Db::name(self::MATCH)->where('match_id', $matchId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('匹配记录不存在');
        if ((int)$row['buyer_uid'] !== $uid && (int)$row['supplier_uid'] !== $uid) throw new ValidateException('无权操作');
        if ((int)$row['status'] === 5) throw new ValidateException('匹配已失效');
        Db::name(self::MATCH)->where('match_id', $matchId)->update([
            'status' => $status, 'action_time' => time(), 'update_time' => time(),
        ]);
        $updated = Db::name(self::MATCH)->where('match_id', $matchId)->find();
        return $this->format($updated);
    }

    private function format(array $row): array
    {
        $row['level_text'] = [1 => '强匹配', 2 => '推荐', 3 => '弱匹配'][(int)$row['level']] ?? '';
        $row['status_text'] = self::STATUS_TEXT[(int)$row['status']] ?? '';
        $reasons = json_decode((string)($row['reasons_json'] ?? '[]'), true);
        $row['reasons'] = is_array($reasons) ? array_values($reasons) : [];
        return $row;
    }
}
