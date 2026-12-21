<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约公共辅助（时间/照片/脱敏/文案/截止时刻/商户接收人）
// | OWNER: b3-be-flow-b
// | 说明：纯函数静态工具；不写库（除 merchantOwnerUid 只读查询）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use think\facade\Db;

class LogisticsSupport
{
    const NODE_TEXT = [
        'order_printed' => '已打单',
        'wh_received'   => '冷库已收货',
        'sorted'        => '已分拣',
        'handed_over'   => '已交邮政',
        'delivered'     => '已送达',
        'signed'        => '已签收',
        'exception'     => '异常',
    ];

    const NODE_SEQ = [
        'order_printed' => 10,
        'wh_received'   => 20,
        'sorted'        => 30,
        'handed_over'   => 40,
        'delivered'     => 60,
        'signed'        => 70,
        'exception'     => 90,
    ];

    /**
     * V5.13 配送员打卡 6 类节点文案（与 LogisticsCheckinService::NODE_TEXT 同源）
     * 说明：打卡节点不动上面 B3 的 NODE_TEXT/NODE_SEQ（仓内扫码链路），只在这里追加别名，
     *       供轨迹/看板/小程序把 'depart' 之类编码翻成人话。
     */
    const CHECKIN_NODE_TEXT = [
        'accept'        => '已接单',
        'arrive_pickup' => '已到店/到仓取货',
        'depart'        => '已取货出发',
        'arrive'        => '已到达客户',
        'deliver'       => '已送达',
        'exception'     => '异常',
    ];

    const TEMP_ZONE_TEXT = [
        'frozen'  => '冷冻',
        'chill'   => '冷藏',
        'ambient' => '常温',
    ];

    const LOGISTICS_STATUS_TEXT = [
        'wait_print'  => '待打单',
        'printed'     => '已打单',
        'received'    => '冷库已收货',
        'sorted'      => '已分拣',
        'handed'      => '已交邮政',
        'delivering'  => '运输中',
        'delivered'   => '已送达待签收',
        'signed'      => '已签收',
        'completed'   => '已完成',
        'exception'   => '异常',
    ];

    const EXCEPTION_TYPE_TEXT = [
        'reject'     => '拒收',
        'shortage'   => '少件',
        'damaged'    => '破损',
        'temp'       => '温控',
        'overdue'    => '超时',
        'wrong_item' => '错货',
        'other'      => '其他',
    ];

    const EXCEPTION_STATUS_TEXT = [
        0 => '待处理',
        1 => '处理中',
        2 => '已解决',
        3 => '已关闭',
        4 => '已作废',
    ];

    const RESPONSIBLE_TEXT = [
        'merchant'  => '商户',
        'warehouse' => '冷库',
        'courier'   => '配送员',
        'postal'    => '邮政',
        'platform'  => '平台',
        'buyer'     => '买家',
        'unknown'   => '待认定',
    ];

    const RESOLUTION_TEXT = [
        'reship'     => '补发',
        'refund'     => '退款',
        'return'     => '退回',
        'compensate' => '赔付',
        'waive'      => '免责',
        'none'       => '无',
    ];

