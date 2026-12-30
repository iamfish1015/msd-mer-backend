<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：单据模板服务（后端渲染，前端零拼接）
// | OWNER: b2-print
// |
// | 三种单据 × 两种纸型：
// |   pick（拣货单）    A4 HTML + 80mm 文本
// |   handover（交接单）A4 HTML            （仓配交接签字用，不适用 80mm）
// |   receipt（回单）   A4 HTML + 80mm 文本
// |
// | 硬规则：
// |   1) 模板字段齐全：单号、批次/班次、商户、商品行（名称/规格/数量/单位）、
// |      合计件数、打印时间、打印人、二维码（内容 = 单据号）
// |   2) 打之前先取数并落快照（payload_json），打印时只读快照，不回查业务库
// |   3) 80mm 文本按等宽对齐（中文按 2 列），表格不歪斜
// |   4) 拣货单/交接单为仓内单据，不含金额；回单含买家实付（内网展示，手机号打码）
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print;

use think\facade\Db;

class PrintTemplateService
{
    /** 单据类型 => 中文名 */
    const DOC_TYPES = [
        'pick' => '拣货单',
        'handover' => '交接单',
        'receipt' => '回单',
        'label' => '同城标签',
    ];

    /** 单据类型 => 允许纸型 */
    const DOC_PAPERS = [
        'pick' => ['a4', 'mm80', 'mm58'],
        'handover' => ['a4'],
        'receipt' => ['a4', 'mm80', 'mm58'],
        'label' => ['mm58', 'mm80', 'label40x60', 'label50x70', 'label60x40'],
    ];

    /** 纸型 => 中文名 */
    const PAPER_NAMES = [
        'a4' => 'A4',
        'mm80' => '80mm 热敏',
        'mm58' => '58mm 热敏',
        'label40x60' => '40×60 不干胶标签',
        'label50x70' => '50×70 不干胶标签',
        'label60x40' => '60×40 标签',
        'waybill100x150' => '100×150 面单',
    ];

    /** 不干胶标签纸：纸型 => [宽mm, 高mm]（竖版基准；label60x40 为旧命名固定 60×40） */
    const LABEL_PAPERS = [
        'label40x60' => [40, 60],
        'label50x70' => [50, 70],
        'label60x40' => [60, 40],
    ];

    /** 是否不干胶标签纸型 */
    public static function isLabelPaper(string $paper): bool
    {
        return isset(self::LABEL_PAPERS[strtolower(trim($paper))]);
    }

    /**
     * 标签纸实际排版宽高（mm）：竖版=纸张基准（40×60 / 50×70），横版=宽高互换（60×40 / 70×50）
     * label60x40 旧纸型固定 60×40，不随方向变化。
     * @return array{0:int,1:int} [宽mm, 高mm]
     */
    public static function labelDims(string $paper, string $orientation = 'portrait'): array
    {
        $paper = strtolower(trim($paper));
        if ($paper === 'label60x40') return [60, 40];
        $base = self::LABEL_PAPERS[$paper] ?? [40, 60];
        $o = strtolower(trim($orientation));
        if ($o === 'landscape') return [(int)$base[1], (int)$base[0]];
        return [(int)$base[0], (int)$base[1]];
    }

    /** 档位 => 中文名 */
    const SESSIONS = ['morning' => '早班 08:00', 'noon' => '午班 13:00'];

    /** 温区 => 中文名 */
    const TEMP_ZONES = ['frozen' => '冷冻', 'chill' => '冷藏', 'ambient' => '常温'];

    /** @var PrintConfig */
    protected $config;

    /** @var PrintQr */
    protected $qr;

    public function __construct(?PrintConfig $config = null, ?PrintQr $qr = null)
    {
        $this->config = $config ?: new PrintConfig();
        $this->qr = $qr ?: new PrintQr($this->config);
    }

    // ==================================================================
    // 1. 取数 → 数据快照
    // ==================================================================

    /**
     * 生成单据数据快照（建任务时调用一次，之后打印只读它）
     * @param string $bizType batch（批次）/ order（订单）
     * @param string $bizNo   批次号 / 订单号
     * @param array $opt      ['doc_type'=>'pick','paper'=>'a4','mer_id'=>int(商户端强制归属校验)]
     * @return array 快照
     */
    public function snapshot(string $bizType, string $bizNo, array $opt = []): array
    {
        $bizType = strtolower(trim($bizType));
        $bizNo = trim($bizNo);
        if ($bizNo === '') throw new PrintException(PrintErrorCode::BAD_REQUEST, '缺少单据号');

        return $bizType === 'batch'
            ? $this->snapshotBatch($bizNo, $opt)
            : $this->snapshotOrder($bizNo, $opt);
    }

