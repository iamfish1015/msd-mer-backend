<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台 AI 扩展助手（Wave 2）· 页面帮助 / 全局运营助手问答
// |
// | 设计：
// |   - 内置「页面帮助目录」：每页的操作步骤 / 去哪找 / 字段解释 / FAQ / 教程深链（确定性，离线可用）；
// |   - AI 只做补充解释与问答（不生成链接、不编造入口/规则；链接仅来自静态目录）；
// |   - 静态降级：模型不可用/超预算/限流时直接返回目录指引（degraded=true）；
// |   - 不传 PII：page/route/question/context 白名单；question 拒绝手机号/证件/链接等；
// |   - 教程深链沿用智能引导口径：https://jc.simadongpin.com/search/?q=<关键词>（A 手册公开；B/C 需访问密码）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

use app\common\services\meishida\AiExtTaskRegistry;

class AdminExtHelp
{
    const TUT_BASE = 'https://jc.simadongpin.com/search/?q=';
    const TUT_NOTE = '教程站 A 手册公开；B/C 手册需凭平台运营发放的访问密码';
    const MAX_QUESTION = 200;
    const MAX_ERROR = 120;

    // ================================================================ 页面目录

    public static function catalog(): array
    {
        return [
            'after-sale' => [
                'label' => '售后审核', 'menu' => '每食达 → 履约与售后 → 售后审核', 'route' => '/admin/meishida/after-sale',
                'summary' => '平台审核买家的货损/少件/其他理赔：同意即按核定金额发起微信退款，拒绝必须填写原因。',
                'steps' => ['在「待处理」筛选出待审核售后单，点详情核对订单、申请金额、申请原因与凭证图片。', '核对申请金额不超过订单实付；货损理赔必须已上传凭证图片。', '同意：可填写核定金额（≤申请金额且≤订单实付），确认后系统发起退款；退款失败可在原单点「重试退款」，无需重新审核。', '拒绝：必须填写驳回原因（≤200 字），提交后买家会收到结果通知。', '同意后关注退款状态：退款中等待微信通知回写，已退款即闭环，失败按页面提示重试。'],
                'where' => ['每食达 → 履约与售后 → 售后审核', '待处理单优先处理；已同意单看「退款状态」列'],
                'fields' => [
                    ['name' => '申请金额', 'desc' => '买家申请赔付的金额，不能超过订单实付'],
                    ['name' => '核定金额', 'desc' => '平台实际同意退款的金额，可低于申请金额，但不能超过申请金额/订单实付'],
                    ['name' => '退款状态', 'desc' => '待退款/退款中/已退款/退款失败；失败可重试，已退款无需再操作'],
                    ['name' => '凭证图片', 'desc' => '买家上传的货损等凭证（仅人工查看，不送 AI 模型）'],
                ],
                'faq' => [
                    ['q' => '同意后为什么还没退钱？', 'a' => '同意后会发起微信退款，需等微信退款通知回写；「退款中」请耐心等待，若显示「退款失败」请在原单点「重试退款」。'],
                    ['q' => '退款失败要重新审核吗？', 'a' => '不需要。已同意的单直接点「重试退款」，不要重复同意，避免重复退款。'],
                    ['q' => '为什么驳回必须填原因？', 'a' => '平台规则要求驳回必须写明原因（≤200 字），便于买家理解与后续补件。'],
                ],
                'related' => ['beta-apply', 'pay-monitor'],
                'ai_entry' => ['kind' => 'review', 'domain' => 'after_sale'],
            ],
            'settlement' => [
                'label' => '结算提现（提现审核）', 'menu' => '每食达 → 财务与分润 → 结算提现', 'route' => '/admin/meishida/settlement',
                'summary' => '审核推广奖励/分润收益/销售员提成提现申请，审核通过后由人工打款登记或微信零钱打款。',
                'steps' => ['在提现列表按状态筛选「待审核」提现单，核对申请金额、手续费（默认 1%）、实际到账金额与收款方式。', '核对申请人可提现余额与是否存在重复申请；微信零钱收款可直接打款，银行卡/支付宝需线下打款并登记凭证。', '审核：通过或驳回（建议填写审核备注，≤255 字）；驳回后金额自动释放。', '审核通过后进入「待打款」：按页面「打款登记」或「微信零钱打款」完成打款，状态变为已打款。', '打款失败/处理中请查看打款状态，处理中不要重复发起。'],
                'where' => ['每食达 → 财务与分润 → 结算提现', '提现列表 → 审核 / 打款登记 / 微信零钱打款'],
                'fields' => [
                    ['name' => '申请金额', 'desc' => '用户申请的提现金额'],
                    ['name' => '手续费', 'desc' => '默认按申请金额 1% 扣除（以运营参数配置为准）'],
                    ['name' => '实际到账', 'desc' => '申请金额 − 手续费 − 税费，即最终打款金额'],
                    ['name' => '收款方式', 'desc' => '微信零钱 / 银行卡 / 支付宝；非微信零钱需人工打款并登记凭证'],
                ],
                'faq' => [
                    ['q' => '提现审核通过后钱什么时候到？', 'a' => '审核通过后仍需打款：微信零钱打款或人工打款登记；请在审核通过后按页面流程完成打款，状态变为「已打款」才算完成。'],
                    ['q' => '为什么到账金额比申请金额少？', 'a' => '提现会扣手续费（默认 1%，以运营参数配置为准）及税费（如配置），实际到账=申请金额−手续费−税费。'],
                    ['q' => '用户可以取消提现吗？', 'a' => '仅待审核状态用户可自行取消；已审核通过/已驳回/已打款不可取消。'],
                ],
                'related' => ['commission', 'promoter'],
                'ai_entry' => ['kind' => 'review', 'domain' => 'withdraw'],
            ],
            'buyer-auth' => [
                'label' => '买家认证审核', 'menu' => '每食达 → 商户与入驻 → 买家认证审核', 'route' => '/admin/meishida/buyer-auth',
                'summary' => '审核买家的采购资质认证申请：通过后写入买家客户类型并命中对应档位价，驳回需填写原因。',
                'steps' => ['筛选「待审核」申请，核对门店/企业名称、客户类型、营业执照、联系人/电话、常驻区域。', '核对客户类型与执照经营范围/门店性质是否一致（餐饮门店/餐饮连锁/食堂集采/二批渠道）。', '通过：确认客户类型（可调整）后通过，买家登录即命中对应档位价；驳回：填写驳回原因（≤255 字）。', '批量审核会逐条处理，失败项会在结果中列出；人工定档用于存量用户无申请时直接指定客户类型。'],
                'where' => ['每食达 → 商户与入驻 → 买家认证审核', '列表 → 审核 / 批量审核 / 人工定档'],
                'fields' => [
                    ['name' => '客户类型', 'desc' => '餐饮门店/餐饮连锁/食堂集采/二批渠道，决定可命中的档位价'],
                    ['name' => '营业执照', 'desc' => '买家上传的执照图片（仅人工查看，不送 AI 模型）'],
                    ['name' => '驳回原因', 'desc' => '驳回必填，买家端可见；通过时留空'],
                ],
                'faq' => [
                    ['q' => '通过后买家为什么看不到档位价？', 'a' => '请确认客户类型与商品已配置的档位价一致；通过后会写入买家客户类型，买家重新进入即可命中对应档位价。'],
                    ['q' => '买家已定档还能再提交吗？', 'a' => '已定档买家不可重复提交；如需调整类型请在后台「人工定档」处理。'],
                ],
                'related' => ['promoter-apply'],
                'ai_entry' => ['kind' => 'review', 'domain' => 'buyer_auth'],
            ],
            'promoter-apply' => [
                'label' => '推广员审核', 'menu' => '每食达 → 营销与推广 → 推广员审核', 'route' => '/admin/meishida/promoter-apply',
                'summary' => '审核用户提交的推广员开通申请：通过后开通推广资格，驳回必须填写原因。',
                'steps' => ['筛选「待审核」申请，核对申请人账号、注册时长、是否命中黑名单/风控。', '通过：开通推广资格并记录开通时间；驳回：填写原因（≤200 字），申请人端可见。', '已审核的申请不可重复审核；风控处置（停用/拉黑/冻结奖励）请到「推广风控」页。'],
                'where' => ['每食达 → 营销与推广 → 推广员审核', '推广员风控：每食达 → 营销与推广 → 推广风控'],
                'fields' => [
                    ['name' => '审核状态', 'desc' => '待审核/已通过/已驳回；仅待审核可操作'],
                    ['name' => '驳回原因', 'desc' => '驳回必填，申请人端可见'],
                ],
                'faq' => [
                    ['q' => '用户说提交了申请但列表找不到？', 'a' => '确认申请是否已被审核（切到「全部」筛选查看），或用户是否在黑名单/未实际提交成功。'],
                    ['q' => '推广员审核和推广风控有什么区别？', 'a' => '「推广员审核」处理开通申请；「推广风控」处理已开通推广员的奖励审核、停用/拉黑/冻结与解冻。'],
                ],
                'related' => ['promoter'],
                'ai_entry' => ['kind' => 'review', 'domain' => 'promoter', 'scene' => 'apply'],
            ],
            'promoter' => [
                'label' => '推广风控（奖励审核）', 'menu' => '每食达 → 营销与推广 → 推广风控', 'route' => '/admin/meishida/promoter',
                'summary' => '推广奖励人工审核队列与推广员风控处置：通过/冻结/解冻奖励，停用/拉黑/解黑推广员并联动冻结/解冻奖励。',
                'steps' => ['奖励队列：按状态筛选待结算/冻结/全部，核对奖励类型、金额、关联买家与风险提示（黑名单/异常访问）。', '通过：待结算→可用；冻结：待结算/可用→冻结（必须填原因）；解冻：冻结→待结算。', '推广员列表：查看当月有效访问/累计奖励/黑名单状态；停用、拉黑（必填原因）会联动冻结奖励；解除拉黑后可批量解冻。'],
                'where' => ['每食达 → 营销与推广 → 推广风控', '奖励队列 / 推广员列表'],
                'fields' => [
                    ['name' => '待结算', 'desc' => '奖励已产生但未结算，可审核通过转为可用或冻结'],
                    ['name' => '可用', 'desc' => '已结算可用余额，可提现；如需限制请用冻结/拉黑处置'],
                    ['name' => '冻结', 'desc' => '暂不可用/提现；解冻后回到待结算'],
                ],
                'faq' => [
                    ['q' => '拉黑推广员后奖励会怎样？', 'a' => '拉黑会自动停用推广员并冻结其待结算/可用奖励；解除拉黑后可勾选批量解冻，或到奖励队列逐笔解冻。'],
                    ['q' => '推广员停用了为什么还有访问/奖励？', 'a' => '停用后不再计入有效推广访问；历史奖励需按页面逐笔处理（冻结/解冻/扣回）。'],
                ],
                'related' => ['promoter-apply', 'settlement'],
                'ai_entry' => ['kind' => 'review', 'domain' => 'promoter', 'scene' => 'reward'],
            ],
            'profit-rule' => [
                'label' => '分润规则', 'menu' => '每食达 → 财务与分润 → 分润规则', 'route' => '/admin/meishida/profit-rule',
                'summary' => '配置各角色分润比例（平台/省/市/服务商/团长/分销员）：角色合计≤100%、团长组合计≤15%、合计超过审核线需平台审核；AI 可校验与解释，不自动改规则。',
                'steps' => ['先看当前规则列表与作用范围（平台/商户/商品），确认要新建还是调整现有规则。', '在规则弹窗配置各角色比例（整数百分比）；系统会校验角色区间、团长组合计≤15%、角色合计≤100%。', '角色合计超过审核线（默认 90%）或商户留存低于平台下限时，保存后需平台审核通过才生效。', '保存前可让 AI 助手做确定性校验与解释（比例合计/越界/覆盖/审核线），按提示人工调整后再保存。'],
                'where' => ['每食达 → 财务与分润 → 分润规则', '规则列表 → 新建/编辑；保存前校验可打开 AI 助手'],
                'fields' => [
                    ['name' => '角色比例', 'desc' => '各角色按利润分成的百分比，合计≤100%（硬上限）'],
                    ['name' => '商户留存', 'desc' => '= 100% − 角色比例合计，由商户保留'],
                    ['name' => '审核线', 'desc' => '合计超过审核线且未达归一目标会转平台审核（默认 90%）'],
                    ['name' => '团长组合计', 'desc' => '团长/一级团长/二级团长合计不得超过 15%'],
                ],
                'faq' => [
                    ['q' => '为什么保存后没有立即生效？', 'a' => '超过审核线或商户留存低于下限时保存会转平台审核，需到「规则变更审核」通过后才生效；另外规则有生效时间/状态（启用）约束。'],
                    ['q' => '角色比例合计超过 100% 怎么办？', 'a' => '保存会被拒绝；请按提示下调至少超出部分的比例。可用 AI 助手做确定性校验并查看每项区间。'],
                ],
                'related' => ['profit-rule-change', 'profit-rule-set'],
                'ai_entry' => ['kind' => 'profit', 'domain' => 'rule'],
            ],
            'profit-rule-set' => [
                'label' => '分润规则集', 'menu' => '每食达 → 财务与分润 → 分润规则集', 'route' => '/admin/meishida/profit-rule-set',
                'summary' => '分润 V2 规则集管理：新建草稿→配置段比例与渠道角色规则→发布/审核生效；段比例平台 10–20%、渠道 10–60%、商户保底 10%。',
                'steps' => ['查看当前生效/草稿/停用/归档版本；只有草稿状态可编辑，修改生效版本需先复制为新草稿。', '编辑规则集：配置平台段/渠道段比例与渠道角色规则（角色类型/段比例/指定主体），以及生效窗口。', '保存草稿后按流程发布；需要审核的身份/场景会先进入待审核，审核通过后生效。', '发布前可用 AI 助手做确定性校验（段区间/商户保底/组合上限/阶梯连续性/维度重复/覆盖）与试算。'],
                'where' => ['每食达 → 财务与分润 → 分润规则集', '列表 → 编辑/新建/复制；规则集编辑页可打开 AI 助手与试算'],
                'fields' => [
                    ['name' => '平台段/渠道段', 'desc' => '按毛利池分配的段比例；平台段 10–20%、渠道段 10–60%、两者合计≤90%'],
                    ['name' => '商户段', 'desc' => '= 100% − 平台段 − 渠道段，保底 10%'],
                    ['name' => '渠道角色规则', 'desc' => '在渠道段预算内按角色（分销员/服务商/团长等）分配，合计不得超过渠道段预算'],
                    ['name' => '生效窗口', 'desc' => '生效开始/结束时间；结束必须晚于开始'],
                ],
                'faq' => [
                    ['q' => '为什么规则集编辑不了？', 'a' => '只有草稿状态可编辑；生效/停用/归档版本需先复制为新草稿再编辑，平台默认版通常仅平台超管可维护。'],
                    ['q' => '分润 V2 未启用时试算有意义吗？', 'a' => '有：试算按规则集预演，供理解现行分润口径；但 V2 未启用时结果不代表现行结算，页面会显著提示。'],
                ],
                'related' => ['profit-rule', 'profit-rule-change', 'profit-recon'],
                'ai_entry' => ['kind' => 'profit', 'domain' => 'rule_set'],
            ],
            'profit-rule-set-edit' => [
                'label' => '分润规则编辑', 'menu' => '每食达 → 财务与分润 → 分润规则集 → 编辑/新建', 'route' => '/admin/meishida/profit-rule-set/edit',
                'summary' => '编辑分润规则集草稿：段比例、渠道角色规则、阶梯、生效窗口；保存前可用 AI 做校验/试算，保存/发布仍需人工确认。',
                'steps' => ['确认规则集名称、适用范围（平台默认/商户套用）、生效窗口。', '配置平台段与渠道段比例（平台 10–20%、渠道 10–60%、商户保底 10%），再配置渠道角色规则（合计不超过渠道段预算）。', '需要阶梯规则时配置阶梯档位（连续、不重叠、末档无上限）。', '保存前打开 AI 助手：先「校验」看段区间/保底/组合上限/覆盖，再「试算」看引擎结果；按提示人工修改后保存/发布。'],
                'where' => ['每食达 → 财务与分润 → 分润规则集 → 编辑/新建'],
                'fields' => [
                    ['name' => '段比例', 'desc' => '平台段/渠道段/商户段，合计 100%'],
                    ['name' => '组合上限', 'desc' => '如团长组合计≤15%，具体以角色类型配置为准'],
                    ['name' => '阶梯规则', 'desc' => '按销售额区间取比例/定额；连续且末档无上限（P2 生效）'],
                ],
                'faq' => [
                    ['q' => '保存时提示段区间超出怎么办？', 'a' => '按提示调整平台段（10–20%）/渠道段（10–60%）比例，并确认商户段不低于 10%；可用 AI 校验查看具体差额。'],
                    ['q' => '试算结果和保存后不一致？', 'a' => '草稿试算仅按草稿段比例与已存在渠道角色规则临时覆盖，新增角色规则/规则集发布后以保存后的试算为准；V2 未启用时仅为预演。'],
                ],
                'related' => ['profit-rule-set', 'profit-recon'],
                'ai_entry' => ['kind' => 'profit', 'domain' => 'rule_set'],
            ],
            'profit-role-type' => [
                'label' => '分润角色类型', 'menu' => '每食达 → 财务与分润 → 分润角色类型', 'route' => '/admin/meishida/profit-role-type',
                'summary' => '维护分润 V2 角色类型（角色名称/归属段/绑定方式/封顶/组合上限）；被规则引用的角色只能停用不能删除。',
                'steps' => ['查看角色类型列表：角色名称、归属段（平台/渠道/商户）、绑定方式、封顶与组合上限、启用状态。', '新增/编辑角色类型；系统角色（is_system=1）不可删除/改键。', '角色被规则或渠道树引用时只能停用，不能删除；停用后不能再配置新规则。'],
                'where' => ['每食达 → 财务与分润 → 分润角色类型'],
                'fields' => [
                    ['name' => '归属段', 'desc' => '平台段/渠道段/商户段，决定角色可挂载的段'],
                    ['name' => '组合上限', 'desc' => '同组角色合计上限（如团长组 15%）'],
                ],
                'faq' => [['q' => '为什么删除角色类型失败？', 'a' => '被规则或渠道树引用/系统内置的角色不可删除，请改用停用。']],
                'related' => ['profit-rule-set'],
                'ai_entry' => ['kind' => 'profit', 'domain' => 'rule_set'],
            ],
            'profit-rule-change' => [
                'label' => '规则变更审核', 'menu' => '每食达 → 财务与分润 → 规则变更审核', 'route' => '/admin/meishida/profit-rule-change',
                'summary' => '查看分润规则/规则集变更记录与待审核事项；审核通过后才生效。',
                'steps' => ['按类型/时间筛选变更记录，查看变更前后差异与操作人。', '待审核规则集在规则集页或审核入口处理：通过后生效；驳回需说明原因。', '生效版本修改需新建草稿并重新发布/审核。'],
                'where' => ['每食达 → 财务与分润 → 规则变更审核'],
                'fields' => [['name' => '动作', 'desc' => '新建/修改/发布/归档等'], ['name' => '审核状态', 'desc' => '待审核/审核通过/已驳回']],
                'faq' => [['q' => '改了规则为什么没生效？', 'a' => '确认规则集状态（草稿/生效）、审核状态与生效时间；生效版本修改需复制新草稿后再发布。']],
                'related' => ['profit-rule', 'profit-rule-set'],
                'ai_entry' => ['kind' => 'profit', 'domain' => 'rule_set'],
            ],
            'profit-snapshot' => [
                'label' => '分润快照查询', 'menu' => '每食达 → 财务与分润 → 分润快照查询', 'route' => '/admin/meishida/profit-snapshot',
                'summary' => '查看订单级分润快照（规则副本、角色分配、闭合信息）；只读，用于对账与追溯。',
                'steps' => ['按订单号/商户/时间筛选快照，查看规则版本、段比例、角色明细与合计是否闭合。', '发现异常时记录订单号，到「分润异常诊断」查看可能原因与排查步骤。'],
                'where' => ['每食达 → 财务与分润 → 分润快照查询'],
                'fields' => [['name' => '规则版本', 'desc' => '该订单计算时使用的规则集版本（历史单不受后续改规则影响）'], ['name' => '闭合', 'desc' => '角色分配合计是否等于毛利池']],
                'faq' => [['q' => '为什么同一订单金额和现在试算不一样？', 'a' => '快照使用订单当时的规则副本/成本；现在试算使用当前规则集，历史单不受改规则影响。']],
                'related' => ['profit-rule-set', 'profit-recon'],
                'ai_entry' => ['kind' => 'profit', 'domain' => 'rule_set'],
            ],
            'product-import' => [
                'label' => '商品批量导入', 'menu' => '每食达 → 商品 → 商品批量导入', 'route' => '/admin/meishida/product-import',
                'summary' => '按 19 列模板批量导入商品：先预校验（逐行绿/黄/红），再确认导入；失败行可用 AI 纠错并下载修正示例 CSV。',
                'steps' => ['下载模板并填写：10 项必填（商品名/一二级分类/规格/净含量/包冰率/加工状态/储存方式/保质期/起订量），四档档位价、图片等按模板说明填写。', '上传 CSV → 预校验：查看逐行 errors/warnings；失败行不能导入，警告行可导入但会提示。', '失败行可点开 AI 助手「导入纠错」：查看逐行中文原因、自动修正项与需人工处理项，下载修正示例 CSV。', '按建议补全后重新上传预校验通过 → 选择归属商户 → 确认导入（导入只由人工确认执行，AI 不执行导入）。'],
                'where' => ['每食达 → 商品 → 商品批量导入', '预校验结果区 → 失败行筛选 / AI 纠错'],
                'fields' => [
                    ['name' => '预校验', 'desc' => '只校验不写库；失败行会在导入时被跳过'],
                    ['name' => '档位价', 'desc' => '二批/连锁/餐饮门店/食堂四档价，至少填一档且≥0.01 元'],
                    ['name' => '修正示例 CSV', 'desc' => 'AI 纠错生成的 19 列模板文件，仅作示例，需人工核对并重新上传预校验'],
                ],
                'faq' => [
                    ['q' => '为什么预校验通过但导入还是失败？', 'a' => '导入是分批事务写入，可能受唯一键/商户/图片/数据并发影响；请查看导入结果逐行 errors 与 warnings，并按失败原因修正后重新预校验。'],
                    ['q' => '分类 code 填什么？', 'a' => '一级为 2 位数字（如 11）、二级为 4 位数字（如 1101）且必须属于对应一级；以「商品分类管理」中启用的分类为准。'],
                    ['q' => 'AI 修正示例能直接导入吗？', 'a' => '仅供参考：自动修正仅覆盖格式/枚举/长度/可推导分类等；价格、必填缺失、分类不存在等需人工补齐并重新预校验。'],
                ],
                'related' => ['cate', 'product-manage'],
                'ai_entry' => ['kind' => 'import'],
            ],
            'pay-monitor' => [
                'label' => '支付监控', 'menu' => '每食达 → 财务与分润 → 支付监控（侧栏未显示时可用 URL 直达，需权限节点）', 'route' => '/admin/meishida/pay-monitor',
                'summary' => '查看今日支付/回调统计、失败原因分类、支付告警与待补单；人工重查补单或标记处理。',
                'steps' => ['看总览：今日支付笔数/金额、回调失败事件与支付成功率、待处理/待人工补单数量、对账差异数。', '按失败原因分类定位问题（验签/解密、处理异常、未落账、超时取消、对账差异等），再到告警列表筛选对应类型。', '告警详情：核对失败明细、本地订单快照与错误信息；未入账且微信已支付的订单，由人工点「重查补单」并确认结果。', '已处理/已恢复的告警会被闭环；确认无资金/订单问题的可标记已忽略并填写备注。'],
                'where' => ['每食达 → 财务与分润 → 支付监控（如侧栏未显示：请超管授予对应权限节点，或 URL 直达 /admin/meishida/pay-monitor）'],
                'fields' => [
                    ['name' => '待人工补单', 'desc' => '连续失败达到阈值/人工确认需补单的告警，优先处理'],
                    ['name' => '回调失败原因', 'desc' => '验签/解密失败、处理异常、未落账、超时取消、退款通知、对账差异等'],
                    ['name' => '重查补单', 'desc' => '人工触发：查微信侧状态，已支付则复用幂等补单回放（AI 不自动触发）'],
                ],
                'faq' => [
                    ['q' => '支付监控页面在菜单里找不到？', 'a' => '该页可能未在侧栏显示：可 URL 直达 /admin/meishida/pay-monitor，或联系超管授予「支付监控」相关权限节点。'],
                    ['q' => '重查补单会自动改订单吗？', 'a' => '重查补单是人工在告警详情触发的操作，会按幂等支付成功事件回放；AI 助手只给排查建议，不会自动补单。'],
                    ['q' => '回调验签失败怎么排查？', 'a' => '核对微信商户平台与系统内的回调 Token、EncodingAESKey、商户号、AppID 是否一致；修正配置后再对未入账订单人工重查补单。'],
                ],
                'related' => ['pay-recon', 'after-sale'],
                'ai_entry' => ['kind' => 'diag', 'domain' => 'pay'],
            ],
            'pay-recon' => [
                'label' => '支付对账', 'menu' => '每食达 → 财务与分润 → 支付对账（侧栏未显示时可用 URL 直达，需权限节点）', 'route' => '/admin/meishida/pay-recon',
                'summary' => '查看微信 B2b 交易账单对账批次与差异（漏单/回调丢失/假支付/金额不一致/时间差异）；只读展示，差异处理由人工确认。',
                'steps' => ['先看批次列表：账单日、状态（成功/无账单/失败/兜底对账）、微信笔数/金额与本地笔数/金额、差异数。', '到差异列表按账单日/类型/处理状态筛选；资金差异优先处理。', '逐笔核对差异明细（本地金额 vs 微信金额、单号脱敏、时间差、本地订单 ID），按类型判断：补单/退款/核对口径/标记已说明。', '处理完成后由人工标记状态并留痕；AI 助手可给出差异类型的原因与排查步骤，不自动补单/改账。'],
                'where' => ['每食达 → 财务与分润 → 支付对账（如侧栏未显示：请超管授予对应权限节点，或 URL 直达 /admin/meishida/pay-recon）'],
                'fields' => [
                    ['name' => '兜底对账', 'desc' => '微信账单不可用时按查单逐笔核对，无法枚举漏单，结论不完整'],
                    ['name' => '资金差异', 'desc' => '涉及真实资金不一致（漏单/假支付/金额不一致），需优先人工处理'],
                    ['name' => '时间差异', 'desc' => '支付时间偏差（非资金），核对后可标记已说明'],
                ],
                'faq' => [
                    ['q' => '差异怎么处理？', 'a' => '资金差异逐笔核对微信账单与本地订单/退款单：漏单/回调丢失可人工补单，假支付/金额不一致按资金流程人工处理；时间差异可核对后标记已说明。AI 不自动补单/改账。'],
                    ['q' => '为什么没有对账数据？', 'a' => '对账由 CLI 定时任务按账单日（T+1）写入；确认任务是否运行、账单日是否已生成，以及筛选日期/权限。'],
                ],
                'related' => ['pay-monitor', 'profit-recon'],
                'ai_entry' => ['kind' => 'diag', 'domain' => 'recon'],
            ],
            'profit-recon' => [
                'label' => '分润异常/对账', 'menu' => '分润规则集 → 试算/健康；分润告警与对账报告（只读）', 'route' => '/admin/meishida/profit-rule-set',
                'summary' => '分润异常只读诊断：查看分润对账健康、昨日/今日快照与告警、分润对账检查项（快照缺失/灰度越界/负毛利/钳制/入账等）及排查步骤。',
                'steps' => ['先看分润 V2 开关与灰度白名单是否覆盖目标商户/时间；未启用时对账为预演/未运行。', '看分润对账健康：今日快照数、负毛利数、告警总数；最近一次对账的硬差异/告警项/缺失快照/灰度越界/钳制/未入账。', '看告警明细（类型/订单/消息），按检查项类型到分润快照/规则集/入账记录核对。', '涉及补算快照、改账、冲正、补单/退款，必须按运维/资金流程人工确认执行；AI 只读诊断不执行。'],
                'where' => ['每食达 → 财务与分润 → 分润规则集（试算/健康）', '分润告警/对账报告（只读）；分润快照查询'],
                'fields' => [
                    ['name' => '硬差异', 'desc' => '快照缺失、灰度越界、毛利池不一致、越界钳制、重复冲正等，需处理'],
                    ['name' => '告警项', 'desc' => '钳制/封顶/入账/成本漂移/订单缺失等，需核对是否为预期口径'],
                    ['name' => '负毛利', 'desc' => '毛利池≤0，角色分润记 0、由商户承担；请核对成本/促销'],
                ],
                'faq' => [
                    ['q' => '分润健康里显示 V2 未启用是什么意思？', 'a' => '分润 V2 引擎开关未开：对账/告警可能是预演或未运行，不代表现行结算；请核对开关与灰度配置。'],
                    ['q' => '为什么会有订单没有分润快照？', 'a' => '可能未触发分润/计算失败/灰度未覆盖该商户或时间；核对开关、白名单、生效起点与日志。补算快照需按运维流程人工处理。'],
                ],
                'related' => ['profit-rule-set', 'pay-recon', 'profit-snapshot'],
                'ai_entry' => ['kind' => 'diag', 'domain' => 'profit'],
            ],
            'commission' => [
                'label' => '运营参数设置（佣金设置）', 'menu' => '每食达 → 财务与分润 → 佣金设置（运营参数设置）', 'route' => '/admin/meishida/commission',
                'summary' => '统一维护分润提成/履约/营销/预充等运营参数：按业务域分组、常用置顶、高级项折叠；保存前展示改动清单，危险项二次确认。',
                'steps' => ['在「常用」或业务域中找到参数，搜索框可按中文名/说明搜索。', '修改前看清每项的影响说明、单位、推荐值与风险提示；高级/暂未开放项默认折叠。', '保存前确认改动清单（只列改动项），危险项（总开关/引擎模式等）会二次确认；保存失败请按提示重试。', '不确定某项含义时，可向 AI 助手提问（只读解释/推荐值，不自动保存）。'],
                'where' => ['每食达 → 财务与分润 → 佣金设置（页面标题：运营参数设置）'],
                'fields' => [
                    ['name' => '业务域', 'desc' => '常用/分润提成/履约物流/营销线索/供应大厅/预充限额/规则等'],
                    ['name' => '危险项', 'desc' => '总开关、引擎模式等影响面大的参数，保存前二次确认'],
                ],
                'faq' => [['q' => '改了参数为什么没生效？', 'a' => '确认是否保存成功及是否有缓存/生效周期；部分开关（如分润 V2 引擎）需按流程开启并复核页面提示。']],
                'related' => ['profit-rule-set', 'settlement'],
                'ai_entry' => ['kind' => 'base', 'page' => 'commission'],
            ],
            'merchant-owner' => [
                'label' => '商户归属', 'menu' => '每食达 → 商户与入驻 → 商户归属', 'route' => '/admin/meishida/merchant-owner',
                'summary' => '为商户指定归属人（平台直营/区域服务商/省/市等）或转移归属，写入归属记录并留痕；保存前校验资格与服务范围。',
                'steps' => ['查询商户（按名称/公司名/ID/商户号/手机号精确）并查看当前归属。', '选择归属类型与归属人（使用选择器按名称/ID/手机号检索，停用/未合格会置灰并说明原因）。', '平台直营无需选择归属人；转移归属需填写原因，并注意锁定/权限限制。', '保存前确认影响与校验结果；保存后会写操作日志与归属记录。'],
                'where' => ['每食达 → 商户与入驻 → 商户归属'],
                'fields' => [['name' => '归属类型', 'desc' => '平台直营/服务商/省/市等'], ['name' => '归属人', 'desc' => '须具备对应区域/资质；不合格候选人置灰'], ['name' => '转移原因', 'desc' => '转移归属必填，用于审计留痕']],
                'faq' => [['q' => '为什么归属人选择不了？', 'a' => '候选人需具备对应区域/类型资格且已启用；不合格会显示原因。平台直营无需归属人。']],
                'related' => ['role-binding', 'beta-apply'],
                'ai_entry' => ['kind' => 'base', 'page' => 'merchant-owner'],
            ],
            'role-binding' => [
                'label' => '分佣报表/角色绑定', 'menu' => '每食达 → 财务与分润 → 分佣报表（角色绑定）', 'route' => '/admin/meishida/report',
                'summary' => '查看分佣报表与角色收益绑定；配置角色绑定（服务商/团长/分销员等）时按类型/范围校验冲突与重复。',
                'steps' => ['在分佣报表查看汇总与明细（按角色/商户/用户/场景）。', '角色绑定：选择角色类型与用户（名称/手机号/UID 检索），按作用范围（全平台/商户）保存。', '注意冲突/重复检查；服务商/省/市等绑定需符合层级规则，商户级角色与全平台角色不可混用。'],
                'where' => ['每食达 → 财务与分润 → 分佣报表（角色绑定/收益）'],
                'fields' => [['name' => '角色类型', 'desc' => '服务商/团长/分销员等'], ['name' => '作用范围', 'desc' => '全平台或指定商户；按角色校验'], ['name' => '来源', 'desc' => '绑定记录来源，用于追溯']],
                'faq' => [['q' => '绑定保存提示冲突/重复？', 'a' => '同一角色+范围只能有一条生效绑定；请先在列表删除/停用冲突项或换范围。']],
                'related' => ['merchant-owner', 'profit-rule'],
                'ai_entry' => ['kind' => 'base', 'page' => 'role-binding'],
            ],
            'beta-apply' => [
                'label' => '商户入驻审核', 'menu' => '每食达 → 商户与入驻 → 商户入驻审核', 'route' => '/admin/meishida/beta-apply',
                'summary' => '受理商户入驻申请：查看资质材料、通过并开通商户、驳回/退回补件、资料编辑同步商户主档。',
                'steps' => ['按待审核/待补件筛选申请，查看详情与资质材料（执照/许可证等由人工核对）。', '通过：校验通过后开通商户并写入主档；驳回/退回：填写原因，买家/商户端可见。', '已通过申请可编辑资料（仅同步店铺展示/联系人等受保护字段；登录账号/财务/归属不在本页修改）。'],
                'where' => ['每食达 → 商户与入驻 → 商户入驻审核'],
                'fields' => [['name' => '审核状态', 'desc' => '待审核/通过/驳回/退回补件'], ['name' => '资料编辑同步', 'desc' => '已通过申请编辑后同步商户主档，仅同步店铺展示/联系人等字段']],
                'faq' => [['q' => '为什么编辑已通过申请后商户主档没变？', 'a' => '仅部分受保护字段会同步（店铺名/联系人/电话/地址等）；账号/财务/归属/区域不在同步范围，页面会提示已同步字段。']],
                'related' => ['merchant-owner', 'product-audit'],
                'ai_entry' => ['kind' => 'base', 'page' => 'beta-apply'],
            ],
            'product-manage' => [
                'label' => '每食达商品管理（代录/编辑）', 'menu' => '每食达 → 商品 → 每食达商品管理', 'route' => '/admin/meishida/product-manage',
                'summary' => '平台商品管理：列表/筛选/新增代录/编辑（完整或受限）/导出/质量分；表单含 9 分组、四类档位价、提交前检查。',
                'steps' => ['列表按商户/分类/状态筛选；新增代录需先选择归属商户（支持名称/ID 选择器）。', '表单按分组填写；四类档位价（二批/连锁/餐饮门店/食堂）与成本/毛利相关项按提示填写。', '提交前检查：逐项标红/待补汇总，修复后再提交；平台编辑不自动触发复审/下架（以页面提示为准）。', 'AI 助手可给文案/类目/合规/毛利建议（只回填表单，不保存/不提交）；AI 生图候选仅回填图片位，采用前请核对实物与合规。'],
                'where' => ['每食达 → 商品 → 每食达商品管理（新增/编辑）'],
                'fields' => [['name' => '档位价', 'desc' => '四类客户档位价，决定对应买家看到的价格'], ['name' => '质量分', 'desc' => '商品完整度/合规度参考分，用于定位补齐项']],
                'faq' => [['q' => 'AI 建议会直接保存吗？', 'a' => '不会。AI 只给建议/草稿，需你人工采用回填并点保存/提交；AI 生图只给候选图，采用前请核对。']],
                'related' => ['product-import', 'cate', 'product-audit'],
                'ai_entry' => ['kind' => 'base', 'page' => 'product-manage'],
            ],
            'product-audit' => [
                'label' => '商品审核', 'menu' => '每食达 → 商品 → 商品审核', 'route' => '/admin/meishida/product-audit',
                'summary' => '平台商品审核：查看待审核商品与 AI 初审建议（只建议）、依据与风险，人工通过/驳回。',
                'steps' => ['筛选待审核商品，查看商品信息与 AI 初审建议（依据/风险/话术，仅供参考）。', '人工核对图文/资质/价格/类目后，通过或驳回（驳回填写原因）。', 'AI 不自动通过/驳回；如 AI 未启用或失败，会显示规则提示，可人工处理。'],
                'where' => ['每食达 → 商品 → 商品审核'],
                'fields' => [['name' => 'AI 初审建议', 'desc' => '只读建议+依据+风险；最终由人工决定']],
                'faq' => [['q' => 'AI 初审能直接通过吗？', 'a' => '不能。AI 只给建议，必须人工确认后通过/驳回；不自动审核。']],
                'related' => ['product-manage', 'beta-apply'],
                'ai_entry' => ['kind' => 'base', 'page' => 'product-audit'],
            ],
            'notice' => [
                'label' => '公告发布', 'menu' => '每食达 → 营销与推广 → 公告发布', 'route' => '/admin/meishida/notice',
                'summary' => '发布站内公告；AI 可起草/优化公告文案（草稿，人工编辑后发布，不自动发送）。',
                'steps' => ['填写标题、正文、跳转链接（站内路径或空）与发布范围。', '可让 AI 起草/优化文案（草稿仅回填，不自动发布）；发布前人工核对时间、范围、链接与敏感词。', '确认后由人工发布；发布记录可查。'],
                'where' => ['每食达 → 营销与推广 → 公告发布'],
                'fields' => [['name' => '跳转链接', 'desc' => '仅站内路径（以 / 开头）或留空'], ['name' => '发布范围', 'desc' => '面向用户/商户等，以页面选项为准']],
                'faq' => [['q' => 'AI 草稿会自动发吗？', 'a' => '不会。草稿需人工编辑并点击发布；发布前请核对文案、时间、链接与敏感词。']],
                'related' => ['notification'],
                'ai_entry' => ['kind' => 'base', 'page' => 'notice'],
            ],
            'notification' => [
                'label' => '消息配置', 'menu' => '每食达 → 营销与推广 → 通知/消息配置', 'route' => '/admin/meishida/notification',
                'summary' => '配置站内信/公众号模板消息/小程序订阅消息/短信等通知渠道与模板；AI 可解释缺项与渠道影响。',
                'steps' => ['先看各渠道总览与模板配置状态；未配置模板/未启用渠道会提示待处理项。', '按渠道配置模板/开关；短信计费需确认预算与签名模板。', '修改前可让 AI 解释该项影响与缺项（只读建议，不自动保存/发送）。'],
                'where' => ['每食达 → 系统与日志/消息配置（以侧栏菜单为准）'],
                'fields' => [['name' => '站内消息', 'desc' => '站内信/IM 提醒'], ['name' => '公众号模板消息/小程序订阅消息', 'desc' => '需配置模板与启用渠道'], ['name' => '短信', 'desc' => '按条计费，需确认签名/模板']],
                'faq' => [['q' => '通知没发出去？', 'a' => '检查对应渠道是否启用、模板是否配置、接收人是否满足触发条件；短信还需签名/模板审核与余额。']],
                'related' => ['notice'],
                'ai_entry' => ['kind' => 'base', 'page' => 'notification'],
            ],
            'cate' => [
                'label' => '商品分类管理', 'menu' => '每食达 → 商品 → 商品分类管理', 'route' => '/admin/meishida/cate',
                'summary' => '维护商品分类体系 v3（一级 2 位、二级 4 位 code）；导入与商品表单的分类 code 以此为准。',
                'steps' => ['查看一/二级分类 code、名称、启用状态与层级关系。', '新增/编辑分类时保持 code 规则（一级 2 位、二级 4 位且属于对应一级）；停用分类后新商品/导入不可用。'],
                'where' => ['每食达 → 商品 → 商品分类管理'],
                'fields' => [['name' => '分类 code', 'desc' => '一级 2 位数字、二级 4 位数字'], ['name' => '状态', 'desc' => '启用/停用；停用后不可用于导入']],
                'faq' => [['q' => '导入提示分类不存在/停用？', 'a' => '到本页核对分类 code 是否存在且启用，二级必须属于所选一级。']],
                'related' => ['product-import', 'product-manage'],
                'ai_entry' => ['kind' => 'base', 'page' => 'cate'],
            ],
            'oplog' => [
                'label' => '操作日志', 'menu' => '每食达 → 系统与日志 → 操作日志', 'route' => '/admin/meishida/oplog',
                'summary' => '查看后台操作留痕（谁在何时对哪个对象做了什么）；用于审计与问题追溯。',
                'steps' => ['按操作人/模块/动作/时间/对象筛选日志。', '关键操作（审核、提现、归属、规则、导入等）均有日志；排障时提供时间点与对象 ID 便于定位。'],
                'where' => ['每食达 → 系统与日志 → 操作日志'],
                'fields' => [['name' => '动作', 'desc' => '操作类型（审核/保存/导入等）'], ['name' => '对象', 'desc' => '被操作的单据/配置/商品等']],
                'faq' => [['q' => '为什么有操作但日志里没有？', 'a' => '确认筛选条件（时间/模块/操作人）与日志保留范围；部分系统自动任务不会计入后台操作日志。']],
                'related' => ['pay-monitor'],
                'ai_entry' => ['kind' => 'base', 'page' => 'oplog'],
            ],
            'help' => [
                'label' => '后台使用帮助', 'menu' => '各页右下角「运营助手」/页面「?」', 'route' => '',
                'summary' => '帮你找功能、解释页面字段、说明操作步骤与常见问题；涉及审核/提现/改价/补单等操作只给建议，不自动执行。',
                'steps' => ['直接描述你要做的事（如「售后怎么审核」「规则集为什么保存不了」「导入失败行怎么修」）。', '也可以带上当前页面，助手会按页面给出步骤、去哪找、字段解释与教程深链。', '涉及审核/资金/规则变更：按指引人工在对应页面操作并确认；AI 不会自动保存/审核/提现/改价/补单。'],
                'where' => ['任意后台页右下角 → 运营助手', '各页「?」帮助入口'],
                'fields' => [],
                'faq' => self::globalFaq(),
                'related' => ['after-sale', 'settlement', 'profit-rule-set', 'product-import', 'pay-monitor'],
                'ai_entry' => ['kind' => 'help'],
            ],
        ];
    }

