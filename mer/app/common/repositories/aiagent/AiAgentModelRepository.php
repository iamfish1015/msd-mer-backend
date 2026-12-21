<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------


namespace app\common\repositories\aiagent;


use app\common\dao\aiagent\AiModelDao;
use app\common\model\aiagent\AiAgentTask;
use app\common\repositories\BaseRepository;
use think\facade\Db;
use think\facade\Cache;
use crmeb\services\AccessTokenServeService;
use Throwable;

/**
 * 商户自建 AI 模型配置
 *
 * Class AiAgentModelRepository
 * @package app\common\repositories\aiagent
 */
class AiAgentModelRepository extends BaseRepository
{

    public function __construct(AiModelDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * 商户可用模型列表。
     * @param int $merId
     * @return array
     */
    public function merList(int $merId): array
    {
        return $this->dao->merList($merId);
    }

    /**
     * 按商户查找未删除模型；不存在时返回 null。
     */
    public function find(int $id, int $merId): ?array
    {
        return $this->dao->findMer($id, $merId);
    }

    /** 管理列表包含停用项，但绝不返回密钥。 */
    public function list(int $merId): array
    {
        $rows = $this->dao->allMerList($merId);
        $hasEnabledModel = false;
        foreach ($rows as &$row) {
            if ((int)$row['status'] === 1) $hasEnabledModel = true;
            $row['has_api_key'] = !empty($row['api_key']);
            unset($row['api_key']);
        }
        unset($row);
        // 一号通统一使用平台凭证（mer_id=0）；仅返回状态，不返回凭证或 token。
        $configurationStatus = 'unknown';
        $configured = null;
        try {
            $config = merchantConfig(0, ['serve_account', 'serve_token']);
            $account = trim((string)($config['serve_account'] ?? ''));
            $secret = trim((string)($config['serve_token'] ?? ''));
            $configured = $account !== '' && $secret !== '';
            $configurationStatus = $configured ? 'unavailable' : 'unconfigured';
            if ($configured) {
                try {
                    $connection = $this->yihaotongConnection($merId);
                    if ($connection['api_key'] !== '') $configurationStatus = 'ready';
                } catch (Throwable $e) {
                    // 已配置但验证失败，不能误判为未配置，也不暴露上游异常内容。
                }
            }
        } catch (Throwable $e) {
            // 配置读取失败保持 unknown，前端提供重试入口。
        }
        array_unshift($rows, [
            'id' => 0, 'name' => '一号通 AI', 'model' => '由一号通平台决定',
            'provider' => '一号通', 'protocol' => 'yihaotong', 'virtual' => true,
            'configured' => $configured, 'enabled' => $configurationStatus === 'ready', 'configuration_status' => $configurationStatus,
            'supports_tools' => 0, 'supports_vision' => 0, 'status' => 1,
            'is_default' => $hasEnabledModel ? 0 : 1,
        ]);
        return $rows;
    }

    /** 一号通统一使用平台凭证（mer_id=0）；凭证变更自动使用新缓存键。$merId 仅保留调用签名兼容。 */
    public function yihaotongConnection(int $merId): array
    {
        $config = merchantConfig(0, ['serve_account', 'serve_token']);
        $account = trim((string)($config['serve_account'] ?? ''));
        $secret = trim((string)($config['serve_token'] ?? ''));
        if ($account === '' || $secret === '') throw new \RuntimeException('请先配置平台一号通账户');
        $cacheKey = 'ai:yihaotong:key:0:' . hash('sha256', $account . ':' . $secret);
        $key = Cache::get($cacheKey);
        if (!is_string($key) || $key === '') {
            try {
                $service = new AccessTokenServeService(['account' => $account, 'secret' => $secret, 'merId' => 0]);
                // 不调用会在验证异常时退出账户的通用 httpRequest，保持配置检查只读。
                $curl = curl_init($service->get('chat/apikey'));
                curl_setopt_array($curl, [CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => json_encode(['name' => 'CRMEB平台AI', 'days' => 0], JSON_UNESCAPED_UNICODE),
                    CURLOPT_HTTPHEADER => ['Authorization:Bearer-' . $service->getToken(), 'Content-Type: application/json'],
                    CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20,
                    CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false]);
                try {
                    $response = curl_exec($curl);
                    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                } finally { curl_close($curl); }
                $result = json_decode((string)$response, true);
                if ($status !== 200 || !is_array($result) || ($result['status'] ?? 0) !== 200) throw new \RuntimeException('AI key request failed');
                $key = trim((string)($result['data']['key'] ?? ''));
                if ($key === '') throw new \RuntimeException('Empty AI key');
                Cache::set($cacheKey, $key, 3600);
            } catch (Throwable $e) {
                throw new \RuntimeException('获取一号通 AI 凭证失败，请检查账户配置或稍后重试');
            }
        }
        return ['base_url' => 'https://api.crmeb.net/v1', 'api_key' => $key, 'full_url' => 0];
    }

    /** 获取模型 ID；出站地址沿用 AI 安全设置，编辑态密钥仅从本店模型读取。 */
    public function fetchModels(int $merId, array $data): array
    {
        $isYihaotong = ($data['protocol'] ?? '') === 'yihaotong';
        if ($isYihaotong) $data = array_merge($data, $this->yihaotongConnection($merId));
        elseif (empty($data['api_key']) && !empty($data['id'])) {
            $existing = $this->find((int)$data['id'], $merId);
            if ($existing && ($existing['provider'] ?? '') === ($data['provider'] ?? '')) $data['api_key'] = $existing['api_key'];
        }
        $key = trim((string)($data['api_key'] ?? ''));
        $base = rtrim(trim((string)($data['base_url'] ?? '')), '/');
        if ($key === '' || $base === '') throw new \RuntimeException('请先填写请求地址和 API 密钥');
        if (!empty($data['full_url'])) {
            if (!str_ends_with($base, '/chat/completions')) throw new \RuntimeException('获取模型时，完整地址须以 /chat/completions 结尾');
            $base = substr($base, 0, -strlen('/chat/completions'));
        }
        $url = $base . '/models';
        $network = app()->make(AiAgentSettingsRepository::class)->resolveOutbound($merId, $url, 'model');
        $curl = curl_init($url);
        $body = '';
        curl_setopt_array($curl, [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_RESOLVE => $network['resolve'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 2097152) return 0;
                $body .= $chunk;
                return strlen($chunk);
            }]);
        try {
            $ok = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        } finally { curl_close($curl); }
        if ($ok === false || $status < 200 || $status >= 300) throw new \RuntimeException('获取模型失败，请检查账户权限、请求地址或网络后重试');
        $result = json_decode($body, true);
        if (!is_array($result) || !is_array($result['data'] ?? null)) throw new \RuntimeException('模型接口返回格式不正确');
        $models = [];
        foreach ($result['data'] as $row) {
            $id = is_array($row) ? trim((string)($row['id'] ?? '')) : '';
            if ($id === '' || strlen($id) > 128 || preg_match('/embedding|embed|rerank|whisper|tts|dall-e/i', $id)) continue;
            $models[$id] = ['id' => $id, 'name' => $id];
        }
        if (!$models) throw new \RuntimeException('未获取到可用的对话模型');
        return array_values($models);
    }

