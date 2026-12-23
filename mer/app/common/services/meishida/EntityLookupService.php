<?php
// +----------------------------------------------------------------------
// | 每食达 P0：统一对象双向检索（lookup）服务
// | 接口（契约：_inbox\B1\后台优化-双向检索与归属体系方案-20261215.md §3）：
// |   GET /sys/meishida/lookup/merchants  商户：公司名/店铺名/ID/信用代码/手机号/账号
// |   GET /sys/meishida/lookup/users      用户：姓名/昵称/手机号/UID/账号 + 角色/员工上下文
// |   GET /sys/meishida/lookup/owners     归属人：资格校验（OwnerQualificationService）
// | 安全：仅平台管理员（控制器校验 is_agent=0 + 节点）；限流 60 次/分/管理员；手机号仅精确 11 位；
// |       响应白名单 + 手机号/账号/信用代码脱敏（不下发完整号码）；kw 只做文本包含，不拼 SQL；
// |       日志不记完整 kw/手机号；错误不暴露表名/SQL/DDL/开关 key。
// | 数据口径（P0，不改表）：公司全称/信用代码读 beta_apply.profile_json（按 mer_id 取最新非空、is_del=0）；
// |       商户城市 mer_city 为空时回落 beta_apply.city 原文，仅展示不用于校验。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class EntityLookupService
{
    // 关键词上限：文本包含匹配需支持长公司全称（营业执照全称可达 70+ 字；P0 热修 32→80，不改精确匹配规则）
    const MAX_KW_LEN = 80;
    const DEFAULT_LIMIT = 20;
    const MAX_LIMIT = 50;
    const MAX_IDS = 50;
    const RATE_LIMIT_PER_MIN = 60;
    const RATE_WINDOW = 70;
    const SLOW_MS = 500;

    const HINT_MERCHANT = '输入公司名称 / 商户ID / 统一社会信用代码 / 手机号搜索';
    const HINT_USER = '输入姓名 / 昵称 / 手机号 / UID 搜索';
    const HINT_OWNER = '输入归属人姓名 / 手机号 / UID 搜索';
    const HINT_NO_MERCHANT = '未找到匹配的商户，请核对公司全称/商户ID；新商户请先到「商户入驻审核」处理';
    const HINT_NO_USER = '未找到匹配的用户，请核对姓名/昵称/手机号/UID';
    const HINT_SHORT = '请输入至少 2 个字的名称，或输入 ID / 11 位手机号 / 18 位统一社会信用代码精确搜索';

    const MERCHANT_MATCH_PRIORITY = [
        'ids' => 0,
        'exact_id' => 0,
        'exact_credit_code' => 1,
        'exact_phone' => 2,
        'exact_account' => 2,
        'exact_name' => 3,
        'exact_company' => 3,
        'prefix_name' => 4,
        'prefix_company' => 4,
        'contains_name' => 5,
        'contains_company' => 5,
        'browse' => 9,
    ];

    const USER_MATCH_PRIORITY = [
        'ids' => 0,
        'exact_uid' => 0,
        'exact_phone' => 1,
        'exact_account' => 1,
        'exact_name' => 2,
        'prefix_name' => 3,
        'contains_name' => 4,
        'candidate' => 6,
    ];

    // ==================================================================
    // 限流（60 次/分/管理员；Redis/缓存不可用 fail-open）
    // ==================================================================
    public function allowRequest(int $adminId): bool
    {
        $key = 'msd:lookup:rl:' . $adminId . ':' . (int)floor(time() / 60);
        try {
            $n = (int)Cache::get($key, 0) + 1;
            Cache::set($key, $n, self::RATE_WINDOW);
            if ($n > self::RATE_LIMIT_PER_MIN) {
                try {
                    Log::write('meishida lookup rate limited: admin#' . $adminId, 'warning');
                } catch (\Throwable $e) {
                }
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            // fail-open：缓存/Redis 异常不阻断查询；只记异常摘要（不含 kw/手机号）
            try {
                Log::write('meishida lookup rate-limit unavailable: ' . get_class($e), 'warning');
            } catch (\Throwable $e2) {
            }
            return true;
        }
    }

    // ==================================================================
    // 商户检索
    // ==================================================================
    public function merchants(array $params): array
    {
        $t0 = microtime(true);
        $kw = $this->cleanKw($params['kw'] ?? '');
        $limit = $this->parseLimit($params['limit'] ?? null);
        $page = $this->parsePage($params['page'] ?? null);
        $idsRaw = trim((string)($params['ids'] ?? ''));
        $ids = $this->parseIds($params['ids'] ?? '');
        $status = strtolower(trim((string)($params['status'] ?? 'enabled')));
        if (!in_array($status, ['enabled', 'all'], true)) {
            throw new ValidateException('状态筛选不合法');
        }
        if ($this->toBool($params['include_disabled'] ?? false)) $status = 'all';
        $exact = $this->toBool($params['exact'] ?? false);

        $all = $this->loadAllMerchants();
        $alive = [];
        foreach ($all as $m) {
            if ((int)$m['is_del'] === 0) $alive[(int)$m['mer_id']] = $m;
        }
        list($companyMap, $creditMap, $betaCityMap) = $this->loadBetaApplyMeta();
        $accountMap = $this->loadMerchantAccountMap();

        // ids 回显：忽略 kw/status/exact，按传入顺序；不存在/已删省略
        if ($idsRaw !== '') {
            $rows = [];
            $missing = 0;
            foreach ($ids as $id) {
                if (!isset($alive[$id])) {
                    $missing++;
                    continue;
                }
                $rows[] = $this->formatMerchant($alive[$id], $companyMap, $creditMap, $betaCityMap, $accountMap, 'ids');
            }
            $this->logSlow('merchants', $t0, $kw);
            return [
                'list' => $rows,
                'has_more' => false,
                'hint' => $missing > 0 ? ('有 ' . $missing . ' 个商户不存在或已删除，已省略') : '',
            ];
        }

        $info = $this->analyzeKw($kw);
        if ($info['kind'] === 'short') {
            $this->logSlow('merchants', $t0, $kw);
            return ['list' => [], 'has_more' => false, 'hint' => self::HINT_SHORT];
        }

        // 候选池：exact=1 时停用/未营业也参与精确匹配（已删不返回）；普通查询按 status
        if ($exact || $status === 'all') {
            $pool = $alive;
        } else {
            $pool = [];
            foreach ($alive as $mid => $m) {
                if ((int)$m['status'] === 1 && (int)$m['mer_state'] === 1) $pool[$mid] = $m;
            }
        }

        if ($info['kind'] === 'empty') {
            if ($exact) {
                $this->logSlow('merchants', $t0, $kw);
                return ['list' => [], 'has_more' => false,
                    'hint' => '请输入要精确匹配的品牌ID / 统一社会信用代码 / 手机号 / 公司全称'];
            }
            $rows = [];
            foreach ($pool as $m) {
                $rows[] = $this->formatMerchant($m, $companyMap, $creditMap, $betaCityMap, $accountMap, 'browse');
            }
            $this->sortMerchants($rows, true);
            $pg = $this->paginate($rows, $page, $limit);
            $pg['hint'] = $status === 'all' ? '' : self::HINT_MERCHANT;
            $this->logSlow('merchants', $t0, $kw);
            return $pg;
        }

        if ($info['kind'] === 'none') {
            $this->logSlow('merchants', $t0, $kw);
            return ['list' => [], 'has_more' => false, 'hint' => self::HINT_NO_MERCHANT];
        }

        $rows = [];
        foreach ($pool as $m) {
            $match = $this->matchMerchant($m, $info, $companyMap, $creditMap, $accountMap, $exact);
            if ($match === '') continue;
            $rows[] = $this->formatMerchant($m, $companyMap, $creditMap, $betaCityMap, $accountMap, $match);
        }
        $this->sortMerchants($rows, false);
        $pg = $this->paginate($rows, $page, $limit);
        $hint = '';
        if (empty($pg['list'])) {
            $hint = self::HINT_NO_MERCHANT;
            // 有匹配但被状态过滤掉：给出可操作提示
            if (!$exact && $status !== 'all') {
                foreach ($alive as $m) {
                    if ((int)$m['status'] === 1 && (int)$m['mer_state'] === 1) continue;
                    if ($this->matchMerchant($m, $info, $companyMap, $creditMap, $accountMap, false) !== '') {
                        $hint = '匹配到的商户已停用或未营业；如需查看请切换「含停用」';
                        break;
                    }
                }
            }
        }
        $pg['hint'] = $hint;
        $this->logSlow('merchants', $t0, $kw);
        return $pg;
    }

    // ==================================================================
    // 用户检索
    // ==================================================================
    public function users(array $params): array
    {
        $t0 = microtime(true);
        $kw = $this->cleanKw($params['kw'] ?? '');
        $limit = $this->parseLimit($params['limit'] ?? null);
        $page = $this->parsePage($params['page'] ?? null);
        $idsRaw = trim((string)($params['ids'] ?? ''));
        $ids = $this->parseIds($params['ids'] ?? '');
        $statusRaw = strtolower(trim((string)($params['status'] ?? '')));
        if ($statusRaw === '') $statusRaw = 'active';
        if (!in_array($statusRaw, ['active', 'all'], true)) {
            throw new ValidateException('状态筛选不合法');
        }
        $statusParam = $statusRaw;
        $scope = strtolower(trim((string)($params['scope'] ?? 'all')));
        if (!in_array($scope, ['all', 'role', 'owner', 'merchant_staff'], true)) {
            throw new ValidateException('查询范围不合法');
        }
        $roleKey = trim((string)($params['role_key'] ?? ''));
        $ownerType = trim((string)($params['owner_type'] ?? ''));
        $merId = max(0, (int)($params['mer_id'] ?? 0));
        $exact = $this->toBool($params['exact'] ?? false);
        $qualifiedOnly = $this->toBool($params['qualified_only'] ?? false);
        if ($roleKey !== '' && !isset(OwnershipMeta::ROLE_LABELS[$roleKey])) {
            throw new ValidateException('角色不合法');
        }
        if ($ownerType !== '' && !isset(OwnershipMeta::OWNER_TYPE_LABELS[$ownerType])) {
            throw new ValidateException('归属类型不合法');
        }
        if ($scope === 'all') {
            if ($roleKey !== '') $scope = 'role';
            elseif ($ownerType !== '') $scope = 'owner';
        }

        // 归属人候选复用 owners（返回结构含 qualified/qualified_reason/region/profile/warnings）
        if ($scope === 'owner') {
            if ($ownerType === '') throw new ValidateException('归属人查询需指定归属类型');
            return $this->owners([
                'owner_type' => $ownerType,
                'kw' => $kw,
                'mer_id' => $merId,
                'ids' => $idsRaw,
                'qualified_only' => $qualifiedOnly ? 1 : 0,
                'limit' => $limit,
                'page' => $page,
            ]);
        }

        $users = $this->loadAllUsers();
        $includeDisabled = $exact || $statusParam === 'all';

        // ids 回显（忽略 kw/scope，按传入顺序；不存在省略）
        if ($idsRaw !== '') {
            $items = [];
            $missing = 0;
            foreach ($ids as $id) {
                if (!isset($users[$id])) {
                    $missing++;
                    continue;
                }
                $items[] = ['user' => $users[$id], 'match' => 'ids', 'check' => null];
            }
            $rows = $this->decorateUsers($items, $merId);
            $pg = $this->paginate($rows, $page, $limit);
            $pg['hint'] = $missing > 0 ? ('有 ' . $missing . ' 个用户不存在，已省略') : '';
            $this->logSlow('users', $t0, $kw);
            return $pg;
        }

        $info = $this->analyzeKw($kw);
        if ($info['kind'] === 'short') {
            $this->logSlow('users', $t0, $kw);
            return ['list' => [], 'has_more' => false, 'hint' => self::HINT_SHORT];
        }

        // ---------- scope=role：角色持有人优先/过滤 ----------
        if ($scope === 'role') {
            $family = $roleKey !== '' ? (OwnershipMeta::ROLE_FAMILIES[$roleKey] ?? [$roleKey]) : null;
            $candidateUids = $this->roleCandidateUids($family, $merId);
            if (empty($candidateUids)) {
                $this->logSlow('users', $t0, $kw);
                return ['list' => [], 'has_more' => false,
                    'hint' => $roleKey !== ''
                        ? ('暂无「' . OwnershipMeta::roleName($roleKey) . '」的有效用户：请先通过「角色入驻审核」或对应管理页开通资格')
                        : '暂无有效角色用户'];
            }
            $candidateSet = array_flip($candidateUids);
            $items = [];
            if ($info['kind'] === 'empty') {
                if ($exact) {
                    $this->logSlow('users', $t0, $kw);
                    return ['list' => [], 'has_more' => false, 'hint' => '请输入要精确匹配的姓名 / 手机号 / UID'];
                }
                foreach ($candidateUids as $uid) {
                    if (!isset($users[$uid])) continue;
                    if (!$includeDisabled && (int)$users[$uid]['status'] !== 1) continue;
                    $items[] = ['user' => $users[$uid], 'match' => 'candidate', 'check' => null];
                }
            } elseif ($info['kind'] === 'none' || $info['kind'] === 'credit') {
                $this->logSlow('users', $t0, $kw);
                return ['list' => [], 'has_more' => false, 'hint' => self::HINT_NO_USER];
            } else {
                foreach ($users as $u) {
                    $uid = (int)$u['uid'];
                    if (!isset($candidateSet[$uid])) continue;
                    if (!$includeDisabled && (int)$u['status'] !== 1) continue;
                    $match = $this->matchUser($u, $info, $exact);
                    if ($match === '') continue;
                    $items[] = ['user' => $u, 'match' => $match, 'check' => null];
                }
            }
            $rows = $this->decorateUsers($items, $merId);
            $this->sortUsers($rows);
            $pg = $this->paginate($rows, $page, $limit);
            $pg['hint'] = empty($pg['list'])
                ? ($info['kind'] === 'empty'
                    ? ('暂无「' . ($roleKey !== '' ? OwnershipMeta::roleName($roleKey) : '角色') . '」的有效用户')
                    : ('未找到匹配的' . ($roleKey !== '' ? OwnershipMeta::roleName($roleKey) : '角色用户') . '：请核对姓名/手机号/UID，或先到「角色入驻审核」开通资格'))
                : '';
            $this->logSlow('users', $t0, $kw);
            return $pg;
        }

        // ---------- scope=merchant_staff：商户在职员工 ----------
        if ($scope === 'merchant_staff') {
            $staffRows = Db::name('meishida_merchant_staff')->where('is_del', 0)
                ->order('id asc')->field('uid,mer_id,role')->select()->toArray();
            $staffUids = [];
            foreach ($staffRows as $r) {
                if ($merId > 0 && (int)$r['mer_id'] !== $merId) continue;
                $uid = (int)$r['uid'];
                if (!in_array($uid, $staffUids, true)) $staffUids[] = $uid;
            }
            if (empty($staffUids)) {
                $this->logSlow('users', $t0, $kw);
                return ['list' => [], 'has_more' => false,
                    'hint' => $merId > 0 ? '该商户暂无在职员工' : '暂无商户员工'];
            }
            $staffSet = array_flip($staffUids);
            $items = [];
            if ($info['kind'] === 'empty') {
                if ($exact) {
                    $this->logSlow('users', $t0, $kw);
                    return ['list' => [], 'has_more' => false, 'hint' => '请输入要精确匹配的姓名 / 手机号 / UID'];
                }
                foreach ($staffUids as $uid) {
                    if (!isset($users[$uid])) continue;
                    if (!$includeDisabled && (int)$users[$uid]['status'] !== 1) continue;
                    $items[] = ['user' => $users[$uid], 'match' => 'candidate', 'check' => null];
                }
            } elseif ($info['kind'] === 'none' || $info['kind'] === 'credit') {
                $this->logSlow('users', $t0, $kw);
                return ['list' => [], 'has_more' => false, 'hint' => self::HINT_NO_USER];
            } else {
                foreach ($users as $u) {
                    $uid = (int)$u['uid'];
                    if (!isset($staffSet[$uid])) continue;
                    if (!$includeDisabled && (int)$u['status'] !== 1) continue;
                    $match = $this->matchUser($u, $info, $exact);
                    if ($match === '') continue;
                    $items[] = ['user' => $u, 'match' => $match, 'check' => null];
                }
            }
            $rows = $this->decorateUsers($items, $merId);
            $this->sortUsers($rows);
            $pg = $this->paginate($rows, $page, $limit);
            $pg['hint'] = empty($pg['list']) ? '未找到匹配的商户员工，请核对姓名/手机号/UID' : '';
            $this->logSlow('users', $t0, $kw);
            return $pg;
        }

        // ---------- scope=all：按关键词搜索 ----------
        if ($info['kind'] === 'empty') {
            $this->logSlow('users', $t0, $kw);
            return ['list' => [], 'has_more' => false, 'hint' => self::HINT_USER];
        }
        if ($info['kind'] === 'none' || $info['kind'] === 'credit') {
            $this->logSlow('users', $t0, $kw);
            return ['list' => [], 'has_more' => false, 'hint' => self::HINT_NO_USER];
        }
        $items = [];
        $disabledMatched = 0;
        foreach ($users as $u) {
            $match = $this->matchUser($u, $info, $exact);
            if ($match === '') continue;
            if (!$includeDisabled && (int)$u['status'] !== 1) {
                $disabledMatched++;
                continue;
            }
            $items[] = ['user' => $u, 'match' => $match, 'check' => null];
        }
        $rows = $this->decorateUsers($items, $merId);
        $this->sortUsers($rows);
        $pg = $this->paginate($rows, $page, $limit);
        $hint = '';
        if (empty($pg['list'])) {
            $hint = (!$includeDisabled && $disabledMatched > 0)
                ? '匹配到的用户已停用；如需查看请切换「含停用」'
                : self::HINT_NO_USER;
        }
        $pg['hint'] = $hint;
        $this->logSlow('users', $t0, $kw);
        return $pg;
    }

    // ==================================================================
    // 归属人候选（资格校验）
    // ==================================================================
    public function owners(array $params): array
    {
        $t0 = microtime(true);
        $ownerType = trim((string)($params['owner_type'] ?? ''));
        if ($ownerType === '' || !isset(OwnershipMeta::OWNER_TYPE_LABELS[$ownerType])) {
            throw new ValidateException('归属类型不合法');
        }
        if ($ownerType === 'platform') {
            return ['list' => [], 'has_more' => false, 'hint' => '平台直营无需选择归属人'];
        }
        $typeName = OwnershipMeta::ownerTypeName($ownerType);
        $kw = $this->cleanKw($params['kw'] ?? '');
        $limit = $this->parseLimit($params['limit'] ?? null);
        $page = $this->parsePage($params['page'] ?? null);
        $idsRaw = trim((string)($params['ids'] ?? ''));
        $ids = $this->parseIds($params['ids'] ?? '');
        $merId = max(0, (int)($params['mer_id'] ?? 0));
        $qualifiedOnly = $this->toBool($params['qualified_only'] ?? false);
        $exact = $this->toBool($params['exact'] ?? false);
        if ($merId > 0) {
            $m = Db::name('merchant')->where('mer_id', $merId)->field('mer_id,is_del')->find();
            if (!$m || (int)$m['is_del'] !== 0) throw new ValidateException('品牌不存在或已删除，请重新选择');
        }
        $users = $this->loadAllUsers();
        $qual = app()->make(OwnerQualificationService::class);
        $noMatchHint = '未找到匹配的' . $typeName . '，请核对姓名/手机号/UID；如尚未开通资格，请先到「区域合伙人」/「服务商管理」/「角色入驻审核」办理';

        // ids 回显：按传入顺序，不存在省略；仍做资格校验
        if ($idsRaw !== '') {
            $items = [];
            $missing = 0;
            foreach ($ids as $id) {
                if (!isset($users[$id])) {
                    $missing++;
                    continue;
                }
                $check = $qual->check($ownerType, $id, $merId, $users[$id]);
                if ($qualifiedOnly && !$check['qualified']) continue;
                $items[] = ['user' => $users[$id], 'match' => 'ids', 'check' => $check];
            }
            $rows = $this->decorateUsers($items, $merId);
            $pg = $this->paginate($rows, $page, $limit);
            $pg['hint'] = $missing > 0 ? ('有 ' . $missing . ' 个用户不存在，已省略') : '';
            $this->logSlow('owners', $t0, $kw);
            return $pg;
        }

        $info = $this->analyzeKw($kw);
        if ($info['kind'] === 'short') {
            $this->logSlow('owners', $t0, $kw);
            return ['list' => [], 'has_more' => false, 'hint' => '请输入至少 2 个字的姓名，或 11 位手机号 / UID 精确搜索'];
        }

        $items = [];
        if ($info['kind'] === 'empty') {
            if ($exact) {
                $this->logSlow('owners', $t0, $kw);
                return ['list' => [], 'has_more' => false, 'hint' => '请输入要精确匹配的姓名 / 手机号 / UID'];
            }
            $uids = $this->ownerCandidateUids($ownerType);
            foreach ($uids as $uid) {
                if (!isset($users[$uid])) continue;
                $items[] = ['user' => $users[$uid], 'match' => 'candidate',
                    'check' => $qual->check($ownerType, $uid, $merId, $users[$uid])];
            }
            if ($qualifiedOnly) {
                $items = array_values(array_filter($items, function ($it) {
                    return !empty($it['check']['qualified']);
                }));
            }
            $rows = $this->decorateUsers($items, $merId);
            $this->sortUsers($rows);
            $pg = $this->paginate($rows, $page, $limit);
            $pg['hint'] = empty($pg['list'])
                ? ('暂无可选的' . $typeName . '：请先在「区域合伙人」/「服务商管理」/「角色入驻审核」开通资格')
                : '';
            $this->logSlow('owners', $t0, $kw);
            return $pg;
        }
        if ($info['kind'] === 'none' || $info['kind'] === 'credit') {
            $this->logSlow('owners', $t0, $kw);
            return ['list' => [], 'has_more' => false, 'hint' => $noMatchHint];
        }

        // 关键词搜索：以用户为底（含停用/到期，逐人做资格校验）
        foreach ($users as $u) {
            $match = $this->matchUser($u, $info, $exact);
            if ($match === '') continue;
            $check = $qual->check($ownerType, (int)$u['uid'], $merId, $u);
            if ($qualifiedOnly && !$check['qualified']) continue;
            $items[] = ['user' => $u, 'match' => $match, 'check' => $check];
        }
        $rows = $this->decorateUsers($items, $merId);
        $this->sortUsers($rows);
        $pg = $this->paginate($rows, $page, $limit);
        $pg['hint'] = empty($pg['list']) ? $noMatchHint : '';
        $this->logSlow('owners', $t0, $kw);
        return $pg;
    }

    // ==================================================================
    // 商户数据装配
    // ==================================================================
    private function loadAllMerchants(): array
    {
        $rows = Db::name('merchant')
            ->field('mer_id,mer_name,mer_city,mer_phone,status,mer_state,is_del')
            ->order('mer_id asc')->select()->toArray();
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['mer_id']] = $r;
        }
        return $map;
    }

    /** 公司全称/信用代码/城市回落（beta_apply.profile_json，按 mer_id 取最新非空；is_del=0） */
    private function loadBetaApplyMeta(): array
    {
        $company = [];
        $credit = [];
        $city = [];
        $rows = Db::name('meishida_beta_apply')->where('is_del', 0)->where('mer_id', '>', 0)
            ->field('id,mer_id,profile_json,city')->order('id asc')->select()->toArray();
        foreach ($rows as $r) {
            $mid = (int)$r['mer_id'];
            $profile = json_decode((string)($r['profile_json'] ?? ''), true);
            if (is_array($profile)) {
                $license = trim((string)($profile['license_name'] ?? ''));
                if ($license !== '') $company[$mid] = $license;
                $cc = trim((string)($profile['credit_code'] ?? ''));
                if ($cc !== '') $credit[$mid] = $cc;
            }
            $c = trim((string)($r['city'] ?? ''));
            if ($c !== '') $city[$mid] = $c;
        }
        return [$company, $credit, $city];
    }

    /** 商户登录账号（merchant_admin 有效行，取最早一条；仅用于脱敏回显与精确匹配） */
    private function loadMerchantAccountMap(): array
    {
        $rows = Db::name('merchant_admin')->where('is_del', 0)->where('status', 1)
            ->field('mer_id,account')->order('merchant_admin_id asc')->select()->toArray();
        $map = [];
        foreach ($rows as $r) {
            $mid = (int)$r['mer_id'];
            if (!isset($map[$mid])) $map[$mid] = (string)$r['account'];
        }
        return $map;
    }

    private function formatMerchant(array $m, array $companyMap, array $creditMap, array $betaCityMap, array $accountMap, string $match): array
    {
        $merId = (int)$m['mer_id'];
        $isDel = (int)$m['is_del'] !== 0;
        $enabled = !$isDel && (int)$m['status'] === 1 && (int)$m['mer_state'] === 1;
        if ($isDel) {
            $statusText = '已删除';
            $reason = '该商户已删除，不可选择';
        } elseif ((int)$m['status'] !== 1) {
            $statusText = '已停用';
            $reason = '该商户已停用，不可选择';
        } elseif ((int)$m['mer_state'] !== 1) {
            $statusText = '未营业';
            $reason = '该商户未营业，不可选择';
        } else {
            $statusText = '营业中';
            $reason = '';
        }
        $city = trim((string)($m['mer_city'] ?? ''));
        if ($city === '') $city = trim((string)($betaCityMap[$merId] ?? ''));
        $credit = (string)($creditMap[$merId] ?? '');
        return [
            'id' => $merId,
            'type' => 'merchant',
            'name' => (string)$m['mer_name'],
            'company_name' => (string)($companyMap[$merId] ?? ''),
            'credit_code_masked' => OwnershipMeta::maskCreditCode($credit),
            'mobile_masked' => OwnershipMeta::maskPhone($m['mer_phone'] ?? ''),
            'city' => $city,
            'status' => (int)$m['status'],
            'mer_state' => (int)$m['mer_state'],
            'status_text' => $statusText,
            'selectable' => $enabled,
            'disabled_reason' => $reason,
            'match' => $match,
            'extra' => [
                'account_masked' => OwnershipMeta::maskAccount((string)($accountMap[$merId] ?? '')),
            ],
        ];
    }

    private function matchMerchant(array $m, array $info, array $companyMap, array $creditMap, array $accountMap, bool $exact): string
    {
        $merId = (int)$m['mer_id'];
        $kw = $info['kw'];
        $kind = $info['kind'];
        $name = (string)$m['mer_name'];
        $company = (string)($companyMap[$merId] ?? '');
        $credit = strtoupper((string)($creditMap[$merId] ?? ''));
        $account = (string)($accountMap[$merId] ?? '');
        $phone = $this->normalizePhone((string)($m['mer_phone'] ?? ''));
        if ($kind === 'numeric') {
            return ($merId === (int)$kw) ? 'exact_id' : '';
        }
        if ($kind === 'mobile') {
            if ($phone !== '' && $phone === $kw) return 'exact_phone';
            if ($account !== '' && ($this->normalizePhone($account) === $kw || strcasecmp($account, $kw) === 0)) {
                return 'exact_account';
            }
            return '';
        }
        if ($kind === 'credit') {
            if ($credit !== '' && strcasecmp($credit, $kw) === 0) return 'exact_credit_code';
            return '';
        }
        if ($kind === 'text') {
            if ($account !== '' && strcasecmp($account, $kw) === 0) return 'exact_account';
            $lower = mb_strtolower($kw);
            $nameL = mb_strtolower($name);
            $companyL = mb_strtolower($company);
            if ($nameL === $lower) return 'exact_name';
            if ($companyL !== '' && $companyL === $lower) return 'exact_company';
            if ($exact) return '';
            if ($nameL !== '' && mb_strpos($nameL, $lower) === 0) return 'prefix_name';
            if ($companyL !== '' && mb_strpos($companyL, $lower) === 0) return 'prefix_company';
            if ($nameL !== '' && mb_strpos($nameL, $lower) !== false) return 'contains_name';
            if ($companyL !== '' && mb_strpos($companyL, $lower) !== false) return 'contains_company';
            return '';
        }
        return '';
    }

    private function sortMerchants(array &$rows, bool $browse = false): void
    {
        $prio = self::MERCHANT_MATCH_PRIORITY;
        usort($rows, function ($a, $b) use ($prio, $browse) {
            if (!$browse) {
                $pa = $prio[$a['match']] ?? 9;
                $pb = $prio[$b['match']] ?? 9;
                if ($pa !== $pb) return $pa <=> $pb;
            }
            $sa = $a['selectable'] ? 0 : 1;
            $sb = $b['selectable'] ? 0 : 1;
            if ($sa !== $sb) return $sa <=> $sb;
            if (!$browse) {
                $la = mb_strlen((string)$a['name']);
                $lb = mb_strlen((string)$b['name']);
                if ($la !== $lb) return $la <=> $lb;
            }
            return $b['id'] <=> $a['id'];
        });
    }

    // ==================================================================
    // 用户数据装配
    // ==================================================================
    private function loadAllUsers(): array
    {
        $rows = Db::name('user')
            ->field('uid,nickname,real_name,phone,account,status')
            ->order('uid asc')->select()->toArray();
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['uid']] = $r;
        }
        return $map;
    }

    /**
     * 组装用户返回：基础字段 + roles（生效角色）+ merchant（员工上下文）+ 可选资格字段。
     * @param array $items [['user'=>userRow,'match'=>string,'check'=>?array]]
     */
    private function decorateUsers(array $items, int $merId = 0): array
    {
        if (empty($items)) return [];
        $uids = [];
        foreach ($items as $it) {
            $uids[] = (int)$it['user']['uid'];
        }
        $uids = array_values(array_unique($uids));
        $rolesMap = $this->buildRolesMap($uids, $merId);
        $staffMap = $this->loadStaffMap($uids, $merId);
        $rows = [];
        foreach ($items as $it) {
            $u = $it['user'];
            $uid = (int)$u['uid'];
            $status = (int)($u['status'] ?? 0);
            $nickname = (string)($u['nickname'] ?? '');
            $realName = (string)($u['real_name'] ?? '');
            $account = (string)($u['account'] ?? '');
            $row = [
                'id' => $uid,
                'type' => 'user',
                'name' => OwnershipMeta::displayName($uid, $realName, $nickname, $account),
                'nickname' => $nickname,
                'real_name' => $realName,
                'mobile_masked' => OwnershipMeta::maskPhone($u['phone'] ?? ''),
                'account_masked' => OwnershipMeta::maskAccount($account),
                'status' => $status,
                'status_text' => $status === 1 ? '正常' : '已停用',
                'selectable' => $status === 1,
                'disabled_reason' => $status === 1 ? '' : '该用户已停用，不可选择',
                'roles' => $rolesMap[$uid] ?? [],
                'merchant' => $staffMap[$uid] ?? null,
            ];
            if (isset($it['check']) && is_array($it['check'])) {
                $check = $it['check'];
                $qualified = !empty($check['qualified']);
                $row['qualified'] = $qualified;
                $row['qualified_reason'] = (string)($check['qualified_reason'] ?? '');
                $row['owner_type'] = (string)($check['owner_type'] ?? '');
                $row['region'] = $check['region'] ?? ['level' => '', 'name' => '', 'cities' => []];
                $row['profile'] = $check['profile'] ?? [];
                $row['warnings'] = $check['warnings'] ?? [];
                $row['selectable'] = ($status === 1) && $qualified;
                if ($status !== 1) {
                    $row['disabled_reason'] = '该用户已停用，不可选择';
                } elseif (!$qualified) {
                    $row['disabled_reason'] = $row['qualified_reason'] !== '' ? $row['qualified_reason'] : '该用户暂不具备归属资格';
                } else {
                    $row['disabled_reason'] = '';
                }
            }
            $row['match'] = (string)($it['match'] ?? '');
            $rows[] = $row;
        }
        return $rows;
    }

    private function sortUsers(array &$rows): void
    {
        $prio = self::USER_MATCH_PRIORITY;
        usort($rows, function ($a, $b) use ($prio) {
            if ($a['match'] !== 'ids' && $b['match'] !== 'ids') {
                $pa = $prio[$a['match']] ?? 9;
                $pb = $prio[$b['match']] ?? 9;
                if ($pa !== $pb) return $pa <=> $pb;
            }
            $qa = (isset($a['qualified']) && $a['qualified']) ? 0 : 1;
            $qb = (isset($b['qualified']) && $b['qualified']) ? 0 : 1;
            if ($qa !== $qb) return $qa <=> $qb;
            $sa = (int)$a['status'] === 1 ? 0 : 1;
            $sb = (int)$b['status'] === 1 ? 0 : 1;
            if ($sa !== $sb) return $sa <=> $sb;
            return $b['id'] <=> $a['id'];
        });
    }

    /** 用户生效角色汇总：role_binding + region_partner + service_provider + leader_profile + merchant_staff + platform_staff */
    private function buildRolesMap(array $uids, int $merId = 0): array
    {
        if (empty($uids)) return [];
        $map = [];
        $merIds = [];
        $add = function (int $uid, string $roleKey, int $mid, string $merName, string $roleName = '') use (&$map) {
            if ($uid <= 0 || $roleKey === '') return;
            $key = $roleKey . ':' . $mid;
            if (isset($map[$uid][$key])) return;
            $map[$uid][$key] = [
                'role_key' => $roleKey,
                'role_name' => $roleName !== '' ? $roleName : OwnershipMeta::roleName($roleKey),
                'mer_id' => $mid,
                'mer_name' => $mid > 0 ? $merName : '全平台',
                'status' => 'active',
            ];
            if ($mid > 0) $merIds[$mid] = true;
        };

        // 1) role_binding（生效中）
        $bindings = Db::name('meishida_role_binding')->whereIn('uid', $uids)
            ->where('is_del', 0)->where('status', 1)
            ->field('uid,role_key,mer_id,effective_from,effective_to')->order('id desc')->select()->toArray();
        $bindingMerIds = [];
        foreach ($bindings as $b) {
            if (!$this->inDateTimeWindow($b['effective_from'] ?? null, $b['effective_to'] ?? null)) continue;
            if ($merId > 0 && (int)$b['mer_id'] > 0 && (int)$b['mer_id'] !== $merId) {
                // 商户上下文：只展示全平台与该商户的绑定（避免跨店误读）
                continue;
            }
            $bindingMerIds[(int)$b['mer_id']] = true;
        }
        $merNameMap = $this->loadMerchantNames(array_merge(array_keys($merIds), array_keys($bindingMerIds)));
        foreach ($bindings as $b) {
            if (!$this->inDateTimeWindow($b['effective_from'] ?? null, $b['effective_to'] ?? null)) continue;
            $mid = (int)$b['mer_id'];
            if ($merId > 0 && $mid > 0 && $mid !== $merId) continue;
            $add((int)$b['uid'], (string)$b['role_key'], $mid, (string)($merNameMap[$mid] ?? ''));
        }

        // 2) region_partner（省/市合伙人）
        $partners = Db::name('meishida_region_partner')->whereIn('uid', $uids)
            ->where('is_del', 0)->where('status', 1)
            ->field('uid,level,start_time,end_time')->select()->toArray();
        foreach ($partners as $p) {
            if (!$this->inDateTimeWindow($p['start_time'] ?? null, $p['end_time'] ?? null)) continue;
            $add((int)$p['uid'], (string)$p['level'], 0, '');
        }

        // 3) service_provider（服务商档案）
        $providers = Db::name('meishida_service_provider')->whereIn('uid', $uids)
            ->where('is_del', 0)->where('status', 1)
            ->field('uid,effective_from,effective_to')->select()->toArray();
        foreach ($providers as $p) {
            if (!$this->inDateWindow($p['effective_from'] ?? null, $p['effective_to'] ?? null)) continue;
            $add((int)$p['uid'], 'service_provider', 0, '');
        }

        // 4) leader_profile（团长大区档案）
        $leaders = Db::name('meishida_leader_profile')->whereIn('uid', $uids)
            ->where('is_del', 0)->where('status', 1)->field('uid,level')->select()->toArray();
        foreach ($leaders as $l) {
            $uid = (int)$l['uid'];
            $hasLeader = false;
            foreach (($map[$uid] ?? []) as $r) {
                if (in_array($r['role_key'], ['leader', 'leader_l1', 'leader_l2'], true)) {
                    $hasLeader = true;
                    break;
                }
            }
            if ($hasLeader) continue;
            $isL2 = (int)($l['level'] ?? 1) === 2;
            $add($uid, $isL2 ? 'leader_l2' : 'leader', 0, '');
        }

        // 5) merchant_staff（商户员工）
        $staff = Db::name('meishida_merchant_staff')->whereIn('uid', $uids)
            ->where('is_del', 0)->order('id asc')->field('uid,mer_id,role')->select()->toArray();
        $staffMerIds = [];
        foreach ($staff as $s) {
            if ($merId > 0 && (int)$s['mer_id'] !== $merId) continue;
            $staffMerIds[(int)$s['mer_id']] = true;
        }
        $staffMerNameMap = $this->loadMerchantNames(array_keys($staffMerIds));
        foreach ($staff as $s) {
            if ($merId > 0 && (int)$s['mer_id'] !== $merId) continue;
            $mid = (int)$s['mer_id'];
            $add((int)$s['uid'], 'merchant_staff', $mid, (string)($staffMerNameMap[$mid] ?? ''),
                OwnershipMeta::staffRoleName((int)($s['role'] ?? 1)));
        }

        // 6) platform_staff（平台业务员）
        $platform = Db::name('meishida_platform_staff')->whereIn('uid', $uids)
            ->where('status', 1)->field('uid')->select()->toArray();
        foreach ($platform as $p) {
            $add((int)$p['uid'], 'platform_staff', 0, '');
        }

        // 排序：服务商 > 团长 > 区域合伙人 > 分销员 > 商户员工 > 平台业务员
        $order = ['service_provider' => 1, 'leader' => 2, 'leader_l1' => 2, 'leader_l2' => 2,
            'province' => 3, 'city' => 3, 'district' => 3, 'salesman' => 4, 'distributor' => 4,
            'merchant_staff' => 5, 'platform_staff' => 6];
        foreach ($map as $uid => &$roles) {
            $roles = array_values($roles);
            usort($roles, function ($a, $b) use ($order) {
                $oa = $order[$a['role_key']] ?? 9;
                $ob = $order[$b['role_key']] ?? 9;
                if ($oa !== $ob) return $oa <=> $ob;
                return strcmp($a['role_name'], $b['role_name']);
            });
        }
        unset($roles);
        return $map;
    }

    /** 员工上下文：{mer_id,mer_name,staff_role}；merId>0 时优先该商户 */
    private function loadStaffMap(array $uids, int $merId = 0): array
    {
        if (empty($uids)) return [];
        $rows = Db::name('meishida_merchant_staff')->whereIn('uid', $uids)
            ->where('is_del', 0)->order('id asc')->field('uid,mer_id,role')->select()->toArray();
        $picked = [];
        foreach ($rows as $r) {
            $uid = (int)$r['uid'];
            if (!isset($picked[$uid])) {
                $picked[$uid] = $r;
            } elseif ($merId > 0 && (int)$r['mer_id'] === $merId) {
                $picked[$uid] = $r;
            }
        }
        if (empty($picked)) return [];
        $merIds = [];
        foreach ($picked as $r) {
            $merIds[(int)$r['mer_id']] = true;
        }
        $names = $this->loadMerchantNames(array_keys($merIds));
        $map = [];
        foreach ($picked as $uid => $r) {
            $mid = (int)$r['mer_id'];
            $map[$uid] = [
                'mer_id' => $mid,
                'mer_name' => (string)($names[$mid] ?? ''),
                'staff_role' => OwnershipMeta::staffRoleName((int)($r['role'] ?? 1)),
            ];
        }
        return $map;
    }

    private function loadMerchantNames(array $merIds): array
    {
        $merIds = array_values(array_filter(array_map('intval', $merIds)));
        if (empty($merIds)) return [];
        return Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id');
    }

    /** scope=role 的候选 UID：role_binding + 对应资格档案（团长档案/服务商档案/区域合伙人/员工/平台业务员） */
    private function roleCandidateUids($family, int $merId = 0): array
    {
        $uids = [];
        $query = Db::name('meishida_role_binding')->where('is_del', 0)->where('status', 1)
            ->field('uid,role_key,mer_id,effective_from,effective_to')->order('id desc');
        if (is_array($family)) $query->whereIn('role_key', $family);
        $rows = $query->select()->toArray();
        foreach ($rows as $r) {
            if (!$this->inDateTimeWindow($r['effective_from'] ?? null, $r['effective_to'] ?? null)) continue;
            $mid = (int)$r['mer_id'];
            if ($merId > 0 && $mid > 0 && $mid !== $merId) continue;
            $uids[] = (int)$r['uid'];
        }
        $has = function ($key) use ($family) {
            if (!is_array($family)) return true;
            return in_array($key, $family, true);
        };
        if ($has('leader') || $has('leader_l1') || $has('leader_l2')) {
            $rows = Db::name('meishida_leader_profile')->where('is_del', 0)->where('status', 1)
                ->field('uid')->select()->toArray();
            foreach ($rows as $r) $uids[] = (int)$r['uid'];
        }
        if ($has('service_provider')) {
            $rows = Db::name('meishida_service_provider')->where('is_del', 0)->where('status', 1)
                ->field('uid,effective_from,effective_to')->select()->toArray();
            foreach ($rows as $r) {
                if ($this->inDateWindow($r['effective_from'] ?? null, $r['effective_to'] ?? null)) {
                    $uids[] = (int)$r['uid'];
                }
            }
        }
        foreach (['province', 'city'] as $regionRole) {
            if (!$has($regionRole)) continue;
            $rows = Db::name('meishida_region_partner')->where('level', $regionRole)
                ->where('is_del', 0)->where('status', 1)
                ->field('uid,start_time,end_time')->select()->toArray();
            foreach ($rows as $r) {
                if ($this->inDateTimeWindow($r['start_time'] ?? null, $r['end_time'] ?? null)) {
                    $uids[] = (int)$r['uid'];
                }
            }
        }
        if ($has('merchant_staff')) {
            $q = Db::name('meishida_merchant_staff')->where('is_del', 0)->field('uid,mer_id');
            if ($merId > 0) $q->where('mer_id', $merId);
            foreach ($q->select()->toArray() as $r) $uids[] = (int)$r['uid'];
        }
        if ($has('platform_staff')) {
            $rows = Db::name('meishida_platform_staff')->where('status', 1)->field('uid')->select()->toArray();
            foreach ($rows as $r) $uids[] = (int)$r['uid'];
        }
        return array_values(array_unique(array_filter($uids)));
    }

    /** 归属人候选（空 kw）：省/市→region_partner；服务商→service_provider 档案 + role_binding */
    private function ownerCandidateUids(string $ownerType): array
    {
        $uids = [];
        if ($ownerType === 'province' || $ownerType === 'city') {
            $rows = Db::name('meishida_region_partner')->where('level', $ownerType)
                ->where('is_del', 0)->order('partner_id desc')->field('uid')->select()->toArray();
            foreach ($rows as $r) $uids[] = (int)$r['uid'];
        } elseif ($ownerType === 'service_provider') {
            $rows = Db::name('meishida_service_provider')->where('is_del', 0)
                ->order('provider_id desc')->field('uid')->select()->toArray();
            foreach ($rows as $r) $uids[] = (int)$r['uid'];
            $rows = Db::name('meishida_role_binding')->where('role_key', 'service_provider')
                ->where('is_del', 0)->order('id desc')->field('uid')->select()->toArray();
            foreach ($rows as $r) $uids[] = (int)$r['uid'];
        }
        return array_values(array_unique(array_filter($uids)));
    }

    // ==================================================================
    // 关键词/参数清洗与匹配工具
    // ==================================================================
    private function cleanKw($raw): string
    {
        if (is_array($raw) || is_object($raw)) return '';
        $kw = (string)$raw;
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', '', $kw);
        if ($clean !== null) $kw = $clean;
        $kw = trim($kw);
        if (mb_strlen($kw) > self::MAX_KW_LEN) {
            throw new ValidateException('搜索关键词过长，请输入不超过 ' . self::MAX_KW_LEN . ' 个字符');
        }
        return $kw;
    }

    /** 关键词分类：empty/short/numeric/mobile/credit/none/text */
    private function analyzeKw(string $kw): array
    {
        if ($kw === '') return ['kw' => '', 'kind' => 'empty', 'len' => 0];
        $len = mb_strlen($kw);
        if (preg_match('/^[0-9A-Za-z]{18}$/', $kw)) return ['kw' => $kw, 'kind' => 'credit', 'len' => $len];
        if (preg_match('/^\d+$/', $kw)) {
            if ($len === 11) return ['kw' => $kw, 'kind' => 'mobile', 'len' => $len];
            if ($len <= 10) return ['kw' => $kw, 'kind' => 'numeric', 'len' => $len];
            return ['kw' => $kw, 'kind' => 'none', 'len' => $len];
        }
        if ($len < 2) return ['kw' => $kw, 'kind' => 'short', 'len' => $len];
        return ['kw' => $kw, 'kind' => 'text', 'len' => $len];
    }

    /** 用户匹配（纯内存；不做 LIKE；文本为字面包含，天然免疫 % _ \ 通配） */
    private function matchUser(array $u, array $info, bool $exact): string
    {
        $kw = $info['kw'];
        $kind = $info['kind'];
        if ($kind === 'numeric') {
            return ((int)$u['uid'] === (int)$kw) ? 'exact_uid' : '';
        }
        if ($kind === 'mobile') {
            $phone = $this->normalizePhone((string)($u['phone'] ?? ''));
            if ($phone !== '' && $phone === $kw) return 'exact_phone';
            $acc = trim((string)($u['account'] ?? ''));
            if ($acc !== '' && ($this->normalizePhone($acc) === $kw || strcasecmp($acc, $kw) === 0)) {
                return 'exact_account';
            }
            return '';
        }
        if ($kind === 'text') {
            $acc = trim((string)($u['account'] ?? ''));
            if ($acc !== '' && strcasecmp($acc, $kw) === 0) return 'exact_account';
            $lower = mb_strtolower($kw);
            $nickL = mb_strtolower((string)($u['nickname'] ?? ''));
            $realL = mb_strtolower((string)($u['real_name'] ?? ''));
            if (($nickL !== '' && $nickL === $lower) || ($realL !== '' && $realL === $lower)) return 'exact_name';
            if ($exact) return '';
            if (($nickL !== '' && mb_strpos($nickL, $lower) === 0) || ($realL !== '' && mb_strpos($realL, $lower) === 0)) {
                return 'prefix_name';
            }
            if (($nickL !== '' && mb_strpos($nickL, $lower) !== false) || ($realL !== '' && mb_strpos($realL, $lower) !== false)) {
                return 'contains_name';
            }
            return '';
        }
        return '';
    }

    /** 手机号归一：去非数字；超过 11 位取末 11 位（兼容 +86 / 空格 / 横线） */
    private function normalizePhone(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value);
        if ($digits === null || $digits === '') return '';
        if (strlen($digits) > 11) $digits = substr($digits, -11);
        return $digits;
    }

    private function parseLimit($raw): int
    {
        $v = (int)$raw;
        if ($v <= 0) return self::DEFAULT_LIMIT;
        return min(self::MAX_LIMIT, max(1, $v));
    }

    private function parsePage($raw): int
    {
        $v = (int)$raw;
        return $v > 0 ? $v : 1;
    }

    private function parseIds($raw): array
    {
        $parts = is_array($raw) ? $raw : explode(',', (string)$raw);
        $ids = [];
        foreach ($parts as $p) {
            $p = trim((string)$p);
            if ($p === '' || !preg_match('/^\d+$/', $p)) continue;
            $v = (int)$p;
            if ($v <= 0) continue;
            if (!in_array($v, $ids, true)) $ids[] = $v;
        }
        if (count($ids) > self::MAX_IDS) {
            throw new ValidateException('一次最多查询 50 个对象，请减少后重试');
        }
        return $ids;
    }

    private function toBool($raw): bool
    {
        if (is_bool($raw)) return $raw;
        if (is_int($raw) || is_float($raw)) return ((int)$raw) === 1;
        $v = strtolower(trim((string)$raw));
        return in_array($v, ['1', 'true', 'yes', 'on'], true);
    }

    private function paginate(array $rows, int $page, int $limit): array
    {
        $total = count($rows);
        $offset = ($page - 1) * $limit;
        $slice = array_slice($rows, $offset, $limit);
        return [
            'list' => $slice,
            'has_more' => ($offset + count($slice)) < $total,
        ];
    }

    private function inDateTimeWindow($from, $to): bool
    {
        $now = time();
        $from = $this->nullableTime($from);
        $to = $this->nullableTime($to);
        if ($from !== null) {
            $ts = strtotime($from);
            if ($ts !== false && $ts > $now) return false;
        }
        if ($to !== null) {
            $ts = strtotime($to);
            if ($ts !== false && $ts < $now) return false;
        }
        return true;
    }

    private function inDateWindow($from, $to): bool
    {
        $today = date('Y-m-d');
        $from = $this->nullableTime($from);
        $to = $this->nullableTime($to);
        if ($from !== null && substr($from, 0, 10) > $today) return false;
        if ($to !== null && substr($to, 0, 10) < $today) return false;
        return true;
    }

    private function nullableTime($value): ?string
    {
        $value = trim((string)$value);
        if ($value === '' || $value === '0000-00-00' || strpos($value, '0000-00-00') === 0) return null;
        return $value;
    }

    /** 慢查询日志：不记完整 kw（仅长度+哈希前缀），不含手机号/账号 */
    private function logSlow(string $op, float $t0, string $kw): void
    {
        $ms = (int)round((microtime(true) - $t0) * 1000);
        if ($ms <= self::SLOW_MS) return;
        try {
            $meta = $kw === '' ? 'empty' : ('len=' . mb_strlen($kw) . ',hash=' . substr(sha1($kw), 0, 8));
            Log::write('meishida lookup slow: op=' . $op . ' ms=' . $ms . ' kw(' . $meta . ')', 'warning');
        } catch (\Throwable $e) {
        }
    }
}
