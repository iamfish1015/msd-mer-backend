<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------


namespace app;

use Qinii\WechatCore\Exception\InvalidConfigException as QiniiInvalidConfigException;
use Qinii\WechatCore\Exception\WechatBusinessException;
use think\db\exception\DataNotFoundException;
use think\db\exception\ModelNotFoundException;
use think\db\exception\PDOException;
use think\exception\ErrorException;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\HttpResponseException;
use think\exception\ValidateException;
use think\Response;
use Throwable;

/**
 * 应用异常处理类
 */
class ExceptionHandle extends Handle
{
    /**
     * 不需要记录信息（日志）的异常类列表
     * @var array
     */
    protected $ignoreReport = [
        HttpException::class,
        HttpResponseException::class,
        ModelNotFoundException::class,
        DataNotFoundException::class,
        ValidateException::class,
    ];

    /**
     * 记录异常信息（包括日志或者其它方式记录）
     *
     * @access public
     * @param Throwable $exception
     * @return void
     */
    public function report(Throwable $exception): void
    {
        // 使用内置的方式记录异常日志
        parent::report($exception);
    }

    /**
     * Render an exception into an HTTP response.
     *
     * @access public
     * @param \think\Request $request
     * @param Throwable $e
     * @return Response
     */
    public function render($request, Throwable $e): Response
    {
        // 添加自定义异常处理机制
        $this->report($e);
        // 其他错误交给系统处理
        if ($e instanceof ValidateException)
            return app('json')->fail($e->getMessage());
        else if ($e instanceof DataNotFoundException)
            return app('json')->fail(isDebug() ? $e->getMessage() : '数据不存在');
        else if ($e instanceof ModelNotFoundException)
            return app('json')->fail(isDebug() ? $e->getMessage() : '数据不存在');
        else if ($e instanceof PDOException)
            return app('json')->fail(isDebug() ? $e->getMessage() : '数据库操作失败', isDebug() ? $e->getData() : []);
        else if ($e instanceof ErrorException)
            return app('json')->fail(isDebug() ? $e->getMessage() : '系统错误', isDebug() ? $e->getData() : []);
        else if ($e instanceof \PDOException)
            return app('json')->fail(isDebug() ? $e->getMessage() : '数据库连接失败');
        else if ($e instanceof WechatBusinessException || $e instanceof QiniiInvalidConfigException)
            return app('json')->fail($e->getMessage());

        // 未预期异常：非调试环境统一脱敏，避免 SQL 报错等信息外带（参考官方安全公告 77851）
        if (!($e instanceof HttpException || $e instanceof HttpResponseException) && !isDebug()) {
            return app('json')->fail('系统繁忙，请稍后再试');
        }
        return parent::render($request, $e);
    }
}
