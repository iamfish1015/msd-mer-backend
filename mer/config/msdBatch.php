<?php
// +----------------------------------------------------------------------
// | V5.15 · 批量配置（未部署）
// | 只放常量，不放凭据；上限与文档 02-批量接口契约.md 必须一致。
// +----------------------------------------------------------------------

return [
    // 单批上限（三类统一 200；与 handler::cap() 双向校验）
    'caps' => [
        'batch_ship' => 200,
        'product_audit' => 200,
        'product_shelf' => 200,
    ],
    // request_id 规则
    'request_id' => [
        'min' => 8,
        'max' => 64,
        'pattern' => '/^[A-Za-z0-9_-]{8,64}$/',
    ],
    // 失败 CSV
    'csv' => [
        'dir' => 'runtime/batch',
        'columns' => ['id', 'reason', 'old_value'],
        'max_rows' => 200,
    ],
    // 作业状态
    'status' => [
        'running' => 'running',
        'success' => 'success',
        'partial' => 'partial',
        'failed' => 'failed',
    ],
];
