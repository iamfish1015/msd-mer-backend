<?php
// +----------------------------------------------------------------------
// | 每食达二开：G7 开屏/弹窗/专题（D-523）
// | 口径：
// |   1) 开屏每日首启、弹窗每日 1 次，频次由前端本地记录；
// |   2) 人群 all/new/level（member 预留）；
// |   3) 同类型多条按 priority desc 取第一条；
// |   4) 专题商品只存 ID，渲染时取在售商品，返回价格但不返回成本/档位价。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\repositories\meishida\BuyerLevelRepository;
use think\exception\ValidateException;
use think\facade\Db;

class MeishidaPromoRepository
{
    const POPUP = 'meishida_promo_popup';
    const TOPIC = 'meishida_promo_topic';

    const POPUP_TYPES = ['splash', 'popup'];
    const AUDIENCES = ['all', 'new', 'level', 'member'];
    const LINK_TYPES = ['none', 'page', 'topic', 'product', 'coupon'];
    const FREQUENCIES = ['once_day', 'once_launch'];
    const THEMES = ['stock', 'school', 'spring'];

    /**
     * 首页启动配置：开屏 + 弹窗 + 专题入口
     */
    public function boot(int $uid): array
    {
        $isNew = $this->isNewUser($uid);
        $level = $this->buyerLevel($uid);
        return [
            'splash' => $this->activePopup('splash', $isNew, $level),
            'popup' => $this->activePopup('popup', $isNew, $level),
            'topics' => $this->activeTopics(3),
        ];
    }

    /**
     * 专题详情 + 商品卡
     */
    public function topic(int $id): array
    {
        $topic = Db::name(self::TOPIC)->where('topic_id', $id)->where('status', 1)
            ->where(function ($q) {
                $now = date('Y-m-d H:i:s');
                $q->whereNull('start_time')->whereOr('start_time', '<=', $now);
            })
            ->where(function ($q) {
                $now = date('Y-m-d H:i:s');
                $q->whereNull('end_time')->whereOr('end_time', '>=', $now);
            })->find();
        if (!$topic) throw new ValidateException('专题不存在或已结束');

        $ids = array_values(array_filter(array_map('intval', explode(',', (string)$topic['product_ids']))));
        $ids = array_slice(array_unique($ids), 0, 20);
        $products = [];
        if ($ids) {
            $rows = Db::name('store_product')->whereIn('product_id', $ids)
                ->where('is_show', 1)->where('is_del', 0)
                ->field('product_id,store_name,image,price,ot_price,unit_name')
                ->select()->toArray();
            $map = array_column($rows, null, 'product_id');
            foreach ($ids as $pid) {
                if (!isset($map[$pid])) continue;
                $p = $map[$pid];
                $products[] = [
                    'product_id' => (int)$p['product_id'],
                    'store_name' => (string)$p['store_name'],
                    'image' => (string)$p['image'],
                    'price' => (string)$p['price'],
                    'ot_price' => (string)$p['ot_price'],
                    'unit_name' => (string)($p['unit_name'] ?: '件'),
                ];
            }
        }

        return [
            'topic_id' => (int)$topic['topic_id'],
            'title' => (string)$topic['title'],
            'subtitle' => (string)$topic['subtitle'],
            'theme' => (string)$topic['theme'],
            'banner' => (string)$topic['banner'],
            'products' => $products,
            'start_time' => $topic['start_time'],
            'end_time' => $topic['end_time'],
        ];
    }

    /**
     * 平台：弹窗列表
     */
    public function popupList(string $type, array $where, int $page, int $limit): array
    {
        $query = Db::name(self::POPUP)->where('type', $type);
        if (isset($where['status']) && $where['status'] !== '') $query->where('status', (int)$where['status']);
        $count = (clone $query)->count();
        $list = $query->order('priority desc,promo_id desc')->page($page, $limit)->select()->toArray();
        return compact('count', 'list');
    }

