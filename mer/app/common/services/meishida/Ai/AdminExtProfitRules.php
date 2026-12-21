<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台 AI 扩展助手（Wave 2）· 分润规则/规则集 确定性校验 + 试算（只读）
// |
// | 数字与校验全部来自确定性代码：
// |   - 旧版分润规则（eb_meishida_profit_rule + item）：复用 ProfitRuleRepository 常量/limitConfig 口径
// |     （角色白名单、区间、团长组合计≤15%、合计≤100%、审核线/商户留存）；
// |   - 分润规则集（V2：set + rule_v2）：复用 ProfitRuleSetRepository 口径
// |     （平台段 10–20%、渠道段 10–60%、商户保底 10%、组合上限、角色类型/归属段、阶梯连续性、维度重复）；
// |   - 试算：直接调用 MeishidaProfitV2CalcRepository::simulate()（与 calculate 同管线/同 allocate，只读、不落快照）；
// |     ProfitSimRules::normalizeRuleRequest() 做入参白名单与边界。
// | AI 只解释；本类不写任何表、不改规则、不生成生效版本。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

use app\common\repositories\meishida\MeishidaProfitV2CalcRepository;
use app\common\repositories\meishida\ProfitRuleRepository;
use app\common\repositories\meishida\ProfitRuleSetRepository;
use app\common\services\meishida\ProfitSimRules;
use think\facade\Db;

class AdminExtProfitRules
{
    const SEGMENT_TEXT = ['platform' => '平台段', 'channel' => '渠道段', 'merchant' => '商户段'];
    const CALC_TYPE_TEXT = [
        'fixed_ratio' => '固定比例', 'fixed_amount' => '固定金额',
        'tiered' => '阶梯比例', 'tiered_amount' => '阶梯金额',
    ];
    const VALUE_BASE_TEXT = ['segment' => '按段预算', 'pool' => '按毛利池'];
    const SET_STATUS_TEXT = [0 => '草稿', 1 => '生效', 2 => '停用', 3 => '已归档'];
    const SET_AUDIT_TEXT = [0 => '待审核', 1 => '审核通过', 2 => '已驳回'];
    const SCOPE_TEXT = ['platform' => '平台默认', 'merchant' => '商户套用'];

    const MAX_RULES = 100;

    // ================================================================ 入口

    /**
     * @param string $domain rule|rule_set
     * @param string $mode explain|check|sim
     * @param int $id rule_id 或 set_id（0=仅草稿）
     * @param array $context 白名单：rule/rule_set/sim
     * @return array facts
     * @throws AiExtException
     */
    public static function profitFacts(string $domain, string $mode, int $id, array $context): array
    {
        if (!in_array($domain, ['rule', 'rule_set'], true)) {
            throw new AiExtException('domain 不合法（需为 rule/rule_set）', 400, 'bad_input');
        }
        try {
            if ($domain === 'rule') return self::ruleFacts($mode, $id, $context);
            return self::ruleSetFacts($mode, $id, $context);
        } catch (AiExtException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new AiExtException('分润规则数据读取异常，请稍后重试或人工核对', 500, 'data_error');
        }
    }

    // ================================================================ 旧版分润规则（rule）