    /** 全局常见问题（帮助/未知页面/未命中时使用） */
    public static function globalFaq(): array
    {
        return [
            ['q' => '找不到某个功能入口？', 'a' => '左侧菜单按业务域分组（商品 / 商户与入驻 / 履约与售后 / 财务与分润 / 营销与推广 / 系统与日志）；部分页面（如支付监控/支付对账）如未在侧栏显示，可请超管授予对应权限节点后 URL 直达。'],
            ['q' => '保存/提交失败怎么办？', 'a' => '先看页面逐项标红与错误提示；确认字段/分类/金额/权限；仍失败请保留时间点、操作页面与提示信息（或 trace_id）联系平台管理员/研发，不要重复提交。'],
            ['q' => 'AI 建议能直接采用吗？', 'a' => 'AI 只给只读建议/草稿：采用后仅回填页面输入框，仍需你人工核对并点保存/提交；AI 不会自动审核、提现、改价、补单、发通知或改规则。'],
            ['q' => '为什么审核通过后还没生效？', 'a' => '不同业务生效点不同：提现需审核通过后再打款；买家认证通过即写客户类型；推广员通过即开通资格；分润规则/规则集可能需审核/发布后才生效；支付补单需人工触发「重查补单」。'],
            ['q' => '导入失败行怎么修？', 'a' => '到「商品批量导入」看预校验逐行原因：失败行不能导入；可打开「AI 导入纠错」查看中文原因、自动修正项与需人工处理项，并下载修正示例 CSV 后重新上传预校验。'],
            ['q' => '数据对不上怎么排查？', 'a' => '支付类：先看「支付监控」告警/回调失败原因，再看「支付对账」差异；分润类：看分润对账健康/告警与快照；均为只读诊断，涉及补单/退款/改账需人工按流程处理。'],
        ];
    }