    /**
     * 平台：弹窗保存
     */
    public function savePopup(array $data): int
    {
        $type = trim((string)($data['type'] ?? '')) ?: 'popup';
        if (!in_array($type, self::POPUP_TYPES, true)) throw new ValidateException('类型不合法');
        $audience = trim((string)($data['audience'] ?? '')) ?: 'all';
        if (!in_array($audience, self::AUDIENCES, true)) throw new ValidateException('人群不合法');
        $linkType = trim((string)($data['link_type'] ?? '')) ?: 'none';
        if (!in_array($linkType, self::LINK_TYPES, true)) throw new ValidateException('链接类型不合法');
        $frequency = trim((string)($data['frequency'] ?? '')) ?: 'once_day';
        if (!in_array($frequency, self::FREQUENCIES, true)) throw new ValidateException('频次不合法');

        $id = (int)($data['promo_id'] ?? 0);
        $row = [
            'type' => $type,
            'title' => trim((string)($data['title'] ?? '')),
            'image' => trim((string)($data['image'] ?? '')),
            'link_type' => $linkType,
            'link_value' => trim((string)($data['link_value'] ?? '')),
            'audience' => $audience,
            'min_level' => max(0, min(4, (int)($data['min_level'] ?? 0))),
            'start_time' => $this->timeOrNull($data['start_time'] ?? null),
            'end_time' => $this->timeOrNull($data['end_time'] ?? null),
            'frequency' => $frequency,
            'priority' => (int)($data['priority'] ?? 0),
            'status' => isset($data['status']) && $data['status'] !== '' ? ((int)$data['status'] ? 1 : 0) : 1,
            'update_time' => date('Y-m-d H:i:s'),
        ];
        if ($row['title'] === '' || $row['image'] === '') throw new ValidateException('标题与图片不能为空');
        if ($row['start_time'] && $row['end_time'] && strtotime($row['end_time']) <= strtotime($row['start_time'])) {
            throw new ValidateException('结束时间必须晚于开始时间');
        }
        if ($id > 0) {
            $exists = Db::name(self::POPUP)->where('promo_id', $id)->find();
            if (!$exists) throw new ValidateException('配置不存在');
            Db::name(self::POPUP)->where('promo_id', $id)->update($row);
            return $id;
        }
        $row['create_time'] = date('Y-m-d H:i:s');
        return (int)Db::name(self::POPUP)->insertGetId($row);
    }

