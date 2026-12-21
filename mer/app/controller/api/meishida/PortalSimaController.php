<?php
// +----------------------------------------------------------------------
// | 每食达 · 商户商品录入站：在线商品表格 /sima（MVP）
// | 路由前缀：/api/meishida/portal/sima/*
// | 设计要点：
// |   1) 只读列表 + 白名单字段写入，不直接改表结构；
// |   2) 每次写操作（单行/批量/AI 执行/导入）都写 eb_meishida_sima_log，可追溯；
// |   3) 成本价（供货价）字段仅平台超管可写可读；
// |   4) 模板下载与按模板上传使用 phpoffice/phpspreadsheet；
// |   5) AI 管理：自然语言 → 规则解析成操作计划 → 预览 → 确认执行（不直接猜着改）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\JoinTokenService;
use app\common\services\meishida\PortalContextService;
use app\common\service\meishida\SpuSyncService;
use think\exception\ValidateException;
use think\facade\Db;

class PortalSimaController extends PortalAccountController
{
    /** 可编辑字段（前端列 → 库字段） */
    const EDITABLE = [
        'store_name'     => 'store_name',
        'price'          => 'price',          // 买家售价
        'stock'          => 'stock',
        'unit_name'      => 'unit_name',
        'bar_code'       => 'bar_code',
        'once_min_count' => 'once_min_count',
        'ot_price'       => 'ot_price',
        'min_price'      => 'min_price',
        'is_show'        => 'is_show',
    ];

    /** 成本价（供货价）——仅平台超管 */
    const COST_FIELD = 'cost';

    /** 与商品台共用同一写入口开关：env MSD_PRODUCT_WRITE=1 或 runtime/msd_product_write.flag 存在 */
    private function writeEnabled(): bool
    {
        $file = root_path() . 'runtime/msd_product_write.flag';
        if (!is_file($file)) {
            $v = getenv('MSD_PRODUCT_WRITE');
            if ($v === false) { $v = env('MSD_PRODUCT_WRITE', '0'); }
            return (string)$v === '1';
        }
        $c = trim((string)@file_get_contents($file));
        // 平台内部台（sima）只在全局开关时可用；商户白名单模式下关闭
        return ($c === '' || $c === '1' || strtolower($c) === 'all');
    }

    // ---------------------------------------------------------------- 身份
    private function ctx(): array
    {
        $auth = app()->make(JoinTokenService::class)->resolve($this->portalToken());
        $ctx = app()->make(PortalContextService::class)->context($auth);
        return ['auth' => $auth, 'ctx' => $ctx];
    }

    private function requireWrite(): array
    {
        $c = $this->ctx();
        $ctx = $c['ctx'];
        if (empty($ctx['caps']['can_product'])) {
            throw new ValidateException('当前账号没有商品维护权限');
        }
        return $c;
    }

    private function isPlatform(array $ctx): bool
    {
        return !empty($ctx['platform']);
    }

