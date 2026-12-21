<?php
// +----------------------------------------------------------------------
// | 每食达二开：入驻资料草稿（实时保存 / 恢复 / 清除）
// | 鉴权：join_token；每个 uid 仅一份草稿；默认保留 30 天。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use crmeb\basic\BaseController;
use app\common\services\meishida\JoinTokenService;
use think\facade\Db;

class JoinDraftController extends BaseController
{
    const MAX_BYTES = 2097152; // 2MB
    const TTL_DAYS = 30;

    private function auth(): array
    {
        $token = trim((string)($this->request->header('x-join-token', '') ?: $this->request->param('join_token', '')));
        return app()->make(JoinTokenService::class)->resolve($token);
    }

    public function load()
    {
        try {
            $auth = $this->auth();
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
        $uid = (int)$auth['uid'];
        $row = Db::name('meishida_join_draft')->where('uid', $uid)->find();
        if (!$row) return app('json')->success(['draft' => null]);
        if (!empty($row['expire_time']) && strtotime((string)$row['expire_time']) < time()) {
            Db::name('meishida_join_draft')->where('uid', $uid)->delete();
            return app('json')->success(['draft' => null]);
        }
        $payload = json_decode((string)($row['payload_json'] ?? '{}'), true);
        $savedAt = (string)($row['update_time'] ?? '');
        if ($savedAt !== '') {
            $ts = strtotime($savedAt);
            if ($ts !== false) $savedAt = date('c', $ts);
        }
        return app('json')->success([
            'draft' => is_array($payload) ? $payload : null,
            'saved_at' => $savedAt,
            'version' => (int)($row['version'] ?? 0),
        ]);
    }

    public function save()
    {
        try {
            $auth = $this->auth();
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
        $uid = (int)$auth['uid'];
        $phone = (string)$auth['phone'];
        $data = $this->request->post();
        $payload = $data['payload'] ?? [];
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }
        if (!is_array($payload)) {
            return app('json')->fail('草稿格式不正确');
        }
        unset($payload['join_token']);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($json === false) return app('json')->fail('草稿保存失败，请重试');
        if (strlen($json) > self::MAX_BYTES) return app('json')->fail('草稿内容过大，请压缩图片或减少内容');

        $now = date('Y-m-d H:i:s');
        $expire = date('Y-m-d H:i:s', time() + self::TTL_DAYS * 86400);
        $row = Db::name('meishida_join_draft')->where('uid', $uid)->find();
        if ($row) {
            $version = (int)$row['version'] + 1;
            Db::name('meishida_join_draft')->where('uid', $uid)->update([
                'phone' => $phone,
                'payload_json' => $json,
                'version' => $version,
                'update_time' => $now,
                'expire_time' => $expire,
            ]);
        } else {
            $version = 1;
            Db::name('meishida_join_draft')->insert([
                'uid' => $uid,
                'phone' => $phone,
                'payload_json' => $json,
                'version' => $version,
                'create_time' => $now,
                'update_time' => $now,
                'expire_time' => $expire,
            ]);
        }
        return app('json')->success(['saved_at' => $now, 'version' => $version]);
    }

    public function clear()
    {
        try {
            $auth = $this->auth();
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
        $n = Db::name('meishida_join_draft')->where('uid', (int)$auth['uid'])->delete();
        return app('json')->success(['deleted' => $n]);
    }
}
