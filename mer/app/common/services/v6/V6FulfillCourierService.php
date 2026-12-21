<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 配送员管理（GET fulfill/courier/list · POST fulfill/courier/save）
// +----------------------------------------------------------------------
// | 数据源：eb_msd_logistics_operator（B3 履约操作员表，role=courier 即配送员）
// |   字段：operator_no 工牌号 / uid 绑定微信 / role / name / phone / org 组织 /
// |         station_code 负责站区 / route_line 负责线路 / status 1在岗0停用 / pin_hash
// | 现状：**生产该表 0 行**（配送员尚未录入）→ 列表必须正常返回空态（total=0 + degraded 说明），
// |       不是错误、也不是 0 兜底。
// | 与批次的关联：eb_msd_logistics_batch.courier / courier_phone 是**文本快照**，两表无外键；
// |   今日负载按「姓名快照」匹配统计（同名需人工核对），此限制写进 degraded 与文档。
// | 写接口纪律：幂等（V6WriteSupport）+ 审计（eb_msd_operation_log，metaOverride 域=fulfill）+ 事务。
// |   **不动 v6write 目录**：只引用 V6WriteSupport / V6WriteException。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;

class V6FulfillCourierService
{
    const TABLE = 'msd_logistics_operator';

    const AUDIT_OP_SAVE = 'fulfill.courier.save';

    // ==================================================================
    // GET fulfill/courier/list
    // ==================================================================

