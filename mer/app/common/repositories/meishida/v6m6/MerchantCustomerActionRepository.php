<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端客户催款 / 对账确认（真实落库 + 幂等）
// +----------------------------------------------------------------------
// | 数据源（应收/逾期口径复用 MerchantCustomerListRepository，与 /m6/api/customer/list 同源）：
// |   催款记录   eb_meishida_customer_urge      唯一键 (mer_id, uid, urge_date) 幂等
// |   对账确认   eb_meishida_customer_reconcile 唯一键 (mer_id, uid, period) 幂等
// | 附带真实通知：催款写 eb_meishida_notice（买家站内消息）与 eb_meishida_customer_note（商户跟进记录）。
// | 隔离：mer_id 只来自会话 token，所有读写都强制 where mer_id。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida\v6m6;

use app\common\services\meishida\v6m6\V6M6Caliber;
use think\facade\Db;

class MerchantCustomerActionRepository
{
    public const T_URGE = 'meishida_customer_urge';
    public const T_RECONCILE = 'meishida_customer_reconcile';
    public const T_NOTICE = 'meishida_notice';
    public const T_NOTE = 'meishida_customer_note';

    /** @var MerchantCustomerListRepository */
    private $listRepo;

    public function __construct(MerchantCustomerListRepository $listRepo)
    {
        $this->listRepo = $listRepo;
    }

