<?php
// +----------------------------------------------------------------------
// | 每食达：微信 B2b 支付每日自动对账（批次/差异落表 + 后台查询）
// +----------------------------------------------------------------------
// | 表（DDL 草案 backend/install/msd_pay_recon_20261213.sql）：
// |   eb_meishida_pay_recon_batch  对账批次（按账单日唯一，重复跑覆盖同一批）
// |   eb_meishida_pay_recon_diff   对账差异明细（按 批次+类型+单号 唯一，重跑覆盖）
// |
// | 写入：app/common/services/pay/B2bBillService::reconcile()（CLI msd:pay-recon / 手动触发）
// | 读取：平台后台 /sys/meishida/pay-recon/{batches,diffs}；
// |       MeishidaPayAlertRepository::reconSummary() 也直接读本表 status=0 的差异数
// |
// | 兼容策略：DDL 未执行时 ready()=false，所有写入返回 saved=false、查询返回空，
// |          不抛异常、不影响既有支付链路与后台其它页面。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\facade\Log;

class MeishidaPayReconRepository
{
    const BATCH_TABLE = 'meishida_pay_recon_batch';
    const DIFF_TABLE = 'meishida_pay_recon_diff';

    /** 批次状态 */
    const BATCH_RUNNING = 0;   // 处理中（异常中断会残留，按 update_time 判断）
    const BATCH_OK = 1;        // 账单级对账成功
    const BATCH_NO_BILL = 2;   // 微信侧无账单（9403201：当日无交易或 T+1 尚未生成）
    const BATCH_FAIL = 3;      // 对账失败（下载/解析/落库异常）
    const BATCH_FALLBACK = 4;  // 兜底对账（账单不可用时按 getorder 逐笔，无法枚举漏单）

    const BATCH_STATUS_TEXT = [
        self::BATCH_RUNNING => '处理中',
        self::BATCH_OK => '成功',
        self::BATCH_NO_BILL => '无账单',
        self::BATCH_FAIL => '失败',
        self::BATCH_FALLBACK => '兜底对账',
    ];

    /** @var bool|null 表是否就绪（请求内缓存） */
    private $tableReady = null;

    // =====================================================================
    // 基础
    // =====================================================================

    /** 对账表是否就绪（DDL 未执行时优雅降级） */
    public function ready(): bool
    {
        if ($this->tableReady !== null) {
            return $this->tableReady;
        }
        try {
            Db::name(self::BATCH_TABLE)->limit(1)->count();
            Db::name(self::DIFF_TABLE)->limit(1)->count();
            $this->tableReady = true;
        } catch (\Throwable $e) {
            $this->tableReady = false;
        }
        return $this->tableReady;
    }

    // =====================================================================
    // 写入：批次 + 差异（幂等：同一账单日一批，重跑先删旧差异再写新差异）
    // =====================================================================

    /**
     * 保存一次对账结果。dry_run=true 时只返回将要写入的摘要，不落库。
     *
     * @param array $batch 批次字段（bill_date 必填）
     * @param array $diffs 差异行（每行需含 diff_type/out_trade_no）
     * @param bool $dryRun
     * @return array{saved:bool,batch_id:int,reason:string,diff_count:int}
     */
    public function saveBatch(array $batch, array $diffs, bool $dryRun = false): array
    {
        $diffCount = count($diffs);
        if ($dryRun) {
            return ['saved' => false, 'batch_id' => 0, 'reason' => 'dry_run', 'diff_count' => $diffCount];
        }
        if (!$this->ready()) {
            return ['saved' => false, 'batch_id' => 0, 'reason' => 'table_not_ready', 'diff_count' => $diffCount];
        }
        $billDate = (string)($batch['bill_date'] ?? '');
        if ($billDate === '') {
            return ['saved' => false, 'batch_id' => 0, 'reason' => 'bill_date_empty', 'diff_count' => $diffCount];
        }
        $now = date('Y-m-d H:i:s');
        $row = $this->filterBatchFields($batch);
        $row['update_time'] = $now;

        try {
            $batchId = Db::transaction(function () use ($billDate, $row, $diffs, $now) {
                $exist = Db::name(self::BATCH_TABLE)->where('bill_date', $billDate)->find();
                if ($exist) {
                    $batchId = (int)$exist['batch_id'];
                    Db::name(self::BATCH_TABLE)->where('batch_id', $batchId)->update($row);
                    // 幂等：同批次旧差异全部清空后重写
                    Db::name(self::DIFF_TABLE)->where('batch_id', $batchId)->delete();
                } else {
                    $row['create_time'] = $now;
                    $batchId = (int)Db::name(self::BATCH_TABLE)->insertGetId($row);
                }
                foreach (array_chunk($diffs, 200) as $chunk) {
                    $insert = [];
                    foreach ($chunk as $d) {
                        $insert[] = $this->filterDiffFields($d, $batchId, $billDate, $now);
                    }
                    if ($insert) {
                        Db::name(self::DIFF_TABLE)->insertAll($insert);
                    }
                }
                return $batchId;
            });
            return ['saved' => true, 'batch_id' => $batchId, 'reason' => '', 'diff_count' => $diffCount];
        } catch (\Throwable $e) {
            Log::error('[msd:pay-recon] saveBatch fail date=' . $billDate . ' err=' . $e->getMessage());
            return ['saved' => false, 'batch_id' => 0, 'reason' => 'save_fail:' . $e->getMessage(), 'diff_count' => $diffCount];
        }
    }

