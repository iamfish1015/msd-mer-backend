<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端账单导出 CSV
// |   GET /m6/api/bill/export?date_from=&date_to=&status=all|1|2|3
// | 口径与 GET /m6/api/bill/list 完全一致（复用 MerchantBillListRepository::paginate）。
// | 权限：路由 profit.bill.view|finance.recon.view（店主天然通过）。
// | 隔离：mer_id 只取会话 token。CSV：UTF-8 BOM + 中文表头 + 金额（元）。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\repositories\meishida\v6m6\MerchantBillListRepository;
use app\common\services\meishida\v6m6\V6M6Caliber;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class BillExport extends BaseController
{
    private const PAGE_SIZE = 100;
    private const MAX_ROWS = 5000;

    /** @var MerchantBillListRepository */
    private $repo;

    public function __construct(App $app, MerchantBillListRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    /** GET /m6/api/bill/export */
    public function export()
    {
        $merId = (int)$this->request->merId();
        $adminId = (int)$this->request->adminId();
        if ($merId <= 0) {
            return V6Support::err(403, 'MERCHANT_REQUIRED', '未绑定品牌');
        }
        $params = [
            'date_from' => trim((string)$this->request->param('date_from', '')),
            'date_to' => trim((string)$this->request->param('date_to', '')),
            'status' => trim((string)$this->request->param('status', 'all')),
        ];
        if ($params['status'] === '') {
            $params['status'] = 'all';
        }

        try {
            $all = [];
            $page = 1;
            $total = 0;
            $degraded = [];
            do {
                $res = $this->repo->paginate($merId, [
                    'date_from' => $params['date_from'],
                    'date_to' => $params['date_to'],
                    'status' => $params['status'],
                    'page' => $page,
                    'pageSize' => self::PAGE_SIZE,
                ]);
                if (isset($res['error'])) {
                    $err = $res['error'];
                    return V6Support::err(400, (string)($err['code'] ?? 'PARAM_INVALID'), (string)($err['msg'] ?? '参数错误'), [
                        'field' => (string)($err['field'] ?? ''),
                    ]);
                }
                $list = is_array($res['list'] ?? null) ? $res['list'] : [];
                $total = (int)($res['total'] ?? 0);
                $meta = (array)($res['meta'] ?? []);
                foreach ((array)($meta['degraded'] ?? []) as $d) {
                    if (is_string($d) && $d !== '') {
                        $degraded[] = $d;
                    }
                }
                $all = array_merge($all, $list);
                $page++;
                if (!$list || count($all) >= self::MAX_ROWS || ($page - 1) * self::PAGE_SIZE >= $total) {
                    break;
                }
                if ($page > 100) {
                    break;
                }
            } while (true);
        } catch (\Throwable $e) {
            try {
                Log::error('[m6bill.export] ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'EXPORT_FAILED', '导出失败，请稍后重试或缩小筛选范围');
        }

        if (count($all) > self::MAX_ROWS) {
            $all = array_slice($all, 0, self::MAX_ROWS);
        }

        $header = ['订单号', '支付时间', '商品名称', '件数', '实付(元)', '成本(元)', '可分配利润（预估）(元)', '平台分润佣金(元)', '分销职人佣金(元)', '我的留存(元)', '来源', '状态'];
        $rows = [];
        foreach ($all as $r) {
            $rows[] = [
                (string)($r['order_sn'] ?? ''),
                (string)($r['pay_time'] ?? ''),
                (string)($r['product_name'] ?? ''),
                $r['item_count'] === null ? '' : (string)$r['item_count'],
                $this->num($r['pay_price'] ?? null),
                $this->num($r['cost_total'] ?? null),
                $this->num($r['profit_amount'] ?? null),
                $this->num($r['platform_fee'] ?? null),
                $this->num($r['distributor_fee'] ?? null),
                $this->num($r['merchant_gross'] ?? null),
                (string)($r['source'] ?? ''),
                (string)($r['status_text'] ?? ''),
            ];
        }
        $csv = $this->csv($header, $rows);
        $file = 'bill-export-' . date('Ymd-Hi') . '.csv';
        $cn = '分润账单-' . date('Ymd-Hi') . '.csv';

        try {
            V6M6Caliber::trace('m6/bill/export', $merId, $adminId, [
                'date_from' => $params['date_from'],
                'date_to' => $params['date_to'],
                'status' => $params['status'],
                'rows' => count($rows),
                'degraded' => array_values(array_unique($degraded)),
            ]);
        } catch (\Throwable $e) {
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $file . '"; filename*=UTF-8\'\'' . rawurlencode($cn),
            'X-Export-Rows' => (string)count($rows),
            'Cache-Control' => 'no-store',
        ]);
    }

    private function num($v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        return is_numeric($v) ? number_format((float)$v, 2, '.', '') : (string)$v;
    }

    private function csv(array $header, array $rows): string
    {
        $escape = static function ($v) {
            $s = (string)$v;
            return (strpbrk($s, ",\"\r\n") !== false) ? '"' . str_replace('"', '""', $s) . '"' : $s;
        };
        $lines = [implode(',', array_map($escape, $header))];
        foreach ($rows as $r) {
            $lines[] = implode(',', array_map($escape, $r));
        }
        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }
}
