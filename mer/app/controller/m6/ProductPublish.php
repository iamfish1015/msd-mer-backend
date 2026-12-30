<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户商品「从零发布」接口（M6 补丁 · 未部署）
// +----------------------------------------------------------------------
// | 路由（append 到 route/m6.php 登录组内，见 route/m6-product-publish.append.php）：
// |   POST /m6/api/product/create                _perm product.edit     新建（save_type=draft|submit）
// |   POST /m6/api/product/update/:id            _perm product.edit     编辑（草稿全量；待审/已通过仅价格库存）
// |   POST /m6/api/product/submit/:id            _perm product.publish  提交审核（幂等）
// |   GET  /m6/api/product/draft/list            _perm product.edit     草稿箱（真数据）
// |   GET  /m6/api/product/category/tree         _perm product.edit     类目树（平台目录 72 节点 + v3 编码）
// |
// | 越权：mer_id 只取 token 上下文（V6MerchantAuthMiddleware 注入），请求体 mer_id 与 token 不一致 → 403。
// | 幂等：request_id / X-Idempotency-Key（V6WriteSupport::run，账本 eb_meishida_v6_write_log）。
// | 信封：V6Support::ok / err（{status,code,message,data,server_time,timezone}）。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\V6Support;
use app\common\services\v6write\V6MerchantProductPublishService;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;

class ProductPublish extends BaseController
{
    /** @var V6MerchantProductPublishService */
    private $svc;

    public function __construct(App $app, V6MerchantProductPublishService $svc)
    {
        parent::__construct($app);
        $this->svc = $svc;
    }

    // ==================================================================
    // POST /m6/api/product/create
    // ==================================================================
    public function create()
    {
        [$merId, $ctx, $err] = $this->guard();
        if ($err !== null) return $err;
        $params = (array)$this->request->param();
        $meta = $this->meta($ctx, $merId);

        $res = V6WriteSupport::run('product.merchant.create', 'merchant', $params, $meta, function () use ($params, $ctx, $merId) {
            return ['data' => $this->svc->create($params, $ctx, $merId)];
        });
        return json($this->withReplayed($res), (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // POST /m6/api/product/update/:id
    // ==================================================================
    public function update($id)
    {
        [$merId, $ctx, $err] = $this->guard();
        if ($err !== null) return $err;
        $productId = (int)$id;
        $params = (array)$this->request->param();
        $meta = $this->meta($ctx, $merId);

        $res = V6WriteSupport::run('product.merchant.update_m6', 'merchant', array_merge($params, ['_product_id' => $productId]), $meta, function () use ($params, $ctx, $merId, $productId) {
            return ['data' => $this->svc->update($params, $ctx, $merId, $productId)];
        });
        return json($this->withReplayed($res), (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // POST /m6/api/product/submit/:id
    // ==================================================================
    public function submit($id)
    {
        [$merId, $ctx, $err] = $this->guard();
        if ($err !== null) return $err;
        $productId = (int)$id;
        $params = (array)$this->request->param();
        $meta = $this->meta($ctx, $merId);

        // 提交审核是「状态迁移」，幂等键显式带 product_id，避免同参不同商品互相重放
        $res = V6WriteSupport::run('product.merchant.submit', 'merchant', array_merge($params, ['_product_id' => $productId]), $meta, function () use ($params, $ctx, $merId, $productId) {
            return ['data' => $this->svc->submit($params, $ctx, $merId, $productId)];
        });
        return json($this->withReplayed($res), (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // POST /m6/api/product/delete/:id   （软删：草稿/驳回/待审/在售均可，进回收站）
    // ==================================================================
    public function del($id)
    {
        [$merId, $ctx, $err] = $this->guard();
        if ($err !== null) return $err;
        $productId = (int)$id;
        $params = (array)$this->request->param();
        $meta = $this->meta($ctx, $merId);

        $res = V6WriteSupport::run('product.merchant.delete_draft', 'merchant', array_merge($params, ['_product_id' => $productId]), $meta, function () use ($params, $ctx, $merId, $productId) {
            return ['data' => $this->svc->deleteDraft($params, $ctx, $merId, $productId)];
        });
        return json($this->withReplayed($res), (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // POST /m6/api/product/delete/batch   （批量删除，≤50，逐条结果）
    // ==================================================================
    public function delBatch()
    {
        [$merId, $ctx, $err] = $this->guard();
        if ($err !== null) return $err;
        $params = (array)$this->request->param();
        $meta = $this->meta($ctx, $merId);

        $res = V6WriteSupport::run('product.merchant.delete.batch', 'merchant', $params, $meta, function () use ($params, $ctx, $merId) {
            return ['data' => $this->svc->deleteBatch($params, $ctx, $merId)];
        });
        return json($this->withReplayed($res), (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // GET /m6/api/product/detail/:id    （草稿继续编辑回显）
    // ==================================================================
    public function detail($id)
    {
        [$merId, , $err] = $this->guard();
        if ($err !== null) return $err;
        try {
            return V6Support::ok($this->svc->detail($merId, (int)$id));
        } catch (V6WriteException $e) {
            return V6Support::err($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '商品详情读取失败，请稍后重试');
        }
    }

    // ==================================================================
    // GET /m6/api/product/draft/list
    // ==================================================================
    public function draftLst()
    {
        [$merId, , $err] = $this->guard();
        if ($err !== null) return $err;
        $params = [
            'status' => (string)$this->request->param('status', 'draft'),
            'keyword' => (string)$this->request->param('keyword', ''),
        ];
        try {
            return V6Support::ok($this->svc->draftList($params, $merId));
        } catch (V6WriteException $e) {
            return V6Support::err($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '草稿箱读取失败，请稍后重试');
        }
    }

    // ==================================================================
    // GET /m6/api/product/category/tree
    // ==================================================================
    public function categoryTree()
    {
        [$merId, , $err] = $this->guard();
        if ($err !== null) return $err;
        try {
            return V6Support::ok($this->svc->categoryTree($merId));
        } catch (V6WriteException $e) {
            return V6Support::err($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '类目读取失败，请稍后重试');
        }
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /**
     * 身份/越权前置：mer_id 只取 token 上下文；未登录 401。
     * @return array{0:int,1:array,2:\think\response\Json|null}
     */
    private function guard(): array
    {
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)($ctx['mer_id'] ?? 0);
        if (empty($ctx['ok']) || $merId <= 0) {
            return [0, [], V6Support::unauthorized('未登录或登录已过期')];
        }
        return [$merId, $ctx, null];
    }

    private function meta(array $ctx, int $merId): array
    {
        $op = V6WriteSupport::merchantOperator($ctx);
        return [
            'operator_type' => (string)($op['type'] ?? 'merchant'),
            'operator_id' => (int)($op['id'] ?? 0),
            'mer_id' => $merId,
        ];
    }

    private function withReplayed(array $res): array
    {
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return $body;
    }
}