    // ================================================================ 页面解析

    /** 从 page/route/question 解析页面键（未收录返回 generic/help） */
    public static function resolvePage(string $page, string $route, string $question = ''): array
    {
        $catalog = self::catalog();
        $candidates = [];
        foreach ([$page, $route] as $raw) {
            $raw = trim((string)$raw);
            if ($raw === '') continue;
            $norm = AiExtTaskRegistry::normalizePage($raw);
            if ($norm !== '') $candidates[] = $norm;
            // route 形如 /admin/meishida/xxx/yyy → 再尝试前缀
            $clean = strtolower((string)preg_replace('/[?#].*$/', '', $raw));
            $clean = trim((string)preg_replace('#^/?(?:sys/)?(?:admin/)?#', '', $clean), '/');
            $clean = (string)preg_replace('#^meishida/#', '', $clean);
            if ($clean !== '') $candidates[] = $clean;
        }
        foreach ($candidates as $c) {
            if (isset($catalog[$c])) return ['page' => $c, 'entry' => $catalog[$c], 'generic' => false];
            // 前缀匹配（如 product-manage/create → product-manage；profit-rule-set/edit → profit-rule-set-edit）
            $best = '';
            foreach ($catalog as $k => $_) {
                if ($k !== 'help' && strpos($c, $k) === 0 && strlen($k) > strlen($best)) $best = $k;
            }
            if ($best !== '') return ['page' => $best, 'entry' => $catalog[$best], 'generic' => false];
        }
        // 仅凭问题推断页面
        if ($question !== '') {
            $map = [
                '售后' => 'after-sale', '退款' => 'after-sale', '理赔' => 'after-sale',
                '提现' => 'settlement', '打款' => 'settlement', '结算' => 'settlement',
                '买家认证' => 'buyer-auth', '采购资质' => 'buyer-auth', '客户类型' => 'buyer-auth', '定档' => 'buyer-auth',
                '推广员' => 'promoter-apply', '推广风控' => 'promoter', '奖励冻结' => 'promoter',
                '分润规则集' => 'profit-rule-set', '规则集' => 'profit-rule-set', '段比例' => 'profit-rule-set',
                '分润规则' => 'profit-rule', '比例' => 'profit-rule',
                '导入' => 'product-import', '批量导入' => 'product-import',
                '支付监控' => 'pay-monitor', '回调' => 'pay-monitor', '补单' => 'pay-monitor',
                '对账' => 'pay-recon', '差异' => 'pay-recon',
                '分润异常' => 'profit-recon', '负毛利' => 'profit-recon', '快照' => 'profit-recon',
                '佣金设置' => 'commission', '参数' => 'commission',
                '归属' => 'merchant-owner', '角色绑定' => 'role-binding',
                '入驻' => 'beta-apply', '代录' => 'product-manage', '商品管理' => 'product-manage',
                '商品审核' => 'product-audit', '公告' => 'notice', '通知' => 'notification',
                '分类' => 'cate', '操作日志' => 'oplog',
            ];
            foreach ($map as $kw => $pg) {
                if (mb_strpos($question, $kw) !== false && isset($catalog[$pg])) {
                    return ['page' => $pg, 'entry' => $catalog[$pg], 'generic' => false];
                }
            }
        }
        return ['page' => 'generic', 'entry' => self::genericEntry(), 'generic' => true];
    }

