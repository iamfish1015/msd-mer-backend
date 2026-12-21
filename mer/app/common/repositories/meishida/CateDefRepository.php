<?php
// +----------------------------------------------------------------------
// | 每食达 P0-E：商品分类体系 v3 数据仓储（一/二级 + 兜底层）
// | 表：msd_cate_def（Db::name 自动拼 DB_PREFIX，默认 eb_msd_cate_def）
// | 职责：唯一读写分类定义的仓储，C 端 tree/map/classify 与后台管理共用
// | 说明：不新增 Service；AI 判定入口在 MeishidaAiService（P1 留位，见 classifyByKeywords）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;

class CateDefRepository
{
    const TABLE = 'msd_cate_def';
    const MAP_TABLE = 'msd_cate_migrate_map';

    /** C 端分类树缓存（5 分钟；后台写操作后 flush 立即失效） */
    const CACHE_KEY = 'msd_cate_tree_v3';
    const CACHE_TTL = 300;
    /** 迁移映射缓存（60 秒） */
    const CACHE_KEY_MAP = 'msd_cate_map_v3';
    const CACHE_TTL_MAP = 60;

    /** 兜底分类：99 不进导航，9901 承接低置信/未命中 */
    const FALLBACK_L1 = '99';
    const FALLBACK_L2 = '9901';

    /** 导航分组（组序固定 A→B→C，兜底组 Z 仅后台可见） */
    const GROUPS = ['A' => '水产肉禽', 'B' => '加工食品', 'C' => '食材'];
    const GROUP_FALLBACK = 'Z';

    // ------------------------------------------------------------------
    // C 端
    // ------------------------------------------------------------------

