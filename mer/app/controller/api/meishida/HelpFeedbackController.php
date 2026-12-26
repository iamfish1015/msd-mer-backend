<?php
// +----------------------------------------------------------------------
// | 每食达 · 小程序帮助中心埋点转发
// | 背景：小程序 request 合法域名里只有 api / mer / test.mer（没有 help.simadongpin.com），
// |       小程序把「文章有用/没用 + 搜索无结果词」发到同源 https://mer.simadongpin.com/api/meishida/help-feedback，
// |       这里校验后原样转发到 https://help.simadongpin.com/api/feedback（帮助站 feedback.log 与反馈看板口径不变）。
// |       注：帮助站 nginx 以 $remote_addr 记 IP（即本服务容器 IP），限流按该 IP 80 次/10 分钟；
// |       若以后把 help.simadongpin.com 加入小程序 request 合法域名，可改回小程序直连。
// |   POST /api/meishida/help-feedback
// |     { kind: 'vote', article, vote: 'up'|'down' }
// |     { kind: 'search_empty', q, role: 'all'|'buyer'|'merchant'|'manual' }
// | 匿名即可（与帮助站网页端 /api/feedback 一致）；埋点尽力而为，转发失败不抛错。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use crmeb\basic\BaseController;
use think\App;

class HelpFeedbackController extends BaseController
{
    private const GATEWAY = 'https://help.simadongpin.com/api/feedback';

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function feedback()
    {
        $kind = (string)$this->request->param('kind', '');
        $payload = ['kind' => $kind];
        if ($kind === 'vote') {
            $article = trim((string)$this->request->param('article', ''));
            $vote = (string)$this->request->param('vote', '');
            if (!preg_match('#^[a-z0-9][a-z0-9/_-]{1,80}$#', $article) || !in_array($vote, ['up', 'down'], true)) {
                return app('json')->fail('参数不正确');
            }
            $payload['article'] = $article;
            $payload['vote'] = $vote;
        } elseif ($kind === 'search_empty') {
            $q = trim(preg_replace('/\s+/u', ' ', (string)$this->request->param('q', '')));
            if (function_exists('mb_substr')) {
                $q = mb_substr($q, 0, 60);
            }
            if ($q === '') {
                return app('json')->fail('请输入搜索词');
            }
            $role = (string)$this->request->param('role', 'all');
            if (!in_array($role, ['all', 'buyer', 'merchant', 'manual'], true)) {
                $role = 'all';
            }
            $payload['q'] = $q;
            $payload['role'] = $role;
        } else {
            return app('json')->fail('未知类型');
        }

        $this->forward($payload);
        return app('json')->success(['ok' => true]);
    }

    /** 转发到帮助站网关：connect 2s / total 4s，失败静默（埋点不阻断小程序） */
    private function forward(array $payload): void
    {
        try {
            $ch = curl_init(self::GATEWAY);
            if (!$ch) {
                return;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_NOSIGNAL => true,
            ]);
            curl_exec($ch);
            curl_close($ch);
        } catch (\Throwable $e) {
            // 埋点失败静默
        }
    }
}
