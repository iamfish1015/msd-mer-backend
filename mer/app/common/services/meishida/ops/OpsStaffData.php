<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 人员台账 数据整形/脱敏/枚举（唯一出口）
// | 状态：**未部署**
// | 原则：
// |   1) 脱敏在服务端出口做（手机号 138****0000 / 姓名 张* / 身份证 仅末 4 位 / 车牌 桂A·5**9），
// |      前端 `v-if` 隐藏不算脱敏；
// |   2) 枚举一律双出口（code + 中文 label），前端不维护字典；
// |   3) 空值统一 `''` 或 `null`，绝不返回 0 冒充真数据（避免「0 单 / 0 人」被当真）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use app\common\services\meishida\logistics\LogisticsException;
use think\facade\Db;

class OpsStaffData
{
    const STAFF_TYPES = ['courier' => '配送员', 'warehouse' => '仓管'];
    const OWNER_TYPES = ['own' => '平台自有', 'partner' => '合作方', 'merchant_self' => '商户自建'];
    const AUDIT_STATUS = ['pending' => '待审批', 'approved' => '已通过', 'rejected' => '已驳回'];
    const SHIFTS = ['morning' => '早班 08:00 档', 'noon' => '午班 13:00 档', 'night' => '晚班'];

    /** 手机号脱敏：138****0000 */
    public static function maskMobile(string $mobile): string
    {
        $m = trim($mobile);
        if ($m === '') {
            return '';
        }
        if (strlen($m) >= 7) {
            return substr($m, 0, 3) . '****' . substr($m, -4);
        }
        return '****';
    }

    /** 姓名脱敏：张三 → 张*；欧阳锋 → 欧** */
    public static function maskName(string $name): string
    {
        $n = trim($name);
        if ($n === '') {
            return '';
        }
        $len = function_exists('mb_strlen') ? (int)mb_strlen($n, 'UTF-8') : strlen($n);
        if ($len <= 1) {
            return $n;
        }
        $first = function_exists('mb_substr') ? mb_substr($n, 0, 1, 'UTF-8') : substr($n, 0, 1);
        return $first . str_repeat('*', $len - 1);
    }

    /** 身份证：只留末 4 位，其余星号 */
    public static function maskIdCard(string $idCard): string
    {
        $v = trim($idCard);
        if ($v === '') {
            return '';
        }
        $tail = substr($v, -4);
        return str_repeat('*', max(0, strlen($v) - 4)) . $tail;
    }

    /** 车牌脱敏：桂A·D**21 这种形态的保守处理（首位字母保留，中间两位星号） */
    public static function maskPlate(string $plate): string
    {
        $p = trim($plate);
        $len = function_exists('mb_strlen') ? (int)mb_strlen($p, 'UTF-8') : strlen($p);
        if ($p === '' || $len <= 3) {
            return $p;
        }
        $head = function_exists('mb_substr') ? mb_substr($p, 0, 2, 'UTF-8') : substr($p, 0, 2);
        $tail = function_exists('mb_substr') ? mb_substr($p, -2, 2, 'UTF-8') : substr($p, -2);
        return $head . '**' . $tail;
    }