    private static function ruleFacts(string $mode, int $id, array $context): array
    {
        $draft = is_array($context['rule'] ?? null) ? $context['rule'] : null;
        $ruleId = $id > 0 ? $id : (int)($draft['rule_id'] ?? 0);
        $rule = [];
        $items = [];
        $source = 'draft';
        if ($ruleId > 0 && $draft === null) {
            $rule = Db::name('meishida_profit_rule')->where('rule_id', $ruleId)->where('is_del', 0)->find() ?: [];
            if (!$rule) throw new AiExtException('分润规则不存在或已删除', 404, 'not_found');
            $items = Db::name('meishida_profit_rule_item')->where('rule_id', $ruleId)->order('sort asc')->select()->toArray();
            $source = 'db';
        } elseif ($draft !== null) {
            if ($ruleId > 0) {
                $rule = Db::name('meishida_profit_rule')->where('rule_id', $ruleId)->where('is_del', 0)->find() ?: [];
            }
            $rule = array_merge($rule, [
                'rule_name' => isset($draft['rule_name']) ? AdminExtRules::s($draft['rule_name'], 64) : (string)($rule['rule_name'] ?? '未命名规则（草稿）'),
                'mer_id' => isset($draft['mer_id']) ? AdminExtRules::intval($draft['mer_id']) : (int)($rule['mer_id'] ?? 0),
                'product_id' => isset($draft['product_id']) ? AdminExtRules::intval($draft['product_id']) : (int)($rule['product_id'] ?? 0),
                'effective_from' => $draft['effective_from'] ?? ($rule['effective_from'] ?? null),
                'effective_to' => $draft['effective_to'] ?? ($rule['effective_to'] ?? null),
                'status' => $draft['status'] ?? ($rule['status'] ?? 0),
                'audit_status' => $draft['audit_status'] ?? ($rule['audit_status'] ?? 1),
            ]);
            if (isset($draft['items']) && is_array($draft['items'])) {
                $items = array_slice(array_values($draft['items']), 0, 30);
            } elseif ($ruleId > 0) {
                $items = Db::name('meishida_profit_rule_item')->where('rule_id', $ruleId)->order('sort asc')->select()->toArray();
            }
            $source = 'draft';
        } else {
            throw new AiExtException('缺少分润规则 id 或草稿 rule.items', 400, 'bad_input');
        }

        if (!$items) {
            throw new AiExtException('分润规则明细为空，无法校验', 400, 'bad_input');
        }

        $limits = [];
        try {
            $limits = app()->make(ProfitRuleRepository::class)->limitConfig();
        } catch (\Throwable $e) {
            $limits = [];
        }
        $roleNames = ProfitRuleRepository::ROLE_NAMES;
        $hardTotal = ProfitRuleRepository::HARD_TOTAL;
        $auditTotal = (int)($limits['audit_total'] ?? ProfitRuleRepository::AUDIT_TOTAL);
        $targetTotal = (int)($limits['target_total'] ?? ProfitRuleRepository::DEFAULT_TARGET_TOTAL);
        $merchantRestMin = (int)($limits['merchant_rest_min'] ?? ProfitRuleRepository::MERCHANT_REST_MIN);
        $ranges = (array)($limits['ranges'] ?? []);
        $groupCaps = ProfitRuleRepository::GROUP_CAPS;
        $roleGroup = ProfitRuleRepository::ROLE_GROUP;

        $checks = [];
        $scopeLabel = ((int)($rule['mer_id'] ?? 0) > 0 ? '商户级规则' : ((int)($rule['product_id'] ?? 0) > 0 ? '商品级规则' : '平台全局规则'));
        $checks[] = AdminExtRules::check('source', '数据来源', $source === 'db' ? 'pass' : 'info',
            $source === 'db' ? ('已读取规则 #' . $ruleId . '（只读）') : '当前为页面草稿值（未保存）：校验结果仅作保存前参考，最终以保存接口校验为准');
        $st = (int)($rule['status'] ?? 0);
        $auditSt = (int)($rule['audit_status'] ?? 1);
        $checks[] = AdminExtRules::check('rule_state', '规则状态', 'info',
            '作用范围：' . $scopeLabel . '；规则状态：' . ($st === 1 ? '启用' : '停用') . '；审核状态：' . ([0 => '待平台审核', 1 => '审核通过', 2 => '已驳回'][$auditSt] ?? '未知')
            . ($auditSt === 0 ? '（待审核规则保存后不会立即生效）' : ''));
        $effFrom = trim((string)($rule['effective_from'] ?? ''));
        $effTo = trim((string)($rule['effective_to'] ?? ''));
        if ($effFrom !== '' || $effTo !== '') {
            $bad = ($effFrom !== '' && $effTo !== '' && strtotime($effTo) <= strtotime($effFrom));
            $checks[] = AdminExtRules::check('effective_window', '生效时间', $bad ? 'fail' : 'pass',
                $bad ? '生效结束时间必须晚于开始时间' : ('生效起止：' . ($effFrom !== '' ? $effFrom : '即时') . ' ~ ' . ($effTo !== '' ? $effTo : '长期')));
        }

        $missingRoles = [];
        $seen = [];
        $total = 0;
        $groupSums = [];
        $half = [];
        foreach ($items as $idx => $it) {
            $rawRole = trim((string)($it['role_key'] ?? ''));
            $role = $rawRole;
            $display = $roleNames[$role] ?? $role;
            if (!isset($roleNames[$role])) {
                $checks[] = AdminExtRules::check('role_valid_' . $idx, '角色 #' . ($idx + 1), 'fail', '角色「' . AdminExtRules::s($display, 20) . '」不在可配置角色清单内，保存将被拒绝');
                continue;
            }
            if (isset($seen[$role])) {
                $checks[] = AdminExtRules::check('role_dup_' . $idx, '角色重复', 'fail', '角色「' . $display . '」重复配置，同一角色只能一行');
                continue;
            }
            $seen[$role] = true;
            $rateType = (int)($it['rate_type'] ?? 1);
            if ($rateType === 2) {
                $checks[] = AdminExtRules::check('rate_type_' . $idx, $display . ' 计费方式', 'fail', '定额分润已停用，请按利润比例配置或走费用/补贴');
            }
            $rawVal = $it['value'] ?? null;
            if (!is_numeric($rawVal)) {
                $checks[] = AdminExtRules::check('value_num_' . $idx, $display . ' 比例', 'fail', $display . ' 比例必须是数字');
                continue;
            }
            $val = (float)$rawVal;
            if ($val < 0) {
                $checks[] = AdminExtRules::check('value_neg_' . $idx, $display . ' 比例', 'fail', $display . ' 比例不能为负');
                continue;
            }
            if (abs($val - round($val)) > 0.0001) {
                $half[] = $display . ' ' . rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.') . '%';
            }
            $ival = (int)round($val);
            $range = $ranges[$role] ?? null;
            $min = $range ? (int)$range['min'] : 0;
            $max = $range ? (int)$range['max'] : 100;
            if ($ival < $min || $ival > $max) {
                $checks[] = AdminExtRules::check('value_range_' . $idx, $display . ' 比例区间', 'fail',
                    $display . '比例 ' . $ival . '% 超出允许区间 ' . $min . '%–' . $max . '%（请调整至区间内）');
            } else {
                $checks[] = AdminExtRules::check('value_range_' . $idx, $display . ' 比例区间', 'pass', $display . ' ' . $ival . '%（允许 ' . $min . '%–' . $max . '%）');
            }
            $total += $ival;
            if (isset($roleGroup[$role])) {
                $g = $roleGroup[$role];
                $groupSums[$g] = ($groupSums[$g] ?? 0) + $ival;
            }
        }
        foreach ($groupCaps as $group => $cap) {
            $sum = $groupSums[$group] ?? 0;
            if ($sum > $cap) {
                $checks[] = AdminExtRules::check('group_cap_' . $group, '团长组合计', 'fail',
                    '团长类角色合计 ' . $sum . '% 超过上限 ' . $cap . '%（需至少下调 ' . ($sum - $cap) . ' 个百分点）');
            } elseif ($sum > 0) {
                $checks[] = AdminExtRules::check('group_cap_' . $group, '团长组合计', 'pass', '团长类角色合计 ' . $sum . '%（上限 ' . $cap . '%）');
            }
        }
        if ($total > $hardTotal) {
            $checks[] = AdminExtRules::check('total_hard', '角色比例合计', 'fail',
                '角色比例合计 ' . $total . '% 超过硬上限 ' . $hardTotal . '%（需至少下调 ' . ($total - $hardTotal) . ' 个百分点）');
        } else {
            $checks[] = AdminExtRules::check('total_hard', '角色比例合计', 'pass', '角色比例合计 ' . $total . '%（硬上限 ' . $hardTotal . '%）');
        }
        $merchantRest = $hardTotal - $total;
        if ($merchantRestMin > 0 && $merchantRest < $merchantRestMin) {
            $checks[] = AdminExtRules::check('merchant_rest', '商户留存', 'fail',
                '商户留存 ' . $merchantRest . '% 低于平台配置下限 ' . $merchantRestMin . '%（需至少下调 ' . ($merchantRestMin - $merchantRest) . ' 个百分点角色比例）');
        } elseif ($merchantRest <= 0) {
            $checks[] = AdminExtRules::check('merchant_rest', '商户留存', 'warn', '商户留存为 0%：角色分配合计 100%，商户不保留毛利，请确认是否符合经营策略');
        } elseif ($merchantRest < 10) {
            $checks[] = AdminExtRules::check('merchant_rest', '商户留存', 'warn', '商户留存仅 ' . $merchantRest . '%（低于 10% 建议线），请确认是否影响商户合作');
        } else {
            $checks[] = AdminExtRules::check('merchant_rest', '商户留存', 'pass', '商户留存 ' . $merchantRest . '%（=100%−角色合计）');
        }
        $needAudit = false;
        $auditReason = '';
        if ($merchantRestMin > 0 && $merchantRest < $merchantRestMin) {
            $needAudit = true;
            $auditReason = 'merchant_rest';
        } elseif ($total > $auditTotal && ($auditTotal >= $targetTotal || $total < $targetTotal)) {
            $needAudit = true;
            $auditReason = 'total';
        }
        if ($needAudit) {
            $checks[] = AdminExtRules::check('audit_line', '审核线判定', 'warn',
                '角色比例合计 ' . $total . '% 触发平台审核（审核线 ' . $auditTotal . '%；' . ($auditReason === 'merchant_rest' ? '商户留存低于下限' : '合计超过审核线且未达归一目标') . '），保存后需平台审核通过才生效');
        } else {
            $checks[] = AdminExtRules::check('audit_line', '审核线判定', 'pass', '未触发平台审核（审核线 ' . $auditTotal . '%，归一目标 ' . $targetTotal . '%）');
        }
        if (!isset($seen['platform'])) {
            $checks[] = AdminExtRules::check('coverage_platform', '角色覆盖', 'warn', '未配置平台分成（平台角色）：平台收益为 0%，请确认是否符合平台规则');
        }
        if ($total <= 0) {
            $checks[] = AdminExtRules::check('coverage_total', '角色覆盖', 'warn', '所有角色比例合计为 0%，商户留存 100%，请确认是否漏配');
        }
        if ($half) {
            $checks[] = AdminExtRules::check('rate_integer', '比例取整', 'warn', '以下比例含小数，保存时按整数四舍五入：' . implode('、', array_slice($half, 0, 6)));
        }
        $checks[] = AdminExtRules::check('no_auto_save', '操作边界', 'info', '本助手只读校验与解释，不保存规则、不生成生效版本；修改比例后请人工在页面保存并完成审核/发布');

        $itemsOut = [];
        foreach ($items as $it) {
            $rk = (string)($it['role_key'] ?? '');
            $itemsOut[] = [
                'role_name' => $roleNames[$rk] ?? AdminExtRules::s($rk, 20),
                'value' => AdminExtRules::money($it['value'] ?? 0),
                'rate_type_text' => ((int)($it['rate_type'] ?? 1) === 2) ? '定额（已停用）' : '利润比例',
            ];
        }
        $target = [
            'source_label' => $source === 'db' ? ('规则 #' . $ruleId) : '页面草稿（未保存）',
            'rule_name' => AdminExtRules::s($rule['rule_name'] ?? '', 64),
            'scope_label' => $scopeLabel,
            'status_text' => $st === 1 ? '启用' : '停用',
            'audit_status_text' => [0 => '待平台审核', 1 => '审核通过', 2 => '已驳回'][$auditSt] ?? '未知',
            'effective_from' => $effFrom,
            'effective_to' => $effTo,
            'items' => $itemsOut,
            'total' => $total,
            'merchant_rest' => $merchantRest,
            'audit_total' => $auditTotal,
            'target_total' => $targetTotal,
            'merchant_rest_min' => $merchantRestMin,
            'need_audit' => $needAudit,
        ];

        $sim = null;
        $simNote = '';
        if ($mode === 'sim') {
            $simRaw = self::simInput($context);
            $simRes = self::runSim($simRaw, null, 0, 'rule');
            if (!empty($simRes['bad_input'])) {
                throw new AiExtException((string)($simRes['error'] !== '' ? $simRes['error'] : '试算参数不合法'), 400, 'bad_input');
            }
            if ($simRes['sim'] !== null) {
                $sim = $simRes['sim'];
                $simNote = '旧版分润规则属于历史体系，不参与分润 V2 引擎试算；本次试算按当前生效分润规则集/覆盖参数计算，仅供理解现行分润口径（不代表旧规则生效结果）。' . ($simRes['defaults_used'] ? ' 未提供订单参数，已使用示例值（结算价 100 / 成本 60 / 成本模块 5）。' : '');
                $checks[] = AdminExtRules::check('sim_note', '试算口径', 'info', $simNote);
            } else {
                $checks[] = AdminExtRules::check('sim_engine', '试算引擎', 'fail', '试算失败：' . ($simRes['error'] !== '' ? $simRes['error'] : '引擎暂不可用') . '；可稍后重试或人工核对');
            }
        }

        $rec = self::ruleRecommendation($checks, $total, $merchantRest, $needAudit);

        return [
            'task' => 'admin.profit',
            'domain' => 'rule',
            'page' => 'profit-rule',
            'mode' => $mode,
            'topic' => '分润规则校验与解释',
            'source' => $source,
            'draft' => $source === 'draft',
            'target' => $target,
            'checks' => $checks,
            'risks' => self::profitRisks($checks, $sim),
            'recommendation' => $rec,
            'sim' => $sim,
            'sim_note' => $simNote,
            'default_draft' => null,
        ];
    }

