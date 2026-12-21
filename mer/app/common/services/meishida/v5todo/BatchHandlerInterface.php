<?php
// +----------------------------------------------------------------------
// | V5.15 · 批量处理器接口（未部署）
// | 每个类型实现 3 件事：类型标识/单批上限/逐条执行。
// | apply() 只处理「一条」，失败必须返回 ok=false + 人话原因，不能抛异常给整批；
// | 服务层还会再兜一层 try/catch，保证单条失败不中断整批。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

interface BatchHandlerInterface
{
    /** batch_ship / product_audit / product_shelf */
    public function type(): string;

    /** 中文名，用于 job 记录与前端提示 */
    public function title(): string;

    /** 单批上限（本期三类统一 200） */
    public function cap(): int;

    /**
     * 执行一条
     * @param int   $id      目标 id（order_id / product_id）
     * @param array $payload 批次公共参数（快递公司、上下架动作等）
     * @param array $ctx     scope/mer_id/operator/job_id
     * @return array{ok:bool,reason:string,old_value:string,skipped?:bool}
     */
    public function apply(int $id, array $payload, array $ctx): array;
}
