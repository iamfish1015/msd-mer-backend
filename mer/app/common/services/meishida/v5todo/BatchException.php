<?php
// +----------------------------------------------------------------------
// | V5.15 · 批量异常（未部署）
// | 400 = 参数/超限；409 = request_id 冲突；500 = 内部错误
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

class BatchException extends \RuntimeException
{
    public int $httpStatus;
    public string $errorCode;
    public array $extra;

    public function __construct(string $message, int $httpStatus = 400, string $errorCode = 'BATCH_PARAM', array $extra = [])
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
        $this->errorCode = $errorCode;
        $this->extra = $extra;
    }
}