    /**
     * 催款：对逾期客户生成催款记录 + 买家站内通知 + 商户跟进记录；按 (mer_id, uid, 当天) 幂等
     * @return array{ok:bool,http:int,code?:string,msg?:string,data?:array}
     */
    public function urge(int $merId, array $params, int $adminId): array
    {
        if ($merId <= 0) {
            return ['ok' => false, 'http' => 401, 'code' => 'UNAUTHORIZED', 'msg' => '未登录或登录已过期'];
        }
        $uid = (int)($params['uid'] ?? ($params['customer_id'] ?? 0));
        $requestId = mb_substr(trim((string)($params['request_id'] ?? '')), 0, 64);
        $urgeDate = date('Y-m-d');

        if ($uid > 0) {
            $row = $this->findCustomer($merId, $uid);
            if (!$row) {
                return ['ok' => false, 'http' => 404, 'code' => 'CUSTOMER_NOT_FOUND', 'msg' => '客户不存在或与本店无往来'];
            }
            if ((int)($row['overdue_amount_cents'] ?? 0) <= 0) {
                return [
                    'ok' => false, 'http' => 400, 'code' => 'NOT_OVERDUE',
                    'msg' => '该客户当前没有逾期应收，无需催款',
                    'data' => [
                        'uid' => $uid,
                        'receivable_cents' => $row['receivable_cents'] ?? null,
                        'receivable' => $row['receivable'] ?? null,
                        'overdue_amount_cents' => $row['overdue_amount_cents'] ?? null,
                        'overdue_amount' => $row['overdue_amount'] ?? null,
                        'overdue_days' => $row['overdue_days'] ?? null,
                    ],
                ];
            }
            $targets = [$row];
        } else {
            $targets = $this->allCustomers($merId, 'overdue');
        }

        $records = [];
        $created = 0;
        $already = 0;
        $degraded = [];
        foreach ($targets as $t) {
            $cuid = (int)$t['customer_id'];
            $overdueCents = (int)($t['overdue_amount_cents'] ?? 0);
            if ($overdueCents <= 0) {
                continue;
            }
            $existing = $this->findUrge($merId, $cuid, $urgeDate);
            if ($existing) {
                $already++;
                $records[] = $this->presentUrge($existing, true);
                continue;
            }
            $now = date('Y-m-d H:i:s');
            $insert = [
                'mer_id' => $merId,
                'uid' => $cuid,
                'urge_date' => $urgeDate,
                'overdue_amount_cents' => $overdueCents,
                'overdue_days' => (int)($t['overdue_days'] ?? 0),
                'receivable_cents' => (int)($t['receivable_cents'] ?? 0),
                'channel' => 'notice',
                'notice_id' => 0,
                'note_id' => 0,
                'request_id' => $requestId,
                'operator_admin_id' => $adminId,
                'created_at' => $now,
            ];
            try {
                $id = (int)Db::name(self::T_URGE)->insertGetId($insert);
            } catch (\Throwable $e) {
                // 并发/重复请求：唯一键冲突时回读已有行（幂等）
                $existing = $this->findUrge($merId, $cuid, $urgeDate);
                if ($existing) {
                    $already++;
                    $records[] = $this->presentUrge($existing, true);
                    continue;
                }
                return ['ok' => false, 'http' => 503, 'code' => 'URGE_STORE_UNAVAILABLE', 'msg' => '催款记录保存失败：数据表未部署或不可写'];
            }
            $created++;

            $noticeId = 0;
            $noteId = 0;
            $overdueYuan = V6M6Caliber::centsToAmount($overdueCents);
            $days = (int)($t['overdue_days'] ?? 0);
            try {
                $noticeId = (int)Db::name(self::T_NOTICE)->insertGetId([
                    'uid' => $cuid,
                    'mer_id' => $merId,
                    'type' => 'system',
                    'title' => '催款提醒',
                    'content' => '您在本店有逾期应付款 ¥' . $overdueYuan . ($days > 0 ? '（已逾期 ' . $days . ' 天）' : '') . '，请及时处理。',
                    'link' => '',
                    'is_read' => 0,
                    'create_time' => $now,
                ]);
            } catch (\Throwable $e) {
                $degraded[] = 'customer.urge.notice_failed';
            }
            try {
                $noteId = (int)Db::name(self::T_NOTE)->insertGetId([
                    'mer_id' => $merId,
                    'uid' => $cuid,
                    'content' => mb_substr('已发送催款提醒：逾期应收 ¥' . $overdueYuan . ($days > 0 ? '，逾期 ' . $days . ' 天' : ''), 0, 500),
                    'operator_uid' => $adminId,
                    'create_time' => time(),
                ]);
            } catch (\Throwable $e) {
                $degraded[] = 'customer.urge.note_failed';
            }
            if ($noticeId > 0 || $noteId > 0) {
                try {
                    Db::name(self::T_URGE)->where('urge_id', $id)->update([
                        'notice_id' => $noticeId,
                        'note_id' => $noteId,
                    ]);
                } catch (\Throwable $e) {
                }
            }
            $row = $this->findUrge($merId, $cuid, $urgeDate);
            $records[] = $row ? $this->presentUrge($row, false) : [
                'urge_id' => $id,
                'mer_id' => $merId,
                'uid' => $cuid,
                'urge_date' => $urgeDate,
                'overdue_amount_cents' => $overdueCents,
                'overdue_amount' => $overdueYuan,
                'overdue_days' => $days,
                'already' => false,
                'notice_id' => $noticeId,
                'note_id' => $noteId,
                'created_at' => $now,
            ];
        }

        return [
            'ok' => true,
            'http' => 200,
            'data' => [
                'mer_id' => $merId,
                'urge_date' => $urgeDate,
                'channel' => 'notice',
                'requested_uid' => $uid > 0 ? $uid : null,
                'summary' => [
                    'target' => count($targets),
                    'created' => $created,
                    'already' => $already,
                ],
                'records' => $records,
                'note' => count($targets) === 0 ? '当前没有逾期客户，未生成催款记录' : '催款记录已保存；同一客户同一天重复调用幂等返回已有记录',
                'degraded' => array_values(array_unique($degraded)),
            ],
        ];
    }

