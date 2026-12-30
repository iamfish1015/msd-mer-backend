<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：平台后台 - 打印任务 / 补打 / 模板预览（/sys/meishida/print/*）
// | OWNER: b2-print
// | 路由：route/admin/meishidaPrint.php
// |   5 GET  task/lst        任务查询（include_log=1 时带每次尝试）
// |   6 POST task/create     建任务并打印（幂等键 task_id 幂等）
// |   7 POST task/:id/print  重投/补打（mode=retry|reprint；第 4 次补打需主管权限点）
// |   8 GET  template/preview 模板预览（不落任务、不出纸）
// | 另：GET task/detail/:id（任务详情+日志）、POST task/retry-due（到期任务批量重投）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\print\PrintErrorCode;
use app\common\services\meishida\print\PrintException;
use app\common\services\meishida\print\PrinterService;
use app\common\services\meishida\print\PrintResponse;
use app\common\repositories\meishida\PrintTaskRepository;
use crmeb\basic\BaseController;
use think\App;

class PrintTaskController extends BaseController
{
    /** @var PrinterService */
    protected $printer;

    /** @var PrintTaskRepository */
    protected $tasks;

    public function __construct(App $app, PrinterService $printer, PrintTaskRepository $tasks)
    {
        parent::__construct($app);
        $this->printer = $printer;
        $this->tasks = $tasks;
    }

    /** 任务查询：doc_no/doc_type/status/driver/device_id/mer_id/date_start/date_end/page/limit/include_log */
    public function lst()
    {
        try {
            [$page, $limit] = $this->getPage();
            $where = $this->request->params(['doc_no', 'doc_type', 'status', 'driver', 'device_id', 'mer_id', 'task_no', 'operator_uid', 'date_start', 'date_end']);
            foreach ($where as $k => $v) { if ($v === null) $where[$k] = ''; }
            $data = $this->tasks->lst($where, $page, $limit);
            if ((int)$this->request->param('include_log', 0) === 1) {
                foreach ($data['list'] as &$row) {
                    $row['logs'] = $this->printer->taskDetail((int)$row['task_id'], 0)['logs'] ?? [];
                }
                unset($row);
            }
            return PrintResponse::ok($data);
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/task/lst');
        }
    }

    /** 任务详情 + 每次尝试日志 + 同单据补打留痕 */
    public function detail($id)
    {
        try {
            return PrintResponse::ok($this->printer->taskDetail((int)$id, 0));
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/task/detail');
        }
    }

    /**
     * 建任务并打印
     * body：{doc_type, biz_type, biz_no, paper, device_id|device_no, warehouse_code?, idempotency_key?, remark?}
     */
    public function create()
    {
        try {
            $in = $this->request->post();
            $key = trim((string)$this->request->header('x-idempotency-key', ''));
            if ($key !== '' && empty($in['idempotency_key'])) $in['idempotency_key'] = $key;
            $res = $this->printer->createTask($in, $this->actor());
            $msg = !empty($res['idempotent']) ? (string)($res['message'] ?? '幂等命中')
                : (!empty($res['queued']) ? '打印机离线：任务已排队' : '打印指令已下发');
            return PrintResponse::ok($res, $msg);
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/task/create');
        }
    }

    /**
     * 重投 / 补打
     * body：{mode:retry|reprint, override_reason?, device_id?}
     * 补打第 4 次起需要平台权限点 meishidaPrintReprintOverride（超管天然通过）；
     * 平台侧强制要求 override_reason（留痕可追）。
     */
    public function print($id)
    {
        try {
            $taskId = (int)$id;
            $opt = [
                'mode' => (string)$this->request->param('mode', ''),
                'device_id' => (int)$this->request->param('device_id', 0),
                'override_reason' => (string)$this->request->param('override_reason', ''),
            ];
            $actor = $this->actor();
            // 平台端主管权限点：AdminAuthMiddleware 的 checkAuth；超管/已登记节点放行
            $actor['check_auth'] = function ($name, $vars) {
                try {
                    if ($this->request->hasMacro('checkAuth')) return (bool)$this->request->checkAuth($name, $vars);
                } catch (\Throwable $e) {
                    return false;
                }
                return false;
            };
            // 第 4 次补打必须写原因（>=4 字），否则拒绝
            $needOverride = $this->needOverride($taskId);
            if ($needOverride) {
                $reason = trim((string)$opt['override_reason']);
                if ($reason === '' || mb_strlen($reason) < 4) {
                    throw new PrintException(PrintErrorCode::OVERRIDE_DENIED, '第 4 次补打必须填写补打原因（不少于 4 个字）并由主管授权');
                }
            }
            $res = $this->printer->printTask($taskId, $actor, $opt);
            return PrintResponse::ok($res, !empty($res['queued']) ? '打印机离线：任务继续排队' : '已下发打印');
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/task/print');
        }
    }

    /** 到期任务批量重投（离线恢复/退避到期）——运营「一键补打」入口 */
    public function retryDue()
    {
        try {
            $limit = (int)$this->request->param('limit', 50);
            $res = $this->printer->drainDue($limit > 0 ? $limit : 50, $this->actor());
            return PrintResponse::ok($res, '到期任务已重投');
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/task/retryDue');
        }
    }

    /** 模板预览：{doc_type, biz_type, biz_no, paper, mer_id?} → HTML/文本 */
    public function preview()
    {
        try {
            $in = $this->request->params(['doc_type', 'biz_type', 'biz_no', 'paper', 'orientation', 'mer_id']);
            foreach ($in as $k => $v) {
                if ($v === null) $in[$k] = '';
            }
            if ($in['doc_type'] === '') $in['doc_type'] = 'pick';
            if ($in['biz_type'] === '') $in['biz_type'] = 'batch';
            if ($in['paper'] === '') $in['paper'] = 'a4';
            $out = $this->printer->preview($in);
            // raw=1 直接返回 HTML（新窗口打开预览/打印），否则 JSON
            if ((int)$this->request->param('raw', 0) === 1 && (string)$out['format'] === 'html') {
                return response((string)$out['content'], 200, ['Content-Type' => 'text/html; charset=utf-8']);
            }
            return PrintResponse::ok($out);
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/template/preview');
        }
    }

    /** 是否已用满免费补打额度（用于平台侧强制填写原因） */
    protected function needOverride(int $taskId): bool
    {
        try {
            $detail = $this->printer->taskDetail($taskId, 0);
            return !empty($detail['reprint_need_override']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 平台操作人身份 */
    protected function actor(): array
    {
        $uid = 0;
        $name = 'platform';
        $level = 0;
        try {
            if ($this->request->hasMacro('adminId')) $uid = (int)$this->request->adminId();
            if ($this->request->hasMacro('adminInfo')) {
                $info = $this->request->adminInfo();
                if (is_array($info)) {
                    $uid = $uid ?: (int)($info['admin_id'] ?? 0);
                    $name = (string)($info['account'] ?? $name);
                    $level = (int)($info['level'] ?? 0);
                } else {
                    $uid = $uid ?: (int)($info->admin_id ?? 0);
                    $name = (string)($info->account ?? $name);
                    $level = (int)($info->level ?? 0);
                }
            }
        } catch (\Throwable $e) {
        }
        return [
            'operator_type' => 'platform',
            'operator_uid' => $uid,
            'operator_name' => $name !== '' ? $name : ('admin:' . $uid),
            'mer_id' => 0,
            'admin_level' => $level,
        ];
    }
}