    /** 规则校验建议（确定性；不写库） */
    private static function ruleRecommendation(array $checks, int $total, int $merchantRest, bool $needAudit): array
    {
        $fails = [];
        $warns = [];
        foreach ($checks as $c) {
            if (($c['status'] ?? '') === 'fail') $fails[] = $c;
            if (($c['status'] ?? '') === 'warn') $warns[] = $c;
        }
        if ($fails) {
            return AdminExtRules::recommendation('verify', '存在未通过的硬性校验（' . $fails[0]['label'] . '），请先按提示修正后再保存（本助手不会自动修改）', 0.6, '校验未通过：请先按提示修正后再保存');
        }
        if ($needAudit) {
            return AdminExtRules::recommendation('verify', '规则可通过保存校验，但将进入平台审核；请确认合计 ' . $total . '% 与商户留存 ' . $merchantRest . '% 符合策略', 0.55, '可通过保存校验，但将进入平台审核，请人工确认');
        }
        if ($warns) {
            return AdminExtRules::recommendation('agree', '硬性校验通过，但有提醒项需人工确认（' . $warns[0]['label'] . '）', 0.58, '硬性校验通过，有提醒项需人工确认');
        }
        return AdminExtRules::recommendation('agree', '角色区间/组合上限/合计与留存校验通过，可人工保存（保存后仍按规则审核/生效流程）', 0.66, '校验通过，可人工保存（保存后仍按审核/生效流程）');
    }

    // ================================================================ 分润规则集（rule_set，V2）

