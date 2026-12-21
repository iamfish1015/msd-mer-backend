<?php
// +----------------------------------------------------------------------
// | 每食达二开：行情采集仓库（D-486，D-485 三口径口径落地）
// | 口径：origin 产地 / wholesale 批发市场 / ecommerce 电商批发
// | 红线：三口径分列不混算；主流价不取平均、不造中间值；无授权不抓第三方
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\exception\ValidateException;

class MarketPriceRepository
{
    const PRICE_TYPES = ['origin', 'wholesale', 'ecommerce'];
    const SOURCE_TYPES = ['self', 'official', 'partner', 'platform'];
    const PERIOD_TYPES = ['day', 'week'];

    /**
     * 行情品类（一期 10 个）
     */
    public function cates()
    {
        return Db::name('meishida_market_cate')
            ->where('status', 1)
            ->order('sort asc, market_cate_id asc')
            ->select()
            ->toArray();
    }

    /**
     * 规格字典；cateId=0 返回全部
     */
    public function specs(int $cateId = 0)
    {
        $query = Db::name('meishida_market_spec')->where('status', 1);
        if ($cateId > 0) $query->where('market_cate_id', $cateId);
        return $query->order('market_cate_id asc, sort asc, spec_id asc')->select()->toArray();
    }

    /**
     * 新增/编辑规格
     */
    public function saveSpec(array $data)
    {
        $cateId = (int)($data['market_cate_id'] ?? 0);
        $name = trim((string)($data['spec_name'] ?? ''));
        $unit = trim((string)($data['unit'] ?? ''));
        $specId = (int)($data['spec_id'] ?? 0);
        if (!$this->cateExists($cateId)) throw new ValidateException('品类不存在');
        if ($name === '' || mb_strlen($name) > 64) throw new ValidateException('规格名必填且不超过 64 字');
        if ($unit === '' || mb_strlen($unit) > 16) throw new ValidateException('单位必填且不超过 16 字');

        $where = ['market_cate_id' => $cateId, 'spec_name' => $name];
        $exists = Db::name('meishida_market_spec')->where($where)->find();
        if ($exists && (int)$exists['spec_id'] !== $specId) {
            if ((int)$exists['status'] === 0) {
                // 已停用规格再次新增：复活原行，避免唯一键冲突
                Db::name('meishida_market_spec')->where('spec_id', $exists['spec_id'])->update([
                    'unit' => $unit,
                    'sort' => (int)($data['sort'] ?? 0),
                    'status' => 1,
                    'update_time' => date('Y-m-d H:i:s'),
                ]);
                return ['spec_id' => (int)$exists['spec_id']];
            }
            throw new ValidateException('该品类下已存在同名规格');
        }
        if ($specId > 0) {
            Db::name('meishida_market_spec')->where('spec_id', $specId)->update([
                'market_cate_id' => $cateId,
                'spec_name' => $name,
                'unit' => $unit,
                'sort' => (int)($data['sort'] ?? 0),
                'update_time' => date('Y-m-d H:i:s'),
            ]);
            return ['spec_id' => $specId];
        }
        $id = Db::name('meishida_market_spec')->insertGetId([
            'market_cate_id' => $cateId,
            'spec_name' => $name,
            'unit' => $unit,
            'sort' => (int)($data['sort'] ?? 0),
            'status' => 1,
            'create_time' => date('Y-m-d H:i:s'),
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['spec_id' => $id];
    }

    public function deleteSpec(int $specId)
    {
        if ($specId <= 0) throw new ValidateException('规格不存在');
        Db::name('meishida_market_spec')->where('spec_id', $specId)->update([
            'status' => 0,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['spec_id' => $specId];
    }

    /**
     * 价格列表
     */
    public function priceList(array $where, int $page, int $limit)
    {
        $query = Db::name('meishida_market_price')->where('status', 1);
        if (!empty($where['price_type'])) $query->where('price_type', $where['price_type']);
        if (!empty($where['market_cate_id'])) $query->where('market_cate_id', (int)$where['market_cate_id']);
        if (!empty($where['date_start'])) $query->where('price_date', '>=', $where['date_start']);
        if (!empty($where['date_end'])) $query->where('price_date', '<=', $where['date_end']);
        if (!empty($where['keyword'])) {
            $kw = trim((string)$where['keyword']);
            $query->where(function ($q) use ($kw) {
                $q->whereLike('market_name', '%' . $kw . '%')
                  ->whereOr('spec_name', 'like', '%' . $kw . '%')
                  ->whereOr('region', 'like', '%' . $kw . '%');
            });
        }
        $count = $query->count();
        $list = $query->order('price_date desc, price_id desc')
            ->page($page, $limit)
            ->select()
            ->toArray();
        foreach ($list as &$row) {
            $row['price_type_text'] = $this->typeText($row['price_type']);
            $row['source_type_text'] = $this->sourceText($row['source_type']);
        }
        return compact('count', 'list');
    }

    /**
     * 新增/编辑价格；同口径+品类+规格+地区+市场+日期 视为同一条，覆盖更新
     */
    public function savePrice(array $data)
    {
        $row = $this->validatePrice($data);
        $priceId = (int)($data['price_id'] ?? 0);
        if ($priceId > 0) {
            $exists = Db::name('meishida_market_price')->where('price_id', $priceId)->find();
            if (!$exists) throw new ValidateException('价格记录不存在');
            try {
                Db::name('meishida_market_price')->where('price_id', $priceId)->update($row + [
                    'update_time' => date('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable $e) {
                throw new ValidateException('同条件价格已存在，请调整规格/地区/日期');
            }
            return ['price_id' => $priceId, 'created' => false];
        }
        $unique = [
            'price_type' => $row['price_type'],
            'market_cate_id' => $row['market_cate_id'],
            'spec_name' => $row['spec_name'],
            'region' => $row['region'],
            'market_code' => $row['market_code'],
            'price_date' => $row['price_date'],
        ];
        $exists = Db::name('meishida_market_price')->where($unique)->find();
        if ($exists) {
            Db::name('meishida_market_price')->where('price_id', $exists['price_id'])->update($row + [
                'status' => 1,
                'update_time' => date('Y-m-d H:i:s'),
            ]);
            return ['price_id' => (int)$exists['price_id'], 'created' => false];
        }
        $row['create_time'] = date('Y-m-d H:i:s');
        $row['update_time'] = date('Y-m-d H:i:s');
        $row['status'] = 1;
        try {
            $id = Db::name('meishida_market_price')->insertGetId($row);
        } catch (\Throwable $e) {
            throw new ValidateException('同条件价格已存在，请直接覆盖或调整规格/地区/日期');
        }
        return ['price_id' => (int)$id, 'created' => true];
    }

    public function deletePrice(int $priceId)
    {
        if ($priceId <= 0) throw new ValidateException('价格记录不存在');
        $exists = Db::name('meishida_market_price')->where('price_id', $priceId)->find();
        if (!$exists) throw new ValidateException('价格记录不存在');
        Db::name('meishida_market_price')->where('price_id', $priceId)->update([
            'status' => 0,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['price_id' => $priceId];
    }

    /**
     * CSV 批量导入；逐行校验，返回成功/失败明细
     */
    public function importRows(array $rows)
    {
        if (!count($rows)) throw new ValidateException('没有可导入的数据');
        if (count($rows) > 500) throw new ValidateException('单次最多导入 500 行');
        $success = 0;
        $failed = [];
        foreach ($rows as $i => $row) {
            try {
                $this->savePrice($row);
                $success++;
            } catch (\Throwable $e) {
                $failed[] = ['line' => $i + 1, 'msg' => $e->getMessage()];
            }
        }
        return ['success' => $success, 'failed' => count($failed), 'errors' => array_slice($failed, 0, 20)];
    }

    /**
     * 采集概览
     */
    public function summary()
    {
        $types = [];
        foreach (self::PRICE_TYPES as $type) {
            $q = Db::name('meishida_market_price')->where('price_type', $type)->where('status', 1);
            $count = $q->count();
            $latest = Db::name('meishida_market_price')->where('price_type', $type)->where('status', 1)->order('price_date desc')->value('price_date');
            $types[$type] = [
                'name' => $this->typeText($type),
                'count' => $count,
                'latest_date' => $latest ?: '',
            ];
        }
        return [
            'cate_count' => Db::name('meishida_market_cate')->where('status', 1)->count(),
            'spec_count' => Db::name('meishida_market_spec')->where('status', 1)->count(),
            'types' => $types,
            'latest_update' => Db::name('meishida_market_price')->where('status', 1)->max('update_time') ?: '',
        ];
    }

    /**
     * 行情概览（小程序 D-487）：按口径返回 10 个品类的最新价与涨跌
     */
    public function overview(string $type)
    {
        $this->assertType($type);
        $cates = $this->cates();
        $cards = [];
        $latestDate = '';
        $latestUpdate = '';
        foreach ($cates as $c) {
            $latest = $this->latestRow((int)$c['market_cate_id'], $type);
            $card = [
                'market_cate_id' => (int)$c['market_cate_id'],
                'cate_name' => $c['cate_name'],
                'unit_default' => $c['unit_default'],
                'latest' => null,
            ];
            if ($latest) {
                $prev = $this->previousRow((int)$c['market_cate_id'], $type, $latest['price_date']);
                $card['latest'] = $this->decorateLatest($latest, $prev);
                if ($latest['price_date'] > $latestDate) $latestDate = $latest['price_date'];
                if ($latest['update_time'] > $latestUpdate) $latestUpdate = $latest['update_time'];
            }
            $cards[] = $card;
        }
        return [
            'type' => $type,
            'type_name' => $this->typeText($type),
            'types' => $this->typeList(),
            'cards' => $cards,
            'latest_date' => $latestDate,
            'latest_update' => $latestUpdate,
            'has_data' => $latestDate !== '',
        ];
    }

    /**
     * 走势（小程序 D-487）：按最新记录的规格 + 市场回溯，避免多规格混线
     */
    public function trend(int $cateId, string $type, int $days = 30)
    {
        $this->assertType($type);
        $cate = Db::name('meishida_market_cate')->where('market_cate_id', $cateId)->where('status', 1)->find();
        if (!$cate) throw new ValidateException('行情品类不存在');
        $days = max(7, min(90, $days));
        $latest = $this->latestRow($cateId, $type);
        if (!$latest) {
            return [
                'market_cate_id' => $cateId,
                'cate_name' => $cate['cate_name'],
                'type' => $type,
                'days' => $days,
                'points' => [],
                'basis' => 'spec_market_latest',
            ];
        }
        $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $rows = Db::name('meishida_market_price')
            ->where('market_cate_id', $cateId)
            ->where('price_type', $type)
            ->where('status', 1)
            ->where('spec_name', $latest['spec_name'])
            ->where('market_code', $latest['market_code'])
            ->where('price_date', '>=', $from)
            ->order('price_date asc, price_id desc')
            ->select()
            ->toArray();
        $byDate = [];
        foreach ($rows as $r) {
            if (!isset($byDate[$r['price_date']])) $byDate[$r['price_date']] = $r;
        }
        $points = [];
        $prevPrice = null;
        foreach ($byDate as $date => $r) {
            $price = (float)$r['price_main'];
            $points[] = [
                'date' => $date,
                'price' => $price,
                'change' => $prevPrice === null ? null : round($price - $prevPrice, 2),
                'spec_name' => $r['spec_name'],
                'market_name' => $r['market_name'],
                'sample_count' => (int)$r['sample_count'],
            ];
            $prevPrice = $price;
        }
        $prices = array_column($points, 'price');
        return [
            'market_cate_id' => $cateId,
            'cate_name' => $cate['cate_name'],
            'type' => $type,
            'days' => $days,
            'points' => $points,
            'max' => $prices ? max($prices) : 0,
            'min' => $prices ? min($prices) : 0,
            'unit' => $latest['unit'],
            'spec_name' => $latest['spec_name'],
            'market_name' => $latest['market_name'],
            'latest' => $this->decorateLatest($latest, $this->previousRow($cateId, $type, $latest['price_date'])),
            'basis' => 'spec_market_latest',
        ];
    }

    /**
     * 品类三口径最新价摘要（D-489 品类洞察）
     */
    public function priceSummary(int $cateId)
    {
        $out = [];
        foreach (self::PRICE_TYPES as $type) {
            $latest = $this->latestRow($cateId, $type);
            $out[$type] = $latest
                ? $this->decorateLatest($latest, $this->previousRow($cateId, $type, $latest['price_date']))
                : null;
        }
        return $out;
    }

    public function typeList()
    {
        return [
            ['key' => 'origin', 'name' => '产地价格'],
            ['key' => 'wholesale', 'name' => '批发市场价格'],
            ['key' => 'ecommerce', 'name' => '电商批发价格'],
        ];
    }

    private function latestRow(int $cateId, string $type)
    {
        return Db::name('meishida_market_price')
            ->where('market_cate_id', $cateId)
            ->where('price_type', $type)
            ->where('status', 1)
            ->order('price_date desc, price_id desc')
            ->find();
    }

    private function previousRow(int $cateId, string $type, string $beforeDate)
    {
        return Db::name('meishida_market_price')
            ->where('market_cate_id', $cateId)
            ->where('price_type', $type)
            ->where('status', 1)
            ->where('price_date', '<', $beforeDate)
            ->order('price_date desc, price_id desc')
            ->find();
    }

    private function decorateLatest(array $row, $prev)
    {
        $price = (float)$row['price_main'];
        $amount = null;
        $rate = null;
        if ($prev) {
            $prevPrice = (float)$prev['price_main'];
            $amount = round($price - $prevPrice, 2);
            $rate = $prevPrice > 0 ? round($amount / $prevPrice * 100, 2) : null;
        }
        return [
            'price_id' => (int)$row['price_id'],
            'price_main' => $price,
            'unit' => $row['unit'],
            'spec_name' => $row['spec_name'],
            'region' => $row['region'],
            'market_name' => $row['market_name'],
            'price_date' => $row['price_date'],
            'update_time' => $row['update_time'],
            'source_type' => $row['source_type'],
            'source_text' => $this->sourceText($row['source_type']),
            'sample_count' => (int)$row['sample_count'],
            'low_sample' => (int)$row['sample_count'] < 3,
            'change_amount' => $amount,
            'change_rate' => $rate,
        ];
    }

    private function assertType(string $type)
    {
        if (!in_array($type, self::PRICE_TYPES, true)) throw new ValidateException('价格口径不合法');
    }

    private function validatePrice(array $data)
    {
        $type = (string)($data['price_type'] ?? '');
        if (!in_array($type, self::PRICE_TYPES, true)) throw new ValidateException('价格口径不合法');
        $cateId = (int)($data['market_cate_id'] ?? 0);
        $cate = Db::name('meishida_market_cate')->where('market_cate_id', $cateId)->where('status', 1)->find();
        if (!$cate) throw new ValidateException('行情品类不存在');

        $specName = trim((string)($data['spec_name'] ?? ''));
        if ($specName === '' || mb_strlen($specName) > 64) throw new ValidateException('规格必填且不超过 64 字');
        $unit = trim((string)($data['unit'] ?? ''));
        if ($unit === '' || mb_strlen($unit) > 16) throw new ValidateException('单位必填且不超过 16 字');
        $region = trim((string)($data['region'] ?? ''));
        if (mb_strlen($region) > 64) throw new ValidateException('地区不超过 64 字');
        if ($type !== 'ecommerce' && $region === '') throw new ValidateException('产地/批发市场口径必须填写地区');

        $price = $this->num($data['price_main'] ?? null);
        if ($price === null || $price <= 0 || $price > 9999999) throw new ValidateException('主流价必须为大于 0 的数字');
        $min = $this->num($data['price_min'] ?? null);
        $max = $this->num($data['price_max'] ?? null);
        if ($min !== null && $min <= 0) throw new ValidateException('最低价必须大于 0');
        if ($max !== null && $max <= 0) throw new ValidateException('最高价必须大于 0');
        if ($min !== null && $max !== null && $min > $max) throw new ValidateException('最低价不能大于最高价');
        if ($min !== null && $min > $price) throw new ValidateException('主流价不能低于最低价');
        if ($max !== null && $max < $price) throw new ValidateException('主流价不能高于最高价');

        $period = (string)($data['period_type'] ?? 'day');
        if (!in_array($period, self::PERIOD_TYPES, true)) throw new ValidateException('周期只能是 day/week');
        $date = trim((string)($data['price_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) throw new ValidateException('行情日期格式应为 YYYY-MM-DD');
        if ($date > date('Y-m-d')) throw new ValidateException('行情日期不能晚于今天');

        $sourceType = (string)($data['source_type'] ?? 'self');
        if (!in_array($sourceType, self::SOURCE_TYPES, true)) throw new ValidateException('来源类型不合法');

        $marketCode = trim((string)($data['market_code'] ?? ''));
        $marketName = trim((string)($data['market_name'] ?? ''));
        if (mb_strlen($marketCode) > 64 || mb_strlen($marketName) > 128) throw new ValidateException('市场名称过长');
        if ($marketCode === '') {
            $marketCode = $this->slug($marketName !== '' ? $marketName : $region);
        }
        if ($type === 'ecommerce' && $marketName === '') {
            $marketName = '每食达供应大厅';
        }

        $specId = (int)($data['spec_id'] ?? 0);
        if (!$specId) {
            $hit = Db::name('meishida_market_spec')
                ->where('market_cate_id', $cateId)
                ->where('spec_name', $specName)
                ->find();
            $specId = $hit ? (int)$hit['spec_id'] : 0;
        }

        return [
            'price_type' => $type,
            'market_cate_id' => $cateId,
            'cate_name' => (string)$cate['cate_name'],
            'spec_id' => $specId,
            'spec_name' => $specName,
            'unit' => $unit,
            'region' => $region,
            'market_code' => $marketCode,
            'market_name' => $marketName,
            'price_main' => $price,
            'price_min' => $min,
            'price_max' => $max,
            'period_type' => $period,
            'price_date' => $date,
            'source_type' => $sourceType,
            'source_url' => mb_substr(trim((string)($data['source_url'] ?? '')), 0, 255),
            'evidence_path' => mb_substr(trim((string)($data['evidence_path'] ?? '')), 0, 255),
            'collector' => mb_substr(trim((string)($data['collector'] ?? '')), 0, 64),
            'sample_count' => max(0, (int)($data['sample_count'] ?? 0)),
            'remark' => mb_substr(trim((string)($data['remark'] ?? '')), 0, 255),
        ];
    }

    private function num($v)
    {
        if ($v === null || $v === '') return null;
        if (!is_numeric($v)) return null;
        return round((float)$v, 2);
    }

    private function cateExists(int $cateId)
    {
        return (bool)Db::name('meishida_market_cate')->where('market_cate_id', $cateId)->where('status', 1)->find();
    }

    private function slug(string $text)
    {
        $text = trim(preg_replace('/\s+/u', '', $text));
        return mb_substr($text !== '' ? $text : 'default', 0, 64);
    }

    public function typeText($type)
    {
        return ['origin' => '产地价格', 'wholesale' => '批发市场价格', 'ecommerce' => '电商批发价格'][$type] ?? $type;
    }

    public function sourceText($type)
    {
        return ['self' => '自采', 'official' => '官方公开', 'partner' => '合作方', 'platform' => '平台内部'][$type] ?? $type;
    }
}
