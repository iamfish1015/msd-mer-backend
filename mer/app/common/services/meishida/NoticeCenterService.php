<?php
// +----------------------------------------------------------------------
// | 每食达二开：站内消息 + 订阅消息统一入口（D-585）
// | 规则：站内消息必写；订阅消息失败只记日志，不影响主流程
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\NoticeRepository;
use think\facade\Db;

class NoticeCenterService
{
    /** 客服回复：站内 + 订阅 */
    public function kefuReply(int $uid, int $merId, string $serviceName, string $reply, string $feedback = '您有一条新的客服回复'): void
    {
        $this->push($uid, 'kefu', '客服回复提醒', $reply, '/pages/meishida-cate/kefu?mer_id=' . $merId, $merId);
        $this->dispatch('kefu_reply', $uid, (string)$merId, [
            'kefu' => [
                'type' => '客服消息',
                'time' => date('Y-m-d H:i'),
                'service' => $serviceName,
                'feedback' => $feedback,
                'reply' => $reply,
            ],
        ]);
    }

    /** 订单支付成功：一个订单组只发一条订阅，站内按订单逐条 */
    public function orderPaidGroup($groupOrder): void
    {
        try {
            $orders = Db::name('store_order')->where('group_order_id', (int)$groupOrder['group_order_id'])
                ->field('order_id,uid,mer_id,order_sn,pay_price,pay_time,user_address')->select()->toArray();
            if (!$orders) return;
            foreach ($orders as $o) {
                // 1.0.269：order_pay 换新模板后槽位为 商品名称/订单编号/订单金额/支付时间/收货地址，
                // 这里补齐商品名称与收货地址（旧链 order_pay 与 v2 order.paid 共用同一上下文）。
                $productName = $this->orderProductName((int)$o['order_id']);
                $address = trim((string)($o['user_address'] ?? ''));
                // P0 通知 1.0.267：事件 order.paid（开关=1 时由统一派发写站内信；=0 时走下方旧逻辑不变）
                $v2 = false;
                try {
                    $v2 = \app\common\services\meishida\NoticeDispatchService::fire('order.paid', [
                        'order_id' => (int)$o['order_id'],
                        'order_sn' => (string)$o['order_sn'],
                        'amount' => number_format((float)$o['pay_price'], 2, '.', ''),
                        'pay_time' => (string)($o['pay_time'] ?: date('Y-m-d H:i:s')),
                        'product_name' => $productName,
                        'address' => $address,
                        'uid' => (int)$o['uid'],
                        'mer_id' => (int)$o['mer_id'],
                        'order_mer_id' => (int)$o['mer_id'],
                    ]);
                } catch (\Throwable $e) {
                }
                if ($v2) continue;
                $this->push(
                    (int)$o['uid'],
                    'order_pay',
                    '订单支付成功',
                    '订单 ' . $o['order_sn'] . ' 已支付 ¥' . number_format((float)$o['pay_price'], 2, '.', ''),
                    '/pages/meishida-order/order-detail?order_id=' . (int)$o['order_id'],
                    (int)$o['mer_id']
                );
            }
            $first = $orders[0];
            $firstProductName = $this->orderProductName((int)$first['order_id']);
            $this->dispatch('order_pay', (int)$first['uid'], (string)$first['order_id'], [
                'order' => [
                    'order_sn' => (string)$first['order_sn'],
                    'pay_price' => number_format((float)$first['pay_price'], 2, '.', ''),
                    'pay_time' => (string)($first['pay_time'] ?: date('Y-m-d H:i')),
                    'remark' => '感谢您的订购，我们会尽快安排发货',
                    'product_name' => $firstProductName,
                    'address' => trim((string)($first['user_address'] ?? '')),
                ],
            ]);
        } catch (\Throwable $e) {
            // 通知失败不影响支付
        }
    }

    /** 订单首个商品名称（order_pay 新模板「商品名称」槽位；取不到返回空串，由适配器兜底） */
    private function orderProductName(int $orderId): string
    {
        if ($orderId <= 0) return '';
        try {
            $row = Db::name('store_order_product')->where('order_id', $orderId)->field('cart_info')->find();
            if (!$row || empty($row['cart_info'])) return '';
            $cart = json_decode((string)$row['cart_info'], true);
            return is_array($cart) ? trim((string)($cart['product']['store_name'] ?? '')) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** 审核结果：站内 + 订阅 */
    public function auditResult(int $uid, string $object, string $result, string $content, string $remark = '', string $link = '/pages/meishida-merchant/apply-status', string $notifyKey = 'merchant_audit'): void
    {
        $text = $content . '：' . $result . ($remark !== '' ? '，' . $remark : '');
        $this->push($uid, 'audit', '审核结果通知', $text, $link);
        $this->dispatch($notifyKey, $uid, (string)$uid, [
            'audit' => [
                'remark' => $remark !== '' ? $remark : '资料审核完成',
                'result' => $result,
                'object' => $object,
                'time' => date('Y-m-d H:i'),
                'content' => $content,
            ],
        ]);
    }

    /** 平台公告：写入所有用户消息中心（后台公告管理页发布后调用） */
    public function publishAll(string $title, string $content, string $type = 'system', string $link = ''): int
    {
        $title = trim(strip_tags($title));
        $content = trim(strip_tags(html_entity_decode($content, ENT_QUOTES, 'UTF-8')));
        if ($title === '') return 0;
        if ($content === '') $content = $title;
        $content = mb_substr($content, 0, 500);
        try {
            $uids = Db::name('user')->column('uid');
            if (!$uids) return 0;
            $now = date('Y-m-d H:i:s');
            $count = 0;
            foreach (array_chunk($uids, 500) as $chunk) {
                $rows = [];
                foreach ($chunk as $uid) {
                    $rows[] = [
                        'uid' => (int)$uid,
                        'mer_id' => 0,
                        'type' => mb_substr($type, 0, 32),
                        'title' => mb_substr($title, 0, 100),
                        'content' => $content,
                        'link' => mb_substr($link, 0, 255),
                        'is_read' => 0,
                        'create_time' => $now,
                    ];
                }
                Db::name('meishida_notice')->insertAll($rows);
                $count += count($rows);
            }
            return $count;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 仅站内消息（发货/售后等已有订阅链路的场景） */
    public function push(int $uid, string $type, string $title, string $content, string $link = '', int $merId = 0): void
    {
        try {
            app()->make(NoticeRepository::class)->add($uid, $type, $title, $content, $link, $merId);
        } catch (\Throwable $e) {
            // 站内消息失败不影响主流程
        }
    }

    /** 订阅消息：复用 D-472 配置表与发送器 */
    private function dispatch(string $key, int $uid, string $bizId, array $ctx): void
    {
        try {
            app()->make(SubscribeNotifyService::class)->dispatch($key, $uid, $bizId, $ctx);
        } catch (\Throwable $e) {
            // 订阅失败不影响站内消息
        }
    }
}