    /**
     * C 端导航树：仅启用 + is_nav=1（99 双保险剔除），二级跟随父级。
     * 输出 {version,cached,groups[{key,name,list[]}],count{l1,l2}}；不下发 keywords/synonyms/ai_hint。
     */
    public function tree(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached) && $cached) {
            $cached['cached'] = true;
            return $cached;
        }
        $rows = Db::table(self::TABLE)
            ->where('status', 1)
            ->field('code,parent_code,name,icon,tier,group_key,is_nav,sort')
            ->order('sort asc,code asc')
            ->select()->toArray();
        $data = $this->assemble($rows);
        Cache::set(self::CACHE_KEY, $data, self::CACHE_TTL);
        return $data;
    }

    /** 迁移期：旧 cate_id → 新分类映射（old_id>0 时只返回该条） */
    public function map(int $oldId = 0): array
    {
        $cached = Cache::get(self::CACHE_KEY_MAP);
        if (!is_array($cached) || !$cached) {
            $rows = Db::table(self::MAP_TABLE)->select()->toArray();
            $l2Names = Db::table(self::TABLE)->where('tier', 2)->column('name', 'code');
            $l1Names = Db::table(self::TABLE)->where('tier', 1)->column('name', 'code');
            $map = [];
            foreach ($rows as $row) {
                $l2 = (string)$row['new_code'];
                $l1 = mb_strlen($l2) >= 2 ? mb_substr($l2, 0, 2) : '';
                $map[(string)$row['old_category_id']] = [
                    'old_name' => (string)$row['old_name'],
                    'l1' => $l1,
                    'l1_name' => (string)($l1Names[$l1] ?? ''),
                    'l2' => $l2,
                    'l2_name' => (string)($l2Names[$l2] ?? ''),
                    'migrated' => (int)$row['migrated'],
                ];
            }
            $cached = ['version' => 'v3', 'map' => $map];
            Cache::set(self::CACHE_KEY_MAP, $cached, self::CACHE_TTL_MAP);
        }
        $map = $cached['map'];
        if ($oldId > 0) {
            $key = (string)$oldId;
            $map = isset($map[$key]) ? [$key => $map[$key]] : [];
        }
        return ['version' => $cached['version'], 'map' => $map ?: new \stdClass()];
    }

    /**
     * 关键词规则判定（P0 唯一打分依据）。
     * 候选 = 全量启用二级（含兜底 9901，不受 is_nav 过滤）；阈值 0.6，命中不足落 99/9901。
     * 返回 {l1,l1_name,l2,l2_name,confidence,source,need_confirm,fallback,reason,alternatives[]}
     * AI 留位见 CateController::classify（复用 MeishidaAiService，本方法不联网）。
     */
    public function classifyByKeywords(string $title, string $desc = ''): array
    {
        $text = $this->normalizeText($title . ' ' . $desc);
        $defs = Db::table(self::TABLE)
            ->where('status', 1)
            ->field('code,parent_code,name,tier,keywords,synonyms')
            ->order('sort asc,code asc')
            ->select()->toArray();

        $l1Names = [];
        $candidates = [];
        foreach ($defs as $row) {
            if ((int)$row['tier'] === 1) {
                continue;
            }
            $candidates[(string)$row['code']] = $row;
        }
        // 一级名称单独取全量（含停用），避免候选二级的父级被停用时丢名
        $l1Names = Db::table(self::TABLE)->where('tier', 1)->column('name', 'code');

        $scored = [];
        foreach ($candidates as $code => $row) {
            $keywords = $this->splitKeywords((string)($row['keywords'] ?? ''), (string)($row['synonyms'] ?? ''));
            if (!$keywords) continue;
            $hit = [];
            foreach ($keywords as $kw) {
                if (mb_strpos($text, $kw) !== false) $hit[] = $kw;
            }
            if (!$hit) continue;
            $maxLen = 0;
            foreach ($hit as $kw) {
                $len = mb_strlen($kw);
                if ($len > $maxLen) $maxLen = $len;
            }
            $sKw = min(1, count($hit) / 3) * 0.6;
            $sLen = min(1, $maxLen / 4) * 0.2;
            $sName = ((string)$row['name'] !== '' && mb_strpos($text, (string)$row['name']) !== false) ? 0.2 : 0;
            $scored[] = [
                'code' => (string)$code,
                'parent_code' => (string)$row['parent_code'],
                'name' => (string)$row['name'],
                'score' => round(min(1, $sKw + $sLen + $sName), 2),
                'hits' => $hit,
            ];
        }

        // 按 score 降序，同分按 code 升序（稳定输出）
        usort($scored, function ($a, $b) {
            if ($a['score'] === $b['score']) return strcmp($a['code'], $b['code']);
            return $a['score'] < $b['score'] ? 1 : -1;
        });

        $top1 = $scored[0] ?? null;
        $top2 = $scored[1] ?? null;
        if ($top1 && $top1['score'] >= 0.6) {
            $needConfirm = !($top2 === null || ($top1['score'] - $top2['score']) >= 0.15);
            $reason = '标题命中关键词「' . $top1['hits'][0] . '」';
            if ($needConfirm) {
                $reason .= '；同时命中「' . $top2['name'] . '」，分差不足 0.15，建议人工确认';
            }
            return $this->buildResult($top1, $l1Names, $scored, $needConfirm, false, $reason);
        }

        return $this->buildFallbackResult();
    }

    // ------------------------------------------------------------------
    // 后台
    // ------------------------------------------------------------------

    /** 后台全树（含停用/兜底）；$status 传 0/1 时按状态过滤，命中二级会保留其父级 */
    public function adminTree($status = null): array
    {
        $fields = 'code,parent_code,name,icon,tier,group_key,sort,status,is_nav,keywords,synonyms,ai_hint,update_time';
        $rows = Db::table(self::TABLE)->field($fields)->order('sort asc,code asc')->select()->toArray();
        $filter = ($status === 0 || $status === 1) ? (int)$status : null;
        if ($filter !== null) {
            $keep = [];
            foreach ($rows as $row) {
                if ((int)$row['status'] === $filter) $keep[(string)$row['code']] = true;
            }
            foreach ($rows as $row) {
                if ((int)$row['tier'] === 2 && isset($keep[(string)$row['code']])) {
                    $keep[(string)$row['parent_code']] = true;
                }
            }
            $rows = array_values(array_filter($rows, function ($row) use ($keep) {
                return isset($keep[(string)$row['code']]);
            }));
        }

        $nodes = [];
        $childIndex = [];
        $rootCodes = [];
        foreach ($rows as $row) {
            $code = (string)$row['code'];
            $nodes[$code] = [
                'code' => $code,
                'parent_code' => (string)$row['parent_code'],
                'name' => (string)$row['name'],
                'icon' => (string)($row['icon'] ?? ''),
                'tier' => (int)$row['tier'],
                'group_key' => (string)$row['group_key'],
                'sort' => (int)$row['sort'],
                'status' => (int)$row['status'],
                'is_nav' => (int)$row['is_nav'],
                'keywords' => (string)($row['keywords'] ?? ''),
                'synonyms' => (string)($row['synonyms'] ?? ''),
                'ai_hint' => (string)($row['ai_hint'] ?? ''),
                'update_time' => (string)($row['update_time'] ?? ''),
                'children' => [],
            ];
        }
        foreach ($nodes as $code => $node) {
            $parent = $node['parent_code'];
            if ($parent !== '' && isset($nodes[$parent]) && (int)$nodes[$parent]['tier'] === 1) {
                $childIndex[$parent][] = $code;
            } else {
                $rootCodes[] = $code;
            }
        }

        $buckets = [];
        foreach ($rootCodes as $code) {
            $groupKey = $nodes[$code]['group_key'];
            if ($groupKey === '') $groupKey = self::GROUP_FALLBACK;
            $buckets[$groupKey][] = $this->buildNode($code, $nodes, $childIndex);
        }

        $groupOrder = array_keys(self::GROUPS);
        $groupOrder[] = self::GROUP_FALLBACK;
        $groups = [];
        foreach ($groupOrder as $key) {
            if (empty($buckets[$key])) continue;
            $groups[] = ['key' => $key, 'name' => $this->groupName($key), 'list' => $buckets[$key]];
            unset($buckets[$key]);
        }
        foreach ($buckets as $key => $list) { // 未知分组排最后
            $groups[] = ['key' => (string)$key, 'name' => (string)$key, 'list' => $list];
        }

        $l1 = 0;
        $l2 = 0;
        foreach ($groups as $group) {
            foreach ($group['list'] as $node) {
                $l1++;
                $l2 += count($node['children']);
            }
        }
        return [
            'version' => 'v3',
            'groups' => $groups,
            'count' => ['l1' => $l1, 'l2' => $l2],
            'total' => $l1 + $l2,
        ];
    }

    /**
     * 新增/编辑分类定义（code 为业务主键，永不复用；编辑禁改 code/tier）。
     * 返回 {code, created}。
     */
    public function save(array $data): array
    {
        $code = trim((string)($data['code'] ?? ''));
        if ($code === '') throw new ValidateException('请填写分类编码');
        $exists = Db::table(self::TABLE)->where('code', $code)->find();
        $created = !$exists;

        $parentCode = trim((string)($data['parent_code'] ?? ''));
        if (!$created && $parentCode === '') $parentCode = (string)$exists['parent_code'];
        $tier = $parentCode === '' ? 1 : 2;
        if (!$created && $tier !== (int)$exists['tier']) {
            throw new ValidateException('分类编码已存在，编辑不可变更层级（一级/二级）');
        }

        $parent = null;
        if ($tier === 2) {
            $parent = Db::table(self::TABLE)->where('code', $parentCode)->find();
            if (!$parent) throw new ValidateException('上级分类不存在');
            if ((int)$parent['tier'] !== 1) throw new ValidateException('只支持两级分类，二级下不可再建子级');
        }

        // 编码规则：一级 2 位、二级 4 位且以父编码开头
        if ($tier === 1) {
            if (!preg_match('/^[1-9][0-9]$/', $code)) throw new ValidateException('一级分类编码必须为 2 位数字（10-99）');
        } else {
            if (!preg_match('/^[0-9]{4}$/', $code)) throw new ValidateException('二级分类编码必须为 4 位数字（如 1101）');
            if (strpos($code, $parentCode) !== 0) {
                throw new ValidateException('二级分类编码必须以父级编码「' . $parentCode . '」开头');
            }
        }

        // 名称：必填 ≤32，同层级（同 parent_code）唯一
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 32) throw new ValidateException('分类名称必填且不超过 32 字');
        $dup = Db::table(self::TABLE)->where('parent_code', $parentCode)->where('name', $name);
        if (!$created) $dup->where('code', '<>', $code);
        if ($dup->find()) throw new ValidateException('同层级分类名称重复');

        // 分组：一级必填 A/B/C，兜底 99 固定 Z；二级继承父级
        if ($tier === 1) {
            if ($code === self::FALLBACK_L1) {
                $groupKey = self::GROUP_FALLBACK;
            } else {
                $groupKey = strtoupper(trim((string)($data['group_key'] ?? '')));
                if (!isset(self::GROUPS[$groupKey])) throw new ValidateException('一级分类分组只能是 A/B/C');
            }
        } else {
            $groupKey = (string)$parent['group_key'];
        }

        // 状态：启用二级时父级必须启用；is_nav 仅一级可改，兜底固定 0，二级继承父级
        $status = array_key_exists('status', $data)
            ? ((int)$data['status'] === 1 ? 1 : 0)
            : ($created ? 1 : (int)$exists['status']);
        if ($status === 1 && $tier === 2 && (int)$parent['status'] !== 1) {
            throw new ValidateException('上级分类已停用，请先启用上级');
        }
        if ($tier === 1) {
            $isNav = array_key_exists('is_nav', $data)
                ? ((int)$data['is_nav'] === 1 ? 1 : 0)
                : ($created ? 1 : (int)$exists['is_nav']);
            if ($code === self::FALLBACK_L1) $isNav = 0;
        } else {
            $isNav = (int)$parent['is_nav'];
        }

        // 关键词/同义词/提示：逗号分隔；新增二级必须 ≥3 个关键词（否则 AI 命中不了）
        $keywords = array_key_exists('keywords', $data)
            ? $this->cleanList((string)$data['keywords'])
            : ($created ? '' : (string)$exists['keywords']);
        $synonyms = array_key_exists('synonyms', $data)
            ? $this->cleanList((string)$data['synonyms'])
            : ($created ? '' : (string)$exists['synonyms']);
        $aiHint = array_key_exists('ai_hint', $data)
            ? mb_substr(trim((string)$data['ai_hint']), 0, 500)
            : ($created ? '' : (string)$exists['ai_hint']);
        // P0-B：分类图标 URL（七牛/本地均可，空串=无图标）；仅接受 http(s):// 或站内 / 开头
        $icon = array_key_exists('icon', $data)
            ? mb_substr(trim((string)$data['icon']), 0, 255)
            : ($created ? '' : (string)($exists['icon'] ?? ''));
        if ($icon !== '' && !preg_match('#^(https?://|/)#i', $icon)) {
            throw new ValidateException('图标地址必须以 http(s):// 或 / 开头');
        }
        if ($created && $tier === 2 && ($keywords === '' || count(explode(',', $keywords)) < 3)) {
            throw new ValidateException('新增二级分类必须填写至少 3 个关键词（逗号分隔）');
        }

        // 数量上限（设计 §4.2：一级 ≤15，二级 ≤8/一级）
        if ($created) {
            if ($tier === 1 && $code !== self::FALLBACK_L1) {
                $l1Count = Db::table(self::TABLE)->where('tier', 1)->where('code', '<>', self::FALLBACK_L1)->count();
                if ($l1Count >= 15) throw new ValidateException('一级分类上限 15 个，请先停用/复用现有分类');
            }
            if ($tier === 2) {
                $l2Count = Db::table(self::TABLE)->where('tier', 2)->where('parent_code', $parentCode)->count();
                if ($l2Count >= 8) throw new ValidateException('单个一级分类下二级上限 8 个');
            }
        }

        $sort = array_key_exists('sort', $data)
            ? (int)$data['sort']
            : ($created ? 100 : (int)$exists['sort']);
        $now = date('Y-m-d H:i:s');
        $row = [
            'parent_code' => $parentCode,
            'name' => $name,
            'icon' => $icon,
            'tier' => $tier,
            'group_key' => $groupKey,
            'sort' => $sort,
            'status' => $status,
            'is_nav' => $isNav,
            'keywords' => mb_substr($keywords, 0, 500),
            'synonyms' => mb_substr($synonyms, 0, 500),
            'ai_hint' => $aiHint,
            'update_time' => $now,
        ];
        if ($created) {
            $row['code'] = $code;
            $row['create_time'] = $now;
            Db::table(self::TABLE)->insert($row);
        } else {
            Db::table(self::TABLE)->where('code', $code)->update($row);
        }
        $this->flush();
        return ['code' => $code, 'created' => $created];
    }

    /** 启用/停用：停用一级=整组 C 端不返回（不批量改二级） */
    public function setStatus(string $code, int $status): array
    {
        if (!in_array($status, [0, 1], true)) throw new ValidateException('状态不合法');
        $exists = Db::table(self::TABLE)->where('code', $code)->find();
        if (!$exists) throw new ValidateException('分类不存在');
        if ($status === 1 && (int)$exists['tier'] === 2) {
            $parent = Db::table(self::TABLE)->where('code', (string)$exists['parent_code'])->find();
            if ($parent && (int)$parent['status'] !== 1) throw new ValidateException('上级分类已停用，请先启用上级');
        }
        Db::table(self::TABLE)->where('code', $code)->update([
            'status' => $status,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        $this->flush();
        return ['code' => $code, 'status' => $status];
    }

    /** 批量排序（≤100 条，整体事务） */
    public function batchSort(array $items): int
    {
        if (!$items) throw new ValidateException('请提供排序数据');
        if (count($items) > 100) throw new ValidateException('单次最多更新 100 条排序');
        $codes = [];
        foreach ($items as $item) {
            $code = trim((string)($item['code'] ?? ''));
            if ($code === '') throw new ValidateException('排序数据缺少 code');
            $codes[$code] = (int)($item['sort'] ?? 0);
        }
        $exists = Db::table(self::TABLE)->whereIn('code', array_keys($codes))->column('code');
        $missing = array_diff(array_keys($codes), $exists);
        if ($missing) throw new ValidateException('分类不存在：' . implode(',', $missing));
        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($codes, $now) {
            foreach ($codes as $code => $sort) {
                Db::table(self::TABLE)->where('code', $code)->update(['sort' => $sort, 'update_time' => $now]);
            }
        });
        $this->flush();
        return count($codes);
    }

    /**
     * CSV 导入：按 code upsert，只允许改 name/sort/status/is_nav/keywords/synonyms/ai_hint。
     * 任一行失败整体回滚，异常信息带行号；返回 {created,updated,skipped:[{line,reason}]}（skipped=内容无变化的行）。
     * 入参 $rows 每行含表头键 + __line（CSV 物理行号）。
     */
    public function importRows(array $rows): array
    {
        $rows = array_values($rows);
        if (!$rows) throw new ValidateException('CSV 无有效数据行');
        if (count($rows) > 200) throw new ValidateException('单次最多导入 200 行');

        $created = 0;
        $updated = 0;
        $skipped = [];
        $line = 0;
        try {
            Db::transaction(function () use ($rows, &$created, &$updated, &$skipped, &$line) {
                foreach ($rows as $row) {
                    $line = (int)($row['__line'] ?? 0);
                    $code = trim((string)($row['code'] ?? ''));
                    if ($code === '') throw new ValidateException('code 为空');
                    $exists = Db::table(self::TABLE)->where('code', $code)->find();

                    // 导入只接受这 7 个可改字段（tier/parent_code 禁改；group_key 仅新增一级时使用）
                    $editableFields = ['name', 'sort', 'status', 'is_nav', 'keywords', 'synonyms', 'ai_hint'];
                    $csvParent = array_key_exists('parent_code', $row) ? trim((string)$row['parent_code']) : '';
                    $csvGroup = array_key_exists('group_key', $row) ? strtoupper(trim((string)$row['group_key'])) : '';
                    $payload = ['code' => $code];
                    foreach ($editableFields as $field) {
                        if (!array_key_exists($field, $row)) continue;
                        $value = trim((string)$row[$field]);
                        if ($value === '') continue;
                        // keywords/synonyms 允许 CSV 用竖线分隔，入库统一还原为逗号
                        if ($field === 'keywords' || $field === 'synonyms') {
                            $value = str_replace(['|', '｜'], ',', $value);
                        }
                        $payload[$field] = $value;
                    }

                    if ($exists) {
                        $tier = (int)$exists['tier'];
                        if (isset($row['tier']) && trim((string)$row['tier']) !== '' && (int)$row['tier'] !== $tier) {
                            throw new ValidateException('禁止通过导入修改 tier（库中为 ' . $tier . '）');
                        }
                        if ($csvParent !== '' && $csvParent !== (string)$exists['parent_code']) {
                            throw new ValidateException('禁止通过导入修改 parent_code');
                        }
                        // 至少提供一个可更新字段，否则视为空行
                        $provided = false;
                        foreach ($editableFields as $field) {
                            if (array_key_exists($field, $payload)) {
                                $provided = true;
                                break;
                            }
                        }
                        if (!$provided) {
                            $skipped[] = ['line' => $line, 'reason' => '无可更新字段'];
                            continue;
                        }
                        // 部分列导入（如只批量改 keywords）：未提供的列沿用库中值，避免 save() 校验报缺失
                        foreach (['name', 'group_key', 'keywords', 'synonyms', 'ai_hint'] as $field) {
                            if (!isset($payload[$field])) $payload[$field] = (string)$exists[$field];
                        }
                        $payload['parent_code'] = (string)$exists['parent_code'];
                        if ($this->isNoop($exists, $payload)) {
                            $skipped[] = ['line' => $line, 'reason' => '内容无变化'];
                            continue;
                        }
                    } else {
                        if (!isset($payload['name']) || $payload['name'] === '') {
                            throw new ValidateException('新增分类缺少 name');
                        }
                        $payload['parent_code'] = $csvParent;
                        if ($csvParent !== '') {
                            // 新增二级：分组继承父级，CSV 里的 group_key 忽略
                        } elseif ($csvGroup === '') {
                            throw new ValidateException('新增一级分类必须填 group_key（A/B/C）');
                        } else {
                            $payload['group_key'] = $csvGroup;
                        }
                    }

                    $result = $this->save($payload);
                    if (!empty($result['created'])) {
                        $created++;
                    } else {
                        $updated++;
                    }
                }
            });
        } catch (\Throwable $e) {
            throw new ValidateException('第 ' . $line . ' 行：' . $e->getMessage() . '（已回滚，未写入任何数据）');
        }
        $this->flush();
        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }

    /** 清 C 端树/映射缓存（后台写操作后调用） */
    public function flush(): void
    {
        Cache::delete(self::CACHE_KEY);
        Cache::delete(self::CACHE_KEY_MAP);
    }

    // ------------------------------------------------------------------
    // 内部方法
    // ------------------------------------------------------------------

    /** 组装 C 端树：一级 is_nav=1 且非 99；二级父级必须在导航集合内 */
    private function assemble(array $rows): array
    {
        $l1 = [];
        $l2Rows = [];
        foreach ($rows as $row) {
            $tier = (int)$row['tier'];
            if ($tier === 1) {
                if ((int)$row['is_nav'] !== 1 || (string)$row['code'] === self::FALLBACK_L1) continue;
                $l1[(string)$row['code']] = [
                    'code' => (string)$row['code'],
                    'name' => (string)$row['name'],
                    'icon' => (string)($row['icon'] ?? ''),
                    'tier' => 1,
                    'sort' => (int)$row['sort'],
                    'is_nav' => 1,
                    'group_key' => (string)$row['group_key'],
                    'children' => [],
                ];
            } elseif ($tier === 2) {
                $l2Rows[] = $row;
            }
        }
        foreach ($l2Rows as $row) {
            $parent = (string)$row['parent_code'];
            if (!isset($l1[$parent])) continue; // 父级停用/不在导航 → 整组不返回
            $l1[$parent]['children'][] = [
                'code' => (string)$row['code'],
                'name' => (string)$row['name'],
                'icon' => (string)($row['icon'] ?? ''),
                'tier' => 2,
                'sort' => (int)$row['sort'],
                'is_nav' => (int)$row['is_nav'],
            ];
        }

        $buckets = [];
        foreach ($l1 as $node) {
            $groupKey = $node['group_key'];
            if ($groupKey === '') $groupKey = self::GROUP_FALLBACK;
            unset($node['group_key']);
            $buckets[$groupKey][] = $node;
        }
        $groups = [];
        foreach (self::GROUPS as $key => $name) { // 组序固定 A→B→C
            $groups[] = ['key' => $key, 'name' => $name, 'list' => $buckets[$key] ?? []];
            unset($buckets[$key]);
        }
        foreach ($buckets as $key => $list) { // 未知组最后
            $groups[] = ['key' => (string)$key, 'name' => $this->groupName((string)$key), 'list' => $list];
        }

        $countL1 = 0;
        $countL2 = 0;
        foreach ($groups as $group) {
            foreach ($group['list'] as $node) {
                $countL1++;
                $countL2 += count($node['children']);
            }
        }
        return [
            'version' => 'v3',
            'cached' => false,
            'groups' => $groups,
            'count' => ['l1' => $countL1, 'l2' => $countL2],
        ];
    }

    /** 递归挂 children（后台树，含停用/兜底） */
    private function buildNode(string $code, array $nodes, array $childIndex): array
    {
        $node = $nodes[$code];
        $children = [];
        foreach ($childIndex[$code] ?? [] as $childCode) {
            $children[] = $this->buildNode($childCode, $nodes, $childIndex);
        }
        $node['children'] = $children;
        $node['l2_count'] = count($children);
        return $node;
    }

    private function groupName(string $key): string
    {
        if (isset(self::GROUPS[$key])) return self::GROUPS[$key];
        if ($key === self::GROUP_FALLBACK) return '兜底（不进导航）';
        return $key;
    }

    /** 打分命中结果 */
    private function buildResult(array $top, array $l1Names, array $scored, bool $needConfirm, bool $fallback, string $reason): array
    {
        $l1 = (string)$top['parent_code'];
        $alternatives = [];
        foreach ($scored as $item) {
            if ($item['code'] === $top['code']) continue;
            $alternatives[] = ['l2' => $item['code'], 'confidence' => $item['score']];
            if (count($alternatives) >= 3) break;
        }
        return [
            'l1' => $l1,
            'l1_name' => (string)($l1Names[$l1] ?? ''),
            'l2' => (string)$top['code'],
            'l2_name' => (string)$top['name'],
            'confidence' => (float)$top['score'],
            'source' => 'keyword',
            'need_confirm' => $needConfirm,
            'fallback' => $fallback,
            'reason' => $reason,
            'alternatives' => $alternatives,
        ];
    }

    /** 兜底结果：99/9901（名称优先取库，库缺/停用则用设计默认名） */
    private function buildFallbackResult(): array
    {
        $l1 = Db::table(self::TABLE)->where('code', self::FALLBACK_L1)->find();
        $l2 = Db::table(self::TABLE)->where('code', self::FALLBACK_L2)->find();
        return [
            'l1' => self::FALLBACK_L1,
            'l1_name' => $l1 ? (string)$l1['name'] : '其他/待归类',
            'l2' => self::FALLBACK_L2,
            'l2_name' => $l2 ? (string)$l2['name'] : '待归类',
            'confidence' => 0.0,
            'source' => 'keyword',
            'need_confirm' => true,
            'fallback' => true,
            'reason' => '未命中任何关键词，落兜底待人工确认',
            'alternatives' => [],
        ];
    }

    /** 文本归一：全角→半角 + 去空白 + strtolower */
    private function normalizeText(string $text): string
    {
        $map = [
            '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4',
            '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
            'Ａ' => 'a', 'Ｂ' => 'b', 'Ｃ' => 'c', 'Ｄ' => 'd', 'Ｅ' => 'e', 'Ｆ' => 'f',
            'Ｇ' => 'g', 'Ｈ' => 'h', 'Ｉ' => 'i', 'Ｊ' => 'j', 'Ｋ' => 'k', 'Ｌ' => 'l',
            'Ｍ' => 'm', 'Ｎ' => 'n', 'Ｏ' => 'o', 'Ｐ' => 'p', 'Ｑ' => 'q', 'Ｒ' => 'r',
            'Ｓ' => 's', 'Ｔ' => 't', 'Ｕ' => 'u', 'Ｖ' => 'v', 'Ｗ' => 'w', 'Ｘ' => 'x',
            'Ｙ' => 'y', 'Ｚ' => 'z',
            'ａ' => 'a', 'ｂ' => 'b', 'ｃ' => 'c', 'ｄ' => 'd', 'ｅ' => 'e', 'ｆ' => 'f',
            'ｇ' => 'g', 'ｈ' => 'h', 'ｉ' => 'i', 'ｊ' => 'j', 'ｋ' => 'k', 'ｌ' => 'l',
            'ｍ' => 'm', 'ｎ' => 'n', 'ｏ' => 'o', 'ｐ' => 'p', 'ｑ' => 'q', 'ｒ' => 'r',
            'ｓ' => 's', 'ｔ' => 't', 'ｕ' => 'u', 'ｖ' => 'v', 'ｗ' => 'w', 'ｘ' => 'x',
            'ｙ' => 'y', 'ｚ' => 'z',
            '（' => '(', '）' => ')', '：' => ':', '，' => ',', '、' => ',', '；' => ';',
            '／' => '/', '－' => '-', '　' => ' ',
        ];
        $text = strtr($text, $map);
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[\s\x{3000}]+/u', '', $text);
        return is_string($text) ? $text : '';
    }

    /** 关键词/同义词切分（逗号/竖线/顿号/分号/空白） */
    private function splitKeywords(string $keywords, string $synonyms): array
    {
        $parts = preg_split('/[,，|｜、;；\s]+/u', $keywords . ',' . $synonyms) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '' || in_array($part, $out, true)) continue;
            $out[] = $part;
        }
        return $out;
    }

    /** 规范化逗号分隔列表（去空、去重、半角逗号） */
    private function cleanList(string $value): string
    {
        return implode(',', $this->splitKeywords($value, ''));
    }

    /** 导入时判断是否与库中内容完全一致（一致则计入 skipped，不写库） */
    private function isNoop(array $exists, array $payload): bool
    {
        $numericFields = ['sort', 'status', 'is_nav'];
        $listFields = ['keywords', 'synonyms'];
        $textFields = ['name', 'ai_hint'];
        $checked = false;
        foreach ($numericFields as $field) {
            if (!array_key_exists($field, $payload)) continue;
            $checked = true;
            if ((int)$payload[$field] !== (int)$exists[$field]) return false;
        }
        foreach ($listFields as $field) {
            if (!array_key_exists($field, $payload)) continue;
            $checked = true;
            if ($this->cleanList((string)$payload[$field]) !== $this->cleanList((string)$exists[$field])) return false;
        }
        foreach ($textFields as $field) {
            if (!array_key_exists($field, $payload)) continue;
            $checked = true;
            if ($field === 'ai_hint') {
                if (mb_substr(trim((string)$payload[$field]), 0, 500) !== (string)$exists[$field]) return false;
            } elseif (trim((string)$payload[$field]) !== (string)$exists[$field]) {
                return false;
            }
        }
        return $checked;
    }
}