    /** 批次快照：批次头 + 订单行 + 商品行（来源 eb_msd_logistics_tag / eb_store_order） */
    protected function snapshotBatch(string $batchNo, array $opt): array
    {
        $batch = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
        if (!$batch) {
            throw new PrintException(PrintErrorCode::DOC_NOT_FOUND, '批次不存在：' . $batchNo);
        }

        $rows = Db::name('msd_logistics_tag')->where('batch_no', $batchNo)
            ->whereIn('status', ['created', 'printed', 'scanned'])
            ->order('tag_id asc')->select()->toArray();

        $orderSns = [];
        foreach ($rows as $r) {
            $sn = (string)($r['order_sn'] ?? '');
            if ($sn !== '') $orderSns[$sn] = true;
        }
        $orderSns = array_keys($orderSns);
        $orders = [];
        if ($orderSns) {
            $orders = Db::name('store_order')->whereIn('order_sn', $orderSns)
                ->field('order_id,order_sn,mer_id,real_name,user_phone,total_num,pay_price,create_time,user_address,mark')
                ->select()->toArray();
        }
        $orderMap = [];
        $merIds = [];
        foreach ($orders as $o) {
            $orderMap[(string)$o['order_sn']] = $o;
            if ((int)$o['mer_id'] > 0) $merIds[(int)$o['mer_id']] = true;
        }
        $merMap = $this->merchantNames(array_keys($merIds));

        // 商户端归属校验：批次里必须至少有一单属于该商户
        $merId = (int)($opt['mer_id'] ?? 0);
        if ($merId > 0) {
            $hit = false;
            foreach ($orders as $o) {
                if ((int)$o['mer_id'] === $merId) { $hit = true; break; }
            }
            if (!$hit) {
                throw new PrintException(PrintErrorCode::DOC_NOT_FOUND, '该批次没有本品牌的单据');
            }
        }

        // 商品行：优先件码行（code_kind=tag，带品名/规格）；没有件码时退化为订单行
        $items = [];
        $hasPieceRows = false;
        foreach ($rows as $r) {
            if ((string)$r['code_kind'] !== 'tag') continue;
            $hasPieceRows = true;
            $sn = (string)$r['order_sn'];
            $items[] = [
                'order_sn' => $sn,
                'mer_id' => (int)($orderMap[$sn]['mer_id'] ?? $r['mer_id'] ?? 0),
                'mer_name' => $merMap[(int)($orderMap[$sn]['mer_id'] ?? $r['mer_id'] ?? 0)] ?? '',
                'product_name' => (string)$r['product_name'],
                'spec' => (string)$r['spec'],
                'qty' => max(0, (int)$r['qty']),
                'unit' => '件',
                'weight_kg' => (float)$r['weight_per_unit'],
                'temp_zone' => (string)$r['temp_zone'],
                'logistics_no' => (string)$r['logistics_no'],
            ];
        }
        if (!$hasPieceRows) {
            foreach ($rows as $r) {
                if ((string)$r['code_kind'] !== 'order') continue;
                $sn = (string)$r['order_sn'];
                $items[] = [
                    'order_sn' => $sn,
                    'mer_id' => (int)($orderMap[$sn]['mer_id'] ?? $r['mer_id'] ?? 0),
                    'mer_name' => $merMap[(int)($orderMap[$sn]['mer_id'] ?? $r['mer_id'] ?? 0)] ?? '',
                    'product_name' => (string)$r['product_name'] !== '' ? (string)$r['product_name'] : '整单',
                    'spec' => (string)$r['spec'],
                    'qty' => max(1, (int)$r['qty']),
                    'unit' => '件',
                    'weight_kg' => (float)$r['weight_per_unit'] * max(1, (int)$r['qty']),
                    'temp_zone' => (string)$r['temp_zone'],
                    'logistics_no' => (string)$r['logistics_no'],
                ];
            }
        }

        // 商户端只保留本商户的行
        if ($merId > 0) {
            $items = array_values(array_filter($items, static fn($i) => (int)$i['mer_id'] === $merId));
            $orders = array_values(array_filter($orders, static fn($o) => (int)$o['mer_id'] === $merId));
        }
        if (!$items) {
            throw new PrintException(PrintErrorCode::DOC_EMPTY, '批次内没有可打印的商品行（可能尚未打单/登记标签）');
        }

        $orderRows = [];
        $sumQty = 0;
        $sumWeight = 0.0;
        foreach ($items as $i) {
            $sumQty += (int)$i['qty'];
            $sumWeight += (float)$i['weight_kg'];
        }
        foreach ($orders as $o) {
            $orderRows[] = [
                'order_sn' => (string)$o['order_sn'],
                'mer_id' => (int)$o['mer_id'],
                'mer_name' => $merMap[(int)$o['mer_id']] ?? '',
                'total_num' => (int)$o['total_num'],
                'pay_price' => (float)$o['pay_price'],
                'recipient' => $this->maskName((string)($o['real_name'] ?? '')),
                'phone' => $this->maskPhone((string)($o['user_phone'] ?? '')),
                'address' => $this->clip((string)($o['user_address'] ?? ''), 40),
                'create_time' => (string)($o['create_time'] ?? ''),
            ];
        }

        return [
            'doc_type' => (string)($opt['doc_type'] ?? 'pick'),
            'paper' => (string)($opt['paper'] ?? 'a4'),
            'biz_type' => 'batch',
            'doc_no' => $batchNo,
            'batch' => [
                'batch_no' => (string)$batch['batch_no'],
                'delivery_date' => (string)$batch['delivery_date'],
                'session' => (string)$batch['session'],
                'session_name' => self::SESSIONS[(string)$batch['session']] ?? (string)$batch['session'],
                'station_code' => (string)$batch['station_code'],
                'station_name' => (string)$batch['station_name'],
                'route_line' => (string)$batch['route_line'],
                'temp_zone' => (string)$batch['temp_zone'],
                'temp_zone_name' => self::TEMP_ZONES[(string)$batch['temp_zone']] ?? (string)$batch['temp_zone'],
                'courier' => (string)$batch['courier'],
                'courier_phone' => (string)$batch['courier_phone'],
                'courier_company' => (string)$batch['courier_company'],
                'vehicle' => (string)$batch['vehicle'],
                'status' => (string)$batch['status'],
                'handover_temp_c' => $batch['handover_temp_c'],
                'handover_temp_ok' => $batch['handover_temp_ok'],
                'depart_at' => (string)($batch['depart_at'] ?? ''),
            ],
            'merchants' => array_values(array_intersect_key($merMap, array_flip(array_map(
                static fn($i) => (int)$i['mer_id'],
                $items
            )))),
            'items' => $items,
            'orders' => $orderRows,
            'totals' => [
                'order_count' => count($orderRows),
                'item_count' => count($items),
                'piece_count' => $sumQty,
                'weight_kg' => round($sumWeight, 2),
            ],
            'qr_content' => $batchNo,
        ];
    }

    /** 订单快照：单订单（回单/拣货单小票场景；同城标签 label 需完整收件信息） */
    protected function snapshotOrder(string $orderSn, array $opt): array
    {
        $order = Db::name('store_order')->where('order_sn', $orderSn)->find();
        if (!$order) {
            throw new PrintException(PrintErrorCode::DOC_NOT_FOUND, '订单不存在：' . $orderSn);
        }
        $merId = (int)($opt['mer_id'] ?? 0);
        if ($merId > 0 && (int)$order['mer_id'] !== $merId) {
            throw new PrintException(PrintErrorCode::DOC_NOT_FOUND, '只能打印本品牌的订单');
        }
        $merMap = $this->merchantNames([(int)$order['mer_id']]);
        $isLabelDoc = (string)($opt['doc_type'] ?? '') === 'label';

        $tags = Db::name('msd_logistics_tag')->where('order_sn', $orderSn)
            ->whereIn('status', ['created', 'printed', 'scanned'])
            ->order('tag_seq asc,tag_id asc')->select()->toArray();

        $items = [];
        foreach ($tags as $t) {
            if ((string)$t['code_kind'] !== 'tag') continue;
            $items[] = [
                'order_sn' => $orderSn,
                'mer_id' => (int)$order['mer_id'],
                'mer_name' => $merMap[(int)$order['mer_id']] ?? '',
                'product_name' => (string)$t['product_name'],
                'spec' => (string)$t['spec'],
                'qty' => max(0, (int)$t['qty']),
                'unit' => '件',
                'weight_kg' => (float)$t['weight_per_unit'],
                'temp_zone' => (string)$t['temp_zone'],
                'logistics_no' => (string)$t['logistics_no'],
            ];
        }
        if (!$items) {
            // 兜底：无件码时按订单整单一行，数量=订单件数
            $items[] = [
                'order_sn' => $orderSn,
                'mer_id' => (int)$order['mer_id'],
                'mer_name' => $merMap[(int)$order['mer_id']] ?? '',
                'product_name' => '整单（未登记件码）',
                'spec' => '',
                'qty' => max(1, (int)$order['total_num']),
                'unit' => '件',
                'weight_kg' => 0.0,
                'temp_zone' => '',
                'logistics_no' => (string)($tags[0]['logistics_no'] ?? ''),
            ];
        }

        $sumQty = 0;
        $sumWeight = 0.0;
        foreach ($items as $i) {
            $sumQty += (int)$i['qty'];
            $sumWeight += (float)$i['weight_kg'];
        }
        $orderRow = [
            'order_sn' => $orderSn,
            'mer_id' => (int)$order['mer_id'],
            'mer_name' => $merMap[(int)$order['mer_id']] ?? '',
            'total_num' => (int)$order['total_num'],
            'pay_price' => (float)$order['pay_price'],
            'recipient' => $isLabelDoc ? (string)($order['real_name'] ?? '') : $this->maskName((string)($order['real_name'] ?? '')),
            'phone' => $isLabelDoc ? (string)($order['user_phone'] ?? '') : $this->maskPhone((string)($order['user_phone'] ?? '')),
            'address' => $isLabelDoc ? (string)($order['user_address'] ?? '') : $this->clip((string)($order['user_address'] ?? ''), 40),
            'create_time' => (string)($order['create_time'] ?? ''),
        ];

        // 同城标签（label）：来自 B3 单据码行（tag_seq=0/order 行），拿完整收件信息与二维码内容
        $tag0 = null;
        foreach ($tags as $t) {
            if ((int)($t['tag_seq'] ?? 0) === 0) { $tag0 = $t; break; }
        }
        if (!$tag0 && $tags) $tag0 = $tags[0];
        $labelQty = $tag0 ? max(1, (int)$tag0['qty']) : max(1, (int)$order['total_num']);
        $weightPerUnit = $tag0 ? (float)$tag0['weight_per_unit'] : 0.0;
        $labelWeight = round($labelQty * $weightPerUnit, 2);
        $labelTemp = (string)($tag0['temp_zone'] ?? ($items[0]['temp_zone'] ?? 'frozen'));
        $labelProduct = $tag0 ? (string)$tag0['product_name'] : (string)($items[0]['product_name'] ?? '');
        $labelSpec = $tag0 ? (string)$tag0['spec'] : (string)($items[0]['spec'] ?? '');
        $labelLogisticsNo = $tag0 ? (string)($tag0['logistics_no'] ?? '') : '';
        $labelTagNo = $tag0 ? (string)($tag0['tag_no'] ?? '') : '';
        $labelQr = $tag0 ? (string)($tag0['qr_payload'] ?? '') : '';
        $stationName = '';
        $routeLine = '';
        $batchNo = trim((string)($order['logistics_batch_no'] ?? ''));
        if ($batchNo === '' && $tag0) $batchNo = trim((string)($tag0['batch_no'] ?? ''));
        if ($batchNo !== '') {
            try {
                $batchRow = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)
                    ->field('station_name,route_line')->find();
                if ($batchRow) {
                    $stationName = (string)($batchRow['station_name'] ?? '');
                    $routeLine = (string)($batchRow['route_line'] ?? '');
                }
            } catch (\Throwable $e) {
            }
        }
        $labelInfo = [
            'order_sn' => $orderSn,
            'mer_name' => $merMap[(int)$order['mer_id']] ?? '',
            'temp_zone' => $labelTemp !== '' ? $labelTemp : 'frozen',
            'product_name' => $labelProduct,
            'spec' => $labelSpec,
            'qty' => $labelQty,
            'weight_kg' => $labelWeight,
            'receiver_name' => (string)($order['real_name'] ?? ''),
            'receiver_phone' => (string)($order['user_phone'] ?? ''),
            'receiver_address' => (string)($order['user_address'] ?? ''),
            'logistics_no' => $labelLogisticsNo !== '' ? $labelLogisticsNo : (string)($order['logistics_no'] ?? ''),
            'tag_no' => $labelTagNo !== '' ? $labelTagNo : $orderSn,
            'qr_content' => $labelQr !== '' ? $labelQr : $orderSn,
            'station_name' => $stationName,
            'route_line' => $routeLine,
        ];

