<?php
// +----------------------------------------------------------------------
// | 每食达 V5.1 P0：商户小程序发货（普通快递）仓储层
// | 新增文件，不改既有。
// | 口径：与 PC /mer/store/order/delivery/:id（delivery_type=1）完全一致——
// |       复用 StoreOrderRepository::runDelivery()，状态机/订单状态日志/
// |       微信「发货信息录入」(mini_order_shipping)/短信模板 均沿用既有实现。
// |     （PC 那次 notify 块为死代码，见 03-联调与提审清单.md P1-1；
// |      本单在控制器侧按开关 merchant_ship_notify 补发，不改既有文件。）
// | 权限：严格 role===1（店主），与 V5 小程序 can_reply 同口径。
// |       PC 员工分组矩阵 operation 组含 order_write 的更宽口径 → 待定/后续统一。
// | 幂等：拣单前 SELECT ... FOR UPDATE 锁行并复核 status===0，重复提交不改两次状态、不写第二条发货日志。
// | P0 安全（2026-12-17）：prep 存在 IDOR——先取订单再判权限，导致「任意登录 token + 他人
// |       order_id」即可拿到收件人姓名/完整地址/商品/实付金额（can_ship=false 但 order 体照回）。
// |       已改为 fail-closed：先鉴权与归属强校验，未通过一律不回订单体；flags 同理提前短路。
// |       契约变化：prep 仅本店 role=1 且订单 mer_id 属于本店时才回 order；其余 order=null。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\repositories\store\order\StoreOrderRepository;
use think\exception\ValidateException;
use think\facade\Db;

class MerchantShipRepository
{
    const STAFF_TABLE = 'meishida_merchant_staff';
    const ORDER_TABLE = 'store_order';
    const EXPRESS_TABLE = 'express';

    /** 快递类型常量（同 OrderStatus::DELIVER_TYPE_SHIPPING，快递发货） */
    const DELIVER_TYPE_EXPRESS = 1;

    /** 常用快递（仅当 eb_express 存在该 code 且 is_show=1 才输出） */
    const HOT_CODES = [
        'shunfeng', 'jd', 'zhongtong', 'yuantong', 'shentong', 'yunda',
        'youzhengguonei', 'jtexpress', 'debangkuaidi', 'huitongkuaidi', 'ems', 'tiantian',
    ];

    /** 不可发货原因 → 用户可读话术（与小程序 ship-util.js 保持同一份词表） */
    const REASON_TEXT = [
        'not_bound' => '仅认证商家可操作',
        'no_perm' => '仅店主可发货，员工账号只能查看',
        'not_found' => '订单不存在或不属于本店',
        'unpaid' => '订单未支付，暂不可发货',
        'not_pending' => '该订单已发货或状态已变更，请刷新后查看',
        'canceled' => '订单已取消或已退款',
        'city' => '同城配送单由平台统一履约，不需商户发货',
        'self_take' => '自配送/自提订单不走快递发货',
        'virtual' => '虚拟商品无需物流发货',
        'refunding' => '该订单有进行中的退款申请，请先处理',
        'express_missing' => '请选择快递公司',
        'no_invalid' => '请填写正确的物流单号',
        'busy' => '订单状态刚刚变化，请刷新后重试',
    ];

    const STATUS_MAP = [
        '-1' => '已退款', '0' => '待发货', '1' => '待收货', '2' => '待评价',
        '3' => '已完成', '10' => '待付尾款', '11' => '已关闭',
    ];

    public static function reasonText(string $code, string $fallback = ''): string
    {
        if (isset(self::REASON_TEXT[$code])) return self::REASON_TEXT[$code];
        return $fallback !== '' ? $fallback : '当前订单不可发货';
    }

