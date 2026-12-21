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


namespace app\common\middleware;


use app\Request;
use think\exception\HttpResponseException;
use think\Response;
use think\swoole\response\File as SwooleFileResponse;

class InstallMiddleware extends BaseMiddleware
{

    public function before(Request $request)
    {
        if (file_exists(__DIR__ . '/../../../install/install.lock')) {
            return;
        }

        // 未安装时：public 下真实静态文件直接返回，避免 CSS/JS/图片被 302 到 /install.html
        $path = ltrim((string)$request->pathinfo(), '/');
        if ($path !== '') {
            $publicFile = app()->getRootPath() . 'public' . DIRECTORY_SEPARATOR
                . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
            $publicRoot = realpath(app()->getRootPath() . 'public');
            $realFile = is_file($publicFile) ? realpath($publicFile) : false;
            if ($publicRoot && $realFile && str_starts_with($realFile, $publicRoot . DIRECTORY_SEPARATOR)) {
                throw new HttpResponseException($this->createStaticResponse($realFile));
            }
        }

        // 安装向导路由本身不重定向（由 route/app.php 的 Install 控制器处理）
        if ($path === 'install' || $path === 'install.html' || str_starts_with($path, 'install/')) {
            return;
        }

        throw new HttpResponseException(Response::create('/install.html', 'redirect')->code(302));
    }

    /**
     * Swoole 下用 sendfile 响应，避免 Content-Length + Transfer-Encoding: chunked 触发 ERRNO 7105
     */
    protected function createStaticResponse(string $realFile): Response
    {
        $ext = strtolower(pathinfo($realFile, PATHINFO_EXTENSION));
        $mimeMap = [
            'css'   => 'text/css; charset=utf-8',
            'js'    => 'application/javascript; charset=utf-8',
            'png'   => 'image/png',
            'jpg'   => 'image/jpeg',
            'jpeg'  => 'image/jpeg',
            'gif'   => 'image/gif',
            'svg'   => 'image/svg+xml',
            'ico'   => 'image/x-icon',
            'woff'  => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf'   => 'font/ttf',
            'html'  => 'text/html; charset=utf-8',
            'map'   => 'application/json',
        ];
        $mime = $mimeMap[$ext] ?? null;

        if (class_exists(SwooleFileResponse::class)) {
            // autoContentType=false：finfo 对 CSS 常判成 text/plain
            $resp = new SwooleFileResponse($realFile, SwooleFileResponse::DISPOSITION_INLINE, true, true, false);
            if ($mime) {
                $resp->header(['Content-Type' => $mime]);
            }
            return $resp;
        }

        $resp = Response::create($realFile, 'file')->force(false);
        if ($mime) {
            $resp->mimeType($mime);
        }
        // 非 Swoole：去掉 Content-Length，避免部分服务器再加 chunked 时告警
        $headers = $resp->getHeader();
        unset($headers['Content-Length'], $headers['Content-Transfer-Encoding']);
        $resp->header($headers);

        return $resp;
    }

    public function after(Response $response)
    {
    }
}
