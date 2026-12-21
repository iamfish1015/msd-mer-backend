<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · GET /m6/api/customer/list（商户客户与应收，只读）
// +----------------------------------------------------------------------
// | 权限码：customer.view（V6MerchantAuthMiddleware 按路由 option['_perm'] 判，缺码 403 + missing）
// | 隔离：mer_id 只取会话（app\Request::merId() → 中间件宏 merchantId），前端传 mer_id 一律忽略。
// | 口径：应收/已收/逾期已由老板 2026-12-18 拍板，实现见
// |       app\common\repositories\meishida\v6m6\MerchantCustomerListRepository 头注释 +
// |       app\common\services\meishida\v6m6\V6M6Caliber。
// | 只读：不写业务表、不写审计表；敏感字段访问只落一行运行日志。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\repositories\meishida\v6m6\MerchantCustomerListRepository;
use app\common\services\meishida\v6m6\V6M6Caliber;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Customer extends BaseController
{
    /** @var MerchantCustomerListRepository */
    private $repo;

    public function __construct(App $app, MerchantCustomerListRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    public function lst()
    {
        // mer_id 只能来自会话（中间件已强绑定 token.mer_id 与 admin.mer_id 一致）
        $merId = (int)$this->request->merId();
        $adminId = (int)$this->request->adminId();
        [$page, $pageSize] = V6Support::pageParams($this->request);

        $params = [
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'tab' => trim((string)$this->request->param('tab', '')),
            'page' => $page,
            'pageSize' => $pageSize,
            'sort' => (string)$this->request->param('sort', ''),
            'order' => (string)$this->request->param('order', ''),
        ];

        $res = $this->repo->paginate($merId, $params);

        // 敏感字段（客户昵称/收货人/手机尾号）访问留痕：不记 keyword 原文、不记明文号码
        V6M6Caliber::trace('m6/customer/list', $merId, $adminId, [
            'keyword_applied' => $params['keyword'] !== '',
            'tab' => $params['tab'],
            'rows' => count($res['list'] ?? []),
            'total' => (int)($res['total'] ?? 0),
            'degraded' => $res['degraded'] ?? [],
        ]);

        return V6Support::ok([
            'list' => $res['list'],
            'total' => $res['total'],
            'page' => $res['page'],
            'pageSize' => $res['pageSize'],
            'summary' => $res['summary'],
            'caliber' => $res['caliber'],
            'mer_id' => $merId,
        ], (array)($res['degraded'] ?? []));
    }
}