    /**
     * @param array $params role/status/station_code/keyword/page/pageSize/date
     * @return array{error:array}|array{data:array,degraded:array,degraded_detail:array}
     */
    public function list(array $params): array
    {
        $degraded = [];
        $detail = [];
        $role = trim((string)($params['role'] ?? 'courier'));
        if ($role === '') {
            $role = 'courier';
        }
        if (!in_array($role, ['courier', 'warehouse', 'platform', 'all'], true)) {
            return ['error' => ['field' => 'role', 'msg' => 'role 只支持 courier/warehouse/platform/all']];
        }
        $statusRaw = $params['status'] ?? '';
        $status = ($statusRaw === '' || $statusRaw === null) ? null : (int)$statusRaw;
        if ($status !== null && !in_array($status, [0, 1], true)) {
            return ['error' => ['field' => 'status', 'msg' => 'status 只支持 0（停用）/1（在岗）']];
        }
        $station = trim((string)($params['station_code'] ?? ''));
        $keyword = trim((string)($params['keyword'] ?? ''));
        $date = trim((string)($params['date'] ?? ''));
        if ($date === '') {
            $date = V6Support::today();
        }
        if (!V6FulfillHelper::isDate($date)) {
            return ['error' => ['field' => 'date', 'msg' => 'date 格式应为 YYYY-MM-DD']];
        }
        [$page, $pageSize] = V6Support::pageParams(app('request'));

        $build = function () use ($role, $status, $station, $keyword) {
            $q = Db::name(self::TABLE);
            if ($role !== 'all') {
                $q->where('role', $role);
            }
            if ($status !== null) {
                $q->where('status', $status);
            }
            if ($station !== '') {
                $q->where('station_code', $station);
            }
            if ($keyword !== '') {
                $like = '%' . addcslashes($keyword, '%_\\') . '%';
                $q->where(function ($sub) use ($like) {
                    $sub->whereLike('name', $like)
                        ->whereOr('operator_no', 'like', $like)
                        ->whereOr('phone', 'like', $like)
                        ->whereOr('org', 'like', $like);
                });
            }
            return $q;
        };

        try {
            $total = (int)$build()->count();
            $rows = $build()->order('status desc,operator_id asc')->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.courier.unavailable', '配送员表读取失败：' . mb_substr($e->getMessage(), 0, 160));
            return [
                'data' => V6Support::pageEnvelope([], 0, $page, $pageSize, [
                    'date' => $date,
                    'role' => $role,
                    'summary' => ['total' => null, 'enabled' => null, 'disabled' => null],
                ]),
                'degraded' => V6FulfillHelper::degradedList($degraded),
                'degraded_detail' => $detail,
            ];
        }

        // 今日批次负载（按 courier 姓名快照聚合；一条 SQL）
        $loadMap = [];
        if ($rows) {
            $names = [];
            foreach ($rows as $r) {
                $n = trim((string)($r['name'] ?? ''));
                if ($n !== '') {
                    $names[$n] = true;
                }
            }
            if ($names) {
                try {
                    $inNames = "'" . implode("','", array_map(static function ($v) {
                        return str_replace("'", '', (string)$v);
                    }, array_keys($names))) . "'";
                    $loadRows = Db::query(
                        "SELECT b.courier,
                                COUNT(DISTINCT b.batch_no) AS batch_count,
                                IFNULL(SUM(b.order_count),0) AS order_count,
                                IFNULL(SUM(CASE WHEN b.status IN ('delivering','handed') THEN b.order_count ELSE 0 END),0) AS in_flow_count,
                                IFNULL(SUM(CASE WHEN b.status IN ('done','delivered') THEN b.order_count ELSE 0 END),0) AS done_count,
                                MAX(b.depart_at) AS last_depart_at
                         FROM `eb_msd_logistics_batch` b
                         WHERE b.delivery_date = :d AND b.courier IN ({$inNames})
                         GROUP BY b.courier",
                        ['d' => $date]
                    );
                    foreach ($loadRows as $lr) {
                        $loadMap[(string)$lr['courier']] = $lr;
                    }
                } catch (\Throwable $e) {
                    V6FulfillHelper::degrade($degraded, $detail, 'fulfill.courier.load_unavailable', '今日批次负载统计失败：' . mb_substr($e->getMessage(), 0, 120));
                }
            }
        }
        $summary = ['total' => $total, 'enabled' => 0, 'disabled' => 0];
        $list = [];
        foreach ($rows as $r) {
            $name = (string)($r['name'] ?? '');
            $load = $loadMap[$name] ?? null;
            $st = (int)($r['status'] ?? 0);
            if ($st === 1) {
                $summary['enabled']++;
            } else {
                $summary['disabled']++;
            }
            $list[] = [
                'courier_id' => (int)$r['operator_id'],
                'operator_no' => (string)($r['operator_no'] ?? ''),
                'uid' => (int)($r['uid'] ?? 0),
                'name' => $name,
                'phone_masked' => V6FulfillHelper::maskPhone($r['phone'] ?? null),
                'role' => (string)($r['role'] ?? ''),
                'role_text' => V6FulfillHelper::OPERATOR_ROLE_TEXT[(string)($r['role'] ?? '')] ?? '其他',
                'org' => V6FulfillHelper::str($r['org'] ?? null),
                'station_code' => V6FulfillHelper::str($r['station_code'] ?? null),
                'route_line' => V6FulfillHelper::str($r['route_line'] ?? null),
                'status' => $st,
                'status_text' => V6FulfillHelper::courierStatusText($st),
                'login_ready' => trim((string)($r['pin_hash'] ?? '')) !== '',
                'last_login_at' => V6FulfillHelper::str($r['last_login_at'] ?? null),
                'create_time' => V6FulfillHelper::str($r['create_time'] ?? null),
                'today' => [
                    'date' => $date,
                    'batch_count' => $load ? (int)$load['batch_count'] : 0,
                    'order_count' => $load ? (int)$load['order_count'] : 0,
                    'in_flow_count' => $load ? (int)$load['in_flow_count'] : 0,
                    'done_count' => $load ? (int)$load['done_count'] : 0,
                    'last_depart_at' => $load ? V6FulfillHelper::str($load['last_depart_at'] ?? null) : null,
                    'match_by' => 'batch.courier 姓名快照',
                ],
            ];
        }
        if ($total === 0) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.courier.empty', 'eb_msd_logistics_operator 无记录（生产当前 0 行）：配送员列表为空，需先新增配送员（POST fulfill/courier/save）');
        } else {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.courier.no_fk', '配送员与批次无外键（batch.courier 为姓名文本快照）：today 负载按姓名匹配，同名配送员会合并统计');
        }
        return [
            'data' => V6Support::pageEnvelope($list, $total, $page, $pageSize, [
                'date' => $date,
                'role' => $role,
                'summary' => $summary,
                'server_time' => V6Support::nowString(),
                'timezone' => V6FulfillHelper::TZ,
                'caliber' => [
                    'source' => 'eb_msd_logistics_operator（role=courier/warehouse/platform）',
                    'load_rule' => '今日负载 = eb_msd_logistics_batch WHERE delivery_date=今日 AND courier=姓名 聚合（批次文本快照，无外键）',
                    'pii' => '手机号脱敏（前 3 后 4）',
                    'missing' => 'null + degraded[]，禁止 0 兜底',
                ],
            ]),
            'degraded' => V6FulfillHelper::degradedList($degraded),
            'degraded_detail' => $detail,
        ];
    }

    // ==================================================================
    // POST fulfill/courier/save（新增/编辑配送员）
    // ==================================================================

    /**
     * @param array $params courier_id/name/phone/status/station_code/route_line/org/operator_no/pin/uid
     * @param array $admin  平台管理员行（eb_system_admin）
     * @param int   $adminId
     * @return array{data:array,degraded:array,extra:array}
     * @throws V6WriteException
     */
    public function save(array $params, array $admin, int $adminId): array
    {
        $courierId = (int)($params['courier_id'] ?? ($params['operator_id'] ?? 0));
        $name = trim((string)($params['name'] ?? ''));
        $phone = trim((string)($params['phone'] ?? ''));
        $status = $params['status'] ?? '1';
        $status = (int)$status;
        $stationCode = trim((string)($params['station_code'] ?? ''));
        $routeLine = trim((string)($params['route_line'] ?? ''));
        $org = trim((string)($params['org'] ?? ''));
        $operatorNo = trim((string)($params['operator_no'] ?? ''));
        $pin = trim((string)($params['pin'] ?? ''));
        $uid = (int)($params['uid'] ?? 0);

        if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 50) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'name 必填，2–50 个字', ['field' => 'name']);
        }
        if ($phone !== '' && !preg_match('/^\d{6,20}$/', $phone)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'phone 只能是 6–20 位数字', ['field' => 'phone']);
        }
        if (!in_array($status, [0, 1], true)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'status 只支持 0（停用）/1（在岗）', ['field' => 'status']);
        }
        if ($pin !== '' && !preg_match('/^\d{4,8}$/', $pin)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'pin 只能是 4–8 位数字（配送端登录 PIN）', ['field' => 'pin']);
        }
        if ($operatorNo !== '' && !preg_match('/^[A-Za-z0-9_\-]{2,32}$/', $operatorNo)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'operator_no 只支持 2–32 位字母/数字/下划线/中划线', ['field' => 'operator_no']);
        }

        $now = V6WriteSupport::now();
        $before = null;
        if ($courierId > 0) {
            $before = Db::name(self::TABLE)->where('operator_id', $courierId)->find();
            if (!$before) {
                throw new V6WriteException(404, 'COURIER_NOT_FOUND', '配送员不存在：' . $courierId, ['courier_id' => $courierId]);
            }
            if ((string)($before['role'] ?? '') !== 'courier') {
                throw new V6WriteException(409, 'ROLE_NOT_COURIER', '该操作员不是配送员（role=' . (string)($before['role'] ?? '') . '），请在仓储/平台账号页维护', [
                    'courier_id' => $courierId,
                    'role' => (string)($before['role'] ?? ''),
                ]);
            }
        }
        if ($operatorNo === '') {
            // 新工号：CO + yyyyMMdd + 3 位日序（仅配送员；冲突自动顺延）
            $prefix = 'CO' . date('Ymd');
            $seq = 0;
            try {
                $last = Db::name(self::TABLE)->whereLike('operator_no', $prefix . '%')->order('operator_no', 'desc')->value('operator_no');
                if ($last) {
                    $seq = (int)substr((string)$last, strlen($prefix));
                }
            } catch (\Throwable $e) {
                $seq = 0;
            }
            $operatorNo = $prefix . str_pad((string)($seq + 1), 3, '0', STR_PAD_LEFT);
        }
        // 工号唯一（新增/改号都要校验；排除自身）
        $dupQ = Db::name(self::TABLE)->where('operator_no', $operatorNo);
        if ($courierId > 0) {
            $dupQ->where('operator_id', '<>', $courierId);
        }
        if ((int)$dupQ->count() > 0) {
            throw new V6WriteException(409, 'OPERATOR_NO_EXISTS', '工号已存在：' . $operatorNo, ['field' => 'operator_no', 'operator_no' => $operatorNo]);
        }

        $row = [
            'operator_no' => mb_substr($operatorNo, 0, 32),
            'role' => 'courier',
            'name' => mb_substr($name, 0, 50),
            'phone' => mb_substr($phone, 0, 20),
            'org' => mb_substr($org, 0, 64),
            'station_code' => mb_substr($stationCode, 0, 16),
            'route_line' => mb_substr($routeLine, 0, 50),
            'status' => $status,
            'update_time' => $now,
        ];
        if ($uid > 0) {
            $row['uid'] = $uid;
        }
        if ($pin !== '') {
            $row['pin_hash'] = password_hash($pin, PASSWORD_DEFAULT);
        }

        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $id = 0;
        $created = false;
        $beforeSummary = $before ? $this->summary($before) : null;
        $tx = Db::transaction(function () use ($courierId, $row, $now, $reqMeta, $operator, $beforeSummary, &$id, &$created) {
            if ($courierId > 0) {
                $id = $courierId;
                Db::name(self::TABLE)->where('operator_id', $courierId)->update($row);
                $created = false;
            } else {
                $row['create_time'] = $now;
                $id = (int)Db::name(self::TABLE)->insertGetId($row);
                $created = true;
            }
            $fresh = Db::name(self::TABLE)->where('operator_id', $id)->find() ?: [];
            V6WriteSupport::audit(
                self::AUDIT_OP_SAVE,
                [
                    'target' => ['type' => 'logistics_operator', 'id' => $id, 'sn' => (string)($fresh['operator_no'] ?? '')],
                    'before' => $beforeSummary,
                    'after' => $this->summary($fresh),
                    'merchant_id' => 0,
                    'remark' => ($created ? '新增' : '编辑') . '配送员 ' . (string)($fresh['name'] ?? $name) . '（' . (string)($fresh['operator_no'] ?? '') . '）',
                ],
                array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                ['domain' => 'fulfill', 'module' => 'fulfill', 'action' => 'courier.save'],
                true
            );
            return $fresh;
        });

        return [
            'data' => [
                'courier' => $this->summary($tx),
                'created' => $created,
                'login_ready' => trim((string)($tx['pin_hash'] ?? '')) !== '',
                'pii' => '返回手机号已脱敏；原始手机号只在数据库',
            ],
            'degraded' => [],
            'extra' => ['operator' => ['admin_id' => $adminId, 'account' => (string)($operator['account'] ?? '')]],
        ];
    }

    /** 对外安全摘要（不含 pin_hash / 明文手机号） */
    private function summary(array $row): array
    {
        $st = (int)($row['status'] ?? 0);
        return [
            'courier_id' => (int)($row['operator_id'] ?? 0),
            'operator_no' => (string)($row['operator_no'] ?? ''),
            'uid' => (int)($row['uid'] ?? 0),
            'name' => (string)($row['name'] ?? ''),
            'phone_masked' => V6FulfillHelper::maskPhone($row['phone'] ?? null),
            'role' => (string)($row['role'] ?? ''),
            'role_text' => V6FulfillHelper::OPERATOR_ROLE_TEXT[(string)($row['role'] ?? '')] ?? '其他',
            'org' => V6FulfillHelper::str($row['org'] ?? null),
            'station_code' => V6FulfillHelper::str($row['station_code'] ?? null),
            'route_line' => V6FulfillHelper::str($row['route_line'] ?? null),
            'status' => $st,
            'status_text' => V6FulfillHelper::courierStatusText($st),
            'login_ready' => trim((string)($row['pin_hash'] ?? '')) !== '',
            'create_time' => V6FulfillHelper::str($row['create_time'] ?? null),
            'update_time' => V6FulfillHelper::str($row['update_time'] ?? null),
        ];
    }
}
