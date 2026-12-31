<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 履约域「按批次派单」服务（assign-batch · 2026-12-19）
// +----------------------------------------------------------------------
// | 5 条接口的数据层（控制器 v6.FulfillBatch 只做参数/信封，业务全在本类）：
// |   GET  fulfill/batch/list      批次列表（筛选：状态/商户/配送日/关键字/派单态）
// |   GET  fulfill/batch/detail    批次内订单明细（买家脱敏 / 地址到区 / 件数金额 / 是否已派）
// |   POST fulfill/batch/group     勾选订单 → 按批次自动归组（本批 N 单 / 未派 M 单）
// |   POST fulfill/batch/assign    整批派单（幂等键 + 事务 + 审计；已派跳过、不覆盖既有配送员）
// |   POST fulfill/batch/unassign  撤回派单（仅超管 + 事务 + 审计）
// |
// | 数据模型事实（2026-12-19 生产库实测，勿凭想象改口径）：
// |   1) 批次表 eb_msd_logistics_batch **没有 mer_id**：商户由订单 eb_store_order.mer_id 归集；
// |      一个批次可含多商户订单 → 整批派单直接 403 CROSS_MERCHANT_FORBIDDEN（不猜归属）。
// |   2) 批次表没有 staff_id：承运人是 courier/courier_phone 文本快照 + 节点表 staff_id 留痕；
// |      因此「是否已派」以**批次承运人**为准（同配送员=跳过；不同配送员=不覆盖，force 仅超管）。
// |   3) 订单没有 update_time；订单级「已派」只认 logistics_status 已进入配送流程（handed 及以后）。
// |   4) 派单写：批次承运人 4 列 + eb_msd_logistics_node(node=handed_over, op=advance, staff_id)
// |      逐单留痕（uk_order_node 幂等：已存在则 node_skipped，不当失败）。
// | 纪律：缺数据 null + degraded[]，禁止 0 兜底；PII 只出脱敏值（买家姓名/手机、配送员手机）；
// |      金额两位小数字符串；时间 Asia/Shanghai（DB 会话口径与 V6Support 一致）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\OpsStaffRepository;
use app\common\services\meishida\ops\OpsStaffData;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;

class V6FulfillBatchService
{
    /** 可整批派单的批次状态（未发车窗口；与已上线 OpsStaffDispatchService 的锁定态一致） */
    const ASSIGNABLE_STATUS = ['draft', 'sorting', 'assembled'];

    /** 订单已进入配送流程（不可再按批次派单，需要走改派/异常流程） */
    const ORDER_IN_FLOW_STATUS = ['handed', 'delivering', 'delivered', 'signed', 'completed'];

    /** 单批次订单读取上限（超出则截断并 degraded，不静默） */
    const MAX_BATCH_ORDERS = 500;

    /** 勾选订单归组上限（前端一次勾选不会超过 100，双闸） */
    const MAX_GROUP_ORDERS = 200;

    /** 按商户筛批次时，先反查订单批次号的上限 */
    const MAX_MERCHANT_FILTER_BATCHES = 5000;

    /** 订单主状态（eb_store_order.status）→ 中文（仅在没有履约状态时兜底展示） */
    const ORDER_STATUS_TEXT = [
        -2 => '已退款',
        -1 => '退款中',
        0 => '待付款',
        1 => '待发货',
        2 => '待收货',
        3 => '已完成',
    ];

    const DEFAULT_COURIER_COMPANY = '每食达同城配送';

    private function now(): string
    {
        return V6WriteSupport::now();
    }

    // ==================================================================
    // 一、读：批次列表
    // ==================================================================

