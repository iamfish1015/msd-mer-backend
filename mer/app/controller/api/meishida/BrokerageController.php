<?php
// +----------------------------------------------------------------------
// | 每食达二开：G6 业务员佣金看板（D-519）
// | 路由：/api/meishida/brokerage/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaBrokerageRepository;
use app\common\repositories\meishida\MeishidaWithdrawRepository;
use app\common\repositories\meishida\ProfitRuleRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class BrokerageController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaBrokerageRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function summary()
    {
        $uid = (int)$this->request->uid();
        $month = trim((string)$this->request->param('month', ''));
        return app('json')->success($this->repository->dashboard($uid, 0, $month));
    }

    public function records()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['settle_month', 'status']);
        $where['staff_uid'] = (int)$this->request->uid();
        return app('json')->success($this->repository->records($where, $page, $limit));
    }

    /**
     * 现行佣金/分润口径（只读，供小程序佣金中心文案与规则展示）
     *
     * 口径来源（不硬编码）：
     *   1) 分润规则：ProfitRuleRepository::resolve() —— 与结算引擎同源，
     *      优先级 商品SKU > 商品 > 商户 > 平台全局 > 系统默认，返回当期生效规则与角色分配项；
     *   2) 提现配置：MeishidaWithdrawRepository::configForUser() —— 与 /api/meishida/withdraw/config 同源，
     *      不设门槛 / 1% 手续费 / 0 税费 / 7×24 不限次 / 人工审核 24h 内到账。
     *
     * 已废除的 G6 旧口径（实付×3%、确认收货后按自然月、每周提现 1 次）不得再从这里或页面出现。
     *
     * @return \think\response\Json
     */
    public function config()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        $productId = (int)$this->request->param('product_id', 0);
        $skuUnique = trim((string)$this->request->param('sku_unique', ''));

        $rule = app()->make(ProfitRuleRepository::class)->resolve($merId, $productId, $skuUnique);
        $sourceTexts = [
            'sku' => '商品规格规则',
            'product' => '商品规则',
            'merchant' => '商户规则',
            'platform' => '平台规则',
            'default' => '系统默认规则',
        ];
        $items = [];
        $salesman = null;
        foreach ($rule['items'] as $item) {
            $rateType = (int)$item['rate_type'];
            $valueText = $rateType === 1
                ? (rtrim(rtrim(number_format((float)$item['value'], 2, '.', ''), '0'), '.') . '%')
                : ('¥' . number_format((float)$item['value'], 2, '.', ''));
            $row = [
                'role_key' => (string)$item['role_key'],
                'role_name' => (string)$item['role_name'],
                'rate_type' => $rateType,
                'value' => $item['value'],
                'value_text' => $valueText,
            ];
            // 2026-12-25 敏感信息收口：本接口只服务小程序分销中心（分销员视角），
            // 仅下发 salesman（分销员本人分成）一项，不再向分销员下发平台/区域等其它角色分成项。
            if ($row['role_key'] !== 'salesman') {
                continue;
            }
            $items[] = $row;
            if ($salesman === null) {
                $salesman = $row;
            }
        }

        // 提现配置与提现接口同源（weekly_limit=0 即不限次数，禁止再写死「每周 1 次」）
        $withdraw = app()->make(MeishidaWithdrawRepository::class)->configForUser((int)$this->request->uid());
        $weeklyLimit = (int)($withdraw['weekly_limit'] ?? 0);

        // 角色4 P1-2（2026-12-12）：「分销员/推广员」关系口径统一由后端下发，页面不得再出现「推广员可直接升级」
        // 口径来源：DistributorApplyRepository 类注释（两种独立角色，本功能不从推广员升级）+ 27 号文档待统一项
        $uid = (int)$this->request->uid();
        $identity = $this->identityStatus($uid);

        return app('json')->success([
            'mode' => 'profit_share',
            'mode_text' => '按可分利润分成',
            // 2026-12-25 敏感信息收口：不向分销员下发平台内部结算公式
            'basis_text' => '佣金按订单可分利润 × 分销员分成比例计算，实际以订单成交时命中的规则为准',
            'role_relation' => [
                'independent' => true,
                'promoter_to_distributor_auto_upgrade' => false,
                'text' => '推广员与分销员是两种独立角色：推广员拉新拿推广奖励，分销员卖货拿订单分润；推广员不自动升级为分销员，需单独提交分销员申请并由平台审核。',
            ],
            'identity' => $identity,
            'rule' => [
                'rule_id' => (int)$rule['rule_id'],
                // 2026-12-25 敏感信息收口：规则名/来源不再带平台分成比例字样
                'rule_name' => '当期分销员佣金规则',
                'source' => (string)$rule['source'],
                'source_text' => '',
                'mer_id' => $merId,
                'product_id' => $productId,
                'items' => $items,
            ],
            'salesman' => [
                'configured' => $salesman !== null,
                'item' => $salesman,
                'text' => $salesman
                    ? ('按当期规则：' . $salesman['role_name'] . ' ' . ($salesman['rate_type'] === 1 ? '可分利润 × ' : '每单 ') . $salesman['value_text'])
                    : '当期通用规则未配置分销员分成比例，实际以订单命中规则为准',
            ],
            'settle' => [
                'cycle_text' => '分润按结算批次确认入账，提现以已入账金额为准；结算周期以平台当期批次安排为准',
                'revert_text' => '退款 / 售后订单按分润规则冲回',
            ],
            'withdraw' => [
                'min_amount' => $withdraw['min_amount'],
                'max_amount' => $withdraw['max_amount'],
                'fee_rate' => $withdraw['fee_rate'],
                'fee_percent' => $withdraw['fee_percent'],
                'tax_rate' => $withdraw['tax_rate'],
                'weekly_limit' => $weeklyLimit,
                'weekly_limit_text' => $weeklyLimit > 0 ? ('每周可提现 ' . $weeklyLimit . ' 次') : '不限次数（7×24 随时提交）',
                'pay_channel' => $withdraw['pay_channel'],
                'arrival_desc' => $withdraw['arrival_desc'],
                'rule_desc' => $withdraw['rule_desc'],
            ],
        ]);
    }

    /**
     * 当前用户的分销员/推广员资格（供页面控制入口显隐，不再「审核前后常驻」）
     * 只读；表/列缺失或查询异常时降级返回 false，不影响口径展示。
     */
    private function identityStatus(int $uid): array
    {
        $out = [
            'distributor_opened' => false,
            'distributor_apply_status' => -1,
            'distributor_apply_status_text' => '未申请',
            'promoter_opened' => false,
        ];
        if ($uid <= 0) return $out;
        try {
            $opened = Db::name('meishida_role_binding')->where('uid', $uid)
                ->whereIn('role_key', ['salesman', 'distributor'])
                ->where('status', 1)->where('is_del', 0)->count() > 0;
            $out['distributor_opened'] = $opened;
            $apply = Db::name('meishida_distributor_apply')->where('uid', $uid)
                ->order('id desc')->field('status')->find();
            if ($apply) {
                $status = (int)$apply['status'];
                $out['distributor_apply_status'] = $status;
                $out['distributor_apply_status_text'] = [0 => '审核中', 1 => '已通过', 2 => '已驳回'][$status] ?? '未知';
            }
        } catch (\Throwable $e) {
        }
        try {
            $out['promoter_opened'] = Db::name('meishida_promoter')->where('uid', $uid)
                ->where('status', 1)->count() > 0;
        } catch (\Throwable $e) {
        }
        return $out;
    }
}
