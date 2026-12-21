<?php
// +----------------------------------------------------------------------
// | 每食达 C2 · 平台端全局搜索 · 查询仓库（BFF 专用）
// +----------------------------------------------------------------------
// | 继承 V5.16 `meishida\SearchRepository`，只改两个类型的分支 + 记录失败分支：
// |   ① orders   —— 补「买家手机后 4 位」（走生成列 user_phone_tail，DDL 见 patch/sql）、
// |                  补「买家姓名前缀」，并补 is_del / is_system_del / 测试单隔离（与订单列表同口径）；
// |   ② buyers   —— 契约里的「买家认证」= eb_meishida_buyer_auth（门店/企业名、联系人、手机），
// |                  不是 eb_user；这里改为 buyer_auth LEFT JOIN user 取名/手机，主键仍用 uid。
// | 其余类型（products / merchants / applies）直接复用父类分支 SQL，一行不改。
// |
// | 纪律（沿用 V5.16）：
// |   · 全部绑定参数；LIKE 已由 SearchRecognizer::likePrefix() 转义 % _ \
// |   · 单条分支异常只丢这一条并 +1 失败计数（服务层据此写 degraded[]），搜索接口不 500
// |   · 测试单 ID / 测试商户 ID 从 TestDataIsolationService 读（配置化），只做排除、不改数据
// +----------------------------------------------------------------------

namespace app\common\repositories\v6;

use app\common\repositories\meishida\SearchRepository;
use app\common\services\meishida\TestDataIsolationService;
use think\facade\Db;

class V6SearchRepository extends SearchRepository
{
    /** 本轮查询中「执行失败的分支」数量（服务层据此给 degraded） */
    protected $errorCount = 0;

    /** 每轮查询前重置（同一实例按类型逐个查，必须逐类型清零） */
    public function resetErrors(): void
    {
        $this->errorCount = 0;
    }

    /** 本轮失败分支数 */
    public function errors(): int
    {
        return (int)$this->errorCount;
    }

    /**
     * 覆盖父类 fetch：父类把异常吞成空数组，BFF 需要知道「这一组是真没数据还是查挂了」。
     * 失败只计数、不抛出（单组降级，其余组照常）。
     */
    public function fetch(string $sql, array $bind = []): array
    {
        try {
            $rows = Db::query($sql, $bind);
            return is_array($rows) ? $rows : [];
        } catch (\Throwable $e) {
            $this->errorCount++;
            return [];
        }
    }

    // ==================================================================
    // 订单：ID / 单号 / 买家手机尾号 / 买家姓名
    // ==================================================================
    protected function orderBranches(array $f, int $limit): array
    {
        $t = $this->table('store_order');
        $cols = 'order_id, order_sn, pay_price, status, paid, mer_id, create_time, real_name, user_phone';
        $base = $this->orderScope($f);
        $b = [];

        // 纯数字：主键精确（10 位以内才可能是本表主键）
        if (!empty($f['digits']) && (int)$f['len'] <= 10) {
            $b[] = $this->branch(
                'orders.order_id',
                $cols,
                $t,
                $base . ' AND order_id = ?',
                [(int)$f['q']],
                'create_time DESC',
                $limit
            );
        }

        // 单号：精确 + 前缀（前缀走 idx_search_order_sn）
        if (in_array((string)$f['mode'], ['id_or_sn', 'sn'], true)) {
            $b[] = $this->branch(
                'orders.order_sn_eq',
                $cols,
                $t,
                $base . ' AND order_sn = ?',
                [(string)$f['q']],
                'create_time DESC',
                $limit
            );
            $b[] = $this->branch(
                'orders.order_sn_prefix',
                $cols,
                $t,
                $base . ' AND order_sn LIKE ?',
                [(string)$f['like']],
                'create_time DESC',
                $limit
            );
        }

        // 买家手机后 4 位：走生成列 user_phone_tail（DDL 未上线时父类 tailBranch 自动降级 RIGHT()）
        if (!empty($f['digits']) && (int)$f['len'] === 4) {
            $b[] = $this->tailBranch(
                'orders.user_phone_tail',
                $cols,
                $t,
                'store_order',
                'user_phone',
                $base,
                (string)$f['q'],
                $limit
            );
        }

        // 买家姓名（2 字以上中文）：前缀匹配。订单表 real_name 无索引，小表可接受（见 02 §7.3）
        if ((string)$f['mode'] === 'name') {
            $b[] = $this->branch(
                'orders.real_name_prefix',
                $cols,
                $t,
                $base . ' AND real_name LIKE ?',
                [(string)$f['like']],
                'create_time DESC',
                $limit
            );
        }

        return $b;
    }

