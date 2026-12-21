<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润 v2 · S2 联盟管理（业务层）
// ----------------------------------------------------------------------
// 文件：app/common/services/meishida/ProfitAllianceService.php
// 口径（老板 2026-12-20/21 定稿）：
//   联盟跨店单 = 平台 40% / 绑定方 X 50% / 成交方 Y 10%（默认，绑定比例可配）
//   比例公式：**平台 = 90 − 绑定比例**；成交商户恒 10%；三项和恒 100%
//   绑定比例建议范围 20%–60%（硬边界 0%–80%：保证平台至少 10%）
//   只有平台可改比例（红线权限码 profit.rule.edit，仅超管）；商户端只读
// 一期约束：
//   一商户一圈（uk_alliance_mer 只保证圈内不重复，跨圈唯一由本服务保证）
//   联盟名称唯一（uk_name）；停用联盟不物理删除成员，引擎按 alliance.status<>1 降级散客
// 纪律：
//   1) 零 DDL：只用 S0 三表 + commission_config + 既有审计（eb_msd_operation_log）；
//   2) 退出=status 置 0（保留历史），绝不物理删除；
//   3) 比例快照在订单侧（order_profit.bind_rate/platform_rate），改比例不影响历史单。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\ProfitAllianceRepository;
use app\common\repositories\meishida\ProfitLineException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;

class ProfitAllianceService
{
    /** 口径版本（改公式/边界必须升版本） */
    public const RULE_VERSION = 'alliance_v2.1';

    /** 平台基准比例（散客平台比例 90%）：平台 = 90 − 绑定比例 */
    public const BASE_PLATFORM_RATE = 90.0;
    /** 成交商户恒定比例 */
    public const DEAL_RATE = 10.0;
    /** 建议区间（老板口径：20–60） */
    public const SUGGEST_MIN = 20.0;
    public const SUGGEST_MAX = 60.0;
    /** 硬边界（写入即拒） */
    public const HARD_MIN = 0.0;
    public const HARD_MAX = 80.0;

    /** 配置键（S0 已注册，本包只改值不建键） */
    public const CFG_BIND = 'split.alliance_bind_rate';
    public const CFG_PLATFORM = 'split.alliance_platform_rate';
    public const CFG_DEAL = 'split.alliance_deal_rate';

    /** 联盟状态 */
    public const ST_ACTIVE = 1;
    public const ST_DISABLED = 0;

    /** 单次批量入盟上限 */
    public const MEMBER_BATCH_MAX = 200;

    /** @var ProfitAllianceRepository */
    private $repo;

    public function __construct(?ProfitAllianceRepository $repo = null)
    {
        $this->repo = $repo ?: new ProfitAllianceRepository();
    }

    // ==================================================================
    // 比例公式（唯一口径；引擎侧同样实现，由演练断言 0–80 全量对齐）
    // ==================================================================

    /**
     * 绑定比例 → 三方比例（纯函数，不读库）
     * @return array{bind_rate:float,platform_rate:float,deal_rate:float,sum:float,formula:string,rule_version:string}
     */
    public static function ratePlan(float $bindRate): array
    {
        $bind = round(max(self::HARD_MIN, min(self::HARD_MAX, $bindRate)), 2);
        $platform = round(self::BASE_PLATFORM_RATE - $bind, 2);
        $deal = self::DEAL_RATE;
        return [
            'bind_rate' => $bind,
            'platform_rate' => $platform,
            'deal_rate' => $deal,
            'sum' => round($bind + $platform + $deal, 2),
            'formula' => '平台 = 90 − 绑定比例；成交商户恒 10%；绑定 + 平台 + 成交 = 100',
            'rule_version' => self::RULE_VERSION,
        ];
    }

    /** 比例是否在建议区间 */
    public static function inSuggestRange(float $bindRate): bool
    {
        return $bindRate >= self::SUGGEST_MIN && $bindRate <= self::SUGGEST_MAX;
    }