    /**
     * 对账确认：记录本店客户账期确认日志；按 (mer_id, uid, period) 幂等
     * @return array{ok:bool,http:int,code?:string,msg?:string,data?:array}
     */
    public function reconcile(int $merId, array $params, int $adminId): array
    {
        if ($merId <= 0) {
            return ['ok' => false, 'http' => 401, 'code' => 'UNAUTHORIZED', 'msg' => '未登录或登录已过期'];
        }
        $uid = (int)($params['uid'] ?? ($params['customer_id'] ?? 0));
        $period = trim((string)($params['period'] ?? ''));
        if ($period === '') {
            $period = date('Y-m');
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            return ['ok' => false, 'http' => 400, 'code' => 'PARAM_INVALID', 'msg' => 'period 仅支持 YYYY-MM', 'data' => ['field' => 'period']];
        }
        $remark = mb_substr(trim((string)($params['remark'] ?? '')), 0, 255);
        $requestId = mb_substr(trim((string)($params['request_id'] ?? '')), 0, 64);

        if ($uid > 0) {
            $row = $this->findCustomer($merId, $uid);
            if (!$row) {
                return ['ok' => false, 'http' => 404, 'code' => 'CUSTOMER_NOT_FOUND', 'msg' => '客户不存在或与本店无往来'];
            }
            $targets = [$row];
        } else {
            $targets = $this->allCustomers($merId, '');
        }

        $records = [];
        $created = 0;
        $already = 0;
        foreach ($targets as $t) {
            $cuid = (int)$t['customer_id'];
            $existing = $this->findReconcile($merId, $cuid, $period);
            if ($existing) {
                $already++;
                $records[] = $this->presentReconcile($existing, true);
                continue;
            }
            $snapshot = [
                'name' => $t['name'] ?? null,
                'contact' => $t['contact'] ?? null,
                'phone_tail' => $t['phone_tail'] ?? null,
                'order_count' => (int)($t['order_count'] ?? 0),
                'total_payable_cents' => $t['total_payable_cents'] ?? null,
                'shipped_cents' => $t['shipped_cents'] ?? null,
                'receivable_cents' => $t['receivable_cents'] ?? null,
                'received_cents' => $t['received_cents'] ?? null,
                'overdue_amount_cents' => $t['overdue_amount_cents'] ?? null,
                'overdue_days' => $t['overdue_days'] ?? null,
            ];
            $now = date('Y-m-d H:i:s');
            $insert = [
                'mer_id' => $merId,
                'uid' => $cuid,
                'period' => $period,
                'order_count' => (int)($t['order_count'] ?? 0),
                'total_payable_cents' => (int)($t['total_payable_cents'] ?? 0),
                'receivable_cents' => (int)($t['receivable_cents'] ?? 0),
                'received_cents' => (int)($t['received_cents'] ?? 0),
                'overdue_cents' => (int)($t['overdue_amount_cents'] ?? 0),
                'overdue_days' => (int)($t['overdue_days'] ?? 0),
                'snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'remark' => $remark,
                'request_id' => $requestId,
                'operator_admin_id' => $adminId,
                'created_at' => $now,
            ];
            try {
                $id = (int)Db::name(self::T_RECONCILE)->insertGetId($insert);
            } catch (\Throwable $e) {
                $existing = $this->findReconcile($merId, $cuid, $period);
                if ($existing) {
                    $already++;
                    $records[] = $this->presentReconcile($existing, true);
                    continue;
                }
                return ['ok' => false, 'http' => 503, 'code' => 'RECONCILE_STORE_UNAVAILABLE', 'msg' => '对账确认记录保存失败：数据表未部署或不可写'];
            }
            $created++;
            // 同步写一条商户客户跟进记录（对账确认日志，方便 CRM 侧查看）
            try {
                Db::name(self::T_NOTE)->insert([
                    'mer_id' => $merId,
                    'uid' => $cuid,
                    'content' => mb_substr('对账确认（' . $period . '）：应收 ¥' . (string)($t['receivable'] ?? '0.00') . '，已收 ¥' . (string)($t['received'] ?? '0.00') . ($remark !== '' ? '；备注：' . $remark : ''), 0, 500),
                    'operator_uid' => $adminId,
                    'create_time' => time(),
                ]);
            } catch (\Throwable $e) {
            }
            $row = $this->findReconcile($merId, $cuid, $period);
            $records[] = $row ? $this->presentReconcile($row, false) : [
                'reconcile_id' => $id,
                'mer_id' => $merId,
                'uid' => $cuid,
                'period' => $period,
                'already' => false,
                'confirmed_at' => $now,
            ];
        }

        return [
            'ok' => true,
            'http' => 200,
            'data' => [
                'mer_id' => $merId,
                'period' => $period,
                'requested_uid' => $uid > 0 ? $uid : null,
                'summary' => [
                    'target' => count($targets),
                    'created' => $created,
                    'already' => $already,
                ],
                'records' => $records,
                'note' => count($targets) === 0 ? '当前没有可对账的客户' : '对账确认已记录；同一客户同一账期重复调用幂等返回已有记录',
                'degraded' => [],
            ],
        ];
    }

    // ==================================================================
    // 查询辅助
    // ==================================================================

    /** 取全部客户或逾期客户（复用客户列表口径，分页上限 2000） */
    private function allCustomers(int $merId, string $tab): array
    {
        $out = [];
        for ($page = 1; $page <= 20; $page++) {
            $params = ['page' => $page, 'pageSize' => 100];
            if ($tab !== '') {
                $params['tab'] = $tab;
            }
            $res = $this->listRepo->paginate($merId, $params);
            $list = is_array($res['list'] ?? null) ? $res['list'] : [];
            if (!$list) {
                break;
            }
            $out = array_merge($out, $list);
            if (count($list) < 100) {
                break;
            }
        }
        return $out;
    }

