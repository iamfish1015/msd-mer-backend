<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：业务异常（携带 error_code / body status / 字段 / 扩展数据）
// | 控制器捕获后返回 {status, message, data:{error_code,...}}；内核/单测直接断言异常码
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

class ProfitLineException extends \RuntimeException
{
    /** @var string 业务错误码（契约 §0.6） */
    public $errorCode;
    /** @var int 包络业务状态码 400/403/404/409/429 */
    public $status;
    /** @var array 附加数据 */
    public $data;
    /** @var string 字段路径 */
    public $field;

    public function __construct(string $errorCode, string $message, int $status = 400, array $data = [], string $field = '')
    {
        parent::__construct($message, $status);
        $this->errorCode = $errorCode;
        $this->status = $status;
        $this->data = $data;
        $this->field = $field;
    }

    public static function fail(string $errorCode, string $message, int $status = 400, array $data = [], string $field = ''): self
    {
        if ($field !== '' && !isset($data['field'])) {
            $data['field'] = $field;
        }
        return new self($errorCode, $message, $status, $data, $field);
    }

    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'error_code' => $this->errorCode,
            'message' => $this->getMessage(),
            'data' => $this->data,
            'field' => $this->field,
        ];
    }
}
