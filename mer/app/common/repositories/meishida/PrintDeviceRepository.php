<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打印机设备仓库
// | OWNER: b2-print
// | 表：eb_meishida_print_device
// | 红线：表里没有 key 字段。云平台凭据只放 .env（见 config/meishida_print.php）；
// |       本仓库对外输出统一走 maskRow()，任何接口都不返回凭据。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\print\PrintErrorCode;
use app\common\services\meishida\print\PrintException;
use think\facade\Db;

class PrintDeviceRepository
{
    const TABLE = 'meishida_print_device';

    /** 在线状态码 => 文案 */
    const ONLINE_NAMES = [0 => '离线', 1 => '在线', 2 => '未知/不适用'];

    /** 用途（multi = 多用：可承接 拣货单 / 回单 / 同城标签） */
    const PURPOSES = ['pick' => '拣货单', 'handover' => '交接单', 'receipt' => '回单', 'label' => '同城标签', 'waybill' => '快递面单', 'multi' => '多用（拣货/回单/同城标签）'];

    /** 驱动 */
    const DRIVERS = ['browser' => '浏览器打印(A4)', 'escpos_local' => '局域网ESC/POS', 'feie' => '飞鹅云'];

    /** 云平台 */
    const CLOUD_PLATFORMS = ['none' => '无（浏览器/局域网）', 'feie' => '飞鹅', 'yilianyun' => '易联云', 'express' => '快递电子面单'];

    /** 纸型 */
    const PAPERS = ['a4' => 'A4', 'mm80' => '80mm 热敏', 'mm58' => '58mm 热敏', 'label40x60' => '40×60 不干胶标签', 'label50x70' => '50×70 不干胶标签', 'label60x40' => '60×40 标签', 'waybill100x150' => '100×150 面单'];

