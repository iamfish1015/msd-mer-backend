<?php
// +----------------------------------------------------------------------
// | V5.15 · 待办计数口径配置（未部署）
// | 所有「含/不含测试单」「时间范围」「是否排除 is_del」都收敛在这里，
// | 文档 01-待办契约与口径.md 与本类一一对应。
// | 生产取值优先级：
// |   1) eb_meishida_commission_config（复用 TestDataIsolationService 的键）
// |   2) 本类默认值（与 V4 种子一致）
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

class TodoConfig
{
    /** 测试入驻申请 id（默认与 TestDataIsolationService::DEFAULT_JOIN_IDS 一致） */
    public array $joinExcludeIds = [26, 29];

    /** 测试商户 id（默认与 TestDataIsolationService::DEFAULT_MERCHANT_IDS 一致） */
    public array $testMerchantIds = [13, 46];

    /** 测试订单 id（默认与 TestDataIsolationService::DEFAULT_ORDER_IDS 一致） */
    public array $testOrderIds = [547, 990927];

    /** 时间范围：all=全部（本期唯一口径）；today/7d 预留，不在本期启用 */
    public string $timeRange = 'all';

    /** 是否排除 is_del=1：true=排除（默认）；false 仅用于数据核对，不对外暴露 */
    public bool $excludeDeleted = true;

    /** 客服未读超时（分钟），仅用于 severity 判定，不参与计数 */
    public int $kefuOverdueMinutes = 120;

    /** 待办列表对应的前端路由前缀（由控制器注入，避免写死在 SQL 层） */
    public string $adminBase = '/admin';
    public string $merchantBase = '/merchant';

    public static function defaults(): self
    {
        return new self();
    }

    /** 生成 NOT IN 片段与绑定参数；空列表返回空片段 */
    public function notInClause(string $column, array $ids, string $prefix = ' AND '): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($v) {
            return $v > 0;
        })));
        if (!$ids) {
            return ['', []];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        return [$prefix . $column . ' NOT IN (' . $marks . ')', $ids];
    }
}
