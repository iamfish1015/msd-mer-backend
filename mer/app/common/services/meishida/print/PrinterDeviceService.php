<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打印机管理（设备清单 CRUD / 在线状态 / 测试打印 / 停用）
// | OWNER: b2-print
// |
// | 字段覆盖 00-标准模板 §五 的「标准参数表」：
// |   编号/位置/用途/品牌型号/纸型/接入方式/云平台/机器号 sn/所属商户或仓/状态
// | 安全：
// |   - 表里不存 key；云平台凭据只在 .env，接口只回「已配置/未配置」
// |   - 对外一律走 PrintDeviceRepository::maskRow()（sn 脱敏）
// | 权限：
// |   - 平台端可增删改（路由权限点见 route/admin/meishidaPrint.php）
// |   - 商户端只读「我的打印机」，且只能看本商户/本仓设备
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print;

use app\common\repositories\meishida\PrintDeviceRepository;
use app\common\repositories\meishida\PrintLogRepository;
use app\common\repositories\meishida\PrintTaskRepository;
use think\facade\Db;

class PrinterDeviceService
{
    /** @var PrintConfig */
    protected $config;

    /** @var PrintDeviceRepository */
    protected $devices;

    /** @var PrintTaskRepository */
    protected $tasks;

    /** @var PrintLogRepository */
    protected $logs;

    /** @var PrinterService */
    protected $printer;

    public function __construct(
        ?PrintConfig $config = null,
        ?PrintDeviceRepository $devices = null,
        ?PrintTaskRepository $tasks = null,
        ?PrintLogRepository $logs = null,
        ?PrinterService $printer = null
    ) {
        $this->config = $config ?: new PrintConfig();
        $this->devices = $devices ?: new PrintDeviceRepository();
        $this->tasks = $tasks ?: new PrintTaskRepository();
        $this->logs = $logs ?: new PrintLogRepository();
        $this->printer = $printer ?: new PrinterService($this->config, null, $this->devices, $this->tasks, $this->logs);
    }

    /**
     * 设备清单（平台：全量；商户：强制本商户）
     * @param array $where keyword/purpose/driver/status/online_status/warehouse_code/id
     * @param int $page
     * @param int $limit
     * @param int $merIdScope >0 时强制只看该商户（商户端）
     */
    public function lst(array $where, int $page, int $limit, int $merIdScope = 0): array
    {
        if ($merIdScope > 0) $where['mer_id'] = $merIdScope;
        $data = $this->devices->lst($where, $page, $limit);
        $merNames = $this->merchantNames(array_map(static fn($r) => (int)$r['mer_id'], $data['list']));
        foreach ($data['list'] as &$row) {
            $row['mer_name'] = (int)$row['mer_id'] > 0 ? ($merNames[(int)$row['mer_id']] ?? '') : '平台仓（自营）';
            // 凭据是否已在本机环境变量里配好（只报布尔，不返回值）
            $row['cloud_credential_ready'] = (string)$row['driver'] === 'feie'
                ? $this->config->hasFeieCredential()
                : true;
        }
        unset($row);
        return $data;
    }

