<?php
// +----------------------------------------------------------------------
// | 每食达二开：商户认证/VIP/卖点仓库（D-396 接口刀）
// | 设计取舍（刘晨视角）：装饰逻辑集中于此，核心仓库只注入 2-4 行调用；
// |   列表装饰批量 2 条 SQL 防 N+1；save 走「删旧插新」+ 上限硬校验。
// | 红线：只读 eb_meishida_merchant_ext / eb_meishida_selling_point 两张
// |   旁路表，不读不传 cost / 资金 / 保证金字段。
// | 口径：vip_flag 以 ext 存储为准（D-391：cert_level>=2 + 保证金>=门槛，
// |   保证金体系未接入前由运营在后台维护 ext 行）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\exception\ValidateException;

class MerchantExtRepository
{
    const EXT = 'meishida_merchant_ext';
    const POINT = 'meishida_selling_point';
    const STAFF = 'meishida_merchant_staff';

    /**
     * 商家绑定查询（eb_meishida_merchant_staff，D-395 建表）
     *
     * scope-batch（2026-12-20）：原实现 `value('mer_id')` 取「第一条有效绑定」，
     * 一账号多店时（uid18 = mer43 店主 + mer46 员工）会稳定串到非店主店。
     * 现统一委托 MerchantProductRepository::resolveMerchantScope()（fail-closed）：
     *   显式 mer_id > 唯一绑定 > 唯一店主店 > 否则 400 MERCHANT_AMBIGUOUS。
     *
     * 契约保持：无任何绑定时仍返回 0（调用方据此走「仅认证商家可操作」），
     * 但**真歧义不再降级为 0/某一家店**，而是原样抛出 400，避免静默串店。
     */
    public function merchantIdOf(int $uid, int $merIdHint = 0): int
    {
        try {
            return app()->make(MerchantProductRepository::class)->resolveMerchantScope($uid, $merIdHint);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            return 0;
        }
    }

    /** 员工角色（1管理员 2业务员；未绑定 0，D-566） */
    public function staffRoleOf(int $uid): int
    {
        return (int)Db::name(self::STAFF)->where('uid', $uid)->where('is_del', 0)->value('role');
    }

    /** D-778 商户名（「我的店铺」卡展示用） */
    public function nameOf(int $merId): string
    {
        return (string)(Db::name('merchant')->where('mer_id', $merId)->value('mer_name') ?: '');
    }

    /** 单商家扩展信息（vip/cert/冷链/卖点，未建行按默认值） */
    public function info(int $merId): array
    {
        $ext = Db::name(self::EXT)->where('mer_id', $merId)->find();
        return [
            'vip_flag' => (int)($ext['vip_flag'] ?? 0),
            'cert_level' => (int)($ext['cert_level'] ?? 0),
            'subject_type' => (int)($ext['subject_type'] ?? 2),
            'site_verified' => (int)($ext['site_verified'] ?? 0),
            'cold_storage_capacity' => (string)($ext['cold_storage_capacity'] ?? ''),
            'cold_truck_num' => (int)($ext['cold_truck_num'] ?? 0),
            'selling_points' => $this->pointsOf($merId),
        ];
    }

    /** 卖点条数上限（未建行默认 4，D-392 种子口径） */
    public function limitOf(int $merId): int
    {
        return (int)(Db::name(self::EXT)->where('mer_id', $merId)->value('selling_point_limit') ?: 4);
    }

    /** 商家已选卖点词（店铺级，is_show=1，按 sort 升序） */
    public function pointsOf(int $merId): array
    {
        return Db::name(self::POINT)
            ->where('mer_id', $merId)->where('product_id', 0)->where('is_show', 1)
            ->order('sort ASC')->column('keyword');
    }

    /** 平台预置词库（mer_id=0） */
    public function preset(): array
    {
        return Db::name(self::POINT)
            ->where('mer_id', 0)->where('product_id', 0)->where('is_show', 1)
            ->order('sort ASC')->column('keyword');
    }