    public static function genericEntry(): array
    {
        return [
            'label' => '后台通用帮助', 'menu' => '左侧菜单 / 页面内入口', 'route' => '',
            'summary' => '帮你找功能、解释页面、说明操作步骤与常见问题；审核/资金/规则类操作只给建议，不自动执行。',
            'steps' => ['先看左侧菜单是否在对应业务域（商品/商户与入驻/履约与售后/财务与分润/营销与推广/系统与日志）。', '在本页直接描述需求或粘贴报错信息（不要带手机号/证件/链接）；助手会给出步骤与排查方向。', '需要执行审核/提现/改价/补单/改规则时，按指引在对应页面人工操作并确认。'],
            'where' => ['左侧菜单 → 对应业务域', '页面右下角「运营助手」/各页「?」帮助', '权限不足时联系平台超管分配角色/节点'],
            'fields' => [],
            'faq' => self::globalFaq(),
            'related' => ['help', 'after-sale', 'settlement', 'profit-rule-set', 'product-import', 'pay-monitor'],
            'ai_entry' => ['kind' => 'help'],
        ];
    }

    public static function tutorialFor(array $entry, string $question = ''): array
    {
        $q = (string)($entry['label'] ?? '后台操作');
        if ($q === '后台通用帮助' || $q === '后台使用帮助') {
            $q = $question !== '' ? mb_substr($question, 0, 20) : '后台操作';
        }
        $q = str_replace(['（', '）', '(', ')', '·', '→'], ' ', $q);
        $q = trim((string)preg_replace('/\s+/u', ' ', $q));
        return [
            'label' => '打开教程站搜索「' . $q . '」',
            'url' => self::TUT_BASE . rawurlencode($q),
            'note' => self::TUT_NOTE,
        ];
    }