    /**
     * 设备清单
     * @param array $where keyword/purpose/driver/status/online_status/mer_id/warehouse_code/id
     */
    public function lst(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::TABLE)->where('is_del', 0);
        if (!empty($where['id'])) $q->where('device_id', (int)$where['id']);
        if (isset($where['mer_id']) && $where['mer_id'] !== '' && $where['mer_id'] !== null) {
            $q->where('mer_id', (int)$where['mer_id']);
        }
        if (!empty($where['warehouse_code'])) $q->where('warehouse_code', (string)$where['warehouse_code']);
        if (!empty($where['purpose'])) $q->where('purpose', (string)$where['purpose']);
        if (!empty($where['driver'])) $q->where('driver', (string)$where['driver']);
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $q->where('status', (int)$where['status']);
        }
        if (isset($where['online_status']) && $where['online_status'] !== '' && $where['online_status'] !== null) {
            $q->where('online_status', (int)$where['online_status']);
        }
        if (!empty($where['keyword'])) {
            $kw = (string)$where['keyword'];
            $q->where(function ($w) use ($kw) {
                $w->whereLike('device_no|device_name|location|printer_sn|brand', '%' . $kw . '%');
            });
        }
        $total = (clone $q)->count();
        $rows = $q->order('mer_id asc,device_no asc,device_id asc')->page($page, $limit)->select()->toArray();
        return ['list' => array_map([$this, 'maskRow'], $rows), 'total' => (int)$total];
    }

    public function byId(int $deviceId): ?array
    {
        if ($deviceId <= 0) return null;
        $row = Db::name(self::TABLE)->where('device_id', $deviceId)->where('is_del', 0)->find();
        return $row ?: null;
    }

    public function byNo(int $merId, string $deviceNo): ?array
    {
        $deviceNo = trim($deviceNo);
        if ($deviceNo === '') return null;
        $row = Db::name(self::TABLE)->where('mer_id', $merId)->where('device_no', $deviceNo)
            ->where('is_del', 0)->find();
        return $row ?: null;
    }

    /** 某用途可用的启用设备（建任务时挑机用） */
    public function usableFor(int $merId, string $purpose, string $paper = ''): array
    {
        $q = Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0)
            ->where('status', 1)->whereIn('purpose', [$purpose, 'multi']);
        if ($paper !== '') $q->where('paper', $paper);
        return $q->order('online_status desc,device_id asc')->select()->toArray();
    }

    /** 新建（同商户内 device_no 唯一；冲突抛 DEVICE_DUPLICATE） */
    public function create(array $data): array
    {
        $now = date('Y-m-d H:i:s');
        $row = $this->normalize($data);
        if ($row['device_no'] === '') {
            throw new PrintException(PrintErrorCode::BAD_REQUEST, '设备编号 device_no 必填');
        }
        $row['create_time'] = $now;
        $row['update_time'] = $now;
        $row['is_del'] = 0;
        if ($this->byNo((int)$row['mer_id'], (string)$row['device_no'])) {
            throw new PrintException(PrintErrorCode::DEVICE_DUPLICATE, '设备编号已存在：' . $row['device_no']);
        }
        try {
            $id = (int)Db::name(self::TABLE)->insertGetId($row);
        } catch (\Throwable $e) {
            if (stripos((string)$e->getMessage(), 'Duplicate entry') !== false) {
                throw new PrintException(PrintErrorCode::DEVICE_DUPLICATE, '设备编号已存在：' . $row['device_no']);
            }
            throw $e;
        }
        return ['device_id' => $id, 'device_no' => $row['device_no']];
    }

    /** 编辑（编号与归属不通过编辑接口变更） */
    public function update(int $deviceId, array $data): array
    {
        $old = $this->byId($deviceId);
        if (!$old) throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '打印机不存在');
        $row = $this->normalize($data, $old);
        unset($row['device_no'], $row['mer_id']);
        $row['update_time'] = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('device_id', $deviceId)->update($row);
        return ['device_id' => $deviceId, 'device_no' => (string)$old['device_no']];
    }

    public function setStatus(int $deviceId, int $status): array
    {
        $old = $this->byId($deviceId);
        if (!$old) throw new PrintException(PrintErrorCode::DEVICE_NOT_FOUND, '打印机不存在');
        $status = $status === 1 ? 1 : 0;
        Db::name(self::TABLE)->where('device_id', $deviceId)->update([
            'status' => $status,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['device_id' => $deviceId, 'status' => $status];
    }

    public function setOnline(int $deviceId, int $status, string $detail = ''): void
    {
        $now = date('Y-m-d H:i:s');
        $data = [
            'online_status' => in_array($status, [0, 1, 2], true) ? $status : 2,
            'online_detail' => mb_substr($detail, 0, 255),
            'online_checked_at' => $now,
            'update_time' => $now,
        ];
        if ($status === 1) $data['last_online_at'] = $now;
        Db::name(self::TABLE)->where('device_id', $deviceId)->update($data);
    }

    public function markTest(int $deviceId, bool $ok, string $detail = ''): void
    {
        Db::name(self::TABLE)->where('device_id', $deviceId)->update([
            'last_test_at' => date('Y-m-d H:i:s'),
            'last_test_ok' => $ok ? 1 : 0,
            'last_test_detail' => mb_substr($detail, 0, 255),
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    // ---------------- 归一化 / 脱敏 ----------------

    /** 白名单写入（拒绝任何非表字段，天然挡住 key/user 之类字段被塞进来） */
    protected function normalize(array $data, ?array $old = null): array
    {
        $pick = static function (string $k, $default = '') use ($data, $old) {
            if (array_key_exists($k, $data)) return $data[$k];
            if ($old !== null && array_key_exists($k, $old)) return $old[$k];
            return $default;
        };
        $driver = (string)$pick('driver', 'browser');
        if (!isset(self::DRIVERS[$driver])) {
            throw new PrintException(PrintErrorCode::DEVICE_NO_DRIVER, '不支持的接入方式：' . $driver);
        }
        $paper = (string)$pick('paper', 'a4');
        // 兼容旧设备纸型别名：60x40 统一为 label60x40
        if ($paper === '60x40') $paper = 'label60x40';
        if (!isset(self::PAPERS[$paper])) {
            throw new PrintException(PrintErrorCode::BAD_REQUEST, '不支持的纸型：' . $paper);
        }
        $purpose = (string)$pick('purpose', 'pick');
        if (!isset(self::PURPOSES[$purpose])) {
            throw new PrintException(PrintErrorCode::BAD_REQUEST, '不支持的用途：' . $purpose);
        }
        $cloud = (string)$pick('cloud_platform', $driver === 'feie' ? 'feie' : 'none');
        if (!isset(self::CLOUD_PLATFORMS[$cloud])) $cloud = 'none';
        return [
            'mer_id' => (int)$pick('mer_id', 0),
            'warehouse_code' => mb_substr((string)$pick('warehouse_code', ''), 0, 32),
            'device_no' => mb_substr(trim((string)$pick('device_no', '')), 0, 32),
            'device_name' => mb_substr((string)$pick('device_name', ''), 0, 64),
            'location' => mb_substr((string)$pick('location', ''), 0, 64),
            'purpose' => $purpose,
            'brand' => mb_substr((string)$pick('brand', ''), 0, 50),
            'model' => mb_substr((string)$pick('model', ''), 0, 64),
            'paper' => $paper,
            'driver' => $driver,
            'cloud_platform' => $cloud,
            'printer_sn' => mb_substr(trim((string)$pick('printer_sn', '')), 0, 64),
            'credential_source' => mb_substr((string)$pick('credential_source', $driver === 'feie' ? 'env:MSD_FEIE_DEFAULT' : ''), 0, 64),
            'ip' => mb_substr(trim((string)$pick('ip', '')), 0, 64),
            'port' => max(0, min(65535, (int)$pick('port', 9100))),
            'copies' => max(1, min(5, (int)$pick('copies', 1))),
            'status' => (int)$pick('status', 1) === 0 ? 0 : 1,
            'remark' => mb_substr((string)$pick('remark', ''), 0, 255),
        ];
    }

    /** 对外脱敏：绝不返回凭据；机器号只露头尾 */
    public function maskRow(array $row): array
    {
        $row = (array)$row;
        $sn = (string)($row['printer_sn'] ?? '');
        unset($row['is_del']);
        $row['device_id'] = (int)($row['device_id'] ?? 0);
        $row['mer_id'] = (int)($row['mer_id'] ?? 0);
        $row['status'] = (int)($row['status'] ?? 1);
        $row['online_status'] = (int)($row['online_status'] ?? 2);
        $row['online_status_name'] = self::ONLINE_NAMES[$row['online_status']] ?? '未知';
        $row['purpose_name'] = self::PURPOSES[$row['purpose'] ?? ''] ?? (string)($row['purpose'] ?? '');
        $row['driver_name'] = self::DRIVERS[$row['driver'] ?? ''] ?? (string)($row['driver'] ?? '');
        $row['cloud_platform_name'] = self::CLOUD_PLATFORMS[$row['cloud_platform'] ?? ''] ?? '';
        $row['paper_name'] = self::PAPERS[$row['paper'] ?? ''] ?? (string)($row['paper'] ?? '');
        // 机器号脱敏：91****02（密钥类字段表里根本没有，无需处理）
        $row['printer_sn'] = $this->maskSn($sn);
        $row['credential_configured'] = trim((string)($row['credential_source'] ?? '')) !== '';
        return $row;
    }

    public function maskSn(string $sn): string
    {
        $len = strlen($sn);
        if ($len === 0) return '';
        if ($len <= 4) return str_repeat('*', $len);
        return substr($sn, 0, 2) . str_repeat('*', max(2, $len - 4)) . substr($sn, -2);
    }
}
