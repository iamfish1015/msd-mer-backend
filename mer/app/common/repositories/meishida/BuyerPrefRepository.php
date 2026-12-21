<?php
// +----------------------------------------------------------------------
// | 每食达二开：采购需求偏好（D-474 / 阶段 5 · A4）
// | 字段：品类多选（平台统一品类树 mer_id=0，level 1/2）
// |       + 月需求量区间 + 整箱/拆零形态。
// | 红线：只影响推荐，不参与任何价格计算；本仓库不读写 cost/价格/资金。
// | 存储：eb_meishida_buyer_pref，uid 唯一，保存为整行覆盖（upsert）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class BuyerPrefRepository
{
    const PREF = 'meishida_buyer_pref';
    const CATE = 'store_category';
    /** 平台统一品类树挂在 mer_id=0，level 1 一级 / level 2 二级 */
    const CATE_MER = 0;
    const MAX_CATES = 20;

    /** 月需求量区间（元，试行默认值，运营可调文案口径） */
    const MONTHLY_RANGES = [
        1 => '5,000 元以下',
        2 => '5,000–20,000 元',
        3 => '20,000–50,000 元',
        4 => '50,000 元以上',
    ];

    /** 采购形态 */
    const PACK_FORMS = [
        1 => '整箱为主',
        2 => '拆零为主',
        3 => '整箱与拆零都要',
    ];

    /** 读取买家偏好；未填写返回 has_pref=false 的空结构 */
    public function detail(int $uid): array
    {
        $row = Db::name(self::PREF)->where('uid', $uid)->find();
        if (!$row) {
            return [
                'has_pref' => false,
                'cate_ids' => [],
                'cate_names' => [],
                'monthly_range' => 0,
                'monthly_range_label' => '',
                'pack_form' => 0,
                'pack_form_label' => '',
                'update_time' => '',
            ];
        }
        return $this->decorate($row);
    }

    /** 保存（整行覆盖）：三项必填，品类必须存在于平台统一品类树 */
    public function save(int $uid, array $payload): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');

        $ids = $this->normalizeCateIds($payload['cate_ids'] ?? null);
        $monthly = (int)($payload['monthly_range'] ?? 0);
        if (!isset(self::MONTHLY_RANGES[$monthly])) throw new ValidateException('请选择月需求量区间');
        $pack = (int)($payload['pack_form'] ?? 0);
        if (!isset(self::PACK_FORMS[$pack])) throw new ValidateException('请选择采购形态');

        $this->assertCates($ids);

        $now = time();
        $data = [
            'cate_ids' => json_encode($ids, JSON_UNESCAPED_UNICODE),
            'monthly_range' => $monthly,
            'pack_form' => $pack,
            'update_time' => $now,
        ];
        if (Db::name(self::PREF)->where('uid', $uid)->find()) {
            Db::name(self::PREF)->where('uid', $uid)->update($data);
        } else {
            $data['uid'] = $uid;
            $data['create_time'] = $now;
            Db::name(self::PREF)->insert($data);
        }
        return $this->detail($uid);
    }

    /** 品类 id 归一：兼容数组/JSON 字符串，去重取正，1–20 项 */
    private function normalizeCateIds($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $raw = $decoded;
        }
        if (!is_array($raw)) throw new ValidateException('请选择采购品类');

        $ids = [];
        foreach ($raw as $item) {
            $id = (int)$item;
            if ($id > 0) $ids[$id] = $id;
        }
        $ids = array_values($ids);
        if (!$ids) throw new ValidateException('请选择采购品类');
        if (count($ids) > self::MAX_CATES) {
            throw new ValidateException('采购品类最多选择 ' . self::MAX_CATES . ' 项');
        }
        return $ids;
    }

    /** 品类必须属于平台统一品类树且上架（level 1/2，根节点不可选） */
    private function assertCates(array $ids): void
    {
        $count = Db::name(self::CATE)
            ->where('mer_id', self::CATE_MER)
            ->where('is_show', 1)
            ->whereIn('level', [1, 2])
            ->whereIn('store_category_id', $ids)
            ->count();
        if ($count !== count($ids)) throw new ValidateException('采购品类不存在或已下架');
    }

    private function decorate(array $row): array
    {
        $ids = json_decode((string)($row['cate_ids'] ?? ''), true);
        $ids = is_array($ids) ? array_values(array_map('intval', $ids)) : [];

        $names = [];
        if ($ids) {
            $nameMap = Db::name(self::CATE)->whereIn('store_category_id', $ids)
                ->column('cate_name', 'store_category_id');
            foreach ($ids as $id) {
                if (isset($nameMap[$id])) $names[] = (string)$nameMap[$id];
            }
        }

        $monthly = (int)($row['monthly_range'] ?? 0);
        $pack = (int)($row['pack_form'] ?? 0);
        $updatedAt = (int)($row['update_time'] ?? 0);

        return [
            'has_pref' => true,
            'cate_ids' => $ids,
            'cate_names' => $names,
            'monthly_range' => $monthly,
            'monthly_range_label' => self::MONTHLY_RANGES[$monthly] ?? '',
            'pack_form' => $pack,
            'pack_form_label' => self::PACK_FORMS[$pack] ?? '',
            'update_time' => $updatedAt > 0 ? date('Y-m-d H:i:s', $updatedAt) : '',
        ];
    }
}
