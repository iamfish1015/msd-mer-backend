<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打单/打印错误码表
// | OWNER: b2-print
// | 约定：err_code 为机器可读常量；bizStatus 映射到响应体 status（HTTP 恒 200）
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print;

class PrintErrorCode
{
    // ---- 请求 ----
    const BAD_REQUEST = 'PRINT_BAD_REQUEST';                       // 400 参数缺失/非法
    const IDEMPOTENCY_CONFLICT = 'PRINT_IDEMPOTENCY_CONFLICT';     // 409 同幂等键参数不一致
    const NOT_IMPLEMENTED = 'PRINT_NOT_IMPLEMENTED';               // 501 骨架未开启

    // ---- 设备 ----
    const DEVICE_NOT_FOUND = 'PRINT_DEVICE_NOT_FOUND';             // 404
    const DEVICE_DISABLED = 'PRINT_DEVICE_DISABLED';              // 403 已停用
    const DEVICE_OFFLINE = 'PRINT_DEVICE_OFFLINE';                // 409 离线→任务保持 pending
    const DEVICE_PAPER_MISMATCH = 'PRINT_DEVICE_PAPER_MISMATCH';   // 422 纸型与模板不符
    const DEVICE_NO_DRIVER = 'PRINT_DEVICE_NO_DRIVER';            // 422 driver 不支持
    const DEVICE_DUPLICATE = 'PRINT_DEVICE_DUPLICATE';            // 409 编号重复
    const CREDENTIAL_MISSING = 'PRINT_CREDENTIAL_MISSING';        // 503 云平台凭据未配置

    // ---- 文档 / 模板 ----
    const DOC_NOT_FOUND = 'PRINT_DOC_NOT_FOUND';                  // 404 单据/批次不存在
    const TEMPLATE_UNSUPPORTED = 'PRINT_TEMPLATE_UNSUPPORTED';    // 422 单据类型×纸型不支持
    const DOC_EMPTY = 'PRINT_DOC_EMPTY';                          // 409 单据无商品行，不打印空白单

    // ---- 任务 ----
    const TASK_NOT_FOUND = 'PRINT_TASK_NOT_FOUND';                // 404
    const TASK_STATUS_CONFLICT = 'PRINT_TASK_STATUS_CONFLICT';    // 409
    const PRINT_FAILED = 'PRINT_FAILED';                          // 502 驱动回执失败

    // ---- 补打权限 ----
    const REPRINT_LIMIT = 'PRINT_REPRINT_LIMIT_REACHED';          // 403 已补打 3 次，第 4 次需主管
    const OVERRIDE_DENIED = 'PRINT_REPRINT_OVERRIDE_DENIED';      // 403 无 print.reprint_override

    // ---- 系统 ----
    const SERVICE_UNAVAILABLE = 'PRINT_SERVICE_UNAVAILABLE';      // 500

    /** err_code => 业务状态码 */
    private const STATUS = [
        self::BAD_REQUEST => 400,
        self::IDEMPOTENCY_CONFLICT => 409,
        self::NOT_IMPLEMENTED => 501,
        self::DEVICE_NOT_FOUND => 404,
        self::DEVICE_DISABLED => 403,
        self::DEVICE_OFFLINE => 409,
        self::DEVICE_PAPER_MISMATCH => 422,
        self::DEVICE_NO_DRIVER => 422,
        self::DEVICE_DUPLICATE => 409,
        self::CREDENTIAL_MISSING => 503,
        self::DOC_NOT_FOUND => 404,
        self::TEMPLATE_UNSUPPORTED => 422,
        self::DOC_EMPTY => 409,
        self::TASK_NOT_FOUND => 404,
        self::TASK_STATUS_CONFLICT => 409,
        self::PRINT_FAILED => 502,
        self::REPRINT_LIMIT => 403,
        self::OVERRIDE_DENIED => 403,
        self::SERVICE_UNAVAILABLE => 500,
    ];

    /** err_code => 默认人话文案（可直接给一线看） */
    private const MESSAGE = [
        self::BAD_REQUEST => '请求参数不完整或格式不正确',
        self::IDEMPOTENCY_CONFLICT => '重复提交的单据内容不一致，请刷新后重试',
        self::NOT_IMPLEMENTED => '该打印方式本期未开启（骨架已就绪）',
        self::DEVICE_NOT_FOUND => '打印机不存在',
        self::DEVICE_DISABLED => '打印机已停用，请先在打印机管理里启用',
        self::DEVICE_OFFLINE => '打印机离线，任务已排队，恢复后自动补打',
        self::DEVICE_PAPER_MISMATCH => '单据纸型与打印机纸型不匹配（80mm 机不能打 A4）',
        self::DEVICE_NO_DRIVER => '打印机接入方式不支持该操作',
        self::DEVICE_DUPLICATE => '同一商户下打印机编号已存在',
        self::CREDENTIAL_MISSING => '云平台凭据未配置，请运维在服务器环境变量中补齐',
        self::DOC_NOT_FOUND => '单据不存在或已作废',
        self::TEMPLATE_UNSUPPORTED => '该单据类型不支持所选纸型',
        self::DOC_EMPTY => '单据没有可打印的商品行，已阻止打印空白单',
        self::TASK_NOT_FOUND => '打印任务不存在',
        self::TASK_STATUS_CONFLICT => '当前任务状态不允许该操作',
        self::PRINT_FAILED => '打印失败，请查看任务日志里的失败原因',
        self::REPRINT_LIMIT => '同一单据已补打 3 次，第 4 次需要主管权限',
        self::OVERRIDE_DENIED => '无主管补打权限（print.reprint_override），请找主管授权',
        self::SERVICE_UNAVAILABLE => '打印服务暂时不可用，请稍后重试',
    ];

    public static function statusOf(string $errCode): int
    {
        return self::STATUS[$errCode] ?? 500;
    }

    public static function messageOf(string $errCode): string
    {
        return self::MESSAGE[$errCode] ?? '打印服务异常';
    }
}