    private static function ruleSetFacts(string $mode, int $id, array $context): array
    {
        $draft = is_array($context['rule_set'] ?? null) ? $context['rule_set'] : null;
        $setId = $id > 0 ? $id : (int)($draft['set_id'] ?? 0);
        $set = [];
        $rules = [];
        $source = 'draft';
        if ($setId > 0 && $draft === null) {
            $set = Db::name('meishida_profit_rule_set')->where('set_id', $setId)->where('is_del', 0)->find() ?: [];
            if (!$set) throw new AiExtException('分润规则集不存在或已删除', 404, 'not_found');
            $rules = Db::name('meishida_profit_rule_v2')->where('set_id', $setId)->where('is_del', 0)
                ->order('segment asc, priority asc, rule_id asc')->select()->toArray();
            $source = 'db';
        } elseif ($draft !== null) {
            if ($setId > 0) {
                $set = Db::name('meishida_profit_rule_set')->where('set_id', $setId)->where('is_del', 0)->find() ?: [];
            }
            $set = array_merge($set, [
                'set_name' => isset($draft['set_name']) ? AdminExtRules::s($draft['set_name'], 64) : (string)($set['set_name'] ?? '未命名规则集（草稿）'),
                'scope_type' => isset($draft['scope_type']) ? AdminExtRules::s($draft['scope_type'], 16) : (string)($set['scope_type'] ?? 'platform'),
                'scope_id' => isset($draft['scope_id']) ? AdminExtRules::intval($draft['scope_id']) : (int)($set['scope_id'] ?? 0),
                'version' => isset($draft['version']) ? AdminExtRules::intval($draft['version']) : (int)($set['version'] ?? 0),
                'status' => $draft['status'] ?? ($set['status'] ?? 0),
                'audit_status' => $draft['audit_status'] ?? ($set['audit_status'] ?? 1),
                'effective_from' => $draft['effective_from'] ?? ($set['effective_from'] ?? null),
                'effective_to' => $draft['effective_to'] ?? ($set['effective_to'] ?? null),
            ]);
            if (isset($draft['rules']) && is_array($draft['rules'])) {
                $rules = array_slice(array_values($draft['rules']), 0, self::MAX_RULES);
            } elseif ($setId > 0) {
                $rules = Db::name('meishida_profit_rule_v2')->where('set_id', $setId)->where('is_del', 0)
                    ->order('segment asc, priority asc, rule_id asc')->select()->toArray();
            }
            $source = 'draft';
        } else {
            throw new AiExtException('缺少分润规则集 id 或草稿 rule_set.rules', 400, 'bad_input');
        }

        $roleTypes = [];
        try {
            foreach (Db::name('meishida_profit_role_type')->order('sort asc, role_type_id asc')->select()->toArray() as $rt) {
                $roleTypes[(string)$rt['role_key']] = $rt;
            }
        } catch (\Throwable $e) {
        }
        $segCfg = ['platform' => ['min' => 10.0, 'max' => 20.0], 'channel' => ['min' => 10.0, 'max' => 60.0], 'merchant_floor' => 10.0];
        try {
            $c = app()->make(ProfitRuleSetRepository::class)->segmentConfig();
            if (is_array($c)) {
                $segCfg = [
                    'platform' => ['min' => (float)($c['platform']['min'] ?? 10), 'max' => (float)($c['platform']['max'] ?? 20)],
                    'channel' => ['min' => (float)($c['channel']['min'] ?? 10), 'max' => (float)($c['channel']['max'] ?? 60)],
                    'merchant_floor' => (float)($c['merchant_floor'] ?? 10),
                ];
            }
        } catch (\Throwable $e) {
        }

        // 规则归一（仅保留白名单字段；不把 uid/subject_id 放进对外 facts）
        $normRules = [];
        $truncated = 0;
        $rawCount = count($rules);
        foreach ($rules as $idx => $raw) {
            if (count($normRules) >= self::MAX_RULES) { $truncated++; break; }
            if (!is_array($raw)) {
                $normRules[] = ['_bad' => true, '_index' => $idx + 1];
                continue;
            }
            $segment = strtolower(AdminExtRules::s($raw['segment'] ?? 'channel', 16));
            if ($segment === '') $segment = 'channel';
            $subjectType = strtolower(AdminExtRules::s($raw['subject_type'] ?? 'role_type', 16));
            if ($subjectType === '') $subjectType = 'role_type';
            $subjectId = AdminExtRules::s($raw['subject_id'] ?? '', 40);
            if ($subjectType === 'segment') $subjectId = $segment;
            $valueBase = strtolower(AdminExtRules::s($raw['value_base'] ?? '', 16));
            if ($valueBase === '') $valueBase = ($subjectType === 'segment' ? 'pool' : 'segment');
            $calcType = strtolower(AdminExtRules::s($raw['calc_type'] ?? 'fixed_ratio', 24));
            if ($calcType === '') $calcType = 'fixed_ratio';
            $scopeType = strtolower(AdminExtRules::s($raw['scope_type'] ?? 'platform', 16));
            if ($scopeType === '') $scopeType = 'platform';
            $merId = AdminExtRules::intval($raw['mer_id'] ?? 0);
            if ($scopeType === 'platform' && $merId > 0) $scopeType = 'merchant';
            $status = array_key_exists('status', $raw) ? AdminExtRules::intval($raw['status']) : 1;
            $normRules[] = [
                '_index' => $idx + 1,
                'segment' => $segment,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'value_base' => $valueBase,
                'calc_type' => $calcType,
                'value' => AdminExtRules::num($raw['value'] ?? 0),
                'fixed_amount' => AdminExtRules::num($raw['fixed_amount'] ?? 0),
                'rule_name' => AdminExtRules::s($raw['rule_name'] ?? '', 64),
                'scope_type' => $scopeType,
                'mer_id' => $merId,
                'category_id' => AdminExtRules::intval($raw['category_id'] ?? 0),
                'product_id' => AdminExtRules::intval($raw['product_id'] ?? 0),
                'sku_unique' => AdminExtRules::s($raw['sku_unique'] ?? '', 64),
                'status' => $status,
                'tiers' => is_array($raw['tiers'] ?? null) ? $raw['tiers'] : [],
                'min_order' => AdminExtRules::num($raw['min_order'] ?? 0),
                'max_order' => AdminExtRules::num($raw['max_order'] ?? 0),
                'priority' => array_key_exists('priority', $raw) ? AdminExtRules::intval($raw['priority']) : 100,
                'effective_from' => AdminExtRules::s($raw['effective_from'] ?? '', 32),
                'effective_to' => AdminExtRules::s($raw['effective_to'] ?? '', 32),
                'rule_scope' => 'global',
            ];
        }

        $setStatus = (int)($set['status'] ?? 0);
        $setAudit = (int)($set['audit_status'] ?? 1);
        $scopeType = (string)($set['scope_type'] ?? 'platform');
        $scopeId = (int)($set['scope_id'] ?? 0);
        $scopeLabel = $scopeType === 'merchant' ? '商户套用版' : '平台默认版';
        $effFrom = trim((string)($set['effective_from'] ?? ''));
        $effTo = trim((string)($set['effective_to'] ?? ''));

        $checks = [];
        $checks[] = AdminExtRules::check('source', '数据来源', $source === 'db' ? 'pass' : 'info',
            $source === 'db' ? ('已读取规则集 #' . $setId . '（只读）') : '当前为页面草稿值（未保存）：校验结果仅作保存前参考，最终以保存接口校验为准');
        if ($source === 'db' && $setStatus !== 0) {
            $checks[] = AdminExtRules::check('set_editable', '规则集状态', 'warn',
                '当前规则集为「' . (self::SET_STATUS_TEXT[$setStatus] ?? '未知') . '」，仅草稿状态可编辑；本次为只读校验，修改请先复制为新草稿');
        } else {
            $checks[] = AdminExtRules::check('set_status', '规则集状态', 'info',
                '适用范围：' . $scopeLabel . '；版本：v' . (int)($set['version'] ?? 0) . '；状态：' . (self::SET_STATUS_TEXT[$setStatus] ?? '未知') . '；审核：' . (self::SET_AUDIT_TEXT[$setAudit] ?? '未知'));
        }
        if ($scopeType === 'merchant' && $scopeId <= 0) {
            $checks[] = AdminExtRules::check('scope_id', '适用范围', 'fail', '商户套用版必须选择商户');
        } elseif ($scopeType === 'platform' && $scopeId > 0) {
            $checks[] = AdminExtRules::check('scope_id', '适用范围', 'warn', '平台默认版的适用范围应为全平台（scope_id=0），当前带了商户参数，请核对');
        } elseif (!in_array($scopeType, ['platform', 'merchant'], true)) {
            $checks[] = AdminExtRules::check('scope_type', '适用范围', 'fail', '适用范围只能为平台默认版或商户套用版');
        }
        if ($effFrom !== '' && $effTo !== '') {
            $bad = strtotime($effTo) <= strtotime($effFrom);
            $checks[] = AdminExtRules::check('effective_window', '生效窗口', $bad ? 'fail' : 'pass',
                $bad ? '生效结束时间必须晚于生效开始时间' : ('生效窗口：' . AdminExtRules::fmtTime($effFrom) . ' ~ ' . AdminExtRules::fmtTime($effTo)));
        } elseif ($effFrom !== '' || $effTo !== '') {
            $checks[] = AdminExtRules::check('effective_window', '生效窗口', 'pass', '生效窗口：' . ($effFrom !== '' ? AdminExtRules::fmtTime($effFrom) : '即时') . ' ~ ' . ($effTo !== '' ? AdminExtRules::fmtTime($effTo) : '长期'));
        }
        if ($truncated > 0) {
            $checks[] = AdminExtRules::check('rules_truncated', '规则数量', 'warn', '规则数 ' . $rawCount . ' 条，本次仅校验前 ' . self::MAX_RULES . ' 条（其余 ' . $truncated . ' 条未参与校验）');
        }
        if (!$normRules) {
            $checks[] = AdminExtRules::check('rules_exists', '规则明细', 'fail', '规则集至少需要一条规则');
        }

        $dims = [];
        $platformSum = 0.0;
        $channelSum = 0.0;
        $plateTiered = false;
        $coveredRoles = [];
        $coveredChannelRoles = [];
        $groupSums = [];
        $activeChannelRoles = [];
        foreach ($roleTypes as $rk => $rt) {
            if ((string)($rt['segment'] ?? '') === 'channel' && (int)($rt['status'] ?? 1) === 1) $activeChannelRoles[$rk] = (string)($rt['role_name'] ?? $rk);
        }
        foreach ($normRules as $r) {
            if (!empty($r['_bad'])) {
                $checks[] = AdminExtRules::check('rule_format_' . $r['_index'], '第 ' . $r['_index'] . ' 条规则', 'fail', '第 ' . $r['_index'] . ' 条规则格式错误');
                continue;
            }
            $idx = (int)$r['_index'];
            $segText = self::SEGMENT_TEXT[$r['segment']] ?? $r['segment'];
            $dimKey = implode('|', [$r['segment'], $r['subject_type'], $r['subject_id'], $r['scope_type'], $r['mer_id'], $r['category_id'], $r['product_id'], $r['sku_unique']]);
            if (isset($dims[$dimKey])) {
                $checks[] = AdminExtRules::check('rule_dup_' . $idx, '第 ' . $idx . ' 条规则', 'fail',
                    '第 ' . $idx . ' 条规则与第 ' . $dims[$dimKey] . ' 条规则维度重复（同一段/主体/范围只能一条）');
            } else {
                $dims[$dimKey] = $idx;
            }
            if (!isset(self::SEGMENT_TEXT[$r['segment']])) {
                $checks[] = AdminExtRules::check('rule_segment_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则归属段无效（仅平台段/渠道段/商户段）');
                continue;
            }
            if (!in_array($r['subject_type'], ['role_type', 'segment', 'subject'], true)) {
                $checks[] = AdminExtRules::check('rule_subject_type_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则主体类型无效（仅角色类型/段比例/指定主体）');
                continue;
            }
            if (!in_array($r['value_base'], ['segment', 'pool'], true)) {
                $checks[] = AdminExtRules::check('rule_value_base_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则基数无效（仅按段预算/按毛利池）');
            }
            if (!in_array($r['calc_type'], ['fixed_ratio', 'tiered', 'fixed_amount', 'tiered_amount'], true)) {
                $checks[] = AdminExtRules::check('rule_calc_type_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则计费方式无效');
                continue;
            }
            if ($r['segment'] === 'merchant' && $r['subject_type'] === 'role_type') {
                $checks[] = AdminExtRules::check('rule_merchant_role_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则：渠道角色不能挂在商户段（商户段=100−平台段−渠道段）');
            }
            if ($r['subject_type'] === 'segment' && $r['value_base'] !== 'pool') {
                $checks[] = AdminExtRules::check('rule_segment_base_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则：段比例规则基数必须是毛利池');
            }
            if ($r['subject_type'] === 'role_type') {
                if (!isset($roleTypes[$r['subject_id']])) {
                    $checks[] = AdminExtRules::check('rule_role_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则：角色类型不存在（请核对角色绑定）');
                } else {
                    $role = $roleTypes[$r['subject_id']];
                    $roleName = (string)($role['role_name'] ?? $r['subject_id']);
                    if ((int)($role['status'] ?? 1) !== 1) {
                        $checks[] = AdminExtRules::check('rule_role_status_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则：角色类型「' . $roleName . '」已停用，不能再配置规则');
                    }
                    if ((string)($role['segment'] ?? '') !== $r['segment']) {
                        $checks[] = AdminExtRules::check('rule_role_segment_' . $idx, '第 ' . $idx . ' 条规则', 'fail',
                            '第 ' . $idx . ' 条规则：角色「' . $roleName . '」归属' . (self::SEGMENT_TEXT[(string)($role['segment'] ?? '')] ?? '其他段') . '，不能挂在' . $segText);
                    }
                }
            }
            if ($r['subject_type'] === 'subject') {
                if ($r['subject_id'] === '' || !ctype_digit($r['subject_id'])) {
                    $checks[] = AdminExtRules::check('rule_subject_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则：指定主体的主体编号不合法');
                }
            }
            // 取值校验
            $isRatio = in_array($r['calc_type'], ['fixed_ratio', 'tiered'], true);
            if ($isRatio) {
                if ($r['value'] < 0 || $r['value'] > 100) {
                    $checks[] = AdminExtRules::check('rule_value_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则：比例 ' . self::fmtNum($r['value']) . '% 超出 0–100% 区间');
                }
            } else {
                if ($r['fixed_amount'] < 0 || $r['fixed_amount'] > 100000) {
                    $checks[] = AdminExtRules::check('rule_amount_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则：定额需在 0–100000 元/单之间');
                }
            }
            if (strpos($r['calc_type'], 'tiered') === 0) {
                $tierCheck = self::checkTiers($r['tiers'] ?? [], $idx);
                if ($tierCheck !== '') {
                    $checks[] = AdminExtRules::check('rule_tiers_' . $idx, '第 ' . $idx . ' 条规则（阶梯）', $tierCheck === 'missing' ? 'warn' : 'fail',
                        $tierCheck === 'missing' ? ('第 ' . $idx . ' 条规则为阶梯计算，但草稿未带阶梯明细，无法校验连续性（保存时会强制校验）') : $tierCheck);
                }
            }
            if ($r['scope_type'] === 'merchant' && $r['mer_id'] <= 0) {
                $checks[] = AdminExtRules::check('rule_scope_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则：商户级范围必须指定商户');
            }
            if ($r['scope_type'] === 'sku' && ($r['product_id'] <= 0 || $r['sku_unique'] === '')) {
                $checks[] = AdminExtRules::check('rule_scope_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则：SKU 级范围必须指定商品和 SKU');
            }
            if ($r['max_order'] > 0 && $r['max_order'] <= $r['min_order']) {
                $checks[] = AdminExtRules::check('rule_order_' . $idx, '第 ' . $idx . ' 条规则', 'fail', '第 ' . $idx . ' 条规则：订单金额上限必须大于下限');
            }

            // 段预算（仅 global + segment + pool + 平台/商户范围 + 启用，且非阶梯）
            $isBudget = $r['rule_scope'] === 'global' && $r['subject_type'] === 'segment' && $r['value_base'] === 'pool'
                && in_array($r['scope_type'], ['platform', 'merchant'], true) && $r['status'] === 1;
            if ($isBudget) {
                if (strpos($r['calc_type'], 'tiered') === 0) {
                    $plateTiered = true;
                } else {
                    if ($r['calc_type'] === 'fixed_ratio') {
                        if ($r['segment'] === 'platform') $platformSum += $r['value'];
                        if ($r['segment'] === 'channel') $channelSum += $r['value'];
                    } elseif ($r['calc_type'] === 'fixed_amount') {
                        if ($r['segment'] === 'platform') $platformSum += $r['value'];
                        if ($r['segment'] === 'channel') $channelSum += $r['value'];
                    }
                }
            }
            if ($r['subject_type'] === 'role_type' && $r['status'] === 1) {
                $coveredRoles[$r['subject_id']] = true;
                if ($r['segment'] === 'channel') $coveredChannelRoles[$r['subject_id']] = true;
            }
            // 组合上限（角色类型 + pool + 非阶梯）
            if ($r['subject_type'] === 'role_type' && $r['value_base'] === 'pool' && strpos($r['calc_type'], 'tiered') !== 0 && $r['status'] === 1) {
                $role = $roleTypes[$r['subject_id']] ?? null;
                if ($role && (string)($role['cap_group'] ?? '') !== '') {
                    $g = (string)$role['cap_group'];
                    if (!isset($groupSums[$g])) $groupSums[$g] = ['sum' => 0.0, 'cap' => (float)($role['cap_group_ratio'] ?? 0), 'roles' => []];
                    $groupSums[$g]['sum'] += $r['value'];
                    $groupSums[$g]['roles'][$r['subject_id']] = (string)($role['role_name'] ?? $r['subject_id']);
                }
            }
        }

        if ($plateTiered) {
            $checks[] = AdminExtRules::check('segment_tiered', '段预算口径', 'warn', '规则集包含阶梯规则（P2 生效），段区间预算按非阶梯规则校验');
        }
        if ($normRules) {
            $pf = $segCfg['platform'];
            $cf = $segCfg['channel'];
            $pfOk = $platformSum >= $pf['min'] - 0.000001 && $platformSum <= $pf['max'] + 0.000001;
            $checks[] = AdminExtRules::check('segment_platform', '平台段预算', $pfOk ? 'pass' : 'fail',
                '平台段 ' . self::fmtNum($platformSum) . '%（允许区间 ' . self::fmtNum($pf['min']) . '–' . self::fmtNum($pf['max']) . '%）'
                . ($pfOk ? ' → 符合' : ' → 超出区间，请调整段比例规则' . ($platformSum < $pf['min'] ? '（需上调至少 ' . self::fmtNum($pf['min'] - $platformSum) . ' 个百分点）' : '（需下调至少 ' . self::fmtNum($platformSum - $pf['max']) . ' 个百分点）')));
            $cfOk = $channelSum >= $cf['min'] - 0.000001 && $channelSum <= $cf['max'] + 0.000001;
            $checks[] = AdminExtRules::check('segment_channel', '渠道段预算', $cfOk ? 'pass' : 'fail',
                '渠道段 ' . self::fmtNum($channelSum) . '%（允许区间 ' . self::fmtNum($cf['min']) . '–' . self::fmtNum($cf['max']) . '%）'
                . ($cfOk ? ' → 符合' : ' → 超出区间，请调整段比例规则' . ($channelSum < $cf['min'] ? '（需上调至少 ' . self::fmtNum($cf['min'] - $channelSum) . ' 个百分点）' : '（需下调至少 ' . self::fmtNum($channelSum - $cf['max']) . ' 个百分点）')));
            $merchantRemain = round(100 - $platformSum - $channelSum, 2);
            $floor = (float)$segCfg['merchant_floor'];
            $mfOk = $merchantRemain >= $floor - 0.000001;
            $checks[] = AdminExtRules::check('merchant_floor', '商户段保底', $mfOk ? 'pass' : 'fail',
                '商户段 ' . self::fmtNum($merchantRemain) . '%（=100−平台段−渠道段；保底 ' . self::fmtNum($floor) . '%）'
                . ($mfOk ? ' → 符合' : ' → 低于保底，需至少下调 ' . self::fmtNum($floor - $merchantRemain) . ' 个百分点的段比例'));
            foreach ($groupSums as $g => $info) {
                $cap = (float)$info['cap'];
                if ($cap > 100) continue;
                $sum = round($info['sum'], 2);
                $ok = $sum <= $cap + 0.000001;
                $checks[] = AdminExtRules::check('group_cap_' . $g, '组合上限（' . AdminExtRules::s($g, 16) . '）', $ok ? 'pass' : 'fail',
                    '组合「' . AdminExtRules::s($g, 16) . '」合计 ' . self::fmtNum($sum) . '%（上限 ' . self::fmtNum($cap) . '%）'
                    . ($ok ? ' → 符合' : ' → 超出上限，需至少下调 ' . self::fmtNum($sum - $cap) . ' 个百分点'));
            }
            $uncovered = [];
            foreach ($activeChannelRoles as $rk => $rn) {
                if (!isset($coveredChannelRoles[$rk])) $uncovered[] = $rn;
            }
            if ($uncovered) {
                $checks[] = AdminExtRules::check('coverage_roles', '角色覆盖', 'info',
                    '以下渠道角色未配置规则（引擎按未命中/0 处理，请确认是否遗漏）：' . implode('、', array_slice($uncovered, 0, 8)));
            } else {
                $checks[] = AdminExtRules::check('coverage_roles', '角色覆盖', 'pass', '全部启用的渠道角色均已配置规则');
            }
            $checks[] = AdminExtRules::check('segment_summary', '分配合计', 'info',
                '平台段 ' . self::fmtNum($platformSum) . '% + 渠道段 ' . self::fmtNum($channelSum) . '% + 商户段 ' . self::fmtNum($merchantRemain) . '% = 100%');
        }
        $checks[] = AdminExtRules::check('no_auto_save', '操作边界', 'info', '本助手只读校验与解释，不保存/发布/审核规则集，不生成生效版本；修改后请人工在页面保存并按流程发布/审核');

        // 对外展示的规则摘要（中文；不含内部键名/uid/mer_id/role_key）
        $ruleRows = [];
        foreach ($normRules as $r) {
            if (!empty($r['_bad'])) continue;
            $roleName = '';
            if ($r['subject_type'] === 'role_type') {
                $roleName = (string)($roleTypes[$r['subject_id']]['role_name'] ?? '未知角色');
            } elseif ($r['subject_type'] === 'segment') {
                $roleName = ($r['segment'] === 'platform' ? '平台段比例' : ($r['segment'] === 'channel' ? '渠道段比例' : '商户段比例'));
            } else {
                $roleName = '指定主体';
            }
            $valText = in_array($r['calc_type'], ['fixed_ratio', 'tiered'], true)
                ? (self::fmtNum($r['value']) . '%')
                : ('¥' . AdminExtRules::moneyFmt($r['fixed_amount']));
            $ruleRows[] = [
                'segment_text' => self::SEGMENT_TEXT[$r['segment']] ?? $r['segment'],
                'subject_label' => $roleName,
                'rule_name' => $r['rule_name'] !== '' ? $r['rule_name'] : '未命名规则',
                'calc_type_text' => self::CALC_TYPE_TEXT[$r['calc_type']] ?? $r['calc_type'],
                'value_text' => $valText,
                'value_base_text' => self::VALUE_BASE_TEXT[$r['value_base']] ?? $r['value_base'],
                'scope_label' => $r['scope_type'] === 'merchant' ? '商户级范围' : ($r['scope_type'] === 'category' ? '品类级范围' : ($r['scope_type'] === 'sku' ? 'SKU 级范围' : '全平台范围')),
                'status_text' => $r['status'] === 1 ? '启用' : '停用',
            ];
        }
        $target = [
            'source_label' => $source === 'db' ? ('规则集 #' . $setId) : '页面草稿（未保存）',
            'set_name' => AdminExtRules::s($set['set_name'] ?? '', 64),
            'scope_label' => $scopeLabel,
            'version' => (int)($set['version'] ?? 0),
            'status_text' => self::SET_STATUS_TEXT[$setStatus] ?? '未知',
            'audit_status_text' => self::SET_AUDIT_TEXT[$setAudit] ?? '未知',
            'effective_from' => $effFrom,
            'effective_to' => $effTo,
            'rules' => $ruleRows,
            'platform_sum' => round($platformSum, 2),
            'channel_sum' => round($channelSum, 2),
            'merchant_remain' => round(100 - $platformSum - $channelSum, 2),
            'segment_config' => [
                'platform_min' => $segCfg['platform']['min'], 'platform_max' => $segCfg['platform']['max'],
                'channel_min' => $segCfg['channel']['min'], 'channel_max' => $segCfg['channel']['max'],
                'merchant_floor' => $segCfg['merchant_floor'],
            ],
        ];

        $sim = null;
        $simNote = '';
        if ($mode === 'sim') {
            $simRaw = self::simInput($context);
            $draftRules = ($draft !== null) ? $normRules : null;
            $defaultMer = $scopeType === 'merchant' ? $scopeId : 0;
            $simRes = self::runSim($simRaw, $draftRules, $defaultMer, 'rule_set');
            if (!empty($simRes['bad_input'])) {
                throw new AiExtException((string)($simRes['error'] !== '' ? $simRes['error'] : '试算参数不合法'), 400, 'bad_input');
            }
            if ($simRes['sim'] !== null) {
                $sim = $simRes['sim'];
                $simNote = '试算由分润 V2 引擎同源计算（整数分、闭合校验），只读、不写快照、不改规则。';
                if ($simRes['defaults_used']) $simNote .= ' 未提供订单参数，已使用示例值（结算价 100 / 成本 60 / 成本模块 5）。';
                if ($simRes['draft_overrides']) $simNote .= ' 当前为草稿规则覆盖试算：段比例与已存在的渠道角色规则按草稿值临时覆盖（仅试算，不落库；新增角色规则需保存后试算/发布为准）。';
                $checks[] = AdminExtRules::check('sim_note', '试算口径', 'info', $simNote);
            } else {
                $checks[] = AdminExtRules::check('sim_engine', '试算引擎', 'fail', '试算失败：' . ($simRes['error'] !== '' ? $simRes['error'] : '引擎暂不可用') . '；可稍后重试或人工核对');
            }
        }

        $rec = self::ruleSetRecommendation($checks, $platformSum, $channelSum, $setStatus, $source);

        return [
            'task' => 'admin.profit',
            'domain' => 'rule_set',
            'page' => ($source === 'draft' && $id <= 0) ? 'profit-rule-set-edit' : 'profit-rule-set',
            'mode' => $mode,
            'topic' => '分润规则集校验与解释',
            'source' => $source,
            'draft' => $source === 'draft',
            'target' => $target,
            'checks' => $checks,
            'risks' => self::profitRisks($checks, $sim),
            'recommendation' => $rec,
            'sim' => $sim,
            'sim_note' => $simNote,
            'default_draft' => null,
        ];
    }

