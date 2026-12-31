<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端权限判定（9 域 63 码，来源 V5.2 方案 §二 码表）
// |   2026-12-18 追加 2 码（商品安全删除）：product.manage.delete（可授予）
// |   / product.manage.purge（红线，仅超管）——见 CATALOG ③ 与 RED_LINE_CODES。
// |   2026-12-31：新增 profit.assign.audit（分润设置审核通过/驳回，可授予）；
// |     业务码 merchant.subject.edit / merchant.offline / profit.rule.edit / profit.settle.audit 移出红线，
// |     并按 BUSINESS_FULL_ROLE_IDS 对每食达运营(21)/运营管理(22)/运营管理（除系统/账号设置）(26) 开放全部非系统业务码。
// +----------------------------------------------------------------------
// | 为什么要有这一层：
// |   现有 /sys 的鉴权是「路由 name ↔ eb_system_menu 字典」，新端 /v6/api 不复用那条判定链
// |   （旧链对未登记节点 fail-open，且与 EB 菜单耦合）。V6 用「权限码 + fail-closed」：
// |   码集由 eb_system_role.rules → 菜单节点 → 路由 → 码 映射得到，映射表就是下面的 ROUTE_CODE_RULES。
// | 判定：level=0（超管）→ 全部码（含红线）；level≥1 → 码 ∈ 角色映射码集；红线码永远不给非超管。
// | 不新增表、不写库；映射表是代码常量，改映射随版本走（演练已按 role21/role22 真实 rules 校验）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use think\facade\Db;

class V6PlatformPermService
{
    /** 码表：code => 中文名（54 码 / 9 域；与 V5.2《04-权限与菜单解耦方案》§2.2 一一对应） */
    public const CATALOG = [
        // ① 工作台 workbench（4）
        'workbench.view' => '看工作台首页',
        'workbench.stat.view' => '看经营数字（GMV/单量）',
        'todo.view' => '看待办',
        'todo.handle' => '处理待办',
        // 支付监控（2026-12-27）：待处理告警查看 / 处理（标记恢复·忽略·重查补单）
        'pay.monitor.view' => '看支付监控与告警',
        'pay.monitor.handle' => '处理支付告警（标记/重查补单）',
        // ② 订单 order（6）
        'order.view' => '看订单列表（含金额）',
        'order.detail.view' => '看订单详情（含收货信息）',
        'order.price.edit' => '订单改价',
        'order.refund.audit' => '退款/售后审核',
        'order.remark.edit' => '订单备注',
        'order.export' => '导出订单',
        // 订单删除（2026-12-27）：软删除（仅终态订单可删，写审计）
        'order.delete' => '删除订单（软删除）',
        // ③ 商品 product（9）
        'product.audit.view' => '看商品审核队列',
        'product.audit.decide' => '商品审核通过/驳回',
        'product.manage.view' => '看商品库',
        'product.manage.edit' => '编辑商品',
        'product.shelf' => '上下架/提交审核',
        'product.cost.view' => '看成本价/毛利',
        'product.import' => '批量导入/采集',
        // AI 内容巡检（2026-12-20）：看巡检列表与手动触发
        'product.content.view' => '看 AI 内容巡检',
        // 2026-12-18 追加：安全删除（软删进回收站，可授予）/ 彻底删除（红线，仅超管）
        'product.manage.delete' => '删除商品（进回收站，可恢复）',
        'product.manage.purge' => '彻底删除商品（仅超管）',
        // ④ 商户 merchant（7）
        'merchant.apply.view' => '看入驻申请',
        'merchant.apply.audit' => '入驻审核',
        'merchant.list.view' => '看商户列表',
        'merchant.detail.view' => '看商户详情',
        'merchant.buyer.auth.audit' => '买家认证审核',
        'merchant.subject.edit' => '改商户主体资料',
        'merchant.offline' => '商户下线/停业',
        // ⑤ 分润财务 profit（8）
        'profit.view' => '看分润总览',
        'profit.rule.view' => '看分润规则/合作线',
        'profit.rule.edit' => '设/改分润比例与规则',
        'profit.change.audit' => '审批分润变更单（调幅 ≤10 个百分点）',
        'profit.snapshot.view' => '看分润快照',
        'profit.bill.view' => '看分润账单',
        'profit.settle.view' => '看结算/提现单',
        'profit.settle.audit' => '提现/打款审核',
        'profit.assign.audit' => '审核分润设置（通过/驳回）',
        // ⑥ 履约 fulfill（6）
        'fulfill.board.view' => '看履约看板',
        'fulfill.batch.edit' => '批次/交接编辑',
        'fulfill.print' => '打单/补打',
        'fulfill.track.write' => '写配送轨迹',
        'fulfill.exception.handle' => '异常处理',
        'fulfill.delivery.config' => '配送规则/自配送配置',
        // ⑦ 客服消息 kefu（5）
        'kefu.view' => '看客服会话',
        'kefu.reply' => '回复买家',
        'kefu.merchant.monitor' => '看商户客服队列',
        'notice.view' => '看站内通知',
        'notice.edit' => '发公告/通知',
        // ⑧ 市场运营 market（7）
        'market.hall.view' => '看采购大厅',
        'market.hall.manage' => '管理采购大厅',
        'market.supply.audit' => '采购供应审核',
        'market.distributor.audit' => '分销员申请审核',
        'market.ad.edit' => '广告位/公告位',
        'market.sample.edit' => '拿样活动',
        'market.activity.edit' => '限购/促销活动',
        // ⑨ 系统 sys（6）
        'sys.log.view' => '看操作日志',
        'sys.config.view' => '看系统配置（只读）',
        'sys.admin.view' => '看账号与权限',
        'sys.admin.edit' => '新增/改/停用平台账号',
        'sys.role.edit' => '改角色与码集',
        'sys.config.edit' => '改系统配置（支付/微信/短信）',
    ];

