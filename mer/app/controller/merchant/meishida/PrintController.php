<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：商户端 - 我的打印机（只读）/ 我的打单任务 / 补打重投
// | OWNER: b2-print
// | 路由：route/merchant/meishidaPrint.php（前缀 /mer/meishida/print/*）
// |   1 GET  device/lst       我的打印机（只读，仅本商户/本仓；key 从不返回）
// |   2 GET  task/lst         我的打单任务与留痕（自动按 token 的 mer_id 收敛）
// |   3 POST task/:id/print   补打/重投（第 4 次补打需 print.reprint_override）
// | 鉴权：MerchantTokenMiddleware（merId 只从 token 取，禁止入参传 mer_id）
// |       + MerchantAuthMiddleware + MerchantPermMiddleware
// | 判权：MerchantPermService（唯一判权入口，fail-closed）
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\print\PrintErrorCode;
use app\common\services\meishida\print\PrintException;
use app\common\services\meishida\print\PrinterDeviceService;
use app\common\services\meishida\print\PrinterService;
use app\common\services\meishida\print\PrintResponse;
use app\common\repositories\meishida\PrintTaskRepository;
use crmeb\basic\BaseController;
use think\App;

class PrintController extends BaseController
{
    /** @var PrinterDeviceService */
    protected $devices;

    /** @var PrinterService */
    protected $printer;

    /** @var PrintTaskRepository */
    protected $tasks;

    public function __construct(App $app, PrinterDeviceService $devices, PrinterService $printer, PrintTaskRepository $tasks)
    {
        parent::__construct($app);
        $this->devices = $devices;
        $this->printer = $printer;
        $this->tasks = $tasks;
    }