    private static function ruleSetRecommendation(array $checks, float $platformSum, float $channelSum, int $setStatus, string $source): array
    {
        $fails = [];
        $warns = [];
        foreach ($checks as $c) {
            if (($c['status'] ?? '') === 'fail') $fails[] = $c;
            if (($c['status'] ?? '') === 'warn') $warns[] = $c;
        }
        if ($fails) {
            return AdminExtRules::recommendation('verify', '存在未通过的硬性校验（' . $fails[0]['label'] . '），请先按提示修正后再保存/发布（本助手不会自动修改）', 0.6, '校验未通过：请先按提示修正后再保存/发布');
        }
        if ($source === 'db' && $setStatus !== 0) {
            return AdminExtRules::recommendation('wait', '规则集非草稿状态：如需修改请先复制为新草稿；本次仅只读校验', 0.8, '规则集非草稿：仅只读校验；如需修改请先复制为新草稿');
        }
        if ($warns) {
            return AdminExtRules::recommendation('agree', '硬性校验通过，但有提醒项需人工确认（' . $warns[0]['label'] . '）', 0.58, '硬性校验通过，有提醒项需人工确认');
        }
        return AdminExtRules::recommendation('agree', '段预算/组合上限/覆盖与生效窗口校验通过（平台段 ' . self::fmtNum($platformSum) . '%、渠道段 ' . self::fmtNum($channelSum) . '%），可人工保存/发布', 0.66, '校验通过，可人工保存/发布（本助手不自动保存）');
    }

