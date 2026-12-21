<?php
// +----------------------------------------------------------------------
// | 每食达：平台代录/编辑 业务校验异常（携带字段级 errors）
// | 说明：控制器捕获后返回 HTTP 200 + JSON {status:400, message, errors?}
// |（顶层 errors 为扁平 key → 中文提示，便于前端逐字段标红）
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class ProductAgentException extends \Exception
{
    /** @var array<string,string> 字段级错误（key 扁平，如 compliance.producer / tiers） */
    private array $errors;

    public function __construct(string $message, array $errors = [])
    {
        parent::__construct($message);
        $this->errors = $errors;
    }

    /** @return array<string,string> */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