    /**
     * 保存模型配置；默认模型唯一，后保存者接管默认标记。
     * @param int $merId
     * @param array $data
     * @return int 模型 ID
     * @throws Throwable
     */
    public function save(int $merId, array $data): int
    {
        if (($data['protocol'] ?? '') === 'yihaotong') {
            $data = array_merge($data, $this->yihaotongConnection($merId), ['provider' => '一号通']);
        }
        try {
            $name = trim((string)($data['name'] ?? ''));
            $model = trim((string)($data['model'] ?? ''));
            $apiKey = trim((string)($data['api_key'] ?? ''));
            if (!preg_match('/[^\s\x{FEFF}]/u', $name) || !preg_match('/[^\s\x{FEFF}]/u', $model) || !preg_match('/[^\s\x{FEFF}]/u', $apiKey)) throw new \RuntimeException('模型名称、模型标识和 API Key 不能为空');
            $now = time();
            $row = [
                'mer_id' => $merId, 'name' => $name, 'protocol' => trim((string)($data['protocol'] ?? 'openai_compatible')), 'provider' => trim((string)($data['provider'] ?? '')),
                'model' => $model, 'base_url' => trim((string)($data['base_url'] ?? '')), 'full_url' => !empty($data['full_url']) ? 1 : 0,
                'api_key' => $apiKey, 'status' => isset($data['status']) ? (int)$data['status'] : 1, 'is_default' => !empty($data['is_default']) ? 1 : 0,
                'supports_tools' => !empty($data['supports_tools']) ? 1 : 0, 'supports_vision' => !empty($data['supports_vision']) ? 1 : 0,
                'context_window' => (int)($data['context_window'] ?? 0), 'max_tokens' => (int)($data['max_tokens'] ?? 2048), 'temperature' => (float)($data['temperature'] ?? 0.7),
                'sort' => (int)($data['sort'] ?? 0), 'is_del' => 0, 'create_time' => $now, 'update_time' => $now,
            ];
            $this->validateRow($row);
            $id = Db::transaction(function () use ($merId, $row) {
                if ($row['is_default']) $this->dao->clearDefault($merId);
                return $this->dao->insertData($row);
            });
            if ($id <= 0) throw new \RuntimeException('模型保存失败，请确认 AI 模型表已创建');
            return $id;
        } catch (Throwable $e) {
            if (in_array($e->getMessage(), ['模型名称、模型标识和 API Key 不能为空', '模型名称和模型 ID 不能为空', '当前仅支持 OpenAI 兼容协议', '请输入有效的 HTTP 或 HTTPS 请求地址', '模型配置内容过长', '模型参数超出允许范围'], true)) throw $e;
            \think\facade\Log::error('Merchant AI model save failed: ' . get_class($e));
            throw new \RuntimeException('模型保存失败，请确认 AI 模型表已创建');
        }
    }

