<?php
// +----------------------------------------------------------------------
// | 每食达二开：行情周报期次仓库（D-792 周更后台）
// | 内容：期号/城市/周期/结论/来源/12 场景 JSON；草稿与发布分离
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\exception\ValidateException;

class MarketWeeklyRepository
{
    const TABLE = 'meishida_weekly_issue';

    public function latestPublished(): array
    {
        $row = Db::name(self::TABLE)->where('status', 1)
            ->order('issue_no desc, issue_id desc')->find();
        if (!$row) return ['has_data' => false, 'issue' => null];
        return ['has_data' => true, 'issue' => $this->format($row)];
    }

    public function adminList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::TABLE);
        $kw = trim((string)($where['keyword'] ?? ''));
        if ($kw !== '') {
            $query->where(function ($q) use ($kw) {
                $q->whereLike('city', '%' . $kw . '%')
                  ->whereOr('headline', 'like', '%' . $kw . '%');
            });
        }
        if (isset($where['status']) && $where['status'] !== '') {
            $query->where('status', (int)$where['status']);
        }
        $count = $query->count();
        $list = $query->order('issue_no desc, issue_id desc')
            ->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => array_map([$this, 'format'], $list)];
    }

    public function detail(int $id): array
    {
        $row = Db::name(self::TABLE)->where('issue_id', $id)->find();
        if (!$row) throw new ValidateException('期次不存在');
        return $this->format($row);
    }

    public function save(array $data): array
    {
        $id = (int)($data['issue_id'] ?? 0);
        $issueNo = (int)($data['issue_no'] ?? 0);
        $city = trim((string)($data['city'] ?? '南宁'));
        $start = trim((string)($data['start_date'] ?? ''));
        $end = trim((string)($data['end_date'] ?? ''));
        if ($issueNo <= 0) throw new ValidateException('期号必须大于 0');
        if ($city === '' || mb_strlen($city) > 64) throw new ValidateException('城市必填且不超过 64 字');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
            throw new ValidateException('周期日期格式应为 YYYY-MM-DD');
        }
        if ($start > $end) throw new ValidateException('开始日期不能晚于结束日期');
        $content = $data['content'] ?? null;
        if (!is_array($content) || !count($content)) throw new ValidateException('场景内容不能为空');
        $sources = $data['sources'] ?? [];
        if (!is_array($sources)) $sources = [];

        $status = (int)($data['status'] ?? 0) === 1 ? 1 : 0;
        $payload = [
            'issue_no' => $issueNo,
            'city' => $city,
            'start_date' => $start,
            'end_date' => $end,
            'headline' => mb_substr(trim((string)($data['headline'] ?? '')), 0, 128),
            'conclusion' => mb_substr(trim((string)($data['conclusion'] ?? '')), 0, 500),
            'sources_json' => json_encode(array_values($sources), JSON_UNESCAPED_UNICODE),
            'content_json' => json_encode(array_values($content), JSON_UNESCAPED_UNICODE),
            'status' => $status,
            'update_time' => date('Y-m-d H:i:s'),
        ];
        if ($status === 1) $payload['publish_time'] = date('Y-m-d H:i:s');

        if ($id > 0) {
            $exists = Db::name(self::TABLE)->where('issue_id', $id)->find();
            if (!$exists) throw new ValidateException('期次不存在');
            $dup = Db::name(self::TABLE)->where('issue_no', $issueNo)->where('city', $city)
                ->where('issue_id', '<>', $id)->find();
            if ($dup) throw new ValidateException('同期号同城市已存在');
            Db::name(self::TABLE)->where('issue_id', $id)->update($payload);
        } else {
            $dup = Db::name(self::TABLE)->where('issue_no', $issueNo)->where('city', $city)->find();
            if ($dup) throw new ValidateException('同期号同城市已存在');
            $payload['create_time'] = date('Y-m-d H:i:s');
            $id = (int)Db::name(self::TABLE)->insertGetId($payload);
        }
        return ['issue_id' => $id];
    }

    public function publish(int $id, int $status): array
    {
        $row = Db::name(self::TABLE)->where('issue_id', $id)->find();
        if (!$row) throw new ValidateException('期次不存在');
        $status = $status === 1 ? 1 : 0;
        $update = ['status' => $status, 'update_time' => date('Y-m-d H:i:s')];
        if ($status === 1) $update['publish_time'] = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('issue_id', $id)->update($update);
        return ['issue_id' => $id, 'status' => $status];
    }

    public function remove(int $id): array
    {
        if ($id <= 0) throw new ValidateException('期次不存在');
        Db::name(self::TABLE)->where('issue_id', $id)->delete();
        return ['issue_id' => $id];
    }

    private function format(array $row): array
    {
        $content = json_decode((string)($row['content_json'] ?? '[]'), true);
        $sources = json_decode((string)($row['sources_json'] ?? '[]'), true);
        return [
            'issue_id' => (int)$row['issue_id'],
            'issue_no' => (int)$row['issue_no'],
            'city' => (string)$row['city'],
            'start_date' => (string)$row['start_date'],
            'end_date' => (string)$row['end_date'],
            'headline' => (string)$row['headline'],
            'conclusion' => (string)$row['conclusion'],
            'sources' => is_array($sources) ? $sources : [],
            'content' => is_array($content) ? $content : [],
            'status' => (int)$row['status'],
            'publish_time' => $row['publish_time'],
            'update_time' => $row['update_time'],
        ];
    }
}
