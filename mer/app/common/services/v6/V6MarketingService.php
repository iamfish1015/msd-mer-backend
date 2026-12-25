<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「营销与推广」5 条接口（W4-be-rest · 2026-12-18）
// +----------------------------------------------------------------------
// | 路由（见 patch/route-append-rest.txt，**不改 route/v6.php**，由 lead 合并）：
// |   GET  market/coupon/list        market.hall.view
// |   GET  market/promoter/list      market.hall.view
// |   GET  market/distributor/list   market.hall.view
// |   POST market/distributor/audit  market.distributor.audit
// |   GET  market/supply/list        market.hall.view|market.supply.audit
// |   POST market/supply/audit       market.supply.audit
// |   GET  market/activity/list      market.hall.view|market.sample.edit|market.activity.edit
// | 真源表（生产已核）：
// |   优惠券  eb_store_coupon + eb_store_coupon_issue_user（领取）/ eb_store_coupon_user（使用）
// |   推广员  eb_meishida_promoter + eb_user
// |   分销员  eb_meishida_distributor_apply + eb_user
// |   供应审核 eb_meishida_market_supply + eb_meishida_market_supplier + eb_meishida_market_category
// |   活动    eb_meishida_sample_activity（拿样）+ eb_meishida_purchase_limit（限购）
// | 口径纪律：
// |   1) 缺数据 → null + degraded[]，禁止 0 兜底；统计值 0 只在真为 0 时出现
// |   2) 手机号/姓名/微信号一律脱敏（V6RestSupport）
// |   3) 供应审核：幂等（V6WriteSupport::run）+ 行锁事务 + 审计必落（must）
// |   4) 不写老 /admin 链路、不改任何既有表结构
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\DistributorApplyRepository;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;
use think\facade\Log;

class V6MarketingService
{
    // ---------------- 枚举（与旧链/小程序口径一致） ----------------
    public const COUPON_STATUS_TEXT = [-1 => '已失效', 0 => '已关闭', 1 => '进行中'];
    public const COUPON_TYPE_TEXT = [0 => '店铺券', 1 => '商品券', 10 => '平台通用券', 11 => '平台品类券', 12 => '平台跨店券'];
    public const COUPON_SEND_TYPE_TEXT = [0 => '领取', 1 => '消费满赠', 2 => '新人礼', 3 => '买赠', 4 => '首单赠送'];
    public const PROMOTER_ROLE_TEXT = [1 => '推广员', 2 => '业务员', 3 => '平台分销商'];
    public const PROMOTER_LEVEL_TEXT = [0 => '普通', 1 => '铜牌', 2 => '银牌', 3 => '金牌', 4 => '黑金'];
    public const AUDIT_STATUS_TEXT = [0 => '待审核', 1 => '已通过', 2 => '已驳回'];
    public const PROMOTER_STATUS_TEXT = [0 => '已冻结', 1 => '正常'];
    public const SUPPLY_STATUS_TEXT = [0 => '待审核', 1 => '在售', 2 => '已下架', 3 => '已驳回', 4 => '已过期'];
    public const INVOICE_TYPE_TEXT = [0 => '不限', 1 => '普票', 2 => '专票'];
    public const SAMPLE_STATUS_TEXT = [0 => '已下架', 1 => '已上架'];
    public const SAMPLE_AUDIT_TEXT = [-1 => '已驳回', 0 => '待审核', 1 => '已通过'];
    public const LIMIT_STATUS_TEXT = [0 => '已停用', 1 => '启用中'];
    public const LIMIT_PERIOD_TEXT = ['none' => '不限周期', 'day' => '每日', 'month' => '每月', 'activity' => '活动期'];
    public const DISTRIBUTOR_STATUS_TEXT = [0 => '审核中', 1 => '已通过', 2 => '已驳回'];

    /** 秒转日期时统一时区（Asia/Shanghai） */
    private const TZ = 'Asia/Shanghai';

    // ==================================================================
    // ① 优惠券列表
    // ==================================================================

    /** GET market/coupon/list?status=&type=&send_type=&keyword=&page=&pageSize=&sort=&order= */
    public function couponList(array $p, int $page, int $pageSize, array $orderBy): array
    {
        $degraded = [];
        $where = static function () use ($p) {
            $q = Db::name('store_coupon')->where('is_del', 0);
            if (isset($p['status']) && $p['status'] !== '' && $p['status'] !== null) {
                $q->where('status', (int)$p['status']);
            }
            if (isset($p['type']) && $p['type'] !== '' && $p['type'] !== null) {
                $q->where('type', (int)$p['type']);
            }
            if (isset($p['send_type']) && $p['send_type'] !== '' && $p['send_type'] !== null) {
                $q->where('send_type', (int)$p['send_type']);
            }
            $kw = trim((string)($p['keyword'] ?? ''));
            if ($kw !== '') {
                $q->where('title', 'like', '%' . $kw . '%');
            }
            return $q;
        };

        try {
            $total = (int)$where()->count();
            [$sort, $dir] = $orderBy;
            $rows = $where()->order($sort . ' ' . $dir . ',coupon_id desc')
                ->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '优惠券数据暂不可用');
        }

        // 全量命中的 coupon_id（统计口径；表规模小，上限 5000 保护）
        $ids = [];
        try {
            $ids = array_map('intval', $where()->column('coupon_id'));
            if (count($ids) > 5000) {
                $ids = array_slice($ids, 0, 5000);
                $degraded[] = 'coupon_summary_capped_5000';
            }
        } catch (\Throwable $e) {
            $degraded[] = 'coupon_ids_unavailable';
        }