    // ---------------------------------------------------------------- 列表
    /**
     * 商品列表（分页 + 关键字 + 分类）
     */
    public function list()
    {
        $c = $this->requireWrite();
        $ctx = $c['ctx'];

        [$page, $limit] = $this->getPage();
        $limit = min(max((int)$limit, 10), 500);
        $kw   = trim((string)$this->request->param('keyword', ''));
        $cate = (int)$this->request->param('cate_id', 0);

        $q = Db::name('store_product')->alias('p')
            ->leftJoin('store_category c', 'c.store_category_id = p.cate_id')
            ->leftJoin('merchant m', 'm.mer_id = p.mer_id')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->leftJoin('store_category c1', 'c1.store_category_id = c.pid')
            ->where('p.is_del', 0);

        // 商户管理员/员工只看本店；平台看全部
        if (empty($ctx['platform']) && !empty($ctx['merchant']['mer_id'])) {
            $q->where('p.mer_id', (int)$ctx['merchant']['mer_id']);
        }
        // 默认不展示公测演示数据（提审前要清理），管理员可传 include_demo=1 查看
        $includeDemo = (int)$this->request->param('include_demo', 0);
        if (!$includeDemo) {
            $q->where(function ($x) {
                $x->whereNull('m.mer_name')->whereOr('m.mer_name', 'not like', '演示%');
            });
        }
        if ($kw !== '') {
            $q->whereLike('p.store_name', '%' . $kw . '%');
        }
        if ($cate > 0) {
            $q->where('p.cate_id', $cate);
        }

        $total = (clone $q)->count();
        $rows = $q->field('p.product_id,p.store_name,p.cate_id,p.price,p.cost,p.ot_price,p.min_price,p.stock,p.sales,p.unit_name,p.bar_code,p.once_min_count,p.is_show,p.mer_id,p.image,p.slider_image,p.brand_id,c.cate_name,c1.cate_name as cate1_name,m.mer_name,e.box_spec,e.net_content,e.origin,e.is_import,e.shelf_life,e.storage_temp,e.variety,e.brand_name')
            ->order('p.product_id desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        $canCost = $this->isPlatform($ctx);
        foreach ($rows as &$r) {
            if (!$canCost) {
                unset($r['cost']);
            }
            $r['product_id'] = (int)$r['product_id'];
            $r['price'] = (float)$r['price'];
            $r['stock'] = (int)$r['stock'];

            // 原实拍图：slider_image 里 /msd/shots/ 目录下的图（导入的实拍图）
            $slides = $r['slider_image'] ?? [];
            if (is_string($slides)) {
                $slides = json_decode($slides, true) ?: (preg_match('/^https?:/', $slides) ? [$slides] : []);
            }
            $shots = [];
            foreach ((array)$slides as $u) {
                if (is_string($u) && strpos($u, '/msd/shots/') !== false) {
                    $shots[] = $u;
                }
            }
            $r['shots'] = $shots;
        }
        unset($r);

        return app('json')->success([
            'list' => $rows,
            'total' => (int)$total,
            'page' => (int)$page,
            'limit' => $limit,
            'can_cost' => $canCost,
            'role_name' => (string)($ctx['role_name'] ?? ''),
        ]);
    }

    // ---------------------------------------------------------------- 单行保存
    public function save()
    {
        if (!$this->writeEnabled()) { return app('json')->fail('写入口暂未开放（D3 待 QA/经营验收）'); }
        $c = $this->requireWrite();
        $ctx = $c['ctx'];
        $productId = (int)$this->request->param('product_id', 0);
        if ($productId <= 0) {
            throw new ValidateException('缺少 product_id');
        }

        $product = Db::name('store_product')->where('product_id', $productId)->where('is_del', 0)->find();
        if (!$product) {
            throw new ValidateException('商品不存在');
        }
        $this->assertMerchantScope($ctx, (int)$product['mer_id']);

        $upd = [];
        foreach (self::EDITABLE as $k => $field) {
            if ($this->request->has($k)) {
                $v = $this->request->param($k);
                $upd[$field] = $this->castField($k, $v);
            }
        }
        // 成本价：仅平台超管
        if ($this->request->has(self::COST_FIELD) && $this->isPlatform($ctx)) {
            $upd[self::COST_FIELD] = $this->castField(self::COST_FIELD, $this->request->param(self::COST_FIELD));
        }
        if (!$upd) {
            throw new ValidateException('没有可保存的字段');
        }
        $upd = $this->validateUpd($upd);

        Db::name('store_product')->where('product_id', $productId)->update($upd);
        // 本入口直接 UPDATE 主表（价格/划线价/名称/上下架）：必须回刷 SPU，否则 C 端列表/搜索仍是旧值
        $this->syncSpu((int)$productId, (int)$product['mer_id']);
        $this->log((int)($ctx['uid'] ?? 0), (string)($ctx['role'] ?? ''), 'save', $productId, $upd);

        // 扩展字段（箱规/净含量/产地/是否进口/保质期/储存温度/品种/品牌）
        $ext = [];
        foreach (['box_spec', 'net_content', 'origin', 'shelf_life', 'storage_temp', 'variety', 'brand_name'] as $k) {
            if ($this->request->has($k)) $ext[$k] = trim((string)$this->request->param($k));
        }
        if ($this->request->has('is_import')) $ext['is_import'] = (int)$this->request->param('is_import');
        if ($ext) {
            $exists = Db::name('meishida_product_ext')->where('product_id', $productId)->find();
            $ext['update_time'] = date('Y-m-d H:i:s');
            if ($exists) {
                Db::name('meishida_product_ext')->where('product_id', $productId)->update($ext);
            } else {
                Db::name('meishida_product_ext')->insert(array_merge(['product_id' => $productId], $ext));
            }
            $this->log((int)($ctx['uid'] ?? 0), (string)($ctx['role'] ?? ''), 'save_ext', $productId, $ext);
        }

        return app('json')->success('已保存', ['product_id' => $productId, 'changed' => array_merge($upd, $ext ?? [])]);
    }

    // ---------------------------------------------------------------- 批量操作
    /**
     * 批量：price_pct（按比例调价）/ price_set / stock_set / min_qty / show / hide
     */
    public function batch()
    {
        if (!$this->writeEnabled()) { return app('json')->fail('写入口暂未开放（D3 待 QA/经营验收）'); }
        $c = $this->requireWrite();
        $ctx = $c['ctx'];
        $ids = (array)$this->request->param('ids', []);
        $op  = (string)$this->request->param('op', '');
        $val = $this->request->param('value', null);

        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            throw new ValidateException('请先勾选商品');
        }
        if (count($ids) > 500) {
            throw new ValidateException('单次最多处理 500 条');
        }

        $products = Db::name('store_product')->whereIn('product_id', $ids)->where('is_del', 0)->field('product_id,mer_id,store_name,price,cost,stock')->select()->toArray();
        if (!$products) {
            throw new ValidateException('未找到可操作商品');
        }
        foreach ($products as $p) {
            $this->assertMerchantScope($ctx, (int)$p['mer_id']);
        }

        $done = 0;
        Db::transaction(function () use ($products, $op, $val, $ctx, &$done) {
            foreach ($products as $p) {
                $pid = (int)$p['product_id'];
                switch ($op) {
                    case 'price_pct':
                        $pct = (float)$val;
                        if ($pct < -90 || $pct > 500) throw new ValidateException('调价比例需在 -90% ~ 500%');
                        $new = round((float)$p['price'] * (1 + $pct / 100), 2);
                        $new = max($new, 0.01);
                        Db::name('store_product')->where('product_id', $pid)->update(['price' => $new]);
                        $this->log((int)$ctx['uid'], (string)$ctx['role'], 'batch_price_pct', $pid, ['pct' => $pct, 'from' => $p['price'], 'to' => $new]);
                        break;
                    case 'price_set':
                        $new = round((float)$val, 2);
                        if ($new <= 0) throw new ValidateException('售价必须大于 0');
                        Db::name('store_product')->where('product_id', $pid)->update(['price' => $new]);
                        $this->log((int)$ctx['uid'], (string)$ctx['role'], 'batch_price_set', $pid, ['from' => $p['price'], 'to' => $new]);
                        break;
                    case 'stock_set':
                        $new = max(0, (int)$val);
                        Db::name('store_product')->where('product_id', $pid)->update(['stock' => $new]);
                        $this->log((int)$ctx['uid'], (string)$ctx['role'], 'batch_stock_set', $pid, ['from' => $p['stock'], 'to' => $new]);
                        break;
                    case 'min_qty':
                        $new = max(1, (int)$val);
                        Db::name('store_product')->where('product_id', $pid)->update(['once_min_count' => $new]);
                        $this->log((int)$ctx['uid'], (string)$ctx['role'], 'batch_min_qty', $pid, ['to' => $new]);
                        break;
                    case 'cost_pct':
                        if (!$this->isPlatform($ctx)) throw new ValidateException('只有平台管理员可改成本价');
                        $pct = (float)$val;
                        $new = round((float)$p['cost'] * (1 + $pct / 100), 2);
                        Db::name('store_product')->where('product_id', $pid)->update(['cost' => max($new, 0)]);
                        $this->log((int)$ctx['uid'], (string)$ctx['role'], 'batch_cost_pct', $pid, ['pct' => $pct, 'from' => $p['cost'], 'to' => $new]);
                        break;
                    case 'show':
                    case 'hide':
                        $v = $op === 'show' ? 1 : 0;
                        Db::name('store_product')->where('product_id', $pid)->update(['is_show' => $v]);
                        $this->log((int)$ctx['uid'], (string)$ctx['role'], 'batch_' . $op, $pid, ['to' => $v]);
                        break;
                    default:
                        throw new ValidateException('不支持的操作：' . $op);
                }
                // 批量改价/改库存/上下架后回刷 SPU（失败只记日志，不影响本行）
                $this->syncSpu($pid, (int)$p['mer_id']);
                $done++;
            }
        });

        // P0 通知 1.0.267：平台批量下架 → product.offline（仅平台操作触发；商户自行下架不通知自己）
        if ($op === 'hide' && $this->isPlatform($ctx ?? [])) {
            $opTime = date('Y-m-d H:i:s');
            $reason = trim((string)$this->request->param('reason', ''));
            if ($reason === '') $reason = '平台运营下架，如有疑问请联系平台';
            $actorAdminId = (int)($ctx['admin_id'] ?? 0);
            foreach ($products as $p) {
                try {
                    $merId = (int)$p['mer_id'];
                    \app\common\services\meishida\NoticeDispatchService::fire('product.offline', [
                        'product_id' => (int)$p['product_id'],
                        'mer_id' => $merId,
                        'product_name' => (string)($p['store_name'] ?? ''),
                        'reason' => $reason,
                        'op_time' => $opTime,
                        'actor_admin_id' => $actorAdminId,
                    ]);
                } catch (\Throwable $e) {
                    \think\facade\Log::warning('notify v2 product offline fail pid=' . (int)$p['product_id'] . ': ' . $e->getMessage());
                }
            }
        }

        return app('json')->success('已处理 ' . $done . ' 条', ['done' => $done, 'op' => $op]);
    }

