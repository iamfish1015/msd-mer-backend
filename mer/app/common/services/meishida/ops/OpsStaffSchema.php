<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 台账就绪度守卫（DDL 未执行时不 500，优雅降级）
// | 状态：**未部署**
// | 背景：DDL 与代码是两个窗口动作（生产窗口顺序见 07）。若代码先上、表未建，
// |       旧行为是 500 白屏；本类统一返回 503 + err_code=OPS_SCHEMA_NOT_READY，
// |       前端显示「人员台账未初始化」而不是崩页。
// | 兼容：MySQL 5.7/8.0/8.4 均可（只查 information_schema）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use app\common\services\meishida\logistics\LogisticsException;
use think\facade\Db;

class OpsStaffSchema
{
    const TABLE = 'eb_meishida_ops_staff';
    const NODE_TABLE = 'eb_msd_logistics_node';
    const FLAG_TABLE = 'eb_meishida_v5_flag';

    /** @var array<string,bool> 进程内缓存（一次请求内只查一次） */
    private static $probe = [];

    /** 台账表是否已建（含 34 列中的关键 3 列，防「建了个空壳表」） */
    public function ready(): bool
    {
        if (isset(self::$probe['ready'])) {
            return self::$probe['ready'];
        }
        $ok = $this->hasTable(self::TABLE) && $this->hasColumn(self::TABLE, 'audit_status')
            && $this->hasColumn(self::TABLE, 'owner_type') && $this->hasColumn(self::TABLE, 'mer_id');
        self::$probe['ready'] = $ok;
        return $ok;
    }

    /** 未就绪直接抛 503（写接口/列表接口进入前调用） */
    public function assertReady(): void
    {
        if (!$this->ready()) {
            throw LogisticsException::of(OpsStaffError::SCHEMA_NOT_READY, '');
        }
    }

    /** 节点表是否已补 staff_id（未补时派单只更新批次，不写节点留痕） */
    public function nodeReady(): bool
    {
        if (isset(self::$probe['node'])) {
            return self::$probe['node'];
        }
        $ok = $this->hasTable(self::NODE_TABLE) && $this->hasColumn(self::NODE_TABLE, 'staff_id');
        self::$probe['node'] = $ok;
        return $ok;
    }

    /**
     * 热开关（缺表/缺行时的默认值，一律 fail-safe 方向）
     * @param string $name  ops_staff_enabled | merchant_courier_apply_enabled
     * @param int    $fallback 表不存在时的默认值
     */
    public function flag(string $name, int $fallback): int
    {
        try {
            if (!$this->hasTable(self::FLAG_TABLE)) {
                return $fallback;
            }
            $v = Db::name('meishida_v5_flag')->where('name', $name)->value('value');
            if ($v === null) {
                return $fallback;
            }
            return (int)$v === 1 ? 1 : 0;
        } catch (\Throwable $e) {
            return $fallback;
        }
    }

    /**
     * 字符串型热开关（如自配送 delivery_way 白名单）；缺表/缺行返回 $fallback
     */
    public function flagRaw(string $name, string $fallback): string
    {
        try {
            if (!$this->hasTable(self::FLAG_TABLE)) {
                return $fallback;
            }
            $v = Db::name('meishida_v5_flag')->where('name', $name)->value('value');
            return $v === null ? $fallback : (string)$v;
        } catch (\Throwable $e) {
            return $fallback;
        }
    }

    private function hasTable(string $table): bool
    {
        $key = 't:' . $table;
        if (isset(self::$probe[$key])) {
            return self::$probe[$key];
        }
        $ok = false;
        try {
            $cnt = Db::query(
                'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            );
            $ok = ((int)($cnt[0]['c'] ?? 0)) > 0;
        } catch (\Throwable $e) {
            $ok = false;
        }
        self::$probe[$key] = $ok;
        return $ok;
    }

    private function hasColumn(string $table, string $column): bool
    {
        $key = 'c:' . $table . '.' . $column;
        if (isset(self::$probe[$key])) {
            return self::$probe[$key];
        }
        $ok = false;
        try {
            $cnt = Db::query(
                'SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, $column]
            );
            $ok = ((int)($cnt[0]['c'] ?? 0)) > 0;
        } catch (\Throwable $e) {
            $ok = false;
        }
        self::$probe[$key] = $ok;
        return $ok;
    }
}
