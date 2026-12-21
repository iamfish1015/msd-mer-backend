<?php

namespace app\common\repositories\aiagent;

use app\common\model\system\config\SystemConfigValue;
use app\common\repositories\BaseRepository;
use think\facade\Db;

/** 商户 AI 安全与通知配置。敏感值只以 AES-GCM 密文存储。 */
class AiAgentSettingsRepository extends BaseRepository
{
    private const SECURITY_KEY = 'merchant_ai_security_settings';
    // config_key 最长 32 字符，沿用历史写入时截断后的键以保留已有配置。
    private const NOTIFICATION_KEY = 'merchant_ai_notification_setting';

    public function security(int $merId): array
    {
        $settings = $this->read($merId, self::SECURITY_KEY);
        return [
            'task_enabled' => (int)($settings['task_enabled'] ?? 1) === 1 ? 1 : 0,
            'chat_timeout' => max(60, min(1800, (int)($settings['chat_timeout'] ?? 300))),
            'audit_retention_days' => max(30, min(3650, (int)($settings['audit_retention_days'] ?? 180))),
            'model_private_network_allowlist' => implode("\n", (array)($settings['model_private_network_allowlist'] ?? [])),
            'mcp_private_network_allowlist' => implode("\n", (array)($settings['mcp_private_network_allowlist'] ?? [])),
            'updated_at' => (int)($settings['updated_at'] ?? 0),
        ];
    }

    public function saveSecurity(int $merId, array $data, int $adminId = 0): array
    {
        foreach (['chat_timeout' => [60, 1800], 'audit_retention_days' => [30, 3650]] as $field => $range) {
            if (array_key_exists($field, $data) && (filter_var($data[$field], FILTER_VALIDATE_INT) === false || (int)$data[$field] < $range[0] || (int)$data[$field] > $range[1])) throw new \RuntimeException($field === 'chat_timeout' ? '对话超时应为 60 至 1800 秒的整数' : '保留天数应为 30 至 3650 天的整数');
        }
        $before = $this->read($merId, self::SECURITY_KEY);
        $settings = [
            'task_enabled' => (int)($data['task_enabled'] ?? $before['task_enabled'] ?? 1) === 1 ? 1 : 0,
            'chat_timeout' => max(60, min(1800, (int)($data['chat_timeout'] ?? $before['chat_timeout'] ?? 300))),
            'audit_retention_days' => max(30, min(3650, (int)($data['audit_retention_days'] ?? $before['audit_retention_days'] ?? 180))),
            'model_private_network_allowlist' => $this->normalizePrivateNetworkList($data['model_private_network_allowlist'] ?? $before['model_private_network_allowlist'] ?? []),
            'mcp_private_network_allowlist' => $this->normalizePrivateNetworkList($data['mcp_private_network_allowlist'] ?? $before['mcp_private_network_allowlist'] ?? []),
            'updated_at' => time(),
        ];
        Db::transaction(function () use ($merId, $adminId, $before, $settings) {
            $this->write($merId, self::SECURITY_KEY, $settings);
            \app\common\model\aiagent\AiAgentSecurityAudit::getDB()->insert(['mer_id' => $merId, 'admin_id' => $adminId, 'before_value' => json_encode($before, JSON_UNESCAPED_UNICODE), 'after_value' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'create_time' => time()]);
        });
        return $this->security($merId);
    }