    /**
     * 商户员工绑定行（uid → mer_id / role）；无绑定时按未认证商家处理
     *
     * scope-batch2（2026-12-20）：原实现 `order('role asc,id asc')` 取第一条绑定，
     * 一账号多店时（uid18 = mer43 店主 + mer46 员工，mer46 行 id 更小）会落到 mer46，
     * 发货判定/发货详情/发货（**写**）整体按猜出的店走 → 属「按 uid 猜店」。
     * 现委托 MerchantProductRepository::scopedStaffRow()（fail-closed）：
     *   显式 mer_id > 唯一绑定 > 唯一店主店 > 否则 400 MERCHANT_AMBIGUOUS。
     * 契约保持：无绑定仍返回 null（调用方按 not_bound 拒绝）；真歧义原样抛出 400。
     * 归属强校验不变：canShip() 仍要求 order.mer_id === 解析店的 mer_id（跨店 → not_found）。
     */
    public function staffOrNull(int $uid, int $merIdHint = 0): ?array
    {
        if ($uid <= 0) return null;
        try {
            return app()->make(MerchantProductRepository::class)->scopedStaffRow($uid, $merIdHint);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            return null;
        }
    }

    public function staff(int $uid, int $merIdHint = 0): array
    {
        $row = $this->staffOrNull($uid, $merIdHint);
        if (!$row) throw new ValidateException(self::REASON_TEXT['not_bound']);
        $merId = (int)($row['mer_id'] ?? 0);
        if ($merId <= 0) throw new ValidateException(self::REASON_TEXT['not_bound']);
        return $row;
    }

    /** 是否有权发货（严格 role===1） */
    public static function canWrite(?array $staffOrNull = null): bool
    {
        if (!$staffOrNull) return false;
        return (int)($staffOrNull['role'] ?? 0) === 1;
    }

    /**
     * 单订单是否可发货。返回 [bool $can, string $reason]
     * 顺序：权限 → 归属 → 支付 → 状态 → 虚拟 → 同城 → 自配送 → 售后
     */
    public function canShip(?array $order, ?array $staffOrNull): array
    {
        if (!self::canWrite($staffOrNull)) return [false, 'no_perm'];
        if (!$order) return [false, 'not_found'];
        if ((int)($order['is_del'] ?? 0) === 1 || (int)($order['is_system_del'] ?? 0) === 1) return [false, 'not_found'];
        if ((int)($order['mer_id'] ?? 0) !== (int)($staffOrNull['mer_id'] ?? 0)) return [false, 'not_found'];
        if ((int)($order['paid'] ?? 0) !== 1) return [false, 'unpaid'];

        $status = (int)($order['status'] ?? 0);
        if ($status === -1) return [false, 'canceled'];
        if ($status !== 0) return [false, 'not_pending'];

        if ((int)($order['is_virtual'] ?? 0) === 1) return [false, 'virtual'];
        if ((int)($order['city_delivery_type'] ?? 0) > 0 || (int)($order['order_type'] ?? 0) === 2) return [false, 'city'];
        if ((int)($order['merchant_take_id'] ?? 0) > 0) return [false, 'self_take'];

        // 进行中的退款申请（复用既有判定，不另写 SQL）
        $hasRefund = app()->make(StoreOrderRepository::class)->hasRefund((int)$order['order_id']);
        if (!$hasRefund) return [false, 'refunding'];

        return [true, ''];
    }

    /** 订单行（含发货判定所需字段） */
    public function orderOf(int $orderId): ?array
    {
        if ($orderId <= 0) return null;
        $row = Db::name(self::ORDER_TABLE)
            ->where('order_id', $orderId)
            ->field('order_id,order_sn,uid,mer_id,order_type,paid,status,is_del,is_system_del,is_virtual,'
                . 'merchant_take_id,city_delivery_type,total_num,pay_price,total_postage,pay_postage,'
                . 'real_name,user_phone,user_address,remark,delivery_type,delivery_name,delivery_id,'
                . 'create_time,pay_time,group_order_id')
            ->find();
        return $row ?: null;
    }

