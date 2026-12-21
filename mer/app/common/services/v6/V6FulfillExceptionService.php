<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 异常处理（POST /v6/api/fulfill/exception/handle）
// +----------------------------------------------------------------------
// | 老板任务书第 10 项：超时/温度/少件/拒收/掉线 → 指派 / 处理 / 关闭，留痕。
// | 复用已上线异常内核（**不重写判责/赔付规则**）：
// |   app\common\repositories\meishida\LogisticsExceptionRepository::resolve()
// |     —— 处置方式白名单、赔付不得超订单实付、结案解冻(unfreeze_at)、状态机 0/1/2 → 2/3。
// |   app\common\services\meishida\logistics\LogisticsStateService::onExceptionResolved()
// |     —— 写 node=exception/op=resolve 节点留痕（订单级；批次级不写）。
// | 本层新增（V6 专属）：
// |   - 权限码 fulfill.exception.handle（路由层 fail-closed）；
// |   - 幂等（V6WriteSupport::run，键来自 X-Idempotency-Key/idempotency_key/request_id）；
// |   - 统一审计 eb_msd_operation_log（域=fulfill，动作=exception.assign/handle/close）；
// |   - 事务：异常更新 + 节点留痕 + 审计同事务，审计写失败即回滚。
// | 三种 action：
// |   assign 指派：status 0→1（处理中），handler_uid=被指派人 uid（配送员 operator.uid 为 0 时
// |           handler_uid 落 0 并显式降级声明——表无 assignee 列，这是真实数据缺口）；
// |   handle 处理：resolution(req) + responsible + remark + compensation/claim，status → 2（已解决）；
// |   close  关闭：同 handle 且 close=1，status → 3（已关闭）+ 解冻。
// | 缺 exception_no 时可用 order_sn + type 定位最近一条未结案异常。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\LogisticsExceptionRepository;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\logistics\LogisticsStateService;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;

class V6FulfillExceptionService
{
    const ACTIONS = ['assign', 'handle', 'close'];

    const OP_PREFIX = 'fulfill.exception.';

    /**
     * @param array $params action/exception_no/exception_id/order_sn/type/resolution/responsible/remark/
     *                      compensation_amount/claim_amount/assignee_operator_no/assignee_courier_id/assignee_uid
     * @param array $admin  平台管理员行
     * @param int   $adminId
     * @return array{data:array,degraded:array,extra:array}
     * @throws V6WriteException
     */
    public function handle(array $params, array $admin, int $adminId): array
    {
        $action = strtolower(trim((string)($params['action'] ?? '')));
        if ($action === '') {
            throw new V6WriteException(400, 'PARAM_INVALID', 'action 必填：assign（指派）/ handle（处理）/ close（关闭）', ['field' => 'action']);
        }
        if (!in_array($action, self::ACTIONS, true)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'action 只支持 assign/handle/close', ['field' => 'action', 'action' => $action]);
        }

        /** @var LogisticsExceptionRepository $repo */
        $repo = app()->make(LogisticsExceptionRepository::class);
        $exceptionNo = trim((string)($params['exception_no'] ?? ''));
        $exceptionId = (int)($params['exception_id'] ?? 0);
        if ($exceptionNo === '' && $exceptionId > 0) {
            $exceptionNo = (string)(Db::name('msd_logistics_exception')->where('exception_id', $exceptionId)->value('exception_no') ?? '');
        }
        if ($exceptionNo === '') {
            $orderSn = trim((string)($params['order_sn'] ?? ''));
            $type = trim((string)($params['type'] ?? ''));
            if ($orderSn === '' || $type === '') {
                throw new V6WriteException(400, 'PARAM_INVALID', '必须提供 exception_no（异常单号）；或用 order_sn + type 定位未结案异常', [
                    'field' => 'exception_no',
                ]);
            }
            $row = Db::name('msd_logistics_exception')->where('order_sn', $orderSn)->where('type', $type)
                ->whereIn('status', [0, 1, 2])->order('exception_id', 'desc')->find();
            if (!$row) {
                throw new V6WriteException(404, 'EXCEPTION_NOT_FOUND', '该订单无未结案异常：' . $orderSn . ' / ' . $type, ['order_sn' => $orderSn, 'type' => $type]);
            }
            $exceptionNo = (string)$row['exception_no'];
        }
        $row = $repo->findByNo($exceptionNo);
        if (!$row) {
            throw new V6WriteException(404, 'EXCEPTION_NOT_FOUND', '异常单不存在：' . $exceptionNo, ['exception_no' => $exceptionNo]);
        }
        $status = (int)($row['status'] ?? 0);
        if (in_array($status, [3, 4], true)) {
            throw new V6WriteException(409, 'EXCEPTION_FINALIZED', '异常单已' . ($status === 3 ? '关闭' : '作废') . '，不可重复处置', [
                'exception_no' => $exceptionNo,
                'status' => $status,
                'status_text' => \app\common\services\meishida\logistics\LogisticsSupport::exceptionStatusText($status),
            ]);
        }

        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $before = $this->summary($row);
        $remark = trim((string)($params['remark'] ?? ''));
        $degraded = [];