    /** 阶梯校验（与 ProfitRuleSetRepository 同口径）；返回 ''=通过，'missing'=未带明细，其余=错误文案 */
    private static function checkTiers(array $tiers, int $idx): string
    {
        if (!$tiers) return 'missing';
        $rows = [];
        foreach ($tiers as $i => $t) {
            if (!is_array($t)) return '第 ' . $idx . ' 条规则阶梯格式错误';
            $period = (string)($t['period_type'] ?? 'month');
            if ($period === '') $period = 'month';
            if (!in_array($period, ['month', 'quarter', 'year', 'total'], true)) return '第 ' . $idx . ' 条规则阶梯周期无效';
            $min = AdminExtRules::num($t['sales_min'] ?? 0);
            $max = AdminExtRules::num($t['sales_max'] ?? 0);
            if ($min < 0 || $max < 0) return '第 ' . $idx . ' 条规则阶梯销售额不能为负';
            if ($max > 0 && $max <= $min) return '第 ' . $idx . ' 条规则阶梯上限必须大于下限';
            $tierCalc = (string)($t['tier_calc_type'] ?? 'fixed_ratio');
            if ($tierCalc === '') $tierCalc = 'fixed_ratio';
            if (!in_array($tierCalc, ['fixed_ratio', 'fixed_amount'], true)) return '第 ' . $idx . ' 条规则阶梯取值方式只能固定比例/固定金额';
            $ratio = AdminExtRules::num($t['ratio'] ?? 0);
            $amount = AdminExtRules::num($t['fixed_amount'] ?? 0);
            if ($tierCalc === 'fixed_ratio' && ($ratio < 0 || $ratio > 100)) return '第 ' . $idx . ' 条规则阶梯比例需在 0–100%';
            if ($tierCalc === 'fixed_amount' && ($amount < 0 || $amount > 100000)) return '第 ' . $idx . ' 条规则阶梯定额需在 0–100000 元';
            $rows[] = ['min' => $min, 'max' => $max];
        }
        usort($rows, function ($a, $b) { return $a['min'] <=> $b['min']; });
        $prevMax = 0.0;
        $n = count($rows);
        foreach ($rows as $i => $row) {
            if ($i > 0 && abs($row['min'] - $prevMax) > 0.000001) {
                return '第 ' . $idx . ' 条规则阶梯不连续：第 ' . ($i + 1) . ' 档下限 ' . self::fmtNum($row['min']) . ' ≠ 上一档上限 ' . self::fmtNum($prevMax);
            }
            $prevMax = $row['max'];
            if ($i < $n - 1 && $prevMax <= 0) return '第 ' . $idx . ' 条规则阶梯不连续：第 ' . ($i + 1) . ' 档必须设置上限';
            if ($i === $n - 1 && $row['max'] > 0) return '第 ' . $idx . ' 条规则阶梯末档上限必须留空（=无上限）';
        }
        return '';
    }

    // ================================================================ 试算（引擎同源，只读）

    private static function simInput(array $context): array
    {
        if (is_array($context['sim'] ?? null)) return $context['sim'];
        $allowed = ['mer_id', 'order_amount', 'cost_amount', 'cost_module_amount', 'order_cost_amount', 'monthly_orders',
            'staff_uid', 'staff_ratio_override', 'segment_overrides', 'channel_role_overrides', 'subjects'];
        $out = [];
        foreach ($allowed as $k) {
            if (array_key_exists($k, $context)) $out[$k] = $context[$k];
        }
        return $out;
    }

    /**
     * @param array $simRaw 试算入参（ProfitSimRules 白名单）
     * @param array|null $draftRules 草稿规则集（仅 rule_set 草稿覆盖试算）
     * @return array{sim:?array,error:string,defaults_used:bool,draft_overrides:bool}
     */
    private static function runSim(array $simRaw, ?array $draftRules, int $defaultMerId, string $domain): array
    {
        $defaultsUsed = false;
        if (!$simRaw || !array_key_exists('order_amount', $simRaw)) {
            $defaultsUsed = true;
            $simRaw = array_merge([
                'mer_id' => $defaultMerId, 'order_amount' => 100, 'cost_amount' => 60,
                'cost_module_amount' => 5, 'order_cost_amount' => 0, 'monthly_orders' => 0,
            ], $simRaw);
        }
        $norm = ProfitSimRules::normalizeRuleRequest($simRaw);
        if (empty($norm['ok'])) {
            return ['sim' => null, 'error' => (string)($norm['error'] ?? '试算参数不合法'), 'defaults_used' => $defaultsUsed, 'draft_overrides' => false, 'bad_input' => true];
        }
        $facts = (array)$norm['facts'];
        $merId = (int)($facts['mer_id'] ?? 0);
        if ($merId <= 0 && $defaultMerId > 0) $merId = $defaultMerId;

        $overrides = [
            'settle_amount' => (float)$facts['order_amount'],
            'cost_amount' => (float)$facts['cost_amount'],
            'cost_module_amount' => (float)$facts['cost_module_amount'],
            'order_cost_amount' => (float)$facts['order_cost_amount'],
            'now' => date('Y-m-d H:i:s'),
        ];
        if ((int)$facts['staff_uid'] > 0) $overrides['staff_uid'] = (int)$facts['staff_uid'];
        if ($facts['staff_ratio_override'] !== null) $overrides['staff_ratio_override'] = (float)$facts['staff_ratio_override'];
        if (!empty($facts['subjects'])) $overrides['subjects'] = $facts['subjects'];

        $segmentOverrides = (array)($facts['segment_overrides'] ?? []);
        $channelOverrides = (array)($facts['channel_role_overrides'] ?? []);
        $draftOverrides = false;
        if ($draftRules !== null) {
            $p = 0.0; $c = 0.0; $cr = [];
            foreach ($draftRules as $r) {
                if (!empty($r['_bad'])) continue;
                if ($r['status'] !== 1) continue;
                $isBudget = $r['subject_type'] === 'segment' && $r['value_base'] === 'pool'
                    && in_array($r['scope_type'], ['platform', 'merchant'], true)
                    && $r['calc_type'] === 'fixed_ratio';
                if ($isBudget && $r['segment'] === 'platform') $p += $r['value'];
                if ($isBudget && $r['segment'] === 'channel') $c += $r['value'];
                if ($r['subject_type'] === 'role_type' && $r['segment'] === 'channel' && $r['calc_type'] === 'fixed_ratio'
                    && in_array($r['value_base'], ['segment', 'pool'], true) && $r['status'] === 1) {
                    $cr[$r['subject_id']] = $r['value'];
                }
            }
            if (!$segmentOverrides && ($p > 0 || $c > 0)) {
                $segmentOverrides = ['platform' => $p, 'channel' => $c];
            }
            if (!$channelOverrides && $cr) {
                $channelOverrides = array_slice($cr, 0, 10, true);
            }
            if (!empty($segmentOverrides) || !empty($channelOverrides)) $draftOverrides = true;
        }
        if (!empty($segmentOverrides)) $overrides['segment_overrides'] = $segmentOverrides;
        if (!empty($channelOverrides)) $overrides['channel_role_overrides'] = $channelOverrides;

        try {
            /** @var MeishidaProfitV2CalcRepository $engine */
            $engine = app()->make(MeishidaProfitV2CalcRepository::class);
            $v2Enabled = false;
            try { $v2Enabled = (bool)$engine->enabled(); } catch (\Throwable $e) { $v2Enabled = false; }
            $order = [
                'order_id' => 0, 'mer_id' => $merId, 'uid' => 0,
                'pay_price' => (float)$facts['order_amount'], 'pay_postage' => 0,
            ];
            $r = $engine->simulate($order, $overrides);
            $sim = self::buildSim($r, $facts, $v2Enabled, $draftOverrides, $segmentOverrides, $channelOverrides);
            return ['sim' => $sim, 'error' => '', 'defaults_used' => $defaultsUsed, 'draft_overrides' => $draftOverrides, 'bad_input' => false];
        } catch (\Throwable $e) {
            return ['sim' => null, 'error' => '试算引擎暂不可用，请稍后重试或人工核对', 'defaults_used' => $defaultsUsed, 'draft_overrides' => $draftOverrides, 'bad_input' => false];
        }
    }