    // ================================================================ facts

    /**
     * @param array $req ['page'=>string,'route'=>string,'question'=>string,'error'=>string]
     * @return array
     */
    public static function helpFacts(array $req): array
    {
        $pageRaw = (string)($req['page'] ?? '');
        $routeRaw = (string)($req['route'] ?? '');
        $question = AdminExtRules::s((string)($req['question'] ?? ''), 200);
        $error = AdminExtRules::safeText((string)($req['error'] ?? ''), self::MAX_ERROR);
        if ($question !== '' && AiPiiGuard::scanPii($question)) {
            throw new AiExtException('问题中请勿包含手机号、证件号、链接、微信号等敏感信息', 400, 'bad_input');
        }
        $res = self::resolvePage($pageRaw, $routeRaw, $question);
        $entry = $res['entry'];
        $pageKey = $res['page'];
        $related = [];
        $catalog = self::catalog();
        foreach ((array)($entry['related'] ?? []) as $rk) {
            if (isset($catalog[$rk]) && $rk !== $pageKey) {
                $related[] = ['page' => $rk, 'label' => (string)$catalog[$rk]['label']];
                if (count($related) >= 4) break;
            }
        }
        $tut = self::tutorialFor($entry, $question);
        return [
            'task' => 'admin.help',
            'domain' => 'help',
            'page' => $pageKey,
            'topic' => '页面帮助：' . (string)$entry['label'],
            'page_label' => (string)$entry['label'],
            'is_generic' => (bool)$res['generic'],
            'menu' => (string)($entry['menu'] ?? ''),
            'route' => (string)($entry['route'] ?? ''),
            'question' => $question,
            'error' => $error,
            'catalog' => [
                'summary' => (string)($entry['summary'] ?? ''),
                'steps' => array_values((array)($entry['steps'] ?? [])),
                'where' => array_values((array)($entry['where'] ?? [])),
                'fields' => array_values((array)($entry['fields'] ?? [])),
                'faq' => array_values((array)($entry['faq'] ?? [])),
                'related' => $related,
                'tutorial' => $tut,
            ],
            'global_faq' => self::globalFaq(),
            'ai_entry' => (array)($entry['ai_entry'] ?? ['kind' => 'help']),
            'suggested_questions' => self::suggestedQuestions($pageKey, $entry),
        ];
    }

