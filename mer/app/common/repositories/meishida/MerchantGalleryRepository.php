<?php
// +----------------------------------------------------------------------
// | 每食达二开：店铺图集（D-577）
// | 商家上传工厂/产品/教程图，店铺首页展示；复用 staff 绑定解析 mer_id
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MerchantGalleryRepository
{
    const TABLE = 'meishida_merchant_gallery';
    const TYPES = ['factory', 'product', 'tutorial'];

    private function merId(int $uid): int
    {
        $staff = app()->make(MerchantExtRepository::class)->staffOf($uid, false);
        $merId = (int)($staff['mer_id'] ?? 0);
        if ($merId <= 0) throw new ValidateException('请先绑定品牌');
        return $merId;
    }

    /** 商家图集列表 */
    public function mine(int $uid): array
    {
        $merId = $this->merId($uid);
        $list = Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0)
            ->order('sort DESC, gallery_id DESC')->select()->toArray();
        return ['list' => $list, 'mer_id' => $merId];
    }

    /** 新增/更新一张图 */
    public function save(int $uid, array $data): array
    {
        $merId = $this->merId($uid);
        $image = trim((string)($data['image'] ?? ''));
        if ($image === '') throw new ValidateException('请上传图片');
        if (strlen($image) > 255) throw new ValidateException('图片地址过长');
        $type = (string)($data['type'] ?? 'factory');
        if (!in_array($type, self::TYPES, true)) $type = 'factory';
        $title = mb_substr(trim((string)($data['title'] ?? '')), 0, 50);
        $id = (int)($data['gallery_id'] ?? 0);
        $now = date('Y-m-d H:i:s');

        if ($id > 0) {
            $exists = Db::name(self::TABLE)->where('gallery_id', $id)
                ->where('mer_id', $merId)->where('is_del', 0)->find();
            if (!$exists) throw new ValidateException('图片不存在');
            Db::name(self::TABLE)->where('gallery_id', $id)->update([
                'image' => $image, 'title' => $title, 'type' => $type, 'update_time' => $now,
            ]);
            return ['gallery_id' => $id, 'updated' => true];
        }

        $count = (int)Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0)->count();
        if ($count >= 30) throw new ValidateException('图集最多 30 张');
        $newId = (int)Db::name(self::TABLE)->insertGetId([
            'mer_id' => $merId, 'image' => $image, 'title' => $title, 'type' => $type,
            'sort' => 0, 'status' => 1, 'is_del' => 0,
            'create_time' => $now, 'update_time' => $now,
        ]);
        return ['gallery_id' => $newId, 'created' => true];
    }

    /** 删除（软删） */
    public function remove(int $uid, int $id): array
    {
        $merId = $this->merId($uid);
        $exists = Db::name(self::TABLE)->where('gallery_id', $id)
            ->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$exists) throw new ValidateException('图片不存在');
        Db::name(self::TABLE)->where('gallery_id', $id)->update([
            'is_del' => 1, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['gallery_id' => $id, 'deleted' => true];
    }

    /** 商户后台：图集列表（含停用） */
    public function listByMer(int $merId): array
    {
        if ($merId <= 0) throw new ValidateException('品牌参数错误');
        $list = Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0)
            ->order('sort DESC, gallery_id DESC')->select()->toArray();
        return ['list' => $list, 'mer_id' => $merId];
    }

    /** 商户后台：新增/更新（校验归属） */
    public function saveByMer(int $merId, array $data): array
    {
        if ($merId <= 0) throw new ValidateException('品牌参数错误');
        $image = trim((string)($data['image'] ?? ''));
        if ($image === '') throw new ValidateException('请上传图片');
        if (strlen($image) > 255) throw new ValidateException('图片地址过长');
        $type = (string)($data['type'] ?? 'factory');
        if (!in_array($type, self::TYPES, true)) $type = 'factory';
        $title = mb_substr(trim((string)($data['title'] ?? '')), 0, 50);
        $id = (int)($data['gallery_id'] ?? 0);
        $now = date('Y-m-d H:i:s');

        if ($id > 0) {
            $exists = Db::name(self::TABLE)->where('gallery_id', $id)
                ->where('mer_id', $merId)->where('is_del', 0)->find();
            if (!$exists) throw new ValidateException('图片不存在');
            Db::name(self::TABLE)->where('gallery_id', $id)->update([
                'image' => $image, 'title' => $title, 'type' => $type,
                'sort' => (int)($data['sort'] ?? $exists['sort']),
                'status' => (int)($data['status'] ?? $exists['status']),
                'update_time' => $now,
            ]);
            return ['gallery_id' => $id, 'updated' => true];
        }

        $count = (int)Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', 0)->count();
        if ($count >= 30) throw new ValidateException('图集最多 30 张');
        $newId = (int)Db::name(self::TABLE)->insertGetId([
            'mer_id' => $merId, 'image' => $image, 'title' => $title, 'type' => $type,
            'sort' => (int)($data['sort'] ?? 0), 'status' => (int)($data['status'] ?? 1), 'is_del' => 0,
            'create_time' => $now, 'update_time' => $now,
        ]);
        return ['gallery_id' => $newId, 'created' => true];
    }

    /** 商户后台：软删除 */
    public function removeByMer(int $merId, int $id): array
    {
        $exists = Db::name(self::TABLE)->where('gallery_id', $id)
            ->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$exists) throw new ValidateException('图片不存在');
        Db::name(self::TABLE)->where('gallery_id', $id)->update([
            'is_del' => 1, 'update_time' => date('Y-m-d H:i:s'),
        ]);
        return ['gallery_id' => $id, 'deleted' => true];
    }

    /** 买家侧图集 */
    public function buyerList(int $merId): array
    {
        if ($merId < 0) throw new ValidateException('品牌参数错误');
        $list = Db::name(self::TABLE)->where('mer_id', $merId)
            ->where('status', 1)->where('is_del', 0)
            ->field('gallery_id,image,title,type')
            ->order('sort DESC, gallery_id DESC')->limit(30)->select()->toArray();
        return ['list' => $list];
    }
}
