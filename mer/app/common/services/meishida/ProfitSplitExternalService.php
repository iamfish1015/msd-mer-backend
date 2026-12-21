<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润「对外合作线」· 引擎接入层（判定两条线 + 写 line_type）
// |
// | 文件：app/common/services/meishida/ProfitSplitExternalService.php
// | 版本：profit-external-20261221
// |
// | 做什么（只做「加」，不改既有联盟逻辑）：
// |   ① judgeOrder($orderId)：按老板三步优先级判定这一单走哪条线；
// |   ② splitExternal($grossCents, $rates)：对外合作线分账（平台 X / 商户 Y / 职人 Z，整数分闭合）；
// |   ③ applySnapshotLine($orderId)：把判定结果写进 eb_meishida_order_profit 的两个新列
// |      （line_type / external_bind_id）。**只 UPDATE 这两列**，不动既有任何列、不动既有分账代码。
// |
// | 判定优先级（老板 2026-12-21 22:4x 原文）：
// |   1) 买家绑定了商户（店铺码）        → 品牌联盟线 line_type=1（现有逻辑，本层只标记不重算）
// |   2) 买家没绑定 + 订单有外部职人推广 → 对外合作线 line_type=2（本层算平台/商户/职人）
// |   3) 都没有                          → 散客单 line_type=1（90/0/10，现有逻辑）
// |
// | 红线：
// |   · 缺表/查询异常一律「降级为未命中」，绝不抛错打断支付主链路；
// |   · applySnapshotLine 只在 order_profit 已有本单快照时 UPDATE，绝不 INSERT；
// |   · 开关 msd_profit_ext_enabled=0 时对外合作线整体不生效（新单全部回品牌联盟线）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\ProfitExternalConfig;
use app\common\repositories\meishida\ProfitExternalRepository;
use app\common\repositories\meishida\ProfitExternalRules;
use think\facade\Db;

class ProfitSplitExternalService
{
    /** 快照版本标识（便于对账“哪一版引擎算的”） */
    const VERSION = 'profit_external_20261221';
    const ENGINE = 'ProfitSplitExternalService';

    /** 订单表里承载「推广人 uid」的字段（CRMEB 标准字段；取不到就当没有推广） */
    const PROMOTER_FIELD = 'spread_uid';

    /** @var ProfitExternalRepository */
    private $repo;

    public function __construct(?ProfitExternalRepository $repo = null)
    {
        $this->repo = $repo ?: new ProfitExternalRepository();
    }

    /**
     * 判定一单走哪条线（不做任何写入）
     *
     * @param int        $orderId 订单ID
     * @param int|null   $promoterUidOverride 显式指定推广人（不传则读订单字段）
     * @return array 见 ProfitExternalRules::decide()，另加 order_id / deal_mer_id / promoter_uid / snapshot
     */
    public function judgeOrder(int $orderId, $promoterUidOverride = null): array
    {
        $order = $this->loadOrder($orderId);
        if (empty($order)) {
            return $this->unavailable($orderId, 'ORDER_NOT_FOUND', '订单不存在，无法判线');
        }
        $dealMerId = (int)($order['mer_id'] ?? 0);
        $buyerUid  = (int)($order['uid'] ?? 0);
        $now       = date('Y-m-d H:i:s');

        $bind = $this->buyerBind($buyerUid, $now);

        $promoterUid = $promoterUidOverride === null
            ? $this->promoterUidOf($order)
            : (int)$promoterUidOverride;

        $extBind = ($promoterUid > 0) ? $this->repo->findBind($dealMerId, $promoterUid) : null;

        $cfg = ProfitExternalConfig::get();
        $decided = ProfitExternalRules::decide([
            'order_mer_id'   => $dealMerId,
            'buyer_uid'      => $buyerUid,
            'bind_state'     => $bind['state'],
            'bind_mer_id'    => $bind['bind_mer_id'],
            'promoter_uid'   => $promoterUid,
            'bind'           => $extBind,
            'enabled'        => $cfg['enabled'],
            'now'            => $now,
            'range'          => $cfg['range'],
        ]);

        $decided['order_id']     = $orderId;
        $decided['deal_mer_id']  = $dealMerId;
        $decided['buyer_uid']    = $buyerUid;
        $decided['promoter_uid'] = $promoterUid;
        $decided['bind_state']   = $bind['state'];
        $decided['bind_mer_id']  = $bind['bind_mer_id'];
        $decided['snapshot'] = [
            'engine'      => self::ENGINE,
            'version'     => self::VERSION,
            'rule'        => 'profit_external_rules_v1',
            'config_source' => $cfg['source'],
            'range'       => $cfg['range'],
            'judged_at'   => $now,
            'upstream'    => '不改既有联盟逻辑：line_type=1 的分账仍由原有引擎计算',
        ];
        return $decided;
    }

    /**
     * 对外合作线分账（对外合作线专用；品牌联盟线请继续走既有引擎）
     * @return array{platform_cents:int,merchant_cents:int,staff_cents:int,total_cents:int,closed:bool,rates:array}
     */
    public function splitExternal(int $grossCents, array $rates): array
    {
        return ProfitExternalRules::splitCents(
            $grossCents,
            (float)($rates['platform'] ?? 0),
            (float)($rates['merchant'] ?? 0),
            (float)($rates['staff'] ?? 0)
        );
    }

