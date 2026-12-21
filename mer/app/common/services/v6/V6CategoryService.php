<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 商品分类管理（分类树 / 保存 / 删除）
// +----------------------------------------------------------------------
// |   GET  /v6/api/product/category/list
// |   POST /v6/api/product/category/save
// |   POST /v6/api/product/category/delete
// | 数据源：eb_store_category（平台目录 = mer_id=0；商品通过 eb_store_product.cate_id 引用）
// | 层级口径（与生产现有数据一致）：level 0 一级 / 1 二级 / 2 三级；path 形如 "/"、"/59/"、"/59/1/"
// | 删除校验（老板任务书）：
// |   有子分类      → 409 CATEGORY_HAS_CHILDREN（带 child_count）
// |   被商品引用    → 409 CATEGORY_IN_USE（带 product_count）
// |   都没有        → **软删除**（W2-1 起；原为硬删）
// | 写保障：V6WriteSupport::run（幂等）+ Db::transaction（事务）+ V6WriteSupport::audit（must=true 审计）
// | 只读引用：v6write 目录一行不改。
// +----------------------------------------------------------------------
// | 【W2-1 · 2026-12-19 分类软删与回收站】原「都没有 → 硬删除」改为软删除：
// |   · DDL：eb_store_category 增加 is_del / delete_time / delete_operator_id /
// |     delete_operator_name / delete_reason（install/w2_category_soft_delete.sql）
// |   · 状态机：is_del 0=正常 / 1=回收站（可恢复）/ 2=已彻底删除（墓碑，**不做物理 DELETE**）
// |   · 删除 = is_del=1 + is_show=0 + 删除人/时间/原因；所有业务查询一律过滤 is_del=0
// |   · 回收站：列表 / 恢复 / 彻底删除（彻底删除=红线，仅超管，复用 product.manage.purge 码）
// |   · 保留「有子分类 / 被商品引用」闸门：软删后也不允许 cate_id 指向已隐藏分类，
// |     宁可挡住也不让商品归类悬空（历史悬空数据由 01 文档体检 SQL 定位）
// |   · 老 /sys 分类删除入口同步改软删（防绕过软删直接硬删）
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\AuditCodes;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;

class V6CategoryService
{
    public const TABLE = 'store_category';

    /** 平台目录固定 mer_id（商品库分类；商户自有分类不走本接口） */
    public const PLATFORM_MER_ID = 0;

    /** 允许的最大层级（level 0/1/2 三级） */
    public const MAX_LEVEL = 2;

    /** 软删状态机（eb_store_category.is_del） */
    public const ST_NORMAL = 0;    // 正常
    public const ST_RECYCLE = 1;   // 回收站（软删，可恢复）
    public const ST_PURGED = 2;    // 已彻底删除（墓碑，不物理删，不可恢复）

    /** 删除原因长度（与商品安全删除同口径：≥4 字必填，≤200；落库列宽 255） */
    public const REASON_MIN = 4;
    public const REASON_MAX = 200;

    /** 回收站单次处理上限（与商品回收站同口径 ≤20） */
    public const BATCH_LIMIT = 20;

    public const ACT_SAVE = 'product.category.save';
    public const ACT_DELETE = 'product.category.delete';
    public const ACT_RESTORE = 'product.category.recycle.restore';
    public const ACT_PURGE = 'product.category.recycle.purge';

    public const OP_SAVE = 'product.category.save';
    public const OP_DELETE = 'product.category.delete';
    public const OP_RESTORE = 'product.category.recycle.restore';
    public const OP_PURGE = 'product.category.recycle.purge';

    // ==================================================================
    // 列表（树 + 平铺 + 商品引用数）
    // ==================================================================