    // ------------------------------------------------------------------
    // 时间
    // ------------------------------------------------------------------

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /**
     * 解析时间入参：支持 'YYYY-MM-DD HH:mm:ss' / 'YYYY-MM-DD HH:mm' / 时间戳 / ISO；空则返回 $default（默认 now）
     */
    public static function parseDateTime($value, string $default = ''): string
    {
        $value = trim((string)($value ?? ''));
        if ($value === '') {
            return $default !== '' ? $default : self::now();
        }
        if (ctype_digit($value)) {
            $ts = (int)$value;
            if ($ts > 100000000000) $ts = (int)floor($ts / 1000); // 毫秒
            if ($ts <= 0) {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '时间格式不正确');
            }
            return date('Y-m-d H:i:s', $ts);
        }
        $ts = strtotime(str_replace('T', ' ', $value));
        if ($ts === false || $ts <= 0) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '时间格式不正确：' . $value);
        }
        return date('Y-m-d H:i:s', $ts);
    }

    /** P0 单班有效送达承诺时刻（一律 18:00，`logistics.deadline_noon`；deadline_morning 仅保留配置不启用） */
    public static function deadlineTime(): string
    {
        try {
            $v = trim((string)app()->make(LogisticsConfigService::class)->get('logistics.deadline_noon', '18:00'));
        } catch (\Throwable $e) {
            $v = '18:00';
        }
        return preg_match('/^\d{2}:\d{2}$/', $v) ? $v : '18:00';
    }

    /** 批次有效送达截止时间（delivery_date + 18:00） */
    public static function deadlineForBatch(array $batch): string
    {
        $date = trim((string)($batch['delivery_date'] ?? ''));
        if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
            $date = date('Y-m-d');
        } else {
            $date = substr($date, 0, 10);
        }
        return $date . ' ' . self::deadlineTime() . ':00';
    }

    /** 业务时间晚于截止时间（按分钟向下取整比较，<= 截止算准时） */
    public static function isLate(string $businessTime, string $deadline): bool
    {
        $b = strtotime($businessTime);
        $d = strtotime($deadline);
        if ($b === false || $d === false) return false;
        return $b > $d;
    }

    // ------------------------------------------------------------------
    // 剩余时长（V5.14 · G-04）：截单/承诺送达/剩余秒/超时分钟（服务端唯一口径）
    // ------------------------------------------------------------------
    // 口径要点（详见交付文档 01-剩余时长契约与实现.md）：
    //   1. 时区一律 Asia/Shanghai（显式 DateTimeZone），不依赖 php.ini 与 DB 会话时区；
    //      生产 MySQL 会话时区为 UTC（NOW() 比北京时间少 8 小时），**禁止**用 DB 的
    //      UTC 时间直接相减，也禁止 WHERE create_time >= NOW() 这类写法。
    //   2. 归班（shift）：create_time < 早班截单(HH:mm) → 当日早班；双班开启且
    //      create_time < 午班截单(HH:mm) → 当日午班；否则 → 次日早班。已归批订单
    //      以批次 session + delivery_date 为准（调用方传入）。
    //   3. 承诺送达时刻统一取 deadlineTime()（logistics.deadline_noon，P0 对外一律
    //      18:00），与 LogisticsBoardService::overdueOrders().deadline 同源。
    //   4. left_seconds = deadline - now（已过期为负）；late_minutes = 超时分钟（正数）。
    //      恰好到点（left_seconds = 0）算准时，late_minutes = 0。
    //   5. 配置读取：slotRules() 一次读完，remainingFrom() 为纯函数（不读 DB、不取时钟），
    //      便于逐行调用时零额外查询，也便于注入 now 做确定性断言。

    /** 业务时区（唯一时区来源） */
    const TZ = 'Asia/Shanghai';

    /** @var \DateTimeZone|null 进程内时区对象缓存（仅时区常量，不含任何配置/业务值） */
    private static $tzObject = null;

    public static function tz(): \DateTimeZone
    {
        if (self::$tzObject === null) {
            self::$tzObject = new \DateTimeZone(self::TZ);
        }
        return self::$tzObject;
    }

    /**
     * 统一时刻解析：'Y-m-d H:i:s' / 'Y-m-d H:i' / 时间戳 / 'now' / DateTimeInterface → Asia/Shanghai
     */
    public static function moment($value = 'now'): \DateTimeImmutable
    {
        $tz = self::tz();
        if ($value instanceof \DateTimeInterface) {
            return new \DateTimeImmutable($value->format('Y-m-d H:i:s'), $tz);
        }
        if (is_int($value) || (is_string($value) && $value !== '' && ctype_digit($value))) {
            return (new \DateTimeImmutable('@' . (int)$value))->setTimezone($tz);
        }
        $s = trim((string)($value ?? ''));
        if ($s === '' || $s === 'now') {
            return new \DateTimeImmutable('now', $tz);
        }
        $s = str_replace('T', ' ', $s);
        try {
            return new \DateTimeImmutable($s, $tz);
        } catch (\Throwable $e) {
            return new \DateTimeImmutable('now', $tz);
        }
    }

    /** 当前时刻（Asia/Shanghai） */
    public static function currentMoment(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', self::tz());
    }

    /** 'HH:mm' 形式兜底校验 */
    private static function hm($value, string $default): string
    {
        $v = trim((string)$value);
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : $default;
    }

    /**
     * 归班规则快照（一次读配置，供 remainingFrom()/deliverySlotFrom() 复用；不缓存跨请求）
     * @return array{cutoff:array{morning:string,noon:string},dual_shift:bool,deadline:string,timezone:string}
     */
    public static function slotRules(?LogisticsConfigService $config = null): array
    {
        $config = $config ?: app()->make(LogisticsConfigService::class);
        $cutMorning = self::hm($config->cutoff('morning'), '08:00');
        $cutNoon = self::hm($config->cutoff('noon'), '13:00');
        if (strcmp($cutNoon, $cutMorning) <= 0) {
            // 配置非法（午班截单不晚于早班）→ 退化为单班，午班不参与归班
            $cutNoon = $cutMorning;
        }
        return [
            'cutoff' => ['morning' => $cutMorning, 'noon' => $cutNoon],
            'dual_shift' => (bool)$config->dualShift(),
            'deadline' => self::hm(self::deadlineTime(), '18:00'),
            'timezone' => self::TZ,
        ];
    }

    /**
     * 下单时间 → 归班（shift）+ 配送日（delivery_date）
     * @return array{shift:string,delivery_date:string}
     */
    public static function deliverySlotFrom(array $rules, string $createTime, ?int $nowTs = null): array
    {
        $ts = $createTime !== '' ? strtotime($createTime) : false;
        $created = ($ts === false || $ts <= 0)
            ? self::moment($nowTs ?? time())
            : self::moment($createTime);
        $day = $created->format('Y-m-d');
        $hm = $created->format('H:i');
        $cutMorning = $rules['cutoff']['morning'] ?? '08:00';
        $cutNoon = $rules['cutoff']['noon'] ?? '13:00';
        if (strcmp($hm, $cutMorning) < 0) {
            return ['shift' => 'morning', 'delivery_date' => $day];
        }
        if (!empty($rules['dual_shift']) && strcmp($hm, $cutNoon) < 0) {
            return ['shift' => 'noon', 'delivery_date' => $day];
        }
        return ['shift' => 'morning', 'delivery_date' => $created->modify('+1 day')->format('Y-m-d')];
    }

    /** 便捷入口：自读规则后归班（单次调用用；批量请先 slotRules() 再 deliverySlotFrom()） */
    public static function deliverySlot(string $createTime, ?int $nowTs = null): array
    {
        return self::deliverySlotFrom(self::slotRules(), $createTime, $nowTs);
    }

    /**
     * 剩余时长（纯函数：不读库、不取系统时钟）
     * @param array  $rules         LogisticsSupport::slotRules() 结果
     * @param string $deliveryDate  配送日 Y-m-d
     * @param string $shift         morning|noon
     * @param int|null $nowTs       注入"当前时间"用于断言/回放；null=真实当前时刻
     * @return array{shift:string,delivery_date:string,cutoff_at:string,deadline_at:string,left_seconds:int,late_minutes:int}
     */
    public static function remainingFrom(array $rules, string $deliveryDate, string $shift = 'morning', ?int $nowTs = null): array
    {
        $shift = $shift === 'noon' ? 'noon' : 'morning';
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $deliveryDate)
            ? $deliveryDate
            : self::moment($nowTs ?? time())->format('Y-m-d');
        $cutoffHm = $rules['cutoff'][$shift] ?? ($shift === 'noon' ? '13:00' : '08:00');
        $deadlineHm = $rules['deadline'] ?? self::hm(self::deadlineTime(), '18:00');
        $cutoffAt = $date . ' ' . $cutoffHm . ':00';
        $deadlineAt = $date . ' ' . $deadlineHm . ':00';
        $now = self::moment($nowTs ?? time());
        $left = self::moment($deadlineAt)->getTimestamp() - $now->getTimestamp();
        return [
            'shift' => $shift,
            'delivery_date' => $date,
            'cutoff_at' => $cutoffAt,
            'deadline_at' => $deadlineAt,
            'left_seconds' => $left,
            'late_minutes' => self::lateMinutesOf($left),
        ];
    }

    /**
     * 剩余时长（对外主入口，任务书要求签名 remaining($date, $session)）
     * @return array{shift:string,delivery_date:string,cutoff_at:string,deadline_at:string,left_seconds:int,late_minutes:int}
     */
    public static function remaining(string $deliveryDate, string $session = 'morning', ?int $nowTs = null): array
    {
        return self::remainingFrom(self::slotRules(), $deliveryDate, $session, $nowTs);
    }

    /** 剩余秒 → 超时分钟（未超时 0；不足 1 分钟按 1 分钟计，与看板 ceil 口径一致） */
    public static function lateMinutesOf(int $leftSeconds): int
    {
        return $leftSeconds >= 0 ? 0 : (int)ceil(-$leftSeconds / 60);
    }

    /** 配送日 + 班次 → 承诺送达时刻 'Y-m-d H:i:s'（与剩余时长同源） */
    public static function deadlineMoment(string $deliveryDate, ?array $rules = null): string
    {
        $rules = $rules ?: self::slotRules();
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $deliveryDate) ? $deliveryDate : self::currentMoment()->format('Y-m-d');
        return $date . ' ' . ($rules['deadline'] ?? '18:00') . ':00';
    }

    // ------------------------------------------------------------------
    // 照片 / 脱敏
    // ------------------------------------------------------------------

    /** 规整照片数组：接受数组或 JSON 字符串；只保留非空字符串 URL；去重；最多 $max 张 */
    public static function photos($raw, int $max = 9): array
    {
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') return [];
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [$raw];
        }
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $one) {
            if (is_array($one)) {
                $one = $one['url'] ?? ($one['src'] ?? '');
            }
            if (!is_scalar($one)) continue;
            $url = trim((string)$one);
            if ($url === '') continue;
            if (!preg_match('#^(https?:)?//#i', $url) && strpos($url, '/uploads/') !== 0 && strpos($url, 'uploads/') !== 0) {
                // 非 URL 的本地相对路径同样接受（P0 只存 URL/路径字符串，不做下载）
                if (strlen($url) < 4) continue;
            }
            $out[] = mb_substr($url, 0, 500);
            if (count($out) >= $max) break;
        }
        return array_values(array_unique($out));
    }

    /** 手机号脱敏：11 位保留前 3 后 4；其它保留首尾 */
    public static function maskPhone(string $phone): string
    {
        $phone = trim($phone);
        if ($phone === '') return '';
        $len = mb_strlen($phone);
        if ($len >= 7) {
            return mb_substr($phone, 0, 3) . '****' . mb_substr($phone, $len - 4);
        }
        if ($len >= 3) {
            return mb_substr($phone, 0, 1) . '***' . mb_substr($phone, -1);
        }
        return '***';
    }

    // ------------------------------------------------------------------
    // 商户接收人 / 名称
    // ------------------------------------------------------------------

    /** 商户负责人 uid（eb_meishida_merchant_staff role=1；无则 0） */
    public static function merchantOwnerUid(int $merId): int
    {
        if ($merId <= 0) return 0;
        try {
            $uid = (int)Db::name('meishida_merchant_staff')
                ->where('mer_id', $merId)->where('role', 1)->where('is_del', 0)
                ->order('id asc')->value('uid');
            if ($uid > 0) return $uid;
            // 兜底：商户绑定的微信用户（若存在 merchant.uid 字段）
            return (int)Db::name('merchant')->where('mer_id', $merId)->value('uid');
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function merchantName(int $merId): string
    {
        if ($merId <= 0) return '';
        try {
            return (string)(Db::name('merchant')->where('mer_id', $merId)->value('mer_name') ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    // ------------------------------------------------------------------
    // 文案
    // ------------------------------------------------------------------

    public static function nodeText(string $node, string $op = 'advance'): string
    {
        if ($node === 'exception') {
            return $op === 'resolve' ? '异常处置' : '异常登记';
        }
        if (isset(self::NODE_TEXT[$node])) {
            return self::NODE_TEXT[$node];
        }
        // V5.13：配送员打卡节点（accept/arrive_pickup/depart/arrive/deliver）
        return self::CHECKIN_NODE_TEXT[$node] ?? $node;
    }

    public static function tempZoneText(string $zone): string
    {
        return self::TEMP_ZONE_TEXT[$zone] ?? ($zone !== '' ? $zone : '冷冻');
    }

    public static function exceptionTypeText(string $type): string
    {
        return self::EXCEPTION_TYPE_TEXT[$type] ?? '其他';
    }

    public static function exceptionStatusText(int $status): string
    {
        return self::EXCEPTION_STATUS_TEXT[$status] ?? '未知';
    }

    public static function responsibleText(string $responsible): string
    {
        return self::RESPONSIBLE_TEXT[$responsible] ?? '待认定';
    }

    public static function logisticsStatusText(string $status): string
    {
        return self::LOGISTICS_STATUS_TEXT[$status] ?? $status;
    }

    /** 订单物流状态 → 节点编码（异常/空返回空串） */
    public static function nodeOfStatus(string $status): string
    {
        $map = [
            'printed'    => 'order_printed',
            'received'   => 'wh_received',
            'sorted'     => 'sorted',
            'handed'     => 'handed_over',
            'delivered'  => 'delivered',
            'signed'     => 'signed',
            'completed'  => 'signed',
        ];
        return $map[$status] ?? '';
    }

    // ------------------------------------------------------------------
    // 统一响应时间 / json 输出辅助
    // ------------------------------------------------------------------

    /** 金额规整为 2 位小数字符串（内部计算用 float round） */
    public static function money($v): float
    {
        return round((float)$v, 2);
    }

    /** 从请求体中取整数（空返回 $default） */
    public static function intParam($value, int $default = 0): int
    {
        if ($value === null || $value === '') return $default;
        if (is_bool($value)) return $value ? 1 : 0;
        return (int)$value;
    }

    /** 从请求体中取浮点（空返回 null） */
    public static function floatOrNull($value): ?float
    {
        if ($value === null || $value === '') return null;
        if (!is_numeric($value)) return null;
        return (float)$value;
    }
}
