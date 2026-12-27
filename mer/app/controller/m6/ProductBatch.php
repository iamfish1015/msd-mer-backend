<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端商品批量写接口
// |   POST /m6/api/product/shelf         上/下架（单条）   _perm product.publish
// |   POST /m6/api/product/shelf/batch   批量上/下架        _perm product.publish
// |   POST /m6/api/product/batch_update  批量改价/库存      _perm product.edit（改供货价另核 product.price.edit）
// +----------------------------------------------------------------------
// | mer_id 只取 token 上下文；批量逐条返回结果，单条失败不中断整批。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6write\M6MerchantProductBatchService;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;

class ProductBatch extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /m6/api/product/shelf */
    public function shelf()
    {
        [$merId, $ctx, $err] = $this->guard();
        if ($err !== null) return $err;
        $all = (array)$this->request->param();
        $params = [
            'product_id' => (int)($all['product_id'] ?? 0),
            'is_show' => $all['is_show'] ?? null,
            'reason' => trim((string)($all['reason'] ?? '')),
        ];
        $meta = $this->meta($ctx, $merId);
        $res = V6WriteSupport::run('product.merchant.shelf', 'merchant', $params, $meta, function () use ($params, $ctx, $merId) {
            /** @var M6MerchantProductBatchService $svc */
            $svc = app()->make(M6MerchantProductBatchService::class);
            return ['data' => $svc->shelf($params, $ctx, $merId)];
        });
        return $this->envelope($res);
    }

    /** POST /m6/api/product/shelf/batch */
    public function shelfBatch()
    {
        [$merId, $ctx, $err] = $this->guard();
        if ($err !== null) return $err;
        $all = (array)$this->request->param();
        $params = [
            'ids' => $all['ids'] ?? ($all['product_ids'] ?? []),
            'is_show' => $all['is_show'] ?? null,
            'reason' => trim((string)($all['reason'] ?? '')),
        ];
        $meta = $this->meta($ctx, $merId);
        $res = V6WriteSupport::run('product.merchant.shelf.batch', 'merchant', $params, $meta, function () use ($params, $ctx, $merId) {
            /** @var M6MerchantProductBatchService $svc */
            $svc = app()->make(M6MerchantProductBatchService::class);
            return ['data' => $svc->shelfBatch($params, $ctx, $merId)];
        });
        return $this->envelope($res);
    }

    /** POST /m6/api/product/batch_update */
    public function batchUpdate()
    {
        [$merId, $ctx, $err] = $this->guard();
        if ($err !== null) return $err;
        $all = (array)$this->request->param();
        $params = [
            'ids' => $all['ids'] ?? ($all['product_ids'] ?? []),
            'price' => $all['price'] ?? null,
            'stock' => $all['stock'] ?? null,
            'cost' => $all['cost'] ?? null,
        ];
        $meta = $this->meta($ctx, $merId);
        $res = V6WriteSupport::run('product.merchant.batch_update', 'merchant', $params, $meta, function () use ($params, $ctx, $merId) {
            /** @var M6MerchantProductBatchService $svc */
            $svc = app()->make(M6MerchantProductBatchService::class);
            return ['data' => $svc->batchUpdate($params, $ctx, $merId)];
        });
        return $this->envelope($res);
    }

    /** @return array{0:int,1:array,2:mixed} */
    private function guard(): array
    {
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)$this->request->merId();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return [0, [], json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401)];
        }
        return [$merId, $ctx, null];
    }

    private function meta(array $ctx, int $merId): array
    {
        $op = V6WriteSupport::merchantOperator($ctx);
        return ['operator_type' => $op['type'], 'operator_id' => $op['id'], 'mer_id' => $merId];
    }

    private function envelope(array $res)
    {
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }
}