    /**
     * @param array $params page/pageSize/status/mer_id/date/date_from/date_to/keyword/session/station_code/assign_status
     * @return array{data:array,degraded:array,degraded_detail:array}|array{error:array}
     */
    public function batchList(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $pageSize = (int)($params['pageSize'] ?? V6Support::PAGE_DEFAULT);
        if ($pageSize < 1) $pageSize = V6Support::PAGE_DEFAULT;
        if ($pageSize > V6Support::PAGE_MAX) $pageSize = V6Support::PAGE_MAX;

        $degraded = [];
        $detail = [];
        $q = Db::name('msd_logistics_batch');

        // ---- 状态筛选（只允许字典内值，避免 SQL 注入式任意串） ----
        $statusRaw = trim((string)($params['status'] ?? ''));
        if ($statusRaw !== '') {
            $statuses = array_values(array_filter(array_map('trim', explode(',', $statusRaw))));
            $bad = array_values(array_diff($statuses, array_keys(V6FulfillHelper::BATCH_STATUS_TEXT)));
            if (!$statuses || $bad) {
                return $this->paramError('status', '状态筛选值不支持：' . ($bad ? implode('、', $bad) : $statusRaw));
            }
            $q->whereIn('status', $statuses);
        }

        // ---- 配送日 / 日期区间 ----
        $date = trim((string)($params['date'] ?? ''));
        $dateFrom = trim((string)($params['date_from'] ?? ''));
        $dateTo = trim((string)($params['date_to'] ?? ''));
        foreach (['date' => $date, 'date_from' => $dateFrom, 'date_to' => $dateTo] as $field => $val) {
            if ($val !== '' && !V6FulfillHelper::isDate($val)) {
                return $this->paramError($field, '日期格式应为 YYYY-MM-DD');
            }
        }
        if ($date !== '') {
            $q->where('delivery_date', $date);
        } else {
            if ($dateFrom !== '') $q->where('delivery_date', '>=', $dateFrom);
            if ($dateTo !== '') $q->where('delivery_date', '<=', $dateTo);
        }

        // ---- 商户筛选：批次表无 mer_id → 由订单 logistics_batch_no 反查 ----
        $merId = (int)($params['mer_id'] ?? 0);
        if ($merId > 0) {
            $batchNos = Db::name('store_order')
                ->where('is_del', 0)
                ->where('mer_id', $merId)
                ->where('logistics_batch_no', '<>', '')
                ->limit(self::MAX_MERCHANT_FILTER_BATCHES)
                ->column('logistics_batch_no');
            $batchNos = array_values(array_unique(array_filter(array_map('strval', (array)$batchNos))));
            if (!$batchNos) {
                return [
                    'data' => V6Support::pageEnvelope([], 0, $page, $pageSize, $this->filtersEcho($params)),
                    'degraded' => [],
                    'degraded_detail' => [],
                ];
            }
            if (count($batchNos) >= self::MAX_MERCHANT_FILTER_BATCHES) {
                V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.merchant_filter_truncated', '该商户归属批次超过 ' . self::MAX_MERCHANT_FILTER_BATCHES . ' 个，筛选结果仅覆盖前 ' . self::MAX_MERCHANT_FILTER_BATCHES . ' 个批次');
            }
            $q->whereIn('batch_no', $batchNos);
        }

        // ---- 派单态（按批次承运人；订单级是否在途见明细/回执，不在此列） ----
        $assignStatus = trim((string)($params['assign_status'] ?? ''));
        if ($assignStatus === 'assigned') {
            $q->where('courier', '<>', '');
        } elseif ($assignStatus === 'unassigned') {
            $q->where('courier', '');
        } elseif ($assignStatus !== '') {
            return $this->paramError('assign_status', '派单态筛选只支持 assigned / unassigned');
        }

        // ---- 班次 / 站区 / 关键字 ----
        $session = trim((string)($params['session'] ?? ''));
        if ($session !== '') $q->where('session', $session);
        $station = trim((string)($params['station_code'] ?? ''));
        if ($station !== '') $q->where('station_code', $station);
        $keyword = trim((string)($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $q->where(function ($sub) use ($like) {
                $sub->whereLike('batch_no', $like)
                    ->whereOr('station_name', 'like', $like)
                    ->whereOr('courier', 'like', $like)
                    ->whereOr('route_line', 'like', $like);
            });
        }

        try {
            $total = (int)(clone $q)->count();
            $rows = $q->order('delivery_date', 'desc')->order('batch_no', 'desc')
                ->page($page, $pageSize)->select()->toArray();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.read_failed', '配送批次表读取失败，请稍后重试');
            return [
                'data' => V6Support::pageEnvelope([], 0, $page, $pageSize, $this->filtersEcho($params)),
                'degraded' => V6FulfillHelper::degradedList($degraded),
                'degraded_detail' => $detail,
            ];
        }

        $batchNos = array_values(array_map(static function ($r) {
            return (string)$r['batch_no'];
        }, $rows));

        $agg = $this->orderAggByBatch($batchNos, $degraded, $detail);
        $merNames = $this->merchantNames($agg);
        $staffIndex = $this->staffNameIndex($rows, $degraded, $detail);

        $list = [];
        foreach ($rows as $r) {
            $no = (string)$r['batch_no'];
            $a = $agg[$no] ?? null;
            $orderCnt = $a ? (int)$a['order_cnt'] : null;
            $pieceCnt = $a ? (int)$a['piece_cnt'] : null;
            $amount = $a ? V6Support::moneyOrNull($a['amount_total']) : null;
            $advanced = $a ? (int)$a['advanced_cnt'] : 0;
            $merIds = $a ? array_values(array_filter(array_map('intval', explode(',', (string)$a['mer_ids'])))) : [];
            $courier = trim((string)($r['courier'] ?? ''));
            $assignedCnt = $courier !== '' ? (int)$orderCnt : $advanced;
            $unassignedCnt = $orderCnt === null ? null : max(0, (int)$orderCnt - $assignedCnt);
            $staff = $this->matchStaff($courier, (string)($r['courier_phone'] ?? ''), $staffIndex, $degraded, $detail);
            $merchants = [];
            foreach (array_slice($merIds, 0, 10) as $mid) {
                $merchants[] = ['mer_id' => $mid, 'mer_name' => $merNames[$mid] ?? null];
            }
            if (count($merIds) > 1) {
                V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.multi_merchant', '批次表没有商户字段：一个批次可含多商户订单，列表按订单归集商户（本页存在 ' . count($merIds) . ' 个商户的批次）');
            }
            $status = (string)($r['status'] ?? '');
            $list[] = [
                'batch_no' => $no,
                'delivery_date' => V6FulfillHelper::str($r['delivery_date'] ?? null),
                'session' => (string)($r['session'] ?? ''),
                'session_text' => V6FulfillHelper::sessionText((string)($r['session'] ?? '')),
                'station_code' => V6FulfillHelper::str($r['station_code'] ?? null),
                'station_name' => V6FulfillHelper::str($r['station_name'] ?? null),
                'route_line' => V6FulfillHelper::str($r['route_line'] ?? null),
                'temp_zone' => (string)($r['temp_zone'] ?? ''),
                'status' => $status,
                'status_text' => V6FulfillHelper::batchStatusText($status),
                'assignable' => in_array($status, self::ASSIGNABLE_STATUS, true),
                'order_cnt' => $orderCnt,
                'piece_cnt' => $pieceCnt,
                'amount_total' => $amount,
                'merchant' => count($merIds) === 1 ? ['mer_id' => $merIds[0], 'mer_name' => $merNames[$merIds[0]] ?? null] : null,
                'merchant_cnt' => count($merIds),
                'merchants' => $merchants,
                'courier' => $courier === '' ? null : [
                    'name' => $courier,
                    'phone_masked' => V6FulfillHelper::maskPhone($r['courier_phone'] ?? null),
                    'company' => V6FulfillHelper::str($r['courier_company'] ?? null),
                    'staff_id' => $staff['staff_id'],
                    'staff_no' => $staff['staff_no'],
                    'matched' => $staff['staff_id'] !== null,
                ],
                'assigned_cnt' => $orderCnt === null ? null : $assignedCnt,
                'unassigned_cnt' => $unassignedCnt,
                'create_time' => V6FulfillHelper::str($r['create_time'] ?? null),
                'update_time' => V6FulfillHelper::str($r['update_time'] ?? null),
            ];
        }

        $pageOrderCnt = 0;
        $pageUnassigned = 0;
        foreach ($list as $one) {
            if ($one['order_cnt'] !== null) $pageOrderCnt += (int)$one['order_cnt'];
            if ($one['unassigned_cnt'] !== null) $pageUnassigned += (int)$one['unassigned_cnt'];
        }
        $data = V6Support::pageEnvelope($list, $total, $page, $pageSize, array_merge($this->filtersEcho($params), [
            'summary' => [
                'scope' => 'page',
                'batch_cnt' => count($list),
                'order_cnt' => $pageOrderCnt,
                'unassigned_cnt' => $pageUnassigned,
                'total_batches' => $total,
            ],
            'assignable_status' => self::ASSIGNABLE_STATUS,
            'server_time' => V6Support::nowString(),
            'timezone' => V6Support::TZ,
            'caliber' => [
                'merchant' => '批次表无商户字段：商户 = 批次内订单 eb_store_order.mer_id 归集（多商户 → merchant=null + merchant_cnt>1）',
                'assigned' => '批次承运人（eb_msd_logistics_batch.courier）非空 = 已派；未派 = 承运人为空且订单未进入配送流程',
                'unassigned_cnt' => '整批单数 − 已派单数（已派按批次承运人；承运人为空时按订单 logistics_status 已进入配送流程计）',
                'pii' => '买家姓名/手机脱敏；配送员手机脱敏（批次承运人姓名用于运营核对，保留原文）',
            ],
        ]));

        return [
            'data' => $data,
            'degraded' => V6FulfillHelper::degradedList($degraded),
            'degraded_detail' => $detail,
        ];
    }

    // ==================================================================
    // 二、读：批次详情（订单明细）
    // ==================================================================

    /**
     * @param array $params batch_no
     * @return array{data:array,degraded:array,degraded_detail:array}|array{error:array}
     */
    public function batchDetail(array $params): array
    {
        $batchNo = trim((string)($params['batch_no'] ?? ''));
        if ($batchNo === '') {
            return $this->paramError('batch_no', '缺少配送批次号');
        }
        if (mb_strlen($batchNo) > 32) {
            return $this->paramError('batch_no', '配送批次号格式不正确');
        }

        $degraded = [];
        $detail = [];
        try {
            $batch = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
            if (!$batch) {
                return ['not_found' => true, 'batch_no' => $batchNo];
            }
            $orders = Db::name('store_order')
                ->where('logistics_batch_no', $batchNo)
                ->where('is_del', 0)
                ->field('order_id,order_sn,mer_id,status,logistics_status,total_num,pay_price,real_name,user_phone,user_address,create_time,logistics_updated_at')
                ->order('order_id', 'asc')
                ->limit(self::MAX_BATCH_ORDERS)
                ->select()->toArray();
            $orderCntRows = Db::name('store_order')
                ->where('logistics_batch_no', $batchNo)
                ->where('is_del', 0)
                ->count();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.detail_read_failed', '批次明细读取失败，请稍后重试');
            return [
                'data' => [],
                'degraded' => V6FulfillHelper::degradedList($degraded),
                'degraded_detail' => $detail,
            ];
        }

        $total = (int)$orderCntRows;
        if ($total > count($orders)) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.detail_truncated', '本批订单超过 ' . self::MAX_BATCH_ORDERS . ' 单，明细仅返回前 ' . self::MAX_BATCH_ORDERS . ' 单（回执按实际读取计算）');
        }

        $courier = trim((string)($batch['courier'] ?? ''));
        $status = (string)($batch['status'] ?? '');
        $merIds = [];
        $pieceSum = 0;
        $amountSum = 0.0;
        $assignedCnt = 0;
        $orderRows = [];
        foreach ($orders as $o) {
            $merIds[(int)$o['mer_id']] = true;
            $pieceSum += (int)($o['total_num'] ?? 0);
            $amountSum += (float)($o['pay_price'] ?? 0);
            $ls = (string)($o['logistics_status'] ?? '');
            $inFlow = in_array($ls, self::ORDER_IN_FLOW_STATUS, true);
            $assigned = $courier !== '' || $inFlow;
            if ($assigned) $assignedCnt++;
            $orderRows[] = [
                'order_id' => (int)$o['order_id'],
                'order_sn' => (string)$o['order_sn'],
                'mer_id' => (int)$o['mer_id'],
                'buyer_name_masked' => V6FulfillHelper::maskName($o['real_name'] ?? null),
                'buyer_phone_masked' => V6FulfillHelper::maskPhone($o['user_phone'] ?? null),
                'address_region' => $this->regionOf((string)($o['user_address'] ?? '')),
                'address_masked' => $this->maskAddress((string)($o['user_address'] ?? '')),
                'piece_cnt' => V6FulfillHelper::intOrNull($o['total_num'] ?? null),
                'amount' => V6Support::moneyOrNull($o['pay_price'] ?? null),
                'order_status' => (int)($o['status'] ?? 0),
                'order_status_text' => self::ORDER_STATUS_TEXT[(int)($o['status'] ?? 0)] ?? null,
                'logistics_status' => $ls !== '' ? $ls : null,
                'logistics_status_text' => V6FulfillHelper::orderStatusText($ls),
                'status_text' => $this->orderDisplayStatus($o),
                'assigned' => $assigned,
                'assigned_to' => $courier !== '' ? $courier : null,
                'in_flow' => $inFlow,
                'batch_no' => $batchNo,
                'create_time' => V6FulfillHelper::str($o['create_time'] ?? null),
                'logistics_updated_at' => V6FulfillHelper::str($o['logistics_updated_at'] ?? null),
            ];
        }

        $merNames = $this->merchantNames([['mer_ids' => implode(',', array_keys($merIds))]]);
        $merchants = [];
        foreach (array_keys($merIds) as $mid) {
            $merchants[] = ['mer_id' => (int)$mid, 'mer_name' => $merNames[(int)$mid] ?? null];
        }
        if (count($merchants) > 1) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.multi_merchant', '该批次含 ' . count($merchants) . ' 个商户的订单：整批派单会被拒绝（跨商户），请拆批后再派');
        }
        if ($courier === '') {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.unassigned', '该批次还没有承运人：本批 ' . $total . ' 单均未派单');
        }

