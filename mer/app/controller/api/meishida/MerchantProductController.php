<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家商品管理接口（C1/D-421）
// | 全部路由显式挂 UserTokenMiddleware；mer_id 由 staff 绑定解析
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\store\product\ProductRepository;
use crmeb\basic\BaseController;
use crmeb\services\UploadService;
use think\App;

class MerchantProductController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantProductRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function create()
    {
        $payload = $this->payload();
        return app('json')->success($this->repository->createProduct((int)$this->request->uid(), $payload));
    }

    public function update($id)
    {
        $payload = $this->payload();
        $res = $this->repository->updateProduct((int)$this->request->uid(), (int)$id, $payload);
        return app('json')->success($res['message'] ?? '保存成功', $res);
    }

    public function publish($id)
    {
        // V5.1 P0：上下架/提交审核需 product.publish（默认不授予 → 无码直调 403）
        // F-2（2026-12-20）：判权按「商品自身归属店」，不再 staff($uid, 0) 猜店（多店账号原来会拿别家店判权）
        $this->repository->productScopedStaff((int)$this->request->uid(), (int)$id, 'product.publish');
        $res = $this->repository->publish((int)$this->request->uid(), (int)$id);
        return app('json')->success($res['message'] ?? '操作成功', $res);
    }

    public function offline($id)
    {
        // V5.1 P0：下架与上下架同码（product.publish）
        // F-2：同 publish —— 按商品自身归属店判权
        $this->repository->productScopedStaff((int)$this->request->uid(), (int)$id, 'product.publish');
        return app('json')->success($this->repository->offline((int)$this->request->uid(), (int)$id));
    }

    public function detail($id)
    {
        return app('json')->success($this->repository->detail((int)$this->request->uid(), (int)$id));
    }

    public function lst()
    {
        $params = $this->request->params(['page', 'limit', 'keyword', 'mer_id']);
        return app('json')->success($this->repository->lst((int)$this->request->uid(), $params));
    }

    /** D-454 商家店铺分类列表 */
    public function categories()
    {
        // F-2：显式 mer_id 优先（多店前端切店时透传）；缺省走 fail-closed 解析
        return app('json')->success($this->repository->categories(
            (int)$this->request->uid(),
            (int)$this->request->param('mer_id', 0)
        ));
    }

    /**
     * D-448 商品视频上传：商家管理员，mp4/mov，≤50MB，落系统上传配置（本地/云）
     */
    public function uploadVideo()
    {
        // V5.1 P0：商品视频属于商品编辑能力（product.edit；店主天然通过）
        // F-2：无商品上下文 → 按 scoped 解析（显式 mer_id > 唯一绑定 > 唯一店主店 > 400 歧义）
        $this->repository->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0), 'product.edit');
        $file = $this->request->file('file');
        if (!$file) return app('json')->fail('请上传视频');
        $limit = (int)config('upload.filesize', 52428800);
        validate(['file|视频' => [
            'fileSize' => $limit,
            'fileExt' => 'mp4,mov',
            'fileMime' => 'video/mp4,video/quicktime,application/octet-stream',
        ]])->check(['file' => $file]);

        $upload = UploadService::create();
        $info = $upload->to('meishida/video')->asFile([
            'filesize' => $limit,
            'fileExt' => ['mp4', 'mov'],
            'fileMime' => ['video/mp4', 'video/quicktime', 'application/octet-stream'],
        ])->move('file');
        if ($info === false) return app('json')->fail($upload->getError());
        $res = $upload->getUploadInfo();
        return app('json')->success('上传成功', [
            'path' => tidy_url($res['dir'] ?? ''),
            'name' => $res['real_name'] ?? $file->getOriginalName(),
            'size' => (int)$file->getSize(),
        ]);
    }

    private function payload(): array
    {
        $payload = $this->request->params(ProductRepository::CREATE_PARAMS);
        $payload['mer_id'] = (int)$this->request->param('mer_id', 0);
        // 显式标记字段是否提交：null=未提交（编辑时保留），空数组=清空
        if ($this->request->param('tier_prices', null) !== null) {
            $payload['tier_prices'] = $this->arrayParam('tier_prices');
        }
        if ($this->request->param('frozen_attrs', null) !== null) {
            $payload['frozen_attrs'] = $this->arrayParam('frozen_attrs');
        }
        // P0-2 预包装合规（不在 CRETE_PARAMS 白名单，显式透传；缺此会导致商户提交的净含量/产地/生产商/SC/包装图/进口单证被静默丢弃，提交审核恒报「预包装合规信息未填完整」）
        if ($this->request->param('compliance', null) !== null) {
            $payload['compliance'] = $this->arrayParam('compliance');
        }
        // D-458 商品详情多行文本（不在 CRMEB CREATE_PARAMS 白名单，显式透传）
        if ($this->request->param('content_text', null) !== null) {
            $payload['content_text'] = (string)$this->request->param('content_text', '');
        }
        // D-462 商品视频封面（旁路 ext 字段）
        if ($this->request->param('video_cover', null) !== null) {
            $payload['video_cover'] = (string)$this->request->param('video_cover', '');
        }
        // D-464 单品参数（产品优势 / 适合门店 / 推荐做法）
        if ($this->request->param('product_params', null) !== null) {
            $payload['product_params'] = $this->arrayParam('product_params');
        }
        // 1.0.274 P2 自定义规格可编辑标记（数组；不在 CREATE_PARAMS 白名单，显式透传；旧端不传 → 后端保留旧标记）
        if ($this->request->param('custom_specs', null) !== null) {
            $payload['custom_specs'] = $this->arrayParam('custom_specs');
        }
        // P1-1 商品分类 v3：生产商品表只有 cate_code 列（无 cate_l1/l2），
        // 显式透传 v3 编码（l1/l2 仅用于 msd_cate_def 父级校验），不进 CREATE_PARAMS 白名单
        foreach (['cate_code', 'cate_l1_code', 'cate_l2_code'] as $key) {
            if ($this->request->param($key, null) !== null) {
                $payload[$key] = (string)$this->request->param($key, '');
            }
        }
        // 2026-12-31：待审感知标记（新端编辑页回显「待审新价」；带此标记 + 基线摘要一致且把供货价改回生效价 = 撤销该规格待审供货价）
        if ($this->request->param('cost_pending_aware', null) !== null) {
            $payload['cost_pending_aware'] = (int)$this->request->param('cost_pending_aware', 0) === 1 ? 1 : 0;
            $ack = trim((string)$this->request->param('cost_pending_ack', ''));
            if ($ack !== '') $payload['cost_pending_ack'] = substr($ack, 0, 64);
        }
        return $payload;
    }

    private function arrayParam(string $key): array
    {
        $value = $this->request->param($key, []);
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($value) ? $value : [];
    }
}
