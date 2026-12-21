<?php
// +----------------------------------------------------------------------
// | 每食达二开：广告位（D-546 / J3）
// | 位置 + 排期 + 权重；素材只允许 HTTPS；不接第三方广告 SDK
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class AdRepository
{
    const TABLE = 'meishida_ad';
    const POSITIONS = ['splash', 'home_banner', 'cate', 'cate_banner', 'promo_banner'];
    const LINKS = ['none', 'product', 'topic', 'page'];

    public function adminList(array $params): array
    {
        $query = Db::name(self::TABLE)->where('is_del', 0);
        if (!empty($params['position'])) {
            $this->assertPosition((string)$params['position']);
            $query->where('position', (string)$params['position']);
        }
        if (isset($params['status']) && $params['status'] !== '') $query->where('status', (int)$params['status']);
        $rows = $query->order('position ASC, sort DESC, ad_id DESC')->select()->toArray();
        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->format($r);
        }
        return ['list' => $list, 'count' => count($list)];
    }

    public function save(array $data): array
    {
        $id = (int)($data['ad_id'] ?? 0);
        $position = (string)($data['position'] ?? 'home_banner');
        $this->assertPosition($position);
        $title = trim((string)($data['title'] ?? ''));
        $image = trim((string)($data['image'] ?? ''));
        $linkType = (string)($data['link_type'] ?? 'none');
        $linkValue = trim((string)($data['link_value'] ?? ''));
        $start = trim((string)($data['start_time'] ?? ''));
        $end = trim((string)($data['end_time'] ?? ''));
        $sort = (int)($data['sort'] ?? 0);
        $status = (int)($data['status'] ?? 1);

        if ($title === '') throw new ValidateException('请填写标题');
        if (mb_strlen($title) > 32) throw new ValidateException('标题不超过 32 字');
        if ($image === '' || !preg_match('#^https://#i', $image)) throw new ValidateException('素材必须是 HTTPS 地址');
        if (mb_strlen($image) > 255) throw new ValidateException('素材地址过长');
        if (!in_array($linkType, self::LINKS, true)) throw new ValidateException('跳转类型错误');
        if ($linkType !== 'none' && $linkValue === '') throw new ValidateException('请填写跳转目标');
        if (in_array($linkType, ['product', 'topic'], true) && !ctype_digit($linkValue)) throw new ValidateException('跳转目标必须是数字 ID');
        if ($linkType === 'page' && strpos($linkValue, '/pages/') !== 0) throw new ValidateException('页面路径必须以 /pages/ 开头');
        if ($start !== '' && strtotime($start) === false) throw new ValidateException('开始时间格式错误');
        if ($end !== '' && strtotime($end) === false) throw new ValidateException('结束时间格式错误');
        if ($start !== '' && $end !== '' && strtotime($start) > strtotime($end)) throw new ValidateException('开始时间不能晚于结束时间');
        if (!in_array($status, [0, 1], true)) $status = 1;

        $now = date('Y-m-d H:i:s');
        $payload = [
            'position' => $position, 'title' => $title, 'image' => $image,
            'link_type' => $linkType, 'link_value' => $linkValue,
            'start_time' => $start !== '' ? $start : null,
            'end_time' => $end !== '' ? $end : null,
            'sort' => $sort, 'status' => $status, 'update_time' => $now,
        ];
        if ($id > 0) {
            $row = Db::name(self::TABLE)->where('ad_id', $id)->where('is_del', 0)->find();
            if (!$row) throw new ValidateException('广告不存在');
            Db::name(self::TABLE)->where('ad_id', $id)->update($payload);
            return ['ad_id' => $id, 'updated' => true];
        }
        $payload['is_del'] = 0;
        $payload['create_time'] = $now;
        $id = (int)Db::name(self::TABLE)->insertGetId($payload);
        return ['ad_id' => $id, 'created' => true];
    }

    public function toggle(int $id, int $status): array
    {
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态错误');
        $row = Db::name(self::TABLE)->where('ad_id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('广告不存在');
        Db::name(self::TABLE)->where('ad_id', $id)->update(['status' => $status, 'update_time' => date('Y-m-d H:i:s')]);
        return ['ad_id' => $id, 'status' => $status];
    }

    public function delete(int $id): array
    {
        $row = Db::name(self::TABLE)->where('ad_id', $id)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('广告不存在');
        Db::name(self::TABLE)->where('ad_id', $id)->update(['is_del' => 1, 'update_time' => date('Y-m-d H:i:s')]);
        return ['ad_id' => $id, 'deleted' => true];
    }

    public function publicList(string $position): array
    {
        $this->assertPosition($position);
        $now = date('Y-m-d H:i:s');
        $rows = Db::name(self::TABLE)->where('is_del', 0)->where('status', 1)->where('position', $position)
            ->where(function ($q) use ($now) {
                $q->whereNull('start_time')->whereOr('start_time', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('end_time')->whereOr('end_time', '>=', $now);
            })
            ->order('sort DESC, ad_id ASC')->limit(10)->select()->toArray();
        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'ad_id' => (int)$r['ad_id'],
                'position' => $r['position'],
                'title' => $r['title'],
                'image' => $r['image'],
                'link_type' => $r['link_type'],
                'link_value' => $r['link_value'],
                'sort' => (int)$r['sort'],
            ];
        }
        return ['list' => $list];
    }

    public function track(int $adId, string $type): array
    {
        if (!in_array($type, ['exposure', 'click'], true)) throw new ValidateException('统计类型错误');
        $row = Db::name(self::TABLE)->where('ad_id', $adId)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('广告不存在');
        $field = $type === 'click' ? 'click_count' : 'exposure_count';
        Db::name(self::TABLE)->where('ad_id', $adId)->inc($field)->update();
        return ['ad_id' => $adId, 'type' => $type];
    }

    private function format(array $r): array
    {
        $now = time();
        $start = $r['start_time'] ? strtotime($r['start_time']) : 0;
        $end = $r['end_time'] ? strtotime($r['end_time']) : 0;
        $state = '投放中';
        if ((int)$r['status'] !== 1) $state = '已下架';
        elseif ($start && $start > $now) $state = '未开始';
        elseif ($end && $end < $now) $state = '已结束';
        return [
            'ad_id' => (int)$r['ad_id'],
            'position' => $r['position'],
            'title' => $r['title'],
            'image' => $r['image'],
            'link_type' => $r['link_type'],
            'link_value' => $r['link_value'],
            'start_time' => $r['start_time'] ?: '',
            'end_time' => $r['end_time'] ?: '',
            'sort' => (int)$r['sort'],
            'status' => (int)$r['status'],
            'state_text' => $state,
            'exposure_count' => (int)$r['exposure_count'],
            'click_count' => (int)$r['click_count'],
            'create_time' => $r['create_time'] ?: '',
        ];
    }

    private function assertPosition(string $position): void
    {
        if (!in_array($position, self::POSITIONS, true)) throw new ValidateException('广告位置错误');
    }
}