    /** 引擎 simulate() 结果 → 精简只读试算摘要（不重算金额，仅汇总/校验闭合） */
    private static function buildSim(array $r, array $facts, bool $v2Enabled, bool $draftOverrides, array $segmentOverrides, array $channelOverrides): array
    {
        $g = round((float)($r['profit_amount'] ?? 0), 2);
        $segment = (array)($r['segment'] ?? []);
        $ratios = (array)($segment['ratios'] ?? []);
        $items = [];
        $platform = 0.0; $channel = 0.0; $staff = 0.0; $merchant = 0.0;
        $staffRatio = 0.0; $staffCapped = 0;
        foreach ((array)($r['items'] ?? []) as $it) {
            $row = [
                'segment_text' => self::SEGMENT_TEXT[(string)($it['segment'] ?? '')] ?? (string)($it['segment'] ?? ''),
                'role_name' => AdminExtRules::s($it['role_name'] ?? (($it['role_key'] ?? '') === 'platform' ? '平台' : (($it['role_key'] ?? '') === 'merchant' ? '商户' : (($it['role_key'] ?? '') === 'merchant_staff' ? '商户业务员' : (string)($it['role_key'] ?? '')))), 24),
                'ratio' => round((float)($it['ratio'] ?? 0), 2),
                'base_amount' => round((float)($it['base_amount'] ?? 0), 2),
                'amount' => round((float)($it['amount'] ?? 0), 2),
                'is_capped' => (int)($it['is_capped'] ?? 0),
            ];
            $items[] = $row;
            $amt = $row['amount'];
            $rk = (string)($it['role_key'] ?? '');
            if ($rk === 'platform') $platform += $amt;
            if ((string)($it['segment'] ?? '') === 'channel') $channel += $amt;
            if ($rk === 'merchant_staff') { $staff += $amt; $staffRatio = $row['ratio']; $staffCapped = $row['is_capped']; }
            if ($rk === 'merchant') $merchant += $amt;
        }
        $platform = round($platform, 2);
        $channel = round($channel, 2);
        $staff = round($staff, 2);
        $merchant = round($merchant, 2);
        $sum = round($platform + $channel + $staff + $merchant, 2);
        $closed = !empty($r['closed']) && abs($sum - $g) < 0.005;

        $warnings = [];
        $seen = [];
        $rawWarnings = (array)($r['warnings'] ?? []);
        if (!$v2Enabled) {
            $rawWarnings[] = ['type' => 'v2_switch_off', 'message' => '当前分润 V2 引擎未启用：本次为规则集/引擎试算预演，不代表现行结算口径'];
        }
        $hasClamp = false; $hasOverflow = false; $hasFloor = false;
        foreach ($rawWarnings as $w) {
            $code = (string)($w['type'] ?? ($w['code'] ?? 'warning'));
            $msg = AdminExtRules::s($w['message'] ?? '', 160);
            if ($msg === '') continue;
            if (isset($seen[$code . '|' . $msg])) continue;
            $seen[$code . '|' . $msg] = true;
            if ($code === 'segment_clamped') $hasClamp = true;
            if ($code === 'segment_overflow') $hasOverflow = true;
            if ($code === 'merchant_floor_guard') $hasFloor = true;
            $level = 'warn';
            if (in_array($code, ['v2_switch_off', 'no_rule_set'], true) || strpos($code, 'sim_') === 0) $level = 'info';
            if (in_array($code, ['negative_profit', 'cost_missing', 'snapshot_not_closed'], true)) $level = 'error';
            $warnings[] = ['code' => $code, 'level' => $level, 'message' => $msg];
            if (count($warnings) >= 12) break;
        }

        $engineMode = 'off';
        try {
            $m = Db::name('meishida_commission_config')->where('config_key', 'profit.engine_mode')->value('value');
            $engineMode = ($m === null || $m === '') ? 'off' : (string)$m;
        } catch (\Throwable $e) {
        }
        $ruleSet = (array)($r['rule_set'] ?? []);
        $orders = max(0, (int)($facts['monthly_orders'] ?? 0));
        $monthly = [
            'orders' => $orders,
            'platform' => $orders > 0 ? round($platform * $orders, 2) : null,
            'channel' => $orders > 0 ? round($channel * $orders, 2) : null,
            'staff' => $orders > 0 ? round($staff * $orders, 2) : null,
            'merchant_retain' => $orders > 0 ? round($merchant * $orders, 2) : null,
        ];

        $segChecks = [];
        $segChecks[] = AdminExtRules::check('closed', '合计闭合', $closed ? 'pass' : 'fail',
            '平台 ¥' . AdminExtRules::moneyFmt($platform) . ' + 渠道 ¥' . AdminExtRules::moneyFmt($channel) . ' + 商户业务员 ¥' . AdminExtRules::moneyFmt($staff)
            . ' + 商户留存 ¥' . AdminExtRules::moneyFmt($merchant) . ' = ¥' . AdminExtRules::moneyFmt($sum) . '；毛利池 G=¥' . AdminExtRules::moneyFmt($g)
            . ($closed ? ' → 闭合' : ' → 未闭合（异常，禁止采用）'));
        $pRatio = round((float)($ratios['platform'] ?? 0), 2);
        $cRatio = round((float)($ratios['channel'] ?? 0), 2);
        $segChecks[] = AdminExtRules::check('segment_range', '平台/渠道段区间', ($hasClamp || $hasOverflow) ? 'warn' : 'pass',
            '平台段 ' . self::fmtNum($pRatio) . '%（区间 10–20%）、渠道段 ' . self::fmtNum($cRatio) . '%（区间 10–60%）'
            . (($hasClamp || $hasOverflow) ? ' → 已触发钳制/压缩告警，请核对覆盖值或规则集' : ' → 在区间内'));
        $segChecks[] = AdminExtRules::check('merchant_floor', '商户保底', ($hasFloor || $hasOverflow) ? 'warn' : 'pass',
            '平台段+渠道段=' . self::fmtNum($pRatio + $cRatio) . '%（≤90%，商户保底 10%）' . (($hasFloor || $hasOverflow) ? ' → 已触发保底/压缩告警' : ' → 未触发'));
        $staffOk = true;
        $staffMsg = '未指定业务员：商户业务员提成 ¥0';
        if ($staffRatio > 0 || $staff > 0) {
            $maxRate = 0.0;
            try {
                $lim = app()->make(\app\common\repositories\meishida\StaffCommissionRepository::class)->rateLimit((int)($facts['mer_id'] ?? 0));
                $maxRate = (float)($lim['max_rate'] ?? 0);
            } catch (\Throwable $e) {
            }
            $staffOk = $staffRatio <= $maxRate + 0.0001 || $maxRate <= 0;
            $staffMsg = '业务员比例 ' . self::fmtNum($staffRatio) . '%（本店可设上限 ' . self::fmtNum($maxRate) . '%）' . ($staffOk ? ' → 符合' : ' → 超出可设上限（保存会被拒绝），引擎按上限计');
        }
        $segChecks[] = AdminExtRules::check('staff_rate', '业务员比例上限', $staffOk ? 'pass' : 'warn', $staffMsg);

        $note = $v2Enabled ? 'V2 引擎已启用，试算与其同源' : 'V2 引擎未启用：本次为规则集/引擎预演，不代表现行结算（现行结算以旧链路为准）';
        return [
            'enabled' => true,
            'v2_enabled' => $v2Enabled,
            'engine_mode' => $engineMode,
            'rule_set' => [
                'set_name' => AdminExtRules::s($ruleSet['set_name'] ?? '内置兜底（平台 20 / 渠道 0）', 64),
                'version' => (int)($ruleSet['version'] ?? 0),
                'source' => (string)($ruleSet['source'] ?? 'builtin'),
                'scope_type' => (string)($ruleSet['scope_type'] ?? ''),
                'scope_label' => ($ruleSet['scope_type'] ?? '') === 'merchant' ? '商户套用' : '平台默认/内置',
            ],
            'base' => [
                'order_amount' => round((float)($r['settle_amount'] ?? $facts['order_amount'] ?? 0), 2),
                'cost_amount' => round((float)($r['cost_amount'] ?? $facts['cost_amount'] ?? 0), 2),
                'cost_module_amount' => round((float)($r['cost_module_amount'] ?? $facts['cost_module_amount'] ?? 0), 2),
                'order_cost_amount' => round((float)($r['order_cost_amount'] ?? $facts['order_cost_amount'] ?? 0), 2),
                'gross_profit' => $g,
            ],
            'segments' => [
                'platform_ratio' => $pRatio,
                'channel_ratio' => $cRatio,
                'merchant_gross' => round((float)($segment['merchant_gross'] ?? 0), 2),
                'channel_budget' => round((float)($segment['channel_budget'] ?? 0), 2),
                'channel_actual' => round((float)($segment['channel_actual'] ?? 0), 2),
                'leftover' => round((float)($segment['leftover'] ?? 0), 2),
            ],
            'items' => array_slice($items, 0, 20),
            'totals' => [
                'platform' => $platform, 'channel' => $channel, 'staff' => $staff,
                'merchant_retain' => $merchant, 'sum' => $sum, 'gross_profit' => $g, 'closed' => $closed,
            ],
            'monthly' => $monthly,
            'checks' => $segChecks,
            'warnings' => $warnings,
            'overrides' => [
                'draft_rule_set' => $draftOverrides,
                'requested' => [
                    'segment' => $segmentOverrides,
                    'channel_role_count' => count($channelOverrides),
                    'staff_ratio' => $facts['staff_ratio_override'],
                    'has_subjects' => !empty($facts['subjects']),
                ],
                'effective' => ['platform_ratio' => $pRatio, 'channel_ratio' => $cRatio, 'staff_ratio' => round($staffRatio, 2)],
            ],
            'note' => $note,
            'disclaimer' => '试算仅参考、不构成结算依据；实际以分润引擎/订单快照为准。',
        ];
    }

