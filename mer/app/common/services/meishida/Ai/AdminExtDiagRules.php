<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台 AI 扩展助手（Wave 2）· 支付/对账/分润异常只读诊断
// |
// | 只读聚合：支付告警（eb_meishida_pay_alert/log）、对账批次/差异（pay_recon_*）、分润告警/健康
// |           （ProfitReconRepository::health，读取 eb_meishida_profit_alert + runtime last-recon.json）；
// | 不自动补单/退款/改账/重跑对账；所有建议动作均需人工确认并在对应页面/CLI 执行。
// | 诊断知识：告警类型/原因码/对账差异类型/分润对账检查项 → 可能原因 + 排查步骤（确定性字典）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

use app\common\repositories\meishida\MeishidaPayAlertRepository;
use app\common\repositories\meishida\MeishidaPayReconRepository;
use app\common\repositories\meishida\ProfitReconRepository;

class AdminExtDiagRules
{
    const PAY_STATUS_TEXT = [0 => '待处理', 1 => '待人工补单', 2 => '已恢复', 3 => '已忽略'];
    const DIFF_STATUS_TEXT = [0 => '待处理', 1 => '已处理', 2 => '已说明（非资金差异）'];

    /** 支付告警类型 → 可能原因/排查步骤（只读诊断知识库） */
    const PAY_GUIDE = [
        'notify_verify_fail' => [
            'title' => '回调验签/解密失败',
            'level' => 'high',
            'causes' => ['微信支付回调 Token / EncodingAESKey 与系统配置不一致', '商户号/AppID 与回调配置不匹配，或密钥轮换后未同步', '回调地址经代理/网关后请求体被改写或重复编码'],
            'steps' => ['核对微信商户平台与系统内的回调 Token、EncodingAESKey、商户号、AppID 是否一致', '在告警详情核对 reason/errmsg，区分签名失败、解密失败、AppID 尾部不一致', '若为配置问题：修正配置后对未入账订单人工「重查补单」，并观察后续回调', '补单/改单必须人工确认；本助手不自动补单'],
        ],
        'notify_handle_fail' => [
            'title' => '回调处理异常',
            'level' => 'high',
            'causes' => ['回调已验签但业务处理抛异常（本地订单不存在、状态机异常、依赖表缺失）', '数据库/队列/通知等依赖短暂不可用', '业务单号与本地订单不匹配（attach 推断失败）'],
            'steps' => ['查看告警详情错误明细与系统错误日志，确认异常发生在哪一步', '核对 out_trade_no 对应本地订单是否存在、是否已支付/已取消', '若本地未入账：确认微信侧已支付后，人工「重查补单」并核对订单/通知/分润链路', '记录需研发修复的异常类别，避免重复发生'],
        ],
        'notify_apply_fail' => [
            'title' => '回调成功但本地未落账',
            'level' => 'high',
            'causes' => ['本地订单状态未更新（幂等判断/条件更新未命中）', '订单状态与微信侧不一致（已取消/重复支付/测试单）', '回调重放/并发导致更新冲突'],
            'steps' => ['核对本地订单当前支付状态与微信侧状态（告警详情有本地快照校验）', '若微信已支付且本地未支付：人工重查补单/回放，并核对是否触发分润/通知', '检查是否存在同一单号多次支付或取消后支付，按资金安全流程处理', '不自动修改订单状态；补单/退款均需人工确认'],
        ],
        'autocancel_query_fail' => [
            'title' => '超时取消前微信查单失败',
            'level' => 'medium',
            'causes' => ['微信查单接口报错（appid/mchid 配置、网络、证书或参数映射问题）', '查单参数与下单参数不一致', '微信侧接口限流/临时不可用'],
            'steps' => ['核对 errmsg 指向的接口字段（如 appid 必填/证书配置）', '确认商户号/AppID 与支付下单配置一致', '人工对相关订单重新查单，确认是否实际已支付后再决定取消/补单', '持续失败时升级支付配置排障'],
        ],
        'autocancel_replay_fail' => [
            'title' => '微信已支付但补单失败',
            'level' => 'high',
            'causes' => ['超时取消流程发现微信已支付，但本地补单回放未成功', '订单状态已被取消/删除，无法回放为已支付', '回调事件处理异常或幂等键冲突'],
            'steps' => ['核对该单微信侧支付状态与本地订单状态（是否已取消）', '按支付补单流程人工重查补单；若订单已取消，评估退款或恢复订单', '检查分润/库存/通知是否随补单正确触发', '涉及资金/订单状态变更需人工确认与留痕'],
        ],
        'autocancel_paid_cancelled' => [
            'title' => '微信已支付但本地已取消',
            'level' => 'high',
            'causes' => ['用户支付与超时取消并发，取消先落库、支付后到', '本地订单已取消但微信扣款成功'],
            'steps' => ['核对该单本地状态与微信支付状态，确认资金已扣', '按资金安全流程处理：发起退款或恢复订单（人工确认）', '检查是否已自动触发退款/告警闭环', '记录并发竞态原因，评估是否需要延迟取消'],
        ],
        'autocancel_cancel_race' => [
            'title' => '取消后检测到支付（并发竞态）',
            'level' => 'medium',
            'causes' => ['支付回调与超时取消同时发生', '取消流程与支付回放未完全串行化'],
            'steps' => ['核对订单最终状态与微信支付状态是否一致', '确认是否已补单/退款闭环', '观察同类告警是否集中出现，必要时调整取消时序/加锁'],
        ],
        'notify_refund_fail' => [
            'title' => '退款通知处理失败',
            'level' => 'high',
            'causes' => ['退款回调验签/解密失败', '退款单不存在或金额与本地不一致', '退款通知处理异常'],
            'steps' => ['核对退款回调配置（Token/密钥/证书）与商户号/AppID', '核对本地退款单状态与退款金额是否与微信一致', '对退款单人工查单/重试，确认退款终态与售后单联动', '不自动改退款状态；涉及资金需人工确认'],
        ],
        'notify_refund_apply_fail' => [
            'title' => '退款通知成功但本地未落账',
            'level' => 'high',
            'causes' => ['本地退款单状态未更新', '退款单号/金额匹配异常', '联动售后单/分润冲销失败'],
            'steps' => ['核对退款单与售后单当前状态', '按退款流程人工重查/回写终态，并核对分润冲销与通知', '确认是否重复退款/重复冲销', '不自动改账；人工确认后处理'],
        ],
        'recon_diff' => [
            'title' => '对账差异（资金级）',
            'level' => 'high',
            'causes' => ['微信账与本地账不一致（漏单/回调丢失/假支付/金额不一致）', '对账批次使用了兜底对账（无法枚举漏单）', '退款/手续费/时间差异未正确归类'],
            'steps' => ['到「支付对账」页按账单日/差异类型筛选并核对差异明细', '资金差异：逐笔核对微信账单与本地订单/退款单，确认后按流程人工补单或标记已处理', '非资金差异（如支付时间差）可核对后标记「已说明」', '涉及补单/退款/改账必须人工确认，本助手不自动执行'],
        ],
    ];