    /** 批次字段白名单（只写入表内字段，避免多余字段报错） */
    private function filterBatchFields(array $batch): array
    {
        $allow = [
            'bill_date', 'source', 'status', 'bill_hash', 'bill_file', 'bill_url', 'bill_meta',
            'wx_count', 'wx_amount', 'local_count', 'local_amount', 'diff_count', 'fund_diff_count',
            'missing_local', 'fake_paid', 'amount_mismatch', 'time_skew', 'notify_lost',
            'errcode', 'errmsg', 'started_at', 'finished_at', 'create_time',
        ];
        $out = [];
        foreach ($allow as $k) {
            if (array_key_exists($k, $batch)) {
                $out[$k] = $batch[$k];
            }
        }
        return $out;
    }

    /** 差异字段白名单 + 补齐批次关联字段 */
    private function filterDiffFields(array $d, int $batchId, string $billDate, string $now): array
    {
        $allow = [
            'diff_type', 'fund_flag', 'out_trade_no', 'wx_transaction_id', 'local_transaction_id',
            'local_order_id', 'local_group_order_id', 'mer_id',
            'local_amount', 'wx_amount', 'local_pay_time', 'wx_pay_time', 'time_delta_seconds',
            'status', 'evidence', 'remark',
        ];
        $out = ['batch_id' => $batchId, 'bill_date' => $billDate, 'create_time' => $now, 'update_time' => $now];
        foreach ($allow as $k) {
            if (array_key_exists($k, $d)) {
                $out[$k] = $d[$k];
            }
        }
        return $out;
    }