    private static function suggestedQuestions(string $pageKey, array $entry): array
    {
        $out = [];
        foreach (array_slice((array)($entry['faq'] ?? []), 0, 3) as $f) {
            if (isset($f['q'])) $out[] = (string)$f['q'];
        }
        if (!$out) {
            $out = ['这页怎么操作？', '保存失败怎么办？', '去哪找相关功能？'];
        }
        return array_values(array_unique($out));
    }

    // ================================================================ 降级/摘要

    public static function fallback(array $facts, string $mode = 'explain'): array
    {
        $cat = (array)($facts['catalog'] ?? []);
        $question = (string)($facts['question'] ?? '');
        $error = (string)($facts['error'] ?? '');
        $label = (string)($facts['page_label'] ?? '后台');
        $items = [];
        if ($error !== '') {
            $items[] = [
                'title' => '报错排查',
                'detail' => AdminExtRules::s('页面提示：' . $error, 120),
                'suggestion' => '先按提示检查对应字段/权限/状态；仍失败保留时间点与提示信息联系管理员',
                'confidence' => 0.6,
            ];
        }
        if ($question !== '') {
            $matched = self::matchFaq($question, (array)($cat['faq'] ?? []), (array)($facts['global_faq'] ?? []));
            foreach ($matched as $m) {
                $items[] = [
                    'title' => AdminExtRules::s('问：' . (string)$m['q'], 30),
                    'detail' => AdminExtRules::s((string)$m['a'], 120),
                    'suggestion' => '如仍未解决，可补充页面/报错信息再问，或联系平台管理员',
                    'confidence' => 0.6,
                ];
            }
            if (!$items) {
                $items[] = [
                    'title' => '问题已收到（AI 暂不可用）',
                    'detail' => AdminExtRules::s('已为你展示「' . $label . '」的内置操作步骤与常见问题；可先按步骤操作。', 120),
                    'suggestion' => '请按右侧步骤/字段说明核对；必要时联系平台管理员',
                    'confidence' => 0.55,
                ];
            }
        } else {
            $items[] = [
                'title' => '页面指引',
                'detail' => AdminExtRules::s((string)($cat['summary'] ?? '已为你整理页面操作步骤与常见问题。'), 120),
                'suggestion' => '先按操作步骤处理；如遇到报错可补充提示信息再问',
                'confidence' => 0.65,
            ];
        }
        return ['summary' => self::summary($facts), 'items' => array_slice($items, 0, 6), 'risks' => [], 'draft' => null];
    }