    /**
     * 红线 4 码：永不授予非超管（写进角色映射也拒绝）。
     * 2026-12-31 老板口径：业务码 merchant.subject.edit / merchant.offline / profit.rule.edit / profit.settle.audit
     * 移出红线、改为可按角色授予；「分润设置审核通过/驳回」拆出独立非红线码 profit.assign.audit。
     * 仍只给超管：系统/账号/配置三条 + 彻底删除商品。
     */
    public const RED_LINE_CODES = [
        'sys.admin.edit',
        'sys.role.edit',
        'sys.config.edit',
        // 彻底删除商品（不可恢复的墓碑操作）：只给超管，任何角色授予都被拒绝
        'product.manage.purge',
    ];

    /**
     * 业务全权角色（2026-12-31 老板拍板）：每食达运营(21) / 运营管理(22) / 运营管理（除系统/账号设置）(26)。
     * 这些角色在原有「菜单节点 → 码」映射之外，追加全部「非系统域（sys.*）、非红线」的权限码，
     * 可完整操作平台分润、分销等业务关键功能；系统域（账号/角色/配置）与红线码仍只给 level=0 超管。
     */
    public const BUSINESS_FULL_ROLE_IDS = [21, 22, 26];

    /**
     * 菜单节点 route → 权限码 映射（按真实 role21/role22 rules 校验过）。
     * 每条规则：正则（对 eb_system_menu.route 不区分大小写）=> 命中后授予的码。
     * 未命中任何规则的 route 不授予任何码（fail-closed；宁少不多）。
     */
    public const ROUTE_CODE_RULES = [
        // 工作台 / 待办
        '#workbench#i' => ['workbench.view', 'todo.view'],
        '#statistic#i' => ['workbench.stat.view'],
        '#^/meishida$#' => ['workbench.view'],
        // V6 工作台页（菜单 12303 /meishida/workbench）＋待办节点（12304/12305 meishida/todo/*）
        '#meishida/(workbench|todo)#i' => ['workbench.view', 'todo.view', 'todo.handle'],
        // 商品审核 / 商品库
        '#meishida/product/audit#i' => ['product.audit.view'],
        '#meishida/product/audit/(decide|batch|switch)#i' => ['product.audit.decide'],
        '#meishida/product/manage#i' => ['product.manage.view', 'product.cost.view'],
        '#systemStoreProduct#i' => ['product.manage.view', 'product.manage.edit'],
        '#^/product/#i' => ['product.manage.view'],
        // V6 商品中心页（12330 /meishida/product-center，含 12320 待审核 / 12387 质量体检）＝上下架按钮
        '#meishida/product-center#i' => ['product.manage.view', 'product.shelf'],
        // 批量导入页（12340 /meishida/product-import）＋节点 12003 commit / 12004 validate
        '#meishida/product-import#i' => ['product.manage.view', 'product.import'],
        // AI 内容巡检页（菜单 route = /meishida/content-review）＝巡检列表/手动触发
        '#meishida/content-review#i' => ['product.content.view'],
        // 商品安全删除（2026-12-18）：菜单节点 route = meishida/product-manage/delete
        // （部署单 sql/02 会按 route 动态插入该节点；授予该节点 = 授予 product.manage.delete）
        // 注意：product.manage.purge 不在任何映射里 —— 红线码永不授予非超管。
        '#meishida/product-manage/(delete|recycle)#i' => ['product.manage.delete'],
        // 旧商品库上下架按钮（8349 systemStoreProductSwitchStatus / 9032 systemStoreProductSwitchBatchStatus 等）
        '#systemStoreProductSwitch#i' => ['product.shelf'],
        // 订单 / 售后
        '#systemOrderLst|systemOrderStat|systemOrderExpress|^/order/list#i' => ['order.view', 'order.detail.view'],
        '#meishidaAfterSale|^/meishida/after-sale#i' => ['order.refund.audit'],
        // 订单页＝按钮（菜单 541 /order/list 订单管理；备注/改价在详情与批量条上）
        '#(^/order/list|systemOrderLst)#i' => ['order.price.edit', 'order.remark.edit'],
        // 订单导出按钮（8315 systemOrderExcel / 8322 systemRefundOrderExcel）
        '#(^/order/list|systemOrderLst|systemOrderExcel|systemRefundOrderExcel)#i' => ['order.export'],
        // 订单删除（2026-12-27）：菜单节点 route = meishida/order-list/delete（订单管理 541 下）
        '#meishida/order-list/delete#i' => ['order.delete'],
        // 商户
        '#systemMerchantLst|systemMerchantCount|^/merchant/list#i' => ['merchant.list.view', 'merchant.detail.view'],
        '#systemMerchantCreate|systemMerchantUpdate#i' => ['merchant.list.view'],
        '#beta-apply|BetaApply#i' => ['merchant.apply.view', 'merchant.apply.audit'],
        '#buyer-auth|BuyerAuth#i' => ['merchant.buyer.auth.audit'],
        // 客服 / 通知
        '#kefu#i' => ['kefu.view', 'kefu.reply', 'kefu.merchant.monitor'],
        '#notice#i' => ['notice.view'],
        // 公告发布页（10384 /meishida/notice）＋创建/保存节点（12015/12016）
        '#(meishida/notice|notice/(create|save|publish))#i' => ['notice.view', 'notice.edit'],
        // 分润财务（只给查看类；红线不映射）；排除变更单审批专属节点 msdProfitChangeAudit（避免顺带授予账单/总览）
        '#(Profit|profit)(?!ChangeAudit)#i' => ['profit.view', 'profit.bill.view'],
        '#profit-rule|ProfitRule|msdProfitV2Rule#i' => ['profit.rule.view'],
        // 分润变更单审批（2026-12-25：运营可审调幅 ≤10 个百分点的变更单；专属节点 msdProfitChangeAudit，由超管在角色里勾选授权）
        '#msdProfitChangeAudit#i' => ['profit.change.audit'],
        '#profit-snapshot|Snapshot#i' => ['profit.snapshot.view'],
        '#settle|withdraw|Withdraw#i' => ['profit.settle.view'],
        // 履约
        '#logistics|Logistics|delivery-ledger|group-delivery#i' => ['fulfill.board.view', 'fulfill.print'],
        // 到团对账与异常页（10593 /meishida/group-delivery）＝批次/交接编辑＋异常处理入口
        '#group-delivery#i' => ['fulfill.board.view', 'fulfill.batch.edit', 'fulfill.exception.handle'],
        // 配送台账页（10409 /meishida/delivery-ledger）＝批次/交接编辑
        '#delivery-ledger#i' => ['fulfill.board.view', 'fulfill.batch.edit'],
        // 异常处理按钮节点（12147~12151 meishida/group-delivery/exception/*）
        '#group-delivery/exception#i' => ['fulfill.exception.handle'],
        // 配送监控页（10589 /meishida/delivery-monitor）：平台写配送轨迹入口
        '#delivery-monitor#i' => ['fulfill.board.view', 'fulfill.track.write'],
        // 同城配送规则页（10401 /meishida/city-delivery-rule）＋配送配置页（5124 /delivery_config）
        '#(city-delivery-rule|^/delivery_config)#i' => ['fulfill.delivery.config'],
        // 市场
        '#market|Market#i' => ['market.hall.view'],
        '#sample|Sample#i' => ['market.sample.edit'],
        // 采购大厅管理页（10592 /meishida/market-manage）
        '#meishida/market-manage#i' => ['market.hall.view', 'market.hall.manage'],
        // 采购供应审核页（10591 /meishida/market-supply）
        '#meishida/market-supply#i' => ['market.hall.view', 'market.supply.audit'],
        // 分销员申请页（10606 /meishida/distributorApply）＋审核/列表节点（12232/12233）
        '#meishida/distributorApply#i' => ['market.hall.view', 'market.distributor.audit'],
        // 广告位页（10391 /meishida/ad）＋广告按钮节点（12036~12039）
        '#meishida/ad#i' => ['market.ad.edit'],
        // 商家限购页（10390 /meishida/limit）＋限购按钮节点（12033~12035）；平台优惠券页（1657/1658 /marketing/platform_coupon）
        '#(meishida/limit|marketing/platform_coupon)#i' => ['market.activity.edit'],
        // 系统
        '#systemLog|OperationLog|operate-log#i' => ['sys.log.view'],
        '#systemConfig|sys/config#i' => ['sys.config.view'],
        '#systemAdmin|OpsStaff|sys/admin#i' => ['sys.admin.view'],
        // 配置分类页（35 /config/classify）＋配置管理页（36 /config/setting）＋配置按钮节点（configSave/configClassify/configSetting）
        '#(^/config/(classify|setting)|configSave|configClassify|configSetting)#i' => ['sys.config.view'],
        // V6 操作日志页（10392 /meishida/oplog，role21/role22 rules 已有该页但无映射 → 同病附带修正）
        '#meishida/oplog#i' => ['sys.log.view'],
        // 支付监控（菜单 12561 /meishida/pay-monitor 及 12194~12198 子权限节点）
        '#meishida/pay-monitor#i' => ['pay.monitor.view', 'pay.monitor.handle'],
    ];

