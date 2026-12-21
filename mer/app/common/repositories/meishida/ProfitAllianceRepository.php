<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润 v2 · S2 联盟管理（数据访问层）
// ----------------------------------------------------------------------
// 文件：app/common/repositories/meishida/ProfitAllianceRepository.php
// 依赖：S0 三张表（已存在，本包**零 DDL**）
//   eb_meishida_profit_alliance        联盟圈（uk_name）
//   eb_meishida_profit_alliance_mer    联盟成员（uk_alliance_id + mer_id）
//   eb_meishida_commission_config      比例配置（uk_config_key）
// 纪律：
//   1) 只做 SQL，不做业务校验（校验/事务编排在 ProfitAllianceService）；
//   2) 一律使用 think-orm 查询构造器（Db::name），表名自动加 eb_ 前缀，不手写库名；
//   3) 没有任何 DROP/ALTER/TRUNCATE；不做物理删除（退出=status 置 0，保留历史）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitAllianceRepository
{
    /** 联盟圈 */
    public const T_ALLIANCE = 'meishida_profit_alliance';
    /** 联盟成员 */
    public const T_MEMBER = 'meishida_profit_alliance_mer';
    /** 商户主表 */
    public const T_MERCHANT = 'merchant';
    /** 比例配置 */
    public const T_CONFIG = 'meishida_commission_config';

    // ==================================================================
    // 联盟圈
    // ==================================================================

    /**
     * 联盟列表（含在盟成员数 / 历史成员数）
     *
     * @param string $keyword 名称模糊
     * @param int    $status  -1=全部 0/1
     * @return array{list:array,total:int,page:int,pageSize:int}
     */
    public function paginateAlliances(string $keyword, int $status, int $page, int $pageSize): array
    {
        $build = function () use ($keyword, $status) {
            $q = Db::name(self::T_ALLIANCE);
            if ($status === 0 || $status === 1) {
                $q->where('status', $status);
            }
            if ($keyword !== '') {
                $q->whereLike('name', '%' . $keyword . '%');
            }
            return $q;
        };

        $total = (int)$build()->count();
        $rows = [];
        if ($total > 0) {
            $rows = $build()
                ->field('alliance_id,name,status,owner_mer_id,remark,created_at,update_time')
                ->order('status desc, alliance_id asc')
                ->page($page, $pageSize)
                ->select()->toArray();
        }

        $ids = array_map('intval', array_column($rows, 'alliance_id'));
        $active = $this->memberCounts($ids, 1);
        $totalCnt = $this->memberCounts($ids, -1);

        $owners = $this->merchantNames(array_values(array_filter(array_map('intval', array_column($rows, 'owner_mer_id')))));
        foreach ($rows as &$r) {
            $id = (int)$r['alliance_id'];
            $r['member_count'] = (int)($active[$id] ?? 0);
            $r['member_total'] = (int)($totalCnt[$id] ?? 0);
            $r['owner_mer_name'] = (string)($owners[(int)$r['owner_mer_id']] ?? '');
        }
        unset($r);

        return [
            'list' => $rows,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /** 顶部汇总：联盟总数 / 启用数 / 在盟商户数（去重） */
    public function summaryCounts(): array
    {
        $allianceTotal = (int)Db::name(self::T_ALLIANCE)->count();
        $allianceActive = (int)Db::name(self::T_ALLIANCE)->where('status', 1)->count();
        $memberActive = (int)Db::name(self::T_MEMBER)->where('status', 1)->count();
        $memberMer = count(Db::name(self::T_MEMBER)->where('status', 1)->group('mer_id')->column('mer_id'));
        return [
            'alliance_total' => $allianceTotal,
            'alliance_active' => $allianceActive,
            'member_active' => $memberActive,
            'member_merchant_distinct' => $memberMer,
        ];
    }

    /** @return array|null 联盟行 */
    public function find(int $allianceId): ?array
    {
        if ($allianceId <= 0) {
            return null;
        }
        $row = Db::name(self::T_ALLIANCE)->where('alliance_id', $allianceId)->find();
        return $row ?: null;
    }

    public function findByName(string $name): ?array
    {
        if ($name === '') {
            return null;
        }
        $row = Db::name(self::T_ALLIANCE)->where('name', $name)->find();
        return $row ?: null;
    }

    /** 名称是否已被占用（排除自己） */
    public function nameTaken(string $name, int $excludeId = 0): bool
    {
        $q = Db::name(self::T_ALLIANCE)->where('name', $name);
        if ($excludeId > 0) {
            $q->where('alliance_id', '<>', $excludeId);
        }
        return (int)$q->count() > 0;
    }

    public function insertAlliance(array $row): int
    {
        return (int)Db::name(self::T_ALLIANCE)->insertGetId($row);
    }

    public function updateAlliance(int $allianceId, array $data): int
    {
        if ($allianceId <= 0 || empty($data)) {
            return 0;
        }
        $data['update_time'] = date('Y-m-d H:i:s');
        return (int)Db::name(self::T_ALLIANCE)->where('alliance_id', $allianceId)->update($data);
    }

    /**
     * 每个联盟的在盟/全部成员数
     * @param int[] $allianceIds
     * @param int   $status 1=在盟，-1=全部
     * @return array<int,int> alliance_id => count
     */
    public function memberCounts(array $allianceIds, int $status = 1): array
    {
        $allianceIds = array_values(array_unique(array_filter(array_map('intval', $allianceIds))));
        if (empty($allianceIds)) {
            return [];
        }
        $q = Db::name(self::T_MEMBER)->whereIn('alliance_id', $allianceIds);
        if ($status === 0 || $status === 1) {
            $q->where('status', $status);
        }
        $rows = $q->field('alliance_id, COUNT(*) AS c')->group('alliance_id')->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['alliance_id']] = (int)$r['c'];
        }
        return $out;
    }

    // ==================================================================
    // 联盟成员
    // ==================================================================

    /**
     * 联盟成员列表（带商户名）
     * @param int $status 1=在盟，0=已退出，-1=全部
     */
    public function listMembers(int $allianceId, int $status = 1): array
    {
        if ($allianceId <= 0) {
            return [];
        }
        $q = Db::name(self::T_MEMBER)->alias('m')
            ->leftJoin(self::T_MERCHANT . ' c', 'c.mer_id = m.mer_id')
            ->where('m.alliance_id', $allianceId)
            ->field('m.id,m.alliance_id,m.mer_id,m.joined_at,m.status,m.update_time,'
                . 'c.mer_name,c.real_name,c.status AS mer_status,c.is_del AS mer_is_del');
        if ($status === 0 || $status === 1) {
            $q->where('m.status', $status);
        }
        $rows = $q->order('m.status desc, m.mer_id asc')->select()->toArray();
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['alliance_id'] = (int)$r['alliance_id'];
            $r['mer_id'] = (int)$r['mer_id'];
            $r['status'] = (int)$r['status'];
            $r['mer_name'] = (string)($r['mer_name'] ?? '');
            $r['mer_status'] = (int)($r['mer_status'] ?? 0);
            $r['mer_is_del'] = (int)($r['mer_is_del'] ?? 0);
        }
        unset($r);
        return $rows;
    }

    /** 某商户在某圈的成员行（任何状态） */
    public function memberRow(int $allianceId, int $merId): ?array
    {
        $row = Db::name(self::T_MEMBER)
            ->where('alliance_id', $allianceId)
            ->where('mer_id', $merId)
            ->find();
        return $row ?: null;
    }

    /**
     * 某商户当前所有「在盟」关系（join 联盟名）
     * @return array<int,array> 每行含 alliance_id, alliance_name, alliance_status
     */
    public function activeMembershipsOfMer(int $merId): array
    {
        if ($merId <= 0) {
            return [];
        }
        $rows = Db::name(self::T_MEMBER)->alias('m')
            ->leftJoin(self::T_ALLIANCE . ' a', 'a.alliance_id = m.alliance_id')
            ->where('m.mer_id', $merId)
            ->where('m.status', 1)
            ->field('m.id,m.alliance_id,m.mer_id,m.joined_at,m.status,a.name AS alliance_name,a.status AS alliance_status')
            ->order('m.alliance_id asc')
            ->select()->toArray();
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['alliance_id'] = (int)$r['alliance_id'];
            $r['mer_id'] = (int)$r['mer_id'];
            $r['status'] = (int)$r['status'];
            $r['alliance_status'] = (int)($r['alliance_status'] ?? 0);
        }
        unset($r);
        return $rows;
    }

    /** 入盟（不存在则 insert，已存在且 status=0 则复活；已 status=1 则不动） */
    public function upsertMember(int $allianceId, int $merId): string
    {
        $now = date('Y-m-d H:i:s');
        $row = $this->memberRow($allianceId, $merId);
        if (!$row) {
            Db::name(self::T_MEMBER)->insert([
                'alliance_id' => $allianceId,
                'mer_id' => $merId,
                'joined_at' => $now,
                'status' => 1,
                'update_time' => $now,
            ]);
            return 'created';
        }
        if ((int)$row['status'] === 1) {
            return 'unchanged';
        }
        Db::name(self::T_MEMBER)->where('id', (int)$row['id'])->update([
            'status' => 1,
            'joined_at' => $now,
            'update_time' => $now,
        ]);
        return 'reactivated';
    }

    /** 退出某条成员关系（status=0，保留历史） */
    public function deactivateMemberById(int $memberRowId): int
    {
        if ($memberRowId <= 0) {
            return 0;
        }
        return (int)Db::name(self::T_MEMBER)->where('id', $memberRowId)->update([
            'status' => 0,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 退出某商户在所有其它圈的成员关系（用于「一商户一圈」强制换圈） */
    public function deactivateOtherAlliances(int $merId, int $exceptAllianceId): int
    {
        if ($merId <= 0) {
            return 0;
        }
        return (int)Db::name(self::T_MEMBER)
            ->where('mer_id', $merId)
            ->where('alliance_id', '<>', $exceptAllianceId)
            ->where('status', 1)
            ->update(['status' => 0, 'update_time' => date('Y-m-d H:i:s')]);
    }

    // ==================================================================
    // 商户（候选/名称）
    // ==================================================================

    /** @return array<int,string> mer_id => 展示名 */
    public function merchantNames(array $merIds): array
    {
        $merIds = array_values(array_unique(array_filter(array_map('intval', $merIds))));
        if (empty($merIds)) {
            return [];
        }
        $rows = Db::name(self::T_MERCHANT)
            ->whereIn('mer_id', $merIds)
            ->field('mer_id,mer_name,real_name')
            ->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $name = trim((string)($r['mer_name'] ?? ''));
            if ($name === '') {
                $name = trim((string)($r['real_name'] ?? ''));
            }
            $out[(int)$r['mer_id']] = $name;
        }
        return $out;
    }

    /**
     * 候选商户（平台可勾选入盟）：全部未删除商户 + 当前在盟圈
     * @return array<int,array> 每行 mer_id/mer_name/status/alliance_id/alliance_name
     */
    public function merchantCandidates(string $keyword = '', int $limit = 500): array
    {
        $q = Db::name(self::T_MERCHANT)
            ->where('is_del', 0)
            ->field('mer_id,mer_name,real_name,status');
        if ($keyword !== '') {
            $q->where(function ($w) use ($keyword) {
                $w->whereLike('mer_name', '%' . $keyword . '%')
                    ->whereOr('real_name', 'like', '%' . $keyword . '%')
                    ->whereOr('mer_id', (int)$keyword);
            });
        }
        $mers = $q->order('mer_id asc')->limit($limit)->select()->toArray();

        $ids = array_map('intval', array_column($mers, 'mer_id'));
        $map = [];
        if (!empty($ids)) {
            $rows = Db::name(self::T_MEMBER)->alias('m')
                ->leftJoin(self::T_ALLIANCE . ' a', 'a.alliance_id = m.alliance_id')
                ->whereIn('m.mer_id', $ids)
                ->where('m.status', 1)
                ->field('m.mer_id,m.alliance_id,a.name AS alliance_name')
                ->select()->toArray();
            foreach ($rows as $r) {
                $map[(int)$r['mer_id']] = [
                    'alliance_id' => (int)$r['alliance_id'],
                    'alliance_name' => (string)($r['alliance_name'] ?? ''),
                ];
            }
        }

        $out = [];
        foreach ($mers as $m) {
            $mid = (int)$m['mer_id'];
            $name = trim((string)($m['mer_name'] ?? ''));
            if ($name === '') {
                $name = trim((string)($m['real_name'] ?? ''));
            }
            $out[] = [
                'mer_id' => $mid,
                'mer_name' => $name,
                'status' => (int)$m['status'],
                'alliance_id' => (int)($map[$mid]['alliance_id'] ?? 0),
                'alliance_name' => (string)($map[$mid]['alliance_name'] ?? ''),
            ];
        }
        return $out;
    }

    /** @return array<int,array{mer_id:int,mer_name:string,status:int}> */
    public function merchantsByIds(array $merIds): array
    {
        $merIds = array_values(array_unique(array_filter(array_map('intval', $merIds))));
        if (empty($merIds)) {
            return [];
        }
        $rows = Db::name(self::T_MERCHANT)
            ->whereIn('mer_id', $merIds)
            ->field('mer_id,mer_name,real_name,status,is_del')
            ->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['mer_id']] = [
                'mer_id' => (int)$r['mer_id'],
                'mer_name' => trim((string)($r['mer_name'] ?? '')) ?: trim((string)($r['real_name'] ?? '')),
                'status' => (int)$r['status'],
                'is_del' => (int)$r['is_del'],
            ];
        }
        return $out;
    }

    // ==================================================================
    // 比例配置（split.alliance_*）
    // ==================================================================

    /** @return array<string,string> config_key => value */
    public function configValues(array $keys): array
    {
        $keys = array_values(array_filter(array_map('strval', $keys)));
        if (empty($keys)) {
            return [];
        }
        $rows = Db::name(self::T_CONFIG)->whereIn('config_key', $keys)->column('value', 'config_key');
        $out = [];
        foreach ($rows as $k => $v) {
            $out[(string)$k] = (string)$v;
        }
        return $out;
    }

    /** @return array<string,array{value:string,update_time:string,operator_id:int}> */
    public function configRows(array $keys): array
    {
        $keys = array_values(array_filter(array_map('strval', $keys)));
        if (empty($keys)) {
            return [];
        }
        $rows = Db::name(self::T_CONFIG)
            ->whereIn('config_key', $keys)
            ->field('config_key,value,update_time,operator_id')
            ->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[(string)$r['config_key']] = [
                'value' => (string)$r['value'],
                'update_time' => (string)($r['update_time'] ?? ''),
                'operator_id' => (int)($r['operator_id'] ?? 0),
            ];
        }
        return $out;
    }

    /** 写配置值（键必须已存在——部署自检 fail-closed，不做隐式建键） */
    public function setConfigValue(string $key, string $value, int $operatorId): int
    {
        return (int)Db::name(self::T_CONFIG)->where('config_key', $key)->update([
            'value' => $value,
            'operator_id' => $operatorId,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }
}