    /** 支付告警 reason 码 → 可能原因（补充说明） */
    const PAY_REASON_HINT = [
        'msg_signature_fail' => '消息签名校验失败：优先核对回调 Token 与签名算法/参数拼接',
        'signature_fail' => '签名校验失败：优先核对回调 Token/密钥与微信商户平台配置',
        'aes_decrypt_fail' => 'AES 解密失败：优先核对 EncodingAESKey 是否一致、是否为密文模式',
        'appid_tail_mismatch' => '明文尾部 appid 不一致：核对回调配置的 AppID 与小程序/公众号 AppID',
        'json_invalid' => '推送体非合法 JSON/XML：核对回调地址是否被网关改写或收到非微信请求',
        'token_missing' => '消息推送 Token 未配置：先在支付/消息配置中补充回调 Token',
        'mchid_mismatch' => '商户号不匹配（防串号）：核对回调商户号与系统配置',
        'appid_mismatch' => '小程序 AppID 不匹配：核对支付配置中的 AppID',
        'order_sn_missing' => 'out_trade_no 为空：核对微信侧下单参数/回调内容',
        'attach_invalid' => 'attach 非法且无法推断：核对下单 attach 与业务单号规则',
        'handler_exception' => '监听到异常：查看系统错误日志定位具体异常',
        'apply_fail' => '本地状态未置已支付：核对订单状态机/条件更新/幂等逻辑',
        'order_missing' => '本地订单不存在：核对业务单号前缀与实际订单表',
        'paid_after_cancel' => '本地订单已取消但微信已支付：按资金安全流程人工处理',
        'b2b_query_error' => 'B2b getorder 查询失败：核对 B2b 商户号/密钥/证书与接口参数',
        'v3_query_error' => 'V3 orderquery 查询失败：核对 AppID/商户号/证书与查单参数',
        'replay_failed' => '补单回放后仍未置已支付：核对订单状态、回放事件与幂等',
        'refund_amount_mismatch' => '退款金额与本地退款单不一致：核对退款申请/核定金额与微信退款结果',
        'refund_notify_verify_fail' => '退款通知验签/解密失败：核对退款回调配置',
        'refund_order_missing' => '本地退款单不存在：核对退款单号与退款单表',
        'missing_local' => '微信有本地无（漏单）：核对是否漏单/未落库，确认后人工补单或退款',
        'notify_lost' => '微信已支付但本地未入账（回调丢失）：人工重查补单并核对分润/通知',
        'fake_paid' => '本地已支付但微信无（假支付）：核对订单来源（测试单/重复支付/异常回调），按资金流程人工处理',
        'amount_mismatch' => '金额不一致：核对订单实付、优惠、退款、手续费拆分',
        'time_skew' => '支付时间差异（非资金）：核对时区/回调时间，可人工标记已说明',
        'unknown' => '未知原因：需结合告警日志与本地订单人工排查',
    ];

    /** 对账差异类型 → 可能原因/排查步骤 */
    const DIFF_GUIDE = [
        'missing_local' => ['title' => '微信有、本地无（漏单）', 'level' => 'high', 'causes' => ['用户已支付但本地未建单/未落库（回调丢失或下单异常）', '业务单号前缀/订单表不匹配'], 'steps' => ['按单号核对微信账单与本地订单/退款单', '确认微信已收款且本地无单：按流程人工补单或发起退款（人工确认）', '核对是否影响库存/分润/通知']],
        'notify_lost' => ['title' => '微信已支付但本地未入账（回调丢失）', 'level' => 'high', 'causes' => ['支付回调未送达/验签失败/处理异常导致本地未置已支付'], 'steps' => ['确认微信侧已支付、本地订单仍待支付', '在支付监控告警中人工「重查补单」，确认订单、分润、通知链路正确', '排查回调失败原因（验签/配置/处理异常）防止复发']],
        'fake_paid' => ['title' => '本地已支付但微信无（假支付）', 'level' => 'high', 'causes' => ['测试单/模拟回调/异常数据', '本地支付状态被错误置为已支付', '跨商户/跨环境串单'], 'steps' => ['核对订单来源、支付流水号、支付时间与回调日志', '确认是否测试数据或异常回调；真实资金缺失需按流程人工处理', '必要时修正订单支付状态（人工确认并留痕）']],
        'amount_mismatch' => ['title' => '金额不一致', 'level' => 'high', 'causes' => ['订单实付与微信实收金额不一致（优惠/运费/改价/部分退款）', '退款金额/手续费拆分口径差异'], 'steps' => ['核对订单明细、优惠、运费、退款与手续费拆分', '确认差异是否为口径问题；真实资金差异需人工核对账单并处理', '不自动改账']],
        'time_skew' => ['title' => '支付时间差异（非资金）', 'level' => 'low', 'causes' => ['时区/回调时间与微信账单时间存在偏差', '跨天支付导致账单日归属差异'], 'steps' => ['核对订单支付时间与微信支付时间偏差是否可解释', '确认为非资金差异后可人工标记「已说明」']],
    ];

