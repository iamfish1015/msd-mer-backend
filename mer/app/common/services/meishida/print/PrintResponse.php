<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打单/打印统一响应出口
// | 成功：{status:200, message:'success', data:{...}}                 HTTP 200
// | 失败：{status:422, err_code:'PRINT_DEVICE_OFFLINE', message, data} HTTP 200
// | 约定：HTTP 恒 200；body.status 为业务状态；裸异常不外泄堆栈。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print;

use think\exception\ValidateException;
use think\facade\Log;

class PrintResponse
{
    public static function ok($data = null, string $message = 'success', array $extra = [])
    {
        return json(array_merge([
            'status' => 200,
            'message' => $message,
            'data' => $data,
        ], $extra), 200);
    }

    public static function fail(string $errCode, string $message = '', $data = null, ?int $bizStatus = null, array $extra = [])
    {
        return json(array_merge([
            'status' => $bizStatus ?? PrintErrorCode::statusOf($errCode),
            'err_code' => $errCode,
            'message' => $message !== '' ? $message : PrintErrorCode::messageOf($errCode),
            'data' => $data,
        ], $extra), 200);
    }

    /** 业务异常 / 校验异常 / 未知异常 → 统一响应（未知异常记日志，不外泄堆栈） */
    public static function fromException(\Throwable $e, string $context = '')
    {
        if ($e instanceof PrintException) {
            return self::fail($e->getErrCode(), $e->getMessage(), $e->getData(), $e->getBizStatus());
        }
        if ($e instanceof ValidateException) {
            return self::fail(PrintErrorCode::BAD_REQUEST, $e->getMessage());
        }
        try {
            Log::error('V5.13 print error' . ($context !== '' ? ' [' . $context . ']' : '') . ': '
                . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        } catch (\Throwable $ignore) {
        }
        $message = env('APP_DEBUG', false)
            ? $e->getMessage()
            : PrintErrorCode::messageOf(PrintErrorCode::SERVICE_UNAVAILABLE);
        return self::fail(PrintErrorCode::SERVICE_UNAVAILABLE, $message);
    }
}
