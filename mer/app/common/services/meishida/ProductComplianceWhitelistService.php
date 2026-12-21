<?php
// +----------------------------------------------------------------------
// | 存量商品复审「预包装合规」临时白名单（B 方案，2026-12-13 起 30 天）
// | 背景：P0-2 预包装合规闸门上线后，存量在售商品一旦重新提交审核会被合规必填
// |       要求拦住；本服务为已知缺口的存量商品提供临时豁免。
// | 放行条件（服务端强校验）：命中名单 && 未过期 && 未撤销 && 商品存在且未删除。
// | 限制：仅豁免「合规必填组」（1.0.273 5+2：净含量/保质期/产地/生产商/贮存条件；
// |       SC/执行标准/包装图为选填，不再产生缺项）；核心必填/主图/其余校验照旧；新发布不受白名单影响。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;
use think\facade\Log;

class ProductComplianceWhitelistService
{
    /** 白名单表（表前缀由 DB_PREFIX 决定，默认 eb_） */
    const TABLE = 'meishida_product_compliance_whitelist';

    /** 命中判断：在名单 + 未过期 + 未撤销 + 商品为存量（未删除） */
    public function isWhitelisted(int $productId): bool
    {
        if ($productId <= 0) {
            return false;
        }
        $row = Db::name(self::TABLE)->where('product_id', $productId)->find();
        if (!$row) {
            return false;
        }
        if (!empty($row['revoked_at'])) {
            return false;
        }
        $expires = strtotime((string)($row['expires_at'] ?? ''));
        if (!$expires || $expires <= time()) {
            return false;
        }
        // 存量商品：商品行存在且未删除（防 product_id 复用/脏数据放行）
        return Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->count() > 0;
    }

    /** 命中留痕：写 eb_meishida_sima_log（action=compliance_whitelist_pass）+ 累计命中次数 */
    public function hit(int $productId, string $scene, array $missing = [], array $ctx = []): void
    {
        $now = date('Y-m-d H:i:s');
        try {
            Db::name('meishida_sima_log')->insert([
                'uid'         => (int)($ctx['uid'] ?? 0),
                'role'        => (string)($ctx['role'] ?? ''),
                'action'      => 'compliance_whitelist_pass',
                'product_id'  => $productId,
                'payload'     => json_encode([
                    'scene'      => $scene,
                    'missing'    => array_values($missing),
                    'expires_at' => (string)($ctx['expires_at'] ?? ''),
                ], JSON_UNESCAPED_UNICODE),
                'create_time' => $now,
            ]);
            Db::name(self::TABLE)->where('product_id', $productId)
                ->inc('hit_count')
                ->update(['last_hit_at' => $now]);
        } catch (\Throwable $e) {
            // 留痕失败不阻断业务放行，仅记日志
            Log::warning('compliance whitelist hit log fail: ' . $e->getMessage());
        }
    }
}
