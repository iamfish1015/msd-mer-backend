<?php
// +----------------------------------------------------------------------
// | 每食达 P5-2：采购大厅供应/大宗批发（供应商主体 / 供应 / 年框）
// | 独立链路：不写 store_order，不进商户分润/配送/结算
// | 供应状态：0待审核 1在售 2已下架 3已驳回 4已过期
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\SupplyCardAdapter;
use think\exception\ValidateException;
use think\facade\Cache;
use think\db\Raw;
use think\facade\Db;

class MarketSupplyRepository
{
    const SUPPLIER = 'meishida_market_supplier';
    const SUPPLY = 'meishida_market_supply';
    const FRAMEWORK = 'meishida_market_framework';

    const UNITS = ['箱', '件', '斤', 'kg', '吨'];
    const SUPPLIER_TYPES = [1 => '个人', 2 => '企业', 3 => '合作社', 4 => '经纪人'];
    const STATUS_TEXT = [0 => '待审核', 1 => '在售', 2 => '已下架', 3 => '已驳回', 4 => '已过期'];

    /** 供应商资料提交/更新（P5-2 首次提交即正常，资质审核放 P5-4） */
    public function supplierApply(int $uid, array $data): array
    {
        $type = (int)($data['supplier_type'] ?? 1);
        if (!isset(self::SUPPLIER_TYPES[$type])) throw new ValidateException('供应商类型不合法');
        $company = trim((string)($data['company'] ?? ''));
        if (in_array($type, [2, 3], true) && $company === '') throw new ValidateException('企业/合作社请填写主体名称');
        $contact = trim((string)($data['contact_name'] ?? ''));
        if ($contact === '') throw new ValidateException('请填写联系人');
        $phone = trim((string)($data['phone'] ?? ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) throw new ValidateException('请填写正确手机号');
        $origin = trim((string)($data['origin'] ?? ''));
        $cert = $data['cert_json'] ?? [];
        if (!is_array($cert)) $cert = [];
        $now = time();
        $exists = Db::name(self::SUPPLIER)->where('uid', $uid)->where('is_del', 0)->find();
        $row = [
            'supplier_type' => $type, 'company' => $company, 'contact_name' => $contact,
            'phone' => $phone, 'origin' => $origin, 'mer_id' => (int)($data['mer_id'] ?? 0),
            'cert_json' => json_encode($cert, JSON_UNESCAPED_UNICODE),
            'status' => 1, 'update_time' => $now,
        ];
        if ($exists) {
            Db::name(self::SUPPLIER)->where('supplier_id', (int)$exists['supplier_id'])->update($row);
            $supplierId = (int)$exists['supplier_id'];
        } else {
            $row['uid'] = $uid;
            $row['score'] = 5.00;
            $row['audit_remark'] = '';
            $row['create_time'] = $now;
            $row['is_del'] = 0;
            $supplierId = (int)Db::name(self::SUPPLIER)->insertGetId($row);
        }
        return $this->supplierDetail($uid) ?: ['supplier_id' => $supplierId];
    }

    /** 我的供应商主体 */
    public function supplierMine(int $uid): ?array
    {
        return $this->supplierDetail($uid);
    }

    private function supplierDetail(int $uid): ?array
    {
        $row = Db::name(self::SUPPLIER)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$row) return null;
        $row['type_text'] = self::SUPPLIER_TYPES[(int)$row['supplier_type']] ?? '';
        $cert = json_decode((string)$row['cert_json'], true);
        $row['cert_json'] = is_array($cert) ? array_values(array_filter($cert)) : [];
        return $row;
    }

