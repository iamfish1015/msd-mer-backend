<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家客户 CRM（D-477 / 阶段 5 · E3+E4 后端）
// | 数据源：eb_user_visit（type=product，商品浏览）+ eb_store_order（成交）。
// | 分层（试行）：
// |   老客户   = 与本店有已支付订单（paid=1, is_del=0）
// |   意向客户 = 无订单，且近 30 天浏览 ≥2 次 或 近 90 天浏览 ≥3 次
// |   访客     = 其余近 90 天浏览过本店商品的买家
// | 隐私（试行）：只下发昵称/头像/客户类型/行为统计；不下发手机号、
// |   真实姓名、收货地址；排除本店员工自己的浏览与 uid=0。
// | 跟进记录落 eb_meishida_customer_note（D-477）。
// | 红线：不涉及价格/成本；订单金额仅为商家自己店铺的成交额。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MerchantCustomerRepository
{
    const NOTE = 'meishida_customer_note';
    const VISIT = 'user_visit';
    const PRODUCT = 'store_product';
    const ORDER = 'store_order';
    const STAFF = 'meishida_merchant_staff';

    /** 行为统计窗口（天） */
    const WINDOW_DAYS = 90;
    /** 意向判定：近 30 天浏览次数 */
    const INTENT_30D = 2;
    /** 意向判定：近 90 天浏览次数 */
    const INTENT_90D = 3;

    const TAGS = [
        'visitor' => '访客',
        'intent' => '意向客户',
        'old' => '老客户',
    ];

    const CUSTOMER_TYPES = [
        'wholesale' => '二批',
        'chain' => '餐饮连锁',
        'restaurant' => '餐饮门店',
        'canteen' => '学校食堂/政府食堂',
    ];

    /** 汇总：各分层数量 */
    public function summary(int $merId): array
    {
        $all = $this->aggregate($merId);
        $counts = ['visitor' => 0, 'intent' => 0, 'old' => 0];
        foreach ($all as $row) $counts[$row['tag']]++;
        return [
            'total' => count($all),
            'visitor' => $counts['visitor'],
            'intent' => $counts['intent'],
            'old' => $counts['old'],
        ];
    }

    /** 客户列表：type=all|visitor|intent|old；按最近浏览倒序 */
    public function lst(int $merId, array $params): array
    {
        $type = (string)($params['type'] ?? 'all');
        if (!in_array($type, ['all', 'visitor', 'intent', 'old'], true)) $type = 'all';
        $page = (int)($params['page'] ?? 0);
        if ($page < 1) $page = 1;
        $limit = (int)($params['limit'] ?? 0);
        if ($limit < 1) $limit = 20;
        if ($limit > 50) $limit = 50;

        $all = $this->aggregate($merId);
        $summary = ['visitor' => 0, 'intent' => 0, 'old' => 0];
        foreach ($all as $row) $summary[$row['tag']]++;

        $filtered = $type === 'all' ? $all : array_values(array_filter($all, function ($row) use ($type) {
            return $row['tag'] === $type;
        }));
        $total = count($filtered);
        $slice = array_slice($filtered, ($page - 1) * $limit, $limit);
        foreach ($slice as &$row) {
            $row['last_product_name'] = $this->lastProductName($merId, (int)$row['uid']);
        }
        unset($row);

        return [
            'type' => $type,
            'page' => $page,
            'limit' => $limit,
            'count' => $total,
            'summary' => ['total' => count($all)] + $summary,
            'list' => $slice,
        ];
    }

    /** 客户详情：基础画像 + 行为统计 + 最近轨迹 + 本店成交 + 跟进记录 */
    public function detail(int $merId, int $uid): array
    {
        if ($uid <= 0) throw new ValidateException('客户不存在');
        $since90 = date('Y-m-d H:i:s', time() - self::WINDOW_DAYS * 86400);
        $since30 = date('Y-m-d H:i:s', time() - 30 * 86400);

        $stats = $this->visitStats($merId, $uid, $since90, $since30);
        $order = $this->orderStats($merId, $uid);
        if ($stats['visit_count'] <= 0 && $order['order_count'] <= 0) {
            throw new ValidateException('客户不存在或与本品牌无往来');
        }

        $user = Db::name('user')->where('uid', $uid)->field('uid,nickname,avatar,customer_type')->find() ?: [];
        $tag = $this->tagOf($stats, $order);

        $products = Db::name(self::VISIT)->alias('v')
            ->join(self::PRODUCT . ' p', 'p.product_id = v.type_id')
            ->where('v.uid', $uid)->where('v.type', 'product')
            ->where('p.mer_id', $merId)->where('p.is_del', 0)
            ->where('v.create_time', '>=', $since90)
            ->group('v.type_id')
            ->field('v.type_id product_id, p.store_name, p.image, COUNT(*) visits, MAX(v.create_time) last_time')
            ->order('last_time DESC')
            ->limit(20)
            ->select()->toArray();

        $visits = Db::name(self::VISIT)->alias('v')
            ->join(self::PRODUCT . ' p', 'p.product_id = v.type_id')
            ->where('v.uid', $uid)->where('v.type', 'product')
            ->where('p.mer_id', $merId)->where('p.is_del', 0)
            ->where('v.create_time', '>=', $since90)
            ->order('v.user_visit_id DESC')
            ->limit(30)
            ->field('v.type_id product_id, p.store_name, v.create_time')
            ->select()->toArray();

        return [
            'uid' => $uid,
            'nickname' => (string)($user['nickname'] ?? ''),
            'avatar' => (string)($user['avatar'] ?? ''),
            'customer_type' => (string)($user['customer_type'] ?? ''),
            'customer_type_text' => self::CUSTOMER_TYPES[(string)($user['customer_type'] ?? '')] ?? '未定档',
            'tag' => $tag,
            'tag_text' => self::TAGS[$tag],
            'visit_count' => $stats['visit_count'],
            'visit_30d' => $stats['visit_30d'],
            'product_count' => $stats['product_count'],
            'first_visit' => $stats['first_visit'],
            'last_visit' => $stats['last_visit'],
            'order_count' => $order['order_count'],
            'order_amount' => $order['order_amount'],
            'first_pay' => $order['first_pay'],
            'last_pay' => $order['last_pay'],
            'products' => $products,
            'visits' => $visits,
            'notes' => $this->notes($merId, $uid),
        ];
    }

    /** 新增跟进记录（1–200 字；必须与本店有浏览或成交关系） */
    public function addNote(int $merId, int $uid, int $operatorUid, string $content): array
    {
        $content = trim(strip_tags($content));
        if ($content === '') throw new ValidateException('请填写跟进记录');
        if (mb_strlen($content) > 200) throw new ValidateException('跟进记录不超过 200 字');
        if ($uid <= 0) throw new ValidateException('客户不存在');

        $order = $this->orderStats($merId, $uid);
        $visitCount = (int)Db::name(self::VISIT)->alias('v')
            ->join(self::PRODUCT . ' p', 'p.product_id = v.type_id')
            ->where('v.uid', $uid)->where('v.type', 'product')
            ->where('p.mer_id', $merId)->where('p.is_del', 0)->count();
        if ($visitCount <= 0 && $order['order_count'] <= 0) {
            throw new ValidateException('客户不存在或与本品牌无往来');
        }

        $id = (int)Db::name(self::NOTE)->insertGetId([
            'mer_id' => $merId,
            'uid' => $uid,
            'content' => $content,
            'operator_uid' => $operatorUid,
            'create_time' => time(),
        ]);
        return ['id' => $id, 'uid' => $uid, 'content' => $content, 'create_time' => date('Y-m-d H:i:s')];
    }

    /** 跟进记录（倒序） */
    public function notes(int $merId, int $uid): array
    {
        $rows = Db::name(self::NOTE)->where('mer_id', $merId)->where('uid', $uid)
            ->order('id DESC')->limit(50)->select()->toArray();
        if (!$rows) return [];

        $operatorIds = array_values(array_unique(array_map(function ($r) {
            return (int)$r['operator_uid'];
        }, $rows)));
        $operators = Db::name('user')->whereIn('uid', $operatorIds)->column('nickname', 'uid');

        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id' => (int)$row['id'],
                'content' => (string)$row['content'],
                'operator_uid' => (int)$row['operator_uid'],
                'operator_name' => (string)($operators[(int)$row['operator_uid']] ?? ''),
                'create_time' => (int)$row['create_time'] > 0 ? date('Y-m-d H:i:s', (int)$row['create_time']) : '',
            ];
        }
        return $list;
    }

    /** 90 天内有浏览的本店客户聚合（排除本店员工与 uid=0） */
    private function aggregate(int $merId): array
    {
        $since90 = date('Y-m-d H:i:s', time() - self::WINDOW_DAYS * 86400);
        $since30 = date('Y-m-d H:i:s', time() - 30 * 86400);
        $staffUids = Db::name(self::STAFF)->where('mer_id', $merId)->where('is_del', 0)->column('uid');
        $staffUids = array_map('intval', $staffUids);

        $rows = Db::name(self::VISIT)->alias('v')
            ->join(self::PRODUCT . ' p', 'p.product_id = v.type_id')
            ->where('v.type', 'product')
            ->where('p.mer_id', $merId)
            ->where('p.is_del', 0)
            ->where('v.uid', '>', 0)
            ->where('v.create_time', '>=', $since90)
            ->group('v.uid')
            ->field("v.uid, COUNT(*) visit_count, COUNT(DISTINCT v.type_id) product_count, MIN(v.create_time) first_visit, MAX(v.create_time) last_visit, SUM(IF(v.create_time >= '{$since30}', 1, 0)) visit_30d")
            ->select()->toArray();

        $rows = array_values(array_filter($rows, function ($row) use ($staffUids) {
            return !in_array((int)$row['uid'], $staffUids, true);
        }));
        if (!$rows) return [];

        $uids = array_map(function ($r) { return (int)$r['uid']; }, $rows);
        $orderMap = [];
        $orderRows = Db::name(self::ORDER)->where('mer_id', $merId)->where('paid', 1)->where('is_del', 0)
            ->whereIn('uid', $uids)->group('uid')
            ->field('uid, COUNT(*) order_count, SUM(pay_price) pay_sum, SUM(pay_postage) postage_sum')
            ->select()->toArray();
        foreach ($orderRows as $o) {
            $orderMap[(int)$o['uid']] = [
                'order_count' => (int)$o['order_count'],
                'order_amount' => round(max(0, (float)$o['pay_sum'] - (float)$o['postage_sum']), 2),
            ];
        }
        $users = Db::name('user')->whereIn('uid', $uids)->field('uid,nickname,avatar,customer_type')
            ->select()->toArray();
        $userMap = [];
        foreach ($users as $u) $userMap[(int)$u['uid']] = $u;

        $list = [];
        foreach ($rows as $row) {
            $uid = (int)$row['uid'];
            $user = $userMap[$uid] ?? [];
            $order = $orderMap[$uid] ?? ['order_count' => 0, 'order_amount' => 0];
            $stats = [
                'visit_count' => (int)$row['visit_count'],
                'visit_30d' => (int)$row['visit_30d'],
                'product_count' => (int)$row['product_count'],
            ];
            $tag = $this->tagOf($stats, $order);
            $list[] = [
                'uid' => $uid,
                'nickname' => (string)($user['nickname'] ?? ''),
                'avatar' => (string)($user['avatar'] ?? ''),
                'customer_type' => (string)($user['customer_type'] ?? ''),
                'customer_type_text' => self::CUSTOMER_TYPES[(string)($user['customer_type'] ?? '')] ?? '未定档',
                'tag' => $tag,
                'tag_text' => self::TAGS[$tag],
                'visit_count' => (int)$row['visit_count'],
                'visit_30d' => (int)$row['visit_30d'],
                'product_count' => (int)$row['product_count'],
                'first_visit' => (string)$row['first_visit'],
                'last_visit' => (string)$row['last_visit'],
                'order_count' => $order['order_count'],
                'order_amount' => $order['order_amount'],
            ];
        }
        usort($list, function ($a, $b) {
            return strcmp($b['last_visit'], $a['last_visit']);
        });
        return $list;
    }

    private function visitStats(int $merId, int $uid, string $since90, string $since30): array
    {
        $row = Db::name(self::VISIT)->alias('v')
            ->join(self::PRODUCT . ' p', 'p.product_id = v.type_id')
            ->where('v.uid', $uid)->where('v.type', 'product')
            ->where('p.mer_id', $merId)->where('p.is_del', 0)
            ->where('v.create_time', '>=', $since90)
            ->field("COUNT(*) visit_count, COUNT(DISTINCT v.type_id) product_count, MIN(v.create_time) first_visit, MAX(v.create_time) last_visit, SUM(IF(v.create_time >= '{$since30}', 1, 0)) visit_30d")
            ->find() ?: [];
        return [
            'visit_count' => (int)($row['visit_count'] ?? 0),
            'visit_30d' => (int)($row['visit_30d'] ?? 0),
            'product_count' => (int)($row['product_count'] ?? 0),
            'first_visit' => (string)($row['first_visit'] ?? ''),
            'last_visit' => (string)($row['last_visit'] ?? ''),
        ];
    }

    private function orderStats(int $merId, int $uid): array
    {
        $row = Db::name(self::ORDER)->where('mer_id', $merId)->where('uid', $uid)
            ->where('paid', 1)->where('is_del', 0)
            ->field('COUNT(*) order_count, SUM(pay_price) pay_sum, SUM(pay_postage) postage_sum, MIN(pay_time) first_pay, MAX(pay_time) last_pay')
            ->find() ?: [];
        $count = (int)($row['order_count'] ?? 0);
        return [
            'order_count' => $count,
            'order_amount' => $count > 0 ? round(max(0, (float)$row['pay_sum'] - (float)$row['postage_sum']), 2) : 0.0,
            'first_pay' => (string)($row['first_pay'] ?? ''),
            'last_pay' => (string)($row['last_pay'] ?? ''),
        ];
    }

    private function lastProductName(int $merId, int $uid): string
    {
        $row = Db::name(self::VISIT)->alias('v')
            ->join(self::PRODUCT . ' p', 'p.product_id = v.type_id')
            ->where('v.uid', $uid)->where('v.type', 'product')
            ->where('p.mer_id', $merId)->where('p.is_del', 0)
            ->order('v.user_visit_id DESC')
            ->field('p.store_name')
            ->find();
        return (string)($row['store_name'] ?? '');
    }

    private function tagOf(array $stats, array $order): string
    {
        if ((int)($order['order_count'] ?? 0) > 0) return 'old';
        if ((int)($stats['visit_30d'] ?? 0) >= self::INTENT_30D
            || (int)($stats['visit_count'] ?? 0) >= self::INTENT_90D) return 'intent';
        return 'visitor';
    }
}