    /** 批量映射 mer_id → 装饰信息（2 条 SQL 防 N+1） */
    public function batchMap(array $merIds): array
    {
        $merIds = array_values(array_unique(array_map('intval', array_filter($merIds))));
        $map = [];
        if (!$merIds) return $map;
        foreach ($merIds as $id) {
            $map[$id] = ['vip_flag' => 0, 'cert_level' => 0, 'subject_type' => 2, 'site_verified' => 0, 'selling_points' => [], 'member_flag' => 0, 'member_end_time' => ''];
        }
        $exts = Db::name(self::EXT)->whereIn('mer_id', $merIds)->select()->toArray();
        foreach ($exts as $e) {
            $map[(int)$e['mer_id']] = [
                'vip_flag' => (int)$e['vip_flag'],
                'cert_level' => (int)$e['cert_level'],
                'subject_type' => (int)$e['subject_type'],
                'site_verified' => (int)$e['site_verified'],
                'selling_points' => [],
                'member_flag' => 0,
                'member_end_time' => '',
            ];
        }
        $points = Db::name(self::POINT)
            ->whereIn('mer_id', $merIds)->where('product_id', 0)->where('is_show', 1)
            ->order('sort ASC')->select()->toArray();
        foreach ($points as $p) {
            $map[(int)$p['mer_id']]['selling_points'][] = (string)$p['keyword'];
        }
        // G8 D-528：商家会员标识（只读会员表，过期/停用不展示）
        $members = Db::name('meishida_member_user')
            ->where('type', 'merchant')->whereIn('target_id', $merIds)
            ->where('status', 1)->where('end_time', '>', date('Y-m-d H:i:s'))
            ->field('target_id,end_time')->select()->toArray();
        foreach ($members as $m) {
            $map[(int)$m['target_id']]['member_flag'] = 1;
            $map[(int)$m['target_id']]['member_end_time'] = (string)$m['end_time'];
        }
        return $map;
    }

    /** 商品列表装饰：从行内 merchant.mer_id（回退 mer_id）读商家信息，置顶层键 */
    public function decorateSpuList(array $list): array
    {
        if (!$list) return $list;
        $merIds = [];
        foreach ($list as $item) {
            $merIds[] = (int)($item['merchant']['mer_id'] ?? ($item['mer_id'] ?? 0));
        }
        $map = $this->batchMap($merIds);
        foreach ($list as &$item) {
            $merId = (int)($item['merchant']['mer_id'] ?? ($item['mer_id'] ?? 0));
            if (!$merId || !isset($map[$merId])) continue;
            $item['vip_flag'] = $map[$merId]['vip_flag'];
            $item['selling_points'] = $map[$merId]['selling_points'];
            $item['member_flag'] = $map[$merId]['member_flag'];
        }
        unset($item);
        return $list;
    }

    /** 商家列表装饰：think Collection（Model 行），置 vip/cert/卖点键 */
    public function decorateMerchantCollection($list)
    {
        $merIds = [];
        foreach ($list as $item) {
            $merIds[] = (int)$item['mer_id'];
        }
        $map = $this->batchMap($merIds);
        foreach ($list as $item) {
            $merId = (int)$item['mer_id'];
            if (!$merId || !isset($map[$merId])) continue;
            $item['vip_flag'] = $map[$merId]['vip_flag'];
            $item['cert_level'] = $map[$merId]['cert_level'];
            $item['subject_type'] = $map[$merId]['subject_type'];
            $item['site_verified'] = $map[$merId]['site_verified'];
            $item['selling_points'] = $map[$merId]['selling_points'];
            $item['member_flag'] = $map[$merId]['member_flag'];
            $item['member_end_time'] = $map[$merId]['member_end_time'];
        }
        return $list;
    }

    /** 商品详情装饰：顶层 vip_flag + selling_points */
    public function decorateProduct(array $row): array
    {
        $merId = (int)($row['mer_id'] ?? 0);
        if ($merId > 0) {
            $info = $this->info($merId);
            $row['vip_flag'] = $info['vip_flag'];
            $row['selling_points'] = $info['selling_points'];
        }
        return $row;
    }

    /**
     * 商家员工绑定（write=true 要求管理员 role=1，D-437 B6）
     *
     * scope-batch2（2026-12-20）：原实现 `order('role ASC, id ASC')` 取「第一条有效绑定」，
     * 一账号多店时（uid18 = mer43 店主 + mer46 员工，且 mer46 行 id 更小）会稳定串到非店主店。
     * 店铺资料 detail/save/markRejectRead（读+写）、运费模板 detail/save（读+写）、
     * 门店相册 共 6 个调用点都靠这一行定店 → 属「按 uid 猜店」。
     * 现统一委托 MerchantProductRepository::scopedStaffRow()（fail-closed，与 scope-batch 同源）：
     *   显式 mer_id > 唯一绑定 > 唯一店主店 > 否则 400 MERCHANT_AMBIGUOUS。
     * 契约保持：无绑定仍抛「您还不是商家员工」；写路径 role=1 强校验不变（未放宽）。
     * 归属校验不变：6 个调用点随后仍以本店 mer_id 过滤/写入目标行（跨店 → 不存在）。
     */
    public function staffOf(int $uid, bool $write = false, int $merIdHint = 0): array
    {
        try {
            $row = app()->make(MerchantProductRepository::class)->scopedStaffRow($uid, $merIdHint);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            throw new ValidateException('您还不是商家员工');
        }
        if ($write && (int)$row['role'] !== 1) throw new ValidateException('仅商家管理员可编辑店铺资料');
        return $row;
    }

    /** 保存店铺卖点（删旧插新 replace 语义 + 上限硬校验） */
    public function savePoints(int $merId, array $keywords): array
    {
        $clean = $this->normalizeKeywords($keywords, $this->limitOf($merId));
        Db::transaction(function () use ($merId, $clean) {
            $this->replacePoints($merId, $clean);
        });
        return $this->info($merId);
    }

