<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户商品编辑保存（W1）
// |   POST /m6/api/product/save   _perm product.edit
// +----------------------------------------------------------------------
// | 越权红线：mer_id 只取 token 上下文（V6MerchantAuthMiddleware 注入），不接受前端传 mer_id；
// |           product.mer_id ≠ token mer_id → 403 TENANT_MISMATCH（missing=mer.scope）。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6write\V6MerchantProductWriteService;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;

class ProductWrite extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /m6/api/product/save */
    public function save()
    {
        /** @var V6MerchantContextService $ctxSvc */
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)$this->request->merId();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }

        // 只收敛可编辑字段（其余参数不进指纹、不进 service）
        $all = (array)$this->request->param();
        $keys = array_merge(
            ['product_id'],
            array_keys(V6MerchantProductWriteService::PRODUCT_FIELDS),
            array_keys(V6MerchantProductWriteService::EXT_FIELDS),
            // 2026-12-19 商品文案 5 段：详情 + 3 个单品参数都不在上面两张字段表里
            // （详情落 eb_store_product_content，参数落 ext 三列），必须在此显式收敛，
            // 否则会被本控制器白名单直接过滤掉 → 服务层永远收不到（静默丢字段）。
            // 2026-12-20 配送方式：商户端发布页表单字段是 delivery_ways（数组），
            //   主表列是 delivery_way；两个键名都放行，由服务层入口统一收敛（否则数组形态会被这里丢掉）。
            ['is_import', 'skus', 'content_text', 'product_params', 'delivery_ways']
        );
        $params = [];
        foreach (array_unique($keys) as $k) {
            if (array_key_exists($k, $all)) {
                $params[$k] = $all[$k];
            }
        }

        $op = V6WriteSupport::merchantOperator($ctx);
        $meta = ['operator_type' => $op['type'], 'operator_id' => $op['id'], 'mer_id' => $merId];

        $res = V6WriteSupport::run(V6WriteSupport::ST_PRODUCT_SAVE, 'merchant', $params, $meta, function () use ($params, $ctx, $merId) {
            /** @var V6MerchantProductWriteService $svc */
            $svc = app()->make(V6MerchantProductWriteService::class);
            return ['data' => $svc->save($params, $ctx, $merId)];
        });

        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }
}
