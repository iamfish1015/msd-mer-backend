<?php
// +----------------------------------------------------------------------
// | 每食达 · 后台 AI 扩展助手（Wave 2）· 业务异常
// | 用途：控制器据 http_code 转 HTTP 响应；extra 为可公开的脱敏附加信息
// |       （enabled/reason/task/domain 等，不含 key/路径/堆栈/PII）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\Ai;

class AiExtException extends \RuntimeException
{
    /** @var int */
    private $httpCode;
    /** @var string */
    private $errorCode;
    /** @var array */
    private $extra;

    public function __construct(string $message, int $httpCode = 400, string $errorCode = 'bad_request', array $extra = [])
    {
        parent::__construct($message);
        $this->httpCode = $httpCode > 0 ? $httpCode : 400;
        $this->errorCode = $errorCode !== '' ? $errorCode : 'bad_request';
        $this->extra = $extra;
    }

    public function getHttpCode(): int
    {
        return $this->httpCode;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getExtra(): array
    {
        return $this->extra;
    }
}
