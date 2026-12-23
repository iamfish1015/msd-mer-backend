<?php
// +----------------------------------------------------------------------
// | 每食达 阶段5：自配送设置（配送范围/起送价/可送达时段）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MeishidaDeliveryRepository
{
    const TABLE = 'meishida_self_delivery_config';

    /** 读取自配送设置（无记录返回默认值） */
    public function selfConfig(int $merId): array
    {
        $row = Db::name(self::TABLE)->where('mer_id', $merId)->find();
        if (!$row) {
            return [
                'mer_id' => $merId,
                'city_names' => '',
                'radius_km' => 10,
                'min_amount' => 100,
                'time_slots' => [],
                'status' => 1,
                'update_time' => '',
            ];
        }
        $slots = json_decode((string)$row['time_slots'], true);
        $row['radius_km'] = (float)$row['radius_km'];
        $row['min_amount'] = (float)$row['min_amount'];
        $row['time_slots'] = is_array($slots) ? array_values($slots) : [];
        $row['status'] = (int)$row['status'];
        return $row;
    }

    /** 保存自配送设置（按 mer_id upsert） */
    public function saveSelfConfig(int $merId, array $data, int $operatorId = 0): array
    {
        if ($merId <= 0) throw new ValidateException('品牌信息缺失');

        $cityNames = trim((string)($data['city_names'] ?? ''));
        $radius = (float)($data['radius_km'] ?? 0);
        $minAmount = (float)($data['min_amount'] ?? 0);
        $status = (int)($data['status'] ?? 1) === 0 ? 0 : 1;

        if ($radius <= 0 || $radius > 50) throw new ValidateException('配送半径需在 0–50 公里之间');
        if ($minAmount < 0) throw new ValidateException('起送价不能为负');
        if ($cityNames === '') throw new ValidateException('请填写配送城市');

        $slots = $data['time_slots'] ?? [];
        if (is_string($slots)) {
            $decoded = json_decode($slots, true);
            $slots = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $slots)));
        }
        if (!is_array($slots) || !count($slots)) throw new ValidateException('请至少设置 1 个可送达时段');
        $clean = [];
        foreach ($slots as $slot) {
            $slot = trim((string)$slot);
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $slot)) {
                throw new ValidateException('时段格式应为 HH:MM-HH:MM：' . $slot);
            }
            [$start, $end] = explode('-', $slot);
            if ($start >= $end) throw new ValidateException('时段结束时间必须晚于开始时间：' . $slot);
            if (!in_array($slot, $clean, true)) $clean[] = $slot;
        }
        sort($clean);

        $now = date('Y-m-d H:i:s');
        $exists = Db::name(self::TABLE)->where('mer_id', $merId)->find();
        $row = [
            'mer_id' => $merId,
            'city_names' => $cityNames,
            'radius_km' => round($radius, 2),
            'min_amount' => round($minAmount, 2),
            'time_slots' => json_encode($clean, JSON_UNESCAPED_UNICODE),
            'status' => $status,
            'update_time' => $now,
        ];
        if ($exists) {
            Db::name(self::TABLE)->where('config_id', $exists['config_id'])->update($row);
        } else {
            $row['create_time'] = $now;
            Db::name(self::TABLE)->insert($row);
        }
        return $this->selfConfig($merId);
    }
}