    /** 批量发货判定（列表页一次问清，最多 20 单） */
    public function flags(int $uid, array $orderIds): array
    {
        $staff = $this->staffOrNull($uid);
        $role = $staff ? (int)($staff['role'] ?? 0) : 0;
        $canWrite = self::canWrite($staff);
        $merId = $staff ? (int)($staff['mer_id'] ?? 0) : 0;

        $ids = [];
        foreach ($orderIds as $id) {
            $id = (int)$id;
            if ($id > 0 && !in_array($id, $ids, true)) $ids[] = $id;
            if (count($ids) >= 20) break;
        }
        $out = [];
        if (!$ids) return ['role' => $role, 'can_write' => $canWrite, 'flags' => $out];

        // P0 fail-closed：无发货权时直接按 no_perm/not_bound 短路，不再按任意 order_id 读库
        // （原实现先 whereIn 查订单行再判权限，虽未回 PII，但等于允许任意登录方探测行存在性）。
        if (!$canWrite) {
            foreach ($ids as $id) $out[(string)$id] = ['can' => false, 'reason' => 'no_perm'];
            return ['role' => $role, 'can_write' => false, 'flags' => $out];
        }
        if ($merId <= 0) {
            foreach ($ids as $id) $out[(string)$id] = ['can' => false, 'reason' => 'not_bound'];
            return ['role' => $role, 'can_write' => false, 'flags' => $out];
        }

        $rows = Db::name(self::ORDER_TABLE)
            ->whereIn('order_id', $ids)
            ->field('order_id,mer_id,order_type,paid,status,is_del,is_system_del,is_virtual,merchant_take_id,city_delivery_type')
            ->select()->toArray();
        $map = [];
        foreach ($rows as $r) $map[(int)$r['order_id']] = $r;

        foreach ($ids as $id) {
            [$can, $reason] = $this->canShip($map[$id] ?? null, $staff);
            $out[(string)$id] = ['can' => $can, 'reason' => $reason];
        }
        return ['role' => $role, 'can_write' => true, 'flags' => $out];
    }

    /**
     * 发货前详情 —— 仅本店 role===1 店主，且订单 mer_id 必须属于本店。
     *
     * P0 IDOR 修复（2026-12-17，fail-closed）：
     *   ① 先鉴权（staff 绑定 / mer_id / role===1），未通过不查订单、不读 store_order_product，
     *      直接回 denied()（order=null）；
     *   ② 归属强校验 order.mer_id === 当前员工 mer_id；不存在/已删除/非本店 统一 not_found，
     *      三者响应完全一致，避免被当作订单枚举预言机；
     *   ③ 仅第 ①② 均通过才组装 order 体，且只给发货必需字段
     *      （不含 uid、手机号明文、成本、利润）。
     * 收件人手机号仍打码（完整号码走 PC）。
     */
    public function prep(int $uid, int $orderId): array
    {
        $staff = $this->staffOrNull($uid);
        $role = $staff ? (int)($staff['role'] ?? 0) : 0;
        $merId = $staff ? (int)($staff['mer_id'] ?? 0) : 0;
        $canWrite = self::canWrite($staff);

        if (!$staff || $merId <= 0) return $this->denied($role, false, 'not_bound');
        if (!$canWrite) return $this->denied($role, false, 'no_perm');

        $order = $this->orderOf($orderId);
        if (!$order
            || (int)($order['is_del'] ?? 0) === 1
            || (int)($order['is_system_del'] ?? 0) === 1
            || (int)($order['mer_id'] ?? 0) !== $merId) {
            return $this->denied($role, $canWrite, 'not_found');
        }

        [$can, $reason] = $this->canShip($order, $staff);

        $items = Db::name('store_order_product')
            ->where('order_id', $orderId)
            ->field('order_product_id,product_id,product_num,product_price,total_price,cart_info')
            ->select()->toArray();
        $products = [];
        foreach ($items as $it) {
            $name = '';
            try {
                $ci = is_string($it['cart_info'] ?? '') ? json_decode($it['cart_info'], true) : ($it['cart_info'] ?? []);
                $name = (string)($ci['product']['store_name'] ?? '');
            } catch (\Throwable $e) {
            }
            $products[] = [
                'name' => $name !== '' ? $name : '商品',
                'num' => (int)($it['product_num'] ?? 0),
            ];
        }

        return [
            'can_ship' => $can,
            'can_write' => $canWrite,
            'role' => $role,
            'reason' => $reason,
            'reason_text' => $reason === '' ? '' : self::reasonText($reason),
            'express_hot' => $can ? $this->hotExpress() : [],
            'order' => [
                'order_id' => (int)$order['order_id'],
                'order_sn' => (string)$order['order_sn'],
                'status' => (int)$order['status'],
                'status_text' => self::STATUS_MAP[(string)(int)$order['status']] ?? '处理中',
                'total_num' => (int)$order['total_num'],
                'pay_price' => (string)$order['pay_price'],
                'real_name' => (string)$order['real_name'],
                'user_phone_mask' => self::maskPhone((string)$order['user_phone']),
                'user_address' => (string)$order['user_address'],
                'remark' => (string)$order['remark'],
                'delivery_name' => (string)$order['delivery_name'],
                'delivery_id' => (string)$order['delivery_id'],
                'create_time_text' => $order['create_time'] ? date('Y-m-d H:i', strtotime((string)$order['create_time'])) : '',
                'products' => $products,
            ],
        ];
    }