    /** 解析目标服务地址并固定 DNS 结果，避免私网白名单造成 DNS rebinding。 */
    public function resolveOutbound(int $merId, string $url, string $type): array
    {
        $parts = parse_url($url);
        if (!$parts || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
            throw new \RuntimeException('服务地址必须是有效的 HTTP/HTTPS URL');
        }
        if (isset($parts['user']) || isset($parts['pass'])) throw new \RuntimeException('服务地址不能包含用户名或密码');
        $resolveHost = strtolower(trim((string)$parts['host'], '[]'));
        $host = rtrim($resolveHost, '.');
        if ($host === '' || preg_match('/[\x00-\x20\\\\]/', $host)) throw new \RuntimeException('服务地址主机无效');
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
            throw new \RuntimeException('服务地址不能指向本机');
        }
        $service = $type === 'mcp' ? 'MCP 服务' : '模型服务';
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [];
        if (!$ips) {
            // DNS 短暂失败时最多查询两次，再通过系统解析器获取 IPv4；所有结果仍须经过下方安全校验。
            for ($attempt = 0; $attempt < 2 && !$ips; $attempt++) {
                $records = @dns_get_record($host, DNS_A + DNS_AAAA) ?: [];
                $ips = array_values(array_unique(array_filter(array_map(static function (array $record): string {
                    return (string)($record['ip'] ?? $record['ipv6'] ?? '');
                }, $records))));
            }
            if (!$ips) $ips = array_values(array_unique(@gethostbynamel($host) ?: []));
        }
        if (!$ips) throw new \RuntimeException($service . '域名解析失败（' . $host . '），请检查后端服务器 DNS 或稍后重试');
        $settings = $this->read($merId, self::SECURITY_KEY);
        $allowlistKey = $type === 'mcp' ? 'mcp_private_network_allowlist' : 'model_private_network_allowlist';
        $allowlist = (array)($settings[$allowlistKey] ?? []);
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) throw new \RuntimeException($service . '域名解析结果无效（' . $host . '）');
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) continue;
            if (!$this->isPrivateAddress($ip) || !$this->matchesAllowlist($ip, $allowlist)) {
                throw new \RuntimeException('服务地址包含内网或保留 IP，请在当前商户的安全设置中添加精确白名单');
            }
        }
        $port = (int)($parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80));
        $resolve = [];
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            foreach ($ips as $ip) $resolve[] = $host . ':' . $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip);
        }
        return ['host' => $host, 'ips' => $ips, 'resolve' => $resolve];
    }

    private function normalizePrivateNetworkList($value): array
    {
        $items = is_array($value) ? $value : preg_split('/[\r\n,]+/', (string)$value);
        $result = [];
        foreach ($items as $item) {
            $item = trim((string)$item);
            if ($item === '') continue;
            $parts = explode('/', $item, 2);
            $packed = @inet_pton($parts[0]);
            if ($packed === false) throw new \RuntimeException('白名单格式无效：' . $item);
            if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") throw new \RuntimeException('白名单不支持 IPv4 映射 IPv6 地址');
            $bits = strlen($packed) * 8;
            $prefix = isset($parts[1]) ? filter_var($parts[1], FILTER_VALIDATE_INT) : $bits;
            if ($prefix === false || $prefix < 0 || $prefix > $bits) throw new \RuntimeException('白名单网段掩码无效：' . $item);
            $network = inet_ntop($this->maskAddress($packed, (int)$prefix));
            $normalized = $network . ((int)$prefix === $bits ? '' : '/' . (int)$prefix);
            if (!$this->isAllowedPrivateNetwork($normalized)) throw new \RuntimeException('白名单只能包含 RFC1918 IPv4 或 IPv6 ULA 私有网段：' . $item);
            $result[] = $normalized;
        }
        return array_values(array_unique($result));
    }

    private function isPrivateAddress(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) return false;
        if (strlen($packed) === 4) {
            return $this->addressMatches($packed, '10.0.0.0/8') || $this->addressMatches($packed, '172.16.0.0/12') || $this->addressMatches($packed, '192.168.0.0/16');
        }
        return $this->addressMatches($packed, 'fc00::/7');
    }

    private function isAllowedPrivateNetwork(string $network): bool
    {
        [$address, $prefix] = array_pad(explode('/', $network, 2), 2, null);
        $packed = @inet_pton($address);
        if ($packed === false) return false;
        $prefix = $prefix === null ? strlen($packed) * 8 : (int)$prefix;
        $networkAddress = $this->maskAddress($packed, $prefix);
        foreach (strlen($packed) === 4 ? ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'] : ['fc00::/7'] as $privateRange) {
            [$base, $basePrefix] = explode('/', $privateRange, 2);
            $basePacked = inet_pton($base);
            if ($prefix >= (int)$basePrefix && $this->maskAddress($networkAddress, (int)$basePrefix) === $basePacked) return true;
        }
        return false;
    }

    private function matchesAllowlist(string $ip, array $allowlist): bool
    {
        $packed = @inet_pton($ip);
        foreach ($allowlist as $network) if ($this->addressMatches($packed, (string)$network)) return true;
        return false;
    }

    private function addressMatches(string $address, string $network): bool
    {
        [$base, $prefix] = array_pad(explode('/', $network, 2), 2, null);
        $packed = @inet_pton($base);
        if ($packed === false || strlen($packed) !== strlen($address)) return false;
        $bits = strlen($packed) * 8;
        return $this->maskAddress($address, $prefix === null ? $bits : (int)$prefix) === $this->maskAddress($packed, $prefix === null ? $bits : (int)$prefix);
    }

    private function maskAddress(string $packed, int $prefix): string
    {
        $bytes = unpack('C*', $packed);
        foreach ($bytes as $index => $byte) {
            $remaining = $prefix - (($index - 1) * 8);
            $mask = $remaining >= 8 ? 255 : ($remaining <= 0 ? 0 : (255 << (8 - $remaining)) & 255);
            $bytes[$index] = $byte & $mask;
        }
        return pack('C*', ...array_values($bytes));
    }

    /** 旧配置按商户幂等转成默认渠道，不回写历史任务或重发通知。 */
    public function notificationChannels(int $merId): array
    {
        $settings = $this->legacyNotification($merId);
        foreach (['email', 'webhook'] as $type) {
            $configured = $type === 'email' ? !empty($settings['email_host']) : !empty($settings['webhook']['url']);
            if (!$configured) continue;
            $config = $type === 'email' ? array_intersect_key($settings, array_flip(['email_host', 'email_port', 'email_security', 'email_username', 'email_from', 'email_password'])) : ['webhook_url' => $settings['webhook']['url'], 'webhook_secret' => $settings['webhook']['secret'] ?? ''];
            $row = ['mer_id' => $merId, 'name' => $type === 'email' ? '默认邮件通知' : '默认 Webhook 通知', 'type' => $type, 'legacy_key' => $type, 'config_ciphertext' => $this->encrypt($config), 'status' => (int)($type === 'email' ? ($settings['email_enabled'] ?? 0) : ($settings['webhook']['enabled'] ?? 0)), 'create_time' => time(), 'update_time' => time()];
            if (!\app\common\model\aiagent\AiAgentNotificationChannel::getDB()->where('mer_id', $merId)->where('legacy_key', $type)->count()) {
                \app\common\model\aiagent\AiAgentNotificationChannel::getDB()->duplicate(['legacy_key' => $type])->insert($row);
            }
        }
        return array_map(function ($row) { return $this->publicChannel($row); }, \app\common\model\aiagent\AiAgentNotificationChannel::getDB()->where('mer_id', $merId)->where('is_del', 0)->order('id desc')->select()->toArray());
    }

    private function publicChannel(array $row): array
    {
        // 密文无法解密（如 APP_KEY 变更）时按空配置返回，供商家打开后重新填写保存。
        $config = $this->decrypt($row['config_ciphertext']) ?? [];
        $result = array_intersect_key($row, array_flip(['id', 'name', 'type', 'status', 'legacy_key', 'create_time', 'update_time']));
        $result['id'] = (int)$row['id'];
        $result['status'] = (int)$row['status'];
        $result['value'] = $row['legacy_key'] ?: 'channel:' . $row['id'];
        $result['email_password_configured'] = !empty($config['email_password']);
        $result['webhook_secret_configured'] = !empty($config['webhook_secret']);
        unset($config['email_password'], $config['webhook_secret']);
        return $result + $config;
    }

    public function channel(int $merId, int $id): array
    {
        $row = \app\common\model\aiagent\AiAgentNotificationChannel::getDB()->where('id', $id)->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$row) throw new \RuntimeException('通知渠道不存在或已删除');
        return $row->toArray();
    }

    public function saveChannel(int $merId, int $id, array $data): array
    {
        return Db::transaction(function () use ($merId, $id, $data) {
            $old = $id ? $this->channel($merId, $id) : null;
            $type = (string)($data['type'] ?? '');
            if (!in_array($type, ['email', 'webhook'], true) || ($old && $old['type'] !== $type)) throw new \RuntimeException('请选择通知类型；编辑时不可变更类型');
            $name = trim((string)($data['name'] ?? ''));
            if (!preg_match('/[^\s\x{FEFF}]/u', $name) || mb_strlen($name) > 100) throw new \RuntimeException('请输入 1 至 100 字的渠道名称');
            $config = $old ? $this->decrypt($old['config_ciphertext']) : [];
            if ($config === null) $config = [];
            $fields = $type === 'email' ? ['email_host', 'email_port', 'email_security', 'email_username', 'email_from', 'email_password', 'recipient'] : ['webhook_url', 'webhook_secret'];
            foreach ($fields as $field) {
                if (in_array($field, ['email_password', 'webhook_secret'], true) && trim((string)($data[$field] ?? '')) === '') continue;
                $config[$field] = $field === 'email_port' ? (array_key_exists($field, $data) ? $data[$field] : 465) : trim((string)($data[$field] ?? ''));
            }
            // 即便先保存为停用，也检查完整配置，避免启用后才发现必填缺失。
            if ($type === 'email') {
                if (filter_var($config['email_port'], FILTER_VALIDATE_INT) === false || (int)$config['email_port'] < 1 || (int)$config['email_port'] > 65535) throw new \RuntimeException('SMTP 端口应为 1 至 65535 的整数');
                if (!in_array($config['email_security'], ['ssl', 'tls'], true)) throw new \RuntimeException('请选择邮件加密方式');
                $this->validateEmail($config);
                if ((!$old || $old['legacy_key'] !== 'email' || $config['recipient'] !== '') && (!filter_var($config['recipient'], FILTER_VALIDATE_EMAIL) || strlen($config['recipient']) > 200)) throw new \RuntimeException('请填写有效的收件邮箱');
            } else {
                if (strlen($config['webhook_url']) > 500 || parse_url($config['webhook_url'], PHP_URL_FRAGMENT) !== null) throw new \RuntimeException('Webhook 地址不可超过 500 字符或包含片段');
                $this->resolvePublicOutbound($config['webhook_url']);
            }
            $row = ['name' => $name, 'type' => $type, 'config_ciphertext' => $this->encrypt($config), 'status' => (int)($data['status'] ?? 1) === 1 ? 1 : 0, 'update_time' => time()];
            if ($id) \app\common\model\aiagent\AiAgentNotificationChannel::getDB()->where('id', $id)->where('mer_id', $merId)->update($row);
            else $id = (int)\app\common\model\aiagent\AiAgentNotificationChannel::getDB()->insertGetId($row + ['mer_id' => $merId, 'create_time' => time()]);
            return $this->publicChannel($this->channel($merId, $id));
        });
    }

    public function statusChannel(int $merId, int $id, int $status): void
    {
        $row = $this->channel($merId, $id);
        if ($status === 1) $this->saveChannel($merId, $id, array_replace($this->publicChannel($row), ['status' => 1]));
        else \app\common\model\aiagent\AiAgentNotificationChannel::getDB()->where('id', $id)->where('mer_id', $merId)->update(['status' => 0, 'update_time' => time()]);
    }

    public function deleteChannel(int $merId, int $id): void
    {
        $row = $this->channel($merId, $id);
        $reference = $row['legacy_key'] ?: 'channel:' . $id;
        foreach (\app\common\model\aiagent\AiAgentTask::getDB()->where('mer_id', $merId)->where('is_del', 0)->column('notify_channels') as $channels) {
            if (in_array($reference, json_decode($channels, true) ?: [], true)) throw new \RuntimeException('此渠道已被任务引用，请先解除关联');
        }
        if (\app\common\model\aiagent\AiAgentNotification::getDB()->where('mer_id', $merId)->where('channel_id', $id)->whereIn('status', ['queued', 'sending', 'retry'])->count()) throw new \RuntimeException('此渠道还有待发送通知，请处理后再删除');
        \app\common\model\aiagent\AiAgentNotificationChannel::getDB()->where('id', $id)->where('mer_id', $merId)->update(['is_del' => 1, 'status' => 0, 'update_time' => time()]);
    }

    public function sendChannel(int $merId, int $id, string $recipient, array $payload): void
    {
        $row = $this->channel($merId, $id);
        if (!(int)$row['status']) throw new \RuntimeException('通知渠道已停用');
        $config = $this->decrypt($row['config_ciphertext']);
        if ($config === null) throw new \RuntimeException('通知密文无法解密');
        if ($row['type'] === 'email') $this->sendEmail($config, $recipient !== '' ? $recipient : ($config['recipient'] ?? ''), $payload);
        else $this->sendWebhook(['url' => $config['webhook_url'], 'secret' => $config['webhook_secret'] ?? ''], $payload);
    }

    public function testChannel(int $merId, int $id, string $recipient = ''): array
    {
        $row = $this->channel($merId, $id);
        $this->sendChannel($merId, $id, $row['legacy_key'] === 'email' ? $recipient : '', ['event' => 'ai.notification.test', 'event_id' => 'test-' . bin2hex(random_bytes(8)), 'merchant_id' => $merId, 'task_name' => 'CRMEB AI 通知测试', 'status' => 'success', 'summary' => '这是一条测试通知，渠道连接正常。', 'finished_at' => time()]);
        return ['success' => true];
    }

    /** 旧版通知配置无法解密（如 APP_KEY 变更）时按未配置处理，避免阻断任务与通知页面，商家重新保存即可。 */
    private function legacyNotification(int $merId): array
    {
        try {
            return $this->read($merId, self::NOTIFICATION_KEY);
        } catch (\RuntimeException $e) {
            return [];
        }
    }

    public function notification(int $merId): array
    {
        $settings = $this->legacyNotification($merId);
        $webhook = $settings['webhook'] ?? [];
        return [
            'email_enabled' => (int)($settings['email_enabled'] ?? 0),
            'email_host' => (string)($settings['email_host'] ?? ''),
            'email_port' => (int)($settings['email_port'] ?? 465),
            'email_security' => (string)($settings['email_security'] ?? ((int)($settings['email_port'] ?? 465) === 465 ? 'ssl' : 'tls')),
            'email_username' => (string)($settings['email_username'] ?? ''),
            'email_from' => (string)($settings['email_from'] ?? ''),
            'email_password_configured' => !empty($settings['email_password']),
            'webhook_enabled' => (int)($webhook['enabled'] ?? 0),
            'webhook_url' => (string)($webhook['url'] ?? ''),
            'webhook_secret_configured' => !empty($webhook['secret']),
            'updated_at' => (int)($settings['updated_at'] ?? 0),
        ];
    }

    public function saveNotification(int $merId, array $data): array
    {
        if (!empty($data['email_enabled']) && (array_key_exists('email_port', $data)) && (filter_var($data['email_port'], FILTER_VALIDATE_INT) === false || (int)$data['email_port'] < 1 || (int)$data['email_port'] > 65535)) throw new \RuntimeException('SMTP 端口应为 1 至 65535 的整数');
        $settings = $this->legacyNotification($merId);
        $password = trim((string)($data['email_password'] ?? ''));
        $secret = trim((string)($data['webhook_secret'] ?? ''));
        $settings = [
            'email_enabled' => (int)($data['email_enabled'] ?? 0) === 1 ? 1 : 0,
            'email_host' => trim((string)($data['email_host'] ?? '')),
            'email_port' => max(1, min(65535, (int)($data['email_port'] ?? 465))),
            'email_security' => (string)($data['email_security'] ?? ((int)($data['email_port'] ?? 465) === 465 ? 'ssl' : 'tls')),
            'email_username' => trim((string)($data['email_username'] ?? '')),
            'email_from' => trim((string)($data['email_from'] ?? '')),
            'email_password' => $password !== '' ? $password : (string)($settings['email_password'] ?? ''),
            'webhook' => [
                'enabled' => (int)($data['webhook_enabled'] ?? 0) === 1 ? 1 : 0,
                'url' => trim((string)($data['webhook_url'] ?? '')),
                'secret' => $secret !== '' ? $secret : (string)($settings['webhook']['secret'] ?? ''),
            ],
            'updated_at' => time(),
        ];
        if (!in_array($settings['email_security'], ['ssl', 'tls'], true)) throw new \RuntimeException('邮件加密方式仅支持 SSL/TLS 或 STARTTLS');
        if ($settings['email_enabled']) $this->validateEmail($settings);
        if ($settings['webhook']['enabled']) $this->resolvePublicOutbound($settings['webhook']['url']);
        $this->write($merId, self::NOTIFICATION_KEY, $settings);
        // 兼容尚未刷新的旧页面；只同步默认渠道，不覆盖自建渠道和名称。
        foreach (['email', 'webhook'] as $type) {
            $legacy = \app\common\model\aiagent\AiAgentNotificationChannel::getDB()->where('mer_id', $merId)->where('legacy_key', $type)->where('is_del', 0)->find();
            if (!$legacy) continue;
            $config = $this->decrypt($legacy['config_ciphertext']);
            if ($config === null) $config = [];
            if ($type === 'email') $config = array_replace($config, array_intersect_key($settings, array_flip(['email_host', 'email_port', 'email_security', 'email_username', 'email_from', 'email_password'])));
            else $config = ['webhook_url' => $settings['webhook']['url'], 'webhook_secret' => $settings['webhook']['secret']];
            \app\common\model\aiagent\AiAgentNotificationChannel::getDB()->where('id', $legacy['id'])->update(['config_ciphertext' => $this->encrypt($config), 'status' => $type === 'email' ? $settings['email_enabled'] : $settings['webhook']['enabled'], 'update_time' => time()]);
        }
        return $this->notification($merId);
    }

    public function testNotification(int $merId, string $channel = 'webhook', string $recipient = ''): array
    {
        if (!in_array($channel, ['email', 'webhook'], true)) throw new \RuntimeException('请选择通知渠道');
        $payload = ['event' => 'ai.notification.test', 'event_id' => 'test-' . bin2hex(random_bytes(8)), 'merchant_id' => $merId, 'task_name' => 'CRMEB AI 通知测试', 'status' => 'success', 'summary' => '这是一条测试通知，渠道连接正常。', 'finished_at' => time()];
        $this->sendNotification($merId, $channel, trim($recipient), $payload);
        return ['channel' => $channel, 'success' => true];
    }

    public function sendNotification(int $merId, string $channel, string $recipient, array $payload): void
    {
        $settings = $this->legacyNotification($merId);
        if ($channel === 'email') {
            if ((int)($settings['email_enabled'] ?? 0) !== 1) throw new \RuntimeException('邮件渠道未启用');
            $this->sendEmail($settings, $recipient, $payload);
        } elseif ($channel === 'webhook') {
            $webhook = $settings['webhook'] ?? [];
            if ((int)($webhook['enabled'] ?? 0) !== 1) throw new \RuntimeException('Webhook 渠道未启用');
            $this->sendWebhook($webhook, $payload);
        } else throw new \RuntimeException('通知渠道无效');
    }

    protected function sendWebhook(array $webhook, array $payload): void
    {
        $network = $this->resolvePublicOutbound((string)($webhook['url'] ?? ''));
        $message = $this->webhookMessage((string)$webhook['url'], $payload);
        $body = json_encode($message['body'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $headers = ['Content-Type: application/json', 'X-AI-Event-ID: ' . ($payload['event_id'] ?? '')];
        if (!empty($webhook['secret'])) $headers[] = 'X-AI-Signature: ' . hash_hmac('sha256', $body, $webhook['secret']);
        $curl = curl_init($webhook['url']);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_RESOLVE => $network['resolve'], CURLOPT_PROXY => '', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]);
        // 保留至多 64 KiB，用于校验机器人业务错误码；不保存完整响应或密钥。
        $response = '';
        curl_setopt($curl, CURLOPT_WRITEFUNCTION, static function ($curl, $chunk) use (&$response) {
            if (strlen($response) + strlen($chunk) > 65536) return 0;
            $response .= $chunk;
            return strlen($chunk);
        });
        $result = curl_exec($curl); $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE); $errno = curl_errno($curl); curl_close($curl);
        if ($result === false || $code < 200 || $code >= 300) throw new \RuntimeException('Webhook 发送失败（HTTP ' . $code . '，网络错误码 ' . $errno . '）');
        $this->checkWebhookResponse($message['provider'], $response);
    }

    /** 仅识别企业微信官方群机器人地址；其他地址保留通用 JSON 协议。 */
    protected function webhookMessage(string $url, array $payload): array
    {
        $parts = parse_url($url);
        $wecom = strtolower($parts['host'] ?? '') === 'qyapi.weixin.qq.com' && ($parts['path'] ?? '') === '/cgi-bin/webhook/send';
        if (!$wecom) return ['provider' => 'generic', 'body' => $payload];
        parse_str($parts['query'] ?? '', $query);
        if (!is_string($query['key'] ?? null) || trim($query['key']) === '') throw new \RuntimeException('企业微信机器人地址缺少有效 key，请重新复制完整 Webhook 地址');
        $success = in_array($payload['status'] ?? '', ['success', 'completed'], true);
        $head = mb_strcut((string)($payload['task_name'] ?? 'CRMEB AI 通知'), 0, 300, 'UTF-8') . "\n状态：" . ($success ? '成功' : '失败') . "\n完成时间：" . date('Y-m-d H:i:s', (int)($payload['finished_at'] ?? time())) . "\n";
        if (!empty($payload['error'])) $head .= '失败原因：' . mb_strcut((string)$payload['error'], 0, 300, 'UTF-8') . "\n";
        $url = (string)($payload['view_url'] ?? '');
        $tail = $url !== '' && strlen($url) <= 800 ? "\n查看结果：" . $url : '';
        if (!empty($payload['event_id'])) $tail .= "\n事件编号：" . mb_strcut((string)$payload['event_id'], 0, 100, 'UTF-8');
        $summary = (string)($payload['summary'] ?? '');
        $budget = max(0, 2048 - strlen($head) - strlen($tail) - 4);
        $text = $head . mb_strcut($summary, 0, $budget, 'UTF-8') . (strlen($summary) > $budget ? '…' : '') . $tail;
        return ['provider' => 'wecom', 'body' => ['msgtype' => 'text', 'text' => ['content' => $text]]];
    }

    protected function checkWebhookResponse(string $provider, string $response): void
    {
        $data = json_decode($response, true);
        if ($provider === 'wecom') {
            if (!is_array($data) || !array_key_exists('errcode', $data) || !is_int($data['errcode'])) throw new \RuntimeException('企业微信未返回有效业务状态，通知未确认发送成功');
            if ($data['errcode'] !== 0) {
                $reasons = [40008 => '消息类型不符合要求', 40058 => '消息参数错误', 45009 => '机器人发送频率超限，请稍后重试', 93000 => '机器人 Webhook 地址无效或机器人已停用'];
                $reason = $reasons[$data['errcode']] ?? '请检查机器人地址、状态及安全限制';
                throw new \RuntimeException('企业微信拒绝消息（错误码 ' . $data['errcode'] . '）：' . $reason);
            }
        } elseif (is_array($data) && array_key_exists('errcode', $data) && (!is_numeric($data['errcode']) || (int)$data['errcode'] !== 0)) {
            throw new \RuntimeException('Webhook 返回业务失败，请检查接收端消息格式与接口要求');
        }
    }

    private function validateEmail(array $settings): void
    {
        $host = (string)($settings['email_host'] ?? '');
        if ($host === '' || preg_match('~[\\\\/\s@?#:]~', $host)) throw new \RuntimeException('SMTP 主机只填写域名或 IPv4 地址');
        if (!filter_var($settings['email_from'] ?? '', FILTER_VALIDATE_EMAIL)) throw new \RuntimeException('请填写有效的发件邮箱');
        if (empty($settings['email_username']) || empty($settings['email_password'])) throw new \RuntimeException('请填写 SMTP 用户名和密码/授权码');
        $this->resolvePublicOutbound('https://' . $host . ':' . (int)$settings['email_port']);
    }

    protected function sendEmail(array $settings, string $recipient, array $payload): void
    {
        $this->validateEmail($settings);
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || strlen($recipient) > 200) throw new \RuntimeException('请填写有效的收件邮箱');
        $host = $settings['email_host']; $port = (int)$settings['email_port'];
        $network = $this->resolvePublicOutbound('https://' . $host . ':' . $port);
        $security = $settings['email_security'] ?? ($port === 465 ? 'ssl' : 'tls');
        if (!in_array($security, ['ssl', 'tls'], true)) throw new \RuntimeException('SMTP 加密方式无效');
        $state = in_array($payload['status'] ?? '', ['success', 'completed'], true) ? '成功' : '失败';
        $subject = 'CRMEB AI · ' . ($payload['task_name'] ?? '自动化任务') . ' · ' . $state;
        $text = '任务：' . ($payload['task_name'] ?? '') . "\n状态：" . $state . "\n执行时间：" . date('Y-m-d H:i:s', (int)($payload['finished_at'] ?? time())) . "\n\n" . ($payload['summary'] ?? '') . (!empty($payload['error']) ? "\n失败原因：" . $payload['error'] : '') . "\n\n查看结果：" . ($payload['view_url'] ?? '') . "\n事件编号：" . ($payload['event_id'] ?? '');
        $messageId = hash('sha256', (string)($payload['event_id'] ?? random_bytes(16))) . '@' . substr(strrchr($settings['email_from'], '@'), 1);
        $message = 'Date: ' . date(DATE_RFC2822) . "\r\nFrom: <" . $settings['email_from'] . ">\r\nTo: <" . $recipient . ">\r\nSubject: =?UTF-8?B?" . base64_encode(mb_substr($subject, 0, 80)) . "?=\r\nMessage-ID: <" . $messageId . ">\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text), 76, "\r\n");
        $stream = fopen('php://temp', 'w+'); fwrite($stream, $message); rewind($stream);
        $curl = curl_init(($security === 'ssl' ? 'smtps://' : 'smtp://') . $host . ':' . $port);
        try {
            curl_setopt_array($curl, [CURLOPT_USERNAME => $settings['email_username'], CURLOPT_PASSWORD => $settings['email_password'], CURLOPT_MAIL_FROM => '<' . $settings['email_from'] . '>', CURLOPT_MAIL_RCPT => ['<' . $recipient . '>'], CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => strlen($message), CURLOPT_USE_SSL => CURLUSESSL_ALL, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_RESOLVE => $network['resolve'], CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20, CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_PROTOCOLS => CURLPROTO_SMTP | CURLPROTO_SMTPS]);
            $result = curl_exec($curl); $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE); $errno = curl_errno($curl);
            if ($result === false || $code < 200 || $code >= 300) throw new \RuntimeException('邮件发送失败（SMTP ' . $code . '，网络错误码 ' . $errno . '），请检查主机、端口、加密方式和授权码');
        } finally { curl_close($curl); fclose($stream); }
    }

    public function securityAudit(int $merId, int $page, int $limit): array
    {
        $query = \app\common\model\aiagent\AiAgentSecurityAudit::getDB()->where('mer_id', $merId);
        return ['count' => (int)(clone $query)->count(), 'list' => $query->order('id desc')->page(max(1, $page), min(50, max(1, $limit)))->select()->toArray()];
    }

    /** 每日分商户分批清理，保留进行中任务、待发送通知及会话正文。 */
    public function cleanup(int $merId): array
    {
        $cutoff = time() - $this->security($merId)['audit_retention_days'] * 86400;
        $result = [];
        $result['notifications'] = \app\common\model\aiagent\AiAgentNotification::getDB()->where('mer_id', $merId)->whereIn('status', ['sent', 'failed'])->where('update_time', '<', $cutoff)->limit(500)->delete();
        $pending = \app\common\model\aiagent\AiAgentNotification::getDB()->where('mer_id', $merId)->whereIn('status', ['queued', 'retry', 'sending'])->column('run_id');
        $query = \app\common\model\aiagent\AiAgentTaskRun::getDB()->where('mer_id', $merId)->where('notification_created', 1)->whereIn('status', ['success', 'completed', 'failed', 'timeout', 'cancelled'])->where('finished_at', '>', 0)->where('finished_at', '<', $cutoff);
        if ($pending) $query->whereNotIn('id', $pending);
        $result['runs'] = $query->limit(500)->delete();
        $result['security_audits'] = \app\common\model\aiagent\AiAgentSecurityAudit::getDB()->where('mer_id', $merId)->where('create_time', '<', $cutoff)->limit(500)->delete();
        $result['mcp_audits'] = Db::name('ai_agent_mcp_call_log')->where('mer_id', $merId)->whereNotIn('status', ['pending'])->where('create_time', '<', $cutoff)->limit(500)->delete();
        return $result;
    }

    private function read(int $merId, string $key, bool $encrypted = true): array
    {
        $value = SystemConfigValue::getDB()->where('config_key', $key)->where('mer_id', $merId)->value('value');
        if (!$value) return [];
        $value = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE);
        $decoded = json_decode((string)$value, true);
        if (!is_array($decoded)) return [];
        if (($decoded['_encrypted'] ?? '') === 'aes-256-gcm-v1') {
            if (!$encrypted) {
                $decoded = $this->decrypt($decoded['value'] ?? '');
                return is_array($decoded) ? $decoded : [];
            }
            $decoded = $this->decrypt($decoded['value'] ?? '');
            if (!is_array($decoded)) throw new \RuntimeException('通知密文无法解密，请重新保存配置');
        }
        return $decoded;
    }

    private function write(int $merId, string $key, array $value, bool $encrypted = true): void
    {
        $encoded = $encrypted
            ? json_encode(['_encrypted' => 'aes-256-gcm-v1', 'value' => $this->encrypt($value)], JSON_UNESCAPED_UNICODE)
            : json_encode($value, JSON_UNESCAPED_UNICODE);
        Db::transaction(function () use ($merId, $key, $encoded) {
            SystemConfigValue::getDB()->duplicate(['value' => $encoded])->insert([
                'config_key' => $key,
                'value' => $encoded,
                'mer_id' => $merId,
            ]);
        });
    }

    private function encrypt(array $value): string
    {
        if (!function_exists('openssl_encrypt')) throw new \RuntimeException('服务器未启用 OpenSSL，无法安全保存通知凭证');
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode($value, JSON_UNESCAPED_UNICODE), 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) throw new \RuntimeException('通知凭证加密失败');
        return base64_encode($iv . $tag . $cipher);
    }

    private function decrypt(string $value): ?array
    {
        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) < 29) return null;
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) return null;
        $data = json_decode($plain, true);
        return is_array($data) ? $data : null;
    }

    private function key(): string
    {
        $appKey = (string)config('app.app_key');
        if ($appKey === '' || $appKey === 'VliwSuvne') throw new \RuntimeException('APP_KEY 未配置为安全密钥，无法保存 AI 设置');
        return hash('sha256', $appKey . '|merchant-ai-notification-v1', true);
    }

    private function isPrivateIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** Webhook only accepts public targets and pins DNS results to prevent rebinding. */
    protected function resolvePublicOutbound(string $url): array
    {
        $parts = parse_url($url);
        if (!$parts || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) throw new \RuntimeException('Webhook URL must be a valid HTTP/HTTPS URL');
        if (isset($parts['user']) || isset($parts['pass'])) throw new \RuntimeException('Webhook URL cannot contain credentials');
        $host = strtolower(rtrim(trim((string)$parts['host'], '[]'), '.'));
        if ($host === '' || preg_match('/[\x00-\x20\\\\]/', $host) || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) throw new \RuntimeException('Webhook host is invalid or local');
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_values(array_unique(array_filter(array_map(static function (array $record): string { return (string)($record['ip'] ?? $record['ipv6'] ?? ''); }, @dns_get_record($host, DNS_A + DNS_AAAA) ?: []))));
        if (!$ips) throw new \RuntimeException('Webhook hostname could not be resolved');
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false || $this->isPrivateIp($ip)) throw new \RuntimeException('Webhook cannot resolve to local, private or reserved IP addresses');
        }
        $resolve = [];
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            $port = (int)($parts['port'] ?? (strtolower((string)$parts['scheme']) === 'https' ? 443 : 80));
            foreach ($ips as $ip) $resolve[] = $host . ':' . $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip);
        }
        return ['resolve' => $resolve];
    }
}