        $data = [
            'batch' => [
                'batch_no' => $batchNo,
                'delivery_date' => V6FulfillHelper::str($batch['delivery_date'] ?? null),
                'session' => (string)($batch['session'] ?? ''),
                'session_text' => V6FulfillHelper::sessionText((string)($batch['session'] ?? '')),
                'station_code' => V6FulfillHelper::str($batch['station_code'] ?? null),
                'station_name' => V6FulfillHelper::str($batch['station_name'] ?? null),
                'route_line' => V6FulfillHelper::str($batch['route_line'] ?? null),
                'temp_zone' => (string)($batch['temp_zone'] ?? ''),
                'status' => $status,
                'status_text' => V6FulfillHelper::batchStatusText($status),
                'assignable' => in_array($status, self::ASSIGNABLE_STATUS, true),
                'courier' => $courier === '' ? null : [
                    'name' => $courier,
                    'phone_masked' => V6FulfillHelper::maskPhone($batch['courier_phone'] ?? null),
                    'company' => V6FulfillHelper::str($batch['courier_company'] ?? null),
                    'vehicle' => V6FulfillHelper::str($batch['vehicle'] ?? null),
                ],
                'total_weight_kg' => V6FulfillHelper::floatOrNull($batch['total_weight_kg'] ?? null),
                'remark' => V6FulfillHelper::str($batch['remark'] ?? null),
                'cutoff_at' => V6FulfillHelper::str($batch['cutoff_at'] ?? null),
                'depart_at' => V6FulfillHelper::str($batch['depart_at'] ?? null),
                'create_time' => V6FulfillHelper::str($batch['create_time'] ?? null),
                'update_time' => V6FulfillHelper::str($batch['update_time'] ?? null),
            ],
            'orders' => $orderRows,
            'summary' => [
                'order_cnt' => $total,
                'piece_cnt' => $pieceSum,
                'amount_total' => number_format($amountSum, 2, '.', ''),
                'assigned_cnt' => $assignedCnt,
                'unassigned_cnt' => max(0, $total - $assignedCnt),
                'merchant_cnt' => count($merchants),
                'merchants' => $merchants,
            ],
            'server_time' => V6Support::nowString(),
            'timezone' => V6Support::TZ,
            'caliber' => [
                'address' => '地址只到区/县（详细门牌不回传；买家姓名/手机脱敏）',
                'assigned' => '已派 = 批次承运人非空，或订单已进入配送流程（handed 及以后）',
                'piece_cnt' => '件数 = 订单 total_num 合计（与订单行件数一致）',
            ],
        ];