    /** 超管：全部码 */
    public function allCodes(): array
    {
        return array_keys(self::CATALOG);
    }

    public static function isSuper(array $admin): bool
    {
        return (int)($admin['level'] ?? 1) === 0;
    }

    /** 该管理员可用的码集（超管=全量；否则由 rules→菜单→映射得出） */
    public function codesForAdmin(array $admin): array
    {
        if (self::isSuper($admin)) {
            return $this->allCodes();
        }
        $roles = array_values(array_filter(array_map('intval', V6Support::toArray($admin['roles'] ?? ''))));
        if (!$roles) {
            return [];
        }
        $menuIds = [];
        try {
            $rules = Db::name('system_role')->whereIn('role_id', $roles)->column('rules');
            foreach ((array)$rules as $rs) {
                foreach (V6Support::toArray($rs) as $id) {
                    $menuIds[(int)$id] = true;
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        if (!$menuIds) {
            return [];
        }
        $routes = [];
        $chunks = array_chunk(array_keys($menuIds), 500);
        foreach ($chunks as $chunk) {
            try {
                $rows = Db::name('system_menu')->whereIn('menu_id', $chunk)->field('route')->select()->toArray();
            } catch (\Throwable $e) {
                return [];
            }
            foreach ($rows as $r) {
                $rt = trim((string)($r['route'] ?? ''));
                if ($rt !== '') $routes[$rt] = true;
            }
        }
        $codes = [];
        foreach (array_keys($routes) as $route) {
            foreach (self::ROUTE_CODE_RULES as $pattern => $granted) {
                if (preg_match($pattern, $route)) {
                    foreach ($granted as $code) {
                        if (isset(self::CATALOG[$code]) && !in_array($code, self::RED_LINE_CODES, true)) {
                            $codes[$code] = true;
                        }
                    }
                }
            }
        }
        if (array_intersect($roles, self::BUSINESS_FULL_ROLE_IDS)) {
            foreach (self::CATALOG as $code => $_) {
                if (strpos($code, 'sys.') === 0) {
                    continue;
                }
                if (in_array($code, self::RED_LINE_CODES, true)) {
                    continue;
                }
                $codes[$code] = true;
            }
        }
        $out = array_keys($codes);
        sort($out);
        return $out;
    }

    /** 判权（fail-closed）：未知码/异常/红线一律 false */
    public function can(array $admin, string $code): bool
    {
        try {
            $code = trim($code);
            if ($code === '' || !isset(self::CATALOG[$code])) {
                return false;
            }
            if (self::isSuper($admin)) {
                return true;
            }
            if (in_array($code, self::RED_LINE_CODES, true)) {
                return false;
            }
            $codes = $this->codesForAdmin($admin);
            return in_array($code, $codes, true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 静态便捷判权：供控制器 / 服务层二次判权（与路由 _perm 同源；异常一律 false） */
    public static function allows(array $admin, string $code): bool
    {
        try {
            return app()->make(self::class)->can($admin, $code);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 菜单节点（只读展示用，非权威导航）：
     *   超管 = 全部导航节点；否则 = rules 命中的导航节点。
     * 过滤：is_menu=1（导航页）且 is_show=1；is_mer 取 0/1（历史自研节点 is_mer=0，商户端节点 is_mer=2 排除）。
     * 说明：role21/role22 的 rules 里 73 条导航节点 is_mer=0，早期只取 is_mer=1 会得到空数组（已修正）。
     * @return array{list:array,total:int,truncated:bool}
     */
    public function menusForAdmin(array $admin, int $limit = 120): array
    {
        $empty = ['list' => [], 'total' => 0, 'truncated' => false];
        try {
            $q = Db::name('system_menu')->field('menu_id,pid,path,menu_name,route,sort')
                ->where('is_menu', 1)->where('is_show', 1)->whereIn('is_mer', [0, 1]);
            if (!self::isSuper($admin)) {
                $roles = array_values(array_filter(array_map('intval', V6Support::toArray($admin['roles'] ?? ''))));
                if (!$roles) return $empty;
                $menuIds = [];
                $rules = Db::name('system_role')->whereIn('role_id', $roles)->column('rules');
                foreach ((array)$rules as $rs) {
                    foreach (V6Support::toArray($rs) as $id) {
                        $menuIds[(int)$id] = true;
                    }
                }
                if (!$menuIds) return $empty;
                $q->whereIn('menu_id', array_keys($menuIds));
            }
            $total = (int)(clone $q)->count();
            $rows = $q->order('sort asc,menu_id asc')->limit($limit)->select()->toArray();
            $out = [];
            foreach ($rows as $r) {
                $out[] = [
                    'menu_id' => (int)$r['menu_id'],
                    'pid' => (int)$r['pid'],
                    'name' => (string)$r['menu_name'],
                    'path' => (string)$r['path'],
                    'route' => (string)$r['route'],
                ];
            }
            return ['list' => $out, 'total' => $total, 'truncated' => $total > count($out)];
        } catch (\Throwable $e) {
            return $empty;
        }
    }
}