    /** 按账单日取批次（后台详情/手工复核用） */
    public function batchByDate(string $billDate): ?array
    {
        if (!$this->ready()) {
            return null;
        }
        try {
            $row = Db::name(self::BATCH_TABLE)->where('bill_date', $billDate)->find();
            return $row ? $this->formatBatch($row) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // =====================================================================
    // 读取：后台列表
    // =====================================================================

    /** 批次列表（日期区间 + 状态 + 来源筛选） */
    public function batchList(array $where, int $page, int $limit): array
    {
        $empty = ['count' => 0, 'list' => [], 'ready' => false, 'note' => '对账表未部署（先执行 install/msd_pay_recon_20261213.sql）'];
        if (!$this->ready()) {
            return $empty;
        }
        try {
            $q = $this->batchQuery($where);
            $count = (int)$q->count();
            $rows = $this->batchQuery($where)
                ->order('bill_date DESC')
                ->page(max(1, $page), max(1, $limit))
                ->select()->toArray();
            $list = [];
            foreach ($rows as $r) {
                $list[] = $this->formatBatch($r);
            }
            return ['count' => $count, 'list' => $list, 'ready' => true, 'note' => ''];
        } catch (\Throwable $e) {
            Log::error('[msd:pay-recon] batchList fail: ' . $e->getMessage());
            return ['count' => 0, 'list' => [], 'ready' => true, 'note' => '查询失败：' . $e->getMessage()];
        }
    }

    /** 差异列表（批次/账单日/类型/处理状态 + 分页 + 分类汇总） */
    public function diffList(array $where, int $page, int $limit): array
    {
        $summary = [
            'pending' => 0, 'handled' => 0, 'explained' => 0, 'total' => 0,
            'missing_local' => 0, 'fake_paid' => 0, 'amount_mismatch' => 0, 'time_skew' => 0, 'notify_lost' => 0,
        ];
        if (!$this->ready()) {
            return ['count' => 0, 'list' => [], 'summary' => $summary, 'ready' => false, 'note' => '对账表未部署（先执行 install/msd_pay_recon_20261213.sql）'];
        }
        try {
            $count = (int)$this->diffQuery($where)->count();
            $rows = $this->diffQuery($where)
                ->order('status ASC')
                ->order('diff_id DESC')
                ->page(max(1, $page), max(1, $limit))
                ->select()->toArray();
            $list = [];
            foreach ($rows as $r) {
                $list[] = $this->formatDiff($r);
            }
            $agg = $this->diffQuery($where)
                ->field('status, diff_type, COUNT(*) AS c')
                ->group('status, diff_type')
                ->select()->toArray();
            foreach ($agg as $a) {
                $c = (int)$a['c'];
                $summary['total'] += $c;
                if ((int)$a['status'] === 0) $summary['pending'] += $c;
                if ((int)$a['status'] === 1) $summary['handled'] += $c;
                if ((int)$a['status'] === 2) $summary['explained'] += $c;
                $t = (string)$a['diff_type'];
                if (array_key_exists($t, $summary)) $summary[$t] += $c;
            }
            return ['count' => $count, 'list' => $list, 'summary' => $summary, 'ready' => true, 'note' => ''];
        } catch (\Throwable $e) {
            Log::error('[msd:pay-recon] diffList fail: ' . $e->getMessage());
            return ['count' => 0, 'list' => [], 'summary' => $summary, 'ready' => true, 'note' => '查询失败：' . $e->getMessage()];
        }
    }

    /** 批次查询构造器（每次新建，避免 count/list 复用同一 Query） */
    private function batchQuery(array $where)
    {
        $q = Db::name(self::BATCH_TABLE);
        $status = $where['status'] ?? '';
        if ($status !== '' && $status !== null) {
            $q->where('status', (int)$status);
        }
        $source = trim((string)($where['source'] ?? ''));
        if ($source !== '') {
            $q->where('source', $source);
        }
        $start = trim((string)($where['start_date'] ?? ''));
        if ($start !== '') {
            $q->where('bill_date', '>=', $start);
        }
        $end = trim((string)($where['end_date'] ?? ''));
        if ($end !== '') {
            $q->where('bill_date', '<=', $end);
        }
        return $q;
    }

    /** 差异查询构造器 */
    private function diffQuery(array $where)
    {
        $q = Db::name(self::DIFF_TABLE);
        $batchId = (int)($where['batch_id'] ?? 0);
        if ($batchId > 0) {
            $q->where('batch_id', $batchId);
        }
        $billDate = trim((string)($where['bill_date'] ?? ''));
        if ($billDate !== '') {
            $q->where('bill_date', $billDate);
        }
        $status = $where['status'] ?? '';
        if ($status !== '' && $status !== null) {
            $q->where('status', (int)$status);
        }
        $type = trim((string)($where['diff_type'] ?? ''));
        if ($type !== '') {
            $q->where('diff_type', $type);
        }
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $q->whereLike('out_trade_no', '%' . $keyword . '%');
        }
        return $q;
    }

    // =====================================================================
    // 格式化（后台展示文案）
    // =====================================================================

    private function formatBatch(array $r): array
    {
        $r['batch_id'] = (int)$r['batch_id'];
        $r['status'] = (int)$r['status'];
        $r['status_text'] = self::BATCH_STATUS_TEXT[$r['status']] ?? '未知';
        foreach (['wx_count', 'local_count', 'diff_count', 'fund_diff_count', 'missing_local',
                  'fake_paid', 'amount_mismatch', 'time_skew', 'notify_lost', 'errcode'] as $k) {
            $r[$k] = (int)($r[$k] ?? 0);
        }
        foreach (['wx_amount', 'local_amount'] as $k) {
            $r[$k] = number_format((float)($r[$k] ?? 0), 2, '.', '');
        }
        return $r;
    }

    private function formatDiff(array $r): array
    {
        $r['diff_id'] = (int)$r['diff_id'];
        $r['batch_id'] = (int)$r['batch_id'];
        $r['status'] = (int)$r['status'];
        $r['fund_flag'] = (int)$r['fund_flag'];
        $r['local_order_id'] = (int)($r['local_order_id'] ?? 0);
        $r['local_group_order_id'] = (int)($r['local_group_order_id'] ?? 0);
        $r['mer_id'] = (int)($r['mer_id'] ?? 0);
        $r['time_delta_seconds'] = (int)($r['time_delta_seconds'] ?? 0);
        foreach (['local_amount', 'wx_amount'] as $k) {
            $r[$k] = number_format((float)($r[$k] ?? 0), 2, '.', '');
        }
        $text = [
            0 => '待处理',
            1 => '已处理',
            2 => '已说明（非资金差异）',
        ];
        $r['status_text'] = $text[$r['status']] ?? '未知';
        $r['fund_text'] = $r['fund_flag'] === 1 ? '资金差异' : '说明性差异';
        return $r;
    }
}
