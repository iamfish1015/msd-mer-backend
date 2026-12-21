<?php
// +----------------------------------------------------------------------
// | 每食达 B3：物流履约统一响应出口
// | OWNER: b3-be-core
// | 成功：{status:200, message:'success', data:{...}}                HTTP 200
// | 失败：{status:422, err_code:'PRINT_CUTOFF_NOT_REACHED', message, data}  HTTP 200
// | 约定：HTTP 恒 200；body.status 为业务状态；裸异常不要直接抛给框架。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use think\exception\ValidateException;
use think\facade\Log;

class LogisticsResponse
{
    public static function ok($data = null, string $message = 'success', array $extra = [])
    {
        $body = array_merge([
            'status' => 200,
            'message' => $message,
            'data' => $data,
        ], $extra);
        return json($body, 200);
    }

    /**
     * 失败响应：HTTP 200，body.status 取业务状态（可由 $bizStatus 覆盖）
     */
    public static function fail(string $errCode, string $message = '', $data = null, ?int $bizStatus = null, array $extra = [])
    {
        $body = array_merge([
            'status' => $bizStatus ?? LogisticsErrorCode::statusOf($errCode),
            'err_code' => $errCode,
            'message' => $message !== '' ? $message : LogisticsErrorCode::messageOf($errCode),
            'data' => $data,
        ], $extra);
        return json($body, 200);
    }

    /** 骨架未实现统一出口 */
    public static function notImplemented(string $hint = '')
    {
        $message = $hint !== '' ? ('接口骨架，待实现：' . $hint) : LogisticsErrorCode::messageOf(LogisticsErrorCode::NOT_IMPLEMENTED);
        return self::fail(LogisticsErrorCode::NOT_IMPLEMENTED, $message);
    }

    /** 业务异常 / 校验异常 / 未知异常 → 统一响应（未知异常记日志，不外泄堆栈） */
    public static function fromException(\Throwable $e, string $context = '')
    {
        if ($e instanceof LogisticsException) {
            return self::fail(
                $e->getErrCode(),
                $e->getMessage(),
                $e->getData(),
                $e->getBizStatus()
            );
        }
        if ($e instanceof ValidateException) {
            return self::fail(LogisticsErrorCode::BAD_REQUEST, $e->getMessage());
        }
        try {
            Log::error('B3 logistics error' . ($context !== '' ? ' [' . $context . ']' : '') . ': ' . $e->getMessage()
                . ' @ ' . $e->getFile() . ':' . $e->getLine());
        } catch (\Throwable $ignore) {
        }
        $message = env('APP_DEBUG', false) ? $e->getMessage() : LogisticsErrorCode::messageOf(LogisticsErrorCode::SERVICE_UNAVAILABLE);
        return self::fail(LogisticsErrorCode::SERVICE_UNAVAILABLE, $message);
    }
}