    /** 发布供应/大宗批发（需供应商主体） */
    public function create(int $uid, array $data): int
    {
        $supplier = Db::name(self::SUPPLIER)->where('uid', $uid)->where('status', 1)->where('is_del', 0)->find();
        if (!$supplier) throw new ValidateException('请先完善供应商资料');
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 80) throw new ValidateException('供应标题必填且不超过 80 字');
        [$categoryId, $varietyId, $breedId, $path] = app()->make(MarketCategoryRepository::class)
            ->resolve((int)($data['breed_id'] ?? 0));
        if ($breedId <= 0) throw new ValidateException('请选择三级品种');
        // P0 supply-publish（2026-12-19）：分类 v3 编码优先于旧 breed 链路；非法编码抛 400 明确文案（不静默丢弃）
        [$cateL1Code, $cateL2Code, $codeCategoryId, $codeVarietyId] = $this->resolveCateV3($data);
        if ($codeCategoryId > 0) $categoryId = $codeCategoryId;
        if ($codeVarietyId > 0) $varietyId = $codeVarietyId;
        $qty = (float)($data['supply_qty'] ?? 0);
        if ($qty <= 0) throw new ValidateException('可供量必须大于 0');
        $unit = (string)($data['unit'] ?? '');
        if (!in_array($unit, self::UNITS, true)) throw new ValidateException('单位不支持');
        $moq = (float)($data['moq'] ?? 0);
        if ($moq < 0 || $moq > $qty) throw new ValidateException('起订量不合法');
        $basePrice = (float)($data['base_price'] ?? 0);
        if ($basePrice <= 0) throw new ValidateException('基础价必须大于 0');
        $tiers = $this->validateTiers($data['price_tiers'] ?? $data['price_tiers_json'] ?? []);
        $validUntil = (string)($data['valid_until'] ?? '');
        if ($validUntil !== '' && $validUntil < date('Y-m-d')) throw new ValidateException('有效期不能早于今天');
        $contact = trim((string)($data['contact_name'] ?? '')) ?: (string)$supplier['contact_name'];
        $phone = trim((string)($data['phone'] ?? '')) ?: (string)$supplier['phone'];
        $now = time();
        // 图片/证书：格式化 + 校验（图片 ≤9 张、证书 ≤3 张；地址须 http(s):// 或 / 开头）
        $images = $this->normalizeMediaList($data['images'] ?? [], 9, '商品图片');
        $certJson = $this->normalizeMediaList($data['cert_json'] ?? [], 3, '资质证书');
        $row = [
            'supplier_id' => (int)$supplier['supplier_id'], 'uid' => $uid,
            'mer_id' => (int)$supplier['mer_id'], 'title' => $title,
            'category_id' => $categoryId, 'variety_id' => $varietyId, 'breed_id' => $breedId,
            'market_path' => $path, 'spec' => trim((string)($data['spec'] ?? '')),
            'supply_qty' => $qty, 'unit' => $unit, 'moq' => $moq, 'base_price' => $basePrice,
            'price_tiers_json' => $tiers ? json_encode($tiers, JSON_UNESCAPED_UNICODE) : '',
            'origin' => trim((string)($data['origin'] ?? '')), 'ship_from' => trim((string)($data['ship_from'] ?? '')),
            'cold_chain' => trim((string)($data['cold_chain'] ?? '')),
            'cert_json' => json_encode($certJson, JSON_UNESCAPED_UNICODE),
            'invoice_type' => (int)($data['invoice_type'] ?? 0),
            'delivery_days' => max(0, (int)($data['delivery_days'] ?? 0)),
            'sample_flag' => (int)!empty($data['sample_flag']),
            'valid_until' => $validUntil !== '' ? $validUntil : null,
            'contact_name' => $contact, 'phone' => $phone,
            'images' => json_encode($images, JSON_UNESCAPED_UNICODE),
            'remark' => trim((string)($data['remark'] ?? '')),
            'is_framework' => (int)!empty($data['is_framework']),
            'status' => 0, 'audit_remark' => '', 'view_count' => 0, 'quote_count' => 0,
            'create_time' => $now, 'update_time' => $now, 'is_del' => 0,
        ];
        // 分类 v3 编码落库：仅当 DDL 已加列时写入（补丁可先于 DDL 上线，未加列时自动跳过，不影响发布）
        if ($cateL2Code !== '' && $this->supplyHasCateColumns()) {
            $row['cate_id'] = (int)($data['cate_id'] ?? 0);
            $row['cate_code'] = $cateL2Code;
            $row['cate_l1_code'] = $cateL1Code;
        }
        return (int)Db::name(self::SUPPLY)->insertGetId($row);
    }

    /**
     * P0 supply-publish：解析分类 v3 编码（供 create 使用）。
     * 入参兼容：cate_code / cate_l2_code（4 位二级码）、cate_l1_code / cate_l1（2 位一级码）、cate_id（旧二级 id）。
     * 返回：[一级码, 二级码, category_id(0=不覆盖), variety_id(0=不覆盖)]。
     * 无编码时退回旧行为（cate_id > 0 按旧二级 id 归一化；否则完全沿用 breed_id 链路）。
     */
    private function resolveCateV3(array $data): array
    {
        $l2 = trim((string)($data['cate_code'] ?? ''));
        if ($l2 === '') $l2 = trim((string)($data['cate_l2_code'] ?? ''));
        $l1 = trim((string)($data['cate_l1_code'] ?? ''));
        if ($l1 === '') $l1 = trim((string)($data['cate_l1'] ?? ''));
        if ($l2 === '') {
            $oldId = (int)($data['cate_id'] ?? 0);
            if ($oldId > 0) {
                [$cateId, $varietyId] = app()->make(MarketCategoryRepository::class)->resolve(0, $oldId);
                return ['', '', (int)$cateId, (int)$varietyId];
            }
            return ['', '', 0, 0];
        }
        if (!preg_match('/^\d{4}$/', $l2)) throw new ValidateException('分类编码格式不正确（二级编码应为 4 位数字）：' . $l2);
        if ($l1 !== '' && !preg_match('/^\d{2}$/', $l1)) throw new ValidateException('一级分类编码格式不正确：' . $l1);
        $variety = Db::name(MarketCategoryRepository::TABLE)
            ->where('alias', $l2)->where('level', 2)->where('status', 1)->find();
        if (!$variety) throw new ValidateException('分类编码不存在或已停用：' . $l2);
        $category = Db::name(MarketCategoryRepository::TABLE)
            ->where('category_id', (int)$variety['pid'])->where('level', 1)->find();
        if (!$category) throw new ValidateException('分类编码所属一级类目不存在：' . $l2);
        $l1Real = trim((string)($category['alias'] ?? ''));
        if ($l1 !== '' && $l1Real !== '' && $l1 !== $l1Real) {
            throw new ValidateException('一级/二级分类编码不一致：' . $l1 . ' / ' . $l2);
        }
        return [$l1Real !== '' ? $l1Real : $l1, $l2, (int)$category['category_id'], (int)$variety['category_id']];
    }

    /** 供应表是否已加分类 v3 编码列（DDL 未执行 → false，避免 SQL 报「未知列」） */
    private function supplyHasCateColumns(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $fields = Db::name(self::SUPPLY)->getTableFields();
                $has = is_array($fields) && in_array('cate_code', $fields, true) && in_array('cate_l1_code', $fields, true);
            } catch (\Throwable $e) {
                $has = false;
            }
        }
        return $has;
    }

    /**
     * 图片/证书列表归一化：接受数组或 JSON 字符串；去空、去重保序、限张数；
     * 地址须以 http(s):// 或 / 开头（上传接口返回 /uploads/... 相对路径，前端原样提交）。
     */
    private function normalizeMediaList($raw, int $max, string $label): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $item) {
            if (is_array($item)) $url = (string)($item['url'] ?? $item['path'] ?? '');
            else $url = (string)$item;
            $url = trim($url);
            if ($url === '' || in_array($url, $out, true)) continue;
            if (!preg_match('#^(https?://|/)#i', $url)) {
                throw new ValidateException($label . '地址不合法：' . mb_substr($url, 0, 60));
            }
            $out[] = $url;
            if (count($out) > $max) throw new ValidateException($label . '最多 ' . $max . ' 张');
        }
        return $out;
    }

    /** 阶梯价校验：min_qty 升序、不重叠、单价>0；返回规范化数组 */
    public function validateTiers($raw): array
    {
        if (is_string($raw)) $raw = json_decode($raw, true) ?: [];
        if (!is_array($raw)) $raw = [];
        $tiers = [];
        foreach ($raw as $item) {
            if (!is_array($item)) continue;
            $min = (float)($item['min_qty'] ?? 0);
            $max = (float)($item['max_qty'] ?? 0);
            $price = (float)($item['unit_price'] ?? 0);
            if ($min <= 0 || $price <= 0) throw new ValidateException('阶梯价数量/单价必须大于 0');
            if ($max > 0 && $max < $min) throw new ValidateException('阶梯价区间不合法');
            $tiers[] = ['min_qty' => $min, 'max_qty' => $max, 'unit_price' => $price];
        }
        usort($tiers, function ($a, $b) { return $a['min_qty'] <=> $b['min_qty']; });
        if (count($tiers) > 5) throw new ValidateException('阶梯价最多 5 档');
        for ($i = 1; $i < count($tiers); $i++) {
            $prev = $tiers[$i - 1];
            if ($prev['max_qty'] <= 0 || $tiers[$i]['min_qty'] <= $prev['max_qty']) {
                throw new ValidateException('阶梯价区间重叠');
            }
        }
        return $tiers;
    }

    /** 按数量取阶梯价；超出最高档按最后一档 */
    public static function tierPrice(array $tiers, float $qty): ?float
    {
        if (!$tiers) return null;
        foreach ($tiers as $tier) {
            $min = (float)$tier['min_qty'];
            $max = (float)$tier['max_qty'];
            if ($qty >= $min && ($max <= 0 || $qty <= $max)) return (float)$tier['unit_price'];
        }
        $last = end($tiers);
        if ($last && $qty > (float)$last['min_qty']) return (float)$last['unit_price'];
        return null;
    }

    /** 默认筛选项（后台未配置时兜底；配置真源 eb_meishida_commission_config，group_key=supply_filter） */
    const FILTER_DEFAULTS = [
        'supply_filter.switch' => 1,
        'supply_filter.mode' => 'auto',
        'supply_filter.coverage_threshold' => 70,
        'supply_filter.price_ranges' => [[0, 20], [20, 50], [50, 100], [100, 0]],
        'supply_filter.moq_ranges' => [10, 50, 100, 500],
        'supply_filter.distance_ranges' => [5, 10, 20, 50],
        'supply_filter.update_days' => [1, 3, 7, 30],
        'supply_filter.cert_levels' => [1, 2, 3, 4],
        'supply_filter.ship_cities' => [],
    ];

    /** 可排序口径：综合=更新时间倒序（最新货源优先） */
    const HALL_SORTS = [
        ['v' => '', 't' => '综合'],
        ['v' => 'update', 't' => '最新'],
        ['v' => 'price_asc', 't' => '价格↑'],
        ['v' => 'price_desc', 't' => '价格↓'],
        ['v' => 'distance', 't' => '距离最近'],
    ];

    /**
     * 供应大厅（在售 + 未过期；列表不含电话/精确坐标）
     * P1-8：六维筛选（A 方案）+ options 一次下发；经纬度覆盖率 <70% 自动降级 B。
     *
     * 入参（$where，全部可选，缺省=旧行为）：
     *   keyword/category_id/variety_id/breed_id/cold_chain/framework  —— 旧参数保留
     *   price_on/price_off            价格区间（base_price）
     *   moq_max                       起批量上限（起订量 ≤ N，按各自单位比较，页面已提示）
     *   distance + latitude/longitude 发货距离（km，供应商关联商户坐标）
     *   update_days                   更新时间（近 N 天）
     *   cert_min                      商家认证最低等级（1主体/2食品/3冷链/4实地）
     *   invoice_type / ship_city      B 方案维度（可开票 / 发货地城市）
     *   sort                          ''|update|price_asc|price_desc|distance|sales(兼容)
     *
     * 返回：count / list（统一卡片，见 SupplyCardAdapter）/ options（筛选项一次下发）
     */
    public function hall(array $where, int $page, int $limit): array
    {
        $page = max(1, $page);
        $limit = min(50, max(1, $limit));

        $loc = $this->hallLocation($where);
        $options = $this->hallOptions($loc);
        $options['_sort'] = (string)($where['sort'] ?? '');

        $q = $this->hallQuery($where, $options, $loc);
        $count = (int)(clone $q)->count();

        $field = 's.supply_id,s.supplier_id,s.uid,s.mer_id,s.title,s.category_id,s.variety_id,s.breed_id,'
            . 's.market_path,s.spec,s.supply_qty,s.unit,s.moq,s.base_price,s.price_tiers_json,s.origin,'
            . 's.ship_from,s.cold_chain,s.cert_json,s.invoice_type,s.delivery_days,s.sample_flag,s.valid_until,'
            . 's.is_framework,s.view_count,s.quote_count,s.status,s.create_time,s.update_time,'
            . 'p.company,p.supplier_type,m.lat,m.long,s.images';
        if ($loc['lat'] !== null) {
            $field .= ',' . $this->distanceExpr($loc) . ' AS distance_km';
        }
        $rows = $q->order($this->hallOrder($options, $loc))
            ->page($page, $limit)->field($field)->select()->toArray();

        // 认证等级：一次批量取（A2 商家认证真源 eb_meishida_merchant_cert）
        $merIds = array_values(array_unique(array_filter(array_map(function ($r) {
            return (int)$r['mer_id'];
        }, $rows))));
        $certMap = $this->certLevelMap($merIds);

        $list = [];
        foreach ($rows as $row) {
            $merId = (int)$row['mer_id'];
            $supplierCert = trim((string)($row['cert_json'] ?? ''));
            $row['cert_level'] = $certMap[$merId] ?? 0;
            // 供应主体自填资质（cert_json 非空）视为「主体认证」档，避免个人供应商永远筛不到
            if ($row['cert_level'] === 0 && $supplierCert !== '' && $supplierCert !== '[]') {
                $row['cert_level'] = 1;
            }
            // 脱敏：电话/联系人/审核意见/精确坐标不下发
            unset($row['cert_json'], $row['distance_km']);
            $list[] = SupplyCardAdapter::fromSupply($row, [
                'lat' => $loc['lat'],
                'lng' => $loc['lng'],
            ]);
        }

        return ['count' => $count, 'list' => $list, 'options' => $options];
    }

    /** 买家定位（distance 维度/排序用；纬度 ±90、经度 ±180 校验） */
    private function hallLocation(array $where): array
    {
        $lat = isset($where['latitude']) && $where['latitude'] !== '' ? (float)$where['latitude'] : null;
        $lng = isset($where['longitude']) && $where['longitude'] !== '' ? (float)$where['longitude'] : null;
        if ($lat === null || $lng === null) return ['lat' => null, 'lng' => null];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) return ['lat' => null, 'lng' => null];
        return ['lat' => $lat, 'lng' => $lng];
    }

    /** 六维筛选主查询（分页/计数共用） */
    private function hallQuery(array $where, array $options, array $loc): \think\db\Query
    {
        $q = Db::name(self::SUPPLY)->alias('s')
            ->leftJoin('meishida_market_supplier p', 'p.supplier_id = s.supplier_id')
            ->leftJoin('merchant m', 'm.mer_id = s.mer_id AND m.is_del = 0')
            ->where('s.status', 1)->where('s.is_del', 0)
            ->where(function ($w) {
                $w->whereNull('s.valid_until')->whereOr('s.valid_until', '>=', date('Y-m-d'));
            });
        if (!empty($where['breed_id'])) $q->where('s.breed_id', (int)$where['breed_id']);
        elseif (!empty($where['variety_id'])) $q->where('s.variety_id', (int)$where['variety_id']);
        elseif (!empty($where['category_id'])) $q->where('s.category_id', (int)$where['category_id']);
        if (!empty($where['keyword'])) {
            $kw = trim((string)$where['keyword']);
            $catIds = (new MarketCategoryRepository())->matchIdsByKeyword($kw);
            $q->where(function ($w) use ($kw, $catIds) {
                $w->whereLike('s.title', '%' . $kw . '%');
                if ($catIds) {
                    $w->whereOr(function ($sub) use ($catIds) {
                        $sub->whereIn('s.category_id', $catIds)
                            ->whereOr('s.variety_id', 'in', $catIds)
                            ->whereOr('s.breed_id', 'in', $catIds);
                    });
                }
            });
        }

        // ---- 温区（单选/多选；兼容历史脏值：冷冻/冷藏/常温 前缀匹配） ----
        $cold = $this->multiValues($where['cold_chain'] ?? '');
        if ($cold) {
            $q->where(function ($w) use ($cold) {
                foreach ($cold as $idx => $value) {
                    $value = SupplyCardAdapter::normalizeColdChain((string)$value);
                    if ($value === '') continue;
                    $like = '%' . $value . '%';
                    $idx === 0 ? $w->whereLike('s.cold_chain', $like) : $w->whereOr('s.cold_chain', 'like', $like);
                }
            });
        }
        if (!empty($where['framework'])) $q->where('s.is_framework', 1);

        // ---- 价格区间（基础价） ----
        $priceOn = $this->numOrNull($where['price_on'] ?? null);
        $priceOff = $this->numOrNull($where['price_off'] ?? null);
        if ($priceOn !== null && $priceOn >= 0) $q->where('s.base_price', '>=', $priceOn);
        if ($priceOff !== null && $priceOff > 0) $q->where('s.base_price', '<=', $priceOff);

        // ---- 起批量（起订量上限） ----
        $moqMax = $this->numOrNull($where['moq_max'] ?? null);
        if ($moqMax !== null && $moqMax > 0) $q->where('s.moq', '<=', $moqMax);

        // ---- 更新时间（近 N 天） ----
        $updateDays = (int)($where['update_days'] ?? 0);
        if ($updateDays > 0) {
            $q->where('s.update_time', '>=', time() - min($updateDays, 365) * 86400);
        }

        // ---- 商家认证（A2 认证真源 + 供应主体自填资质） ----
        $certMin = (int)($where['cert_min'] ?? 0);
        if ($certMin > 0 && $certMin <= 4) {
            $certTable = Db::name('meishida_merchant_cert')->getTable();
            $certMin = (int)$certMin;
            $q->whereRaw(
                '(EXISTS (SELECT 1 FROM `' . $certTable . '` c WHERE c.mer_id = s.mer_id AND c.status = 1 AND c.apply_level >= ' . $certMin . ')'
                . ($certMin === 1 ? " OR (s.cert_json IS NOT NULL AND s.cert_json <> '' AND s.cert_json <> '[]')" : '')
                . ')'
            );
        }

        // ---- B 方案维度：可开票 / 发货地城市 ----
        $invoice = isset($where['invoice_type']) && $where['invoice_type'] !== '' ? (int)$where['invoice_type'] : -1;
        if ($invoice >= 0) $q->where('s.invoice_type', $invoice);
        $city = trim((string)($where['ship_city'] ?? ''));
        if ($city !== '') $q->whereLike('s.ship_from', '%' . $city . '%');

        // ---- 发货距离（仅当定位 + 该维可用；bbox 近似过滤，展示距离用 haversine 精确算） ----
        $distanceFilter = $where['distance'] ?? null;
        if ($options['distance_enabled'] && $loc['lat'] !== null && $distanceFilter !== null && $distanceFilter !== '') {
            $km = (float)$distanceFilter;
            if ($km > 0 && $km <= 500) {
                $dLat = $km / 111.0;
                $cos = cos(deg2rad($loc['lat']));
                $dLng = $cos > 0.0001 ? $km / (111.0 * $cos) : 180.0;
                $q->whereRaw(
                    "m.lat IS NOT NULL AND m.lat <> '' AND m.long IS NOT NULL AND m.long <> ''"
                    . ' AND CAST(m.lat AS DECIMAL(10,6)) BETWEEN ' . sprintf('%.6F', $loc['lat'] - $dLat) . ' AND ' . sprintf('%.6F', $loc['lat'] + $dLat)
                    . ' AND CAST(m.long AS DECIMAL(10,6)) BETWEEN ' . sprintf('%.6F', $loc['lng'] - $dLng) . ' AND ' . sprintf('%.6F', $loc['lng'] + $dLng)
                    . ' AND ' . $this->distanceExpr($loc) . ' <= ' . sprintf('%.3F', $km)
                );
            }
        }
        return $q;
    }

    /** 排序：距离 > 价格 > 浏览 > 更新时间（返回 string|Raw，距离排序把未定位行置后） */
    private function hallOrder(array $options, array $loc)
    {
        $sort = (string)($options['_sort'] ?? '');
        if ($sort === 'distance' && $loc['lat'] !== null) {
            return new Raw('distance_km IS NULL ASC, distance_km ASC, s.supply_id DESC');
        }
        if ($sort === 'price_asc') return 's.base_price asc,s.supply_id desc';
        if ($sort === 'price_desc') return 's.base_price desc,s.supply_id desc';
        if ($sort === 'sales') return 's.view_count desc,s.supply_id desc';
        if ($sort === 'update') return 's.update_time desc,s.supply_id desc';
        return 's.update_time desc,s.supply_id desc';
    }

    /** 距离 SQL 表达式（km，haversine；与 SupplyCardAdapter::distanceKm 同口径，用于筛选/排序） */
    private function distanceExpr(array $loc): string
    {
        $latPad = sprintf('%.6F', (float)$loc['lat']);
        $lngPad = sprintf('%.6F', (float)$loc['lng']);
        return '(6371 * ACOS(LEAST(1, COS(RADIANS(' . $latPad . ')) * COS(RADIANS(CAST(m.lat AS DECIMAL(10,6))))'
            . ' * COS(RADIANS(CAST(m.long AS DECIMAL(10,6))) - RADIANS(' . $lngPad . '))'
            . ' + SIN(RADIANS(' . $latPad . ')) * SIN(RADIANS(CAST(m.lat AS DECIMAL(10,6)))))))';
    }

    /** 一次下发的筛选项（含模式判定/覆盖率/维度/排序/类目树） */
    private function hallOptions(array $loc): array
    {
        $cfg = app()->make(MeishidaCommissionConfigRepository::class);
        $enabled = $this->configBool($cfg, 'supply_filter.switch', 1) === 1;
        $threshold = max(0, min(100, $this->configInt($cfg, 'supply_filter.coverage_threshold', 70)));
        $modeCfg = strtoupper($this->configString($cfg, 'supply_filter.mode', 'auto'));
        $coverage = $this->supplyCoverage();
        $ratio = $coverage['ratio'];

        $mode = 'A';
        $modeSource = 'auto';
        $degradeReason = '';
        if (in_array($modeCfg, ['A', 'B'], true)) {
            $mode = $modeCfg;
            $modeSource = 'config';
        }
        if ($modeSource === 'auto') {
            if ($coverage['base_count'] <= 0) {
                $mode = 'B';
                $degradeReason = 'no_supply_data';
            } elseif ($ratio < $threshold) {
                $mode = 'B';
                $degradeReason = 'coverage_below_threshold';
            }
        }
        $distanceEnabled = $enabled && $mode === 'A' && $coverage['base_count'] > 0;

        $priceRanges = $this->configJson($cfg, 'supply_filter.price_ranges', self::FILTER_DEFAULTS['supply_filter.price_ranges']);
        $moqRanges = $this->configJson($cfg, 'supply_filter.moq_ranges', self::FILTER_DEFAULTS['supply_filter.moq_ranges']);
        $distanceRanges = $this->configJson($cfg, 'supply_filter.distance_ranges', self::FILTER_DEFAULTS['supply_filter.distance_ranges']);
        $updateDays = $this->configJson($cfg, 'supply_filter.update_days', self::FILTER_DEFAULTS['supply_filter.update_days']);

        $dims = [];
        $dims[] = ['key' => 'price', 'title' => '价格区间', 'type' => 'range', 'unit' => '元'];
        $dims[] = ['key' => 'moq', 'title' => '起批量', 'type' => 'chips', 'multi' => false,
            'tip' => '按各供应单位比较',
            'values' => $this->chipRange($moqRanges, '≤', '不限')];
        if ($mode === 'A') {
            $dims[] = ['key' => 'distance', 'title' => '发货距离', 'type' => 'chips', 'multi' => false,
                'need_location' => true, 'enabled' => $distanceEnabled,
                'values' => $this->chipRange($distanceRanges, '≤', '不限', 'km')];
            $dims[] = ['key' => 'cold_chain', 'title' => '温区', 'type' => 'chips', 'multi' => true,
                'values' => $this->chipList(SupplyCardAdapter::COLD_CHAIN)];
            $dims[] = ['key' => 'update_days', 'title' => '更新时间', 'type' => 'chips', 'multi' => false,
                'values' => $this->updateDayChips($updateDays)];
            $dims[] = ['key' => 'cert', 'title' => '商家认证', 'type' => 'chips', 'multi' => false,
                'values' => $this->certChips($this->configJson($cfg, 'supply_filter.cert_levels', self::FILTER_DEFAULTS['supply_filter.cert_levels']))];
        } else {
            $dims[] = ['key' => 'cold_chain', 'title' => '温区', 'type' => 'chips', 'multi' => true,
                'values' => $this->chipList(SupplyCardAdapter::COLD_CHAIN)];
            $dims[] = ['key' => 'invoice_type', 'title' => '可开票', 'type' => 'chips', 'multi' => false,
                'values' => $this->invoiceChips()];
            $dims[] = ['key' => 'framework', 'title' => '年框', 'type' => 'chips', 'multi' => false,
                'values' => [['v' => '', 't' => '不限'], ['v' => '1', 't' => '支持年框']]];
            $dims[] = ['key' => 'update_days', 'title' => '更新时间', 'type' => 'chips', 'multi' => false,
                'values' => $this->updateDayChips($updateDays)];
            $dims[] = ['key' => 'ship_city', 'title' => '发货地城市', 'type' => 'chips', 'multi' => false,
                'values' => $this->shipCityChips($cfg)];
        }

        return [
            'enabled' => $enabled,
            'filter_mode' => $mode,
            'mode_source' => $modeSource,
            'degraded' => $mode === 'B',
            'degrade_reason' => $degradeReason,
            'distance_enabled' => $distanceEnabled,
            'coverage' => [
                'base_count' => $coverage['base_count'],
                'located_count' => $coverage['located_count'],
                'ratio' => $ratio,
                'threshold' => $threshold,
            ],
            'dims' => $dims,
            'sorts' => self::HALL_SORTS,
            'categories' => $this->hallCategories(),
            'cold_chain_values' => SupplyCardAdapter::COLD_CHAIN,
            'generated_at' => time(),
        ];
    }

    /** 供应可见集经纬度覆盖率（缓存 300s；本查询只依赖供应表/商户表，随数据变化 TTL 内可能滞后） */
    private function supplyCoverage(): array
    {
        $cacheKey = 'msd_supply_coverage_v1';
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['base_count'], $cached['located_count'], $cached['ratio'])) {
            return $cached;
        }
        $valid = function ($w) {
            $w->where('s.status', 1)->where('s.is_del', 0)
                ->where(function ($v) {
                    $v->whereNull('s.valid_until')->whereOr('s.valid_until', '>=', date('Y-m-d'));
                });
        };
        $base = (int)Db::name(self::SUPPLY)->alias('s')->where($valid)->count();
        $located = 0;
        if ($base > 0) {
            $located = (int)Db::name(self::SUPPLY)->alias('s')
                ->join('merchant m', 'm.mer_id = s.mer_id AND m.is_del = 0')
                ->where($valid)
                ->where('s.mer_id', '>', 0)
                ->whereRaw("m.lat IS NOT NULL AND m.lat <> '' AND m.long IS NOT NULL AND m.long <> ''")
                ->count();
        }
        $ratio = $base > 0 ? round($located * 100 / $base, 1) : 0.0;
        $data = ['base_count' => $base, 'located_count' => $located, 'ratio' => $ratio];
        Cache::set($cacheKey, $data, 300);
        return $data;
    }

    /** 类目树（一级 + 二级；供应大厅 tab / B 方案类目维使用，随 options 一次下发，免前端再请求） */
    private function hallCategories(): array
    {
        $cacheKey = 'msd_supply_hall_categories_v1';
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached) return $cached;
        $tree = (new MarketCategoryRepository())->tree();
        $out = [];
        foreach ($tree as $node) {
            $children = [];
            foreach (($node['children'] ?? []) as $child) {
                $children[] = ['id' => (int)($child['id'] ?? 0), 'name' => (string)($child['name'] ?? '')];
            }
            $out[] = [
                'id' => (int)($node['id'] ?? 0),
                'name' => (string)($node['name'] ?? ''),
                'children' => $children,
            ];
        }
        if ($out) Cache::set($cacheKey, $out, 300);
        return $out;
    }

    /** 批量取商户认证等级（已通过的最高 apply_level） */
    private function certLevelMap(array $merIds): array
    {
        if (!$merIds) return [];
        $rows = Db::name('meishida_merchant_cert')->whereIn('mer_id', $merIds)
            ->where('status', 1)
            ->field('mer_id, MAX(apply_level) AS cert_level')
            ->group('mer_id')->select()->toArray();
        $map = [];
        foreach ($rows as $row) $map[(int)$row['mer_id']] = (int)$row['cert_level'];
        return $map;
    }

    private function shipCityChips($cfg): array
    {
        $cached = Cache::get('msd_supply_ship_cities_v1');
        $cities = is_array($cached) ? $cached : null;
        if ($cities === null) {
            $configured = $this->configJson($cfg, 'supply_filter.ship_cities', []);
            if (is_array($configured) && $configured) {
                $cities = array_values(array_filter(array_map('strval', $configured), function ($v) {
                    return trim($v) !== '';
                }));
            } else {
                $rows = Db::name(self::SUPPLY)->where('status', 1)->where('is_del', 0)
                    ->where('ship_from', '<>', '')
                    ->field('ship_from, COUNT(*) AS c')->group('ship_from')
                    ->order('c desc, ship_from asc')->limit(24)->select()->toArray();
                $cities = array_map(function ($row) {
                    return (string)$row['ship_from'];
                }, $rows);
            }
            Cache::set('msd_supply_ship_cities_v1', $cities, 300);
        }
        $chips = [['v' => '', 't' => '全国']];
        foreach ($cities as $city) $chips[] = ['v' => $city, 't' => $city];
        return $chips;
    }

    private function chipRange(array $values, string $prefix, string $allLabel, string $suffix = ''): array
    {
        $chips = [['v' => '', 't' => $allLabel]];
        foreach ($values as $value) {
            $value = (float)$value;
            if ($value <= 0) continue;
            $chips[] = ['v' => (string)$value, 't' => $prefix . $this->fmtNum($value) . $suffix];
        }
        return $chips;
    }

    private function chipList(array $values): array
    {
        $chips = [['v' => '', 't' => '不限']];
        foreach ($values as $value) {
            $value = trim((string)$value);
            if ($value === '') continue;
            $chips[] = ['v' => $value, 't' => $value];
        }
        return $chips;
    }

    private function updateDayChips(array $days): array
    {
        $chips = [['v' => '', 't' => '不限']];
        foreach ($days as $day) {
            $day = (int)$day;
            if ($day <= 0) continue;
            $chips[] = ['v' => (string)$day, 't' => $day === 1 ? '今天' : '近' . $day . '天'];
        }
        return $chips;
    }

    private function certChips(array $levels): array
    {
        $chips = [['v' => '', 't' => '不限']];
        foreach ($levels as $level) {
            $level = (int)$level;
            $label = SupplyCardAdapter::CERT_LEVELS[$level] ?? '';
            if ($label === '') continue;
            $chips[] = ['v' => (string)$level, 't' => $label];
        }
        return $chips;
    }

    private function invoiceChips(): array
    {
        $chips = [['v' => '', 't' => '不限']];
        foreach (SupplyCardAdapter::INVOICE as $value => $label) {
            if ($value === 0) continue;
            $chips[] = ['v' => (string)$value, 't' => $label];
        }
        return $chips;
    }

    private function configString(MeishidaCommissionConfigRepository $cfg, string $key, string $default): string
    {
        $row = $cfg->get($key);
        if (!$row || trim((string)$row['value']) === '') return $default;
        return trim((string)$row['value']);
    }

    private function configInt(MeishidaCommissionConfigRepository $cfg, string $key, int $default): int
    {
        $row = $cfg->get($key);
        if (!$row || !is_numeric($row['value'])) return $default;
        return (int)$row['value'];
    }

    private function configBool(MeishidaCommissionConfigRepository $cfg, string $key, int $default): int
    {
        $row = $cfg->get($key);
        if (!$row) return $default;
        return (int)$row['value'];
    }

    private function configJson(MeishidaCommissionConfigRepository $cfg, string $key, $default): array
    {
        $row = $cfg->get($key);
        if (!$row) return is_array($default) ? $default : [];
        $decoded = json_decode((string)$row['value'], true);
        if (!is_array($decoded)) return is_array($default) ? $default : [];
        return $decoded;
    }

    private function multiValues($raw): array
    {
        if (is_array($raw)) $values = $raw;
        else $values = explode(',', (string)$raw);
        $out = [];
        foreach ($values as $value) {
            $value = trim((string)$value);
            if ($value !== '') $out[] = $value;
        }
        return array_values(array_unique($out));
    }

    private function numOrNull($value): ?float
    {
        if ($value === null || $value === '' || !is_numeric($value)) return null;
        return (float)$value;
    }

    private function fmtNum(float $value): string
    {
        if (floor($value) == $value) return (string)(int)$value;
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /** 供应详情（非在售仅本人/平台可见） */
    public function detail(int $supplyId, int $uid, bool $admin = false): array
    {
        $row = Db::name(self::SUPPLY)->alias('s')
            ->join('meishida_market_supplier p', 'p.supplier_id = s.supplier_id')
            ->where('s.supply_id', $supplyId)->where('s.is_del', 0)
            ->field('s.*,p.company,p.supplier_type,p.score')
            ->find();
        if (!$row) throw new ValidateException('供应信息不存在');
        if ((int)$row['status'] !== 1 && !$admin && (int)$row['uid'] !== $uid) throw new ValidateException('供应信息不可见');
        $row['price_tiers'] = $this->decodeTiers($row['price_tiers_json']);
        unset($row['price_tiers_json']);
        $row['status_text'] = self::STATUS_TEXT[(int)$row['status']] ?? '';
        $row['supplier_type_text'] = self::SUPPLIER_TYPES[(int)$row['supplier_type']] ?? '';
        $row['is_owner'] = !$admin && (int)$row['uid'] === $uid;
        $row['cert_json'] = json_decode((string)$row['cert_json'], true) ?: [];
        $row['images'] = json_decode((string)$row['images'], true) ?: [];
        // P0 合规：供应商真实手机号不下发原文，改脱敏 + 联系资格（msd_supply_contact_mask=0 回退旧行为）
        $this->applyContactMask($row, $uid, $admin);
        if (!$admin && (int)$row['uid'] !== $uid) {
            Db::name(self::SUPPLY)->where('supply_id', $supplyId)->inc('view_count')->update(['update_time' => time()]);
        }
        return $row;
    }

    /**
     * P0 合规：联系方式脱敏下发。
     * 本人/平台：完整号码（自己的数据）；其他买家：默认只给 phone_masked，
     * 已在本供应商（mer_id）留过“联系申请”记录的才给完整号码。
     */
    private function applyContactMask(array &$row, int $uid, bool $admin): void
    {
        $raw = trim((string)($row['phone'] ?? ''));
        $row['phone_masked'] = $this->maskPhone($raw);
        if ($admin || (int)$row['uid'] === $uid) {
            $row['can_contact'] = true;
            $row['contact_hint'] = '';
            return;
        }
        // 开关关闭：回退旧行为（登录买家直接看完整号码）
        $canContact = !$this->contactMaskEnabled()
            || ((int)$row['mer_id'] > 0 && $uid > 0
                && app()->make(MerchantContactRepository::class)->hasSupplyApply($uid, (int)$row['mer_id']));
        $row['can_contact'] = $canContact;
        if ($canContact) {
            $row['contact_hint'] = '';
            return;
        }
        unset($row['phone']);
        $row['contact_hint'] = '申请后可查看完整号码';
    }

    /**
     * 联系申请（买家）：写一条 eb_meishida_contact_log 后返回完整号码。
     * 可重复调用，每次调用都留痕（scene=supply 记录来源页面，action=apply）。
     */
    public function contactApply(int $supplyId, int $uid, string $ip, string $userAgent): array
    {
        $row = Db::name(self::SUPPLY)->alias('s')
            ->join('meishida_market_supplier p', 'p.supplier_id = s.supplier_id')
            ->where('s.supply_id', $supplyId)->where('s.is_del', 0)
            ->field('s.supply_id,s.uid,s.mer_id,s.status,s.phone,p.contact_name,p.company')
            ->find();
        if (!$row) throw new ValidateException('供应信息不存在');
        $isOwner = (int)$row['uid'] === $uid;
        if ((int)$row['status'] !== 1 && !$isOwner) throw new ValidateException('供应信息不可见');
        $raw = trim((string)($row['phone'] ?? ''));
        if ($raw === '') throw new ValidateException('该供应商暂未留联系方式');
        if (!$isOwner) {
            $merId = (int)$row['mer_id'];
            if ($merId <= 0) throw new ValidateException('该供应商暂未开通在线联系');
            app()->make(MerchantContactRepository::class)
                ->log($merId, $uid, 'supply', 'apply', 0, $ip, $userAgent);
        }
        return [
            'supply_id' => $supplyId,
            'mer_id' => (int)$row['mer_id'],
            'contact_name' => (string)$row['contact_name'],
            'company' => (string)$row['company'],
            'phone' => $raw,
            'phone_masked' => $this->maskPhone($raw),
            'can_contact' => true,
            'contact_hint' => '',
        ];
    }

    /** 手机号脱敏：11 位手机 → 前3****后4；座机 → 区号****；其余 **** */
    public function maskPhone(string $phone): string
    {
        $phone = trim($phone);
        if ($phone === '') return '';
        if (preg_match('/^1[3-9]\d{9}$/', $phone)) {
            return substr($phone, 0, 3) . '****' . substr($phone, 7);
        }
        if (preg_match('/^(0\d{2,3})-?\d{7,8}$/', $phone, $m)) {
            return $m[1] . '****';
        }
        return '****';
    }

    /** 脱敏总开关（后台可配）：默认 1 开启，=0 回退旧行为 */
    private function contactMaskEnabled(): bool
    {
        $cfg = app()->make(MeishidaCommissionConfigRepository::class);
        return $this->configBool($cfg, 'msd_supply_contact_mask', 1) === 1;
    }

    /** 我的供应（全部状态） */
    public function mine(int $uid, int $page, int $limit): array
    {
        $q = Db::name(self::SUPPLY)->where('uid', $uid)->where('is_del', 0);
        $count = (int)(clone $q)->count();
        $list = $q->order('supply_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['price_tiers'] = $this->decodeTiers($row['price_tiers_json']);
            unset($row['price_tiers_json']);
            $row['status_text'] = self::STATUS_TEXT[(int)$row['status']] ?? '';
        }
        return compact('count', 'list');
    }

    /** 下架（仅本人；待审/在售可下架） */
    public function off(int $supplyId, int $uid): void
    {
        $row = Db::name(self::SUPPLY)->where('supply_id', $supplyId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('供应信息不存在');
        if ((int)$row['uid'] !== $uid) throw new ValidateException('无权操作');
        if (!in_array((int)$row['status'], [0, 1], true)) throw new ValidateException('当前状态不可下架');
        Db::name(self::SUPPLY)->where('supply_id', $supplyId)->update(['status' => 2, 'update_time' => time()]);
    }

    /** 平台列表 */
    public function adminList(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::SUPPLY)->alias('s')
            ->leftJoin('meishida_market_supplier p', 'p.supplier_id = s.supplier_id')
            ->where('s.is_del', 0);
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $q->where('s.status', (int)$where['status']);
        }
        if (!empty($where['keyword'])) $q->whereLike('s.title', '%' . trim($where['keyword']) . '%');
        if (!empty($where['category_id'])) $q->where('s.category_id', (int)$where['category_id']);
        // P1-8 治理页筛选：温区 / 可开票 / 是否支持年框（只读，不改审核主流程）
        $cold = $this->multiValues($where['cold_chain'] ?? '');
        if ($cold) $q->whereIn('s.cold_chain', $cold);
        if (isset($where['invoice_type']) && $where['invoice_type'] !== '' && $where['invoice_type'] !== null) {
            $q->where('s.invoice_type', (int)$where['invoice_type']);
        }
        if (!empty($where['framework'])) $q->where('s.is_framework', 1);
        $count = (int)(clone $q)->count();
        $list = $q->order('s.supply_id desc')->page($page, $limit)
            ->field('s.supply_id,s.title,s.uid,s.market_path,s.supply_qty,s.unit,s.moq,s.base_price,s.origin,s.ship_from,s.cold_chain,s.invoice_type,s.is_framework,s.status,s.audit_remark,s.create_time,s.update_time,p.company,p.contact_name,p.phone')
            ->select()->toArray();
        foreach ($list as &$row) {
            $row['status_text'] = self::STATUS_TEXT[(int)$row['status']] ?? '';
            $row['cold_chain'] = (string)($row['cold_chain'] ?? '');
            $row['invoice_text'] = SupplyCardAdapter::INVOICE[(int)($row['invoice_type'] ?? 0)] ?? '不限';
            $row['update_text'] = (int)($row['update_time'] ?? 0) > 0 ? date('Y-m-d H:i', (int)$row['update_time']) : '-';
        }
        return compact('count', 'list');
    }

    /** 平台详情 */
    public function adminDetail(int $supplyId): array
    {
        return $this->detail($supplyId, 0, true);
    }

    /** 平台审核：0待审 → 1在售 / 3驳回 */
    public function audit(int $supplyId, int $status, string $remark): array
    {
        if (!in_array($status, [1, 3], true)) throw new ValidateException('审核状态不合法');
        $row = Db::name(self::SUPPLY)->where('supply_id', $supplyId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('供应信息不存在');
        if ((int)$row['status'] !== 0) throw new ValidateException('仅待审核信息可审核');
        if ($status === 3 && trim($remark) === '') throw new ValidateException('驳回请填写原因');
        Db::name(self::SUPPLY)->where('supply_id', $supplyId)->update([
            'status' => $status, 'audit_remark' => trim($remark), 'update_time' => time(),
        ]);
        return $this->adminDetail($supplyId);
    }

    /** 年框申请（买家，对在售供应） */
    public function frameworkCreate(int $uid, array $data): int
    {
        $supplyId = (int)($data['supply_id'] ?? 0);
        $supply = Db::name(self::SUPPLY)->where('supply_id', $supplyId)->where('status', 1)->where('is_del', 0)->find();
        if (!$supply) throw new ValidateException('供应信息不存在或未在售');
        if ((int)$supply['uid'] === $uid) throw new ValidateException('不能对自己的供应申请年框');
        if (!(int)$supply['is_framework']) throw new ValidateException('该供应不支持年框');
        $period = (int)($data['period_type'] ?? 1);
        if (!in_array($period, [1, 2], true)) throw new ValidateException('采购周期不合法');
        $monthlyQty = (float)($data['monthly_qty'] ?? 0);
        if ($monthlyQty <= 0) throw new ValidateException('月均采购量必须大于 0');
        $priceMode = (int)($data['price_mode'] ?? 1);
        if (!in_array($priceMode, [1, 2], true)) throw new ValidateException('价格机制不合法');
        $start = (string)($data['start_date'] ?? date('Y-m-d'));
        $end = (string)($data['end_date'] ?? date('Y-m-d', strtotime('+1 year')));
        if ($end <= $start) throw new ValidateException('结束日期必须晚于开始日期');
        $exists = Db::name(self::FRAMEWORK)->where('supply_id', $supplyId)->where('buyer_uid', $uid)
            ->whereIn('status', [0, 1])->where('is_del', 0)->find();
        if ($exists) throw new ValidateException('您已提交过年框申请');
        $now = time();
        return (int)Db::name(self::FRAMEWORK)->insertGetId([
            'supply_id' => $supplyId, 'buyer_uid' => $uid, 'supplier_uid' => (int)$supply['uid'],
            'period_type' => $period, 'monthly_qty' => $monthlyQty, 'price_mode' => $priceMode,
            'start_date' => $start, 'end_date' => $end, 'status' => 0,
            'remark' => trim((string)($data['remark'] ?? '')),
            'create_time' => $now, 'update_time' => $now, 'is_del' => 0,
        ]);
    }

    /** 我的年框（买家或供应商） */
    public function frameworkMine(int $uid, int $page, int $limit): array
    {
        $q = Db::name(self::FRAMEWORK)->alias('f')
            ->leftJoin('meishida_market_supply s', 's.supply_id = f.supply_id')
            ->where('f.is_del', 0)
            ->where(function ($w) use ($uid) {
                $w->where('f.buyer_uid', $uid)->whereOr('f.supplier_uid', $uid);
            });
        $count = (int)(clone $q)->count();
        $list = $q->order('f.framework_id desc')->page($page, $limit)
            ->field('f.*,s.title,s.market_path,s.unit,s.base_price')
            ->select()->toArray();
        foreach ($list as &$row) {
            $row['role'] = (int)$row['buyer_uid'] === $uid ? 'buyer' : 'supplier';
            $row['period_text'] = (int)$row['period_type'] === 2 ? '季度' : '月度';
            $row['price_mode_text'] = (int)$row['price_mode'] === 2 ? '随行就市' : '固定价';
            $row['status_text'] = ['0' => '待确认', '1' => '生效', '2' => '已结束'][(string)$row['status']] ?? '';
        }
        return compact('count', 'list');
    }

    private function decodeTiers(?string $json): array
    {
        $tiers = json_decode((string)$json, true);
        if (!is_array($tiers)) return [];
        return array_map(function ($t) {
            return [
                'min_qty' => (float)($t['min_qty'] ?? 0),
                'max_qty' => (float)($t['max_qty'] ?? 0),
                'unit_price' => (float)($t['unit_price'] ?? 0),
            ];
        }, $tiers);
    }
}
