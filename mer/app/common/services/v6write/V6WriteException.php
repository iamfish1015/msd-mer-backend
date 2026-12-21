<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 写操作（W1）· 业务异常
// +----------------------------------------------------------------------
// | 写接口统一用本异常携带 HTTP 码 / 错误码 / 附加 data；
// | 控制器 catch 后转 V6 错误信封（{status,code,message,data,server_time,timezone}）。
// +----------------------------------------------------------------------

namespace app\common\services\v6write;

class V6WriteException extends \Exception
{
    /** @var int HTTP 状态码 */
    protected $http;

    /** @var string 业务错误码（如 PERM_DENIED / ORDER_STATE_INVALID） */
    protected $errorCode;

    /** @var mixed 附加数据（前端按字段提示用） */
    protected $data;

    public function __construct(int $http, string $errorCode, string $message, $data = null)
    {
        parent::__construct($message);
        $this->http = $http;
        $this->errorCode = $errorCode;
        $this->data = $data;
    }

    public function getHttp(): int
    {
        return $this->http;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getData()
    {
        return $this->data;
    }
}
