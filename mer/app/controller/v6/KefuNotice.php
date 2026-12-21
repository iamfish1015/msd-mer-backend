<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「客服与通知」控制器（B 域，4 条）
// +----------------------------------------------------------------------
// | GET  kefu/session/list    客服会话列表（未读/最近消息排序 + 商户维度）
// | GET  kefu/session/detail  单会话消息（分页）
// | POST kefu/reply           回复买家（幂等+审计；只落站内消息表，不真发微信）
// | GET  notice/list          站内通知列表（收件箱 / 已发公告流水）
// | POST notice/send          发公告（全部/指定角色/指定商户；幂等+审计）
// | 控制器只做：参数收集 → Service → 统一信封；不含任何 SQL。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6KefuNoticeService;
use app\common\services\v6\V6RestSupport;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class KefuNotice extends BaseController
{
    /** @var V6KefuNoticeService */
    private $svc;

    public function __construct(App $app, V6KefuNoticeService $svc)
    {
        parent::__construct($app);
        $this->svc = $svc;
    }

    /** GET /v6/api/kefu/session/list */
    public function sessionList()
    {
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        /* 2026-12-22 客服 P0：新增 need_reply（待回=最后一条是买家）、state（pending|overdue|all 语义别名）、
         * sort=wait（按等待时长降序）。只加白名单，不改既有参数行为。 */
        $params = $this->params(['queue', 'mer_id', 'only_unread', 'keyword', 'overdue', 'need_reply', 'state', 'sort']);
        $params['page'] = $page;
        $params['pageSize'] = $pageSize;
        $res = $this->svc->sessionList($params, $this->adminInfo());
        return $this->respond('v6/kefu/session/list', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /v6/api/kefu/session/detail */
    public function sessionDetail()
    {
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $params = $this->params(['mer_id', 'uid', 'mark_read']);
        $params['page'] = $page;
        $params['pageSize'] = $pageSize;
        $res = $this->svc->sessionDetail($params, $this->adminInfo());
        return $this->respond('v6/kefu/session/detail', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    /** POST /v6/api/kefu/reply */
    public function reply()
    {
        $params = $this->params(['mer_id', 'uid', 'content', 'service_id', 'request_id']);
        $res = $this->svc->reply($params, $this->adminInfo(), $this->adminId());
        return $this->respondWrite('v6/kefu/reply', $res);
    }

    /** GET /v6/api/notice/list */
    public function noticeList()
    {
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $params = $this->params(['view', 'category', 'is_read', 'priority', 'keyword', 'date_from', 'date_to']);
        $params['page'] = $page;
        $params['pageSize'] = $pageSize;
        $res = $this->svc->noticeList($params, $this->adminId());
        return $this->respond('v6/notice/list', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    /** POST /v6/api/notice/send */
    public function noticeSend()
    {
        $params = $this->params(['title', 'content', 'type', 'link', 'audience', 'role_ids', 'mer_ids', 'request_id']);
        $res = $this->svc->noticeSend($params, $this->adminInfo(), $this->adminId());
        return $this->respondWrite('v6/notice/send', $res);
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    /** 只收集白名单参数；数组型（role_ids/mer_ids）保持原样 */
    private function params(array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $v = $this->request->param($k, null);
            if (is_string($v)) $v = trim($v);
            $out[$k] = $v;
        }
        return $out;
    }

    private function adminInfo(): array
    {
        try {
            $a = $this->request->adminInfo();
            return is_array($a) ? $a : (array)$a;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function adminId(): int
    {
        try {
            return (int)$this->request->adminId();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function respond(string $api, array $res, array $ctx = [])
    {
        if (!empty($res['ok'])) {
            $this->trace($api, 200, array_merge($ctx, ['degraded' => $res['degraded'] ?? []]));
            return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
                'degraded_detail' => (array)($res['degraded_detail'] ?? []),
            ]);
        }
        $http = (int)($res['http'] ?? 400);
        $code = (string)($res['code'] ?? 'PARAM_INVALID');
        $msg = (string)($res['msg'] ?? '参数错误');
        $data = (array)($res['data'] ?? []);
        if (isset($res['field']) && $res['field'] !== '') $data['field'] = (string)$res['field'];
        $this->trace($api, $http, array_merge($ctx, ['code' => $code, 'field' => $data['field'] ?? '']));
        return V6Support::err($http, $code, $msg, $data ?: null);
    }

    private function respondWrite(string $api, array $res)
    {
        // 参数校验/权限前置失败走统一错误信封（未进入幂等执行器时没有 write 标记）
        if (empty($res['write'])) {
            return $this->respond($api, $res);
        }
        $http = (int)($res['http'] ?? 500);
        $body = (array)($res['body'] ?? []);
        $this->trace($api, $http, ['replayed' => (bool)($res['replayed'] ?? false)]);
        return json($body, $http);
    }

    private function trace(string $api, int $http, array $ctx): void
    {
        try {
            Log::info('[v6w4.kefu] ' . $api, array_merge([
                'http' => $http,
                'admin_id' => $this->adminId(),
                'at' => date('Y-m-d H:i:s'),
            ], $ctx));
        } catch (\Throwable $e) {
        }
    }
}
