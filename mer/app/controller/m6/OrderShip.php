<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户发货（W1）
// |   POST /m6/api/order/ship            _perm order.ship
// |   GET  /m6/api/order/express/list    _perm order.view（快递公司下拉数据）
// +----------------------------------------------------------------------
// | 仅待发货可发；重复发货拒绝；发货通知走既有链路；mer_id 只取 token。
// | 2026-12-19 P0 字段对齐：入参双写兼容，规范键优先、旧键兜底（旧 PC 客户端不再 400）：
// |   mode          ← ship_type
// |   express_code  ← express_company（旧版是「公司名自由文本」，先按编码、再按名称映射成 eb_express.code）
// |   tracking_no   ← express_no
// | 旧键解析失败一律 400（不静默丢弃/不放行）；单号格式、必填、快递存在性等校验强度与规范键完全一致。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\V6Support;
use app\common\services\v6write\V6OrderShipService;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class OrderShip extends BaseController
{
    /** 常用快递公司（下拉默认项，顺序固定；库里没有的自动跳过）——与小程序 hot 码表同一份 */
    private const EXPRESS_HOT_CODES = [
        'shunfeng', 'jd', 'zhongtong', 'yuantong', 'shentong', 'yunda',
        'youzhengguonei', 'jtexpress', 'debangkuaidi', 'huitongkuaidi', 'ems', 'tiantian',
    ];

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /m6/api/order/ship */
    public function ship()
    {
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)$this->request->merId();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }

        // ---------- 入参别名兼容（规范键优先；两者都给时以规范键为准） ----------
        $mode = trim((string)$this->request->param('mode', ''));
        if ($mode === '') {
            $mode = trim((string)$this->request->param('ship_type', ''));
        }
        $expressCode = trim((string)$this->request->param('express_code', ''));
        $expressCompany = trim((string)$this->request->param('express_company', '')); // 旧版别名（公司名文本）
        $trackingNo = trim((string)$this->request->param('tracking_no', ''));
        if ($trackingNo === '') {
            $trackingNo = trim((string)$this->request->param('express_no', ''));
        }
        // 旧版 express_company 只在「快递」语义下解析：自送单不因残留字段被拦
        if ($expressCode === '' && $expressCompany !== '' && strtolower($mode) !== 'self') {
            $mapped = self::mapExpressCompany($expressCompany);
            if ($mapped === null) {
                return json(V6WriteSupport::errBody(400, 'EXPRESS_UNKNOWN', '快递公司不存在，请选择', [
                    'field' => 'express_company',
                ]), 400);
            }
            $expressCode = $mapped;
        }

        $params = [
            'order_id' => (int)$this->request->param('order_id', 0),
            'order_sn' => trim((string)$this->request->param('order_sn', '')),
            'mode' => $mode,
            'delivery_type' => (int)$this->request->param('delivery_type', 0),
            'express_code' => $expressCode,
            'express_name' => trim((string)$this->request->param('express_name', '')),
            'tracking_no' => $trackingNo,
            'courier_name' => trim((string)$this->request->param('courier_name', '')),
            'courier_phone' => trim((string)$this->request->param('courier_phone', '')),
            'remark' => trim((string)$this->request->param('remark', '')),
        ];
        $op = V6WriteSupport::merchantOperator($ctx);
        $meta = ['operator_type' => $op['type'], 'operator_id' => $op['id'], 'mer_id' => $merId];

        $res = V6WriteSupport::run(V6WriteSupport::ST_ORDER_SHIP, 'merchant', $params, $meta, function () use ($params, $ctx, $merId) {
            /** @var V6OrderShipService $svc */
            $svc = app()->make(V6OrderShipService::class);
            return ['data' => $svc->ship($params, $ctx, $merId)];
        });

        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }

    /**
     * GET /m6/api/order/express/list?keyword=&limit=
     * 快递公司下拉数据：不传关键字 → 常用 12 家（固定顺序）优先，其次按库内顺序补足；
     * 传关键字 → 名称/编码模糊匹配。只回 is_show=1。
     * limit 缺省 50（够小快）；PC 下拉一次要全量可显式传 1200（1101 行，约 50KB）。
     */
    public function expressList()
    {
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)$this->request->merId();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }
        $kw = trim((string)$this->request->param('keyword', ''));
        $kw = function_exists('mb_substr') ? mb_substr($kw, 0, 20, 'UTF-8') : substr($kw, 0, 20);
        $kw = trim((string)preg_replace('/[%_\\\\]/u', '', $kw)); // 去 LIKE 通配符/转义符
        $limit = max(1, min(1200, (int)$this->request->param('limit', 50)));

        $list = [];
        $seen = [];
        if ($kw === '') {
            $rows = Db::name('express')->where('is_show', 1)->whereIn('code', self::EXPRESS_HOT_CODES)
                ->field('code,name')->select()->toArray();
            $byCode = [];
            foreach ($rows as $r) {
                $byCode[(string)$r['code']] = (string)$r['name'];
            }
            foreach (self::EXPRESS_HOT_CODES as $code) {
                if (isset($byCode[$code])) {
                    $list[] = ['code' => $code, 'name' => $byCode[$code]];
                    $seen[$code] = true;
                }
            }
        }
        $rest = $limit - count($list);
        if ($rest > 0) {
            $q = Db::name('express')->where('is_show', 1);
            if ($kw !== '') {
                $q->where(function ($sub) use ($kw) {
                    $sub->whereLike('name', '%' . $kw . '%')->whereOr('code', 'like', '%' . strtolower($kw) . '%');
                });
            }
            $rows = $q->field('code,name')->order('sort asc,id asc')->limit($rest)->select()->toArray();
            foreach ($rows as $r) {
                $code = (string)$r['code'];
                if (isset($seen[$code])) {
                    continue;
                }
                $seen[$code] = true;
                $list[] = ['code' => $code, 'name' => (string)$r['name']];
            }
        }
        return V6Support::ok(['list' => $list, 'count' => count($list), 'keyword' => $kw]);
    }

    /**
     * 旧版别名 express_company → 规范 express_code：先按编码认，再按公司名精确匹配。
     * @return string|null 命中返回 eb_express.code；查不到 / 已停用 / 查询异常均返回 null（调用方给明确 400）
     */
    private static function mapExpressCompany(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        try {
            $row = Db::name('express')->where('is_show', 1)->where('code', $raw)->field('code')->find();
            if ($row) {
                return (string)$row['code'];
            }
            $row = Db::name('express')->where('is_show', 1)->where('name', $raw)->field('code')->find();
            if ($row) {
                return (string)$row['code'];
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }
}
