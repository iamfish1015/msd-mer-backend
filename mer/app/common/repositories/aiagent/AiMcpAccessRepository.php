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


use app\common\dao\aiagent\AiAgentMcpAccountDao;
use app\common\dao\aiagent\AiAgentMcpCallLogDao;
use app\common\dao\aiagent\AiAgentMcpIdentityDao;
use app\common\dao\aiagent\AiAgentMcpIdentityToolDao;
use app\common\dao\aiagent\AiAgentMcpManageLogDao;
use app\common\dao\aiagent\AiMcpToolPolicyDao;
use app\common\model\system\config\SystemConfigValue;
use app\common\model\system\merchant\MerchantAdmin;
use app\common\repositories\BaseRepository;
use Throwable;

/**
 * MCP 对外服务：网关配置、接入账号、身份与审计
 *
 * Class AiMcpAccessRepository
 * @package app\common\repositories\aiagent
 */
class AiMcpAccessRepository extends BaseRepository
{

    /** 网关开关使用的商户配置键 */
    const GATEWAY_ENABLED_KEY = 'mcp_gateway_enabled';

    public function __construct(
        AiAgentMcpIdentityDao $identityDao,
        AiAgentMcpIdentityToolDao $identityToolDao,
        AiAgentMcpAccountDao $accountDao,
        AiAgentMcpCallLogDao $callLogDao,
        AiAgentMcpManageLogDao $manageLogDao,
        AiMcpToolPolicyDao $policyDao
    ) {
        $this->dao = $identityDao;
        $this->identityToolDao = $identityToolDao;
        $this->accountDao = $accountDao;
        $this->callLogDao = $callLogDao;
        $this->manageLogDao = $manageLogDao;
        $this->policyDao = $policyDao;
    }

    /**
     * @var AiAgentMcpIdentityToolDao
     */
    protected $identityToolDao;

    /**
     * @var AiAgentMcpAccountDao
     */
    protected $accountDao;

    /**
     * @var AiAgentMcpCallLogDao
     */
    protected $callLogDao;

    /**
     * @var AiAgentMcpManageLogDao
     */
    protected $manageLogDao;

    /**
     * @var AiMcpToolPolicyDao
     */
    protected $policyDao;

    // ==================== 网关配置 ====================

    /**
     * 网关状态：总开关存商户配置值；接入地址由站点域名推导，网关端点由后续网关功能提供。
     */
    public function gatewayState(int $merId): array
    {
        $enabled = (int)SystemConfigValue::getDB()->where('config_key', self::GATEWAY_ENABLED_KEY)->where('mer_id', $merId)->value('value');
        $base = trim((string)systemConfig('site_url', ''));
        if ($base === '') $base = app('request')->domain();
        // 本地调试不能复制站点线上地址，否则新网关代码尚未部署时会连接到旧服务。
        $host = (string)parse_url(app('request')->domain(), PHP_URL_HOST);
        if (app()->isDebug() && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            $base = 'http://' . $host . ':' . (int)config('swoole.http.port', 8324);
        }
        return ['enabled' => $enabled === 1 ? 1 : 0, 'endpoint' => rtrim($base, '/') . '/api/mer/mcp'];
    }

    /**
     * 保存网关总开关（写审计）。
     */
    public function saveGateway(int $merId, int $adminId, int $enabled): array
    {
        return $this->managed($merId, $adminId, 0, 0, 'gateway_save', function () use ($merId, $enabled) {
            $exists = SystemConfigValue::getDB()->where('config_key', self::GATEWAY_ENABLED_KEY)->where('mer_id', $merId)->find();
            if ($exists) {
                SystemConfigValue::getDB()->where('config_value_id', $exists['config_value_id'])->update(['value' => (string)$enabled]);
            } else {
                SystemConfigValue::getDB()->insert(['config_key' => self::GATEWAY_ENABLED_KEY, 'value' => (string)$enabled, 'mer_id' => $merId]);
            }
            return ['result' => $this->gatewayState($merId), 'summary' => ['changed_fields' => ['mcp_enabled'], 'after_enabled' => $enabled]];
        });
    }