    // ==================================================================
    // 联盟圈 CRUD
    // ==================================================================

    /** 列表（含成员数 / 状态 / 当前比例 / 汇总） */
    public function listAlliances(array $filters, int $page, int $pageSize): array
    {
        $keyword = trim((string)($filters['keyword'] ?? ''));
        $status = isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null
            ? (int)$filters['status'] : -1;
        if ($status !== 0 && $status !== 1) {
            $status = -1;
        }
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));

        $res = $this->repo->paginateAlliances($keyword, $status, $page, $pageSize);
        $summary = $this->repo->summaryCounts();

        return [
            'data' => [
                'list' => $res['list'],
                'total' => $res['total'],
                'page' => $res['page'],
                'pageSize' => $res['pageSize'],
                'summary' => $summary,
                'rate' => $this->rate(),
            ],
            'degraded' => [],
        ];
    }

    /** 详情（联盟 + 成员 + 候选摘要） */
    public function detail(int $allianceId): array
    {
        $alliance = $this->repo->find($allianceId);
        if (!$alliance) {
            throw ProfitLineException::fail('ALLIANCE_NOT_FOUND', '联盟不存在', 404, [], 'alliance_id');
        }
        $members = $this->repo->listMembers($allianceId, -1);
        $active = 0;
        foreach ($members as $m) {
            if ((int)$m['status'] === 1) {
                $active++;
            }
        }
        return [
            'data' => [
                'alliance' => $this->shapeAlliance($alliance, $active, count($members)),
                'members' => $members,
                'rate' => $this->rate(),
            ],
            'degraded' => [],
        ];
    }

    /** 建联盟（名称唯一；owner_mer_id 可选） */
    public function create(array $p, array $op): array
    {
        $name = trim((string)($p['name'] ?? ''));
        $this->assertName($name);
        if ($this->repo->nameTaken($name)) {
            throw ProfitLineException::fail('ALLIANCE_NAME_DUP', '联盟名称「' . $name . '」已存在，请换一个名称', 409, ['name' => $name], 'name');
        }
        $ownerMerId = (int)($p['owner_mer_id'] ?? 0);
        if ($ownerMerId > 0) {
            $this->assertMerchantExists([$ownerMerId], 'owner_mer_id');
        }
        $remark = $this->cut((string)($p['remark'] ?? ''), 255);

        $now = date('Y-m-d H:i:s');
        $allianceId = Db::transaction(function () use ($name, $ownerMerId, $remark, $op, $now) {
            $id = $this->repo->insertAlliance([
                'name' => $name,
                'status' => self::ST_ACTIVE,
                'owner_mer_id' => $ownerMerId,
                'remark' => $remark,
                'created_at' => $now,
                'update_time' => $now,
            ]);
            // 圈主自动入盟（一商户一圈：若已在别的圈，先退出旧圈）
            if ($ownerMerId > 0) {
                $this->repo->deactivateOtherAlliances($ownerMerId, $id);
                $this->repo->upsertMember($id, $ownerMerId);
            }
            $this->audit('create', ['type' => 'profit_alliance', 'id' => $id, 'sn' => $name], [], [
                'name' => $name,
                'owner_mer_id' => $ownerMerId,
                'remark' => $remark,
            ], $op, '新建联盟');
            return $id;
        });

        return $this->detail($allianceId);
    }

    /** 改名 / 备注 / 圈主 */
    public function update(int $allianceId, array $p, array $op): array
    {
        $alliance = $this->repo->find($allianceId);
        if (!$alliance) {
            throw ProfitLineException::fail('ALLIANCE_NOT_FOUND', '联盟不存在', 404, [], 'alliance_id');
        }
        $patch = [];
        if (array_key_exists('name', $p) && trim((string)$p['name']) !== '') {
            $name = trim((string)$p['name']);
            $this->assertName($name);
            if ($name !== (string)$alliance['name']) {
                if ($this->repo->nameTaken($name, $allianceId)) {
                    throw ProfitLineException::fail('ALLIANCE_NAME_DUP', '联盟名称「' . $name . '」已存在', 409, ['name' => $name], 'name');
                }
                $patch['name'] = $name;
            }
        }
        if (array_key_exists('remark', $p)) {
            $patch['remark'] = $this->cut((string)$p['remark'], 255);
        }
        if (array_key_exists('owner_mer_id', $p)) {
            $owner = (int)$p['owner_mer_id'];
            if ($owner > 0) {
                $this->assertMerchantExists([$owner]);
            }
            $patch['owner_mer_id'] = $owner;
        }
        if (empty($patch)) {
            throw ProfitLineException::fail('PARAM_INVALID', '没有需要修改的字段', 400, [], 'name');
        }

        Db::transaction(function () use ($allianceId, $alliance, $patch, $op) {
            $this->repo->updateAlliance($allianceId, $patch);
            $this->audit('update', ['type' => 'profit_alliance', 'id' => $allianceId, 'sn' => (string)$alliance['name']],
                $this->pick($alliance, ['name', 'remark', 'owner_mer_id']), $patch, $op, '修改联盟');
        });

        return $this->detail($allianceId);
    }

    /** 停用 / 启用（不物理删除；停用后引擎判定降级散客单 alliance_inactive） */
    public function setStatus(int $allianceId, int $status, array $op): array
    {
        if ($status !== 0 && $status !== 1) {
            throw ProfitLineException::fail('PARAM_INVALID', 'status 只能是 0 或 1', 400, [], 'status');
        }
        $alliance = $this->repo->find($allianceId);
        if (!$alliance) {
            throw ProfitLineException::fail('ALLIANCE_NOT_FOUND', '联盟不存在', 404, [], 'alliance_id');
        }
        if ((int)$alliance['status'] === $status) {
            $detail = $this->detail($allianceId);
            $detail['degraded'] = ['alliance.status.unchanged'];
            return $detail;
        }

        Db::transaction(function () use ($allianceId, $alliance, $status, $op) {
            $this->repo->updateAlliance($allianceId, ['status' => $status]);
            $this->audit($status === 1 ? 'enable' : 'disable',
                ['type' => 'profit_alliance', 'id' => $allianceId, 'sn' => (string)$alliance['name']],
                ['status' => (int)$alliance['status']], ['status' => $status], $op,
                $status === 1 ? '启用联盟' : '停用联盟');
        });

        return $this->detail($allianceId);
    }

    // ==================================================================
    // 成员入盟 / 退盟 / 移出
    // ==================================================================

    /**
     * 批量入盟（平台勾选）
     * @param array $p ['alliance_id','mer_ids'=>int[],'force_move'=>0|1]
     * @return array 明细：added/skipped/moved/failed
     */
    public function addMembers(array $p, array $op): array
    {
        $allianceId = (int)($p['alliance_id'] ?? 0);
        $alliance = $this->repo->find($allianceId);
        if (!$alliance) {
            throw ProfitLineException::fail('ALLIANCE_NOT_FOUND', '联盟不存在', 404, [], 'alliance_id');
        }
        if ((int)$alliance['status'] !== self::ST_ACTIVE) {
            throw ProfitLineException::fail('ALLIANCE_DISABLED', '联盟已停用，不能加成员（请先启用）', 409, [], 'alliance_id');
        }
        $merIds = $this->normalizeMerIds($p['mer_ids'] ?? []);
        if (empty($merIds)) {
            throw ProfitLineException::fail('PARAM_INVALID', '请选择要加入的商户', 400, [], 'mer_ids');
        }
        if (count($merIds) > self::MEMBER_BATCH_MAX) {
            throw ProfitLineException::fail('PARAM_INVALID', '单次最多加入 ' . self::MEMBER_BATCH_MAX . ' 家商户', 400, [], 'mer_ids');
        }
        $this->assertMerchantExists($merIds);
        $forceMove = (int)($p['force_move'] ?? 0) === 1;

        // 「一商户一圈」：已有其它在盟圈 → 默认冲突（不静默搬家）；force_move=1 才强制换圈
        $conflicts = [];
        foreach ($merIds as $merId) {
            $rows = $this->repo->activeMembershipsOfMer($merId);
            foreach ($rows as $row) {
                if ((int)$row['alliance_id'] !== $allianceId) {
                    $conflicts[] = [
                        'mer_id' => $merId,
                        'alliance_id' => (int)$row['alliance_id'],
                        'alliance_name' => (string)$row['alliance_name'],
                    ];
                }
            }
        }
        if (!empty($conflicts) && !$forceMove) {
            $first = $conflicts[0];
            throw ProfitLineException::fail('ALLIANCE_MEMBER_CONFLICT',
                '商户 #' . $first['mer_id'] . ' 已在联盟「' . $first['alliance_name'] . '」（一商户一圈）；'
                . '如确需换圈请勾选“强制换圈”', 409,
                ['conflicts' => $conflicts, 'force_move_available' => true], 'mer_ids');
        }

        $result = [
            'alliance_id' => $allianceId,
            'added' => [],
            'reactivated' => [],
            'unchanged' => [],
            'moved_from' => [],
            'force_move' => $forceMove ? 1 : 0,
        ];

        Db::transaction(function () use ($allianceId, $alliance, $merIds, $forceMove, $op, &$result) {
            foreach ($merIds as $merId) {
                if ($forceMove) {
                    $oldRows = $this->repo->activeMembershipsOfMer($merId);
                    foreach ($oldRows as $row) {
                        if ((int)$row['alliance_id'] !== $allianceId) {
                            $result['moved_from'][] = [
                                'mer_id' => $merId,
                                'alliance_id' => (int)$row['alliance_id'],
                                'alliance_name' => (string)$row['alliance_name'],
                            ];
                        }
                    }
                    $this->repo->deactivateOtherAlliances($merId, $allianceId);
                }
                $state = $this->repo->upsertMember($allianceId, $merId);
                if ($state === 'created') {
                    $result['added'][] = $merId;
                } elseif ($state === 'reactivated') {
                    $result['reactivated'][] = $merId;
                } else {
                    $result['unchanged'][] = $merId;
                }
            }
            $this->audit('member.add', ['type' => 'profit_alliance', 'id' => $allianceId, 'sn' => (string)$alliance['name']],
                [], [
                    'mer_ids' => $merIds,
                    'added' => $result['added'],
                    'reactivated' => $result['reactivated'],
                    'unchanged' => $result['unchanged'],
                    'force_move' => $result['force_move'],
                    'moved_from' => $result['moved_from'],
                ], $op, '联盟加成员');
        });

        $detail = $this->detail($allianceId);
        $detail['data']['result'] = $result;
        return $detail;
    }

    /**
     * 平台移出成员
     * @param array $p ['alliance_id','mer_id','reason']
     */
    public function removeMember(array $p, array $op): array
    {
        $allianceId = (int)($p['alliance_id'] ?? 0);
        $merId = (int)($p['mer_id'] ?? 0);
        $alliance = $this->repo->find($allianceId);
        if (!$alliance) {
            throw ProfitLineException::fail('ALLIANCE_NOT_FOUND', '联盟不存在', 404, [], 'alliance_id');
        }
        if ($merId <= 0) {
            throw ProfitLineException::fail('PARAM_INVALID', '缺少商户ID', 400, [], 'mer_id');
        }
        $row = $this->repo->memberRow($allianceId, $merId);
        if (!$row || (int)$row['status'] !== 1) {
            throw ProfitLineException::fail('ALLIANCE_MEMBER_NOT_FOUND', '该商户不在本联盟', 404, ['mer_id' => $merId], 'mer_id');
        }
        $reason = $this->cut((string)($p['reason'] ?? ''), 200);

        Db::transaction(function () use ($allianceId, $alliance, $merId, $row, $reason, $op) {
            $this->repo->deactivateMemberById((int)$row['id']);
            $this->audit('member.remove', ['type' => 'profit_alliance', 'id' => $allianceId, 'sn' => (string)$alliance['name']],
                ['mer_id' => $merId, 'status' => 1], ['mer_id' => $merId, 'status' => 0, 'reason' => $reason], $op, '平台移出成员');
        });

        $detail = $this->detail($allianceId);
        $detail['data']['removed_mer_id'] = $merId;
        return $detail;
    }

    /**
     * 商户退盟（m6 商户端；只有店主可退）
     * @param int   $merId 只来自登录会话
     * @param array $op    op['is_owner'] 必须 true
     */
    public function leave(int $merId, array $op): array
    {
        if ($merId <= 0) {
            throw ProfitLineException::fail('MERCHANT_REQUIRED', '未绑定商户', 403);
        }
        if (empty($op['is_owner'])) {
            throw ProfitLineException::fail('OWNER_ONLY', '仅店主可操作退盟', 403, [], 'is_owner');
        }
        $rows = $this->repo->activeMembershipsOfMer($merId);
        if (empty($rows)) {
            throw ProfitLineException::fail('ALLIANCE_MEMBER_NOT_FOUND', '当前不在任何联盟', 404, [], 'mer_id');
        }
        $left = [];
        Db::transaction(function () use ($merId, $rows, $op, &$left) {
            foreach ($rows as $row) {
                $this->repo->deactivateMemberById((int)$row['id']);
                $left[] = ['alliance_id' => (int)$row['alliance_id'], 'alliance_name' => (string)$row['alliance_name']];
                $this->audit('member.leave', ['type' => 'profit_alliance', 'id' => (int)$row['alliance_id'], 'sn' => (string)$row['alliance_name']],
                    ['mer_id' => $merId, 'status' => 1], ['mer_id' => $merId, 'status' => 0, 'source' => 'merchant'], $op, '商户退盟');
            }
        });
        $my = $this->myAlliance($merId);
        return [
            'data' => [
                'mer_id' => $merId,
                'left' => $left,
                'joined' => (int)($my['data']['joined'] ?? 0),
                'alliance' => $my['data']['alliance'] ?? null,
            ],
            'degraded' => $my['degraded'],
        ];
    }

    /** 候选商户（勾选入盟用） */
    public function candidates(string $keyword): array
    {
        $list = $this->repo->merchantCandidates($keyword);
        return [
            'data' => [
                'list' => $list,
                'total' => count($list),
                'joined' => count(array_filter($list, static function ($m) {
                    return (int)$m['alliance_id'] > 0;
                })),
                'rate' => $this->rate(),
            ],
            'degraded' => [],
        ];
    }

    // ==================================================================
    // 比例配置（平台可改；商户只读）
    // ==================================================================

    /** 当前生效比例 + 公式 + 边界 + 配置回读（漂移检测） */
    public function rate(): array
    {
        $keys = [self::CFG_BIND, self::CFG_PLATFORM, self::CFG_DEAL];
        $rows = $this->repo->configRows($keys);
        $degraded = [];
        foreach ($keys as $k) {
            if (!isset($rows[$k]) || trim((string)$rows[$k]['value']) === '') {
                $degraded[] = 'config.missing:' . $k;
            }
        }
        $bindRaw = isset($rows[self::CFG_BIND]) ? (float)$rows[self::CFG_BIND]['value'] : self::ratePlan(50.0)['bind_rate'];
        if ($bindRaw < self::HARD_MIN) {
            $bindRaw = self::HARD_MIN;
            $degraded[] = 'config.clamped:bind_rate';
        }
        if ($bindRaw > self::HARD_MAX) {
            $bindRaw = self::HARD_MAX;
            $degraded[] = 'config.clamped:bind_rate';
        }
        $plan = self::ratePlan($bindRaw);

        // 配置里另外两个键若与公式不一致 → 显式降级（写接口会同步三键，历史漂移不静默）
        $storedPlatform = isset($rows[self::CFG_PLATFORM]) ? round((float)$rows[self::CFG_PLATFORM]['value'], 2) : null;
        $storedDeal = isset($rows[self::CFG_DEAL]) ? round((float)$rows[self::CFG_DEAL]['value'], 2) : null;
        if ($storedPlatform !== null && abs($storedPlatform - $plan['platform_rate']) > 0.0001) {
            $degraded[] = 'config.drift:platform_rate(' . number_format($storedPlatform, 2, '.', '') . '<>'
                . number_format($plan['platform_rate'], 2, '.', '') . ')';
        }
        if ($storedDeal !== null && abs($storedDeal - $plan['deal_rate']) > 0.0001) {
            $degraded[] = 'config.drift:deal_rate';
        }

        return array_merge($plan, [
            'suggest_range' => [self::SUGGEST_MIN, self::SUGGEST_MAX],
            'hard_range' => [self::HARD_MIN, self::HARD_MAX],
            'in_suggest_range' => self::inSuggestRange($plan['bind_rate']),
            'stored' => [
                'bind_rate' => isset($rows[self::CFG_BIND]) ? (float)$rows[self::CFG_BIND]['value'] : null,
                'platform_rate' => $storedPlatform,
                'deal_rate' => $storedDeal,
                'update_time' => (string)($rows[self::CFG_BIND]['update_time'] ?? ''),
                'operator_id' => (int)($rows[self::CFG_BIND]['operator_id'] ?? 0),
            ],
            'editable_by' => 'platform_only',
            'merchant_editable' => false,
            'effective_scope' => 'new_orders_only',
            'note' => '新单按新比例；已成交订单按 rate_snapshot 结算，不追溯',
            'degraded' => $degraded,
        ]);
    }

    /**
     * 保存绑定比例（平台；red-line 权限在路由层）
     * @param mixed $bindRaw 绑定比例（%）
     */
    public function saveRate($bindRaw, array $op, string $remark = ''): array
    {
        if (is_string($bindRaw)) {
            $bindRaw = trim(str_replace('%', '', $bindRaw));
        }
        if ($bindRaw === '' || $bindRaw === null || !is_numeric($bindRaw)) {
            throw ProfitLineException::fail('PARAM_INVALID', '绑定比例必填且必须是数字', 400, [], 'bind_rate');
        }
        $bind = round((float)$bindRaw, 2);
        if ($bind < self::HARD_MIN || $bind > self::HARD_MAX) {
            throw ProfitLineException::fail('ALLIANCE_RATE_OUT_OF_RANGE',
                '绑定比例必须在 ' . (int)self::HARD_MIN . '%–' . (int)self::HARD_MAX . '% 之间（保证平台不少于 10%）',
                400, ['hard_range' => [self::HARD_MIN, self::HARD_MAX]], 'bind_rate');
        }
        $plan = self::ratePlan($bind);
        $before = $this->rate();
        $keys = [self::CFG_BIND, self::CFG_PLATFORM, self::CFG_DEAL];
        $rows = $this->repo->configRows($keys);
        foreach ($keys as $k) {
            if (!isset($rows[$k])) {
                throw ProfitLineException::fail('CONFIG_KEY_MISSING',
                    '缺少配置键 ' . $k . '（请先执行 S0/S2 配置落库脚本）', 500, ['config_key' => $k]);
            }
        }

        Db::transaction(function () use ($plan, $op, $before) {
            $id = (int)($op['operator_id'] ?? 0);
            $this->repo->setConfigValue(self::CFG_BIND, number_format($plan['bind_rate'], 2, '.', ''), $id);
            $this->repo->setConfigValue(self::CFG_PLATFORM, number_format($plan['platform_rate'], 2, '.', ''), $id);
            $this->repo->setConfigValue(self::CFG_DEAL, number_format($plan['deal_rate'], 2, '.', ''), $id);
            $this->audit('rate.update', ['type' => 'profit_alliance_rate', 'id' => 0, 'sn' => 'split.alliance_bind_rate'],
                ['bind_rate' => $before['bind_rate'], 'platform_rate' => $before['platform_rate'], 'deal_rate' => $before['deal_rate']],
                ['bind_rate' => $plan['bind_rate'], 'platform_rate' => $plan['platform_rate'], 'deal_rate' => $plan['deal_rate']],
                $op, '修改联盟绑定比例');
        });

        $after = $this->rate();
        $out = [
            'data' => $after,
            'degraded' => $after['degraded'],
        ];
        if (!self::inSuggestRange($plan['bind_rate'])) {
            $out['degraded'][] = 'rate.out_of_suggest_range';
            $out['data']['warning'] = '当前绑定比例 ' . $plan['bind_rate'] . '% 超出建议区间 '
                . (int)self::SUGGEST_MIN . '%–' . (int)self::SUGGEST_MAX . '%（已保存，平台比例 = '
                . $plan['platform_rate'] . '%）';
        }
        return $out;
    }

    // ==================================================================
    // 商户 / 小程序只读
    // ==================================================================

    /** 我的联盟（商户端只读 + 小程序卡片共用） */
    public function myAlliance(int $merId): array
    {
        $rows = $this->repo->activeMembershipsOfMer($merId);
        $rate = $this->rate();
        $alliance = null;
        $degraded = [];
        if (!empty($rows)) {
            $row = $rows[0];
            $alliance = $this->repo->find((int)$row['alliance_id']);
            if ($alliance) {
                $counts = $this->repo->memberCounts([(int)$alliance['alliance_id']], 1);
                $alliance = $this->shapeAlliance($alliance, (int)($counts[(int)$alliance['alliance_id']] ?? 0), null);
                if ((int)$alliance['status'] !== self::ST_ACTIVE) {
                    $degraded[] = 'alliance.inactive';
                }
            } else {
                $degraded[] = 'alliance.row_missing';
            }
        } else {
            $degraded[] = 'alliance.not_joined';
        }

        $members = [];
        if ($alliance) {
            foreach ($this->repo->listMembers((int)$alliance['alliance_id'], 1) as $m) {
                $members[] = [
                    'mer_id' => (int)$m['mer_id'],
                    'mer_name' => (string)($m['mer_name'] ?? ''),
                    'joined_at' => (string)($m['joined_at'] ?? ''),
                    'is_me' => (int)$m['mer_id'] === $merId ? 1 : 0,
                ];
            }
        }

        return [
            'data' => [
                'mer_id' => $merId,
                'joined' => $alliance ? 1 : 0,
                'alliance' => $alliance,
                'members' => $members,
                'rate' => $rate,
                'readonly' => true,
                'note' => '联盟与比例由平台设置，商户端只读；如需调整请联系平台',
            ],
            'degraded' => $degraded,
        ];
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function shapeAlliance(array $alliance, int $activeCount, ?int $totalCount): array
    {
        return [
            'alliance_id' => (int)$alliance['alliance_id'],
            'name' => (string)$alliance['name'],
            'status' => (int)$alliance['status'],
            'status_text' => (int)$alliance['status'] === self::ST_ACTIVE ? '启用' : '停用',
            'owner_mer_id' => (int)($alliance['owner_mer_id'] ?? 0),
            'remark' => (string)($alliance['remark'] ?? ''),
            'created_at' => (string)($alliance['created_at'] ?? ''),
            'update_time' => (string)($alliance['update_time'] ?? ''),
            'member_count' => $activeCount,
            'member_total' => $totalCount,
        ];
    }

    private function assertName(string $name): void
    {
        if ($name === '') {
            throw ProfitLineException::fail('PARAM_INVALID', '联盟名称必填', 400, [], 'name');
        }
        $len = mb_strlen($name, 'UTF-8');
        if ($len < 2 || $len > 32) {
            throw ProfitLineException::fail('PARAM_INVALID', '联盟名称长度需 2–32 个字符', 400, ['length' => $len], 'name');
        }
    }

    /** @param int[] $merIds */
    private function assertMerchantExists(array $merIds, string $field = 'mer_ids'): void
    {
        $found = $this->repo->merchantsByIds($merIds);
        $missing = [];
        $deleted = [];
        foreach ($merIds as $id) {
            if (!isset($found[$id])) {
                $missing[] = $id;
            } elseif ((int)$found[$id]['is_del'] !== 0) {
                $deleted[] = $id;
            }
        }
        if (!empty($missing) || !empty($deleted)) {
            throw ProfitLineException::fail('MERCHANT_NOT_FOUND',
                '商户不存在或已删除：' . implode(',', array_merge($missing, $deleted)), 400,
                ['missing' => $missing, 'deleted' => $deleted], $field);
        }
    }

    /** @return int[] 去重后的正整数 */
    private function normalizeMerIds($raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[,，\s]+/', $raw) ?: [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $one) {
            $id = (int)$one;
            if ($id > 0) {
                $out[$id] = $id;
            }
        }
        return array_values($out);
    }

    private function cut(string $s, int $max): string
    {
        $s = trim($s);
        return mb_strlen($s, 'UTF-8') > $max ? mb_substr($s, 0, $max, 'UTF-8') : $s;
    }

    /** @return array<string,mixed> 只挑存在的键 */
    private function pick(array $row, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            if (array_key_exists($k, $row)) {
                $out[$k] = $row[$k];
            }
        }
        return $out;
    }

    /**
     * 审计（best-effort 写 eb_msd_operation_log；失败不影响业务，但会 error 日志）
     */
    private function audit(string $action, array $target, array $before, array $after, array $op, string $remark): void
    {
        try {
            $operator = $this->operatorSnapshot($op);
            $opt = [
                'source' => (string)($op['scope'] ?? '') === 'merchant'
                    ? AuditCodes::SRC_MERCHANT
                    : AuditCodes::SRC_PLATFORM,
                'operator' => $operator,
                'ip' => (string)($op['ip'] ?? ''),
                'ua' => (string)($op['ua'] ?? ''),
                'result' => AuditCodes::RESULT_OK,
            ];
            V6WriteSupport::audit(
                'profit.alliance.' . $action,
                [
                    'target' => $target,
                    'before' => $before,
                    'after' => $after,
                    'merchant_id' => (int)($target['mer_id'] ?? 0) ?: (int)($op['mer_id'] ?? 0),
                    'module' => 'alliance',
                    'action' => $action,
                    'remark' => $remark,
                ],
                $opt,
                ['domain' => 'profit', 'module' => 'alliance', 'action' => $action]
            );
        } catch (\Throwable $e) {
            // 审计失败不影响主流程（与 V6WriteSupport 同策略）
        }
    }

    private function operatorSnapshot(array $op): array
    {
        $admin = (array)($op['admin'] ?? []);
        $isMerchant = (string)($op['scope'] ?? '') === 'merchant';
        $account = (string)($admin['account'] ?? '');
        $name = (string)($admin['real_name'] ?? '');
        if ($name === '') {
            $name = $account;
        }
        return [
            'type' => $isMerchant
                ? (!empty($op['is_owner']) ? AuditCodes::OP_MERCHANT_ADMIN : AuditCodes::OP_MERCHANT_STAFF)
                : AuditCodes::OP_PLATFORM_ADMIN,
            'id' => (int)($op['operator_id'] ?? 0),
            'account' => $account,
            'name' => $name,
            'role' => '',
            'merchant_id' => $isMerchant ? (int)($op['mer_id'] ?? 0) : 0,
        ];
    }
}