    /** 保存店铺资料：冷链能力 + 卖点 + 坐标（D-437 B6 / D-460，单事务） */
    public function saveShopProfile(int $merId, array $payload): array
    {
        $capacity = trim((string)($payload['cold_storage_capacity'] ?? ''));
        if (mb_strlen($capacity) > 64) throw new ValidateException('冷库容量不超过 64 字');
        $trucks = (int)($payload['cold_truck_num'] ?? 0);
        if ($trucks < 0 || $trucks > 9999) throw new ValidateException('冷链车数量需在 0-9999 之间');
        $clean = $this->normalizeKeywords((array)($payload['selling_points'] ?? []), $this->limitOf($merId));
        // D-460 店铺坐标：成对保存/清除，范围校验，6 位小数
        $loc = $this->normalizeLocation($payload);
        // D-571 发货城市：商户地图选点后按地址写入
        $city = trim((string)($payload['city'] ?? ''));
        if (mb_strlen($city) > 32) $city = mb_substr($city, 0, 32);

        Db::transaction(function () use ($merId, $capacity, $trucks, $clean, $loc, $city) {
            if ($loc['set']) {
                $update = [
                    'lat' => $loc['lat'],
                    'long' => $loc['long'],
                ];
                if ($city !== '') $update['mer_city'] = $city;
                Db::name('merchant')->where('mer_id', $merId)->update($update);
            }
            $ext = Db::name(self::EXT)->where('mer_id', $merId)->find();
            $row = [
                'cold_storage_capacity' => $capacity,
                'cold_truck_num' => $trucks,
                'update_time' => time(),
            ];
            if ($ext) {
                Db::name(self::EXT)->where('mer_id', $merId)->update($row);
            } else {
                $row['mer_id'] = $merId;
                $row['subject_type'] = 2;
                $row['cert_level'] = 0;
                $row['cert_verified_at'] = 0;
                $row['site_verified'] = 0;
                $row['vip_flag'] = 0;
                $row['vip_since'] = 0;
                $row['selling_point_limit'] = 4;
                $row['remark'] = '';
                Db::name(self::EXT)->insert($row);
            }
            $this->replacePoints($merId, $clean);
        });
        return $this->info($merId);
    }

    /** D-460 坐标规范化：未提交=不动；空串=清除（NULL）；否则成对校验 */
    private function normalizeLocation(array $payload): array
    {
        if (!array_key_exists('lat', $payload) && !array_key_exists('long', $payload)) {
            return ['set' => false, 'lat' => null, 'long' => null];
        }
        $lat = trim((string)($payload['lat'] ?? ''));
        $long = trim((string)($payload['long'] ?? ''));
        if ($lat === '' && $long === '') {
            return ['set' => true, 'lat' => null, 'long' => null];
        }
        if ($lat === '' || $long === '') throw new ValidateException('请同时设置纬度与经度');
        if (!is_numeric($lat) || !is_numeric($long)) throw new ValidateException('坐标格式错误');
        $latF = (float)$lat;
        $longF = (float)$long;
        if ($latF < -90 || $latF > 90) throw new ValidateException('纬度需在 -90 ~ 90 之间');
        if ($longF < -180 || $longF > 180) throw new ValidateException('经度需在 -180 ~ 180 之间');
        return [
            'set' => true,
            'lat' => number_format($latF, 6, '.', ''),
            'long' => number_format($longF, 6, '.', ''),
        ];
    }

    /** 卖点词清洗：去空白、去重、长度与条数硬校验 */
    private function normalizeKeywords(array $keywords, int $limit): array
    {
        $seen = [];
        $clean = [];
        foreach ($keywords as $kw) {
            $kw = trim((string)$kw);
            if ($kw === '') throw new ValidateException('卖点词不能为空');
            if (mb_strlen($kw) > 20) throw new ValidateException('卖点词不超过 20 字');
            if (isset($seen[$kw])) continue;
            $seen[$kw] = true;
            $clean[] = $kw;
        }
        if (count($clean) > $limit) throw new ValidateException('卖点最多 ' . $limit . ' 条');
        return $clean;
    }

    /** 替换店铺级卖点（调用方负责事务） */
    private function replacePoints(int $merId, array $clean): void
    {
        Db::name(self::POINT)->where('mer_id', $merId)->where('product_id', 0)->delete();
        if (!$clean) return;
        $preset = array_flip($this->preset());
        $now = time();
        $rows = [];
        $sort = 10;
        foreach ($clean as $kw) {
            $rows[] = [
                'mer_id' => $merId, 'product_id' => 0, 'keyword' => $kw,
                'type' => isset($preset[$kw]) ? 1 : 2,
                'sort' => $sort, 'is_show' => 1, 'create_time' => $now,
            ];
            $sort += 10;
        }
        Db::name(self::POINT)->insertAll($rows);
    }
}
