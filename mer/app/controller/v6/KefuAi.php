<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「客服 AI 助手」控制器（P0）
// +----------------------------------------------------------------------
// | POST kefu/ai/suggest   话术推荐（入参 session_id + last_messages；返回 3 条草稿，不发送）
// | POST kefu/ai/summary   智能摘要（长对话 >5 条 → 买家想要什么）
// | GET  kefu/kb/list      话术知识库列表（平台后台维护）
// | POST kefu/kb/save      新增/编辑话术（幂等 + 审计）
// | POST kefu/kb/remove    删除话术（软删，幂等 + 审计）
// |
// | 控制器只做：白名单收参 → Service → 统一信封；不含任何 SQL。
// | 权限：读 kefu.view / 写 kefu.reply（与既有客服接口同一套码，不新增权限码、不做权限迁移）。
// | 红线：本控制器**没有任何发送消息的入口** —— 推荐只回草稿，发送仍走 POST /v6/api/kefu/reply，
// |       由运营在页面上确认后触发。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6KefuAiService;
use app\common\services\v6\V6RestSupport;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;
use think\facade\Log;

class KefuAi extends BaseController
{
    /** @var V6KefuAiService */
    private $svc;

    public function __construct(App $app, V6KefuAiService $svc)
    {
        parent::__construct($app);
        $this->svc = $svc;
    }

    /** POST /v6/api/kefu/ai/suggest */
    public function suggest()
    {
        $params = $this->params(['session_id', 'mer_id', 'uid', 'last_messages', 'force_refresh', 'request_id']);
        $res = $this->svc->suggest($params, $this->adminInfo());
        return $this->respond('v6/kefu/ai/suggest', $res);
    }

    /** POST /v6/api/kefu/ai/summary */
    public function summary()
    {
        $params = $this->params(['session_id', 'mer_id', 'uid', 'last_messages', 'force_refresh', 'request_id']);
        $res = $this->svc->summary($params, $this->adminInfo());
        return $this->respond('v6/kefu/ai/summary', $res);
    }

    /** GET /v6/api/kefu/kb/list */
    public function kbList()
    {
        [$page, $pageSize] = V6RestSupport::pageParams($this->request);
        $params = $this->params(['keyword', 'category', 'is_enabled']);
        $params['page'] = $page;
        $params['pageSize'] = $pageSize;
        $res = $this->svc->kbList($params);
        return $this->respond('v6/kefu/kb/list', $res, ['page' => $page, 'pageSize' => $pageSize]);
    }

    /** POST /v6/api/kefu/kb/save */
    public function kbSave()
    {
        $params = $this->params(['kb_id', 'category', 'question', 'answer', 'keywords', 'is_enabled', 'sort', 'request_id']);
        $admin = $this->adminInfo();
        $adminId = $this->adminId();
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'request_id' => (string)($params['request_id'] ?? '')];
        $res = V6WriteSupport::run('kefu.kb.save', 'platform', $params, $meta, function () use ($params, $adminId, $admin) {
            return Db::transaction(function () use ($params, $adminId, $admin) {
                $saved = $this->svc->kbSave($params, $adminId);
                V6RestSupport::audit('kefu.kb.save', V6RestSupport::auditCtx($admin, $adminId), [
                    'target' => ['type' => 'kefu_kb', 'id' => (int)($saved['data']['kb_id'] ?? 0)],
                    'after' => [
                        'question' => (string)($params['question'] ?? ''),
                        'category' => (string)($params['category'] ?? ''),
                        'is_enabled' => (int)($params['is_enabled'] ?? 1),
                    ],
                    'remark' => '客服话术库保存',
                ]);
                return $saved;
            });
        });
        return $this->respondWrite('v6/kefu/kb/save', $res);
    }

    /** POST /v6/api/kefu/kb/remove */
    public function kbRemove()
    {
        $params = $this->params(['kb_id', 'request_id']);
        $admin = $this->adminInfo();
        $adminId = $this->adminId();
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'request_id' => (string)($params['request_id'] ?? '')];
        $res = V6WriteSupport::run('kefu.kb.remove', 'platform', $params, $meta, function () use ($params, $adminId, $admin) {
            return Db::transaction(function () use ($params, $adminId, $admin) {
                $out = $this->svc->kbRemove($params);
                V6RestSupport::audit('kefu.kb.remove', V6RestSupport::auditCtx($admin, $adminId), [
                    'target' => ['type' => 'kefu_kb', 'id' => (int)($params['kb_id'] ?? 0)],
                    'before' => ['question' => (string)($out['data']['question'] ?? '')],
                    'remark' => '客服话术库删除（软删）',
                ]);
                return $out;
            });
        });
        return $this->respondWrite('v6/kefu/kb/remove', $res);
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    /** 只收集白名单参数；数组型（last_messages）保持原样 */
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
        if (!isset($res['body'])) {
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
            Log::info('[v6kefu.ai] ' . $api, array_merge([
                'http' => $http,
                'admin_id' => $this->adminId(),
                'at' => date('Y-m-d H:i:s'),
            ], $ctx));
        } catch (\Throwable $e) {
        }
    }
}