    /** 分润告警类型/检查项 → 可能原因/排查步骤 */
    const PROFIT_GUIDE = [
        'negative_profit' => ['title' => '订单负利润', 'level' => 'medium', 'causes' => ['结算价低于成本+成本模块+订单级成本', '促销/改价/优惠导致毛利为负', '成本录入错误'], 'steps' => ['核对订单结算价、SKU 成本、成本模块与订单级成本', '确认是否促销/活动导致；负毛利订单角色分润记 0，由商户承担', '成本录入错误请按流程修正成本模板/商品成本（人工确认）']],
        'recon_diff' => ['title' => '分润对账硬差异', 'level' => 'high', 'causes' => ['快照缺失（已支付未算分润）', '灰度范围外出现 v2 快照', '实付-结算-毛利池交叉不一致', '落库段比例/保底越界', '重复冲正'], 'steps' => ['查看分润对账报告（last-recon）与告警明细，定位订单与检查项', '按检查项核对快照、规则集、灰度白名单与开关', '涉及补算/改账/重复冲正需按运维流程人工处理，本助手不自动执行']],
        'recon_warn' => ['title' => '分润对账告警项', 'level' => 'medium', 'causes' => ['规则比例被钳制/缩放', '主体封顶/分组上限生效', '入账一致性异常', '成本明细漂移', '快照对应订单缺失'], 'steps' => ['核对对应订单快照/规则集/成本明细', '确认告警是否为预期口径（如封顶/钳制），必要时调整规则或数据', '持续出现需复核规则集与入账链路']],
        'snapshot_missing' => ['title' => '已支付但无分润快照', 'level' => 'high', 'causes' => ['支付回调未触发分润计算/计算失败', '分润 V2 开关或灰度范围未覆盖该商户/时间', '任务/队列异常'], 'steps' => ['核对分润 V2 开关、灰度白名单/生效起点是否覆盖该商户', '检查支付回调/分润计算日志', '如需补算快照，按运维流程人工处理（本助手不自动补算）']],
        'gray_scope_violation' => ['title' => '灰度范围越界', 'level' => 'high', 'causes' => ['灰度白名单外商户出现 v2 快照', '灰度白名单/生效起点配置与预期不一致'], 'steps' => ['核对分润灰度白名单与生效起点配置', '确认越界订单是否应纳入 v2；如配置错误按流程修正（人工确认）']],
        'guard_bounds' => ['title' => '落库比例/保底越界', 'level' => 'high', 'causes' => ['规则集段比例/渠道角色比例越界或合计超预算', '业务员比例超出上限', '规则被修改后未重新校验'], 'steps' => ['到分润规则集核对段比例（平台 10–20%/渠道 10–60%/商户保底 10%）与渠道角色规则', '核对业务员提成比例上限', '修正规则需按流程保存/审核/发布，本助手不自动改规则']],
        'guard_clamped' => ['title' => '规则比例被钳制/缩放', 'level' => 'medium', 'causes' => ['渠道角色比例合计超过渠道段预算', '段比例超出区间触发钳制'], 'steps' => ['核对渠道规则合计是否超过渠道段预算', '确认钳制是否符合预期；如不符合请调整规则并重新发布']],
        'subject_capped' => ['title' => '主体封顶/分组上限生效', 'level' => 'medium', 'causes' => ['部分角色/主体达到封顶或组合上限（如团长组合计≤15%）'], 'steps' => ['核对对应角色/主体的封顶与组合上限配置', '确认封顶是否为预期；如不符合请调整规则或主体']],
        'income_unposted_or_mismatch' => ['title' => '角色收益入账不一致', 'level' => 'medium', 'causes' => ['分润快照已生成但角色收益未入账/金额不一致', '入账链路异常或重复入账'], 'steps' => ['核对角色收益流水与快照明细', '确认是否需要人工补入账（按流程执行并留痕），本助手不自动入账']],
        'cost_detail_drift' => ['title' => '成本明细与订单级成本不一致', 'level' => 'medium', 'causes' => ['成本明细汇总与快照订单级成本不一致', '成本模板/商品成本事后变更影响'], 'steps' => ['核对订单成本明细（SKU 成本/成本模块/订单级成本）与快照记录', '确认是否成本录入或口径问题']],
        'order_missing' => ['title' => '快照对应订单缺失', 'level' => 'medium', 'causes' => ['快照指向的订单行不存在/被删除'], 'steps' => ['核对订单是否被物理删除/迁移', '确认快照数据来源与订单表一致性']],
        'duplicate_reversal' => ['title' => '重复冲正', 'level' => 'high', 'causes' => ['同一订单被多次冲正/退款冲销重复执行'], 'steps' => ['核对冲正记录与退款单/售后单的对应关系', '确认是否重复冲正；如已重复需按资金流程人工处理']],
        'order_pool_mismatch' => ['title' => '实付-结算-毛利池交叉不一致', 'level' => 'high', 'causes' => ['实付金额、结算金额与毛利池计算口径不一致', '订单级成本/运费/优惠处理异常'], 'steps' => ['核对订单实付、结算价、成本与毛利池计算', '确认口径或数据异常后按流程人工处理']],
    ];

    // ================================================================ 入口

    public static function diagFacts(string $domain, array $context): array
    {
        if (!in_array($domain, ['pay', 'recon', 'profit'], true)) {
            throw new AiExtException('domain 不合法（需为 pay/recon/profit）', 400, 'bad_input');
        }
        $ctx = self::normalizeContext($context);
        try {
            if ($domain === 'pay') return self::payFacts($ctx);
            if ($domain === 'recon') return self::reconFacts($ctx);
            return self::profitFacts($ctx);
        } catch (AiExtException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new AiExtException('诊断数据读取异常，请稍后重试或人工排查', 500, 'data_error');
        }
    }