    /** fail-closed 空体：只回「能否发货 / 需确认什么 / 拒绝原因」，不含任何订单数据 */
    protected function denied(int $role, bool $canWrite, string $reason): array
    {
        return [
            'can_ship' => false,
            'can_write' => $canWrite,
            'role' => $role,
            'reason' => $reason,
            'reason_text' => self::reasonText($reason),
            'express_hot' => [],
            'order' => null,
        ];
    }

    public static function maskPhone(string $phone): string
    {
        $s = preg_replace('/\s+/', '', $phone);
        if ($s === '') return '';
        if (strlen($s) < 7) return '****';
        return substr($s, 0, 3) . '****' . substr($s, -4);
    }

    /** 快递公司白名单断言：必须存在且 is_show=1 */
    public function expressByCode(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') return null;
        $row = Db::name(self::EXPRESS_TABLE)
            ->where('code', $code)->where('is_show', 1)
            ->field('code,name')->find();
        return $row ?: null;
    }

    /** 常用快递（保持 HOT_CODES 顺序；库里没有的跳过） */
    public function hotExpress(): array
    {
        $rows = Db::name(self::EXPRESS_TABLE)
            ->whereIn('code', self::HOT_CODES)->where('is_show', 1)
            ->field('code,name')->select()->toArray();
        $byCode = [];
        foreach ($rows as $r) $byCode[(string)$r['code']] = (string)$r['name'];
        $out = [];
        foreach (self::HOT_CODES as $code) {
            if (isset($byCode[$code])) $out[] = ['code' => $code, 'name' => $byCode[$code]];
        }
        return $out;
    }

    /**
     * 快递公司搜索（服务端，≤30 条）。
     * 防注入：去掉 LIKE 通配符 % _ 与反斜杠，长度截 20，参数化绑定由 ORM 负责。
     */
    public function searchExpress(string $keyword, int $limit = 30): array
    {
        $kw = trim($keyword);
        if (function_exists('mb_substr')) $kw = mb_substr($kw, 0, 20, 'UTF-8');
        else $kw = substr($kw, 0, 20);
        $kw = preg_replace('/[%_\\\\]/u', '', $kw);
        $kw = trim((string)$kw);
        $limit = max(1, min(30, $limit));

        $q = Db::name(self::EXPRESS_TABLE)->where('is_show', 1);
        if ($kw !== '') {
            $q->where(function ($sub) use ($kw) {
                $sub->whereLike('name', '%' . $kw . '%')->whereOr('code', 'like', '%' . strtolower($kw) . '%');
            });
        }
        return $q->field('code,name')->order('sort asc,id asc')->limit($limit)->select()->toArray();
    }

