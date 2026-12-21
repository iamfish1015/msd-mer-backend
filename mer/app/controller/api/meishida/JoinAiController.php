<?php
// +----------------------------------------------------------------------
// | 每食达二开：P3 入驻 AI 梳理助手接口
// | 路由：POST /api/meishida/join/ai/chat
// | 鉴权：join_token；限频：同 uid 每小时 30 次、每日 100 次。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\JoinAiService;
use app\common\services\meishida\JoinTokenService;
use crmeb\basic\BaseController;
use think\exception\ValidateException;
use think\facade\Cache;

class JoinAiController extends BaseController
{
    public function chat()
    {
        $auth = $this->auth();
        $uid = (int)$auth['uid'];

        $message = trim((string)$this->request->param('message', ''));
        if ($message === '') throw new ValidateException('请输入要整理的内容');
        if (mb_strlen($message) > 2000) throw new ValidateException('单次输入最多 2000 字');

        $hourKey = 'msd_join_ai_hour_' . $uid . '_' . date('YmdH');
        $dayKey = 'msd_join_ai_day_' . $uid . '_' . date('Ymd');
        if ((int)Cache::get($hourKey, 0) >= 30) throw new ValidateException('AI 使用太频繁，请稍后再试');
        if ((int)Cache::get($dayKey, 0) >= 100) throw new ValidateException('今日 AI 次数已达上限，请明日再试');
        Cache::set($hourKey, (int)Cache::get($hourKey, 0) + 1, 3600);
        Cache::set($dayKey, (int)Cache::get($dayKey, 0) + 1, 86400);

        $draft = $this->cleanDraft($this->request->param('draft', []));
        $sessionId = (int)$this->request->param('session_id', 0);

        /** @var JoinAiService $service */
        $service = app()->make(JoinAiService::class);
        $result = $service->chat($auth, $sessionId, $message, $draft);
        return app('json')->success($result);
    }

    private function auth(): array
    {
        $token = (string)$this->request->header('x-join-token', '');
        if ($token === '') $token = (string)$this->request->param('join_token', '');
        if ($token === '') $token = (string)$this->request->post('join_token', '');
        return app()->make(JoinTokenService::class)->resolve(trim($token));
    }

    /**
     * 只向前端/模型提供业务资料；手机号、微信、联系人不进入 AI。
     */
    private function cleanDraft($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) $raw = [];

        $sites = [];
        if (is_array($raw['sites'] ?? null)) {
            foreach (array_slice($raw['sites'], 0, 10) as $s) {
                if (!is_array($s)) continue;
                $sites[] = [
                    'site_type' => mb_substr(trim((string)($s['site_type'] ?? '')), 0, 20),
                    'site_name' => mb_substr(trim((string)($s['site_name'] ?? '')), 0, 60),
                    'city' => mb_substr(trim((string)($s['city'] ?? '')), 0, 30),
                    'district' => mb_substr(trim((string)($s['district'] ?? '')), 0, 30),
                    'address' => mb_substr(trim((string)($s['address'] ?? '')), 0, 120),
                    'area' => mb_substr(trim((string)($s['area'] ?? '')), 0, 60),
                    'capacity' => mb_substr(trim((string)($s['capacity'] ?? '')), 0, 60),
                ];
            }
        }

        $names = [];
        if (is_array($raw['product_names'] ?? null)) {
            foreach (array_slice($raw['product_names'], 0, 20) as $n) {
                $n = trim((string)$n);
                if ($n !== '') $names[] = mb_substr($n, 0, 60);
            }
        }
        $delivery = [];
        if (is_array($raw['delivery'] ?? null)) {
            foreach ($raw['delivery'] as $d) {
                $d = trim((string)$d);
                if (in_array($d, ['全国物流', '同城配送', '自配送'], true) && !in_array($d, $delivery, true)) $delivery[] = $d;
            }
        }

        return [
            'mer_name' => mb_substr(trim((string)($raw['mer_name'] ?? '')), 0, 60),
            'category' => mb_substr(trim((string)($raw['category'] ?? '')), 0, 60),
            'mer_type' => mb_substr(trim((string)($raw['mer_type'] ?? '')), 0, 30),
            'city' => mb_substr(trim((string)($raw['city'] ?? '')), 0, 60),
            'brand' => mb_substr(trim((string)($raw['brand'] ?? '')), 0, 60),
            'advantages' => mb_substr(trim((string)($raw['advantages'] ?? '')), 0, 500),
            'cold_chain' => mb_substr(trim((string)($raw['cold_chain'] ?? '')), 0, 255),
            'settlement' => mb_substr(trim((string)($raw['settlement'] ?? '')), 0, 20),
            'invoice' => (int)($raw['invoice'] ?? 0) === 1 ? 1 : 0,
            'delivery' => $delivery,
            'operation' => mb_substr(trim((string)($raw['operation'] ?? '')), 0, 300),
            'launch_time' => mb_substr(trim((string)($raw['launch_time'] ?? '')), 0, 20),
            'sites' => $sites,
            'product_count' => max(0, (int)($raw['product_count'] ?? 0)),
            'product_names' => $names,
        ];
    }
}