    // ================================================================ 风险/降级

    private static function profitRisks(array $checks, ?array $sim): array
    {
        $risks = AdminExtRules::risksFromChecks($checks, ['total_hard' => 'high', 'segment_platform' => 'high', 'segment_channel' => 'high', 'merchant_floor' => 'high']);
        if ($sim !== null) {
            foreach ((array)($sim['checks'] ?? []) as $c) {
                if (($c['status'] ?? '') === 'fail') $risks[] = AdminExtRules::risk((string)$c['label'], (string)$c['message'], 'high');
            }
            foreach ((array)($sim['warnings'] ?? []) as $w) {
                if (($w['level'] ?? '') === 'error') $risks[] = AdminExtRules::risk('试算告警', (string)$w['message'], 'high');
                elseif (($w['level'] ?? '') === 'warn') $risks[] = AdminExtRules::risk('试算提醒', (string)$w['message'], 'medium');
            }
            if (empty($sim['totals']['closed'])) $risks[] = AdminExtRules::risk('试算未闭合', '角色分配合计与毛利池不一致，禁止采用，请核对规则集/成本参数', 'high');
        }
        return self::dedupeRisks($risks);
    }

    private static function dedupeRisks(array $risks): array
    {
        $out = [];
        $seen = [];
        foreach ($risks as $r) {
            $k = (string)($r['title'] ?? '') . '|' . (string)($r['detail'] ?? '');
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            $out[] = $r;
            if (count($out) >= 8) break;
        }
        return $out;
    }

    /** 规则/规则集 降级数据 */
    public static function fallback(array $facts, string $mode = 'check'): array
    {
        $checks = AdminExtRules::sortedChecks((array)($facts['checks'] ?? []));
        $items = [];
        foreach ($checks as $c) {
            if (count($items) >= 7) break;
            $st = (string)($c['status'] ?? 'info');
            if ($st === 'pass') continue;
            $items[] = [
                'title' => AdminExtRules::s($c['label'] ?? '检查项', 24),
                'detail' => AdminExtRules::s($c['message'] ?? '', 120),
                'suggestion' => $st === 'fail' ? '请先按提示修正后再保存/发布；本助手不会自动修改' : ($st === 'warn' ? '请人工确认该项' : '供参考'),
                'confidence' => $st === 'fail' ? 0.9 : ($st === 'warn' ? 0.7 : 0.6),
            ];
        }
        if (!$items) {
            $items[] = [
                'title' => '确定性校验通过',
                'detail' => (string)($facts['recommendation']['reason'] ?? '未发现硬性校验问题'),
                'suggestion' => (string)($facts['recommendation']['label'] ?? '请人工确认后保存'),
                'confidence' => 0.65,
            ];
        }
        if (!empty($facts['sim']) && is_array($facts['sim'])) {
            $sim = $facts['sim'];
            $tot = (array)($sim['totals'] ?? []);
            $items[] = [
                'title' => '引擎试算结果',
                'detail' => AdminExtRules::s('毛利池 ¥' . AdminExtRules::moneyFmt($tot['gross_profit'] ?? 0) . '：平台 ¥' . AdminExtRules::moneyFmt($tot['platform'] ?? 0)
                    . '、渠道 ¥' . AdminExtRules::moneyFmt($tot['channel'] ?? 0) . '、业务员 ¥' . AdminExtRules::moneyFmt($tot['staff'] ?? 0)
                    . '、商户留存 ¥' . AdminExtRules::moneyFmt($tot['merchant_retain'] ?? 0) . '；合计' . (!empty($tot['closed']) ? '闭合' : '未闭合') . '（试算仅参考）', 120),
                'suggestion' => '金额由分润引擎计算，AI 只解释；实际以引擎/订单快照为准',
                'confidence' => 0.85,
            ];
        }
        return ['summary' => self::summary($facts), 'items' => $items, 'risks' => (array)($facts['risks'] ?? []), 'draft' => null];
    }

    public static function summary(array $facts): string
    {
        $topic = (string)($facts['topic'] ?? '分润规则校验');
        $checks = (array)($facts['checks'] ?? []);
        $fails = 0; $warns = 0;
        foreach ($checks as $c) {
            if (($c['status'] ?? '') === 'fail') $fails++;
            if (($c['status'] ?? '') === 'warn') $warns++;
        }
        $target = (array)($facts['target'] ?? []);
        $parts = [$topic];
        if (($facts['domain'] ?? '') === 'rule_set') {
            $parts[] = '平台段 ' . self::fmtNum($target['platform_sum'] ?? 0) . '%、渠道段 ' . self::fmtNum($target['channel_sum'] ?? 0)
                . '%、商户段 ' . self::fmtNum($target['merchant_remain'] ?? 0) . '%';
        } else {
            $parts[] = '角色合计 ' . (int)($target['total'] ?? 0) . '%、商户留存 ' . (int)($target['merchant_rest'] ?? 0) . '%';
        }
        $parts[] = $fails > 0 ? ('未通过 ' . $fails . ' 项硬性校验' . ($warns > 0 ? ('、' . $warns . ' 项提醒') : '')) : ($warns > 0 ? ('硬性校验通过、' . $warns . ' 项提醒') : '确定性校验通过');
        $sim = $facts['sim'] ?? null;
        if (is_array($sim)) {
            $tot = (array)($sim['totals'] ?? []);
            $parts[] = '试算毛利池 ¥' . AdminExtRules::moneyFmt($tot['gross_profit'] ?? 0) . '、合计' . (!empty($tot['closed']) ? '闭合' : '未闭合');
        }
        return AdminExtRules::s(implode('；', $parts) . '（AI 仅解释，不自动改规则/不生成生效版本）', 160);
    }

    private static function fmtNum($v): string
    {
        $f = round((float)$v, 2);
        if (abs($f - round($f)) < 0.000001) return (string)(int)round($f);
        return rtrim(rtrim(number_format($f, 2, '.', ''), '0'), '.');
    }
}