    /** 同单号的其他订单（软提示，不拦截：一个包裹多订单共用同号是合法业务） */
    public function dupOrders(int $merId, string $deliveryNo, int $excludeOrderId): array
    {
        if ($deliveryNo === '' || $merId <= 0) return [];
        $rows = Db::name(self::ORDER_TABLE)
            ->where('mer_id', $merId)
            ->where('delivery_id', $deliveryNo)
            ->where('order_id', '<>', $excludeOrderId)
            ->where('is_del', 0)->where('is_system_del', 0)
            ->field('order_id,order_sn,status,create_time')
            ->order('order_id desc')
            ->limit(5)->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'order_id' => (int)$r['order_id'],
                'order_sn' => (string)$r['order_sn'],
                'status_text' => self::STATUS_MAP[(string)(int)$r['status']] ?? '处理中',
                'create_time_text' => $r['create_time'] ? date('Y-m-d H:i', strtotime((string)$r['create_time'])) : '',
            ];
        }
        return $out;
    }

    /**
     * 发货（幂等：锁行 + 复核 status===0）。
     * @return array {order_id,order_sn,delivery_name,delivery_no,status,need_confirm_dup?,dup}
     */
    public function ship(int $uid, int $orderId, array $in): array
    {
        if ($orderId <= 0) throw new ValidateException('缺少订单ID');
        $staff = $this->staffOrNull($uid);
        if (!$staff) throw new ValidateException(self::REASON_TEXT['not_bound']);
        if (!self::canWrite($staff)) throw new ValidateException(self::REASON_TEXT['no_perm']);
        $merId = (int)$staff['mer_id'];
        if ($merId <= 0) throw new ValidateException(self::REASON_TEXT['not_bound']);

        $code = trim((string)($in['express_code'] ?? ''));
        $no = self::normNo((string)($in['delivery_no'] ?? ''));
        $remark = trim((string)($in['remark'] ?? ''));
        $confirmDup = (int)($in['confirm_dup'] ?? 0) === 1;

        if ($code === '') throw new ValidateException(self::REASON_TEXT['express_missing']);
        $express = $this->expressByCode($code);
        if (!$express) throw new ValidateException('快递公司不存在或已停用');
        $noCheck = self::checkNo($no);
        if ($noCheck !== '') throw new ValidateException($noCheck);
        if (mb_strlen($remark) > 120) throw new ValidateException('备注不超过 120 字');

        $dup = $this->dupOrders($merId, $no, $orderId);
        if ($dup && !$confirmDup) {
            return [
                'need_confirm_dup' => true,
                'order_id' => $orderId,
                'delivery_no' => $no,
                'dup' => $dup,
            ];
        }

        $orderRepo = app()->make(StoreOrderRepository::class);
        $data = [
            'delivery_type' => self::DELIVER_TYPE_EXPRESS,
            'delivery_name' => (string)$express['code'],
            'delivery_id' => $no,
            'remark' => $remark,
        ];
        $split = ['is_split' => 0, 'split' => []];

        $result = null;
        $orderSn = '';
        Db::startTrans();
        try {
            // 幂等：行锁 + 复核，防重复提交写两条发货日志 / 改两次状态
            $order = Db::name(self::ORDER_TABLE)->where('order_id', $orderId)->lock(true)->find();
            [$can, $reason] = $this->canShip($order, $staff);
            if (!$can) {
                Db::rollback();
                $msg = $reason === 'not_pending' ? self::REASON_TEXT['busy'] : self::reasonText($reason);
                throw new ValidateException($msg);
            }
            $orderSn = (string)$order['order_sn'];
            $result = $orderRepo->runDelivery($orderId, $merId, $data, $split, 'delivery', 0);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $deliveryName = '';
        $deliveryNo = $no;
        if (is_array($result)) {
            $deliveryName = (string)($result['delivery_name'] ?? '');
            $deliveryNo = (string)($result['delivery_id'] ?? $no);
        }
        if ($deliveryName === '') $deliveryName = (string)$express['name'];

        return [
            'order_id' => $orderId,
            'order_sn' => $orderSn,
            'delivery_name' => $deliveryName,
            'delivery_no' => $deliveryNo,
            'status' => 1,
            'dup' => $dup,
        ];
    }

    /** 单号规范化 + 校验；返回 '' 表示通过，否则返回用户可读错误 */
    public static function normNo(string $raw): string
    {
        $s = preg_replace('/[\s\x{3000}]+/u', '', $raw);
        return strtoupper((string)$s);
    }

    public static function checkNo(string $no): string
    {
        if ($no === '') return '请填写物流单号';
        if (strlen($no) < 5) return '物流单号太短，请核对';
        if (strlen($no) > 30) return '物流单号太长，请核对';
        if (!preg_match('/^[A-Z0-9][A-Z0-9\-]*$/', $no)) return '物流单号只能包含字母、数字和短横线';
        if (preg_match('/^(0+|1+|9+)$/', $no)) return '物流单号疑似填写错误，请核对';
        if (strpos($no, '-') === 0 || substr($no, -1) === '-') return '物流单号不能以短横线开头或结尾';
        return '';
    }
}
