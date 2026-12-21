<?php
// +----------------------------------------------------------------------
// | 每食达：同城配送站点（平台后台编辑）
// | 表：eb_delivery_station，type=3 为每食达同城配送站
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class DeliveryStationRepository
{
    const TABLE = 'delivery_station';
    const TYPE = 3;

    public function lst(array $where, int $page, int $limit): array
    {
        $q = Db::name(self::TABLE)->where('is_del', 0)->where('type', self::TYPE);
        if (!empty($where['keyword'])) {
            $kw = trim((string)$where['keyword']);
            $q->where(function ($w) use ($kw) {
                $w->whereLike('station_name', '%' . $kw . '%')
                    ->whereOr('city_name', 'like', '%' . $kw . '%')
                    ->whereOr('station_address', 'like', '%' . $kw . '%');
            });
        }
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $q->where('status', (int)$where['status']);
        }
        $count = (int)(clone $q)->count();
        $list = $q->field('station_id,station_name,city_name,station_address,lng,lat,contact_name,phone,status,radius,region,mark,type,create_time')
            ->order('station_id asc')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    public function detail(int $id): array
    {
        $row = Db::name(self::TABLE)->where('station_id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('站点不存在');
        return $row;
    }

    public function save(array $data): array
    {
        $id = (int)($data['station_id'] ?? 0);
        $name = trim((string)($data['station_name'] ?? ''));
        $city = trim((string)($data['city_name'] ?? ''));
        $address = trim((string)($data['station_address'] ?? ''));
        if ($name === '') throw new ValidateException('请填写站点名称');
        if ($city === '') throw new ValidateException('请填写城市');
        if ($address === '') throw new ValidateException('请填写站点地址');
        $lng = trim((string)($data['lng'] ?? ''));
        $lat = trim((string)($data['lat'] ?? ''));
        if ($lng !== '' && $lat !== '') {
            if (!is_numeric($lng) || !is_numeric($lat)
                || (float)$lng < 73 || (float)$lng > 136 || (float)$lat < 3 || (float)$lat > 54) {
                throw new ValidateException('经纬度超出范围');
            }
        }
        $row = [
            'station_name' => mb_substr($name, 0, 255),
            'city_name' => mb_substr($city, 0, 100),
            'station_address' => mb_substr($address, 0, 255),
            'lng' => $lng,
            'lat' => $lat,
            'contact_name' => mb_substr(trim((string)($data['contact_name'] ?? '')), 0, 10),
            'phone' => mb_substr(trim((string)($data['phone'] ?? '')), 0, 11),
            'radius' => max(0, (float)($data['radius'] ?? 0)),
            'region' => mb_substr(trim((string)($data['region'] ?? '')), 0, 200),
            'mark' => mb_substr(trim((string)($data['mark'] ?? '')), 0, 255),
            'status' => (int)($data['status'] ?? 1) === 1 ? 1 : 0,
            'type' => self::TYPE,
            'is_del' => 0,
        ];
        if ($id > 0) {
            $exists = Db::name(self::TABLE)->where('station_id', $id)->where('is_del', 0)->find();
            if (!$exists) throw new ValidateException('站点不存在');
            Db::name(self::TABLE)->where('station_id', $id)->update($row);
        } else {
            $row['create_time'] = date('Y-m-d H:i:s');
            $id = (int)Db::name(self::TABLE)->insertGetId($row);
        }
        return ['station_id' => $id];
    }

    public function updateStatus(int $id, int $status): array
    {
        $exists = Db::name(self::TABLE)->where('station_id', $id)->where('is_del', 0)->find();
        if (!$exists) throw new ValidateException('站点不存在');
        $status = $status === 1 ? 1 : 0;
        Db::name(self::TABLE)->where('station_id', $id)->update(['status' => $status]);
        return ['station_id' => $id, 'status' => $status];
    }
}