        try {
            $tx = Db::transaction(function () use ($action, $repo, $exceptionNo, $row, $status, $params, $remark, $reqMeta, $operator, $adminId, $before, &$degraded) {
                if ($action === 'assign') {
                    $assignee = $this->resolveAssignee($params, $exceptionNo);
                    $now = V6WriteSupport::now();
                    $update = ['update_time' => $now];
                    if ($status === 0) {
                        $update['status'] = 1; // 待处理 → 处理中
                    }
                    $handlerUid = (int)$assignee['uid'];
                    if ($handlerUid > 0) {
                        $update['handler_uid'] = $handlerUid;
                    } else {
                        $degraded[] = 'fulfill.exception.assignee_uid_missing';
                    }
                    // 指派备注追加到处置备注（表无独立 assignee 列，留痕靠 remark + 审计）
                    $note = '【指派】' . $assignee['name'] . '（' . $assignee['operator_no'] . '）' . ($remark !== '' ? '：' . $remark : '');
                    $update['resolution_remark'] = $this->appendRemark((string)($row['resolution_remark'] ?? ''), $note);
                    Db::name('msd_logistics_exception')->where('exception_no', $exceptionNo)->update($update);
                    $after = Db::name('msd_logistics_exception')->where('exception_no', $exceptionNo)->find() ?: [];
                    V6WriteSupport::audit(
                        self::OP_PREFIX . 'assign',
                        [
                            'target' => ['type' => 'logistics_exception', 'id' => (int)($row['exception_id'] ?? 0), 'sn' => $exceptionNo],
                            'before' => $before,
                            'after' => $this->summary($after),
                            'merchant_id' => 0,
                            'remark' => '异常指派 ' . $exceptionNo . ' → ' . $assignee['name'] . '（' . $assignee['operator_no'] . '）' . ($remark !== '' ? '；备注：' . $remark : ''),
                        ],
                        array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                        ['domain' => 'fulfill', 'module' => 'fulfill', 'action' => 'exception.assign'],
                        true
                    );
                    return [
                        'exception' => $this->summary($after),
                        'assignee' => $assignee,
                        'node_written' => 0,
                    ];
                }

                // handle / close：走已上线异常内核
                $close = $action === 'close' ? 1 : (int)($params['close'] ?? 0);
                $res = $repo->resolve($exceptionNo, [
                    'resolution' => (string)($params['resolution'] ?? ''),
                    'responsible' => (string)($params['responsible'] ?? ''),
                    'remark' => $remark,
                    'compensationAmount' => $params['compensation_amount'] ?? null,
                    'claimAmount' => $params['claim_amount'] ?? null,
                    'close' => $close,
                ], [
                    'role' => 'platform',
                    'admin_id' => $adminId,
                    'account' => (string)($operator['account'] ?? ''),
                    'name' => (string)($operator['name'] ?? '平台运营'),
                ]);
                $savedRow = (array)($res['exception'] ?? []);
                unset($res['exception']);

                // 节点留痕（订单级；失败不影响结论，但要声明）
                $nodeWritten = 0;
                $orderSn = (string)($savedRow['order_sn'] ?? '');
                if ($orderSn !== '') {
                    try {
                        $nodeRes = app()->make(LogisticsStateService::class)->onExceptionResolved($orderSn, [
                            'exception' => $savedRow,
                            'actor' => [
                                'role' => 'platform',
                                'uid' => $adminId,
                                'operator_no' => (string)($operator['account'] ?? ''),
                                'name' => (string)($operator['name'] ?? '平台运营'),
                                'org' => '平台运营',
                            ],
                        ]);
                        $nodeWritten = !empty($nodeRes['ok']) ? 1 : 0;
                    } catch (\Throwable $e) {
                        $degraded[] = 'fulfill.exception.node_write_failed';
                    }
                }
                $after = Db::name('msd_logistics_exception')->where('exception_no', $exceptionNo)->find() ?: $savedRow;
                V6WriteSupport::audit(
                    self::OP_PREFIX . $action,
                    [
                        'target' => ['type' => 'logistics_exception', 'id' => (int)($row['exception_id'] ?? 0), 'sn' => $exceptionNo],
                        'before' => $before,
                        'after' => $this->summary($after),
                        'merchant_id' => 0,
                        'remark' => '异常' . ($action === 'close' ? '关闭' : '处置') . ' ' . $exceptionNo
                            . ' resolution=' . (string)($res['resolution'] ?? '')
                            . ' responsible=' . (string)($res['responsible'] ?? '')
                            . ' status=' . (int)($res['status'] ?? 0)
                            . ' comp=' . (float)($res['compensationAmount'] ?? 0)
                            . ($remark !== '' ? '；备注：' . $remark : ''),
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                    ['domain' => 'fulfill', 'module' => 'fulfill', 'action' => 'exception.' . $action],
                    true
                );
                return [
                    'exception' => $this->summary($after),
                    'resolution' => $res,
                    'node_written' => $nodeWritten,
                ];
            });
        } catch (V6WriteException $e) {
            throw $e;
        } catch (LogisticsException $e) {
            $http = (int)$e->getBizStatus();
            if (!in_array($http, [400, 403, 404, 409, 422], true)) {
                $http = 409;
            }
            throw new V6WriteException($http, (string)$e->getErrCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            throw new V6WriteException(500, 'EXCEPTION_HANDLE_FAILED', '异常处理失败，请稍后重试', ['exception_no' => $exceptionNo]);
        }

        $degraded = array_values(array_unique($degraded));
        if (in_array('fulfill.exception.assignee_uid_missing', $degraded, true)) {
            $degraded[] = 'fulfill.exception.assignee_uid_missing_hint';
        }
        $out = [
            'action' => $action,
            'exception_no' => $exceptionNo,
            'order_sn' => V6FulfillHelper::str($tx['exception']['order_sn'] ?? null),
            'exception' => $tx['exception'],
            'before' => $before,
            'node_written' => (int)($tx['node_written'] ?? 0),
            'assignee' => $tx['assignee'] ?? null,
            'resolution' => $tx['resolution'] ?? null,
            'handled_by' => ['admin_id' => $adminId, 'account' => (string)($operator['account'] ?? '')],
            'handled_at' => V6Support::nowString(),
            'caliber' => [
                'core' => '复用 LogisticsExceptionRepository::resolve()（处置白名单/赔付不超实付/结案解冻）+ LogisticsStateService::onExceptionResolved()（节点留痕）',
                'assignee_rule' => 'assign 写 handler_uid（=配送员 operator.uid）；表无 assignee 列，指派对象以 resolution_remark【指派】+ 审计 after.assignee 留痕',
                'type_rule' => '超时=overdue/温度=temp/少件=shortage/拒收=reject/掉线=other（异常类型由上报端定，本接口不篡改）',
                'missing' => 'null + degraded[]，禁止 0 兜底',
            ],
        ];
        return ['data' => $out, 'degraded' => $degraded, 'extra' => []];
    }

    // ==================================================================
    // 指派对象解析
    // ==================================================================

    /**
     * @return array{operator_id:int,operator_no:string,name:string,role:string,uid:int,source:string}
     */
    private function resolveAssignee(array $params, string $exceptionNo): array
    {
        $operatorNo = trim((string)($params['assignee_operator_no'] ?? ''));
        $courierId = (int)($params['assignee_courier_id'] ?? ($params['assignee_operator_id'] ?? 0));
        $uid = (int)($params['assignee_uid'] ?? 0);
        $row = null;
        if ($operatorNo !== '') {
            $row = Db::name('msd_logistics_operator')->where('operator_no', $operatorNo)->find() ?: null;
        } elseif ($courierId > 0) {
            $row = Db::name('msd_logistics_operator')->where('operator_id', $courierId)->find() ?: null;
        } elseif ($uid > 0) {
            $row = Db::name('msd_logistics_operator')->where('uid', $uid)->where('status', 1)->order('operator_id asc')->find() ?: null;
        }
        if (!$row) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'assign 必须提供有效的被指派人：assignee_operator_no 或 assignee_courier_id（eb_msd_logistics_operator 内存在）', [
                'field' => 'assignee_operator_no|assignee_courier_id',
            ]);
        }
        return [
            'operator_id' => (int)($row['operator_id'] ?? 0),
            'operator_no' => (string)($row['operator_no'] ?? ''),
            'name' => (string)($row['name'] ?? ''),
            'role' => (string)($row['role'] ?? ''),
            'uid' => (int)($row['uid'] ?? 0),
            'source' => 'eb_msd_logistics_operator',
        ];
    }

    private function appendRemark(string $existing, string $note): string
    {
        $existing = trim($existing);
        $out = $existing === '' ? $note : ($existing . ' | ' . $note);
        return mb_substr($out, 0, 500);
    }

    /** 异常单安全摘要（出参与审计 before/after 共用；不含 evidence 全量 JSON） */
    private function summary(array $row): array
    {
        $st = (int)($row['status'] ?? 0);
        return [
            'exception_id' => (int)($row['exception_id'] ?? 0),
            'exception_no' => (string)($row['exception_no'] ?? ''),
            'order_sn' => V6FulfillHelper::str($row['order_sn'] ?? null),
            'batch_no' => V6FulfillHelper::str($row['batch_no'] ?? null),
            'type' => (string)($row['type'] ?? ''),
            'type_text' => (string)($row['type_text'] ?? ''),
            'severity' => (int)($row['severity'] ?? 1),
            'status' => $st,
            'status_text' => \app\common\services\meishida\logistics\LogisticsSupport::exceptionStatusText($st),
            'responsible' => (string)($row['responsible'] ?? 'unknown'),
            'responsible_text' => \app\common\services\meishida\logistics\LogisticsSupport::responsibleText((string)($row['responsible'] ?? 'unknown')),
            'resolution_type' => V6FulfillHelper::str($row['resolution_type'] ?? null),
            'resolution_remark' => V6FulfillHelper::str($row['resolution_remark'] ?? null),
            'compensation_amount' => V6Support::moneyOrNull($row['compensation_amount'] ?? null),
            'claim_amount' => V6Support::moneyOrNull($row['claim_amount'] ?? null),
            'settle_frozen' => (int)($row['settle_frozen'] ?? 0) === 1,
            'handler_uid' => (int)($row['handler_uid'] ?? 0),
            'reported_at' => V6FulfillHelper::str($row['reported_at'] ?? null),
            'response_due' => V6FulfillHelper::str($row['response_due'] ?? null),
            'conclusion_due' => V6FulfillHelper::str($row['conclusion_due'] ?? null),
            'handled_at' => V6FulfillHelper::str($row['handled_at'] ?? null),
            'closed_at' => V6FulfillHelper::str($row['closed_at'] ?? null),
            'unfreeze_at' => V6FulfillHelper::str($row['unfreeze_at'] ?? null),
        ];
    }
}
