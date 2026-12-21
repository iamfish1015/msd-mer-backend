<?php
// +----------------------------------------------------------------------
// | 每食达：微信 B2b（门店助手）交易账单下载 + 每日自动对账服务
// +----------------------------------------------------------------------
// | 数据流：
// |   1) download($date)  → /retail/B2b/downloadbill 取账单链接（T+1 10:00 后生成），
// |      下载 gzip/csv 原文（sha256 落 runtime/msd_pay_recon/），解析出交易明细；
// |   2) reconcile($date) → 与本地 eb_store_group_order（+ eb_store_order 交易号/商户）
// |      比对，产出差异并落 eb_meishida_pay_recon_{batch,diff}（幂等：同账单日一批，
// |      重跑覆盖）；差异 >0 时写 eb_meishida_pay_alert（复用 agent-146 告警表）。
// |   3) 账单不可用（9403201 无账单/T+1 未生成）时，可用 --source=fallback 按
// |      /retail/B2b/getorder 逐笔兜底：能发现「本地有、微信无」与金额/时间差异，
// |      但**无法枚举「微信有、本地无」漏单**（B2b 无列表接口，全量口径只有 downloadbill）。
// |
// | 对账口径（对齐 _tmp/role-audit/支付对账-20261213.md）：
// |   missing_local   微信有、本地无（漏单，资金差异）
// |   notify_lost     微信已支付、本地未置已支付/已取消（回调丢失，资金差异）
// |   fake_paid       本地 paid=1、微信账单无（虚假/测试支付，资金差异）
// |   amount_mismatch 两侧金额不一致（资金差异）
// |   time_skew       两侧支付时间差 > 容忍阈值（默认 300s，非资金差异，默认标已说明）
// |
// | 安全：只读查询微信账单/订单与本地订单；落表只在 CLI/后台显式触发时发生，
// |       dry_run 不写任何表；日志不输出 AppKey/access_token/完整账单原文。
// +----------------------------------------------------------------------

namespace app\common\services\pay;