    // ==================== MCP 身份 ====================

    /**
     * 身份列表（含授权工具与绑定账号数）。
     */
    public function identityList(int $merId): array
    {
        $rows = $this->dao->listMer($merId);
        $toolMap = $this->identityToolDao->toolMap($merId, array_map('intval', array_column($rows, 'id')));
        foreach ($rows as &$row) {
            $row['tools'] = $toolMap[(int)$row['id']] ?? [];
            $row['tool_count'] = count($row['tools']);
            $row['account_count'] = $this->accountDao->countByIdentity($merId, (int)$row['id']);
        }
        return $rows;
    }

    /**
     * 创建身份（默认停用）。
     * @return int 身份 ID
     * @throws Throwable
     */
    public function createIdentity(int $merId, int $adminId, string $name, string $remark, array $tools): int
    {
        $name = trim($name);
        if (!preg_match('/[^\s\x{FEFF}]/u', $name) || mb_strlen($name) > 100 || preg_match('/[\x00-\x1f\x7f]/u', $name)) throw new \RuntimeException('身份名称请输入 1 到 100 个字符，不能包含控制字符');
        return $this->managed($merId, $adminId, 0, 0, 'identity_create', function () use ($merId, $name, $remark, $tools) {
            $now = time();
            $id = $this->dao->insertData(['mer_id' => $merId, 'name' => $name, 'remark' => $remark, 'status' => 0, 'version' => 1, 'create_time' => $now, 'update_time' => $now]);
            if ($id <= 0) throw new \RuntimeException('MCP 身份创建失败');
            $this->identityToolDao->replaceTools($merId, $id, $tools, $now);
            return ['result' => ['id' => $id], 'summary' => ['changed_fields' => ['name', 'remark', 'tools'], 'after_tools' => $tools]];
        })['id'];
    }

    /**
     * 编辑身份（重写工具授权）。
     * @throws Throwable
     */
    public function updateIdentity(int $merId, int $adminId, int $id, string $name, string $remark, array $tools): void
    {
        $name = trim($name);
        if (!preg_match('/[^\s\x{FEFF}]/u', $name) || mb_strlen($name) > 100 || preg_match('/[\x00-\x1f\x7f]/u', $name)) throw new \RuntimeException('身份名称请输入 1 到 100 个字符，不能包含控制字符');
        $identity = $this->identity($id, $merId);
        $this->managed($merId, $adminId, 0, $id, 'identity_update', function () use ($merId, $identity, $name, $remark, $tools) {
            $this->dao->updateData((int)$identity['id'], $merId, ['name' => $name, 'remark' => $remark, 'version' => (int)$identity['version'] + 1, 'update_time' => time()]);
            $this->identityToolDao->replaceTools($merId, (int)$identity['id'], $tools, time());
            return ['result' => true, 'summary' => ['changed_fields' => ['name', 'remark', 'tools'], 'after_tools' => $tools]];
        });
    }

    /**
     * 启停身份。
     * @throws Throwable
     */
    public function identityStatus(int $merId, int $adminId, int $id, int $status): void
    {
        $identity = $this->identity($id, $merId);
        if ($status === 1 && empty($this->identityToolDao->toolMap($merId, [$id])[$id])) throw new \RuntimeException('请至少授权一项工具后再启用身份');
        $this->managed($merId, $adminId, 0, $id, $status === 1 ? 'identity_enable' : 'identity_disable', function () use ($merId, $identity, $status) {
            $this->dao->updateData((int)$identity['id'], $merId, ['status' => $status, 'version' => (int)$identity['version'] + 1, 'update_time' => time()]);
            return ['result' => true, 'summary' => ['changed_fields' => ['status'], 'after_status' => $status]];
        });
    }

    // ==================== 接入账号 ====================

