<?php
// +----------------------------------------------------------------------
// | 每食达：达人广场（星图模式）· 刀1 认证与档案
// | 依据：D-813 / 14-达人广场方案与DDL-v1-20261210.md
// | 口径：
// |   1) 达人认证 = eb_meishida_star_apply；status 0待审/1通过/2驳回/3停用
// |   2) 通过后同步写 role_binding(role_key='star')，统一角色守卫与团队统计（D1）
// |   3) 广场/榜单只展示 status=1 且未删除的达人
// |   4) 榜单金额只给档位，不给精确值（D4）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MeishidaStarRepository
{
    const APPLY = 'meishida_star_apply';
    const BINDING = 'meishida_role_binding';
    const VISIT = 'meishida_visit';
    const DEAL = 'meishida_star_deal';

    const STATUS_TEXT = [0 => '审核中', 1 => '已认证', 2 => '已驳回', 3 => '已停用'];

    // ---------- C 端 ----------

    /** 提交/重提达人认证 */
    public function apply(int $uid, array $data): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $realName = mb_substr(trim((string)($data['real_name'] ?? '')), 0, 32);
        if ($realName === '') throw new ValidateException('请填写真实姓名');
        $phone = trim((string)($data['phone'] ?? ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) throw new ValidateException('请输入正确的手机号');
        $wechat = mb_substr(trim((string)($data['wechat'] ?? '')), 0, 64);
        if ($wechat === '') throw new ValidateException('请填写微信号');
        $intro = mb_substr(trim((string)($data['intro'] ?? '')), 0, 500);
        $fans = max(0, (int)($data['fans_count'] ?? 0));
        $regionCode = mb_substr(trim((string)($data['region_code'] ?? '')), 0, 12);
        $regionName = mb_substr(trim((string)($data['region_name'] ?? '')), 0, 64);

        $categories = $this->normalizeArray($data['categories'] ?? []);
        $channels = $this->normalizeArray($data['channels'] ?? []);
        if (!$categories) throw new ValidateException('请选择擅长品类');
        if (!$channels) throw new ValidateException('请至少填写一个渠道账号');

        $row = Db::name(self::APPLY)->where('uid', $uid)->find();
        if ($row && (int)$row['status'] === 1) throw new ValidateException('你已是认证达人，无需重复提交');
        if ($row && (int)$row['status'] === 3) throw new ValidateException('达人资格已停用，请联系平台客服');

        $now = date('Y-m-d H:i:s');
        $payload = [
            'real_name' => $realName,
            'phone' => $phone,
            'wechat' => $wechat,
            'region_code' => $regionCode,
            'region_name' => $regionName,
            'categories' => json_encode($categories, JSON_UNESCAPED_UNICODE),
            'channels' => json_encode($channels, JSON_UNESCAPED_UNICODE),
            'fans_count' => $fans,
            'cases' => json_encode($this->normalizeArray($data['cases'] ?? []), JSON_UNESCAPED_UNICODE),
            'intro' => $intro,
            'status' => 0,
            'audit_uid' => 0,
            'audit_time' => null,
            'audit_remark' => '',
            'update_time' => $now,
        ];
        if ($row) {
            Db::name(self::APPLY)->where('id', (int)$row['id'])->update($payload);
            return ['id' => (int)$row['id'], 'status' => 0, 'status_text' => '审核中', 'resubmit' => 1];
        }
        $payload['uid'] = $uid;
        $payload['create_time'] = $now;
        $id = (int)Db::name(self::APPLY)->insertGetId($payload);
        return ['id' => $id, 'status' => 0, 'status_text' => '审核中', 'resubmit' => 0];
    }

    /** 我的达人状态 */
    public function my(int $uid): array
    {
        $row = Db::name(self::APPLY)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$row) return ['has_apply' => 0, 'status' => -1, 'status_text' => '未申请'];
        return [
            'has_apply' => 1,
            'id' => (int)$row['id'],
            'status' => (int)$row['status'],
            'status_text' => self::STATUS_TEXT[(int)$row['status']] ?? '',
            'star_no' => (string)$row['star_no'],
            'real_name' => (string)$row['real_name'],
            'region_name' => (string)$row['region_name'],
            'categories' => $this->decode($row['categories']),
            'channels' => $this->decode($row['channels']),
            'fans_count' => (int)$row['fans_count'],
            'intro' => (string)$row['intro'],
            'audit_remark' => (string)$row['audit_remark'],
            'audit_time' => $row['audit_time'],
            'create_time' => $row['create_time'],
        ];
    }

    /** 达人公开档案（仅已认证） */
    public function detail(int $uid): array
    {
        $row = Db::name(self::APPLY)->where('uid', $uid)->where('status', 1)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('达人不存在或未通过认证');
        $user = Db::name('user')->where('uid', $uid)->field('nickname,avatar')->find() ?: [];
        // 招募状态：已被商户选中（报名 status=1）即「接单中」，否则「可接招募」
        $busy = (int)Db::name('meishida_star_recruit_apply')->where('star_uid', $uid)->where('status', 1)->count();
        return [
            'uid' => $uid,
            'nickname' => (string)($user['nickname'] ?? '达人' . $uid),
            'avatar' => (string)($user['avatar'] ?? ''),
            'star_no' => (string)$row['star_no'],
            'level' => (int)$row['level'],
            'region_name' => (string)$row['region_name'],
            'categories' => $this->decode($row['categories']),
            'channels' => $this->decode($row['channels']),
            'fans_count' => (int)$row['fans_count'],
            'intro' => (string)$row['intro'],
            'cases' => $this->decode($row['cases']),
            'deal_30d_band' => $this->dealBand($this->dealSum30d($uid)),
            'visit_30d' => $this->visit30d($uid),
            'recruit_status' => $busy > 0 ? 'busy' : 'available',
            'recruit_status_text' => $busy > 0 ? '接单中' : '可接招募',
        ];
    }

    /** 广场列表：已认证达人；sort=deal|visit|new */
    public function lst(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $limit = min(50, max(1, (int)($params['limit'] ?? 20)));
        $sort = (string)($params['sort'] ?? 'new');
        $regionCode = trim((string)($params['region_code'] ?? ''));
        $categoryId = (int)($params['category_id'] ?? 0);

        $query = Db::name(self::APPLY)->where('status', 1)->where('is_del', 0);
        if ($regionCode !== '') $query->where('region_code', $regionCode);
        if ($categoryId > 0) $query->whereRaw('JSON_CONTAINS(categories, ?)', [json_encode($categoryId)]);
        $count = (int)$query->count();
        $rows = $query->order('id desc')->page($page, $limit)->select()->toArray();
        if (!$rows) return ['list' => [], 'count' => $count];

        $uids = array_map('intval', array_column($rows, 'uid'));
        $users = Db::name('user')->whereIn('uid', $uids)->column('nickname,avatar', 'uid');
        $list = [];
        foreach ($rows as $r) {
            $uid = (int)$r['uid'];
            $u = $users[$uid] ?? [];
            $list[] = [
                'uid' => $uid,
                'nickname' => (string)($u['nickname'] ?? '达人' . $uid),
                'avatar' => (string)($u['avatar'] ?? ''),
                'star_no' => (string)$r['star_no'],
                'level' => (int)$r['level'],
                'region_name' => (string)$r['region_name'],
                'categories' => $this->decode($r['categories']),
                'fans_count' => (int)$r['fans_count'],
                'intro' => (string)$r['intro'],
                'deal_30d_band' => $this->dealBand($this->dealSum30d($uid)),
                'visit_30d' => $this->visit30d($uid),
            ];
        }
        if ($sort === 'visit') usort($list, function ($a, $b) { return $b['visit_30d'] <=> $a['visit_30d']; });
        return ['list' => $list, 'count' => $count];
    }

    /** 排行榜：type=visit 人气榜（近30天有效访客）/ type=deal 成交榜（档位） */
    public function rank(string $type = 'visit', int $limit = 20): array
    {
        $limit = min(50, max(1, $limit));
        $rows = Db::name(self::APPLY)->where('status', 1)->where('is_del', 0)
            ->order('id desc')->limit(200)->select()->toArray();
        if (!$rows) return ['list' => [], 'type' => $type];
        $uids = array_map('intval', array_column($rows, 'uid'));
        $users = Db::name('user')->whereIn('uid', $uids)->column('nickname,avatar', 'uid');
        $out = [];
        foreach ($rows as $r) {
            $uid = (int)$r['uid'];
            $u = $users[$uid] ?? [];
            $visit = $this->visit30d($uid);
            $deal = $this->dealSum30d($uid);
            $out[] = [
                'uid' => $uid,
                'nickname' => (string)($u['nickname'] ?? '达人' . $uid),
                'avatar' => (string)($u['avatar'] ?? ''),
                'region_name' => (string)$r['region_name'],
                'categories' => $this->decode($r['categories']),
                'visit_30d' => $visit,
                'deal_30d_band' => $this->dealBand($deal),
                'score' => $type === 'deal' ? $deal : $visit,
            ];
        }
        usort($out, function ($a, $b) { return $b['score'] <=> $a['score']; });
        return ['list' => array_slice($out, 0, $limit), 'type' => $type];
    }

    // ---------- 后台 ----------

    public function adminList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::APPLY)->where('is_del', 0);
        if (isset($where['status']) && $where['status'] !== '' && (int)$where['status'] >= 0) {
            $query->where('status', (int)$where['status']);
        }
        if (!empty($where['keyword'])) {
            $kw = trim((string)$where['keyword']);
            $query->where(function ($q) use ($kw) {
                $q->where('real_name', 'like', '%' . $kw . '%')
                  ->whereOr('phone', 'like', '%' . $kw . '%')
                  ->whereOr('star_no', 'like', '%' . $kw . '%');
            });
        }
        $count = (int)$query->count();
        $rows = $query->order('id desc')->page($page, min(50, max(1, $limit)))->select()->toArray();
        $uids = array_map('intval', array_column($rows, 'uid'));
        $users = $uids ? Db::name('user')->whereIn('uid', $uids)->column('nickname,avatar', 'uid') : [];
        $list = [];
        foreach ($rows as $r) {
            $uid = (int)$r['uid'];
            $u = $users[$uid] ?? [];
            $list[] = array_merge($r, [
                'uid' => $uid,
                'nickname' => (string)($u['nickname'] ?? ''),
                'avatar' => (string)($u['avatar'] ?? ''),
                'status_text' => self::STATUS_TEXT[(int)$r['status']] ?? '',
                'categories' => $this->decode($r['categories']),
                'channels' => $this->decode($r['channels']),
                'cases' => $this->decode($r['cases']),
            ]);
        }
        return ['list' => $list, 'count' => $count];
    }

    /**
     * 审核：status 1 通过 / 2 驳回 / 3 停用
     * 通过时同步 role_binding(role_key='star') 并生成 star_no（D1）
     */
    public function audit(int $id, int $status, string $remark, int $adminUid): array
    {
        if (!in_array($status, [1, 2, 3], true)) throw new ValidateException('审核状态无效');
        $row = Db::name(self::APPLY)->where('id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('申请不存在');
        $uid = (int)$row['uid'];
        $now = date('Y-m-d H:i:s');
        $remark = mb_substr(trim($remark), 0, 255);
        if ($status === 2 && $remark === '') throw new ValidateException('驳回必须填写原因');

        $update = [
            'status' => $status,
            'audit_uid' => $adminUid,
            'audit_time' => $now,
            'audit_remark' => $remark,
            'update_time' => $now,
        ];
        if ($status === 1 && (string)$row['star_no'] === '') {
            $update['star_no'] = 'ST' . date('ymd') . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
        }
        Db::transaction(function () use ($row, $uid, $status, $update) {
            Db::name(self::APPLY)->where('id', (int)$row['id'])->update($update);
            if ($status === 1) {
                $this->grantRole($uid);
            } elseif ($status === 3) {
                Db::name(self::BINDING)->where('uid', $uid)->where('role_key', 'star')
                    ->update(['status' => 0, 'update_time' => date('Y-m-d H:i:s')]);
            }
        });
        return ['id' => $id, 'uid' => $uid, 'status' => $status, 'status_text' => self::STATUS_TEXT[$status] ?? ''];
    }

    // ---------- 内部 ----------

    private function grantRole(int $uid): void
    {
        $now = date('Y-m-d H:i:s');
        $row = Db::name(self::BINDING)->where('uid', $uid)->where('role_key', 'star')->where('is_del', 0)->find();
        if ($row) {
            Db::name(self::BINDING)->where('id', (int)$row['id'])->update(['status' => 1, 'update_time' => $now]);
            return;
        }
        Db::name(self::BINDING)->insert([
            'role_key' => 'star',
            'uid' => $uid,
            'mer_id' => 0,
            'name' => '达人',
            'status' => 1,
            'is_del' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }

    private function visit30d(int $uid): int
    {
        return (int)Db::name(self::VISIT)->where('promoter_uid', $uid)->where('valid', 1)
            ->where('reason', '')->where('visit_date', '>=', date('Y-m-d', strtotime('-30 days')))
            ->count();
    }

    private function dealSum30d(int $uid): float
    {
        try {
            return (float)Db::name(self::DEAL)->where('star_uid', $uid)->where('status', 1)
                ->where('create_time', '>=', date('Y-m-d H:i:s', strtotime('-30 days')))
                ->sum('deal_amount');
        } catch (\Throwable $e) {
            return 0.0;
        }
    }

    /** D4：只给档位，不露精确金额 */
    private function dealBand(float $amount): string
    {
        if ($amount <= 0) return '';
        if ($amount < 10000) return '月成交 1 万内';
        if ($amount < 50000) return '月成交 1–5 万';
        if ($amount < 100000) return '月成交 5–10 万';
        return '月成交 10 万+';
    }

    private function decode($json): array
    {
        if (!$json) return [];
        if (is_array($json)) return $json;
        $out = json_decode((string)$json, true);
        return is_array($out) ? $out : [];
    }

    private function normalizeArray($v): array
    {
        if (is_string($v)) {
            $out = json_decode($v, true);
            if (is_array($out)) $v = $out;
            else $v = array_filter(array_map('trim', explode(',', $v)));
        }
        if (!is_array($v)) return [];
        $out = [];
        foreach ($v as $item) {
            if (is_scalar($item) && trim((string)$item) !== '') $out[] = mb_substr(trim((string)$item), 0, 64);
        }
        return array_values(array_unique($out));
    }
}
