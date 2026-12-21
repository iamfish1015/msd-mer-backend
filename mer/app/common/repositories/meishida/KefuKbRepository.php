<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 客服 AI 话术知识库（eb_meishida_kefu_kb）仓储
// +----------------------------------------------------------------------
// | P0 简化版：平台维护的「标准问题 / 标准答案 / 触发关键词 / 是否启用」。
// | 用途：AI 话术推荐的第一优先事实来源（运营可增删改；停用/删除后不再参与检索）。
// |
// | 纪律：
// |   · 本类只碰 eb_meishida_kefu_kb 一张表，不写会话/消息表；
// |   · 读取一律「未删除 + 已启用」，写操作软删（is_del=1），可在库里追溯；
// |   · 表未建（未部署）时抛异常，由上层降级为「AI 不可用」而不是 500。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class KefuKbRepository
{
    /** Db::name 会自动补 eb_ 前缀 */
    const TABLE = 'meishida_kefu_kb';

    /** 允许的分类（后台下拉；不在表内也能存，按「其他」展示，避免运营被卡住） */
    const CATEGORIES = ['常见问题', '发货时效', '退换售后', '发票', '运费', '资质批发价', '支付', '配送范围', '其他'];

    /** 问题/答案/关键词长度上限（与建表字段一致） */
    const QUESTION_MAX = 200;
    const ANSWER_MAX = 1000;
    const KEYWORDS_MAX = 255;

    /** @var string */
    private $table;

    public function __construct(?string $table = null)
    {
        $this->table = $table !== null && $table !== '' ? $table : self::TABLE;
    }

    /** 表是否存在（部署期探针用；业务不依赖） */
    public function tableExists(): bool
    {
        try {
            Db::name($this->table)->limit(1)->select()->toArray();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 后台列表（含停用；keyword 模糊问/答/关键词） */
    public function list(array $where, int $page, int $pageSize): array
    {
        $q = Db::name($this->table)->where('is_del', 0);
        $kw = trim((string)($where['keyword'] ?? ''));
        if ($kw !== '') {
            $q->where(function ($sub) use ($kw) {
                $sub->whereLike('question', '%' . $kw . '%')
                    ->whereOr('answer', 'like', '%' . $kw . '%')
                    ->whereOr('keywords', 'like', '%' . $kw . '%');
            });
        }
        if (isset($where['category']) && (string)$where['category'] !== '') {
            $q->where('category', (string)$where['category']);
        }
        if (isset($where['is_enabled']) && (string)$where['is_enabled'] !== '') {
            $q->where('is_enabled', (int)$where['is_enabled']);
        }
        $total = (int)(clone $q)->count();
        $rows = $q->order('sort asc,kb_id desc')->page($page, $pageSize)->select()->toArray();
        return ['list' => array_map([$this, 'shape'], $rows), 'total' => $total];
    }

    /** 全部启用项（一次取回后在内存里打分；P0 数据量小，避免 SQL 拼 LIKE） */
    public function enabled(): array
    {
        $rows = Db::name($this->table)->where('is_del', 0)->where('is_enabled', 1)
            ->order('sort asc,kb_id asc')->limit(500)->select()->toArray();
        return array_map([$this, 'shape'], $rows);
    }

    public function find(int $kbId): ?array
    {
        if ($kbId <= 0) return null;
        $row = Db::name($this->table)->where('kb_id', $kbId)->where('is_del', 0)->find();
        return $row ? $this->shape($row) : null;
    }

    /**
     * 新增/编辑（kb_id>0 且存在 = 编辑）。
     * @return int kb_id
     */
    public function save(array $d, int $adminId = 0): int
    {
        $question = $this->cut(trim((string)($d['question'] ?? '')), self::QUESTION_MAX);
        $answer = $this->cut(trim((string)($d['answer'] ?? '')), self::ANSWER_MAX);
        $keywords = $this->cut(trim((string)($d['keywords'] ?? '')), self::KEYWORDS_MAX);
        if ($question === '') throw new \InvalidArgumentException('请填写「标准问法」');
        if ($answer === '') throw new \InvalidArgumentException('请填写「标准答法」');
        if (mb_strlen($answer) < 2) throw new \InvalidArgumentException('标准答法至少 2 个字');

        $category = trim((string)($d['category'] ?? ''));
        if ($category === '') $category = '常见问题';

        $data = [
            'category' => $this->cut($category, 24),
            'question' => $question,
            'answer' => $answer,
            'keywords' => $keywords,
            'is_enabled' => (int)($d['is_enabled'] ?? 1) === 0 ? 0 : 1,
            'sort' => (int)($d['sort'] ?? 0),
            'update_time' => date('Y-m-d H:i:s'),
        ];
        $kbId = (int)($d['kb_id'] ?? 0);
        if ($kbId > 0) {
            $exists = Db::name($this->table)->where('kb_id', $kbId)->where('is_del', 0)->find();
            if (!$exists) throw new \InvalidArgumentException('话术不存在或已删除');
            Db::name($this->table)->where('kb_id', $kbId)->update($data);
            return $kbId;
        }
        $data['creator_id'] = $adminId;
        $data['create_time'] = date('Y-m-d H:i:s');
        $data['is_del'] = 0;
        return (int)Db::name($this->table)->insertGetId($data);
    }

    /** 软删（保留历史，便于追溯；列表不再出现） */
    public function remove(int $kbId, int $adminId = 0): bool
    {
        if ($kbId <= 0) return false;
        $n = Db::name($this->table)->where('kb_id', $kbId)->where('is_del', 0)
            ->update(['is_del' => 1, 'update_time' => date('Y-m-d H:i:s')]);
        return $n > 0;
    }

    // ==================================================================
    // 检索（按关键词 + 问法重合度打分）
    // ==================================================================

    /**
     * 按买家问题匹配知识库条目。
     * @return array<int,array{row:array,score:float}> score>0 才返回，按分降序
     */
    public function match(string $query, int $limit = 5): array
    {
        $q = mb_strtolower(trim($query));
        if ($q === '') return [];
        $rows = $this->enabled();
        if (!$rows) return [];

        $scored = [];
        foreach ($rows as $row) {
            $score = $this->score($q, $row);
            if ($score > 0) $scored[] = ['row' => $row, 'score' => $score];
        }
        usort($scored, function ($a, $b) {
            if ($a['score'] === $b['score']) return (int)$a['row']['kb_id'] - (int)$b['row']['kb_id'];
            return $a['score'] < $b['score'] ? 1 : -1;
        });
        return array_slice($scored, 0, max(1, $limit));
    }

    private function score(string $q, array $row): float
    {
        $score = 0.0;
        foreach ($this->splitKeywords((string)($row['keywords'] ?? '')) as $kw) {
            if (mb_strlen($kw) >= 2 && mb_strpos($q, $kw) !== false) {
                $score += 3.0;
                continue;
            }
            // 单字关键词（如「票」「价」）只在问句很短时才算，避免误命中
            if (mb_strlen($kw) === 1 && mb_strlen($q) <= 8 && mb_strpos($q, $kw) !== false) {
                $score += 1.0;
            }
        }
        // 问法重合：把标准问法拆 2 字词，命中越多分越高（封顶 2.5）
        $overlap = 0;
        $question = mb_strtolower((string)($row['question'] ?? ''));
        $qLen = mb_strlen($question);
        for ($i = 0; $i + 2 <= $qLen; $i++) {
            $gram = mb_substr($question, $i, 2);
            if (mb_strlen($gram) === 2 && mb_strpos($q, $gram) !== false) $overlap++;
        }
        $score += min(2.5, $overlap * 0.5);
        // 分类词直接出现在买家问题里（如「发票」「运费」）
        $category = (string)($row['category'] ?? '');
        if ($category !== '' && mb_strlen($category) >= 2 && mb_strpos($q, mb_substr($category, 0, 2)) !== false) {
            $score += 0.5;
        }
        return $score;
    }

    /** @return array<int,string> */
    private function splitKeywords(string $keywords): array
    {
        $parts = preg_split('/[,，、;；\s]+/u', (string)$keywords);
        $out = [];
        foreach ((array)$parts as $p) {
            $p = trim((string)$p);
            if ($p !== '') $out[mb_strtolower($p)] = true;
        }
        return array_keys($out);
    }

    /** 输出结构（后台列表/前端展示字段统一） */
    public function shape(array $row): array
    {
        return [
            'kb_id' => (int)($row['kb_id'] ?? 0),
            'category' => (string)($row['category'] ?? ''),
            'question' => (string)($row['question'] ?? ''),
            'answer' => (string)($row['answer'] ?? ''),
            'keywords' => (string)($row['keywords'] ?? ''),
            'is_enabled' => (int)($row['is_enabled'] ?? 1) === 1,
            'sort' => (int)($row['sort'] ?? 0),
            'create_time' => (string)($row['create_time'] ?? ''),
            'update_time' => (string)($row['update_time'] ?? ''),
        ];
    }

    private function cut(string $s, int $max): string
    {
        return mb_strlen($s) <= $max ? $s : mb_substr($s, 0, $max);
    }
}
