<?php
// +----------------------------------------------------------------------
// | 每食达二开：入驻三阶段状态
// | 路由：GET /api/meishida/join/apply/state
// | 说明：同一 uid 只保留一份进行中申请；返回阶段、草稿、提交/审核/商品状态
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\JoinTokenService;
use crmeb\basic\BaseController;
use think\facade\Db;

class JoinApplyController extends BaseController
{
    private function auth(): array
    {
        $token = trim((string)$this->request->header('x-join-token', ''));
        if ($token === '') $token = trim((string)$this->request->param('join_token', ''));
        return app()->make(JoinTokenService::class)->resolve($token);
    }

    /** 三阶段状态：当前阶段、完成标记、草稿、商品/保证金状态 */
    public function state()
    {
        try {
            $auth = $this->auth();
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
        $uid = (int)($auth['uid'] ?? 0);
        $apply = Db::name('meishida_beta_apply')
            ->where('uid', $uid)
            ->whereIn('status', [0, 1, 3])
            ->order('id desc')
            ->find();
        $draft = Db::name('meishida_join_draft')->where('uid', $uid)->find();

        $payload = [];
        if ($draft) {
            $payload = json_decode((string)($draft['payload_json'] ?? '{}'), true) ?: [];
        }
        $stage = 1;
        $stage1Done = 0;
        $stage2Done = 0;
        $status = -1;
        $submitted = false;
        $applyId = 0;
        $applyPayload = null;
        if ($apply) {
            $applyId = (int)$apply['id'];
            $stage1Done = (int)($apply['stage1_done'] ?? 0);
            $stage2Done = (int)($apply['stage2_done'] ?? 0);
            $stage = (int)($apply['apply_stage'] ?? 1);
            $status = (int)$apply['status'];
            $submitted = !empty($apply['submit_time']) || $status >= 0;
            $applyPayload = [
                'mer_name' => (string)($apply['mer_name'] ?? ''),
                'category' => (string)($apply['category'] ?? ''),
                'mer_type' => (string)($apply['mer_type'] ?? ''),
                'city' => (string)($apply['city'] ?? ''),
                'contact_name' => (string)($apply['contact_name'] ?? ''),
                'phone' => (string)($apply['phone'] ?? ''),
                'wechat' => (string)($apply['wechat'] ?? ''),
                'contact_phone' => (string)($apply['contact_phone'] ?? ''),
                'contact_wechat' => (string)($apply['contact_wechat'] ?? ''),
                'service_time' => (string)($apply['service_time'] ?? ''),
                'brand' => (string)($apply['brand'] ?? ''),
                'contact_show' => (int)($apply['contact_show'] ?? 0),
                'wechat_qr' => (string)($apply['wechat_qr'] ?? ''),
                'images' => json_decode((string)($apply['images'] ?? '[]'), true) ?: [],
                'qualifications' => json_decode((string)($apply['qualifications_json'] ?? '{}'), true) ?: [],
                'profile' => json_decode((string)($apply['profile_json'] ?? '{}'), true) ?: [],
                'sites' => Db::name('meishida_join_site')->where('apply_id', $applyId)->select()->toArray(),
                'products' => [],
            ];
        }
        $next = $stage1Done ? ($stage2Done ? 3 : 2) : 1;
        // 已开通商户兜底：当前申请未回写 mer_id 时，按手机号取已有商户，保证阶段3可进入
        $merId = $apply ? (int)($apply['mer_id'] ?? 0) : 0;
        if ($merId <= 0) {
            $phone = (string)($apply['phone'] ?? ($auth['phone'] ?? ''));
            if ($phone !== '') {
                $ma = Db::name('merchant_admin')->where('account', $phone)->field('mer_id')->find();
                if ($ma) $merId = (int)$ma['mer_id'];
            }
        }

        return app('json')->success([
            'uid' => $uid,
            'apply_id' => $applyId,
            'stage' => $stage,
            'next_stage' => $next,
            'stage1_done' => $stage1Done,
            'stage2_done' => $stage2Done,
            'submitted' => $submitted,
            'status' => $status,
            'status_text' => [0 => '待审核', 1 => '跟进中/需补充', 2 => '已通过', 3 => '需补件'][$status] ?? '未提交',
            'return' => $status === 3 ? [
                'stage' => (int)($apply['return_stage'] ?? 0),
                'reason' => (string)($apply['return_reason'] ?? ''),
                'items' => json_decode((string)($apply['return_items_json'] ?? '[]'), true) ?: [],
                'time' => (string)($apply['return_time'] ?? ''),
                'count' => (int)($apply['resubmit_count'] ?? 0),
            ] : null,
            'product_state' => (int)($apply['product_state'] ?? 0),
            'deposit_state' => (int)($apply['deposit_state'] ?? 0),
            'mer_id' => $merId,
            'apply' => $applyPayload,
            'draft' => $payload ? ['payload' => $payload, 'saved_at' => (string)($draft['update_time'] ?? ''), 'version' => (int)($draft['version'] ?? 1)] : null,
            'links' => [
                'stage1' => '/apply/shop',
                'stage2' => '/apply/site',
                'stage3' => '/apply/product',
                'status' => '/apply/status',
                'product' => '/product/home',
            ],
        ]);
    }
}
