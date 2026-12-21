<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 幂等键判据（只读引用 v6write，不改该目录）
// +----------------------------------------------------------------------
// | 背景（演练实测发现，2026-12-18 GAP-2）：
// |   V6WriteSupport::run() 在**没有客户端幂等键**时会用「动作+参数+操作人」的服务端指纹
// |   兜底做幂等；一旦某次请求以失败结束（如 409 有子分类 / 500 瞬时故障），
// |   之后**完全相同参数**的重试会永远重放那次失败响应（账本无过期），
// |   用户修好数据再点一次仍然拿到旧的 409/500 —— 这是「指纹兜底」的副作用。
// |
// | 本类提供的口径（写接口统一用）：
// |   · 客户端显式给了幂等键（X-Idempotency-Key / idempotency_key / request_id）→
// |     完全交给 V6WriteSupport::run 去重放，语义不变（同键重放、同键不同参 409）。
// |   · 客户端没给键 → 在参与指纹的参数里注入一次性 nonce，
// |     使每次「无键请求」都真实执行一次；重放保护由业务自身的自然幂等兜底
// |     （同层重名 409 / 已删除 404 / 已处置 409 / 导入按商品名 upsert 不重复建）。
// |     这样既保留了「有键=严格幂等」，又不会把一次历史失败永久钉死。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

class V6Idem
{
    /** 请求里是否有客户端显式幂等键（与 V6WriteSupport::idemKey 取值口径一致） */
    public static function hasClientKey(): bool
    {
        try {
            $request = app('request');
            $key = trim((string)$request->header('x-idempotency-key', ''));
            if ($key === '') $key = trim((string)$request->param('idempotency_key', ''));
            if ($key === '') $key = trim((string)$request->param('request_id', ''));
            return $key !== '';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 无客户端幂等键时注入一次性 nonce（只影响服务端指纹，不进业务逻辑、不回显给前端）。
     *
     * @param array $params 业务参数（会原样参与幂等指纹与审计，不要塞敏感值）
     * @return array
     */
    public static function withNonceIfKeyless(array $params): array
    {
        if (!self::hasClientKey()) {
            $params['_nonce'] = uniqid('', true);
        }
        return $params;
    }
}