    /**
     * 可绑定身份（已启用且已授权工具，附继承工具清单）与商户可授权工具目录。
     */
    public function accessOptions(int $merId, int $adminId): array
    {
        $rows = $this->dao->listEnabled($merId);
        $toolMap = $this->identityToolDao->toolMap($merId, array_map('intval', array_column($rows, 'id')));
        $catalog = $this->toolCatalog($merId, $adminId);
        $availableNames = [];
        foreach ($catalog as $tool) {
            if ($tool['available']) $availableNames[$tool['name']] = true;
        }
        $identities = [];
        foreach ($rows as $row) {
            $tools = $toolMap[(int)$row['id']] ?? [];
            if (count($tools) < 1) continue;
            $availableCount = 0;
            foreach ($tools as $tool) {
                if (isset($availableNames[$tool])) $availableCount++;
            }
            $identities[] = ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'tool_count' => count($tools), 'tools' => $tools, 'available_tool_count' => $availableCount];
        }
        return ['identities' => $identities, 'audit_tools' => $catalog];
    }

    /**
     * 接入账号分页列表。
     */
    public function accountList(int $merId, string $keyword, $status, int $page, int $limit): array
    {
        $result = $this->accountDao->pageByMer($merId, $keyword, $status, $page, $limit);
        $identities = $this->dao->namesMap($merId);
        $toolMap = $this->identityToolDao->toolMap($merId, array_map('intval', array_keys($identities)));
        $lastCalls = $this->callLogDao->lastCallTimes($merId, array_map('intval', array_column($result['list'], 'id')));
        foreach ($result['list'] as &$row) {
            $row = $this->publicAccount($row, $identities, $toolMap);
            $row['last_call_time'] = $lastCalls[(int)$row['id']] ?? 0;
        }
        return $result;
    }

    /**
     * 创建账号：默认停用，密钥加密保存并通过独立配置接口复制。
     * @return array 公开账号 + key
     * @throws Throwable
     */
    public function createAccount(int $merId, int $adminId, string $name, int $identityId): array
    {
        $name = trim($name);
        if (!preg_match('/[^\s\x{FEFF}]/u', $name) || mb_strlen($name) > 100 || preg_match('/[\x00-\x1f\x7f]/u', $name)) throw new \RuntimeException('账号名称请输入 1 到 100 个字符，不能包含控制字符');
        return $this->managed($merId, $adminId, 0, $identityId, 'create', function () use ($merId, $adminId, $name, $identityId) {
            $identity = $this->identityAvailable($merId, $identityId);
            $secret = $this->newSecret();
            $now = time();
            $row = ['mer_id' => $merId, 'name' => $name, 'identity_id' => $identityId, 'status' => 0,
                'owner_admin_id' => $adminId, 'key_ciphertext' => $this->protectKey($merId, $secret['key']),
                'key_hash' => $secret['hash'], 'key_mask' => $secret['mask'], 'key_version' => 1, 'version' => 1,
                'rate_limit' => 60, 'concurrency_limit' => 4, 'create_time' => $now, 'update_time' => $now];
            $id = $this->accountDao->insertData($row);
            if ($id <= 0) throw new \RuntimeException('接入账号创建失败');
            $row['id'] = $id;
            return ['result' => array_merge($this->publicAccount($row, $this->dao->namesMap($merId), $this->identityToolDao->toolMap($merId, [$identityId])), ['key' => $secret['key']]),
                'summary' => ['changed_fields' => ['name', 'identity_id', 'key_version'], 'after_identity_id' => $identityId, 'after_key_version' => 1]];
        });
    }

    /**
     * 编辑账号（换绑需校验身份可用；携带 version 时校验并发修改）。
     * @return array 公开账号
     * @throws Throwable
     */
    public function updateAccount(int $merId, int $adminId, int $id, array $data): array
    {
        $row = $this->account($id, $merId);
        $this->versionCheck($row, (int)($data['version'] ?? 0));
        $name = trim((string)($data['name'] ?? ''));
        if (!preg_match('/[^\s\x{FEFF}]/u', $name) || mb_strlen($name) > 100 || preg_match('/[\x00-\x1f\x7f]/u', $name)) throw new \RuntimeException('账号名称请输入 1 到 100 个字符，不能包含控制字符');
        $identityId = (int)($data['identity_id'] ?? $row['identity_id']);
        if ($identityId <= 0) throw new \RuntimeException('请选择有效的 MCP 身份');
        foreach (['rate_limit' => [1, 6000], 'concurrency_limit' => [1, 20]] as $field => $range) {
            if (array_key_exists($field, $data) && (filter_var($data[$field], FILTER_VALIDATE_INT) === false || (int)$data[$field] < $range[0] || (int)$data[$field] > $range[1])) throw new \RuntimeException($field === 'rate_limit' ? '每分钟调用上限应为 1 至 6000 的整数' : '同时调用上限应为 1 至 20 的整数');
        }
        return $this->managed($merId, $adminId, $id, (int)$row['identity_id'], 'update', function () use ($merId, $row, $name, $identityId, $data) {
            if ($identityId > 0 && $identityId !== (int)$row['identity_id']) $this->identityAvailable($merId, $identityId);
            $next = ['name' => $name, 'identity_id' => $identityId,
                'rate_limit' => min(6000, max(1, (int)($data['rate_limit'] ?? $row['rate_limit']))),
                'concurrency_limit' => min(20, max(1, (int)($data['concurrency_limit'] ?? $row['concurrency_limit']))),
                'version' => (int)$row['version'] + 1, 'update_time' => time()];
            $this->accountDao->updateData((int)$row['id'], $next);
            $merged = array_merge($row, $next);
            return ['result' => $this->publicAccount($merged, $this->dao->namesMap($merId), $this->identityToolDao->toolMap($merId, [(int)$merged['identity_id']])),
                'summary' => ['changed_fields' => ['name', 'identity_id', 'rate_limit', 'concurrency_limit'], 'after_identity_id' => $identityId]];
        });
    }

    /**
     * 启停账号；启用要求绑定身份已启用且已授权工具。
     * @return array 公开账号
     * @throws Throwable
     */
    public function accountStatus(int $merId, int $adminId, int $id, int $status, int $version = 0): array
    {
        $row = $this->account($id, $merId);
        $this->versionCheck($row, $version);
        return $this->managed($merId, $adminId, $id, (int)$row['identity_id'], $status === 1 ? 'enable' : 'disable', function () use ($merId, $row, $status, $version) {
            if ($status === 1) $this->identityAvailable($merId, (int)$row['identity_id']);
            $next = ['status' => $status === 1 ? 1 : 0, 'version' => (int)$row['version'] + 1, 'update_time' => time()];
            $this->accountDao->updateData((int)$row['id'], $next);
            $merged = array_merge($row, $next);
            return ['result' => $this->publicAccount($merged, $this->dao->namesMap($merId), $this->identityToolDao->toolMap($merId, [(int)$merged['identity_id']])),
                'summary' => ['changed_fields' => ['status'], 'after_status' => $next['status']]];
        });
    }

    /**
     * 轮换密钥：旧密钥立即失效，新密钥加密保存。
     * @return array 公开账号 + key
     * @throws Throwable
     */
    public function rotateKey(int $merId, int $adminId, int $id, int $version = 0): array
    {
        $row = $this->account($id, $merId);
        [$admin] = app()->make(AiBusinessToolRepository::class)->actor($merId, $adminId);
        if ($admin->level && (int)($row['owner_admin_id'] ?? 0) > 0 && (int)$row['owner_admin_id'] !== $adminId) throw new \RuntimeException('仅账号创建者或店铺主管理员可轮换密钥');
        $this->versionCheck($row, $version);
        return $this->managed($merId, $adminId, $id, (int)$row['identity_id'], 'rotate_key', function () use ($merId, $adminId, $row) {
            $secret = $this->newSecret();
            $next = ['owner_admin_id' => (int)($row['owner_admin_id'] ?? 0) ?: $adminId, 'key_ciphertext' => $this->protectKey($merId, $secret['key']), 'key_hash' => $secret['hash'], 'key_mask' => $secret['mask'], 'key_version' => (int)$row['key_version'] + 1, 'version' => (int)$row['version'] + 1, 'update_time' => time()];
            $this->accountDao->updateVersioned((int)$row['id'], $merId, (int)$row['version'], $next);
            $merged = array_merge($row, $next);
            return ['result' => array_merge($this->publicAccount($merged, $this->dao->namesMap($merId), $this->identityToolDao->toolMap($merId, [(int)$merged['identity_id']])), ['key' => $secret['key']]),
                'summary' => ['changed_fields' => ['key_version'], 'before_key_version' => (int)$row['key_version'], 'after_key_version' => $next['key_version']]];
        });
    }

    /** 单独的敏感配置接口：不在列表、路由或前端持久化存储中传递完整密钥。 */
    public function connectionConfig(int $merId, int $adminId, int $id): array
    {
        $row = $this->account($id, $merId);
        [$admin] = app()->make(AiBusinessToolRepository::class)->actor($merId, $adminId);
        if ($admin->level && (int)($row['owner_admin_id'] ?? 0) > 0 && (int)$row['owner_admin_id'] !== $adminId) throw new \RuntimeException('仅账号创建者或店铺主管理员可复制配置');
        $account = $this->publicAccount($row, $this->dao->namesMap($merId), $this->identityToolDao->toolMap($merId, [(int)$row['identity_id']]));
        $key = '';
        if (!empty($row['key_ciphertext'])) {
            $key = $this->recoverKey($merId, (string)$row['key_ciphertext']);
            if (!hash_equals((string)$row['key_hash'], hash('sha256', $key))) throw new \RuntimeException('接入密钥校验失败，请轮换密钥');
        }
        $gateway = $this->gatewayState($merId);
        $config = ['mcpServers' => ['crmeb-account-' . $id => ['url' => $gateway['endpoint'], 'headers' => ['X-Mcp-Key' => $key ?: '<请先轮换密钥>']]]];
        return ['account' => $account, 'gateway' => $gateway, 'can_copy' => $key !== '', 'config' => $config];
    }

    private function protectKey(int $merId, string $key): string
    {
        $iv = random_bytes(12); $tag = '';
        $cipher = openssl_encrypt($key, 'aes-256-gcm', $this->credentialKey(), OPENSSL_RAW_DATA, $iv, $tag, (string)$merId);
        if ($cipher === false) throw new \RuntimeException('MCP 密钥加密失败');
        return base64_encode($iv . $tag . $cipher);
    }

    private function recoverKey(int $merId, string $cipher): string
    {
        $raw = base64_decode($cipher, true);
        $key = $raw !== false && strlen($raw) > 28 ? openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->credentialKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), (string)$merId) : false;
        if ($key === false) throw new \RuntimeException('MCP 密钥无法解密，请轮换密钥');
        return $key;
    }

    private function credentialKey(): string
    {
        $key = (string)config('app.app_key');
        if ($key === '' || $key === 'VliwSuvne') throw new \RuntimeException('APP_KEY 未配置，无法安全保存 MCP 密钥');
        return hash('sha256', $key . '|merchant-mcp-account-v1', true);
    }

    // ==================== 审计日志 ====================

    /**
     * 调用审计分页（网关上线前保持为空）。
     */
    public function callLogs(int $merId, array $filters, int $page, int $limit): array
    {
        $result = $this->callLogDao->pageByMer($merId, $filters, $page, $limit);
        $accountNames = $this->accountDao->namesMap($merId);
        foreach ($result['list'] as &$row) {
            $row['account_name'] = $accountNames[(int)$row['account_id']] ?? '';
            $row['duration_ms'] = (int)$row['duration_ms'];
        }
        return $result;
    }

    /**
     * 管理动作审计分页。
     */
    public function manageLogs(int $merId, array $filters, int $page, int $limit): array
    {
        $result = $this->manageLogDao->pageByMer($merId, $filters, $page, $limit);
        $accountNames = $this->accountDao->namesMap($merId);
        $operatorNames = [];
        foreach (MerchantAdmin::getDB()->where('mer_id', $merId)->field('merchant_admin_id,real_name,account')->select()->toArray() as $admin) {
            $operatorNames[(int)$admin['merchant_admin_id']] = (string)($admin['real_name'] !== '' ? $admin['real_name'] : $admin['account']);
        }
        foreach ($result['list'] as &$row) {
            $row['account_name'] = $accountNames[(int)$row['account_id']] ?? '';
            $row['operator_name'] = $operatorNames[(int)$row['operator_id']] ?? ('#' . $row['operator_id']);
        }
        return $result;
    }

    /**
     * 管理动作审计详情。
     */
    public function manageLogDetail(int $merId, int $id): array
    {
        $row = $this->manageLogDao->findMer($id, $merId);
        if (!$row) throw new \RuntimeException('审计记录不存在');
        $row['summary'] = json_decode((string)$row['summary'], true) ?: [];
        return $row;
    }

    // ==================== 内部方法 ====================

    /**
     * 管理动作审计：预写 pending 日志，成功记摘要，失败记稳定错误码后原样抛出。
     * @return mixed
     * @throws Throwable
     */
    private function managed(int $merId, int $adminId, int $accountId, int $identityId, string $action, callable $callback)
    {
        $logId = $this->manageLogDao->begin($merId, $adminId, $accountId, $identityId, $action);
        try {
            $result = $callback();
            $this->manageLogDao->finish($logId, 'success', '', $result['summary'] ?? new \stdClass());
            return $result['result'] ?? null;
        } catch (Throwable $e) {
            $this->manageLogDao->finish($logId, 'failed', 'MANAGE_FAILED', ['message' => mb_substr($e->getMessage(), 0, 200)]);
            throw $e;
        }
    }

    /**
     * 商户可授权工具目录：仅收录风险级别为「只读」的工具（写入、执行、交付类不进入目录），
     * 内置工具使用保留命名空间 builtin，按当前管理员权限筛选；远程工具沿用 server_key.tool_name。
     */
    private function toolCatalog(int $merId, int $adminId): array
    {
        $catalog = [];
        foreach (app()->make(AiBusinessToolRepository::class)->catalog($merId, $adminId, true) as $tool) {
            $catalog[] = ['name' => 'builtin.' . $tool['name'], 'title' => $tool['title'],
                'server_name' => 'CRMEB 内置业务服务', 'source' => 'builtin',
                'description' => $tool['description'], 'risk_level' => 'read',
                'available' => true, 'unavailable_reason' => ''];
        }
        try {
            $rows = $this->policyDao->catalog($merId);
        } catch (Throwable $e) {
            \think\facade\Log::error('MCP tool catalog load failed: ' . $e->getMessage());
            throw new \RuntimeException('外部 MCP 工具目录加载失败，请重试');
        }
        foreach ($rows as $row) {
            if ((string)$row['risk_level'] !== 'read') continue;
            $serverKey = trim((string)$row['server_key']);
            // builtin 为系统保留前缀，远程服务不能冒充内置工具。
            if ($serverKey === 'builtin' || strpos($serverKey, 'builtin.') === 0) continue;
            $descriptions = [];
            foreach (json_decode((string)($row['server_tools'] ?? '[]'), true) ?: [] as $item) {
                if (is_array($item) && !empty($item['name'])) $descriptions[(string)$item['name']] = (string)($item['description'] ?? '');
            }
            $toolName = (string)$row['tool_name'];
            $available = (string)$row['policy_status'] === 'active';
            $catalog[] = ['name' => ($serverKey !== '' ? $serverKey : 'server') . '.' . $toolName,
                'title' => $toolName, 'server_name' => (string)$row['server_name'], 'source' => 'remote',
                'description' => $descriptions[$toolName] ?? '',
                'risk_level' => 'read', 'available' => $available,
                'unavailable_reason' => $available ? '' : '工具策略未启用，请到 MCP 服务管理开启'];
        }
        return $catalog;
    }

    /**
     * 校验待授权工具均来自商户目录。
     * @return string[] 归一化后的工具名列表
     * @throws \RuntimeException
     */
    public function normalizeTools(int $merId, int $adminId, array $tools): array
    {
        $known = [];
        foreach ($this->toolCatalog($merId, $adminId) as $tool) {
            if ($tool['available']) $known[$tool['name']] = true;
        }
        $normalized = [];
        foreach ($tools as $tool) {
            $name = trim((string)$tool);
            if ($name === '' || !isset($known[$name])) throw new \RuntimeException('包含无权限、已停用或不可授权的工具：' . mb_substr($name, 0, 60));
            $normalized[$name] = $name;
        }
        return array_values($normalized);
    }

    /**
     * 按商户查找身份；不存在时抛出。
     */
    public function identity(int $id, int $merId): array
    {
        $row = $this->dao->findMer($id, $merId);
        if (!$row) throw new \RuntimeException('MCP 身份不存在或无权访问');
        return $row;
    }

    /**
     * 可用身份：已启用且至少授权一个工具。
     * @throws \RuntimeException
     */
    private function identityAvailable(int $merId, int $identityId): array
    {
        if ($identityId <= 0) throw new \RuntimeException('请选择 MCP 身份');
        $identity = $this->identity($identityId, $merId);
        if ((int)$identity['status'] !== 1) throw new \RuntimeException('绑定的 MCP 身份已停用，请先启用身份');
        $tools = $this->identityToolDao->toolMap($merId, [$identityId])[$identityId] ?? [];
        if (count($tools) < 1) throw new \RuntimeException('MCP 身份尚未授权任何工具，请先在身份管理中配置权限');
        return array_merge($identity, ['tools' => $tools]);
    }

    /**
     * 按商户查找账号；不存在时抛出。
     */
    private function account(int $id, int $merId): array
    {
        $row = $this->accountDao->findMer($id, $merId);
        if (!$row) throw new \RuntimeException('接入账号不存在或无权访问');
        return $row;
    }

    /**
     * 编辑类操作的乐观锁：客户端携带 version 时校验并发修改。
     * @throws \RuntimeException
     */
    private function versionCheck(array $row, int $version): void
    {
        if ($version > 0 && $version !== (int)$row['version']) throw new \RuntimeException('账号已被他人修改，请刷新后重试');
    }

    /**
     * 生成随机接入密钥及校验材料；明文不会写入数据库。
     */
    private function newSecret(): array
    {
        $key = 'mcp_' . bin2hex(random_bytes(32));
        return ['key' => $key, 'hash' => hash('sha256', $key), 'mask' => substr($key, 0, 8) . '********' . substr($key, -4)];
    }

    /**
     * 账号公开字段：密钥哈希不外露，身份以快照返回，tools 为继承自身份的授权清单。
     */
    private function publicAccount(array $row, array $identities, array $toolMap): array
    {
        $identity = $identities[(int)($row['identity_id'] ?? 0)] ?? null;
        $result = [];
        foreach (['id', 'identity_id', 'status', 'key_version', 'version', 'rate_limit', 'concurrency_limit', 'owner_admin_id', 'create_time', 'update_time'] as $field) $result[$field] = (int)($row[$field] ?? 0);
        $result['name'] = (string)($row['name'] ?? '');
        $result['key_mask'] = (string)($row['key_mask'] ?? '');
        $result['identity_name'] = (string)($identity['name'] ?? ($result['identity_id'] > 0 ? '身份已不可用' : '待绑定 MCP 身份'));
        $result['identity_status'] = (int)($identity['status'] ?? 0);
        $result['identity_bound'] = $identity !== null;
        $result['tools'] = array_values($toolMap[(int)($row['identity_id'] ?? 0)] ?? []);
        return $result;
    }
}