    // ---------------------------------------------------------------- 模板下载
    public function template()
    {
        $this->requireWrite();

        $header = ['商品ID(勿改)', '商品名称*', '货号/SKU', '一级分类*', '二级分类*', '品牌', '规格/销售单位*', '箱规', '净含量',
            '供货价(元)', '售价(元)*', '最低批发价(元)', '市场价/划线价(元)', '当前库存*', '起批量*', '保质期*',
            '储存条件*', '产地*', '是否进口*', '69码', '主图URL/文件名', '备注'];

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('商品录入');
        $sheet->fromArray($header, null, 'A1');
        $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($header));
        $sheet->getStyle('A1:' . $lastCol . '1')->getFont()->setBold(true);
        $sheet->getStyle('A1:' . $lastCol . '1')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('014DC3');
        $sheet->getStyle('A1:' . $lastCol . '1')->getFont()->getColor()->setRGB('FFFFFF');
        foreach (range(1, count($header)) as $i) {
            $sheet->getColumnDimensionByColumn($i)->setWidth(16);
        }
        $sheet->getColumnDimension('B')->setWidth(34);

        // 示例行
        $sheet->fromArray([
            0, '示例：越南巴沙鱼柳 2.5kg×4包', 'JD0001', '水产海鲜', '巴沙鱼', '', '件', '1箱=4包', '2.5kg',
            28, 32, 30, 39.9, 100, 1, '12个月', '-18℃冷冻', '越南', '是', '', '', '示例行，导入前请删除',
        ], null, 'A2');

