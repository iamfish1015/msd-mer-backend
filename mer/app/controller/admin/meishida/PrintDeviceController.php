<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：平台后台 - 打印机管理（/sys/meishida/print/device/*）
// | OWNER: b2-print
// | 路由：route/admin/meishidaPrint.php
// |   1 GET  device/lst        设备清单（含在线状态，sn 脱敏，无 key）
// |   2 POST device/save       新增/编辑（input.device_id 存在=编辑）
// |   3 POST device/:id/status 启用/停用
// |   4 POST device/:id/test   测试打印（真走驱动，留痕）
// | 另：GET device/options（表单枚举）、POST device/refresh（批量刷新在线状态）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\print\PrintResponse;
use app\common\services\meishida\print\PrinterDeviceService;
use crmeb\basic\BaseController;
use think\App;

class PrintDeviceController extends BaseController
{
    /** @var PrinterDeviceService */
    protected $service;

    public function __construct(App $app, PrinterDeviceService $service)
    {
        parent::__construct($app);
        $this->service = $service;
    }

    /** 设备清单：keyword/purpose/driver/status/online_status/warehouse_code/page/limit */
    public function lst()
    {
        try {
            [$page, $limit] = $this->getPage();
            $where = $this->request->params(['keyword', 'purpose', 'driver', 'status', 'online_status', 'warehouse_code', 'id']);
            foreach ($where as $k => $v) { if ($v === null) $where[$k] = ''; }
            return PrintResponse::ok($this->service->lst($where, $page, $limit, 0));
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/device/lst');
        }
    }

    /** 表单枚举（用途/驱动/云平台/纸型/单据类型×纸型/补打规则） */
    public function options()
    {
        try {
            return PrintResponse::ok($this->service->options());
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/device/options');
        }
    }

    /** 新增/编辑：device_no/device_name/location/purpose/brand/model/paper/driver/cloud_platform/printer_sn/ip/port/mer_id/warehouse_code/status/remark */
    public function save()
    {
        try {
            $in = $this->request->post();
            return PrintResponse::ok($this->service->save($in, $this->actor()), '保存成功');
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/device/save');
        }
    }

    /** 启用/停用：{status:0|1} */
    public function status($id)
    {
        try {
            $status = (int)$this->request->param('status', 1);
            return PrintResponse::ok($this->service->setStatus((int)$id, $status, $this->actor()), '状态已更新');
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/device/status');
        }
    }

    /** 测试打印：真走该设备驱动打一张测试页，并落 print_log(action=test) */
    public function test($id)
    {
        try {
            return PrintResponse::ok($this->service->test((int)$id, $this->actor()));
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/device/test');
        }
    }

    /** 批量刷新在线状态 */
    public function refresh()
    {
        try {
            $limit = (int)$this->request->param('limit', 50);
            return PrintResponse::ok($this->service->refreshAll($limit > 0 ? $limit : 50));
        } catch (\Throwable $e) {
            return PrintResponse::fromException($e, 'sys/print/device/refresh');
        }
    }

    /** 平台操作人身份（AdminTokenMiddleware 已注入） */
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