    /** 单台详情（脱敏） */
    public function detail(int $deviceId, int $merIdScope = 0): array
    {
        $device = $this->devices->byId($deviceId);
        if (!$device) throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '打印机不存在');
        if ($merIdScope > 0 && (int)$device['mer_id'] !== $merIdScope) {
            throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '打印机不存在');
        }
        $row = $this->devices->maskRow($device);
        $row['mer_name'] = (int)$row['mer_id'] > 0
            ? ($this->merchantNames([(int)$row['mer_id']])[(int)$row['mer_id']] ?? '')
            : '平台仓（自营）';
        $row['cloud_credential_ready'] = (string)$row['driver'] === 'feie'
            ? $this->config->hasFeieCredential()
            : true;
        $row['supports_papers'] = $this->printer->driver((string)$device['driver'])->supportedPapers();
        return $row;
    }

    /**
     * 新增/编辑（input.device_id 存在=编辑）
     * @param array $in
     * @param array $actor {operator_type, operator_uid, operator_name, mer_id}
     */
    public function save(array $in, array $actor = []): array
    {
        $deviceId = (int)($in['device_id'] ?? 0);
        $actorMerId = (int)($actor['mer_id'] ?? 0);
        if ($actorMerId > 0) {
            // 商户端只读：禁止写设备（平台统一维护，避免商户改坏仓内机）
            throw new PrintException(PrintErrorCode::OVERRIDE_DENIED, '品牌端只能查看打印机，新增/修改请联系平台运营');
        }
        if ($deviceId > 0) {
            $in['mer_id'] = (int)($this->devices->byId($deviceId)['mer_id'] ?? 0);
            $res = $this->devices->update($deviceId, $in);
        } else {
            if (trim((string)($in['device_no'] ?? '')) === '') {
                $in['device_no'] = $this->suggestDeviceNo((int)($in['mer_id'] ?? 0));
            }
            $res = $this->devices->create($in);
            $deviceId = (int)$res['device_id'];
        }
        // 保存后立即探活一次（A4/浏览器打印直接返回「未知」）
        $online = null;
        try {
            $online = $this->printer->refreshOnline($deviceId);
        } catch (\Throwable $e) {
            $online = null;
        }
        return ['device' => $this->detail($deviceId, 0), 'online' => $online];
    }

    /** 启用/停用（停用后新任务不可派发；已排队任务挂起等恢复） */
    public function setStatus(int $deviceId, int $status, array $actor = []): array
    {
        if ((int)($actor['mer_id'] ?? 0) > 0) {
            throw new PrintException(PrintErrorCode::OVERRIDE_DENIED, '品牌端只能查看打印机');
        }
        $res = $this->devices->setStatus($deviceId, $status);
        return array_merge($res, ['device' => $this->detail($deviceId, 0)]);
    }

    /** 刷新在线状态 */
    public function refresh(int $deviceId, int $merIdScope = 0): array
    {
        $device = $this->detail($deviceId, $merIdScope);
        return $this->printer->refreshOnline((int)$device['device_id']);
    }

    /** 批量刷新（平台列表页「刷新在线状态」按钮） */
    public function refreshAll(int $limit = 50): array
    {
        $data = $this->devices->lst(['status' => 1], 1, $limit);
        $out = [];
        foreach ($data['list'] as $row) {
            try {
                $out[] = $this->printer->refreshOnline((int)$row['device_id']);
            } catch (\Throwable $e) {
                $out[] = ['device_id' => (int)$row['device_id'], 'device_no' => (string)$row['device_no'], 'error' => $e->getMessage()];
            }
        }
        return ['refreshed' => count($out), 'list' => $out];
    }

    /**
     * 测试打印：走该设备真实驱动打一张测试页，落 print_log（task_id=0, action=test）
     * 不回显凭据；失败原因直接给一线看。
     */
    public function test(int $deviceId, array $actor = []): array
    {
        $device = $this->devices->byId($deviceId);
        if (!$device) throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '打印机不存在');
        $scope = (int)($actor['mer_id'] ?? 0);
        if ($scope > 0 && (int)$device['mer_id'] !== $scope) {
            throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '打印机不存在');
        }
        if ((int)$device['status'] !== 1) {
            throw new PrintException(PrintErrorCode::DEVICE_DISABLED, '打印机已停用，请先启用再测试');
        }
        $driver = $this->printer->driver((string)$device['driver']);
        $operatorName = (string)($actor['operator_name'] ?? '');
        $started = microtime(true);
        $ok = false;
        $errorCode = '';
        $errorMsg = '';
        $request = [];
        $response = [];
        try {
            $res = $driver->testPrint($device);
            $ok = (bool)($res['ok'] ?? false);
            $errorCode = (string)($res['error_code'] ?? '');
            $errorMsg = (string)($res['error_msg'] ?? '');
            $request = (array)($res['request'] ?? []);
            $response = (array)($res['response'] ?? []);
        } catch (PrintException $e) {
            $errorCode = $e->getErrCode();
            $errorMsg = $e->getMessage();
        } catch (\Throwable $e) {
            $errorCode = PrintErrorCode::PRINT_FAILED;
            $errorMsg = $e->getMessage();
        }
        $durationMs = (int)round((microtime(true) - $started) * 1000);
        $this->logs->add([
            'task_id' => 0,
            'task_no' => '',
            'doc_type' => 'test',
            'doc_no' => 'TEST-' . date('YmdHis'),
            'mer_id' => (int)$device['mer_id'],
            'attempt_no' => 1,
            'action' => 'test',
            'driver' => (string)$device['driver'],
            'device_id' => (int)$device['device_id'],
            'device_no' => (string)$device['device_no'],
            'status' => $ok ? 'success' : 'failed',
            'request' => $request,
            'response' => $response,
            'error_code' => $errorCode,
            'error_msg' => $errorMsg,
            'duration_ms' => $durationMs,
            'operator_type' => (string)($actor['operator_type'] ?? 'platform'),
            'operator_uid' => (int)($actor['operator_uid'] ?? 0),
            'operator_name' => $operatorName,
        ]);
        $this->devices->markTest($deviceId, $ok, $ok ? '测试打印成功' : ($errorCode . ' ' . $errorMsg));
        // 测试成功后顺手刷新在线状态
        $online = null;
        try {
            $online = $this->printer->refreshOnline($deviceId);
        } catch (\Throwable $e) {
        }
        return [
            'ok' => $ok,
            'error_code' => $errorCode,
            'error_msg' => $errorMsg,
            'duration_ms' => $durationMs,
            'format' => (string)($response['format'] ?? ''),
            // 浏览器打印：把测试页 HTML 回给前端落纸
            'content' => (string)$device['driver'] === 'browser' ? (string)($response['content'] ?? '') : null,
            'device' => $this->detail($deviceId, $scope),
            'online' => $online,
        ];
    }

    /** 下拉选项（前端表单用；一处维护枚举） */
    public function options(): array
    {
        return [
            'purposes' => $this->mapOptions(PrintDeviceRepository::PURPOSES),
            'drivers' => $this->mapOptions(PrintDeviceRepository::DRIVERS),
            'cloud_platforms' => $this->mapOptions(PrintDeviceRepository::CLOUD_PLATFORMS),
            'papers' => $this->mapOptions(PrintDeviceRepository::PAPERS),
            'online_status' => $this->mapOptions(PrintDeviceRepository::ONLINE_NAMES),
            'doc_types' => $this->mapOptions(PrintTemplateService::DOC_TYPES),
            'doc_papers' => PrintTemplateService::DOC_PAPERS,
            'feie_credential_ready' => $this->config->hasFeieCredential(),
            'feie_user_masked' => $this->config->feieUserMasked(),
            'reprint_free_limit' => $this->config->reprintFreeLimit(),
            'reprint_override_perm' => $this->config->reprintOverridePerm(),
            'escpos_enabled' => $this->config->escposEnabled(),
        ];
    }

    /** 商户端「我的打印机」只读视图（含本店最近打印任务摘要） */
    public function myDevices(int $merId, array $where = []): array
    {
        $data = $this->lst($where, 1, 100, $merId);
        $usage = [];
        try {
            $usage = Db::name('meishida_print_task')->where('mer_id', $merId)
                ->field('device_id,count(*) as task_count,max(create_time) as last_task_at')
                ->group('device_id')->select()->toArray();
        } catch (\Throwable $e) {
        }
        $map = [];
        foreach ($usage as $u) $map[(int)$u['device_id']] = $u;
        foreach ($data['list'] as &$row) {
            $u = $map[(int)$row['device_id']] ?? null;
            $row['task_count'] = (int)($u['task_count'] ?? 0);
            $row['last_task_at'] = (string)($u['last_task_at'] ?? '');
            $row['readonly'] = true;
        }
        unset($row);
        return $data;
    }

    // ---------------- 工具 ----------------

    protected function suggestDeviceNo(int $merId): string
    {
        $prefix = 'P-';
        $max = 0;
        try {
            $rows = Db::name(PrintDeviceRepository::TABLE)->where('mer_id', $merId)
                ->whereLike('device_no', $prefix . '%')->column('device_no');
            foreach ($rows as $no) {
                $n = (int)substr((string)$no, strlen($prefix));
                if ($n > $max) $max = $n;
            }
        } catch (\Throwable $e) {
        }
        return $prefix . str_pad((string)($max + 1), 2, '0', STR_PAD_LEFT);
    }

    /** @return array<int,string> */
    protected function merchantNames(array $merIds): array
    {
        $merIds = array_values(array_unique(array_filter(array_map('intval', $merIds))));
        if (!$merIds) return [];
        try {
            $rows = Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id');
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $id => $name) $out[(int)$id] = (string)$name;
        return $out;
    }

    /** @return array<int,array{value:string,label:string}> */
    protected function mapOptions(array $map): array
    {
        $out = [];
        foreach ($map as $k => $v) $out[] = ['value' => (string)$k, 'label' => (string)$v];
        return $out;
    }
}