    /**
     * 引擎收口：判定 + 写 order_profit.line_type / external_bind_id
     * 幂等：同一单多次调用结果一致；只在已有快照行上 UPDATE。
     *
     * @param int  $orderId
     * @param bool $dryRun true=只判定不写
     * @return array{order_id:int,written:bool,error?:string,judge:array}
     */
    public function applySnapshotLine(int $orderId, bool $dryRun = false): array
    {
        $judge = $this->judgeOrder($orderId);
        if (!empty($judge['unavailable'])) {
            return ['order_id' => $orderId, 'written' => false, 'error' => (string)($judge['reason'] ?? ''), 'judge' => $judge];
        }
        if ($dryRun) {
            return ['order_id' => $orderId, 'written' => false, 'dry_run' => true, 'judge' => $judge];
        }
        try {
            if (!$this->columnReady()) {
                return ['order_id' => $orderId, 'written' => false, 'error' => 'order_profit.line_type 列未部署（先跑 DDL）', 'judge' => $judge];
            }
            $affected = Db::name('meishida_order_profit')
                ->where('biz_key', 'o:' . $orderId)
                ->update([
                    'line_type'        => (int)$judge['line_type'],
                    'external_bind_id' => $judge['line_type'] === ProfitExternalRules::LINE_EXTERNAL
                        ? (int)$judge['external_bind_id'] : null,
                ]);
            return ['order_id' => $orderId, 'written' => $affected > 0, 'judge' => $judge];
        } catch (\Throwable $e) {
            // 旁路失败不打断主链路（支付/结算继续）；错误上抛给调用方记录
            return ['order_id' => $orderId, 'written' => false, 'error' => $e->getMessage(), 'judge' => $judge];
        }
    }

    /**
     * 批量回填：给历史已支付但 line_type 还没写的订单补标记（幂等、可重跑、默认 dry_run）
     * @return array{scanned:int,external:int,brand:int,written:int,dry_run:bool,samples:array}
     */
    public function backfill(int $limit = 200, bool $dryRun = true): array
    {
        $result = ['scanned' => 0, 'external' => 0, 'brand' => 0, 'written' => 0, 'dry_run' => $dryRun, 'samples' => [], 'errors' => []];
        $limit = max(1, min(2000, $limit));
        $rows = [];
        try {
            $rows = Db::name('meishida_order_profit')->field('order_id')->order('order_id', 'asc')->limit($limit)->select()->toArray();
        } catch (\Throwable $e) {
            $result['errors'][] = $e->getMessage();
            return $result;
        }
        foreach ($rows as $r) {
            $oid = (int)($r['order_id'] ?? 0);
            if ($oid <= 0) continue;
            $result['scanned']++;
            $one = $this->applySnapshotLine($oid, $dryRun);
            $judge = (array)($one['judge'] ?? []);
            if (($judge['line_type'] ?? 0) === ProfitExternalRules::LINE_EXTERNAL) {
                $result['external']++;
            } else {
                $result['brand']++;
            }
            if (!empty($one['written'])) $result['written']++;
            if (count($result['samples']) < 5) $result['samples'][] = $one;
        }
        return $result;
    }

    // ==================================================================
    // 数据读取（全部容错）
    // ==================================================================

    public function loadOrder(int $orderId): array
    {
        if ($orderId <= 0) return [];
        try {
            $row = Db::name('store_order')->where('order_id', $orderId)->find();
            return $row ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 买家店铺码绑定状态（表由 S3 店铺码链路维护；表不存在 = 未绑定，不报错）
     * @return array{state:string,bind_mer_id:int}
     */
    public function buyerBind(int $buyerUid, string $now): array
    {
        if ($buyerUid <= 0) {
            return ['state' => 'none', 'bind_mer_id' => 0];
        }
        $row = null;
        try {
            $row = Db::name('meishida_profit_shop_bind')->where('buyer_uid', $buyerUid)->find();
        } catch (\Throwable $e) {
            $row = null;
        }
        if (!$row) {
            return ['state' => 'none', 'bind_mer_id' => 0];
        }
        $bindMerId = (int)($row['bind_mer_id'] ?? 0);
        if ((int)($row['status'] ?? 0) !== 1) {
            return ['state' => 'invalid', 'bind_mer_id' => $bindMerId];
        }
        $expiredAt = trim((string)($row['expired_at'] ?? ''));
        if ($expiredAt !== '' && strtotime($expiredAt) <= strtotime($now)) {
            return ['state' => 'expired', 'bind_mer_id' => $bindMerId];
        }
        return ['state' => 'active', 'bind_mer_id' => $bindMerId];
    }

    /** 订单上的推广人 uid（读不到 = 0） */
    public function promoterUidOf(array $order): int
    {
        $v = $order[self::PROMOTER_FIELD] ?? 0;
        return is_numeric($v) ? (int)$v : 0;
    }

    /** order_profit 是否已有 line_type 列（DDL 没跑 → false，不抛错） */
    public function columnReady(): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            Db::name('meishida_order_profit')->limit(1)->find();
            $fields = Db::name('meishida_order_profit')->getTableFields();
            $ready = is_array($fields) && in_array('line_type', $fields, true);
        } catch (\Throwable $e) {
            $ready = false;
        }
        return $ready;
    }

    private function unavailable(int $orderId, string $code, string $reason): array
    {
        return [
            'unavailable'      => true,
            'order_id'         => $orderId,
            'line_type'        => ProfitExternalRules::LINE_BRAND,
            'line_text'        => ProfitExternalRules::LINE_TEXT[ProfitExternalRules::LINE_BRAND],
            'line_scene'       => ProfitExternalRules::SCENE_NATURAL,
            'branch'           => $code,
            'reason'           => $reason,
            'rates'            => null,
            'external_bind_id' => 0,
            'degraded'         => [$code],
            'hard_degraded'    => [],
            'promoter_uid'     => 0,
            'snapshot'         => ['engine' => self::ENGINE, 'version' => self::VERSION],
        ];
    }
}
