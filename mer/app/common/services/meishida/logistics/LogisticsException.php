<?php
// +----------------------------------------------------------------------
// | 每食达 B3：物流履约业务异常（统一 err_code + 业务状态 + data）
// | OWNER: b3-be-core
// | 用法：throw new LogisticsException(LogisticsErrorCode::PRINT_CUTOFF_NOT_REACHED, '未到截单时间');
// |       controller 统一用 LogisticsResponse::fromException($e) 转响应。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

class LogisticsException extends \RuntimeException
{
    /** @var string */
    protected $errCode;

    /** @var int body.status（HTTP 恒 200） */
    protected $bizStatus;

    /** @var mixed */
    protected $data;

    /** @var int HTTP 状态码（默认恒 200） */
    protected $httpStatus;

    public function __construct(string $errCode, string $message = '', $data = null, ?int $bizStatus = null, int $httpStatus = 200)
    {
        $this->errCode = $errCode;
        $this->bizStatus = $bizStatus ?? LogisticsErrorCode::statusOf($errCode);
        $this->data = $data;
        $this->httpStatus = $httpStatus;
        parent::__construct($message !== '' ? $message : LogisticsErrorCode::messageOf($errCode));
    }

    public static function of(string $errCode, string $message = '', $data = null, ?int $bizStatus = null): self
    {
        return new self($errCode, $message, $data, $bizStatus);
    }

    public function getErrCode(): string
    {
        return $this->errCode;
    }

    public function getBizStatus(): int
    {
        return $this->bizStatus;
    }

    public function getData()
    {
        return $this->data;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}
