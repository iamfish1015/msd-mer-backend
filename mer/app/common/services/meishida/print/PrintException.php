<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打单/打印业务异常
// | 用法：throw new PrintException(PrintErrorCode::DEVICE_OFFLINE, '可选人话文案', ['deviceId'=>3])
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print;

class PrintException extends \Exception
{
    /** @var string */
    protected $errCode;

    /** @var mixed */
    protected $data;

    /** @var int|null 覆盖默认 bizStatus */
    protected $bizStatus;

    public function __construct(string $errCode, string $message = '', $data = null, ?int $bizStatus = null)
    {
        $this->errCode = $errCode;
        $this->data = $data;
        $this->bizStatus = $bizStatus;
        parent::__construct($message !== '' ? $message : PrintErrorCode::messageOf($errCode));
    }

    public function getErrCode(): string
    {
        return $this->errCode;
    }

    public function getData()
    {
        return $this->data;
    }

    public function getBizStatus(): int
    {
        return $this->bizStatus ?? PrintErrorCode::statusOf($this->errCode);
    }
}
