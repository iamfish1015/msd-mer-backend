<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：商户配置/合作线/旧规则/费率表/首页/职人目录（读模型 + 生效态落库）
// | 数据表：profit_plan / profit_line / profit_line_change / order_profit / 旧规则表只读
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitLineRepository
{
    public const PLAN = 'meishida_profit_plan';
    public const LINE = 'meishida_profit_line';
    public const CHANGE = 'meishida_profit_line_change';
    public const CONFIRM = 'meishida_profit_line_confirm';
    public const LOG = 'meishida_profit_line_log';
    public const APPEAL = 'meishida_profit_line_appeal';
    public const ORDER_PROFIT = 'meishida_order_profit';
    public const ROLE_BINDING = 'meishida_role_binding';
    public const DIST_MERCHANT = 'meishida_distributor_merchant';

    // ==================================================================
    // 基础：商户 / 配置 / 合作线 / 旧规则
    // ==================================================================

    /** 商户基础行（不存在返回 null；is_del=1 视为不存在） */
    public function merchantRow(int $merId): ?array
    {
        $row = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->find();
        return $row ?: null;
    }

    /** 商户展示信息（脱敏联系人/手机尾号） */
    public function merchantBrief(array $mer): array
    {
        $contact = '';
        foreach (['contact', 'contact_name', 'link_name', 'real_name'] as $k) {
            if (!empty($mer[$k])) {
                $contact = (string)$mer[$k];
                break;
            }
        }
        $phone = '';
        foreach (['phone', 'mer_phone', 'link_phone', 'contact_phone'] as $k) {
            if (!empty($mer[$k])) {
                $phone = (string)$mer[$k];
                break;
            }
        }
        $phoneDigits = preg_replace('/\D/', '', $phone);
        $tail = $phoneDigits !== '' ? substr($phoneDigits, -4) : '';
        $maskedContact = '';
        if ($contact !== '') {
            $first = mb_substr($contact, 0, 1);
            $maskedContact = mb_strlen($contact) > 1 ? $first . '**' : $first;
        }
        return [
            'mer_id' => (int)$mer['mer_id'],
            'mer_name' => (string)($mer['mer_name'] ?? ''),
            'contact' => $maskedContact,
            'phone_tail' => $tail,
            // 供搜索用的原始值（不直接输出）
            '_contact_raw' => $contact,
            '_phone_digits' => $phoneDigits,
        ];
    }

    /** 商户分润配置（无行=旧规则商户：mode=legacy, base=默认, legacy_ever=1） */
    public function getPlan(int $merId): array
    {
        $row = Db::name(self::PLAN)->where('mer_id', $merId)->find();
        if (!$row) {
            return [
                'mer_id' => $merId,
                'exists' => false,
                'mode' => 'legacy',
                'base_platform_rate' => (float)ProfitLineRules::cfg('platform_default', 20),
                'legacy_ever' => 1,
                'mode_changed_at' => null,
                'effective_change_id' => 0,
                'confirmed_by' => 0,
                'confirmed_at' => null,
                'operator_id' => 0,
            ];
        }
        return [
            'mer_id' => (int)$row['mer_id'],
            'exists' => true,
            'mode' => (string)$row['mode'] === 'new' ? 'new' : 'legacy',
            'base_platform_rate' => ProfitLineRules::rateNum($row['base_platform_rate']),
            'legacy_ever' => (int)$row['legacy_ever'],
            'mode_changed_at' => $row['mode_changed_at'] ?? null,
            'effective_change_id' => (int)$row['effective_change_id'],
            'confirmed_by' => (int)$row['confirmed_by'],
            'confirmed_at' => $row['confirmed_at'] ?? null,
            'operator_id' => (int)$row['operator_id'],
        ];
    }

    /** 生效合作线（按 line_id asc；已停用不返回） */
    public function getActiveLines(int $merId): array
    {
        $rows = Db::name(self::LINE)->where('mer_id', $merId)->where('status', 1)
            ->order('line_id asc')->select()->toArray();
        return array_map([$this, 'normalizeLine'], $rows);
    }

    public function normalizeLine(array $row): array
    {
        $p = ProfitLineRules::rateNum($row['platform_rate']);
        $d = ProfitLineRules::rateNum($row['distributor_rate']);
        $m = ProfitLineRules::rateNum($row['merchant_rate']);
        if ($m <= 0 && ($p + $d) < 100) {
            $m = round(100 - $p - $d, 2);
        }
        return [
            'line_id' => (int)$row['line_id'],
            'mer_id' => (int)$row['mer_id'],
            'distributor_uid' => (int)$row['distributor_uid'],
            'distributor_name' => (string)$row['distributor_name'],
            'platform_rate' => $p,
            'distributor_rate' => $d,
            'merchant_rate' => $m,
            'merchant_gross_per_100' => ProfitLineRules::calcFees(100, $p, $d)['merchant_gross'],
            'status' => (int)$row['status'],
            'effective_change_id' => (int)($row['effective_change_id'] ?? 0),
            'effective_time' => $row['effective_time'] ?? null,
        ];
    }

    /** 旧规则（真实旧规则：eb_meishida_profit_rule + item；无规则=10/0/90；override 可选） */
    public function legacyRates(int $merId): array
    {
        $cfg = ProfitLineRules::cfgAll();
        $rule = Db::name('meishida_profit_rule')
            ->where('mer_id', $merId)->where('product_id', 0)->where('status', 1)
            ->where('audit_status', 1)->where('is_del', 0)
            ->order('rule_id desc')->find();
        $overrides = [];
        try {
            $ovRows = Db::name('meishida_profit_role_override')
                ->where('child_role', 'salesman')->where('status', 1)->where('is_del', 0)
                ->whereIn('mer_id', [0, $merId])->select()->toArray();
            foreach ($ovRows as $ov) {
                $overrides[(int)$ov['child_uid']] = ProfitLineRules::rateNum($ov['rate']);
            }
        } catch (\Throwable $e) {
            $overrides = [];
        }
        if (!$rule) {
            $platform = (float)$cfg['legacy_no_rule_platform'];
            return [
                'has_rule' => false,
                'rule_id' => 0,
                'rule_name' => '',
                'platform_rate' => $platform,
                'distributor_rate' => 0.0,
                'merchant_rate' => round(100 - $platform, 2),
                'natural' => ['platform_rate' => $platform, 'distributor_rate' => 0.0, 'merchant_rate' => round(100 - $platform, 2)],
                'overrides' => $overrides,
                'source' => 'default_no_rule',
            ];
        }
        $items = Db::name('meishida_profit_rule_item')->where('rule_id', (int)$rule['rule_id'])->select()->toArray();
        $platform = null;
        $distributor = 0.0;
        foreach ($items as $it) {
            if ((int)($it['rate_type'] ?? 1) !== 1) {
                continue;
            }
            if ($it['role_key'] === 'platform' && $platform === null) {
                $platform = ProfitLineRules::rateNum($it['value']);
            } elseif ($it['role_key'] === 'salesman') {
                $distributor = ProfitLineRules::rateNum($it['value']);
            }
        }
        if ($platform === null) {
            $platform = (float)$cfg['legacy_platform_default'];
        }
        $merchant = round(100 - $platform - $distributor, 2);
        return [
            'has_rule' => true,
            'rule_id' => (int)$rule['rule_id'],
            'rule_name' => (string)($rule['rule_name'] ?? ''),
            'platform_rate' => $platform,
            'distributor_rate' => $distributor,
            'merchant_rate' => $merchant,
            'natural' => ['platform_rate' => $platform, 'distributor_rate' => 0.0, 'merchant_rate' => round(100 - $platform, 2)],
            'overrides' => $overrides,
            'source' => 'meishida_profit_rule#' . (int)$rule['rule_id'],
        ];
    }

    /** 变更前生效态快照（baseline_json 内容） */
    public function getBaseline(int $merId): array
    {
        $plan = $this->getPlan($merId);
        $lines = $this->getActiveLines($merId);
        $legacy = $this->legacyRates($merId);
        return [
            'mode' => $plan['mode'],
            'base_platform_rate' => $plan['base_platform_rate'],
            'legacy_ever' => $plan['legacy_ever'],
            'lines' => array_map(function ($l) {
                return [
                    'line_id' => $l['line_id'],
                    'distributor_uid' => $l['distributor_uid'],
                    'distributor_name' => $l['distributor_name'],
                    'platform_rate' => $l['platform_rate'],
                    'distributor_rate' => $l['distributor_rate'],
                    'merchant_rate' => $l['merchant_rate'],
                ];
            }, $lines),
            'legacy' => $legacy,
        ];
    }

    // ==================================================================
    // 职人目录 / 本店职人
    // ==================================================================

    public function distributorName(int $uid): string
    {
        try {
            $name = (string)Db::name('user')->where('uid', $uid)->value('nickname');
            if ($name !== '') {
                return $name;
            }
        } catch (\Throwable $e) {
            // 用户表不可用回落
        }
        return '职人' . $uid;
    }

    public function userExists(int $uid): bool
    {
        try {
            return Db::name('user')->where('uid', $uid)->count() > 0;
        } catch (\Throwable $e) {
            return true; // 用户表不可用时不阻断（生产以真实表校验）
        }
    }

    /** 本店有效职人 UID 列表：role_binding(salesman, 本 mer) ∪ distributor_merchant(本 mer) */
    public function storeDistributorUids(int $merId): array
    {
        $uids = [];
        $rb = Db::name(self::ROLE_BINDING)->where('role_key', 'salesman')->where('mer_id', $merId)
            ->where('status', 1)->where('is_del', 0)->column('uid');
        foreach ($rb as $u) {
            $uids[(int)$u] = true;
        }
        $dm = Db::name(self::DIST_MERCHANT)->where('mer_id', $merId)
            ->where('status', 1)->where('is_del', 0)->column('distributor_uid');
        foreach ($dm as $u) {
            $uids[(int)$u] = true;
        }
        return array_keys($uids);
    }

    public function isStoreDistributor(int $merId, int $uid): bool
    {
        if ($merId <= 0 || $uid <= 0) {
            return false;
        }
        if (Db::name(self::ROLE_BINDING)->where('role_key', 'salesman')->where('uid', $uid)
            ->where('mer_id', $merId)->where('status', 1)->where('is_del', 0)->count() > 0) {
            return true;
        }
        return Db::name(self::DIST_MERCHANT)->where('distributor_uid', $uid)->where('mer_id', $merId)
            ->where('status', 1)->where('is_del', 0)->count() > 0;
    }

    /** 本店职人候选（含已建线标记；用于“+新增合作线”选择） */
    public function distributors(int $merId, string $keyword = ''): array
    {
        $uids = $this->storeDistributorUids($merId);
        $lines = [];
        foreach ($this->getActiveLines($merId) as $l) {
            $lines[$l['distributor_uid']] = $l;
        }
        $list = [];
        $keyword = trim($keyword);
        foreach ($uids as $uid) {
            $name = $this->distributorName($uid);
            if ($keyword !== '' && mb_strpos($name, $keyword) === false && (string)$uid !== $keyword) {
                continue;
            }
            $line = $lines[$uid] ?? null;
            $list[] = [
                'uid' => $uid,
                'name' => $name,
                'nickname' => $name,
                'has_line' => $line !== null,
                'line_id' => $line['line_id'] ?? 0,
                'line_status' => $line ? 'active' : 'none',
                'platform_rate' => $line['platform_rate'] ?? null,
                'distributor_rate' => $line['distributor_rate'] ?? null,
                'merchant_rate' => $line['merchant_rate'] ?? null,
            ];
        }
        usort($list, function ($a, $b) {
            return $a['uid'] <=> $b['uid'];
        });
        return ['list' => $list, 'count' => count($list)];
    }

    // ==================================================================
    // 生效态落库（确认/直改事务内调用）
    // ==================================================================

    /**
     * 把 proposed 落到 plan/line（调用方负责事务与状态 CAS）
     * @param array $proposed {mode, base_platform_rate, lines:[{distributor_uid,distributor_name,platform_rate,distributor_rate,merchant_rate}]}
     * @param array $actor ['type'=>'admin'|'merchant'|'system','id'=>int,'name'=>string]
     */
    public function applyProposed(int $merId, array $proposed, int $changeId, array $actor, string $now, int $confirmedBy = 0): void
    {
        $before = $this->getPlan($merId);
        $current = [];
        foreach ($this->getActiveLines($merId) as $l) {
            $current[$l['distributor_uid']] = $l;
        }
        $target = [];
        foreach (($proposed['lines'] ?? []) as $l) {
            $target[(int)$l['distributor_uid']] = $l;
        }
        $actorId = (int)($actor['id'] ?? 0);
        $actorName = (string)($actor['name'] ?? '');
        $actorType = (string)($actor['type'] ?? 'system');
        $conf = $confirmedBy > 0 ? $confirmedBy : ($actorType === 'merchant' ? $actorId : 0);

        // 1) 更新/新增
        foreach ($target as $uid => $l) {
            $rates = ProfitLineRules::lineRates($l['platform_rate'], $l['distributor_rate']);
            $name = (string)($l['distributor_name'] ?? '');
            if ($name === '') {
                $name = $this->distributorName($uid);
            }
            if (isset($current[$uid])) {
                Db::name(self::LINE)->where('line_id', (int)$current[$uid]['line_id'])->update([
                    'distributor_name' => $name,
                    'platform_rate' => $rates['platform_rate'],
                    'distributor_rate' => $rates['distributor_rate'],
                    'merchant_rate' => $rates['merchant_rate'],
                    'effective_change_id' => $changeId,
                    'effective_time' => $now,
                    'confirmed_by' => $conf,
                    'confirmed_at' => $now,
                    'update_time' => $now,
                ]);
            } else {
                Db::name(self::LINE)->insert([
                    'mer_id' => $merId,
                    'distributor_uid' => $uid,
                    'distributor_name' => $name,
                    'platform_rate' => $rates['platform_rate'],
                    'distributor_rate' => $rates['distributor_rate'],
                    'merchant_rate' => $rates['merchant_rate'],
                    'status' => 1,
                    'effective_change_id' => $changeId,
                    'effective_time' => $now,
                    'created_by' => $actorId,
                    'created_by_name' => $actorName,
                    'created_by_type' => $actorType,
                    'confirmed_by' => $conf,
                    'confirmed_at' => $now,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            }
        }
        // 2) 停用（删除线）
        foreach ($current as $uid => $l) {
            if (isset($target[$uid])) {
                continue;
            }
            Db::name(self::LINE)->where('line_id', $l['line_id'])->update([
                'status' => 0,
                'deleted_by' => $actorId,
                'deleted_at' => $now,
                'effective_change_id' => $changeId,
                'effective_time' => $now,
                'update_time' => $now,
            ]);
        }
        // 3) plan upsert
        $mode = ($proposed['mode'] ?? 'new') === 'legacy' ? 'legacy' : 'new';
        $legacyEver = (int)$before['legacy_ever'];
        if ($mode === 'legacy' || $before['mode'] === 'legacy') {
            $legacyEver = 1;
        }
        $modeChangedAt = $before['mode'] !== $mode ? $now : ($this->planRaw($merId)['mode_changed_at'] ?? null);
        $data = [
            'mode' => $mode,
            'base_platform_rate' => ProfitLineRules::rateNum($proposed['base_platform_rate'] ?? 20),
            'legacy_ever' => $legacyEver,
            'mode_changed_at' => $modeChangedAt,
            'effective_change_id' => $changeId,
            'confirmed_by' => $conf,
            'confirmed_at' => $now,
            'update_time' => $now,
        ];
        if ($actorType === 'admin') {
            $data['operator_id'] = $actorId;
        }
        if ($before['exists']) {
            Db::name(self::PLAN)->where('mer_id', $merId)->update($data);
        } else {
            $data['mer_id'] = $merId;
            $data['operator_id'] = $actorType === 'admin' ? $actorId : 0;
            $data['create_time'] = $now;
            Db::name(self::PLAN)->insert($data);
        }
    }

    private function planRaw(int $merId): ?array
    {
        $row = Db::name(self::PLAN)->where('mer_id', $merId)->find();
        return $row ?: null;
    }

    // ==================================================================
    // 平台首页：费率表
    // ==================================================================

    /**
     * 商户费率表（合作线首页）
     * @param array $filters keyword/mode/status
     * @return array{list:array,count:int,page:int,limit:int}
     */
    public function table(array $filters, int $page = 1, int $limit = 20): array
    {
        (new ProfitLineChangeRepository())->expireStale();
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        $keyword = trim((string)($filters['keyword'] ?? ''));
        $modeFilter = (string)($filters['mode'] ?? 'all');
        $statusFilter = (string)($filters['status'] ?? 'all');

        $merRows = Db::name('merchant')->where('is_del', 0)->order('mer_id asc')->select()->toArray();
        $merIds = array_map(function ($m) {
            return (int)$m['mer_id'];
        }, $merRows);

        $plans = [];
        $linesMap = [];
        $changesMap = [];
        $legacyMap = [];
        if ($merIds) {
            foreach (Db::name(self::PLAN)->whereIn('mer_id', $merIds)->select()->toArray() as $p) {
                $plans[(int)$p['mer_id']] = $p;
            }
            foreach (Db::name(self::LINE)->whereIn('mer_id', $merIds)->where('status', 1)->order('line_id asc')->select()->toArray() as $l) {
                $linesMap[(int)$l['mer_id']][] = $this->normalizeLine($l);
            }
            $changes = Db::name(self::CHANGE)->whereIn('mer_id', $merIds)->where('archived', 0)
                ->order('change_id desc')->select()->toArray();
            foreach ($changes as $c) {
                $mid = (int)$c['mer_id'];
                if (!isset($changesMap[$mid])) {
                    $changesMap[$mid] = ['latest' => $c, 'pending' => null, 'revise' => null];
                }
                if ((int)$c['status'] === 1 || (int)$c['status'] === 0) {
                    if ($changesMap[$mid]['pending'] === null) {
                        $changesMap[$mid]['pending'] = $c;
                    }
                }
                if ((int)$c['status'] === 3 && $changesMap[$mid]['revise'] === null) {
                    $changesMap[$mid]['revise'] = $c;
                }
            }
            foreach ($merIds as $mid) {
                $legacyMap[$mid] = $this->legacyRates($mid);
            }
        }

        $rows = [];
        foreach ($merRows as $m) {
            $mid = (int)$m['mer_id'];
            $brief = $this->merchantBrief($m);
            $planRow = $plans[$mid] ?? null;
            $mode = $planRow && (string)$planRow['mode'] === 'new' ? 'new' : 'legacy';
            $base = $planRow ? ProfitLineRules::rateNum($planRow['base_platform_rate']) : (float)ProfitLineRules::cfg('platform_default', 20);
            $legacyEver = $planRow ? (int)$planRow['legacy_ever'] : 1;
            $lines = $linesMap[$mid] ?? [];
            $legacy = $legacyMap[$mid] ?? $this->legacyRates($mid);
            $ch = $changesMap[$mid] ?? ['latest' => null, 'pending' => null, 'revise' => null];
            [$status, $statusText] = $this->deriveStatus($mode, $ch['pending'], $ch['revise'], $ch['latest']);

            // 生成展示列
            $linePlatforms = array_map(function ($l) {
                return $l['platform_rate'];
            }, $lines);
            $uniqPlatforms = array_values(array_unique($linePlatforms));
            if ($mode !== 'new') {
                $platformText = '旧规则 ' . ProfitLineRules::rateText($legacy['platform_rate']) . '%';
                $distText = $legacy['distributor_rate'] > 0 ? '原分销员 ' . ProfitLineRules::rateText($legacy['distributor_rate']) . '%' : '无';
                $merText = ProfitLineRules::rateText($legacy['merchant_rate']) . '%';
                $naturalMer = $legacy['natural']['merchant_rate'];
            } else {
                if (!$lines) {
                    $platformText = '自然单 ' . ProfitLineRules::rateText($base) . '%';
                    $distText = '无';
                    $merText = '自然单 ' . ProfitLineRules::rateText(100 - $base) . '%';
                } else {
                    if (count($uniqPlatforms) === 1) {
                        $platformText = ProfitLineRules::rateText($uniqPlatforms[0]) . '%';
                    } else {
                        $parts = [];
                        foreach ($lines as $l) {
                            $parts[] = $l['distributor_name'] . ProfitLineRules::rateText($l['platform_rate']) . '%';
                        }
                        $platformText = implode('·', $parts);
                    }
                    $dParts = [];
                    $mParts = [];
                    foreach ($lines as $l) {
                        $dParts[] = $l['distributor_name'] . ProfitLineRules::rateText($l['distributor_rate']) . '%';
                        $mParts[] = $l['distributor_name'] . ProfitLineRules::rateText($l['merchant_rate']) . '%';
                    }
                    $distText = implode('·', $dParts);
                    $merText = implode('·', $mParts);
                }
                $naturalMer = round(100 - $base, 2);
            }

            // 关键词（名称/ID/联系人/手机尾号）
            if ($keyword !== '') {
                $hit = (string)$mid === $keyword
                    || mb_strpos((string)($m['mer_name'] ?? ''), $keyword) !== false
                    || ($brief['_contact_raw'] !== '' && mb_strpos($brief['_contact_raw'], $keyword) !== false)
                    || ($brief['_phone_digits'] !== '' && substr($brief['_phone_digits'], -strlen($keyword)) === $keyword);
                if (!$hit) {
                    continue;
                }
            }
            if ($modeFilter !== 'all' && $modeFilter !== $mode) {
                continue;
            }
            if ($statusFilter !== 'all' && $statusFilter !== $status) {
                continue;
            }

            $pendingChange = null;
            if ($ch['pending']) {
                $pendingChange = [
                    'change_id' => (int)$ch['pending']['change_id'],
                    'change_no' => (string)$ch['pending']['change_no'],
                    'change_type' => (string)$ch['pending']['change_type'],
                    'change_type_text' => ProfitLineRules::TYPE_TEXT[$ch['pending']['change_type']] ?? '',
                    'status' => (int)$ch['pending']['status'],
                    'status_text' => ProfitLineRules::STATUS_TEXT[(int)$ch['pending']['status']] ?? '',
                    'sent_at' => $ch['pending']['sent_at'] ?? null,
                    'expire_at' => $ch['pending']['expire_at'] ?? null,
                    'read_at' => $ch['pending']['read_at'] ?? null,
                    'urge_count' => (int)($ch['pending']['urge_count'] ?? 0),
                    'reason' => (string)($ch['pending']['reason'] ?? ''),
                ];
            }
            $latestChange = null;
            if ($ch['latest']) {
                $latestChange = [
                    'change_id' => (int)$ch['latest']['change_id'],
                    'change_no' => (string)$ch['latest']['change_no'],
                    'change_type' => (string)$ch['latest']['change_type'],
                    'change_type_text' => ProfitLineRules::TYPE_TEXT[$ch['latest']['change_type']] ?? '',
                    'status' => (int)$ch['latest']['status'],
                    'status_text' => ProfitLineRules::STATUS_TEXT[(int)$ch['latest']['status']] ?? '',
                    'effective_at' => $ch['latest']['effective_at'] ?? null,
                    'submitted_at' => $ch['latest']['submitted_at'] ?? null,
                ];
            }
            $canRollback = $mode === 'new' && $legacyEver === 1 && !$ch['pending'];
            $rows[] = [
                'mer_id' => $mid,
                'mer_name' => (string)($m['mer_name'] ?? ''),
                'contact' => $brief['contact'],
                'phone_tail' => $brief['phone_tail'],
                'mode' => $mode,
                'mode_text' => $mode === 'new' ? '合作线' : '旧规则',
                'base_platform_rate' => $base,
                'natural_platform_text' => '自然单 ' . ProfitLineRules::rateText($mode === 'new' ? $base : $legacy['platform_rate']) . '%',
                'line_count' => count($lines),
                'platform_rate' => $mode === 'new' ? ($lines ? $uniqPlatforms[0] : $base) : $legacy['platform_rate'],
                'platform_rate_text' => $platformText,
                'distributor_rate_text' => $distText,
                'merchant_rate_text' => $merText,
                'natural_merchant_rate' => $naturalMer,
                'lines' => $lines,
                'status' => $status,
                'status_text' => $statusText,
                'pending_change' => $pendingChange,
                'latest_change' => $latestChange,
                'legacy' => [
                    'platform_rate' => $legacy['platform_rate'],
                    'distributor_rate' => $legacy['distributor_rate'],
                    'merchant_rate' => $legacy['merchant_rate'],
                    'natural' => $legacy['natural'],
                    'rule_name' => $legacy['rule_name'],
                    'rule_id' => $legacy['rule_id'],
                    'has_rule' => $legacy['has_rule'],
                ],
                'legacy_ever' => $legacyEver,
                'can_rollback' => $canRollback,
                'can_switch_new' => $mode === 'legacy',
                'can_confirm' => false,
                'todo' => ['pending_verify' => 0],
                'updated_at' => $planRow['update_time'] ?? ($ch['latest']['update_time'] ?? null),
            ];
        }
        $count = count($rows);
        $offset = ($page - 1) * $limit;
        return [
            'list' => array_slice($rows, $offset, $limit),
            'count' => $count,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /** 状态推导：进行中 0/1 优先；否则按最近未归档变更；再否则按模式 */
    private function deriveStatus(string $mode, ?array $pending, ?array $revise, ?array $latest): array
    {
        if ($pending) {
            $st = (int)$pending['status'];
            return [$st === 0 ? 'pending_audit' : 'pending_confirm', ProfitLineRules::STATUS_TEXT[$st]];
        }
        if ($revise) {
            return ['pending_revise', '待修改'];
        }
        if ($latest) {
            $st = (int)$latest['status'];
            if ($st === 4) {
                return ['rejected', '已拒绝'];
            }
            if ($st === 5) {
                return ['returned', '已撤回'];
            }
            if ($st === 6) {
                return ['expired', '已过期'];
            }
        }
        if ($mode !== 'new') {
            return ['legacy', '旧规则中'];
        }
        return ['effective', '生效中'];
    }

    /** 单商户合作线详情（抽屉回填） */
    public function planDetail(int $merId, array $admin): array
    {
        (new ProfitLineChangeRepository())->expireStale();
        $mer = $this->merchantRow($merId);
        if (!$mer) {
            throw ProfitLineException::fail('V4_MERCHANT_NOT_FOUND', '商户不存在或已关闭', 404);
        }
        $brief = $this->merchantBrief($mer);
        $plan = $this->getPlan($merId);
        $lines = $this->getActiveLines($merId);
        $legacy = $this->legacyRates($merId);
        $reviseRow = Db::name(self::CHANGE)->where('mer_id', $merId)->where('status', 3)->where('archived', 0)
            ->order('change_id desc')->find();
        $pendingRow = Db::name(self::CHANGE)->where('mer_id', $merId)->whereIn('status', [0, 1])->where('archived', 0)
            ->order('change_id desc')->find();
        $canWrite = ProfitLineAuth::adminCan($admin, 'write');
        $canAudit = ProfitLineAuth::adminCan($admin, 'audit');
        $canRollback = $plan['mode'] === 'new' && $plan['legacy_ever'] === 1 && !$pendingRow;
        $pending = null;
        if ($pendingRow) {
            $pending = [
                'change_id' => (int)$pendingRow['change_id'],
                'change_no' => (string)$pendingRow['change_no'],
                'change_type' => (string)$pendingRow['change_type'],
                'status' => (int)$pendingRow['status'],
                'status_text' => ProfitLineRules::STATUS_TEXT[(int)$pendingRow['status']] ?? '',
                'expire_at' => $pendingRow['expire_at'] ?? null,
                'read_at' => $pendingRow['read_at'] ?? null,
                'urge_count' => (int)($pendingRow['urge_count'] ?? 0),
                'can_withdraw' => $canWrite,
            ];
        }
        $revise = null;
        $suggest = [
            'base_platform_rate' => $plan['base_platform_rate'],
            'lines' => array_map(function ($l) {
                return ['distributor_uid' => $l['distributor_uid'], 'distributor_name' => $l['distributor_name'], 'platform_rate' => $l['platform_rate'], 'distributor_rate' => $l['distributor_rate']];
            }, $lines),
        ];
        if ($reviseRow) {
            $revise = [
                'change_id' => (int)$reviseRow['change_id'],
                'change_no' => (string)$reviseRow['change_no'],
                'merchant_reply' => (string)$reviseRow['merchant_reply'],
                'revise_target' => (string)$reviseRow['revise_target'],
                'expected_platform_rate' => $reviseRow['expected_platform_rate'] !== null ? ProfitLineRules::rateNum($reviseRow['expected_platform_rate']) : null,
                'expected_platform_rates' => $this->decodeJson($reviseRow['expected_platform_rates_json'] ?? ''),
                'reason' => (string)$reviseRow['reason'],
            ];
            $prefill = (new ProfitLineChangeRepository())->changePrefill((int)$reviseRow['change_id']);
            $suggest = $prefill['suggest'];
        }
        $natural = ProfitLineRules::naturalRates($plan['mode'] === 'new' ? $plan['base_platform_rate'] : $legacy['natural']['platform_rate']);
        return [
            'mer' => ['mer_id' => $merId, 'mer_name' => $brief['mer_name'], 'contact' => $brief['contact'], 'phone_tail' => $brief['phone_tail']],
            'mode' => $plan['mode'],
            'mode_text' => $plan['mode'] === 'new' ? '合作线' : '旧规则',
            'legacy_ever' => $plan['legacy_ever'],
            'base_platform_rate' => $plan['base_platform_rate'],
            'lines' => $lines,
            'natural' => $natural,
            'legacy' => [
                'platform_rate' => $legacy['platform_rate'],
                'distributor_rate' => $legacy['distributor_rate'],
                'merchant_rate' => $legacy['merchant_rate'],
                'natural' => $legacy['natural'],
                'rule_name' => $legacy['rule_name'],
                'rule_id' => $legacy['rule_id'],
                'has_rule' => $legacy['has_rule'],
                'source' => $legacy['source'],
            ],
            'pending_change' => $pending,
            'revise' => $revise,
            'can' => [
                'edit' => $canWrite,
                'save' => $canWrite,
                'audit' => $canAudit,
                'rollback' => $canWrite && $canRollback,
                'can_rollback' => $canRollback,
                'can_switch_new' => $plan['mode'] === 'legacy' && $canWrite,
            ],
            'suggest' => $suggest,
        ];
    }

    /**
     * 平台首页：今天要处理 + 身份/权限/红线配置 + 本月一笔账 + 最近变更
     */
    public function overview(array $admin): array
    {
        (new ProfitLineChangeRepository())->expireStale();
        $cfg = ProfitLineRules::cfgAll();
        $role = ProfitLineAuth::adminRole($admin);
        $today = ProfitLineRules::today();

        $pendingAudit = Db::name(self::CHANGE)->where('status', 0)->where('archived', 0)->count();
        $pendingConfirm = Db::name(self::CHANGE)->where('status', 1)->where('archived', 0)->count();
        $pendingRevise = Db::name(self::CHANGE)->where('status', 3)->where('archived', 0)->count();
        $pendingVerify = 0;
        try {
            $pendingVerify = Db::name(self::ORDER_PROFIT)->where('pending_verify', 1)->where('pending_verify_handled', 0)
                ->where('is_test', 0)->count();
        } catch (\Throwable $e) {
            $pendingVerify = 0;
        }
        $appealPending = 0;
        try {
            $appealPending = Db::name(self::APPEAL)->where('status', 0)->count();
        } catch (\Throwable $e) {
            $appealPending = 0;
        }
        $expiredToday = Db::name(self::CHANGE)->where('status', 6)->where('update_time', '>=', $today . ' 00:00:00')->count();

        $items = [
            ['type' => 'audit', 'count' => $pendingAudit, 'route' => '/meishida/profit?status=pending_audit'],
            ['type' => 'confirm', 'count' => $pendingConfirm, 'route' => '/meishida/profit?status=pending_confirm'],
            ['type' => 'revise', 'count' => $pendingRevise, 'route' => '/meishida/profit?status=pending_revise'],
            ['type' => 'pending_verify', 'count' => $pendingVerify, 'route' => '/meishida/profit-bill?tab=pending'],
            ['type' => 'appeal', 'count' => $appealPending, 'route' => '/meishida/profit-bill?tab=appeal'],
        ];

        $monthStart = date('Y-m-01 00:00:00');
        $monthSum = ['order_count' => 0, 'profit_total' => 0.0, 'platform_fee_total' => 0.0, 'distributor_fee_total' => 0.0, 'merchant_gross_total' => 0.0];
        try {
            $rows = Db::name(self::ORDER_PROFIT)->where('is_test', 0)->whereIn('rule_mode', ['legacy', 'new'])
                ->where('create_time', '>=', $monthStart)->field('profit_amount,platform_fee,distributor_fee,merchant_gross')->select()->toArray();
            foreach ($rows as $r) {
                $monthSum['order_count']++;
                $monthSum['profit_total'] += (float)$r['profit_amount'];
                $monthSum['platform_fee_total'] += (float)$r['platform_fee'];
                $monthSum['distributor_fee_total'] += (float)$r['distributor_fee'];
                $monthSum['merchant_gross_total'] += (float)$r['merchant_gross'];
            }
        } catch (\Throwable $e) {
            // 快照表/新列未就绪：返回 0，不阻断首页
        }
        foreach (['profit_total', 'platform_fee_total', 'distributor_fee_total', 'merchant_gross_total'] as $k) {
            $monthSum[$k] = round($monthSum[$k], 2);
        }
        $monthSum['month'] = date('Y-m');

        $recent = [];
        $rows = Db::name(self::CHANGE)->where('archived', 0)->order('change_id desc')->limit(5)->select()->toArray();
        foreach ($rows as $c) {
            $recent[] = $this->changeSummaryRow($c);
        }

        return [
            'identity' => [
                'admin_id' => (int)$admin['admin_id'],
                'account' => (string)$admin['account'],
                'role' => $role,
                'role_label' => ProfitLineAuth::roleLabel($role),
                'level' => (int)$admin['level'],
            ],
            'can' => ProfitLineAuth::adminCanMap($admin),
            'config' => [
                'platform_min' => $cfg['platform_min'],
                'platform_max' => $cfg['platform_max'],
                'distributor_min' => $cfg['distributor_min'],
                'distributor_max' => $cfg['distributor_max'],
                'sum_max' => $cfg['sum_max'],
                'merchant_floor' => $cfg['merchant_floor'],
                'platform_default' => $cfg['platform_default'],
                'distributor_default' => $cfg['distributor_default'],
                'expire_days' => $cfg['expire_days'],
                'role22_mode' => $cfg['role22_mode'],
                'v4_enabled' => $cfg['v4_enabled'],
                'test_order_ids' => $cfg['test_order_ids'],
            ],
            'today' => [
                'date' => $today,
                'pending_audit' => $pendingAudit,
                'pending_confirm' => $pendingConfirm,
                'pending_revise' => $pendingRevise,
                'pending_verify' => $pendingVerify,
                'appeal_pending' => $appealPending,
                'expired_today' => $expiredToday,
                'items' => $items,
            ],
            'month' => $monthSum,
            'recent_changes' => $recent,
        ];
    }

    /** 变更单摘要（列表/最近变更通用） */
    public function changeSummaryRow(array $c): array
    {
        $diff = $this->decodeJson($c['diff_json'] ?? '');
        return [
            'change_id' => (int)$c['change_id'],
            'change_no' => (string)$c['change_no'],
            'batch_no' => (string)($c['batch_no'] ?? ''),
            'mer_id' => (int)$c['mer_id'],
            'mer_name' => (string)($c['mer_name'] ?? ''),
            'change_type' => (string)$c['change_type'],
            'change_type_text' => ProfitLineRules::TYPE_TEXT[$c['change_type']] ?? '',
            'status' => (int)$c['status'],
            'status_text' => ProfitLineRules::STATUS_TEXT[(int)$c['status']] ?? '',
            'reason' => (string)($c['reason'] ?? ''),
            'merchant_reply' => (string)($c['merchant_reply'] ?? ''),
            'operator_name' => (string)($c['operator_name'] ?? ''),
            'submitted_at' => $c['submitted_at'] ?? null,
            'effective_at' => $c['effective_at'] ?? null,
            'sent_at' => $c['sent_at'] ?? null,
            'expire_at' => $c['expire_at'] ?? null,
            'read_at' => $c['read_at'] ?? null,
            'urge_count' => (int)($c['urge_count'] ?? 0),
            'human' => $diff['human'] ?? [],
            'headline' => $diff['summary']['headline'] ?? '',
            'archived' => (int)($c['archived'] ?? 0),
        ];
    }

    /** 旧规则只读对照列表（更多→旧规则） */
    public function legacyList(array $filters, int $page = 1, int $limit = 20): array
    {
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        $merRows = Db::name('merchant')->where('is_del', 0)->order('mer_id asc')->select()->toArray();
        $list = [];
        foreach ($merRows as $m) {
            $mid = (int)$m['mer_id'];
            if (!empty($filters['mer_id']) && (int)$filters['mer_id'] !== $mid) {
                continue;
            }
            $plan = $this->getPlan($mid);
            $lines = $this->getActiveLines($mid);
            $legacy = $this->legacyRates($mid);
            $brief = $this->merchantBrief($m);
            $oldNatural = $legacy['natural'];
            $newNatural = ProfitLineRules::naturalRates($plan['base_platform_rate']);
            $changed = $plan['mode'] !== 'legacy'
                || abs($legacy['platform_rate'] - $plan['base_platform_rate']) > 1e-9
                || count($lines) > 0;
            $list[] = [
                'mer_id' => $mid,
                'mer_name' => $brief['mer_name'],
                'mode' => $plan['mode'],
                'mode_text' => $plan['mode'] === 'new' ? '合作线' : '旧规则',
                'legacy' => [
                    'platform_rate' => $legacy['platform_rate'],
                    'distributor_rate' => $legacy['distributor_rate'],
                    'merchant_rate' => $legacy['merchant_rate'],
                    'natural' => $oldNatural,
                    'rule_name' => $legacy['rule_name'],
                    'rule_id' => $legacy['rule_id'],
                    'has_rule' => $legacy['has_rule'],
                    'source' => $legacy['source'],
                ],
                'new' => [
                    'base_platform_rate' => $plan['base_platform_rate'],
                    'natural' => $newNatural,
                    'lines' => $lines,
                ],
                'changed' => $changed,
                'legacy_ever' => $plan['legacy_ever'],
                'can_rollback' => $plan['mode'] === 'new' && $plan['legacy_ever'] === 1,
            ];
        }
        $count = count($list);
        return ['list' => array_slice($list, ($page - 1) * $limit, $limit), 'count' => $count, 'page' => $page, 'limit' => $limit];
    }

    public function decodeJson($raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }

    public function encodeJson($data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