    /** 我的打印机（只读）：purpose/status/online_status/keyword */
    public function deviceLst()
    {
        try {
            $merId = $this->merId();
            if ($merId <= 0) throw new PrintException(PrintErrorCode::BAD_REQUEST, '请先登录品牌账号');
            $where = $this->request->params(['keyword', 'purpose', 'status', 'online_status']);
            foreach ($where as $k => $v) { if ($v === null) $where[$k] = ''; }
            return PrintResponse::ok($this->devices->myDevices($merId, $where));
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'mer/print/device/lst');
        }
    }

    /** 我的打单任务与留痕：doc_no/doc_type/status/date_start/date_end/page/limit */
    public function taskLst()
    {
        try {
            $merId = $this->merId();
            if ($merId <= 0) throw new PrintException(PrintErrorCode::BAD_REQUEST, '请先登录品牌账号');
            [$page, $limit] = $this->getPage();
            $where = $this->request->params(['doc_no', 'doc_type', 'status', 'date_start', 'date_end']);
            foreach ($where as $k => $v) {
                if ($v === null) $where[$k] = '';
            }
            $where['mer_id'] = $merId; // 强制收敛，不接受前端传 mer_id
            $data = $this->tasks->lst($where, $page, $limit);
            if ((int)$this->request->param('include_log', 0) === 1) {
                foreach ($data['list'] as &$row) {
                    $row['logs'] = $this->printer->taskDetail((int)$row['task_id'], $merId)['logs'] ?? [];
                }
                unset($row);
            }
            return PrintResponse::ok($data);
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'mer/print/task/lst');
        }
    }

    /**
     * 补打 / 重投
     * body：{mode:retry|reprint, override_reason?, device_id?}
     * 同一单据免费补打 3 次；第 4 次起需要主管权限码 print.reprint_override，否则 403 + 留痕。
     */
    public function taskPrint($id)
    {
        try {
            $merId = $this->merId();
            if ($merId <= 0) throw new PrintException(PrintErrorCode::BAD_REQUEST, '请先登录品牌账号');
            $taskId = (int)$id;
            if ($taskId <= 0) throw new PrintException(PrintErrorCode::BAD_REQUEST, '缺少任务 ID');

            // 基础打单权限（fail-closed）：店主天然全权
            if (!$this->permAllowed('print.reprint')) {
                throw new PrintException(
                    PrintErrorCode::OVERRIDE_DENIED,
                    '无此权限：打单/补打。请让店主在『员工与权限』里勾选「打单与补打」后重试'
                );
            }

            $opt = [
                'mode' => (string)$this->request->param('mode', ''),
                'device_id' => (int)$this->request->param('device_id', 0),
                'override_reason' => (string)$this->request->param('override_reason', ''),
            ];
            $actor = $this->actor($merId);
            // 第 4 次补打：主管权限码
            if ($this->needOverride($taskId, $merId)) {
                $reason = trim((string)$opt['override_reason']);
                if ($reason === '' || mb_strlen($reason) < 4) {
                    throw new PrintException(PrintErrorCode::OVERRIDE_DENIED, '第 4 次补打必须填写补打原因（不少于 4 个字）');
                }
                $actor['override_granted'] = $this->permAllowed('print.reprint_override');
            }
            $res = $this->printer->printTask($taskId, $actor, $opt);
            return PrintResponse::ok($res, !empty($res['queued']) ? '打印机离线：任务继续排队' : '已下发打印');
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'mer/print/task/print');
        }
    }

    /** 模板预览（商户端也可预览本店单据）：{doc_type,biz_type,biz_no,paper} */
    public function preview()
    {
        try {
            $merId = $this->merId();
            if ($merId <= 0) throw new PrintException(PrintErrorCode::BAD_REQUEST, '请先登录品牌账号');
            $in = $this->request->params(['doc_type', 'biz_type', 'biz_no', 'paper', 'orientation']);
            foreach ($in as $k => $v) {
                if ($v === null) $in[$k] = '';
            }
            if ($in['doc_type'] === '') $in['doc_type'] = 'receipt';
            if ($in['biz_type'] === '') $in['biz_type'] = 'order';
            if ($in['paper'] === '') $in['paper'] = 'a4';
            $in['mer_id'] = $merId; // 只能预览本店单据
            return PrintResponse::ok($this->printer->preview($in));
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'mer/print/template/preview');
        }
    }

    // ---------------- 身份 / 判权 ----------------

    protected function merId(): int
    {
        try {
            return (int)$this->request->merId();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    protected function merAdmin(): array
    {
        $info = [];
        try {
            if ($this->request->hasMacro('merAdminInfo')) {
                $x = $this->request->merAdminInfo();
                $info = is_array($x) ? $x : (array)$x;
            }
        } catch (\Throwable $e) {
        }
        return $info;
    }

    protected function actor(int $merId): array
    {
        $admin = $this->merAdmin();
        $adminId = (int)($admin['admin_id'] ?? ($this->request->hasMacro('merAdminId') ? $this->request->merAdminId() : 0));
        $name = (string)($admin['account'] ?? ($admin['real_name'] ?? ''));
        return [
            'operator_type' => 'merchant',
            'operator_uid' => $adminId,
            'operator_name' => $name !== '' ? $name : ('mer:' . $merId),
            'mer_id' => $merId,
            'admin_level' => (int)($admin['level'] ?? 0),
        ];
    }

    /**
     * 商户端判权（MerchantPermService::canPc，唯一判权入口）
     * 兼容：权限码目录尚未登记 print.* 时，PC 主账号（level=0 店主）仍放行（店主天然全权），
     *       子账号一律 fail-closed。
     */
    protected function permAllowed(string $code): bool
    {
        $admin = $this->merAdmin();
        $level = (int)($admin['level'] ?? 0);
        try {
            $svc = app()->make(\app\common\services\meishida\MerchantPermService::class);
            if (method_exists($svc, 'canPc')) {
                if ($svc->canPc($admin, $code)) return true;
            }
        } catch (\Throwable $e) {
            // 判权异常：走下面的店主兜底，子账号仍拒绝
        }
        return $level === 0;
    }

    protected function needOverride(int $taskId, int $merId): bool
    {
        try {
            $detail = $this->printer->taskDetail($taskId, $merId);
            return !empty($detail['reprint_need_override']);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