        return [
            'data' => $data,
            'degraded' => V6FulfillHelper::degradedList($degraded),
            'degraded_detail' => $detail,
        ];
    }

    // ==================================================================
    // 三、读：勾选订单 → 按批次自动归组
    // ==================================================================

    /**
     * 辅助读：可派配送员候选（按 staff_id 口径，避免前端拿操作员ID误当人员ID）。
     * 同时也返回「为什么不可派」（人话），前端只做展示，最终仍由 assign 的 7 道闸门兜底。
     *
     * @param array $params keyword/station_code/only_available
     * @return array{data:array,degraded:array,degraded_detail:array}
     */
    public function staffOptions(array $params): array
    {
        $degraded = [];
        $detail = [];
        $keyword = trim((string)($params['keyword'] ?? ''));
        $station = trim((string)($params['station_code'] ?? ''));
        $onlyAvailable = !empty($params['only_available']);
        try {
            $q = Db::name('meishida_ops_staff')
                ->where('staff_type', 'courier')
                ->where('is_del', 0);
            if ($station !== '') $q->where('station_code', $station);
            if ($keyword !== '') {
                $like = '%' . $keyword . '%';
                $q->where(function ($sub) use ($like) {
                    $sub->whereLike('staff_name', $like)
                        ->whereOr('staff_no', 'like', $like)
                        ->whereOr('mobile', 'like', $like);
                });
            }
            $rows = $q->order('status', 'desc')->order('on_duty', 'desc')->order('staff_id', 'asc')->limit(200)->select()->toArray();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.staff_read_failed', '配送员名单读取失败，请稍后重试');
            return ['data' => ['list' => [], 'total' => 0], 'degraded' => V6FulfillHelper::degradedList($degraded), 'degraded_detail' => $detail];
        }

        $list = [];
        foreach ($rows as $r) {
            $status = (int)($r['status'] ?? 1);
            $onDuty = (int)($r['on_duty'] ?? 0);
            $audit = (string)($r['audit_status'] ?? '');
            $ownerType = (string)($r['owner_type'] ?? '');
            $health = OpsStaffData::healthState($r['health_cert_expire'] ?? null);
            $blocked = '';
            if ($status !== 1) {
                $blocked = '已停用';
            } elseif ($onDuty !== 1) {
                $blocked = '当前不在岗';
            } elseif ($ownerType === 'merchant_self' && $audit !== 'approved') {
                $blocked = '档案待审批';
            } elseif (($health['state'] ?? '') === 'expired') {
                $blocked = '健康证已过期';
            }
            $assignable = $blocked === '';
            if ($onlyAvailable && !$assignable) continue;
            $list[] = [
                'staff_id' => (int)$r['staff_id'],
                'staff_no' => (string)($r['staff_no'] ?? ''),
                'name' => (string)($r['staff_name'] ?? ''),
                'name_masked' => V6FulfillHelper::maskName($r['staff_name'] ?? null),
                'phone_masked' => V6FulfillHelper::maskPhone($r['mobile'] ?? null),
                'station_code' => V6FulfillHelper::str($r['station_code'] ?? null),
                'route_line' => V6FulfillHelper::str($r['route_line'] ?? null),
                'owner_type' => $ownerType,
                'mer_id' => (int)($r['mer_id'] ?? 0),
                'status' => $status,
                'status_text' => $status === 1 ? '在岗' : '停用',
                'on_duty' => $onDuty,
                'on_duty_text' => $onDuty === 1 ? '在岗' : '不在岗',
                'audit_status' => $audit,
                'shift' => (string)($r['shift'] ?? ''),
                'shift_text' => OpsStaffData::SHIFTS[(string)($r['shift'] ?? '')] ?? null,
                'load_capacity' => V6FulfillHelper::floatOrNull($r['load_capacity'] ?? null),
                'assignable' => $assignable,
                'blocked_reason' => $blocked !== '' ? $blocked : null,
            ];
        }
        if (!$list) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.staff_empty', '还没有可用的配送员档案（先在「配送员管理」登记并审批）');
        }
        return [
            'data' => [
                'list' => $list,
                'total' => count($list),
                'server_time' => V6Support::nowString(),
                'timezone' => V6Support::TZ,
                'caliber' => [
                    'source' => 'eb_meishida_ops_staff（staff_type=courier）：返回 staff_id，供整批派单使用',
                    'assignable' => '可派 = 未停用 + 在岗 + 商户自建已审批 + 健康证未过期（最终仍以派单接口的 7 道校验为准）',
                ],
            ],
            'degraded' => V6FulfillHelper::degradedList($degraded),
            'degraded_detail' => $detail,
        ];
    }

    /**
     * @param array $params order_sns（数组或逗号串，≤200）
     * @return array{data:array,degraded:array,degraded_detail:array}|array{error:array}
     */
    public function groupByBatch(array $params): array
    {
        $raw = $params['order_sns'] ?? null;
        $sns = [];
        if (is_array($raw)) {
            foreach ($raw as $one) {
                $s = trim((string)$one);
                if ($s !== '') $sns[$s] = true;
            }
        } elseif ($raw !== null) {
            foreach (explode(',', (string)$raw) as $one) {
                $s = trim((string)$one);
                if ($s !== '') $sns[$s] = true;
            }
        }
        $sns = array_keys($sns);
        if (!$sns) {
            return $this->paramError('order_sns', '请先勾选订单（订单号列表为空）');
        }
        if (count($sns) > self::MAX_GROUP_ORDERS) {
            return $this->paramError('order_sns', '单次最多按 ' . self::MAX_GROUP_ORDERS . ' 笔订单归组，请分批处理');
        }

        $degraded = [];
        $detail = [];
        try {
            $orders = Db::name('store_order')
                ->whereIn('order_sn', $sns)
                ->where('is_del', 0)
                ->field('order_id,order_sn,mer_id,logistics_status,logistics_batch_no')
                ->select()->toArray();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.group_read_failed', '订单读取失败，请稍后重试');
            return ['data' => ['groups' => [], 'ungrouped' => [], 'summary' => ['selected_cnt' => count($sns), 'grouped_cnt' => 0, 'ungrouped_cnt' => count($sns), 'group_cnt' => 0, 'unassigned_cnt' => 0]], 'degraded' => V6FulfillHelper::degradedList($degraded), 'degraded_detail' => $detail];
        }

        $found = [];
        $byBatch = [];
        foreach ($orders as $o) {
            $sn = (string)$o['order_sn'];
            $found[$sn] = true;
            $no = trim((string)($o['logistics_batch_no'] ?? ''));
            if ($no === '') {
                continue;
            }
            if (!isset($byBatch[$no])) $byBatch[$no] = [];
            $byBatch[$no][] = $sn;
        }
        // 未归组两类：订单不存在（不在 found）/ 存在但未归批（NO_BATCH）
        $ungrouped = [];
        foreach ($sns as $sn) {
            if (!isset($found[$sn])) {
                $ungrouped[] = ['order_sn' => $sn, 'reason_code' => 'ORDER_NOT_FOUND', 'reason' => '订单不存在或已删除'];
            }
        }
        foreach ($orders as $o) {
            if (trim((string)($o['logistics_batch_no'] ?? '')) === '') {
                $ungrouped[] = ['order_sn' => (string)$o['order_sn'], 'reason_code' => 'NO_BATCH', 'reason' => '该订单还没有归入配送批次（先打单生成批次）'];
            }
        }

        $batchNos = array_keys($byBatch);
        $batchRows = [];
        if ($batchNos) {
            $brows = Db::name('msd_logistics_batch')->whereIn('batch_no', $batchNos)->select()->toArray();
            foreach ($brows as $b) $batchRows[(string)$b['batch_no']] = $b;
        }
        $agg = $this->orderAggByBatch($batchNos, $degraded, $detail);
        $merNames = $this->merchantNames($agg);
        $staffIndex = $this->staffNameIndex(array_values($batchRows), $degraded, $detail);

        $groups = [];
        $groupedCnt = 0;
        $unassignedTotal = 0;
        foreach ($batchNos as $no) {
            $batch = $batchRows[$no] ?? null;
            if (!$batch) {
                foreach ($byBatch[$no] as $sn) {
                    $ungrouped[] = ['order_sn' => $sn, 'reason_code' => 'BATCH_MISSING', 'reason' => '订单所属配送批次已不存在（数据不一致）'];
                }
                continue;
            }
            $a = $agg[$no] ?? null;
            $orderCnt = $a ? (int)$a['order_cnt'] : count($byBatch[$no]);
            $advanced = $a ? (int)$a['advanced_cnt'] : 0;
            $courier = trim((string)($batch['courier'] ?? ''));
            $assignedCnt = $courier !== '' ? $orderCnt : $advanced;
            $unassignedCnt = max(0, $orderCnt - $assignedCnt);
            $unassignedTotal += $unassignedCnt;
            $groupedCnt += count($byBatch[$no]);
            $merIds = $a ? array_values(array_filter(array_map('intval', explode(',', (string)$a['mer_ids'])))) : [];
            $staff = $this->matchStaff($courier, (string)($batch['courier_phone'] ?? ''), $staffIndex, $degraded, $detail);
            $status = (string)($batch['status'] ?? '');
            $groups[] = [
                'batch_no' => $no,
                'delivery_date' => V6FulfillHelper::str($batch['delivery_date'] ?? null),
                'session_text' => V6FulfillHelper::sessionText((string)($batch['session'] ?? '')),
                'status' => $status,
                'status_text' => V6FulfillHelper::batchStatusText($status),
                'assignable' => in_array($status, self::ASSIGNABLE_STATUS, true),
                'selected_cnt' => count($byBatch[$no]),
                'selected_order_sns' => array_values($byBatch[$no]),
                'order_cnt' => $orderCnt,
                'unassigned_cnt' => $unassignedCnt,
                'courier' => $courier === '' ? null : [
                    'name' => $courier,
                    'phone_masked' => V6FulfillHelper::maskPhone($batch['courier_phone'] ?? null),
                    'staff_id' => $staff['staff_id'],
                    'matched' => $staff['staff_id'] !== null,
                ],
                'merchant_cnt' => count($merIds),
                'merchant' => count($merIds) === 1 ? ['mer_id' => $merIds[0], 'mer_name' => $merNames[$merIds[0]] ?? null] : null,
                'cross_merchant' => count($merIds) > 1,
            ];
        }
        usort($groups, static function ($x, $y) {
            return strcmp((string)$y['delivery_date'], (string)$x['delivery_date']) ?: strcmp((string)$x['batch_no'], (string)$y['batch_no']);
        });

        $data = [
            'groups' => $groups,
            'ungrouped' => array_values($ungrouped),
            'summary' => [
                'selected_cnt' => count($sns),
                'grouped_cnt' => $groupedCnt,
                'ungrouped_cnt' => count($ungrouped),
                'group_cnt' => count($groups),
                'unassigned_cnt' => $unassignedTotal,
            ],
            'server_time' => V6Support::nowString(),
            'timezone' => V6Support::TZ,
            'caliber' => [
                'group' => '按订单 logistics_batch_no 归组；未归批/批次不存在的订单进 ungrouped',
                'unassigned_cnt' => '整批单数 − 已派单数（同列表口径）',
            ],
        ];

        return [
            'data' => $data,
            'degraded' => V6FulfillHelper::degradedList($degraded),
            'degraded_detail' => $detail,
        ];
    }

    // ==================================================================
    // 四、写：整批派单
    // ==================================================================

    /**
     * @param array $params batch_no/staff_id/remark/force
     * @param array $admin  平台管理员行（eb_system_admin）
     * @param int   $adminId
     * @return array{data:array,degraded:array,degraded_detail:array}
     * @throws V6WriteException
     */
    public function assign(array $params, array $admin, int $adminId): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);

        $batchNo = trim((string)($params['batch_no'] ?? ''));
        if ($batchNo === '') {
            throw new V6WriteException(400, 'PARAM_INVALID', '请选择要派单的配送批次', ['field' => 'batch_no']);
        }
        $batchNo = V6WriteSupport::cut($batchNo, 32);
        $staffId = (int)($params['staff_id'] ?? 0);
        if ($staffId <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '请选择配送员', ['field' => 'staff_id']);
        }
        $remark = V6WriteSupport::cut(trim((string)($params['remark'] ?? '')), 100);
        $force = !empty($params['force']) && (string)$params['force'] !== '0';
        if ($force && !V6PlatformPermService::allows($admin, 'fulfill.batch.edit')) {
            throw new V6WriteException(403, 'FORCE_REQUIRES_SUPER', '强制改派会覆盖已有配送员，需要「批次/交接编辑」（fulfill.batch.edit）权限', ['field' => 'force']);
        }

        $batch = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
        if (!$batch) {
            throw new V6WriteException(404, 'BATCH_NOT_FOUND', '配送批次不存在，请刷新批次列表后重试', ['batch_no' => $batchNo]);
        }
        $batchStatus = (string)($batch['status'] ?? '');
        if (!in_array($batchStatus, self::ASSIGNABLE_STATUS, true)) {
            $statusText = V6FulfillHelper::batchStatusText($batchStatus);
            throw new V6WriteException(409, 'BATCH_STATE_INVALID', '该批次当前为「' . $statusText . '」，已发车/已完成的批次不能整批派单（请走改派或异常处理）', [
                'batch_no' => $batchNo,
                'status' => $batchStatus,
                'status_text' => $statusText,
                'assignable_status' => self::ASSIGNABLE_STATUS,
            ]);
        }

        /** @var OpsStaffRepository $staffRepo */
        $staffRepo = app()->make(OpsStaffRepository::class);
        $staff = $staffRepo->find($staffId);
        if (!is_array($staff) || (int)($staff['is_del'] ?? 0) === 1) {
            throw new V6WriteException(404, 'STAFF_NOT_FOUND', '配送员不存在或已删除，请刷新配送员名单后重试', ['staff_id' => $staffId]);
        }
        $this->assertStaffCanDeliver($staff, $batch);

        // 整批订单（派单对象；最多 500，超限拒绝而不是悄悄少派）
        $orderCnt = (int)Db::name('store_order')->where('logistics_batch_no', $batchNo)->where('is_del', 0)->count();
        if ($orderCnt <= 0) {
            throw new V6WriteException(422, 'BATCH_EMPTY', '该批次还没有订单，不能派单（先把订单归入批次）', ['batch_no' => $batchNo]);
        }
        if ($orderCnt > self::MAX_BATCH_ORDERS) {
            throw new V6WriteException(422, 'BATCH_TOO_LARGE', '该批次订单超过 ' . self::MAX_BATCH_ORDERS . ' 单，请拆批后再派', ['batch_no' => $batchNo, 'order_cnt' => $orderCnt, 'max' => self::MAX_BATCH_ORDERS]);
        }
        $orders = Db::name('store_order')
            ->where('logistics_batch_no', $batchNo)
            ->where('is_del', 0)
            ->field('order_id,order_sn,mer_id,logistics_status')
            ->order('order_id', 'asc')
            ->limit(self::MAX_BATCH_ORDERS)
            ->select()->toArray();

        // 跨商户闸：批次无 mer_id，整批派单不猜归属
        $merIds = [];
        foreach ($orders as $o) $merIds[(int)$o['mer_id']] = true;
        $merIds = array_keys($merIds);
        if (count($merIds) > 1) {
            $merNames = $this->merchantNames([['mer_ids' => implode(',', $merIds)]]);
            $names = [];
            foreach ($merIds as $mid) $names[] = (string)($merNames[$mid] ?? ('商户#' . $mid));
            throw new V6WriteException(403, 'CROSS_MERCHANT_FORBIDDEN', '该批次含多个品牌的订单（' . implode('、', array_slice($names, 0, 5)) . '），不能整批派单；请拆批后按品牌分别派单', [
                'batch_no' => $batchNo,
                'mer_ids' => $merIds,
                'merchant_cnt' => count($merIds),
            ]);
        }
        $staffMerId = (int)($staff['mer_id'] ?? 0);
        $ownerType = (string)($staff['owner_type'] ?? '');
        if ($ownerType === 'merchant_self' && $staffMerId > 0 && $merIds && !in_array($staffMerId, $merIds, true)) {
            throw new V6WriteException(403, 'CROSS_MERCHANT_FORBIDDEN', '该配送员属于其他品牌，不能接本批次订单（品牌自建配送员只能送自家订单）', [
                'batch_no' => $batchNo,
                'staff_id' => $staffId,
                'staff_mer_id' => $staffMerId,
                'order_mer_ids' => $merIds,
            ]);
        }

        $currentCourier = trim((string)($batch['courier'] ?? ''));
        $sameCourier = $currentCourier !== '' && $this->isSameCourier($batch, $staff);
        $before = $this->batchCourierSnapshot($batch);
        $company = trim((string)($staff['partner_name'] ?? ''));
        if ($company === '') $company = self::DEFAULT_COURIER_COMPANY;
        $assignedAt = $this->now();
        $degraded = [];
        $detail = [];
        $warnings = [];
        $session = (string)($batch['session'] ?? '');
        $staffShift = (string)($staff['shift'] ?? '');
        if ($session !== '' && $staffShift !== '' && $session !== $staffShift) {
            $warnings[] = '该配送员班次（' . (OpsStaffData::SHIFTS[$staffShift] ?? $staffShift) . '）与批次档位不一致，已放行，请确认是否加急';
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.shift_mismatch', '配送员班次与批次档位不一致（已放行，仅提示）');
        }

        // 同批次同配送员：业务幂等（不重复写，逐条说明为什么跳过）
        if ($sameCourier) {
            $skipped = [];
            foreach ($orders as $o) {
                $skipped[] = [
                    'order_id' => (int)$o['order_id'],
                    'order_sn' => (string)$o['order_sn'],
                    'reason_code' => 'ALREADY_ASSIGNED_SAME_STAFF',
                    'reason' => '该批次已派给此配送员，无需重复派单',
                ];
            }
            V6WriteSupport::audit(
                'fulfill.batch.assign',
                [
                    'target' => ['type' => 'logistics_batch', 'id' => (int)($batch['batch_id'] ?? 0), 'sn' => $batchNo],
                    'before' => $before,
                    'after' => $before,
                    'merchant_id' => $merIds[0] ?? 0,
                    'remark' => '整批派单（幂等跳过）：批次 ' . $batchNo . ' 已派给配送员 ' . (string)($staff['staff_name'] ?? '') . '，本批 ' . $orderCnt . ' 单均未重复写入' . ($remark !== '' ? '；备注：' . $remark : ''),
                ],
                array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                ['domain' => 'fulfill', 'module' => 'fulfill', 'action' => 'batch.assign'],
                true
            );
            return [
                'data' => [
                    'batch_no' => $batchNo,
                    'staff' => $this->staffSnapshot($staff),
                    'force' => $force,
                    'changed' => 0,
                    'order_cnt' => $orderCnt,
                    'assigned_cnt' => 0,
                    'skipped_cnt' => count($skipped),
                    'node_written' => 0,
                    'node_skipped' => 0,
                    'assigned' => [],
                    'skipped' => $skipped,
                    'batch_before' => $before,
                    'batch_after' => $before,
                    'warnings' => $warnings,
                    'assigned_at' => V6FulfillHelper::str($batch['update_time'] ?? null),
                    'remark' => $remark,
                    'note' => '该批次已派给该配送员，本次未重复写入',
                ],
                'degraded' => V6FulfillHelper::degradedList($degraded),
                'degraded_detail' => $detail,
            ];
        }

        // 已有配送员且不是同一人：默认不覆盖；force 仅超管
        if ($currentCourier !== '' && !$force) {
            throw new V6WriteException(409, 'BATCH_ALREADY_ASSIGNED', '该批次已由配送员「' . $currentCourier . '」配送，本次未覆盖；如需改派请联系超管使用强制改派', [
                'batch_no' => $batchNo,
                'current_courier' => $currentCourier,
                'current_courier_phone_masked' => V6FulfillHelper::maskPhone($batch['courier_phone'] ?? null),
                'hint' => '强制改派会覆盖已有配送员且仅超管可操作',
            ]);
        }

        // 逐单分类：只跳过「已进入配送流程」；批次级承运人赋值覆盖整批
        $assigned = [];
        $skipped = [];
        foreach ($orders as $o) {
            $ls = (string)($o['logistics_status'] ?? '');
            if (in_array($ls, self::ORDER_IN_FLOW_STATUS, true)) {
                $skipped[] = [
                    'order_id' => (int)$o['order_id'],
                    'order_sn' => (string)$o['order_sn'],
                    'reason_code' => 'ORDER_IN_FLOW',
                    'reason' => '订单已进入配送流程（' . V6FulfillHelper::orderStatusText($ls) . '），不能重复派单',
                ];
                continue;
            }
            $assigned[] = ['order_id' => (int)$o['order_id'], 'order_sn' => (string)$o['order_sn']];
        }

        $nodeWritten = 0;
        $nodeSkipped = 0;
        $after = [];
        try {
            Db::transaction(function () use (
                $batchNo, $batch, $staff, $company, $assigned, $assignedAt, $staffId,
                $operator, $reqMeta, $before, $orderCnt, $skipped, $remark, $merIds,
                &$nodeWritten, &$nodeSkipped, &$after
            ) {
                Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->update([
                    'courier' => (string)($staff['staff_name'] ?? ''),
                    'courier_phone' => (string)($staff['mobile'] ?? ''),
                    'courier_company' => $company,
                    'vehicle' => (string)($staff['vehicle_plate'] ?? ''),
                    'update_time' => $assignedAt,
                ]);
                foreach ($assigned as $one) {
                    $row = [
                        'order_id' => (int)$one['order_id'],
                        'order_sn' => (string)$one['order_sn'],
                        'batch_no' => $batchNo,
                        'node' => 'handed_over',
                        'node_seq' => 40,
                        'op' => 'advance',
                        'operator_uid' => (int)($staff['uid'] ?? 0),
                        'operator_no' => (string)($staff['staff_no'] ?? ''),
                        'operator_name' => (string)($staff['staff_name'] ?? ''),
                        'operator_role' => 'courier',
                        'operator_org' => $company,
                        'source' => 'manual',
                        'qty_expected' => 0,
                        'qty_actual' => 0,
                        'staff_id' => $staffId,
                        'scanned_at' => $assignedAt,
                        'create_time' => $assignedAt,
                    ];
                    try {
                        Db::name('msd_logistics_node')->insert($row);
                        $nodeWritten++;
                    } catch (\Throwable $e) {
                        $msg = (string)$e->getMessage();
                        if (strpos($msg, '1062') !== false || stripos($msg, 'Duplicate') !== false) {
                            // 同订单同节点已存在：历史留痕在，幂等不算失败
                            $nodeSkipped++;
                        } else {
                            throw $e;
                        }
                    }
                }
                $fresh = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find() ?: [];
                $after = $this->batchCourierSnapshot($fresh);
                $after['staff_id'] = $staffId;
                $after['staff_no'] = (string)($staff['staff_no'] ?? '');
                $after['assigned_at'] = $assignedAt;
                V6WriteSupport::audit(
                    'fulfill.batch.assign',
                    [
                        'target' => ['type' => 'logistics_batch', 'id' => (int)($batch['batch_id'] ?? 0), 'sn' => $batchNo],
                        'before' => $before,
                        'after' => $after,
                        'merchant_id' => $merIds[0] ?? 0,
                        'remark' => '整批派单：批次 ' . $batchNo . ' → 配送员 ' . (string)($staff['staff_name'] ?? '')
                            . '，本批 ' . $orderCnt . ' 单，派单 ' . count($assigned) . ' 单，跳过 ' . count($skipped) . ' 单'
                            . ($nodeSkipped > 0 ? '（节点留痕已存在 ' . $nodeSkipped . ' 条）' : '')
                            . ($remark !== '' ? '；备注：' . $remark : ''),
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                    ['domain' => 'fulfill', 'module' => 'fulfill', 'action' => 'batch.assign'],
                    true
                );
            });
        } catch (V6WriteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new V6WriteException(500, 'BATCH_ASSIGN_FAILED', '整批派单失败，已回滚，请稍后重试', ['batch_no' => $batchNo]);
        }

        return [
            'data' => [
                'batch_no' => $batchNo,
                'staff' => $this->staffSnapshot($staff),
                'force' => $force,
                'changed' => 1,
                'order_cnt' => $orderCnt,
                'assigned_cnt' => count($assigned),
                'skipped_cnt' => count($skipped),
                'node_written' => $nodeWritten,
                'node_skipped' => $nodeSkipped,
                'assigned' => $assigned,
                'skipped' => $skipped,
                'batch_before' => $before,
                'batch_after' => $after,
                'warnings' => $warnings,
                'assigned_at' => $assignedAt,
                'remark' => $remark,
            ],
            'degraded' => V6FulfillHelper::degradedList($degraded),
            'degraded_detail' => $detail,
        ];
    }

    // ==================================================================
    // 五、写：撤回派单（仅超管）
    // ==================================================================

    /**
     * @param array $params batch_no/remark
     * @param array $admin
     * @param int   $adminId
     * @return array{data:array,degraded:array,degraded_detail:array}
     * @throws V6WriteException
     */
    public function unassign(array $params, array $admin, int $adminId): array
    {
        if (!V6PlatformPermService::allows($admin, 'fulfill.batch.edit')) {
            throw new V6WriteException(403, 'SUPER_ADMIN_ONLY', '撤回派单会影响配送交接，需要「批次/交接编辑」（fulfill.batch.edit）权限', ['field' => 'super_admin']);
        }
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);

        $batchNo = trim((string)($params['batch_no'] ?? ''));
        if ($batchNo === '') {
            throw new V6WriteException(400, 'PARAM_INVALID', '请选择要撤回派单的配送批次', ['field' => 'batch_no']);
        }
        $batchNo = V6WriteSupport::cut($batchNo, 32);
        $remark = V6WriteSupport::cut(trim((string)($params['remark'] ?? '')), 100);

        $batch = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
        if (!$batch) {
            throw new V6WriteException(404, 'BATCH_NOT_FOUND', '配送批次不存在，请刷新批次列表后重试', ['batch_no' => $batchNo]);
        }
        $currentCourier = trim((string)($batch['courier'] ?? ''));
        if ($currentCourier === '') {
            throw new V6WriteException(409, 'BATCH_NOT_ASSIGNED', '该批次当前没有配送员，无需撤回', ['batch_no' => $batchNo]);
        }
        $batchStatus = (string)($batch['status'] ?? '');
        if (!in_array($batchStatus, self::ASSIGNABLE_STATUS, true)) {
            throw new V6WriteException(409, 'BATCH_STATE_INVALID', '该批次当前为「' . V6FulfillHelper::batchStatusText($batchStatus) . '」，已发车批次不能撤回派单（请走异常/改派流程）', [
                'batch_no' => $batchNo,
                'status' => $batchStatus,
                'status_text' => V6FulfillHelper::batchStatusText($batchStatus),
            ]);
        }

        $before = $this->batchCourierSnapshot($batch);
        $orderCnt = (int)Db::name('store_order')->where('logistics_batch_no', $batchNo)->where('is_del', 0)->count();
        $inFlow = (int)Db::name('store_order')->where('logistics_batch_no', $batchNo)->where('is_del', 0)
            ->whereIn('logistics_status', self::ORDER_IN_FLOW_STATUS)->count();
        $unassignedAt = $this->now();
        $after = [];
        try {
            Db::transaction(function () use ($batchNo, $batch, $before, $currentCourier, $orderCnt, $inFlow, $remark, $operator, $reqMeta, $unassignedAt, &$after) {
                Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->update([
                    'courier' => '',
                    'courier_phone' => '',
                    'courier_company' => '',
                    'vehicle' => '',
                    'update_time' => $unassignedAt,
                ]);
                $fresh = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find() ?: [];
                $after = $this->batchCourierSnapshot($fresh);
                $after['unassigned_at'] = $unassignedAt;
                V6WriteSupport::audit(
                    'fulfill.batch.unassign',
                    [
                        'target' => ['type' => 'logistics_batch', 'id' => (int)($batch['batch_id'] ?? 0), 'sn' => $batchNo],
                        'before' => $before,
                        'after' => $after,
                        'merchant_id' => 0,
                        'remark' => '撤回派单：批次 ' . $batchNo . ' 原配送员 ' . $currentCourier
                            . '，本批 ' . $orderCnt . ' 单（其中已在配送流程 ' . $inFlow . ' 单，订单履约状态不回退）'
                            . ($remark !== '' ? '；原因：' . $remark : ''),
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => 'platform']),
                    ['domain' => 'fulfill', 'module' => 'fulfill', 'action' => 'batch.unassign'],
                    true
                );
            });
        } catch (V6WriteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new V6WriteException(500, 'BATCH_UNASSIGN_FAILED', '撤回派单失败，已回滚，请稍后重试', ['batch_no' => $batchNo]);
        }

        return [
            'data' => [
                'batch_no' => $batchNo,
                'changed' => 1,
                'order_cnt' => $orderCnt,
                'in_flow_cnt' => $inFlow,
                'before' => $before,
                'after' => $after,
                'unassigned_at' => $unassignedAt,
                'remark' => $remark,
                'note' => '仅解除批次承运人；订单履约状态不回退，历史派单留痕（eb_msd_logistics_node）保留作为追溯证据',
            ],
            'degraded' => [],
            'degraded_detail' => [],
        ];
    }

    // ==================================================================
    // 六、公共小工具
    // ==================================================================

    /** 参数错误（读接口用；控制器转 400 PARAM_INVALID） */
    private function paramError(string $field, string $msg): array
    {
        return ['error' => ['field' => $field, 'msg' => $msg]];
    }

    /** 回显筛选条件（前端「当前筛选」条） */
    private function filtersEcho(array $params): array
    {
        return [
            'filters' => [
                'status' => (string)($params['status'] ?? ''),
                'mer_id' => (int)($params['mer_id'] ?? 0),
                'date' => (string)($params['date'] ?? ''),
                'date_from' => (string)($params['date_from'] ?? ''),
                'date_to' => (string)($params['date_to'] ?? ''),
                'session' => (string)($params['session'] ?? ''),
                'station_code' => (string)($params['station_code'] ?? ''),
                'keyword' => (string)($params['keyword'] ?? ''),
                'assign_status' => (string)($params['assign_status'] ?? ''),
            ],
        ];
    }

    /** 批次内订单聚合（一页一次 SQL；返回 batch_no => 聚合行） */
    private function orderAggByBatch(array $batchNos, array &$degraded, array &$detail): array
    {
        if (!$batchNos) return [];
        try {
            $rows = Db::name('store_order')
                ->whereIn('logistics_batch_no', $batchNos)
                ->where('is_del', 0)
                ->field("logistics_batch_no, COUNT(*) AS order_cnt, IFNULL(SUM(total_num),0) AS piece_cnt, IFNULL(SUM(pay_price),0) AS amount_total, COUNT(DISTINCT mer_id) AS merchant_cnt, GROUP_CONCAT(DISTINCT mer_id) AS mer_ids, SUM(CASE WHEN logistics_status IN ('handed','delivering','delivered','signed','completed') THEN 1 ELSE 0 END) AS advanced_cnt")
                ->group('logistics_batch_no')
                ->select()->toArray();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.order_agg_failed', '批次订单统计失败：单数/件数/金额暂不可用');
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(string)$r['logistics_batch_no']] = $r;
        }
        return $out;
    }

    /** 商户名映射 mer_id => mer_name（空值不补假名） */
    private function merchantNames(array $agg): array
    {
        $ids = [];
        foreach ($agg as $a) {
            if (!is_array($a) || !isset($a['mer_ids'])) continue;
            foreach (explode(',', (string)$a['mer_ids']) as $one) {
                $mid = (int)$one;
                if ($mid > 0) $ids[$mid] = true;
            }
        }
        if (!$ids) return [];
        try {
            return V6FulfillHelper::intMap(Db::name('merchant')->whereIn('mer_id', array_keys($ids))->column('mer_name', 'mer_id'));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 批次承运人姓名 → 人员台账索引（同名多人时按手机号消歧；无法唯一则 staff_id=null） */
    private function staffNameIndex(array $batchRows, array &$degraded, array &$detail): array
    {
        $names = [];
        foreach ($batchRows as $b) {
            $n = trim((string)($b['courier'] ?? ''));
            if ($n !== '') $names[$n] = true;
        }
        if (!$names) return [];
        try {
            $rows = Db::name('meishida_ops_staff')
                ->whereIn('staff_name', array_keys($names))
                ->where('is_del', 0)
                ->field('staff_id,staff_no,staff_name,mobile,staff_type,status,on_duty,mer_id,owner_type')
                ->select()->toArray();
        } catch (\Throwable $e) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.staff_index_failed', '配送员台账读取失败：已派配送员只能按姓名文本展示');
            return [];
        }
        $idx = [];
        foreach ($rows as $r) {
            $idx[(string)$r['staff_name']][] = $r;
        }
        return $idx;
    }

    /**
     * 匹配批次承运人（姓名文本快照 + 手机号消歧）。
     * @return array{staff_id:?int,staff_no:?string}
     */
    private function matchStaff(string $name, string $phone, array $index, array &$degraded, array &$detail): array
    {
        if ($name === '') return ['staff_id' => null, 'staff_no' => null];
        $cands = $index[$name] ?? [];
        if (!$cands) {
            V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.courier_unmatched', '批次承运人是历史文本快照，人员台账里找不到同名配送员（派单仍以批次为准）');
            return ['staff_id' => null, 'staff_no' => null];
        }
        $phone = trim($phone);
        foreach ($cands as $c) {
            if ($phone !== '' && (string)($c['mobile'] ?? '') === $phone) {
                return ['staff_id' => (int)$c['staff_id'], 'staff_no' => (string)($c['staff_no'] ?? '') ?: null];
            }
        }
        if (count($cands) === 1) {
            return ['staff_id' => (int)$cands[0]['staff_id'], 'staff_no' => (string)($cands[0]['staff_no'] ?? '') ?: null];
        }
        V6FulfillHelper::degrade($degraded, $detail, 'fulfill.batch.courier_ambiguous', '批次承运人姓名对应多名配送员且手机号无法消歧：已派人员只按姓名展示');
        return ['staff_id' => null, 'staff_no' => null];
    }

    /** 派单前 7 道闸门（与已上线 OpsStaffDispatchService 同口径；本接口独立实现，不依赖未修 bug 的旧服务） */
    private function assertStaffCanDeliver(array $staff, array $batch): void
    {
        $staffId = (int)($staff['staff_id'] ?? 0);
        if ((string)($staff['staff_type'] ?? '') !== 'courier') {
            throw new V6WriteException(422, 'STAFF_TYPE_INVALID', '该人员不是配送员，不能接配送任务', ['staff_id' => $staffId, 'staff_type' => (string)($staff['staff_type'] ?? '')]);
        }
        if ((string)($staff['owner_type'] ?? '') === 'merchant_self' && (string)($staff['audit_status'] ?? '') !== 'approved') {
            throw new V6WriteException(422, 'STAFF_NOT_APPROVED', '该配送员档案还未审批通过，不能派单', ['staff_id' => $staffId, 'audit_status' => (string)($staff['audit_status'] ?? '')]);
        }
        if ((int)($staff['status'] ?? 1) !== 1) {
            throw new V6WriteException(422, 'STAFF_DISABLED', '该配送员已停用，不能派单', ['staff_id' => $staffId]);
        }
        if ((int)($staff['on_duty'] ?? 0) !== 1) {
            throw new V6WriteException(422, 'OFF_DUTY', '该配送员当前不在岗，请先排班或在岗后再派', ['staff_id' => $staffId]);
        }
        $health = OpsStaffData::healthState($staff['health_cert_expire'] ?? null);
        if (($health['state'] ?? '') === 'expired') {
            throw new V6WriteException(422, 'HEALTH_CERT_EXPIRED', '该配送员健康证已过期，不能派单', ['staff_id' => $staffId, 'health_cert_expire' => V6FulfillHelper::str($staff['health_cert_expire'] ?? null)]);
        }
        $batchWeight = (float)($batch['total_weight_kg'] ?? 0);
        $capacity = (float)($staff['load_capacity'] ?? 0);
        if ($batchWeight > 0 && $capacity > 0 && $batchWeight > $capacity + 0.001) {
            throw new V6WriteException(422, 'LOAD_EXCEEDED', '本批总重 ' . number_format($batchWeight, 2, '.', '') . 'kg 超过该配送员额定载重 ' . number_format($capacity, 2, '.', '') . 'kg，请换人或拆批', [
                'batch_weight_kg' => $batchWeight,
                'load_capacity' => $capacity,
            ]);
        }
    }

    /** 批次是否为同一配送员（姓名 + 手机号双匹配；手机号为空时只认姓名，宁可报「不同」也不误判覆盖） */
    private function isSameCourier(array $batch, array $staff): bool
    {
        $batchName = trim((string)($batch['courier'] ?? ''));
        $staffName = trim((string)($staff['staff_name'] ?? ''));
        if ($batchName === '' || $batchName !== $staffName) return false;
        $batchPhone = trim((string)($batch['courier_phone'] ?? ''));
        $staffPhone = trim((string)($staff['mobile'] ?? ''));
        if ($batchPhone !== '' && $staffPhone !== '') return $batchPhone === $staffPhone;
        return true;
    }

    private function batchCourierSnapshot(array $batch): array
    {
        return [
            'batch_no' => (string)($batch['batch_no'] ?? ''),
            'status' => (string)($batch['status'] ?? ''),
            'status_text' => V6FulfillHelper::batchStatusText((string)($batch['status'] ?? '')),
            'courier' => trim((string)($batch['courier'] ?? '')),
            'courier_phone_masked' => V6FulfillHelper::maskPhone($batch['courier_phone'] ?? null),
            'courier_company' => (string)($batch['courier_company'] ?? ''),
            'vehicle' => (string)($batch['vehicle'] ?? ''),
        ];
    }

    private function staffSnapshot(array $staff): array
    {
        return [
            'staff_id' => (int)($staff['staff_id'] ?? 0),
            'staff_no' => (string)($staff['staff_no'] ?? ''),
            'name' => (string)($staff['staff_name'] ?? ''),
            'name_masked' => V6FulfillHelper::maskName($staff['staff_name'] ?? null),
            'phone_masked' => V6FulfillHelper::maskPhone($staff['mobile'] ?? null),
            'staff_type' => (string)($staff['staff_type'] ?? ''),
            'status_text' => ((int)($staff['status'] ?? 0) === 1 ? '在岗' : '停用'),
            'on_duty_text' => ((int)($staff['on_duty'] ?? 0) === 1 ? '在岗' : '不在岗'),
        ];
    }

    /** 订单展示状态：优先履约状态；未进入履约时按支付状态兜底 */
    private function orderDisplayStatus(array $order): string
    {
        $ls = trim((string)($order['logistics_status'] ?? ''));
        if ($ls !== '') return V6FulfillHelper::orderStatusText($ls);
        $st = (int)($order['status'] ?? 0);
        return self::ORDER_STATUS_TEXT[$st] ?? '未进入履约';
    }

    /** 地址到区/县：省+市+区（无匹配则截前 8 字，宁少不多） */
    private function regionOf(string $address): string
    {
        $addr = trim($address);
        if ($addr === '') return '';
        if (preg_match('/^(.*?(?:省|自治区|特别行政区))?(.*?(?:市|自治州|地区|盟))?(.*?(?:区|县|旗))/u', $addr, $m)) {
            $out = '';
            foreach ([1, 2, 3] as $i) {
                if (!empty($m[$i])) $out .= $m[$i];
            }
            if ($out !== '') return $out;
        }
        return mb_substr($addr, 0, 8);
    }

    /** 地址脱敏：只到区 + 详细地址隐藏 */
    private function maskAddress(string $address): string
    {
        $region = $this->regionOf($address);
        return $region === '' ? '' : $region . '（详细地址已隐藏）';
    }
}