    /** 按 uid 定位本店客户（关键词匹配后再按 customer_id 精确过滤） */
    private function findCustomer(int $merId, int $uid): ?array
    {
        if ($uid <= 0) {
            return null;
        }
        for ($page = 1; $page <= 20; $page++) {
            $res = $this->listRepo->paginate($merId, [
                'keyword' => (string)$uid,
                'page' => $page,
                'pageSize' => 100,
            ]);
            $list = is_array($res['list'] ?? null) ? $res['list'] : [];
            foreach ($list as $row) {
                if ((int)($row['customer_id'] ?? 0) === $uid) {
                    return $row;
                }
            }
            if (count($list) < 100) {
                break;
            }
        }
        return null;
    }

    private function findUrge(int $merId, int $uid, string $date): ?array
    {
        try {
            $row = Db::name(self::T_URGE)->where('mer_id', $merId)->where('uid', $uid)
                ->where('urge_date', $date)->find();
            return is_array($row) && $row ? $row : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function findReconcile(int $merId, int $uid, string $period): ?array
    {
        try {
            $row = Db::name(self::T_RECONCILE)->where('mer_id', $merId)->where('uid', $uid)
                ->where('period', $period)->find();
            return is_array($row) && $row ? $row : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function presentUrge(array $r, bool $already): array
    {
        return [
            'urge_id' => (int)($r['urge_id'] ?? 0),
            'mer_id' => (int)($r['mer_id'] ?? 0),
            'uid' => (int)($r['uid'] ?? 0),
            'urge_date' => (string)($r['urge_date'] ?? ''),
            'overdue_amount_cents' => (int)($r['overdue_amount_cents'] ?? 0),
            'overdue_amount' => V6M6Caliber::centsToAmount((int)($r['overdue_amount_cents'] ?? 0)),
            'overdue_days' => (int)($r['overdue_days'] ?? 0),
            'receivable_cents' => (int)($r['receivable_cents'] ?? 0),
            'receivable' => V6M6Caliber::centsToAmount((int)($r['receivable_cents'] ?? 0)),
            'channel' => (string)($r['channel'] ?? 'notice'),
            'notice_id' => (int)($r['notice_id'] ?? 0),
            'note_id' => (int)($r['note_id'] ?? 0),
            'request_id' => (string)($r['request_id'] ?? ''),
            'operator_admin_id' => (int)($r['operator_admin_id'] ?? 0),
            'created_at' => $r['created_at'] ?? null,
            'already' => $already,
        ];
    }

    private function presentReconcile(array $r, bool $already): array
    {
        $snapshot = null;
        if (!empty($r['snapshot_json'])) {
            $d = json_decode((string)$r['snapshot_json'], true);
            $snapshot = is_array($d) ? $d : null;
        }
        return [
            'reconcile_id' => (int)($r['reconcile_id'] ?? 0),
            'mer_id' => (int)($r['mer_id'] ?? 0),
            'uid' => (int)($r['uid'] ?? 0),
            'period' => (string)($r['period'] ?? ''),
            'order_count' => (int)($r['order_count'] ?? 0),
            'total_payable_cents' => (int)($r['total_payable_cents'] ?? 0),
            'total_payable' => V6M6Caliber::centsToAmount((int)($r['total_payable_cents'] ?? 0)),
            'receivable_cents' => (int)($r['receivable_cents'] ?? 0),
            'receivable' => V6M6Caliber::centsToAmount((int)($r['receivable_cents'] ?? 0)),
            'received_cents' => (int)($r['received_cents'] ?? 0),
            'received' => V6M6Caliber::centsToAmount((int)($r['received_cents'] ?? 0)),
            'overdue_cents' => (int)($r['overdue_cents'] ?? 0),
            'overdue' => V6M6Caliber::centsToAmount((int)($r['overdue_cents'] ?? 0)),
            'overdue_days' => (int)($r['overdue_days'] ?? 0),
            'snapshot' => $snapshot,
            'remark' => (string)($r['remark'] ?? ''),
            'request_id' => (string)($r['request_id'] ?? ''),
            'operator_admin_id' => (int)($r['operator_admin_id'] ?? 0),
            'confirmed_at' => $r['created_at'] ?? null,
            'already' => $already,
        ];
    }
}
