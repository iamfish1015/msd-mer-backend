<?php
// +----------------------------------------------------------------------
// | 每食达二开：商户评分/评价展示总开关（2026-12-14）
// | 配置：eb_system_config_value.msd_merchant_rating_enabled
// |       仅显式 '1' 才展示（旧行为）；'0' / 缺省 / 读取异常一律隐藏（fail-safe）
// | 读取：systemConfigNoCache() 直查 DB（无缓存）→ 改配置约 1 秒生效，无需重启
// | 红线：只读开关；不改业务数据、不删评价、不改写链路；订单/自动好评由调用方按开关分支
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class RatingVisibilityService
{
    /** 配置键（eb_system_config_value.config_key，mer_id=0） */
    const CONFIG_KEY = 'msd_merchant_rating_enabled';

    /**
     * 评分/评价展示是否开启。
     * 缺省（无配置行）、'0'、异常 → false（隐藏）；仅 '1' → true（恢复旧行为）。
     */
    public static function enabled(): bool
    {
        try {
            return systemConfigNoCache(self::CONFIG_KEY) === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 隐藏期：商户三项分置空（保留字段名；旧版 Number('')=0 → 不显示，不报错）。
     * 开关=1 时原样返回。
     */
    public static function merchantScores(array $merchant): array
    {
        if (self::enabled()) return $merchant;
        $merchant['product_score'] = '';
        $merchant['service_score'] = '';
        $merchant['postage_score'] = '';
        return $merchant;
    }

    /**
     * 隐藏期：单个商品评分字段置空（rate/reply_count；保留 star/rank 等编辑排序字段）。
     */
    public static function productMetrics(array $row): array
    {
        if (self::enabled()) return $row;
        if (array_key_exists('rate', $row)) $row['rate'] = '';
        if (array_key_exists('reply_count', $row)) $row['reply_count'] = 0;
        return $row;
    }

    /**
     * 隐藏期：商品列表逐项置空（一次读开关，避免循环内重复查配置）。
     */
    public static function productMetricList(array $list): array
    {
        if (self::enabled()) return $list;
        foreach ($list as $k => $row) {
            if (!is_array($row)) continue;
            if (array_key_exists('rate', $row)) $row['rate'] = '';
            if (array_key_exists('reply_count', $row)) $row['reply_count'] = 0;
            $list[$k] = $row;
        }
        return $list;
    }

    /**
     * 隐藏期：评价列表空结构（保持接口形状：rate/star/count/stat/list）。
     * 旧版收到后显示「暂无评价」，不报错；避免 0 条却返回 100% 好评率/100% 星。
     */
    public static function replyList(): array
    {
        return [
            'rate' => '',
            'star' => '',
            'count' => 0,
            'stat' => ['count' => 0, 'best' => 0, 'middle' => 0, 'negative' => 0],
            'list' => [],
        ];
    }

    /**
     * 隐藏期：评价率统计全 0（getReplyRate 用，防止其它调用点露出）。
     */
    public static function replyRate(): array
    {
        return ['best' => 0, 'rate' => '', 'count' => 0];
    }
}
