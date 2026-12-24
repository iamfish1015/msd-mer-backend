<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端 BFF · 分润「对外合作线」（/m6/api/profit/external/*）
// |
// | 文件：app/controller/m6/ProfitExternal.php
// | 路由：route/m6ProfitExternal.php（自动 glob 载入，不改既有路由文件）
// | 权限码：profit.view（与分润方案同码）；发起/停用 profit.line.edit（红线：只有店主可改）
// |
// | 接口：
// |   GET  /m6/api/profit/external/list        我的对外合作（列表 + 汇总 + 区间配置）
// |   POST /m6/api/profit/external/create      发起合作（选职人 + 设比例 + 上传协议）
// |   POST /m6/api/profit/external/status      停用 / 启用
// |   GET  /m6/api/profit/external/candidates  搜外部职人
// |
// | 红线：
// |   ① mer_id 一律取 token（$this->request->merId()），绝不接受前端传 mer_id；
// |   ② 员工（非店主）只能看不能改（写接口 fail-closed），与其它分润页口径一致；
// |   ③ 比例区间由后端校验（超区间 400 带人话原因），前端只是提示。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\repositories\meishida\ProfitExternalConfig;
use app\common\repositories\meishida\ProfitExternalRepository;
use app\common\repositories\meishida\ProfitExternalRules;
use app\common\services\v6\V6MerchantContextService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class ProfitExternal extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 是否本店店主（写操作 fail-closed；读不会） */
    private function isOwner(): bool
    {
        $ctx = (array)$this->request->v6Merchant();
        if (!empty($ctx['is_owner'])) return true;
        try {
            /** @var V6MerchantContextService $ctxSvc */
            $ctxSvc = app()->make(V6MerchantContextService::class);
            return (bool)$ctxSvc->can($ctx, 'profit.line.edit');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** GET /m6/api/profit/external/list */
    public function lst()
    {
        $merId = (int)$this->request->merId();
        [$page, $pageSize] = V6Support::pageParams($this->request);
        /** @var ProfitExternalRepository $repo */
        $repo = app()->make(ProfitExternalRepository::class);
        $res = $repo->merchantList($merId, [
            'page'     => $page,
            'pageSize' => $pageSize,
            'keyword'  => trim((string)$this->request->param('keyword', '')),
            'status'   => $this->request->param('status', ''),
        ]);
        $data = $res;
        $data['is_owner'] = $this->isOwner() ? 1 : 0;
        $data['line_type'] = ProfitExternalRules::LINE_EXTERNAL;
        $data['line_text'] = ProfitExternalRules::LINE_TEXT[ProfitExternalRules::LINE_EXTERNAL];
        $data['lines'] = ProfitExternalRules::twoLineTable();
        return V6Support::ok($data, (array)($res['degraded'] ?? []));
    }

    /** POST /m6/api/profit/external/create */
    public function create()
    {
        if (!$this->isOwner()) {
            return V6Support::permDenied('profit.line.edit', '只有店主能发起对外合作（员工只能查看）');
        }
        $merId = (int)$this->request->merId();
        $data = [
            'staff_uid'     => (int)$this->request->param('staff_uid', 0),
            'staff_type'    => (int)$this->request->param('staff_type', 1),
            'bind_rate'     => $this->request->param('bind_rate', null),
            'platform_rate' => $this->request->param('platform_rate', null),
            'start_at'      => (string)$this->request->param('start_at', ''),
            'end_at'        => (string)$this->request->param('end_at', ''),
            'agreement_url' => (string)$this->request->param('agreement_url', ''),
            'remark'        => (string)$this->request->param('remark', ''),
        ];
        $operator = (int)($this->request->merId() > 0 ? $this->request->adminId() : 0);
        try {
            $res = (new ProfitExternalRepository())->create($merId, $operator, $data);
        } catch (ValidateException $e) {
            return V6Support::err(400, 'PARAM_INVALID', $e->getMessage());
        }
        return V6Support::ok($res, [], [
            'note' => '已提交，等平台审核通过后生效；审核通过前这一单不会走对外合作线',
        ]);
    }

    /** POST /m6/api/profit/external/status */
    public function status()
    {
        if (!$this->isOwner()) {
            return V6Support::permDenied('profit.line.edit', '只有店主能停用/启用对外合作（员工只能查看）');
        }
        $merId = (int)$this->request->merId();
        $id = (int)$this->request->param('id', 0);
        $status = (int)$this->request->param('status', 0);
        if ($id <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少 id');
        }
        try {
            $row = (new ProfitExternalRepository())->setStatus($merId, $id, $status);
        } catch (ValidateException $e) {
            return V6Support::err(400, 'PARAM_INVALID', $e->getMessage());
        }
        return V6Support::ok([
            'row'  => $row,
            'note' => $status === 1 ? '已启用：下一单起生效' : '已停用：下一单起不再走对外合作线（历史订单不追溯）',
        ]);
    }

    /** GET /m6/api/profit/external/candidates */
    public function candidates()
    {
        $merId = (int)$this->request->merId();
        $keyword = trim((string)$this->request->param('keyword', ''));
        $limit = (int)$this->request->param('limit', 20);
        $res = (new ProfitExternalRepository())->candidates($merId, $keyword, $limit);
        $res['config'] = ProfitExternalConfig::payload();
        return V6Support::ok($res, (array)($res['degraded'] ?? []));
    }
}
