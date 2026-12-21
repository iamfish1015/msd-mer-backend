<?php
// +----------------------------------------------------------------------
// | 商品管理台 P0：商品列表 / 详情 / 保存 / 提交 / 批量 / 质量分
// | 路由前缀 /api/meishida/portal/product/*
// | 权限：平台超管全量；商户管理员/员工仅本店；供货价仅平台超管可见可写
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\JoinTokenService;
use app\common\services\meishida\PortalContextService;
use app\common\services\meishida\ProductAuditOperatorService;
use app\common\services\meishida\ProductSchemaService;
use app\common\services\meishida\ProductAiReviewService;
use app\common\repositories\meishida\MerchantNoticeRepository;
use app\common\services\meishida\AttrTemplateService;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class PortalProductController extends PortalAccountController
{
    /** 本次保存是否走了“低于红线价管理员强制放行” */
    protected $priceForce = false;

    // ------------------------------------------------------------ 身份
    private function identity(): array
    {
        $auth = app()->make(JoinTokenService::class)->resolve($this->portalToken());
        $ctx  = app()->make(PortalContextService::class)->context($auth);
        $caps = (array)($ctx['caps'] ?? []);
        if (empty($caps['can_product'])) {
            throw new ValidateException('当前账号没有商品维护权限');
        }
        return ['auth' => $auth, 'ctx' => $ctx, 'platform' => !empty($ctx['platform']),
                'canCost' => true];
    }

    private function scope(array $ctx): int
    {
        return empty($ctx['platform']) ? (int)($ctx['merchant']['mer_id'] ?? 0) : 0;
    }

    /** D3 写入口开关：默认关闭，验收通过后由运维置 MSD_PRODUCT_WRITE=1 */
    /** 开关文件解析：内容为空/all/1 = 全局开；否则解析数字为商户白名单 */
    private function writeFlag(): array
    {
        $file = root_path() . 'runtime/msd_product_write.flag';
        if (!is_file($file)) {
            $v = getenv('MSD_PRODUCT_WRITE');
            if ($v === false) { $v = env('MSD_PRODUCT_WRITE', '0'); }
                return ['global' => ((string)$v === '1'), 'merchants' => [], 'admin' => ((string)$v === '1')];
        }
        $c = trim((string)@file_get_contents($file));
        if ($c === '' || $c === '1' || strtolower($c) === 'all') {
            return ['global' => true, 'merchants' => [], 'admin' => true];
        }
        $ids = [];
        if (preg_match_all('/\d+/', $c, $m)) { $ids = array_values(array_unique(array_map('intval', $m[0]))); }
        return ['global' => false, 'merchants' => $ids, 'admin' => (stripos($c, 'admin') !== false)];
    }

    private function writeEnabled(): bool
    {
        $f = $this->writeFlag();
        return $f['global'] || !empty($f['merchants']) || !empty($f['admin']);
    }

    /** 商户维度：全局 / 平台超管灰度 / 商户白名单 三种放行 */
    private function writeAllowsMerchant(int $merId, bool $isPlatform = false): bool
    {
        $f = $this->writeFlag();
        if ($f['global']) { return true; }
        if (!empty($f['admin']) && $isPlatform) { return true; }
        return in_array($merId, $f['merchants'], true);
    }

    private function assertScope(array $ctx, int $merId): void
    {
        if (!empty($ctx['platform'])) {
            return;
        }
        $mine = (int)($ctx['merchant']['mer_id'] ?? 0);
        if ($mine <= 0 || $mine !== $merId) {
            throw new ValidateException('无权操作其他商户的商品');
        }
    }

    // ------------------------------------------------------------ 字段真源
    public function schema()
    {
        $i = $this->identity();
        $svc = app()->make(ProductSchemaService::class);
        return app('json')->success($svc->forRole($i['platform'], $i['canCost']));
    }

    // ------------------------------------------------------------ 列表
    public function list()
    {
        $i = $this->identity();
        [$page, $limit] = $this->getPage();
        $limit = min(max((int)$limit, 10), 200);

        $kw        = trim((string)$this->request->param('keyword', ''));
        $cateId    = (int)$this->request->param('cate_id', 0);
        $status    = (string)$this->request->param('status', '');
        $missing   = (string)$this->request->param('missing', '');
        $qualityLt = (int)$this->request->param('quality_lt', 0);
        $priceMin  = $this->request->param('price_min', null);
        $priceMax  = $this->request->param('price_max', null);
        $sort      = (string)$this->request->param('sort', 'updated_desc');

        $q = Db::name('store_product')->alias('p')
            ->leftJoin('store_category c', 'c.store_category_id = p.cate_id')
            ->leftJoin('store_category c1', 'c1.store_category_id = c.pid')
            ->leftJoin('merchant m', 'm.mer_id = p.mer_id')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0);

        $merId = $this->scope($i['ctx']);
        if ($merId > 0) {
            $q->where('p.mer_id', $merId);
        }
        // 默认排除演示数据
        if (!(int)$this->request->param('include_demo', 0)) {
            $q->where(function ($x) {
                $x->whereNull('m.mer_name')->whereOr('m.mer_name', 'not like', '演示%');
            });
        }
        if ($kw !== '') {
            $q->where(function ($x) use ($kw) {
                $x->whereLike('p.store_name', '%' . $kw . '%')
                  ->whereOr('p.bar_code', 'like', '%' . $kw . '%');
            });
        }
        if ($cateId > 0) {
            $q->where('p.cate_id', $cateId);
        }
        // 状态：在售/待审/驳回/草稿/下架（基于 ext.audit_status + is_show）
        switch ($status) {
            case 'on':      $q->where('e.audit_status', 3)->where('p.is_show', 1); break;
            case 'pending': $q->where('e.audit_status', 1); break;
            case 'rejected':$q->where('e.audit_status', 2); break;
            case 'draft':   $q->where('e.audit_status', 0); break;
            case 'off':     $q->where('p.is_show', 0)->where('e.audit_status', 3); break;
        }
        $allowedMissing = ['', 'core', 'all', 'bar', 'origin', 'box', 'net'];
        if (!in_array($missing, $allowedMissing, true)) {
            throw new ValidateException('不支持的缺项筛选：' . $missing);
        }
        switch ($missing) {
            case 'bar':
                $q->where(function ($x) { $x->whereNull('p.bar_code')->whereOr('p.bar_code', ''); });
                break;
            case 'origin':
                $q->where(function ($x) { $x->whereNull('e.origin')->whereOr('e.origin', ''); });
                break;
            case 'box':
                $q->where(function ($x) { $x->whereNull('e.box_spec')->whereOr('e.box_spec', ''); });
                break;
            case 'net':
                $q->where(function ($x) { $x->whereNull('e.net_content')->whereOr('e.net_content', ''); });
                break;
            case 'all':
                $q->where(function ($x) {
                    $x->whereNull('e.box_spec')->whereOr('e.box_spec', '')
                      ->whereOr('e.net_content', '')->whereOr('p.bar_code', '')
                      ->whereOr('e.origin', '')->whereOr('e.shelf_life', '');
                });
                break;
            case 'core':
                $q->where(function ($x) {
                    $x->whereNull('e.box_spec')->whereOr('e.box_spec', '')
                      ->whereOr('e.net_content', '')->whereOr('p.bar_code', '')
                      ->whereOr('e.shelf_life', '')->whereOr('e.storage_temp', '')
                      ->whereOr('e.origin', '');
                });
                break;
        }
        if ($qualityLt > 0) {
            $q->where('e.quality_score', '<', $qualityLt);
        }
        if ($priceMin !== null && $priceMin !== '') {
            $q->where('p.price', '>=', (float)$priceMin);
        }
        if ($priceMax !== null && $priceMax !== '') {
            $q->where('p.price', '<=', (float)$priceMax);
        }

        $total = (clone $q)->count();
        $order = ['p.product_id' => 'desc'];
        if ($sort === 'price_asc')  $order = ['p.price' => 'asc'];
        if ($sort === 'price_desc') $order = ['p.price' => 'desc'];
        if ($sort === 'stock_asc')  $order = ['p.stock' => 'asc'];
        if ($sort === 'quality_asc')$order = ['e.quality_score' => 'asc'];

        $rows = $q->field('p.product_id,p.mer_id,p.store_name,p.image,p.slider_image,p.cate_id,p.price,p.cost,p.min_price,p.ot_price,p.stock,p.unit_name,p.bar_code,p.once_min_count,p.is_show,p.create_time,e.update_time as update_time,c.cate_name,c1.cate_name as cate1_name,m.mer_name,e.box_spec,e.net_content,e.origin,e.is_import,e.shelf_life,e.storage_temp,e.audit_status,e.reject_reason,e.quality_score,e.price_risk')
            ->order($order)->page($page, $limit)->select()->toArray();

        // 状态卡统计（不受分页影响，但受商户范围约束）
        $base = Db::name('store_product')->alias('p')
            ->leftJoin('merchant m', 'm.mer_id = p.mer_id')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0)
            ->where(function ($x) { $x->whereNull('m.mer_name')->whereOr('m.mer_name', 'not like', '演示%'); });
        if ($merId > 0) {
            $base->where('p.mer_id', $merId);
        }
        $cards = [
            'on'       => (clone $base)->where('e.audit_status', 3)->where('p.is_show', 1)->count(),
            'pending'  => (clone $base)->where('e.audit_status', 1)->count(),
            'rejected' => (clone $base)->where('e.audit_status', 2)->count(),
            'draft'    => (clone $base)->where('e.audit_status', 0)->count(),
            'off'      => (clone $base)->where('e.audit_status', 3)->where('p.is_show', 0)->count(),
        ];

        $canCost = true;
        foreach ($rows as &$r) {
            $r['product_id'] = (int)$r['product_id'];
            $r['mer_id'] = (int)$r['mer_id'];
            $r['price_risk'] = (int)($r['price_risk'] ?? 0);
            if (!$canCost) {
                unset($r['cost']);
            }
            $r['price'] = (float)$r['price'];
            $r['stock'] = (int)$r['stock'];
            $r['audit_status'] = (int)($r['audit_status'] ?? 3);
            $r['quality_score'] = (int)($r['quality_score'] ?? 0);
            $slides = $r['slider_image'] ?? [];
            if (is_string($slides)) {
                $slides = json_decode($slides, true) ?: [];
            }
            $r['shots'] = array_values(array_filter((array)$slides, function ($u) {
                return is_string($u) && strpos($u, '/msd/shots/') !== false;
            }));
            unset($r['slider_image']);
        }
        unset($r);

        return app('json')->success([
            'list' => $rows, 'total' => (int)$total, 'page' => (int)$page, 'limit' => $limit,
            'cards' => $cards, 'can_cost' => $canCost,
        ]);
    }

    // ------------------------------------------------------------ 详情
    public function detail()
    {
        $i = $this->identity();
        $id = (int)$this->request->param('product_id', 0);
        $p = Db::name('store_product')->where('product_id', $id)->where('is_del', 0)->find();
        if (!$p) {
            throw new ValidateException('商品不存在');
        }
        $this->assertScope($i['ctx'], (int)$p['mer_id']);

        $ext = Db::name('meishida_product_ext')->where('product_id', $id)->find() ?: [];
        $attrs = Db::name('meishida_product_attr_value')->alias('v')
            ->leftJoin('meishida_attr_def d', 'd.attr_id = v.attr_id')
            ->where('v.product_id', $id)
            ->field('v.attr_id,d.attr_key,d.name,v.value_text,v.value_num')
            ->select()->toArray();

        $cate = Db::name('store_category')->where('store_category_id', (int)$p['cate_id'])->find();
        $parent = $cate && $cate['pid'] ? Db::name('store_category')->where('store_category_id', (int)$cate['pid'])->value('cate_name') : '';
        $attrTpl = app()->make(AttrTemplateService::class)->forCate((int)$p['cate_id'], array_merge($ext, ['_product_id' => $id]));

        if (!$i['canCost']) {
            unset($p['cost']);
        }
        return app('json')->success([
            'product'  => $p,
            'ext'      => $ext,
            // 1.0.273 5+2：统一 compliance DTO（storage←ext.storage_temp；exec_standard/box_spec←同名 ext 列；旧字段仍保留在 ext）
            'compliance' => [
                'net_content' => (string)($ext['net_content'] ?? ''),
                'shelf_life' => (string)($ext['shelf_life'] ?? ''),
                'storage' => (string)($ext['storage_temp'] ?? ''),
                'storage_temp' => (string)($ext['storage_temp'] ?? ''),
                'exec_standard' => (string)($ext['exec_standard'] ?? ''),
                'origin' => (string)($ext['origin'] ?? ''),
                'is_import' => (int)($ext['is_import'] ?? 0) === 1 ? 1 : 0,
                'import_docs' => (string)($ext['import_docs'] ?? ''),
                'producer' => (string)($ext['producer'] ?? ''),
                'license_no' => (string)($ext['license_no'] ?? ''),
                'packaging_image' => (string)($ext['packaging_image'] ?? ''),
                'box_spec' => (string)($ext['box_spec'] ?? ''),
            ],
            'box_spec' => (string)($ext['box_spec'] ?? ''),
            'attrs'    => $attrs,
            'attr_tpl' => $attrTpl,
            'cate'     => ['id' => (int)$p['cate_id'], 'name' => $cate['cate_name'] ?? '', 'parent' => $parent],
            'schema'   => app()->make(ProductSchemaService::class)->forRole($i['platform'], $i['canCost']),
        ]);
    }


    // ------------------------------------------------------------ 类目属性模板（D4 动态表单）
    public function attrTemplate()
    {
        $this->identity();
        $cateId = (int)$this->request->param('cate_id', 0);
        if ($cateId <= 0) {
            throw new ValidateException('缺少 cate_id');
        }
        $tpl = app()->make(AttrTemplateService::class)->forCate($cateId);
        return app('json')->success($tpl);
    }

    // ------------------------------------------------------------ 质量分（D4）
    public function qualityRecalc()
    {
        if (!$this->writeEnabled()) {
            return app('json')->fail('写入口暂未开放（D3 待 QA/经营验收）');
        }
        $i = $this->identity();
        $pid = (int)$this->request->param('product_id', 0);
        $svc = app()->make(\app\common\services\meishida\QualityScoreService::class);
        if ($pid > 0) {
            $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
            if (!$p) { throw new ValidateException('商品不存在'); }
            $this->assertScope($i['ctx'], (int)$p['mer_id']);
            [$score, $missing] = $svc->recalc($pid);
            return app('json')->success(['product_id' => $pid, 'score' => $score, 'missing' => $missing]);
        }
        $merId = $this->scope($i['ctx']);
        $res = $svc->recalcBatch($merId, 500);
        return app('json')->success($res);
    }

    // ------------------------------------------------------------ 质量分概览（D4）
    public function qualitySummary()
    {
        $i = $this->identity();
        $merId = $this->scope($i['ctx']);
        $q = Db::name('store_product')->alias('p')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0);
        if ($merId > 0) { $q->where('p.mer_id', $merId); }
        $rows = $q->field('p.product_id,e.quality_score,e.box_spec,e.net_content,e.origin,e.shelf_life,e.storage_temp,p.bar_code,p.image')
            ->select()->toArray();
        $total = count($rows);
        $missing = ['box_spec' => 0, 'net_content' => 0, 'bar_code' => 0, 'shelf_life' => 0, 'storage_temp' => 0, 'origin' => 0, 'image' => 0];
        $sum = 0; $below60 = 0;
        foreach ($rows as $r) {
            $sum += (int)$r['quality_score'];
            if ((int)$r['quality_score'] < 60) { $below60++; }
            foreach ($missing as $k => $_v) {
                if ($k === 'image') { if (empty($r['image'])) { $missing[$k]++; } }
                elseif (empty($r[$k])) { $missing[$k]++; }
            }
        }
        return app('json')->success([
            'total' => $total,
            'avg' => $total > 0 ? round($sum / $total, 1) : 0,
            'below60' => $below60,
            'missing' => $missing,
        ]);
    }

    // ------------------------------------------------------------ 新建/保存
    public function saveProduct()
    {
        if (!$this->writeEnabled()) {
            return app('json')->fail('写入口暂未开放（D3 待 QA/经营验收）');
        }
        $i = $this->identity();
        $id = (int)$this->request->param('product_id', 0);
        $schemaSvc = app()->make(ProductSchemaService::class);
        $post = $this->request->post();
        $isNew = $id <= 0;

        $merId = $this->scope($i['ctx']);
        if ($isNew && $i['platform']) {
            $merId = (int)$this->request->param('mer_id', 0);
            if ($merId <= 0) {
                throw new ValidateException('请选择归属商户（mer_id）');
            }
        }

        // 字段（单一真源）白名单取值
        $conf = config('product_schema');
        $map = [];
        foreach ($conf['fields'] as $k => $f) {
            if (in_array($f['type'], ['images', 'json'], true)) {
                continue;
            }
            if (!array_key_exists($k, $post)) {
                continue;
            }
            if (!empty($f['admin_only']) && !$i['canCost']) {
                continue;
            }
            $v = $post[$k];
            switch ($f['type']) {
                case 'money':  $v = round((float)$v, 2); break;
                case 'int':    $v = (int)$v; break;
                case 'number': $v = (float)$v; break;
                case 'bool':   $v = ((string)$v === '1' || $v === true) ? 1 : 0; break;
                default:       $v = trim((string)$v);
            }
            $map[$k] = $v;
        }
        // 1.0.273 5+2：外部合规 key `storage` ↔ ext 列 `storage_temp`；兼容旧入口只传 storage_temp
        if (!array_key_exists('storage', $map) && array_key_exists('storage_temp', $map)) {
            $map['storage'] = $map['storage_temp'];
        }
        if (array_key_exists('storage', $map)) {
            $map['storage_temp'] = $map['storage'];
        }

        // 格式校验：69 码（有值则必须 13 位数字）
        $bar = (string)($map['bar_code'] ?? '');
        if ($bar !== '' && !preg_match('/^\d{13}$/', $bar)) {
            throw new ValidateException('69 码必须是 13 位数字（或留空）');
        }

        // 必填校验（仅提交时强制，保存草稿只记录缺项）
        $submit = (int)$this->request->param('submit', 0);
        // 提交时用库里现值补齐未传字段，避免「只传 product_id+submit」被误判缺项
        if ($submit === 1 && !$isNew) {
            $cur = Db::name('store_product')->where('product_id', $id)->where('is_del', 0)->find();
            if ($cur) {
                foreach (['store_name','cate_id','price','stock'] as $k) {
                    if (!isset($map[$k]) || $map[$k] === '') { $map[$k] = $cur[$k]; }
                }
                $curExt = Db::name('meishida_product_ext')->where('product_id', $id)->find() ?: [];
                // P0-2/5+2：合规字段回填（含进口单证/生产商/SC/执行标准/包装图），未传时以库中现值为准
                foreach (['box_spec','net_content','shelf_life','storage_temp','exec_standard','origin','is_import',
                             'import_docs','producer','license_no','packaging_image'] as $k) {
                    if (!isset($map[$k]) || $map[$k] === '') { $map[$k] = $curExt[$k] ?? ''; }
                }
                // storage 兼容：legacy storage_temp → storage；并保持双向一致
                if (!isset($map['storage']) || $map['storage'] === '') {
                    $map['storage'] = $map['storage_temp'] ?? ($curExt['storage_temp'] ?? '');
                }
                $map['storage_temp'] = $map['storage'];
            }
        }
        if ($submit) {
            // P0-2：核心必填 + 预包装合规必填 + 条件必填（进口单证），缺失项一次性提示
            $groups = $schemaSvc->missingRequiredGroups($map);
            $groupNames = ['core' => [], 'compliance' => [], 'conditional' => []];
            foreach (['core', 'compliance', 'conditional'] as $g) {
                foreach ($groups[$g] as $k) {
                    $groupNames[$g][] = $schemaSvc->fieldName($k);
                }
            }
            $missing = array_merge($groupNames['core'], $groupNames['compliance'], $groupNames['conditional']);
            // 主图强制 1 张（更新时可沿用库里已有主图）
            $mainImgs = (array)($post['images_main'] ?? []);
            $mainImgs = array_values(array_filter(array_map('strval', $mainImgs)));
            if (!$mainImgs && !$isNew) {
                $curImg = Db::name('store_product')->where('product_id', $id)->value('image');
                if (!empty($curImg)) { $mainImgs = [$curImg]; }
            }
            if (!$mainImgs) { $missing[] = '主图'; }
            if (!empty($missing)) {
                // B 方案（2026-12-13）：存量商品复审合规临时白名单
                // 仅当「存量商品 && 只缺合规必填组（5+2：净含量/保质期/产地/生产商/贮存条件）&& 核心/条件/主图齐全 && 名单命中未过期」时放行，并留痕
                // （1.0.273 5+2：SC/执行标准/包装图为选填，不参与该缺项分组）
                $waived = false;
                if (!$isNew && empty($groups['core']) && empty($groups['conditional'])
                    && !empty($groups['compliance']) && $mainImgs) {
                    $whitelist = app()->make(\app\common\services\meishida\ProductComplianceWhitelistService::class);
                    if ($whitelist->isWhitelisted($id)) {
                        $whitelist->hit(
                            $id,
                            'portal_submit',
                            $groupNames['compliance'],
                            ['uid' => (int)($i['ctx']['uid'] ?? 0), 'role' => (string)($i['ctx']['role'] ?? '')]
                        );
                        $waived = true;
                    }
                }
                if (!$waived) {
                    throw new ValidateException('还有必填项未填：' . implode('、', $missing));
                }
            }
        }

        // 价格红线：以商户设置的最低成本价（cost）为基准；售价/最低批发价/阶梯价不得低于红线
        $minP = (float)($map['min_price'] ?? 0);
        $costP = (float)($map['cost'] ?? 0);
        $priceP = (float)($map['price'] ?? 0);
        if ($costP > 0 && $minP > 0 && $minP < $costP) {
            throw new ValidateException('最低批发价不能低于红线价（最低成本价 ' . $costP . ' 元）');
        }
        if ($costP > 0 && $priceP > 0 && $priceP < $costP) {
            $forcePrice = (int)$this->request->param('force_price', 0) === 1 && !empty($i['platform']);
            if (!$forcePrice) {
                throw new ValidateException('售价低于红线价（最低成本价 ' . $costP . ' 元），默认禁止上架；如确需上架，请联系客服/提交审核，由平台管理员强制放行');
            }
            $this->priceForce = true;
        }
        if ($minP > 0 && $priceP > 0 && $priceP < $minP) {
            throw new ValidateException('售价不能低于最低批发价（' . $minP . ' 元）');
        }
        if ($submit && $costP <= 0) {
            throw new ValidateException('请先设置最低成本价（红线价），再提交审核/上架');
        }
        $risk = 0;
        if ($costP <= 0) $risk = 1;
        elseif (($minP > 0 && $minP < $costP) || ($priceP > 0 && $priceP < $costP)) $risk = 2;
        elseif ($minP > 0 && $priceP > 0 && $priceP < $minP) $risk = 1;

        $core = [
            'store_name', 'store_info', 'cate_id', 'unit_name', 'keyword', 'video_link',
            'price', 'cost', 'min_price', 'ot_price', 'stock', 'once_min_count', 'is_show',
        ];
        // P0-2/5+2：合规字段落 eb_meishida_product_ext（含 import_docs/producer/license_no/exec_standard/packaging_image）
        $extFields = ['box_spec', 'net_content', 'shelf_life', 'storage_temp', 'exec_standard', 'origin', 'is_import',
            'import_docs', 'producer', 'license_no', 'packaging_image', 'variety'];
        // storage 外部 key 与 ext 列 storage_temp 同步（写库统一用 storage_temp）
        if (array_key_exists('storage', $map)) {
            $map['storage_temp'] = $map['storage'];
        }

        $now = date('Y-m-d H:i:s');

        // 商户白名单（更新时取商品归属商户）
        if (!$isNew) {
            $existRow = Db::name('store_product')->where('product_id', $id)->where('is_del', 0)->find();
            if ($existRow && !$this->writeAllowsMerchant((int)$existRow['mer_id'], !empty($i['platform']))) {
                throw new ValidateException('该商户写入口未开放（灰度白名单）');
            }
        } elseif (!$this->writeAllowsMerchant($merId, !empty($i['platform']))) {
            throw new ValidateException('该商户写入口未开放（灰度白名单）');
        }

        $auditRequired = \app\common\services\meishida\ProductAuditConfig::required();
        $pid = Db::transaction(function () use ($isNew, $id, $map, $core, $extFields, $merId, $i, $now, $post, $submit, $risk) {
            $row = [];
            foreach ($core as $k) {
                if (array_key_exists($k, $map)) { $row[$k] = $map[$k]; }
            }
            if (isset($map['bar_code'])) { $row['bar_code'] = (string)$map['bar_code']; }
            if (isset($post['images_main'])) {
                $main = (array)$post['images_main'];
                $row['image'] = (string)($main[0] ?? '');
                $row['slider_image'] = json_encode(array_values(array_filter(array_map('strval', $main))), JSON_UNESCAPED_UNICODE);
            }
            if ($isNew) {
                $row['mer_id'] = $merId;
                $row['is_show'] = 0;
                $row['is_del'] = 0;
                $row['status'] = 1;
                $row['mer_status'] = 1;
                $row['create_time'] = $now;
                $row['spec_type'] = !empty($post['spec_type_multi']) ? 1 : 0;
                $pid = (int)Db::name('store_product')->insertGetId($row);
            } else {
                $pid = $id;
                $exist = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
                if (!$exist) { throw new ValidateException('商品不存在'); }
                $this->assertScope($i['ctx'], (int)$exist['mer_id']);
                $oldExt = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
                $diff = [];
                foreach ($row as $k => $v) {
                    $oldV = $exist[$k] ?? null;
                    if ((string)$oldV !== (string)$v) { $diff[$k] = ['old' => $oldV, 'new' => $v]; }
                }
                foreach ($extFields as $k) {
                    if (!array_key_exists($k, $map)) { continue; }
                    $oldV = $oldExt[$k] ?? null;
                    if ((string)$oldV !== (string)$map[$k]) { $diff['ext.' . $k] = ['old' => $oldV, 'new' => $map[$k]]; }
                }
                $GLOBALS['__msd_diff'] = $diff;
                Db::name('store_product')->where('product_id', $pid)->update($row);
            }

            // 扩展字段
            $ext = [];
            foreach ($extFields as $k) {
                if (array_key_exists($k, $map)) { $ext[$k] = (string)$map[$k]; }
            }
            if (array_key_exists('bar_code', $map)) { /* 69码在主表 */ }
            $ext['update_time'] = $now;
            $ext['price_risk'] = $risk;
            $has = Db::name('meishida_product_ext')->where('product_id', $pid)->find();
            if ($has) {
                Db::name('meishida_product_ext')->where('product_id', $pid)->update($ext);
            } else {
                Db::name('meishida_product_ext')->insert(array_merge(['product_id' => $pid], $ext));
            }

            // 类目属性（key → value）
            if (!empty($post['attrs']) && is_array($post['attrs'])) {
                foreach ($post['attrs'] as $key => $val) {
                    $key = preg_replace('/[^a-z0-9_]/i', '', (string)$key);
                    if ($key === '') { continue; }
                    $attrId = $this->attrKeyId($key);
                    if (!$attrId) { continue; }
                    $val = is_scalar($val) ? trim((string)$val) : json_encode($val, JSON_UNESCAPED_UNICODE);
                    $exists = Db::name('meishida_product_attr_value')->where('product_id', $pid)->where('attr_id', $attrId)->find();
                    $data = ['value_text' => $val, 'value_num' => is_numeric($val) ? (float)$val : null, 'update_time' => $now];
                    if ($exists) {
                        Db::name('meishida_product_attr_value')->where('id', $exists['id'])->update($data);
                    } else {
                        Db::name('meishida_product_attr_value')->insert(array_merge(['product_id' => $pid, 'attr_id' => $attrId], $data));
                    }
                }
            }

            // 状态：提交→待审；新建→草稿；纯更新→保持原状态（不因保存草稿把在售商品打成草稿）
            if ($submit === 1) {
                Db::name('meishida_product_ext')->where('product_id', $pid)->update(['audit_status' => 1, 'submit_time' => $now]);
            } elseif ($isNew) {
                Db::name('meishida_product_ext')->where('product_id', $pid)->update(['audit_status' => 0]);
            }
            Db::name('meishida_sima_log')->insert([
                'uid' => (int)($i['ctx']['uid'] ?? 0), 'role' => (string)($i['ctx']['role'] ?? ''),
                'action' => $isNew ? 'product_create' : 'product_update', 'product_id' => $pid,
                'payload' => json_encode(['submit' => $submit, 'fields' => array_keys($map), 'diff' => ($GLOBALS['__msd_diff'] ?? []), 'force_price' => $this->priceForce], JSON_UNESCAPED_UNICODE), 'create_time' => $now,
            ]);
            // 本入口直写 eb_store_product（价格/名称/主图/划线价），不经 ProductRepository::edit，
            // 必须显式回刷 eb_store_spu（C 端列表/搜索真源），否则「列表旧值、详情新值」。
            app()->make(\app\common\service\meishida\SpuSyncService::class)->safeSync((int)$pid, (int)$merId);
            return $pid;
        });

        // 1.0.271 免审核开关：关闭时提交即自动通过并上架（与 SP 审核台通过同口径）
        if ($submit === 1 && !$auditRequired) {
            Db::name('store_product')->where('product_id', (int)$pid)->update([
                'is_show' => 1, 'status' => 1, 'mer_status' => 1, 'is_used' => 1,
            ]);
            Db::name('meishida_product_ext')->where('product_id', (int)$pid)->update([
                'audit_status' => 3, 'audit_time' => $now, 'submit_time' => $now, 'reject_reason' => '',
            ] + ProductAuditOperatorService::systemColumns());
            try {
                app()->make(\app\common\repositories\store\product\SpuRepository::class)->changeStatus((int)$pid, 0);
            } catch (\Throwable $e) {
                Log::error('saveProduct auto-approve spu sync failed pid=' . (int)$pid . ' ' . $e->getMessage());
            }
            try {
                \think\facade\Cache::tag('get_product')->clear();
                cache('_get_content_' . (int)$pid, null);
            } catch (\Throwable $e) {
            }
        }

        // P0 通知 1.0.267：商品提交审核 → product.submitted（商户管理员回执 + 平台运营待审）
        // 文案口径：只写「已提交审核」，不写「已上架/发布成功」；开关=0 时不写。
        if ($submit === 1) {
            try {
                $pRow = Db::name('store_product')->where('product_id', (int)$pid)->field('product_id,mer_id,store_name')->find() ?: [];
                $merIdRow = (int)($pRow['mer_id'] ?? 0);
                if ($auditRequired) {
                    \app\common\services\meishida\NoticeDispatchService::fire('product.submitted', [
                        'product_id' => (int)$pid,
                        'mer_id' => $merIdRow,
                        'mer_name' => (string)Db::name('merchant')->where('mer_id', $merIdRow)->value('mer_name'),
                        'product_name' => (string)($pRow['store_name'] ?? ''),
                        'submit_time' => date('Y-m-d H:i:s'),
                        'actor_uid' => (int)($i['ctx']['uid'] ?? 0),
                        'allow_self' => true,
                    ]);
                } else {
                    \app\common\services\meishida\NoticeDispatchService::fire('product.approved', [
                        'product_id' => (int)$pid,
                        'mer_id' => $merIdRow,
                        'product_name' => (string)($pRow['store_name'] ?? ''),
                        'reason' => '',
                        'result' => '已通过并上架（当前免审核）',
                        'audit_time' => $now,
                        'actor_admin_id' => (int)($i['ctx']['admin_id'] ?? 0),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('notify v2 product submit fail pid=' . (int)$pid . ': ' . $e->getMessage());
            }
        }

        return app('json')->success(
            $submit ? ($auditRequired ? '已提交审核' : '已上架（当前免审核）') : '已保存草稿',
            ['product_id' => (int)$pid]
        );
    }

    /** 属性 key → attr_id（不存在则创建定义，保证三层属性可扩展） */
    private function attrKeyId(string $key): int
    {
        $one = Db::name('meishida_attr_def')->where('attr_key', $key)->find();
        if ($one) { return (int)$one['attr_id']; }
        $id = (int)Db::name('meishida_attr_def')->insertGetId([
            'attr_key' => $key, 'name' => $key, 'grp' => 'basic', 'type' => 'text',
            'required_level' => 0, 'show_in_detail' => 1, 'sort' => 200, 'status' => 1,
            'is_custom' => 1, 'create_time' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    // ------------------------------------------------------------ 图片上传
    public function upload()
    {
        $i = $this->identity();
        $merId = $this->scope($i['ctx']);
        if (!$this->writeEnabled() || ($merId > 0 && !$this->writeAllowsMerchant($merId))) {
            return app('json')->fail('图片上传暂未开放（D3 待 QA/经营验收）');
        }
        $file = $this->request->file('file');
        if (!$file) { throw new ValidateException('请选择图片'); }
        $ext = strtolower($file->getOriginalExtension());
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) { throw new ValidateException('只支持 jpg/png/webp'); }
        if ($file->getSize() > 10 * 1024 * 1024) { throw new ValidateException('单张不超过 10MB'); }
        $path = $file->getRealPath();
        [$w, $h] = getimagesize($path) ?: [0, 0];
        $sha = hash_file('sha256', $path);

        $exist = Db::name('meishida_media_asset')->where('sha256', $sha)->find();
        if ($exist) {
            return app('json')->success(['asset_id' => (int)$exist['asset_id'], 'url' => $exist['url']]);
        }

        $merId = $this->scope($i['ctx']);
        // 存到 mer 站 public/uploads，由 mer nginx 直接提供，避免写 crmeb 容器内 /www 导致 404
        $dir = 'uploads/meishida/product/' . ($merId > 0 ? $merId : 'admin') . '/' . date('Ym');
        $root = root_path() . 'public/' . $dir;
        if (!is_dir($root)) { @mkdir($root, 0755, true); }
        $name = substr($sha, 0, 16) . '.jpg';
        $dest = $root . '/' . $name;

        // 压缩到长边 ≤1500
        $info = getimagesize($path);
        $src = null;
        if ($info && $info[2] === IMAGETYPE_PNG) { $src = @imagecreatefrompng($path); }
        elseif ($info && $info[2] === IMAGETYPE_WEBP) { $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : null; }
        else { $src = @imagecreatefromjpeg($path); }
        if ($src) {
            $sw = imagesx($src); $sh = imagesy($src);
            $scale = min(1.0, 1500 / max($sw, $sh));
            $nw = max(1, (int)($sw * $scale)); $nh = max(1, (int)($sh * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $sw, $sh);
            imagejpeg($dst, $dest, 82);
            imagedestroy($dst); imagedestroy($src);
            $w = $nw; $h = $nh;
        } else {
            $file->move($root, $name);
        }

        $url = 'https://mer.simadongpin.com/' . $dir . '/' . $name;
        $assetPath = $dir . '/' . $name;
        // 优先上传七牛 CDN（oss.simadongpin.com），失败再保留本地
        $qkey = 'msd/product/' . ($merId > 0 ? $merId : 'admin') . '/' . date('Ym') . '/' . $name;
        $qurl = $this->qiniuPut($dest, $qkey);
        if ($qurl !== '') {
            $url = $qurl;
            $assetPath = $qkey;
            @unlink($dest);
        }
        $assetId = (int)Db::name('meishida_media_asset')->insertGetId([
            'mer_id' => $merId, 'kind' => 'gallery', 'url' => $url, 'path' => $assetPath,
            'sha256' => $sha, 'width' => $w, 'height' => $h, 'bytes' => (int)@filesize($dest),
            'source' => 'upload', 'status' => 1, 'create_time' => date('Y-m-d H:i:s'),
        ]);
        return app('json')->success(['asset_id' => $assetId, 'url' => $url]);
    }

    /** 读取 Qiniu 配置（env 优先，.env 兜底） */
    private function qiniuConf(): array
    {
        $read = function (string $key, string $default = '') {
            $v = env($key, null);
            if ($v !== null && $v !== '') return (string)$v;
            $v = getenv($key);
            if ($v !== false && $v !== '') return (string)$v;
            $f = '/var/www/.env';
            if (is_file($f)) {
                foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    $line = trim($line);
                    if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                    [$k, $val] = explode('=', $line, 2);
                    if (trim($k) === $key) return trim(trim($val), '"\'');
                }
            }
            return $default;
        };
        return [
            'ak' => $read('QINIU_ACCESS_KEY'),
            'sk' => $read('QINIU_SECRET_KEY'),
            'bucket' => $read('QINIU_BUCKET', 'meishida-prod'),
            'domain' => rtrim($read('QINIU_DOMAIN', 'https://oss.simadongpin.com'), '/'),
        ];
    }

    /** 上传文件到七牛，返回 CDN URL；失败返回空串 */
    private function qiniuPut(string $localFile, string $key): string
    {
        $c = $this->qiniuConf();
        if ($c['ak'] === '' || $c['sk'] === '' || !is_file($localFile)) return '';
        try {
            $auth = new \Qiniu\Auth($c['ak'], $c['sk']);
            $token = $auth->uploadToken($c['bucket']);
            $mgr = new \Qiniu\Storage\UploadManager();
            [$ret, $err] = $mgr->putFile($token, $key, $localFile);
            if ($err !== null) {
                Log::error('qiniu upload failed: ' . (is_object($err) && method_exists($err, 'message') ? $err->message() : json_encode($err)));
                return '';
            }
            return $c['domain'] . '/' . ltrim($key, '/');
        } catch (\Throwable $e) {
            Log::error('qiniu upload exception: ' . $e->getMessage());
            return '';
        }
    }


    // ------------------------------------------------------------ 按筛选导出 xlsx（D6-A3）
    public function exportProducts()
    {
        $i = $this->identity();
        $q = Db::name('store_product')->alias('p')
            ->leftJoin('store_category c', 'c.store_category_id = p.cate_id')
            ->leftJoin('store_category c1', 'c1.store_category_id = c.pid')
            ->leftJoin('merchant m', 'm.mer_id = p.mer_id')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0);
        $merId = $this->scope($i['ctx']);
        if ($merId > 0) { $q->where('p.mer_id', $merId); }
        $kw = trim((string)$this->request->param('keyword', ''));
        if ($kw !== '') { $q->whereLike('p.store_name', '%' . $kw . '%'); }
        $status = (string)$this->request->param('status', '');
        if ($status === 'on') { $q->where('e.audit_status', 3)->where('p.is_show', 1); }
        elseif ($status === 'pending') { $q->where('e.audit_status', 1); }
        elseif ($status === 'rejected') { $q->where('e.audit_status', 2); }
        elseif ($status === 'draft') { $q->where('e.audit_status', 0); }
        $missing = (string)$this->request->param('missing', '');
        if ($missing === 'bar') { $q->where(function ($x) { $x->whereNull('p.bar_code')->whereOr('p.bar_code', ''); }); }
        if ($missing === 'origin') { $q->where(function ($x) { $x->whereNull('e.origin')->whereOr('e.origin', ''); }); }
        $rows = $q->field('p.product_id,p.store_name,c1.cate_name as c1,c.cate_name as c2,p.unit_name,p.price,p.cost,p.min_price,p.ot_price,p.stock,p.once_min_count,p.bar_code,e.box_spec,e.net_content,e.shelf_life,e.storage_temp,e.exec_standard,e.origin,e.is_import,e.quality_score,m.mer_name,p.is_show,e.audit_status')
            ->order('p.product_id asc')->limit(5000)->select()->toArray();

        $head = ['商品ID','商品名称','一级分类','二级分类','单位','售价','供货价','最低批发价','市场价','库存','起批量','69码','箱规','净含量','保质期','贮存条件','执行标准','产地','是否进口','质量分','商户','在售','审核状态'];
        $sheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $ws = $sheet->getActiveSheet();
        $ws->setTitle('商品导出');
        $ws->fromArray($head, null, 'A1');
        $r = 2;
        foreach ($rows as $row) {
            $ws->fromArray([
                (int)$row['product_id'], $row['store_name'], $row['c1'], $row['c2'], $row['unit_name'],
                (float)$row['price'], ($i['canCost'] ? (float)$row['cost'] : ''), (float)$row['min_price'], (float)$row['ot_price'],
                (int)$row['stock'], (int)$row['once_min_count'], $row['bar_code'], $row['box_spec'], $row['net_content'],
                $row['shelf_life'], $row['storage_temp'], (string)($row['exec_standard'] ?? ''), $row['origin'], ((int)$row['is_import'] ? '是' : '否'),
                (int)$row['quality_score'], $row['mer_name'], ((int)$row['is_show'] ? '是' : '否'),
                ((int)$row['audit_status'] === 3 ? '已上架' : ((int)$row['audit_status'] === 1 ? '待审' : ((int)$row['audit_status'] === 2 ? '驳回' : '草稿')))
            ], null, 'A' . $r);
            $r++;
        }
        for ($c = 1; $c <= count($head); $c++) {
            $ws->getColumnDimensionByColumn($c)->setWidth(16);
        }
        $ws->getColumnDimension('B')->setWidth(36);
        $file = '每食达-商品导出-' . date('Ymd-His') . '.xlsx';
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($sheet);
        ob_start(); $writer->save('php://output'); $bin = ob_get_clean();
        return response($bin, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $file . '"',
        ]);
    }


    // ------------------------------------------------------------ 审核出口（P0 必改 3）
    public function reviewList()
    {
        $i = $this->identity();
        if (!$i['platform']) { throw new ValidateException('仅平台管理员可审核'); }
        [$page, $limit] = $this->getPage();
        $limit = min(max((int)$limit, 10), 200);
        $q = Db::name('store_product')->alias('p')
            ->leftJoin('store_category c', 'c.store_category_id = p.cate_id')
            ->leftJoin('merchant m', 'm.mer_id = p.mer_id')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->where('p.is_del', 0)->where('e.audit_status', 1);
        $total = (clone $q)->count();
        $rows = $q->field('p.product_id,p.store_name,p.price,p.stock,p.image,p.mer_id,m.mer_name,e.submit_time,e.quality_score')
            ->order('p.product_id desc')->page($page, $limit)->select()->toArray();
        return app('json')->success([
            'list' => $rows,
            'total' => (int)$total,
            'page' => (int)$page,
            'limit' => $limit,
            'audit_enabled' => \app\common\services\meishida\ProductAuditConfig::required(),
        ]);
    }

    /** 商品 AI 初审（只给建议，不替代人工审核） */
    public function aiReview()
    {
        $i = $this->identity();
        if (!$i['platform']) throw new ValidateException('仅平台管理员可使用 AI 初审');
        $pid = (int)$this->request->param('product_id', 0);
        $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
        if (!$p) throw new ValidateException('商品不存在');
        $e = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
        $cate = '';
        if (!empty($p['cate_id'])) {
            $cate = (string)(Db::name('store_category')->where('store_category_id', (int)$p['cate_id'])->value('cate_name') ?? '');
        }
        $slider = json_decode((string)($p['slider_image'] ?? '[]'), true) ?: [];
        $data = array_merge($p, $e, [
            'cate_name' => $cate,
            'image_count' => count($slider) + (!empty($p['image']) ? 1 : 0),
        ]);
        try {
            $res = app()->make(ProductAiReviewService::class)->review($data);
        } catch (\Throwable $ex) {
            $res = ['score' => 0, 'conclusion' => 'AI 暂不可用', 'risks' => [], 'suggestions' => [], 'model' => '', 'source' => 'error', 'raw' => mb_substr($ex->getMessage(), 0, 200)];
        }
        try {
            Db::name('meishida_sima_log')->insert([
                'uid' => (int)($i['ctx']['uid'] ?? 0), 'role' => 'platform', 'action' => 'product_ai_review',
                'product_id' => $pid,
                'payload' => json_encode($res, JSON_UNESCAPED_UNICODE),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e2) {
        }
        return app('json')->success($res);
    }

    public function reviewDecide()
    {
        $i = $this->identity();
        if (!$i['platform']) { throw new ValidateException('仅平台管理员可审核'); }
        $pid = (int)$this->request->param('product_id', 0);
        $decision = (string)$this->request->param('decision', '');
        $reason = trim((string)$this->request->param('reason', ''));
        if (!in_array($decision, ['approve', 'reject'], true)) { throw new ValidateException('参数错误'); }
        $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
        if (!$p) { throw new ValidateException('商品不存在'); }
        $ext = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
        $now = date('Y-m-d H:i:s');
        // 2026-12-21：审核人快照。录入站平台 token 只带账号（无 admin_id）→ 用账号反查 eb_system_admin；
        //   查不到时仍按 admin_id=0 落库（姓名「平台管理员」），不编造、不影响审核。
        $adminId = (int)($i['ctx']['admin_id'] ?? 0);
        if ($adminId <= 0 && (string)($i['ctx']['account'] ?? '') !== '') {
            try {
                $adminId = (int)Db::name('system_admin')
                    ->where('account', (string)$i['ctx']['account'])
                    ->value('admin_id');
            } catch (\Throwable $e) {
                $adminId = 0;
            }
        }
        $auditOp = ProductAuditOperatorService::snapshot($adminId);
        // M1 双轨：待审区非空 = 「在售商品资料变更的复审」，通过/驳回都不动上下架
        $isReaudit = !empty(\app\common\services\meishida\ProductMaterialPendingService::load($pid));
        // 审核状态口径（真源 backend/backup/d-product-p0.sql）：0草稿 1待审 2驳回 3已上架。
        // 首次上架：通过=3 + is_show=1；驳回=2 + 原因 + 下架。
        // 复审（M1 双轨）：通过=3 + 待审新值生效 + 上下架保持原样；驳回=2 + 丢弃新值 + 商品仍在售。
          if ($decision === 'approve') {
              $confirmBelowCost = (int)$this->request->param('confirm_below_cost', 0) === 1;
              \app\common\services\meishida\ProductAuditGuardService::assertApprovable(
                  $pid, $p, $ext, $confirmBelowCost, (int)($i['ctx']['admin_id'] ?? 0)
              );
            Db::transaction(function () use ($pid, $isReaudit, $now, $auditOp) {
                if ($isReaudit) {
                    \app\common\services\meishida\ProductMaterialPendingService::apply($pid);
                } else {
                    Db::name('store_product')->where('product_id', $pid)->update([
                        'is_show' => 1, 'status' => 1, 'mer_status' => 1, 'is_used' => 1,
                    ]);
                }
                Db::name('meishida_product_ext')->where('product_id', $pid)->update(array_merge(
                    ['audit_status' => 3, 'audit_time' => $now, 'reject_reason' => ''],
                    $auditOp['columns']
                ));
            });
            // 小程序列表/搜索依赖 store_spu.status，必须同步上架
            try {
                app()->make(\app\common\repositories\store\product\SpuRepository::class)->changeStatus($pid, 0);
            } catch (\Throwable $e) {
                \think\facade\Log::error('reviewDecide spu sync failed pid=' . $pid . ' ' . $e->getMessage());
            }
            try {
                \think\facade\Cache::tag('get_product')->clear();
                cache('_get_content_' . $pid, null);
            } catch (\Throwable $e) {
            }
        } else {
            if ($reason === '') { throw new ValidateException('驳回必须填写原因'); }
            \app\common\services\meishida\ProductAuditGuardService::assertRejectable($ext);
            Db::transaction(function () use ($pid, $isReaudit, $now, $reason, $auditOp) {
                if ($isReaudit) {
                    \app\common\services\meishida\ProductMaterialPendingService::discard($pid);
                } else {
                    Db::name('store_product')->where('product_id', $pid)->update(['is_show' => 0]);
                }
                Db::name('meishida_product_ext')->where('product_id', $pid)->update(array_merge(
                    ['audit_status' => 2, 'audit_time' => $now, 'reject_reason' => $reason],
                    $auditOp['columns']
                ));
            });
            try {
                app()->make(\app\common\repositories\store\product\SpuRepository::class)->changeStatus($pid, 0);
            } catch (\Throwable $e) {
                \think\facade\Log::error('reviewDecide reject spu sync failed pid=' . $pid . ' ' . $e->getMessage());
            }
        }
        Db::name('meishida_sima_log')->insert([
            'uid' => (int)($i['ctx']['uid'] ?? 0), 'role' => 'platform', 'action' => 'product_review_' . $decision,
              'product_id' => $pid, 'payload' => json_encode(['reason' => $reason, 'confirm_below_cost' => $decision === 'approve' ? ((int)$this->request->param('confirm_below_cost', 0) === 1) : false], JSON_UNESCAPED_UNICODE), 'create_time' => $now,
        ]);
        // 通知：2026-12-21 新事件 product.audit.*（正文含审核人姓名/角色）→ 旧事件 product.approved/
        //   product.rejected → 站内信兜底。收件人统一为商户主账号（role=1）。
        $v2Handled = ProductAuditOperatorService::notifyResult($p, $decision, $reason, $now, $adminId, $isReaudit);
        // P0-3 审核结果通知：给商户管理员写站内信（驳回带原因，整改闭环）——旧逻辑，v2 接管时跳过
        if (!$v2Handled) {
            try {
                $uids = Db::name('meishida_merchant_staff')
                    ->where('mer_id', (int)$p['mer_id'])->where('is_del', 0)->where('role', 1)->column('uid');
                if ($uids) {
                    $notice = app()->make(MerchantNoticeRepository::class);
                    $name = (string)$p['store_name'];
                    // 兜底站内信与事件模板正文同口径：末尾补「审核人：姓名（角色）· 时间」
                    $opSuffix = ProductAuditOperatorService::operatorSuffix($adminId, $now);
                    if ($decision === 'approve') {
                        $title = '商品审核通过';
                        $content = '《' . $name . '》已通过平台审核并上架，可正常展示与交易。' . $opSuffix;
                    } else {
                        $title = '商品审核被驳回';
                        $content = '《' . $name . '》未通过审核：' . $reason . '。请在小程序「我的-商品管理」修改后重新提交审核。' . $opSuffix;
                    }
                    $link = '/pages/meishida-merchant/merchant-product-edit?id=' . $pid;
                    foreach ($uids as $uid) {
                        $notice->push((int)$uid, (int)$p['mer_id'], 'product', $title, $content, $link);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('reviewDecide notice failed pid=' . $pid . ' ' . $e->getMessage());
            }
        }
        if ($decision === 'approve') {
            return app('json')->success($isReaudit ? '资料变更已通过，新信息已生效（商品保持原上下架状态）' : '已通过并上架');
        }
        return app('json')->success($isReaudit ? '已驳回，商品仍在售并保持原资料' : '已驳回');
    }


    /** 1.0.271 商品审核开关（平台超管）：1=商户提交需审核（默认） 0=免审核自动上架；读写在 eb_system_config_value */
    public function auditSwitch()
    {
        $i = $this->identity();
        if (!$i['platform']) { throw new ValidateException('仅平台管理员可设置'); }
        $enabled = (int)$this->request->param('enabled', 0) === 1;
        \app\common\services\meishida\ProductAuditConfig::set($enabled);
        try {
            Db::name('meishida_sima_log')->insert([
                'uid' => (int)($i['ctx']['uid'] ?? 0),
                'role' => 'platform',
                'action' => 'product_audit_switch',
                'product_id' => 0,
                'payload' => json_encode(['enabled' => $enabled], JSON_UNESCAPED_UNICODE),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
        }
        return app('json')->success(
            ['enabled' => $enabled, 'audit_required' => $enabled],
            $enabled ? '已开启：商户提交商品需平台审核' : '已关闭：商户提交商品免审核自动上架'
        );
    }

    // ------------------------------------------------------------ 写权限（前端按身份开/关）
    public function writePermission()
    {
        $i = $this->identity();
        $f = $this->writeFlag();
        $merId = $this->scope($i['ctx']);
        $can = $f['global'] || (!empty($f['admin']) && $i['platform']) || ($merId > 0 && in_array($merId, $f['merchants'], true));
        return app('json')->success([
            'can_write' => (bool)$can,
            'mode' => $f['global'] ? 'all' : (!empty($f['admin']) ? 'admin' : ((!empty($f['merchants'])) ? 'merchant' : 'off')),
            'merchant_id' => $merId,
        ]);
    }

    // ------------------------------------------------------------ AI 文案建议
    public function aiSuggest()
    {
        $i = $this->identity();
        $ai = app()->make(\app\common\services\meishida\MeishidaAiService::class);
        $name = trim((string)$this->request->param('store_name', ''));
        $cate = trim((string)$this->request->param('cate_name', ''));
        $spec = trim((string)$this->request->param('net_content', ''));
        $price = (float)$this->request->param('price', 0);
        if ($name === '') { throw new ValidateException('请先填写商品名称'); }
        $system = '你是每食达（B2B 冻品供应链）的商品文案助手，服务餐饮客户。语言简洁、可信、不夸大，不使用极限词。只输出 JSON。';
        $prompt = '商品信息：名称《' . $name . '》，类目《' . $cate . '》，规格《' . $spec . '》，售价' . $price . '元。\n'
            . '请生成 JSON，字段：title（≤20字标题）、sell_point（≤40字卖点）、keywords（3-5个关键词数组）、detail（≤80字详情描述）。只输出 JSON，不要解释。';
        $r = $ai->chat($prompt, $system, 0.5, 600);
        if (!$r['ok']) { return app('json')->fail($r['msg']); }
        $txt = $r['data']['choices'][0]['message']['content'] ?? '';
        $txt = preg_replace('/^```(json)?|```$/m', '', trim($txt));
        $out = json_decode($txt, true);
        if (!is_array($out)) { $out = ['title' => '', 'sell_point' => $txt, 'keywords' => [], 'detail' => '']; }
        return app('json')->success(['suggest' => $out, 'raw' => $txt]);
    }

    // ------------------------------------------------------------ AI 识别包装图
    public function aiVision()
    {
        $i = $this->identity();
        $ai = app()->make(\app\common\services\meishida\MeishidaAiService::class);
        $url = trim((string)$this->request->param('image_url', ''));
        if ($url === '') { throw new ValidateException('缺少 image_url'); }
        $prompt = '这是一张冷冻食品包装照片。请提取信息并只输出 JSON：'
            . '{name:商品名, net:净含量/规格, shelf:保质期, storage:贮存条件, origin:产地, producer:生产商, license:生产许可证号, standard:执行标准, barcode:条形码(13位，没有则空)}。'
            . '看不清的字段留空字符串，禁止猜测。';
        $r = $ai->vision($url, $prompt);
        if (!$r['ok']) { return app('json')->fail($r['msg']); }
        $txt = $r['data']['choices'][0]['message']['content'] ?? '';
        $txt = preg_replace('/^```(json)?|```$/m', '', trim($txt));
        $out = json_decode($txt, true);
        if (!is_array($out)) { return app('json')->success(['fields' => [], 'raw' => $txt]); }
        return app('json')->success(['fields' => $out, 'raw' => $txt]);
    }

    // ------------------------------------------------------------ AI 生成商品图
    /** 查询 AI 生图任务状态 */
    public function aiImageQuery()
    {
        $this->identity();
        $taskId = trim((string)$this->request->param('task_id', ''));
        if ($taskId === '') throw new ValidateException('缺少 task_id');
        $ai = app()->make(\app\common\services\meishida\MeishidaAiService::class);
        $r = $ai->imageTask($taskId);
        if (!$r['ok']) return app('json')->fail($r['msg']);
        $imageUrl = $r['image_url'];
        if ($r['status'] === 'SUCCEEDED' && $imageUrl !== '') {
            $imageUrl = $this->persistAiImage($imageUrl);
        }
        return app('json')->success([
            'task_id' => $taskId,
            'status' => $r['status'],
            'image_url' => $imageUrl,
        ]);
    }

    /** AI 生图临时 URL 转存到本站，避免 DashScope 签名 URL 过期 */
    private function persistAiImage(string $url): string
    {
        try {
            $bin = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 20]]));
            if ($bin === false || strlen($bin) < 1024) return $url;
            $rel = 'uploads/product_ai/' . date('Ym') . '/' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.png';
            $dir = root_path() . 'public/' . dirname($rel);
            if (!is_dir($dir)) @mkdir($dir, 0775, true);
            $abs = root_path() . 'public/' . $rel;
            if (@file_put_contents($abs, $bin) === false) return $url;
            return 'https://mer.simadongpin.com/' . $rel;
        } catch (\Throwable $e) {
            return $url;
        }
    }

    public function aiImage()
    {
        $i = $this->identity();
        $ai = app()->make(\app\common\services\meishida\MeishidaAiService::class);
        $prompt = trim((string)$this->request->param('prompt', ''));
        if ($prompt === '') { throw new ValidateException('缺少 prompt'); }
        $r = $ai->textToImage($prompt);
        if (!$r['ok']) { return app('json')->fail($r['msg']); }
        $task = $r['data']['output']['task_id'] ?? '';
        return app('json')->success(['task_id' => $task, 'note' => '生图为异步任务，轮询后返回图片 URL（P1 前端对接）']);
    }

}