        $issued = $this->couponIssuedMap($ids, $degraded);
        $used = $this->couponUsedMap($ids, $degraded);

        $list = [];
        $sum = [
            'coupon_count' => count($ids),
            'total_count' => 0,
            'remain_count' => 0,
            'received_count' => 0,
            'used_count' => 0,
            'used_amount' => '0.00',
        ];
        $sumAmount = 0.0;
        foreach ($rows as $r) {
            $cid = (int)$r['coupon_id'];
            $is = $issued[$cid] ?? null;
            $us = $used[$cid] ?? null;
            $received = $is['issue_count'] ?? null;
            $usedCount = $us['used_count'] ?? null;
            $status = (int)$r['status'];

            $item = [
                'coupon_id' => $cid,
                'mer_id' => (int)$r['mer_id'],
                'title' => (string)$r['title'],
                'coupon_price' => V6RestSupport::moneyOrNull($r['coupon_price']),
                'use_min_price' => V6RestSupport::moneyOrNull($r['use_min_price']),
                'full_reduction' => V6RestSupport::moneyOrNull($r['full_reduction']),
                'type' => (int)$r['type'],
                'type_text' => V6RestSupport::enumText(self::COUPON_TYPE_TEXT, $r['type']),
                'send_type' => (int)$r['send_type'],
                'send_type_text' => V6RestSupport::enumText(self::COUPON_SEND_TYPE_TEXT, $r['send_type']),
                'coupon_type' => (int)$r['coupon_type'],
                'coupon_type_text' => (int)$r['coupon_type'] === 1 ? '固定时间段' : '有效天数',
                'coupon_time' => V6RestSupport::intOrNull($r['coupon_time']),
                'is_timeout' => (int)$r['is_timeout'],
                'is_limited' => (int)$r['is_limited'],
                'total_count' => V6RestSupport::intOrNull($r['total_count']),
                'remain_count' => V6RestSupport::intOrNull($r['remain_count']),
                // 发放量/使用量：来自领取/使用明细真值；明细缺失 → null + degraded（不拿 total_count 冒充）
                'received_count' => $received,
                'received_user_count' => $is['user_count'] ?? null,
                'used_count' => $usedCount,
                'used_amount' => $us['used_amount'] ?? null,
                'unused_count' => $us['unused_count'] ?? null,
                'expired_count' => $us['expired_count'] ?? null,
                'status' => $status,
                'status_text' => V6RestSupport::enumText(self::COUPON_STATUS_TEXT, $status),
                'start_time' => V6RestSupport::dt($r['start_time']),
                'end_time' => V6RestSupport::dt($r['end_time']),
                'use_start_time' => V6RestSupport::dt($r['use_start_time'] ?? null),
                'use_end_time' => V6RestSupport::dt($r['use_end_time'] ?? null),
                'create_time' => V6RestSupport::dt($r['create_time']),
            ];
            if ($received === null) {
                $degraded[] = 'coupon_received_missing';
            }
            if ($usedCount === null) {
                $degraded[] = 'coupon_used_missing';
            }
            $list[] = $item;

            $sum['total_count'] += (int)($item['total_count'] ?? 0);
            $sum['remain_count'] += (int)($item['remain_count'] ?? 0);
            $sum['received_count'] += (int)($received ?? 0);
            $sum['used_count'] += (int)($usedCount ?? 0);
            $sumAmount += (float)($item['used_amount'] ?? 0);
        }
        $sum['used_amount'] = number_format($sumAmount, 2, '.', '');