use app\common\repositories\meishida\MeishidaPayAlertRepository;
use app\common\repositories\meishida\MeishidaPayReconRepository;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class B2bBillService
{
    /** B2b 订单不存在（账单未生成/当日无交易均返回该码） */
    const B2B_ERR_BILL_NOT_EXIST = 9403201;

    /** 差异类型 */
    const DIFF_MISSING_LOCAL = 'missing_local';   // 微信有、本地无（漏单）
    const DIFF_NOTIFY_LOST = 'notify_lost';       // 微信已支付、本地未入账（回调丢失）
    const DIFF_FAKE_PAID = 'fake_paid';           // 本地 paid=1、微信无（假支付）
    const DIFF_AMOUNT_MISMATCH = 'amount_mismatch'; // 金额不一致
    const DIFF_TIME_SKEW = 'time_skew';           // 支付时间差（非资金差异）

    const DIFF_TEXT = [
        self::DIFF_MISSING_LOCAL => '漏单（微信有本地无）',
        self::DIFF_NOTIFY_LOST => '回调丢失（微信已支付本地未入账）',
        self::DIFF_FAKE_PAID => '假支付（本地已付微信无）',
        self::DIFF_AMOUNT_MISMATCH => '金额不一致',
        self::DIFF_TIME_SKEW => '支付时间不一致',
    ];

    /** 资金差异类型（会触发告警；time_skew 仅说明性） */
    const FUND_DIFF_TYPES = [
        self::DIFF_MISSING_LOCAL,
        self::DIFF_NOTIFY_LOST,
        self::DIFF_FAKE_PAID,
        self::DIFF_AMOUNT_MISMATCH,
    ];

    /** 差异处理状态（与 DDL 注释一致） */
    const DIFF_STATUS_PENDING = 0;   // 待处理
    const DIFF_STATUS_HANDLED = 1;   // 已处理
    const DIFF_STATUS_EXPLAINED = 2; // 已说明（非资金差异）

    /** 微信系支付方式（StoreOrderRepository::PAY_TYPE） */
    const WECHAT_PAY_TYPES = [1, 2, 3, 6, 8];

    /** 支付时间差容忍阈值（秒）：审计实测 990927 回调延迟 244s，5 分钟内不算差异 */
    const DEFAULT_TIME_TOLERANCE = 300;

    /** getorder 中视为「已支付」的 pay_status */
    const WX_PAID_STATUS = ['ORDER_PAY_SUCC', 'ORDER_REFUND_PROCESSING', 'ORDER_REFUND'];

    /** 账单中视为交易成功的状态文案（大小写不敏感） */
    const WX_SUCCESS_WORDS = ['SUCCESS', '支付成功', '交易成功', '已支付', '成功', 'ORDER_PAY_SUCC'];

    /** @var MeishidaPayReconRepository|null 延迟注入（纯解析方法不依赖容器） */
    private $repo = null;

    /** @var MeishidaPayAlertRepository|false|null false=类不可用（依赖批次未部署） */
    private $alertRepo = null;

    /** @var B2bPayService|null */
    private $b2b = null;

    // =====================================================================
    // 对外：账单日期 / 下载 / 解析
    // =====================================================================

    /**
     * 归一化账单日：接受 YYYY-MM-DD / YYYYMMDD，返回 Y-m-d（CST 自然日）
     * @throws ValidateException
     */
    public function normalizeDate(string $date): string
    {
        $date = trim($date);
        if (preg_match('/^\d{8}$/', $date)) {
            $date = substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2);
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new ValidateException('账单日期非法，应为 YYYY-MM-DD 或 YYYYMMDD');
        }
        return $date;
    }

    /** Y-m-d → YYYYMMDD（微信账单接口入参） */
    public function billDateYmd(string $date): string
    {
        return str_replace('-', '', $this->normalizeDate($date));
    }

    /**
     * 下载并解析指定账单日账单。
     *
     * @param string $date YYYY-MM-DD / YYYYMMDD
     * @return array{
     *   ok:bool,state:string,errcode:int,errmsg:string,
     *   date:string,section:string,url:string,file:string,hash:string,
     *   rows:array,row_count:int,meta:array,warnings:array
     * } state: ready 账单就绪 / no_bill 无账单（9403201） / error 失败
     */
    public function download(string $date): array
    {
        $date = $this->normalizeDate($date);
        $ymd = str_replace('-', '', $date);
        $out = [
            'ok' => false, 'state' => 'error', 'errcode' => -1, 'errmsg' => '',
            'date' => $date, 'section' => '', 'url' => '', 'file' => '', 'hash' => '',
            'rows' => [], 'row_count' => 0, 'meta' => [], 'warnings' => [],
        ];
        try {
            $res = $this->b2b()->downloadBill($ymd);
        } catch (\Throwable $e) {
            $out['errmsg'] = '调用 downloadbill 失败：' . $e->getMessage();
            Log::error('[msd:pay-recon] downloadbill exception date=' . $date . ' err=' . $e->getMessage());
            return $out;
        }
        $errcode = (int)($res['errcode'] ?? -1);
        $errmsg = (string)($res['errmsg'] ?? '');
        if (empty($res['ok'])) {
            $out['errcode'] = $errcode;
            $out['errmsg'] = $errmsg;
            if ($errcode === self::B2B_ERR_BILL_NOT_EXIST) {
                $out['state'] = 'no_bill';
                $out['errcode'] = $errcode;
                $out['errmsg'] = '账单不存在（当日无交易或 T+1 未生成）：' . $errmsg;
                Log::info('[msd:pay-recon] no bill date=' . $date . ' errmsg=' . $errmsg);
            } else {
                Log::error('[msd:pay-recon] downloadbill fail date=' . $date . ' errcode=' . $errcode . ' errmsg=' . $errmsg);
            }
            return $out;
        }

        $urls = $this->extractBillUrls(is_array($res['data'] ?? null) ? $res['data'] : []);
        if (empty($urls)) {
            $out['errcode'] = 0;
            $out['errmsg'] = 'downloadbill 返回成功但未取到账单下载链接';
            Log::error('[msd:pay-recon] bill urls empty date=' . $date . ' keys=' . implode(',', array_keys((array)($res['data'] ?? []))));
            return $out;
        }

        // 交易账单优先 success（成功交易），退化为 all（全部订单账单，过滤未成功行）
        $sections = array_values(array_intersect(['success', 'all'], array_keys($urls)));
        if (empty($sections)) {
            $sections = array_keys($urls);
        }
        $lastErr = '';
        foreach ($sections as $section) {
            $url = (string)$urls[$section];
            $fetch = $this->httpGet($url);
            if ($fetch['code'] < 200 || $fetch['code'] >= 300 || $fetch['body'] === '') {
                $lastErr = $section . ' 下载失败 http=' . $fetch['code'] . ' errno=' . $fetch['errno'] . ' ' . $fetch['error'];
                Log::warning('[msd:pay-recon] bill fetch fail date=' . $date . ' ' . $lastErr);
                continue;
            }
            $hash = hash('sha256', $fetch['body']);
            $file = $this->saveBillFile($date, $section, $fetch['body']);
            try {
                $parsed = $this->parseBillContent($fetch['body'], $section);
            } catch (\Throwable $e) {
                $lastErr = $section . ' 解析失败：' . $e->getMessage();
                Log::error('[msd:pay-recon] bill parse fail date=' . $date . ' ' . $lastErr);
                continue;
            }
            $parsed['meta']['section'] = $section;
            $parsed['meta']['source'] = 'downloadbill';
            return [
                'ok' => true, 'state' => 'ready', 'errcode' => 0, 'errmsg' => '',
                'date' => $date, 'section' => $section, 'url' => $url, 'file' => $file, 'hash' => $hash,
                'rows' => $parsed['rows'], 'row_count' => count($parsed['rows']),
                'meta' => $parsed['meta'], 'warnings' => $parsed['warnings'],
            ];
        }
        $out['errcode'] = 0;
        $out['errmsg'] = '账单链接已取到但下载/解析全部失败：' . $lastErr;
        Log::error('[msd:pay-recon] bill unavailable date=' . $date . ' ' . $lastErr);
        return $out;
    }

    /**
     * 解析账单原文（纯函数，不连库；供离线单测直接调用）。
     * 支持：gzip 压缩体、UTF-8 / GBK 编码、微信 v2/v3 中英文表头、反引号/引号包裹单元格。
     *
     * @param string $content 账单原文（可为 gzip 字节流）
     * @param string $section success / all / fund ...
     * @return array{rows:array,meta:array,warnings:array}
     * @throws ValidateException 内容为空 / 非 CSV / 找不到必需表头
     */
    public function parseBillContent(string $content, string $section = 'success'): array
    {
        $warnings = [];
        $meta = [
            'section' => $section, 'bytes' => strlen($content), 'compressed' => false,
            'encoding' => 'utf-8', 'headers' => [], 'header_line' => 0, 'data_lines' => 0,
        ];
        if ($content === '') {
            throw new ValidateException('账单内容为空');
        }
        // gzip 体（链接直接回 .gz 时 curl 不会自动解压，这里兜底）
        if (strlen($content) > 2 && substr($content, 0, 2) === "\x1f\x8b") {
            $un = @gzdecode($content);
            if ($un === false) {
                throw new ValidateException('账单 gzip 解压失败');
            }
            $content = $un;
            $meta['compressed'] = true;
            $meta['bytes'] = strlen($content);
        }
        if (strlen($content) > 4 && substr($content, 0, 4) === "PK\x03\x04") {
            throw new ValidateException('账单为 zip 压缩包（当前版本只支持 gzip/csv，请按实测格式补充）');
        }
        // BOM
        if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
            $content = substr($content, 3);
        }
        // 编码：微信账单历史上有 UTF-8/GBK 两种，非 UTF-8 时尝试 GBK 转码
        if (!$this->isUtf8($content)) {
            $converted = @mb_convert_encoding($content, 'UTF-8', 'GBK');
            if (is_string($converted) && $converted !== '') {
                $content = $converted;
                $meta['encoding'] = 'gbk';
                $warnings[] = '账单非 UTF-8，已按 GBK 转码（请首次上线后核对乱码风险）';
            } else {
                $warnings[] = '账单编码非 UTF-8 且 GBK 转码失败，按原始字节解析';
            }
        }
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $lines = explode("\n", $content);
        $first = trim((string)($lines[0] ?? ''));
        if ($first !== '' && ($first[0] === '{' || $first[0] === '[')) {
            throw new ValidateException('账单内容为 JSON 而非 CSV：' . mb_substr($first, 0, 200));
        }

        // 找表头行（最多前 40 行；跳过空行/说明行）
        $headerIdx = -1;
        $header = [];
        $map = [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $fields = $this->splitCsvLine($line);
            $tryMap = $this->mapBillColumns($fields);
            if (isset($tryMap['out_trade_no']) && isset($tryMap['amount'])) {
                $headerIdx = $i;
                $header = $fields;
                $map = $tryMap;
                break;
            }
            if ($i > 40) {
                break;
            }
        }
        if ($headerIdx < 0) {
            $head = trim(mb_substr((string)($lines[0] ?? ''), 0, 200));
            throw new ValidateException('账单未找到交易明细表头（需含商户订单号+金额列），首行=' . $head);
        }
        $meta['headers'] = array_map([$this, 'cleanCell'], $header);
        $meta['header_line'] = $headerIdx + 1;
        if (!isset($map['transaction_id'])) {
            $warnings[] = '账单无微信订单号列，交易号对比不可用';
        }
        if (!isset($map['pay_time'])) {
            $warnings[] = '账单无交易时间列，时间差异对比不可用';
        }
        if (!isset($map['status'])) {
            $warnings[] = '账单无交易状态列，按「账单内均为成功交易」处理';
        }

        $rows = [];
        $dataLines = 0;
        $total = count($lines);
        for ($i = $headerIdx + 1; $i < $total; $i++) {
            $line = $lines[$i];
            if (trim($line) === '') {
                continue;
            }
            // 汇总行/分隔行终止
            if ($this->isBillFooterLine($line)) {
                break;
            }
            $fields = $this->splitCsvLine($line);
            if (count($fields) < 2) {
                continue;
            }
            $dataLines++;
            $get = function ($key) use ($map, $fields) {
                return isset($map[$key]) ? $this->cleanCell((string)($fields[$map[$key]] ?? '')) : '';
            };
            $statusRaw = $get('status');
            $statusOk = $statusRaw === '' ? true : $this->isWxSuccessStatus($statusRaw);
            $tradeNo = $get('out_trade_no');
            if ($tradeNo === '') {
                $warnings[] = '第 ' . ($i + 1) . ' 行商户订单号为空，已跳过';
                continue;
            }
            $payTime = $this->normalizeBillTime($get('pay_time'));
            $amountFen = null;
            $amountRaw = $get('amount');
            if ($amountRaw !== '') {
                $amountFen = $this->amountToFen($amountRaw, (string)($map['amount_unit'] ?? 'yuan'));
            }
            $rows[] = [
                'out_trade_no' => $tradeNo,
                'transaction_id' => $get('transaction_id'),
                'amount_fen' => $amountFen,
                'amount_raw' => $amountRaw,
                'pay_time' => $payTime,
                'status_raw' => $statusRaw,
                'status_ok' => $statusOk,
                'section' => $section,
            ];
        }
        $meta['data_lines'] = $dataLines;
        if (empty($rows)) {
            throw new ValidateException('账单表头已识别但无有效交易明细（data_lines=' . $dataLines . '）');
        }
        return ['rows' => $rows, 'meta' => $meta, 'warnings' => array_values(array_unique($warnings))];
    }

    // =====================================================================
    // 对外：对账主流程
    // =====================================================================

    /**
     * 对账主入口。source=auto 时先取账单，无账单自动退化为 getorder 兜底。
     *
     * @param string $date 账单日 YYYY-MM-DD / YYYYMMDD（CST）
     * @param array $opts {
     *   source: auto|bill|fallback（默认 auto）
     *   dry_run: bool（true 时不落表、不写告警）
     *   time_tolerance: int 支付时间差容忍秒数（默认 300）
     *   sleep_ms: int getorder 间隔（默认 120，防限频）
     *   check_unpaid: bool 兜底时是否复查窗口内未支付单（默认 false，量大慎用）
     *   strict_time: bool time_skew 是否也置待处理（默认 false→已说明）
     * }
     * @return array 对账结果（含 summary/diffs/batch_id/saved/warnings 等）
     */
    public function reconcile(string $date, array $opts = []): array
    {
        $date = $this->normalizeDate($date);
        $source = strtolower(trim((string)($opts['source'] ?? 'auto')));
        if (!in_array($source, ['auto', 'bill', 'fallback'], true)) {
            throw new ValidateException('source 只支持 auto/bill/fallback');
        }
        $opts['dry_run'] = !empty($opts['dry_run']);
        $opts['time_tolerance'] = (int)($opts['time_tolerance'] ?? self::DEFAULT_TIME_TOLERANCE);
        $opts['sleep_ms'] = max(0, (int)($opts['sleep_ms'] ?? 120));
        $opts['strict_time'] = !empty($opts['strict_time']);
        $opts['check_unpaid'] = !empty($opts['check_unpaid']);
        $startedAt = date('Y-m-d H:i:s');

        $bill = null;
        if ($source === 'bill' || $source === 'auto') {
            try {
                $bill = $this->download($date);
            } catch (\Throwable $e) {
                Log::error('[msd:pay-recon] download exception date=' . $date . ' err=' . $e->getMessage());
                return $this->buildFailResult($date, $source, $startedAt, '账单下载异常：' . $e->getMessage(), $opts);
            }
            if ($bill['state'] === 'ready') {
                return $this->runBillRecon($date, $bill, $opts, $startedAt);
            }
            if ($bill['state'] === 'error') {
                return $this->buildFailResult($date, $source, $startedAt, $bill['errmsg'], $opts, $bill);
            }
            // no_bill：source=bill 时直接返回；auto 退化兜底
            if ($source === 'bill') {
                return $this->buildNoBillResult($date, $bill, $opts, $startedAt);
            }
        }

        return $this->runFallbackRecon($date, $opts, $startedAt, $bill);
    }

    /**
     * 纯对账分类（不连库、不写表；供离线单测与两种数据源复用）。
     *
     * @param array $wxRows 微信侧成功交易（out_trade_no/transaction_id/amount_fen/pay_time）
     * @param array $localRows 本地候选（账单日窗口内 paid=1 的组单，用于 fake_paid 判定）
     * @param array $matchPool 本地匹配池（不受窗口限制，用于按单号/交易号命中，缺省=localRows）
     * @param array $options {
     *   time_tolerance:int, strict_time:bool,
     *   self_mer_ids:int[]（非空时 fake_paid 只看这些商户）,
     *   wechat_pay_types:int[]
     * }
     * @return array{diffs:array,summary:array}
     */
    public function reconcileRows(array $wxRows, array $localRows, array $matchPool = [], array $options = []): array
    {
        $tolerance = (int)($options['time_tolerance'] ?? self::DEFAULT_TIME_TOLERANCE);
        $strictTime = !empty($options['strict_time']);
        $selfMers = array_map('intval', (array)($options['self_mer_ids'] ?? []));
        $wxPayTypes = array_map('intval', (array)($options['wechat_pay_types'] ?? self::WECHAT_PAY_TYPES));
        if (empty($matchPool)) {
            $matchPool = $localRows;
        }

        // 本地索引
        $bySn = [];
        $byTx = [];
        foreach ($matchPool as $row) {
            $sn = (string)($row['group_order_sn'] ?? '');
            if ($sn !== '') {
                $bySn[$sn] = $row;
            }
            $tx = (string)($row['transaction_id'] ?? '');
            if ($tx !== '') {
                $byTx[$tx] = $row;
            }
        }

        $diffs = [];
        $matchedLocalIds = [];
        $matchedCount = 0;
        $wxAmountSum = 0;
        $seenSn = [];
        foreach ($wxRows as $wx) {
            if (empty($wx['status_ok'])) {
                continue;
            }
            $sn = (string)($wx['out_trade_no'] ?? '');
            if ($sn === '') {
                continue;
            }
            if (isset($seenSn[$sn])) {
                continue; // 同单多行（all 账单重复）只算一次
            }
            $seenSn[$sn] = true;
            $wxAmount = isset($wx['amount_fen']) && $wx['amount_fen'] !== null ? (int)$wx['amount_fen'] : null;
            if ($wxAmount !== null) {
                $wxAmountSum += $wxAmount;
            }
            $wxTx = (string)($wx['transaction_id'] ?? '');
            $local = $bySn[$sn] ?? null;
            if ($local === null && $wxTx !== '' && isset($byTx[$wxTx])) {
                // 交易号命中但商户单号不一致：按「本地单号不一致」记录，资金需人工核对
                $local = $byTx[$wxTx];
                $diffs[] = $this->makeDiff(self::DIFF_MISSING_LOCAL, $wx, $local, [
                    'evidence' => ['微信商户单号=' . $sn . ' 本地按交易号 ' . $wxTx . ' 命中组单 ' . ($local['group_order_id'] ?? 0)
                        . '（单号 ' . ($local['group_order_sn'] ?? '') . ' 不一致）'],
                ]);
                $matchedLocalIds[(int)($local['group_order_id'] ?? 0)] = true;
                $matchedCount++;
                continue;
            }
            if ($local === null) {
                $diffs[] = $this->makeDiff(self::DIFF_MISSING_LOCAL, $wx, null, [
                    'evidence' => ['微信账单有该笔交易，本地 eb_store_group_order 无对应商户订单号'],
                ]);
                continue;
            }
            $gid = (int)($local['group_order_id'] ?? 0);
            $matchedLocalIds[$gid] = true;
            $matchedCount++;
            if ((int)($local['paid'] ?? 0) !== 1) {
                $evidence = ['微信账单交易成功，本地 ' . ($local['group_order_sn'] ?? '') . ' paid!=1'];
                if ((int)($local['is_del'] ?? 0) === 1) {
                    $evidence[] = '本地订单已删除/取消（is_del=1），存在「微信已付但本地取消」风险';
                }
                $diffs[] = $this->makeDiff(self::DIFF_NOTIFY_LOST, $wx, $local, [
                    'status' => self::DIFF_STATUS_PENDING,
                    'fund_flag' => 1,
                    'evidence' => $evidence,
                ]);
                continue;
            }
            // 金额
            $localAmount = isset($local['local_fen']) && $local['local_fen'] !== null ? (int)$local['local_fen'] : null;
            if ($wxAmount !== null && $localAmount !== null && $wxAmount !== $localAmount) {
                $diffs[] = $this->makeDiff(self::DIFF_AMOUNT_MISMATCH, $wx, $local, [
                    'status' => self::DIFF_STATUS_PENDING,
                    'fund_flag' => 1,
                    'evidence' => ['微信金额=' . $this->fenText($wxAmount) . '，本地 pay_price=' . $this->fenText($localAmount)],
                ]);
            }
            // 时间
            $wxTime = (string)($wx['pay_time'] ?? '');
            $localTime = (string)($local['pay_time'] ?? '');
            if ($wxTime !== '' && $localTime !== '') {
                $wxTs = strtotime($wxTime);
                $localTs = strtotime($localTime);
                if ($wxTs !== false && $localTs !== false) {
                    $delta = abs($localTs - $wxTs);
                    if ($delta > $tolerance) {
                        $diffs[] = $this->makeDiff(self::DIFF_TIME_SKEW, $wx, $local, [
                            'status' => $strictTime ? self::DIFF_STATUS_PENDING : self::DIFF_STATUS_EXPLAINED,
                            'fund_flag' => 0,
                            'time_delta_seconds' => $delta,
                            'evidence' => ['微信支付时间=' . $wxTime . '，本地 pay_time=' . $localTime . '，差 ' . $delta . ' 秒（阈值 ' . $tolerance . 's）'],
                        ]);
                    }
                }
            }
        }

        // 本地 paid=1 但账单无（fake_paid）
        $localChecked = 0;
        $localAmountSum = 0;
        $seenLocalGid = [];
        foreach ($localRows as $row) {
            $gid = (int)($row['group_order_id'] ?? 0);
            if ($gid <= 0 || isset($seenLocalGid[$gid])) {
                continue;
            }
            $seenLocalGid[$gid] = true;
            if ((int)($row['paid'] ?? 0) !== 1) {
                continue;
            }
            $localChecked++;
            $localAmountSum += isset($row['local_fen']) ? (int)$row['local_fen'] : 0;
            if (isset($matchedLocalIds[$gid])) {
                continue;
            }
            // 只把「本应走 B2b 的自营微信单」算作假支付，其它商户/线下/余额支付不算
            $payType = (int)($row['pay_type'] ?? 0);
            if (!in_array($payType, $wxPayTypes, true)) {
                continue;
            }
            if (!empty($selfMers)) {
                $merIds = array_map('intval', (array)($row['mer_ids'] ?? []));
                if (!array_intersect($merIds, $selfMers)) {
                    continue;
                }
            }
            $tx = (string)($row['transaction_id'] ?? '');
            $evidence = ['微信账单无该笔交易（商户订单号=' . ($row['group_order_sn'] ?? '') . '）'];
            $txOk = $this->looksLikeWxTransactionId($tx);
            if ($tx === '') {
                $evidence[] = '本地 transaction_id 为空';
            } elseif (!$txOk) {
                $evidence[] = '本地 transaction_id=' . $tx . ' 不符合微信号段（纯数字 20-32 位）';
            } else {
                $evidence[] = '本地 transaction_id=' . $tx . ' 为数字交易号，但账单中不存在（可能非本商户号收款，需人工核实）';
            }
            $diffs[] = $this->makeDiff(self::DIFF_FAKE_PAID, null, $row, [
                'status' => self::DIFF_STATUS_PENDING,
                'fund_flag' => 1,
                'evidence' => $evidence,
            ]);
        }

        $summary = [
            'wx_tx_count' => count($seenSn),
            'wx_amount' => $this->fenText($wxAmountSum),
            'local_paid_count' => $localChecked,
            'local_amount' => $this->fenText($localAmountSum),
            'matched_count' => $matchedCount,
            'diff_count' => count($diffs),
            'fund_diff_count' => 0,
            self::DIFF_MISSING_LOCAL => 0,
            self::DIFF_NOTIFY_LOST => 0,
            self::DIFF_FAKE_PAID => 0,
            self::DIFF_AMOUNT_MISMATCH => 0,
            self::DIFF_TIME_SKEW => 0,
        ];
        foreach ($diffs as $d) {
            $summary[$d['diff_type']] = (int)($summary[$d['diff_type']] ?? 0) + 1;
            if ((int)$d['fund_flag'] === 1) {
                $summary['fund_diff_count']++;
            }
        }
        return ['diffs' => $diffs, 'summary' => $summary];
    }

    // =====================================================================
    // 内部：两种数据源的对账执行
    // =====================================================================

    /** 账单级对账 */
    private function runBillRecon(string $date, array $bill, array $opts, string $startedAt): array
    {
        $wxRows = [];
        foreach ($bill['rows'] as $r) {
            if (!empty($r['status_ok'])) {
                $wxRows[] = $r;
            }
        }
        $localWindow = $this->localRowsByDate($date, false);
        $sns = array_values(array_unique(array_map(function ($r) {
            return (string)$r['out_trade_no'];
        }, $wxRows)));
        $matchPool = $this->localRowsBySns($sns);
        // 窗口内本地单也进入匹配池（同一组单不同 pay_time 时区偏差兜底）
        $pool = [];
        foreach (array_merge($matchPool, $localWindow) as $row) {
            $pool[(int)($row['group_order_id'] ?? 0)] = $row;
        }
        $recon = $this->reconcileRows($wxRows, $localWindow, array_values($pool), [
            'time_tolerance' => $opts['time_tolerance'],
            'strict_time' => $opts['strict_time'],
            'self_mer_ids' => $this->selfMerIds(),
        ]);
        return $this->finalize($date, 'bill', $recon, [
            'bill_hash' => $bill['hash'],
            'bill_file' => $bill['file'],
            'bill_url' => $bill['url'],
            'bill_section' => $bill['section'],
            'bill_meta' => $this->metaText($bill['meta']),
            'errcode' => 0,
            'errmsg' => '',
            'status' => MeishidaPayReconRepository::BATCH_OK,
            'warnings' => $bill['warnings'],
        ], $opts, $startedAt);
    }

    /**
     * getorder 逐笔兜底对账（账单未生成时）
     * 能发现：本地 paid=1 但微信无/未支付（fake_paid）、金额/时间不一致；
     * 不能发现：微信有本地无（无交易列表接口）。
     */
    private function runFallbackRecon(string $date, array $opts, string $startedAt, ?array $bill): array
    {
        $warnings = ['账单不可用（' . ($bill['errmsg'] ?? '未查询账单') . '），使用 getorder 逐笔兜底：无法枚举「微信有、本地无」漏单'];
        $localWindow = $this->localRowsByDate($date, true);
        $selfMers = $this->selfMerIds();
        $candidates = [];
        $wxRows = [];
        $queryErrors = [];
        foreach ($localWindow as $row) {
            $paid = (int)($row['paid'] ?? 0);
            if ($paid !== 1 && empty($opts['check_unpaid'])) {
                continue;
            }
            $payType = (int)($row['pay_type'] ?? 0);
            if (!in_array($payType, self::WECHAT_PAY_TYPES, true)) {
                continue;
            }
            if (!empty($selfMers)) {
                $merIds = array_map('intval', (array)($row['mer_ids'] ?? []));
                if (!array_intersect($merIds, $selfMers)) {
                    continue;
                }
            }
            $sn = (string)($row['group_order_sn'] ?? '');
            if ($sn === '') {
                continue;
            }
            $candidates[$sn] = $row;
        }
        $queried = 0;
        $refundSns = [];
        foreach ($candidates as $sn => $row) {
            if ($opts['sleep_ms'] > 0 && $queried > 0) {
                usleep($opts['sleep_ms'] * 1000);
            }
            $queried++;
            try {
                $res = $this->b2b()->queryOrder($sn);
            } catch (\Throwable $e) {
                $queryErrors[] = ['out_trade_no' => $sn, 'error' => $e->getMessage()];
                Log::error('[msd:pay-recon] getorder exception sn=' . $sn . ' err=' . $e->getMessage());
                continue;
            }
            $errcode = (int)($res['errcode'] ?? -1);
            if (empty($res['ok'])) {
                if ($errcode === self::B2B_ERR_BILL_NOT_EXIST) {
                    // 微信侧无此单：保留在本地候选中，由 reconcileRows 判 fake_paid
                    continue;
                }
                $queryErrors[] = ['out_trade_no' => $sn, 'errcode' => $errcode, 'errmsg' => (string)($res['errmsg'] ?? '')];
                Log::warning('[msd:pay-recon] getorder fail sn=' . $sn . ' errcode=' . $errcode . ' errmsg=' . ($res['errmsg'] ?? ''));
                continue;
            }
            $data = is_array($res['data'] ?? null) ? $res['data'] : [];
            $payStatus = (string)($data['pay_status'] ?? '');
            if (!in_array($payStatus, self::WX_PAID_STATUS, true)) {
                continue; // ORDER_INIT/ORDER_PRE_PAY/ORDER_CLOSE → 视为微信未支付
            }
            if ($payStatus === 'ORDER_REFUND' || $payStatus === 'ORDER_REFUND_PROCESSING') {
                $refundSns[] = $sn;
            }
            $amountFen = null;
            if (isset($data['amount']['order_amount'])) {
                $amountFen = (int)$data['amount']['order_amount'];
            } elseif (isset($data['amount']['payer_amount'])) {
                $amountFen = (int)$data['amount']['payer_amount'];
            } elseif (isset($data['total_fee'])) {
                $amountFen = (int)$data['total_fee'];
            }
            $wxRows[] = [
                'out_trade_no' => $sn,
                'transaction_id' => (string)($data['wxpay_transaction_id'] ?? $data['transaction_id'] ?? ''),
                'amount_fen' => $amountFen,
                'amount_raw' => $amountFen === null ? '' : (string)$amountFen,
                'pay_time' => (string)($data['pay_time'] ?? ''),
                'status_raw' => $payStatus,
                'status_ok' => true,
                'section' => 'getorder',
            ];
        }
        if ($queryErrors) {
            $warnings[] = 'getorder 查询失败 ' . count($queryErrors) . ' 笔（已跳过，未计入 fake_paid）';
        }
        if ($refundSns) {
            $warnings[] = '微信侧 ' . count($refundSns) . ' 笔为退款状态（'
                . implode(',', array_slice($refundSns, 0, 5)) . '）：退款对账未纳入本版本，需人工复核本地 paid 状态';
        }
        $recon = $this->reconcileRows($wxRows, $localWindow, $localWindow, [
            'time_tolerance' => $opts['time_tolerance'],
            'strict_time' => $opts['strict_time'],
            'self_mer_ids' => $selfMers,
        ]);
        return $this->finalize($date, 'fallback', $recon, [
            'bill_hash' => '',
            'bill_file' => '',
            'bill_url' => '',
            'bill_meta' => '',
            'errcode' => $bill['errcode'] ?? self::B2B_ERR_BILL_NOT_EXIST,
            'errmsg' => '账单不可用，getorder 兜底：' . ($bill['errmsg'] ?? ''),
            'status' => MeishidaPayReconRepository::BATCH_FALLBACK,
            'warnings' => $warnings,
            'query_errors' => $queryErrors,
            'queried' => $queried,
        ], $opts, $startedAt);
    }

    /** 汇总 + 落表 + 告警 + 返回结果 */
    private function finalize(string $date, string $source, array $recon, array $extra, array $opts, string $startedAt): array
    {
        $summary = $recon['summary'];
        $diffs = array_map([$this, 'diffForStorage'], $recon['diffs']);
        $batch = [
            'bill_date' => $date,
            'source' => $source,
            'status' => $extra['status'],
            'bill_hash' => $extra['bill_hash'],
            'bill_file' => $extra['bill_file'],
            'bill_url' => mb_substr((string)$extra['bill_url'], 0, 1000),
            'bill_meta' => $extra['bill_meta'],
            'wx_count' => $summary['wx_tx_count'],
            'wx_amount' => $summary['wx_amount'],
            'local_count' => $summary['local_paid_count'],
            'local_amount' => $summary['local_amount'],
            'diff_count' => $summary['diff_count'],
            'fund_diff_count' => $summary['fund_diff_count'],
            'missing_local' => $summary[self::DIFF_MISSING_LOCAL],
            'fake_paid' => $summary[self::DIFF_FAKE_PAID],
            'amount_mismatch' => $summary[self::DIFF_AMOUNT_MISMATCH],
            'time_skew' => $summary[self::DIFF_TIME_SKEW],
            'notify_lost' => $summary[self::DIFF_NOTIFY_LOST],
            'errcode' => (int)$extra['errcode'],
            'errmsg' => mb_substr((string)$extra['errmsg'], 0, 500),
            'started_at' => $startedAt,
            'finished_at' => date('Y-m-d H:i:s'),
        ];
        $save = $this->repo()->saveBatch($batch, $diffs, $opts['dry_run']);
        $alerts = $opts['dry_run'] ? ['skipped' => true, 'recorded' => 0, 'table_ready' => false]
            : $this->dispatchAlerts($date, $recon['diffs']);

        Log::info('[msd:pay-recon] done ' . json_encode([
            'date' => $date, 'source' => $source, 'dry_run' => $opts['dry_run'],
            'wx_count' => $summary['wx_tx_count'], 'wx_amount' => $summary['wx_amount'],
            'local_count' => $summary['local_paid_count'], 'local_amount' => $summary['local_amount'],
            'diff_count' => $summary['diff_count'], 'fund_diff_count' => $summary['fund_diff_count'],
            'saved' => $save['saved'], 'batch_id' => $save['batch_id'],
        ], JSON_UNESCAPED_UNICODE));

        return [
            'ok' => true,
            'state' => $source === 'fallback' ? 'partial' : 'ok',
            'bill_date' => $date,
            'source' => $source,
            'batch_id' => $save['batch_id'],
            'saved' => $save['saved'],
            'save_note' => $save['reason'],
            'dry_run' => $opts['dry_run'],
            'bill' => [
                'hash' => $extra['bill_hash'],
                'file' => $extra['bill_file'],
                'section' => $source === 'bill' ? (string)($extra['bill_section'] ?? 'success') : 'getorder',
                'url' => $extra['bill_url'],
            ],
            'summary' => $summary,
            'diffs' => $diffs,
            'warnings' => $extra['warnings'] ?? [],
            'query_errors' => $extra['query_errors'] ?? [],
            'alerts' => $alerts,
            'started_at' => $startedAt,
            'finished_at' => $batch['finished_at'],
        ];
    }

    /** 无账单（source=bill 显式要求但 9403201）结果 */
    private function buildNoBillResult(string $date, array $bill, array $opts, string $startedAt): array
    {
        $batch = [
            'bill_date' => $date, 'source' => 'bill', 'status' => MeishidaPayReconRepository::BATCH_NO_BILL,
            'errcode' => (int)$bill['errcode'], 'errmsg' => mb_substr((string)$bill['errmsg'], 0, 500),
            'started_at' => $startedAt, 'finished_at' => date('Y-m-d H:i:s'),
        ];
        $save = $this->repo()->saveBatch($batch, [], $opts['dry_run']);
        return [
            'ok' => false, 'state' => 'no_bill', 'bill_date' => $date, 'source' => 'bill',
            'batch_id' => $save['batch_id'], 'saved' => $save['saved'], 'save_note' => $save['reason'],
            'dry_run' => $opts['dry_run'], 'errcode' => (int)$bill['errcode'], 'errmsg' => $bill['errmsg'],
            'summary' => ['diff_count' => 0, 'fund_diff_count' => 0],
            'diffs' => [], 'warnings' => [$bill['errmsg']], 'alerts' => ['skipped' => true, 'recorded' => 0],
            'started_at' => $startedAt, 'finished_at' => $batch['finished_at'],
        ];
    }

    /** 下载/解析失败结果 */
    private function buildFailResult(string $date, string $source, string $startedAt, string $errmsg, array $opts, ?array $bill = null): array
    {
        $batch = [
            'bill_date' => $date, 'source' => $source === 'fallback' ? 'fallback' : 'bill',
            'status' => MeishidaPayReconRepository::BATCH_FAIL,
            'errcode' => (int)($bill['errcode'] ?? -1), 'errmsg' => mb_substr($errmsg, 0, 500),
            'started_at' => $startedAt, 'finished_at' => date('Y-m-d H:i:s'),
        ];
        $save = $this->repo()->saveBatch($batch, [], $opts['dry_run']);
        Log::error('[msd:pay-recon] fail date=' . $date . ' source=' . $source . ' errmsg=' . $errmsg);
        return [
            'ok' => false, 'state' => 'error', 'bill_date' => $date, 'source' => $source,
            'batch_id' => $save['batch_id'], 'saved' => $save['saved'], 'save_note' => $save['reason'],
            'dry_run' => $opts['dry_run'], 'errcode' => (int)($bill['errcode'] ?? -1), 'errmsg' => $errmsg,
            'summary' => ['diff_count' => 0, 'fund_diff_count' => 0],
            'diffs' => [], 'warnings' => [$errmsg], 'alerts' => ['skipped' => true, 'recorded' => 0],
            'started_at' => $startedAt, 'finished_at' => $batch['finished_at'],
        ];
    }

    // =====================================================================
    // 内部：本地订单读取
    // =====================================================================

    /**
     * 读取账单日窗口内本地组单（CST 自然日；pay_time 按业务写入的 CST 字面值比较）。
     * 说明：库 session=UTC 但 pay_time 由业务按 CST 字面值写入，显式字符串窗口是安全的；
     *       账单侧按单号兜底匹配（localRowsBySns），窗口边界偏差不会造成误判差异。
     */
    private function localRowsByDate(string $date, bool $includeUnpaid = false): array
    {
        $start = $date . ' 00:00:00';
        $end = $date . ' 23:59:59';
        try {
            $q = Db::name('store_group_order')
                ->where('pay_time', '>=', $start)
                ->where('pay_time', '<=', $end)
                ->field('group_order_id,group_order_sn,uid,pay_price,paid,pay_time,pay_type,is_del,create_time');
            if (!$includeUnpaid) {
                $q->where('paid', 1);
            }
            $groups = $q->select()->toArray();
        } catch (\Throwable $e) {
            Log::error('[msd:pay-recon] query store_group_order fail date=' . $date . ' err=' . $e->getMessage());
            return [];
        }
        return $this->attachOrderInfo($groups);
    }

    /** 按商户订单号批量取本地组单（不受时间窗口限制，保证跨零点/TZ 偏差也能对上） */
    private function localRowsBySns(array $sns): array
    {
        $sns = array_values(array_filter(array_unique(array_map('strval', $sns))));
        if (empty($sns)) {
            return [];
        }
        $groups = [];
        try {
            foreach (array_chunk($sns, 200) as $chunk) {
                $rows = Db::name('store_group_order')
                    ->whereIn('group_order_sn', $chunk)
                    ->field('group_order_id,group_order_sn,uid,pay_price,paid,pay_time,pay_type,is_del,create_time')
                    ->select()->toArray();
                foreach ($rows as $r) {
                    $groups[] = $r;
                }
            }
        } catch (\Throwable $e) {
            Log::error('[msd:pay-recon] query group by sn fail n=' . count($sns) . ' err=' . $e->getMessage());
            return [];
        }
        return $this->attachOrderInfo($groups);
    }

    /** 组单补充子单信息（order_id/mer_id/transaction_id）并归一化金额为分 */
    private function attachOrderInfo(array $groups): array
    {
        if (empty($groups)) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_map(function ($g) {
            return (int)($g['group_order_id'] ?? 0);
        }, $groups))));
        $childMap = [];
        if ($ids) {
            try {
                $children = Db::name('store_order')
                    ->whereIn('group_order_id', $ids)
                    ->field('order_id,order_sn,group_order_id,mer_id,pay_price,paid,pay_time,pay_type,transaction_id,is_del')
                    ->order('order_id ASC')
                    ->select()->toArray();
                foreach ($children as $c) {
                    $gid = (int)$c['group_order_id'];
                    if (!isset($childMap[$gid])) {
                        $childMap[$gid] = ['order_id' => (int)$c['order_id'], 'mer_ids' => [], 'transaction_id' => ''];
                    }
                    $childMap[$gid]['mer_ids'][] = (int)$c['mer_id'];
                    if ($childMap[$gid]['transaction_id'] === '' && (string)($c['transaction_id'] ?? '') !== '') {
                        $childMap[$gid]['transaction_id'] = (string)$c['transaction_id'];
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[msd:pay-recon] query store_order fail err=' . $e->getMessage());
            }
        }
        $out = [];
        foreach ($groups as $g) {
            $gid = (int)$g['group_order_id'];
            $child = $childMap[$gid] ?? ['order_id' => 0, 'mer_ids' => [], 'transaction_id' => ''];
            $payPrice = (string)($g['pay_price'] ?? '0.00');
            $out[] = [
                'group_order_id' => $gid,
                'group_order_sn' => (string)($g['group_order_sn'] ?? ''),
                'uid' => (int)($g['uid'] ?? 0),
                'pay_price' => $payPrice,
                'local_fen' => $this->yuanToFen($payPrice),
                'paid' => (int)($g['paid'] ?? 0),
                'pay_time' => (string)($g['pay_time'] ?? ''),
                'pay_type' => (int)($g['pay_type'] ?? 0),
                'is_del' => (int)($g['is_del'] ?? 0),
                'create_time' => (string)($g['create_time'] ?? ''),
                'local_order_id' => (int)$child['order_id'],
                'mer_ids' => array_values(array_unique($child['mer_ids'])),
                'mer_id' => (int)($child['mer_ids'][0] ?? 0),
                'transaction_id' => (string)$child['transaction_id'],
            ];
        }
        return $out;
    }

    /** 自营商户集合（B2b 收款范围；未配置时按全部自营，与 B2bPayService 口径一致） */
    private function selfMerIds(): array
    {
        try {
            return $this->b2b()->selfMerchantIds();
        } catch (\Throwable $e) {
            return [];
        }
    }

    // =====================================================================
    // 内部：差异构造 / 落表字段
    // =====================================================================

    /** 构造一条差异（统一字段；供纯函数 reconcileRows 使用） */
    private function makeDiff(string $type, ?array $wx, ?array $local, array $override = []): array
    {
        $wxAmount = $wx !== null && isset($wx['amount_fen']) && $wx['amount_fen'] !== null ? (int)$wx['amount_fen'] : null;
        $localAmount = $local !== null && isset($local['local_fen']) && $local['local_fen'] !== null ? (int)$local['local_fen'] : null;
        $delta = 0;
        if (isset($override['time_delta_seconds'])) {
            $delta = (int)$override['time_delta_seconds'];
        } elseif ($wx !== null && $local !== null && ($wx['pay_time'] ?? '') !== '' && ($local['pay_time'] ?? '') !== '') {
            $a = strtotime((string)$wx['pay_time']);
            $b = strtotime((string)$local['pay_time']);
            if ($a !== false && $b !== false) {
                $delta = abs($b - $a);
            }
        }
        $fund = in_array($type, self::FUND_DIFF_TYPES, true) ? 1 : 0;
        return [
            'diff_type' => $type,
            'diff_text' => self::DIFF_TEXT[$type] ?? $type,
            'fund_flag' => (int)($override['fund_flag'] ?? $fund),
            'status' => (int)($override['status'] ?? self::DIFF_STATUS_PENDING),
            'out_trade_no' => (string)($wx['out_trade_no'] ?? $local['group_order_sn'] ?? ''),
            'wx_transaction_id' => (string)($wx['transaction_id'] ?? ''),
            'local_transaction_id' => (string)($local['transaction_id'] ?? ''),
            'local_order_id' => (int)($local['local_order_id'] ?? 0),
            'local_group_order_id' => (int)($local['group_order_id'] ?? 0),
            'mer_id' => (int)($local['mer_id'] ?? 0),
            'local_amount' => $localAmount === null ? '0.00' : $this->fenText($localAmount),
            'wx_amount' => $wxAmount === null ? '0.00' : $this->fenText($wxAmount),
            'local_pay_time' => (string)($local['pay_time'] ?? ''),
            'wx_pay_time' => (string)($wx['pay_time'] ?? ''),
            'time_delta_seconds' => $delta,
            'evidence' => implode('；', (array)($override['evidence'] ?? [])),
        ];
    }

    /** 差异 → 落表字段（DTO 裁剪） */
    private function diffForStorage(array $d): array
    {
        return [
            'diff_type' => $d['diff_type'],
            'fund_flag' => $d['fund_flag'],
            'out_trade_no' => mb_substr($d['out_trade_no'], 0, 64),
            'wx_transaction_id' => mb_substr($d['wx_transaction_id'], 0, 64),
            'local_transaction_id' => mb_substr($d['local_transaction_id'], 0, 64),
            'local_order_id' => $d['local_order_id'],
            'local_group_order_id' => $d['local_group_order_id'],
            'mer_id' => $d['mer_id'],
            'local_amount' => $d['local_amount'],
            'wx_amount' => $d['wx_amount'],
            'local_pay_time' => $d['local_pay_time'] !== '' ? $d['local_pay_time'] : null,
            'wx_pay_time' => $d['wx_pay_time'] !== '' ? $d['wx_pay_time'] : null,
            'time_delta_seconds' => $d['time_delta_seconds'],
            'status' => $d['status'],
            'evidence' => mb_substr($d['evidence'], 0, 2000),
        ];
    }

    // =====================================================================
    // 内部：告警联动（复用 agent-146 eb_meishida_pay_alert；表未部署时只日志）
    // =====================================================================

    /** 资金差异 → 写支付告警表；告警表未部署时记录结构化日志 */
    private function dispatchAlerts(string $date, array $diffs): array
    {
        $out = ['skipped' => false, 'recorded' => 0, 'table_ready' => false];
        $fundDiffs = array_values(array_filter($diffs, function ($d) {
            return (int)($d['fund_flag'] ?? 0) === 1;
        }));
        if (empty($fundDiffs)) {
            return $out;
        }
        $alertRepo = $this->alertRepo();
        if ($alertRepo === null) {
            // 依赖的 agent-146 告警仓库未部署时只落日志，不影响对账主流程
            foreach ($fundDiffs as $d) {
                Log::error('[msd:pay-recon] alert repo not deployed, log only ' . json_encode([
                    'bill_date' => $date,
                    'diff_type' => $d['diff_type'],
                    'out_trade_no' => $d['out_trade_no'],
                    'evidence' => $d['evidence'],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            $out['note'] = 'alert_repository_not_deployed';
            return $out;
        }
        $out['table_ready'] = $alertRepo->ready();
        foreach ($fundDiffs as $d) {
            $ctx = [
                'alert_type' => 'recon_diff',
                'reason' => (string)$d['diff_type'],
                'out_trade_no' => (string)$d['out_trade_no'],
                'biz_type' => str_starts_with((string)$d['out_trade_no'], 'GB') ? 'groupbuy' : 'order',
                'errmsg' => '对账差异[' . $date . '] ' . ($d['diff_text'] ?? $d['diff_type'])
                    . ' 本地=' . $d['local_amount'] . ' 微信=' . $d['wx_amount'],
                'raw' => json_encode([
                    'source' => 'msd:pay-recon',
                    'bill_date' => $date,
                    'evidence' => $d['evidence'] ?? '',
                    'wx_transaction_id' => $d['wx_transaction_id'] ?? '',
                    'local_transaction_id' => $d['local_transaction_id'] ?? '',
                ], JSON_UNESCAPED_UNICODE),
                'escalate' => false, // 对账差异不参与「连续失败≥3 转人工补单」升级
            ];
            $res = $alertRepo->recordFailure($ctx);
            if (!empty($res['recorded'])) {
                $out['recorded']++;
            } else {
                Log::error('[msd:pay-recon] alert table not ready, log only ' . json_encode([
                    'bill_date' => $date,
                    'diff_type' => $d['diff_type'],
                    'out_trade_no' => $d['out_trade_no'],
                    'evidence' => $d['evidence'],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }
        return $out;
    }

    // =====================================================================
    // 内部：账单下载辅助
    // =====================================================================

    /**
     * 从 downloadbill 返回中提取账单链接。
     * 兼容 success / success_bill_url / successbillurl 及嵌套一层数组。
     * @return array<string,string> section => url（只保留 http(s) 链接）
     */
    private function extractBillUrls(array $data): array
    {
        $map = [
            'success_bill_url' => 'success', 'success' => 'success', 'successbillurl' => 'success',
            'all_bill_url' => 'all', 'all' => 'all', 'allbillurl' => 'all',
            'fund_bill_url' => 'fund', 'fund' => 'fund', 'fundbillurl' => 'fund',
            'refund_bill_url' => 'refund', 'refund' => 'refund', 'refundbillurl' => 'refund',
            'profit_sharing_bill_url' => 'profit_sharing', 'profit_sharing' => 'profit_sharing',
            'profit_refund_bill_url' => 'profit_refund', 'profit_refund' => 'profit_refund',
        ];
        $out = [];
        $scan = function (array $arr) use (&$out, $map) {
            foreach ($arr as $k => $v) {
                if (is_array($v)) {
                    continue;
                }
                $key = strtolower((string)$k);
                $section = $map[$key] ?? '';
                if ($section === '' || isset($out[$section])) {
                    continue;
                }
                $url = trim((string)$v);
                if ($url !== '' && preg_match('~^https?://~i', $url)) {
                    $out[$section] = $url;
                }
            }
        };
        $scan($data);
        if (empty($out)) {
            foreach ($data as $v) {
                if (is_array($v)) {
                    $scan($v);
                }
                if (!empty($out)) {
                    break;
                }
            }
        }
        return $out;
    }

    /** GET 账单文件（自动处理 Content-Encoding gzip；原始 gzip 体交给 parse 解压） */
    private function httpGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'msd-pay-recon/1.0',
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);
        return [
            'code' => $code,
            'errno' => $errno,
            'error' => $error,
            'body' => $body === false ? '' : (string)$body,
        ];
    }

    /** 账单原文落地（runtime/msd_pay_recon/<date>/），返回相对根目录路径 */
    private function saveBillFile(string $date, string $section, string $raw): string
    {
        try {
            $root = app()->getRootPath();
            $dir = $root . 'runtime' . DIRECTORY_SEPARATOR . 'msd_pay_recon' . DIRECTORY_SEPARATOR . $date;
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $ext = (strlen($raw) > 2 && substr($raw, 0, 2) === "\x1f\x8b") ? '.csv.gz' : '.csv';
            $name = 'bill_' . $section . $ext;
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            @file_put_contents($path, $raw);
            return 'runtime/msd_pay_recon/' . $date . '/' . $name;
        } catch (\Throwable $e) {
            Log::warning('[msd:pay-recon] save bill file fail: ' . $e->getMessage());
            return '';
        }
    }

    // =====================================================================
    // 内部：解析辅助（纯函数）
    // =====================================================================

    /** 是否合法 UTF-8 文本 */
    private function isUtf8(string $s): bool
    {
        if (function_exists('mb_check_encoding')) {
            return mb_check_encoding($s, 'UTF-8');
        }
        return preg_match('//u', $s) === 1;
    }

    /** CSV 行拆分（支持双引号包裹与转义双引号） */
    private function splitCsvLine(string $line): array
    {
        $fields = str_getcsv($line, ',', '"', '\\');
        if ($fields === false) {
            return [];
        }
        return $fields;
    }

    /** 单元格清洗：去反引号、去 ="..." 包裹、去 BOM/空白 */
    private function cleanCell(string $v): string
    {
        $v = trim($v, " \t\n\r\0\x0B`");
        if (preg_match('/^="(.*)"$/s', $v, $m)) {
            $v = $m[1];
        }
        $v = trim(str_replace('"', '', $v), '`');
        if (substr($v, 0, 3) === "\xEF\xBB\xBF") {
            $v = substr($v, 3);
        }
        return trim($v);
    }

    /**
     * 表头列映射：返回键 → 列下标；并给出金额单位（yuan/fen）。
     * 兼容微信 v2/v3 中英文账单表头；先精确别名，后模糊包含。
     */
    private function mapBillColumns(array $fields): array
    {
        $clean = [];
        foreach ($fields as $i => $f) {
            $clean[$i] = str_replace(['（', '）', ' '], ['(', ')', ''], $this->cleanCell((string)$f));
        }
        $find = function (array $aliases, array $fuzzy = []) use ($clean) {
            foreach ($aliases as $alias) {
                foreach ($clean as $i => $cell) {
                    if ($cell === '' ) continue;
                    if (strcasecmp($cell, $alias) === 0 || $cell === $alias) {
                        return $i;
                    }
                }
            }
            foreach ($fuzzy as $needle) {
                foreach ($clean as $i => $cell) {
                    if ($cell === '') continue;
                    if (stripos($cell, $needle) !== false) {
                        return $i;
                    }
                }
            }
            return null;
        };
        $map = [];
        $idx = $find(
            ['商户订单号', '商户单号', 'out_trade_no', 'out_trade_no(商户订单号)', '订单号(out_trade_no)'],
            ['商户订单号', '商户单号', 'out_trade_no']
        );
        if ($idx !== null) {
            $map['out_trade_no'] = $idx;
        }
        $idx = $find(
            ['微信订单号', '微信支付订单号', '微信交易号', '交易单号', 'transaction_id', 'wxpay_transaction_id', 'wx_order_id', 'pay_order_id'],
            ['微信订单号', '微信支付订单号', 'transaction_id', 'wxpay_transaction_id']
        );
        if ($idx !== null) {
            $map['transaction_id'] = $idx;
        }
        // 金额优先「订单金额/支付金额/应结订单金额」，避免抓到退款金额
        $amountAliases = [
            '订单金额(元)', '支付金额(元)', '应结订单金额(元)', '付款金额(元)', '实付金额(元)',
            '订单金额', '支付金额', '应结订单金额', '付款金额', '实付金额',
            'order_amount', 'total_fee', 'pay_amount', 'total_amount', 'amount',
        ];
        $idx = $find($amountAliases, []);
        if ($idx === null) {
            // 模糊：含「金额」且不含「退款/代金券/优惠/立减」
            foreach ($clean as $i => $cell) {
                if (stripos($cell, '金额') !== false
                    && stripos($cell, '退款') === false
                    && stripos($cell, '代金券') === false
                    && stripos($cell, '优惠') === false
                    && stripos($cell, '立减') === false) {
                    $idx = $i;
                    break;
                }
            }
        }
        if ($idx !== null) {
            $map['amount'] = $idx;
            $head = (string)($clean[$idx] ?? '');
            $map['amount_unit'] = (strpos($head, '(分)') !== false || stripos($head, '_fen') !== false) ? 'fen' : 'yuan';
        }
        $idx = $find(
            ['交易时间', '支付时间', '付款时间', '交易时间(北京时间)', 'time_end', 'trade_time', 'pay_time', 'success_time'],
            ['交易时间', '支付时间', '付款时间']
        );
        if ($idx !== null) {
            $map['pay_time'] = $idx;
        }
        $idx = $find(
            ['交易状态', '支付状态', '订单状态', 'trade_state', 'pay_status', 'status'],
            ['交易状态', '支付状态']
        );
        if ($idx !== null) {
            $map['status'] = $idx;
        }
        return $map;
    }

    /** 交易状态是否成功 */
    private function isWxSuccessStatus(string $status): bool
    {
        $s = strtoupper(trim($status));
        foreach (self::WX_SUCCESS_WORDS as $word) {
            if ($s === strtoupper($word)) {
                return true;
            }
        }
        return false;
    }

    /** 账单汇总行/结尾行判断 */
    private function isBillFooterLine(string $line): bool
    {
        $first = $this->cleanCell((string)(explode(',', $line)[0] ?? ''));
        if ($first === '') {
            return false;
        }
        foreach (['总交易单数', '总笔数', '合计', '汇总'] as $kw) {
            if (mb_strpos($first, $kw) !== false) {
                return true;
            }
        }
        return stripos($first, 'total') === 0;
    }

    /** 账单时间归一化为 Y-m-d H:i:s；无法识别返回原始串 */
    private function normalizeBillTime(string $t): string
    {
        $t = trim($t);
        if ($t === '') {
            return '';
        }
        if (preg_match('/^(\d{4})[-\/]?(\d{2})[-\/]?(\d{2})[ T]?(\d{2}):?(\d{2}):?(\d{2})$/', $t, $m)) {
            return sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6]);
        }
        $ts = strtotime($t);
        return $ts === false ? $t : date('Y-m-d H:i:s', $ts);
    }

    /** 金额字符串 → 分（unit=fen 直接取整；yuan 支持小数/千分位/货币符号） */
    private function amountToFen(string $raw, string $unit = 'yuan'): ?int
    {
        $v = trim($raw);
        if ($v === '' || strtoupper($v) === 'NULL') {
            return null;
        }
        $v = str_replace([',', '¥', '￥', ' '], '', $v);
        if (!preg_match('/^-?\d+(\.\d+)?$/', $v)) {
            return null;
        }
        if ($unit === 'fen') {
            return (int)round((float)$v);
        }
        return (int)round((float)$v * 100);
    }

    /** 元 → 分（"0.02" → 2） */
    private function yuanToFen(string $yuan): int
    {
        if (!preg_match('/^-?\d+(\.\d+)?$/', trim($yuan))) {
            return 0;
        }
        return (int)round((float)$yuan * 100);
    }

    /** 分 → 元字符串（2 → "0.02"） */
    private function fenText(int $fen): string
    {
        return number_format($fen / 100, 2, '.', '');
    }

    /** 微信号段判断：纯数字 20-32 位（微信支付交易号） */
    private function looksLikeWxTransactionId(string $tx): bool
    {
        return (bool)preg_match('/^\d{20,32}$/', $tx);
    }

    /** 账单 meta 摘要（落 batch.bill_meta，便于排查编码/表头差异） */
    private function metaText(array $meta): string
    {
        $keep = [
            'section' => $meta['section'] ?? '',
            'compressed' => !empty($meta['compressed']) ? 1 : 0,
            'encoding' => $meta['encoding'] ?? '',
            'header_line' => $meta['header_line'] ?? 0,
            'data_lines' => $meta['data_lines'] ?? 0,
            'headers' => $meta['headers'] ?? [],
        ];
        return mb_substr((string)json_encode($keep, JSON_UNESCAPED_UNICODE), 0, 1000);
    }

    // =====================================================================
    // 延迟依赖（纯解析/纯对账方法不会触发容器）
    // =====================================================================

    private function repo(): MeishidaPayReconRepository
    {
        if ($this->repo === null) {
            $this->repo = app()->make(MeishidaPayReconRepository::class);
        }
        return $this->repo;
    }

    /**
     * 告警仓库延迟注入：agent-146 的 MeishidaPayAlertRepository 若未随本批部署，
     * 抛错降级为「只写日志」，不阻断对账落表。
     * @return MeishidaPayAlertRepository|null
     */
    private function alertRepo()
    {
        if ($this->alertRepo === null) {
            try {
                $this->alertRepo = app()->make(MeishidaPayAlertRepository::class);
            } catch (\Throwable $e) {
                Log::warning('[msd:pay-recon] alert repository unavailable: ' . $e->getMessage());
                $this->alertRepo = false;
            }
        }
        return $this->alertRepo === false ? null : $this->alertRepo;
    }

    private function b2b(): B2bPayService
    {
        if ($this->b2b === null) {
            $this->b2b = app()->make(B2bPayService::class);
        }
        return $this->b2b;
    }
}