    /** 简单关键词匹配 FAQ（降级/兜底用） */
    public static function matchFaq(string $question, array $faq, array $globalFaq): array
    {
        $out = [];
        $seen = [];
        $all = array_merge($faq, $globalFaq);
        $q = mb_strtolower($question);
        $tokens = ['怎么', '如何', '为什么', '在哪', '哪里', '找不到', '失败', '不能', '无法', '没有', '没生效', '没变', '不够', '怎么填', '怎么修', '多久', '能不能', '可以吗', '怎么办'];
        $isAsk = false;
        foreach ($tokens as $t) {
            if (mb_strpos($q, $t) !== false) { $isAsk = true; break; }
        }
        // 关键词命中：问题与 FAQ 问句/答案中的中文片段（按 2 字滑窗粗略匹配）
        $scored = [];
        foreach ($all as $f) {
            if (!isset($f['q'], $f['a'])) continue;
            $text = (string)$f['q'] . ' ' . (string)$f['a'];
            $score = 0;
            $qClean = preg_replace('/[^\x{4e00}-\x{9fa5}A-Za-z0-9]/u', '', $q);
            $len = mb_strlen((string)$qClean);
            for ($i = 0; $i + 2 <= $len; $i++) {
                $piece = mb_substr((string)$qClean, $i, 2);
                if ($piece !== '' && mb_strpos($text, $piece) !== false) $score++;
            }
            $scored[] = ['score' => $score, 'f' => $f];
        }
        usort($scored, function ($a, $b) { return $b['score'] <=> $a['score']; });
        foreach ($scored as $s) {
            if ($s['score'] <= 0 && !$isAsk) continue;
            $f = $s['f'];
            $k = (string)$f['q'];
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            $out[] = $f;
            if (count($out) >= 3) break;
        }
        if (!$out && $isAsk) {
            foreach (array_slice($all, 0, 2) as $f) $out[] = $f;
        }
        return $out;
    }

    public static function summary(array $facts): string
    {
        $label = (string)($facts['page_label'] ?? '后台');
        $question = (string)($facts['question'] ?? '');
        if ($question !== '') {
            return AdminExtRules::s('页面帮助「' . $label . '」：已按内置指引回答「' . $question . '」（AI 仅提供操作说明，不自动执行审核/提现/改价/补单）', 160);
        }
        return AdminExtRules::s('页面帮助「' . $label . '」：已整理操作步骤、入口位置、字段解释与常见问题（AI 仅提供操作说明，不自动执行审核/提现/改价/补单）', 160);
    }
}