    private static function normalizeContext(array $c): array
    {
        $out = [];
        $out['alert_id'] = max(0, (int)($c['alert_id'] ?? 0));
        $out['batch_id'] = max(0, (int)($c['batch_id'] ?? 0));
        $out['status'] = (isset($c['status']) && $c['status'] !== '' && is_numeric($c['status'])) ? (int)$c['status'] : null;
        $out['limit'] = min(20, max(1, (int)($c['limit'] ?? 10)));
        foreach (['bill_date', 'start_date', 'end_date'] as $k) {
            $v = trim((string)($c[$k] ?? ''));
            if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                throw new AiExtException('日期参数格式不正确（需 YYYY-MM-DD）', 400, 'bad_input');
            }
            $out[$k] = $v;
        }
        $out['alert_type'] = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($c['alert_type'] ?? '')));
        $out['diff_type'] = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($c['diff_type'] ?? '')));
        $kw = trim((string)($c['keyword'] ?? ''));
        if ($kw !== '' && (strlen($kw) > 64 || !preg_match('/^[A-Za-z0-9_\-]+$/', $kw))) {
            throw new AiExtException('keyword 仅支持单号/编号字符（字母数字与下划线/短横线，≤64）', 400, 'bad_input');
        }
        $out['keyword'] = $kw;
        return $out;
    }

    // ================================================================ 支付

    private static function payFacts(array $ctx): array
    {
        $repo = app()->make(MeishidaPayAlertRepository::class);
        $findings = [];
        $steps = [];
        $subject = [];
        if ($ctx['alert_id'] > 0) {
            try {
                $detail = $repo->alertDetail($ctx['alert_id']);
            } catch (\Throwable $e) {
                throw new AiExtException('支付告警不存在或告警表未就绪', 404, 'not_found');
            }
            $alert = (array)($detail['alert'] ?? []);
            $logs = (array)($detail['logs'] ?? []);
            $sn = (string)($alert['out_trade_no'] ?? '');
            $local = ['found' => false, 'biz' => 'unknown', 'paid' => false, 'cancelled' => false];
            if ($sn !== '') {
                try {
                    $l = app()->make(\app\common\services\pay\MeishidaPayRecoveryService::class)->verifyLocalPaid($sn);
                    if (is_array($l)) $local = ['found' => !empty($l['found']), 'biz' => (string)($l['biz'] ?? 'unknown'), 'paid' => !empty($l['paid']), 'cancelled' => !empty($l['cancelled'])];
                } catch (\Throwable $e) {
                }
            }
            $type = (string)($alert['alert_type'] ?? '');
            $reason = (string)($alert['reason'] ?? '');
            $status = (int)($alert['status'] ?? 0);
            $subject = [
                'mode' => '单条告警',
                'out_trade_no_masked' => AdminExtRules::maskSn($sn),
                'biz_type_text' => ($alert['biz_type'] ?? '') === 'order' ? '商城订单' : (($alert['biz_type'] ?? '') === 'groupbuy' ? '社区团购' : '未知业务'),
                'alert_type_text' => (string)($alert['alert_type_text'] ?? $type),
                'reason_text' => (string)($alert['reason_text'] ?? $reason),
                'status_text' => self::PAY_STATUS_TEXT[$status] ?? '未知',
                'fail_count' => (int)($alert['fail_count'] ?? 0),
                'consec_fail' => (int)($alert['consec_fail'] ?? 0),
                'last_fail_time' => (string)($alert['last_fail_time'] ?? ''),
                'last_success_time' => (string)($alert['last_success_time'] ?? ''),
                'errmsg' => AdminExtRules::safeText($alert['errmsg'] ?? '', 160),
                'last_pay_status' => AdminExtRules::s($alert['last_pay_status'] ?? '', 32),
                'remark' => AdminExtRules::safeText($alert['remark'] ?? '', 120),
                'log_count' => count($logs),
                'local' => [
                    'found' => $local['found'],
                    'biz_text' => $local['biz'] === 'order' ? '商城订单' : ($local['biz'] === 'groupbuy' ? '社区团购' : '未匹配'),
                    'paid' => $local['paid'],
                    'cancelled' => $local['cancelled'],
                ],
            ];
            $guide = self::PAY_GUIDE[$type] ?? null;
            if ($type === 'recon_diff' && isset(self::DIFF_GUIDE[$reason])) {
                $g = self::DIFF_GUIDE[$reason];
                $findings[] = self::finding('alert_type', (string)$g['title'], '告警类型：' . $subject['alert_type_text'] . '；差异类型：' . ($subject['reason_text'] ?? $reason), (string)$g['level'], $g['causes'], $g['steps']);
                $steps = array_merge($steps, $g['steps']);
            } elseif ($guide) {
                $findings[] = self::finding('alert_type', (string)$guide['title'], '告警类型：' . $subject['alert_type_text'], (string)$guide['level'], $guide['causes'], $guide['steps']);
                $steps = array_merge($steps, $guide['steps']);
            } else {
                $findings[] = self::finding('alert_type', '未知告警类型', '告警类型「' . AdminExtRules::s($type, 40) . '」暂无内置诊断字典，请结合告警日志与本地订单人工排查', 'medium', [], ['查看告警详情失败明细与系统日志', '核对本地订单状态与微信侧状态']);
                $steps = array_merge($steps, ['查看告警详情失败明细与系统日志', '核对本地订单状态与微信侧状态']);
            }
            if ($reason !== '' && isset(self::PAY_REASON_HINT[$reason])) {
                $findings[] = self::finding('reason_hint', '失败原因提示', self::PAY_REASON_HINT[$reason], 'info', [], []);
            }
            if ($status === 0 || $status === 1) {
                $lvl = $status === 1 ? 'high' : 'medium';
                $findings[] = self::finding('status', $status === 1 ? '告警待人工补单' : '告警待处理', '当前状态：' . (self::PAY_STATUS_TEXT[$status] ?? '未知') . '；连续失败 ' . (int)($alert['consec_fail'] ?? 0) . ' 次 / 累计 ' . (int)($alert['fail_count'] ?? 0) . ' 次', $lvl, [], []);
            } elseif ($status === 3) {
                $findings[] = self::finding('status', '告警已忽略', '该告警已被人工忽略；如仍存在资金/订单异常，请重新排查', 'info', [], []);
            } else {
                $findings[] = self::finding('status', '告警已恢复', '该告警已恢复闭环；如订单/退款状态异常请另行核对', 'info', [], []);
            }
            if ($local['found']) {
                if (($type === 'notify_apply_fail' || $type === 'notify_handle_fail' || $type === 'recon_diff' || $type === 'autocancel_replay_fail') && $local['paid']) {
                    $findings[] = self::finding('local_state', '本地订单已支付', '本地订单当前为已支付：告警可能为回调异常/对账差异残留；请核对微信侧与业务单状态后人工处理（如标记已恢复/已处理）', 'info', [], []);
                }
                if ($local['cancelled'] && !$local['paid']) {
                    $findings[] = self::finding('local_state', '本地订单已取消', '本地订单当前已取消且未支付：若微信侧已扣款，请按「微信已支付但本地已取消」流程人工处理（退款或恢复订单）；若微信侧未支付则按取消处理', 'high', [], ['核对微信侧支付状态与本地取消原因', '确认资金已扣则按流程人工退款/恢复订单并留痕']);
                }
                if ($local['paid'] && $type === 'autocancel_paid_cancelled') {
                    $findings[] = self::finding('local_state', '已支付但曾取消', '本地订单已支付（可能已恢复或补单）：请核对取消/恢复时序与是否重复扣款', 'medium', [], []);
                }
            } else {
                $findings[] = self::finding('local_state', '本地未匹配到订单', '未能按单号匹配到本地订单（可能前缀非本系统/订单表不同/测试单）：请核对单号与业务来源', 'medium', [], ['核对 out_trade_no 前缀与业务类型（商城/团购）', '确认是否为测试/跨环境订单']);
            }
            $steps[] = '如需补单：在支付监控告警详情由人工点击「重查补单」并确认结果；本助手不自动补单';
            $steps[] = '如需改状态/退款：按资金安全流程人工确认并留痕；本助手不自动退款/改账';
            $page = 'pay-monitor';
            $topic = '支付告警诊断';
        } else {
            $overview = $repo->overview();
            $list = $repo->alertList([
                'status' => $ctx['status'] === null ? '' : $ctx['status'],
                'alert_type' => $ctx['alert_type'],
                'keyword' => $ctx['keyword'],
                'start_date' => $ctx['start_date'],
                'end_date' => $ctx['end_date'],
            ], 1, $ctx['limit']);
            $stats = (array)($overview['stats'] ?? []);
            $breakdown = (array)($overview['fail_breakdown'] ?? []);
            $alerts = (array)($list['list'] ?? []);
            $summary = (array)($list['summary'] ?? []);
            $recon = (array)($overview['recon'] ?? []);
            $subject = [
                'mode' => '看板概览',
                'alert_ready' => !empty($overview['alert_ready']),
                'stats' => [
                    'order_paid_count' => (int)($stats['order_paid_count'] ?? 0),
                    'order_paid_amount' => (string)($stats['order_paid_amount'] ?? '0.00'),
                    'groupbuy_paid_count' => (int)($stats['groupbuy_paid_count'] ?? 0),
                    'groupbuy_paid_amount' => (string)($stats['groupbuy_paid_amount'] ?? '0.00'),
                    'notify_fail_events' => (int)($stats['notify_fail_events'] ?? 0),
                    'success_rate' => (float)($stats['success_rate'] ?? 100.0),
                    'alert_pending' => (int)($stats['alert_pending'] ?? 0),
                    'alert_manual' => (int)($stats['alert_manual'] ?? 0),
                ],
                'fail_breakdown' => array_map(function ($b) {
                    return [
                        'alert_type_text' => (string)($b['alert_type_text'] ?? ''),
                        'reason_text' => (string)($b['reason_text'] ?? ''),
                        'events' => (int)($b['events'] ?? 0),
                        'retries' => (int)($b['retries'] ?? 0),
                    ];
                }, array_slice($breakdown, 0, 8)),
                'alert_summary' => [
                    'pending' => (int)($summary['pending'] ?? 0), 'manual' => (int)($summary['manual'] ?? 0),
                    'recovered' => (int)($summary['recovered'] ?? 0), 'ignored' => (int)($summary['ignored'] ?? 0),
                ],
                'alerts' => array_map(function ($a) {
                    return [
                        'alert_id' => (int)($a['alert_id'] ?? 0),
                        'out_trade_no_masked' => AdminExtRules::maskSn((string)($a['out_trade_no'] ?? '')),
                        'alert_type_text' => (string)($a['alert_type_text'] ?? ''),
                        'reason_text' => (string)($a['reason_text'] ?? ''),
                        'status_text' => (string)($a['status_text'] ?? ''),
                        'fail_count' => (int)($a['fail_count'] ?? 0),
                        'consec_fail' => (int)($a['consec_fail'] ?? 0),
                        'last_fail_time' => (string)($a['last_fail_time'] ?? ''),
                        'errmsg' => AdminExtRules::safeText($a['errmsg'] ?? '', 100),
                    ];
                }, $alerts),
                'recon' => [
                    'available' => !empty($recon['available']),
                    'diff_count' => $recon['diff_count'] ?? null,
                    'note' => AdminExtRules::s($recon['note'] ?? '', 80),
                ],
            ];
            if (empty($overview['alert_ready'])) {
                $findings[] = self::finding('alert_table', '支付告警表未就绪', '支付告警表未部署/不可用：无法读取告警与回调失败明细；请先确认告警 DDL 已执行并检查数据库连接', 'high', [], ['确认支付告警表结构已部署', '检查数据库连接与表权限']);
            }
            $pending = (int)($summary['pending'] ?? 0);
            $manual = (int)($summary['manual'] ?? 0);
            if ($pending + $manual > 0) {
                $findings[] = self::finding('alerts_actionable', '存在待处理告警', '待处理 ' . $pending . ' 条、待人工补单 ' . $manual . ' 条；建议先处理待人工补单（资金/订单状态风险更高）', $manual > 0 ? 'high' : 'medium', [], ['按告警列表逐条查看详情与失败明细', '资金相关：人工重查补单/核对退款；非资金：核对后可标记恢复/忽略']);
                $steps[] = '按告警列表逐条查看详情与失败明细，优先处理「待人工补单」';
            }
            if ((int)($stats['notify_fail_events'] ?? 0) > 0) {
                $findings[] = self::finding('notify_fail', '今日存在回调失败事件', '今日回调失败 ' . (int)$stats['notify_fail_events'] . ' 次（含重试 ' . (int)($stats['notify_fail_attempts'] ?? 0) . ' 次），支付成功率 ' . AdminExtRules::s((string)($stats['success_rate'] ?? '100'), 8) . '%', ((float)($stats['success_rate'] ?? 100)) < 98 ? 'high' : 'medium', [], ['查看失败原因分类（按 alert_type/reason）定位配置或代码问题', '对未入账订单人工重查补单']);
            }
            foreach (array_slice($breakdown, 0, 4) as $b) {
                $t = (string)($b['alert_type'] ?? '');
                $r = (string)($b['reason'] ?? '');
                $guide = self::PAY_GUIDE[$t] ?? null;
                if ($guide) {
                    $findings[] = self::finding('breakdown_' . $t, '回调失败：' . $guide['title'],
                        '今日 ' . (int)$b['events'] . ' 次（重试 ' . (int)$b['retries'] . ' 次）' . ($r !== '' && isset(self::PAY_REASON_HINT[$r]) ? '；' . self::PAY_REASON_HINT[$r] : ''), 'medium', $guide['causes'], $guide['steps']);
                    $steps = array_merge($steps, $guide['steps']);
                }
            }
            // 告警列表按类型归并（只读展示的告警也给出可能原因/排查步骤）
            $seenTypes = [];
            foreach (array_slice($alerts, 0, 8) as $a) {
                $t = (string)($a['alert_type'] ?? '');
                if ($t === '' || isset($seenTypes[$t])) continue;
                $seenTypes[$t] = true;
                $r = (string)($a['reason'] ?? '');
                $guide = $t === 'recon_diff' && isset(self::DIFF_GUIDE[$r]) ? self::DIFF_GUIDE[$r] : (self::PAY_GUIDE[$t] ?? null);
                if (!$guide) continue;
                $ex = AdminExtRules::s(($a['out_trade_no'] ?? '') !== '' ? ('单号 ' . AdminExtRules::maskSn((string)$a['out_trade_no']) . '，') : '', 40);
                $findings[] = self::finding('alert_type_' . $t, '告警：' . $guide['title'],
                    $ex . '状态：' . (string)($a['status_text'] ?? '') . '；连续失败 ' . (int)($a['consec_fail'] ?? 0) . ' 次'
                    . ($r !== '' && isset(self::PAY_REASON_HINT[$r]) ? '；' . self::PAY_REASON_HINT[$r] : ''),
                    (string)$guide['level'], $guide['causes'], $guide['steps']);
                $steps = array_merge($steps, $guide['steps']);
            }
            if (!empty($recon['available']) && (int)($recon['diff_count'] ?? 0) > 0) {
                $findings[] = self::finding('recon_pending', '存在未处理对账差异', '对账差异未处理 ' . (int)$recon['diff_count'] . ' 条；请到「支付对账」页核对差异明细（资金差异优先）', 'high', [], ['到支付对账页按账单日/差异类型筛选', '资金差异逐笔核对，人工补单/退款/标记处理']);
                $steps[] = '到「支付对账」页核对未处理差异，资金差异优先人工处理';
            }
            if (empty($findings)) {
                $findings[] = self::finding('no_issue', '未发现明显异常', '按当前筛选条件未发现待处理告警/回调失败/未处理差异；可继续观察或调整筛选条件', 'info', [], []);
            }
            $steps[] = '如需补单：在告警详情由人工「重查补单」；本助手不自动补单/退款/改账';
            $page = 'pay-monitor';
            $topic = '支付监控诊断';
        }

        $findings = self::dedupeFindings($findings);
        $steps = self::dedupeSteps($steps);
        if (!$steps) $steps = ['按页面告警/差异列表逐条核对，必要时人工处理并留痕；本助手仅只读诊断，不自动补单/退款/改账'];
        return self::pack('pay', $page, $topic, $subject, $findings, $steps);
    }

    // ================================================================ 对账

    private static function reconFacts(array $ctx): array
    {
        $repo = app()->make(MeishidaPayReconRepository::class);
        $ready = $repo->ready();
        $batches = $repo->batchList([
            'start_date' => $ctx['start_date'], 'end_date' => $ctx['end_date'],
            'status' => $ctx['status'] === null ? '' : $ctx['status'], 'source' => '',
        ], 1, min(10, $ctx['limit']));
        $diffs = $repo->diffList([
            'batch_id' => $ctx['batch_id'], 'bill_date' => $ctx['bill_date'],
            'status' => $ctx['status'] === null ? '' : $ctx['status'],
            'diff_type' => $ctx['diff_type'], 'keyword' => $ctx['keyword'],
        ], 1, $ctx['limit']);
        $findings = [];
        $steps = [];
        $subject = [
            'mode' => '对账差异看板',
            'ready' => $ready,
            'batch_count' => (int)($batches['count'] ?? 0),
            'batches' => array_map(function ($b) {
                return [
                    'batch_id' => (int)($b['batch_id'] ?? 0),
                    'bill_date' => (string)($b['bill_date'] ?? ''),
                    'source' => (string)($b['source'] ?? ''),
                    'status_text' => (string)($b['status_text'] ?? ''),
                    // 注意：键名避免 wx_ 前缀（网关 PII 扫描会把 wx_xxx 当微信号拦截）
                    'wechat_count' => (int)($b['wx_count'] ?? 0), 'local_count' => (int)($b['local_count'] ?? 0),
                    'diff_count' => (int)($b['diff_count'] ?? 0), 'fund_diff_count' => (int)($b['fund_diff_count'] ?? 0),
                    'wechat_amount' => (string)($b['wx_amount'] ?? '0.00'), 'local_amount' => (string)($b['local_amount'] ?? '0.00'),
                    'errcode' => (int)($b['errcode'] ?? 0),
                    'errmsg' => AdminExtRules::safeText($b['errmsg'] ?? '', 120),
                ];
            }, array_slice((array)($batches['list'] ?? []), 0, 10)),
            'diff_count' => (int)($diffs['count'] ?? 0),
            'diff_summary' => (array)($diffs['summary'] ?? []),
            'diffs' => array_map(function ($d) {
                return [
                    'diff_id' => (int)($d['diff_id'] ?? 0),
                    'bill_date' => (string)($d['bill_date'] ?? ''),
                    'diff_type' => (string)($d['diff_type'] ?? ''),
                    'diff_type_text' => (string)(self::DIFF_GUIDE[(string)($d['diff_type'] ?? '')]['title'] ?? ($d['diff_type'] ?? '')),
                    'fund_text' => (string)($d['fund_text'] ?? ''),
                    'status_text' => (string)($d['status_text'] ?? ''),
                    'out_trade_no_masked' => AdminExtRules::maskSn((string)($d['out_trade_no'] ?? '')),
                    'local_amount' => (string)($d['local_amount'] ?? '0.00'),
                    'wechat_amount' => (string)($d['wx_amount'] ?? '0.00'),
                    'time_delta_seconds' => (int)($d['time_delta_seconds'] ?? 0),
                    'local_order_id' => (int)($d['local_order_id'] ?? 0),
                    'remark' => AdminExtRules::safeText($d['remark'] ?? '', 100),
                ];
            }, array_slice((array)($diffs['list'] ?? []), 0, 10)),
        ];
        if (!$ready) {
            $findings[] = self::finding('recon_table', '对账表未就绪', '支付对账表未部署/不可用：无法读取批次与差异；请先确认对账 DDL 已执行（CLI 写入由定时任务负责）', 'high', [], ['确认对账批次/差异表结构已部署', '确认对账 CLI 定时任务是否运行']);
            $steps[] = '确认对账表部署与定时任务运行状态（只读排查）';
        } else {
            if ((int)($batches['count'] ?? 0) === 0) {
                $findings[] = self::finding('no_batch', '暂无对账批次', '当前筛选条件下无对账批次：可能尚未运行对账 CLI，或账单日未到（T+1）', 'info', [], ['确认 msd:pay-recon 定时任务是否运行', '确认账单日（T+1）与筛选日期']);
                $steps[] = '确认对账 CLI 运行记录与账单日（T+1）';
            }
            foreach (array_slice((array)($batches['list'] ?? []), 0, 8) as $b) {
                $st = (int)($b['status'] ?? 0);
                $bd = (string)($b['bill_date'] ?? '');
                if ($st === 3) {
                    $findings[] = self::finding('batch_fail_' . $bd, '对账批次失败', '账单日 ' . $bd . ' 对账失败：errcode=' . (int)($b['errcode'] ?? 0) . ($b['errmsg'] !== '' ? '，' . AdminExtRules::safeText($b['errmsg'], 100) : '') . '；请核对账单下载/解析/落库错误与微信账单权限', 'high', ['微信账单下载失败或权限/配置问题', '账单解析或落库异常'], ['核对 CLI 日志中的 errcode/errmsg（账单下载/解析/落库）', '确认商户号/账单权限与网络；修复后人工重跑对账', '重跑前确认不会重复写入/重复告警']);
                    $steps[] = '账单日 ' . $bd . ' 对账失败：核对 CLI 日志与账单权限后人工重跑';
                } elseif ($st === 4) {
                    $findings[] = self::finding('batch_fallback_' . $bd, '对账使用兜底模式', '账单日 ' . $bd . ' 使用兜底对账（微信账单不可用，按 getorder 逐笔）：无法枚举漏单，差异结论不完整', 'medium', ['微信账单下载/解析失败', '使用了兜底对账逻辑'], ['确认微信账单是否可正常下载', '兜底模式下重点核对漏单（微信有本地无），必要时人工补查', '恢复账单级对账后重跑']);
                    $steps[] = '账单日 ' . $bd . ' 为兜底对账：重点核对漏单并尽快恢复账单级对账';
                } elseif ($st === 2) {
                    $findings[] = self::finding('batch_nobill_' . $bd, '微信侧无账单', '账单日 ' . $bd . ' 微信侧无账单（当日无交易或 T+1 尚未生成）', 'info', [], ['确认当日是否确有交易；若为 T+1 未生成，次日重跑']);
                } elseif ($st === 0) {
                    $findings[] = self::finding('batch_running_' . $bd, '对账批次处理中/残留', '账单日 ' . $bd . ' 批次状态为处理中：可能为异常中断残留，请核对 CLI 进程与批次更新时间', 'medium', ['对账 CLI 异常中断'], ['核对 CLI 是否仍在运行/异常退出', '确认后人工重跑该账单日对账']);
                }
                if ($st !== 2 && $st !== 0 && (int)($b['fund_diff_count'] ?? 0) > 0) {
                    $findings[] = self::finding('batch_fund_diff_' . $bd, '存在资金级差异', '账单日 ' . $bd . ' 资金差异 ' . (int)$b['fund_diff_count'] . ' 条（总差异 ' . (int)($b['diff_count'] ?? 0) . ' 条）', 'high', [], ['逐笔核对资金差异并人工处理（补单/退款/标记）']);
                    $steps[] = '账单日 ' . $bd . ' 存在资金差异：优先逐笔核对处理';
                }
            }
            $sum = (array)($diffs['summary'] ?? []);
            $pending = (int)($sum['pending'] ?? 0);
            if ($pending > 0) {
                $findings[] = self::finding('diff_pending', '存在待处理对账差异', '待处理差异 ' . $pending . ' 条（已处理 ' . (int)($sum['handled'] ?? 0) . '、已说明 ' . (int)($sum['explained'] ?? 0) . '）；资金差异优先处理', 'high', [], ['按差异类型逐条核对（详见下方类型建议）', '确认后由人工在页面/流程中处理并留痕']);
                $steps[] = '对账差异待处理 ' . $pending . ' 条：逐条核对并人工处理';
            }
            $typeCounts = [];
            $typeMap = ['missing_local', 'fake_paid', 'amount_mismatch', 'time_skew', 'notify_lost'];
            foreach ($typeMap as $t) {
                if ((int)($sum[$t] ?? 0) > 0) $typeCounts[$t] = (int)$sum[$t];
            }
            foreach ($typeCounts as $t => $n) {
                $g = self::DIFF_GUIDE[$t] ?? null;
                if (!$g) continue;
                $findings[] = self::finding('diff_type_' . $t, '差异类型：' . $g['title'], '共 ' . $n . ' 条；' . implode('；', array_slice($g['causes'], 0, 2)), (string)$g['level'], $g['causes'], $g['steps']);
                $steps = array_merge($steps, $g['steps']);
            }
            if ($pending === 0 && !$findings) {
                $findings[] = self::finding('no_diff', '未发现待处理差异', '当前筛选条件下未发现待处理对账差异', 'info', [], []);
            }
        }
        $steps[] = '所有补单/退款/改账/标记处理均需人工确认；本助手仅只读诊断、不自动执行';
        $findings = self::dedupeFindings($findings);
        $steps = self::dedupeSteps($steps);
        if (!$steps) $steps = ['按页面批次/差异列表人工核对；本助手仅只读诊断，不自动补单/退款/改账'];
        return self::pack('recon', 'pay-recon', '支付对账诊断', $subject, $findings, $steps);
    }

    // ================================================================ 分润异常

    private static function profitFacts(array $ctx): array
    {
        $repo = app()->make(ProfitReconRepository::class);
        $health = $repo->health();
        $findings = [];
        $steps = [];
        $today = (array)($health['today'] ?? []);
        $last = is_array($health['last_recon'] ?? null) ? $health['last_recon'] : null;
        $alerts = (array)($health['recent_recon_alerts'] ?? []);
        $subject = [
            'mode' => '分润对账健康',
            'v2_enabled' => !empty($health['enabled']),
            'tables_ready' => !empty($health['tables_ready']),
            'env' => AdminExtRules::s($health['env'] ?? '', 16),
            'today' => [
                'snapshots' => (int)($today['snapshots'] ?? 0),
                'negative_profit' => (int)($today['negative_profit'] ?? 0),
                'reversals' => (int)($today['reversals'] ?? 0),
                'reversal_items' => (int)($today['reversal_items'] ?? 0),
                'alerts_total' => (int)($today['alerts_total'] ?? 0),
                'alerts' => (array)($today['alerts'] ?? []),
                'calc_failed' => $today['calc_failed'] ?? null,
                'paid_orders' => $today['paid_orders'] ?? null,
            ],
            'last_recon' => $last ? [
                'time' => (string)($last['time'] ?? ''),
                'status' => (string)($last['status'] ?? ''),
                'from' => (string)($last['from'] ?? ''),
                'to' => (string)($last['to'] ?? ''),
                'orders' => (int)($last['orders'] ?? 0),
                'diffs' => (int)($last['diffs'] ?? 0),
                'warnings' => (int)($last['warnings'] ?? 0),
                'missing_snapshots' => (int)($last['missing_snapshots'] ?? 0),
                'out_of_scope_orders' => (int)($last['out_of_scope_orders'] ?? 0),
                'gray_scope_violations' => (int)($last['gray_scope_violations'] ?? 0),
                'clamped_orders' => (int)($last['clamped_orders'] ?? 0),
                'income_unposted_orders' => (int)($last['income_unposted_orders'] ?? 0),
            ] : null,
            'recent_alerts' => array_map(function ($a) {
                return [
                    'alert_id' => (int)($a['alert_id'] ?? 0),
                    'type' => (string)($a['type'] ?? ''),
                    'order_id' => (int)($a['order_id'] ?? 0),
                    'message' => AdminExtRules::safeText($a['message'] ?? '', 140),
                    'status' => (int)($a['status'] ?? 0),
                    'create_time' => (string)($a['create_time'] ?? ''),
                ];
            }, array_slice($alerts, 0, 10)),
        ];

        if (empty($health['enabled'])) {
            $findings[] = self::finding('v2_off', '分润 V2 未启用', '当前分润 V2 引擎未启用：分润对账/告警为预演或未运行；若已切 V2，请核对开关与灰度配置', 'info', [], ['核对分润 V2 开关与灰度白名单/生效起点', '未启用时历史对账数据不代表现行结算']);
        }
        if (empty($health['tables_ready'])) {
            $findings[] = self::finding('tables', '分润对账表未就绪', '分润对账所需表未就绪：无法读取今日快照/告警；请先确认相关 DDL 已部署', 'high', [], ['确认分润订单快照/告警等表结构已部署', '确认数据库连接与权限']);
        }
        if ($last) {
            $diffs = (int)($last['diffs'] ?? 0);
            $warns = (int)($last['warnings'] ?? 0);
            if (($last['status'] ?? '') === 'fail' || $diffs > 0) {
                $findings[] = self::finding('last_diff', '最近一次分润对账存在差异', '最近对账（' . AdminExtRules::s($last['time'] ?? '', 19) . '）状态：' . AdminExtRules::s($last['status'] ?? '', 16) . '；硬差异 ' . $diffs . ' 条、告警项 ' . $warns . ' 条', 'high', self::PROFIT_GUIDE['recon_diff']['causes'], self::PROFIT_GUIDE['recon_diff']['steps']);
                $steps = array_merge($steps, self::PROFIT_GUIDE['recon_diff']['steps']);
            } elseif ($warns > 0) {
                $findings[] = self::finding('last_warn', '最近一次分润对账存在告警项', '最近对账（' . AdminExtRules::s($last['time'] ?? '', 19) . '）告警项 ' . $warns . ' 条（硬差异 0）；请核对钳制/封顶/入账/成本等告警', 'medium', self::PROFIT_GUIDE['recon_warn']['causes'], self::PROFIT_GUIDE['recon_warn']['steps']);
                $steps = array_merge($steps, self::PROFIT_GUIDE['recon_warn']['steps']);
            } else {
                $findings[] = self::finding('last_ok', '最近一次分润对账无差异', '最近对账（' . AdminExtRules::s($last['time'] ?? '', 19) . '）硬差异 0、告警项 0（订单 ' . (int)($last['orders'] ?? 0) . ' 单）', 'info', [], []);
            }
            foreach ([
                'missing_snapshots' => ['已支付但无快照', 'snapshot_missing', 'high'],
                'out_of_scope_orders' => ['范围外订单', 'gray_scope_violation', 'high'],
                'gray_scope_violations' => ['灰度越界', 'gray_scope_violation', 'high'],
                'clamped_orders' => ['比例被钳制', 'guard_clamped', 'medium'],
                'income_unposted_orders' => ['收益未入账/不一致', 'income_unposted_or_mismatch', 'medium'],
            ] as $k => $meta) {
                $n = (int)($last[$k] ?? 0);
                if ($n <= 0) continue;
                $g = self::PROFIT_GUIDE[$meta[1]] ?? null;
                $findings[] = self::finding('last_' . $k, $meta[0] . '（' . $n . ' 单）', ($g ? implode('；', array_slice($g['causes'], 0, 2)) : '') . '；请核对对应订单快照/规则/入账', $meta[2], $g['causes'] ?? [], $g['steps'] ?? []);
                if ($g) $steps = array_merge($steps, $g['steps']);
            }
        } else {
            $findings[] = self::finding('no_last_recon', '暂无分润对账记录', '未找到最近一次分润对账状态文件（可能尚未运行分润对账 CLI）', 'info', [], ['确认分润对账 CLI 是否运行', '确认运行目录/状态文件权限']);
            $steps[] = '确认分润对账 CLI 运行记录与状态文件（只读）';
        }
        $calcFailed = $today['calc_failed'] ?? null;
        if ($calcFailed !== null && (int)$calcFailed > 0) {
            $findings[] = self::finding('calc_failed', '今日存在已支付但无分润快照的订单', '今日已支付 ' . (int)($today['paid_orders'] ?? 0) . ' 单，无 v2 快照 ' . (int)$calcFailed . ' 单；可能为分润未触发/计算失败/灰度未覆盖', 'high', self::PROFIT_GUIDE['snapshot_missing']['causes'], self::PROFIT_GUIDE['snapshot_missing']['steps']);
            $steps = array_merge($steps, self::PROFIT_GUIDE['snapshot_missing']['steps']);
        }
        if ((int)($today['negative_profit'] ?? 0) > 0) {
            $g = self::PROFIT_GUIDE['negative_profit'];
            $findings[] = self::finding('negative_profit', '今日存在负毛利订单', '今日负毛利/零毛利订单 ' . (int)$today['negative_profit'] . ' 单（角色分润记 0，由商户承担）', 'medium', $g['causes'], $g['steps']);
            $steps = array_merge($steps, $g['steps']);
        }
        $alertsTotal = (int)($today['alerts_total'] ?? 0);
        if ($alertsTotal > 0) {
            $types = (array)($today['alerts'] ?? []);
            $parts = [];
            foreach ($types as $t => $n) $parts[] = $t . '×' . $n;
            $findings[] = self::finding('today_alerts', '今日存在分润告警', '今日分润告警 ' . $alertsTotal . ' 条（' . implode('、', array_slice($parts, 0, 6)) . '）；请结合告警明细与对账报告核对', 'medium', [], ['按告警类型核对对应订单/规则/入账（见下方建议）', '硬差异/未入账需人工处理并留痕']);
            $steps[] = '按今日分润告警类型逐条核对对应订单与规则';
        }
        if ($alerts) {
            foreach (array_slice($alerts, 0, 8) as $a) {
                $t = (string)($a['type'] ?? '');
                $msg = AdminExtRules::safeText($a['message'] ?? '', 120);
                if ($msg === '') continue;
                $isHard = $t === 'recon_diff';
                $findings[] = self::finding('alert_' . (int)($a['alert_id'] ?? 0), ($isHard ? '分润硬差异告警' : '分润告警项') . '（订单 ' . (int)($a['order_id'] ?? 0) . '）', $msg, $isHard ? 'high' : 'medium', [], []);
            }
            $steps[] = '到分润告警/对账明细逐条核对（订单号见告警），涉及补算/改账/冲正需人工按运维流程处理';
        }
        if (!$findings) {
            $findings[] = self::finding('no_issue', '未发现明显分润异常', '按当前健康与最近对账数据未发现硬差异/告警；可继续观察', 'info', [], []);
        }
        $steps[] = '本助手仅只读聚合诊断：不自动补算快照、不改账、不冲正、不补单/退款；如需执行请按运维/资金流程人工确认';
        $findings = self::dedupeFindings($findings);
        $steps = self::dedupeSteps($steps);
        if (!$steps) $steps = ['按分润健康/告警/对账报告人工核对；本助手仅只读诊断，不自动补算/改账/补单'];
        return self::pack('profit', 'profit-recon', '分润异常诊断', $subject, $findings, $steps);
    }

    // ================================================================ 组装/降级

    private static function finding(string $code, string $title, string $detail, string $level = 'info', array $causes = [], array $steps = []): array
    {
        return [
            'code' => $code,
            'title' => AdminExtRules::s($title, 40),
            'detail' => AdminExtRules::s($detail, 200),
            'level' => in_array($level, ['high', 'medium', 'low', 'info'], true) ? $level : 'info',
            'causes' => array_values(array_map(function ($x) { return AdminExtRules::s($x, 120); }, array_slice($causes, 0, 4))),
            'steps' => array_values(array_map(function ($x) { return AdminExtRules::s($x, 120); }, array_slice($steps, 0, 4))),
        ];
    }

    private static function dedupeFindings(array $findings): array
    {
        $out = [];
        $seen = [];
        foreach ($findings as $f) {
            $k = (string)($f['code'] ?? '') . '|' . (string)($f['title'] ?? '') . '|' . (string)($f['detail'] ?? '');
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            $out[] = $f;
            if (count($out) >= 12) break;
        }
        return $out;
    }

    private static function dedupeSteps(array $steps): array
    {
        $out = [];
        $seen = [];
        foreach ($steps as $s) {
            $s = AdminExtRules::s($s, 160);
            if ($s === '' || isset($seen[$s])) continue;
            $seen[$s] = true;
            $out[] = $s;
            if (count($out) >= 10) break;
        }
        return $out;
    }

    private static function pack(string $domain, string $page, string $topic, array $subject, array $findings, array $steps): array
    {
        $risks = [];
        foreach ($findings as $f) {
            $lv = (string)($f['level'] ?? 'info');
            if ($lv === 'high' || $lv === 'medium') {
                $risks[] = AdminExtRules::risk((string)$f['title'], (string)$f['detail'], $lv === 'high' ? 'high' : 'medium');
            }
        }
        $rec = AdminExtRules::recommendation('verify', '仅只读诊断：请人工按排查步骤核对并在对应页面/流程处理；本助手不自动补单/退款/改账', 0.7);
        return [
            'task' => 'admin.diag',
            'domain' => $domain,
            'page' => $page,
            'topic' => $topic,
            'subject' => $subject,
            'findings' => $findings,
            'steps' => $steps,
            'risks' => $risks,
            'recommendation' => $rec,
        ];
    }

    public static function fallback(array $facts, string $mode = 'explain'): array
    {
        $findings = AdminExtRules::sortedChecks(array_map(function ($f) {
            $st = ($f['level'] ?? 'info') === 'high' ? 'fail' : (($f['level'] ?? 'info') === 'medium' ? 'warn' : (($f['level'] ?? 'info') === 'low' ? 'warn' : 'info'));
            return ['code' => (string)($f['code'] ?? ''), 'label' => (string)($f['title'] ?? ''), 'status' => $st, 'message' => (string)($f['detail'] ?? '')];
        }, (array)($facts['findings'] ?? [])));
        $items = [];
        foreach ($findings as $f) {
            if (count($items) >= 7) break;
            if ($f['status'] === 'info') continue;
            $items[] = [
                'title' => AdminExtRules::s($f['label'], 24),
                'detail' => AdminExtRules::s($f['message'], 120),
                'suggestion' => '请人工按排查步骤核对；本助手不自动补单/退款/改账',
                'confidence' => $f['status'] === 'fail' ? 0.85 : 0.65,
            ];
        }
        if (!$items) {
            $items[] = ['title' => '未发现高优先级异常', 'detail' => '按当前只读聚合数据未发现硬差异/待处理告警；可继续按步骤观察', 'suggestion' => '如需进一步排查，可在对应页面筛选具体告警/差异/订单', 'confidence' => 0.7];
        }
        return ['summary' => self::summary($facts), 'items' => $items, 'risks' => (array)($facts['risks'] ?? []), 'draft' => null];
    }

    public static function summary(array $facts): string
    {
        $topic = (string)($facts['topic'] ?? '异常诊断');
        $findings = (array)($facts['findings'] ?? []);
        $high = 0; $mid = 0;
        foreach ($findings as $f) {
            if (($f['level'] ?? '') === 'high') $high++;
            elseif (($f['level'] ?? '') === 'medium') $mid++;
        }
        $top = '';
        foreach ($findings as $f) {
            if (in_array(($f['level'] ?? ''), ['high', 'medium'], true)) { $top = (string)$f['title']; break; }
        }
        $parts = [$topic];
        if ($high + $mid > 0) {
            $parts[] = '高风险 ' . $high . ' 项、需关注 ' . $mid . ' 项' . ($top !== '' ? '（首要：' . $top . '）' : '');
        } else {
            $parts[] = '未发现高优先级异常';
        }
        $parts[] = '仅只读诊断，不自动补单/退款/改账';
        return AdminExtRules::s(implode('；', $parts), 160);
    }
}
