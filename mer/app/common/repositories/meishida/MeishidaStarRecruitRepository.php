<?php
// +----------------------------------------------------------------------
// | 每食达：达人广场 · 招募闭环（刀2+刀3 一次到位）
// | 链路：商户发招募(status0) → 平台审核(1) → 达人报名 → 商户选中(2) → 商户录成交 → 平台确认入账(3)
// |       → 达人账单可见；异常可冲回
// | 口径：
// |   merchant 身份 = meishida_merchant_staff(uid, mer_id, role=1, is_del=0)
// |   达人身份 = meishida_star_apply(status=1) 且未被停用
// |   佣金 = deal_amount × commission_rate（下单时快照），入 meishida_role_income(role_key=star)
// |   D4：对外只展示档位，不露精确金额
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\IdentityConflictGuard;
use think\exception\ValidateException;
use think\facade\Db;

class MeishidaStarRecruitRepository
{
    const RECRUIT = 'meishida_star_recruit';
    const APPLY = 'meishida_star_recruit_apply';
    const DEAL = 'meishida_star_deal';
    const STAR = 'meishida_star_apply';
    const STAFF = 'meishida_merchant_staff';
    const ACCOUNT = 'meishida_role_income';
    const LOG = 'meishida_role_income_log';

    const RECRUIT_STATUS = [0 => '待审核', 1 => '招募中', 2 => '已选定', 3 => '已成交', 4 => '已关闭', 5 => '已驳回'];
    const APPLY_STATUS = [0 => '待选', 1 => '已选中', 2 => '未选中', 3 => '已成交'];
    const DEAL_STATUS = [0 => '待平台确认', 1 => '已入账', 2 => '已冲回'];

    // ==================== 商户端 ====================

    /** 商户：发招募 */
    public function publish(int $uid, array $d): array
    {
        $merId = $this->requireMerchant($uid);
        $title = mb_substr(trim((string)($d['title'] ?? '')), 0, 64);
        if ($title === '') throw new ValidateException('请填写招募标题');
        $requirement = mb_substr(trim((string)($d['requirement'] ?? '')), 0, 2000);
        if (mb_strlen($requirement) < 10) throw new ValidateException('请写清推广要求（至少 10 个字）');
        $rate = (float)($d['commission_rate'] ?? 0);
        if ($rate <= 0 || $rate > 0.3) throw new ValidateException('佣金比例需在 0–30% 之间');
        $budgetMin = max(0, (float)($d['budget_min'] ?? 0));
        $budgetMax = max($budgetMin, (float)($d['budget_max'] ?? 0));
        $deadline = trim((string)($d['deadline'] ?? ''));
        if ($deadline !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) $deadline = null;
        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name(self::RECRUIT)->insertGetId([
            'mer_id' => $merId,
            'title' => $title,
            'category_path' => mb_substr(trim((string)($d['category_path'] ?? '')), 0, 255),
            'requirement' => $requirement,
            'budget_min' => $budgetMin,
            'budget_max' => $budgetMax,
            'commission_rate' => $rate,
            'deadline' => $deadline ?: null,
            'region_code' => mb_substr(trim((string)($d['region_code'] ?? '')), 0, 12),
            'status' => 0,
            'create_time' => $now,
            'update_time' => $now,
            'is_del' => 0,
        ]);
        return ['id' => $id, 'status' => 0, 'status_text' => '待审核'];
    }

    /** 商户：我的招募 */
    public function merchantList(int $uid, int $page, int $limit): array
    {
        $merId = $this->requireMerchant($uid);
        return $this->paged(self::RECRUIT, ['mer_id' => $merId], $page, $limit, function ($rows) {
            return array_map(function ($r) {
                $r['status_text'] = self::RECRUIT_STATUS[(int)$r['status']] ?? '';
                $r['commission_rate_text'] = $this->rateText($r['commission_rate']);
                return $r;
            }, $rows);
        });
    }