    public function togglePopup(int $id, int $status): void
    {
        $row = Db::name(self::POPUP)->where('promo_id', $id)->find();
        if (!$row) throw new ValidateException('配置不存在');
        Db::name(self::POPUP)->where('promo_id', $id)->update([
            'status' => $status ? 1 : 0,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 平台：专题列表
     */
    public function topicList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::TOPIC);
        if (isset($where['status']) && $where['status'] !== '') $query->where('status', (int)$where['status']);
        $count = (clone $query)->count();
        $list = $query->order('sort desc,topic_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $ids = array_filter(array_map('intval', explode(',', (string)$row['product_ids'])));
            $row['product_count'] = count($ids);
        }
        unset($row);
        return compact('count', 'list');
    }

    /**
     * 平台：专题保存
     */
    public function saveTopic(array $data): int
    {
        $theme = trim((string)($data['theme'] ?? '')) ?: 'stock';
        if (!in_array($theme, self::THEMES, true)) throw new ValidateException('专题主题不合法');
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($data['product_ids'] ?? ''))))));
        if (count($ids) > 20) throw new ValidateException('专题商品最多 20 个');
        if (count($ids) === 0) throw new ValidateException('请至少选择 1 个商品');

        $id = (int)($data['topic_id'] ?? 0);
        $row = [
            'title' => trim((string)($data['title'] ?? '')),
            'subtitle' => trim((string)($data['subtitle'] ?? '')),
            'theme' => $theme,
            'banner' => trim((string)($data['banner'] ?? '')),
            'product_ids' => implode(',', $ids),
            'sort' => (int)($data['sort'] ?? 0),
            'start_time' => $this->timeOrNull($data['start_time'] ?? null),
            'end_time' => $this->timeOrNull($data['end_time'] ?? null),
            'status' => isset($data['status']) && $data['status'] !== '' ? ((int)$data['status'] ? 1 : 0) : 1,
            'update_time' => date('Y-m-d H:i:s'),
        ];
        if ($row['title'] === '') throw new ValidateException('专题标题不能为空');
        if ($row['start_time'] && $row['end_time'] && strtotime($row['end_time']) <= strtotime($row['start_time'])) {
            throw new ValidateException('结束时间必须晚于开始时间');
        }
        if ($id > 0) {
            $exists = Db::name(self::TOPIC)->where('topic_id', $id)->find();
            if (!$exists) throw new ValidateException('专题不存在');
            Db::name(self::TOPIC)->where('topic_id', $id)->update($row);
            return $id;
        }
        $row['create_time'] = date('Y-m-d H:i:s');
        return (int)Db::name(self::TOPIC)->insertGetId($row);
    }

    public function toggleTopic(int $id, int $status): void
    {
        $row = Db::name(self::TOPIC)->where('topic_id', $id)->find();
        if (!$row) throw new ValidateException('专题不存在');
        Db::name(self::TOPIC)->where('topic_id', $id)->update([
            'status' => $status ? 1 : 0,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    // ---------------------------------------------------------------- helpers

    private function activePopup(string $type, bool $isNew, int $level): ?array
    {
        $now = date('Y-m-d H:i:s');
        $audiences = ['all'];
        if ($isNew) $audiences[] = 'new';
        $rows = Db::name(self::POPUP)->where('type', $type)->where('status', 1)
            ->where(function ($q) use ($audiences, $level) {
                $q->whereIn('audience', $audiences)
                    ->whereOr(function ($q2) use ($level) {
                        $q2->where('audience', 'level')->where('min_level', '<=', $level);
                    });
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('start_time')->whereOr('start_time', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('end_time')->whereOr('end_time', '>=', $now);
            })
            ->order('priority desc,promo_id desc')->limit(20)->select()->toArray();
        if (!$rows) return null;
        // 同优先级多条时随机取一条（多套素材轮换展示），不同优先级仍按最高优先级独占
        $top = (int)$rows[0]['priority'];
        $pool = array_values(array_filter($rows, function ($r) use ($top) {
            return (int)$r['priority'] === $top;
        }));
        $row = count($pool) > 1 ? $pool[array_rand($pool)] : $pool[0];
        return [
            'promo_id' => (int)$row['promo_id'],
            'type' => (string)$row['type'],
            'title' => (string)$row['title'],
            'image' => (string)$row['image'],
            'link_type' => (string)$row['link_type'],
            'link_value' => (string)$row['link_value'],
            'frequency' => (string)$row['frequency'],
            'priority' => (int)$row['priority'],
        ];
    }

    private function activeTopics(int $limit): array
    {
        $now = date('Y-m-d H:i:s');
        return Db::name(self::TOPIC)->where('status', 1)
            ->where(function ($q) use ($now) {
                $q->whereNull('start_time')->whereOr('start_time', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('end_time')->whereOr('end_time', '>=', $now);
            })
            ->order('sort desc,topic_id desc')->limit($limit)
            ->field('topic_id,title,subtitle,theme,banner,sort')->select()->toArray();
    }

    private function isNewUser(int $uid): bool
    {
        return Db::name('store_order')->where('uid', $uid)->where('paid', 1)
            ->where('is_del', 0)->where('status', '>=', 0)->count() === 0;
    }

    private function buyerLevel(int $uid): int
    {
        try {
            $info = app()->make(BuyerLevelRepository::class)->detail($uid);
            return (int)($info['level'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function timeOrNull($value): ?string
    {
        $value = trim((string)$value);
        if ($value === '') return null;
        $ts = strtotime($value);
        if ($ts === false) throw new ValidateException('时间格式不正确');
        return date('Y-m-d H:i:s', $ts);
    }
}