        $file = '每食达-商品信息登记表-v2-' . date('Ymd') . '.xlsx';
        $res = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        ob_start();
        $res->save('php://output');
        $content = ob_get_clean();

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $file . '"',
        ]);
    }

    // ---------------------------------------------------------------- 按模板上传
    /** Excel 新建商品：仅商户账号、走红线校验，默认待审 */
    private function createFromRow(array $ctx, array $row, string $name): int
    {
        $merId = (int)($ctx['merchant']['mer_id'] ?? 0);
        if ($merId <= 0) throw new ValidateException('当前账号未绑定商户，不能新建商品');
        $price = round((float)($row[10] ?? 0), 2);
        $cost = round((float)($row[9] ?? 0), 2);
        $min = round((float)($row[11] ?? 0), 2);
        $ot = round((float)($row[12] ?? 0), 2);
        if ($price <= 0) throw new ValidateException('售价必须大于 0');
        if ($cost <= 0) throw new ValidateException('必须填写供货价（最低成本价/红线价）');
        if ($min > 0 && $min < $cost) throw new ValidateException('最低批发价不能低于红线价');
        if ($price < $cost) throw new ValidateException('售价低于红线价，默认禁止上架，请先调整');
        if ($min > 0 && $price < $min) throw new ValidateException('售价不能低于最低批发价');
        $stock = max(0, (int)($row[13] ?? 0));
        $moq = max(1, (int)($row[14] ?? 1));
        $bar = trim((string)($row[19] ?? ''));
        if ($bar !== '' && !preg_match('/^\d{13}$/', $bar)) throw new ValidateException('69 码必须是 13 位数字（或留空）');
        $cateName = trim((string)(($row[4] ?? '') !== '' ? $row[4] : ($row[3] ?? '')));
        $cateId = $cateName !== '' ? (int)(Db::name('store_category')->where('cate_name', $cateName)->value('store_category_id') ?? 0) : 0;
        if ($cateId <= 0) $cateId = 1;
        $img = trim((string)($row[20] ?? ''));
        $image = preg_match('#^https?://#i', $img) ? $img : '';
        $now = date('Y-m-d H:i:s');
        $risk = ($min > 0 && $min < $cost) || $price < $cost ? 2 : (($min > 0 && $price < $min) ? 1 : 0);
        $pid = Db::transaction(function () use ($ctx, $row, $name, $merId, $price, $cost, $min, $ot, $stock, $moq, $bar, $cateId, $image, $now, $risk) {
            $pid = (int)Db::name('store_product')->insertGetId([
                'mer_id' => $merId, 'store_name' => mb_substr($name, 0, 60), 'cate_id' => $cateId,
                'price' => $price, 'cost' => $cost, 'min_price' => $min, 'ot_price' => $ot,
                'stock' => $stock, 'once_min_count' => $moq, 'unit_name' => mb_substr(trim((string)($row[6] ?? '件')), 0, 10),
                'bar_code' => $bar, 'image' => $image, 'slider_image' => $image ? json_encode([$image]) : '[]',
                'is_show' => 0, 'is_del' => 0, 'status' => 1, 'mer_status' => 1, 'spec_type' => 0,
                'create_time' => $now,
            ]);
            Db::name('meishida_product_ext')->insert([
                'product_id' => $pid,
                'box_spec' => mb_substr(trim((string)($row[7] ?? '')), 0, 64),
                'net_content' => mb_substr(trim((string)($row[8] ?? '')), 0, 64),
                'shelf_life' => mb_substr(trim((string)($row[15] ?? '')), 0, 64),
                'storage_temp' => mb_substr(trim((string)($row[16] ?? '')), 0, 64),
                'origin' => mb_substr(trim((string)($row[17] ?? '')), 0, 64),
                'is_import' => in_array(trim((string)($row[18] ?? '')), ['是', '1', '进口'], true) ? 1 : 0,
                'audit_status' => 1, 'submit_time' => $now, 'price_risk' => $risk,
                'update_time' => $now,
            ]);
            // 新建即补建 SPU 索引行（草稿态 status=0，不影响 C 端可见性；避免首次上架前列表缺行）
            $this->syncSpu($pid, $merId);
            $this->log((int)$ctx['uid'], (string)$ctx['role'], 'import_create', $pid, ['name' => $name]);
            return $pid;
        });
        return (int)$pid;
    }

    public function import()
    {
        $c = $this->requireWrite();
        $ctx = $c['ctx'];

        $file = $this->request->file('file');
        if (!$file) {
            throw new ValidateException('请选择要上传的 xlsx 文件');
        }
        if (strtolower($file->getOriginalExtension()) !== 'xlsx') {
            throw new ValidateException('只支持 .xlsx');
        }
        if ($file->getSize() > 5 * 1024 * 1024) {
            throw new ValidateException('文件不能超过 5MB');
        }

        $path = $file->getRealPath();
        $reader = new \PhpOffice\PhpSpreadsheet\Reader\Xlsx();
        $reader->setReadDataOnly(true);
        $sheet = $reader->load($path)->getActiveSheet();
        $rows = $sheet->toArray(null, true, true, false);

        $header = array_shift($rows);
        $ok = 0;
        $fail = [];
        $updated = [];
        $max = 1000;
        $createMissing = (int)$this->request->param('create_missing', 0) === 1;

        foreach ($rows as $i => $row) {
            if ($i >= $max) break;
            $name = trim((string)($row[1] ?? ''));
            if ($name === '' || strpos($name, '示例') === 0) continue;

            $productId = (int)($row[0] ?? 0);
            $q = Db::name('store_product')->where('is_del', 0);
            if ($productId > 0) {
                $q->where('product_id', $productId);
            } else {
                $q->where('store_name', $name);
            }
            $p = $q->find();
            if (!$p) {
                if (!$createMissing) {
                    $fail[] = ['row' => $i + 2, 'name' => $name, 'msg' => '未找到对应商品（商品ID 或 名称需与库中一致）'];
                    continue;
                }
                if ($this->isPlatform($ctx)) {
                    $fail[] = ['row' => $i + 2, 'name' => $name, 'msg' => '平台导入新建需指定商户，请用商户账号导入'];
                    continue;
                }
                try {
                    $pid = $this->createFromRow($ctx, $row, $name);
                    $updated[] = ['row' => $i + 2, 'product_id' => $pid, 'name' => $name, 'created' => true];
                    $ok++;
                } catch (\Throwable $e) {
                    $fail[] = ['row' => $i + 2, 'name' => $name, 'msg' => $e->getMessage()];
                }
                continue;
            }
            try {
                $this->assertMerchantScope($ctx, (int)$p['mer_id']);
            } catch (\Throwable $e) {
                $fail[] = ['row' => $i + 2, 'name' => $name, 'msg' => '无权修改该商品'];
                continue;
            }

            $upd = [];
            $map = [10 => 'price', 13 => 'stock', 14 => 'once_min_count', 11 => 'min_price', 12 => 'ot_price', 19 => 'bar_code'];
            foreach ($map as $col => $field) {
                $v = $row[$col] ?? null;
                if ($v === null || $v === '') continue;
                $upd[$field] = in_array($field, ['price', 'min_price', 'ot_price'], true) ? round((float)$v, 2) : (int)$v;
            }
            if ($this->isPlatform($ctx)) {
                $v = $row[9] ?? null;
                if ($v !== null && $v !== '') $upd['cost'] = round((float)$v, 2);
            }
            if (!$upd) {
                $fail[] = ['row' => $i + 2, 'name' => $name, 'msg' => '没有可更新的价格/库存字段'];
                continue;
            }
            $upd = $this->validateUpd($upd);
            Db::name('store_product')->where('product_id', (int)$p['product_id'])->update($upd);
            $this->log((int)$ctx['uid'], (string)$ctx['role'], 'import', (int)$p['product_id'], $upd);
            $this->syncSpu((int)$p['product_id'], (int)$p['mer_id']);
            $updated[] = ['row' => $i + 2, 'product_id' => (int)$p['product_id'], 'name' => (string)$p['store_name']];
            $ok++;
        }

        return app('json')->success('导入完成', [
            'ok' => $ok,
            'failed' => count($fail),
            'fail_list' => array_slice($fail, 0, 30),
            'updated' => array_slice($updated, 0, 30),
        ]);
    }

    // ---------------------------------------------------------------- AI 管理
    /**
     * 自然语言 → 操作计划（先预览，apply=1 才执行）
     */
    public function ai()
    {
        $c = $this->requireWrite();
        $ctx = $c['ctx'];
        $text  = trim((string)$this->request->param('text', ''));
        $apply = (int)$this->request->param('apply', 0);
        if ($text === '') {
            throw new ValidateException('请输入指令，例如：把水产海鲜的售价下调 5%');
        }

        $plan = $this->parseAi($text);
        if (!$plan) {
            return app('json')->success('没听懂，换个说法试试（支持：调价 / 改库存 / 改起批量 / 上下架 / 查找）', [
                'plan' => null, 'matched' => 0,
            ]);
        }

        // 匹配商品
        $q = Db::name('store_product')->alias('p')
            ->leftJoin('store_category c', 'c.store_category_id = p.cate_id')
            ->leftJoin('store_category c1', 'c1.store_category_id = c.pid')
            ->where('p.is_del', 0);
        if (empty($ctx['platform']) && !empty($ctx['merchant']['mer_id'])) {
            $q->where('p.mer_id', (int)$ctx['merchant']['mer_id']);
        }
        if (!empty($plan['cate'])) {
            $q->where(function ($x) use ($plan) {
                $x->whereLike('c.cate_name', '%' . $plan['cate'] . '%')
                  ->whereOr('c1.cate_name', 'like', '%' . $plan['cate'] . '%');
            });
        }
        if (isset($plan['stock_lt'])) {
            $q->where('p.stock', '<', (int)$plan['stock_lt']);
        }
        if (!empty($plan['keyword'])) {
            $q->whereLike('p.store_name', '%' . $plan['keyword'] . '%');
        }
        $ids = $q->limit(500)->column('p.product_id');
        $matched = count($ids);

        if (!$apply) {
            return app('json')->success('已解析，尚未执行', [
                'plan' => $plan,
                'matched' => $matched,
                'sample' => array_slice($ids, 0, 10),
                'need_confirm' => true,
            ]);
        }

        if (!$this->writeEnabled()) { return app('json')->fail('AI 执行入口暂未开放（D3 待 QA/经营验收）'); }
        if (!$ids) {
            throw new ValidateException('没有匹配到商品，未执行');
        }
        // 直接走内部实现，避免二次鉴权
        $res = $this->applyBatch($ctx, $ids, $plan['op'], $plan['value']);
        return app('json')->success('AI 指令已执行', ['plan' => $plan, 'done' => $res]);
    }

    private function parseAi(string $text): ?array
    {
        $t = str_replace(['，', '。', '；'], ' ', $text);

        // 分类/关键字
        $cate = null;
        foreach (['水产海鲜', '水产', '面点主食', '面点', '酒店菜肴', '料理菜', '肉禽', '凉菜', '小龙虾', '油炸', '烤肠'] as $kw) {
            if (mb_strpos($t, $kw) !== false) { $cate = $kw; break; }
        }
        $stockLt = null;
        if (preg_match('/库存(?:小于|低于|少于)\s*(\d+)/u', $t, $m)) {
            $stockLt = (int)$m[1];
        }

        // 调价
        if (preg_match('/(?:售价|价格|单价).*?(上调|下调|上涨|下降|加|减|提高|降低)\s*(\d+(?:\.\d+)?)\s*%/u', $t, $m)) {
            $pct = (float)$m[2] * (in_array($m[1], ['下调', '下降', '减', '降低'], true) ? -1 : 1);
            return ['op' => 'price_pct', 'value' => $pct, 'cate' => $cate, 'stock_lt' => $stockLt, 'desc' => ($pct > 0 ? '售价上调 ' : '售价下调 ') . abs($pct) . '%'];
        }
        if (preg_match('/(?:售价|价格|单价).*?(?:设为|改成|统一为)\s*(\d+(?:\.\d+)?)/u', $t, $m)) {
            return ['op' => 'price_set', 'value' => (float)$m[1], 'cate' => $cate, 'stock_lt' => $stockLt, 'desc' => '售价统一改为 ' . $m[1] . ' 元'];
        }
        // 库存
        if (preg_match('/库存.*?(?:设为|改成|清零|归零)\s*(\d+)?/u', $t, $m)) {
            $v = isset($m[1]) && $m[1] !== '' ? (int)$m[1] : 0;
            return ['op' => 'stock_set', 'value' => $v, 'cate' => $cate, 'stock_lt' => $stockLt, 'desc' => '库存设为 ' . $v];
        }
        // 起批量
        if (preg_match('/起批(?:量)?\s*(?:改为|设为|统一为)\s*(\d+)/u', $t, $m)) {
            return ['op' => 'min_qty', 'value' => (int)$m[1], 'cate' => $cate, 'stock_lt' => $stockLt, 'desc' => '起批量改为 ' . $m[1]];
        }
        // 成本
        if ($this->isPlatform(app()->make(PortalContextService::class)->context(app()->make(JoinTokenService::class)->resolve($this->portalToken()))))
        {
            if (preg_match('/(?:成本|供货价).*?(上调|下调|加|减)\s*(\d+(?:\.\d+)?)\s*%/u', $t, $m)) {
                $pct = (float)$m[2] * (in_array($m[1], ['下调', '减'], true) ? -1 : 1);
                return ['op' => 'cost_pct', 'value' => $pct, 'cate' => $cate, 'stock_lt' => $stockLt, 'desc' => '成本价调整 ' . $pct . '%'];
            }
        }
        // 上下架
        if (preg_match('/(下架|上架)/u', $t, $m)) {
            return ['op' => $m[1] === '下架' ? 'hide' : 'show', 'value' => 0, 'cate' => $cate, 'stock_lt' => $stockLt, 'desc' => $m[1]];
        }
        return null;
    }

    private function applyBatch(array $ctx, array $ids, string $op, $val): int
    {
        $products = Db::name('store_product')->whereIn('product_id', $ids)->where('is_del', 0)->field('product_id,mer_id,price,cost,stock')->select()->toArray();
        $done = 0;
        Db::transaction(function () use ($products, $op, $val, $ctx, &$done) {
            foreach ($products as $p) {
                $pid = (int)$p['product_id'];
                $upd = [];
                switch ($op) {
                    case 'price_pct':
                        $upd['price'] = max(round((float)$p['price'] * (1 + (float)$val / 100), 2), 0.01); break;
                    case 'price_set':
                        $upd['price'] = round((float)$val, 2); break;
                    case 'stock_set':
                        $upd['stock'] = max(0, (int)$val); break;
                    case 'min_qty':
                        $upd['once_min_count'] = max(1, (int)$val); break;
                    case 'cost_pct':
                        if (!$this->isPlatform($ctx)) continue 2;
                        $upd['cost'] = max(round((float)$p['cost'] * (1 + (float)$val / 100), 2), 0); break;
                    case 'show': $upd['is_show'] = 1; break;
                    case 'hide': $upd['is_show'] = 0; break;
                    default: continue 2;
                }
                Db::name('store_product')->where('product_id', $pid)->update($upd);
                $this->syncSpu($pid, (int)$p['mer_id']);
                $this->log((int)$ctx['uid'], (string)$ctx['role'], 'ai_' . $op, $pid, $upd);
                $done++;
            }
        });
        return $done;
    }

    // ---------------------------------------------------------------- 操作日志
    public function logs()
    {
        $c = $this->requireWrite();
        $rows = Db::name('meishida_sima_log')->order('log_id desc')->limit(50)->select()->toArray();
        return app('json')->success(['list' => $rows]);
    }

    // ---------------------------------------------------------------- 内部
    /**
     * 回刷 eb_store_spu（C 端列表/搜索真源）。
     * 直写主表的入口都必须调用；safeSync 内部已 catch 并记日志，失败不影响本次保存。
     */
    private function syncSpu(int $productId, int $merId = 0): void
    {
        try {
            app()->make(SpuSyncService::class)->safeSync($productId, $merId);
        } catch (\Throwable $e) {
            // safeSync 已兜底；这里再兜一层，绝不因索引同步让保存请求 500
        }
    }

    private function assertMerchantScope(array $ctx, int $merId): void
    {
        if ($this->isPlatform($ctx)) return;
        $mine = (int)($ctx['merchant']['mer_id'] ?? 0);
        if ($mine <= 0 || $mine !== $merId) {
            throw new ValidateException('无权操作其他商户的商品');
        }
    }

    private function castField(string $k, $v)
    {
        if (in_array($k, ['price', 'ot_price', 'min_price', self::COST_FIELD], true)) {
            return round((float)$v, 2);
        }
        if (in_array($k, ['stock', 'once_min_count', 'is_show'], true)) {
            return (int)$v;
        }
        return trim((string)$v);
    }

    private function validateUpd(array $upd): array
    {
        if (isset($upd['price']) && $upd['price'] < 0.01) throw new ValidateException('售价不能低于 0.01');
        if (isset($upd['cost']) && $upd['cost'] < 0) throw new ValidateException('供货价不能为负');
        if (isset($upd['stock']) && $upd['stock'] < 0) throw new ValidateException('库存不能为负');
        if (isset($upd['bar_code']) && $upd['bar_code'] !== '' && !preg_match('/^\d{13}$/', $upd['bar_code'])) {
            throw new ValidateException('69 码必须是 13 位数字（或留空）');
        }
        return $upd;
    }

    private function log(int $uid, string $role, string $action, int $productId, array $rest): void
    {
        Db::name('meishida_sima_log')->insert([
            'uid' => $uid,
            'role' => $role,
            'action' => $action,
            'product_id' => $productId,
            'payload' => json_encode($rest, JSON_UNESCAPED_UNICODE),
            'create_time' => date('Y-m-d H:i:s'),
        ]);
    }
}