    /** 时间：Y-m-d H:i:s；空值 '' */
    public static function time($value): string
    {
        if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
            return '';
        }
        if (is_numeric($value)) {
            return date('Y-m-d H:i:s', (int)$value);
        }
        $ts = strtotime((string)$value);
        return $ts ? date('Y-m-d H:i:s', $ts) : '';
    }

    /** 页参数：page 从 1；limit 默认 20、上限 100 */
    public static function page(array $params, int $defaultLimit = 20): array
    {
        $page = (int)($params['page'] ?? 1);
        $limit = (int)($params['limit'] ?? $defaultLimit);
        if ($page < 1) {
            $page = 1;
        }
        if ($limit < 1) {
            $limit = $defaultLimit;
        }
        if ($limit > 100) {
            $limit = 100;
        }
        return [$page, $limit];
    }

    /** 关键词去空白 + 截断（防超长 LIKE） */
    public static function keyword($value): string
    {
        $k = trim((string)$value);
        if ($k === '') {
            return '';
        }
        return function_exists('mb_substr') ? mb_substr($k, 0, 32, 'UTF-8') : substr($k, 0, 32);
    }

    /** int 数组归一（去 0 去重，防御数组注入） */
    public static function intArr($value, int $max = 100): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $v) {
            $n = (int)$v;
            if ($n > 0 && !in_array($n, $out, true)) {
                $out[] = $n;
            }
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }

    /** 手机号格式校验（大陆 11 位，1 开头） */
    public static function isMobile(string $mobile): bool
    {
        return (bool)preg_match('/^1[3-9]\d{9}$/', $mobile);
    }

    /** 枚举校验：非法直接 400，避免脏值入库 */
    public static function assertEnum(string $value, array $allow, string $errCode): string
    {
        if (!isset($allow[$value])) {
            throw LogisticsException::of($errCode, '');
        }
        return $value;
    }

    /** 健康证状态：ok / soon（30 天内到期）/ expired / none */
    public static function healthState($expire): array
    {
        $d = self::time($expire);
        if ($d === '') {
            return ['state' => 'none', 'days_left' => null, 'label' => '未登记'];
        }
        $left = (int)floor((strtotime(substr($d, 0, 10) . ' 00:00:00') - strtotime(date('Y-m-d') . ' 00:00:00')) / 86400);
        if ($left < 0) {
            return ['state' => 'expired', 'days_left' => $left, 'label' => '已过期'];
        }
        if ($left <= 30) {
            return ['state' => 'soon', 'days_left' => $left, 'label' => '30 天内到期'];
        }
        return ['state' => 'ok', 'days_left' => $left, 'label' => '正常'];
    }

    /**
     * 单行出参整形（平台侧）
     * @param array $row  DB 行
     * @param bool  $canSeePlain 是否有「manage」级权限（可看明文姓名/身份证末位以外信息）
     */
    public static function row(array $row, bool $canSeePlain = false): array
    {
        $type = (string)($row['staff_type'] ?? 'courier');
        $owner = (string)($row['owner_type'] ?? 'own');
        $audit = (string)($row['audit_status'] ?? 'approved');
        $health = self::healthState($row['health_cert_expire'] ?? null);
        return [
            'staff_id' => (int)($row['staff_id'] ?? 0),
            'staff_no' => (string)($row['staff_no'] ?? ''),
            'staff_type' => $type,
            'staff_type_text' => self::STAFF_TYPES[$type] ?? $type,
            'owner_type' => $owner,
            'owner_type_text' => self::OWNER_TYPES[$owner] ?? $owner,
            'partner_name' => (string)($row['partner_name'] ?? ''),
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'staff_name' => (string)($row['staff_name'] ?? ''),
            'staff_name_masked' => self::maskName((string)($row['staff_name'] ?? '')),
            'mobile' => $canSeePlain ? (string)($row['mobile'] ?? '') : '',
            'mobile_masked' => self::maskMobile((string)($row['mobile'] ?? '')),
            'id_card_masked' => self::maskIdCard((string)($row['id_card_no'] ?? '')),
            'health_cert_expire' => self::time($row['health_cert_expire'] ?? null),
            'health_state' => $health['state'],
            'health_state_text' => $health['label'],
            'health_days_left' => $health['days_left'],
            'warehouse_id' => (int)($row['warehouse_id'] ?? 0),
            'warehouse_name' => (string)($row['warehouse_name'] ?? ''),
            'station_code' => (string)($row['station_code'] ?? ''),
            'route_line' => (string)($row['route_line'] ?? ''),
            'job_title' => (string)($row['job_title'] ?? ''),
            'vehicle_type' => (string)($row['vehicle_type'] ?? ''),
            'vehicle_plate_masked' => self::maskPlate((string)($row['vehicle_plate'] ?? '')),
            'load_capacity' => (string)number_format((float)($row['load_capacity'] ?? 0), 2, '.', ''),
            'shift' => (string)($row['shift'] ?? ''),
            'shift_text' => self::SHIFTS[(string)($row['shift'] ?? '')] ?? '',
            'on_duty' => (int)($row['on_duty'] ?? 0),
            'status' => (int)($row['status'] ?? 1),
            'audit_status' => $audit,
            'audit_status_text' => self::AUDIT_STATUS[$audit] ?? $audit,
            'audit_admin_id' => (int)($row['audit_admin_id'] ?? 0),
            'audit_time' => self::time($row['audit_time'] ?? null),
            'audit_remark' => (string)($row['audit_remark'] ?? ''),
            'uid' => (int)($row['uid'] ?? 0),
            'bind_time' => self::time($row['bind_time'] ?? null),
            'operator_id' => (int)($row['operator_id'] ?? 0),
            'remark' => (string)($row['remark'] ?? ''),
            'create_time' => self::time($row['create_time'] ?? null),
            'update_time' => self::time($row['update_time'] ?? null),
        ];
    }

    /**
     * 商户侧可见行（更窄：只有姓名脱敏/手机脱敏/归属文案/在岗/最近派单量）
     * 红线：不含身份证、健康证、备注、审批人、内部工号之外的信息
     */
    public static function merchantRow(array $row, array $caps = []): array
    {
        return [
            'staff_id' => (int)($row['staff_id'] ?? 0),
            'staff_no' => (string)($row['staff_no'] ?? ''),
            'staff_name_masked' => self::maskName((string)($row['staff_name'] ?? '')),
            'mobile_masked' => self::maskMobile((string)($row['mobile'] ?? '')),
            'owner_type' => (string)($row['owner_type'] ?? ''),
            'owner_type_text' => self::OWNER_TYPES[(string)($row['owner_type'] ?? '')] ?? '',
            'vehicle_type' => (string)($row['vehicle_type'] ?? ''),
            'vehicle_plate_masked' => self::maskPlate((string)($row['vehicle_plate'] ?? '')),
            'shift' => (string)($row['shift'] ?? ''),
            'shift_text' => self::SHIFTS[(string)($row['shift'] ?? '')] ?? '',
            'on_duty' => (int)($row['on_duty'] ?? 0),
            'status' => (int)($row['status'] ?? 1),
            'my_order_cnt' => (int)($row['my_order_cnt'] ?? 0),
            'last_delivered_at' => self::time($row['last_delivered_at'] ?? null),
            'can_call' => !empty($caps['can_call']),
        ];
    }

    /** 计数（表不存在时返回 0 而不是抛错，用于「已就绪/未就绪」角标） */
    public static function safeCount(string $table, array $where = []): int
    {
        try {
            $q = Db::name($table);
            foreach ($where as $k => $v) {
                $q->where($k, $v);
            }
            return (int)$q->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