    /**
     * 订单作用域：与平台订单列表同口径（is_del / is_system_del / 测试单 / 测试商户 / 0.01 元测试单）。
     * `$f['include_test']` = true 时（仅超管）不排除测试口径。
     */
    protected function orderScope(array $f): string
    {
        $where = ['is_del = 0'];
        if (empty($f['include_test'])) {
            $where[] = "COALESCE(is_system_del, 0) = 0";
            $where[] = 'pay_price > 0.01';
            $where[] = "COALESCE(mark, '') NOT LIKE '%支付测试%'";
            $where[] = "COALESCE(remark, '') NOT LIKE '%支付测试%'";
            $where[] = "COALESCE(admin_mark, '') NOT LIKE '%支付测试%'";
            $where[] = "real_name NOT LIKE '%支付测试%'";
            // 测试单 / 测试商户：配置化清单（只读，来自 TestDataIsolationService，整数安全）
            $testOrders = $this->intList(TestDataIsolationService::testOrderIds());
            if ($testOrders) {
                $where[] = 'order_id NOT IN (' . implode(',', $testOrders) . ')';
            }
            $testMers = $this->intList(TestDataIsolationService::testMerchantIds());
            if ($testMers) {
                $where[] = 'mer_id NOT IN (' . implode(',', $testMers) . ')';
            }
        }
        return implode(' AND ', $where);
    }

    // ==================================================================
    // 买家认证：eb_meishida_buyer_auth (+ eb_user 补昵称/手机)
    // ==================================================================
    protected function buyerBranches(array $f, int $limit): array
    {
        $auth = $this->table('meishida_buyer_auth');
        $user = $this->table('user');
        $lim = max(1, $limit);
        $select =
            'SELECT ba.uid, ba.id AS auth_id, ba.shop_name, ba.contact_name, ba.contact_phone,'
            . ' ba.status, ba.customer_type, ba.create_time, u.nickname, u.phone'
            . ' FROM `' . $auth . '` ba LEFT JOIN `' . $user . '` u ON u.uid = ba.uid';
        $b = [];

        // UID 精确（2~10 位数字）
        if (!empty($f['digits']) && (int)$f['len'] <= 10) {
            $b[] = $this->rawBranch(
                'buyers.uid',
                $select . ' WHERE ba.uid = ? ORDER BY ba.id DESC LIMIT ' . $lim,
                [(int)$f['q']]
            );
        }
        // 门店/企业名前缀（列表接口 keyword 同口径）
        if ((string)$f['mode'] === 'name') {
            $b[] = $this->rawBranch(
                'buyers.shop_name_prefix',
                $select . ' WHERE ba.shop_name LIKE ? ORDER BY ba.id DESC LIMIT ' . $lim,
                [(string)$f['like']]
            );
            // 联系人姓名前缀
            $b[] = $this->rawBranch(
                'buyers.contact_name_prefix',
                $select . ' WHERE ba.contact_name LIKE ? ORDER BY ba.id DESC LIMIT ' . $lim,
                [(string)$f['like']]
            );
        }
        // 手机尾号：仅在显式选择「买家认证」时开放（避免 4 位数字把全站翻一遍；01 §3 硬规则）
        if (!empty($f['tail_ok']) && !empty($f['digits']) && (int)$f['len'] === 4) {
            $b[] = $this->rawBranch(
                'buyers.contact_phone_tail',
                $select . ' WHERE RIGHT(ba.contact_phone, 4) = ? ORDER BY ba.id DESC LIMIT ' . $lim,
                [(string)$f['q']]
            );
        }

        return $b;
    }

    // ==================================================================
    // 内部工具
    // ==================================================================

    /** 直接给一条完整 SQL（用于带 JOIN 的分支；表名已由 table() 生成，无外部输入） */
    protected function rawBranch(string $label, string $sql, array $bind): array
    {
        return ['label' => $label, 'sql' => $sql, 'bind' => $bind];
    }

    /** 整数白名单化（配置读出的 ID 列表再兜一层，绝不拼字符串） */
    protected function intList(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $n = (int)$id;
            if ($n > 0) $out[$n] = $n;
        }
        return array_values($out);
    }
}