    public function update(int $id, int $merId, array $data): void
    {
        $existing = $this->find($id, $merId);
        if (!$existing) throw new \RuntimeException('模型不存在');
        if (($existing['protocol'] ?? '') === 'yihaotong') {
            $data = array_merge($data, $this->yihaotongConnection($merId), ['protocol' => 'yihaotong', 'provider' => '一号通']);
        } elseif (($data['protocol'] ?? '') === 'yihaotong') {
            throw new \RuntimeException('编辑时不能更改模型类型');
        }
        $row = [
            'name' => trim((string)($data['name'] ?? '')),
            'protocol' => ($existing['protocol'] ?? '') === 'yihaotong' ? 'yihaotong' : 'openai_compatible',
            'provider' => trim((string)($data['provider'] ?? '')),
            'model' => trim((string)($data['model'] ?? '')),
            'base_url' => trim((string)($data['base_url'] ?? '')),
            'full_url' => !empty($data['full_url']) ? 1 : 0,
            'status' => !empty($data['status']) ? 1 : 0,
            'is_default' => !empty($data['is_default']) ? 1 : 0,
            'supports_tools' => !empty($data['supports_tools']) ? 1 : 0,
            'supports_vision' => !empty($data['supports_vision']) ? 1 : 0,
            'context_window' => (int)($data['context_window'] ?? 0),
            'max_tokens' => (int)($data['max_tokens'] ?? 2048),
            'temperature' => (float)($data['temperature'] ?? 0.7),
            'sort' => (int)($data['sort'] ?? 0),
            'update_time' => time(),
        ];
        $apiKey = trim((string)($data['api_key'] ?? ''));
        if ($apiKey === '' && ($existing['protocol'] ?? '') !== 'yihaotong' && $row['provider'] !== ($existing['provider'] ?? '')) throw new \RuntimeException('更换模型服务商时请重新填写 API 密钥');
        if ($apiKey !== '') $row['api_key'] = $apiKey;
        $this->validateRow($row);
        try {
            Db::transaction(function () use ($id, $merId, $row) {
                if ($row['is_default']) $this->dao->clearDefault($merId);
                $this->dao->updateMer($id, $merId, $row);
            });
        } catch (Throwable $e) {
            \think\facade\Log::error('Merchant AI model update failed: ' . get_class($e));
            throw new \RuntimeException('模型保存失败');
        }
    }

    public function delete(int $id, int $merId): void
    {
        $existing = $this->find($id, $merId);
        if (!$existing) throw new \RuntimeException('模型不存在');
        try {
            Db::transaction(function () use ($id, $merId) {
                $used = AiAgentTask::getDB()->where('mer_id', $merId)->where('model_id', $id)->where('is_del', 0)->count();
                if ($used) throw new \RuntimeException('该模型已被定时任务引用，请先删除或更换任务模型');
                $this->dao->updateMer($id, $merId, ['is_del' => 1, 'is_default' => 0, 'update_time' => time()]);
            });
        } catch (Throwable $e) {
            if ($e->getMessage() === '该模型已被定时任务引用，请先删除或更换任务模型') throw $e;
            \think\facade\Log::error('Merchant AI model delete failed: ' . get_class($e));
            throw new \RuntimeException('模型删除失败');
        }
    }

    private function validateRow(array $row): void
    {
        if (!preg_match('/[^\s\x{FEFF}]/u', $row['name']) || !preg_match('/[^\s\x{FEFF}]/u', $row['model'])) throw new \RuntimeException('模型名称和模型 ID 不能为空');
        if (!in_array($row['protocol'], ['openai_compatible', 'yihaotong'], true)) throw new \RuntimeException('当前仅支持 OpenAI 兼容协议');
        if (!filter_var($row['base_url'], FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($row['base_url'], PHP_URL_SCHEME)), ['http', 'https'], true)) {
            throw new \RuntimeException('请输入有效的 HTTP 或 HTTPS 请求地址');
        }
        if (mb_strlen($row['name']) > 32 || mb_strlen($row['model']) > 128 || strlen($row['base_url']) > 255 || mb_strlen($row['provider']) > 100 ||
            (isset($row['api_key']) && strlen($row['api_key']) > 512)) throw new \RuntimeException('模型配置内容过长');
        if ($row['temperature'] < 0 || $row['temperature'] > 2 || $row['max_tokens'] < 0 || $row['max_tokens'] > 128000 ||
            $row['context_window'] < 0 || $row['context_window'] > 10000000 || $row['sort'] < 0 || $row['sort'] > 9999) {
            throw new \RuntimeException('模型参数超出允许范围');
        }
    }
}