    /** 商户：关闭招募 */
    public function close(int $uid, int $id): array
    {
        $merId = $this->requireMerchant($uid);
        $row = Db::name(self::RECRUIT)->where('id', $id)->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('招募不存在');
        if (in_array((int)$row['status'], [3], true)) throw new ValidateException('已成交的招募不能关闭');
        Db::name(self::RECRUIT)->where('id', $id)->update(['status' => 4, 'update_time' => date('Y-m-d H:i:s')]);
        return ['id' => $id, 'status' => 4];
    }

    /** 商户：某招募的报名列表 */
    public function applyList(int $uid, int $recruitId): array
    {
        $merId = $this->requireMerchant($uid);
        $recruit = Db::name(self::RECRUIT)->where('id', $recruitId)->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$recruit) throw new ValidateException('招募不存在');
        $rows = Db::name(self::APPLY)->where('recruit_id', $recruitId)->order('id desc')->select()->toArray();
        if (!$rows) return ['list' => [], 'recruit' => $this->recruitOut($recruit)];
        $uids = array_map('intval', array_column($rows, 'star_uid'));
        $stars = Db::name(self::STAR)->whereIn('uid', $uids)->column('star_no,region_name,categories,fans_count,level', 'uid');
        $users = Db::name('user')->whereIn('uid', $uids)->column('nickname,avatar', 'uid');
        $list = [];
        foreach ($rows as $r) {
            $su = (int)$r['star_uid'];
            $st = $stars[$su] ?? [];
            $us = $users[$su] ?? [];
            $list[] = [
                'id' => (int)$r['id'],
                'star_uid' => $su,
                'nickname' => (string)($us['nickname'] ?? '达人' . $su),
                'avatar' => (string)($us['avatar'] ?? ''),
                'star_no' => (string)($st['star_no'] ?? ''),
                'region_name' => (string)($st['region_name'] ?? ''),
                'categories' => $this->decode($st['categories'] ?? null),
                'fans_count' => (int)($st['fans_count'] ?? 0),
                'level' => (int)($st['level'] ?? 1),
                'message' => (string)$r['message'],
                'status' => (int)$r['status'],
                'status_text' => self::APPLY_STATUS[(int)$r['status']] ?? '',
                'create_time' => $r['create_time'],
            ];
        }
        return ['list' => $list, 'recruit' => $this->recruitOut($recruit)];
    }

    /** 商户：选中达人 */
    public function select(int $uid, int $recruitId, int $applyId): array
    {
        $merId = $this->requireMerchant($uid);
        $recruit = Db::name(self::RECRUIT)->where('id', $recruitId)->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$recruit) throw new ValidateException('招募不存在');
        if ((int)$recruit['status'] !== 1) throw new ValidateException('当前招募状态不能选人');
        $apply = Db::name(self::APPLY)->where('id', $applyId)->where('recruit_id', $recruitId)->find();
        if (!$apply) throw new ValidateException('报名不存在');
        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($recruitId, $applyId, $now) {
            Db::name(self::APPLY)->where('recruit_id', $recruitId)->where('status', 0)
                ->update(['status' => 2, 'update_time' => $now]);
            Db::name(self::APPLY)->where('id', $applyId)->update(['status' => 1, 'update_time' => $now]);
            Db::name(self::RECRUIT)->where('id', $recruitId)->update(['status' => 2, 'update_time' => $now]);
        });
        return ['recruit_id' => $recruitId, 'apply_id' => $applyId, 'status' => 2];
    }

    /** 商户：录入成交（待平台确认） */
    public function createDeal(int $uid, array $d): array
    {
        $merId = $this->requireMerchant($uid);
        $recruitId = (int)($d['recruit_id'] ?? 0);
        $applyId = (int)($d['apply_id'] ?? 0);
        $amount = (float)($d['deal_amount'] ?? 0);
        if ($recruitId <= 0 || $applyId <= 0) throw new ValidateException('缺少招募或报名ID');
        if ($amount <= 0) throw new ValidateException('请填写成交金额');
        $recruit = Db::name(self::RECRUIT)->where('id', $recruitId)->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$recruit) throw new ValidateException('招募不存在');
        $apply = Db::name(self::APPLY)->where('id', $applyId)->where('recruit_id', $recruitId)->where('status', 1)->find();
        if (!$apply) throw new ValidateException('该达人尚未被选中');
        $exists = Db::name(self::DEAL)->where('recruit_id', $recruitId)->where('status', '<>', 2)->find();
        if ($exists) throw new ValidateException('该招募已有成交记录，请勿重复提交');
        $proof = $d['proof_images'] ?? [];
        if (is_string($proof)) { $tmp = json_decode($proof, true); $proof = is_array($tmp) ? $tmp : [$proof]; }
        $proof = array_values(array_filter(array_map(function ($x) { return trim((string)$x); }, (array)$proof)));
        if (!$proof) throw new ValidateException('请上传成交凭证');
        $rate = (float)$recruit['commission_rate'];
        $commission = round($amount * $rate, 2);
        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name(self::DEAL)->insertGetId([
            'recruit_id' => $recruitId,
            'apply_id' => $applyId,
            'star_uid' => (int)$apply['star_uid'],
            'mer_id' => $merId,
            'deal_amount' => $amount,
            'proof_images' => json_encode($proof, JSON_UNESCAPED_UNICODE),
            'commission_rate' => $rate,
            'commission_amount' => $commission,
            'status' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        return ['id' => $id, 'commission_amount' => $commission, 'status' => 0, 'status_text' => '待平台确认'];
    }

    /** 商户：成交记录（eb_meishida_star_deal 无 is_del 列，paged 第 6 参传 false） */
    public function merchantDeals(int $uid, int $page, int $limit): array
    {
        $merId = $this->requireMerchant($uid);
        return $this->paged(self::DEAL, ['mer_id' => $merId], $page, $limit, function ($rows) {
            $uids = array_map('intval', array_column($rows, 'star_uid'));
            $users = $uids ? Db::name('user')->whereIn('uid', $uids)->column('nickname', 'uid') : [];
            return array_map(function ($r) use ($users) {
                $r['nickname'] = (string)($users[(int)$r['star_uid']] ?? '');
                $r['status_text'] = self::DEAL_STATUS[(int)$r['status']] ?? '';
                return $r;
            }, $rows);
        }, false);
    }

    // ==================== 达人端 ====================

    /** 达人：招募大厅（仅招募中） */
    public function openList(int $uid, int $page, int $limit): array
    {
        $star = $this->starOf($uid);
        $res = $this->paged(self::RECRUIT, ['status' => 1], $page, $limit, function ($rows) use ($uid, $star) {
            $ids = array_map('intval', array_column($rows, 'id'));
            $mine = [];
            if ($star && $ids) {
                $mine = Db::name(self::APPLY)->where('star_uid', $uid)->whereIn('recruit_id', $ids)
                    ->column('recruit_id,status', 'recruit_id');
            }
            $merIds = array_map('intval', array_column($rows, 'mer_id'));
            $mers = $merIds ? Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id') : [];
            return array_map(function ($r) use ($mine, $mers) {
                $out = $this->recruitOut($r);
                $out['mer_name'] = (string)($mers[(int)$r['mer_id']] ?? '商户');
                $mr = $mine[(int)$r['id']] ?? null;
                $out['my_apply_status'] = $mr === null ? -1 : (int)$mr;
                return $out;
            }, $rows);
        });
        $res['is_star'] = $star ? 1 : 0;
        return $res;
    }

    /** 达人：招募详情 */
    public function detail(int $uid, int $id): array
    {
        $r = Db::name(self::RECRUIT)->where('id', $id)->whereIn('status', [1, 2, 3, 4])->where('is_del', 0)->find();
        if (!$r) throw new ValidateException('招募不存在或未开放');
        $out = $this->recruitOut($r);
        $mer = Db::name('merchant')->where('mer_id', (int)$r['mer_id'])->find();
        $out['mer_name'] = (string)($mer['mer_name'] ?? '商户');
        $apply = Db::name(self::APPLY)->where('recruit_id', $id)->where('star_uid', $uid)->find();
        $out['my_apply'] = $apply ? [
            'id' => (int)$apply['id'],
            'status' => (int)$apply['status'],
            'status_text' => self::APPLY_STATUS[(int)$apply['status']] ?? '',
            'message' => (string)$apply['message'],
        ] : null;
        return $out;
    }

    /** 达人：报名 */
    public function apply(int $uid, int $id, string $message): array
    {
        $star = $this->starOf($uid);
        if (!$star) throw new ValidateException('请先完成达人认证');
        $r = Db::name(self::RECRUIT)->where('id', $id)->where('is_del', 0)->find();
        if (!$r) throw new ValidateException('招募不存在');
        if ((int)$r['status'] !== 1) throw new ValidateException('该招募已停止报名');
        if (Db::name(self::APPLY)->where('recruit_id', $id)->where('star_uid', $uid)->find()) {
            throw new ValidateException('你已报名该招募');
        }
        $now = date('Y-m-d H:i:s');
        $aid = (int)Db::name(self::APPLY)->insertGetId([
            'recruit_id' => $id, 'star_uid' => $uid,
            'message' => mb_substr(trim($message), 0, 500),
            'status' => 0, 'create_time' => $now, 'update_time' => $now,
        ]);
        Db::name(self::RECRUIT)->where('id', $id)->inc('apply_count')->update(['update_time' => $now]);
        return ['apply_id' => $aid, 'status' => 0, 'status_text' => '待选'];
    }

    /** 达人：我的报名 / 我的成交 / 收益 */
    public function myBoard(int $uid): array
    {
        $applies = Db::name(self::APPLY)->where('star_uid', $uid)->order('id desc')->limit(50)->select()->toArray();
        $ids = array_map('intval', array_unique(array_column($applies, 'recruit_id')));
        $recruits = $ids ? Db::name(self::RECRUIT)->whereIn('id', $ids)->column('title,commission_rate,status,deadline', 'id') : [];
        $list = [];
        foreach ($applies as $a) {
            $r = $recruits[(int)$a['recruit_id']] ?? [];
            $list[] = [
                'apply_id' => (int)$a['id'],
                'recruit_id' => (int)$a['recruit_id'],
                'title' => (string)($r['title'] ?? ''),
                'commission_rate_text' => $this->rateText($r['commission_rate'] ?? 0),
                'recruit_status' => (int)($r['status'] ?? 0),
                'apply_status' => (int)$a['status'],
                'apply_status_text' => self::APPLY_STATUS[(int)$a['status']] ?? '',
                'create_time' => $a['create_time'],
            ];
        }
        $deals = Db::name(self::DEAL)->where('star_uid', $uid)->order('id desc')->limit(50)->select()->toArray();
        $deals = array_map(function ($d) {
            $d['status_text'] = self::DEAL_STATUS[(int)$d['status']] ?? '';
            $d['deal_amount_text'] = number_format((float)$d['deal_amount'], 2, '.', '');
            $d['commission_text'] = number_format((float)$d['commission_amount'], 2, '.', '');
            return $d;
        }, $deals);
        $income = Db::name(self::ACCOUNT)->where('uid', $uid)->where('role_key', 'star')->find();
        return [
            'applies' => $list,
            'deals' => $deals,
            'income' => [
                'total' => number_format((float)($income['income_amount'] ?? 0), 2, '.', ''),
                'role_name' => (string)($income['role_name'] ?? '达人'),
            ],
            'deal_30d_band' => $this->dealBand((float)Db::name(self::DEAL)->where('star_uid', $uid)->where('status', 1)
                ->where('create_time', '>=', date('Y-m-d H:i:s', strtotime('-30 days')))->sum('deal_amount')),
        ];
    }

    // ==================== 后台 ====================

    public function adminList(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::RECRUIT)->where('is_del', 0);
        if (isset($where['status']) && $where['status'] !== '' && (int)$where['status'] >= 0) $q->where('status', (int)$where['status']);
        if (!empty($where['keyword'])) $q->where('title', 'like', '%' . trim((string)$where['keyword']) . '%');
        $count = (int)$q->count();
        $rows = $q->order('id desc')->page($page, min(50, max(1, $limit)))->select()->toArray();
        $merIds = array_map('intval', array_column($rows, 'mer_id'));
        $mers = $merIds ? Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id') : [];
        $list = array_map(function ($r) use ($mers) {
            $out = $this->recruitOut($r);
            $out['mer_name'] = (string)($mers[(int)$r['mer_id']] ?? '');
            $out['status_text'] = self::RECRUIT_STATUS[(int)$r['status']] ?? '';
            $out['apply_count'] = (int)$r['apply_count'];
            return $out;
        }, $rows);
        return ['list' => $list, 'count' => $count];
    }

    public function audit(int $id, int $status, string $remark): array
    {
        if (!in_array($status, [1, 4, 5], true)) throw new ValidateException('审核状态无效');
        $row = Db::name(self::RECRUIT)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('招募不存在');
        if ((int)$row['status'] !== 0) throw new ValidateException('该招募已审核过');
        Db::name(self::RECRUIT)->where('id', $id)->update([
            'status' => $status, 'audit_uid' => 0, 'audit_remark' => mb_substr(trim($remark), 0, 255),
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['id' => $id, 'status' => $status, 'status_text' => self::RECRUIT_STATUS[$status] ?? ''];
    }

    public function adminDeals(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::DEAL);
        if (isset($where['status']) && $where['status'] !== '' && (int)$where['status'] >= 0) $q->where('status', (int)$where['status']);
        $count = (int)$q->count();
        $rows = $q->order('id desc')->page($page, min(50, max(1, $limit)))->select()->toArray();
        $uids = array_map('intval', array_column($rows, 'star_uid'));
        $users = $uids ? Db::name('user')->whereIn('uid', $uids)->column('nickname', 'uid') : [];
        $rids = array_map('intval', array_column($rows, 'recruit_id'));
        $recruits = $rids ? Db::name(self::RECRUIT)->whereIn('id', $rids)->column('title', 'id') : [];
        $list = array_map(function ($r) use ($users, $recruits) {
            $r['nickname'] = (string)($users[(int)$r['star_uid']] ?? '');
            $r['recruit_title'] = (string)($recruits[(int)$r['recruit_id']] ?? '');
            $r['status_text'] = self::DEAL_STATUS[(int)$r['status']] ?? '';
            $r['proof_images'] = $this->decode($r['proof_images']);
            return $r;
        }, $rows);
        return ['list' => $list, 'count' => $count];
    }

    /**
     * 平台确认成交 → 佣金入账（幂等）
     * 业务唯一键：达人成交没有 order_id，禁止再用 order_id=0 充当幂等键
     * （旧唯一键 uk_order_role=(order_id,role_key) 会让全平台第 2 笔达人成交永久 400）；
     * 统一写 biz_scope=star_deal:{成交ID}，与 role_key/source_type 组成入账流水唯一键。
     */
    public function confirmDeal(int $id, int $adminUid): array
    {
        $d = Db::name(self::DEAL)->where('id', $id)->find();
        if (!$d) throw new ValidateException('成交记录不存在');
        if ((int)$d['status'] === 1) return ['id' => $id, 'status' => 1, 'already' => 1];
        if ((int)$d['status'] === 2) throw new ValidateException('已冲回的成交不能确认');
        $starUid = (int)$d['star_uid'];
        $amount = (float)$d['commission_amount'];
        $bizScope = 'star_deal:' . $id;
        $now = date('Y-m-d H:i:s');
        // B 方案（2026-12-12）兼身份「单笔禁双拿」：达人佣金入账前统一过身份冲突守卫
        // 达人成交无订单号，用 biz_scope=star_deal:{id} 作为本笔业务唯一域；
        // 命中「本笔所属商户的商户侧人员 / 本笔已命中其它平台收益」时不入账并留冲突日志。
        $decision = app()->make(IdentityConflictGuard::class)->judge(
            $starUid,
            0,
            (int)$d['mer_id'],
            IdentityConflictGuard::T_PLATFORM . ':star',
            [
                'biz_scope' => $bizScope,
                'amount' => $amount,
                'source' => 'star_deal',
            ]
        );
        if (empty($decision['allow'])) {
            throw new ValidateException('达人佣金不发：' . (string)$decision['reason']);
        }
        $incomeId = 0;
        try {
            Db::transaction(function () use ($d, $id, $starUid, $amount, $bizScope, $now, $adminUid, &$incomeId) {
                $acc = Db::name(self::ACCOUNT)->where('uid', $starUid)->where('role_key', 'star')->find();
                if ($acc) {
                    Db::name(self::ACCOUNT)->where('id', (int)$acc['id'])
                        ->inc('income_amount', $amount)->update(['update_time' => $now]);
                    $incomeId = (int)$acc['id'];
                } else {
                    $incomeId = (int)Db::name(self::ACCOUNT)->insertGetId([
                        'uid' => $starUid, 'role_key' => 'star', 'role_name' => '达人',
                        'income_amount' => $amount, 'create_time' => $now, 'update_time' => $now,
                    ]);
                }
                Db::name(self::LOG)->insert([
                    'uid' => $starUid, 'role_key' => 'star', 'role_name' => '达人',
                    'amount' => $amount, 'source_type' => 'star_deal', 'source_id' => $id,
                    'biz_scope' => $bizScope,
                    'mer_id' => (int)$d['mer_id'], 'status' => 1,
                    'remark' => '达人招募成交入账：' . number_format($amount, 2, '.', ''),
                    'create_time' => $now, 'update_time' => $now,
                ]);
                Db::name(self::DEAL)->where('id', $id)->update([
                    'status' => 1, 'income_id' => $incomeId, 'confirm_uid' => $adminUid,
                    'confirm_time' => $now, 'update_time' => $now,
                ]);
                Db::name(self::APPLY)->where('id', (int)$d['apply_id'])->update(['status' => 3, 'update_time' => $now]);
                Db::name(self::RECRUIT)->where('id', (int)$d['recruit_id'])->update(['status' => 3, 'update_time' => $now]);
            });
        } catch (\Throwable $e) {
            // 并发双击兜底：唯一键 (biz_scope,role_key,source_type) 冲突 = 另一请求已完成入账，
            // 不再把 400「数据库操作失败」暴露给后台；交易可能已回滚，此时按已确认返回。
            $fresh = Db::name(self::DEAL)->where('id', $id)->find();
            if ($fresh && (int)$fresh['status'] === 1) {
                return ['id' => $id, 'status' => 1, 'already' => 1];
            }
            throw $e;
        }
        return ['id' => $id, 'status' => 1, 'commission_amount' => $amount, 'income_id' => $incomeId];
    }

    /**
     * 平台冲回成交（扣回佣金）；幂等：已冲回的成交再次调用直接返回已冲回，不再 400。
     * 冲回流水同样写 biz_scope=star_deal:{成交ID}，靠 (biz_scope,role_key,source_type) 唯一键与
     * 事务内行锁保证「同一笔成交只冲回一次」。
     */
    public function reverseDeal(int $id, int $adminUid, string $remark): array
    {
        $d = Db::name(self::DEAL)->where('id', $id)->find();
        if (!$d) throw new ValidateException('成交记录不存在');
        if ((int)$d['status'] === 2) return ['id' => $id, 'status' => 2, 'already' => 1];
        if ((int)$d['status'] !== 1) throw new ValidateException('仅已入账的成交可冲回');
        $starUid = (int)$d['star_uid'];
        $amount = (float)$d['commission_amount'];
        $bizScope = 'star_deal:' . $id;
        $now = date('Y-m-d H:i:s');
        $already = false;
        Db::transaction(function () use ($d, $id, $starUid, $amount, $bizScope, $now, $remark, &$already) {
            // 事务内加行锁重读：并发两次冲回只有一次真正扣回，另一次按幂等返回
            $fresh = Db::name(self::DEAL)->where('id', $id)->lock(true)->find();
            if (!$fresh || (int)$fresh['status'] !== 1) {
                $already = true;
                return;
            }
            Db::name(self::ACCOUNT)->where('uid', $starUid)->where('role_key', 'star')
                ->dec('income_amount', $amount)->update(['update_time' => $now]);
            $reversed = Db::name(self::LOG)->where('biz_scope', $bizScope)->where('role_key', 'star')
                ->where('source_type', 'star_deal_reverse')->find();
            if (!$reversed) {
                Db::name(self::LOG)->insert([
                    'uid' => $starUid, 'role_key' => 'star', 'role_name' => '达人',
                    'amount' => -$amount, 'source_type' => 'star_deal_reverse', 'source_id' => $id,
                    'biz_scope' => $bizScope,
                    'mer_id' => (int)$d['mer_id'], 'status' => 1,
                    'remark' => '达人招募成交冲回：' . mb_substr($remark, 0, 100),
                    'create_time' => $now, 'update_time' => $now,
                ]);
            }
            Db::name(self::DEAL)->where('id', $id)->update(['status' => 2, 'update_time' => $now]);
        });
        return ['id' => $id, 'status' => 2] + ($already ? ['already' => 1] : []);
    }

    // ==================== 内部 ====================

    /**
     * 商户管理员身份 + 归属店（scope-batch2，2026-12-20）
     *
     * 原实现 `order('role asc,id asc')->find()` 取第一条绑定：一账号多店且存在多条 role=1 行时
     * 按 id 最小猜店；招募/成交/佣金冲回都写 mer_id，属「按 uid 猜店」。
     * 现委托 MerchantProductRepository::resolveMerchantScope()（fail-closed）：
     *   显式 mer_id > 唯一绑定 > 唯一店主店 > 否则 400 MERCHANT_AMBIGUOUS。
     * 解析出店后**再强校验该店的 role=1**（换 mer_id 来源没有放宽管理员要求）；
     * 契约保持：无绑定仍抛「请先开通商户管理员」。
     */
    private function requireMerchant(int $uid): int
    {
        try {
            $merId = app()->make(MerchantProductRepository::class)->resolveMerchantScope($uid);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            throw new ValidateException('请先开通品牌管理员');
        }
        $row = Db::name(self::STAFF)->where('uid', $uid)->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('请先开通品牌管理员');
        if ((int)$row['role'] !== 1) throw new ValidateException('仅品牌管理员可操作');
        return $merId;
    }

    private function starOf(int $uid): ?array
    {
        $r = Db::name(self::STAR)->where('uid', $uid)->where('status', 1)->where('is_del', 0)->find();
        return $r ?: null;
    }

    /**
     * 通用分页；$softDelete=false 用于**无 is_del 列**的表（如 meishida_star_deal），
     * 否则会生成 `is_del = 0` 触发 1054 Unknown column。
     */
    private function paged(string $table, array $where, int $page, int $limit, callable $map, bool $softDelete = true): array
    {
        $page = max(1, $page);
        $limit = min(50, max(1, $limit));
        $q = Db::name($table)->where($where);
        if ($softDelete) $q->where('is_del', 0);
        $count = (int)$q->count();
        $rows = $q->order('id desc')->page($page, $limit)->select()->toArray();
        return ['list' => $map($rows), 'count' => $count];
    }

    private function recruitOut(array $r): array
    {
        return [
            'id' => (int)$r['id'],
            'mer_id' => (int)$r['mer_id'],
            'title' => (string)$r['title'],
            'category_path' => (string)$r['category_path'],
            'requirement' => (string)$r['requirement'],
            'budget_min' => (float)$r['budget_min'],
            'budget_max' => (float)$r['budget_max'],
            'commission_rate' => (float)$r['commission_rate'],
            'commission_rate_text' => $this->rateText($r['commission_rate']),
            'deadline' => $r['deadline'],
            'region_code' => (string)$r['region_code'],
            'status' => (int)$r['status'],
            'status_text' => self::RECRUIT_STATUS[(int)$r['status']] ?? '',
            'apply_count' => (int)$r['apply_count'],
            'create_time' => $r['create_time'],
        ];
    }

    private function rateText($rate): string
    {
        $p = round((float)$rate * 100, 2);
        return rtrim(rtrim(number_format($p, 2, '.', ''), '0'), '.') . '%';
    }

    private function dealBand(float $amount): string
    {
        if ($amount <= 0) return '';
        if ($amount < 10000) return '月成交 1 万内';
        if ($amount < 50000) return '月成交 1–5 万';
        if ($amount < 100000) return '月成交 5–10 万';
        return '月成交 10 万+';
    }

    private function decode($v): array
    {
        if (!$v) return [];
        if (is_array($v)) return $v;
        $o = json_decode((string)$v, true);
        return is_array($o) ? $o : [];
    }
}
