<?php
// +----------------------------------------------------------------------
// | 每食达 B3：节点流水仓库（append-only；uk_order_node 幂等）
// | OWNER: b3-be-flow-a（实现）；b3-be-flow-b 直接调用
// | 表：eb_msd_logistics_node
// | 幂等语义：add() 捕获 uk_order_node(advance_key) 1062 → 返回已存在行 alreadyDone=true（200），不抛异常。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use think\facade\Db;

class LogisticsNodeRepository
{
    const TABLE = 'msd_logistics_node';

    /** 节点顺序（10/20/30/40/60/70/90） */
    const NODE_SEQ = [
        'order_printed' => 10,
        'wh_received' => 20,
        'sorted' => 30,
        'handed_over' => 40,
        'delivered' => 60,
        'signed' => 70,
        'exception' => 90,
    ];

    /** 节点中文文案 */
    const NODE_TEXT = [
        'order_printed' => '商户已打单',
        'wh_received' => '冷库已收货',
        'sorted' => '已分拣',
        'handed_over' => '已交邮政',
        'delivered' => '已送达',
        'signed' => '已签收',
        'exception' => '异常',
    ];

    /** 节点顺序值 */
    public static function seqFor(string $node): int
    {
        return self::NODE_SEQ[$node] ?? 0;
    }

    public static function textFor(string $node): string
    {
        return self::NODE_TEXT[$node] ?? $node;
    }

    /**
     * 追加节点（幂等）
     * @param array $data 需含 order_sn/node；op 默认 advance；可选 order_id/logistics_no/batch_no/tag_no/node_seq/
     *                    operator_uid/operator_no/operator_name/operator_role/operator_org/scanned_at/temp_c/temp_ok/
     *                    qty_expected/qty_actual/location_lat/location_lng/payload_json/idempotency_key/source 等
     * @return array{nodeId:int,nodeId_new:bool,alreadyDone:bool,node:string,orderSn:string}
     */
    public function add(array $data): array
    {
        $now = date('Y-m-d H:i:s');
        $orderSn = trim((string)($data['order_sn'] ?? ''));
        $node = trim((string)($data['node'] ?? ''));
        if ($orderSn === '' || $node === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '节点流水缺少 order_sn / node');
        }
        $op = (string)($data['op'] ?? 'advance');
        $payload = $data['payload_json'] ?? ($data['payload'] ?? null);
        if (is_array($payload)) {
            $payload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $row = [
            'order_id' => (int)($data['order_id'] ?? 0),
            'order_sn' => $orderSn,
            'logistics_no' => mb_substr((string)($data['logistics_no'] ?? ''), 0, 32),
            'batch_no' => mb_substr((string)($data['batch_no'] ?? ''), 0, 32),
            'tag_no' => mb_substr((string)($data['tag_no'] ?? ''), 0, 40),
            'node' => $node,
            'node_seq' => (int)($data['node_seq'] ?? self::seqFor($node)),
            'op' => $op,
            'operator_uid' => (int)($data['operator_uid'] ?? 0),
            'operator_no' => mb_substr((string)($data['operator_no'] ?? ''), 0, 32),
            'operator_name' => mb_substr((string)($data['operator_name'] ?? ''), 0, 50),
            'operator_role' => mb_substr((string)($data['operator_role'] ?? ''), 0, 16),
            'operator_org' => mb_substr((string)($data['operator_org'] ?? ''), 0, 64),
            'scanned_at' => (string)($data['scanned_at'] ?? $now),
            'reported_at' => (string)($data['reported_at'] ?? $now),
            'source' => (string)($data['source'] ?? 'scan'),
            'temp_c' => (isset($data['temp_c']) && $data['temp_c'] !== null && $data['temp_c'] !== '') ? round((float)$data['temp_c'], 2) : null,
            'temp_ok' => (isset($data['temp_ok']) && $data['temp_ok'] !== null && $data['temp_ok'] !== '') ? ((int)$data['temp_ok'] ? 1 : 0) : null,
            'qty_expected' => max(0, (int)($data['qty_expected'] ?? 0)),
            'qty_actual' => max(0, (int)($data['qty_actual'] ?? 0)),
            'location_lat' => $data['location_lat'] ?? null,
            'location_lng' => $data['location_lng'] ?? null,
            'photo_count' => max(0, (int)($data['photo_count'] ?? 0)),
            'payload_json' => is_string($payload) ? $payload : null,
            'idempotency_key' => mb_substr((string)($data['idempotency_key'] ?? ''), 0, 64),
            'client_id' => mb_substr((string)($data['client_id'] ?? ''), 0, 64),
            'app_version' => mb_substr((string)($data['app_version'] ?? ''), 0, 16),
            'create_time' => $now,
        ];
        try {
            $id = (int)Db::name(self::TABLE)->insertGetId($row);
            return ['nodeId' => $id, 'nodeId_new' => true, 'alreadyDone' => false, 'node' => $node, 'orderSn' => $orderSn];
        } catch (\Throwable $e) {
            // 前进节点唯一键冲突（并发/重扫）→ 幂等返回已存在行
            if ($this->isDuplicate($e) && $op === 'advance' && $node !== 'exception') {
                $exist = $this->findByOrderNode($orderSn, $node);
                if (!$exist) {
                    // 并发事务下：本事务若已建立旧快照，普通 SELECT 可能看不到对方刚提交的行；
                    // 用当前读（FOR UPDATE）再取一次，避免 1062 冒泡成 503（T1 F-01）。
                    try {
                        $exist = Db::name(self::TABLE)->where('order_sn', $orderSn)
                            ->where('node', $node)->where('op', 'advance')
                            ->order('node_id asc')->lock(true)->find() ?: null;
                    } catch (\Throwable $ignore) {
                        $exist = null;
                    }
                }
                if ($exist) {
                    return [
                        'nodeId' => (int)$exist['node_id'],
                        'nodeId_new' => false,
                        'alreadyDone' => true,
                        'node' => $node,
                        'orderSn' => $orderSn,
                    ];
                }
            }
            throw $e;
        }
    }

    /** 某订单某前进节点是否已存在（op=advance, node != exception）@return bool */
    public function exists(string $orderSn, string $node): bool
    {
        return $this->findByOrderNode($orderSn, $node) !== null;
    }

    /** 订单节点时间线（按 scanned_at/node_id 升序）@return array */
    public function timeline(string $orderSn, ?string $op = null): array
    {
        $q = Db::name(self::TABLE)->where('order_sn', $orderSn);
        if ($op !== null && $op !== '') $q->where('op', $op);
        return $q->order('scanned_at asc, node_id asc')->select()->toArray();
    }

    /** 最新节点 @return array|null */
    public function latest(string $orderSn): ?array
    {
        $row = Db::name(self::TABLE)->where('order_sn', $orderSn)
            ->order('node_id desc')->find();
        return $row ?: null;
    }

    /** 按订单+节点查一行（只查前进节点；exception 亦可返回最早一条）@return array|null */
    public function findByOrderNode(string $orderSn, string $node): ?array
    {
        $row = Db::name(self::TABLE)->where('order_sn', $orderSn)
            ->where('node', $node)
            ->where('op', 'advance')
            ->order('node_id asc')->find();
        return $row ?: null;
    }

    private function isDuplicate(\Throwable $e): bool
    {
        $msg = (string)$e->getMessage();
        if (strpos($msg, 'Duplicate entry') !== false || strpos($msg, '1062') !== false) return true;
        $code = (int)$e->getCode();
        return $code === 23000 || $code === 1062;
    }
}
