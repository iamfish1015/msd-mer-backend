<?php
// +----------------------------------------------------------------------
// | 每食达二开：M1-6 推广奖励人工审核队列（D-578）
// | 待结算/冻结奖励列表 + 通过/冻结/拉黑；黑名单命中不进可用余额
// | 鉴权：UserTokenMiddleware + config('meishida.reviewer_uids') 白名单
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class PromoterReviewRepository
{
    const REWARD = 'meishida_reward';
    const VISIT = 'meishida_visit';
    const BLACKLIST = 'meishida_blacklist';

    const TYPE_TEXT = [1 => '访客里程碑', 2 => '买家首单', 3 => '销售佣金', 4 => '区域分润', 5 => '等级奖励'];
    const STATUS_TEXT = [0 => '待结算', 1 => '可用', 2 => '冻结', 3 => '已扣回'];
    const TARGET_TEXT = [1 => '用户 UID', 2 => 'OpenID', 3 => '手机号', 4 => 'IP', 5 => '设备'];

    public function isReviewer(int $uid): bool
    {
        return in_array($uid, (array)config('meishida.reviewer_uids', []), true);
    }

    public function assertReviewer(int $uid): void
    {
        if (!$this->isReviewer($uid)) throw new ValidateException('无审核权限');
    }

    /** 审核台汇总（并入 review/summary） */
    public function summary(): array
    {
        return [
            'reward_pending' => (int)Db::name(self::REWARD)->where('status', 0)->count(),
            'reward_frozen' => (int)Db::name(self::REWARD)->where('status', 2)->count(),
            // P2：排除「推广员停用」造成的无效访客，避免误判作弊激增
            'risk_visit' => (int)Db::name(self::VISIT)->where('valid', 0)->where('reason', '<>', '')
                ->where('reason', '<>', 'promoter_disabled')->count(),
            'blacklist_active' => (int)Db::name(self::BLACKLIST)->where('status', 1)->count(),
        ];
    }

    /** 奖励队列：status=-1 全部；默认待结算；$assert=false 供后台管理员接口复用 */
    public function rewards(int $reviewerUid, array $params, bool $assert = true): array
    {
        if ($assert) $this->assertReviewer($reviewerUid);
        $status = isset($params['status']) ? (int)$params['status'] : 0;
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));
        $keyword = trim((string)($params['keyword'] ?? ''));

        $query = Db::name(self::REWARD);
        if ($status >= 0) $query->where('status', $status);
        if ($keyword !== '') {
            $uid = (int)$keyword;
            $query->where(function ($q) use ($uid) {
                $q->where('uid', $uid)->whereOr('related_uid', $uid);
            });
        }
        $count = (int)$query->count();
        $rows = $query->order('reward_id DESC')->page($page, $limit)->select()->toArray();

        $uids = [];
        foreach ($rows as $row) {
            $uids[] = (int)$row['uid'];
            if ((int)$row['related_uid'] > 0) $uids[] = (int)$row['related_uid'];
        }
        $uids = array_values(array_unique(array_filter($uids)));
        $names = $uids ? Db::name('user')->whereIn('uid', $uids)->column('nickname', 'uid') : [];
        $blocked = $uids ? Db::name(self::BLACKLIST)->where('target_type', 1)->where('status', 1)
            ->whereIn('target_value', array_map('strval', $uids))->column('target_value') : [];
        $blockedMap = array_flip(array_map('intval', $blocked));

        $list = [];
        foreach ($rows as $row) {
            $uid = (int)$row['uid'];
            $related = (int)$row['related_uid'];
            $risks = [];
            if (isset($blockedMap[$uid])) $risks[] = '推广员在黑名单';
            if ($related > 0 && isset($blockedMap[$related])) $risks[] = '买家在黑名单';
            if ($related > 0) {
                $invalid = (int)Db::name(self::VISIT)->where('visitor_uid', $related)
                    ->where('visit_date', date('Y-m-d'))->where('valid', 0)->where('reason', '<>', '')->count();
                if ($invalid >= 3) $risks[] = '买家今日异常访问 ' . $invalid . ' 次';
            }
            $type = (int)$row['type'];
            $st = (int)$row['status'];
            $list[] = [
                'id' => (int)$row['reward_id'],
                'uid' => $uid,
                'nickname' => (string)($names[$uid] ?? ''),
                'related_uid' => $related,
                'related_nickname' => $related > 0 ? (string)($names[$related] ?? '') : '',
                'type' => $type,
                'type_text' => self::TYPE_TEXT[$type] ?? '奖励',
                'amount_text' => number_format((float)$row['amount'], 2, '.', ''),
                'status' => $st,
                'status_text' => self::STATUS_TEXT[$st] ?? '',
                'source_type' => (string)$row['source_type'],
                'source_id' => (int)$row['source_id'],
                'remark' => (string)$row['remark'],
                'risk_text' => implode('；', $risks),
                'create_time' => (string)$row['create_time'],
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    /**
     * 审核动作：pass 待结算→可用 / freeze 待结算或可用→冻结 / restore 冻结→待结算
     * 冻结类动作必须填原因
     */
    public function audit(int $reviewerUid, int $rewardId, string $action, string $reason, bool $assert = true): array
    {
        if ($assert) $this->assertReviewer($reviewerUid);
        if (!in_array($action, ['pass', 'freeze', 'restore'], true)) throw new ValidateException('审核动作无效');
        $reason = mb_substr(trim($reason), 0, 100);
        if ($action !== 'pass' && $reason === '') throw new ValidateException('请填写原因');

        $reward = Db::name(self::REWARD)->where('reward_id', $rewardId)->find();
        if (!$reward) throw new ValidateException('奖励不存在');
        $status = (int)$reward['status'];

        if ($action === 'pass') {
            if ($status !== 0) throw new ValidateException('仅待结算奖励可通过');
            $to = 1;
        } elseif ($action === 'freeze') {
            if ($status !== 0 && $status !== 1) throw new ValidateException('仅待结算或可用奖励可冻结');
            $to = 2;
        } else {
            if ($status !== 2) throw new ValidateException('仅冻结奖励可解冻');
            $to = 0;
        }

        $now = date('Y-m-d H:i:s');
        $remark = (string)$reward['remark'];
        if ($action !== 'pass') {
            $tag = ($action === 'freeze' ? '冻结' : '解冻') . '：' . $reason;
            $remark = mb_substr($remark === '' ? $tag : $remark . '｜' . $tag, 0, 250);
        }
        Db::name(self::REWARD)->where('reward_id', $rewardId)->update([
            'status' => $to,
            'remark' => $remark,
            'update_time' => $now,
        ]);
        return ['id' => $rewardId, 'status' => $to, 'status_text' => self::STATUS_TEXT[$to] ?? ''];
    }

    /** 黑名单列表 */
    public function blacklist(int $reviewerUid, array $params): array
    {
        $this->assertReviewer($reviewerUid);
        $status = isset($params['status']) ? (int)$params['status'] : -1;
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));

        $query = Db::name(self::BLACKLIST);
        if ($status >= 0) $query->where('status', $status);
        $count = (int)$query->count();
        $rows = $query->order('id DESC')->page($page, $limit)->select()->toArray();

        $list = [];
        foreach ($rows as $row) {
            $type = (int)$row['target_type'];
            $list[] = [
                'id' => (int)$row['id'],
                'target_type' => $type,
                'target_type_text' => self::TARGET_TEXT[$type] ?? '未知',
                'target_value' => (string)$row['target_value'],
                'reason' => (string)$row['reason'],
                'status' => (int)$row['status'],
                'status_text' => (int)$row['status'] === 1 ? '生效' : '停用',
                'create_time' => (string)$row['create_time'],
            ];
        }
        return ['count' => $count, 'list' => $list];
    }

    /** 拉黑：uid 类型同时冻结该用户全部待结算奖励 */
    public function blacklistAdd(int $reviewerUid, int $targetType, string $targetValue, string $reason, bool $assert = true): array
    {
        if ($assert) $this->assertReviewer($reviewerUid);
        if (!isset(self::TARGET_TEXT[$targetType])) throw new ValidateException('拉黑类型无效');
        $targetValue = mb_substr(trim($targetValue), 0, 128);
        if ($targetValue === '') throw new ValidateException('请填写拉黑对象');
        if ($targetType === 1 && (int)$targetValue <= 0) throw new ValidateException('请填写有效 UID');
        $reason = mb_substr(trim($reason), 0, 200);
        if ($reason === '') throw new ValidateException('请填写拉黑原因');

        $now = date('Y-m-d H:i:s');
        $exists = Db::name(self::BLACKLIST)->where('target_type', $targetType)
            ->where('target_value', $targetValue)->find();
        if ($exists) {
            Db::name(self::BLACKLIST)->where('id', (int)$exists['id'])->update([
                'status' => 1, 'reason' => $reason, 'create_time' => $now,
            ]);
            $id = (int)$exists['id'];
        } else {
            $id = (int)Db::name(self::BLACKLIST)->insertGetId([
                'target_type' => $targetType,
                'target_value' => $targetValue,
                'reason' => $reason,
                'status' => 1,
                'create_time' => $now,
            ]);
        }

        $frozen = 0;
        if ($targetType === 1) {
            $frozen = (int)Db::name(self::REWARD)->where('uid', (int)$targetValue)
                ->whereIn('status', [0, 1])->count();
            if ($frozen > 0) {
                Db::name(self::REWARD)->where('uid', (int)$targetValue)->whereIn('status', [0, 1])
                    ->update(['status' => 2, 'update_time' => $now]);
            }
            // P1-4：拉黑同步停用推广员，避免「黑名单 + 正常」矛盾态
            Db::name('meishida_promoter')->where('uid', (int)$targetValue)->where('status', 1)
                ->update(['status' => 0, 'update_time' => $now]);
        }
        return ['id' => $id, 'frozen' => $frozen];
    }

    /**
     * 启用/停用黑名单
     * 2026-12-12 P1-3 收口：停用（解黑）时返回该用户冻结奖励笔数，并提示一键批量解冻入口
     * （不自动解冻资金：避免把风控期间人工冻结的奖励一并放行；由运营确认后调 restoreFrozen）
     */
    public function blacklistToggle(int $reviewerUid, int $id, int $status): array
    {
        $this->assertReviewer($reviewerUid);
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态无效');
        $row = Db::name(self::BLACKLIST)->where('id', $id)->find();
        if (!$row) throw new ValidateException('黑名单记录不存在');
        Db::name(self::BLACKLIST)->where('id', $id)->update(['status' => $status]);
        $frozen = 0;
        if ($status === 0 && (int)$row['target_type'] === 1) {
            $uid = (int)$row['target_value'];
            $frozen = $uid > 0 ? (int)Db::name(self::REWARD)->where('uid', $uid)->where('status', 2)->count() : 0;
        }
        return ['id' => $id, 'status' => $status, 'frozen' => $frozen,
            'hint' => $frozen > 0 ? ('该推广员仍有 ' . $frozen . ' 笔冻结奖励，如需放行请调用「批量解冻」') : ''];
    }

    /**
     * 一键解冻某推广员全部冻结奖励（status 2 → 0 待结算）
     * 用于「解除拉黑后资金闭环」：解黑 → 提示 N 笔 → 运营确认批量解冻（仍走正常结算，不直接进可用余额）。
     * @return array{uid:int,restored:int,frozen_left:int}
     */
    public function restoreFrozen(int $uid, string $reason = '', int $reviewerUid = 0): array
    {
        if ($uid <= 0) throw new ValidateException('推广员 UID 无效');
        if ($reviewerUid > 0) $this->assertReviewer($reviewerUid);
        $reason = mb_substr(trim($reason), 0, 100);
        $rows = Db::name(self::REWARD)->where('uid', $uid)->where('status', 2)
            ->field('reward_id,remark')->select()->toArray();
        if (!$rows) return ['uid' => $uid, 'restored' => 0, 'frozen_left' => 0];
        $now = date('Y-m-d H:i:s');
        $tag = '批量解冻' . ($reason !== '' ? '：' . $reason : '');
        $restored = 0;
        Db::transaction(function () use ($rows, $uid, $tag, $now, &$restored) {
            foreach ($rows as $row) {
                $remark = (string)$row['remark'];
                $affected = Db::name(self::REWARD)->where('reward_id', (int)$row['reward_id'])
                    ->where('status', 2)->update([
                        'status' => 0,
                        'remark' => mb_substr($remark === '' ? $tag : $remark . '｜' . $tag, 0, 250),
                        'update_time' => $now,
                    ]);
                if ($affected) $restored++;
            }
        });
        $left = (int)Db::name(self::REWARD)->where('uid', $uid)->where('status', 2)->count();
        return ['uid' => $uid, 'restored' => $restored, 'frozen_left' => $left];
    }

    // ================= A3 推广员停用/启用 =================

    /** 推广员列表：status=-1 全部 / 0 已停用 / 1 正常；keyword 支持 UID */
    public function promoters(array $params): array
    {
        $status = isset($params['status']) && $params['status'] !== '' ? (int)$params['status'] : -1;
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));
        $keyword = trim((string)($params['keyword'] ?? ''));

        // 待审核/已驳回的申请走「推广员审核」台，不混进风控列表
        $query = Db::name('meishida_promoter')->where('audit_status', 1);
        if (in_array($status, [0, 1], true)) $query->where('status', $status);
        if ($keyword !== '') $query->where('uid', (int)$keyword);
        $count = (int)$query->count();
        $rows = $query->order('promoter_id DESC')->page($page, $limit)->select()->toArray();
        if (!$rows) return ['list' => [], 'count' => $count];

        $uids = array_values(array_unique(array_map('intval', array_column($rows, 'uid'))));
        $users = Db::name('user')->whereIn('uid', $uids)->column('nickname,phone', 'uid');
        $monthStart = date('Y-m-01');
        $visitCnt = [];
        foreach (Db::name(self::VISIT)->where('valid', 1)->where('visit_date', '>=', $monthStart)
                     ->whereIn('promoter_uid', $uids)->field('promoter_uid, COUNT(*) AS c')
                     ->group('promoter_uid')->select()->toArray() as $v) {
            $visitCnt[(int)$v['promoter_uid']] = (int)$v['c'];
        }
        $rewardSum = [];
        foreach (Db::name(self::REWARD)->whereIn('uid', $uids)->whereIn('status', [0, 1, 2])
                     ->field('uid, SUM(amount) AS s')->group('uid')->select()->toArray() as $v) {
            $rewardSum[(int)$v['uid']] = round((float)$v['s'], 2);
        }
        $blocked = Db::name(self::BLACKLIST)->where('target_type', 1)->where('status', 1)
            ->whereIn('target_value', array_map('strval', $uids))->column('target_value');
        $blockedMap = array_flip(array_map('intval', $blocked));

        $list = [];
        foreach ($rows as $row) {
            $uid = (int)$row['uid'];
            $u = isset($users[$uid]) ? $users[$uid] : [];
            $st = (int)$row['status'];
            $list[] = [
                'uid' => $uid,
                'nickname' => $u['nickname'] ?? '',
                'phone' => $this->maskPhone((string)($u['phone'] ?? '')),
                'status' => $st,
                'status_text' => $st === 1 ? '正常' : '已停用',
                'is_blocked' => isset($blockedMap[$uid]),
                'open_time' => $row['open_time'] ?: $row['create_time'],
                'role' => (int)$row['role'],
                'level' => (int)$row['level'],
                // P1-4（2026-12-12）：推广员分级未定义 → 字段冻结，不再在后台展示误导性的「role 1 / L0」
                'level_enabled' => false,
                'level_text' => '未启用（分级规则待产品定义，字段已冻结）',
                'visit_month' => $visitCnt[$uid] ?? 0,
                'reward_total' => $rewardSum[$uid] ?? 0.00,
            ];
        }
        return ['list' => $list, 'count' => $count];
    }

    /**
     * 统一「处置」入口（Q9）：一处完成 停用/启用 + 是否冻结奖励（拉黑）/ 解除拉黑。
     * action = disable | enable | blacklist | unblacklist
     * - disable：可 freeze=true 同时把待结算/可用奖励转冻结（等价拉黑）
     * - blacklist：拉黑并自动停用，避免「黑名单 + 正常」矛盾态
     * - unblacklist：解除拉黑；返回冻结笔数并提示批量解冻；restore=true 时同事务批量解冻（资金闭环）
     */
    public function dispose(int $uid, string $action, string $reason, bool $freeze = false, bool $restore = false): array
    {
        if ($uid <= 0) throw new ValidateException('推广员 UID 无效');
        $action = strtolower(trim($action));
        if (!in_array($action, ['disable', 'enable', 'blacklist', 'unblacklist'], true)) {
            throw new ValidateException('处置方式无效');
        }
        $reason = mb_substr(trim($reason), 0, 200);
        if (in_array($action, ['disable', 'blacklist'], true) && $reason === '') {
            throw new ValidateException('停用 / 拉黑必须填写原因');
        }
        $out = ['uid' => $uid, 'action' => $action, 'reason' => $reason];
        if ($action === 'disable') {
            // P2：停用 + 冻结要么都成功要么都回滚
            Db::transaction(function () use ($uid, $reason, $freeze, &$out) {
                $out['status'] = $this->setPromoterStatus($uid, 0, $reason);
                if ($freeze) {
                    $bl = $this->blacklistAdd(0, 1, (string)$uid, $reason, false);
                    $out['frozen'] = (int)($bl['frozen'] ?? 0);
                    $out['blacklisted'] = 1;
                } else {
                    $out['blacklisted'] = $this->isUserBlacklisted($uid) ? 1 : 0;
                }
            });
            return $out;
        }
        if ($action === 'blacklist') {
            $bl = $this->blacklistAdd(0, 1, (string)$uid, $reason, false);
            $out['frozen'] = (int)($bl['frozen'] ?? 0);
            $out['blacklisted'] = 1;
            $row = Db::name('meishida_promoter')->where('uid', $uid)->find();
            if ($row && (int)$row['status'] === 1) {
                Db::name('meishida_promoter')->where('uid', $uid)->update([
                    'status' => 0, 'update_time' => date('Y-m-d H:i:s'),
                ]);
            }
            $out['status'] = ['uid' => $uid, 'status' => 0];
            return $out;
        }
        if ($action === 'unblacklist') {
            $row = Db::name(self::BLACKLIST)->where('target_type', 1)->where('target_value', (string)$uid)
                ->where('status', 1)->order('id desc')->find();
            if (!$row) throw new ValidateException('该推广员不在黑名单中');
            $frozen = (int)Db::name(self::REWARD)->where('uid', $uid)->where('status', 2)->count();
            Db::name(self::BLACKLIST)->where('id', (int)$row['id'])->update(['status' => 0]);
            // 解冻在解黑之后独立执行（避免嵌套事务）；restoreFrozen 自身为事务 + 幂等（仅 status=2 行）
            if ($restore && $frozen > 0) {
                $res = $this->restoreFrozen($uid, $reason !== '' ? $reason : '解除拉黑联动解冻', 0);
                $out['restored'] = (int)$res['restored'];
            }
            $out['blacklisted'] = 0;
            $out['frozen'] = $frozen;
            $out['restored'] = (int)($out['restored'] ?? 0);
            $out['note'] = $frozen > 0
                ? ($restore
                    ? ('已解除拉黑并批量解冻 ' . $out['restored'] . ' 笔冻结奖励（解冻后回到待结算，按正常结算入账）')
                    : ('已解除拉黑；仍有 ' . $frozen . ' 笔冻结奖励，可勾选「同时解冻」或调批量解冻接口处理'))
                : '已解除拉黑；如仍需恢复拉新，请再执行启用';
            return $out;
        }
        $out['status'] = $this->setPromoterStatus($uid, 1, $reason);
        return $out;
    }

    /**
     * 停用/启用推广员。
     * 停用只停止拉新能力（分享/二维码/访客计数），不做资金动作；资金冻结用「拉黑」。
     */
    public function setPromoterStatus(int $uid, int $status, string $reason): array
    {
        if ($uid <= 0) throw new ValidateException('推广员 UID 无效');
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态仅支持 0 停用 / 1 启用');
        $reason = trim($reason);
        if ($status === 0 && $reason === '') throw new ValidateException('停用必须填写原因');
        $row = Db::name('meishida_promoter')->where('uid', $uid)->find();
        if (!$row) throw new ValidateException('该用户不是推广员');
        if ($status === 1 && (int)($row['audit_status'] ?? 1) !== 1) {
            throw new ValidateException('该推广员申请未通过审核，请先在「推广员审核」台处理');
        }
        // P1 修复：黑名单账号不得直接启用（须先解黑名单），避免「正常 + 黑名单」矛盾态
        if ($status === 1 && $this->isUserBlacklisted($uid)) {
            throw new ValidateException('该推广员在黑名单中，请先解除拉黑再启用');
        }
        if ((int)$row['status'] === $status) return ['uid' => $uid, 'status' => $status, 'changed' => false];
        Db::name('meishida_promoter')->where('uid', $uid)->update([
            'status' => $status,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['uid' => $uid, 'status' => $status, 'changed' => true, 'reason' => $reason];
    }

    // ================= 推广员申请审核（D-813 补口：申请→平台审核→开通） =================

    /** 推广员申请列表：audit_status=-1 全部 / 0 待审核 / 1 已通过 / 2 已驳回 */
    public function applies(array $params): array
    {
        $auditStatus = isset($params['audit_status']) && $params['audit_status'] !== '' ? (int)$params['audit_status'] : 0;
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));
        $keyword = trim((string)($params['keyword'] ?? ''));

        $query = Db::name('meishida_promoter');
        if ($auditStatus >= 0) $query->where('audit_status', $auditStatus);
        if ($keyword !== '') {
            if (ctype_digit($keyword)) {
                $query->where('uid', (int)$keyword);
            } else {
                $uids = Db::name('user')->where('nickname', 'like', '%' . $keyword . '%')->limit(200)->column('uid');
                $query->whereIn('uid', $uids ?: [0]);
            }
        }
        $count = (int)$query->count();
        $rows = $query->order('promoter_id DESC')->page($page, $limit)->select()->toArray();
        if (!$rows) return ['list' => [], 'count' => 0];

        $uids = array_values(array_unique(array_map('intval', array_column($rows, 'uid'))));
        $users = Db::name('user')->whereIn('uid', $uids)->column('nickname,phone', 'uid');
        $list = [];
        foreach ($rows as $row) {
            $uid = (int)$row['uid'];
            $u = $users[$uid] ?? [];
            $audit = (int)($row['audit_status'] ?? 1);
            $list[] = [
                'uid' => $uid,
                'nickname' => (string)($u['nickname'] ?? ''),
                'phone' => $this->maskPhone((string)($u['phone'] ?? '')),
                'status' => (int)$row['status'],
                'audit_status' => $audit,
                'audit_status_text' => [0 => '待审核', 1 => '已通过', 2 => '已驳回'][$audit] ?? '未知',
                'audit_remark' => (string)($row['audit_remark'] ?? ''),
                'audit_time' => $row['audit_time'] ?? null,
                'apply_time' => (string)($row['create_time'] ?? ''),
                'open_time' => $row['open_time'] ?: null,
            ];
        }
        return ['list' => $list, 'count' => $count];
    }

    /**
     * 推广员申请审核：pass 通过并开通 / reject 驳回（必填原因，申请人可在 C 端看到）
     * 仅待审核（audit_status=0）可审；通过后 status=1、open_time=开通时间
     */
    public function auditApply(int $uid, string $action, string $reason, int $adminUid): array
    {
        $action = strtolower(trim($action));
        if (!in_array($action, ['pass', 'reject'], true)) throw new ValidateException('审核动作无效');
        $reason = mb_substr(trim($reason), 0, 200);
        if ($action === 'reject' && $reason === '') throw new ValidateException('驳回必须填写原因');
        $row = Db::name('meishida_promoter')->where('uid', $uid)->find();
        if (!$row) throw new ValidateException('推广员申请不存在');
        if ((int)($row['audit_status'] ?? 1) !== 0) throw new ValidateException('该申请已审核，不能重复审核');

        $now = date('Y-m-d H:i:s');
        if ($action === 'pass') {
            $openTime = $row['open_time'] ?: $now;
            Db::name('meishida_promoter')->where('uid', $uid)->update([
                'audit_status' => 1,
                'audit_remark' => '',
                'audit_uid' => $adminUid,
                'audit_time' => $now,
                'status' => 1,
                'open_time' => $openTime,
                'update_time' => $now,
            ]);
            return ['uid' => $uid, 'audit_status' => 1, 'status' => 1, 'status_text' => '已通过', 'open_time' => $openTime];
        }
        Db::name('meishida_promoter')->where('uid', $uid)->update([
            'audit_status' => 2,
            'audit_remark' => $reason,
            'audit_uid' => $adminUid,
            'audit_time' => $now,
            'status' => 0,
            'update_time' => $now,
        ]);
        return ['uid' => $uid, 'audit_status' => 2, 'status' => 0, 'status_text' => '已驳回', 'reason' => $reason];
    }

    /** 手机号脱敏：保留前 3 后 4（与入驻审核页口径一致） */
    private function maskPhone(string $phone): string
    {
        $len = strlen($phone);
        if ($len < 8) return $phone === '' ? '' : str_repeat('*', $len);
        return substr($phone, 0, 3) . str_repeat('*', $len - 7) . substr($phone, -4);
    }

    /** 是否在生效黑名单（目标类型=用户 UID）。与 PromoterRepository 同名实现保持一致 */
    public function isUserBlacklisted(int $uid): bool
    {
        if ($uid <= 0) return false;
        return Db::name(self::BLACKLIST)->where('target_type', 1)
            ->where('target_value', (string)$uid)->where('status', 1)->count() > 0;
    }
}