        return V6RestSupport::ok(V6Support::pageEnvelope($list, $total, $page, $pageSize, [
            'summary' => $sum,
        ]), $degraded);
    }

    /** 领取量（eb_store_coupon_issue_user 真值） */
    private function couponIssuedMap(array $ids, array &$degraded): array
    {
        if (!$ids) return [];
        $out = [];
        try {
            foreach (array_chunk($ids, 500) as $chunk) {
                $rows = Db::name('store_coupon_issue_user')->whereIn('coupon_id', $chunk)
                    ->field('coupon_id,COUNT(*) issue_count,COUNT(DISTINCT uid) user_count')
                    ->group('coupon_id')->select()->toArray();
                foreach ($rows as $r) {
                    $out[(int)$r['coupon_id']] = [
                        'issue_count' => (int)$r['issue_count'],
                        'user_count' => (int)$r['user_count'],
                    ];
                }
            }
        } catch (\Throwable $e) {
            $degraded[] = 'coupon_issue_table_unavailable';
            return [];
        }
        // 无明细的券补 0（真值：没有领取记录）；表不可用时上面已返回空数组 → 调用方看到 null
        foreach ($ids as $id) {
            if (!isset($out[$id])) $out[$id] = ['issue_count' => 0, 'user_count' => 0];
        }
        return $out;
    }

    /** 使用量/核销金额（eb_store_coupon_user.status：0未用 1已用 2过期） */
    private function couponUsedMap(array $ids, array &$degraded): array
    {
        if (!$ids) return [];
        $out = [];
        try {
            foreach (array_chunk($ids, 500) as $chunk) {
                $rows = Db::name('store_coupon_user')->whereIn('coupon_id', $chunk)
                    ->field('coupon_id,'
                        . 'SUM(status=1) used_count,'
                        . 'SUM(CASE WHEN status=1 THEN coupon_price ELSE 0 END) used_amount,'
                        . 'SUM(status=0) unused_count,'
                        . 'SUM(status=2) expired_count')
                    ->group('coupon_id')->select()->toArray();
                foreach ($rows as $r) {
                    $out[(int)$r['coupon_id']] = [
                        'used_count' => (int)$r['used_count'],
                        'used_amount' => number_format((float)$r['used_amount'], 2, '.', ''),
                        'unused_count' => (int)$r['unused_count'],
                        'expired_count' => (int)$r['expired_count'],
                    ];
                }
            }
        } catch (\Throwable $e) {
            $degraded[] = 'coupon_user_table_unavailable';
            return [];
        }
        foreach ($ids as $id) {
            if (!isset($out[$id])) {
                $out[$id] = ['used_count' => 0, 'used_amount' => '0.00', 'unused_count' => 0, 'expired_count' => 0];
            }
        }
        return $out;
    }

    // ==================================================================
    // ② 推广员列表
    // ==================================================================

    /** GET market/promoter/list?audit_status=&status=&role=&level=&mer_id=&keyword=&page=&pageSize= */
    public function promoterList(array $p, int $page, int $pageSize, array $orderBy): array
    {
        $degraded = [];
        $build = static function () use ($p) {
            $q = Db::name('meishida_promoter')->alias('pr')->leftJoin('user u', 'u.uid = pr.uid');
            if (isset($p['audit_status']) && $p['audit_status'] !== '' && $p['audit_status'] !== null) {
                $q->where('pr.audit_status', (int)$p['audit_status']);
            }
            if (isset($p['status']) && $p['status'] !== '' && $p['status'] !== null) {
                $q->where('pr.status', (int)$p['status']);
            }
            if (isset($p['role']) && $p['role'] !== '' && $p['role'] !== null) {
                $q->where('pr.role', (int)$p['role']);
            }
            if (isset($p['level']) && $p['level'] !== '' && $p['level'] !== null) {
                $q->where('pr.level', (int)$p['level']);
            }
            if (isset($p['mer_id']) && $p['mer_id'] !== '' && $p['mer_id'] !== null) {
                $q->where('pr.mer_id', (int)$p['mer_id']);
            }
            $kw = trim((string)($p['keyword'] ?? ''));
            if ($kw !== '') {
                $q->where(function ($sub) use ($kw) {
                    $sub->where('u.nickname', 'like', '%' . $kw . '%')
                        ->whereOr('u.phone', 'like', '%' . $kw . '%')
                        ->whereOr('pr.promoter_id', (int)$kw);
                });
            }
            return $q;
        };

        try {
            $total = (int)$build()->count();
            [$sort, $dir] = $orderBy;
            $rows = $build()
                ->field('pr.*,u.nickname user_nickname,u.phone user_phone,u.avatar user_avatar,u.status user_status')
                ->order('pr.' . $sort . ' ' . $dir . ',pr.promoter_id desc')
                ->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '推广员数据暂不可用');
        }

        // 分状态计数（不受 audit_status 过滤影响，供前端 tab 角标）
        $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'active' => 0, 'frozen' => 0];
        try {
            $base = Db::name('meishida_promoter');
            $counts = [
                'pending' => (int)(clone $base)->where('audit_status', 0)->count(),
                'approved' => (int)(clone $base)->where('audit_status', 1)->count(),
                'rejected' => (int)(clone $base)->where('audit_status', 2)->count(),
                'active' => (int)(clone $base)->where('status', 1)->count(),
                'frozen' => (int)(clone $base)->where('status', 0)->count(),
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'promoter_tab_counts_unavailable';
        }

        $list = [];
        foreach ($rows as $r) {
            $auditStatus = (int)$r['audit_status'];
            $status = (int)$r['status'];
            $list[] = [
                'promoter_id' => (int)$r['promoter_id'],
                'uid' => (int)$r['uid'],
                'user_nickname' => (string)($r['user_nickname'] ?? ''),
                'user_phone' => V6RestSupport::maskPhone($r['user_phone'] ?? ''),
                'user_avatar' => (string)($r['user_avatar'] ?? ''),
                'user_status' => V6RestSupport::intOrNull($r['user_status'] ?? null),
                'role' => (int)$r['role'],
                'role_text' => V6RestSupport::enumText(self::PROMOTER_ROLE_TEXT, $r['role']),
                'level' => (int)$r['level'],
                'level_text' => V6RestSupport::enumText(self::PROMOTER_LEVEL_TEXT, $r['level']),
                'parent_uid' => (int)$r['parent_uid'],
                'mer_id' => (int)$r['mer_id'],
                'status' => $status,
                'status_text' => V6RestSupport::enumText(self::PROMOTER_STATUS_TEXT, $status),
                'audit_status' => $auditStatus,
                'audit_status_text' => V6RestSupport::enumText(self::AUDIT_STATUS_TEXT, $auditStatus),
                'audit_remark' => (string)($r['audit_remark'] ?? ''),
                'audit_uid' => (int)($r['audit_uid'] ?? 0),
                'audit_time' => V6RestSupport::dt($r['audit_time'] ?? null),
                'open_time' => V6RestSupport::dt($r['open_time'] ?? null),
                'upgrade_time' => V6RestSupport::dt($r['upgrade_time'] ?? null),
                'create_time' => V6RestSupport::dt($r['create_time'] ?? null),
            ];
        }

        return V6RestSupport::ok(V6Support::pageEnvelope($list, $total, $page, $pageSize, [
            'summary' => $counts,
        ]), $degraded);
    }

    // ==================================================================
    // ③ 分销员（职人）申请列表
    // ==================================================================

    /** GET market/distributor/list?status=&apply_type=&region_level=&keyword=&page=&pageSize= */
    public function distributorList(array $p, int $page, int $pageSize, array $orderBy): array
    {
        $degraded = [];
        $build = static function () use ($p) {
            $q = Db::name('meishida_distributor_apply')->alias('da')->leftJoin('user u', 'u.uid = da.uid');
            if (isset($p['status']) && $p['status'] !== '' && $p['status'] !== null) {
                $q->where('da.status', (int)$p['status']);
            }
            if (isset($p['apply_type']) && $p['apply_type'] !== '' && $p['apply_type'] !== null) {
                $q->where('da.apply_type', (string)$p['apply_type']);
            }
            if (isset($p['region_level']) && $p['region_level'] !== '' && $p['region_level'] !== null) {
                $q->where('da.region_level', (string)$p['region_level']);
            }
            $kw = trim((string)($p['keyword'] ?? ''));
            if ($kw !== '') {
                $q->where(function ($sub) use ($kw) {
                    $sub->where('da.real_name', 'like', '%' . $kw . '%')
                        ->whereOr('da.mer_name', 'like', '%' . $kw . '%')
                        ->whereOr('da.phone', 'like', '%' . $kw . '%')
                        ->whereOr('u.nickname', 'like', '%' . $kw . '%');
                });
            }
            return $q;
        };

        try {
            $total = (int)$build()->count();
            [$sort, $dir] = $orderBy;
            $rows = $build()
                ->field('da.*,u.nickname user_nickname,u.avatar user_avatar')
                ->order('da.' . $sort . ' ' . $dir . ',da.id desc')
                ->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '分销员申请数据暂不可用');
        }

        $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        try {
            $base = Db::name('meishida_distributor_apply');
            $counts = [
                'pending' => (int)(clone $base)->where('status', 0)->count(),
                'approved' => (int)(clone $base)->where('status', 1)->count(),
                'rejected' => (int)(clone $base)->where('status', 2)->count(),
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'distributor_tab_counts_unavailable';
        }

        $list = [];
        foreach ($rows as $r) {
            $status = (int)$r['status'];
            $list[] = [
                'id' => (int)$r['id'],
                'uid' => (int)$r['uid'],
                'user_nickname' => (string)($r['user_nickname'] ?? ''),
                'user_avatar' => (string)($r['user_avatar'] ?? ''),
                'apply_type' => (string)$r['apply_type'],
                'apply_type_text' => (string)(DistributorApplyRepository::APPLY_TYPE_TEXT[$r['apply_type']] ?? $r['apply_type']),
                'mer_id' => (int)$r['mer_id'],
                'mer_name' => (string)($r['mer_name'] ?? ''),
                'region_level' => (string)($r['region_level'] ?? ''),
                'region_level_text' => (string)(DistributorApplyRepository::REGION_LEVEL_TEXT[$r['region_level'] ?? ''] ?? ''),
                'region_name' => (string)($r['region_name'] ?? ''),
                // 个人敏感信息：姓名/手机/微信一律脱敏
                'real_name' => V6RestSupport::maskName($r['real_name'] ?? ''),
                'phone' => V6RestSupport::maskPhone($r['phone'] ?? ''),
                'wechat' => V6RestSupport::maskWechat($r['wechat'] ?? ''),
                'message' => (string)($r['message'] ?? ''),
                'status' => $status,
                'status_text' => V6RestSupport::enumText(self::DISTRIBUTOR_STATUS_TEXT, $status),
                'fail_msg' => (string)($r['fail_msg'] ?? ''),
                'audit_uid' => (int)($r['audit_uid'] ?? 0),
                'audit_time' => V6RestSupport::dt($r['audit_time'] ?? null),
                'create_time' => V6RestSupport::dt($r['create_time'] ?? null),
            ];
        }

        return V6RestSupport::ok(V6Support::pageEnvelope($list, $total, $page, $pageSize, [
            'summary' => $counts,
        ]), $degraded);
    }

    /**
     * POST market/distributor/audit（通过 / 驳回）
     * 复用 DistributorApplyRepository::adminAudit；幂等 + 行锁事务 + 审计必落。
     */
    public function distributorAudit(array $p, array $admin, int $adminId): array
    {
        $id = (int)($p['id'] ?? 0);
        $action = (string)($p['action'] ?? '');
        $reason = trim((string)($p['reason'] ?? ''));

        if ($id <= 0) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', '请选择要审核的分销员申请', [], 'id');
        }
        if (!in_array($action, ['approve', 'reject'], true)) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', 'action 只能是 approve 或 reject', [], 'action');
        }
        if ($action === 'reject') {
            if ($reason === '') {
                return V6RestSupport::fail(400, 'REASON_REQUIRED', '驳回必须填写原因', [], 'reason');
            }
            if (mb_strlen($reason) < 2 || mb_strlen($reason) > 200) {
                return V6RestSupport::fail(400, 'PARAM_INVALID', '驳回原因需 2~200 字', [], 'reason');
            }
        } else {
            $reason = '';
        }

        $after = $action === 'reject' ? 2 : 1;
        $opCode = 'market.distributor.audit.' . ($action === 'reject' ? 'reject' : 'approve');
        $params = ['id' => $id, 'action' => $action, 'reason' => $reason];
        $meta = [
            'operator_type' => 'platform_admin',
            'operator_id' => $adminId,
            'mer_id' => 0,
        ];
        $ctx = V6RestSupport::auditCtx($admin, $adminId);

        $res = V6WriteSupport::run($opCode, 'platform', $params, $meta, function () use ($id, $action, $after, $reason, $opCode, $ctx, $adminId) {
            return Db::transaction(function () use ($id, $action, $after, $reason, $opCode, $ctx, $adminId) {
                $row = Db::name('meishida_distributor_apply')->where('id', $id)->lock(true)->find();
                if (!$row) {
                    throw new V6WriteException(404, 'APPLY_NOT_FOUND', '分销员申请不存在', ['id' => $id]);
                }
                $before = (int)$row['status'];
                if ($before !== 0) {
                    throw new V6WriteException(409, 'STATE_CONFLICT',
                        '该申请当前状态为「' . V6RestSupport::enumText(self::DISTRIBUTOR_STATUS_TEXT, $before) . '」，仅"审核中"可审',
                        ['id' => $id, 'current_status' => $before]);
                }
                try {
                    /** @var DistributorApplyRepository $repo */
                    $repo = app()->make(DistributorApplyRepository::class);
                    $repo->adminAudit($adminId, $id, $after, $reason);
                } catch (\think\exception\ValidateException $e) {
                    throw new V6WriteException(409, 'STATE_CONFLICT', $e->getMessage(), ['id' => $id]);
                }
                $uid = (int)$row['uid'];
                $ok = V6RestSupport::audit($opCode, $ctx, [
                    'target' => ['type' => 'meishida_distributor_apply', 'id' => $id, 'sn' => (string)$id],
                    'before' => ['status' => $before, 'status_text' => self::DISTRIBUTOR_STATUS_TEXT[$before] ?? '', 'uid' => $uid],
                    'after' => [
                        'status' => $after,
                        'status_text' => self::DISTRIBUTOR_STATUS_TEXT[$after] ?? '',
                        'audit_remark' => $action === 'reject' ? $reason : '',
                        'uid' => $uid,
                    ],
                    'remark' => $action === 'reject'
                        ? ('分销员申请驳回（#' . $id . '）：' . $reason)
                        : ('分销员申请审核通过（#' . $id . '）'),
                    'result' => 1,
                ]);
                if (!$ok) {
                    throw new V6WriteException(500, 'AUDIT_WRITE_FAILED', '审计写入失败，已回滚本次审核，请稍后重试');
                }
                return ['data' => [
                    'id' => $id,
                    'uid' => $uid,
                    'action' => $action,
                    'status' => $after,
                    'status_text' => self::DISTRIBUTOR_STATUS_TEXT[$after] ?? '',
                    'fail_msg' => $action === 'reject' ? $reason : '',
                    'audited_at' => date('Y-m-d H:i:s'),
                ]];
            });
        });

        return ['write' => true, 'http' => (int)$res['http'], 'body' => (array)$res['body'], 'replayed' => (bool)$res['replayed']];
    }

    // ==================================================================
    // ④ 采购大厅供应审核
    // ==================================================================

    /** GET market/supply/list?status=&supplier_id=&mer_id=&category_id=&sample_flag=&keyword=&page=&pageSize= */
    public function supplyList(array $p, int $page, int $pageSize, array $orderBy): array
    {
        $degraded = [];
        $build = static function () use ($p) {
            $q = Db::name('meishida_market_supply')->alias('s')->where('s.is_del', 0);
            if (isset($p['status']) && $p['status'] !== '' && $p['status'] !== null) {
                $q->where('s.status', (int)$p['status']);
            }
            if (isset($p['supplier_id']) && $p['supplier_id'] !== '' && $p['supplier_id'] !== null) {
                $q->where('s.supplier_id', (int)$p['supplier_id']);
            }
            if (isset($p['mer_id']) && $p['mer_id'] !== '' && $p['mer_id'] !== null) {
                $q->where('s.mer_id', (int)$p['mer_id']);
            }
            if (isset($p['category_id']) && $p['category_id'] !== '' && $p['category_id'] !== null) {
                $q->where('s.category_id', (int)$p['category_id']);
            }
            if (isset($p['sample_flag']) && $p['sample_flag'] !== '' && $p['sample_flag'] !== null) {
                $q->where('s.sample_flag', (int)$p['sample_flag']);
            }
            $kw = trim((string)($p['keyword'] ?? ''));
            if ($kw !== '') {
                $q->where(function ($sub) use ($kw) {
                    $sub->where('s.title', 'like', '%' . $kw . '%')
                        ->whereOr('s.origin', 'like', '%' . $kw . '%')
                        ->whereOr('s.contact_name', 'like', '%' . $kw . '%');
                });
            }
            return $q;
        };

        try {
            $total = (int)$build()->count();
            [$sort, $dir] = $orderBy;
            $rows = $build()
                ->leftJoin('meishida_market_supplier sp', 'sp.supplier_id = s.supplier_id')
                ->field('s.*,sp.company supplier_company,sp.phone supplier_phone,sp.score supplier_score,'
                    . 'sp.supplier_type supplier_type,sp.status supplier_status')
                ->order('s.' . $sort . ' ' . $dir . ',s.supply_id desc')
                ->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            return V6RestSupport::fail(503, 'DEPENDENCY_UNAVAILABLE', '供应大厅数据暂不可用');
        }

        $counts = ['pending' => 0, 'on_sale' => 0, 'offline' => 0, 'rejected' => 0, 'expired' => 0];
        try {
            $base = Db::name('meishida_market_supply')->where('is_del', 0);
            $counts = [
                'pending' => (int)(clone $base)->where('status', 0)->count(),
                'on_sale' => (int)(clone $base)->where('status', 1)->count(),
                'offline' => (int)(clone $base)->where('status', 2)->count(),
                'rejected' => (int)(clone $base)->where('status', 3)->count(),
                'expired' => (int)(clone $base)->where('status', 4)->count(),
            ];
        } catch (\Throwable $e) {
            $degraded[] = 'supply_tab_counts_unavailable';
        }

        // 类目名（最多 1 次查询）
        $catNames = [];
        $catIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'category_id')))));
        if ($catIds) {
            try {
                $catNames = Db::name('meishida_market_category')->whereIn('category_id', $catIds)
                    ->column('name', 'category_id');
            } catch (\Throwable $e) {
                $degraded[] = 'supply_category_unavailable';
            }
        }

        $list = [];
        foreach ($rows as $r) {
            $status = (int)$r['status'];
            $images = V6Support::images($r['images'] ?? '');
            $tiers = [];
            if (!empty($r['price_tiers_json'])) {
                $t = json_decode((string)$r['price_tiers_json'], true);
                if (is_array($t)) $tiers = $t;
            }
            $list[] = [
                'supply_id' => (int)$r['supply_id'],
                'supplier_id' => (int)$r['supplier_id'],
                'supplier_company' => (string)($r['supplier_company'] ?? ''),
                'supplier_phone' => V6RestSupport::maskPhone($r['supplier_phone'] ?? ''),
                'supplier_score' => V6RestSupport::moneyOrNull($r['supplier_score'] ?? null),
                'supplier_status' => V6RestSupport::intOrNull($r['supplier_status'] ?? null),
                'uid' => (int)$r['uid'],
                'mer_id' => (int)$r['mer_id'],
                'title' => (string)$r['title'],
                'category_id' => (int)$r['category_id'],
                'category_name' => (string)($catNames[(int)$r['category_id']] ?? ''),
                'market_path' => (string)($r['market_path'] ?? ''),
                'spec' => (string)($r['spec'] ?? ''),
                'supply_qty' => V6RestSupport::floatOrNull($r['supply_qty']),
                'unit' => (string)($r['unit'] ?? ''),
                'moq' => V6RestSupport::floatOrNull($r['moq']),
                'base_price' => V6RestSupport::moneyOrNull($r['base_price']),
                'price_tiers' => $tiers,
                'price_tier_count' => count($tiers),
                'origin' => (string)($r['origin'] ?? ''),
                'ship_from' => (string)($r['ship_from'] ?? ''),
                'cold_chain' => (string)($r['cold_chain'] ?? ''),
                'invoice_type' => (int)$r['invoice_type'],
                'invoice_type_text' => V6RestSupport::enumText(self::INVOICE_TYPE_TEXT, $r['invoice_type']),
                'delivery_days' => V6RestSupport::intOrNull($r['delivery_days']),
                'sample_flag' => (int)$r['sample_flag'],
                'valid_until' => V6RestSupport::dt($r['valid_until'] ?? null),
                'contact_name' => V6RestSupport::maskName($r['contact_name'] ?? ''),
                'phone' => V6RestSupport::maskPhone($r['phone'] ?? ''),
                'images' => $images,
                'remark' => (string)($r['remark'] ?? ''),
                'is_framework' => (int)$r['is_framework'],
                'status' => $status,
                'status_text' => V6RestSupport::enumText(self::SUPPLY_STATUS_TEXT, $status),
                'audit_remark' => (string)($r['audit_remark'] ?? ''),
                'view_count' => V6RestSupport::intOrNull($r['view_count']),
                'quote_count' => V6RestSupport::intOrNull($r['quote_count']),
                // create_time 是 int 秒（生产已核），统一转北京时间字符串
                'create_time' => V6RestSupport::dt($r['create_time'] ?? null),
                'update_time' => V6RestSupport::dt($r['update_time'] ?? null),
            ];
        }

        return V6RestSupport::ok(V6Support::pageEnvelope($list, $total, $page, $pageSize, [
            'summary' => $counts,
        ]), $degraded);
    }

    /**
     * POST market/supply/audit
     * body: supply_id=必填 action=approve|reject reason=驳回必填(2~200字) request_id=幂等键(可选)
     * 语义：仅 status=0（待审核）可审；approve→1 在售；reject→3 已驳回 + audit_remark=原因。
     * 幂等：同 request_id/同参数重放 → 原样返回首次结果；同幂等键不同参数 → 409。
     */
    public function supplyAudit(array $p, array $admin, int $adminId): array
    {
        $supplyId = (int)($p['supply_id'] ?? 0);
        $action = (string)($p['action'] ?? '');
        $reason = trim((string)($p['reason'] ?? ''));

        if ($supplyId <= 0) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', '请选择要审核的供应单', [], 'supply_id');
        }
        if (!in_array($action, ['approve', 'reject'], true)) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', 'action 只能是 approve 或 reject', [], 'action');
        }
        if ($action === 'reject') {
            if ($reason === '') {
                return V6RestSupport::fail(400, 'REASON_REQUIRED', '驳回必须填写原因', [], 'reason');
            }
            if (mb_strlen($reason) < 2 || mb_strlen($reason) > 200) {
                return V6RestSupport::fail(400, 'PARAM_INVALID', '驳回原因需 2~200 字', [], 'reason');
            }
        } else {
            $reason = '';
        }

        $opCode = 'market.supply.audit.' . ($action === 'reject' ? 'reject' : 'approve');
        $params = ['supply_id' => $supplyId, 'action' => $action, 'reason' => $reason];
        $meta = [
            'operator_type' => 'platform_admin',
            'operator_id' => $adminId,
            'mer_id' => 0,
        ];
        $ctx = V6RestSupport::auditCtx($admin, $adminId);

        $res = V6WriteSupport::run($opCode, 'platform', $params, $meta, function () use ($supplyId, $action, $reason, $opCode, $ctx) {
            return Db::transaction(function () use ($supplyId, $action, $reason, $opCode, $ctx) {
                $row = Db::name('meishida_market_supply')->where('supply_id', $supplyId)->lock(true)->find();
                if (!$row || (int)$row['is_del'] === 1) {
                    throw new V6WriteException(404, 'SUPPLY_NOT_FOUND', '供应单不存在或已删除', ['supply_id' => $supplyId]);
                }
                $before = (int)$row['status'];
                if ($before !== 0) {
                    throw new V6WriteException(409, 'STATE_CONFLICT',
                        '该供应单当前状态为「' . V6RestSupport::enumText(self::SUPPLY_STATUS_TEXT, $before) . '」，仅"待审核"可审',
                        ['supply_id' => $supplyId, 'current_status' => $before]);
                }
                $after = $action === 'reject' ? 3 : 1;
                $now = time();
                Db::name('meishida_market_supply')->where('supply_id', $supplyId)->update([
                    'status' => $after,
                    'audit_remark' => $action === 'reject' ? $reason : '',
                    'update_time' => $now,
                ]);
                // 审计必落（失败 → 回滚整个事务）
                $ok = V6RestSupport::audit($opCode, $ctx, [
                    'target' => ['type' => 'market_supply', 'id' => $supplyId, 'sn' => (string)$supplyId],
                    'before' => ['status' => $before, 'status_text' => self::SUPPLY_STATUS_TEXT[$before] ?? ''],
                    'after' => ['status' => $after, 'status_text' => self::SUPPLY_STATUS_TEXT[$after] ?? ''],
                    'remark' => $action === 'reject'
                        ? ('采购供应驳回（#' . $supplyId . '）：' . $reason)
                        : ('采购供应审核通过（#' . $supplyId . '）'),
                    'result' => 1,
                ]);
                if (!$ok) {
                    throw new V6WriteException(500, 'AUDIT_WRITE_FAILED', '审计写入失败，已回滚本次审核，请稍后重试');
                }
                return ['data' => [
                    'supply_id' => $supplyId,
                    'action' => $action,
                    'status' => $after,
                    'status_text' => self::SUPPLY_STATUS_TEXT[$after] ?? '',
                    'audit_remark' => $action === 'reject' ? $reason : '',
                    'audited_at' => date('Y-m-d H:i:s'),
                ]];
            });
        });

        return ['write' => true, 'http' => (int)$res['http'], 'body' => (array)$res['body'], 'replayed' => (bool)$res['replayed']];
    }

    // ==================================================================
    // ⑤ 拿样 / 限购活动列表
    // ==================================================================

    /** GET market/activity/list?type=sample|limit|all&status=&audit_status=&mer_id=&keyword=&page=&pageSize= */
    public function activityList(array $p, int $page, int $pageSize): array
    {
        $type = (string)($p['type'] ?? 'all');
        if (!in_array($type, ['all', 'sample', 'limit'], true)) {
            return V6RestSupport::fail(400, 'PARAM_INVALID', 'type 只能是 all、sample 或 limit', [], 'type');
        }
        $degraded = [];
        $rows = [];
        $counts = ['sample' => 0, 'limit' => 0, 'total' => 0];

        if ($type === 'all' || $type === 'sample') {
            try {
                $q = Db::name('meishida_sample_activity')->alias('a')->where('a.is_del', 0);
                if (isset($p['status']) && $p['status'] !== '' && $p['status'] !== null) {
                    $q->where('a.status', (int)$p['status']);
                }
                if (isset($p['audit_status']) && $p['audit_status'] !== '' && $p['audit_status'] !== null) {
                    $q->where('a.audit_status', (int)$p['audit_status']);
                }
                if (isset($p['mer_id']) && $p['mer_id'] !== '' && $p['mer_id'] !== null) {
                    $q->where('a.mer_id', (int)$p['mer_id']);
                }
                $kw = trim((string)($p['keyword'] ?? ''));
                if ($kw !== '') {
                    $q->where('a.product_id', (int)$kw);
                }
                $counts['sample'] = (int)$q->count();
                $sample = $q->leftJoin('store_product p', 'p.product_id = a.product_id')
                    ->leftJoin('merchant m', 'm.mer_id = a.mer_id')
                    ->field('a.*,p.store_name,p.image product_image,m.mer_name')
                    ->order('a.sample_activity_id desc')->limit(500)->select()->toArray();
                foreach ($sample as $r) {
                    $rows[] = $this->normalizeSample($r);
                }
            } catch (\Throwable $e) {
                $degraded[] = 'sample_activity_unavailable';
            }
        }

        if ($type === 'all' || $type === 'limit') {
            try {
                $q = Db::name('meishida_purchase_limit')->alias('l');
                if (isset($p['status']) && $p['status'] !== '' && $p['status'] !== null) {
                    $q->where('l.status', (int)$p['status']);
                }
                if (isset($p['mer_id']) && $p['mer_id'] !== '' && $p['mer_id'] !== null) {
                    $q->where('l.mer_id', (int)$p['mer_id']);
                }
                $kw = trim((string)($p['keyword'] ?? ''));
                if ($kw !== '') {
                    $q->where('l.product_id', (int)$kw);
                }
                $counts['limit'] = (int)$q->count();
                $limits = $q->leftJoin('store_product p', 'p.product_id = l.product_id')
                    ->leftJoin('merchant m', 'm.mer_id = l.mer_id')
                    ->field('l.*,p.store_name,p.image product_image,m.mer_name')
                    ->order('l.limit_id desc')->limit(500)->select()->toArray();
                foreach ($limits as $r) {
                    $rows[] = $this->normalizeLimit($r);
                }
            } catch (\Throwable $e) {
                $degraded[] = 'purchase_limit_unavailable';
            }
        }

        // 合并排序（create_time desc，空值垫底），再切片
        usort($rows, static function ($a, $b) {
            $ta = $a['_ts'] ?? 0;
            $tb = $b['_ts'] ?? 0;
            if ($ta === $tb) return ($b['id'] ?? 0) <=> ($a['id'] ?? 0);
            return $tb <=> $ta;
        });
        $counts['total'] = $counts['sample'] + $counts['limit'];
        if ($counts['total'] > 1000) {
            $degraded[] = 'activity_merge_capped_1000';
        }
        $offset = max(0, ($page - 1) * $pageSize);
        $slice = array_slice($rows, $offset, $pageSize);
        foreach ($slice as &$one) {
            unset($one['_ts']);
        }
        unset($one);

        return V6RestSupport::ok(V6Support::pageEnvelope($slice, $counts['total'], $page, $pageSize, [
            'summary' => $counts,
        ]), $degraded);
    }

    /** 拿样活动归一 */
    private function normalizeSample(array $r): array
    {
        $status = (int)$r['status'];
        $audit = (int)$r['audit_status'];
        $ts = V6RestSupport::tsOrNull($r['create_time'] ?? null) ?? 0;
        return [
            'activity_type' => 'sample',
            'activity_type_text' => '拿样活动',
            'id' => (int)$r['sample_activity_id'],
            'product_id' => (int)$r['product_id'],
            'sample_product_id' => (int)$r['sample_product_id'],
            'product_name' => (string)($r['store_name'] ?? ''),
            'product_image' => (string)($r['product_image'] ?? ''),
            'sku' => (string)($r['sku_unique'] ?? ''),
            'mer_id' => (int)$r['mer_id'],
            'mer_name' => (string)($r['mer_name'] ?? ''),
            'price' => V6RestSupport::moneyOrNull($r['sample_price'] ?? null),
            'free_shipping' => (int)($r['free_shipping'] ?? 0),
            'quota_per_user' => V6RestSupport::intOrNull($r['quota_per_user'] ?? null),
            'monthly_limit' => V6RestSupport::intOrNull($r['monthly_limit'] ?? null),
            'stock' => V6RestSupport::intOrNull($r['stock'] ?? null),
            'sold_count' => V6RestSupport::intOrNull($r['sold_count'] ?? null),
            'max_count' => null,
            'once_max_count' => null,
            'period_type' => null,
            'period_type_text' => null,
            'start_time' => V6RestSupport::dt($r['start_time'] ?? null),
            'end_time' => V6RestSupport::dt($r['end_time'] ?? null),
            'status' => $status,
            'status_text' => V6RestSupport::enumText(self::SAMPLE_STATUS_TEXT, $status),
            'audit_status' => $audit,
            'audit_status_text' => V6RestSupport::enumText(self::SAMPLE_AUDIT_TEXT, $audit),
            'audit_remark' => (string)($r['audit_remark'] ?? ''),
            'create_time' => V6RestSupport::dt($r['create_time'] ?? null),
            '_ts' => $ts,
        ];
    }

    /** 限购规则归一 */
    private function normalizeLimit(array $r): array
    {
        $status = (int)$r['status'];
        $period = (string)($r['period_type'] ?? '');
        $ts = V6RestSupport::tsOrNull($r['create_time'] ?? null) ?? 0;
        return [
            'activity_type' => 'limit',
            'activity_type_text' => '限购规则',
            'id' => (int)$r['limit_id'],
            'product_id' => (int)$r['product_id'],
            'sample_product_id' => null,
            'product_name' => (string)($r['store_name'] ?? ''),
            'product_image' => (string)($r['product_image'] ?? ''),
            'sku' => (string)($r['sku'] ?? ''),
            'mer_id' => (int)$r['mer_id'],
            'mer_name' => (string)($r['mer_name'] ?? ''),
            'price' => null,
            'free_shipping' => null,
            'quota_per_user' => null,
            'monthly_limit' => null,
            'stock' => null,
            'sold_count' => null,
            'max_count' => V6RestSupport::intOrNull($r['max_count'] ?? null),
            'once_max_count' => V6RestSupport::intOrNull($r['once_max_count'] ?? null),
            'period_type' => $period,
            'period_type_text' => V6RestSupport::enumText(self::LIMIT_PERIOD_TEXT, $period),
            'start_time' => V6RestSupport::dt($r['start_time'] ?? null),
            'end_time' => V6RestSupport::dt($r['end_time'] ?? null),
            'status' => $status,
            'status_text' => V6RestSupport::enumText(self::LIMIT_STATUS_TEXT, $status),
            'audit_status' => null,
            'audit_status_text' => null,
            'audit_remark' => null,
            'create_time' => V6RestSupport::dt($r['create_time'] ?? null),
            '_ts' => $ts,
        ];
    }
}