    /**
     * @param array $params keyword / mer_id / is_show / pid
     * @return array{data:array,degraded:array}
     */
    public function lst(array $params): array
    {
        $degraded = [];
        $merId = (int)($params['mer_id'] ?? self::PLATFORM_MER_ID);
        if ($merId < 0) {
            $merId = self::PLATFORM_MER_ID;
        }
        $keyword = trim((string)($params['keyword'] ?? ''));

        $rows = [];
        try {
            // W2-1：一律只取 is_del=0（回收站/墓碑不进业务列表）
            $q = Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', self::ST_NORMAL);
            if ($keyword !== '') {
                $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], $keyword) . '%';
                $q->whereLike('cate_name', $kw);
            }
            if (isset($params['is_show']) && $params['is_show'] !== '' && $params['is_show'] !== null) {
                $q->where('is_show', (int)$params['is_show']);
            }
            if (isset($params['pid']) && $params['pid'] !== '' && $params['pid'] !== null) {
                $q->where('pid', (int)$params['pid']);
            }
            $rows = $q->field('store_category_id,pid,cate_name,path,sort,is_show,level,mer_id,is_del,create_time')
                ->order('level', 'asc')
                ->order('sort', 'asc')
                ->order('store_category_id', 'asc')
                ->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'product.category.source.unavailable';
            return ['data' => ['list' => [], 'tree' => [], 'total' => null], 'degraded' => $degraded];
        }

        $counts = $this->productCounts(array_map(static function ($r) {
            return (int)$r['store_category_id'];
        }, $rows), $degraded, true);

        $list = [];
        foreach ($rows as $r) {
            $cid = (int)$r['store_category_id'];
            $list[] = [
                'cate_id' => $cid,
                'id' => $cid,
                'pid' => (int)$r['pid'],
                'cate_name' => (string)$r['cate_name'],
                'name' => (string)$r['cate_name'],
                'path' => (string)$r['path'],
                'level' => (int)$r['level'],
                'sort' => (int)$r['sort'],
                'is_show' => (int)$r['is_show'],
                'mer_id' => (int)$r['mer_id'],
                'create_time' => (string)($r['create_time'] ?? '') ?: null,
                'product_count' => $counts[$cid] ?? null,
            ];
        }

        return [
            'data' => [
                'list' => $list,
                'tree' => $this->buildTree($list),
                'total' => count($list),
                'mer_id' => $merId,
                'recycle_total' => $this->recycleTotal($merId),
                'caliber' => [
                    'source' => 'eb_store_category（平台目录 mer_id=0）',
                    'level_rule' => 'level 0 一级 / 1 二级 / 2 三级；path 形如 /、/59/、/59/1/',
                    'product_count_rule' => 'cate_id 精确匹配 eb_store_product（is_del=0）条数；跨商户合计',
                    'missing' => 'product_count 取不到 → null，不写 0',
                    'soft_delete' => '列表只含 is_del=0；已删分类在回收站（/v6/api/product/category/recycle/list）',
                ],
            ],
            'degraded' => $degraded,
        ];
    }

    /** 回收站内分类数（取不到 → null，禁 0 兜底） */
    private function recycleTotal(int $merId): ?int
    {
        try {
            return (int)Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', self::ST_RECYCLE)->count();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 各分类下商品数（一次分组查询；失败 → 全 null + degraded）
     * @param bool $zeroWhenMissing true=查询成功但该分类无商品时补 0（列表/回收站的正确语义：
     *        查询成功就说明「确实没有商品」，null 只应表示「取不到」）
     */
    private function productCounts(array $cateIds, array &$degraded, bool $zeroWhenMissing = false): array
    {
        $cateIds = array_values(array_filter(array_map('intval', $cateIds)));
        if (!$cateIds) {
            return [];
        }
        $before = count($degraded);
        try {
            $rows = Db::name('store_product')
                ->whereIn('cate_id', $cateIds)
                ->where('is_del', 0)
                ->field('cate_id,COUNT(*) AS c')
                ->group('cate_id')
                ->select()->toArray();
            $out = [];
            foreach ($rows as $r) {
                $out[(int)$r['cate_id']] = (int)$r['c'];
            }
            if ($zeroWhenMissing && count($degraded) === $before) {
                foreach ($cateIds as $cid) {
                    if (!isset($out[$cid])) $out[$cid] = 0;
                }
            }
            return $out;
        } catch (\Throwable $e) {
            $degraded[] = 'product.category.product_count.unavailable';
            return [];
        }
    }

    /** 平铺 → 树（父不在结果集时提到顶层，不丢节点；递归构造，不用引用避免环） */
    private function buildTree(array $flat): array
    {
        $byParent = [];
        foreach ($flat as $one) {
            $one['children'] = [];
            $byParent[(int)$one['pid']][] = $one;
        }
        $ids = array_map(static function ($n) {
            return (int)$n['cate_id'];
        }, $flat);
        $ids = array_flip($ids);

        $build = function (int $pid) use (&$build, $byParent): array {
            $out = [];
            foreach ($byParent[$pid] ?? [] as $node) {
                $node['children'] = $build((int)$node['cate_id']);
                $out[] = $node;
            }
            return $out;
        };

        $roots = [];
        foreach ($byParent as $pid => $nodes) {
            if ($pid !== 0 && isset($ids[$pid])) {
                continue; // 有父节点的走递归，不重复挂到顶层
            }
            foreach ($nodes as $node) {
                $node['children'] = $build((int)$node['cate_id']);
                $roots[] = $node;
            }
        }
        return $roots;
    }

    // ==================================================================
    // 保存（新增 / 编辑）
    // ==================================================================

    /**
     * @param array $params cate_id(0=新增) / cate_name / pid / sort / is_show / mer_id
     * @return array{http:int,body:array,replayed:bool}
     */
    public function save(array $admin, int $adminId, array $params): array
    {
        $id = (int)($params['cate_id'] ?? ($params['id'] ?? 0));
        $name = trim((string)($params['cate_name'] ?? ($params['name'] ?? '')));
        $pid = (int)($params['pid'] ?? 0);
        $sort = (int)($params['sort'] ?? 0);
        $isShow = isset($params['is_show']) && $params['is_show'] !== '' && $params['is_show'] !== null
            ? ((int)$params['is_show'] === 0 ? 0 : 1)
            : 1;
        $merId = (int)($params['mer_id'] ?? self::PLATFORM_MER_ID);

        if ($name === '') {
            return $this->fail(400, 'PARAM_INVALID', '分类名称不能为空', ['field' => 'cate_name']);
        }
        $nameLen = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($nameLen > 100) {
            return $this->fail(400, 'PARAM_INVALID', '分类名称不超过 100 字', ['field' => 'cate_name']);
        }
        if ($pid < 0) {
            $pid = 0;
        }
        if ($merId < 0) {
            $merId = self::PLATFORM_MER_ID;
        }

        $idemParams = ['cate_id' => $id, 'cate_name' => $name, 'pid' => $pid, 'sort' => $sort, 'is_show' => $isShow, 'mer_id' => $merId];
        // 无客户端幂等键时注入一次性 nonce（避免历史失败被服务端指纹永久钉死，见 V6Idem）
        $idemParams = V6Idem::withNonceIfKeyless($idemParams);
        $meta = ['operator_type' => AuditCodes::OP_PLATFORM_ADMIN, 'operator_id' => $adminId, 'mer_id' => 0];

        return V6WriteSupport::run(self::ACT_SAVE, 'platform', $idemParams, $meta, function () use ($admin, $adminId, $id, $name, $pid, $sort, $isShow, $merId) {
            return $this->doSave($admin, $adminId, $id, $name, $pid, $sort, $isShow, $merId);
        });
    }

    private function doSave(array $admin, int $adminId, int $id, string $name, int $pid, int $sort, int $isShow, int $merId): array
    {
        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $auditOpt = array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_PLATFORM]);
        $auditMeta = ['domain' => 'product', 'module' => 'category'];

        $now = date('Y-m-d H:i:s');
        $existing = null;
        if ($id > 0) {
            $existing = Db::name(self::TABLE)->where('store_category_id', $id)->find();
            if (!$existing) {
                throw new V6WriteException(404, 'CATEGORY_NOT_FOUND', '分类不存在', ['cate_id' => $id]);
            }
            // W2-1：回收站/墓碑内的分类不可编辑（要么先恢复，要么保持原样）
            if ((int)($existing['is_del'] ?? 0) !== self::ST_NORMAL) {
                throw new V6WriteException(409, 'CATEGORY_IN_RECYCLE', '该分类已删除（在回收站），请先恢复后再编辑', [
                    'cate_id' => $id,
                    'is_del' => (int)$existing['is_del'],
                ]);
            }
            $merId = (int)$existing['mer_id'];
        }

        // 上级校验
        $parent = null;
        if ($pid > 0) {
            $parent = Db::name(self::TABLE)->where('store_category_id', $pid)
                ->where('mer_id', $merId)->where('is_del', self::ST_NORMAL)->find();
            if (!$parent) {
                throw new V6WriteException(404, 'CATEGORY_PARENT_NOT_FOUND', '上级分类不存在', ['field' => 'pid', 'pid' => $pid]);
            }
            if ((int)$parent['level'] >= self::MAX_LEVEL) {
                throw new V6WriteException(400, 'CATEGORY_DEPTH_EXCEEDED', '最多支持三级分类，该上级已是末级', [
                    'field' => 'pid',
                    'max_level' => self::MAX_LEVEL,
                ]);
            }
        }
        $level = $parent ? ((int)$parent['level'] + 1) : 0;

        // 移动环校验：新上级不能是自己或自己的子孙
        if ($existing && $pid > 0) {
            if ($pid === $id) {
                throw new V6WriteException(400, 'CATEGORY_CYCLE', '上级分类不能是自己', ['field' => 'pid']);
            }
            if (strpos((string)$parent['path'], (string)$existing['path'] . $id . '/') === 0) {
                throw new V6WriteException(400, 'CATEGORY_CYCLE', '上级分类不能是自己的子分类', ['field' => 'pid']);
            }
        }

        // 同层重名校验（W2-1：只与「未删除」的同层分类比，回收站里的同名不挡新建）
        $dup = Db::name(self::TABLE)
            ->where('mer_id', $merId)->where('pid', $pid)->where('cate_name', $name)
            ->where('is_del', self::ST_NORMAL)
            ->where('store_category_id', '<>', $id)
            ->find();
        if ($dup) {
            throw new V6WriteException(409, 'CATEGORY_NAME_DUPLICATE', '同层已存在同名分类', [
                'field' => 'cate_name',
                'cate_id' => (int)$dup['store_category_id'],
            ]);
        }

        $newPath = $parent ? ((string)$parent['path'] . (int)$parent['store_category_id'] . '/') : '/';

        return Db::transaction(function () use ($existing, $id, $name, $pid, $sort, $isShow, $merId, $level, $newPath, $auditOpt, $auditMeta) {
            if ($existing) {
                $oldPath = (string)$existing['path'];
                $oldLevel = (int)$existing['level'];
                // 注：eb_store_category.create_time 带 ON UPDATE CURRENT_TIMESTAMP，
                // 显式回写原值可避免「编辑分类把创建时间改掉」（原实现会踩到该坑）
                Db::name(self::TABLE)->where('store_category_id', $id)->update([
                    'cate_name' => $name,
                    'pid' => $pid,
                    'sort' => $sort,
                    'is_show' => $isShow,
                    'level' => $level,
                    'path' => $newPath,
                    'create_time' => $existing['create_time'],
                ]);
                $cateId = $id;
                $created = false;

                // 子孙路径/层级同步（避免出现悬空 path）
                $oldPrefix = $oldPath . $id . '/';
                if ($oldPrefix !== $newPath . $id . '/') {
                    $children = Db::name(self::TABLE)
                        ->where('mer_id', $merId)
                        ->whereLike('path', $oldPrefix . '%')
                        ->field('store_category_id,path,level,create_time')
                        ->select()->toArray();
                    $deltaLevel = $level - $oldLevel;
                    foreach ($children as $c) {
                        $cp = (string)$c['path'];
                        $np = $newPath . $id . '/' . substr($cp, strlen($oldPrefix));
                        Db::name(self::TABLE)->where('store_category_id', (int)$c['store_category_id'])->update([
                            'path' => $np,
                            'level' => max(0, (int)$c['level'] + $deltaLevel),
                            'create_time' => $c['create_time'],
                        ]);
                    }
                }
            } else {
                $cateId = (int)Db::name(self::TABLE)->insertGetId([
                    'pid' => $pid,
                    'cate_name' => $name,
                    'path' => $newPath,
                    'sort' => $sort,
                    'is_show' => $isShow,
                    'level' => $level,
                    'mer_id' => $merId,
                    'pic' => '',
                    'type' => 0,
                    'is_temp' => 0,
                    'is_hot' => 0,
                    'synonym' => '',
                    'create_time' => date('Y-m-d H:i:s'),
                ]);
                if ($cateId <= 0) {
                    throw new V6WriteException(500, 'CATEGORY_WRITE_FAILED', '分类写入失败');
                }
                $created = true;
            }

            V6WriteSupport::audit(
                self::OP_SAVE,
                [
                    'target' => ['type' => 'category', 'id' => $cateId, 'sn' => ''],
                    'before' => $existing ? [
                        'cate_name' => (string)$existing['cate_name'],
                        'pid' => (int)$existing['pid'],
                        'level' => (int)$existing['level'],
                        'sort' => (int)$existing['sort'],
                        'is_show' => (int)$existing['is_show'],
                        'path' => (string)$existing['path'],
                    ] : new \stdClass(),
                    'after' => [
                        'cate_name' => $name,
                        'pid' => $pid,
                        'level' => $level,
                        'sort' => $sort,
                        'is_show' => $isShow,
                        'path' => $newPath,
                    ],
                    'merchant_id' => 0,
                    'module' => 'category',
                    'action' => $created ? 'create' : 'update',
                    'remark' => ($created ? '新增' : '编辑') . '商品分类「' . V6WriteSupport::cut($name, 40) . '」',
                ],
                $auditOpt,
                array_merge($auditMeta, ['action' => $created ? 'create' : 'update']),
                true
            );

            return [
                'data' => [
                    'cate_id' => $cateId,
                    'created' => $created,
                    'cate_name' => $name,
                    'pid' => $pid,
                    'level' => $level,
                    'path' => $newPath,
                    'sort' => $sort,
                    'is_show' => $isShow,
                ],
                'degraded' => [],
            ];
        });
    }

    // ==================================================================
    // 删除（先校验子分类与商品引用）
    // ==================================================================

    public function delete(array $admin, int $adminId, array $params): array
    {
        $id = (int)($params['cate_id'] ?? ($params['id'] ?? 0));
        if ($id <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少 cate_id', ['field' => 'cate_id']);
        }
        // 删除原因选填（与商品安全删除的「≥4 字必填」不同：老前端只传 cate_id，强制必填会打断现网流程）
        $reason = V6WriteSupport::cut(trim((string)($params['reason'] ?? '')), 255);
        $meta = ['operator_type' => AuditCodes::OP_PLATFORM_ADMIN, 'operator_id' => $adminId, 'mer_id' => 0];
        $idemParams = V6Idem::withNonceIfKeyless(['cate_id' => $id, 'reason' => $reason]);
        return V6WriteSupport::run(self::ACT_DELETE, 'platform', $idemParams, $meta, function () use ($admin, $adminId, $id, $reason) {
            return $this->doDelete($admin, $adminId, $id, $reason);
        });
    }

    /**
     * 软删除（进回收站）：is_del 0→1、is_show→0，落删除人/时间/原因，审计 must=true。
     * 闸门不变（fail-closed）：有子分类 / 被商品引用 一律拒绝。
     */
    private function doDelete(array $admin, int $adminId, int $id, string $reason = ''): array
    {
        $row = Db::name(self::TABLE)->where('store_category_id', $id)->find();
        if (!$row) {
            throw new V6WriteException(404, 'CATEGORY_NOT_FOUND', '分类不存在', ['cate_id' => $id]);
        }
        $isDel = (int)($row['is_del'] ?? 0);
        if ($isDel === self::ST_RECYCLE) {
            throw new V6WriteException(409, 'CATEGORY_ALREADY_IN_RECYCLE', '该分类已在回收站，不能重复删除', ['cate_id' => $id]);
        }
        if ($isDel === self::ST_PURGED) {
            throw new V6WriteException(409, 'CATEGORY_PURGED', '该分类已彻底删除', ['cate_id' => $id]);
        }

        $childCount = (int)Db::name(self::TABLE)->where('pid', $id)->where('is_del', self::ST_NORMAL)->count();
        if ($childCount > 0) {
            throw new V6WriteException(409, 'CATEGORY_HAS_CHILDREN', '该分类下还有子分类，先删除或移动子分类', [
                'cate_id' => $id,
                'child_count' => $childCount,
            ]);
        }

        $productCount = (int)Db::name('store_product')->where('cate_id', $id)->where('is_del', 0)->count();
        if ($productCount > 0) {
            throw new V6WriteException(409, 'CATEGORY_IN_USE', '该分类已被商品引用，不能删除', [
                'cate_id' => $id,
                'product_count' => $productCount,
            ]);
        }

        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $auditOpt = array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_PLATFORM]);
        $now = V6WriteSupport::now();

        return Db::transaction(function () use ($row, $id, $auditOpt, $adminId, $operator, $reason, $now) {
            // 条件更新（is_del=0 才可删）：并发下后到者影响行数=0 → 视为已在回收站
            $affected = Db::name(self::TABLE)
                ->where('store_category_id', $id)->where('is_del', self::ST_NORMAL)
                ->update([
                    'is_del' => self::ST_RECYCLE,
                    'is_show' => 0,
                    'delete_time' => $now,
                    'delete_operator_id' => $adminId,
                    'delete_operator_name' => V6WriteSupport::cut((string)($operator['name'] ?? ''), 64),
                    'delete_reason' => $reason,
                    // ON UPDATE CURRENT_TIMESTAMP 列：显式回写，保住原始创建时间
                    'create_time' => $row['create_time'],
                ]);
            if ((int)$affected !== 1) {
                throw new V6WriteException(409, 'CATEGORY_DELETE_CONFLICT', '分类已被其他操作删除，请刷新后重试', ['cate_id' => $id]);
            }
            V6WriteSupport::audit(
                self::OP_DELETE,
                [
                    'target' => ['type' => 'category', 'id' => $id, 'sn' => ''],
                    'before' => [
                        'cate_name' => (string)$row['cate_name'],
                        'pid' => (int)$row['pid'],
                        'level' => (int)$row['level'],
                        'path' => (string)$row['path'],
                        'is_show' => (int)$row['is_show'],
                        'is_del' => self::ST_NORMAL,
                    ],
                    'after' => [
                        'is_del' => self::ST_RECYCLE,
                        'is_show' => 0,
                        'delete_time' => $now,
                        'delete_operator_id' => $adminId,
                        'delete_reason' => $reason,
                    ],
                    'merchant_id' => 0,
                    'module' => 'category',
                    'action' => 'delete.soft',
                    'remark' => '删除商品分类（进回收站）「' . V6WriteSupport::cut((string)$row['cate_name'], 40) . '」'
                        . ($reason !== '' ? '；原因：' . V6WriteSupport::cut($reason, 100) : ''),
                ],
                $auditOpt,
                ['domain' => 'product', 'module' => 'category', 'action' => 'delete.soft'],
                true
            );
            return [
                'data' => [
                    'cate_id' => $id,
                    'cate_name' => (string)$row['cate_name'],
                    'deleted' => true,
                    'soft_deleted' => true,
                    'is_del' => self::ST_RECYCLE,
                    'in_recycle' => true,
                    'delete_time' => $now,
                    'delete_reason' => $reason,
                    'restorable' => true,
                    'message' => '已移入回收站，可在「分类回收站」恢复',
                ],
                'degraded' => [],
            ];
        });
    }

    // ==================================================================
    // W2-1 回收站：列表 / 恢复 / 彻底删除
    // ==================================================================

    /**
     * 回收站列表（is_del=1）
     * @param array $params mer_id / keyword / deleted_by / start_time / end_time / page / pageSize / sort / order
     * @return array{data:array,degraded:array}
     */
    public function recycleList(array $params, array $admin): array
    {
        $degraded = [];
        $merId = (int)($params['mer_id'] ?? self::PLATFORM_MER_ID);
        if ($merId < 0) $merId = self::PLATFORM_MER_ID;
        $page = max(1, (int)($params['page'] ?? 1));
        $pageSize = min(V6Support::PAGE_MAX, max(1, (int)($params['pageSize'] ?? V6Support::PAGE_DEFAULT)));
        $sortMap = ['delete_time' => 'delete_time', 'store_category_id' => 'store_category_id', 'sort' => 'sort'];        $sort = (string)($params['sort'] ?? 'delete_time');
        if (!isset($sortMap[$sort])) $sort = 'delete_time';
        $dir = strtolower((string)($params['order'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';

        try {
            $q = Db::name(self::TABLE)->where('mer_id', $merId)->where('is_del', self::ST_RECYCLE);
            $keyword = trim((string)($params['keyword'] ?? ''));
            if ($keyword !== '') {
                $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], $keyword) . '%';
                $q->whereLike('cate_name', $kw);
            }
            if (!empty($params['deleted_by'])) {
                $q->where('delete_operator_id', (int)$params['deleted_by']);
            }
            if (!empty($params['start_time'])) {
                $q->where('delete_time', '>=', (string)$params['start_time'] . ' 00:00:00');
            }
            if (!empty($params['end_time'])) {
                $q->where('delete_time', '<=', (string)$params['end_time'] . ' 23:59:59');
            }
            $total = (int)(clone $q)->count();
            $rows = $q->field('store_category_id,pid,cate_name,path,level,sort,is_show,mer_id,is_del,delete_time,delete_operator_id,delete_operator_name,delete_reason,create_time')
                ->order($sortMap[$sort], $dir)
                ->page($page, $pageSize)
                ->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'product.category.recycle.unavailable';
            return ['data' => V6Support::pageEnvelope([], 0, $page, $pageSize, ['caliber' => $this->recycleCaliber()]), 'degraded' => $degraded];
        }

        $ids = array_map(static function ($r) {
            return (int)$r['store_category_id'];
        }, $rows);
        $counts = $this->productCounts($ids, $degraded, true);
        $childCounts = $this->childCounts($ids, $degraded, true);
        $isSuper = V6PlatformPermService::isSuper($admin);

        $list = [];
        foreach ($rows as $r) {
            $cid = (int)$r['store_category_id'];
            $productCount = $counts[$cid] ?? null;
            $childCount = $childCounts[$cid] ?? null;
            // 彻底删除（不可恢复）：必须「零引用」且仅超管
            $canPurge = $isSuper && $productCount === 0 && $childCount === 0;
            $blockReason = null;
            if (!$isSuper) {
                $blockReason = '仅超级管理员可彻底删除';
            } elseif ($productCount === null || $childCount === null) {
                $blockReason = '引用校验服务暂不可用，暂不可彻底删除';
            } elseif ($productCount > 0) {
                $blockReason = '仍有 ' . $productCount . ' 个商品引用该分类，不可彻底删除';
            } elseif ($childCount > 0) {
                $blockReason = '仍有 ' . $childCount . ' 个子分类，不可彻底删除';
            }
            $list[] = [
                'cate_id' => $cid,
                'id' => $cid,
                'cate_name' => (string)$r['cate_name'],
                'pid' => (int)$r['pid'],
                'path' => (string)$r['path'],
                'level' => (int)$r['level'],
                'sort' => (int)$r['sort'],
                'is_del' => (int)$r['is_del'],
                'is_show' => (int)$r['is_show'],
                'delete_time' => (string)($r['delete_time'] ?? '') ?: null,
                'delete_operator' => [
                    'admin_id' => (int)$r['delete_operator_id'],
                    'name' => (string)$r['delete_operator_name'],
                ],
                'delete_reason' => (string)($r['delete_reason'] ?? ''),
                'product_count' => $productCount,
                'child_count' => $childCount,
                'can_restore' => true,
                'can_purge' => $canPurge,
                'purge_block_reason' => $blockReason,
            ];
        }

        return [
            'data' => V6Support::pageEnvelope($list, $total, $page, $pageSize, [
                'is_super' => $isSuper ? 1 : 0,
                'can_purge' => $isSuper ? 1 : 0,
                'caliber' => $this->recycleCaliber(),
            ]),
            'degraded' => $degraded,
        ];
    }

    private function recycleCaliber(): array
    {
        return [
            'source' => 'eb_store_category（is_del=1 回收站）',
            'is_del' => '0 正常 / 1 回收站（可恢复）/ 2 已彻底删除（墓碑，不物理删）',
            'purge' => '彻底删除仅超管（权限码 product.manage.purge 红线），且要求零商品引用/零子分类',
            'restore' => '恢复时若同层已有同名分类或上级仍在回收站 → 409，需先处理冲突',
        ];
    }

    /** 各分类子分类数（一次分组查询，失败 → 全 null + degraded；$zeroWhenMissing 语义同上） */
    private function childCounts(array $cateIds, array &$degraded, bool $zeroWhenMissing = false): array
    {
        $cateIds = array_values(array_filter(array_map('intval', $cateIds)));
        if (!$cateIds) return [];
        $before = count($degraded);
        try {
            // 与 purgeOneCore() 的子分类闸门同口径：只统计有效子分类（is_del 0/1），
            // 排除 is_del=2 墓碑；否则回收站列表 can_purge 会与真正 purge 的判定不一致。
            $rows = Db::name(self::TABLE)
                ->whereIn('pid', $cateIds)
                ->where('is_del', 'in', [self::ST_NORMAL, self::ST_RECYCLE])
                ->field('pid,COUNT(*) AS c')
                ->group('pid')
                ->select()->toArray();
            $out = [];
            foreach ($rows as $r) {
                $out[(int)$r['pid']] = (int)$r['c'];
            }
            if ($zeroWhenMissing && count($degraded) === $before) {
                foreach ($cateIds as $cid) {
                    if (!isset($out[$cid])) $out[$cid] = 0;
                }
            }
            return $out;
        } catch (\Throwable $e) {
            $degraded[] = 'product.category.child_count.unavailable';
            return [];
        }
    }

    /**
     * 恢复（单个 / 批量 ≤20；批量逐条独立事务，单条失败不阻断其它）
     * @param array $params cate_id|ids / restore_show(0|1) / note
     */
    public function restore(array $admin, int $adminId, array $params): array
    {
        $ids = $this->resolveIds($params);
        $restoreShow = (int)($params['restore_show'] ?? 0) === 1;
        $note = V6WriteSupport::cut(trim((string)($params['note'] ?? '')), 190);
        $singleMode = empty($params['ids']) && count($ids) === 1;
        $meta = ['operator_type' => AuditCodes::OP_PLATFORM_ADMIN, 'operator_id' => $adminId, 'mer_id' => 0];
        $idemParams = V6Idem::withNonceIfKeyless(['ids' => $ids, 'restore_show' => $restoreShow ? 1 : 0, 'note' => $note]);

        return V6WriteSupport::run(self::ACT_RESTORE, 'platform', $idemParams, $meta, function () use ($admin, $adminId, $ids, $restoreShow, $note, $singleMode) {
            $restored = [];
            $skipped = [];
            $results = [];
            foreach ($ids as $cid) {
                try {
                    $one = $this->restoreOneCore($cid, $restoreShow, $note, $admin, $adminId);
                    $restored[] = $cid;
                    $results[] = ['cate_id' => $cid, 'ok' => true, 'code' => 'OK', 'message' => '已恢复', 'data' => $one];
                } catch (V6WriteException $e) {
                    if ($singleMode) throw $e;
                    $skipped[] = ['cate_id' => $cid, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
                    $results[] = ['cate_id' => $cid, 'ok' => false, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
                    V6WriteSupport::auditFail(
                        self::OP_RESTORE,
                        [
                            'target' => ['type' => 'category', 'id' => $cid, 'sn' => ''],
                            'before' => ['is_del' => self::ST_RECYCLE],
                            'after' => [],
                            'merchant_id' => 0,
                            'remark' => '分类恢复失败：' . $e->getMessage(),
                        ],
                        array_merge(V6WriteSupport::requestMeta(), [
                            'operator' => V6WriteSupport::platformOperator($admin, $adminId),
                            'source' => AuditCodes::SRC_PLATFORM,
                            'err_msg' => V6WriteSupport::sanitizeError($e->getMessage()),
                        ]),
                        ['domain' => 'product', 'module' => 'category', 'action' => 'recycle.restore']
                    );
                }
            }
            return [
                'data' => [
                    'total' => count($ids),
                    'restored' => $restored,
                    'skipped' => $skipped,
                    'results' => $results,
                    'restored_count' => count($restored),
                    'skipped_count' => count($skipped),
                    'restore_show' => $restoreShow ? 1 : 0,
                    'limit' => self::BATCH_LIMIT,
                    'message' => '已恢复 ' . count($restored) . ' 个分类' . (count($skipped) > 0 ? '，跳过 ' . count($skipped) . ' 个' : ''),
                ],
                'degraded' => [],
            ];
        });
    }

    private function restoreOneCore(int $cid, bool $restoreShow, string $note, array $admin, int $adminId): array
    {
        $row = Db::name(self::TABLE)->where('store_category_id', $cid)->find();
        if (!$row) {
            throw new V6WriteException(404, 'CATEGORY_NOT_FOUND', '分类不存在', ['cate_id' => $cid]);
        }
        $isDel = (int)($row['is_del'] ?? 0);
        if ($isDel === self::ST_PURGED) {
            throw new V6WriteException(409, 'CATEGORY_PURGED', '该分类已彻底删除，无法恢复', ['cate_id' => $cid]);
        }
        if ($isDel !== self::ST_RECYCLE) {
            throw new V6WriteException(409, 'CATEGORY_NOT_IN_RECYCLE', '该分类未在回收站', ['cate_id' => $cid]);
        }
        // 上级仍在回收站 → 先恢复上级，否则恢复后 path/树会断裂
        $pid = (int)$row['pid'];
        if ($pid > 0) {
            $parent = Db::name(self::TABLE)->where('store_category_id', $pid)->field('store_category_id,is_del')->find();
            if (!$parent || (int)$parent['is_del'] !== self::ST_NORMAL) {
                throw new V6WriteException(409, 'CATEGORY_PARENT_DELETED', '上级分类不存在或仍在回收站，请先恢复上级分类', [
                    'cate_id' => $cid,
                    'pid' => $pid,
                ]);
            }
        }
        // 同层重名冲突（删除期间可能有人建了同名分类）
        $dup = Db::name(self::TABLE)
            ->where('mer_id', (int)$row['mer_id'])->where('pid', $pid)
            ->where('cate_name', (string)$row['cate_name'])
            ->where('is_del', self::ST_NORMAL)
            ->find();
        if ($dup) {
            throw new V6WriteException(409, 'CATEGORY_NAME_DUPLICATE', '同层已存在同名分类（ID ' . (int)$dup['store_category_id'] . '），请先改名再恢复', [
                'cate_id' => $cid,
                'conflict_cate_id' => (int)$dup['store_category_id'],
            ]);
        }

        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $auditOpt = array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_PLATFORM]);
        $now = V6WriteSupport::now();
        $targetIsShow = $restoreShow ? 1 : 0;

        return Db::transaction(function () use ($row, $cid, $targetIsShow, $note, $auditOpt, $now) {
            $affected = Db::name(self::TABLE)
                ->where('store_category_id', $cid)->where('is_del', self::ST_RECYCLE)
                ->update([
                    'is_del' => self::ST_NORMAL,
                    'is_show' => $targetIsShow,
                    'delete_time' => null,
                    'delete_operator_id' => 0,
                    'delete_operator_name' => '',
                    'delete_reason' => '',
                    'create_time' => $row['create_time'],
                ]);
            if ((int)$affected !== 1) {
                throw new V6WriteException(409, 'CATEGORY_NOT_IN_RECYCLE', '该分类状态已变化，请刷新后重试', ['cate_id' => $cid]);
            }
            V6WriteSupport::audit(
                self::OP_RESTORE,
                [
                    'target' => ['type' => 'category', 'id' => $cid, 'sn' => ''],
                    'before' => [
                        'is_del' => self::ST_RECYCLE,
                        'delete_time' => (string)($row['delete_time'] ?? ''),
                        'delete_operator_id' => (int)$row['delete_operator_id'],
                        'delete_reason' => (string)($row['delete_reason'] ?? ''),
                    ],
                    'after' => ['is_del' => self::ST_NORMAL, 'is_show' => $targetIsShow, 'note' => $note],
                    'merchant_id' => 0,
                    'module' => 'category',
                    'action' => 'recycle.restore',
                    'remark' => '恢复商品分类「' . V6WriteSupport::cut((string)$row['cate_name'], 40) . '」'
                        . ($note !== '' ? '；备注：' . V6WriteSupport::cut($note, 100) : ''),
                ],
                $auditOpt,
                ['domain' => 'product', 'module' => 'category', 'action' => 'recycle.restore'],
                true
            );
            return [
                'cate_id' => $cid,
                'cate_name' => (string)$row['cate_name'],
                'pid' => (int)$row['pid'],
                'is_del' => self::ST_NORMAL,
                'is_show' => $targetIsShow,
                'restored' => true,
                'restore_time' => $now,
            ];
        });
    }

    /**
     * 彻底删除（墓碑 is_del=2，不做物理 DELETE；仅超管 = 红线）
     * @param array $params cate_id|ids / note
     */
    public function purge(array $admin, int $adminId, array $params): array
    {
        // 红线二次校验（路由中间件按 product.manage.purge 已拦一道，这里再确认身份）
        if (!V6PlatformPermService::isSuper($admin)) {
            throw new V6WriteException(403, 'SUPER_ONLY', '仅超级管理员可彻底删除分类', [
                'missing' => 'super_admin',
                'current_level' => (int)($admin['level'] ?? 1),
            ]);
        }
        $ids = $this->resolveIds($params);
        $note = V6WriteSupport::cut(trim((string)($params['note'] ?? '')), 190);
        $singleMode = empty($params['ids']) && count($ids) === 1;
        $meta = ['operator_type' => AuditCodes::OP_PLATFORM_ADMIN, 'operator_id' => $adminId, 'mer_id' => 0];
        $idemParams = V6Idem::withNonceIfKeyless(['ids' => $ids, 'note' => $note, 'op' => 'purge']);

        return V6WriteSupport::run(self::ACT_PURGE, 'platform', $idemParams, $meta, function () use ($admin, $adminId, $ids, $note, $singleMode) {
            $purged = [];
            $skipped = [];
            $results = [];
            foreach ($ids as $cid) {
                try {
                    $one = $this->purgeOneCore($cid, $note, $admin, $adminId);
                    $purged[] = $cid;
                    $results[] = ['cate_id' => $cid, 'ok' => true, 'code' => 'OK', 'message' => '已彻底删除', 'data' => $one];
                } catch (V6WriteException $e) {
                    if ($singleMode) throw $e;
                    $skipped[] = ['cate_id' => $cid, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
                    $results[] = ['cate_id' => $cid, 'ok' => false, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
                    V6WriteSupport::auditFail(
                        self::OP_PURGE,
                        [
                            'target' => ['type' => 'category', 'id' => $cid, 'sn' => ''],
                            'before' => ['is_del' => self::ST_RECYCLE],
                            'after' => [],
                            'merchant_id' => 0,
                            'remark' => '彻底删除分类被拦：' . $e->getMessage(),
                        ],
                        array_merge(V6WriteSupport::requestMeta(), [
                            'operator' => V6WriteSupport::platformOperator($admin, $adminId),
                            'source' => AuditCodes::SRC_PLATFORM,
                            'err_msg' => V6WriteSupport::sanitizeError($e->getMessage()),
                        ]),
                        ['domain' => 'product', 'module' => 'category', 'action' => 'recycle.purge']
                    );
                }
            }
            return [
                'data' => [
                    'total' => count($ids),
                    'purged' => $purged,
                    'skipped' => $skipped,
                    'results' => $results,
                    'purged_count' => count($purged),
                    'skipped_count' => count($skipped),
                    'mode' => 'tombstone',
                    'limit' => self::BATCH_LIMIT,
                    'message' => '已彻底删除 ' . count($purged) . ' 个分类' . (count($skipped) > 0 ? '，跳过 ' . count($skipped) . ' 个' : ''),
                ],
                'degraded' => [],
            ];
        });
    }

    private function purgeOneCore(int $cid, string $note, array $admin, int $adminId): array
    {
        $row = Db::name(self::TABLE)->where('store_category_id', $cid)->find();
        if (!$row) {
            throw new V6WriteException(404, 'CATEGORY_NOT_FOUND', '分类不存在', ['cate_id' => $cid]);
        }
        $isDel = (int)($row['is_del'] ?? 0);
        if ($isDel === self::ST_PURGED) {
            throw new V6WriteException(409, 'CATEGORY_PURGED', '该分类已彻底删除', ['cate_id' => $cid]);
        }
        if ($isDel !== self::ST_RECYCLE) {
            throw new V6WriteException(409, 'CATEGORY_NOT_IN_RECYCLE', '只有回收站内的分类才能彻底删除', ['cate_id' => $cid]);
        }
        // 子分类闸门：只统计「有效」子分类（is_del 0=正常 / 1=回收站），排除 2=已彻底删除的墓碑。
        // 彻底删除只把子分类标 is_del=2、不物理删，墓碑行仍挂在 pid 下；若不过滤，子分类全部
        // 彻底删除后父分类会被永久判定「还有子分类」，永远无法 purge。
        $childCount = (int)Db::name(self::TABLE)
            ->where('pid', $cid)
            ->where('is_del', 'in', [self::ST_NORMAL, self::ST_RECYCLE])
            ->count();
        if ($childCount > 0) {
            throw new V6WriteException(409, 'CATEGORY_HAS_CHILDREN', '该分类仍有子分类，不能彻底删除', [
                'cate_id' => $cid,
                'child_count' => $childCount,
            ]);
        }
        $productCount = (int)Db::name('store_product')->where('cate_id', $cid)->where('is_del', 0)->count();
        if ($productCount > 0) {
            throw new V6WriteException(409, 'CATEGORY_IN_USE', '该分类仍被商品引用，不能彻底删除', [
                'cate_id' => $cid,
                'product_count' => $productCount,
            ]);
        }

        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $auditOpt = array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_PLATFORM]);
        $now = V6WriteSupport::now();

        return Db::transaction(function () use ($row, $cid, $note, $auditOpt, $now) {
            $affected = Db::name(self::TABLE)
                ->where('store_category_id', $cid)->where('is_del', self::ST_RECYCLE)
                ->update([
                    'is_del' => self::ST_PURGED,
                    'is_show' => 0,
                    'create_time' => $row['create_time'],
                ]);
            if ((int)$affected !== 1) {
                throw new V6WriteException(409, 'CATEGORY_NOT_IN_RECYCLE', '该分类状态已变化，请刷新后重试', ['cate_id' => $cid]);
            }
            V6WriteSupport::audit(
                self::OP_PURGE,
                [
                    'target' => ['type' => 'category', 'id' => $cid, 'sn' => ''],
                    'before' => [
                        'cate_name' => (string)$row['cate_name'],
                        'pid' => (int)$row['pid'],
                        'level' => (int)$row['level'],
                        'path' => (string)$row['path'],
                        'is_del' => self::ST_RECYCLE,
                        'delete_time' => (string)($row['delete_time'] ?? ''),
                    ],
                    'after' => ['is_del' => self::ST_PURGED, 'note' => $note],
                    'merchant_id' => 0,
                    'module' => 'category',
                    'action' => 'recycle.purge',
                    'remark' => '彻底删除商品分类（墓碑，未物理删）「' . V6WriteSupport::cut((string)$row['cate_name'], 40) . '」'
                        . ($note !== '' ? '；备注：' . V6WriteSupport::cut($note, 100) : ''),
                ],
                $auditOpt,
                ['domain' => 'product', 'module' => 'category', 'action' => 'recycle.purge'],
                true
            );
            return [
                'cate_id' => $cid,
                'cate_name' => (string)$row['cate_name'],
                'is_del' => self::ST_PURGED,
                'purged' => true,
                'purge_time' => $now,
            ];
        });
    }

    /** 参数归一：cate_id 或 ids（批量 ≤20）→ 去重后的 id 列表 */
    private function resolveIds(array $params): array
    {
        $rawIds = $params['ids'] ?? null;
        if (is_array($rawIds) && $rawIds) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds), static function ($v) {
                return $v > 0;
            })));
            if (!$ids) {
                throw new V6WriteException(400, 'PARAM_INVALID', 'ids 里没有有效分类ID', ['field' => 'ids']);
            }
            if (count($ids) > self::BATCH_LIMIT) {
                throw new V6WriteException(400, 'BATCH_TOO_LARGE', '单次最多处理 ' . self::BATCH_LIMIT . ' 个分类', [
                    'field' => 'ids', 'limit' => self::BATCH_LIMIT, 'count' => count($ids),
                ]);
            }
            return $ids;
        }
        $cid = (int)($params['cate_id'] ?? ($params['id'] ?? 0));
        if ($cid <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少 cate_id', ['field' => 'cate_id']);
        }
        return [$cid];
    }

    // ==================================================================

    private function fail(int $http, string $code, string $message, $data = null): array
    {
        return ['http' => $http, 'body' => V6WriteSupport::errBody($http, $code, $message, $data), 'replayed' => false];
    }
}
