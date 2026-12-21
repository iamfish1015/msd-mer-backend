<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「AI 内容建议」接口
// +----------------------------------------------------------------------
// | 路由（append 到 route/m6.php 登录组内，见 route/m6-content-review.fragment.php）：
// |   GET  /m6/api/product/content-review/:product_id       取本商品最新建议（无则现场跑规则）
// |   POST /m6/api/product/content-review/:id/adopt         记录采纳/复制/全部采纳（不写商品表）
// |   POST /m6/api/product/content-review/:id/ignore        忽略本条建议
// |
// | 铁律：
// |   · mer_id 只取 token 上下文（请求体 mer_id 一律忽略），商品 mer_id 与 token 不一致 → 403；
// |   · 本控制器绝不写 eb_store_product* / 绝不自动保存 / 绝不自动提交审核；
// |   · 采纳只回填前端表单值（由前端做），后端只写留痕（eb_meishida_ai_content_adopt_log）；
// |   · 信封统一 V6Support::ok / err。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\content\AiContentInspectService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;

class ProductContentReview extends BaseController
{
    /** @var AiContentInspectService */
    private $svc;

    public function __construct(App $app, AiContentInspectService $svc)
    {
        parent::__construct($app);
        $this->svc = $svc;
    }

    // ==================================================================
    // GET /m6/api/product/content-review/:product_id
    // ==================================================================
    public function latest($productId)
    {
        [$merId, , $err] = $this->guard();
        if ($err !== null) {
            return $err;
        }
        $pid = (int)$productId;
        if ($pid <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少商品标识', ['field' => 'product_id']);
        }
        try {
            $res = $this->svc->latestForMerchant($pid, $merId);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '内容建议读取失败，请稍后重试');
        }
        if (!empty($res['not_found'])) {
            return V6Support::err(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $pid]);
        }
        if (!empty($res['forbidden'])) {
            return V6Support::err(403, 'NOT_OWNER', '无权查看该商品', ['product_id' => $pid]);
        }
        return V6Support::ok($res['data'] ?? [], []);
    }

    // ==================================================================
    // POST /m6/api/product/content-review/:id/adopt
    // ==================================================================
    public function adopt($id)
    {
        [$merId, $ctx, $err] = $this->guard();
        if ($err !== null) {
            return $err;
        }
        $reviewId = (int)$id;
        if ($reviewId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少建议标识', ['field' => 'review_id']);
        }
        $params = (array)$this->request->param();
        $op = V6WriteSupport::merchantOperator($ctx);
        $params['uid'] = (int)($op['id'] ?? 0);
        $params['operator_role'] = (string)($op['type'] ?? '');
        $client = (string)($params['client'] ?? '');
        $params['client'] = in_array($client, ['pc', 'miniapp'], true) ? $client : 'pc';

        try {
            $res = $this->svc->adopt($reviewId, $merId, $params);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '记录采纳结果失败，请稍后重试');
        }
        return $this->adoptResponse($res);
    }

    // ==================================================================
    // POST /m6/api/product/content-review/:id/ignore
    // ==================================================================
    public function ignore($id)
    {
        [$merId, $ctx, $err] = $this->guard();
        if ($err !== null) {
            return $err;
        }
        $reviewId = (int)$id;
        if ($reviewId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少建议标识', ['field' => 'review_id']);
        }
        $params = (array)$this->request->param();
        $op = V6WriteSupport::merchantOperator($ctx);
        $params['uid'] = (int)($op['id'] ?? 0);
        $params['operator_role'] = (string)($op['type'] ?? '');
        $client = (string)($params['client'] ?? '');
        $params['client'] = in_array($client, ['pc', 'miniapp'], true) ? $client : 'pc';

        try {
            $res = $this->svc->ignore($reviewId, $merId, $params);
        } catch (\Throwable $e) {
            return V6Support::err(500, 'INTERNAL_ERROR', '记录忽略结果失败，请稍后重试');
        }
        return $this->adoptResponse($res);
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function adoptResponse(array $res)
    {
        if (!empty($res['not_found'])) {
            return V6Support::err(404, 'NOT_FOUND', '建议记录不存在或已过期，请下拉刷新后重试');
        }
        if (!empty($res['forbidden'])) {
            return V6Support::err(403, 'NOT_OWNER', '无权操作该商品的建议');
        }
        // F3：资料锁（待审/已上架）时服务端兜底拒绝采纳（copy 放行），不写留痕
        if (!empty($res['material_locked'])) {
            $lockText = (string)($res['lock_text'] ?? '商品在审核中或已上架，资料暂不能修改；可以先把建议复制出来');
            return V6Support::err(409, 'MATERIAL_LOCKED', $lockText, [
                'material_locked' => true,
                'lock_text' => $lockText,
            ]);
        }
        if (!empty($res['bad_param'])) {
            $field = (string)$res['bad_param'];
            $msg = $field === 'segment' ? '段落标识不合法' : ($field === 'action' ? '操作类型不合法' : '缺少必要参数');
            return V6Support::err(400, 'PARAM_INVALID', $msg, ['field' => $field]);
        }
        return V6Support::ok([
            'logged' => !empty($res['logged']),
            'adopt_status' => (string)($res['adopt_status'] ?? 'pending'),
            'adopted_segments' => array_values((array)($res['adopted_segments'] ?? [])),
            'segments_written' => array_values((array)($res['segments_written'] ?? [])),
        ], [], ['message' => '已记录']);
    }

    /**
     * 身份前置：mer_id 只取 token 上下文；未登录 401。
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
}
