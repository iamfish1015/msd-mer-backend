<?php
// +----------------------------------------------------------------------
// | V5.15 待办中心 + 批量操作 · 数据库执行器抽象（未部署）
// | 目的：待办计数 SQL / 批量逐条处理器只依赖本接口，同一份代码可在
// |       ThinkPHP（生产）与 PDO（演练库）两种执行器下运行，避免
// |       「演练用一套 SQL、上线用另一套」的口径漂移。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

interface DbExecutor
{
    /**
     * 查询多行
     * @return array<int,array<string,mixed>>
     */
    public function all(string $sql, array $bind = []): array;

    /**
     * 查询单行；无结果返回 null
     * @return array<string,mixed>|null
     */
    public function one(string $sql, array $bind = []): ?array;

    /**
     * 执行写语句，返回影响行数
     */
    public function exec(string $sql, array $bind = []): int;

    /**
     * 取同连接上一条 INSERT 的自增 ID
     */
    public function lastInsertId(): int;

    /**
     * 事务包裹；回调内抛异常自动回滚
     * @return mixed
     */
    public function transaction(callable $fn);
}
