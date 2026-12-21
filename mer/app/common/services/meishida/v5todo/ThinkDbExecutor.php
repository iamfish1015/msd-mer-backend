<?php
// +----------------------------------------------------------------------
// | V5.15 · ThinkPHP 执行器（未部署）
// | 仅做「原始 SQL + 绑定参数」的薄封装；表名/列名全部来自常量与白名单，
// | 变量一律走 bind，禁止把请求参数拼进 SQL。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

use think\facade\Db;

class ThinkDbExecutor implements DbExecutor
{
    public function all(string $sql, array $bind = []): array
    {
        return Db::query($sql, $bind);
    }

    public function one(string $sql, array $bind = []): ?array
    {
        $rows = Db::query($sql, $bind);
        return $rows ? $rows[0] : null;
    }

    public function exec(string $sql, array $bind = []): int
    {
        return (int)Db::execute($sql, $bind);
    }

    public function lastInsertId(): int
    {
        $row = $this->one('SELECT LAST_INSERT_ID() AS id');
        return (int)($row['id'] ?? 0);
    }

    public function transaction(callable $fn)
    {
        return Db::transaction($fn);
    }
}