        return [
            'doc_type' => (string)($opt['doc_type'] ?? 'receipt'),
            'paper' => (string)($opt['paper'] ?? 'a4'),
            'biz_type' => 'order',
            'doc_no' => $orderSn,
            'batch' => [],
            'merchants' => [$orderRow['mer_id'] => $orderRow['mer_name']],
            'items' => $items,
            'orders' => [$orderRow],
            'totals' => [
                'order_count' => 1,
                'item_count' => count($items),
                'piece_count' => $sumQty,
                'weight_kg' => round($sumWeight, 2),
            ],
            'qr_content' => $labelQr !== '' ? $labelQr : $orderSn,
            'label_info' => $labelInfo,
        ];
    }

    // ==================================================================
    // 2. 渲染
    // ==================================================================

    /**
     * 渲染单据内容
     * @param array  $doc  数据快照（snapshot() 的返回）
     * @param string $paper a4 / mm80 / mm58
     * @param array  $meta ['printed_at'=>'2026-12-18 11:40:00','printed_by'=>'张三','printer_name'=>'P-01','task_no'=>'PT...']
     * @return array{format:string,content:string,doc_no:string,doc_type:string,paper:string,rows:int}
     */
    public function render(array $doc, string $paper, array $meta = []): array
    {
        $docType = (string)($doc['doc_type'] ?? 'pick');
        $paper = strtolower($paper);
        if (!isset(self::DOC_TYPES[$docType])) {
            throw new PrintException(PrintErrorCode::TEMPLATE_UNSUPPORTED, '未知单据类型：' . $docType);
        }
        if (!in_array($paper, self::DOC_PAPERS[$docType], true)) {
            throw new PrintException(
                PrintErrorCode::TEMPLATE_UNSUPPORTED,
                self::DOC_TYPES[$docType] . ' 不支持 ' . (self::PAPER_NAMES[$paper] ?? $paper) . ' 纸型'
            );
        }
        $meta = array_merge([
            'printed_at' => date('Y-m-d H:i:s'),
            'printed_by' => '',
            'printer_name' => '',
            'task_no' => '',
            'reprint' => 0,
        ], $meta);
        $orientation = strtolower(trim((string)($meta['orientation'] ?? 'portrait')));
        if (!in_array($orientation, ['portrait', 'landscape'], true)) $orientation = 'portrait';

        // 2026-12-30：不干胶标签（40×60 / 50×70）→ HTML 标签页（浏览器打印 / 平台预览）
        if (self::isLabelPaper($paper)) {
            [$wmm, $hmm] = self::labelDims($paper, $orientation);
            return [
                'format' => 'html',
                'content' => $this->renderHtmlLabel($doc, $paper, $meta, $orientation),
                'doc_no' => (string)$doc['doc_no'],
                'doc_type' => $docType,
                'paper' => $paper,
                'orientation' => $orientation,
                'width_mm' => $wmm,
                'height_mm' => $hmm,
                'rows' => 1,
            ];
        }

        if ($paper === 'a4') {
            $content = $this->renderA4($doc, $meta);
            return [
                'format' => 'html',
                'content' => $content,
                'doc_no' => (string)$doc['doc_no'],
                'doc_type' => $docType,
                'paper' => $paper,
                'rows' => count($doc['items'] ?? []),
            ];
        }
        $content = $this->renderText($doc, $paper, $meta);
        return [
            'format' => 'text',
            'content' => $content,
            'doc_no' => (string)$doc['doc_no'],
            'doc_type' => $docType,
            'paper' => $paper,
            'rows' => count($doc['items'] ?? []),
        ];
    }

    // ---------------- A4 HTML ----------------

    protected function renderA4(array $doc, array $meta): string
    {
        $docType = (string)$doc['doc_type'];
        $body = $docType === 'pick' ? $this->a4PickBody($doc, $meta)
            : ($docType === 'handover' ? $this->a4HandoverBody($doc, $meta) : $this->a4ReceiptBody($doc, $meta));
        $title = self::DOC_TYPES[$docType];

        return '<!DOCTYPE html>' . "\n"
            . '<html lang="zh-CN"><head><meta charset="utf-8">'
            . '<title>' . htmlspecialchars($title . ' ' . (string)$doc['doc_no'], ENT_QUOTES, 'UTF-8') . '</title>'
            . '<style>
@page { size: A4 portrait; margin: 12mm 10mm; }
* { box-sizing: border-box; }
body { font-family: "Microsoft YaHei","PingFang SC","Noto Sans CJK SC",sans-serif; color:#000; font-size:12px; margin:0; }
.sheet { width:190mm; margin:0 auto; padding:4mm 2mm; }
.hd { display:flex; align-items:flex-start; justify-content:space-between; border-bottom:1.5px solid #000; padding-bottom:6px; }
.hd h1 { font-size:20px; letter-spacing:4px; margin:0 0 4px; }
.hd .sub { font-size:11px; color:#333; }
.hd .qr { text-align:center; width:34mm; }
.hd .qr svg { width:30mm; height:30mm; }
.hd .qr .cap { font-size:9px; line-height:1.2; word-break:break-all; }
.badge-reprint { display:inline-block; border:1px solid #000; padding:0 4px; font-size:10px; margin-left:6px; }
.meta { display:flex; flex-wrap:wrap; margin:6px 0 8px; font-size:11.5px; }
.meta div { width:33.33%; padding:2px 0; }
.meta b { font-weight:600; }
table { width:100%; border-collapse:collapse; font-size:11.5px; }
th,td { border:1px solid #000; padding:4px 5px; vertical-align:middle; }
th { background:#eee; font-weight:600; text-align:center; }
td.c { text-align:center; } td.r { text-align:right; }
.totals { margin-top:8px; font-size:12px; font-weight:600; }
.sign { display:flex; gap:14mm; margin-top:12mm; font-size:11.5px; }
.sign div { flex:1; border-top:1px solid #000; padding-top:4px; }
.ft { margin-top:10mm; font-size:10px; color:#444; display:flex; justify-content:space-between; border-top:1px dashed #666; padding-top:4px; }
.pagebreak { page-break-after: always; }
</style></head><body><div class="sheet">'
            . $body
            . '<div class="ft"><span>单据号：' . htmlspecialchars((string)$doc['doc_no'], ENT_QUOTES, 'UTF-8')
            . ' · 任务号：' . htmlspecialchars((string)$meta['task_no'], ENT_QUOTES, 'UTF-8')
            . '</span><span>打印时间：' . htmlspecialchars((string)$meta['printed_at'], ENT_QUOTES, 'UTF-8')
            . ' · 打印人：' . htmlspecialchars((string)($meta['printed_by'] ?: '—'), ENT_QUOTES, 'UTF-8')
            . ' · 打印机：' . htmlspecialchars((string)($meta['printer_name'] ?: '—'), ENT_QUOTES, 'UTF-8')
            . '</span></div>'
            . '</div></body></html>';
    }

    protected function a4Head(array $doc, array $meta, string $title, string $sub, string $reprintLabel = ''): string
    {
        $qrSvg = $this->qr->svg((string)($doc['qr_content'] ?? $doc['doc_no']));
        $badge = $reprintLabel !== '' ? '<span class="badge-reprint">补打 · ' . htmlspecialchars($reprintLabel, ENT_QUOTES, 'UTF-8') . '</span>' : '';
        return '<div class="hd"><div><h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . $badge . '</h1>'
            . '<div class="sub">' . htmlspecialchars($sub, ENT_QUOTES, 'UTF-8') . '</div>'
            . '<div class="sub">单号：' . htmlspecialchars((string)$doc['doc_no'], ENT_QUOTES, 'UTF-8') . '</div></div>'
            . '<div class="qr">' . $qrSvg . '<div class="cap">扫码=' . htmlspecialchars((string)($doc['qr_content'] ?? $doc['doc_no']), ENT_QUOTES, 'UTF-8') . '</div></div></div>';
    }

    protected function a4Meta(array $pairs): string
    {
        $out = '<div class="meta">';
        foreach ($pairs as $k => $v) {
            $out .= '<div><b>' . htmlspecialchars((string)$k, ENT_QUOTES, 'UTF-8') . '：</b>'
                . htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8') . '</div>';
        }
        return $out . '</div>';
    }

    protected function a4PickBody(array $doc, array $meta): string
    {
        $b = (array)($doc['batch'] ?? []);
        $t = (array)($doc['totals'] ?? []);
        $merNames = implode('、', array_filter(array_map('strval', (array)($doc['merchants'] ?? []))));
        $html = $this->a4Head($doc, $meta, '拣 货 单', '仓内作业单据（不含金额）', !empty($meta['reprint']) ? (string)($meta['reprint_label'] ?? '') : '');
        $html .= $this->a4Meta([
            '批次号' => (string)($b['batch_no'] ?? $doc['doc_no']),
            '配送日期/班次' => (string)($b['delivery_date'] ?? '') . ' ' . (string)($b['session_name'] ?? ''),
            '站区/线路' => (string)($b['station_name'] ?? '') . ' ' . (string)($b['route_line'] ?? ''),
            '温区' => (string)($b['temp_zone_name'] ?? ''),
            '商户' => $merNames !== '' ? $merNames : '—',
            '承运人/车牌' => (string)($b['courier'] ?? '—') . ' / ' . (string)($b['vehicle'] ?? '—'),
        ]);
        $html .= '<table><thead><tr><th style="width:8%">序号</th><th style="width:34%">商品名称</th>'
            . '<th style="width:16%">规格</th><th style="width:10%">数量</th><th style="width:8%">单位</th>'
            . '<th style="width:24%">订单号（商户）</th></tr></thead><tbody>';
        $i = 0;
        foreach ((array)($doc['items'] ?? []) as $row) {
            $i++;
            $html .= '<tr><td class="c">' . $i . '</td>'
                . '<td>' . htmlspecialchars((string)$row['product_name'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td class="c">' . htmlspecialchars((string)($row['spec'] ?: '—'), ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td class="c">' . (int)$row['qty'] . '</td>'
                . '<td class="c">' . htmlspecialchars((string)$row['unit'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td>' . htmlspecialchars((string)$row['order_sn'], ENT_QUOTES, 'UTF-8')
                . ($row['mer_name'] !== '' ? '（' . htmlspecialchars((string)$row['mer_name'], ENT_QUOTES, 'UTF-8') . '）' : '') . '</td></tr>';
        }
        $html .= '</tbody></table>';
        $html .= '<div class="totals">合计：订单 ' . (int)($t['order_count'] ?? 0) . ' 单 / 商品行 ' . (int)($t['item_count'] ?? 0)
            . ' 行 / 件数 ' . (int)($t['piece_count'] ?? 0) . ' 件 / 净重 ' . number_format((float)($t['weight_kg'] ?? 0), 2) . ' kg</div>';
        $html .= $this->a4Sign(['拣货人（签字/时间）', '复核人（签字/时间）']);
        return $html;
    }

    protected function a4HandoverBody(array $doc, array $meta): string
    {
        $b = (array)($doc['batch'] ?? []);
        $t = (array)($doc['totals'] ?? []);
        $merNames = implode('、', array_filter(array_map('strval', (array)($doc['merchants'] ?? []))));
        $temp = $b['handover_temp_c'] === null || $b['handover_temp_c'] === ''
            ? '待测'
            : ((string)$b['handover_temp_c'] . ' ℃ ' . ((int)($b['handover_temp_ok'] ?? 0) === 1 ? '（合格）' : '（超标）'));
        $html = $this->a4Head($doc, $meta, '交 接 单', '仓配交接凭证（双方签字）', !empty($meta['reprint']) ? (string)($meta['reprint_label'] ?? '') : '');
        $html .= $this->a4Meta([
            '批次号' => (string)($b['batch_no'] ?? $doc['doc_no']),
            '配送日期/班次' => (string)($b['delivery_date'] ?? '') . ' ' . (string)($b['session_name'] ?? ''),
            '站区/线路' => (string)($b['station_name'] ?? '') . ' ' . (string)($b['route_line'] ?? ''),
            '温区' => (string)($b['temp_zone_name'] ?? ''),
            '商户' => $merNames !== '' ? $merNames : '—',
            '承运商' => (string)($b['courier_company'] ?? '—'),
            '承运人/电话' => (string)($b['courier'] ?? '—') . ' / ' . $this->maskPhone((string)($b['courier_phone'] ?? '')),
            '车牌号' => (string)($b['vehicle'] ?? '—'),
            '交接测温' => $temp,
        ]);
        $html .= '<table><thead><tr><th style="width:8%">序号</th><th style="width:22%">订单号</th>'
            . '<th style="width:26%">商户</th><th style="width:10%">件数</th>'
            . '<th style="width:34%">收货人（脱敏）</th></tr></thead><tbody>';
        $i = 0;
        foreach ((array)($doc['orders'] ?? []) as $o) {
            $i++;
            $html .= '<tr><td class="c">' . $i . '</td>'
                . '<td>' . htmlspecialchars((string)$o['order_sn'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td>' . htmlspecialchars((string)($o['mer_name'] ?: '—'), ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td class="c">' . (int)$o['total_num'] . '</td>'
                . '<td>' . htmlspecialchars((string)$o['recipient'], ENT_QUOTES, 'UTF-8') . ' / '
                . htmlspecialchars((string)$o['phone'], ENT_QUOTES, 'UTF-8') . '</td></tr>';
        }
        $html .= '</tbody></table>';
        $html .= '<div class="totals">合计：订单 ' . (int)($t['order_count'] ?? 0) . ' 单 / 件数 ' . (int)($t['piece_count'] ?? 0)
            . ' 件 / 净重 ' . number_format((float)($t['weight_kg'] ?? 0), 2) . ' kg</div>';
        $html .= $this->a4Sign(['交付方（仓/分拣）签字/时间', '承运方（邮政）签字/时间']);
        $html .= '<div style="margin-top:6mm;font-size:10.5px;">备注：本单为交接凭证，双方签字后生效；温度超标须拒绝交接并上报主管。</div>';
        return $html;
    }

    protected function a4ReceiptBody(array $doc, array $meta): string
    {
        $b = (array)($doc['batch'] ?? []);
        $t = (array)($doc['totals'] ?? []);
        $merNames = implode('、', array_filter(array_map('strval', (array)($doc['merchants'] ?? []))));
        $html = $this->a4Head($doc, $meta, '回 单', '送达签收凭证', !empty($meta['reprint']) ? (string)($meta['reprint_label'] ?? '') : '');
        $html .= $this->a4Meta([
            '单据号' => (string)$doc['doc_no'],
            '批次/班次' => (string)($b['batch_no'] ?? '—') . ' ' . (string)($b['session_name'] ?? ''),
            '商户' => $merNames !== '' ? $merNames : '—',
            '配送日期' => (string)($b['delivery_date'] ?? ''),
            '承运人' => (string)($b['courier'] ?? '—'),
            '合计' => '订单 ' . (int)($t['order_count'] ?? 0) . ' 单 / 件数 ' . (int)($t['piece_count'] ?? 0) . ' 件',
        ]);
        $html .= '<table><thead><tr><th style="width:6%">序</th><th style="width:22%">订单号</th><th style="width:20%">商户</th>'
            . '<th style="width:8%">件数</th><th style="width:10%">实付</th><th style="width:16%">收货人</th>'
            . '<th style="width:18%">签收（签/时间）</th></tr></thead><tbody>';
        $i = 0;
        foreach ((array)($doc['orders'] ?? []) as $o) {
            $i++;
            $html .= '<tr><td class="c">' . $i . '</td>'
                . '<td>' . htmlspecialchars((string)$o['order_sn'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td>' . htmlspecialchars((string)($o['mer_name'] ?: '—'), ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td class="c">' . (int)$o['total_num'] . '</td>'
                . '<td class="r">' . number_format((float)$o['pay_price'], 2) . '</td>'
                . '<td>' . htmlspecialchars((string)$o['recipient'], ENT_QUOTES, 'UTF-8') . '<br>'
                . htmlspecialchars((string)$o['phone'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td></td></tr>';
        }
        $html .= '</tbody></table>';
        $html .= '<div class="totals">合计件数：' . (int)($t['piece_count'] ?? 0) . ' 件</div>';
        $html .= $this->a4Sign(['送货人（签字/时间）', '收货人（签字/时间）']);
        $html .= '<div style="margin-top:6mm;font-size:10.5px;">备注：签收即视为货物外观完好、数量相符；如有差异请在签收前注明并拍照。</div>';
        return $html;
    }

    protected function a4Sign(array $titles): string
    {
        $html = '<div class="sign">';
        foreach ($titles as $t) {
            $html .= '<div>' . htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8') . '：</div>';
        }
        return $html . '</div>';
    }

    // ---------------- 80mm / 58mm 文本（飞鹅标记 / 纯文本） ----------------

    // ---------------- 不干胶标签（40×60 / 50×70，横竖自适应） ----------------

    /** 不干胶标签 HTML（浏览器打印 / 平台预览）：按纸型与横竖排版，字号随纸张大小自适应 */
    protected function renderHtmlLabel(array $doc, string $paper, array $meta, string $orientation): string
    {
        $li = (array)($doc['label_info'] ?? []);
        [$w, $h] = self::labelDims($paper, $orientation);
        $tzMap = ['frozen' => '冷冻', 'chill' => '冷藏', 'ambient' => '常温'];
        $zone = (string)($li['temp_zone'] ?? 'frozen');
        $zoneText = $tzMap[$zone] ?? ($zone !== '' ? $zone : '冷冻');
        $e = static function ($v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };
        $minSide = min($w, $h);
        $base = round(max(5.0, min(8.2, $minSide / 6.8)), 2);
        $prod = round($base * 1.25, 2);
        $head = round($base * 1.08, 2);
        $foot = round($base * 0.86, 2);
        $qrMm = (int)max(11, round($minSide * 0.32));
        $pad = $w <= 40 ? '1.2mm' : '1.5mm';
        $merName = (string)($li['mer_name'] ?? '') !== '' ? (string)$li['mer_name'] : '每食达';
        $spec = trim((string)($li['spec'] ?? ''));
        $product = trim((string)($li['product_name'] ?? '') . ($spec !== '' ? ' ' . $spec : ''));
        $receiver = trim((string)($li['receiver_name'] ?? '') . ' ' . (string)($li['receiver_phone'] ?? ''));
        $addr = (string)($li['receiver_address'] ?? '');
        $station = trim((string)($li['station_name'] ?? '') . ' ' . (string)($li['route_line'] ?? ''));
        $orderSn = (string)($li['order_sn'] ?? ($doc['doc_no'] ?? ''));
        $logisticsNo = (string)($li['logistics_no'] ?? '');
        $tagNo = (string)($li['tag_no'] ?? $orderSn);
        $qrContent = (string)($li['qr_content'] ?? ($doc['qr_content'] ?? $orderSn));
        $qrSvg = $this->qr->svg($qrContent);
        $reprint = !empty($meta['reprint'])
            ? '<div class="lb-reprint">[补打' . $e($meta['reprint_label'] ?? '') . ']</div>'
            : '';
        $qtyText = (int)($li['qty'] ?? 0) . ' 件 · ' . number_format((float)($li['weight_kg'] ?? 0), 2, '.', '') . ' kg';
        $footParts = ['单号 ' . $orderSn];
        if ($logisticsNo !== '') $footParts[] = '物流 ' . $logisticsNo;
        $footParts[] = '标签 ' . $tagNo;
        $footHtml = '';
        foreach ($footParts as $fp) $footHtml .= '<span>' . $e($fp) . '</span>';

        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>同城标签 ' . $e($orderSn) . '</title><style>'
            . '@page{size:' . $w . 'mm ' . $h . 'mm;margin:0}'
            . '*{box-sizing:border-box}html,body{margin:0;padding:0}'
            . 'body{font-family:"Microsoft YaHei",Arial,sans-serif;color:#000;-webkit-print-color-adjust:exact;print-color-adjust:exact}'
            . '.lb{width:' . $w . 'mm;height:' . $h . 'mm;padding:' . $pad . ';overflow:hidden;display:flex;flex-direction:column;gap:0.45mm;font-size:' . $base . 'pt;page-break-after:always;break-after:page}'
            . '.lb:last-child{page-break-after:auto;break-after:auto}'
            . '.lb-top{display:flex;justify-content:space-between;gap:1mm;font-size:1.08em;font-weight:700;border-bottom:0.25mm solid #000;padding-bottom:0.35mm;line-height:1.15;flex-shrink:0}'
            . '.lb-top .mer{overflow:hidden;white-space:nowrap;text-overflow:ellipsis}'
            . '.lb-top .tz{flex-shrink:0}'
            . '.lb-body{flex:1;min-height:0;display:flex;gap:1mm;overflow:hidden}'
            . '.lb-main{flex:1;min-width:0;display:flex;flex-direction:column;gap:0.25mm;overflow:hidden}'
            . '.lb-prod{font-size:1.25em;font-weight:700;line-height:1.16;overflow:hidden;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical}'
            . '.lb-qty{font-size:1em;font-weight:700;line-height:1.16}'
            . '.lb-addr{font-size:1em;line-height:1.22;overflow:hidden}'
            . '.lb-station{font-size:.86em;line-height:1.2;overflow:hidden}'
            . '.lb-qr{width:' . $qrMm . 'mm;height:' . $qrMm . 'mm;flex-shrink:0;align-self:center;display:flex;align-items:center;justify-content:center}'
            . '.lb-qr svg{width:100%;height:100%;display:block}'
            . '.lb-qr .qr-fallback{font-size:4pt;text-align:center;word-break:break-all}'
            . '.lb-ft{flex-shrink:0;border-top:0.2mm dashed #000;padding-top:0.35mm;font-size:.86em;line-height:1.2;display:flex;flex-wrap:wrap;gap:0 1.5mm;overflow:hidden}'
            . '.lb-reprint{font-size:.86em;font-weight:700;flex-shrink:0}'
            . '@media screen{body{background:#eef1f5;padding:6mm}.lb{background:#fff;margin:0 auto 5mm;box-shadow:0 1px 5px rgba(0,0,0,.22)}}'
            . '</style></head><body><div class="lb">'
            . '<div class="lb-top"><span class="mer">' . $e($merName) . '</span><span class="tz">' . $e($zoneText) . '</span></div>'
            . $reprint
            . '<div class="lb-body"><div class="lb-main">'
            . '<div class="lb-prod">' . $e($product) . '</div>'
            . '<div class="lb-qty">' . $e($qtyText) . '</div>'
            . '<div class="lb-addr">' . $e($receiver) . '<br>' . $e($addr) . '</div>'
            . ($station !== '' ? '<div class="lb-station">站区 ' . $e($station) . '</div>' : '')
            . '</div><div class="lb-qr">' . $qrSvg . '</div></div>'
            . '<div class="lb-ft">' . $footHtml . '</div>'
            . '</div>'
            . '<script>(function(){document.querySelectorAll(".lb").forEach(function(el){var fs=parseFloat(getComputedStyle(el).fontSize)||14;var g=0;function need(){var m=el.querySelector(".lb-main");return (m&&m.scrollHeight>m.clientHeight+1)||el.scrollHeight>el.clientHeight+1;}while(need()&&fs>6&&g++<40){fs=Math.max(6,fs-0.5);el.style.fontSize=fs+"px";}});})();</script></body></html>';
    }

    /**
     * 飞鹅标签机内容（Open_printLabelMsg 指令：SIZE / TEXT / QR；1mm=8dots）
     * 40×60 竖版 → SIZE 40,60；横版 → 60,40；50×70 竖版 → 50,70；横版 → 70,50。
     */
    public function renderFeieLabel(array $doc, string $paper, array $meta = [], string $orientation = 'portrait'): string
    {
        $li = (array)($doc['label_info'] ?? []);
        [$wmm, $hmm] = self::labelDims($paper, $orientation);
        $cw = $wmm * 8;
        $ch = $hmm * 8;
        $margin = 8;
        $lineH = 26;
        $fontDots = 24;
        $asciiDots = 12;
        $maxDots = $cw - $margin * 2;
        $tzMap = ['frozen' => '冷冻', 'chill' => '冷藏', 'ambient' => '常温'];
        $zone = (string)($li['temp_zone'] ?? 'frozen');
        $zoneText = $tzMap[$zone] ?? ($zone !== '' ? $zone : '冷冻');
        $merName = (string)($li['mer_name'] ?? '') !== '' ? (string)$li['mer_name'] : '每食达';
        $spec = trim((string)($li['spec'] ?? ''));
        $product = trim((string)($li['product_name'] ?? '') . ($spec !== '' ? ' ' . $spec : ''));
        $receiver = trim((string)($li['receiver_name'] ?? '') . ' ' . (string)($li['receiver_phone'] ?? ''));
        $addr = (string)($li['receiver_address'] ?? '');
        $station = trim((string)($li['station_name'] ?? '') . ' ' . (string)($li['route_line'] ?? ''));
        $orderSn = (string)($li['order_sn'] ?? ($doc['doc_no'] ?? ''));
        $logisticsNo = (string)($li['logistics_no'] ?? '');
        $tagNo = (string)($li['tag_no'] ?? $orderSn);
        $qrContent = trim((string)($li['qr_content'] ?? ($doc['qr_content'] ?? $orderSn)));
        if ($qrContent === '') $qrContent = $orderSn;

        $qSize = (int)(round(min($cw, $ch) * 0.30 / 8) * 8);
        $qSize = max(72, $qSize);
        $gap = 8;
        $footMaxDots = max(80, $cw - $margin * 2 - $qSize - $gap);

        $mainLines = [];
        $pushWrapped = static function (string $text, int $dots) use (&$mainLines, $fontDots, $asciiDots) {
            $text = trim($text);
            if ($text === '') return;
            foreach (self::wrapDots($text, $dots, $fontDots, $asciiDots) as $ln) $mainLines[] = $ln;
        };
        $pushWrapped($merName . '  ' . $zoneText, $maxDots);
        if (!empty($meta['reprint'])) {
            $pushWrapped('[补打' . (string)($meta['reprint_label'] ?? '') . ']', $maxDots);
        }
        $pushWrapped($product, $maxDots);
        $pushWrapped((int)($li['qty'] ?? 0) . '件 ' . number_format((float)($li['weight_kg'] ?? 0), 2, '.', '') . 'kg', $maxDots);
        $pushWrapped('收货 ' . $receiver, $maxDots);
        $pushWrapped('地址 ' . $addr, $maxDots);
        if ($station !== '') $pushWrapped('站区 ' . $station, $maxDots);

        $footTexts = ['单号 ' . $orderSn];
        if ($logisticsNo !== '') $footTexts[] = '物流 ' . $logisticsNo;
        $footTexts[] = '标签 ' . $tagNo;
        $footLines = [];
        foreach ($footTexts as $ft) {
            foreach (self::wrapDots($ft, $footMaxDots, $fontDots, $asciiDots) as $ln) $footLines[] = $ln;
        }
        $footH = count($footLines) * $lineH;
        $bottomH = max($qSize, $footH);
        $mainBottom = $ch - $margin - $bottomH - $gap;
        $maxMain = max(1, (int)floor(($mainBottom - $margin + ($lineH - $fontDots)) / $lineH));
        if (count($mainLines) > $maxMain) {
            $kept = array_slice($mainLines, 0, $maxMain);
            $last = (string)array_pop($kept);
            $kept[] = self::clipDots($last, $maxDots - $fontDots, $fontDots, $asciiDots) . '…';
            $mainLines = $kept;
        }

        $esc = static function (string $s): string {
            $s = str_replace(["\r", "\n", "\t"], ' ', $s);
            return str_replace(['<', '>'], ['&lt;', '&gt;'], $s);
        };
        $out = '<SIZE>' . $wmm . ',' . $hmm . '</SIZE><DIRECTION>1</DIRECTION>';
        $y = $margin;
        foreach ($mainLines as $ln) {
            $out .= '<TEXT x="' . $margin . '" y="' . $y . '" font="12" w="1" h="1" r="0">' . $esc($ln) . '</TEXT>';
            $y += $lineH;
        }
        $fy = $ch - $margin - $bottomH;
        foreach ($footLines as $ln) {
            $out .= '<TEXT x="' . $margin . '" y="' . $fy . '" font="12" w="1" h="1" r="0">' . $esc($ln) . '</TEXT>';
            $fy += $lineH;
        }
        $qx = $cw - $margin - $qSize;
        $qy = $ch - $margin - $qSize;
        $qw = $qSize <= 96 ? 3 : 4;
        $out .= '<QR x="' . $qx . '" y="' . $qy . '" e="L" w="' . $qw . '">' . $esc($qrContent) . '</QR>';

        return $out;
    }

    /** 按点阵宽度折行（中文 24dots / ASCII 12dots，font=12 简体中文） */
    private static function wrapDots(string $text, int $maxDots, int $fontDots = 24, int $asciiDots = 12): array
    {
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        if ($text === '') return [];
        $maxDots = max($fontDots, $maxDots);
        $lines = [];
        $cur = '';
        $curW = 0;
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $ch) {
            $w = strlen($ch) === 1 ? $asciiDots : $fontDots;
            if ($curW + $w > $maxDots && $cur !== '') {
                $lines[] = $cur;
                $cur = '';
                $curW = 0;
            }
            $cur .= $ch;
            $curW += $w;
        }
        if ($cur !== '') $lines[] = $cur;
        return $lines;
    }

    /** 按点阵宽度截断（不超宽） */
    private static function clipDots(string $text, int $maxDots, int $fontDots = 24, int $asciiDots = 12): string
    {
        $maxDots = max(0, $maxDots);
        $out = '';
        $w = 0;
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $ch) {
            $cw = strlen($ch) === 1 ? $asciiDots : $fontDots;
            if ($w + $cw > $maxDots) break;
            $out .= $ch;
            $w += $cw;
        }
        return $out;
    }

    /**
     * 同城标签（58mm 小票版式，飞鹅标记）：品牌/温区、商品规格、件数重量、收货人电话地址、订单号/物流号、二维码
     * 数据来自 snapshotOrder() 的 label_info（B3 单据码行 + 订单完整收件信息）
     */
    protected function renderTextLabel(array $doc, int $width, array $meta): string
    {
        $li = (array)($doc['label_info'] ?? []);
        $tzMap = ['frozen' => '冷冻', 'chill' => '冷藏', 'ambient' => '常温'];
        $zone = (string)($li['temp_zone'] ?? 'frozen');
        $zoneText = $tzMap[$zone] ?? ($zone !== '' ? $zone : '冷冻');
        $orderSn = (string)($li['order_sn'] ?? ($doc['doc_no'] ?? ''));
        $lines = [];
        $lines[] = '<C><B>每食达 · 同城配送标签</B></C>';
        if (!empty($meta['reprint'])) {
            $lines[] = '<C>[补打' . (string)($meta['reprint_label'] ? ' ' . $meta['reprint_label'] : '') . ']</C>';
        }
        $lines[] = $this->ruleLine($width);
        $lines[] = $this->clip('品牌：' . (string)($li['mer_name'] ?? '—'), $width);
        $lines[] = $this->clip('温区：' . $zoneText . '  件数：' . (int)($li['qty'] ?? 0) . ' 件', $width);
        $lines[] = $this->clip('重量：' . number_format((float)($li['weight_kg'] ?? 0), 2, '.', '') . ' kg', $width);
        foreach ($this->wrapText('商品：' . (string)($li['product_name'] ?? ''), $width) as $chunk) $lines[] = $chunk;
        if ((string)($li['spec'] ?? '') !== '') {
            foreach ($this->wrapText('规格：' . (string)$li['spec'], $width) as $chunk) $lines[] = $chunk;
        }
        $lines[] = $this->ruleLine($width);

        $namePhone = trim((string)($li['receiver_name'] ?? '') . ' ' . (string)($li['receiver_phone'] ?? ''));
        foreach ($this->wrapText('收货：' . $namePhone, $width) as $chunk) $lines[] = $chunk;
        foreach ($this->wrapText('地址：' . (string)($li['receiver_address'] ?? ''), $width) as $chunk) $lines[] = $chunk;
        $station = trim((string)($li['station_name'] ?? '') . ' ' . (string)($li['route_line'] ?? ''));
        if ($station !== '') foreach ($this->wrapText('站区：' . $station, $width) as $chunk) $lines[] = $chunk;
        foreach ($this->wrapText('订单：' . $orderSn, $width) as $chunk) $lines[] = $chunk;
        $logisticsNo = (string)($li['logistics_no'] ?? '');
        if ($logisticsNo !== '') foreach ($this->wrapText('物流：' . $logisticsNo, $width) as $chunk) $lines[] = $chunk;
        foreach ($this->wrapText('标签：' . (string)($li['tag_no'] ?? $orderSn), $width) as $chunk) $lines[] = $chunk;
        $lines[] = $this->ruleLine($width);
        $lines[] = '<C>扫码核对单据</C>';
        $qrContent = (string)($li['qr_content'] ?? ($doc['qr_content'] ?? $orderSn));
        $lines[] = '<C>' . $this->qr->feieTag($qrContent) . '</C>';
        $lines[] = '<C>' . $orderSn . '</C>';
        $lines[] = $this->clip('打印：' . date('m-d H:i', strtotime((string)($meta['printed_at'] ?? 'now')) ?: time()), $width);
        $lines[] = $this->clip('打印机：' . ((string)($meta['printer_name'] ?? '') !== '' ? (string)$meta['printer_name'] : '—'), $width);
        $lines[] = '';
        $lines[] = '';
        return implode('<BR>', $lines);
    }

    protected function renderText(array $doc, string $paper, array $meta): string
    {
        $width = $this->config->lineWidth($paper);
        $docType = (string)$doc['doc_type'];
        if ($docType === 'label') {
            return $this->renderTextLabel($doc, $width, $meta);
        }
        $isPick = $docType === 'pick';
        $title = $isPick ? '拣货单' : '回单';
        $lines = [];
        $lines[] = '<C><B>' . $title . '</B></C>';
        if (!empty($meta['reprint'])) {
            $lines[] = '<C>[补打' . (string)($meta['reprint_label'] ? ' ' . $meta['reprint_label'] : '') . ']</C>';
        }
        $lines[] = $this->ruleLine($width);

        $b = (array)($doc['batch'] ?? []);
        $lines[] = '单号：' . (string)$doc['doc_no'];
        if ($b) {
            $lines[] = '批次：' . (string)($b['batch_no'] ?? '');
            $lines[] = '班次：' . (string)($b['delivery_date'] ?? '') . ' ' . (string)($b['session_name'] ?? '');
            $lines[] = '站区：' . (string)($b['station_name'] ?? '') . ' ' . (string)($b['route_line'] ?? '');
            $lines[] = '温区：' . (string)($b['temp_zone_name'] ?? '');
        }
        $merNames = implode('、', array_filter(array_map('strval', (array)($doc['merchants'] ?? []))));
        $lines[] = '商户：' . $this->clip($merNames !== '' ? $merNames : '—', $width - 3);
        $lines[] = $this->ruleLine($width);

        if ($isPick) {
            // ---- 拣货单：商品行（品名/规格 + 数量 + 单位）----
            $nameW = $width - 10;
            $lines[] = $this->padRight('品名/规格', $nameW) . $this->padLeft('数量', 6) . $this->padLeft('单位', 4);
            $lines[] = $this->ruleLine($width);
            foreach ((array)($doc['items'] ?? []) as $row) {
                $name = (string)$row['product_name'] . ($row['spec'] !== '' ? ' ' . $row['spec'] : '');
                $chunks = $this->wrapText($name, $nameW);
                $first = true;
                foreach ($chunks as $chunk) {
                    if ($first) {
                        $lines[] = $this->padRight($chunk, $nameW)
                            . $this->padLeft((string)(int)$row['qty'], 6)
                            . $this->padLeft((string)$row['unit'], 4);
                        $first = false;
                    } else {
                        $lines[] = $this->padRight($chunk, $nameW);
                    }
                }
            }
            $lines[] = $this->ruleLine($width);
            $t = (array)($doc['totals'] ?? []);
            $lines[] = '<B>合计：' . (int)($t['piece_count'] ?? 0) . ' 件 / ' . (int)($t['item_count'] ?? 0) . ' 行</B>';
            if ((int)($t['order_count'] ?? 0) > 1) {
                $lines[] = '订单数：' . (int)$t['order_count'] . ' 单';
            }
        } else {
            // ---- 回单：订单行（订单号 + 件数 + 实付）+ 签收 ----
            $snW = $width - 10;
            $lines[] = $this->padRight('订单号', $snW) . $this->padLeft('件数', 3) . $this->padLeft('实付', 7);
            $lines[] = $this->ruleLine($width);
            foreach ((array)($doc['orders'] ?? []) as $o) {
                $lines[] = $this->padRight($this->clip((string)$o['order_sn'], $snW), $snW)
                    . $this->padLeft((string)(int)$o['total_num'], 3)
                    . $this->padLeft(number_format((float)$o['pay_price'], 2), 7);
            }
            $lines[] = $this->ruleLine($width);
            $t = (array)($doc['totals'] ?? []);
            $lines[] = '<B>合计：' . (int)($t['order_count'] ?? 0) . ' 单 / ' . (int)($t['piece_count'] ?? 0) . ' 件</B>';
            $lines[] = '签收：________ 时间：________';
            $lines[] = '（签收即视为外观完好、数量相符）';
        }
        $lines[] = '打印时间：' . (string)$meta['printed_at'];
        $lines[] = '打印人：' . ($meta['printed_by'] !== '' ? (string)$meta['printed_by'] : '—');
        $lines[] = '打印机：' . ($meta['printer_name'] !== '' ? (string)$meta['printer_name'] : '—');
        $lines[] = $this->ruleLine($width);
        $lines[] = '<C>扫码核对单据号</C>';
        $lines[] = '<C>' . $this->qr->feieTag((string)($doc['qr_content'] ?? $doc['doc_no'])) . '</C>';
        $lines[] = '<C>' . (string)($doc['qr_content'] ?? $doc['doc_no']) . '</C>';
        $lines[] = '';
        $lines[] = '';
        return implode('<BR>', $lines);
    }

    // ==================================================================
    // 3. 等宽排版工具
    // ==================================================================

    protected function ruleLine(int $width): string
    {
        return str_repeat('-', $width);
    }

    /** 右侧补空格到指定显示宽度（中文按 2 计） */
    public function padRight(string $s, int $width): string
    {
        $s = $this->clip($s, $width);
        $gap = $width - $this->displayWidth($s);
        return $s . ($gap > 0 ? str_repeat(' ', $gap) : '');
    }

    /** 左侧补空格到指定显示宽度 */
    public function padLeft(string $s, int $width): string
    {
        $s = $this->clip($s, $width);
        $gap = $width - $this->displayWidth($s);
        return ($gap > 0 ? str_repeat(' ', $gap) : '') . $s;
    }

    /** 显示宽度：ASCII 1、其他 2 */
    public function displayWidth(string $s): int
    {
        $w = 0;
        $len = mb_strlen($s, 'UTF-8');
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($s, $i, 1, 'UTF-8');
            $w += (strlen($ch) === 1) ? 1 : 2;
        }
        return $w;
    }

    /** 按显示宽度截断（不切半个汉字） */
    public function clip(string $s, int $width): string
    {
        if ($width <= 0) return '';
        if ($this->displayWidth($s) <= $width) return $s;
        $out = '';
        $w = 0;
        $len = mb_strlen($s, 'UTF-8');
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($s, $i, 1, 'UTF-8');
            $cw = (strlen($ch) === 1) ? 1 : 2;
            if ($w + $cw > $width) break;
            $out .= $ch;
            $w += $cw;
        }
        return $out;
    }

    /** 按显示宽度折行 */
    public function wrapText(string $s, int $width): array
    {
        if ($width <= 1) return [mb_substr($s, 0, 1)];
        $out = [];
        $buf = '';
        $w = 0;
        $len = mb_strlen($s, 'UTF-8');
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($s, $i, 1, 'UTF-8');
            $cw = (strlen($ch) === 1) ? 1 : 2;
            if ($w + $cw > $width) {
                $out[] = $buf;
                $buf = $ch;
                $w = $cw;
                continue;
            }
            $buf .= $ch;
            $w += $cw;
        }
        if ($buf !== '') $out[] = $buf;
        return $out;
    }

    // ==================================================================
    // 4. 脱敏小工具（单据里不出现完整手机号/姓名）
    // ==================================================================

    public function maskPhone(string $phone): string
    {
        $phone = trim($phone);
        $len = strlen($phone);
        if ($len < 7) return $phone === '' ? '' : str_repeat('*', $len);
        return substr($phone, 0, 3) . str_repeat('*', $len - 7) . substr($phone, -4);
    }

    public function maskName(string $name): string
    {
        $name = trim($name);
        if ($name === '') return '';
        $len = mb_strlen($name, 'UTF-8');
        if ($len <= 1) return $name;
        return mb_substr($name, 0, 1, 'UTF-8') . str_repeat('*', $len - 1);
    }

    /** @return array<int,string> mer_id => mer_name */
    protected function merchantNames(array $merIds): array
    {
        $merIds = array_values(array_filter(array_map('intval', $merIds)));
        if (!$merIds) return [];
        try {
            $rows = Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id');
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $id => $name) $out[(int)$id] = (string)$name;
        return $out;
    }
}
