<?php
// +----------------------------------------------------------------------
// | 每食达 AI 服务（阿里云百炼 / DashScope OpenAI 兼容接口）
// | 文本：qwen-plus（性价比）；视觉：qwen3-vl-plus；生图：wan2.2-t2i-flash
// | 密钥只从环境变量读取，不入库、不落文档
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class MeishidaAiService
{
    private function cfg(): array
    {
        // 优先读独立密钥文件（不入库、不进 git）：runtime/msd_ai_key.json
        $file = root_path() . 'runtime/msd_ai_key.json';
        if (is_file($file)) {
            $j = json_decode((string)@file_get_contents($file), true);
            if (is_array($j) && !empty($j['key'])) {
                return [
                    'key'  => (string)$j['key'],
                    'base' => (string)($j['base'] ?? 'https://dashscope.aliyuncs.com/compatible-mode/v1'),
                    'text' => (string)($j['text'] ?? 'qwen-plus'),
                    'vl'   => (string)($j['vl'] ?? 'qwen3-vl-plus'),
                    'img'  => (string)($j['image'] ?? 'wan2.2-t2i-flash'),
                ];
            }
        }
        return [
            'key'   => (string)(getenv('DASHSCOPE_API_KEY') ?: ''),
            'base'  => (string)(getenv('DASHSCOPE_BASE') ?: 'https://dashscope.aliyuncs.com/compatible-mode/v1'),
            'text'  => (string)(getenv('AI_TEXT_MODEL') ?: 'qwen-plus'),
            'vl'    => (string)(getenv('AI_VISION_MODEL') ?: 'qwen3-vl-plus'),
            'img'   => (string)(getenv('AI_IMAGE_MODEL') ?: 'wan2.2-t2i-flash'),
        ];
    }

    public function enabled(): bool
    {
        $c = $this->cfg();
        return $c['key'] !== '';
    }

    /** 文本对话 */
    public function chat(string $prompt, string $system = '', float $temperature = 0.4, int $maxTokens = 800): array
    {
        $c = $this->cfg();
        if ($c['key'] === '') { return ['ok' => false, 'msg' => 'AI 未配置（DASHSCOPE_API_KEY 为空）']; }
        $messages = [];
        if ($system !== '') { $messages[] = ['role' => 'system', 'content' => $system]; }
        $messages[] = ['role' => 'user', 'content' => $prompt];
        return $this->post($c['base'] . '/chat/completions', [
            'model' => $c['text'], 'messages' => $messages,
            'temperature' => $temperature, 'max_tokens' => $maxTokens,
        ]);
    }

    /** 视觉识别（图片 URL 或 data URI） */
    public function vision(string $imageUrl, string $prompt): array
    {
        $c = $this->cfg();
        if ($c['key'] === '') { return ['ok' => false, 'msg' => 'AI 未配置（DASHSCOPE_API_KEY 为空）']; }
        return $this->post($c['base'] . '/chat/completions', [
            'model' => $c['vl'],
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $prompt],
                    ['type' => 'image_url', 'image_url' => ['url' => $imageUrl]],
                ],
            ]],
            'temperature' => 0.1, 'max_tokens' => 800,
        ]);
    }

    /** 文本生图（通义万相） */
    public function textToImage(string $prompt, string $size = '1024*1024'): array
    {
        $c = $this->cfg();
        if ($c['key'] === '') { return ['ok' => false, 'msg' => 'AI 未配置（DASHSCOPE_API_KEY 为空）']; }
        return $this->post('https://dashscope.aliyuncs.com/api/v1/services/aigc/text2image/image-synthesis', [
            'model' => $c['img'],
            'input' => ['prompt' => $prompt],
            'parameters' => ['size' => $size, 'n' => 1],
        ], ['X-DashScope-Async: enable']);
    }

    /** 查询异步生图任务：PENDING/RUNNING/SUCCEEDED/FAILED，成功返回图片 URL */
    public function imageTask(string $taskId): array
    {
        $c = $this->cfg();
        if ($c['key'] === '' || $taskId === '') return ['ok' => false, 'msg' => '参数或 AI 配置缺失'];
        $url = 'https://dashscope.aliyuncs.com/api/v1/tasks/' . rawurlencode($taskId);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $c['key']],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $code >= 400) return ['ok' => false, 'msg' => '查询失败：' . ($err ?: ('HTTP ' . $code))];
        $j = json_decode((string)$resp, true) ?: [];
        $out = $j['output'] ?? [];
        $status = (string)($out['task_status'] ?? 'UNKNOWN');
        $image = (string)($out['results'][0]['url'] ?? '');
        return ['ok' => true, 'status' => $status, 'image_url' => $image, 'output' => $out];
    }

    private function post(string $url, array $body, array $extraHeaders = []): array
    {
        $c = $this->cfg();
        $ch = curl_init($url);
        $headers = array_merge(['Content-Type: application/json', 'Authorization: Bearer ' . $c['key']], $extraHeaders);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => $headers,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) { return ['ok' => false, 'msg' => 'AI 请求失败：' . $err]; }
        $j = json_decode($raw, true);
        if ($code !== 200) {
            $msg = $j['error']['message'] ?? ('HTTP ' . $code);
            $friendly = 'AI 服务不可用：' . $msg;
            if (stripos($msg, 'AccessDenied') !== false || stripos($msg, 'Unpurchased') !== false) {
                $friendly = 'AI 模型未开通：请到阿里云百炼控制台「开通/购买」对应模型（' . ($j['error']['code'] ?? '') . '）';
            }
            return ['ok' => false, 'code' => $code, 'msg' => $friendly, 'raw' => $raw];
        }
        return ['ok' => true, 'data' => $j];
    }
}
