<?php
// +----------------------------------------------------------------------
// | 每食达二开：A5 区域服务费矩阵（D-627）
// | 口径：省 0.2% / 市 0.5% 默认，平台承担；商户专属 > 城市 > 省 > 默认；
// |       同一订单同层级只取一条；收货地址解析省/市名称匹配。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MeishidaRegionFeeRepository
{
    const TABLE = 'meishida_region_fee';
    const LEVELS = ['province', 'city'];
    const TYPES = ['ratio', 'fixed_piece', 'fixed_order'];
    const BEARERS = ['platform', 'merchant'];
    const MAX_RATIO = 0.05;

    private static $provinces = [
        '北京市', '天津市', '上海市', '重庆市', '河北省', '山西省', '辽宁省', '吉林省', '黑龙江省',
        '江苏省', '浙江省', '安徽省', '福建省', '江西省', '山东省', '河南省', '湖北省', '湖南省',
        '广东省', '海南省', '四川省', '贵州省', '云南省', '陕西省', '甘肃省', '青海省', '台湾省',
        '内蒙古自治区', '广西壮族自治区', '西藏自治区', '宁夏回族自治区', '新疆维吾尔自治区',
        '香港特别行政区', '澳门特别行政区',
    ];

    public function list(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::TABLE);
        if (!empty($where['level'])) $query->where('level', $where['level']);
        if (isset($where['mer_id']) && $where['mer_id'] !== '') $query->where('mer_id', (int)$where['mer_id']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('status', (int)$where['status']);
        if (!empty($where['keyword'])) {
            $query->where(function ($q) use ($where) {
                $q->whereLike('region_name', '%' . $where['keyword'] . '%')
                    ->whereOr('region_code', 'like', '%' . $where['keyword'] . '%')
                    ->whereOr('plan', 'like', '%' . $where['keyword'] . '%');
            });
        }
        $count = (clone $query)->count();
        $rows = $query->order('mer_id desc, level asc, fee_id desc')
            ->page($page, $limit)->select()->toArray();
        $merIds = array_values(array_unique(array_filter(array_column($rows, 'mer_id'))));
        $merNames = $merIds ? Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id') : [];
        foreach ($rows as &$row) {
            $row['mer_name'] = $row['mer_id'] > 0 ? ($merNames[$row['mer_id']] ?? '') : '通用';
        }
        return ['count' => $count, 'list' => $rows];
    }

    public function save(array $data, int $operatorId): array
    {
        $feeId = (int)($data['fee_id'] ?? 0);
        $level = trim((string)($data['level'] ?? ''));
        if (!in_array($level, self::LEVELS, true)) throw new ValidateException('区域层级无效');
        $regionName = trim((string)($data['region_name'] ?? ''));
        if ($regionName === '') throw new ValidateException('请填写省/市名称');
        if (mb_strlen($regionName) > 64) throw new ValidateException('区域名称过长');
        $merId = (int)($data['mer_id'] ?? 0);
        if ($merId > 0 && !Db::name('merchant')->where('mer_id', $merId)->count()) {
            throw new ValidateException('商户不存在');
        }
        $feeType = trim((string)($data['fee_type'] ?? 'ratio'));
        if (!in_array($feeType, self::TYPES, true)) throw new ValidateException('计费方式无效');
        $value = (float)($data['value'] ?? 0);
        if ($feeType === 'ratio') {
            if ($value <= 0 || $value > self::MAX_RATIO) {
                throw new ValidateException('比例须在 0–' . (self::MAX_RATIO * 100) . '% 之间');
            }
        } else {
            if ($value <= 0 || $value > 1000) throw new ValidateException('固定金额须在 0–1000 元之间');
        }
        $bearer = trim((string)($data['bearer'] ?? 'platform'));
        if (!in_array($bearer, self::BEARERS, true)) throw new ValidateException('承担方无效');
        $maxAmount = (float)($data['max_amount'] ?? 0);
        if ($maxAmount < 0 || $maxAmount > 1000) throw new ValidateException('单笔上限须在 0–1000 元之间');
        $status = isset($data['status']) ? (int)$data['status'] : 1;
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态无效');
        $from = $this->normalizeTime($data['effective_from'] ?? null);
        $to = $this->normalizeTime($data['effective_to'] ?? null);
        if ($from && $to && strtotime($from) > strtotime($to)) {
            throw new ValidateException('生效结束时间不能早于开始时间');
        }
        $dup = Db::name(self::TABLE)->where('level', $level)->where('region_name', $regionName)
            ->where('mer_id', $merId)->find();
        if ($dup && (int)$dup['fee_id'] !== $feeId) throw new ValidateException('该区域/商户已有规则');

        $now = date('Y-m-d H:i:s');
        $save = [
            'level' => $level,
            'region_code' => trim((string)($data['region_code'] ?? '')),
            'region_name' => $regionName,
            'mer_id' => $merId,
            'plan' => trim((string)($data['plan'] ?? '')),
            'fee_type' => $feeType,
            'value' => round($value, 4),
            'bearer' => $bearer,
            'max_amount' => round($maxAmount, 2),
            'status' => $status,
            'effective_from' => $from,
            'effective_to' => $to,
            'operator_id' => $operatorId,
            'update_time' => $now,
        ];
        if ($feeId > 0) {
            if (!Db::name(self::TABLE)->where('fee_id', $feeId)->find()) throw new ValidateException('规则不存在');
            Db::name(self::TABLE)->where('fee_id', $feeId)->update($save);
            return ['fee_id' => $feeId, 'updated' => true];
        }
        $save['create_time'] = $now;
        $id = (int)Db::name(self::TABLE)->insertGetId($save);
        return ['fee_id' => $id, 'created' => true];
    }

    public function toggle(int $feeId, int $status): bool
    {
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态无效');
        if (!Db::name(self::TABLE)->where('fee_id', $feeId)->find()) throw new ValidateException('规则不存在');
        Db::name(self::TABLE)->where('fee_id', $feeId)->update([
            'status' => $status, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return true;
    }

    public function delete(int $feeId): bool
    {
        if (!Db::name(self::TABLE)->where('fee_id', $feeId)->find()) throw new ValidateException('规则不存在');
        Db::name(self::TABLE)->where('fee_id', $feeId)->delete();
        return true;
    }

    /**
     * 解析订单收货地址 -> [省, 市]
     */
    public function parseRegion(string $address): array
    {
        $address = preg_replace('/\s+/u', '', trim($address));
        if ($address === '') return ['', ''];
        $province = '';
        foreach (self::$provinces as $name) {
            if (mb_strpos($address, $name) === 0) {
                $province = $name;
                break;
            }
        }
        if ($province === '') return ['', ''];
        $rest = mb_substr($address, mb_strlen($province));
        $city = '';
        if (in_array($province, ['北京市', '天津市', '上海市', '重庆市'], true)) {
            $city = $province;
        } elseif (preg_match('/^(.{1,12}?市)/u', $rest, $m)) {
            $city = $m[1];
        } elseif (preg_match('/^(.{1,12}?(?:自治州|地区|盟))/u', $rest, $m)) {
            $city = $m[1];
        }
        return [$province, $city];
    }

    /**
     * 解析区域服务费：商户专属 > 城市 > 省 > 默认；同层级一条。
     * @return array|null
     */
    public function resolve(int $merId, string $address, float $baseAmount, int $quantity): ?array
    {
        [$province, $city] = $this->parseRegion($address);
        if ($province === '' && $city === '') return null;
        $now = date('Y-m-d H:i:s');
        $rows = Db::name(self::TABLE)->where('status', 1)
            ->where(function ($q) use ($now) {
                $q->whereNull('effective_from')->whereOr('effective_from', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('effective_to')->whereOr('effective_to', '>=', $now);
            })->select()->toArray();

        $pick = null;
        if ($city !== '') $pick = $this->pick($rows, 'city', $city, $merId);
        if (!$pick && $province !== '') $pick = $this->pick($rows, 'province', $province, $merId);
        if ($pick) return $this->buildFee($pick, $baseAmount, $quantity);

        $cfg = app()->make(MeishidaCommissionConfigRepository::class);
        $level = $city !== '' ? 'city' : 'province';
        $regionName = $city !== '' ? $city : $province;
        $rate = $level === 'city'
            ? $cfg->getFloat('region.city_rate', 0.005)
            : $cfg->getFloat('region.province_rate', 0.002);
        $max = $cfg->getFloat('region.max_amount', 50);
        $bearer = $cfg->getBool('region.platform_bearer', true) ? 'platform' : 'merchant';
        return $this->buildFee([
            'level' => $level,
            'region_code' => '',
            'region_name' => $regionName,
            'mer_id' => 0,
            'plan' => '默认',
            'fee_type' => 'ratio',
            'value' => $rate,
            'bearer' => $bearer,
            'max_amount' => $max,
        ], $baseAmount, $quantity);
    }

    private function pick(array $rows, string $level, string $regionName, int $merId): ?array
    {
        foreach ($rows as $row) {
            if ($row['level'] === $level && $row['region_name'] === $regionName && (int)$row['mer_id'] === $merId) {
                return $row;
            }
        }
        foreach ($rows as $row) {
            if ($row['level'] === $level && $row['region_name'] === $regionName && (int)$row['mer_id'] === 0) {
                return $row;
            }
        }
        return null;
    }

    private function buildFee(array $row, float $baseAmount, int $quantity): array
    {
        $value = (float)$row['value'];
        $type = $row['fee_type'];
        if ($type === 'ratio') {
            $fee = $baseAmount * $value;
        } elseif ($type === 'fixed_piece') {
            $fee = $quantity * $value;
        } else {
            $fee = $value;
        }
        $max = (float)($row['max_amount'] ?? 0);
        if ($max <= 0) {
            $max = app()->make(MeishidaCommissionConfigRepository::class)->getFloat('region.max_amount', 50);
        }
        if ($max > 0 && $fee > $max) $fee = $max;
        $fee = round(max(0, $fee), 2);
        return [
            'level' => $row['level'],
            'region_code' => (string)($row['region_code'] ?? ''),
            'region_name' => $row['region_name'],
            'plan' => (string)($row['plan'] ?? ''),
            'fee_type' => $type,
            'value' => $value,
            'bearer' => $row['bearer'],
            'max_amount' => $max,
            'fee_amount' => $fee,
        ];
    }

    private function normalizeTime($value): ?string
    {
        if ($value === null || $value === '') return null;
        $ts = is_numeric($value) ? (int)$value : strtotime((string)$value);
        if (!$ts) throw new ValidateException('时间格式不正确');
        return date('Y-m-d H:i:s', $ts);
    }
}
